<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Enums\QuickSearchKey;
use Modules\FixedAssets\Enums\SearchType;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\FixedAsset;

class AssetSearchService
{
    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    private const MAX_IMAGE_PIXELS = 12_500_000;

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
        if (! function_exists('imagecreatefromstring')) {
            throw new HttpException(503, 'Duplicate photo search is unavailable.');
        }

        $path = $file?->getRealPath();
        $uploadedBytes = $this->readBoundedImage($path ? @fopen($path, 'rb') : null);
        $dimensions = $uploadedBytes === null ? null : $this->dimensions($uploadedBytes);
        $uploadedDigest = $dimensions === null ? null : $this->pixelDigest($uploadedBytes);
        if ($uploadedDigest === null) {
            throw new HttpException(422, 'Use a readable JPEG, PNG or WebP photo within the image size limits.');
        }
        $uploadedSha256 = hash('sha256', $uploadedBytes);

        $base = FixedAsset::query()
            ->with(['zone', 'assetType', 'assignedTo'])
            ->where('branch_id', $branchId);

        $totalItems = (int) (clone $base)->count();

        $candidates = (clone $base)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->lazyById(50);

        $items = $candidates->filter(function (FixedAsset $asset) use ($uploadedSha256, $uploadedDigest, $dimensions) {
            $bytes = $this->readAssetImageBytes((string) $asset->image);
            if ($bytes === null) {
                return false;
            }
            if (hash_equals($uploadedSha256, hash('sha256', $bytes))) {
                return true;
            }
            if ($this->dimensions($bytes) !== $dimensions) {
                return false;
            }

            return $this->pixelDigest($bytes) === $uploadedDigest;
        })->collect()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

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

    /** @return array{width: int, height: int}|null */
    private function dimensions(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > self::MAX_IMAGE_PIXELS) {
            return null;
        }

        return ['width' => $info[0], 'height' => $info[1]];
    }

    private function readBoundedImage(mixed $stream): ?string
    {
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $bytes = stream_get_contents($stream, self::MAX_IMAGE_BYTES + 1);

            return is_string($bytes) && $bytes !== '' && strlen($bytes) <= self::MAX_IMAGE_BYTES ? $bytes : null;
        } finally {
            fclose($stream);
        }
    }

    private function readAssetImageBytes(string $path): ?string
    {
        foreach (['local', 'public'] as $diskName) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($path)) {
                return $this->readBoundedImage($disk->readStream($path));
            }
        }

        return null;
    }

    /** A canonical lossless encoding preserves the full decoded image and alpha channel. */
    private function pixelDigest(string $bytes): ?string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false || ! imagepalettetotruecolor($image)) {
            return null;
        }

        imagesavealpha($image, true);
        imageinterlace($image, false);
        $encoded = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($encoded === false) {
            return null;
        }

        try {
            if (! imagepng($image, $encoded, 1, PNG_NO_FILTER) || ! rewind($encoded)) {
                return null;
            }

            $hash = hash_init('sha256');
            hash_update_stream($hash, $encoded);

            return hash_final($hash);
        } finally {
            fclose($encoded);
        }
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
