<?php

namespace App\Service;

use App\Entity\Product;
use Psr\Log\LoggerInterface;

class MercatorService extends AbstractShopService
{
    /** Products asked for per category. */
    public const MAX_RESULTS = 1750;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Reports a category that fills the limit, because it may have more products; the ones returned are still stored.
     */
    public function getProductsData(string $category): array
    {
        $url = 'https://mercatoronline.si/products/browseProducts/getProducts?limit='.self::MAX_RESULTS."&offset=0&filterData[categories]=$category";

        $items = $this->getJson($url);
        if (!$items) {
            throw new \Exception('No data found');
        }

        $data = [];
        $items = $items['products'];
        if (count($items) >= self::MAX_RESULTS) {
            // the details stay off the first line, which is what Discord deduplicates on
            $this->logger->error("Sync mercator: a category reached the product limit, read further pages in MercatorService\nCategory {category}: {returned} products", [
                'category' => $category,
                'returned' => count($items),
            ]);
        }
        foreach ($items as $item) {
            if (!isset($item['data'])) {
                continue;
            }

            $unit = $item['data']['price_per_unit_base'];
            $unitPrice = $item['data']['price_per_unit'];

            if (!$unit || !$unitPrice) {
                if ('kos' == strtolower($item['data']['invoice_unit'])) {
                    $unit = 'kos';
                    $unitPrice = $item['data']['current_price'];
                }
            }

            $price = (float) $item['data']['current_price'];

            [$unit, $unitQuantity, $unitPrice] = $this->unitPriceCalculation($unit, $unitPrice, $price);

            $regularPrice = (float) $item['data']['normal_price'] ?: $price;

            $data[] = [
                'source' => Product::SOURCE_MERCATOR,
                'url' => 'https://mercatoronline.si/'.ltrim($item['url'], '/'),
                'title' => $item['data']['name'],
                'unit' => $unit,
                'unitQuantity' => $unitQuantity,
                'unitPrice' => $unitPrice,
                'price' => $price,
                'regularPrice' => $regularPrice,
                'discount' => $this->getDiscount($price, $regularPrice),
                'ean' => $this->parseEan(implode(',', array_column($item['data']['gtins'], 'gtin'))),
                'productId' => $item['itemId'],
            ];
        }

        return $data;
    }
}
