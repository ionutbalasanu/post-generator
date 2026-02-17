# Tests (Posts Generator)

## CountMicroMarkerTest (unit)

Testează numărarea deterministă a markerului `MICRO:` pentru value_gate.

```bash
# Din rădăcina plugin-ului
php -d display_errors=1 tests/CountMicroMarkerTest.php
```

## DeterministicRepairTest (unit)

Testează reparația deterministă: `has_limitations_section` (tolerant la diacritice, ex. „Limitari”), `ensure_limitations_section` (adaugă secțiunea dacă lipsește, idempotent), `ensure_micro_details` (completează până la min MICRO:), `repair_if_needed`.

```bash
php -d display_errors=1 tests/DeterministicRepairTest.php
```

## SpecificClaimsValidatorTest (unit)

Valideaza detectia de claim-uri concrete neancorate (oras, sedinta interna, angajat, termen legal/cifre).

```bash
php -d display_errors=1 tests/SpecificClaimsValidatorTest.php
```

## ContentIntegrityValidatorTest (unit)

Valideaza detectia de finaluri trunchiate si placeholders evidente.

```bash
php -d display_errors=1 tests/ContentIntegrityValidatorTest.php
```

## RepetitionValidatorTest (unit)

Valideaza detectia paragrafelor repetitive (similaritate ridicata).

```bash
php -d display_errors=1 tests/RepetitionValidatorTest.php
```

## BriefTitleGuardAndPrewriteGateTest (unit)

Valideaza guard-ul de titlu din brief (fallback pe candidate title) si detectia prewrite gate pentru off-topic + keyword coverage minima.

```bash
php -d display_errors=1 tests/BriefTitleGuardAndPrewriteGateTest.php
```

## EditFixMarkerTargetingTest (unit)

Valideaza markerii `<!--PG:LIMITATIONS-->` / `<!--PG:MICRO-->`: inserare determinista, extractie pe marker, fallback cand lipsesc sectiunile.

```bash
php -d display_errors=1 tests/EditFixMarkerTargetingTest.php
```

## ValueGateRouteFixtureTest (fixture)

Simuleaza ruta de pipeline: cand validatorii de calitate esueaza, `value_gate` trebuie sa trimita run-ul catre `edit_fix`.

```bash
php -d display_errors=1 tests/ValueGateRouteFixtureTest.php
```

## SafeModeClaimsTest (unit)

Valideaza detectia determinista a claim-urilor interzise in safe mode (numeric/time + SPV mention).

```bash
php -d display_errors=1 tests/SafeModeClaimsTest.php
```

## BudgetHelperTest (unit)

Valideaza politica de buget token (exceeded / should_stop / remaining).

```bash
php -d display_errors=1 tests/BudgetHelperTest.php
```

## Terminal status după max retries (acceptance)

**Comportament așteptat:** Când value_gate (sau edit_fix) depășește max retries:

1. Run-ul este setat în status **needs_manual_review** (nu `blocked`).
2. Motivul este salvat (ex: `value_gate_max_retries_exceeded; last_issues=...`) în câmpul `error` al run-ului.
3. **Advance** și **run_step** (cron) nu mai execută niciun step pentru acel run: verifică `TERMINAL_STATUSES` (`done`, `failed`, `blocked`, `needs_manual_review`) și returnează fără a apela `schedule_next()`.

**Verificare manuală:** Creează un run care eșuează value_gate de 3 ori (ex: articol cu &lt; 5 MICRO:). În log ar trebui să apară o singură dată „Terminal: needs_manual_review (max retries exceeded)” și apoi „Run in terminal status=needs_manual_review; skipping (no requeue)” la orice nou apel advance/run_step pentru acel run — fără loop infinit.

**Cod relevant:**

- `Steps::TERMINAL_STATUSES`, `Steps::run_step()` (guard la început), `Steps::step_value_gate()` / `step_edit_fix()` (setare needs_manual_review + return fără schedule_next).
- `RunsController::advance()` și `run_to_completion()`: verifică status terminal înainte de a apela `Steps::run_step()`.
