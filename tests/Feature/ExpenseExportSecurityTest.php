<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabUser;
use Modules\BrandOwner\Models\BrandOwnerReportExport;
use Modules\BrandOwner\Services\BrandOwnerReportExportStorageMigration;
use Modules\Custody\Models\CustodyTransaction;
use Tests\Concerns\BuildsExpenseTenantFixtures;
use Tests\TestCase;

/**
 * IR-PKG2-04 (real export content) + IR-PKG2-01 (delivery exposure) for the
 * Brand Owner reports exports.
 *
 * Tests the actual generated export bytes and the authenticated, live-scope
 * checked download path. Export content remains tenant-scoped, files stay on
 * private storage, and revocation removes both history links and download access.
 *
 * Fixture money (approved quick_cash, current month):
 *   Brand A1 = 100 ; Brand A2 = 500 ; Brand B1 (other company) = 7,777
 */
class ExpenseExportSecurityTest extends TestCase
{
    use BuildsExpenseTenantFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->buildExpenseTenants();

        $this->approvedQuickCash($this->bmA1, 100.00);
        $this->approvedQuickCash($this->bmA2, 500.00);
        $this->approvedQuickCash($this->bmB1, 7777.00);

        $this->custodyCashIn($this->bmA1, $this->branchA1->id, 1000.00);
        $this->custodyCashIn($this->bmB1, $this->branchB1->id, 9999.00);
    }

    private function approvedQuickCash(\Modules\BranchManagers\Models\BranchManager $m, float $amount): void
    {
        $this->pendingExpense($m, ['status' => 'approved', 'total_amount' => $amount, 'net_amount' => $amount, 'vat_amount' => 0.00]);
    }

    private function custodyCashIn(\Modules\BranchManagers\Models\BranchManager $m, string $branchId, float $amount): void
    {
        CustodyTransaction::create([
            'branch_manager_id' => $m->id, 'branch_id' => $branchId, 'type' => 'Cash Transfer',
            'handover_method' => 'Cash Handover', 'amount' => $amount, 'is_cash_in' => true, 'transaction_date' => now(),
        ]);
    }

    private function exportExpense($actor): BrandOwnerReportExport
    {
        $this->actingAs($actor, 'sanctum')->postJson('/api/brand-owner/reports/expense/export', [
            'expense_type' => 'quick_cash', 'year' => (int) now()->year,
            'month_number' => (int) now()->month, 'format_type' => 'Excel',
        ])->assertStatus(200);

        return BrandOwnerReportExport::where('report_kind', 'expenses')->latest('created_at')->firstOrFail();
    }

    private function exportCustody($actor): BrandOwnerReportExport
    {
        $this->actingAs($actor, 'sanctum')->postJson('/api/brand-owner/reports/custody/export', [
            'year' => (int) now()->year, 'month_number' => (int) now()->month, 'format_type' => 'Excel',
        ])->assertStatus(200);

        return BrandOwnerReportExport::where('report_kind', 'custody')->latest('created_at')->firstOrFail();
    }

    // ---- IR-PKG2-04: the generated file content is scoped -------------------

    public function test_expense_export_csv_contains_only_authorized_records(): void
    {
        $export = $this->exportExpense($this->ownerA1);
        Storage::disk('local')->assertExists($export->file_path);
        Storage::disk('public')->assertMissing($export->file_path);
        $csv = Storage::disk('local')->get($export->file_path);

        $this->assertStringContainsString('100', $csv);
        $this->assertStringContainsString($this->branchA1->name, $csv);
        // No other tenant's amount or branch may appear in the file.
        $this->assertStringNotContainsString('7777', $csv);
        $this->assertStringNotContainsString($this->branchB1->name, $csv);
        $this->assertStringNotContainsString($this->branchA2->name, $csv); // not owned by ownerA1
    }

    public function test_custody_export_http_path_is_scoped(): void
    {
        $export = $this->exportCustody($this->ownerA1);
        Storage::disk('local')->assertExists($export->file_path);
        Storage::disk('public')->assertMissing($export->file_path);
        $csv = Storage::disk('local')->get($export->file_path);

        $this->assertStringContainsString($this->branchA1->name, $csv);
        $this->assertStringNotContainsString($this->branchB1->name, $csv);
        $this->assertStringNotContainsString('9999', $csv); // B1 cash-in must not leak
    }

    public function test_unlinked_owner_expense_export_csv_has_no_tenant_rows(): void
    {
        $export = $this->exportExpense($this->ownerUnlinked);
        Storage::disk('local')->assertExists($export->file_path);
        Storage::disk('public')->assertMissing($export->file_path);
        $csv = Storage::disk('local')->get($export->file_path);

        $this->assertStringNotContainsString('7777', $csv);
        $this->assertStringNotContainsString($this->branchA1->name, $csv);
        $this->assertStringNotContainsString($this->branchB1->name, $csv);
    }

    // ---- G15: private delivery and authenticated authorization --------------

    public function test_expense_export_is_private_and_requires_authenticated_owner(): void
    {
        $export = $this->exportExpense($this->ownerA1);

        Storage::disk('local')->assertExists($export->file_path);
        Storage::disk('public')->assertMissing($export->file_path);
        $url = $export->download_url;
        $this->assertStringContainsString('/api/v1/brand-owner/reports/exports/', $url);
        $this->assertStringContainsString('/download', $url);
        $this->assertStringNotContainsString('/storage/', $url);

        Auth::forgetGuards();
        $this->get($url)->assertUnauthorized();

        $this->actingAs($this->ownerB1, 'sanctum')->get($url)->assertNotFound();

        $download = $this->actingAs($this->ownerA1, 'sanctum')->get($url)->assertOk();
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
    }

    public function test_revoked_brand_export_history_hides_url_and_download_is_denied(): void
    {
        $export = $this->exportExpense($this->ownerA1);
        $url = $export->download_url;
        $this->assertNotNull($url);

        // Revoke ownerA1's brand authorization entirely (identity map + same-email user).
        AsabIdentityMap::where('legacy_id', $this->ownerA1->id)->delete();
        AsabUser::where('email', $this->ownerA1->email)->delete();

        // The owner now resolves no brand (fail-closed on reports)...
        $this->actingAs($this->ownerA1, 'sanctum')
            ->getJson('/api/brand-owner/reports/expense/expenses?type=quick_cash')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_requests', 0);

        // History remains visible to its creator, but must stop exposing a link
        // when the current authorization no longer covers the exported scope.
        $history = $this->actingAs($this->ownerA1, 'sanctum')
            ->getJson('/api/brand-owner/reports-and-analytics')
            ->assertStatus(200)
            ->json('data.export_history');

        $this->assertNotEmpty($history);
        $this->assertNull($history[0]['download_url']);
        $this->actingAs($this->ownerA1, 'sanctum')->get($url)->assertNotFound();
    }

    public function test_legacy_public_export_is_not_relinked_without_verified_scope_metadata(): void
    {
        $path = 'brand-owner/reports/legacy-export.csv';
        Storage::disk('public')->put($path, 'LEGACY_PRIVATE_FINANCIAL_FIXTURE');
        $legacy = BrandOwnerReportExport::create([
            'brand_owner_id' => $this->ownerA1->id,
            'report_kind' => 'expenses',
            'format' => 'excel',
            'title' => 'Legacy report fixture',
            'file_path' => $path,
            'params' => ['expense_type' => 'quick_cash'],
        ]);

        // The old static asset remains on the public disk until the separately
        // authorized migration operation is run; the new API must not relink it.
        Storage::disk('public')->assertExists($path);
        $this->assertStringContainsString('/storage/'.$path, asset('storage/'.$path));
        $history = $this->actingAs($this->ownerA1, 'sanctum')
            ->getJson('/api/brand-owner/reports-and-analytics')
            ->assertOk()
            ->json('data.export_history');
        $legacyRow = collect($history)->firstWhere('id', $legacy->id);

        $this->assertNotNull($legacyRow);
        $this->assertNull($legacyRow['download_url']);
        $this->actingAs($this->ownerA1, 'sanctum')
            ->get($legacy->download_url)
            ->assertNotFound();
    }

    public function test_legacy_export_migration_is_previewed_then_hash_verified_without_loss(): void
    {
        $path = 'brand-owner/reports/legacy-migration-fixture.csv';
        $bytes = 'SYNTHETIC_LEGACY_EXPORT_NO_REAL_TENANT_DATA';
        Storage::disk('public')->put($path, $bytes);
        $export = BrandOwnerReportExport::create([
            'brand_owner_id' => $this->ownerA1->id,
            'report_kind' => 'expenses',
            'format' => 'excel',
            'title' => 'Synthetic legacy export',
            'file_path' => $path,
            'params' => ['expense_type' => 'quick_cash'],
        ]);

        $migration = app(BrandOwnerReportExportStorageMigration::class);
        $preview = $migration->migrateOne($export);
        $this->assertSame('would_copy', $preview['status']);
        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertMissing($path);

        $this->artisan('brand-owner:privatize-report-exports')->assertExitCode(0);
        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertMissing($path);

        // Exercise the migration helper against fake disks only. The Artisan
        // --commit operation itself is not invoked in this environment.
        $result = $migration->migrateOne($export, true);
        $this->assertSame('migrated', $result['status']);
        $this->assertSame(hash('sha256', $bytes), $result['source_sha256']);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertSame($bytes, Storage::disk('local')->get($path));

        // Legacy authorization scope is not guessed or backfilled.
        $this->actingAs($this->ownerA1, 'sanctum')->get($export->download_url)->assertNotFound();
    }

    public function test_legacy_export_migration_preserves_public_source_on_hash_conflict(): void
    {
        $path = 'brand-owner/reports/legacy-conflict-fixture.csv';
        Storage::disk('public')->put($path, 'PUBLIC_SOURCE_BYTES');
        Storage::disk('local')->put($path, 'DIFFERENT_PRIVATE_BYTES');
        $export = BrandOwnerReportExport::create([
            'brand_owner_id' => $this->ownerA1->id,
            'report_kind' => 'expenses',
            'format' => 'excel',
            'title' => 'Synthetic conflict fixture',
            'file_path' => $path,
            'params' => ['expense_type' => 'quick_cash'],
        ]);

        $result = app(BrandOwnerReportExportStorageMigration::class)->migrateOne($export, true);

        $this->assertSame('hash_conflict', $result['status']);
        Storage::disk('public')->assertExists($path);
        $this->assertSame('DIFFERENT_PRIVATE_BYTES', Storage::disk('local')->get($path));
    }
}
