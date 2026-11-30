<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\{View, Schema, DB, Auth, Cache};
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use App\Models\{Company, User, Subscription, Customer}; 
use App\Observers\UserObserver;
use App\Livewire\InboxComponent;
use Livewire\Livewire; 
use Carbon\Carbon;
use App\Support\GeoCurrency;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Standard Laravel mail and notifications must use the same saved SMTP
        // configuration as contact messages and system-event emails.
        $this->app->resolving('mail.manager', function () {
            \App\Support\AppMailer::bootCurrentSettings();
            $mailer = (string) config('mail.default');
            if (app()->environment('production') && in_array(config("mail.mailers.{$mailer}.transport", $mailer), ['log', 'array'], true)) {
                throw new \RuntimeException('No email delivery transport is configured. Enable SMTP in Email Settings.');
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('performance.server_timing_enabled') || config('performance.slow_request_ms') > 0) {
            DB::listen(static function (QueryExecuted $query): void {
                $request = app('request');
                if (! $request instanceof Request || ! $request->attributes->has(\App\Http\Middleware\MeasureRequestPerformance::STARTED_AT)) {
                    return;
                }

                $request->attributes->set(
                    \App\Http\Middleware\MeasureRequestPerformance::QUERY_COUNT,
                    (int) $request->attributes->get(\App\Http\Middleware\MeasureRequestPerformance::QUERY_COUNT, 0) + 1
                );
                $request->attributes->set(
                    \App\Http\Middleware\MeasureRequestPerformance::QUERY_TIME,
                    (float) $request->attributes->get(\App\Http\Middleware\MeasureRequestPerformance::QUERY_TIME, 0)
                        + (float) $query->time
                );
            });
        }

        \Illuminate\Support\Facades\Queue::before(function ($event) {
            if (in_array($event->job->resolveName(), [\Illuminate\Mail\SendQueuedMailable::class, \Illuminate\Notifications\SendQueuedNotifications::class], true)) {
                \App\Support\AppMailer::bootCurrentSettings();
            }
        });
        // 1. Database & Schema Defaults
        // Prevents "index too long" errors on older MySQL versions
        Schema::defaultStringLength(191);

        try {
            config([
                'app.currency' => GeoCurrency::currentCurrency(),
                'app.currency_symbol' => GeoCurrency::currentSymbol(),
                'app.currency_locale' => GeoCurrency::currentLocale(),
            ]);
        } catch (Throwable) {
            config([
                'app.currency' => 'NGN',
                'app.currency_symbol' => '₦',
                'app.currency_locale' => 'en_NG',
            ]);
        }

        // 2. UI & Pagination
        Paginator::useBootstrapFive();

        // 3. Livewire Components
        // Manually registering the inbox component
        if (class_exists(Livewire::class)) {
            Livewire::component('inbox-component', InboxComponent::class);
        }

        // Observer registration is local and does not need a database schema check.
        User::observe(UserObserver::class);

        // 5. Global View Composers
        $this->registerViewComposers();
    }

    /**
     * Register all View Composers for the application.
     */
    private function registerViewComposers(): void
    {
        // COMPOSER 1: Global Categories (Only if table exists)
        View::composer('*', function ($view) {
            static $categoriesLoaded = [];
            static $categoriesCache = [];

            if (array_key_exists('categories', $view->getData())) {
                return;
            }

            if (request()->is('custom-login', 'login', 'forgot-password', 'reset-password*', 'saas-login', 'saas-register')) {
                $view->with('categories', collect());
                return;
            }

            $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);
            $branchId = trim((string) session('active_branch_id', ''));
            $branchName = trim((string) session('active_branch_name', ''));
            $cacheKey = 'company:' . $companyId . ':user:' . $userId . ':branch:' . ($branchId !== '' ? $branchId : 'default') . ':branch_name:' . ($branchName !== '' ? md5($branchName) : 'default');

            if (($categoriesLoaded[$cacheKey] ?? false) === true) {
                $view->with('categories', $categoriesCache[$cacheKey] ?? collect());
                return;
            }

            if (!Schema::hasTable('categories')) {
                $categoriesLoaded[$cacheKey] = true;
                $categoriesCache[$cacheKey] = collect();
                $view->with('categories', $categoriesCache[$cacheKey]);
                return;
            }

            $categoriesCache[$cacheKey] = Cache::remember('ui:categories:minimal:v2:' . $cacheKey, now()->addMinutes(10), function () use ($companyId, $userId, $branchId, $branchName) {
                $query = DB::table('categories')->select('id', 'name');

                if ($companyId > 0 && Schema::hasColumn('categories', 'company_id')) {
                    $query->where(function ($scoped) use ($companyId, $userId) {
                        $scoped->where('company_id', $companyId);

                        if ($userId > 0 && Schema::hasColumn('categories', 'user_id')) {
                            $scoped->orWhere(function ($fallback) use ($userId) {
                                $fallback->whereNull('company_id')
                                    ->where('user_id', $userId);
                            });
                        }
                    });
                } elseif ($userId > 0 && Schema::hasColumn('categories', 'user_id')) {
                    $query->where('user_id', $userId);
                } else {
                    $query->whereRaw('1 = 0');
                }

                $hasBranchId = Schema::hasColumn('categories', 'branch_id');
                $hasBranchName = Schema::hasColumn('categories', 'branch_name');

                if (($branchId !== '' || $branchName !== '') && ($hasBranchId || $hasBranchName)) {
                    $query->where(function ($scoped) use ($branchId, $branchName, $hasBranchId, $hasBranchName) {
                        if ($hasBranchId && $branchId !== '') {
                            $scoped->where('branch_id', $branchId);
                            return;
                        }

                        if ($hasBranchName && $branchName !== '') {
                            $scoped->where('branch_name', $branchName);
                        }
                    });
                }

                // The globally shared category list is primarily used by product
                // forms, so keep it limited to product categories (plus legacy
                // untyped rows) to avoid suggesting expense categories in
                // unrelated product fields.
                if (Schema::hasColumn('categories', 'type')) {
                    $query->where(function ($typed) {
                        $typed->where('type', 'product')
                            ->orWhereNull('type')
                            ->orWhere('type', '');
                    });
                }

                return $query->orderBy('name')->get();
            });

            $categoriesLoaded[$cacheKey] = true;
            $view->with('categories', $categoriesCache[$cacheKey]);
        });

        // COMPOSER 2: Company Dashboard Stats (Only for company-related views)
        View::composer('companies.*', function ($view) {
            if (Schema::hasTable('companies')) {
                $counts = Company::query()
                    ->selectRaw('COUNT(*) as total_companies')
                    ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_companies")
                    ->selectRaw("SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) as inactive_companies")
                    ->selectRaw('SUM(CASE WHEN address IS NOT NULL THEN 1 ELSE 0 END) as companies_with_address')
                    ->selectRaw('SUM(CASE WHEN DATE(created_at) = ? THEN 1 ELSE 0 END) as new_companies_subscribed', [Carbon::today()->toDateString()])
                    ->first();

                $view->with([
                    'totalCompanies' => (int) ($counts->total_companies ?? 0),
                    'activeCompanies' => (int) ($counts->active_companies ?? 0),
                    'inactiveCompanies' => (int) ($counts->inactive_companies ?? 0),
                    'companiesWithAddress' => (int) ($counts->companies_with_address ?? 0),
                    'newCompaniesSubscribed' => (int) ($counts->new_companies_subscribed ?? 0),
                ]);
            }
        });

        // COMPOSER 3: Global Subscription/Tenant Data
        // This helps debug why users are being redirected to plans.
        View::composer('*', function ($view) {
            if (Auth::check()) {
                $resolvedAuthUser = Auth::user();
                // Request attributes cannot retain another account's identity in a long-lived worker.
                $cacheKey = 'view_subscription.'.$resolvedAuthUser->id.'.'.(int) $resolvedAuthUser->company_id;
                if (! request()->attributes->has($cacheKey)) {
                    request()->attributes->set($cacheKey, Subscription::resolveCurrentForUser($resolvedAuthUser));
                }
                $resolvedSubscription = request()->attributes->get($cacheKey);

                $view->with('currentSubscription', $resolvedSubscription);
                $view->with('currentUser', $resolvedAuthUser);
                $view->with('isDemoWorkspace', $resolvedAuthUser?->isDemoUser() ?? false);
                $view->with('demoCompany', $resolvedAuthUser?->company);

                $previewCustomer = null;
                $previewCustomerId = (int) session('demo_customer_preview_id', 0);
                if (($resolvedAuthUser?->isDemoUser() ?? false) && $previewCustomerId > 0) {
                    $previewCustomer = Customer::query()
                        ->where('company_id', $resolvedAuthUser?->company_id)
                        ->find($previewCustomerId);
                }

                $view->with('demoPreviewCustomer', $previewCustomer);
                $view->with('demoPreviewPlan', (string) session('demo_customer_preview_plan', ''));
            }

            $view->with('geoCountry', GeoCurrency::currentCountry('NG'));
            $view->with('geoCurrency', GeoCurrency::currentCurrency());
            $view->with('geoCurrencySymbol', GeoCurrency::currentSymbol());
            $view->with('geoCurrencyLocale', GeoCurrency::currentLocale());
        });
    }

}
