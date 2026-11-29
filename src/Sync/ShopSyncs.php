<?php

namespace App\Sync;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every ShopSync, by source.
 */
class ShopSyncs
{
    /** @var array<string, ShopSync> */
    private array $syncs = [];

    /**
     * @param iterable<ShopSync> $syncs
     */
    public function __construct(#[AutowireIterator(ShopSync::class)] iterable $syncs)
    {
        foreach ($syncs as $sync) {
            $this->syncs[$sync->getSource()] = $sync;
        }
    }

    public function get(string $source): ShopSync
    {
        return $this->syncs[$source] ?? throw new \InvalidArgumentException(sprintf('No sync for source "%s". Known: %s', $source, implode(', ', $this->getSources())));
    }

    /**
     * @return list<string>
     */
    public function getSources(): array
    {
        return array_keys($this->syncs);
    }
}
