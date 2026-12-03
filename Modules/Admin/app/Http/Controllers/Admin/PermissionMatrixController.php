<?php

namespace Modules\Admin\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\PermissionMatrixEntry;
use Modules\Admin\Models\PermissionSnapshot;
use Modules\Admin\Services\AuditService;
use Modules\Admin\Services\RealtimeBroadcaster;
use Modules\Admin\Support\TenantContext;

class PermissionMatrixController extends AsabController
{
    /** Column order the frontend expects. */
    private const ROLES = ['accountant', 'head', 'branch', 'procurement', 'supplier', 'admin'];

    private const PERMISSIONS = ['view', 'submit', 'review', 'approve', 'final', 'none'];

    private const LEGEND = [
        'view' => ['labelAr' => 'عرض', 'labelEn' => 'View'],
        'submit' => ['labelAr' => 'رفع', 'labelEn' => 'Submit'],
        'review' => ['labelAr' => 'مراجعة', 'labelEn' => 'Review'],
        'approve' => ['labelAr' => 'اعتماد', 'labelEn' => 'Approve'],
        'final' => ['labelAr' => 'اعتماد نهائي', 'labelEn' => 'Final'],
        'none' => ['labelAr' => 'لا شيء', 'labelEn' => 'None'],
    ];

    public function index(): JsonResponse
    {
        return $this->run(fn () => $this->ok($this->buildMatrix()));
    }

    /** The full matrix payload (AdminPermissionsMatrix type). */
    private function buildMatrix(): array
    {
        $byModule = PermissionMatrixEntry::whereNull('company_id')->get()->groupBy('module');

        $matrix = $byModule->map(function ($rows, $module) {
            $map = $rows->keyBy('role_key');

            return [
                'module' => $module,
                'perms' => array_map(fn ($role) => $map[$role]->permission ?? 'none', self::ROLES),
            ];
        })->values()->all();

        return [
            'matrix' => $matrix,
            'roles' => self::ROLES,
            'legend' => self::LEGEND,
        ];
    }

    public function updateCell(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $this->requireGlobalAdmin($request);

            $data = $request->validate([
                'module' => 'required|string|max:64',
                'roleKey' => 'required|in:'.implode(',', self::ROLES),
                'permission' => 'required|in:'.implode(',', self::PERMISSIONS),
            ]);

            $entry = DB::transaction(function () use ($data, $request) {
                $existing = PermissionMatrixEntry::whereNull('company_id')
                    ->where('role_key', $data['roleKey'])
                    ->where('module', $data['module'])
                    ->lockForUpdate()
                    ->first();

                $changed = ($existing?->permission ?? 'none') !== $data['permission'] ? 1 : 0;

                $entry = PermissionMatrixEntry::updateOrCreate(
                    ['company_id' => null, 'role_key' => $data['roleKey'], 'module' => $data['module']],
                    ['permission' => $data['permission'], 'updated_by_id' => $request->user()->id],
                );

                $this->captureSnapshot(
                    $request->user(),
                    $changed,
                    'تعديل صلاحية '.$data['module'].' ('.$data['roleKey'].')',
                );

                return $entry;
            });

            return $this->ok([
                'module' => $entry->module,
                'roleKey' => $entry->role_key,
                'permission' => $entry->permission,
            ]);
        });
    }

    public function replace(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $this->requireGlobalAdmin($request);

            $data = $request->validate([
                'matrix' => 'required|array|min:1',
                'matrix.*.module' => 'required|string|max:64',
                'matrix.*.perms' => 'required|array|min:1|max:'.count(self::ROLES),
                'matrix.*.perms.*' => 'required|string|in:'.implode(',', self::PERMISSIONS),
            ]);

            DB::transaction(function () use ($data, $request) {
                $current = PermissionMatrixEntry::whereNull('company_id')->lockForUpdate()->get()
                    ->groupBy('module')->map(fn ($rows) => $rows->keyBy('role_key'));
                $changed = 0;

                foreach ($data['matrix'] as $row) {
                    $moduleChanged = false;
                    foreach (self::ROLES as $i => $roleKey) {
                        $perm = $row['perms'][$i] ?? 'none';
                        $before = $current[$row['module']][$roleKey]->permission ?? 'none';
                        if ($before !== $perm) {
                            $moduleChanged = true;
                        }
                        PermissionMatrixEntry::updateOrCreate(
                            ['company_id' => null, 'role_key' => $roleKey, 'module' => $row['module']],
                            ['permission' => $perm, 'updated_by_id' => $request->user()->id],
                        );
                    }
                    $changed += $moduleChanged ? 1 : 0;
                }

                $this->captureSnapshot($request->user(), $changed);
            });

            return $this->index();
        });
    }

    /** GET /admin/permissions/history — paginated save log (FE completion request §2.3). */
    public function history(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $this->requireGlobalAdmin($request);

            $perPage = min((int) $request->query('pageSize', 20), 100);
            $p = PermissionSnapshot::orderByDesc('created_at')
                ->paginate($perPage, ['*'], 'page', (int) $request->query('page', 1));

            return $this->paginated($p, array_map(fn (PermissionSnapshot $s) => [
                'id' => $s->id,
                'savedBy' => ['id' => $s->saved_by_id, 'name' => $s->saved_by_name],
                'savedAt' => optional($s->created_at)->toIso8601String(),
                'changesCount' => $s->changes_count,
                'summaryAr' => $s->summary_ar,
            ], $p->items()));
        });
    }

    /** GET /admin/permissions/history/{snapshotId} — full matrix at that point. */
    public function historyShow(Request $request, string $snapshotId): JsonResponse
    {
        return $this->run(function () use ($request, $snapshotId) {
            $this->requireGlobalAdmin($request);

            return $this->ok(PermissionSnapshot::findOrFail($snapshotId)->snapshot);
        });
    }

    /** POST /admin/permissions/history/{snapshotId}/restore — re-apply a snapshot. */
    public function restore(Request $request, AuditService $audit, RealtimeBroadcaster $rt, string $snapshotId): JsonResponse
    {
        return $this->run(function () use ($request, $audit, $rt, $snapshotId) {
            $this->requireGlobalAdmin($request);

            $snap = PermissionSnapshot::findOrFail($snapshotId);
            $rows = $snap->snapshot['matrix'] ?? [];
            $snapshotModules = array_values(array_filter(array_map(
                fn ($row) => is_array($row) ? ($row['module'] ?? null) : null,
                is_array($rows) ? $rows : [],
            )));

            DB::transaction(function () use ($rows, $snapshotModules, $request, $snap) {
                PermissionMatrixEntry::whereNull('company_id')->lockForUpdate()->get();

                if (empty($snapshotModules)) {
                    PermissionMatrixEntry::whereNull('company_id')->delete();
                } else {
                    PermissionMatrixEntry::whereNull('company_id')
                        ->whereNotIn('module', $snapshotModules)
                        ->delete();
                }

                foreach ($rows as $row) {
                    foreach (self::ROLES as $i => $roleKey) {
                        PermissionMatrixEntry::updateOrCreate(
                            ['company_id' => null, 'role_key' => $roleKey, 'module' => $row['module']],
                            ['permission' => $row['perms'][$i] ?? 'none', 'updated_by_id' => $request->user()->id],
                        );
                    }
                }

                $this->captureSnapshot($request->user(), $snap->changes_count, 'استعادة نسخة سابقة');
            });

            $audit->record(
                'permissions', $request->user(), 'permission_matrix', $snapshotId,
                'استعادة صلاحيات من نسخة سابقة', [], ['restoredFrom' => $snapshotId], $request,
            );
            $rt->permissionsMatrixUpdated($request->user()->company_id);

            return $this->index();
        });
    }

    /** Persist the current matrix as an immutable snapshot. */
    private function captureSnapshot(\Modules\Admin\Models\AsabUser $actor, int $changesCount, ?string $summaryAr = null): void
    {
        PermissionSnapshot::create([
            'company_id' => $actor->company_id,
            'saved_by_id' => $actor->id,
            'saved_by_name' => $actor->name,
            'snapshot' => $this->buildMatrix(),
            'changes_count' => $changesCount,
            'summary_ar' => $summaryAr ?? 'تم تعديل صلاحيات '.$changesCount.' وحدة',
            'created_at' => now(),
        ]);
    }

    public function clone(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $this->requireGlobalAdmin($request);

            $data = $request->validate([
                'fromRole' => 'required|in:'.implode(',', self::ROLES),
                'toRole' => 'required|in:'.implode(',', self::ROLES),
            ]);

            DB::transaction(function () use ($data, $request) {
                $source = PermissionMatrixEntry::whereNull('company_id')
                    ->where('role_key', $data['fromRole'])
                    ->lockForUpdate()
                    ->get();
                $targetBefore = PermissionMatrixEntry::whereNull('company_id')
                    ->where('role_key', $data['toRole'])
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('module');

                $changed = 0;
                foreach ($source as $entry) {
                    $before = $targetBefore[$entry->module]->permission ?? 'none';
                    if ($before !== $entry->permission) {
                        $changed++;
                    }
                    PermissionMatrixEntry::updateOrCreate(
                        ['company_id' => null, 'role_key' => $data['toRole'], 'module' => $entry->module],
                        ['permission' => $entry->permission, 'updated_by_id' => $request->user()->id],
                    );
                }

                $this->captureSnapshot(
                    $request->user(),
                    $changed,
                    'نسخ صلاحيات '.$data['fromRole'].' إلى '.$data['toRole'],
                );
            });

            return $this->index();
        });
    }

    private function requireGlobalAdmin(Request $request): void
    {
        $ctx = app(TenantContext::class);
        $user = $request->user();
        if (! $ctx->isGlobalAdmin() || $user?->company_id !== null) {
            throw new AsabException(
                'FORBIDDEN',
                'Global admin authority is required to manage the permission matrix',
                'يلزم صلاحية مدير النظام العام لإدارة مصفوفة الصلاحيات',
                403,
            );
        }
    }
}
