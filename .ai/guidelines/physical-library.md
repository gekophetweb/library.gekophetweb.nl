# Physical Library — Project Guidelines

Project-specific instructions for AI agents working on this Laravel application.
These rules are always-on context; follow them alongside Boost's Laravel/package guidelines.
When a Laravel/package convention is unclear, use the Boost **Search Docs** MCP tool
rather than guessing.

---

## 1. Purpose

The app lets a user register and manage every **physical object they own** — a
personal collection catalogue. Objects are grouped into three top-level
categories: **Books**, **Music**, and **Games**. Data is entered primarily by
**scanning** items (barcode/ISBN etc.), which triggers lookups against external
catalogue APIs. All data is also exposed through a public API consumed by a
companion phone app.

Every object belongs to exactly one **user**. There is no shared/global library —
scope everything to the authenticated user.

---

## 2. Authentication

- Login is via **SSO** (single sign-on) with **several providers**, which an admin sets
  up in the app (driver, client id, encrypted secret, enabled) — providers are data, not
  `config/services.php` entries. One user can link several providers.
- SSO can be **skipped with a temporary e-mail login code**: a single-use 6-digit code,
  stored hashed, valid 10 minutes, rate-limited, with the same response whether or not
  the e-mail has an account. This is a production path too. There are **no passwords**.
- **Anyone can register** with an e-mail code, for any address, so e-mails that no
  configured SSO provider covers still get an account. The account is created only once
  the code is verified.
- See [`foundation.md`](../plans/foundation.md) phase 1.
- In the **local/dev environment**, SSO must be **skippable**. When skipped,
  authenticate as the seeded dev user **`jaap.lam@gmail.com`**.
- Gate the skip behind an environment check (e.g. `app()->environment('local')`
  plus an explicit config flag such as `config('auth.dev_sso_bypass')`). Never allow
  the bypass in production.
- Do not hardcode the dev email in scattered places — put it in config/seeder so it
  is defined once.

---

## 3. Domain model

### 3.1 Core object

Every collectible object shares these fields:

| Field             | Required | Notes                                            |
|-------------------|----------|--------------------------------------------------|
| `user`            | yes      | Owner (belongsTo User)                           |
| `name`            | yes      | Original-language title                          |
| `name_romanized`  | yes      | Romanized title                                  |
| `name_english`    | no       | English title if available                       |
| `category`        | yes      | Books / Music / Games                            |
| `sub_category`    | if avail | e.g. Manga, Novel, CD, Vinyl (see §3.2)          |
| `languages`       | yes      | One or more languages (many-to-many)             |
| `publisher`       | no       | belongsTo Publisher                              |
| `release_date`    | no       | Date                                             |
| `serie`           | no       | Series/collection membership                     |
| `genres`          | no       | Many-to-many, constrained by category (see §3.4) |

Use a shared base for these attributes. Prefer **single-table or STI-style
polymorphism with category-specific extension tables** over duplicating columns.
Category-specific data (§3.3) lives in its own related table, not on the base object.

### 3.2 Categories & subcategories

Model categories and subcategories as **data** (a `categories` table with an
optional self-referencing parent, or a `categories` + `sub_categories` pair), not as
enums hardcoded in PHP — new subcategories should be addable without a code change.

Seed the initial hierarchy:

- **Books** → Manga, Novels
- **Music** → CD, Vinyl, Tape, Minidisc
- **Games** → (no subcategories at launch)

> Note: the source spec lists a Music subcategory "Type" — this is a typo for
> **Tape**. Seed it as Tape.

### 3.3 Category-specific data

- **Music**: an **Artist** must be linkable to the object.
- **Books**: series info (`serie_name`, `serie_name_romanized`,
  `serie_name_english`) and a `volume` / book number.
- **Games**: a **Platform** (PC, or which console).

### 3.4 Supporting entities

**Publisher**
- `name` (required), `name_romanized` (required), `name_english`, `logo`

**Artist**
- `name` (required), `name_romanized` (required), `name_english`, `languages`

**Genre**
- Each genre is **linked to a category**. A genre valid for Books is not
  automatically valid for Games. Enforce this when attaching genres to an object.
- Users can **add and remove** genres on their own linked objects.

Keep `name` / `name_romanized` / `name_english` naming consistent across Publisher,
Artist, Object, and Series so the same accessor/formatting logic is reusable.

A series' `name_english` is the owner's own name for it, editable on the series page.
When set it is the series' title everywhere (`Series::$display_name`, lists sorted with
`orderByDisplayName()`), with the original name underneath on the series page. Lookups
and syncing keep using `name`. A series name typed at scan time also matches the English
name (`LinkSeries::byName`), but a detected series never does: an English edition
called "Berserk" is a different series from the owner's ベルセルク named "Berserk".

Series lists show the title in its own script next to a Latin display name
(`Series::$original_name`: the series' `name`, else its books' title, as マギ next to
Hardcover's "Magi: The Labyrinth of Magic"; load lists `withBookTitle()`).

Series detection asks the owner's own library before any catalogue
(`DetectSeries::fromLibrary`): a series whose volume list carries the ISBN, else the one
series holding their other volumes of the same title (`マギ 3` joins the series of
`マギ 1`). Catalogues miss single volumes of series they know. The title match only counts
volumes in the book's own language (or with none): an English edition never joins the
owner's Japanese series of that title. Open Library's search answers with the *work*,
titled in the original language for translations (`鋼の錬金術師 4` for a VIZ volume), so a
non-Latin work title is replaced by the title of the ISBN's edition record.

A book's series can be picked by hand on its item page (`objects.series`): one of the
owner's series, or a typed name (`LinkSeries::byName`, so a name they already use joins
that series), plus the volume. This also fixes a wrongly detected series; choosing
nothing takes the book out of its series, and the series itself stays.

A series page counts each volume **number** once (`SeriesShelf`). A special edition (a
新装版, 特装版) is still listed with its own ISBNs, but it is `other_edition` rather than
missing when the regular edition is listed or you own or want another edition of that
number; it then is not counted and not wished by "Add all missing". Every volume card
lists its ISBNs, the one of your copy first. A volume note in brackets after the number
(NDL's `5(番外編)`) is dropped by `VolumeNumber::parse`, so that volume is kept.

NDL quirks: some volumes carry a kana reading in brackets inside the title and others
don't (`斉木楠雄のΨ (サイ) 難` / `斉木楠雄のΨ難`); `Text::key` drops it, so name matching
and volume lists treat both as one series. Duplicates made before that are folded
together with `php artisan series:merge {from} {into}` (items, share links; the kept
series syncs again). An ISBN search can also return a record for the whole set (one volume
number, one ISBN, issued `2002-2010`), so resolve prefers the records that carry the
scanned ISBN. A series' publisher also matches a name that contains it or that it
contains (エニックス → スクウェア・エニックス), and another name of its group in
`config/series.php` `publisher_groups` (アスキー・メディアワークス → KADOKAWA). After a sync, an item whose barcode the
source lists under a volume takes that volume's number (`SyncSeriesVolumes`).

---

## 4. Scanning workflow

Scanning is the primary data-entry path and must support **single** and **batch**
modes. The user chooses the mode up front.

Opening the scanner shows a **popup/modal** that requires the user to:
1. Select a **category** (and a **subcategory** if the category has one), and
2. Select the **language**.

These selections scope the subsequent external lookup.

### 4.1 Single-item scan

1. Look the item up via the relevant external API (§5).
2. Check whether the item is **already linked to the user**.
3. If not linked, **prompt the user to add it** to their account.

### 4.2 Multiple-item (batch) scan

1. For each scanned item, check whether it is **already linked to the user**.
2. If not yet linked, add it to a **working list** (a staging list, not yet
   persisted to the account).
3. Items on the list must be **removable** before commit.
4. Committing the list adds all items to the account. **This commit runs
   asynchronously** — dispatch it to a **queued job** (per item or per batch), do
   not block the request. Report progress/results back to the user.
5. Users see their own batches at **Your scan batches** (`scan.batches.index`) and can
   retry failed lookups. A code that came back **not found** is shown in red and can be
   added by hand (`scan.batches.items.add`, title + romanized title); no other outcome
   offers that. Admins see every batch and can **redo** a finished one
   (`ScanBatch::redo()`): failed and not-found codes go back to pending and the job runs
   again with the owner's keys; added, already-owned and invalid codes are left alone.
   Admins can also tick single codes to redo (`ScanBatch::redoItems()`, any code not in
   the collection, invalid ones included) and open each code's raw API answers
   (`admin.scan-batches.items.show`). On a finished batch an admin can correct a
   mis-scanned code that is not in the collection ("Change code",
   `ScanBatch::rescanItem()`): it is normalized like a scan, must be new to the batch,
   and is looked up again. Owners can redo their own codes one at a time
   (`scan.batches.items.redo`, same rules), and the last code of a single scan
   (`scan.single.redo`); the raw API answers stay admin-only. A redone code that was
   found as a book without a series gets its series detected again
   (`DetectObjectSeries`, calls logged against the code).
6. On Admin → Users an admin can **empty a user's library** (`admin.users.library.destroy`,
   `App\Actions\Admin\ClearUserLibrary`): every scan batch with its codes, every object
   (collection and wishlist) and the user's series, plus share links to one of those
   series. The account, keys, settings and other share links stay. Refused while one
   of the user's batches is still queued or processing.

### 4.2.1 Romanization on scan

Japanese and Korean names are romanized when a scanned item is added
(`App\Services\Romanization\NameRomanizer`), for the title, a new publisher and a new
author / artist:
- a kana reading from the catalogue (Rakuten `titleKana` / `authorKana`, NDL
  transcriptions), or a name written in kana only → modified Hepburn with macrons
  (`App\Support\Romanization\Hepburn`: `Miura Kentarō`); a title's volume number is added
  back (`Beruseruku 1`);
- a name in Hangul → Revised Romanization (`RevisedRomanization`: `hangugeo`);
- a publisher or person in kanji / hanja only → the English label of the Wikidata item
  with exactly that Japanese / Korean label (`WikidataLatinName`, one logged call, only for
  a new publisher or artist);
- anything else (a kanji title without a reading) keeps the original as before.

`name_romanized_auto` (objects, publishers, artists) marks an automatic romanization;
editing an item's romanized title by hand clears it. An admin can **redo the
romanization** (`App\Actions\Admin\RedoRomanization`, queued `RomanizeObjects`, the barcode
looked up again for its readings) from the item page (`admin.objects.romanize`) or for
ticked codes on an admin batch page (`admin.scan-batches.items.romanize`). It only
replaces placeholders: a romanization equal to the original name, or an automatic one.

### 4.3 External API call logging

**Every** call to an external catalogue API must be **logged** — store request
context (which provider, the query/scan value, the user, category/language) and the
outcome (success/failure, timing). This log is a first-class table, not just the
application log file, so lookups can be audited and debugged.

`ApiCallLogger` also keeps the raw response body (`response_body`, up to
`ApiCallLogger::MAX_BODY` characters) and, inside the batch job, the scanned code it was
made for (`scan_batch_item_id`, set through hidden `Context` by `ProcessScanBatch`). Never
put keys in the logged `query`; the body is the provider's answer only.

---

## 5. External catalogue APIs

Lookups are provider-specific per category. Build these behind a common
**interface/contract** (e.g. `CatalogueLookup`) with one implementation per provider,
resolved by category, so new providers can be added without touching call sites.

- **Books**: Rakuten, Google Books
- **Music**: _(provider TBD — leave the slot in place; do not invent one)_
- **Games**: _(provider TBD — leave the slot in place; do not invent one)_

Where a category has multiple providers (Books), support querying them in a defined
order and merging/deduplicating results.

**Series lookup (Books)** is a separate contract, `SeriesLookup` ("which series is this
and which volumes does it have?"), resolved by scan language by `SeriesLookupManager`:

- **Japanese**: NDL Search (国立国会図書館) OpenSearch → Rakuten `seriesName` → title parsing
- **English / Latin script**: Open Library → Wikidata → Google Books `seriesInfo` →
  Hardcover.app → title parsing (Google Books and Hardcover cover translated manga,
  where Open Library and Wikidata have no volume data)

NDL, Open Library and Wikidata need **no API key** and are not per-user keys; Rakuten,
Google Books and Hardcover use the user's stored keys (§5.1) and are skipped when the
user has none. See
[`series-detection-from-isbn.md`](../plans/series-detection-from-isbn.md).

**NDL Search is rate limited app-wide** to `series.providers.ndl.per_minute` calls a minute
(`NDL_CALLS_PER_MINUTE`, default 2; 0 = no limit, the test default). Every NDL call goes
through `NdlRateLimiter::acquire()`: inside a queued job an over-budget call waits for a
slot (so the NDL-calling jobs have long `$timeout`s and the database queue's `retry_after`
is above them); on a page it is skipped, like NDL not answering.

### 5.1 Per-user API keys

Each user links **their own API keys** for these providers through **user settings**.
- Store keys per user, **encrypted at rest** (Laravel encrypted casts).
- Lookups use the **authenticated user's** keys, never a shared global key.
- Handle the "no key configured for this provider" case gracefully in the UI.
- **A key is tried before it is saved** (`App\Services\ApiKeyChecker`, one logged call,
  operation `key-check`, the key kept out of the log): a key the provider refuses
  (400/401/403, or a GraphQL token error) is not saved and the provider's reason is
  shown; when the provider gives no usable answer (down, quota used up) the key is saved
  with a "could not be checked" notice. A new provider needs a check there too.
- **Scanning needs every required key**: starting a scan (`scan.start`, middleware
  `api-keys`) sends a user with a missing required key (`User::missingScanKeys()`) to
  Settings → API keys (`settings.api-keys`), and the scanner dialog says which keys are
  missing. Rakuten is optional (`ApiKeyProvider::requiredToScan()`): without a complete
  Rakuten key, scanning still starts and lookups skip Rakuten. Each provider has its own guide page
  (`settings.api-keys.show`, view `settings/api-keys/guides/{provider}.blade.php`)
  explaining step by step how to get a key, with the form to save it. A new provider
  needs a guide view. Lookups still skip a provider whose key was removed later.
- **Rakuten needs two credentials** since its 2026 move to `openapi.rakuten.co.jp`: the
  application ID (`key`) and an access key (`secret`, `ApiKeyProvider::needsSecret()`),
  both sent as query parameters. A row without the secret counts as missing
  (`User::apiKey()` returns null). Rakuten only answers calls from IP addresses the user
  allowed for their app; `RAKUTEN_ALLOWED_IP` shows this server's address in the guide.
- **Settings are split into short pages** sharing `<x-settings-layout>` (its menu):
  Profile (`settings.edit`, name and e-mail), API keys, Phone app tokens, Shared links,
  Sign-in methods, Delete account. Each form redirects back to its own page.

---

## 6. Public API + phone app

- All catalogue data must be reachable through a **public HTTP API**; a phone app is
  a first-class consumer.
- Design endpoints API-first (resourceful, versioned, JSON). Use API Resources for
  serialization and token-based auth suitable for a mobile client.
- Every API response is scoped to the authenticated user's objects.

### 6.1 Export / import

Settings → Export & import (`settings.library`) lets the owner download their library
and upload it again, to this or another account. See
[the design](../../docs/superpowers/specs/2026-12-05-library-export-import-design.md).

- **JSON** (`ExportLibrary::document`, `format` `gekophetweb-library`, `version` 1) is the
  full backup: items, wishlist, every series with its volume list. **CSV** (`LibraryCsv`)
  is one flat row per item for spreadsheets and other apps. Shared things (categories,
  languages, publishers, artists, platforms, genres) are written by name or code, never by id.
- **Import** (`ImportLibrary`) only adds. An item the user already has (same barcode,
  or without barcode the same category, name, series and volume) is skipped, and no
  existing row is changed. Unknown categories and languages are row errors, because they
  are admin data. Publishers, artists, platforms and genres are matched by name or
  created. Series are matched among the owner's own series only.
- Import makes **no external calls** and dispatches no jobs. A missing romanization
  becomes a copy of the name with `name_romanized_auto`, for the admin romanization tools.
- Changing the JSON shape means a new `version`. Keep reading version 1.

---

## 7. Conventions for agents

- Model category/subcategory/genre/language as **data + relationships**, never as
  hardcoded enums or `if`-chains on strings.
- Keep the required-field rules from §3 in **Form Requests** (validation), not only
  in migrations.
- Batch commits and any external-lookup-heavy work go through **queues**, not
  synchronous requests.
- Persist external API interactions to the **API call log table** (§4.3) on every
  call.
- Respect the user scope on every query — default to `where user_id = auth id`.
- Prefer Eloquent relationships and Laravel conventions; consult Boost's **Search
  Docs** tool for the installed versions before introducing a pattern.
- Fields marked required (`*` in the spec / "yes" in the tables above):
  `name`, `name_romanized`, `category`, `languages` on objects;
  `name` + `name_romanized` on Publisher and Artist.

---

## 8. Runtime & Docker

The app runs as **separate website and database containers**, defined in
`docker-compose.yml` at the repo root:

- `web` — nginx + PHP-FPM (`serversideup/php:8.4-fpm-nginx` base, built from
  `Dockerfile`), port 8080. The only container that runs migrations and caches on boot
  (`AUTORUN_ENABLED`).
- `queue` — same image, `php artisan queue:work`. Batch scan commits and other queued
  work (§4.2, §7) depend on it; don't assume work runs synchronously.
- `scheduler` — same image, `php artisan schedule:work`. Required for `Prunable`
  models (`LibraryShare`, `PairingCode`) to be pruned.
- `db` — `mariadb:11.4`, utf8mb4. Hostname `db` inside the compose network.

Rules for agents:

- `DB_HOST` / `DB_PORT` / `DB_CONNECTION` are set by Compose; don't hardcode them
  elsewhere. Credentials come from `.env` and are shared by the app and `db` services.
- Run artisan, tests and Pint inside the container:
  `docker compose exec web php artisan …`.
- A new PHP extension goes into the `install-php-extensions` line of the `Dockerfile`,
  not into ad-hoc container commands.
- A new long-running process (e.g. Reverb, Horizon) becomes its own service reusing the
  `x-app` anchor, not a second process inside `web`.
- Persistent files live in `storage/app` (volume `app-storage`); anything written
  elsewhere in the container is lost on rebuild.
- The Docker host is reached **only through a Cloudflare Tunnel**: the `cloudflared`
  service in `docker-compose.yml` (token in `CLOUDFLARE_TUNNEL_TOKEN` in `.env`,
  ingress → `http://web:8080` over the compose network). Consequences:
  - Never add a published port, reverse proxy or certificate setup for public access;
    TLS terminates at Cloudflare.
  - The tunnel token lives only in `.env`; never commit it or bake it into the image.
  - The `cloudflared` and `mariadb` images (and `mailpit` in the dev stack) stay on
    `:latest` with `pull_policy: always`; never pin them to a version, so every
    update pulls the newest release.
  - `web` is also published on `${APP_BIND:-127.0.0.1}:${APP_PORT:-8080}` for the host
    itself. Keep the localhost default; LAN access is an opt-in via `APP_BIND=0.0.0.0`
    in `.env` (documented in the README). The database stays on `127.0.0.1` always.
  - The app must trust proxies (`trustProxies(at: '*')` in `bootstrap/app.php`) so
    `https` URLs, signed URLs and `request()->ip()` are correct — rate limits on share
    links (`throttle:60,1`) depend on the real client IP.
  - Build absolute URLs from `APP_URL` (`https://library.gekophetweb.nl`), never from
    the internal host or port. SSO callbacks use that public hostname.
  - `/api/*` (phone app) and `/s/*` (share links) must stay reachable without a
    Cloudflare Access login.
- Production hosting may also be Laravel Cloud (see `.ai/skills/deploying-laravel-cloud`);
  keep the app free of Docker-only assumptions so it runs on both.

---

## 9. Open items (do not silently invent)

These are unspecified in the source and should be confirmed before implementation:

- Music and Games external providers.
- Which SSO drivers to ship first (see
  [`foundation.md`](../plans/foundation.md) §9).
- Barcode/scan format expected per category (ISBN, EAN, UPC, catalogue number).
