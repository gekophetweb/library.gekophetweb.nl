<?php

use App\Actions\Library\ExportLibrary;
use App\Models\CollectionObject;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\CatalogueSeeder;

/*
 * The library document behind both export files (spec:
 * docs/superpowers/specs/2026-12-05-library-export-import-design.md).
 */

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->user = User::factory()->create();
    $this->library = libraryWithEverything($this->user);
});

function exportedItem(array $document, string $name): array
{
    return collect($document['items'])->firstWhere('name', $name);
}

it('exports a book with its series, volumes, details, languages and genres', function () {
    $document = app(ExportLibrary::class)->document($this->user);

    expect($document['format'])->toBe('gekophetweb-library')
        ->and($document['version'])->toBe(1);

    $manga = exportedItem($document, 'ベルセルク 3');
    expect($manga)->toMatchArray([
        'category' => 'books',
        'sub_category' => 'manga',
        'ownership' => 'owned',
        'barcode' => '9784000000001',
        'name_romanized' => 'Berserk 3',
        'name_english' => 'Berserk 3',
        'languages' => ['ja'],
        'genres' => ['Seinen'],
        'release_date' => '1990-12-01',
        'series' => 's1',
        'volume' => '3',
        'volume_manual' => true,
        'platform' => null,
    ])
        ->and($manga['publisher'])->toBe(['name' => '白泉社', 'name_romanized' => 'Hakusensha', 'name_english' => null])
        ->and($manga['artist'])->toMatchArray(['name' => '三浦建太郎', 'name_romanized' => 'Kentaro Miura', 'languages' => ['ja']]);

    $series = $document['series'][0];
    expect($series)->toMatchArray(['key' => 's1', 'name' => 'ベルセルク', 'name_romanized' => 'Berserk', 'external_source' => 'ndl', 'external_id' => 'berserk-1'])
        ->and($series['volumes'][0])->toMatchArray(['volume_number' => '3', 'volume_sort' => 3.0, 'edition' => '', 'title' => 'ベルセルク 3', 'isbns' => ['9784000000001'], 'release_date' => '1990-12']);
});

it('exports wishlist items, music artists and game platforms', function () {
    $document = app(ExportLibrary::class)->document($this->user);

    expect(exportedItem($document, 'Album'))->toMatchArray(['ownership' => 'wishlist', 'category' => 'music', 'sub_category' => 'cd'])
        ->and(exportedItem($document, 'Album')['artist']['name'])->toBe('Band')
        ->and(exportedItem($document, 'Game'))->toMatchArray(['category' => 'games', 'platform' => 'Switch', 'artist' => null, 'barcode' => null]);
});

it("exports only the signed-in user's items and series", function () {
    $other = User::factory()->create();
    CollectionObject::factory()->for($other)->create(['category_id' => $this->library['manga']->category_id, 'name' => 'Not mine']);
    Series::factory()->for($other)->create(['name' => 'Not my series']);

    $document = app(ExportLibrary::class)->document($this->user);

    expect(collect($document['items'])->pluck('name')->all())->toEqualCanonicalizing(['ベルセルク 3', 'Album', 'Game'])
        ->and(collect($document['series'])->pluck('name')->all())->toBe(['ベルセルク']);
});

it('leaves out ids, sync state and series suggestions', function () {
    $this->library['manga']->update(['series_suggestion' => ['name' => 'x']]);
    $this->library['series']->update(['synced_at' => now()]);

    $json = json_encode(app(ExportLibrary::class)->document($this->user));

    expect($json)->not->toContain('"id"')
        ->not->toContain('user_id')
        ->not->toContain('series_suggestion')
        ->not->toContain('synced_at');
});
