<?php

namespace Modules\Admin\Http\Controllers\Company;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ManagerBranchSyncService;
use Modules\Admin\Services\NotificationService;
use Modules\Admin\Services\PlanLimitService;
use Modules\Admin\Services\RealtimeBroadcaster;

/**
 * Brands / restaurants / branches management (COMPANY_DASHBOARD_API_SPEC.md §5.1.4).
 * Branches reuse the legacy Modules\Branch table via additive asab_* columns.
 */
class OrgController extends AsabController
{
    public function __construct(
        private readonly PlanLimitService $limits,
        private readonly NotificationService $notifications,
        private readonly RealtimeBroadcaster $rt,
        private readonly ManagerBranchSyncService $managerSync,
        private readonly \Modules\Admin\Services\RawMaterialBranchSyncService $rawMaterials,
    ) {}

    public function tree(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $companyId = $request->user()->company_id;
            [$salesByBranch, $branchesByRestaurant] = $this->branchAggregates($companyId);

            $brands = AsabBrand::where('company_id', $companyId)->with('restaurants')->get();
            $branchCount = 0;
            $restaurantCount = 0;
            $data = $brands->map(function (AsabBrand $b) use (&$branchCount, &$restaurantCount, $branchesByRestaurant, $salesByBranch) {
                $brandSales = 0;
                $brandTarget = 0;
                $brandBranches = 0;
                $restaurants = $b->restaurants->map(function (AsabRestaurant $r) use (&$brandSales, &$brandTarget, &$brandBranches, $branchesByRestaurant, $salesByBranch) {
                    $branches = collect($branchesByRestaurant[$r->id] ?? [])->map(function ($br) use (&$brandSales, &$brandTarget, &$brandBranches, $salesByBranch) {
                        $brandBranches++;
                        $sales = (int) ($salesByBranch[$br->id]['sales'] ?? 0);
                        $target = (int) ($br->asab_monthly_target ?? 0);
                        $brandSales += $sales;
                        $brandTarget += $target;

                        return [
                            'id' => $br->id, 'name' => $br->name, 'city' => $br->location,
                            'managerUserId' => $br->asab_manager_user_id, 'managerName' => $br->manager,
                            'salesMonthHalalas' => $sales, 'expensesMonthHalalas' => (int) ($salesByBranch[$br->id]['expenses'] ?? 0),
                            'targetHalalas' => $target, 'pctOfTarget' => $target > 0 ? (int) round($sales / $target * 100) : 0,
                            'status' => $br->status ?? 'active',
                            // CMP-4 badge: pending_review branches render distinctly until approved.
                            'reviewStatus' => $br->asab_review_status ?? 'approved',
                        ];
                    })->all();

                    return ['id' => $r->id, 'name' => $r->name, 'branches' => $branches];
                })->all();
                $restaurantCount += count($restaurants);
                $branchCount += $brandBranches;

                return [
                    'id' => $b->id, 'name' => $b->name, 'abbr' => $b->abbr, 'color' => $b->color,
                    'restaurants' => $restaurants, 'totalBranches' => $brandBranches,
                    'totalSalesHalalas' => $brandSales, 'totalTargetHalalas' => $brandTarget,
                    'pctOfTarget' => $brandTarget > 0 ? (int) round($brandSales / $brandTarget * 100) : 0,
                ];
            })->all();

            return $this->listResponse($data, [
                'brandCount' => $brands->count(), 'restaurantCount' => $restaurantCount, 'branchCount' => $branchCount,
                'maxBranches' => $this->limits->planFor($companyId)?->max_branches,
            ]);
        });
    }

    public function storeBrand(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            throw new AsabException('FORBIDDEN', 'Only Platform Admin is allowed to create brands', 'إنشاء العلامات التجارية مقتصر على مدير المنصة فقط', 403);
        });
    }

    public function updateBrand(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $brand = AsabBrand::where('company_id', $request->user()->company_id)->findOrFail($id);
            $data = $request->validate(['name' => 'sometimes|string|max:200', 'abbr' => 'sometimes|string|max:4', 'color' => 'sometimes|string|max:16', 'status' => 'sometimes|in:active,inactive']);
            $brand->update($data);

            return $this->ok(['id' => $brand->id, 'name' => $brand->name, 'abbr' => $brand->abbr, 'color' => $brand->color, 'status' => $brand->status]);
        });
    }

    public function destroyBrand(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $brand = AsabBrand::where('company_id', $request->user()->company_id)->withCount('restaurants')->findOrFail($id);
            if ($brand->restaurants_count > 0) {
                throw new AsabException('BRAND_HAS_DEPENDENTS', 'Brand has restaurants/branches', 'العلامة تحتوي على مطاعم/فروع', 409);
            }
            $brand->delete();

            return $this->noContent();
        });
    }

    public function storeRestaurant(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            throw new AsabException('FORBIDDEN', 'Only Platform Admin is allowed to create restaurants', 'إنشاء المطاعم مقتصر على مدير المنصة فقط', 403);
        });
    }

    public function updateRestaurant(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $r = AsabRestaurant::where('company_id', $request->user()->company_id)->findOrFail($id);
            $data = $request->validate(['name' => 'sometimes|string|max:200', 'city' => 'sometimes|string|max:80', 'status' => 'sometimes|in:active,inactive']);
            $r->update($data);

            return $this->ok(['id' => $r->id, 'name' => $r->name, 'city' => $r->city, 'status' => $r->status]);
        });
    }

    public function destroyRestaurant(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $r = AsabRestaurant::where('company_id', $request->user()->company_id)->findOrFail($id);
            if ($this->branchQuery($request->user()->company_id)->where('asab_restaurant_id', $r->id)->exists()) {
                throw new AsabException('RESTAURANT_HAS_BRANCHES', 'Restaurant has branches', 'المطعم يحتوي على فروع', 409);
            }
            $r->delete();

            return $this->noContent();
        });
    }

    public function storeBranch(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $companyId = $request->user()->company_id;
            $data = $request->validate([
                'restaurantId' => 'required|string', 'name' => 'required|string|max:200', 'city' => 'required|string|max:80',
                'managerUserId' => 'sometimes|nullable|string', 'managerName' => 'sometimes|nullable|string|max:200',
                'address' => 'sometimes|nullable|string', 'phone' => 'sometimes|nullable|string|max:32', 'targetHalalas' => 'sometimes|integer',
            ]);
            $restaurant = AsabRestaurant::where('company_id', $companyId)->findOrFail($data['restaurantId']);
            if (! empty($data['managerUserId'])) {
                $this->assertEligibleBranchManager($companyId, $data['managerUserId']);
            }
            // Pending branches still consume a quota slot (prevents spamming requests).
            // CMP-4: a tenant-created branch is inactive + pending_review until a
            // platform admin approves it («سيظهر بعد مراجعة الإدارة»).
            // Do NOT sync/move the manager before System Admin approves the branch.
            $branch = DB::transaction(function () use ($data, $companyId, $restaurant) {
                $this->limits->lockCompanyForQuota($companyId);
                $this->limits->assertCanAdd($companyId, 'branches');

                return \Modules\Branch\Models\Branch::create([
                    'name' => $data['name'], 'location' => $data['address'] ?? $data['city'],
                    'manager' => $data['managerName'] ?? null, 'status' => 'inactive', 'is_active' => false,
                    'asab_review_status' => 'pending_review',
                    'asab_company_id' => $companyId, 'asab_brand_id' => $restaurant->brand_id, 'asab_restaurant_id' => $restaurant->id,
                    'asab_manager_user_id' => $data['managerUserId'] ?? null,
                    'asab_monthly_target' => $data['targetHalalas'] ?? null,
                ]);
            });

            // The brand's raw materials were seeded onto the branches that
            // existed when the catalog was uploaded — a new branch needs its own
            // copy or its purchasing picker opens empty (2026-08-05).
            $this->rawMaterials->syncBranchQuietly($branch);
            app(\Modules\Admin\Services\ShiftScheduleBridgeService::class)->seedBranchQuietly($branch);

            // Notify platform admins that a request awaits review.
            foreach (AsabUserRole::where('role_key', 'admin')->pluck('user_id') as $adminId) {
                $this->notifications->push($adminId, 'branch.review_requested', 'طلب فرع جديد بانتظار المراجعة', $branch->name, null, ['type' => 'branch', 'id' => $branch->id]);
            }
            $this->rt->branchChanged($companyId, 'created', $branch->id, $branch->name);

            return $this->created([
                'id' => $branch->id, 'name' => $branch->name, 'city' => $branch->city,
                'status' => 'pending_review', 'reviewStatus' => 'pending_review',
                'messageAr' => 'سيظهر بعد مراجعة الإدارة',
            ]);
        });
    }

    public function updateBranch(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $branch = $this->branchQuery($request->user()->company_id)->findOrFail($id);
            $data = $request->validate([
                'name' => 'sometimes|string|max:200', 'manager' => 'sometimes|nullable|string|max:200',
                'status' => 'sometimes|in:active,inactive', 'address' => 'sometimes|nullable|string', 'city' => 'sometimes|nullable|string|max:80',
                'targetHalalas' => 'sometimes|integer|min:0',
            ]);
            if (($data['status'] ?? null) === 'active' && ($branch->asab_review_status ?? 'approved') !== 'approved') {
                throw new AsabException(
                    'BRANCH_NOT_APPROVED',
                    'Pending or rejected branch cannot be activated before System Admin approval',
                    'لا يمكن تفعيل فرع قيد المراجعة أو مرفوض قبل اعتماد إدارة المنصة',
                    409,
                );
            }
            $attrs = array_filter([
                'name' => $data['name'] ?? null, 'manager' => $data['manager'] ?? null,
                'status' => $data['status'] ?? null,
                'is_active' => isset($data['status']) ? ($data['status'] === 'active') : null,
                'location' => $data['address'] ?? $data['city'] ?? null,
                'asab_monthly_target' => $data['targetHalalas'] ?? null,
            ], fn ($v) => $v !== null);
            $branch->update($attrs);
            $this->rt->branchChanged($request->user()->company_id, 'updated', $branch->id, $branch->name);

            return $this->ok(['id' => $branch->id, 'name' => $branch->name, 'status' => $branch->status]);
        });
    }

    public function destroyBranch(Request $request, string $id, \Modules\Admin\Services\HierarchyIntegrityService $hierarchy): JsonResponse
    {
        return $this->run(function () use ($request, $id, $hierarchy) {
            $branch = $this->branchQuery($request->user()->company_id)->findOrFail($id);
            $open = Operation::where('company_id', $request->user()->company_id)->where('branch_id', $branch->id)
                ->whereIn('status', [Operation::STATUS_PENDING, Operation::STATUS_APPROVED])->exists();
            if ($open) {
                throw new AsabException('BRANCH_HAS_OPEN_OPERATIONS', 'Branch has open operations', 'يوجد عمليات مفتوحة للفرع', 409);
            }
            $hierarchy->assertBranchDeletable($branch->id);
            $branch->delete();

            return $this->noContent();
        });
    }

    public function transferManager(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $companyId = $request->user()->company_id;
            $branch = $this->branchQuery($companyId)->findOrFail($id);
            if (($branch->asab_review_status ?? 'approved') !== 'approved') {
                throw new AsabException(
                    'BRANCH_NOT_APPROVED',
                    'Cannot transfer manager to a pending or rejected branch',
                    'لا يمكن نقل مدير إلى فرع قيد المراجعة أو مرفوض',
                    409,
                );
            }
            $data = $request->validate(['newManagerUserId' => 'required|string', 'note' => 'sometimes|string|max:255']);

            // Zero-trust: the new manager must be an active branch-manager member of THIS company
            // identified by user_id (never membership id).
            [$member, $newManager] = $this->assertEligibleBranchManager($companyId, $data['newManagerUserId']);

            DB::transaction(function () use ($branch, $member, $data, $newManager) {
                $branch->update([
                    'asab_manager_user_id' => $data['newManagerUserId'],
                    'manager' => $newManager->name ?? $branch->manager,
                ]);
                // Move the member's home branch and their branch-role data scope so
                // ResolveTenant resolves the transferred branch for the new manager.
                $member->update(['branch_id' => $branch->id]);
                AsabUserRole::where('user_id', $data['newManagerUserId'])->where('role_key', 'branch')
                    ->update(['scope' => 'branch', 'branch_ids' => [$branch->id]]);
                // …and the MOBILE login, which is what the app actually scopes
                // by. Without it the transferred manager keeps opening their
                // previous branch's data (2026-08-03).
                $this->managerSync->sync($data['newManagerUserId'], $branch->id);
            });
            $this->rt->branchChanged($companyId, 'updated', $branch->id, $branch->name);

            return $this->ok(['id' => $branch->id, 'managerUserId' => $branch->asab_manager_user_id]);
        });
    }

    /** @return array{0: CompanyUser, 1: AsabUser} */
    private function assertEligibleBranchManager(string $companyId, string $userId): array
    {
        $member = CompanyUser::where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where('role_key', 'branch')
            ->first();
        $user = $member ? AsabUser::whereKey($userId)->where('status', 'active')->first() : null;
        $hasBranchRole = $user ? AsabUserRole::where('user_id', $userId)->where('role_key', 'branch')->exists() : false;

        if (! $member || ! $user || ! $hasBranchRole || ($user->company_id !== null && $user->company_id !== $companyId)) {
            throw new AsabException(
                'INVALID_ROLE_SCOPE',
                'Manager must be an active branch-manager member of this company',
                'المدير يجب أن يكون مدير فرع نشطاً في هذه الشركة',
                422,
            );
        }

        return [$member, $user];
    }

    private function branchQuery(string $companyId)
    {
        return \Modules\Branch\Models\Branch::where('asab_company_id', $companyId);
    }

    /** @return array{0: array, 1: array} [salesByBranch, branchesByRestaurant] */
    private function branchAggregates(string $companyId): array
    {
        $branches = $this->branchQuery($companyId)->get(['id', 'name', 'location', 'status', 'manager', 'asab_manager_user_id', 'asab_restaurant_id', 'asab_monthly_target', 'asab_review_status']);
        $byRestaurant = $branches->groupBy('asab_restaurant_id')->map(fn ($g) => $g->all())->all();

        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString().' 23:59:59';
        $sums = Operation::where('company_id', $companyId)->whereBetween('operation_date', [$from, $to])
            ->whereIn('module_key', ['sales', 'expenses'])
            ->selectRaw('branch_id, module_key, SUM(amount) as total')->groupBy('branch_id', 'module_key')->get();

        $salesByBranch = [];
        foreach ($sums as $row) {
            $salesByBranch[$row->branch_id][$row->module_key === 'sales' ? 'sales' : 'expenses'] = (int) $row->total;
        }

        return [$salesByBranch, $byRestaurant];
    }
}
