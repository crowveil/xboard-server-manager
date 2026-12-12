<?php

namespace Plugin\ServerManager\Services;

use App\Models\{Server, ServerMachine};
use App\Services\ServerService;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;
use Plugin\ServerManager\Transport\{Remote, Ssh};

final class CarrierOperations
{
    public const OPEN = ['queued', 'running', 'waiting'];

    public function __construct(
        private readonly CarrierProvisioner $provisioner,
        private readonly Locations $locations,
        private readonly ?Remote $remote = null,
        private readonly ?\Closure $binary = null,
    ) {
    }

    public static function table()
    {
        return DB::table('server_manager_operations');
    }

    public static function unsettledOrders()
    {
        return self::table()->whereIn('state', [...self::OPEN, 'needs_review'])->whereIn('step', ['purchase_submitting', 'purchase_reconciling', 'refund_submitting']);
    }

    public static function blocking($query)
    {
        return $query->where(fn ($q) => $q->whereIn('state', self::OPEN)->orWhere(fn ($task) => $task->where('state', 'needs_review')->where(
            fn ($pending) => $pending->where('step', 'runtime_switch_rollback')->orWhere(fn ($local) => $local->where('kind', 'runtime_profile')->where('step', '!=', 'profile_backup'))
        )));
    }

    public static function assertIdle(object $host, ?string $except = null): void
    {
        $tasks = self::blocking(self::table()->where('host_id', $host->id))->when($except, fn ($q) => $q->where('id', '!=', $except));
        if ($host->lease_until > time() || $tasks->exists()) {
            throw new Failure('位置正在执行任务，请稍后再试', 409, 'LOCATION_BUSY');
        }
    }

    public static function canReconnect(object $host): bool
    {
        if ($host->instance_id || Instances::table()->where('host_id', $host->id)->exists()) {
            return false;
        }
        $last = self::table()->where('host_id', $host->id)->latest('created_at')->latest('id')->first();
        return $last?->kind === 'create' && $last->state === 'failed' && $last->step === 'prepare';
    }

    public static function list(array $filters): array
    {
        $q = self::table();
        foreach (['location_id' => 'host_id', 'parent_id' => 'parent_id', 'state' => 'state'] as $key => $column) {
            if (isset($filters[$key])) {
                $q->where($column, $filters[$key]);
            }
        }
        return Locations::page($q, $filters, self::present(...));
    }

    public static function present(object $op): array
    {
        $result = $op->result === null ? null : json_decode($op->result, true);
        return [
            'id' => $op->id, 'kind' => $op->kind, 'state' => $op->state, 'step' => $op->step,
            'location_id' => $op->host_id, 'carrier_id' => $op->instance_id, 'parent_id' => $op->parent_id,
            'created_at' => (int) $op->created_at, 'updated_at' => (int) $op->updated_at, 'finished_at' => $op->finished_at,
            'error' => $op->error_code ? ['code' => $op->error_code, 'message' => self::message($op->error_code)] : null,
            'result' => $result === null ? null : array_intersect_key($result, self::result($op) + ['rebind' => true, 'confirm_zero_refund' => true]) + self::result($op),
        ];
    }

    private static function result(object $op): array
    {
        return ['location_id' => $op->host_id, 'carrier_id' => $op->instance_id, 'node_ids' => [],
            'installed_version' => null, 'children' => [], 'rollback' => null, 'public_check' => null];
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'RUNTIME_TEMPLATE_CHANGED' => '运行模板已更新或删除，请重新选择。',
            'RUNTIME_PROTOCOL_INCOMPATIBLE' => '运行内核不支持位置中的节点协议或证书配置。',
            'RUNTIME_CONFIG_UNVERIFIED' => '未核实运行参数已生效，请检查承载机与任务状态。',
            'RUNTIME_ROLLBACK_FAILED' => '远端原运行配置的恢复未确认，请重试核对。',
            'SSH_UNAVAILABLE' => 'SSH 端点无法连接，请核对地址、端口与网络。',
            'SSH_AUTH_FAILED' => 'SSH 身份验证失败，请核对用户名与凭据。',
            'SSH_PRIVILEGE_REQUIRED' => 'SSH 用户权限不足，请检查 root 或 sudo 权限。',
            'BATCH_PARTIAL_FAILURE' => '部分承载机升级未完成，请查看对应子任务。',
            'TEMPLATE_CHANGED' => '节点模板已经更新，请重新选择模板。',
            'NODE_NAME_CONFLICT' => '节点名称已被占用，请核对命名预览。',
            'PURCHASE_UNCERTAIN' => '下单结果待核对；重试只查询原订单，不会再次下单。',
            'REFUND_UNCERTAIN' => '退款结果待核对；重试只查询原实例是否已删除，不会再次退款。',
            'REFUND_NOT_AVAILABLE' => '供应商未提供可用的正额退款，旧云实例已保留。',
            'REFUND_TRAFFIC_BLOCKED' => '供应商因流量使用量限制退款，已保留云实例。',
            'RETAINED_UNAVAILABLE' => '无法核实旧机的订单、运行状态、入口或原生登记，请核对后重新切回。',
            'RETIREMENT_CANCELLED' => '已申请重新绑定此承载机，原清理任务已取消。',
            'REFUND_PREVIEW_UNAVAILABLE' => '供应商退款预览暂时无法核实，旧云实例已保留，可重试。',
            'REFUND_IDENTITY_CHANGED' => '旧云实例或原订单的归属无法核实，已保留供核对。',
            'RETIREMENT_BLOCKED' => '旧承载或接管关系已变化，自动清理等待核对。',
            'CARRIER_IDENTITY_CHANGED' => '远端安装身份不匹配，已停止旧机清理。',
            'PLAN_CHANGED' => '套餐报价已变化或售罄，请重新选择套餐并确认报价。',
            'COUPON_INVALID' => '该优惠码已失效或不适用于所选套餐，请重新获取优惠报价。',
            'COUPON_QUOTE_UNVERIFIED' => '未能核实供应商的优惠报价，请重新应用优惠码。',
            'PUBLIC_ADDRESS_UNAVAILABLE' => '未能从 SSH 主机读取公网出口，可填写固定公网入口后重新接入。',
            'EGRESS_TOOLS_MISSING' => '承载机缺少 curl 或 CA 证书包，请安装依赖或使用固定公网入口。',
            'EGRESS_INSTALL_FAILED' => 'Alpine 安装出口查询依赖失败，请检查 apk 软件源与写入权限。',
            'PORT_UNAVAILABLE' => '承载机公网端口不可用。',
            'NODE_BINDING_CHANGED' => '原生节点绑定或配置已变化。',
            'HOST_KEY_CHANGED' => 'SSH 主机指纹已变化，请重新核验。',
            'STALE_REVISION' => '位置已更新，请刷新后重试。',
            'MACHINE_DISABLED' => '原生 Machine 已停用。',
            'HEARTBEAT_TIMEOUT' => '未收到本次运行的面板心跳。',
            'LISTENERS_UNVERIFIED' => '节点监听尚未确认。',
            'CARRIER_CHANGED' => '当前承载已变化或位置已暂停，已跳过。',
            default => '任务未完成，请检查位置、承载机与诊断日志。',
        };
    }

    private static function row(string $id): object
    {
        return self::table()->where('id', $id)->first() ?? throw new Failure('任务不存在', 404, 'OPERATION_NOT_FOUND');
    }

    public function get(string $id): array
    {
        return self::present(self::row($id));
    }

    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        return array_map(fn ($v) => is_array($v) ? self::canonical($v) : $v, $value);
    }

    private static function insert(string $id, string $requestId, string $hash, string $kind, array $payload, ?object $host, ?string $carrier, ?string $parent = null): void
    {
        $rebind = isset($payload['rebind']) || isset($payload['retire_cloud']['rebind']);
        self::table()->insert([
            'id' => $id, 'request_id' => $requestId, 'request_hash' => $hash, 'kind' => $kind,
            'host_id' => $host?->id, 'expected_revision' => $kind === 'upgrade' || ($kind === 'cleanup' && $parent) ? null : $host?->revision, 'instance_id' => $carrier,
            'parent_id' => $parent, 'state' => 'queued', 'step' => 'queued', 'payload' => Store::pack($payload),
            'result' => $rebind ? json_encode(['rebind' => true, 'confirm_zero_refund' => $payload['retire_cloud']['allow_zero'] ?? false]) : null,
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    public function submit(string $kind, string $requestId, array $input): array
    {
        Validator::make(['request_id' => $requestId], ['request_id' => 'required|uuid'])->validate();
        // Retirement targets are derived exclusively from the location's current carrier.
        unset($input['retire_cloud'], $input['runtime_choice'], $input['rebind']);
        $requestId = strtolower($requestId);
        $hash = hash_hmac('sha256', json_encode(self::canonical([$kind, $input]), JSON_THROW_ON_ERROR), (string) config('app.key'));
        return Store::locked('carrier_submit', function () use ($kind, $requestId, $input, $hash) {
            $old = self::table()->where('request_id', $requestId)->first();
            if ($old) {
                if (!hash_equals($old->request_hash, $hash)) {
                    throw new Failure('请求 ID 已被其他操作使用', 409, 'REQUEST_ID_REUSED');
                }
                return self::present($old);
            }
            if ($kind === 'runtime_profile' || isset($input['runtime_template'])) {
                $input['runtime_choice'] = Profiles::resolve($input['runtime_template'] ?? [], true);
                if ($kind === 'create' && Profiles::validate($input['deployment']['profile']) !== $input['runtime_choice']['profile']) {
                    throw new Failure('运行参数与所选模板不一致，请刷新后重试', 409, 'RUNTIME_TEMPLATE_CHANGED');
                }
            }
            if (($kind === 'create' && empty($input['deployment']['node_plan']))
                || (($input['node_plan_mode'] ?? null) === 'replace' && empty($input['node_plan']))) {
                throw new Failure('请选择至少一个节点模板条目', 422, 'TEMPLATE_REQUIRED');
            }
            $id = bin2hex(random_bytes(16));
            $carrier = isset($input['carrier_id']) ? Locations::carrierRow($input['carrier_id']) : null;
            $hostId = $carrier?->host_id ?? $input['location_id'] ?? null;
            $host = $hostId === null ? null : Locations::row($hostId, true);
            if ($host) {
                Locations::available($host, isset($input['revision']) ? (int) $input['revision'] : null);
                self::assertIdle($host);
            }
            if ($kind === 'create' && $host) {
                if (!self::canReconnect($host) || $input['carrier']['source'] !== 'manual') {
                    throw new Failure('只能重新接入准备阶段失败且没有承载机的位置', 409, 'CARRIER_CHANGED');
                }
                Hosts::table()->where('id', $host->id)->update(['profile' => json_encode(Profiles::validate($input['deployment']['profile'])),
                    'name' => $input['name'], 'revision' => $host->revision + 1, 'updated_at' => time()]);
                $host = Locations::row($host->id);
            } elseif ($kind === 'create') {
                Settings::panel();
                $profile = Profiles::validate($input['deployment']['profile']);
                Hosts::table()->insert([
                    'id' => $id, 'name' => $input['name'], 'endpoint' => 'pending:'.$id,
                    'connection' => Store::pack([]), 'profile' => json_encode($profile), 'fingerprint' => '',
                    'status' => 'queued', 'desired' => 'managed', 'created_at' => time(), 'updated_at' => time(),
                ]);
                $host = Locations::row($id, true);
            }
            if ($kind === 'switch' && !$host?->instance_id) {
                throw new Failure('位置尚未部署', 409, 'NO_ACTIVE_CARRIER');
            }
            $rebind = ($input['carrier']['source'] ?? null) === 'retained';
            $allowZero = $input['confirm_zero_refund'] ?? false;
            if (!is_bool($allowZero) || ($allowZero && (!$rebind || ($input['retire_previous_cloud'] ?? null) !== true))) {
                throw new Failure('零额销毁只适用于已确认删除当前云机的切回操作', 422, 'CONFIRM_REQUIRED');
            }
            if ($rebind) {
                if ($kind !== 'switch' || !isset($input['revision'], $input['current_carrier_id'], $input['carrier']['carrier_id'])
                    || array_diff(array_keys($input['carrier']), ['source', 'carrier_id'])
                    || array_intersect(array_keys($input), ['runtime_template', 'deployment', 'node_plan', 'node_plan_mode', 'carrier_id'])) {
                    throw new Failure('切回旧机时须保留当前位置的节点与运行参数', 422, 'RETAINED_UNAVAILABLE');
                }
                $carrier = Locations::carrierRow($input['carrier']['carrier_id']);
                $input['rebind'] = Locations::rebindIdentity($host, $carrier, $input['current_carrier_id']);
                $current = $this->runtimeCarrier($host, $input['current_carrier_id']);
                if (($input['retire_previous_cloud'] ?? false) === true && $current->source !== 'narwhal') {
                    throw new Failure('仅允许删除换下的独角鲸实例', 422, 'RETIREMENT_BLOCKED');
                }
                // A previous owner may still have an unsubmitted cleanup awaiting manual review.
                // Rebinding revokes that permission even if the switch subsequently fails.
                self::table()->where('host_id', $host->id)->where('instance_id', $carrier->id)
                    ->where('kind', 'cleanup')->where('state', 'needs_review')->where('step', '!=', 'refund_submitting')
                    ->update(['state' => 'skipped', 'error_code' => 'RETIREMENT_CANCELLED', 'payload' => Store::pack([]), 'finished_at' => time(), 'updated_at' => time()]);
            }
            if ($kind === 'switch' && ($input['retire_previous_cloud'] ?? null) === true) {
                $previous = Locations::carrierRow($host->instance_id);
                if ($previous->source === 'narwhal') {
                    $input['retire_cloud'] = [
                        'carrier_id' => $previous->id, 'vm_id' => $previous->provider_vm_id,
                        'order' => Store::unpack($previous->snapshot)['provider_order'] ?? null,
                        'rebind' => $input['rebind']['target'] ?? null, 'allow_zero' => $allowZero,
                    ];
                }
            }
            if (in_array($kind, ['deploy', 'entry', 'upgrade', 'runtime_profile'], true) && (!$host?->instance_id || ($carrier && $host->instance_id !== $carrier->id))) {
                throw new Failure('操作只适用于当前承载机', 409, 'CARRIER_CHANGED');
            }
            if ($kind === 'cleanup' && ($host->instance_id === $carrier->id || $carrier->lifecycle === 'active')) {
                throw new Failure('不能清理当前承载机', 409, 'ACTIVE_CARRIER');
            }
            if ($kind === 'cleanup' && ($input['mode'] ?? null) === 'refund' && ($carrier->source !== 'narwhal' || !$carrier->provider_vm_id)) {
                throw new Failure('只有已对账的云承载机可退款', 409, 'REFUND_NOT_AVAILABLE');
            }
            if ($kind === 'cleanup' && ($input['mode'] ?? null) === 'refund' && self::unsettledOrders()->where('instance_id', $carrier->id)->where('step', 'refund_submitting')->exists()) {
                throw new Failure('请先核对上一笔退款，不会再次发送删除请求', 409, 'REFUND_UNCERTAIN');
            }
            if (in_array($kind, ['entry', 'trust'], true) && $carrier->source !== 'manual') {
                throw new Failure('此动作只适用于自有承载机', 409, 'UNSUPPORTED_CARRIER');
            }
            $confirmation = match ($kind) {
                'entry' => 'confirm_apply', 'trust', 'cleanup' => 'confirm', default => null
            };
            if ($confirmation && ($input[$confirmation] ?? null) !== true) {
                throw new Failure('请明确确认此操作', 422, 'CONFIRM_REQUIRED');
            }
            if (in_array($kind, ['create', 'switch'], true) && in_array($input['carrier']['source'] ?? null, ['narwhal', 'retained'], true)) {
                if (empty(Store::read('provider.narwhal')['api_key'])) {
                    throw new Failure('请先配置 Narwhal API 密钥', 422, 'PROVIDER_NOT_CONFIGURED');
                }
            }
            if ($kind === 'runtime_profile') {
                $this->runtimeCarrier($host, $host->instance_id);
            }
            self::insert($id, $requestId, $hash, $kind, $input, $host, $carrier?->id ?? (in_array($kind, ['deploy', 'runtime_profile'], true) ? $host->instance_id : null));
            if ($kind === 'upgrade_all') {
                $active = ServerMachine::query()->where('is_active', true)->select('id');
                foreach (Hosts::table()->where('desired', 'managed')->whereNotNull('instance_id')->whereIn('machine_id', $active)->orderBy('id')->get() as $target) {
                    self::insert(bin2hex(random_bytes(16)), (string) Str::uuid(), $hash, 'upgrade', [], $target, $target->instance_id, $id);
                }
            }
            return $this->get($id);
        });
    }

    public function retry(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $op = self::table()->where('id', $id)->lockForUpdate()->first() ?? throw new Failure('任务不存在', 404, 'OPERATION_NOT_FOUND');
            if ($op->state === 'needs_review') {
                $parent = $op->parent_id ? self::table()->where('id', $op->parent_id)->lockForUpdate()->first() : null;
                if ($parent?->kind === 'upgrade_all') {
                    if (empty(Store::unpack($parent->payload)['release'])) {
                        throw new Failure('原批次制品快照已丢失，请新建升级任务', 409, 'RELEASE_CHANGED');
                    }
                    self::table()->where('id', $parent->id)->update(['state' => 'waiting', 'step' => 'batch_running', 'error_code' => null, 'next_run_at' => 0, 'finished_at' => null, 'updated_at' => time()]);
                }
                $host = $op->host_id ? Locations::row($op->host_id, true) : null;
                if ($host) {
                    self::assertIdle($host, $op->id);
                }
                $step = $op->step === 'heartbeat' && $op->kind === 'create' ? 'install' : $op->step;
                self::table()->where('id', $id)->update(['state' => 'queued', 'step' => $step, 'error_code' => null, 'next_run_at' => 0, 'updated_at' => time(), 'finished_at' => null]);
            }
            return $this->get($id);
        });
    }

    public function tick(int $limit = 3): int
    {
        if (!Settings::enabled()) {
            return 0;
        }
        $ids = self::table()->whereIn('state', self::OPEN)->where('next_run_at', '<=', time())
            ->where('lease_until', '<=', time())->where(function ($q) {
                $q->whereNull('parent_id')->orWhereExists(function ($parent) {
                    $parent->selectRaw('1')->from('server_manager_operations as parent')
                        ->whereColumn('parent.id', 'server_manager_operations.parent_id')->where(function ($q) {
                            $q->where('parent.step', 'batch_running')->orWhere(function ($q) {
                                $q->where('parent.kind', 'switch')->where('parent.state', 'succeeded')
                                    ->where('server_manager_operations.kind', 'cleanup');
                            });
                        });
                });
            })->orderBy('next_run_at')->orderBy('created_at')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $op = $this->claim($id);
            if ($op) {
                $this->run($op);
            }
        }
        return $ids->count();
    }

    private function claim(string $id): ?object
    {
        $lease = bin2hex(random_bytes(16));
        return DB::transaction(function () use ($id, $lease) {
            $op = self::row($id);
            if ($op->host_id && !Hosts::table()->where('id', $op->host_id)->where('lease_until', '<=', time())->update(['lease' => $lease, 'lease_until' => time() + 900])) {
                return null;
            }
            if (!self::table()->where('id', $id)->whereIn('state', self::OPEN)->where('lease_until', '<=', time())
                ->update(['lease' => $lease, 'lease_until' => time() + 900, 'attempts' => $op->attempts + 1, 'state' => 'running', 'updated_at' => time()])) {
                Hosts::table()->where('lease', $lease)->update(['lease' => null, 'lease_until' => 0]);
                return null;
            }
            return self::row($id);
        });
    }

    private function write(object $op, array $changes): void
    {
        if (!self::table()->where('id', $op->id)->where('lease', $op->lease)->where('lease_until', '>', time())->update($changes + ['updated_at' => time()])) {
            throw new Failure('任务租约已失效', 409, 'LOCATION_BUSY');
        }
    }

    private function checkpoint(object $op, array $payload, string $step, array $extra = []): object
    {
        $this->write($op, $extra + ['step' => $step, 'payload' => Store::pack($payload)]);
        return self::row($op->id);
    }

    private function wait(object $op, int $seconds = 20): void
    {
        $this->write($op, ['state' => 'waiting', 'next_run_at' => time() + $seconds]);
    }

    private function finish(object $op, string $state, ?string $error = null, array $result = []): void
    {
        $stored = json_decode($op->result ?? '{}', true);
        $this->write($op, ['state' => $state, 'error_code' => $error, 'finished_at' => time(),
            'result' => json_encode($result + $stored + self::result($op)), 'payload' => $op->kind === 'upgrade_all'
                && self::table()->where('parent_id', $op->id)->where('state', 'needs_review')->exists() ? $op->payload : Store::pack([])]);
    }

    private function run(object $op): void
    {
        $lease = $op->lease;
        try {
            $p = Store::unpack($op->payload);
            if ($op->kind === 'upgrade_all') {
                $this->batch($op);
            } else {
                $host = Locations::row($op->host_id);
                if ($op->kind === 'upgrade' && ($host->instance_id !== $op->instance_id || $host->desired !== 'managed')) {
                    $this->finish($op, 'skipped', 'CARRIER_CHANGED');
                    return;
                }
                $reconcile = in_array($op->step, ['purchase_submitting', 'purchase_reconciling', 'cloud_verify', 'refund_submitting', 'accepted', 'profile_rollback', 'profile_restore_verify', 'profile_commit'], true);
                Locations::available($host, $reconcile || $op->expected_revision === null ? null : (int) $op->expected_revision, $op->lease);
                match ($op->kind) {
                    'create', 'switch', 'deploy' => $this->deploy($op, $host, $p),
                    'upgrade' => $this->upgrade($op, $host, $p),
                    'runtime_profile' => $this->runtimeProfile($op, $host, $p),
                    'entry', 'trust', 'cleanup' => $this->maintenance($op, $host, $p),
                    default => throw new Failure('未知操作', 422, 'INVALID_OPERATION'),
                };
            }
        } catch (\Throwable $e) {
            $op = self::row($op->id);
            if ($op->lease !== $lease || $op->lease_until <= time()) {
                return;
            }
            $code = Failure::operationCode($e);
            if ($op->kind === 'runtime_profile' && in_array($op->step, ['profile_apply', 'profile_verify'], true)) {
                $p = Store::unpack($op->payload);
                $p['failure'] = $code;
                $op = $this->checkpoint($op, $p, 'profile_rollback');
                try {
                    $this->runtimeProfile($op, Locations::row($op->host_id), $p);
                } catch (\Throwable) {
                    $this->write($op, ['state' => 'needs_review', 'error_code' => 'RUNTIME_ROLLBACK_FAILED', 'finished_at' => time()]);
                }
            } elseif ($op->kind === 'runtime_profile' && $op->step === 'profile_backup' && in_array($code, ['STALE_REVISION', 'CARRIER_CHANGED', 'MACHINE_DISABLED', 'NOT_FOUND'], true)) {
                $this->finish($op, 'skipped', $code);
            } elseif ($op->kind === 'runtime_profile' && in_array($op->step, ['profile_backup', 'profile_commit', 'profile_rollback', 'profile_restore_verify'], true)) {
                $this->write($op, ['state' => 'needs_review', 'error_code' => $code, 'finished_at' => time()]);
            } elseif ($op->step === 'purchase_reconciling' && $code === 'PURCHASE_UNCERTAIN' && $op->attempts < 12) {
                $this->wait($op, 30);
            } elseif (in_array($op->step, ['purchase_submitting', 'purchase_reconciling', 'refund_submitting'], true)) {
                $code = $op->step === 'refund_submitting' ? 'REFUND_UNCERTAIN' : 'PURCHASE_UNCERTAIN';
                $this->write($op, ['state' => 'needs_review', 'error_code' => $code, 'finished_at' => time()]);
            } elseif (($op->kind === 'cleanup' && $op->parent_id) || in_array($op->step, ['accepted', 'runtime_switch_rollback'], true) ||
                ($op->step === 'cloud_verify' && $code !== 'STALE_REVISION')) {
                $this->write($op, ['state' => 'needs_review', 'error_code' => $code, 'finished_at' => time()]);
            } elseif ($op->step === 'verify' && ($op->kind === 'switch' || isset(Store::unpack($op->payload)['publication']['selection']))) {
                try {
                    $this->locations->restore($op);
                    $this->finish($op, 'rolled_back', $code, ['rollback' => true]);
                } catch (\Throwable) {
                    $retry = isset(Store::unpack($op->payload)['runtime_choice']) && $op->kind === 'switch' ? ['step' => 'runtime_switch_rollback'] : [];
                    $this->write($op, $retry + ['state' => 'needs_review', 'error_code' => 'NODE_BINDING_CHANGED', 'finished_at' => time()]);
                }
            } elseif (in_array($op->step, ['verify', 'upgrade_verify'], true) || $code === 'PORT_UNCERTAIN'
                || ($op->kind === 'create' && in_array($op->step, ['mapping', 'install', 'heartbeat', 'publish'], true)
                    && $op->instance_id !== null && !in_array($code, ['CARRIER_CHANGED', 'STALE_REVISION'], true))) {
                $this->write($op, ['state' => 'needs_review', 'error_code' => $code, 'finished_at' => time()]);
            } else {
                if ($op->kind === 'upgrade_all') {
                    self::table()->where('parent_id', $op->id)->where('state', 'queued')->update(['state' => 'skipped', 'error_code' => $code, 'finished_at' => time(), 'updated_at' => time()]);
                }
                $this->finish($op, 'failed', $code);
            }
        } finally {
            self::table()->where('id', $op->id)->where('lease', $lease)->update(['lease' => null, 'lease_until' => 0]);
            Hosts::table()->where('lease', $lease)->update(['lease' => null, 'lease_until' => 0]);
        }
    }

    private function batch(object $op): void
    {
        $release = [];
        if ($op->step === 'queued' && self::table()->where('parent_id', $op->id)->whereIn('state', self::OPEN)->exists()) {
            foreach (['amd64', 'arm64'] as $arch) {
                $release[$arch] = $this->artifact($arch);
            }
            if ($release['amd64']['version'] !== $release['arm64']['version']) {
                throw new Failure('稳定版本在查询期间变化，请重新提交批次', 409, 'RELEASE_CHANGED');
            }
        }

        DB::transaction(function () use ($op, $release) {
            self::table()->where('id', $op->id)->lockForUpdate()->first();
            $children = self::table()->where('parent_id', $op->id)->get(['id', 'state']);
            if ($children->whereIn('state', self::OPEN)->isNotEmpty()) {
                if ($op->step === 'queued') {
                    $op = $this->checkpoint($op, ['release' => $release], 'batch_running');
                }
                $this->wait($op, 30);
                return;
            }
            $failed = $children->whereNotIn('state', ['succeeded', 'skipped'])->isNotEmpty();
            $this->finish($op, $failed ? 'failed' : 'succeeded', $failed ? 'BATCH_PARTIAL_FAILURE' : null, ['children' => $children->pluck('id')->all()]);
        });
    }

    private function deploy(object $op, object $host, array $p): void
    {
        if ($op->step === 'runtime_switch_rollback') {
            $this->locations->restore($op);
            $this->finish($op, 'rolled_back', 'RUNTIME_CONFIG_UNVERIFIED', ['rollback' => true]);
            return;
        }
        $choice = $p['runtime_choice'] ?? null;
        $rebind = isset($p['rebind']);
        $profile = $choice['profile'] ?? json_decode($host->profile, true, 64, JSON_THROW_ON_ERROR);
        if ($op->step === 'queued') {
            if ($choice) {
                Profiles::resolve($choice);
            }
            $p['nodes'] = $this->locations->prepare($op);
            $p['plans'] = $p['deployment']['node_plan'] ?? $p['node_plan'] ?? [];
            $bindings = NodeTemplates::bindings($host->id);
            $existing = array_map(fn ($b) => $b['template_id'].':'.$b['entry_id'], array_filter($bindings, fn ($b) => isset($p['nodes'][$b['node_id']])));
            $p['requirements'] = NodeTemplates::deployment($p['plans'], $profile, $existing, $choice !== null);
            $replace = ($p['node_plan_mode'] ?? null) === 'replace';
            if ($replace) {
                $p['selection'] = Locations::selection($host->id, $p['plans'], $p['nodes']);
            }
            if ($p['plans']) {
                $preview = NodeTemplates::previewNames($host->name, $host->id, $p['plans']);
                if ($preview['conflicts']) {
                    throw new Failure('节点名称冲突，请重新预览', 409, 'NODE_NAME_CONFLICT');
                }
            }
            $inactive = $p['selection']['inactive'] ?? [];
            if (!$replace && $op->kind === 'switch') {
                // A previously retired entry may share its old port with the current template.
                $suspended = Store::read('template-suspended:'.$host->id);
                foreach ($p['nodes'] as $id => $node) {
                    if (isset($suspended[$id]) && $suspended[$id]['binding'] === $node['binding'] && !$node['enabled'] && !$node['show']) {
                        $inactive[] = $id;
                    }
                }
            }
            $ports = [];
            foreach ($p['nodes'] as $id => $node) {
                if (in_array($id, $inactive, true)) {
                    continue;
                }
                if ($choice && ($node['enabled'] || ($p['selection']['resume'][$id]['enabled'] ?? false))) {
                    Profiles::checkNode($node, $profile['kernel']);
                }
                if ($op->kind === 'switch' || isset($p['selection']['resume'][$id])) {
                    $p['requirements'][] = ['key' => 'node:'.$node['id'], 'guest_port' => $node['server_port'], 'preferred_port' => $node['port'], 'transports' => Locations::transports($node['type'], (array) $node['protocol_settings'])];
                } elseif ($op->kind === 'deploy') {
                    $ports[$node['server_port']] = true;
                }
            }
            $source = $rebind ? 'narwhal' : ($p['carrier']['source'] ?? Locations::carrierRow($op->instance_id)->source);
            foreach ($p['requirements'] as $requirement) {
                $port = $requirement['guest_port'];
                if (isset($ports[$port])) {
                    throw new Failure('组合监听端口冲突', 409, 'PORT_UNAVAILABLE');
                }
                $ports[$port] = $port;
                if ($source === 'narwhal' && (!ctype_digit((string) $requirement['preferred_port']) || ($port === 22 && in_array('tcp', $requirement['transports'], true)))) {
                    throw new Failure('云承载机不支持公网端口范围', 422, 'PORT_UNAVAILABLE');
                }
            }
            if ($source === 'narwhal' && $op->kind !== 'deploy' && 1 + array_sum(array_map(fn ($r) => count(array_unique($r['transports'])), $p['requirements'])) > 20) {
                throw new Failure('每台云实例最多 20 条转发，扣除 SSH 后模板超出剩余额度，未下单', 422, 'PORT_QUOTA');
            }
            $keys = array_column($p['requirements'], null, 'key');
            foreach ($p['carrier']['public_ports'] ?? [] as $map) {
                $key = isset($map['node_id']) ? 'node:'.$map['node_id'] : 'entry:'.$map['entry_id'];
                if (!isset($keys[$key])) {
                    throw new Failure('公网端口覆盖未匹配唯一节点', 422, 'PORT_INVALID');
                }
                unset($keys[$key]);
            }
            $op = $this->checkpoint($op, $p, $op->kind === 'deploy' || $rebind ? 'mapping' : 'prepare');
        }
        if (in_array($op->step, ['prepare', 'purchase_submitting', 'purchase_reconciling', 'cloud_verify'], true)) {
            $op = $this->prepareCarrier($op, $host, $p);
            if ($op->step !== 'mapping') {
                return;
            }
        }
        $p = Store::unpack($op->payload);
        $carrier = Locations::carrierRow($op->instance_id);
        if ($rebind && in_array($op->step, ['mapping', 'install'], true)
            && Locations::rebindIdentity($host, $carrier, $p['current_carrier_id']) !== $p['rebind']) {
            throw new Failure('保留的云实例已变化', 409, 'RETAINED_UNAVAILABLE');
        }
        if ($op->step === 'mapping') {
            if (!$carrier->entry_address) {
                throw new Failure('请先确认承载机的公网入口', 409, 'ENTRY_UNVERIFIED');
            }
            $p['ports'] = [];
            if ($carrier->source === 'narwhal') {
                $requirements = [];
                foreach ($p['requirements'] as $r) {
                    foreach ($r['transports'] as $transport) {
                        $requirements[] = ['transport' => $transport, 'guest_port' => $r['guest_port'], 'host_port' => (int) $r['preferred_port']];
                    }
                }
                if ($rebind) {
                    $this->provisioner->checkRetained($carrier, $requirements);
                }
                $rows = $this->provisioner->ensureForwards($carrier, $requirements);
                foreach ($p['requirements'] as $r) {
                    $matching = array_filter($rows, fn ($row) => (int) $row['guest_port'] === $r['guest_port']);
                    $ports = array_unique(array_column($matching, 'host_port'));
                    if (count($matching) !== count($r['transports']) || count($ports) !== 1) {
                        throw new Failure('云公网转发不完整', 409, 'PORT_UNAVAILABLE');
                    }
                    $p['ports'][$r['key']] = reset($ports);
                }
            }
            foreach ($p['carrier']['public_ports'] ?? [] as $map) {
                $key = isset($map['node_id']) ? 'node:'.$map['node_id'] : 'entry:'.$map['entry_id'];
                if (!in_array($key, array_column($p['requirements'], 'key'), true) || isset($p['ports'][$key])) {
                    throw new Failure('公网端口覆盖未匹配唯一节点', 422, 'PORT_INVALID');
                }
                $p['ports'][$key] = $map['port'];
            }
            $op = $this->checkpoint($op, $p, $op->kind === 'deploy' ? 'publish' : 'install');
        }
        if ($op->step === 'install') {
            if ($rebind) {
                $this->provisioner->checkRetained($carrier);
            }
            if ($choice) {
                Profiles::resolve($choice);
            }
            $p['started_at'] = $rebind ? max(time(), (int) ServerMachine::findOrFail($carrier->native_machine_id)->last_seen_at) : time();
            $out = $this->install($op, $carrier, $profile, false);
            $p['installed_version'] = $out['version'];
            if ($choice) {
                $p['profile_hash'] = $out['profile_hash'];
            }
            $op = $this->checkpoint($op, $p, 'heartbeat');
        }
        if ($op->step === 'heartbeat') {
            $machine = ServerMachine::find($carrier->native_machine_id);
            if (!Worker::fresh($machine) || (int) $machine->last_seen_at <= $p['started_at']) {
                if (time() > $p['started_at'] + Worker::grace()) {
                    throw new Failure('未收到候选心跳', 409, 'HEARTBEAT_TIMEOUT');
                }
                $this->wait($op);
                return;
            }
            $op = $this->checkpoint($op, $p, 'publish');
        }
        if ($op->step === 'publish') {
            if ($rebind) {
                $this->provisioner->checkRetained($carrier);
            }
            if ($choice) {
                Profiles::resolve($choice);
            }
            $this->locations->publish($op);
            $op = self::row($op->id);
            $p = Store::unpack($op->payload);
            $carrier = Locations::carrierRow($op->instance_id);
        }
        if ($op->step === 'verify') {
            $p['verify_started'] ??= time();
            $op = $this->checkpoint($op, $p, 'verify');
            $machine = ServerMachine::find($carrier->native_machine_id);
            $retiring = $op->kind === 'switch' && isset($p['retire_cloud']);
            $replace = isset($p['publication']['selection']);
            $strict = $retiring || $replace || $choice || $rebind;
            $after = $strict ? max($p['publication']['time'], $p['publication']['previous_heartbeat'] ?? 0) : ($p['started_at'] ?? $op->created_at);
            if (!Worker::fresh($machine) || (int) $machine->last_seen_at <= $after) {
                if (time() > $p['verify_started'] + Worker::grace()) {
                    throw new Failure('未收到本次部署的面板心跳', 409, 'HEARTBEAT_TIMEOUT');
                }
                $this->wait($op);
                return;
            }
            if ($rebind) {
                $this->provisioner->checkRetained($carrier);
            } elseif ($carrier->source === 'narwhal') {
                $entry = $this->provisioner->entry($carrier);
                if ($entry['entry_address'] !== $carrier->entry_address) {
                    throw new Failure('云公网入口在发布期间变化', 409, 'PORT_UNAVAILABLE');
                }
            }
            if ($strict) {
                $active = Locations::row($host->id);
                $expectedNodes = $p['publication']['node_ids'];
                if (!$machine->is_active || $active->instance_id !== $carrier->id || (int) $active->machine_id !== (int) $machine->id
                    || $carrier->lifecycle !== 'active' || array_diff($expectedNodes, Locations::nodes($active)->modelKeys())
                    || ($rebind && ($active->desired !== 'managed' || Locations::cloudIdentity($carrier) !== $p['rebind']['target']
                        || $machine->notes !== 'ServerManager / '.$carrier->id))) {
                    throw new Failure('新承载尚未接管原位置节点', 409, 'NODE_BINDING_CHANGED');
                }
                try {
                    $ready = $this->listeners($carrier, $host->id, servingOnly: true);
                } catch (\Throwable) {
                    $ready = false;
                }
                if ($choice) {
                    $this->verifyProfileFiles($op, $carrier, $p['profile_hash'], Profiles::processHash($choice['profile']), 'status');
                }
                if (!$ready) {
                    if (time() > $p['verify_started'] + Worker::grace()) {
                        throw new Failure('新承载的节点监听尚未确认', 409, 'LISTENERS_UNVERIFIED');
                    }
                    $this->wait($op);
                    return;
                }
            }
            $op = DB::transaction(function () use ($op, $p, $carrier, $retiring, $choice) {
                if ($choice) {
                    $this->persistProfile($op, $carrier, $choice);
                }
                if ($retiring) {
                    // After acceptance, retirement bookkeeping must never roll back the live switch.
                    $p['retire_cloud']['generation'] = (int) Locations::row($op->host_id, true)->generation;
                    return $this->checkpoint($op, $p, 'accepted');
                }
                $this->markVersion($carrier, $p['installed_version'] ?? null);
                $this->finish($op, 'succeeded', null, ['installed_version' => $p['installed_version'] ?? null, 'public_check' => 'unverified']);
                return $op;
            });
        }
        if ($op->step === 'accepted') {
            DB::transaction(function () use ($op, $carrier) {
                $p = Store::unpack($op->payload);
                $host = Locations::row($op->host_id, true);
                Locations::available($host, null, $op->lease);
                $retire = $p['retire_cloud'];
                if ($host->instance_id !== $carrier->id || $carrier->host_id !== $host->id
                    || (isset($retire['generation']) && (int) $host->generation !== $retire['generation'])
                    || $retire['carrier_id'] !== $p['publication']['old']['instance_id'] || $retire['carrier_id'] === $carrier->id) {
                    throw new Failure('无法确认本次换下的旧承载', 409, 'RETIREMENT_BLOCKED');
                }
                $child = bin2hex(random_bytes(16));
                self::insert(
                    $child,
                    (string) Str::uuid(),
                    $op->request_hash,
                    'cleanup',
                    ['mode' => 'refund', 'retire_cloud' => $retire],
                    $host,
                    $retire['carrier_id'],
                    $op->id
                );
                $this->markVersion($carrier, $p['installed_version'] ?? null);
                $this->finish($op, 'succeeded', null, ['installed_version' => $p['installed_version'] ?? null, 'public_check' => 'unverified', 'children' => [$child]]);
            });
        }
    }

    private function prepareCarrier(object $op, object $host, array $p): object
    {
        $spec = $p['carrier'];
        $checkpoint = ($p['provider_checkpoint'] ?? []) + ['operation_id' => $op->id, 'step' => $op->step, 'remark' => 'xboard-'.$op->id];
        $opBefore = $op->step;
        $prepared = $this->provisioner->prepare($spec, $checkpoint, function (string $vmId, string $remark, string $planId) use (&$op, $host, $p) {
            $op = DB::transaction(function () use ($op, $host, $p, $vmId, $remark, $planId) {
                if ($op->step === 'cloud_verify') {
                    $carrier = Locations::carrierRow($op->instance_id);
                    if ($carrier->provider_vm_id !== $vmId || $carrier->lifecycle !== 'candidate') {
                        throw new Failure('云承载身份已变化', 409, 'CARRIER_CHANGED');
                    }
                    return $op;
                }
                $id = bin2hex(random_bytes(16));
                Instances::table()->insert([
                    'id' => $id, 'host_id' => $host->id, 'name' => $host->name, 'source' => 'narwhal',
                    'lifecycle' => 'candidate', 'provider_vm_id' => $vmId, 'address' => '', 'port' => 0,
                    'fingerprint' => '', 'entry_mode' => 'provider', 'ip_status' => 'pending', 'created_at' => time(),
                    'snapshot' => Store::pack(['provider_order' => ['remark' => $remark, 'plan_id' => $planId]]),
                ]);
                return $this->checkpoint($op, $p, 'cloud_verify', ['instance_id' => $id]);
            });
        });
        if (!isset($prepared['ssh'])) {
            $p['provider_checkpoint'] = $prepared['checkpoint'] ?? $prepared;
            $step = $prepared['step'] ?? $p['provider_checkpoint']['step'] ?? 'purchase_reconciling';
            $op = $this->checkpoint($op, $p, $step);
            if ($step === 'purchase_submitting' && !in_array($opBefore, ['purchase_submitting', 'purchase_reconciling'], true)) {
                $this->provisioner->submitPurchase($spec, $p['provider_checkpoint']);
                $p['provider_checkpoint']['step'] = 'purchase_reconciling';
                $op = $this->checkpoint($op, $p, 'purchase_reconciling');
            }
            $this->wait($op);
            return $op;
        }
        Locations::available($host, (int) $op->expected_revision, $op->lease);
        return DB::transaction(function () use ($op, $host, $p, $prepared, $spec) {
            $connection = $prepared['ssh'];
            $endpoint = hash('sha256', $connection['host'].':'.$connection['port']);
            if (Hosts::table()->where('endpoint', $endpoint)->exists() || Instances::table()->where('address', $connection['host'])->where('port', $connection['port'])->when($op->instance_id, fn ($q) => $q->where('id', '!=', $op->instance_id))->whereIn('lifecycle', ['active', 'candidate', 'retained'])->exists()) {
                throw new Failure('SSH 端点仍由其他承载机管理', 409, 'ENDPOINT_IN_USE');
            }
            $id = $op->instance_id ?? bin2hex(random_bytes(16));
            $machine = ServerMachine::create(['name' => $host->name, 'token' => ServerMachine::generateToken(), 'is_active' => true, 'notes' => 'ServerManager / '.$id]);
            Instances::table()->updateOrInsert(['id' => $id], [
                'host_id' => $host->id, 'name' => $host->name, 'source' => $spec['source'],
                'lifecycle' => 'candidate', 'native_machine_id' => $machine->id, 'provider_vm_id' => $prepared['provider_vm_id'] ?? null,
                'connection' => Store::pack($connection), 'address' => $connection['host'], 'port' => $connection['port'],
                'fingerprint' => $prepared['fingerprint'], 'entry_mode' => $spec['entry_mode'] ?? 'provider',
                'entry_address' => $prepared['entry_address'], 'pinned_address' => $spec['pinned_address'] ?? null,
                'ip_status' => 'ok', 'next_ip_check_at' => time() + 300, 'created_at' => time(),
            ]);
            unset($p['carrier']['connection'], $p['provider_checkpoint']);
            return $this->checkpoint($op, $p, 'mapping', ['instance_id' => $id]);
        });
    }

    private function useRemote(object $carrier, object $op, callable $run): mixed
    {
        $remote = $this->remote ?? app(Ssh::class);
        try {
            $remote->connect(Store::unpack($carrier->connection), $carrier->fingerprint);
            $info = $remote->inspect($op->host_id);
            if ((!empty($info['instance']) || ($info['binary'] ?? '0') === '1' || ($info['running'] ?? '0') === '1')
                && ($info['instance'] ?? '') !== $carrier->id) {
                throw new Failure('远端安装身份不匹配', 409, 'REMOTE_IDENTITY_CHANGED');
            }
            $remote->acquire($op->host_id, $op->lease);
            try {
                $lockedInfo = $remote->inspect($op->host_id);
                if ((!empty($lockedInfo['instance']) || ($lockedInfo['binary'] ?? '0') === '1' || ($lockedInfo['running'] ?? '0') === '1')
                    && ($lockedInfo['instance'] ?? '') !== $carrier->id) {
                    throw new Failure('远端安装身份不匹配', 409, 'REMOTE_IDENTITY_CHANGED');
                }
                return $run($remote, $lockedInfo);
            } finally {
                $remote->release($op->host_id, $op->lease);
            }
        } finally {
            $remote->disconnect();
        }
    }

    private function artifact(string $arch): array
    {
        return $this->binary ? ($this->binary)($arch) : Binaries::get($arch);
    }

    private function install(object $op, object $carrier, array $profile, bool $upgrade): array
    {
        $machine = ServerMachine::findOrFail($carrier->native_machine_id);
        return $this->useRemote($carrier, $op, function (Remote $remote, array $info) use ($op, $carrier, $machine, $profile, $upgrade) {
            $arch = $info['arch'] ?? '';
            if ($op->parent_id) {
                $release = Store::unpack(self::row($op->parent_id)->payload)['release'] ?? [];
                $artifact = $release[$arch] ?? throw new Failure('批次没有此架构的已校验程序', 409, 'RELEASE_CHANGED');
                if (!$this->binary && (!is_file($artifact['path']) || !hash_equals($artifact['sha256'], hash_file('sha256', $artifact['path'])))) {
                    throw new Failure('批次程序缓存已丢失或损坏', 409, 'RELEASE_CHANGED');
                }
            } else {
                $artifact = $this->artifact($arch);
            }
            if ($upgrade && !$machine->fresh()?->is_active) {
                throw new Failure('原生 Machine 已停用', 409, 'MACHINE_DISABLED');
            }
            $uploaded = false;
            try {
                if (($info['pending_upgrade'] ?? '0') === '1') {
                    $remote->rollback($op->host_id, $op->lease);
                    $info = $remote->inspect($op->host_id);
                }
                if (($info['binary_sha256'] ?? '') !== $artifact['sha256'] || ($info['binary'] ?? '0') !== '1') {
                    $uploaded = true;
                    $remote->upload($op->host_id, $op->lease, $artifact);
                }
                $out = $remote->apply(
                    $op->host_id,
                    $op->lease,
                    $profile + ['_instance' => $carrier->id, '_debug' => false],
                    (int) $machine->id,
                    $machine->token,
                    Settings::panel(),
                    $uploaded || $upgrade
                );
                if (($out['running'] ?? '0') !== '1') {
                    throw new Failure('节点进程未正常启动', 502, 'PROCESS_NOT_RUNNING');
                }
                if ($uploaded && !$upgrade) {
                    $remote->commit($op->host_id, $op->lease);
                }
                return ['version' => $artifact['version'], 'uploaded' => $uploaded, 'profile_hash' => $out['profile_revision'] ?? null];
            } catch (\Throwable $e) {
                if ($uploaded) {
                    $remote->rollback($op->host_id, $op->lease);
                }
                throw $e;
            }
        });
    }

    private function listeners(object $carrier, string $hostId, bool $servingOnly = false): bool
    {
        $listeners = [];
        foreach (Locations::nodes(Locations::row($hostId)) as $node) {
            if ($node->enabled && (!$servingOnly || ServerService::getAvailableUsers($node)->isNotEmpty())) {
                foreach (Locations::transports($node->type, (array) $node->protocol_settings) as $transport) {
                    $listeners[] = ['transport' => $transport, 'guest_port' => (int) $node->server_port];
                }
            }
        }
        if (!$listeners) {
            return true;
        }
        $remote = $this->remote ?? app(Ssh::class);
        try {
            $remote->connect(Store::unpack($carrier->connection), $carrier->fingerprint);
            $info = $remote->inspect($hostId);
            if (($info['instance'] ?? '') !== $carrier->id) {
                throw new Failure('远端安装身份不匹配', 409, 'REMOTE_IDENTITY_CHANGED');
            }
            $status = $remote->verifyListeners($hostId, $listeners);
            return count($status) === count($listeners) && !array_filter($status, fn ($item) => ($item['listening'] ?? false) !== true);
        } finally {
            $remote->disconnect();
        }
    }

    private function markVersion(object $carrier, ?string $version): void
    {
        $meta = Store::unpack($carrier->snapshot);
        $meta['installed_version'] = $version ?? $meta['installed_version'] ?? null;
        $meta['public_check'] = 'unverified';
        Instances::table()->where('id', $carrier->id)->update(['snapshot' => Store::pack($meta)]);
    }

    private function runtimeCarrier(object $host, string $id): object
    {
        $carrier = Locations::carrierRow($id);
        if ($host->desired !== 'managed' || $host->instance_id !== $id || $carrier->host_id !== $host->id ||
            $carrier->lifecycle !== 'active' || !$host->machine_id || (int) $host->machine_id !== (int) $carrier->native_machine_id) {
            throw new Failure('运行模板只能应用到位置当前启用的承载机', 409, 'CARRIER_CHANGED');
        }
        if (!ServerMachine::find($host->machine_id)?->is_active) {
            throw new Failure('原生 Machine 已停用', 409, 'MACHINE_DISABLED');
        }
        return $carrier;
    }

    private function profileAction(object $op, object $carrier, string $action): array
    {
        return $this->useRemote($carrier, $op, function (Remote $remote, array $info) use ($op, $carrier, $action) {
            if (($info['instance'] ?? '') !== $carrier->id || ($info['binary'] ?? '0') !== '1') {
                throw new Failure('无法核实已有承载的运行实例与程序', 409, 'REMOTE_IDENTITY_CHANGED');
            }
            return $remote->profileAction($op->host_id, $op->lease, $op->id, $action);
        });
    }

    private function verifyProfileFiles(object $op, object $carrier, ?string $hash, ?string $processHash, string $action, bool $restored = false): void
    {
        $status = $this->profileAction($op, $carrier, $action);
        if (!$hash || !preg_match('/^[a-f0-9]{64}$/D', $hash) || ($status['running'] ?? '0') !== '1' || ($status['config_hash'] ?? null) !== $hash
            || ($processHash !== null && ($status['process_hash'] ?? null) !== $processHash)
            || (!$restored && ($status['config_revision'] ?? null) !== $hash)) {
            throw new Failure('承载进程或运行配置摘要未通过核验', 409, 'RUNTIME_CONFIG_UNVERIFIED');
        }
    }

    private function validateRuntimeNodes(object $host, array $profile, bool $lock = false): void
    {
        foreach (Locations::memberSnapshot($host, $lock) as $node) {
            if ($node['enabled']) {
                Profiles::checkNode($node, $profile['kernel']);
            }
        }
    }

    /** Called inside the acceptance transaction, after terminal validation and before releasing the location. */
    private function persistProfile(object $op, object $carrier, array $choice): void
    {
        $host = Locations::row($op->host_id, true);
        Locations::available($host, (int) $op->expected_revision, $op->lease);
        $this->runtimeCarrier($host, $carrier->id);
        $choice = Profiles::resolve($choice, true);
        $this->validateRuntimeNodes($host, $choice['profile'], true);
        $key = 'runtime-template:'.$host->id;
        if (json_decode($host->profile, true) !== $choice['profile'] || Store::read($key) !== $choice) {
            Hosts::table()->where('id', $host->id)->update(['profile' => json_encode($choice['profile']),
                'revision' => $host->revision + 1, 'generation' => $host->generation + 1, 'next_check_at' => 0, 'updated_at' => time()]);
            Store::put($key, $choice);
        }
    }

    private function runtimeProfile(object $op, object $host, array $p): void
    {
        $carrier = $this->runtimeCarrier($host, $op->instance_id);
        $choice = $p['runtime_choice'];
        if ($op->step === 'queued') {
            Profiles::resolve($choice);
            $this->validateRuntimeNodes($host, $choice['profile']);
            $old = json_decode($host->profile, true);
            if (array_diff_assoc(array_diff_key($choice['profile'], ['check_minutes' => true]), $old) === []) {
                DB::transaction(function () use ($op, $carrier, $choice) {
                    $this->persistProfile($op, $carrier, $choice);
                    $this->finish($op, 'succeeded');
                });
                return;
            }
            $op = $this->checkpoint($op, $p, 'profile_backup');
        }
        if ($op->step === 'profile_backup') {
            $backup = $this->profileAction($op, $carrier, 'prepare');
            $p['original_hash'] = $backup['original_hash'] ?? '';
            $p['original_process_hash'] = $backup['original_process_hash'] ?? null;
            if (!preg_match('/^[a-f0-9]{64}$/D', $p['original_hash']) || (($backup['running'] ?? '0') === '1'
                && !preg_match('/^[a-f0-9]{64}$/D', $p['original_process_hash'] ?? ''))) {
                throw new Failure('没有可核实的运行配置备份', 409, 'RUNTIME_CONFIG_UNVERIFIED');
            }
            $p['started_at'] = time();
            $op = $this->checkpoint($op, $p, 'profile_apply');
        }
        if ($op->step === 'profile_apply') {
            Profiles::resolve($choice);
            $machine = ServerMachine::findOrFail($host->machine_id);
            $out = $this->useRemote($carrier, $op, function (Remote $remote, array $info) use ($op, $host, $carrier, $choice, $machine) {
                if (($info['instance'] ?? '') !== $carrier->id || ($info['binary'] ?? '0') !== '1' || ($info['pending_upgrade'] ?? '0') === '1') {
                    throw new Failure('运行实例、程序或待处理升级已改变', 409, 'REMOTE_IDENTITY_CHANGED');
                }
                $remote->profileAction($host->id, $op->lease, $op->id, 'verify');
                return $remote->apply(
                    $host->id,
                    $op->lease,
                    $choice['profile'] + ['_instance' => $carrier->id, '_debug' => $host->debug_until > time()],
                    (int) $machine->id,
                    $machine->token,
                    Settings::panel(),
                    false
                );
            });
            $p['profile_hash'] = $out['profile_revision'] ?? null;
            $op = $this->checkpoint($op, $p, 'profile_verify');
        }
        if ($op->step === 'profile_rollback') {
            $p['started_at'] = time();
            $this->verifyProfileFiles($op, $carrier, $p['original_hash'], $p['original_process_hash'] ?? null, 'restore', true);
            $op = $this->checkpoint($op, $p, 'profile_restore_verify');
        }
        if (in_array($op->step, ['profile_verify', 'profile_restore_verify'], true)) {
            $restored = $op->step === 'profile_restore_verify';
            $processHash = $restored ? ($p['original_process_hash'] ?? null) : Profiles::processHash($choice['profile']);
            $this->verifyProfileFiles($op, $carrier, $restored ? $p['original_hash'] : $p['profile_hash'], $processHash, 'verify', $restored);
            $machine = ServerMachine::find($carrier->native_machine_id);
            $fresh = Worker::fresh($machine) && (int) $machine->last_seen_at > $p['started_at'];
            if (!$fresh || !$this->listeners($carrier, $host->id, servingOnly: true)) {
                if (time() <= $p['started_at'] + Worker::grace()) {
                    $this->wait($op);
                    return;
                }
                throw new Failure('运行模板心跳或监听验收未通过', 409, $restored ? 'RUNTIME_ROLLBACK_FAILED' : ($fresh ? 'LISTENERS_UNVERIFIED' : 'HEARTBEAT_TIMEOUT'));
            }
            $op = DB::transaction(function () use ($restored, $op, $carrier, $choice, $p) {
                if (!$restored) {
                    $this->persistProfile($op, $carrier, $choice);
                }
                return $this->checkpoint($op, $p, 'profile_commit');
            });
        }
        if ($op->step === 'profile_commit') {
            $this->profileAction($op, $carrier, 'commit');
            $failed = $p['failure'] ?? null;
            $this->finish($op, $failed === null ? 'succeeded' : 'rolled_back', $failed, $failed ? ['rollback' => true] : []);
        }
    }

    private function upgrade(object $op, object $host, array $p): void
    {
        $carrier = Locations::carrierRow($op->instance_id);
        if ($op->step === 'queued') {
            if (!ServerMachine::find($carrier->native_machine_id)?->is_active) {
                $this->finish($op, 'skipped', 'MACHINE_DISABLED');
                return;
            }
            $p['started_at'] = time();
            $p += $this->install($op, $carrier, json_decode($host->profile, true, 64, JSON_THROW_ON_ERROR), true);
            $op = $this->checkpoint($op, $p, 'upgrade_verify');
        }
        $machine = ServerMachine::find($carrier->native_machine_id);
        try {
            $healthy = $machine?->is_active && Worker::fresh($machine) && (int) $machine->last_seen_at > $p['started_at']
                && $this->listeners($carrier, $op->host_id);
        } catch (\Throwable) {
            $healthy = false;
        }
        if (!$healthy && $machine?->is_active && time() <= $p['started_at'] + Worker::grace()) {
            $this->wait($op);
            return;
        }
        $rolledBack = false;
        if (!empty($p['uploaded'])) {
            $out = $this->useRemote($carrier, $op, fn (Remote $remote) => $healthy
                ? $remote->commit($op->host_id, $op->lease) : $remote->rollback($op->host_id, $op->lease));
            $rolledBack = ($out['rolled_back'] ?? '0') === '1' && ($out['running'] ?? '0') === '1';
        }
        if (!$healthy) {
            $this->finish($op, $rolledBack ? 'rolled_back' : 'failed', $machine?->is_active ? 'HEARTBEAT_TIMEOUT' : 'MACHINE_DISABLED', ['rollback' => $rolledBack]);
            return;
        }
        $this->markVersion($carrier, $p['version']);
        $this->finish($op, 'succeeded', null, ['installed_version' => $p['version'], 'public_check' => 'unverified']);
    }

    private function maintenance(object $op, object $host, array $p): void
    {
        $carrier = Locations::carrierRow($op->instance_id);
        if ($op->kind === 'cleanup') {
            if ($carrier->lifecycle === 'archived') {
                throw new Failure('承载机已归档', 409, 'CARRIER_CHANGED');
            }
            $endpoint = hash('sha256', $carrier->address.':'.$carrier->port);
            if (Hosts::table()->where('endpoint', $endpoint)->exists()) {
                throw new Failure('不能清理当前正在使用的端点', 409, 'ACTIVE_CARRIER');
            }
            if ($carrier->id === $host->instance_id || $carrier->lifecycle === 'active') {
                throw new Failure('不能清理当前承载机', 409, 'ACTIVE_CARRIER');
            }
            $automatic = $op->parent_id !== null;
            if ($automatic) {
                $this->assertRetiredCloud($op, $host, $carrier, $p);
            }
            if ($op->step === 'refund_submitting') {
                if (!$this->provisioner->refundReconciled($carrier)) {
                    throw new Failure('退款结果待人工核对', 409, 'REFUND_UNCERTAIN');
                }
                $this->finishCleanup($op, $carrier, 'archived');
                return;
            }
            if ($p['mode'] === 'refund') {
                $allowZero = $automatic && isset($p['retire_cloud']['rebind']) && ($p['retire_cloud']['allow_zero'] ?? false) === true;
                if ($automatic) {
                    $this->provisioner->checkRetirement($carrier, $allowZero);
                } else {
                    $this->provisioner->checkRefund($carrier);
                }
                if ($automatic && $op->step === 'queued') {
                    $this->provisioner->cleanup($carrier, 'remove_install');
                    $op = $this->checkpoint($op, $p, 'uninstalled');
                    $this->provisioner->checkRetirement($carrier, $allowZero);
                }
                if ($automatic && isset($p['retire_cloud']['rebind'])) {
                    $host = Locations::row($op->host_id);
                    Locations::available($host, null, $op->lease);
                    $carrier = Locations::carrierRow($op->instance_id);
                    $this->assertRetiredCloud($op, $host, $carrier, $p);
                }
                // Network checks can outlive the current assignment. Re-read and lock it at the point of commitment.
                $op = DB::transaction(function () use ($op, $p, $carrier, $automatic) {
                    $host = Locations::row($op->host_id, true);
                    Locations::available($host, null, $op->lease);
                    $target = Instances::table()->where('id', $carrier->id)->lockForUpdate()->first();
                    if (!$target || $target->host_id !== $host->id || $target->source !== 'narwhal'
                        || $target->lifecycle !== $carrier->lifecycle || $target->id === $host->instance_id
                        || Locations::cloudIdentity($target) !== Locations::cloudIdentity($carrier)) {
                        throw new Failure('待删除的云实例已改变', 409, 'RETIREMENT_BLOCKED');
                    }
                    if ($automatic) {
                        $this->retirementAssignment($op, $host, $target, $p, true);
                    }
                    return $this->checkpoint($op, $p, 'refund_submitting');
                });
            }
            $this->provisioner->cleanup($carrier, $p['mode']);
            $this->finishCleanup($op, $carrier, $p['mode'] === 'remove_install' && $carrier->source === 'narwhal' ? 'retained' : 'archived');
            return;
        } elseif ($op->kind === 'trust') {
            if (!hash_equals($p['fingerprint'], Ssh::probe($carrier->address, $carrier->port))) {
                throw new Failure('指纹仍不一致', 409, 'HOST_KEY_CHANGED');
            }
            DB::transaction(function () use ($carrier, $host, $p) {
                Instances::table()->where('id', $carrier->id)->update(['fingerprint' => $p['fingerprint']]);
                if ($host->instance_id === $carrier->id) {
                    Hosts::table()->where('id', $host->id)->update(['fingerprint' => $p['fingerprint'], 'observed_fingerprint' => null,
                        'next_check_at' => 0, 'revision' => $host->revision + 1]);
                }
            });
        } else {
            $candidate = clone $carrier;
            $candidate->entry_mode = $p['entry_mode'];
            $candidate->pinned_address = $p['pinned_address'] ?? null;
            $entry = $this->provisioner->entry($candidate, true);
            app(CarrierAddresses::class)->apply($carrier->id, $entry['entry_address'], (int) $host->revision, $op->lease, $candidate);
        }
        $this->finish($op, 'succeeded');
    }

    private function assertRetiredCloud(object $op, object $host, object $carrier, array $p): void
    {
        $new = $this->retirementAssignment($op, $host, $carrier, $p);
        if (!$new) {
            return;
        }
        if (!$this->listeners($new, $host->id, servingOnly: true)) {
            throw new Failure('接管承载监听异常', 409, 'RETIREMENT_BLOCKED');
        }
        if (isset($p['retire_cloud']['rebind'])) {
            $this->provisioner->checkRetained($new);
        }
    }

    private function retirementAssignment(object $op, object $host, object $carrier, array $p, bool $lock = false): ?object
    {
        $switch = self::row($op->parent_id);
        $retired = $p['retire_cloud'];
        if ($switch->kind !== 'switch' || $switch->state !== 'succeeded' || $switch->host_id !== $host->id
            || $switch->instance_id === $carrier->id || $carrier->host_id !== $host->id
            || $carrier->lifecycle !== 'retained' || $carrier->id !== $retired['carrier_id']
            || $carrier->source !== 'narwhal' || !$retired['vm_id'] || $carrier->provider_vm_id !== $retired['vm_id']
            || Instances::table()->where('provider_vm_id', $retired['vm_id'])->where('id', '!=', $carrier->id)->exists()
            || Hosts::table()->where('instance_id', $carrier->id)->exists()
            || ($carrier->native_machine_id && Server::where('machine_id', $carrier->native_machine_id)->exists())) {
            throw new Failure('旧承载或云实例身份无法核对', 409, 'RETIREMENT_BLOCKED');
        }
        $order = Store::unpack($carrier->snapshot)['provider_order'] ?? null;
        if (!$order || empty($order['remark']) || empty($order['plan_id']) || $order !== $retired['order']) {
            throw new Failure('缺少可复核的旧云实例订单', 409, 'REFUND_IDENTITY_CHANGED');
        }
        // Once deletion was submitted, retries only reconcile the exact old VM.
        if ($op->step === 'refund_submitting') {
            return null;
        }
        $new = Instances::table()->where('id', $switch->instance_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $machine = ServerMachine::whereKey($host->machine_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $expectedNodes = self::present($switch)['result']['node_ids'];
        if (!$new || $host->desired !== 'managed' || $host->instance_id !== $new->id || $new->lifecycle !== 'active' || $new->host_id !== $host->id
            || (isset($retired['generation']) && (int) $host->generation !== $retired['generation'])
            || (int) $new->native_machine_id !== (int) $host->machine_id || !$machine?->is_active || !Worker::fresh($machine)
            || array_diff($expectedNodes, Locations::nodes($host, $lock)->modelKeys())) {
            throw new Failure('接管新机已变化或心跳过期', 409, 'RETIREMENT_BLOCKED');
        }
        if (isset($retired['rebind'])) {
            if (Locations::cloudIdentity($new) !== $retired['rebind'] || $machine->notes !== 'ServerManager / '.$new->id) {
                throw new Failure('接管旧机的身份已变化，已停止清理', 409, 'RETIREMENT_BLOCKED');
            }
        }
        if (self::unsettledOrders()->where('instance_id', $carrier->id)->where('id', '!=', $op->id)->where('step', 'refund_submitting')->exists()) {
            throw new Failure('已有未确认的退款操作', 409, 'REFUND_UNCERTAIN');
        }
        return $new;
    }

    private function finishCleanup(object $op, object $carrier, string $lifecycle): void
    {
        DB::transaction(function () use ($op, $carrier, $lifecycle) {
            Instances::table()->where('id', $carrier->id)->update(['lifecycle' => $lifecycle, 'ended_at' => time()]);
            $this->finish($op, 'succeeded');
        });
    }
}
