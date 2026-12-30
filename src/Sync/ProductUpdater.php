<?php

namespace App\Sync;

use App\Entity\Product;
use App\Entity\ProductPriceHistory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes normalized shop items (see AbstractShopService) to Product rows, with a ProductPriceHistory row whenever the
 * price fields change. An offer extended at the same price moves the end date of the newest row.
 */
class ProductUpdater
{
    public const DB_BATCH = 100;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Upserts the items and restores soft-deleted products that are seen again. A failing item is logged and skipped,
     * but a database error that closed the entity manager is rethrown: nothing after it could be stored.
     *
     * Clears the entity manager: entities loaded before the call are detached afterwards.
     */
    public function updateProducts(array $items): void
    {
        $k = 0;
        $handled = [];
        foreach ($items as $item) {
            try {
                if (in_array($item['productId'], $handled)) {
                    continue;
                }

                if ($item['productId']) {
                    $handled[] = $item['productId'];
                    $product = $this->em->getRepository(Product::class)->findOneBy(['source' => $item['source'], 'productId' => $item['productId']]);
                } else {
                    $product = $this->em->getRepository(Product::class)->findOneBy(['source' => $item['source'], 'title' => $item['title']]);
                }

                $item = $this->withUnitPrice($product, $item);

                // product price changed or is new product
                $productPriceChanged = $this->productPriceChanged($product, $item);
                if (!$product instanceof Product) {
                    $product = new Product();
                    $product->setSource($item['source']);
                    $product->setProductId($item['productId']);
                }

                $product->setTitle($item['title']);
                $product->setPrice($item['price']);
                $product->setRegularPrice($item['regularPrice']);
                $product->setUrl($item['url']);
                $product->setUnit($item['unit']);
                $product->setUnitPrice($item['unitPrice']);
                $product->setUnitQuantity($item['unitQuantity']);
                $product->setDiscount($item['discount']);
                $product->setDeletedAt(null);
                $product->setPriceUpdatedAt(new \DateTime());
                // after the setters: a new product that a setter refuses must not be left for the next flush, which would fail on it
                $this->em->persist($product);

                if ($productPriceChanged) {
                    $this->createProductPriceHistory($product, $item['promotionEndsDate'] ?? null);
                } elseif (isset($item['promotionEndsDate'], $item['discount'])) {
                    $this->extendPromotion($product, $item['promotionEndsDate']);
                }

                if (isset($item['ean']) && $item['ean']) {
                    $product->setEan($item['ean']);
                }

                if (0 === ++$k % static::DB_BATCH) {
                    $this->em->flush();
                    $this->em->clear();
                }
            } catch (\Throwable $th) {
                if (!$this->em->isOpen()) {
                    throw $th;
                }

                $this->logger->error($th->getMessage(), [
                    'source' => $item['source'] ?? null,
                    'item' => $item,
                    'exception' => $th,
                ]);
            }
        }

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * An item without a unit price (unit, unitPrice and unitQuantity null) keeps the product's stored unit price while its
     * price is unchanged, and is priced per piece otherwise: a stored unit price belongs to the price it was stored with.
     */
    private function withUnitPrice(?Product $product, array $item): array
    {
        if (null !== ($item['unitPrice'] ?? null)) {
            return $item;
        }

        if ($product instanceof Product && $this->normalizePrice($product->getPrice()) === $this->normalizePrice($item['price'])) {
            $item['unit'] = $product->getUnit();
            $item['unitPrice'] = $product->getUnitPrice();
            $item['unitQuantity'] = $product->getUnitQuantity();
        } else {
            $item['unit'] = 'kos';
            $item['unitPrice'] = $item['price'];
            $item['unitQuantity'] = 1;
        }

        return $item;
    }

    /**
     * Create a new ProductPriceHistory entry for the given product.
     * This method is called when the product price changes or when a new product is created.
     */
    public function createProductPriceHistory(Product $product, ?\DateTimeInterface $promotionEndsDate = null): void
    {
        $productPriceHistory = new ProductPriceHistory();
        $productPriceHistory->setProduct($product);
        $productPriceHistory->setPrice($product->getPrice());
        $productPriceHistory->setRegularPrice($product->getRegularPrice());
        $productPriceHistory->setDiscount($product->getDiscount());
        $productPriceHistory->setUnitPrice($product->getUnitPrice());
        $productPriceHistory->setUnit($product->getUnit());
        $productPriceHistory->setUnitQuantity($product->getUnitQuantity());
        $productPriceHistory->setSource($product->getSource());
        $productPriceHistory->setPromotionEndsDate($promotionEndsDate);

        $this->em->persist($productPriceHistory);
    }

    /**
     * Moves the end date of the product's newest price-history row when the shop extended the offer at an unchanged price,
     * which adds no row. Clearing promotionHandled lets HandlePromotionCommand reset the price once the later date passes.
     */
    private function extendPromotion(Product $product, \DateTimeInterface $promotionEndsDate): void
    {
        $newest = $this->em->getRepository(ProductPriceHistory::class)->findOneBy(['product' => $product], ['id' => 'DESC']);
        // compared as the column stores them: whole seconds, no timezone
        $format = 'Y-m-d H:i:s';
        if ($newest && ($newest->getPromotionEndsDate()?->format($format) ?? '') < $promotionEndsDate->format($format)) {
            $newest->setPromotionEndsDate($promotionEndsDate);
            $newest->setPromotionHandled(null);
        }
    }

    /**
     * Soft-deletes the source's products that no sync has updated for the given number of days.
     */
    public function markProductsAsDeletedIfOlderThanDays(int $days, string $source): void
    {
        $date = new \DateTime('midnight');
        $date->setTimezone(new \DateTimeZone('Europe/Ljubljana'));
        $date->modify('-'.$days.' days');

        $this->em->createQueryBuilder()
            ->update(Product::class, 'p')
            ->set('p.deletedAt', ':deletedAt')->setParameter('deletedAt', new \DateTime())
            ->andWhere('p.updatedAt < :date')->setParameter('date', $date)
            ->andWhere('p.source = :source')->setParameter('source', $source)
            ->getQuery()
            ->execute();
    }

    /**
     * Check if product price has changed based on the provided item data or if the product is new.
     */
    public function productPriceChanged(?Product $product, array $item): bool
    {
        return !$product instanceof Product
            || $this->normalizePrice($product->getPrice()) !== $this->normalizePrice($item['price'])
            || $this->normalizePrice($product->getRegularPrice()) !== $this->normalizePrice($item['regularPrice'])
            || $product->getUnit() !== $item['unit']
            || $this->normalizePrice($product->getUnitPrice()) !== $this->normalizePrice($item['unitPrice'])
            || $product->getDiscount() !== $item['discount'];
    }

    /**
     * A price as a string with 6 decimals, the scale of the price columns, so that prices compare with ===.
     */
    public function normalizePrice($price)
    {
        // 6 decimal places for price
        if (is_numeric($price)) {
            $price = number_format((float) $price, 6, '.', '');
        } elseif (is_string($price)) {
            $price = str_replace(',', '.', $price);
            $price = number_format((float) $price, 6, '.', '');
        } else {
            throw new \InvalidArgumentException('Price must be a numeric value or a string representing a number.');
        }

        return $price;
    }
}
