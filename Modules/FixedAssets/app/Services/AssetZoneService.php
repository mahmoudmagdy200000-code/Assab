<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Models\AssetZone;

class AssetZoneService
{
    /** Use inside the transaction that assigns or removes a zone. */
    public function lockActiveZone(string $branchId, string $zoneId): ?AssetZone
    {
        return AssetZone::query()->where('branch_id', $branchId)
            ->where('is_active', true)->whereKey($zoneId)->lockForUpdate()->first();
    }

    public function create(string $branchId, string $name): AssetZone
    {
        try {
            return DB::transaction(function () use ($branchId, $name) {
                Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();

                // The existing branch/name uniqueness also covers soft-deleted rows.
                $deleted = AssetZone::onlyTrashed()->where('branch_id', $branchId)
                    ->where('name', $name)->lockForUpdate()->first();

                if ($deleted) {
                    $deleted->fill(['name' => $name, 'is_active' => true]);
                    $deleted->restore();

                    return $deleted;
                }

                return AssetZone::create(['branch_id' => $branchId, 'name' => $name, 'is_active' => true]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This branch already has a zone with this name.']);
        }
    }

    public function rename(string $branchId, string $zoneId, string $name): AssetZone
    {
        try {
            return DB::transaction(function () use ($branchId, $zoneId, $name) {
                $zone = $this->lockActiveZone($branchId, $zoneId);
                abort_unless($zone, 404);

                $zone->update(['name' => $name]);

                return $zone;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This branch already has a zone with this name.']);
        }
    }

    public function delete(string $branchId, string $zoneId): bool
    {
        return DB::transaction(function () use ($branchId, $zoneId) {
            $zone = $this->lockActiveZone($branchId, $zoneId);
            abort_unless($zone, 404);

            if ($zone->hasAssetReferences()) {
                return false;
            }

            return (bool) $zone->delete();
        });
    }
}
