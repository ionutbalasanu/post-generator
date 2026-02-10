# Flow-ul actual și prompturile – Posts Generator

## 1. Flow-ul pe pași (pipeline)

### Cum intră un articol în pipeline

- **Programat (cron):** zilnic la ora din setări rulează `pg_daily_plan`. Pentru fiecare slot al zilei se alege o categorie, se ia un topic din Topic Bank (nefolosit recent, pentru acea categorie) și se creează un **run** cu `topic_id` + `scheduled_at`. Primul pas (`build_brief`) e programat cu 1 oră înainte de slot.
- **Manual („Generează acum”):** utilizatorul trimite **subject** + opțional category, format, scheduleAt. Se creează un run cu `custom_subject` (fără topic_id). `build_brief` rulează imediat; pașii următori sunt lansați la fiecare **poll** (când UI-ul cere GET `/runs/:id`), până la `done` sau `failed`.

### Ordinea pașilor (Steps.php)

| # | Step | Ce face |
|---|------|--------|
| 1 | **build_brief** | Din **subject** (topic seed sau custom) + category/format din topic sau payload → classifier de intent (STEP_BY_STEP_GUIDE, LISTICLE, PROBLEM_CAUSE_SOLUTION, COMPARISON_DECISION, Q_AND_A, MYTH_VS_REALITY), layout din `layout_profiles.json`, secțiuni din `section_library`, risk_flags. Generează brief JSON: title, subtitle, angle, audience, format, intent, structure_plan (3–7 H2 unice), optional_modules, component_budget, target_word_count, tldr_points, micro_scenarios, image_query, keywords, hook_variants, faq, table. Anti-template: Jaccard pe outline fingerprint; dacă prea similar → re-prompt cu alt intent. |
| 2 | **write_draft** | Din brief + layout_profile, section_set, intent instructions, voice snippets (DB), blacklist. Generează articol HTML complet (H1, H2, paragrafe, liste, ai-card pentru TL;DR/warning, opțional FAQ/details). Conținut salvat în **payload**; **post WordPress nu e creat încă**. După generare: DOM post-processor (`normalize_html_contract`) dacă `enable_dom_postprocess` e true. |
| 3 | **edit_pass** | Rescriere pentru ton uman, Facebook-native: intro scurt (max_intro_words), propoziții <25 cuvinte, păstrare structură dinamică (intent), lexicon de categorie (termeni interzise), voice snippets, blacklist fraze, coherence_fix_issues dacă există. Actualizează `payload.content`. |
| 4 | **fact_safety** | **Condițional:** dacă `pg_fact_safety_mode` = 'on', verifică regex: studii/statistici fără `[Sursa:]`, claims medicale absolute (vindecă, garantat, detox). Dacă găsește → un singur pass LLM „fix only problematic sentences”, apoi continuă. Altfel skip. |
| 5 | **safety_rewrite** | **Condițional:** dacă există `risk_flags` sau reguli din `dangerous-rules.json` (ex. bleach+vinegar, spray pe dispozitive) sau claims medicale. Verifică și context „warning” (nu flag dacă textul avertizează împotriva amestecului). Dacă sunt probleme → LLM corectează doar propozițiile problematice; opțional injectează un singur callout de siguranță după TL;DR. |
| 6 | **qa_gate** | Validare: număr cuvinte (min), TL;DR (dacă strict_facebook_mode), intro lungime, coerență (un singur H1, un singur TL;DR, fără topic drift), dangerous-rules, blacklist, lexicon, risky_claims, fact_safety (studiu fără sursă, procente, medical), listicle promise count, voice mix (tu/voi), repetiții, style budget (headings max, liste max, paragraph ratio). Opțional: LLM QA (hallucination_risk). Dacă **fail**: retry fact_safety (o dată), sau retry coherence → edit_pass (o dată), sau **edit_fix** (până la 2 încercări); după epuizare → status `failed`. |
| 7 | **edit_fix** | Rulează doar după ce qa_gate a eșuat și `enable_repair_loop` e true; primește `payload.qa_issues`. Prompt: „Fix ONLY these issues”, păstrează HTML contract. După edit_fix se șterg steps_done pentru qa_gate, edit_fix, safety_rewrite, fact_safety și se programează din nou **qa_gate**. |
| 8 | **seo_social** | Generează Social Pack (title_seo, meta_description, og_title, og_description, fb_post_variants, slug) din titlu, subtitle, TL;DR/intro, H2-uri și eșantion body (până la 1200 caractere). Salvează în payload; dacă există deja `wp_post_id`, scrie și în meta pe post. |
| 9 | **media** | Query pentru imagine din brief (`image_query`) sau fallback pe categorie; Pexels search → imagine atașată la post. Dacă post nu există încă, URL salvat în payload pentru **schedule_wp**. |
| 10 | **schedule_wp** | **Aici se creează postul WordPress:** `wp_insert_post` cu titlu, `payload.content`, status `future`, `scheduled_at`. Apoi: categorie, slug (din social_pack), titlu (SEO sau OG după setare), meta-uri Social Pack, eventual featured image din payload. |
| 11 | **facebook_post** | UTM pe link, alegere variantă FB (rotație sau prima), post pe pagină. |
| 12 | **collect_insights** | Preia insights de la Facebook, salvează, marchează run `done` și topic „used”. |

După fiecare pas reușit se programează următorul pas (Action Scheduler / wp_cron). În Docker, pașii sunt executați la **poll** (GET run), nu strict de cron.

---

## 2. Cum este „creat” articolul – prompturile

### 2.1 build_brief (definirea articolului)

**Input:** `subject` (fie `topic.seed`, fie `custom_subject`), `category` și `format` din topic sau payload. Intentul e clasificat cu `classify_intent()` (euristici pe subject + category + listicle cap).

**Prompt (esență):**
```
Create a short editorial brief (JSON only) for a Romanian blog post.
Subject: {subject}
Category: {category}. Format: {format}. Audience: public larg RO, practic.
Intent layout: {intent}.
{intent_instructions}

ANTI-TEMPLATE RULES:
- Do NOT use the same headings as a template. Every article must have UNIQUE, topic-specific H2 titles.
- FORBIDDEN fixed headings: do NOT always include 'Pași', 'Mini-checklist', 'Greșeli frecvente'… Only include if genuinely relevant.
- The article must NOT follow a predictable template. Vary the number of sections (3-7), the depth, and the approach.
- Include 2-4 topic-specific micro-scenarios or examples embedded naturally in sections.

Modules allowed: {article_modules}. Max styled cards: {component_budget}.
Return ONLY valid JSON with keys: title (55-80 chars), subtitle, angle, audience, format, intent, structure_plan (3-7 unique H2s), optional_modules, component_budget, target_word_count, risk_flags, tldr_points, micro_scenarios, image_query, keywords, hook_variants[, faq][, table].
No markdown, no explanation, only JSON.
```

**Ce primește modelul:** Subject, category, format, intent (STEP_BY_STEP_GUIDE etc.), instrucțiuni de layout per intent, reguli anti-template, module permise, component_budget. Outline-ul e **structure_plan** (3–7 secțiuni unice), nu 6–10 cu ultimele 4 fixe.

**Ieșire:** JSON → `payload.brief`; folosit la write_draft, edit_pass, media, schedule_wp. Se salvează și layout_profile, section_set, intent, risk_flags, outline_fingerprint (pentru anti-template).

---

### 2.2 write_draft (primul draft al articolului)

**Input:** `payload.brief` (title, subtitle, angle, audience, outline, tldr_points, micro_scenarios, optional_modules, component_budget, table, faq) + section_set, layout_profile, intent, risk_flags, word_range_min/max, max_intro_words, blacklist, voice snippets (din DB), pg_ai_blacklist_phrases.

**Prompt (esență):**
- System-like: „You are a Romanian blog writer. Output ONLY HTML using allowed tags: h1, h2, h3, p, ul, ol, li, section, div, strong, em, a, table, thead, tbody, tr, th, td, details, summary. No markdown, no inline styles.”
- Content model: blocks (paragraph, heading, list, table, callout, faq). Callout doar pentru SAFETY/warning sau checklist (max unul de fiecare). FAQ cu `<details>`; restul conținut ca `<ul>`, `<ol>`, `<table>`.
- „Write a full blog post in Romanian, 2nd person singular (tu). Angle: {angle}. Audience: {audience}. Format: {format}.” + style_hint din layout_profile (person, tone, bullet_density, sentence_max_words) + outline_rules.
- Intent-specific: `get_intent_writing_instructions(intent)`.
- HUMAN-FIRST: paragrafe naturale, nu „Iată X…”, nu template headings, 5–8 micro-detalii, anti-hallucination (fără statistici inventate, fără amestecuri periculoase).
- STRUCTURE: `<article class="pg-article">`, H1, subtitle, H2 sections = outline, length word_min–word_max, intro max N.
- STYLED COMPONENTS: TL;DR card, warning card (dacă risk), FAQ details (dacă 3+ Q&A), comparison table (dacă brief.table), checklist (doar procedural).
- Listicle: dacă titlul promite „N idei/sfaturi”, secțiune H2 cu N elemente.
- Keywords, VOICE TONE (snippets din DB), FORBIDDEN AI PHRASES (blacklist), blacklist fraze.

**Ieșire:** HTML → `payload.content`. Apoi `normalize_html_contract()` dacă enable_dom_postprocess. **Post WP nu e creat aici.**

---

### 2.3 edit_pass (rescriere Facebook-native)

**Input:** `payload.content` curent + brief (format, title pentru listicle promise), category, section_set, max_intro_words, word_min, blacklist, lexicon (disallowed_terms), component_budget, intent, coherence_fix_issues (dacă există), voice snippets.

**Prompt:** Reguli 1–11: ton uman, max N carduri, scurtează doar intro, propoziții <25 cuvinte, păstrează structura (nu adăuga secțiuni template), păstrează clase ai-card/ai-faq, atenție inline, fără sfaturi medicale periculoase, coerență (un topic, un H1, un TL;DR), editorial cleanup (fără „Te asigur”, „În acest articol”, headings unice). Dacă coherence_issues: „FIX THESE COHERENCE ISSUES: …”. HTML contract + blacklist + lexicon + voice. „Return ONLY the full HTML content” + separator + întregul HTML.

**Ieșire:** HTML actualizat în `payload.content`; coherence_fix_issues șters. Următor pas: **fact_safety**.

---

### 2.4 fact_safety (pass fact-safety, condițional)

**Input:** `payload.content`. Setări: `pg_fact_safety_mode`, `pg_forbid_stats_without_source`.

**Logică:** Regex pe text: studii/cercetători fără `[Sursa:]`, procente fără sursă, vindecă/tratează/garantat/detox, tratament sigur. Dacă nu e nicio problemă → skip. Dacă sunt → un singur apel LLM:

**Prompt:** „You are a fact-safety editor for a Romanian lifestyle blog. Fix ONLY the problematic sentences — do NOT rewrite the entire article. Issues found: {issues}. Rules: remove/soften statistics and study claims without [Sursa:], replace with 'poate', 'în general', 'de obicei'; for medical add 'Consultă un specialist…'; keep HTML structure. Return ONLY the full HTML.”

**Ieșire:** Conținut corectat în payload; următor pas: **safety_rewrite**.

---

### 2.5 safety_rewrite (condițional)

**Input:** `payload.content`, `payload.risk_flags`, `assets/dangerous-rules.json`, setărea `enable_safety_rewrite`.

**Logică:** Reguli hard (bleach+vinegar/ammonia, medical claims, spray pe dispozitive, kids blue light etc.); excepție: dacă match-ul e în context de avertizare („Nu amesteca…”), nu se flaghează. Dacă există risk_entities în body, se poate injecta un callout de siguranță.

**Prompt:** „You are a safety editor for a Romanian blog. Fix ONLY the problematic sentences. Issues detected: {issues}. Rules: remove/soften dangerous chemical combinations, replace medical claims with cautious language, electronics: spray on cloth then wipe, kids: blue light → lumină caldă. [Optional] Add ONE short safety callout after TL;DR: <section data-pg=\"callout\" data-kind=\"warning\">… Keep HTML structure. Return ONLY the full HTML.“

**Ieșire:** Conținut actualizat; următor pas: **qa_gate**.

---

### 2.6 qa_gate (validare)

Nu e un prompt de generare; rulează validări pe `payload.content` și (opțional) un mic LLM QA pentru hallucination_risk.

**Validări:** safety relevance (warning block vs risk entity), style/structure (empty headings, max headings, max lists, paragraph ratio), coherence (H1 unic, TL;DR unic, topic drift), dangerous-rules, word_count, TL;DR (strict mode), intro words, blacklist, lexicon, risky_claims, fact_safety (studiu fără sursă, stat fără sursă, medical absolute), listicle promise count, voice mix, repetiții, specificity (soft). Opțional: `enable_llm_qa` → JSON cu ok, issues, hallucination_risk, unsafe_bits.

**La fail:**  
- Doar fact_safety issues → retry **fact_safety** (o dată).  
- Doar coherence → retry **edit_pass** cu coherence_fix_issues (o dată).  
- Altfel, dacă `enable_repair_loop` și fix_attempts < 2 → **edit_fix** cu qa_issues.  
- După 2 edit_fix eșuate sau alte tipuri de issue → status **failed**.

---

### 2.7 edit_fix (reparare după QA fail)

**Input:** `payload.content`, `payload.qa_issues` (lista de obiecte cu message/type).

**Prompt:** „Fix ONLY these issues in this Romanian blog post. Keep HTML. Do not rewrite everything. HTML CONTRACT: … Voice: 2nd person (tu). [If safety issue] SAFETY: soften or remove unsafe claims. LEXICON: category + disallowed terms. Issues to fix: {issues_text}. Return ONLY the full HTML.“

După edit_fix se șterg steps_done pentru qa_gate, edit_fix, safety_rewrite, fact_safety și se programează din nou **qa_gate**.

---

### 2.8 seo_social (Social Pack)

**Input:** Titlu (din post sau payload), conținut (strip tags), subtitle din brief, H2-uri (regex), eșantion body (până la 1200 caractere: 800 început + 400 final dacă e lung). Context: „Title: … Subtitle: … TL;DR / intro: … H2 sections: … Body sample: …”.

**Prompt (strict_facebook_mode + OpenAI):**  
„Generate a Social Pack (JSON only) for this Romanian blog post. Return ONLY valid JSON with keys: title_seo, meta_description, og_title, og_description, fb_post_variants (array of exactly 3 strings), slug. Rules: title_seo 55-65 chars; meta_description 140-160 chars; og_title: benefit + context + constraint; og_description 1-2 sentences; fb_post_variants: 3 short messages, no like/share/comment; slug: 6-8 words max, Romanian without diacritics, hyphenated.“ + context.

**Ieșire:** Salvat în payload (social_pack, fb_variants) și în meta pe post dacă post_id există. Următor: **media**.

---

## 3. Rezumat

- **Flow:** build_brief → write_draft → edit_pass → fact_safety → safety_rewrite → qa_gate → [edit_fix → qa_gate]* → seo_social → media → schedule_wp → facebook_post → collect_insights.
- **Post WordPress** e creat în **schedule_wp** (nu în write_draft); până atunci conținutul e doar în `payload.content`.
- **Brief-ul** include intent (clasificat), layout_profile, section_set, structure_plan dinamic (3–7 H2), optional_modules, risk_flags, anti-template (Jaccard pe outline).
- **Prompturile** folosesc: system/rol (write_draft, edit_pass, fact_safety, safety_rewrite, edit_fix), category/format/angle/audience, intent instructions, voice snippets, blacklist, lexicon, coherence_fix_issues și qa_issues pentru retry-uri.
