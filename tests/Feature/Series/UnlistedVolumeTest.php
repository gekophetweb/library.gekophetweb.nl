<?php

use App\Enums\OwnershipStatus;
use App\Models\BookDetail;
use App\Models\Category;
use App\Models\CollectionObject;
use App\Models\Series;
use App\Models\SeriesVolume;
use App\Models\User;
use Database\Seeders\CatalogueSeeder;
use Laravel\Sanctum\Sanctum;

/*
 * Eureka Seven: Gravity Boys & Lifting Girls as Hardcover listed it in production: only
 * volume 2 (9781594097607). The owner's volume 1 (9781594097591) fills that gap.
 */

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->user = User::factory()->create();
    $this->books = Category::query()->where('slug', 'books')->sole();
    $this->series = Series::factory()->for($this->user)->create(['name' => 'Eureka Seven: Gravity Boys & Lifting Girls']);
    SeriesVolume::factory()->for($this->series)->create(['volume_number' => '2', 'volume_sort' => 2, 'isbns' => ['9781594097607']]);

    $this->book = function (string $barcode, ?string $volume, OwnershipStatus $ownership = OwnershipStatus::Owned): CollectionObject {
        $object = CollectionObject::factory()->for($this->user)->create([
            'category_id' => $this->books->id, 'serie_id' => $this->series->id, 'barcode' => $barcode,
            'name' => 'Gravity Boys and Lifting Girls', 'ownership' => $ownership,
        ]);

        if ($volume !== null) {
            BookDetail::query()->create(['object_id' => $object->id, 'volume' => $volume, 'volume_sort' => (float) $volume]);
        }

        return $object;
    };

    ($this->book)('9781594097607', '2');
    $this->actingAs($this->user);
});

it('shows an owned volume the source does not list as that volume', function () {
    ($this->book)('9781594097591', '1');

    $this->get(route('library.series', $this->series))
        ->assertSeeInOrder(['data-volume="1" data-state="owned"', 'data-volume="2" data-state="owned"'], false)
        ->assertSee('You own 2 of 2 volumes')
        ->assertSee('9781594097591')
        ->assertDontSee('Not matched to a known volume');
});

it('shows a wishlisted volume the source does not list as wanted', function () {
    ($this->book)('9781594097591', '1', OwnershipStatus::Wishlist);

    $this->get(route('library.series', $this->series))
        ->assertSee('data-volume="1" data-state="wanted"', false)
        ->assertSee('You own 1 of 2 volumes');
});

it('fills an unlisted number once', function () {
    ($this->book)('9781594097591', '1');
    ($this->book)('9780000000002', '1');

    $this->get(route('library.series', $this->series))
        ->assertSee('You own 2 of 2 volumes')
        ->assertSee('Not matched to a known volume');
});

it('leaves an item without a volume number unmatched', function () {
    ($this->book)('9781594097591', null);

    $this->get(route('library.series', $this->series))
        ->assertDontSee('data-volume="1"', false)
        ->assertSee('Not matched to a known volume');
});

it('adds nothing to a series without a volume list', function () {
    $series = Series::factory()->for($this->user)->create(['name' => 'Unlisted']);
    CollectionObject::factory()->for($this->user)->create(['category_id' => $this->books->id, 'serie_id' => $series->id, 'barcode' => '9781594097591'])
        ->bookDetail()->create(['volume' => '1', 'volume_sort' => 1]);

    $this->get(route('library.series', $series))
        ->assertDontSee('data-volume="1"', false)
        ->assertSee('1 item');
});

it('marks the volume as not listed by the source in the API', function () {
    ($this->book)('9781594097591', '1');
    Sanctum::actingAs($this->user);

    $this->getJson("/api/v1/series/{$this->series->id}")
        ->assertOk()
        ->assertJsonPath('data.volumes.0.volume_number', '1')
        ->assertJsonPath('data.volumes.0.state', 'owned')
        ->assertJsonPath('data.volumes.0.listed', false)
        ->assertJsonPath('data.volumes.1.listed', true);
});
