<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Support\Facades\Storage;
use Modules\FixedAssets\Services\FixedAssetMediaService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FixedAssetMediaController extends BaseController
{
    public function show(string $token): StreamedResponse
    {
        $path = FixedAssetMediaService::decodeToken($token);
        abort_if($path === null, 403, 'Access denied.');

        $diskName = FixedAssetMediaService::resolveDisk($path);
        abort_if($diskName === null, 404, 'Media not found.');

        return Storage::disk($diskName)->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
