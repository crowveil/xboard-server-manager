<?php

namespace Plugin\ServerManager\Providers;

use Brick\Math\BigDecimal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Store;

class NarwhalClient
{
    private const BASE = 'https://api.fuckip.me/api/v1';

    public const IMAGE = 'docker.io/narwhalcloud/alpine:podman';

    public function __construct(private readonly ?string $apiKey = null)
    {
    }

    private function request(string $method, string $path, array $options = [], ?string $uncertain = null, bool $public = false, int $timeout = 15): array
    {
        $request = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout($timeout);
        if (! $public) {
            $key = $this->apiKey ?? (Store::read('provider.narwhal')['api_key'] ?? '');
            if (! is_string($key) || $key === '' || preg_match('/[\s\x00-\x1f\x7f]/', $key)) {
                throw new Failure('请先配置 Narwhal API 密钥', 422, 'PROVIDER_NOT_CONFIGURED');
            }
            $request->withToken($key);
        }
        try {
            $response = $request->send($method, self::BASE.$path, $options);
        } catch (ConnectionException) {
            throw new Failure('Narwhal 请求超时或连接中断，请核对平台状态', 502, $uncertain ?? 'PROVIDER_UNAVAILABLE');
        }
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $code = $body['code'] ?? null;
        if ($response->successful() && $code === 0) {
            $data = $body['data'] ?? ($method === 'GET' ? null : []);
            if (! is_array($data)) {
                throw new Failure('Narwhal 返回的数据格式异常', 502, $uncertain ?? 'PROVIDER_INVALID_RESPONSE');
            }

            return $data;
        }
        $status = $response->status();
        if ($public && $status === 429) {
            throw new Failure('Narwhal 请求过于频繁，请稍后重试', 429, 'PROVIDER_RATE_LIMITED');
        }
        if ($method === 'POST' && str_ends_with($path, '/port-forwards')) {
            $msg = $body['msg'] ?? '';
            if (in_array($status, [200, 400, 409, 422], true) && is_string($msg)
                && preg_match('/\b(?:host[ _])?port(?: \d+)? (?:is )?(?:already (?:in use|used|allocated|exists)|in use|occupied|conflict)\b/i', $msg)) {
                throw new Failure('Narwhal 公网端口已占用', 409, 'PORT_CONFLICT');
            }
        }
        if ($uncertain && ($status >= 500 || $status === 408 || ($response->successful() && !is_int($code)))) {
            throw new Failure('Narwhal 操作结果未确认，请先对账', 502, $uncertain);
        }
        if ($status === 404 && $method === 'GET') {
            throw new Failure('Narwhal 资源不存在', 404, 'PROVIDER_NOT_FOUND');
        }
        throw new Failure('Narwhal 拒绝请求或返回异常，请检查权限、配额与资源状态', 502, 'PROVIDER_REJECTED');
    }

    private function id(string $id): string
    {
        if (! preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)) {
            throw new Failure('Narwhal 资源 ID 无效', 422, 'PROVIDER_INVALID_ID');
        }

        return $id;
    }

    private function planRow(array $row): array
    {
        $price = $row['price_monthly'] ?? $row['price'] ?? '';
        $currency = strtoupper((string) ($row['currency'] ?? 'USD'));
        if (! is_scalar($price) || ! preg_match('/\A\d+(?:\.\d+)?\z/', (string) $price)
            || ! preg_match('/\A[A-Z]{3}\z/', $currency) || ! is_bool($row['allow_full_refund'] ?? null)) {
            throw new Failure('Narwhal 套餐报价无法核验', 502, 'PROVIDER_INVALID_RESPONSE');
        }
        $images = $row['supported_os'] ?? null;
        $imageSupported = $images === null || $images === [] || (is_array($images) && in_array(self::IMAGE, array_column($images, 'id'), true));

        return [
            'id' => $this->id((string) ($row['id'] ?? '')),
            'name' => (string) ($row['name'] ?? ''),
            'region' => (string) ($row['region'] ?? $row['machine_region'] ?? ''),
            'price' => (string) $price,
            'currency' => $currency,
            'traffic_bytes' => max(0, (int) ($row['traffic_bytes'] ?? $row['traffic'] ?? (min(8589934591, max(0, (int) ($row['monthly_traffic_gb'] ?? 0))) * 1073741824))),
            'allow_full_refund' => $row['allow_full_refund'],
            'sold_out' => ($row['sold_out'] ?? null) !== false || ($row['machine_status'] ?? 'online') !== 'online',
            'owner_id' => (string) ($row['owner_id'] ?? ''),
            'owner_name' => (string) ($row['owner_name'] ?? ''),
            'machine_id' => (string) ($row['machine_id'] ?? ''),
            'machine_name' => (string) ($row['machine_name'] ?? ''),
            'cpu' => $row['cpu'] ?? null,
            'ram_mb' => $row['ram_mb'] ?? null,
            'disk_gb' => $row['disk_gb'] ?? null,
            'bandwidth_mbps' => $row['bandwidth_mbps'] ?? null,
            'remaining' => $row['remaining'] ?? null,
            'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
            'machine_description' => is_string($row['machine_description'] ?? null) ? $row['machine_description'] : '',
            'machine_tags' => is_array($row['machine_tags'] ?? null) ? array_values(array_filter($row['machine_tags'], 'is_string')) : [],
            'machine_status' => is_string($row['machine_status'] ?? null) ? $row['machine_status'] : null,
            'machine_vm_type' => is_string($row['machine_vm_type'] ?? null) ? $row['machine_vm_type'] : null,
            'machine_sla' => self::number($row['machine_sla'] ?? null, 100),
            'machine_created_at' => is_int($row['machine_created_at'] ?? null) ? $row['machine_created_at'] : null,
            'machine_expires_at' => is_int($row['machine_expires_at'] ?? null) ? $row['machine_expires_at'] : null,
            'limit_per_user' => is_bool($row['limit_per_user'] ?? null) ? $row['limit_per_user'] : null,
            'supports_image' => ($row['machine_vm_type'] ?? 'podman') === 'podman' && $imageSupported,
        ];
    }

    public function plans(): array
    {
        return $this->cached('plans', 60, $this->loadPlans(...));
    }

    private function loadPlans(): array
    {
        $data = $this->request('GET', '/plans', public: true);
        $plans = $data['plans'] ?? $data;
        if (! is_array($plans) || ! array_is_list($plans)) {
            throw new Failure('Narwhal 套餐列表格式异常', 502, 'PROVIDER_INVALID_RESPONSE');
        }

        $rows = [];
        foreach ($plans as $plan) {
            if (! is_array($plan)) {
                throw new Failure('Narwhal 套餐列表格式异常', 502, 'PROVIDER_INVALID_RESPONSE');
            }
            $rows[] = $this->planRow($plan);
        }

        return $rows;
    }

    public function plan(string $planId): array
    {
        $row = $this->planRow($this->request('GET', '/plans/'.$this->id($planId), public: true));
        if ($row['id'] !== $planId) {
            throw new Failure('Narwhal 套餐 ID 不匹配', 502, 'PROVIDER_INVALID_RESPONSE');
        }

        return $row;
    }

    public function quote(string $planId, ?string $couponCode = null): array
    {
        $plan = $this->plan($planId);
        if ($plan['sold_out'] || ! $plan['supports_image']) {
            throw new Failure('云套餐库存或镜像可用性发生变化，请重新选择', 409, 'PLAN_CHANGED');
        }
        $quote = ['price' => $plan['price'], 'currency' => $plan['currency'], 'allow_full_refund' => $plan['allow_full_refund']];
        if ($couponCode === null) {
            return $quote;
        }
        if ($couponCode === '' || trim($couponCode) !== $couponCode || mb_strlen($couponCode) > 128 || preg_match('/[\x00-\x1f\x7f]/', $couponCode)) {
            throw new Failure('请输入有效的优惠码', 422, 'COUPON_INVALID');
        }
        $preview = $this->request('GET', '/promo-codes/preview', ['query' => [
            'code' => $couponCode, 'plan_id' => $planId, 'amount' => $plan['price'],
        ]]);
        if (($preview['is_valid'] ?? null) === false) {
            throw new Failure('该优惠码无效、已过期或不适用于所选套餐', 422, 'COUPON_INVALID');
        }
        $amount = self::previewAmount($preview['final_amount'] ?? null);
        $original = self::previewAmount(array_key_exists('original_amount', $preview) ? $preview['original_amount'] : $plan['price']);
        $discount = self::previewAmount($preview['discount_amount'] ?? null);
        // The dashboard uses is_valid; the documented API can instead return the three amounts.
        $valid = array_key_exists('is_valid', $preview) ? $preview['is_valid'] === true
            : isset($preview['original_amount']) && $discount?->isPositive();
        if (! $valid || $amount === null || $original === null || ! $original->isEqualTo($plan['price']) || $amount->isGreaterThan($original)
            || (array_key_exists('discount_amount', $preview) && ($discount === null || ! $amount->plus($discount)->isEqualTo($original)))) {
            throw new Failure('无法核实 Narwhal 优惠报价，请重新应用优惠码', 502, 'COUPON_QUOTE_UNVERIFIED');
        }
        $quote['original_price'] = $plan['price'];
        $quote['price'] = (string) $amount;
        $quote['coupon_code'] = $couponCode;
        return $quote;
    }

    private static function previewAmount(mixed $amount): ?BigDecimal
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            return null;
        }
        $amount = (string) $amount;
        return strlen($amount) <= 32 && preg_match('/\A\d+(?:\.\d+)?\z/', $amount) ? BigDecimal::of($amount) : null;
    }

    private function cached(string $name, int $seconds, \Closure $load): array
    {
        $key = 'server-manager:narwhal:'.$name;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $result = Cache::lock($key.':loading', 45)->get(fn () => Cache::remember($key, $seconds, $load));
        if ($result === false) {
            throw new Failure('相同的 Narwhal 请求正在处理，请稍后重试', 429, 'PROVIDER_BUSY');
        }
        return $result;
    }

    public function speedTestNodes(): array
    {
        return $this->cached('probe-nodes', 600, function () {
            $data = $this->request('GET', '/speedtest/nodes', public: true);
            if (! array_is_list($data)) {
                throw new Failure('Narwhal 测速探针目录格式异常', 502, 'PROVIDER_INVALID_RESPONSE');
            }
            $rows = [];
            foreach ($data as $node) {
                if (!is_array($node) || !is_string($node['id'] ?? null) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $node['id'])) {
                    continue;
                }
                $rows[$node['id']] = [
                    'id' => $node['id'], 'label' => is_string($node['label'] ?? null) ? $node['label'] : $node['id'],
                    'country' => is_string($node['country'] ?? null) ? $node['country'] : '',
                    'group' => is_string($node['group'] ?? null) ? $node['group'] : '',
                ];
            }
            return array_values($rows);
        });
    }

    public function testSpeed(string $machineId, array $nodes): array
    {
        if (!Str::isUuid($machineId) || !collect($this->plans())->contains(fn ($p) => $p['supports_image'] && $p['machine_id'] === $machineId)) {
            throw new Failure('当前套餐目录中没有这台兼容宿主机', 404, 'MARKET_MACHINE_NOT_FOUND');
        }
        $catalog = array_column($this->speedTestNodes(), 'id');
        if (!array_is_list($nodes) || count($nodes) < 1 || count($nodes) > 10 ||
            count(array_filter($nodes, fn ($id) => is_string($id) && in_array($id, $catalog, true))) !== count($nodes)
            || count(array_unique($nodes)) !== count($nodes)) {
            throw new Failure('请选择探针目录中 1 至 10 个不同的探针', 422, 'INVALID_PROBE');
        }
        sort($nodes, SORT_STRING);
        $key = 'measurement:'.$machineId.':'.hash('sha256', implode(',', $nodes));
        return $this->cached($key, 30, function () use ($machineId, $nodes) {
            if (RateLimiter::hit('server-manager:narwhal:speedtests', 60) > 10) {
                throw new Failure('每分钟最多发起 10 次测速，请稍后重试', 429, 'PROVIDER_RATE_LIMITED');
            }
            $rows = $this->request('POST', '/machines/'.$machineId.'/test-speed', ['json' => ['nodes' => $nodes]], public: true, timeout: 35);
            if (! array_is_list($rows)) {
                throw new Failure('Narwhal 测速结果格式异常', 502, 'PROVIDER_INVALID_RESPONSE');
            }
            $results = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !in_array($row['node_id'] ?? null, $nodes, true) || ($row['protocol'] ?? 'icmp') !== 'icmp') {
                    continue;
                }
                $rtt = self::number($row['avg_rtt'] ?? null);
                $loss = self::number($row['packet_loss'] ?? null, 100);
                $success = ($row['success'] ?? null) === true && ($row['is_up'] ?? true) === true && $rtt > 0 && $loss !== 100.0;
                $results[] = [
                    'probe_country' => is_string($row['probe_country'] ?? null) ? $row['probe_country'] : '',
                    'probe_city' => is_string($row['probe_city'] ?? null) ? $row['probe_city'] : '',
                    'probe_network' => is_string($row['probe_network'] ?? null) ? $row['probe_network'] : '',
                    'avg_rtt' => $success ? $rtt : null, 'packet_loss' => $success || $loss > 0 ? $loss : null, 'success' => $success,
                ];
            }
            if (! $results) {
                throw new Failure('Narwhal 没有返回所选探针的测量结果', 502, 'NO_PROBE_RESULTS');
            }
            return $results;
        });
    }

    private static function number(mixed $value, float $max = INF): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && $value >= 0 && $value <= $max ? (float) $value : null;
    }

    public function purchase(string $planId, string $remark, ?string $couponCode = null): void
    {
        $order = [
            'plan_id' => $this->id($planId),
            'os_image' => self::IMAGE,
            'auto_renew' => false,
            'remark' => $remark,
        ];
        if ($couponCode !== null) {
            $order['promo_code'] = $couponCode;
        }
        $this->request('POST', '/vms', ['json' => $order], 'PURCHASE_UNCERTAIN');
    }

    public function findByRemark(string $remark): array
    {
        $matches = [];
        $seen = 0;
        $total = null;
        for ($page = 1; $page <= 25; $page++) {
            $data = $this->request('GET', '/vms', ['query' => ['page' => $page, 'page_size' => 50, 'search' => $remark]]);
            $rows = $data['vms'] ?? [];
            $pageTotal = filter_var($data['total'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $total ??= $pageTotal;
            if (! is_array($rows) || ! array_is_list($rows) || $total === false || $pageTotal !== $total
                || (isset($data['page']) && (int) $data['page'] !== $page)
                || $seen + count($rows) > $total || ($seen < $total && $rows === [])) {
                break;
            }
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new Failure('Narwhal 订单列表未能完整核对', 502, 'PURCHASE_UNCERTAIN');
                }
                if (($row['remark'] ?? null) === $remark) {
                    $matches[] = ['id' => $this->id((string) ($row['id'] ?? '')), 'remark' => $remark];
                }
            }
            $seen += count($rows);
            if ($seen >= $total) {
                return $matches;
            }
        }
        throw new Failure('Narwhal 订单列表未能完整核对', 502, 'PURCHASE_UNCERTAIN');
    }

    public function vm(string $vmId): array
    {
        $row = $this->request('GET', '/vms/'.$this->id($vmId));
        if (($row['id'] ?? null) !== $vmId) {
            throw new Failure('Narwhal 实例 ID 不匹配', 502, 'PROVIDER_INVALID_RESPONSE');
        }

        return [
            'id' => $vmId,
            'remark' => (string) ($row['remark'] ?? ''),
            'plan_id' => (string) ($row['plan_id'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'auto_renew' => $row['auto_renew'] ?? null,
            'entry_address' => (string) ($row['machine_entry_host'] ?? $row['entry_address'] ?? ''),
            'ssh_port' => (int) ($row['ssh_port'] ?? $row['ssh']['port'] ?? 0),
            'fingerprint' => (string) ($row['ssh_host_fingerprint'] ?? $row['ssh_fingerprint'] ?? $row['ssh']['fingerprint'] ?? ''),
            'credentials' => [
                'username' => (string) ($row['credentials']['username'] ?? ''),
                'password' => (string) ($row['credentials']['password'] ?? ''),
            ],
        ];
    }

    public function restart(string $vmId): void
    {
        $this->request('POST', '/vms/'.$this->id($vmId).'/restart', [], 'RESTART_UNCERTAIN');
    }

    private function mapping(mixed $row): array
    {
        if (! is_array($row)) {
            throw new Failure('Narwhal 端口转发字段无效', 502, 'PROVIDER_INVALID_RESPONSE');
        }
        $transport = $row['protocol'] ?? '';
        $range = ['options' => ['min_range' => 1, 'max_range' => 65535]];
        $guest = filter_var($row['guest_port'] ?? null, FILTER_VALIDATE_INT, $range);
        $host = filter_var($row['host_port'] ?? null, FILTER_VALIDATE_INT, $range);
        if (! in_array($transport, ['tcp', 'udp'], true) || $guest === false || $host === false) {
            throw new Failure('Narwhal 端口转发字段无效', 502, 'PROVIDER_INVALID_RESPONSE');
        }

        return ['transport' => $transport, 'guest_port' => $guest, 'host_port' => $host];
    }

    public function forwards(string $vmId): array
    {
        $data = $this->request('GET', '/vms/'.$this->id($vmId).'/port-forwards');
        if (! array_is_list($data)) {
            throw new Failure('Narwhal 转发列表格式异常', 502, 'PROVIDER_INVALID_RESPONSE');
        }

        return array_map($this->mapping(...), $data);
    }

    public function forward(string $vmId, string $transport, int $guestPort, int $hostPort): array
    {
        $body = ['protocol' => $transport, 'guest_port' => $guestPort, 'host_port' => $hostPort];
        $expected = $this->mapping($body);
        $data = $this->request('POST', '/vms/'.$this->id($vmId).'/port-forwards', ['json' => $body], 'PORT_UNCERTAIN');
        try {
            $observed = $this->mapping($data);
        } catch (Failure) {
            $observed = null;
        }
        if ($observed !== $expected) {
            throw new Failure('Narwhal 转发结果未确认，请先对账', 502, 'PORT_UNCERTAIN');
        }

        return $expected;
    }

    public function removeForward(string $vmId, string $protocol, int $hostPort): void
    {
        if (! in_array($protocol, ['tcp', 'udp'], true) || $hostPort < 1 || $hostPort > 65535) {
            throw new Failure('Narwhal 端口转发字段无效', 422, 'PORT_INVALID');
        }
        $this->request('DELETE', '/vms/'.$this->id($vmId).'/port-forwards/'.$protocol.'/'.(string) $hostPort, [], 'PORT_UNCERTAIN');
    }

    public function refundPreview(string $vmId): array
    {
        $data = $this->request('GET', '/vms/'.$this->id($vmId).'/refund-preview');
        $amount = $data['refund_amount'] ?? '';
        if (! is_numeric($amount) || ! preg_match('/\A\d+(?:\.\d+)?\z/', (string) $amount)) {
            throw new Failure('Narwhal 退款金额无法核验', 502, 'PROVIDER_INVALID_RESPONSE');
        }
        $eligible = true;
        foreach (['eligible', 'can_refund', 'refundable'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== true) {
                $eligible = false;
            }
        }
        return [
            'refund_amount' => (string) $amount,
            'eligible' => $eligible,
            'days_remaining' => (int) ($data['remaining_days'] ?? $data['days_remaining'] ?? 0),
            'traffic_blocked' => ($data['traffic_blocked'] ?? false) === true,
        ];
    }

    public function refund(string $vmId): void
    {
        $this->request('DELETE', '/vms/'.$this->id($vmId), [], 'REFUND_UNCERTAIN');
    }
}
