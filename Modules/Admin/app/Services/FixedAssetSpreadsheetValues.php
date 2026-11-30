<?php

namespace Modules\Admin\Services;

use Modules\Admin\Support\AssetEnums;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

final class FixedAssetSpreadsheetValues
{
    // Keep integer halalas exact for the PHP and browser clients.
    private const MAX_HALALAS = '9007199254740991';

    public static function halalas(string $value): ?int
    {
        $value = self::normalize($value);
        $currency = '(?:SAR|ر\.س\.?|ريال(?: سعودي)?)';
        if (preg_match('/\A'.$currency.'\h*/iu', $value)) {
            $value = preg_replace('/\A'.$currency.'\h*/iu', '', $value);
        } else {
            $value = preg_replace('/\h*'.$currency.'\z/iu', '', $value);
        }
        if (! preg_match('/\A(?<whole>[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.(?<fraction>[0-9]{1,2}))?\z/', $value, $parts)) {
            return null;
        }

        $digits = ltrim(str_replace(',', '', $parts['whole']).str_pad($parts['fraction'] ?? '', 2, '0'), '0');
        if (strlen($digits) > strlen(self::MAX_HALALAS)
            || (strlen($digits) === strlen(self::MAX_HALALAS) && strcmp($digits, self::MAX_HALALAS) > 0)) {
            return null;
        }

        return (int) $digits;
    }

    public static function usefulLife(string $value): ?int
    {
        if (! preg_match('/\A([0-9]{1,2})(?:\h+(?:months?|شهر(?:اً|ًا)?))?\z/iu', self::normalize($value), $parts)) {
            return null;
        }

        $months = (int) $parts[1];

        return in_array($months, AssetEnums::USEFUL_LIFE_MONTHS, true) ? $months : null;
    }

    public static function date(string $value): ?string
    {
        $value = self::normalize($value);
        if (preg_match('/\A([0-9]{4})([-\/])([0-9]{1,2})\2([0-9]{1,2})\z/', $value, $parts)) {
            [, $year, , $month, $day] = $parts;
        } elseif (preg_match('/\A([0-9]{1,2})\/([0-9]{1,2})\/([0-9]{4})\z/', $value, $parts)) {
            [, $day, $month, $year] = $parts;
        } else {
            return null;
        }
        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
        // purchased_at is a MySQL TIMESTAMP. Store calendar dates at midnight.
        return $date >= '1970-01-02' && $date <= '2038-01-19' ? $date : null;
    }

    public static function excelDate(int|float $value): ?string
    {
        if (! is_finite((float) $value) || (float) $value !== floor($value)
            || $value < 1 || $value > 52000) {
            return null;
        }

        return self::date(ExcelDate::excelToDateTimeObject($value)->format('Y-m-d'));
    }

    private static function normalize(string $value): string
    {
        return strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ]);
    }
}
