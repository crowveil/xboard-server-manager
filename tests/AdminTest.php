<?php

use App\Http\Middleware\Admin;
use App\Models\Plugin as Record;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\NodeSyncService;
use App\Services\Plugin\PluginConfigService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Plugin\ServerManager\Plugin;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\ConsoleAssets;
use Plugin\ServerManager\Services\Instances;
use Plugin\ServerManager\Services\NativeConfig;
use Plugin\ServerManager\Services\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AdminTest extends ServerManagerTestCase
{
    private function dispatch(string $method, string $path, array $body = [])
    {
        $router = $this->app->make('router');
        if (! $router->has('fixture-admin-routes')) {
            $router->aliasMiddleware('admin', Admin::class);
            require dirname(__DIR__).'/ServerManager/routes/api.php';
            $router->get('/fixture-routes-registered', fn () => '')->name('fixture-admin-routes');
            $router->getRoutes()->refreshNameLookups();
        }
        $request = Request::create('https://panel.example.test/api/v1/server-manager/admin/'.$path, $method, $body);
        $this->app->instance('request', $request);

        return $router->dispatch($request);
    }

    public function testAdminRequiresSamePanelIdentityAndEnabledPluginWithoutOpeningWindow(): void
    {
        self::assertSame(403, $this->dispatch('GET', 'session')->getStatusCode());
        $this->auth->current = (object) ['is_admin' => false, 'banned' => false];
        self::assertSame(403, $this->dispatch('GET', 'session')->getStatusCode());
        $this->auth->current->is_admin = true;
        self::assertSame(200, $this->dispatch('GET', 'session')->getStatusCode());
        $this->auth->current->banned = true;
        self::assertSame(403, $this->dispatch('GET', 'session')->getStatusCode());
        $this->auth->current->banned = false;
        Record::where('code', 'server_manager')->update(['is_enabled' => false]);
        self::assertSame(403, $this->dispatch('GET', 'session')->getStatusCode());
    }

    public function testCertificateCheckIsAvailableOnlyInTheAdminConsole(): void
    {
        self::assertSame(403, $this->dispatch('POST', 'certificateRefresh')->getStatusCode());
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $response = $this->dispatch('POST', 'certificateRefresh');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $response->getData(true)['checked']);

        $this->expectException(NotFoundHttpException::class);
        $this->app->make('router')->dispatch(Request::create('/api/v1/server-manager/certificates/refresh', 'POST'));
    }

    public function testSessionAndDiagnosticsReportTheReleaseTestBaseline(): void
    {
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $expected = 'd826a3b32f73bde24acce2a3ab033c6538ce121d';
        $baseline = substr($expected, 0, 7);
        self::assertSame($baseline, $this->dispatch('GET', 'session')->getData(true)['baseline']);
        $state = $this->dispatch('GET', 'state', ['page' => 2])->getData(true);
        self::assertArrayHasKey('node_templates', $state);
        foreach (['servers', 'page', 'total'] as $key) {
            self::assertArrayNotHasKey($key, $state);
        }
        $instance = $this->carrier(str_repeat('a', 32));
        DB::table('server_manager_instances')->where('id', $instance->id)->update(['debug_until' => time() + 300]);
        $diagnostics = $this->dispatch('GET', 'diagnostics')->getData(true);
        $export = $this->dispatch('POST', 'logs/export', ['instance_id' => $instance->id])->getData(true);
        foreach ([$diagnostics, $export] as $report) {
            self::assertSame($baseline, $report['built_for']);
            self::assertSame($expected, $report['commit']);
        }
    }

    public static function retiredRoutes(): array
    {
        return [
            ['GET', 'nodeSource'],
            ['POST', 'settings'],
            ['POST', 'renew'],
            ['POST', 'close'],
            ['POST', 'create'],
            ['POST', 'edit'],
            ['POST', 'command'],
            ['POST', 'nodes/apply'],
        ];
    }

    #[DataProvider('retiredRoutes')]
    public function testRetiredRoutesAreNotRegisteredEvenForAnAdministrator(string $method, string $path): void
    {
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $this->expectException(NotFoundHttpException::class);
        $this->dispatch($method, $path);
    }

    public function testCarrierTrustRequiresAnAdministrator(): void
    {
        $this->carrier('manual-carrier', 'modern-location');
        $trust = ['request_id' => (string) Str::uuid(), 'revision' => 1, 'confirm' => true, 'fingerprint' => self::FINGERPRINT];
        $trustPath = 'carriers/manual-carrier/trust';

        $this->auth->current = (object) ['is_admin' => false, 'banned' => false];
        self::assertSame(403, $this->dispatch('POST', $trustPath, $trust)->getStatusCode());
        self::assertSame(0, CarrierOperations::table()->count());

        $this->auth->current->is_admin = true;
        $response = $this->dispatch('POST', $trustPath, $trust);
        self::assertSame(202, $response->getStatusCode(), $response->getContent());
        $op = $response->getData(true)['operation'];
        self::assertSame(['trust', 'queued', 'manual-carrier'], [$op['kind'], $op['state'], $op['carrier_id']]);
    }

    public function testSettingsAndCarrierListDoNotEchoCredentials(): void
    {
        Http::fake([]);
        $this->carrier();
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $panel = 'https://alternate.example.test';
        $response = $this->dispatch('PATCH', 'control-settings', ['panel_url' => $panel.'/', 'narwhal_api_key' => 'FIXTURE_ONLY_NARWHAL']);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertStringNotContainsString('FIXTURE_ONLY_NARWHAL', $response->getContent());
        $settings = $this->dispatch('GET', 'control-settings');
        self::assertSame(200, $settings->getStatusCode());
        self::assertSame($panel, $settings->getData(true)['panel_url']);
        $response = $this->dispatch('GET', 'carriers', ['page' => 1, 'per_page' => 1]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('carrier', $response->getContent());
        self::assertStringNotContainsString('FIXTURE_ONLY_SSH', $response->getContent());
        self::assertStringNotContainsString('password', $response->getContent());
        Http::assertNothingSent();
    }

    public function testOnlyAnAdministratorCanChangeAutomaticRestartWithABoolean(): void
    {
        $path = 'control-settings';
        $disable = ['narwhal_auto_restart' => false];
        self::assertSame(403, $this->dispatch('PATCH', $path, $disable)->getStatusCode());
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        self::assertTrue($this->dispatch('GET', $path)->getData(true)['narwhal_auto_restart']);
        self::assertFalse($this->dispatch('PATCH', $path, $disable)->getData(true)['narwhal_auto_restart']);
        self::assertSame(422, $this->dispatch('PATCH', $path, ['narwhal_auto_restart' => '1'])->getStatusCode());
        self::assertFalse($this->dispatch('PATCH', $path, ['default_group_ids' => []])->getData(true)['narwhal_auto_restart']);
        self::assertTrue($this->dispatch('PATCH', $path, ['narwhal_auto_restart' => true])->getData(true)['narwhal_auto_restart']);
        Http::assertNothingSent();
    }

    public function testReturningToARetainedVmRequiresBothIdentitiesAndExplicitDestructionConsent(): void
    {
        $path = 'locations/location/switch';
        $current = str_repeat('a', 32);
        $old = str_repeat('b', 32);
        Store::put('provider.narwhal', ['api_key' => 'FIXTURE_ONLY']);
        foreach ([$current, $old] as $index => $id) {
            $machine = ServerMachine::create(['name' => 'Cloud', 'notes' => 'ServerManager / '.$id, 'token' => 'FIXTURE_'.$index]);
            $this->carrier($id, machineId: $machine->id);
            Instances::table()->where('id', $id)->update([
                'source' => 'narwhal', 'lifecycle' => $index ? 'retained' : 'active', 'provider_vm_id' => 'vm-'.$index,
                'address' => 'cloud-'.$index.'.example.test',
                'snapshot' => Store::pack(['provider_order' => ['remark' => 'xboard-'.$index, 'plan_id' => 'plan-fixture']]),
            ]);
        }
        $data = [
            'request_id' => (string) Str::uuid(), 'revision' => 1, 'current_carrier_id' => $current,
            'carrier' => ['source' => 'retained', 'carrier_id' => $old],
            'retire_previous_cloud' => true, 'confirm_zero_refund' => true,
        ];
        self::assertSame(403, $this->dispatch('POST', $path, $data)->getStatusCode());
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        foreach ([
            ['retire_previous_cloud' => false], ['confirm_zero_refund' => '1'], ['retire_previous_cloud' => 1],
            ['current_carrier_id' => $old], ['current_carrier_id' => null], ['node_plan_mode' => 'replace'],
            ['carrier' => $data['carrier'] + ['plan_id' => 'other']], ['retire_cloud' => ['allow_zero' => true]],
        ] as $invalid) {
            self::assertSame(422, $this->dispatch('POST', $path, $invalid + $data)->getStatusCode());
        }
        self::assertSame(409, $this->dispatch('POST', $path, ['current_carrier_id' => str_repeat('c', 32)] + $data)->getStatusCode());
        self::assertSame(0, CarrierOperations::table()->count());
        $response = $this->dispatch('POST', $path, $data);
        self::assertSame(202, $response->getStatusCode(), $response->getContent());
        $op = $response->getData(true)['operation'];
        self::assertSame(['switch', 'queued', $old], [$op['kind'], $op['state'], $op['carrier_id']]);
        self::assertTrue($op['result']['rebind']);
        self::assertTrue($op['result']['confirm_zero_refund']);
        self::assertStringNotContainsString('vm-0', $response->getContent());
        self::assertSame($op, $this->dispatch('POST', $path, $data)->getData(true)['operation']);
        self::assertSame(409, $this->dispatch('POST', $path, ['confirm_zero_refund' => false] + $data)->getStatusCode());
        self::assertSame(1, CarrierOperations::table()->count());
        Http::assertNothingSent();
    }

    public function testAnAdministratorCanImportOneRedactedNodeEntry(): void
    {
        $node = Server::create([
            'name' => 'Import fixture', 'type' => 'hysteria', 'host' => 'source.example.test', 'port' => '443', 'server_port' => 443,
            'protocol_settings' => ['version' => 2, 'obfs' => ['open' => true, 'password' => 'FIXTURE_ONLY_OBFS']],
            'cert_config' => ['cert_mode' => 'content', 'key_content' => 'FIXTURE_ONLY_PRIVATE_KEY'],
        ]);
        $input = ['ids' => [$node->id]];
        self::assertSame(403, $this->dispatch('POST', 'nodes/import', $input)->getStatusCode());

        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $response = $this->dispatch('POST', 'nodes/import', $input);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $entries = $response->getData(true)['entries'];
        self::assertCount(1, $entries);
        self::assertSame('Import fixture', $entries[0]['label']);
        self::assertSame('{{server_address}}', $entries[0]['config']['host']);
        self::assertContains('cert_config.key_content', $entries[0]['protected_fields']);
        self::assertStringNotContainsString('FIXTURE_ONLY_PRIVATE_KEY', $response->getContent());
        self::assertStringNotContainsString('FIXTURE_ONLY_OBFS', $response->getContent());
    }

    public function testArchivedCarriersIncludeTheirLocationEvenAfterTheLocationIsRemoved(): void
    {
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $this->carrier('current', 'live-location');
        $this->carrier('old', 'live-location');
        $this->carrier('orphan', 'gone-location');
        DB::table('server_manager_instances')->whereIn('id', ['old', 'orphan'])->update(['lifecycle' => 'archived']);
        DB::table('server_manager_hosts')->where('id', 'live-location')->update(['name' => 'Current location']);
        DB::table('server_manager_hosts')->where('id', 'gone-location')->delete();

        $response = $this->dispatch('GET', 'carriers', ['lifecycle' => 'archived']);
        self::assertSame(200, $response->getStatusCode());
        $items = array_column($response->getData(true)['items'], null, 'id');
        self::assertCount(2, $items);
        self::assertSame(['Current location', true], [$items['old']['location_name'], $items['old']['location_available']]);
        self::assertSame(['gone-location', null, false], [$items['orphan']['location_id'], $items['orphan']['location_name'], $items['orphan']['location_available']]);
    }

    private function retiredSshMachine(string $lifecycle = 'retained'): ServerMachine
    {
        $machine = ServerMachine::create(['name' => 'Fixture machine', 'token' => 'FIXTURE_RETIRED', 'notes' => 'ServerManager / retired']);
        $this->carrier('current');
        $this->carrier('retired', machineId: $machine->id);
        Instances::table()->where('id', 'retired')->update(['lifecycle' => $lifecycle]);

        return $machine;
    }

    public function testRemovingAnSshRegistrationRequiresAdminAndConfirmationAndPreservesItsHistory(): void
    {
        Http::fake([]);
        $machine = $this->retiredSshMachine();
        $live = ServerMachine::create(['name' => $machine->name, 'token' => 'FIXTURE_LIVE', 'notes' => 'ServerManager / current'])->refresh();
        Instances::table()->where('id', 'current')->update(['native_machine_id' => $live->id]);
        DB::table('server_manager_hosts')->where('id', 'location')->update(['machine_id' => $live->id]);
        $node = Server::create(['name' => 'Serving node', 'type' => 'trojan', 'host' => 'live.example.test', 'port' => '443', 'server_port' => 443, 'machine_id' => $live->id]);
        $path = 'carriers/retired/remove-registration';
        $input = ['machine_id' => $machine->id, 'confirm' => true];
        self::assertSame(403, $this->dispatch('POST', $path, $input)->getStatusCode());
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        foreach ([['machine_id' => $machine->id], ['machine_id' => $machine->id, 'confirm' => false], ['confirm' => true]] as $invalid) {
            self::assertSame(422, $this->dispatch('POST', $path, $invalid)->getStatusCode());
        }
        self::assertNotNull(ServerMachine::find($machine->id));

        foreach ([true, false] as $removed) {
            $response = $this->dispatch('POST', $path, $input);
            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            self::assertSame($removed, $response->getData(true)['removed']);
        }
        self::assertNull(ServerMachine::find($machine->id));
        $retired = Instances::table()->where('id', 'retired')->first();
        self::assertSame(['retained', 'location', null], [$retired->lifecycle, $retired->host_id, $retired->native_machine_id]);
        self::assertSame($live->id, $node->fresh()->machine_id);
        self::assertSame($live->getAttributes(), $live->fresh()->getAttributes());
        self::assertSame([$machine->id], NodeSyncService::$notifiedMachines);
        self::assertSame(0, CarrierOperations::table()->count());
        Http::assertNothingSent();
    }

    public static function archivedRegistrations(): array
    {
        return ['orphan registration' => [true], 'already removed in XBoard' => [false]];
    }

    #[DataProvider('archivedRegistrations')]
    public function testArchivedSshRegistrationCanBeClearedAfterLocationIsGone(bool $registered): void
    {
        $machine = $this->retiredSshMachine('archived');
        Instances::table()->where('id', 'retired')->update(['entry_mode' => 'legacy_hold', 'ended_at' => 20]);
        $machine->update(['notes' => 'ServerManager 0.1.0 / location']);
        DB::table('server_manager_hosts')->where('id', 'location')->delete();
        if (! $registered) {
            $machine->delete();
        }
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $items = $this->dispatch('GET', 'carriers', ['lifecycle' => 'archived'])->getData(true)['items'];
        self::assertSame($registered ? $machine->id : null, $items[0]['native_machine_id']);
        $response = $this->dispatch('POST', 'carriers/retired/remove-registration', ['machine_id' => $machine->id, 'confirm' => true]);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertSame($registered, $response->getData(true)['removed']);
        $archived = Instances::table()->where('id', 'retired')->first();
        self::assertSame(['archived', 20, null], [$archived->lifecycle, $archived->ended_at, $archived->native_machine_id]);
    }

    public static function protectedRegistrations(): array
    {
        return [
            ['cloud', 'CARRIER_CHANGED'], ['active', 'CARRIER_CHANGED'], ['location pointer', 'REGISTRATION_IN_USE'],
            ['shared carrier', 'REGISTRATION_IN_USE'], ['shared location', 'REGISTRATION_IN_USE'], ['hidden disabled node', 'REGISTRATION_IN_USE'],
            ['unrelated machine', 'REGISTRATION_CHANGED'], ['stale machine id', 'REGISTRATION_CHANGED'], ['pending cleanup', 'LOCATION_BUSY'],
        ];
    }

    #[DataProvider('protectedRegistrations')]
    public function testRemovalPreservesProtectedMachineRegistrations(string $reason, string $code): void
    {
        $machine = $this->retiredSshMachine();
        $query = Instances::table()->where('id', 'retired');
        $location = DB::table('server_manager_hosts')->where('id', 'location');
        $expectedId = $machine->id;
        switch ($reason) {
            case 'cloud':
                $query->update(['source' => 'narwhal', 'provider_vm_id' => 'vm-example']);
                break;
            case 'active':
                $query->update(['lifecycle' => 'active']);
                break;
            case 'location pointer':
                $location->update(['instance_id' => 'retired']);
                break;
            case 'shared carrier':
                $this->carrier('neighbour', 'other', machineId: $machine->id);
                DB::table('server_manager_hosts')->where('id', 'other')->update(['machine_id' => null]);
                break;
            case 'shared location':
                $this->carrier('neighbour', 'other');
                DB::table('server_manager_hosts')->where('id', 'other')->update(['machine_id' => $machine->id]);
                break;
            case 'hidden disabled node':
                $node = Server::create(['name' => 'Native disabled node', 'type' => 'trojan', 'host' => 'private.example.test',
                    'port' => '443', 'server_port' => 443, 'enabled' => false, 'show' => false, 'machine_id' => $machine->id]);
                break;
            case 'unrelated machine':
                $machine->update(['notes' => 'Manually registered in XBoard']);
                break;
            case 'stale machine id':
                $expectedId = ServerMachine::create(['name' => $machine->name, 'token' => 'FIXTURE_OTHER'])->id;
                break;
            case 'pending cleanup':
                CarrierOperations::table()->insert(['id' => 'op', 'request_id' => (string) Str::uuid(), 'request_hash' => str_repeat('1', 64),
                    'host_id' => 'location', 'instance_id' => 'retired', 'kind' => 'cleanup', 'state' => 'waiting', 'step' => 'prepare',
                    'payload' => Store::pack([]), 'created_at' => time(), 'updated_at' => time()]);
                break;
        }
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $input = ['machine_id' => $expectedId, 'confirm' => true];
        $response = $this->dispatch('POST', 'carriers/retired/remove-registration', $input);
        self::assertSame(409, $response->getStatusCode(), $response->getContent());
        self::assertSame($code, $response->getData(true)['code']);
        self::assertSame($machine->id, $query->value('native_machine_id'));
        self::assertNotNull(ServerMachine::find($machine->id));
        self::assertNotNull(ServerMachine::find($expectedId));
        if (isset($node)) {
            self::assertSame($machine->id, $node->fresh()->machine_id);
        }
    }

    public static function manualRefundPreviews(): array
    {
        return [
            'zero amount' => ['0.00', true, false],
            'provider declined' => ['1.50', false, false],
            'traffic blocked' => ['0', true, false, true],
            'conflicting traffic preview' => ['1.50', true, false, true],
            'eligible positive refund' => ['1.50', true, true],
        ];
    }

    #[DataProvider('manualRefundPreviews')]
    public function testManualRefundHonorsThePreviewForARetainedCloudCarrier(string $amount, bool $eligible, bool $shouldRefund, bool $blocked = false): void
    {
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $this->carrier();
        $this->carrier('old-cloud');
        Store::put('provider.narwhal', ['api_key' => 'FIXTURE_ONLY']);
        DB::table('server_manager_instances')->where('id', 'old-cloud')->update([
            'source' => 'narwhal', 'lifecycle' => 'retained', 'provider_vm_id' => 'vm-fixture',
            'snapshot' => Store::pack(['provider_order' => ['remark' => 'xboard-op', 'plan_id' => 'plan-fixture']]),
        ]);
        $path = 'https://api.fuckip.me/api/v1/vms/vm-fixture';
        Http::fake([
            $path.'/refund-preview' => Http::response(['code' => 0, 'data' => ['can_refund' => $eligible, 'refund_amount' => $amount, 'traffic_blocked' => $blocked]]),
            $path => Http::response(['code' => 0, 'data' => ['id' => 'vm-fixture', 'plan_id' => 'plan-fixture', 'remark' => 'xboard-op']]),
        ]);

        $response = $this->dispatch('POST', 'carriers/old-cloud/cleanup', [
            'request_id' => (string) Str::uuid(), 'revision' => 1, 'mode' => 'refund', 'confirm' => true,
        ]);
        self::assertSame(202, $response->getStatusCode(), $response->getContent());
        $service = $this->app->make(CarrierOperations::class);
        self::assertSame(1, $service->tick());
        $operation = $service->get($response->getData(true)['operation']['id']);
        self::assertSame($shouldRefund ? 'succeeded' : 'failed', $operation['state']);
        self::assertSame($shouldRefund ? null : ($blocked ? 'REFUND_TRAFFIC_BLOCKED' : 'REFUND_NOT_AVAILABLE'), $operation['error']['code'] ?? null);
        self::assertSame($shouldRefund ? 'archived' : 'retained', DB::table('server_manager_instances')->where('id', 'old-cloud')->value('lifecycle'));
        $requests = Http::recorded()->map(fn ($pair) => [$pair[0]->method(), $pair[0]->url()])->all();
        $expected = [['GET', $path], ['GET', $path.'/refund-preview']];
        if ($shouldRefund) {
            $expected[] = ['DELETE', $path];
        }
        self::assertSame($expected, $requests);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCloudQuoteChangeAppearsOnAcceptedTaskAndDoesNotPurchase(bool $coupon): void
    {
        $base = 'https://api.fuckip.me/api/v1';
        Http::fake([$base.'/plans/plan-fixture' => Http::response(['code' => 0, 'data' => [
            'id' => 'plan-fixture', 'price' => '1.35', 'allow_full_refund' => true, 'sold_out' => false,
        ]]), $base.'/promo-codes/preview?*' => Http::sequence()
            ->push(['code' => 0, 'data' => ['is_valid' => true, 'final_amount' => 1.20]])
            ->push(['code' => 0, 'data' => ['is_valid' => true, 'final_amount' => 1.25]])]);
        $quote = ['price' => '1.20', 'currency' => 'USD', 'allow_full_refund' => true];
        $path = 'providers/narwhal/plans/plan-fixture/quote';
        self::assertSame(403, $this->dispatch('POST', $path, ['coupon_code' => 'X-15'])->getStatusCode());
        Http::assertNothingSent();
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        self::assertSame(200, $this->dispatch('PATCH', 'control-settings', ['narwhal_api_key' => 'FIXTURE_ONLY'])->getStatusCode());
        if ($coupon) {
            $response = $this->dispatch('POST', $path, ['coupon_code' => 'X-15', 'amount' => 0]);
            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            $quote = $response->getData(true)['quote'];
            self::assertSame('1.2', $quote['price']);
            self::assertSame('1.35', $quote['original_price']);
            self::assertSame('X-15', $quote['coupon_code']);
        }
        $template = \Plugin\ServerManager\Services\NodeTemplates::save(['name' => 'Quote template', 'entries' => [['label' => 'Node',
            'config' => ['type' => 'trojan', 'name' => 'Node', 'host' => '{{server_address}}', 'port' => '443', 'server_port' => 443, 'rate' => 1, 'protocol_settings' => ['network' => 'tcp']]]]]);
        $entry = \Plugin\ServerManager\Services\NodeTemplates::detail($template['id'])['entries'][0]['id'];
        $response = $this->dispatch('POST', 'locations', [
            'request_id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'Fixture location',
            'carrier' => ['source' => 'narwhal', 'plan_id' => 'plan-fixture', 'confirm_purchase' => true,
                'quote' => $quote],
            'deployment' => ['profile' => \Plugin\ServerManager\Services\Profiles::defaults(), 'node_plan' => [[
                'template_id' => $template['id'], 'revision' => $template['revision'], 'entries' => [['entry_id' => $entry]],
            ]]],
        ]);
        self::assertSame(202, $response->getStatusCode(), $response->getContent());
        $operation = $response->getData(true)['operation'];
        self::assertSame('queued', $operation['state']);
        Http::assertSentCount($coupon ? 2 : 0);
        self::assertSame(1, $this->app->make(\Plugin\ServerManager\Services\CarrierOperations::class)->tick());
        $operation = $this->dispatch('GET', 'operations/'.$operation['id'])->getData(true)['operation'];
        self::assertSame('failed', $operation['state']);
        self::assertSame('PLAN_CHANGED', $operation['error']['code']);
        $location = $this->dispatch('GET', 'locations')->getData(true)['items'][0];
        self::assertSame($operation['location_id'], $location['id']);
        self::assertSame('failed', $location['operation_state']);
        Http::assertSentCount($coupon ? 4 : 1);
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
    }

    #[TestWith([['is_valid' => false], 'COUPON_INVALID'])]
    #[TestWith([['is_valid' => true], 'COUPON_QUOTE_UNVERIFIED'])]
    public function testSwitchStopsBeforePurchaseAndReportsTheCouponFailure(array $preview, string $expected): void
    {
        $this->carrier();
        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        Store::put('provider.narwhal', ['api_key' => 'FIXTURE_ONLY']);
        $base = 'https://api.fuckip.me/api/v1';
        Http::fake([$base.'/plans/p' => Http::response(['code' => 0, 'data' => [
            'id' => 'p', 'price_monthly' => 1, 'allow_full_refund' => false, 'sold_out' => false,
        ]]), $base.'/promo-codes/preview?*' => Http::response(['code' => 0, 'data' => $preview])]);
        $response = $this->dispatch('POST', 'locations/location/switch', [
            'request_id' => (string) Str::uuid(), 'revision' => 1,
            'carrier' => ['source' => 'narwhal', 'plan_id' => 'p', 'confirm_purchase' => true,
                'quote' => ['original_price' => '1', 'price' => '0.5', 'coupon_code' => 'Half-Off', 'currency' => 'USD', 'allow_full_refund' => false]],
        ]);
        self::assertSame(202, $response->getStatusCode(), $response->getContent());
        $operations = $this->app->make(CarrierOperations::class);
        self::assertSame(1, $operations->tick());
        $result = $operations->get($response->getData(true)['operation']['id']);
        self::assertSame('failed', $result['state']);
        self::assertSame($expected, $result['error']['code']);
        self::assertStringContainsString('优惠', $result['error']['message']);
        self::assertSame('carrier', DB::table('server_manager_hosts')->where('id', 'location')->value('instance_id'));
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
    }

    public function testConsoleUrlIsReadOnlyAndNotStored(): void
    {
        $inner = new class () extends PluginConfigService {
            public array $saved = [];

            public function __construct()
            {
            }

            public function getConfig(string $pluginCode): array
            {
                return json_decode(file_get_contents(dirname(__DIR__).'/ServerManager/config.json'), true)['config'];
            }

            public function updateConfig(string $pluginCode, array $config): bool
            {
                $this->saved = $config;

                return true;
            }
        };
        $config = new NativeConfig($inner);
        self::assertSame('https://panel.example.test/plugins/server_manager/console.html', $config->getConfig('server_manager')['console_url']['value']);
        self::assertTrue($config->getConfig('server_manager')['console_url']['readonly']);
        self::assertTrue($config->updateConfig('server_manager', ['console_url' => 'https://bad.example.test', 'console_open' => true, 'other' => 1]));
        self::assertSame(['other' => 1], $inner->saved);
    }

    public function testStaticAssetsPublishRepairAndRemoveWithoutNetwork(): void
    {
        Http::fake([]);
        $plugin = new Plugin('server_manager');
        $plugin->install();
        self::assertTrue(ConsoleAssets::healthy());
        unlink(public_path('plugins/server_manager/kit.js'));
        self::assertFalse(ConsoleAssets::healthy());
        $plugin->update('0.1.0', '0.2.0');
        self::assertTrue(ConsoleAssets::healthy());
        $plugin->cleanup();
        self::assertFalse(is_dir(public_path('plugins/server_manager')));
        Http::assertNothingSent();
    }

    public function testBootRepairsLegacyPublicFilesAndLeavesCompleteInstallationAlone(): void
    {
        $target = public_path('plugins/server_manager');
        mkdir($target, 0755, true);
        foreach (['console.html', 'console.js', 'console.css'] as $legacyFile) {
            file_put_contents($target.'/'.$legacyFile, 'legacy');
        }
        $plugin = new Plugin('server_manager');
        $plugin->boot();
        self::assertTrue(ConsoleAssets::healthy());

        $kit = $target.'/kit.js';
        touch($kit, 1234567890);
        $plugin->boot();
        clearstatcache(true, $kit);
        self::assertSame(1234567890, filemtime($kit));

        unlink($target.'/kit.css');
        Record::where('code', 'server_manager')->update(['is_enabled' => false]);
        $plugin->boot();
        self::assertFileDoesNotExist($target.'/kit.css');
        Record::where('code', 'server_manager')->update(['is_enabled' => true]);
        $plugin->boot();
        self::assertTrue(ConsoleAssets::healthy());
    }
}
