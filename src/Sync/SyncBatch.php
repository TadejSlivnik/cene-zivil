<?php

namespace App\Sync;

final readonly class SyncBatch
{
    public function __construct(
        /** Normalized items, see AbstractShopService. */
        public array $items,
        /** The cursor of the next batch, null when this was the last one. */
        public ?int $nextCursor,
    ) {
    }

    /**
     * For shops synced from a fixed list (of categories): fetches $list[$cursor] with $fetch.
     *
     * @template T
     *
     * @param list<T>            $list
     * @param callable(T): array $fetch
     */
    public static function fromList(array $list, int $cursor, callable $fetch): self
    {
        if (!array_key_exists($cursor, $list)) {
            return new self([], null);
        }

        return new self($fetch($list[$cursor]), $cursor + 1 < count($list) ? $cursor + 1 : null);
    }

    /**
     * For paginated shops that send the size of their catalog: the page that reaches $total is the last one, however
     * many items it has.
     */
    public static function fromTotal(array $items, int $cursor, int $pageSize, int $total): self
    {
        return new self($items, ($cursor + 1) * $pageSize < $total ? $cursor + 1 : null);
    }
}
