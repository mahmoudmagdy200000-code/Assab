<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\EmployeeMovement;
use Modules\Admin\Services\EmployeeLedgerService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\FixedAssetIncident;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\Handover;
use Modules\FixedAssets\Models\HandoverItem;
use Modules\FixedAssets\Models\MajorDiscrepancyRequest;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\ReceiveItem;
use Modules\FixedAssets\Models\ReceiveSession;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LinksMobileBrandScope;
use Tests\TestCase;

class FixedAssetIncidentTest extends TestCase
{
    use LinksMobileBrandScope, RefreshDatabase;

    private const OWNER = '/api/brand-owner/fixed-assets/requests/';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['broadcasting.default' => 'null']);
    }

    public function test_r2_non_participants_cannot_read_or_change_handover(): void
    {
        [, $sender, $asset] = $this->fixture();
        $uninspected = $asset->replicate();
        $uninspected->forceFill(['code' => $asset->code.'-other', 'asab_asset_id' => null])->save();
        [$handover, $recipient, $zone] = $this->r2Handover($sender, $asset, $uninspected);
        $branch = $sender->branch;
        $brand = AsabBrand::findOrFail($branch->asab_brand_id);
        $otherBrand = AsabBrand::create([
            'company_id' => $brand->company_id, 'name' => 'R2 other brand', 'status' => 'active', 'sub_status' => 'active',
        ]);
        $sameBrandBranch = Branch::factory()->create();
        $otherBrandBranch = Branch::factory()->create();
        $this->tagBranchesWithBrand($brand, $sameBrandBranch);
        $this->tagBranchesWithBrand($otherBrand, $otherBrandBranch);
        [, $otherCompanyManager] = $this->fixture();
        $outsiders = [
            BranchManager::factory()->createQuietly(['branch_id' => $sender->branch_id]),
            BranchManager::factory()->create(['branch_id' => $sameBrandBranch->id]),
            BranchManager::factory()->create(['branch_id' => $otherBrandBranch->id]),
            $otherCompanyManager,
        ];
        $prefix = '/api/v1/branch-manager/fixed-assets/handover/';
        $path = $prefix.'sessions/'.$handover->id;
        $this->actingAs($recipient, 'sanctum')->getJson($path.'/join-details')->assertOk();
        $this->postJson($path.'/join')->assertOk();
        $secret = 'Restricted incident note';
        $this->post($path.'/approve-zone', [
            'sessionId' => $handover->id, 'zoneId' => $zone->id,
            'items' => [['assetId' => $asset->id, 'recipientInspection' => 'problem', 'recipientNote' => $secret,
                'incidentKind' => 'damage', 'photo' => UploadedFile::fake()->image('private.png')]],
        ], ['Accept' => 'application/json'])->assertOk();
        $item = $handover->items()->where('asset_id', $asset->id)->sole();
        $this->assertNotNull($item->incident_id);
        $snapshot = fn () => [
            $handover->fresh()->getAttributes(),
            $handover->items()->orderBy('id')->get()->toJson(),
            $handover->zoneApprovals()->orderBy('id')->get()->toJson(),
            $handover->signatures()->orderBy('id')->get()->toJson(),
            $handover->timelines()->orderBy('id')->get()->toJson(),
            FixedAssetIncident::orderBy('id')->get()->toJson(),
            Storage::disk('local')->allFiles(),
        ];
        $before = $snapshot();
        $evidence = $path.'/items/'.$item->id.'/evidence';
        $inspection = [
            'sessionId' => $handover->id, 'zoneId' => $zone->id,
            'items' => [['assetId' => $uninspected->id, 'recipientInspection' => 'excellent']],
        ];
        foreach ($outsiders as $outsider) {
            $this->actingAs($outsider, 'sanctum');
            $this->getJson('/api/v1/branch-manager/fixed-assets/overview')->assertOk()
                ->assertJsonPath('data.handover', null)->assertJsonCount(0, 'data.rejectedAssets')
                ->assertDontSee($secret)->assertDontSee($item->incident_id)->assertDontSee($handover->id);
            $this->getJson('/api/v1/branch-manager/fixed-assets/requests/handovers')->assertOk()
                ->assertDontSee($handover->id);
            foreach ([$prefix.$handover->id, $evidence, ...array_map(fn ($endpoint) => $path.'/'.$endpoint,
                ['join-details', 'details', 'preview', 'summary', 'signature'])] as $read) {
                $this->getJson($read)->assertNotFound()->assertDontSee($secret)->assertDontSee($item->incident_id);
            }
            foreach (['approve-all', 'join', 'signature/sender', 'signature/receiver', 'complete'] as $write) {
                $this->postJson($path.'/'.$write)->assertNotFound()->assertDontSee($secret)->assertDontSee($item->incident_id);
            }
            $this->postJson($path.'/approve-zone', $inspection)
                ->assertNotFound()->assertDontSee($secret)->assertDontSee($item->incident_id);
        }
        $this->actingAs($sender, 'sanctum')->getJson('/api/v1/branch-manager/fixed-assets/overview')
            ->assertOk()->assertJsonPath('data.handover.id', $handover->id)
            ->assertJsonPath('data.rejectedAssets.0.handoverDescription', $secret);
        $this->get($evidence)->assertOk();
        $this->postJson($path.'/approve-zone', $inspection)->assertNotFound();
        $this->postJson($path.'/approve-all')->assertNotFound();
        $this->actingAs($recipient, 'sanctum')->postJson($path.'/approve-zone', [
            ...$inspection, 'zoneId' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->assertSame($before, $snapshot());
        $this->postJson($path.'/approve-all')->assertOk();
        $this->assertSame('excellent', $handover->items()->where('asset_id', $uninspected->id)->sole()->recipient_inspection->value);
        $this->assertSame('problem', $item->fresh()->recipient_inspection->value);
        $this->post($path.'/approve-zone', [
            'sessionId' => $handover->id, 'zoneId' => $zone->id,
            'items' => [['assetId' => $uninspected->id, 'recipientInspection' => 'problem',
                'recipientNote' => 'Legacy workflow evidence', 'photo' => UploadedFile::fake()->image('legacy.png')]],
        ], ['Accept' => 'application/json'])->assertOk();
        $legacyItem = $handover->items()->where('asset_id', $uninspected->id)->sole();
        $this->assertNull($legacyItem->incident_id);
        Storage::disk('local')->assertExists($legacyItem->recipient_photo_path);
        Storage::disk('public')->assertMissing($legacyItem->recipient_photo_path);
        $legacyEvidence = $path.'/items/'.$legacyItem->id.'/evidence';
        $this->get($legacyEvidence)->assertOk();
        $historicalAttachment = 'fixed-assets/handover-photos/historical.png';
        Storage::disk('public')->put($historicalAttachment, 'historical fixture');
        $legacyItem->update(['recipient_photo_path' => $historicalAttachment]);
        $this->get($legacyEvidence)->assertOk();
        $this->actingAs($outsiders[0], 'sanctum')->getJson($legacyEvidence)->assertNotFound();
    }

    public static function r2Decisions(): array
    {
        return [
            'modification charge' => ['charge', false],
            'modification close' => ['close_without_charge', false],
            'modification reject' => ['reject', false],
            'handover charge' => ['charge', true],
            'handover close' => ['close_without_charge', true],
            'handover reject' => ['reject', true],
        ];
    }

    #[DataProvider('r2Decisions')]
    public function test_r2_modification_and_handover_entry_points_persist_consistent_decisions(string $decision, bool $handoverFirst): void
    {
        [$owner, $manager, $asset] = $this->fixture();
        [$path, $incidentId] = $this->report($manager, $asset);
        $requestId = basename($path);
        $branchPath = '/api/v1/branch-manager/fixed-assets/requests/modifications';
        [$handover, $recipient, $zone] = $this->r2Handover($manager, $asset);
        $session = '/api/v1/branch-manager/fixed-assets/handover/sessions/'.$handover->id;
        $this->actingAs($recipient, 'sanctum')->post($session.'/approve-zone', [
            'sessionId' => $handover->id, 'zoneId' => $zone->id,
            'items' => [['assetId' => $asset->id, 'recipientInspection' => 'problem', 'recipientNote' => 'Handover evidence',
                'incidentKind' => 'damage', 'incidentId' => $incidentId, 'photo' => UploadedFile::fake()->image('handover.png')]],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->postJson($session.'/signature/receiver')->assertOk();
        $this->actingAs($manager, 'sanctum')->postJson($session.'/signature/sender')->assertOk();
        $this->actingAs($recipient, 'sanctum')->postJson($session.'/complete')->assertOk();
        $handoverPath = self::OWNER.'handover-reports/'.MajorDiscrepancyRequest::where('incident_id', $incidentId)->sole()->id;
        $reason = "Verified incident decision: $decision";
        $payload = ['decision' => $decision, 'reason' => $reason];
        $entry = $handoverFirst ? $handoverPath : $path;
        $this->actingAs($owner, 'sanctum')->postJson($entry.'/incident-decision', $payload)->assertOk()
            ->assertJsonPath('data.decision_reason', $reason);
        $this->get($handoverPath.'/evidence')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($path.'/evidence')->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.incident.decision', $decision);
        $this->getJson($handoverPath)->assertOk()->assertJsonPath('data.assets.0.status', $decision)
            ->assertJsonPath('data.assets.0.decision_reason', $reason);
        $conditionStatus = $handoverFirst ? 'pending' : ($decision === 'reject' ? 'rejected' : 'approved');
        $condition = $conditionStatus === 'approved' ? 'problem' : 'excellent';
        $this->actingAs($manager, 'sanctum')->getJson($branchPath)->assertOk()
            ->assertJsonPath('data.data.0.status', $decision)->assertJsonPath('data.data.0.condition_status', $conditionStatus);
        $details = $this->getJson("$branchPath/$requestId")->assertOk()
            ->assertJsonPath('data.status', $decision)->assertJsonPath('data.condition_status', $conditionStatus)
            ->assertJsonPath('data.incident.decision', $decision)->assertJsonPath('data.incident.decision_reason', $reason)
            ->assertJsonPath('data.asset_details.status', $condition);
        $decisionEvent = collect($details->json('data.timelines'))->firstWhere('decision', $decision);
        $this->assertSame($reason, $decisionEvent['decision_reason'] ?? null);
        $this->get("$branchPath/$requestId/evidence")->assertOk();
        $this->assertSame($condition, $asset->fresh()->status->value);
        $this->assertDatabaseCount('asab_employee_movements', $decision === 'charge' ? 1 : 0);

        $this->actingAs($owner, 'sanctum')->postJson($entry.'/incident-decision', $payload)->assertOk();
        if ($handoverFirst) {
            $this->assertSame('excellent', $asset->fresh()->status->value);
            $this->assertSame('pending', \Modules\FixedAssets\Models\ModificationRequest::findOrFail($requestId)->status->value);
            $this->postJson($path.($decision === 'reject' ? '/reject' : '/approve'),
                $decision === 'reject' ? ['reason' => 'Condition evidence is insufficient'] : [])->assertOk();
            $this->getJson($path)->assertOk()->assertJsonPath('data.incident.decision_reason', $reason);
        }
        $this->assertSame($decision === 'reject' ? 'excellent' : 'problem', $asset->fresh()->status->value);
        $this->assertSame(2, FixedAssetIncident::findOrFail($incidentId)->timelines()->count());
        $this->assertDatabaseCount('asab_employee_movements', $decision === 'charge' ? 1 : 0);
    }

    public function test_r2_moved_asset_cannot_commit_charge_or_condition_approval(): void
    {
        [$owner, $manager, $asset] = $this->fixture();
        [$path, $incidentId] = $this->report($manager, $asset);
        $asset->update(['branch_id' => Branch::factory()->create()->id]);
        $this->actingAs($owner, 'sanctum')->postJson($path.'/incident-decision', [
            'decision' => 'charge', 'reason' => 'Asset has been transferred',
        ])->assertConflict()->assertJsonPath('errors.code', 'FIXED_ASSET_CONDITION_ASSET_UNAVAILABLE');
        $this->getJson($path)->assertOk()->assertJsonPath('data.condition_status', 'pending')
            ->assertJsonPath('data.incident.decision', null);
        $this->assertSame('excellent', $asset->fresh()->status->value);
        $this->assertSame(1, FixedAssetIncident::findOrFail($incidentId)->timelines()->count());
        $this->assertDatabaseCount('asab_employee_movements', 0);
    }

    public function test_r2_direct_handover_keeps_group_pending_for_other_assets(): void
    {
        [$owner, $sender, $asset, $employee] = $this->fixture();
        $mapped = $this->accountingUser($employee->company_id, 'accountant');
        $employee->update(['asab_user_id' => $mapped->id]);
        \Modules\Admin\Models\AsabIdentityMap::create([
            'company_id' => $employee->company_id, 'entity_type' => 'branch_manager',
            'dashboard_type' => 'asab_user', 'dashboard_id' => $mapped->id, 'legacy_type' => 'branch_manager',
            'legacy_id' => $sender->id, 'match_method' => 'email', 'source' => 'test', 'linked_at' => now(),
        ]);
        $legacy = $asset->replicate();
        $legacy->forceFill(['code' => $asset->code.'-legacy', 'asab_asset_id' => null])->save();
        $secondIncidentAsset = $asset->replicate();
        $secondIncidentAsset->forceFill(['code' => $asset->code.'-close', 'asab_asset_id' => null])->save();
        [$handover, $recipient, $zone] = $this->r2Handover($sender, $asset, $legacy, $secondIncidentAsset);
        $path = '/api/v1/branch-manager/fixed-assets/handover/sessions/'.$handover->id;
        $this->actingAs($recipient, 'sanctum')->post($path.'/approve-zone', [
            'sessionId' => $handover->id, 'zoneId' => $zone->id, 'items' => [
                ['assetId' => $asset->id, 'recipientInspection' => 'problem', 'recipientNote' => 'Damage observed in handover',
                    'incidentKind' => 'damage', 'photo' => UploadedFile::fake()->image('handover.png')],
                ['assetId' => $legacy->id, 'recipientInspection' => 'need_attention', 'recipientNote' => 'Legacy inspection'],
                ['assetId' => $secondIncidentAsset->id, 'recipientInspection' => 'problem', 'recipientNote' => 'Second incident',
                    'incidentKind' => 'damage', 'photo' => UploadedFile::fake()->image('second.png')],
            ],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->postJson($path.'/signature/receiver')->assertOk();
        $this->actingAs($sender, 'sanctum')->postJson($path.'/signature/sender')->assertOk();
        $this->actingAs($recipient, 'sanctum')->postJson($path.'/complete')->assertOk();
        $report = MajorDiscrepancyRequest::where('asset_id', $asset->id)->sole();
        $this->assertNotNull($report->incident_id);
        $reportPath = self::OWNER.'handover-reports/'.$report->id;
        $this->actingAs($owner, 'sanctum')->postJson($reportPath.'/incident-decision', [
            'decision' => 'charge', 'reason' => 'Handover evidence verified',
        ])->assertOk();
        $this->postJson($reportPath.'/incident-decision', [
            'decision' => 'charge', 'reason' => 'Handover evidence verified',
        ])->assertOk();
        $closed = MajorDiscrepancyRequest::where('asset_id', $secondIncidentAsset->id)->sole();
        $legacyReq = MajorDiscrepancyRequest::where('asset_id', $legacy->id)->sole();
        $this->assertNull($legacyReq->incident_id);
        $this->assertNotNull($closed->incident_id);

        $list = self::OWNER.'handover-reports';
        $initial = $this->getJson($reportPath)->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonCount(3, 'data.assets');
        $items = collect($initial->json('data.assets'))->keyBy('id');
        $this->assertSame('charge', $items[$report->id]['status']);
        $this->assertSame('pending', $items[$legacyReq->id]['status']);
        $this->assertSame('pending', $items[$closed->id]['status']);
        $this->getJson($list)->assertOk()->assertJsonPath('data.0.status', 'pending')
            ->assertJsonCount(3, 'data.0.items');
        $this->postJson("$list/{$closed->id}/incident-decision", [
            'decision' => 'close_without_charge', 'reason' => 'Second report reviewed',
        ])->assertOk();
        $this->getJson($reportPath)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson("$list/{$legacyReq->id}/approve", ['warningNote' => 'Legacy written warning'])
            ->assertOk();
        $final = $this->getJson($reportPath)->assertOk()->assertJsonPath('data.status', 'mixed');
        $finalItems = collect($final->json('data.assets'))->keyBy('id');
        $this->assertSame('approved', $finalItems[$legacyReq->id]['status']);
        $this->assertSame('Legacy written warning', $finalItems[$legacyReq->id]['decision_reason']);
        $this->assertSame('close_without_charge', $finalItems[$closed->id]['status']);
        $this->assertSame('Second report reviewed', $finalItems[$closed->id]['decision_reason']);
        $this->assertNotNull(collect($final->json('data.timelines'))->firstWhere('decision', 'close_without_charge'));
        $this->getJson($list)->assertOk()->assertJsonPath('data.0.status', 'mixed');
        $this->assertDatabaseCount('asab_employee_movements', 1);
        $this->assertDatabaseHas('asab_employee_movements', ['fixed_asset_incident_id' => $report->incident_id]);
        $this->assertSame('excellent', $asset->fresh()->status->value);
    }

    private function r2Handover(BranchManager $sender, FixedAsset ...$assets): array
    {
        $recipient = BranchManager::factory()->createQuietly(['branch_id' => $sender->branch_id]);
        $zone = AssetZone::create(['name' => 'R2 handover zone', 'branch_id' => $sender->branch_id, 'is_active' => true]);
        foreach ($assets as $asset) {
            $asset->update(['zone_id' => $zone->id]);
        }
        $handover = app(\Modules\FixedAssets\Services\HandoverService::class)->start(
            $sender, $recipient->id, 'R2 handover', array_map(fn ($asset) => $asset->id, $assets), [],
        );

        return [$handover, $recipient, $zone];
    }

    public function test_original_value_and_historical_employee_are_posted_once_across_both_owner_routes(): void
    {
        [$owner, $manager, $asset, $employee] = $this->fixture();
        [$path, $id] = $this->report($manager, $asset);
        $incident = FixedAssetIncident::findOrFail($id);
        $handover = Handover::create([
            'session_code' => 'ASSET-TEST', 'branch_id' => $manager->branch_id, 'sender_id' => $manager->id,
            'recipient_type' => $manager->getMorphClass(), 'recipient_id' => $manager->id, 'note' => 'Fixture',
            'status' => 'pending', 'started_at' => now(),
        ]);
        $zone = AssetZone::create(['name' => 'Incident zone', 'branch_id' => $manager->branch_id, 'is_active' => true]);
        $item = HandoverItem::create([
            'handover_id' => $handover->id, 'asset_id' => $asset->id, 'asset_name_snapshot' => $asset->name,
            'asset_code_snapshot' => $asset->code,
            'current_qty' => 1, 'zone_id' => $zone->id,
        ]);
        $sessionPath = '/api/v1/branch-manager/fixed-assets/handover/sessions/'.$handover->id;
        $this->post($sessionPath.'/approve-zone', [
            'sessionId' => $handover->id, 'zoneId' => $zone->id,
            'items' => [[
                'assetId' => $asset->id, 'recipientInspection' => 'problem', 'recipientNote' => 'Verified handover evidence',
                'incidentKind' => 'damage', 'incidentId' => $id, 'photo' => UploadedFile::fake()->image('handover.png'),
            ]],
        ], ['Accept' => 'application/json'])->assertOk();
        foreach (['sender', 'receiver'] as $role) {
            $handover->signatures()->create([
                'role' => $role, 'signed_by_type' => $manager->getMorphClass(), 'signed_by_id' => $manager->id,
                'signed_by_name_snapshot' => $manager->name, 'signed_at' => now(),
            ]);
        }
        $this->postJson($sessionPath.'/complete')->assertOk();
        $discrepancy = MajorDiscrepancyRequest::where('handover_item_id', $item->id)->sole();
        $this->assertSame($id, $discrepancy->incident_id);
        $this->assertDatabaseCount('fixed_asset_incidents', 1);
        $alias = self::OWNER.'handover-reports/'.$discrepancy->id.'/salary-deduction';
        $handoverEvidence = self::OWNER.'handover-reports/'.$discrepancy->id.'/evidence';

        [$outsider] = $this->fixture();
        $this->actingAs($outsider, 'sanctum')->getJson(self::OWNER.'handover-reports')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($handoverEvidence)->assertNotFound();
        $this->postJson($alias, ['amount' => '123.45', 'reason' => 'Outside scope'])->assertNotFound();

        $employee->update(['branch_id' => Branch::factory()->create()->id]);
        $tables = ['expenses', 'custody_transactions', 'asab_operations', 'asab_employee_settlement_requests'];
        $before = array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
        $this->actingAs($owner, 'sanctum')->getJson($path)->assertOk()
            ->assertJsonPath('data.incident.original_value_halalas', 12345)
            ->assertJsonPath('data.incident.book_value_halalas', 7000)
            ->assertJsonPath('data.incident.employee_id', $employee->id);
        $this->assertDatabaseCount('asab_employee_movements', 0);
        $this->get($handoverEvidence)->assertOk();
        $this->postJson($alias, ['amount' => '70.00', 'reason' => 'Documented incident'])->assertUnprocessable();
        $decision = ['decision' => 'charge', 'reason' => 'Documented incident'];
        $this->postJson($path.'/incident-decision', $decision)->assertOk()->assertJsonPath('data.decision', 'charge');
        $timeline = collect($this->getJson($path)->assertOk()->json('data.timelines'))->firstWhere('decision', 'charge');
        $this->assertSame('Documented incident', $timeline['decision_reason']);
        $this->assertSame(12345, $timeline['amount_halalas']);
        $this->assertStringContainsString('123.45', $timeline['name']);
        $this->postJson($path.'/incident-decision', $decision)->assertOk();
        $this->postJson($alias, ['amount' => '123.45', 'reason' => 'Documented incident'])->assertOk();
        $this->postJson($path.'/incident-decision', [...$decision, 'decision' => 'reject'])->assertConflict();
        $this->assertDatabaseCount('asab_employee_movements', 1);
        $this->assertDatabaseHas('asab_employee_movements', [
            'fixed_asset_incident_id' => $id, 'employee_id' => $employee->id, 'amount' => 12345, 'movement_type' => 'debit',
        ]);
        $this->assertSame(-12345, app(EmployeeLedgerService::class)->currentBalance($employee->id));
        $statement = app(EmployeeLedgerService::class)->statement($employee, null);
        $this->assertSame($id, $statement['movements'][0]['fixedAssetIncidentId']);
        $this->assertSame(-12345, $statement['closingBalanceHalalas']);
        $this->assertSame(2, $incident->timelines()->count());
        $this->assertSame($owner->id, $incident->fresh()->decided_by_id);
        $this->assertFalse($item->fresh()->is_deducted ?? false);
        $this->assertSame($before, array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables));
        $this->assertSame(99900, $employee->fresh()->monthly_salary);
    }

    public function test_cross_company_actor_cannot_read_evidence_or_decide_and_close_and_reject_have_no_debits(): void
    {
        [$owner, $manager, $asset] = $this->fixture();
        [$path] = $this->report($manager, $asset);
        [$otherPath] = $this->report($manager, $asset);
        [$outsider] = $this->fixture();

        $this->actingAs($outsider, 'sanctum')->getJson(self::OWNER.'modification')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path)->assertNotFound();
        $this->getJson($path.'/evidence')->assertNotFound();
        $this->postJson($path.'/incident-decision', ['decision' => 'charge', 'reason' => 'Out of scope'])->assertNotFound();
        $this->actingAs($owner, 'sanctum')->get($path.'/evidence')->assertOk();
        $this->postJson($path.'/incident-decision', ['decision' => 'close_without_charge', 'reason' => 'Review complete'])->assertOk();
        $this->postJson($otherPath.'/reject', ['reason' => 'Evidence insufficient'])->assertOk();
        $this->getJson($otherPath)->assertOk()->assertJsonPath('data.incident.decision', 'reject');
        $this->assertDatabaseCount('asab_employee_movements', 0);
    }

    public function test_owner_scope_rejects_an_unassigned_brand_within_the_same_company(): void
    {
        [$owner, $manager] = $this->fixture();
        $company = Branch::findOrFail($manager->branch_id)->asab_company_id;
        $otherBrand = AsabBrand::create(['company_id' => $company, 'name' => 'Different brand', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $company, 'asab_brand_id' => $otherBrand->id]);
        $otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);
        $otherAsset = FixedAsset::create([
            'branch_id' => $otherBranch->id, 'name' => 'Different brand equipment',
            'code' => 'FA-other-brand', 'status' => 'excellent', 'value' => '100.00',
        ]);
        [$path] = $this->report($otherManager, $otherAsset);
        $this->actingAs($owner, 'sanctum')->getJson(self::OWNER.'modification')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path)->assertNotFound();
        $this->getJson($path.'/evidence')->assertNotFound();
        $this->postJson($path.'/incident-decision', ['decision' => 'charge', 'reason' => 'Outside brand'])->assertNotFound();
        $this->assertDatabaseCount('asab_employee_movements', 0);
    }

    public function test_missing_documentation_blocks_posting_and_failed_write_rolls_back_decision_and_timeline(): void
    {
        [$owner, $manager, $asset] = $this->fixture();
        Asset::findOrFail($asset->asab_asset_id)->update(['original_value_documented' => false]);
        [$unverified] = $this->report($manager, $asset);
        Asset::findOrFail($asset->asab_asset_id)->update(['original_value_documented' => true]);
        [$path, $id] = $this->report($manager, $asset);
        $decision = ['decision' => 'charge', 'reason' => 'Documented incident'];
        $this->actingAs($owner, 'sanctum')->postJson($unverified.'/incident-decision', $decision)->assertUnprocessable();

        $failure = true;
        EmployeeMovement::creating(function () use (&$failure) {
            if ($failure) {
                throw new \RuntimeException('Forced ledger failure');
            }
        });
        config(['app.debug' => false]);
        $this->postJson($path.'/incident-decision', $decision)->assertInternalServerError();
        $this->assertNull(FixedAssetIncident::findOrFail($id)->decision);
        $this->assertSame(1, FixedAssetIncident::findOrFail($id)->timelines()->count());
        $this->assertDatabaseCount('asab_employee_movements', 0);
        $failure = false;
        $this->postJson($path.'/incident-decision', $decision)->assertOk();
        $this->assertDatabaseCount('asab_employee_movements', 1);
    }

    public function test_unverified_employee_and_stale_incident_creation_are_blocked(): void
    {
        [$owner, $manager, $asset] = $this->fixture();
        Asset::findOrFail($asset->asab_asset_id)->update(['custodian_employee_id' => null]);
        [$path, $id] = $this->report($manager, $asset);
        $this->getJson('/api/v1/branch-manager/fixed-assets/assets/'.$asset->id.'/incidents')->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->post('/api/v1/branch-manager/fixed-assets/requests/modifications', [
            'asset_id' => $asset->id, 'new_status' => 'problem', 'reason' => 'Duplicate observation',
            'done_actions' => ['initial_check'], 'next_action' => 'halt', 'approval_request_owner_note' => 'Evidence attached',
            'incident_kind' => 'damage', 'attachment' => UploadedFile::fake()->image('duplicate.png'),
        ], ['Accept' => 'application/json'])->assertConflict();
        $this->actingAs($owner, 'sanctum')->postJson($path.'/incident-decision', [
            'decision' => 'charge', 'reason' => 'No employee identity',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('fixed_asset_incidents', 1);
        $this->assertDatabaseCount('asab_employee_movements', 0);
    }

    public function test_legacy_receipt_value_is_used_and_the_real_debit_is_settled_through_stmt_02(): void
    {
        [$owner, $manager, $asset, $employee] = $this->fixture();
        $record = Asset::findOrFail($asset->asab_asset_id);
        $receivedAt = now()->startOfSecond();
        $record->update(['received_at' => $receivedAt, 'received_by_id' => $manager->id]);
        $asset->update(['asab_asset_id' => null, 'value' => '0.00']);
        $pending = PendingReceipt::create([
            'asab_asset_id' => $record->id, 'asset_name' => $asset->name, 'asset_code' => $asset->code,
            'recipient_branch_id' => $manager->branch_id, 'source' => 'from_accountant',
            'status' => 'received', 'received_at' => $receivedAt,
        ]);
        $session = ReceiveSession::create([
            'recipient_branch_id' => $manager->branch_id, 'received_by_id' => $manager->id,
            'type' => 'from_accountant', 'received_at' => $receivedAt,
        ]);
        $zone = AssetZone::create(['name' => 'Legacy receipt zone', 'branch_id' => $manager->branch_id, 'is_active' => true]);
        $type = AssetType::create(['name' => 'Legacy receipt type', 'is_active' => true]);
        $receipt = ReceiveItem::create([
            'receive_session_id' => $session->id, 'pending_receipt_id' => $pending->id, 'fixed_asset_id' => $asset->id,
            'assigned_zone_id' => $zone->id, 'asset_type_id' => $type->id,
            'asset_count' => 1, 'excellent_count' => 1, 'need_attention_count' => 0, 'problem_count' => 0,
        ]);
        [$path, $incidentId] = $this->report($manager, $asset);
        $this->assertDatabaseHas('fixed_asset_incidents', [
            'id' => $incidentId, 'recorded_asset_id' => $record->id, 'receipt_item_id' => $receipt->id,
            'original_value_halalas' => 12345, 'employee_id' => $employee->id,
        ]);
        $this->actingAs($owner, 'sanctum')->postJson($path.'/incident-decision', [
            'decision' => 'charge', 'reason' => 'Verified legacy receipt and loss',
        ])->assertOk();
        $accountant = $this->accountingUser($employee->company_id, 'accountant');
        $head = $this->accountingUser($employee->company_id, 'head');
        $employeePath = "/api/v1/company/me/employees/{$employee->id}";
        $statement = $this->actingAs($accountant, 'sanctum')->getJson($employeePath.'/movements')->assertOk();
        $statement->assertJsonPath('balanceHalalas', -12345)
            ->assertJsonPath('movements.0.category', 'fixed_asset_debt')
            ->assertJsonPath('movements.0.fixedAssetIncidentId', $incidentId);
        $settlement = $this->postJson($employeePath.'/settle-balance', [
            'amountHalalas' => 12345, 'reason' => 'External salary adjustment recorded by accountant',
        ])->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertDatabaseCount('asab_employee_movements', 1);
        $settlementId = $settlement->json('settlementId');
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/company/me/employee-settlements/{$settlementId}/approve")
            ->assertOk()->assertJsonPath('balanceHalalas', 0);
        $this->assertDatabaseCount('asab_employee_movements', 2);
        $this->assertDatabaseHas('asab_employee_movements', ['fixed_asset_incident_id' => $incidentId, 'amount' => 12345]);
        $this->assertSame(99900, $employee->fresh()->monthly_salary);
    }

    private function accountingUser(string $companyId, string $role): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $companyId, 'name' => $role, 'email' => $role.'@stage4.example.test',
            'password' => 'test-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => 'all']);
        CompanyUser::create(['company_id' => $companyId, 'user_id' => $user->id, 'role_key' => $role, 'status' => 'active']);

        return $user;
    }

    private function fixture(): array
    {
        $key = (string) Str::uuid();
        $owner = BrandOwner::create([
            'name' => 'Incident owner', 'email' => $key.'@example.test', 'password' => 'test-password',
            'is_active' => true, 'status' => 'active',
        ]);
        $branch = Branch::factory()->create();
        $brand = $this->linkBrandOwner($owner, $branch);
        $manager = BranchManager::factory()->create(['branch_id' => $branch->id]);
        $employee = Employee::create([
            'company_id' => $brand->company_id, 'branch_id' => $branch->id, 'name' => 'Historical custodian',
            'emp_number' => 'FA-4', 'role' => 'staff', 'status' => 'active',
            'monthly_salary' => 99900,
        ]);
        $record = Asset::create([
            'company_id' => $brand->company_id, 'branch_id' => $branch->id, 'name' => 'Documented equipment',
            'public_id' => 'FA-'.substr($key, 0, 8), 'category' => 'equipment', 'status' => 'active', 'cost' => 12345,
            'original_value_documented' => true, 'book_value' => 7000, 'custodian_employee_id' => $employee->id,
        ]);
        $asset = FixedAsset::create([
            'asab_asset_id' => $record->id, 'branch_id' => $branch->id, 'name' => $record->name,
            'code' => 'FA-'.substr($key, 0, 8), 'status' => 'excellent', 'value' => '70.00',
        ]);

        return [$owner, $manager, $asset, $employee];
    }

    private function report(BranchManager $manager, FixedAsset $asset): array
    {
        $response = $this->actingAs($manager, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/requests/modifications', [
            'asset_id' => $asset->id, 'new_status' => 'problem', 'reason' => 'Equipment damaged in custody',
            'done_actions' => ['initial_check'], 'next_action' => 'halt', 'approval_request_owner_note' => 'Please review evidence',
            'incident_kind' => 'damage', 'attachment' => UploadedFile::fake()->image('evidence.png'),
            'incident_previous_id' => FixedAssetIncident::where('fixed_asset_id', $asset->id)
                ->orderByDesc('created_at')->orderByDesc('id')->value('id'),
        ], ['Accept' => 'application/json'])->assertCreated();

        return [self::OWNER.'modification/'.$response->json('data.id'), $response->json('data.incident_id')];
    }
}
