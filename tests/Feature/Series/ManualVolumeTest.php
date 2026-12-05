<?php

use App\Jobs\SyncSeriesVolumes;
use App\Models\BookDetail;
use App\Models\Category;
use App\Models\CollectionObject;
use App\Models\Language;
use App\Models\Series;
use App\Models\SeriesVolume;
use App\Models\User;
use App\Services\Series\SeriesLookupManager;
use App\Support\Isbn;
use App\Support\Series\SeriesVolumeData;
use App\Support\Series\VolumeNumber;
use Database\Seeders\CatalogueSeeder;

/*
 * Full Metal Panic! (ADV Manga) as a source listed it in production: volume 2's ISBN
 * 9781413900064 under volume 1. A volume number set by hand beats the source's listing.
 */

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->user = User::factory()->create();
    $this->books = Category::query()->where('slug', 'books')->sole();
    $this->series = Series::factory()->for($this->user)->create(['name' => 'Full Metal Panic!']);
    SeriesVolume::factory()->for($this->series)->create(['volume_number' => '1', 'volume_sort' => 1, 'isbns' => ['9781413900002', '9781413900064']]);
    SeriesVolume::factory()->for($this->series)->create(['volume_number' => '2', 'volume_sort' => 2, 'isbns' => []]);
    $this->book = CollectionObject::factory()->for($this->user)->create([
        'category_id' => $this->books->id, 'serie_id' => $this->series->id, 'barcode' => '9781413900064', 'name' => 'Full Metal Panic! Volume 2',
    ]);
    $this->actingAs($this->user);
});

it('owns the volume of the item\'s own number when the source lists its ISBN under another', function () {
    BookDetail::query()->create(['object_id' => $this->book->id, 'volume' => '2', 'volume_sort' => 2, 'volume_manual' => true]);

    $this->get(route('library.series', $this->series))
        ->assertSee('data-volume="1" data-state="missing"', false)
        ->assertSee('data-volume="2" data-state="owned"', false);
});

it('still matches by ISBN when the item has no volume number', function () {
    $this->get(route('library.series', $this->series))
        ->assertSee('data-volume="1" data-state="owned"', false);
});

it('marks a volume set on the edit form as set by hand', function () {
    BookDetail::query()->create(['object_id' => $this->book->id, 'volume' => '1', 'volume_sort' => 1]);

    $this->put(route('objects.update', $this->book), [
        'name' => $this->book->name,
        'name_romanized' => $this->book->name_romanized,
        'serie_id' => $this->series->id,
        'languages' => [Language::query()->where('code', 'en')->sole()->id],
        'volume' => '2',
    ])->assertSessionHasNoErrors();

    expect($this->book->bookDetail()->first())->volume->toBe('2')->volume_manual->toBeTrue();
});

it('marks a volume set in the series picker as set by hand', function () {
    BookDetail::query()->create(['object_id' => $this->book->id, 'volume' => '1', 'volume_sort' => 1]);

    $this->put(route('objects.series', $this->book), ['serie_id' => $this->series->id, 'series_volume' => '2'])->assertSessionHasNoErrors();

    expect($this->book->bookDetail()->first())->volume->toBe('2')->volume_manual->toBeTrue();
});

it('keeps a hand-set volume when the series syncs', function () {
    BookDetail::query()->create(['object_id' => $this->book->id, 'volume' => '2', 'volume_sort' => 2, 'volume_manual' => true]);
    $this->series->update(['external_source' => 'hardcover', 'external_id' => '123']);

    $this->mock(SeriesLookupManager::class)->shouldReceive('volumes')->andReturn(collect([
        new SeriesVolumeData(volume: VolumeNumber::fromNumeric(1), isbns: [Isbn::tryFrom('9781413900064')]),
    ]));
    (new SyncSeriesVolumes($this->series))->handle(app(SeriesLookupManager::class));

    expect($this->book->bookDetail()->first()->volume)->toBe('2');
});
