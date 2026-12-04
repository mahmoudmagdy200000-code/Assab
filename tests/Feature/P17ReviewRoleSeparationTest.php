<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\AssetDraft;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

class P17ReviewRoleSeparationTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $accountant;

    private AsabUser $head;

    private AsabUser $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'P17 Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'Brand P17', 'sub_status' => 'active', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['name' => 'Branch P17', 'asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);

        $this->accountant = $this->makeUser('acc@p17.test', ['accountant']);
        $this->head = $this->makeUser('head@p17.test', ['head']);
        $this->manager = $this->makeUser('mgr@p17.test', ['branch'], 'branch', [$this->branch->id]);
    }

    private function makeUser(string $email, array $roles, string $scope = 'all', array $branchIds = []): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $email,
            'email' => $email,
            'password' => 'synthetic-password',
            'status' => 'active',
        ]);
        foreach ($roles as $idx => $roleKey) {
            AsabUserRole::create([
                'user_id' => $user->id,
                'role_key' => $roleKey,
                'scope' => $scope,
                'branch_ids' => $branchIds ?: null,
                'created_at' => now()->addSeconds($idx),
            ]);
        }
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role_key' => $roles[0],
            'status' => 'active',
        ]);

        return $user;
    }

    private function sourceLessOp(string $moduleKey = 'purchases'): Operation
    {
        return Operation::create([
            'public_id' => strtoupper(substr($moduleKey, 0, 3)).'-'.Str::upper(Str::random(6)),
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => $moduleKey,
            'amount' => 25000,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'submitted_by_id' => $this->manager->id,
            'submitted_at' => now(),
            'operation_date' => now(),
            'payload' => $moduleKey === 'sales' ? ['workflowSource' => 'legacy'] : ['documentType' => 'tax_invoice', 'hasInvoice' => true],
        ]);
    }

    public function test_head_cannot_approve_or_document_sourceless_operation(): void
    {
        $op = $this->sourceLessOp('purchases');

        $this->actingAs($this->head, 'sanctum')
            ->postJson("/api/v1/operations/{$op->id}/approve")
            ->assertForbidden();

        $this->actingAs($this->head, 'sanctum')
            ->postJson("/api/v1/operations/{$op->id}/document", ['note' => 'head-attempt'])
            ->assertForbidden();

        $this->assertSame(Operation::STATUS_PENDING, $op->fresh()->status);
        $this->assertNull($op->fresh()->approved_by_id);

        // Positive control: accountant approves, then head final-approves
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$op->id}/approve")
            ->assertOk();

        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$op->id}/final-approve")
            ->assertOk();

        $this->assertSame(Operation::STATUS_FINAL, $op->fresh()->status);
    }

    public function test_dual_role_accountant_and_head_actor_can_approve_and_final_approve_preserving_bd09_policy_hold(): void
    {
        $dual = $this->makeUser('dual@p17.test', ['accountant', 'head']);
        $op = $this->sourceLessOp('purchases');

        $this->actingAs($dual, 'sanctum')
            ->postJson("/api/v1/operations/{$op->id}/approve")
            ->assertOk();

        $this->actingAs($dual, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$op->id}/final-approve")
            ->assertOk();

        $fresh = $op->fresh();
        $this->assertSame(Operation::STATUS_FINAL, $fresh->status);
        $this->assertSame((string) $dual->id, (string) $fresh->approved_by_id);
        $this->assertSame((string) $dual->id, (string) $fresh->final_approved_by_id);
    }

    public function test_head_is_read_only_on_fixed_assets_even_with_mixed_secondary_accountant_role(): void
    {
        $mixedHeadFirst = $this->makeUser('mixed-head@p17.test', ['head', 'accountant']);
        $expenseOp = $this->sourceLessOp('expenses');
        $draft = AssetDraft::create([
            'draft_id' => 'AD-P17-1',
            'company_id' => $this->company->id,
            'expense_op_id' => $expenseOp->id,
            'asset_name' => 'Coffee Grinder',
            'category' => 'kitchen',
            'amount' => 120000,
            'useful_life_months' => 36,
            'status' => 'draft',
            'target_branches' => [$this->branch->id],
            'created_by_id' => $this->accountant->id,
        ]);

        $this->actingAs($this->head, 'sanctum')
            ->getJson('/api/v1/accountant/assets')
            ->assertOk();

        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/accountant/assets', [
                'name' => 'Mixer',
                'category' => 'kitchen',
                'branchId' => $this->branch->id,
                'cost' => 50000,
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ROLE_FORBIDDEN');

        $this->actingAs($mixedHeadFirst, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/company/me/asset-drafts/{$draft->id}/confirm")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ROLE_FORBIDDEN');

        // Positive control: pure accountant in scope can confirm draft
        $this->actingAs($this->accountant, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/company/me/asset-drafts/{$draft->id}/confirm")
            ->assertCreated();
    }
}
