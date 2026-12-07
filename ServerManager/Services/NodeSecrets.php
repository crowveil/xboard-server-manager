<?php

namespace Plugin\ServerManager\Services;

use App\Http\Controllers\V2\Admin\Server\ManageController;
use Illuminate\Http\Request;
use Symfony\Component\Process\Process;

final class NodeSecrets
{
    public static function blank(mixed $v): bool
    {
        return $v === null || $v === '';
    }
    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
    private static function rawKey(string $text): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $text)) {
            throw new Failure('Reality 密钥应为 32 字节的 Base64URL 字符串；留空可自动生成');
        }
        $raw = base64_decode(strtr($text, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== 32 || self::encode($raw) !== $text) {
            throw new Failure('Reality 密钥格式无效');
        }
        return $raw;
    }
    private static function publicKey(string $raw): string
    {
        if (function_exists('sodium_crypto_scalarmult_base')) {
            return sodium_crypto_scalarmult_base($raw);
        }
        require_once dirname(__DIR__) . '/Transport/autoload.php';
        return \Plugin\ServerManager\Vendor\phpseclib3\Crypt\EC::loadPrivateKeyFormat(
            'MontgomeryPrivate',
            $raw,
        )
          ->getPublicKey()
          ->toString('MontgomeryPublic');
    }
    public static function clear(array $c, bool $clearEncryption = true): array
    {
        $p = &$c['protocol_settings'];
        if (!is_array($p)) {
            return $c;
        }
        if (in_array($c['type'], ['vless', 'trojan'], true) && (int) ($p['tls'] ?? 0) === 2) {
            foreach (['private_key', 'public_key', 'short_id'] as $k) {
                $p['reality_settings'][$k] = null;
            }
        }
        if ($c['type'] === 'hysteria' && !empty($p['obfs']['open'])) {
            $p['obfs']['password'] = null;
        }
        foreach (['tls', 'tls_settings'] as $key) {
            if (is_array($p[$key] ?? null) && !empty($p[$key]['ech']['enabled'])) {
                foreach (['key', 'config', 'key_path', 'config_path'] as $k) {
                    unset($p[$key]['ech'][$k]);
                }
            }
        }
        if ($clearEncryption && !empty($p['encryption']['enabled'])) {
            foreach (['encryption', 'decryption'] as $k) {
                $p['encryption'][$k] = null;
            }
        }
        return $c;
    }
    public static function echName(array $c): string
    {
        foreach (['tls_settings', 'tls'] as $key) {
            $tls = $c['protocol_settings'][$key] ?? null;
            if (!is_array($tls) || empty($tls['ech']['enabled'])) {
                continue;
            }
            $bytes = self::pemBytes($tls['ech']['config'] ?? '', 'ECH CONFIGS');
            if (strlen($bytes) < 14 || substr($bytes, 2, 2) !== "\xfe\x0d") {
                return '';
            }
            $pos = 9;
            $len = unpack('n', substr($bytes, $pos, 2))[1];
            $pos += 2 + $len;
            if (strlen($bytes) < $pos + 2) {
                return '';
            }
            $len = unpack('n', substr($bytes, $pos, 2))[1];
            $pos += 2 + $len + 1;
            if (strlen($bytes) < $pos + 1) {
                return '';
            }
            $len = ord($bytes[$pos++]);
            return strlen($bytes) >= $pos + $len ? substr($bytes, $pos, $len) : '';
        }
        return '';
    }
    private static function pemBytes(string $pem, string $label): string
    {
        if (
            !preg_match(
                '/\A\s*-----BEGIN ' .
                preg_quote($label, '/') .
                '-----\s*([A-Za-z0-9+\/=\s]+)\s*-----END ' .
                preg_quote($label, '/') .
                '-----\s*\z/',
                $pem,
                $m,
            )
        ) {
            return '';
        }
        return base64_decode(preg_replace('/\s/', '', $m[1]), true) ?: '';
    }
    private static function validateEch(array $e): void
    {
        $keys = self::pemBytes($e['key'], 'ECH KEYS');
        $configs = self::pemBytes($e['config'], 'ECH CONFIGS');
        if (strlen($keys) < 40 || strlen($configs) < 45) {
            throw new Failure('ECH 需要有效且配套的 ECH KEYS / ECH CONFIGS PEM；两项留空可自动生成');
        }
        $n = unpack('n', substr($keys, 0, 2))[1];
        if ($n !== 32) {
            throw new Failure('目前仅支持校验 X25519 ECH 密钥');
        }
        $config = substr($keys, 36);
        $length = unpack('n', substr($keys, 34, 2))[1];
        if (
            strlen($config) !== $length ||
            substr($configs, 2) !== $config ||
            unpack('n', substr($configs, 0, 2))[1] !== $length ||
            substr($config, 0, 2) !== "\xfe\x0d" ||
            substr($config, 5, 2) !== "\x00\x20" ||
            substr($config, 7, 2) !== "\x00\x20" ||
            substr($config, 9, 32) !== self::publicKey(substr($keys, 2, 32))
        ) {
            throw new Failure('ECH 密钥与配置不配套，请提供完整配对内容或两项同时留空');
        }
    }
    public static function validate(array $c, string $publicName = ''): void
    {
        $p = $c['protocol_settings'] ?? [];
        if (in_array($c['type'], ['vless', 'trojan'], true) && (int) ($p['tls'] ?? 0) === 2) {
            $r = $p['reality_settings'] ?? [];
            $private = $r['private_key'] ?? null;
            $public = $r['public_key'] ?? null;
            if (self::blank($private) !== self::blank($public)) {
                throw new Failure('Reality 公私钥请成对填写，或两项同时留空自动生成');
            }
            if (
                !self::blank($private) &&
                !hash_equals(self::publicKey(self::rawKey($private)), self::rawKey($public))
            ) {
                throw new Failure('Reality 公私钥不匹配');
            }
            if (
                !self::blank($r['short_id'] ?? null) &&
                !preg_match('/^(?:[a-fA-F0-9]{2}){1,8}$/D', $r['short_id'])
            ) {
                throw new Failure('Reality Short ID 应为 2–16 位偶数长度十六进制字符；留空可自动生成');
            }
        }
        foreach (['tls', 'tls_settings'] as $key) {
            if (!is_array($p[$key] ?? null) || empty($p[$key]['ech']['enabled'])) {
                continue;
            }
            $e = $p[$key]['ech'];
            $blank = self::blank($e['key'] ?? null);
            if ($blank !== self::blank($e['config'] ?? null)) {
                throw new Failure('ECH 密钥与配置请成对填写，或两项同时留空');
            }
            if ($blank) {
                if (
                    !preg_match(
                        '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD',
                        $publicName,
                    )
                ) {
                    throw new Failure('自动生成 ECH 时需要填写公开域名 public_name');
                }
                if (!function_exists('sodium_crypto_scalarmult_base')) {
                    throw new Failure('原生 ECH 生成需要 PHP sodium 扩展');
                }
            } else {
                self::validateEch($e);
            }
        }
        if (!empty($p['encryption']['enabled'])) {
            $e = $p['encryption'];
            $blank = self::blank($e['encryption'] ?? null);
            if ($blank !== self::blank($e['decryption'] ?? null)) {
                throw new Failure('VLESS Encryption 请成对填写，或两项同时留空调用官方生成工具');
            }
            if (
                !$blank &&
                (!preg_match(
                    '/^mlkem768x25519plus\.[a-zA-Z0-9_-]+\.[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)+$/D',
                    $e['encryption'],
                ) ||
                  !preg_match(
                      '/^mlkem768x25519plus\.[a-zA-Z0-9_-]+\.[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)+$/D',
                      $e['decryption'],
                  ))
            ) {
                throw new Failure('VLESS Encryption 需要官方生成的完整配置字符串，不是普通密码');
            }
        }
    }
    public static function materialize(array $entry): array
    {
        $c = $entry['config'];
        $name = $entry['ech_public_name'] ?? '';
        self::validate($c, $name);
        $p = $c['protocol_settings'] ?? [];
        if (in_array($c['type'], ['vless', 'trojan'], true) && (int) ($p['tls'] ?? 0) === 2) {
            if (self::blank($p['reality_settings']['private_key'] ?? null)) {
                $private = random_bytes(32);
                $p['reality_settings']['private_key'] = self::encode($private);
                $p['reality_settings']['public_key'] = self::encode(self::publicKey($private));
            }
            if (self::blank($p['reality_settings']['short_id'] ?? null)) {
                $p['reality_settings']['short_id'] = bin2hex(random_bytes(8));
            }
        }
        if (
            $c['type'] === 'hysteria' &&
            !empty($p['obfs']['open']) &&
            self::blank($p['obfs']['password'] ?? null)
        ) {
            $p['obfs']['password'] = bin2hex(random_bytes(16));
        }
        foreach (['tls', 'tls_settings'] as $key) {
            if (
                is_array($p[$key] ?? null) &&
                !empty($p[$key]['ech']['enabled']) &&
                self::blank($p[$key]['ech']['key'] ?? null)
            ) {
                $response = app(ManageController::class)->generateEchKey(
                    Request::create('/', 'POST', ['public_name' => $name]),
                );
                $data =
                  $response instanceof \Illuminate\Http\JsonResponse ? $response->getData(true) : $response;
                $data = $data['data'] ?? $data;
                if (empty($data['key']) || empty($data['config'])) {
                    throw new Failure('原生 ECH 生成返回格式不兼容');
                }
                $p[$key]['ech']['key'] = $data['key'];
                $p[$key]['ech']['config'] = $data['config'];
                unset($p[$key]['ech']['key_path'], $p[$key]['ech']['config_path']);
            }
        }
        if (
            !empty($p['encryption']['enabled']) &&
            self::blank($p['encryption']['encryption'] ?? null)
        ) {
            $p['encryption'] = array_merge($p['encryption'], self::generateVless());
        }
        $c['protocol_settings'] = $p;
        return $c;
    }
    public static function vlessTool(): ?string
    {
        // Fixed admin-managed locations only. No user input becomes a command or argument.
        foreach (
            [storage_path('app/server_manager/tools/xray'), '/usr/local/bin/xray', '/usr/bin/xray'] as $path
        ) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        return null;
    }
    public static function generateVless(): array
    {
        $path = self::vlessTool();
        if (!$path) {
            throw new Failure(
                'VLESS Encryption 留空需要面板端的官方 xray vlessenc 工具。请安装到 storage/app/server_manager/tools/xray，或填入完整配套配置；Reality 不需要此工具。',
            );
        }
        try {
            $process = new Process([$path, 'vlessenc']);
            $process->setTimeout(15);
            $process->mustRun();
            return self::parseVless($process->getOutput());
        } catch (\Throwable $e) {
            throw new Failure(
                '官方 VLESS Encryption 生成失败，请检查工具版本与面板执行权限；没有创建节点。',
            );
        }
    }
    public static function parseVless(string $output): array
    {
        // Official vlessenc prints X25519 and ML-KEM alternatives. Select one complete
        // adjacent pair, never mix the two authentication modes or expose output in logs.
        if (
            strlen($output) > 65536 ||
            !preg_match(
                '/"decryption"\s*:\s*"(mlkem768x25519plus\.[^"\r\n]+)"\s*[,\s]*"encryption"\s*:\s*"(mlkem768x25519plus\.[^"\r\n]+)"/',
                $output,
                $m,
            )
        ) {
            throw new Failure('官方生成结果格式不兼容');
        }
        return ['decryption' => $m[1], 'encryption' => $m[2]];
    }
}
