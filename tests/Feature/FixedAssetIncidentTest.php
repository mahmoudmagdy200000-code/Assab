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
        config(['broadcasting.default' => 'null']);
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
