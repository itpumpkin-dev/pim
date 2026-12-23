<?php

namespace App\Console\Commands;

use App\Services\Catalog\WorkGridCompletions;
use Illuminate\Console\Command;

/**
 * ตารางงานแผนก › "CompleteOn": records when each product's status in a grid became done
 * (WorkGridCompletions::record()) — scheduled every 10 minutes, so a worked-out status's date
 * is within 10 minutes of it.
 */
class RecordWorkGridCompletionsCommand extends Command
{
    protected $signature = 'work-grids:record-completions';

    protected $description = 'Record when each product\'s work grid status became done (CompleteOn)';

    public function handle(WorkGridCompletions $completions): int
    {
        $changed = $completions->recordAll();
        $this->info("Work grid completions: {$changed} added or removed.");

        return self::SUCCESS;
    }
}
