<?php

namespace Plugin\ServerManager\Services;

use App\Models\Server;
use Illuminate\Support\Facades\{DB, Validator};

final class Certificates
{
    public static function read(string $id): array
    {
        $r = DB::table('server_manager_certificates')->where('id', $id)->first();
        if (!$r) {
            throw new Failure('证书配置不存在', 404);
        }
        return ['id' => $r->id] + Store::unpack($r->payload);
    }
    public static function all(): array
    {
        $counts = [];
        foreach (DB::table('server_manager_node_templates')->get() as $row) {
            foreach (Store::unpack($row->payload)['entries'] ?? [] as $e) {
                if (!empty($e['certificate_id'])) {
                    $counts[$e['certificate_id']] = ($counts[$e['certificate_id']] ?? 0) + 1;
                }
            }
        }
        return DB::table('server_manager_certificates')
          ->orderBy('updated_at')
          ->get()
          ->map(function ($r) use ($counts) {
              $c = Store::unpack($r->payload);
              unset(
                  $c['cert_content'],
                  $c['key_content'],
                  $c['fingerprint'],
                  $c['expires_at'],
                  $c['domains'],
                  $c['synced_digest'],
              );
              return $c + [
                'id' => $r->id,
                'template_count' => $counts[$r->id] ?? 0,
                'node_count' => DB::table('server_manager_certificate_nodes')
                  ->where('certificate_id', $r->id)
                  ->count(),
                'pending_notifications' => DB::table('server_manager_certificate_notifications')
                  ->where('certificate_id', $r->id)
                  ->count(),
              ];
          })
          ->all();
    }
    public static function save(array $input): array
    {
        $v = Validator::make($input, [
          'id' => 'nullable|string|size:32',
          'revision' => 'nullable|string|size:64',
          'name' => 'required|string|max:80',
          'sni' => 'required|string|max:253',
          'cert_path' => 'required|string|max:1000',
          'key_path' => 'required|string|max:1000',
          'confirm_affected' => 'sometimes|boolean',
        ])->validate();
        $result = Store::locked('certificates', function () use ($v) {
            $id = $v['id'] ?? bin2hex(random_bytes(16));
            $old = isset($v['id']) ? self::read($id) : null;
            if ($old && (!isset($v['revision']) || !hash_equals($old['revision'], $v['revision']))) {
                throw new Failure('证书配置已更新，请重新读取', 409);
            }
            $candidate = array_intersect_key($v, array_flip(['name', 'sni', 'cert_path', 'key_path']));
            $candidate = CertificateFiles::load($candidate);
            if ($old) {
                $changed =
                  !CertificateFiles::sameContents($candidate, $old) ||
                  $old['cert_path'] !== $candidate['cert_path'] ||
                  $old['key_path'] !== $candidate['key_path'];
                if ($changed && empty($v['confirm_affected'])) {
                    throw new Failure('来源或内容已变化；请确认将更新所有关联模板及节点', 409);
                }
                if ($changed) {
                    $result = self::synchronize($old, $candidate);
                } else {
                    unset($old['id']);
                    $old['name'] = $candidate['name'];
                    DB::table('server_manager_certificates')
                      ->where('id', $id)
                      ->update(['payload' => Store::pack($old), 'updated_at' => time()]);
                    $result = ['id' => $id, 'revision' => $old['revision']];
                }
            } else {
                if (DB::table('server_manager_certificates')->count() >= 100) {
                    throw new Failure('证书配置最多 100 条');
                }
                $candidate['last_refresh_at'] = time();
                $candidate['revision'] = bin2hex(random_bytes(32));
                $candidate['synced_digest'] = CertificateFiles::digest($candidate);
                DB::table('server_manager_certificates')->insert([
                  'id' => $id,
                  'payload' => Store::pack($candidate),
                  'updated_at' => time(),
                ]);
                self::event($id, '已保存证书配置');
                $result = ['id' => $id, 'revision' => $candidate['revision']];
            }
            return $result;
        });
        self::notifyPending();
        return $result;
    }
    public static function delete(string $id): void
    {
        Store::locked('certificates', function () use ($id) {
            self::read($id);
            self::pruneMissingNodes();
            foreach (self::all() as $c) {
                if ($c['id'] === $id && ($c['template_count'] || $c['node_count'])) {
                    throw new Failure('此证书仍被引用，请先解除模板和节点关联', 409);
                }
            }
            DB::table('server_manager_certificates')->where('id', $id)->delete();
            self::event($id, '证书配置已删除，源文件未修改');
        });
    }
    public static function attachEntry(array $e, bool $verifyFiles = false): array
    {
        if (empty($e['certificate_id'])) {
            return $e;
        }
        $cert = self::read($e['certificate_id']);
        if (($e['certificate_revision'] ?? '') !== $cert['revision']) {
            throw new Failure('所选证书已更新，请重新读取组合或重新选择证书', 409);
        }
        if ($verifyFiles && !CertificateFiles::sameContents(CertificateFiles::load($cert), $cert)) {
            throw new Failure('证书源文件已变化，请先刷新证书', 409);
        }
        $config = CertificateProtocols::inject($e['config'], $cert);
        $submitted = $e['config'];
        // Restore the source bytes when Laravel trimmed a submitted PEM.
        foreach (['cert_content', 'key_content'] as $field) {
            $value = $submitted['cert_config'][$field] ?? null;
            $original = $config['cert_config'][$field];
            if (is_string($value) && trim($value) === trim($original)) {
                $submitted['cert_config'][$field] = $original;
            }
        }
        if (isset($submitted['cert_config']['cert_content'], $submitted['cert_config']['key_content']) &&
          CertificateProtocols::fingerprint($submitted) !== CertificateProtocols::fingerprint($config)
        ) {
            throw new Failure('SNI 或证书内容被手动修改，请重新选择证书或解除关联', 409);
        }
        $e['config'] = $config;
        return $e;
    }
    public static function preview(string $id, array $config): array
    {
        $c = self::read($id);
        if (!CertificateFiles::sameContents(CertificateFiles::load($c), $c)) {
            throw new Failure('源文件已变化，请先刷新证书', 409);
        }
        return [
          'config' => NodeTemplates::redact(CertificateProtocols::inject($config, $c))[0],
          'certificate_id' => $id,
          'certificate_revision' => $c['revision'],
        ];
    }
    public static function bindCreated(Server $node, array $entry, ?object $host): void
    {
        if (empty($entry['certificate_id'])) {
            return;
        }
        DB::table('server_manager_certificate_nodes')->updateOrInsert(
            ['node_id' => $node->id],
            [
            'certificate_id' => $entry['certificate_id'],
            'revision' => $entry['certificate_revision'],
            'machine_id' => $node->machine_id,
            'host_id' => $host?->id,
            'instance_id' => $host?->instance_id,
            'managed_hash' => CertificateProtocols::fingerprint($node->attributesToArray()),
            'status' => 'panel_updated',
      ],
        );
    }
    public static function bindNode(int $nodeId, ?string $id, bool $confirm): void
    {
        Store::locked('certificates', function () use ($nodeId, $id, $confirm) {
            $node = Server::find($nodeId);
            if (!$node) {
                throw new Failure('节点不存在', 404);
            }
            if (!$confirm) {
                throw new Failure('请确认替换节点 SNI 和证书，或保留快照并解除关联', 409);
            }
            if (!$id) {
                DB::table('server_manager_certificate_nodes')->where('node_id', $nodeId)->delete();
                DB::table('server_manager_certificate_notifications')->where('node_id', $nodeId)->delete();
                return;
            }
            $c = self::read($id);
            if (!CertificateFiles::sameContents(CertificateFiles::load($c), $c)) {
                throw new Failure('请先刷新源文件变化', 409);
            }
            $host = $node->machine_id
              ? Hosts::table()->where('machine_id', $node->machine_id)->first()
              : null;
            CertificateProtocols::deployment(
                $node->attributesToArray(),
                $host ? json_decode($host->profile, true)['kernel'] ?? 'singbox' : 'unknown',
            );
            $config = CertificateProtocols::inject($node->attributesToArray(), $c);
            $node->protocol_settings = $config['protocol_settings'];
            $node->cert_config = $config['cert_config'];
            $node->save();
            self::bindCreated(
                $node,
                ['certificate_id' => $id, 'certificate_revision' => $c['revision']],
                $host,
            );
            self::enqueue($node->id, $id, $c['revision']);
            self::event($id, '管理员已关联节点 #' . $nodeId);
        });
        self::notifyPending();
    }
    public static function details(string $id): array
    {
        self::read($id);
        return [
          'nodes' => DB::table('server_manager_certificate_nodes')
            ->where('certificate_id', $id)
            ->get(['node_id', 'machine_id', 'revision', 'status'])
            ->toArray(),
          'events' => DB::table('server_manager_certificate_events')
            ->where('certificate_id', $id)
            ->orderByDesc('id')
            ->limit(80)
            ->get()
            ->toArray(),
        ];
    }
    public static function refresh(string $id, bool $notify = true): array
    {
        try {
            $result = Store::locked('certificates', function () use ($id) {
                $old = self::read($id);
                $candidate = CertificateFiles::load($old);
                if (
                    empty($old['sync_pending']) &&
                    CertificateFiles::digest($candidate) === ($old['synced_digest'] ?? null) &&
                    CertificateFiles::sameContents($candidate, $old)
                ) {
                    return [
                      'id' => $id,
                      'revision' => $old['revision'],
                      'source_changed' => false,
                      'updated_templates' => 0,
                      'updated_nodes' => 0,
                      'skipped_conflicts' => [],
                      'partial' => false,
                    ];
                }
                return self::synchronize($old, $candidate);
            });
        } catch (Failure $e) {
            self::event($id, $e->reason, 'error');
            throw $e;
        }
        if ($notify) {
            self::notifyPending();
        }
        $result['notification_status'] = DB::table('server_manager_certificate_notifications')
          ->where('certificate_id', $id)
          ->exists()
          ? 'pending'
          : 'sent';
        return $result;
    }
    public static function refreshAll(): array
    {
        $out = [
          'checked' => 0,
          'updated' => 0,
          'unchanged' => 0,
          'failed' => 0,
          'updated_nodes' => 0,
          'errors' => [],
        ];
        foreach (
            DB::table('server_manager_certificates')
              ->orderBy('id')
              ->get(['id']) as $row
        ) {
            $out['checked']++;
            try {
                $r = self::refresh($row->id, false);
                $out['updated_nodes'] += $r['updated_nodes'];
                if ($r['partial']) {
                    throw new Failure($r['error'] ?? '部分关联配置已被修改，请在插件中查看并重新关联', 409);
                }
                $out[
                  $r['source_changed'] || $r['updated_nodes'] || $r['updated_templates']
                    ? 'updated'
                    : 'unchanged'
                ]++;
            } catch (\Throwable $e) {
                $out['failed']++;
                $out['errors'][] = [
                  'id' => $row->id,
                  'error' => $e instanceof Failure ? $e->reason : '同步失败，请查看插件日志',
                ];
                if (!($e instanceof Failure)) {
                    self::event($row->id, '证书同步失败，请检查插件运行环境后重试', 'error');
                }
            }
        }
        self::notifyPending();
        return $out;
    }
    private static function synchronize(array $old, array $candidate): array
    {
        $id = $old['id'];
        $changed = !CertificateFiles::sameContents($old, $candidate);
        $candidate['revision'] = $changed ? bin2hex(random_bytes(32)) : $old['revision'];
        unset($candidate['id']);
        $candidate['last_refresh_at'] = time();
        $out = [
          'id' => $id,
          'revision' => $candidate['revision'],
          'source_changed' => $changed,
          'updated_templates' => 0,
          'updated_nodes' => 0,
          'skipped_conflicts' => [],
          'partial' => false,
        ];
        foreach (DB::table('server_manager_node_templates')->get() as $row) {
            $payload = Store::unpack($row->payload);
            $dirty = false;
            foreach ($payload['entries'] ?? [] as $i => $entry) {
                if (($entry['certificate_id'] ?? '') !== $id) {
                    continue;
                }
                try {
                    $path = CertificateProtocols::path($entry['config']);
                    $expected =
                      $entry['certificate_hash'] ??
                      CertificateProtocols::fingerprint(CertificateProtocols::inject($entry['config'], $old));
                    if (
                        !$path ||
                        !hash_equals($expected, CertificateProtocols::fingerprint($entry['config']))
                    ) {
                        throw new Failure('模板托管字段已改变', 409);
                    }
                    $new = CertificateProtocols::inject($entry['config'], $candidate);
                    if (($entry['certificate_revision'] ?? '') !== $candidate['revision']) {
                        $payload['entries'][$i]['config'] = $new;
                        $payload['entries'][$i]['certificate_revision'] = $candidate['revision'];
                        $payload['entries'][$i]['certificate_hash'] = CertificateProtocols::fingerprint($new);
                        $dirty = true;
                    } else {
                        $hash = CertificateProtocols::fingerprint($entry['config']);
                        if (($entry['certificate_hash'] ?? null) !== $hash) {
                            $payload['entries'][$i]['certificate_hash'] = $hash;
                            $dirty = true;
                        }
                    }
                } catch (Failure $e) {
                    $out['skipped_conflicts'][] = 'template:' . $row->id . ':' . $entry['id'];
                }
            }
            if ($dirty) {
                DB::table('server_manager_node_templates')
                  ->where('id', $row->id)
                  ->update(['payload' => Store::pack($payload), 'updated_at' => time()]);
                $out['updated_templates']++;
            }
        }
        self::pruneMissingNodes();
        foreach (
            DB::table('server_manager_certificate_nodes')->where('certificate_id', $id)->get() as $b
        ) {
            try {
                DB::transaction(function () use ($b, $candidate, $id, &$out) {
                    $node = Server::where('id', $b->node_id)->lockForUpdate()->first();
                    if (!$node) {
                        return;
                    }
                    $host = $b->host_id ? Hosts::table()->where('id', $b->host_id)->first() : null;
                    if (
                        (int) $node->machine_id !== (int) $b->machine_id ||
                        ($b->host_id && (!$host || $host->instance_id !== $b->instance_id)) ||
                        !hash_equals($b->managed_hash, CertificateProtocols::fingerprint($node->attributesToArray()))
                    ) {
                        throw new Failure('节点托管字段或实例已改变', 409);
                    }
                    if ($b->revision === $candidate['revision']) {
                        $hash = CertificateProtocols::fingerprint($node->attributesToArray());
                        if ($b->managed_hash !== $hash || $b->status === 'conflict') {
                            DB::table('server_manager_certificate_nodes')
                              ->where('node_id', $node->id)
                              ->update(['managed_hash' => $hash, 'status' => 'panel_updated']);
                        }
                        return;
                    }
                    CertificateProtocols::deployment(
                        $node->attributesToArray(),
                        $host ? json_decode($host->profile, true)['kernel'] ?? 'singbox' : 'unknown',
                    );
                    $c = CertificateProtocols::inject($node->attributesToArray(), $candidate);
                    // Native observers run after commit; persist a retry record before saving so notification failure remains recoverable.
                    $node->protocol_settings = $c['protocol_settings'];
                    $node->cert_config = $c['cert_config'];
                    if (!$node->save()) {
                        throw new Failure('节点保存失败', 409);
                    }
                    DB::table('server_manager_certificate_nodes')
                      ->where('node_id', $node->id)
                      ->update([
                        'revision' => $candidate['revision'],
                        'managed_hash' => CertificateProtocols::fingerprint($node->attributesToArray()),
                        'status' => 'panel_updated',
                      ]);
                    self::enqueue($node->id, $id, $candidate['revision']);
                    $out['updated_nodes']++;
                });
            } catch (\Throwable $e) {
                DB::table('server_manager_certificate_nodes')
                  ->where('node_id', $b->node_id)
                  ->update(['status' => 'conflict']);
                $out['skipped_conflicts'][] = 'node:' . $b->node_id;
            }
        }
        $out['partial'] = count($out['skipped_conflicts']) > 0;
        // Commit the new snapshot and its progress together under the certificate lock.
        // Keep retrying partial work, including SNI-only changes with the same PEM digest.
        $candidate['sync_pending'] = $out['partial'];
        $candidate['synced_digest'] = $out['partial']
            ? $old['synced_digest'] ?? null
            : CertificateFiles::digest($candidate);
        DB::table('server_manager_certificates')
          ->where('id', $id)
          ->update(['payload' => Store::pack($candidate), 'updated_at' => time()]);
        self::event(
            $id,
            '刷新结果：组合 ' .
            $out['updated_templates'] .
            '，节点 ' .
            $out['updated_nodes'] .
            '，冲突 ' .
            count($out['skipped_conflicts']) .
            '；节点实际加载需另行确认',
            $out['partial'] ? 'warn' : 'info',
        );
        return $out;
    }
    private static function enqueue(int $node, string $id, string $revision): void
    {
        DB::table('server_manager_certificate_notifications')->updateOrInsert(
            ['node_id' => $node],
            ['certificate_id' => $id, 'revision' => $revision, 'attempts' => 0, 'next_attempt_at' => 0],
        );
    }
    public static function notifyPending(): void
    {
        // Runs separately from SSH/heartbeat decisions. Never scans source files.
        foreach (
            DB::table('server_manager_certificate_notifications')
              ->where('next_attempt_at', '<=', time())
              ->limit(50)
              ->get() as $r
        ) {
            try {
                if (Server::find($r->node_id)) {
                    \App\Services\NodeSyncService::notifyConfigUpdated($r->node_id);
                }
                DB::table('server_manager_certificate_notifications')
                  ->where('node_id', $r->node_id)
                  ->where('revision', $r->revision)
                  ->delete();
            } catch (\Throwable $e) {
                DB::table('server_manager_certificate_notifications')
                  ->where('node_id', $r->node_id)
                  ->where('revision', $r->revision)
                  ->update([
                    'attempts' => $r->attempts + 1,
                    'next_attempt_at' => time() + min(3600, 60 * 2 ** min(6, $r->attempts)),
                  ]);
                self::event(
                    $r->certificate_id,
                    '节点 #' . $r->node_id . ' 配置通知失败，后台将重试',
                    'warn',
                );
            }
        }
    }
    private static function pruneMissingNodes(): void
    {
        $ids = DB::table('server_manager_certificate_nodes')
          ->whereNotIn('node_id', Server::query()->select('id'))
          ->pluck('node_id');
        DB::table('server_manager_certificate_nodes')->whereIn('node_id', $ids)->delete();
        DB::table('server_manager_certificate_notifications')->whereIn('node_id', $ids)->delete();
    }
    public static function event(string $id, string $message, string $level = 'info'): void
    {
        DB::table('server_manager_certificate_events')->insert([
          'certificate_id' => $id,
          'level' => $level,
          'message' => $message,
          'created_at' => time(),
        ]);
        $cutoff = DB::table('server_manager_certificate_events')
          ->where('certificate_id', $id)
          ->orderByDesc('id')
          ->skip(199)
          ->value('id');
        if ($cutoff) {
            DB::table('server_manager_certificate_events')
              ->where('certificate_id', $id)
              ->where('id', '<', $cutoff)
              ->delete();
        }
    }
}
