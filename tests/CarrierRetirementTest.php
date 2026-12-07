<?php

use App\Models\ServerMachine;
use App\Services\ServerService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\ServerManager\Providers\NarwhalClient;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\Store;
use Plugin\ServerManager\Services\Worker;

final class CarrierRetirementTest extends ServerManagerTestCase
{
    private CarrierOperations $service;
    private FakeRemote $remote;
    private int $nodeId;
    private int $deletes = 0;
    private bool $vmMissing = false;
    private bool $ambiguousDelete = false;
    private string $orderRemark = 'xboard-fixture-order';
    private ?string $refundAmount = '1.29';
    private bool $refundAllowed = true;
    private int $sshForwardPort = 2222;
    private array $uninstallsAtPreview = [];

    protected function setUp(): void
    {
        parent::setUp();
        $machine = ServerMachine::create(['name' => 'Original machine', 'token' => 'FIXTURE_MACHINE']);
        $this->carrier('original', 'location', machineId: $machine->id);
        $this->nodeId = DB::table('v2_server')->insertGetId([
            'machine_id' => $machine->id, 'name' => 'Original node', 'type' => 'trojan', 'host' => 'old.example.test',
            'port' => '443', 'server_port' => 443, 'enabled' => true, 'group_ids' => '["1"]', 'protocol_settings' => '{}',
        ]);
        $this->remote = new FakeRemote();
        $this->remote->info = ['arch' => 'amd64'];
        $this->remote->started = function (int $machineId): void {
            ServerMachine::findOrFail($machineId)->update(['last_seen_at' => time() + 1]);
            $this->remote->info['instance'] = DB::table('server_manager_instances')->where('native_machine_id', $machineId)->value('id');
        };
        $this->service = new CarrierOperations(
            new CarrierProvisioner(new NarwhalClient('FIXTURE_ONLY'), $this->remote),
            new Locations(),
            $this->remote,
            fn () => ['version' => 'v-fixture', 'sha256' => str_repeat('a', 64), 'path' => '/fixture']
        );
        $vmUrl = 'https://api.fuckip.me/api/v1/vms/fixture-old';
        Http::fake([
            $vmUrl.'/port-forwards' => fn () => Http::response(['code' => 0, 'data' => [
                ['protocol' => 'tcp', 'guest_port' => 22, 'host_port' => $this->sshForwardPort],
            ]]),
            $vmUrl.'/refund-preview' => function () {
                $this->uninstallsAtPreview[] = count(array_keys($this->remote->calls, 'remove', true));

                return Http::response(['code' => 0, 'data' => ['refund_amount' => $this->refundAmount, 'can_refund' => $this->refundAllowed]]);
            },
            $vmUrl => function (Request $request) {
                if ($request->method() === 'DELETE') {
                    $this->deletes++;
                    return $this->ambiguousDelete ? Http::response([], 502) : Http::response(['code' => 0, 'data' => []]);
                }
                self::assertSame('GET', $request->method());
                return $this->vmMissing ? Http::response([], 404) : Http::response(['code' => 0, 'data' => [
                    'id' => 'fixture-old', 'plan_id' => 'fixture-plan', 'remark' => $this->orderRemark,
                    'machine_entry_host' => 'ssh.example.test', 'ssh_port' => 2222, 'ssh_host_fingerprint' => self::FINGERPRINT,
                ]]);
            },
        ]);
    }

    public function testOldCloudIsRetiredOnceAfterTakeoverAndOnlyForTheReplacedCarrier(): void
    {
        $this->makeOldCloud();
        $this->carrier('other-retained', 'location');
        DB::table('server_manager_instances')->where('id', 'other-retained')->update(['lifecycle' => 'retained']);
        $this->remote->listening = false; // This node has no eligible users and does not need to listen yet.
        $op = $this->submitSwitch();
        $cleanupId = $this->switchAndFindCleanup($op);
        $current = Locations::row('location');
        self::assertSame($current->machine_id, DB::table('v2_server')->where('id', $this->nodeId)->value('machine_id'));

        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($cleanupId)['state']);
        self::assertSame('archived', Locations::carrierRow('original')->lifecycle);
        self::assertSame('retained', Locations::carrierRow('other-retained')->lifecycle);
        self::assertSame('active', Locations::carrierRow($current->instance_id)->lifecycle);
        self::assertSame(0, $this->service->tick());
        self::assertSame([0, 1], $this->uninstallsAtPreview);
        self::assertSame(1, count(array_keys($this->remote->calls, 'remove', true)));
        self::assertSame(1, $this->deletes);
    }

    public static function retainedSources(): array
    {
        return ['manual server' => [false, true], 'old client' => [true, null], 'explicit retention' => [true, false]];
    }

    #[DataProvider('retainedSources')]
    public function testManualOrUnrequestedCarriersArePreserved(bool $cloud, ?bool $retire): void
    {
        if ($cloud) {
            $this->makeOldCloud();
        }
        $operation = $this->submitSwitch($retire);
        $this->service->tick();
        $result = $this->service->get($operation['id']);
        self::assertSame('succeeded', $result['state']);
        self::assertSame([], $result['result']['children']);
        self::assertSame(0, $this->service->tick());
        self::assertSame('retained', Locations::carrierRow('original')->lifecycle);
        self::assertNotContains('remove', $this->remote->calls);
        Http::assertNothingSent();
    }

    public function testFailedTakeoverDoesNotUninstallOrRefund(): void
    {
        $this->makeOldCloud();
        ServerService::$usersByNode[$this->nodeId] = [(object) ['id' => 23]];
        $this->remote->listening = false;
        $op = $this->submitSwitch();
        $this->service->tick();
        if ($this->service->get($op['id'])['state'] === 'waiting') {
            $row = CarrierOperations::table()->where('id', $op['id']);
            $payload = Store::unpack($row->value('payload'));
            $payload['verify_started'] = time() - Worker::grace() - 10;
            $row->update(['payload' => Store::pack($payload), 'next_run_at' => 0]);
            $this->service->tick();
        }
        self::assertSame('rolled_back', $this->service->get($op['id'])['state']);
        self::assertSame('original', Locations::row('location')->instance_id);
        self::assertSame(0, CarrierOperations::table()->where('kind', 'cleanup')->count());
        self::assertNotContains('remove', $this->remote->calls);
        Http::assertNothingSent();
    }

    public static function rejectedRefunds(): array
    {
        return [
            'no refund' => ['0.00', 'xboard-fixture-order'],
            'unknown refund' => [null, 'xboard-fixture-order'],
            'provider denied' => ['1.29', 'xboard-fixture-order', false],
            'order changed' => ['1.29', 'different-order'],
            'SSH port mapping changed' => ['1.29', 'xboard-fixture-order', true, 4999],
        ];
    }

    #[DataProvider('rejectedRefunds')]
    public function testRejectedRefundPreservesBothOldInstallationAndNewOwnership(?string $amount, string $remark, bool $allowed = true, int $port = 2222): void
    {
        $this->makeOldCloud();
        $this->refundAmount = $amount;
        $this->refundAllowed = $allowed;
        $this->sshForwardPort = $port;
        $this->orderRemark = $remark;
        $op = $this->submitSwitch();
        $cleanupId = $this->switchAndFindCleanup($op);
        $this->service->tick();
        self::assertSame('needs_review', $this->service->get($cleanupId)['state']);
        self::assertSame('succeeded', $this->service->get($op['id'])['state']);
        self::assertSame($this->service->get($op['id'])['carrier_id'], Locations::row('location')->instance_id);
        self::assertSame('retained', Locations::carrierRow('original')->lifecycle);
        self::assertNotContains('remove', $this->remote->calls);
        self::assertSame(0, $this->deletes);
    }

    public function testAmbiguousRefundIsOnlyReconciledAndNeverSubmittedTwice(): void
    {
        $this->makeOldCloud();
        $this->ambiguousDelete = true;
        $op = $this->submitSwitch();
        $cleanupId = $this->switchAndFindCleanup($op);
        $this->service->tick();
        self::assertSame('REFUND_UNCERTAIN', $this->service->get($cleanupId)['error']['code']);
        self::assertSame('succeeded', $this->service->get($op['id'])['state']);
        self::assertSame(1, $this->deletes);

        $this->service->retry($cleanupId);
        $this->service->tick();
        self::assertSame('needs_review', $this->service->get($cleanupId)['state']);
        $this->vmMissing = true;
        $this->service->retry($cleanupId);
        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($cleanupId)['state']);
        self::assertSame('archived', Locations::carrierRow('original')->lifecycle);
        self::assertSame(1, count(array_keys($this->remote->calls, 'remove', true)));
        self::assertSame(1, $this->deletes);
    }

    public function testLocationListReportsOnlyTheActiveSource(): void
    {
        $this->makeOldCloud();
        $this->carrier('manual', 'second-location');
        $this->carrier('abandoned', 'empty-location');
        DB::table('server_manager_hosts')->where('id', 'empty-location')->update(['instance_id' => null]);
        $rows = array_column(Locations::list([])['items'], null, 'id');
        self::assertSame('narwhal', $rows['location']['active_carrier_source']);
        self::assertSame('manual', $rows['second-location']['active_carrier_source']);
        self::assertArrayHasKey('active_carrier_source', $rows['empty-location']);
        self::assertNull($rows['empty-location']['active_carrier_source']);
    }

    private function makeOldCloud(): void
    {
        DB::table('server_manager_instances')->where('id', 'original')->update([
            'source' => 'narwhal', 'provider_vm_id' => 'fixture-old',
            'snapshot' => Store::pack(['provider_order' => ['remark' => 'xboard-fixture-order', 'plan_id' => 'fixture-plan']]),
        ]);
    }

    private function submitSwitch(?bool $retire = true): array
    {
        $input = ['location_id' => 'location', 'revision' => Locations::row('location')->revision, 'carrier' => [
            'source' => 'manual', 'entry_mode' => 'pinned', 'pinned_address' => 'new.example.test',
            'fingerprint' => self::FINGERPRINT, 'connection' => ['host' => 'new.example.test', 'port' => 22, 'username' => 'root', 'password' => 'FIXTURE_ONLY'],
        ]];
        if ($retire !== null) {
            $input['retire_previous_cloud'] = $retire;
        }

        return $this->service->submit('switch', (string) Str::uuid(), $input);
    }

    private function switchAndFindCleanup(array $operation): string
    {
        $this->service->tick();
        $switch = $this->service->get($operation['id']);
        self::assertSame('succeeded', $switch['state'], json_encode($switch));
        self::assertCount(1, $switch['result']['children']);
        $cleanupId = $switch['result']['children'][0];
        $cleanup = $this->service->get($cleanupId);
        self::assertSame('cleanup', $cleanup['kind']);
        self::assertSame('original', $cleanup['carrier_id']);
        self::assertSame('retained', Locations::carrierRow('original')->lifecycle);
        self::assertNotContains('remove', $this->remote->calls);
        Http::assertNothingSent();
        $this->remote->info = ['exists' => '1', 'instance' => 'original'];

        return $cleanupId;
    }
}
