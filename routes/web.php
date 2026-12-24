<?php

use Illuminate\Support\Facades\{Route, Auth, Session, DB, Hash, Schema};
use App\Models\{User, Subscription, Company};
use App\Http\Controllers\{
    AuthController, LandingController, SubscriptionController, DashboardController,
    HomeController, RoleController, UserController, CompanyController, CustomerController,
    VendorController, SupplierController, ProductController, CategoryController, ProductSaleController,
    SaleController, SaleItemController, InvoiceController, SalesInvoiceController,
    EstimateController, PurchaseController, PurchaseOrderViewController, ExpenseController,
    PaymentController, ReportController, CashFlowController, BalanceSheetController,
    TrialBalanceController, GeneralLedgerController, SettingController, ChatController, MapController,
    CustomAuthController, AnalyticsDashboardController, DomainController, PlanController,
    SuperAdminDashboardController, MessageController, CalendarController, EventController,
    NotificationController, ActivityLogController, BackupController, AuditController,
    TaxCenterController, TaxFilingController, TaxAuthorityConnectionController, PeriodCloseController, ProjectManagementController,
    BusinessWorkspaceController, AiQuickAgentController, RecurringTransactionController, FinanceApprovalController, FixedAssetController, BudgetController,
    AdvancePaymentController, AgentPortalController, StateManagerCrmController,
    TwoFactorAuthenticationController
};
use App\Http\Controllers\RecurringInvoiceController;
use App\Http\Controllers\SuperAdmin\DeploymentManagerController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\RegistrationEmailApprovalController;
use App\Http\Controllers\FinancialResetController;
use App\Http\Controllers\DatabaseResetController;
use App\Http\Controllers\DemoRequestController;
use App\Http\Controllers\DemoCustomerWorkspaceController;
use App\Http\Controllers\AdminDemoRequestController;

/*
|--------------------------------------------------------------------------
| PUBLIC ROUTES
|--------------------------------------------------------------------------
*/

Route::get('/robots.txt', function () {
    $content = str_replace(
        'https://smartprobook.com/sitemap.xml',
        \App\Support\SearchVisibility::baseUrl() . '/sitemap.xml',
        file_get_contents(public_path('robots.txt'))
    );

    return response($content, 200)->header('Content-Type', 'text/plain; charset=UTF-8');
});

Route::get('/sitemap.xml', function () {
    $urls = collect(\App\Support\SearchVisibility::PUBLIC_PAGES)
        ->map(fn ($name) => ['loc' => \App\Support\SearchVisibility::canonical(route($name))]);
    $blogUrls = \App\Models\BlogPost::published()
        ->orderByDesc('published_at')
        ->get(['slug', 'updated_at'])
        ->map(fn ($post) => [
            'loc' => \App\Support\SearchVisibility::canonical(route('blog.show', $post->slug)),
            'lastmod' => $post->updated_at?->toAtomString(),
        ]);
    $urls = $urls->concat($blogUrls);
    $xml = view('sitemap.xml', compact('urls'));
    return response($xml, 200)->header('Content-Type', 'application/xml; charset=UTF-8');
})->name('sitemap.xml');

Route::get('/', [LandingController::class, 'index'])->name('landing.index');
Route::get('/about-us', [LandingController::class, 'about'])->name('landing.about');
Route::get('/contact-us', [LandingController::class, 'contact'])->name('landing.contact');
Route::get('/demo', [LandingController::class, 'demo'])->name('landing.demo');
Route::post('/contact-us', [LandingController::class, 'storeContact'])->middleware('throttle:5,1')->name('contact.store');
Route::get('/blog', [\App\Http\Controllers\BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [\App\Http\Controllers\BlogController::class, 'show'])->name('blog.show');
Route::post('/blog/{slug}/comments', [\App\Http\Controllers\BlogController::class, 'comment'])->middleware('throttle:5,1')->name('blog.comments.store');

// Demo request (public — controlled access, NOT a free-for-all demo)
Route::get('/request-demo', [DemoRequestController::class, 'create'])->name('demo.request.form');
Route::post('/request-demo', [DemoRequestController::class, 'store'])->name('demo.request.store')->middleware('throttle:5,1');
Route::get('/request-demo/thank-you', [DemoRequestController::class, 'success'])->name('demo.request.success');
Route::get('/media/product-image/{path}', [ProductController::class, 'serveImage'])
    ->where('path', '.*')
    ->name('products.image');
Route::get('/media/public/{path}', [ProductController::class, 'serveImage'])
    ->where('path', '.*')
    ->name('media.public');
Route::get('/our-team', [LandingController::class, 'team'])->name('landing.team');
Route::get('/company-policy', [LandingController::class, 'policy'])->name('landing.policy');
Route::redirect('/projects/lahome-properties', '/projects/property234-com', 301);
Route::get('/projects/property234-com', [LandingController::class, 'projectLahome'])->name('landing.projects.lahome');
Route::get('/projects/master-jamb', [LandingController::class, 'projectMasterJamb'])->name('landing.projects.master-jamb');
Route::get('/projects/payplus', [LandingController::class, 'projectPayplus'])->name('landing.projects.payplus');
Route::get('/pricing', [SubscriptionController::class, 'plans'])->name('pricing');
Route::get('/membership-plans', [SubscriptionController::class, 'plans'])->name('membership-plans');
Route::get('/shop/{slug}', [\App\Http\Controllers\OnlineStoreController::class, 'catalogue'])->name('storefront.catalogue');
Route::get('/shop/{slug}/media/{product}/{file}', [\App\Http\Controllers\OnlineStoreController::class, 'productMedia'])->whereNumber('product')->where('file', '[A-Za-z0-9]+\.[a-z0-9]+')->name('storefront.media');
Route::get('/shop/{slug}/products', [\App\Http\Controllers\OnlineStoreController::class, 'productGallery'])->name('storefront.products');
Route::get('/shop/{slug}/about', [\App\Http\Controllers\OnlineStoreController::class, 'about'])->name('storefront.about');
Route::post('/shop/{slug}/orders', [\App\Http\Controllers\OnlineStoreController::class, 'placeOrder'])->middleware('throttle:10,1')->name('storefront.orders.store');
Route::get('/store', [\App\Http\Controllers\OnlineStoreController::class, 'catalogue'])->name('storefront.custom-domain');
Route::get('/store/media/{product}/{file}', [\App\Http\Controllers\OnlineStoreController::class, 'customDomainMedia'])->whereNumber('product')->where('file', '[A-Za-z0-9]+\.[a-z0-9]+')->name('storefront.custom-domain.media');
Route::get('/store/products', [\App\Http\Controllers\OnlineStoreController::class, 'productGallery'])->name('storefront.custom-domain.products');
Route::get('/store/about', [\App\Http\Controllers\OnlineStoreController::class, 'about'])->name('storefront.custom-domain.about');
Route::post('/store/orders', [\App\Http\Controllers\OnlineStoreController::class, 'placeOrder'])->middleware('throttle:10,1')->name('storefront.custom-domain.orders.store');
Route::get('/deploy-infrastructure', function (\Illuminate\Http\Request $request) {
    // Always start deployment from a clean state (no stale plan/checkout context).
    $request->session()->forget([
        'selected_plan_id',
        'selected_plan',
        'selected_cycle',
        'selected_amount',
        'billing_cycle',
        'plan',
        'reg_role',
        'checkout_from_deployment',
        'deployment_manager_id',
        'deployment_customer_id',
        'deployment_company_id',
        'deployment_subscription_id',
    ]);

    return redirect()->to(route('landing.index') . '#product-video');
})->name('deploy.infrastructure');
Route::get('/session/ping', function () {
    return response()->json([
        'ok' => true,
        'ts' => now()->toIso8601String(),
    ]);
})->name('session.ping');

Route::get('/session/csrf-token', function (\Illuminate\Http\Request $request) {
    return response()->json([
        'token' => csrf_token(),
    ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
})->name('session.csrf-token');

Route::get('/workspace-not-found', function () {
    return response()->view('errors.workspace-not-found', [], 404);
})->name('workspace.not.found');

// Public upgrade redirect — guests are handled inside the controller (redirected to register with plan stored in session)
Route::get('/membership-plans/upgrade', [SubscriptionController::class, 'redirectToUpgradeCheckout'])->name('subscription.upgrade.redirect');

Route::middleware(['auth'])->group(function () {
    Route::post('/registration/subdomain/check', [DeploymentManagerController::class, 'checkSubdomain'])
        ->middleware('throttle:30,1')
        ->name('registration.subdomain.check');
    Route::post('/workspace/businesses/{companyId}/activate', [BusinessWorkspaceController::class, 'activate'])->name('workspace.businesses.activate');
    Route::get('/workspace/businesses/new', [BusinessWorkspaceController::class, 'create'])->name('workspace.businesses.create');
    Route::get('/workspace/business/dashboard', [DashboardController::class, 'businessDashboard'])->middleware('subscription.active')->name('workspace.business.dashboard');
    Route::get('/workspace/business', [DashboardController::class, 'switchToBusinessWorkspace'])->middleware('subscription.active')->name('workspace.business');
    Route::get('/workspace/platform', [DashboardController::class, 'switchToPlatformWorkspace'])->name('workspace.platform');
    Route::get('/subscription/expired', [HomeController::class, 'subscriptionExpired'])->name('subscription.expired');
    Route::get('/settings/two-factor', [TwoFactorAuthenticationController::class, 'show'])->name('two-factor');
    Route::post('/settings/two-factor/setup', [TwoFactorAuthenticationController::class, 'beginSetup'])->name('two-factor.setup');
    Route::post('/settings/two-factor/confirm', [TwoFactorAuthenticationController::class, 'confirmSetup'])->name('two-factor.confirm');
    Route::post('/settings/two-factor/recovery-codes', [TwoFactorAuthenticationController::class, 'regenerateRecoveryCodes'])->name('two-factor.recovery-codes');
    Route::delete('/settings/two-factor', [TwoFactorAuthenticationController::class, 'disable'])->name('two-factor.disable');
});

Route::get('/locations/states', [AuthController::class, 'registrationStates'])->name('locations.states');
Route::get('/locations/councils', [AuthController::class, 'registrationCouncils'])->name('locations.councils');
Route::post('/registration/email/send', [RegistrationEmailApprovalController::class, 'send'])
    ->middleware('throttle:registration-email')->name('registration-verification.send');
Route::post('/registration/email/status', [RegistrationEmailApprovalController::class, 'status'])
    ->middleware('throttle:registration-email')->name('registration-verification.status');
Route::get('/registration/email/{token}', [RegistrationEmailApprovalController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:registration-email')->name('registration-verification.show');
Route::post('/registration/email/{token}', [RegistrationEmailApprovalController::class, 'verify'])
    ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:registration-email')->name('registration-verification.verify');
Route::get('/email/verify', [EmailVerificationController::class, 'show'])->name('email-verification.notice');
Route::get('/email/verify/{user}/continue', [EmailVerificationController::class, 'continueFromEmail'])
    ->middleware('throttle:10,1')
    ->name('email-verification.continue');
Route::post('/email/verify', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:6,1')
    ->name('email-verification.verify');
Route::post('/email/verify/resend', [EmailVerificationController::class, 'resend'])
    ->middleware('throttle:3,1')
    ->name('email-verification.resend');

/*
|--------------------------------------------------------------------------
| AUTHENTICATION ROUTES
|--------------------------------------------------------------------------
*/

Route::get('/desktop-launch', [AuthController::class, 'desktopLaunch'])->name('desktop.launch');

Route::middleware('guest')->group(function () {
    Route::get('/saas-login', [AuthController::class, 'showLogin'])->name('saas-login');
    Route::post('/saas-login', [AuthController::class, 'login'])->name('saas-login.post');
    Route::get('/login-account', [AuthController::class, 'showLogin'])->name('login-account');
    Route::post('/login-account', [AuthController::class, 'login'])->name('login-account.post');
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::get('/two-factor-challenge', [TwoFactorAuthenticationController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorAuthenticationController::class, 'verifyChallenge'])->name('two-factor.challenge.verify');

    Route::get('/saas-register', [AuthController::class, 'showRegister'])->name('saas-register');
    Route::post('/saas-register', [AuthController::class, 'register'])->name('saas-register.post');
    Route::post('/saas-register/social/cancel', [AuthController::class, 'cancelSocialRegistration'])->name('social.register.cancel');
    Route::get('/saas-register/location/states', [AuthController::class, 'registrationStates'])->name('saas-register.location.states');
    Route::get('/saas-register/location/councils', [AuthController::class, 'registrationCouncils'])->name('saas-register.location.councils');
    Route::get('/register-account', [AuthController::class, 'showRegister'])->name('saas-register-initial');
    Route::post('/register-account', [AuthController::class, 'register'])->name('saas-register-initial.post');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');

    Route::get('/auth/{provider}', [AuthController::class, 'redirectToProvider'])->name('social.login');
    Route::get('/auth/{provider}/callback', [AuthController::class, 'handleProviderCallback'])->name('social.callback');

    Route::get('/forgot-password', [AuthController::class, 'showForgotPasswordForm'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLinkEmail'])->name('password.email');
    Route::get('/reset-password', function () {
        return redirect()->route('password.request')
            ->with('error', 'A valid password reset link is required. Request a new reset email to continue.');
    });
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'updatePassword'])->name('password.update');
});

Route::match(['get', 'post'], '/logout', [AuthController::class, 'logout'])->name('logout');

/*
|--------------------------------------------------------------------------
| SUBSCRIPTION & PAYMENT ROUTES
|--------------------------------------------------------------------------
*/

Route::controller(SubscriptionController::class)->group(function () {
    Route::get('/select-plan', 'plans')->name('saas.select_plan');
    Route::post('/select-plan/save', 'savePlan')->name('saas.select_plan.save');
    Route::get('/setup-workspace/{id?}', 'create')->name('saas.setup.legacy');
    Route::post('/setup-workspace/save', 'store')->name('user.setup.save.legacy');
});

/*
|--------------------------------------------------------------------------
| MANAGER VERIFICATION ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware(['auth'])->group(function () {
    Route::get('/manager/pending-approval', fn() => view('Auth.manager_pending'))->name('manager.pending.notice');
    Route::get('/registration/pending-approval', fn() => view('Auth.manager_pending'))->name('registration.pending.notice');
    Route::get('/manager/verify-profile', [DeploymentManagerController::class, 'showVerificationForm'])->name('manager.verification.form');
    Route::post('/manager/verify-profile', [DeploymentManagerController::class, 'submitVerification'])->name('manager.submit.verification');
    Route::post('/verify', [DeploymentManagerController::class, 'submitVerification'])->name('submit.verification');
});



// ============================================================
// SAAS / SUBSCRIPTION ROUTES (outside deployment prefix)
// ============================================================


Route::middleware(['auth'])->group(function () {

    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::match(['get', 'post'], '/ai/quick-agent/query', [AiQuickAgentController::class, 'query'])->middleware('subscription.active')->name('ai.quick-agent.query');

    // ── Subscription / SaaS routes ──────────────────────────────
    Route::controller(SubscriptionController::class)->group(function () {

        // Setup wizard (domain/workspace config)
        Route::get('/saas/setup/{id?}',             'create')              ->name('saas.setup');
        Route::post('/saas/setup',                  'store')               ->name('saas.store');

        // Checkout
        Route::get('/saas/checkout/{id}',           'checkout')            ->name('saas.checkout');

        // Payment processing (gateway selector)
        Route::post('/saas/payment/process/{id}',   'processPayment')      ->name('saas.payment.process.checkout');

        // Payment gateway callback (returns from Paystack / Flutterwave etc.)
        Route::get('/saas/payment/callback',        'handlePaymentCallback')->name('saas.payment.callback');
        Route::post('/saas/payment/callback',       'handlePaymentCallback')->name('saas.payment.callback.post');

        // ── Success pages ──
        // saas.success      → used by regular payment flow (has {id}, uses saas.success blade)
        Route::get('/saas/success/{id}',            'success')             ->name('saas.success');

        // saas.payment.success → used by deployment flow (no {id}, uses subscriptions.payment-success blade)
        Route::get('/saas/payment/success',         'paymentSuccess')      ->name('saas.payment.success');
        Route::get('/saas/switch-back-manager',     'switchBackToManager') ->name('saas.switch-back-manager');

        // Cancel
        Route::get('/saas/payment/cancel',          'paymentCancel')       ->name('saas.payment.cancel');

        // Other
        Route::get('/review/pending',               'customReview')        ->name('management.review');
        Route::get('/invoice/print/{id}',           'printInvoice')        ->name('invoice.print');
        Route::get('/invoice/download/{id}',        'downloadPDF')         ->name('invoice.download');
    });

    Route::prefix('messages')->middleware('subscription.active')->group(function () {
        Route::get('/', [MessageController::class, 'index'])->name('messages.index');
        Route::get('/{id}', [MessageController::class, 'show'])->name('messages.show');
        Route::post('/store', [MessageController::class, 'store'])->name('messages.store');
        Route::post('/send', [ChatController::class, 'send'])->name('chat.send');
        Route::get('/thread/{user}', [MessageController::class, 'thread'])->name('messages.thread');
    });

    Route::get('/chat/{id}', [MessageController::class, 'show'])
        ->whereNumber('id')
        ->middleware('subscription.active')
        ->name('messages.chat.show');

    // Project Management
    Route::controller(ProjectManagementController::class)->prefix('projects')->name('projects.')->middleware(['subscription.active', 'plan.access:pro,enterprise'])->group(function () {
        Route::get('/', 'index')->middleware('permission:projects.projects.view')->name('index');
        Route::post('/', 'storeProject')->middleware('permission:projects.projects.create')->name('store');
        Route::patch('/{project}', 'updateProject')->middleware('permission:projects.projects.edit')->name('update');
        Route::post('/{project}/tasks', 'storeTask')->middleware('permission:projects.projects.edit')->name('tasks.store');
    });
    Route::patch('/project-tasks/{task}', [ProjectManagementController::class, 'updateTask'])
        ->middleware(['subscription.active', 'plan.access:pro,enterprise', 'permission:projects.projects.edit'])
        ->name('projects.tasks.update');
});

// ============================================================
// ALL DEPLOYMENT MANAGER ROUTES
// ============================================================
Route::middleware(['auth', 'manager.verified'])
    ->prefix('deployment')
    ->name('deployment.')
    ->group(function () {

    // ----------------------------------------------------------
    // DASHBOARD & ANALYTICS
    // ----------------------------------------------------------
    Route::get('/dashboard',  [StateManagerCrmController::class, 'overview'])    ->name('dashboard');
    Route::get('/analytics',  [DeploymentManagerController::class, 'analytics']) ->name('stats');
    Route::get('/crm', [StateManagerCrmController::class, 'overview'])->name('crm.overview');
    Route::get('/agents', [StateManagerCrmController::class, 'agents'])->name('crm.agents');
    Route::get('/leads', [StateManagerCrmController::class, 'leads'])->name('crm.leads');
    Route::get('/tickets', [StateManagerCrmController::class, 'tickets'])->name('crm.tickets');
    Route::get('/violations', [StateManagerCrmController::class, 'violations'])->name('crm.violations');
    Route::get('/wallet', [StateManagerCrmController::class, 'wallet'])->name('crm.wallet');
    Route::get('/performance', [StateManagerCrmController::class, 'performance'])->name('crm.performance');
    Route::get('/content-hub', [StateManagerCrmController::class, 'contentHub'])->name('crm.content-hub');
    Route::post('/agents/invite', [StateManagerCrmController::class, 'inviteAgent'])->name('crm.agents.invite');
    Route::post('/agents/{agent}/assign-zone', [StateManagerCrmController::class, 'assignZone'])->name('crm.agents.assign-zone');
    Route::post('/agents/{agent}/violations', [StateManagerCrmController::class, 'addViolation'])->name('crm.agents.violations.store');
    Route::post('/agents/{agent}/suspend', [StateManagerCrmController::class, 'suspendAgent'])->name('crm.agents.suspend');
    Route::post('/agents/{agent}/activate', [StateManagerCrmController::class, 'activateAgent'])->name('crm.agents.activate');
    Route::get('/advanced-reports', [StateManagerCrmController::class, 'reports'])->name('crm.reports');

    // ----------------------------------------------------------
    // CUSTOMER REGISTRATION
    // ----------------------------------------------------------
    Route::get('/customers/create',   [DeploymentManagerController::class, 'create']) ->name('customers.create');
    Route::post('/customers/store',   [DeploymentManagerController::class, 'store'])  ->name('customers.store');
    Route::post('/customers/process', [DeploymentManagerController::class, 'store'])  ->name('customers.process');  // ← form posts here

    // ----------------------------------------------------------
    // PAYMENT PROCESSING (from deployment checkout)
    // ----------------------------------------------------------
    Route::post('/process-payment/{id}', [DeploymentManagerController::class, 'processPayment']) ->name('process-payment');

    // ----------------------------------------------------------
    // RECEIPT
    // ----------------------------------------------------------
    Route::get('/receipt/{id}', [DeploymentManagerController::class, 'receipt']) ->name('registration.receipt');

    // ----------------------------------------------------------
    // USERS
    // ----------------------------------------------------------
    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/',           [DeploymentManagerController::class, 'usersList'])    ->name('index');
        Route::get('/create',     [DeploymentManagerController::class, 'create'])       ->name('create');
        Route::post('/',          [DeploymentManagerController::class, 'store'])        ->name('store');
        Route::get('/{id}',       [DeploymentManagerController::class, 'show'])         ->name('view');
        Route::get('/{id}/edit',  [DeploymentManagerController::class, 'edit'])         ->name('edit');
        Route::put('/{id}',       [DeploymentManagerController::class, 'update'])       ->name('update');
        Route::post('/{id}/activate',   [DeploymentManagerController::class, 'activate'])   ->name('activate');
        Route::post('/{id}/suspend',    [DeploymentManagerController::class, 'suspend'])    ->name('suspend');
        Route::post('/{id}/deactivate', [DeploymentManagerController::class, 'deactivate']) ->name('deactivate');
    });

    // ----------------------------------------------------------
    // COMPANIES / CLIENTS
    // ----------------------------------------------------------
    Route::prefix('companies')->name('companies.')->group(function () {
        Route::get('/',           [DeploymentManagerController::class, 'companiesIndex'])   ->name('index');
        Route::get('/create',     [DeploymentManagerController::class, 'createCompany'])    ->name('create');  // ← was missing
        Route::get('/active',     [DeploymentManagerController::class, 'activeCompanies'])  ->name('active');
        Route::get('/pending',    [DeploymentManagerController::class, 'pendingCompanies']) ->name('pending');
        Route::post('/{id}/pay-trial', [DeploymentManagerController::class, 'payForTrialCompany'])->name('pay-trial');
        Route::get('/{id}',       [DeploymentManagerController::class, 'viewCompany'])      ->name('view');
        Route::get('/{id}/edit',  [DeploymentManagerController::class, 'editCompany'])      ->name('edit');
        Route::put('/{id}',       [DeploymentManagerController::class, 'updateCompany'])    ->name('update');
        Route::delete('/{id}',    [DeploymentManagerController::class, 'deleteCompany'])    ->name('delete');
        Route::post('/{id}/suspend',  [DeploymentManagerController::class, 'suspendCompany'])  ->name('suspend');
        Route::post('/{id}/activate', [DeploymentManagerController::class, 'activateCompany']) ->name('activate');
    });

    // ----------------------------------------------------------
    // SUBSCRIPTIONS
    // ----------------------------------------------------------
    Route::prefix('subscriptions')->name('subscription.')->group(function () {
        Route::get('/overview',      [DeploymentManagerController::class, 'subscriptionOverview'])   ->name('overview');
        Route::get('/renewals',      [DeploymentManagerController::class, 'subscriptionRenewals'])   ->name('renewals');
        Route::get('/expiring',      [DeploymentManagerController::class, 'expiringSubscriptions'])  ->name('expiring');
        Route::post('/{id}/pay-trial', [DeploymentManagerController::class, 'payForTrialSubscription'])->name('pay-trial');
        Route::get('/add-users',     [DeploymentManagerController::class, 'addUsersToBusiness'])      ->name('add-users');
        Route::post('/add-users',    [DeploymentManagerController::class, 'storeAddedBusinessUsers']) ->name('add-users.store');
        Route::get('/{id}/history',  [DeploymentManagerController::class, 'subscriptionHistory'])    ->name('history');  // ← WAS MISSING - caused crash
        Route::post('/{id}/renew',   [DeploymentManagerController::class, 'renewSubscription'])      ->name('renew');
    });

    // ----------------------------------------------------------
    // COMMISSIONS
    // ----------------------------------------------------------
    Route::prefix('commissions')->name('commissions.')->group(function () {
        Route::get('/',        [DeploymentManagerController::class, 'commissionsIndex'])   ->name('index');
        Route::get('/pending', [DeploymentManagerController::class, 'pendingCommissions']) ->name('pending');
        Route::get('/paid',    [DeploymentManagerController::class, 'paidCommissions'])    ->name('paid');
        Route::post('/payout-profile', [DeploymentManagerController::class, 'updatePayoutProfile'])->name('payout-profile');
        Route::post('/request-payout', [DeploymentManagerController::class, 'requestPayout'])->name('request-payout');
        Route::get('/{id}',    [DeploymentManagerController::class, 'commissionDetails'])  ->name('details');
    });

    // ----------------------------------------------------------
    // INVOICES
    // ----------------------------------------------------------
    Route::prefix('invoices')->name('invoices.')->group(function () {
        Route::get('/',            [DeploymentManagerController::class, 'invoicesIndex']) ->name('index');
        Route::get('/create',      [DeploymentManagerController::class, 'createInvoice']) ->name('create');
        Route::post('/',           [DeploymentManagerController::class, 'storeInvoice'])  ->name('store');
        Route::get('/{id}',        [DeploymentManagerController::class, 'viewInvoice'])   ->name('view');
        Route::get('/{id}/download', [DeploymentManagerController::class, 'downloadInvoice']) ->name('download');
    });

    // ----------------------------------------------------------
    // PAYMENTS
    // ----------------------------------------------------------
    Route::prefix('payments')->name('payments.')->group(function () {
        Route::get('/',          [DeploymentManagerController::class, 'paymentsIndex'])     ->name('index');
        Route::get('/pending',   [DeploymentManagerController::class, 'pendingPayments'])   ->name('pending');
        Route::get('/completed', [DeploymentManagerController::class, 'completedPayments']) ->name('completed');
        Route::get('/{id}',      [DeploymentManagerController::class, 'viewPayment'])       ->name('view');
    });

    // ----------------------------------------------------------
    // REPORTS
    // ----------------------------------------------------------
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/performance',     [DeploymentManagerController::class, 'performanceReport'])    ->name('performance');
        Route::get('/client-activity', [DeploymentManagerController::class, 'clientActivityReport']) ->name('client-activity');
        Route::get('/revenue',         [DeploymentManagerController::class, 'revenueReport'])        ->name('revenue');
        Route::get('/custom',          [DeploymentManagerController::class, 'customReport'])         ->name('custom');
    });

    // ----------------------------------------------------------
    // GEO FINDER / NEARBY BUSINESS LOCATOR
    // ----------------------------------------------------------
    Route::prefix('geo')->name('geo.')->group(function () {
        Route::get('/finder', [MapController::class, 'geoFinder'])->name('index');
        Route::post('/geocode-company', [MapController::class, 'geocodeCompany'])->name('geocode-company');
    });

    // ----------------------------------------------------------
    // SUPPORT
    // ----------------------------------------------------------
    Route::prefix('support')->name('support.')->group(function () {
        Route::get('/tickets',         [DeploymentManagerController::class, 'supportTickets'])  ->name('tickets');
        Route::get('/tickets/create',  [DeploymentManagerController::class, 'createTicket'])    ->name('create-ticket');
        Route::post('/tickets',        [DeploymentManagerController::class, 'storeTicket'])     ->name('store-ticket');
        Route::get('/tickets/{id}',    [DeploymentManagerController::class, 'viewTicket'])      ->name('view-ticket');
        Route::post('/tickets/{id}/reply', [DeploymentManagerController::class, 'replyTicket']) ->name('reply-ticket');
    });

    // ----------------------------------------------------------
    // NOTIFICATIONS  ← was missing
    // ----------------------------------------------------------
    Route::get('/notifications',        [DeploymentManagerController::class, 'notifications'])           ->name('notifications');
    Route::post('/notifications/{id}',  [DeploymentManagerController::class, 'markNotificationRead'])    ->name('notifications.read');
    Route::post('/notifications-all',   [DeploymentManagerController::class, 'markAllNotificationsRead'])->name('notifications.read-all');

    // ----------------------------------------------------------
    // PROFILE & SETTINGS
    // ----------------------------------------------------------
    Route::get('/profile',         [DeploymentManagerController::class, 'profile'])        ->name('profile');
    Route::put('/profile',         [DeploymentManagerController::class, 'updateProfile'])  ->name('profile.update');
    Route::post('/profile/avatar', [DeploymentManagerController::class, 'updateAvatar'])   ->name('profile.avatar');
    Route::get('/settings',        [DeploymentManagerController::class, 'settings'])       ->name('settings');
    Route::put('/settings',        [DeploymentManagerController::class, 'updateSettings']) ->name('settings.update');
    Route::put('/settings/password',[DeploymentManagerController::class, 'updatePassword'])->name('settings.password');

    // ----------------------------------------------------------
    // HELP & EXPORT
    // ----------------------------------------------------------
    Route::get('/help',   [DeploymentManagerController::class, 'helpCenter']) ->name('help');
    Route::get('/help/category/{category}', [DeploymentManagerController::class, 'helpCategory'])->name('help.category');
    Route::get('/help/article/{slug}', [DeploymentManagerController::class, 'helpArticle'])->name('help.article');
    Route::get('/export', [DeploymentManagerController::class, 'exportData']) ->name('export');
    Route::post('/export/generate', [DeploymentManagerController::class, 'generateExport']) ->name('export.generate');
});

// ============================================================
// AGENT PORTAL ROUTES
// ============================================================
Route::middleware(['auth', 'role:agent,state_manager,super_admin'])
    ->prefix('agent')
    ->name('agent.')
    ->group(function () {
        Route::get('/dashboard', [AgentPortalController::class, 'dashboard'])->name('dashboard');
        Route::get('/profile', [HomeController::class, 'profile'])->name('profile');
        Route::get('/settings', [HomeController::class, 'agentSettings'])->name('settings');
        Route::post('/profile/update', [HomeController::class, 'updateProfile'])->name('profile.update');
        Route::post('/profile/avatar', [HomeController::class, 'uploadAvatar'])->name('profile.avatar');
        Route::post('/profile/password', [HomeController::class, 'changePassword'])->name('profile.password');
        Route::post('/profile/update-images', [HomeController::class, 'updateProfileImages'])->name('profile.update.images');
        Route::get('/leads', [AgentPortalController::class, 'leads'])->name('leads');
        Route::get('/find-nearby', [AgentPortalController::class, 'findNearby'])->name('find-nearby');
        Route::get('/nearby-businesses', [AgentPortalController::class, 'findNearby'])->name('nearby-businesses');
        Route::get('/nearby-search', [MapController::class, 'agentNearbySearch'])->middleware('throttle:20,1')->name('nearby.search');
        Route::get('/register-business', [DeploymentManagerController::class, 'create'])->name('registration.create');
        Route::post('/register-business', [DeploymentManagerController::class, 'store'])->name('registration.store');
        Route::get('/add-business-users', [DeploymentManagerController::class, 'addUsersToBusiness'])->name('business-users.add');
        Route::post('/add-business-users', [DeploymentManagerController::class, 'storeAddedBusinessUsers'])->name('business-users.store');
        Route::post('/companies/{id}/pay-trial', [DeploymentManagerController::class, 'payForTrialCompany'])->name('companies.pay-trial');
        Route::post('/subscriptions/{id}/pay-trial', [DeploymentManagerController::class, 'payForTrialSubscription'])->name('subscriptions.pay-trial');
        Route::post('/leads', [AgentPortalController::class, 'storeLead'])->name('leads.store');
        Route::patch('/leads/{lead}', [AgentPortalController::class, 'updateLead'])->name('leads.update');
        Route::delete('/leads/{lead}', [AgentPortalController::class, 'destroyLead'])->name('leads.destroy');
        Route::get('/performance', [AgentPortalController::class, 'performance'])->name('performance');
        Route::get('/earnings', [AgentPortalController::class, 'earnings'])->name('earnings');
        Route::post('/earnings/payout-profile', [AgentPortalController::class, 'updatePayoutProfile'])->name('earnings.payout-profile');
        Route::post('/earnings/request-payout', [AgentPortalController::class, 'requestPayout'])->name('earnings.request-payout');
        Route::get('/knowledge-base', [AgentPortalController::class, 'knowledgeBase'])->name('knowledge-base');
        Route::get('/content-hub', [AgentPortalController::class, 'contentHub'])->name('content-hub');
        Route::get('/upsell-center', [AgentPortalController::class, 'upsellCenter'])->name('upsell-center');
    });
/*
|--------------------------------------------------------------------------
| SUPER ADMIN ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'role:super_admin'])->prefix('superadmin')->name('super_admin.')->group(function () {

    Route::get('/dashboard', [SuperAdminDashboardController::class, 'index'])->name('dashboard');
    Route::get('/blog/comments', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'comments'])->name('blog.comments.index');
    Route::patch('/blog/comments/{comment}', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'updateComment'])->name('blog.comments.update');
    Route::delete('/blog/comments/{comment}', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'destroyComment'])->name('blog.comments.destroy');
    Route::get('/blog', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/create', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'create'])->name('blog.create');
    Route::post('/blog', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'store'])->name('blog.store');
    Route::get('/blog/{post}/edit', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'edit'])->name('blog.edit');
    Route::put('/blog/{post}', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'update'])->name('blog.update');
    Route::delete('/blog/{post}', [\App\Http\Controllers\SuperAdmin\BlogController::class, 'destroy'])->name('blog.destroy');
    Route::get('/modules/{module}', [SuperAdminDashboardController::class, 'openModule'])
        ->where('module', '[a-z0-9-]+')
        ->name('modules.open');
    Route::get('/dashboard/export', [SuperAdminDashboardController::class, 'exportStats'])->name('dashboard.export');
    Route::post('/platform-payouts', [SuperAdminDashboardController::class, 'storePayout'])->name('platform_payouts.store');
    Route::get('/platform-payouts', [SuperAdminDashboardController::class, 'payoutHistory'])->name('platform_payouts.index');
    Route::delete('/platform-payouts/{platformPayout}', [SuperAdminDashboardController::class, 'destroyPayout'])->name('platform_payouts.destroy');

    // User Management
    Route::controller(UserController::class)->group(function () {
        Route::get('/users-list', 'userIndex')->name('super_admin.users.index');
        Route::get('/users-list/export', 'exportUsers')->name('users.export');
        Route::get('/users/create', 'create')->name('users.create');
        Route::post('/users', 'store')->name('users.store');
        Route::get('/users/{id}', 'show')->name('users.show');
        Route::get('/users/{id}/edit', 'edit')->name('users.edit');
        Route::put('/users/{id}', 'update')->name('users.update');
        Route::delete('/users/{id}', 'destroy')->name('users.destroy');
        Route::post('/users/{id}/update-plan', 'updatePlan')->name('users.update-plan');
        Route::post('/users/{id}/activate', 'activate')->name('users.activate');
        Route::post('/users/{id}/deactivate', 'deactivate')->name('users.deactivate');
    });

    // TEMP: Superadmin user impersonation for editing/testing dashboards
    Route::post('/users/{id}/impersonate', [AuthController::class, 'impersonateUser'])->name('users.impersonate');

    // Subscription Management
    Route::controller(SubscriptionController::class)->group(function () {
        Route::get('/subscriptions', 'index')->name('subscriptions.index');
        Route::get('/subscription', 'index')->name('subscription');
        Route::get('/subscriptions/{id}', 'show')->name('subscriptions.show');
        Route::get('/subscriptions/{id}/edit', 'edit')->name('subscriptions.edit');
        Route::put('/subscriptions/{id}', 'update')->name('subscriptions.update');
        Route::delete('/subscriptions/{id}', 'destroy')->name('subscriptions.destroy');
        Route::get('/transactions', 'transactions')->name('subscriptions.transactions');
        Route::get('/subscriptions/{id}/pdf', 'downloadPDF')->name('subscriptions.pdf');
        Route::post('/subscriptions/{id}/status', 'updateStatus')->name('subscriptions.status');
        Route::post('/subscriptions/{id}/transfer/approve', 'approveTransfer')->name('subscriptions.transfer.approve');
        Route::post('/subscriptions/{id}/transfer/reject', 'rejectTransfer')->name('subscriptions.transfer.reject');
        Route::patch('/domain/{id}/status', 'updateStatus')->name('domain.update');
        Route::delete('/domain/{id}', 'destroy')->name('domain.destroy');
    });

    // Company Management
    Route::resource('companies', CompanyController::class);
    Route::controller(CompanyController::class)->prefix('companies')->name('companies.')->group(function () {
        Route::post('/{company}/impersonate', 'impersonate')->name('impersonate');
    });

    // Hotel Management (Super Admin)
    Route::get('/hotels', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'index'])->name('hotels.index');
    Route::post('/hotels/properties', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeProperty'])->name('hotels.properties.store');
    Route::post('/hotels/rooms', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeRoom'])->name('hotels.rooms.store');
    Route::get('/hotels/rooms/{room}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'room'])->name('hotels.rooms.show');
    Route::put('/hotels/rooms/{room}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'updateRoom'])->name('hotels.rooms.update');
    Route::get('/hotels/rooms/{room}/images', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'roomImages'])->name('hotels.rooms.images.index');
    Route::post('/hotels/rooms/{room}/images', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeRoomImages'])->name('hotels.rooms.images.store');
    Route::delete('/hotels/rooms/{room}/images/{image}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'destroyRoomImage'])->name('hotels.rooms.images.destroy');
    Route::post('/hotels/rooms/{room}/blocks', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeRoomBlock'])->name('hotels.rooms.blocks.store');
    Route::delete('/hotels/room-blocks/{block}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'releaseRoomBlock'])->name('hotels.rooms.blocks.release');
    Route::post('/hotels/housekeeping/tasks', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeHousekeepingTask'])->name('hotels.housekeeping.tasks.store');
    Route::post('/hotels/housekeeping/tasks/{task}/status', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'updateHousekeepingTaskStatus'])->name('hotels.housekeeping.tasks.status');
    Route::post('/hotels/maintenance/tickets', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeMaintenanceTicket'])->name('hotels.maintenance.tickets.store');
    Route::post('/hotels/maintenance/tickets/{ticket}/status', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'updateMaintenanceTicketStatus'])->name('hotels.maintenance.tickets.status');
    Route::post('/hotels/room-types', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeRoomType'])->name('hotels.room_types.store');
    Route::put('/hotels/room-types/{type}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'updateRoomType'])->name('hotels.room_types.update');
    Route::post('/hotels/service-charges', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'storeServiceCharge'])->name('hotels.service_charges.store');
    Route::put('/hotels/folio-items/{item}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'updateServiceCharge'])->name('hotels.service_charges.update');
    Route::delete('/hotels/folio-items/{item}', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'destroyServiceCharge'])->name('hotels.service_charges.destroy');
    Route::get('/hotels/folio-items/{item}/receipt', [\App\Http\Controllers\SuperAdmin\HotelController::class, 'serviceReceipt'])->name('hotels.receipts.show');

    // Livestock Management (Super Admin)
    Route::get('/livestock', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'index'])->name('livestock.index');
    Route::post('/livestock/farms', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeFarm'])->name('livestock.farms.store');
    Route::put('/livestock/farms/{farm}', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'updateFarm'])->name('livestock.farms.update');
    Route::post('/livestock/flocks', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeFlock'])->name('livestock.flocks.store');
    Route::patch('/livestock/flocks/{flock}/status', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'updateFlockStatus'])->name('livestock.flocks.status');
    Route::post('/livestock/investments', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeInvestment'])->name('livestock.investments.store');
    Route::post('/livestock/opex', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeOpex'])->name('livestock.opex.store');
    Route::post('/livestock/revenue', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeRevenue'])->name('livestock.revenue.store');
    Route::post('/livestock/production', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeProduction'])->name('livestock.production.store');
    Route::post('/livestock/inventory', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'storeInventory'])->name('livestock.inventory.store');
    Route::delete('/livestock/records/{type}/{id}', [\App\Http\Controllers\SuperAdmin\LivestockController::class, 'destroyRecord'])->name('livestock.records.destroy');



    // Domains
    Route::controller(DomainController::class)->group(function () {
        Route::get('/domains', 'index')->name('domains.index');
        Route::get('/domains/create', 'create')->name('domains.create');
        Route::post('/domains', 'store')->name('domains.store');
        Route::get('/domains/{id}/edit', 'edit')->name('domains.edit');
        Route::put('/domains/{id}', 'update')->name('domains.update');
        Route::delete('/domains/{id}', 'destroy')->name('domains.destroy');
        Route::post('/domains/{id}/status', 'updateStatus')->name('domains.status');
        Route::post('/domains/store-setup/{id}', 'storeSetup')->name('domain.store-setup');
        Route::post('/domains/{id}/verify', 'verify')->name('domains.verify');
    });

    // Plans
    Route::controller(PlanController::class)->group(function () {
        Route::get('/plans', 'index')->name('plans.index');
        Route::get('/packages', 'index')->name('packages.index');
        Route::get('/plans/create', 'create')->name('plans.create');
        Route::get('/packages/create', 'create')->name('packages.create');
        Route::post('/plans/store', 'store')->name('plans.store');
        Route::post('/packages/store', 'store')->name('packages.store');
        Route::get('/plans/{id}/edit', 'edit')->name('plans.edit');
        Route::get('/packages/{id}/edit', 'edit')->name('packages.edit');
        Route::put('/plans/{id}', 'update')->name('plans.update');
        Route::post('/packages/{id}', 'update')->name('packages.update');
        Route::delete('/plans/{id}', 'destroy')->name('plans.destroy');
        Route::delete('/packages/{id}', 'destroy')->name('packages.delete');
    });

    // Analytics
    Route::controller(AnalyticsDashboardController::class)->group(function () {
        Route::get('/analytics', 'getSalesAnalytics')->name('analytics');
        Route::get('/analytics/export', 'exportAnalytics')->name('analytics.export');
        Route::get('/revenue-report', 'revenueReport')->name('revenue.report');
    });

    // Deployment Managers
    Route::prefix('managers')->name('managers.')->group(function () {
        Route::get('/list', [SuperAdminDashboardController::class, 'listManagers'])->name('list');
        Route::get('/pending', [SuperAdminDashboardController::class, 'pendingManagers'])->name('pending');
        Route::get('/suspended', [SuperAdminDashboardController::class, 'suspendedManagers'])->name('suspended');
        Route::get('/approved', [SuperAdminDashboardController::class, 'approvedManagers'])->name('approved');
        Route::post('/{id}/email', [SuperAdminDashboardController::class, 'emailManager'])->name('email');
        Route::post('/{id}/approve', [SuperAdminDashboardController::class, 'approveManager'])->name('approve');
        Route::post('/{id}/suspend', [SuperAdminDashboardController::class, 'suspendManager'])->name('suspend');
        Route::post('/{id}/activate', [SuperAdminDashboardController::class, 'activateManager'])->name('activate');
        Route::post('/{id}/reject', [SuperAdminDashboardController::class, 'rejectManager'])->name('reject');
        Route::delete('/{id}', [SuperAdminDashboardController::class, 'deleteManager'])->name('delete');
    });

    // Registered Users
    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/', [SuperAdminDashboardController::class, 'listUsers'])->name('index');
        Route::put('/businesses/{id}', [SuperAdminDashboardController::class, 'updateRegisteredBusiness'])->name('businesses.update');
        Route::delete('/businesses/bulk-delete', [SuperAdminDashboardController::class, 'bulkDeletePendingBusinesses'])->name('businesses.bulk-delete');
        Route::delete('/businesses/{id}', [SuperAdminDashboardController::class, 'deleteRegisteredBusiness'])->name('businesses.delete');
        Route::post('/{id}/suspend', [SuperAdminDashboardController::class, 'suspendUser'])->name('suspend');
        Route::post('/{id}/activate', [SuperAdminDashboardController::class, 'activateUser'])->name('activate');
        Route::post('/{id}/email', [SuperAdminDashboardController::class, 'emailUser'])->name('email');
        Route::delete('/{id}', [SuperAdminDashboardController::class, 'deleteUser'])->name('delete');
    });

    // Direct transfer users (users not onboarded through a deployment manager)
    Route::prefix('transfer-users')->name('transfer_users.')->group(function () {
        Route::get('/', [SuperAdminDashboardController::class, 'transferUsers'])->name('index');
        Route::post('/{id}/approve', [SubscriptionController::class, 'approveTransfer'])->name('approve');
        Route::post('/{id}/reject', [SubscriptionController::class, 'rejectTransfer'])->name('reject');
        Route::post('/{id}/suspend', [SubscriptionController::class, 'suspendTransfer'])->name('suspend');
    });

    Route::get('/settings', [DeploymentManagerController::class, 'settings'])->name('settings');
    Route::post('/settings/update', [DeploymentManagerController::class, 'updateSettings'])->name('settings.update');
    Route::get('/activity-log', [ActivityLogController::class, 'index'])->name('activity_log.index');
    Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('/backups/create', [BackupController::class, 'create'])->name('backups.create');
    Route::get('/backups/{id}/download', [BackupController::class, 'download'])->name('backups.download');

    // Financial Reset (super-admin only — wipes all transactional data for the company)
    Route::get('/financial-reset',  [FinancialResetController::class, 'index'])  ->name('financial.reset');
    Route::post('/financial-reset', [FinancialResetController::class, 'execute'])->name('financial.reset.execute');

    // Full Database Reset (super-admin only — wipes ALL business data, preserves super admin)
    Route::get('/database-reset',  [DatabaseResetController::class, 'index'])  ->name('database.reset');
    Route::post('/database-reset', [DatabaseResetController::class, 'execute'])->name('database.reset.execute');

    // Super-admin free/custom deployment. Uses the normal tenant-safe deployment flow,
    // but activates the subscription without sending the customer through payment.
    Route::get('/custom-deployments', [DeploymentManagerController::class, 'customDeploymentsIndex'])->name('custom_deployments.index');
    Route::get('/assisted-registrations/create', [DeploymentManagerController::class, 'create'])->name('assisted_registrations.create');
    Route::post('/assisted-registrations', [DeploymentManagerController::class, 'store'])->name('assisted_registrations.store');
    Route::get('/custom-deployments/create', [DeploymentManagerController::class, 'create'])->name('custom_deployments.create');
    Route::post('/custom-deployments', [DeploymentManagerController::class, 'store'])->name('custom_deployments.store');
    Route::get('/registered-businesses/add-users', [DeploymentManagerController::class, 'addUsersToBusiness'])->name('business-users.add');
    Route::post('/registered-businesses/add-users', [DeploymentManagerController::class, 'storeAddedBusinessUsers'])->name('business-users.store');
    Route::get('/custom-deployments/{subscription}/edit', [DeploymentManagerController::class, 'customDeploymentEdit'])->name('custom_deployments.edit');
    Route::put('/custom-deployments/{subscription}', [DeploymentManagerController::class, 'customDeploymentUpdate'])->name('custom_deployments.update');
    Route::post('/custom-deployments/{subscription}/suspend', [DeploymentManagerController::class, 'customDeploymentSuspend'])->name('custom_deployments.suspend');
    Route::post('/custom-deployments/{subscription}/activate', [DeploymentManagerController::class, 'customDeploymentActivate'])->name('custom_deployments.activate');
    Route::delete('/custom-deployments/{subscription}', [DeploymentManagerController::class, 'customDeploymentDestroy'])->name('custom_deployments.destroy');

    // Demo Requests Management
    Route::prefix('demo-requests')->name('demo_requests.')->group(function () {
        Route::get('/', [AdminDemoRequestController::class, 'index'])->name('index');
        Route::post('/settings', [AdminDemoRequestController::class, 'updateSettings'])->name('settings.update');
        Route::get('/{id}', [AdminDemoRequestController::class, 'show'])->name('show');
        Route::post('/{id}/approve', [AdminDemoRequestController::class, 'approve'])->name('approve');
        Route::post('/{id}/reject', [AdminDemoRequestController::class, 'reject'])->name('reject');
        Route::post('/{id}/reset', [AdminDemoRequestController::class, 'reset'])->name('reset');
        Route::post('/{id}/expire', [AdminDemoRequestController::class, 'expire'])->name('expire');
        Route::delete('/bulk-delete', [AdminDemoRequestController::class, 'destroyMany'])->name('bulk-destroy');
        Route::delete('/{id}', [AdminDemoRequestController::class, 'destroy'])->name('destroy');
    });
});

// TEMP: Exit impersonation and restore superadmin session
Route::middleware('auth')->get('/impersonation/leave', [AuthController::class, 'leaveImpersonation'])
    ->name('impersonation.leave');

// Shared authenticated JSON endpoints for quick category actions across tenant pages.
Route::middleware(['auth', 'subscription.active'])->prefix('ajax/inventory')->name('ajax.inventory.')->group(function () {
    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
});

// Hotel tenant routes (isolated from superadmin and protected by hotel tenant gate)
Route::group(['prefix' => 'hotel', 'as' => 'hotel.', 'middleware' => ['auth', 'subscription.active', 'branch.required', 'hotel.tenant', 'plan.access:hotel']], function () {
    Route::get('/dashboard', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('/operations', [\App\Http\Controllers\Hotel\HotelOperationsController::class, 'index'])->name('operations.index');
    Route::post('/operations/requests', [\App\Http\Controllers\Hotel\HotelOperationsController::class, 'store'])->middleware('hotel.permission:frontdesk')->name('operations.requests.store');
    Route::put('/operations/requests/{guestRequest}', [\App\Http\Controllers\Hotel\HotelOperationsController::class, 'update'])->middleware('hotel.permission:frontdesk')->name('operations.requests.update');
    Route::post('/operations/shifts', [\App\Http\Controllers\Hotel\HotelOperationsController::class, 'storeShift'])->name('operations.shifts.store')->middleware('hotel.permission:frontdesk');
    Route::put('/operations/shifts/{shift}', [\App\Http\Controllers\Hotel\HotelOperationsController::class, 'updateShift'])->name('operations.shifts.update')->middleware('hotel.permission:frontdesk');
    Route::get('/front-desk', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'frontDesk'])->name('frontdesk');
    Route::get('/checkin', [\App\Http\Controllers\Hotel\CheckInController::class, 'index'])->name('checkin.index');
    Route::get('/checkout', [\App\Http\Controllers\Hotel\CheckInController::class, 'checkoutDesk'])->name('checkout.index');
    Route::get('/in-house', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'inHouse'])->name('in_house');
    Route::get('/guests', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'guests'])->name('guests');
    Route::post('/guests/{customer}/note', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'updateGuestNote'])->middleware('hotel.permission:frontdesk')->name('guests.note');
    Route::post('/guests/{customer}/profile', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'updateGuestProfile'])->name('guests.profile')->middleware('hotel.permission:frontdesk');
    Route::get('/deposits', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'deposits'])->name('deposits');
    Route::get('/settings', [\App\Http\Controllers\Hotel\HotelDashboardController::class, 'settings'])->name('settings');

    Route::get('/setup/step1', [\App\Http\Controllers\Hotel\HotelSetupController::class, 'step1'])->name('setup.step1');
    Route::post('/setup/step1', [\App\Http\Controllers\Hotel\HotelSetupController::class, 'storeStep1'])->name('setup.storeStep1');
    Route::get('/setup/step2', [\App\Http\Controllers\Hotel\HotelSetupController::class, 'step2'])->name('setup.step2');

    Route::get('/room-types', [\App\Http\Controllers\Hotel\HotelRoomTypeController::class, 'index'])->name('room_types.index');
    Route::get('/room-types/create', [\App\Http\Controllers\Hotel\HotelRoomTypeController::class, 'create'])->name('room_types.create');
    Route::post('/room-types', [\App\Http\Controllers\Hotel\HotelRoomTypeController::class, 'store'])->name('room_types.store');
    Route::get('/room-types/{room_type}/edit', [\App\Http\Controllers\Hotel\HotelRoomTypeController::class, 'edit'])->name('room_types.edit');
    Route::put('/room-types/{room_type}', [\App\Http\Controllers\Hotel\HotelRoomTypeController::class, 'update'])->name('room_types.update');
    Route::delete('/room-types/{room_type}', [\App\Http\Controllers\Hotel\HotelRoomTypeController::class, 'destroy'])->name('room_types.destroy');

    Route::get('/rooms', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'index'])->name('rooms.index');
    Route::get('/rooms/create', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'create'])->name('rooms.create');
    Route::post('/rooms', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'store'])->name('rooms.store');
    Route::get('/rooms/{room}', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'show'])->name('rooms.show');
    Route::get('/rooms/{room}/edit', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'edit'])->name('rooms.edit');
    Route::put('/rooms/{room}', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'update'])->name('rooms.update');
    Route::delete('/rooms/{room}', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'destroy'])->name('rooms.destroy');
    Route::post('/rooms/{room}/images', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'storeImages'])->name('rooms.images.store');
    Route::put('/rooms/{room}/images/order', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'reorderImages'])->name('rooms.images.order');
    Route::delete('/rooms/{room}/images/{image}', [\App\Http\Controllers\Hotel\HotelRoomController::class, 'destroyImage'])->name('rooms.images.destroy');
    Route::get('/rooms-status', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'roomStatus'])->name('rooms.status');
    Route::get('/rooms-calendar', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'roomCalendar'])->name('rooms.calendar');
    Route::post('/rooms-calendar/quick-create', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'quickCreateFromCalendar'])->name('rooms.calendar.quick_create');
    Route::post('/rooms-calendar/block-room', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'blockRoom'])->name('rooms.calendar.block_room');
    Route::post('/reservations/{reservation}/assign-room', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'assignRoom'])->name('reservations.assign_room');
    Route::post('/reservations/{reservation}/extend', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'extendReservation'])->name('reservations.extend');
    Route::post('/stays/{stay}/change-room', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'changeRoom'])->name('stays.change_room');

    Route::get('/rate-plans', [\App\Http\Controllers\Hotel\HotelRatePlanController::class, 'index'])->name('rate_plans.index');
    Route::post('/rate-plans', [\App\Http\Controllers\Hotel\HotelRatePlanController::class, 'store'])->name('rate_plans.store');
    Route::post('/rate-plans/{plan}/duplicate', [\App\Http\Controllers\Hotel\HotelRatePlanController::class, 'duplicate'])->name('rate_plans.duplicate');
    Route::post('/rate-plans/{plan}/toggle', [\App\Http\Controllers\Hotel\HotelRatePlanController::class, 'toggle'])->name('rate_plans.toggle');
    Route::post('/rate-restrictions', [\App\Http\Controllers\Hotel\HotelRatePlanController::class, 'storeRestriction'])->name('rate_restrictions.store')->middleware('hotel.permission:commercial');
    Route::delete('/rate-restrictions/{restriction}', [\App\Http\Controllers\Hotel\HotelRatePlanController::class, 'destroyRestriction'])->name('rate_restrictions.destroy')->middleware('hotel.permission:commercial');

    Route::get('/availability', [\App\Http\Controllers\Hotel\AvailabilityController::class, 'index'])->name('availability.index');
    Route::post('/availability/search', [\App\Http\Controllers\Hotel\AvailabilityController::class, 'search'])->name('availability.search');
    Route::get('/availability/rooms.json', [\App\Http\Controllers\Hotel\AvailabilityController::class, 'roomsJson'])->name('availability.rooms_json');

    Route::get('/reservations', [\App\Http\Controllers\Hotel\ReservationController::class, 'index'])->name('reservations.index');
    Route::get('/reservations/create', [\App\Http\Controllers\Hotel\ReservationController::class, 'create'])->name('reservations.create');
    Route::post('/reservations', [\App\Http\Controllers\Hotel\ReservationController::class, 'store'])->name('reservations.store');
    Route::get('/reservations/{reservation}', [\App\Http\Controllers\Hotel\ReservationController::class, 'show'])->name('reservations.show');
    Route::put('/reservations/{reservation}', [\App\Http\Controllers\Hotel\ReservationController::class, 'update'])->name('reservations.update');
    Route::post('/reservations/{reservation}/status', [\App\Http\Controllers\Hotel\ReservationController::class, 'updateStatus'])->name('reservations.status');
    Route::post('/reservations/{reservation}/deposits', [\App\Http\Controllers\Hotel\HotelDepositController::class, 'store'])->name('reservations.deposits.store');
    Route::post('/reservations/{reservation}/deposits/refund', [\App\Http\Controllers\Hotel\HotelDepositController::class, 'refund'])->name('reservations.deposits.refund');

    Route::get('/walkin', [\App\Http\Controllers\Hotel\WalkInController::class, 'create'])->name('walkin.create');
    Route::post('/walkin', [\App\Http\Controllers\Hotel\WalkInController::class, 'store'])->name('walkin.store');

    Route::post('/checkin/{reservation}', [\App\Http\Controllers\Hotel\CheckInController::class, 'checkin'])->middleware('hotel.permission:frontdesk')->name('checkin');
    Route::post('/checkout/{stay}', [\App\Http\Controllers\Hotel\CheckInController::class, 'checkout'])->middleware('hotel.permission:cashier')->name('checkout');

    Route::get('/folios', [\App\Http\Controllers\Hotel\FolioController::class, 'index'])->name('folios.index');
    Route::get('/folios/{folio}', [\App\Http\Controllers\Hotel\FolioController::class, 'show'])->name('folios.show');
    Route::get('/folios/items/{item}/receipt', [\App\Http\Controllers\Hotel\FolioController::class, 'receipt'])->name('folios.items.receipt');
    Route::post('/folios/{folio}/items', [\App\Http\Controllers\Hotel\FolioController::class, 'storeItem'])->middleware('hotel.permission:cashier')->name('folios.items.store');
    Route::post('/folios/{folio}/services', [\App\Http\Controllers\Hotel\FolioController::class, 'postService'])->middleware('hotel.permission:cashier')->name('folios.services.store');
    Route::post('/folios/{folio}/payments', [\App\Http\Controllers\Hotel\FolioController::class, 'postPayment'])->middleware('hotel.permission:cashier')->name('folios.payments.store');
    Route::post('/folios/{folio}/refunds', [\App\Http\Controllers\Hotel\FolioController::class, 'postRefund'])->middleware('hotel.permission:cashier')->name('folios.refunds.store');
    Route::post('/folios/{folio}/sub-folios', [\App\Http\Controllers\Hotel\FolioController::class, 'createSubFolio'])->middleware('hotel.permission:cashier')->name('folios.sub_folios.store');
    Route::post('/folios/items/{item}/transfer', [\App\Http\Controllers\Hotel\FolioController::class, 'transferItem'])->middleware('hotel.permission:cashier')->name('folios.items.transfer');
    Route::post('/folios/{folio}/close', [\App\Http\Controllers\Hotel\FolioController::class, 'close'])->middleware('hotel.permission:cashier')->name('folios.close');
    Route::post('/folios/{folio}/reopen', [\App\Http\Controllers\Hotel\FolioController::class, 'reopen'])->middleware('hotel.permission:cashier')->name('folios.reopen');

    Route::get('/night-audit', [\App\Http\Controllers\Hotel\NightAuditController::class, 'index'])->name('night_audit.index');
    Route::post('/night-audit/run', [\App\Http\Controllers\Hotel\NightAuditController::class, 'run'])->middleware('hotel.permission:night_audit')->name('night_audit.run');
    Route::post('/night-audit/{audit}/reopen', [\App\Http\Controllers\Hotel\NightAuditController::class, 'reopen'])->middleware('hotel.permission:night_audit')->name('night_audit.reopen');

    Route::get('/restaurant-pos', function () {
        return redirect()->route('sales.showPos', ['context' => 'hotel']);
    })->name('restaurant.pos');

    Route::get('/room-service', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'roomService'])->name('room_service.index');
    Route::get('/laundry', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'laundry'])->name('laundry.index');
    Route::get('/minibar', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'minibar'])->name('minibar.index');
    Route::get('/conference-events', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'conference'])->name('conference.index');
    Route::get('/service-centers/{center}', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'serviceCenter'])->whereIn('center', ['bar', 'gym', 'spa', 'ticketing'])->name('service_centers.show');
    Route::post('/service-centers/{center}/charges', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'postServiceCenterCharge'])->whereIn('center', ['restaurant', 'bar', 'gym', 'spa', 'ticketing', 'room_service', 'laundry', 'minibar', 'conference'])->name('service_centers.charges.store');
    Route::put('/service-center-charges/{item}', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'updateServiceCenterCharge'])->name('service_centers.charges.update');
    Route::delete('/service-center-charges/{item}', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'destroyServiceCenterCharge'])->name('service_centers.charges.destroy');

    Route::get('/corporate-accounts', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'corporateAccounts'])->name('corporate_accounts.index');
    Route::post('/corporate-accounts', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'storeCorporateAccount'])->middleware('hotel.permission:commercial')->name('corporate_accounts.store');
    Route::post('/corporate-accounts/{account}/toggle', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'toggleCorporateAccount'])->middleware('hotel.permission:commercial')->name('corporate_accounts.toggle');
    Route::get('/group-bookings', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'groupBookings'])->name('group_bookings.index');
    Route::post('/group-bookings', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'storeGroupBooking'])->middleware('hotel.permission:commercial')->name('group_bookings.store');
    Route::post('/group-bookings/{group}/allocations', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'storeGroupAllocation'])->middleware('hotel.permission:commercial')->name('group_bookings.allocations.store');
    Route::post('/group-bookings/{group}/status', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'updateGroupStatus'])->middleware('hotel.permission:commercial')->name('group_bookings.status');
    Route::get('/booking-sources', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'bookingSources'])->name('booking_sources.index');
    Route::post('/booking-sources', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'storeBookingSource'])->middleware('hotel.permission:commercial')->name('booking_sources.store');
    Route::post('/booking-sources/{source}/toggle', [\App\Http\Controllers\Hotel\HotelCommercialController::class, 'toggleBookingSource'])->middleware('hotel.permission:commercial')->name('booking_sources.toggle');
    Route::get('/reports', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'reports'])->name('reports.index');
    Route::get('/search', [\App\Http\Controllers\Hotel\HotelWorkspaceController::class, 'search'])->name('search');

    Route::get('/housekeeping', [\App\Http\Controllers\Hotel\HousekeepingController::class, 'index'])->name('housekeeping.index');
    Route::post('/housekeeping/rooms/{room}/dirty', [\App\Http\Controllers\Hotel\HousekeepingController::class, 'markDirty'])->middleware('hotel.permission:housekeeping')->name('housekeeping.rooms.dirty');
    Route::post('/housekeeping/rooms/{room}/clean', [\App\Http\Controllers\Hotel\HousekeepingController::class, 'markClean'])->middleware('hotel.permission:housekeeping')->name('housekeeping.rooms.clean');
    Route::post('/housekeeping/tasks', [\App\Http\Controllers\Hotel\HousekeepingController::class, 'storeTask'])->middleware('hotel.permission:housekeeping')->name('housekeeping.tasks.store');
    Route::post('/housekeeping/tasks/{task}/status', [\App\Http\Controllers\Hotel\HousekeepingController::class, 'updateTaskStatus'])->middleware('hotel.permission:housekeeping')->name('housekeeping.tasks.status');
    Route::post('/housekeeping/tasks/{task}/complete', [\App\Http\Controllers\Hotel\HousekeepingController::class, 'completeTask'])->middleware('hotel.permission:housekeeping')->name('housekeeping.tasks.complete');

    Route::get('/maintenance', [\App\Http\Controllers\Hotel\MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::post('/maintenance', [\App\Http\Controllers\Hotel\MaintenanceController::class, 'store'])->middleware('hotel.permission:maintenance')->name('maintenance.store');
    Route::post('/maintenance/{ticket}/status', [\App\Http\Controllers\Hotel\MaintenanceController::class, 'updateStatus'])->middleware('hotel.permission:maintenance')->name('maintenance.status');
});

Route::group(['prefix' => 'livestock', 'as' => 'livestock.', 'middleware' => ['auth', 'subscription.active', 'branch.required', 'livestock.tenant', 'plan.access:enterprise']], function () {
    Route::get('/', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'index'])->name('dashboard');
    Route::post('/farms', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeFarm'])->name('farms.store');
    Route::post('/flocks', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeFlock'])->name('flocks.store');
    Route::post('/investments', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeInvestment'])->name('investments.store');
    Route::delete('/investments/{investment}', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'destroyInvestment'])->name('investments.destroy');
    Route::post('/opex', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeOpex'])->name('opex.store');
    Route::post('/opex/{entry}/reverse-journal', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'reverseOpexJournal'])->name('opex.journal.reverse');
    Route::delete('/opex/{entry}', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'destroyOpex'])->name('opex.destroy');
    Route::post('/revenue', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeRevenue'])->name('revenue.store');
    Route::post('/revenue/{entry}/reverse-journal', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'reverseRevenueJournal'])->name('revenue.journal.reverse');
    Route::delete('/revenue/{entry}', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'destroyRevenue'])->name('revenue.destroy');
    Route::post('/production', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeProduction'])->name('production.store');
    Route::delete('/production/{production}', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'destroyProduction'])->name('production.destroy');
    Route::post('/inventory', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'storeInventoryMovement'])->name('inventory.store');
    Route::delete('/inventory/{movement}', [\App\Http\Controllers\Livestock\LivestockDashboardController::class, 'destroyInventoryMovement'])->name('inventory.destroy');
});

// Reports hub — authenticated users with an active workspace; individual report routes enforce plan tiers.
Route::middleware(['auth', 'subscription.active'])->group(function () {
    Route::get('/reports', [ReportController::class, 'reportsHub'])->name('reports.hub');
    Route::post('/reports/custom-templates', [ReportController::class, 'storeCustomReportTemplate'])->middleware('plan.access:enterprise')->name('reports.custom.store');
    Route::get('/reports/custom-templates/{templateId}/run', [ReportController::class, 'runCustomReportTemplate'])->middleware('plan.access:enterprise')->name('reports.custom.run');
    Route::post('/reports/custom-templates/{templateId}/duplicate', [ReportController::class, 'duplicateCustomReportTemplate'])->middleware('plan.access:enterprise')->name('reports.custom.duplicate');
    Route::delete('/reports/custom-templates/{templateId}', [ReportController::class, 'destroyCustomReportTemplate'])->middleware('plan.access:enterprise')->name('reports.custom.destroy');
});

Route::view('/remote-support', 'Support.remote-support')
    ->middleware('auth')
    ->name('remote-support');

/*
|--------------------------------------------------------------------------
| TENANT APP ROUTES (ALL COMPLETE ROUTES)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'subscription.active', 'branch.required'])->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('user.dashboard');
    Route::view('/offline-app', 'Settings.offline-app')->name('offline-app.settings');
    Route::get('/blank-page', [HomeController::class, 'blankpage'])->name('blank-page');

    // Profile
    Route::get('/profile', [HomeController::class, 'profile'])->name('profile');
    Route::post('/profile/update', [HomeController::class, 'updateProfile'])->name('profile.update');
    Route::post('/profile/avatar', [HomeController::class, 'uploadAvatar'])->name('profile.avatar');
    Route::post('/profile/password', [HomeController::class, 'changePassword'])->name('profile.password');
    Route::post('/profile/update-images', [HomeController::class, 'updateProfileImages'])->name('profile.update.images');

    Route::middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/online-store', [\App\Http\Controllers\OnlineStoreController::class, 'settings'])->name('online-store.settings');
        Route::get('/online-store/media', [\App\Http\Controllers\StorefrontMediaController::class, 'index'])->middleware('permission:inventory.products.edit')->name('online-store.media');
        Route::put('/online-store/media/{product}', [\App\Http\Controllers\StorefrontMediaController::class, 'update'])->whereNumber('product')->middleware('permission:inventory.products.edit')->name('online-store.media.update');
        Route::get('/online-store/media/{product}/{file}', [\App\Http\Controllers\StorefrontMediaController::class, 'preview'])->whereNumber('product')->where('file', '[A-Za-z0-9]+\.[a-z0-9]+')->middleware('permission:inventory.products.edit')->name('online-store.media.preview');
        Route::put('/online-store', [\App\Http\Controllers\OnlineStoreController::class, 'updateSettings'])->name('online-store.settings.update');
        Route::patch('/online-store/orders/{onlineStoreOrder}', [\App\Http\Controllers\OnlineStoreController::class, 'updateOrder'])->name('online-store.orders.update');
    });

    Route::prefix('bill-payments')->name('bill-payments.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\BillPaymentController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\BillPaymentController::class, 'store'])->name('store');
        Route::get('/catalog/categories', [\App\Http\Controllers\BillPaymentController::class, 'categories'])->name('categories');
        Route::get('/catalog/billers', [\App\Http\Controllers\BillPaymentController::class, 'billers'])->name('billers');
        Route::get('/catalog/items', [\App\Http\Controllers\BillPaymentController::class, 'items'])->name('items');
        Route::post('/validate-customer', [\App\Http\Controllers\BillPaymentController::class, 'validateCustomer'])->name('validate-customer');
        Route::post('/{billPayment}/refresh', [\App\Http\Controllers\BillPaymentController::class, 'refresh'])->name('refresh');
    });

    Route::middleware('plan.access:enterprise')->group(function () {
        Route::get('/developer-api', [\App\Http\Controllers\DeveloperApiTokenController::class, 'index'])->name('developer-api.index');
        Route::post('/developer-api/tokens', [\App\Http\Controllers\DeveloperApiTokenController::class, 'store'])->name('developer-api.tokens.store');
        Route::delete('/developer-api/tokens/{token}', [\App\Http\Controllers\DeveloperApiTokenController::class, 'destroy'])->name('developer-api.tokens.destroy');
    });

    // Account
    Route::get('/account-settings', [SettingController::class, 'accountSettings'])->name('account-settings');
    Route::post('/account-settings/update', [SettingController::class, 'updateAccountSettings'])->name('account-settings.update');
    Route::get('/delete-account-request', [HomeController::class, 'accountRequest'])->name('delete-account-request');
    Route::post('/delete-account-request/confirm', [HomeController::class, 'confirmAccountDelete'])->name('delete-account.confirm');
    Route::get('/permission', [HomeController::class, 'permission'])->name('permission');
    Route::get('/contact-messages', [HomeController::class, 'contactMessages'])->name('contact-messages');
    Route::delete('/contact-messages/{id}', [HomeController::class, 'deleteContactMessage'])->name('contact-messages.delete');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/header-summary', [NotificationController::class, 'summary'])->name('notifications.summary');
    Route::post('/notifications/mark-read/{id}', [NotificationController::class, 'markAsRead'])->name('notifications.mark-read');
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');

    // Activity Log
    Route::middleware('plan.access:enterprise')->group(function () {
        Route::get('/activity-log', [ActivityLogController::class, 'index'])->name('activity-log.index');
        Route::get('/activity-log/export', [ActivityLogController::class, 'export'])->name('activity-log.export');
    });

    // User Management
    Route::middleware(['plan.access:basic,professional,enterprise'])->group(function () {
        Route::resource('users', UserController::class);
        Route::post('/users/{id}/activate', [UserController::class, 'activate'])->name('users.activate');
        Route::post('/users/{id}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
        Route::get('/users/{id}/activity', [UserController::class, 'activityLog'])->name('users.activity');
        Route::get('/roles/permissions-json', [UserController::class, 'rolePermissionsJson'])->name('roles.permissions.json');
    });

    // Roles & Permissions (available to all subscribed plans)
    Route::middleware(['plan.access:basic,professional,enterprise', 'business.owner'])->controller(RoleController::class)->prefix('roles')->name('roles.')->group(function () {
        Route::get('/permission', 'index')->name('index');
        Route::post('/store', 'store')->name('store');
        Route::put('/update/{id}', 'update')->name('update');
        Route::delete('/delete/{id}', 'destroy')->name('destroy');
        Route::get('/permission/{id}', 'showPermissions')->name('permissions');
        Route::post('/permission/update', 'updatePermissions')->name('permissions.update');
        Route::delete('/delete-user', 'deleteUserRequest')->name('delete-user');
    });

    // Customers
    Route::resource('customers', CustomerController::class)->middleware('plan.access:basic,professional,enterprise');
    Route::get('/add-customer', [CustomerController::class, 'create'])->middleware('plan.access:basic,professional,enterprise')->name('customers.add');
    Route::get('/demo/workspace/plan/{plan}', [DemoCustomerWorkspaceController::class, 'switchWorkspacePlan'])->middleware('plan.access:basic,professional,enterprise')->name('demo.workspace.plan');
    Route::get('/customers/{id}/demo-preview', [DemoCustomerWorkspaceController::class, 'launch'])->middleware('plan.access:basic,professional,enterprise')->name('customers.demo-preview');
    Route::get('/demo/customer-preview/plan/{plan}', [DemoCustomerWorkspaceController::class, 'switchPlan'])->middleware('plan.access:basic,professional,enterprise')->name('demo.customer-preview.plan');
    Route::get('/demo/customer-preview/stop', [DemoCustomerWorkspaceController::class, 'stop'])->middleware('plan.access:basic,professional,enterprise')->name('demo.customer-preview.stop');
    Route::get('/customers/import/template', [CustomerController::class, 'downloadImportTemplate'])->middleware('plan.access:basic,professional,enterprise')->name('customers.import.template');
    Route::post('/customers/import', [CustomerController::class, 'import'])->middleware('plan.access:basic,professional,enterprise')->name('customers.import');
    Route::get('/customers/{id}/receive-payment', [CustomerController::class, 'receivePayment'])->middleware('plan.access:basic,professional,enterprise')->name('customers.receive-payment');
    Route::post('/customers/{id}/receive-payment', [CustomerController::class, 'storeReceivedPayment'])->middleware('plan.access:basic,professional,enterprise')->name('customers.store-receive-payment');
    Route::get('/customers/{id}/wallet/transactions', [CustomerController::class, 'walletTransactions'])->middleware('plan.access:basic,professional,enterprise')->name('customers.wallet.transactions');
    Route::get('/customers/{id}/wallet/deposit', [CustomerController::class, 'walletDepositForm'])->middleware('plan.access:basic,professional,enterprise')->name('customers.wallet.deposit.form');
    Route::post('/customers/{id}/wallet/deposit', [CustomerController::class, 'storeWalletDeposit'])->middleware('plan.access:basic,professional,enterprise')->name('customers.wallet.deposit');
    Route::post('/customers/{id}/wallet/refund', [CustomerController::class, 'refundWallet'])->middleware('plan.access:basic,professional,enterprise')->name('customers.wallet.refund');
    Route::post('/customers/{id}/wallet/apply-invoice', [CustomerController::class, 'applyWalletToInvoice'])->middleware('plan.access:basic,professional,enterprise')->name('customers.wallet.apply-invoice');
    Route::get('/customers/wallet/reconciliation', [CustomerController::class, 'walletReconciliation'])->middleware('plan.access:basic,professional,enterprise')->name('customers.wallet.reconciliation');
    Route::get('/active-customers', [CustomerController::class, 'activeView'])->middleware('plan.access:basic,professional,enterprise')->name('active-customers');
    Route::get('/deactive-customers', [CustomerController::class, 'deactiveView'])->middleware('plan.access:basic,professional,enterprise')->name('deactive-customers');
    Route::post('/customers/{id}/export', [CustomerController::class, 'export'])->middleware('plan.access:basic,professional,enterprise')->name('customers.export');
    Route::get('/api/customers', [CustomerController::class, 'apiIndex'])->middleware('plan.access:basic,professional,enterprise')->name('api.customers');

    Route::prefix('advance-payments')->name('advance-payments.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/customers', [AdvancePaymentController::class, 'customers'])->name('customers');
        Route::get('/suppliers', [AdvancePaymentController::class, 'suppliers'])
            ->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')
            ->name('suppliers');
    });

    // Vendors
    Route::controller(VendorController::class)->prefix('vendors')->name('vendors.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/', 'index')->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')->name('index');
        Route::get('/create', 'create')->middleware('permission:vendors.vendors.create')->name('create');
        Route::get('/import/template', 'downloadImportTemplate')->middleware('permission:vendors.vendors.create')->name('import.template');
        Route::post('/import', 'import')->middleware('permission:vendors.vendors.create')->name('import');
        Route::post('/', 'store')->middleware('permission:vendors.vendors.create')->name('store');
        Route::get('/{id}', 'show')->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')->name('show');
        Route::get('/{id}/edit', 'edit')->middleware('permission:vendors.vendors.edit')->name('edit');
        Route::put('/{id}', 'update')->middleware('permission:vendors.vendors.edit')->name('update');
        Route::delete('/{id}', 'destroy')->middleware('permission:vendors.vendors.delete')->name('destroy');
        Route::get('/{id}/transactions/create', 'createTransaction')->middleware('permission:vendors.vendors.edit')->name('transactions.create');
        Route::post('/{id}/transactions', 'storeTransaction')->middleware('permission:vendors.vendors.edit')->name('transactions.store');
        Route::put('/{id}/transactions/{transactionId}', 'updateTransaction')->middleware('permission:vendors.vendors.edit')->name('transactions.update');
        Route::delete('/{id}/transactions/{transactionId}', 'destroyTransaction')->middleware('permission:vendors.vendors.edit')->name('transactions.destroy');
        Route::post('/{id}/profile', 'updateLedgerProfile')->middleware('permission:vendors.vendors.edit')->name('profile.update');
        Route::get('/{id}/ledger', 'vendorLedger')->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')->name('ledger');
    });
    Route::get('/Customers/ledger/{id}', [VendorController::class, 'ledger'])->middleware(['plan.access:basic,professional,enterprise', 'permission:vendors.vendors.view_all,vendors.vendors.view_own'])->name('ledger');
    Route::get('/ledger', [VendorController::class, 'ledger_general'])->middleware(['plan.access:basic,professional,enterprise', 'permission:vendors.vendors.view_all,vendors.vendors.view_own'])->name('ledger.general');

    // Suppliers
    Route::controller(SupplierController::class)->prefix('suppliers')->name('suppliers.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/', 'index')->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')->name('index');
        Route::get('/create', 'create')->middleware('permission:vendors.vendors.create')->name('create');
        Route::get('/import/template', 'downloadImportTemplate')->middleware('permission:vendors.vendors.create')->name('import.template');
        Route::post('/import', 'import')->middleware('permission:vendors.vendors.create')->name('import');
        Route::post('/', 'store')->middleware('permission:vendors.vendors.create')->name('store');
        Route::get('/{id}/pay', 'pay')->middleware('permission:vendors.vendors.edit')->name('pay');
        Route::post('/{id}/pay', 'storePayment')->middleware('permission:vendors.vendors.edit')->name('store-payment');
        Route::get('/{id}/statement', 'statement')->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')->name('statement');
        Route::get('/{id}', 'show')->middleware('permission:vendors.vendors.view_all,vendors.vendors.view_own')->name('show');
        Route::get('/{id}/edit', 'edit')->middleware('permission:vendors.vendors.edit')->name('edit');
        Route::put('/{id}', 'update')->middleware('permission:vendors.vendors.edit')->name('update');
        Route::delete('/{id}', 'destroy')->middleware('permission:vendors.vendors.delete')->name('destroy');
    });

    // Products
    Route::controller(ProductController::class)->group(function () {
        Route::get('/product-list', 'index')->name('product-list');
        Route::get('/inventory', 'inventory')->name('inventory.Products');
        Route::get('/add-products', 'create')->name('add-products');
        Route::patch('/products/fashion-settings', 'updateFashionSettings')->name('inventory.Products.fashion-settings');
        Route::post('/products/store', 'store')->name('inventory.Products.store');
        Route::post('/products/import', 'import')->name('inventory.Products.import');
        Route::post('/products/import/undo', 'undoLastImport')->name('inventory.Products.import.undo');
        Route::get('/products/import/template', 'downloadImportTemplate')->name('inventory.Products.import.template');
        Route::get('/products/export/{format?}', 'exportStock')->name('inventory.Products.export');
        Route::get('/edit-products/{id}', 'edit')->name('inventory.Products.edit');
        Route::put('/products/update/{id}', 'update')->name('inventory.Products.update');
        Route::post('/products/bulk-update', 'bulkUpdate')->name('inventory.Products.bulk-update');
        Route::delete('/products/delete-selected', 'bulkDestroy')->name('inventory.Products.bulk-destroy');
        Route::delete('/products/delete/{id}', 'destroy')->name('inventory.Products.destroy');
        Route::get('/inventory-history/{id}', 'inventory_history')->name('inventory.history');
        Route::post('/inventory-history/update', 'update_history')->name('inventory.history.update');
        Route::post('/inventory-history/delete', 'delete_history')->name('inventory.history.delete');
        Route::delete('/inventory-history/{historyId}/opening-stock', 'destroyUntouchedOpeningStock')->middleware('permission:inventory.stock.edit')->name('inventory.opening-stock.destroy');
        Route::post('/inventory/adjust', 'adjust_stock')->name('inventory.adjust');
        Route::get('/inventory-damages', 'damageReport')->name('inventory.damages');
        Route::get('/inventory-damages/export/{format}', 'exportDamageReport')
            ->whereIn('format', ['pdf', 'xlsx'])
            ->name('inventory.damages.export');
        Route::post('/inventory/damage', 'storeDamageStock')->name('inventory.damage.store');
        Route::post('/inventory/transfer', 'transferStock')->name('inventory.transfer');
        Route::get('/inventory/transfer-products/search', 'searchTransferProducts')->name('inventory.transfer-products.search');
        Route::get('/inventory/transfers/create', 'createTransferDocument')->name('inventory.transfer.create');
        Route::post('/inventory/transfers', 'storeTransferDocument')->name('inventory.transfer.store');
        Route::get('/inventory/transfers/export', 'exportTransferDocuments')->name('inventory.transfer.export');
        Route::post('/inventory/transfers/items/{id}/return', 'returnTransferItem')->name('inventory.transfer-item.return');
        Route::get('/inventory/transfers/{id}', 'showTransferDocument')->name('inventory.transfer.show');
        Route::delete('/inventory/transfers/{id}', 'deleteTransferDocument')->name('inventory.transfer.destroy');
        Route::delete('/inventory/branch-products/{id}', 'removeFromBranch')->name('inventory.branch-products.remove');
        Route::get('/inventory-transfer-audit', 'transferAudit')->name('inventory.transfer-audit');
        Route::delete('/inventory-transfer-audit/{id}', 'deleteTransferAudit')->name('inventory.transfer-audit.destroy');
        Route::get('/units', 'units')->name('units');
        Route::post('/units/store', 'storeUnit')->name('units.store');
        Route::put('/units/{id}', 'updateUnit')->name('units.update');
        Route::patch('/units/{id}/toggle', 'toggleUnit')->name('units.toggle');
        Route::delete('/units/{id}', 'destroyUnit')->name('units.destroy');
        Route::get('/api/products', 'apiIndex')->name('api.products');
        Route::get('/api/products/search', 'search')->name('api.products.search');
    });

    // Categories
    Route::resource('categories', CategoryController::class);
    Route::post('/categories/{category}/clear-products', [CategoryController::class, 'clearProducts'])->name('categories.clear-products');
    Route::get('/inventory/products/category', [CategoryController::class, 'index'])->name('inventory.categories');
    Route::post('/inventory/products/category', [CategoryController::class, 'store'])->name('inventory.categories.store');

    // Product Sales
    Route::post('/products/{product}/sales', [ProductSaleController::class, 'store'])->name('product_sales.store');
    Route::get('/products/{product}/sales', [ProductSaleController::class, 'index'])->name('product_sales.index');
    Route::delete('/products/{product}/sales/{sale}', [ProductSaleController::class, 'destroy'])->name('product_sales.destroy');

    // Sales
    Route::controller(SaleController::class)->prefix('sales')->name('sales.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/create', [InvoiceController::class, 'create'])->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/chart-data', 'getChartData')->name('chart-data');
        Route::get('/return-to-pos', 'returnToPos')->name('returnToPos');
        Route::get('/reports', 'report')->middleware('plan.access:basic,professional,enterprise')->name('reports');
        Route::get('/invoice/{id}', 'showInvoice')->name('invoice.show');
        Route::get('/invoice/{id}/print', 'printInvoice')->name('invoice.print');
        Route::get('/invoice/{id}/receipt.pdf', 'receiptPdf')->name('invoice.receipt-pdf');
        Route::controller(\App\Http\Controllers\DeletedInvoiceController::class)->prefix('deleted-invoices')->name('deleted-invoices.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{id}', 'show')->whereNumber('id')->name('show');
            Route::post('/{id}/restore', 'restore')->whereNumber('id')->name('restore');
        });
        Route::get('/{id}/pdf', 'downloadPDF')->name('pdf');
        Route::get('/{sale}/edit', 'edit')->middleware('permission:sales.sales.edit')->name('edit');
        Route::put('/{sale}', 'update')->middleware('permission:sales.invoices.edit')->name('update');
        Route::delete('/{id}', 'destroy')->middleware('permission:sales.invoices.delete')->name('destroy');
        Route::get('/{id}', 'showSale')->name('show');
    });
    Route::get('/pos', [SaleController::class, 'showPos'])->name('sales.showPos');
    Route::controller(SaleController::class)->prefix('pos/suspense')->name('pos.suspense.')->group(function () {
        Route::get('/', 'listPosSuspendedSales')->name('index');
        Route::post('/', 'storePosSuspendedSale')->name('store');
        Route::post('/{id}/claim', 'claimPosSuspendedSale')->whereNumber('id')->name('claim');
        Route::post('/{id}/touch', 'touchPosSuspendedSale')->whereNumber('id')->name('touch');
        Route::post('/{id}/release', 'releasePosSuspendedSale')->whereNumber('id')->name('release');
        Route::delete('/{id}', 'destroyPosSuspendedSale')->whereNumber('id')->name('destroy');
    });
    Route::get('/pos/credit-approvals', [\App\Http\Controllers\PosCreditApprovalController::class, 'index'])->name('pos.credit-approvals.index');
    Route::post('/pos/credit-approvals/{id}', [\App\Http\Controllers\PosCreditApprovalController::class, 'review'])->whereNumber('id')->name('pos.credit-approvals.review');
    Route::post('/pos/price-edit-setting', [SaleController::class, 'updatePosPriceEditSetting'])->name('pos.price-edit-setting');
    Route::get('/pos/reports', [SaleController::class, 'report'])->middleware('plan.access:basic,professional,enterprise')->name('pos.reports');
    Route::get('/pos/sales', [SaleController::class, 'posSales'])->name('pos.sales');
    Route::get('/pos/return', [SaleController::class, 'showPosReturn'])->name('pos.return.show');
    Route::post('/pos/return', [SaleController::class, 'storePosReturn'])->name('pos.return.store');
    Route::get('/sales/items/{item}/delete', [SaleItemController::class, 'destroy'])->name('sales.items.delete');

    // Invoices
    Route::controller(InvoiceController::class)->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/invoices', 'invoices')->name('invoices');
        Route::get('/invoices-list', 'index')->name('invoices.index');
        Route::get('/add-invoice', 'add_invoice')->name('add-invoice');
        Route::get('/edit-invoice/{id}', 'edit_invoice')->name('invoices.edit');
        Route::post('/invoices/store', 'store')->name('invoices.store');
        Route::put('/invoices/update/{id}', 'update')->name('invoices.update');
        Route::delete('/invoices/delete/{id}', 'destroy')->name('invoices.destroy');
        Route::get('/invoice-details/{id}', 'invoice_details')->name('invoice-details');
        Route::get('/invoice-details/{id}/print', 'invoice_details_print')->name('invoice-details.print');
        Route::get('/invoice-details-admin/{id}', 'invoice_details_admin')->name('invoice-details-admin');
        Route::get('/invoice-details-admin/{id}/print', 'invoice_details_admin_print')->name('invoice-details-admin.print');
        Route::get('/invoices-paid', 'invoices_paid')->name('invoices-paid');
        Route::get('/invoices-unpaid', 'invoices_unpaid')->name('invoices-unpaid');
        Route::get('/invoices-cancelled', 'invoices_cancelled')->name('invoices-cancelled');
        Route::get('/invoices-draft', 'invoices_draft')->name('invoices-draft');
        Route::get('/invoices-overdue', 'invoices_overdue')->name('invoices-overdue');
        Route::get('/invoices-refunded', 'invoices_refunded')->name('invoices-refunded');
        Route::get('/signature-list', 'signature_list')->name('signature.list');
        Route::post('/signature-store', 'signature_store')->name('signature.store');
        Route::get('/signature-invoice/{id?}', 'signature_invoice')->name('signature.invoice');
        Route::get('/signature-preview-invoice', 'signature_preview_invoice')->name('signature.preview');
        Route::get('/cashreceipt-4', 'cashreceipt_4')->name('cashreceipt-4');
        Route::get('/mail-pay-invoice', 'mail_pay_invoice')->name('mail-pay-invoice');
        Route::get('/pay-online', 'pay_online')->name('pay-online');
        Route::post('/invoices/{id}/pay', 'processPayment')->name('invoices.pay');
        Route::post('/invoices/{id}/status', 'updateStatus')->name('invoices.update-status');
    });

    // Recurring Invoices – full engine
    Route::prefix('recurring-invoices')->name('sales.recurring-invoices.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/',                                    [RecurringInvoiceController::class, 'index'])->name('index');
        Route::get('/create',                              [RecurringInvoiceController::class, 'create'])->name('create');
        Route::post('/',                                   [RecurringInvoiceController::class, 'store'])->name('store');
        Route::get('/{recurringInvoice}',                  [RecurringInvoiceController::class, 'show'])->name('show');
        Route::get('/{recurringInvoice}/edit',             [RecurringInvoiceController::class, 'edit'])->name('edit');
        Route::put('/{recurringInvoice}',                  [RecurringInvoiceController::class, 'update'])->name('update');
        Route::post('/{recurringInvoice}/run',             [RecurringInvoiceController::class, 'run'])->name('run');
        Route::post('/{recurringInvoice}/pause',           [RecurringInvoiceController::class, 'pause'])->name('pause');
        Route::post('/{recurringInvoice}/resume',          [RecurringInvoiceController::class, 'resume'])->name('resume');
        Route::post('/{recurringInvoice}/cancel',          [RecurringInvoiceController::class, 'cancel'])->name('cancel');
        Route::post('/{recurringInvoice}/archive',         [RecurringInvoiceController::class, 'archive'])->name('archive');
        Route::post('/{recurringInvoice}/clone',           [RecurringInvoiceController::class, 'cloneTemplate'])->name('clone');
        Route::post('/from-sale/{sale}',                   [RecurringInvoiceController::class, 'fromSale'])->name('from-sale');
    });
    // Legacy misspelled redirect (keep old URL working without showing all invoices)
    Route::get('/clone-invoice/{id}', [SalesInvoiceController::class, 'clone'])->middleware('plan.access:basic,professional,enterprise')->name('sales.clone');
    Route::get('/send-invoice/{id}', [SalesInvoiceController::class, 'send'])->middleware('plan.access:basic,professional,enterprise')->name('sales.send');
    Route::get('/recuring-invoices', fn() => redirect()->route('sales.recurring-invoices.index'))->middleware('plan.access:basic,professional,enterprise')->name('recuring-invoices');
    Route::view('/invoice-one-a', 'Sales.Invoices.invoice-one-a')->name('invoice-one-a');
    Route::view('/invoice-two', 'Sales.Invoices.invoice-two')->name('invoice-two');
    Route::view('/invoice-three', 'Sales.Invoices.invoice-three')->name('invoice-three');
    Route::view('/invoice-four-a', 'Sales.Invoices.invoice-four-a')->name('invoice-four-a');
    Route::view('/invoice-five', 'Sales.Invoices.invoice-five')->name('invoice-five');

    // Finance operations
    Route::prefix('finance')->name('finance.')->group(function () {
        Route::middleware('plan.access:professional,enterprise')->group(function () {
            Route::get('/recurring-transactions', [RecurringTransactionController::class, 'index'])->name('recurring.index');
            Route::post('/recurring-transactions', [RecurringTransactionController::class, 'store'])->name('recurring.store');
            Route::post('/recurring-transactions/{recurringTransaction}/run', [RecurringTransactionController::class, 'run'])->name('recurring.run');
            Route::post('/recurring-transactions/{recurringTransaction}/toggle', [RecurringTransactionController::class, 'toggleStatus'])->name('recurring.toggle');
            Route::post('/recurring-transactions/from-expense/{expense}', [RecurringTransactionController::class, 'createFromExpense'])->name('recurring.from-expense');
            Route::post('/recurring-transactions/from-purchase/{purchase}', [RecurringTransactionController::class, 'createFromPurchase'])->name('recurring.from-purchase');

            Route::get('/approvals', [FinanceApprovalController::class, 'index'])->name('approvals.index');
            Route::post('/approvals/from-expense/{expense}', [FinanceApprovalController::class, 'submitExpense'])->name('approvals.from-expense');
            Route::post('/approvals/from-purchase/{purchase}', [FinanceApprovalController::class, 'submitPurchase'])->name('approvals.from-purchase');
            Route::post('/approvals/from-payment/{payment}', [FinanceApprovalController::class, 'submitPayment'])->name('approvals.from-payment');
            Route::post('/approvals/{financeApproval}/approve', [FinanceApprovalController::class, 'approve'])->name('approvals.approve');
            Route::post('/approvals/{financeApproval}/reject', [FinanceApprovalController::class, 'reject'])->name('approvals.reject');

            Route::get('/expense-claims', [\App\Http\Controllers\ExpenseClaimController::class, 'index'])->name('expense-claims.index');
            Route::post('/expense-claims', [\App\Http\Controllers\ExpenseClaimController::class, 'store'])->name('expense-claims.store');
            Route::post('/expense-claims/{expenseClaim}/approve', [\App\Http\Controllers\ExpenseClaimController::class, 'approve'])->name('expense-claims.approve');
            Route::post('/expense-claims/{expenseClaim}/reject', [\App\Http\Controllers\ExpenseClaimController::class, 'reject'])->name('expense-claims.reject');
            Route::post('/expense-claims/{expenseClaim}/reimburse', [\App\Http\Controllers\ExpenseClaimController::class, 'reimburse'])->name('expense-claims.reimburse');
            Route::get('/collections', [\App\Http\Controllers\CollectionsHubController::class, 'index'])->name('collections.index');
            Route::get('/follow-ups', [\App\Http\Controllers\CollectionFollowUpController::class, 'index'])->name('follow-ups.index');
            Route::post('/follow-ups', [\App\Http\Controllers\CollectionFollowUpController::class, 'store'])->name('follow-ups.store');
            Route::post('/follow-ups/{collectionFollowUp}/complete', [\App\Http\Controllers\CollectionFollowUpController::class, 'complete'])->name('follow-ups.complete');
        });

        Route::middleware('plan.access:enterprise')->group(function () {
            Route::get('/fixed-assets', [FixedAssetController::class, 'index'])->name('fixed-assets.index');
            Route::post('/fixed-assets', [FixedAssetController::class, 'store'])->name('fixed-assets.store');
            Route::post('/fixed-assets/depreciate-due', [FixedAssetController::class, 'depreciateDue'])->name('fixed-assets.depreciate-due');
            Route::post('/fixed-assets/{fixedAsset}/depreciate', [FixedAssetController::class, 'depreciate'])->name('fixed-assets.depreciate');
            Route::get('/budgets', [BudgetController::class, 'index'])->name('budgets.index');
            Route::post('/budgets', [BudgetController::class, 'store'])->name('budgets.store');
            Route::post('/budgets/{budget}/toggle', [BudgetController::class, 'toggleStatus'])->name('budgets.toggle');
        });
    });

    // Estimates
    Route::get('estimates/{estimate}/convert-invoice', [EstimateController::class, 'convertToInvoice'])->middleware('plan.access:basic,professional,enterprise')->name('estimates.convert-invoice');
    Route::get('estimates/{estimate}/convert-cash-sale', [EstimateController::class, 'convertToCashSale'])->middleware('plan.access:basic,professional,enterprise')->name('estimates.convert-cash-sale');
    Route::resource('estimates', EstimateController::class)->middleware('plan.access:basic,professional,enterprise');
    Route::get('/api/estimates', [EstimateController::class, 'getEstimates'])->name('api.estimates');
    Route::controller(HomeController::class)->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/quotations', 'quotations')->name('quotations');
        Route::get('/add-quotations', 'add_quotations')->name('add-quotations');
        Route::get('/quotations/{id}/view', 'showQuotation')->name('quotations.show');
        Route::post('/quotations/{id}/mark-sent', 'markQuotationSent')->name('quotations.mark-sent');
        Route::post('/quotations/{id}/send', 'sendQuotation')->name('quotations.send');
        Route::get('/quotations/{id}/download', 'downloadQuotation')->name('quotations.download');
        Route::get('/quotations/{id}/convert-invoice', 'convertQuotationToInvoice')->name('quotations.convert-invoice');
        Route::get('/quotations/{id}/convert-cash-sale', 'convertQuotationToCashSale')->name('quotations.convert-cash-sale');
        Route::get('/quotations/{id}/clone-invoice', 'cloneQuotationAsInvoice')->name('quotations.clone-invoice');
        Route::get('/edit-quotations/{id?}', 'edit_quotations')->name('edit-quotations');
        Route::post('/quotations', 'storeQuotation')->name('quotations.store');
        Route::put('/quotations/{id}', 'updateQuotation')->name('quotations.update');
        Route::delete('/quotations/{id}', 'destroyQuotation')->name('quotations.destroy');
        Route::get('/delivery-challans', 'delivery_challans')->name('delivery-challans');
        Route::get('/add-delivery-challans', 'add_delivery_challans')->name('add-delivery-challans');
        Route::get('/edit-delivery-challans', 'edit_delivery_challans')->name('edit-delivery-challans');
    });

    // Purchases
    Route::get('/purchases', [PurchaseController::class, 'index'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view'])
        ->name('purchases.index');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.create'])
        ->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.create'])
        ->name('purchases.store');
    Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view'])
        ->name('purchases.show');
    Route::get('/purchases/{purchase}/edit', [PurchaseController::class, 'edit'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.edit'])
        ->name('purchases.edit');
    Route::match(['put', 'patch'], '/purchases/{purchase}', [PurchaseController::class, 'update'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.edit'])
        ->name('purchases.update');
    Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy'])
        ->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.delete'])
        ->name('purchases.destroy');
    Route::get('/purchase-add', function (\Illuminate\Http\Request $request) {
        $params = array_filter([
            'product_id' => $request->query('product_id'),
            'quantity' => $request->query('quantity', $request->query('qty')),
        ], fn ($value) => filled($value));

        return redirect()->route('purchases.create', $params);
    })->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.create'])->name('purchase-add.legacy');
    Route::post('/purchases/{id}/mark-paid', [PurchaseController::class, 'markPaid'])->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.add_payment'])->name('purchases.mark-paid');
    Route::post('/purchases/{id}/payments', [PurchaseController::class, 'recordPayment'])->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.add_payment'])->name('purchases.record-payment');
    Route::delete('/purchases/{purchaseId}/payments/{paymentId}', [PurchaseController::class, 'destroyPayment'])->middleware(['plan.access:basic,professional,enterprise', 'permission:purchases.purchases.delete_payment'])->name('purchases.destroy-payment');
    Route::controller(PurchaseController::class)->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/add-purchase-return', 'createReturn')->middleware('permission:purchases.purchases.create')->name('add-purchase-return');
        Route::get('/purchase-returns/create', 'createReturn')->middleware('permission:purchases.purchases.create')->name('purchase-returns.create');
        Route::post('/purchase-returns/store', 'storeReturn')->middleware('permission:purchases.purchases.create')->name('purchase-returns.store');
        Route::get('/edit-purchase-return/{id}', 'editReturn')->middleware('permission:purchases.purchases.edit')->name('edit-purchase-return');
        Route::get('/get-purchase-items/{id}', 'getPurchaseItems')->middleware('permission:purchases.purchases.create,purchases.purchases.edit')->name('get-purchase-items');
        Route::get('/debit-notes', 'debitNotes')->middleware('permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view')->name('debit-notes');
        Route::get('/purchase-orders', 'purchaseOrders')->middleware('permission:purchase_orders.purchase_orders.view')->name('purchase-orders');
        Route::get('/add-purchases-order', 'createOrder')->middleware('permission:purchase_orders.purchase_orders.create')->name('add-purchases-order');
        Route::post('/purchase-orders/store', 'storeOrder')->middleware('permission:purchase_orders.purchase_orders.create')->name('purchase-orders.store');
        Route::get('/edit-purchases-order/{id}', 'editOrder')->middleware('permission:purchase_orders.purchase_orders.edit')->name('edit-purchases-order');
        Route::put('/purchase-orders/{id}', 'updateOrder')->middleware('permission:purchase_orders.purchase_orders.edit')->name('purchase-orders.update');
        Route::delete('/purchase-orders/{id}', 'destroyOrder')->middleware('permission:purchase_orders.purchase_orders.delete')->name('purchase-orders.destroy');
        Route::get('/purchase-details/{id}', 'show')->middleware('permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view')->name('purchase-details');
        Route::get('/purchases/{id}/pdf', 'downloadPDF')->middleware('permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view')->name('purchases.pdf');
        Route::get('/purchases/{id}/excel', 'exportExcel')->middleware('permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view')->name('purchases.excel');
        Route::get('/purchase-transaction', 'purchase_transaction')->middleware('permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view')->name('purchase-transaction');
        Route::get('/purchase-report', 'purchaseReport')->middleware('permission:purchases.purchases.view_all,purchases.purchases.view_own,purchases.purchases.view')->name('purchase-report');
    });
    Route::get('/admin/purchase-orders', [PurchaseOrderViewController::class, 'showOrdersTable'])
        ->middleware('permission:purchase_orders.purchase_orders.view')
        ->name('admin.purchase.orders');

    // Expenses
    Route::get('/expenses/import-template', [ExpenseController::class, 'downloadImportTemplate'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.import-template');
    Route::post('/expenses/import', [ExpenseController::class, 'import'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.import');
    Route::resource('expenses', ExpenseController::class)->middleware('plan.access:basic,professional,enterprise');
    Route::post('/expenses/{id}/mark-paid', [ExpenseController::class, 'markPaid'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.mark-paid');
    Route::get('/expenses/download/{filename}', [ExpenseController::class, 'download'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.download');
    Route::post('/expenses/quick-add-bank', [ExpenseController::class, 'quickAddBank'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.quick-add-bank');
    Route::post('/expenses/quick-add-category', [ExpenseController::class, 'quickAddCategory'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.quick-add-category');
    Route::post('/expenses/quick-add-supplier', [ExpenseController::class, 'quickAddSupplier'])->middleware('plan.access:basic,professional,enterprise')->name('expenses.quick-add-supplier');

    // Payments
    Route::resource('payments', PaymentController::class)->middleware('plan.access:basic,professional,enterprise');
    Route::controller(PaymentController::class)->prefix('payments')->name('payments.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/download/{filename}', 'download')->name('download');
        Route::get('/statistics', 'statistics')->name('statistics');
        Route::get('/sale/{saleId}', 'getBySale')->name('by-sale');
        Route::get('/{payment}/receipt', 'receipt')->name('receipt');
    });
	    Route::post('/payments/bulk-update', [ReportController::class, 'bulkUpdate'])->middleware('plan.access:basic,professional,enterprise')->name('payments.bulk-update');
	    Route::delete('/payments/{id}', [ReportController::class, 'destroy'])->middleware('plan.access:basic,professional,enterprise')->name('payments.report-destroy');
	    Route::get('/get-invoice-items/{id}', [ReportController::class, 'get_invoice_items'])->middleware('plan.access:basic,professional,enterprise')->name('get-invoice-items');

    // Core P&L is available to every subscription tier; keep it outside the
    // broader report group so Starter users can access it without opening
    // other report routes.
    Route::get('/reports/profit-loss-list', [ReportController::class, 'profit_loss_list'])
        ->middleware('plan.access:starter,basic,professional,enterprise')
        ->name('reports.profit-loss');

    Route::prefix('reports')->name('reports.')->middleware([
        'plan.access:basic,professional,enterprise',
    ])->group(function () {
        Route::get('/outstanding-purchase-orders', \App\Http\Controllers\PurchaseOrderReportController::class)
            ->defaults('report', 'outstanding')->name('outstanding-purchase-orders');
        Route::get('/received-purchase-orders-by-vendor', \App\Http\Controllers\PurchaseOrderReportController::class)
            ->defaults('report', 'received')->name('received-purchase-orders-by-vendor');
    });

    // Reports
    Route::controller(ReportController::class)->prefix('reports')->name('reports.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/expense-report', 'expense_report')->middleware('plan.access:basic,professional,enterprise')->name('expense');
        Route::get('/income-report', 'income_report')->middleware('plan.access:basic,professional,enterprise')->name('income');
        Route::get('/payment-report', 'payment_report')->middleware('plan.access:basic,professional,enterprise')->name('payment');
        Route::get('/purchase-report', 'purchase_report')->middleware('plan.access:basic,professional,enterprise')->name('purchase');
        Route::get('/sales-report', 'sales_report')->middleware('plan.access:basic,professional,enterprise')->name('sales');
        Route::get('/stock-report', 'stock_report')->name('stock');
        Route::get('/stock-movements/{format?}', 'stockMovementReport')
            ->whereIn('format', ['csv'])
            ->name('stock-movements');
        Route::get('/low-stock-report', 'low_stock_report')->middleware('plan.access:basic,professional,enterprise')->name('low-stock');
        Route::get('/accounts-receivable', 'accountsReceivable')->middleware('plan.access:basic,professional,enterprise')->name('accounts-receivable');
        Route::get('/customer-statement/{id}', 'customerStatement')->middleware('plan.access:basic,professional,enterprise')->name('customer-statement');
        Route::get('/quotation-report', 'quotation_report')->middleware('plan.access:basic,professional,enterprise')->name('quotation');
        Route::get('/tax-purchase', 'tax_purchase')
            ->middleware('plan.access:enterprise')
            ->name('tax-purchase');
        Route::get('/tax-sales', 'tax_sales')
            ->middleware('plan.access:enterprise')
            ->name('tax-sales');
        Route::get('/sales-return-report', 'credit_notes')->middleware('plan.access:basic,professional,enterprise')->name('sales-return');
        Route::get('/create-sales-return', 'create_credit_note')->middleware('plan.access:basic,professional,enterprise')->name('create-sales-return');
        Route::post('/sales-return/store', 'store_credit_note')->middleware('plan.access:basic,professional,enterprise')->name('credit-notes-store');
        Route::get('/purchase-return-report', 'purchase_return_report')->middleware('plan.access:basic,professional,enterprise')->name('purchase-return');
        Route::get('/expiry-report', 'expiry_report')->middleware('plan.access:basic,professional,enterprise')->name('expiry-report');
        Route::post('/email-report', 'email_report')->middleware('plan.access:basic,professional,enterprise')->name('email-report');
        Route::post('/email-low-stock', 'email_low_stock_report')->middleware('plan.access:basic,professional,enterprise')->name('email-low-stock');
        Route::get('/payment-summary', 'paymentSummary')->middleware('plan.access:basic,professional,enterprise')->name('payment-summary');

        // Sub-report family — P&L
        Route::get('/profit-loss-comparison', 'profitLossComparison')->middleware('plan.access:pro,enterprise')->name('profit-loss-comparison');
        Route::get('/profit-loss-by-month', 'profitLossByMonth')->middleware('plan.access:pro,enterprise')->name('profit-loss-by-month');
        Route::get('/profit-loss-detail', 'profitLossDetail')->middleware('plan.access:pro,enterprise')->name('profit-loss-detail');

        // Sub-report family — Who Owes You / AR
        Route::get('/ar-ageing-detail', 'accountsReceivableAgeingDetail')->middleware('plan.access:basic,professional,enterprise')->name('ar-ageing-detail');
        Route::get('/open-invoices', 'openInvoicesReport')->middleware('plan.access:basic,professional,enterprise')->name('open-invoices');

        // Sub-report family — Sales
        Route::get('/sales-by-customer', 'salesByCustomer')->middleware('plan.access:basic,professional,enterprise')->name('sales-by-customer');
        Route::get('/sales-by-product', 'salesByProduct')->middleware('plan.access:basic,professional,enterprise')->name('sales-by-product');
        Route::get('/sales-by-product/{product}/trace', 'salesByProductTrace')->whereNumber('product')->middleware('plan.access:basic,professional,enterprise')->name('sales-by-product.trace');
        Route::get('/sales-summary', 'salesSummary')->middleware('plan.access:basic,professional,enterprise')->name('sales-summary');

        // Sub-report family — Purchases
        Route::get('/purchase-by-supplier', 'purchaseBySupplier')->middleware('plan.access:basic,professional,enterprise')->name('purchase-by-supplier');
        Route::get('/purchase-summary', 'purchaseSummary')->middleware('plan.access:basic,professional,enterprise')->name('purchase-summary');

        // Sub-report family — Expenses
        Route::get('/expense-by-category', 'expenseByCategory')->middleware('plan.access:basic,professional,enterprise')->name('expense-by-category');
        Route::get('/expense-trend', 'expenseTrend')->middleware('plan.access:basic,professional,enterprise')->name('expense-trend');

        // Sub-report family — Stock
        Route::get('/stock-valuation', 'stockValuation')->middleware('plan.access:basic,professional,enterprise')->name('stock-valuation');
        Route::get('/expected-stock-profit', 'expectedStockProfit')->middleware('plan.access:basic,professional,enterprise')->name('expected-stock-profit');
        Route::get('/stock-by-category', 'stockByCategory')->middleware('plan.access:basic,professional,enterprise')->name('stock-by-category');

        // Sub-report family — Tax
        Route::get('/tax-summary', 'taxSummary')->middleware('plan.access:enterprise')->name('tax-summary');

        Route::prefix('payments')->name('payments.')->group(function () {
            Route::post('/bulk-update', 'bulkUpdate')->name('bulk-update');
            Route::get('/{id}', 'show')->name('show');
            Route::put('/{id}', 'update')->name('update');
            Route::delete('/{id}', 'destroy')->name('destroy');
        });
    });

    // Financial Reports
    Route::get('/cash-flow', [CashFlowController::class, 'cashFlow'])->middleware('plan.access:basic,pro,enterprise')->name('reports.cash-flow');
    Route::get('/cash-flow/export', [CashFlowController::class, 'exportCashFlow'])->middleware('plan.access:basic,pro,enterprise')->name('reports.cash-flow.export');
    Route::get('/balance-sheet', [BalanceSheetController::class, 'index'])->middleware('plan.access:pro,enterprise')->name('balance-sheet');
    Route::get('/balance-sheet/export', [BalanceSheetController::class, 'export'])->middleware('plan.access:pro,enterprise')->name('balance-sheet.export');
    Route::get('/balance-sheet-summary', [BalanceSheetController::class, 'summary'])->middleware('plan.access:pro,enterprise')->name('balance-sheet-summary');
    Route::get('/balance-sheet-comparison', [BalanceSheetController::class, 'comparison'])->middleware('plan.access:pro,enterprise')->name('balance-sheet-comparison');
    Route::get('/trial-balance', [TrialBalanceController::class, 'index'])->middleware('plan.access:pro,enterprise')->name('trial-balance');
    Route::get('/trial-balance/export', [TrialBalanceController::class, 'export'])->middleware('plan.access:pro,enterprise')->name('trial-balance.export');
    Route::get('/reports/chart-of-accounts', [ReportController::class, 'chartOfAccountsReport'])->middleware('plan.access:pro,enterprise')->name('reports.chart-of-accounts');
    Route::get('/general-ledger', [GeneralLedgerController::class, 'index'])
        ->middleware('plan.access:pro,enterprise')
        ->name('general-ledger');
    Route::post('/general-ledger/{entryId}/reverse', [GeneralLedgerController::class, 'reverse'])
        ->whereNumber('entryId')
        ->middleware(['plan.access:pro,enterprise', 'throttle:6,1,ledger-reversal'])
        ->name('general-ledger.reverse');
    Route::post('/general-ledger/{entryId}/delete', [GeneralLedgerController::class, 'deletePosting'])
        ->whereNumber('entryId')
        ->middleware(['plan.access:pro,enterprise', 'throttle:6,1,ledger-delete'])
        ->name('general-ledger.delete');
    Route::post('/reports/ledger-corrections/{proposal}/approve', [\App\Http\Controllers\LedgerCorrectionController::class, 'approve'])
        ->whereNumber('proposal')
        ->name('reports.ledger-corrections.approve');
    Route::post('/reports/ledger-corrections/{proposal}/reject', [\App\Http\Controllers\LedgerCorrectionController::class, 'reject'])
        ->whereNumber('proposal')
        ->name('reports.ledger-corrections.reject');
    Route::post('/reports/ledger-corrections/{proposal}/reverse', [\App\Http\Controllers\LedgerCorrectionController::class, 'reverse'])
        ->whereNumber('proposal')
        ->name('reports.ledger-corrections.reverse');

    // Compliance & Global Tax
    Route::prefix('compliance')->name('compliance.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/tax-center', [TaxCenterController::class, 'index'])->name('tax-center.index');
        Route::post('/tax-center/bootstrap-defaults', [TaxCenterController::class, 'bootstrapDefaults'])->name('tax-center.bootstrap');
        Route::post('/tax-center/jurisdictions', [TaxCenterController::class, 'storeJurisdiction'])->name('tax-center.jurisdictions.store');
        Route::put('/tax-center/jurisdictions/{id}', [TaxCenterController::class, 'updateJurisdiction'])->name('tax-center.jurisdictions.update');
        Route::delete('/tax-center/jurisdictions/{id}', [TaxCenterController::class, 'destroyJurisdiction'])->name('tax-center.jurisdictions.destroy');
        Route::post('/tax-center/codes', [TaxCenterController::class, 'storeTaxCode'])->name('tax-center.codes.store');
        Route::put('/tax-center/codes/{id}', [TaxCenterController::class, 'updateTaxCode'])->name('tax-center.codes.update');
        Route::delete('/tax-center/codes/{id}', [TaxCenterController::class, 'destroyTaxCode'])->name('tax-center.codes.destroy');
        Route::post('/tax-center/withholding-rules', [TaxCenterController::class, 'storeWithholdingRule'])->name('tax-center.withholding.store');
        Route::put('/tax-center/withholding-rules/{id}', [TaxCenterController::class, 'updateWithholdingRule'])->name('tax-center.withholding.update');
        Route::delete('/tax-center/withholding-rules/{id}', [TaxCenterController::class, 'destroyWithholdingRule'])->name('tax-center.withholding.destroy');
        Route::post('/tax-center/authority-connection', [TaxAuthorityConnectionController::class, 'store'])->name('tax-center.authority-connection.store');

        Route::get('/tax-filings', [TaxFilingController::class, 'index'])->middleware('permission:tax.filings.view')->name('tax-filings.index');
        Route::get('/tax-filings/create', [TaxFilingController::class, 'create'])->middleware('permission:tax.filings.create')->name('tax-filings.create');
        Route::post('/tax-filings', [TaxFilingController::class, 'store'])->middleware('permission:tax.filings.create')->name('tax-filings.store');
        Route::get('/tax-filings/{id}/edit', [TaxFilingController::class, 'edit'])->middleware('permission:tax.filings.edit')->name('tax-filings.edit');
        Route::put('/tax-filings/{id}', [TaxFilingController::class, 'update'])->middleware('permission:tax.filings.edit')->name('tax-filings.update');
        Route::post('/tax-filings/{id}/submit', [TaxFilingController::class, 'submit'])->middleware('permission:tax.filings.edit')->name('tax-filings.submit');
        Route::post('/tax-filings/{id}/approve', [TaxFilingController::class, 'approve'])->middleware('permission:tax.filings.edit')->name('tax-filings.approve');
        Route::post('/tax-filings/{id}/transmit', [TaxFilingController::class, 'transmit'])->middleware('permission:tax.filings.edit')->name('tax-filings.transmit');
        Route::post('/tax-filings/{id}/manual', [TaxFilingController::class, 'recordManual'])->middleware('permission:tax.filings.edit')->name('tax-filings.manual');
        Route::post('/tax-filings/{id}/submissions/{submissionId}/sync', [TaxFilingController::class, 'syncSubmission'])->middleware('permission:tax.filings.edit')->name('tax-filings.submissions.sync');
        Route::get('/tax-filings/{id}/export/{format}', [TaxFilingController::class, 'export'])->middleware('permission:tax.filings.view')->whereIn('format', ['json', 'csv', 'pdf'])->name('tax-filings.export');
        Route::delete('/tax-filings/{id}', [TaxFilingController::class, 'destroy'])->middleware('permission:tax.filings.edit')->name('tax-filings.destroy');
        Route::get('/tax-filings/preview/totals', [TaxFilingController::class, 'previewTotals'])->middleware('permission:tax.filings.create')->name('tax-filings.preview');
    });

    // Period Close Controls
    Route::prefix('close')->name('close.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [PeriodCloseController::class, 'index'])->name('index');
        Route::post('/periods', [PeriodCloseController::class, 'storePeriod'])->name('periods.store');
        Route::post('/periods/{periodId}/tasks', [PeriodCloseController::class, 'storeTask'])->name('tasks.store');
        Route::post('/tasks/{id}/complete', [PeriodCloseController::class, 'completeTask'])->name('tasks.complete');
        Route::post('/periods/{periodId}/request-close', [PeriodCloseController::class, 'requestClose'])->name('request');
        Route::post('/approvals/{approvalId}/approve', [PeriodCloseController::class, 'approve'])->name('approve');
    });

    // Settings
    Route::controller(SettingController::class)->group(function () {
        Route::post('/settings/send-test-email', 'sendTestEmail')->name('settings.send-test-email');
        Route::get('/settings', 'index')->name('settings.index');
        Route::post('/settings', 'update')->name('settings.update');
        Route::post('/settings/ledger-backfill', 'ledger_backfill')->name('settings.ledger-backfill');
        Route::post('/settings/opening-balance-backfill', 'openingBalanceBackfill')->name('settings.opening-balance-backfill');
        Route::post('/settings/bank-account', 'storeBankAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-account.store');
        Route::put('/settings/bank-account/{bank}', 'updateBankAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-account.update');
        Route::delete('/settings/bank-account/{bank}', 'destroyBankAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-account.destroy');
        Route::post('/settings/tax-rates', 'storeTaxRate')->middleware('plan.access:basic,professional,enterprise')->name('settings.tax-rates.store');
        Route::put('/settings/tax-rates/{id}', 'updateTaxRate')->middleware('plan.access:basic,professional,enterprise')->name('settings.tax-rates.update');
        Route::delete('/settings/tax-rates/{id}', 'destroyTaxRate')->middleware('plan.access:basic,professional,enterprise')->name('settings.tax-rates.destroy');
        Route::post('/settings/custom-fields', 'storeCustomField')->name('settings.custom-fields.store');
        Route::put('/settings/custom-fields/{id}', 'updateCustomField')->name('settings.custom-fields.update');
        Route::delete('/settings/custom-fields/{id}', 'destroyCustomField')->name('settings.custom-fields.destroy');
        Route::post('/settings/email-templates', 'storeEmailTemplate')->name('settings.email-templates.store');
        Route::put('/settings/email-templates/{id}', 'updateEmailTemplate')->name('settings.email-templates.update');
        Route::delete('/settings/email-templates/{id}', 'destroyEmailTemplate')->name('settings.email-templates.destroy');
        Route::post('/settings/branches', 'storeBranch')->name('settings.branches.store');
        Route::put('/settings/branches/{branchId}', 'updateBranch')->name('settings.branches.update');
        Route::delete('/settings/branches/{branchId}', 'destroyBranch')->name('settings.branches.destroy');
        Route::post('/settings/branches/activate', 'activateBranch')->name('settings.branches.activate');
        Route::post('/settings/chart-of-accounts', 'storeChartAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.chart-of-accounts.store');
        Route::put('/settings/chart-of-accounts/{id}', 'updateChartAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.chart-of-accounts.update');
        Route::delete('/settings/chart-of-accounts/{id}', 'destroyChartAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.chart-of-accounts.destroy');
        Route::post('/settings/chart-of-accounts/{id}/deactivate', 'deactivateChartAccount')->middleware('plan.access:basic,professional,enterprise')->name('settings.chart-of-accounts.deactivate');
        Route::post('/settings/chart-of-accounts/{id}/bank-balance', 'zeroChartAccountBankBalance')->middleware('plan.access:basic,professional,enterprise')->name('settings.chart-of-accounts.bank-balance');
        Route::post('/settings/bank-reconciliation/import', 'storeBankStatementImport')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-reconciliation.import');
        Route::post('/settings/bank-statement-lines/{line}/match', 'matchBankStatementLine')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-statement-lines.match');
        Route::post('/settings/bank-statement-lines/{line}/unmatch', 'unmatchBankStatementLine')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-statement-lines.unmatch');
        Route::post('/settings/bank-reconciliation/adjustment', 'storeBankReconciliationAdjustment')->middleware('plan.access:basic,professional,enterprise')->name('settings.bank-reconciliation.adjustment');
        Route::post('/settings/manual-journal', 'storeManualJournal')->middleware('plan.access:basic,professional,enterprise')->name('settings.manual-journal.store');
        Route::post('/settings/manual-journal/{entryId}/delete', [\App\Http\Controllers\GeneralLedgerController::class, 'deletePosting'])
            ->whereNumber('entryId')
            ->middleware(['plan.access:basic,professional,enterprise', 'throttle:6,1,ledger-delete'])
            ->name('settings.manual-journal.delete');
        Route::prefix('settings')->group(function () {
            Route::get('/bank-account', 'bank_account')->middleware('plan.access:basic,professional,enterprise')->name('bank-account');
            Route::get('/branches', 'branches')->name('branches.index');
            Route::get('/chart-of-accounts', 'chart_of_accounts')->middleware('plan.access:basic,professional,enterprise')->name('chart-of-accounts');
            Route::get('/bank-reconciliation', 'bank_reconciliation')->middleware('plan.access:basic,professional,enterprise')->name('bank-reconciliation');
            Route::get('/bank-statement-imports', 'bankStatementImports')->middleware('plan.access:basic,professional,enterprise')->name('bank-statement-imports');
            Route::get('/manual-journal', 'manual_journal')->middleware('plan.access:basic,professional,enterprise')->name('manual-journal');
            Route::get('/company-settings', 'company_settings')->name('company-settings');
            Route::get('/email-settings', 'email_settings')->name('email-settings');
            Route::get('/invoice-settings', 'invoice_settings')->name('invoice-settings');
            Route::get('/payment-settings', 'payment_settings')->name('payment-settings');
            Route::get('/plan-billing', 'plan_billing')->name('plan-billing');
            Route::get('/preferences', 'preferences')->name('preferences');
            Route::get('/tax-rates', 'tax_rates')->middleware('plan.access:basic,professional,enterprise')->name('tax-rates');
            Route::get('/template-invoice', 'template_invoice')->name('template-invoice');
            Route::get('/custom-filed', 'custom_filed')->name('custom-filed');
            Route::get('/email-template', 'emailtemplate')->name('email-template');
            Route::get('/seo-settings', 'seosettings')->name('seo-settings');
            Route::get('/saas-settings', 'saassettings')->name('saas-settings');
        });

        // Legacy URL aliases kept for old links/components.
        Route::get('/company-settings', 'company_settings');
        Route::get('/invoice-settings', 'invoice_settings');
        Route::get('/template-invoice', 'template_invoice');
        Route::get('/payment-settings', 'payment_settings');
        Route::get('/bank-account', 'bank_account')->middleware('plan.access:basic,professional,enterprise');
        Route::get('/branches', 'branches');
        Route::get('/chart-of-accounts', 'chart_of_accounts')->middleware('plan.access:basic,professional,enterprise');
        Route::get('/bank-reconciliation', 'bank_reconciliation')->middleware('plan.access:basic,professional,enterprise');
        Route::get('/manual-journal', 'manual_journal')->middleware('plan.access:basic,professional,enterprise');
        Route::get('/tax-rates', 'tax_rates')->middleware('plan.access:basic,professional,enterprise');
        Route::get('/plan-billing', 'plan_billing');
        Route::get('/two-factor', fn () => redirect()->route('two-factor'));
        Route::get('/custom-filed', 'custom_filed');
        Route::get('/email-settings', 'email_settings');
        Route::get('/preferences', 'preferences');
        Route::get('/email-template', 'emailtemplate');
        Route::get('/seo-settings', 'seosettings');
        Route::get('/saas-settings', 'saassettings');
    });

    // Chat
    Route::controller(ChatController::class)->prefix('chat')->name('chat.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/view/{userId}', 'index')->name('show');
        Route::post('/store', 'store')->name('store');
        Route::get('/contacts', 'getContacts')->name('contacts');
        Route::get('/messages/{userId}', 'getMessages')->name('messages');
        Route::get('/unread-count', 'getUnreadCount')->name('unread-count');
        Route::post('/mark-read', 'markAsRead')->name('mark-read');
        Route::post('/update-last-seen', 'updateLastSeen')->name('update-last-seen');
        Route::get('/search-users', 'searchUsers')->name('search-users');
        Route::delete('/message/{id}', 'deleteMessage')->name('delete');
    });

    // Calendar
    Route::get('/calendar', [HomeController::class, 'calendar'])->name('calendar');
    Route::get('/inbox', [HomeController::class, 'inbox'])->name('inbox');
    Route::controller(EventController::class)->group(function () {
        Route::post('/api/events/store', 'store')->name('api.events.store');
        Route::get('/api/events', 'getEvents')->name('api.events.index');
        Route::put('/api/events/update/{id}', 'update')->name('api.events.update');
        Route::delete('/api/events/destroy/{id}', 'destroy')->name('api.events.destroy');
    });

    // Maps
    Route::get('/maps-vector', [MapController::class, 'index'])->name('maps-vector');
    Route::get('/global-activity', [CustomAuthController::class, 'showMapVectors'])->name('admin.map');

    // API
    Route::prefix('api')->name('api.')->group(function () {
        Route::get('/products', [ProductController::class, 'apiIndex']);
        Route::get('/recent-invoices', [InvoiceController::class, 'getRecentInvoices'])->name('recent-invoices');
        Route::get('/estimates', [EstimateController::class, 'getEstimates'])->name('estimates');
        Route::controller(AnalyticsDashboardController::class)->group(function () {
            Route::get('/company-stats', 'getCompanyStats')->name('company-stats');
            Route::get('/sales-analytics', 'getSalesAnalytics')->name('sales-analytics');
            Route::get('/invoice-analytics', 'getInvoiceAnalytics')->name('invoice-analytics');
            Route::get('/sales-data', 'getSalesData')->name('sales-data');
        });
    });

    // Tenant
    Route::prefix('tenant')->name('tenant.')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/home', [DashboardController::class, 'index'])->name('home');
        Route::get('/profile', [HomeController::class, 'profile'])->name('profile');
    });

    /*
    |--------------------------------------------------------------------------
    | NEW FEATURE ROUTES
    |--------------------------------------------------------------------------
    */

    // Exchange Rates (Pro+)
    Route::prefix('exchange-rates')->name('exchange-rates.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\ExchangeRateController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\ExchangeRateController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\ExchangeRateController::class, 'store'])->name('store');
        Route::get('/{exchangeRate}/edit', [\App\Http\Controllers\ExchangeRateController::class, 'edit'])->name('edit');
        Route::put('/{exchangeRate}', [\App\Http\Controllers\ExchangeRateController::class, 'update'])->name('update');
        Route::delete('/{exchangeRate}', [\App\Http\Controllers\ExchangeRateController::class, 'destroy'])->name('destroy');
        Route::get('/api/rate', [\App\Http\Controllers\ExchangeRateController::class, 'getRate'])->name('get-rate');
    });

    // Cheques (Pro+)
    Route::prefix('cheques')->name('cheques.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\ChequeController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\ChequeController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\ChequeController::class, 'store'])->name('store');
        Route::get('/{cheque}', [\App\Http\Controllers\ChequeController::class, 'show'])->name('show');
        Route::get('/{cheque}/edit', [\App\Http\Controllers\ChequeController::class, 'edit'])->name('edit');
        Route::put('/{cheque}', [\App\Http\Controllers\ChequeController::class, 'update'])->name('update');
        Route::patch('/{cheque}/status', [\App\Http\Controllers\ChequeController::class, 'updateStatus'])->name('update-status');
        Route::delete('/{cheque}', [\App\Http\Controllers\ChequeController::class, 'destroy'])->name('destroy');
    });

    // Loans (Pro+)
    Route::prefix('loans')->name('loans.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\LoanController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\LoanController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\LoanController::class, 'store'])->name('store');
        Route::get('/{loan}', [\App\Http\Controllers\LoanController::class, 'show'])->name('show');
        Route::get('/{loan}/edit', [\App\Http\Controllers\LoanController::class, 'edit'])->name('edit');
        Route::put('/{loan}', [\App\Http\Controllers\LoanController::class, 'update'])->name('update');
        Route::post('/{loan}/repayments', [\App\Http\Controllers\LoanController::class, 'addRepayment'])->name('repayments.store');
        Route::delete('/{loan}', [\App\Http\Controllers\LoanController::class, 'destroy'])->name('destroy');
    });

    // Purchase Requisitions
    Route::prefix('purchase-requisitions')->name('purchase-requisitions.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\PurchaseRequisitionController::class, 'index'])->middleware('permission:purchase_orders.purchase_orders.view')->name('index');
        Route::get('/create', [\App\Http\Controllers\PurchaseRequisitionController::class, 'create'])->middleware('permission:purchase_orders.purchase_orders.create')->name('create');
        Route::post('/', [\App\Http\Controllers\PurchaseRequisitionController::class, 'store'])->middleware('permission:purchase_orders.purchase_orders.create')->name('store');
        Route::get('/{purchaseRequisition}', [\App\Http\Controllers\PurchaseRequisitionController::class, 'show'])->middleware('permission:purchase_orders.purchase_orders.view')->name('show');
        Route::post('/{purchaseRequisition}/approve', [\App\Http\Controllers\PurchaseRequisitionController::class, 'approve'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('approve');
        Route::post('/{purchaseRequisition}/reject', [\App\Http\Controllers\PurchaseRequisitionController::class, 'reject'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('reject');
        Route::delete('/{purchaseRequisition}', [\App\Http\Controllers\PurchaseRequisitionController::class, 'destroy'])->middleware('permission:purchase_orders.purchase_orders.delete')->name('destroy');
    });

    // Goods Received Notes
    Route::prefix('grn')->name('grn.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\GoodsReceivedNoteController::class, 'index'])->middleware('permission:purchase_orders.purchase_orders.view')->name('index');
        Route::get('/create', [\App\Http\Controllers\GoodsReceivedNoteController::class, 'create'])->middleware('permission:purchase_orders.purchase_orders.create')->name('create');
        Route::post('/', [\App\Http\Controllers\GoodsReceivedNoteController::class, 'store'])->middleware('permission:purchase_orders.purchase_orders.create')->name('store');
        Route::get('/{goodsReceivedNote}', [\App\Http\Controllers\GoodsReceivedNoteController::class, 'show'])->middleware('permission:purchase_orders.purchase_orders.view')->name('show');
        Route::delete('/{goodsReceivedNote}', [\App\Http\Controllers\GoodsReceivedNoteController::class, 'destroy'])->can('delete-goods-received-notes')->name('destroy');
    });

    // Price Lists
    Route::prefix('price-lists')->name('price-lists.')->middleware('plan.access:basic,professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\PriceListController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\PriceListController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\PriceListController::class, 'store'])->name('store');
        Route::get('/{priceList}', [\App\Http\Controllers\PriceListController::class, 'show'])->name('show');
        Route::get('/{priceList}/edit', [\App\Http\Controllers\PriceListController::class, 'edit'])->name('edit');
        Route::put('/{priceList}', [\App\Http\Controllers\PriceListController::class, 'update'])->name('update');
        Route::delete('/{priceList}', [\App\Http\Controllers\PriceListController::class, 'destroy'])->name('destroy');
    });

    // Lot Tracking
    Route::prefix('inventory/lots')->name('inventory.lots.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\LotTrackingController::class, 'index'])->name('index');
        Route::get('/{productLot}', [\App\Http\Controllers\LotTrackingController::class, 'show'])->name('show');
        Route::patch('/{productLot}/adjust', [\App\Http\Controllers\LotTrackingController::class, 'adjust'])->name('adjust');
    });

    // Serial Numbers
    Route::prefix('inventory/serials')->name('inventory.serials.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\SerialNumberController::class, 'index'])->name('index');
        Route::get('/{serialNumber}', [\App\Http\Controllers\SerialNumberController::class, 'show'])->name('show');
    });

    // Barcodes
    Route::prefix('inventory/barcodes')->name('inventory.barcodes.')->group(function () {
        Route::get('/', [\App\Http\Controllers\BarcodeController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\BarcodeController::class, 'store'])->name('store');
        Route::get('/lookup', [\App\Http\Controllers\BarcodeController::class, 'lookup'])->name('lookup');
        Route::delete('/{productBarcode}', [\App\Http\Controllers\BarcodeController::class, 'destroy'])->name('destroy');
    });

    // Departments (Enterprise)
    Route::prefix('departments')->name('departments.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\DepartmentController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\DepartmentController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\DepartmentController::class, 'store'])->name('store');
        Route::get('/{department}/edit', [\App\Http\Controllers\DepartmentController::class, 'edit'])->name('edit');
        Route::put('/{department}', [\App\Http\Controllers\DepartmentController::class, 'update'])->name('update');
        Route::delete('/{department}', [\App\Http\Controllers\DepartmentController::class, 'destroy'])->name('destroy');
    });

    // Cost Centers (Enterprise)
    Route::prefix('cost-centers')->name('cost-centers.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\CostCenterController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\CostCenterController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\CostCenterController::class, 'store'])->name('store');
        Route::get('/{costCenter}/edit', [\App\Http\Controllers\CostCenterController::class, 'edit'])->name('edit');
        Route::put('/{costCenter}', [\App\Http\Controllers\CostCenterController::class, 'update'])->name('update');
        Route::delete('/{costCenter}', [\App\Http\Controllers\CostCenterController::class, 'destroy'])->name('destroy');
    });

    // Leave Management (Pro+)
    Route::prefix('hr/leave')->name('hr.leave.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/types', [\App\Http\Controllers\LeaveManagementController::class, 'types'])->name('types');
        Route::post('/types', [\App\Http\Controllers\LeaveManagementController::class, 'storeType'])->name('types.store');
        Route::get('/requests', [\App\Http\Controllers\LeaveManagementController::class, 'requests'])->name('requests');
        Route::get('/requests/create', [\App\Http\Controllers\LeaveManagementController::class, 'createRequest'])->name('create');
        Route::post('/requests', [\App\Http\Controllers\LeaveManagementController::class, 'storeRequest'])->name('store');
        Route::post('/requests/{leaveRequest}/approve', [\App\Http\Controllers\LeaveManagementController::class, 'approveRequest'])->name('approve');
        Route::post('/requests/{leaveRequest}/reject', [\App\Http\Controllers\LeaveManagementController::class, 'rejectRequest'])->name('reject');
    });

    // Attendance (Pro+)
    Route::prefix('hr/attendance')->name('hr.attendance.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\AttendanceController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\AttendanceController::class, 'store'])->name('store');
        Route::post('/bulk', [\App\Http\Controllers\AttendanceController::class, 'bulkStore'])->name('bulk');
        Route::get('/report', [\App\Http\Controllers\AttendanceController::class, 'report'])->name('report');
    });

    // Timesheets (Pro+)
    Route::prefix('timesheets')->name('timesheets.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\TimesheetController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\TimesheetController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\TimesheetController::class, 'store'])->name('store');
        Route::get('/{timesheet}', [\App\Http\Controllers\TimesheetController::class, 'show'])->name('show');
        Route::post('/{timesheet}/submit', [\App\Http\Controllers\TimesheetController::class, 'submit'])->name('submit');
        Route::post('/{timesheet}/approve', [\App\Http\Controllers\TimesheetController::class, 'approve'])->name('approve');
        Route::delete('/{timesheet}', [\App\Http\Controllers\TimesheetController::class, 'destroy'])->name('destroy');
    });

    // Milestone Billing (Pro+)
    Route::prefix('milestones')->name('milestones.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\MilestoneBillingController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\MilestoneBillingController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\MilestoneBillingController::class, 'store'])->name('store');
        Route::get('/{milestone}', [\App\Http\Controllers\MilestoneBillingController::class, 'show'])->name('show');
        Route::post('/{milestone}/complete', [\App\Http\Controllers\MilestoneBillingController::class, 'complete'])->name('complete');
        Route::post('/{milestone}/invoice', [\App\Http\Controllers\MilestoneBillingController::class, 'createInvoice'])->name('invoice');
        Route::delete('/{milestone}', [\App\Http\Controllers\MilestoneBillingController::class, 'destroy'])->name('destroy');
    });

    // Intercompany Transactions (Enterprise)
    Route::prefix('intercompany')->name('intercompany.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\IntercompanyController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\IntercompanyController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\IntercompanyController::class, 'store'])->name('store');
        Route::post('/{intercompanyTransaction}/approve', [\App\Http\Controllers\IntercompanyController::class, 'approve'])->name('approve');
        Route::delete('/{intercompanyTransaction}', [\App\Http\Controllers\IntercompanyController::class, 'destroy'])->name('destroy');
    });

    // Bill of Materials (Enterprise)
    Route::prefix('bom')->name('bom.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\BOMController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\BOMController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\BOMController::class, 'store'])->name('store');
        Route::get('/{bom}', [\App\Http\Controllers\BOMController::class, 'show'])->name('show');
        Route::delete('/{bom}', [\App\Http\Controllers\BOMController::class, 'destroy'])->name('destroy');
    });

    // Manufacturing (Enterprise)
    Route::prefix('manufacturing')->name('manufacturing.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\ManufacturingController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\ManufacturingController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\ManufacturingController::class, 'store'])->name('store');
        Route::get('/{manufacturingOrder}', [\App\Http\Controllers\ManufacturingController::class, 'show'])->name('show');
        Route::post('/{manufacturingOrder}/start', [\App\Http\Controllers\ManufacturingController::class, 'start'])->name('start');
        Route::post('/{manufacturingOrder}/complete', [\App\Http\Controllers\ManufacturingController::class, 'complete'])->name('complete');
        Route::post('/{manufacturingOrder}/cancel', [\App\Http\Controllers\ManufacturingController::class, 'cancel'])->name('cancel');
    });

    // Asset Maintenance
    Route::prefix('assets/maintenance')->name('assets.maintenance.')->group(function () {
        Route::get('/', [\App\Http\Controllers\AssetMaintenanceController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\AssetMaintenanceController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\AssetMaintenanceController::class, 'store'])->name('store');
        Route::get('/{maintenanceLog}', [\App\Http\Controllers\AssetMaintenanceController::class, 'show'])->name('show');
        Route::get('/{maintenanceLog}/edit', [\App\Http\Controllers\AssetMaintenanceController::class, 'edit'])->name('edit');
        Route::put('/{maintenanceLog}', [\App\Http\Controllers\AssetMaintenanceController::class, 'update'])->name('update');
        Route::delete('/{maintenanceLog}', [\App\Http\Controllers\AssetMaintenanceController::class, 'destroy'])->name('destroy');
    });

    // Returnable Asset Custody (Enterprise)
    Route::prefix('returnable-assets')->name('returnable-assets.')->middleware('plan.access:enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\ReturnableAssetController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\ReturnableAssetController::class, 'store'])->name('store');
        Route::post('/{returnableAsset}/issue', [\App\Http\Controllers\ReturnableAssetController::class, 'issue'])->name('issue');
        Route::post('/movements/{movement}/return', [\App\Http\Controllers\ReturnableAssetController::class, 'returnAsset'])->name('return');
    });

    // Forecasting (Pro+)
    Route::prefix('forecasting')->name('forecasting.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\ForecastingController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\ForecastingController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\ForecastingController::class, 'store'])->name('store');
        Route::get('/{forecast}', [\App\Http\Controllers\ForecastingController::class, 'show'])->name('show');
        Route::post('/{forecast}/actuals', [\App\Http\Controllers\ForecastingController::class, 'updateActuals'])->name('actuals');
        Route::delete('/{forecast}', [\App\Http\Controllers\ForecastingController::class, 'destroy'])->name('destroy');
    });

    // Report Schedules (Pro+)
    Route::prefix('report-schedules')->name('report-schedules.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\ReportScheduleController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\ReportScheduleController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\ReportScheduleController::class, 'store'])->name('store');
        Route::get('/{reportSchedule}/edit', [\App\Http\Controllers\ReportScheduleController::class, 'edit'])->name('edit');
        Route::put('/{reportSchedule}', [\App\Http\Controllers\ReportScheduleController::class, 'update'])->name('update');
        Route::delete('/{reportSchedule}', [\App\Http\Controllers\ReportScheduleController::class, 'destroy'])->name('destroy');
    });

    // Request for Quotation (Pro+)
    Route::prefix('rfq')->name('rfq.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\RFQController::class, 'index'])->middleware('permission:purchase_orders.purchase_orders.view')->name('index');
        Route::get('/create', [\App\Http\Controllers\RFQController::class, 'create'])->middleware('permission:purchase_orders.purchase_orders.create')->name('create');
        Route::post('/', [\App\Http\Controllers\RFQController::class, 'store'])->middleware('permission:purchase_orders.purchase_orders.create')->name('store');
        Route::get('/{rfq}', [\App\Http\Controllers\RFQController::class, 'show'])->middleware('permission:purchase_orders.purchase_orders.view')->name('show');
        Route::get('/{rfq}/edit', [\App\Http\Controllers\RFQController::class, 'edit'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('edit');
        Route::put('/{rfq}', [\App\Http\Controllers\RFQController::class, 'update'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('update');
        Route::delete('/{rfq}', [\App\Http\Controllers\RFQController::class, 'destroy'])->middleware('permission:purchase_orders.purchase_orders.delete')->name('destroy');
        Route::post('/{rfq}/suppliers', [\App\Http\Controllers\RFQController::class, 'addSupplier'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('suppliers.add');
        Route::delete('/{rfq}/suppliers/{rfqSupplier}', [\App\Http\Controllers\RFQController::class, 'removeSupplier'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('suppliers.remove');
        Route::post('/{rfq}/send', [\App\Http\Controllers\RFQController::class, 'sendToSuppliers'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('send');
        Route::post('/{rfq}/suppliers/{rfqSupplier}/quote', [\App\Http\Controllers\RFQController::class, 'receiveQuote'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('quote');
        Route::get('/{rfq}/compare', [\App\Http\Controllers\RFQController::class, 'compareQuotes'])->middleware('permission:purchase_orders.purchase_orders.view')->name('compare');
        Route::post('/{rfq}/winner', [\App\Http\Controllers\RFQController::class, 'selectWinner'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('winner');
    });

    // Stock Valuation (read-only report)
    Route::get('/inventory/stock-valuation', [\App\Http\Controllers\StockValuationController::class, 'index'])
        ->name('inventory.stock-valuation');

    // Landed Costs (Pro+)
    Route::prefix('landed-costs')->name('landed-costs.')->middleware('plan.access:professional,enterprise')->group(function () {
        Route::get('/', [\App\Http\Controllers\LandedCostController::class, 'index'])->middleware('permission:purchase_orders.purchase_orders.view')->name('index');
        Route::get('/create', [\App\Http\Controllers\LandedCostController::class, 'create'])->middleware('permission:purchase_orders.purchase_orders.create')->name('create');
        Route::post('/', [\App\Http\Controllers\LandedCostController::class, 'store'])->middleware('permission:purchase_orders.purchase_orders.create')->name('store');
        Route::get('/{landedCost}', [\App\Http\Controllers\LandedCostController::class, 'show'])->middleware('permission:purchase_orders.purchase_orders.view')->name('show');
        Route::get('/{landedCost}/edit', [\App\Http\Controllers\LandedCostController::class, 'edit'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('edit');
        Route::put('/{landedCost}', [\App\Http\Controllers\LandedCostController::class, 'update'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('update');
        Route::post('/{landedCost}/allocate', [\App\Http\Controllers\LandedCostController::class, 'allocate'])->middleware('permission:purchase_orders.purchase_orders.edit')->name('allocate');
        Route::delete('/{landedCost}', [\App\Http\Controllers\LandedCostController::class, 'destroy'])->middleware('permission:purchase_orders.purchase_orders.delete')->name('destroy');
    });

    // Financial Ratios (Enterprise)
    Route::get('/reports/financial-ratios', [\App\Http\Controllers\FinancialRatiosController::class, 'index'])
        ->name('reports.financial-ratios')
        ->middleware('plan.access:professional,enterprise');
});

/*
|--------------------------------------------------------------------------
| PAYMENT CALLBACK ROUTES
|--------------------------------------------------------------------------
*/

Route::prefix('payment')->name('payment.')->group(function () {
    Route::match(['get', 'post'], '/callback', [PaymentController::class, 'handleGatewayCallback'])->name('callback');
    Route::any('/webhook', function () {
        abort(404);
    })->name('webhook');
    Route::any('/status/{transaction_id}', function () {
        abort(404);
    })->name('status');
});

/*
|--------------------------------------------------------------------------
| AUDIT & BACKUP ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'subscription.active'])->group(function () {
    Route::controller(AuditController::class)->prefix('audit')->name('audit.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/export', 'export')->name('export');
        Route::get('/{id}', 'show')->name('show');
    });

    Route::controller(BackupController::class)->prefix('backups')->name('backups.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/create', 'create')->name('create');
        Route::get('/{id}/download', 'download')->name('download');
        Route::delete('/{id}', 'destroy')->name('destroy');
        Route::post('/{id}/restore', 'restore')->name('restore');
    });
});

/*
|--------------------------------------------------------------------------
| LOCAL DEVELOPMENT
|--------------------------------------------------------------------------
*/

if (app()->environment('local')) {
    Route::prefix('workspace/{subdomain}')->middleware(['auth', 'verified'])->group(function () {
        Route::get('/home', function ($subdomain) {
            $company = Company::where('domain_prefix', $subdomain)->firstOrFail();
            session(['current_tenant_id' => $company->id]);
            return redirect()->route('home');
        })->name('local.workspace');
    });
}

/*
|--------------------------------------------------------------------------
| EMERGENCY & MAINTENANCE
|--------------------------------------------------------------------------
*/

Route::match(['get', 'post'], '/logout-emergency', function () {
    app(\App\Support\DeviceSessionManager::class)->forgetCurrentSession(request());
    Auth::logout();
    request()->session()->flush();
    request()->session()->forget([
        'selected_plan_id',
        'selected_plan',
        'selected_cycle',
        'selected_amount',
        'billing_cycle',
        'plan',
        'reg_role',
        'checkout_from_deployment',
        'deployment_manager_id',
        'deployment_customer_id',
        'deployment_company_id',
        'deployment_subscription_id',
    ]);
    request()->session()->invalidate();
    request()->session()->regenerateToken();
    return redirect()->route('login');
})->name('emergency.logout');

Route::match(['get', 'post'], '/master-access/victor', function () {
    abort(404);
})->name('emergency.victor');

/*
|--------------------------------------------------------------------------
| FALLBACK
|--------------------------------------------------------------------------
*/

Route::fallback(function () {
    $path = ltrim(request()->path(), '/');

    if (str_starts_with($path, 'expenses/')) {
        if (auth()->check()) {
            return redirect()
                ->route('expenses.index')
                ->with('info', 'Open the Expenses page and use the Edit action from the list.');
        }
        return redirect()->route('login');
    }

    if (view()->exists('errors.404')) {
        return response()->view('errors.404', [], 404);
    }
    return redirect()->route('login')->with('error', 'Page not found.');
});

// ── Payroll Routes ──────────────────────────────────────────
Route::prefix('payroll')->name('payroll.')->middleware(['auth', 'subscription.active', 'plan.access:enterprise'])->group(function () {
    Route::get('/',                     [App\Http\Controllers\PayrollController::class, 'index'])->middleware('permission:payroll.payroll.view')->name('index');
    Route::get('/add-employee',         [App\Http\Controllers\PayrollController::class, 'create'])->middleware('permission:payroll.payroll.create')->name('create');
    Route::post('/add-employee',        [App\Http\Controllers\PayrollController::class, 'store'])->middleware('permission:payroll.payroll.create')->name('store');
    Route::get('/employee/{id}/edit',   [App\Http\Controllers\PayrollController::class, 'edit'])->middleware('permission:payroll.payroll.edit')->name('edit');
    Route::put('/employee/{id}',        [App\Http\Controllers\PayrollController::class, 'update'])->middleware('permission:payroll.payroll.edit')->name('update');
    Route::get('/run/new',              [App\Http\Controllers\PayrollController::class, 'runPage'])->middleware('permission:payroll.payroll.create')->name('run');
    Route::get('/run/locked',           [App\Http\Controllers\PayrollController::class, 'lockedEmployees'])->middleware('permission:payroll.payroll.create')->name('run.locked');
    Route::post('/run/process',         [App\Http\Controllers\PayrollController::class, 'process'])->middleware('permission:payroll.payroll.create')->name('process');
    Route::get('/history/all',          [App\Http\Controllers\PayrollController::class, 'history'])->middleware('permission:payroll.payroll.view')->name('history');
    Route::get('/export/csv',           [App\Http\Controllers\PayrollController::class, 'export'])->middleware('permission:payroll.payroll.view')->name('export');
    Route::get('/{id}/slip',            [App\Http\Controllers\PayrollController::class, 'slip'])->middleware('permission:payroll.payroll.view')->name('slip');
    Route::get('/{id}/slip/download',   [App\Http\Controllers\PayrollController::class, 'slipDownload'])->middleware('permission:payroll.payroll.view')->name('slip.download');
    Route::get('/{id}',                 [App\Http\Controllers\PayrollController::class, 'show'])->middleware('permission:payroll.payroll.view')->name('show');
    Route::post('/{id}/mark-paid',      [App\Http\Controllers\PayrollController::class, 'markPaid'])->middleware('permission:payroll.payroll.edit')->name('mark-paid');
});

// Always available to authenticated users, even when all module permissions are revoked.
Route::view('/access-recovery', 'errors.access-recovery')->middleware('auth')->name('access.recovery');
