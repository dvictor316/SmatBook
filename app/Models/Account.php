<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\TenantScoped;

class Account extends Model
{
    use HasFactory, SoftDeletes, TenantScoped;

    protected $fillable = [
        'code',
        'name',
        'company_id',
        'user_id',
        'branch_id',
        'branch_name',
        'type',
        'sub_type',
        'description',
        'opening_balance',
        'current_balance',
        'is_active',
        'parent_id'
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    /**
     * Account types
     */
    const TYPE_ASSET = 'Asset';
    const TYPE_LIABILITY = 'Liability';
    const TYPE_EQUITY = 'Equity';
    const TYPE_REVENUE = 'Revenue';
    const TYPE_EXPENSE = 'Expense';

    /**
     * Sub-types for Assets
     */
    const SUBTYPE_CURRENT_ASSET = 'Current Asset';
    const SUBTYPE_FIXED_ASSET = 'Fixed Asset';
    const SUBTYPE_INTANGIBLE_ASSET = 'Intangible Asset';

    /**
     * Sub-types for Liabilities
     */
    const SUBTYPE_CURRENT_LIABILITY = 'Current Liability';
    const SUBTYPE_LONG_TERM_LIABILITY = 'Long-term Liability';

    public static function typeOptions(): array
    {
        return [
            self::TYPE_ASSET,
            self::TYPE_LIABILITY,
            self::TYPE_EQUITY,
            self::TYPE_REVENUE,
            self::TYPE_EXPENSE,
        ];
    }

    public static function subtypeOptionsByType(): array
    {
        return [
            self::TYPE_ASSET => [
                self::SUBTYPE_CURRENT_ASSET,
                'Cash',
                'Bank',
                'Cash & Bank',
                'Accounts Receivable',
                'Inventory',
                self::SUBTYPE_FIXED_ASSET,
                self::SUBTYPE_INTANGIBLE_ASSET,
                'Other Asset',
            ],
            self::TYPE_LIABILITY => [
                self::SUBTYPE_CURRENT_LIABILITY,
                'Accounts Payable',
                'Tax Payable',
                'Accrued Liability',
                self::SUBTYPE_LONG_TERM_LIABILITY,
                'Other Liability',
            ],
            self::TYPE_EQUITY => [
                'Owner\'s Equity',
                'Owner\'s Contribution',
                'Capital',
                'Owner\'s Capital',
                'Partner\'s Equity',
                'Share Capital',
                'Retained Earnings',
                'Drawings',
                'Opening Balance Equity',
                'Reconciliation Reserve',
            ],
            self::TYPE_REVENUE => [
                'Sales Revenue',
                'Service Revenue',
                'Other Income',
                'Contra Revenue',
            ],
            self::TYPE_EXPENSE => [
                'Cost of Sales',
                'Operating Expense',
                'Administrative Expense',
                'Selling & Distribution Expense',
                'Payroll Expense',
                'Finance Cost',
                'Tax Expense',
                'Depreciation Expense',
                'Other Expense',
            ],
        ];
    }

    public static function subtypeOptionsFor(?string $type): array
    {
        return self::subtypeOptionsByType()[$type] ?? [];
    }

    public function cashOrBankType(): ?string
    {
        if (strcasecmp((string) $this->type, self::TYPE_ASSET) !== 0) {
            return null;
        }

        $subtype = strtolower(trim((string) $this->sub_type));

        return match ($subtype) {
            'cash', 'cash account' => 'Cash',
            'bank', 'bank account' => 'Bank',
            'cash & bank', 'cash and bank', 'cash/bank' => 'Cash & Bank',
            '', 'current asset', 'other asset' => $this->legacyCashOrBankType(),
            default => null,
        };
    }

    private function legacyCashOrBankType(): ?string
    {
        $name = strtolower((string) $this->name);

        if (str_starts_with((string) $this->description, 'Auto-backfilled bank ledger account')
            || preg_match('/\b(bank|wallet|moniepoint|opay|palmpay|kuda)\b/i', $name)) {
            return 'Bank';
        }

        return preg_match('/\b(cash|petty)\b/i', $name) ? 'Cash' : null;
    }

    public function isCompanyWide(): bool
    {
        return trim((string) $this->branch_id) === '' && trim((string) $this->branch_name) === '';
    }

    public function matchesAccountingBranch(string $branchId, string $branchName): bool
    {
        if ($this->isCompanyWide()) {
            return true;
        }

        $accountBranchId = trim((string) $this->branch_id);
        if ($branchId !== '' && $accountBranchId !== '') {
            return $accountBranchId === $branchId;
        }

        return $branchName !== '' && strcasecmp(trim((string) $this->branch_name), $branchName) === 0;
    }

    /**
     * Get all transactions for this account
     */
    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get parent account
     */
    public function parent()
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    /**
     * Get child accounts
     */
    public function children()
    {
        return $this->hasMany(Account::class, 'parent_id');
    }

    /**
     * Scope for active accounts only
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope for specific account type
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Calculate current balance
     */
    public function calculateBalance($upToDate = null, bool $allBranches = false)
    {
        $query = $this->transactions();
        if ($allBranches) {
            $query->withoutGlobalScope('tenant');
        }
        
        if ($upToDate) {
            $query->where('transaction_date', '<=', $upToDate);
        }

        $debits = $query->sum('debit');
        $credits = $query->sum('credit');

        // Opening balances are stored on the account and also posted as a
        // double-entry journal. Once that journal exists, use the ledger
        // movement alone so the opening amount is not counted twice.
        $openingBalance = (float) ($this->opening_balance ?? 0);
        if ($this->transactions()
            ->when($allBranches, fn ($openingQuery) => $openingQuery->withoutGlobalScope('tenant'))
            ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
            ->where('related_type', self::class)
            ->where('related_id', $this->id)
            ->when($upToDate, fn ($openingQuery) => $openingQuery->where('transaction_date', '<=', $upToDate))
            ->exists()) {
            $openingBalance = 0.0;
        }

        // For Assets and Expenses: Debit increases, Credit decreases
        if (in_array($this->type, [self::TYPE_ASSET, self::TYPE_EXPENSE])) {
            return $openingBalance + $debits - $credits;
        }

        // For Liabilities, Equity, and Revenue: Credit increases, Debit decreases
        return $openingBalance + $credits - $debits;
    }

    /**
     * Update current balance
     */
    public function updateBalance()
    {
        $this->current_balance = $this->calculateBalance();
        $this->save();
    }

    /**
     * Get formatted balance
     */
    public function getFormattedBalanceAttribute()
    {
        return \App\Support\CompactNumber::format($this->current_balance, 2);
    }

    /**
     * Check if account is a debit account
     */
    public function isDebitAccount()
    {
        return in_array($this->type, [self::TYPE_ASSET, self::TYPE_EXPENSE]);
    }

    /**
     * Check if account is a credit account
     */
    public function isCreditAccount()
    {
        return in_array($this->type, [self::TYPE_LIABILITY, self::TYPE_EQUITY, self::TYPE_REVENUE]);
    }

    public function includesCompanyWideRecords(): bool
    {
        return true;
    }
}
