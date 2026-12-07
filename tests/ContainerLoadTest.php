<?php

use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Plugin\ServerManager\Services\ContainerLoad;
use Plugin\ServerManager\Services\NodeReadiness;

final class ContainerLoadTest extends ServerManagerTestCase
{
    private const START = 1800000000;
    private const LIMIT = 104857600;

    private function host(): object
    {
        $m = ServerMachine::create(['name' => 'Synthetic', 'token' => 'fixture', 'is_active' => true, 'last_seen_at' => self::START]);
        $this->carrier(machineId: $m->id);
        return DB::table('server_manager_hosts')->where('id', 'location')->first();
    }

    private function sample(int $seconds, int $usage, int $wait, float $memory): array
    {
        return ['instance' => 'carrier', 'running' => '1', 'cg_stamp' => str_repeat('a', 64),
            'cg_mem_max' => self::LIMIT, 'cg_mem_current' => (int) round($memory * self::LIMIT) + 8192,
            'cg_inactive_file' => 8192, 'cg_cpu_quota' => '50000', 'cg_cpu_period' => '100000',
            'cg_usage_usec' => $usage, 'cg_cpu_wait_usec' => $wait, 'cg_uptime' => $seconds + 1000];
    }

    private function summary(object $host, int $seconds): array
    {
        $now = self::START + $seconds;
        ServerMachine::where('id', $host->machine_id)->update(['last_seen_at' => $now]);
        return ContainerLoad::summary($host, null, $now);
    }

    public function testPressureScoreCountsEachQuarterOnceAndUsesQuotaAndWorkingSet(): void
    {
        $host = $this->host();
        $usage = $wait = 0;
        for ($i = 0; $i <= 96; ++$i) {
            // 24 memory-heavy, 24 CPU-heavy, 24 CPU-wait-heavy, 24 quiet periods.
            $usage += $i >= 25 && $i <= 48 ? 405000000 : 90000000;
            $wait += $i >= 49 && $i <= 72 ? 270000000 : 0;
            $sample = $this->sample($i * 900, $usage, $wait, $i <= 24 ? .88 : .2);
            if ($i === 96) {
                // Large inactive file cache alone must not produce memory pressure.
                $sample['cg_inactive_file'] = self::LIMIT * .7;
                $sample['cg_mem_current'] = self::LIMIT * .9;
            }
            ContainerLoad::record($host, $sample, self::START + $i * 900);
        }
        $result = $this->summary($host, 86400);
        self::assertSame(['heavy', 75, 96, 96], [$result['status'], $result['score'], $result['sample_count'], $result['paired_samples']]);
        self::assertSame(self::LIMIT, $result['memory_limit_bytes']);
        self::assertSame([24, 24, 24], array_map(fn ($m) => $m['high_samples'], array_values($result['metrics'])));
        self::assertEquals(20, $result['metrics']['cpu']['latest_pct']);
        self::assertEquals(20, $result['metrics']['memory']['latest_pct']);
        self::assertEquals(0, $result['metrics']['cpu_wait']['latest_pct']);
        for ($i = 97; $i <= 100; ++$i) {
            $sample = $this->sample($i * 900, 0, 0, .2);
            unset($sample['cg_usage_usec'], $sample['cg_cpu_wait_usec']);
            ContainerLoad::record($host, $sample, self::START + $i * 900);
        }
        $partial = $this->summary($host, 90000);
        self::assertSame('partial', $partial['status']);
        self::assertNull($partial['score']);
        self::assertNull($partial['metrics']['cpu']['heavy']);
        self::assertSame(self::START + 86400, $partial['metrics']['cpu']['last_observed_at']);
    }

    public function testPsiCanSupplyCpuEvidenceWithoutAQuotaAndMemoryAloneIsPartial(): void
    {
        $host = $this->host();
        for ($i = 0; $i <= 96; ++$i) {
            $sample = $this->sample($i * 900, 0, $i * 225000000, .4);
            unset($sample['cg_cpu_quota'], $sample['cg_cpu_period']);
            ContainerLoad::record($host, $sample, self::START + $i * 900);
        }
        $result = $this->summary($host, 86400);
        self::assertSame(100, $result['score']);
        self::assertNull($result['metrics']['cpu']['latest_pct']);
        self::assertTrue($result['metrics']['cpu_wait']['heavy']);
        self::assertEquals(25, $result['metrics']['cpu_wait']['latest_pct']);

        for ($i = 97; $i <= 193; ++$i) {
            $sample = $this->sample($i * 900, 0, 0, .95);
            unset($sample['cg_cpu_quota'], $sample['cg_cpu_period'], $sample['cg_cpu_wait_usec']);
            ContainerLoad::record($host, $sample, self::START + $i * 900);
        }
        $result = $this->summary($host, 193 * 900);
        self::assertSame('partial', $result['status']);
        self::assertNull($result['score']);
        self::assertTrue($result['metrics']['memory']['heavy']);
        self::assertNull($result['metrics']['cpu_wait']['heavy']);
    }

    public function testRecentReadingsAreAvailableBeforeTheDayIsCoveredAndExpireWhenOffline(): void
    {
        $host = $this->host();
        ContainerLoad::record($host, $this->sample(0, 1000000, 0, .75), self::START);
        $fresh = $this->summary($host, 0);
        self::assertSame('collecting', $fresh['status']);
        self::assertSame(self::START, $fresh['last_sample_at']);
        self::assertEquals(75, $fresh['metrics']['memory']['latest_pct']);
        self::assertNull($fresh['metrics']['cpu']['latest_pct']);
        self::assertNull($fresh['score']);
        $offline = ContainerLoad::summary($host, null, self::START + 600);
        self::assertSame('offline', $offline['status']);
        self::assertNull($offline['metrics']['memory']['latest_pct']);
        self::assertNull($offline['memory_limit_bytes']);
        $stale = $this->summary($host, 3600);
        self::assertSame('stale', $stale['status']);
        self::assertNull($stale['memory_limit_bytes']);
        self::assertNull($stale['score']);
    }

    public function testSparseSamplesCounterResetCapacityChangeAndCarrierReplacementNeverInheritAScore(): void
    {
        $host = $this->host();
        for ($hour = 0; $hour <= 23; ++$hour) {
            $sample = $this->sample($hour * 3600, $hour * 1500000000, $hour * 900000000, .99);
            ContainerLoad::record($host, $sample, self::START + $hour * 3600);
        }
        $sparse = $this->summary($host, 82800);
        self::assertSame(24, $sparse['sample_count']);
        self::assertNull($sparse['score']);
        self::assertNull($sparse['metrics']['cpu']['latest_pct']);
        ContainerLoad::record($host, $this->sample(83700, 1000, 1000, .99), self::START + 83700);
        $reset = $this->summary($host, 83700);
        self::assertNull($reset['metrics']['cpu_wait']['latest_pct']);
        self::assertNull($reset['metrics']['cpu']['latest_pct']);
        $sample = $this->sample(84600, 2000, 2000, .99);
        $sample['cg_mem_max'] *= 2;
        ContainerLoad::record($host, $sample, self::START + 84600);
        $changed = $this->summary($host, 84600);
        self::assertSame(1, $changed['sample_count']);
        self::assertNull($changed['metrics']['cpu']['latest_pct']);
        $host->instance_id = 'replacement';
        ContainerLoad::record($host, $sample, self::START + 84601);
        $other = $this->summary($host, 84601);
        self::assertSame(0, $other['sample_count']);
        self::assertNull($other['memory_limit_bytes']);
    }

    public function testUnverifiedProcMetricsAndUnboundedResourcesAreNeverUsedAsContainerLimits(): void
    {
        $host = $this->host();
        $native = ['instance' => 'carrier', 'running' => '1', 'memory_bytes' => 123, 'memory_limit' => 1024, 'rss_kib' => 12];
        ContainerLoad::record($host, $native, self::START);
        $unknown = $this->summary($host, 0);
        self::assertSame('unavailable', $unknown['status']);
        self::assertNull($unknown['memory_limit_bytes']);
        self::assertNull($unknown['last_sample_at']);
        ContainerLoad::record($host, $native + ['cg_stamp' => str_repeat('b', 64)], self::START + 900);
        $unbounded = $this->summary($host, 900);
        self::assertSame('unavailable', $unbounded['status']);
        self::assertSame(self::START + 900, $unbounded['last_sample_at']);
        self::assertSame(0, $unbounded['sample_count']);
        self::assertNull($unbounded['score']);
    }

    public function testIdleSamplingUsesOneExistingInspectionAndThrottlesExtraConnections(): void
    {
        $host = $this->host();
        $remote = new FakeRemote();
        $remote->info = $this->sample(0, 1000, 110, .2);
        $received = 0;
        $callback = function (array $info) use (&$received) {
            self::assertSame(self::LIMIT, $info['cg_mem_max']);
            ++$received;
        };
        NodeReadiness::inspect($host, $remote, $callback);
        NodeReadiness::inspect($host, $remote, $callback);
        self::assertSame(1, $received);
        self::assertSame(1, count(array_filter($remote->calls, fn ($call) => $call === 'verify')));
        $host->instance_id = 'another';
        self::assertFalse(ContainerLoad::due($host, false));
        self::assertTrue(ContainerLoad::due($host, true));
        self::assertFalse(ContainerLoad::due($host, true));
    }
}
