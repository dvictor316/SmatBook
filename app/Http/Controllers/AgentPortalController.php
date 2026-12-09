<?php

namespace App\Http\Controllers;

use App\Models\AgentActivity;
use App\Models\AgentLead;
use App\Models\Company;
use App\Models\DeploymentManager;
use App\Models\DeploymentManagerPayout;
use App\Models\Plan;
use App\Support\DeploymentCommissionPayoutService;
use App\Support\PartnerLocationRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AgentPortalController extends Controller
{
    public function __construct(
        private readonly DeploymentCommissionPayoutService $deploymentCommissionPayouts
    ) {
    }

    public function dashboard(): View
    {
        $user = Auth::user();
        $stats = $this->agentStats($user->id);
        $subscriptions = $this->upsellSubscriptions($user->id, $this->agentCompanyIds($user->id));
        $recentLeads = Schema::hasTable('agent_leads')
            ? $this->leadQuery($user->id)->latest()->limit(5)->get()
            : collect();
        $inactiveCustomers = $this->inactiveCustomers($user->id)->take(5);
        $trialSubscriptions = $subscriptions
            ->filter(fn ($subscription) => $subscription->can_pay_early && $subscription->company_id > 0)
            ->take(8)
            ->values();
        $recentTransactions = $subscriptions
            ->filter(fn ($subscription) => $subscription->payment_status === 'paid')
            ->take(10)
            ->values();

        return view('agent.dashboard', compact(
            'user',
            'stats',
            'recentLeads',
            'inactiveCustomers',
            'trialSubscriptions',
            'recentTransactions'
        ));
    }

    public function leads(Request $request): View
    {
        $user = Auth::user();
        if (!Schema::hasTable('agent_leads')) {
            $leads = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve());
            $stats = $this->agentStats($user->id);
            $categories = $this->leadCategories();
            $statuses = $this->leadStatuses();
            $sources = $this->leadSources();

            return view('agent.leads', compact('user', 'leads', 'stats', 'categories', 'statuses', 'sources'));
        }

        $query = $this->leadQuery($user->id);

        if ($search = trim((string) $request->query('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('business_name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($type = $request->query('type')) {
            if (in_array($type, ['personal', 'company', 'state_manager'], true)) {
                $query->where('lead_type', $type);
            }
        }

        if ($status = $request->query('status')) {
            if ($status !== 'all') {
                $query->where('status', $status);
            }
        }

        match ($request->query('sort')) {
            'oldest' => $query->oldest(),
            'activity' => $query->orderByDesc('last_activity_at')->latest(),
            default => $query->orderByRaw("FIELD(priority, 'hot', 'high', 'normal', 'low')")->latest(),
        };

        $leads = $query->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $stats = $this->agentStats($user->id);
        $categories = $this->leadCategories();
        $statuses = $this->leadStatuses();
        $sources = $this->leadSources();

        return view('agent.leads', compact('user', 'leads', 'stats', 'categories', 'statuses', 'sources'));
    }

    public function findNearby(): View
    {
        return view('agent.find-nearby', [
            'user' => Auth::user(),
            'categories' => $this->leadCategories(),
            'dailyLimit' => 7,
            'usedToday' => Schema::hasTable('agent_activities')
                ? AgentActivity::where('agent_id', Auth::id())->where('type', 'nearby_search')->whereDate('created_at', today())->count()
                : 0,
            'countryOptions' => PartnerLocationRepository::countryOptions(),
        ]);
    }

    public function storeLead(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'business_name' => ['required', 'string', 'max:190'],
            'business_category' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'string', 'max:80'],
            'source' => ['nullable', 'string', 'max:80'],
            'lead_type' => ['nullable', 'in:personal,company,state_manager'],
            'priority' => ['nullable', 'in:low,normal,high,hot'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        if (!Schema::hasTable('agent_leads')) {
            return back()->with('error', 'Agent lead storage is not ready yet. Please run migrations first.');
        }

        $data['agent_id'] = Auth::id();
        $data['status'] = $data['status'] ?? 'new';
        $data['source'] = $data['source'] ?? 'manual';
        $data['lead_type'] = $data['lead_type'] ?? 'personal';
        $data['priority'] = $data['priority'] ?? 'normal';
        $data['last_activity_at'] = now();
        if (Schema::hasColumn('agent_leads', 'state_manager_id')) {
            $data['state_manager_id'] = Auth::user()?->state_manager_id;
        }

        $lead = AgentLead::create($data);

        $this->recordActivity($lead->id, 'system', 'Created as ' . str_replace('_', ' ', $lead->lead_type) . ' lead.', null);

        return back()->with('success', 'Lead added successfully.');
    }

    public function updateLead(Request $request, AgentLead $lead): RedirectResponse
    {
        $this->abortUnlessOwner($lead);

        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:80'],
            'priority' => ['nullable', 'in:low,normal,high,hot'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (($data['status'] ?? null) === 'converted' && !$lead->converted_at) {
            $data['converted_at'] = now();
        }

        $data['last_activity_at'] = now();
        $lead->update($data);
        $this->recordActivity($lead->id, 'system', 'Lead updated.', $data['notes'] ?? null);

        return back()->with('success', 'Lead updated.');
    }

    public function destroyLead(AgentLead $lead): RedirectResponse
    {
        $this->abortUnlessOwner($lead);
        $lead->delete();

        return back()->with('success', 'Lead deleted.');
    }

    public function performance(): View
    {
        $user = Auth::user();
        $stats = $this->agentStats($user->id);
        $heatmap = $this->activityHeatmap($user->id);

        return view('agent.performance', compact('user', 'stats', 'heatmap'));
    }

    public function earnings(): View
    {
        $user = Auth::user();
        $stats = $this->agentStats($user->id);
        $manager = DeploymentManager::where('user_id', $user->id)->first();
        $commissions = Schema::hasTable('deployment_commissions')
            ? DB::table('deployment_commissions')->where('manager_id', $user->id)->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString()
            : collect();
        $payoutSummary = $this->deploymentCommissionPayouts->summaryForManager($user->id);
        $paystackBanks = $this->deploymentCommissionPayouts->paystackBanks();
        $recentPayouts = Schema::hasTable('deployment_manager_payouts')
            ? DeploymentManagerPayout::query()->where('manager_id', $user->id)->latest()->limit(8)->get()
            : collect();

        $stats = array_merge($stats, [
            'available_commissions' => (float) ($payoutSummary['available'] ?? 0),
            'processing_commissions' => (float) ($payoutSummary['processing'] ?? 0),
            'failed_payouts' => (float) ($payoutSummary['failed'] ?? 0),
        ]);
        $retryablePayout = $payoutSummary['retryable_payout'] ?? null;

        return view('agent.earnings', compact(
            'user',
            'stats',
            'commissions',
            'manager',
            'paystackBanks',
            'recentPayouts',
            'retryablePayout'
        ));
    }

    private function savePayoutProfile(Request $request): DeploymentManager
    {
        $validated = $request->validate([
            'payout_bank_name' => 'required|string|max:191',
            'payout_bank_code' => 'nullable|string|max:50',
            'payout_account_name' => 'required|string|max:191',
            'payout_account_number' => 'required|string|max:100',
            'payout_provider' => 'required|in:paystack,flutterwave',
            'minimum_payout_amount' => 'nullable|numeric|min:0',
            'auto_payout_enabled' => 'nullable|boolean',
        ]);

        $manager = DeploymentManager::query()->firstOrCreate(
            ['user_id' => Auth::id()],
            ['status' => 'active', 'deployment_limit' => 100, 'commission_rate' => 35]
        );
        $bank = $this->deploymentCommissionPayouts->resolvePaystackBank(
            $validated['payout_bank_code'] ?? null,
            $validated['payout_bank_name'] ?? null
        );

        if (!$bank || empty($bank['code'])) {
            throw ValidationException::withMessages([
                'payout_bank_code' => 'Select a supported Paystack bank before requesting payouts.',
            ]);
        }

        $providerChanged = strtolower((string) ($manager->payout_provider ?? '')) !== strtolower((string) $validated['payout_provider']);
        $bankChanged = (string) ($manager->payout_account_number ?? '') !== (string) $validated['payout_account_number']
            || (string) ($manager->payout_bank_code ?? '') !== (string) ($bank['code'] ?? '');

        $manager->update([
            'payout_bank_name' => $bank['name'],
            'payout_bank_code' => $bank['code'],
            'payout_account_name' => $validated['payout_account_name'],
            'payout_account_number' => $validated['payout_account_number'],
            'payout_provider' => $validated['payout_provider'],
            'minimum_payout_amount' => $validated['minimum_payout_amount'] ?? ($manager->minimum_payout_amount ?? 5000),
            'auto_payout_enabled' => Auth::user()->hasRole('agent') || $request->boolean('auto_payout_enabled'),
            'payout_status' => 'configured',
            'payout_recipient_code' => ($providerChanged || $bankChanged) ? null : $manager->payout_recipient_code,
        ]);

        return $manager;
    }

    public function updatePayoutProfile(Request $request): RedirectResponse
    {
        $manager = $this->savePayoutProfile($request);

        try {
            $resumedPayout = $this->deploymentCommissionPayouts->retryManualReviewPayoutForManager($manager->user_id, Auth::id());
            if ($resumedPayout) {
                return back()->with(
                    $resumedPayout->status === 'failed' ? 'error' : 'success',
                    $resumedPayout->status === 'failed'
                        ? ($resumedPayout->failure_reason ?: 'Payout could not be sent. Confirm the bank details and try again.')
                        : 'Payout profile updated and the existing payout request has resumed.'
                );
            }

            if ($manager->auto_payout_enabled) {
                $payout = $this->deploymentCommissionPayouts->attemptAutoPayout($manager->user_id);
                if ($payout) {
                    if ($payout->status === 'failed') {
                        return back()->with('error', $payout->failure_reason ?: 'Bank transfer failed. Please check your payout details.');
                    }
                    if ($payout->status === 'manual_review') {
                        return back()->with('info', $payout->failure_reason ?: 'Your bank transfer needs review.');
                    }

                    return back()->with('success', 'Bank details saved. Your automatic bank payout has been submitted.');
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Agent auto payout did not run after payout profile update.', [
                'agent_id' => $manager->user_id,
                'error' => $e->getMessage(),
            ]);
        }

        return back()->with('success', 'Payout profile updated successfully.');
    }

    public function requestPayout(Request $request): RedirectResponse
    {
        if ($request->has('payout_bank_code')) {
            $this->savePayoutProfile($request);
        }

        $payout = $this->deploymentCommissionPayouts->retryManualReviewPayoutForManager(Auth::id(), Auth::id())
            ?: $this->deploymentCommissionPayouts->createPayoutForManager(Auth::id(), false, Auth::id());

        if (!$payout) {
            $summary = $this->deploymentCommissionPayouts->summaryForManager(Auth::id());
            if (!empty($summary['retryable_payout'])) {
                return back()->with('error', 'Save a valid bank and account number to resume this payout request.');
            }

            return back()->with('error', 'No eligible commission is currently available for payout.');
        }

        if ($payout->status === 'manual_review') {
            return back()->with('info', 'Save a supported bank and valid account number to resume this payout.');
        }

        if ($payout->status === 'failed') {
            return back()->with('error', $payout->failure_reason ?: 'Paystack could not process this payout. Confirm the bank details and try again.');
        }

        return back()->with('success', 'Payout request sent to Paystack successfully.');
    }

    public function knowledgeBase(): View
    {
        return view('agent.knowledge-base', [
            'user' => Auth::user(),
            'modules' => [
                ['title' => 'Lead Playbook', 'body' => 'Qualification, follow-up rhythm, and closing cues for field agents.', 'tag' => 'Sales'],
                ['title' => 'Free Trial Guide', 'body' => 'How to position trials, set expectations, and convert after activation.', 'tag' => 'Trials'],
                ['title' => 'Find Nearby Workflow', 'body' => 'Use category searches and save strong prospects as leads.', 'tag' => 'Geo'],
            ],
        ]);
    }

    public function contentHub(): View
    {
        return view('agent.content-hub', [
            'user' => Auth::user(),
            'assets' => [
                ['title' => 'WhatsApp Pitch', 'type' => 'Message', 'accent' => 'green'],
                ['title' => 'SME Onboarding Flyer', 'type' => 'PDF', 'accent' => 'blue'],
                ['title' => 'Demo Checklist', 'type' => 'Checklist', 'accent' => 'amber'],
            ],
        ]);
    }

    public function upsellCenter(): View
    {
        $user = Auth::user();
        $stats = $this->agentStats($user->id);
        $companyIds = $this->agentCompanyIds($user->id);
        $subscriptions = $this->upsellSubscriptions($user->id, $companyIds);
        $planCards = Plan::marketingCardCatalog();
        $pipeline = $this->upsellPipelineSnapshot($user->id);
        $opportunities = $this->upsellOpportunities($subscriptions, $pipeline, $planCards);

        return view('agent.upsell-center', [
            'user' => $user,
            'stats' => $stats,
            'subscriptions' => $subscriptions,
            'planCards' => $planCards,
            'pipeline' => $pipeline,
            'opportunities' => $opportunities,
        ]);
    }

    private function leadQuery(int $agentId)
    {
        if (!Schema::hasTable('agent_leads')) {
            return AgentLead::query()->whereRaw('1 = 0');
        }

        return AgentLead::query()->where('agent_id', $agentId);
    }

    private function agentStats(int $agentId): array
    {
        $hasLeadTable = Schema::hasTable('agent_leads');
        $leadBase = $hasLeadTable ? $this->leadQuery($agentId) : null;
        $totalLeads = $hasLeadTable ? (clone $leadBase)->count() : 0;
        $convertedLeads = $hasLeadTable
            ? (clone $leadBase)
                ->where(function ($query) {
                    $query->whereNotNull('converted_at')->orWhere('status', 'converted');
                })
                ->count()
            : 0;
        $hotLeads = $hasLeadTable ? (clone $leadBase)->whereIn('status', ['interested', 'meeting_scheduled', 'negotiating', 'awaiting_payment'])->count() : 0;
        $newThisMonth = $hasLeadTable ? (clone $leadBase)->whereMonth('created_at', now()->month)->whereYear('created_at', now()->year)->count() : 0;
        $totalBusinesses = $hasLeadTable ? (clone $leadBase)->whereIn('lead_type', ['company', 'state_manager'])->count() : 0;
        $leadConversion = $totalLeads > 0 ? round(($convertedLeads / $totalLeads) * 100, 1) : 0;

        $companyIds = $this->agentCompanyIds($agentId);
        $subscriptionSummary = $this->subscriptionSummary($agentId, $companyIds);
        $commissionSummary = $this->commissionSummary($agentId);
        $activityCount = Schema::hasTable('agent_activities')
            ? AgentActivity::where('agent_id', $agentId)->where('created_at', '>=', now()->subDays(30))->count()
            : 0;

        $salesVolume = $subscriptionSummary['sales_volume'];
        $target = 50000000;
        $xp = min(1000, (int) ($totalLeads * 35 + $convertedLeads * 120 + floor($salesVolume / 1000) + $activityCount * 5));
        $rank = $xp >= 700 ? 'New Star' : ($xp >= 200 ? 'Starter' : '-');
        $score = min(100, round(($leadConversion * 0.45) + (($xp / 1000) * 35) + min(20, $activityCount), 1));
        $activeCustomers = max($convertedLeads, $subscriptionSummary['active']);
        $inactiveCustomers = max(0, $totalBusinesses + $convertedLeads - $activeCustomers);
        $customerTotal = max(1, $activeCustomers + $inactiveCustomers);
        $remainingToTarget = max(0, $target - $salesVolume);
        $pipelineBreakdown = $this->leadPipelineBreakdown($agentId, $leadBase);
        $salesTrend = $this->monthlySalesTrend($agentId, $companyIds);
        $largestSalesMonth = collect($salesTrend)->max('amount') ?: 0;

        return [
            'total_leads' => $totalLeads,
            'converted_leads' => $convertedLeads,
            'hot_leads' => $hotLeads,
            'total_businesses' => $totalBusinesses + count($companyIds),
            'new_businesses' => $newThisMonth,
            'free_trials' => $subscriptionSummary['trials'],
            'sales_volume' => $salesVolume,
            'target' => $target,
            'target_percent' => $target > 0 ? min(100, round(($salesVolume / $target) * 100)) : 0,
            'remaining_to_target' => $remainingToTarget,
            'paid_commissions' => $commissionSummary['paid'],
            'pending_commissions' => $commissionSummary['pending'],
            'xp' => $xp,
            'rank' => $rank,
            'next_rank' => $xp >= 700 ? 'Pro Closer' : 'New Star',
            'lead_conversion' => $leadConversion,
            'retention' => round(($activeCustomers / $customerTotal) * 100),
            'churn' => round(($inactiveCustomers / $customerTotal) * 100),
            'active_customers' => $activeCustomers,
            'inactive_customers' => $inactiveCustomers,
            'performance_score' => $score,
            'activity_count' => $activityCount,
            'pipeline_breakdown' => $pipelineBreakdown,
            'sales_trend' => $salesTrend,
            'largest_sales_month' => $largestSalesMonth,
        ];
    }

    private function agentCompanyIds(int $agentId): array
    {
        $ids = collect();

        if (Schema::hasTable('deployment_companies') && Schema::hasColumn('deployment_companies', 'manager_id')) {
            $ids = $ids->merge(DB::table('deployment_companies')->where('manager_id', $agentId)->pluck('company_id'));
        }

        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'deployed_by')) {
            $ids = $ids->merge(Company::query()->where('deployed_by', $agentId)->pluck('id'));
        }

        if (Schema::hasTable('agent_leads') && Schema::hasColumn('agent_leads', 'company_id')) {
            $ids = $ids->merge(AgentLead::query()->where('agent_id', $agentId)->whereNotNull('company_id')->pluck('company_id'));
        }

        return $ids->filter()->unique()->values()->map(fn ($id) => (int) $id)->all();
    }

    private function subscriptionSummary(int $agentId, array $companyIds): array
    {
        if (!Schema::hasTable('subscriptions')) {
            return ['trials' => 0, 'active' => 0, 'sales_volume' => 0.0];
        }

        $hasDeployedBy = Schema::hasColumn('subscriptions', 'deployed_by');
        if (!$hasDeployedBy && $companyIds === []) {
            return ['trials' => 0, 'active' => 0, 'sales_volume' => 0.0];
        }

        $query = DB::table('subscriptions');
        $query->where(function ($q) use ($agentId, $companyIds) {
            if (Schema::hasColumn('subscriptions', 'deployed_by')) {
                $q->where('deployed_by', $agentId);
            }
            if ($companyIds && Schema::hasColumn('subscriptions', 'company_id')) {
                $q->orWhereIn('company_id', $companyIds);
            }
        });

        $rows = $query->get();

        return [
            'trials' => $rows->filter(fn ($row) => str_contains(strtolower((string) ($row->status ?? '')), 'trial'))->count(),
            'active' => $rows->filter(fn ($row) => in_array(strtolower((string) ($row->status ?? '')), ['active', 'paid'], true))->count(),
            'sales_volume' => (float) $rows->filter(fn ($row) => strtolower((string) ($row->payment_status ?? '')) === 'paid')->sum('amount'),
        ];
    }

    private function commissionSummary(int $agentId): array
    {
        if (!Schema::hasTable('deployment_commissions')) {
            return ['paid' => 0.0, 'pending' => 0.0];
        }

        $rows = DB::table('deployment_commissions')->where('manager_id', $agentId)->get();
        $amountFor = fn ($row) => (float) ($row->commission_amount ?? $row->amount ?? 0);

        return [
            'paid' => (float) $rows->where('status', 'paid')->sum($amountFor),
            'pending' => (float) $rows->where('status', 'pending')->sum($amountFor),
        ];
    }

    private function upsellSubscriptions(int $agentId, array $companyIds): Collection
    {
        if (!Schema::hasTable('subscriptions')) {
            return collect();
        }

        $hasDeployedBy = Schema::hasColumn('subscriptions', 'deployed_by');
        if (!$hasDeployedBy && $companyIds === []) {
            return collect();
        }

        $query = DB::table('subscriptions');
        $query->where(function ($q) use ($agentId, $companyIds) {
            if (Schema::hasColumn('subscriptions', 'deployed_by')) {
                $q->where('deployed_by', $agentId);
            }
            if ($companyIds && Schema::hasColumn('subscriptions', 'company_id')) {
                $q->orWhereIn('company_id', $companyIds);
            }
        });

        $columns = [
            'id',
            'company_id',
            'plan',
            'amount',
            'billing_cycle',
            'status',
            'payment_status',
            'end_date',
            'created_at',
            'payment_reference',
            'transaction_reference',
            'payment_gateway',
            'paid_at',
            'payment_date',
        ];
        if (Schema::hasColumn('subscriptions', 'plan_name')) {
            $columns[] = 'plan_name';
        }

        $rows = $query
            ->select($columns)
            ->latest('created_at')
            ->get();
        $companyNames = Schema::hasTable('companies')
            ? Company::withoutGlobalScope('tenant')
                ->whereIn('id', $rows->pluck('company_id')->filter()->unique())
                ->pluck('name', 'id')
            : collect();

        return $rows->map(function ($row) use ($companyNames) {
            $label = (string) ($row->plan_name ?? $row->plan ?? 'Basic');
            $tier = Plan::normalizeTier($label);
            $status = strtolower((string) ($row->status ?? 'pending'));
            $paymentStatus = strtolower((string) ($row->payment_status ?? 'unpaid'));
            $endDate = $row->end_date;
            $canPayEarly = $status === 'trial'
                && $paymentStatus === 'free'
                && (! $endDate || ! Carbon::parse($endDate)->endOfDay()->isPast());

            return (object) [
                'id' => (int) ($row->id ?? 0),
                'company_id' => (int) ($row->company_id ?? 0),
                'company_name' => $companyNames->get((int) ($row->company_id ?? 0), 'Customer'),
                'plan_label' => $label,
                'tier' => $tier,
                'suggested_upgrade' => Plan::suggestedUpgradeForTier($tier),
                'amount' => (float) ($row->amount ?? 0),
                'billing_cycle' => strtolower((string) ($row->billing_cycle ?? 'yearly')),
                'status' => $status,
                'payment_status' => $paymentStatus,
                'end_date' => $row->end_date,
                'transaction_reference' => $row->transaction_reference ?? null,
                'payment_reference' => $row->payment_reference ?? null,
                'paid_at' => $row->paid_at ?? null,
                'payment_date' => $row->payment_date ?? null,
                'can_pay_early' => $canPayEarly,
                'created_at' => $row->created_at,
            ];
        });
    }

    private function upsellPipelineSnapshot(int $agentId): array
    {
        if (!Schema::hasTable('agent_leads')) {
            return [
                'awaiting_payment' => 0,
                'negotiating' => 0,
                'interested' => 0,
                'converted' => 0,
            ];
        }

        $rows = AgentLead::query()
            ->where('agent_id', $agentId)
            ->select('status')
            ->get();

        return [
            'awaiting_payment' => $rows->where('status', 'awaiting_payment')->count(),
            'negotiating' => $rows->where('status', 'negotiating')->count(),
            'interested' => $rows->where('status', 'interested')->count(),
            'converted' => $rows->filter(fn ($lead) => $lead->status === 'converted')->count(),
        ];
    }

    private function upsellOpportunities(Collection $subscriptions, array $pipeline, array $planCards): array
    {
        $trials = $subscriptions->filter(fn ($subscription) => str_contains($subscription->status, 'trial'))->count();
        $starter = $subscriptions->where('tier', 'starter')->count();
        $basic = $subscriptions->where('tier', 'basic')->count();
        $professional = $subscriptions->where('tier', 'professional')->count();
        $expiringSoon = $subscriptions->filter(function ($subscription) {
            if (empty($subscription->end_date)) {
                return false;
            }

            $endDate = \Illuminate\Support\Carbon::parse((string) $subscription->end_date);

            return $endDate->isFuture() && $endDate->lte(now()->addDays(14));
        })->count();

        return [
            [
                'title' => 'Trial Conversion Push',
                'count' => $trials + ($pipeline['interested'] ?? 0),
                'accent' => 'blue',
                'cta' => 'Turn active trials and interested leads into paid plans this week.',
            ],
            [
                'title' => 'Starter To Basic',
                'count' => $starter,
                'accent' => 'amber',
                'cta' => 'Position invoicing, purchases, and core reporting for single-counter businesses ready to grow.',
                'plan' => $planCards['basic']['label'] ?? 'Basic Core',
            ],
            [
                'title' => 'Basic To Pro',
                'count' => $basic,
                'accent' => 'purple',
                'cta' => 'Upsell teams that need branch workflows, advanced inventory, and stronger controls.',
                'plan' => $planCards['pro']['label'] ?? 'Pro Engine',
            ],
            [
                'title' => 'Pro To Enterprise',
                'count' => $professional + $expiringSoon,
                'accent' => 'green',
                'cta' => 'Target maturing customers with compliance, payroll, and enterprise reporting needs.',
                'plan' => $planCards['enterprise']['label'] ?? 'Institutional',
            ],
        ];
    }

    private function inactiveCustomers(int $agentId): Collection
    {
        if (!Schema::hasTable('agent_leads')) {
            return collect();
        }

        return AgentLead::query()
            ->where('agent_id', $agentId)
            ->where(function ($query) {
                $query->whereNull('last_activity_at')->orWhere('last_activity_at', '<', now()->subDays(30));
            })
            ->latest()
            ->get();
    }

    private function leadPipelineBreakdown(int $agentId, $leadBase): array
    {
        if (!Schema::hasTable('agent_leads') || !$leadBase) {
            return [];
        }

        $rows = (clone $leadBase)->select('status')->get();
        $statuses = [
            'new' => 'New',
            'interested' => 'Interested',
            'negotiating' => 'Negotiating',
            'awaiting_payment' => 'Awaiting Payment',
            'converted' => 'Converted',
        ];

        $max = 1;
        $items = [];
        foreach ($statuses as $key => $label) {
            $count = $rows->where('status', $key)->count();
            $max = max($max, $count);
            $items[] = [
                'key' => $key,
                'label' => $label,
                'count' => $count,
            ];
        }

        return array_map(function (array $item) use ($max) {
            $item['percent'] = (int) round(($item['count'] / $max) * 100);

            return $item;
        }, $items);
    }

    private function monthlySalesTrend(int $agentId, array $companyIds): array
    {
        $months = collect(range(5, 0))->map(fn (int $offset) => now()->subMonths($offset)->startOfMonth())
            ->push(now()->startOfMonth())
            ->values();

        if (!Schema::hasTable('subscriptions')) {
            return $months->map(fn (Carbon $month) => [
                'label' => $month->format('M'),
                'amount' => 0.0,
            ])->all();
        }

        $query = DB::table('subscriptions');
        $query->where(function ($q) use ($agentId, $companyIds) {
            if (Schema::hasColumn('subscriptions', 'deployed_by')) {
                $q->where('deployed_by', $agentId);
            }
            if ($companyIds && Schema::hasColumn('subscriptions', 'company_id')) {
                $q->orWhereIn('company_id', $companyIds);
            }
        });

        $rows = $query
            ->select(['amount', 'payment_status', 'created_at'])
            ->where('created_at', '>=', $months->first()->copy()->startOfMonth())
            ->get();

        return $months->map(function (Carbon $month) use ($rows) {
            $amount = (float) $rows
                ->filter(function ($row) use ($month) {
                    if (strtolower((string) ($row->payment_status ?? '')) !== 'paid' || empty($row->created_at)) {
                        return false;
                    }

                    $createdAt = Carbon::parse((string) $row->created_at);

                    return $createdAt->year === $month->year && $createdAt->month === $month->month;
                })
                ->sum('amount');

            return [
                'label' => $month->format('M'),
                'amount' => $amount,
            ];
        })->all();
    }

    private function activityHeatmap(int $agentId): array
    {
        $days = collect(range(41, 0))->map(function ($offset) use ($agentId) {
            $date = now()->subDays($offset);
            $count = Schema::hasTable('agent_activities')
                ? AgentActivity::where('agent_id', $agentId)->whereDate('created_at', $date->toDateString())->count()
                : 0;

            return ['date' => $date->format('M j'), 'count' => $count, 'level' => min(4, $count)];
        });

        return $days->values()->all();
    }

    private function recordActivity(int $leadId, string $type, string $title, ?string $body): void
    {
        if (!Schema::hasTable('agent_activities')) {
            return;
        }

        AgentActivity::create([
            'agent_id' => Auth::id(),
            'agent_lead_id' => $leadId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'status' => 'completed',
            'completed_at' => now(),
        ]);
    }

    private function abortUnlessOwner(AgentLead $lead): void
    {
        abort_unless((int) $lead->agent_id === (int) Auth::id(), 403);
    }

    private function leadCategories(): array
    {
        return ['Stores', 'Supermarkets', 'Pharmacies', 'Hospitals', 'Restaurants', 'Banks', 'Fuel Stations', 'Schools', 'Hotels', 'Salon', 'Electronics', 'Fashion', 'Education', 'Automotive', 'Real Estate'];
    }

    private function leadStatuses(): array
    {
        return ['new', 'interested', 'meeting_scheduled', 'demo_completed', 'negotiating', 'awaiting_payment', 'converted', 'lost'];
    }

    private function leadSources(): array
    {
        return ['social_media', 'referral', 'cold_call', 'walk_in', 'website', 'find_nearby', 'other'];
    }

}
