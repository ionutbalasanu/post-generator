# Raport: Functionarea aplicatiei Posts Generator (Onboarding pentru programatori noi)

Documentul explica implementarea curenta a plugin-ului `posts-generator`, cu accent pe ce trebuie sa stie un developer nou ca sa poata:
- rula/debug-ui rapid,
- intelege fluxul de candidati si run-uri,
- identifica unde se blocheaza pipeline-ul,
- modifica in siguranta comportamentul.

---

## 0) Primii 30 de minute (quick-start tehnic)

1. Citeste in ordinea asta:
   - `posts-generator.php`
   - `includes/Bootstrap.php`
   - `includes/Rest/Routes.php`
   - `includes/Queue/Steps.php`
   - `includes/Queue/Scheduler.php`
2. Verifica meniul admin (`Posts Generator`) si paginile React din `admin-ui/src/pages`.
3. Pentru topic pool:
   - `Signal Sources` -> adaugi RSS,
   - `Fetch now` (scrie in `pg_signals`),
   - `Build candidates now` (scrie in `pg_topics`).
4. Ruleaza un articol manual din `Autopilot` si urmareste logurile in `Jurnal`.

---

## 1) Puncte de intrare si bootstrap

### 1.1 Plugin entry
- Fisier: `posts-generator.php`
- Leaga:
  - `plugins_loaded` -> `Bootstrap::init()`
  - activation hook -> `Bootstrap::activate()`
  - deactivation hook -> `Bootstrap::deactivate()`

### 1.2 Ce face `Bootstrap::init()`
- Incarca clasele principale (DB, Settings, TopicBank, Steps, REST Controllers, Signals etc.).
- Incarca Action Scheduler daca exista in vendor.
- Ruleaza:
  - `DB::maybe_install()`
  - `Capabilities::ensure()`
  - `Settings::init()`
  - `TopicBank::enforce_category_schema()`
  - `Logger::init()`, `Admin::init()`, `OpenGraph::init()`, `Rest\Routes::init()`
- Inregistreaza AJAX batch (`wp_ajax_posts_generator_generate_batch`).
- Porneste scheduler-ul (`Queue\Scheduler::init()`).
- Incarca WP-CLI commands (`includes/CLI.php`) cand WP-CLI este disponibil.

### 1.3 Ce face `Bootstrap::activate()`
- Instaleaza/actualizeaza DB.
- Seteaza default settings.
- Aplica schema canonica de categorii (`TopicBank::enforce_category_schema(true)`).
- Seed pentru surse RSS default (`SignalSourcesRepository::seed_defaults_if_empty()`).
- Programeaza joburi recurente (daily plan, backfill, fingerprint backfill, autopilot refresh, fetch/build candidates).

### 1.4 `Bootstrap::deactivate()`
- Opreste joburile scheduler-ului (`Queue\Scheduler::unschedule_all()`).

---

## 2) Modelul de date (DB)

Fisier: `includes/DB.php` (prefix `wp_pg_`)

Tabele importante:
- `pg_topics` - pool candidati (title/seed, category, score, status, used_at, kind/source/meta)
- `pg_runs` - executii pipeline (un run = un articol)
- `pg_signals` - semnale extrase din RSS/Atom
- `pg_signal_sources` - surse RSS gestionate din UI
- `pg_fingerprints` - simhash pentru unicitate (title/headings/intro/full)
- `pg_post_map` - mapare run <-> wp_post <-> fb_post
- `pg_voice` - snippets de voce
- `analytics_daily` - metrici zilnice

Observatie: `payload` din `pg_runs` este starea reala a pipeline-ului (brief, content, attempts, flags, `_in_progress`, `steps_done`, token budget etc.).

---

## 3) Schema de categorii (critic)

Fisier: `includes/TopicBank.php`

Plugin-ul foloseste schema canonica fixa de 14 slug-uri:
- top-level: `actualitate`, `politica`, `economie`, `tehnologie`, `sport`, `cultura`, `travel`, `sanatate-lifestyle`, `casa-living`, `ghiduri`
- subcategorii pentru `casa-living`: `curatenie`, `organizare`, `retete`, `gradinarit`

`TopicBank::enforce_category_schema()`:
- creeaza/actualizeaza termenii canonici,
- forteaza ierarhia,
- curata duplicate de forma `slug-2`, `slug-3`,
- muta posturile de pe duplicate pe termenul canonic,
- normalizeaza `settings.categories` si `pg_category_fallback`.

---

## 4) Fluxul de candidati (RSS -> signals -> topics)

### 4.1 Surse RSS
- Repo: `includes/Signals/SignalSourcesRepository.php`
- UI: `admin-ui/src/pages/SignalSources.js`
- REST:
  - `GET/POST /signals/sources`
  - `POST /signals/sources/add`
  - `PATCH/DELETE /signals/sources/:id`

### 4.2 Preluare semnale
- Clasa: `includes/SignalFetcher.php`
- `SignalFetcher::fetch_all()`:
  - citeste sursele active,
  - fetch RSS/Atom,
  - parse item-uri,
  - upsert in `pg_signals` prin hash,
  - update status per sursa (`last_fetch_at`, `last_status`, `last_error`).

### 4.3 Construire candidati
- Clasa: `includes/Signals/TopicForge.php`
- `TopicForge::forge_from_signals()`:
  - ia semnale noi,
  - genereaza 1-3 candidati/semnal,
  - clasifica categoria cu `CategoryClassifier::classify(...)`,
  - aplica fallback category cand confidence este slab,
  - calculeaza score,
  - insereaza in `pg_topics` (`TopicsRepository::insert_candidate`).

### 4.4 Picking candidat
- Clasa: `includes/Signals/TopicPicker.php`
- `TopicPicker::pick()`:
  - prioritizeaza score,
  - evita titluri prea similare cu `used` recent,
  - fallback pe primul dupa score daca toate sunt similare.

---

## 5) Run lifecycle (manual, batch, scheduled)

### 5.1 Manual: Genereaza (1)
UI: `Autopilot` (`admin-ui/src/pages/Autopilot.js`)

- `POST /runs` cu `subject` optional.
- Fara `subject` -> `step_choose_topic` alege din pool.
- Cu `subject` -> `step_choose_topic` marcheaza topic custom.
- Frontend face polling pe `POST /runs/:id/advance`.
- Dupa refresh/schimbare pagina in admin, `admin-ui/src/app.js` face auto-discovery la run-uri `pending` (`GET /runs?status=pending`, la 4s) si reia automat `advance` pentru run-ul activ.

### 5.2 Manual: Genereaza din candidat ales
- `POST /runs/create-from-candidate` cu `candidate_id`
- Run porneste din `build_spec`.

### 5.3 Batch: Genereaza (3)
- AJAX action: `posts_generator_generate_batch`
- Backend: `RunsController::ajax_generate_batch()`:
  - lock cu transient `pg_batch_in_progress`,
  - pentru fiecare run: pick candidat + create run + `run_to_completion(...)`.

### 5.4 Scheduled (cron)
- `Scheduler::run_daily_plan()` + `Scheduler::run_backfill_plan()`
- Creeaza run-uri `mode=scheduled` din TopicPicker.
- Planifica `build_spec` inainte de slot, apoi chain-uieste pasii.

### 5.5 Oprire run
- `POST /runs/:id/cancel` sau CLI `wp posts-generator cancel-run <id>`
- status devine `cancelled`, `_in_progress` este sters.

---

## 6) Pipeline-ul de pasi (`Steps`) - V1 vs V2

Fisier: `includes/Queue/Steps.php`

### 6.1 Feature flag pipeline
- Setare: `pg_pipeline_version` (`v1` / `v2`).
- Install nou: default `v2`.
- Upgrade vechi: daca setarea lipsea, este pin-uit automat pe `v1` (backward compatibility).
- Fiecare run primeste `payload.pipeline_version` la creare.

### 6.2 V2 step order (fail-fast + excerpt-first)
1. `step_choose_topic`
2. `build_spec`
3. `build_brief`
4. `prewrite_gate`
5. `source_pack` (fetch + extract text din URL-urile din candidat)
6. `fact_pack` (JSON factual ancorat pe surse)
7. `research_pack` (in news mode nu face web search; consuma source/fact pack)
8. `write_excerpt`
9. `excerpt_gate`
10. `expand_draft`
11. `value_precheck`
12. `value_gate`
13. `qa_gate`
14. `edit_fix` (la fail)
15. `uniqueness_gate`
16. `seo_social`
17. `media`
18. `schedule_wp`
19. `facebook_post`
20. `collect_insights`

Note:
- `edit_pass` este optional in V2 (`pg_enable_edit_pass_v2=true`) si ruleaza doar dupa `value_precheck` PASS.
- Daca `pg_enable_edit_pass_v2=false`, pasul este eliminat efectiv din traseul run-ului.

### 6.3 Guard-uri cheie in V2
- **Brief title guard** (`build_brief` + `prewrite_gate`):
  - compara `brief.title` cu topic/candidate title (trigram Jaccard),
  - la similaritate sub prag: respinge titlul din brief si foloseste titlul ancorat,
  - seteaza `payload.brief_title_rejected=true`, `payload.title_source='candidate'`.

- **prewrite_gate** (deterministic, ieftin):
  - detecteaza tokeni off-topic pe categorie,
  - verifica keyword coverage minima din subiect,
  - verifica TL;DR cu termene numerice neancorate,
  - la primul fail: regenereaza brief o singura data,
  - la al doilea fail: `needs_manual_review` cu reasons in `error` + payload.

- **safe_mode** (cand research lipseste):
  - activat cand `enable_research_pack=false`, breaker open sau `source_pack` nu livreaza surse,
  - prompturile interzic claims numerice/legale, entitati concrete neancorate, SPV,
  - validatoarele blocheaza claim-urile concrete neancorate.

- **source-first (news mode)**:
  - `source_pack` extrage text din `topic_payload.source_urls` (max `pg_news_max_sources`), cu cache transient (12h),
  - daca `pg_news_require_sources=true` si nu exista surse valide -> `needs_manual_review`,
  - `fact_pack` comprima in JSON factual (`bullet_facts`, `timeline`, `numbers`, `unknowns`) si valideaza ancorarea numerelor in surse.

- **excerpt-first**:
  - `write_excerpt` produce 200-350 cuvinte cu markeri:
    - `<!--PG:TLDR-->`
    - `<!--PG:LIMITATIONS-->`
    - `<!--PG:MICRO-->`
  - `excerpt_gate` valideaza topic alignment, markeri, specific claims, value rubric.
  - doar la PASS se executa `expand_draft`.

- **value_precheck**:
  - ruleaza imediat dupa draft pentru check structural ieftin,
  - daca fail -> direct `edit_fix` (fara `edit_pass`).

- **value_gate**:
  - foloseste `ValueGateHelper` (content integrity, specific claims, repetition),
  - in `content_mode=news` impune 600-900 cuvinte + sectiune `Surse` + minim un link-sursa prezent in HTML,
  - logheaza coduri de fail explicite,
  - dupa max retries -> `needs_manual_review`.

- **edit_fix marker-based**:
  - cauta sectiuni dupa markeri (`<!--PG:LIMITATIONS-->`, `<!--PG:MICRO-->`), nu dupa heading text fragil,
  - daca markerii lipsesc, ii insereaza deterministic.

### 6.4 Token budget pe run
- payload:
  - `token_spent_total`
  - `token_spent_by_step`
  - `token_last_step`
  - `budget`
- setari:
  - `pg_token_budget_total`
  - `pg_stop_on_budget_exceed`
- daca bugetul este depasit si `stop_on_exceed=true` -> run merge in `needs_manual_review` cu `budget_exceeded`.

### 6.5 Invariante runtime
- `TERMINAL_STATUSES`: `done`, `failed`, `blocked`, `needs_manual_review`, `cancelled`.
- Nu se ruleaza pasi pentru run terminal.
- Lock per pas + `_in_progress` raman active.

---

## 7) Scheduler / cron jobs

Fisier: `includes/Queue/Scheduler.php`

Hook-uri principale:
- `pg_daily_plan`
- `pg_backfill_plan`
- `pg_fingerprint_backfill`
- `pg_autopilot_refresh`
- `pg_fetch_signals`
- `pg_build_candidates`
- `pg_run_step`

Comportament:
- Daca Action Scheduler este disponibil, il foloseste pentru taskuri recurente/single action.
- Fallback pe `wp_cron` cand Action Scheduler nu este disponibil.
- Manual polling (`/runs/:id/advance`) ramane functional chiar daca loopback cron este problematic.
- Run-urile create de scheduler mostenesc `payload.pipeline_version` si ruleaza V1/V2 conform setarii run-ului.
- Daca `payload.content_mode=news`, scheduler ruleaza acelasi lant source-first (`source_pack` -> `fact_pack`) si pentru run-uri programate.
- In practica:
  - run-urile manuale pot continua cat timp ai admin-ul deschis (polling global in React),
  - run-urile strict cron depind de executia cron/action scheduler (daca loopback e blocat, ele pot ramane in asteptare).

---

## 8) Interfata admin (React)

Entry:
- meniu WP: `Posts Generator`
- root: `#pg-admin-root`
- bundle: `admin-ui/build/index.js`
- config injectat: `window.pgAdmin` (restUrl, nonce, ajaxUrl, batchNonce, timezone, categories etc.)

Pagini importante:
- `Panou` (`Dashboard.js`): run-uri pending, stop, lista `needs_manual_review`, retry din `build_spec`
- `Autopilot` (`Autopilot.js`): generate 1 / 3 / from selected candidate
- `Topic Pool` (`Candidates.js`): list candidati, block/unblock, generate direct
- `Signal Sources` (`SignalSources.js`): CRUD surse RSS + fetch/build

`RunProgress` afiseaza acum si:
- pipeline version,
- safe mode + reason,
- token total + token per step,
- budget status,
- ultimele issue-uri.

Resume global in UI:
- `admin-ui/src/app.js` mentine un `activeRunInfo` global.
- Daca nu exista run activ in state, aplica auto-discovery periodic pe `/runs?status=pending`.
- Pentru run-uri `pending` manuale (sau fara `scheduled_at`), UI trimite `POST /runs/:id/advance` la interval fix, indiferent de pagina curenta din admin.

---

## 9) REST API (harta scurta)

Rute in `includes/Rest/Controllers/*` + registru in `includes/Rest/Routes.php`.

- Runs:
  - `GET/POST /runs`
  - `GET /runs/:id`
  - `POST /runs/:id/advance`
  - `POST /runs/create-from-candidate`
  - `POST /runs/:id/retry`
  - `GET /runs/:id/debug`
  - `POST /runs/:id/cancel`

- Signals:
  - `GET /signals`
  - `POST /signals/fetch`
  - `GET/POST /signals/sources`
  - `POST /signals/sources/add`
  - `PATCH/DELETE /signals/sources/:id`

- Autopilot:
  - `POST /autopilot/refresh`
  - `POST /autopilot/fetch-signals`
  - `POST /autopilot/build-candidates`

- Topics:
  - `GET/POST/PUT /topics`
  - `POST /topics/:id/block`
  - `POST /topics/:id/unblock`
  - `POST /topics/import-default` (implementat real; raspuns: `imported`, `skipped`, `total`)

- Settings/Stats/Logs/Facebook/Track:
  - `/settings`, `/reset-similarity`, `/title-stats`
  - `/stats/*`, `/logs`, `/facebook/*`, `/track`

### 9.1 Debug endpoint (`GET /runs/:id/debug`)
Expune pentru troubleshooting:
- `pipeline_version`, `safe_mode`, `safe_mode_reason`, breaker state,
- `gate_results` + `validator_results`,
- attempt counters,
- lock state + `_in_progress` + age,
- token spend pe run/step,
- `source_pack_ok`, `sources_used`, `cache_hits`, `extracted_chars_total`,
- `source_pack_errors`, `fact_pack_stats`, `fact_pack_issues`,
- `budget`,
- recent logs + `last_relevant_log`.

---

## 10) CLI util pentru debug

Fisier: `includes/CLI.php`

Comenzi utile:
- `wp posts-generator cancel-run <run_id>`
- `wp posts-generator fix-category-hierarchy`
- `wp posts-generator delete-plugin-categories [--reset-settings] [--yes]`
- `wp posts-generator classify-category "Titlu"`
- `wp posts-generator check-utf8 [--limit=50]`
- `wp posts-generator reset-similarity`
- `wp posts-generator show-title-stats`
- `wp posts-generator reset-research-breaker`
- `wp posts-generator show-run-budget <run_id>`

---

## 11) Invariante de respectat cand modifici codul

1. Nu rula pasi daca statusul este terminal.
2. Nu elimina guard-urile `_in_progress` / lock fara alternativa sigura.
3. Nu introduce categorii noi fara update complet in TopicBank + Settings + classifier + UI.
4. Pastreaza clar semantica `next step`, `mark_step_done`, retry/fail.
5. Pentru `schedule_wp`, pastreaza fallback-urile anti-stuck.

---

## 12) Debug playbook rapid

### 12.1 Nu apar candidati noi
1. Verifica surse active in `Signal Sources`.
2. Ruleaza `Fetch now`.
3. Ruleaza `Build candidates now`.
4. Verifica `Jurnal` pentru `signal_fetch` si `topic_forge`.
5. Verifica in DB: `pg_signals` si `pg_topics`.

### 12.2 Toti candidatii intra in putine categorii
- Verifica:
  - allowed categories (schema canonica),
  - fallback `pg_category_fallback`,
  - logica de confidence/fallback din `CategoryClassifier`,
  - keyword map.

### 12.3 Run-ul pare blocat
- UI polling ruleaza pe `advance` (un pas/call).
- Verifica `run.status`, `run.step`, `payload._in_progress`, `updated_at`.
- Verifica `GET /runs/:id/debug`:
  - `gate_results.prewrite_gate` (off-topic + keyword coverage),
  - `gate_results.excerpt_gate` (alignment/claims/value rubric),
  - `gate_results.value_precheck` (de ce a sarit `edit_pass`),
  - `gate_results.value_gate` (validator failures),
  - `attempt_counters`, `lock_state`, `recent_logs`, `token_spent_by_step`.
- In `content_mode=news`, verifica explicit:
  - `source_pack_ok` + `source_pack_errors`,
  - `sources_used` si `extracted_chars_total` (daca sunt 0, run-ul nu are evidenta),
  - `fact_pack_stats` / `fact_pack_issues` (de ex. `NUMBER_NOT_ANCHORED:*`).
- Daca `_in_progress` este stale peste TTL, controller-ul aplica recovery:
  - curata markerul stale,
  - elibereaza lock,
  - seteaza flag `recovered_from_stuck`.
- Foloseste `cancel-run` daca este necesar.

### 12.6 "S-a oprit dupa refresh"
1. Verifica in `Jurnal` daca mai apar linii `advance called`.
2. Verifica in Network (admin) apeluri periodice catre:
   - `GET /runs?status=pending`
   - `POST /runs/:id/advance`
3. Daca nu apar, verifica build-ul React curent (`admin-ui/build/index.js`) si cache browser (hard refresh).
4. Daca apar dar nu avanseaza:
   - verifica `GET /runs/:id/debug` pentru lock/in_progress stale,
   - verifica daca run-ul a intrat intr-un status terminal.

### 12.4 Run intra in `needs_manual_review`
- Cauta in `run.error` codul de fail (`source_pack_missing_sources`, `fact_pack_invalid`, `prewrite_gate_failed`, `excerpt_gate_max_retries_exceeded`, `value_gate_max_retries_exceeded`, `budget_exceeded` etc.).
- Verifica `payload.last_issues` si `payload.qa.reasons`.
- Daca e fail de claims in safe mode, verifica statusul research breaker si sursele din research pack.

### 12.5 Token burn mare
- Verifica `token_spent_total` si `token_spent_by_step` in debug.
- Verifica daca run-ul a intrat pe retry loops (`attempt_counters`).
- Verifica daca `pg_enable_edit_pass_v2` este activat; in V2 implicit ar trebui sa fie oprit.

---

## 13) Legacy / de revizuit

- `POST /topics/import-default` nu mai este placeholder:
  - importa real din `assets/default-topics.json`,
  - raspunde cu `imported`, `skipped`, `total`.
- Exista cod legacy TopicBank/manual ideas, dar fluxul de productie ramane signals-first (`SignalFetcher` + `TopicForge` + `TopicPicker`) + source-first in V2 (`source_pack` + `fact_pack`).

---

## 14) Fisiere-cheie (index de orientare)

- Entry/bootstrap:
  - `posts-generator.php`
  - `includes/Bootstrap.php`

- Core runtime:
  - `includes/Queue/Steps.php`
  - `includes/Queue/Scheduler.php`
  - `includes/Queue/RunRepository.php`
  - `includes/Queue/PrewriteGateHelper.php`
  - `includes/Queue/SectionMarkerHelper.php`
  - `includes/Queue/ValueGateHelper.php`
  - `includes/Evidence/SourcePack.php`
  - `includes/Evidence/FactPack.php`
  - `includes/Text.php`

- Candidates/signals:
  - `includes/SignalFetcher.php`
  - `includes/Signals/TopicForge.php`
  - `includes/Signals/TopicPicker.php`
  - `includes/Signals/TopicsRepository.php`
  - `includes/Signals/SignalSourcesRepository.php`
  - `includes/CategoryClassifier.php`
  - `includes/TopicBank.php`

- API:
  - `includes/Rest/Routes.php`
  - `includes/Rest/Controllers/*.php`

- UI:
  - `admin-ui/src/app.js`
  - `admin-ui/src/pages/Autopilot.js`
  - `admin-ui/src/pages/Candidates.js`
  - `admin-ui/src/pages/SignalSources.js`
  - `admin-ui/src/pages/Dashboard.js`
  - `admin-ui/src/components/RunProgress.js`

---

Documentul este aliniat la implementarea curenta. Pentru schimbari viitoare, actualizeaza intai sectiunile 3 (categorii), 4 (candidati), 6 (pipeline), 7 (scheduler), 9 (REST) si 12 (debug playbook).
