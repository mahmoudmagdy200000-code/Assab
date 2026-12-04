<?php

namespace Modules\Admin\Http\Controllers\Admin;

use App\Support\TemporaryPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Notifications\UserPasswordResetNotification;
use Modules\Admin\Services\AuthService;
use Modules\Admin\Services\AccountantModuleService;
use Modules\Admin\Services\AccountantScopeService;
use Modules\Admin\Services\CredentialMailer;
use Modules\Admin\Services\CredentialSyncService;
use Modules\Admin\Services\IdentityMapService;
use Modules\Admin\Services\ManagerBranchSyncService;
use Modules\Admin\Services\Provisioning\LegacyProvisionerRegistry;
use Modules\Admin\Support\RoleLabels;
use Modules\Branch\Models\Branch;

class UserController extends AsabController
{
    /** @see RoleLabels — shared with the lookups the pickers read. */
    private const ROLE_LABELS = RoleLabels::LABELS;

    /**
     * Why an accountant's restaurants/scope are refused here rather than dropped.
     * `prohibited` still permits an absent or EMPTY value, so a client sending
     * `restaurants: []` is unaffected — only a non-empty assignment 422s.
     */
    private const ACCOUNTANT_SCOPE_MESSAGES = [
        'restaurants.prohibited' => 'An accountant is assigned at brand level. Assign restaurants via PATCH /admin/accountants/{id}/assignments.',
        'scope.prohibited' => "An accountant's scope is always 'brand'.",
    ];

    public function __construct(
        private readonly CredentialMailer $mailer,
        private readonly CredentialSyncService $credentials,
        private readonly LegacyProvisionerRegistry $provisioners,
        private readonly IdentityMapService $identity,
        private readonly AccountantScopeService $scope,
        private readonly AccountantModuleService $modules,
        private readonly ManagerBranchSyncService $managerSync,
        private readonly AuthService $auth,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $perPage = min((int) $request->query('pageSize', 20), 100);
            // reportsTo is presented as {id, name}; without the eager load that
            // is one extra query per row.
            $q = AsabUser::query()->with(['roleAssignments', 'reportsTo:id,name']);

            if ($search = $request->query('search')) {
                $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            }
            if ($status = $request->query('status')) {
                if ($status === 'archived') {
                    $q->onlyTrashed();
                } elseif ($status !== 'all') {
                    $q->where('status', $status);
                }
            }
            if ($companyId = $request->query('companyId')) {
                $q->where('company_id', $companyId);
            }
            // `role` is the contract alias for `roleFilter` (Admin dashboard batch 1, Part C).
            if ($role = $request->query('roleFilter', $request->query('role'))) {
                $q->whereHas('roleAssignments', fn ($r) => $r->where('role_key', $role));
            }
            if ($brand = $request->query('brand', $request->query('brandFilter'))) {
                $q->whereHas('roleAssignments', fn ($r) => $r->whereJsonContains('brand_ids', $brand));
            }

            $p = $q->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', (int) $request->query('page', 1));

            // Resolve every referenced brand/restaurant/branch name once for the
            // page, then present each row against the shared maps (no per-row N+1).
            $items = $p->items();
            $maps = $this->nameMaps($items);

            return $this->paginated($p, array_map(fn ($u) => $this->present($u, $maps), $items));
        });
    }

    public function store(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $rules = [
                'name' => 'required|string|max:200',
                'email' => 'required|email|max:191|unique:asab_users,email',
                'phone' => 'nullable|string|max:32',
                'role' => 'required|in:admin,head,accountant,branch,procurement,supplier,brand-owner',
                'companyId' => ['nullable', 'uuid', Rule::exists('asab_companies', 'id')->whereNull('deleted_at')],
                'brands' => 'nullable|array',
                'restaurants' => 'nullable|array',
                'branches' => 'nullable|array',
                'modules' => 'nullable|array',
                'scope' => 'nullable|in:all,brand,restaurant,branch',
                // asab_users.reports_to_id is a uuid column with no FK, so this
                // rule is the only thing between a display name typed by the
                // client and a permanently unresolvable head reference.
                'reportsTo' => ['nullable', 'uuid', Rule::exists('asab_users', 'id')->whereNull('deleted_at')],
                'status' => 'nullable|in:active,inactive',
                'credentialMode' => 'sometimes|in:manual,email',
                'password' => 'required_if:credentialMode,manual|nullable|string|min:8|max:128',
                'passwordConfirmation' => 'required_if:credentialMode,manual|nullable|string|same:password',
                'sendLoginEmail' => 'sometimes|boolean',
            ];
            // Per-role assignment rules (client meeting): a branch manager runs
            // exactly ONE branch; an accountant is assigned at BRAND level.
            $role = $request->input('role');
            if ($role === 'branch') {
                $rules['branches'] = 'required|array|size:1';
                // branch_managers.branch_id is a real FK from here on: an id that
                // does not exist would surface as a 500 rather than a 422.
                $rules['branches.*'] = 'uuid|exists:branches,id';
                // companyId is de-facto required here — BranchManagerProvisioner
                // fails closed on a companyless user — but it stays out of the
                // rules on purpose: the published contract says that case answers
                // BRANCH_NOT_IN_COMPANY, and a `required` rule would silently
                // switch the code to VALIDATION_ERROR. The provisioner names the
                // field in error.details instead.
            } elseif ($role === 'accountant') {
                $rules['brands'] = 'required|array|min:1';
                // The brand ids are consumed as the account's tenant below, so an
                // unknown id must fail here rather than produce a companyless
                // accountant whose every screen answers WRONG_TENANT.
                $rules['brands.*'] = ['uuid', Rule::exists('asab_brands', 'id')->whereNull('deleted_at')];
                // assignmentAttributes() hard-forces scope=brand and zeroes
                // restaurant_ids, so accepting these returned a 201 echoing
                // "restaurants": [] that read as saved. Reject instead —
                // restaurant scope belongs to the distribution screen
                // (PATCH /admin/accountants/{id}/assignments).
                $rules['restaurants'] = 'prohibited';
                $rules['scope'] = 'prohibited';
            } elseif ($role === 'brand-owner') {
                $rules['companyId'] = ['required', 'uuid', Rule::exists('asab_companies', 'id')->whereNull('deleted_at')];
                $rules['brands.*'] = ['uuid', Rule::exists('asab_brands', 'id')->whereNull('deleted_at')];
            } elseif ($role === 'supplier') {
                // OPTIONAL since 2026-07-20. A supplier contracts with ASAB and
                // serves every company, so there is usually no company directory
                // entry to point at — omitting it creates the platform supplier
                // from this login. Still accepted, and still meaningful, when the
                // login belongs to ONE company's own supplier: it names which
                // record the login owns, so an admin cannot blind-reset an
                // unrelated mobile account by typing a colliding email.
                $rules['supplierId'] = 'nullable|uuid|exists:asab_suppliers,id';
            }
            $data = $request->validate($rules, self::ACCOUNTANT_SCOPE_MESSAGES);
            // Resolved BEFORE the insert: an accountant with no company is a
            // dead account — ResolveTenant answers «المستخدم غير مرتبط بشركة» on
            // every company surface, and their brand list comes back empty
            // (reported 2026-08-04). The wizard sends brands, brands name a
            // company, so derive it instead of storing NULL.
            $data['companyId'] = $this->resolveAssignedCompanyId($data);

            if ($data['role'] === 'brand-owner' && ! empty($data['brands'])) {
                $foreignCount = AsabBrand::withoutGlobalScope('tenant')
                    ->whereIn('id', $data['brands'])
                    ->where('company_id', '!=', $data['companyId'])
                    ->count();
                if ($foreignCount > 0) {
                    throw new AsabException(
                        'BRAND_NOT_IN_COMPANY',
                        'The selected brands do not belong to this company.',
                        'العلامات المختارة لا تتبع الشركة المحددة.',
                        422,
                        ['brands' => ['العلامات المختارة لا تتبع الشركة المحددة.']],
                    );
                }
            }

            // One temporary password: used for the account and (optionally) emailed
            // so the user can sign in (Admin dashboard batch 1, Part B).
            $credentialMode = $data['credentialMode'] ?? 'email';
            $temporaryPassword = $credentialMode === 'manual'
                ? $data['password']
                : TemporaryPassword::generate();

            $user = DB::transaction(function () use ($data, $temporaryPassword) {
                $user = AsabUser::create([
                    'company_id' => $data['companyId'] ?? null,
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'] ?? null,
                    'password' => Hash::make($temporaryPassword),
                    'must_change_password' => true,
                    'avatar' => mb_substr($data['name'], 0, 1),
                    'status' => $data['status'] ?? 'active',
                    'reports_to_id' => $data['reportsTo'] ?? null,
                    'default_page' => $this->defaultPage($data['role']),
                ]);

                AsabUserRole::create(array_merge([
                    'user_id' => $user->id,
                    'role_key' => $data['role'],
                    'module_keys' => $data['modules'] ?? [],
                ], $this->assignmentAttributes($data['role'], $data)));

                if ($user->company_id !== null) {
                    CompanyUser::firstOrCreate(
                        ['company_id' => $user->company_id, 'user_id' => $user->id],
                        ['role_key' => $data['role'], 'status' => $user->status]
                    );
                }

                // Roles that also exist in the mobile world get the SAME password
                // written to their legacy table, so the one email below opens both
                // (client requirement). Dashboard-only roles resolve to null.
                $this->provisioners->for($data['role'])?->provision($user, $data, $temporaryPassword);

                return $user;
            });

            // Delivery defaults ON (BACKEND_API_SPEC.md §users.store): an account
            // whose password was never sent is unusable until an admin resets it.
            $emailSent = ($data['credentialMode'] ?? 'email') === 'email' && ($data['sendLoginEmail'] ?? true)
                ? $this->emailTemporaryPassword($user, $temporaryPassword)
                : (($data['credentialMode'] ?? 'email') === 'manual' ? null : false);

            return $this->created($this->present($user->load(['roleAssignments', 'reportsTo:id,name'])) + [
                'credentialMode' => $credentialMode,
                'emailSent' => $emailSent,
            ]);
        });
    }

    /**
     * POST /admin/users/{id}/reset-password (Admin dashboard contract batch 1, A3).
     * Generates a temporary password, revokes existing sessions, and emails it —
     * the password is never returned in the response or logged (zero-trust).
     */
    public function resetPassword(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $data = $request->validate([
                'mode' => 'sometimes|in:manual,email',
                'sendEmail' => 'sometimes|boolean',
                'password' => 'required_if:mode,manual|nullable|string|min:8|max:128',
                'passwordConfirmation' => 'required_if:mode,manual|nullable|string|same:password',
            ]);
            $mode = $data['mode'] ?? 'email';
            $user = AsabUser::findOrFail($id);
            $temporaryPassword = $mode === 'manual'
                ? $data['password']
                : TemporaryPassword::generate();

            DB::transaction(function () use ($user, $temporaryPassword) {
                $lockedUser = AsabUser::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $lockedUser->forceFill([
                    'password' => Hash::make($temporaryPassword),
                    'must_change_password' => true,
                ])->save();

                $this->auth->invalidateAllSessionsAndTokens($lockedUser);
                // No-op unless this user has a linked mobile account; when they
                // do, the emailed password must open both worlds.
                $this->credentials->pushToMobile($lockedUser, forceReset: true);
            });

            $emailSent = $mode === 'email' && ($data['sendEmail'] ?? true)
                ? $this->emailTemporaryPassword($user, $temporaryPassword)
                : ($mode === 'manual' ? null : false);

            return $this->ok(['ok' => true, 'mode' => $mode, 'emailSent' => $emailSent]);
        });
    }

    /** Best-effort temp-password email; a mail outage must not fail the request. */
    private function emailTemporaryPassword(AsabUser $user, string $temporaryPassword): bool
    {
        return $this->mailer->send($user, new UserPasswordResetNotification($temporaryPassword));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $user = AsabUser::with('roleAssignments')->findOrFail($id);
            $assignment = $user->roleAssignments->first();
            $roleKey = $assignment->role_key ?? null;

            // Role is immutable here; scope arrays are editable under the same
            // per-role rules as store() (branch = one branch, accountant = brands).
            $rules = [
                'name' => 'sometimes|string|max:200',
                'phone' => 'sometimes|string|max:32',
                'status' => 'sometimes|in:active,inactive',
                // nullable: array_filter() below already makes an explicit null a
                // no-op, so keep that contract rather than 422-ing on it.
                'reportsTo' => ['sometimes', 'nullable', 'uuid', Rule::exists('asab_users', 'id')->whereNull('deleted_at')],
                'brands' => 'sometimes|array',
                'restaurants' => 'sometimes|array',
                'branches' => 'sometimes|array',
                'modules' => 'sometimes|array',
                'scope' => 'sometimes|in:all,brand,restaurant,branch',
            ];
            if ($roleKey === 'branch') {
                $rules['branches'] = 'sometimes|array|size:1';
            } elseif ($roleKey === 'accountant') {
                $rules['brands'] = 'sometimes|array|min:1';
                // Same contract as store(): brand-level here, restaurants via
                // the distribution endpoints.
                $rules['restaurants'] = 'prohibited';
                $rules['scope'] = 'prohibited';
            }
            $data = $request->validate($rules, self::ACCOUNTANT_SCOPE_MESSAGES);

            DB::transaction(function () use ($user, $assignment, $roleKey, $data) {
                if (($data['status'] ?? null) === 'inactive' && $user->company_id !== null) {
                    AsabCompany::whereKey($user->company_id)->lockForUpdate()->first();
                    $this->assertNotLastCompanyAdmin($user);
                }

                $lockedUser = AsabUser::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $lockedUser->update(array_filter([
                    'name' => $data['name'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'status' => $data['status'] ?? null,
                    'reports_to_id' => $data['reportsTo'] ?? null,
                ], fn ($v) => $v !== null));

                $updates = $assignment ? $this->assignmentUpdates($roleKey, $data) : [];
                if ($assignment && $updates !== []) {
                    $assignment->update($updates);
                }

                if ($roleKey === 'branch' && ! empty($data['branches'][0])) {
                    $this->managerSync->sync($lockedUser->id, $data['branches'][0]);
                }

                if (($data['status'] ?? null) === 'inactive') {
                    $this->auth->invalidateAllSessionsAndTokens($lockedUser);
                    $this->credentials->disableOnMobile($lockedUser, allowOpenHandoverTokenRevoke: true);
                } elseif ($updates !== []) {
                    $this->auth->invalidateAllSessionsAndTokens($lockedUser);
                }
            });

            return $this->ok($this->present($user->fresh(['roleAssignments', 'reportsTo:id,name'])));
        });
    }

    public function destroy(string $id): JsonResponse
    {
        return $this->run(function () use ($id) {
            $user = AsabUser::findOrFail($id);
            DB::transaction(function () use ($user) {
                if ($user->company_id !== null) {
                    AsabCompany::whereKey($user->company_id)->lockForUpdate()->first();
                    $this->assertNotLastCompanyAdmin($user);
                }
                $lockedUser = AsabUser::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $this->auth->invalidateAllSessionsAndTokens($lockedUser);
                // Removing the dashboard user must also close the mobile login
                // it provisioned; asab_users alone cannot reach the legacy guards.
                $this->credentials->disableOnMobile($lockedUser, allowOpenHandoverTokenRevoke: true);
                // ...and drop its identity links, or the legacy row stays claimed
                // by a deleted user and re-creating the account 422s as ambiguous.
                $this->identity->releaseDashboard($lockedUser->id);
                $lockedUser->delete();
            });

            return $this->noContent();
        });
    }

    public function import(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $validated = $request->validate([
                'file' => 'required|file',
                'companyId' => ['nullable', 'uuid', Rule::exists('asab_companies', 'id')->whereNull('deleted_at')],
                'sendLoginEmail' => 'sometimes|boolean',
            ]);
            $file = $request->file('file');
            $rawRows = array_map('str_getcsv', file($file->getRealPath()));
            $header = array_map('trim', array_shift($rawRows) ?? []);
            if ($header === [] || $header === ['']) {
                throw new AsabException(
                    'VALIDATION_ERROR',
                    'Import aborted atomically because the CSV header is missing.',
                    'تم إيقاف الاستيراد بالكامل لعدم وجود ترويسة صالحة في الملف.',
                    422,
                    ['errors' => [['row' => 1, 'field' => 'csv', 'message' => 'missing CSV header']], 'imported' => 0, 'skipped' => 0],
                );
            }
            $sendLoginEmail = $validated['sendLoginEmail'] ?? true;
            $defaultCompanyId = $validated['companyId'] ?? $request->user()->company_id;
            $allowedRoles = ['admin', 'head', 'accountant', 'branch', 'procurement', 'supplier', 'brand-owner'];
            $allowedScopes = ['all', 'brand', 'restaurant', 'branch'];
            $allowedStatuses = ['active', 'inactive'];

            $parseIds = static function ($raw): array {
                if (! is_string($raw) || trim($raw) === '') {
                    return [];
                }

                return array_values(array_filter(array_map('trim', preg_split('/[;|,]/', $raw) ?: [])));
            };

            $prepared = [];
            $skipped = 0;
            $errors = [];
            $seenEmails = [];

            foreach ($rawRows as $i => $row) {
                if (count($row) === 1 && trim((string) ($row[0] ?? '')) === '') {
                    continue;
                }
                $line = $i + 2;
                if (count($row) !== count($header)) {
                    $errors[] = ['row' => $line, 'field' => 'csv', 'message' => 'malformed CSV column count'];

                    continue;
                }
                $data = array_combine($header, $row);
                $email = trim((string) ($data['email'] ?? $data['البريد'] ?? ''));
                $name = trim((string) ($data['name'] ?? $data['الاسم'] ?? ''));
                $role = trim((string) ($data['role'] ?? $data['الدور'] ?? 'accountant'));
                if ($email === '' || $name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = ['row' => $line, 'field' => 'email/name', 'message' => 'missing or invalid email/name'];

                    continue;
                }
                if (! in_array($role, $allowedRoles, true)) {
                    $errors[] = ['row' => $line, 'field' => 'role', 'message' => "unsupported role '{$role}'"];

                    continue;
                }
                $lowerEmail = mb_strtolower($email);
                if (isset($seenEmails[$lowerEmail])) {
                    $errors[] = ['row' => $line, 'field' => 'email', 'message' => 'duplicate email in import batch'];

                    continue;
                }
                $seenEmails[$lowerEmail] = true;

                if (AsabUser::withTrashed()->where('email', $email)->exists()) {
                    $skipped++;

                    continue;
                }

                $brandIds = $parseIds($data['brand_ids'] ?? $data['brands'] ?? '');
                $branchIds = $parseIds($data['branch_ids'] ?? $data['branches'] ?? '');
                $restaurantIds = $parseIds($data['restaurant_ids'] ?? $data['restaurants'] ?? '');
                $supplierId = trim((string) ($data['supplier_id'] ?? $data['supplierId'] ?? '')) ?: null;
                $rowScope = trim((string) ($data['scope'] ?? '')) ?: null;
                $rowStatus = trim((string) ($data['status'] ?? '')) ?: 'active';

                if (! in_array($rowStatus, $allowedStatuses, true)) {
                    $errors[] = ['row' => $line, 'field' => 'status', 'message' => "unsupported status '{$rowStatus}'"];

                    continue;
                }
                if ($rowScope !== null && ! in_array($rowScope, $allowedScopes, true)) {
                    $errors[] = ['row' => $line, 'field' => 'scope', 'message' => "unsupported scope '{$rowScope}'"];

                    continue;
                }

                $rowCompanyId = trim((string) ($data['company_id'] ?? $data['companyId'] ?? '')) ?: $defaultCompanyId;
                $rowPayload = [
                    'role' => $role,
                    'companyId' => $rowCompanyId,
                    'brands' => $brandIds,
                    'branches' => $branchIds,
                    'restaurants' => $restaurantIds,
                    'supplierId' => $supplierId,
                    'scope' => $rowScope,
                ];
                $rowCompanyId = $this->resolveAssignedCompanyId($rowPayload);

                if (in_array($role, ['head', 'accountant', 'branch', 'procurement', 'brand-owner'], true) && ! $rowCompanyId) {
                    $errors[] = ['row' => $line, 'field' => 'companyId', 'message' => 'companyId is required for tenant-bound role'];

                    continue;
                }
                if ($rowCompanyId !== null && ! AsabCompany::whereKey($rowCompanyId)->exists()) {
                    $errors[] = ['row' => $line, 'field' => 'companyId', 'message' => 'target company does not exist'];

                    continue;
                }
                if ($role === 'accountant') {
                    if ($brandIds === []) {
                        $errors[] = ['row' => $line, 'field' => 'brand_ids', 'message' => 'accountant row requires brand_ids'];

                        continue;
                    }
                    if ($restaurantIds !== []) {
                        $errors[] = ['row' => $line, 'field' => 'restaurant_ids', 'message' => 'accountant row must not specify restaurant_ids'];

                        continue;
                    }
                    if ($rowScope !== null) {
                        $errors[] = ['row' => $line, 'field' => 'scope', 'message' => "accountant scope is fixed to 'brand' and cannot be overridden"];

                        continue;
                    }
                }
                if ($brandIds !== []) {
                    $validBrandsCount = AsabBrand::withoutGlobalScope('tenant')
                        ->whereIn('id', $brandIds)
                        ->when($rowCompanyId !== null, fn ($q) => $q->where('company_id', $rowCompanyId))
                        ->count();
                    if ($validBrandsCount !== count(array_unique($brandIds))) {
                        $errors[] = ['row' => $line, 'field' => 'brand_ids', 'message' => 'one or more brand_ids invalid or belong to another company'];

                        continue;
                    }
                }
                if ($restaurantIds !== []) {
                    $validRestaurantsCount = AsabRestaurant::withoutGlobalScope('tenant')
                        ->whereIn('id', $restaurantIds)
                        ->when($rowCompanyId !== null, fn ($q) => $q->where('company_id', $rowCompanyId))
                        ->count();
                    if ($validRestaurantsCount !== count(array_unique($restaurantIds))) {
                        $errors[] = ['row' => $line, 'field' => 'restaurant_ids', 'message' => 'one or more restaurant_ids invalid or belong to another company'];

                        continue;
                    }
                }
                if ($role === 'branch' && count($branchIds) !== 1) {
                    $errors[] = ['row' => $line, 'field' => 'branch_ids', 'message' => 'branch row requires exactly one branch_id'];

                    continue;
                }
                if ($branchIds !== [] && $rowCompanyId !== null) {
                    $validBranchesCount = Branch::whereIn('id', $branchIds)->where('asab_company_id', $rowCompanyId)->count();
                    if ($validBranchesCount !== count(array_unique($branchIds))) {
                        $errors[] = ['row' => $line, 'field' => 'branch_ids', 'message' => 'branch_ids invalid or belong to another company'];

                        continue;
                    }
                }
                if ($role === 'supplier' && $supplierId !== null) {
                    $supplierValid = \Modules\Admin\Models\AsabSupplier::withoutGlobalScope('tenant')
                        ->whereKey($supplierId)
                        ->when($rowCompanyId !== null, fn ($q) => $q->where('company_id', $rowCompanyId))
                        ->exists();
                    if (! $supplierValid) {
                        $errors[] = ['row' => $line, 'field' => 'supplier_id', 'message' => 'supplier_id invalid or belongs to another company'];

                        continue;
                    }
                }

                $prepared[] = [
                    'email' => $email,
                    'name' => $name,
                    'phone' => trim((string) ($data['phone'] ?? $data['الجوال'] ?? '')) ?: null,
                    'role' => $role,
                    'status' => $rowStatus,
                    'scope' => $rowScope,
                    'companyId' => $rowCompanyId,
                    'brands' => $brandIds,
                    'branches' => $branchIds,
                    'restaurants' => $restaurantIds,
                    'supplierId' => $supplierId,
                ];
            }

            if ($errors !== []) {
                throw new AsabException(
                    'VALIDATION_ERROR',
                    'Import aborted atomically because one or more CSV rows failed validation.',
                    'تم إيقاف الاستيراد بالكامل لوجود أخطاء في صفوف الملف.',
                    422,
                    ['errors' => $errors, 'imported' => 0, 'skipped' => 0],
                );
            }

            $pendingEmails = DB::transaction(function () use ($prepared) {
                $out = [];
                foreach ($prepared as $item) {
                    $temporaryPassword = TemporaryPassword::generate();
                    $user = AsabUser::create([
                        'company_id' => $item['companyId'],
                        'name' => $item['name'],
                        'email' => $item['email'],
                        'phone' => $item['phone'],
                        'password' => Hash::make($temporaryPassword),
                        'must_change_password' => true,
                        'avatar' => mb_substr($item['name'], 0, 1),
                        'status' => $item['status'],
                        'default_page' => $this->defaultPage($item['role']),
                    ]);

                    AsabUserRole::create(array_merge([
                        'user_id' => $user->id,
                        'role_key' => $item['role'],
                        'module_keys' => [],
                    ], $this->assignmentAttributes($item['role'], $item)));

                    if ($user->company_id !== null) {
                        CompanyUser::firstOrCreate(
                            ['company_id' => $user->company_id, 'user_id' => $user->id],
                            ['role_key' => $item['role'], 'status' => $item['status']]
                        );
                    }

                    if ($item['role'] !== 'supplier' || $item['supplierId'] !== null || $item['companyId'] === null) {
                        $this->provisioners->for($item['role'])?->provision($user, $item, $temporaryPassword);
                    }

                    $out[] = ['user' => $user, 'password' => $temporaryPassword];
                }

                return $out;
            });

            $emailFailed = 0;
            if ($sendLoginEmail) {
                foreach ($pendingEmails as $entry) {
                    if (! $this->emailTemporaryPassword($entry['user'], $entry['password'])) {
                        $emailFailed++;
                    }
                }
            }

            return $this->ok([
                'imported' => count($pendingEmails),
                'skipped' => $skipped,
                'emailFailed' => $emailFailed,
                'errors' => [],
            ]);
        });
    }

    public function activate(string $id): JsonResponse
    {
        return $this->setStatus($id, 'active');
    }

    public function deactivate(string $id): JsonResponse
    {
        return $this->setStatus($id, 'inactive');
    }

    private function setStatus(string $id, string $status): JsonResponse
    {
        return $this->run(function () use ($id, $status) {
            $user = AsabUser::findOrFail($id);

            DB::transaction(function () use ($user, $status) {
                if ($status === 'inactive' && $user->company_id !== null) {
                    AsabCompany::whereKey($user->company_id)->lockForUpdate()->first();
                    $this->assertNotLastCompanyAdmin($user);
                }

                $lockedUser = AsabUser::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $lockedUser->update(['status' => $status]);

                // Deactivating has to reach the mobile login too. Reactivating
                // deliberately does NOT: the legacy row may have been disabled
                // for its own reasons, which this flag does not know about.
                if ($status === 'inactive') {
                    $this->auth->invalidateAllSessionsAndTokens($lockedUser);
                    $this->credentials->disableOnMobile($lockedUser, allowOpenHandoverTokenRevoke: true);
                }
            });

            return $this->ok($this->present($user->fresh(['roleAssignments', 'reportsTo:id,name'])));
        });
    }

    private function assertNotLastCompanyAdmin(AsabUser $user): void
    {
        if ($user->company_id === null) {
            return;
        }

        $cu = CompanyUser::where('company_id', $user->company_id)
            ->where('user_id', $user->id)
            ->where('role_key', 'company-admin')
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        if (! $cu) {
            return;
        }

        $hasOtherActiveAdmin = CompanyUser::where('company_id', $user->company_id)
            ->where('role_key', 'company-admin')
            ->where('status', 'active')
            ->where('id', '!=', $cu->id)
            ->exists();

        if (! $hasOtherActiveAdmin) {
            throw new AsabException('LAST_ACTIVE_ADMIN', 'Cannot disable the last admin', 'لا يمكن إيقاف آخر أدمن نشط', 409);
        }
    }

    /**
     * Role-forced assignment scope (client meeting): a branch manager runs
     * exactly ONE branch (scope=branch); an accountant is assigned at BRAND
     * level (scope=brand). Other roles keep the payload as-is (admin/head
     * default scope 'all').
     *
     * The zeroed arrays below stay as defence even though the callers now 422
     * on a non-empty accountant `restaurants`: the tenant resolver ORs every
     * non-empty id array regardless of the scope string, so a stale array left
     * behind would silently widen access.
     */
    /**
     * The company an accountant belongs to: whatever the caller sent, else the
     * company of the brands they were just assigned.
     *
     * Also the zero-trust check that was missing: `brands` was never compared to
     * `companyId`, so a wizard could attach one company's accountant to another
     * company's brand — an explicit `companyId` that contradicts the brands is
     * still refused.
     *
     * Brands spanning companies are NOT refused any more. Admin "Add Brand"
     * gives every brand a company of its own, so «two brands» and «two
     * companies» are the same statement, and the 422 made a two-brand
     * accountant impossible to create. The column keeps the FIRST brand's
     * company as the primary tenant; the rest are resolved per request into
     * TenantContext::$companyIds, so the whole scope is readable.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveAssignedCompanyId(array $data): ?string
    {
        $sent = $data['companyId'] ?? null;

        if (($data['role'] ?? null) !== 'accountant' || empty($data['brands'])) {
            return $sent;
        }

        $brandCompanies = AsabBrand::withoutGlobalScope('tenant')
            ->whereIn('id', $data['brands'])
            ->pluck('company_id', 'id');

        // Ordered by the payload, so "the primary tenant is the first brand's
        // company" is what the admin actually picked first, not row order.
        $companyIds = collect($data['brands'])
            ->map(fn ($brandId) => $brandCompanies[$brandId] ?? null)
            ->filter()->unique()->values();

        $resolved = $companyIds->first();

        // A sent companyId that matches ANY of the brands' companies is honoured
        // as the primary tenant; one that matches none is the admin naming a
        // company the brands do not belong to.
        if ($sent !== null && $companyIds->isNotEmpty() && $companyIds->contains($sent)) {
            return $sent;
        }

        if ($sent !== null && $resolved !== null && $sent !== $resolved) {
            throw new AsabException(
                'BRAND_NOT_IN_COMPANY',
                'The selected brands do not belong to this company.',
                'العلامات المختارة لا تتبع الشركة المحددة.',
                422,
                ['brands' => ['العلامات المختارة لا تتبع الشركة المحددة']],
            );
        }

        return $sent ?? $resolved;
    }

    private function assignmentAttributes(string $role, array $data): array
    {
        return match ($role) {
            'branch' => [
                'scope' => 'branch',
                'brand_ids' => [],
                'restaurant_ids' => [],
                'branch_ids' => $data['branches'],
            ],
            'accountant' => [
                'scope' => 'brand',
                'brand_ids' => $data['brands'],
                'restaurant_ids' => [],
                'branch_ids' => [],
            ],
            // A platform admin owns everything; there is nothing to assign. The
            // tenant resolver ORs any non-empty id array regardless of the scope
            // string, so an array left over from the wizard would NARROW an
            // account that is supposed to be unrestricted.
            'admin' => isset($data['scope']) && $data['scope'] !== 'all' ? [
                'scope' => $data['scope'],
                'brand_ids' => $data['brands'] ?? [],
                'restaurant_ids' => $data['restaurants'] ?? [],
                'branch_ids' => $data['branches'] ?? [],
            ] : [
                'scope' => 'all',
                'brand_ids' => [],
                'restaurant_ids' => [],
                'branch_ids' => [],
            ],
            default => [
                'scope' => $data['scope'] ?? 'all',
                'brand_ids' => $data['brands'] ?? [],
                'restaurant_ids' => $data['restaurants'] ?? [],
                'branch_ids' => $data['branches'] ?? [],
            ],
        };
    }

    /** Same per-role rules for partial (PATCH) assignment edits. */
    private function assignmentUpdates(?string $roleKey, array $data): array
    {
        $updates = [];
        if (array_key_exists('modules', $data)) {
            $updates['module_keys'] = $data['modules'];
        }

        // The tenant resolver ORs every non-empty id array regardless of the
        // scope string, so the forced arms must ZERO the foreign arrays too.
        if ($roleKey === 'branch') {
            if (array_key_exists('branches', $data)) {
                $updates['branch_ids'] = $data['branches'];
                $updates['brand_ids'] = [];
                $updates['restaurant_ids'] = [];
                $updates['scope'] = 'branch';
            }
        } elseif ($roleKey === 'accountant') {
            // Accountants are brand-level: branch/restaurant arrays are ignored.
            if (array_key_exists('brands', $data)) {
                $updates['brand_ids'] = $data['brands'];
                $updates['restaurant_ids'] = [];
                $updates['branch_ids'] = [];
                $updates['scope'] = 'brand';
            }
        } else {
            foreach (['brands' => 'brand_ids', 'restaurants' => 'restaurant_ids', 'branches' => 'branch_ids'] as $key => $column) {
                if (array_key_exists($key, $data)) {
                    $updates[$column] = $data[$key];
                }
            }
            if (array_key_exists('scope', $data)) {
                $updates['scope'] = $data['scope'];
            }
        }

        return $updates;
    }

    private function defaultPage(string $role): string
    {
        return [
            'admin' => 'admin-overview', 'head' => 'head-dashboard', 'accountant' => 'acc-dashboard',
            'branch' => 'branch-overview', 'procurement' => 'proc-overview', 'supplier' => 'sup-overview',
            'brand-owner' => 'brand-owner-dashboard',
        ][$role] ?? 'admin-overview';
    }

    /**
     * id => name lookup maps for every brand/restaurant/branch referenced by the
     * given users' assignments, in three queries total (no per-row lookups).
     *
     * @param  iterable<AsabUser>  $users
     * @return array{brand:array<string,string>,restaurant:array<string,string>,branch:array<string,string>}
     */
    private function nameMaps(iterable $users): array
    {
        $brandIds = $restaurantIds = $branchIds = $accountantIds = [];
        foreach ($users as $u) {
            if (! $assignment = $u->roleAssignments->first()) {
                continue;
            }
            $brandIds = array_merge($brandIds, $assignment->brand_ids ?? []);
            $restaurantIds = array_merge($restaurantIds, $assignment->restaurant_ids ?? []);
            $branchIds = array_merge($branchIds, $assignment->branch_ids ?? []);
            if ($assignment->role_key === 'accountant') {
                $accountantIds[] = $u->id;
                // The brands reached through an assigned RESTAURANT need a name
                // too — they are what the row now renders.
                $brandIds = array_merge($brandIds, $this->scope->brandIdsForAssignment($assignment));
            }
        }

        return [
            'brand' => AsabBrand::whereIn('id', array_values(array_unique($brandIds)))->pluck('name', 'id')->all(),
            'restaurant' => AsabRestaurant::whereIn('id', array_values(array_unique($restaurantIds)))->pluck('name', 'id')->all(),
            'branch' => Branch::whereIn('id', array_values(array_unique($branchIds)))->pluck('name', 'id')->all(),
            // Per-(accountant, restaurant) module cells for the whole page in one
            // query, so the module pill is real rather than the flat list.
            'accountantCells' => $this->modules->grantsFor($accountantIds),
        ];
    }

    /**
     * Zip an id array against a name map into [{id, name}] for display.
     *
     * @param  array<int,string>  $ids
     * @param  array<string,string>  $names
     * @return array<int,array{id:string,name:string|null}>
     */
    private function named(array $ids, array $names): array
    {
        return array_map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? null], array_values($ids));
    }

    /**
     * Brand-derived restaurant coverage + granted modules for an accountant.
     *
     * @param  array{restaurant:array<string,string>,accountantCells:array<string,array<string,string[]>>}  $maps
     * @return array{0:string[],1:array<int,array{id:string,name:string|null}>,2:string[]}
     */
    private function accountantCoverage(AsabUser $u, AsabUserRole $assignment, array $maps): array
    {
        $covered = $this->scope->restaurantsForAssignment($assignment);
        $effective = $this->modules->effectiveCells($assignment, $covered, $maps['accountantCells'][$u->id] ?? []);

        return [
            $covered->pluck('id')->all(),
            $covered->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values()->all(),
            $this->modules->grantedUnion($effective),
        ];
    }

    /**
     * Brands to DISPLAY for a user: an accountant's assigned brands plus the
     * brands their assigned restaurants belong to (the row showed the old brand
     * only, so a restaurant assigned from another brand looked unattached).
     * Every other role displays exactly what is stored.
     *
     * @return string[]
     */
    private function displayBrandIds(?string $roleKey, ?AsabUserRole $assignment): array
    {
        if ($roleKey === 'accountant') {
            return $this->scope->brandIdsForAssignment($assignment);
        }

        return $assignment->brand_ids ?? [];
    }

    private function present(AsabUser $u, ?array $maps = null): array
    {
        $assignment = $u->roleAssignments->first();
        $roleKey = $assignment->role_key ?? null;
        // Single-row callers (store/update/status) pass no maps — resolve for
        // just this user; the index passes one shared map for the whole page.
        $maps ??= $this->nameMaps([$u]);

        // An accountant is BRAND-level, so `restaurant_ids` is always empty by
        // design — displaying it is what made the users screen say
        // «0 مطعم · 0 صلاحية» for an accountant who does cover restaurants.
        // `restaurants` keeps its contract (the ids that are STORED, which the
        // assignment endpoints round-trip); the display/count fields carry the
        // coverage the distribution screen resolves, through the brands.
        [$coveredIds, $restaurantsNamed, $moduleKeys] = $roleKey === 'accountant'
            ? $this->accountantCoverage($u, $assignment, $maps)
            : [
                $assignment->restaurant_ids ?? [],
                $this->named($assignment->restaurant_ids ?? [], $maps['restaurant']),
                $assignment->module_keys ?? [],
            ];

        $displayBrandIds = $this->displayBrandIds($roleKey, $assignment);

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'role' => $roleKey ? (self::ROLE_LABELS[$roleKey] ?? $roleKey) : null,
            'roleKey' => $roleKey,
            'brands' => $assignment->brand_ids ?? [],
            'restaurants' => $assignment->restaurant_ids ?? [],
            'branches' => $assignment->branch_ids ?? [],
            // Same ids resolved to {id, name} so the users list renders names,
            // not raw uuids (client meeting: "return the brand name, not the ID").
            // For an accountant these are the BRAND-DERIVED restaurants (the
            // stored array is empty by design) — render these, count these.
            // `brandsNamed` follows the same rule: it carries the brands the
            // accountant EFFECTIVELY covers, so a restaurant assigned from
            // another brand brings its brand onto the row (2026-08-11).
            'brandsNamed' => $this->named($displayBrandIds, $maps['brand']),
            // Ids of the same effective set, for a client that needs ids.
            'coveredBrands' => $displayBrandIds,
            'brandCount' => count($displayBrandIds),
            'restaurantsNamed' => $restaurantsNamed,
            'branchesNamed' => $this->named($assignment->branch_ids ?? [], $maps['branch']),
            // Coverage ids, for a client that needs the ids rather than labels.
            'coveredRestaurants' => $coveredIds,
            'modules' => $moduleKeys,
            // The list's assignment pills count these instead of re-deriving.
            'restaurantCount' => count($coveredIds),
            'moduleCount' => count($moduleKeys),
            'scope' => $assignment->scope ?? 'all',
            // {id, name} rather than the bare uuid: every consumer of this field
            // renders the head's name, and the uuid alone forced a second lookup.
            'reportsTo' => $u->reportsTo ? ['id' => $u->reportsTo->id, 'name' => $u->reportsTo->name] : null,
            'status' => $u->trashed() ? 'archived' : $u->status,
            'lastLoginAt' => optional($u->last_login_at)->toIso8601String(),
            'createdAt' => optional($u->created_at)->toIso8601String(),
        ];
    }
}
