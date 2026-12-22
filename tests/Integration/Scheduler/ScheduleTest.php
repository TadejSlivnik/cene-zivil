<?php

namespace App\Tests\Integration\Scheduler;

use App\Scheduler\RunScheduledCommand;
use App\Scheduler\Schedule;
use App\Sync\Message\StartSync;
use App\Sync\ShopSyncs;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class ScheduleTest extends KernelTestCase
{
    public function testSchedule(): void
    {
        self::assertSame([
            'sync:tus' => '0 1 * * *',
            'sync:lidl' => '0 1 * * *',
            'sync:mercator' => '0 1 * * *',
            'sync:dm' => '0 1 * * *',
            'sync:hofer' => '0 1 * * *',
            'sync:spar' => '0 1 * * *',
            'command:app:handle:promotions' => '1 3 * * *',
            'command:app:sitemap' => '5 6 * * *',
        ], $this->scheduled());
    }

    public function testEverythingScheduledExists(): void
    {
        $application = new Application(self::bootKernel());
        $syncs = self::getContainer()->get(ShopSyncs::class);

        foreach (array_keys($this->scheduled()) as $key) {
            [$type, $name] = explode(':', $key, 2);
            self::assertTrue('sync' === $type ? in_array($name, $syncs->getSources(), true) : $application->has($name), $key);
        }
    }

    /**
     * @return array<string, string> "sync:<source>" or "command:<name>" => cron expression
     */
    private function scheduled(): array
    {
        $schedule = self::getContainer()->get(Schedule::class)->getSchedule();

        $scheduled = [];
        foreach ($schedule->getRecurringMessages() as $recurringMessage) {
            $context = new MessageContext('default', $recurringMessage->getId(), $recurringMessage->getTrigger(), new \DateTimeImmutable());
            foreach ($recurringMessage->getMessages($context) as $message) {
                $key = match (true) {
                    $message instanceof StartSync => 'sync:'.$message->source,
                    $message instanceof RunScheduledCommand => 'command:'.$message->command,
                    default => throw new \LogicException('Unexpected scheduled message '.$message::class),
                };
                $scheduled[$key] = (string) $recurringMessage->getTrigger();
            }
        }

        return $scheduled;
    }
}
