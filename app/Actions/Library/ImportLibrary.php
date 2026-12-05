<?php

namespace App\Actions\Library;

use App\Enums\CategoryKind;
use App\Enums\OwnershipStatus;
use App\Models\Artist;
use App\Models\Category;
use App\Models\CollectionObject;
use App\Models\Genre;
use App\Models\Language;
use App\Models\Platform;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\User;
use App\Support\Library\ImportReport;
use App\Support\Library\InvalidLibraryFile;
use App\Support\Series\Text;
use App\Support\Series\VolumeNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Writes a library document (ExportLibrary's shape, from the JSON file or LibraryCsv) into
 * one user's library. It only adds: an item the library already has (same barcode, or
 * for one without barcode the same category, name, series and volume) is skipped, and no
 * existing row is changed. Shared things are matched by name and created when missing,
 * except categories and languages, which are admin data. No outside lookups and no jobs.
 */
class ImportLibrary
{
    private User $user;

    /** @var Collection<int, Category> */
    private Collection $categories;

    /** @var Collection<int, Language> */
    private Collection $languages;

    /** @var Collection<int, Series> the user's series, including those this import created */
    private Collection $series;

    /** @var array<string, array<string, mixed>> the file's series entries by key */
    private array $fileSeries;

    /** @var array<string, Series> */
    private array $resolvedSeries;

    /**
     * What the library has: 'b:<barcode>', or 'u:<category|name|series|volume>' for an item
     * without barcode. Marked only once an item is saved, so a rolled-back item is not "there".
     *
     * @var array<string, true>
     */
    private array $seen;

    /**
     * Parses a JSON export: refuses anything that is not this app's format and version.
     *
     * @return array<string, mixed>
     */
    public function fromJson(string $contents): array
    {
        try {
            $document = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidLibraryFile('The file is not valid JSON.');
        }

        if (! is_array($document) || ($document['format'] ?? null) !== ExportLibrary::FORMAT) {
            throw new InvalidLibraryFile('The file is not a library export of this app.');
        }

        if (($document['version'] ?? null) !== ExportLibrary::VERSION) {
            throw new InvalidLibraryFile('This export version is not supported.');
        }

        if (! is_array($document['items'] ?? null) || ! is_array($document['series'] ?? [])) {
            throw new InvalidLibraryFile('The file has no items list.');
        }

        $document['series'] ??= [];
        foreach (array_values($document['items']) as $index => $item) {
            $document['items'][$index] = (is_array($item) ? $item : []) + ['_ref' => 'item '.($index + 1)];
        }

        return $document;
    }

    /** @param  array<string, mixed>  $document */
    public function handle(User $user, array $document): ImportReport
    {
        $this->user = $user;
        $this->categories = Category::query()->get();
        $this->languages = Language::query()->get();
        $this->series = Series::query()->ownedBy($user)->get();
        $this->fileSeries = collect($document['series'] ?? [])->filter(fn ($series) => is_array($series) && isset($series['key']))->keyBy('key')->all();
        $this->resolvedSeries = [];
        $this->loadExisting();

        $added = 0;
        $skipped = 0;
        $errors = [];

        foreach ($document['items'] as $item) {
            $ref = is_array($item) ? ($item['_ref'] ?? 'item') : 'item';

            try {
                $row = $this->validate($item);
            } catch (InvalidLibraryFile $error) {
                $errors[] = $ref.': '.$error->getMessage();

                continue;
            } catch (Throwable) {
                // A hand-edited file with a list or object where a name belongs.
                $errors[] = $ref.': could not be read';

                continue;
            }

            try {
                // The series is saved on its own: an item that fails later must not take it along.
                $series = filled($item['series'] ?? null) ? DB::transaction(fn () => $this->seriesFor((string) $item['series'])) : null;
                $key = $this->duplicateKey($item, $row, $series);

                if (isset($this->seen[$key])) {
                    $skipped++;

                    continue;
                }

                DB::transaction(fn () => $this->add($item, $row, $series));
            } catch (Throwable $error) {
                report($error);
                $errors[] = $ref.': could not be saved';

                continue;
            }

            $this->seen[$key] = true;
            $added++;
        }

        // Series without items in the file still come over, with their volume lists.
        foreach (array_keys($this->fileSeries) as $key) {
            try {
                DB::transaction(fn () => $this->seriesFor((string) $key));
            } catch (InvalidLibraryFile $error) {
                $errors[] = 'series '.$key.': '.$error->getMessage();
            } catch (Throwable $error) {
                report($error);
                $errors[] = 'series '.$key.': could not be saved';
            }
        }

        return new ImportReport($added, $skipped, $errors);
    }

    private function loadExisting(): void
    {
        $this->seen = CollectionObject::query()->ownedBy($this->user)->with('bookDetail')->get(['id', 'category_id', 'barcode', 'name', 'serie_id'])
            ->mapWithKeys(fn (CollectionObject $object) => [
                $object->barcode !== null
                    ? 'b:'.$object->barcode
                    : self::identity($object->category_id, $object->name, $object->serie_id, $object->bookDetail?->volume) => true,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{category: Category}  $row
     */
    private function duplicateKey(array $item, array $row, ?Series $series): string
    {
        $barcode = self::barcode($item);

        return $barcode !== null
            ? 'b:'.$barcode
            : self::identity($row['category']->id, trim((string) $item['name']), $series?->id, self::volume($item));
    }

    private static function identity(int $categoryId, string $name, ?int $seriesId, ?string $volume): string
    {
        return 'u:'.implode('|', [$categoryId, $name, $seriesId ?? '', $volume ?? '']);
    }

    /** @param  array<string, mixed>  $item */
    private static function barcode(array $item): ?string
    {
        return filled($item['barcode'] ?? null) ? trim((string) $item['barcode']) : null;
    }

    /** @param  array<string, mixed>  $item */
    private static function volume(array $item): ?string
    {
        return filled($item['volume'] ?? null) ? trim((string) $item['volume']) : null;
    }

    /**
     * Checks an item and resolves what must already exist, without writing anything.
     *
     * @param  array<string, mixed>  $item
     * @return array{category: Category, sub_category: ?Category, ownership: OwnershipStatus, languages: list<int>, release_date: ?string}
     */
    private function validate(array $item): array
    {
        if (! filled($item['name'] ?? null)) {
            throw new InvalidLibraryFile('the name is missing');
        }

        $category = $this->category($item['category'] ?? null, null);
        if ($category === null) {
            throw new InvalidLibraryFile(sprintf('unknown category "%s"', $item['category'] ?? ''));
        }

        $subCategory = null;
        if (filled($item['sub_category'] ?? null)) {
            $subCategory = $this->category($item['sub_category'], $category->id)
                ?? throw new InvalidLibraryFile(sprintf('unknown sub-category "%s" of %s', $item['sub_category'], $category->name));
        }

        $ownership = filled($item['ownership'] ?? null)
            ? OwnershipStatus::tryFrom(strtolower((string) $item['ownership']))
            : OwnershipStatus::Owned;
        if ($ownership === null) {
            throw new InvalidLibraryFile(sprintf('unknown ownership "%s" (use owned or wishlist)', $item['ownership']));
        }

        $languages = [];
        foreach ((array) ($item['languages'] ?? []) as $value) {
            $languages[] = $this->language((string) $value)?->id
                ?? throw new InvalidLibraryFile(sprintf('unknown language "%s"', $value));
        }
        if ($languages === []) {
            throw new InvalidLibraryFile('no language given');
        }

        $date = filled($item['release_date'] ?? null) ? self::date((string) $item['release_date']) : null;
        if (filled($item['release_date'] ?? null) && $date === null) {
            throw new InvalidLibraryFile(sprintf('release date "%s" is not a date (use YYYY-MM-DD)', $item['release_date']));
        }

        // Excel shows a long barcode as a number and saves it that way: 9.78406E+12.
        if (preg_match('/^\d+([.,]\d+)?E\+?\d+$/i', (string) self::barcode($item)) === 1) {
            throw new InvalidLibraryFile(sprintf('barcode "%s" was changed into a number by a spreadsheet; import the CSV with the barcode column as text', $item['barcode']));
        }

        if (filled($item['series'] ?? null) && ! isset($this->fileSeries[$item['series']])) {
            throw new InvalidLibraryFile(sprintf('series "%s" is not in the file', $item['series']));
        }

        return [
            'category' => $category,
            'sub_category' => $subCategory,
            'ownership' => $ownership,
            'languages' => array_values(array_unique($languages)),
            'release_date' => $date,
        ];
    }

    /**
     * Saves one item the library does not have yet (the caller checked that).
     *
     * @param  array<string, mixed>  $item
     * @param  array{category: Category, sub_category: ?Category, ownership: OwnershipStatus, languages: list<int>, release_date: ?string}  $row
     */
    private function add(array $item, array $row, ?Series $series): void
    {
        $barcode = self::barcode($item);
        $name = trim((string) $item['name']);
        $volume = self::volume($item);

        $romanized = filled($item['name_romanized'] ?? null) ? (string) $item['name_romanized'] : null;

        $object = new CollectionObject([
            'category_id' => $row['category']->id,
            'sub_category_id' => $row['sub_category']?->id,
            'barcode' => $barcode,
            'ownership' => $row['ownership'],
            'name' => $name,
            'name_romanized' => $romanized ?? $name,
            'name_romanized_auto' => $romanized === null || (bool) ($item['name_romanized_auto'] ?? false),
            'name_english' => $item['name_english'] ?? null,
            'publisher_id' => $this->publisher($item['publisher'] ?? null)?->id,
            'release_date' => $row['release_date'],
            'serie_id' => $series?->id,
        ]);
        $object->user_id = $this->user->id;
        if (($addedAt = self::time($item['added_at'] ?? null)) !== null) {
            $object->created_at = $addedAt;
        }
        $object->save();

        $object->languages()->attach($row['languages']);
        $object->genres()->attach(collect((array) ($item['genres'] ?? []))
            ->filter(fn ($genre) => filled($genre))
            ->map(fn ($genre) => Genre::query()->firstOrCreate(['category_id' => $row['category']->id, 'name' => trim((string) $genre)])->id)
            ->unique()->values()->all());

        $artist = $this->artist($item['artist'] ?? null);

        match ($row['category']->kind) {
            CategoryKind::Books => $object->bookDetail()->create([
                'artist_id' => $artist?->id,
                'volume' => $volume,
                'volume_sort' => VolumeNumber::parse($volume)?->toFloat(),
                'volume_manual' => $volume !== null && (bool) ($item['volume_manual'] ?? false),
            ]),
            CategoryKind::Music => $object->musicDetail()->create(['artist_id' => $artist?->id]),
            CategoryKind::Games => $object->gameDetail()->create([
                'platform_id' => filled($item['platform'] ?? null) ? Platform::query()->firstOrCreate(['name' => trim((string) $item['platform'])])->id : null,
            ]),
        };
    }

    /** The user's series for a file series key: matched by source id, else by name, else created with the file's volume list. */
    private function seriesFor(string $key): Series
    {
        if (isset($this->resolvedSeries[$key])) {
            return $this->resolvedSeries[$key];
        }

        $entry = $this->fileSeries[$key];
        if (! is_string($entry['name'] ?? null) || trim($entry['name']) === '') {
            throw new InvalidLibraryFile('the series has no name');
        }
        $source = filled($entry['external_source'] ?? null) ? (string) $entry['external_source'] : null;
        $externalId = filled($entry['external_id'] ?? null) ? (string) $entry['external_id'] : null;

        $series = $source !== null && $externalId !== null
            ? $this->series->first(fn (Series $series) => $series->external_source === $source && $series->external_id === $externalId)
            : null;

        $series ??= $this->seriesByName((string) $entry['name']);

        if ($series === null) {
            $series = new Series([
                'name' => $entry['name'],
                'name_romanized' => $entry['name_romanized'] ?? (Text::isLatin((string) $entry['name']) ? $entry['name'] : null),
                'name_english' => $entry['name_english'] ?? null,
                'artist_id' => $this->artist($entry['artist'] ?? null)?->id,
                'publisher_id' => $this->publisher($entry['publisher'] ?? null)?->id,
                'external_source' => $externalId !== null ? $source : null,
                'external_id' => $source !== null ? $externalId : null,
            ]);
            $series->user()->associate($this->user)->save();

            foreach (is_array($entry['volumes'] ?? null) ? $entry['volumes'] : [] as $volume) {
                if (! is_array($volume)) {
                    continue;
                }
                $number = (string) ($volume['volume_number'] ?? '');
                if ($number === '') {
                    continue;
                }
                $series->volumes()->firstOrCreate(
                    ['volume_sort' => $volume['volume_sort'] ?? VolumeNumber::parse($number)?->toFloat() ?? 0, 'edition' => (string) ($volume['edition'] ?? '')],
                    ['volume_number' => $number, 'title' => $volume['title'] ?? null, 'isbns' => $volume['isbns'] ?? null, 'release_date' => $volume['release_date'] ?? null],
                );
            }

            $this->series->push($series);
        }

        return $this->resolvedSeries[$key] = $series;
    }

    /** The same name match as LinkSeries::findByName, among this user's series only. */
    private function seriesByName(string $name): ?Series
    {
        $key = Text::key($name);

        return $this->series->first(fn (Series $series) => in_array($key, array_filter([
            Text::key($series->name),
            Text::key($series->name_romanized),
            Text::key($series->name_english),
        ], fn (string $candidate) => $candidate !== ''), true));
    }

    private function category(mixed $value, ?int $parentId): ?Category
    {
        $value = strtolower(trim((string) $value));

        return $value === '' ? null : $this->categories->first(fn (Category $category) => $category->parent_id === $parentId
            && (strtolower($category->slug) === $value || strtolower($category->name) === $value));
    }

    private function language(string $value): ?Language
    {
        $value = strtolower(trim($value));

        return $this->languages->first(fn (Language $language) => strtolower($language->code) === $value || strtolower($language->name) === $value);
    }

    /** @param  array<string, mixed>|null  $names */
    private function publisher(?array $names): ?Publisher
    {
        return filled($names['name'] ?? null) ? Publisher::query()->firstOrCreate(['name' => trim((string) $names['name'])], self::romanized($names)) : null;
    }

    /** @param  array<string, mixed>|null  $names */
    private function artist(?array $names): ?Artist
    {
        if (! filled($names['name'] ?? null)) {
            return null;
        }

        $artist = Artist::query()->firstOrCreate(['name' => trim((string) $names['name'])], self::romanized($names));

        if ($artist->wasRecentlyCreated) {
            $artist->languages()->attach(collect((array) ($names['languages'] ?? []))
                ->map(fn ($code) => $this->language((string) $code)?->id)->filter()->unique()->values()->all());
        }

        return $artist;
    }

    /**
     * @param  array<string, mixed>  $names
     * @return array{name_romanized: string, name_romanized_auto: bool, name_english: ?string}
     */
    private static function romanized(array $names): array
    {
        $romanized = filled($names['name_romanized'] ?? null) ? (string) $names['name_romanized'] : null;

        return [
            'name_romanized' => $romanized ?? trim((string) $names['name']),
            'name_romanized_auto' => $romanized === null,
            'name_english' => $names['name_english'] ?? null,
        ];
    }

    /** A date as Y-m-d, from Y-m-d or the d-m-Y Excel writes in a Dutch locale; null when it is no date. */
    private static function date(string $date): ?string
    {
        $date = trim($date);

        [$year, $month, $day] = match (true) {
            preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $parts) === 1 => [$parts[1], $parts[2], $parts[3]],
            preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', $date, $parts) === 1 => [$parts[3], $parts[2], $parts[1]],
            default => [0, 0, 0],
        };

        return checkdate((int) $month, (int) $day, (int) $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    private static function time(mixed $value): ?Carbon
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null; // an unreadable date only loses the "added on" order
        }
    }
}
