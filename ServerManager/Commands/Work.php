<?php

namespace Plugin\ServerManager\Commands;

use Illuminate\Console\Command;
use Plugin\ServerManager\Services\{CarrierOperations, Worker};

final class Work extends Command
{
    protected $signature = 'server-manager:work';
    protected $description = '执行服务器接入与巡检任务（每批最多三台）';
    public function handle(): int
    {
        $this->info('Processed: ' . (Worker::tick() + app(CarrierOperations::class)->tick()));
        return 0;
    }
}
