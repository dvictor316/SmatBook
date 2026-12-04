<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;

class ReceivingSellingPrice
{
    public const RULE = 'nullable|numeric|min:0|max:999999999999.99';

    public static function canEdit(?User $user): bool
    {
        return $user && ($user->isSuperAdmin()
            || $user->hasRole('administrator')
            || $user->hasPermissionTo('inventory.products.edit'));
    }

    public static function authorize(array $items, ?User $user): void
    {
        foreach ($items as $item) {
            if (isset($item['sales_price']) && $item['sales_price'] !== '') {
                abort_unless(self::canEdit($user), 403, 'You do not have permission to change product sales prices.');

                return;
            }
        }
    }

    public static function apply(Product $product, string|int|float|null $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        // Receiving prices are entered per stock unit, regardless of the purchase pack.
        $price = round((float) $value, 2);
        $schema = app(SchemaColumnCache::class);
        $product->price = $price;
        foreach (['retail_price', 'product_price'] as $column) {
            if ($schema->hasColumn('products', $column)) {
                $product->{$column} = $price;
            }
        }
        if ($product->isDirty()) {
            $product->save();
        }

        if ($schema->hasTable('product_units')) {
            ProductUnit::where('product_id', $product->id)->where('is_base_unit', true)
                ->where(fn ($query) => $query->where('selling_price', '!=', $price)->orWhereNull('selling_price'))
                ->update(['selling_price' => $price]);
        }
    }
}
