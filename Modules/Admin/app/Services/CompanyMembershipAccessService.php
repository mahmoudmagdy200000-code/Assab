<?php

namespace Modules\Admin\Services;

use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;

/** Validates membership hierarchy and reconciles only grants owned by that membership. */
class CompanyMembershipAccessService
{
    /**
     * Validate a membership's brand/branch chain and return canonical IDs.
     * Call again at invite acceptance because hierarchy can change after invite.
     *
     * @return array{brandId: ?string, branchId: ?string}
     */
    public function resolveScope(string $companyId, string $roleKey, ?string $brandId, ?string $branchId): array
    {
        $brandId = $brandId !== null && $brandId !== '' ? $brandId : null;
        $branchId = $branchId !== null && $branchId !== '' ? $branchId : null;

        if ($brandId !== null) {
            $brand = AsabBrand::query()->whereKey($brandId)->where('company_id', $companyId)->first();
            if (! $brand || $brand->status !== 'active') {
                $this->invalidScope('brandId is not an active brand owned by this company');
            }
        }

        if ($branchId !== null) {
            $branch = Branch::query()->whereKey($branchId)->where('asab_company_id', $companyId)->first();
            if (! $branch || ! (bool) ($branch->is_active ?? true)) {
                $this->invalidScope('branchId is not an active branch owned by this company');
            }

            $parentBrandId = $branch->asab_brand_id ? (string) $branch->asab_brand_id : null;
            if ($parentBrandId !== null) {
                $parentBelongsToCompany = AsabBrand::query()
                    ->whereKey($parentBrandId)
                    ->where('company_id', $companyId)
                    ->where('status', 'active')
                    ->exists();
                if (! $parentBelongsToCompany || ($brandId !== null && $brandId !== $parentBrandId)) {
                    $this->invalidScope('branchId and brandId do not describe the same company hierarchy');
                }
                $brandId ??= $parentBrandId;
            } elseif ($brandId !== null) {
                $this->invalidScope('branchId is not attached to the selected brand');
            }
        }

        if ($roleKey === 'branch' && $branchId === null) {
            $this->invalidScope('branchId is required for the branch role');
        }
        if ($roleKey === 'accountant' && $brandId === null) {
            $this->invalidScope('brandId is required for the accountant role');
        }

        return ['brandId' => $brandId, 'branchId' => $branchId];
    }

    /**
     * Synchronize grants that are represented by the old and new membership
     * while leaving other scoped grant IDs and role assignments intact.
     * The caller must hold a transaction and lock the membership/user first.
     */
    public function syncRoleAssignment(
        CompanyUser $membership,
        string $newRoleKey,
        ?string $newBrandId,
        ?string $newBranchId,
    ): bool {
        $oldRoleKey = (string) $membership->role_key;
        $oldBrandId = $membership->brand_id ? (string) $membership->brand_id : null;
        $oldBranchId = $membership->branch_id ? (string) $membership->branch_id : null;
        $newBrandId = $newBrandId ?: null;
        $newBranchId = $newBranchId ?: null;

        if ($oldRoleKey === $newRoleKey && $oldBrandId === $newBrandId && $oldBranchId === $newBranchId) {
            return false;
        }

        $this->removeMembershipGrant($membership, $oldRoleKey, $oldBrandId, $oldBranchId);
        $this->addMembershipGrant($membership->user_id, $newRoleKey, [
            'brandId' => $newBrandId,
            'branchId' => $newBranchId,
        ]);

        $primaryAssignment = AsabUserRole::query()
            ->where('user_id', $membership->user_id)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->first();
        $requiredScope = $this->grantScope($newRoleKey, $newBrandId, $newBranchId);
        $primaryMatchesMembership = $primaryAssignment?->role_key === $newRoleKey
            && $primaryAssignment?->scope === $requiredScope;
        if ($primaryMatchesMembership && $requiredScope === 'brand' && $newBrandId !== null) {
            $primaryMatchesMembership = in_array(
                $newBrandId,
                array_map('strval', $primaryAssignment->brand_ids ?? []),
                true,
            );
        }
        if ($primaryMatchesMembership && $requiredScope === 'branch' && $newBranchId !== null) {
            $primaryMatchesMembership = in_array(
                $newBranchId,
                array_map('strval', $primaryAssignment->branch_ids ?? []),
                true,
            );
        }

        if (! $primaryMatchesMembership) {
            throw new AsabException(
                'ROLE_ASSIGNMENT_CONFLICT',
                'The primary role assignment does not match the requested membership role and scope; the membership was not changed.',
                'لا يطابق المنح الأساسي دور العضوية ونطاقها المطلوبين؛ لم يتم تغيير العضوية.',
                409,
            );
        }

        return true;
    }

    /** @param array{brandId: ?string, branchId: ?string} $scope */
    public function addMembershipGrant(string $userId, string $roleKey, array $scope): void
    {
        $brandId = $scope['brandId'];
        $branchId = $scope['branchId'];
        $grantScope = $this->grantScope($roleKey, $brandId, $branchId);
        $assignments = AsabUserRole::query()
            ->where('user_id', $userId)
            ->where('role_key', $roleKey)
            ->where('scope', $grantScope)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        if ($assignments->isEmpty()) {
            AsabUserRole::create([
                'user_id' => $userId,
                'role_key' => $roleKey,
                'scope' => $grantScope,
                'brand_ids' => $grantScope === 'brand' && $brandId !== null ? [$brandId] : [],
                'restaurant_ids' => [],
                'branch_ids' => $grantScope === 'branch' && $branchId !== null ? [$branchId] : [],
                'module_keys' => [],
            ]);

            return;
        }

        // A same-scope assignment is a union of approved resource grants.
        // Do not replace its other IDs or module grants on a membership edit.
        $assignment = $assignments->first();
        if ($grantScope === 'brand' && $brandId !== null) {
            $assignment->brand_ids = $this->withId($assignment->brand_ids ?? [], $brandId);
        }
        if ($grantScope === 'branch' && $branchId !== null) {
            $assignment->branch_ids = $this->withId($assignment->branch_ids ?? [], $branchId);
        }
        $assignment->save();
    }

    private function removeMembershipGrant(CompanyUser $membership, string $roleKey, ?string $brandId, ?string $branchId): void
    {
        $scope = $this->grantScope($roleKey, $brandId, $branchId);
        if ($scope === 'all') {
            // A global grant has no membership-level ownership key. Preserve it.
            return;
        }

        $resourceId = $scope === 'branch' ? $branchId : $brandId;
        if ($resourceId === null) {
            return;
        }

        $otherMembershipUsesScope = CompanyUser::query()
            ->where('company_id', $membership->company_id)
            ->where('user_id', $membership->user_id)
            ->where('role_key', $roleKey)
            ->where('status', 'active')
            ->where('id', '!=', $membership->id)
            ->where($scope === 'branch' ? 'branch_id' : 'brand_id', $resourceId)
            ->exists();
        if ($otherMembershipUsesScope) {
            return;
        }

        $assignments = AsabUserRole::query()
            ->where('user_id', $membership->user_id)
            ->where('role_key', $roleKey)
            ->where('scope', $scope)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $key = $scope === 'branch' ? 'branch_ids' : 'brand_ids';
        $matchingAssignments = $assignments->filter(static fn (AsabUserRole $row): bool => in_array(
            $resourceId,
            array_map('strval', $row->{$key} ?? []),
            true,
        ));
        if ($matchingAssignments->count() > 1) {
            throw new AsabException(
                'ROLE_ASSIGNMENT_CONFLICT',
                'Multiple independent role assignments contain the membership resource; the membership role was not changed.',
                'تتضمن منح مستقلة متعددة مورد العضوية نفسه؛ لم يتم تغيير دور العضوية.',
                409,
            );
        }
        $assignment = $matchingAssignments->first();
        if (! $assignment) {
            return;
        }

        // Duplicate same-role rows can represent independent grants of the same
        // resource. Reconcile one membership row only; never sweep every row.
        $ids = array_values(array_filter(
            $assignment->{$key} ?? [],
            static fn ($id): bool => (string) $id !== $resourceId,
        ));
        $assignment->{$key} = $ids;
        if ($ids === []
            && ($assignment->brand_ids ?? []) === []
            && ($assignment->restaurant_ids ?? []) === []
            && ($assignment->branch_ids ?? []) === []
            && ($assignment->module_keys ?? []) === []) {
            $assignment->delete();
        } else {
            $assignment->save();
        }
    }

    private function grantScope(string $roleKey, ?string $brandId, ?string $branchId): string
    {
        if ($roleKey === 'branch') {
            return 'branch';
        }
        if ($roleKey === 'accountant') {
            return 'brand';
        }

        return $branchId !== null ? 'branch' : ($brandId !== null ? 'brand' : 'all');
    }

    private function withId(array $ids, string $id): array
    {
        $ids = array_values(array_map('strval', $ids));
        if (! in_array($id, $ids, true)) {
            $ids[] = $id;
        }

        return $ids;
    }

    private function invalidScope(string $message): never
    {
        throw new AsabException('INVALID_ROLE_SCOPE', $message, 'نطاق العضوية غير صالح', 422);
    }
}
