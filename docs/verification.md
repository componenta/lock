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

## Shared-owner acquisition audit

The previous implementation scanned all owners of a key on every acquisition, even when no lease could have expired. The optimization adds a conservative earliest-expiry bound per retained key and checks the first live owner for mode compatibility. All live owners of one key have the same mode, and an exclusive owner is alone. A stale early bound after release or renewal can cause an extra scan, but cannot delay expiry. An expiry beyond the integer clock range is omitted rather than rounded. The public interfaces and ownership semantics are unchanged.

- Five additional public contract cases cover renewal and release of the earliest lease, shortened TTL, expiry at and beyond `PHP_INT_MAX`, capacity reclamation and key reuse. All 34 cases pass on both the original and optimized implementation; this is a behavior-preserving refactor, not a claimed RED/GREEN feature cycle.
- `php tests/fork.php`: eight checks passed.
- `php tests/fencing-model.php`: 100,000 operations, 163,793 comparisons, 1,218 fenced grants, zero mismatches.
- All PHP source, test and benchmark files pass `php -l`.

Microbenchmark: `php tools/benchmark-shared.php 3000 3`, PHP 8.4.24 NTS, 64-bit Linux, one key, fixed injected monotonic clock, retained handles, no I/O, median of three runs. Values below are measured elapsed milliseconds, not a general latency guarantee.

| Scenario | Original acquisition | Optimized acquisition |
| --- | ---: | ---: |
| 3,000 shared locks | 323.250 | 4.962 |
| 3,000 shared leases | 380.246 | 6.641 |

`php tools/benchmark-shared.php 10000 5` on the optimized version: 18.601 ms median for shared locks and 30.485 ms for shared leases. Expiration-heavy workloads can still require linear scans of due keys. No distributed backend, PHPStan, Pest, coverage, mutation testing or PHP 8.5 was executed in this audit.

## Cross-platform core and file adapter audit

The first CI run (47892596633) confirmed that the native core and staged file adapter contracts passed but both Pest registrations used static closures, which Pest 4 rejects. PHPStan MAX also reported two unused false return-type members on default hrtime wrappers. Commit 2e88bd0 makes the registered Pest callbacks bindable and lets the wrappers return the native clock value unchanged to the existing runtime validator. No lock state transition or public interface changed. The development file adapter pins audited file-lock commit 585d6ec1b2d97f91aa090fcff8872dce2dbc1a80 and uses the released Clock 2.0.0, whose tag points to the previously reviewed clock commit. The native file-lock repository and its branches were not modified.

The [completed rerun](https://github.com/componenta/lock/actions/runs/47892815531) at 2e88bd0 passed Linux/Windows × PHP 8.4/8.5 (4/4). Each job: core 34 native cases, 34 Pest tests / 240 assertions, 100,000 model operations / 163,793 comparisons / 1,218 fenced grants, PHPStan MAX; file adapter 9 native cases, 9 Pest tests / 87 assertions, PHPStan MAX. Both Linux jobs additionally passed eight core fork checks and three file adapter POSIX groups including 600 protected increments. Historical native file-lock branch verification is separate: CI 47325238756 and mutation run 47325238757 recorded 75 Linux / 46 Windows cases, 317/327 process coverage and 408/434 strict cross-platform mutations detected.

A new Linux quality workflow measures both modules independently. The executable-line denominator comes from each module's Pest Clover report; actual process hits from the existing native, fork and model suites can only mark those lines. Infection enumerates default-profile PHP AST mutants (including uncovered lines); each is installed in a fresh physical source copy and exercised by the existing applicable native suites. No auto-credit for timeouts or invalid mutants. The staged adapter uses the real reviewed native dependency, not a duplicate implementation. The workflow retains individual mutation records and line reports. Scores must be taken from actual runs; the new workflow alone is not evidence of a passing measurement.

The first quality measurements (47893726611) reported core 176/187 statement lines (94.12%), 195/251 strict mutants (77.69%, 45 survived, 11 timeout), and file adapter 40/44 lines (90.91%), 55/67 strict mutants (82.09%, 10 survived, 2 execution errors). The scores are not certification; no timeout credit is taken. Follow-up contract tests address exact key/TTL/wait/capacity boundaries, expiration cleanup, process-independent clock failure causes, unserialization, interrupted polling and default intervals, and file-directory validation and alias behavior. Bounded fake clock reads and fail-fast mutant execution prevent non-progressing mutants from consuming an unbounded test budget. The native suite also exercises externally retargeted symlinks in a quiescent private directory (local PHP 8.4 reproduced stale realpath cache before clearing) and literal POSIX backslash directory names. These are public contract checks; no production state transitions were changed to improve a metric. The physical mutant denominator is retained.

### Final cross-package audit, 2026-12-07

The [final compatibility run](https://github.com/componenta/lock/actions/runs/47895028785) and [quality run](https://github.com/componenta/lock/actions/runs/47895028696), both at `df2f73d6480289e4e307bf4b0bea85c41fb9858e`, completed successfully. No ownership state transition changed in the quality follow-ups. All four Linux/Windows × PHP 8.4/8.5 jobs passed the portable suites, Pest, PHPStan MAX, and core model. Both Linux jobs additionally passed eight core fork checks and five file adapter POSIX groups. The latter include six concurrent workers performing 600 protected increments, cleanup failure mapping, fork isolation, stale directory-cache avoidance and literal backslash names. Each core model run performed 100,000 operations, 163,793 comparisons and 1,218 fenced grants with no mismatch.

| Module | Native/Pest cases | Pest assertions | Statement coverage | Strict detected mutations |
| --- | ---: | ---: | ---: | ---: |
| Core | 42/42 | 323 | 182/187 (97.33%) | 229/251 (91.24%) |
| Staged file adapter | 11/11 | 95 | 41/44 (93.18%) | 63/67 (94.03%) |

Both quality jobs passed the enforced exact 90% floors. Core merged 11 process reports; file adapter merged 19. There were no unclassified execution errors, invalid mutants or timeouts in the final run. All 22 surviving core mutants and four file adapter mutants remain in the denominator. Core survivors include unasserted numeric exception codes, native sleep conversion/failure boundaries, defensive identity and expiry-index checks that can be behavior-equivalent or performance-only under the declared invariants, unsupported integer width, PID failure and fencing counter exhaustion. File survivors concern rare constructor/PID failure paths and separator normalization. These are residual limitations, not automatically excluded or assumed equivalent. The audit measures PHP statement coverage, not exhaustive branch/path coverage.

The adapter uses the existing independently audited file-lock revision `585d6ec1b2d97f91aa090fcff8872dce2dbc1a80` and stable Clock 2.0.0. The native package was not modified or independently rerun in this audit: its earlier verified branch CI is 47325238756 and mutation audit 47325238757. Redis adapter dependency commit `c954648` pins the same reviewed production core (`2e88bd0`); its separate integration run 47893911148, driver run 47893911172 and mutation run 47893911128 all passed, including 216 network scenarios excluding coverage repeats, native short-write 4/4, 150/161 PHP lines and 205/214 PHP mutations plus 20/20 targeted Lua mutations. The core quality follow-ups did not change production files. Stable releases of Lock and the adapter modules are not claimed. Existing deployment constraints remain; no unsupported distributed guarantees or CQRS migration is implied.


## Lock contract unification (2026-12-10)

Native File Lock now uses the core `Componenta\Lock\LockMode` directly and deletes its duplicate enum. The staged adapter forwards this same mode without translation. The verified native revision is `d5953f583d26922b4d496f2a65ce2b27d81d7f2e`, [native CI](https://github.com/componenta/file-lock/actions/runs/48581496874). The adapter's future File Lock constraint is provisionally `^2.0`; only the generated integration manifest supplies an explicit local path fixture. No package is published or merged. Existing native/adapter contract suites and independent quality denominators remain in place. Adapter compatibility and mutation CI passed ([contracts](https://github.com/componenta/lock/actions/runs/48582056980), [quality](https://github.com/componenta/lock/actions/runs/48582056998)); native strict cross-platform mutation audit passed (408/434).


## Keyed file manager consolidation (2026-12-10)

The former staged module has been moved into the existing File Lock library at `48d6693c2be2a7b62a700c0459632097a38c1bf2`, branch `refactor/unify-lock-contracts`. Its two production classes, 11 portable contracts and five POSIX diagnostics now run in the unified file package. The public manager is `Componenta\Stdlib\FileLockManager`; the previous package and namespace are not retained. The [destination CI](https://github.com/componenta/file-lock/actions/runs/48586067790) passed all four Linux/Windows × PHP 8.4/8.5 configurations: 92 Linux and 58 Windows contracts, 92 Pest tests / 447 assertions on Linux, PHPStan MAX, combined process coverage 355/368 (96.47%). The destination [full cross-platform mutation audit](https://github.com/componenta/file-lock/actions/runs/48586067651) is pending. No new release or main-branch integration is authorized.

The old `integration/file-lock` tree and module-specific CI/quality branches are deleted on this branch. Core-only coverage, mutation denominator, fork checks and model remain unchanged; their new CI is independently verified. All file-specific quality checks now live at their implementation owner. No source file under the Lock core's `src/` has changed in this consolidation.

The core-only [compatibility CI](https://github.com/componenta/lock/actions/runs/48586631278) and [quality audit](https://github.com/componenta/lock/actions/runs/48586631258) at `526fb23957dcb8e3bf16db3864233509261d6527` passed: all four PHP/OS combinations, 42 tests / 323 assertions, 182/187 statement lines (97.33%), 229/251 strict mutations (91.24%), eight fork checks and the independent 100,000-operation model. The relocated [File Lock mutation audit](https://github.com/componenta/file-lock/actions/runs/48586067651) passed 469/499 (93.99%). A Git tree comparison confirms that all 21 former module files are removed from the Lock branch and its core production source is unchanged. The former adapter does not have a separate current quality denominator: its tests and source are included in File Lock.

## Shared key validation

The existing string key contract is unchanged. Its implementation moves from MemoryLockManager into public `LockKey::validate()`, owned by Lock. Existing manager boundary tests remain the acceptance oracle. File Lock and Redis managers will consume the same validator on the exact unreleased core revision. No normalization, new restriction, TTL unification or additional manager interface is introduced. This is behavior-preserving refactoring, not a new RED/GREEN feature claim. A provisional next-minor dependency (^1.1) is required by the consumers; no package version has been published.

## Lock / Clock consolidation

RED at `175858dd959d20a0a3ef1c9ed23baa9944f6dd02` ([run](https://github.com/componenta/lock/actions/runs/48644896469)): 42 existing cases passed and the new real Clock integration case failed on the old closure constructor. The managers now use the shared typed Clock interfaces and `MonotonicReading::validate(..., integerOnly: true)` at the Lock-specific exception boundary. Read and accept remain separate so MemoryLockManager checks its process identity after a potentially forking source call, before committing any sample. Existing integer TTL, capacity, fencing, ownership and high-water rules are unchanged. Only the sleep capability changes its unit to the shared microsecond contract: ceil a positive remaining nanosecond request, remeasure and reject admission at expiry. No local native sleep implementation, clock alias or compatibility constructor. New tests verify submicrosecond interruption, exact observed budget boundary and high-water retention after invalid float ticks. Test-only closures implement the shared typed interfaces and preserve existing timeline expectations. The mutation harness loads only the installed audited Clock dependency from an explicit source path; it does not point back to unmutated Lock sources. No new release. Downstream File Lock, Redis and CQRS fixture updates remain required after the core checks pass.

## Shared Clock fixture alignment

The candidate CI and quality matrices pin Clock `728700c39c9524abb3e13b954aab1b21bdd35151` instead of `a38d77b335c76c4e27f77c6f4878c23879b45717` to exercise shared raw-reading validation and the integer fast path. Source guards, contract checks and mutation settings are retained. Historical results remain attached to their original revisions. Acceptance of this combination requires a successful new CI run; no release is authorized.
