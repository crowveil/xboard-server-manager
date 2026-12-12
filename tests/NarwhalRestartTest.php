<?php

use App\Models\ServerMachine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Hosts;
use Plugin\ServerManager\Services\Instances;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\Logs;
use Plugin\ServerManager\Services\Profiles;
use Plugin\ServerManager\Services\Settings;
use Plugin\ServerManager\Services\Store;
use Plugin\ServerManager\Services\Worker;
use Plugin\ServerManager\Transport\Remote;

final class NarwhalRestartTest extends ServerManagerTestCase
{
    private const VM = 'https://api.fuckip.me/api/v1/vms/fixture';
    private const ORDER = ['remark' => 'xboard-fixture', 'plan_id' => 'fixture-plan'];
    private const STATE = 'narwhal-restart:carrier';
    private const SSH = ['protocol' => 'tcp', 'guest_port' => 22, 'host_port' => 2222];
    private ServerMachine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->machine = ServerMachine::create(['name' => 'Fixture', 'token' => 'FIXTURE_MACHINE', 'last_seen_at' => time() - 10800]);
        $this->carrier(machineId: $this->machine->id);
        Hosts::table()->update(['profile' => json_encode(Profiles::defaults())]);
        Instances::table()->update(['source' => 'narwhal', 'provider_vm_id' => 'fixture', 'entry_mode' => 'provider',
            'snapshot' => Store::pack(['provider_order' => self::ORDER])]);
        Store::put('provider.narwhal', ['api_key' => 'FIXTURE_ONLY']);
    }

    private function check(string $kind = 'ssh', ?string $observed = null): object
    {
        Hosts::table()->whereNotNull('checked_at')->update(['checked_at' => time() - 61]);
        $remote = $this->createStub(Remote::class);
        $remote->method('connect')->willThrowException(new Failure('Synthetic connection failure', 422, $kind));
        $remote->method('observed')->willReturn($observed);
        Worker::run('location', $remote);
        return Locations::row('location');
    }

    private function detail(array $overrides = []): array
    {
        return ['code' => 0, 'data' => $overrides + self::ORDER + ['id' => 'fixture', 'status' => 'running',
            'machine_entry_host' => 'ssh.example.test', 'credentials' => ['password' => 'FIXTURE_HIDDEN']]];
    }

    public function testTwoOfflineChecksRestartOnlyOnceUntilHeartbeatAndCooldown(): void
    {
        $beforePost = [];
        Http::fake([
            self::VM => Http::response($this->detail()),
            self::VM.'/port-forwards' => Http::response(['code' => 0, 'data' => [self::SSH]]),
            self::VM.'/restart' => function () use (&$beforePost) {
                $beforePost[] = [DB::transactionLevel(), isset(Store::read(self::STATE)['attempted_at'])];
                return Http::response(['code' => 0]);
            },
        ]);
        $first = $this->check();
        self::assertSame('ssh_offline', $first->status);
        self::assertEqualsWithDelta(time() + 60, $first->next_check_at, 2);
        Http::assertNothingSent();
        $second = $this->check();
        self::assertSame('restarting', $second->status);
        self::assertSame([[0, true]], $beforePost);
        self::assertStringContainsString('已接受自动重启', $second->message);
        Http::assertSent(fn (Request $r) => $r->url() === self::VM.'/restart' && $r->method() === 'POST'
            && $r->hasHeader('Authorization', 'Bearer FIXTURE_ONLY') && $r->data() === []);
        Store::put(self::STATE, ['attempted_at' => time() - 3600]);
        $this->check();
        $this->check();
        Http::assertSentCount(3);

        $this->machine->update(['last_seen_at' => time()]);
        self::assertSame('online', $this->check()->status);
        Store::put(self::STATE, ['attempted_at' => time() - 600]);
        $this->machine->update(['last_seen_at' => time() - 300]);
        $this->check();
        $this->check();
        Http::assertSentCount(3);
        Store::put(self::STATE, ['attempted_at' => time() - 1801]);
        $this->check();
        self::assertSame('restarting', $this->check()->status);
        Http::assertSentCount(6);
        self::assertStringNotContainsString('FIXTURE_', json_encode(Logs::query([])));
    }

    public function testOnlyConsecutiveNetworkFailuresOfManagedCloudCarriersCount(): void
    {
        Http::fake();
        self::assertTrue(Settings::control()['narwhal_auto_restart']);
        Settings::control(['narwhal_auto_restart' => false]);
        self::assertFalse(Settings::control(['default_group_ids' => []])['narwhal_auto_restart']);
        $this->check();
        $this->check();
        Settings::control(['narwhal_auto_restart' => true]);
        foreach (['hostkey', 'auth', 'privilege'] as $kind) {
            $this->check();
            $this->check($kind);
        }
        $this->check();
        $this->check('ssh', self::FINGERPRINT);
        $this->check();
        $this->machine->update(['last_seen_at' => time()]);
        $this->check();
        $this->machine->update(['last_seen_at' => null, 'is_active' => false]);
        $this->check();
        $this->check();
        $this->machine->update(['is_active' => true]);
        foreach ([['action' => 'apply'], ['action' => null, 'debug_until' => time() + 60], ['debug_until' => 0, 'desired' => 'paused']] as $fields) {
            Hosts::table()->update($fields);
            $this->check();
            $this->check();
        }
        Hosts::table()->update(['desired' => 'managed']);
        foreach ([['lifecycle' => 'retained'], ['lifecycle' => 'active', 'snapshot' => null], ['source' => 'manual', 'snapshot' => Store::pack(['provider_order' => self::ORDER])]] as $fields) {
            Instances::table()->update($fields);
            $this->check();
            $this->check();
        }
        Http::assertNothingSent();
        self::assertSame([], Store::read(self::STATE));
    }

    public function testReachableSshFallsBackToNodeRepairAndQueuedWorkBlocksRestart(): void
    {
        Http::fake();
        $this->check();
        $remote = new FakeRemote();
        $remote->info = ['instance' => 'carrier', 'binary' => '1', 'running' => '1'];
        Worker::run('location', $remote);
        self::assertContains('apply', $remote->calls);
        self::assertSame('communication', Locations::row('location')->status);
        self::assertSame('ssh_offline', $this->check()->status);
        (new CarrierOperations(new CarrierProvisioner(), new Locations()))->submit('upgrade', (string) Str::uuid(), ['carrier_id' => 'carrier']);
        $this->check();
        Http::assertNothingSent();
    }

    public function testFailedPreflightDoesNotConsumeTheRestartAttempt(): void
    {
        Http::fake([
            self::VM => Http::sequence()->push(['code' => 1], 503)->push($this->detail()),
            self::VM.'/port-forwards' => Http::response(['code' => 0, 'data' => [self::SSH]]),
            self::VM.'/restart' => Http::response(['code' => 0]),
        ]);
        $this->check();
        self::assertStringContainsString('未提交', $this->check()->message);
        self::assertSame([], Store::read(self::STATE));
        $this->check();
        self::assertSame('restarting', $this->check()->status);
        Http::assertSentCount(4);
    }

    #[TestWith(['heartbeat'])]
    #[TestWith(['inactive'])]
    #[TestWith(['paused'])]
    #[TestWith(['disabled'])]
    #[TestWith(['replaced'])]
    #[TestWith(['lease'])]
    #[TestWith(['connection'])]
    #[TestWith(['id'])]
    #[TestWith(['plan_id'])]
    #[TestWith(['remark'])]
    #[TestWith(['status'])]
    #[TestWith(['ssh_port'])]
    #[TestWith(['machine_entry_host'])]
    #[TestWith(['ssh_host_fingerprint'])]
    public function testLiveRecheckAbortsBeforeRestart(string $change): void
    {
        Http::fake([
            self::VM => function () use ($change) {
                match ($change) {
                    'heartbeat' => $this->machine->update(['last_seen_at' => time()]),
                    'inactive' => $this->machine->update(['is_active' => false]),
                    'paused' => Hosts::table()->update(['desired' => 'paused']),
                    'disabled' => Settings::control(['narwhal_auto_restart' => false]),
                    'replaced' => Instances::table()->update(['provider_vm_id' => 'replacement']),
                    'lease' => Hosts::table()->update(['lease' => 'replacement']),
                    'connection' => Hosts::table()->update(['connection' => Store::pack(['host' => 'moved.example.test', 'port' => 2222])]),
                    default => null,
                };
                return Http::response($this->detail([$change => match ($change) {
                    'ssh_port' => 2223,
                    'machine_entry_host' => '',
                    default => 'different',
                }]));
            },
            self::VM.'/port-forwards' => Http::response(['code' => 0, 'data' => [self::SSH]]),
        ]);
        $this->check();
        $this->check();
        Http::assertSent(fn (Request $r) => $r->url() === self::VM);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
        self::assertArrayNotHasKey('attempted_at', Store::read(self::STATE));
    }

    public function testOnlyOneMatchingSshForwardAllowsRestart(): void
    {
        $other = ['host_port' => 3333] + self::SSH;
        Http::fake([
            self::VM => Http::response($this->detail()),
            self::VM.'/port-forwards' => Http::sequence()
                ->push(['code' => 0, 'data' => []])
                ->push(['code' => 0, 'data' => [$other]])
                ->push(['code' => 0, 'data' => [self::SSH, $other]]),
        ]);
        for ($i = 0; $i < 3; $i++) {
            $this->check();
            self::assertStringContainsString('入口', $this->check()->message);
        }
        Http::assertSentCount(6);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
        self::assertSame([], Store::read(self::STATE));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testRejectedOrUncertainRequestIsNotRepeated(bool $timeout): void
    {
        $requests = 0;
        Http::fake([
            self::VM => Http::response($this->detail()),
            self::VM.'/port-forwards' => Http::response(['code' => 0, 'data' => [self::SSH]]),
            self::VM.'/restart' => function () use (&$requests, $timeout) {
                $requests++;
                return $timeout ? Http::failedConnection('FIXTURE_HIDDEN') : Http::response(['code' => 1, 'msg' => 'FIXTURE_HIDDEN'], 403);
            },
        ]);
        $this->check();
        self::assertStringContainsString($timeout ? '未确认' : '拒绝', $this->check()->message);
        self::assertArrayHasKey('attempted_at', Store::read(self::STATE));
        $this->check();
        $this->check();
        self::assertSame(1, $requests);
        self::assertStringNotContainsString('FIXTURE_', json_encode(Logs::query([])));
    }
}
