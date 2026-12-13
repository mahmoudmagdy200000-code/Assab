<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\BrandOwner\Models\BrandOwnerReportExport;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Tests\Concerns\BuildsExpenseTenantFixtures;
use Tests\TestCase;

/**
 * G15 synthetic scope matrix: exactly two companies, with two branches each.
 * Company A's owner can export A1+A2; company B's owner can export B1+B2.
 * Each export must exclude every branch and amount from the foreign company.
 */
class ExpenseExportTwoCompanyFourBranchMatrixTest extends TestCase
{
    use BuildsExpenseTenantFixtures;
    use RefreshDatabase;

    private \Modules\BrandOwner\Models\BrandOwner $matrixOwnerB12;

    private Branch $matrixBranchB2;

    private BranchManager $matrixManagerB2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->buildExpenseTenants();

        $brandB2 = AsabBrand::create([
            'company_id' => $this->companyB->id,
            'name' => 'Brand B2',
            'abbr' => 'B2',
            'status' => 'active',
        ]);
        $branchB2 = Branch::factory()->create([
            'name' => 'Branch B2',
            'asab_company_id' => $this->companyB->id,
            'asab_brand_id' => $brandB2->id,
        ]);
        $managerB2 = BranchManager::factory()->create(['branch_id' => $branchB2->id]);

        $ownerB12 = $this->makeBrandOwner('owner.b12@tenant.test', 'Owner B1+B2');
        $this->linkToBrands($ownerB12, $this->companyB, [$this->brandB1->id, $brandB2->id], withIdentityMap: true);

        $this->matrixOwnerB12 = $ownerB12;
        $this->matrixBranchB2 = $branchB2;
        $this->matrixManagerB2 = $managerB2;

        $this->approvedQuickCash($this->bmA1, 1357.00);
        $this->approvedQuickCash($this->bmA2, 2468.00);
        $this->approvedQuickCash($this->bmB1, 7777.00);
        $this->approvedQuickCash($this->matrixManagerB2, 8888.00);
    }

    private function exportFor($owner): string
    {
        $response = $this->actingAs($owner, 'sanctum')->postJson('/api/brand-owner/reports/expense/export', [
            'expense_type' => 'quick_cash',
            'year' => (int) now()->year,
            'month_number' => (int) now()->month,
            'format_type' => 'Excel',
        ])->assertOk();

        $export = BrandOwnerReportExport::query()
            ->where('brand_owner_id', $owner->id)
            ->where('report_kind', 'expenses')
            ->latest('created_at')
            ->firstOrFail();

        Storage::disk('local')->assertExists($export->file_path);
        Storage::disk('public')->assertMissing($export->file_path);

        return Storage::disk('local')->get($export->file_path);
    }

    private function approvedQuickCash(BranchManager $manager, float $amount): void
    {
        $this->pendingExpense($manager, [
            'status' => 'approved',
            'total_amount' => $amount,
            'net_amount' => $amount,
            'vat_amount' => 0.00,
        ]);
    }

    public function test_expense_exports_isolate_two_companies_with_two_branches_each(): void
    {
        $this->assertSame(2, AsabCompany::query()->count());
        $this->assertSame(2, Branch::query()->where('asab_company_id', $this->companyA->id)->count());
        $this->assertSame(2, Branch::query()->where('asab_company_id', $this->companyB->id)->count());

        $companyAExport = $this->exportFor($this->ownerA12);

        $this->assertStringContainsString($this->branchA1->name, $companyAExport);
        $this->assertStringContainsString($this->branchA2->name, $companyAExport);
        $this->assertStringContainsString('1357', $companyAExport);
        $this->assertStringContainsString('2468', $companyAExport);
        $this->assertStringNotContainsString($this->branchB1->name, $companyAExport);
        $this->assertStringNotContainsString($this->matrixBranchB2->name, $companyAExport);
        $this->assertStringNotContainsString('7777', $companyAExport);
        $this->assertStringNotContainsString('8888', $companyAExport);

        $companyBExport = $this->exportFor($this->matrixOwnerB12);

        $this->assertStringContainsString($this->branchB1->name, $companyBExport);
        $this->assertStringContainsString($this->matrixBranchB2->name, $companyBExport);
        $this->assertStringContainsString('7777', $companyBExport);
        $this->assertStringContainsString('8888', $companyBExport);
        $this->assertStringNotContainsString($this->branchA1->name, $companyBExport);
        $this->assertStringNotContainsString($this->branchA2->name, $companyBExport);
        $this->assertStringNotContainsString('1357', $companyBExport);
        $this->assertStringNotContainsString('2468', $companyBExport);
    }
}
