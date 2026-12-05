<?php

use App\Actions\Library\ExportLibrary;
use App\Actions\Library\ImportLibrary;
use App\Models\CollectionObject;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\User;
use App\Support\Library\InvalidLibraryFile;
use App\Support\Library\LibraryCsv;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Support\Facades\Queue;

/*
 * Importing a library file: adds what is missing, skips what is there, never changes or
 * deletes an existing row, and never touches another user's library. No outside calls
 * (Http::preventStrayRequests() is on for every feature test).
 */

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->alice = User::factory()->create();
    $this->bob = User::factory()->create();
    $this->library = libraryWithEverything($this->alice);
    Queue::fake();
});

function exportOf(User $user): array
{
    return app(ExportLibrary::class)->document($user);
}

function importInto(User $user, array $document)
{
    return app(ImportLibrary::class)->handle($user, $document);
}

function importJson(User $user, array $document)
{
    return importInto($user, app(ImportLibrary::class)->fromJson(json_encode($document)));
}

function importCsv(User $user, string $csv)
{
    return importInto($user, app(LibraryCsv::class)->read($csv));
}

/** A document without what differs between two exports of the same library. */
function comparable(array $document): array
{
    unset($document['exported_at']);
    $document['items'] = collect($document['items'])->map(fn (array $item) => array_diff_key($item, ['added_at' => true]))->sortBy('name')->values()->all();

    return $document;
}

const CSV_HEADER = "category,sub_category,ownership,barcode,name,name_romanized,languages,release_date,series,volume\n";

it('restores a JSON export into another account', function () {
    $report = importJson($this->bob, exportOf($this->alice));

    expect($report->added)->toBe(3)
        ->and($report->skipped)->toBe(0)
        ->and($report->errors)->toBe([])
        ->and(comparable(exportOf($this->bob)))->toEqual(comparable(exportOf($this->alice)));
    Queue::assertNothingPushed();
});

it('skips everything when the same file is imported twice', function () {
    $document = exportOf($this->alice);
    importJson($this->bob, $document);

    $report = importJson($this->bob, $document);

    expect($report->added)->toBe(0)
        ->and($report->skipped)->toBe(3)
        ->and(CollectionObject::query()->ownedBy($this->bob)->count())->toBe(3)
        ->and(Series::query()->ownedBy($this->bob)->count())->toBe(1);
});

it('skips a barcode that appears twice in one file', function () {
    $report = importCsv($this->bob, CSV_HEADER
        ."Books,Manga,owned,9784000000009,One,One,Japanese,,,\n"
        ."Books,Manga,owned,9784000000009,One again,One again,Japanese,,,\n");

    expect($report->added)->toBe(1)
        ->and($report->skipped)->toBe(1)
        ->and($report->errors)->toBe([]);
});

it('skips an item without barcode that matches category, name, series and volume', function () {
    $csv = CSV_HEADER."Books,Manga,owned,,No code,No code,Japanese,,Some series,4\n";
    importCsv($this->bob, $csv);

    $report = importCsv($this->bob, $csv);

    expect($report->added)->toBe(0)->and($report->skipped)->toBe(1);
    expect(importCsv($this->bob, CSV_HEADER."Books,Manga,owned,,No code,No code,Japanese,,Some series,5\n")->added)->toBe(1);
});

it('never changes an existing item', function () {
    $mine = CollectionObject::factory()->for($this->bob)->create(['barcode' => '9784000000001', 'name' => 'Mine', 'category_id' => $this->library['manga']->category_id]);

    importJson($this->bob, exportOf($this->alice));

    expect($mine->fresh()->name)->toBe('Mine')
        ->and($mine->fresh()->serie_id)->toBeNull();
});

it('reports bad rows and imports the rest', function () {
    $report = importCsv($this->bob, CSV_HEADER
        ."Comics,,owned,,Unknown category,X,Japanese,,,\n"
        ."Books,Manga,owned,,,,Japanese,,,\n"
        ."Books,Manga,lent,,Lent,Lent,Japanese,,,\n"
        ."Books,Manga,owned,,Bad date,Bad date,Japanese,3/4/2001,,\n"
        ."Books,Manga,owned,,Bad language,Bad language,Klingon,,,\n"
        ."Books,Manga,owned,,Good,Good,Japanese,2001-04-03,,\n");

    expect($report->added)->toBe(1)
        ->and($report->errors)->toHaveCount(5)
        ->and($report->errors[0])->toStartWith('row 2: ')->toContain('Comics')
        ->and($report->errors[1])->toStartWith('row 3: ')
        ->and($report->errors[2])->toStartWith('row 4: ')->toContain('lent')
        ->and($report->errors[3])->toStartWith('row 5: ')->toContain('3/4/2001')
        ->and($report->errors[4])->toStartWith('row 6: ')->toContain('Klingon')
        ->and(CollectionObject::query()->ownedBy($this->bob)->pluck('name')->all())->toBe(['Good']);
});

it('treats an empty ownership as owned', function () {
    importCsv($this->bob, CSV_HEADER."books,manga,,,Plain,Plain,ja,,,\n");

    expect(CollectionObject::query()->ownedBy($this->bob)->sole()->isOwned())->toBeTrue();
});

it("reuses the importing user's series of the same name, never another user's", function () {
    $bobs = Series::factory()->for($this->bob)->create(['name' => 'ベルセルク', 'external_source' => null, 'external_id' => null]);

    importJson($this->bob, exportOf($this->alice));

    expect(CollectionObject::query()->ownedBy($this->bob)->where('barcode', '9784000000001')->sole()->serie_id)->toBe($bobs->id)
        ->and(Series::query()->ownedBy($this->bob)->count())->toBe(1)
        ->and($this->library['series']->fresh()->objects()->count())->toBe(1);
});

it('adds series volumes only to a series it created', function () {
    $bobs = Series::factory()->for($this->bob)->create(['name' => 'ベルセルク']);
    $bobs->volumes()->create(['volume_number' => '1', 'volume_sort' => 1, 'edition' => '', 'isbns' => []]);

    importJson($this->bob, exportOf($this->alice));

    expect($bobs->volumes()->pluck('volume_number')->all())->toBe(['1']);
});

it('matches publishers, artists, platforms and genres by name instead of duplicating them', function () {
    importJson($this->bob, exportOf($this->alice));

    expect(Publisher::query()->where('name', '白泉社')->count())->toBe(1)
        ->and(\App\Models\Artist::query()->where('name', '三浦建太郎')->count())->toBe(1)
        ->and(\App\Models\Platform::query()->where('name', 'Switch')->count())->toBe(1)
        ->and(\App\Models\Genre::query()->where('name', 'Seinen')->count())->toBe(1);
});

it('falls back to the original name for a missing romanization', function () {
    importCsv($this->bob, "category,name,languages,publisher\nBooks,鋼の錬金術師,Japanese,スクウェア・エニックス\n");

    $object = CollectionObject::query()->ownedBy($this->bob)->sole();
    expect($object->name_romanized)->toBe('鋼の錬金術師')
        ->and($object->name_romanized_auto)->toBeTrue()
        ->and($object->publisher->name_romanized)->toBe('スクウェア・エニックス')
        ->and($object->publisher->name_romanized_auto)->toBeTrue();
});

it('stores CSV volumes as set by hand', function () {
    importCsv($this->bob, CSV_HEADER."Books,Manga,owned,,Vol,Vol,Japanese,,A series,2.5\n");

    $detail = CollectionObject::query()->ownedBy($this->bob)->sole()->bookDetail;
    expect($detail->volume)->toBe('2.5')
        ->and((float) $detail->volume_sort)->toBe(2.5)
        ->and($detail->volume_manual)->toBeTrue();
});

it('keeps the added date', function () {
    $this->library['manga']->forceFill(['created_at' => '2020-01-02 03:04:05'])->save();

    importJson($this->bob, exportOf($this->alice));

    expect(CollectionObject::query()->ownedBy($this->bob)->where('barcode', '9784000000001')->sole()->created_at->toDateTimeString())->toBe('2020-01-02 03:04:05');
});

it('keeps importing a series after one of its items failed to save', function () {
    // A row that passes validation but fails while saving (on MariaDB: a too-long volume).
    CollectionObject::creating(function (CollectionObject $object) {
        if ($object->name === 'Breaks') {
            throw new RuntimeException('boom');
        }
    });

    $report = importCsv($this->bob, CSV_HEADER
        ."Books,Manga,owned,9784000000011,Breaks,Breaks,Japanese,,New series,1\n"
        ."Books,Manga,owned,9784000000012,Works,Works,Japanese,,New series,2\n"
        ."Books,Manga,owned,9784000000011,Breaks again,Breaks again,Japanese,,New series,1\n");

    expect($report->errors)->toBe(['row 2: could not be saved'])
        ->and($report->added)->toBe(2)
        ->and($report->skipped)->toBe(0);
    $works = CollectionObject::query()->ownedBy($this->bob)->where('name', 'Works')->sole();
    expect($works->serie->name)->toBe('New series');
});

it('reports unreadable JSON entries instead of failing the whole import', function () {
    $document = exportOf($this->alice);
    $document['items'][0]['category'] = ['books'];
    $document['items'][1]['series'] = ['x' => 1];
    $document['series'][] = ['key' => 's9', 'volumes' => 'nope'];

    $report = importJson($this->bob, $document);

    expect($report->added)->toBe(1)
        ->and($report->errors)->toHaveCount(3)
        ->and($report->errors[0])->toStartWith('item 1: ')
        ->and($report->errors[1])->toStartWith('item 2: ')
        ->and($report->errors[2])->toStartWith('series s9: ');
});

it('refuses barcodes a spreadsheet turned into numbers', function () {
    $report = importCsv($this->bob, CSV_HEADER."Books,Manga,owned,9.78406E+12,Excel,Excel,Japanese,,,\n");

    expect($report->added)->toBe(0)
        ->and($report->errors[0])->toStartWith('row 2: ')->toContain('9.78406E+12');
});

it('reads release dates in the day-month-year form Excel writes', function () {
    importCsv($this->bob, CSV_HEADER."Books,Manga,owned,,Dutch,Dutch,Japanese,3-4-2001,,\n");

    expect(CollectionObject::query()->ownedBy($this->bob)->sole()->release_date->format('Y-m-d'))->toBe('2001-04-03');
});

it('rejects JSON of another format or version', function (string $json) {
    app(ImportLibrary::class)->fromJson($json);
})->throws(InvalidLibraryFile::class)->with([
    'not json' => ['{nope'],
    'other format' => ['{"format":"x","version":1,"items":[]}'],
    'newer version' => ['{"format":"gekophetweb-library","version":2,"items":[]}'],
    'no items' => ['{"format":"gekophetweb-library","version":1}'],
]);
