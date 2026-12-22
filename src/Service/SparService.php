<?php

namespace App\Service;

use App\Entity\Product;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Reads Spar's online shop, which runs on the Instaleap platform, through the GraphQL API its pages use.
 *
 * The API answers only requests with the shop's key, which the shop sends to every visitor inside its home page. The key
 * is read from there rather than stored in the code, so a changed key does not stop the sync.
 */
class SparService extends AbstractShopService
{
    public const URL = 'https://online.spar.si/';
    public const API_URL = 'https://deadpool.unified-jennet.instaleap.io/api/v3';
    public const ITEMS_PER_PAGE = 500;
    private const CLIENT_ID = 'SPAR_SLOVENIA';
    /** The store whose prices the shop shows to visitors that have not chosen one. */
    private const STORE_REFERENCE = '81701';
    private const API_KEY_CACHE_KEY = 'spar_api_key';
    /** Seconds; shorter than the time between two nightly runs, so each run reads the key again. */
    private const API_KEY_LIFETIME = 3600;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * All products of a category that can be ordered now, sub-categories included.
     */
    public function getProductsData(string $category): array
    {
        $data = [];
        $page = 1;
        do {
            $result = $this->getPage($category, $page);
            foreach ($result['category']['products'] as $item) {
                if ($item = $this->parseItem($item)) {
                    $data[] = $item;
                }
            }
        } while ($page++ < $result['pagination']['pages']);

        return $data;
    }

    private function getPage(string $category, int $page): array
    {
        $response = $this->curlRequest(self::API_URL, [
            'operationName' => 'GetProductsByCategory',
            'variables' => [
                'input' => [
                    'clientId' => self::CLIENT_ID,
                    'storeReference' => self::STORE_REFERENCE,
                    'categoryReference' => $category,
                    'currentPage' => $page,
                    'pageSize' => self::ITEMS_PER_PAGE,
                ],
            ],
            'query' => 'query GetProductsByCategory($input: GetProductsByCategoryInput!) { getProductsByCategory(getProductsByCategoryInput: $input) { category { products { sku name price ean subUnit subQty isActive isAvailable promotion { type isActive endDateTime conditions { price quantity } } } } pagination { pages } } }',
        ], ['dpl-api-key: '.$this->getApiKey()]);

        $result = $response['data']['getProductsByCategory'] ?? null;
        if (!is_array($result['category']['products'] ?? null) || !is_int($result['pagination']['pages'] ?? null)) {
            // the key may have changed: read it again when the batch is retried
            $this->cache->deleteItem(self::API_KEY_CACHE_KEY);

            throw new \Exception("No products found for category: $category, page $page (".($response['errors'][0]['message'] ?? 'unexpected response').')');
        }
        if (!$result['category']['products'] && $page <= $result['pagination']['pages']) {
            // accepting it would let the sync soft-delete the products of this page
            throw new \Exception("No products found for category: $category, page $page (empty, but the category has {$result['pagination']['pages']} pages)");
        }

        return $result;
    }

    private function parseItem(array $item): ?array
    {
        if (!$item['isActive'] || !$item['isAvailable'] || !$item['price']) {
            return null;
        }

        $regularPrice = $item['price'];
        $price = $this->getSalePrice($item) ?? $regularPrice;
        $onSale = $price < $regularPrice;

        if ($item['subQty'] > 0) {
            $unit = $item['subUnit'];
            if ($item['subQty'] < 1) {
                // Spar labels some amounts in kg or l as g or ml: 0.062 "G" is a pack of 62 g
                $unit = ['G' => 'KG', 'ML' => 'L'][$unit] ?? $unit;
            }
            // not the API's unit price: it has 3 decimals, too few for a price per gram
            [$unit, $unitQuantity, $unitPrice] = $this->unitPriceCalculation($unit, $price / $item['subQty'], $price);
        } else {
            $unit = $unitQuantity = $unitPrice = null;
        }

        return [
            'source' => Product::SOURCE_SPAR,
            'url' => self::URL.'p/'.$item['sku'],
            'title' => trim($item['name']),
            'unit' => $unit,
            'unitQuantity' => $unitQuantity,
            'unitPrice' => $unitPrice,
            'price' => $price,
            'regularPrice' => $regularPrice,
            'discount' => $this->getDiscount($price, $regularPrice),
            'ean' => $this->parseEan(implode(',', $item['ean'] ?? [])),
            'productId' => $item['sku'],
            'promotionEndsDate' => $onSale && $item['promotion']['endDateTime']
                ? (new \DateTime($item['promotion']['endDateTime']))->setTimezone(new \DateTimeZone('Europe/Ljubljana'))
                : null,
        ];
    }

    /**
     * The price of one piece on sale. Null without a sale, for an offer on several pieces (type "nx$"), and for a sale
     * price that is not below the regular one, which is a mistake in Spar's data.
     */
    private function getSalePrice(array $item): ?float
    {
        $promotion = $item['promotion'];
        $condition = $promotion['conditions'][0] ?? null;
        if (!$condition || !$promotion['isActive'] || 'specialPrice' !== $promotion['type'] || $condition['quantity'] > 1) {
            return null;
        }

        return $condition['price'] > 0 && $condition['price'] < $item['price'] ? $condition['price'] : null;
    }

    private function getApiKey(): string
    {
        $item = $this->cache->getItem(self::API_KEY_CACHE_KEY);
        if ($item->isHit()) {
            return $item->get();
        }

        // the key is in JSON inside a JavaScript string, so its quotes are escaped: \"dplApiKey\":\"...\"
        if (!preg_match('/dplApiKey\\\\*":\\\\*"([^"\\\\]+)/', $this->getHomePage(), $matches)) {
            throw new \Exception('No API key found in the home page of Spar');
        }

        $this->cache->save($item->set($matches[1])->expiresAfter(self::API_KEY_LIFETIME));

        return $matches[1];
    }

    protected function getHomePage(): string
    {
        return (string) file_get_contents(self::URL, false, $this->streamContext());
    }
}
