<?php

namespace MUCRM\engine\queue;

/**
 * Queue driver that can say how many jobs are waiting and for how long. The
 * database and redis drivers implement this; /up (queue check) and /metrics use it.
 *
 * Per queue:
 *   size                jobs ready to run now (includes scheduled ones that are already due)
 *   delayed             jobs scheduled for later
 *   reserved            jobs a worker is processing
 *   oldest_age_seconds  how many seconds the oldest ready job has been waiting (0 if empty)
 */
interface reports_queue_stats
{
    /**
     * @return array<string, array{size: int, delayed: int, reserved: int, oldest_age_seconds: int}>
     */
    public function stats(): array;
}
