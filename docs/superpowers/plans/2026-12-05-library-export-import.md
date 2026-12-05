# Library export / import Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let each user download their library as JSON or CSV from Settings and import either file back into any account, skipping what is already there.

**Architecture:** One in-memory *library document* (the JSON shape from the spec, as a PHP array) sits in the middle. `ExportLibrary` builds it from the database. `LibraryCsv` converts it to and from CSV. `ImportLibrary` writes a document into a user's library and returns an `ImportReport`. A settings controller streams downloads and runs imports inside the request.

**Tech Stack:** Laravel 13, PHP 8.4, Pest, Blade + Tailwind, MariaDB.

**Spec:** [docs/superpowers/specs/2026-12-05-library-export-import-design.md](../specs/2026-12-05-library-export-import-design.md)

## Global Constraints

- The JSON top level is `"format": "gekophetweb-library"`, `"version": 1`, plus `exported_at`, `series`, `items`. Field names are exactly as in the spec's example.
- CSV: UTF-8 with a BOM, comma-separated, header row, columns in this order: `category, sub_category, ownership, barcode, name, name_romanized, name_english, languages, genres, publisher, release_date, series, series_romanized, series_english, volume, artist, platform, added_at`. Multi-values are joined with `; `.
- Shared things are referenced by name or code, never by id. Categories are never created by an import.
- Import never updates or deletes an existing row, never touches another user's rows, and makes no HTTP calls (`Http::preventStrayRequests()` stays on in tests).
- One DB transaction per item. Upload limit is 10 MB (`max:10240`).
- Excluded from export: `series_suggestion`, `synced_at`, ids, scan batches, API logs, shares, keys, identities, and publisher logo files.
- Run tests with `docker compose -f docker-compose.test.yml run --rm test php vendor/bin/pest --compact <filter>`, and Pint with `docker compose -f docker-compose.test.yml run --rm test php vendor/bin/pint --dirty --format agent`.
- Commit on `feature/library-export-import`, following `.ai/skills/committing-and-pushing/SKILL.md`. No AI attribution trailer.

## Review Focus

1. **Japanese titles in Excel:** export writes a BOM, and import strips it, so the first header is still `category`. Owned by Task 2.
2. **Titles containing `,`, `"` or a newline** survive a CSV round trip. Owned by Task 2.
3. **The same barcode twice inside one file,** or the same file imported twice: the duplicate is skipped and counted, never a unique-constraint crash. Owned by Task 3.
4. **A spreadsheet-edited CSV:**
   - An empty `ownership` means owned.
   - An unparsable `release_date` or unknown `ownership` is a row error, and the other rows still import.

   Owned by Tasks 2 and 3.
5. **Importing user A's file into user B:**
   - Nothing links to A's series.
   - An existing series of B's with the same name *is* reused.

   Owned by Task 3.

---

### Task 1: Export the library document

**Files:**
- Create: `app/Actions/Library/ExportLibrary.php`
- Test: `tests/Feature/Library/ExportLibraryTest.php`

**Interfaces:**
- Produces:
  - `ExportLibrary::document(User $user): array`, which returns the spec's JSON shape.
  - `ExportLibrary::FORMAT = 'gekophetweb-library'`.
  - `ExportLibrary::VERSION = 1`.
- Shape details that later tasks rely on:
  - A name block (`publisher`, `artist`, series `artist`/`publisher`) is `['name','name_romanized','name_english']` or `null`. An item's `artist` block also has `languages` (codes).
  - An item has `category` (top-level slug) and `sub_category` (slug or null).
  - `ownership` is the enum value.
  - `release_date` is `Y-m-d` or null.
  - `series` is a key like `s1`, or null. The key matches an entry in `series`.
  - `volume` and `volume_manual` come from `book_details`, and `platform` is the platform name or null.
  - `added_at` is ISO-8601 `created_at`.
  - A series volume has `volume_number`, `volume_sort` (float), `edition`, `title`, `isbns` (array or null) and `release_date`.

- [ ] **Step 1: Write the failing tests**
  - `it('exports a book with its series, volumes, details, languages and genres')`: seed `CatalogueSeeder`. Create a manga for the user with a publisher, a `ja` language, a genre, an artist in `bookDetail` (volume `3`, `volume_manual` true) and a series with one `SeriesVolume` (`isbns` `['9784000000001']`). Assert `document()['items'][0]` has `category` `books`, `sub_category` `manga`, `languages` `['ja']`, `volume` `'3'`, `volume_manual` true and `series` `'s1'`. Assert `document()['series'][0]['key']` is `'s1'` and `volumes[0]['isbns']` is `['9784000000001']`.
  - `it('exports wishlist items, music artists and game platforms')`: assert `ownership` is `'wishlist'`, a music item's `artist.name` is set, and a game item's `platform` is the platform name.
  - `it('exports only the signed-in user\'s items and series')`: another user's object and series are absent.
  - `it('leaves out ids, sync state and series suggestions')`: `json_encode($doc)` doesn't contain the keys `id`, `user_id`, `series_suggestion` or `synced_at`.

- [ ] **Step 2: Run them and see them fail.** Run with `--filter=ExportLibraryTest`. Expected: FAIL, class `ExportLibrary` not found.

- [ ] **Step 3: Implement `ExportLibrary::document(User $user): array`.** Use one eager-loaded query: `ownedBy($user)` with `category, subCategory, publisher, languages, genres, bookDetail.artist.languages, musicDetail.artist.languages, gameDetail.platform, serie`. Order by `id`. Series are the user's own series (`Series::ownedBy`) with `artist, publisher, volumes`, ordered by `id`. Assign keys `s1…sN` in that order. Include every series the user has, even ones with no items, so a restore keeps their volume lists.

- [ ] **Step 4: Run the tests and see them pass.**

- [ ] **Step 5: Commit** with the message `Build a library export document of a user's items and series`.

### Task 2: CSV writer and reader

**Files:**
- Create: `app/Support/Library/LibraryCsv.php`
- Create: `app/Support/Library/InvalidLibraryFile.php` (an exception, extending `RuntimeException`)
- Test: `tests/Feature/Library/LibraryCsvTest.php`

**Interfaces:**
- Consumes: the document shape from Task 1.
- Produces:
  - `LibraryCsv::write(array $document, $handle): void` writes the BOM, the header and one row per item to a stream resource.
  - `LibraryCsv::read(string $contents): array` returns a document: `series` holds one entry per distinct series name (keys `csv1…`, no volumes), and each item gets an extra `'_ref' => 'row N'` (N is the line number in the file, header = 1).
  - `LibraryCsv::COLUMNS` holds the column list from Global Constraints.
  - `read()` throws `InvalidLibraryFile` when the header has no `name` or `category` column.

- [ ] **Step 1: Write the failing tests**
  - `it('writes a BOM, the header and one row per item')`: the output starts with `"\u{FEFF}category,sub_category,ownership,"`.
  - `it('writes category, sub-category and language names, and joins multi-values with "; "')`: for a `ja` + `en` item, the `languages` cell is `Japanese; English` (names from the seeder), and `category` is `Books`.
  - `it('round-trips titles containing commas, quotes and newlines')`: `read(write(doc))` gives back the item name `'A, "B"\nC'`.
  - `it('reads a file with or without a BOM')`: both give `items[0]['category']` `'Books'`.
  - `it('turns series columns into one series entry per name')`: two rows with series `ベルセルク` give one `series` entry, and both items point to its key. Its `name_romanized` / `name_english` come from the first row that has them.
  - `it('numbers items by row')`: the second data row has `_ref` `'row 3'`.
  - `it('rejects a file without name and category columns')`: expect `InvalidLibraryFile`.

- [ ] **Step 2: Run them and see them fail.** Run with `--filter=LibraryCsvTest`.

- [ ] **Step 3: Implement it** with `fputcsv` / `fgetcsv` on `php://temp` so quoting is native. `read()` keeps cell values as raw strings, and resolving category and language names is Task 3's job. Empty cells become `null`. `languages` and `genres` are split on `;` and trimmed. The publisher and artist cells become name blocks `['name' => $cell, 'name_romanized' => null, 'name_english' => null]`. `volume_manual` is `true` when `volume` is set.

- [ ] **Step 4: Run the tests and see them pass.**

- [ ] **Step 5: Commit** with the message `Write and read the library as CSV`.

### Task 3: Import a library document

**Files:**
- Create: `app/Actions/Library/ImportLibrary.php`
- Create: `app/Support/Library/ImportReport.php`
- Test: `tests/Feature/Library/ImportLibraryTest.php`

**Interfaces:**
- Consumes:
  - `ExportLibrary::document()` (Task 1) to build round-trip inputs.
  - `LibraryCsv::read()` (Task 2).
  - `VolumeNumber::parse()`, `Text::key()`, `Text::isLatin()` (existing).
- Produces:
  - `ImportLibrary::handle(User $user, array $document): ImportReport`.
  - `ImportLibrary::fromJson(string $contents): array` validates `format`/`version`, adds `'_ref' => 'item N'` (1-based) to each item, and throws `InvalidLibraryFile` on bad JSON or an unknown format/version.
  - `ImportReport` is a final readonly class: `int $added`, `int $skipped`, `list<string> $errors` (e.g. `'row 88: unknown category "Comics"'`), plus `summary(): string` that returns `'312 added, 4 skipped (already there), 1 error'`.

**Rules** (from the spec, exact):
- **Category:** matched by slug or by name, case-insensitive, among top-level categories. The sub-category is matched the same way, among that category's children. Unknown means a row error.
- **Language:** matched by code or name, case-insensitive. Unknown means a row error. An item needs at least one language, otherwise it's a row error.
- **Ownership:** empty means `owned`. Any other value outside the enum is a row error.
- **`release_date`:** `Y-m-d` or empty. Anything else is a row error.
- **`name`:** required. An empty `name_romanized` becomes `name`, with `name_romanized_auto = true`.
- **Publisher, artist, platform:** `firstOrCreate` by `name`. A created publisher or artist gets its `name_romanized` / `name_english` from the block, else `name` with `name_romanized_auto = true`. An artist's `languages` are attached only when the artist is created.
- **Genre:** `firstOrCreate(['category_id' => top-level id, 'name' => …])`.
- **Series:** resolved once per file key, among the user's series only, by trying in turn:
  1. matching `external_source` + `external_id` when both are set;
  2. a `Text::key` match on `name` / `name_romanized` / `name_english`, the same as `LinkSeries::findByName`;
  3. creating it, with `external_source` / `external_id` from the file or null, its artist and publisher by the rules above, and its `volumes` from the file only when it was created here.

  An item's `series` key missing from the file's `series` is a row error.
- **Duplicates:** an item with a barcode is skipped when the user already has that barcode. This includes one added earlier in the same import. An item without a barcode is skipped when the user has an object with the same `category_id`, `name`, `serie_id` and `bookDetail.volume`.
- **Details** by category kind:
  - Books get a `bookDetail` (artist, `volume`, `volume_sort` from `VolumeNumber::parse`, `volume_manual`).
  - Music gets a `musicDetail` (artist).
  - Games get a `gameDetail` (platform).
- `created_at` is set from `added_at` when it's present.
- No jobs are dispatched and no HTTP calls are made.

- [ ] **Step 1: Write the failing tests**
  - `it('restores a JSON export into another account')`: export user A (fixture as in Task 1), then `handle(userB, fromJson(json_encode(doc)))`. B's `ExportLibrary::document()` equals A's, ignoring `exported_at`, `added_at` and the series keys. Report: `added` equals A's item count, `errors` is `[]`.
  - `it('skips everything when the same file is imported twice')`: second report `added` is 0, `skipped` is N, and the object count doesn't change.
  - `it('skips a barcode that appears twice in one file')`: `added` is 1, `skipped` is 1.
  - `it('skips an item without barcode that matches category, name, series and volume')`.
  - `it('never changes an existing item')`: B already has the barcode with name `Mine`. After the import the name is still `Mine`.
  - `it('reports bad rows and imports the rest')`: a CSV with an unknown category, an empty name, ownership `lent`, release_date `3/4/2001` and an unknown language, plus one valid row. Report: `added` is 1, and 5 errors each starting with its `row N:`.
  - `it('treats an empty ownership as owned')`.
  - `it('reuses the importing user\'s series of the same name, never another user\'s')`: A and B both have series `ベルセルク`. Importing A's file into B links to B's series, and A's series is unchanged.
  - `it('adds series volumes only to a series it created')`: B's existing series keeps its own volume list.
  - `it('matches publishers, artists, platforms and genres by name instead of duplicating them')`: an existing `Publisher` named `集英社` keeps a count of 1.
  - `it('falls back to the original name for a missing romanization')`: `name_romanized` equals `name` and `name_romanized_auto` is true.
  - `it('stores CSV volumes as set by hand')`: `bookDetail.volume_manual` is true.
  - `it('keeps the added date')`: `created_at` equals `added_at`.
  - `it('rejects JSON of another format or version')`: `fromJson('{"format":"x","version":1}')` and version `2` both throw `InvalidLibraryFile`.

- [ ] **Step 2: Run them and see them fail.** Run with `--filter=ImportLibraryTest`.

- [ ] **Step 3: Implement `ImportReport`, then `ImportLibrary`.** Resolve each item into a validated set of ids first and collect errors without touching the DB, except for the `firstOrCreate` lookups. Then write the item in `DB::transaction`. Cache categories, languages and series per call, not per row.

- [ ] **Step 4: Run the tests and see them pass,** then run the whole suite.

- [ ] **Step 5: Commit** with the message `Import a library export into a user's library, skipping what is there`.

### Task 4: Settings page, routes and docs

**Files:**
- Create: `app/Http/Controllers/Settings/LibraryTransferController.php`
- Create: `resources/views/settings/library.blade.php`
- Modify: `routes/web.php` (next to the other `settings/*` routes)
- Modify: `resources/views/components/settings-layout.blade.php`. Add `['settings.library', 'settings.library', 'Export & import', null]` after the Shared links entry.
- Modify: `.ai/guidelines/physical-library.md`. Add a short "Export / import" section with the file formats, the skip-never-overwrite rule, and that import makes no external calls.
- Test: `tests/Feature/Settings/LibraryTransferTest.php`

**Interfaces:**
- Consumes: `ExportLibrary::document`, `LibraryCsv::write`, `LibraryCsv::read`, `ImportLibrary::fromJson`, `ImportLibrary::handle`, `ImportReport::summary`, `InvalidLibraryFile`.
- Produces these routes, all inside the authenticated group:
  - `GET settings/library` → `settings.library` (`edit`)
  - `GET settings/library/export/{format}` → `settings.library.export` (`export`; `format` is `json|csv` through `whereIn`)
  - `POST settings/library/import` → `settings.library.import` (`import`; `throttle:10,1`)

- [ ] **Step 1: Write the failing tests**
  - `it('shows the export and import page')`: the response contains `Export & import`, both export links, and the line that the JSON file is the full backup.
  - `it('downloads the library as JSON')`: `Content-Disposition` has `library-2026-12-05.json` (freeze time). Decoded `format` is `gekophetweb-library`.
  - `it('downloads the library as CSV')`: the filename ends `.csv` and the streamed content starts with the BOM + `category`.
  - `it('imports an uploaded JSON file and shows the summary')`: `UploadedFile::fake()->createWithContent('library.json', …)`. Redirects to `settings.library` with session `status` `'2 added, 0 skipped (already there), 0 errors'`, and session `import_errors` `[]`.
  - `it('imports an uploaded CSV file')`.
  - `it('rejects a file that is not a library export')`: a `.txt`, malformed JSON and a CSV without headers. Each gives a session error on `file` and leaves the object count unchanged.
  - `it('rejects files over 10 MB')`.
  - `it('needs a signed-in user')`: guests are redirected to `login`.

- [ ] **Step 2: Run them and see them fail.** Run with `--filter=LibraryTransferTest`.

- [ ] **Step 3: Implement it.**
  - Validation: `file` is `required|file|max:10240|mimetypes:application/json,text/plain,text/csv,application/csv`, and the extension is `json` or `csv`.
  - The extension picks `fromJson` or `LibraryCsv::read`. `InvalidLibraryFile` becomes a validation error on `file`.
  - Export uses `response()->streamDownload`.
  - The view follows `settings/shares.blade.php`: an intro line, the two export buttons (JSON labelled "Full backup", CSV labelled "Spreadsheet / other apps"), the upload form, and after an import the status plus the list of `import_errors`.

- [ ] **Step 4: Run the tests and Pint, and check the page by hand** at <http://localhost:8000/settings/library> on the dev stack. Export, then import the same file. Expected: everything is skipped.

- [ ] **Step 5: Commit** with the message `Add export and import of the library to Settings`.
