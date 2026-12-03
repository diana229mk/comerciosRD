<?php

namespace Tests\Feature;

use App\Enums\BusinessType;
use App\Enums\InventoryMovementType;
use App\Models\Branch;
use App\Models\Business;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\AuthContextResolver;
use App\Services\BranchAccessContext;
use App\Services\BranchStockLedger;
use App\Services\InventoryService;
use App\Services\TransferService;
use App\Support\ConsolidatedStockAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * S-08 PR-B — existencia por sucursal sobre un catálogo común.
 */
class S08BranchStockTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return array{owner: User, business: Business, a1: Branch, a2: Branch}
     */
    private function company(string $name = 'Empresa Stock'): array
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'name' => $name,
            'type' => BusinessType::Colmado,
            'owner_id' => $owner->id,
            'is_active' => true,
        ]);
        $owner->businesses()->attach($business->id, ['role' => 'owner', 'is_active' => true]);

        $a1 = Branch::withoutBusinessScope()->forceCreate([
            'business_id' => $business->id, 'name' => 'A1', 'is_main' => true, 'is_active' => true,
        ]);
        $a2 = Branch::withoutBusinessScope()->forceCreate([
            'business_id' => $business->id, 'name' => 'A2', 'is_main' => false, 'is_active' => true,
        ]);

        return compact('owner', 'business', 'a1', 'a2');
    }

    private function member(Business $business, string $role, Branch $branch): User
    {
        $user = User::factory()->create();
        $user->businesses()->attach($business->id, [
            'role' => $role,
            'is_active' => true,
            'branch_id' => $branch->id,
        ]);

        return $user;
    }

    private function actAs(User $user, Business $business, ?Branch $sessionBranch = null): void
    {
        Auth::logout();
        $this->actingAs($user);
        session([AuthContextResolver::SESSION_BUSINESS_ID => (string) $business->id]);
        $sessionBranch
            ? session([AuthContextResolver::SESSION_BRANCH_ID => (string) $sessionBranch->id])
            : session()->forget(AuthContextResolver::SESSION_BRANCH_ID);
        app()->instance('currentBusinessId', (string) $business->id);
        app(BranchAccessContext::class)->forget();
    }

    /** Producto con existencia inicial en la sucursal de la sesión. */
    private function product(Business $business, float $stock = 10, string $sku = 'PRB-1'): Product
    {
        return Product::withoutBusinessScope()->forceCreate([
            'business_id' => $business->id,
            'name' => $sku,
            'sku' => $sku,
            'price' => 100,
            'cost' => 60,
            'stock' => $stock,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function sale(Business $business, Branch $branch, string $number): Sale
    {
        return Sale::withoutEvents(fn () => Sale::withoutBusinessScope()->forceCreate([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'status' => 'completada',
            'subtotal' => 100,
            'tax' => 18,
            'total' => 118,
            'sold_at' => now(),
            'sale_number' => $number,
            'number' => $number,
        ]));
    }

    private function stock(Branch $branch, Product $product): float
    {
        return app(BranchStockLedger::class)->quantity((string) $branch->id, (string) $product->id);
    }

    public function test_initial_stock_belongs_to_the_active_branch_and_catalog_is_shared(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);

        $this->assertSame(10.0, $this->stock($a1, $product));
        $this->assertSame(0.0, $this->stock($a2, $product));

        $this->actAs($this->member($business, 'cashier', $a2), $business, $a2);
        $visible = Product::query()->whereKey($product->id)->firstOrFail();
        $this->assertSame(0.0, $visible->stockInBranch());
        $this->assertSame(0.0, $visible->sellableStockHere());
    }

    public function test_sale_deducts_only_its_branch(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);
        app(TransferService::class)->transferBetweenBranches($business, $a1->id, $a2->id, [
            ['product_id' => $product->id, 'quantity' => 4],
        ]);

        $this->actAs($this->member($business, 'cashier', $a1), $business, $a1);
        app(InventoryService::class)->saleOut($product->fresh(), 2, $this->sale($business, $a1, 'PRB-S1'));

        $this->assertSame(4.0, $this->stock($a1, $product));
        $this->assertSame(4.0, $this->stock($a2, $product));
        $this->assertSame(8.0, (float) $product->fresh()->stock);
        $this->assertSame(
            (string) $a1->id,
            (string) InventoryMovement::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('type', InventoryMovementType::Sale->value)
                ->value('branch_id'),
        );
    }

    public function test_sale_without_local_stock_is_blocked_even_if_other_branch_has_stock(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);

        $this->actAs($this->member($business, 'cashier', $a2), $business, $a2);

        try {
            app(InventoryService::class)->saleOut($product->fresh(), 1, $this->sale($business, $a2, 'PRB-S2'));
            $this->fail('La venta sin existencia local debió rechazarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sucursal', $e->getMessage());
        }

        $this->assertSame(10.0, $this->stock($a1, $product));
        $this->assertSame(10.0, (float) $product->fresh()->stock);
        $this->assertSame(0, InventoryMovement::withoutGlobalScopes()->where('product_id', $product->id)->count());
    }

    public function test_transfer_moves_stock_between_branches_and_keeps_the_consolidated_total(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);

        $this->actAs($owner, $business);
        $transfer = app(TransferService::class)->transferBetweenBranches($business, $a1->id, $a2->id, [
            ['product_id' => $product->id, 'quantity' => 3.5],
        ]);

        $this->assertSame('recibida', $transfer->status);
        $this->assertSame(6.5, $this->stock($a1, $product));
        $this->assertSame(3.5, $this->stock($a2, $product));
        $this->assertSame(10.0, (float) $product->fresh()->stock);
        $this->assertSame(
            (float) $product->fresh()->stock,
            (float) DB::table('branch_stocks')->where('product_id', $product->id)->sum('quantity'),
        );

        $this->expectException(\RuntimeException::class);
        app(TransferService::class)->transferBetweenBranches($business, $a2->id, $a1->id, [
            ['product_id' => $product->id, 'quantity' => 4],
        ]);
    }

    public function test_branch_bound_staff_cannot_transfer_between_branches(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);

        $this->actAs($this->member($business, 'manager', $a1), $business, $a1);

        $this->expectException(AuthorizationException::class);
        app(TransferService::class)->transferBetweenBranches($business, $a1->id, $a2->id, [
            ['product_id' => $product->id, 'quantity' => 1],
        ]);
    }

    public function test_transfer_to_another_company_branch_is_rejected(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1] = $this->company();
        ['b' => $foreign] = ['b' => $this->company('Empresa Ajena')['a1']];
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);

        $this->actAs($owner, $business);
        try {
            app(TransferService::class)->transferBetweenBranches($business, $a1->id, $foreign->id, [
                ['product_id' => $product->id, 'quantity' => 1],
            ]);
            $this->fail('La transferencia a otra empresa debió rechazarse.');
        } catch (\InvalidArgumentException) {
            // esperado
        }

        $this->assertSame(10.0, $this->stock($a1, $product));
        $this->assertSame(0, DB::table('branch_stocks')->where('branch_id', $foreign->id)->count());
    }

    public function test_consolidated_stock_views_are_hidden_from_branch_scoped_viewers(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();

        $this->actAs($owner, $business);
        $this->assertTrue(ConsolidatedStockAccess::allowed($business));

        $this->actAs($owner, $business, $a1);
        $this->assertFalse(ConsolidatedStockAccess::allowed($business));

        $this->actAs($this->member($business, 'manager', $a2), $business, $a2);
        $this->assertFalse(ConsolidatedStockAccess::allowed($business));

        $this->actAs($this->member($business, 'cashier', $a1), $business, $a1);
        $this->assertFalse(ConsolidatedStockAccess::allowed($business));

        ['business' => $other] = $this->company('Empresa Ajena');
        $this->assertFalse(ConsolidatedStockAccess::allowed($other));
    }

    public function test_single_branch_company_keeps_consolidated_stock_views(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company('Empresa Una');
        DB::table('branches')->where('id', $a2->id)->delete();

        $this->actAs($this->member($business, 'cashier', $a1), $business, $a1);
        $this->assertTrue(ConsolidatedStockAccess::allowed($business));
    }

    public function test_viewer_stock_filter_uses_the_active_branch_balance(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->actAs($owner, $business, $a1);
        $product = $this->product($business, 10);

        $outOfStock = function () use ($product): bool {
            [$sql, $bindings] = Product::viewerStockSql();

            return Product::query()->whereKey($product->id)->whereRaw("{$sql} <= 0", $bindings)->exists();
        };

        $this->assertFalse($outOfStock());

        $this->actAs($this->member($business, 'cashier', $a2), $business, $a2);
        $this->assertTrue($outOfStock());

        $this->actAs($owner, $business);
        $this->assertFalse($outOfStock());
    }

    public function test_opening_stock_without_resolvable_branch_fails_closed(): void
    {
        $owner = User::factory()->create();
        $business = Business::create([
            'name' => 'Empresa Sin Matriz',
            'type' => BusinessType::Colmado,
            'owner_id' => $owner->id,
            'is_active' => true,
        ]);
        $owner->businesses()->attach($business->id, ['role' => 'owner', 'is_active' => true]);
        foreach (['B1', 'B2'] as $name) {
            Branch::withoutBusinessScope()->forceCreate([
                'business_id' => $business->id, 'name' => $name, 'is_main' => false, 'is_active' => true,
            ]);
        }
        $this->actAs($owner, $business);

        try {
            $this->product($business, 5, 'PRB-NOMAIN');
            $this->fail('La existencia inicial sin sucursal debió rechazarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sucursal', $e->getMessage());
        }

        $this->assertSame(2, Branch::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, (int) DB::table('branch_stocks')
            ->whereIn('branch_id', Branch::withoutGlobalScopes()->where('business_id', $business->id)->pluck('id'))
            ->count());
    }
}
