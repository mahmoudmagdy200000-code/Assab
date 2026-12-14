<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_SCOPE = '00000000-0000-0000-0000-000000000000';

    public function up(): void
    {
        if (! Schema::hasTable('fixed_assets')) {
            return;
        }

        if (Schema::hasTable('asab_companies')
            && DB::table('asab_companies')->where('id', self::LEGACY_SCOPE)->exists()) {
            throw new RuntimeException('The reserved legacy fixed-asset scope UUID is already used by an AsabCompany.');
        }

        if (! Schema::hasColumn('fixed_assets', 'company_id')) {
            Schema::table('fixed_assets', function (Blueprint $table) {
                $table->uuid('company_id')->default(self::LEGACY_SCOPE)->after('asab_asset_id');
            });
        }

        // Resolve known companies before changing the key. Unresolved standalone
        // assets retain uniqueness in the reserved legacy scope.
        DB::table('fixed_assets')
            ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', self::LEGACY_SCOPE))
            ->orderBy('id')
            ->chunkById(100, function ($assets): void {
            foreach ($assets as $asset) {
                $companyId = null;
                if ($asset->asab_asset_id !== null && Schema::hasTable('asab_assets')) {
                    $companyId = DB::table('asab_assets')->where('id', $asset->asab_asset_id)->value('company_id');
                }

                if ($companyId === null && Schema::hasTable('branches')) {
                    $branch = DB::table('branches')->where('id', $asset->branch_id)->first();
                    $companyId = $branch?->asab_company_id;
                    if ($companyId === null && ! empty($branch?->asab_restaurant_id) && Schema::hasTable('asab_restaurants')) {
                        $companyId = DB::table('asab_restaurants')->where('id', $branch->asab_restaurant_id)->value('company_id');
                    }
                    if ($companyId === null && ! empty($branch?->asab_brand_id) && Schema::hasTable('asab_brands')) {
                        $companyId = DB::table('asab_brands')->where('id', $branch->asab_brand_id)->value('company_id');
                    }
                }

                if ($companyId !== null) {
                    DB::table('fixed_assets')->where('id', $asset->id)->update(['company_id' => $companyId]);
                }
            }
        });

        DB::table('fixed_assets')->whereNull('company_id')->update(['company_id' => self::LEGACY_SCOPE]);

        $duplicateAssetCodes = DB::table('fixed_assets')
            ->whereNotNull('company_id')
            ->select('company_id', 'code', DB::raw('COUNT(*) as count'))
            ->groupBy('company_id', 'code')
            ->having('count', '>', 1)
            ->exists();
        if ($duplicateAssetCodes) {
            throw new RuntimeException('Cannot scope fixed asset codes: duplicate codes already exist within a company.');
        }

        $duplicateSerials = [];
        if (Schema::hasTable('asab_assets') && Schema::hasColumn('asab_assets', 'serial')) {
            $duplicateSerials = DB::table('asab_assets')
                ->whereNotNull('company_id')
                ->whereNotNull('serial')
                ->whereNull('deleted_at')
                ->select('company_id', 'serial', DB::raw('COUNT(*) as count'))
                ->groupBy('company_id', 'serial')
                ->having('count', '>', 1)
                ->pluck('serial')
                ->all();
        }
        if ($duplicateSerials !== []) {
            throw new RuntimeException(
                'Cannot enforce company-scoped asset serial uniqueness; duplicate serials exist: '.implode(', ', $duplicateSerials)
            );
        }

        // Install replacement protection before removing the legacy global
        // key. If index creation fails, the old guarantee remains in place.
        Schema::table('fixed_assets', function (Blueprint $table) {
            if (! Schema::hasIndex('fixed_assets', 'fixed_assets_company_code_unique')) {
                $table->unique(['company_id', 'code'], 'fixed_assets_company_code_unique');
            }
        });

        if (Schema::hasTable('asab_assets') && Schema::hasColumn('asab_assets', 'serial')) {
            if (! Schema::hasColumn('asab_assets', 'active_serial')) {
                Schema::table('asab_assets', function (Blueprint $table) {
                    $table->string('active_serial', 64)->nullable()
                        ->virtualAs('CASE WHEN deleted_at IS NULL THEN serial ELSE NULL END');
                });
            }
            if (! Schema::hasIndex('asab_assets', 'asab_assets_company_serial_unique')) {
                Schema::table('asab_assets', fn (Blueprint $table) => $table->unique(
                    ['company_id', 'active_serial'], 'asab_assets_company_serial_unique'
                ));
            }
        }

        if (Schema::hasIndex('fixed_assets', 'fixed_assets_code_unique')) {
            Schema::table('fixed_assets', fn (Blueprint $table) => $table->dropUnique('fixed_assets_code_unique'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('fixed_assets') || ! Schema::hasColumn('fixed_assets', 'company_id')) {
            return;
        }

        $duplicates = DB::table('fixed_assets')
            ->select('code', DB::raw('COUNT(*) as count'))
            ->groupBy('code')
            ->having('count', '>', 1)
            ->exists();
        if ($duplicates) {
            throw new RuntimeException('Cannot restore global fixed_assets.code uniqueness while duplicate codes exist across companies.');
        }

        Schema::table('fixed_assets', function (Blueprint $table) {
            // Restore global protection first; retain the scoped key if this
            // fails for any reason.
            if (! Schema::hasIndex('fixed_assets', 'fixed_assets_code_unique')) {
                $table->unique('code', 'fixed_assets_code_unique');
            }
        });

        Schema::table('fixed_assets', function (Blueprint $table) {
            if (Schema::hasIndex('fixed_assets', 'fixed_assets_company_code_unique')) {
                $table->dropUnique('fixed_assets_company_code_unique');
            }
            $table->dropColumn('company_id');
        });

        if (Schema::hasTable('asab_assets') && Schema::hasIndex('asab_assets', 'asab_assets_company_serial_unique')) {
            Schema::table('asab_assets', function (Blueprint $table) {
                $table->dropUnique('asab_assets_company_serial_unique');
                if (Schema::hasColumn('asab_assets', 'active_serial')) {
                    $table->dropColumn('active_serial');
                }
            });
        }
    }
};
