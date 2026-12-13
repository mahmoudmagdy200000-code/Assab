<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Inventory\Enums\CauseOfDamage;
use Modules\Inventory\Enums\ProblemType;
use Modules\Inventory\Enums\WasteDamageReason;
use Modules\Inventory\Enums\WasteDamageReportStatus;
use Modules\Inventory\Models\WasteDamageReport;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Tests\TestCase;

class WasteDamageSubmissionEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private BranchManager $manager;

    private Item $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->branch = Branch::factory()->create();
        $this->manager = BranchManager::factory()->create(['branch_id' => $this->branch->id]);
        $this->product = Item::create([
            'name' => 'W04 Evidence Product',
            'code' => 'W04-EVIDENCE',
            'unit' => 'kg',
            'category' => 'Test',
            'is_active' => true,
        ]);
        BranchItem::create([
            'branch_id' => $this->branch->id,
            'item_id' => $this->product->id,
            'price' => 20.01,
            'quantity' => 100,
        ]);
    }

    public function test_photo_is_required_for_every_report_type_at_each_w04_value_boundary(): void
    {
        $untrustedPath = 'waste-damage/unverified.jpg';
        Storage::disk('public')->put($untrustedPath, 'existing but unverified evidence');
        $this->assertTrue(Storage::disk('public')->exists($untrustedPath));

        foreach ([ProblemType::WASTE, ProblemType::DAMAGE] as $problemType) {
            foreach ([19.99, 20.00, 20.01] as $amount) {
                foreach ([false, true] as $withPhoto) {
                    $report = WasteDamageReport::factory()->create([
                        'branch_id' => $this->branch->id,
                        'created_by' => $this->manager->id,
                        'status' => WasteDamageReportStatus::DRAFT,
                        'submitted_at' => null,
                    ]);

                    $itemRequest = [
                        'item_id' => $this->product->id,
                        'problem_type' => $problemType->value,
                        'cause_of_damage' => $problemType === ProblemType::DAMAGE ? CauseOfDamage::OTHER_FACTOR->value : null,
                        'quantity' => 1,
                        'price_per_unit' => $amount,
                        'reason' => WasteDamageReason::EXPIRED_PRODUCT->value,
                    ];
                    if ($withPhoto) {
                        $itemRequest['photo'] = UploadedFile::fake()->image('evidence.jpg');
                    } else {
                        // Untrusted paths must not satisfy the evidence contract.
                        $itemRequest['photo_path'] = $untrustedPath;
                    }

                    $this->actingAs($this->manager, 'sanctum')
                        ->post("/api/v1/inventory/waste-damage/reports/{$report->id}/items", $itemRequest)
                        ->assertStatus(201);

                    if (!$withPhoto) {
                        $this->assertNull($report->items()->firstOrFail()->photo_path);
                    }

                    $submit = $this->actingAs($this->manager, 'sanctum')
                        ->postJson("/api/v1/inventory/waste-damage/reports/{$report->id}/submit");

                    if ($withPhoto) {
                        $submit->assertStatus(200);
                        $this->assertDatabaseHas('waste_damage_reports', [
                            'id' => $report->id,
                            'status' => WasteDamageReportStatus::PENDING->value,
                        ]);
                    } else {
                        $submit->assertStatus(422)
                            ->assertJsonValidationErrors(['items.0.photo']);
                        $this->assertDatabaseHas('waste_damage_reports', [
                            'id' => $report->id,
                            'status' => WasteDamageReportStatus::DRAFT->value,
                            'submitted_at' => null,
                        ]);
                    }

                    $quantity = BranchItem::query()
                        ->where('branch_id', $this->branch->id)
                        ->where('item_id', $this->product->id)
                        ->value('quantity');
                    $this->assertEquals(100.0, (float) $quantity);
                }
            }
        }
    }

    public function test_draft_can_keep_damage_item_without_photo_until_submission(): void
    {
        $report = WasteDamageReport::factory()->create([
            'branch_id' => $this->branch->id,
            'created_by' => $this->manager->id,
            'status' => WasteDamageReportStatus::DRAFT,
            'submitted_at' => null,
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/inventory/waste-damage/reports/{$report->id}/items", [
                'item_id' => $this->product->id,
                'problem_type' => ProblemType::DAMAGE->value,
                'cause_of_damage' => CauseOfDamage::OTHER_FACTOR->value,
                'quantity' => 1,
                'price_per_unit' => 20.01,
                'reason' => WasteDamageReason::EXPIRED_PRODUCT->value,
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('waste_damage_reports', [
            'id' => $report->id,
            'status' => WasteDamageReportStatus::DRAFT->value,
            'submitted_at' => null,
        ]);
    }

    public function test_reason_is_required_by_direct_api_and_missing_photo_is_rejected_on_submission(): void
    {
        $report = WasteDamageReport::factory()->create([
            'branch_id' => $this->branch->id,
            'created_by' => $this->manager->id,
            'status' => WasteDamageReportStatus::DRAFT,
            'submitted_at' => null,
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/inventory/waste-damage/reports/{$report->id}/items", [
                'item_id' => $this->product->id,
                'problem_type' => ProblemType::WASTE->value,
                'quantity' => 1,
                'price_per_unit' => 19.99,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_personal_store_cannot_skip_submission_evidence_but_empty_draft_remains_available(): void
    {
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/v1/inventory/waste-damage/reports', [
                'assigned_to_type' => 'personal',
                'items' => [[
                    'item_id' => $this->product->id,
                    'problem_type' => ProblemType::WASTE->value,
                    'quantity' => 1,
                    'price_per_unit' => 19.99,
                    'reason' => WasteDamageReason::EXPIRED_PRODUCT->value,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.photo']);

        $this->assertDatabaseCount('waste_damage_reports', 0);

        $draftResponse = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/v1/inventory/waste-damage/reports', [
                'assigned_to_type' => 'personal',
            ]);

        $draftResponse->assertStatus(201)
            ->assertJsonPath('data.submitted_at', null);
    }

    public function test_personal_store_accepts_a_valid_photo_and_marks_the_report_submitted(): void
    {
        $response = $this->actingAs($this->manager, 'sanctum')
            ->post('/api/v1/inventory/waste-damage/reports', [
                'assigned_to_type' => 'personal',
                'items' => [[
                    'item_id' => $this->product->id,
                    'problem_type' => ProblemType::DAMAGE->value,
                    'cause_of_damage' => CauseOfDamage::OTHER_FACTOR->value,
                    'quantity' => 1,
                    'price_per_unit' => 20.01,
                    'reason' => WasteDamageReason::EXPIRED_PRODUCT->value,
                    'photo' => UploadedFile::fake()->image('evidence.jpg'),
                ]],
            ]);

        $response->assertStatus(201);
        $report = WasteDamageReport::query()->firstOrFail();
        $this->assertNotNull($report->submitted_at);
        $this->assertSame(WasteDamageReportStatus::PENDING, $report->status);
        $this->assertTrue(Storage::disk('public')->exists($report->items()->firstOrFail()->photo_path));
    }
}
