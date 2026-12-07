<?php

use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\Profiles;

final class RuntimeProfileTest extends ServerManagerTestCase
{
    private CarrierOperations $service;
    private FakeRemote $remote;
    private ServerMachine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        $this->machine = ServerMachine::create(['name' => 'Original', 'token' => 'FIXTURE_MACHINE', 'last_seen_at' => time()]);
        $this->carrier(machineId: $this->machine->id);
        DB::table('server_manager_hosts')->where('id', 'location')->update(['profile' => json_encode(Profiles::defaults())]);
        $this->remote = new FakeRemote();
        $this->remote->info = ['instance' => 'carrier', 'arch' => 'amd64', 'binary' => '1', 'running' => '1'];
        $this->remote->started = function ($machineId) {
            ServerMachine::findOrFail($machineId)->update(['last_seen_at' => time() + 5]);
            $this->remote->info = ['instance' => DB::table('server_manager_instances')->where('native_machine_id', $machineId)->value('id'),
                'arch' => 'amd64', 'binary' => '1', 'running' => '1'];
        };
        $this->service = new CarrierOperations(
            new CarrierProvisioner(remote: $this->remote, probe: fn () => self::FINGERPRINT),
            new Locations(),
            $this->remote,
            fn () => ['version' => 'fixture', 'path' => '/fixture', 'sha256' => str_repeat('b', 64)]
        );
    }

    private function template(array $overrides = []): array
    {
        $id = bin2hex(random_bytes(16));
        $profile = array_replace(Profiles::defaults(), $overrides);
        DB::table('server_manager_templates')->insert(['id' => $id, 'name' => 'Fixture template', 'profile' => json_encode($profile), 'created_at' => time()]);
        return array_column(Profiles::all(), null, 'id')[$id];
    }

    private function input(array $template): array
    {
        return ['location_id' => 'location', 'revision' => Locations::row('location')->revision,
            'runtime_template' => array_intersect_key($template, array_flip(['id', 'revision']))];
    }

    public static function sources(): array
    {
        return [['manual'], ['narwhal']];
    }

    #[DataProvider('sources')]
    public function testCurrentCarrierAppliesOnlyItsRuntimeThenVerifiesAndCommits(string $source): void
    {
        DB::table('server_manager_instances')->where('id', 'carrier')->update(['source' => $source]);
        $template = $this->template(['gomemlimit' => '64MiB']);
        $input = $this->input($template);
        $id = (string) Str::uuid();
        $op = $this->service->submit('runtime_profile', $id, $input);
        $this->remote->started = null;
        $this->service->tick();
        self::assertSame('profile_verify', $this->service->get($op['id'])['step']);
        self::assertSame(Profiles::defaults(), json_decode(Locations::row('location')->profile, true));
        $this->machine->update(['last_seen_at' => time() + 5]);
        CarrierOperations::table()->where('id', $op['id'])->update(['next_run_at' => 0]);
        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($op['id'])['state']);
        self::assertSame('64MiB', $this->remote->profiles[0]['gomemlimit']);
        self::assertSame($template['id'], Locations::get('location')['location']['runtime_template']['id']);
        self::assertContains('profile_commit', $this->remote->calls);
        self::assertNotContains(['upload', 'fixture'], $this->remote->calls);
        self::assertSame($op['id'], $this->service->submit('runtime_profile', $id, $input)['id']);
        $this->remote->calls = [];
        $again = $this->service->submit('runtime_profile', (string) Str::uuid(), $this->input($template));
        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($again['id'])['state']);
        self::assertSame([], $this->remote->calls);
        Http::assertNothingSent();
    }

    public function testPollingOnlyChangeUsesNoRemoteAndRejectsStaleTemplateOrLocation(): void
    {
        $template = $this->template(['check_minutes' => 7]);
        $input = $this->input($template);
        $op = $this->service->submit('runtime_profile', (string) Str::uuid(), $input);
        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($op['id'])['state']);
        self::assertSame([], $this->remote->calls);
        self::assertSame(7, json_decode(Locations::row('location')->profile, true)['check_minutes']);
        try {
            $this->service->submit('runtime_profile', (string) Str::uuid(), $input);
            self::fail('旧位置修订必须拒绝');
        } catch (Failure $e) {
            self::assertSame('STALE_REVISION', $e->kind);
        }
        DB::table('server_manager_templates')->where('id', $template['id'])->update(['name' => 'Changed']);
        try {
            $this->service->submit('runtime_profile', (string) Str::uuid(), $this->input($template));
            self::fail('旧运行模板修订必须拒绝');
        } catch (Failure $e) {
            self::assertSame('RUNTIME_TEMPLATE_CHANGED', $e->kind);
        }
    }

    public function testFailedAcceptanceRetriesOnlyRollbackAndKeepsCurrentProfile(): void
    {
        $template = $this->template(['gomemlimit' => '80MiB']);
        $op = $this->service->submit('runtime_profile', (string) Str::uuid(), $this->input($template));
        $this->remote->started = function ($machineId) use ($template) {
            DB::table('server_manager_templates')->where('id', $template['id'])->delete();
            ServerMachine::findOrFail($machineId)->update(['last_seen_at' => time() + 5]);
        };
        $this->remote->profileHook = function ($action) {
            if ($action === 'restore') {
                throw new Failure('Fixture rollback transport interrupted', 502, 'SSH_UNAVAILABLE');
            }
        };
        $this->service->tick();
        $pending = $this->service->get($op['id']);
        self::assertSame(['needs_review', 'profile_rollback'], [$pending['state'], $pending['step']]);
        self::assertSame(Profiles::defaults(), json_decode(Locations::row('location')->profile, true));
        $other = $this->template(['gomemlimit' => '90MiB']);
        try {
            $this->service->submit('runtime_profile', (string) Str::uuid(), $this->input($other));
            self::fail('未核实回退不能提交其他变更');
        } catch (Failure $e) {
            self::assertSame('LOCATION_BUSY', $e->kind);
        }
        $this->remote->profileHook = null;
        $this->service->retry($op['id']);
        $this->service->tick();
        self::assertSame('rolled_back', $this->service->get($op['id'])['state']);
        self::assertCount(1, $this->remote->profiles);
        self::assertSame('low64', Locations::get('location')['location']['runtime_template']['id']);
    }

    private function switchCarrier(array $template): array
    {
        $this->remote->info = ['arch' => 'amd64'];
        return $this->service->submit('switch', (string) Str::uuid(), $this->input($template) + [
            'carrier' => ['source' => 'manual', 'entry_mode' => 'pinned', 'pinned_address' => 'new.example.test', 'fingerprint' => self::FINGERPRINT,
                'connection' => ['host' => 'new-ssh.example.test', 'port' => 22, 'username' => 'root', 'password' => 'FIXTURE_ONLY']],
        ]);
    }

    public function testCandidateRunsChosenProfileBeforeLocationCommits(): void
    {
        $template = $this->template(['kernel' => 'xray']);
        $op = $this->switchCarrier($template);
        $this->remote->profileHook = function ($action) {
            if ($action === 'status') {
                self::assertSame('singbox', json_decode(Locations::row('location')->profile, true)['kernel']);
            }
        };
        $this->service->tick();
        $finished = $this->service->get($op['id']);
        self::assertSame('succeeded', $finished['state'], json_encode($finished));
        self::assertSame('xray', $this->remote->profiles[0]['kernel']);
        self::assertSame('xray', json_decode(Locations::row('location')->profile, true)['kernel']);
        self::assertSame($template['id'], Locations::get('location')['location']['runtime_template']['id']);
        Http::assertNothingSent();
    }

    public function testBackupFailurePermitsReplacementAndOldRetrySkipsTheNewCarrier(): void
    {
        $template = $this->template(['gomemlimit' => '80MiB']);
        $original = $this->service->submit('runtime_profile', (string) Str::uuid(), $this->input($template));
        $this->remote->profileHook = function ($action) {
            if ($action === 'prepare') {
                throw new Failure('Fixture backup transport interrupted', 502, 'SSH_UNAVAILABLE');
            }
        };
        $this->service->tick();
        self::assertSame('needs_review', $this->service->get($original['id'])['state']);
        self::assertNotContains('apply', $this->remote->calls);
        $replacement = $this->switchCarrier($template);
        $this->service->tick();
        self::assertSame('succeeded', $this->service->get($replacement['id'])['state']);
        $this->remote->calls = [];
        $this->service->retry($original['id']);
        $this->service->tick();
        self::assertSame('skipped', $this->service->get($original['id'])['state']);
        self::assertSame([], $this->remote->calls);
    }

    public function testFailedCandidateRuntimeVerificationRestoresPreviousCarrierAndSettings(): void
    {
        $op = $this->switchCarrier($this->template(['gomemlimit' => '80MiB']));
        $this->remote->profileHook = function ($action) {
            if ($action === 'status') {
                // The expected files exist, but the running process retained the old Go settings.
                $this->remote->processHash = Profiles::processHash(Profiles::defaults());
            }
        };
        $this->service->tick();
        self::assertSame('rolled_back', $this->service->get($op['id'])['state']);
        self::assertSame('RUNTIME_CONFIG_UNVERIFIED', $this->service->get($op['id'])['error']['code']);
        self::assertSame('carrier', Locations::row('location')->instance_id);
        self::assertSame(Profiles::defaults(), json_decode(Locations::row('location')->profile, true));
        self::assertSame('low64', Locations::get('location')['location']['runtime_template']['id']);
        self::assertNotContains('remove', $this->remote->calls);
        Http::assertNothingSent();
    }

    public function testSwitchRejectsUnsupportedExistingProtocolBeforeContactingCandidate(): void
    {
        DB::table('v2_server')->insert(['machine_id' => $this->machine->id, 'type' => 'anytls', 'name' => 'Fixture node',
            'host' => 'old.example.test', 'port' => '443', 'server_port' => 443, 'enabled' => true, 'protocol_settings' => '{}']);
        $op = $this->switchCarrier($this->template(['kernel' => 'xray']));
        $this->service->tick();
        self::assertSame('RUNTIME_PROTOCOL_INCOMPATIBLE', $this->service->get($op['id'])['error']['code']);
        self::assertSame('carrier', Locations::row('location')->instance_id);
        self::assertSame([], $this->remote->calls);
        Http::assertNothingSent();
    }
}
