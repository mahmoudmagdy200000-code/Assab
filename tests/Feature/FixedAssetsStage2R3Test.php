<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\AssetCustodyTransfer;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\ReceiveItem;
use Modules\FixedAssets\Models\ReceiveSession;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Models\TransferDisposalRequest;
use Modules\FixedAssets\Services\ReceiveAssetsService;
use Tests\Concerns\BuildsFixedAssetsTransfer;
use Tests\Support\FixedAssetsMysqlTestDatabase;
use Tests\TestCase;

class FixedAssetsStage2R3Test extends TestCase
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

    public function test_historical_linked_receipt_preserves_movement_and_allows_a_subsequent_transfer(): void
    {
        [$asset, $sender, $receiver, $third, $owner, $brand, $payload] = $this->transferFixture();
        $web = Asset::create([
            'company_id' => $brand->company_id, 'public_id' => 'FA-R3-HIST',
            'name' => $asset->name, 'branch_id' => $sender->branch_id, 'status' => 'confirmed',
        ]);
        $pending = PendingReceipt::create([
            'asab_asset_id' => $web->id, 'asset_name' => $asset->name, 'asset_code' => $asset->code,
            'recipient_branch_id' => $sender->branch_id, 'status' => 'received', 'received_at' => now(),
        ]);
        $session = ReceiveSession::create([
            'recipient_branch_id' => $sender->branch_id, 'received_by_id' => $sender->id,
            'type' => 'from_finance', 'received_at' => now(),
        ]);
        ReceiveItem::create([
            'fixed_asset_id' => $asset->id, 'pending_receipt_id' => $pending->id, 'receive_session_id' => $session->id,
            'assigned_zone_id' => $payload['assignedZoneId'], 'asset_type_id' => $payload['assetTypeId'],
        ]);
        $item = $this->createTransfer($asset, $sender, $receiver);
        $this->approveTransfer($item, $sender, $receiver, $owner);
        app(ReceiveAssetsService::class)->confirmSingle($item->id, 'from_branch', $payload, $receiver);
        $item->refresh()->update(['received_at' => null, 'received_by_id' => null, 'received_branch_id' => null]);

        $this->assertNull($asset->fresh()->asab_asset_id);
        $this->assertNull($item->fresh()->received_at);
        $this->assertSame($receiver->branch_id, $web->fresh()->branch_id);
        $this->actingAs($sender, 'sanctum')->getJson($this->historyUrl($asset->id))->assertOk()
            ->assertJsonPath('data.data.transfers.transfers.0.id', $item->id)
            ->assertJsonPath('data.data.transfers.transfers.0.actorId', $receiver->id);
        $this->assertSame($asset->id, $this->createTransfer($asset, $receiver, $third)->asset_id);
        $this->assertSame(1, AssetCustodyTransfer::where('source_transfer_item_id', $item->id)->count());
    }

    public function test_historical_unlinked_receipt_requires_unambiguous_session_and_asset_evidence(): void
    {
        [$asset, $sender, $receiver, $third, $owner, , $payload] = $this->transferFixture();
        $this->freezeSecond();
        $item = $this->createTransfer($asset, $sender, $receiver);
        $this->approveTransfer($item, $sender, $receiver, $owner);
        app(ReceiveAssetsService::class)->confirmSingle($item->id, 'from_branch', $payload, $receiver);
        $item->refresh()->update([
            'status' => 'pending_final_approval', 'received_at' => null,
            'received_by_id' => null, 'received_branch_id' => null,
        ]);
        $duplicate = ReceiveSession::where('type', 'from_branch')->sole()->replicate();
        $duplicate->save();

        $this->actingAs($sender, 'sanctum')->getJson($this->historyUrl($asset->id))->assertNotFound();
        try {
            $this->createTransfer($asset, $receiver, $third);
            $this->fail('Ambiguous evidence must leave the prior transfer active.');
        } catch (\RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }
        $duplicate->delete();
        $this->actingAs($sender, 'sanctum')->getJson($this->historyUrl($asset->id))->assertOk()
            ->assertJsonPath('data.data.transfers.transfers.0.id', $item->id);
        $this->assertSame($asset->id, $this->createTransfer($asset, $receiver, $third)->asset_id);
    }

    public function test_former_branch_only_reads_movements_it_participated_in_and_cannot_generate_report(): void
    {
        [$asset, $sender, $receiver, $third, $owner, , $payload] = $this->transferFixture();
        $first = $this->createTransfer($asset, $sender, $receiver);
        $this->approveTransfer($first, $sender, $receiver, $owner);
        app(ReceiveAssetsService::class)->confirmSingle($first->id, 'from_branch', $payload, $receiver);
        $second = $this->createTransfer($asset, $receiver, $third);
        $this->approveTransfer($second, $receiver, $third, $owner);
        $payload['assignedZoneId'] = \Modules\FixedAssets\Models\AssetZone::create([
            'name' => 'Current private zone', 'branch_id' => $third->branch_id, 'is_active' => true,
        ])->id;
        app(ReceiveAssetsService::class)->confirmSingle($second->id, 'from_branch', $payload, $third);
        $asset->update(['name' => 'Current private name', 'image' => 'current-private.jpg']);

        $this->actingAs($sender, 'sanctum')->getJson($this->historyUrl($asset->id))->assertOk()
            ->assertJsonCount(1, 'data.data.transfers.transfers')
            ->assertJsonPath('data.data.transfers.transfers.0.id', $first->id)
            ->assertJsonMissingPath('data.data.financial')
            ->assertJsonMissingPath('data.data.photos')
            ->assertJsonMissing(['assetName' => 'Current private name', 'location' => 'Current private zone']);
        $this->postJson($this->historyUrl($asset->id).'/report')->assertNotFound();
        $this->getJson('/api/v1/branch-manager/fixed-assets/receive-assets/'.$first->id)
            ->assertOk()->assertJsonPath('data.assetName', '');
        $this->getJson('/api/v1/branch-manager/fixed-assets/requests/transfers/'.$first->id)
            ->assertOk()->assertJsonPath('data.data.asset.name', '');
        $this->actingAs($receiver, 'sanctum')->getJson($this->historyUrl($asset->id))->assertOk()
            ->assertJsonCount(2, 'data.data.transfers.transfers');
        $this->actingAs($third, 'sanctum')->getJson($this->historyUrl($asset->id))->assertOk()
            ->assertJsonPath('data.data.assetName', 'Current private name');
    }

    public function test_approval_decisions_and_events_share_a_timestamp_even_if_writes_cross_a_second(): void
    {
        [$asset, $sender, $receiver, , $owner, , $payload] = $this->transferFixture();
        $item = $this->createTransfer($asset, $sender, $receiver);
        $this->freezeSecond();
        $tick = static fn () => Carbon::setTestNow(now()->addSecond());
        TransferDisposalRequest::updated($tick);
        TransferDisposalItem::updated($tick);

        try {
            $this->approveTransfer($item, $sender, $receiver, $owner);
            $item->refresh();
            $request = $item->request;
            $source = $request->timelines()->where('event_type', 'approved')->sole();
            $destination = $item->timelines()->where('event_type', 'approved')->where('actor_id', $receiver->id)->sole();
            $final = $item->timelines()->where('event_type', 'approved')->where('actor_id', $owner->id)->sole();

            $this->assertEquals($request->approved_at, $source->occurred_at);
            $this->assertEquals($item->dest_decided_at, $destination->occurred_at);
            $this->assertEquals($item->bo_decided_at, $final->occurred_at);
            app(ReceiveAssetsService::class)->confirmSingle($item->id, 'from_branch', $payload, $receiver);
            $this->assertSame($receiver->branch_id, $asset->fresh()->branch_id);
        } finally {
            app('events')->forget('eloquent.updated: '.TransferDisposalRequest::class);
            app('events')->forget('eloquent.updated: '.TransferDisposalItem::class);
            Carbon::setTestNow();
        }
    }

    public function test_completed_receipt_event_does_not_block_a_different_transfer_in_the_same_second(): void
    {
        [$asset, $sender, $receiver, , $owner, , $payload] = $this->transferFixture();
        $sourcePayload = $payload;
        $sourcePayload['assignedZoneId'] = AssetZone::create([
            'name' => 'Source zone', 'branch_id' => $sender->branch_id, 'is_active' => true,
        ])->id;
        $this->freezeSecond();

        foreach ([[$sender, $receiver, $payload], [$receiver, $sender, $sourcePayload], [$sender, $receiver, $payload]] as [$from, $to, $receipt]) {
            $item = $this->createTransfer($asset, $from, $to);
            $this->approveTransfer($item, $from, $to, $owner);
            app(ReceiveAssetsService::class)->confirmSingle($item->id, 'from_branch', $receipt, $to);
            $this->assertSame($to->branch_id, $asset->fresh()->branch_id);
        }
        $this->assertSame(3, $asset->transferDisposalItems()->whereNotNull('received_at')->count());
    }

    private function historyUrl(string $assetId): string
    {
        return "/api/v1/branch-manager/fixed-assets/assets/{$assetId}/history";
    }
}
