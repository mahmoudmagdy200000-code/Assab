<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\CompanyInvitation;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\Plan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InvitationAcceptanceRaceTest extends TestCase
{
    public function test_two_simultaneous_accepts_of_the_same_invitation_consume_it_once(): void
    {
        $connection = config('database.connections.mysql');
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'The focused acceptance race requires MySQL.');
        $this->assertSame('127.0.0.1', (string) ($connection['host'] ?? ''));
        $this->assertSame('43388', (string) ($connection['port'] ?? ''));
        $this->assertSame('ca_a5_p15_test', DB::connection()->getDatabaseName());

        if (! Schema::hasTable('asab_company_invitations')) {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }

        config(['admin.session_families_enabled' => true]);
        $barrier = storage_path('framework/testing/invitation-accept-race-'.Str::uuid());
        mkdir($barrier, 0700, true);
        $processes = [];
        $company = null;
        $invitation = null;

        try {
            $company = AsabCompany::create(['name' => 'Invitation Race Co', 'plan' => 'Professional', 'status' => 'active']);
            $plan = Plan::create([
                'code' => 'invite-race-'.Str::lower(Str::random(8)), 'name_ar' => 'Invitation Race', 'name_en' => 'Invitation Race',
                'price_monthly' => 0, 'price_annual' => 0, 'max_brands' => null, 'max_restaurants' => null,
                'max_branches' => null, 'max_users' => 10, 'storage_gb' => null, 'modules_included' => [], 'status' => 'active', 'sort_order' => 1,
            ]);
            CompanySubscription::create([
                'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly',
                'current_period_start' => now(), 'current_period_end' => now()->addMonth(), 'start_date' => now(), 'auto_renew' => false,
            ]);
            $invitation = CompanyInvitation::create([
                'company_id' => $company->id, 'email' => 'same-invitation-race@x.test', 'role_key' => 'head',
                'token' => Str::random(64), 'status' => 'pending', 'expires_at' => now()->addDays(7), 'created_at' => now(),
            ]);
            $env = [
                'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'),
                'DB_CONNECTION' => 'mysql', 'DB_HOST' => (string) $connection['host'], 'DB_PORT' => (string) $connection['port'],
                'DB_DATABASE' => (string) $connection['database'], 'DB_USERNAME' => (string) $connection['username'],
                'DB_PASSWORD' => (string) ($connection['password'] ?? ''), 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
                'MAIL_MAILER' => 'array', 'P02_RACE_DIR' => $barrier, 'P02_RACE_TOKEN' => $invitation->token,
            ];
            $worker = base_path('tests/Support/InvitationAcceptRaceWorker.php');
            foreach (['left', 'right'] as $id) {
                $process = new Process([PHP_BINARY, $worker], base_path(), [...$env, 'P02_RACE_WORKER' => $id]);
                $process->setTimeout(45);
                $process->start();
                $processes[$id] = $process;
            }

            $deadline = microtime(true) + 20;
            while ((! is_file($barrier.'/left.ready') || ! is_file($barrier.'/right.ready')) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($barrier.'/left.ready');
            $this->assertFileExists($barrier.'/right.ready');
            $this->assertNotSame(file_get_contents($barrier.'/left.ready'), file_get_contents($barrier.'/right.ready'));
            file_put_contents($barrier.'/start', 'go');

            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
            }
            $results = array_map(static fn (Process $process): array => json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $processes);
            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame([200, 422], $statuses);

            $invitation->refresh();
            $this->assertSame('accepted', $invitation->status);
            $this->assertSame(1, DB::table('asab_users')->where('email', 'same-invitation-race@x.test')->count());
            $this->assertSame(1, DB::table('asab_company_users')->where('company_id', $company->id)->count());
            $this->assertSame(1, DB::table('admin_sessions')->where('company_id', $company->id)->count());
            $acceptedUserId = DB::table('asab_users')->where('email', 'same-invitation-race@x.test')->value('id');
            $this->assertSame(2, DB::table('personal_access_tokens')->where('tokenable_id', $acceptedUserId)->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            if ($company) {
                DB::table('personal_access_tokens')->whereIn('tokenable_id', DB::table('asab_users')->where('email', 'same-invitation-race@x.test')->select('id'))->delete();
                DB::table('admin_sessions')->where('company_id', $company->id)->delete();
                if (Schema::hasTable('asab_company_invitations')) {
                    DB::table('asab_company_invitations')->where('company_id', $company->id)->delete();
                }
                if (Schema::hasTable('asab_company_users')) {
                    DB::table('asab_company_users')->where('company_id', $company->id)->delete();
                }
                DB::table('asab_user_roles')->whereIn('user_id', DB::table('asab_users')->where('email', 'same-invitation-race@x.test')->select('id'))->delete();
                DB::table('asab_users')->where('email', 'same-invitation-race@x.test')->delete();
                CompanySubscription::where('company_id', $company->id)->delete();
                Plan::where('code', 'like', 'invite-race-%')->delete();
                $company->delete();
            }
            foreach (glob($barrier.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($barrier);
        }
    }
}
