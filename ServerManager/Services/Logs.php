<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\DB;

final class Logs
{
    public static function redact(string $text, array $secrets = []): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '') {
                $text = str_replace($secret, '[REDACTED]', $text);
            }
        }
        $text = preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $text);
        $text = preg_replace(
            '~(?:https?|ss|vmess|vless|trojan|hysteria2?)://[^\s<>"\x27]+~i',
            '[URL REDACTED]',
            $text,
        );
        $text = preg_replace(
            '/(authorization\s*[:=]\s*)(?:bearer\s+)?[^\r\n]+/i',
            '$1[REDACTED]',
            $text,
        );
        $text = preg_replace(
            '/((?:password|passwd|token|secret|uuid|api[_-]?key|private[_-]?key|decryption)\s*["\x27]?\s*[:=]\s*)["\x27]?[^\s,"\x27}]+/i',
            '$1[REDACTED]',
            $text,
        );
        $text = preg_replace(
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
            '[UUID REDACTED]',
            $text,
        );
        $text = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[IP REDACTED]', $text);
        $text = preg_replace(
            '/(?<![\w:])(?:[0-9a-f]{0,4}:){2,}[0-9a-f:]{0,39}(?!\w)/i',
            '[IP REDACTED]',
            $text,
        );
        $text = preg_replace(
            '/-----BEGIN ([A-Z ]*(?:KEY|KEYS|CERTIFICATE))-----.*?-----END \1-----/s',
            '[PEM REDACTED]',
            $text,
        );
        return mb_substr($text, 0, 12000);
    }
    public static function write(
        string $host,
        string $instance,
        string $message,
        string $level = 'info',
        string $source = 'plugin',
        array $secrets = [],
        ?int $time = null,
    ): void {
        DB::table('server_manager_logs')->insert([
          'host_id' => $host,
          'instance_id' => $instance,
          'source' => $source,
          'level' => $level,
          'payload' => Store::pack(['message' => self::redact($message, $secrets)]),
          'created_at' => $time ?? time(),
        ]);
        $cut = DB::table('server_manager_logs')
          ->where('instance_id', $instance)
          ->orderByDesc('id')
          ->skip(399)
          ->value('id');
        if ($cut) {
            DB::table('server_manager_logs')
              ->where('instance_id', $instance)
              ->where('id', '<', $cut)
              ->delete();
        }
        DB::table('server_manager_logs')
          ->where('created_at', '<', time() - 14 * 86400)
          ->delete();
    }
    public static function prune(): void
    {
        DB::table('server_manager_logs')
          ->where('created_at', '<', time() - 14 * 86400)
          ->delete();
        DB::table('server_manager_instances')
          ->where('ended_at', '<', time() - 14 * 86400)
          ->whereNotNull('snapshot')
          ->update(['snapshot' => null]);
    }
    public static function query(array $filters): array
    {
        $q = DB::table('server_manager_logs');
        foreach (['instance_id', 'source', 'level'] as $key) {
            if (!empty($filters[$key])) {
                $q->where($key, $filters[$key]);
            }
        }
        if (!empty($filters['since'])) {
            $q->where('created_at', '>=', (int) $filters['since']);
        }
        if (!empty($filters['until'])) {
            $q->where('created_at', '<=', (int) $filters['until']);
        }
        if (!empty($filters['before'])) {
            $q->where('id', '<', (int) $filters['before']);
        }
        $rows = $q
          ->orderByDesc('id')
          ->limit(100)
          ->get()
          ->map(function ($r) {
              return [
                'id' => $r->id,
                'host_id' => $r->host_id,
                'instance_id' => $r->instance_id,
                'source' => $r->source,
                'level' => $r->level,
                'created_at' => $r->created_at,
                'message' => self::redact(Store::unpack($r->payload)['message']),
              ];
          })
          ->all();
        return ['logs' => $rows, 'next_before' => count($rows) === 100 ? end($rows)['id'] : null];
    }
    public static function safeMetrics(array $metrics): array
    {
        $result = [];
        foreach (['binary', 'running', 'restarted', 'arch', 'binary_version', 'binary_sha256', 'pending_upgrade', 'exists', 'pid', 'uptime', 'rss', 'memory', 'swap', 'rolled_back'] as $field) {
            $value = $metrics[$field] ?? null;
            if (is_int($value) || is_bool($value) || (is_string($value) && preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $value))) {
                $result[$field] = $value;
            }
        }
        return $result;
    }

    public static function export(object $instance): array
    {
        if ($instance->debug_until <= time()) {
            throw new Failure('请先为此实例开启 Debug，再导出诊断包', 409);
        }
        $r = Hosts::table()->where('instance_id', $instance->id)->first();
        $snapshot = array_intersect_key(Store::unpack($instance->snapshot), array_flip(['metrics', 'last_seen_at', 'installed_version', 'public_check', 'load_history', 'load_status']));
        if (isset($snapshot['metrics'])) {
            $snapshot['metrics'] = self::safeMetrics((array) $snapshot['metrics']);
        }
        return [
          'version' => Settings::version(),
          'built_for' => Settings::BASELINE,
          'commit' => Settings::COMMIT,
          'exported_at' => time(),
          'host_id' => $instance->host_id,
          'instance_id' => $instance->id,
          'created_at' => $instance->created_at,
          'ended_at' => $instance->ended_at,
          'state' => $r
            ? [
              'status' => $r->status,
              'message' => $r->message,
              'profile' => json_decode($r->profile, true),
              'metrics' => self::safeMetrics(json_decode($r->metrics ?? '{}', true) ?: []),
              'checked_at' => $r->checked_at,
              'last_remote_at' => $r->last_remote_at,
            ]
            : null,
          'archived_snapshot' => $snapshot,
          'logs' => DB::table('server_manager_logs')
            ->where('instance_id', $instance->id)
            ->orderByDesc('id')
            ->limit(400)
            ->get()
            ->map(
                fn ($l) => [
                'source' => $l->source,
                'level' => $l->level,
                'created_at' => $l->created_at,
                'message' => Store::unpack($l->payload)['message'],
          ],
            )
            ->all(),
          'notice' =>
            '日志为限量采集快照；不可达时无法读取新日志。已脱敏已知凭据及常见敏感格式，分享前仍请检查业务内容。',
        ];
    }
}
