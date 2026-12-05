<?php

namespace App\Actions\Library;

use App\Models\Artist;
use App\Models\CollectionObject;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\SeriesVolume;
use App\Models\User;

/**
 * A user's whole library as one plain array: the JSON export file, and the source the
 * CSV export is written from. Shared things (categories, languages, publishers, artists,
 * platforms, genres) are named, never referenced by id, so the file can be imported into
 * any account (ImportLibrary). Spec: docs/superpowers/specs/2026-12-05-library-export-import-design.md.
 */
class ExportLibrary
{
    public const FORMAT = 'gekophetweb-library';

    public const VERSION = 1;

    /** @return array{format: string, version: int, exported_at: string, series: list<array<string, mixed>>, items: list<array<string, mixed>>} */
    public function document(User $user): array
    {
        // Every series of the user, also those without items, so a restore keeps their volume lists.
        $series = Series::query()->ownedBy($user)->with(['artist', 'publisher', 'volumes'])->orderBy('id')->get();
        $keys = $series->values()->mapWithKeys(fn (Series $series, int $index) => [$series->id => 's'.($index + 1)]);

        $items = CollectionObject::query()->ownedBy($user)
            ->with(['category', 'subCategory', 'publisher', 'languages', 'genres', 'bookDetail.artist.languages', 'musicDetail.artist.languages', 'gameDetail.platform'])
            ->orderBy('id')
            ->get();

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601ZuluString(),
            'series' => $series->map(fn (Series $series) => [
                'key' => $keys[$series->id],
                'name' => $series->name,
                'name_romanized' => $series->name_romanized,
                'name_english' => $series->name_english,
                'artist' => self::names($series->artist),
                'publisher' => self::names($series->publisher),
                'external_source' => $series->external_source,
                'external_id' => $series->external_id,
                'volumes' => $series->volumes->sortBy('volume_sort')->values()->map(fn (SeriesVolume $volume) => [
                    'volume_number' => $volume->volume_number,
                    'volume_sort' => (float) $volume->volume_sort,
                    'edition' => $volume->edition,
                    'title' => $volume->title,
                    'isbns' => $volume->isbns,
                    'release_date' => $volume->release_date,
                ])->all(),
            ])->all(),
            'items' => $items->map(fn (CollectionObject $object) => $this->item($object, $keys->all()))->all(),
        ];
    }

    /**
     * @param  array<int, string>  $seriesKeys
     * @return array<string, mixed>
     */
    private function item(CollectionObject $object, array $seriesKeys): array
    {
        $artist = $object->bookDetail?->artist ?? $object->musicDetail?->artist;

        return [
            'category' => $object->category->slug,
            'sub_category' => $object->subCategory?->slug,
            'ownership' => $object->ownership->value,
            'barcode' => $object->barcode,
            'name' => $object->name,
            'name_romanized' => $object->name_romanized,
            'name_romanized_auto' => (bool) $object->name_romanized_auto,
            'name_english' => $object->name_english,
            'languages' => $object->languages->pluck('code')->values()->all(),
            'genres' => $object->genres->pluck('name')->values()->all(),
            'publisher' => self::names($object->publisher),
            'release_date' => $object->release_date?->format('Y-m-d'),
            'series' => $object->serie_id !== null ? ($seriesKeys[$object->serie_id] ?? null) : null,
            'artist' => $artist !== null ? self::names($artist) + ['languages' => $artist->languages->pluck('code')->values()->all()] : null,
            'volume' => $object->bookDetail?->volume,
            'volume_manual' => (bool) $object->bookDetail?->volume_manual,
            'platform' => $object->gameDetail?->platform?->name,
            'added_at' => $object->created_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array{name: string, name_romanized: ?string, name_english: ?string}|null */
    private static function names(Artist|Publisher|null $model): ?array
    {
        return $model === null ? null : [
            'name' => $model->name,
            'name_romanized' => $model->name_romanized,
            'name_english' => $model->name_english,
        ];
    }
}
