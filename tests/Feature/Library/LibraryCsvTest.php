<?php

use App\Actions\Library\ExportLibrary;
use App\Models\Language;
use App\Models\User;
use App\Support\Library\InvalidLibraryFile;
use App\Support\Library\LibraryCsv;
use Database\Seeders\CatalogueSeeder;

/*
 * The CSV export: flat, one row per item, for spreadsheets and other apps. Reading it
 * back gives a library document ImportLibrary can import.
 */

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->user = User::factory()->create();
    $this->library = libraryWithEverything($this->user);
});

function csvOf(array $document): string
{
    $handle = fopen('php://temp', 'r+');
    app(LibraryCsv::class)->write($document, $handle);
    rewind($handle);

    return stream_get_contents($handle);
}

function csvDocument(User $user): array
{
    return app(ExportLibrary::class)->document($user);
}

it('writes a BOM, the header and one row per item', function () {
    $csv = csvOf(csvDocument($this->user));

    expect($csv)->toStartWith("\u{FEFF}category,sub_category,ownership,barcode,name,name_romanized,name_english,languages,genres,publisher,release_date,series,series_romanized,series_english,volume,artist,platform,added_at\n");

    $rows = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));
    expect($rows)->toHaveCount(4);
});

it('writes category, sub-category and language names, and joins multi-values with "; "', function () {
    $this->library['manga']->languages()->attach(Language::query()->where('code', 'en')->sole());

    $row = app(LibraryCsv::class)->read(csvOf(csvDocument($this->user)))['items'][0];

    expect($row)->toMatchArray([
        'category' => 'Books',
        'sub_category' => 'Manga',
        'languages' => ['Japanese', 'English'],
        'genres' => ['Seinen'],
        'volume' => '3',
        'volume_manual' => true,
    ])
        ->and($row['publisher'])->toBe(['name' => '白泉社', 'name_romanized' => null, 'name_english' => null])
        ->and($row['artist'])->toBe(['name' => '三浦建太郎', 'name_romanized' => null, 'name_english' => null, 'languages' => []]);
    expect(csvOf(csvDocument($this->user)))->toContain('"Japanese; English"');
});

it('round-trips titles containing commas, quotes and newlines', function () {
    $this->library['game']->update(['name' => "A, \"B\"\nC"]);

    $items = app(LibraryCsv::class)->read(csvOf(csvDocument($this->user)))['items'];

    expect(collect($items)->pluck('name'))->toContain("A, \"B\"\nC")
        ->and($items)->toHaveCount(3);
});

it('reads a file with or without a BOM', function () {
    $csv = csvOf(csvDocument($this->user));

    expect(app(LibraryCsv::class)->read($csv)['items'][0]['category'])->toBe('Books')
        ->and(app(LibraryCsv::class)->read(substr($csv, 3))['items'][0]['category'])->toBe('Books');
});

it('turns series columns into one series entry per name', function () {
    $csv = "category,name,series,series_romanized,series_english,volume\n"
        ."Books,ベルセルク 1,ベルセルク,,,1\n"
        ."Books,ベルセルク 2,ベルセルク,Berserk,Berserk EN,2\n"
        ."Books,Other,,,,\n";

    $document = app(LibraryCsv::class)->read($csv);

    expect($document['series'])->toHaveCount(1)
        ->and($document['series'][0])->toMatchArray(['name' => 'ベルセルク', 'name_romanized' => 'Berserk', 'name_english' => 'Berserk EN', 'volumes' => []])
        ->and($document['items'][0]['series'])->toBe($document['series'][0]['key'])
        ->and($document['items'][1]['series'])->toBe($document['series'][0]['key'])
        ->and($document['items'][2]['series'])->toBeNull()
        ->and($document['items'][2]['volume_manual'])->toBeFalse();
});

it('numbers items by row', function () {
    $document = app(LibraryCsv::class)->read("category,name\nBooks,One\nBooks,Two\n");

    expect($document['items'][0]['_ref'])->toBe('row 2')
        ->and($document['items'][1]['_ref'])->toBe('row 3')
        ->and($document['items'][1]['ownership'])->toBeNull();
});

it('keeps cells that start like a formula from being run by a spreadsheet', function () {
    $this->library['cd']->musicDetail->artist->update(['name' => '=LOVE']);
    $this->library['game']->update(['name' => '+1 Game']);

    $csv = csvOf(csvDocument($this->user));
    $items = app(LibraryCsv::class)->read($csv)['items'];

    expect($csv)->toContain(",'=LOVE,")->toContain("'+1 Game")
        ->and(collect($items)->firstWhere('name', 'Album')['artist']['name'])->toBe('=LOVE')
        ->and(collect($items)->pluck('name'))->toContain('+1 Game');
});

it('reads a file saved with semicolons, as Dutch Excel does', function () {
    $document = app(LibraryCsv::class)->read("category;name;languages\nBooks;Een, twee;Japanese\n");

    expect($document['items'][0])->toMatchArray(['category' => 'Books', 'name' => 'Een, twee', 'languages' => ['Japanese']]);
});

it('rejects a file that is not UTF-8', function () {
    app(LibraryCsv::class)->read(mb_convert_encoding("category,name\nBooks,Café\n", 'ISO-8859-1', 'UTF-8'));
})->throws(InvalidLibraryFile::class, 'UTF-8');

it('rejects a file without name and category columns', function (string $csv) {
    app(LibraryCsv::class)->read($csv);
})->throws(InvalidLibraryFile::class)->with([
    'no header' => [''],
    'other columns' => ["title,author\nX,Y\n"],
]);
