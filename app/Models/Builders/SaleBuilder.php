<?php

namespace App\Models\Builders;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

class SaleBuilder extends Builder
{
    public function delete()
    {
        $sale = $this->getModel();
        $deletedAt = $sale->getQualifiedDeletedAtColumn();

        return $this->whereNull($deletedAt)->update([$deletedAt => $sale->freshTimestampString()]);
    }

    public function forceDelete(): never
    {
        throw new LogicException('Invoices can only be moved to Deleted Invoices.');
    }
}
