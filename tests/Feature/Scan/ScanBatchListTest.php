<?php

use App\Jobs\ProcessScanBatch;
use App\Models\Category;
use App\Models\CollectionObject;
use App\Models\Language;
use App\Models\ScanBatch;
use App\Models\User;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(CatalogueSeeder::class);
    $this->user = User::factory()->withApiKeys()->create();
    $this->books = Category::query()->whereNull('parent_id')->where('slug', 'books')->sole();
    $this->ja = Language::query()->where('code', 'ja')->sole();
});

function listTestBatch(User $user, string $status, array $statuses = []): ScanBatch
{
    $batch = new ScanBatch([
        'category_id' => test()->books->id,
        'language_id' => test()->ja->id,
        'ownership' => 'owned',
        'status' => $status,
    ]);
    $batch->forceFill(['user_id' => $user->id])->save();

    foreach ($statuses as $i => $itemStatus) {
        $batch->items()->create(['barcode' => '97840000000'.$i, 'status' => $itemStatus]);
    }

    return $batch;
}

it('lists the user\'s own batches, not other users\'', function () {
    $draft = listTestBatch($this->user, ScanBatch::DRAFT, ['pending', 'pending']);
    $done = listTestBatch($this->user, ScanBatch::DONE, ['added', 'failed', 'not_found']);
    $theirs = listTestBatch(User::factory()->create(), ScanBatch::DONE);

    $this->actingAs($this->user)->get(route('scan.batches.index'))
        ->assertOk()
        ->assertSee('Your scan batches')
        ->assertSee('data-batch="'.$draft->id.'"', false)
        ->assertSee('data-batch="'.$done->id.'"', false)
        ->assertDontSee('data-batch="'.$theirs->id.'"', false)
        ->assertSee(route('scan.batches.show', $draft))
        ->assertSee('Continue')
        ->assertSee('1 / 3')
        ->assertSee('data-failed="1"', false);
});

it('links to the batch list from the library and a batch, once there is one', function () {
    $this->actingAs($this->user)->get(route('home'))->assertDontSee(route('scan.batches.index'));
    $this->get(route('scan.batches.index'))->assertSee('No batch scans yet');

    $batch = listTestBatch($this->user, ScanBatch::DRAFT);

    $this->get(route('home'))->assertSee(route('scan.batches.index'));
    $this->get(route('scan.batches.show', $batch))->assertSee(route('scan.batches.index'));
});

it('lets the owner delete a batch that was not committed, with its codes', function () {
    $owned = CollectionObject::factory()->for($this->user)->create();
    $draft = listTestBatch($this->user, ScanBatch::DRAFT, ['pending', 'pending']);
    $done = listTestBatch($this->user, ScanBatch::DONE, ['added']);

    $this->actingAs($this->user)->get(route('scan.batches.index'))
        ->assertSee('data-delete-batch="'.$draft->id.'"', false)
        ->assertDontSee('data-delete-batch="'.$done->id.'"', false);
    $this->get(route('scan.batches.show', $draft))->assertSee('Delete this batch');

    $this->delete(route('scan.batches.destroy', $draft))
        ->assertRedirect(route('scan.batches.index'))
        ->assertSessionHas('status', 'Batch deleted.');

    expect($draft->fresh())->toBeNull()
        ->and(DB::table('scan_batch_items')->where('scan_batch_id', $draft->id)->count())->toBe(0)
        ->and($done->fresh())->not->toBeNull()
        ->and($owned->fresh())->not->toBeNull();
});

it('refuses to delete a committed batch, and keeps what it added', function (string $status) {
    $batch = listTestBatch($this->user, $status, ['pending']);
    $object = CollectionObject::factory()->for($this->user)->create();
    $batch->items()->first()->update(['status' => 'added', 'object_id' => $object->id]);

    $this->actingAs($this->user)->get(route('scan.batches.show', $batch))->assertDontSee('Delete this batch');
    $this->delete(route('scan.batches.destroy', $batch))->assertStatus(409);

    expect($batch->fresh())->not->toBeNull()
        ->and($batch->items()->count())->toBe(1)
        ->and($object->fresh())->not->toBeNull();
})->with([ScanBatch::QUEUED, ScanBatch::PROCESSING, ScanBatch::DONE]);

it('does not let another user delete a batch', function () {
    $batch = listTestBatch($this->user, ScanBatch::DRAFT, ['pending']);

    $this->actingAs(User::factory()->create())
        ->delete(route('scan.batches.destroy', $batch))
        ->assertNotFound();

    expect($batch->fresh())->not->toBeNull()->and($batch->items()->count())->toBe(1);
});

it('drops a queued lookup quietly when its batch is gone', function () {
    $batch = listTestBatch($this->user, ScanBatch::QUEUED, ['pending']);
    $job = new ProcessScanBatch($batch);
    $batch->delete();

    dispatch($job);

    expect(ScanBatch::query()->count())->toBe(0)
        ->and(DB::table('scan_batch_items')->count())->toBe(0);
});
