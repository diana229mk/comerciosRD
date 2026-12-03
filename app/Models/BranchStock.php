<?php

namespace App\Models;

use App\Traits\BelongsToBusiness;
use App\Traits\ScopedByBranch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * S-08 PR-B — Existencia de un producto (o variante) en una sucursal.
 *
 * Solo la escribe App\Services\BranchStockLedger. products.stock y
 * product_variants.stock son el total consolidado de todas las sucursales.
 */
class BranchStock extends Model
{
    use BelongsToBusiness;
    use HasUuids;
    use ScopedByBranch;

    protected $table = 'branch_stocks';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
