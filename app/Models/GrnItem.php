<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GrnItem extends Model
{
    protected $fillable = [
        'grn_id', 'product_id', 'product_name',
        'ordered_quantity', 'received_quantity', 'rejected_quantity',
        'unit_cost', 'total_cost', 'lot_number', 'serial_number', 'serial_numbers', 'expiry_date',
        'purchase_item_id', 'stock_units',
    ];

    protected $casts = [
        'ordered_quantity'  => 'decimal:4',
        'received_quantity' => 'decimal:4',
        'rejected_quantity' => 'decimal:4',
        'unit_cost'         => 'decimal:4',
        'total_cost'        => 'decimal:2',
        'expiry_date'       => 'date',
    ];

    public function grn()
    {
        return $this->belongsTo(GoodsReceivedNote::class, 'grn_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function getSerialNumberAttribute(): ?string
    {
        return $this->attributes['serial_number'] ?? $this->attributes['serial_numbers'] ?? null;
    }
}
