<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * S-08 PR-B — Único escritor de branch_stocks (existencia por sucursal).
 *
 * Lo invocan:
 *  - InventoryMovement al crearse (toda entrada o salida con su sucursal).
 *  - Product/ProductVariant cuando el stock se fija sin movimiento
 *    (alta con stock inicial o edición directa): saldo de apertura.
 *
 * Las salidas que dejarían la sucursal en negativo se rechazan aunque otra
 * sucursal tenga existencias (decisión del responsable: bloquear la venta).
 */
class BranchStockLedger
{
    public function apply(
        string $businessId,
        string $branchId,
        string $productId,
        ?string $variantId,
        float $delta,
        bool $enforceNonNegative = true,
        string $label = '',
    ): float {
        $delta = round($delta, 3);

        return DB::transaction(function () use ($businessId, $branchId, $productId, $variantId, $delta, $enforceNonNegative, $label): float {
            $row = $this->lockRow($businessId, $branchId, $productId, $variantId);
            $current = (float) $row->quantity;

            if (abs($delta) < 0.0005) {
                return $current;
            }

            $new = round($current + $delta, 3);

            if ($enforceNonNegative && $delta < 0 && $new < 0) {
                $name = $label !== '' ? " para \"{$label}\"" : '';

                throw new RuntimeException(
                    "Stock insuficiente en esta sucursal{$name}. Disponible: {$current}, se intentó restar: ".abs($delta).'.'
                );
            }

            DB::table('branch_stocks')
                ->where('id', $row->id)
                ->update(['quantity' => $new, 'updated_at' => now()]);

            return $new;
        });
    }

    public function quantity(string $branchId, string $productId, ?string $variantId = null): float
    {
        return (float) DB::table('branch_stocks')
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->where('variant_key', $variantId ?? '')
            ->value('quantity');
    }

    /**
     * Existencia de varios productos (sin variante) en una sucursal.
     *
     * @param  iterable<string>  $productIds
     * @return Collection<string, float>
     */
    public function quantitiesFor(string $branchId, iterable $productIds): Collection
    {
        $ids = collect($productIds)->map(fn ($id) => (string) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('branch_stocks')
            ->where('branch_id', $branchId)
            ->where('variant_key', '')
            ->whereIn('product_id', $ids)
            ->pluck('quantity', 'product_id')
            ->map(fn ($q) => (float) $q);
    }

    /**
     * Bloquea (o crea) la fila. SELECT … FOR UPDATE primero para no tomar
     * un bloqueo compartido con INSERT IGNORE en el caso habitual.
     */
    private function lockRow(string $businessId, string $branchId, string $productId, ?string $variantId): object
    {
        $key = $variantId ?? '';

        $row = $this->selectForUpdate($branchId, $productId, $key);

        if ($row === null) {
            $belongs = Branch::withoutGlobalScopes()
                ->whereKey($branchId)
                ->where('business_id', $businessId)
                ->exists();

            if (! $belongs) {
                throw new InvalidArgumentException('La sucursal no pertenece al negocio del producto.');
            }

            DB::table('branch_stocks')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'business_id' => $businessId,
                'branch_id' => $branchId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'variant_key' => $key,
                'quantity' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = $this->selectForUpdate($branchId, $productId, $key);
        }

        if ($row === null || (string) $row->business_id !== $businessId) {
            throw new RuntimeException('No se pudo registrar la existencia de la sucursal.');
        }

        return $row;
    }

    private function selectForUpdate(string $branchId, string $productId, string $key): ?object
    {
        return DB::table('branch_stocks')
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->where('variant_key', $key)
            ->lockForUpdate()
            ->first();
    }
}
