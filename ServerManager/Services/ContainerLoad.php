<?php

namespace Plugin\ServerManager\Services;

use App\Models\ServerMachine;
use Illuminate\Support\Facades\Cache;

final class ContainerLoad
{
    private const INTERVAL = 900;
    private const SLOTS = 96;
    private const FRESH = 2700;
    private const HIGH = 80;

    private static function key(object $host): string
    {
        return 'server-manager:cgroup-v2:'.$host->instance_id.':'.$host->machine_id;
    }

    public static function due(object $host, bool $existingCheck = true): bool
    {
        try {
            $key = self::key($host).':due';
            if (!$existingCheck && (Cache::has($key) || !Cache::add('server-manager:cgroup-idle-check', true, 60))) {
                return false;
            }
            return Cache::add($key, true, self::INTERVAL);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function integer(array $info, string $key): ?int
    {
        $value = filter_var($info[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $value === false ? null : $value;
    }

    public static function record(object $host, array $info, ?int $now = null): void
    {
        if (!$host->instance_id || !$host->machine_id || ($info['instance'] ?? null) !== $host->instance_id ||
            (string) ($info['running'] ?? '') !== '1') {
            return;
        }
        $now ??= time();
        $key = self::key($host);
        try {
            Cache::lock($key.':writing', 10)->get(function () use ($info, $key, $now) {
                $state = Cache::get($key, []);
                if ($now <= ($state['at'] ?? 0)) {
                    return;
                }
                $stamp = $info['cg_stamp'] ?? '';
                if (!is_string($stamp) || !preg_match('/^[a-f0-9]{64}$/D', $stamp)) {
                    Cache::put($key, ['at' => $now, 'scope' => false], 90000);
                    return;
                }
                $limit = self::integer($info, 'cg_mem_max') ?: null;
                $quota = self::integer($info, 'cg_cpu_quota') ?: null;
                $period = self::integer($info, 'cg_cpu_period') ?: null;
                $usage = self::integer($info, 'cg_usage_usec');
                $wait = self::integer($info, 'cg_cpu_wait_usec');
                $uptime = self::integer($info, 'cg_uptime');
                $current = self::integer($info, 'cg_mem_current');
                $inactive = self::integer($info, 'cg_inactive_file');
                $identity = [$stamp, $limit, $quota, $period];
                // Discard the old series after a reboot, replacement, or capacity change.
                if (($state['identity'] ?? null) !== $identity) {
                    $state = [];
                }
                $memory = $limit && $current !== null && $inactive !== null && $inactive <= $current
                    ? min(100, 100 * (($current - $inactive) / $limit)) : null;
                $cpu = $cpuWait = null;
                if ($uptime !== null && isset($state['uptime'], $state['at'])) {
                    $elapsed = $uptime - $state['uptime'];
                    $wall = $now - $state['at'];
                    if ($elapsed >= 300 && $elapsed <= 1800 && abs($elapsed - $wall) <= 120) {
                        if ($quota && $period && $usage !== null && isset($state['usage']) && $usage >= $state['usage']) {
                            $percent = (($usage - $state['usage']) / (10000 * $elapsed)) * ($period / $quota);
                            // Allow brief quota bursts, but not a fundamentally inconsistent counter.
                            $cpu = $percent <= 120 ? min(100, $percent) : null;
                        }
                        if ($wait !== null && isset($state['wait']) && $wait >= $state['wait']) {
                            $percent = ($wait - $state['wait']) / (10000 * $elapsed);
                            $cpuWait = $percent <= 101 ? min(100, $percent) : null;
                        }
                    }
                }
                $slot = intdiv($now, self::INTERVAL);
                $samples = array_filter($state['samples'] ?? [], static fn ($i) => $i > $slot - self::SLOTS, ARRAY_FILTER_USE_KEY);
                $samples[$slot] = ['at' => $now, 'cpu' => $cpu, 'memory' => $memory, 'cpu_wait' => $cpuWait];
                Cache::put($key, ['at' => $now, 'scope' => true, 'identity' => $identity, 'limit' => $limit,
                    'quota' => $quota, 'period' => $period, 'usage' => $usage, 'wait' => $wait, 'uptime' => $uptime,
                    'samples' => $samples], 90000);
            });
        } catch (\Throwable) {
            // Sampling is supplementary; an unavailable cache must not interrupt listener checks or node recovery.
        }
    }

    private static function stats(array $values, int $slot, bool $current, int $threshold = self::HIGH): array
    {
        $count = count($values);
        $high = count(array_filter($values, static fn ($v) => $v >= $threshold));
        $segments = [0, 0, 0, 0];
        foreach (array_keys($values) as $i) {
            ++$segments[intdiv($slot - $i, 24)];
        }
        $enough = $count >= 72 && min($segments) >= 12 && max(array_keys($values)) - min(array_keys($values)) >= 80;
        $pct = $count ? intdiv($high * 100, $count) : null;
        return ['samples' => $count, 'high_samples' => $high, 'threshold_pct' => $threshold,
            'high_pct' => $pct, 'sufficient' => $enough, 'heavy' => $enough && $current ? $pct >= 75 : null];
    }

    public static function summary(object $host, ?ServerMachine $machine = null, ?int $now = null): array
    {
        $now ??= time();
        $slot = intdiv($now, self::INTERVAL);
        $state = [];
        if ($host->instance_id && $host->machine_id) {
            $machine ??= ServerMachine::find($host->machine_id);
            try {
                $state = Cache::get(self::key($host), []);
            } catch (\Throwable) {
                // A flushed or unavailable cache simply has no usable history.
            }
        }
        $online = $machine && (int) $machine->id === (int) $host->machine_id && $machine->is_active &&
            $machine->last_seen_at && $machine->last_seen_at >= $now - Worker::grace();
        $at = $state['at'] ?? null;
        $fresh = $at !== null && $at <= $now && $at >= $now - self::FRESH;
        $current = $online && $fresh && ($state['scope'] ?? false);
        $cpu = $cpuWait = $memory = $paired = [];
        $samples = [];
        foreach ($state['samples'] ?? [] as $i => $sample) {
            if ($i > $slot || $i <= $slot - self::SLOTS) {
                continue;
            }
            if ($sample['cpu'] !== null) {
                $cpu[$i] = $sample['cpu'];
            }
            if ($sample['memory'] !== null) {
                $memory[$i] = $sample['memory'];
            }
            if (isset($sample['cpu_wait'])) {
                $cpuWait[$i] = $sample['cpu_wait'];
            }
            if (isset($memory[$i]) && (isset($cpu[$i]) || isset($cpuWait[$i]))) {
                $paired[$i] = (int) ($memory[$i] >= self::HIGH || ($cpu[$i] ?? 0) >= self::HIGH || ($cpuWait[$i] ?? 0) >= 20);
            }
            if (isset($cpu[$i]) || isset($memory[$i]) || isset($cpuWait[$i])) {
                $samples[$i] = true;
            }
        }
        $observedAt = static fn (array $values) => $values ? ($state['samples'][max(array_keys($values))]['at'] ?? null) : null;
        $recent = static fn (?int $seen) => $current && $seen !== null && $seen <= $now && $seen >= $now - self::FRESH;
        $both = self::stats($paired, $slot, $recent($observedAt($paired)), 1);
        $metrics = [];
        foreach (['cpu' => $cpu, 'memory' => $memory, 'cpu_wait' => $cpuWait] as $key => $series) {
            $last = $observedAt($series);
            $stats = self::stats($series, $slot, $recent($last), $key === 'cpu_wait' ? 20 : self::HIGH);
            $latest = $current ? ($state['samples'][intdiv($at, self::INTERVAL)][$key] ?? null) : null;
            $metrics[$key] = $stats + ['latest_pct' => $latest !== null ? round($latest, 1) : null, 'last_observed_at' => $last];
        }
        $score = $both['heavy'] !== null ? $both['high_pct'] : null;
        if (!$host->instance_id || !$host->machine_id) {
            [$status, $reason] = ['unavailable', '当前位置尚无承载机。'];
        } elseif (!$online) {
            [$status, $reason] = ['offline', '承载机心跳过期或已停用，无法判断当前压力。'];
        } elseif ($at !== null && !$fresh) {
            [$status, $reason] = ['stale', '最近一次容器采样已过期。'];
        } elseif ($fresh && !($state['scope'] ?? false)) {
            [$status, $reason] = ['unavailable', '无法核实容器 cgroup v2 范围。'];
        } elseif ($score !== null) {
            $status = $score >= 75 ? 'heavy' : 'normal';
            $reason = $score >= 75 ? '长期偏重' : ($both['high_samples'] ? '部分时段压力偏高' : '未观察到高压力时段');
        } elseif ($metrics['memory']['heavy'] !== null || $metrics['cpu']['heavy'] !== null || $metrics['cpu_wait']['heavy'] !== null) {
            $status = 'partial';
            $reason = $metrics['memory']['heavy'] ? '已观测到内存长期偏重，综合评分证据不足。'
                : ($metrics['cpu']['heavy'] || $metrics['cpu_wait']['heavy'] ? '已观测到 CPU 长期偏重，综合评分证据不足。' : '部分指标已有足够样本，综合评分证据不足。');
        } elseif ($current && !$state['limit'] && !($state['quota'] && $state['period']) && ($state['wait'] ?? null) === null) {
            [$status, $reason] = ['unavailable', '没有可核实的资源上限或 CPU 等待指标。'];
        } else {
            [$status, $reason] = ['collecting', '24 小时采样覆盖不足。'];
        }
        return ['status' => $status, 'reason' => $reason, 'source' => 'cgroup_v2', 'window_hours' => 24,
            'last_sample_at' => !empty($state['scope']) ? $at : null, 'sample_count' => count($samples),
            'paired_samples' => count($paired), 'score' => $score, 'memory_limit_bytes' => $current ? ($state['limit'] ?? null) : null,
            'metrics' => $metrics];
    }
}
