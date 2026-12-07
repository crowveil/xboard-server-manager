<?php

namespace Plugin\ServerManager\Services;

use App\Models\{Server, ServerMachine};
use App\Http\Requests\Admin\ServerSave;
use Illuminate\Support\Facades\{DB, Validator, Schema};

final class NodeTemplates
{
    private static function decode(object $r): array
    {
        $data = Store::unpack($r->payload);
        return [
          'id' => $r->id,
          'name' => $r->name,
          'revision' => hash('sha256', $r->payload),
          'updated_at' => $r->updated_at,
        ] + $data;
    }
    public static function all(): array
    {
        return DB::table('server_manager_node_templates')
          ->orderBy('created_at')
          ->get()
          ->map(function ($r) {
              $t = self::decode($r);
              // State and previews contain only names and ports, never configuration secrets.
              return [
                'id' => $t['id'],
                'name' => $t['name'],
                'revision' => $t['revision'],
                'updated_at' => $t['updated_at'],
                'entries' => array_map(
                    fn ($e) => [
                    'id' => $e['id'],
                    'label' => $e['label'],
                    'type' => $e['config']['type'],
                    'name' => $e['config']['name'],
                    'port' => $e['config']['port'],
                    'server_port' => $e['config']['server_port'],
            ],
                    $t['entries'],
                ),
              ];
          })
          ->all();
    }
    public static function sources(string $query = '', int $page = 1, bool $machines = false): array
    {
        $q = $machines
          ? ServerMachine::query()->select(['id', 'name'])
          : Server::query()->select(['id', 'name', 'type', 'machine_id']);
        if ($query !== '') {
            $q->where('name', 'like', '%' . $query . '%');
        }
        return [
          'nodes' => $q
            ->orderByDesc('id')
            ->skip((max(1, $page) - 1) * 50)
            ->limit(50)
            ->get()
            ->toArray(),
          'total' => ($machines ? ServerMachine::query() : Server::query())
            ->when($query !== '', fn ($q) => $q->where('name', 'like', '%' . $query . '%'))
            ->count(),
        ];
    }
    public static function read(string $id): array
    {
        $r = DB::table('server_manager_node_templates')->where('id', $id)->first();
        if (!$r) {
            throw new Failure('节点组合不存在', 404);
        }
        return self::decode($r);
    }

    private static function fields(array $v): array
    {
        $v = CertificateProtocols::normalize($v);
        if (!is_string($v['type'] ?? null) || !in_array($v['type'], Server::VALID_TYPES, true)) {
            throw new Failure('请从已有节点读取有效协议配置');
        }
        $request = ServerSave::create('/', 'POST', $v);
        $keys = array_filter(array_keys($request->rules()), fn ($k) => !str_contains($k, '.'));
        $keys = array_intersect($keys, Schema::getColumnListing((new Server())->getTable()));
        $v = array_intersect_key($v, array_flip($keys));
        // Never inherit a native identity, parent relation, machine binding or custom API key.
        unset($v['code'], $v['parent_id'], $v['machine_id'], $v['group_ids']);
        return $v;
    }
    public static function source(int $id): array
    {
        $node = Server::find($id);
        if (!$node) {
            throw new Failure('源节点不存在', 404);
        }
        $v = self::fields($node->attributesToArray());
        $echName = NodeSecrets::echName($v);
        $v['name'] = '{{server_name}} · {{node_name}}';
        $v['host'] = '{{server_address}}';
        $binding = DB::table('server_manager_certificate_nodes')->where('node_id', $id)->first();
        $linked = [];
        if ($binding && hash_equals($binding->managed_hash, CertificateProtocols::fingerprint($v))) {
            $linked = [
              'certificate_id' => $binding->certificate_id,
              'certificate_revision' => $binding->revision,
            ];
        }
        return $linked + [
          'id' => bin2hex(random_bytes(16)),
          'label' => mb_substr($node->name, 0, 80),
          'config' => NodeSecrets::clear($v),
          'ech_public_name' => $echName,
        ];
    }
    public static function import(array $input): array
    {
        if (isset($input['ids']) && isset($input['machine_id'])) {
            throw new Failure('请选择按节点或按服务器导入，不能同时指定');
        }
        $v = Validator::make($input, [
          'ids' => 'required_without:machine_id|array|min:1|max:30',
          'ids.*' => 'required|integer|min:1|distinct',
          'machine_id' => 'required_without:ids|integer|min:1',
        ])->validate();
        if (isset($v['machine_id'])) {
            if (!ServerMachine::find($v['machine_id'])) {
                throw new Failure('源服务器不存在', 404);
            }
            $ids = Server::where('machine_id', $v['machine_id'])
              ->orderBy('id')
              ->limit(31)
              ->pluck('id')
              ->all();
            if (!$ids) {
                throw new Failure('此服务器没有关联节点');
            }
            if (count($ids) > 30) {
                throw new Failure('此服务器超过 30 个节点，请改为按节点选择');
            }
        } else {
            $ids = $v['ids'];
        }
        return ['entries' => array_map(fn ($id) => self::publicEntry(self::source($id)), $ids)];
    }
    public static function save(array $input): array
    {
        return Store::locked('certificates', fn () => self::saveLocked($input));
    }
    private static function saveLocked(array $input): array
    {
        $v = Validator::make($input, [
          'id' => 'nullable|string|size:32',
          'revision' => 'nullable|string|size:64',
          'name' => 'required|string|max:80',
          'entries' => 'required|array|min:1|max:30',
          'entries.*.id' => ['sometimes', 'required', 'regex:/^[a-f0-9]{32}$/D', 'distinct'],
          'entries.*.label' => 'required|string|max:80',
          'entries.*.config' => 'required|array',
          'entries.*.certificate_id' => 'nullable|string|size:32',
          'entries.*.certificate_revision' => 'nullable|string|size:64',
          'entries.*.ech_public_name' => 'nullable|string|max:253',
        ])->validate();
        if (strlen(json_encode($v['entries'])) > 524288) {
            throw new Failure('组合配置不能超过 512 KiB');
        }
        $saved = isset($v['id']) ? self::read($v['id']) : null;
        if ($saved && ($v['revision'] ?? null) !== $saved['revision']) {
            throw new Failure('组合已更新，请重新读取后再保存', 409, 'STALE_REVISION');
        }
        $originals = array_column($saved['entries'] ?? [], 'config', 'id');
        $entries = [];
        foreach ($v['entries'] as $e) {
            $e['id'] ??= bin2hex(random_bytes(16));
            if (isset($originals[$e['id']])) {
                $old = $originals[$e['id']];
                $e['config'] = self::restoreProtected($e['config'], $old, self::redact($old)[0]);
            }
            if (strlen(json_encode($e['config'])) > 131072) {
                throw new Failure('单个节点配置不能超过 128 KiB');
            }
            $e = Certificates::attachEntry($e);
            $c = self::fields($e['config']);
            self::validateConfig(self::render($c, '模板校验', $v['name'], $e['label'], 'example.test'));
            NodeSecrets::validate($c, $e['ech_public_name'] ?? '');
            $entries[] = [
              'certificate_id' => $e['certificate_id'] ?? null,
              'certificate_revision' => $e['certificate_revision'] ?? null,
              'certificate_hash' => !empty($e['certificate_id'])
                ? CertificateProtocols::fingerprint($c)
                : null,
              'id' => $e['id'],
              'label' => $e['label'],
              'config' => $c,
              'ech_public_name' => $e['ech_public_name'] ?? '',
            ];
        }
        return Store::locked('node_templates', function () use ($v, $entries) {
            $id = $v['id'] ?? bin2hex(random_bytes(16));
            $old = DB::table('server_manager_node_templates')->where('id', $id)->first();
            if (!empty($v['id']) && !$old) {
                throw new Failure('组合不存在', 404);
            }
            if (
                $old &&
                !empty($v['revision']) &&
                !hash_equals(hash('sha256', $old->payload), $v['revision'])
            ) {
                throw new Failure('组合已被其他页面修改，请重新读取后再保存', 409, 'STALE_REVISION');
            }
            if (!$old && DB::table('server_manager_node_templates')->count() >= 100) {
                throw new Failure('节点组合最多 100 个');
            }
            $payload = Store::pack(['schema' => 2, 'entries' => $entries]);
            DB::table('server_manager_node_templates')->updateOrInsert(
                ['id' => $id],
                [
                'name' => $v['name'],
                'type' => 'bundle',
                'payload' => $payload,
                'created_at' => $old?->created_at ?? time(),
                'updated_at' => time(),
        ],
            );
            return ['id' => $id, 'revision' => hash('sha256', $payload), 'templates' => self::all()];
        });
    }
    public static function delete(string $id): void
    {
        DB::table('server_manager_node_templates')->where('id', $id)->delete();
        // Deleting or editing a bundle never deletes its deployed native nodes/bindings.
    }
    private static function render(
        array $c,
        string $server,
        string $template,
        string $node,
        string $address,
    ): array {
        foreach (['name', 'host'] as $key) {
            if (!is_string($c[$key] ?? null)) {
                throw new Failure('配置需要 name 和 host 字符串');
            }
            $c[$key] = strtr($c[$key], [
              '{{server_name}}' => $server,
              '{{template_name}}' => $template,
              '{{node_name}}' => $node,
              '{{server_address}}' => $address,
            ]);
            if (str_contains($c[$key], '{{')) {
                throw new Failure(
                    '仅 name / host 支持 server_name、template_name、node_name、server_address 变量',
                );
            }
        }
        return $c;
    }
    private static function validateConfig(array $c): array
    {
        $request = ServerSave::create('/', 'POST', $c);
        $v = Validator::make($c + ['group_ids' => []], array_diff_key($request->rules(), array_flip(['group_ids', 'group_ids.*'])), [], $request->attributes())->validate();
        Validator::make($v, [
          'name' => 'required|string|max:200',
          'host' => 'required|string|max:253',
          'server_port' => 'required|integer|min:1|max:65535',
          'port' => ['required', 'regex:/^[0-9]{1,5}(?:-[0-9]{1,5})?$/D'],
        ])->validate();
        $ports = explode('-', (string) $v['port']);
        if ((int) $ports[0] < 1 || (int) end($ports) > 65535 || (int) $ports[0] > (int) end($ports)) {
            throw new Failure('节点公网端口或端口范围无效');
        }
        if (
            !filter_var($v['host'], FILTER_VALIDATE_IP) &&
            !preg_match(
                '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD',
                $v['host'],
            )
        ) {
            throw new Failure('节点公网地址应为 IP 或域名');
        }
        return $v;
    }

    public static function deployment(array $plans, array $profile, array $existing = [], bool $checkKernel = false): array
    {
        $requirements = [];
        $seen = [];
        $count = 0;
        foreach ($plans as $plan) {
            $template = self::read($plan['template_id']);
            if ($plan['revision'] !== $template['revision']) {
                throw new Failure('组合已更新，请重新选择模板', 409, 'TEMPLATE_CHANGED');
            }
            if (isset($seen[$template['id']])) {
                throw new Failure('节点组合不能重复选择');
            }
            $seen[$template['id']] = true;
            $entries = array_column($template['entries'], null, 'id');
            foreach ($plan['entries'] as $entry) {
                $id = $entry['entry_id'];
                if (++$count > 30 || !isset($entries[$id]) || isset($seen[$id])) {
                    throw new Failure('组合条目无效、重复或超过 30 个');
                }
                $seen[$id] = true;
                if (in_array($template['id'].':'.$id, $existing, true)) {
                    continue;
                }
                $config = Certificates::attachEntry($entries[$id], true)['config'];
                if ($checkKernel && ($config['enabled'] ?? true)) {
                    Profiles::checkNode($config, $profile['kernel']);
                }
                if (!empty($entries[$id]['certificate_id'])) {
                    CertificateProtocols::deployment($config, $profile['kernel']);
                }
                $config = self::render($config, '模板校验', $template['name'], $entries[$id]['label'], 'example.test');
                $config = self::validateConfig(array_replace($config, array_filter(array_intersect_key($entry, array_flip(['name', 'port', 'server_port'])), fn ($v) => $v !== null)));
                $requirements[] = ['key' => 'entry:'.$id, 'guest_port' => (int) $config['server_port'], 'preferred_port' => (string) $config['port'], 'transports' => Locations::transports($config['type'], (array) ($config['protocol_settings'] ?? []))];
            }
        }
        return $requirements;
    }

    public static function redact(array $config, string $path = ''): array
    {
        $protected = [];
        foreach ($config as $key => $value) {
            $name = ltrim($path.'.'.$key, '.');
            if (is_string($value) && $value !== '' && (preg_match('/(?:password|private.?key|secret|token|key_content|cert_content|decryption|short_id)$/i', (string) $key)
              || preg_match('/-----BEGIN [A-Z0-9 ]+-----/', $value) || in_array($name, ['protocol_settings.encryption.encryption', 'protocol_settings.tls.ech.config', 'protocol_settings.tls_settings.ech.config'], true))) {
                unset($config[$key]);
                $protected[] = $name;
            } elseif (is_array($value)) {
                [$config[$key], $children] = self::redact($value, $name);
                array_push($protected, ...$children);
            }
        }
        return [$config, $protected];
    }

    public static function publicEntry(array $entry): array
    {
        [$entry['config'], $entry['protected_fields']] = self::redact($entry['config']);
        unset($entry['certificate_hash']);
        return $entry;
    }

    public static function detail(string $id): array
    {
        $template = self::read($id);
        $template['entries'] = array_map(self::publicEntry(...), $template['entries']);
        unset($template['schema']);
        return $template;
    }

    private static function restoreProtected(array $input, array $saved, array $redacted): array
    {
        foreach ($saved as $key => $value) {
            if (!array_key_exists($key, $redacted) && !array_key_exists($key, $input)) {
                $input[$key] = $value;
            } elseif (is_array($value) && is_array($redacted[$key] ?? null)) {
                $input[$key] = self::restoreProtected(is_array($input[$key] ?? null) ? $input[$key] : [], $value, $redacted[$key]);
            }
        }
        return $input;
    }

    public static function materialize(array $entry): array
    {
        return NodeSecrets::materialize(Certificates::attachEntry($entry, true));
    }
    private static function selection(array $plan): array
    {
        $template = self::read($plan['template_id']);
        if (!empty($plan['revision']) && !hash_equals($template['revision'], $plan['revision'])) {
            throw new Failure('组合已更新，请重新加载节点预览再提交', 409, 'TEMPLATE_CHANGED');
        }
        $entries = array_column($template['entries'], null, 'id');
        $selected = $plan['entries'];
        $ids = array_column($selected, 'entry_id');
        if (count($ids) !== count($selected) || count(array_unique($ids)) !== count($ids) || array_diff($ids, array_keys($entries))) {
            throw new Failure('所选条目无效或重复，请重新加载预览', 409, 'TEMPLATE_CHANGED');
        }
        return [$template, $entries, $selected];
    }

    public static function previewNames(string $locationName, ?string $locationId, array $plans): array
    {
        $host = $locationId ? Locations::row($locationId) : null;
        $prefix = trim($locationName);
        if ($prefix === '') {
            $prefix = $host->name ?? '';
        }
        if ($prefix === '' || mb_strlen($prefix) > 120 || count($plans) > 30 ||
            count(array_unique(array_column($plans, 'template_id'))) !== count($plans)) {
            throw new Failure('请填写有效的位置名称并检查所选组合');
        }
        $names = new NodeNames($prefix, $host);
        $result = [];
        $seenEntries = [];
        $conflicts = [];
        foreach ($plans as $plan) {
            [$template, , $selected] = self::selection($plan);
            if (count($result) + count($selected) > 30) {
                throw new Failure('每次最多选择 30 个节点');
            }
            foreach ($selected as $item) {
                if (isset($seenEntries[$item['entry_id']])) {
                    $conflicts[] = '所选组合包含相同的条目编号，无法区分端口映射。';
                }
                $seenEntries[$item['entry_id']] = true;
                $result[] = ['template_id' => $template['id'], 'entry_id' => $item['entry_id'],
                    'name' => $names->deploymentName($template['id'], $item['entry_id'])];
            }
        }
        return ['entries' => $result, 'conflicts' => array_values(array_unique([...$conflicts, ...$names->conflicts()]))];
    }

    public static function applyLocked(string $hostId, array $plans, ?string $lease, array $inactiveNodeIds = [], ?array $targetProfile = null): array
    {
        Validator::make(
            ['plans' => $plans],
            [
            'plans' => 'array|max:30',
            'plans.*.template_id' => 'required|string|size:32|distinct',
            'plans.*.revision' => 'nullable|string|size:64',
            'plans.*.host' => 'nullable|string|max:253',
            'plans.*.entries' => 'sometimes|array|min:1|max:30',
            'plans.*.entries.*.entry_id' => ['required', 'regex:/^[a-f0-9]{32}$/D'],
            'plans.*.entries.*.name' => 'nullable|string|max:200',
            'plans.*.entries.*.host' => 'nullable|string|max:253',
            'plans.*.entries.*.port' => ['nullable', 'regex:/^[0-9]{1,5}(?:-[0-9]{1,5})?$/D'],
            'plans.*.entries.*.server_port' => 'nullable|integer|min:1|max:65535',
            'plans.*.name' => 'nullable|string|max:200',
            'plans.*.port' => ['nullable', 'regex:/^[0-9]{1,5}(?:-[0-9]{1,5})?$/D'],
            'plans.*.server_port' => 'nullable|integer|min:1|max:65535',
      ],
        )->validate();
        if (!$plans) {
            return [];
        }
        return DB::transaction(function () use ($hostId, $plans, $lease, $inactiveNodeIds, $targetProfile) {
            $host = Hosts::table()->where('id', $hostId)->lockForUpdate()->first();
            if (!$host) {
                throw new Failure('服务器不存在', 404);
            }
            if ($host->lease_until > time() && $host->lease !== $lease) {
                throw new Failure('服务器正在执行任务，请稍后创建节点', 409);
            }
            $machine = ServerMachine::where('id', $host->machine_id)->lockForUpdate()->first();
            if (!$machine) {
                throw new Failure('原生服务器记录不存在', 409);
            }
            $names = new NodeNames($host->name, $host, true);
            $names->assertValid();
            $inactive = DB::table('server_manager_node_bindings')->where('host_id', $hostId)
                ->whereIn('node_id', $inactiveNodeIds)->pluck('node_id')->all();
            $result = [];
            foreach ($plans as $plan) {
                $address = trim($plan['host'] ?? '') ?: Store::unpack($host->connection)['host'];
                [$template, $entries, $selected] = self::selection($plan);
                if (count($result) + count($selected) > 30) {
                    throw new Failure('每次最多创建 30 个节点');
                }
                foreach ($selected as $overrides) {
                    $entry = $entries[$overrides['entry_id']];
                    $name = $names->deploymentName($template['id'], $entry['id']);
                    $names->assertValid();
                    $binding = DB::table('server_manager_node_bindings')
                      ->where('host_id', $hostId)
                      ->where('template_id', $template['id'])
                      ->where('entry_id', $entry['id'])
                      ->first();
                    if ($binding) {
                        $node = Server::find($binding->node_id);
                        if ($node) {
                            if ((int) $node->machine_id !== (int) $machine->id) {
                                throw new Failure(
                                    '已创建节点的绑定在原面板中改变，请在原面板确认；不会自动抢占绑定。',
                                    409,
                                );
                            }
                            $result[] = ['id' => $node->id, 'entry_id' => $entry['id'], 'created' => false];
                            continue;
                        }
                        DB::table('server_manager_node_bindings')->where('id', $binding->id)->delete();
                    }
                    $nodeAddress = trim($overrides['host'] ?? '') ?: $address;
                    $c = self::render(
                        self::materialize($entry),
                        $host->name,
                        $template['name'],
                        $entry['label'],
                        $nodeAddress,
                    );
                    $c['host'] = $nodeAddress;
                    $c['name'] = $name;
                    foreach (['host', 'port', 'server_port'] as $key) {
                        if (isset($overrides[$key]) && $overrides[$key] !== '') {
                            $c[$key] = $overrides[$key];
                        }
                    }
                    if (!empty($entry['certificate_id'])) {
                        CertificateProtocols::deployment(
                            $c,
                            $targetProfile['kernel'] ?? json_decode($host->profile, true)['kernel'] ?? 'singbox',
                        );
                    }
                    $c['machine_id'] = $machine->id;
                    $c['parent_id'] = null;
                    $c['code'] = null;
                    $c = self::validateConfig($c);
                    if (
                        Server::where('machine_id', $machine->id)
                          ->where('server_port', (int) $c['server_port'])
                          ->when($inactive, fn ($q) => $q->where(fn ($port) =>
                              $port->whereNotIn('id', $inactive)->orWhere('enabled', true)->orWhereNull('enabled')
                                ->orWhere('show', true)->orWhereNull('show')))
                          ->exists()
                    ) {
                        throw new Failure(
                            '此服务器的监听端口 ' . $c['server_port'] . ' 已被节点使用，请指定其他监听端口。',
                            409,
                        );
                    }
                    $c['group_ids'] = Settings::groupIds();
                    $node = Server::create($c);
                    $names->remember($template['id'], $entry['id'], $node->id);
                    Certificates::bindCreated($node, $entry, $host); // Native casts, per-user authentication and observers remain authoritative.
                    DB::table('server_manager_node_bindings')->insert([
                      'host_id' => $hostId,
                      'template_id' => $template['id'],
                      'template_name' => $template['name'],
                      'entry_id' => $entry['id'],
                      'entry_name' => $entry['label'],
                      'node_id' => $node->id,
                      'created_at' => time(),
                    ]);
                    $result[] = ['id' => $node->id, 'entry_id' => $entry['id'], 'created' => true];
                }
            }
            $names->save();
            Store::event($hostId, '已处理 ' . count($result) . ' 个组合条目；已有绑定保持不变。');
            return $result;
        }, 3);
    }
    public static function bindings(string $hostId): array
    {
        return DB::table('server_manager_node_bindings')
          ->where('host_id', $hostId)
          ->get(['template_id', 'template_name', 'entry_id', 'entry_name', 'node_id'])
          ->map(fn ($r) => (array) $r)
          ->all();
    }
}
