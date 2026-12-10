<?php

namespace App\Models;

use App\Models\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerWalletTransaction extends Model
{
    use TenantScoped;

    protected $fillable = [
        'company_id',
        'customer_wallet_id',
        'customer_id',
        'branch_id',
        'branch_name',
        'transaction_reference',
        'transaction_type',
        'amount',
        'direction',
        'balance_before',
        'balance_after',
        'payment_method',
        'payment_account_id',
        'source_type',
        'source_id',
        'journal_entry_id',
        'reversal_of_id',
        'idempotency_key',
        'description',
        'transaction_date',
        'status',
        'created_by',
        'approved_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'balance_before' => 'decimal:2',
        'balance_after' => 'decimal:2',
        'transaction_date' => 'datetime',
    ];

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(CustomerWallet::class, 'customer_wallet_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerWalletAllocation::class, 'wallet_transaction_id');
    }
}
