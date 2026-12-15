#!/usr/bin/env bash
# Run one PHPUnit process per file so that framework bootstrap state is never shared across suites.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
evidence="${1:?Set a private evidence directory}"
if [[ -e "$evidence" ]]; then
    echo "Select a new evidence directory for this run." >&2
    exit 2
fi
mkdir -p "$evidence/private"
bash scripts/ci/assert_isolated_env.sh
php scripts/ci/assert_laravel_sqlite_memory.php
files=(
    tests/Unit/PurchaseToleranceHalalaBoundaryTest.php
    tests/Feature/PurchaseReceiptPriceApprovalTest.php
    tests/Feature/PurchaseStage4FiltersExportAndAttachmentSecurityTest.php
    tests/Feature/SupplierCatalogUploadTest.php
    tests/Feature/PurchaseIdempotencyStage0Test.php
    tests/Feature/ProcurementPurchaseOrderBridgeTest.php
    tests/Feature/ProcurementConsolidationTest.php
    tests/Feature/AsabSupplierPortalTest.php
    tests/Feature/PurchaseStage2ProcurementAndPortalTest.php
    tests/Feature/PurchaseStage1ReceivingAndInventoryTest.php
    tests/Feature/PurchaseStage1InvoiceAndDeductionTest.php
    tests/Feature/PurchaseStage1ProvisionalCostTest.php
    tests/Feature/PurchaseStage1TaxAndKpiTest.php
    tests/Feature/PurchaseStage3VariancesAndReturnsTest.php
    tests/Feature/PurchaseReturnP11SeparationTest.php
    tests/Feature/GoodsReceivingInvoiceVatTest.php
    tests/Feature/PurchaseUatBlockerRegressionsTest.php
)
rc=0
for file in "${files[@]}"; do
    name="$(basename "$file" .php)"
    echo "Running $name"
    if ! php -d memory_limit=1G vendor/bin/phpunit --colors=never --fail-on-skipped --fail-on-incomplete \
        --fail-on-empty-test-suite --log-junit "$evidence/private/$name.xml" "$file" >"$evidence/private/$name.log" 2>&1; then
        echo "$name failed. Review its private local log."
        rc=1
    fi
done
python3 tests/acceptance/purchase-evidence.py "$evidence/private" "$evidence/public" || rc=1
exit "$rc"
