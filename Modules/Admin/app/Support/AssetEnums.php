<?php

namespace Modules\Admin\Support;

/**
 * SRS §4.2 — the fixed-assets register vocabulary.
 *
 * Two status families coexist and must not be conflated: `WORKFLOW` is the
 * branch↔accountant confirmation chain a newly registered asset walks through,
 * `LIFECYCLE` is what the register's status pills filter on afterwards. The
 * register carries both, so validation accepts the union.
 */
final class AssetEnums
{
    public const CATEGORIES = [
        'kitchen' => ['labelAr' => 'معدات مطبخ', 'depreciationRate' => 20],
        'tech' => ['labelAr' => 'تقنية وأجهزة', 'depreciationRate' => 25],
        'furniture' => ['labelAr' => 'أثاث ومفروشات', 'depreciationRate' => 10],
        'vehicles' => ['labelAr' => 'مركبات', 'depreciationRate' => 20],
        'construction' => ['labelAr' => 'صيانة وإنشاءات', 'depreciationRate' => 15],
        'electrical' => ['labelAr' => 'معدات كهربائية', 'depreciationRate' => 15],
        'smallwares' => ['labelAr' => 'أدوات تشغيل ومستهلكات', 'depreciationRate' => 25],
        'software' => ['labelAr' => 'برمجيات وتراخيص', 'depreciationRate' => 33],
        'other' => ['labelAr' => 'أخرى', 'depreciationRate' => 15],
    ];

    /**
     * The client's fixed-assets workbook labels their categories in English.
     * The vocabulary is fixed here and never read from the uploaded sheet's
     * «Dropdown Lists» tab — a user-supplied file must not define what
     * validates it. Unlisted labels are stored verbatim (canonicalCategory
     * echoes them back) because no category gate exists today.
     */
    private const CATEGORY_ALIASES = [
        'kitchen equipment' => 'kitchen',
        'Kitchen Equipment' => 'kitchen',
        'معدات' => 'kitchen',
        'معدات مطبخ' => 'kitchen',
        'electrical equipment' => 'electrical',
        'Electrical Equipment' => 'electrical',
        'leasehold improvements' => 'construction',
        'Leasehold Improvements' => 'construction',
        'furniture & fixtures' => 'furniture',
        'Furniture & Fixtures' => 'furniture',
        'furniture and fixtures' => 'furniture',
        'Furniture and Fixtures' => 'furniture',
        'smallwares & operating equipment' => 'smallwares',
        'Smallwares & Operating Equipment' => 'smallwares',
        'smallwares and operating equipment' => 'smallwares',
        'Smallwares and Operating Equipment' => 'smallwares',
        'pos & it equipment' => 'tech',
        'POS & IT Equipment' => 'tech',
        'pos and it equipment' => 'tech',
        'POS and IT Equipment' => 'tech',
        'تقنية' => 'tech',
        'تقنية وأجهزة' => 'tech',
        'أثاث' => 'furniture',
        'أثاث ومفروشات' => 'furniture',
        'software & licenses' => 'software',
        'Software & Licenses' => 'software',
        'software and licenses' => 'software',
        'Software and Licenses' => 'software',
        'vehicles' => 'vehicles',
    ];

    /**
     * A spreadsheet category label → a CATEGORIES key, or the label unchanged.
     * Resolves the Arabic labels too: the Arabic template's «الفئة» column
     * carries them, and canonicalising only the English workbook would file one
     * real category under two keys — invisible in the UI, since categoryLabelAr()
     * echoes an unknown key back, but splitting every filter, grouping and the
     * (company_id, category) index.
     */
    public static function canonicalCategory(?string $label): ?string
    {
        if ($label === null || trim($label) === '') {
            return null;
        }
        $norm = mb_strtolower(trim($label));

        if (isset(self::CATEGORY_ALIASES[$norm])) {
            return self::CATEGORY_ALIASES[$norm];
        }
        if (isset(self::CATEGORIES[$norm])) {
            return $norm;
        }

        foreach (self::CATEGORIES as $key => $meta) {
            if (mb_strtolower($meta['labelAr']) === $norm) {
                return $key;
            }
        }

        return trim($label);
    }

    /**
     * All stored category values that correspond to a filter input (canonical key,
     * Arabic label, English aliases, and the raw input itself for legacy rows).
     *
     * @return array<int, string>
     */
    public static function categoryQueryValues(string $category): array
    {
        $raw = trim($category);
        if ($raw === '') {
            return [];
        }

        $canonical = self::canonicalCategory($raw);
        $values = [$raw];

        if ($canonical !== null) {
            $values[] = $canonical;
            if (isset(self::CATEGORIES[$canonical])) {
                $values[] = self::CATEGORIES[$canonical]['labelAr'];
                foreach (self::CATEGORY_ALIASES as $alias => $target) {
                    if ($target === $canonical) {
                        $values[] = $alias;
                    }
                }
            }
        }

        return array_values(array_unique($values));
    }

    /** The conversion wizard's «العمر الإنتاجي» dropdown: 2–7 years. */
    public const USEFUL_LIFE_MONTHS = [24, 36, 48, 60, 72, 84];

    public const LIFECYCLE = [
        'active' => 'نشط',
        'maintenance' => 'صيانة',
        'retired' => 'مُهلك',
    ];

    public const WORKFLOW = [
        'pending_branch' => 'بانتظار تأكيد الفرع',
        'pending_accountant' => 'بانتظار تأكيد المحاسب',
        'confirmed' => 'مؤكد',
    ];

    public const DRAFT_STATUS = [
        'draft' => 'في انتظار التأكيد',
        'confirmed' => 'مؤكد',
        'discarded' => 'مُتجاهلة',
    ];

    /** @return array<string, string> every status an asset row may carry */
    public static function statuses(): array
    {
        return self::LIFECYCLE + self::WORKFLOW;
    }

    public static function statusLabelAr(?string $key): ?string
    {
        return $key === null ? null : (self::statuses()[$key] ?? $key);
    }

    public static function draftStatusLabelAr(?string $key): ?string
    {
        return $key === null ? null : (self::DRAFT_STATUS[$key] ?? $key);
    }

    /**
     * Imported and pre-T05 rows carry free-text categories («غير مصنف»), so an
     * unknown key echoes back rather than resolving to «أخرى» — the register
     * must show what is actually stored.
     */
    public static function categoryLabelAr(?string $key): ?string
    {
        return $key === null ? null : (self::CATEGORIES[$key]['labelAr'] ?? $key);
    }

    /** `in:24,36,48,60,72,84` */
    public static function usefulLifeRule(): string
    {
        return 'in:'.implode(',', self::USEFUL_LIFE_MONTHS);
    }

    /** `in:active,maintenance,retired,pending_branch,…` */
    public static function statusRule(): string
    {
        return 'in:'.implode(',', array_keys(self::statuses()));
    }

    /** Straight-line depreciation over the useful life, in halalas. */
    public static function monthlyDepreciation(int $costHalalas, ?int $usefulLifeMonths): int
    {
        return (int) round($costHalalas / max(1, (int) $usefulLifeMonths));
    }

    public static function annualDepreciation(int $costHalalas, ?int $usefulLifeMonths): int
    {
        return (int) round($costHalalas * 12 / max(1, (int) $usefulLifeMonths));
    }

    /** @return array<string, mixed> */
    public static function catalog(): array
    {
        $labelled = fn (array $map) => array_map(
            fn ($key, $labelAr) => ['key' => $key, 'labelAr' => $labelAr],
            array_keys($map),
            array_values($map),
        );

        return [
            'categories' => array_map(
                fn ($key, $meta) => ['key' => $key, 'id' => $key, 'name' => $meta['labelAr']] + $meta,
                array_keys(self::CATEGORIES),
                array_values(self::CATEGORIES),
            ),
            'usefulLifeMonths' => array_map(
                fn (int $m) => ['value' => $m, 'labelAr' => $m === 24 ? 'سنتان' : intdiv($m, 12).' سنوات'],
                self::USEFUL_LIFE_MONTHS,
            ),
            'lifecycleStatus' => $labelled(self::LIFECYCLE),
            'workflowStatus' => $labelled(self::WORKFLOW),
            'draftStatus' => $labelled(self::DRAFT_STATUS),
        ];
    }
}
