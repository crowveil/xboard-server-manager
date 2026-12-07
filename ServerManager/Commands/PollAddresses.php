<?php

namespace Plugin\ServerManager\Commands;

use Illuminate\Console\Command;
use Plugin\ServerManager\Services\{CarrierAddresses, Settings};

final class PollAddresses extends Command
{
    protected $signature = 'server-manager:poll-addresses';
    protected $description = '轮询承载机的公网入口';

    public function handle(): int
    {
        $this->info('Processed: '.(Settings::enabled() ? app(CarrierAddresses::class)->tick() : 0));
        return self::SUCCESS;
    }
}
