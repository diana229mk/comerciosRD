<?php

namespace App\Services;

use App\Models\Business;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * FASE H1 — Cache request-scoped del contexto de acceso por sucursal.
 *
 * Antes de H1, cada query de Sale/Order/Expense/CashSession/Purchase (scope
 * S4a) y cada policy check (S4c) hacía:
 *   - 1 SELECT a `businesses` (para leer features)
 *   - 1 SELECT a `user_business` (para leer role + branch_id del pivot)
 *
 * En un dashboard Filament con 15 tablas + widgets = 30-60 round-trips
 * redundantes por request.
 *
 * Este singleton resuelve UNA vez por (user × business) y devuelve un
 * snapshot inmutable. El scope y la policy leen del snapshot.
 *
 * El singleton se limpia:
 *   - Al final de cada request HTTP (Laravel bind por request).
 *   - Manualmente vía `forget($businessId)` cuando el switcher cambia branch
 *     o el resolver rehidrata contexto (ver AuthContextResolver::apply).
 */
class BranchAccessContext
{
    /**
     * S-08: roles que pueden ver el consolidado si no tienen sucursal asignada.
     * Supervisor/encargado quedan atados a su sucursal.
     */
    private const CONSOLIDATED_ROLES = ['owner', 'admin'];

    /** S-08: consolidado de solo lectura, con o sin sucursal asignada. */
    private const READ_ONLY_CONSOLIDATED_ROLES = ['accountant'];

    /**
     * ¿Puede ver el consolidado y elegir sucursal en el selector?
     * Fuente única para BranchAccessContext, AuthContextResolver y BranchSwitcher.
     */
    public static function canConsolidate(bool $isOwnerOrMaster, ?string $role, ?string $assignedBranchId): bool
    {
        if ($isOwnerOrMaster) {
            return true;
        }

        if (in_array($role, self::READ_ONLY_CONSOLIDATED_ROLES, true)) {
            return true;
        }

        return in_array($role, self::CONSOLIDATED_ROLES, true)
            && ($assignedBranchId === null || $assignedBranchId === '');
    }

    public static function isReadOnlyRole(?string $role): bool
    {
        return in_array($role, self::READ_ONLY_CONSOLIDATED_ROLES, true);
    }

    /**
     * Cache por clave "userId:businessId".
     *
     * @var array<string, BranchAccessSnapshot>
     */
    private array $cache = [];

    /**
     * Devuelve el snapshot del usuario para el negocio.
     */
    public function resolveFor(User $user, string $businessId): BranchAccessSnapshot
    {
        $key = $user->getKey().':'.$businessId;

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $this->cache[$key] = $this->build($user, $businessId);

        return $this->cache[$key];
    }

    /**
     * Snapshot del usuario autenticado en el negocio de la sesión, o null si
     * no hay usuario o negocio resuelto (jobs, CLI).
     */
    public function current(): ?BranchAccessSnapshot
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }

        $businessId = session(AuthContextResolver::SESSION_BUSINESS_ID)
            ?: (app()->bound('currentBusinessId') ? app('currentBusinessId') : null)
            ?: $user->current_business_id;

        return $businessId ? $this->resolveFor($user, (string) $businessId) : null;
    }

    /**
     * S-08: datos de alcance empresa (p. ej. cuentas por pagar) solo para
     * quien puede ver el consolidado.
     */
    public static function currentUserCanSeeCompanyWide(): bool
    {
        try {
            return app(self::class)->current()?->canSwitchBranches ?? false;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** S-08: el contable consolidado no crea ni modifica operaciones. */
    public static function currentUserIsReadOnly(): bool
    {
        try {
            return app(self::class)->current()?->readOnly ?? false;
        } catch (AuthorizationException) {
            return true;
        }
    }

    /**
     * Invalida el cache. Sin argumentos, borra todo. Con businessId,
     * borra las entradas de ese negocio para todos los users cacheados.
     */
    public function forget(?string $businessId = null): void
    {
        if ($businessId === null) {
            $this->cache = [];

            return;
        }

        foreach (array_keys($this->cache) as $key) {
            if (str_ends_with($key, ':'.$businessId)) {
                unset($this->cache[$key]);
            }
        }
    }

    /**
     * Cuenta entradas en cache (para tests y monitoreo).
     */
    public function cacheSize(): int
    {
        return count($this->cache);
    }

    private function build(User $user, string $businessId): BranchAccessSnapshot
    {
        /** @var ?Business $business */
        $business = Business::query()->find($businessId);
        if (! $business instanceof Business) {
            throw new AuthorizationException('No se pudo verificar el negocio solicitado.');
        }


        $isOwner = (string) ($business->owner_id ?? '') === (string) $user->getKey();
        $isMasterAdmin = (bool) $user->is_master_admin;

        if (! $isOwner && ! $isMasterAdmin && ! $user->canAccessTenant($business)) {
            throw new AuthorizationException('El usuario no tiene acceso al negocio solicitado.');
        }

        $pivot = null;
        $role = null;
        $branchId = null;

        if (! $isOwner && ! $isMasterAdmin) {
            $pivot = $user->businesses()
                ->where('businesses.id', $businessId)
                ->first()
                ?->pivot;

            if ($pivot) {
                $role = $pivot->role === 'manager' ? 'supervisor' : $pivot->role;
                $branchId = $pivot->branch_id ?? null;
            }
        }

        $isAdmin = $isOwner || $isMasterAdmin || in_array($role, self::CONSOLIDATED_ROLES, true);
        $assignedBranch = $branchId !== null && $branchId !== '' ? (string) $branchId : null;
        $canSwitch = self::canConsolidate($isOwner || $isMasterAdmin, $role, $assignedBranch);
        $readOnly = ! $isOwner && ! $isMasterAdmin && self::isReadOnlyRole($role);

        // S-08: aislamiento siempre activo; sin sucursal asignada no se opera.
        if (! $canSwitch && $assignedBranch === null) {
            throw new AuthorizationException('El usuario no tiene una sucursal asignada.');
        }

        $viewBranchId = null;
        $sessionBranch = session(\App\Services\AuthContextResolver::SESSION_BRANCH_ID);
        if (is_string($sessionBranch) && $sessionBranch !== '') {
            $viewBranchId = $sessionBranch;
        }

        if (! $canSwitch && $assignedBranch) {
            $viewBranchId = $assignedBranch;
        }

        foreach (array_filter([$assignedBranch, $viewBranchId]) as $branchIdToValidate) {
            $branchExists = \App\Models\Branch::withoutBusinessScope()
                ->where('business_id', $businessId)
                ->whereKey($branchIdToValidate)
                ->where('is_active', true)
                ->exists();

            if (! $branchExists) {
                throw new AuthorizationException('La sucursal solicitada no pertenece al negocio o está inactiva.');
            }
        }

        return new BranchAccessSnapshot(
            businessId: $businessId,
            featureEnabled: true,
            isAdmin: $isAdmin,
            role: $isOwner ? 'owner' : ($isMasterAdmin ? 'master_admin' : $role),
            branchId: $assignedBranch,
            viewBranchId: $viewBranchId,
            canSwitchBranches: $canSwitch,
            readOnly: $readOnly,
        );
    }
}
