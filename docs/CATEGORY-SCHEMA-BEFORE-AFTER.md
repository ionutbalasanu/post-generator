# Categorii extinse + clasificare automată — BEFORE / AFTER

## Ce s-a schimbat

### 1. Schema de categorii

**BEFORE:** Plugin-ul avea 4 categorii fixe (curatenie, organizare, retete, gradinarit), toate top-level. Topic-urile RSS erau puse în aceste categorii (random/default curatenie).

**AFTER:**
- **Top-level (max ~10):** actualitate, politica, economie, tehnologie, sport, cultura, travel, sanatate-lifestyle, casa-living, ghiduri.
- **Subcategorii sub casa-living:** curatenie, organizare, retete, gradinarit (parent = casa-living).
- Setări: `categories` = lista de slug-uri active (implicit cei 14 de mai sus); `pg_category_fallback` = 'actualitate' când încrederea e mică.

### 2. Unde se scrie categoria

| Locație | BEFORE | AFTER |
|--------|--------|--------|
| **Settings** | `categories` = [curatenie, organizare, retete, gradinarit] | `categories` = listă extinsă; nou: `pg_category_fallback` |
| **Topic/Candidate (DB)** | category setat din LLM `category_suggested` sau default curatenie | category = rezultat **CategoryClassifier::classify**(title, link, allowed) |
| **Run payload** | category din request sau prima din listă la "auto" | category = candidat/topic sau reclasificat dacă lipsește; la schedule_wp = **CategoryClassifier** pe title |
| **WP post (publish)** | CategoryResolver (doar cele 4 + casa-intretinere) | **CategoryClassifier** cu lista din Settings; term WP pentru orice slug din listă |

### 3. Fișiere atinse

- **Noi:** `includes/CategoryClassifier.php` — clasificare heuristică + opțional OpenAI; `docs/CATEGORY-SCHEMA-BEFORE-AFTER.md`.
- **Modificate:**
  - `includes/Settings.php` — default `categories` extins, `pg_category_fallback`.
  - `includes/Bootstrap.php` — `require_once CategoryClassifier.php`.
  - `includes/TopicBank.php` — `ensure_categories_exist()` creează termeni WP pentru toate slug-urile din Settings, casa-living ca parent pentru cele 4.
  - `includes/CandidateBuilder.php` — la build din semnale: categoria vine din **CategoryClassifier::classify**(title, link, allowed), nu din LLM category_suggested.
  - `includes/Queue/RunRepository.php` — la `create_from_candidate`, dacă candidatul nu are category, se apelează **CategoryClassifier::classify** pe title/seed.
  - `includes/Queue/Steps.php` — `step_schedule_wp`: rezolvare categorie cu **CategoryClassifier** (nu CategoryResolver); `step_choose_topic`: category = candidat['category']; specificity/build_specificity_targets: fallback generic pentru categorii non–template-driven; `category_to_image_query` / `fallback_image_query`: mapări pentru noile slug-uri.
  - `includes/Signals/TopicsRepository.php` — `get_pickable_candidates()` returnează și `category`, `kind`, `source`.
  - `includes/CLI.php` — comandă `wp posts-generator classify-category [titluri...]` pentru testare.
  - `admin-ui/src/pages/Candidates.js` — coloana Categorie cu **SelectControl** pentru editare categorie per candidat; opțiuni din `config.categories`.

### 4. Template-driven (Casa & Living)

- **Template-driven** (prompturi/lexicon specifice) rămân **doar** pentru: curatenie, organizare, retete, gradinarit.
- Pentru alte categorii: fără lexicon categoria-specific, specificity_targets folosesc un set generic; intent/pași rămân derivați din subiect.

### 5. Siguranță / fallback

- Dacă încrederea clasificatorului e sub prag → slug = `pg_category_fallback` (implicit **actualitate**).
- La publish WP se folosește slug-ul rezolvat; dacă termul nu există, se loghează warning (nu se creează automat în schedule_wp).

### 6. Validare / test

- **CLI:** `wp posts-generator classify-category` (fără arg = 4 titluri exemplu); cu args = titluri de clasificat.
- Exemple așteptate: „Ghid bilete Untold 2026” → cultura; „Politica de bagaje WizzAir” → travel; „Mircea Lucescu…” → sport; „Romsilva câștigă…” → actualitate (sau politica).

### 7. Compatibilitate

- **DB:** nicio schimbare de schemă; `pg_topics.category` rămâne varchar(64).
- Instalări existente: păstrează `categories` din opțiuni (ex. doar cele 4); pot adăuga manual în setări noile slug-uri. La activate, `ensure_categories_exist()` creează doar termenii pentru schema canonică; **casa-living** este creat ca parent și cele 4 (curatenie, organizare, retete, gradinarit) sunt create/actualizate ca subcategorii (nu top-level).

### 8. Reparare ierarhie (categorii vechi ca „principale”)

- **Problema:** Dacă curatenie, organizare, retete, gradinarit apar ca categorii principale (top-level) în WordPress, în loc de subcategorii ale casa-living.
- **Soluție:** Rulează `wp posts-generator fix-category-hierarchy`. Comanda rulează `TopicBank::ensure_categories_exist()`: creează casa-living dacă lipsește, apoi mută orice termen existent cu slug din cele 4 sub parentul casa-living.
- **Alternativ:** `wp posts-generator delete-plugin-categories --recreate --yes` șterge toate termenii plugin-ului și recreează schema corectă.

### 9. Cod vechi eliminat

- **CategoryResolver** este deprecat; nu mai este încărcat în Bootstrap. Toată rezolvarea de categorie se face prin **CategoryClassifier**.
- Fallback-ul implicit pentru „categorie lipsă” este **pg_category_fallback** (implicit `actualitate`), nu `curatenie`.
