<?php

namespace App\Traits;

use App\Scopes\BranchScope;

/**
 * S-08 — Aísla las lecturas del modelo por sucursal (BranchScope, siempre
 * activo). Ver App\Scopes\BranchScope para las reglas.
 *
 * Modelos: Sale, Order, CashSession, Expense, Purchase, InventoryMovement,
 * ProductBatch, StockCount, StockCountItem y SalesDaily. El catálogo
 * (Product) es común a la empresa.
 */
trait ScopedByBranch
{
    protected static function bootScopedByBranch(): void
    {
        static::addGlobalScope(new BranchScope());
    }
}
