<?php

namespace Modules\Admin\Http\Controllers\Admin;

use App\Support\TemporaryPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\AdminSession;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\CompanySettings;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Modules\Admin\Notifications\SubscriptionReminderNotification;
use Modules\Admin\Notifications\UserPasswordResetNotification;
use Modules\Admin\Services\AuditService;
use Modules\Admin\Services\AuthService;
use Modules\Admin\Services\CompanyProvisioningService;
use Modules\Admin\Services\CredentialMailer;
use Modules\Admin\Services\CredentialSyncService;
use Modules\Admin\Services\NotificationService;
use Modules\Branch\Models\Branch;

class CompanyController extends AsabController
{
    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $perPage = min((int) $request->query('pageSize', 20), 100);
            $q = AsabCompany::query();

            if (($companyIds = $this->tenantCompanyIds()) !== null) {
                $q->whereIn('id', $companyIds);
            }

            if ($search = $request->query('search')) {
                $q->where('name', 'like', "%{$search}%");
            }
            $filter = $request->query('filter');
            if ($filter && $filter !== 'all') {
                in_array($filter, ['Basic', 'Professional', 'Enterprise'], true)
                    ? $q->where('plan', $filter)
                    : $q->where('status', $filter);
            }
            // Explicit plan/status params (contract batch 1, Part C) — alongside `filter`.
            if (($plan = $request->query('plan')) && $plan !== 'all') {
                $q->where('plan', $plan);
            }
            if (($status = $request->query('status')) && $status !== 'all') {
                $q->where('status', $status);
            }

            $p = $q->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', (int) $request->query('page', 1));

            $counts = $this->buildCounts(collect($p->items())->pluck('id')->all());

            return $this->paginated($p, array_map(fn ($c) => $this->present($c, $counts), $p->items()));
        });
    }

    /**
     * POST /admin/companies — create a company (FE completion request §1.4).
     * Side-effects: auto-create the company-admin account + welcome email, and
     * (for annual billing) provision the first invoice.
     */
    public function store(Request $request, CompanyProvisioningService $provisioning, CredentialMailer $mailer): JsonResponse
    {
        return $this->run(function () use ($request, $provisioning, $mailer) {
            if ($this->tenantCompanyIds() !== null) {
                throw new AsabException(
                    'FORBIDDEN',
                    'Global admin authority is required to create companies',
                    'يلزم صلاحية مدير النظام العام لإنشاء شركة',
                    403,
                );
            }

            $data = $request->validate([
                'name' => 'required|string|max:200',
                'logo' => 'nullable|string|max:255',
                'contactName' => 'nullable|string|max:200',
                'contactEmail' => 'nullable|email|max:191',
                'contactPhone' => 'nullable|string|max:32',
                'city' => 'nullable|string|max:80',
                'plan' => 'required|in:Basic,Professional,Enterprise',
                'billingCycle' => 'sometimes|in:monthly,annual',
                'branchesLimitOverride' => 'sometimes|integer|min:1|max:1000',
                'modules' => 'nullable|array',
                'modules.*' => 'string',
                'adminEmail' => 'nullable|email|max:191',
            ]);

            $rawAdminEmail = isset($data['adminEmail']) ? trim((string) $data['adminEmail']) : '';
            $rawContactEmail = isset($data['contactEmail']) ? trim((string) $data['contactEmail']) : '';
            $adminEmail = $rawAdminEmail !== '' ? $rawAdminEmail : ($rawContactEmail !== '' ? $rawContactEmail : null);
            $billingCycle = $data['billingCycle'] ?? 'monthly';

            if ($adminEmail !== null && AsabUser::withTrashed()->where('email', $adminEmail)->exists()) {
                throw ValidationException::withMessages([
                    'adminEmail' => ['البريد الإلكتروني مسجّل مسبقاً في النظام.'],
                ]);
            }

            [$company, $adminBundle] = DB::transaction(function () use ($data, $provisioning, $adminEmail, $rawContactEmail, $billingCycle) {
                $catalogPlan = Plan::where('code', strtolower($data['plan']))->first();
                if (! $catalogPlan) {
                    throw ValidationException::withMessages([
                        'plan' => ["Plan '{$data['plan']}' does not exist in catalog."],
                    ]);
                }

                if ($adminEmail !== null && AsabUser::withTrashed()->where('email', $adminEmail)->exists()) {
                    throw ValidationException::withMessages([
                        'adminEmail' => ['البريد الإلكتروني مسجّل مسبقاً في النظام.'],
                    ]);
                }

                $company = AsabCompany::create([
                    'name' => $data['name'],
                    'logo' => $data['logo'] ?? null,
                    'contact_name' => $data['contactName'] ?? null,
                    'contact_email' => $rawContactEmail !== '' ? $rawContactEmail : null,
                    'contact_phone' => $data['contactPhone'] ?? null,
                    'city' => $data['city'] ?? null,
                    'plan' => $data['plan'],
                    'status' => 'trial',
                    'max_branches' => $data['branchesLimitOverride'] ?? $this->planLimit($data['plan'], 'branches'),
                    'max_users' => $this->planLimit($data['plan'], 'users'),
                    'modules' => $data['modules'] ?? [],
                    'admin_email' => $adminEmail,
                    'start_date' => now(),
                    'next_billing' => $billingCycle === 'annual' ? now()->addYear() : now()->addMonth(),
                ]);

                $adminBundle = $adminEmail !== null
                    ? $provisioning->createAdminUserWithWelcome($company, $adminEmail, $data['contactName'] ?? null, $data['contactPhone'] ?? null)
                    : null;

                // Provision authoritative subscription (SUB-01 / BE-11: no invoices created)
                $provisioning->provisionSubscription($company, $data['plan'], $billingCycle);

                CompanySettings::firstOrCreate(
                    ['company_id' => $company->id],
                    [
                        'legal_name' => $company->name,
                        'display_name' => $company->name,
                        'primary_city' => $company->city,
                        'email' => $company->contact_email,
                        'phone' => $company->contact_phone,
                    ],
                );

                return [$company, $adminBundle];
            });

            $emailSent = $adminBundle !== null
                ? $mailer->send($adminBundle['user'], $adminBundle['notification'])
                : null;

            return $this->created(array_merge($this->present($company), [
                'adminUserId' => $adminBundle['user']->id ?? null,
                'emailSent' => $emailSent,
            ]));
        });
    }

    public function show(string $id): JsonResponse
    {
        return $this->run(fn () => $this->ok($this->present($this->findScopedCompany($id))));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $company = $this->findScopedCompany($id);
            $data = $request->validate([
                'name' => 'sometimes|string|max:200',
                'contactName' => 'sometimes|string|max:200',
                'contactEmail' => 'sometimes|email|max:191',
                'contactPhone' => 'sometimes|string|max:32',
                'city' => 'sometimes|string|max:80',
                'plan' => 'sometimes|in:Basic,Professional,Enterprise',
                'modules' => 'sometimes|array',
            ]);

            DB::transaction(function () use ($company, $data) {
                $company->fill(array_filter([
                    'name' => $data['name'] ?? null,
                    'contact_name' => $data['contactName'] ?? null,
                    'contact_email' => $data['contactEmail'] ?? null,
                    'contact_phone' => $data['contactPhone'] ?? null,
                    'city' => $data['city'] ?? null,
                    'plan' => $data['plan'] ?? null,
                ], fn ($v) => $v !== null));
                if (isset($data['modules'])) {
                    $company->modules = $data['modules'];
                }
                $company->save();
            });

            return $this->ok($this->present($company->fresh()));
        });
    }

    public function destroy(string $id): JsonResponse
    {
        return $this->run(function () use ($id) {
            $scoped = $this->findScopedCompany($id);
            DB::transaction(function () use ($scoped) {
                $company = AsabCompany::whereKey($scoped->id)->lockForUpdate()->firstOrFail();
                $this->revokeCompanySessionsAndTokens($company->id);
                $company->delete();
            });

            return $this->noContent();
        });
    }

    public function suspend(string $id): JsonResponse
    {
        return $this->setStatus($id, 'suspended');
    }

    public function activate(string $id): JsonResponse
    {
        return $this->setStatus($id, 'active');
    }

    private function setStatus(string $id, string $status): JsonResponse
    {
        return $this->run(function () use ($id, $status) {
            $scoped = $this->findScopedCompany($id);
            $company = DB::transaction(function () use ($scoped, $status) {
                $company = AsabCompany::whereKey($scoped->id)->lockForUpdate()->firstOrFail();
                $company->update(['status' => $status]);
                if ($status === 'suspended') {
                    $this->revokeCompanySessionsAndTokens($company->id);
                }

                return $company;
            });

            // Notify the company's dashboard in real time when it is suspended (spec §8).
            if ($status === 'suspended') {
                $sub = \Modules\Admin\Models\CompanySubscription::withoutGlobalScopes()->where('company_id', $company->id)->first();
                if ($sub) {
                    app(\Modules\Admin\Services\RealtimeBroadcaster::class)->subscriptionSuspended($sub);
                }
            }

            return $this->ok($this->present($company));
        });
    }

    /**
     * Revoke all dashboard sessions, tokens, and linked mobile tokens scoped to
     * this company without touching sessions/memberships in other companies.
     */
    private function revokeCompanySessionsAndTokens(string $companyId): void
    {
        $sessions = AdminSession::where('company_id', $companyId)
            ->whereNull('revoked_at')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $tokenIds = [];
        foreach ($sessions as $session) {
            $session->update(['revoked_at' => now()]);
            foreach (['current_access_token_id', 'current_refresh_token_id', 'legacy_access_token_id'] as $col) {
                if ($session->{$col}) {
                    $tokenIds[] = $session->{$col};
                }
            }
        }

        $sessionIds = $sessions->pluck('id')->all();
        if ($sessionIds !== []) {
            $familyTokenIds = PersonalAccessToken::whereIn('session_id', $sessionIds)->pluck('id')->all();
            $tokenIds = array_merge($tokenIds, $familyTokenIds);
        }

        if ($tokenIds !== []) {
            $tokenIds = array_values(array_unique($tokenIds));
            sort($tokenIds);
            PersonalAccessToken::whereIn('id', $tokenIds)
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get()
                ->each->delete();
        }

        $userIds = CompanyUser::where('company_id', $companyId)->pluck('user_id')->all();
        $primaryUserIds = AsabUser::withoutGlobalScope('tenant')
            ->where('company_id', $companyId)
            ->pluck('id')
            ->all();
        $allUserIds = array_values(array_unique(array_merge($userIds, $primaryUserIds)));

        $credentials = app(CredentialSyncService::class);
        foreach ($allUserIds as $userId) {
            $user = AsabUser::withoutGlobalScope('tenant')->whereKey($userId)->first();
            if (! $user) {
                continue;
            }
            $hasOtherActiveCompany = CompanyUser::where('user_id', $userId)
                ->where('company_id', '!=', $companyId)
                ->where('status', 'active')
                ->exists();
            if (! $hasOtherActiveCompany) {
                PersonalAccessToken::where('tokenable_id', $userId)
                    ->whereNull('session_id')
                    ->lockForUpdate()
                    ->get()
                    ->each->delete();
            }
            $credentials->revokeMobileForCompany($user, $companyId);
        }
    }

    public function upgrade(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $data = $request->validate(['plan' => 'required|in:Basic,Professional,Enterprise']);
            $company = $this->findScopedCompany($id);
            $company->update([
                'plan' => $data['plan'],
                'max_branches' => $this->planLimit($data['plan'], 'branches'),
                'max_users' => $this->planLimit($data['plan'], 'users'),
            ]);

            return $this->ok($this->present($company->fresh()));
        });
    }

    public function modules(string $id): JsonResponse
    {
        return $this->run(fn () => $this->ok(['modules' => $this->findScopedCompany($id)->modules ?? []]));
    }

    public function updateModules(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $data = $request->validate(['modules' => 'required|array']);
            $company = $this->findScopedCompany($id);
            $company->update(['modules' => $data['modules']]);

            return $this->ok(['modules' => $company->modules]);
        });
    }

    public function usage(string $id): JsonResponse
    {
        return $this->run(function () use ($id) {
            $company = $this->findScopedCompany($id);
            $branchCount = $this->companyBranchCount($company->id);
            $userCount = \Modules\Admin\Models\AsabUser::where('company_id', $company->id)->count();

            return $this->ok([
                'branches' => ['used' => $branchCount, 'max' => $company->max_branches],
                'users' => ['used' => $userCount, 'max' => $company->max_users],
            ]);
        });
    }

    /**
     * POST /admin/companies/{id}/admin/reset-password (contract batch 1, A6).
     * Resets the company-admin's password and emails it — never returns plaintext.
     */
    public function resetAdminPassword(Request $request, CredentialSyncService $credentials, CredentialMailer $mailer, AuthService $auth, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $credentials, $mailer, $auth, $id) {
            $data = $request->validate(['notify' => 'sometimes|boolean']);
            $company = $this->findScopedCompany($id);
            $admin = $this->resolveCompanyAdmin($company);
            if (! $admin) {
                throw new AsabException('NOT_FOUND', 'Company has no admin account', 'لا يوجد حساب مدير لهذه الشركة', 404);
            }

            $temporaryPassword = TemporaryPassword::generate();
            $resetAt = now();

            DB::transaction(function () use ($admin, $temporaryPassword, $credentials, $auth) {
                $lockedAdmin = AsabUser::whereKey($admin->id)->lockForUpdate()->firstOrFail();
                $lockedAdmin->forceFill([
                    'password' => $temporaryPassword,
                    'must_change_password' => true,
                ])->save();
                $auth->invalidateAllSessionsAndTokens($lockedAdmin);
                $credentials->pushToMobile($lockedAdmin, forceReset: true);
            });

            $emailSent = ($data['notify'] ?? true)
                ? $mailer->send($admin, new UserPasswordResetNotification($temporaryPassword))
                : false;

            return $this->ok([
                'ok' => true,
                'emailedTo' => $admin->email,
                'emailSent' => $emailSent,
                'resetAt' => $resetAt->toIso8601String(),
            ]);
        });
    }

    /**
     * POST /admin/companies/{id}/impersonate (contract batch 1, A7) — security-sensitive.
     * Mints a short-lived (30-min), no-refresh Sanctum token as the company-admin
     * and writes an explicit audit entry. Admin-only (enforced by route middleware).
     */
    public function impersonate(Request $request, AuditService $audit, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $audit, $id) {
            if (AuditService::isImpersonationToken($request->user()?->currentAccessToken())) {
                throw new AsabException(
                    'IMPERSONATION_RESTRICTED',
                    'Impersonation tokens cannot initiate another impersonation session',
                    'لا يمكن لرمز الدخول بالنيابة بدء جلسة دخول بالنيابة أخرى',
                    403,
                );
            }

            $company = $this->findScopedCompany($id);
            if ($company->status === 'suspended') {
                throw new AsabException('COMPANY_SUSPENDED', 'Cannot impersonate a suspended company', 'لا يمكن الدخول بالنيابة لشركة موقوفة', 403);
            }

            $admin = $this->resolveCompanyAdmin($company);
            if (! $admin) {
                throw new AsabException('NOT_FOUND', 'Company has no admin account', 'لا يوجد حساب مدير لهذه الشركة', 404);
            }
            if ($admin->status !== 'active') {
                throw new AsabException('USER_INACTIVE', 'Target admin account is not active', 'حساب المدير المستهدف غير نشط', 403);
            }

            $impersonator = $request->user();
            $expiresAt = now()->addMinutes(30);
            $token = $admin->createToken(
                'impersonation',
                ['impersonation', 'impersonator:'.$impersonator->id],
                $expiresAt,
            )->plainTextToken;

            $audit->record(
                'impersonate',
                $impersonator,
                'company',
                $company->id,
                'Admin impersonated company-admin '.$admin->email,
                [],
                ['targetUserId' => $admin->id, 'impersonatorUserId' => $impersonator->id],
                $request,
            );

            return $this->ok([
                'token' => $token,
                'expiresAt' => $expiresAt->toIso8601String(),
                'userId' => $admin->id,
            ]);
        });
    }

    /**
     * POST /admin/companies/{id}/send-reminder (contract batch 1, A8).
     * Dispatches a renewal reminder to the company-admin over the chosen channels.
     */
    public function sendReminder(Request $request, NotificationService $notifications, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $notifications, $id) {
            $data = $request->validate([
                'channels' => 'required|array|min:1',
                'channels.*' => 'in:email,inApp',
                'message' => 'sometimes|nullable|string|max:500',
            ]);

            $company = $this->findScopedCompany($id);
            $channels = array_values(array_unique($data['channels']));
            $message = $data['message'] ?? 'تذكير بتجديد اشتراك '.$company->name;
            $sentAt = now();

            if (in_array('inApp', $channels, true)) {
                $notifications->pushToRole($company->id, 'company-admin', 'subscription.reminder', 'تذكير بالتجديد', $message);
            }
            if (in_array('email', $channels, true)) {
                $admin = $this->resolveCompanyAdmin($company);
                if ($admin) {
                    try {
                        $admin->notify(new SubscriptionReminderNotification($company->name, $message));
                    } catch (\Throwable $e) {
                        Log::warning('Reminder email failed: '.$e->getMessage());
                    }
                }
            }

            return $this->ok(['ok' => true, 'sentAt' => $sentAt->toIso8601String(), 'channels' => $channels]);
        });
    }

    private function findScopedCompany(string $id): AsabCompany
    {
        $company = AsabCompany::findOrFail($id);
        $allowed = $this->tenantCompanyIds();
        if ($allowed !== null && ! in_array($company->id, $allowed, true)) {
            throw new AsabException(
                'FORBIDDEN',
                'You do not have permission to access this company',
                'ليس لديك صلاحية للوصول إلى هذه الشركة',
                403,
            );
        }

        return $company;
    }

    /**
     * Resolve a company's eligible company-admin strictly within the company:
     * active user, company-admin role assignment, and active CompanyUser membership.
     */
    private function resolveCompanyAdmin(AsabCompany $company): ?AsabUser
    {
        $eligible = fn ($q) => $q->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereHas('roleAssignments', fn ($r) => $r->where('role_key', 'company-admin'))
            ->whereHas('companyMemberships', fn ($m) => $m->where('company_id', $company->id)
                ->where('role_key', 'company-admin')
                ->where('status', 'active'));

        $user = $eligible(AsabUser::query())->first();

        if (! $user && $company->admin_email) {
            $user = $eligible(AsabUser::where('email', $company->admin_email))->first();
        }

        return $user;
    }

    /**
     * Aggregate brand/restaurant/user/branch counts for a set of companies in one
     * grouped query each, so present() never queries per row (contract batch 1, Part B).
     *
     * @param  array<int, string>  $companyIds
     * @return array{brands:array, restaurants:array, users:array, branches:array}
     */
    private function buildCounts(array $companyIds): array
    {
        if (empty($companyIds)) {
            return ['brands' => [], 'restaurants' => [], 'users' => [], 'branches' => []];
        }

        $countBy = fn ($query, string $column) => $query->whereIn($column, $companyIds)
            ->selectRaw("{$column} as cid, count(*) as c")->groupBy($column)->pluck('c', 'cid')->all();

        $branches = [];
        try {
            $branches = $countBy(Branch::query(), 'asab_company_id');
        } catch (\Throwable $e) {
            $branches = [];
        }

        return [
            'brands' => $countBy(AsabBrand::query(), 'company_id'),
            'restaurants' => $countBy(AsabRestaurant::query(), 'company_id'),
            'users' => $countBy(AsabUser::query(), 'company_id'),
            'branches' => $branches,
        ];
    }

    private function companyBranchCount(string $companyId): int
    {
        try {
            return \Modules\Branch\Models\Branch::where('asab_company_id', $companyId)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function planLimit(string $plan, string $kind): int
    {
        $map = [
            'Basic' => ['branches' => 5, 'users' => 15],
            'Professional' => ['branches' => 20, 'users' => 60],
            'Enterprise' => ['branches' => 100, 'users' => 300],
        ];

        return $map[$plan][$kind] ?? 5;
    }

    /**
     * @param  array{brands:array, restaurants:array, users:array, branches:array}|null  $counts
     *                                                                                            Precomputed count maps (from buildCounts) — when omitted, computed for this
     *                                                                                            single company so single-resource endpoints stay correct without N+1 on lists.
     */
    private function present(AsabCompany $c, ?array $counts = null): array
    {
        $counts ??= $this->buildCounts([$c->id]);

        return [
            'id' => $c->id,
            'name' => $c->name,
            'logo' => $c->logo,
            'contactName' => $c->contact_name,
            'contactEmail' => $c->contact_email,
            'contactPhone' => $c->contact_phone,
            'city' => $c->city,
            'plan' => $c->plan,
            'status' => $c->status,
            'brands' => (int) ($counts['brands'][$c->id] ?? 0),
            'restaurants' => (int) ($counts['restaurants'][$c->id] ?? 0),
            'users' => (int) ($counts['users'][$c->id] ?? 0),
            'usedBranches' => (int) ($counts['branches'][$c->id] ?? 0),
            'maxBranches' => $c->max_branches,
            'maxUsers' => $c->max_users,
            'monthlyRevenue' => $c->monthly_revenue,
            'daysLeft' => $c->next_billing ? (int) now()->diffInDays($c->next_billing, false) : null,
            'startDate' => optional($c->start_date)->toIso8601String(),
            'nextBilling' => optional($c->next_billing)->toIso8601String(),
            'modules' => $c->modules ?? [],
            'adminEmail' => $c->admin_email,
            'createdAt' => optional($c->created_at)->toIso8601String(),
        ];
    }
}
