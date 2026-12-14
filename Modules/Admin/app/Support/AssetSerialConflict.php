<?php

namespace Modules\Admin\Support;

use Illuminate\Database\QueryException;

final class AssetSerialConflict
{
    public const INDEX = 'asab_assets_company_serial_unique';

    public static function matches(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, self::INDEX)
            || str_contains($message, 'asab_assets.company_id, asab_assets.active_serial');
    }
}
