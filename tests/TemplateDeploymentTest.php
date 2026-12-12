<?php

use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\NodeTemplates;
use Plugin\ServerManager\Services\Profiles;
use Plugin\ServerManager\Services\Store;
use Plugin\ServerManager\Services\Worker;

final class TemplateDeploymentTest extends ServerManagerTestCase
{
    private CarrierOperations $service;
    private FakeRemote $remote;
    private ServerMachine $machine;
    private array $old;
    private array $next;
    private array $ids;
    private int $unmanaged;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        $this->machine = ServerMachine::create(['name' => 'Original', 'token' => 'FIXTURE_ORIGINAL', 'last_seen_at' => time()]);
        $this->carrier(machineId: $this->machine->id);
        DB::table('server_manager_hosts')->where('id', 'location')->update(['profile' => json_encode(Profiles::defaults())]);
        $this->old = $this->template('Original', [443, 445, 447]);
        $this->next = $this->template('Replacement', [443]);
        $this->ids = array_column(NodeTemplates::applyLocked('location', $this->old, null), 'id');
        Server::findOrFail($this->ids[1])->update(['show' => false]);
        Server::findOrFail($this->ids[2])->update(['enabled' => false, 'show' => false]);
        $this->unmanaged = DB::table('v2_server')->insertGetId(['machine_id' => $this->machine->id, 'type' => 'trojan', 'name' => 'Hand edited',
            'host' => 'old.example.test', 'port' => '8080', 'server_port' => 8080, 'enabled' => true, 'show' => true, 'protocol_settings' => '{}']);
        $this->remote = new FakeRemote();
        $this->remote->info = ['arch' => 'amd64'];
        $this->remote->started = function ($machineId) {
            ServerMachine::findOrFail($machineId)->update(['last_seen_at' => time() + 5]);
            $this->remote->info['instance'] = DB::table('server_manager_instances')->where('native_machine_id', $machineId)->value('id');
        };
        $this->service = new CarrierOperations(
            new CarrierProvisioner(remote: $this->remote, probe: fn () => self::FINGERPRINT),
            new Locations(),
            $this->remote,
            fn () => ['version' => 'test', 'path' => '/fixture', 'sha256' => str_repeat('a', 64)]
        );
    }

    private function template(string $name, array $ports): array
    {
        $entries = array_map(fn ($port) => ['label' => $name.' '.$port, 'config' => [
            'type' => 'trojan', 'name' => $name.' '.$port, 'host' => '{{server_address}}', 'port' => (string) $port, 'server_port' => $port,
            'rate' => 1, 'show' => true, 'enabled' => true, 'protocol_settings' => ['network' => 'tcp'],
        ]], $ports);
        $template = NodeTemplates::save(['name' => $name, 'entries' => $entries]);
        return [['template_id' => $template['id'], 'revision' => $template['revision'],
            'entries' => array_map(fn ($e) => ['entry_id' => $e['id']], NodeTemplates::detail($template['id'])['entries'])]];
    }

    private function change(array $plan, bool $switch = false, bool $heartbeat = true): array
    {
        $input = ['location_id' => 'location', 'revision' => Locations::row('location')->revision];
        if ($plan) {
            $input += ['node_plan_mode' => 'replace', 'node_plan' => $plan];
        }
        if ($switch) {
            $input['carrier'] = ['source' => 'manual', 'entry_mode' => 'pinned', 'pinned_address' => 'next.example.test',
                'fingerprint' => self::FINGERPRINT, 'connection' => ['host' => 'next-ssh.example.test', 'port' => 22, 'username' => 'root', 'password' => 'FIXTURE_ONLY']];
        }
        if (!$switch) {
            $this->machine->update(['last_seen_at' => time() - 5]);
        }
        $op = $this->service->submit($switch ? 'switch' : 'deploy', (string) Str::uuid(), $input);
        $this->service->tick();
        if (!$switch && $heartbeat) {
            // Model an actual post-publication heartbeat, independent of the time taken to build the fixtures.
            $waiting = $this->service->get($op['id']);
            self::assertSame(['waiting', 'verify'], [$waiting['state'], $waiting['step']], json_encode($waiting));
            $row = CarrierOperations::table()->where('id', $op['id']);
            $published = Store::unpack($row->value('payload'))['publication']['time'];
            $this->machine->update(['last_seen_at' => $published + 1]);
            $row->update(['next_run_at' => 0]);
            $this->service->tick();
        }
        return $this->service->get($op['id']);
    }

    private function flags(int $id): array
    {
        $node = Server::findOrFail($id);
        return [(bool) $node->enabled, (bool) $node->show];
    }

    public function testAuthenticatedPreviewUsesTheEffectiveLocationNameAndWritesNothing(): void
    {
        $router = $this->app->make('router');
        $router->aliasMiddleware('admin', App\Http\Middleware\Admin::class);
        require dirname(__DIR__).'/ServerManager/routes/api.php';
        $preview = function (array $input) use ($router) {
            $r = Illuminate\Http\Request::create('/api/v1/server-manager/admin/node-plans/preview', 'POST', $input + ['node_plan' => $this->next]);
            $this->app->instance('request', $r);
            return $router->dispatch($r);
        };
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->toJson(), [
            'server_manager_state', 'server_manager_hosts', 'server_manager_operations', 'server_manager_node_bindings', 'v2_server',
        ]);
        $before = $snapshot();
        self::assertSame(403, $preview(['name' => 'New'])->getStatusCode());
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        self::assertSame('NewA', $preview(['name' => 'New'])->getData(true)['entries'][0]['name']);
        self::assertSame('Fixture locationD', $preview(['location_id' => 'location', 'name' => 'Wrong name'])->getData(true)['entries'][0]['name']);
        self::assertSame($before, $snapshot());
        $op = $this->service->submit('create', (string) Str::uuid(), ['name' => 'Pending', 'carrier' => ['source' => 'manual'],
            'deployment' => ['profile' => Profiles::defaults(), 'node_plan' => $this->next]]);
        CarrierOperations::table()->where('id', $op['id'])->update(['state' => 'failed', 'step' => 'prepare']);
        $before = $snapshot();
        self::assertSame('RenamedA', $preview(['location_id' => $op['location_id'], 'name' => 'Renamed'])->getData(true)['entries'][0]['name']);
        self::assertSame($before, $snapshot());
    }

    public function testTemplateReusesPortAndIdsAndRestoresOriginalVisibility(): void
    {
        $beforeManual = Server::findOrFail($this->unmanaged)->getAttributes();
        $first = $this->change($this->next);
        self::assertSame('succeeded', $first['state'], json_encode($first));
        foreach ($this->ids as $id) {
            self::assertSame([false, false], $this->flags($id));
        }
        $nextId = DB::table('server_manager_node_bindings')->where('template_id', $this->next[0]['template_id'])->value('node_id');
        self::assertSame([true, true], $this->flags($nextId));
        $detail = array_column(Locations::get('location')['nodes'], null, 'id');
        self::assertFalse($detail[$this->ids[1]]['template_restore_show']);
        self::assertTrue($detail[$this->ids[1]]['template_restore_enabled']);
        self::assertNull($detail[$this->unmanaged]['template_id']);
        $second = $this->change($this->old);
        self::assertSame('succeeded', $second['state'], json_encode($second));
        self::assertSame([true, true], $this->flags($this->ids[0]));
        self::assertSame([true, false], $this->flags($this->ids[1]));
        self::assertSame([false, false], $this->flags($this->ids[2]));
        self::assertSame([false, false], $this->flags($nextId));
        self::assertSame($beforeManual, Server::findOrFail($this->unmanaged)->getAttributes());
        self::assertSame(4, DB::table('server_manager_node_bindings')->count());
        self::assertSame(0, CarrierOperations::table()->where('kind', 'cleanup')->count());
        Http::assertNothingSent();
    }

    public function testSwitchWithReplacementKeepsHandMadeNodesAndMovesOnlyTheirEndpoint(): void
    {
        $old = Server::findOrFail($this->unmanaged);
        $result = $this->change($this->next, true);
        self::assertSame('succeeded', $result['state'], json_encode($result));
        $new = $old->fresh();
        self::assertNotEquals($old->machine_id, $new->machine_id);
        self::assertSame('next.example.test', $new->host);
        self::assertSame([$old->name, $old->port, $old->protocol_settings], [$new->name, $new->port, $new->protocol_settings]);
        self::assertSame([true, true], $this->flags($this->unmanaged));
        self::assertSame([false, false], $this->flags($this->ids[0]));
        self::assertSame('retained', Locations::carrierRow('carrier')->lifecycle);
        Http::assertNothingSent();
    }

    public function testSwitchKeepingTheSelectionIgnoresPortsOfSuspendedBindings(): void
    {
        self::assertSame('succeeded', $this->change($this->next)['state']);
        $op = $this->change([], true);
        self::assertSame('succeeded', $op['state'], json_encode($op));
        self::assertSame([false, false], $this->flags($this->ids[0]));
        self::assertTrue(Locations::get('location')['nodes'][0]['template_suspended']);
    }

    public function testFailedCombinedSwitchRestoresTheOldCarrierAndOriginalNodeFields(): void
    {
        App\Services\ServerService::$usersByNode[$this->unmanaged] = [1];
        $this->remote->listening = false;
        $op = $this->change($this->next, true);
        self::assertSame(['waiting', 'verify'], [$op['state'], $op['step']], json_encode($op));
        $payload = Store::unpack(CarrierOperations::table()->where('id', $op['id'])->value('payload'));
        $payload['verify_started'] = time() - Worker::grace() - 2;
        CarrierOperations::table()->where('id', $op['id'])->update(['payload' => Store::pack($payload), 'next_run_at' => 0]);
        $this->service->tick();
        self::assertSame('rolled_back', $this->service->get($op['id'])['state']);
        self::assertSame('carrier', Locations::row('location')->instance_id);
        self::assertSame('active', Locations::carrierRow('carrier')->lifecycle);
        self::assertSame('retained', Locations::carrierRow($op['carrier_id'])->lifecycle);
        self::assertSame([true, true], $this->flags($this->ids[0]));
        self::assertSame([true, false], $this->flags($this->ids[1]));
        self::assertSame('old.example.test', Server::findOrFail($this->unmanaged)->host);
        $new = Server::findOrFail(DB::table('server_manager_node_bindings')->where('template_id', $this->next[0]['template_id'])->value('node_id'));
        self::assertEquals($this->machine->id, $new->machine_id);
        self::assertSame([false, false], $this->flags($new->id));
        self::assertSame(0, CarrierOperations::table()->where('kind', 'cleanup')->count());
        $this->remote->listening = true;
        App\Services\ServerService::$usersByNode = [];
        self::assertSame('succeeded', $this->change($this->next)['state']);
        self::assertSame('old.example.test', $new->fresh()->host);
        Http::assertNothingSent();
    }

    public function testFailedAcceptanceRestoresOldServiceAndKeepsNewNodeDisabledForRetry(): void
    {
        $op = $this->change($this->next, heartbeat: false);
        self::assertSame('verify', $op['step'], json_encode($op));
        $payload = Store::unpack(CarrierOperations::table()->where('id', $op['id'])->value('payload'));
        $payload['verify_started'] = time() - Worker::grace() - 2;
        CarrierOperations::table()->where('id', $op['id'])->update(['payload' => Store::pack($payload), 'next_run_at' => 0]);
        $this->service->tick();
        self::assertSame('rolled_back', $this->service->get($op['id'])['state']);
        self::assertSame([true, true], $this->flags($this->ids[0]));
        self::assertSame([true, false], $this->flags($this->ids[1]));
        $nextId = DB::table('server_manager_node_bindings')->where('template_id', $this->next[0]['template_id'])->value('node_id');
        self::assertSame([false, false], $this->flags($nextId));
        self::assertSame('succeeded', $this->change($this->next)['state']);
        self::assertSame([true, true], $this->flags($nextId));
        self::assertSame(4, DB::table('server_manager_node_bindings')->count());
        Http::assertNothingSent();
    }

    public function testNewSelectionCannotTakeANativeNodesPortAndCreationRequiresTemplates(): void
    {
        $this->next[0]['entries'][0]['server_port'] = 8080;
        $op = $this->change($this->next, true);
        self::assertSame(['failed', 'PORT_UNAVAILABLE'], [$op['state'], $op['error']['code']]);
        self::assertSame([true, true], $this->flags($this->ids[0]));
        self::assertSame([], $this->remote->calls);
        try {
            $this->service->submit('create', (string) Str::uuid(), ['deployment' => ['node_plan' => []]]);
            self::fail('Missing templates must not create a location');
        } catch (Failure $e) {
            self::assertSame('TEMPLATE_REQUIRED', $e->kind);
        }
        self::assertSame(1, DB::table('server_manager_hosts')->count());
        Http::assertNothingSent();
    }
}
