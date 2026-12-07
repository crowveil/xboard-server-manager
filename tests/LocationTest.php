<?php

use App\Models\ServerMachine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\LocationOrder;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\NodeTemplates;
use Plugin\ServerManager\Services\Profiles;
use Plugin\ServerManager\Services\Settings;
use Plugin\ServerManager\Services\Store;

final class LocationTest extends ServerManagerTestCase
{
    public function testLocationOrderSurvivesFilteringAndPreservesUnmanagedSubscriptionEntries(): void
    {
        $this->carrier('first', 'one', machineId: 1);
        $this->carrier('second', 'two', machineId: 2);
        $initial = LocationOrder::edit(null);
        LocationOrder::edit(['revision' => $initial['revision'], 'ids' => ['two', 'one']]);
        self::assertSame(['two', 'one'], array_column(Locations::list([])['items'], 'id'));
        Store::put('node_names:two', ['owners' => ['entry' => 7], 'slots' => ['entry' => 1]]);
        $servers = [
            ['id' => 4, 'machine_id' => 1, 'name' => 'Fixture locationAA'],
            ['id' => 8, 'machine_id' => 8, 'name' => 'Outside'],
            ['id' => 5, 'machine_id' => 1, 'name' => 'Fixture locationZ'],
            ['id' => 3, 'machine_id' => 2, 'name' => 'Fixture locationB'],
            ['id' => 7, 'machine_id' => 2, 'name' => 'Old locationA'],
        ];
        self::assertSame([7, 8, 3, 5, 4], array_column(LocationOrder::subscription($servers), 'id'));
        self::assertSame([3, 8, 4], array_column(LocationOrder::subscription(array_intersect_key($servers, array_flip([0, 1, 3]))), 'id'));
        $this->expectException(Failure::class);
        LocationOrder::edit(['revision' => $initial['revision'], 'ids' => ['one', 'two']]);
    }

    public function testPinnedAndObservedManualAddressAndFailedFingerprint(): void
    {
        $remote = new FakeRemote();
        $service = new CarrierProvisioner(remote: $remote);
        $spec = ['source' => 'manual', 'fingerprint' => self::FINGERPRINT, 'connection' => ['host' => 'ssh.example.test', 'port' => 2222, 'password' => 'FIXTURE_ONLY'], 'entry_mode' => 'pinned', 'pinned_address' => 'public.example.test'];
        self::assertSame('public.example.test', $service->prepare($spec, [])['entry_address']);
        self::assertSame([], $remote->calls);
        $spec['entry_mode'] = 'ssh_egress';
        self::assertSame($remote->address, $service->prepare($spec, [])['entry_address']);
        self::assertSame(['verify', 'password-auth', 'prepare-address', 'disconnect'], $remote->calls);
        $spec['connection'] = ['host' => 'ssh.example.test', 'private_key' => 'FIXTURE_ONLY_KEY'];
        $remote->calls = [];
        $service->prepare($spec, []);
        self::assertSame(['verify', 'key-auth', 'prepare-address', 'disconnect'], $remote->calls);
        $remote->calls = [];
        $remote->trust = false;
        try {
            $service->prepare($spec, []);
            self::fail('Unknown fingerprint must not authenticate');
        } catch (Failure $e) {
            self::assertSame('HOST_KEY_CHANGED', $e->kind);
        }
        self::assertSame(['verify', 'disconnect'], $remote->calls);
    }

    public function testSwitchKeepsNodeAndCertificateFieldsAndRetainsOldCarrier(): void
    {
        $oldMachine = ServerMachine::create(['name' => 'Previous', 'token' => 'FIXTURE_OLD']);
        $newMachine = ServerMachine::create(['name' => 'Candidate', 'token' => 'FIXTURE_NEW']);
        $this->carrier(machineId: $oldMachine->id);
        $candidate = $this->carrier('candidate', machineId: $newMachine->id);
        $node = DB::table('v2_server')->insertGetId(['machine_id' => $oldMachine->id, 'name' => 'Fixture node', 'type' => 'trojan', 'host' => 'other.example.test', 'port' => '443', 'server_port' => 443, 'group_ids' => '["7"]', 'protocol_settings' => '{}', 'cert_config' => '{}']);
        $before = DB::table('v2_server')->find($node);
        DB::table('server_manager_certificate_nodes')->insert(['node_id' => $node, 'certificate_id' => 'cert', 'machine_id' => $oldMachine->id, 'host_id' => 'location', 'instance_id' => 'carrier', 'revision' => 'fixture-revision', 'managed_hash' => 'fixture-hash']);
        DB::table('server_manager_hosts')->where('id', 'location')->update(['lease' => 'fixture-lease', 'lease_until' => time() + 180]);
        $host = Locations::row('location');
        $payload = ['nodes' => Locations::memberSnapshot($host), 'ports' => ['node:'.$node => 57001]];
        $op = (object) ['id' => 'switch', 'kind' => 'switch', 'host_id' => 'location', 'instance_id' => 'candidate', 'lease' => 'fixture-lease', 'expected_revision' => $host->revision, 'payload' => Store::pack($payload)];
        DB::table('v2_server')->where('id', $node)->update(['host' => 'manual-edit.example.test']);
        try {
            Locations::publish($op);
            self::fail('Concurrent edit must invalidate publication');
        } catch (Failure $e) {
            self::assertSame('NODE_BINDING_CHANGED', $e->kind);
        }
        self::assertSame($oldMachine->id, DB::table('v2_server')->find($node)->machine_id);
        DB::table('v2_server')->where('id', $node)->update(['host' => $before->host, 'u' => 500, 'd' => 1200]);
        Locations::publish($op);
        $after = DB::table('v2_server')->find($node);
        self::assertSame([$newMachine->id, $candidate->entry_address, '57001'], [$after->machine_id, $after->host, $after->port]);
        foreach (['id', 'type', 'server_port', 'group_ids', 'protocol_settings', 'cert_config'] as $key) {
            self::assertSame($before->$key, $after->$key);
        }
        self::assertSame([500, 1200], [$after->u, $after->d]);
        self::assertSame('retained', Locations::carrierRow('carrier')->lifecycle);
        self::assertSame('fixture-hash', DB::table('server_manager_certificate_nodes')->where('node_id', $node)->value('managed_hash'));
    }

    public function testManualCreationDeploysTemplateAndDefaultGroup(): void
    {
        Http::fake([]);
        $this->assertCreationDeploysTemplate(false);
        Http::assertNothingSent();
    }

    public function testCloudCreationReconcilesAndPublishesMappedPort(): void
    {
        $url = 'https://api.fuckip.me/api/v1';
        $remark = '';
        $forwards = [['protocol' => 'tcp', 'guest_port' => 22, 'host_port' => 57900]];
        $wrap = fn ($data) => Http::response(['code' => 0, 'data' => $data]);
        Http::fake([
            $url.'/plans/plan-fixture' => fn () => $wrap(['id' => 'plan-fixture', 'price_monthly' => 2.4, 'allow_full_refund' => false, 'sold_out' => false]),
            $url.'/vms?*' => function () use (&$remark, $wrap) {
                return $wrap(['total' => 1, 'vms' => [['id' => 'vm-fixture', 'remark' => $remark]]]);
            },
            $url.'/vms/vm-fixture/port-forwards' => function (Request $request) use (&$forwards, $wrap) {
                if ($request->method() === 'GET') {
                    return $wrap($forwards);
                }
                $forwards[] = $request->data();

                return $wrap($request->data());
            },
            $url.'/vms/vm-fixture' => function () use (&$remark, $wrap) {
                return $wrap(['id' => 'vm-fixture', 'plan_id' => 'plan-fixture', 'remark' => $remark,
                    'machine_entry_host' => 'entry.example.test', 'status' => 'running', 'auto_renew' => false,
                    'credentials' => ['username' => 'root', 'password' => 'FIXTURE_ONLY']]);
            },
            $url.'/vms' => function (Request $request) use (&$remark, $wrap) {
                $remark = $request['remark'];

                return $wrap([]);
            },
        ]);
        $this->assertCreationDeploysTemplate(true);
        self::assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST' && $request->url() === $url.'/vms'));
        self::assertSame(['protocol' => 'tcp', 'guest_port' => 443, 'host_port' => 57001], $forwards[1]);
    }

    public function testInitialDeploymentRetriesWithSameCandidateAfterDownloadFailure(): void
    {
        Http::fake([]);
        $this->assertCreationDeploysTemplate(false, failFirstDownload: true);
    }

    private function assertCreationDeploysTemplate(bool $cloud, bool $failFirstDownload = false): void
    {
        if ($cloud) {
            Settings::control(['narwhal_api_key' => 'FIXTURE_ONLY']);
        }
        $group = DB::table('v2_server_group')->insertGetId(['name' => 'Fixture group']);
        Settings::control(['default_group_ids' => [$group]]);
        $template = NodeTemplates::save(['name' => 'Fixture template', 'entries' => [[
            'label' => 'Fixture node',
            'config' => ['type' => 'trojan', 'name' => 'Fixture node', 'host' => '{{server_address}}',
                'port' => '443', 'server_port' => 443, 'rate' => 1, 'show' => true, 'enabled' => true,
                'protocol_settings' => ['network' => 'tcp']],
        ]]]);
        $entryId = NodeTemplates::detail($template['id'])['entries'][0]['id'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $entryId);

        $remote = new FakeRemote();
        $remote->info = ['arch' => 'amd64'];
        $remote->started = function ($machineId) use ($remote): void {
            ServerMachine::findOrFail($machineId)->update(['last_seen_at' => time() + 1]);
            $remote->info['instance'] = DB::table('server_manager_instances')->where('native_machine_id', $machineId)->value('id');
        };
        $service = new CarrierOperations(new CarrierProvisioner(remote: $remote, probe: fn () => self::FINGERPRINT), new Locations(), $remote, function ($arch) use ($failFirstDownload) {
            static $attempt = 0;
            if ($failFirstDownload && ++$attempt === 1) {
                throw new Failure('Synthetic download failure', 502, 'download');
            }

            return ['version' => 'v-fixture', 'sha256' => str_repeat('a', 64), 'path' => '/fixture'];
        });
        $op = $service->submit('create', (string) Str::uuid(), [
            'name' => 'Fixture location',
            'carrier' => $cloud ? ['source' => 'narwhal', 'plan_id' => 'plan-fixture', 'confirm_purchase' => true,
                'quote' => ['price' => '2.40', 'currency' => 'USD', 'allow_full_refund' => false]]
                : ['source' => 'manual', 'entry_mode' => 'pinned', 'pinned_address' => 'entry.example.test',
                'fingerprint' => self::FINGERPRINT, 'connection' => ['host' => 'ssh.example.test', 'port' => 2222, 'username' => 'root', 'password' => 'FIXTURE_ONLY']],
            'deployment' => ['profile' => Profiles::defaults(), 'node_plan' => [[
                'template_id' => $template['id'], 'revision' => $template['revision'], 'entries' => [['entry_id' => $entryId]],
            ]]],
        ]);
        self::assertSame(1, $service->tick());
        if ($cloud) {
            self::assertSame('purchase_reconciling', $service->get($op['id'])['step']);
            CarrierOperations::table()->where('id', $op['id'])->update(['next_run_at' => 0]);
            self::assertSame(1, $service->tick());
        }
        if ($failFirstDownload) {
            $failed = $service->get($op['id']);
            self::assertSame('needs_review', $failed['state']);
            self::assertNotNull($failed['carrier_id']);
            self::assertSame('queued', $service->retry($op['id'])['state']);
            self::assertSame(1, $service->tick());
            self::assertSame($failed['carrier_id'], $service->get($op['id'])['carrier_id']);
            self::assertSame(1, DB::table('server_manager_instances')->count());
        }
        $done = $service->get($op['id']);
        self::assertSame('succeeded', $done['state'], json_encode($done));
        $location = Locations::get($op['location_id']);
        self::assertSame(1, $location['location']['node_count']);
        self::assertSame('entry.example.test', $location['nodes'][0]['host']);
        self::assertSame($cloud ? '57001' : '443', $location['nodes'][0]['port']);
        self::assertSame('no_users', $location['nodes'][0]['readiness']);
        if (!$cloud) {
            $carrierId = $done['carrier_id'];
            $host = Locations::row($op['location_id']);
            $original = Store::unpack(Locations::carrierRow($carrierId)->connection);
            Locations::editCarrier($carrierId, ['revision' => $host->revision, 'connection' => ['host' => $original['host'], 'port' => 2223, 'username' => 'ops']]);
            $saved = Store::unpack(Locations::carrierRow($carrierId)->connection);
            self::assertSame('ops', $saved['username']);
            self::assertSame(2223, $saved['port']);
            self::assertSame($original['password'], $saved['password']);
            self::assertSame($saved, Store::unpack(Locations::row($host->id)->connection));
        }
        $node = DB::table('v2_server')->find($location['nodes'][0]['id']);
        self::assertSame([(string) $group], json_decode($node->group_ids, true));
        DB::table('v2_server')->where('id', $node->id)->update(['group_ids' => '[]']);
        self::assertSame('no_group', Locations::get($op['location_id'])['nodes'][0]['readiness']);
    }

    public function testFailedManualPreparationCanBeReconfiguredOnSameLocation(): void
    {
        $svc = new CarrierOperations(new CarrierProvisioner(), new Locations());
        $template = NodeTemplates::save(['name' => 'Reconnect', 'entries' => [['label' => 'Node',
            'config' => ['type' => 'trojan', 'name' => 'Node', 'host' => '{{server_address}}', 'port' => '443', 'server_port' => 443, 'rate' => 1, 'protocol_settings' => ['network' => 'tcp']]]]]);
        $plan = [['template_id' => $template['id'], 'revision' => $template['revision'], 'entries' => [['entry_id' => NodeTemplates::detail($template['id'])['entries'][0]['id']]]]];
        $input = ['name' => 'Fixture', 'carrier' => ['source' => 'manual'], 'deployment' => ['profile' => Profiles::defaults(), 'node_plan' => $plan]];
        $first = $svc->submit('create', (string) Str::uuid(), $input);
        CarrierOperations::table()->where('id', $first['id'])->update(['state' => 'failed', 'step' => 'prepare']);
        $location = Locations::row($first['location_id']);
        $input += ['location_id' => $location->id, 'revision' => $location->revision];
        $next = $svc->submit('create', (string) Str::uuid(), $input);
        self::assertSame($first['location_id'], $next['location_id']);
        self::assertSame(1, DB::table('server_manager_hosts')->count());
    }

    public function testDuplicateRequestIdReusesOperationAndRejectsDifferentInput(): void
    {
        Http::fake([]);
        $operations = new CarrierOperations(new CarrierProvisioner(), new Locations());
        $id = (string) Str::uuid();
        $first = $operations->submit('upgrade_all', $id, []);
        self::assertSame($first, $operations->submit('upgrade_all', $id, []));
        self::assertSame(1, CarrierOperations::table()->count());
        Http::assertNothingSent();
        $this->expectException(Failure::class);
        $operations->submit('upgrade_all', $id, ['different' => true]);
    }
}
