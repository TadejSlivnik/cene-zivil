<?php

namespace App\Service;

use App\Entity\Product;

class MercatorService extends AbstractShopService
{
    public function getProductsData(string $category): array
    {
        $itemsPerPage = 1750;
        $url = "https://mercatoronline.si/products/browseProducts/getProducts?limit=$itemsPerPage&offset=0&filterData[categories]=$category";

        $items = $this->getJson($url);
        if (!$items) {
            throw new \Exception('No data found');
        }

        $data = [];
        $items = $items['products'];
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
