<?php

namespace App\Support\Library;

use App\Models\Category;
use App\Models\Language;

/**
 * The CSV form of a library document (ExportLibrary): one row per item, readable by any
 * spreadsheet or catalogue app. Flat, so it leaves out series volume lists, the romanized
 * and English names of publishers and artists, and the romanization flag — the JSON
 * export is the full backup.
 */
class LibraryCsv
{
    public const COLUMNS = [
        'category', 'sub_category', 'ownership', 'barcode', 'name', 'name_romanized', 'name_english',
        'languages', 'genres', 'publisher', 'release_date', 'series', 'series_romanized', 'series_english',
        'volume', 'artist', 'platform', 'added_at',
    ];

    private const BOM = "\u{FEFF}";

    private const SEPARATOR = '; ';

    private const FORMULA = '/^[=+\-@\t\r]/';

    /**
     * Writes the BOM (so Excel reads the file as UTF-8), the header and one row per item.
     *
     * @param  array<string, mixed>  $document
     * @param  resource  $handle
     */
    public function write(array $document, $handle): void
    {
        $categories = Category::query()->get(['id', 'parent_id', 'slug', 'name']);
        $categoryName = fn (?string $slug, ?int $parentId) => $slug === null ? null
            : ($categories->first(fn (Category $category) => $category->slug === $slug && $category->parent_id === $parentId)?->name ?? $slug);
        $languages = Language::query()->pluck('name', 'code');
        $series = collect($document['series'])->keyBy('key');

        fwrite($handle, self::BOM);
        $this->put($handle, self::COLUMNS);

        foreach ($document['items'] as $item) {
            $parent = $categories->first(fn (Category $category) => $category->slug === $item['category'] && $category->parent_id === null);
            $itemSeries = $item['series'] !== null ? $series->get($item['series']) : null;

            $this->put($handle, [
                $categoryName($item['category'], null),
                $categoryName($item['sub_category'], $parent?->id),
                $item['ownership'],
                $item['barcode'],
                $item['name'],
                $item['name_romanized'],
                $item['name_english'],
                implode(self::SEPARATOR, array_map(fn (string $code) => $languages[$code] ?? $code, $item['languages'])),
                implode(self::SEPARATOR, $item['genres']),
                $item['publisher']['name'] ?? null,
                $item['release_date'],
                $itemSeries['name'] ?? null,
                $itemSeries['name_romanized'] ?? null,
                $itemSeries['name_english'] ?? null,
                $item['volume'],
                $item['artist']['name'] ?? null,
                $item['platform'],
                $item['added_at'],
            ]);
        }
    }

    /**
     * Reads a CSV export (with or without BOM) back into a library document. Cells stay as
     * written — category and language names are resolved by ImportLibrary — and each item
     * carries its line number as `_ref`.
     *
     * @return array{series: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public function read(string $contents): array
    {
        if (str_starts_with($contents, self::BOM)) {
            $contents = substr($contents, strlen(self::BOM));
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidLibraryFile('The CSV file is not UTF-8 text. In Excel, save it as "CSV UTF-8".');
        }

        // Excel in a Dutch (or other comma-decimal) locale saves with semicolons.
        $firstLine = strtok($contents, "\n") ?: '';
        $separator = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $header = fgetcsv($handle, separator: $separator, escape: '');
        $header = is_array($header) ? array_map(fn ($column) => strtolower(trim((string) $column)), $header) : [];

        if (! in_array('name', $header, true) || ! in_array('category', $header, true)) {
            throw new InvalidLibraryFile('The CSV file needs a header row with at least the columns "category" and "name".');
        }

        $series = [];
        $items = [];
        $line = 1;

        while (($cells = fgetcsv($handle, separator: $separator, escape: '')) !== false) {
            $line++;

            if ($cells === [null]) {
                continue; // a blank line
            }

            $row = [];
            foreach ($header as $index => $column) {
                $value = isset($cells[$index]) ? self::unguard(trim((string) $cells[$index])) : '';
                $row[$column] = $value === '' ? null : $value;
            }

            $seriesKey = null;
            if (($row['series'] ?? null) !== null) {
                $seriesKey = $this->seriesKey($series, $row);
            }

            $items[] = [
                '_ref' => 'row '.$line,
                'category' => $row['category'] ?? null,
                'sub_category' => $row['sub_category'] ?? null,
                'ownership' => $row['ownership'] ?? null,
                'barcode' => $row['barcode'] ?? null,
                'name' => $row['name'] ?? null,
                'name_romanized' => $row['name_romanized'] ?? null,
                'name_romanized_auto' => false,
                'name_english' => $row['name_english'] ?? null,
                'languages' => self::split($row['languages'] ?? null),
                'genres' => self::split($row['genres'] ?? null),
                'publisher' => self::names($row['publisher'] ?? null),
                'release_date' => $row['release_date'] ?? null,
                'series' => $seriesKey,
                'artist' => ($artist = self::names($row['artist'] ?? null)) !== null ? $artist + ['languages' => []] : null,
                'volume' => $row['volume'] ?? null,
                // A volume in the file is what the owner wants: a series sync never renumbers it.
                'volume_manual' => ($row['volume'] ?? null) !== null,
                'platform' => $row['platform'] ?? null,
                'added_at' => $row['added_at'] ?? null,
            ];
        }

        fclose($handle);

        return ['series' => array_values($series), 'items' => $items];
    }

    /**
     * One series entry per series name; its other names come from the first row that has them.
     *
     * @param  array<string, array<string, mixed>>  $series
     * @param  array<string, ?string>  $row
     */
    private function seriesKey(array &$series, array $row): string
    {
        $name = $row['series'];

        if (! isset($series[$name])) {
            $series[$name] = [
                'key' => 'csv'.(count($series) + 1),
                'name' => $name,
                'name_romanized' => null,
                'name_english' => null,
                'artist' => null,
                'publisher' => null,
                'external_source' => null,
                'external_id' => null,
                'volumes' => [],
            ];
        }

        $series[$name]['name_romanized'] ??= $row['series_romanized'] ?? null;
        $series[$name]['name_english'] ??= $row['series_english'] ?? null;

        return $series[$name]['key'];
    }

    /** @param  resource  $handle */
    private function put($handle, array $cells): void
    {
        fputcsv($handle, array_map(self::guard(...), $cells), eol: "\n", escape: '');
    }

    /**
     * A cell a spreadsheet would run as a formula (an artist called "=LOVE", or anything a
     * catalogue sent) gets a leading apostrophe, which spreadsheets show as text.
     */
    private static function guard(mixed $cell): mixed
    {
        return is_string($cell) && preg_match(self::FORMULA, $cell) === 1 ? "'".$cell : $cell;
    }

    /** Undoes guard(): an apostrophe before a formula character. */
    private static function unguard(string $cell): string
    {
        return str_starts_with($cell, "'") && preg_match(self::FORMULA, substr($cell, 1)) === 1 ? substr($cell, 1) : $cell;
    }

    /** @return list<string> */
    private static function split(?string $cell): array
    {
        return $cell === null ? [] : array_values(array_filter(array_map('trim', explode(';', $cell)), fn (string $part) => $part !== ''));
    }

    /** @return array{name: string, name_romanized: null, name_english: null}|null */
    private static function names(?string $name): ?array
    {
        return $name === null ? null : ['name' => $name, 'name_romanized' => null, 'name_english' => null];
    }
}
