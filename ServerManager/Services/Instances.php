<?php

namespace Plugin\ServerManager\Services;

use App\Models\{Server, ServerMachine};
use App\Services\NodeSyncService;
use Illuminate\Support\Facades\DB;

final class Instances
{
    public static function table()
    {
        return DB::table('server_manager_instances');
    }

    public static function removeRegistration(string $id, int $machineId): bool
    {
        $hostId = Locations::carrierRow($id)->host_id;
        return DB::transaction(function () use ($id, $hostId, $machineId) {
            $host = Hosts::table()->where('id', $hostId)->lockForUpdate()->first();
            $carrier = self::table()->where('id', $id)->lockForUpdate()->first()
                ?? throw new Failure('承载机不存在', 404, 'CARRIER_NOT_FOUND');
            if ($carrier->host_id !== $hostId || $carrier->source !== 'manual' || $carrier->provider_vm_id !== null
                || !in_array($carrier->lifecycle, ['retained', 'archived'], true)) {
                throw new Failure('仅可移除已换下或已归档的自有 SSH 承载机登记', 409, 'CARRIER_CHANGED');
            }
            if ($carrier->native_machine_id === null) {
                return false;
            }
            if ((int) $carrier->native_machine_id !== $machineId) {
                throw new Failure('承载机的 XBoard 登记已变更，请刷新后核对', 409, 'REGISTRATION_CHANGED');
            }
            $tasks = CarrierOperations::table()->whereIn('state', [...CarrierOperations::OPEN, 'needs_review'])
                ->where(fn ($q) => $q->where('instance_id', $id)->orWhere('host_id', $hostId));
            if ($host?->lease_until > time() || $tasks->lockForUpdate()->first(['id'])) {
                throw new Failure('此位置或承载机有未完成的任务，请先核对任务记录', 409, 'LOCATION_BUSY');
            }
            $machine = ServerMachine::whereKey($machineId)->lockForUpdate()->first();
            if (Hosts::table()->where('instance_id', $id)->orWhere('machine_id', $machineId)->lockForUpdate()->first(['id'])
                || self::table()->where('id', '!=', $id)->where('native_machine_id', $machineId)->lockForUpdate()->first(['id'])
                || Server::where('machine_id', $machineId)->lockForUpdate()->first(['id'])) {
                throw new Failure('此 XBoard 登记仍与位置、承载机或协议节点关联', 409, 'REGISTRATION_IN_USE');
            }
            if ($machine) {
                $notes = (string) $machine->notes;
                if ($notes !== 'ServerManager / '.$id
                    && !preg_match('~^ServerManager \d+\.\d+\.\d+(?:[-+][\w.+-]+)? / '.preg_quote($hostId, '~').'$~D', $notes)) {
                    throw new Failure('XBoard 登记的归属标记不匹配，请在服务器管理中核对', 409, 'REGISTRATION_CHANGED');
                }
                if (!$machine->delete()) {
                    throw new Failure('移除 XBoard 登记失败，操作已回滚', 409, 'REGISTRATION_CHANGED');
                }
                DB::afterCommit(function () use ($machineId, $hostId, $id) {
                    try {
                        NodeSyncService::notifyMachineNodesChanged($machineId);
                    } catch (\Throwable) {
                        Logs::write($hostId, $id, 'XBoard 登记已移除，节点同步通知失败。', 'warn');
                    }
                });
            }
            self::table()->where('id', $id)->update(['native_machine_id' => null]);
            Logs::write($hostId, $id, '已清除自有 SSH 承载机的 XBoard 服务器登记 #'.$machineId.'。');
            return $machine !== null;
        }, 3);
    }
}
