# Style Profiles & Anti-Template Memory

## Overview

The Posts Generator plugin now uses **style profiles** and **phrase memory** to reduce content templating and increase variety across articles.

---

## 1. Style Profiles (`assets/style_profiles.json`)

### What are style profiles?

Style profiles are distinct editorial "voices" that define how an article is structured and written. Each profile specifies:

- **intro_style**: How to open the article (scenario, question, surprising fact, etc.)
- **rhetorical_moves**: Logical flow patterns (problem → cause → solution, etc.)
- **section_moves**: How to structure each H2 section
- **closing_style**: How to end the article
- **banned_moves**: Anti-patterns to avoid (e.g., "Iată X moduri", "Pas 1, Pas 2")
- **density**: Content density settings (lists: low/medium/high, examples, sentence length)

### Available profiles (12 total):

1. **conversational_case** — Relatable scenarios, concrete to abstract
2. **problem_solver** — Validates problem, explains root cause, actionable solutions
3. **myth_buster** — Challenges common beliefs, presents reality with nuance
4. **comparison_guide** — Trade-offs and decision framework, balanced pros/cons
5. **procedural_flow** — Step-by-step in narrative prose, not bare lists
6. **explainer_qa** — Layered answers (simple → nuanced), anticipates follow-ups
7. **seasonal_practical** — Timely/contextual advice, urgency and prep steps
8. **troubleshoot_diagnostic** — Symptom → Cause → Test → Fix
9. **minimal_zen** — Simple, direct, no fluff
10. **investigative_deep** — Mystery/curiosity hook, layers of information
11. **rapid_tips** — Quick wins, front-loaded value, self-contained tips
12. **contextual_local** — Romanian context (climate, availability, habits)

---

## 2. Style History Memory (`pg_style_history`)

### Where is it stored?

- **Option name**: `pg_style_history` (WordPress option)
- **Type**: Ring buffer (array of objects)
- **Max size**: `pg_style_history_size` (default: 20)
- **Format**: Each entry is `{ "style_profile_id": "...", "timestamp": "..." }`

### How is it used?

**In `build_brief` (Steps.php):**
1. Loads all 12 style profiles from `assets/style_profiles.json`.
2. Counts usage frequency of each profile in recent history (last 20 articles).
3. Filters out profiles used too often (ratio > `pg_style_repeat_threshold`, default 0.35).
4. Selects a profile deterministically based on subject + category + intent (avoiding recent repeats).
5. Saves `style_profile_id` and full `style_profile` object in `payload`.

**In `schedule_wp` (Steps.php):**
- When the WordPress post is successfully created and scheduled, records the `style_profile_id` in `pg_style_history`.
- This ensures the profile is marked as "used" for future anti-repetition logic.

---

## 3. Phrase Memory (`extract_recent_phrases()`)

### What is it?

A lightweight anti-template guard that extracts frequently repeated 3-5 word phrases from the last 10 completed articles.

### How does it work?

1. **Extraction**: Queries the last 10 runs from the `runs` table with `payload.content`.
2. **Tokenization**: Strips HTML, lowercases, extracts all 3-5 word phrases.
3. **Frequency count**: Returns top 15 phrases that repeat at least twice.
4. **Injection**: In `build_brief`, these phrases are added to `brief['anti_template_negatives']` and fed to the LLM with: "AVOID these overused phrases/moves: …".

### Where is it used?

- **In `build_brief`**: Calls `extract_recent_phrases()` and merges with intent-specific avoid list.
- **In `write_draft`**: Anti-template negatives are injected into the prompt as forbidden phrases.

---

## 4. New Brief Keys (safe additions)

`build_brief` now adds these keys to the brief JSON (existing steps can ignore if not present):

- **`opening_device`**: One of 6 types (scenario, question, surprising_fact, direct_problem, comparison, myth_statement). Biased by intent.
- **`specificity_targets`**: Array of 5-8 concrete things to mention (derived from `research_pack.key_facts` or category defaults).
- **`anti_template_negatives`**: Array of 8-15 phrases/moves to avoid (recent phrases + intent-specific).

---

## 5. Integration with `write_draft`

### Style profile instructions

**Position**: After intent-specific layout instructions, before HUMAN-FIRST WRITING.

**Format**:
```
STYLE PROFILE — CONVERSATIONAL_CASE:
- Intro: Start with a relatable scenario or mini-story…
- Rhetorical moves: Build from concrete to abstract; Use 'de exemplu'…
- Section moves: Each section starts with WHY it matters…
- Closing: Short practical takeaway (2 sentences max).
- DO NOT: Starting with 'Iată X moduri…'; Generic headings…
- Density: lists=low, examples=high, sentence_len=mixed
```

### Research grounding

**Position**: After style profile, before HUMAN-FIRST WRITING.

**Format**:
```
RESEARCH GROUNDING — Use these factual details (no citation, at least 6 points):
- Facts: … | … | …
- DO: … ; …
- DON'T: … ; …
- Misconceptions: … ; …
- Scenario ideas: … ; …
- Safety notes: … ; …
CRITICAL: Do NOT invent statistics or cite fake numbers.
```

### Anti-template negatives & specificity targets

**Position**: Within HUMAN-FIRST WRITING rules.

**Format**:
```
- AVOID these overused phrases/moves: …, …, …
- MENTION at least 4 of these specific things: …, …, …
```

---

## 6. Integration with `edit_pass`

### Rule 7 added:

**"PRESERVE STYLE PROFILE: Do NOT standardize headings or flatten rhetorical moves. The article has a specific style profile; keep its unique voice and structure."**

This prevents `edit_pass` from:
- Flattening all articles into a uniform structure
- Adding template sections
- Standardizing headings (e.g., "Pași importanți", "Sfaturi utile")
- Removing the unique rhetorical moves from the style profile

---

## 7. Disabling Style Profiles (backward compatibility)

### Setting: `enable_style_profiles` (default: `true`)

If set to `false`:
- Style profile selection is skipped in `build_brief`.
- `style_profile_id` and `style_profile` are set to `null` in payload.
- Anti-template negatives are still built (from recent phrases + intent-specific).
- Specificity targets are still built (from research_pack or category defaults).
- `write_draft` gracefully skips style profile instructions if not present.
- `schedule_wp` skips recording style profile history if disabled.

**No hard dependency**: The plugin works normally with or without style profiles enabled.

---

## 8. Settings Added

| Setting | Default | Description |
|---------|---------|-------------|
| `enable_style_profiles` | `true` | Enable/disable style profile system |
| `pg_style_history_size` | `20` | Ring buffer size for style history |
| `pg_style_repeat_threshold` | `0.35` | Max usage ratio before profile is blocked (35%) |

---

## Summary

**Style profiles** + **phrase memory** work together to:
1. **Diversify structure**: 12 distinct editorial voices with different intro/section/closing patterns.
2. **Avoid repetition**: Track recent profile usage and block overused profiles.
3. **Ground in research**: Feed `research_pack` explicitly into drafting with "at least 6 specific points" rule.
4. **Anti-template guard**: Extract and avoid repeated phrases from recent articles.
5. **Preserve uniqueness**: `edit_pass` explicitly preserves style profile moves instead of flattening.

**Result**: Less templating, more variety, better grounding in research data.
