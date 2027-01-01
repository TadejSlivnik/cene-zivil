<?php

namespace App\Service;

use App\Entity\Product;

class HoferService extends AbstractShopService
{
    public const ITEMS_PER_PAGE = 60; // Max allowed by the API

    /**
     * A page's products, and the number of products in the whole catalog. A page before the last one can have fewer
     * than ITEMS_PER_PAGE.
     *
     * @return array{items: list<array>, total: int}
     */
    public function getProductsData(int $page): array
    {
        $limit = self::ITEMS_PER_PAGE;
        $offset = $page * $limit;
        $url = "https://api.hofer.si/v3/product-search?currency=EUR&serviceType=walk-in&limit=$limit&offset=$offset&sort=relevance";

        $response = $this->getJson($url);
        $total = $response['meta']['pagination']['totalCount'] ?? null;
        if (!is_int($total)) {
            throw new \Exception('No data found');
        }

        $data = [];
        foreach ($response['data'] as $item) {
            $title = implode(', ', array_filter([$item['brandName'], $item['name']]));

            $price = (float) ($item['price']['amount'] / 100.0);
            $regularPrice = $price;

            $unit = $item['price']['comparisonDisplay'] ?: null;
            $unit = $this->parseUnit($unit);
            $unitPrice = $item['price']['comparison'] ? (float) ($item['price']['comparison'] / 100.0) : null;
            if (!$unitPrice && 'kos' == $unit) {
                $unitPrice = (float) ($item['price']['amount'] / 100.0);
            }

            $unitQuantity = null;
            if ($unit && $unitPrice) {
                [$unit, $unitQuantity, $unitPrice] = $this->unitPriceCalculation($unit, $unitPrice, $price);
            }

            $data[] = [
                'source' => Product::SOURCE_HOFER,
                'url' => 'https://hofer.si/izdelek/'.$item['urlSlugText'].'-'.$item['sku'],
                'title' => $title,
                'unit' => $unit,
                'unitQuantity' => $unitQuantity,
                'unitPrice' => $unitPrice,
                'price' => $price,
                'regularPrice' => $regularPrice,
                'discount' => $this->getDiscount($price, $regularPrice),
                'ean' => null,
                'productId' => $item['sku'],
            ];
        }

        return ['items' => $data, 'total' => $total];
    }

    protected function streamContext()
    {
        // Hofer returns HTTP 403 when the request has no User-Agent.
        $context = parent::streamContext();
        stream_context_set_options($context, ['http' => ['user_agent' => 'CeneZivil/1.0 (+https://www.cene-zivil.si/)']]);

        return $context;
    }

    private function parseUnit(?string $unit): string
    {
        // example: "11,20 €/1 kg"
        if (!$unit) {
            return 'kos';
        }
        $unitPart = explode('/', $unit)[1] ?? null;
        if ($unitPart) {
            $unitPart = trim($unitPart);
            if (str_contains($unitPart, ' ')) {
                $unitPart = explode(' ', $unitPart);
                $unitPart = end($unitPart);
            }

            return $unitPart;
        }

        return 'kos';
    }
}
