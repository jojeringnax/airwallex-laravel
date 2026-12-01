---
name: test-airwallex-laravel
description: Use when choosing how to validate a Laravel Airwallex change, adding or reviewing package tests, or troubleshooting CI.
---

# Test Laravel Airwallex

## Choose the smallest useful coverage

Identify the observable regression and find the cases that already exercise its entry point. Use the existing test when it would detect the regression. Extend it when the same setup and action can verify another aspect of the outcome. Add a case when it covers a distinct failure or boundary an existing test would miss. Use the [claim-to-evidence map](../../../docs/qualification.md) to find existing coverage.

Consolidate cases that repeat the same setup, action, and behavior. Remove a redundant case once you can identify the remaining case that catches the same regression. An idempotency scenario can check the returned resource, durable request identity, and write count together. A lost response and a two-process reservation race exercise different failure modes and need their own evidence. Use named data sets for inputs that reach the same path and cover distinct outcomes. Each row still runs test setup.

Use plain PHPUnit for behavior independent of Laravel. Use the real package and SDK with the [fake HTTP transport](../../../tests/Support/FakeHttpClient.php) for package flows. Assert observable results such as persisted state, request identity, and emitted events. Use the real database, queue worker, or child process when the regression depends on its behavior.

## Run the checks that can expose the regression

- For behavior changes, start with a targeted run and confirm the expected cases ran. For example, run `AIRWALLEX_MIGRATION_PROFILE=all AIRWALLEX_TEST_DATABASE=sqlite vendor/bin/phpunit --filter PaymentsIntentTest` for payment intent behavior. For broader default-profile validation use the same environment variables with `composer check` to run PHPUnit, Pint, and PHPStan.
- Exercise the affected MySQL profile for changes to migrations, constraints, transactions, locks, or worker races. Use the connection variables and disposable schema naming rules in [TestDatabase](../../../tests/Support/TestDatabase.php). See [Package checks](../../../.github/workflows/tests.yml) for the current matrix and [PaymentsMigrationProfileTest](../../../tests/PaymentsMigrationProfileTest.php) for standalone migration and upgrade cases.
- Run `python3 tools/test_qualify_candidate.py` for changes to archive checks. Evaluate exact-archive installation and release qualification against the requirements in [compatibility](../../../docs/compatibility.md) and [release instructions](../../../docs/release.md).

## Keep feedback fast

Use `migratePackageFixture()` in runtime-only test setup before creating application tables when the class leaves the package schema and migration ledger intact. It reuses the migrated MySQL schema within the class, deletes package data, and drops extra fixture tables between cases. Keep fresh migrations for schema changes, rollback, profile switches, and upgrade cases. Keep test transactions and child-process visibility intact. See [TestCase](../../../tests/TestCase.php).

When CI slows down, inspect GitHub Actions job timestamps and PHPUnit logs. Compare run creation to the last job's completion, and measure runner wait, package checks, and exact-archive consumer qualification separately. Compare the same matrix cell before and after the change. Remove repeated setup first. Start services only in jobs that use them. If disk I/O dominates, use a bounded memory-backed mount for disposable MySQL files. Cancel superseded runs within the same PR. See the [CI timing comparison](https://github.com/jojeringnax/airwallex-laravel/pull/143).

Aim for CI feedback in a few minutes. When changing test or CI performance, record the elapsed time, job results, and any changed coverage in the PR. Keep the compatibility matrix, database and process checks, and archive evidence required by the release policy.
