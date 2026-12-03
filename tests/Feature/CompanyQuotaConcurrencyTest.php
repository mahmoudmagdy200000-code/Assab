<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyInvitation;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Modules\Branch\Models\Branch;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real HTTP route calls, independent MySQL connections and observed InnoDB locks. */
final class CompanyQuotaConcurrencyTest extends TestCase
{
    private string $barriers;

    /** @var array<string, Process> */
    private array $workers = [];

    private ?AsabCompany $company = null;

    private ?Plan $plan = null;

    private ?AsabUser $admin = null;

    private ?AsabBrand $brand = null;

    private ?AsabRestaurant $restaurant = null;

    private string $suffix;

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', $db->getDriverName());
        $this->assertSame('127.0.0.1', $db->getConfig('host'));
        $this->assertSame(43388, (int) $db->getConfig('port'));
        $this->assertSame('ca_a5_p15_test', $db->getDatabaseName());
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertMatchesRegularExpression('/^8\.4\.3(?:$|[-+])/', $version);
        $this->assertSame(0, $db->transactionLevel(), 'Concurrent fixtures must be committed.');
        $this->barriers = sys_get_temp_dir().'/ca-a5-p15-quota-'.Str::uuid();
        mkdir($this->barriers, 0700);
        $this->fixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
        if ($this->company) {
            $companyId = $this->company->id;
            DB::table('asab_company_invitations')->where('company_id', $companyId)->delete();
            DB::table('asab_company_users')->where('company_id', $companyId)->delete();
            $branchIds = DB::table('branches')->where('asab_company_id', $companyId)->pluck('id');
            if ($branchIds->isNotEmpty()) {
                foreach (DB::select("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'branches'") as $foreignKey) {
                    DB::table($foreignKey->TABLE_NAME)->whereIn($foreignKey->COLUMN_NAME, $branchIds)->delete();
                }
                DB::table('branches')->whereIn('id', $branchIds)->delete();
            }
            DB::table('asab_restaurants')->where('company_id', $companyId)->delete();
            DB::table('asab_brands')->where('company_id', $companyId)->delete();
            DB::table('asab_company_subscriptions')->where('company_id', $companyId)->delete();
            DB::table('asab_user_roles')->whereIn('user_id', DB::table('asab_users')->where('company_id', $companyId)->select('id'))->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', AsabUser::class)
                ->whereIn('tokenable_id', DB::table('asab_users')->where('company_id', $companyId)->select('id'))->delete();
            DB::table('asab_users')->where('company_id', $companyId)->delete();
            DB::table('asab_companies')->where('id', $companyId)->delete();
        }
        if ($this->plan) {
            DB::table('asab_plans')->where('id', $this->plan->id)->delete();
        }
        if (is_dir($this->barriers)) {
            foreach (glob($this->barriers.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->barriers);
        }
        parent::tearDown();
    }

    public function test_concurrent_branch_creates_observe_cap_inside_serialized_transaction(): void
    {
        $this->plan->update(['max_branches' => 1]);
        $bearer = $this->admin->createToken('p15 synthetic quota test')->plainTextToken;
        $branchBefore = Branch::withoutGlobalScopes()->where('asab_company_id', $this->company->id)->count();
        $usersBefore = AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count();
        $payload = ['restaurantId' => $this->restaurant->id, 'name' => 'Synthetic branch', 'city' => 'Test city'];

        $first = $this->startWorker('branch-one', [
            'path' => '/api/v1/company/me/branches', 'payload' => $payload, 'bearer' => $bearer,
            'hold_after_company_lock' => true,
        ]);
        $this->await('branch-one.held');
        $second = $this->startWorker('branch-two', [
            'path' => '/api/v1/company/me/branches', 'payload' => array_merge($payload, ['name' => 'Synthetic branch two']), 'bearer' => $bearer,
        ]);
        $this->awaitInnoDbLockWait('branch-two');
        $this->release('branch-one.release');

        $results = [$this->workerResult($first), $this->workerResult($second)];
        $statuses = array_column($results, 'http_status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses);
        $denied = array_values(array_filter($results, fn (array $result) => $result['http_status'] === 409))[0];
        $this->assertSame('QUOTA_EXCEEDED', $denied['code']);
        $branchAfter = Branch::withoutGlobalScopes()->where('asab_company_id', $this->company->id)->count();
        $usersAfter = AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count();
        $this->assertSame(1, $branchAfter);
        $this->assertSame(1, $usersAfter);
        $this->evidence('branch_create', $results, ['branches' => $branchBefore, 'users' => $usersBefore], ['branches' => $branchAfter, 'users' => $usersAfter]);
    }

    public function test_invites_keep_pending_seats_unaccounted_and_acceptance_enforces_user_cap_concurrently(): void
    {
        $this->plan->update(['max_users' => 2]);
        $bearer = $this->admin->createToken('p15 synthetic quota test')->plainTextToken;
        $usersBeforeInvites = AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count();
        $invitesBefore = CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'pending')->count();

        $firstInvite = $this->startWorker('invite-one', [
            'path' => '/api/v1/company/me/users',
            'payload' => ['email' => 'quota-one-'.$this->suffix.'@example.test', 'roleKey' => 'head'],
            'bearer' => $bearer,
            'hold_after_company_lock' => true,
        ]);
        $this->await('invite-one.held');
        $secondInvite = $this->startWorker('invite-two', [
            'path' => '/api/v1/company/me/users',
            'payload' => ['email' => 'quota-two-'.$this->suffix.'@example.test', 'roleKey' => 'head'],
            'bearer' => $bearer,
        ]);
        $this->awaitInnoDbLockWait('invite-two');
        $this->release('invite-one.release');

        $inviteResults = [$this->workerResult($firstInvite), $this->workerResult($secondInvite)];
        $this->assertSame([201, 201], array_column($inviteResults, 'http_status'));
        $pendingAfterInvites = CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'pending')->count();
        $usersAfterInvites = AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count();
        $this->assertSame(2, $pendingAfterInvites);
        $this->assertSame(1, $usersAfterInvites);
        $this->evidence('invite_create', $inviteResults, ['users' => $usersBeforeInvites, 'pending_invitations' => $invitesBefore], ['users' => $usersAfterInvites, 'pending_invitations' => $pendingAfterInvites]);

        $tokens = CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->orderBy('email')->pluck('token')->all();
        $firstAccept = $this->startWorker('accept-one', [
            'path' => '/api/v1/company/invitations/accept',
            'payload' => ['token' => $tokens[0], 'name' => 'Synthetic One', 'password' => 'P15SyntheticPass123!'],
            'hold_after_company_lock' => true,
        ]);
        $this->await('accept-one.held');
        $secondAccept = $this->startWorker('accept-two', [
            'path' => '/api/v1/company/invitations/accept',
            'payload' => ['token' => $tokens[1], 'name' => 'Synthetic Two', 'password' => 'P15SyntheticPass123!'],
        ]);
        $this->awaitInnoDbLockWait('accept-two');
        $this->release('accept-one.release');

        $acceptResults = [$this->workerResult($firstAccept), $this->workerResult($secondAccept)];
        $acceptStatuses = array_column($acceptResults, 'http_status');
        sort($acceptStatuses);
        $this->assertSame([200, 409], $acceptStatuses);
        $denied = array_values(array_filter($acceptResults, fn (array $result) => $result['http_status'] === 409))[0];
        $this->assertSame('QUOTA_EXCEEDED', $denied['code']);
        $usersAfterAccept = AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count();
        $acceptedAfter = CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'accepted')->count();
        $pendingAfterAccept = CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'pending')->count();
        $this->assertSame(2, $usersAfterAccept);
        $this->assertSame(1, $acceptedAfter);
        $this->assertSame(1, $pendingAfterAccept);
        $this->evidence('invitation_accept', $acceptResults, ['users' => $usersAfterInvites, 'accepted_invitations' => 0, 'pending_invitations' => 2], ['users' => $usersAfterAccept, 'accepted_invitations' => $acceptedAfter, 'pending_invitations' => $pendingAfterAccept]);
    }

    public function test_missing_subscription_fails_closed_without_writing_branches_invites_or_memberships(): void
    {
        $invitation = CompanyInvitation::create([
            'company_id' => $this->company->id,
            'email' => 'no-plan-'.$this->suffix.'@example.test',
            'role_key' => 'head',
            'token' => Str::random(64),
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
        ]);
        CompanySubscription::where('company_id', $this->company->id)->delete();
        $bearer = $this->admin->createToken('p15 no-plan quota test')->plainTextToken;
        $before = [
            'branches' => Branch::withoutGlobalScopes()->where('asab_company_id', $this->company->id)->count(),
            'users' => AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
            'invitations' => CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
            'memberships' => CompanyUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
        ];

        $branchResponse = $this->withToken($bearer)->postJson('/api/v1/company/me/branches', [
            'restaurantId' => $this->restaurant->id, 'name' => 'No plan branch', 'city' => 'Test city',
        ]);
        $branchResponse->assertStatus(404)->assertJsonPath('error.code', 'NO_SUBSCRIPTION');
        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token, 'name' => 'No plan user', 'password' => 'P15SyntheticPass123!',
        ])->assertStatus(404)->assertJsonPath('error.code', 'NO_SUBSCRIPTION');

        $after = [
            'branches' => Branch::withoutGlobalScopes()->where('asab_company_id', $this->company->id)->count(),
            'users' => AsabUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
            'invitations' => CompanyInvitation::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
            'memberships' => CompanyUser::withoutGlobalScopes()->where('company_id', $this->company->id)->count(),
        ];
        $this->assertSame($before, $after);
        $this->assertSame('pending', $invitation->fresh()->status);
    }

    private function fixture(): void
    {
        $suffix = Str::uuid();
        $this->suffix = (string) $suffix;
        $this->company = AsabCompany::create(['name' => 'P15 quota '.$suffix, 'status' => 'active']);
        $this->plan = Plan::create([
            'code' => 'p15-'.Str::lower(Str::random(10)), 'name_ar' => 'P15 test', 'name_en' => 'P15 test',
            'price_monthly' => 0, 'price_annual' => 0, 'max_brands' => 2, 'max_restaurants' => 2,
            'max_branches' => 1, 'max_users' => 2, 'storage_gb' => 1, 'modules_included' => [], 'status' => 'active', 'sort_order' => 1,
        ]);
        $now = now()->startOfDay();
        CompanySubscription::create([
            'company_id' => $this->company->id, 'plan_id' => $this->plan->id, 'status' => 'active', 'billing_cycle' => 'monthly',
            'current_period_start' => $now, 'current_period_end' => $now->copy()->addMonth(), 'start_date' => $now, 'auto_renew' => false,
        ]);
        $this->admin = AsabUser::create([
            'company_id' => $this->company->id, 'name' => 'P15 quota admin', 'email' => 'admin-'.$suffix.'@example.test',
            'password' => 'P15SyntheticPass123!', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->admin->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->admin->id, 'role_key' => 'company-admin', 'status' => 'active']);
        $this->brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'P15 quota brand', 'abbr' => 'P15', 'sub_status' => 'active', 'status' => 'active']);
        $this->restaurant = AsabRestaurant::create([
            'company_id' => $this->company->id, 'brand_id' => $this->brand->id,
            'name' => 'P15 quota restaurant', 'city' => 'Test city', 'status' => 'active',
        ]);
    }

    private function startWorker(string $name, array $input): Process
    {
        $worker = new Process([PHP_BINARY, base_path('tests/Support/CompanyQuotaConcurrencyWorker.php')], base_path(), [
            'P15_QUOTA_BARRIERS' => $this->barriers,
            'P15_QUOTA_WORKER' => $name,
            'P15_QUOTA_INPUT' => json_encode($input, JSON_THROW_ON_ERROR),
        ]);
        $worker->setTimeout(30);
        $worker->start();
        $this->workers[$name] = $worker;
        $this->await($name.'.connection');
        return $worker;
    }

    private function await(string $file): void
    {
        $deadline = microtime(true) + 20;
        while (! is_file($this->barriers.'/'.$file)) {
            if (microtime(true) > $deadline) {
                $errors = implode("\n--- worker ---\n", array_map(
                    fn (Process $worker): string => $worker->getCommandLine()."\nSTDOUT:\n".$worker->getOutput()."\nSTDERR:\n".$worker->getErrorOutput(),
                    $this->workers,
                ));
                $this->fail('Timed out waiting for quota concurrency barrier '.$file.' '.$errors);
            }
            usleep(10000);
        }
    }

    private function awaitInnoDbLockWait(string $worker): void
    {
        $this->await($worker.'.connection');
        $connectionId = (int) file_get_contents($this->barriers.'/'.$worker.'.connection');
        $deadline = microtime(true) + 10;
        do {
            $waiting = DB::selectOne('SELECT trx_query AS query FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = ? AND trx_state = ?', [$connectionId, 'LOCK WAIT']);
            if ($waiting) {
                $this->assertStringContainsString('asab_companies', strtolower((string) $waiting->query));
                return;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        $this->fail('No InnoDB company-row lock wait observed for '.$worker.'.');
    }

    private function release(string $file): void
    {
        file_put_contents($this->barriers.'/'.$file, 'go');
    }

    private function workerResult(Process $worker): array
    {
        $worker->wait();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        return json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function evidence(string $scenario, array $results, array $before, array $after): void
    {
        fwrite(STDOUT, "\nP15_MYSQL_CONCURRENCY ".json_encode([
            'scenario' => $scenario,
            'mysql_version' => DB::selectOne('SELECT VERSION() AS version')->version,
            'schema' => DB::connection()->getDatabaseName(),
            'port' => (int) DB::connection()->getConfig('port'),
            'barrier' => 'first transaction held company-row lock; second independent connection observed INNODB_TRX LOCK WAIT',
            'workers' => $results,
            'before' => $before,
            'after' => $after,
        ], JSON_THROW_ON_ERROR)."\n");
    }
}
