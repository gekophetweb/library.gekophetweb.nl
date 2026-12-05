# Library export / import — design

Date: 2026-12-05 · Status: draft, awaiting approval

## Intent

Each user can take their whole collection out of the app, as a backup and to avoid
lock-in, and bring it back in: into the same account, another account on this app, or
(through the CSV) any other app or spreadsheet. The export file *is* the backup.

## Goals

- **Export** the signed-in user's library from Settings as a file download, in two formats:
  - **JSON**: complete. Re-importing it into this app loses nothing that matters.
  - **CSV**: one row per item, plain columns, readable by any spreadsheet or catalogue app.
- **Import** either file from Settings, processed in the request, ending with a summary
  ("312 added, 4 skipped as already there, 1 error: row 88, unknown category").
- Re-importing a file into a library that already has those items is safe: nothing is
  duplicated or overwritten.

## Non-goals

- Importing another app's own export layout (column mapping, Goodreads/Libib presets).
  "No lock-in" is about getting out. This can be added later on the same import code.
- A whole-site/admin backup (database dump). Server backup stays an ops concern.
- Background (queued) export or import, and public-API endpoints for the phone app.
  Either can be added later without changing the file formats.
- Scheduled or e-mailed automatic backups.

## Anti-goals (would make it a failure even if it works)

- An import that overwrites or deletes anything the user already has.
- An import that touches another user's data, or that matches series across users.
- An import that calls external catalogue APIs (slow, rate-limited, and it would change
  the data being restored).
- Exporting secrets or account plumbing (API keys, tokens, share links, identities).

## Constraints from the codebase

- `objects` and `series` are per user (`user_id`). Publishers, artists, platforms,
  languages, genres and categories are shared rows. So files refer to shared things **by
  name/code, never by id**, and import matches them up again.
- Categories are admin-managed data (`categories`, with a `parent_id` for sub-categories
  and a `kind` that picks the detail table). Genres belong to a category.
- `objects` has `unique(user_id, barcode)`. The barcode is the natural duplicate key.
- Details live in `book_details` (artist, `volume`, `volume_sort`, `volume_manual`),
  `music_details` (artist) and `game_details` (platform).
- `series_volumes` holds the volume list a series source supplied (number, sort,
  edition, title, ISBNs, release date). `series` has `external_source` / `external_id`,
  `unique(user_id, external_source, external_id)`.
- Ownership is `OwnershipStatus` (`owned` / `wishlist`).
- Settings pages live under `settings/*` (`SettingsController`, views in
  `resources/views/settings/`).

## Approaches considered

1. **Direct download and upload from Settings. Chosen.** Export streams the file in
   the response. Import runs inside the upload request and redirects back with a summary.
   Simplest, and it fits a personal library: no external calls, so thousands of rows take
   seconds.
2. **Queued export and import** via the existing queue worker, with a result page or
   download link. Holds up for very large libraries, but it adds jobs, stored files,
   cleanup and a waiting screen that this library size doesn't need. Can be added later.
3. **Option 1 plus public-API endpoints** for the companion app. Only worth it if the
   phone app will use it. Not wanted now.

The user picked option 1.

## File formats

### JSON (`library-YYYY-MM-DD.json`)

```json
{
  "format": "gekophetweb-library",
  "version": 1,
  "exported_at": "2026-12-05T10:00:00Z",
  "series": [
    {
      "key": "s1",
      "name": "…", "name_romanized": "…", "name_english": null,
      "artist": { "name": "…", "name_romanized": "…", "name_english": null },
      "publisher": { "name": "…", "name_romanized": "…", "name_english": null },
      "external_source": "ndl", "external_id": "…",
      "volumes": [
        { "volume_number": "3", "volume_sort": 3, "edition": "", "title": null,
          "isbns": ["978…"], "release_date": "1990-12" }
      ]
    }
  ],
  "items": [
    {
      "category": "books", "sub_category": "manga",
      "ownership": "owned",
      "barcode": "978…",
      "name": "…", "name_romanized": "…", "name_romanized_auto": false, "name_english": null,
      "languages": ["ja"],
      "genres": ["…"],
      "publisher": { "name": "…", "name_romanized": "…", "name_english": null },
      "release_date": "2001-04-03",
      "series": "s1",
      "artist": { "name": "…", "name_romanized": "…", "name_english": null, "languages": ["ja"] },
      "volume": "3", "volume_manual": true,
      "platform": null,
      "added_at": "2026-11-10T12:00:00Z"
    }
  ]
}
```

- Categories are referred to by **slug** (top level, and sub-category under its parent).
  Languages by **code**.
- `series` on an item points to a `key` local to the file.
- `volume_sort` on items is not stored. Import recomputes it the way the app does today
  (`VolumeNumber::parse`).
- Left out: `series_suggestion`, `synced_at`, ids, scan batches, API logs, shares, keys,
  publisher logo files.

### CSV (`library-YYYY-MM-DD.csv`)

UTF-8 with a BOM (so Excel opens Japanese text correctly), comma-separated, header row.
Columns:

`category, sub_category, ownership, barcode, name, name_romanized, name_english,
languages, genres, publisher, release_date, series, series_romanized, series_english,
volume, artist, platform, added_at`

- Multi-value cells (`languages`, `genres`) are joined with `; `.
- Category, sub-category and language use the readable **name** in CSV (e.g. "Books",
  "Manga", "Japanese"). Import accepts either the name or the slug/code.
- CSV is flat, so it does not carry series volume lists, the `*_romanized`/English names
  of publishers and artists, or the `volume_manual` / `name_romanized_auto` flags. Import
  fills the romanized names from the original name, the same way the app does for a typed
  name. For a full restore, use the JSON. The import page says so.

## Import behaviour

- Upload form on a Settings page (`settings/library`, next to Shares). It accepts `.json`
  or `.csv`, picked by extension and content, with a maximum of 10 MB. The page also holds
  the two export buttons.
- Everything is created for the **signed-in user** only, whatever the file says.
- **Matching shared things:**
  - Publisher and artist: matched by `name`, else created.
  - Platform: matched by `name`, else created.
  - Language: matched by code (JSON) or code/name (CSV). An unknown language makes that
    row an error.
  - Category / sub-category: matched by slug or name. An unknown one makes that row an
    error. Categories are admin data and are never created by an import.
  - Genre: matched by name within the item's category, else created for that category.
- **Series:** matched within the user's own series by `external_source` + `external_id`
  when present, else by name the way `LinkSeries::byName` does. If nothing matches, the
  series is created, through the same path `LinkSeries` uses to create one, so source
  and id values (`manual` for a series without a source) follow the existing rules. From
  JSON, its volume list is created too, but only when the series
  is new. An existing series keeps its own list.
- **Duplicates:** an item whose barcode the user already has is **skipped**. An item
  without a barcode is skipped when the user already has one with the same category,
  `name`, series and volume. Otherwise it is added. Nothing existing is ever updated.
- **Errors:** a row that fails validation (missing `name`, unknown category, bad
  ownership value, unknown language) is reported by its row number (CSV) or item index
  (JSON) and skipped. The other rows still import. A file that isn't valid JSON/CSV, or a
  JSON with an unknown `format`/`version`, is rejected whole, with nothing imported.
- The import runs in **one database transaction per item**, so a crash mid-file leaves
  whole items, never half-items. Re-uploading the same file afterwards is safe because of
  the duplicate rule.
- No external lookups. No series detection or romanization jobs are dispatched for
  imported items (`RomanizeObjects` looks each barcode up again online, so it is out).
  An empty romanized name becomes a copy of `name` with `name_romanized_auto = true`. That
  is the app's existing placeholder (`HasRomanizedName::hasPlaceholderRomanization`), so
  the admin "redo romanization" tools pick those items up later if wanted.
- A volume from CSV is stored with `volume_manual = true`, so the weekly series sync never
  renumbers what the file says. JSON keeps the exported flag.
- `added_at` sets `created_at` so the "added on" order survives a move.

## Builder's calls

- Class layout. Suggested: `App\Actions\Library\ExportLibrary` (JSON and CSV writers
  sharing one query), `App\Actions\Library\ImportLibrary` (parses into a common row
  shape, then one importer), and `Settings\LibraryTransferController`.
- Streaming (`response()->streamDownload`) and eager-loading so export memory stays flat.
- The exact Blade layout, following the existing settings pages.
- Tests: an export → import round trip into a second user (JSON must reproduce items,
  series, volumes, details, languages and genres), re-import skips everything, CSV
  round trip, the error rows, the user-scoping (another user's objects never exported
  or touched), and rejection of a malformed file. Fixtures go in `tests/Fixtures/`.
