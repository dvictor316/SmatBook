<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReclassifyOpeningStockAdjustmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_and_apply_reclassify_confirmed_opening_stock_and_skip_reversed_receipt(): void
    {
        $company = Company::create(['name' => 'Opening stock repair business']);
        $user = User::factory()->create(['company_id' => $company->id]);
        $inventory = Account::create([
            'company_id' => $company->id, 'user_id' => $user->id, 'code' => 'INV-OPENING-REPAIR',
            'name' => 'Inventory', 'type' => Account::TYPE_ASSET, 'sub_type' => 'Inventory',
            'opening_balance' => 0, 'current_balance' => 0, 'is_active' => true,
        ]);
        $adjustments = Account::create([
            'company_id' => $company->id, 'user_id' => $user->id, 'code' => 'EXP-OPENING-REPAIR',
            'name' => 'Inventory Adjustments', 'type' => Account::TYPE_EXPENSE, 'sub_type' => 'Other Expense',
            'opening_balance' => 0, 'current_balance' => 0, 'is_active' => true,
        ]);
        $openingEquity = Account::create([
            'company_id' => $company->id, 'user_id' => $user->id, 'code' => 'SYS-OPENING-EQUITY-00001',
            'name' => 'Opening Balance Equity', 'type' => Account::TYPE_EQUITY, 'sub_type' => 'Opening Balance Equity',
            'opening_balance' => 0, 'current_balance' => 0, 'is_active' => true,
        ]);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'user_id' => $user->id, 'name' => 'Opening Rice',
            'sku' => 'OPENING-RICE-REPAIR', 'price' => 20, 'purchase_price' => 10,
            'stock' => 25, 'stock_quantity' => 25, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $firstMovementId = $this->createStockInAdjustment($company->id, $user->id, $productId, 20, $inventory, $adjustments);
        $laterMovementId = $this->createStockInAdjustment($company->id, $user->id, $productId, 5, $inventory, $adjustments);
        $reversedProductId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'user_id' => $user->id, 'name' => 'Reversed Rice',
            'sku' => 'REVERSED-RICE-REPAIR', 'price' => 20, 'purchase_price' => 10,
            'stock' => 0, 'stock_quantity' => 0, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $reversedMovementId = $this->createStockInAdjustment(
            $company->id,
            $user->id,
            $reversedProductId,
            3,
            $inventory,
            $adjustments
        );
        $reversedMovement = DB::table('inventory_history')->where('id', $reversedMovementId)->first();
        DB::table('inventory_history')->insert([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'product_id' => $reversedProductId,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'type' => 'out',
            'quantity' => 3,
            'reference' => $reversedMovement->reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('ledger:reclassify-opening-stock-adjustments', [
            'company' => (string) $company->id,
        ])->expectsOutputToContain('Would reclassify')
            ->expectsOutputToContain('Not initial stock')
            ->expectsOutputToContain('may reverse this receipt')
            ->assertSuccessful();
        $this->assertDatabaseHas('transactions', [
            'reference' => 'STK-ADJ-'.$firstMovementId,
            'transaction_type' => Transaction::TYPE_ADJUSTMENT,
            'account_id' => $adjustments->id,
        ]);

        $this->artisan('ledger:reclassify-opening-stock-adjustments', [
            'company' => (string) $company->id,
            '--include-movement' => [(string) $laterMovementId],
        ])->expectsOutputToContain('PROD-OB-'.$productId.'-STK-'.$laterMovementId)
            ->expectsOutputToContain('250.00 total eligible')
            ->assertSuccessful();

        $this->artisan('ledger:reclassify-opening-stock-adjustments', [
            'company' => (string) $company->id,
            '--include-movement' => [(string) $laterMovementId],
            '--apply' => true,
        ])->assertSuccessful();
        $this->assertDatabaseHas('transactions', [
            'reference' => 'PROD-OB-'.$productId,
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'account_id' => $openingEquity->id,
            'credit' => 200,
        ]);
        $this->assertDatabaseHas('transactions', [
            'reference' => 'PROD-OB-'.$productId,
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'account_id' => $inventory->id,
            'debit' => 200,
        ]);
        $this->assertDatabaseHas('transactions', [
            'reference' => 'PROD-OB-'.$productId.'-STK-'.$laterMovementId,
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'account_id' => $openingEquity->id,
            'credit' => 50,
        ]);
        $this->assertDatabaseHas('transactions', [
            'reference' => 'PROD-OB-'.$productId.'-STK-'.$laterMovementId,
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'account_id' => $inventory->id,
            'debit' => 50,
        ]);
        $this->assertDatabaseHas('transactions', [
            'reference' => 'STK-ADJ-'.$reversedMovementId,
            'transaction_type' => Transaction::TYPE_ADJUSTMENT,
            'account_id' => $adjustments->id,
            'credit' => 30,
        ]);

        $this->artisan('ledger:reclassify-opening-stock-adjustments', [
            'company' => (string) $company->id,
            '--include-movement' => [(string) $laterMovementId],
            '--apply' => true,
        ])->assertSuccessful();
        $this->assertSame(2, DB::table('transactions')->where('reference', 'PROD-OB-'.$productId)->count());
        $this->assertSame(
            2,
            DB::table('transactions')->where('reference', 'PROD-OB-'.$productId.'-STK-'.$laterMovementId)->count()
        );
    }

    private function createStockInAdjustment(
        int $companyId,
        int $userId,
        int $productId,
        float $quantity,
        Account $inventory,
        Account $adjustments
    ): int {
        $reference = 'Manual Adjustment - Headquarters';
        $movementId = DB::table('inventory_history')->insertGetId([
            'company_id' => $companyId,
            'user_id' => $userId,
            'product_id' => $productId,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'type' => 'in',
            'quantity' => $quantity,
            'reference' => $reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $amount = $quantity * 10;
        $purchase = Purchase::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'purchase_no' => 'AUTO-STK-'.$movementId,
            'supplier_id' => null,
            'total_amount' => $amount,
            'tax_amount' => 0,
            'status' => 'received',
        ]);
        PurchaseItem::create([
            'company_id' => $companyId,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'purchase_id' => $purchase->id,
            'product_id' => $productId,
            'qty' => $quantity,
            'unit_price' => 10,
        ]);

        foreach ([
            [$inventory->id, $amount, 0],
            [$adjustments->id, 0, $amount],
        ] as [$accountId, $debit, $credit]) {
            Transaction::create([
                'company_id' => $companyId,
                'user_id' => $userId,
                'account_id' => $accountId,
                'branch_id' => 'hq',
                'branch_name' => 'Headquarters',
                'transaction_date' => now()->toDateString(),
                'reference' => 'STK-ADJ-'.$movementId,
                'description' => 'Stock count adjustment: Opening Rice',
                'debit' => $debit,
                'credit' => $credit,
                'balance' => 0,
                'transaction_type' => Transaction::TYPE_ADJUSTMENT,
                'related_id' => $productId,
                'related_type' => Product::class,
            ]);
        }

        return $movementId;
    }
}
