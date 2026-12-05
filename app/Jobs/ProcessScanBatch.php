<?php

namespace App\Jobs;

use App\Actions\Scan\AddScannedObject;
use App\Actions\Series\DetectSeries;
use App\Models\CollectionObject;
use App\Models\ScanBatch;
use App\Models\ScanBatchItem;
use App\Models\User;
use App\Services\ApiCallLogger;
use App\Services\Catalogue\CatalogueLookupManager;
use App\Support\Catalogue\CatalogueContext;
use App\Support\Scan\ScanSetup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * Commits a batch scan (guidelines §4.2): looks every pending item up and adds the ones
 * found, owned or to the wishlist as the batch says. Runs on the queue; re-running only
 * touches items still pending. A batch deleted in the meantime drops the job quietly.
 */
#[DeleteWhenMissingModels]
class ProcessScanBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Long: every NDL call waits for a slot in the app-wide budget (NdlRateLimiter). */
    public int $timeout = 3600;

    public function __construct(public ScanBatch $batch) {}

    public function handle(CatalogueLookupManager $catalogue, AddScannedObject $add, DetectSeries $series): void
    {
        $this->batch->update(['status' => ScanBatch::PROCESSING]);
        $user = $this->batch->user;
        $setup = $this->batch->setup();
        $context = $this->batch->context();

        $this->batch->items()->where('status', 'pending')->each(fn (ScanBatchItem $item) => Context::scope(
            // Every API call logged while handling this code is linked to it (raw data for admins).
            fn () => $this->handleItem($item, $catalogue, $add, $series, $user, $setup, $context),
            hidden: [ApiCallLogger::SCAN_BATCH_ITEM => $item->id],
        ));

        $this->batch->update(['status' => ScanBatch::DONE, 'finished_at' => now()]);
    }

    private function handleItem(
        ScanBatchItem $item,
        CatalogueLookupManager $catalogue,
        AddScannedObject $add,
        DetectSeries $series,
        User $user,
        ScanSetup $setup,
        CatalogueContext $context,
    ): void {
        $existing = CollectionObject::query()->ownedBy($user)->where('barcode', $item->barcode)->first();

        if ($existing !== null) {
            // No lookup needed: promote a wanted item on an Own batch, else report it.
            $promoted = AddScannedObject::promoteIfAcquired($existing, $setup->ownership)->wasChanged('ownership');
            $item->update([
                'status' => $promoted ? 'promoted' : ($existing->isOwned() ? 'already_owned' : 'already_wanted'),
                'object_id' => $existing->id,
            ]);

            return;
        }

        try {
            $outcome = $catalogue->lookup($item->barcode, $context);

            if ($outcome->invalidBarcode) {
                $item->update(['status' => 'invalid', 'message' => 'Not a valid barcode for this category.']);
            } elseif ($outcome->failed()) {
                // No catalogue answered at all: unknown, not "not found". Retrying can help.
                $item->update(['status' => 'failed', 'message' => "No answer from {$outcome->unavailableNames()}. Try again later."]);
            } elseif ($outcome->result === null) {
                $item->update(['status' => 'not_found', 'message' => $outcome->missingKeys
                    ? 'Not found. Adding your '.collect($outcome->missingKeys)->map->label()->join(', ').' key may help.'
                    : null]);
            } else {
                $object = $add->handle($user, $setup, $outcome->result);
                $item->update(['status' => 'added', 'object_id' => $object->id]);
                $this->detectSeries($series, $object, $setup->language->code);
            }
        } catch (Throwable $e) {
            report($e);
            $item->update(['status' => 'failed', 'message' => 'Something went wrong; try scanning it again.']);
        }
    }

    /**
     * High confidence is applied, anything less becomes a suggestion on the item page
     * (plan series-detection-from-isbn §7 decision 1). A failure here leaves the item added.
     */
    private function detectSeries(DetectSeries $series, CollectionObject $object, string $language): void
    {
        try {
            $series->handle($object, $language);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
