<?php

namespace App\Http\Controllers;

use App\Models\AgentLead;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

class StateManagerCrmController extends Controller
{
    public function overview(): View
    {
        $manager = Auth::user();
        $agents = $this->agentsQuery()->get();
        $agentIds = $agents->pluck('id')->all();
        $stats = $this->managerStats($agentIds);
        $agentRows = $this->agentPerformanceRows($agents);
        $underperformingAgents = $agentRows->filter(fn ($row) => $row['sales'] <= 0 || $row['last_seen_days'] >= 30)->take(5);
        $trialSubscriptions = collect();
        $recentTransactions = collect();

        if (Schema::hasTable('subscriptions')) {
            $managedSubscriptionIds = $this->managerSubscriptionsQuery($agentIds)->select('subscriptions.id');

            $trialSubscriptions = Subscription::withoutGlobalScope('tenant')
                ->with(['company' => fn ($query) => $query->withoutGlobalScope('tenant')])
                ->whereRaw("LOWER(COALESCE(status, '')) = 'trial'")
                ->whereRaw("LOWER(COALESCE(payment_status, '')) = 'free'")
                ->whereIn('id', $managedSubscriptionIds)
                ->where(function ($query) {
                    $query->whereNull('end_date')->orWhereDate('end_date', '>=', now()->toDateString());
                })
                ->latest()
                ->get()
                ->filter(fn ($subscription) => $subscription->isTrial() && $subscription->isValid())
                ->values();

            $transactionColumns = [
                'subscriptions.id',
                'subscriptions.company_id',
                'subscriptions.subscriber_name',
                'subscriptions.plan',
                'subscriptions.amount',
                'subscriptions.transaction_reference',
                'subscriptions.payment_reference',
                'subscriptions.payment_gateway',
                'subscriptions.paid_at',
                'subscriptions.payment_date',
                'subscriptions.created_at',
                'companies.name as company_name',
            ];
            if (Schema::hasColumn('subscriptions', 'plan_name')) {
                $transactionColumns[] = 'subscriptions.plan_name';
            }

            $recentTransactions = $this->managerSubscriptionsQuery($agentIds)
                ->whereRaw("LOWER(COALESCE(subscriptions.payment_status, '')) = 'paid'")
                ->leftJoin('companies', 'subscriptions.company_id', '=', 'companies.id')
                ->select($transactionColumns)
                ->latest('subscriptions.created_at')
                ->limit(10)
                ->get();
        }

        return view('deployment.crm.overview', compact(
            'manager',
            'agents',
            'stats',
            'agentRows',
            'underperformingAgents',
            'trialSubscriptions',
            'recentTransactions'
        ));
    }

    public function agents(Request $request): View
    {
        $query = $this->agentsQuery();

        if ($search = trim((string) $request->query('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($status = $request->query('status')) {
            if ($status !== 'all' && Schema::hasColumn('users', 'status')) {
                $query->where('status', $status);
            }
        }

        $agents = $query->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $agentRows = $this->agentPerformanceRows(collect($agents->items()));
        $zones = $this->zones();
        $stats = $this->managerStats($this->agentsQuery()->pluck('id')->all());

        return view('deployment.crm.agents', compact('agents', 'agentRows', 'zones', 'stats'));
    }

    public function leads(Request $request): View
    {
        $agents = $this->agentsQuery()->orderBy('name')->get();
        $agentIds = $agents->pluck('id')->all();
        $stats = $this->managerStats($agentIds);

        if (!Schema::hasTable('agent_leads')) {
            $leads = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve());
            return view('deployment.crm.leads', compact('agents', 'leads', 'stats'));
        }

        $query = AgentLead::query()->with('agent')->whereIn('agent_id', $agentIds);

        if ($search = trim((string) $request->query('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('business_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%");
            });
        }

        if ($request->filled('agent_id')) {
            $query->where('agent_id', $request->integer('agent_id'));
        }

        if ($status = $request->query('status')) {
            if ($status !== 'all') {
                $query->where('status', $status);
            }
        }

        $leads = $query->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('deployment.crm.leads', compact('agents', 'leads', 'stats'));
    }

    public function tickets(): View
    {
        $agents = $this->agentsQuery()->orderBy('name')->get();
        $stats = $this->managerStats($agents->pluck('id')->all());
        $tickets = Schema::hasTable('activity_logs')
            ? DB::table('activity_logs')
                ->where('user_id', Auth::id())
                ->where('module', 'deployment_support')
                ->latest()
                ->limit(20)
                ->get()
            : collect();

        $ticketStats = [
            'open' => $tickets->where('action', 'ticket_created')->count(),
            'urgent' => $tickets->filter(fn ($ticket) => str_contains(strtolower((string) ($ticket->properties ?? '')), 'urgent'))->count(),
            'resolved' => $tickets->where('action', 'ticket_resolved')->count(),
        ];

        return view('deployment.crm.tickets', compact('tickets', 'ticketStats', 'stats'));
    }

    public function violations(): View
    {
        $agents = $this->agentsQuery()->get();
        $agentIds = $agents->pluck('id')->all();
        $stats = $this->managerStats($agentIds);
        $agentRows = $this->agentPerformanceRows($agents);

        $violations = Schema::hasTable('agent_violations')
            ? DB::table('agent_violations')
                ->leftJoin('users', 'agent_violations.agent_id', '=', 'users.id')
                ->where('agent_violations.state_manager_id', Auth::id())
                ->select('agent_violations.*', 'users.name as agent_name', 'users.email as agent_email', 'users.phone as agent_phone')
                ->latest('agent_violations.created_at')
                ->limit(30)
                ->get()
            : collect();

        return view('deployment.crm.violations', compact('violations', 'agentRows', 'stats'));
    }

    public function wallet(): View
    {
        $agents = $this->agentsQuery()->get();
        $agentIds = $agents->pluck('id')->all();
        $stats = $this->managerStats($agentIds);
        $managerRecord = Schema::hasTable('deployment_managers')
            ? DB::table('deployment_managers')->where('user_id', Auth::id())->first()
            : null;

        $commissions = Schema::hasTable('deployment_commissions')
            ? DB::table('deployment_commissions')
                ->leftJoin('companies', 'deployment_commissions.company_id', '=', 'companies.id')
                ->leftJoin('subscriptions', 'deployment_commissions.subscription_id', '=', 'subscriptions.id')
                ->where('deployment_commissions.manager_id', Auth::id())
                ->select('deployment_commissions.*', 'companies.name as company_name', 'subscriptions.plan')
                ->latest('deployment_commissions.created_at')
                ->limit(12)
                ->get()
            : collect();

        $amountColumn = Schema::hasTable('deployment_commissions') && Schema::hasColumn('deployment_commissions', 'commission_amount')
            ? 'commission_amount'
            : 'amount';
        $paid = $commissions->where('status', 'paid')->sum($amountColumn);
        $pending = $commissions->whereNotIn('status', ['paid', 'failed', 'cancelled'])->sum($amountColumn);
        $total = $commissions->sum($amountColumn);

        $payouts = Schema::hasTable('deployment_manager_payouts')
            ? DB::table('deployment_manager_payouts')->where('manager_id', Auth::id())->latest()->limit(8)->get()
            : collect();

        return view('deployment.crm.wallet', compact('stats', 'managerRecord', 'commissions', 'payouts', 'paid', 'pending', 'total'));
    }

    public function performance(): View
    {
        $agents = $this->agentsQuery()->get();
        $agentIds = $agents->pluck('id')->all();
        $stats = $this->managerStats($agentIds);
        $agentRows = $this->agentPerformanceRows($agents);
        $zones = $this->zonePerformance($agentRows);
        $underperformingAgents = $agentRows->filter(fn ($row) => $row['sales'] <= 0 || $row['last_seen_days'] >= 30)->take(10);

        return view('deployment.crm.performance', compact('stats', 'agentRows', 'zones', 'underperformingAgents'));
    }

    public function contentHub(): View
    {
        $agents = $this->agentsQuery()->get();
        $stats = $this->managerStats($agents->pluck('id')->all());
        $resources = collect([
            ['title' => 'Agent onboarding checklist', 'type' => 'Playbook', 'tag' => 'Training', 'body' => 'Daily routine, lead capture, KYC review, and customer follow-up standards.'],
            ['title' => 'Free trial conversion script', 'type' => 'Script', 'tag' => 'Sales', 'body' => 'Use this guide to move active free trials into paid subscriptions before expiry.'],
            ['title' => 'Violation handling SOP', 'type' => 'Policy', 'tag' => 'Compliance', 'body' => 'How to document poor performance, no-contact periods, and customer complaints.'],
            ['title' => 'Business deployment checklist', 'type' => 'Checklist', 'tag' => 'Deployment', 'body' => 'Confirm business details, plan, payment, domain, and support handover.'],
        ]);

        return view('deployment.crm.content-hub', compact('stats', 'resources'));
    }

    public function inviteAgent(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:60'],
            'zone_id' => ['nullable', 'integer'],
        ]);

        $password = Str::password(12);
        $manager = Auth::user();
        $attributes = [
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($password),
            'role' => 'agent',
        ];

        if (Schema::hasColumn('users', 'phone')) {
            $attributes['phone'] = $data['phone'] ?? null;
        }
        if (Schema::hasColumn('users', 'status')) {
            $attributes['status'] = 'active';
        }
        if (Schema::hasColumn('users', 'is_verified')) {
            $attributes['is_verified'] = 1;
        }
        if (Schema::hasColumn('users', 'email_verified_at')) {
            $attributes['email_verified_at'] = now();
        }
        if (Schema::hasColumn('users', 'state_manager_id')) {
            $attributes['state_manager_id'] = Auth::id();
        }
        if (Schema::hasColumn('users', 'country')) {
            $attributes['country'] = $manager->country ?? null;
        }
        if (Schema::hasColumn('users', 'state_region')) {
            $attributes['state_region'] = $manager->state_region ?? null;
        }
        if (Schema::hasColumn('users', 'local_council')) {
            $attributes['local_council'] = $manager->local_council ?? null;
        }

        $existingAgent = User::query()->where('email', $data['email'])->first();
        if ($existingAgent) {
            $this->abortUnlessManagedAgent($existingAgent);
        }

        $agent = User::updateOrCreate(['email' => $data['email']], $attributes);
        $this->assignAgentZone($agent->id, $data['zone_id'] ?? null);

        return back()->with('success', 'Agent invited. Temporary password: ' . $password);
    }

    public function assignZone(Request $request, User $agent): RedirectResponse
    {
        $this->abortUnlessManagedAgent($agent);
        $request->validate(['zone_id' => ['nullable', 'integer']]);
        $this->assignAgentZone($agent->id, $request->integer('zone_id') ?: null);

        return back()->with('success', 'Agent zone updated.');
    }

    public function addViolation(Request $request, User $agent): RedirectResponse
    {
        $this->abortUnlessManagedAgent($agent);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:190'],
            'severity' => ['required', 'in:low,medium,high,critical'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (!Schema::hasTable('agent_violations')) {
            return back()->with('error', 'Violation storage is not ready. Please run migrations first.');
        }

        DB::table('agent_violations')->insert([
            'state_manager_id' => Auth::id(),
            'agent_id' => $agent->id,
            'title' => $data['title'],
            'severity' => $data['severity'],
            'notes' => $data['notes'] ?? null,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Violation recorded.');
    }

    public function suspendAgent(User $agent): RedirectResponse
    {
        $this->abortUnlessManagedAgent($agent);

        if (Schema::hasColumn('users', 'status')) {
            $agent->forceFill(['status' => 'suspended'])->save();
        }

        return back()->with('success', 'Agent suspended.');
    }

    public function activateAgent(User $agent): RedirectResponse
    {
        $this->abortUnlessManagedAgent($agent);

        if (Schema::hasColumn('users', 'status')) {
            $agent->forceFill(['status' => 'active'])->save();
        }

        return back()->with('success', 'Agent activated.');
    }

    public function reports(Request $request): View
    {
        $agents = $this->agentsQuery()->get();
        $agentIds = $agents->pluck('id')->all();
        $stats = $this->managerStats($agentIds);
        $agentRows = $this->agentPerformanceRows($agents);
        $zones = $this->zonePerformance($agentRows);
        $hotLeads = $this->hotLeads($agentIds);

        return view('deployment.crm.reports', compact('agents', 'agentRows', 'zones', 'hotLeads', 'stats'));
    }

    private function agentsQuery()
    {
        $query = User::query()->whereRaw("LOWER(COALESCE(role, '')) = 'agent'");
        $agentIds = [];

        if (Schema::hasTable('agent_zone_assignments')) {
            $agentIds = DB::table('agent_zone_assignments')
                ->where('state_manager_id', Auth::id())
                ->pluck('agent_id')
                ->all();
        }

        if (Schema::hasColumn('users', 'state_manager_id')) {
            $autoAssignedIds = User::query()
                ->whereRaw("LOWER(COALESCE(role, '')) = 'agent'")
                ->where('state_manager_id', Auth::id())
                ->pluck('id')
                ->all();

            $agentIds = array_values(array_unique(array_merge($agentIds, $autoAssignedIds)));
        }

        if (!empty($agentIds)) {
            $query->whereIn('id', $agentIds);
        } else {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    private function abortUnlessManagedAgent(User $agent): void
    {
        abort_unless($agent->hasRole('agent'), 403);

        if (Schema::hasColumn('users', 'state_manager_id') && (int) ($agent->state_manager_id ?? 0) === (int) Auth::id()) {
            return;
        }

        if (Schema::hasTable('agent_zone_assignments')) {
            $isAssigned = DB::table('agent_zone_assignments')
                ->where('state_manager_id', Auth::id())
                ->where('agent_id', $agent->id)
                ->exists();

            if ($isAssigned) {
                return;
            }
        }

        abort(403);
    }

    private function managerStats(array $agentIds): array
    {
        $totalAgents = count($agentIds);
        $activeAgents = Schema::hasColumn('users', 'status')
            ? $this->agentsQuery()->where('status', 'active')->count()
            : $totalAgents;
        $leadCount = Schema::hasTable('agent_leads') ? AgentLead::whereIn('agent_id', $agentIds)->count() : 0;
        $converted = Schema::hasTable('agent_leads') ? AgentLead::whereIn('agent_id', $agentIds)->where(function ($q) {
            $q->where('status', 'converted')->orWhereNotNull('converted_at');
        })->count() : 0;
        $subscriptions = Schema::hasTable('subscriptions') ? $this->managerSubscriptionsQuery($agentIds) : null;
        $freeTrials = $subscriptions
            ? (clone $subscriptions)->whereRaw("LOWER(COALESCE(status, '')) LIKE '%trial%'")->count()
            : 0;
        $stateRevenue = $subscriptions
            ? (float) (clone $subscriptions)->whereRaw("LOWER(COALESCE(payment_status, '')) = 'paid'")->sum('amount')
            : 0.0;
        $agentsWithSales = $this->agentsWithSales($agentIds);
        $activeCustomers = max($converted, $agentsWithSales);
        $inactiveCustomers = max(0, $leadCount - $activeCustomers);
        $customerTotal = max(1, $activeCustomers + $inactiveCustomers);
        $revenueTarget = 1044000000;
        $customerTarget = 6264;

        return [
            'total_agents' => $totalAgents,
            'active_agents' => $activeAgents,
            'new_agents' => $this->agentsQuery()->where('created_at', '>=', now()->startOfMonth())->count(),
            'total_businesses' => $leadCount,
            'new_businesses' => Schema::hasTable('agent_leads') ? AgentLead::whereIn('agent_id', $agentIds)->where('created_at', '>=', now()->startOfMonth())->count() : 0,
            'state_revenue' => $stateRevenue,
            'free_trials' => $freeTrials,
            'agent_activation_rate' => $totalAgents > 0 ? round(($agentsWithSales / $totalAgents) * 100) : 0,
            'retention' => round(($activeCustomers / $customerTotal) * 100),
            'churn' => round(($inactiveCustomers / $customerTotal) * 100),
            'active_customers' => $activeCustomers,
            'inactive_customers' => $inactiveCustomers,
            'revenue_target' => $revenueTarget,
            'revenue_percent' => $revenueTarget > 0 ? min(100, round(($stateRevenue / $revenueTarget) * 100, 1)) : 0,
            'customer_target' => $customerTarget,
            'customer_percent' => $customerTarget > 0 ? min(100, round(($leadCount / $customerTarget) * 100, 1)) : 0,
            'days_left' => max(0, now()->endOfYear()->diffInDays(now())),
        ];
    }

    private function managerSubscriptionsQuery(array $agentIds)
    {
        $ownerIds = array_values(array_unique(array_merge($agentIds, [Auth::id()])));
        $companyIds = collect();

        if (Schema::hasTable('agent_leads') && Schema::hasColumn('agent_leads', 'company_id')) {
            $companyIds = AgentLead::whereIn('agent_id', $agentIds)
                ->whereNotNull('company_id')
                ->pluck('company_id');
        }
        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'deployed_by')) {
            $companyIds = $companyIds->merge(
                DB::table('companies')->whereIn('deployed_by', $ownerIds)->pluck('id')
            );
        }

        return DB::table('subscriptions')->where(function ($query) use ($ownerIds, $companyIds) {
            $hasScope = false;
            if (Schema::hasColumn('subscriptions', 'deployed_by')) {
                $query->whereIn('subscriptions.deployed_by', $ownerIds);
                $hasScope = true;
            }
            if (Schema::hasColumn('subscriptions', 'company_id') && $companyIds->isNotEmpty()) {
                if ($hasScope) {
                    $query->orWhereIn('subscriptions.company_id', $companyIds->unique()->values());
                } else {
                    $query->whereIn('subscriptions.company_id', $companyIds->unique()->values());
                }
                $hasScope = true;
            }
            if (! $hasScope) {
                $query->whereRaw('1 = 0');
            }
        });
    }

    private function agentPerformanceRows($agents)
    {
        $zonesByAgent = $this->zonesByAgent();

        return $agents->map(function ($agent) use ($zonesByAgent) {
            $leadQuery = Schema::hasTable('agent_leads') ? AgentLead::where('agent_id', $agent->id) : null;
            $leads = $leadQuery ? (clone $leadQuery)->count() : 0;
            $converted = $leadQuery ? (clone $leadQuery)->where(function ($q) {
                $q->where('status', 'converted')->orWhereNotNull('converted_at');
            })->count() : 0;
            $sales = Schema::hasTable('subscriptions') ? (float) DB::table('subscriptions')->where('deployed_by', $agent->id)->whereRaw("LOWER(COALESCE(payment_status, '')) = 'paid'")->sum('amount') : 0.0;
            $violations = Schema::hasTable('agent_violations') ? DB::table('agent_violations')->where('agent_id', $agent->id)->where('status', 'open')->count() : 0;
            $lastActivity = Schema::hasTable('agent_activities') ? DB::table('agent_activities')->where('agent_id', $agent->id)->max('created_at') : null;
            $lastSeenDays = $lastActivity ? now()->diffInDays($lastActivity) : 999;
            $performance = min(100, (int) (($converted * 20) + min(50, $sales / 10000) + max(0, 30 - $violations * 10)));

            return [
                'agent' => $agent,
                'zone' => $zonesByAgent[$agent->id] ?? '-',
                'leads' => $leads,
                'converted' => $converted,
                'sales' => $sales,
                'clients' => $converted . ' Active / ' . max($leads, $converted) . ' Total',
                'violations' => $violations,
                'performance' => $performance,
                'last_seen_days' => $lastSeenDays,
                'status' => Schema::hasColumn('users', 'status') ? ($agent->status ?? 'active') : 'active',
            ];
        });
    }

    private function zones()
    {
        if (!Schema::hasTable('state_manager_zones')) {
            return collect();
        }

        if (!DB::table('state_manager_zones')->where('state_manager_id', Auth::id())->exists()) {
            foreach (['AMAC', 'BWARI', 'KUJE', 'GWAGWALADA', 'ABAJI', 'KWALI'] as $zone) {
                DB::table('state_manager_zones')->insert([
                    'state_manager_id' => Auth::id(),
                    'name' => $zone,
                    'code' => Str::slug($zone),
                    'target_revenue' => 0,
                    'target_customers' => 0,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return DB::table('state_manager_zones')->where('state_manager_id', Auth::id())->where('is_active', true)->orderBy('name')->get();
    }

    private function zonesByAgent(): array
    {
        if (!Schema::hasTable('agent_zone_assignments') || !Schema::hasTable('state_manager_zones')) {
            return [];
        }

        return DB::table('agent_zone_assignments')
            ->leftJoin('state_manager_zones', 'agent_zone_assignments.zone_id', '=', 'state_manager_zones.id')
            ->where('agent_zone_assignments.state_manager_id', Auth::id())
            ->pluck('state_manager_zones.name', 'agent_zone_assignments.agent_id')
            ->toArray();
    }

    private function assignAgentZone(int $agentId, ?int $zoneId): void
    {
        if (!Schema::hasTable('agent_zone_assignments')) {
            return;
        }

        DB::table('agent_zone_assignments')->updateOrInsert(
            ['state_manager_id' => Auth::id(), 'agent_id' => $agentId],
            ['zone_id' => $zoneId, 'assigned_at' => now(), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    private function agentsWithSales(array $agentIds): int
    {
        if (!$agentIds || !Schema::hasTable('subscriptions')) {
            return 0;
        }

        return DB::table('subscriptions')
            ->whereIn('deployed_by', $agentIds)
            ->whereRaw("LOWER(COALESCE(payment_status, '')) = 'paid'")
            ->distinct('deployed_by')
            ->count('deployed_by');
    }

    private function zonePerformance($agentRows)
    {
        return $agentRows->groupBy('zone')->map(function ($rows, $zone) {
            return [
                'zone' => $zone ?: '-',
                'agents' => $rows->count(),
                'revenue' => $rows->sum('sales'),
                'leads' => $rows->sum('leads'),
            ];
        })->values();
    }

    private function hotLeads(array $agentIds)
    {
        if (!Schema::hasTable('agent_leads')) {
            return collect();
        }

        return AgentLead::query()
            ->with('agent')
            ->whereIn('agent_id', $agentIds)
            ->whereIn('status', ['interested', 'meeting_scheduled', 'negotiating', 'awaiting_payment'])
            ->latest()
            ->limit(10)
            ->get();
    }
}
