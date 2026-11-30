<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Enums\QuickSearchKey;
use Modules\FixedAssets\Enums\SearchType;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\FixedAsset;

class AssetSearchService
{
    public function search(array $payload, string $branchId, ?string $authUserId): array
    {
        $base = FixedAsset::query()
            ->with(['zone', 'assetType', 'assignedTo'])
            ->where('branch_id', $branchId);

        $totalItems = (int) (clone $base)->count();

        $assetTypeName = '';
        $matching = clone $base;

        if (($payload['search_type'] ?? null) === SearchType::GENERAL->value) {
            $matching = $this->applyGeneralFilters($matching, $payload);

            $type = AssetType::find($payload['type_id'] ?? null);
            $assetTypeName = $type?->name ?? '';
        } else {
            $key = $payload['quick_search_key'] ?? null;
            $matching = $this->applyQuickFilter($matching, $key, $authUserId);
        }

        $query = clone $matching;
        match ($payload['sort_by'] ?? 'name_asc') {
            'name_desc' => $query->orderByDesc('name'),
            'newest' => $query->orderByDesc('created_at'),
            'value_desc' => $query->orderByDesc('value'),
            default => $query->orderBy('name'),
        };
        $items = $query->get();
        $matchingCount = $items->count();

        $statusCounts = (clone $matching)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        return [
            'asset_type_name' => $assetTypeName,
            'summary' => [
                'total_items' => $totalItems,
                'total_items_matching_search' => $matchingCount,
                'total_items_matching_search_excellent_status' => (int) ($statusCounts[AssetStatus::EXCELLENT->value] ?? 0),
                'total_items_matching_search_maintenance_status' => (int) ($statusCounts[AssetStatus::NEED_ATTENTION->value] ?? 0),
                'total_items_matching_search_problem_status' => (int) ($statusCounts[AssetStatus::PROBLEM->value] ?? 0),
            ],
            'items' => $items,
        ];
    }

    public function searchByImage(string $branchId, ?UploadedFile $file = null): array
    {
        $realPath = $file?->getRealPath();
        $uploadedBytes = ($realPath && is_file($realPath)) ? @file_get_contents($realPath) : false;
        if ($uploadedBytes === false || $uploadedBytes === '') {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, 'Uploaded image could not be read.');
        }

        $uploadedSha256 = hash('sha256', $uploadedBytes);
        $uploadedSig = $this->computeRgbSignature($uploadedBytes);
        if ($uploadedSig === null) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(422, 'Uploaded image content could not be decoded.');
        }

        $base = FixedAsset::query()
            ->with(['zone', 'assetType', 'assignedTo'])
            ->where('branch_id', $branchId);

        $totalItems = (int) (clone $base)->count();

        $candidates = (clone $base)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->orderBy('name')
            ->get();

        $items = $candidates->filter(function (FixedAsset $asset) use ($uploadedSha256, $uploadedSig) {
            $storedBytes = $this->readAssetImageBytes((string) $asset->image);
            if ($storedBytes === null || $storedBytes === '') {
                return false;
            }
            if (hash_equals($uploadedSha256, hash('sha256', $storedBytes))) {
                return true;
            }
            $storedSig = $this->computeRgbSignature($storedBytes);
            if ($storedSig === null) {
                return false;
            }

            return $this->meanAbsDiff($uploadedSig, $storedSig) <= 12.0;
        })->values();

        $statusCounts = [
            AssetStatus::EXCELLENT->value => 0,
            AssetStatus::NEED_ATTENTION->value => 0,
            AssetStatus::PROBLEM->value => 0,
        ];
        foreach ($items as $item) {
            $status = $item->status instanceof AssetStatus ? $item->status->value : (string) $item->status;
            if (isset($statusCounts[$status])) {
                $statusCounts[$status]++;
            }
        }

        return [
            'asset_type_name' => '',
            'summary' => [
                'total_items' => $totalItems,
                'total_items_matching_search' => $items->count(),
                'total_items_matching_search_excellent_status' => $statusCounts[AssetStatus::EXCELLENT->value],
                'total_items_matching_search_maintenance_status' => $statusCounts[AssetStatus::NEED_ATTENTION->value],
                'total_items_matching_search_problem_status' => $statusCounts[AssetStatus::PROBLEM->value],
            ],
            'items' => $items,
        ];
    }

    private function readAssetImageBytes(string $path): ?string
    {
        foreach (['public', 'local'] as $diskName) {
            $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
            if ($disk->exists($path)) {
                $bytes = $disk->get($path);
                if (is_string($bytes) && $bytes !== '') {
                    return $bytes;
                }
            }
        }

        return null;
    }

    /**
     * Computes an 8x8 RGB visual content signature (192 channel samples).
     *
     * @return list<int>|null
     */
    private function computeRgbSignature(string $bytes): ?array
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $resized = imagecreatetruecolor(8, 8);
        if ($resized === false) {
            imagedestroy($src);

            return null;
        }
        imagecopyresampled($resized, $src, 0, 0, 0, 0, 8, 8, imagesx($src), imagesy($src));
        imagedestroy($src);

        $samples = [];
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $rgb = imagecolorat($resized, $x, $y);
                $samples[] = ($rgb >> 16) & 0xFF;
                $samples[] = ($rgb >> 8) & 0xFF;
                $samples[] = $rgb & 0xFF;
            }
        }
        imagedestroy($resized);

        return $samples;
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    private function meanAbsDiff(array $a, array $b): float
    {
        $count = min(count($a), count($b));
        if ($count === 0) {
            return 255.0;
        }
        $sum = 0;
        for ($i = 0; $i < $count; $i++) {
            $sum += abs($a[$i] - $b[$i]);
        }

        return $sum / $count;
    }

    private function applyGeneralFilters(Builder $q, array $payload): Builder
    {
        $searchText = trim((string) ($payload['query'] ?? ''));
        if ($searchText !== '') {
            $q->where(function (Builder $sub) use ($searchText) {
                $sub->where('name', 'like', '%'.$searchText.'%')
                    ->orWhere('code', 'like', '%'.$searchText.'%');
            });
        }

        if (! empty($payload['zone_id'])) {
            $q->where('zone_id', $payload['zone_id']);
        }

        if (! empty($payload['type_id'])) {
            $q->where('asset_type_id', $payload['type_id']);
        }

        if (! empty($payload['employee_id'])) {
            $q->where('assigned_to_id', $payload['employee_id']);
        }

        if (! empty($payload['date'])) {
            $date = Carbon::parse($payload['date'])->toDateString();
            $q->whereDate('last_updated_at', $date);
        }

        return $q;
    }

    private function applyQuickFilter(Builder $q, ?string $key, ?string $authUserId): Builder
    {
        $today = Carbon::today();

        return match ($key) {
            QuickSearchKey::UPDATE_TODAY->value => $q->whereDate('last_updated_at', $today->toDateString()),
            QuickSearchKey::UPDATE_YESTERDAY->value => $q->whereDate('last_updated_at', $today->copy()->subDay()->toDateString()),
            QuickSearchKey::NOT_UPDATE_1_MONTH->value => $q->where(function ($qq) use ($today) {
                $qq->whereNull('last_updated_at')
                    ->orWhere('last_updated_at', '<', $today->copy()->subMonth());
            }),
            QuickSearchKey::NOT_UPDATE_2_MONTH->value => $q->where(function ($qq) use ($today) {
                $qq->whereNull('last_updated_at')
                    ->orWhere('last_updated_at', '<', $today->copy()->subMonths(2));
            }),
            QuickSearchKey::IN_MY_CUSTODY->value => $authUserId
                ? $q->where('assigned_to_id', $authUserId)
                : $q->whereRaw('1=0'),
            QuickSearchKey::UNDER_MAINTENANCE->value => $q->where('status', AssetStatus::NEED_ATTENTION->value),
            default => $q,
        };
    }
}
