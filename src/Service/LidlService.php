<?php

namespace App\Service;

use App\Entity\Product;

class LidlService extends AbstractShopService
{
    /** The most entries Lidl's API returns per request, however many are asked for. */
    public const ITEMS_PER_PAGE = 60;

    /**
     * The raw entries of a result page, and the number of entries in the whole catalog. Lidl sends neither for a page
     * past the end, so that page throws.
     *
     * A page with fewer than ITEMS_PER_PAGE entries before the end of the catalog throws too: Lidl returns fewer per
     * request than that, and the next page would leave the missing ones out.
     *
     * @return array{items: array, total: int}
     */
    public function getPage(int $page): array
    {
        if ($page < 1) {
            throw new \InvalidArgumentException('Page number must be greater than 0.');
        }

        $itemsPerPage = self::ITEMS_PER_PAGE;
        $offset = ($page - 1) * $itemsPerPage;
        $url = "https://www.lidl.de/q/api/search?offset=$offset&fetchsize=$itemsPerPage&locale=sl_SI&assortment=SI&version=2.1.0";

        $response = $this->getJson($url);
        $items = $response['items'] ?? null;
        $total = $response['numFound'] ?? null;
        if (!is_array($items) || !is_int($total)) {
            throw new \Exception('No data found.');
        }

        $count = count($items);
        if ($count < $itemsPerPage && $offset + $count < $total) {
            throw new \Exception("Lidl returned $count of the $itemsPerPage products asked for at offset $offset, before the end of its $total products.");
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Normalizes a page's entries; entries without an id, a title or product data are skipped.
     */
    public function parseItems(array $entries): array
    {
        $items = array_column($entries, 'gridbox');

        $data = [];
        foreach ($items as $item) {
            $productId = $item['id'] ?? null;
            $title = $item['meta']['fullTitle'] ?? null;
            $item = $item['data'] ?? null;
            if (!$productId || !$title || !$item) {
                continue;
            }
            $title = trim($title);

            $url = 'https://www.lidl.si/'.ltrim($item['canonicalPath'], '/');

            if ($item['lidlPlus']) {
                // with several Lidl Plus offers, the first one is used
                $priceData = $item['lidlPlus'][0]['price'];
                // its old price and discount come with the prices per region
                $regions = $item['regionsPrices'] ?? [];
                $regionPrice = $regions['currentLidlPlusPrice'] ?? array_column($regions, 'currentLidlPlusPrice')[0] ?? [];
                $priceData += array_intersect_key($regionPrice['price'] ?? [], ['oldPrice' => true, 'discount' => true]);
            } else {
                $priceData = $item['price'];
            }

            $price = $priceData['price'];
            $regularPrice = isset($priceData['oldPrice']) && $priceData['oldPrice'] ? $priceData['oldPrice'] : $price;

            if (isset($priceData['basePrice']['text'])) {
                $unit = $priceData['basePrice']['text'];
                $unit = explode('=', $unit);
                if (2 == sizeof($unit)) {
                    $unitPrice = $this->parsePrice(trim($unit[1]));
                    $unit = trim($unit[0]);
                } else {
                    $unit = 'kos';
                    $unitPrice = $price;
                }
            } else {
                $unit = 'kos';
                $unitPrice = $price;
            }

            $discount = $priceData['discount']['percentageDiscount'] ?? $this->getDiscount($price, $regularPrice);

            [$unit, $unitQuantity, $unitPrice] = $this->unitPriceCalculation($unit, $unitPrice, $price);

            $promotionEndsDate = $item['storeEndDate'] ?? null;
            $promotionEndsDate = $promotionEndsDate ? (new \DateTime())->setTimestamp($promotionEndsDate)->setTimezone(new \DateTimeZone('Europe/Ljubljana')) : null;

            $data[] = [
                'source' => Product::SOURCE_LIDL,
                'url' => $url,
                'title' => $title,
                'unit' => $unit,
                'unitQuantity' => $unitQuantity,
                'unitPrice' => $unitPrice,
                'price' => $price,
                'regularPrice' => $regularPrice,
                'discount' => $discount,
                'ean' => null,
                'productId' => $productId,
                'promotionEndsDate' => $promotionEndsDate,
            ];
        }

        return $data;
    }
}
