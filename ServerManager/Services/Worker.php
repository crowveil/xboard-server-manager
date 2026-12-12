<?php

namespace Plugin\ServerManager\Services;

use App\Models\ServerMachine;
use Plugin\ServerManager\Transport\{Remote, Ssh};

final class Worker
{
    public static function grace(): int
    {
        return max(
            180,
            3 *
            max(
                (int) admin_setting('server_push_interval', 60),
                (int) admin_setting('server_pull_interval', 60),
            ),
        );
    }
    public static function fresh(?ServerMachine $m): bool
    {
        return $m && $m->last_seen_at && $m->last_seen_at >= time() - self::grace();
    }
    public static function tick(): int
    {
        if (!Settings::enabled()) {
            return 0;
        }
        Logs::prune();
        Certificates::notifyPending();
        Store::put('worker', ['last_tick' => time()]);
        $ids = Hosts::table()
          ->where('desired', 'managed')
          ->whereNotNull('machine_id')
          ->whereNotNull('instance_id')
          ->whereNotExists(function ($q) {
              CarrierOperations::blocking($q->selectRaw('1')->from('server_manager_operations')->whereColumn('host_id', 'server_manager_hosts.id'));
          })
          ->where('next_check_at', '<=', time())
          ->where('lease_until', '<=', time())
          ->orderBy('next_check_at')
          ->limit(3)
          ->pluck('id');
        foreach ($ids as $id) {
            if (!Settings::enabled()) {
                break;
            }
            Store::put('worker', ['last_tick' => time()]);
            self::run($id);
        }
        return count($ids);
    }
    public static function backoff(int $failures, int $minutes): int
    {
        return min(3600, max($minutes * 60, 60 * 2 ** min($failures, 6)));
    }
    public static function run(string $id, ?Remote $remote = null, ?callable $binary = null): void
    {
        if (!Settings::enabled()) {
            return;
        }
        $lease = bin2hex(random_bytes(16));
        if (
            !Hosts::table()
              ->where('id', $id)
              ->where('desired', 'managed')
            ->whereNotNull('machine_id')
            ->whereNotNull('instance_id')
            ->whereNotExists(function ($q) {
                CarrierOperations::blocking($q->selectRaw('1')->from('server_manager_operations')->whereColumn('host_id', 'server_manager_hosts.id'));
            })
              ->where('lease_until', '<=', time())
              ->update(['lease' => $lease, 'lease_until' => time() + 900])
        ) {
            return;
        }
        $r = Hosts::table()->where('id', $id)->first();
        $p = json_decode($r->profile, true);
        $update = [];
        $locked = false;
        $connected = false;
        $uploaded = false;
        $remote ??= new Ssh();
        $binary ??= fn ($arch) => Binaries::get($arch);
        $debug = $r->debug_until > time();
        $conn = Store::unpack($r->connection);
        $m = null;
        $offlineCheck = false;
        try {
            $m = $r->machine_id ? ServerMachine::find($r->machine_id) : null;
            if (!$m) {
                throw new Failure('XBoard 服务器记录已不存在，未自动重新创建。', 409, 'machine_missing');
            }
            if (!$m->is_active) {
                throw new Failure('XBoard 中的服务器已停用，未自动拉起。', 409, 'machine_disabled');
            }
            $fresh = self::fresh($m);
            if (
                !$r->action &&
                !$debug &&
                !$r->debug_applied &&
                ($fresh || ($r->status === 'starting' && $r->last_remote_at > time() - self::grace()))
            ) {
                if ($fresh) {
                    NodeReadiness::inspect($r, $remote, fn ($info) => ContainerLoad::record($r, $info));
                }
                $update = [
                  'status' => $fresh ? 'online' : 'starting',
                  'message' => $fresh
                    ? 'XBoard 原生心跳正常。'
                    : '等待首次面板心跳，处于启动宽限期。',
                  'failures' => 0,
                  'next_check_at' => time() + 60,
                ];
                return;
            }
            Store::event(
                $id,
                $fresh
                ? '正在执行配置更新、手动操作或 Debug 采集。'
                : 'XBoard 心跳缺失或过期，开始 SSH 检查。',
            );
            $offlineCheck = !$fresh && !$r->action && !$debug && !$r->debug_applied && !$r->observed_fingerprint;
            $remote->connect($conn, $r->fingerprint);
            $connected = true;
            $sample = ContainerLoad::due($r);
            $info = $remote->inspect($id, $sample);
            if (!empty($info['instance']) && !hash_equals($r->instance_id, $info['instance'])) {
                throw new Failure('远端安装实例身份不匹配，未改变机器认证。', 409, 'identity_conflict');
            }
            if ($sample) {
                ContainerLoad::record($r, $info);
            }
            if ($debug) {
                Logs::write(
                    $id,
                    $r->instance_id,
                    '远端检查：' . json_encode($info, JSON_UNESCAPED_UNICODE),
                    'debug',
                    'plugin',
                    [$conn['password'] ?? '', $conn['private_key'] ?? '', $conn['passphrase'] ?? '', $m->token, $conn['host']],
                );
            }
            self::collect($remote, $r, $conn, $m->token);
            // Logs must be fetched without restarting an otherwise healthy process.
            if (
                $fresh &&
                !$r->action &&
                $debug &&
                $r->debug_applied &&
                ($info['running'] ?? '0') === '1'
            ) {
                $update = [
                  'status' => 'online',
                  'message' => 'XBoard 心跳正常，已采集 Debug 日志。',
                  'metrics' => json_encode($info),
                  'failures' => 0,
                  'next_check_at' => time() + 60,
                ];
                return;
            }
            if (($info['pending_upgrade'] ?? '0') === '1') {
                $remote->acquire($id, $lease);
                $locked = true;
                $out = $remote->rollback($id, $lease);
                $update['metrics'] = json_encode($out);
                throw new Failure(
                    '发现中断的升级，已尝试恢复旧版本，请检查后重新提交。',
                    409,
                    'upgrade_interrupted',
                );
            }
            $needBinary = ($info['binary'] ?? '0') !== '1';
            $file = null;
            if ($needBinary) {
                Store::event($id, '正在查询 GitHub 最新稳定版并校验官方程序。');
                $file = $binary($info['arch'] ?? '');
            }
            if (
                !Settings::enabled() ||
                !Hosts::table()
                  ->where('id', $id)
                  ->where('lease', $lease)
                  ->where('generation', $r->generation)
                  ->where('lease_until', '>', time() + 300)
                  ->exists()
            ) {
                throw new Failure('任务配置已变化或执行过久，等待重新执行。', 409, 'deferred');
            }
            $remote->acquire($id, $lease);
            $locked = true;
            if ($needBinary) {
                $uploaded = true;
                Store::event($id, '正在上传官方程序 ' . $file['version'] . '。');
                $remote->upload($id, $lease, $file);
            }

            $p['_instance'] = $r->instance_id;
            $p['_debug'] = $debug;
            $out = $remote->apply(
                $id,
                $lease,
                $p,
                (int) $m->id,
                (string) $m->token,
                Settings::panel(),
                $uploaded,
            );
            if (($out['running'] ?? '0') !== '1') {
                throw new Failure('托管进程未正常运行。', 422, 'remote');
            }
            if ($uploaded) {
                $remote->commit($id, $lease);
            }
            $uploaded = false;
            $m->refresh();
            $fresh = self::fresh($m);
            $restarted = ($out['restarted'] ?? '0') === '1';
            $status = $fresh ? 'online' : ($restarted ? 'starting' : 'communication');
            $message = $fresh
              ? 'XBoard 已收到服务器心跳。'
              : ($restarted
                ? '进程已启动，等待新心跳。'
                : '进程正常但面板心跳过期，请检查网络、面板地址及认证；未重复重装。');
            $update = [
              'status' => $status,
              'message' => $message,
              'metrics' => json_encode($out),
              'failures' => 0,
              'action' => null,
              'observed_fingerprint' => null,
              'debug_applied' => $debug,
              'next_check_at' => time() + ($debug ? 60 : $p['check_minutes'] * 60),
            ];
            Store::event($id, $message);
            self::collect($remote, $r, $conn, $m->token);
        } catch (\Throwable $e) {
            $rollback = null;
            if ($uploaded && $locked) {
                try {
                    $rollback = $remote->rollback($id, $lease);
                    Store::event(
                        $id,
                        ($rollback['rolled_back'] ?? '0') === '1'
                        ? '升级失败，已恢复旧程序；运行状态请查看心跳。'
                        : '安装失败，没有可恢复的旧程序。',
                        'warn',
                    );
                } catch (\Throwable $ignored) {
                    Store::event($id, '远端回滚未完成，下一次 SSH 检查将尝试恢复。', 'error');
                }
            }
            $kind = $e instanceof Failure ? $e->kind : 'error';
            $message = $e instanceof Failure ? $e->reason : '任务异常（' . class_basename($e) . '）';
            $failures = $r->failures + 1;
            $update = array_merge($update, [
              'status' => $kind,
              'message' => $message,
              'failures' => $failures,
              'next_check_at' => time() + self::backoff($failures, $p['check_minutes']),
            ]);
            if ($kind === 'upgrade_interrupted') {
                $update['action'] = null;
            }
            if ($rollback) {
                $update['metrics'] = json_encode($rollback);
            }
            if ($kind === 'hostkey') {
                $update['observed_fingerprint'] = $remote->observed();
            }
            Logs::write($id, $r->instance_id, $message, 'error', 'plugin', [
              $conn['password'] ?? '',
              $conn['private_key'] ?? '',
              $conn['passphrase'] ?? '',
              $conn['host'] ?? '',
              $m?->token ?? '',
            ]);
            if ($offlineCheck && !$connected && $kind === 'ssh' && $remote->observed() === null) {
                $restart = NarwhalRestart::afterDisconnect($r, $m, $lease);
                if (isset($restart['message'])) {
                    Logs::write($id, $r->instance_id, $restart['message'], 'warn');
                }
                $update = $restart + $update;
            }
            if ($debug) {
                $detail =
                  ($e instanceof Failure ? $e->reason : '远端任务异常') .
                  '；异常位置：' .
                  basename($e->getFile()) .
                  ':' .
                  $e->getLine() .
                  '；类型：' .
                  get_class($e);
                Logs::write($id, $r->instance_id, $detail, 'debug', 'plugin', [
                  $conn['password'] ?? '',
                $conn['private_key'] ?? '',
                $conn['passphrase'] ?? '',
                  $conn['private_key'] ?? '',
                  $conn['passphrase'] ?? '',
                  $conn['host'] ?? '',
                  $m?->token ?? '',
                ]);
            }
            if ($connected) {
                self::collect($remote, $r, $conn, $m?->token ?? '');
            }
        } finally {
            if ($locked) {
                try {
                    $remote->release($id, $lease);
                } catch (\Throwable $e) {
                }
            }
            try {
                $remote->disconnect();
            } catch (\Throwable $e) {
            }
            if ($connected) {
                $update['last_remote_at'] = time();
            }
            Hosts::table()
              ->where('id', $id)
              ->where('lease', $lease)
              ->where('generation', $r->generation)
              ->update(array_merge($update, ['checked_at' => time(), 'updated_at' => time()]));
            Hosts::table()
              ->where('id', $id)
              ->where('lease', $lease)
              ->update(['lease' => null, 'lease_until' => 0]);
        }
    }
    private static function collect(Remote $remote, object $r, array $c, string $token): void
    {
        try {
            $data = $remote->logs($r->id);
            $hash = hash('sha256', $data);
            $last = Hosts::table()->where('id', $r->id)->value('log_hash');
            if ($data !== '' && $hash !== $last) {
                Logs::write(
                    $r->id,
                    $r->instance_id,
                    $data,
                    preg_match('/\b(error|fatal|panic)\b/i', $data)
                    ? 'error'
                    : (preg_match('/\bwarn(?:ing)?\b/i', $data)
                      ? 'warn'
                      : 'info'),
                    'remote',
                    [$token, $c['password'] ?? '', $c['private_key'] ?? '', $c['passphrase'] ?? '', $c['host'] ?? ''],
                );
                Hosts::table()
                  ->where('id', $r->id)
                  ->update(['log_hash' => $hash]);
            }
        } catch (\Throwable $e) {
            Logs::write(
                $r->id,
                $r->instance_id,
                '远端日志采集失败：' .
                ($e instanceof Failure ? $e->reason : 'SSH 读取异常') .
                '；保留已采集日志。',
                'warn',
            );
        }
    }
}
