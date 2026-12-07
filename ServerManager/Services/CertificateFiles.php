<?php

namespace Plugin\ServerManager\Services;

final class CertificateFiles
{
    private static function source(string $path): string
    {
        clearstatcache(true);
        $real = realpath($path);
        foreach (CertificateAccess::settings()['roots'] as $root) {
            if (
                $real &&
                str_starts_with($path, '/') &&
                str_starts_with($real, rtrim($root, '/') . '/') &&
                is_file($real) &&
                is_readable($real)
            ) {
                return $real;
            }
        }
        throw new Failure('证书文件无法读取，请检查映射路径与目录权限', 422);
    }
    private static function read(string $path, int $limit): string
    {
        $data = @file_get_contents(self::source($path), false, null, 0, $limit + 1);
        if ($data === false || $data === '' || strlen($data) > $limit) {
            throw new Failure('证书文件读取失败、为空或过大', 422);
        }
        return $data;
    }
    public static function load(array $c): array
    {
        unset($c['fingerprint'], $c['expires_at'], $c['domains']);
        $c['cert_content'] = self::read($c['cert_path'], 65536);
        $c['key_content'] = self::read($c['key_path'], 16384);
        // A renewal can replace the two mounted files at different times.
        $pattern = '~-----BEGIN CERTIFICATE-----[a-zA-Z0-9+/=\s]+-----END CERTIFICATE-----~';
        if (
            !preg_match_all($pattern, $c['cert_content'], $matches) ||
            trim(preg_replace($pattern, '', $c['cert_content'])) !== ''
        ) {
            throw new Failure('证书链必须包含完整的 PEM 证书', 422);
        }
        $leaf = null;
        foreach ($matches[0] as $pem) {
            $certificate = @openssl_x509_read($pem);
            if ($certificate === false) {
                throw new Failure('证书链包含无法解析的证书', 422);
            }
            $leaf ??= $certificate;
        }
        $key = str_starts_with(ltrim($c['key_content']), '-----BEGIN ')
            ? @openssl_pkey_get_private($c['key_content'], '')
            : false;
        if ($key === false || !openssl_x509_check_private_key($leaf, $key)) {
            throw new Failure('私钥无法读取或与证书链中的首张证书不匹配', 422);
        }
        return $c;
    }
    public static function sameContents(array $a, array $b): bool
    {
        foreach (['sni', 'cert_content', 'key_content'] as $key) {
            if (($a[$key] ?? null) !== ($b[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }
    public static function digest(array $c): string
    {
        return hash('sha256', $c['cert_content'] . "\0" . $c['key_content']);
    }
}
