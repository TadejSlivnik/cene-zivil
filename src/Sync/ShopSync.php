<?php

namespace App\Sync;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One shop's catalog, fetched in batches (a page or a category). SyncBatchHandler walks the cursor from 0 until
 * fetch() returns no next cursor.
 */
#[AutoconfigureTag]
interface ShopSync
{
    /** A Product::SOURCE_* constant. */
    public function getSource(): string;

    /**
     * Fetches the batch at $cursor. A cursor past the end returns an empty, final batch, so a failed batch can be
     * skipped by moving on to $cursor + 1.
     */
    public function fetch(int $cursor): SyncBatch;

    /** Pause before the next batch; SyncBatchHandler::DELAY_MS unless the shop's server needs a longer one. */
    public function getDelayMs(): int;

    /** After a completed run, soft-delete the source's products not updated for this many days; null never does. */
    public function getDeleteProductsOlderThanDays(): ?int;
}
