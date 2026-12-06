<?php

namespace Modules\Admin\Http\Controllers\Accountant;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Services\BrandBranchResolver;
use Modules\Admin\Services\EmployeeLedgerService;
use Modules\Admin\Support\EmployeeMovementCategory as Cat;
use Modules\Branch\Models\Branch;

/**
 * Accountant employee accounts + statements (SRS §7 ACC-7). Thin HTTP layer —
 * the ledger math lives in {@see EmployeeLedgerService}.
 */
class EmployeeController extends AsabController
{
    public function __construct(
        private readonly EmployeeLedgerService $ledger,
        private readonly BrandBranchResolver $brandBranches,
        private readonly \Modules\Admin\Services\ManagerRosterService $roster,
    ) {}

    /**
     * ACC-7.1 master list: signed balance + branch name per row, name search.
     * Filters: `brandId` (العلامة التجارية), `branchId` (الفرع), `empNumber`, `q`.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $perPage = min((int) $request->query('pageSize', 20), 100);
            $q = $this->scopeToAssignedBranches(Employee::query());
            /** @var array<string,string> employeeId → branchId, for rows admitted as a branch's manager */
            $managing = [];
            // Brand → branches resolves through the restaurant too; a brand whose
            // branches carry only `asab_restaurant_id` must not read as empty.
            $this->brandBranches->applyFilter($q, $request->query('brandId'));
            if ($branch = $request->query('branchId')) {
                // The branch's MANAGER belongs to the branch they run even when
                // their roster row still carries the branch they ran before the
                // transfer — `?branchId=X` used to answer without them
                // (2026-08-10). ManagerRosterService keeps the stored value in
                // step going forward; this covers rows written before it did.
                $managerIds = $this->roster->employeesManagingBranch($branch);
                $managing = array_fill_keys($managerIds, (string) $branch);
                $q->where(fn ($w) => $w->where('branch_id', $branch)
                    ->when($managerIds !== [], fn ($x) => $x->orWhereIn('id', $managerIds)));
            }
            $rawNum = $request->query('empNumber');
            if ($rawNum !== null && trim((string) $rawNum) !== '') {
                $num = trim((string) $rawNum);
                $q->where(function ($w) use ($num) {
                    $w->where('emp_number', $num);
                    if (preg_match('/^(?:EMP-?)?(\d+)$/i', $num, $m)) {
                        $digits = $m[1];
                        $padded = 'EMP-'.str_pad((string) (int) $digits, 4, '0', STR_PAD_LEFT);
                        $w->orWhere('emp_number', $padded)
                            ->orWhere('emp_number', (string) (int) $digits);
                    } else {
                        $w->orWhere('emp_number', 'like', '%'.$num.'%');
                    }
                });
            }
            $rawNeedle = $request->query('q');
            if ($rawNeedle !== null && trim((string) $rawNeedle) !== '') {
                $needle = trim((string) $rawNeedle);
                $q->where(function ($w) use ($needle) {
                    $w->where('name', 'like', '%'.$needle.'%');

                    if (preg_match('/^(?:EMP-?)?(\d+)$/i', $needle, $matches)) {
                        $digits = (int) $matches[1];
                        $w->orWhereIn('emp_number', array_unique([
                            $needle,
                            'EMP-'.str_pad((string) $digits, 4, '0', STR_PAD_LEFT),
                            (string) $digits,
                        ]));
                    } else {
                        $w->orWhere('emp_number', 'like', '%'.$needle.'%');
                    }
                });
            }
            $p = $q->orderBy('name')->paginate($perPage, ['*'], 'page', (int) $request->query('page', 1));

            $balances = $this->ledger->balancesFor(collect($p->items())->pluck('id'));
            // A manager's row is presented on the branch they currently manage,
            // so the `branchId` the row reports and the `branchId` the dropdown
            // filters by are the same value on both the filtered and the
            // unfiltered list.
            $managed = $this->roster->managedBranchByUser(collect($p->items())->pluck('asab_user_id'));
            $branchOf = fn ($e) => $managing[$e->id] ?? $managed[$e->asab_user_id] ?? $e->branch_id;
            $branchNames = $this->branchNames(collect($p->items())->map($branchOf));

            return $this->paginated($p, array_map(function ($e) use ($balances, $branchNames, $branchOf) {
                $balance = $balances[$e->id] ?? 0;
                $branchId = $branchOf($e);

                return [
                    'id' => $e->id, 'empNumber' => $e->emp_number, 'name' => $e->name, 'phone' => $e->phone,
                    'role' => $e->role, 'branchId' => $branchId, 'branchName' => $branchNames[$branchId] ?? null,
                    'monthlySalary' => $e->monthly_salary, 'status' => $e->status,
                    'balanceHalalas' => $balance, 'balanceCaption' => Cat::balanceCaption($balance),
                ];
            }, $p->items()));
        });
    }

    /** ACC-7.2 statement — month-bounded, per-row running balance, banner flag. */
    public function statement(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $employee = $this->scopeToAssignedBranches(Employee::query())->findOrFail($id);

            return $this->ok($this->ledger->statement(
                $employee,
                $request->query('month'),
                (int) $request->query('page', 1),
                (int) $request->query('pageSize', 50),
            ));
        });
    }

    /** ACC-7.4 add a manual movement (category-validated; system keys rejected). */
    public function addMovement(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $employee = $this->scopeToAssignedBranches(Employee::query())->findOrFail($id);
            $data = $request->validate([
                'movementType' => 'required|in:credit,debit',
                'amount' => 'required|integer|min:1',
                'category' => 'required|string|max:32',
                'description' => 'required|string|max:255',
                'date' => 'nullable|date',
            ]);
            $m = $this->ledger->addMovement($employee, $data, $request->user());

            return $this->created([
                'id' => $m->id, 'category' => $m->category, 'categoryLabelAr' => Cat::labelAr($m->category),
                'ref' => $m->ref, 'amountHalalas' => (int) $m->amount, 'movementType' => $m->movement_type,
            ]);
        });
    }

    /**
     * ACC-7.3 / STMT-02 / BE-09 «تسوية الرصيد» — creates a pending settlement request.
     * Standing balance is NOT credited until Head Accountant approval.
     */
    public function settleBalance(Request $request, ?string $id = null): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $empId = $id ?? $request->input('employeeId');
            if (! $empId) {
                throw new AsabException('VALIDATION_ERROR', 'Employee ID is required', 'معرف الموظف مطلوب', 422);
            }

            $employee = $this->scopeToAssignedBranches(Employee::query())->findOrFail($empId);

            $reason = $request->input('reason') ?? $request->input('justificationReason');
            if (! is_string($reason) || trim($reason) === '') {
                throw new AsabException('VALIDATION_ERROR', 'A valid non-empty reason is required', 'سبب التسوية إلزامي', 422, [
                    'reason' => ['Reason is required and cannot be empty'],
                ]);
            }

            $data = $request->validate([
                'amountHalalas' => 'sometimes|integer|min:1',
            ]);

            $rawKey = $request->header('Idempotency-Key') ?? $request->input('idempotencyKey');
            $idempotencyKey = (is_string($rawKey) && trim($rawKey) !== '') ? trim($rawKey) : null;

            if ($idempotencyKey !== null && strlen($idempotencyKey) > 64) {
                throw new AsabException('VALIDATION_ERROR', 'Idempotency key must not exceed 64 characters', 'مفتاح التكرار يجب ألا يتجاوز 64 حرفاً', 422, [
                    'idempotencyKey' => ['Maximum length is 64 characters'],
                ]);
            }

            $settlement = $this->ledger->settleBalance(
                $employee,
                $data['amountHalalas'] ?? null,
                $request->user(),
                $reason,
                $idempotencyKey
            );

            return $this->created($settlement);
        });
    }

    /**
     * BE-09 / STMT-02 Head Accountant approval: posts the opposing ledger movement and marks request approved.
     */
    public function approveSettlement(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $this->assertCanReviewSettlement($request->user());
            $companyIds = $this->tenantCompanyIdsFor($request->user());
            $branchIds = $this->assignedBranchIds();
            $settlement = \Modules\Admin\Models\EmployeeSettlementRequest::whereIn('company_id', $companyIds)->findOrFail($id);
            $this->scopeToAssignedBranches(Employee::query())->whereKey($settlement->employee_id)->firstOrFail();

            return $this->ok($this->ledger->approveSettlement($id, $request->user(), $companyIds, $branchIds));
        });
    }

    /**
     * BE-09 / STMT-02 Head Accountant rejection: marks request rejected without posting movement.
     */
    public function rejectSettlement(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $this->assertCanReviewSettlement($request->user());
            $companyIds = $this->tenantCompanyIdsFor($request->user());
            $branchIds = $this->assignedBranchIds();
            $settlement = \Modules\Admin\Models\EmployeeSettlementRequest::whereIn('company_id', $companyIds)->findOrFail($id);
            $this->scopeToAssignedBranches(Employee::query())->whereKey($settlement->employee_id)->firstOrFail();

            $data = $request->validate([
                'rejectionReason' => 'nullable|string|max:500',
                'reason' => 'nullable|string|max:500',
            ]);

            $reason = $data['rejectionReason'] ?? $data['reason'] ?? null;

            return $this->ok($this->ledger->rejectSettlement($id, $reason, $request->user(), $companyIds, $branchIds));
        });
    }

    private function assertCanReviewSettlement(AsabUser $user): void
    {
        $allowed = ['head_accountant', 'head'];
        $hasRole = $user->hasAnyAsabRole($allowed)
            || $user->roleAssignments()->whereIn('role_key', $allowed)->exists();

        if (! $hasRole) {
            throw new AsabException('FORBIDDEN', 'Only head accountant can review settlements', 'متاح فقط لرئيس الحسابات', 403);
        }
    }

    /** @param  \Illuminate\Support\Collection<int,?string>  $ids */
    private function branchNames($ids): array
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? [] : Branch::whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}
