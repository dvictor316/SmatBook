<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\ValidationException;

final class SalesPriceLevelAccess
{
    public const WHOLESALE_PERMISSION = 'sales.pricing.select_wholesale';
    public const SPECIAL_PERMISSION = 'sales.pricing.select_special';

    public static function canSelect(?User $user, string $priceLevel): bool
    {
        return match (strtolower(trim($priceLevel))) {
            'wholesale' => $user?->hasPermissionTo(self::WHOLESALE_PERMISSION) ?? false,
            'special' => $user?->hasPermissionTo(self::SPECIAL_PERMISSION) ?? false,
            default => true,
        };
    }

    public static function assertItemsSelectable(
        array $items,
        ?User $user,
        array $existingItems = [],
        string $levelField = 'price_level'
    ): void {
        foreach ($items as $index => $item) {
            $level = strtolower(trim((string) ($item[$levelField] ?? 'retail')));
            if (self::canSelect($user, $level)) {
                continue;
            }

            $existingItem = $existingItems[$index] ?? null;
            $existingLevel = strtolower(trim((string) data_get($existingItem, $levelField, 'retail')));
            $existingProductId = data_get($existingItem, 'product_id');
            $productId = $item['product_id'] ?? $item['id'] ?? null;
            if ($existingLevel === $level && (string) $existingProductId === (string) $productId) {
                continue;
            }

            $label = $level === 'wholesale' ? 'wholesale' : 'special discount';
            throw ValidationException::withMessages([
                "items.{$index}.{$levelField}" => "Your role does not allow selecting the {$label} price level.",
            ]);
        }
    }
}
