<?php

namespace Plugin\ServerManager\Services;

use App\Models\{Server, ServerMachine};
use Illuminate\Support\Facades\DB;

final class Locations
{
    public static function row(string $id, bool $lock = false): object
    {
        $q = Hosts::table()->where('id', $id)->whereNotIn('desired', ['deleted', 'deleting']);
        return ($lock ? $q->lockForUpdate() : $q)->first() ?? throw new Failure('节点位置不存在', 404, 'NOT_FOUND');
    }

    public static function available(object $row, ?int $revision = null, ?string $lease = null): void
    {
        if ($revision !== null && (int) $row->revision !== $revision) {
            throw new Failure('节点位置已更新，请刷新', 409, 'STALE_REVISION');
        }
        if ($row->lease_until > time() && $row->lease !== $lease) {
            throw new Failure('节点位置正在执行任务', 409, 'LOCATION_BUSY');
        }
        if ($lease !== null && ($row->lease !== $lease || $row->lease_until <= time())) {
            throw new Failure('任务租约已失效', 409, 'LOCATION_BUSY');
        }
    }

    public static function patch(string $id, int $revision, array $input): array
    {
        return DB::transaction(function () use ($id, $revision, $input) {
            $row = self::row($id, true);
            self::available($row, $revision);
            CarrierOperations::assertIdle($row);
            $updates = array_intersect_key($input, array_flip(['name', 'desired']));
            Hosts::table()->where('id', $id)->update($updates + ['revision' => $revision + 1, 'updated_at' => time()]);
            return self::present(self::row($id));
        });
    }

    public static function list(array $filters): array
    {
        $base = Hosts::table()->whereNotIn('desired', ['deleted', 'deleting']);
        $q = clone $base;
        if (!empty($filters['q'])) {
            $q->where('name', 'like', '%'.$filters['q'].'%');
        }
        $stats = [
            'locations' => (clone $base)->count(),
            'online_locations' => (clone $base)->join('v2_server_machine', 'v2_server_machine.id', '=', 'server_manager_hosts.machine_id')
                ->where('v2_server_machine.is_active', true)->where('v2_server_machine.last_seen_at', '>=', time() - Worker::grace())->count(),
            'active_carriers' => Instances::table()->where('lifecycle', 'active')->count(),
            'abnormal_carriers' => Instances::table()->where('lifecycle', '!=', 'archived')->whereIn('ip_status', ['failed', 'conflict'])->count(),
        ];
        LocationOrder::apply($q);
        return self::page($q, $filters, function ($row) {
            $carrier = $row->instance_id
                ? Instances::table()->where('host_id', $row->id)->where('id', $row->instance_id)->first(['name', 'source'])
                : null;
            return self::present($row) + [
                'active_carrier_name' => $carrier?->name,
                'active_carrier_source' => $carrier?->source,
                'operation_state' => self::latestOperation($row->id)?->state,
            ];
        }) + ['stats' => $stats];
    }

    public static function page($q, array $filters, callable $present): array
    {
        $page = max(1, min(1000000, (int) ($filters['page'] ?? 1)));
        return ['total' => (clone $q)->count(), 'page' => $page, 'per_page' => 20,
            'items' => $q->orderByDesc('created_at')->orderBy('id')->forPage($page, 20)->get()->map($present)->all()];
    }

    public static function get(string $id): array
    {
        $row = self::row($id);
        $operation = self::latestOperation($id);
        $bindings = array_column(NodeTemplates::bindings($id), null, 'node_id');
        $suspended = Store::read('template-suspended:'.$id);
        return [
            'location' => self::present($row) + ['profile' => json_decode($row->profile, true), 'runtime_template' => Profiles::current($row)],
            'load_assessment' => ContainerLoad::summary($row),
            'nodes' => self::nodeQuery($row)->orderBy('id')->get()->map(fn (Server $n) => self::node($n) + [
                'readiness' => NodeReadiness::status($row, $n), 'template_id' => $bindings[$n->id]['template_id'] ?? null,
                'entry_id' => $bindings[$n->id]['entry_id'] ?? null, 'template_name' => $bindings[$n->id]['template_name'] ?? null,
                'entry_name' => $bindings[$n->id]['entry_name'] ?? null, 'template_suspended' => isset($suspended[$n->id]),
                'template_restore_enabled' => $suspended[$n->id]['enabled'] ?? null, 'template_restore_show' => $suspended[$n->id]['show'] ?? null,
            ])->all(),
            'carriers' => Instances::table()->where('host_id', $id)->orderByDesc('created_at')->get()->map(self::carrier(...))->all(),
            'operation' => $operation ? CarrierOperations::present($operation) : null,
        ];
    }

    private static function latestOperation(string $id): ?object
    {
        return CarrierOperations::table()->where('host_id', $id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public static function carriers(array $filters): array
    {
        $q = Instances::table()->select('server_manager_instances.*')->selectSub(
            Hosts::table()->select('name')->whereColumn('server_manager_hosts.id', 'server_manager_instances.host_id')
                ->whereNotIn('desired', ['deleted', 'deleting']),
            'location_name'
        );
        foreach (['source' => 'source', 'lifecycle' => 'lifecycle', 'location_id' => 'host_id'] as $input => $column) {
            if (!empty($filters[$input])) {
                $q->where($column, $filters[$input]);
            }
        }
        if (empty($filters['lifecycle'])) {
            $q->where('lifecycle', '!=', 'archived');
        }
        $stats = [];
        foreach (['active' => 'active', 'retained' => 'retained', 'candidates' => 'candidate'] as $key => $state) {
            $stats[$key] = Instances::table()->where('lifecycle', $state)->count();
        }
        $stats['abnormal'] = Instances::table()->where('lifecycle', '!=', 'archived')->whereIn('ip_status', ['failed', 'conflict'])->count();
        return self::page($q, $filters, fn ($row) => self::carrier($row) + [
            'location_name' => $row->location_name,
            'location_available' => $row->location_name !== null,
        ]) + ['stats' => $stats];
    }

    private static function present(object $row): array
    {
        $machine = $row->machine_id ? ServerMachine::find($row->machine_id) : null;
        $status = match (true) {
            !$row->instance_id => 'pending',
            !$machine || in_array($row->status, ['hostkey', 'HOST_KEY_CHANGED', 'NODE_BINDING_CHANGED', 'identity_conflict'], true) => 'conflict',
            $row->desired === 'paused' || !$machine->is_active => 'degraded',
            Worker::fresh($machine) => 'online',
            default => 'offline',
        };
        return ['id' => $row->id, 'name' => $row->name, 'revision' => (int) $row->revision, 'desired' => $row->desired,
            'status' => $status, 'active_carrier_id' => $row->instance_id, 'machine_id' => $row->machine_id,
            'node_count' => self::nodeQuery($row)->count(), 'enabled_node_count' => self::nodeQuery($row)->where('enabled', true)->count()];
    }

    public static function carrier(object $r): array
    {
        $m = $r->native_machine_id ? ServerMachine::find($r->native_machine_id) : null;
        $snapshot = Store::unpack($r->snapshot);
        return ['id' => $r->id, 'location_id' => $r->host_id, 'name' => $r->name, 'source' => $r->source,
            'lifecycle' => $r->lifecycle, 'native_machine_id' => $m ? (int) $m->id : null,
            'ssh_host' => $r->address, 'ssh_port' => (int) $r->port,
            'ssh_username' => Store::unpack($r->connection)['username'] ?? null,
            'fingerprint' => $r->fingerprint, 'entry_mode' => $r->entry_mode, 'entry_address' => $r->entry_address,
            'pinned_address' => $r->pinned_address, 'ip_status' => $r->ip_status, 'last_ip_check_at' => $r->last_ip_check_at,
            'last_seen_at' => $m?->last_seen_at, 'installed_version' => $snapshot['installed_version'] ?? null,
            'public_check' => $snapshot['public_check'] ?? 'unverified'];
    }

    private static function node(Server $node): array
    {
        return ['id' => $node->id, 'name' => $node->name, 'type' => $node->type, 'host' => $node->host,
            'port' => (string) $node->port, 'server_port' => (int) $node->server_port, 'enabled' => (bool) $node->enabled,
            'show' => (bool) $node->show, 'last_check_at' => $node->last_check_at];
    }

    public static function editCarrier(string $id, array $input): void
    {
        DB::transaction(function () use ($id, $input) {
            $host = self::row(self::carrierRow($id)->host_id, true);
            $carrier = self::carrierRow($id);
            self::available($host, (int) $input['revision']);
            CarrierOperations::assertIdle($host);
            if ($host->instance_id !== $id || $carrier->source !== 'manual' || $carrier->lifecycle !== 'active') {
                throw new Failure('只能编辑当前自有 SSH 承载机', 409, 'CARRIER_CHANGED');
            }
            $new = $input['connection'];
            $conn = Hosts::connection($new);
            $auth = array_intersect_key($new, array_flip(['password', 'private_key', 'passphrase']));
            if (isset($auth['passphrase']) && !isset($auth['private_key'])) {
                throw new Failure('更新私钥口令时请同时填写私钥');
            }
            $old = Store::unpack($carrier->connection);
            $conn += $auth ?: array_intersect_key($old, array_flip(['password', 'private_key', 'passphrase']));
            $endpoint = hash('sha256', $conn['host'].':'.$conn['port']);
            if (Hosts::table()->where('endpoint', $endpoint)->where('id', '!=', $host->id)->exists()
                || Instances::table()->where('address', $conn['host'])->where('port', $conn['port'])
                    ->where('id', '!=', $id)->whereIn('lifecycle', ['active', 'candidate', 'retained'])->exists()) {
                throw new Failure('SSH 端点已被其他承载机占用', 409, 'ENDPOINT_IN_USE');
            }
            $packed = Store::pack($conn);
            $profile = isset($input['profile']) ? Profiles::validate($input['profile']) : json_decode($host->profile, true);
            Instances::table()->where('id', $id)->update(['connection' => $packed, 'address' => $conn['host'], 'port' => $conn['port']]);
            Hosts::table()->where('id', $host->id)->update(['connection' => $packed, 'endpoint' => $endpoint,
                'profile' => json_encode($profile), 'revision' => $host->revision + 1, 'generation' => $host->generation + 1,
                'action' => 'ensure', 'next_check_at' => 0, 'updated_at' => time()]);
        });
    }

    public static function carrierRow(string $id): object
    {
        return Instances::table()->where('id', $id)->first() ?? throw new Failure('承载机不存在', 404, 'CARRIER_NOT_FOUND');
    }

    public static function cloudIdentity(object $carrier): array
    {
        return [
            'id' => $carrier->id, 'machine_id' => (int) $carrier->native_machine_id, 'vm_id' => $carrier->provider_vm_id,
            'order' => Store::unpack($carrier->snapshot)['provider_order'] ?? [],
            'endpoint' => hash('sha256', $carrier->address.':'.$carrier->port),
            'fingerprint' => $carrier->fingerprint, 'entry' => $carrier->entry_address,
        ];
    }

    /** Capture the two assignments so a delayed switch cannot select another VM or Machine. */
    public static function rebindIdentity(object $host, object $carrier, string $currentId): array
    {
        $machine = $carrier->native_machine_id ? ServerMachine::find($carrier->native_machine_id) : null;
        $target = self::cloudIdentity($carrier);
        if ($host->desired !== 'managed' || $host->instance_id !== $currentId || $carrier->id === $currentId
            || $carrier->host_id !== $host->id || $carrier->source !== 'narwhal' || $carrier->lifecycle !== 'retained'
            || !$carrier->provider_vm_id || empty($target['order']['remark']) || empty($target['order']['plan_id'])
            || !$carrier->connection || !$carrier->fingerprint || !$machine?->is_active || $machine->notes !== 'ServerManager / '.$carrier->id
            || Server::where('machine_id', $machine->id)->exists()
            || Hosts::table()->where('instance_id', $carrier->id)->orWhere('machine_id', $machine->id)->orWhere('endpoint', $target['endpoint'])->exists()
            || Instances::table()->where('id', '!=', $carrier->id)->where(function ($q) use ($machine, $carrier) {
                $q->where('native_machine_id', $machine->id)->orWhere('provider_vm_id', $carrier->provider_vm_id)
                    ->orWhere(fn ($endpoint) => $endpoint->where('address', $carrier->address)->where('port', $carrier->port)->where('lifecycle', '!=', 'archived'));
            })->exists()) {
            throw new Failure('无法核实保留的云承载机或其原生登记', 409, 'RETAINED_UNAVAILABLE');
        }
        if (CarrierOperations::unsettledOrders()->where('instance_id', $carrier->id)->where('step', 'refund_submitting')->exists()) {
            throw new Failure('旧机已有删除请求，请先核实结果', 409, 'REFUND_UNCERTAIN');
        }
        return ['target' => $target, 'current' => $currentId, 'generation' => (int) $host->generation];
    }

    public static function nodes(object $host, bool $lock = false)
    {
        $q = self::nodeQuery($host)->orderBy('id');
        return ($lock ? $q->lockForUpdate() : $q)->get();
    }

    public static function transports(string $type, array $settings): array
    {
        return match ($type) {
            'hysteria', 'tuic' => ['udp'],
            'shadowsocks', 'socks' => match ($settings['network'] ?? 'tcp,udp') {
                'tcp' => ['tcp'], 'udp' => ['udp'], 'tcp,udp', 'both' => ['tcp', 'udp'],
                default => throw new Failure('不支持的节点传输层', 422, 'UNSUPPORTED_TRANSPORT'),
            },
            'vmess', 'vless', 'trojan', 'anytls', 'http', 'naive' => match ($settings['network'] ?? 'tcp') {
                'quic', 'kcp', 'mkcp' => ['udp'], 'tcp', 'ws', 'grpc', 'http', 'httpupgrade', 'h2', 'xhttp', 'splithttp' => ['tcp'],
                default => throw new Failure('不支持的节点传输层', 422, 'UNSUPPORTED_TRANSPORT'),
            },
            default => throw new Failure('不支持的节点协议', 422, 'UNSUPPORTED_TRANSPORT'),
        };
    }

    private static function nodeQuery(object $r)
    {
        return $r->machine_id ? Server::where('machine_id', $r->machine_id) : Server::whereRaw('1 = 0');
    }

    public static function memberSnapshot(object $r, bool $lock = false): array
    {
        $nodes = self::nodeQuery($r)->orderBy('id');
        $nodes = ($lock ? $nodes->lockForUpdate() : $nodes)->get();
        $ids = array_fill_keys($nodes->modelKeys(), true);
        $query = DB::table('server_manager_node_bindings')->where('host_id', $r->id);
        $bindingRows = ($lock ? $query->lockForUpdate() : $query)->get(['node_id', 'template_id', 'entry_id']);
        $bindings = $bindingRows->pluck('node_id');
        $conflicts = Server::whereIn('id', $bindings)->pluck('id')->filter(fn ($id) => !isset($ids[$id]))->values()->all();
        if ($conflicts || $bindings->duplicates()->isNotEmpty() || DB::table('server_manager_node_bindings')->whereIn('node_id', array_keys($ids))->where('host_id', '!=', $r->id)->exists()) {
            throw new Failure('原生节点已人工改绑，未接管节点', 409, 'NODE_BINDING_CHANGED', fields: ['node_ids' => $conflicts]);
        }
        $owned = $bindingRows->keyBy('node_id');
        $result = [];
        foreach ($nodes as $node) {
            $config = $node->attributesToArray();
            unset($config['updated_at'], $config['last_check_at'], $config['last_push_at'], $config['online'], $config['u'], $config['d']);
            $result[$node->id] = self::node($node) + ['protocol_settings' => $node->protocol_settings, 'cert_config' => array_intersect_key((array) $node->cert_config, ['cert_mode' => true]),
                'binding' => isset($owned[$node->id]) ? $owned[$node->id]->template_id.':'.$owned[$node->id]->entry_id : null,
                'hash' => hash_hmac('sha256', json_encode($config, JSON_THROW_ON_ERROR), (string) config('app.key'))];
        }
        return $result;
    }

    public static function selection(string $hostId, array $plans, array $nodes): array
    {
        $entries = [];
        foreach ($plans as $plan) {
            foreach ($plan['entries'] as $entry) {
                $entries[$plan['template_id'].':'.$entry['entry_id']] = true;
            }
        }
        $saved = Store::read('template-suspended:'.$hostId);
        $inactive = [];
        $resume = [];
        foreach ($nodes as $id => $node) {
            if ($node['binding'] === null) {
                continue;
            }
            if (!isset($entries[$node['binding']])) {
                $inactive[] = $id;
            } elseif (isset($saved[$id]) && $saved[$id]['binding'] === $node['binding'] && !$node['enabled'] && !$node['show']) {
                $resume[$id] = $saved[$id];
            }
        }
        return ['inactive' => $inactive, 'resume' => $resume];
    }

    public static function prepare(object $operation): array
    {
        $r = self::row($operation->host_id);
        self::available($r, (int) $operation->expected_revision, $operation->lease);
        return self::memberSnapshot($r);
    }

    public static function publish(object $operation): array
    {
        return Store::locked('certificates', function () use ($operation) {
            $p = Store::unpack($operation->payload);
            $r = self::row($operation->host_id, true);
            self::available($r, (int) $operation->expected_revision, $operation->lease);
            $carrier = Instances::table()->where('id', $operation->instance_id)->lockForUpdate()->first();
            $machine = $carrier?->native_machine_id ? ServerMachine::find($carrier->native_machine_id) : null;
            $rebind = $operation->kind === 'switch' && isset($p['rebind']);
            if (!$carrier || !$machine || !$machine->is_active || $carrier->host_id !== $r->id
                || ($operation->kind === 'deploy' && ($carrier->lifecycle !== 'active' || $r->instance_id !== $carrier->id || (int) $r->machine_id !== (int) $machine->id))
                || ($rebind && self::rebindIdentity($r, $carrier, $p['current_carrier_id']) !== $p['rebind'])
                || (!$rebind && $operation->kind !== 'deploy' && ($carrier->lifecycle !== 'candidate' || Server::where('machine_id', $machine->id)->exists()))
                || Hosts::table()->where('id', '!=', $r->id)->whereIn('machine_id', array_filter([$machine->id, $r->machine_id]))->exists()) {
                throw new Failure('承载机身份缺失或已变化', 409, 'NODE_BINDING_CHANGED');
            }
            $before = self::memberSnapshot($r, true);
            if (array_column($before, 'hash') !== array_column($p['nodes'], 'hash')) {
                throw new Failure('节点成员或配置已变更，请重新提交', 409, 'NODE_BINDING_CHANGED');
            }
            $selection = $p['selection'] ?? null;
            $suspendedKey = 'template-suspended:'.$r->id;
            if ($selection !== null) {
                if (array_column($before, 'binding') !== array_column($p['nodes'], 'binding') || self::selection($r->id, $p['plans'], $before) !== $selection) {
                    throw new Failure('模板节点归属已改变，请重新提交', 409, 'NODE_BINDING_CHANGED');
                }
                $previousSuspended = $suspended = Store::read($suspendedKey);
            }
            $old = ['instance_id' => $r->instance_id, 'machine_id' => $r->machine_id, 'endpoint' => $r->endpoint,
                'connection' => $r->connection, 'fingerprint' => $r->fingerprint, 'metrics' => $r->metrics,
                'status' => $r->status, 'message' => $r->message, 'action' => $r->action];
            $changed = [];
            if ($operation->kind !== 'deploy') {
                $endpoint = hash('sha256', $carrier->address.':'.$carrier->port);
                if (Hosts::table()->where('endpoint', $endpoint)->where('id', '!=', $r->id)->exists()) {
                    throw new Failure('此 SSH 端点已被其他位置使用', 409, 'ENDPOINT_IN_USE');
                }
                if ($r->instance_id) {
                    Instances::table()->where('id', $r->instance_id)->update(['lifecycle' => 'retained']);
                }
                Instances::table()->where('id', $carrier->id)->update(['lifecycle' => 'active', 'ended_at' => null]);
                Hosts::table()->where('id', $r->id)->update([
                    'machine_id' => $machine->id, 'instance_id' => $carrier->id, 'endpoint' => $endpoint,
                    'connection' => $carrier->connection, 'fingerprint' => $carrier->fingerprint, 'observed_fingerprint' => null,
                    'status' => 'starting', 'action' => null, 'metrics' => null, 'debug_applied' => false, 'log_hash' => null,
                    'next_check_at' => time() + Worker::grace(), 'generation' => $r->generation + 1,
                ]);
            }
            foreach ($before as $id => $node) {
                $fields = [];
                if ($operation->kind !== 'deploy') {
                    $fields = ['machine_id' => $machine->id, 'host' => $carrier->entry_address, 'port' => (string) ($p['ports']['node:'.$id] ?? $node['port'])];
                    self::moveCertificate($id, $r->id, $r->machine_id, $r->instance_id, $machine->id, $carrier->id);
                }
                if ($selection !== null && $node['binding'] !== null) {
                    if (in_array($id, $selection['inactive'], true)) {
                        if (!isset($suspended[$id]) || $suspended[$id]['binding'] !== $node['binding'] || $node['enabled'] || $node['show']) {
                            $suspended[$id] = array_intersect_key($node, array_flip(['enabled', 'show', 'binding']));
                        }
                        $fields += ['enabled' => false, 'show' => false];
                    } else {
                        if (isset($selection['resume'][$id])) {
                            $fields += array_intersect_key($selection['resume'][$id], array_flip(['enabled', 'show']));
                            if (!empty($selection['resume'][$id]['unpublished'])) {
                                $fields['host'] = $carrier->entry_address;
                            }
                            if (isset($p['ports']['node:'.$id])) {
                                $fields['port'] = (string) $p['ports']['node:'.$id];
                            }
                        }
                        unset($suspended[$id]);
                    }
                }
                if ($fields) {
                    $changed[$id] = ['old' => array_intersect_key($node + ['machine_id' => $r->machine_id], $fields), 'new' => $fields];
                    Server::findOrFail($id)->fill($fields)->save();
                }
            }
            $plans = $p['plans'] ?? [];
            foreach ($plans as &$plan) {
                $plan['host'] = $carrier->entry_address;
                foreach ($plan['entries'] as &$entry) {
                    $entry['port'] = $p['ports']['entry:'.$entry['entry_id']] ?? ($entry['port'] ?? null);
                }
                unset($entry);
            }
            unset($plan);
            $created = NodeTemplates::applyLocked($r->id, $plans, $operation->lease, $selection['inactive'] ?? [], $p['runtime_choice']['profile'] ?? null);
            $p['publication'] = ['old' => $old, 'changed' => $changed, 'node_ids' => array_values(array_unique(array_merge(array_keys($before), array_column($created, 'id')))), 'time' => time()];
            if ($rebind) {
                $p['publication']['previous_heartbeat'] = (int) $machine->last_seen_at;
            }
            if ($selection !== null) {
                Store::put($suspendedKey, $suspended);
                $after = self::memberSnapshot(self::row($r->id), true);
                $added = array_intersect_key($after, array_flip(array_column(array_filter($created, fn ($n) => $n['created']), 'id')));
                $p['publication']['selection'] = ['previous' => $previousSuspended, 'suspended' => $suspended,
                    'added' => array_map(fn ($node) => array_intersect_key($node, array_flip(['hash', 'binding', 'enabled', 'show'])), $added),
                    'bindings' => array_column($after, 'binding', 'id')];
                unset($p['selection']);
            }
            unset($p['carrier'], $p['plans'], $p['requirements'], $p['deployment'], $p['node_plan']);
            unset($p['nodes'], $p['checkpoint']);
            Hosts::table()->where('id', $r->id)->update(['revision' => $r->revision + 1, 'updated_at' => time()]);
            CarrierOperations::table()->where('id', $operation->id)->where('lease', $operation->lease)->update([
                'step' => 'verify', 'expected_revision' => $r->revision + 1, 'payload' => Store::pack($p),
                'result' => json_encode(['node_ids' => $p['publication']['node_ids']] + json_decode($operation->result ?? '{}', true)), 'updated_at' => time(),
            ]);
            self::notify(array_unique(array_merge(array_keys($changed), array_column(array_filter($created, fn ($n) => $n['created']), 'id'))));
            return $p['publication'];
        });
    }

    private static function moveCertificate(int $nodeId, string $hostId, ?int $fromMachine, ?string $fromInstance, int $toMachine, string $toInstance): void
    {
        DB::table('server_manager_certificate_nodes')->where('node_id', $nodeId)->where('host_id', $hostId)
            ->where('machine_id', $fromMachine)->where('instance_id', $fromInstance)
            ->update(['machine_id' => $toMachine, 'instance_id' => $toInstance]);
    }

    public static function restore(object $operation): void
    {
        Store::locked('certificates', function () use ($operation) {
            $r = self::row($operation->host_id, true);
            self::available($r, (int) $operation->expected_revision, $operation->lease);
            $publication = Store::unpack($operation->payload)['publication'];
            $old = $publication['old'];
            if (!$old['machine_id']) {
                return; // Keep first deployment's IDs for retry, including on failed acceptance.
            }
            if ($r->instance_id !== $operation->instance_id || !ServerMachine::find($old['machine_id'])
                || Hosts::table()->where('id', '!=', $r->id)->where('endpoint', $old['endpoint'])->exists()) {
                throw new Failure('旧承载不可恢复或当前位置已变化', 409, 'NODE_BINDING_CHANGED');
            }
            $selection = $publication['selection'] ?? null;
            $suspendedKey = 'template-suspended:'.$r->id;
            if ($selection !== null) {
                $after = self::memberSnapshot($r, true);
                if (array_column($after, 'binding', 'id') !== $selection['bindings'] || Store::read($suspendedKey) !== $selection['suspended']) {
                    throw new Failure('发布后的节点成员发生变化，未自动回退', 409, 'NODE_BINDING_CHANGED');
                }
                foreach ($selection['added'] as $id => $item) {
                    if (($after[$id]['hash'] ?? null) !== $item['hash']) {
                        throw new Failure('新增节点已被人工修改，未自动回退', 409, 'NODE_BINDING_CHANGED');
                    }
                }
            } elseif (array_diff(self::nodeQuery($r)->pluck('id')->all(), array_keys($publication['changed']))) {
                throw new Failure('候选已新增节点，未自动回退', 409, 'NODE_BINDING_CHANGED');
            }
            foreach ($publication['changed'] as $id => $values) {
                $node = Server::whereKey($id)->lockForUpdate()->first();
                foreach ($values['new'] as $field => $value) {
                    if (!$node || (string) $node->$field !== (string) $value) {
                        throw new Failure('节点已被人工修改，未自动回退', 409, 'NODE_BINDING_CHANGED');
                    }
                }
                $node->fill($values['old'])->save();
                if ($operation->kind === 'switch') {
                    self::moveCertificate($id, $r->id, $r->machine_id, $r->instance_id, $old['machine_id'], $old['instance_id']);
                }
            }
            if ($selection !== null) {
                $suspended = $selection['previous'];
                foreach ($selection['added'] as $id => $item) {
                    // Keep new IDs recoverable, but remove unaccepted nodes from listeners and subscriptions.
                    Server::findOrFail($id)->fill(['enabled' => false, 'show' => false, 'machine_id' => $old['machine_id']])->save();
                    if ($operation->kind === 'switch') {
                        self::moveCertificate($id, $r->id, $r->machine_id, $r->instance_id, $old['machine_id'], $old['instance_id']);
                    }
                    $suspended[$id] = array_intersect_key($item, array_flip(['enabled', 'show', 'binding'])) + ['unpublished' => true];
                }
                Store::put($suspendedKey, $suspended);
            }
            $locationFields = $operation->kind === 'switch' ? $old : [];
            Hosts::table()->where('id', $r->id)->update($locationFields + ['revision' => $r->revision + 1, 'generation' => $r->generation + 1, 'next_check_at' => 0]);
            if ($operation->kind === 'switch') {
                Instances::table()->where('id', $r->instance_id)->update(['lifecycle' => 'retained']);
                Instances::table()->where('id', $old['instance_id'])->update(['lifecycle' => 'active']);
            }
            self::notify(array_unique(array_merge(array_keys($publication['changed']), array_keys($selection['added'] ?? []))));
        });
    }

    public static function notify(array $ids): void
    {
        if ($ids) {
            DB::afterCommit(function () use ($ids) {
                foreach ($ids as $id) {
                    try {
                        \App\Services\NodeSyncService::notifyConfigUpdated((int) $id);
                    } catch (\Throwable) {
                        // Native catalogue reconciliation still runs on subsequent node sync.
                    }
                }
            });
        }
    }
}
