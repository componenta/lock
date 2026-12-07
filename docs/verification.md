# Initial verification

Runtime: PHP 8.4.24 NTS, 64-bit Linux. No Composer, Pest, PHPStan or PHP 8.5 runtime available locally. No network access from the shell.

Observed native-runner RED/GREEN slices: exclusive ownership, shared ownership and expiry/stale-owner rejection. Subsequent contract cases were added as verification, not claimed as historical REDs. The same scenarios are registered as Pest tests but have not been executed through Pest in this environment.

- `php tests/run.php`: 12 scenarios, zero failures.
- `php tests/fork.php`: process isolation check passed.
- `find src tests -name '*.php' -print0 | xargs -0 -n1 php -l`: syntax checks passed.

No coverage percentage, mutation score, distributed concurrency verification or release-readiness certification is claimed.

## Follow-up audit and bounded polling

- Re-ran the original 12 contract scenarios and process isolation check at the initial commit.
- Compared 500,000 deterministic seeded operations against a separate absolute-deadline ownership model: 504,856 public-result comparisons, zero mismatches. This diagnostic was run locally, not registered in the Pest suite.
- Reproduced a fork during a clock callback returning an inherited-manager acquisition result in the child. After the fix, seven process-isolation cases passed, including six operations interrupted by a fork inside the clock callback.
- `php tests/run.php`: 22 cases, zero failures, including ten waiting-policy scenarios. Observed native-runner failing behavior then success for immediate acquisition and polling until a lease expires. Remaining waiting cases are follow-up contract checks, not claimed as historical REDs.
- `php tests/fork.php`: seven checks passed.
- `find src tests -name '*.php' -print0 | xargs -0 -n1 php -l`: syntax checks passed.

PHP 8.4.24 NTS, 64-bit Linux. Composer/Pest/PHPStan, PHP 8.5, coverage and mutation execution remain unverified. No distributed backend was tested.

## Fenced leases

- Re-ran the previous baseline: 22 contract scenarios and seven fork checks passed.
- Observed two new RED/GREEN slices using the standalone runner: fenced acquisition (missing manager capability) and fenced waiting (missing public method). Five further fencing contract scenarios passed.
- `php tests/run.php`: 29 cases, zero failures.
- `php tests/fork.php`: eight checks passed, including fork during fenced acquisition.
- `php tests/fencing-model.php`: 100,000 operations across 100 fixed seeds, 163,793 public-result comparisons, 1,218 fenced grants, zero mismatches against an independent absolute-expiry model.
- A separate white-box diagnostic seeded the private sequence at `PHP_INT_MAX - 1`: the last token was granted, subsequent fenced acquisition failed with `FencingTokenExhaustedException`, and ordinary acquisition remained operational. This is not a public-contract test or a supported initialization mechanism.
- Syntax checks passed for all source and test PHP files.

PHP 8.4.24 NTS, 64-bit Linux. Pest, PHPStan, coverage, mutation and PHP 8.5 remain unverified. No distributed backend or external protected resource was exercised.
