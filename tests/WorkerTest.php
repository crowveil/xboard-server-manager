<?php

use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Plugin\ServerManager\Services\CarrierAddresses;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\Store;
use Plugin\ServerManager\Services\Worker;

final class WorkerTest extends ServerManagerTestCase
{
    public function testTaskErrorsDistinguishSshFailuresWithoutExposingConnectionDetails(): void
    {
        foreach (['ssh' => 'SSH_UNAVAILABLE', 'auth' => 'SSH_AUTH_FAILED', 'privilege' => 'SSH_PRIVILEGE_REQUIRED', 'hostkey' => 'HOST_KEY_CHANGED'] as $kind => $expected) {
            $failure = new Failure('Synthetic private diagnostic', 422, $kind);
            self::assertSame($expected, Failure::operationCode($failure));
            self::assertNotSame(CarrierOperations::message('OPERATION_FAILED'), CarrierOperations::message($expected));
            self::assertStringNotContainsString('Synthetic private diagnostic', CarrierOperations::message($expected));
        }
        self::assertSame('NODE_BINDING_CHANGED', Failure::operationCode(new Failure('Example', 409, 'NODE_BINDING_CHANGED')));
        self::assertSame('OPERATION_FAILED', Failure::operationCode(new RuntimeException('Example')));
    }

    public function testPollingWritesOnlyActiveChangedEntryAndPreservesLastGoodValue(): void
    {
        Http::fake([]);
        $machine = ServerMachine::create(['name' => 'Fixture', 'token' => 'FIXTURE_TOKEN']);
        $this->carrier(machineId: $machine->id);
        $this->carrier('candidate', mode: 'ssh_egress');
        $node = DB::table('v2_server')->insertGetId(['machine_id' => $machine->id, 'name' => 'Fixture', 'type' => 'trojan', 'host' => 'old.example.test', 'port' => '443', 'server_port' => 443, 'group_ids' => '["7"]', 'protocol_settings' => '{}']);
        $remote = new FakeRemote();
        $poll = new CarrierAddresses(new CarrierProvisioner(remote: $remote));
        self::assertSame('ok', $poll->poll('carrier')['status']);
        self::assertSame([], $remote->calls);
        $original = (array) DB::table('v2_server')->find($node);
        $startingRevision = Locations::row('location')->revision;
        self::assertSame('ok', $poll->poll('candidate')['status']);
        self::assertSame(['verify', 'password-auth', 'address', 'disconnect'], $remote->calls);
        $remote->calls = [];
        self::assertSame($original, (array) DB::table('v2_server')->find($node));
        DB::table('server_manager_instances')->where('id', 'carrier')->update(['entry_mode' => 'ssh_egress']);
        self::assertSame('ok', $poll->poll('carrier')['status']);
        self::assertSame(['verify', 'password-auth', 'address', 'disconnect'], $remote->calls);
        self::assertSame($remote->address, DB::table('v2_server')->where('id', $node)->value('host'));
        self::assertSame($startingRevision + 1, Locations::row('location')->revision);
        $poll->poll('carrier');
        self::assertSame($startingRevision + 1, Locations::row('location')->revision);
        $remote->address = 'invalid-address';
        self::assertSame('failed', $poll->poll('carrier')['status']);
        self::assertSame('203.0.113.42', DB::table('v2_server')->where('id', $node)->value('host'));
        Http::assertNothingSent();
    }

    public function testBatchPinsOneReleaseAndDoesNotRerunSucceededChild(): void
    {
        Http::fake([]);
        $good = ServerMachine::create(['name' => 'Good fixture', 'token' => 'FIXTURE_GOOD']);
        $bad = ServerMachine::create(['name' => 'Bad fixture', 'token' => 'FIXTURE_BAD']);
        $this->carrier('good', 'good-location', machineId: $good->id);
        $this->carrier('bad', 'bad-location', machineId: $bad->id);
        $remote = new FakeRemote();
        $remote->info = ['arch' => 'amd64'];
        $remote->started = static function (int $id) use ($good): void {
            if ($id === $good->id) {
                ServerMachine::whereKey($id)->update(['last_seen_at' => time() + 1]);
            }
        };
        $downloads = [];
        $service = new CarrierOperations(new CarrierProvisioner(remote: $remote), new Locations(), $remote, function ($arch) use (&$downloads) {
            $downloads[] = [$arch, DB::transactionLevel()];

            return ['version' => 'v-fixture', 'sha256' => str_repeat('a', 64), 'path' => '/fixture'];
        });
        $parent = $service->submit('upgrade_all', (string) Str::uuid(), []);
        self::assertSame(1, $service->tick());
        self::assertSame([['amd64', 0], ['arm64', 0]], $downloads);
        self::assertSame(2, $service->tick());
        $children = CarrierOperations::table()->where('parent_id', $parent['id'])->pluck('id', 'instance_id');
        self::assertSame('succeeded', $service->get($children['good'])['state']);
        self::assertSame('waiting', $service->get($children['bad'])['state']);
        $payload = Store::unpack(CarrierOperations::table()->where('id', $children['bad'])->value('payload'));
        $payload['started_at'] = time() - Worker::grace() - 10;
        CarrierOperations::table()->where('id', $children['bad'])->update(['payload' => Store::pack($payload), 'next_run_at' => 0]);
        $service->tick();
        CarrierOperations::table()->where('id', $parent['id'])->update(['next_run_at' => 0]);
        $service->tick();
        self::assertSame('BATCH_PARTIAL_FAILURE', $service->get($parent['id'])['error']['code']);
        self::assertSame('rolled_back', $service->get($children['bad'])['state']);
        self::assertSame(1, CarrierOperations::table()->where('id', $children['good'])->value('attempts'));
        self::assertSame([['amd64', 0], ['arm64', 0]], $downloads);
        Http::assertNothingSent();
    }

    public function testRunningProcessWithoutNewHeartbeatRollsBackUpgrade(): void
    {
        Http::fake([]);
        $machine = ServerMachine::create(['name' => 'Fixture', 'token' => 'FIXTURE_TOKEN']);
        $this->carrier(machineId: $machine->id);
        $remote = new FakeRemote();
        $remote->info = ['arch' => 'amd64', 'instance' => 'carrier'];
        $service = new CarrierOperations(new CarrierProvisioner(remote: $remote), new Locations(), $remote, fn ($arch) => ['version' => 'v-fixture', 'sha256' => str_repeat('a', 64), 'path' => '/fixture']);
        $op = $service->submit('upgrade', (string) Str::uuid(), ['carrier_id' => 'carrier']);
        self::assertSame(1, $service->tick());
        $waiting = CarrierOperations::table()->where('id', $op['id'])->first();
        self::assertSame('upgrade_verify', $waiting->step, $service->get($op['id'])['error']['code'] ?? '');
        self::assertContains(['upload', 'v-fixture'], $remote->calls);
        self::assertContains('apply', $remote->calls);
        self::assertNotContains('commit', $remote->calls);
        $payload = Store::unpack($waiting->payload);
        $payload['started_at'] = time() - Worker::grace() - 10;
        CarrierOperations::table()->where('id', $op['id'])->update(['payload' => Store::pack($payload), 'next_run_at' => 0]);
        $service->tick();
        self::assertSame('rolled_back', $service->get($op['id'])['state']);
        self::assertSame(1, count(array_filter($remote->calls, fn ($call) => $call === 'rollback')));
        Http::assertNothingSent();
    }

    public function testUpgradeDoesNotCommitWithStaleOrDisabledMachineHeartbeat(): void
    {
        Http::fake([]);
        foreach ([true, false] as $active) {
            $id = $active ? 'stale' : 'disabled';
            $machine = ServerMachine::create(['name' => $id, 'token' => 'FIXTURE_TOKEN_'.$id]);
            $this->carrier($id, $id.'-location', machineId: $machine->id);
            $remote = new FakeRemote();
            $remote->info = ['arch' => 'amd64', 'instance' => $id];
            $service = new CarrierOperations(new CarrierProvisioner(remote: $remote), new Locations(), $remote, fn ($arch) => ['version' => 'v-fixture', 'sha256' => str_repeat('a', 64), 'path' => '/fixture']);
            $op = $service->submit('upgrade', (string) Str::uuid(), ['carrier_id' => $id]);
            $service->tick();
            self::assertSame('waiting', $service->get($op['id'])['state']);
            $payload = Store::unpack(CarrierOperations::table()->where('id', $op['id'])->value('payload'));
            $heartbeat = $active ? time() - Worker::grace() - 10 : time();
            $payload['started_at'] = $heartbeat - 5;
            $machine->update(['is_active' => $active, 'last_seen_at' => $heartbeat]);
            CarrierOperations::table()->where('id', $op['id'])->update(['payload' => Store::pack($payload), 'next_run_at' => 0]);

            $service->tick();

            $result = $service->get($op['id']);
            self::assertSame('rolled_back', $result['state']);
            self::assertSame($active ? 'HEARTBEAT_TIMEOUT' : 'MACHINE_DISABLED', $result['error']['code']);
            self::assertContains('rollback', $remote->calls);
            self::assertNotContains('commit', $remote->calls);
        }
        Http::assertNothingSent();
    }
}
