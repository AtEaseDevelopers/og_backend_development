<?php

namespace App\Console\Commands;

use App\Domains\Billing\Actions\SettleVoidCredit;
use Illuminate\Console\Command;

class SettleVoidCreditsCommand extends Command
{
    protected $signature = 'og:settle-void-credits';

    protected $description = 'Make the Credit Note of an order voided without one, once its 3 days have passed';

    public function handle(SettleVoidCredit $action): int
    {
        $this->info('Closed: '.$action->expire());

        return self::SUCCESS;
    }
}
