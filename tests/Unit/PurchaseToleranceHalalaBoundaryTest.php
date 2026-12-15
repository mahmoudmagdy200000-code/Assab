<?php

namespace Tests\Unit;

use Brick\Math\BigDecimal;
use Modules\Purchase\Services\PurchaseTolerancePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PurchaseToleranceHalalaBoundaryTest extends TestCase
{
    public static function monetaryBoundaries(): array
    {
        return [
            // 3.75% of SAR 200.13 is SAR 7.504875. Authority extends to 750 payable halalas.
            'custom percentage at last authorized halala' => ['200.13', '7.504', 375, 10000, 750, 750, ['branch-manager']],
            'half up crosses fractional percentage' => ['200.13', '7.505', 375, 10000, 750, 751, ['brand-owner', 'brand-manager']],
            'custom cash ceiling at boundary' => ['800.00', '5.00', 375, 500, 500, 500, ['branch-manager']],
            'custom cash ceiling exceeded by one halala' => ['800.00', '5.01', 375, 500, 500, 501, ['brand-owner', 'brand-manager']],
            'zero company tolerance' => ['80.00', '0.01', 0, 10000, 0, 1, ['brand-owner', 'brand-manager']],
        ];
    }

    #[DataProvider('monetaryBoundaries')]
    public function test_pur_e2e_12_d_custom_tolerance_uses_payable_halala_and_exact_limit(
        string $preTaxValue,
        string $variance,
        int $basisPoints,
        int $cap,
        int $expectedLimit,
        int $expectedVariance,
        array $permittedRoles,
    ): void {
        $assessment = (new PurchaseTolerancePolicy())->compare(
            ['percentageBasisPoints' => $basisPoints, 'capHalalas' => $cap, 'revision' => 3],
            BigDecimal::of($preTaxValue),
            BigDecimal::of($variance),
        );

        self::assertSame($expectedLimit, $assessment['limit_halalas']);
        self::assertSame($expectedVariance, $assessment['variance_halalas']);
        self::assertSame($permittedRoles, $assessment['required_roles']);
        self::assertSame(3, $assessment['settings_revision']);
    }
}
