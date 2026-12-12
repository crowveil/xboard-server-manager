<?php

use App\Models\ServerMachine;
use App\Services\ServerService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Plugin\ServerManager\Providers\NarwhalClient;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Instances;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\Store;
use Plugin\ServerManager\Services\Worker;

final class RetainedSwitchTest extends ServerManagerTestCase
{
    private const ORIGINAL = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CURRENT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const API = 'https://api.fuckip.me/api/v1/vms/';
    private CarrierOperations $service;
    private FakeRemote $remote;
    private FakeRemote $cleanup;
    private int $node;
    private int $originalMachine;
    private int $currentMachine;
    private string $oldStatus = 'running';
    private bool $missing = false;
    private bool $ambiguous = false;
    private int $deletes = 0;
    private ?string $amount = '0.15';
    private bool $trafficBlocked = false;
    private bool $forwardVisible = true;
    private bool $disableDuringLastCheck = false;

    protected function setUp(): void
    {
        parent::setUp();
        Store::put('provider.narwhal', ['api_key' => 'FIXTURE_ONLY']);
        $this->currentMachine = $this->cloud(self::CURRENT, 'current', 2222, 57002);
        $this->originalMachine = $this->cloud(self::ORIGINAL, 'original', 2223, 57003);
        $this->node = DB::table('v2_server')->insertGetId([
            'machine_id' => $this->currentMachine, 'name' => 'Node', 'type' => 'trojan', 'host' => 'current.example.test',
            'port' => '57002', 'server_port' => 443, 'enabled' => true, 'group_ids' => '["1"]', 'protocol_settings' => '{}',
        ]);
        ServerService::$usersByNode[$this->node] = [(object) ['id' => 1]];
        DB::table('server_manager_certificate_nodes')->insert([
            'node_id' => $this->node, 'certificate_id' => 'cert', 'host_id' => 'location',
            'machine_id' => $this->currentMachine, 'instance_id' => self::CURRENT, 'revision' => 'fixture', 'managed_hash' => 'fixture',
        ]);
        $this->remote = new FakeRemote();
        $this->remote->info = ['arch' => 'amd64', 'binary' => '1', 'instance' => self::ORIGINAL];
        $this->remote->started = function (int $machineId) {
            ServerMachine::findOrFail($machineId)->update(['last_seen_at' => time() + 1]);
        };
        $this->cleanup = new FakeRemote();
        $this->cleanup->info = ['exists' => '1', 'instance' => self::CURRENT];
        $this->service = new CarrierOperations(
            new CarrierProvisioner(new NarwhalClient('FIXTURE_ONLY'), $this->cleanup),
            new Locations(),
            $this->remote,
            fn () => ['version' => 'v-fixture', 'sha256' => str_repeat('a', 64), 'path' => '/fixture']
        );
        Http::fake([
            self::API.'current/refund-preview' => fn () => Http::response(['code' => 0, 'data' => [
                'refund_amount' => $this->amount, 'traffic_blocked' => $this->trafficBlocked,
            ]]),
            self::API.'*/port-forwards' => function (Request $request) {
                $old = $request->url() === self::API.'original/port-forwards';
                if ($old && $this->disableDuringLastCheck && in_array('remove', $this->cleanup->calls, true)) {
                    ServerMachine::findOrFail($this->originalMachine)->update(['is_active' => false]);
                }
                if ($old && !$this->forwardVisible) {
                    return Http::response(['code' => 0, 'data' => [['protocol' => 'tcp', 'guest_port' => 22, 'host_port' => 2223]]]);
                }
                return Http::response(['code' => 0, 'data' => [
                    ['protocol' => 'tcp', 'guest_port' => 22, 'host_port' => $old ? 2223 : 2222],
                    ['protocol' => 'tcp', 'guest_port' => 443, 'host_port' => $old ? 57003 : 57002],
                ]]);
            },
            self::API.'original' => fn () => $this->vm('original', $this->oldStatus, 2223),
            self::API.'current' => function (Request $request) {
                if ($request->method() === 'DELETE') {
                    $this->deletes++;
                    return $this->ambiguous ? Http::response([], 503) : Http::response(['code' => 0, 'data' => []]);
                }
                return $this->missing ? Http::response([], 404) : $this->vm('current', 'running', 2222);
            },
        ]);
    }

    private function cloud(string $id, string $vm, int $port, int $forward): int
    {
        $machine = ServerMachine::create(['name' => $vm, 'token' => 'FIXTURE_'.$vm, 'notes' => 'ServerManager / '.$id, 'last_seen_at' => time() - 10]);
        $this->carrier($id, mode: 'provider', machineId: $machine->id);
        $host = $vm.'.example.test';
        $conn = Store::pack(['host' => $host, 'port' => $port, 'username' => 'root', 'password' => 'FIXTURE_ONLY']);
        Instances::table()->where('id', $id)->update([
            'address' => $host, 'port' => $port, 'connection' => $conn, 'entry_address' => $host,
            'lifecycle' => $id === self::ORIGINAL ? 'retained' : 'active', 'source' => 'narwhal', 'provider_vm_id' => $vm,
            'snapshot' => Store::pack(['provider_order' => ['remark' => 'xboard-'.$vm, 'plan_id' => 'plan']]),
        ]);
        DB::table('server_manager_port_forwards')->insert([
            'id' => $id, 'instance_id' => $id, 'transport' => 'tcp', 'guest_port' => 443, 'host_port' => $forward,
            'entry_address' => $host, 'state' => 'active', 'live_key' => CarrierProvisioner::forwardKey($host, 'tcp', $forward),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        return $machine->id;
    }

    private function vm(string $id, string $status, int $port)
    {
        return Http::response(['code' => 0, 'data' => [
            'id' => $id, 'status' => $status, 'remark' => 'xboard-'.$id, 'plan_id' => 'plan',
            'machine_entry_host' => $id.'.example.test', 'ssh_port' => $port, 'ssh_host_fingerprint' => self::FINGERPRINT,
        ]]);
    }

    private function input(): array
    {
        return ['location_id' => 'location', 'revision' => 1, 'current_carrier_id' => self::CURRENT,
            'carrier' => ['source' => 'retained', 'carrier_id' => self::ORIGINAL]];
    }

    private function pendingCleanup(string $step = 'queued'): void
    {
        CarrierOperations::table()->insert([
            'id' => 'previous', 'request_id' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
            'host_id' => 'location', 'instance_id' => self::ORIGINAL, 'parent_id' => 'previous-switch',
            'kind' => 'cleanup', 'state' => 'needs_review', 'step' => $step, 'payload' => Store::pack([]),
            'created_at' => time(), 'updated_at' => time(), 'finished_at' => time(),
        ]);
    }

    private function verify(string $id): array
    {
        $this->service->tick();
        $waiting = $this->service->get($id);
        self::assertSame('verify', $waiting['step'], json_encode($waiting));
        self::assertSame('waiting', $waiting['state']);
        self::assertSame(0, CarrierOperations::table()->where('parent_id', $id)->count());
        ServerMachine::findOrFail($this->originalMachine)->update(['last_seen_at' => time() + 2]);
        CarrierOperations::table()->where('id', $id)->update(['next_run_at' => 0]);
        $this->service->tick();
        $result = $this->service->get($id);
        self::assertSame('succeeded', $result['state'], json_encode($result));
        self::assertTrue($result['result']['rebind']);
        self::assertSame(0, $this->deletes);
        return $result;
    }

    public function testRebindReusesMachinePortsAndCertificatesAndCancelsOldCleanup(): void
    {
        $this->pendingCleanup();
        $request = (string) Str::uuid();
        $op = $this->service->submit('switch', $request, $this->input());
        self::assertSame($op, $this->service->submit('switch', $request, $this->input()));
        self::assertSame('skipped', $this->service->retry('previous')['state']);
        $done = $this->verify($op['id']);
        self::assertSame([], $done['result']['children']);
        self::assertSame(self::ORIGINAL, Locations::row('location')->instance_id);
        self::assertSame('active', Locations::carrierRow(self::ORIGINAL)->lifecycle);
        self::assertSame('retained', Locations::carrierRow(self::CURRENT)->lifecycle);
        self::assertSame(2, Instances::table()->count());
        self::assertSame(2, ServerMachine::count());
        $node = DB::table('v2_server')->find($this->node);
        self::assertSame([$this->originalMachine, 'original.example.test', '57003'], [$node->machine_id, $node->host, $node->port]);
        self::assertSame(self::ORIGINAL, DB::table('server_manager_certificate_nodes')->value('instance_id'));
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
        self::assertSame([], $this->cleanup->calls);
    }

    public function testMappingRetryReconcilesOnlyTheExactOutstandingForwardBeforeInstall(): void
    {
        $forward = DB::table('server_manager_port_forwards')->where('instance_id', self::ORIGINAL);
        $forward->update(['state' => 'unknown']);
        $this->forwardVisible = false;
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input());
        $this->service->tick();
        $failed = $this->service->get($op['id']);
        self::assertSame('needs_review', $failed['state']);
        self::assertSame('PORT_UNCERTAIN', $failed['error']['code']);
        self::assertSame([], $this->remote->calls);
        self::assertSame(self::CURRENT, Locations::row('location')->instance_id);
        $this->forwardVisible = true;
        $this->service->retry($op['id']);
        $this->verify($op['id']);
        self::assertSame('active', $forward->value('state'));
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function testDisablingTheNewOwnerDuringTheLastProviderCheckBlocksDeletion(): void
    {
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true]);
        $child = $this->verify($op['id'])['result']['children'][0];
        $this->disableDuringLastCheck = true;
        $this->service->tick();
        $result = $this->service->get($child);
        self::assertSame(['needs_review', 'uninstalled', 'RETIREMENT_BLOCKED'], [$result['state'], $result['step'], $result['error']['code']]);
        self::assertSame('retained', Locations::carrierRow(self::CURRENT)->lifecycle);
        self::assertSame(0, $this->deletes);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
    }

    #[TestWith(['0.09', false, false, 'succeeded'])]
    #[TestWith(['0.00', true, false, 'needs_review'])]
    #[TestWith(['0.00', true, true, 'succeeded'])]
    #[TestWith([null, false, true, 'needs_review'])]
    public function testDeletionRequiresTakeoverVerifiedPreviewAndSeparateZeroConsent(?string $amount, bool $blocked, bool $allow, string $expected): void
    {
        $this->amount = $amount;
        $this->trafficBlocked = $blocked;
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true, 'confirm_zero_refund' => $allow]);
        $done = $this->verify($op['id']);
        $id = $done['result']['children'][0];
        self::assertSame($allow, $done['result']['confirm_zero_refund']);
        $this->service->tick();
        $child = $this->service->get($id);
        self::assertSame(self::CURRENT, $child['carrier_id']);
        self::assertSame($expected, $child['state'], json_encode($child));
        self::assertSame($allow, $child['result']['confirm_zero_refund']);
        self::assertSame('active', Locations::carrierRow(self::ORIGINAL)->lifecycle);
        $deleted = $expected === 'succeeded';
        self::assertSame($deleted ? 'archived' : 'retained', Locations::carrierRow(self::CURRENT)->lifecycle);
        self::assertSame((int) $deleted, $this->deletes);
        self::assertSame((int) $deleted, count(array_keys($this->cleanup->calls, 'remove', true)));
        if ($blocked && !$allow) {
            self::assertSame('REFUND_TRAFFIC_BLOCKED', $child['error']['code']);
        }
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' && $r->url() !== self::API.'current');
    }

    public function testCleanupRetryCanOnlyReconcileAfterUncertainDeletion(): void
    {
        $this->ambiguous = true;
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true, 'confirm_zero_refund' => true]);
        $child = $this->verify($op['id'])['result']['children'][0];
        $this->service->tick();
        self::assertSame('REFUND_UNCERTAIN', $this->service->get($child)['error']['code']);
        $this->service->retry($child);
        $this->service->tick();
        self::assertSame('needs_review', $this->service->get($child)['state']);
        $this->missing = true;
        $this->service->retry($child);
        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($child)['state']);
        self::assertSame(1, $this->deletes);
    }

    #[TestWith(['offline'])]
    #[TestWith(['different_assignment'])]
    #[TestWith(['different_order'])]
    public function testDelayedCleanupVerifiesTakeoverAgainBeforeUninstalling(string $change): void
    {
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true, 'confirm_zero_refund' => true]);
        $child = $this->verify($op['id'])['result']['children'][0];
        match ($change) {
            'offline' => $this->oldStatus = 'stopped',
            'different_assignment' => DB::table('server_manager_hosts')->where('id', 'location')->increment('generation'),
            'different_order' => Instances::table()->where('id', self::ORIGINAL)->update(['provider_vm_id' => 'other']),
        };
        $this->service->tick();
        self::assertSame('needs_review', $this->service->get($child)['state']);
        self::assertSame('retained', Locations::carrierRow(self::CURRENT)->lifecycle);
        self::assertSame([], $this->cleanup->calls);
        self::assertSame(0, $this->deletes);
    }

    public function testNoFreshHeartbeatDoesNotChangeCurrentAssignment(): void
    {
        $this->remote->started = null;
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true]);
        $this->service->tick();
        self::assertSame('heartbeat', $this->service->get($op['id'])['step']);
        self::assertSame(self::CURRENT, Locations::row('location')->instance_id);
        self::assertSame('retained', Locations::carrierRow(self::ORIGINAL)->lifecycle);
        self::assertSame(0, $this->deletes);
    }

    public function testFailedListenersRollBackNodesAndCertificatesWithoutRemovingEitherVm(): void
    {
        $this->remote->listening = false;
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true, 'confirm_zero_refund' => true]);
        $this->service->tick();
        $query = CarrierOperations::table()->where('id', $op['id']);
        $payload = Store::unpack($query->value('payload'));
        $payload['verify_started'] = time() - Worker::grace() - 10;
        $query->update(['next_run_at' => 0, 'payload' => Store::pack($payload)]);
        ServerMachine::findOrFail($this->originalMachine)->update(['last_seen_at' => time() + 2]);
        $this->service->tick();
        $failed = $this->service->get($op['id']);
        self::assertSame('rolled_back', $failed['state'], json_encode($failed));
        self::assertSame('LISTENERS_UNVERIFIED', $failed['error']['code']);
        self::assertSame(self::CURRENT, Locations::row('location')->instance_id);
        self::assertSame($this->currentMachine, DB::table('v2_server')->find($this->node)->machine_id);
        self::assertSame(self::CURRENT, DB::table('server_manager_certificate_nodes')->value('instance_id'));
        self::assertSame(0, CarrierOperations::table()->where('kind', 'cleanup')->count());
        self::assertSame([], $this->cleanup->calls);
    }

    public function testUnavailableOldMachineCannotTakeOverOrBeCleanedByStaleTask(): void
    {
        $this->pendingCleanup();
        $this->oldStatus = 'stopped';
        $op = $this->service->submit('switch', (string) Str::uuid(), $this->input() + ['retire_previous_cloud' => true]);
        $this->service->tick();
        self::assertSame('RETAINED_UNAVAILABLE', $this->service->get($op['id'])['error']['code']);
        self::assertSame('skipped', $this->service->retry('previous')['state']);
        self::assertSame(self::CURRENT, Locations::row('location')->instance_id);
        self::assertSame([], $this->remote->calls);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    #[TestWith(['wrong_location'])]
    #[TestWith(['wrong_current'])]
    #[TestWith(['archived'])]
    #[TestWith(['manual'])]
    #[TestWith(['disabled'])]
    #[TestWith(['pending_delete'])]
    #[TestWith(['no_delete_consent'])]
    public function testRefusesStaleOrUnauthorisedTargets(string $case): void
    {
        $input = $this->input();
        $target = Instances::table()->where('id', self::ORIGINAL);
        match ($case) {
            'wrong_location' => $target->update(['host_id' => 'other']),
            'wrong_current' => $input['current_carrier_id'] = 'other',
            'archived' => $target->update(['lifecycle' => 'archived']),
            'manual' => $target->update(['source' => 'manual']),
            'disabled' => ServerMachine::findOrFail($this->originalMachine)->update(['is_active' => false]),
            'pending_delete' => $this->pendingCleanup('refund_submitting'),
            'no_delete_consent' => $input['confirm_zero_refund'] = true,
        };
        try {
            $this->service->submit('switch', (string) Str::uuid(), $input);
            self::fail('Unexpected rebind');
        } catch (Failure $e) {
            self::assertContains($e->kind, ['RETAINED_UNAVAILABLE', 'REFUND_UNCERTAIN', 'CONFIRM_REQUIRED']);
        }
        self::assertSame(0, CarrierOperations::table()->where('kind', 'switch')->count());
        self::assertSame(self::CURRENT, Locations::row('location')->instance_id);
        Http::assertNothingSent();
    }
}
