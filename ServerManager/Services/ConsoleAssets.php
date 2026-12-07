<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\Log;

final class ConsoleAssets
{
    private const FILES = ['kit.js', 'kit.css', 'console.js', 'console.css', 'console.html'];
    private static function filesPresent(string $target): bool
    {
        clearstatcache();
        if (is_link($target) || !is_dir($target)) {
            return false;
        }
        foreach (self::FILES as $file) {
            $path = $target . '/' . $file;
            if (is_link($path) || !is_file($path)) {
                return false;
            }
        }
        return true;
    }
    public static function publish(bool $force = false): void
    {
        $target = public_path('plugins/' . Settings::CODE);
        if (!$force && self::filesPresent($target)) {
            return;
        }
        self::locked(function () use ($target, $force) {
            if (!$force && (!Settings::enabled() || self::filesPresent($target))) {
                return;
            }
            $parent = dirname($target);
            self::directory($parent);
            if (is_link($target)) {
                throw new \RuntimeException('发布目录不能是符号链接：' . $target);
            }
            $stage = $parent . '/.server_manager-' . bin2hex(random_bytes(8));
            self::directory($stage);
            try {
                foreach (self::FILES as $file) {
                    $source = dirname(__DIR__) . '/resources/assets/' . $file;
                    if (!@copy($source, $stage . '/' . $file)) {
                        throw new \RuntimeException('页面资源复制失败：' . $source . ' -> ' . $stage);
                    }
                    @chmod($stage . '/' . $file, 0644);
                    self::ownership($stage . '/' . $file);
                }
                if (!is_dir($target)) {
                    // Expose the directory only after all files have been staged.
                    if (!@rename($stage, $target)) {
                        throw new \RuntimeException('页面目录发布失败：' . $target);
                    }
                } else {
                    // Publish scripts and styles before the HTML that references them.
                    foreach (self::FILES as $file) {
                        if (!@rename($stage . '/' . $file, $target . '/' . $file)) {
                            throw new \RuntimeException('页面资源更新失败：' . $target . '/' . $file);
                        }
                    }
                }
            } finally {
                foreach (self::FILES as $file) {
                    if (is_file($stage . '/' . $file)) {
                        @unlink($stage . '/' . $file);
                    }
                }
                if (is_dir($stage)) {
                    @rmdir($stage);
                }
            }
        });
    }
    public static function healthy(): bool
    {
        $target = public_path('plugins/' . Settings::CODE);
        foreach (self::FILES as $file) {
            $source = dirname(__DIR__) . '/resources/assets/' . $file;
            $copy = $target . '/' . $file;
            if (is_link($target) || is_link($copy) || !is_file($source) || !is_file($copy)
              || @hash_file('sha256', $source) !== @hash_file('sha256', $copy)) {
                return false;
            }
        }
        return true;
    }
    public static function remove(): void
    {
        self::locked(function () {
            $target = public_path('plugins/' . Settings::CODE);
            if (is_link($target)) {
                throw new \RuntimeException('清理目录不能是符号链接：' . $target);
            }
            if (!is_dir($target)) {
                return;
            }
            foreach (self::FILES as $file) {
                $path = $target . '/' . $file;
                if ((file_exists($path) || is_link($path)) && !@unlink($path)) {
                    throw new \RuntimeException('页面资源清理失败：' . $path);
                }
            }
            if (!@rmdir($target)) {
                throw new \RuntimeException(
                    '页面目录仍存在，请检查额外文件或独立挂载；重新启用前需移除该目录：' . $target,
                );
            }
        });
    }
    private static function directory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }
        if (!@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new \RuntimeException('无法创建页面发布目录，请检查 PHP 写权限：' . $path);
        }
        self::ownership($path);
    }
    private static function ownership(string $path): void
    {
        // CLI startup may run as root while web workers run as the plugin owner.
        $source = dirname(__DIR__) . '/resources/assets';
        $uid = fileowner($source);
        $gid = filegroup($source);
        if ($uid !== false) {
            @chown($path, $uid);
        }
        if ($gid !== false) {
            @chgrp($path, $gid);
        }
    }
    private static function locked(callable $action): void
    {
        $handle = null;
        try {
            $dir = storage_path('app/server_manager');
            self::directory($dir);
            $handle =
              @fopen($dir . '/console-assets.lock', 'c') ?: @fopen($dir . '/console-assets.lock', 'r');
            if (!$handle || !flock($handle, LOCK_EX)) {
                throw new \RuntimeException('页面发布锁无法取得：' . $dir);
            }
            $action();
        } catch (\Throwable $e) {
            // Asset problems must not prevent route registration or other plugin work.
            try {
                Log::warning('ServerManager 页面资源：' . $e->getMessage());
            } catch (\Throwable $ignored) {
            }
        } finally {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }
}
