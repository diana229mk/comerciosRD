<?php

namespace App\Traits;

use App\Models\Branch;
use App\Models\Business;
use App\Scopes\BranchScope;
use App\Services\AuthContextResolver;
use App\Services\BranchAccessContext;
use App\Services\BranchAccessSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Fija branch_id al crear operaciones (ventas, caja, gastos, compras, pedidos,
 * movimientos, lotes, conteos).
 *
 * S-08 — falla cerrado. Orden de resolución:
 *  1) branch_id explícito. Si el usuario está atado a una sucursal, debe ser
 *     la suya.
 *  2) Sucursal de la sesión (solo si la sesión es del mismo negocio).
 *  3) Sucursal asignada del usuario autenticado.
 *  4) Si el negocio tiene una sola sucursal activa, esa; si no tiene
 *     ninguna, se crea la "Principal" (toda empresa tiene una).
 *  5) Varias sucursales y ninguna elegida → error: no se crean operaciones
 *     sin sucursal.
 *
 * El perfil de solo lectura (contable consolidado) no puede crear operaciones.
 * branch_id es inmutable al editar.
 */
trait TracksBranch
{
    protected static function bootTracksBranch(): void
    {
        static::creating(function (Model $model): void {
            $snapshot = static::branchSnapshotFor($model);

            if ($snapshot?->readOnly) {
                throw new AuthorizationException('Tu perfil es de solo lectura.');
            }

            $current = $model->getAttribute('branch_id');
            if ($current !== null && $current !== '') {
                if ($snapshot && ! $snapshot->canSwitchBranches
                    && (string) $current !== (string) $snapshot->effectiveBranchId()
                ) {
                    throw new AuthorizationException('No puedes registrar operaciones en otra sucursal.');
                }

                return;
            }

            $branchId = static::resolveCurrentBranchId($model)
                ?? $snapshot?->effectiveBranchId();

            // Opt-in de registros compartidos sin sucursal (hoy sin uso).
            if ($branchId === null && BranchScope::sharesBranchlessRecords($model)) {
                return;
            }

            $branchId ??= static::resolveSoleBranchId($model);

            if ($branchId === null) {
                throw new \DomainException('Selecciona una sucursal antes de registrar esta operación.');
            }

            $model->setAttribute('branch_id', $branchId);
        });

        // Inmutabilidad: branch_id se fija al crear, no se cambia por update
        // (evita "mover" ventas o caja de sucursal por error).
        static::updating(function (Model $model): void {
            if ($model->isDirty('branch_id')) {
                $original = $model->getOriginal('branch_id');
                if ($original !== null && $original !== '') {
                    $model->setAttribute('branch_id', $original);
                }
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * S-08 PR-B — Sucursal operativa para un modelo sin branch_id propio
     * (p. ej. el catálogo): sesión → sucursal del usuario → única activa.
     * Null si es ambigua.
     */
    public static function resolveOperationalBranchId(Model $model): ?string
    {
        return static::resolveCurrentBranchId($model)
            ?? static::branchSnapshotFor($model)?->effectiveBranchId()
            ?? static::resolveSoleBranchId($model);
    }

    /**
     * Contexto del usuario autenticado para el negocio del modelo; null sin
     * usuario (jobs, CLI) o sin negocio.
     */
    protected static function branchSnapshotFor(Model $model): ?BranchAccessSnapshot
    {
        $user = Auth::user();
        $businessId = $model->getAttribute('business_id');

        if (! $user || ! $businessId) {
            return null;
        }

        return app(BranchAccessContext::class)->resolveFor($user, (string) $businessId);
    }

    protected static function resolveCurrentBranchId(Model $model): ?string
    {
        try {
            $modelBusinessId = $model->getAttribute('business_id');
            $sessionBusinessId = session(AuthContextResolver::SESSION_BUSINESS_ID);

            // Sólo confiar en la sesión si es el mismo negocio del modelo.
            if ($modelBusinessId !== null
                && $sessionBusinessId !== null
                && (string) $modelBusinessId !== (string) $sessionBusinessId
            ) {
                return null;
            }

            $branchId = session(AuthContextResolver::SESSION_BRANCH_ID);

            if ($branchId !== null && $branchId !== '') {
                return (string) $branchId;
            }
        } catch (\Throwable) {
            // Sin sesión (jobs, CLI): se resuelve por la sucursal única.
        }

        return null;
    }

    /**
     * Sucursal sin ambigüedad: la única activa del negocio. Un negocio sin
     * sucursales recibe su "Principal".
     */
    protected static function resolveSoleBranchId(Model $model): ?string
    {
        $businessId = $model->getAttribute('business_id');
        if (! $businessId) {
            return null;
        }

        $active = Branch::withoutBusinessScope()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->limit(2)
            ->pluck('id');

        if ($active->count() === 1) {
            return (string) $active->first();
        }

        if ($active->isNotEmpty()) {
            return null;
        }

        $hasAny = Branch::withoutBusinessScope()->where('business_id', $businessId)->exists();
        if ($hasAny) {
            return null;
        }

        $business = Business::withoutGlobalScopes()->find($businessId);

        return $business instanceof Business ? (string) $business->ensureMainBranch()->getKey() : null;
    }
}
