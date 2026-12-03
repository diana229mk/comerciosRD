<?php

namespace App\Services;

use App\Enums\InventoryMovementType;
use App\Models\Branch;
use App\Models\Business;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransferService
{
    /**
     * Crea una transferencia en estado borrador.
     *
     * @param  array<int,array{product_id:string,quantity:float,notes?:?string}>  $items
     */
    public function create(Business $business, string $fromLocationId, string $toLocationId, array $items, ?string $notes = null): StockTransfer
    {
        if ($fromLocationId === $toLocationId) {
            throw new \InvalidArgumentException('La ubicación origen y destino deben ser distintas.');
        }
        if (empty($items)) {
            throw new \InvalidArgumentException('Debe incluir al menos un ítem.');
        }

        return DB::transaction(function () use ($business, $fromLocationId, $toLocationId, $items, $notes) {
            $transfer = StockTransfer::create([
                'business_id' => $business->id,
                'code' => 'TRF-' . strtoupper(Str::random(8)),
                'from_location_id' => $fromLocationId,
                'to_location_id' => $toLocationId,
                'status' => 'borrador',
                'created_by' => auth()->id(),
                'notes' => $notes,
            ]);

            foreach ($items as $it) {
                StockTransferItem::create([
                    'business_id' => $business->id,
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $it['product_id'],
                    'quantity' => $it['quantity'],
                    'received_quantity' => 0,
                    'notes' => $it['notes'] ?? null,
                ]);
            }

            return $transfer->fresh('items');
        });
    }

    /**
     * Marca la transferencia como enviada (salida del origen).
     */
    public function send(StockTransfer $transfer): StockTransfer
    {
        if ($transfer->status !== 'borrador') {
            throw new \RuntimeException('Solo se pueden enviar transferencias en borrador.');
        }

        $transfer->update([
            'status' => 'enviada',
            'sent_by' => auth()->id(),
            'sent_at' => now(),
        ]);

        return $transfer->refresh();
    }

    /**
     * Recibe la transferencia en destino. Si $receivedItems se pasa, actualiza las cantidades recibidas.
     *
     * @param  array<string,float>|null  $receivedItems  [transfer_item_id => qty_recibida]
     */
    public function receive(StockTransfer $transfer, ?array $receivedItems = null): StockTransfer
    {
        if ($transfer->status !== 'enviada') {
            throw new \RuntimeException('Solo se pueden recibir transferencias enviadas.');
        }

        return DB::transaction(function () use ($transfer, $receivedItems) {
            foreach ($transfer->items as $item) {
                $qty = $receivedItems[$item->id] ?? $item->quantity;
                $item->update(['received_quantity' => $qty]);
            }

            $transfer->update([
                'status' => 'recibida',
                'received_by' => auth()->id(),
                'received_at' => now(),
            ]);

            return $transfer->refresh();
        });
    }

    public function cancel(StockTransfer $transfer): StockTransfer
    {
        if ($transfer->status === 'recibida') {
            throw new \RuntimeException('No se puede cancelar una transferencia ya recibida.');
        }
        $transfer->update(['status' => 'cancelada']);

        return $transfer->refresh();
    }

    /**
     * S-08 PR-B · Transferencia inmediata de existencias entre sucursales de
     * la misma empresa: salida en origen + entrada en destino, atómicas.
     * El total consolidado y el costo no cambian.
     *
     * v1: solo propietario/administrador con vista consolidada; productos
     * sin lotes (los lotes de farmacia se transfieren en una fase posterior).
     *
     * @param  array<int,array{product_id:string,quantity:float|int,variant_id?:?string}>  $items
     */
    public function transferBetweenBranches(
        Business $business,
        string $fromBranchId,
        string $toBranchId,
        array $items,
        ?string $notes = null,
    ): StockTransfer {
        if ($fromBranchId === $toBranchId) {
            throw new \InvalidArgumentException('La sucursal origen y destino deben ser distintas.');
        }
        if (empty($items)) {
            throw new \InvalidArgumentException('Debe incluir al menos un ítem.');
        }

        $this->authorizeBranchTransfer($business);

        $branches = Branch::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->whereIn('id', [$fromBranchId, $toBranchId])
            ->count();
        if ($branches !== 2) {
            throw new \InvalidArgumentException('Ambas sucursales deben estar activas y pertenecer a la empresa.');
        }

        return DB::transaction(function () use ($business, $fromBranchId, $toBranchId, $items, $notes): StockTransfer {
            $transfer = new StockTransfer([
                'code' => 'TRS-'.strtoupper(Str::random(8)),
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
                'status' => 'recibida',
                'created_by' => auth()->id(),
                'sent_by' => auth()->id(),
                'received_by' => auth()->id(),
                'sent_at' => now(),
                'received_at' => now(),
                'notes' => $notes,
            ]);
            $transfer->business_id = $business->id;
            $transfer->save();

            foreach ($items as $it) {
                $qty = round(abs((float) ($it['quantity'] ?? 0)), 3);
                if ($qty <= 0) {
                    throw new \InvalidArgumentException('La cantidad debe ser mayor que cero.');
                }

                /** @var Product $product */
                $product = Product::withoutBusinessScope()
                    ->where('business_id', $business->id)
                    ->whereKey($it['product_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $product->track_stock) {
                    throw new \RuntimeException("\"{$product->name}\" no controla inventario.");
                }
                if ($product->usesBatches()) {
                    throw new \RuntimeException("\"{$product->name}\" usa lotes; su transferencia entre sucursales aún no está disponible.");
                }

                $variantId = $it['variant_id'] ?? null;
                $variant = null;
                if ($variantId !== null) {
                    $variant = ProductVariant::withoutBusinessScope()
                        ->where('business_id', $business->id)
                        ->where('product_id', $product->id)
                        ->whereKey($variantId)
                        ->lockForUpdate()
                        ->firstOrFail();
                }

                $item = new StockTransferItem([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'quantity' => $qty,
                    'received_quantity' => $qty,
                ]);
                $item->business_id = $business->id;
                $item->save();

                $total = (float) ($variant ? $variant->stock : $product->stock);

                foreach ([
                    [InventoryMovementType::TransferOut, $fromBranchId],
                    [InventoryMovementType::TransferIn, $toBranchId],
                ] as [$type, $branchId]) {
                    $movement = new InventoryMovement([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'type' => $type,
                        'quantity' => $qty,
                        'stock_after' => $total,
                        'unit_cost' => $variant?->cost ?? $product->cost,
                        'reason' => 'Transferencia '.$transfer->code,
                        'reference_id' => $transfer->id,
                        'reference_type' => StockTransfer::class,
                        'created_by' => auth()->id(),
                    ]);
                    $movement->business_id = $business->id;
                    $movement->branch_id = $branchId;
                    $movement->save();
                }
            }

            return $transfer->fresh('items');
        });
    }

    private function authorizeBranchTransfer(Business $business): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return; // CLI/jobs: sin restricción de perfil
        }

        $snapshot = app(BranchAccessContext::class)->resolveFor($user, (string) $business->id);
        if ($snapshot->readOnly || ! $snapshot->canSwitchBranches) {
            throw new AuthorizationException('Solo propietarios y administradores pueden transferir entre sucursales.');
        }
    }
}
