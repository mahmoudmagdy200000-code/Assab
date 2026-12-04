<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\SupportTicket;
use Modules\Admin\Models\TicketAttachment;
use Tests\TestCase;

class P23SupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private AsabUser $adminA;
    private AsabUser $headA;
    private AsabUser $accountantA;
    private AsabUser $adminB;

    private string $runTag;

    protected function setUp(): void
    {
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->runTag = Str::lower(Str::random(6));

        $this->companyA = AsabCompany::create([
            'id' => (string) Str::uuid(),
            'name' => "Support Co A {$this->runTag}",
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);

        $this->companyB = AsabCompany::create([
            'id' => (string) Str::uuid(),
            'name' => "Support Co B {$this->runTag}",
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);

        $this->adminA = $this->makeUser($this->companyA->id, 'company-admin', "admin-a-{$this->runTag}@p23.test");
        $this->headA = $this->makeUser($this->companyA->id, 'head', "head-a-{$this->runTag}@p23.test");
        $this->accountantA = $this->makeUser($this->companyA->id, 'accountant', "acc-a-{$this->runTag}@p23.test");
        $this->adminB = $this->makeUser($this->companyB->id, 'company-admin', "admin-b-{$this->runTag}@p23.test");
    }

    private function makeUser(string $companyId, string $role, string $email): AsabUser
    {
        $user = AsabUser::create([
            'name' => $email,
            'email' => $email,
            'password' => 'Password123!',
            'company_id' => $companyId,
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

    public function test_ca48_empty_and_non_empty_ticket_lists_pagination_and_filters(): void
    {
        // 1. Empty list returns 200 with empty data and pagination meta
        $emptyRes = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets?page=1&pageSize=10')
            ->assertOk();
        $emptyRes->assertJsonPath('data', []);
        $emptyRes->assertJsonPath('meta.total', 0);

        // 2. Non-empty list (25 tickets in Company A, 2 in Company B) must NOT 500 (CA-48)
        for ($i = 1; $i <= 25; $i++) {
            SupportTicket::create([
                'public_id' => sprintf('TKT-A-%04d', $i),
                'company_id' => $this->companyA->id,
                'opened_by_id' => $i <= 20 ? $this->adminA->id : $this->headA->id,
                'category' => $i % 2 === 0 ? 'technical' : 'billing',
                'subject' => "Ticket A #{$i}",
                'body' => "Detailed body for ticket A #{$i} with enough length.",
                'priority' => 'normal',
                'status' => $i <= 5 ? 'closed' : 'open',
            ]);
        }

        for ($j = 1; $j <= 2; $j++) {
            SupportTicket::create([
                'public_id' => sprintf('TKT-B-%04d', $j),
                'company_id' => $this->companyB->id,
                'opened_by_id' => $this->adminB->id,
                'category' => 'technical',
                'subject' => "Ticket B #{$j}",
                'body' => "Detailed body for ticket B #{$j} with enough length.",
                'priority' => 'normal',
                'status' => 'open',
            ]);
        }

        // Page 1 (10 items)
        $page1 = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets?page=1&pageSize=10')
            ->assertOk();
        $this->assertCount(10, $page1->json('data'));
        $page1->assertJsonPath('meta.total', 25);
        $page1->assertJsonPath('meta.totalPages', 3);
        $page1->assertJsonStructure([
            'data' => [
                ['id', 'publicId', 'category', 'subject', 'body', 'priority', 'status', 'createdAt', 'resolvedAt'],
            ],
            'meta' => ['page', 'pageSize', 'total', 'totalPages'],
        ]);

        // Page 3 (5 items)
        $page3 = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets?page=3&pageSize=10')
            ->assertOk();
        $this->assertCount(5, $page3->json('data'));

        // Status filter: closed (5 items)
        $closedRes = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets?status=closed')
            ->assertOk();
        $this->assertCount(5, $closedRes->json('data'));
        foreach ($closedRes->json('data') as $row) {
            $this->assertSame('closed', $row['status']);
        }

        // Category filter: technical (12 items in Company A)
        $techRes = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets?category=technical&pageSize=50')
            ->assertOk();
        $this->assertCount(12, $techRes->json('data'));

        // Non-admin (headA) sees only their own 5 tickets in Company A
        $headList = $this->actingAs($this->headA, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets?pageSize=50')
            ->assertOk();
        $this->assertCount(5, $headList->json('data'));

        // Company B admin sees only Company B's 2 tickets
        $bList = $this->actingAs($this->adminB, 'sanctum')
            ->getJson('/api/v1/company/me/support/tickets')
            ->assertOk();
        $this->assertCount(2, $bList->json('data'));
        foreach ($bList->json('data') as $row) {
            $this->assertStringStartsWith('TKT-B-', $row['publicId']);
        }
    }

    public function test_ticket_lifecycle_reply_close_attachments_and_two_company_isolation(): void
    {
        // Validation errors on create
        $this->actingAs($this->adminA, 'sanctum')
            ->postJson('/api/v1/company/me/support/tickets', [
                'category' => 'invalid_cat',
                'body' => 'short',
            ])
            ->assertStatus(422);

        // Create ticket
        $createRes = $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/company/me/support/tickets', [
                'category' => 'technical',
                'subject' => 'Printer sync issue',
                'body' => 'POS printer disconnects after shift close in Branch 1.',
                'priority' => 'high',
            ])
            ->assertCreated();

        $ticketId = $createRes->json('id');
        $this->assertNotEmpty($ticketId);
        $this->assertSame('open', $createRes->json('status'));

        // Detail endpoint
        $showRes = $this->actingAs($this->headA, 'sanctum')
            ->getJson("/api/v1/company/me/support/tickets/{$ticketId}")
            ->assertOk();
        $showRes->assertJsonPath('subject', 'Printer sync issue');
        $showRes->assertJsonPath('messages', []);
        $showRes->assertJsonPath('attachments', []);

        // Validation error on empty reply
        $this->actingAs($this->headA, 'sanctum')
            ->postJson("/api/v1/company/me/support/tickets/{$ticketId}/reply", ['body' => ''])
            ->assertStatus(422);

        // Reply persists
        $this->actingAs($this->headA, 'sanctum')
            ->postJson("/api/v1/company/me/support/tickets/{$ticketId}/reply", [
                'body' => 'Attached the diagnostic log.',
            ])
            ->assertCreated()
            ->assertJsonPath('ticketId', $ticketId);

        // Upload allowed attachment (P07 privacy preserved)
        $txtContent = "diagnostic-log-line-1\n";
        $txtFile = UploadedFile::fake()->createWithContent('diag.txt', $txtContent);
        $attRes = $this->actingAs($this->headA, 'sanctum')
            ->post("/api/v1/company/me/support/tickets/{$ticketId}/attachments", ['file' => $txtFile], ['Accept' => 'application/json'])
            ->assertCreated();

        $attId = $attRes->json('id');
        $downloadUrl = $attRes->json('downloadUrl');
        $this->assertArrayNotHasKey('storage_key', $attRes->json());

        $att = TicketAttachment::findOrFail($attId);
        Storage::disk('local')->assertExists($att->storage_key);
        Storage::disk('public')->assertMissing($att->storage_key);

        // Disallowed attachment rejected
        $badHtml = UploadedFile::fake()->create('evil.html', 10, 'text/html');
        $this->actingAs($this->headA, 'sanctum')
            ->post("/api/v1/company/me/support/tickets/{$ticketId}/attachments", ['file' => $badHtml], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // Detail now includes message and attachment
        $detailAfter = $this->actingAs($this->headA, 'sanctum')
            ->getJson("/api/v1/company/me/support/tickets/{$ticketId}")
            ->assertOk();
        $this->assertCount(1, $detailAfter->json('messages'));
        $this->assertCount(1, $detailAfter->json('attachments'));
        $this->assertSame('diag.txt', $detailAfter->json('attachments.0.filename'));

        // Authorized download has nosniff & private, no-store
        $dlRes = $this->actingAs($this->headA, 'sanctum')->get($downloadUrl)->assertOk();
        $this->assertSame('nosniff', $dlRes->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $dlRes->headers->get('Cache-Control'));

        // Two-company isolation: Company B admin gets 404 on all ticket & attachment endpoints
        $this->actingAs($this->adminB, 'sanctum')->getJson("/api/v1/company/me/support/tickets/{$ticketId}")->assertStatus(404);
        $this->actingAs($this->adminB, 'sanctum')->postJson("/api/v1/company/me/support/tickets/{$ticketId}/reply", ['body' => 'intrude'])->assertStatus(404);
        $this->actingAs($this->adminB, 'sanctum')->postJson("/api/v1/company/me/support/tickets/{$ticketId}/close")->assertStatus(404);
        $this->actingAs($this->adminB, 'sanctum')->get($downloadUrl)->assertStatus(404);

        // Non-participant same-company accountant gets 403
        $this->actingAs($this->accountantA, 'sanctum')->getJson("/api/v1/company/me/support/tickets/{$ticketId}")->assertStatus(403);
        $this->actingAs($this->accountantA, 'sanctum')->get($downloadUrl)->assertStatus(403);

        // Anonymous gets 401
        Auth::forgetGuards();
        $this->getJson($downloadUrl)->assertStatus(401);

        // Close ticket & verify persistence
        $closeRes = $this->actingAs($this->adminA, 'sanctum')
            ->postJson("/api/v1/company/me/support/tickets/{$ticketId}/close")
            ->assertOk();
        $closeRes->assertJsonPath('status', 'closed');
        $this->assertNotNull(SupportTicket::findOrFail($ticketId)->closed_at);
    }
}
