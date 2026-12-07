<?php

namespace Plugin\ServerManager\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\Plugin\PluginConfigService;
use Plugin\ServerManager\Services\NativeConfig;

final class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend(
            PluginConfigService::class,
            static fn (PluginConfigService $s) => $s instanceof NativeConfig ? $s : new NativeConfig($s),
        );
        require_once dirname(__DIR__) . '/Transport/autoload.php';
    }
}
