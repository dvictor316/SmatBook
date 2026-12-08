<?php

namespace App\Http\Controllers;

use App\Models\Bank;
use App\Models\Company;
use App\Models\DeploymentManager;
use App\Models\Domain;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\User;
use App\Support\ActiveBranchResolver;
use App\Support\AppMailer;
use App\Support\DeploymentCommissionPayoutService;
use App\Support\SchemaColumnCache;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly DeploymentCommissionPayoutService $deploymentCommissionPayouts
    ) {}

    /*
    |--------------------------------------------------------------------------
    | PLANS
    |--------------------------------------------------------------------------
    */
    public function plans(Request $request)
    {
        if (Auth::check() && $this->shouldRedirectAuthenticatedPlansVisitor($request)) {
            return redirect()->route('home');
        }

        $schemaColumns = app(SchemaColumnCache::class);
        $planColumns = $schemaColumns->columns('plans');
        $plansQuery = Plan::query();

        if (in_array('status', $planColumns ?? [], true)) {
            $plansQuery->where(function ($query) {
                $query->where('status', 'active')
                    ->orWhere('status', 'Active');
            });
        }

        if (in_array('is_active', $planColumns ?? [], true)) {
            $plansQuery->where('is_active', 1);
        }

        if (in_array('price', $planColumns ?? [], true)) {
            $plansQuery->orderBy('price', 'asc');
        } else {
            $plansQuery->orderBy('id', 'asc');
        }

        $plans = $planColumns !== null ? $plansQuery->get() : collect();
        $creatingAdditionalBusiness = Auth::check() && $request->boolean('new_business');
        $currentSubscription = Auth::check() && ! $creatingAdditionalBusiness
            ? Subscription::resolveCurrentForUser(Auth::user())
            : null;
        $currentPlanTier = $currentSubscription ? Plan::normalizeTier($currentSubscription->planLabel()) : null;
        $suggestedUpgradePlan = Plan::suggestedUpgradeForTier($currentPlanTier);

        $isLegacyPricingRoute = $request->routeIs('pricing');

        return view('Membership.membership-plans', [
            'plans' => $plans,
            'seoCanonical' => route('membership-plans'),
            'seoNoIndex' => $isLegacyPricingRoute,
            'currentPlanTier' => $currentPlanTier,
            'suggestedUpgradePlan' => $suggestedUpgradePlan,
            'creatingAdditionalBusiness' => $creatingAdditionalBusiness,
        ]);
    }

    private function shouldRedirectAuthenticatedPlansVisitor(Request $request): bool
    {
        if ($request->boolean('stay')) {
            return false;
        }

        $user = Auth::user();
        if ($user && (
            $user->isSuperAdmin()
            || $user->hasRole('state_manager')
            || $user->hasRole('deployment_manager')
            || $user->hasRole('agent')
        )) {
            return true;
        }

        if ((int) ($user?->company_id ?? 0) > 0) {
            return true;
        }

        $subscription = $user ? Subscription::resolveCurrentForUser($user) : null;

        return (bool) $subscription;
    }

    public function redirectToUpgradeCheckout(Request $request)
    {
        $user = Auth::user();

        // Super admin has no subscription — redirect to the platform dashboard.
        if ($user && $user->isSuperAdmin()) {
            return redirect()->route('super_admin.dashboard')
                ->with('info', 'Super admin accounts do not require a subscription.');
        }

        if (! $user) {
            // Store plan selection in session so the registration flow picks it up automatically.
            // Also store url.intended so after login the user lands directly on the upgrade page.
            $guestPlan = (string) $request->query('plan', '');
            $guestCycle = 'yearly';
            if ($guestPlan !== '') {
                session([
                    'selected_plan' => $guestPlan,
                    'selected_cycle' => $guestCycle,
                    'reg_role' => 'admin',
                    'url.intended' => $request->fullUrl(),
                ]);
            }

            return redirect()->route('saas-register-initial');
        }

        if ($this->isAssignedWorkspaceStaff($user)) {
            return redirect()->route('subscription.expired')
                ->with('error', 'Only the business owner can select and pay for a workspace plan.');
        }

        $requestedPlan = $this->normalizeCatalogPlanKey((string) $request->query('plan', ''));
        $creatingAdditionalBusiness = $request->boolean('new_business');
        $currentSubscription = $creatingAdditionalBusiness ? null : Subscription::resolveCurrentForUser($user);
        $requestedCycle = 'yearly';

        if (! $requestedPlan) {
            return redirect()->route('membership-plans')
                ->with('error', 'Please choose a valid plan to continue.');
        }

        $planDefinition = $this->upgradePlanCatalog()[$requestedPlan] ?? null;
        $plan = $planDefinition
            ? Plan::findByCatalogName($planDefinition['label'], $requestedCycle)
            : null;

        if (! $plan) {
            return redirect()->route('membership-plans')
                ->with('error', 'That plan is not available right now. Please try another billing cycle.');
        }

        $currentPlanName = (string) (
            $currentSubscription?->plan_name
            ?: $currentSubscription?->plan
            ?: optional($currentSubscription?->plan_relationship)->name
            ?: ''
        );
        $currentTier = $this->planTierWeight(Plan::normalizeTier($currentPlanName));
        $targetTier = $this->planTierWeight(Plan::normalizeTier($plan->name));
        $sameCycle = strtolower((string) ($currentSubscription?->billing_cycle ?? '')) === $requestedCycle;
        $samePlan = $currentSubscription
            && $currentTier === $targetTier
            && $sameCycle
            && str_contains(strtolower($currentPlanName), 'solo') === str_contains(strtolower((string) $plan->name), 'solo');

        if (
            $samePlan
            && ! $currentSubscription->isExpired()
            && in_array(strtolower((string) $currentSubscription->payment_status), ['paid', 'free'], true)
        ) {
            return redirect()->route('membership-plans')
                ->with('success', 'You are already on that plan.');
        }

        $companyId = $creatingAdditionalBusiness
            ? 0
            : (int) ($currentSubscription?->company_id ?: $user->company_id ?: 0);
        $domainPrefix = (string) (
            $currentSubscription?->domain_prefix
            ?: optional($currentSubscription?->company)->domain_prefix
            ?: optional($currentSubscription?->company)->subdomain
            ?: ''
        );
        $hasSubscriptionHistory = Subscription::withoutGlobalScope('tenant')
            ->where(function ($query) use ($user, $companyId) {
                $query->where('user_id', $user->id);
                if ($companyId > 0) {
                    $query->orWhere('company_id', $companyId);
                }
            })
            ->exists();
        $startsWithFreeTrial = ! $creatingAdditionalBusiness && ! $hasSubscriptionHistory;

        $pendingSubscription = Subscription::withoutGlobalScope('tenant')
            ->where('user_id', $user->id)
            ->whereIn(DB::raw("LOWER(COALESCE(status, ''))"), ['pending', 'awaiting payment'])
            ->when(
                Schema::hasColumn('subscriptions', 'is_business_addition'),
                fn ($query) => $query->where('is_business_addition', $creatingAdditionalBusiness)
            )
            ->when(
                $creatingAdditionalBusiness,
                fn ($query) => $query->whereNull('company_id'),
                fn ($query) => $query->when($companyId > 0, fn ($companyQuery) => $companyQuery->where('company_id', $companyId))
            )
            ->orderByDesc('id')
            ->first();

        $payload = $this->filterPayloadForTable('subscriptions', array_merge([
            'user_id' => $user->id,
            'company_id' => $companyId ?: null,
            'is_business_addition' => $creatingAdditionalBusiness,
            'plan_id' => $plan->id,
            'plan' => $plan->name,
            'plan_name' => $plan->name,
            'billing_cycle' => ucfirst($requestedCycle),
            'amount' => (float) $plan->price,
            'user_limit' => $plan->resolvedUserLimit(),
            'deployed_by' => $currentSubscription?->deployed_by,
            'status' => 'Pending',
            'payment_status' => 'unpaid',
            'domain_prefix' => $domainPrefix !== '' ? $domainPrefix : null,
        ], $startsWithFreeTrial ? Subscription::trialPayload() : []));

        if ($pendingSubscription) {
            $pendingSubscription->fill($payload);
            $pendingSubscription->save();
            $subscription = $pendingSubscription->fresh();
        } else {
            $subscription = Subscription::create($payload);
        }

        session([
            'selected_plan_id' => $plan->id,
            'selected_plan' => $plan->name,
            'selected_cycle' => ucfirst($requestedCycle),
            'selected_amount' => (float) $plan->price,
            'billing_cycle' => ucfirst($requestedCycle),
            'plan' => $requestedPlan,
            'reg_role' => 'admin',
            'creating_additional_business' => $creatingAdditionalBusiness,
            'additional_business_subscription_id' => $creatingAdditionalBusiness ? $subscription->id : null,
        ]);

        if ($startsWithFreeTrial || $creatingAdditionalBusiness) {
            return redirect()->route('saas.setup', ['id' => $subscription->id])
                ->with(
                    'success',
                    $creatingAdditionalBusiness
                        ? 'Plan selected. Configure the new business before checkout.'
                        : 'Your one-month free trial has started. Complete workspace setup to begin using the app.'
                );
        }

        return redirect()->route('saas.checkout', ['id' => $subscription->id])
            ->with('success', 'Upgrade plan selected. Complete payment to activate it.');
    }

    /*
    |--------------------------------------------------------------------------
    | SETUP WIZARD — domain config
    | Route: GET /saas/setup/{id?}   name: saas.setup
    |--------------------------------------------------------------------------
    */
    public function create(Request $request, $id = null)
    {
        $user = auth()->user();

        $activeWorkspaceId = (int) session('current_tenant_id', 0);
        $isBusinessWorkspace = session('workspace_context') === 'business' && $activeWorkspaceId > 0;

        // Super admin may also own a business workspace; only send to platform
        // when no business workspace context is active.
        if ($user && ! $isBusinessWorkspace && $user->isSuperAdmin()) {
            return redirect()->route('super_admin.dashboard');
        }

        if ($user && (int) ($user->company_id ?? 0) > 0) {
            $company = Company::withoutGlobalScope('tenant')->find((int) $user->company_id);
            $ownsWorkspace = $company && in_array((int) $user->id, array_filter([
                (int) ($company->user_id ?? 0),
                (int) ($company->owner_id ?? 0),
            ]), true);

            if ($company && ! $ownsWorkspace) {
                session([
                    'user_plan' => strtolower((string) ($company->plan ?? 'basic')),
                    'current_tenant_id' => $company->id,
                    'current_tenant_name' => $company->name ?? $company->company_name ?? 'Workspace',
                    'workspace_context' => 'business',
                ]);

                return redirect()->route('user.dashboard');
            }
        }

        if ($user && $this->shouldShowMissingWorkspaceError($user)) {
            return $this->missingWorkspaceLoginError();
        }

        $subscription = $id
            ? Subscription::where('id', $id)->where('user_id', $user->id)->first()
            : Subscription::where('user_id', $user->id)
                ->where('status', 'Pending')
                ->latest()
                ->first();

        if (! $subscription) {
            return redirect()->route('membership-plans')
                ->with('error', 'Please select a plan to begin setup.');
        }

        $isAdditionalBusiness = (bool) ($subscription->is_business_addition ?? false);
        $existingCompany = $subscription->company_id
            ? Company::withoutGlobalScope('tenant')->find($subscription->company_id)
            : ($isAdditionalBusiness ? null : Company::withoutGlobalScope('tenant')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)
                        ->orWhere('owner_id', $user->id);
                })
                ->first());

        $hasConfiguredWorkspace = filled($subscription->domain_prefix)
            && $existingCompany
            && filled($existingCompany->domain_prefix ?? $existingCompany->subdomain ?? $existingCompany->domain ?? null);

        if ($hasConfiguredWorkspace) {
            if (! in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)) {
                return redirect()->route('saas.checkout', ['id' => $subscription->id])
                    ->with('info', 'Your workspace URL is already configured. Complete checkout to activate it.');
            }

            if (in_array(strtolower((string) $subscription->status), ['active', 'trial'], true)) {
                session([
                    'user_plan' => strtolower($subscription->plan ?? $subscription->plan_name ?? $existingCompany->plan ?? 'basic'),
                    'current_tenant_id' => $existingCompany->id,
                    'current_tenant_name' => $existingCompany->name ?? $existingCompany->company_name ?? 'Workspace',
                    'workspace_context' => 'business',
                ]);

                return redirect()->route('user.dashboard')
                    ->with('info', 'Your workspace is already configured.');
            }
        }

        $planModel = Plan::find($subscription->plan_id);

        return view('SuperAdmin.domain-request', [
            'subscription' => $subscription,
            'plan' => strtolower($planModel->name ?? 'Standard'),
            'cycle' => strtolower($subscription->billing_cycle),
            'selectedPrice' => $subscription->amount,
            'session_domain' => trim((string) config('session.domain', parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'smartprobook.com'), '.'),
        ]);
    }

    private function upgradePlanCatalog(): array
    {
        return [
            'starter-solo' => ['label' => 'Starter'],
            'starter' => ['label' => 'Starter'],
            'basic-solo' => ['label' => 'Basic'],
            'basic' => ['label' => 'Basic'],
            'pro-solo' => ['label' => 'Professional Solo'],
            'pro' => ['label' => 'Professional'],
            'enterprise-solo' => ['label' => 'Enterprise Solo'],
            'enterprise' => ['label' => 'Enterprise'],
            'hotel' => ['label' => 'Hotel'],
            'livestock' => ['label' => 'Livestock'],
        ];
    }

    private function normalizeCatalogPlanKey(string $plan): ?string
    {
        $value = strtolower(trim($plan));

        return match (true) {
            in_array($value, ['starter-solo', 'startersolo'], true) => 'starter-solo',
            $value === 'starter' => 'starter',
            $value === 'basic-solo',
            $value === 'basicsolo' => 'basic-solo',
            $value === 'basic' => 'basic',
            in_array($value, ['pro-solo', 'professional-solo', 'premium-solo'], true) => 'pro-solo',
            in_array($value, ['pro', 'professional', 'premium'], true) => 'pro',
            in_array($value, ['enterprise-solo', 'institutional-solo'], true) => 'enterprise-solo',
            in_array($value, ['enterprise', 'institutional'], true) => 'enterprise',
            in_array($value, ['hotel', 'hospitality'], true) => 'hotel',
            in_array($value, ['livestock', 'poultry'], true) => 'livestock',
            default => null,
        };
    }

    private function shouldShowMissingWorkspaceError(?User $user): bool
    {
        if (! $user || (int) ($user->company_id ?? 0) > 0) {
            return false;
        }

        if ($user->isSuperAdmin()
            || $user->hasRole('state_manager')
            || $user->hasRole('deployment_manager')
            || $user->hasRole('agent')) {
            return false;
        }

        return ! Subscription::withoutGlobalScope('tenant')
            ->where('user_id', $user->id)
            ->exists();
    }

    private function missingWorkspaceLoginError()
    {
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('saas-login')->withErrors([
            'login' => 'No workspace is attached to this user account. Please contact your workspace administrator.',
        ]);
    }

    private function isAssignedWorkspaceStaff(?User $user): bool
    {
        if (! $user || (int) ($user->company_id ?? 0) <= 0) {
            return false;
        }

        if ($user->isSuperAdmin() || $user->hasRole('state_manager') || $user->hasRole('deployment_manager')) {
            return false;
        }

        $company = Company::withoutGlobalScope('tenant')->find((int) $user->company_id);
        if (! $company) {
            return false;
        }

        return ! in_array((int) $user->id, array_filter([
            (int) ($company->user_id ?? 0),
            (int) ($company->owner_id ?? 0),
        ]), true);
    }

    private function forceAssignedWorkspaceSession(User $user): void
    {
        $company = Company::withoutGlobalScope('tenant')->find((int) $user->company_id);
        if (! $company) {
            return;
        }

        session()->forget(['url.intended']);
        session([
            'user_plan' => strtolower((string) ($company->plan ?? 'basic')),
            'current_tenant_id' => $company->id,
            'current_tenant_name' => $company->name ?? $company->company_name ?? 'Workspace',
            'workspace_context' => 'business',
        ]);
    }

    private function planTierWeight(?string $tier): int
    {
        return match (strtolower((string) $tier)) {
            'enterprise' => 3,
            'professional' => 2,
            'hotel' => 1,
            'starter' => 0,
            default => 1,
        };
    }

    private function filterPayloadForTable(string $table, array $payload): array
    {
        return app(SchemaColumnCache::class)->filterPayload($table, $payload);
    }

    private function normalizeDomainPrefix(string $value): string
    {
        $clean = strtolower(trim($value));
        if ($clean === '') {
            return '';
        }

        $clean = preg_replace('#^https?://#', '', $clean);
        $clean = trim((string) $clean, ". \t\n\r\0\x0B");

        $rootDomain = trim((string) config('session.domain', env('SESSION_DOMAIN', 'smartprobook.com')), ". \t\n\r\0\x0B");
        if ($rootDomain !== '' && str_ends_with($clean, '.'.$rootDomain)) {
            $clean = substr($clean, 0, -1 * (strlen($rootDomain) + 1));
        }

        $clean = trim((string) $clean, ". \t\n\r\0\x0B");
        $clean = preg_replace('/[^a-z0-9-]/', '', $clean);
        $clean = preg_replace('/-+/', '-', (string) $clean);

        return trim((string) $clean, '-');
    }

    /*
    |--------------------------------------------------------------------------
    | SETUP STORE — process domain setup
    | Route: POST /saas/setup   name: saas.store
    |--------------------------------------------------------------------------
    */
    public function store(Request $request)
    {
        $normalizedPrefix = $this->normalizeDomainPrefix((string) $request->domain_prefix);
        $request->merge(['domain_prefix' => $normalizedPrefix]);

        $subscription = Subscription::findOrFail($request->subscription_id);
        $user = auth()->user();

        if ($subscription->user_id !== $user->id) {
            abort(403, 'Unauthorized access.');
        }

        $isAdditionalBusiness = (bool) ($subscription->is_business_addition ?? false);
        $currentCompany = $subscription->company_id
            ? Company::withoutGlobalScope('tenant')->find($subscription->company_id)
            : ($isAdditionalBusiness ? null : Company::withoutGlobalScope('tenant')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)
                        ->orWhere('owner_id', $user->id);
                })
                ->first());

        $request->validate([
            'customer_name' => 'required|string|max:191',
            'domain_prefix' => [
                'required',
                'alpha_dash',
                Rule::unique('subscriptions', 'domain_prefix')->ignore($subscription->id),
                Rule::unique('companies', 'domain_prefix')->ignore($currentCompany?->id),
            ],
            'subscription_id' => 'required|exists:subscriptions,id',
            'branch_name' => 'required|string|max:191',
            'employees' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $prefix = strtolower((string) $request->domain_prefix);

            $subscription->update([
                'domain_prefix' => $prefix,
                'employee_size' => $request->employees,
            ]);

            $isTrialSubscription = $subscription->isTrial();
            $subscriptionPlanName = $subscription->planLabel();
            $isHotelPlan = str_contains(strtolower($subscriptionPlanName), 'hotel')
                || str_contains(strtolower($subscriptionPlanName), 'hospitality');
            $isLivestockPlan = str_contains(strtolower($subscriptionPlanName), 'livestock')
                || str_contains(strtolower($subscriptionPlanName), 'poultry');

            $companyPayload = $this->filterPayloadForTable('companies', [
                'user_id' => $user->id,
                'domain_prefix' => $prefix,
                'subdomain' => $prefix,
                'domain' => $prefix,
                'company_name' => (string) $request->customer_name,
                'name' => (string) $request->customer_name,
                'status' => $isTrialSubscription ? 'active' : 'pending',
                'owner_id' => $user->id,
                'plan' => $subscriptionPlanName,
                'industry' => $isHotelPlan ? 'hotel' : ($isLivestockPlan ? 'livestock' : null),
            ]);

            $company = $isAdditionalBusiness
                ? Company::withoutGlobalScope('tenant')->create($companyPayload)
                : Company::withoutGlobalScope('tenant')->updateOrCreate(['user_id' => $user->id], $companyPayload);

            $subscription->update(['company_id' => $company->id]);
            if ((int) ($user->getRawOriginal('company_id') ?? 0) === 0) {
                $user->update(['company_id' => $company->id]);
            }
            session([
                'current_tenant_id' => $company->id,
                'current_tenant_name' => $company->name ?? $company->company_name ?? 'Business',
                'workspace_context' => 'business',
            ]);
            $user->setAttribute('company_id', $company->id);

            $defaultBranch = app(ActiveBranchResolver::class)->seedDefaultBranch($user->fresh(), (string) $request->branch_name);
            if ($defaultBranch) {
                session([
                    'active_branch_id' => $defaultBranch['id'],
                    'active_branch_name' => $defaultBranch['name'],
                ]);
            }

            if (in_array($user->role, ['state_manager', 'deployment_manager', 'manager'])) {
                DeploymentManager::firstOrCreate(
                    ['user_id' => $user->id],
                    ['deployment_limit' => 100, 'commission_rate' => 35, 'status' => 'active']
                );
                $user->update(['status' => 'active', 'is_verified' => 1]);
                DB::commit();

                return redirect()->route('deployment.dashboard')
                    ->with('success', 'State manager hub initialized!');
            }

            if ($isTrialSubscription) {
                $subscription->setRelation('company', $company);
                $this->deployWorkspace($subscription->fresh(['user', 'company']));

                session([
                    'user_plan' => strtolower($subscription->plan ?? $subscription->plan_name ?? $company->plan ?? 'basic'),
                    'current_tenant_id' => $company->id,
                    'current_tenant_name' => $company->name ?? $company->company_name ?? 'Workspace',
                    'workspace_context' => 'business',
                ]);

                DB::commit();

                if (\App\Support\HotelAccess::userIsHotelTenant($user->fresh())) {
                    return redirect()->route('hotel.dashboard')
                        ->with('success', 'Your one-month hotel trial is active. Payment will be due after the trial ends.');
                }

                return redirect()->route('user.dashboard')
                    ->with('success', 'Your one-month free trial is active. Payment will be due after the trial ends.');
            }

            DB::commit();

            session()->forget(['creating_additional_business', 'additional_business_subscription_id']);

            return redirect()->route('saas.checkout', $subscription->id)
                ->with('success', 'Workspace configured! Proceed to payment.');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Workspace setup failed', ['error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'Setup failed: '.$e->getMessage());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | CHECKOUT PAGE
    | Route: GET /saas/checkout/{id}   name: saas.checkout
    |
    | Accessible by:
    |  - The subscription owner (regular customer logging in first time)
    |  - A deployment manager paying on behalf of a customer they created
    |
    | NEVER redirects to /home — that sends manager back to dashboard.
    |--------------------------------------------------------------------------
    */
    public function checkout($id)
    {
        $id = (int) $id;

        if (! $id) {
            $fallbackId = (int) (
                request()->query('sub_id')
                ?: session('deployment_subscription_id')
                ?: optional(Subscription::query()
                    ->where('user_id', auth()->id())
                    ->latest('id')
                    ->first())->id
            );

            if ($fallbackId > 0) {
                return redirect()->route('saas.checkout', $fallbackId);
            }

            return redirect()->route('membership-plans')
                ->with('error', 'Invalid subscription.');
        }

        try {
            // withoutGlobalScope('tenant'): deployment managers are cross-tenant — TenantScoped
            // would scope to manager's own company, blocking client subscriptions from being found.
            $subscription = Subscription::withoutGlobalScope('tenant')
                ->with(['user', 'company' => fn ($q) => $q->withoutGlobalScope('tenant')])
                ->findOrFail($id);

            $isDemoCheckout = (bool) optional($subscription->company)->is_demo
                || (bool) optional($subscription->user)->isDemoUser();
            $currentUser = auth()->user();

            if ($this->isAssignedWorkspaceStaff($currentUser)) {
                $this->forceAssignedWorkspaceSession($currentUser);

                return redirect()->route('user.dashboard');
            }

            if ($currentUser && $subscription->user_id !== $currentUser->id && $this->shouldShowMissingWorkspaceError($currentUser)) {
                return $this->missingWorkspaceLoginError();
            }

            if ($isDemoCheckout) {
                if (strtolower((string) $subscription->status) !== 'active') {
                    $subscription->forceFill(['status' => 'Active'])->save();
                }

                if (! in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)) {
                    $subscription->forceFill(['payment_status' => 'free'])->save();
                }

                session([
                    'user_plan' => strtolower((string) ($subscription->plan ?? $subscription->plan_name ?? optional($subscription->company)->plan ?? 'basic')),
                    'current_tenant_id' => (int) ($subscription->company_id ?? $subscription->user?->company_id ?? 0),
                    'current_tenant_name' => $subscription->company?->name ?? $subscription->company?->company_name ?? 'Demo Workspace',
                    'workspace_context' => 'business',
                    'is_demo_workspace' => true,
                ]);

                return redirect()->route('user.dashboard')
                    ->with('info', 'Demo workspace is already active. Checkout is skipped for demo users.');
            }

            $isTrialPaymentCheckout = (int) session('trial_payment_subscription_id', 0) === (int) $subscription->id
                && $subscription->isTrial();

            // Already paid / active -> keep users out of checkout/payment pages.
            // A manager-authorized early trial payment is the only exception.
            if (in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)
                || strtolower((string) $subscription->status) === 'active') {
                if (! $isTrialPaymentCheckout) {
                    return redirect()->route('home')
                        ->with('info', 'Your subscription is already active.');
                }
            }

            if ($isTrialPaymentCheckout && ! $subscription->isValid()) {
                return redirect()->route('home')
                    ->with('error', 'This trial is no longer active and cannot be paid through this link.');
            }

            $isDeploymentCheckout = $this->isDeploymentCheckout($subscription);
            $resolvedManagerId = $this->resolveDeploymentManagerId($subscription);
            $isSuperAdminCheckout = $currentUser && $currentUser->isSuperAdmin();
            $isManagerRecord = DeploymentManager::where('user_id', $currentUser->id)->exists();
            $isResolvedManager = $resolvedManagerId > 0 && (int) $currentUser->id === (int) $resolvedManagerId;
            $isSessionManager = $isDeploymentCheckout
                && (int) session('deployment_manager_id', 0) === (int) $currentUser->id;
            $isManager = $isManagerRecord || $isResolvedManager || $isSessionManager;
            $deploymentManager = null;

            // Keep manager identity intact for deployment-assisted checkout.
            // Switching auth user here can cause wrong dashboard/sidebar context on failure.
            if ($isManager && $isDeploymentCheckout) {
                session([
                    'checkout_from_deployment' => true,
                    'deployment_manager_id' => $currentUser->id,
                    'deployment_return_manager_id' => $currentUser->id,
                    'deployment_customer_id' => $subscription->user_id,
                    'deployment_company_id' => $subscription->company_id,
                    'deployment_subscription_id' => $subscription->id,
                ]);
                session()->save();
            }

            if ($isDeploymentCheckout) {
                $deploymentManagerId = $resolvedManagerId;
                if ($deploymentManagerId) {
                    $deploymentManager = DeploymentManager::with('user')->find($deploymentManagerId);
                }
            }

            // Auth check: own subscription OR a deployment manager
            if ($subscription->user_id !== $currentUser->id && ! $isManager && ! $isSuperAdminCheckout) {
                Log::warning('Unauthorized checkout attempt', [
                    'subscription_owner' => $subscription->user_id,
                    'current_user' => $currentUser->id,
                ]);

                // Do NOT redirect to /home — redirect to dashboard instead
                return redirect()->route('deployment.dashboard')
                    ->with('error', 'You do not have permission to access that checkout.');
            }

            Log::info('Checkout loaded', [
                'subscription_id' => $subscription->id,
                'by' => $currentUser->id,
                'is_manager' => $isManager,
                'is_manager_record' => $isManagerRecord,
                'is_resolved_manager' => $isResolvedManager,
                'is_session_manager' => $isSessionManager,
                'is_super_admin' => $isSuperAdminCheckout,
                'is_deployment_checkout' => $isDeploymentCheckout,
            ]);

            $bankAccounts = collect();
            if (Schema::hasTable('banks')) {
                $columns = ['id'];

                foreach (['name', 'account_number', 'account_holder_name', 'branch'] as $column) {
                    if (Schema::hasColumn('banks', $column)) {
                        $columns[] = $column;
                    }
                }

                $bankAccounts = Bank::query()
                    ->select($columns)
                    ->when(in_array('name', $columns, true), fn ($q) => $q->orderBy('name'))
                    ->get();
            }

            $availableGateways = $this->availableCheckoutGateways();
            $gatewayAvailability = [
                'stripe' => in_array('stripe', $availableGateways, true),
                'paystack' => in_array('paystack', $availableGateways, true),
                'flutterwave' => in_array('flutterwave', $availableGateways, true),
            ];
            $defaultGateway = $availableGateways[0] ?? 'paystack';

            return view('Saas.checkout', [
                'subscription' => $subscription,
                'isDeploymentCheckout' => $isDeploymentCheckout,
                'isManager' => $isManager,
                'deploymentManager' => $deploymentManager,
                'bankAccounts' => $bankAccounts,
                'stripePublishableKey' => $this->resolveStripePublishableKey(),
                'gatewayAvailability' => $gatewayAvailability,
                'defaultGateway' => $defaultGateway,
                'gatewayConfigurationIssue' => $availableGateways === [],
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $fallbackId = (int) optional(Subscription::query()
                ->where('user_id', auth()->id())
                ->latest('id')
                ->first())->id;
            if ($fallbackId > 0 && $fallbackId !== $id) {
                return redirect()->route('saas.checkout', $fallbackId);
            }

            return redirect()->route('membership-plans')
                ->with('error', 'Subscription not found.');
        } catch (\Exception $e) {
            Log::error('Checkout error', ['id' => $id, 'error' => $e->getMessage()]);
            $fallbackId = (int) optional(Subscription::query()
                ->where('user_id', auth()->id())
                ->latest('id')
                ->first())->id;
            if ($fallbackId > 0 && $fallbackId !== $id) {
                return redirect()->route('saas.checkout', $fallbackId);
            }

            return redirect()->route('membership-plans')
                ->with('error', 'An error occurred. Please try again.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PROCESS PAYMENT — gateway selection
    | Route: POST /saas/payment/process/{id}   name: saas.payment.process.checkout
    |--------------------------------------------------------------------------
    */
    public function processPayment(Request $request, $id)
    {
        Log::info('processPayment hit', [
            'subscription_id' => (int) $id,
            'actor_user_id' => auth()->id(),
            'gateway' => $request->input('gateway'),
            'has_reference' => (bool) $request->input('transfer_reference'),
        ]);

        // withoutGlobalScope('tenant'): allows deployment manager to process payment for client subscriptions.
        $subscription = Subscription::withoutGlobalScope('tenant')->findOrFail($id);
        $currentUser = auth()->user();

        if ($this->isAssignedWorkspaceStaff($currentUser)) {
            return redirect()->route('subscription.expired')
                ->with('error', 'Only the business owner can pay for the workspace subscription.');
        }

        $isSuperAdminCheckout = $currentUser && $currentUser->isSuperAdmin();
        $resolvedManagerId = $this->resolveDeploymentManagerId($subscription);
        $isDeploymentManager = $currentUser && (
            DeploymentManager::where('user_id', $currentUser->id)->exists()
            || ($resolvedManagerId > 0 && (int) $currentUser->id === (int) $resolvedManagerId)
        );

        abort_unless(
            $currentUser
            && ((int) $subscription->user_id === (int) $currentUser->id || $isDeploymentManager || $isSuperAdminCheckout),
            403
        );

        if ((int) $subscription->user_id !== (int) $currentUser->id
            && ! filter_var(trim((string) $currentUser->email), FILTER_VALIDATE_EMAIL)) {
            $message = 'Add a valid email address to your account before paying for this subscription.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : redirect()->route('saas.checkout', $subscription->id)->with('error', $message);
        }

        $isTrialPaymentCheckout = (int) session('trial_payment_subscription_id', 0) === (int) $subscription->id
            && $subscription->isTrial()
            && $subscription->isValid();

        if (
            in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)
            || in_array(strtolower((string) $subscription->status), ['active', 'trial'], true)
        ) {
            if (! $isTrialPaymentCheckout) {
                return redirect()->route('home')
                    ->with('info', 'Your subscription is already active.');
            }
        }

        $availableGateways = $this->availableCheckoutGateways();
        if ($availableGateways === []) {
            return redirect()->route('saas.checkout', $subscription->id)
                ->with('error', 'No payment gateway is configured yet. Please contact support to enable checkout.');
        }

        $request->validate([
            'gateway' => 'required|string|in:'.implode(',', $availableGateways),
        ]);

        return match ((string) $request->input('gateway')) {
            'stripe' => $this->initStripe($subscription, $request),
            'flutterwave' => $this->initFlutterwave($subscription),
            default => $this->initPaystack($subscription),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | GATEWAY INITIATORS
    |--------------------------------------------------------------------------
    */
    private function initStripe(Subscription $subscription, Request $request)
    {
        $secretSource = 'none';
        $secret = $this->resolveStripeSecret();
        if ($secret !== '') {
            $envSecret = trim((string) config('services.stripe.secret'));
            if ($this->isUsableStripeSecret($envSecret)) {
                $secretSource = '.env';
            } else {
                $dbSecret = trim((string) $this->getSensitiveSetting('stripe_secret', ''));
                $secretSource = $this->isUsableStripeSecret($dbSecret) ? 'settings' : 'unknown';
            }
        }

        Log::info('Stripe key resolution', [
            'subscription_id' => $subscription->id,
            'source' => $secretSource,
            'mode' => str_starts_with($secret, 'sk_live_') ? 'live' : (str_starts_with($secret, 'sk_test_') ? 'test' : 'invalid'),
            'usable' => $secret !== '',
        ]);

        if ($secret === '') {
            if ($this->shouldSimulateGatewayInLocal()) {
                $localReference = 'LOCAL-STRIPE-'.$subscription->id.'-'.Str::upper(Str::random(8));
                $localCallback = route('saas.payment.callback', [
                    'sub_id' => $subscription->id,
                    'gateway' => 'stripe',
                    'reference' => $localReference,
                ]);

                if ($request->expectsJson()) {
                    return response()->json([
                        'local_simulated' => true,
                        'redirect_url' => $localCallback,
                    ]);
                }

                return redirect()->away($localCallback);
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Stripe secret key is missing or invalid. Update it in Payment Settings.',
                ], 422);
            }

            return redirect()->route('saas.checkout', $subscription->id)
                ->with('error', 'Stripe secret key is missing or invalid. Update it in Payment Settings.');
        }

        $embedded = $request->boolean('embedded')
            || strtolower((string) $request->input('ui_mode')) === 'embedded'
            || $request->expectsJson();

        $amountKobo = max(1, (int) round(((float) $subscription->amount) * 100));
        $planName = (string) ($subscription->plan_name ?? $subscription->plan ?? 'Subscription');
        $customerEmail = $this->checkoutCustomerEmail($subscription);
        $returnUrl = route('saas.payment.callback', [
            'sub_id' => $subscription->id,
            'gateway' => 'stripe',
        ]).'&reference={CHECKOUT_SESSION_ID}';
        $cancelUrl = route('saas.checkout', $subscription->id).'?payment=cancelled';

        try {
            $payload = [
                'mode' => 'payment',
                'customer_email' => $customerEmail,
                'line_items[0][price_data][currency]' => 'ngn',
                'line_items[0][price_data][unit_amount]' => $amountKobo,
                'line_items[0][price_data][product_data][name]' => 'SmartProbook '.$planName,
                'line_items[0][quantity]' => 1,
                'metadata[subscription_id]' => (string) $subscription->id,
                'metadata[user_id]' => (string) $subscription->user_id,
            ];

            if ($embedded) {
                $payload['ui_mode'] = 'embedded';
                $payload['return_url'] = $returnUrl;
                $payload['redirect_on_completion'] = 'always';
            } else {
                $payload['success_url'] = $returnUrl;
                $payload['cancel_url'] = $cancelUrl;
            }

            $response = Http::asForm()
                ->withToken($secret)
                ->acceptJson()
                ->post('https://api.stripe.com/v1/checkout/sessions', $payload);

            if (! $response->successful()) {
                $stripeError = (string) data_get($response->json(), 'error.message', '');
                Log::error('Stripe session init failed', [
                    'subscription_id' => $subscription->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                $message = $stripeError !== '' ? ('Stripe error: '.$stripeError) : 'Unable to initialize Stripe checkout right now.';
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 422);
                }

                return $this->redirectToCheckoutAfterPaymentIssue($subscription, $message);
            }

            if ($embedded) {
                $clientSecret = (string) $response->json('client_secret', '');
                $sessionId = (string) $response->json('id', '');

                if ($clientSecret === '' || $sessionId === '') {
                    if ($request->expectsJson()) {
                        return response()->json(['message' => 'Stripe embedded checkout token was not returned.'], 422);
                    }

                    return $this->redirectToCheckoutAfterPaymentIssue(
                        $subscription,
                        'Stripe embedded checkout token was not returned.'
                    );
                }

                return response()->json([
                    'client_secret' => $clientSecret,
                    'session_id' => $sessionId,
                ]);
            }

            $url = (string) $response->json('url', '');
            if ($url === '') {
                return $this->redirectToCheckoutAfterPaymentIssue(
                    $subscription,
                    'Stripe checkout URL was not returned.'
                );
            }

            return redirect()->away($url);
        } catch (\Throwable $e) {
            Log::error('Stripe session init exception', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Stripe checkout is temporarily unavailable.'], 500);
            }

            return $this->redirectToCheckoutAfterPaymentIssue(
                $subscription,
                'Stripe checkout is temporarily unavailable.'
            );
        }
    }

    private function initPaystack(Subscription $subscription)
    {
        $secret = $this->resolvePaystackSecret();
        if ($secret === '') {
            if ($this->shouldSimulateGatewayInLocal()) {
                return redirect()->route('saas.payment.callback', [
                    'sub_id' => $subscription->id,
                    'gateway' => 'paystack',
                    'reference' => 'LOCAL-PAYSTACK-'.$subscription->id.'-'.Str::upper(Str::random(8)),
                ]);
            }

            return redirect()->route('saas.checkout', $subscription->id)
                ->with('error', 'Paystack secret key is missing or invalid. Update it in Payment Settings.');
        }

        $amountKobo = max(1, (int) round(((float) $subscription->amount) * 100));
        $reference = 'SPB-PSK-'.$subscription->id.'-'.Str::upper(Str::random(12));
        $callbackUrl = route('saas.payment.callback', [
            'sub_id' => $subscription->id,
            'gateway' => 'paystack',
        ]);

        try {
            $pendingUpdate = [
                'payment_gateway' => 'paystack',
                'transaction_reference' => $reference,
            ];

            if (Schema::hasColumn('subscriptions', 'payment_reference')) {
                $pendingUpdate['payment_reference'] = $reference;
            }

            $subscription->update($this->filterPayloadForTable('subscriptions', $pendingUpdate));

            $response = Http::withToken($secret)
                ->acceptJson()
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $this->checkoutCustomerEmail($subscription),
                    'amount' => $amountKobo,
                    'reference' => $reference,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'product' => 'smartprobook',
                        'subscription_id' => (string) $subscription->id,
                        'user_id' => (string) $subscription->user_id,
                        'expected_amount' => (string) $subscription->amount,
                        'expected_currency' => 'NGN',
                    ],
                ]);

            if (! $response->successful() || ! (bool) $response->json('status')) {
                Log::error('Paystack init failed', [
                    'subscription_id' => $subscription->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return $this->redirectToCheckoutAfterPaymentIssue($subscription, 'Unable to initialize Paystack right now.');
            }

            $url = (string) data_get($response->json(), 'data.authorization_url', '');
            if ($url === '') {
                return $this->redirectToCheckoutAfterPaymentIssue(
                    $subscription,
                    'Paystack checkout URL was not returned.'
                );
            }

            return redirect()->away($url);
        } catch (\Throwable $e) {
            Log::error('Paystack init exception', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage(),
            ]);

            return $this->redirectToCheckoutAfterPaymentIssue(
                $subscription,
                'Paystack checkout is temporarily unavailable.'
            );
        }
    }

    private function initFlutterwave(Subscription $subscription)
    {
        $secret = $this->resolveFlutterwaveSecret();
        if ($secret === '') {
            if ($this->shouldSimulateGatewayInLocal()) {
                $txRef = 'LOCAL-FLW-'.$subscription->id.'-'.Str::upper(Str::random(8));

                return redirect()->route('saas.payment.callback', [
                    'sub_id' => $subscription->id,
                    'gateway' => 'flutterwave',
                    'reference' => $txRef,
                    'tx_ref' => $txRef,
                    'transaction_id' => $txRef,
                ]);
            }

            return $this->redirectToCheckoutAfterPaymentIssue(
                $subscription,
                'Flutterwave secret key is missing or invalid. Update it in Payment Settings.'
            );
        }

        $txRef = 'SPB-FLW-'.$subscription->id.'-'.Str::upper(Str::random(10));
        $callbackUrl = route('saas.payment.callback', [
            'sub_id' => $subscription->id,
            'gateway' => 'flutterwave',
        ]);

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->post('https://api.flutterwave.com/v3/payments', [
                    'tx_ref' => $txRef,
                    'amount' => (float) $subscription->amount,
                    'currency' => 'NGN',
                    'redirect_url' => $callbackUrl,
                    'customer' => [
                        'email' => $this->checkoutCustomerEmail($subscription),
                        'name' => $this->checkoutCustomerName($subscription),
                    ],
                    'meta' => [
                        'subscription_id' => (string) $subscription->id,
                        'user_id' => (string) $subscription->user_id,
                    ],
                    'customizations' => [
                        'title' => 'SmartProbook Subscription',
                    ],
                ]);

            if (! $response->successful() || strtolower((string) $response->json('status')) !== 'success') {
                Log::error('Flutterwave init failed', [
                    'subscription_id' => $subscription->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return $this->redirectToCheckoutAfterPaymentIssue($subscription, 'Unable to initialize Flutterwave right now.');
            }

            $url = (string) data_get($response->json(), 'data.link', '');
            if ($url === '') {
                return $this->redirectToCheckoutAfterPaymentIssue(
                    $subscription,
                    'Flutterwave checkout URL was not returned.'
                );
            }

            return redirect()->away($url);
        } catch (\Throwable $e) {
            Log::error('Flutterwave init exception', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage(),
            ]);

            return $this->redirectToCheckoutAfterPaymentIssue(
                $subscription,
                'Flutterwave checkout is temporarily unavailable.'
            );
        }
    }

    private function initBankTransfer(Subscription $subscription, Request $request)
    {
        $updates = [
            'payment_gateway' => 'bank_transfer',
            'payment_status' => 'pending_verification',
            'status' => 'Pending',
            'transfer_bank_id' => $request->input('transfer_bank_id'),
            'transfer_reference' => trim((string) $request->input('transfer_reference')),
            'transfer_payer_name' => trim((string) $request->input('transfer_payer_name')),
            'transfer_submitted_at' => now(),
        ];

        if ($request->hasFile('transfer_proof')) {
            $updates['transfer_proof'] = $request->file('transfer_proof')->store('transfers', 'public');
        }

        foreach (array_keys($updates) as $column) {
            if (! Schema::hasColumn('subscriptions', $column)) {
                unset($updates[$column]);
            }
        }

        $subscription->update($updates);

        return redirect()->route('saas.checkout', $subscription->id)
            ->with('success', 'Bank transfer submitted successfully. Your payment is awaiting verification.');
    }

    /*
    |--------------------------------------------------------------------------
    | PAYMENT CALLBACK — verify & route to correct handler
    | Route: GET/POST /saas/payment/callback   name: saas.payment.callback
    |
    | FIX: Detects deployment checkout via BOTH session AND database (deployed_by).
    | This means even if session is lost, deployment payments are handled correctly.
    |--------------------------------------------------------------------------
    */
    public function handlePaymentCallback(Request $request)
    {
        $subId = $request->sub_id ?? $request->query('sub_id');
        $gateway = strtolower((string) ($request->gateway ?? $request->query('gateway') ?? 'stripe'));
        $reference = (string) ($request->reference ?? $request->query('reference') ?? '');

        if ($reference === '' && $gateway === 'flutterwave') {
            $reference = (string) ($request->query('tx_ref') ?? $request->input('tx_ref') ?? '');
        }

        if (! $subId) {
            return redirect()->route('membership-plans')
                ->with('error', 'Missing payment verification data.');
        }

        // withoutGlobalScope('tenant'): deployment manager callbacks must resolve client subscriptions.
        $subscription = Subscription::withoutGlobalScope('tenant')
            ->with(['user', 'company' => fn ($q) => $q->withoutGlobalScope('tenant')])
            ->findOrFail($subId);

        $verification = $this->verifyPayment($reference, $gateway, $request, $subscription);
        if (! (bool) ($verification['ok'] ?? false)) {
            return $this->redirectToCheckoutAfterPaymentIssue(
                $subscription,
                'We could not confirm the payment. Your registration is saved. Check with your payment provider before retrying to make sure you were not charged.'
            );
        }
        $reference = (string) ($verification['reference'] ?? $reference);

        if ($this->paymentReferenceBelongsToAnotherSubscription($reference, $subscription)) {
            Log::warning('Payment callback rejected because reference is already tied to another subscription.', [
                'subscription_id' => $subscription->id,
                'gateway' => $gateway,
                'reference' => $reference,
            ]);

            return redirect()->route('saas.checkout', $subscription->id)
                ->with('error', 'Payment reference could not be matched to this subscription. Please contact support.');
        }

        // ── DEPLOYMENT DETECTION: session OR database ──
        $isDeploymentBySession = session()->has('checkout_from_deployment');
        $resolvedManagerId = $this->resolveDeploymentManagerId($subscription);
        $isDeploymentByDB = (bool) $resolvedManagerId;

        if ($isDeploymentBySession || $isDeploymentByDB) {
            Log::info('Routing to deployment payment handler', [
                'via_session' => $isDeploymentBySession,
                'via_db' => $isDeploymentByDB,
                'deployed_by' => $subscription->deployed_by,
                'resolved_manager_id' => $resolvedManagerId,
            ]);

            return $this->handleDeploymentPayment($subscription, $reference);
        }

        return $this->handleRegularPayment($subscription, $reference);
    }

    /*
    |--------------------------------------------------------------------------
    | REGULAR PAYMENT — self-registered customers
    |--------------------------------------------------------------------------
    */
    private function handleRegularPayment($subscription, $reference)
    {
        DB::beginTransaction();
        $provisioningWarning = false;
        $notificationWarning = false;
        try {
            $subscription = Subscription::withoutGlobalScope('tenant')
                ->with(['user', 'company' => fn ($q) => $q->withoutGlobalScope('tenant')])
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->subscriptionIsAlreadyPaid($subscription)) {
                DB::commit();
                session(['last_paid_subscription_id' => $subscription->id]);

                return redirect()->route('saas.success', ['id' => $subscription->id])
                    ->with('info', 'Payment was already confirmed for this subscription.');
            }

            $startDate = now();
            $endDate = Subscription::initialPaidTermEndDate($startDate, $subscription->billing_cycle);

            $subscriptionUpdateData = [
                'status' => 'Active',
                'payment_status' => 'paid',
                'transaction_reference' => $reference,
                'payment_date' => now(),
                'paid_at' => now(),
                'start_date' => $startDate,
                'end_date' => $endDate,
            ];

            if (Schema::hasColumn('subscriptions', 'payment_gateway')) {
                $subscriptionUpdateData['payment_gateway'] = request('gateway', request()->query('gateway', 'stripe'));
            }
            if (Schema::hasColumn('subscriptions', 'payment_reference')) {
                $subscriptionUpdateData['payment_reference'] = $reference;
            }

            if (Schema::hasColumn('subscriptions', 'activated_at')) {
                $subscriptionUpdateData['activated_at'] = now();
            }

            $subscription->update($subscriptionUpdateData);

            if ($subscription->company) {
                $companyUpdateData = ['status' => 'active'];
                if (Schema::hasColumn('companies', 'subscription_start')) {
                    $companyUpdateData['subscription_start'] = $startDate;
                }
                if (Schema::hasColumn('companies', 'subscription_end')) {
                    $companyUpdateData['subscription_end'] = $endDate;
                }
                $subscription->company->update($companyUpdateData);
            }

            if ($subscription->user) {
                $userUpdateData = [
                    'is_verified' => 1,
                    'email_verified_at' => now(),
                ];

                if (! $subscription->is_business_addition
                    || (int) ($subscription->user->getRawOriginal('company_id') ?? 0) === 0) {
                    $userUpdateData['company_id'] = $subscription->company_id;
                }

                if (Schema::hasColumn('users', 'status')) {
                    $userUpdateData['status'] = 'active';
                }

                $subscription->user->update($userUpdateData);
            }

            if ($this->isSeatUpgradeSubscription($subscription)) {
                $this->applyPaidSeatUpgrade($subscription);
            } else {
                // Payment success should not be rolled back by retryable provisioning issues.
                try {
                    $this->deployWorkspace($subscription);
                } catch (\Throwable $workspaceError) {
                    $provisioningWarning = true;
                    Log::warning('Workspace provisioning failed after regular payment activation', [
                        'subscription_id' => $subscription->id,
                        'error' => $workspaceError->getMessage(),
                    ]);
                }
            }

            DB::commit();

            try {
                $this->sendWelcomeEmail($subscription->user, $subscription, $subscription->company);
            } catch (\Throwable $mailError) {
                $notificationWarning = true;
                Log::warning('Welcome email failed after regular payment activation', [
                    'subscription_id' => $subscription->id,
                    'error' => $mailError->getMessage(),
                ]);
            }

            session(['last_paid_subscription_id' => $subscription->id]);

            $successRedirect = redirect()->route('saas.success', ['id' => $subscription->id]);
            if ($provisioningWarning || $notificationWarning) {
                return $successRedirect->with(
                    'warning',
                    'Payment was confirmed. Your workspace is being finalized in the background.'
                );
            }

            return $successRedirect;

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Regular payment failed', ['error' => $e->getMessage()]);

            return redirect()->route('saas.checkout', $subscription->id)
                ->with('error', 'Activation failed. Please contact support.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DEPLOYMENT PAYMENT — manager paying for a customer
    |--------------------------------------------------------------------------
    */
    private function handleDeploymentPayment($subscription, $reference)
    {
        DB::beginTransaction();
        $provisioningWarning = false;
        $notificationWarning = false;
        try {
            $subscription = Subscription::withoutGlobalScope('tenant')
                ->with(['user', 'company' => fn ($q) => $q->withoutGlobalScope('tenant')])
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->firstOrFail();

            $managerId = $this->resolveDeploymentManagerId($subscription);

            if ($this->subscriptionIsAlreadyPaid($subscription) && ! $subscription->isTrial()) {
                DB::commit();
                session([
                    'last_paid_subscription_id' => $subscription->id,
                    'deployment_return_manager_id' => $managerId,
                ]);

                return redirect()->route('deployment.dashboard')
                    ->with('info', 'Payment was already confirmed for this customer.');
            }

            $startDate = now();
            $endDate = Subscription::initialPaidTermEndDate($startDate, $subscription->billing_cycle);

            // 1. Activate subscription
            $subscriptionUpdateData = [
                'status' => 'Active',
                'payment_status' => 'paid',
                'transaction_reference' => $reference,
                'payment_date' => now(),
                'paid_at' => now(),
                'start_date' => $startDate,
                'end_date' => $endDate,
            ];

            if (Schema::hasColumn('subscriptions', 'payment_gateway')) {
                $subscriptionUpdateData['payment_gateway'] = request('gateway', request()->query('gateway', 'stripe'));
            }
            if (Schema::hasColumn('subscriptions', 'payment_reference')) {
                $subscriptionUpdateData['payment_reference'] = $reference;
            }

            if (Schema::hasColumn('subscriptions', 'activated_at')) {
                $subscriptionUpdateData['activated_at'] = now();
            }
            if ($managerId && Schema::hasColumn('subscriptions', 'deployed_by')) {
                $subscriptionUpdateData['deployed_by'] = $managerId;
            }

            $subscription->update($subscriptionUpdateData);

            // 2. Activate company — load without TenantScoped so client company is resolved correctly.
            $company = $subscription->company
                ?? Company::withoutGlobalScope('tenant')->find($subscription->company_id);
            if ($company) {
                $companyUpdateData = [
                    'status' => 'active',
                ];

                if (Schema::hasColumn('companies', 'subscription_start')) {
                    $companyUpdateData['subscription_start'] = $startDate;
                }
                if (Schema::hasColumn('companies', 'subscription_end')) {
                    $companyUpdateData['subscription_end'] = $endDate;
                }

                if ($managerId && Schema::hasColumn('companies', 'deployed_by')) {
                    $companyUpdateData['deployed_by'] = $managerId;
                }

                $company->update($companyUpdateData);
                $subscription->setRelation('company', $company);
            }

            // 3. Activate customer — User model has no TenantScoped, but load directly for reliability.
            $customer = $subscription->user ?? User::find($subscription->user_id);
            if ($customer) {
                $customerUpdateData = [
                    'is_verified' => 1,
                    'email_verified_at' => now(),
                    'company_id' => $company?->id,
                ];

                if (Schema::hasColumn('users', 'status')) {
                    $customerUpdateData['status'] = 'active';
                }

                $customer->update($customerUpdateData);
            }

            if ($this->isSeatUpgradeSubscription($subscription)) {
                $this->applyPaidSeatUpgrade($subscription);
            } else {
                // Payment success should not be rolled back by retryable provisioning issues.
                try {
                    $this->deployWorkspace($subscription);
                } catch (\Throwable $workspaceError) {
                    $provisioningWarning = true;
                    Log::warning('Workspace provisioning failed after deployment payment activation', [
                        'subscription_id' => $subscription->id,
                        'error' => $workspaceError->getMessage(),
                    ]);
                }
            }

            // 4. Record commission across configured commission tables.
            $commissionAmount = $this->recordDeploymentCommission($subscription, $managerId, $company?->id);

            $regData = session('pending_registration', []);

            DB::commit();

            try {
                if (! empty($regData['password'])) {
                    $this->sendDeploymentWelcomeEmail($company, $customer, $regData['password']);
                } else {
                    $this->sendWelcomeEmail($customer, $subscription, $company);
                }
            } catch (\Throwable $mailError) {
                $notificationWarning = true;
                Log::warning('Welcome email failed after deployment payment activation', [
                    'subscription_id' => $subscription->id,
                    'error' => $mailError->getMessage(),
                ]);
            }

            // Keep the deployment manager signed in after customer payment to preserve
            // dashboard continuity and avoid losing manager-specific metrics context.
            $currentActorId = (int) optional(auth()->user())->id;
            if ($managerId && $currentActorId !== $managerId) {
                Auth::loginUsingId($managerId);
                session()->regenerate();
            }

            // Store manager reference — DO NOT set current_tenant_id (that belongs to regular customers).
            // Setting current_tenant_id to the client's company here causes route() to resolve under
            // the client's subdomain, sending the manager to e.g. ojo.smartprobook.com/deployment/dashboard.
            session([
                'last_paid_subscription_id' => $subscription->id,
                'deployment_return_manager_id' => $managerId,
                'last_deployment_customer_id' => $customer?->id,
            ]);

            // Clear all deployment session data
            session()->forget([
                'checkout_from_deployment',
                'pending_registration',
                'deployment_manager_id',
                'deployment_customer_id',
                'deployment_company_id',
                'deployment_commission_rate',
                'deployment_plan_name',
                'deployment_subscription_id',
                'trial_payment_subscription_id',
                'current_tenant_id',
                'current_tenant_name',
            ]);

            Log::info('Deployment payment activated', [
                'subscription_id' => $subscription->id,
                'manager_id' => $managerId,
                'customer_id' => $customer?->id,
                'commission' => $commissionAmount,
                'authenticated_as' => auth()->id(),
            ]);

            // Redirect manager back to deployment dashboard on the main app domain,
            // not to saas.success (which generates URLs in the client's tenant context).
            $prefix = $company?->domain_prefix ?? $subscription->domain_prefix;
            $mainDomain = trim((string) config('session.domain', env('SESSION_DOMAIN', 'smartprobook.com')), ". \t\n\r\0\x0B");
            $workspaceUrl = $prefix ? 'https://'.$prefix.'.'.$mainDomain : null;

            $successMsg = 'Payment confirmed! Customer workspace is now live.';
            if ($workspaceUrl) {
                $successMsg .= ' Workspace: '.$workspaceUrl;
            }
            if ($provisioningWarning || $notificationWarning) {
                $successMsg = 'Payment confirmed. Workspace finishing steps are running in the background.';
            }

            return redirect()->route('deployment.dashboard')->with('success', $successMsg);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Deployment payment failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()->route('saas.checkout', $subscription->id)
                ->with('warning', 'Payment recorded but provisioning was incomplete. Please contact support.');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SUCCESS — regular customer success page (used by handleRegularPayment)
    | Route: GET /saas/success/{id}   name: saas.success
    |--------------------------------------------------------------------------
    */
    public function success(Request $request, $id)
    {
        // withoutGlobalScope('tenant'): deployment manager views success page for client subscriptions.
        $subscription = Subscription::withoutGlobalScope('tenant')
            ->with(['user', 'company' => fn ($q) => $q->withoutGlobalScope('tenant')])
            ->findOrFail($id);
        $domain = $this->resolveSessionDomain();
        $protocol = $this->resolveWorkspaceProtocol();
        $prefix = $subscription->domain_prefix ?? $subscription->company?->domain_prefix;

        $workspaceUrl = $this->buildTenantDashboardUrl($prefix, $domain, $protocol);

        $currentUser = auth()->user();
        if ($currentUser && (int) $subscription->user_id === (int) $currentUser->id && $subscription->company_id) {
            session([
                'current_tenant_id' => (int) $subscription->company_id,
                'current_tenant_name' => $subscription->company?->name ?? $subscription->company?->company_name ?? 'Business',
                'workspace_context' => 'business',
                'user_plan' => strtolower($subscription->planLabel()),
            ]);
            $currentUser->setAttribute('company_id', (int) $subscription->company_id);
            session()->forget(['creating_additional_business', 'additional_business_subscription_id']);
        }

        if (app()->environment('local')) {
            session(['current_tenant_id' => $subscription->company_id]);
            $workspaceUrl = route('home');
        }

        $isManager = $currentUser
            ? DeploymentManager::where('user_id', $currentUser->id)->exists()
            : false;

        return view('Saas.success', [
            'subscription' => $subscription,
            'workspace_url' => $workspaceUrl,
            'workspaceUrl' => $workspaceUrl,
            'company' => $subscription->company,
            'domain' => $domain,
            'isManager' => $isManager,
            'returnUrl' => $isManager ? route('deployment.dashboard') : route('home'),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | PAYMENT SUCCESS — deployment manager success page
    | Route: GET /saas/payment/success   name: saas.payment.success
    |
    | Goes here directly after deployment payment — skips /home entirely.
    | The $isManager flag drives whether to show manager or customer view.
    |--------------------------------------------------------------------------
    */
    public function paymentSuccess()
    {
        $subscriptionId = session('last_paid_subscription_id');
        $currentUser = auth()->user();
        $isManager = DeploymentManager::where('user_id', $currentUser->id)->exists();

        $subscription = $subscriptionId
            ? Subscription::with(['user', 'company'])->find($subscriptionId)
            : null;

        // Fallback: find most recently paid subscription
        if (! $subscription) {
            $subscription = $isManager
                ? Subscription::with(['user', 'company'])
                    ->where('deployed_by', $currentUser->id)
                    ->where('payment_status', 'paid')
                    ->latest('paid_at')
                    ->first()
                : Subscription::with(['user', 'company'])
                    ->where('user_id', $currentUser->id)
                    ->where('payment_status', 'paid')
                    ->latest('paid_at')
                    ->first();
        }

        $domain = $this->resolveSessionDomain();
        $prefix = $subscription?->domain_prefix
                        ?? $subscription?->company?->domain_prefix;
        $workspaceUrl = $this->buildTenantDashboardUrl($prefix, $domain, $this->resolveWorkspaceProtocol());

        return view('Saas.success', [
            'subscription' => $subscription,
            'workspaceUrl' => $workspaceUrl,
            'isManager' => $isManager,
            'returnUrl' => $isManager ? route('deployment.dashboard') : route('home'),
            'domain' => $domain,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | SWITCH BACK TO DEPLOYMENT MANAGER
    | Route: GET /saas/switch-back-manager   name: saas.switch-back-manager
    |--------------------------------------------------------------------------
    */
    public function switchBackToManager()
    {
        $managerId = (int) session('deployment_return_manager_id');

        if (! $managerId) {
            return redirect()->route('home')
                ->with('warning', 'Manager return session is no longer available.');
        }

        $managerUser = User::find($managerId);
        $isManager = $managerUser
            && DeploymentManager::where('user_id', $managerId)->exists();

        if (! $isManager) {
            return redirect()->route('home')
                ->with('error', 'Unable to switch back to deployment manager.');
        }

        Auth::loginUsingId($managerId);
        session()->forget('deployment_return_manager_id');

        return redirect()->route('deployment.dashboard')
            ->with('success', 'Switched back to deployment manager dashboard.');
    }

    /*
    |--------------------------------------------------------------------------
    | PAYMENT CANCEL
    |--------------------------------------------------------------------------
    */
    public function paymentCancel()
    {
        return view('subscriptions.cancel');
    }

    /*
    |--------------------------------------------------------------------------
    | ADMIN: subscriptions list
    |--------------------------------------------------------------------------
    */
    public function index()
    {
        $subscriptions = Subscription::with(['user', 'company'])->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('SuperAdmin.subscription', compact('subscriptions'));
    }

    public function show($id)
    {
        $subscription = Subscription::with(['user', 'company'])->findOrFail($id);

        if (view()->exists('SuperAdmin.subscriptions.show')) {
            return view('SuperAdmin.subscriptions.show', compact('subscription'));
        }

        if (view()->exists('SuperAdmin.subscription-show')) {
            return view('SuperAdmin.subscription-show', compact('subscription'));
        }

        return redirect()->route('super_admin.subscriptions.index')
            ->with('info', 'Subscription details loaded. A dedicated details page is not configured yet.');
    }

    public function edit($id)
    {
        $subscription = Subscription::with(['user', 'company'])->findOrFail($id);
        $plans = Plan::query()
            ->where(function ($q) {
                if (Schema::hasColumn('plans', 'status')) {
                    $q->where('status', 'active');
                }
                if (Schema::hasColumn('plans', 'is_active')) {
                    $q->orWhere('is_active', 1);
                }
            })
            ->orderBy('price')
            ->get();

        if (view()->exists('SuperAdmin.subscriptions.edit')) {
            return view('SuperAdmin.subscriptions.edit', compact('subscription', 'plans'));
        }

        if (view()->exists('SuperAdmin.subscription-edit')) {
            return view('SuperAdmin.subscription-edit', compact('subscription', 'plans'));
        }

        $subscriptions = Subscription::with(['user', 'company'])->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('SuperAdmin.subscription', compact('subscriptions', 'subscription', 'plans'));
    }

    public function update(Request $request, $id)
    {
        $subscription = Subscription::findOrFail($id);
        $subscription->update($request->validate([
            'status' => 'required|in:Active,Trial,Pending,Cancelled,Expired',
            'payment_status' => 'required|in:paid,free,unpaid,pending,failed,pending_verification',
            'end_date' => 'required|date',
        ]));

        return redirect()->route('super_admin.subscriptions.transactions')
            ->with('success', 'Subscription updated.');
    }

    public function transactions()
    {
        $purchasereports = Subscription::with(['user', 'company'])->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('SuperAdmin.purchase-transaction', compact('purchasereports'));
    }

    public function updateStatus(Request $request, $id)
    {
        $subscription = Subscription::findOrFail($id);
        $validated = $request->validate([
            'status' => 'required|string|max:50',
        ]);

        $status = trim((string) $validated['status']);
        $paymentStatus = in_array(strtolower($status), ['active', 'paid'], true) ? 'paid' : 'pending';

        $subscription->update([
            'status' => ucfirst(strtolower($status)),
            'payment_status' => $paymentStatus,
        ]);

        return back()->with('success', 'Subscription status updated successfully.');
    }

    public function destroy($id)
    {
        $subscription = Subscription::findOrFail($id);
        $subscription->delete();

        return redirect()->route('super_admin.subscriptions.index')
            ->with('success', 'Subscription deleted successfully.');
    }

    public function downloadPDF($id)
    {
        $subscription = Subscription::with(['company', 'user'])->findOrFail($id);
        $pdf = Pdf::loadView('SuperAdmin.subscriptions.show_pdf', compact('subscription'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download('SmartProbook_Receipt_'.$subscription->id.'.pdf');
    }

    public function printInvoice($id)
    {
        $subscription = Subscription::with(['company', 'user'])->findOrFail($id);

        return view('print.invoice', compact('subscription'));
    }

    public function customReview()
    {
        return view('management.review');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('success', 'You have been logged out successfully.');
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVATE HELPERS
    |--------------------------------------------------------------------------
    */

    private function redirectToCheckoutAfterPaymentIssue(Subscription $subscription, string $message)
    {
        return redirect()->route('saas.checkout', [
            'id' => $subscription->id,
            'payment' => 'retry',
        ])
            ->with('error', $message)
            ->with('payment_retry_available', true);
    }

    /**
     * Detect deployment checkout via session OR database.
     * Session alone is unreliable (can be lost after redirect).
     * Database deployed_by is the authoritative fallback.
     */
    private function isDeploymentCheckout(Subscription $subscription): bool
    {
        return session()->has('checkout_from_deployment')
            || (bool) $this->resolveDeploymentManagerId($subscription);
    }

    private function resolveDeploymentManagerId(Subscription $subscription): ?int
    {
        $sessionManagerId = (int) session('deployment_manager_id', 0);
        if ($sessionManagerId > 0) {
            return $sessionManagerId;
        }

        $subscriptionManagerId = (int) ($subscription->deployed_by ?? 0);
        if ($subscriptionManagerId > 0) {
            return $subscriptionManagerId;
        }

        $companyManagerId = (int) optional($subscription->company)->deployed_by;
        if ($companyManagerId > 0) {
            return $companyManagerId;
        }

        if (Schema::hasTable('deployment_companies') && $subscription->company_id) {
            $mappedManagerId = (int) DB::table('deployment_companies')
                ->where('company_id', (int) $subscription->company_id)
                ->value('manager_id');
            if ($mappedManagerId > 0) {
                return $mappedManagerId;
            }
        }

        return null;
    }

    private function checkoutCustomerEmail(Subscription $subscription): string
    {
        $payer = auth()->user();
        if ($payer && (int) $payer->id !== (int) $subscription->user_id) {
            return trim((string) $payer->email);
        }

        return (string) (
            $subscription->user?->email
            ?: $subscription->company?->email
            ?: optional(auth()->user())->email
            ?: 'billing@smartprobook.com'
        );
    }

    private function checkoutCustomerName(Subscription $subscription): string
    {
        return (string) (
            $subscription->user?->name
            ?: $subscription->subscriber_name
            ?: $subscription->company?->name
            ?: optional(auth()->user())->name
            ?: 'SmartProbook Customer'
        );
    }

    private function resolveCommissionRate(?int $managerId): float
    {
        if (! $managerId) {
            return 35.0;
        }

        $rate = (float) DeploymentManager::query()
            ->where('user_id', $managerId)
            ->value('commission_rate');

        return $rate > 0 ? $rate : 35.0;
    }

    private function calculateCommissionAmount(Subscription $subscription, ?int $managerId): float
    {
        $rate = $this->resolveCommissionRate($managerId);

        return round(((float) $subscription->amount * $rate) / 100, 2);
    }

    private function recordDeploymentCommission(Subscription $subscription, ?int $managerId, ?int $companyId = null): float
    {
        $commissionAmount = $this->calculateCommissionAmount($subscription, $managerId);
        if (! $managerId) {
            Log::warning('Skipped commission write: no deployment manager linked.', [
                'subscription_id' => $subscription->id,
                'company_id' => $companyId ?? $subscription->company_id,
            ]);

            return $commissionAmount;
        }

        $companyId = $companyId ?: $subscription->company_id;
        $commissionRate = $this->resolveCommissionRate($managerId);

        // Write to both legacy/new tables when present so all dashboards stay in sync.
        foreach (['deployment_commissions', 'manager_commissions'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            try {
                $payload = [
                    'manager_id' => $managerId,
                    'subscription_id' => $subscription->id,
                    'commission_rate' => $commissionRate,
                    'status' => $table === 'deployment_commissions' ? 'pending' : 'credited',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn($table, 'company_id') && $companyId) {
                    $payload['company_id'] = $companyId;
                }

                if (Schema::hasColumn($table, 'processed_at')) {
                    $payload['processed_at'] = $table === 'deployment_commissions' ? null : now();
                }

                if (Schema::hasColumn($table, 'commission_amount')) {
                    if (Schema::hasColumn($table, 'amount')) {
                        $payload['amount'] = (float) $subscription->amount;
                    }
                    $payload['commission_amount'] = $commissionAmount;
                } elseif (Schema::hasColumn($table, 'amount')) {
                    $payload['amount'] = $commissionAmount;
                }

                DB::table($table)->updateOrInsert(
                    [
                        'manager_id' => $managerId,
                        'subscription_id' => $subscription->id,
                    ],
                    $payload
                );
            } catch (\Throwable $commissionError) {
                Log::error('Commission write failed; continuing activation.', [
                    'table' => $table,
                    'manager_id' => $managerId,
                    'subscription_id' => $subscription->id,
                    'error' => $commissionError->getMessage(),
                ]);
            }
        }

        try {
            $this->deploymentCommissionPayouts->attemptAutoPayout($managerId);
        } catch (\Throwable $payoutError) {
            Log::warning('Auto payout attempt skipped after commission creation.', [
                'manager_id' => $managerId,
                'subscription_id' => $subscription->id,
                'error' => $payoutError->getMessage(),
            ]);
        }

        return $commissionAmount;
    }

    private function isAdmin(): bool
    {
        return auth()->user()?->isSuperAdmin() ?? false;
    }

    private function verifyPayment(string $reference, string $gateway, ?Request $request = null, ?Subscription $subscription = null): array
    {
        $gateway = strtolower((string) $gateway);
        $reference = trim((string) $reference);

        if ($gateway === 'stripe') {
            if ($reference === '') {
                return ['ok' => false, 'reference' => ''];
            }

            return ['ok' => $this->verifyStripePayment($reference), 'reference' => $reference];
        }

        if ($gateway === 'paystack') {
            if ($reference === '') {
                return ['ok' => false, 'reference' => ''];
            }

            return $this->verifyPaystackPayment($reference, $subscription);
        }

        if ($gateway === 'flutterwave') {
            return $this->verifyFlutterwavePayment($reference, $request);
        }

        return ['ok' => false, 'reference' => $reference];
    }

    private function verifyStripePayment(string $reference): bool
    {
        $secret = $this->resolveStripeSecret();
        if ($secret === '') {
            return $this->shouldSimulateGatewayInLocal();
        }

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->get('https://api.stripe.com/v1/checkout/sessions/'.urlencode($reference));

            if (! $response->successful()) {
                return false;
            }

            $status = strtolower((string) $response->json('status', ''));
            $paymentStatus = strtolower((string) $response->json('payment_status', ''));

            return $status === 'complete' && $paymentStatus === 'paid';
        } catch (\Throwable $e) {
            Log::error('Stripe verify exception', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function verifyPaystackPayment(string $reference, ?Subscription $subscription = null): array
    {
        $secret = $this->resolvePaystackSecret();
        if ($secret === '') {
            return ['ok' => $this->shouldSimulateGatewayInLocal(), 'reference' => $reference];
        }

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->get('https://api.paystack.co/transaction/verify/'.urlencode($reference));

            if (! $response->successful() || ! (bool) $response->json('status')) {
                return ['ok' => false, 'reference' => $reference];
            }

            $payload = $response->json();
            $data = (array) data_get($payload, 'data', []);
            $verifiedReference = (string) data_get($data, 'reference', $reference);
            $status = strtolower((string) data_get($data, 'status', ''));
            $currency = strtoupper((string) data_get($data, 'currency', ''));
            $paidAmount = (int) data_get($data, 'amount', 0);
            $expectedAmount = $subscription ? max(1, (int) round(((float) $subscription->amount) * 100)) : 0;
            $metadataSubscriptionId = (string) data_get($data, 'metadata.subscription_id', '');
            $metadataProduct = strtolower((string) data_get($data, 'metadata.product', ''));

            if ($status !== 'success') {
                return ['ok' => false, 'reference' => $verifiedReference];
            }

            if ($subscription && $paidAmount !== $expectedAmount) {
                Log::warning('Paystack verification amount mismatch.', [
                    'subscription_id' => $subscription->id,
                    'reference' => $verifiedReference,
                    'expected_amount_kobo' => $expectedAmount,
                    'paid_amount_kobo' => $paidAmount,
                ]);

                return ['ok' => false, 'reference' => $verifiedReference];
            }

            if ($currency !== 'NGN') {
                Log::warning('Paystack verification currency mismatch.', [
                    'subscription_id' => $subscription?->id,
                    'reference' => $verifiedReference,
                    'currency' => $currency,
                ]);

                return ['ok' => false, 'reference' => $verifiedReference];
            }

            if ($subscription && $metadataSubscriptionId !== '' && $metadataSubscriptionId !== (string) $subscription->id) {
                Log::warning('Paystack verification subscription metadata mismatch.', [
                    'subscription_id' => $subscription->id,
                    'reference' => $verifiedReference,
                    'metadata_subscription_id' => $metadataSubscriptionId,
                ]);

                return ['ok' => false, 'reference' => $verifiedReference];
            }

            if ($metadataProduct !== '' && ! in_array($metadataProduct, ['smartprobook', 'medic_labo'], true)) {
                Log::warning('Paystack verification product metadata mismatch.', [
                    'subscription_id' => $subscription?->id,
                    'reference' => $verifiedReference,
                    'metadata_product' => $metadataProduct,
                ]);

                return ['ok' => false, 'reference' => $verifiedReference];
            }

            return ['ok' => true, 'reference' => $verifiedReference];
        } catch (\Throwable $e) {
            Log::error('Paystack verify exception', ['error' => $e->getMessage()]);

            return ['ok' => false, 'reference' => $reference];
        }
    }

    private function subscriptionIsAlreadyPaid(Subscription $subscription): bool
    {
        return in_array(strtolower((string) $subscription->payment_status), ['paid', 'free'], true)
            || strtolower((string) $subscription->status) === 'active';
    }

    private function paymentReferenceBelongsToAnotherSubscription(string $reference, Subscription $subscription): bool
    {
        $reference = trim($reference);
        if ($reference === '') {
            return false;
        }

        return Subscription::withoutGlobalScope('tenant')
            ->where('id', '!=', $subscription->id)
            ->where(function ($query) use ($reference) {
                $query->where('transaction_reference', $reference);

                if (Schema::hasColumn('subscriptions', 'payment_reference')) {
                    $query->orWhere('payment_reference', $reference);
                }
            })
            ->whereIn(DB::raw("LOWER(COALESCE(payment_status, ''))"), ['paid', 'free'])
            ->exists();
    }

    private function verifyFlutterwavePayment(string $reference, ?Request $request = null): array
    {
        $secret = $this->resolveFlutterwaveSecret();
        if ($secret === '') {
            return [
                'ok' => $this->shouldSimulateGatewayInLocal(),
                'reference' => $reference !== '' ? $reference : ('LOCAL-FLW-'.Str::upper(Str::random(8))),
            ];
        }

        $transactionId = (string) ($request?->query('transaction_id') ?? $request?->input('transaction_id') ?? '');
        if ($transactionId === '') {
            return ['ok' => false, 'reference' => $reference];
        }

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->get('https://api.flutterwave.com/v3/transactions/'.urlencode($transactionId).'/verify');

            if (! $response->successful() || strtolower((string) $response->json('status')) !== 'success') {
                return ['ok' => false, 'reference' => $reference];
            }

            $paymentState = strtolower((string) data_get($response->json(), 'data.status', ''));
            $txRef = (string) data_get($response->json(), 'data.tx_ref', $reference);

            return [
                'ok' => $paymentState === 'successful',
                'reference' => $txRef !== '' ? $txRef : $reference,
            ];
        } catch (\Throwable $e) {
            Log::error('Flutterwave verify exception', ['error' => $e->getMessage()]);

            return ['ok' => false, 'reference' => $reference];
        }
    }

    private function resolveStripeSecret(): string
    {
        $secret = trim((string) config('services.stripe.secret'));
        if ($secret === '') {
            $secret = trim((string) env('STRIPE_SECRET_KEY', ''));
        }
        if ($this->isUsableStripeSecret($secret)) {
            return $secret;
        }

        $stored = trim((string) $this->getSensitiveSetting('stripe_secret', ''));
        if ($this->isUsableStripeSecret($stored)) {
            return $stored;
        }

        return '';
    }

    private function resolveStripePublishableKey(): string
    {
        $key = trim((string) config('services.stripe.key'));
        if ($this->isUsableStripePublishableKey($key)) {
            return $key;
        }

        $key = trim((string) env('STRIPE_PUBLISHABLE_KEY', ''));
        if ($this->isUsableStripePublishableKey($key)) {
            return $key;
        }

        $stored = trim((string) $this->getSensitiveSetting('stripe_key', ''));
        if ($this->isUsableStripePublishableKey($stored)) {
            return $stored;
        }

        return '';
    }

    private function resolvePaystackSecret(): string
    {
        $secret = trim((string) config('services.paystack.secretKey'));
        if ($this->isUsableGenericSecret($secret, 'sk_')) {
            return $secret;
        }

        $stored = trim((string) $this->getSensitiveSetting('paystack_secret', Setting::get('paystack_secret', '')));
        if ($this->isUsableGenericSecret($stored, 'sk_')) {
            return $stored;
        }

        return '';
    }

    private function resolveFlutterwaveSecret(): string
    {
        $secret = trim((string) config('services.flutterwave.secret_key'));
        if ($this->isUsableGenericSecret($secret, 'FLWSECK_')) {
            return $secret;
        }

        $stored = trim((string) $this->getSensitiveSetting('flutterwave_secret', Setting::get('flutterwave_secret', '')));
        if ($this->isUsableGenericSecret($stored, 'FLWSECK_')) {
            return $stored;
        }

        return '';
    }

    private function availableCheckoutGateways(): array
    {
        if ($this->shouldSimulateGatewayInLocal()) {
            return ['paystack', 'stripe', 'flutterwave'];
        }

        $available = [];

        // Paystack is always active when a key is present — no DB-setting gate.
        if ($this->resolvePaystackSecret() !== '') {
            $available[] = 'paystack';
        }

        if ($this->isGatewayEnabledBySetting('stripe')
            && $this->resolveStripeSecret() !== ''
            && $this->resolveStripePublishableKey() !== ''
        ) {
            $available[] = 'stripe';
        }

        if ($this->isGatewayEnabledBySetting('flutterwave') && $this->resolveFlutterwaveSecret() !== '') {
            $available[] = 'flutterwave';
        }

        return $available;
    }

    private function isGatewayEnabledBySetting(string $gateway): bool
    {
        $raw = Setting::get('payment_'.$gateway.'_enabled', null);
        if ($raw === null || $raw === '') {
            return true;
        }

        if (is_bool($raw)) {
            return $raw;
        }

        return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }

    private function isUsableStripeSecret(string $secret): bool
    {
        if ($secret === '') {
            return false;
        }

        if (! str_starts_with($secret, 'sk_')) {
            return false;
        }

        if (str_contains(strtolower($secret), 'xxxx')) {
            return false;
        }

        return strlen($secret) >= 20;
    }

    private function isUsableStripePublishableKey(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        if (! str_starts_with($key, 'pk_')) {
            return false;
        }

        if (str_contains(strtolower($key), 'xxxx')) {
            return false;
        }

        return strlen($key) >= 20;
    }

    private function isUsableGenericSecret(string $value, string $prefix): bool
    {
        if ($value === '') {
            return false;
        }

        if (! str_starts_with($value, $prefix)) {
            return false;
        }

        if (str_contains(strtolower($value), 'xxxx')) {
            return false;
        }

        return strlen($value) >= 16;
    }

    private function getSensitiveSetting(string $key, $default = null)
    {
        if (method_exists(Setting::class, 'getSensitive')) {
            return Setting::getSensitive($key, $default);
        }

        return Setting::get($key, $default);
    }

    private function shouldSimulateGatewayInLocal(): bool
    {
        if (filter_var((string) env('LOCAL_GATEWAY_SIMULATION', false), FILTER_VALIDATE_BOOL)) {
            return true;
        }

        return app()->environment(['local', 'testing']);
    }

    public function approveTransfer(Request $request, $id)
    {
        abort_unless($this->isAdmin(), 403);

        $subscription = Subscription::with(['user', 'company'])->findOrFail($id);
        if (strtolower((string) $subscription->payment_gateway) !== 'bank_transfer') {
            return back()->with('error', 'This subscription is not a bank transfer request.');
        }
        if (strtolower((string) $subscription->payment_status) !== 'pending_verification') {
            return back()->with('info', 'This transfer is already processed.');
        }

        DB::beginTransaction();
        try {
            $startDate = now();
            $endDate = Subscription::initialPaidTermEndDate($startDate, $subscription->billing_cycle);

            $managerId = $this->resolveDeploymentManagerId($subscription);
            $reference = (string) ($subscription->transfer_reference ?: $subscription->transaction_reference ?: ('BANK_TRANSFER_'.time()));

            $updates = [
                'status' => 'Active',
                'payment_status' => 'paid',
                'payment_date' => now(),
                'paid_at' => now(),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'transaction_reference' => $reference,
                'transfer_validated_by' => auth()->id(),
                'transfer_validated_at' => now(),
                'transfer_validation_note' => trim((string) $request->input('note', 'Approved')),
            ];

            foreach (array_keys($updates) as $column) {
                if (! Schema::hasColumn('subscriptions', $column)) {
                    unset($updates[$column]);
                }
            }

            $subscription->update($updates);

            if ($subscription->company) {
                $companyUpdateData = ['status' => 'active'];
                if (Schema::hasColumn('companies', 'subscription_start')) {
                    $companyUpdateData['subscription_start'] = $startDate;
                }
                if (Schema::hasColumn('companies', 'subscription_end')) {
                    $companyUpdateData['subscription_end'] = $endDate;
                }
                $subscription->company->update($companyUpdateData);
            }

            if ($subscription->user) {
                $subscription->user->update([
                    'status' => 'active',
                    'is_verified' => 1,
                    'email_verified_at' => now(),
                    'company_id' => $subscription->company_id,
                ]);
            }

            $this->deployWorkspace($subscription);

            $this->recordDeploymentCommission($subscription, $managerId, $subscription->company_id);

            DB::commit();

            $this->sendWelcomeEmail($subscription->user, $subscription, $subscription->company);
            $this->sendTransferDecisionEmail($subscription, 'approved', (string) ($updates['transfer_validation_note'] ?? 'Approved'));

            return back()->with('success', 'Bank transfer approved and subscription activated.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Approve bank transfer failed', [
                'subscription_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Unable to approve transfer right now.');
        }
    }

    public function rejectTransfer(Request $request, $id)
    {
        abort_unless($this->isAdmin(), 403);

        $request->validate([
            'note' => 'nullable|string|max:255',
        ]);

        $subscription = Subscription::findOrFail($id);
        if (strtolower((string) $subscription->payment_gateway) !== 'bank_transfer') {
            return back()->with('error', 'This subscription is not a bank transfer request.');
        }

        $updates = [
            'status' => 'Pending',
            'payment_status' => 'failed',
            'transfer_validated_by' => auth()->id(),
            'transfer_validated_at' => now(),
            'transfer_validation_note' => trim((string) $request->input('note', 'Rejected')),
        ];

        foreach (array_keys($updates) as $column) {
            if (! Schema::hasColumn('subscriptions', $column)) {
                unset($updates[$column]);
            }
        }

        $subscription->update($updates);
        $this->sendTransferDecisionEmail($subscription, 'rejected', (string) ($updates['transfer_validation_note'] ?? 'Rejected'));

        return back()->with('warning', 'Bank transfer rejected. Customer can resubmit transfer details.');
    }

    public function suspendTransfer(Request $request, $id)
    {
        abort_unless($this->isAdmin(), 403);

        $request->validate([
            'note' => 'nullable|string|max:255',
        ]);

        $subscription = Subscription::with(['user', 'company'])->findOrFail($id);
        if (strtolower((string) $subscription->payment_gateway) !== 'bank_transfer') {
            return back()->with('error', 'This subscription is not a bank transfer request.');
        }

        $updates = [
            'status' => 'Suspended',
            'transfer_validated_by' => auth()->id(),
            'transfer_validated_at' => now(),
            'transfer_validation_note' => trim((string) $request->input('note', 'Suspended by super admin')),
        ];

        if (strtolower((string) $subscription->payment_status) === 'pending_verification') {
            $updates['payment_status'] = 'failed';
        }

        foreach (array_keys($updates) as $column) {
            if (! Schema::hasColumn('subscriptions', $column)) {
                unset($updates[$column]);
            }
        }

        $subscription->update($updates);

        if ($subscription->company) {
            $subscription->company->update(['status' => 'suspended']);
        }

        if ($subscription->user) {
            $subscription->user->update([
                'status' => 'suspended',
                'is_verified' => 0,
            ]);
        }

        $this->sendTransferDecisionEmail($subscription, 'suspended', (string) ($updates['transfer_validation_note'] ?? 'Suspended'));

        return back()->with('warning', 'Transfer user has been suspended successfully.');
    }

    private function sendWelcomeEmail($user, $subscription, $company): void
    {
        if (! $user?->email) {
            return;
        }
        try {
            $domain = trim((string) config('session.domain', parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'smartprobook.com'), '.');
            $prefix = $company?->domain_prefix ?? $subscription->domain_prefix;
            $url = $prefix ? 'https://'.$prefix.'.'.$domain : 'https://'.$domain;
            AppMailer::sendView('emails.welcome', [
                'userName' => $user->name,
                'workspaceUrl' => $url,
                'planName' => $subscription->plan_name ?? $subscription->plan,
            ], fn ($m) => $m->from(Setting::mailFromAddress(), Setting::mailFromName())
                ->to($user->email, $user->name)
                ->subject('Your SmartProbook Workspace is Ready!'));
        } catch (\Exception $e) {
            Log::error('Welcome email failed', ['error' => $e->getMessage()]);
        }
    }

    private function sendDeploymentWelcomeEmail($company, $user, $password): void
    {
        if (! $user?->email) {
            return;
        }
        try {
            $domain = trim((string) config('session.domain', parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'smartprobook.com'), '.');
            $prefix = $company?->domain_prefix;
            $url = $prefix ? 'https://'.$prefix.'.'.$domain : 'https://'.$domain;
            AppMailer::sendView('emails.customer-welcome', [
                'email' => $user->email,
                'password' => $password,
                'name' => $user->name,
                'workspaceUrl' => $url,
                'companyName' => $company?->company_name ?? $company?->name,
            ], fn ($m) => $m->from(Setting::mailFromAddress(), Setting::mailFromName())
                ->to($user->email, $user->name)
                ->subject('Your SmartProbook Login Credentials'));
        } catch (\Exception $e) {
            Log::error('Deployment welcome email failed', ['error' => $e->getMessage()]);
        }
    }

    private function sendTransferDecisionEmail(Subscription $subscription, string $decision, string $note = ''): void
    {
        $user = $subscription->user;
        if (! $user?->email) {
            return;
        }

        $decision = strtolower(trim($decision));
        $decisionLabel = ucfirst($decision);
        $subject = "Bank Transfer {$decisionLabel}: ".($subscription->plan_name ?? $subscription->plan ?? 'Subscription');

        $message = match ($decision) {
            'approved' => 'Your bank transfer has been approved and your subscription is now active.',
            'rejected' => 'Your bank transfer was rejected. Please review and resubmit your payment details.',
            'suspended' => 'Your account subscription has been suspended by the super admin.',
            default => 'Your bank transfer status was updated.',
        };

        $details = [
            'Name' => $user->name ?? 'User',
            'Plan' => $subscription->plan_name ?? $subscription->plan ?? 'N/A',
            'Amount' => '₦'.\App\Support\CompactNumber::format((float) ($subscription->amount ?? 0), 2),
            'Status' => strtoupper((string) ($subscription->status ?? '')),
            'Payment Status' => strtoupper((string) ($subscription->payment_status ?? '')),
            'Reference' => (string) ($subscription->transfer_reference ?: $subscription->transaction_reference ?: 'N/A'),
            'Note' => $note !== '' ? $note : 'N/A',
        ];

        try {
            AppMailer::sendView('emails.system-event', [
                'title' => "Transfer {$decisionLabel}",
                'intro' => $message,
                'details' => $details,
            ], function ($m) use ($user, $subject) {
                $m->from(Setting::mailFromAddress(), Setting::mailFromName())
                    ->to($user->email, $user->name)
                    ->subject($subject);
            });
        } catch (\Throwable $e) {
            Log::error('Transfer decision email failed', [
                'subscription_id' => $subscription->id,
                'decision' => $decision,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function isSeatUpgradeSubscription(Subscription $subscription): bool
    {
        if ((int) ($subscription->company_id ?? 0) <= 0) {
            return false;
        }

        if (filled($subscription->domain_prefix)) {
            return false;
        }

        return Subscription::withoutGlobalScope('tenant')
            ->where('company_id', (int) $subscription->company_id)
            ->where('id', '!=', (int) $subscription->id)
            ->whereIn(DB::raw("LOWER(COALESCE(status, ''))"), ['active', 'trial'])
            ->whereIn(DB::raw("LOWER(COALESCE(payment_status, ''))"), ['paid', 'free'])
            ->exists();
    }

    private function applyPaidSeatUpgrade(Subscription $subscription): void
    {
        $newLimit = (int) ($subscription->user_limit ?? $subscription->employee_size ?? 0);
        if ($newLimit <= 0) {
            return;
        }

        $activeSubscription = Subscription::withoutGlobalScope('tenant')
            ->where('company_id', (int) $subscription->company_id)
            ->where('id', '!=', (int) $subscription->id)
            ->whereNotNull('domain_prefix')
            ->whereIn(DB::raw("LOWER(COALESCE(status, ''))"), ['active', 'trial'])
            ->whereIn(DB::raw("LOWER(COALESCE(payment_status, ''))"), ['paid', 'free'])
            ->orderByDesc('id')
            ->first();

        if (! $activeSubscription) {
            return;
        }

        $currentLimit = (int) ($activeSubscription->resolvedUserLimit() ?? 0);
        if ($newLimit <= $currentLimit) {
            return;
        }

        $finalLimit = max($currentLimit, $newLimit);
        $renewalAmount = round(
            (float) ($activeSubscription->amount ?? 0) + (float) ($subscription->amount ?? 0),
            2
        );

        $activeSubscription->forceFill($this->filterSubscriptionPayload([
            'user_limit' => $finalLimit,
            'employee_size' => $finalLimit,
            'amount' => $renewalAmount,
        ]))->save();

        $subscription->forceFill($this->filterSubscriptionPayload([
            'user_limit' => $finalLimit,
            'employee_size' => $finalLimit,
        ]))->save();

        Log::info('Paid seat upgrade applied', [
            'upgrade_subscription_id' => $subscription->id,
            'active_subscription_id' => $activeSubscription->id,
            'company_id' => $subscription->company_id,
            'from_limit' => $currentLimit,
            'to_limit' => $finalLimit,
            'renewal_amount' => $renewalAmount,
        ]);
    }

    private function filterSubscriptionPayload(array $payload): array
    {
        if (! Schema::hasTable('subscriptions')) {
            return [];
        }

        return collect($payload)
            ->filter(fn ($value, $column) => Schema::hasColumn('subscriptions', $column))
            ->all();
    }

    /**
     * Sync subscription/company/domain so the workspace URL is immediately live after payment.
     */
    private function deployWorkspace(Subscription $subscription): void
    {
        // Load user normally (no TenantScoped on User).
        $subscription->loadMissing(['user']);

        // Load company bypassing TenantScoped so client company is visible to the deployment manager.
        if (! $subscription->relationLoaded('company') || $subscription->company === null) {
            $freshCompany = Company::withoutGlobalScope('tenant')->find($subscription->company_id);
            if ($freshCompany) {
                $subscription->setRelation('company', $freshCompany);
            }
        }

        $prefix = strtolower(
            (string) (
                $subscription->domain_prefix
                ?? $subscription->company?->domain_prefix
                ?? $subscription->company?->subdomain
            )
        );
        $prefix = (string) preg_replace('/[^a-z0-9-]/', '', $prefix);

        if ($prefix === '') {
            $prefix = $this->generateWorkspacePrefix($subscription);
        }

        if ($prefix === '') {
            return;
        }

        $domain = $this->resolveSessionDomain();

        $subscriptionUpdates = [];
        if (! $subscription->domain_prefix) {
            $subscriptionUpdates['domain_prefix'] = $prefix;
        }
        if (app(SchemaColumnCache::class)->hasColumn('subscriptions', 'initialized_at')) {
            $subscriptionUpdates['initialized_at'] = now();
        }
        if (! empty($subscriptionUpdates)) {
            $subscription->update($subscriptionUpdates);
        }

        if ($subscription->company) {
            $companyUpdates = [
                'domain_prefix' => $prefix,
                'subdomain' => $prefix,
                'status' => 'active',
            ];
            if (app(SchemaColumnCache::class)->hasColumn('companies', 'domain')) {
                $companyUpdates['domain'] = $prefix.'.'.$domain;
            }
            $subscription->company->update($companyUpdates);
        }

        if (Schema::hasTable('domains')) {
            $lookup = [];
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'subscription_id')) {
                $lookup['subscription_id'] = $subscription->id;
            } elseif (app(SchemaColumnCache::class)->hasColumn('domains', 'tenant_id')) {
                $lookup['tenant_id'] = $subscription->user_id;
            } else {
                $lookup['domain_name'] = $prefix;
            }

            $domainPayload = [];
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'tenant_id')) {
                $domainPayload['tenant_id'] = $subscription->user_id;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'subscription_id')) {
                $domainPayload['subscription_id'] = $subscription->id;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'customer_name')) {
                $domainPayload['customer_name'] = $subscription->user?->name ?? $subscription->company?->name;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'email')) {
                $domainPayload['email'] = $subscription->user?->email ?? $subscription->company?->email;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'domain_name')) {
                $domainPayload['domain_name'] = $prefix;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'package_name')) {
                $domainPayload['package_name'] = $subscription->plan_name ?? $subscription->plan;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'package_type')) {
                $domainPayload['package_type'] = strtolower((string) $subscription->billing_cycle);
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'price')) {
                $domainPayload['price'] = $subscription->amount;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'expiry_date')) {
                $domainPayload['expiry_date'] = $subscription->end_date;
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'status')) {
                $domainPayload['status'] = 'Active';
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'approved_at')) {
                $domainPayload['approved_at'] = now();
            }
            if (app(SchemaColumnCache::class)->hasColumn('domains', 'setup_completed_at')) {
                $domainPayload['setup_completed_at'] = now();
            }

            Domain::updateOrCreate($lookup, $domainPayload);
        }
    }

    private function generateWorkspacePrefix(Subscription $subscription): string
    {
        $rawName = (string) ($subscription->user?->name ?? $subscription->subscriber_name ?? 'user');
        $base = Str::slug($rawName, '');
        if ($base === '') {
            $base = 'user';
        }

        $base = strtolower(substr($base, 0, 24));
        $candidate = $base;
        $suffix = 0;

        while ($this->workspacePrefixExists($candidate, $subscription)) {
            $suffix++;
            $candidate = substr($base, 0, max(1, 24 - strlen((string) $suffix))).$suffix;
        }

        return $candidate;
    }

    private function workspacePrefixExists(string $prefix, Subscription $subscription): bool
    {
        $existsInSubscriptions = Subscription::query()
            ->where('domain_prefix', $prefix)
            ->where('id', '!=', $subscription->id)
            ->exists();
        if ($existsInSubscriptions) {
            return true;
        }

        $companyId = (int) ($subscription->company_id ?? 0);
        if (Schema::hasTable('companies')) {
            $hasDomainPrefix = app(SchemaColumnCache::class)->hasColumn('companies', 'domain_prefix');
            $hasSubdomain = app(SchemaColumnCache::class)->hasColumn('companies', 'subdomain');

            if ($hasDomainPrefix || $hasSubdomain) {
                $existsInCompanies = Company::query()
                    ->where(function ($q) use ($prefix, $hasDomainPrefix, $hasSubdomain) {
                        if ($hasDomainPrefix) {
                            $q->where('domain_prefix', $prefix);
                        }
                        if ($hasSubdomain) {
                            $q->orWhere('subdomain', $prefix);
                        }
                    })
                    ->when($companyId > 0, fn ($q) => $q->where('id', '!=', $companyId))
                    ->exists();
                if ($existsInCompanies) {
                    return true;
                }
            }
        }

        if (Schema::hasTable('domains') && app(SchemaColumnCache::class)->hasColumn('domains', 'domain_name')) {
            return Domain::query()->where('domain_name', $prefix)->exists();
        }

        return false;
    }

    private function resolveSessionDomain(): string
    {
        $domain = trim((string) config('session.domain', ''), ". \t\n\r\0\x0B");

        if ($domain === '') {
            $appHost = trim((string) parse_url((string) config('app.url', ''), PHP_URL_HOST), ". \t\n\r\0\x0B");
            if ($appHost !== '') {
                $domain = $appHost;
            }
        }

        if ($domain === '') {
            $requestHost = trim((string) request()->getHost(), ". \t\n\r\0\x0B");
            if ($requestHost !== '') {
                $segments = array_values(array_filter(explode('.', $requestHost)));
                if (count($segments) >= 2) {
                    $domain = implode('.', array_slice($segments, -2));
                } else {
                    $domain = $requestHost;
                }
            }
        }

        if ($domain === '') {
            $domain = strtolower(trim((string) env('SESSION_DOMAIN', 'smartprobook.com')));
        }

        $domain = trim($domain, ". \t\n\r\0\x0B");
        if ($domain === '') {
            $domain = 'smartprobook.com';
        }

        return $domain;
    }

    private function resolveWorkspaceProtocol(): string
    {
        $configuredScheme = strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_SCHEME));
        if (in_array($configuredScheme, ['http', 'https'], true)) {
            return $configuredScheme.'://';
        }

        return request()->secure() ? 'https://' : 'http://';
    }

    private function buildTenantDashboardUrl(?string $prefix, string $domain, string $protocol = 'https://'): ?string
    {
        $cleanPrefix = strtolower(trim((string) $prefix));
        $cleanPrefix = (string) preg_replace('/[^a-z0-9-]/', '', $cleanPrefix);
        if ($cleanPrefix === '') {
            return null;
        }

        return rtrim($protocol, ':/').'://'.$cleanPrefix.'.'.$domain;
    }
}
