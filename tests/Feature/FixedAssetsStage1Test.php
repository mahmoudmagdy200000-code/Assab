<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Events\AssetAssignedToBranch;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\ReceiveItem;
use Modules\FixedAssets\Models\ReceiveSession;
use Tests\TestCase;

class FixedAssetsStage1Test extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branchA;

    private Branch $branchB;

    private BranchManager $managerA;

    private BranchManager $managerB;

    private AssetZone $zoneA;

    private AssetZone $zoneB;

    private AssetType $assetType;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->company = AsabCompany::create(['name' => 'Stage1 Co', 'plan' => 'Basic', 'status' => 'active']);
        $this->branchA = Branch::factory()->create(['asab_company_id' => $this->company->id, 'name' => 'Branch A']);
        $this->branchB = Branch::factory()->create(['asab_company_id' => $this->company->id, 'name' => 'Branch B']);
        $this->managerA = BranchManager::factory()->create(['branch_id' => $this->branchA->id]);
        $this->managerB = BranchManager::factory()->create(['branch_id' => $this->branchB->id]);
        $this->zoneA = AssetZone::create(['name' => 'Zone A', 'branch_id' => $this->branchA->id, 'is_active' => true]);
        $this->zoneB = AssetZone::create(['name' => 'Zone B', 'branch_id' => $this->branchB->id, 'is_active' => true]);
        $this->assetType = AssetType::create(['name' => 'Kitchen', 'is_active' => true]);
    }

    private function userWithRole(string $roleKey, string $scope = 'all', array $branchIds = []): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $roleKey,
            'email' => uniqid($roleKey.'_').'@localuat.test',
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $roleKey,
            'scope' => $scope,
            'branch_ids' => $branchIds ?: null,
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role_key' => $roleKey,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_uat_fa_01_and_05_accountant_creates_and_branch_receives_preserving_code_and_value(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);

        // Index returns assigned branches even when empty (FA-01)
        $indexRes = $this->actingAs($accountant, 'sanctum')->getJson('/api/v1/accountant/assets');
        $indexRes->assertOk();
        $metaBranches = $indexRes->json('meta.branches');
        $this->assertNotEmpty($metaBranches);
        $this->assertSame($this->branchA->id, $metaBranches[0]['id']);

        // Create asset 12345 halalas (123.45 SAR)
        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Espresso Machine',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 12345,
            'usefulLifeMonths' => 60,
        ]);
        $createRes->assertStatus(201);
        $assetId = $createRes->json('id');
        $publicId = $createRes->json('publicId');
        $this->assertNotEmpty($assetId);
        $this->assertStringStartsWith('FA-', $publicId);
        $this->assertSame(12345, $createRes->json('originalValueHalalas'));
        $this->assertSame('pending_branch', $createRes->json('status'));

        $receipt = PendingReceipt::where('asab_asset_id', $assetId)->firstOrFail();

        // Branch A receives
        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $this->zoneA->id,
                    'assetTypeId' => $this->assetType->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => UploadedFile::fake()->image('asset.jpg'),
                ]],
            ])
            ->assertCreated();

        // FA-02: FixedAsset must preserve asset_code and documented value (123.45 SAR)
        $fixedAsset = FixedAsset::firstOrFail();
        $this->assertSame($publicId, $fixedAsset->code);
        $this->assertSame('123.45', (string) $fixedAsset->value);

        // FR-06: Asset is now pending_accountant, then accountant confirms
        $this->assertSame('pending_accountant', Asset::withoutGlobalScope('tenant')->findOrFail($assetId)->status);
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_uat_fa_04_role_and_fr06_transition_enforcement(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $head = $this->userWithRole('head', 'branch', [$this->branchA->id]);

        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Freezer',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 50000,
        ])->assertStatus(201);
        $assetId = $createRes->json('id');

        // Accountant cannot bypass branch receipt (pending_branch -> confirmed)
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertStatus(422);

        // Head Accountant can read, but cannot create or confirm
        $this->actingAs($head, 'sanctum')->getJson('/api/v1/accountant/assets')->assertOk();
        $this->actingAs($head, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Blocked',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 1000,
        ])->assertStatus(403);
        $this->actingAs($head, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertStatus(403);
    }

    public function test_uat_fa_06_and_09_idempotent_replay_conflict_and_notification_reemit(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Oven',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 25000,
        ])->assertStatus(201);

        $asset = Asset::withoutGlobalScope('tenant')->findOrFail($createRes->json('id'));
        $receipt = PendingReceipt::where('asab_asset_id', $asset->id)->firstOrFail();

        $payload = [
            'type' => 'from_finance',
            'items' => [[
                'assetId' => $receipt->id,
                'assignedZoneId' => $this->zoneA->id,
                'assetTypeId' => $this->assetType->id,
                'assetCount' => 1,
                'excellentCount' => 1,
                'needAttentionCount' => 0,
                'problemCount' => 0,
                'image' => UploadedFile::fake()->image('oven.jpg'),
            ]],
        ];

        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', $payload)
            ->assertCreated();

        // Equivalent replay returns saved result without duplicating rows
        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', $payload)
            ->assertSuccessful();

        $this->assertSame(1, ReceiveSession::count());
        $this->assertSame(1, ReceiveItem::where('pending_receipt_id', $receipt->id)->count());
        $this->assertSame(1, FixedAsset::count());

        // Different payload on already-received receipt returns 409 conflict
        $payload['items'][0]['excellentCount'] = 0;
        $payload['items'][0]['problemCount'] = 1;
        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', $payload)
            ->assertStatus(409);

        // Re-dispatching AssetAssignedToBranch must not reopen received receipt (FA-03)
        AssetAssignedToBranch::dispatch($asset);
        $this->assertSame('received', $receipt->fresh()->status);
    }

    public function test_uat_fa_08_and_10_isolation_zone_validation_and_partial_batch(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Blender',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 10000,
        ])->assertStatus(201);
        $receipt = PendingReceipt::where('asab_asset_id', $createRes->json('id'))->firstOrFail();

        // Manager B cannot see or confirm Branch A receipt (403 on foreign branch, 404 on nonexistent)
        $this->actingAs($this->managerB, 'sanctum')
            ->getJson('/api/v1/branch-manager/fixed-assets/receive-assets')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->actingAs($this->managerB, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $this->zoneB->id,
                    'assetTypeId' => $this->assetType->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => UploadedFile::fake()->image('b.jpg'),
                ]],
            ])
            ->assertStatus(403);

        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => '00000000-0000-0000-0000-000000000000',
                    'assignedZoneId' => $this->zoneA->id,
                    'assetTypeId' => $this->assetType->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => UploadedFile::fake()->image('missing.jpg'),
                ]],
            ])
            ->assertStatus(404);

        // Manager A with foreign Zone B must be rejected and leave receipt pending
        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $this->zoneB->id,
                    'assetTypeId' => $this->assetType->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => UploadedFile::fake()->image('a.jpg'),
                ]],
            ])
            ->assertStatus(422);

        $this->assertSame('pending', $receipt->fresh()->status);
        $this->assertSame(0, ReceiveSession::count());

        // Partial batch: 1 valid + 1 nonexistent -> 201 with 1 received, 1 failed
        $batchRes = $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [
                    [
                        'assetId' => $receipt->id,
                        'assignedZoneId' => $this->zoneA->id,
                        'assetTypeId' => $this->assetType->id,
                        'assetCount' => 1,
                        'excellentCount' => 1,
                        'needAttentionCount' => 0,
                        'problemCount' => 0,
                        'image' => UploadedFile::fake()->image('ok.jpg'),
                    ],
                    [
                        'assetId' => '00000000-0000-0000-0000-000000000000',
                        'assignedZoneId' => $this->zoneA->id,
                        'assetTypeId' => $this->assetType->id,
                        'assetCount' => 1,
                        'excellentCount' => 1,
                        'needAttentionCount' => 0,
                        'problemCount' => 0,
                        'image' => UploadedFile::fake()->image('bad.jpg'),
                    ],
                ],
            ]);
        $batchRes->assertCreated();
        $batchRes->assertJsonCount(1, 'data.received');
        $batchRes->assertJsonCount(1, 'data.failed');
    }

    public function test_uat_fa_03_branch_manager_submits_asset_to_pending_accountant_then_confirmed(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);

        $submitRes = $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/register', [
                'name' => 'POS Terminal',
                'category' => 'تقنية',
                'assignedZoneId' => $this->zoneA->id,
                'assetTypeId' => $this->assetType->id,
                'costHalalas' => 35000,
                'invNum' => 'INV-BM-01',
                'serial' => 'SN-BM-01',
                'assetImage' => UploadedFile::fake()->image('pos.jpg'),
                'invoiceImage' => UploadedFile::fake()->image('inv.jpg'),
            ]);
        $submitRes->assertCreated();
        $assetId = $submitRes->json('data.id');
        $this->assertSame('pending_accountant', $submitRes->json('data.status'));

        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_aud_fa_s1_02_patch_and_legacy_branch_confirm_enforce_fr06(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'FR06 Guarded Asset',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 15000,
        ])->assertStatus(201);
        $assetId = $createRes->json('id');

        // PATCH /company/me/assets/{id} must not bypass pending_branch via confirmed or lifecycle statuses
        foreach (['confirmed', 'active', 'maintenance', 'retired', 'pending_accountant'] as $bypassStatus) {
            $this->actingAs($accountant, 'sanctum')
                ->patchJson("/api/v1/company/me/assets/{$assetId}", ['status' => $bypassStatus])
                ->assertStatus(422);
        }

        // Legacy BranchDashboardController::confirmAsset WITHOUT receipt evidence must be rejected and leave state unchanged
        $branchUser = $this->userWithRole('branch', 'branch', [$this->branchA->id]);
        $this->actingAs($branchUser, 'sanctum')
            ->postJson("/api/v1/branch/assets/{$assetId}/confirm")
            ->assertStatus(422);

        $this->assertSame('pending_branch', Asset::withoutGlobalScope('tenant')->findOrFail($assetId)->status);
        $this->assertSame('pending', PendingReceipt::where('asab_asset_id', $assetId)->firstOrFail()->status);
        $this->assertSame(0, ReceiveSession::count());

        // Legacy BranchDashboardController::confirmAsset WITH valid receipt evidence delegates to ReceiveAssetsService
        $this->actingAs($branchUser, 'sanctum')
            ->post("/api/v1/branch/assets/{$assetId}/confirm", [
                'assignedZoneId' => $this->zoneA->id,
                'assetTypeId' => $this->assetType->id,
                'assetCount' => 1,
                'excellentCount' => 1,
                'needAttentionCount' => 0,
                'problemCount' => 0,
                'image' => UploadedFile::fake()->image('legacy_receipt.jpg'),
            ])
            ->assertOk()
            ->assertJsonPath('status', 'pending_accountant');

        $this->assertSame('received', PendingReceipt::where('asab_asset_id', $assetId)->firstOrFail()->status);
        $this->assertSame(1, ReceiveSession::count());
        $this->assertSame(1, ReceiveItem::count());
        $this->assertSame(1, FixedAsset::where('asab_asset_id', $assetId)->count());

        // Now accountant can confirm
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');

        // Confirmed asset cannot be reopened via PATCH or legacy branch confirm
        $this->actingAs($accountant, 'sanctum')
            ->patchJson("/api/v1/company/me/assets/{$assetId}", ['status' => 'pending_branch'])
            ->assertStatus(422);
        $this->actingAs($branchUser, 'sanctum')
            ->postJson("/api/v1/branch/assets/{$assetId}/confirm")
            ->assertStatus(422);
    }

    public function test_aud_fa_s1_03_and_04_undocumented_value_and_authorized_attachments(): void
    {
        $accountantA = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $accountantB = $this->userWithRole('accountant', 'branch', [$this->branchB->id]);

        // Submit without cost -> originalValueDocumented = false, originalValueHalalas = null
        $submitRes = $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/register', [
                'name' => 'Legacy Undocumented Fridge',
                'category' => 'معدات',
                'assetImage' => UploadedFile::fake()->image('fridge_photo.jpg'),
                'invoiceImage' => UploadedFile::fake()->image('fridge_invoice.jpg'),
            ])
            ->assertCreated();

        $assetId = $submitRes->json('data.id');
        $fixedAsset = FixedAsset::where('asab_asset_id', $assetId)->firstOrFail();
        $this->assertSame($assetId, $fixedAsset->asab_asset_id);

        // Accountant A sees originalValueDocumented = false and originalValueHalalas = null
        $listRes = $this->actingAs($accountantA, 'sanctum')
            ->getJson('/api/v1/accountant/assets')
            ->assertOk();
        $row = collect($listRes->json('data'))->firstWhere('id', $assetId);
        $this->assertFalse($row['originalValueDocumented']);
        $this->assertNull($row['originalValueHalalas']);

        // Accountant A can list & download real attachments
        $attRes = $this->actingAs($accountantA, 'sanctum')
            ->getJson("/api/v1/accountant/assets/{$assetId}/attachments")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $firstAttId = $attRes->json('data.0.id');
        $this->actingAs($accountantA, 'sanctum')
            ->get("/api/v1/accountant/assets/{$assetId}/attachments/{$firstAttId}/download")
            ->assertOk();

        // Out-of-scope Accountant B gets 404 on both list and download
        $this->actingAs($accountantB, 'sanctum')
            ->getJson("/api/v1/accountant/assets/{$assetId}/attachments")
            ->assertStatus(404);
        $this->actingAs($accountantB, 'sanctum')
            ->get("/api/v1/accountant/assets/{$assetId}/attachments/{$firstAttId}/download")
            ->assertStatus(404);
    }

    public function test_aud_fa_s1_05_changed_evidence_replay_and_notification_isolation(): void
    {
        // Even if notification service throws, asset + receipt persist atomically
        $this->mock(\Modules\Notification\Contracts\NotificationServiceInterface::class, function ($mock) {
            $mock->shouldReceive('sendToRole')->andThrow(new \RuntimeException('FCM down'));
        });

        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Resilient Toaster',
            'category' => 'معدات',
            'branchId' => $this->branchA->id,
            'cost' => 12000,
        ])->assertStatus(201);

        $assetId = $createRes->json('id');
        $receipt = PendingReceipt::where('asab_asset_id', $assetId)->firstOrFail();

        $img1 = UploadedFile::fake()->image('receipt1.jpg', 100, 100);
        $img2 = UploadedFile::fake()->image('receipt2.jpg', 200, 200);

        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $this->zoneA->id,
                    'assetTypeId' => $this->assetType->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => $img1,
                ]],
            ])
            ->assertCreated();

        // Replay with DIFFERENT evidence image must return 409 conflict
        $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $this->zoneA->id,
                    'assetTypeId' => $this->assetType->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => $img2,
                ]],
            ])
            ->assertStatus(409);
    }

    public function test_uat_fa_02_pagination_across_22_assets_and_branch_scope(): void
    {
        $accountantA = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);

        for ($i = 1; $i <= 22; $i++) {
            Asset::withoutGlobalScope('tenant')->create([
                'company_id' => $this->company->id,
                'public_id' => sprintf('FA-PG-%03d', $i),
                'name' => "Scoped Asset {$i}",
                'category' => 'kitchen',
                'branch_id' => $this->branchA->id,
                'cost' => 1000,
                'original_value_documented' => true,
                'book_value' => 1000,
                'useful_life_months' => 60,
                'case_type' => 'acc_register',
                'status' => 'pending_branch',
            ]);
        }

        // Foreign branch asset must not appear
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'FA-PG-999',
            'name' => 'Foreign Asset',
            'category' => 'kitchen',
            'branch_id' => $this->branchB->id,
            'cost' => 1000,
            'original_value_documented' => true,
            'book_value' => 1000,
            'useful_life_months' => 60,
            'case_type' => 'acc_register',
            'status' => 'pending_branch',
        ]);

        $p1 = $this->actingAs($accountantA, 'sanctum')
            ->getJson('/api/v1/accountant/assets?page=1&pageSize=20')
            ->assertOk();
        $this->assertCount(20, $p1->json('data'));
        $this->assertSame(22, $p1->json('meta.total'));
        $this->assertSame(2, $p1->json('meta.totalPages'));
        $this->assertSame(22, $p1->json('meta.summary.pendingBranch'));

        $p2 = $this->actingAs($accountantA, 'sanctum')
            ->getJson('/api/v1/accountant/assets?page=2&pageSize=20')
            ->assertOk();
        $this->assertCount(2, $p2->json('data'));
        $this->assertFalse(collect($p2->json('data'))->contains('name', 'Foreign Asset'));
    }
}
