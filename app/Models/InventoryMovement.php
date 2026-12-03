<?php

namespace App\Models;

use App\Enums\InventoryMovementType;
use App\Services\BranchStockLedger;
use App\Traits\BelongsToBusiness;
use App\Traits\ScopedByBranch;
use App\Traits\TracksBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class InventoryMovement extends Model
{
    use BelongsToBusiness;
    use HasUuids;
    use ScopedByBranch;
    use TracksBranch;

    // ==================== TIPOS DE MOVIMIENTO ====================

    public const TYPE_PURCHASE = 'purchase';           // Entrada por compra

    public const TYPE_SALE = 'sale';                   // Salida por venta

    public const TYPE_ADJUSTMENT_IN = 'adjustment_in'; // Ajuste positivo

    public const TYPE_ADJUSTMENT_OUT = 'adjustment_out'; // Ajuste negativo

    public const TYPE_RETURN_IN = 'return_in';         // Devolución de cliente (entrada)

    public const TYPE_RETURN_OUT = 'return_out';       // Devolución a proveedor (salida)

    public const TYPE_TRANSFER_IN = 'transfer_in';     // Entrada desde otra sucursal

    public const TYPE_TRANSFER_OUT = 'transfer_out';   // Salida hacia otra sucursal

    /** @var list<string> */
    public const ENTRY_TYPES = [
        self::TYPE_PURCHASE,
        self::TYPE_ADJUSTMENT_IN,
        self::TYPE_RETURN_IN,
        self::TYPE_TRANSFER_IN,
    ];

    /** @var list<string> */
    public const EXIT_TYPES = [
        self::TYPE_SALE,
        self::TYPE_ADJUSTMENT_OUT,
        self::TYPE_RETURN_OUT,
        self::TYPE_TRANSFER_OUT,
    ];

    protected $fillable = [
        // business_id: lo inyecta BelongsToBusiness
        'product_id',
        'variant_id',
        'type',
        'quantity',
        'stock_after',
        'unit_cost',
        'reason',
        'reference_id',
        'sale_return_operation_id',
        'reference_type',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => InventoryMovementType::class,
            'quantity' => 'decimal:3',
            'stock_after' => 'decimal:3',
            'unit_cost' => 'decimal:2',
        ];
    }

    // ==================== RELACIONES ====================

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'reference_type', 'reference_id');
    }

    // ==================== HELPERS ====================

    /**
     * Verifica si el movimiento es de entrada (aumenta el stock).
     */
    public function isEntry(): bool
    {
        $type = $this->typeValue();

        return in_array($type, self::ENTRY_TYPES, true);
    }

    /**
     * Verifica si el movimiento es de salida (disminuye el stock).
     */
    public function isExit(): bool
    {
        $type = $this->typeValue();

        return in_array($type, self::EXIT_TYPES, true);
    }

    /**
     * Delta de stock de este movimiento (+ entrada / − salida).
     */
    public function stockDelta(): float
    {
        $qty = abs((float) $this->quantity);

        return $this->isEntry() ? $qty : -$qty;
    }

    public function typeValue(): string
    {
        if ($this->type instanceof InventoryMovementType) {
            return $this->type->value;
        }

        return (string) $this->type;
    }

    public function scopeForProduct(Builder $query, string $productId): Builder
    {
        return $query->where('product_id', $productId);
    }

    public function scopeOfType(Builder $query, InventoryMovementType|string $type): Builder
    {
        $value = $type instanceof InventoryMovementType ? $type->value : $type;

        return $query->where('type', $value);
    }

    public function scopeEntries(Builder $query): Builder
    {
        return $query->whereIn('type', self::ENTRY_TYPES);
    }

    public function scopeExits(Builder $query): Builder
    {
        return $query->whereIn('type', self::EXIT_TYPES);
    }

    protected static function booted(): void
    {
        static::creating(function (InventoryMovement $movement): void {
            if (empty($movement->created_by) && auth()->check()) {
                $movement->created_by = auth()->id();
            }

            // Cantidad siempre positiva; el tipo define el sentido
            $movement->quantity = abs((float) $movement->quantity);

            // S-08 PR-B: existencia de la sucursal del movimiento (TracksBranch
            // ya fijó branch_id). Una salida sin existencia local se rechaza
            // antes de insertar.
            $type = $movement->type instanceof InventoryMovementType
                ? $movement->type
                : InventoryMovementType::from((string) $movement->type);

            app(BranchStockLedger::class)->apply(
                businessId: (string) $movement->business_id,
                branchId: (string) $movement->branch_id,
                productId: (string) $movement->product_id,
                variantId: $movement->variant_id ? (string) $movement->variant_id : null,
                delta: $type->stockSign() * (float) $movement->quantity,
                label: (string) (Product::withoutGlobalScopes()->whereKey($movement->product_id)->value('name') ?? ''),
            );
        });

        static::updating(function (InventoryMovement $movement): void {
            if ($movement->isDirty(['product_id', 'variant_id', 'type', 'quantity', 'branch_id'])) {
                throw new \LogicException('Los movimientos de inventario son inmutables; registra un movimiento nuevo.');
            }
        });
    }
}
