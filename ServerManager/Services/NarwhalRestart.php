<?php

namespace Plugin\ServerManager\Services;

use App\Models\ServerMachine;
use Plugin\ServerManager\Providers\NarwhalClient;

final class NarwhalRestart
{
    private const RECHECK = 60;
    private const COOLDOWN = 1800;

    /** Called only after a routine check lost both heartbeat and SSH connectivity. */
    public static function afterDisconnect(object $host, ServerMachine $machine, string $lease): array
    {
        $submitting = false;
        try {
            $carrier = self::activeCarrier($host);
            if (!$carrier || !self::enabled()) {
                return [];
            }
            $key = 'narwhal-restart:'.$carrier->id;
            if (self::suppressed(Store::read($key), $machine)) {
                return [];
            }
            if ($host->status !== 'ssh_offline' || $host->checked_at < time() - 600
                || $machine->last_seen_at > $host->checked_at || $host->checked_at > time() - self::RECHECK) {
                return [
                    'status' => 'ssh_offline', 'next_check_at' => time() + self::RECHECK,
                    'message' => '心跳过期且 SSH 无法连接，下一轮巡检将复查独角鲸实例。',
                ];
            }
            $order = Store::unpack($carrier->snapshot)['provider_order'] ?? null;
            if (empty($order['remark']) || empty($order['plan_id'])) {
                return ['message' => '缺少独角鲸订单信息，已跳过自动重启。'];
            }
            $client = new NarwhalClient();
            $vm = $client->vm($carrier->provider_vm_id);
            if ($vm['status'] !== 'running') {
                return ['message' => '独角鲸未报告实例正在运行，已跳过自动重启。'];
            }
            if ($vm['remark'] !== $order['remark'] || $vm['plan_id'] !== $order['plan_id']
                || !CarrierProvisioner::matchesCloudSsh($carrier, $vm, $client->forwards($vm['id']))) {
                return ['message' => '独角鲸实例或 SSH 入口与登记不符，已跳过自动重启。'];
            }

            // Recheck after the network read and persist the attempt before POST, even if its reply is lost.
            $submitting = Store::locked($key, function (array $state) use ($key, $host, $carrier, $lease, $order) {
                $current = Hosts::table()->where('id', $host->id)->where('desired', 'managed')
                    ->where('lease', $lease)->where('lease_until', '>', time() + 30)
                    ->where('generation', $host->generation)->where('revision', $host->revision)
                    ->where('instance_id', $carrier->id)->where('machine_id', $carrier->native_machine_id)
                    ->whereNull('action')->whereNull('observed_fingerprint')->where('debug_until', '<=', time())
                    ->where('debug_applied', false)->lockForUpdate()->first();
                if (!$current || !Settings::enabled() || !self::enabled()
                    || CarrierOperations::blocking(CarrierOperations::table()->where('host_id', $host->id))->exists()) {
                    return false;
                }
                $active = self::activeCarrier($current);
                $machine = ServerMachine::whereKey($current->machine_id)->lockForUpdate()->first();
                if (!$active || $active->provider_vm_id !== $carrier->provider_vm_id
                    || $active->connection !== $carrier->connection || $active->fingerprint !== $carrier->fingerprint
                    || $active->address !== $carrier->address || $active->port !== $carrier->port
                    || (Store::unpack($active->snapshot)['provider_order'] ?? null) !== $order
                    || !$machine?->is_active || Worker::fresh($machine) || self::suppressed($state, $machine)) {
                    return false;
                }
                Store::put($key, ['attempted_at' => time()]);
                return true;
            });
            if (!$submitting) {
                return ['message' => '心跳、配置或任务状态已变化，已取消自动重启。'];
            }
            $client->restart($vm['id']);
            return [
                'status' => 'restarting', 'failures' => 0, 'next_check_at' => time() + Worker::grace(),
                'message' => '独角鲸已接受自动重启请求，等待 XBoard 收到新心跳。',
            ];
        } catch (\Throwable $error) {
            if (!$submitting) {
                return ['message' => '无法核实独角鲸实例及状态，未提交自动重启。'];
            }
            return ['message' => $error instanceof Failure && $error->kind === 'PROVIDER_REJECTED'
                ? '独角鲸拒绝了自动重启请求，本次离线不再重复提交。'
                : '独角鲸自动重启结果未确认，本次离线不再重复提交，请在供应商面板核对。'];
        }
    }

    private static function enabled(): bool
    {
        return (Store::read('settings')['narwhal_auto_restart'] ?? true) === true;
    }

    private static function activeCarrier(object $host): ?object
    {
        $carrier = Instances::table()->where('id', $host->instance_id)->where('host_id', $host->id)
            ->where('native_machine_id', $host->machine_id)->where('lifecycle', 'active')
            ->where('source', 'narwhal')->whereNotNull('provider_vm_id')->first();
        if (!$carrier || !$host->fingerprint || $carrier->fingerprint !== $host->fingerprint) {
            return null;
        }
        $connection = Store::unpack($host->connection);
        return ($connection['host'] ?? null) === $carrier->address && (int) ($connection['port'] ?? 0) === (int) $carrier->port
            ? $carrier : null;
    }

    private static function suppressed(array $state, ServerMachine $machine): bool
    {
        $attempt = $state['attempted_at'] ?? null;
        return $attempt !== null && ($machine->last_seen_at <= $attempt || time() < $attempt + self::COOLDOWN);
    }
}
