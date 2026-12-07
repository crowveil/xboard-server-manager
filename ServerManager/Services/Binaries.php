<?php

namespace Plugin\ServerManager\Services;

use GuzzleHttp\{Client, ClientInterface};

final class Binaries
{
    public const API = 'https://api.github.com/repos/cedar2025/Xboard-Node/releases/latest';
    public static function latest(string $arch, ?ClientInterface $http = null): array
    {
        if (!in_array($arch, ['amd64', 'arm64'], true)) {
            throw new Failure('不支持的 CPU 架构');
        }
        try {
            $response = ($http ?? new Client())->request('GET', self::API, [
              'headers' => [
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'XBoard-ServerManager/' . Settings::version(),
              ],
              'connect_timeout' => 10,
              'timeout' => 25,
              'verify' => true,
              'allow_redirects' => false,
            ]);
            $r = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
            $tag = $r['tag_name'] ?? '';
            if (
                !preg_match('/^v?[0-9][A-Za-z0-9._-]{0,79}$/D', $tag) ||
                !isset($r['draft'], $r['prerelease']) ||
                $r['draft'] ||
                $r['prerelease']
            ) {
                throw new \RuntimeException('release');
            }
            $name = 'xboard-node-linux-' . $arch;
            foreach ($r['assets'] ?? [] as $asset) {
                if (($asset['name'] ?? '') !== $name) {
                    continue;
                }
                if (!preg_match('/^sha256:([a-f0-9]{64})$/D', $asset['digest'] ?? '', $m)) {
                    throw new \RuntimeException('digest');
                }
                $url = 'https://github.com/cedar2025/Xboard-Node/releases/download/' . $tag . '/' . $name;
                if (($asset['browser_download_url'] ?? '') !== $url) {
                    throw new \RuntimeException('url');
                }
                if (($asset['size'] ?? 0) <= 0 || $asset['size'] > 160 * 1048576) {
                    throw new \RuntimeException('size');
                }
                return [
                  'version' => $tag,
                  'arch' => $arch,
                  'sha256' => $m[1],
                  'url' => $url,
                  'size' => (int) $asset['size'],
                ];
            }
        } catch (\Throwable $e) {
            throw new Failure(
                '无法确认 GitHub 最新稳定版或官方 SHA-256，请检查网络/API 限额后重试；未降级到旧版。',
                422,
                'download',
            );
        }
        throw new Failure('最新稳定版没有此架构的官方程序', 422, 'download');
    }
    public static function get(string $arch, ?ClientInterface $http = null): array
    {
        $http ??= new Client();
        $a = self::latest($arch, $http); // Always resolve first, even if a cached binary exists.
        $dir = storage_path('app/server_manager/binaries');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new Failure('无法创建程序缓存目录');
        }
        $path = $dir . '/' . $a['version'] . '-' . $arch . '-' . $a['sha256'];
        $lock = fopen($path . '.lock', 'c');
        if (!$lock) {
            throw new Failure('无法创建程序下载锁', 422, 'download');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new Failure('程序正在下载，请稍后重试', 409, 'download');
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            if (is_file($path) && hash_equals($a['sha256'], hash_file('sha256', $path))) {
                return $a + ['path' => $path];
            }
            try {
                $http->request('GET', $a['url'], [
                  'sink' => $tmp,
                  'connect_timeout' => 15,
                  'timeout' => 180,
                  'verify' => true,
                  'allow_redirects' => ['max' => 5, 'protocols' => ['https']],
                  'progress' => static function ($total, $done) {
                      if ($done > 160 * 1048576) {
                          throw new \RuntimeException('download too large');
                      }
                  },
                ]);
            } catch (\Throwable $e) {
                throw new Failure('下载最新 Xboard-Node 失败，请检查到 GitHub 的网络', 422, 'download');
            }
            if (
                !is_file($tmp) ||
                filesize($tmp) !== $a['size'] ||
                !hash_equals($a['sha256'], hash_file('sha256', $tmp))
            ) {
                throw new Failure('官方程序 SHA-256 或大小校验失败，未安装', 422, 'download');
            }
            chmod($tmp, 0600);
            if (!rename($tmp, $path)) {
                throw new Failure('程序缓存保存失败', 422, 'download');
            }
            return $a + ['path' => $path];
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
