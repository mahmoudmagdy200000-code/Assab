<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\ReviewAuditRequest;
use Tests\TestCase;

class InitialAuditZonesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/branch-manager/fixed-assets';

    private function manager(AsabBrand $brand): BranchManager
    {
        $branch = Branch::factory()->create([
            'asab_company_id' => $brand->company_id,
            'asab_brand_id' => $brand->id,
        ]);

        return BranchManager::factory()->create(['branch_id' => $branch->id]);
    }

    private function brand(?AsabCompany $company = null): AsabBrand
    {
        $company ??= AsabCompany::create(['name' => fake()->unique()->company()]);

        return AsabBrand::create(['company_id' => $company->id, 'name' => fake()->unique()->company()]);
    }

    public function test_zone_lifecycle_and_branch_inventory_use_the_existing_reference_contract(): void
    {
        $owner = $this->manager($this->brand());
        $this->actingAs($owner, 'sanctum');
        $zoneId = $this->postJson(self::API.'/zones', [
            'name' => '  Initial Audit Zone  ',
            'branch_id' => $this->manager($this->brand())->branch_id,
        ])->assertCreated()->assertJsonPath('data.name', 'Initial Audit Zone')->json('data.id');

        $this->assertDatabaseHas('asset_zones', ['id' => $zoneId, 'branch_id' => $owner->branch_id]);
        $this->postJson(self::API.'/zones', ['name' => '   '])->assertUnprocessable();
        $this->postJson(self::API.'/zones', ['name' => 'Initial Audit Zone'])->assertUnprocessable();
        $this->patchJson(self::API.'/zones/'.$zoneId, ['name' => 'Renamed Audit Zone'])->assertOk();
        $this->getJson(self::API.'/zones')->assertOk()
            ->assertJsonPath('data.data.0.name', 'Renamed Audit Zone')
            ->assertJsonPath('data.data.0.assetCount', 0)
            ->assertJsonPath('data.assetCounts.recorded', 0);

        $this->deleteJson(self::API.'/zones/'.$zoneId)->assertOk();
        $this->assertSoftDeleted('asset_zones', ['id' => $zoneId]);
        $this->getJson(self::API.'/zones')->assertJsonCount(0, 'data.data');
        $this->postJson(self::API.'/zones', ['name' => 'Renamed Audit Zone'])
            ->assertCreated()->assertJsonPath('data.id', $zoneId);
    }

    public function test_registration_refreshes_counts_and_current_and_historical_references_block_deletion(): void
    {
        Storage::fake('local');
        $owner = $this->manager($this->brand());
        $this->actingAs($owner, 'sanctum');
        $zones = self::API.'/zones';
        $active = $this->postJson($zones, ['name' => 'Active Audit Zone'])->assertCreated()->json('data.id');
        $historical = $this->postJson($zones, ['name' => 'Historical Zone'])->assertCreated()->json('data.id');
        ReviewAuditRequest::create(['branch_id' => $owner->branch_id, 'zone_id' => $historical])->delete();

        $asset = $this->post(self::API.'/register', [
            'name' => 'Synthetic audit asset',
            'assignedZoneId' => $active,
            'condition' => 'maintenance',
            'assetImage' => UploadedFile::fake()->image('asset.png'),
            'invoiceImage' => UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'pending_accountant');
        $assetId = $asset->json('data.fixedAssetId');

        $this->assertDatabaseHas('fixed_assets', ['id' => $assetId, 'zone_id' => $active]);
        $this->getJson($zones)->assertOk()
            ->assertJsonPath('data.data.0.assetCount', 1)
            ->assertJsonPath('data.data.1.assetCount', 0)
            ->assertJsonPath('data.assetCounts', ['recorded' => 1, 'excellent' => 0, 'maintenance' => 1, 'problem' => 0]);
        $this->deleteJson($zones.'/'.$active)->assertConflict();
        $this->deleteJson($zones.'/'.$historical)->assertConflict();

        FixedAsset::findOrFail($assetId)->delete();
        $this->getJson($zones)->assertJsonPath('data.data.0.assetCount', 0);
        $this->deleteJson($zones.'/'.$active)->assertConflict();

        $deletedZone = AssetZone::create(['branch_id' => $owner->branch_id, 'name' => 'Removed Zone']);
        $deletedZone->delete();
        $this->post(self::API.'/register', [
            'name' => 'Synthetic stale zone asset',
            'assignedZoneId' => $deletedZone->id,
            'assetImage' => UploadedFile::fake()->image('asset.png'),
            'invoiceImage' => UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseMissing('fixed_assets', ['name' => 'Synthetic stale zone asset']);
    }

    public function test_zone_reads_writes_and_assignment_are_scoped_to_the_manager_branch(): void
    {
        $brand = $this->brand();
        $owner = $this->manager($brand);
        $this->actingAs($owner, 'sanctum');
        $zone = $this->postJson(self::API.'/zones', ['name' => 'Private Zone'])->assertCreated()->json('data.id');
        $asset = FixedAsset::create([
            'branch_id' => $owner->branch_id, 'code' => 'SYN-ZONE', 'name' => 'Synthetic zone inventory',
            'zone_id' => $zone, 'status' => AssetStatus::PROBLEM,
        ]);

        foreach ([$this->manager($brand), $this->manager($this->brand($brand->company)), $this->manager($this->brand())] as $foreign) {
            $this->actingAs($foreign, 'sanctum');
            $this->getJson(self::API.'/zones')->assertOk()->assertJsonCount(0, 'data.data')
                ->assertJsonPath('data.assetCounts.recorded', 0);
            $this->patchJson(self::API.'/zones/'.$zone, ['name' => 'Foreign Rename'])->assertNotFound();
            $this->deleteJson(self::API.'/zones/'.$zone)->assertNotFound();
        }

        $foreignZone = AssetZone::create(['branch_id' => $foreign->branch_id, 'name' => 'Outside Zone']);
        $this->actingAs($owner, 'sanctum')->patchJson(self::API.'/assets/'.$asset->id.'/settings', [
            'new_zone_id' => $foreignZone->id,
        ])->assertUnprocessable();
        $this->assertSame($zone, $asset->fresh()->zone_id);
        $this->assertSame('Private Zone', AssetZone::findOrFail($zone)->name);

        $brandOwner = BrandOwner::create([
            'name' => 'Synthetic Brand Owner', 'email' => 'audit-owner@example.test', 'password' => 'synthetic-secret',
        ]);
        $this->actingAs($brandOwner, 'sanctum')->postJson(self::API.'/zones', ['name' => 'Wrong Role'])->assertForbidden();
    }

    public function test_registration_with_quantity_greater_than_one_counts_one_asset_record_and_preserves_physical_quantities(): void
    {
        Storage::fake('local');
        $owner = $this->manager($this->brand());
        $this->actingAs($owner, 'sanctum');
        $zoneId = $this->postJson(self::API.'/zones', ['name' => 'Bulk Kitchen Zone'])->assertCreated()->json('data.id');

        $reg = $this->post(self::API.'/register', [
            'name' => 'Commercial Blender',
            'assignedZoneId' => $zoneId,
            'quantity' => 5,
            'condition' => 'excellent',
            'costHalalas' => 150000,
            'assetImage' => UploadedFile::fake()->image('blender.png'),
            'invoiceImage' => UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $asabAssetId = $reg->json('data.id');
        $this->assertDatabaseHas('asab_assets', [
            'id' => $asabAssetId,
            'quantity' => 5,
            'qty_excellent' => 5,
            'qty_maintenance' => 0,
            'qty_problem' => 0,
        ]);
        $this->assertDatabaseCount('fixed_assets', 1);

        $this->getJson(self::API.'/zones')->assertOk()
            ->assertJsonPath('data.data.0.assetCount', 1)
            ->assertJsonPath('data.assetCounts', ['recorded' => 1, 'excellent' => 1, 'maintenance' => 0, 'problem' => 0]);
    }
}
