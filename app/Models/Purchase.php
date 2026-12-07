<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Traits\TenantScoped;
use Illuminate\Support\Facades\Schema;

class Purchase extends Model
{
    use HasFactory, TenantScoped;

    protected $fillable = [
        'signature_name',
        'signature_image',
        'branch_id',
        'branch_name',
        'purchase_no', 
        'company_id',
        'user_id',
        'supplier_id',
        'vendor_id', 
        'purchase_date',
        'due_date',
        'reference_no',
        'invoice_serial_no',
        'bank_id',      // Added this
        'tax_id',       // Added this
        'total_amount', 
        'tax_amount', 
        'paid_amount',  // Added this based on your tinker output
        'paid_at',      // Added this based on your tinker output
        'notes',
        'status',
        'is_purchase_order',
        'purchase_type',
        'asset_account_id',
    ];

    public function getBranchLabelAttribute(): ?string
    {
        return $this->branch_name ?: null;
    }

    /**
     * Relationship to the Vendor
     */
    public function vendor()
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    /**
     * Relationship to Supplier (current schema)
     */
    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /**
     * Define the relationship to the Bank model
     */
    public function bank()
    {
        return $this->belongsTo(Bank::class, 'bank_id');
    }
    
    /**
     * Define the relationship to the Tax model
     */
    public function tax()
    {
        return $this->belongsTo(TaxCode::class, 'tax_id');
    }

    /**
     * Relationship to the items (Products in this purchase)
     */
    public function items()
    {
        // Note: Ensure your PurchaseItem model exists
        return $this->hasMany(PurchaseItem::class, 'purchase_id');
    }

    /**
     * Relationship to Purchase Returns
     */
    public function returns()
    {
        return $this->hasMany(PurchaseReturn::class, 'purchase_id');
    }

    public function goodsReceivedNotes(): HasMany
    {
        return $this->hasMany(GoodsReceivedNote::class, 'purchase_order_id');
    }

    public function scopeWithPostedPayable($query)
    {
        if (!Schema::hasColumn('purchases', 'is_purchase_order')
            || !Schema::hasTable('goods_received_notes') || !Schema::hasTable('transactions')) {
            return $query;
        }

        $receipts = GoodsReceivedNote::withoutGlobalScopes()->whereNull('deleted_at')->select('id')
            ->whereColumn('goods_received_notes.company_id', 'purchases.company_id')
            ->whereColumn('goods_received_notes.purchase_order_id', 'purchases.id');
        $postings = Transaction::withoutGlobalScopes()->selectRaw('COALESCE(SUM(credit), 0)')
            ->whereNull('deleted_at')->where('transaction_type', Transaction::TYPE_PURCHASE)
            ->whereColumn('transactions.company_id', 'purchases.company_id')
            ->where('purchases.is_purchase_order', true)
            ->where(function ($query) use ($receipts) {
                $query->where(fn ($grn) => $grn->where('related_type', GoodsReceivedNote::class)->whereIn('related_id', $receipts))
                    ->orWhere(fn ($legacy) => $legacy->where('related_type', self::class)->whereColumn('related_id', 'purchases.id'));
            });

        return $query->addSelect(['posted_purchase_payable' => $postings]);
    }

    public function payableAmount(): float
    {
        if (!$this->is_purchase_order || !Schema::hasTable('goods_received_notes') || !Schema::hasTable('transactions')) {
            return round(abs((float) $this->total_amount), 2);
        }

        $posted = $this->posted_purchase_payable ?? self::withoutGlobalScope('tenant')->where('company_id', $this->company_id)
            ->whereKey($this->id)->select('id')->withPostedPayable()->first()?->posted_purchase_payable;

        return round((float) $posted, 2);
    }

    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'purchase_id');
    }
} // Class ends here
