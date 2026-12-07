# Initial verification

Runtime: PHP 8.4.24 NTS, 64-bit Linux. No Composer, Pest, PHPStan or PHP 8.5 runtime available locally. No network access from the shell.

Observed native-runner RED/GREEN slices: exclusive ownership, shared ownership and expiry/stale-owner rejection. Subsequent contract cases were added as verification, not claimed as historical REDs. The same scenarios are registered as Pest tests but have not been executed through Pest in this environment.

- `php tests/run.php`: 12 scenarios, zero failures.
- `php tests/fork.php`: process isolation check passed.
- `find src tests -name '*.php' -print0 | xargs -0 -n1 php -l`: syntax checks passed.

No coverage percentage, mutation score, distributed concurrency verification or release-readiness certification is claimed.
