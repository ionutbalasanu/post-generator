# Tests (Posts Generator)

## CountMicroMarkerTest (unit)

Testează numărarea deterministă a markerului `MICRO:` pentru value_gate.

```bash
# Din rădăcina plugin-ului
php -d display_errors=1 tests/CountMicroMarkerTest.php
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
