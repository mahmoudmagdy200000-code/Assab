<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Events\AssetAssignedToBranch;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Services\IdentityMapService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\Timeline;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\ReceiveItem;
use Modules\FixedAssets\Models\ReceiveSession;
use Modules\FixedAssets\Services\TransferDisposalService;
use Modules\FixedAssets\Enums\RequestStatus;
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

    private function transferAsset(): FixedAsset
    {
        $brandId = (string) \Illuminate\Support\Str::uuid();
        $this->branchA->update(['asab_brand_id' => $brandId]);
        $this->branchB->update(['asab_brand_id' => $brandId]);

        return FixedAsset::create([
            'name' => 'Transfer test asset',
            'code' => 'FA-TRANSFER-'.strtoupper(substr((string) \Illuminate\Support\Str::uuid(), 0, 8)),
            'branch_id' => $this->branchA->id,
            'zone_id' => $this->zoneA->id,
            'asset_type_id' => $this->assetType->id,
            'status' => 'excellent',
            'value' => '123.45',
        ]);
    }

    public function test_transfer_ignores_client_auto_approve_and_starts_pending(): void
    {
        $asset = $this->transferAsset();

        $request = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch',
            'branchId' => $this->branchB->id,
            'autoApprove' => true,
            'assets' => [['assetId' => $asset->id, 'transferReason' => 'Branch relocation']],
        ], $this->managerA);

        $this->assertSame(RequestStatus::PENDING, $request->fresh()->status);
        $this->assertFalse($request->fresh()->auto_approve);
        $this->assertSame(RequestStatus::PENDING, $request->items()->firstOrFail()->status);
        $this->assertSame($this->branchA->id, $asset->fresh()->branch_id);
        $this->assertSame('123.45', (string) $asset->fresh()->value);

        try {
            app(TransferDisposalService::class)->create([
                'type' => 'transfer_to_branch',
                'branchId' => $this->branchB->id,
                'assets' => [['assetId' => $asset->id, 'transferReason' => 'Duplicate submission']],
            ], $this->managerA);
            $this->fail('An asset cannot have multiple active transfer requests.');
        } catch (\RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }
    }

    public function test_transfer_requires_company_and_brand_scope_and_source_branch_approval(): void
    {
        $asset = $this->transferAsset();
        $outside = Branch::factory()->create([
            'asab_company_id' => (string) \Illuminate\Support\Str::uuid(),
            'asab_brand_id' => $this->branchA->asab_brand_id,
            'name' => 'Out of scope',
        ]);

        try {
            app(TransferDisposalService::class)->create([
                'type' => 'transfer_to_branch',
                'branchId' => $outside->id,
                'assets' => [['assetId' => $asset->id, 'transferReason' => 'Branch relocation']],
            ], $this->managerA);
            $this->fail('Out of company destination must be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $request = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch',
            'branchId' => $this->branchB->id,
            'assets' => [['assetId' => $asset->id, 'transferReason' => 'Branch relocation']],
        ], $this->managerA);

        try {
            app(TransferDisposalService::class)->approveTransfer((string) $request->id, (string) $this->branchB->id, $this->managerB);
            $this->fail('Destination actor cannot approve for the source branch.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame(RequestStatus::PENDING, $request->fresh()->status);
        }

        app(TransferDisposalService::class)->approveTransfer((string) $request->id, (string) $this->branchA->id, $this->managerA);

        try {
            app(TransferDisposalService::class)->approveTransfer((string) $request->id, (string) $this->branchA->id, $this->managerA);
            $this->fail('Replay cannot approve a terminal request twice.');
        } catch (\RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }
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

    /** @return array{0: Asset, 1: AsabUser, 2: PendingReceipt, 3: ReceiveItem, 4: FixedAsset} */
    private function receivedFinanceAsset(string $name = 'R5 finance asset'): array
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $created = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => $name,
            'category' => 'kitchen',
            'branchId' => $this->branchA->id,
            'cost' => 12345,
        ])->assertCreated();
        $assetId = (string) $created->json('id');
        $receipt = PendingReceipt::where('asab_asset_id', $assetId)->firstOrFail();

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
                    'image' => UploadedFile::fake()->image('r5-receipt.jpg'),
                ]],
            ])->assertCreated();

        $asset = Asset::withoutGlobalScope('tenant')->findOrFail($assetId);
        $item = ReceiveItem::where('pending_receipt_id', $receipt->id)->firstOrFail();
        $fixedAsset = FixedAsset::findOrFail($item->fixed_asset_id);

        return [$asset, $accountant, $receipt->fresh(), $item, $fixedAsset];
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

        // FIX-01: a fresh accounting register must reflect the same branch receipt.
        $this->getJson('/api/v1/accountant/assets?'.http_build_query(['search' => $publicId]))
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assetId)
            ->assertJsonPath('data.0.receivedById', $this->managerA->id)
            ->assertJsonPath('data.0.status', 'confirmed')
            ->assertJsonPath('data.0.bookValueHalalas', 12345);
        $this->assertSame(1, PendingReceipt::where('asab_asset_id', $assetId)->count());

    }

    public function test_r5_01_valid_new_finance_origin_receipt_can_be_confirmed(): void
    {
        [$asset, $accountant] = $this->receivedFinanceAsset();

        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$asset->id}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_r5_01_valid_historical_receipt_without_direct_fixed_asset_id_can_be_confirmed(): void
    {
        [$asset, $accountant, , $item, $fixedAsset] = $this->receivedFinanceAsset('R5 historical asset');
        $fixedAsset->update(['asab_asset_id' => null]);

        $this->assertSame($item->fixed_asset_id, $fixedAsset->id);
        $this->actingAs($accountant, 'sanctum')
            ->patchJson("/api/v1/company/me/assets/{$asset->id}", ['status' => 'confirmed'])
            ->assertOk();
        $this->assertSame('confirmed', $asset->fresh()->status);
    }

    public function test_r5_01_unrelated_fixed_asset_cannot_satisfy_receipt_verification(): void
    {
        [$asset, $accountant, , $item] = $this->receivedFinanceAsset('R5 mismatched fixed asset');
        $otherAsabAsset = Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'R5-OTHER-ASAB-ASSET',
            'name' => 'Different ASAB asset',
            'category' => 'kitchen',
            'branch_id' => $this->branchA->id,
            'cost' => 500,
            'case_type' => 'branch_upload',
            'status' => 'active',
        ]);
        $other = FixedAsset::create([
            'asab_asset_id' => $otherAsabAsset->id,
            'name' => 'Unrelated fixed asset',
            'code' => 'R5-UNRELATED',
            'branch_id' => $this->branchA->id,
            'zone_id' => $this->zoneA->id,
            'asset_type_id' => $this->assetType->id,
            'assigned_to_type' => BranchManager::class,
            'assigned_to_id' => $this->managerA->id,
            'status' => 'excellent',
            'value' => 0,
        ]);
        $item->update(['fixed_asset_id' => $other->id]);

        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$asset->id}/confirm")
            ->assertStatus(422);
        $this->assertSame('pending_accountant', $asset->fresh()->status);
    }

    public function test_r5_01_mismatched_receipt_session_branch_is_rejected_without_state_change(): void
    {
        [$asset, $accountant, , $item] = $this->receivedFinanceAsset('R5 wrong session branch');
        ReceiveSession::whereKey($item->receive_session_id)->update(['recipient_branch_id' => $this->branchB->id]);

        $this->actingAs($accountant, 'sanctum')
            ->patchJson("/api/v1/company/me/assets/{$asset->id}", ['status' => 'confirmed'])
            ->assertStatus(422);
        $this->assertSame('pending_accountant', $asset->fresh()->status);
    }

    public function test_r5_01_mismatched_receipt_actor_is_rejected_without_state_change(): void
    {
        [$asset, $accountant, , $item] = $this->receivedFinanceAsset('R5 wrong receipt actor');
        $replacementActor = BranchManager::withoutEvents(fn () => BranchManager::factory()->create(['branch_id' => $this->branchA->id]));
        ReceiveSession::whereKey($item->receive_session_id)->update(['received_by_id' => $replacementActor->id]);

        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$asset->id}/confirm")
            ->assertStatus(422);
        $this->assertSame('pending_accountant', $asset->fresh()->status);
    }

    public function test_r5_01_branch_origin_registration_confirmation_keeps_existing_behavior(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $registered = $this->actingAs($this->managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/register', [
                'name' => 'R5 branch-origin asset',
                'category' => 'kitchen',
                'assetImage' => UploadedFile::fake()->image('r5-branch-photo.jpg'),
                'invoiceImage' => UploadedFile::fake()->image('r5-branch-invoice.jpg'),
            ])->assertCreated();
        $assetId = $registered->json('data.id');

        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_r5_02_branch_report_uses_documented_original_values_across_pages_and_scope(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $rows = [
            ['NULL historical value', 12500, null],
            ['Explicitly documented', 25000, true],
            ['Explicitly undocumented', 33300, false],
            ['Documented zero', 0, true],
            ['Second historical value', 9000, null],
            ['Missing value', 0, false],
        ];
        foreach ($rows as $index => [$name, $cost, $documented]) {
            Asset::withoutGlobalScope('tenant')->create([
                'company_id' => $this->company->id,
                'public_id' => 'R5-VALUE-'.$index,
                'name' => $name,
                'category' => 'tech',
                'branch_id' => $this->branchA->id,
                'cost' => $cost,
                'original_value_documented' => $documented,
                'book_value' => 7000,
                'case_type' => 'acc_register',
                'status' => 'active',
                'purchased_at' => '2025-02-10 00:00:00',
            ]);
        }
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'R5-OOS-BRANCH',
            'name' => 'Other assigned branch is out of scope',
            'category' => 'tech',
            'branch_id' => $this->branchB->id,
            'cost' => 999000,
            'original_value_documented' => true,
            'book_value' => 999000,
            'case_type' => 'acc_register',
            'status' => 'active',
            'purchased_at' => '2025-02-10 00:00:00',
        ]);
        $otherCompany = AsabCompany::create(['name' => 'Other R5 Co', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $otherCompany->id, 'name' => 'Other R5 branch']);
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $otherCompany->id,
            'public_id' => 'R5-OOS-TENANT',
            'name' => 'Other tenant is out of scope',
            'category' => 'tech',
            'branch_id' => $otherBranch->id,
            'cost' => 888000,
            'original_value_documented' => true,
            'book_value' => 888000,
            'case_type' => 'acc_register',
            'status' => 'active',
            'purchased_at' => '2025-02-10 00:00:00',
        ]);

        $reports = [];
        foreach ([1, 2, 3] as $page) {
            $response = $this->actingAs($accountant, 'sanctum')
                ->getJson("/api/v1/accountant/assets?category=tech&branchId={$this->branchA->id}&status=active&year=2025&page={$page}&pageSize=2")
                ->assertOk();
            $this->assertSame(6, $response->json('meta.total'));
            $report = collect($response->json('meta.branchReport'))->firstWhere('branchId', $this->branchA->id);
            $this->assertNotNull($report);
            $reports[] = $report;
        }
        $this->assertSame($reports[0], $reports[1]);
        $this->assertSame($reports[0], $reports[2]);
        $this->assertSame(6, $reports[0]['count']);
        $this->assertSame(46500, $reports[0]['totalCostHalalas']);
        $this->assertSame(2, $reports[0]['undocumentedCount']);
        $this->assertCount(1, $response->json('meta.branchReport'));
    }

    public function test_r5_03_category_filters_support_legacy_arabic_english_aliases_and_keep_scope(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id]);
        $categories = [
            ['kitchen', 'Kitchen canonical'],
            ['معدات', 'Kitchen Arabic short'],
            ['معدات مطبخ', 'Kitchen Arabic long'],
            ['Kitchen Equipment', 'Kitchen English alias'],
            ['tech', 'Tech canonical'],
            ['تقنية', 'Tech Arabic short'],
            ['تقنية وأجهزة', 'Tech Arabic long'],
            ['POS & IT Equipment', 'Tech English alias'],
            ['POS and IT Equipment', 'Tech alternate English alias'],
            ['furniture', 'Furniture canonical'],
            ['أثاث', 'Furniture Arabic short'],
            ['أثاث ومفروشات', 'Furniture Arabic long'],
            ['Furniture & Fixtures', 'Furniture English alias'],
            ['Furniture and Fixtures', 'Furniture alternate English alias'],
            ['electrical', 'Electrical canonical'],
            ['Electrical Equipment', 'Electrical English alias'],
            ['construction', 'Construction canonical'],
            ['Leasehold Improvements', 'Construction English alias'],
            ['smallwares', 'Smallwares canonical'],
            ['Smallwares & Operating Equipment', 'Smallwares English alias'],
            ['Smallwares and Operating Equipment', 'Smallwares alternate English alias'],
            ['software', 'Software canonical'],
            ['Software & Licenses', 'Software English alias'],
            ['Software and Licenses', 'Software alternate English alias'],
            ['vehicles', 'Vehicles canonical'],
            ['legacy custom category', 'Unknown free-text category'],
        ];
        foreach ($categories as $index => [$category, $name]) {
            Asset::withoutGlobalScope('tenant')->create([
                'company_id' => $this->company->id,
                'public_id' => "R5-CAT-{$index}",
                'name' => $name,
                'category' => $category,
                'branch_id' => $this->branchA->id,
                'cost' => 1000,
                'original_value_documented' => true,
                'case_type' => 'acc_register',
                'status' => 'active',
                'purchased_at' => '2025-02-10 00:00:00',
            ]);
        }
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'R5-CAT-OOS',
            'name' => 'Out of scope Arabic kitchen',
            'category' => 'معدات',
            'branch_id' => $this->branchB->id,
            'cost' => 1000,
            'original_value_documented' => true,
            'case_type' => 'acc_register',
            'status' => 'active',
            'purchased_at' => '2025-02-10 00:00:00',
        ]);
        $otherCompany = AsabCompany::create(['name' => 'R5 category other tenant', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $otherCompany->id, 'name' => 'R5 category other tenant branch']);
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $otherCompany->id,
            'public_id' => 'R5-CAT-OOS-TENANT',
            'name' => 'Other tenant kitchen',
            'category' => 'معدات مطبخ',
            'branch_id' => $otherBranch->id,
            'cost' => 1000,
            'original_value_documented' => true,
            'case_type' => 'acc_register',
            'status' => 'active',
            'purchased_at' => '2025-02-10 00:00:00',
        ]);

        $canonicalKitchen = $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/accountant/assets?category=kitchen&pageSize=20')->assertOk();
        $arabicKitchen = $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/accountant/assets?category=%D9%85%D8%B9%D8%AF%D8%A7%D8%AA%20%D9%85%D8%B7%D8%A8%D8%AE&pageSize=20')->assertOk();
        $this->assertSame(4, $canonicalKitchen->json('meta.total'));
        $this->assertSame(4, $arabicKitchen->json('meta.total'));

        $combined = $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/accountant/assets?category=tech&branchId={$this->branchA->id}&status=active&year=2025&pageSize=20")
            ->assertOk();
        $this->assertSame(5, $combined->json('meta.total'));
        $expectedAliases = [
            'kitchen equipment' => 4,
            'electrical equipment' => 2,
            'leasehold improvements' => 2,
            'furniture and fixtures' => 5,
            'smallwares & operating equipment' => 3,
            'smallwares and operating equipment' => 3,
            'pos & it equipment' => 5,
            'pos and it equipment' => 5,
            'software & licenses' => 3,
            'software and licenses' => 3,
            'vehicles' => 1,
        ];
        foreach ($expectedAliases as $alias => $expectedCount) {
            $response = $this->actingAs($accountant, 'sanctum')->getJson(
                '/api/v1/accountant/assets?'.http_build_query(['category' => $alias, 'pageSize' => 20]),
            )->assertOk();
            $this->assertSame($expectedCount, $response->json('meta.total'), "Alias {$alias} must retain its existing category semantics.");
        }
        $this->assertSame(1, $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/accountant/assets?category=legacy%20custom%20category&pageSize=20')
            ->assertOk()->json('meta.total'));
        $this->assertSame(5, $combined->json('meta.total'), 'Out-of-scope branch data must not leak into filtered results.');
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

    public function test_branch_manager_cannot_register_duplicate_asset_serial_within_company(): void
    {
        $serial = 'FA-XT31-DUP-001';
        $first = $this->actingAs($this->managerA, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/register', [
            'name' => 'XT-31 serial asset A',
            'category' => 'equipment',
            'assignedZoneId' => $this->zoneA->id,
            'assetTypeId' => $this->assetType->id,
            'costHalalas' => 125000,
            'serial' => $serial,
            'assetImage' => UploadedFile::fake()->image('xt31-asset-a.png'),
            'invoiceImage' => UploadedFile::fake()->image('xt31-invoice-a.png'),
        ]);
        $first->assertCreated();
        $assetId = $first->json('data.id');

        $second = $this->actingAs($this->managerB, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/register', [
            'name' => 'XT-31 serial asset B',
            'category' => 'equipment',
            'assignedZoneId' => $this->zoneB->id,
            'assetTypeId' => $this->assetType->id,
            'costHalalas' => 125000,
            'serial' => $serial,
            'assetImage' => UploadedFile::fake()->image('xt31-asset-b.png'),
            'invoiceImage' => UploadedFile::fake()->image('xt31-invoice-b.png'),
        ]);
        $second->assertUnprocessable();

        $this->assertSame(1, Asset::withoutGlobalScope('tenant')
            ->where('company_id', $this->company->id)
            ->where('serial', $serial)
            ->count());
        $this->assertSame(1, FixedAsset::where('asab_asset_id', $assetId)->count());
        $this->assertCount(2, \Illuminate\Support\Facades\Storage::disk('local')->allFiles('fixed-assets'));

        $otherCompany = AsabCompany::create(['name' => 'XT-31 other company', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $otherCompany->id, 'name' => 'Other company branch']);
        $otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);
        // Seed the second company's per-company FA sequence without a linked
        // FixedAsset row. This isolates serial scope from the existing global
        // unique constraint on fixed_assets.code.
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $otherCompany->id,
            'public_id' => 'FA-0001',
            'name' => 'XT-31 other company sequence seed',
            'category' => 'equipment',
            'branch_id' => $otherBranch->id,
            'cost' => 50000,
            'book_value' => 50000,
            'useful_life_months' => 60,
            'case_type' => 'acc_register',
            'status' => 'confirmed',
        ]);

        $this->actingAs($otherManager, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/register', [
            'name' => 'XT-31 same serial in other company',
            'category' => 'equipment',
            'costHalalas' => 125000,
            'serial' => $serial,
            'assetImage' => UploadedFile::fake()->image('xt31-other-asset.png'),
            'invoiceImage' => UploadedFile::fake()->image('xt31-other-invoice.png'),
        ])->assertCreated();

        $this->assertSame(1, Asset::withoutGlobalScope('tenant')
            ->where('company_id', $otherCompany->id)
            ->where('serial', $serial)
            ->count());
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
        app(IdentityMapService::class)->link(
            AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'asab_user',
            (string) $branchUser->id,
            'branch_manager',
            (string) $this->managerA->id,
            $this->company->id,
            'email',
            $branchUser->email,
        );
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

    public function test_r4_receipt_actor_identity_and_verified_receipt_guards(): void
    {
        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id, $this->branchB->id]);
        $identityMap = app(IdentityMapService::class);

        // Create an inactive historical manager in branchA + reuse active managerA from setUp
        $historicalInactive = BranchManager::factory()->create([
            'branch_id' => $this->branchA->id,
            'is_active' => false,
            'status' => 'active',
        ]);
        $activeMappedManager = $this->managerA;

        $createRes = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'Actor Identity Asset',
            'category' => 'kitchen',
            'branchId' => $this->branchA->id,
            'cost' => 25000,
        ])->assertStatus(201);
        $assetId = $createRes->json('id');

        $evidencePayload = [
            'assignedZoneId' => $this->zoneA->id,
            'assetTypeId' => $this->assetType->id,
            'assetCount' => 1,
            'excellentCount' => 1,
            'needAttentionCount' => 0,
            'problemCount' => 0,
            'image' => UploadedFile::fake()->image('actor_receipt.jpg'),
        ];

        // B1. Missing identity link -> rejected (403) with no persisted receipt effects
        $unlinkedUser = $this->userWithRole('branch', 'branch', [$this->branchA->id]);
        $this->actingAs($unlinkedUser, 'sanctum')
            ->post("/api/v1/branch/assets/{$assetId}/confirm", $evidencePayload)
            ->assertStatus(403);
        $this->assertSame(0, ReceiveSession::count());

        // B2. Inactive linked manager -> rejected (403) with no persisted receipt effects
        $inactiveUser = $this->userWithRole('branch', 'branch', [$this->branchA->id]);
        $identityMap->link(AsabIdentityMap::ENTITY_BRANCH_MANAGER, 'asab_user', (string) $inactiveUser->id, 'branch_manager', (string) $historicalInactive->id, $this->company->id, 'email', $inactiveUser->email);
        $this->actingAs($inactiveUser, 'sanctum')
            ->post("/api/v1/branch/assets/{$assetId}/confirm", $evidencePayload)
            ->assertStatus(403);
        $this->assertSame(0, ReceiveSession::count());

        // B3. Mismatched branch identity (mapped to managerB in branchB) -> rejected (403)
        $mismatchedUser = $this->userWithRole('branch', 'branch', [$this->branchA->id]);
        $identityMap->link(AsabIdentityMap::ENTITY_BRANCH_MANAGER, 'asab_user', (string) $mismatchedUser->id, 'branch_manager', (string) $this->managerB->id, $this->company->id, 'email', $mismatchedUser->email);
        $this->actingAs($mismatchedUser, 'sanctum')
            ->post("/api/v1/branch/assets/{$assetId}/confirm", $evidencePayload)
            ->assertStatus(403);
        $this->assertSame(0, ReceiveSession::count());
        $this->assertSame('pending_branch', Asset::withoutGlobalScope('tenant')->findOrFail($assetId)->status);

        // Pending registration branch reassignment via generic PATCH is rejected
        $this->actingAs($accountant, 'sanctum')
            ->patchJson("/api/v1/company/me/assets/{$assetId}", ['branchId' => $this->branchB->id])
            ->assertStatus(422);

        // A. Active mapped manager confirms -> received_by_id, ReceiveSession, and Timeline record activeMappedManager
        $activeUser = $this->userWithRole('branch', 'branch', [$this->branchA->id]);
        $identityMap->link(AsabIdentityMap::ENTITY_BRANCH_MANAGER, 'asab_user', (string) $activeUser->id, 'branch_manager', (string) $activeMappedManager->id, $this->company->id, 'email', $activeUser->email);
        $this->actingAs($activeUser, 'sanctum')
            ->post("/api/v1/branch/assets/{$assetId}/confirm", $evidencePayload)
            ->assertOk()
            ->assertJsonPath('status', 'pending_accountant');

        $persistedAsset = Asset::withoutGlobalScope('tenant')->findOrFail($assetId);
        $this->assertSame((string) $activeMappedManager->id, (string) $persistedAsset->received_by_id);
        $session = ReceiveSession::firstOrFail();
        $this->assertSame((string) $activeMappedManager->id, (string) $session->received_by_id);
        $timeline = Timeline::firstOrFail();
        $this->assertSame((string) $activeMappedManager->id, (string) $timeline->actor_id);

        // D1. Properly received finance-origin asset can be confirmed by accountant
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$assetId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');

        // C. Finance-origin asset manually marked pending_accountant WITHOUT a valid receipt -> rejected by both entry points
        $tamperedAsset = Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'FA-TAMPER-001',
            'name' => 'No Receipt Finance Asset',
            'category' => 'kitchen',
            'branch_id' => $this->branchA->id,
            'cost' => 10000,
            'original_value_documented' => true,
            'book_value' => 10000,
            'useful_life_months' => 60,
            'case_type' => 'acc_register',
            'status' => 'pending_accountant',
        ]);
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$tamperedAsset->id}/confirm")
            ->assertStatus(422);
        $this->actingAs($accountant, 'sanctum')
            ->patchJson("/api/v1/company/me/assets/{$tamperedAsset->id}", ['status' => 'confirmed'])
            ->assertStatus(422);

        // D2. Branch-origin asset (case_type = branch_upload) still confirms cleanly via both paths
        $branchUploadAsset = Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'FA-BR-UP-001',
            'name' => 'Branch Upload Asset',
            'category' => 'kitchen',
            'branch_id' => $this->branchA->id,
            'cost' => 0,
            'original_value_documented' => false,
            'book_value' => 0,
            'useful_life_months' => 60,
            'case_type' => 'branch_upload',
            'status' => 'pending_accountant',
            'submitted_by_id' => $activeMappedManager->id,
            'received_by_id' => $activeMappedManager->id,
            'received_at' => now(),
        ]);
        $this->actingAs($accountant, 'sanctum')
            ->postJson("/api/v1/accountant/assets/{$branchUploadAsset->id}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_r4_dashboard_query_contract_filters_brand_year_category_and_branch_report(): void
    {
        $brand1 = \Modules\Admin\Models\AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Brand One',
            'status' => 'active',
        ]);
        $brand2 = \Modules\Admin\Models\AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Brand Two',
            'status' => 'active',
        ]);
        $outOfScopeBranch = Branch::factory()->create([
            'asab_company_id' => $this->company->id,
            'asab_brand_id' => $brand2->id,
            'name' => 'Out Of Scope Branch',
        ]);
        $this->branchA->update(['asab_brand_id' => $brand1->id]);
        $this->branchB->update(['asab_brand_id' => $brand2->id]);

        $accountant = $this->userWithRole('accountant', 'branch', [$this->branchA->id, $this->branchB->id]);

        // Create 22 assets across branchA (brand1) and branchB (brand2), plus 2 out-of-scope
        for ($i = 1; $i <= 12; $i++) {
            Asset::withoutGlobalScope('tenant')->create([
                'company_id' => $this->company->id,
                'public_id' => sprintf('FA-Q-A%02d', $i),
                'name' => "Kitchen A {$i}",
                'category' => $i % 2 === 0 ? 'kitchen' : 'معدات مطبخ',
                'branch_id' => $this->branchA->id,
                'cost' => 10000,
                'original_value_documented' => true,
                'book_value' => 8000,
                'useful_life_months' => 60,
                'case_type' => 'acc_register',
                'status' => 'active',
                'purchased_at' => '2024-06-15 00:00:00',
            ]);
        }
        for ($i = 1; $i <= 10; $i++) {
            Asset::withoutGlobalScope('tenant')->create([
                'company_id' => $this->company->id,
                'public_id' => sprintf('FA-Q-B%02d', $i),
                'name' => "Tech B {$i}",
                'category' => 'tech',
                'branch_id' => $this->branchB->id,
                'cost' => $i === 1 ? 0 : 20000,
                'original_value_documented' => $i !== 1,
                'book_value' => 15000,
                'useful_life_months' => 48,
                'case_type' => 'branch_upload',
                'status' => 'pending_accountant',
                'purchased_at' => '2025-02-10 00:00:00',
            ]);
        }
        Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'FA-Q-OOS',
            'name' => 'Out Of Scope Kitchen',
            'category' => 'kitchen',
            'branch_id' => $outOfScopeBranch->id,
            'cost' => 99900,
            'original_value_documented' => true,
            'book_value' => 99900,
            'useful_life_months' => 60,
            'case_type' => 'acc_register',
            'status' => 'active',
            'purchased_at' => '2024-06-15 00:00:00',
        ]);

        // Category=kitchen matches both 'kitchen' and 'معدات مطبخ', excludes out-of-scope
        $kitchenRes = $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/accountant/assets?category=kitchen&page=1&pageSize=20')
            ->assertOk();
        $this->assertSame(12, $kitchenRes->json('meta.total'));
        $this->assertCount(12, $kitchenRes->json('data'));

        // Brand + branch + status + year combination
        $comboRes = $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/accountant/assets?brandId={$brand2->id}&branchId={$this->branchB->id}&category=tech&status=pending_accountant&year=2025&page=1&pageSize=5")
            ->assertOk();
        $this->assertSame(10, $comboRes->json('meta.total'));
        $this->assertCount(5, $comboRes->json('data'));

        // meta.branchReport reflects all 10 matching records in branchB (9 * 20000 = 180000), not just the 5 on page 1
        $branchBReport = collect($comboRes->json('meta.branchReport'))->firstWhere('branchId', $this->branchB->id);
        $this->assertNotNull($branchBReport);
        $this->assertSame(10, $branchBReport['count']);
        $this->assertSame(180000, $branchBReport['totalCostHalalas']);
        $this->assertSame(150000, $branchBReport['totalBookHalalas']);

        // meta.brands includes only authorized brands
        $brandIds = collect($comboRes->json('meta.brands'))->pluck('id')->all();
        $this->assertContains((string) $brand1->id, $brandIds);
        $this->assertContains((string) $brand2->id, $brandIds);
    }
}
