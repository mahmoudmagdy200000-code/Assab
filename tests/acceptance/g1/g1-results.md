# G1 isolated backend evidence

Backend product revision `808512600de6b48be37d1558085810422f896a13`, test revision `ff0b81d2e338c30974618c3e1a35cd2b2f27a79d`. PHP 8.4.28 and PHPUnit 12.4.0. The process bootstrap checked `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` and that no external DSN was set. No shared database or deployed release was exercised.

| Suite | Passed | Failed | Assertions executed |
|---|---:|---:|---:|
| T09EmployeeLedgerTest | 13 | 1 | 90 |
| ExpenseCustodyLifecycleTest, ManagerDailyCloseBlockerTest, CustodyFundingRequestLifecycleTest, CashierSeparationPreservesEvidenceTest, EmployeeAllocationReversalTest | 81 | 0 | 690 |

The new EMP-02/STMT-02 case passed with 28 assertions, including actual role denial and parsing the CSV downloaded from the real Laravel route. It covers the advance and partial settlement subset. Reconciliation of physical shortage, inventory and waste sources through the complete user journeys still needs evidence.

## Reproduced baseline failure

With the unmodified product and test on the baseline above, run the T09 class with the filter `test_search_by_formatted_emp_number_numeric_and_name_preserves_scope`. Its isolated fixture creates an employee whose number is `EMP-0007`, whose name is Arabic, and whose branch is in the accountant’s scope. A GET to `/api/v1/company/me/employees?q=EMP-0007` returns HTTP 200 with an empty list. The existing acceptance assertion expects exactly the fixture ID. The employee controller applies `q` to the name column, whereas the separate `empNumber` parameter checks the employee number. This reproduces independently of the new test. UI search behavior and MySQL remain separate evidence surfaces.

## Reproduce

Run in a checked-out test revision with Composer dependencies installed.

```bash
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:
php -d memory_limit=1G vendor/bin/phpunit --bootstrap scripts/ci/phpunit-isolation-bootstrap.php \
  --log-junit g1-ledger.xml tests/Feature/T09EmployeeLedgerTest.php
php -d memory_limit=1G vendor/bin/phpunit --bootstrap scripts/ci/phpunit-isolation-bootstrap.php \
  --log-junit g1-daily.xml tests/Feature/ExpenseCustodyLifecycleTest.php \
  tests/Feature/Shift/ManagerDailyCloseBlockerTest.php tests/Feature/CustodyFundingRequestLifecycleTest.php \
  tests/Feature/CashierSeparationPreservesEvidenceTest.php tests/Feature/EmployeeAllocationReversalTest.php
```

The CSV records the checks identified in G1 domain-named backend suites and the existing Dashboard shift lifecycle/regression specs. A release acceptance percentage requires separate browser/device and candidate evidence. In particular, native objection and receipt, historical correction, and enterprise accountant/head review on the intended deployment remain open. Shared financial runs await authorization.
