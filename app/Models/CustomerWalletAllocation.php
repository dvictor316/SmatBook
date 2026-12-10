<?php

namespace App\Models;

use App\Models\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerWalletAllocation extends Model
{
    use TenantScoped;

    protected $fillable = [
        'company_id',
        'wallet_transaction_id',
        'customer_id',
        'sale_id',
        'amount_allocated',
        'allocation_date',
        'status',
        'created_by',
    ];

    protected $casts = [
        'amount_allocated' => 'decimal:2',
        'allocation_date' => 'datetime',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(CustomerWalletTransaction::class, 'wallet_transaction_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
