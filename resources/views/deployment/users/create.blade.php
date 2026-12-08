@extends('layout.mainlayout')

@section('page-title', 'Register New Customer')

@section('content')
@php
    $deploymentPlans = $deploymentPlans ?? [];
    $dashboardRoute = $dashboardRoute ?? 'deployment.dashboard';
    $listingRoute = $listingRoute ?? 'deployment.users.index';
    $formActionRoute = $formActionRoute ?? 'deployment.customers.store';
    $isSuperAdminDeployment = $isSuperAdminDeployment ?? false;
    $supportsTrialChoice = $supportsTrialChoice ?? !$isSuperAdminDeployment;
    $pageTitle = $pageTitle ?? 'Register New Customer';
    $pageSubtitle = $pageSubtitle ?? 'Create account -> Select plan -> choose a free trial or standard paid registration';
    $previewMode = $isSuperAdminDeployment ? 'license' : 'commission';
    $planMeta = function (string $key, string $name, float $price, string $cycle, ?string $saveLabel = null) use ($deploymentPlans) {
        $commission = $price * 0.35;

        return $deploymentPlans[$key] ?? [
            'catalog_key' => $key,
            'plan_id' => $key,
            'name' => $name,
            'price' => $price,
            'price_label' => number_format($price, 0),
            'billing_cycle' => $cycle,
            'commission_label' => number_format($commission, 0),
            'save_label' => $saveLabel,
        ];
    };

    $starterYearly = $planMeta('starter-yearly', 'Starter', 20000, 'yearly');
    $basicSoloYearly = $planMeta('basic-solo-yearly', 'Basic Solo', 80000, 'yearly');
    $basicYearly = $planMeta('basic-yearly', 'Basic', 80000, 'yearly');
    $proSoloYearly = $planMeta('professional-solo-yearly', 'Professional Solo', 100000, 'yearly');
    $proYearly = $planMeta('professional-yearly', 'Professional', 150000, 'yearly');
    $enterpriseSoloYearly = $planMeta('enterprise-solo-yearly', 'Enterprise Solo', 200000, 'yearly');
    $enterpriseYearly = $planMeta('enterprise-yearly', 'Enterprise', 300000, 'yearly');
    $hotelYearly = $planMeta('hotel-yearly', 'Hotel', 200000, 'yearly', '40,000');
    $livestockYearly = $planMeta('livestock-yearly', 'Livestock', 200000, 'yearly', '40,000');

    $seatLabel = function (string $key): string {
        return match ($key) {
            'starter-monthly', 'starter-yearly' => '1 User',
            'basic-solo-monthly', 'basic-solo-yearly' => '2 Users',
            'professional-solo-monthly', 'professional-solo-yearly' => '3 Users',
            'enterprise-solo-monthly', 'enterprise-solo-yearly' => '4 Users',
            'basic-monthly', 'basic-yearly' => '2 Users',
            'professional-monthly', 'professional-yearly' => '5 Users',
            'enterprise-monthly', 'enterprise-yearly' => '10 Users',
            'hotel-monthly', 'hotel-yearly' => '8 Users',
            'livestock-monthly', 'livestock-yearly' => '8 Users',
            default => 'Plan',
        };
    };
    $baseSeatLimits = \App\Models\Plan::DEFAULT_USER_LIMITS + \App\Models\Plan::SOLO_USER_LIMITS;
    $additionalUserPrices = collect(\App\Models\Plan::ADDITIONAL_USER_PRICES)
        ->map(fn ($price) => ['monthly' => (float) $price, 'yearly' => (float) $price * 10])
        ->all();
@endphp
<style>
    :root {
        --blue: var(--sb-primary);
        --blue-light: var(--sb-primary-2);
        --green: var(--sb-success);
        --amber: var(--sb-warning);
        --surface: var(--sb-bg);
        --card: var(--sb-surface);
        --border: var(--sb-border);
        --text: var(--sb-text);
        --muted: var(--sb-muted);
    }

    /* ── Cards ── */
    .dm-card {
        background: var(--card);
        border-radius: 14px;
        border: 1px solid var(--border);
        box-shadow: 0 2px 8px rgba(0,0,0,0.04);
        overflow: hidden;
    }

    .dm-card-header {
        padding: 1.25rem 1.5rem;
        border-bottom: 1px solid var(--border);
        background: var(--card);
    }

    /* ── Form controls ── */
    .form-control, .form-select {
        border-radius: 8px;
        border-color: var(--border);
        padding: 0.6rem 0.9rem;
        font-size: 14px;
        transition: border-color 0.2s, box-shadow 0.2s;
    }
    .form-control:focus, .form-select:focus {
        border-color: var(--blue);
        box-shadow: 0 0 0 3px rgba(30,64,175,0.08);
    }
    .form-label {
        font-size: 12.5px;
        font-weight: 600;
        color: #475569;
        margin-bottom: 5px;
        text-transform: uppercase;
        letter-spacing: 0.3px;
    }

    /* ── Step Wizard ── */
    .wizard-track {
        display: flex;
        align-items: flex-start;
        justify-content: center;
        position: relative;
        max-width: 560px;
        margin: 0 auto 2.5rem;
    }
    .wizard-track::before {
        content: '';
        position: absolute;
        top: 20px;
        left: 12%;
        right: 12%;
        height: 2px;
        background: var(--border);
        z-index: 0;
    }
    .wizard-step {
        flex: 1;
        display: flex;
        flex-direction: column;
        align-items: center;
        position: relative;
        z-index: 1;
    }
    .wizard-bubble {
        width: 42px;
        height: 42px;
        border-radius: 50%;
        background: var(--card);
        border: 2px solid var(--border);
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 700;
        font-size: 15px;
        color: #9ca3af;
        margin-bottom: 8px;
        transition: all 0.3s;
    }
    .wizard-step.active   .wizard-bubble { background: var(--blue); border-color: var(--blue); color: #fff; box-shadow: 0 4px 12px rgba(30,64,175,0.3); }
    .wizard-step.done     .wizard-bubble { background: var(--green); border-color: var(--green); color: #fff; }
    .wizard-step.done     .wizard-bubble::after { content: '✓'; }
    .wizard-step.done     .wizard-bubble span { display: none; }
    .wizard-label {
        font-size: 11.5px;
        font-weight: 600;
        color: #9ca3af;
        text-align: center;
        white-space: nowrap;
    }
    .wizard-step.active .wizard-label { color: var(--blue); }
    .wizard-step.done   .wizard-label { color: var(--green); }

    /* ── Plan Cards ── */
    .plan-card {
        border: 2px solid var(--border);
        border-radius: 14px;
        padding: 1.5rem;
        cursor: pointer;
        transition: all 0.25s;
        background: var(--card);
        position: relative;
        height: 100%;
    }
    .plan-card:hover {
        border-color: var(--blue-light);
        box-shadow: 0 6px 20px rgba(59,130,246,0.12);
        transform: translateY(-3px);
    }
    .plan-card.selected {
        border-color: var(--blue);
        background: linear-gradient(145deg, #eff6ff, #dbeafe);
        box-shadow: 0 8px 24px rgba(30,64,175,0.18);
        transform: translateY(-3px);
    }
    .plan-tick {
        position: absolute;
        top: 12px; right: 12px;
        width: 26px; height: 26px;
        background: var(--green);
        border-radius: 50%;
        display: none;
        align-items: center;
        justify-content: center;
        color: #fff;
        font-size: 12px;
        font-weight: 700;
    }
    .plan-card.selected .plan-tick { display: flex; }
    .plan-tier    { font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--muted); margin-bottom: 4px; }
    .plan-seat {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-bottom: 10px;
        padding: 0.35rem 0.7rem;
        border-radius: 999px;
        background: rgba(37, 99, 235, 0.08);
        color: var(--blue);
        font-size: 11px;
        font-weight: 800;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }
    .plan-amount  { font-size: 32px; font-weight: 800; color: var(--blue); line-height: 1; }
    .plan-amount small { font-size: 13px; color: var(--muted); font-weight: 500; }
    .plan-cycle   { font-size: 12px; color: var(--muted); margin: 4px 0 14px; }
    .plan-features { list-style: none; padding: 0; margin: 0; border-top: 1px solid var(--border); padding-top: 14px; }
    .plan-features li {
        display: flex; align-items: flex-start; gap: 8px;
        padding: 5px 0; font-size: 13px; color: #374151;
    }
    .plan-features li i { color: var(--green); font-size: 12px; margin-top: 3px; flex-shrink: 0; }
    .plan-pill {
        display: inline-block;
        padding: 3px 10px;
        border-radius: 20px;
        font-size: 10px;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 10px;
    }
    .pill-popular     { background: linear-gradient(135deg, #f59e0b, #ef4444); color: #fff; }
    .pill-recommended { background: linear-gradient(135deg, #10b981, #059669); color: #fff; }

    /* ── Billing Toggle ── */
    .billing-toggle {
        display: inline-flex;
        background: #f1f5f9;
        padding: 4px;
        border-radius: 10px;
    }
    .billing-toggle button {
        padding: 8px 26px;
        border: none;
        background: transparent;
        color: var(--muted);
        font-weight: 600;
        font-size: 13.5px;
        border-radius: 7px;
        cursor: pointer;
        transition: all 0.25s;
    }
    .billing-toggle button.active {
        background: #fff;
        color: var(--blue);
        box-shadow: 0 1px 4px rgba(0,0,0,0.1);
    }
    .save-pill {
        display: inline-block;
        background: var(--green);
        color: #fff;
        padding: 2px 8px;
        border-radius: 10px;
        font-size: 10px;
        font-weight: 700;
        margin-left: 6px;
    }
    .plans-wrap { display: none; }
    .plans-wrap.active { display: block; }

    /* ── Info Boxes ── */
    .tip-box {
        background: linear-gradient(135deg, #eff6ff, #dbeafe);
        border-left: 4px solid var(--blue-light);
        padding: 13px 16px;
        border-radius: 0 8px 8px 0;
        font-size: 13px;
        margin-bottom: 1.25rem;
    }
    .tip-box i { color: var(--blue-light); }
    .warn-box {
        background: linear-gradient(135deg, #fefce8, #fef9c3);
        border-left: 4px solid var(--amber);
        padding: 13px 16px;
        border-radius: 0 8px 8px 0;
        font-size: 13px;
    }
    .warn-box i { color: var(--amber); }

    /* ── Commission Banner ── */
    .commission-banner {
        background: linear-gradient(135deg, #ecfdf5, #d1fae5);
        border: 1px solid #a7f3d0;
        border-radius: 10px;
        padding: 14px 18px;
        font-size: 13px;
    }
    .commission-banner .big-num {
        font-size: 22px;
        font-weight: 800;
        color: var(--green);
        line-height: 1;
    }

    /* ── Password ── */
    .pw-bar { height: 4px; border-radius: 2px; margin-top: 7px; transition: all 0.3s; }
    .pw-bar.weak   { background: #ef4444; width: 33%; }
    .pw-bar.medium { background: #f59e0b; width: 66%; }
    .pw-bar.strong { background: var(--green); width: 100%; }

    /* ── Summary ── */
    .summary-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 10px 0;
        border-bottom: 1px solid #f1f5f9;
        font-size: 13px;
    }
    .summary-row:last-child { border-bottom: none; }
    .summary-row .label { color: var(--muted); }
    .summary-row .value { font-weight: 700; color: var(--text); }
    .summary-total {
        display: flex;
        justify-content: space-between;
        padding: 14px 0 0;
        margin-top: 6px;
        border-top: 2px solid var(--border);
    }

    /* ── Buttons ── */
    .btn-next {
        background: var(--blue);
        color: #fff;
        border: none;
        padding: 10px 28px;
        border-radius: 9px;
        font-weight: 600;
        font-size: 14px;
        cursor: pointer;
        transition: all 0.2s;
    }
    .btn-next:hover { background: #1d3a9f; transform: translateY(-1px); box-shadow: 0 4px 12px rgba(30,64,175,0.3); }
    .btn-next:disabled { background: #94a3b8; cursor: not-allowed; transform: none; box-shadow: none; }
    .btn-prev {
        background: #fff;
        color: var(--muted);
        border: 1.5px solid var(--border);
        padding: 10px 22px;
        border-radius: 9px;
        font-weight: 600;
        font-size: 14px;
        cursor: pointer;
        transition: all 0.2s;
    }
    .btn-prev:hover { background: #f8fafc; border-color: #94a3b8; }
    .btn-submit {
        background: linear-gradient(135deg, #059669, #10b981);
        color: #fff;
        border: none;
        padding: 12px 36px;
        border-radius: 9px;
        font-weight: 700;
        font-size: 15px;
        cursor: pointer;
        transition: all 0.2s;
        box-shadow: 0 4px 14px rgba(16,185,129,0.3);
    }
    .btn-submit:hover { background: linear-gradient(135deg, #047857, #059669); transform: translateY(-1px); box-shadow: 0 6px 18px rgba(16,185,129,0.4); }
    .btn-submit:disabled { background: #94a3b8; cursor: not-allowed; transform: none; box-shadow: none; }
    .registration-choice {
        display: block;
        height: 100%;
        border: 1px solid var(--border);
        border-radius: 10px;
        padding: 1rem;
        cursor: pointer;
    }
    .registration-choice:has(input:checked) {
        border-color: var(--blue);
        background: #eff6ff;
    }
</style>

<div class="sb-shell" id="register-wrapper">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1" style="font-size:12.5px;">
                    <li class="breadcrumb-item">
                        <a href="{{ route($dashboardRoute) }}" class="text-decoration-none text-muted">Dashboard</a>
                    </li>
                    <li class="breadcrumb-item">
                        <a href="{{ route($listingRoute) }}" class="text-decoration-none text-muted">Customers</a>
                    </li>
                    <li class="breadcrumb-item active text-dark fw-semibold">Register New</li>
                </ol>
            </nav>
            <h4 class="fw-bold mb-1" style="color:var(--text)">{{ $pageTitle }}</h4>
            <p class="text-muted small mb-0">{{ $pageSubtitle }}</p>
        </div>
        <a href="{{ route($listingRoute) }}" class="btn btn-sm btn-white border shadow-sm text-muted">
            <i class="fas fa-arrow-left me-1"></i> Back to Customers
        </a>
    </div>

    <div class="wizard-track">
        <div class="wizard-step active" id="step1">
            <div class="wizard-bubble"><span>1</span></div>
            <div class="wizard-label">Company Info</div>
        </div>
        <div class="wizard-step" id="step2">
            <div class="wizard-bubble"><span>2</span></div>
            <div class="wizard-label">Select Plan</div>
        </div>
        <div class="wizard-step" id="step3">
            <div class="wizard-bubble"><span>3</span></div>
            <div class="wizard-label">Credentials</div>
        </div>
    </div>

    <form action="{{ route($formActionRoute) }}" method="POST" id="regForm" novalidate>
        @csrf

        <div id="pane1">
            <div class="row justify-content-center">
                <div class="col-lg-7">
                    <div class="dm-card">
                        <div class="dm-card-header">
                            <h5 class="fw-bold mb-0" style="color:var(--blue)">
                                <i class="fas fa-building me-2"></i>Company Information
                            </h5>
                            <p class="text-muted small mb-0 mt-1">Basic details about the customer's organisation</p>
                        </div>
                        <div class="p-4">

                            <div class="tip-box mb-4">
                                <i class="fas fa-bolt me-2"></i>
                                @if($isSuperAdminDeployment)
                                    <strong>Admin deployment:</strong> This creates and activates the customer's workspace instantly without payment.
                                @else
                                    <strong>Choose how to register:</strong> Activate a one-month free trial now, or require payment before activating the workspace.
                                @endif
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Company Name <span class="text-danger">*</span></label>
                                <input type="text" name="company_name" id="companyName"
                                    class="form-control @error('company_name') is-invalid @enderror"
                                    placeholder="e.g. Acme Corporation"
                                    value="{{ old('company_name') }}" required>
                                @error('company_name')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            @php
                                $workspaceDomain = preg_replace('#^https?://#', '', trim((string) config('app.domain', env('SESSION_DOMAIN', 'smartprobook.com'))));
                                $workspaceDomain = preg_replace('/^\.+/', '', $workspaceDomain ?? '');
                            @endphp

                            <div class="mb-3">
                                <label class="form-label">Workspace Subdomain <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="text" name="subdomain" id="subdomainPrefix"
                                        class="form-control @error('subdomain') is-invalid @enderror"
                                        placeholder="e.g. acme"
                                        value="{{ old('subdomain') }}"
                                        pattern="[a-z0-9\-]+" required>
                                    <span class="input-group-text bg-light fw-semibold text-muted small">
                                        .{{ $workspaceDomain }}
                                    </span>
                                </div>
                                <small class="text-muted">Lowercase letters, numbers and hyphens only.</small>
                                <small class="d-block mt-1" id="subdomainAvailability" role="status" aria-live="polite"></small>
                                @error('subdomain')
                                    <div class="text-danger small mt-1 fw-semibold">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="row g-3 mb-2">
                                <div class="col-md-6">
                                    <label class="form-label">Company Email <span class="text-danger">*</span></label>
                                    <input type="email" name="company_email" id="companyEmail" class="form-control"
                                        placeholder="company@business.com"
                                        value="{{ old('company_email', old('email')) }}" required>
                                    <small class="text-muted">Used as the primary workspace contact.</small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Industry</label>
                                    <select name="industry" id="industrySelect" class="form-select">
                                        <option value="">Select industry…</option>
                                        @foreach([
                                            'retail'        => 'Retail & E-commerce',
                                            'manufacturing' => 'Manufacturing',
                                            'services'      => 'Professional Services',
                                            'technology'    => 'Technology & IT',
                                            'healthcare'    => 'Healthcare',
                                            'education'     => 'Education',
                                            'hotel'         => 'Hotel & Hospitality',
                                            'livestock'     => 'Livestock / Poultry / Layer Farm',
                                            'other'         => 'Other',
                                        ] as $val => $label)
                                        <option value="{{ $val }}" {{ old('industry') == $val ? 'selected' : '' }}>
                                            {{ $label }}
                                        </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end mt-4 pt-3 border-top">
                                <button type="button" class="btn-next" onclick="toStep(2)">
                                    Next: Select Plan <i class="fas fa-arrow-right ms-2"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div id="pane2" style="display:none">
            <div class="row justify-content-center">
                <div class="col-lg-11">
                    <div class="dm-card">
                        <div class="dm-card-header">
                            <h5 class="fw-bold mb-0" style="color:var(--blue)">
                                <i class="fas fa-layer-group me-2"></i>Choose Subscription Plan
                            </h5>
                            <p class="text-muted small mb-0 mt-1">Select the right plan for your customer</p>
                        </div>
                        <div class="p-4">

                            <input type="hidden" name="plan_id"       id="planId"    value="{{ old('plan_id') }}">
                            <input type="hidden" name="plan_name"     id="planName"  value="{{ old('plan_name') }}">
                            <input type="hidden" name="plan_price"    id="planPrice" value="{{ old('plan_price') }}">
                            <input type="hidden" name="billing_cycle" id="planCycle" value="yearly">
                            @if($isSuperAdminDeployment)
                                <input type="hidden" name="free_unlimited" value="1">
                            @endif

                            <div class="text-center mb-4"><strong>Annual subscriptions</strong></div>

                            @if(false)
                            <div id="wrapMonthly" class="plans-wrap d-none">
                                <div class="row g-4">
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $starterMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $starterMonthly['plan_id']), @js($starterMonthly['name']), {{ $starterMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Starter POS</div>
                                            <div class="plan-seat">{{ $seatLabel('starter-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $starterMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $starterMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 1 user only</li>
                                                <li><i class="fas fa-check-circle"></i> POS sales</li>
                                                <li><i class="fas fa-check-circle"></i> Products & inventory</li>
                                                <li><i class="fas fa-check-circle"></i> POS reports</li>
                                                <li><i class="fas fa-check-circle"></i> Stock overview</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $basicSoloMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $basicSoloMonthly['plan_id']), @js($basicSoloMonthly['name']), {{ $basicSoloMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Basic Core</div>
                                            <div class="plan-seat">{{ $seatLabel('basic-solo-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $basicSoloMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $basicSoloMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 1 user</li>
                                                <li><i class="fas fa-check-circle"></i> 5 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Invoicing & POS</li>
                                                <li><i class="fas fa-check-circle"></i> Basic reports</li>
                                                <li><i class="fas fa-check-circle"></i> Email support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $basicMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $basicMonthly['plan_id']), @js($basicMonthly['name']), {{ $basicMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Basic Core</div>
                                            <div class="plan-seat">{{ $seatLabel('basic-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $basicMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $basicMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Up to 3 users</li>
                                                <li><i class="fas fa-check-circle"></i> 5 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Invoicing & POS</li>
                                                <li><i class="fas fa-check-circle"></i> Basic reports</li>
                                                <li><i class="fas fa-check-circle"></i> Email support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $proSoloMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $proSoloMonthly['plan_id']), @js($proSoloMonthly['name']), {{ $proSoloMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Pro Engine</div>
                                            <div class="plan-seat">{{ $seatLabel('professional-solo-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $proSoloMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $proSoloMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 2 users</li>
                                                <li><i class="fas fa-check-circle"></i> 50 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full inventory</li>
                                                <li><i class="fas fa-check-circle"></i> Purchases & orders</li>
                                                <li><i class="fas fa-check-circle"></i> Priority support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $proMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $proMonthly['plan_id']), @js($proMonthly['name']), {{ $proMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-popular">Most Popular</span>
                                            <div class="plan-tier">Pro Engine</div>
                                            <div class="plan-seat">{{ $seatLabel('professional-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $proMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $proMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Up to 5 users</li>
                                                <li><i class="fas fa-check-circle"></i> 50 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full inventory</li>
                                                <li><i class="fas fa-check-circle"></i> Purchases & orders</li>
                                                <li><i class="fas fa-check-circle"></i> Priority support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $enterpriseSoloMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $enterpriseSoloMonthly['plan_id']), @js($enterpriseSoloMonthly['name']), {{ $enterpriseSoloMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Institutional</div>
                                            <div class="plan-seat">{{ $seatLabel('enterprise-solo-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $enterpriseSoloMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $enterpriseSoloMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 3 users</li>
                                                <li><i class="fas fa-check-circle"></i> 500 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full ERP suite</li>
                                                <li><i class="fas fa-check-circle"></i> P&L & balance sheet</li>
                                                <li><i class="fas fa-check-circle"></i> Dedicated support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $enterpriseMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $enterpriseMonthly['plan_id']), @js($enterpriseMonthly['name']), {{ $enterpriseMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-recommended">Best Value</span>
                                            <div class="plan-tier">Institutional</div>
                                            <div class="plan-seat">{{ $seatLabel('enterprise-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $enterpriseMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $enterpriseMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Up to 8 users</li>
                                                <li><i class="fas fa-check-circle"></i> 500 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full ERP suite</li>
                                                <li><i class="fas fa-check-circle"></i> P&L & balance sheet</li>
                                                <li><i class="fas fa-check-circle"></i> Dedicated support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6 hotel-plan-option d-none">
                                        <div class="plan-card" data-pid="{{ $hotelMonthly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $hotelMonthly['plan_id']), @js($hotelMonthly['name']), {{ $hotelMonthly['price'] }}, 'monthly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-recommended">Hotel Only</span>
                                            <div class="plan-tier">Hotel Management</div>
                                            <div class="plan-seat">{{ $seatLabel('hotel-monthly') }}</div>
                                            <div class="plan-amount">₦{{ $hotelMonthly['price_label'] }} <small>/mo</small></div>
                                            <div class="plan-cycle">Billed monthly · Potential commission ₦{{ $hotelMonthly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Front desk and reservations</li>
                                                <li><i class="fas fa-check-circle"></i> Room rack and availability</li>
                                                <li><i class="fas fa-check-circle"></i> Housekeeping and maintenance</li>
                                                <li><i class="fas fa-check-circle"></i> Guest folios and checkout</li>
                                                <li><i class="fas fa-check-circle"></i> Night audit and hotel reports</li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            @endif

                            <div id="wrapYearly" class="plans-wrap active">
                                <div class="row g-4">
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $starterYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $starterYearly['plan_id']), @js($starterYearly['name']), {{ $starterYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Starter POS</div>
                                            <div class="plan-seat">{{ $seatLabel('starter-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $starterYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $starterYearly['price_label'] }}/year · Potential commission ₦{{ $starterYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 1 user only</li>
                                                <li><i class="fas fa-check-circle"></i> POS sales</li>
                                                <li><i class="fas fa-check-circle"></i> Products & inventory</li>
                                                <li><i class="fas fa-check-circle"></i> POS reports</li>
                                                <li><i class="fas fa-check-circle"></i> Stock overview</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6 retired-plan-option d-none">
                                        <div class="plan-card" data-pid="{{ $basicSoloYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $basicSoloYearly['plan_id']), @js($basicSoloYearly['name']), {{ $basicSoloYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Basic Core</div>
                                            <div class="plan-seat">{{ $seatLabel('basic-solo-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $basicSoloYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Potential commission ₦{{ $basicSoloYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 1 user</li>
                                                <li><i class="fas fa-check-circle"></i> 5 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Invoicing & POS</li>
                                                <li><i class="fas fa-check-circle"></i> Basic reports</li>
                                                <li><i class="fas fa-check-circle"></i> Email support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $basicYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $basicYearly['plan_id']), @js($basicYearly['name']), {{ $basicYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Basic Core</div>
                                            <div class="plan-seat">{{ $seatLabel('basic-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $basicYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $basicYearly['price_label'] }}/year · Potential commission ₦{{ $basicYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 2 users</li>
                                                <li><i class="fas fa-check-circle"></i> 5 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Invoicing & POS</li>
                                                <li><i class="fas fa-check-circle"></i> Basic reports</li>
                                                <li><i class="fas fa-check-circle"></i> Email support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $proSoloYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $proSoloYearly['plan_id']), @js($proSoloYearly['name']), {{ $proSoloYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Pro Engine</div>
                                            <div class="plan-seat">{{ $seatLabel('professional-solo-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $proSoloYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $proSoloYearly['price_label'] }}/year · Potential commission ₦{{ $proSoloYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 3 users</li>
                                                <li><i class="fas fa-check-circle"></i> 50 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full inventory</li>
                                                <li><i class="fas fa-check-circle"></i> Purchases & orders</li>
                                                <li><i class="fas fa-check-circle"></i> Priority support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $proYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $proYearly['plan_id']), @js($proYearly['name']), {{ $proYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-popular">Most Popular</span>
                                            <div class="plan-tier">Pro Engine</div>
                                            <div class="plan-seat">{{ $seatLabel('professional-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $proYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $proYearly['price_label'] }}/year · Potential commission ₦{{ $proYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Up to 5 users</li>
                                                <li><i class="fas fa-check-circle"></i> 50 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full inventory</li>
                                                <li><i class="fas fa-check-circle"></i> Purchases & orders</li>
                                                <li><i class="fas fa-check-circle"></i> Priority support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $enterpriseSoloYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $enterpriseSoloYearly['plan_id']), @js($enterpriseSoloYearly['name']), {{ $enterpriseSoloYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <div class="plan-tier">Institutional</div>
                                            <div class="plan-seat">{{ $seatLabel('enterprise-solo-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $enterpriseSoloYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $enterpriseSoloYearly['price_label'] }}/year · Potential commission ₦{{ $enterpriseSoloYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> 4 users</li>
                                                <li><i class="fas fa-check-circle"></i> 500 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full ERP suite</li>
                                                <li><i class="fas fa-check-circle"></i> P&L & balance sheet</li>
                                                <li><i class="fas fa-check-circle"></i> Dedicated support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6">
                                        <div class="plan-card" data-pid="{{ $enterpriseYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $enterpriseYearly['plan_id']), @js($enterpriseYearly['name']), {{ $enterpriseYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-recommended">Best Value</span>
                                            <div class="plan-tier">Institutional</div>
                                            <div class="plan-seat">{{ $seatLabel('enterprise-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $enterpriseYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $enterpriseYearly['price_label'] }}/year · Potential commission ₦{{ $enterpriseYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Up to 10 users</li>
                                                <li><i class="fas fa-check-circle"></i> 500 GB storage</li>
                                                <li><i class="fas fa-check-circle"></i> Full ERP suite</li>
                                                <li><i class="fas fa-check-circle"></i> P&L & balance sheet</li>
                                                <li><i class="fas fa-check-circle"></i> Dedicated support</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6 hotel-plan-option d-none">
                                        <div class="plan-card" data-pid="{{ $hotelYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $hotelYearly['plan_id']), @js($hotelYearly['name']), {{ $hotelYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-recommended">Hotel Only</span>
                                            <div class="plan-tier">Hotel Management</div>
                                            <div class="plan-seat">{{ $seatLabel('hotel-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $hotelYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $hotelYearly['price_label'] }}/year · Potential commission ₦{{ $hotelYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Front desk and reservations</li>
                                                <li><i class="fas fa-check-circle"></i> Room rack and availability</li>
                                                <li><i class="fas fa-check-circle"></i> Housekeeping and maintenance</li>
                                                <li><i class="fas fa-check-circle"></i> Guest folios and checkout</li>
                                                <li><i class="fas fa-check-circle"></i> Night audit and hotel reports</li>
                                            </ul>
                                        </div>
                                    </div>
                                    <div class="col-lg-4 col-md-6 livestock-plan-option d-none">
                                        <div class="plan-card" data-pid="{{ $livestockYearly['plan_id'] }}"
                                             onclick="pickPlan(@js((string) $livestockYearly['plan_id']), @js($livestockYearly['name']), {{ $livestockYearly['price'] }}, 'yearly')">
                                            <div class="plan-tick"><i class="fas fa-check"></i></div>
                                            <span class="plan-pill pill-recommended">Farm Only</span>
                                            <div class="plan-tier">Livestock Management</div>
                                            <div class="plan-seat">{{ $seatLabel('livestock-yearly') }}</div>
                                            <div class="plan-amount">₦{{ $livestockYearly['price_label'] }} <small>/yr</small></div>
                                            <div class="plan-cycle">Billed annually · Renews at ₦{{ $livestockYearly['price_label'] }}/year · Potential commission ₦{{ $livestockYearly['commission_label'] }}</div>
                                            <ul class="plan-features">
                                                <li><i class="fas fa-check-circle"></i> Layer farm cost-return centre</li>
                                                <li><i class="fas fa-check-circle"></i> Daily eggs and flock production</li>
                                                <li><i class="fas fa-check-circle"></i> CAPEX depreciation schedules</li>
                                                <li><i class="fas fa-check-circle"></i> Working-capital amortization</li>
                                                <li><i class="fas fa-check-circle"></i> OPEX, revenue and net returns</li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <p class="text-center text-muted small mt-3 mb-0">
                                Extra users cost ₦30,000 per year. Extra branches cost ₦50,000 per year and are available only on Pro Engine and Institutional. Selected add-ons are included in annual renewal.
                            </p>

                            <div class="commission-banner mt-4">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <div>
                                        <div class="fw-bold text-dark small mb-1">{{ $isSuperAdminDeployment ? 'Annual license value per user' : 'Potential commission (35%)' }}</div>
                                        <div class="big-num">₦<span id="commPreview">0</span></div>
                                        @unless($isSuperAdminDeployment)
                                            <div class="text-muted small mt-1"><span id="checkoutPreviewLabel">Trial renewal</span>: ₦<span id="checkoutPreview">0</span></div>
                                            <div class="text-muted small mt-1">Commission is earned after the customer pays.</div>
                                        @endunless
                                    </div>
                                    <div class="text-muted small">
                                        @if($isSuperAdminDeployment)
                                            Plan price divided by<br>custom seat count
                                        @else
                                            Extra seats are included<br>in post-trial renewal
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <div class="mt-4">
                                <label class="form-label">Custom User Seats</label>
                                <input type="number" name="custom_user_limit" id="customUserLimit" min="1" max="100000"
                                    class="form-control @error('custom_user_limit') is-invalid @enderror"
                                    value="{{ old('custom_user_limit') }}"
                                    placeholder="{{ $isSuperAdminDeployment ? 'Leave empty for unlimited' : 'Enter requested users e.g. 15' }}">
                                @error('custom_user_limit')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <small class="text-muted">
                                    {{ $isSuperAdminDeployment ? 'Leave empty to create the subscription as unlimited. If entered, this becomes the seat limit.' : 'If the customer asks for more users, enter the requested number. Extra seats are included in the annual plan price.' }}
                                </small>
                            </div>

                            <div class="d-flex flex-wrap justify-content-between gap-2 mt-4 pt-3 border-top">
                                <button type="button" class="btn-prev" onclick="toStep(1)">
                                    <i class="fas fa-arrow-left me-2"></i>Previous
                                </button>
                                <button type="button" class="btn-next" id="btnToCreds" disabled onclick="toStep(3)">
                                    Next: Credentials <i class="fas fa-arrow-right ms-2"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div id="pane3" style="display:none">
            <div class="row justify-content-center g-4">

                <div class="col-lg-7">
                    <div class="dm-card">
                        <div class="dm-card-header">
                            <h5 class="fw-bold mb-0" style="color:var(--blue)">
                                <i class="fas fa-key me-2"></i>Customer Login Credentials
                            </h5>
                            <p class="text-muted small mb-0 mt-1">Set the customer's login details</p>
                        </div>
                        <div class="p-4">

                            <div class="tip-box mb-4">
                                <i class="fas fa-info-circle me-2"></i>
                                <strong>What happens next:</strong>
                                @if($isSuperAdminDeployment)
                                    Clicking <strong>Activate Workspace</strong> creates the account, grants free access,
                                    and deploys the workspace immediately.
                                @elseif($supportsTrialChoice)
                                    Choose a one-month free trial to activate the workspace immediately, or standard registration
                                    to require payment before workspace activation.
                                @else
                                    Clicking <strong>Activate Trial</strong> creates the account, starts one month of access,
                                    and deploys the workspace immediately. Payment is requested after the trial ends.
                                @endif
                            </div>

                            @if($supportsTrialChoice)
                                <fieldset class="mb-4">
                                    <legend class="form-label">Registration option <span class="text-danger">*</span></legend>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="registration-choice">
                                                <input type="radio" name="registration_type" value="trial"
                                                    {{ old('registration_type', 'trial') === 'trial' ? 'checked' : '' }}>
                                                <strong class="ms-1">One-month free trial</strong>
                                                <small class="d-block text-muted mt-1">Activate the workspace now. Payment is due after the trial.</small>
                                            </label>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="registration-choice">
                                                <input type="radio" name="registration_type" value="standard"
                                                    {{ old('registration_type', 'trial') === 'standard' ? 'checked' : '' }}>
                                                <strong class="ms-1">Standard registration — no trial</strong>
                                                <small class="d-block text-muted mt-1">Collect payment now. The workspace activates after payment.</small>
                                            </label>
                                        </div>
                                    </div>
                                    @error('registration_type')
                                        <div class="text-danger small mt-2 fw-semibold">{{ $message }}</div>
                                    @enderror
                                </fieldset>
                            @endif

                            <div class="mb-3">
                                <label class="form-label">Full Name <span class="text-danger">*</span></label>
                                <input type="text" name="name" id="custName"
                                    class="form-control @error('name') is-invalid @enderror"
                                    placeholder="e.g. John Doe"
                                    value="{{ old('name') }}" required>
                                @error('name')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Email Address (Login) <span class="text-danger">*</span></label>
                                <input type="email" name="email" id="custEmail"
                                    class="form-control @error('email') is-invalid @enderror"
                                    placeholder="customer@company.com"
                                    value="{{ old('email') }}" required>
                                @error('email')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <small class="text-muted">Used for the business owner's login. A verification email is sent after you submit registration.</small>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Password <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="password" name="password" id="custPw"
                                        class="form-control @error('password') is-invalid @enderror"
                                        placeholder="Min. 8 characters" minlength="8" required>
                                    <button class="btn btn-outline-secondary" type="button"
                                        onclick="togglePw('custPw', this)">
                                        <i class="fas fa-eye fa-sm"></i>
                                    </button>
                                </div>
                                <div class="pw-bar" id="pwStrength"></div>
                                @error('password')
                                    <div class="text-danger small mt-1 fw-semibold">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Confirm Password <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="password" name="password_confirmation" id="custPwConf"
                                        class="form-control"
                                        placeholder="Re-enter password" minlength="8" required>
                                    <button class="btn btn-outline-secondary" type="button"
                                        onclick="togglePw('custPwConf', this)">
                                        <i class="fas fa-eye fa-sm"></i>
                                    </button>
                                </div>
                                <small id="pwMatch" class="mt-1 d-block"></small>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Phone</label>
                                <input type="tel" name="customer_phone" class="form-control"
                                    placeholder="+234 800 123 4567"
                                    value="{{ old('customer_phone') }}">
                            </div>

                            <div class="warn-box mt-4" id="paymentTimingNotice">
                                <i class="fas fa-credit-card me-2"></i>
                                @if($isSuperAdminDeployment)
                                    <strong>No payment required:</strong>
                                    Super admin will activate this workspace instantly on submission.
                                @elseif($supportsTrialChoice)
                                    <strong>{{ old('registration_type', 'trial') === 'standard' ? 'Payment required now:' : 'No payment today:' }}</strong>
                                    {{ old('registration_type', 'trial') === 'standard' ? 'The customer must pay before the workspace is activated.' : 'The customer can use the workspace immediately. Payment is due after the one-month trial.' }}
                                @else
                                    <strong>No payment today:</strong>
                                    The customer can start using the workspace immediately. The selected plan becomes payable after one month.
                                @endif
                            </div>

                            <div class="d-flex justify-content-between mt-4 pt-3 border-top">
                                <button type="button" class="btn-prev" onclick="toStep(2)">
                                    <i class="fas fa-arrow-left me-2"></i>Previous
                                </button>

                                @if($supportsTrialChoice)
                                    <button type="submit" class="btn btn-outline-primary" id="btnPaidRegistration"
                                        @if(old('registration_type', 'trial') === 'standard') hidden @endif>
                                        Register and collect payment
                                    </button>
                                @endif
                                <button type="submit" class="btn-submit" id="btnSubmit">
                                    <i class="fas fa-rocket me-2"></i><span id="submitButtonLabel">{{ $isSuperAdminDeployment ? 'Activate Workspace' : (old('registration_type', 'trial') === 'standard' ? 'Register and collect payment' : 'Activate Trial') }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="dm-card">
                        <div class="dm-card-header">
                            <h6 class="fw-bold mb-0">
                                <i class="fas fa-receipt me-2 text-primary"></i>Registration Summary
                            </h6>
                        </div>
                        <div class="p-4">
                            <div class="summary-row">
                                <span class="label">Company</span>
                                <span class="value" id="sumCompany">—</span>
                            </div>
                            <div class="summary-row">
                                <span class="label">Workspace</span>
                                <span class="value text-primary small" id="sumSubdomain">—</span>
                            </div>
                            <div class="summary-row">
                                <span class="label">Plan</span>
                                <span class="value" id="sumPlan">—</span>
                            </div>
                            <div class="summary-row">
                                <span class="label">Billing</span>
                                <span class="value text-capitalize" id="sumCycle">—</span>
                            </div>
                            <div class="summary-total">
                                <div>
                                    <div class="text-muted small">Subscription</div>
                                    <div class="fw-bold" id="sumAmount">₦0</div>
                                </div>
                                <div class="text-end">
                                    <div class="text-muted small">Your Commission</div>
                                    <div class="fw-bold" style="color:var(--green)" id="sumComm">₦0</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="dm-card mt-3">
                        <div class="p-4 text-center">
                            <div class="text-muted small mb-2">Registration paths</div>
                            <div class="d-flex flex-column gap-2 text-start">
                                @foreach([
                                    ['fas fa-user-plus','Create customer account and subscription','success'],
                                    ['fas fa-clock','Trial option: activate workspace immediately','primary'],
                                    ['fas fa-credit-card','Standard option: collect payment before activation','warning'],
                                    ['fas fa-calendar','Trial payment is due after one month','warning'],
                                ] as [$icon, $label, $colour])
                                <div class="d-flex align-items-center gap-2 small">
                                    <i class="{{ $icon }} text-{{ $colour }}"></i>
                                    <span>{{ $label }}</span>
                                </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>

    </form>
</div>

<script>
/* ── State ───────────────────────────────── */
const DOMAIN = '{{ ltrim(config("app.domain", "smartprobook.com"), ".") }}';
let plan = { id: null, name: null, price: 0, cycle: 'yearly' };

/* ── Helpers ─────────────────────────────── */
const fmt = n => Number(n).toLocaleString('en-NG');
const baseSeatLimits = @js($baseSeatLimits);
const additionalUserPrices = @js($additionalUserPrices);
const hotelPlans = {
    yearly: { id: @js((string) $hotelYearly['plan_id']), name: @js($hotelYearly['name']), price: {{ $hotelYearly['price'] }} },
};
const livestockPlans = {
    yearly: { id: @js((string) $livestockYearly['plan_id']), name: @js($livestockYearly['name']), price: {{ $livestockYearly['price'] }} },
};
const getSelectedPlanState = () => ({
    id: document.getElementById('planId').value.trim(),
    name: document.getElementById('planName').value.trim(),
    price: Number(document.getElementById('planPrice').value || 0),
    cycle: 'yearly',
});

const slug = s => s.toLowerCase()
    .replace(/[^a-z0-9\s-]/g, '')
    .replace(/\s+/g, '-')
    .replace(/-+/g, '-')
    .trim();

/* ── Auto-slug company → subdomain ──────── */
document.getElementById('companyName').addEventListener('input', e => {
    document.getElementById('subdomainPrefix').value = slug(e.target.value);
});
document.getElementById('subdomainPrefix').addEventListener('input', e => {
    e.target.value = slug(e.target.value);
});
document.getElementById('companyEmail').addEventListener('input', function (e) {
    const loginEmail = document.getElementById('custEmail');
    if (loginEmail && !loginEmail.dataset.userEdited) {
        loginEmail.value = e.target.value.trim();
    }
});
document.getElementById('custEmail').addEventListener('input', function () {
    this.dataset.userEdited = this.value.trim() !== '' ? '1' : '';
});

function isHotelIndustrySelected() {
    const industry = document.getElementById('industrySelect');
    const value = String(industry?.value || '').toLowerCase();
    return value.includes('hotel') || value.includes('hospitality');
}

function isLivestockIndustrySelected() {
    const value = String(document.getElementById('industrySelect')?.value || '').toLowerCase();
    return value.includes('livestock') || value.includes('poultry') || value.includes('layer');
}

function syncHotelPlanCards() {
    const showHotel = isHotelIndustrySelected();
    const showLivestock = isLivestockIndustrySelected();
    document.querySelectorAll('.plan-card').forEach((card) => {
        const wrapper = card.closest('.col-lg-4, .col-md-6');
        if (!wrapper) return;
        if (wrapper.classList.contains('retired-plan-option')) {
            wrapper.classList.add('d-none');
            return;
        }

        const isHotelCard = wrapper.classList.contains('hotel-plan-option');
        const isLivestockCard = wrapper.classList.contains('livestock-plan-option');
        const isSpecialistCard = isHotelCard || isLivestockCard;
        wrapper.classList.toggle('d-none', showHotel ? !isHotelCard : (showLivestock ? !isLivestockCard : isSpecialistCard));
    });
}

function autoPickHotelPlan(cycle) {
    const hotelPlan = hotelPlans.yearly;
    if (hotelPlan) {
        pickPlan(hotelPlan.id, hotelPlan.name, hotelPlan.price, 'yearly');
    }
}

function autoPickLivestockPlan() {
    const livestockPlan = livestockPlans.yearly;
    if (livestockPlan) pickPlan(livestockPlan.id, livestockPlan.name, livestockPlan.price, 'yearly');
}

document.getElementById('industrySelect')?.addEventListener('change', function () {
    const selectedCycle = 'yearly';
    syncHotelPlanCards();

    if (isHotelIndustrySelected()) {
        autoPickHotelPlan(selectedCycle);
        return;
    }

    if (isLivestockIndustrySelected()) {
        autoPickLivestockPlan();
        return;
    }

    if (['hotel', 'livestock'].includes(normalizePlanTier(plan.name || ''))) {
        setCycle(selectedCycle);
    }
});

/* ── Billing cycle ───────────────────────── */
window.setCycle = function(cycle) {
    cycle = 'yearly';
    plan.cycle = cycle;
    document.getElementById('planCycle').value = cycle;
    document.getElementById('btnMonthly')?.classList.toggle('active', false);
    document.getElementById('btnYearly')?.classList.toggle('active', true);
    document.getElementById('wrapMonthly').classList.remove('active');
    document.getElementById('wrapYearly').classList.add('active');
    // Reset selected plan
    document.querySelectorAll('.plan-card').forEach(c => c.classList.remove('selected'));
    plan = { id: null, name: null, price: 0, cycle };
    document.getElementById('planId').value    = '';
    document.getElementById('planName').value  = '';
    document.getElementById('planPrice').value = '';
    document.getElementById('commPreview').textContent = '0';
    document.getElementById('btnToCreds').disabled = true;
    syncHotelPlanCards();
    if (isHotelIndustrySelected()) {
        autoPickHotelPlan(cycle);
    }
};

/* ── Pick plan ───────────────────────────── */
window.pickPlan = function(id, name, price, cycle) {
    plan = { id, name, price, cycle };
    document.querySelectorAll('.plan-card').forEach(c => c.classList.remove('selected'));
    const selectedCard = document.querySelector(`[data-pid="${id}"]`);
    if (selectedCard) {
        selectedCard.classList.add('selected');
    }
    document.getElementById('planId').value    = id;
    document.getElementById('planName').value  = name;
    document.getElementById('planPrice').value = price;
    document.getElementById('planCycle').value = cycle;
    refreshPlanPreview();
    document.getElementById('btnToCreds').disabled = false;
};

function refreshPlanPreview() {
    const preview = document.getElementById('commPreview');
    const checkoutPreview = document.getElementById('checkoutPreview');
    const checkoutPreviewLabel = document.getElementById('checkoutPreviewLabel');
    const seatsInput = document.getElementById('customUserLimit');
    if (!preview) return;

    const total = deploymentAmountForSeats(plan, seatsInput);
    if (@js($previewMode) === 'license') {
        const seats = Math.max(1, parseInt(seatsInput?.value || '1', 10));
        preview.textContent = fmt(total / seats);
        return;
    }

    preview.textContent = fmt(total * 0.35);
    if (checkoutPreview) {
        checkoutPreview.textContent = fmt(total);
    }
    if (checkoutPreviewLabel) {
        checkoutPreviewLabel.textContent = registrationType() === 'standard' ? 'Due before activation' : 'Trial renewal';
    }
}

function registrationType() {
    return document.querySelector('input[name="registration_type"]:checked')?.value || 'trial';
}

function updateRegistrationType() {
    if (!@js($supportsTrialChoice)) return;

    const selectedType = registrationType();
    const buttonLabel = document.getElementById('submitButtonLabel');
    const notice = document.getElementById('paymentTimingNotice');
    const previewLabel = document.getElementById('checkoutPreviewLabel');
    const paidButton = document.getElementById('btnPaidRegistration');

    if (paidButton) paidButton.hidden = selectedType === 'standard';

    if (buttonLabel) {
        buttonLabel.textContent = selectedType === 'standard' ? 'Register and collect payment' : 'Activate Trial';
    }
    if (notice) {
        notice.innerHTML = selectedType === 'standard'
            ? '<i class="fas fa-credit-card me-2"></i><strong>Payment required now:</strong> The customer must pay before the workspace is activated.'
            : '<i class="fas fa-credit-card me-2"></i><strong>No payment today:</strong> The customer can use the workspace immediately. Payment is due after the one-month trial.';
    }
    if (previewLabel) {
        previewLabel.textContent = selectedType === 'standard' ? 'Due before activation' : 'Trial renewal';
    }
}

function deploymentAmountForSeats(selectedPlan, seatsInput) {
    const baseAmount = Number(selectedPlan.price || 0);
    const requestedSeats = Math.max(1, parseInt(seatsInput?.value || '0', 10) || 0);
    const tier = normalizePlanTier(selectedPlan.name || '');
    const baseLimit = selectedPlan.name?.toLowerCase().includes('solo')
        ? (tier === 'professional' ? 3 : (tier === 'enterprise' ? 4 : (tier === 'basic' ? 2 : 1)))
        : (baseSeatLimits[tier] || 1);
    const extraUsers = Math.max(0, requestedSeats - baseLimit);
    const extraPrice = additionalUserPrices[tier]?.yearly || 0;

    return baseAmount + (extraUsers * extraPrice);
}

function normalizePlanTier(name) {
    const value = String(name).toLowerCase();
    if (value.includes('hotel') || value.includes('hospitality')) return 'hotel';
    if (value.includes('livestock') || value.includes('poultry')) return 'livestock';
    if (value.includes('enterprise')) return 'enterprise';
    if (value.includes('professional') || value === 'pro' || value.includes('pro ')) return 'professional';
    if (value.includes('starter')) return 'starter';
    return 'basic';
}

document.getElementById('customUserLimit')?.addEventListener('input', refreshPlanPreview);
document.querySelectorAll('input[name="registration_type"]').forEach(input => {
    input.addEventListener('change', updateRegistrationType);
});

/* ── Step navigation ─────────────────────── */
async function checkSubdomainAvailability() {
    const input = document.getElementById('subdomainPrefix');
    const status = document.getElementById('subdomainAvailability');
    const subdomain = input.value.trim().toLowerCase();
    status.textContent = 'Checking subdomain availability…';
    status.className = 'd-block mt-1 text-muted small';

    try {
        const response = await fetch(@json(route('registration.subdomain.check')), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('#regForm [name="_token"]').value,
            },
            body: JSON.stringify({subdomain}),
        });
        const result = await response.json();
        if (!response.ok) {
            throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'Unable to check this subdomain.');
        }

        status.textContent = result.message;
        status.className = `d-block mt-1 small ${result.available ? 'text-success' : 'text-danger'}`;
        return result.available;
    } catch (error) {
        status.textContent = error.message || 'Unable to check this subdomain. Please retry.';
        status.className = 'd-block mt-1 text-danger small';
        return false;
    }
}

document.getElementById('subdomainPrefix').addEventListener('blur', checkSubdomainAvailability);
document.getElementById('subdomainPrefix').addEventListener('input', function() {
    const status = document.getElementById('subdomainAvailability');
    status.textContent = '';
    status.className = 'd-block mt-1 small';
});

window.toStep = async function(n) {
    // Validate before moving forward
    if (n === 2) {
        const co = document.getElementById('companyName').value.trim();
        const sd = document.getElementById('subdomainPrefix').value.trim();
        const ce = document.getElementById('companyEmail').value.trim();
        if (!co)  { alert('Please enter the company name.'); return; }
        if (!sd)  { alert('Please enter a subdomain.'); return; }
        if (!ce)  { alert('Please enter the company email.'); return; }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(ce)) {
            alert('Please enter a valid company email address.'); return;
        }
        if (!/^[a-z0-9-]+$/.test(sd)) {
            alert('Subdomain: lowercase letters, numbers and hyphens only.'); return;
        }
        if (!await checkSubdomainAvailability()) {
            document.getElementById('subdomainPrefix').focus();
            return;
        }
    }
    if (n === 3) {
        const selectedPlan = getSelectedPlanState();
        if (!selectedPlan.id) { alert('Please select a subscription plan.'); return; }
        plan = selectedPlan;
        updateSummary();
    }

    // Show correct pane
    [1,2,3].forEach(i => {
        document.getElementById(`pane${i}`).style.display = i === n ? 'block' : 'none';
        const step = document.getElementById(`step${i}`);
        step.classList.remove('active','done');
        if (i === n)         step.classList.add('active');
        else if (i < n)      step.classList.add('done');
    });

    window.scrollTo({ top: 0, behavior: 'smooth' });
};

/* ── Summary ─────────────────────────────── */
function updateSummary() {
    const selectedPlan = getSelectedPlanState();
    if (selectedPlan.id) {
        plan = selectedPlan;
    }
    const co = document.getElementById('companyName').value.trim()    || '—';
    const sd = document.getElementById('subdomainPrefix').value.trim() || '—';
    document.getElementById('sumCompany').textContent  = co;
    document.getElementById('sumSubdomain').textContent = sd + '.' + DOMAIN;
    document.getElementById('sumPlan').textContent     = plan.name  || '—';
    document.getElementById('sumCycle').textContent    = plan.cycle || '—';
    document.getElementById('sumAmount').textContent   = '₦' + fmt(plan.price);
    document.getElementById('sumComm').textContent     = '₦' + fmt(plan.price * 0.35);
}

/* ── Password toggle ─────────────────────── */
window.togglePw = function(id, btn) {
    const inp  = document.getElementById(id);
    const icon = btn.querySelector('i');
    inp.type = inp.type === 'password' ? 'text' : 'password';
    icon.classList.toggle('fa-eye',      inp.type === 'password');
    icon.classList.toggle('fa-eye-slash',inp.type === 'text');
};

/* ── Password strength ───────────────────── */
document.getElementById('custPw').addEventListener('input', function() {
    const pw  = this.value;
    const bar = document.getElementById('pwStrength');
    bar.className = 'pw-bar';
    let score = 0;
    if (pw.length >= 8) score++;
    if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) score++;
    if (/\d/.test(pw)) score++;
    if (score === 1) bar.classList.add('weak');
    else if (score === 2) bar.classList.add('medium');
    else if (score === 3) bar.classList.add('strong');
});

/* ── Password match ──────────────────────── */
document.getElementById('custPwConf').addEventListener('input', function() {
    const match = document.getElementById('pwMatch');
    const same  = this.value === document.getElementById('custPw').value;
    if (this.value) {
        match.textContent = same ? '✓ Passwords match' : '✗ Passwords do not match';
        match.className   = same ? 'text-success small mt-1 d-block' : 'text-danger small mt-1 d-block';
    } else {
        match.textContent = '';
    }
});

/* ── Submit validation ───────────────────── */
document.getElementById('regForm').addEventListener('submit', function(e) {
    if (e.submitter?.id === 'btnPaidRegistration') {
        this.querySelector('input[name="registration_type"][value="standard"]').checked = true;
        updateRegistrationType();
    }
    const pw   = document.getElementById('custPw').value;
    const conf = document.getElementById('custPwConf').value;
    const selectedPlan = getSelectedPlanState();
    if (pw !== conf) {
        e.preventDefault();
        alert('Passwords do not match.');
        return;
    }
    if (!selectedPlan.id) {
        e.preventDefault();
        alert('Please select a plan.');
        toStep(2);
        return;
    }
    // Disable button to prevent double-submit
    const btn = document.getElementById('btnSubmit');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Creating account…';
    // Form submits → store() → activate a trial or create a standard unpaid subscription
});

/* ── Restore state after validation error ── */
@if($errors->any())
    syncHotelPlanCards();
    updateSummary();
    @php
        $registrationRestoreStep = $errors->hasAny(['company_name', 'subdomain', 'company_email', 'phone', 'industry'])
            ? 1
            : ($errors->hasAny(['plan_id', 'plan_name', 'plan_price', 'billing_cycle', 'custom_user_limit']) ? 2 : 3);
    @endphp
    toStep({{ $registrationRestoreStep }});
@endif
@if(old('plan_id'))
    syncHotelPlanCards();
    document.getElementById('planId').value = '{{ old("plan_id") }}';
    document.getElementById('planName').value = '{{ old("plan_name") }}';
    document.getElementById('planPrice').value = '{{ old("plan_price",0) }}';
    document.getElementById('planCycle').value = 'yearly';
    setCycle('yearly');
    pickPlan('{{ old("plan_id") }}','{{ old("plan_name") }}',{{ (int)old("plan_price",0) }},'yearly');
@endif
syncHotelPlanCards();
updateRegistrationType();
</script>
@endsection
