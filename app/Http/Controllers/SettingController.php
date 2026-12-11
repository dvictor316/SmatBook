<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\EmailAuditLog;
use App\Models\Bank;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Plan;
use App\Models\Transaction;
use App\Models\Subscription;
use App\Services\BankBalanceManagementService;
use App\Support\ActiveBranchResolver;
use App\Support\BranchDirectory;
use App\Support\DeviceSessionManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SettingController extends Controller
{
    private function normalizeDecimalMoneyInput(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $value = preg_replace('/[^\d,\.\-\s]/', '', $value) ?? '';
        $value = preg_replace('/\s+/', '', $value) ?? '';

        if ($value === '' || $value === '-' || $value === '.' || $value === ',') {
            return null;
        }

        $hasComma = str_contains($value, ',');
        $hasDot = str_contains($value, '.');

        if ($hasComma && $hasDot) {
            $value = str_replace(',', '', $value);
        } elseif ($hasComma) {
            $commaCount = substr_count($value, ',');
            $parts = explode(',', $value);
            $lastPart = end($parts);

            if ($commaCount > 1 || (is_string($lastPart) && strlen($lastPart) === 3)) {
                $value = str_replace(',', '', $value);
            } else {
                $value = str_replace(',', '.', $value);
            }
        }

        if (substr_count($value, '.') > 1) {
            $segments = explode('.', $value);
            $decimal = array_pop($segments);
            $value = implode('', $segments) . '.' . $decimal;
        }

        return $value;
    }

    private function deleteManagedSettingFile(?string $path): void
    {
        $path = trim((string) $path);
        if ($path === '') {
            return;
        }

        if (str_starts_with($path, 'storage/')) {
            Storage::disk('public')->delete(ltrim(substr($path, 8), '/'));
            return;
        }

        if (File::exists(public_path($path))) {
            File::delete(public_path($path));
        }
    }

    /**
     * Helper to fetch all key-value pairs
     */
    private function getSettings()
    {
        // Personal profile fields belong to the signed-in user, never the shared settings table.
        $personalFields = ['first_name', 'last_name', 'email', 'mobile_number', 'gender', 'dob', 'address', 'country', 'state', 'city', 'postal_code'];
        $settings = Setting::whereNotIn('key', $personalFields)->pluck('value', 'key')->reject(
            fn ($value, $key) => preg_match('/_company_\d+$/', $key) || in_array($key, $personalFields, true)
        )->all();
        $user = Auth::user();
        $nameParts = preg_split('/\s+/', trim((string) ($user?->name ?? '')), 2) ?: [];
        $settings = array_replace($settings, [
            'first_name' => $nameParts[0] ?? '',
            'last_name' => $nameParts[1] ?? '',
            'email' => $user?->email ?? '',
            'mobile_number' => $user?->phone ?? '',
            'gender' => $user?->gender ?? '',
            'dob' => $user?->dob ?? '',
            'address' => $user?->address ?? '',
            'country' => $user?->country ?? '',
            'state' => $user?->state_region ?? '',
            'city' => $user?->city ?? '',
            'postal_code' => $user?->postal_code ?? '',
        ]);
        $settings = array_replace($settings, Setting::businessProfile());

        return new \ArrayObject(
            $settings,
            \ArrayObject::ARRAY_AS_PROPS
        );
    }

    private function getJsonSettingArray(string $key, array $fallback = []): array
    {
        $raw = Setting::where('key', $key)->value('value');
        if (empty($raw)) {
            return $fallback;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $fallback;
    }

    private function setJsonSettingArray(string $key, array $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => json_encode(array_values($value))]);
    }

    private function companyScopedSettingKey(string $baseKey): string
    {
        $companyId = (int) (Auth::user()?->company_id ?? optional(Auth::user()?->company)->id ?? 0);

        return $companyId > 0 ? "{$baseKey}_company_{$companyId}" : $baseKey;
    }

    private function getCompanyScopedJsonSettingArray(string $baseKey, array $fallback = []): array
    {
        return $this->getJsonSettingArray($this->companyScopedSettingKey($baseKey), $fallback);
    }

    private function setCompanyScopedJsonSettingArray(string $baseKey, array $value): void
    {
        $this->setJsonSettingArray($this->companyScopedSettingKey($baseKey), $value);
    }

    private function getCompanyScopedSettingValue(string $baseKey, mixed $default = null): mixed
    {
        $value = Setting::where('key', $this->companyScopedSettingKey($baseKey))->value('value');

        if ($value !== null) {
            return $value;
        }

        return Setting::where('key', $baseKey)->value('value') ?? $default;
    }

    private function authorizeSystemEmailSettings(): void
    {
        abort_unless(
            Auth::user()?->isSuperAdmin(),
            403,
            'Only platform administrators can manage system email delivery settings.'
        );
    }

    private function setCompanyScopedSettingValue(string $baseKey, mixed $value): void
    {
        Setting::updateOrCreate(
            ['key' => $this->companyScopedSettingKey($baseKey)],
            ['value' => (string) ($value ?? '')]
        );
    }

    private function resolveCurrentSubscription(): ?Subscription
    {
        if (!Auth::check() || !Schema::hasTable('subscriptions')) {
            return null;
        }

        return Subscription::resolveCurrentForUser(Auth::user())
            ?? Subscription::where('user_id', Auth::id())->latest()->first();
    }

    private function resolveBranchLimitContext(): array
    {
        $subscription = $this->resolveCurrentSubscription();
        $planLabel = trim((string) session('user_plan'));

        if ($planLabel === '' && $subscription) {
            $planLabel = $subscription->planLabel();
        }

        if ($planLabel === '') {
            $planLabel = 'Basic';
        }

        $branchLimit = $subscription?->resolvedBranchLimit() ?? Plan::defaultBranchLimitForName($planLabel);

        return [
            'subscription' => $subscription,
            'planLabel' => $planLabel,
            'branchLimit' => $branchLimit,
        ];
    }

    /**
     * Display Main Settings
     * Matches: resources/views/Settings/setting.blade.php
     */
    public function index()
    {
        $settings = $this->getSettings();
        $settings['expiry_notification_enabled'] = (string) $this->getCompanyScopedSettingValue('expiry_notification_enabled', '0');
        $settings['expiry_notification_months'] = (string) $this->getCompanyScopedSettingValue('expiry_notification_months', '1');
        $emailLogs = collect();

        if (Schema::hasTable('email_audit_logs')) {
            $query = EmailAuditLog::query();
            $tenantId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            $branchId = session('active_branch_id');

            if ($tenantId > 0) {
                if (Schema::hasColumn('email_audit_logs', 'company_id')) {
                    // Preferred: filter by company_id column (after migration)
                    $query->where('company_id', $tenantId);
                } else {
                    // Fallback: filter by recipient matching this company's users
                    $companyEmails = \App\Models\User::where('company_id', $tenantId)
                        ->pluck('email')
                        ->all();
                    if (empty($companyEmails)) {
                        $emailLogs = collect();
                        goto renderSettings;
                    }
                    $query->whereIn('recipient', $companyEmails);
                }
            } else {
                // No tenant identified — show nothing
                $emailLogs = collect();
                goto renderSettings;
            }

            if ($branchId && Schema::hasColumn('email_audit_logs', 'branch_id')) {
                $query->where('branch_id', $branchId);
            }
            $emailLogs = $query->latest()->limit(15)->get();
        }
        renderSettings:

        return view('Settings.settings', compact('settings', 'emailLogs'));
    }

    public function accountSettings()
    {
        return $this->index();
    }

    /**
     * Unified Update Method
     */
    public function update(Request $request)
    {
        $personalProfileFields = [
            'first_name', 'last_name', 'email', 'mobile_number', 'gender', 'dob',
            'address', 'country', 'state', 'city', 'postal_code',
        ];
        $mailSettingKeys = array_filter(
            array_keys($request->except(['_token'])),
            fn ($key) => str_starts_with((string) $key, 'mail_')
        );
        if ($mailSettingKeys !== []) {
            $this->authorizeSystemEmailSettings();
        }

        foreach (array_keys($request->except(['_token'])) as $key) {
            abort_if(preg_match('/_company_\d+$/', $key), 403, 'Business settings must use the active workspace.');
        }
        $profileFields = array_intersect(array_keys($request->all()), Setting::BUSINESS_PROFILE_FIELDS);
        $profileCompanyId = auth()->user()
            ? app(\App\Support\BusinessWorkspaceResolver::class)->activeCompanyId(auth()->user()) : 0;
        abort_if($profileFields !== [] && $profileCompanyId <= 0, 422, 'Select your business workspace before saving its profile.');

        // 1. Validation
        $request->validate([
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore(Auth::id())],
            'mobile_number' => 'nullable|string|max:60',
            'gender' => 'nullable|in:Male,Female',
            'dob' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:30',
            'site_logo'    => 'nullable|image|mimes:jpeg,png,jpg,svg,webp|max:2048',
            'favicon'      => 'nullable|image|mimes:jpeg,png,jpg,svg,webp|max:1024',
            'company_icon' => 'nullable|image|mimes:jpeg,png,jpg,svg,webp|max:1024',
            'invoice_logo' => 'nullable|image|mimes:jpeg,png,jpg,svg,webp|max:2048',
            'digital_signature' => 'nullable|image|mimes:jpeg,png,jpg,svg,webp|max:2048',
            'seo_meta_image' => 'nullable|image|mimes:jpeg,png,jpg,svg,webp|max:2048',
            'email'        => 'nullable|email',
            'company_email' => 'nullable|email',
            'address_line_1' => 'nullable|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'company_city' => 'nullable|string|max:150',
            'company_state' => 'nullable|string|max:150',
            'company_country' => 'nullable|string|max:150',
            'company_pincode' => 'nullable|string|max:30',
            'receipt_footer' => 'nullable|string|max:255',
            'mail_from_address' => 'nullable|email',
            'mail_admin_inbox' => 'nullable|email',
            'expiry_notification_months' => 'nullable|in:1,2,6',
        ]);

        if (array_intersect(array_keys($request->all()), $personalProfileFields) !== []) {
            $user = Auth::user();
            $existingName = preg_split('/\s+/', trim((string) ($user->name ?? '')), 2) ?: [];
            $firstName = trim((string) $request->input('first_name', $existingName[0] ?? ''));
            $lastName = trim((string) $request->input('last_name', $existingName[1] ?? ''));
            if ($request->exists('first_name') || $request->exists('last_name')) {
                $user->name = trim($firstName.' '.$lastName);
            }

            if ($request->filled('email') && $request->input('email') !== $user->email) {
                $user->email = $request->input('email');
                $user->email_verified_at = null;
            }
            if ($request->exists('mobile_number')) $user->phone = $request->input('mobile_number');
            if ($request->exists('gender')) $user->gender = $request->input('gender') ?: null;
            if ($request->exists('dob')) $user->dob = $request->input('dob') ?: null;
            if ($request->exists('address')) $user->address = $request->input('address') ?: null;
            if ($request->exists('country')) $user->country = $request->input('country') ?: null;
            if ($request->exists('state')) $user->state_region = $request->input('state') ?: null;
            if ($request->exists('city')) $user->city = $request->input('city') ?: null;
            if ($request->exists('postal_code')) $user->postal_code = $request->input('postal_code') ?: null;
            $user->save();
        }

        // 2. Dynamic File Upload Handler
        $fileFields = ['site_logo', 'favicon', 'company_icon', 'invoice_logo', 'digital_signature', 'seo_meta_image'];
        foreach ($fileFields as $field) {
            if ($request->hasFile($field)) {
                // Delete old file
                $storageKey = in_array($field, Setting::BUSINESS_PROFILE_FIELDS, true) ? $field.'_company_'.$profileCompanyId : $field;
                $oldFile = Setting::where('key', $storageKey)->first();
                if ($oldFile && $oldFile->value) {
                    $this->deleteManagedSettingFile($oldFile->value);
                }

                // Save new file
                $file = $request->file($field);
                $name = $field . '_' . $profileCompanyId . '_' . \Illuminate\Support\Str::uuid() . '.' . $file->getClientOriginalExtension();
                Storage::disk('public')->putFileAs('settings', $file, $name);
                
                Setting::updateOrCreate(['key' => $storageKey], ['value' => 'storage/settings/' . $name]);
            }
        }

        // 2b. Normalize toggle/checkbox fields so unchecked states persist as "0".
        $booleanFields = [
            'mail_php_enabled',
            'mail_smtp_enabled',
            'payment_stripe_enabled',
            'payment_paystack_enabled',
            'payment_flutterwave_enabled',
            'payment_paypal_enabled',
            'payment_razorpay_enabled',
            'saas_email_verification',
            'saas_auto_approve_domain',
            'tax_rate_1_enabled',
            'tax_rate_2_enabled',
            'tax_rate_3_enabled',
            'tax_rate_4_enabled',
            'tax_rate_5_enabled',
        ];

        foreach ($booleanFields as $field) {
            if ($profileFields === [] && !$request->has($field)) {
                Setting::updateOrCreate(['key' => $field], ['value' => '0']);
            }
        }

        if ($request->has('expiry_notification_months') || $request->has('expiry_notification_enabled')) {
            $this->setCompanyScopedSettingValue(
                'expiry_notification_enabled',
                $request->boolean('expiry_notification_enabled') ? '1' : '0'
            );
            $this->setCompanyScopedSettingValue(
                'expiry_notification_months',
                (string) $request->input('expiry_notification_months', '1')
            );
        }

        // 3. Sensitive fields are encrypted and never echoed back in plain text.
        $sensitiveFields = [
            'stripe_key',
            'stripe_secret',
            'paystack_key',
            'paystack_secret',
            'flutterwave_key',
            'flutterwave_secret',
            'paypal_secret',
            'razorpay_secret',
            'mail_smtp_password',
        ];

        foreach ($sensitiveFields as $sensitiveField) {
            if ($request->has($sensitiveField)) {
                $sensitiveValue = (string) $request->input($sensitiveField, '');
                if ($sensitiveValue !== '' || $sensitiveField !== 'mail_smtp_password') {
                    Setting::putSensitive($sensitiveField, $sensitiveValue);
                }
            }
        }

        // 4. Dynamic Text Field Handler
        $inputs = $request->except(array_merge(['_token'], $fileFields));
        foreach ($personalProfileFields as $field) {
            unset($inputs[$field]);
        }
        foreach ($sensitiveFields as $sensitiveField) {
            unset($inputs[$sensitiveField]);
        }
        unset($inputs['expiry_notification_enabled'], $inputs['expiry_notification_months']);

        foreach ($inputs as $key => $value) {
            if (in_array($key, Setting::BUSINESS_PROFILE_FIELDS, true)) {
                Setting::updateOrCreate(['key' => $key.'_company_'.$profileCompanyId], ['value' => $value ?? '']);
                continue;
            }
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => $value ?? '']
            );
        }

        return redirect()->back()->with('success', 'Settings updated successfully.');
    }

    public function updateAccountSettings(Request $request)
    {
        return $this->update($request);
    }

    // --- Sub-page View Methods ---
    // Paths updated to match resources/views/Settings/ folder

    public function bank_account()
    {
        $bankAccounts = collect();
        if (Schema::hasTable('banks')) {
            $bankAccounts = Bank::query()->latest()->get();
        }

        return view('Settings.bank-account', [
            'settings' => $this->getSettings(),
            'bankAccounts' => $bankAccounts,
        ]);
    }
    public function company_settings() { return view('Settings.company-settings', ['settings' => $this->getSettings()]); }
    public function email_settings()
    {
        $this->authorizeSystemEmailSettings();

        return view('Settings.email-settings', ['settings' => $this->getSettings()]);
    }
    public function invoice_settings() { return view('Settings.invoice-settings', ['settings' => $this->getSettings()]); }

    public function sendTestEmail(Request $request)
    {
        $this->authorizeSystemEmailSettings();
        $request->validate(['mail_test_address' => 'required|email']);
        $recipient = $request->input('mail_test_address');

        try {
            \App\Support\AppMailer::sendView('emails.system-event', [
                'title'   => 'Test Email',
                'intro'   => 'Your email configuration is working correctly.',
                'details' => [
                    'Sent To'  => $recipient,
                    'Sent At'  => now()->toDateTimeString(),
                    'Mailer'   => \App\Support\AppMailer::preferredMailer(),
                ],
            ], function ($message) use ($recipient) {
                $message->from(\App\Models\Setting::mailFromAddress(), \App\Models\Setting::mailFromName())
                    ->to($recipient)
                    ->subject('Test Email — ' . config('app.name'));
            });

            return response()->json(['success' => true, 'message' => "Test email sent to {$recipient} successfully."]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Failed: ' . $e->getMessage()], 500);
        }
    }
    public function payment_settings()
    {
        $settings = $this->getSettings();
        $secretFlags = [
            'has_stripe_key' => (string) Setting::get('stripe_key', '') !== '',
            'has_stripe_secret' => (string) Setting::get('stripe_secret', '') !== '',
            'has_paystack_key' => (string) Setting::get('paystack_key', '') !== '',
            'has_paystack_secret' => (string) Setting::get('paystack_secret', '') !== '',
            'has_flutterwave_key' => (string) Setting::get('flutterwave_key', '') !== '',
            'has_flutterwave_secret' => (string) Setting::get('flutterwave_secret', '') !== '',
            'has_paypal_secret' => (string) Setting::get('paypal_secret', '') !== '',
            'has_razorpay_secret' => (string) Setting::get('razorpay_secret', '') !== '',
        ];

        $envStripeSecret = trim((string) config('services.stripe.secret'));
        $dbStripeSecret = trim((string) Setting::getSensitive('stripe_secret', ''));

        $stripeSecret = $this->isUsableStripeSecret($envStripeSecret)
            ? $envStripeSecret
            : $dbStripeSecret;

        $stripeSource = $this->isUsableStripeSecret($envStripeSecret)
            ? '.env'
            : ($this->isUsableStripeSecret($dbStripeSecret) ? 'settings' : 'none');

        $stripeStatus = [
            'enabled' => !empty($settings['payment_stripe_enabled']),
            'configured' => $this->isUsableStripeSecret($stripeSecret),
            'source' => $stripeSource,
            'mode' => str_starts_with($stripeSecret, 'sk_live_') ? 'live' : (str_starts_with($stripeSecret, 'sk_test_') ? 'test' : 'unknown'),
        ];

        $envPaystackSecret = trim((string) config('services.paystack.secretKey'));
        $dbPaystackSecret = trim((string) Setting::getSensitive('paystack_secret', ''));
        $paystackSecret = $this->isUsableGenericKey($envPaystackSecret, 'sk_')
            ? $envPaystackSecret
            : $dbPaystackSecret;
        $paystackSource = $this->isUsableGenericKey($envPaystackSecret, 'sk_')
            ? '.env'
            : ($this->isUsableGenericKey($dbPaystackSecret, 'sk_') ? 'settings' : 'none');
        $paystackStatus = [
            'enabled' => !empty($settings['payment_paystack_enabled']),
            'configured' => $this->isUsableGenericKey($paystackSecret, 'sk_'),
            'source' => $paystackSource,
            'mode' => str_contains($paystackSecret, '_live_') ? 'live' : (str_contains($paystackSecret, '_test_') ? 'test' : 'unknown'),
        ];

        $envFlutterwaveSecret = trim((string) config('services.flutterwave.secret_key'));
        $dbFlutterwaveSecret = trim((string) Setting::getSensitive('flutterwave_secret', ''));
        $flutterwaveSecret = $this->isUsableGenericKey($envFlutterwaveSecret, 'FLWSECK_')
            ? $envFlutterwaveSecret
            : $dbFlutterwaveSecret;
        $flutterwaveSource = $this->isUsableGenericKey($envFlutterwaveSecret, 'FLWSECK_')
            ? '.env'
            : ($this->isUsableGenericKey($dbFlutterwaveSecret, 'FLWSECK_') ? 'settings' : 'none');
        $flutterwaveStatus = [
            'enabled' => !empty($settings['payment_flutterwave_enabled']),
            'configured' => $this->isUsableGenericKey($flutterwaveSecret, 'FLWSECK_'),
            'source' => $flutterwaveSource,
            'mode' => str_contains($flutterwaveSecret, '_LIVE-') ? 'live' : (str_contains($flutterwaveSecret, '_TEST-') ? 'test' : 'unknown'),
        ];

        return view('Settings.payment-settings', compact('settings', 'secretFlags', 'stripeStatus', 'paystackStatus', 'flutterwaveStatus'));
    }

    private function isUsableStripeSecret(string $secret): bool
    {
        if ($secret === '') {
            return false;
        }

        if (!str_starts_with($secret, 'sk_')) {
            return false;
        }

        if (str_contains(strtolower($secret), 'xxxx')) {
            return false;
        }

        return strlen($secret) >= 20;
    }

    private function isUsableGenericKey(string $value, string $prefix): bool
    {
        if ($value === '') {
            return false;
        }

        if (!str_starts_with($value, $prefix)) {
            return false;
        }

        if (str_contains(strtolower($value), 'xxxx')) {
            return false;
        }

        return strlen($value) >= 16;
    }
    public function plan_billing()
    {
        $user = Auth::user();
        $currentSubscription = null;
        $billingHistory = collect();

        if (Schema::hasTable('subscriptions')) {
            $currentSubscription = Subscription::query()
                ->where(function ($q) use ($user) {
                    if (!empty($user?->company_id) && Schema::hasColumn('subscriptions', 'company_id')) {
                        $q->where('company_id', $user->company_id);
                    }
                    $q->orWhere('user_id', $user?->id);
                })
                ->orderByDesc('id')
                ->first();

            $billingHistory = Subscription::query()
                ->where(function ($q) use ($user) {
                    if (!empty($user?->company_id) && Schema::hasColumn('subscriptions', 'company_id')) {
                        $q->where('company_id', $user->company_id);
                    }
                    $q->orWhere('user_id', $user?->id);
                })
                ->orderByDesc('id')
                ->limit(20)
                ->get();
        }

        return view('Settings.plan-billing', [
            'settings' => $this->getSettings(),
            'currentSubscription' => $currentSubscription,
            'billingHistory' => $billingHistory,
        ]);
    }

    public function preferences()     { return view('Settings.preferences', ['settings' => $this->getSettings()]); }
    public function chart_of_accounts()
    {
        $settings = $this->getSettings();
        $accounts = collect();
        $accountGroups = collect();
        $accountSummary = collect();
        $cashAccountSummary = collect();
        $bankBalanceDiagnostics = [];
        $accountTypes = Account::typeOptions();
        $subtypeOptionsByType = Account::subtypeOptionsByType();

        if (Schema::hasTable('accounts')) {
            $accounts = Account::query()
                ->when(Schema::hasTable('transactions'), fn ($query) => $query->withCount('transactions'))
                ->orderBy('type')
                ->orderBy('code')
                ->get();

            // Compute balances from transactions in a single aggregate query so
            // the COA stats always agree with the Balance Sheet (which also computes
            // from transactions). The stored current_balance column can become stale
            // because LedgerService doesn't update it after every posting.
            if (Schema::hasTable('transactions')) {
                $postedOpeningBalanceAccountIds = Transaction::query()
                    ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
                    ->where('related_type', Account::class)
                    ->whereColumn('account_id', 'related_id')
                    ->distinct()
                    ->pluck('account_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $txnTotals = \App\Models\Transaction::query()
                    ->selectRaw('account_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
                    ->groupBy('account_id')
                    ->get()
                    ->keyBy('account_id');

                $accounts = $accounts->map(function (Account $account) use ($txnTotals, $postedOpeningBalanceAccountIds) {
                    $t   = $txnTotals->get($account->id);
                    $dr  = (float) ($t->total_debit  ?? 0);
                    $cr  = (float) ($t->total_credit ?? 0);
                    $ob  = in_array((int) $account->id, $postedOpeningBalanceAccountIds, true)
                        ? 0.0
                        : (float) ($account->opening_balance ?? 0);
                    $isDebit = in_array($account->type, [Account::TYPE_ASSET, Account::TYPE_EXPENSE]);
                    // In-memory only — does NOT write to DB
                    $account->current_balance = $isDebit ? ($ob + $dr) - $cr : ($ob + $cr) - $dr;
                    return $account;
                });
            }

            $accountGroups = $accounts->groupBy('type')->sortBy(fn ($group, $type) => array_search($type, $accountTypes, true));
            $paymentAccounts = $accounts->filter(fn (Account $account) => $account->cashOrBankType() !== null);
            $cashAccountSummary = $paymentAccounts->groupBy(
                fn (Account $account) => $account->cashOrBankType() === 'Cash' ? 'cash' : 'bank'
            )->map(fn ($group) => [
                'count' => $group->count(),
                'balance' => (float) $group->sum('current_balance'),
            ]);

            $typeOrder = $accountTypes;

            $accountSummary = collect($typeOrder)->map(function ($type) use ($accountGroups) {
                $group = $accountGroups->get($type, collect());

                return [
                    'type' => $type,
                    'count' => $group->count(),
                    'balance' => (float) $group->sum(fn ($account) => (float) ($account->current_balance ?? $account->opening_balance ?? 0)),
                ];
            });

            $bankBalanceDiagnostics = app(BankBalanceManagementService::class)
                ->diagnosticsForAccounts($accounts);
        }

        return view('Settings.chart-of-accounts', compact(
            'settings',
            'accounts',
            'accountGroups',
            'accountSummary',
            'cashAccountSummary',
            'accountTypes',
            'subtypeOptionsByType',
            'bankBalanceDiagnostics'
        ));
    }
    public function branches()
    {
        $settings = $this->getSettings();
        $branches = collect(BranchDirectory::unique($this->getCompanyScopedJsonSettingArray('branches_json')))
            ->map(function ($branch) {
                return [
                    'id' => (string) ($branch['id'] ?? ''),
                    'name' => (string) ($branch['name'] ?? ''),
                    'code' => (string) ($branch['code'] ?? ''),
                    'manager' => (string) ($branch['manager'] ?? ''),
                    'phone' => (string) ($branch['phone'] ?? ''),
                    'address' => (string) ($branch['address'] ?? ''),
                    'is_active' => (bool) ($branch['is_active'] ?? true),
                ];
            })
            ->filter(fn ($branch) => $branch['id'] !== '' && $branch['name'] !== '')
            ->values();

        $activeBranchId = (string) session('active_branch_id', '');
        $activeBranch = $branches->firstWhere('id', $activeBranchId) ?: $branches->first();
        $branchContext = $this->resolveBranchLimitContext();
        $branchLimit = $branchContext['branchLimit'];
        $planLabel = $branchContext['planLabel'];
        $branchSlotsRemaining = $branchLimit === null ? null : max($branchLimit - $branches->count(), 0);

        if ($activeBranch && $activeBranchId === '') {
            session([
                'active_branch_id' => $activeBranch['id'],
                'active_branch_name' => $activeBranch['name'],
            ]);
        }

        return view('Settings.branches', compact(
            'settings',
            'branches',
            'activeBranch',
            'branchLimit',
            'planLabel',
            'branchSlotsRemaining'
        ));
    }
    public function bank_reconciliation()
    {
        $settings = $this->getSettings();
        $banks = collect();
        $reconciliations = collect();
        $recentImports = collect();
        $summary = [
            'bank_count' => 0,
            'matched_count' => 0,
            'mismatch_count' => 0,
            'difference_total' => 0.0,
        ];

        if (Schema::hasTable('banks')) {
            $banks = Bank::query()->orderBy('name')->get();
        }

        $accounts = collect();
        if (Schema::hasTable('accounts')) {
            $accounts = Account::query()
                ->where('is_active', true)
                ->where('type', Account::TYPE_ASSET)
                ->orderBy('name')
                ->get();
        }

        if ($banks->isNotEmpty()) {
            $reconciliations = $banks->map(function (Bank $bank) use ($accounts) {
                $account = $this->resolveBankLedgerAccount($bank, $accounts);
                $bookBalance = $account
                    ? (float) $account->calculateBalance()
                    : 0.0;
                $bankBalance = (float) ($bank->balance ?? 0);
                $difference = round($bankBalance - $bookBalance, 2);

                $lastTransaction = null;
                if ($account && Schema::hasTable('transactions')) {
                    $lastTransaction = Transaction::query()
                        ->where('account_id', $account->id)
                        ->latest('transaction_date')
                        ->value('transaction_date');
                }

                return [
                    'bank' => $bank,
                    'account' => $account,
                    'bank_balance' => $bankBalance,
                    'book_balance' => $bookBalance,
                    'difference' => $difference,
                    'is_matched' => $account !== null,
                    'is_balanced' => abs($difference) < 0.01,
                    'last_transaction_date' => $lastTransaction,
                ];
            });

            $summary = [
                'bank_count' => $reconciliations->count(),
                'matched_count' => $reconciliations->where('is_matched', true)->count(),
                'mismatch_count' => $reconciliations->reject(fn ($item) => $item['is_balanced'])->count(),
                'difference_total' => (float) $reconciliations->sum('difference'),
            ];
        }

        if (Schema::hasTable('bank_statement_imports')) {
            $recentImports = BankStatementImport::query()
                ->with('bank')
                ->latest()
                ->limit(8)
                ->get();
        }

        return view('Settings.bank-reconciliation', compact('settings', 'banks', 'reconciliations', 'summary', 'recentImports'));
    }

    public function bankStatementImports(Request $request)
    {
        $settings = $this->getSettings();
        $banks = Schema::hasTable('banks')
            ? Bank::query()->orderBy('name')->get()
            : collect();

        $imports = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve());
        $selectedImport = null;
        $selectedLines = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve());
        $selectedAccount = null;
        $selectedBank = null;
        $statusSummary = [
            'total' => 0,
            'matched' => 0,
            'unmatched' => 0,
        ];

        if (Schema::hasTable('bank_statement_imports')) {
            $importsQuery = BankStatementImport::query()
                ->with('bank')
                ->withCount('lines')
                ->latest();

            if ($request->filled('bank_id')) {
                $importsQuery->where('bank_id', (int) $request->input('bank_id'));
            }

            if ($request->filled('date_from')) {
                $importsQuery->whereDate('created_at', '>=', $request->input('date_from'));
            }

            if ($request->filled('date_to')) {
                $importsQuery->whereDate('created_at', '<=', $request->input('date_to'));
            }

            $imports = $importsQuery->paginate(\App\Support\PageSize::resolve())->withQueryString();
            $selectedImportId = (int) $request->input('import_id', $imports->first()?->id ?? 0);

            if ($selectedImportId > 0) {
                $selectedImport = BankStatementImport::query()
                    ->with('bank')
                    ->find($selectedImportId);
            }
        }

        if ($selectedImport && Schema::hasTable('bank_statement_lines')) {
            $selectedBank = $selectedImport->bank;
            $assetAccounts = Schema::hasTable('accounts')
                ? Account::query()
                    ->where('is_active', true)
                    ->where('type', Account::TYPE_ASSET)
                    ->orderBy('name')
                    ->get()
                : collect();

            $selectedAccount = $selectedBank ? $this->resolveBankLedgerAccount($selectedBank, $assetAccounts) : null;

            $baseLineQuery = BankStatementLine::query()
                ->where('bank_statement_import_id', $selectedImport->id);

            $statusSummary = [
                'total' => (clone $baseLineQuery)->count(),
                'matched' => (clone $baseLineQuery)->where('status', 'matched')->count(),
                'unmatched' => (clone $baseLineQuery)->where('status', '!=', 'matched')->count(),
            ];

            $lineQuery = BankStatementLine::query()
                ->with(['matchedTransaction.account'])
                ->where('bank_statement_import_id', $selectedImport->id)
                ->orderByDesc('line_date')
                ->orderByDesc('id');

            $status = strtolower(trim((string) $request->input('status', '')));
            if (in_array($status, ['matched', 'unmatched'], true)) {
                if ($status === 'matched') {
                    $lineQuery->where('status', 'matched');
                } else {
                    $lineQuery->where('status', '!=', 'matched');
                }
            }

            $selectedLines = $lineQuery->paginate(\App\Support\PageSize::resolve())->withQueryString();

            $transactionPool = collect();
            if ($selectedAccount && Schema::hasTable('transactions')) {
                $lineDates = $selectedLines->getCollection()
                    ->pluck('line_date')
                    ->filter()
                    ->map(fn ($date) => Carbon::parse($date));

                $transactionQuery = Transaction::query()
                    ->with('account')
                    ->where('account_id', $selectedAccount->id)
                    ->orderByDesc('transaction_date')
                    ->orderByDesc('id');

                if ($lineDates->isNotEmpty()) {
                    $transactionQuery->whereBetween('transaction_date', [
                        $lineDates->min()->copy()->subDays(7)->toDateString(),
                        $lineDates->max()->copy()->addDays(7)->toDateString(),
                    ]);
                }

                $transactionPool = $transactionQuery->limit(400)->get();
            }

            $selectedLines->setCollection(
                $selectedLines->getCollection()->map(function (BankStatementLine $line) use ($transactionPool) {
                    $line->setRelation('suggestedTransactions', $this->suggestTransactionsForStatementLine($line, $transactionPool));
                    return $line;
                })
            );
        }

        return view('Settings.bank-statement-imports', compact(
            'settings',
            'banks',
            'imports',
            'selectedImport',
            'selectedLines',
            'selectedAccount',
            'selectedBank',
            'statusSummary'
        ));
    }
    public function manual_journal()
    {
        $settings = $this->getSettings();
        $accounts = collect();
        $recentJournalGroups = collect();

        if (Schema::hasTable('accounts')) {
            $accounts = Account::query()
                ->where('is_active', true)
                ->orderByRaw("CASE type WHEN 'Asset' THEN 1 WHEN 'Liability' THEN 2 WHEN 'Equity' THEN 3 WHEN 'Revenue' THEN 4 WHEN 'Expense' THEN 5 ELSE 6 END")
                ->orderBy('code')
                ->get();
        }

        if (Schema::hasTable('transactions')) {
            $recentJournalGroups = Transaction::query()
                ->with('account')
                ->where('transaction_type', Transaction::TYPE_JOURNAL)
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit(60)
                ->get()
                ->groupBy(fn ($entry) => (int) ($entry->related_id ?: $entry->id))
                ->take(12);
        }

        return view('Settings.manual-journal', compact('settings', 'accounts', 'recentJournalGroups'));
    }
    public function tax_rates()
    {
        $defaultTaxes = [
            ['Id' => 1, 'Name' => 'VAT', 'TaxRate' => '7.5%', 'Status' => 'Enabled', 'StatusId' => 'tax_rate_1'],
            ['Id' => 2, 'Name' => 'Sales Tax', 'TaxRate' => '5%', 'Status' => 'Enabled', 'StatusId' => 'tax_rate_2'],
            ['Id' => 3, 'Name' => 'Service Tax', 'TaxRate' => '10%', 'Status' => 'Enabled', 'StatusId' => 'tax_rate_3'],
        ];

        $taxes = $this->getJsonSettingArray('tax_rates_json', $defaultTaxes);

        return view('Settings.tax-rates', [
            'settings' => $this->getSettings(),
            'taxes' => $taxes,
        ]);
    }
    public function template_invoice() { return view('Settings.template-invoice', ['settings' => $this->getSettings()]); }
    public function custom_filed()
    {
        $customFields = collect($this->getJsonSettingArray('custom_fields_json'));

        return view('Settings.custom-filed', [
            'settings' => $this->getSettings(),
            'customFields' => $customFields,
        ]);
    }
    public function emailtemplate()
    {
        $defaultTemplates = [
            ['id' => 1, 'title' => 'Email Verification', 'subject' => 'Verify your email address', 'content' => 'Welcome! Please verify your email address.'],
            ['id' => 2, 'title' => 'Welcome Email', 'subject' => 'Welcome to our platform', 'content' => 'Your account has been created successfully.'],
        ];
        $emailTemplates = $this->getJsonSettingArray('email_templates_json', $defaultTemplates);

        return view('Settings.email-template', [
            'settings' => $this->getSettings(),
            'emailTemplates' => $emailTemplates,
        ]);
    }
    public function seosettings()     { return view('Settings.seo-settings', ['settings' => $this->getSettings()]); }
    public function saassettings()    { return view('Settings.saas-settings', ['settings' => $this->getSettings()]); }

    public function ledger_backfill(Request $request)
    {
        return redirect()->back()->with(
            'error',
            'Automatic ledger backfill has been disabled. Post corrections from the original tenant and branch transaction source instead.'
        );
    }

    public function openingBalanceBackfill(Request $request)
    {
        return redirect()->back()->with(
            'error',
            'Automatic opening-balance backfill has been disabled. Opening balances must be corrected within the owning tenant and branch ledger.'
        );
    }

    public function storeChartAccount(Request $request)
    {
        if (!Schema::hasTable('accounts')) {
            return redirect()->back()->with('error', 'Accounts table is not available in this installation.');
        }

        $companyId = (int) (session('current_tenant_id') ?? Auth::user()->company_id ?? 0);
        $userId    = (int) Auth::id();
        $branchId  = (string) session('active_branch_id', '');
        $branchName = (string) session('active_branch_name', '');

        $validated = $request->validate([
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('accounts', 'code')
                    ->where('company_id', $companyId ?: null),
            ],
            'name' => 'required|string|max:191',
            'type' => ['required', Rule::in(Account::typeOptions())],
            'sub_type' => 'nullable|string|max:191',
            'opening_balance' => 'nullable|numeric',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        $validated['sub_type'] = trim((string) ($validated['sub_type'] ?? ''));
        if ($validated['sub_type'] === '') {
            $validated['sub_type'] = null;
        }

        $validated['code'] = trim((string) ($validated['code'] ?? ''));
        if ($validated['code'] === '') {
            $validated['code'] = $this->generateChartAccountCode($validated['type'], $companyId);
        }

        $allowedSubtypes = Account::subtypeOptionsFor($validated['type']);
        if ($validated['sub_type'] === 'Cash & Bank' || ($validated['sub_type'] !== null && !in_array($validated['sub_type'], $allowedSubtypes, true))) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors([
                    'sub_type' => 'Please select a valid sub type for the chosen account type. Use Cash or Bank for payment accounts.',
                ]);
        }

        DB::transaction(function () use ($validated, $companyId, $userId, $branchId, $branchName) {
            $account = Account::create([
                'code'            => $validated['code'],
                'name'            => $validated['name'],
                'type'            => $validated['type'],
                'sub_type'        => $validated['sub_type'] ?? null,
                'opening_balance' => (float) ($validated['opening_balance'] ?? 0),
                'current_balance' => (float) ($validated['opening_balance'] ?? 0),
                'description'     => $validated['description'] ?? null,
                'is_active'       => (bool) ($validated['is_active'] ?? true),
                'company_id'      => $companyId ?: null,
                'user_id'         => $userId ?: null,
                'branch_id'       => $branchId !== '' ? $branchId : null,
                'branch_name'     => $branchName !== '' ? $branchName : null,
            ]);
            \App\Support\LedgerService::postAccountOpeningBalance($account);
        });

        return redirect()->route('chart-of-accounts')->with('success', 'Account added to chart of accounts.');
    }

    public function storeBankStatementImport(Request $request)
    {
        if (!Schema::hasTable('bank_statement_imports') || !Schema::hasTable('bank_statement_lines')) {
            return redirect()->back()->with('error', 'Bank statement import tables are not available yet. Run the latest migrations first.');
        }

        $companyId = (int) (session('current_tenant_id') ?? Auth::user()->company_id ?? 0);
        $userId = (int) Auth::id();
        $activeBranchId = (string) session('active_branch_id', '');
        $activeBranchName = (string) session('active_branch_name', '');

        $validated = $request->validate([
            'bank_id' => ['required', 'integer'],
            'statement_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'currency' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $bank = Bank::query()->findOrFail((int) $validated['bank_id']);

        if ($companyId > 0 && (int) ($bank->company_id ?? 0) > 0 && (int) $bank->company_id !== $companyId) {
            abort(403, 'You are not allowed to import statements for this bank account.');
        }

        $bankBranchId = trim((string) ($bank->branch_id ?? ''));
        $bankBranchName = trim((string) ($bank->branch_name ?? $bank->branch ?? ''));

        if ($activeBranchId !== '' && $bankBranchId !== '' && $bankBranchId !== $activeBranchId) {
            return redirect()->back()->with('error', 'The selected bank account belongs to another branch.');
        }

        $branchId = $bankBranchId !== '' ? $bankBranchId : $activeBranchId;
        $branchName = $bankBranchName !== '' ? $bankBranchName : $activeBranchName;

        $parsed = $this->parseBankStatementCsv($request->file('statement_file')->getRealPath());
        if (empty($parsed['lines'])) {
            return redirect()->back()->with('error', 'No valid statement lines were found in the uploaded CSV.');
        }

        $storedPath = $request->file('statement_file')->store('bank-statements');

        $importId = DB::transaction(function () use ($companyId, $userId, $branchId, $branchName, $validated, $storedPath, $bank, $parsed) {
            $import = BankStatementImport::create([
                'company_id' => $companyId ?: null,
                'user_id' => $userId ?: null,
                'branch_id' => $branchId !== '' ? $branchId : null,
                'branch_name' => $branchName !== '' ? $branchName : null,
                'bank_id' => $bank->id,
                'uploaded_by' => $userId ?: null,
                'source_file_name' => (string) $validated['statement_file']->getClientOriginalName(),
                'stored_file_path' => $storedPath,
                'currency' => strtoupper(trim((string) ($validated['currency'] ?? ''))) ?: null,
                'statement_date_from' => $parsed['date_from'],
                'statement_date_to' => $parsed['date_to'],
                'line_count' => count($parsed['lines']),
                'opening_balance' => $parsed['opening_balance'],
                'closing_balance' => $parsed['closing_balance'],
                'status' => 'imported',
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($parsed['lines'] as $line) {
                BankStatementLine::create([
                    'company_id' => $companyId ?: null,
                    'user_id' => $userId ?: null,
                    'branch_id' => $branchId !== '' ? $branchId : null,
                    'branch_name' => $branchName !== '' ? $branchName : null,
                    'bank_statement_import_id' => $import->id,
                    'bank_id' => $bank->id,
                    'line_date' => $line['line_date'],
                    'description' => $line['description'],
                    'reference' => $line['reference'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'amount' => $line['amount'],
                    'balance' => $line['balance'],
                    'status' => 'unmatched',
                    'raw_row' => $line['raw_row'],
                ]);
            }

            return $import->id;
        });

        return redirect()->route('bank-statement-imports', ['import_id' => $importId])->with('success', 'Bank statement imported successfully. Review and match the imported lines.');
    }

    public function matchBankStatementLine(Request $request, BankStatementLine $line)
    {
        $validated = $request->validate([
            'transaction_id' => ['required', 'integer'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $line->loadMissing('bank', 'import');
        $transaction = Transaction::query()->findOrFail((int) $validated['transaction_id']);

        if ($line->company_id && (int) $line->company_id !== (int) ($transaction->company_id ?? 0)) {
            return redirect()->back()->with('error', 'The selected transaction belongs to another tenant.');
        }

        if ($line->branch_id && trim((string) $line->branch_id) !== trim((string) ($transaction->branch_id ?? ''))) {
            return redirect()->back()->with('error', 'The selected transaction belongs to another branch.');
        }

        $mappedAccount = $line->bank ? $this->resolveBankLedgerAccount($line->bank) : null;
        if ($mappedAccount && (int) $transaction->account_id !== (int) $mappedAccount->id) {
            return redirect()->back()->with('error', 'The selected transaction is not posted to the mapped bank ledger account.');
        }

        $line->update([
            'matched_transaction_id' => $transaction->id,
            'status' => 'matched',
            'matched_at' => now(),
            'matched_by' => $request->user()?->id,
            'review_notes' => $validated['review_notes'] ?? null,
        ]);

        return redirect()->back()->with('success', 'Statement line matched successfully.');
    }

    public function unmatchBankStatementLine(BankStatementLine $line)
    {
        $line->update([
            'matched_transaction_id' => null,
            'status' => 'unmatched',
            'matched_at' => null,
            'matched_by' => null,
        ]);

        return redirect()->back()->with('success', 'Statement line unmatched successfully.');
    }

    private function parseBankStatementCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open the uploaded statement file.');
        }

        $header = null;
        $columnMap = [];
        $lines = [];
        $dates = [];

        while (($row = fgetcsv($handle)) !== false) {
            if ($this->rowIsEmpty($row)) {
                continue;
            }

            if ($header === null) {
                $header = array_map(fn ($value) => trim((string) $value), $row);
                $columnMap = $this->mapStatementColumns($header);
                continue;
            }

            $rawRow = [];
            foreach ($header as $index => $columnName) {
                $rawRow[$columnName !== '' ? $columnName : 'column_' . $index] = isset($row[$index]) ? trim((string) $row[$index]) : null;
            }

            $lineDate = $this->parseStatementDate($this->extractMappedValue($row, $columnMap, 'date'));
            $description = trim((string) $this->extractMappedValue($row, $columnMap, 'description'));
            $reference = trim((string) $this->extractMappedValue($row, $columnMap, 'reference'));
            $debit = $this->parseStatementAmount($this->extractMappedValue($row, $columnMap, 'debit'));
            $credit = $this->parseStatementAmount($this->extractMappedValue($row, $columnMap, 'credit'));
            $amount = $this->parseStatementAmount($this->extractMappedValue($row, $columnMap, 'amount'));
            $balance = $this->parseStatementAmount($this->extractMappedValue($row, $columnMap, 'balance'));

            if ($amount === null) {
                if ($credit !== null && $debit !== null) {
                    $amount = $credit - $debit;
                } elseif ($credit !== null) {
                    $amount = abs($credit);
                } elseif ($debit !== null) {
                    $amount = -abs($debit);
                } else {
                    $amount = 0.0;
                }
            }

            if ($lineDate === null && $description === '' && $reference === '' && abs((float) $amount) < 0.00001 && $balance === null) {
                continue;
            }

            if ($lineDate !== null) {
                $dates[] = $lineDate;
            }

            $lines[] = [
                'line_date' => $lineDate,
                'description' => $description !== '' ? $description : null,
                'reference' => $reference !== '' ? $reference : null,
                'debit' => $debit,
                'credit' => $credit,
                'amount' => round((float) $amount, 2),
                'balance' => $balance,
                'raw_row' => $rawRow,
            ];
        }

        fclose($handle);

        $openingBalance = !empty($lines) ? ($lines[0]['balance'] !== null ? round((float) $lines[0]['balance'] - (float) $lines[0]['amount'], 2) : null) : null;
        $closingBalance = !empty($lines) ? $lines[array_key_last($lines)]['balance'] : null;

        return [
            'lines' => $lines,
            'date_from' => !empty($dates) ? min($dates) : null,
            'date_to' => !empty($dates) ? max($dates) : null,
            'opening_balance' => $openingBalance,
            'closing_balance' => $closingBalance,
        ];
    }

    private function rowIsEmpty(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function mapStatementColumns(array $header): array
    {
        $aliases = [
            'date' => ['date', 'transaction date', 'value date', 'posting date'],
            'description' => ['description', 'details', 'narration', 'transaction details', 'remark', 'remarks'],
            'reference' => ['reference', 'ref', 'transaction ref', 'transaction id', 'document no', 'document'],
            'debit' => ['debit', 'withdrawal', 'money out', 'debits'],
            'credit' => ['credit', 'deposit', 'money in', 'credits'],
            'amount' => ['amount', 'transaction amount'],
            'balance' => ['balance', 'running balance', 'closing balance'],
        ];

        $normalizedHeader = array_map(function ($value) {
            return strtolower(trim(preg_replace('/\s+/', ' ', (string) $value)));
        }, $header);

        $map = [];
        foreach ($aliases as $key => $possibleLabels) {
            foreach ($normalizedHeader as $index => $columnName) {
                if (in_array($columnName, $possibleLabels, true)) {
                    $map[$key] = $index;
                    break;
                }
            }
        }

        return $map;
    }

    private function extractMappedValue(array $row, array $map, string $key): ?string
    {
        if (!array_key_exists($key, $map)) {
            return null;
        }

        $value = $row[$map[$key]] ?? null;

        return $value === null ? null : trim((string) $value);
    }

    private function parseStatementAmount(?string $value): ?float
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $normalized = str_replace([',', ' '], '', $value);
        $negative = false;

        if (str_starts_with($normalized, '(') && str_ends_with($normalized, ')')) {
            $negative = true;
            $normalized = trim($normalized, '()');
        }

        $normalized = preg_replace('/[^0-9.\-]/', '', $normalized);
        if ($normalized === '' || $normalized === '-' || !is_numeric($normalized)) {
            return null;
        }

        $amount = (float) $normalized;

        return round($negative ? -abs($amount) : $amount, 2);
    }

    private function parseStatementDate(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'm-d-Y', 'd M Y', 'd M, Y', 'M d, Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value);
                if ($date !== false) {
                    return $date->toDateString();
                }
            } catch (\Throwable $e) {
            }
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function resolveBankLedgerAccount(Bank $bank, $accounts = null): ?Account
    {
        if (!Schema::hasTable('accounts')) {
            return null;
        }

        $name = strtolower(trim((string) $bank->name));
        if ($name === '') {
            return null;
        }

        $companyId = (int) ($bank->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id);
        $branchId = trim((string) ($bank->branch_id ?? session('active_branch_id')));
        $branchName = trim((string) ($bank->branch_name ?? session('active_branch_name')));
        $accounts ??= Account::withoutGlobalScope('tenant')->ofType(Account::TYPE_ASSET)->active()
            ->where('company_id', $companyId)->whereRaw('LOWER(TRIM(name)) = ?', [$name])->get();

        $matches = $accounts->filter(fn (Account $account) => (int) $account->company_id === $companyId
            && strtolower(trim($account->name)) === $name
            && in_array($account->cashOrBankType(), ['Bank', 'Cash & Bank'], true)
            && $account->matchesAccountingBranch($branchId, $branchName));
        $branchMatches = $matches->reject(fn (Account $account) => $account->isCompanyWide());
        $matches = $branchMatches->isNotEmpty() ? $branchMatches : $matches;

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function syncBankLedgerAccount(Bank $bank, ?string $previousBankName = null): void
    {
        if (!Schema::hasTable('accounts')) {
            return;
        }

        $bankName = trim((string) ($bank->name ?? ''));
        if ($bankName === '') {
            return;
        }

        $companyId = (int) ($bank->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) ($bank->user_id ?? auth()->id() ?? 0);
        $branchId = trim((string) ($bank->branch_id ?? session('active_branch_id', '')));
        $branchName = trim((string) ($bank->branch_name ?? session('active_branch_name', '')));
        $newOpening = (float) ($bank->balance ?? 0);

        $lookup = clone $bank;
        $lookup->name = $previousBankName ?: $bankName;
        $account = $this->resolveBankLedgerAccount($lookup);

        if (!$account) {
            $this->createBankLedgerAccount($bankName, $companyId, $userId, $branchId, $branchName, $newOpening);
            return;
        }

        $payload = ['name' => $bankName];
        $hasTransactions = Transaction::withoutGlobalScope('tenant')->where('account_id', $account->id)->exists();
        if (!$hasTransactions) {
            $payload['opening_balance'] = $newOpening;
            $payload['current_balance'] = $newOpening;
        }

        if (Schema::hasColumn('accounts', 'sub_type') && empty($account->sub_type)) {
            $payload['sub_type'] = 'Bank';
        }
        if (Schema::hasColumn('accounts', 'branch_id') && $branchId !== '' && empty($account->branch_id)) {
            $payload['branch_id'] = $branchId;
        }
        if (Schema::hasColumn('accounts', 'branch_name') && $branchName !== '' && empty($account->branch_name)) {
            $payload['branch_name'] = $branchName;
        }
        if (Schema::hasColumn('accounts', 'is_active')) {
            $payload['is_active'] = true;
        }

        $account->update($payload);
        if (!$hasTransactions) {
            \App\Support\LedgerService::postAccountOpeningBalance($account);
        }
    }

    private function createBankLedgerAccount(
        string $bankName,
        int $companyId,
        int $userId,
        string $branchId,
        string $branchName,
        float $openingBalance
    ): Account {
        $payload = [
            'code' => $this->generateChartAccountCode(Account::TYPE_ASSET, $companyId),
            'name' => $bankName,
            'type' => Account::TYPE_ASSET,
            'sub_type' => 'Bank',
            'opening_balance' => $openingBalance,
            'current_balance' => $openingBalance,
            'description' => 'Auto-created bank ledger account for bank settings sync.',
            'is_active' => true,
        ];

        if ($companyId > 0 && Schema::hasColumn('accounts', 'company_id')) {
            $payload['company_id'] = $companyId;
        }
        if ($userId > 0 && Schema::hasColumn('accounts', 'user_id')) {
            $payload['user_id'] = $userId;
        }
        if ($branchId !== '' && Schema::hasColumn('accounts', 'branch_id')) {
            $payload['branch_id'] = $branchId;
        }
        if ($branchName !== '' && Schema::hasColumn('accounts', 'branch_name')) {
            $payload['branch_name'] = $branchName;
        }

        $account = Account::create($payload);
        \App\Support\LedgerService::postAccountOpeningBalance($account);

        return $account;
    }

    private function suggestTransactionsForStatementLine(BankStatementLine $line, $transactions)
    {
        $lineAmount = round((float) ($line->amount ?? 0), 2);
        $lineDate = $line->line_date ? Carbon::parse($line->line_date) : null;

        return $transactions
            ->map(function (Transaction $transaction) use ($lineAmount, $lineDate) {
                $transactionImpact = round((float) $transaction->debit - (float) $transaction->credit, 2);
                $sameAmount = abs($transactionImpact - $lineAmount) < 0.01;
                $sameAbsoluteAmount = abs(abs($transactionImpact) - abs($lineAmount)) < 0.01;
                $daysAway = $lineDate ? abs(Carbon::parse($transaction->transaction_date)->diffInDays($lineDate)) : 999;
                $score = ($sameAmount ? 100 : 0) + ($sameAbsoluteAmount ? 35 : 0) + max(0, 15 - min($daysAway, 15));

                return [
                    'transaction' => $transaction,
                    'score' => $score,
                    'impact' => $transactionImpact,
                    'days_away' => $daysAway,
                ];
            })
            ->filter(fn ($candidate) => $candidate['score'] > 0)
            ->sortByDesc('score')
            ->take(3)
            ->values();
    }

    public function updateChartAccount(Request $request, $id)
    {
        if (!Schema::hasTable('accounts')) {
            return redirect()->back()->with('error', 'Accounts table is not available in this installation.');
        }

        $companyId = (int) (session('current_tenant_id') ?? Auth::user()->company_id ?? 0);

        $account = Account::withoutGlobalScopes()
            ->when($companyId > 0, fn($q) => $q->where('company_id', $companyId))
            ->findOrFail($id);

        $validated = $request->validate([
            'name'            => 'required|string|max:191',
            'sub_type'        => 'nullable|string|max:191',
            'opening_balance' => 'nullable|numeric',
            'description'     => 'nullable|string|max:1000',
            'is_active'       => 'nullable|boolean',
        ]);

        $validated['sub_type'] = trim((string) ($validated['sub_type'] ?? ''));
        if ($validated['sub_type'] === '') {
            $validated['sub_type'] = null;
        }

        // Recompute current_balance: new opening_balance + existing transaction movement
        $newOpening = (float) ($validated['opening_balance'] ?? 0);
        $oldOpening = (float) $account->opening_balance;
        $transactionCount = Transaction::withoutGlobalScope('tenant')->where('account_id', $account->id)->count();

        if ($transactionCount > 0 && abs($newOpening - $oldOpening) >= 0.01) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', 'Opening balance cannot be edited directly after ledger entries exist. Use the Bank Balance Management flow or post a balancing journal entry instead.');
        }

        DB::transaction(function () use ($account, $validated, $newOpening, $oldOpening, $transactionCount) {
            $account->update([
                'name'            => $validated['name'],
                'sub_type'        => $validated['sub_type'],
                'opening_balance' => $newOpening,
                'current_balance' => $account->current_balance - $oldOpening + $newOpening,
                'description'     => $validated['description'] ?? null,
                'is_active'       => (bool) ($validated['is_active'] ?? true),
            ]);
            if ($transactionCount === 0) {
                \App\Support\LedgerService::postAccountOpeningBalance($account);
            }
        });

        return redirect()->route('chart-of-accounts')->with('success', 'Account updated successfully.');
    }

    public function deactivateChartAccount($id)
    {
        if (!Schema::hasTable('accounts')) {
            return redirect()->back()->with('error', 'Accounts table is not available in this installation.');
        }

        $companyId = (int) (session('current_tenant_id') ?? Auth::user()->company_id ?? 0);

        $account = Account::withoutGlobalScopes()
            ->when($companyId > 0, fn($q) => $q->where('company_id', $companyId))
            ->findOrFail($id);

        $account->is_active = false;
        $account->save();

        return redirect()->route('chart-of-accounts')->with('success', "Account \"{$account->name}\" has been deactivated.");
    }

    public function destroyChartAccount($id)
    {
        if (!Schema::hasTable('accounts')) {
            return redirect()->back()->with('error', 'Accounts table is not available in this installation.');
        }

        $companyId = (int) (session('current_tenant_id') ?? Auth::user()->company_id ?? 0);

        $account = Account::withoutGlobalScopes()
            ->when($companyId > 0, fn($q) => $q->where('company_id', $companyId))
            ->findOrFail($id);

        // Search every branch before deciding whether this account can be removed.
        $txnCount = Transaction::withoutGlobalScopes()->where('account_id', $account->id)->count();
        if ($txnCount > 0) {
            $account->is_active = false;
            $account->save();
            $account->delete();

            return redirect()->route('chart-of-accounts')
                ->with('success', "\"{$account->name}\" was removed from the active Chart of Accounts. Its {$txnCount} linked transaction(s) remain preserved in the ledger for accounting integrity.");
        }

        $account->forceDelete();

        return redirect()->route('chart-of-accounts')->with('success', "Account \"{$account->name}\" deleted successfully.");
    }

    private function generateChartAccountCode(string $type, int $companyId = 0): string
    {
        $prefix = match ($type) {
            Account::TYPE_ASSET => 'AST',
            Account::TYPE_LIABILITY => 'LIB',
            Account::TYPE_EQUITY => 'EQT',
            Account::TYPE_REVENUE => 'REV',
            Account::TYPE_EXPENSE => 'EXP',
            default => 'ACC',
        };

        do {
            $code = $prefix . '-' . str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT);

            $exists = Account::withoutGlobalScopes()
                ->where('code', $code)
                ->when($companyId > 0 && Schema::hasColumn('accounts', 'company_id'), function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->exists();
        } while ($exists);

        return $code;
    }

    public function storeBranch(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:191',
            'code' => 'nullable|string|max:50',
            'manager' => 'nullable|string|max:191',
            'phone' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'is_active' => 'nullable|boolean',
        ]);

        $branches = collect($this->getCompanyScopedJsonSettingArray('branches_json'));
        $branchContext = $this->resolveBranchLimitContext();
        $branchLimit = $branchContext['branchLimit'];
        $planLabel = ucfirst(trim((string) $branchContext['planLabel']));

        if ($branchLimit !== null && count(BranchDirectory::unique($branches->all())) >= $branchLimit) {
            $branchLabel = $branchLimit === 1 ? 'branch' : 'branches';
            return redirect()->back()->withInput()->with(
                'error',
                $planLabel . ' plan allows up to ' . $branchLimit . ' ' . $branchLabel . '. Upgrade the plan to add more branches.'
            );
        }

        $name = trim((string) $validated['name']);
        $duplicateByName = $branches->first(function ($branch) use ($name) {
            return BranchDirectory::normalizeName((string) ($branch['name'] ?? ''))
                === BranchDirectory::normalizeName($name);
        });
        if ($duplicateByName) {
            return redirect()->back()->withInput()->with('error', 'A branch with this name already exists.');
        }

        $code = strtoupper(trim((string) ($validated['code'] ?? '')));
        if ($code === '') {
            $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $validated['name']), 0, 4));
            $code = $code !== '' ? $code . '-' . now()->format('Hi') : 'BR-' . now()->format('Hi');
        }

        $branches->push([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'code' => $code,
            'manager' => $validated['manager'] ?? '',
            'phone' => $validated['phone'] ?? '',
            'address' => $validated['address'] ?? '',
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $this->setCompanyScopedJsonSettingArray('branches_json', $branches->all());
        $this->forgetHeaderBranchOptionsCache();

        return redirect()->route('branches.index')->with('success', 'Branch added successfully.');
    }

    public function updateBranch(Request $request, string $branchId)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:191',
            'code' => 'nullable|string|max:50',
            'manager' => 'nullable|string|max:191',
            'phone' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:500',
            'is_active' => 'nullable|boolean',
        ]);

        $branchesCollection = collect($this->getCompanyScopedJsonSettingArray('branches_json'));
        $name = trim((string) $validated['name']);
        $duplicateByName = $branchesCollection->first(function ($branch) use ($branchId, $name) {
            if ((string) ($branch['id'] ?? '') === $branchId) {
                return false;
            }
            return BranchDirectory::normalizeName((string) ($branch['name'] ?? ''))
                === BranchDirectory::normalizeName($name);
        });
        if ($duplicateByName) {
            return redirect()->back()->withInput()->with('error', 'A branch with this name already exists.');
        }

        $branches = $branchesCollection->map(function ($branch) use ($branchId, $validated, $name) {
            if ((string) ($branch['id'] ?? '') !== $branchId) {
                return $branch;
            }

            $branch['name'] = $name;
            $branch['code'] = strtoupper(trim((string) ($validated['code'] ?? $branch['code'] ?? '')));
            $branch['manager'] = $validated['manager'] ?? '';
            $branch['phone'] = $validated['phone'] ?? '';
            $branch['address'] = $validated['address'] ?? '';
            $branch['is_active'] = (bool) ($validated['is_active'] ?? true);

            return $branch;
        })->values();

        $this->setCompanyScopedJsonSettingArray('branches_json', $branches->all());
        $this->forgetHeaderBranchOptionsCache();

        if (session('active_branch_id') === $branchId) {
            $active = $branches->firstWhere('id', $branchId);
            session(['active_branch_name' => $active['name'] ?? '']);
        }

        return redirect()->route('branches.index')->with('success', 'Branch updated successfully.');
    }

    public function destroyBranch(string $branchId)
    {
        $branches = collect($this->getCompanyScopedJsonSettingArray('branches_json'))
            ->reject(fn ($branch) => (string) ($branch['id'] ?? '') === $branchId)
            ->values();

        $this->setCompanyScopedJsonSettingArray('branches_json', $branches->all());
        $this->forgetHeaderBranchOptionsCache();

        if (session('active_branch_id') === $branchId) {
            $nextBranch = $branches->first();
            session([
                'active_branch_id' => $nextBranch['id'] ?? null,
                'active_branch_name' => $nextBranch['name'] ?? null,
            ]);
        }

        return redirect()->route('branches.index')->with('success', 'Branch removed successfully.');
    }

    private function forgetHeaderBranchOptionsCache(): void
    {
        $companyId = (int) (Auth::user()?->company_id ?? 0);
        if ($companyId > 0) {
            Cache::forget('ui:header:branches:v2:' . $companyId);
        }
    }

    public function activateBranch(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|string',
            'redirect_to' => 'nullable|string',
        ]);

        // Handle "All Branches" selection
        if (strtolower(trim((string) $validated['branch_id'])) === 'all') {
            app(ActiveBranchResolver::class)->rememberPostingBranch(Auth::user());
            session(['active_branch_scope' => 'all']);
            $request->session()->forget(['active_branch_id', 'active_branch_name']);
            $request->session()->regenerate(false);
            app(DeviceSessionManager::class)->ensureCurrentSession($request, Auth::user());

            $redirectUrl = $request->input('redirect_to') ?: url()->previous();
            if ($redirectUrl && $this->isSafeRedirectUrl($redirectUrl)) {
                return redirect()->to($this->stripBranchAggregationParams($redirectUrl))
                    ->with('success', 'Now viewing all branches.');
            }
            return redirect()->to(Route::has('workspace.business.dashboard')
                ? route('workspace.business.dashboard')
                : url('/workspace/business/dashboard'))
                ->with('success', 'Now viewing all branches.');
        }

        $branch = app(ActiveBranchResolver::class)->resolveBranchById($validated['branch_id'], Auth::user());

        if (!$branch) {
            return redirect()->back()->with('error', 'Selected branch could not be found.');
        }

        // Clear "all branches" scope and set specific branch
        $request->session()->forget('active_branch_scope');
        session([
            'active_branch_id' => $branch['id'],
            'active_branch_name' => $branch['name'],
        ]);
        app(ActiveBranchResolver::class)->rememberPostingBranch(Auth::user());

        // Regenerate session ID after branch switch to prevent session fixation.
        $request->session()->regenerate(false);
        app(DeviceSessionManager::class)->ensureCurrentSession($request, Auth::user());

        $redirectUrl = $request->input('redirect_to') ?: url()->previous();
        if ($redirectUrl && $this->isSafeRedirectUrl($redirectUrl)) {
            $redirectUrl = $this->stripBranchAggregationParams($redirectUrl);

            // Check if the URL is for a resource that might not exist in the new branch
            if (str_contains($redirectUrl, '/customers/')) {
                return redirect()->route('customers.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/sales/') || str_contains($redirectUrl, '/invoices/')) {
                return redirect()->route('sales.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/suppliers/')) {
                return redirect()->route('suppliers.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/purchases/')) {
                return redirect()->route('purchases.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/products/') || str_contains($redirectUrl, '/inventory/')) {
                return redirect()->route('inventory.Products')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/expenses/')) {
                return redirect()->route('expenses.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/estimates/')) {
                return redirect()->route('estimates.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/payments/')) {
                return redirect()->route('payments.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            } elseif (str_contains($redirectUrl, '/categories/')) {
                return redirect()->route('categories.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
            }
            return redirect()->to($redirectUrl)->with('success', 'Active branch changed to ' . $branch['name'] . '.');
        }

        // Fallback to branches index if redirect_to is not safe
        return redirect()->route('branches.index')->with('success', 'Active branch changed to ' . $branch['name'] . '.');
    }

    /**
     * Verify that a redirect URL is on the same host as this application.
     * Prevents open redirect attacks caused by simple prefix matching.
     */
    private function isSafeRedirectUrl(string $url): bool
    {
        $parsed = parse_url($url);

        // Relative URLs (no host component) are always safe.
        if (!isset($parsed['host'])) {
            return true;
        }

        $appHost = strtolower((string) (parse_url(url('/'), PHP_URL_HOST) ?? ''));
        $targetHost = strtolower($parsed['host']);

        return $targetHost === $appHost;
    }

    private function stripBranchAggregationParams(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return $url;
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        unset($query['all_branches'], $query['branch_scope']);

        if (isset($query['branch_id']) && strtolower(trim((string) $query['branch_id'])) === 'all') {
            unset($query['branch_id']);
        }

        $rebuilt = '';

        if (isset($parts['scheme'])) {
            $rebuilt .= $parts['scheme'] . '://';
        }

        if (isset($parts['host'])) {
            $rebuilt .= $parts['host'];
        }

        if (isset($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }

        $rebuilt .= $parts['path'] ?? '';

        if ($query !== []) {
            $rebuilt .= '?' . http_build_query($query);
        }

        if (isset($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt !== '' ? $rebuilt : $url;
    }

    public function storeManualJournal(Request $request)
    {
        if (!Schema::hasTable('accounts') || !Schema::hasTable('transactions')) {
            return redirect()->back()->with('error', 'Manual journal requires accounts and transactions tables.');
        }

        $validated = $request->validate([
            'transaction_date' => 'required|date',
            'reference' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:1000',
            'inventory_posting_confirmed' => 'nullable|boolean',
            'lines' => 'required|array|min:2',
            'lines.*.account_id' => 'required|exists:accounts,id',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
            'lines.*.memo' => 'nullable|string|max:255',
        ]);

        $lines = collect($validated['lines'])
            ->map(function ($line) {
                return [
                    'account_id' => (int) ($line['account_id'] ?? 0),
                    'debit' => round((float) ($line['debit'] ?? 0), 2),
                    'credit' => round((float) ($line['credit'] ?? 0), 2),
                    'memo' => trim((string) ($line['memo'] ?? '')),
                ];
            })
            ->filter(fn ($line) => $line['account_id'] && ($line['debit'] > 0 || $line['credit'] > 0))
            ->values();

        if ($lines->count() < 2) {
            return redirect()->back()->withInput()->with('error', 'Add at least two journal lines with values.');
        }

        $invalidLine = $lines->first(fn ($line) => $line['debit'] > 0 && $line['credit'] > 0);
        if ($invalidLine) {
            return redirect()->back()->withInput()->with('error', 'Each journal line must be either debit or credit, not both.');
        }

        $totalDebit = round((float) $lines->sum('debit'), 2);
        $totalCredit = round((float) $lines->sum('credit'), 2);

        if ($totalDebit <= 0 || $totalCredit <= 0) {
            return redirect()->back()->withInput()->with('error', 'Journal entry must contain both debit and credit lines.');
        }

        if (abs($totalDebit - $totalCredit) > 0.009) {
            return redirect()->back()->withInput()->with('error', 'Debits and credits must balance before posting.');
        }

        $reference = trim((string) ($validated['reference'] ?? ''));
        if ($reference === '') {
            $reference = 'JRNL-' . now()->format('Ymd-His') . '-' . Str::upper(Str::random(5));
        }

        $companyId = (int) (session('current_tenant_id') ?? $request->user()?->company_id ?? 0);
        $branchId = trim((string) session('active_branch_id', ''));
        $branchName = trim((string) session('active_branch_name', ''));
        if ($branchId === '' && $branchName === '') {
            return redirect()->back()->withInput()->with('error', 'Select an active branch before posting a manual journal.');
        }

        if (preg_match('/^(STK-ADJ-|REV-GL-|PROD-OB-)/i', $reference)) {
            return redirect()->back()->withInput()->withErrors([
                'reference' => 'This reference is reserved for a system-generated inventory or ledger posting. Use a new journal reference; correct stock through Inventory or Purchases.',
            ]);
        }

        DB::transaction(function () use ($validated, $lines, $reference, $request, $companyId, $branchId, $branchName) {
            $transactionColumns = Schema::getColumnListing('transactions');

            $accountIds = $lines->pluck('account_id')->unique();
            $selectedAccounts = Account::withoutGlobalScopes()->whereNull('deleted_at')->where('company_id', $companyId)
                ->whereIn('id', $accountIds)->get(['id', 'name', 'type']);
            if ($companyId <= 0 || $selectedAccounts->count() !== $accountIds->count()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['lines' => 'Select accounts from the active business.']);
            }

            $referenceQuery = DB::table('transactions')
                ->whereRaw('UPPER(TRIM(reference)) = ?', [Str::upper(trim($reference))]);
            if (Schema::hasColumn('transactions', 'company_id')) {
                $referenceQuery->where('company_id', $companyId);
            }
            if (Schema::hasColumn('transactions', 'branch_id')) {
                $branchId === '' ? $referenceQuery->whereNull('branch_id') : $referenceQuery->where('branch_id', $branchId);
            }
            if ($referenceQuery->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'reference' => 'This reference is already recorded for this business and branch. Use a unique journal reference to avoid duplicating a source transaction.',
                ]);
            }

            $touchesInventory = $selectedAccounts->contains(fn ($account) =>
                preg_match('/inventory|stock/i', (string) $account->name)
                || preg_match('/inventory|stock/i', (string) $account->type)
            );
            if ($touchesInventory && !($validated['inventory_posting_confirmed'] ?? false)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'inventory_posting_confirmed' => 'Confirm that you checked the stock count and source records, and that this journal does not duplicate a purchase, sale, or inventory adjustment.',
                ]);
            }
            if ($touchesInventory && mb_strlen(trim((string) ($validated['description'] ?? ''))) < 10) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'description' => 'Add a clear reason of at least 10 characters for a journal that changes Inventory or Stock accounts.',
                ]);
            }

            $journalId = null;
            foreach ($lines as $line) {
                $payload = [
                    'account_id' => $line['account_id'],
                    'transaction_date' => $validated['transaction_date'],
                    'reference' => $reference,
                    'description' => $line['memo'] ?: ($validated['description'] ?? 'Manual journal entry'),
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'balance' => 0,
                    'transaction_type' => Transaction::TYPE_JOURNAL,
                    'related_id' => $journalId,
                    'related_type' => Transaction::class,
                    'user_id' => $request->user()?->id,
                    'company_id' => $companyId ?: null,
                    'branch_id' => $branchId !== '' ? $branchId : null,
                    'branch_name' => $branchName !== '' ? $branchName : null,
                ];

                $transaction = Transaction::create(array_intersect_key($payload, array_flip($transactionColumns)));
                if ($journalId === null) {
                    $journalId = $transaction->id;
                    $transaction->update(['related_id' => $journalId]);
                }
            }
        });

        return redirect()->route('manual-journal')->with('success', 'Manual journal entry posted successfully.');
    }

    public function zeroChartAccountBankBalance(Request $request, $id)
    {
        if (!Schema::hasTable('accounts')) {
            return redirect()->back()->with('error', 'Accounts table is not available in this installation.');
        }

        $this->authorizeBankBalanceManagement();

        $companyId = (int) (session('current_tenant_id') ?? Auth::user()->company_id ?? 0);
        $account = Account::withoutGlobalScopes()
            ->when($companyId > 0, fn ($query) => $query->where('company_id', $companyId))
            ->findOrFail($id);

        $this->ensureAccountInActiveBranch($account);

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'mode' => 'required|in:journal,direct_clear',
        ]);

        $service = app(BankBalanceManagementService::class);

        try {
            if ($validated['mode'] === 'direct_clear') {
                $result = $service->directClear($account, trim((string) $validated['reason']));
                return redirect()->route('chart-of-accounts')->with('success', 'Bank/payment balance cleared safely from reset mode. Old balance: ' . \App\Support\CompactNumber::format((float) ($result['old_balance'] ?? 0), 2) . ', new balance: ' . \App\Support\CompactNumber::format((float) ($result['new_balance'] ?? 0), 2) . '.');
            }

            $result = $service->zeroViaJournal($account, trim((string) $validated['reason']));
            return redirect()->route('chart-of-accounts')->with('success', 'Balancing journal entry posted successfully (' . ($result['reference'] ?? 'n/a') . '). Old balance: ' . \App\Support\CompactNumber::format((float) ($result['old_balance'] ?? 0), 2) . ', new balance: ' . \App\Support\CompactNumber::format((float) ($result['new_balance'] ?? 0), 2) . '.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->withInput()->withErrors($e->errors());
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', 'Bank balance management failed: ' . $e->getMessage());
        }
    }

    public function storeBankReconciliationAdjustment(Request $request)
    {
        if (!Schema::hasTable('banks') || !Schema::hasTable('accounts') || !Schema::hasTable('transactions')) {
            return redirect()->back()->with('error', 'Bank reconciliation requires banks, accounts, and transactions tables.');
        }

        $validated = $request->validate([
            'bank_id' => 'required|exists:banks,id',
            'account_id' => 'required|exists:accounts,id',
            'difference' => 'required|numeric',
            'transaction_date' => 'required|date',
            'memo' => 'nullable|string|max:255',
        ]);

        $difference = round((float) $validated['difference'], 2);
        if (abs($difference) < 0.01) {
            return redirect()->back()->with('success', 'This bank is already fully reconciled.');
        }

        $bank = Bank::query()->findOrFail($validated['bank_id']);
        $bankAccount = Account::query()->findOrFail($validated['account_id']);
        $suspenseAccount = $this->resolveReconciliationSuspenseAccount();

        $reference = 'BREC-' . now()->format('Ymd-His') . '-' . $bank->id;
        $memo = trim((string) ($validated['memo'] ?? ''));
        $description = $memo !== ''
            ? $memo
            : 'Bank reconciliation adjustment for ' . ($bank->name ?: 'Bank Account');
        $branchId = trim((string) ($bank->branch_id ?? session('active_branch_id', '')));
        $branchName = trim((string) ($bank->branch_name ?? session('active_branch_name', '')));
        if ($branchId === '' && $branchName === '') {
            return redirect()->back()->withInput()->with('error', 'A valid branch is required before posting reconciliation adjustments.');
        }

        DB::transaction(function () use ($validated, $difference, $bankAccount, $suspenseAccount, $reference, $description, $request, $branchId, $branchName) {
            $debitToBank = $difference > 0 ? abs($difference) : 0;
            $creditToBank = $difference < 0 ? abs($difference) : 0;

            Transaction::create([
                'account_id' => $bankAccount->id,
                'transaction_date' => $validated['transaction_date'],
                'reference' => $reference,
                'description' => $description,
                'debit' => $debitToBank,
                'credit' => $creditToBank,
                'balance' => 0,
                'transaction_type' => Transaction::TYPE_ADJUSTMENT,
                'related_id' => null,
                'related_type' => null,
                'user_id' => $request->user()?->id,
                'company_id' => $request->user()?->company_id ?? session('current_tenant_id'),
                'branch_id' => $branchId,
                'branch_name' => $branchName,
            ]);

            Transaction::create([
                'account_id' => $suspenseAccount->id,
                'transaction_date' => $validated['transaction_date'],
                'reference' => $reference,
                'description' => $description,
                'debit' => $creditToBank,
                'credit' => $debitToBank,
                'balance' => 0,
                'transaction_type' => Transaction::TYPE_ADJUSTMENT,
                'related_id' => null,
                'related_type' => null,
                'user_id' => $request->user()?->id,
                'company_id' => $request->user()?->company_id ?? session('current_tenant_id'),
                'branch_id' => $branchId,
                'branch_name' => $branchName,
            ]);
        });

        return redirect()->route('bank-reconciliation')->with('success', 'Reconciliation adjustment posted successfully.');
    }

    private function resolveReconciliationSuspenseAccount(): Account
    {
        $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);

        // Use a tenant-specific code so multiple tenants don't collide on the global unique constraint
        $code = $companyId > 0
            ? 'EQT-RECON-SUSPENSE-' . $companyId
            : 'EQT-RECON-SUSPENSE';

        // IMPORTANT: bypass TenantScoped global scope.
        // TenantScoped appends WHERE company_id = ? AND branch_id = ? to every query.
        // The suspense account may have been created without a matching branch_id (NULL),
        // so the scoped SELECT would find nothing → attempt INSERT → 1062 duplicate on code.
        // withoutGlobalScopes() ensures we search by code alone, reliably finding the existing row.
        $existing = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->first();
        if ($existing) {
            return $existing;
        }

        $data = [
            'code' => $code,
            'name' => 'Bank Reconciliation Suspense',
            'type' => Account::TYPE_EQUITY,
            'sub_type' => 'Reconciliation Reserve',
            'description' => 'Temporary balancing account used for bank reconciliation adjustments.',
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active' => true,
        ];

        if ($companyId > 0 && Schema::hasColumn('accounts', 'company_id')) {
            $data['company_id'] = $companyId;
        }

        return Account::forceCreate($data);
    }

    private function bankAccountNumberRules(Request $request, ?Bank $bank = null): array
    {
        $rules = ['nullable', 'string', 'max:100'];
        $unique = Rule::unique('banks', 'account_number');

        if (Schema::hasColumn('banks', 'company_id')) {
            $companyId = $bank
                ? (int) ($bank->company_id ?? 0)
                : (int) (session('current_tenant_id') ?? $request->user()?->company_id ?? 0);

            $unique->where(fn ($query) => $companyId > 0
                ? $query->where('company_id', $companyId)
                : $query->whereNull('company_id'));
        }

        if ($bank) {
            $unique->ignore($bank->id);
        }

        $rules[] = $unique;

        return $rules;
    }

    public function storeBankAccount(Request $request)
    {
        $request->merge([
            'opening_balance' => $this->normalizeDecimalMoneyInput($request->input('opening_balance')),
        ]);

        $validated = $request->validate([
            'bank_name' => 'required|string|max:191',
            'account_number' => $this->bankAccountNumberRules($request),
            'account_holder_name' => 'nullable|string|max:191',
            'branch' => 'nullable|string|max:191',
            'ifsc_code' => 'nullable|string|max:100',
            'opening_balance' => 'nullable|numeric|min:0',
        ]);

        $payload = [
            'name' => $validated['bank_name'],
            'account_number' => $validated['account_number'] ?? null,
            'branch' => $validated['branch'] ?? null,
            'balance' => (float) ($validated['opening_balance'] ?? 0),
        ];

        if (Schema::hasColumn('banks', 'account_holder_name')) {
            $payload['account_holder_name'] = $validated['account_holder_name'] ?? null;
        }
        if (Schema::hasColumn('banks', 'ifsc_code')) {
            $payload['ifsc_code'] = $validated['ifsc_code'] ?? null;
        }
        if (Schema::hasColumn('banks', 'swift_code')) {
            $payload['swift_code'] = $validated['ifsc_code'] ?? null;
        }
        if (Schema::hasColumn('banks', 'company_id')) {
            $payload['company_id'] = session('current_tenant_id') ?? $request->user()?->company_id;
        }
        if (Schema::hasColumn('banks', 'user_id')) {
            $payload['user_id'] = $request->user()?->id;
        }
        if (Schema::hasColumn('banks', 'branch_id')) {
            $payload['branch_id'] = session('active_branch_id');
        }
        if (Schema::hasColumn('banks', 'branch_name')) {
            $payload['branch_name'] = session('active_branch_name');
        }

        DB::transaction(function () use ($payload) {
            $this->syncBankLedgerAccount(Bank::create($payload));
        });

        return redirect()->route('bank-account')->with('success', 'Bank account added successfully.');
    }

    public function updateBankAccount(Request $request, Bank $bank)
    {
        $request->merge([
            'opening_balance' => $this->normalizeDecimalMoneyInput($request->input('opening_balance')),
        ]);

        $validated = $request->validate([
            'bank_name' => 'required|string|max:191',
            'account_number' => $this->bankAccountNumberRules($request, $bank),
            'account_holder_name' => 'nullable|string|max:191',
            'branch' => 'nullable|string|max:191',
            'ifsc_code' => 'nullable|string|max:100',
            'opening_balance' => 'nullable|numeric|min:0',
        ]);

        $payload = [
            'name' => $validated['bank_name'],
            'account_number' => $validated['account_number'] ?? null,
            'branch' => $validated['branch'] ?? null,
            'balance' => (float) ($validated['opening_balance'] ?? 0),
        ];

        if (Schema::hasColumn('banks', 'account_holder_name')) {
            $payload['account_holder_name'] = $validated['account_holder_name'] ?? null;
        }
        if (Schema::hasColumn('banks', 'ifsc_code')) {
            $payload['ifsc_code'] = $validated['ifsc_code'] ?? null;
        }
        if (Schema::hasColumn('banks', 'swift_code')) {
            $payload['swift_code'] = $validated['ifsc_code'] ?? null;
        }

        $oldBankName = (string) ($bank->name ?? '');
        $oldBankBalance = (float) ($bank->balance ?? 0);

        if (abs(((float) $payload['balance']) - $oldBankBalance) >= 0.01) {
            $linkedAccount = $this->resolveBankLedgerAccount($bank);
            if ($linkedAccount && Transaction::withoutGlobalScope('tenant')->where('account_id', $linkedAccount->id)->exists()) {
                return redirect()
                    ->back()
                    ->withInput()
                    ->with('error', 'Opening/payment channel balance cannot be edited directly after ledger entries exist. Use Chart of Accounts → View/Edit Bank Balance for a safe, auditable adjustment.');
            }
        }

        DB::transaction(function () use ($bank, $payload, $oldBankName) {
            $bank->update($payload);
            $this->syncBankLedgerAccount($bank->fresh(), $oldBankName);
        });

        return redirect()->route('bank-account')->with('success', 'Bank account updated successfully.');
    }

    public function destroyBankAccount(Bank $bank)
    {
        DB::transaction(function () use ($bank) {
            $account = $this->resolveBankLedgerAccount($bank);
            $shared = Bank::withoutGlobalScope('tenant')
                ->where('company_id', $bank->company_id)
                ->where('id', '<>', $bank->id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower(trim($bank->name))])
                ->exists();
            $bank->delete();

            if (!$shared && $account?->description === 'Auto-created bank ledger account for bank settings sync.') {
                $account->update(['is_active' => false]);
            }
        });

        return redirect()->route('bank-account')->with('success', 'Bank account deleted successfully.');
    }

    private function authorizeBankBalanceManagement(): void
    {
        $user = Auth::user();
        $allowedRole = $user && ($user->isSuperAdmin() || $user->hasRole('administrator'));
        $allowedPermission = $user?->hasPermissionTo('accounting.bank_reconciliation.edit')
            || $user?->hasPermissionTo('accounting.chart_of_accounts.edit');

        abort_unless($allowedRole || $allowedPermission, 403, 'You are not allowed to manage bank balances.');
    }

    private function ensureAccountInActiveBranch(Account $account): void
    {
        $activeBranchId = trim((string) session('active_branch_id', ''));
        $activeBranchName = trim((string) session('active_branch_name', ''));
        $accountBranchId = trim((string) ($account->branch_id ?? ''));
        $accountBranchName = trim((string) ($account->branch_name ?? ''));

        if ($activeBranchId !== '' && $accountBranchId !== '' && $activeBranchId !== $accountBranchId) {
            abort(403, 'This account belongs to another branch.');
        }

        if ($activeBranchId === '' && $activeBranchName !== '' && $accountBranchName !== '' && strcasecmp($activeBranchName, $accountBranchName) !== 0) {
            abort(403, 'This account belongs to another branch.');
        }
    }

    public function storeTaxRate(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:191',
            'rate' => 'required|string|max:50',
        ]);

        $taxes = $this->getJsonSettingArray('tax_rates_json');
        $maxId = collect($taxes)->max(fn ($item) => (int) ($item['Id'] ?? 0));
        $nextId = $maxId + 1;

        $taxes[] = [
            'Id' => $nextId,
            'Name' => $validated['name'],
            'TaxRate' => $validated['rate'],
            'Status' => 'Enabled',
            'StatusId' => 'tax_rate_' . $nextId,
        ];

        $this->setJsonSettingArray('tax_rates_json', $taxes);

        return redirect()->route('tax-rates')->with('success', 'Tax rate added successfully.');
    }

    public function updateTaxRate(Request $request, int $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:191',
            'rate' => 'required|string|max:50',
        ]);

        $taxes = $this->getJsonSettingArray('tax_rates_json');
        $taxes = collect($taxes)->map(function ($item) use ($id, $validated) {
            if ((int) ($item['Id'] ?? 0) === $id) {
                $item['Name'] = $validated['name'];
                $item['TaxRate'] = $validated['rate'];
            }
            return $item;
        })->values()->all();

        $this->setJsonSettingArray('tax_rates_json', $taxes);

        return redirect()->route('tax-rates')->with('success', 'Tax rate updated successfully.');
    }

    public function destroyTaxRate(int $id)
    {
        $taxes = $this->getJsonSettingArray('tax_rates_json');
        $taxes = collect($taxes)
            ->reject(fn ($item) => (int) ($item['Id'] ?? 0) === $id)
            ->values()
            ->all();

        $this->setJsonSettingArray('tax_rates_json', $taxes);

        return redirect()->route('tax-rates')->with('success', 'Tax rate deleted successfully.');
    }

    public function storeCustomField(Request $request)
    {
        $validated = $request->validate([
            'module' => 'required|string|max:100',
            'label' => 'required|string|max:191',
            'type' => 'required|string|max:50',
            'default_value' => 'nullable|string|max:500',
            'required' => 'nullable|boolean',
        ]);

        $fields = $this->getJsonSettingArray('custom_fields_json');
        $maxId = collect($fields)->max(fn ($item) => (int) ($item['id'] ?? $item['Id'] ?? 0));
        $nextId = $maxId + 1;

        $fields[] = [
            'id' => $nextId,
            'module' => $validated['module'],
            'label' => $validated['label'],
            'type' => $validated['type'],
            'default_value' => $validated['default_value'] ?? '',
            'required' => (int) ($validated['required'] ?? 0),
        ];

        $this->setJsonSettingArray('custom_fields_json', $fields);

        return redirect()->route('custom-filed')->with('success', 'Custom field added successfully.');
    }

    public function updateCustomField(Request $request, int $id)
    {
        $validated = $request->validate([
            'module' => 'required|string|max:100',
            'label' => 'required|string|max:191',
            'type' => 'required|string|max:50',
            'default_value' => 'nullable|string|max:500',
            'required' => 'nullable|boolean',
        ]);

        $fields = $this->getJsonSettingArray('custom_fields_json');
        $fields = collect($fields)->map(function ($item) use ($id, $validated) {
            $itemId = (int) ($item['id'] ?? $item['Id'] ?? 0);
            if ($itemId === $id) {
                $item['id'] = $id;
                $item['module'] = $validated['module'];
                $item['label'] = $validated['label'];
                $item['type'] = $validated['type'];
                $item['default_value'] = $validated['default_value'] ?? '';
                $item['required'] = (int) ($validated['required'] ?? 0);
            }
            return $item;
        })->values()->all();

        $this->setJsonSettingArray('custom_fields_json', $fields);

        return redirect()->route('custom-filed')->with('success', 'Custom field updated successfully.');
    }

    public function destroyCustomField(int $id)
    {
        $fields = $this->getJsonSettingArray('custom_fields_json');
        $fields = collect($fields)
            ->reject(fn ($item) => (int) ($item['id'] ?? $item['Id'] ?? 0) === $id)
            ->values()
            ->all();

        $this->setJsonSettingArray('custom_fields_json', $fields);

        return redirect()->route('custom-filed')->with('success', 'Custom field deleted successfully.');
    }

    public function storeEmailTemplate(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:191',
            'subject' => 'required|string|max:191',
            'content' => 'nullable|string',
        ]);

        $templates = $this->getJsonSettingArray('email_templates_json');
        $maxId = collect($templates)->max(fn ($item) => (int) ($item['id'] ?? 0));
        $nextId = $maxId + 1;

        $templates[] = [
            'id' => $nextId,
            'title' => $validated['title'],
            'subject' => $validated['subject'],
            'content' => $validated['content'] ?? '',
        ];

        $this->setJsonSettingArray('email_templates_json', $templates);

        return redirect()->route('email-template')->with('success', 'Email template added successfully.');
    }

    public function updateEmailTemplate(Request $request, int $id)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:191',
            'subject' => 'required|string|max:191',
            'content' => 'nullable|string',
        ]);

        $templates = $this->getJsonSettingArray('email_templates_json');
        $templates = collect($templates)->map(function ($item) use ($id, $validated) {
            if ((int) ($item['id'] ?? 0) === $id) {
                $item['title'] = $validated['title'];
                $item['subject'] = $validated['subject'];
                $item['content'] = $validated['content'] ?? '';
            }
            return $item;
        })->values()->all();

        $this->setJsonSettingArray('email_templates_json', $templates);

        return redirect()->route('email-template')->with('success', 'Email template updated successfully.');
    }

    public function destroyEmailTemplate(int $id)
    {
        $templates = $this->getJsonSettingArray('email_templates_json');
        $templates = collect($templates)
            ->reject(fn ($item) => (int) ($item['id'] ?? 0) === $id)
            ->values()
            ->all();

        $this->setJsonSettingArray('email_templates_json', $templates);

        return redirect()->route('email-template')->with('success', 'Email template deleted successfully.');
    }
}
