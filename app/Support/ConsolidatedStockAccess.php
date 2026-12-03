<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Business;
use App\Models\User;
use App\Services\BranchAccessContext;

/**
 * S-08 PR-B · Vistas que leen la existencia consolidada (products.stock):
 * alertas de mínimo, reposición, rotación, analítica y paneles de stock.
 *
 * Solo se muestran a perfiles consolidados (owner, master, admin sin
 * sucursal, accountant) en la vista consolidada, o en empresas con una sola
 * sucursal. Con una sucursal activa o un perfil atado a sucursal se ocultan:
 * mostrarían existencias de otras sucursales y sugerirían decisiones con un
 * saldo que no es el local.
 */
final class ConsolidatedStockAccess
{
    public static function allowed(?Business $business = null): bool
    {
        $user = auth()->user();
        $business ??= self::tenant();

        if (! $user instanceof User || ! $business instanceof Business) {
            return false;
        }

        try {
            $snapshot = app(BranchAccessContext::class)->resolveFor($user, (string) $business->getKey());
        } catch (\Throwable) {
            return false;
        }

        if ($snapshot->canSwitchBranches && ! $snapshot->shouldRestrictReads()) {
            return true;
        }

        // Con una sola sucursal el consolidado coincide con la existencia local.
        return Branch::withoutGlobalScopes()->where('business_id', $business->getKey())->count() <= 1;
    }

    private static function tenant(): ?Business
    {
        try {
            $tenant = filament()->getTenant();
            if ($tenant instanceof Business) {
                return $tenant;
            }
        } catch (\Throwable) {
        }

        $tenant = app()->bound('currentBusiness') ? app('currentBusiness') : null;

        return $tenant instanceof Business ? $tenant : null;
    }
}
