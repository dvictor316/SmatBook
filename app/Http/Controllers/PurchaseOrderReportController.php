<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\Vendor;
use App\Support\PageSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class PurchaseOrderReportController extends Controller
{
    public function __invoke(Request $request, string $report): View
    {
        $filters = $request->validate([
            'vendor' => ['nullable', 'string', 'max:255'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);

        $receivedReport = $report === 'received';
        $status = DB::raw("LOWER(COALESCE(purchases.status, ''))");
        $orderDate = Schema::hasColumn('purchases', 'purchase_date')
            ? 'COALESCE(purchases.purchase_date, purchases.created_at)'
            : 'purchases.created_at';
        $companyId = $this->scopeContext()['company_id'];
        // The parent order is branch-scoped. Older linked lines and GRNs may have no branch ID.
        $receipts = fn (Builder $query) => $query->withoutGlobalScope('tenant')
            ->where('goods_received_notes.company_id', $companyId)
            ->whereIn('goods_received_notes.status', ['received', 'partially_received', 'accepted']);
        $orderLines = fn (Builder $query) => $query->withoutGlobalScope('tenant')
            ->where(fn (Builder $query) => $query->whereNull('purchase_items.company_id')
                ->orWhere('purchase_items.company_id', $companyId));
        $linesWithReceipts = fn (Builder $query) => $orderLines($query)->where('received_qty', '>', 0);
        $openLines = fn (Builder $query) => $orderLines($query)
            ->whereRaw('ROUND(qty - COALESCE(received_qty, 0), 4) > 0.0001');

        $query = $this->applyTenantBranchScope(Purchase::query())
            ->select('purchases.*')
            ->selectRaw("{$orderDate} as order_date")
            ->where(function (Builder $query) use ($status, $receipts, $linesWithReceipts) {
                $query->where('is_purchase_order', true)->orWhere(function (Builder $legacy) use ($status, $receipts, $linesWithReceipts) {
                    // Older purchases and orders were stored together without a document marker.
                    $legacy->whereNull('is_purchase_order')
                        ->where(fn (Builder $query) => $query->whereNull('purchase_no')
                            ->orWhere(fn (Builder $query) => $query->where('purchase_no', 'not like', 'AUTO-STK-%')
                                ->where('purchase_no', 'not like', 'HIST-INV-%')))
                        ->where(fn (Builder $query) => $query->where('purchase_no', 'like', 'PO-%')
                            ->orWhereIn($status, ['pending', 'draft', 'ordered', 'partially_received'])
                            ->orWhereHas('goodsReceivedNotes', $receipts)
                            ->orWhereHas('items', $linesWithReceipts));
                });
            })
            ->withCount(['items' => $orderLines, 'items as open_lines_count' => $openLines]);

        $supplierNames = $this->applyTenantBranchScope(Supplier::query())->select('id', 'name');
        $query->leftJoinSub($supplierNames, 'report_suppliers', 'report_suppliers.id', '=', 'purchases.supplier_id');
        $vendorName = 'report_suppliers.name';

        if (Schema::hasColumn('purchases', 'vendor_id')) {
            $vendorNames = $this->applyTenantBranchScope(Vendor::query())->select('id', 'name');
            $query->leftJoinSub($vendorNames, 'report_vendors', 'report_vendors.id', '=', 'purchases.vendor_id');
            $vendorName = 'COALESCE(report_suppliers.name, report_vendors.name)';
        }

        $query->selectRaw("{$vendorName} as vendor_name");
        if (filled($filters['vendor'] ?? null)) {
            $query->whereRaw("LOWER({$vendorName}) LIKE ?", ['%'.mb_strtolower(trim($filters['vendor'])).'%']);
        }
        if (! empty($filters['from_date'])) {
            $query->whereDate(DB::raw($orderDate), '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $query->whereDate(DB::raw($orderDate), '<=', $filters['to_date']);
        }

        if ($receivedReport) {
            $query->withMax(['goodsReceivedNotes as latest_receipt_date' => $receipts], 'received_date')
                ->where(fn (Builder $query) => $query
                    ->whereIn($status, ['received', 'completed', 'partially_received'])
                    ->orWhereHas('items', $linesWithReceipts)
                    ->orWhereHas('goodsReceivedNotes', $receipts))
                ->orderBy('vendor_name')
                ->orderByDesc('latest_receipt_date');
        } else {
            $query->whereNotIn($status, ['received', 'completed', 'closed', 'canceled', 'cancelled', 'returned'])
                ->where(fn (Builder $query) => $query->whereHas('items', $openLines)
                    ->orWhereDoesntHave('items', $orderLines));
            $query->with(['items' => function ($relation) use ($openLines) {
                $openLines($relation->getQuery())->with('product');
            }]);
        }

        $orders = $query->orderByDesc('order_date')->orderByDesc('purchases.id')
            ->paginate(PageSize::resolve())->withQueryString();

        return view('Reports.Reports.purchase-orders', compact('orders', 'filters', 'receivedReport'));
    }
}
