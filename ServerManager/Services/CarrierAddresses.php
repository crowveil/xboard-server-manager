<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class CarrierAddresses
{
    public function __construct(private readonly CarrierProvisioner $provisioner)
    {
    }

    public function tick(int $limit = 10): int
    {
        if (!Settings::enabled()) {
            return 0;
        }
        Store::put('address_poll', ['last_tick' => time()]);
        $ids = Instances::table()->whereIn('lifecycle', ['candidate', 'active', 'retained'])
            ->whereNotNull('connection')->where('next_ip_check_at', '<=', time())
            ->orderBy('next_ip_check_at')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->poll($id);
        }
        return $ids->count();
    }

    public function poll(string $carrierId): array
    {
        $carrier = Locations::carrierRow($carrierId);
        $lease = bin2hex(random_bytes(16));
        $host = DB::transaction(function () use ($carrier, $lease) {
            $host = Hosts::table()->where('id', $carrier->host_id)->lockForUpdate()->first();
            if (!$host || $host->lease_until > time() || in_array($host->desired, ['deleting', 'deleted'], true)
                || CarrierOperations::blocking(CarrierOperations::table()->where('host_id', $host->id))->exists()) {
                return null;
            }
            Hosts::table()->where('id', $host->id)->update(['lease' => $lease, 'lease_until' => time() + 180]);
            return $host;
        });
        if (!$host) {
            return ['status' => 'busy'];
        }
        try {
            $carrier = Locations::carrierRow($carrierId);
            if (!in_array($carrier->lifecycle, ['candidate', 'active', 'retained'], true) || !$carrier->connection) {
                return ['status' => 'skipped'];
            }
            $result = $this->provisioner->entry($carrier);
            $address = CarrierProvisioner::address($result['entry_address']);
            if ($carrier->lifecycle === 'active' && $host->instance_id === $carrier->id && $carrier->entry_mode !== 'legacy_hold') {
                $this->apply($carrierId, $address, (int) $host->revision, $lease);
            } else {
                $meta = Store::unpack($carrier->snapshot);
                $meta['observed_address'] = $address;
                DB::transaction(function () use ($carrier, $carrierId, $address, $meta) {
                    if ($carrier->source === 'narwhal' && $carrier->entry_address !== $address) {
                        $this->moveForwards($carrierId, $address);
                    }
                    Instances::table()->where('id', $carrierId)->update(self::observed('ok') + ['snapshot' => Store::pack($meta)]
                        + ($carrier->entry_mode !== 'legacy_hold' ? ['entry_address' => $address] : []));
                });
            }
            return ['status' => 'ok', 'address' => $address];
        } catch (\Throwable $e) {
            $failures = (int) $carrier->ip_failures + 1;
            $conflict = $e instanceof Failure && in_array($e->kind, ['PORT_UNAVAILABLE', 'NODE_BINDING_CHANGED', 'HOST_KEY_CHANGED', 'hostkey'], true);
            $status = $conflict ? 'conflict' : 'failed';
            Instances::table()->where('id', $carrierId)->update([
                'ip_status' => $status, 'ip_failures' => $failures, 'last_ip_check_at' => time(),
                'next_ip_check_at' => time() + Worker::backoff($failures, 5),
            ]);
            if ($carrier->ip_status !== $status) {
                Logs::write($carrier->host_id, $carrierId, '公网入口无法核验，节点地址保持不变。', 'warn');
            }
            return ['status' => $status];
        } finally {
            Hosts::table()->where('id', $host->id)->where('lease', $lease)->update(['lease' => null, 'lease_until' => 0]);
        }
    }

    private static function observed(string $status): array
    {
        return ['ip_status' => $status, 'ip_failures' => 0, 'last_ip_check_at' => time(), 'next_ip_check_at' => time() + 300];
    }

    private function moveForwards(string $carrierId, string $address): void
    {
        $forwards = DB::table('server_manager_port_forwards');
        foreach ((clone $forwards)->where('instance_id', $carrierId)->whereNotNull('live_key')->orderBy('id')->lockForUpdate()->get() as $row) {
            try {
                (clone $forwards)->where('id', $row->id)->update([
                    'entry_address' => $address, 'live_key' => CarrierProvisioner::forwardKey($address, $row->transport, (int) $row->host_port), 'updated_at' => time(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new Failure('新公网入口与其他承载的端口冲突', 409, 'PORT_UNAVAILABLE');
            }
        }
    }

    public function apply(string $carrierId, string $address, int $expectedRevision, ?string $lease = null, ?object $policy = null): void
    {
        $address = CarrierProvisioner::address($address);
        DB::transaction(function () use ($carrierId, $address, $expectedRevision, $lease, $policy) {
            $carrier = Locations::carrierRow($carrierId);
            $host = Locations::row($carrier->host_id, true);
            Locations::available($host, $expectedRevision, $lease);
            if ($lease === null) {
                CarrierOperations::assertIdle($host);
            } elseif ($host->lease !== $lease || $host->lease_until <= time()) {
                throw new Failure('位置任务租约已失效', 409, 'LOCATION_BUSY');
            }
            if ($host->instance_id !== $carrierId || $carrier->lifecycle !== 'active') {
                throw new Failure('只能发布当前承载的入口', 409, 'CARRIER_CHANGED');
            }
            if ($carrier->entry_mode === 'legacy_hold' && $policy === null) {
                return;
            }
            $changed = $carrier->entry_address !== $address;
            if ($changed && $carrier->source === 'narwhal') {
                $this->moveForwards($carrierId, $address);
            }
            if ($changed || $policy !== null) {
                Locations::memberSnapshot($host, true);
                $count = 0;
                foreach (Locations::nodes($host, true) as $node) {
                    if ($node->host === $address) {
                        continue;
                    }
                    if ($policy === null && $node->host !== $carrier->entry_address) {
                        throw new Failure('节点入口已被人工修改', 409, 'NODE_BINDING_CHANGED');
                    }
                    $node->host = $address;
                    $node->save();
                    Locations::notify([(int) $node->id]);
                    $count++;
                }
                Hosts::table()->where('id', $host->id)->update(['revision' => $host->revision + 1, 'updated_at' => time()]);
                Logs::write($host->id, $carrier->id, sprintf('公网入口已更新：%s → %s，%d 个节点。', $carrier->entry_address ?? '未设置', $address, $count));
            }
            $update = self::observed('ok') + ['entry_address' => $address];
            if ($policy) {
                $update += ['entry_mode' => $policy->entry_mode, 'pinned_address' => $policy->pinned_address];
            }
            Instances::table()->where('id', $carrierId)->update($update);
        });
    }
}
