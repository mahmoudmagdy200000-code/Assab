<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Tests\TestCase;

class FixedAssetSearchStage5Test extends TestCase
{
    use RefreshDatabase;

    public function test_branch_manager_can_search_by_text_query_sort_and_image_within_branch(): void
    {
        $company = AsabCompany::create(['name' => 'Search Co', 'code' => 'SRCH']);
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'Search Brand', 'code' => 'SB']);

        $branchA = Branch::create([
            'id' => (string) Str::uuid(),
            'name' => 'Branch A',
            'location' => 'Riyadh',
            'asab_company_id' => $company->id,
            'asab_brand_id' => $brand->id,
        ]);
        $branchB = Branch::create([
            'id' => (string) Str::uuid(),
            'name' => 'Branch B',
            'location' => 'Jeddah',
            'asab_company_id' => $company->id,
            'asab_brand_id' => $brand->id,
        ]);

        $managerA = BranchManager::create([
            'id' => (string) Str::uuid(),
            'name' => 'Manager A',
            'email' => 'manager-search-a@test.local',
            'password' => bcrypt('secret'),
            'role' => 'branch_manager',
            'branch_id' => $branchA->id,
        ]);

        $zoneA = AssetZone::create(['id' => (string) Str::uuid(), 'name' => 'Kitchen Zone', 'branch_id' => $branchA->id]);
        $zoneB = AssetZone::create(['id' => (string) Str::uuid(), 'name' => 'Other Zone', 'branch_id' => $branchB->id]);
        $type = AssetType::create(['id' => (string) Str::uuid(), 'name' => 'Appliances']);

        FixedAsset::create([
            'id' => (string) Str::uuid(),
            'code' => 'FA-ESPRESSO-01',
            'name' => 'Espresso Machine Pro',
            'branch_id' => $branchA->id,
            'zone_id' => $zoneA->id,
            'type_id' => $type->id,
            'status' => AssetStatus::EXCELLENT->value,
            'value' => 12000,
            'image' => 'fixed-assets/photos/espresso-machine.png',
        ]);
        FixedAsset::create([
            'id' => (string) Str::uuid(),
            'code' => 'FA-GRINDER-02',
            'name' => 'Coffee Grinder Lite',
            'branch_id' => $branchA->id,
            'zone_id' => $zoneA->id,
            'type_id' => $type->id,
            'status' => AssetStatus::NEED_ATTENTION->value,
            'value' => 3000,
            'image' => 'fixed-assets/photos/grinder.png',
        ]);
        FixedAsset::create([
            'id' => (string) Str::uuid(),
            'code' => 'FA-ESPRESSO-B',
            'name' => 'Espresso Foreign Branch B',
            'branch_id' => $branchB->id,
            'zone_id' => $zoneB->id,
            'type_id' => $type->id,
            'status' => AssetStatus::EXCELLENT->value,
            'value' => 99999,
            'image' => 'fixed-assets/photos/espresso-b.png',
        ]);

        // 1. General text query without zone/type/employee/date must succeed and scope strictly to Branch A
        $textRes = $this->actingAs($managerA, 'sanctum')
            ->postJson('/api/v1/branch-manager/fixed-assets/assets/search', [
                'search_type' => 'general',
                'query' => 'Espresso',
            ])
            ->assertOk();

        $textItems = $textRes->json('data.data.items');
        $this->assertCount(1, $textItems);
        $this->assertSame('Espresso Machine Pro', $textItems[0]['name']);

        // 2. General search with sort_by = value_desc across all branch A items
        $sortRes = $this->actingAs($managerA, 'sanctum')
            ->postJson('/api/v1/branch-manager/fixed-assets/assets/search', [
                'search_type' => 'general',
                'sort_by' => 'value_desc',
            ])
            ->assertOk();

        $sortedNames = collect($sortRes->json('data.data.items'))->pluck('name')->all();
        $this->assertSame(['Espresso Machine Pro', 'Coffee Grinder Lite'], $sortedNames);

        // 3. Image upload search returns matching photo-backed branch asset and isolates foreign branches
        $imageRes = $this->actingAs($managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
                'image' => UploadedFile::fake()->image('espresso.png'),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $imageNames = collect($imageRes->json('data.data.items'))->pluck('name')->all();
        $this->assertContains('Espresso Machine Pro', $imageNames);
        $this->assertNotContains('Espresso Foreign Branch B', $imageNames);
    }
}
