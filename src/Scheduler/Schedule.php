<?php

namespace App\Scheduler;

use App\Entity\Product;
use App\Sync\Message\StartSync;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Replaces the production crontab. Run by `messenger:consume scheduler_default async` (see
 * deploy/cene-zivil-scheduler.service), in PHP's default timezone.
 */
#[AsSchedule]
final class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            // after a restart, run each task once if its time passed while the worker was down
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(
                // Each starts a run that queues its batches one after another (SyncBatchHandler); the runs interleave.
                RecurringMessage::cron('0 1 * * *', new StartSync(Product::SOURCE_TUS)),
                RecurringMessage::cron('0 1 * * *', new StartSync(Product::SOURCE_LIDL)),
                RecurringMessage::cron('0 1 * * *', new StartSync(Product::SOURCE_MERCATOR)),
                RecurringMessage::cron('0 1 * * *', new StartSync(Product::SOURCE_DM)),
                RecurringMessage::cron('0 1 * * *', new StartSync(Product::SOURCE_HOFER)),
                // Spar is disabled: RecurringMessage::cron('0 1 * * *', new StartSync(Product::SOURCE_SPAR)),
                RecurringMessage::cron('1 3 * * *', new RunScheduledCommand('app:handle:promotions')),
                RecurringMessage::cron('5 6 * * *', new RunScheduledCommand('app:sitemap')),
            );
    }
}
