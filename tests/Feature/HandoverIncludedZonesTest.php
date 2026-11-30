<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\Handover;
use Modules\FixedAssets\Services\ReceiveAssetsService;
use Tests\Concerns\BuildsFixedAssetsTransfer;
use Tests\Support\FixedAssetsMysqlTestDatabase;
use Tests\TestCase;

class HandoverIncludedZonesTest extends TestCase
{
    use BuildsFixedAssetsTransfer;
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && app()->environment('testing')) {
            return;
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();
    }

    public function test_rejected_included_zones_only_returns_current_assets_of_the_branch(): void
    {
        [$moved, $sender, $receiver, , $owner, , $receipt] = $this->transferFixture();
        $formerZone = AssetZone::create(['name' => 'Historical zone', 'branch_id' => $sender->branch_id]);
        $currentZone = AssetZone::create(['name' => 'Current source zone', 'branch_id' => $sender->branch_id]);
        $moved->update(['zone_id' => $formerZone->id]);
        $stays = FixedAsset::create([
            'name' => 'Retained asset', 'code' => 'RETAINED', 'branch_id' => $sender->branch_id,
            'zone_id' => $formerZone->id, 'status' => 'problem', 'value' => '40.25',
        ]);
        $passed = FixedAsset::create([
            'name' => 'Passed inspection', 'code' => 'PASSED', 'branch_id' => $sender->branch_id,
            'zone_id' => $currentZone->id, 'status' => 'excellent', 'value' => '15.50',
        ]);
        $handover = Handover::create([
            'session_code' => 'REJECTED-ZONES', 'branch_id' => $sender->branch_id, 'sender_id' => $sender->id,
            'recipient_type' => $sender->getMorphClass(), 'recipient_id' => $sender->id, 'status' => 'completed',
            'note' => 'Historical inspection', 'started_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        foreach ([[$moved, 'problem'], [$stays, 'problem'], [$passed, 'excellent']] as [$asset, $inspection]) {
            $handover->items()->create([
                'asset_id' => $asset->id, 'zone_id' => $asset->zone_id, 'zone_name_snapshot' => $asset->zone->name,
                'asset_name_snapshot' => $asset->name, 'asset_code_snapshot' => $asset->code,
                'value_snapshot' => $asset->value, 'recipient_inspection' => $inspection,
            ]);
        }
        $history = $handover->items()->orderBy('id')->get()->toArray();
        $url = '/api/v1/branch-manager/fixed-assets/handover/included-zones';
        $this->actingAs($sender, 'sanctum')->getJson($url.'?status_filter=rejected')->assertOk()
            ->assertJsonPath('data.totalIncludedItems', 2)->assertJsonPath('data.totalValueOfIncludedZones', 61.25);

        $transfer = $this->createTransfer($moved, $sender, $receiver);
        $this->approveTransfer($transfer, $sender, $receiver, $owner);
        app(ReceiveAssetsService::class)->confirmSingle($transfer->id, 'from_branch', $receipt, $receiver);
        $this->assertNotNull($transfer->fresh()->received_at);
        $this->assertSame($receiver->branch_id, $moved->refresh()->branch_id);
        $this->assertSame($receipt['assignedZoneId'], $moved->zone_id);
        $moved->update(['name' => 'Destination equipment', 'image' => 'destination-equipment.png', 'value' => '9123.45', 'status' => 'need_attention']);
        $stays->update(['zone_id' => $currentZone->id, 'status' => 'excellent', 'value' => '50.25']);

        $global = $this->getJson($url.'?status_filter=global')->assertOk()
            ->assertJsonPath('data.totalIncludedItems', 2)->assertJsonPath('data.totalValueOfIncludedZones', 65.75)
            ->assertJsonPath('data.includedZones.0.zoneID', $currentZone->id)->assertJsonCount(1, 'data.includedZones')
            ->assertJsonCount(2, 'data.includedZones.0.assetsInZone')->assertDontSee($moved->id);
        $this->getJson($url)->assertOk()->assertExactJson($global->json());

        $this->getJson($url.'?status_filter=rejected')->assertOk()
            ->assertJsonPath('data.totalIncludedItems', 1)->assertJsonPath('data.totalValueOfIncludedZones', 50.25)
            ->assertJsonCount(1, 'data.includedZones')->assertJsonPath('data.includedZones.0.zoneID', $currentZone->id)
            ->assertJsonPath('data.includedZones.0.zoneName', $currentZone->name)
            ->assertJsonCount(1, 'data.includedZones.0.assetsInZone')
            ->assertJsonPath('data.includedZones.0.assetsInZone.0.assetId', $stays->id)
            ->assertJsonPath('data.includedZones.0.assetsInZone.0.assetName', 'Retained asset')
            ->assertJsonPath('data.includedZones.0.assetsInZone.0.totalExcellentConditionQuantityInZone', 1)
            ->assertDontSee($moved->id)->assertDontSee('Destination equipment')->assertDontSee('destination-equipment.png')
            ->assertDontSee('Destination zone')->assertDontSee($receipt['assignedZoneId'])->assertDontSee('9123.45');
        $stays->delete();
        $this->getJson($url.'?status_filter=rejected')->assertOk()->assertJsonPath('data', [
            'totalIncludedItems' => 0,
            'totalValueOfIncludedZones' => 0,
            'includedZones' => [],
        ]);
        $this->assertSame($history, $handover->items()->orderBy('id')->get()->toArray());
    }
}
