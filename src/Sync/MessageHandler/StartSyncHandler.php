<?php

namespace App\Sync\MessageHandler;

use App\Entity\SyncRun;
use App\Entity\SyncRunStatus;
use App\Sync\Message\StartSync;
use App\Sync\Message\SyncBatchMessage;
use App\Sync\ShopSyncs;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Supersedes the shop's unfinished run, if any (its queued batches are then dropped), and queues the first batch of
 * a new one.
 */
#[AsMessageHandler]
final readonly class StartSyncHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ShopSyncs $syncs,
    ) {
    }

    public function __invoke(StartSync $message): void
    {
        $source = $this->syncs->get($message->source)->getSource();

        // through the entities, not a DQL UPDATE, so already loaded runs see the new status too
        foreach ($this->em->getRepository(SyncRun::class)->findBy(['source' => $source, 'status' => SyncRunStatus::Running]) as $unfinished) {
            $unfinished->finish(SyncRunStatus::Superseded);
        }

        $run = new SyncRun($source);
        $this->em->persist($run);
        $this->em->flush();

        $this->bus->dispatch(new SyncBatchMessage($run->getId(), 0));
    }
}
