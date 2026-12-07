<?php

namespace Plugin\ServerManager\Commands;

use Illuminate\Console\Command;
use Plugin\ServerManager\Services\{ConsoleAssets, Settings};

final class RepairAssets extends Command
{
    protected $signature = 'server-manager:repair-assets';
    protected $description = '重新发布并检查控制台资源';

    public function handle(): int
    {
        if (!Settings::enabled()) {
            $this->error('请先启用插件');
            return self::FAILURE;
        }
        ConsoleAssets::publish(true);
        if (!ConsoleAssets::healthy()) {
            $this->error('控制台资源发布后未通过校验');
            return self::FAILURE;
        }
        $this->info('控制台资源已校验');
        return self::SUCCESS;
    }
}
