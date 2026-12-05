<?php

use App\Actions\Library\ExportLibrary;
use App\Models\CollectionObject;
use App\Models\User;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Http\UploadedFile;

/*
 * Settings → Export & import: download the library as JSON or CSV, upload either file to
 * add its items to your library.
 */

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function upload(string $name, string $contents)
{
    return test()->post(route('settings.library.import'), ['file' => UploadedFile::fake()->createWithContent($name, $contents)]);
}

it('shows the export and import page', function () {
    $this->get(route('settings.library'))
        ->assertOk()
        ->assertSee('Export &amp; import', false)
        ->assertSee(route('settings.library.export', 'json'))
        ->assertSee(route('settings.library.export', 'csv'))
        ->assertSee('full backup');
});

it('downloads the library as JSON', function () {
    $this->travelTo(now()->setDate(2026, 12, 5));
    libraryWithEverything($this->user);

    $response = $this->get(route('settings.library.export', 'json'))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('library-2026-12-05.json');
    $document = json_decode($response->streamedContent(), true);
    expect($document['format'])->toBe('gekophetweb-library')
        ->and($document['items'])->toHaveCount(3);
});

it('downloads the library as CSV', function () {
    $this->travelTo(now()->setDate(2026, 12, 5));
    libraryWithEverything($this->user);

    $response = $this->get(route('settings.library.export', 'csv'))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('library-2026-12-05.csv')
        ->and($response->streamedContent())->toStartWith("\u{FEFF}category,");
});

it('imports an uploaded JSON file and shows the summary', function () {
    $other = User::factory()->create();
    $two = CollectionObject::factory()->for($other)->count(2)->create(['category_id' => \App\Models\Category::query()->where('slug', 'games')->sole()->id]);
    $two->each(fn (CollectionObject $object) => $object->languages()->attach(\App\Models\Language::query()->where('code', 'en')->sole()));
    $json = json_encode(app(ExportLibrary::class)->document($other));

    upload('library.json', $json)
        ->assertRedirect(route('settings.library'))
        ->assertSessionHas('status', '2 added, 0 skipped (already there), 0 errors')
        ->assertSessionHas('import_errors', []);

    expect(CollectionObject::query()->ownedBy($this->user)->count())->toBe(2);
});

it('imports an uploaded CSV file and lists the rows it could not import', function () {
    upload('library.csv', "category,name,languages\nBooks,One,Japanese\nComics,Two,Japanese\n")
        ->assertRedirect(route('settings.library'))
        ->assertSessionHas('status', '1 added, 0 skipped (already there), 1 error')
        ->assertSessionHas('import_errors', ['row 3: unknown category "Comics"']);

    $this->get(route('settings.library'))->assertSee('row 3: unknown category');
});

it('rejects a file that is not a library export', function (string $name, string $contents) {
    upload($name, $contents)->assertSessionHasErrors('file');

    expect(CollectionObject::query()->count())->toBe(0);
})->with([
    'text file' => ['notes.txt', 'hello'],
    'malformed JSON' => ['library.json', '{nope'],
    'other JSON' => ['library.json', '{"format":"x"}'],
    'CSV without columns' => ['library.csv', "title,author\nX,Y\n"],
]);

it('rejects files over 10 MB', function () {
    $this->post(route('settings.library.import'), ['file' => UploadedFile::fake()->create('library.json', 10241, 'application/json')])
        ->assertSessionHasErrors('file');
});

it('needs a signed-in user', function () {
    auth()->logout();

    $this->get(route('settings.library'))->assertRedirect(route('login'));
    $this->get(route('settings.library.export', 'json'))->assertRedirect(route('login'));
});
