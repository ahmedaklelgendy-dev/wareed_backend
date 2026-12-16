<?php

namespace App\Console\Commands;

use App\Services\FollowupsService;
use Illuminate\Console\Command;

class RunFollowupsCommand extends Command
{
    protected $signature = 'wareed:followups';
    protected $description = 'Send follow-up reminders to authors of open blood requests';

    public function handle(FollowupsService $followups): int
    {
        $sent = $followups->run();
        $this->info("Follow-up reminders sent: {$sent}");
        return self::SUCCESS;
    }
}
