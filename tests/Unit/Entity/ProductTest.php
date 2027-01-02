<?php

namespace App\Tests\Unit\Entity;

use App\Entity\Product;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    public function testSetSourceAcceptsKnownSources(): void
    {
        foreach (array_keys(Product::SOURCES) as $source) {
            self::assertSame($source, (new Product())->setSource($source)->getSource());
        }
    }

    public function testSetSourceRejectsUnknownSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Product())->setSource('konzum');
    }

    public function testGetTrgovinaReturnsDisplayName(): void
    {
        self::assertSame('Tuš', (new Product())->setSource(Product::SOURCE_TUS)->getTrgovina());
        self::assertNull((new Product())->getTrgovina());
    }

    public function testGetEanArraySplitsCommaWrappedList(): void
    {
        self::assertSame([], (new Product())->getEanArray());

        $product = (new Product())->setEan(',4066447521153,3838900940273,');
        self::assertSame(['4066447521153', '3838900940273'], array_values($product->getEanArray()));
    }

    public function testUpdatedToday(): void
    {
        $product = new Product();
        self::assertFalse($product->updatedToday());

        $product->setPriceUpdatedAt(new \DateTime());
        self::assertTrue($product->updatedToday());

        $product->setPriceUpdatedAt(new \DateTime('-1 day'));
        self::assertFalse($product->updatedToday());
    }

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function oldPriceProvider(): iterable
    {
        yield 'Lidl, 91 days' => [Product::SOURCE_LIDL, 'today -91 days', false, true];
        yield 'dm, 91 days' => [Product::SOURCE_DM, 'today -91 days', false, true];
        yield 'Lidl, 90 days' => [Product::SOURCE_LIDL, 'today -90 days', false, false];
        yield 'dm, 90 days' => [Product::SOURCE_DM, 'today -90 days', false, false];
        yield 'Mercator, 200 days' => [Product::SOURCE_MERCATOR, 'today -200 days', false, false];
        yield 'deleted Mercator, today' => [Product::SOURCE_MERCATOR, 'today', true, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oldPriceProvider')]
    public function testIsOld(string $source, string $seen, bool $deleted, bool $expected): void
    {
        $product = (new Product())
            ->setSource($source)
            ->setPriceUpdatedAt(new \DateTime($seen))
            ->setDeletedAt($deleted ? new \DateTime() : null);

        self::assertSame($expected, $product->isOld());
    }
}
