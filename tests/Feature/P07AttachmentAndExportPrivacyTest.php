<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Jobs\GenerateCompanyExportJob;
use Modules\Admin\Jobs\GenerateDataExportJob;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Attachment;
use Modules\Admin\Models\BillingInvoice;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\DataExportJob;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\SupportTicket;
use Modules\Admin\Models\TicketAttachment;
use Modules\Admin\Services\OperationAttachmentService;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

/**
 * Package P07 (CA-20 / A3-08-B / A4-10-A / P07-R01 / P07-R02):
 * - Support & operation attachments stored privately on `local` disk with authorized download.
 * - MIME/extension allowlist on support attachments; SHA-256 integrity verified on download.
 * - Anonymous, foreign-tenant, non-participant, and revoked-session access denied.
 * - Historical attachments on `public` disk preserved and still downloadable by authorized owners.
 * - Personal data exports & company exports stored privately and scoped at job-time and fetch-time.
 */
class P07AttachmentAndExportPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;

    private AsabCompany $companyB;

    private Branch $branchA;

    private AsabUser $adminA;

    private AsabUser $headA;

    private AsabUser $accountantA;

    private AsabUser $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->companyA = AsabCompany::create(['name' => 'Alpha Co', 'plan' => 'Enterprise', 'status' => 'active']);
        $this->companyB = AsabCompany::create(['name' => 'Beta Co', 'plan' => 'Enterprise', 'status' => 'active']);
        $this->branchA = Branch::factory()->create(['asab_company_id' => $this->companyA->id]);

        $this->adminA = $this->makeUser('ca-a@alpha.test', 'company-admin', $this->companyA->id);
        $this->headA = $this->makeUser('head-a@alpha.test', 'head', $this->companyA->id);
        $this->accountantA = $this->makeUser('acc-a@alpha.test', 'accountant', $this->companyA->id);
        $this->adminB = $this->makeUser('ca-b@beta.test', 'company-admin', $this->companyB->id);
    }

    private function makeUser(string $email, string $role, string $companyId): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $companyId,
            'name' => $email,
            'email' => $email,
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $role,
            'scope' => 'all',
            'module_keys' => [],
        ]);
        CompanyUser::create([
            'company_id' => $companyId,
            'user_id' => $user->id,
            'role_key' => $role,
            'status' => 'active',
        ]);

        return $user->fresh(['roleAssignments']);
    }

    public function test_support_attachment_upload_allowlist_private_storage_and_authorized_download(): void
    {
        $ticket = SupportTicket::create([
            'public_id' => 'TKT-0001',
            'company_id' => $this->companyA->id,
            'opened_by_id' => $this->headA->id,
            'category' => 'technical',
            'subject' => 'Receipt issue',
            'body' => 'Detailed description of the technical issue.',
            'priority' => 'normal',
            'status' => 'open',
        ]);

        // Disallowed file types must be rejected
        $badSvg = UploadedFile::fake()->create('xss.svg', 10, 'image/svg+xml');
        $this->actingAs($this->headA, 'sanctum')
            ->post("/api/v1/company/me/support/tickets/{$ticket->id}/attachments", ['file' => $badSvg], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $badPhp = UploadedFile::fake()->create('shell.php', 10, 'application/x-php');
        $this->actingAs($this->headA, 'sanctum')
            ->post("/api/v1/company/me/support/tickets/{$ticket->id}/attachments", ['file' => $badPhp], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // Allowed PDF upload stored privately on `local` disk
        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
        $expectedSha256 = hash('sha256', $pdfBytes);
        $pdf = UploadedFile::fake()->createWithContent('support-doc.pdf', $pdfBytes);

        $uploadRes = $this->actingAs($this->headA, 'sanctum')
            ->post("/api/v1/company/me/support/tickets/{$ticket->id}/attachments", ['file' => $pdf], ['Accept' => 'application/json'])
            ->assertCreated();

        $attId = $uploadRes->json('id');
        $downloadUrl = $uploadRes->json('downloadUrl');
        $this->assertNotEmpty($downloadUrl);
        $this->assertArrayNotHasKey('storage_key', $uploadRes->json());

        $att = TicketAttachment::findOrFail($attId);
        Storage::disk('local')->assertExists($att->storage_key);
        Storage::disk('public')->assertMissing($att->storage_key);

        // Anonymous denied (401)
        Auth::forgetGuards();
        $this->getJson($downloadUrl)->assertStatus(401);

        // Foreign tenant denied (404)
        $this->actingAs($this->adminB, 'sanctum')->get($downloadUrl)->assertStatus(404);

        // Non-participant in same tenant denied (403)
        $this->actingAs($this->accountantA, 'sanctum')->get($downloadUrl)->assertStatus(403);

        // Revoked session denied (401)
        $token = $this->headA->createToken('support-session');
        $plain = $token->plainTextToken;
        $token->accessToken->delete();
        Auth::forgetGuards();
        $this->withToken($plain)->getJson($downloadUrl)->assertStatus(401);

        // Authorized opener downloads with SHA-256 match
        $dl = $this->actingAs($this->headA, 'sanctum')->get($downloadUrl)->assertOk();
        $this->assertStringContainsString('no-store', (string) $dl->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $dl->headers->get('X-Content-Type-Options'));
        $this->assertSame($expectedSha256, hash('sha256', $dl->streamedContent()));

        // Company admin in same tenant can also download
        $this->actingAs($this->adminA, 'sanctum')->get($downloadUrl)->assertOk();
    }

    public function test_operation_attachments_store_privately_preserve_history_and_verify_sha256(): void
    {
        $op = Operation::create([
            'public_id' => 'EXP-P07-01',
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'expenses',
            'status' => Operation::STATUS_PENDING,
            'amount' => 5000,
            'operation_date' => now(),
            'payload' => [],
        ]);

        // 1. New upload via OperationAttachmentService stores on `local` disk
        $receiptBytes = 'PRIVATE_RECEIPT_BINARY_DATA_'.Str::random(16);
        $expectedSha256 = hash('sha256', $receiptBytes);
        $file = UploadedFile::fake()->createWithContent('receipt.png', $receiptBytes);

        $req = Request::create('/api/v1/company/me/branches/upload', 'POST', [], [], ['attachments' => [$file]]);
        $req->setUserResolver(fn () => $this->accountantA);

        $stored = app(OperationAttachmentService::class)->store($req, $op);
        $this->assertCount(1, $stored);
        $attId = $stored[0]['id'];
        $att = Attachment::findOrFail($attId);
        Storage::disk('local')->assertExists($att->storage_key);
        Storage::disk('public')->assertMissing($att->storage_key);

        // 2. Historical attachment on `public` disk is preserved & still downloadable
        $legacyBytes = 'HISTORICAL_EVIDENCE_BYTES';
        $legacySha256 = hash('sha256', $legacyBytes);
        $legacyKey = "{$this->companyA->id}/operation/legacy-receipt.jpg";
        Storage::disk('public')->put($legacyKey, $legacyBytes);
        $legacyAtt = Attachment::create([
            'owner_type' => 'operation',
            'owner_id' => $op->id,
            'filename' => 'legacy-receipt.jpg',
            'mime_type' => 'image/jpeg',
            'size' => strlen($legacyBytes),
            'storage_key' => $legacyKey,
            'uploaded_by_id' => $this->accountantA->id,
            'uploaded_at' => now()->subDays(30),
        ]);

        // 3. List endpoint returns private downloadUrl and null publicUrl for local attachment
        $list = $this->actingAs($this->accountantA, 'sanctum')
            ->getJson("/api/v1/operations/{$op->id}/attachments")
            ->assertOk()
            ->json('data');

        $privateRow = collect($list)->firstWhere('id', $attId);
        $this->assertNull($privateRow['publicUrl']);
        $this->assertSame("/api/v1/operations/{$op->id}/attachments/{$attId}/download", $privateRow['downloadUrl']);
        $this->assertArrayNotHasKey('storage_key', $privateRow);

        // 4. Anonymous & foreign-tenant download denied
        Auth::forgetGuards();
        $this->getJson($privateRow['downloadUrl'])->assertStatus(401);
        $this->actingAs($this->adminB, 'sanctum')->get($privateRow['downloadUrl'])->assertStatus(404);

        // 5. Authorized download matches SHA-256 for both new private and historical attachments
        $dl = $this->actingAs($this->accountantA, 'sanctum')->get($privateRow['downloadUrl'])->assertOk();
        $this->assertStringContainsString('no-store', (string) $dl->headers->get('Cache-Control'));
        $this->assertSame($expectedSha256, hash('sha256', $dl->streamedContent()));

        $legacyDl = $this->actingAs($this->accountantA, 'sanctum')
            ->get("/api/v1/operations/{$op->id}/attachments/{$legacyAtt->id}/download")
            ->assertOk();
        $this->assertSame($legacySha256, hash('sha256', $legacyDl->streamedContent()));
        Storage::disk('public')->assertExists($legacyKey);
    }

    public function test_personal_data_export_and_billing_exports_are_private_and_scoped(): void
    {
        // 1. Personal data export stored on `local` disk, not `public`
        $job = DataExportJob::create([
            'user_id' => $this->headA->id,
            'company_id' => $this->companyA->id,
            'status' => 'queued',
        ]);
        (new GenerateDataExportJob($job->id))->handle();
        $job->refresh();

        $this->assertSame('ready', $job->status);
        Storage::disk('local')->assertExists($job->storage_key);
        Storage::disk('public')->assertMissing($job->storage_key);

        $statusRes = $this->actingAs($this->headA, 'sanctum')
            ->getJson("/api/v1/users/me/data-export/{$job->id}")
            ->assertOk();
        $dlUrl = $statusRes->json('downloadUrl');
        $this->assertSame("/api/v1/users/me/data-export/{$job->id}/download", $dlUrl);

        // Anonymous & foreign user denied
        Auth::forgetGuards();
        $this->getJson($dlUrl)->assertStatus(401);
        $this->actingAs($this->adminB, 'sanctum')->get($dlUrl)->assertStatus(404);

        // Owner downloads & SHA-256 matches local file
        $expectedJsonSha = hash('sha256', Storage::disk('local')->get($job->storage_key));
        $dl = $this->actingAs($this->headA, 'sanctum')->get($dlUrl)->assertOk();
        $this->assertSame($expectedJsonSha, hash('sha256', $dl->streamedContent()));

        // 2. Billing invoice PDF & async export scoped to company
        $invoice = BillingInvoice::create([
            'public_id' => 'INV-P07-001',
            'company_id' => $this->companyA->id,
            'subscription_id' => (string) Str::uuid(),
            'issue_date' => now(),
            'due_date' => now()->addDays(14),
            'period_start' => now()->startOfMonth(),
            'period_end' => now()->endOfMonth(),
            'subtotal' => 10000,
            'vat_rate' => 15,
            'vat_amount' => 1500,
            'discount' => 0,
            'total' => 11500,
            'amount_paid' => 0,
            'amount_due' => 11500,
            'currency' => 'SAR',
            'status' => 'issued',
        ]);

        Auth::forgetGuards();
        $this->getJson("/api/v1/company/me/billing/invoices/{$invoice->id}/pdf")->assertStatus(401);
        $this->actingAs($this->adminB, 'sanctum')->get("/api/v1/company/me/billing/invoices/{$invoice->id}/pdf")->assertStatus(404);
        $this->actingAs($this->adminA, 'sanctum')->get("/api/v1/company/me/billing/invoices/{$invoice->id}/pdf")->assertOk();

        // Async export job stored under companyA namespace
        $exportJobId = 'job_P07TEST001';
        app()->call([new GenerateCompanyExportJob(
            $exportJobId,
            $this->companyA->id,
            $this->adminA->id,
            'billing-invoices',
            ['format' => 'csv'],
        ), 'handle']);

        $this->actingAs($this->adminB, 'sanctum')
            ->get("/api/v1/company/me/exports/{$exportJobId}/download")
            ->assertStatus(404);

        $exportDl = $this->actingAs($this->adminA, 'sanctum')
            ->get("/api/v1/company/me/exports/{$exportJobId}/download")
            ->assertOk();
        $this->assertStringContainsString('no-store', (string) $exportDl->headers->get('Cache-Control'));

        // 3. Assets & operations exports respect auth & tenant
        Auth::forgetGuards();
        $this->getJson('/api/v1/company/me/assets/export')->assertStatus(401);
        $this->actingAs($this->accountantA, 'sanctum')->get('/api/v1/company/me/assets/export')->assertOk();
        $this->actingAs($this->accountantA, 'sanctum')->get('/api/v1/operations/export')->assertOk();
    }
}
