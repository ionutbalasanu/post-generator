# Raport: Funcționarea aplicației Posts Generator (A–Z)

Acest document descrie **de la A la Z** cum funcționează plugin-ul WordPress **Posts Generator**, astfel încât o persoană nouă să înțeleagă tot ce se întâmplă: puncte de intrare, date, pași de procesare, interfețe și fluxuri principale.

---

## 1. Ce face aplicația (scurt)

Plugin-ul **generează articole de blog în română** (HTML) cu ajutorul **OpenAI** (brief, draft, edit, SEO), le verifică (fact-safety, siguranță, unicitate, QA), le programează ca **posturi WordPress** și opțional le postează pe **Facebook**. Articolele pot fi lansate **manual** (unul sau trei dintr-un click), **programate zilnic** (cron), sau din **CLI**. Toată logica de generare este în **pipeline-ul de pași** (Steps); fiecare „articol” este un **run** în baza de date.

---

## 2. Arhitectura generală

### 2.1 Punctul de intrare

- **Fișier principal:** `posts-generator.php`
  - Definește constante (PATH, URL, VERSION).
  - Încarcă `Bootstrap.php`.
  - La `plugins_loaded` apelează `Bootstrap::init()`.
  - La activare: `Bootstrap::activate()`; la dezactivare: `Bootstrap::deactivate()`.

### 2.2 Bootstrap (inițializare)

**Fișier:** `includes/Bootstrap.php`

- **init():**
  - Încarcă toate clasele din `includes/` (DB, Settings, TopicBank, CategoryTemplates, Steps, Rest controllers etc.) și **Action Scheduler** din `vendor/action-scheduler/` dacă există.
  - `DB::maybe_install()` – creează/actualizează tabelele.
  - `Capabilities::ensure()` – permisiuni WordPress.
  - `Settings::init()`, `Logger::init()`, `Admin::init()`, `OpenGraph::init()`.
  - **REST:** `Rest\Routes::init()` – înregistrează rutele API.
  - **AJAX:** `add_action('wp_ajax_posts_generator_generate_batch', ...)` – pentru butonul „Generează 3 articole”.
  - **Queue:** `Queue\Scheduler::init()` – cron pentru plan zilnic și pași.
  - La `init`: înregistrează scriptul **pg-analytics** (`public/analytics.js`). La `wp_enqueue_scripts`: pentru posturi singular care conțin `pg-article` în conținut se încarcă `pg-frontend.css` și se injectează variabile CSS din setări (pg_css_card_bg, pg_css_card_border, pg_css_warn_bg, pg_css_warn_border); dacă `pg_palette` e „dark”, se adaugă clasa `pg-palette-dark` pe `.pg-article`.
  - Dacă există WP-CLI: încarcă și înregistrează `CLI.php`.

- **activate():**
  - Instalează DB, setări implicite, seed Topic Bank dacă e gol, categorii, programează prima rulare zilnică (`schedule_daily_plan_if_not`), backfill plan (`schedule_backfill_plan_if_not`) și **backfill fingerprints** (`schedule_fingerprint_backfill_if_not`).

- **deactivate():**
  - Anulează toate acțiunile programate (Scheduler), inclusiv pg_fingerprint_backfill.

### 2.3 Baza de date (tabele)

**Prefix:** `wp_pg_` (ex: `wp_pg_runs`, `wp_pg_topics`). Definit în `includes/DB.php`.

| Tabel        | Rol |
|-------------|-----|
| **pg_topics** | Subiecte/idei pentru articole: seed, category, tags, status (active/blocked), last_used_at. Folosit pentru generare programată și pentru „banca de subiecte”. |
| **pg_runs**   | Un „run” = un articol în pipeline. Conține: topic_id sau custom_subject, mode (manual/scheduled), status (pending/done/failed), step (pasul curent), **payload** (JSON cu brief, content, social_pack etc.), wp_post_id, scheduled_at, cost_usd, error. |
| **pg_post_map** | Legătura run_id ↔ wp_post_id ↔ fb_post_id (pentru Facebook și statistici). |
| **pg_voice** | Snippets de „voce” folosite în prompturi (ton, exemple). |
| **pg_fingerprints** | Simhash-uri pentru unicitate: id, wp_post_id, run_id, created_at, simhash (varchar), title (text), **fp_kind** (title/headings/intro/full), **simhash64** (BIGINT UNSIGNED), len_words, lang, category_slug. Indexe: (fp_kind, simhash64), run_id, wp_post_id, created_at. Migrarea (DB VERSION 4) e idempotentă: `ensure_column` / `ensure_index` cu SHOW COLUMNS / SHOW INDEX înainte de ALTER. SimilarityStore / uniqueness_gate folosesc pg_fingerprints. |
| Alte tabele | analytics_daily. |

**Payload-ul unui run** (câmp JSON) este „starea” articolului: brief (titlu, outline, angle, tldr_points, faq), content (HTML), research_pack, optional_modules, template (dacă e template-driven), social_pack, image_query, qa_issues etc. Fiecare pas citește/actualizează payload-ul.

---

## 3. Cum intră un articol în sistem (surse de „run”)

### 3.1 Manual – un singur articol („Generează acum”)

1. **UI:** Pagina **Generează acum** (React: `admin-ui/src/pages/GenerateNow.js`).
2. Utilizatorul completează **Subiect** și **Categorie**, apoi apasă **„Pornește rularea”**.
3. **Frontend** face `POST /posts-generator/v1/runs` cu `{ subject, category, format: 'article' }` (prin `api()` care folosește `wp.apiFetch` și `restUrl` din `window.pgAdmin`).
4. **Backend:** `RunsController::create()`:
   - Validează subject.
   - `RunRepository::create(null, subject, 'manual', null)` – creează un run fără topic_id, cu custom_subject.
   - `RunRepository::update_step(run_id, 'build_brief', { category, format })` – setează pasul și payload-ul inițial.
   - Apelează `Steps::run_step(run_id, 'build_brief')` o dată (pornire imediată).
   - Răspunde cu `{ runId }`.
5. **Frontend** primește `runId`, afișează progres și face **polling** la fiecare 2 secunde: `POST /runs/{id}/advance`. Fiecare `advance` execută **un singur pas** (pasul curent din run) via `Steps::run_step()`. Când `status` devine `done` sau `failed`, polling-ul se oprește.

### 3.2 Manual – trei articole („Generează 3 articole”)

1. **UI:** Același ecran, buton **„Generează 3 articole”**.
2. **Frontend** trimite un singur request **AJAX** (nu REST): `POST admin-ajax.php` cu `action=posts_generator_generate_batch` și `nonce` (din `window.pgAdmin.batchNonce`).
3. **Backend:** `RunsController::ajax_generate_batch()`:
   - Verifică nonce și `manage_options`.
   - Verifică **transient** `pg_batch_in_progress` (lock 10 min) – dacă e setat, răspunde cu eroare.
   - Setează lock, `set_time_limit(0)`.
   - Pentru **categoria** din setări (prima): de **3 ori**:
     - Alege un **template** (rotație, fără repetare în același batch) și un **subtopic** (diferit pentru fiecare, evitând ultimele 50 folosite) via `CategoryTemplates`.
     - Creează un run cu subject = subtopic (ex: „Cina 20 min”), payload cu `template_slug`, `subtopic`, `exclude_subtopics` (celelalte două), `batch_used_templates`.
     - Apelează `create_and_run_one()` care: creează run, pune step build_brief + payload, execută **run_to_completion** (buclă advance până la done/failed).
   - Elimină lock, răspunde JSON `{ ok: true, results: [ { index, ok, post_id, title, error }, ... ] }`.
4. **Frontend** afișează progres (0/3 … 3/3) și lista de rezultate (titlu, ID post, succes/eșec).

În acest flux, **toate cele 3 articole** sunt generate **secvențial în același request** (3 run-uri, fiecare dus până la schedule_wp/collect_insights). Fiecare articol folosește **template și subtopic diferite** și în prompt primește „DO NOT cover these other subtopics: …”.

### 3.3 Programat (cron zilnic)

1. **Programare:** La activare, `Bootstrap::activate()` apelează `Queue\Scheduler::schedule_daily_plan_if_not()`. Se programează acțiunea **recurentă** `pg_daily_plan` (zilnic la ora din setări, ex. 02:30).
2. **La fiecare rulare** (`Scheduler::run_daily_plan()`):
   - Se iau **categoriile** și **posts_per_day** din setări; se construiesc **sloturi** (ex. 07:45, 12:20 în zilele lucrătoare).
   - Pentru fiecare slot: se alege o categorie (aleatoriu), se ia un **topic** din Topic Bank (`TopicBank::pick_topic_for_slot(category, today, used_topic_ids)` – preferă topic-uri nefolosite recent și **evită topic-urile deja alese în același zi**).
   - Se creează un **run** cu `topic_id` și `scheduled_at` = ora slotului, mode `scheduled`.
   - Se programează pasul **build_brief** cu 1 oră înainte de slot (`schedule_step(run_id, 'build_brief', timestamp)`).
3. **Executarea pașilor:** Fie prin **Action Scheduler** (dacă e disponibil), fie prin **wp_cron**. Hook-ul `pg_run_step` primește `(run_id, step)` și apelează `Steps::run_step(run_id, step)`. După fiecare pas reușit, `Steps::schedule_next(run_id, next_step)` programează următorul pas la timestamp potrivit (ex. imediat sau la scheduled_at pentru schedule_wp).
4. **Backfill fingerprints:** Acțiunea recurentă **pg_fingerprint_backfill** (zilnic) apelează `Steps::backfill_post_fingerprints(days, batch)`: procesează posturi din ultimele X zile (marker meta sau categorie), max 50 per rulare, și completează fingerprint-uri lipsă (title, headings, intro, full). Dacă rămân posturi de procesat, se auto-reprogramează la 5 minute (rate limit). Log: processed / remaining.

### 3.4 CLI (WP-CLI)

- **Fișier:** `includes/CLI.php`. Comenzi: **posts-generator reset-similarity** (golește pg_fingerprints și istoricul de variație); **posts-generator show-title-stats** (statistici titluri how-to); **posts-generator check-utf8** (verifică ultimele N run-uri pentru UTF-8 invalid în title/content din payload; opțiune `--limit=50`). Util pentru debug și scripturi.

---

## 4. Template-driven și subtopics (categorii: curatenie, gradinarit, organizare, retete)

Pentru aceste **patru categorii**, generarea poate fi **condusă de șabloane** (template + subtopic), pentru varietate și evitarea duplicatelor.

### 4.1 Registry-ul de template-uri

- **Fișier:** `includes/CategoryTemplates.php`
- **Conținut:** Array de **8 template-uri** (2 per categorie), fiecare cu:
  - `template_slug`, `category_slug`
  - `hook_rules` (ex: „2 propoziții max, fără «Ai pățit…», fără punctuație la început”)
  - `outline_sections` (lista ordonată de secțiuni, ex: „Obiectiv clar”, „Checklist 10–20 min”, …)
  - `mandatory_constraints`, `optional_modules` (tldr, faq, checklist etc.)
- **Pool-uri de subtopics:** Un array per categorie (min. 20), ex. curatenie: bucatarie-grasime, baie-calcar, geamuri-fara-urme, …

### 4.2 Selecția template și subtopic

- **Template:** `CategoryTemplates::pick_template_for_category($category, $exclude_slugs)`. Rotație: nu se repetă același template de două ori la rând (ultimul e salvat în opțiunea `pg_last_used_template_per_category`). La batch, `exclude_slugs` = template-urile deja alese în acel batch.
- **Subtopic:** `CategoryTemplates::pick_subtopic_for_category($category, $exclude_subtopics)`. Evită ultimele 50 folosite (opțiune `pg_last_used_subtopics_{category}`) și, la batch, celelalte două subtopics din același batch. După alegere se apelează `record_used_subtopic()`.

### 4.3 Cum se folosesc în pipeline

- În **build_brief** (Steps.php): dacă categoria e „template-driven” și există template în payload (sau se alege acum), promptul de brief include **literal** hook_rules, outline_sections, mandatory_constraints, **angle seed** (category + template_slug + subtopic + primary_keyword + unique_id) și reguli stricte (fără „Ai pățit…”, intro 2–3 propoziții). Dacă există `exclude_subtopics`, se adaugă „DO NOT cover these other subtopics: …”. Outline-ul din brief este forțat la **outline_sections** din template.
- În **write_draft**: dacă în payload există `template`, se injectează în prompt hook_rules, outline_sections și mandatory_constraints din template, plus aceleași interdicții pentru intro.

Astfel, atât generarea manuală (un articol) cât și batch-ul de 3 folosesc același mecanism: pentru categoriile template-driven se alege template + subtopic și se constrainează puternic structura și tonul.

---

## 5. Pipeline-ul de pași (Steps) – ordinea și rolul fiecăruia

**Clasă:** `includes/Queue/Steps.php`. **Constanta** `STEPS` definește ordinea:

1. **build_brief** – Generează un **brief JSON** (titlu, subtitle, angle, audience, structure_plan/outline, tldr_points, micro_scenarios, image_query, keywords, hook_variants, faq, table). Input: subject (din topic sau custom), category, format. Pentru categorii template-driven: template + subtopic + angle seed; outline = template. Intent (STEP_BY_STEP_GUIDE, LISTICLE etc.) și layout_profile (din config) pentru cazul non-template. Anti-template: verificare Jaccard pe outline; dacă prea similar, re-prompt cu alt intent. **Motor titluri:** dacă titlul LLM e prea generic (`generic_title_score`) sau se potrivește cu prefixe interzise, se aplică un pattern din **assets/title_patterns.json** (picker cu istoric 20 per categorie). Titlul final este curățat UTF-8 (`utf8_clean`). Rezultatul se salvează în **payload.brief** și în payload.
2. **research_pack** – Opțional. Dacă **circuit breaker** nu e deschis (fail rate >50% în ultimele 10 rulări → dezactivat 24h în wp_options) și `enable_research_pack` e true și există cheie OpenAI, se generează research pack (surse, key_facts etc.) în **payload.research_pack**. La orice eșec (API, JSON invalid): **payload.research_pack_status = 'failed'**, **payload.no_citations = true**; write_draft/edit_pass/edit_fix vor interzice expresii de tip „s-a demonstrat”, „studiile arată”, „conform cercetărilor” și vor folosi ton prudent („în practică”, „de obicei”). Rezultatul research (ok/fail) se înregistrează pentru circuit breaker.
3. **write_draft** – Generează **HTML-ul articolului** (conform brief, outline, layout, voice, blacklist; dacă no_citations: fără afirmații cu surse). Prompt include „Never use blacklist phrases”. După generare: **blacklist_autoclean** (înlocuiri sigure, ex. „secretul” → „trucul”/„pasul”/„ideea”), **utf8_clean** pe content și titlu; log `blacklist_autofixed=[...]` dacă s-a înlocuit ceva. Apoi ContentSanitizer, normalize_html_contract(). Conținutul în **payload.content**; postul WP nu există încă.
4. **edit_pass** – Rescriere pentru ton uman, Facebook-native; prompt cu blacklist și (dacă no_citations) fără expresii de tip studii/cercetări. După răspuns: blacklist_autoclean + utf8_clean pe content; log blacklist_autofixed dacă e cazul. Actualizează **payload.content**.
5. **fact_safety** – Condițional. Caută studii/statistici fără sursă, claims medicale. Dacă găsește, un pass LLM. Actualizează **payload.content**.
6. **safety_rewrite** – Condițional. Reguli din `assets/dangerous-rules.json`. Dacă sunt probleme, LLM corectează. Actualizează **payload.content**.
7. **qa_gate** – **Înainte de validări:** blacklist_autoclean pe conținut; dacă s-a înlocuit ceva, se salvează în payload și se loghează blacklist_autofixed=[...]. Apoi validări automate: lungime, TL;DR, un singur H1, coerență, dangerous-rules, blacklist, lexicon, fact_safety, listicle promise, voice mix etc. La **fail**: retry fact_safety (o dată), retry edit_pass pentru coherence (o dată), sau **edit_fix** (până la 2 încercări). După QA passed: următorul pas este **uniqueness_gate** (dacă nu a fost făcut încă) sau **seo_social**.
8. **edit_fix** – Reparare țintită: prompt „Fix ONLY these issues”, blacklist + (dacă no_citations) fără expresii studii/cercetări. După răspuns: blacklist_autoclean, utf8_clean. După edit_fix se reprogramează **uniqueness_gate** sau **qa_gate**.
9. **intro_headings_rewrite** – Pas „ieftin” (model economy, max_tokens redus): rescrie **titlu + 2–4 H2 + intro** (fără a schimba numărul de secțiuni), fără fraze blacklist și fără prefixe generice. Folosit ca **reparare** când uniqueness_gate eșuează. După acest pas se revine la **uniqueness_gate**.
10. **uniqueness_gate** – Verificare **multi-suprafață**: se extrag din payload titlu, headings (H2/H3), intro (~180 cuvinte), full text; pentru fiecare se calculează simhash 64-bit (stocat ca string în PHP/DB). Se iau ultimele N fingerprint-uri pe aceeași **category_slug** și **fp_kind** (title, headings, intro, full). Se calculează: min Hamming per kind, Jaccard 3-gram pe titluri, similaritate prefix titlu. Praguri (Settings): full 14, intro 12, headings 10, title 16, jaccard 0.33, prefix 0.55. **FAIL** dacă oricare condiție e încălcată. Log: passed/failed cu toate metricile. La fail: dacă attempts < max_attempts (2), se programează **intro_headings_rewrite**; la scheduled, dacă după reparări tot fail, run devine **needs_review** și se amână repararea (6–12h config); la manual, run **failed** (too_similar_after_repairs).
11. **seo_social** – Generează Social Pack (title_seo, meta_description, og_title, og_description, fb_post_variants, slug). Salvat în payload; dacă există wp_post_id, se scriu și în meta.
12. **media** – Caută imagine (Pexels) pe baza image_query; atașare la run/post.
13. **schedule_wp** – Creează postul WordPress (titlu, content UTF-8 curat, future, scheduled_at), categorie, slug, meta SEO/OG, **featured image obligatoriu** (altfel run failed). După succes: **fingerprint-uri** calculate din **postul final** (get_post), nu din payload, și salvate cu upsert_fingerprints_for_run (title, headings, intro, full); deduplicare pe run_id și wp_post_id înainte de insert. wp_post_id salvat în run și post_map.
14. **facebook_post** – UTM pe link, variantă FB, post pe pagină. fb_post_id în post_map.
15. **collect_insights** – Insights Facebook, run **done**, topic marcat „used”.

După fiecare pas reușit se apelează **schedule_next(run_id, next_step)** care face `RunRepository::update_step(run_id, next_step)` (și poate actualiza payload). Programarea în timp (când rulează următorul pas) se face prin Scheduler (Action Scheduler sau wp_cron). În fluxul **manual** (Generează acum), pașii sunt executați la fiecare **advance** (polling), deci un pas per request.

---

## 6. Setări și configurare

- **Clasă:** `includes/Settings.php`. Setările sunt stocate într-o singură opțiune WordPress (`pg_settings`). Include: categorii, ore program (weekday/weekend), posts_per_day, plan_job_time, chei API (OpenAI, Pexels, Facebook), modele OpenAI, word_range_min/max, max_intro_words, blacklist, pg_howto_title_max_ratio, pg_fact_safety_mode, enable_research_pack, enable_dom_postprocess, enable_repair_loop, pg_ai_blacklist_phrases, lexicon per categorie; **aspect frontend articole:** pg_palette (light/dark), pg_css_card_bg, pg_css_card_border, pg_css_warn_bg, pg_css_warn_border (injectate pe `.pg-article`). **Unicitate (multi-suprafață):** pg_full_min_dist_threshold (14), pg_intro_min_dist_threshold (12), pg_headings_min_dist_threshold (10), pg_title_min_dist_threshold (16), pg_title_jaccard_ngram_threshold (0.33), pg_title_prefix_threshold (0.55), pg_uniqueness_recent_compare_limit (1000), pg_uniqueness_max_attempts (2), pg_uniqueness_repair_delay_hours (8). **Backfill fingerprints:** pg_fingerprint_backfill_days (60), pg_fingerprint_backfill_batch (50). **Circuit breaker research_pack:** pg_research_breaker_window (10), pg_research_breaker_fail_ratio (0.50), pg_research_breaker_cooldown_hours (24). Alte chei: pg_style_mode, pg_optional_modules, pg_risk_entity_rules etc.
- **REST:** `GET/POST /posts-generator/v1/settings` pentru citire/salvare (SettingsController). După salvare, `TopicBank::ensure_categories_exist()` sincronizează categoriile din setări cu termenii WordPress. Paginile „Setări” și „Setări API” din admin pot fi PHP pure cu formular + fetch la aceste rute.

---

## 7. Interfața admin (React)

- **Entry:** În meniul WordPress (Posts Generator) se încarcă un div `#pg-admin-root`. Scriptul din `admin-ui/build/index.js` (generat din `admin-ui/src`) renderează aplicația React.
- **Config injectat:** `window.pgAdmin` conține: `restUrl` (ex. `/posts-generator/v1`), `nonce` (wp_rest), `ajaxUrl`, `batchNonce`, `pluginBaseUrl`, `timezone`, `config.defaultPage`, `config.categories`.
- **Rute frontend:** Layout cu navigare între pagini: Panou, Generează acum, Banca de subiecte, Voce, Program și buget, Facebook, Statistici, Jurnal. Fiecare pagină e un component (Dashboard, GenerateNow, TopicBank, Voice, ScheduleBudget, Facebook, Stats, Logs).
- **API:** `api(path, options)` din `components/Api.js` – apelează `wp.apiFetch` cu `path = restUrl + path`, deci toate requesturile merg la REST API-ul plugin-ului (cu nonce wp_rest).

---

## 8. REST API (rezumat rute)

- **Runs:** GET/POST `/runs`, GET `/runs/:id`, POST `/runs/:id/advance`, POST `/runs/:id/retry`, GET `/runs/:id/debug`.
- **Topics:** GET/POST `/topics`, GET/POST `/topics/import-default`, POST `/topics/:id/block`, POST `/topics/:id/unblock`, plus `/generate-ideas`, `/idea-categories`.
- **Settings:** GET/POST `/settings`, POST `/reset-similarity`, GET `/title-stats`.
- **Stats:** GET `/stats/overview`, `/stats/posts`, `/stats/hours`, `/stats/formats`.
- **Alte:** GET/POST `/voice`, POST `/voice/:id/toggle`; GET `/logs`; POST `/track`; POST `/facebook/test-post`, POST `/facebook/refresh-insights`.

---

## 9. Fișiere de config și resurse

- **assets/default-topics.json** – Lista de subiecte implicite; importate prin „Importă subiecte implicite” (TopicBank::seed_from_assets_merge).
- **assets/dangerous-rules.json** – Reguli pentru safety_rewrite (amestecuri periculoase, claims medicale etc.) și blacklist_defaults pentru blacklist_phrases.
- **assets/category-lexicon.json** – Termeni interziși per categorie (edit_pass, qa_gate).
- **assets/title_patterns.json** – Pattern-uri de titluri per categorie (id, category_slug, template cu placeholders, banned_prefixes); folosite în build_brief când titlul LLM e generic sau cu prefix interzis; istoric 20 pattern-uri per categorie.
- **config/layout_profiles.json**, **config/section_library.json** – Profile de layout și secțiuni pentru brief/draft.
- **assets/style_profiles.json**, **templates.json** – Profile de stil și șabloane (VariationProfile, OutlineGenerator etc.).

---

## 10. Fluxuri rezumate (pentru cine citește rapid)

| Flux | Punct intrare | Ce se întâmplă |
|------|----------------|----------------|
| **Un articol manual** | Buton „Pornește rularea” (subiect + categorie) | POST /runs → run creat, build_brief rulat o dată → UI face polling POST /runs/:id/advance la 2s → fiecare advance = un pas Steps → când status done/failed, stop. |
| **Trei articole manual** | Buton „Generează 3 articole” | AJAX admin-ajax.php action=posts_generator_generate_batch → lock → 3 run-uri create cu template+subtopic diferite, fiecare dus run_to_completion în același request → unlock → JSON results. |
| **Articole programate** | Cron zilnic pg_daily_plan | Scheduler creează N run-uri (N = posts_per_day) cu topic din Topic Bank (fără repetare topic în aceeași zi), scheduled_at = slot; programează build_brief cu 1h înainte; pașii rulează prin pg_run_step. Zilnic: pg_fingerprint_backfill completează fingerprint-uri lipsă pentru posturi vechi (batch, reschedule până la terminare). |
| **Template-driven** | build_brief (când categoria e curatenie/gradinarit/organizare/retete) | Se alege template (rotație) + subtopic (evitând ultimele 50); promptul include hook_rules, outline_sections, constraints, angle seed; outline forțat din template; la batch, exclude_subtopics în prompt. |

---

## 11. Ce să verifici dacă ceva nu merge

- **„Importă subiecte implicite” nu face nimic:** Acum ar trebui să adauge mereu subiectele lipsă (TopicBank::seed_from_assets_merge) și să returneze `imported`. Dacă tot nu vezi nimic, verifică că `assets/default-topics.json` există și are cheia `topics` (array).
- **„Generează 3 articole” nu face nimic:** Verifică nonce (batchNonce în pgAdmin), lock (transient pg_batch_in_progress – poate fi șters manual dacă a rămas blocat), și că utilizatorul are `manage_options`.
- **Run rămâne pe un pas:** Verifică logs (pg-*.log), eroare în run.error, și că Steps::run_step primește run_id și step corect. Lock-ul per run (transient pg_run_lock_{id}) poate bloca dacă un request anterior a crapat.
- **Postul nu se creează:** Ultimul pas înainte de post este **schedule_wp**; verifică că status e înainte de schedule_wp (qa_gate passed), că payload.content există, că featured image e disponibilă, și că nu există excepție la wp_insert_post (permisiuni, categorii existente).
- **Caractere invalide în titlu/conținut:** Toate titlurile și conținuturile sunt curățate cu `utf8_clean` (wp_check_invalid_utf8 + normalizare) înainte de salvare. Pentru diagnostic: `wp posts-generator check-utf8 [--limit=50]`.

---

Acest raport acoperă **de la A la Z** punctele de intrare, datele, pipeline-ul, template-urile, setările și interfața. Pentru detalii exacte de prompturi și reguli anti-template, vezi **docs/FLOW-AND-PROMPTS.md**.
