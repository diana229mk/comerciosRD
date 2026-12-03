<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S-08 PR-B — Existencia por sucursal.
 *
 *  - branch_stocks: existencia autoritativa por (sucursal, producto, variante).
 *    products.stock y product_variants.stock quedan como total consolidado.
 *    variant_key = '' para productos sin variante (los NULL no cuentan en un
 *    índice único de MySQL).
 *  - stock_transfers: transferencias entre sucursales (from/to_branch_id); las
 *    ubicaciones físicas pasan a ser opcionales.
 *
 * Aditiva y sin backfill: producción arranca con la base vacía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_stocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();
            $table->string('variant_key', 36)->default('');
            $table->decimal('quantity', 15, 3)->default(0);
            $table->timestamps();

            $table->unique(['branch_id', 'product_id', 'variant_key'], 'branch_stocks_branch_product_variant_unique');
            $table->index(['business_id', 'product_id'], 'branch_stocks_biz_product_idx');
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->foreignUuid('from_branch_id')->nullable()->after('to_location_id')
                ->constrained('branches')->restrictOnDelete();
            $table->foreignUuid('to_branch_id')->nullable()->after('from_branch_id')
                ->constrained('branches')->restrictOnDelete();
            $table->uuid('from_location_id')->nullable()->change();
            $table->uuid('to_location_id')->nullable()->change();
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->foreignUuid('variant_id')->nullable()->after('product_id')
                ->constrained('product_variants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variant_id');
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('to_branch_id');
            $table->dropConstrainedForeignId('from_branch_id');
        });

        Schema::dropIfExists('branch_stocks');
    }
};
