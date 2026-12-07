<?php

use App\Models\Server;
use App\Services\NodeSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\ServerManager\Commands\RefreshCertificates;
use Plugin\ServerManager\Plugin;
use Plugin\ServerManager\Services\CertificateAccess;
use Plugin\ServerManager\Services\Certificates;
use Plugin\ServerManager\Services\Store;
use Symfony\Component\Console\Tester\CommandTester;

final class CertificateTest extends ServerManagerTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $this->runtime.'/certificate-source';
        mkdir($this->directory);
    }

    public function testDefaultRootAndExistingCustomRootsSurviveRemovalOfCallbackSettings(): void
    {
        self::assertSame(['roots' => ['/certificates']], CertificateAccess::settings());
        $roots = [realpath($this->directory)];
        Store::put('certificate_settings', ['roots' => $roots, 'allowed_ips' => ['127.0.0.1'], 'enabled' => false]);
        self::assertSame(['roots' => $roots], CertificateAccess::settings());
        self::assertSame(['roots' => $roots], CertificateAccess::save(['roots' => $roots]));
    }

    public function testScheduledCommandRetriesHalfWrittenRenewalOnReadOnlyMount(): void
    {
        $schedule = new Schedule();
        (new Plugin('server_manager'))->schedule($schedule);
        $command = new RefreshCertificates();
        $command->setLaravel($this->app);
        self::assertSame('server-manager:refresh-certificates', $command->getName());
        $event = collect($schedule->events())->first(fn ($event) => str_contains($event->command, $command->getName()));
        self::assertNotNull($event);
        self::assertSame('*/5 * * * *', $event->expression);
        $runner = new CommandTester($command);

        $old = $this->pair();
        $id = $this->register($old);
        $node = $this->bind($id);
        self::assertSame(0, $runner->execute([]));
        $checkpoint = Certificates::read($id)['synced_digest'];
        NodeSyncService::$notified = [];

        unlink($this->directory.'/fullchain.pem');
        self::assertNotSame(0, $runner->execute([]));
        self::assertSame($checkpoint, Certificates::read($id)['synced_digest']);
        self::assertSame($old['cert_content'], $node->refresh()->cert_config['cert_content']);

        $issuer = $this->pair();
        $new = $this->pair($issuer);
        $new['cert_content'] .= $issuer['cert_content'];
        file_put_contents($this->directory.'/fullchain.pem', $new['cert_content']);
        // Simulate a mounted source. A root-runner can still create files under 0555,
        // so also verify the directory contents and the legacy checksum after scanning.
        $legacyMarker = $this->directory.'/server-manager-'.$id.'.sha256';
        file_put_contents($legacyMarker, "legacy checksum\n");
        chmod($this->directory, 0555);
        try {
            self::assertNotSame(0, $runner->execute([]));
            self::assertSame($checkpoint, Certificates::read($id)['synced_digest']);
            self::assertSame($old['cert_content'], $node->refresh()->cert_config['cert_content']);
            self::assertSame([], NodeSyncService::$notified);

            file_put_contents($this->directory.'/privkey.pem', $new['key_content']);
            file_put_contents($this->directory.'/fullchain.pem', $new['cert_content']."-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");
            self::assertNotSame(0, $runner->execute([]));
            self::assertSame($checkpoint, Certificates::read($id)['synced_digest']);

            file_put_contents($this->directory.'/fullchain.pem', $new['cert_content']);
            self::assertSame(0, $runner->execute([]));
            self::assertSame($new['cert_content'], $node->refresh()->cert_config['cert_content']);
            self::assertSame([$node->id], NodeSyncService::$notified);
            self::assertNotSame($checkpoint, Certificates::read($id)['synced_digest']);
            self::assertSame(0, $runner->execute([]));
            self::assertSame([$node->id], NodeSyncService::$notified);
            self::assertSame("legacy checksum\n", file_get_contents($legacyMarker));
            self::assertSame(['.', '..', 'fullchain.pem', 'privkey.pem', basename($legacyMarker)], scandir($this->directory));
        } finally {
            chmod($this->directory, 0755);
        }
    }

    public function testTrimmedPemStillMatchesTheBindingWhenRetryingAPartialRenewal(): void
    {
        $old = $this->pair();
        $id = $this->register($old);
        $node = $this->bind($id);
        $config = $node->cert_config;
        $config['cert_content'] = rtrim($config['cert_content']);
        $config['key_content'] = rtrim($config['key_content']);
        $node->update(['cert_config' => $config]);

        $new = $this->pair();
        $this->writePair($new);
        $payload = array_replace(Certificates::read($id), $new, ['revision' => bin2hex(random_bytes(32))]);
        unset($payload['id'], $payload['synced_digest']);
        DB::table('server_manager_certificates')->where('id', $id)->update(['payload' => Store::pack($payload)]);
        $result = Certificates::refreshAll();
        self::assertSame(0, $result['failed']);
        self::assertSame(1, $result['updated_nodes']);
        self::assertSame($new['cert_content'], $node->refresh()->cert_config['cert_content']);
        self::assertSame('panel_updated', DB::table('server_manager_certificate_nodes')->where('node_id', $node->id)->value('status'));
        self::assertSame(1, Certificates::refreshAll()['unchanged']);
    }

    public static function managedFields(): array
    {
        return [['sni'], ['cert_content'], ['key_content']];
    }

    #[DataProvider('managedFields')]
    public function testRealNodeEditsArePreservedAndIncompleteRenewalIsRetried(string $field): void
    {
        $id = $this->register($this->pair());
        $untouched = $this->bind($id);
        $edited = $this->bind($id);
        Certificates::refreshAll();
        $checkpoint = Certificates::read($id)['synced_digest'];
        $managedCert = $edited->cert_config;
        $managedProtocol = $edited->protocol_settings;
        $manualCert = $managedCert;
        $manualProtocol = $managedProtocol;
        if ($field === 'sni') {
            $manualProtocol['tls']['server_name'] = 'manual.example.test';
        } else {
            $manualCert[$field] = $this->pair()[$field];
        }
        $edited->update(['cert_config' => $manualCert, 'protocol_settings' => $manualProtocol]);

        $new = $this->pair();
        $this->writePair($new);
        $result = Certificates::refreshAll();
        self::assertSame(1, $result['failed']);
        self::assertSame(1, $result['updated_nodes']);
        self::assertSame($checkpoint, Certificates::read($id)['synced_digest']);
        self::assertSame($new['cert_content'], $untouched->refresh()->cert_config['cert_content']);
        self::assertTrue($manualCert === $edited->refresh()->cert_config);
        self::assertSame($manualProtocol, $edited->protocol_settings);
        self::assertSame(0, Certificates::refreshAll()['updated_nodes']);

        $edited->update(['cert_config' => $managedCert, 'protocol_settings' => $managedProtocol]);
        $retry = Certificates::refreshAll();
        self::assertSame(0, $retry['failed']);
        self::assertSame(1, $retry['updated_nodes']);
        self::assertSame($new['cert_content'], $edited->refresh()->cert_config['cert_content']);
        self::assertNotSame($checkpoint, Certificates::read($id)['synced_digest']);
        self::assertSame(1, Certificates::refreshAll()['unchanged']);
    }

    private function pair(?array $issuer = null): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => 'node.example.test'], $key);
        $cert = openssl_csr_sign($csr, $issuer['cert_content'] ?? null, $issuer['key_content'] ?? $key, 90);
        self::assertTrue(openssl_x509_export($cert, $certificate));
        self::assertTrue(openssl_pkey_export($key, $privateKey));

        return ['cert_content' => $certificate, 'key_content' => $privateKey];
    }

    private function writePair(array $pair): void
    {
        file_put_contents($this->directory.'/fullchain.pem', $pair['cert_content']);
        file_put_contents($this->directory.'/privkey.pem', $pair['key_content']);
    }

    private function register(array $pair): string
    {
        CertificateAccess::save(['roots' => [$this->directory]]);
        $this->writePair($pair);

        return Certificates::save([
            'name' => 'Fixture', 'sni' => 'node.example.test',
            'cert_path' => $this->directory.'/fullchain.pem',
            'key_path' => $this->directory.'/privkey.pem',
        ])['id'];
    }

    private function bind(string $id): Server
    {
        $node = Server::create([
            'name' => 'Fixture node', 'type' => 'hysteria', 'host' => 'node.example.test', 'port' => '443',
            'server_port' => 443, 'protocol_settings' => ['version' => 2],
        ]);
        Certificates::bindNode($node->id, $id, true);

        return $node->refresh();
    }
}
