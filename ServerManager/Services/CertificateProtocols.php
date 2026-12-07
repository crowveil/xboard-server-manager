<?php

namespace Plugin\ServerManager\Services;

final class CertificateProtocols
{
    // This map is also sent to the UI. Unknown protocols/modes are errors, never silently hidden.
    public static function rules(): array
    {
        return [
          'hysteria' => ['path' => 'tls', 'required' => true],
          'tuic' => ['path' => 'tls', 'required' => true],
          'anytls' => ['path' => 'tls', 'required' => true],
          'vmess' => ['path' => 'tls_settings', 'default' => 0, 'modes' => [0, 1]],
          'vless' => ['path' => 'tls_settings', 'default' => 0, 'modes' => [0, 1, 2]],
          'trojan' => ['path' => 'tls_settings', 'default' => 1, 'modes' => [0, 1, 2]],
          'socks' => ['path' => 'tls_settings', 'default' => 0, 'modes' => [0, 1]],
          'http' => ['path' => 'tls_settings', 'default' => 0, 'modes' => [0, 1]],
          'naive' => ['path' => 'tls_settings', 'default' => 0, 'modes' => [0, 1]],
          'shadowsocks' => ['path' => null],
          'mieru' => ['path' => null],
        ];
    }
    public static function normalize(array $c): array
    {
        if (($c['type'] ?? '') === 'hysteria2') {
            $c['type'] = 'hysteria';
            $c['protocol_settings']['version'] = 2;
        }
        if (($c['type'] ?? '') === 'v2ray') {
            $c['type'] = 'vmess';
        }
        return $c;
    }
    public static function path(array $c): ?string
    {
        $c = self::normalize($c);
        $rule = self::rules()[$c['type'] ?? ''] ?? null;
        if (!$rule) {
            throw new Failure('无法识别协议的证书规则');
        }
        $p = $c['protocol_settings'] ?? [];
        if (!is_array($p)) {
            throw new Failure('protocol_settings 必须是对象');
        }
        if ($rule['path'] === null) {
            if ($c['type'] === 'shadowsocks' && (!empty($p['plugin']) || !empty($p['obfs']))) {
                throw new Failure('此版本未验证 Shadowsocks 外挂传输的证书字段，请使用原面板管理该配置');
            }
            return null;
        }
        if (isset($p[$rule['path']]) && !is_array($p[$rule['path']])) {
            throw new Failure('此协议的 TLS 配置必须是对象');
        }
        if ($rule['required'] ?? false) {
            return $rule['path'];
        }
        $tls = $p['tls'] ?? $rule['default'];
        if (
            !in_array($tls, [0, 1, 2, '0', '1', '2'], true) ||
            !in_array((int) $tls, $rule['modes'], true)
        ) {
            throw new Failure('此协议的 TLS 模式无效或尚未支持');
        }
        return (int) $tls === 1 ? $rule['path'] : null;
    }
    public static function deployment(array $c, string $kernel): void
    {
        if (!self::path($c)) {
            return;
        }
        $type = self::normalize($c)['type'];
        if ($type === 'tuic' && (int) ($c['protocol_settings']['version'] ?? 5) !== 5) {
            throw new Failure('当前内核支持 TUIC 5；请把模板的 version 设置为 5');
        }
        if ($type === 'socks') {
            throw new Failure(
                'Xboard-Node v1.13 的 SOCKS 入站没有应用 TLS；请使用受支持的协议，不能把证书保存成功视为 TLS 已启用',
            );
        }
        if ($kernel === 'xray' && !in_array($type, ['vmess', 'vless', 'trojan', 'hysteria'], true)) {
            throw new Failure('当前 Xboard-Node 的 Xray 内核不支持此协议，请改用受支持的 sing-box 配置');
        }
        if (
            $kernel === 'xray' &&
            $type === 'hysteria' &&
            (int) ($c['protocol_settings']['version'] ?? 2) !== 2
        ) {
            throw new Failure('Xray 内核仅支持 Hysteria 2');
        }
    }
    public static function inject(array $c, array $cert): array
    {
        $c = self::normalize($c);
        $path = self::path($c);
        if ($path === null) {
            throw new Failure('此协议或 TLS 模式不使用普通 TLS 证书，请解除关联');
        }
        $c['protocol_settings'][$path] ??= [];
        $c['protocol_settings'][$path]['server_name'] = $cert['sni'];
        $c['cert_config'] = [
          'cert_mode' => 'content',
          'cert_content' => $cert['cert_content'],
          'key_content' => $cert['key_content'],
        ];
        return $c;
    }
    public static function fingerprint(array $c): string
    {
        if (($c['cert_config']['cert_mode'] ?? null) === 'content') {
            foreach (['cert_content', 'key_content'] as $field) {
                if (is_string($c['cert_config'][$field] ?? null)) {
                    $c['cert_config'][$field] = rtrim($c['cert_config'][$field], " \t\r\n");
                }
            }
        }
        $c = self::normalize($c);
        $path = self::path($c);
        $v = [
          $c['type'],
          $path,
          $path ? $c['protocol_settings'][$path]['server_name'] ?? null : null,
          $c['cert_config'] ?? null,
        ];
        // Stable across database JSON key ordering.
        $sort = function (&$x) use (&$sort) {
            if (is_array($x)) {
                ksort($x);
                foreach ($x as &$a) {
                    $sort($a);
                }
            }
        };
        $sort($v);
        return hash('sha256', json_encode($v, JSON_THROW_ON_ERROR));
    }
}
