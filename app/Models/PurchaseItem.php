<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\TenantScoped;

class PurchaseItem extends Model
{
    use HasFactory, TenantScoped;

    protected $fillable = [
        'company_id',
        'branch_id',
        'branch_name',
        'purchase_id', 
        'product_id', 
        'qty', 
        'unit_price',
        'unit_discount',
        'line_total',
        'unit',
        'unit_type',
        'conversion_factor',
        'stock_units',
    ];

    protected $casts = [
        'qty' => 'float',
        'unit_price' => 'float',
        'unit_discount' => 'float',
        'line_total' => 'float',
        'conversion_factor' => 'float',
        'stock_units' => 'float',
    ];

    public function getNetAmountAttribute(): float
    {
        if ($this->unit_discount !== null) {
            return (float) $this->line_total;
        }

        return (float) ($this->total_amount ?? $this->amount ?? ($this->line_total ?: $this->qty * $this->unit_price));
    }

    // Link back to the main Purchase
    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    // Link to the Product details
    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
