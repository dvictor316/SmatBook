<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Services\DeletedInvoiceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DeletedInvoiceController extends Controller
{
    public function index(Request $request)
    {
        $invoice = trim((string) ($request->validate(['invoice_no' => 'nullable|string|max:100'])['invoice_no'] ?? ''));
        $sales = $this->query($request)
            ->when($invoice !== '', fn ($query) => $query->where('invoice_no', $invoice))
            ->orderByDesc('deleted_at')->orderByDesc('id')
            ->paginate(25, ['id', 'invoice_no', 'customer_name', 'branch_name', 'currency', 'total', 'deleted_at'])
            ->withQueryString();

        return view('Sales.Invoices.deleted', compact('sales', 'invoice'));
    }

    public function show(Request $request, int $id)
    {
        $sale = $this->query($request)->findOrFail($id);
        $snapshot = $sale->deletion_snapshot;
        $items = isset($snapshot['items'])
            ? collect($snapshot['items'])->map(fn (array $item) => (object) $item)
            : DB::table('sale_items')->where('sale_id', $sale->id)->orderBy('id')->get();
        $names = $snapshot['product_names'] ?? DB::table('products')->where('company_id', $sale->company_id)
            ->whereIn('id', $items->pluck('product_id')->filter())->pluck('name', 'id')->all();

        return view('Sales.Invoices.deleted-details', compact('sale', 'snapshot', 'items', 'names'));
    }

    public function restore(Request $request, int $id, DeletedInvoiceService $deletedInvoices)
    {
        $sale = $this->query($request)->findOrFail($id);
        $deletedInvoices->restore($sale);

        Cache::forget('metrics_co_'.$sale->company_id);
        Cache::forget('metrics_co_'.$sale->company_id.'_global');
        if ($sale->branch_id) {
            Cache::forget('metrics_co_'.$sale->company_id.'_branch_'.$sale->branch_id);
        }

        return redirect()->route('sales.invoice.show', $sale->id)->with('success', 'Invoice restored.');
    }

    private function query(Request $request): Builder
    {
        $user = $request->user();
        $companyId = (int) (session('current_tenant_id') ?: $user?->company_id);
        abort_unless($companyId > 0 && $user?->canManageRoles(), 403);

        return Sale::withoutGlobalScopes()
            ->onlyTrashed()
            ->where(function (Builder $query) use ($companyId, $user) {
                $query->where('company_id', $companyId);

                $query->orWhere(function (Builder $legacy) use ($companyId, $user) {
                    $legacy->where(fn (Builder $scope) => $scope
                        ->whereNull('company_id')
                        ->orWhere('company_id', 0));
                    if ($user) {
                        $legacy->where('user_id', $user->id);
                    }
                });
            });
    }
}
