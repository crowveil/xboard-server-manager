<?php

namespace Plugin\ServerManager;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;
use Plugin\ServerManager\Services\{ConsoleAssets, LocationOrder};

final class Plugin extends AbstractPlugin
{
    public function install(): void
    {
        ConsoleAssets::publish(true);
    }
    public function boot(): void
    {
        ConsoleAssets::publish();
        $this->filter('client.subscribe.servers', [LocationOrder::class, 'subscription']);
    }
    public function cleanup(): void
    {
        ConsoleAssets::remove();
    }
    public function update(string $oldVersion, string $newVersion): void
    {
        ConsoleAssets::publish(true);
    }
    public function schedule(Schedule $schedule): void
    {
        foreach (['server-manager:work', 'server-manager:poll-addresses'] as $command) {
            $schedule->command($command)->everyMinute()->withoutOverlapping(30)->runInBackground();
        }
        $schedule->command('server-manager:refresh-certificates')
            ->everyFiveMinutes()->withoutOverlapping(30)->runInBackground();
    }
}
