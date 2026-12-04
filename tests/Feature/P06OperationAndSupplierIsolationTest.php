<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Attachment;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

/**
 * Package P06 (A4-02-C / A4-04-B / P06-R01 / P06-R02):
 * - Enforces supplier-ownership & purchase-only isolation on shared OperationController reads.
 * - Enforces active CompanyUser membership and moduleKeys on shared OperationController reads.
 * - Preserves platform supplier/procurement legitimate purchase flows and existing tenant isolation.
 */
class P06OperationAndSupplierIsolationTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;

    private AsabCompany $companyB;

    private Branch $branchA;

    private Branch $branchB;

    private AsabSupplier $supplierA;

    private AsabSupplier $supplierB;

    private AsabUser $supplierUserA;

    private AsabUser $supplierUserB;

    private AsabUser $procurementUser;

    private Operation $opAlphaSupplierA;

    private Operation $opBetaSupplierA;

    private Operation $opAlphaSupplierB;

    private Operation $opAlphaSales;

    private Operation $opBetaExpenses;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = AsabCompany::create(['name' => 'Alpha Co', 'plan' => 'Enterprise', 'status' => 'active']);
        $this->companyB = AsabCompany::create(['name' => 'Beta Co', 'plan' => 'Enterprise', 'status' => 'active']);

        $this->branchA = Branch::factory()->create(['asab_company_id' => $this->companyA->id]);
        $this->branchB = Branch::factory()->create(['asab_company_id' => $this->companyB->id]);

        $this->supplierUserA = $this->makeUser('supplier-a@platform.test', 'supplier', null);
        $this->supplierUserB = $this->makeUser('supplier-b@platform.test', 'supplier', null);
        $this->procurementUser = $this->makeUser('proc@platform.test', 'procurement', null);

        $this->supplierA = AsabSupplier::create([
            'company_id' => null,
            'user_id' => $this->supplierUserA->id,
            'name' => 'Platform Supplier A',
            'status' => 'active',
        ]);
        $this->supplierB = AsabSupplier::create([
            'company_id' => null,
            'user_id' => $this->supplierUserB->id,
            'name' => 'Platform Supplier B',
            'status' => 'active',
        ]);

        $this->opAlphaSupplierA = $this->makeOperation($this->companyA, $this->branchA, 'purchases', ['supplierId' => $this->supplierA->id], 15000);
        $this->opBetaSupplierA = $this->makeOperation($this->companyB, $this->branchB, 'purchases', ['supplierId' => $this->supplierA->id], 25000);
        $this->opAlphaSupplierB = $this->makeOperation($this->companyA, $this->branchA, 'purchases', ['supplierId' => $this->supplierB->id], 35000);
        $this->opAlphaSales = $this->makeOperation($this->companyA, $this->branchA, 'sales', ['secret' => 'ALPHA_SALES_LEAK'], 90000);
        $this->opBetaExpenses = $this->makeOperation($this->companyB, $this->branchB, 'expenses', ['secret' => 'BETA_EXPENSE_LEAK'], 40000);

        Attachment::create([
            'owner_type' => 'operation',
            'owner_id' => $this->opAlphaSales->id,
            'filename' => 'sales-secret.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'public_url' => 'https://example.test/sales-secret.pdf',
        ]);
        Attachment::create([
            'owner_type' => 'operation',
            'owner_id' => $this->opAlphaSupplierB->id,
            'filename' => 'supplier-b-po.pdf',
            'mime_type' => 'application/pdf',
            'size' => 2048,
            'public_url' => 'https://example.test/supplier-b-po.pdf',
        ]);
    }

    private function makeUser(string $email, string $role, ?string $companyId, array $moduleKeys = []): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $companyId,
            'name' => $email,
            'email' => $email,
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $role,
            'scope' => 'all',
            'module_keys' => $moduleKeys,
        ]);

        if ($companyId !== null) {
            CompanyUser::create([
                'company_id' => $companyId,
                'user_id' => $user->id,
                'role_key' => $role,
                'status' => 'active',
            ]);
        }

        return $user->fresh(['roleAssignments']);
    }

    private function makeOperation(AsabCompany $company, Branch $branch, string $moduleKey, array $payload, int $amount): Operation
    {
        return Operation::create([
            'public_id' => 'OP-'.Str::upper(Str::random(8)),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'module_key' => $moduleKey,
            'status' => Operation::STATUS_PENDING,
            'amount' => $amount,
            'operation_date' => now(),
            'payload' => $payload,
        ]);
    }

    public function test_platform_supplier_only_reads_own_purchases_on_shared_operations_endpoints(): void
    {
        $listRes = $this->actingAs($this->supplierUserA, 'sanctum')
            ->getJson('/api/v1/operations')
            ->assertOk();

        $ids = collect($listRes->json('data'))->pluck('id')->all();
        $this->assertContains($this->opAlphaSupplierA->id, $ids);
        $this->assertContains($this->opBetaSupplierA->id, $ids);
        $this->assertNotContains($this->opAlphaSupplierB->id, $ids);
        $this->assertNotContains($this->opAlphaSales->id, $ids);
        $this->assertNotContains($this->opBetaExpenses->id, $ids);
        $this->assertSame(2, $listRes->json('meta.summary.total'));

        // Authorized own purchase detail succeeds
        $this->actingAs($this->supplierUserA, 'sanctum')
            ->getJson("/api/v1/operations/{$this->opAlphaSupplierA->id}")
            ->assertOk();

        // Other supplier's purchase & non-purchase financial ops denied (404) across detail, audit-trail, attachments
        foreach ([$this->opAlphaSupplierB->id, $this->opAlphaSales->id, $this->opBetaExpenses->id] as $forbiddenId) {
            $this->actingAs($this->supplierUserA, 'sanctum')
                ->getJson("/api/v1/operations/{$forbiddenId}")
                ->assertStatus(404);

            $this->actingAs($this->supplierUserA, 'sanctum')
                ->getJson("/api/v1/operations/{$forbiddenId}/audit-trail")
                ->assertStatus(404);

            $this->actingAs($this->supplierUserA, 'sanctum')
                ->getJson("/api/v1/operations/{$forbiddenId}/attachments")
                ->assertStatus(404);
        }
    }

    public function test_platform_procurement_only_reads_purchases_and_preserves_procurement_routes(): void
    {
        $listRes = $this->actingAs($this->procurementUser, 'sanctum')
            ->getJson('/api/v1/operations')
            ->assertOk();

        $ids = collect($listRes->json('data'))->pluck('id')->all();
        $this->assertContains($this->opAlphaSupplierA->id, $ids);
        $this->assertContains($this->opBetaSupplierA->id, $ids);
        $this->assertContains($this->opAlphaSupplierB->id, $ids);
        $this->assertNotContains($this->opAlphaSales->id, $ids);
        $this->assertNotContains($this->opBetaExpenses->id, $ids);
        $this->assertSame(3, $listRes->json('meta.summary.total'));

        $this->actingAs($this->procurementUser, 'sanctum')
            ->getJson("/api/v1/operations/{$this->opAlphaSales->id}")
            ->assertStatus(404);

        $this->actingAs($this->procurementUser, 'sanctum')
            ->getJson("/api/v1/operations/{$this->opAlphaSales->id}/attachments")
            ->assertStatus(404);

        // Legitimate procurement endpoints continue to work
        $this->actingAs($this->procurementUser, 'sanctum')
            ->getJson('/api/v1/procurement/orders')
            ->assertOk();
    }

    public function test_disabled_or_archived_member_with_preexisting_token_is_denied_shared_operation_reads(): void
    {
        $head = $this->makeUser('head-a@alpha.test', 'head', $this->companyA->id);
        $token = $head->createToken('preexisting')->plainTextToken;

        // Baseline: active member can read
        $this->withToken($token)
            ->getJson("/api/v1/operations/{$this->opAlphaSales->id}")
            ->assertOk();

        // Disable / archive membership
        CompanyUser::where('company_id', $this->companyA->id)
            ->where('user_id', $head->id)
            ->update(['status' => 'archived']);

        foreach ([
            '/api/v1/operations',
            "/api/v1/operations/{$this->opAlphaSales->id}",
            "/api/v1/operations/{$this->opAlphaSales->id}/audit-trail",
            "/api/v1/operations/{$this->opAlphaSales->id}/attachments",
        ] as $endpoint) {
            $this->withToken($token)
                ->getJson($endpoint)
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'MEMBERSHIP_INACTIVE');
        }
    }

    public function test_non_accountant_module_keys_are_enforced_on_shared_operation_reads(): void
    {
        // Head with module_keys restricted to ['sales'] must not see purchases
        $restrictedHead = $this->makeUser('head-sales@alpha.test', 'head', $this->companyA->id, ['sales']);

        $res = $this->actingAs($restrictedHead, 'sanctum')
            ->getJson('/api/v1/operations')
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($this->opAlphaSales->id, $ids);
        $this->assertNotContains($this->opAlphaSupplierA->id, $ids);
        $this->assertNotContains($this->opBetaExpenses->id, $ids);

        $this->actingAs($restrictedHead, 'sanctum')
            ->getJson("/api/v1/operations/{$this->opAlphaSupplierA->id}")
            ->assertStatus(404);
    }
}
