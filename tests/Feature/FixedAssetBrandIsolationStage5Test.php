<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Tests\Concerns\LinksMobileBrandScope;
use Tests\TestCase;

class FixedAssetBrandIsolationStage5Test extends TestCase
{
    use LinksMobileBrandScope, RefreshDatabase;

    public function test_brand_owner_control_panel_and_reference_branches_are_strictly_brand_scoped(): void
    {
        $company = AsabCompany::create(['name' => 'Stage 5 Co', 'code' => 'S5C']);
        $brandA = AsabBrand::create(['company_id' => $company->id, 'name' => 'Brand A', 'code' => 'BA']);
        $brandB = AsabBrand::create(['company_id' => $company->id, 'name' => 'Brand B', 'code' => 'BB']);

        $branchA1 = Branch::create(['id' => (string) Str::uuid(), 'name' => 'Branch A1', 'location' => 'Riyadh', 'asab_company_id' => $company->id, 'asab_brand_id' => $brandA->id]);
        $branchA2 = Branch::create(['id' => (string) Str::uuid(), 'name' => 'Branch A2', 'location' => 'Riyadh', 'asab_company_id' => $company->id, 'asab_brand_id' => $brandA->id]);
        $branchB1 = Branch::create(['id' => (string) Str::uuid(), 'name' => 'Foreign Brand B1', 'location' => 'Jeddah', 'asab_company_id' => $company->id, 'asab_brand_id' => $brandB->id]);

        $ownerA = BrandOwner::create([
            'id' => (string) Str::uuid(),
            'name' => 'Owner A',
            'email' => 'owner-a-iso@test.local',
            'password' => bcrypt('secret'),
            'role' => 'brand_owner',
            'is_active' => true,
            'status' => 'active',
            'branch_id' => $branchA1->id,
        ]);
        $this->linkBrandOwner($ownerA, $branchA1, $branchA2);

        $managerA = BranchManager::create([
            'id' => (string) Str::uuid(),
            'name' => 'Manager A',
            'email' => 'manager-a-iso@test.local',
            'password' => bcrypt('secret'),
            'role' => 'branch_manager',
            'branch_id' => $branchA1->id,
        ]);

        $zoneA = AssetZone::create(['id' => (string) Str::uuid(), 'name' => 'Zone A', 'branch_id' => $branchA1->id]);
        $zoneB = AssetZone::create(['id' => (string) Str::uuid(), 'name' => 'Zone B', 'branch_id' => $branchB1->id]);
        $type = AssetType::create(['id' => (string) Str::uuid(), 'name' => 'Equipment']);

        FixedAsset::create([
            'id' => (string) Str::uuid(), 'code' => 'FA-ISO-A1', 'name' => 'Asset A1', 'branch_id' => $branchA1->id,
            'zone_id' => $zoneA->id, 'type_id' => $type->id, 'status' => AssetStatus::EXCELLENT->value,
            'value' => 1000, 'quantity' => 1, 'barcode' => 'BC-A1',
        ]);
        FixedAsset::create([
            'id' => (string) Str::uuid(), 'code' => 'FA-ISO-B1', 'name' => 'Asset Foreign B1', 'branch_id' => $branchB1->id,
            'zone_id' => $zoneB->id, 'type_id' => $type->id, 'status' => AssetStatus::PROBLEM->value,
            'value' => 99999, 'quantity' => 1, 'barcode' => 'BC-B1',
        ]);

        // 1. Brand Owner Control Panel must only see Brand A branches & assets
        $panelRes = $this->actingAs($ownerA, 'sanctum')
            ->getJson('/api/v1/brand-owner/control-panel')
            ->assertOk();

        $this->assertSame(1, $panelRes->json('data.strategic_overview.total_chain_assets'));
        $this->assertSame(2, $panelRes->json('data.strategic_overview.branches_count'));
        $this->assertSame('Stable', $panelRes->json('data.strategic_overview.critical_value_impact'));
        $branchNames = collect($panelRes->json('data.branch_performance.items'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Branch A1', 'Branch A2'], $branchNames);
        $this->assertNotContains('Foreign Brand B1', $branchNames);

        // 2. Branch Manager transfer destination branches must only return same-brand branches
        $branchesRes = $this->actingAs($managerA, 'sanctum')
            ->getJson('/api/v1/branch-manager/fixed-assets/branches')
            ->assertOk();

        $rawBranches = $branchesRes->json('data.data') ?? $branchesRes->json('data.items') ?? $branchesRes->json('data');
        $destNames = collect($rawBranches)->map(fn ($b) => $b['name'] ?? $b['branchName'] ?? null)->values()->all();
        $this->assertSame(['Branch A2'], $destNames);
        $this->assertNotContains('Foreign Brand B1', $destNames);
    }
}
