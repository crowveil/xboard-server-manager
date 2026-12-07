<?php

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/HarnessModels.php';
require __DIR__.'/Fakes.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $path = __DIR__.'/upstream/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

function admin_setting($key, $default = null)
{
    return ['app_url' => 'https://panel.example.test'][$key] ?? $default;
}

abstract class ServerManagerTestCase extends TestCase
{
    protected const FINGERPRINT = 'SHA256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected Application $app;
    protected string $runtime;
    protected TestAuth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtime = __DIR__.'/runtime/'.bin2hex(random_bytes(8));
        mkdir($this->runtime, 0700, true);
        $this->app = new Application(dirname(__DIR__));
        $this->app->useStoragePath($this->runtime);
        $this->app->usePublicPath($this->runtime.'/public');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('db.transactions', new Illuminate\Database\DatabaseTransactionsManager());
        $this->app->instance('request', Request::create('https://panel.example.test'));
        $this->app->instance('config', new Repository([
            'app' => ['key' => 'base64:'.base64_encode(str_repeat('t', 32)), 'cipher' => 'AES-256-CBC', 'locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'view' => ['paths' => [], 'compiled' => $this->runtime],
        ]));
        foreach ([
            Illuminate\Events\EventServiceProvider::class,
            Illuminate\Filesystem\FilesystemServiceProvider::class,
            Illuminate\Database\DatabaseServiceProvider::class,
            Illuminate\Cache\CacheServiceProvider::class,
            Illuminate\Encryption\EncryptionServiceProvider::class,
            Illuminate\Routing\RoutingServiceProvider::class,
            Illuminate\View\ViewServiceProvider::class,
            Illuminate\Translation\TranslationServiceProvider::class,
            Illuminate\Validation\ValidationServiceProvider::class,
        ] as $provider) {
            $this->app->register($provider);
        }
        $this->auth = new TestAuth();
        $this->app->instance('auth', $this->auth);
        $this->app->boot();
        Request::macro('validate', function (array $rules): array {
            return Illuminate\Support\Facades\Validator::make($this->all(), $rules)->validate();
        });
        Http::preventStrayRequests();
        App\Services\NodeSyncService::$notified = [];
        App\Services\NodeSyncService::$notifiedMachines = [];
        App\Services\ServerService::$usersByNode = [];
        HarnessSchema::create();
        App\Models\Plugin::create(['name' => 'Fixture', 'code' => 'server_manager', 'version' => Plugin\ServerManager\Services\Settings::version(), 'type' => 'feature', 'is_enabled' => true]);
        $this->migrate();
    }

    protected function tearDown(): void
    {
        $this->app->make('files')->deleteDirectory($this->runtime);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    protected function migrate(): void
    {
        $files = glob(dirname(__DIR__).'/ServerManager/database/migrations/*.php');
        foreach ($files as $file) {
            (require $file)->up();
        }
    }

    protected function carrier(string $id = 'carrier', string $location = 'location', string $mode = 'pinned', ?int $machineId = null): object
    {
        $connection = Plugin\ServerManager\Services\Store::pack(['host' => 'ssh.example.test', 'port' => 2222, 'username' => 'root', 'password' => 'FIXTURE_ONLY_SSH']);
        $host = Illuminate\Support\Facades\DB::table('server_manager_hosts');
        if (! $host->where('id', $location)->exists()) {
            $host->insert(['id' => $location, 'instance_id' => $id, 'machine_id' => $machineId, 'name' => 'Fixture location', 'endpoint' => 'fixture-'.$location, 'connection' => $connection, 'profile' => '{}', 'fingerprint' => self::FINGERPRINT, 'created_at' => 10, 'updated_at' => 10]);
        }
        $instances = Illuminate\Support\Facades\DB::table('server_manager_instances');
        $instances->insert(['id' => $id, 'host_id' => $location, 'name' => 'Fixture carrier', 'address' => 'ssh.example.test', 'port' => 2222, 'fingerprint' => self::FINGERPRINT, 'created_at' => 10, 'source' => 'manual', 'entry_mode' => $mode, 'entry_address' => 'old.example.test', 'pinned_address' => 'old.example.test', 'connection' => $connection, 'native_machine_id' => $machineId, 'lifecycle' => $host->where('id', $location)->value('instance_id') === $id ? 'active' : 'candidate']);

        return $instances->where('id', $id)->first();
    }
}
