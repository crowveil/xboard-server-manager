<?php

namespace Plugin\ServerManager\Services;

use App\Models\Plugin;

final class Settings
{
    public const CODE = 'server_manager';
    public const BASELINE = 'd826a3b';
    public const COMMIT = 'd826a3b32f73bde24acce2a3ab033c6538ce121d';
    public const ROOT = '/opt/xboard-node';
    public static function version(): string
    {
        return json_decode(file_get_contents(dirname(__DIR__) . '/config.json'), true)['version'];
    }
    public static function enabled(): bool
    {
        return Plugin::where('code', self::CODE)->where('is_enabled', true)->exists();
    }
    public static function panel(): string
    {
        $url = rtrim(
            (string) (Store::read('settings')['panel_url'] ?? admin_setting('app_url', '')),
            '/',
        );
        return self::validatePanel($url);
    }
    public static function validatePanel(string $url): string
    {
        $p = parse_url($url);
        if (
            !$p ||
            ($p['scheme'] ?? '') !== 'https' ||
            empty($p['host']) ||
            isset($p['user'], $p['pass']) ||
            isset($p['user']) ||
            isset($p['query']) ||
            isset($p['fragment']) ||
            preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            throw new Failure('请设置当前 XBoard 可被小鸡访问的 HTTPS 地址，不含账号、查询参数或片段');
        }
        return rtrim($url, '/');
    }
    public static function groupIds(?array $ids = null): array
    {
        $ids ??= Store::read('settings')['default_group_ids'] ?? [];
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if ($ids && \App\Models\ServerGroup::whereIn('id', $ids)->count() !== count($ids)) {
            throw new Failure('默认权限组不存在，请重新选择', 422, 'INVALID_GROUPS');
        }
        return $ids;
    }

    public static function control(?array $input = null, string $origin = ''): array
    {
        if ($input !== null) {
            Store::locked('carrier_submit', function () use ($input) {
                if (isset($input['narwhal_api_key'])) {
                    if (CarrierOperations::unsettledOrders()->exists() || CarrierOperations::table()->whereIn('state', CarrierOperations::OPEN)->whereIn('kind', ['create', 'switch'])->exists() || Instances::table()->where('source', 'narwhal')->where('lifecycle', '!=', 'archived')->exists()) {
                        throw new Failure('仍有未结订单或受管理的云承载机，无法变更供应商账户', 409, 'ACCOUNT_IN_USE');
                    }
                    Store::put('provider.narwhal', ['api_key' => $input['narwhal_api_key'], 'updated_at' => time()]);
                }
                $settings = Store::read('settings');
                if (isset($input['panel_url'])) {
                    $settings['panel_url'] = self::validatePanel($input['panel_url']);
                }
                if (isset($input['default_group_ids'])) {
                    $settings['default_group_ids'] = self::groupIds($input['default_group_ids']);
                }
                if (isset($input['narwhal_auto_restart'])) {
                    $settings['narwhal_auto_restart'] = (bool) $input['narwhal_auto_restart'];
                }
                Store::put('settings', $settings);
            });
        }
        $settings = Store::read('settings');
        $account = Store::read('provider.narwhal');
        return [
          'panel_url' => $settings['panel_url'] ?? (admin_setting('app_url', '') ?: $origin),
          'default_group_ids' => $settings['default_group_ids'] ?? [],
          'narwhal_auto_restart' => $settings['narwhal_auto_restart'] ?? true,
          'groups' => \App\Models\ServerGroup::orderBy('id')->get(['id', 'name'])->toArray(),
          'narwhal' => ['configured' => !empty($account['api_key']), 'updated_at' => $account['updated_at'] ?? null],
        ];
    }
}
