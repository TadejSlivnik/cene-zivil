<?php

namespace App\Entity;

use App\Entity\Traits\Id;
use Doctrine\ORM\Mapping as ORM;

/**
 * One run of a shop's sync: started by StartSync, advanced batch by batch by SyncBatchHandler.
 */
#[ORM\Entity]
#[ORM\Table]
#[ORM\Index(columns: ['source', 'started_at'])]
class SyncRun
{
    use Id;

    private const MAX_ERROR_LENGTH = 200;

    #[ORM\Column(length: 20)]
    private string $source;

    #[ORM\Column(length: 20, enumType: SyncRunStatus::class)]
    private SyncRunStatus $status = SyncRunStatus::Running;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** Batches processed, skipped ones included. */
    #[ORM\Column(options: ['default' => 0])]
    private int $batches = 0;

    /** Batches given up on after SyncBatchHandler::MAX_ATTEMPTS failed attempts. */
    #[ORM\Column(options: ['default' => 0])]
    private int $skippedBatches = 0;

    /** One line per skipped batch: its cursor and error. Null when none was skipped. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $skippedErrors = null;

    /** Skipped batches since the last stored one; SyncBatchHandler::MAX_CONSECUTIVE_SKIPS of them abort the run. */
    #[ORM\Column(options: ['default' => 0])]
    private int $consecutiveSkippedBatches = 0;

    /** Items in the stored batches. A run that completes without any deletes nothing: the shop answered with nothing. */
    #[ORM\Column(options: ['default' => 0])]
    private int $items = 0;

    public function __construct(string $source)
    {
        $this->source = $source;
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getStatus(): SyncRunStatus
    {
        return $this->status;
    }

    public function isRunning(): bool
    {
        return SyncRunStatus::Running === $this->status;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getBatches(): int
    {
        return $this->batches;
    }

    public function getSkippedBatches(): int
    {
        return $this->skippedBatches;
    }

    public function getSkippedErrors(): ?string
    {
        return $this->skippedErrors;
    }

    public function getConsecutiveSkippedBatches(): int
    {
        return $this->consecutiveSkippedBatches;
    }

    public function getItems(): int
    {
        return $this->items;
    }

    public function recordBatch(int $items): void
    {
        ++$this->batches;
        $this->items += $items;
        $this->consecutiveSkippedBatches = 0;
    }

    public function recordSkippedBatch(int $cursor, string $error): void
    {
        // Shortened to one line, so that one long error (an SQL statement) doesn't push the others out of the alert.
        $error = mb_strimwidth(strtr(mb_scrub($error), "\r\n", '  '), 0, self::MAX_ERROR_LENGTH, '…');
        $this->skippedErrors = ltrim($this->skippedErrors."\nCursor $cursor: $error");
        ++$this->batches;
        ++$this->skippedBatches;
        ++$this->consecutiveSkippedBatches;
    }

    public function finish(SyncRunStatus $status): void
    {
        $this->status = $status;
        $this->finishedAt = new \DateTimeImmutable();
    }
}
