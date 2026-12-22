<?php

namespace App\Tests\Support;

use App\Sync\MessageHandler\SyncBatchHandler;
use App\Sync\ShopSync;
use App\Sync\SyncBatch;

/**
 * A ShopSync that returns (or throws) what the test queued per cursor, and records the cursors fetched.
 */
final class FakeShopSync implements ShopSync
{
    /** @var list<int> */
    public array $fetched = [];

    /**
     * A \Closure result is called during the fetch and returns the batch, to act while a batch is being fetched.
     *
     * @param array<int, SyncBatch|\Throwable|(\Closure(): SyncBatch)|list<SyncBatch|\Throwable|(\Closure(): SyncBatch)>> $batches cursor => result, or results per attempt
     */
    public function __construct(
        private readonly string $source,
        private array $batches,
        private readonly ?int $deleteProductsOlderThanDays = 3,
        private readonly int $delayMs = SyncBatchHandler::DELAY_MS,
    ) {
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function fetch(int $cursor): SyncBatch
    {
        $this->fetched[] = $cursor;

        $result = $this->batches[$cursor] ?? new SyncBatch([], null);
        if (is_array($result)) {
            $result = array_shift($this->batches[$cursor]);
        }
        if ($result instanceof \Closure) {
            $result = $result();
        }

        if ($result instanceof \Throwable) {
            throw $result;
        }

        return $result;
    }

    public function getDelayMs(): int
    {
        return $this->delayMs;
    }

    public function getDeleteProductsOlderThanDays(): ?int
    {
        return $this->deleteProductsOlderThanDays;
    }
}
