<?php

namespace App\Service;

use App\Entity\Product;
use Psr\Cache\CacheItemPoolInterface;

class TusService extends AbstractShopService
{
    public const URL = 'https://hitrinakup.com/graphql';
    public const STORE_ID = '5861';
    /** Days a sub-category that had products may not come back as null, see getProductsData(). */
    private const REMEMBER_PRODUCTS_DAYS = 14;

    protected $apiVersion;
    protected $sessionId;

    protected CacheItemPoolInterface $cache;

    public function __construct(CacheItemPoolInterface $cache)
    {
        $this->cache = $cache;
    }

    /**
     * Tuš answers null both for an empty sub-category and for one it doesn't know. A null is therefore an error while
     * the sub-category had products recently: accepting it would let the sync soft-delete them without an alert.
     *
     * The cost: when Tuš really empties a sub-category, its batch is skipped and reported every night until
     * REMEMBER_PRODUCTS_DAYS pass, and a run with a skipped batch deletes none of Tuš's stale products.
     * Three such sub-categories in a row even abort the run (SyncBatchHandler::MAX_CONSECUTIVE_SKIPS), so the ones after
     * them keep their old prices. That is accepted: it is unlikely, and if Tuš answers null for everything, the run must
     * stop early.
     */
    public function getProductsData(string $category, string $subCategory): array
    {
        $data = [
            'operationName' => 'getItemsForSelectedSubCategory',
            'variables' => [
                'categoriesLimit' => 3000,
                'categoriesSkip' => 0,
                'categoryName' => $category,
                'cypherQuery' => '123a17d4-b159-4976-ac50-8590059b48c0',
                'date' => (new \DateTime())->format('D M d Y'),
                'filterProperties' => [],
                'storeId' => self::STORE_ID,
                'subcategoryName' => $subCategory,
            ],
            'query' => 'query getItemsForSelectedSubCategory($categoriesLimit: Int, $categoriesSkip: Int, $categoryName: String, $cypherQuery: String, $date: String, $filterProperties: [FilterCategoryDataInput], $storeId: String, $subcategoryName: String) { getItemsForSelectedSubCategory( categoriesLimit: $categoriesLimit categoriesSkip: $categoriesSkip categoryName: $categoryName cypherQuery: $cypherQuery date: $date filterProperties: $filterProperties storeId: $storeId subcategoryName: $subcategoryName ) { items { weight EAN name price discountedPrice group quantity inStock priceEm em discountEan id brand category percDiscount } name } } ',
        ];

        $headers = [
            'apiversion: '.$this->getApiVersion(),
            'sessionid: '.$this->getSessionId(),
        ];

        $response = $this->curlRequest(self::URL, $data, $headers);
        $hadProducts = $this->cache->getItem('tus_had_products_'.md5("$category / $subCategory"));
        $items = $response['data']['getItemsForSelectedSubCategory']['items'] ?? null;
        if (!is_array($items)) {
            $error = "No items found for category: $category / $subCategory";
            if (!empty($response['errors'])) {
                throw new \Exception($error.' (GraphQL error: '.($response['errors'][0]['message'] ?? 'no message').')');
            }
            if (['getItemsForSelectedSubCategory' => null] !== ($response['data'] ?? null)) {
                throw new \Exception($error.' (unexpected response)');
            }
            if ($hadProducts->isHit()) {
                throw new \Exception($error.' (null, but it had products in the last '.self::REMEMBER_PRODUCTS_DAYS.' days)');
            }

            return [];
        }

        $data = [];
        foreach ($items as $item) {
            if (!isset($item['price']) || !$item['price'] || !isset($item['EAN']) || !$item['EAN']) {
                continue;
            }

            $price = $item['discountedPrice'] ?? $item['price'];
            if ($item['priceEm'] && $item['em']) {
                [$unit, $unitQuantity, $unitPrice] = $this->unitPriceCalculation($item['em'], $item['priceEm'], $price);
            } else {
                // Tuš leaves priceEm or em empty for some items: ProductUpdater keeps the stored unit price or prices them per piece
                $unit = $unitQuantity = $unitPrice = null;
            }

            $regularPrice = $item['price'] ?: $price;

            $data[] = [
                'source' => Product::SOURCE_TUS,
                'url' => 'https://hitrinakup.com/izdelki/'.$item['id'],
                'title' => trim($item['name']),
                'unit' => $unit,
                'unitQuantity' => $unitQuantity,
                'unitPrice' => $unitPrice,
                'price' => $price,
                'regularPrice' => $regularPrice,
                'discount' => $item['percDiscount'] ?? $this->getDiscount($price, $regularPrice),
                'ean' => $this->parseEan($item['EAN']),
                'productId' => $item['id'],
            ];
        }

        if ($data) {
            $this->cache->save($hadProducts->set(true)->expiresAfter(self::REMEMBER_PRODUCTS_DAYS * 86400));
        }

        return $data;
    }

    protected function getApiVersion(): string
    {
        if (null === $this->apiVersion) {
            $cacheKey = 'tus_api_version';
            $item = $this->cache->getItem($cacheKey);

            if ($item->isHit()) {
                $this->apiVersion = $item->get();
            } else {
                $res = $this->curlRequest(self::URL, [
                    'operationName' => 'getApiVersion',
                    'variables' => [],
                    'query' => 'query getApiVersion { getApiVersion }',
                ]);

                $this->apiVersion = $res['data']['getApiVersion'] ?? false;

                if ($this->apiVersion) {
                    $item->set($this->apiVersion);
                    $item->expiresAfter(86400);
                    $this->cache->save($item);
                }
            }
        }

        return $this->apiVersion;
    }

    protected function getSessionId(): string
    {
        if (null === $this->sessionId) {
            $cacheKey = 'tus_session_id';
            $item = $this->cache->getItem($cacheKey);

            if ($item->isHit()) {
                $this->sessionId = $item->get();
            } else {
                $res = $this->curlRequest(self::URL, [
                    'operationName' => 'createSession',
                    'variables' => [
                        'userId' => '8e558917-c00c-48b5-be43-80477c61ba09',
                        'uri' => 'hitrinakup.com',
                        'agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/136.0.0.0 Safari/537.36 Edg/136.0.0.0',
                        'url' => 'https://hitrinakup.com',
                        'prevSessionId' => null,
                        'code' => null,
                        // "version" => "0.4.30"
                    ],
                    'query' => 'mutation createSession($userId: String!, $uri: String!, $agent: String!, $url: String, $prevSessionId: String, $code: String, $version: String) { createSession( userId: $userId uri: $uri agent: $agent url: $url prevSessionId: $prevSessionId code: $code version: $version ) { id date agent __typename } }',
                ], [
                    'apiversion: '.$this->getApiVersion(),
                ]);

                $this->sessionId = $res['data']['createSession']['id'] ?? false;

                if ($this->sessionId) {
                    $item->set($this->sessionId);
                    $item->expiresAfter(3600);
                    $this->cache->save($item);
                }
            }
        }

        return $this->sessionId;
    }

    public function getCategories(): array
    {
        $cacheKey = 'tus_categories';
        $item = $this->cache->getItem($cacheKey);

        if ($item->isHit()) {
            return $item->get();
        }

        $data = [
            'operationName' => 'getCategories',
            'variables' => [
                'userId' => '',
                'storeId' => self::STORE_ID,
                'limit' => 0,
                'cypherQuery' => '2d078df3-117a-4b05-be35-cfb99105fb77',
            ],
            // 'query' => 'query getCategories($userId: String, $limit: Int, $cypherQuery: String) { getCategories(userId: $userId, limit: $limit, cypherQuery: $cypherQuery) { name key children { name key children { name key } } } }',
            'query' => 'query getCategories($userId: String, $limit: Int, $cypherQuery: String) { getCategories(userId: $userId, limit: $limit, cypherQuery: $cypherQuery) { name children { name } } }',
        ];

        $headers = [
            'apiversion: '.$this->getApiVersion(),
            'sessionid: '.$this->getSessionId(),
        ];

        $items = $this->curlRequest(self::URL, $data, $headers);
        $items = $items['data']['getCategories'] ?? false;
        if (!$items) {
            throw new \Exception('No categories found');
        }

        $items = array_map(function ($item) {
            return [
                'name' => $item['name'],
                'children' => array_map(function ($child) {
                    return $child['name'];
                }, $item['children'] ?? []),
            ];
        }, $items);

        if ($items) {
            $item->set($items);
            $item->expiresAfter(86400);
            $this->cache->save($item);
        }

        return $items;
    }
}
