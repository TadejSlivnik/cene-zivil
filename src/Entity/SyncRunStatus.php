<?php

namespace App\Entity;

enum SyncRunStatus: string
{
    case Running = 'running';
    /** Reached the last batch; stale products were soft-deleted, unless a batch was skipped or no products were fetched. */
    case Completed = 'completed';
    /** A newer run of the same shop started; this run's remaining batches are dropped. */
    case Superseded = 'superseded';
    /** Hit SyncBatchHandler::MAX_BATCHES, or MAX_CONSECUTIVE_SKIPS skipped batches in a row. */
    case Aborted = 'aborted';
}
