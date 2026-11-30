<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $company = DB::table('companies')->where('id', 196)->whereNull('deleted_at')->value('name');
        if (strtolower(trim((string) $company)) !== 'blinqit royal success') {
            return;
        }

        $settings = DB::table('settings')->where('key', 'branches_json_company_196')->value('value');
        $branches = collect(json_decode((string) $settings, true) ?: [])
            ->filter(fn ($branch) => !empty($branch['id']) && strtolower(trim((string) ($branch['name'] ?? ''))) === 'headquarters');
        if ($branches->count() !== 1) {
            throw new RuntimeException('Unable to identify BLINQIT’s Headquarters branch for the stock receipt backfill.');
        }

        $branch = [
            'branch_id' => $branches->first()['id'],
            'branch_name' => $branches->first()['name'],
        ];

        DB::transaction(function () use ($branch) {
            DB::table('inventory_history')
                ->where('company_id', 196)
                ->where('branch_id', $branch['branch_id'])
                ->whereRaw("LOWER(TRIM(type)) = 'in'")
                ->where('quantity', '>', 0)
                ->select('id', 'product_id')
                ->chunkById(500, function ($movements) use ($branch) {
                    $references = $movements->keyBy(fn ($movement) => 'AUTO-STK-'.$movement->id);
                    $receipts = DB::table('purchases')->where('company_id', 196)
                        ->whereIn('purchase_no', $references->keys())->get(['id', 'purchase_no', 'branch_id', 'branch_name']);
                    foreach ($receipts as $receipt) {
                        if ((filled($receipt->branch_id) && $receipt->branch_id !== $branch['branch_id'])
                            || (filled($receipt->branch_name) && strcasecmp(trim($receipt->branch_name), $branch['branch_name']) !== 0)) {
                            continue;
                        }

                        $this->assignMissingBranch(DB::table('purchases')->where('id', $receipt->id), $branch);
                        $this->assignMissingBranch(
                            DB::table('purchase_items')->where('purchase_id', $receipt->id)
                                ->where('product_id', $references[$receipt->purchase_no]->product_id)
                                ->where(fn ($owner) => $owner->where('company_id', 196)->orWhereNull('company_id')),
                            $branch
                        );
                    }
                });
        });
    }

    private function assignMissingBranch($query, array $branch): void
    {
        $query->where(fn ($id) => $id->whereRaw("TRIM(COALESCE(branch_id, '')) = ''")->orWhere('branch_id', $branch['branch_id']))
            ->where(fn ($name) => $name->whereRaw("TRIM(COALESCE(branch_name, '')) = ''")
                ->orWhereRaw('LOWER(TRIM(branch_name)) = ?', [strtolower(trim($branch['branch_name']))]))
            ->where(fn ($missing) => $missing->whereRaw("TRIM(COALESCE(branch_id, '')) = ''")
                ->orWhereRaw("TRIM(COALESCE(branch_name, '')) = ''"))
            ->update($branch);
    }

    public function down(): void
    {
        // The stock history provides the branch assignment for the repaired records.
    }
};
