<?php

namespace App\Entity;

enum SyncRunStatus: string
{
    case Running = 'running';
    /** Reached the last batch; stale products were soft-deleted. */
    case Completed = 'completed';
    /** A newer run of the same shop started; this run's remaining batches are dropped. */
    case Superseded = 'superseded';
    /** Hit SyncBatchHandler::MAX_BATCHES without reaching the last batch. */
    case Aborted = 'aborted';
}
