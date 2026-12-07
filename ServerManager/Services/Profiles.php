<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\{DB, Validator};

final class Profiles
{
    public static function defaults(): array
    {
        return [
          'kernel' => 'singbox',
          'gomemlimit' => '32MiB',
          'gogc' => 20,
          'gomaxprocs' => 1,
          'log_level' => 'warn',
          'check_minutes' => 2,
        ];
    }
    public static function builtins(): array
    {
        $rows = [
          [
            'low64',
            '64 MiB · 极低内存',
            '适用于已验证的 64 MiB + Swap 小鸡；只是起始参数，不保证负载容量。',
            '32MiB',
            20,
            1,
          ],
          [
            'light128',
            '128 MiB · 轻量',
            '更温和的垃圾回收，建议先观察实际 RSS 与 Swap。',
            '64MiB',
            50,
            1,
          ],
          ['balanced256', '256 MiB · 均衡', '为系统和代理连接保留内存余量。', '128MiB', 75, 1],
          [
            'standard512',
            '512 MiB 及以上 · 常规',
            '使用常规 GC，CPU 并行度由 Go 自动决定。',
            '256MiB',
            100,
            0,
          ],
        ];
        return array_map(
            fn ($r) => [
            'id' => $r[0],
            'name' => $r[1],
            'description' => $r[2],
            'builtin' => true,
            'profile' => array_replace(self::defaults(), [
              'gomemlimit' => $r[3],
              'gogc' => $r[4],
              'gomaxprocs' => $r[5],
            ]),
      ],
            $rows,
        );
    }
    public static function validate(array $p): array
    {
        $v = Validator::make($p, [
          'kernel' => 'required|in:singbox,xray',
          'gomemlimit' => ['required', 'string', 'regex:/^[1-9][0-9]{0,4}MiB$/'],
          'gogc' => 'required|integer|min:10|max:500',
          'gomaxprocs' => 'required|integer|min:0|max:64',
          'log_level' => 'required|in:warn,info,error',
          'check_minutes' => 'required|integer|min:1|max:60',
        ])->validate();
        $m = (int) $v['gomemlimit'];
        if ($m < 16 || $m > 32768) {
            throw new Failure('Go 软内存限制应为 16 至 32768 MiB');
        }
        foreach (['gogc', 'gomaxprocs', 'check_minutes'] as $k) {
            $v[$k] = (int) $v[$k];
        }
        return $v;
    }
    public static function all(): array
    {
        $templates = array_merge(
            self::builtins(),
            DB::table('server_manager_templates')
            ->orderBy('created_at')
            ->get()
            ->map(
                fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'description' => '自定义模板；加载后编辑不会改变此模板。',
                'builtin' => false,
                'profile' => json_decode($r->profile, true),
          ],
            )
            ->all(),
        );
        foreach ($templates as &$template) {
            $template['revision'] = self::revision($template);
        }
        return $templates;
    }

    private static function revision(array $template): string
    {
        return hash('sha256', json_encode([$template['id'], $template['name'], $template['profile']], JSON_THROW_ON_ERROR));
    }

    public static function resolve(array $reference, bool $lock = false): array
    {
        $id = $reference['id'] ?? '';
        $template = is_string($id) ? (array_column(self::builtins(), null, 'id')[$id] ?? null) : null;
        if (!$template && is_string($id)) {
            $query = DB::table('server_manager_templates')->where('id', $id);
            $row = ($lock ? $query->lockForUpdate() : $query)->first();
            $template = $row ? ['id' => $row->id, 'name' => $row->name, 'builtin' => false, 'profile' => json_decode($row->profile, true)] : null;
        }
        if ($template && self::revision($template) === ($reference['revision'] ?? null)) {
            return array_intersect_key($template, array_flip(['id', 'name', 'builtin'])) + ['revision' => $reference['revision'], 'profile' => self::validate($template['profile'])];
        }
        throw new Failure('运行模板已修改或删除，请重新选择', 409, 'RUNTIME_TEMPLATE_CHANGED');
    }

    public static function current(object $host): ?array
    {
        $params = json_decode($host->profile, true);
        $selected = Store::read('runtime-template:'.$host->id);
        if ($selected && $selected['profile'] == $params) {
            return array_diff_key($selected, ['profile' => true]);
        }
        $matches = array_values(array_filter(self::all(), fn ($row) => $row['profile'] == $params));
        return count($matches) === 1 ? array_intersect_key($matches[0], array_flip(['id', 'name', 'revision', 'builtin'])) : null;
    }

    public static function checkNode(array $node, string $kernel): void
    {
        $node = CertificateProtocols::normalize($node);
        $type = $node['type'];
        $supported = ['vmess', 'vless', 'trojan', 'shadowsocks', 'socks', 'http', 'hysteria'];
        if ($kernel === 'singbox') {
            $supported = [...$supported, 'tuic', 'anytls', 'naive', 'mieru'];
        }
        if (!in_array($type, $supported, true) || ($kernel === 'xray' && $type === 'hysteria' && (int) ($node['protocol_settings']['version'] ?? 2) !== 2)
            || ($type === 'tuic' && (int) ($node['protocol_settings']['version'] ?? 5) !== 5)) {
            throw new Failure('所选运行内核不支持位置中的节点协议或版本', 422, 'RUNTIME_PROTOCOL_INCOMPATIBLE');
        }
        if (($node['cert_config']['cert_mode'] ?? null) === 'content') {
            try {
                CertificateProtocols::deployment($node, $kernel);
            } catch (Failure) {
                throw new Failure('所选运行内核不支持节点的证书配置', 422, 'RUNTIME_PROTOCOL_INCOMPATIBLE');
            }
        }
    }

    public static function processHash(array $profile): string
    {
        return hash('sha256', implode("\n", [$profile['gomemlimit'], $profile['gogc'], $profile['gomaxprocs'] ?: ''])."\n");
    }
}
