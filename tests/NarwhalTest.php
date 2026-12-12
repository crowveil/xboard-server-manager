<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Plugin\ServerManager\Providers\NarwhalClient;
use Plugin\ServerManager\Services\CarrierOperations;
use Plugin\ServerManager\Services\CarrierProvisioner;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Locations;
use Plugin\ServerManager\Services\Store;

final class NarwhalTest extends ServerManagerTestCase
{
    private const URL = 'https://api.fuckip.me/api/v1';

    public function testRefundPreviewPreservesTrafficBlockAndRemainingDays(): void
    {
        Http::fake([self::URL.'/vms/fixture/refund-preview' => Http::sequence()
            ->push(['code' => 0, 'data' => ['refund_amount' => 0, 'remaining_days' => 26, 'traffic_blocked' => true]])
            ->push(['code' => 0, 'data' => ['refund_amount' => '0.5', 'days_remaining' => 3]])]);
        $client = new NarwhalClient('FIXTURE_ONLY');
        $blocked = $client->refundPreview('fixture');
        self::assertTrue($blocked['traffic_blocked']);
        self::assertSame(26, $blocked['days_remaining']);
        $available = $client->refundPreview('fixture');
        self::assertFalse($available['traffic_blocked']);
        self::assertSame(3, $available['days_remaining']);
    }

    public function testMarketAndMeasurementsUsePublicApiAndOnlyExposeSelectedPublicFields(): void
    {
        $machine = (string) Str::uuid();
        $cloudhv = (string) Str::uuid();
        $plan = ['id' => 'plan-fixture', 'price_monthly' => 1.5, 'allow_full_refund' => true, 'sold_out' => false,
            'machine_id' => $machine, 'machine_region' => 'SG', 'machine_name' => 'Fixture host', 'machine_status' => 'online', 'machine_vm_type' => 'podman',
            'description' => 'Fixture plan', 'machine_description' => 'Fixture machine', 'machine_tags' => ['NAT'], 'machine_sla' => 99.4,
            'machine_created_at' => 150, 'machine_expires_at' => 0, 'limit_per_user' => false, 'remaining' => 0, 'internal' => 'FIXTURE_HIDDEN'];
        $probes = array_map(fn ($id) => ['id' => $id, 'label' => $id, 'country' => 'SG', 'group' => 'asia', 'internal' => 'FIXTURE_HIDDEN'], ['a', 'b', 'c', 'd']);
        $sample = ['protocol' => 'icmp', 'probe_country' => 'SG', 'probe_city' => 'Fixture city', 'probe_network' => 'Fixture ISP',
            'target' => 'FIXTURE_HIDDEN', 'error' => 'FIXTURE_HIDDEN', 'success' => true, 'is_up' => true, 'avg_rtt' => 0, 'packet_loss' => 0];
        $wrap = fn ($data) => Http::response(['code' => 0, 'data' => $data]);
        Http::fake([
            self::URL.'/plans' => fn () => $wrap(['plans' => [$plan, array_replace($plan, ['id' => 'other-plan', 'machine_id' => $cloudhv, 'machine_vm_type' => 'cloudhv'])]]),
            self::URL.'/speedtest/nodes' => fn () => $wrap($probes),
            self::URL.'/machines/'.$machine.'/test-speed' => fn () => $wrap([
                ['node_id' => 'a', 'avg_rtt' => 12.5] + $sample, ['node_id' => 'b', 'is_up' => false] + $sample,
                ['node_id' => 'c', 'avg_rtt' => 2, 'packet_loss' => 100] + $sample, ['node_id' => 'd', 'avg_rtt' => null] + $sample,
                ['node_id' => 'unexpected', 'avg_rtt' => 1] + $sample,
            ]),
        ]);
        Store::put('provider.narwhal', ['api_key' => 'FIXTURE_ONLY']);
        $router = $this->app->make('router');
        $router->aliasMiddleware('admin', App\Http\Middleware\Admin::class);
        require dirname(__DIR__).'/ServerManager/routes/api.php';
        $call = function ($method, $path, $payload = []) use ($router) {
            $request = Illuminate\Http\Request::create('/api/v1/server-manager/admin/providers/narwhal/'.$path, $method, $payload);
            $this->app->instance('request', $request);
            return $router->dispatch($request);
        };
        $path = 'machines/'.$machine.'/test-speed';
        self::assertSame(403, $call('GET', 'plans')->getStatusCode());
        self::assertSame(403, $call('GET', 'speedtest/nodes')->getStatusCode());
        self::assertSame(403, $call('POST', $path, ['nodes' => ['a']])->getStatusCode());
        Http::assertNothingSent();

        $this->auth->current = (object) ['is_admin' => true, 'banned' => false];
        $plans = $call('GET', 'plans')->getData(true)['plans'];
        self::assertCount(1, $plans);
        self::assertSame('SG', $plans[0]['region']);
        self::assertFalse($plans[0]['sold_out']);
        foreach (['description', 'machine_description', 'machine_tags', 'machine_sla', 'machine_created_at', 'machine_expires_at', 'limit_per_user', 'machine_vm_type', 'machine_status'] as $field) {
            self::assertSame($plan[$field], $plans[0][$field]);
        }
        self::assertArrayNotHasKey('internal', $plans[0]);
        self::assertSame(['id' => 'a', 'label' => 'a', 'country' => 'SG', 'group' => 'asia'], $call('GET', 'speedtest/nodes')->getData(true)['nodes'][0]);
        self::assertSame(404, $call('POST', 'machines/'.$cloudhv.'/test-speed', ['nodes' => ['a']])->getStatusCode());
        self::assertSame(404, $call('POST', 'machines/'.Str::uuid().'/test-speed', ['nodes' => ['a']])->getStatusCode());
        foreach ([[], ['missing'], ['a', 'a'], range(0, 10)] as $invalid) {
            self::assertSame(422, $call('POST', $path, ['nodes' => $invalid])->getStatusCode());
        }
        Http::assertSentCount(2);
        $response = $call('POST', $path, ['nodes' => ['d', 'c', 'b', 'a'], 'target' => 'ignored.example.test']);
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertStringNotContainsString('FIXTURE_HIDDEN', $response->getContent());
        $rows = $response->getData(true)['results'];
        self::assertSame([true, false, false, false], array_column($rows, 'success'));
        self::assertSame([12.5, null, null, null], array_column($rows, 'avg_rtt'));
        self::assertSame([0, null, 100, null], array_column($rows, 'packet_loss'));
        self::assertSame(['probe_country', 'probe_city', 'probe_network', 'avg_rtt', 'packet_loss', 'success'], array_keys($rows[0]));
        self::assertSame($rows, $call('POST', $path, ['nodes' => ['a', 'b', 'c', 'd']])->getData(true)['results']);
        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('Authorization'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['nodes' => ['a', 'b', 'c', 'd']]);
    }

    public function testMissingMeasurementsAndTimeoutsRemainErrorsAndCountTowardsTheLimit(): void
    {
        $machine = (string) Str::uuid();
        $calls = 0;
        Http::fake([
            self::URL.'/plans' => Http::response(['code' => 0, 'data' => ['plans' => [['id' => 'fixture', 'machine_id' => $machine, 'price' => '1', 'allow_full_refund' => true]]]]),
            self::URL.'/speedtest/nodes' => Http::response(['code' => 0, 'data' => [['id' => 'sg']]]),
            self::URL.'/machines/'.$machine.'/test-speed' => function () use (&$calls) {
                if (++$calls === 1) {
                    return Http::failedConnection('FIXTURE_SENSITIVE_TARGET');
                }
                return Http::response(['code' => 0, 'data' => []]);
            },
        ]);
        $client = new NarwhalClient();
        $expected = ['PROVIDER_UNAVAILABLE', ...array_fill(0, 9, 'NO_PROBE_RESULTS'), 'PROVIDER_RATE_LIMITED'];
        foreach ($expected as $error) {
            try {
                $client->testSpeed($machine, ['sg']);
                self::fail('应返回明确的测速失败原因');
            } catch (Failure $e) {
                self::assertSame($error, $e->kind);
                self::assertStringNotContainsString('FIXTURE_SENSITIVE_TARGET', $e->getMessage());
            }
        }
        self::assertSame(10, $calls);
    }

    public function testQuotaCountsSshAndRefusesPartialPairBeforeAnyWrite(): void
    {
        $live = array_map(fn ($i) => ['protocol' => 'tcp', 'guest_port' => $i === 0 ? 22 : 2000 + $i, 'host_port' => 58000 + $i], range(0, 18));
        Http::fake([self::URL.'/vms/test/port-forwards' => Http::response(['code' => 0, 'data' => $live])]);
        $carrier = (object) ['id' => 'test', 'source' => 'narwhal', 'provider_vm_id' => 'test', 'entry_address' => 'entry.example.test'];
        try {
            (new CarrierProvisioner(new NarwhalClient('FIXTURE_ONLY')))->ensureForwards($carrier, [['transport' => 'tcp', 'guest_port' => 4000], ['transport' => 'udp', 'guest_port' => 4000]]);
            self::fail('双协议应需要两个空位');
        } catch (Failure $e) {
            self::assertSame('PORT_QUOTA', $e->kind);
        }
        Http::assertSentCount(1);
    }

    #[TestWith([null])]
    #[TestWith(['Half-Off'])]
    public function testConfirmedPurchaseRequotesAndReconcilesByExactRemark(?string $coupon): void
    {
        $plan = ['id' => 'plan-fixture', 'price' => '1.50', 'allow_full_refund' => true, 'sold_out' => false, 'region' => 'fixture', 'traffic' => 5000];
        $wrap = fn ($data) => Http::response(['code' => 0, 'data' => $data]);
        Http::fake([
            self::URL.'/plans' => fn () => $wrap([$plan]),
            self::URL.'/plans/plan-fixture' => fn () => $wrap($plan),
            self::URL.'/promo-codes/preview?*' => fn () => $wrap(['is_valid' => true, 'final_amount' => 0.75]),
            self::URL.'/vms/vm-fixture/port-forwards' => fn () => $wrap([['protocol' => 'tcp', 'guest_port' => 22, 'host_port' => 57891]]),
            self::URL.'/vms/vm-fixture' => fn () => $wrap(['id' => 'vm-fixture', 'remark' => 'xboard-op', 'plan_id' => 'plan-fixture', 'status' => 'running', 'auto_renew' => false, 'machine_entry_host' => 'entry.example.test', 'credentials' => ['username' => 'root', 'password' => 'FIXTURE_DETAIL_ONLY']]),
            self::URL.'/vms?*' => Http::sequence()->push(['code' => 0, 'data' => ['total' => 2, 'vms' => [['id' => 'not-this', 'remark' => 'xboard-op-extended']]]])->push(['code' => 0, 'data' => ['total' => 2, 'vms' => [['id' => 'vm-fixture', 'remark' => 'xboard-op', 'credentials' => ['password' => 'IGNORE_LIST_CREDENTIAL']]]]]),
            self::URL.'/vms' => fn () => $wrap(['message' => 'accepted without id']),
        ]);
        $client = new NarwhalClient('FIXTURE_ONLY');
        self::assertSame(5000, $client->plans()[0]['traffic_bytes']);
        $service = new CarrierProvisioner($client, null, function ($host, $port) {
            self::assertSame(['entry.example.test', 57891], [$host, $port]);

            return self::FINGERPRINT;
        });
        $spec = ['source' => 'narwhal', 'plan_id' => 'plan-fixture', 'confirm_purchase' => true, 'quote' => ['price' => '1.5', 'currency' => 'USD', 'allow_full_refund' => true]];
        if ($coupon !== null) {
            $spec['quote'] = ['price' => '0.7500', 'original_price' => '1.50', 'coupon_code' => $coupon] + $spec['quote'];
        }
        $checkpoint = $service->prepare($spec, ['operation_id' => 'op']);
        self::assertSame('purchase_submitting', $checkpoint['step']);
        Http::assertSentCount($coupon === null ? 2 : 3);
        $service->submitPurchase($spec, $checkpoint);
        $result = $service->prepare($spec, $checkpoint);
        self::assertSame('vm-fixture', $result['provider_vm_id']);
        self::assertSame('FIXTURE_DETAIL_ONLY', $result['ssh']['password']);
        self::assertCount(1, Http::recorded(fn (Request $req) => $req->method() === 'POST'));
        Http::assertSent(fn (Request $req) => $req->method() === 'POST' && $req->hasHeader('Authorization', 'Bearer FIXTURE_ONLY') && $req['remark'] === 'xboard-op' && $req['os_image'] === NarwhalClient::IMAGE && $req['auto_renew'] === false);
        Http::assertSent(fn (Request $req) => $req->url() === self::URL.'/plans/plan-fixture' && !$req->hasHeader('Authorization'));
        $order = Http::recorded(fn (Request $req) => $req->method() === 'POST')->sole()[0]->data();
        if ($coupon === null) {
            self::assertArrayNotHasKey('promo_code', $order);
        } else {
            self::assertSame($coupon, $order['promo_code']);
            $preview = Http::recorded(fn (Request $req) => str_starts_with($req->url(), self::URL.'/promo-codes/preview?'))->sole()[0];
            parse_str(parse_url($preview->url(), PHP_URL_QUERY), $params);
            self::assertSame(['code' => $coupon, 'plan_id' => 'plan-fixture', 'amount' => '1.50'], $params);
            self::assertTrue($preview->hasHeader('Authorization', 'Bearer FIXTURE_ONLY'));
        }
        Http::assertSent(fn (Request $req) => str_contains($req->url(), 'page=2'));
    }

    public static function couponPreviews(): array
    {
        return [
            'free first month' => [['is_valid' => true, 'final_amount' => 0], '0'],
            'documented amounts' => [['original_amount' => 1.5, 'discount_amount' => '0.41', 'final_amount' => 1.09], '1.09'],
            'expired' => [['is_valid' => false, 'original_amount' => 1.5, 'discount_amount' => 1.5, 'final_amount' => 0], null],
            'missing amount' => [['is_valid' => true], null],
            'amount above price' => [['is_valid' => true, 'final_amount' => 1.51], null],
            'wrong original amount' => [['is_valid' => true, 'original_amount' => 2, 'final_amount' => 1], null],
            'unverified discount' => [['original_amount' => 1.5, 'discount_amount' => 0, 'final_amount' => 1.5], null],
            'wrong total' => [['original_amount' => 1.5, 'discount_amount' => '0.5', 'final_amount' => 1.4], null],
            'negative amount' => [['is_valid' => true, 'final_amount' => -1], null],
            'invalid success flag' => [['is_valid' => 'false', 'final_amount' => 0], null],
        ];
    }

    #[DataProvider('couponPreviews')]
    public function testCouponPreviewValidatesProviderAmounts(array $preview, ?string $expected): void
    {
        $plan = ['id' => 'p', 'price_monthly' => 1.5, 'price' => 42, 'sold_out' => false, 'allow_full_refund' => true];
        Http::fake([self::URL.'/plans/p' => Http::response(['code' => 0, 'data' => $plan]),
            self::URL.'/promo-codes/preview?*' => Http::response(['code' => 0, 'data' => $preview])]);
        try {
            $quote = (new NarwhalClient('FIXTURE_ONLY'))->quote('p', 'HALF');
            self::assertNotNull($expected, 'Invalid provider quote must fail');
            self::assertSame($expected, $quote['price']);
            self::assertSame('1.5', $quote['original_price']);
        } catch (Failure $e) {
            self::assertNull($expected, $e->getMessage());
            self::assertContains($e->kind, ['COUPON_INVALID', 'COUPON_QUOTE_UNVERIFIED']);
        }
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $req) => $req->method() !== 'GET');
    }

    public function testTimeoutDoesNotExposeKeyOrResubmitDuringReconciliation(): void
    {
        Http::fake([
            self::URL.'/vms?*' => Http::response(['code' => 0, 'data' => ['total' => 0, 'vms' => []]]),
            self::URL.'/vms' => fn () => Http::failedConnection('FIXTURE_ONLY must not appear'),
        ]);
        $client = new NarwhalClient('FIXTURE_ONLY');
        try {
            $client->purchase('plan-fixture', 'xboard-op');
            self::fail('Timeout must enter reconciliation');
        } catch (Failure $e) {
            self::assertSame('PURCHASE_UNCERTAIN', $e->kind);
            self::assertStringNotContainsString('FIXTURE_ONLY', $e->getMessage());
        }
        try {
            (new CarrierProvisioner($client))->prepare(['source' => 'narwhal', 'plan_id' => 'plan-fixture', 'confirm_purchase' => true], ['step' => 'purchase_submitting', 'remark' => 'xboard-op', 'plan_id' => 'plan-fixture']);
            self::fail('Missing VM must remain uncertain');
        } catch (Failure $e) {
            self::assertSame('PURCHASE_UNCERTAIN', $e->kind);
        }
        self::assertLessThanOrEqual(1, Http::recorded(fn (Request $req) => $req->method() === 'POST')->count());
    }

    public function testTcpUdpMappingSkipsConflictAndReconcilesTimedOutForward(): void
    {
        $path = self::URL.'/vms/vm-fixture/port-forwards';
        $live = [];
        $attempts = [];
        Http::fake([
            $path.'/tcp/57001' => function (Request $req) use (&$live) {
                self::assertSame('DELETE', $req->method());
                $live = array_values(array_filter($live, fn ($row) => $row['protocol'] !== 'tcp' || $row['host_port'] !== 57001));

                return Http::response(['code' => 0, 'data' => []]);
            },
            $path => function (Request $req) use (&$live, &$attempts) {
                if ($req->method() === 'GET') {
                    return Http::response(['code' => 0, 'data' => $live]);
                }
                $mapping = $req->data();
                $attempts[] = [$mapping['protocol'], $mapping['host_port']];
                if ($mapping['protocol'] === 'udp' && $mapping['host_port'] === 57001) {
                    return Http::response(['code' => 1, 'msg' => 'port already in use'], 409);
                }
                $live[] = $mapping;
                if ($mapping['protocol'] === 'udp') {
                    return Http::failedConnection('synthetic timeout after creating forward');
                }

                return Http::response(['code' => 0, 'data' => $mapping]);
            },
        ]);
        $this->carrier();
        Illuminate\Support\Facades\DB::table('server_manager_instances')->where('id', 'carrier')->update(['source' => 'narwhal', 'provider_vm_id' => 'vm-fixture']);
        $carrier = \Plugin\ServerManager\Services\Locations::carrierRow('carrier');
        $service = new CarrierProvisioner(new NarwhalClient('FIXTURE_ONLY'));
        $requirements = [['transport' => 'tcp', 'guest_port' => 443], ['transport' => 'udp', 'guest_port' => 443]];
        $rows = $service->ensureForwards($carrier, $requirements);
        self::assertSame([57002, 57002], array_column($rows, 'host_port'));
        self::assertSame($rows, $service->ensureForwards($carrier, $requirements));
        self::assertSame([['tcp', 57001], ['udp', 57001], ['tcp', 57002], ['udp', 57002]], $attempts);
        self::assertSame([57002, 57002], array_column($live, 'host_port'));
    }

    public function testRefundRequiresExplicitConfirmationAndRechecksInstanceIdentity(): void
    {
        $this->carrier();
        $this->carrier('retained');
        DB::table('server_manager_instances')->where('id', 'retained')->update([
            'source' => 'narwhal', 'lifecycle' => 'retained', 'provider_vm_id' => 'vm-fixture',
            'snapshot' => Store::pack(['provider_order' => ['remark' => 'xboard-op', 'plan_id' => 'plan-fixture']]),
        ]);
        $path = self::URL.'/vms/vm-fixture';
        Http::fake([
            $path.'/refund-preview' => Http::response(['code' => 0, 'data' => ['refund_amount' => '1.50']]),
            $path => fn (Request $request) => $request->method() === 'GET'
                ? Http::response(['code' => 0, 'data' => ['id' => 'vm-fixture', 'plan_id' => 'plan-fixture', 'remark' => 'xboard-op']])
                : Http::response(['code' => 0, 'data' => []]),
        ]);
        $remote = new FakeRemote();
        $service = new CarrierOperations(new CarrierProvisioner(new NarwhalClient('FIXTURE_ONLY'), $remote), new Locations(), $remote);
        $requestId = (string) Str::uuid();
        $input = ['carrier_id' => 'retained', 'mode' => 'refund'];
        try {
            $service->submit('cleanup', $requestId, $input + ['confirm' => false]);
            self::fail('Refund must not be queued without confirmation');
        } catch (Failure $e) {
            self::assertSame('CONFIRM_REQUIRED', $e->kind);
        }
        Http::assertNothingSent();
        $op = $service->submit('cleanup', $requestId, $input + ['confirm' => true]);
        self::assertSame($op['id'], $service->submit('cleanup', $requestId, $input + ['confirm' => true])['id']);
        self::assertSame(1, $service->tick());
        self::assertSame('succeeded', $service->get($op['id'])['state']);
        self::assertSame('archived', Locations::carrierRow('retained')->lifecycle);
        self::assertSame([], $remote->calls);
        self::assertSame([['GET', $path], ['GET', $path.'/refund-preview'], ['DELETE', $path]], Http::recorded()->map(fn ($pair) => [$pair[0]->method(), $pair[0]->url()])->all());
    }

    public function testSoldOutQuoteRejectsWithoutPurchase(): void
    {
        Http::fake([self::URL.'/plans/plan-fixture' => Http::response(['code' => 0, 'data' => ['id' => 'plan-fixture', 'price' => '1.50', 'allow_full_refund' => true, 'sold_out' => true]])]);
        $service = new CarrierProvisioner(new NarwhalClient('FIXTURE_ONLY'));
        try {
            $service->prepare(['source' => 'narwhal', 'plan_id' => 'plan-fixture', 'confirm_purchase' => true, 'quote' => ['price' => '1.50', 'currency' => 'USD', 'allow_full_refund' => true]], ['operation_id' => 'op']);
            self::fail('Sold out quote must be rejected');
        } catch (Failure $e) {
            self::assertSame('PLAN_CHANGED', $e->kind);
        }
        Http::assertSentCount(1);
    }
}
