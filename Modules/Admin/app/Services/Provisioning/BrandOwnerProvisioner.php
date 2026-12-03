<?php

namespace Modules\Admin\Services\Provisioning;

use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Services\IdentityMapService;
use Modules\BrandOwner\Models\BrandOwner as MobileBrandOwner;

/**
 * Gives a role=brand-owner dashboard user created directly via Admin\UserController@store
 * or CSV import the matching mobile brand_owners login + cross-world identity link.
 */
class BrandOwnerProvisioner implements LegacyProvisioner
{
    public function __construct(private readonly IdentityMapService $identity) {}

    public function roleKey(): string
    {
        return 'brand-owner';
    }

    public function provision(AsabUser $user, array $data, string $temporaryPassword): void
    {
        if ($user->company_id === null) {
            throw new AsabException(
                'COMPANY_REQUIRED',
                'A brand-owner account must belong to a company.',
                'يجب تحديد الشركة لحساب مالك العلامة.',
                422,
                ['companyId' => ['يجب تحديد الشركة لحساب مالك العلامة.']],
            );
        }

        $existingOwnerId = $this->identity->legacyIdFor($user->id, AsabIdentityMap::ENTITY_BRAND_OWNER);

        if ($existingOwnerId !== null) {
            $mobileOwner = MobileBrandOwner::withTrashed()->find($existingOwnerId);
            if ($mobileOwner && $this->identity->legacyClaimedByOther(AsabIdentityMap::ENTITY_BRAND_OWNER, $mobileOwner->id, $user->id)) {
                throw new AsabException(
                    'BRAND_OWNER_LOGIN_AMBIGUOUS',
                    'Another user already owns this brand-owner mobile login.',
                    'مستخدم آخر يملك بالفعل حساب الموبايل الخاص بمالك العلامة هذا.',
                    422,
                );
            }
        } else {
            // Do NOT claim an unlinked or conflicting legacy BrandOwner account by email alone.
            $conflictingMobile = MobileBrandOwner::withTrashed()->where('email', $user->email)->first();
            if ($conflictingMobile !== null) {
                throw new AsabException(
                    'BRAND_OWNER_LOGIN_AMBIGUOUS',
                    'An unlinked or conflicting legacy brand-owner account already uses this email.',
                    'يوجد حساب مالك علامة قديم غير مربوط أو متعارض يستخدم هذا البريد الإلكتروني بالفعل.',
                    422,
                );
            }
            $mobileOwner = null;
        }

        if ($mobileOwner) {
            if ($mobileOwner->trashed()) {
                $mobileOwner->restore();
            }
            $mobileOwner->forceFill([
                'name' => $user->name,
                'email' => $user->email,
                'password' => $temporaryPassword,
                'is_active' => $user->status === 'active',
                'is_first_login' => true,
                'status' => $user->status === 'active' ? 'active' : 'inactive',
            ])->save();
            $mobileOwner->tokens()->delete();
        } else {
            $mobileOwner = MobileBrandOwner::create([
                'name' => $user->name,
                'email' => $user->email,
                'password' => $temporaryPassword,
                'is_active' => $user->status === 'active',
                'is_first_login' => true,
                'status' => $user->status === 'active' ? 'active' : 'inactive',
            ]);
        }

        $this->identity->linkBrandOwner($user->id, $mobileOwner->id, $user->company_id, $user->email);
    }
}
