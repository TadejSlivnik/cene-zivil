<?php

namespace App\Entity\Traits;

use Doctrine\ORM\Mapping as ORM;

/**
 * Gedmo's SoftDeleteable listener turns remove() into setting deletedAt. No Doctrine filter hides deleted rows, so
 * every query for rows to show must exclude them itself (`deletedAt IS NULL`). ProductUpdater's lookup must not: it
 * restores a deleted product that a shop sells again.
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
