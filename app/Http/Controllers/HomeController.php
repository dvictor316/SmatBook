<?php

namespace App\Http\Controllers;

use App\Models\{Company, Subscription, User, DeploymentManager, Domain};
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Support\SystemEventMailer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\{Auth, Cache, DB, Http, Log, Schema, Storage, Hash};
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Validation\Rule;

class HomeController extends Controller
{
    public function contactMessages()
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $messages = \App\Models\EmailAuditLog::where('event_type', 'Website Contact')->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();
        return view('Support.contact-messages', compact('messages'));
    }

    public function deleteContactMessage($id)
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        \App\Models\EmailAuditLog::where('event_type', 'Website Contact')->findOrFail($id)->delete();
        return redirect()->route('contact-messages')->with('success', 'Contact message deleted.');
    }

    private function replaceUserMedia(User $user, string $field, \Illuminate\Http\UploadedFile $file, string $directory): void
    {
        $existingPath = trim((string) ($user->{$field} ?? ''));
        if ($existingPath !== '' && Storage::disk('public')->exists($existingPath)) {
            Storage::disk('public')->delete($existingPath);
        }

        $user->{$field} = $file->store($directory, 'public');
    }

    private function onlyExistingQuotationColumns(array $payload): array
    {
        if (!Schema::hasTable('quotations')) {
            return $payload;
        }

        return collect($payload)
            ->filter(fn ($value, $column) => Schema::hasColumn('quotations', $column))
            ->all();
    }

    private function normalizeDateInput(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (['d-m-Y', 'Y-m-d', 'd/m/Y', 'm/d/Y'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->toDateString();
            } catch (\Throwable $e) {
            }
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function generateUniqueQuotationId(): string
    {
        do {
            $candidate = 'QTN-' . now()->format('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        } while (Quotation::where('quotation_id', $candidate)->exists());

        return $candidate;
    }

    private function quotationQuery()
    {
        $query = Quotation::with('customer');
        $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
        $userId = (int) (Auth::id() ?? 0);
        $branchId = trim((string) session('active_branch_id', ''));
        $branchName = trim((string) session('active_branch_name', ''));

        if ($companyId > 0 && Schema::hasColumn('quotations', 'company_id')) {
            $query->where(function ($tenant) use ($companyId, $userId) {
                $tenant->where('quotations.company_id', $companyId)
                    ->orWhere(function ($legacy) use ($userId) {
                        $legacy->whereNull('quotations.company_id')
                            ->where('quotations.user_id', $userId);
                    });
                });
        } elseif ($companyId > 0 && Schema::hasTable('customers')) {
            $query->whereHas('customer', function ($sub) use ($companyId) {
                if (Schema::hasColumn('customers', 'company_id')) {
                    $sub->where('customers.company_id', $companyId);
                }
            });
        }

        $user = Auth::user();
        if ($user && Schema::hasColumn('quotations', 'user_id')
            && !$user->hasPermissionTo('sales.quotations.view_all')
            && !$user->hasPermissionTo('sales.quotations.view')
            && $user->hasPermissionTo('sales.quotations.view_own')) {
            $query->where('quotations.user_id', $user->id);
        }

        $hasQuotationBranch = ($branchId !== '' && Schema::hasColumn('quotations', 'branch_id'))
            || ($branchName !== '' && Schema::hasColumn('quotations', 'branch_name'));
        $hasCustomerBranch = Schema::hasTable('customers')
            && (($branchId !== '' && Schema::hasColumn('customers', 'branch_id'))
                || ($branchName !== '' && Schema::hasColumn('customers', 'branch_name')));
        if (($branchId !== '' || $branchName !== '') && ($hasQuotationBranch || $hasCustomerBranch)) {
            $query->where(function ($branches) use ($branchId, $branchName, $hasQuotationBranch, $hasCustomerBranch) {
                if ($hasQuotationBranch) {
                    $branches->where(function ($sub) use ($branchId, $branchName) {
                    if ($branchId !== '' && Schema::hasColumn('quotations', 'branch_id')) {
                        $sub->where('quotations.branch_id', $branchId);
                    }
                    if ($branchName !== '' && Schema::hasColumn('quotations', 'branch_name')) {
                        $method = ($branchId !== '' && Schema::hasColumn('quotations', 'branch_id')) ? 'orWhere' : 'where';
                        $sub->{$method}('quotations.branch_name', $branchName);
                    }
                    });
                }
                if ($hasCustomerBranch) {
                    $customerBranchFilter = function ($sub) use ($branchId, $branchName) {
                        if ($branchId !== '' && Schema::hasColumn('customers', 'branch_id')) {
                            $sub->where('customers.branch_id', $branchId);
                        }
                        if ($branchName !== '' && Schema::hasColumn('customers', 'branch_name')) {
                            $method = ($branchId !== '' && Schema::hasColumn('customers', 'branch_id')) ? 'orWhere' : 'where';
                            $sub->{$method}('customers.branch_name', $branchName);
                        }
                    };
                    if ($hasQuotationBranch) {
                        $branches->orWhereHas('customer', $customerBranchFilter);
                    } else {
                        $branches->whereHas('customer', $customerBranchFilter);
                    }
                }
            });
        }

        return $query;
    }

    private function findScopedQuotation($id): Quotation
    {
        return $this->quotationQuery()->findOrFail($id);
    }

    private function quotationItems(Quotation $quotation): array
    {
        $items = json_decode((string) ($quotation->items_json ?? '[]'), true);
        return is_array($items) ? array_values($items) : [];
    }

    private function normalizedQuotationConversionItems(Quotation $quotation): array
    {
        return collect($this->quotationItems($quotation))
            ->map(function ($item) {
                $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 1);
                $rate = (float) ($item['rate'] ?? $item['unit_price'] ?? 0);
                $discount = (float) ($item['discount'] ?? 0);
                $tax = (float) ($item['tax'] ?? 0);
                $amount = (float) ($item['amount'] ?? max(0, ($qty * $rate) - $discount + $tax));

                return [
                    'product_id' => !empty($item['product_id']) ? (int) $item['product_id'] : '',
                    'name' => $item['name'] ?? $item['product_name'] ?? '',
                    'price_level' => $item['price_level'] ?? $item['price_source'] ?? 'retail',
                    'price_list_id' => $item['price_list_id'] ?? null,
                    'qty' => max(1, $qty),
                    'rate' => number_format($rate, 2, '.', ''),
                    'discount' => $discount,
                    'tax' => $tax,
                    'amount' => $amount,
                ];
            })
            ->filter(fn ($item) => !empty($item['product_id']) || trim((string) ($item['name'] ?? '')) !== '')
            ->values()
            ->all();
    }

    private function quotationInvoicePrefill(Quotation $quotation): array
    {
        $issueDate = $quotation->issue_date ? Carbon::parse($quotation->issue_date)->format('d-m-Y') : now()->format('d-m-Y');
        $expiryDate = $quotation->expiry_date ? Carbon::parse($quotation->expiry_date)->format('d-m-Y') : now()->addDays(7)->format('d-m-Y');

        return [
            'customer_id' => $quotation->customer_id,
            'invoice_date' => $issueDate,
            'due_date' => $expiryDate,
            'price_list_id' => $quotation->price_list_id ?? null,
            'description' => trim("Converted from Quotation " . ($quotation->quotation_id ?? ('#' . $quotation->id)) . ".\n\n" . (string) ($quotation->description ?? $quotation->note ?? '')),
            'items' => $this->normalizedQuotationConversionItems($quotation),
        ];
    }

    private function quotationIsConverted(Quotation $quotation): bool
    {
        $status = strtolower(trim((string) ($quotation->status ?? '')));

        return str_contains($status, 'converted')
            || filled($quotation->converted_to_type ?? null)
            || filled($quotation->converted_sale_id ?? null)
            || filled($quotation->converted_receipt_no ?? null)
            || filled($quotation->converted_at ?? null);
    }

    private function quotationConversionLockedResponse(Quotation $quotation)
    {
        $reference = $quotation->converted_receipt_no
            ? ' Receipt: ' . $quotation->converted_receipt_no . '.'
            : '';

        return redirect()
            ->route('quotations')
            ->with('error', 'This quotation has already been converted and paid. Further conversion or payment is blocked to prevent duplicate transactions.' . $reference);
    }

    /*
    |--------------------------------------------------------------------------
    | INDEX — Master router for all user types
    |
    | 5 destination types:
    |  1. Super Admin          → /superadmin/dashboard
    |  2. State Manager        → /deployment/dashboard
    |  3. New customer         → /saas/checkout/{id}   (unpaid subscription)
    |  4. Setup-pending tenant → /saas/setup/{id}      (no domain yet)
    |  5. Active tenant        → https://subdomain.smartprobook.com
    |--------------------------------------------------------------------------
    */
    public function index()
    {
        $user = Auth::user();

        if (!$user) {
            Log::warning('Home accessed without authentication');
            return redirect()->route('login');
        }

        Log::info('=== HOME ROUTE ACCESSED ===', [
            'user_id' => $user->id,
            'email'   => $user->email,
            'role'    => $user->role,
        ]);

        if ($this->isTempOpenAccess()) {
            if ($this->isSuperAdmin($user)) {
                if (session('workspace_context') === 'business') {
                    return redirect()->route('workspace.business.dashboard');
                }
                return redirect()->route('super_admin.dashboard');
            }

            if ($this->isStateManager($user)) {
                return $this->handleDeploymentManagerRedirect($user);
            }

            if ($this->isAgent($user)) {
                if (!$this->agentIsApproved($user)) {
                    return redirect()->route('manager.pending.notice');
                }

                return redirect()->route('agent.dashboard');
            }

            return redirect()->route('user.dashboard');
        }

        // ── PRIORITY 1: Check deployment_managers table FIRST ──
        // Must happen before role check — deployment managers may have
        // role='administrator' which would otherwise match super admin.
        $isDeploymentManager = $this->isStateManager($user);

        if ($isDeploymentManager) {
            Log::info('User is DEPLOYMENT MANAGER (found in deployment_managers table)', [
                'user_id' => $user->id,
            ]);
            return $this->handleDeploymentManagerRedirect($user);
        }

        // ── PRIORITY 2: Super Admin ──
        if ($this->isSuperAdmin($user)) {
            Log::info('User is SUPER ADMIN', ['user_id' => $user->id]);
            if (session('workspace_context') === 'business' && (int) session('current_tenant_id', 0) > 0) {
                Log::info('Super admin requested BUSINESS WORKSPACE context', ['user_id' => $user->id]);
                return redirect()->route('workspace.business.dashboard');
            }
            return redirect()->route('super_admin.dashboard');
        }

        // ── PRIORITY 3: Agent Portal ──
        if ($this->isAgent($user)) {
            Log::info('User is AGENT', ['user_id' => $user->id]);
            if (!$this->agentIsApproved($user)) {
                Log::info('→ Agent pending approval', ['user_id' => $user->id]);
                return redirect()->route('manager.pending.notice');
            }

            return redirect()->route('agent.dashboard');
        }

        // ── PRIORITY 4: Regular Tenant ──
        Log::info('User is REGULAR TENANT', ['user_id' => $user->id]);
        return $this->handleRegularUserRedirect($user);
    }

    /*
    |--------------------------------------------------------------------------
    | DEPLOYMENT MANAGER REDIRECT
    |--------------------------------------------------------------------------
    */
    private function handleDeploymentManagerRedirect($user)
    {
        $manager = DeploymentManager::where('user_id', $user->id)->first();

        Log::info('Processing deployment manager', [
            'user_id'     => $user->id,
            'status'      => $manager->status ?? 'no_record',
            'is_verified' => $user->is_verified,
        ]);

        if (!$manager) {
            Log::info('→ Redirecting to verification form');
            return redirect()->route('manager.verification.form');
        }

        $status = strtolower((string) ($manager->status ?? 'pending_info'));

        if ($status === 'pending_info') {
            Log::info('→ Redirecting to verification form');
            return redirect()->route('manager.verification.form');
        }

        // Suspended / Inactive / Rejected → log out
        if (in_array($status, ['suspended', 'inactive', 'rejected'], true)) {
            Log::warning('Manager account restricted', ['status' => $status]);
            Auth::logout();
            return redirect()->route('login')
                ->with('error', 'Your account has been ' . $status . '. Please contact support.');
        }

        // Pending approval
        if ($status === 'pending' || !$user->is_verified) {
            Log::info('→ Manager pending approval');
            return redirect()->route('manager.pending.notice');
        }

        // Active
        if ($status === 'active') {
            Log::info('→ Redirecting to DEPLOYMENT DASHBOARD');
            // Clear any tenant context that may have leaked from a previous client checkout
            session()->forget(['current_tenant_id', 'current_tenant_name']);
            return redirect()->route('deployment.dashboard');
        }

        // Fallback — send back to verification to complete profile
        return redirect()->route('manager.verification.form');
    }

    private function agentIsApproved(User $user): bool
    {
        $status = strtolower((string) ($user->status ?? ''));

        return $status === 'active' && (int) ($user->is_verified ?? 0) === 1;
    }

    /*
    |--------------------------------------------------------------------------
    | REGULAR USER REDIRECT
    |
    | Flow:
    |  no subscription          → /membership-plans
    |  unpaid subscription       → /saas/checkout/{id}   ← handles deployment-created customers
    |  paid but inactive         → /saas/setup/{id}
    |  paid, active, no company  → /saas/setup/{id}
    |  paid, active, has company → https://subdomain.smartprobook.com
    |--------------------------------------------------------------------------
    */
    private function handleRegularUserRedirect($user)
    {
        $status = strtolower((string) ($user->status ?? ''));

        if (in_array($status, ['suspended', 'inactive', 'rejected'], true)) {
            Auth::logout();

            return redirect()->route('login')
                ->with('error', 'Your account is currently ' . $status . '. Please contact support.');
        }

        if ($status === 'pending' || (int) ($user->is_verified ?? 0) !== 1) {
            return redirect()->route('registration.pending.notice');
        }

        $assignedCompany = !empty($user->company_id)
            ? Company::withoutGlobalScope('tenant')->find((int) $user->company_id)
            : null;
        $ownsAssignedWorkspace = $assignedCompany && in_array((int) $user->id, array_filter([
            (int) ($assignedCompany->user_id ?? 0),
            (int) ($assignedCompany->owner_id ?? 0),
        ]), true);

        if ($assignedCompany && !$ownsAssignedWorkspace) {
            $companySubscription = Subscription::withoutGlobalScope('tenant')
                ->where('company_id', $assignedCompany->id)
                ->orderByRaw("
                    CASE
                        WHEN LOWER(COALESCE(status, '')) IN ('active', 'trial') THEN 0
                        WHEN LOWER(COALESCE(status, '')) = 'expired' THEN 1
                        ELSE 2
                    END
                ")
                ->orderByDesc('end_date')
                ->orderByDesc('id')
                ->first();

            if ($companySubscription && $companySubscription->isExpired()) {
                return redirect()->route('subscription.expired');
            }

            session([
                'user_plan' => strtolower((string) ($companySubscription?->plan ?? $companySubscription?->plan_name ?? $assignedCompany->plan ?? 'basic')),
                'current_tenant_id' => $assignedCompany->id,
                'current_tenant_name' => $assignedCompany->name ?? $assignedCompany->company_name ?? 'Workspace',
                'workspace_context' => 'business',
            ]);

            Log::info('→ Assigned workspace user, redirecting to tenant dashboard', [
                'user_id' => $user->id,
                'company_id' => $assignedCompany->id,
                'subscription_id' => $companySubscription?->id,
            ]);

            return redirect()->route('user.dashboard');
        }

        // Use the same resolver the rest of the app relies on so demo and live
        // users do not get bounced to an older pending checkout subscription.
        $subscription = Subscription::resolveCurrentForUser($user)
            ?? Subscription::where('user_id', $user->id)
                ->latest()
                ->first();

        Log::info('Regular user redirect', [
            'user_id'          => $user->id,
            'has_subscription' => (bool) $subscription,
            'payment_status'   => $subscription?->payment_status,
            'sub_status'       => $subscription?->status,
        ]);

        // No subscription at all
        if (!$subscription) {
            $company = !empty($user->company_id)
                ? Company::withoutGlobalScope('tenant')->find($user->company_id)
                : null;

            if ($company) {
                $companySubscription = Subscription::withoutGlobalScope('tenant')
                    ->where('company_id', $company->id)
                    ->orderByRaw("
                        CASE
                            WHEN LOWER(COALESCE(status, '')) IN ('active', 'trial') THEN 0
                            WHEN LOWER(COALESCE(status, '')) = 'expired' THEN 1
                            ELSE 2
                        END
                    ")
                    ->orderByDesc('end_date')
                    ->orderByDesc('id')
                    ->first();

                if ($companySubscription && $companySubscription->isExpired()) {
                    return redirect()->route('subscription.expired');
                }

                Log::info('→ Company user without own subscription, redirecting to tenant dashboard', [
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                ]);

                session([
                    'user_plan' => strtolower((string) ($companySubscription?->plan ?? $companySubscription?->plan_name ?? $company->plan ?? 'basic')),
                    'current_tenant_id' => $company->id,
                    'current_tenant_name' => $company->name ?? $company->company_name ?? 'Workspace',
                    'workspace_context' => 'business',
                ]);

                return redirect()->route('user.dashboard');
            }

            Log::info('→ No subscription, redirecting to plans');
            return redirect()->route('membership-plans')
                ->with('info', 'Please select a plan to get started.');
        }

        $isDemoWorkspace = $user->isDemoUser()
            || (bool) optional($subscription->company)->is_demo
            || (bool) optional(Company::withoutGlobalScope('tenant')->find($subscription->company_id))->is_demo;

        if ($isDemoWorkspace) {
            Log::info('→ Demo subscription detected, bypassing checkout/setup gating', [
                'subscription_id' => $subscription->id,
                'payment_status' => $subscription->payment_status,
                'sub_status' => $subscription->status,
            ]);

            if (!in_array(strtolower((string) $subscription->status), ['active', 'trial'], true)) {
                $subscription->forceFill(['status' => 'Active'])->save();
            }

            if (!in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)) {
                $subscription->forceFill(['payment_status' => 'free'])->save();
            }
        }

        // Set up a workspace before checkout when registration did not create one.
        if (!in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)) {
            $company = $subscription->company_id
                ? Company::withoutGlobalScope('tenant')->find($subscription->company_id)
                : Company::withoutGlobalScope('tenant')->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)
                        ->orWhere('owner_id', $user->id);
                })->first();

            $hasConfiguredWorkspace = filled($subscription->domain_prefix)
                && $company
                && filled($company->domain_prefix ?? $company->subdomain ?? $company->domain ?? null);

            if (!$hasConfiguredWorkspace) {
                Log::info('→ Unpaid subscription without configured workspace, redirecting to setup', [
                    'subscription_id' => $subscription->id,
                ]);

                return redirect()->route('saas.setup', $subscription->id);
            }

            // Unpaid → checkout (covers deployment-created customers on first login)
            Log::info('→ Unpaid subscription, redirecting to checkout', [
                'subscription_id' => $subscription->id,
            ]);
            return redirect()->route('saas.checkout', $subscription->id);
        }

        // Paid but expired
        if ($subscription->isExpired()) {
            Log::info('→ Expired subscription, redirecting to plans', [
                'subscription_id' => $subscription->id,
                'end_date' => (string) $subscription->end_date,
            ]);
            return redirect()->route('subscription.expired');
        }

        // Paid but subscription not yet Active
        if (!in_array(strtolower((string) $subscription->status), ['active', 'trial'], true)) {
            Log::info('→ Inactive subscription, redirecting to setup', [
                'subscription_id' => $subscription->id,
            ]);
            return redirect()->route('saas.setup', $subscription->id);
        }

        // Active subscription — check company/domain exists
        $company = $subscription->company_id
            ? Company::withoutGlobalScope('tenant')->find($subscription->company_id)
            : Company::withoutGlobalScope('tenant')->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                  ->orWhere('owner_id', $user->id);
            })->first();

        if (!$company || empty($company->domain_prefix)) {
            Log::info('→ No company/domain, redirecting to setup', [
                'subscription_id' => $subscription->id,
            ]);
            return redirect()->route('saas.setup', $subscription->id);
        }

        if (!$this->companyWorkspaceSubdomainReady($company, $subscription, $user)) {
            Log::warning('→ Workspace subdomain not ready, keeping user on central workspace', [
                'company_id' => $company->id,
                'subscription_id' => $subscription->id,
                'domain_prefix' => $company->domain_prefix,
            ]);

            return $this->redirectToCentralBusinessWorkspace(
                $company,
                $subscription
            );
        }

        $mainDomain = trim((string) config('session.domain', env('SESSION_DOMAIN', 'smartprobook.com')), ". \t\n\r\0\x0B");
        $workspaceUrl = 'https://' . $company->domain_prefix . '.' . $mainDomain;
        $workspaceHost = parse_url($workspaceUrl, PHP_URL_HOST);
        $currentHost = request()->getHost();

        if ($workspaceHost && strcasecmp($currentHost, $workspaceHost) === 0) {
            Log::info('→ Already on workspace host, redirecting to tenant dashboard', [
                'host' => $currentHost,
                'subscription_id' => $subscription->id,
            ]);

            return redirect()->route('user.dashboard');
        }

        Log::info('→ Redirecting to central tenant dashboard', [
            'workspace_url'    => $workspaceUrl,
            'subscription_id' => $subscription->id,
        ]);

        session([
            'user_plan' => strtolower($subscription->plan ?? $subscription->plan_name ?? 'basic'),
            'current_tenant_id' => $company->id,
            'current_tenant_name' => $company->name ?? $company->company_name ?? 'Workspace',
            'workspace_context' => 'business',
        ]);

        if (! $user->isDemoUser() && \App\Support\HotelAccess::userIsHotelTenant($user->fresh())) {
            return redirect()->route('hotel.dashboard');
        }

        return redirect()->route('user.dashboard');
    }

    private function redirectToCentralBusinessWorkspace(Company $company, Subscription $subscription, ?string $message = null)
    {
        session([
            'user_plan' => strtolower($subscription->plan ?? $subscription->plan_name ?? $company->plan ?? 'basic'),
            'current_tenant_id' => $company->id,
            'current_tenant_name' => $company->name ?? $company->company_name ?? 'Workspace',
            'workspace_context' => 'business',
        ]);

        $redirect = redirect()->route('workspace.business.dashboard');

        return $message ? $redirect->with('info', $message) : $redirect;
    }

    private function companyWorkspaceSubdomainReady(Company $company, Subscription $subscription, User $user): bool
    {
        $prefix = trim((string) ($company->domain_prefix ?? ''));
        if ($prefix === '' || !Schema::hasTable('domains')) {
            return false;
        }

        $mainDomain = trim((string) config('session.domain', env('SESSION_DOMAIN', 'smartprobook.com')), ". \t\n\r\0\x0B");
        $expectedDomain = strtolower($prefix . '.' . $mainDomain);

        $domain = Domain::withoutGlobalScopes()
            ->where(function ($query) use ($company, $subscription, $user, $expectedDomain) {
                $query->whereRaw('LOWER(COALESCE(domain_name, "")) = ?', [$expectedDomain]);

                if (!empty($subscription->id) && Schema::hasColumn('domains', 'subscription_id')) {
                    $query->orWhere('subscription_id', $subscription->id);
                }

                if (!empty($company->user_id) && Schema::hasColumn('domains', 'tenant_id')) {
                    $query->orWhere('tenant_id', $company->user_id);
                }

                if (!empty($user->email) && Schema::hasColumn('domains', 'email')) {
                    $query->orWhere('email', $user->email);
                }
            })
            ->when(Schema::hasColumn('domains', 'approved_at'), fn ($query) => $query->orderByDesc('approved_at'))
            ->when(Schema::hasColumn('domains', 'setup_completed_at'), fn ($query) => $query->orderByDesc('setup_completed_at'))
            ->latest('id')
            ->first();

        if (!$domain) {
            return false;
        }

        $status = strtolower(trim((string) ($domain->status ?? '')));
        if ($status !== 'active') {
            return false;
        }

        $approved = !Schema::hasColumn('domains', 'approved_at') || !empty($domain->approved_at);
        $setupComplete = !Schema::hasColumn('domains', 'setup_completed_at') || !empty($domain->setup_completed_at);

        return $approved && $setupComplete;
    }

    private function workspaceHttpsReady(string $workspaceUrl): bool
    {
        $host = parse_url($workspaceUrl, PHP_URL_HOST);
        if (!is_string($host) || trim($host) === '') {
            return false;
        }

        $cacheKey = 'workspace_https_ready:' . strtolower($host);

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($workspaceUrl, $host) {
            // Step 1: Verify the SSL certificate covers this host with proper SAN entries.
            // Browsers (Chrome/Firefox) require Subject Alternative Names (SANs) — a CN-only
            // match is rejected with NET::ERR_CERT_COMMON_NAME_INVALID. We replicate that
            // check here so we never redirect a user to a subdomain the browser won't trust.
            if (!$this->sslCertificateIsValidForHost($host)) {
                Log::warning('Workspace SSL certificate SAN check failed — will not redirect to subdomain', [
                    'host' => $host,
                ]);
                return false;
            }

            // Step 2: Ping the workspace endpoint with strict SSL options.
            // Redirects are disabled so an HTTP redirect cannot silently bypass cert validation.
            try {
                $pingUrl = rtrim($workspaceUrl, '/') . '/session/ping';

                $response = Http::timeout(5)
                    ->connectTimeout(3)
                    ->acceptJson()
                    ->withOptions([
                        'verify' => true,
                        'allow_redirects' => false,
                        'curl' => [
                            CURLOPT_SSL_VERIFYHOST => 2,
                            CURLOPT_SSL_VERIFYPEER => 1,
                        ],
                    ])
                    ->get($pingUrl);

                if (!$response->ok()) {
                    return false;
                }

                $payload = $response->json();

                return is_array($payload) && ($payload['ok'] ?? false) === true;
            } catch (\Throwable $e) {
                Log::warning('Workspace HTTPS readiness probe failed', [
                    'workspace_url' => $workspaceUrl,
                    'error' => $e->getMessage(),
                ]);

                return false;
            }
        });
    }

    /**
     * Open a raw TLS connection to $host:443 and verify that the server's
     * certificate contains a Subject Alternative Name (SAN) DNS entry that
     * covers $host (including wildcard matching).
     *
     * This mirrors what Chrome and other modern browsers do — they require SANs
     * and ignore the CN field, so a cert with CN=*.smartprobook.com but no SAN
     * entries is rejected as NET::ERR_CERT_COMMON_NAME_INVALID.
     */
    private function sslCertificateIsValidForHost(string $host): bool
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'peer_name'         => $host,
                'SNI_enabled'       => true,
                'allow_self_signed' => false,
            ],
        ]);

        $socket = @stream_socket_client(
            'ssl://' . $host . ':443',
            $errno,
            $errstr,
            5,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$socket) {
            Log::info('SSL socket could not be opened for host', [
                'host'   => $host,
                'errno'  => $errno,
                'errstr' => $errstr,
            ]);
            return false;
        }

        $params = stream_context_get_params($socket);
        fclose($socket);

        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        if (!$cert) {
            return false;
        }

        $certInfo = openssl_x509_parse($cert);
        if (!is_array($certInfo)) {
            return false;
        }

        // Browsers require SAN entries. A cert with no SANs will be rejected.
        $sans = trim((string) ($certInfo['extensions']['subjectAltName'] ?? ''));
        if ($sans === '') {
            Log::warning('SSL cert for host has no SAN entries — browsers will reject it', ['host' => $host]);
            return false;
        }

        $hostLower = strtolower($host);

        foreach (explode(',', $sans) as $san) {
            $san = trim($san);
            if (!str_starts_with($san, 'DNS:')) {
                continue;
            }

            $sanHost = strtolower(substr($san, 4));

            // Exact match
            if ($sanHost === $hostLower) {
                return true;
            }

            // Wildcard match: *.example.com covers exactly one level (foo.example.com)
            if (str_starts_with($sanHost, '*.')) {
                $wildBase = substr($sanHost, 2); // e.g. "smartprobook.com"
                if (
                    str_ends_with($hostLower, '.' . $wildBase)
                    && !str_contains(substr($hostLower, 0, strlen($hostLower) - strlen($wildBase) - 1), '.')
                ) {
                    return true;
                }
            }
        }

        Log::warning('SSL cert SANs do not cover host', ['host' => $host, 'sans' => $sans]);
        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | IS SUPER ADMIN — strict check, never matches deployment managers
    |
    | Only 'super_admin' / 'superadmin' roles + Victor's email.
    | 'administrator' is NOT included — deployment managers carry that role.
    |--------------------------------------------------------------------------
    */
    private function isSuperAdmin($user): bool
    {
        return $user && $user->isSuperAdmin();
    }

    private function isAgent($user): bool
    {
        return $user && method_exists($user, 'hasRole') && (
            $user->hasRole('agent') || $user->hasRole('sales_agent')
        );
    }

    private function isStateManager($user): bool
    {
        if ($user && method_exists($user, 'hasRole') && (
            $user->hasRole('state_manager') || $user->hasRole('deployment_manager')
        )) {
            return true;
        }

        if ($this->isAgent($user) || $this->isSuperAdmin($user)) {
            return false;
        }

        return DeploymentManager::where('user_id', $user->id)->exists();
    }

    private function isTempOpenAccess(): bool
    {
        return (bool) config('internal.test_mode', false);
    }

    /*
    |--------------------------------------------------------------------------
    | DASHBOARD — Tenant plan-based dashboard view
    | Route: GET /dashboard   name: dashboard (or home.dashboard)
    |--------------------------------------------------------------------------
    */
    public function dashboard()
    {
        $user = Auth::user();

        $company = Company::where('user_id', $user->id)
            ->orWhere('owner_id', $user->id)
            ->first();

        $subscription = Subscription::where('user_id', $user->id)
            ->whereIn('payment_status', ['paid', 'free'])
            ->latest()
            ->first();

        if (!$subscription || !$company) {
            return redirect()->route('membership-plans');
        }

        if ($subscription->isExpired()) {
            return redirect()->route('subscription.expired');
        }

        if (!in_array(strtolower((string) $subscription->status), ['active', 'trial'], true)) {
            return redirect()->route('saas.setup', $subscription->id);
        }

        $planName = strtolower($subscription->plan ?? $subscription->plan_name ?? 'basic');

        // Store in session so layout/sidebar knows which plan sidebar to include
        session(['user_plan' => $planName]);

        return view('dashboard', compact('user', 'company', 'subscription'));
    }

    public function subscriptionExpired()
    {
        $user = Auth::user();

        if (!$user) {
            return redirect()->route('login');
        }

        $subscription = Subscription::resolveCurrentForUser($user)
            ?? Subscription::where('user_id', $user->id)->latest()->first();

        if (!$subscription) {
            return redirect()->route('membership-plans')
                ->with('info', 'Please select a plan to continue.');
        }

        if (!$subscription->isExpired()) {
            return redirect()->route('home');
        }

        $company = $subscription->company_id
            ? Company::withoutGlobalScope('tenant')->find($subscription->company_id)
            : null;
        $isWorkspaceOwner = (int) $subscription->user_id === (int) $user->id
            || ($company && in_array((int) $user->id, array_filter([
                (int) ($company->user_id ?? 0),
                (int) ($company->owner_id ?? 0),
            ]), true));
        $isExpiredTrial = strtolower((string) $subscription->payment_status) === 'free'
            && empty($subscription->paid_at)
            && empty($subscription->payment_date);

        if ($isWorkspaceOwner) {
            return redirect()->route('subscription.upgrade.redirect', [
                'plan' => $subscription->renewalPlanKey(),
            ])->with('info', $isExpiredTrial
                ? 'Your free trial has ended. Complete payment to continue using your workspace.'
                : 'Your plan has expired. Complete payment to restore your workspace.');
        }

        return view('subscription.expired', [
            'subscription' => $subscription,
            'company' => $company,
            'isExpiredTrial' => $isExpiredTrial,
        ]);
    }

    // Quotations / Delivery pages used by sidebar links
    public function quotations()
    {
        $quotations = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve());
        if (Schema::hasTable('quotations')) {
            $query = $this->quotationQuery()->latest();
            if (Schema::hasColumn('quotations', 'converted_to_type')) {
                $query->whereNull('converted_to_type');
            } else {
                $query->whereNotIn('status', ['Converted to Cash Receipt', 'Converted to Invoice']);
            }

            $quotations = $query->paginate(\App\Support\PageSize::resolve())->withQueryString();
        }
        return view('Quotations.quotations', compact('quotations'));
    }

    public function add_quotations()
    {
        $customers = collect();
        $products = collect();
        if (Schema::hasTable('customers')) {
            $customerNameColumn = Schema::hasColumn('customers', 'name') ? 'name' : 'customer_name';
            $customersQuery = Customer::orderBy($customerNameColumn);
            $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);
            $branchId = trim((string) session('active_branch_id', ''));
            $branchName = trim((string) session('active_branch_name', ''));

            if ($companyId > 0 && Schema::hasColumn('customers', 'company_id')) {
                $customersQuery->where(function ($tenant) use ($companyId, $userId) {
                    $tenant->where('customers.company_id', $companyId)
                        ->orWhere(function ($legacy) use ($userId) {
                            $legacy->whereNull('customers.company_id')
                                ->where('customers.user_id', $userId);
                        });
                    });
            }
            if (Auth::user()?->hasPermissionTo('customers.customers.view_own')
                && !Auth::user()?->hasPermissionTo('customers.customers.view_all')
                && !Auth::user()?->hasPermissionTo('customers.customers.view')
                && Schema::hasColumn('customers', 'user_id')) {
                $customersQuery->where('customers.user_id', Auth::id());
            }
            if ($branchId !== '' || $branchName !== '') {
                $customersQuery->where(function ($sub) use ($branchId, $branchName) {
                    if ($branchId !== '' && Schema::hasColumn('customers', 'branch_id')) {
                        $sub->where('branch_id', $branchId);
                    }
                    if ($branchName !== '' && Schema::hasColumn('customers', 'branch_name')) {
                        $sub->orWhere('branch_name', $branchName);
                    }
                });
            }

            $customers = $customersQuery->get();
        }
        if (Schema::hasTable('products')) {
            $productsQuery = Product::query()->orderBy(Schema::hasColumn('products', 'name') ? 'name' : 'id');
            $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);
            $branchId = trim((string) session('active_branch_id', ''));
            $branchName = trim((string) session('active_branch_name', ''));

            if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                $productsQuery->where('company_id', $companyId)
                    ->orWhere(function ($sub) use ($userId) {
                        $sub->whereNull('company_id')
                            ->where('user_id', $userId);
                    });
            }
            if ($branchId !== '' || $branchName !== '') {
                $productsQuery->where(function ($sub) use ($branchId, $branchName) {
                    if ($branchId !== '' && Schema::hasColumn('products', 'branch_id')) {
                        $sub->where('branch_id', $branchId);
                    }
                    if ($branchName !== '' && Schema::hasColumn('products', 'branch_name')) {
                        $sub->orWhere('branch_name', $branchName);
                    }
                });
            }

            $products = $productsQuery->get();
        }
        return view('Quotations.add-quotations', compact('customers', 'products'));
    }

    public function edit_quotations($id = null)
    {
        $quotation = null;
        if (Schema::hasTable('quotations')) {
            $quotation = $id ? $this->findScopedQuotation($id) : $this->quotationQuery()->latest()->first();
        }
        $customers = collect();
        $products = collect();
        if (Schema::hasTable('customers')) {
            $customerNameColumn = Schema::hasColumn('customers', 'name') ? 'name' : 'customer_name';
            $customersQuery = Customer::orderBy($customerNameColumn);
            $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);
            $branchId = trim((string) session('active_branch_id', ''));
            $branchName = trim((string) session('active_branch_name', ''));

            if ($companyId > 0 && Schema::hasColumn('customers', 'company_id')) {
                $customersQuery->where('company_id', $companyId)
                    ->orWhere(function ($sub) use ($userId) {
                        $sub->whereNull('company_id')
                            ->where('user_id', $userId);
                    });
            }
            if ($branchId !== '' || $branchName !== '') {
                $customersQuery->where(function ($sub) use ($branchId, $branchName) {
                    if ($branchId !== '' && Schema::hasColumn('customers', 'branch_id')) {
                        $sub->where('branch_id', $branchId);
                    }
                    if ($branchName !== '' && Schema::hasColumn('customers', 'branch_name')) {
                        $sub->orWhere('branch_name', $branchName);
                    }
                });
            }

            $customers = $customersQuery->get();
        }
        if (Schema::hasTable('products')) {
            $productsQuery = Product::query()->orderBy(Schema::hasColumn('products', 'name') ? 'name' : 'id');
            $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);
            $branchId = trim((string) session('active_branch_id', ''));
            $branchName = trim((string) session('active_branch_name', ''));

            if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                $productsQuery->where('company_id', $companyId)
                    ->orWhere(function ($sub) use ($userId) {
                        $sub->whereNull('company_id')
                            ->where('user_id', $userId);
                    });
            }
            if ($branchId !== '' || $branchName !== '') {
                $productsQuery->where(function ($sub) use ($branchId, $branchName) {
                    if ($branchId !== '' && Schema::hasColumn('products', 'branch_id')) {
                        $sub->where('branch_id', $branchId);
                    }
                    if ($branchName !== '' && Schema::hasColumn('products', 'branch_name')) {
                        $sub->orWhere('branch_name', $branchName);
                    }
                });
            }

            $products = $productsQuery->get();
        }
        return view('Quotations.edit-quotations', compact('quotation', 'customers', 'products'));
    }

    public function storeQuotation(Request $request)
    {
        $customerValidation = Schema::hasTable('customers') ? 'nullable|exists:customers,id' : 'nullable';
        $validated = $request->validate([
            'quotation_id' => 'nullable|string|max:100|unique:quotations,quotation_id',
            'customer_id' => $customerValidation,
            'issue_date' => 'nullable|string|max:50',
            'expiry_date' => 'nullable|string|max:50',
            'items' => 'required|array|min:1',
            'items.*.qty' => 'required|numeric|min:1',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.price_level' => 'nullable|in:retail,wholesale,special',
            'total' => 'required|numeric|min:0',
            'status' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:5000',
            'note' => 'nullable|string|max:5000',
        ]);
        \App\Support\SalesPriceLevelAccess::assertItemsSelectable(
            $request->input('items', []),
            Auth::user()
        );

        $items = collect($request->input('items', []))
            ->filter(fn ($item) => filled($item['name'] ?? null) || filled($item['product_id'] ?? null))
            ->values();

        if ($items->isEmpty()) {
            return back()->withInput()->with('error', 'Add at least one quotation item before saving.');
        }

        if (empty($validated['quotation_id'])) {
            $validated['quotation_id'] = $this->generateUniqueQuotationId();
        }
        $status = trim((string) ($validated['status'] ?? 'Pending'));
        if ($request->input('action') === 'send' && $status === 'Pending') {
            $status = 'Sent';
        }
        $validated['status'] = $status;

        $subtotal = 0;
        $discountTotal = 0;
        $taxTotal = 0;

        foreach ($items as $item) {
            $qty = (float) ($item['qty'] ?? 0);
            $rate = (float) ($item['rate'] ?? 0);
            $discount = (float) ($item['discount'] ?? 0);
            $tax = (float) ($item['tax'] ?? 0);
            $lineSubtotal = $qty * $rate;
            $subtotal += $lineSubtotal;
            $discountTotal += $discount;
            $taxTotal += $tax;
        }

        $customer = null;
        if (!empty($validated['customer_id']) && Schema::hasTable('customers')) {
            $customer = Customer::find($validated['customer_id']);
        }

        $issueDate = $this->normalizeDateInput($validated['issue_date'] ?? null) ?? now()->toDateString();
        $expiryDate = $this->normalizeDateInput($validated['expiry_date'] ?? null) ?? now()->addDays(7)->toDateString();

        $payload = [
            'quotation_id' => $validated['quotation_id'],
            'customer_id' => $validated['customer_id'] ?? null,
            'company_id' => session('current_tenant_id') ?? Auth::user()?->company_id,
            'user_id' => Auth::id(),
            'branch_id' => session('active_branch_id'),
            'branch_name' => session('active_branch_name'),
            'customer_name' => $customer?->customer_name ?? $customer?->name ?? 'Walk-in Customer',
            'issue_date' => $issueDate,
            'expiry_date' => $expiryDate,
            'subtotal' => $subtotal,
            'tax' => $taxTotal,
            'discount' => $discountTotal,
            'total' => $validated['total'],
            'status' => $validated['status'],
            'description' => $validated['description'] ?? $validated['note'] ?? null,
            'items_json' => json_encode($items->all()),
            'note' => $validated['note'] ?? $validated['description'] ?? null,
        ];

        try {
            Quotation::create($this->onlyExistingQuotationColumns($payload));
        } catch (\Throwable $e) {
            Log::error('Quotation create failed', [
                'message' => $e->getMessage(),
                'user_id' => Auth::id(),
            ]);

            return back()->withInput()->with('error', 'Quotation could not be saved. ' . $e->getMessage());
        }

        $message = $request->input('action') === 'send'
            ? 'Quotation saved and marked as sent.'
            : 'Quotation created successfully.';

        return redirect()->route('quotations')->with('success', $message);
    }

    public function updateQuotation(Request $request, $id)
    {
        $quotation = $this->findScopedQuotation($id);
        $customerValidation = Schema::hasTable('customers') ? 'nullable|exists:customers,id' : 'nullable';

        $validated = $request->validate([
            'quotation_id' => 'required|string|max:100|unique:quotations,quotation_id,' . $quotation->id,
            'customer_id' => $customerValidation,
            'issue_date' => 'nullable|string|max:50',
            'expiry_date' => 'nullable|string|max:50',
            'items' => 'required|array|min:1',
            'items.*.qty' => 'required|numeric|min:1',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.price_level' => 'nullable|in:retail,wholesale,special',
            'total' => 'required|numeric|min:0',
            'status' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:5000',
            'note' => 'nullable|string|max:5000',
        ]);
        $existingItems = json_decode((string) ($quotation->items_json ?? '[]'), true);
        \App\Support\SalesPriceLevelAccess::assertItemsSelectable(
            $request->input('items', []),
            Auth::user(),
            is_array($existingItems) ? $existingItems : []
        );

        $items = collect($request->input('items', []))
            ->filter(fn ($item) => filled($item['name'] ?? null) || filled($item['product_id'] ?? null))
            ->values();

        if ($items->isEmpty()) {
            return back()->withInput()->with('error', 'Add at least one quotation item before saving.');
        }

        $customer = null;
        if (!empty($validated['customer_id']) && Schema::hasTable('customers')) {
            $customer = Customer::find($validated['customer_id']);
        }

        $subtotal = 0;
        $discountTotal = 0;
        $taxTotal = 0;

        foreach ($items as $item) {
            $qty = (float) ($item['qty'] ?? 0);
            $rate = (float) ($item['rate'] ?? 0);
            $discount = (float) ($item['discount'] ?? 0);
            $tax = (float) ($item['tax'] ?? 0);
            $subtotal += $qty * $rate;
            $discountTotal += $discount;
            $taxTotal += $tax;
        }

        $validated['status'] = trim((string) ($validated['status'] ?? 'Pending'));
        $issueDate = $this->normalizeDateInput($validated['issue_date'] ?? null) ?? ($quotation->issue_date ? Carbon::parse($quotation->issue_date)->toDateString() : now()->toDateString());
        $expiryDate = $this->normalizeDateInput($validated['expiry_date'] ?? null) ?? ($quotation->expiry_date ? Carbon::parse($quotation->expiry_date)->toDateString() : now()->addDays(7)->toDateString());

        $quotation->update($this->onlyExistingQuotationColumns([
            'quotation_id' => $validated['quotation_id'],
            'customer_id' => $validated['customer_id'] ?? null,
            'company_id' => $quotation->company_id ?? (session('current_tenant_id') ?? Auth::user()?->company_id),
            'user_id' => $quotation->user_id ?? Auth::id(),
            'branch_id' => $quotation->branch_id ?? session('active_branch_id'),
            'branch_name' => $quotation->branch_name ?? session('active_branch_name'),
            'customer_name' => $customer?->customer_name ?? $customer?->name ?? $quotation->customer_name ?? 'Walk-in Customer',
            'issue_date' => $issueDate,
            'expiry_date' => $expiryDate,
            'subtotal' => $subtotal,
            'tax' => $taxTotal,
            'discount' => $discountTotal,
            'total' => $validated['total'],
            'status' => $validated['status'],
            'description' => $validated['description'] ?? $validated['note'] ?? null,
            'items_json' => json_encode($items->all()),
            'note' => $validated['note'] ?? $validated['description'] ?? null,
        ]));

        return redirect()->route('quotations')->with('success', 'Quotation updated successfully.');
    }

    public function showQuotation($id)
    {
        $quotation = $this->findScopedQuotation($id);
        $items = $this->quotationItems($quotation);

        return view('Quotations.show-quotation', compact('quotation', 'items'));
    }

    public function markQuotationSent($id)
    {
        $quotation = $this->findScopedQuotation($id);
        $quotation->update($this->onlyExistingQuotationColumns([
            'status' => 'Sent',
        ]));

        return redirect()->route('quotations')->with('success', 'Quotation marked as sent.');
    }

    public function sendQuotation(Request $request, $id)
    {
        $quotation = $this->findScopedQuotation($id);
        $recipient = $quotation->customer?->email;

        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return back()->with('error', 'This quotation has no valid customer email address.');
        }

        $sent = SystemEventMailer::sendMessage(
            $recipient,
            'Quotation ' . ($quotation->quotation_id ?? ('#' . $quotation->id)),
            'Customer Quotation',
            'Your quotation has been prepared and is ready for review.',
            [
                'Customer' => $quotation->customer_name ?? $quotation->customer?->customer_name ?? $quotation->customer?->name ?? 'Walk-in Customer',
                'Quotation Number' => $quotation->quotation_id ?? ('#' . $quotation->id),
                'Issue Date' => $quotation->issue_date ? Carbon::parse($quotation->issue_date)->format('d M Y') : 'N/A',
                'Valid Until' => $quotation->expiry_date ? Carbon::parse($quotation->expiry_date)->format('d M Y') : 'N/A',
                'Total Amount' => 'NGN ' . \App\Support\CompactNumber::format((float) ($quotation->total ?? 0), 2),
            ]
        );

        if ($sent) {
            $quotation->update($this->onlyExistingQuotationColumns(['status' => 'Sent']));
        }

        return back()->with($sent ? 'success' : 'error', $sent ? 'Quotation emailed successfully.' : 'Quotation email could not be sent.');
    }

    public function downloadQuotation($id)
    {
        $quotation = $this->findScopedQuotation($id);
        $items = $this->quotationItems($quotation);

        return Pdf::loadView('Quotations.show-quotation', compact('quotation', 'items'))
            ->download(($quotation->quotation_id ?? ('quotation-' . $quotation->id)) . '.pdf');
    }

    public function convertQuotationToInvoice($id)
    {
        $quotation = $this->findScopedQuotation($id);

        if ($this->quotationIsConverted($quotation)) {
            return $this->quotationConversionLockedResponse($quotation);
        }

        return redirect()->route('add-invoice')
            ->with('quotation_prefill', $this->quotationInvoicePrefill($quotation))
            ->with('info', 'Quotation loaded into the invoice form with customer and item details ready.');
    }

    public function convertQuotationToCashSale($id)
    {
        $quotation = $this->findScopedQuotation($id);

        if ($this->quotationIsConverted($quotation)) {
            return $this->quotationConversionLockedResponse($quotation);
        }

        session()->flash('pos_prefill', [
            'source' => 'quotation',
            'source_id' => $quotation->id,
            'reference' => $quotation->quotation_id ?? ('Quotation #' . $quotation->id),
            'customer_id' => $quotation->customer_id,
            'customer_name' => $quotation->customer_name ?? $quotation->customer?->customer_name ?? $quotation->customer?->name ?? null,
            'items' => $this->normalizedQuotationConversionItems($quotation),
        ]);

        return redirect()
            ->route('sales.showPos')
            ->with('success', 'Quotation loaded into POS with customer and cart details ready for payment.');
    }

    public function cloneQuotationAsInvoice($id)
    {
        return $this->convertQuotationToInvoice($id);
    }

    public function destroyQuotation($id)
    {
        $quotation = $this->findScopedQuotation($id);
        $quotation->delete();
        return redirect()->route('quotations')->with('success', 'Quotation deleted successfully.');
    }

    public function delivery_challans()
    {
        return view('Quotations.delivery-challans');
    }

    public function add_delivery_challans()
    {
        return view('Quotations.add-delivery-challans');
    }

    public function edit_delivery_challans()
    {
        return view('Quotations.edit-delivery-challans');
    }

    /*
    |--------------------------------------------------------------------------
    | PROFILE — View profile page
    | Route: GET /profile   name: profile (or home.profile)
    |--------------------------------------------------------------------------
    */
    public function profile()
    {
        $user = Auth::user();
        $defaultProfileImage = asset('assets/img/profiles/avatar-02.jpg');
        $profilePhoto = $user?->profile_photo_url ?? $defaultProfileImage;
        $coverPhoto = $user?->cover_photo_url ?? $defaultProfileImage;

        $profileFields = ['name', 'email', 'role', 'profile_photo', 'cover_photo'];
        $filledFields  = 0;

        foreach ($profileFields as $field) {
            if (!empty($user->$field)) {
                $filledFields++;
            }
        }

        $completeness = ($filledFields / count($profileFields)) * 100;

        return view('Pages.profile', compact('user', 'completeness', 'profilePhoto', 'coverPhoto'));
    }

    public function agentSettings()
    {
        $user = Auth::user();
        $defaultProfileImage = asset('assets/img/profiles/avatar-02.jpg');
        $profilePhoto = $user?->profile_photo_url ?? $defaultProfileImage;
        $coverPhoto = $user?->cover_photo_url ?? $defaultProfileImage;

        return view('agent.settings', compact('user', 'profilePhoto', 'coverPhoto'));
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE PROFILE IMAGES — profile photo + cover photo
    | Route: POST /profile/images   name: profile.images (or similar)
    |--------------------------------------------------------------------------
    */
    public function updateProfileImages(Request $request)
    {
        $request->validate([
            'profile_photo' => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp|max:10240',
            'cover_photo'   => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp|max:15360',
        ], [
            'profile_photo.uploaded' => 'The profile photo is too large for the server upload limit. Please use an image below 10MB.',
            'cover_photo.uploaded' => 'The cover photo is too large for the server upload limit. Please use an image below 15MB.',
            'profile_photo.mimetypes' => 'The profile photo must be a valid image file.',
            'cover_photo.mimetypes' => 'The cover photo must be a valid image file.',
        ]);

        $user = Auth::user();

        if ($request->hasFile('profile_photo')) {
            $this->replaceUserMedia($user, 'profile_photo', $request->file('profile_photo'), 'users/profiles');
        }

        if ($request->hasFile('cover_photo')) {
            $this->replaceUserMedia($user, 'cover_photo', $request->file('cover_photo'), 'users/covers');
        }

        $user->save();

        return back()->with('success', 'Profile imagery updated successfully.');
    }

    public function uploadAvatar(Request $request)
    {
        $request->validate([
            'profile_photo' => 'required|file|mimetypes:image/jpeg,image/png,image/webp,image/gif,image/avif,image/bmp|max:10240',
        ]);

        $user = Auth::user();
        $this->replaceUserMedia($user, 'profile_photo', $request->file('profile_photo'), 'users/profiles');
        $user->save();

        return back()->with('success', 'Avatar updated successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE PROFILE — Name and other text fields
    | Route: POST /profile/update   name: profile.update (or similar)
    |--------------------------------------------------------------------------
    */
    public function updateProfile(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)->whereNull('deleted_at')],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
        ]);

        return back()->with('success', 'Profile details updated successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE PASSWORD
    | Route: POST /profile/password   name: profile.password (or similar)
    |--------------------------------------------------------------------------
    */
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'password'         => 'required|confirmed|min:8',
        ]);

        $user = Auth::user();

        // Verify current password before allowing change
        if (!Hash::check($request->current_password, $user->password)) {
            return back()->withErrors([
                'current_password' => 'The current password you entered is incorrect.',
            ]);
        }

        $user->password = Hash::make($request->password);
        $user->save();

        return back()->with('success', 'Password changed successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | MISC PAGES
    |--------------------------------------------------------------------------
    */
    public function blankpage()
    {
        return view('Pages.blank-page');
    }

    public function calendar()
    {
        return view('Applications.calendar');
    }

    public function inbox()
    {
        return view('Applications.inbox');
    }

    public function accountRequest(Request $request)
    {
        return view('pages.account-request');
    }
}
