<?php

namespace App\Entity;

enum ProductSort: string
{
    case PriceAsc = 'price-asc';
    case PriceDesc = 'price-desc';
    case DiscountDesc = 'discount-desc';
    case UnitAsc = 'unit-asc';
    case UnitDesc = 'unit-desc';

    /** A search compares by unit price, so a small pack doesn't outrank a cheaper large one; deals by discount. */
    public static function defaultFor(bool $discountedOnly): self
    {
        return $discountedOnly ? self::DiscountDesc : self::UnitAsc;
    }

    /** Unit price orders list products of the same unit together. */
    public function isUnitGrouped(): bool
    {
        return self::UnitAsc === $this || self::UnitDesc === $this;
    }

    /** Sort button text. */
    public function label(): string
    {
        return match ($this) {
            self::PriceAsc => 'Cena izdelka ↑',
            self::PriceDesc => 'Cena izdelka ↓',
            self::DiscountDesc => 'Popust ↓',
            self::UnitAsc => 'Cena na enoto ↑',
            self::UnitDesc => 'Cena na enoto ↓',
        };
    }

    /** Menu option, bold line. */
    public function title(): string
    {
        return match ($this) {
            self::PriceAsc => 'Najnižja cena najprej',
            self::PriceDesc => 'Najvišja cena najprej',
            self::DiscountDesc => 'Največji popust najprej',
            self::UnitAsc => 'Najnižja cena na enoto',
            self::UnitDesc => 'Najvišja cena na enoto',
        };
    }

    /** Menu option, small line. */
    public function hint(): string
    {
        return match ($this) {
            self::PriceAsc => 'Cena izdelka · naraščajoče',
            self::PriceDesc => 'Cena izdelka · padajoče',
            self::DiscountDesc => 'Popust v odstotkih',
            self::UnitAsc, self::UnitDesc => 'Enake merske enote so združene',
        };
    }

    /** Text for the aria-label "Razvrščanje: …". */
    public function description(): string
    {
        return match ($this) {
            self::PriceAsc => 'najnižja cena izdelka najprej',
            self::PriceDesc => 'najvišja cena izdelka najprej',
            self::DiscountDesc => 'največji popust najprej',
            self::UnitAsc => 'najnižja cena na enoto, merske enote ločeno',
            self::UnitDesc => 'najvišja cena na enoto, merske enote ločeno',
        };
    }
}
