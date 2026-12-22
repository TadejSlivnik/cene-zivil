<?php

namespace App\Service;

use App\Entity\Product;
use Psr\Log\LoggerInterface;

class DmService extends AbstractShopService
{
    /** DM returns no more products than this for a search, whatever the page size, and nothing on later pages. */
    public const MAX_RESULTS = 1000;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Reports a search that has more products than DM returned; the ones it returned are still stored.
     *
     * @param int|null $priceFrom lowest price in euros, included
     * @param int|null $priceTo   highest price in euros, included
     */
    public function getProductsData(string $category, ?int $priceFrom = null, ?int $priceTo = null): array
    {
        $url = "https://product-search.services.dmtech.com/si/search/crawl?allCategories.id=$category&pageSize=".self::MAX_RESULTS.'&searchType=editorial-search&sort=editorial_relevance';
        if (null !== $priceFrom) {
            $url .= "&price.value.from=$priceFrom";
        }
        if (null !== $priceTo) {
            $url .= "&price.value.to=$priceTo";
        }

        $items = $this->getJson($url);
        if (!$items) {
            throw new \Exception("No data found for category: $category");
        }

        $count = $items['count'] ?? 0;
        $items = $items['products'];
        if ($count > count($items)) {
            // the details stay off the first line, which is what Discord deduplicates on
            $this->logger->error("Sync dm: DM returned only a part of the products, split the price range in DmSync\nCategory {category}, price {from} to {to}: {returned} of {count}", [
                'category' => $category,
                'from' => $priceFrom ?? 'any',
                'to' => $priceTo ?? 'any',
                'returned' => count($items),
                'count' => $count,
            ]);
        }

        $data = [];
        foreach ($items as $item) {
            $item = $item['tileData'];
            unset($item['variants']);
            unset($item['rating']);
            unset($item['images']);

            $price = $item['trackingData']['price'];
            $unit = trim($item['price']['tileInfos'][0], ' )');
            $unit = explode(' | ', $unit)[0]; // Remove everything after |
            $unit = explode('(', $unit)[1];
            $unit = array_map('trim', explode('za', $unit));
            $unitPrice = $this->parsePrice($unit[0]);
            $unit = $unit[1] ?? '';

            [$unit, $unitQuantity, $unitPrice] = $this->unitPriceCalculation($unit, $unitPrice, $price);

            // only a product on sale has a previous price, as text: "3,65 €"
            $previousPrice = $item['price']['price']['previous']['value'] ?? null;
            $regularPrice = null !== $previousPrice ? $this->parsePrice($previousPrice) : $price;

            $data[] = [
                'source' => Product::SOURCE_DM,
                'url' => 'https://www.dm.si/'.ltrim($item['self'], '/'),
                'title' => implode(', ', array_filter([$item['title']['preheadline'] ?? '', $item['title']['tileHeadline']])),
                'unit' => $unit,
                'unitQuantity' => $unitQuantity,
                'unitPrice' => $unitPrice,
                'price' => $price,
                'regularPrice' => $regularPrice,
                'discount' => $this->getDiscount($price, $regularPrice),
                'ean' => $this->parseEan($item['gtin']),
                'productId' => $item['dan'],
            ];
        }

        return $data;
    }
}
