<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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

        // 3. Real image-content search: matches renamed/re-encoded identical visual content,
        //    returns 0 for unrelated visual content, rejects invalid uploads, and isolates branches.
        Storage::fake('public');
        $espressoImg = imagecreatetruecolor(64, 64);
        imagefilledrectangle($espressoImg, 0, 0, 31, 63, imagecolorallocate($espressoImg, 20, 20, 20));
        imagefilledrectangle($espressoImg, 32, 0, 63, 63, imagecolorallocate($espressoImg, 240, 240, 240));
        ob_start();
        imagepng($espressoImg);
        $espressoBytes = ob_get_clean();
        imagedestroy($espressoImg);
        Storage::disk('public')->put('fixed-assets/photos/espresso-machine.png', $espressoBytes);

        $otherBrand = AsabBrand::create(['company_id' => $company->id, 'name' => 'Other Brand']);
        $otherBrandBranch = Branch::factory()->create([
            'asab_company_id' => $company->id, 'asab_brand_id' => $otherBrand->id,
        ]);
        FixedAsset::create([
            'code' => 'FOREIGN-BRAND', 'name' => 'Identical photo in another brand',
            'branch_id' => $otherBrandBranch->id, 'image' => 'fixed-assets/photos/espresso-b.png',
            'status' => AssetStatus::EXCELLENT->value, 'value' => 1,
        ]);

        // Unrelated pattern for Grinder
        $grinderImg = imagecreatetruecolor(64, 64);
        imagefilledrectangle($grinderImg, 0, 0, 31, 63, imagecolorallocate($grinderImg, 20, 20, 20));
        imagefilledrectangle($grinderImg, 32, 0, 63, 63, imagecolorallocate($grinderImg, 240, 240, 240));
        imagefilledrectangle($grinderImg, 40, 8, 42, 11, imagecolorallocate($grinderImg, 35, 35, 35));
        ob_start();
        imagepng($grinderImg);
        $grinderBytes = ob_get_clean();
        imagedestroy($grinderImg);
        Storage::disk('public')->put('fixed-assets/photos/grinder.png', $grinderBytes);
        Storage::disk('public')->put('fixed-assets/photos/espresso-b.png', $espressoBytes);

        // Upload with completely unrelated filename "renamed-upload.png" -> must still match Espresso Machine Pro in Branch A only
        $matchRes = $this->actingAs($managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
                'image' => UploadedFile::fake()->createWithContent('renamed-upload.png', $espressoBytes),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $matchedNames = collect($matchRes->json('data.data.items'))->pluck('name')->all();
        $this->assertSame(['Espresso Machine Pro'], $matchedNames);

        // The same decoded PNG saved with different compression still matches.
        $reencoded = imagecreatefromstring($espressoBytes);
        ob_start();
        imagepng($reencoded, null, 0);
        $reencodedBytes = ob_get_clean();
        $this->assertNotSame(hash('sha256', $espressoBytes), hash('sha256', $reencodedBytes));
        $this->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
            'image' => UploadedFile::fake()->createWithContent('reencoded.png', $reencodedBytes),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'data.data.items')
            ->assertJsonPath('data.data.items.0.name', 'Espresso Machine Pro');

        // The small detail distinguishes this photo despite near-identical downsampled colors.
        $this->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
            'image' => UploadedFile::fake()->createWithContent('espresso-machine.png', $grinderBytes),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'data.data.items')
            ->assertJsonPath('data.data.items.0.name', 'Coffee Grinder Lite');

        // Upload unrelated image with deceptive filename "espresso.png" -> must return 0 matches (no filename fallback)
        $noiseImg = imagecreatetruecolor(64, 64);
        imagefilledrectangle($noiseImg, 0, 0, 63, 63, imagecolorallocate($noiseImg, 128, 128, 128));
        imagefilledrectangle($noiseImg, 0, 0, 15, 63, imagecolorallocate($noiseImg, 255, 255, 255));
        ob_start();
        imagepng($noiseImg);
        $noiseBytes = ob_get_clean();
        imagedestroy($noiseImg);

        $noMatchRes = $this->actingAs($managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
                'image' => UploadedFile::fake()->createWithContent('espresso.png', $noiseBytes),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertCount(0, $noMatchRes->json('data.data.items'));
        $this->assertSame(0, $noMatchRes->json('data.data.summary.total_items_matching_search'));

        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $oversizedHeader = 'IHDR'.pack('NNCCCCC', 8192, 8192, 8, 2, 0, 0, 0);
        $oversized = substr($espressoBytes, 0, 16).substr($oversizedHeader, 4).pack('N', crc32($oversizedHeader)).substr($espressoBytes, 33);
        $this->assertSame(8192, getimagesizefromstring($oversized)[0]);
        foreach (['unsupported.gif' => $gif, 'too-many-pixels.png' => $oversized] as $name => $content) {
            $this->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
                'image' => UploadedFile::fake()->createWithContent($name, $content),
            ], ['Accept' => 'application/json'])->assertUnprocessable();
        }

        // Invalid non-image upload -> 422
        $this->actingAs($managerA, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/assets/search-image', [
                'image' => UploadedFile::fake()->createWithContent('bad.txt', 'not-an-image'),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }
}
