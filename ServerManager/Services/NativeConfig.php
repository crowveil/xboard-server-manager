<?php

namespace Plugin\ServerManager\Services;

use App\Services\Plugin\PluginConfigService;
use Illuminate\Http\Request;

final class NativeConfig extends PluginConfigService
{
    public function __construct(private readonly PluginConfigService $inner)
    {
    }

    public static function origin(Request $request): string
    {
        $root = $request->getSchemeAndHttpHost();
        if ((bool) admin_setting('force_https', false)) {
            $root = preg_replace('/^http:/', 'https:', $root);
        }
        return $root . rtrim($request->getBasePath(), '/');
    }

    public function getConfig(string $code): array
    {
        $c = $this->inner->getConfig($code);
        if ($code === Settings::CODE && isset($c['console_url']) && Settings::enabled()) {
            $request = app()->bound('request') ? app('request') : null;
            if ($request instanceof Request) {
                try {
                    $c['console_url']['value'] = self::origin($request) . '/plugins/server_manager/console.html';
                } catch (\Throwable) {
                    // Use the relative address when the request origin cannot be resolved.
                }
            }
        }
        return $c;
    }

    public function updateConfig(string $code, array $config): bool
    {
        if ($code === Settings::CODE) {
            unset($config['console_url'], $config['console_open']);
        }
        return $this->inner->updateConfig($code, $config);
    }

    public function getDbConfig(string $code): array
    {
        return $this->inner->getDbConfig($code);
    }
}
