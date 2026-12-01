<?php

namespace Tests\Feature;

use App\Enums\BusinessType;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Sale;
use App\Models\User;
use App\Policies\SalePolicy;
use App\Services\AuthContextResolver;
use App\Services\BranchAccessContext;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * S-08 — reglas de aislamiento entre sucursales y empresas.
 */
class S08BranchIsolationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return array{owner: User, business: Business, a1: Branch, a2: Branch}
     */
    private function company(string $name = 'Empresa A'): array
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

    private function member(Business $business, string $role, ?Branch $branch): User
    {
        $user = User::factory()->create();
        $user->businesses()->attach($business->id, [
            'role' => $role,
            'is_active' => true,
            'branch_id' => $branch?->id,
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

    private function sale(Business $business, ?Branch $branch, string $number): Sale
    {
        // Sin eventos: permite sembrar registros históricos con branch_id NULL.
        return Sale::withoutEvents(fn () => Sale::withoutBusinessScope()->forceCreate([
            'business_id' => $business->id,
            'branch_id' => $branch?->id,
            'status' => 'completada',
            'subtotal' => 100,
            'tax' => 18,
            'total' => 118,
            'sold_at' => now(),
            'sale_number' => $number,
            'number' => $number,
        ]));
    }

    private function order(Business $business, ?Branch $branch = null): Order
    {
        return Order::withoutBusinessScope()->forceCreate(array_filter([
            'business_id' => $business->id,
            'branch_id' => $branch?->id,
            'status' => 'pendiente',
            'subtotal' => 10,
            'tax' => 0,
            'total' => 10,
        ], fn ($value) => $value !== null));
    }

    public function test_branch_cashier_sees_only_own_branch_and_never_unassigned_records(): void
    {
        ['business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->sale($business, $a1, 'S08-A1');
        $this->sale($business, $a2, 'S08-A2');
        $this->sale($business, null, 'S08-NULL');
        $cashier = $this->member($business, 'cashier', $a1);

        $this->actAs($cashier, $business, $a1);

        $this->assertSame(['S08-A1'], Sale::query()->pluck('sale_number')->all());
    }

    public function test_owner_consolidated_view_sees_every_branch_and_unassigned_records(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $this->sale($business, $a1, 'S08-A1');
        $this->sale($business, $a2, 'S08-A2');
        $this->sale($business, null, 'S08-NULL');

        $this->actAs($owner, $business);
        $this->assertSame(3, Sale::query()->count());

        $this->actAs($owner, $business, $a2);
        $this->assertSame(['S08-A2'], Sale::query()->pluck('sale_number')->all());
    }

    public function test_supervisor_is_bound_to_assigned_branch_and_denied_without_one(): void
    {
        ['business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $supervisor = $this->member($business, 'supervisor', $a1);

        $this->actAs($supervisor, $business, $a2);
        $snapshot = app(BranchAccessContext::class)->resolveFor($supervisor, (string) $business->id);
        $this->assertFalse($snapshot->canSwitchBranches);
        $this->assertSame((string) $a1->id, $snapshot->effectiveBranchId());

        $manager = $this->member($business, 'manager', null);
        $this->actAs($manager, $business);
        $this->expectException(AuthorizationException::class);
        app(BranchAccessContext::class)->resolveFor($manager, (string) $business->id);
    }

    public function test_accountant_has_consolidated_read_only_access(): void
    {
        ['business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $sale = $this->sale($business, $a2, 'S08-A2');
        $this->sale($business, $a1, 'S08-A1');
        $accountant = $this->member($business, 'accountant', $a1);

        $this->actAs($accountant, $business);
        $snapshot = app(BranchAccessContext::class)->resolveFor($accountant, (string) $business->id);
        $this->assertTrue($snapshot->canSwitchBranches);
        $this->assertTrue($snapshot->readOnly);
        $this->assertSame(2, Sale::query()->count());

        $policy = new SalePolicy;
        $this->assertFalse($policy->create($accountant));
        $this->assertFalse($policy->cancel($accountant, $sale));

        $this->expectException(AuthorizationException::class);
        $this->order($business, $a1);
    }

    public function test_operations_fail_closed_without_a_resolvable_branch(): void
    {
        ['owner' => $owner, 'business' => $business, 'a2' => $a2] = $this->company();

        $this->actAs($owner, $business, $a2);
        $this->assertSame((string) $a2->id, (string) $this->order($business)->branch_id);

        $this->actAs($owner, $business);
        $this->expectException(\DomainException::class);
        $this->order($business);
    }

    public function test_single_branch_business_attributes_operations_to_its_branch(): void
    {
        ['business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $a2->forceFill(['is_active' => false])->save();
        Auth::logout();

        $this->assertSame((string) $a1->id, (string) $this->order($business)->branch_id);
    }

    public function test_branch_staff_cannot_register_operations_in_another_branch(): void
    {
        ['business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        $cashier = $this->member($business, 'cashier', $a1);
        $this->actAs($cashier, $business, $a1);

        $this->expectException(AuthorizationException::class);
        $this->order($business, $a2);
    }

    public function test_branch_staff_cannot_switch_branch_without_assignment(): void
    {
        ['business' => $business] = $this->company();

        $this->assertFalse(BranchAccessContext::canConsolidate(false, 'supervisor', null));
        $this->assertFalse(BranchAccessContext::canConsolidate(false, 'cashier', null));
        $this->assertFalse(BranchAccessContext::canConsolidate(false, 'admin', 'branch-id'));
        $this->assertTrue(BranchAccessContext::canConsolidate(false, 'admin', null));
        $this->assertTrue(BranchAccessContext::canConsolidate(false, 'accountant', 'branch-id'));
        $this->assertTrue(BranchAccessContext::canConsolidate(true, null, null));
        $this->assertNotNull($business->id);
    }

    public function test_shared_catalog_is_visible_in_every_branch_and_local_products_stay_local(): void
    {
        ['business' => $business, 'a1' => $a1, 'a2' => $a2] = $this->company();
        foreach ([[null, 'S08-SHARED'], [$a2, 'S08-LOCAL-A2']] as [$branch, $sku]) {
            Product::withoutEvents(fn () => Product::withoutBusinessScope()->forceCreate([
                'business_id' => $business->id,
                'branch_id' => $branch?->id,
                'name' => $sku,
                'sku' => $sku,
                'price' => 10,
                'cost' => 5,
                'stock' => 1,
                'is_active' => true,
            ]));
        }

        $this->actAs($this->member($business, 'cashier', $a1), $business, $a1);
        $this->assertSame(['S08-SHARED'], Product::query()->pluck('sku')->all());

        $this->actAs($this->member($business, 'cashier', $a2), $business, $a2);
        $this->assertEqualsCanonicalizing(['S08-SHARED', 'S08-LOCAL-A2'], Product::query()->pluck('sku')->all());
    }

    public function test_receivables_follow_the_branch_of_their_sale(): void
    {
        ['owner' => $owner, 'business' => $business, 'a1' => $a1] = $this->company();
        TenantContext::run((string) $business->id, fn () => Receivable::create([
            'customer_name' => 'Manual',
            'reference' => 'S08-MANUAL',
            'description' => 'CxC sin venta',
            'amount' => 10,
            'paid_amount' => 0,
            'balance' => 10,
            'due_date' => now()->addDay()->toDateString(),
            'status' => 'pendiente',
            'created_by' => $owner->id,
        ]));

        $this->actAs($owner, $business);
        $this->assertSame(1, Receivable::query()->visibleInCurrentBranch()->count());

        $this->actAs($this->member($business, 'cashier', $a1), $business, $a1);
        $this->assertSame(0, Receivable::query()->visibleInCurrentBranch()->count());
        $this->assertStringContainsString('select `sales`.`id` from `sales` where `sales`.`branch_id` =', Receivable::query()->visibleInCurrentBranch()->toSql());
    }

    public function test_another_company_never_gets_access(): void
    {
        ['business' => $businessA, 'a1' => $a1] = $this->company('Empresa A');
        ['owner' => $ownerB] = $this->company('Empresa B');
        $this->sale($businessA, $a1, 'S08-A1');

        $this->expectException(AuthorizationException::class);
        app(BranchAccessContext::class)->resolveFor($ownerB, (string) $businessA->id);
    }
}
