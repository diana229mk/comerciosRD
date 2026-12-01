<?php

namespace App\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * S-08 — Las cuentas por cobrar pertenecen a la sucursal de su venta.
 *
 * Con un contexto restringido a una sucursal solo se ven las CxC cuya venta
 * es de esa sucursal; las CxC manuales (sin venta) quedan en el consolidado.
 * La subconsulta va directa a `sales` para no arrastrar otros scopes de Sale
 * (SoftDeletes) a la capa de integridad de CxC.
 */
final class ReceivableBranchScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $branchId = BranchScope::restrictedBranchIdFor($model);

        if ($branchId === null) {
            return;
        }

        $builder->whereIn($model->getTable().'.sale_id', function ($q) use ($branchId): void {
            $q->select('sales.id')
                ->from('sales')
                ->where('sales.branch_id', $branchId);
        });
    }
}
