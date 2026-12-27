<?php

namespace Hooey\Residences\Console;

use Illuminate\Console\Scheduling\Event;

/** Daily 03:40 Asia/Shanghai. */
class RoleCleanupSchedule
{
    public function __invoke(Event $event): void
    {
        $event->dailyAt('03:40')
            ->timezone('Asia/Shanghai')
            ->withoutOverlapping();
    }
}
