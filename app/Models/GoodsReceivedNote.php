<?php

namespace App\Models;

use App\Models\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\User;

class GoodsReceivedNote extends Model
{
    use SoftDeletes, TenantScoped;

    protected $fillable = [
        'company_id', 'branch_id', 'grn_number', 'purchase_order_id', 'supplier_id',
        'received_date', 'status', 'notes', 'created_by', 'stock_branch_id',
    ];

    protected $casts = [
        'received_date' => 'date',
    ];

    public function company(): BelongsTo        { return $this->belongsTo(Company::class); }
    public function supplier(): BelongsTo       { return $this->belongsTo(Supplier::class); }
    public function purchaseOrder(): BelongsTo  { return $this->belongsTo(Purchase::class, 'purchase_order_id'); }
    public function createdBy(): BelongsTo      { return $this->belongsTo(User::class, 'created_by'); }
    public function items(): HasMany            { return $this->hasMany(GrnItem::class, 'grn_id'); }

    public function receivedValue(): float
    {
        return round((float) $this->items->sum(fn (GrnItem $item) =>
            $item->total_cost ?? round((float) $item->received_quantity * (float) $item->unit_cost, 2)
        ), 2);
    }

    public function scopeForCompany($query, int $companyId) { return $query->where('company_id', $companyId); }
}
