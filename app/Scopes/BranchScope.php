<?php

namespace App\Scopes;

use App\Services\AuthContextResolver;
use App\Services\BranchAccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * S-08 — Global scope de aislamiento por sucursal (siempre activo).
 *
 * Aplica cuando hay usuario autenticado y su contexto efectivo tiene una
 * sucursal: personal de local (cajero, vendedor, inventario, supervisor,
 * admin de local) o un owner/admin/contable que eligió una sucursal en el
 * selector. Owner/admin de casa matriz y contable sin sucursal elegida ven
 * el consolidado.
 *
 * Los registros con branch_id NULL NO se comparten: solo aparecen en la
 * vista consolidada. El catálogo (Product) no usa este scope: es común a la
 * empresa y su existencia por sucursal está en branch_stocks (S-08 PR-B).
 *
 * La resolución (business, pivot, rol) se lee de BranchAccessContext
 * (cache request-scoped).
 */
final class BranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $branchId = self::restrictedBranchIdFor($model);

        if ($branchId === null) {
            return;
        }

        $column = $model->getTable().'.branch_id';

        if (self::sharesBranchlessRecords($model)) {
            $builder->where(fn (Builder $q) => $q->where($column, $branchId)->orWhereNull($column));

            return;
        }

        $builder->where($column, $branchId);
    }

    /** Opt-in (hoy sin uso): modelos cuyos registros sin sucursal se comparten. */
    public static function sharesBranchlessRecords(Model $model): bool
    {
        return method_exists($model, 'branchlessRecordsAreShared') && $model->branchlessRecordsAreShared();
    }

    /**
     * Devuelve el branch_id a filtrar, o null si el usuario ve el consolidado
     * (o no hay usuario autenticado: jobs, CLI).
     */
    public static function restrictedBranchIdFor(Model $model): ?string
    {
        if (! Auth::check()) {
            return null;
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $sessionBusinessId = Session::get(AuthContextResolver::SESSION_BUSINESS_ID)
            ?: (app()->bound('currentBusinessId') ? app('currentBusinessId') : null)
            ?: $user->current_business_id;

        if (! $sessionBusinessId) {
            if ($user->is_master_admin) {
                return null;
            }

            throw new AuthorizationException('No se pudo verificar el contexto de sucursal.');
        }

        // El modelo debe pertenecer al mismo negocio que la sesión.
        $modelBusinessId = $model->getAttribute('business_id');
        if ($modelBusinessId !== null && (string) $modelBusinessId !== (string) $sessionBusinessId) {
            throw new AuthorizationException('El registro no pertenece al negocio activo.');
        }

        $snapshot = app(BranchAccessContext::class)->resolveFor($user, (string) $sessionBusinessId);

        return $snapshot->shouldRestrictReads() ? $snapshot->effectiveBranchId() : null;
    }
}
