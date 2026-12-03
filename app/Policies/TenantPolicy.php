<?php

namespace App\Policies;

use App\Models\Receivable;
use App\Models\User;
use App\Traits\ScopedByBranch;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

abstract class TenantPolicy
{
    use HandlesAuthorization;

    /**
     * S-08: políticas de operaciones y movimientos financieros. El perfil de
     * solo lectura (contable consolidado) no puede crearlos ni modificarlos.
     */
    protected bool $operational = false;

    protected function denyIfReadOnly(User $user, ?string $businessId = null): ?Response
    {
        if (! $this->operational) {
            return null;
        }

        $context = app(\App\Services\BranchAccessContext::class);

        try {
            $snapshot = $businessId
                ? $context->resolveFor($user, $businessId)
                : $context->current();
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            return Response::denyAsNotFound();
        }

        return $snapshot?->readOnly ? Response::deny('Tu perfil es de solo lectura.') : null;
    }

    /**
     * Verifica que el registro pertenezca al negocio actual.
     * Si no pertenece → aborta con 404 (nunca 403).
     */
    protected function denyIfForeignTenant(Model $record): void
    {
        if (method_exists($record, 'assertBelongsToCurrentBusiness')) {
            $record->assertBelongsToCurrentBusiness();
        }
    }

    /**
     * Verifica que el usuario pertenezca al negocio del registro.
     */
    protected function userBelongsToRecordBusiness(User $user, Model $record): bool
    {
        return $user->businesses()
            ->where('businesses.id', $record->business_id)
            ->wherePivot('is_active', true)
            ->exists();
    }

    /**
     * S-08 — Guarda de sucursal en escrituras (update/delete/cancel/…).
     *
     * Aplica a modelos con ScopedByBranch y a cuentas por cobrar (sucursal de
     * su venta; ver Receivable::scopeVisibleInCurrentBranch). Devuelve:
     *   - deny si el perfil es de solo lectura (contable consolidado);
     *   - denyAsNotFound (no filtra existencia) si el contexto está
     *     restringido a una sucursal y el registro es de otra o no tiene
     *     sucursal (los NULL solo existen en el consolidado);
     *   - null si el guard no aplica.
     *
     * NO se aplica a `view()`: las lecturas las limita el global scope.
     * Usa el snapshot cacheado de BranchAccessContext.
     */
    protected function denyIfForeignBranch(User $user, Model $record): ?Response
    {
        $isReceivable = $record instanceof Receivable;
        if (! $isReceivable && ! in_array(ScopedByBranch::class, class_uses_recursive($record), true)) {
            return null;
        }

        $businessId = $record->getAttribute('business_id');
        if (! $businessId) {
            return null;
        }

        $snapshot = app(\App\Services\BranchAccessContext::class)
            ->resolveFor($user, (string) $businessId);

        if ($snapshot->readOnly) {
            return Response::deny('Tu perfil es de solo lectura.');
        }

        if (! $snapshot->shouldRestrictReads()) {
            return null;
        }

        $recordBranchId = $isReceivable
            ? ($record->getAttribute('sale_id')
                ? \Illuminate\Support\Facades\DB::table('sales')->where('id', $record->getAttribute('sale_id'))->value('branch_id')
                : null)
            : $record->getAttribute('branch_id');

        if ($recordBranchId === null || $recordBranchId === '') {
            return \App\Scopes\BranchScope::sharesBranchlessRecords($record) ? null : Response::denyAsNotFound();
        }

        if ((string) $recordBranchId === (string) $snapshot->effectiveBranchId()) {
            return null;
        }

        return Response::denyAsNotFound();
    }

    // ==================== MÉTODOS BASE ====================

    public function viewAny(User $user): bool
    {
        return true; // El Global Scope ya filtra por tenant
    }

    public function view(User $user, Model $record): Response|bool
    {
        $this->denyIfForeignTenant($record);

        return $this->userBelongsToRecordBusiness($user, $record)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        // El trait inyecta business_id automáticamente.
        return $this->denyIfReadOnly($user) === null;
    }

    public function update(User $user, Model $record): Response|bool
    {
        $this->denyIfForeignTenant($record);

        if ($denied = $this->denyIfReadOnly($user, (string) $record->getAttribute('business_id'))) {
            return $denied;
        }

        if ($denied = $this->denyIfForeignBranch($user, $record)) {
            return $denied;
        }

        return $this->userBelongsToRecordBusiness($user, $record)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, Model $record): Response|bool
    {
        $this->denyIfForeignTenant($record);

        if ($denied = $this->denyIfReadOnly($user, (string) $record->getAttribute('business_id'))) {
            return $denied;
        }

        if ($denied = $this->denyIfForeignBranch($user, $record)) {
            return $denied;
        }

        return $this->userBelongsToRecordBusiness($user, $record)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function restore(User $user, Model $record): Response|bool
    {
        $this->denyIfForeignTenant($record);

        if ($denied = $this->denyIfReadOnly($user, (string) $record->getAttribute('business_id'))) {
            return $denied;
        }

        if ($denied = $this->denyIfForeignBranch($user, $record)) {
            return $denied;
        }

        return $this->userBelongsToRecordBusiness($user, $record)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function forceDelete(User $user, Model $record): Response|bool
    {
        $this->denyIfForeignTenant($record);

        if ($denied = $this->denyIfReadOnly($user, (string) $record->getAttribute('business_id'))) {
            return $denied;
        }

        if ($denied = $this->denyIfForeignBranch($user, $record)) {
            return $denied;
        }

        return $this->userBelongsToRecordBusiness($user, $record)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
