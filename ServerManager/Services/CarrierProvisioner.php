<?php

namespace Plugin\ServerManager\Services;

use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Plugin\ServerManager\Providers\NarwhalClient;
use Plugin\ServerManager\Transport\Remote;
use Plugin\ServerManager\Transport\Ssh;

/**
 * The caller owns the operation lease, location lock and location state.
 * Initial prepare($spec, ['operation_id' => $id]) returns a Narwhal checkpoint
 * {step: purchase_submitting, remark, plan_id}. Persist it before invoking
 * submitPurchase($spec, $checkpoint), exactly once in that same worker. On
 * resume, prepare($spec, $checkpoint) only reconciles; never resubmit after a
 * crash, timeout or empty lookup. Completed prepare returns
 * {ssh, fingerprint, entry_address, provider_vm_id}; encrypt ssh at rest and
 * audit initial provider trust. entry returns {entry_address}.
 * ensureForwards accepts [{transport, guest_port, host_port?}] and returns
 * [{transport, guest_port, host_port, entry_address}]. Cleanup is separate.
 */
class CarrierProvisioner
{
    public function __construct(
        private readonly NarwhalClient $narwhal = new NarwhalClient(),
        private readonly ?Remote $remote = null,
        private readonly ?\Closure $probe = null,
    ) {
    }

    /** For a cloud candidate, persist the returned step before attempting a purchase. */
    public function prepare(array $spec, array $checkpoint, ?callable $identified = null): array
    {
        if (($spec['source'] ?? null) === 'manual') {
            $ssh = $spec['connection'] ?? [];
            $ssh['host'] = self::address($ssh['host'] ?? null);
            $ssh['port'] = $this->port($ssh['port'] ?? 22);
            $fingerprint = self::fingerprint($spec['fingerprint'] ?? null);
            $mode = $spec['entry_mode'] ?? null;
            $entry = match ($mode) {
                'pinned' => self::address($spec['pinned_address'] ?? null),
                'ssh_egress' => $this->remoteAddress($ssh, $fingerprint, prepareDependencies: true),
                default => throw new Failure('请指定有效的自有机入口模式', 422, 'ENTRY_MODE_INVALID'),
            };

            return ['ssh' => $ssh, 'fingerprint' => $fingerprint, 'entry_address' => $entry, 'provider_vm_id' => null];
        }
        if (($spec['source'] ?? null) !== 'narwhal' || ($spec['confirm_purchase'] ?? null) !== true) {
            throw new Failure('创建云承载前必须确认套餐报价', 422, 'PURCHASE_CONFIRM_REQUIRED');
        }
        $planId = (string) ($spec['plan_id'] ?? '');
        $remark = $checkpoint['remark'] ?? ('xboard-'.($checkpoint['operation_id'] ?? ''));
        if (! is_string($remark) || ! preg_match('/\Axboard-[a-zA-Z0-9_-]{1,64}\z/', $remark)
            || (isset($checkpoint['plan_id']) && $checkpoint['plan_id'] !== $planId)) {
            throw new Failure('云订单缺少稳定标识或套餐不匹配', 409, 'PURCHASE_UNCERTAIN');
        }
        $step = $checkpoint['step'] ?? 'prepare';
        if ($step === 'prepare') {
            if ($remark !== 'xboard-'.($checkpoint['operation_id'] ?? '')) {
                throw new Failure('云订单缺少稳定操作 ID', 409, 'PURCHASE_UNCERTAIN');
            }
            $this->checkQuote($spec);

            $pending = ['step' => 'purchase_submitting', 'remark' => $remark, 'plan_id' => $planId];
            if (isset($spec['quote']['coupon_code'])) {
                $pending['coupon_code'] = $spec['quote']['coupon_code'];
            }
            return $pending;
        }
        if (! in_array($step, ['purchase_submitting', 'purchase_reconciling', 'cloud_verify', 'reconcile'], true)) {
            throw new Failure('云订单步骤无法核验', 409, 'PURCHASE_UNCERTAIN');
        }
        $matches = $this->narwhal->findByRemark($remark);
        if (count($matches) !== 1) {
            throw new Failure(count($matches) ? '多个云实例匹配该订单备注，需人工核验' : '尚未找到云订单，稍后仅对账，不会再次下单', 409, count($matches) ? 'PURCHASE_AMBIGUOUS' : 'PURCHASE_UNCERTAIN');
        }
        $vm = $this->narwhal->vm($matches[0]['id']);
        if ($vm['remark'] !== $remark || $vm['plan_id'] !== $planId || $vm['auto_renew'] !== false) {
            throw new Failure('订单归属、套餐或续费状态未通过核验', 409, 'PURCHASE_UNCERTAIN');
        }
        if ($vm['status'] !== 'running') {
            throw new Failure('云实例尚未就绪，稍后仅对账', 409, 'PURCHASE_UNCERTAIN');
        }
        if ($identified !== null) {
            $identified($vm['id'], $remark, $planId);
        }
        $entry = self::address($vm['entry_address']);
        $sshMappings = array_values(array_filter($this->narwhal->forwards($vm['id']), fn (array $row) => $row['transport'] === 'tcp' && $row['guest_port'] === 22));
        if (count($sshMappings) !== 1 || ($vm['ssh_port'] && $vm['ssh_port'] !== $sshMappings[0]['host_port'])) {
            throw new Failure('未能核验该云实例专属 SSH 转发', 502, 'CARRIER_SSH_UNVERIFIED');
        }
        $port = $sshMappings[0]['host_port'];
        $ssh = ['host' => $entry, 'port' => $port] + $vm['credentials'];
        if ($ssh['username'] === '' || $ssh['password'] === '') {
            throw new Failure('云实例详情尚未提供 SSH 凭据', 502, 'CARRIER_SSH_UNVERIFIED');
        }
        $seen = $this->probe ? ($this->probe)($entry, $port) : Ssh::probe($entry, $port);
        $fingerprint = self::fingerprint($seen);
        if ($vm['fingerprint'] !== '' && ! hash_equals(self::fingerprint($vm['fingerprint']), $fingerprint)) {
            throw new Failure('云实例 SSH 指纹与供应商返回值不一致', 409, 'HOST_KEY_CHANGED');
        }

        return ['ssh' => $ssh, 'fingerprint' => $fingerprint, 'entry_address' => $entry, 'provider_vm_id' => $vm['id']];
    }

    /** Invoke only immediately after a successful transition to the durable submitting step. */
    public function submitPurchase(array $spec, array $checkpoint): void
    {
        $remark = $checkpoint['remark'] ?? null;
        if (($spec['source'] ?? null) !== 'narwhal' || ($spec['confirm_purchase'] ?? null) !== true
            || ($checkpoint['step'] ?? null) !== 'purchase_submitting'
            || ($checkpoint['plan_id'] ?? null) !== ($spec['plan_id'] ?? null)
            || ($checkpoint['coupon_code'] ?? null) !== ($spec['quote']['coupon_code'] ?? null)
            || ! is_string($remark) || ! preg_match('/\Axboard-[a-zA-Z0-9_-]{1,64}\z/', $remark)) {
            throw new Failure('云订单尚未完成确认与持久化', 409, 'PURCHASE_UNCERTAIN');
        }
        $this->narwhal->purchase($checkpoint['plan_id'], $remark, $checkpoint['coupon_code'] ?? null);
    }

    private function checkQuote(array $spec): void
    {
        $quote = $spec['quote'] ?? [];
        $current = $this->narwhal->quote((string) ($spec['plan_id'] ?? ''), $quote['coupon_code'] ?? null);
        $price = $quote['price'] ?? null;
        if (! is_string($price) || ! BigDecimal::of($current['price'])->isEqualTo($price)
            || ($quote['currency'] ?? null) !== $current['currency'] || ($quote['allow_full_refund'] ?? null) !== $current['allow_full_refund']
            || (isset($current['original_price']) && (! is_string($quote['original_price'] ?? null)
                || ! BigDecimal::of($current['original_price'])->isEqualTo($quote['original_price'])))) {
            throw new Failure('云套餐或优惠报价发生变化，请重新确认', 409, 'PLAN_CHANGED');
        }
    }

    public function entry(object $carrier, bool $prepareDependencies = false): array
    {
        if ($carrier->source === 'narwhal') {
            $vm = $this->narwhal->vm($carrier->provider_vm_id);
            $address = self::address($vm['entry_address']);
            $live = $this->narwhal->forwards($carrier->provider_vm_id);
            $connection = Store::unpack($carrier->connection);
            if (! $this->matchesOrder($carrier, $vm, $live)
                || ! in_array(['transport' => 'tcp', 'guest_port' => 22, 'host_port' => (int) ($connection['port'] ?? 0)], $live, true)) {
                throw new Failure('云端实例归属或 SSH 转发未能核验，保留原公网入口', 409, 'PORT_UNAVAILABLE');
            }
            $this->verifyRegisteredForwards($carrier, $live);
        } else {
            $address = $carrier->entry_mode === 'pinned'
                ? self::address($carrier->pinned_address)
                : $this->remoteAddress(Store::unpack($carrier->connection), $carrier->fingerprint, $prepareDependencies);
        }

        return ['entry_address' => $address];
    }

    private function verifyRegisteredForwards(object $carrier, array $live, array $pending = []): void
    {
        foreach ($this->forwardTable()->where('instance_id', $carrier->id)->whereIn('state', ['active', 'unknown', 'reserved', 'submitting', 'removing'])->get() as $row) {
            // During mapping, ensureForwards must reconcile a lost response before the strict install check.
            if ($row->state !== 'active' && isset($pending[$row->transport][(int) $row->guest_port])) {
                continue;
            }
            if ($row->state !== 'active' || ! in_array($this->mapping($row), $live, true)) {
                throw new Failure('云端既有转发未能通过核验，保留原公网入口', 409, 'PORT_UNAVAILABLE');
            }
        }
    }

    public function checkRetained(object $carrier, array $mappingRequirements = []): void
    {
        $order = Store::unpack($carrier->snapshot)['provider_order'] ?? null;
        if ($carrier->source !== 'narwhal' || !in_array($carrier->lifecycle, ['retained', 'active'], true)
            || !$carrier->provider_vm_id || empty($order['remark']) || empty($order['plan_id'])) {
            throw new Failure('缺少可复核的旧机订单', 409, 'RETAINED_UNAVAILABLE');
        }
        $vm = $this->narwhal->vm($carrier->provider_vm_id);
        if ($vm['status'] !== 'running' || !$this->matchesOrder($carrier, $vm)
            || self::address($vm['entry_address']) !== $carrier->entry_address) {
            throw new Failure('旧机运行状态、订单或入口不匹配', 409, 'RETAINED_UNAVAILABLE');
        }
        $live = $this->narwhal->forwards($vm['id']);
        if (!self::matchesCloudSsh($carrier, $vm, $live)) {
            throw new Failure('旧机 SSH 入口或指纹不符', 409, 'RETAINED_UNAVAILABLE');
        }
        $pending = [];
        foreach ($mappingRequirements as $requirement) {
            $pending[$requirement['transport']][$requirement['guest_port']] = true;
        }
        $this->verifyRegisteredForwards($carrier, $live, $pending);
    }

    public function ensureForwards(object $carrier, array $requirements): array
    {
        $groups = [];
        $address = self::address($carrier->entry_address);
        foreach ($requirements as $requirement) {
            $transport = $requirement['transport'] ?? null;
            if (! in_array($transport, ['tcp', 'udp'], true)) {
                throw new Failure('必须明确指定 TCP 或 UDP 转发协议', 422, 'PORT_INVALID');
            }
            $guest = $this->port($requirement['guest_port'] ?? null);
            $hint = $this->port($requirement['host_port'] ?? $guest);
            $groups[$guest][$transport] = $hint;
        }
        if (! $groups || count($groups) > 120) {
            if ($groups) {
                throw new Failure('转发需求数量超限', 422, 'PORT_INVALID');
            }

            return [];
        }
        if ($carrier->source !== 'narwhal') {
            $rows = [];
            foreach ($groups as $guest => $transports) {
                foreach ($transports as $transport => $hint) {
                    $rows[] = ['transport' => $transport, 'guest_port' => $guest, 'host_port' => $hint, 'entry_address' => $address];
                }
            }

            return $rows;
        }
        if (isset($groups[22]['tcp'])) {
            throw new Failure('TCP 22 已保留给云实例的 SSH 管理连接', 422, 'PORT_INVALID');
        }
        $live = $this->narwhal->forwards($carrier->provider_vm_id);
        $needed = 0;
        foreach ($groups as $guest => $transports) {
            foreach (array_keys($transports) as $transport) {
                if (!array_filter($live, fn ($row) => $row['guest_port'] === $guest && $row['transport'] === $transport)) {
                    $needed++;
                }
            }
        }
        $free = max(0, 20 - count($live));
        if ($needed > $free) {
            throw new Failure("端口配额不足：需新增 {$needed} 条，剩余 {$free} 条（每台最多 20 条，含 SSH）", 422, 'PORT_QUOTA');
        }
        $rows = [];
        foreach ($groups as $guest => $transports) {
            $existing = array_values(array_unique(array_column(array_filter($live, fn (array $row) => $row['guest_port'] === $guest && isset($transports[$row['transport']])), 'host_port')));
            if (count($existing) > 1) {
                throw new Failure('同一节点的 TCP/UDP 转发端口不一致，需人工核验', 409, 'PORT_UNAVAILABLE');
            }
            $hint = max($transports);
            $reservedPorts = $this->forwardTable()->where('instance_id', $carrier->id)->where('guest_port', $guest)
                ->whereIn('transport', array_keys($transports))->where('state', 'reserved')->distinct()->pluck('host_port')->map(fn ($port) => (int) $port)->all();
            $candidates = $existing ?: array_unique(array_merge($reservedPorts, $hint >= 57001 ? [$hint] : [], range(57001, 57064)));
            $done = false;
            foreach ($candidates as $port) {
                if (array_filter($live, fn (array $row) => $row['host_port'] === $port && $row['guest_port'] !== $guest && isset($transports[$row['transport']]))) {
                    continue;
                }
                $group = [];
                foreach ($transports as $transport => $ignored) {
                    $group[] = ['transport' => $transport, 'guest_port' => $guest, 'host_port' => $port];
                }
                $reserved = [];
                $created = [];
                try {
                    $reserved = DB::transaction(function () use ($carrier, $address, $group, $live) {
                        return array_values(array_filter($group, fn ($mapping) => $this->reserveForward($carrier, $address, $mapping, $live)));
                    });
                    foreach ($reserved as $i => $mapping) {
                        unset($reserved[$i]);
                        $this->createForward($carrier, $mapping, $live);
                        $created[] = $mapping;
                    }
                    foreach ($group as $mapping) {
                        $rows[] = $mapping + ['entry_address' => $address];
                    }
                    $done = true;
                    break;
                } catch (Failure $e) {
                    foreach ($reserved as $mapping) {
                        $this->releaseForward($carrier, $mapping);
                    }
                    if ($e->kind !== 'PORT_CONFLICT') {
                        throw $e;
                    }
                    foreach ($created as $mapping) {
                        $this->undoForward($carrier, $mapping, $live);
                    }
                    if ($existing) {
                        throw $e;
                    }
                }
            }
            if (! $done) {
                throw new Failure('未能分配可用的云公网端口', 409, 'PORT_UNAVAILABLE');
            }
        }

        return $rows;
    }

    private function reserveForward(object $carrier, string $address, array $mapping, array $live): bool
    {
        $filter = $this->forwardFilter($carrier, $mapping);
        $query = fn () => $this->forwardTable()->where($filter);
        $row = $query()->first();
        if (in_array($mapping, $live, true)) {
            if (! $row || in_array($row->state, ['released', 'reserved'], true) || (int) $row->host_port !== $mapping['host_port']) {
                throw new Failure('目标端口已有未登记的云转发，请先核验', 409, 'PORT_UNAVAILABLE');
            }
            if ($row->state === 'removing') {
                throw new Failure('半套云转发清理待核对', 409, 'PORT_UNCERTAIN');
            }
            $query()->update(['state' => 'active', 'updated_at' => time()]);

            return false;
        }
        if ($row && $row->state === 'removing') {
            $this->releaseForward($carrier, $mapping);
            $row->state = 'released';
        }
        if ($row && $row->state === 'reserved') {
            // A reservation that never made it to submitting has no external side effects.
            $query()->where('state', 'reserved')->update(['state' => 'released', 'live_key' => null]);
            $row->state = 'released';
        }
        if ($row && $row->state !== 'released') {
            throw new Failure('上次云转发尚未核对，不会重复提交', 409, 'PORT_UNCERTAIN');
        }
        $fields = [
            'host_port' => $mapping['host_port'], 'entry_address' => $address, 'state' => 'reserved',
            'live_key' => self::forwardKey($address, $mapping['transport'], $mapping['host_port']), 'updated_at' => time(),
        ];
        try {
            $reserved = $row
                ? $query()->where('state', 'released')->update($fields)
                : $this->forwardTable()->insertOrIgnore($filter + $fields + ['id' => bin2hex(random_bytes(16)), 'created_at' => time()]);
        } catch (UniqueConstraintViolationException) {
            $reserved = 0;
        }
        if (! $reserved) {
            throw new Failure('公网端口已被其他承载预留', 409, 'PORT_CONFLICT');
        }
        return true;
    }

    private function createForward(object $carrier, array $mapping, array &$live): void
    {
        $query = fn () => $this->forwardTable()->where($this->forwardFilter($carrier, $mapping));
        if (! $query()->where('state', 'reserved')->where('host_port', $mapping['host_port'])->update(['state' => 'submitting', 'updated_at' => time()])) {
            throw new Failure('云转发预留已变化，需重新核验', 409, 'PORT_UNCERTAIN');
        }
        try {
            $this->narwhal->forward($carrier->provider_vm_id, $mapping['transport'], $mapping['guest_port'], $mapping['host_port']);
        } catch (Failure $e) {
            if ($e->kind === 'PORT_CONFLICT' || $e->kind === 'PROVIDER_REJECTED' || $e->kind === 'PROVIDER_NOT_CONFIGURED') {
                $query()->update(['state' => 'released', 'live_key' => null, 'updated_at' => time()]);
                throw $e;
            }
            $query()->update(['state' => 'unknown', 'updated_at' => time()]);
            try {
                $live = $this->narwhal->forwards($carrier->provider_vm_id);
            } catch (Failure) {
                throw new Failure('暂时无法核对云转发结果', 409, 'PORT_UNCERTAIN');
            }
            if (! in_array($mapping, $live, true)) {
                throw new Failure('云转发结果未确认，待对账后再继续', 409, 'PORT_UNCERTAIN');
            }
        }
        $query()->update(['state' => 'active', 'updated_at' => time()]);
        if (! in_array($mapping, $live, true)) {
            $live[] = $mapping;
        }
    }

    private function undoForward(object $carrier, array $mapping, array &$live): void
    {
        $this->forwardTable()->where($this->forwardFilter($carrier, $mapping))->update(['state' => 'removing', 'updated_at' => time()]);
        try {
            $this->narwhal->removeForward($carrier->provider_vm_id, $mapping['transport'], $mapping['host_port']);
        } catch (Failure) {
            // Reconcile a lost response against the VM's listed mappings.
        }
        try {
            $live = $this->narwhal->forwards($carrier->provider_vm_id);
            if (! in_array($mapping, $live, true)) {
                $this->releaseForward($carrier, $mapping);
                return;
            }
        } catch (Failure) {
        }
        throw new Failure('半套云转发清理结果未确认', 409, 'PORT_UNCERTAIN');
    }

    private function forwardFilter(object $carrier, array $mapping): array
    {
        return ['instance_id' => $carrier->id, 'transport' => $mapping['transport'], 'guest_port' => $mapping['guest_port']];
    }

    private function releaseForward(object $carrier, array $mapping): void
    {
        $this->forwardTable()->where($this->forwardFilter($carrier, $mapping))->update(['state' => 'released', 'live_key' => null, 'updated_at' => time()]);
    }

    /** The caller checkpoints a confirmed refund before submitting it. */
    public function cleanup(object $carrier, string $mode): void
    {
        if ($carrier->lifecycle === 'active' || Hosts::table()->where('instance_id', $carrier->id)->exists()) {
            throw new Failure('不能清理当前承载机', 409, 'ACTIVE_CARRIER');
        }
        if ($mode === 'refund' && $carrier->source === 'narwhal') {
            $this->narwhal->refund($carrier->provider_vm_id);
            $this->releaseForwards($carrier);

            return;
        }
        if ($mode !== 'remove_install') {
            throw new Failure('该承载机不支持此清理方式', 422, 'CLEANUP_INVALID');
        }
        $connection = Store::unpack($carrier->connection);
        $endpoint = hash('sha256', strtolower($connection['host']).':'.$connection['port']);
        if (Hosts::table()->where('endpoint', $endpoint)->exists()) {
            throw new Failure('不能清理与当前承载相同的 SSH 端点', 409, 'ACTIVE_CARRIER');
        }
        $remote = $this->remote ?? new Ssh();
        $owner = $carrier->host_id;
        $nonce = bin2hex(random_bytes(16));
        try {
            $remote->connect($connection, $carrier->fingerprint);
            $info = $remote->inspect($owner);
            if (($info['exists'] ?? null) === '0') {
                return;
            }
            $remote->acquire($owner, $nonce);
            try {
                if (($remote->inspect($owner)['instance'] ?? null) !== $carrier->id) {
                    throw new Failure('远端安装身份不同，未执行卸载', 409, 'CARRIER_IDENTITY_CHANGED');
                }
                $remote->remove($owner, $nonce);
            } finally {
                $remote->release($owner, $nonce);
            }
        } finally {
            $remote->disconnect();
        }
    }

    public function checkRefund(object $carrier, bool $automatic = false): void
    {
        $this->verifyRefund($carrier, $automatic, false);
    }

    public function checkRetirement(object $carrier, bool $allowZero): void
    {
        if ($carrier->source !== 'narwhal' || $carrier->lifecycle !== 'retained') {
            throw new Failure('仅可清理已换下的云实例', 409, 'RETIREMENT_BLOCKED');
        }
        $this->verifyRefund($carrier, true, $allowZero);
    }

    private function verifyRefund(object $carrier, bool $automatic, bool $allowZero): void
    {
        $vm = $this->narwhal->vm($carrier->provider_vm_id);
        $order = Store::unpack($carrier->snapshot)['provider_order'] ?? null;
        if (($automatic && (! $order || empty($order['remark']) || empty($order['plan_id']))) || ! $this->matchesOrder($carrier, $vm)) {
            throw new Failure('未能复核云实例归属', 409, 'REFUND_IDENTITY_CHANGED');
        }
        try {
            $preview = $this->narwhal->refundPreview($vm['id']);
        } catch (Failure $e) {
            if ($automatic) {
                throw new Failure('供应商退款预览暂时无法核实', 409, 'REFUND_PREVIEW_UNAVAILABLE');
            }
            throw $e;
        }
        $positive = preg_match('/[1-9]/', $preview['refund_amount']) === 1;
        if (($preview['traffic_blocked'] ?? false) && (!$allowZero || $positive)) {
            throw new Failure('供应商因流量使用量限制退款', 409, 'REFUND_TRAFFIC_BLOCKED');
        }
        if ($positive ? !$preview['eligible'] : !$allowZero) {
            throw new Failure('供应商未提供可用的正额退款', 409, 'REFUND_NOT_AVAILABLE');
        }
        if ($automatic && !self::matchesCloudSsh($carrier, $vm, $this->narwhal->forwards($vm['id']))) {
            throw new Failure('旧机 SSH 入口与供应商实例不符', 409, 'REFUND_IDENTITY_CHANGED');
        }
    }

    public static function matchesCloudSsh(object $carrier, array $vm, array $live): bool
    {
        $connection = Store::unpack($carrier->connection);
        $ssh = ['transport' => 'tcp', 'guest_port' => 22, 'host_port' => (int) ($connection['port'] ?? 0)];
        $mappings = array_filter($live, fn ($row) => $row['transport'] === 'tcp' && $row['guest_port'] === 22);
        return self::address($vm['entry_address']) === ($connection['host'] ?? null)
            && $carrier->address === $connection['host'] && (int) $carrier->port === $ssh['host_port']
            && (!$vm['ssh_port'] || $vm['ssh_port'] === $ssh['host_port'])
            && ($vm['fingerprint'] === '' || hash_equals($carrier->fingerprint, $vm['fingerprint']))
            && count($mappings) === 1 && in_array($ssh, $mappings, true);
    }

    private function matchesOrder(object $carrier, array $vm, ?array $live = null): bool
    {
        $order = Store::unpack($carrier->snapshot)['provider_order'] ?? null;
        if ($order) {
            return $vm['remark'] === $order['remark'] && $vm['plan_id'] === $order['plan_id'];
        }
        $connection = Store::unpack($carrier->connection);

        return self::address($vm['entry_address']) === ($connection['host'] ?? null)
            && in_array(['transport' => 'tcp', 'guest_port' => 22, 'host_port' => (int) ($connection['port'] ?? 0)], $live ?? $this->narwhal->forwards($vm['id']), true);
    }

    public function refundReconciled(object $carrier): bool
    {
        try {
            $this->narwhal->vm($carrier->provider_vm_id);
        } catch (Failure $e) {
            if ($e->kind !== 'PROVIDER_NOT_FOUND') {
                throw $e;
            }
            $this->releaseForwards($carrier);

            return true;
        }

        return false;
    }

    private function releaseForwards(object $carrier): void
    {
        $this->forwardTable()->where('instance_id', $carrier->id)->update(['state' => 'released', 'live_key' => null, 'updated_at' => time()]);
    }

    private function remoteAddress(array $ssh, string $fingerprint, bool $prepareDependencies = false): string
    {
        $remote = $this->remote ?? new Ssh();
        try {
            $remote->connect($ssh, $fingerprint);
            $address = $remote->publicAddress($prepareDependencies);
            if (! filter_var($address, FILTER_VALIDATE_IP)) {
                throw new Failure('远端公网 IP 无效', 502, 'PUBLIC_ADDRESS_INVALID');
            }

            return $address;
        } finally {
            $remote->disconnect();
        }
    }

    public static function address(mixed $value): string
    {
        if (! is_string($value) || $value === '' || strlen($value) > 253) {
            throw new Failure('承载机地址无效', 422, 'ENTRY_ADDRESS_INVALID');
        }
        if (filter_var($value, FILTER_VALIDATE_IP)) {
            return inet_ntop(inet_pton($value));
        }
        if (preg_match('/\A[0-9.]+\z/', $value) || ! filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new Failure('承载机地址必须是合法域名或 IP', 422, 'ENTRY_ADDRESS_INVALID');
        }

        return strtolower(rtrim($value, '.'));
    }

    private static function fingerprint(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\ASHA256:[A-Za-z0-9+\/]{43}\z/', $value)) {
            throw new Failure('请先核验有效的 SSH SHA256 指纹', 422, 'HOST_KEY_INVALID');
        }

        return $value;
    }

    private function port(mixed $value): int
    {
        $port = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw new Failure('端口必须是 1 至 65535 之间的单个整数', 422, 'PORT_INVALID');
        }

        return $port;
    }

    private function mapping(object $row): array
    {
        return ['transport' => $row->transport, 'guest_port' => (int) $row->guest_port, 'host_port' => (int) $row->host_port];
    }

    public static function forwardKey(string $address, string $transport, int $port): string
    {
        return hash('sha256', $address.'|'.$transport.'|'.$port);
    }

    private function forwardTable()
    {
        return DB::table('server_manager_port_forwards');
    }
}
