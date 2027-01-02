<?php

namespace App\Entity\Traits;

use Doctrine\ORM\Mapping as ORM;

/**
 * Gedmo's SoftDeleteable listener turns remove() into setting deletedAt. No Doctrine filter hides deleted rows. A
 * deleted product's price is old (`Product::isOld()`), so a query for rows to show leaves it out unless the visitor
 * asked for old prices. ProductUpdater's lookup must not leave it out: it restores a deleted product that a shop sells
 * again.
 */
trait GedmoSoftDeletable
{
    #[ORM\Column(type: 'datetime', nullable: true)]
    protected ?\DateTime $deletedAt = null;

    public function getDeletedAt(): ?\DateTime
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTime $deletedAt): self
    {
        $this->deletedAt = $deletedAt;

        return $this;
    }
}
