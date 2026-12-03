<?php

namespace App\Traits;

use App\Scopes\BranchScope;

/**
 * S-08 — Aísla las lecturas del modelo por sucursal (BranchScope, siempre
 * activo). Ver App\Scopes\BranchScope para las reglas.
 *
 * Modelos: Sale, Order, CashSession, Expense, Purchase, InventoryMovement,
 * ProductBatch, StockCount, StockCountItem, SalesDaily y BranchStock.
 * El catálogo (Product, categorías, clientes, proveedores) es común a la
 * empresa (S-08 PR-B).
 */
trait ScopedByBranch
{
    protected static function bootScopedByBranch(): void
    {
        static::addGlobalScope(new BranchScope());
    }
}
