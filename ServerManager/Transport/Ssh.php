<?php

namespace Plugin\ServerManager\Transport;

use Plugin\ServerManager\Services\{Failure, Settings};
use Plugin\ServerManager\Vendor\phpseclib3\Crypt\PublicKeyLoader;

final class Ssh implements Remote
{
    private ?InputSSH $ssh = null;
    private ?string $seen = null;
    private string $prefix = '';
    public static function fingerprint(string $key): string
    {
        $parts = explode(' ', trim($key));
        $raw = base64_decode($parts[1] ?? '', true);
        if (!$raw) {
            throw new Failure('无法读取有效的 SSH 主机公钥', 422, 'ssh');
        }
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $raw, true)), '=');
    }
    private static function socketHost(string $host): string
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;
    }
    public static function probe(string $host, int $port): string
    {
        $ssh = new InputSSH(self::socketHost($host), $port, 10);
        try {
            $key = $ssh->getServerPublicHostKey();
            if (!$key) {
                throw new \RuntimeException();
            }
            return self::fingerprint($key);
        } catch (\Throwable $e) {
            throw new Failure('SSH 不可达或未提供有效主机公钥', 422, 'ssh');
        } finally {
            $ssh->disconnect();
        }
    }
    public function connect(array $c, string $fingerprint): void
    {
        try {
            $this->disconnect();
            $this->seen = null;
            $this->ssh = new InputSSH(self::socketHost($c['host']), (int) $c['port'], 10);
            $key = $this->ssh->getServerPublicHostKey();
            if (!$key) {
                throw new Failure('SSH 未提供有效主机公钥', 422, 'ssh');
            }
            $this->seen = self::fingerprint($key);
            // Verify the host before parsing or sending any user authentication material.
            if (!hash_equals($fingerprint, $this->seen)) {
                throw new Failure('SSH 主机指纹变化，核验后重新信任才能继续', 409, 'hostkey');
            }
            $password = $c['password'] ?? '';
            $key = $c['private_key'] ?? '';
            $passphrase = $c['passphrase'] ?? '';
            if (!is_string($password) || !is_string($key) || !is_string($passphrase) || (($key === '') === ($password === '')) || ($key === '' && $passphrase !== '')) {
                throw new Failure('SSH 密码与私钥必须二选一；口令仅用于私钥', 422, 'auth');
            }
            try {
                $auth = $key === '' ? $password : PublicKeyLoader::loadPrivateKey($key, $passphrase === '' ? false : $passphrase);
            } catch (\Throwable) {
                throw new Failure('无法读取 SSH 私钥，请检查密钥格式和口令', 422, 'auth');
            }
            if (!$this->ssh->login($c['username'], $auth)) {
                throw new Failure('SSH 用户名或认证材料验证失败', 422, 'auth');
            }
            $this->ssh->setTimeout(20);
            $this->ssh->setKeepAlive(5);
            $uid = trim($this->ssh->exec('id -u'));
            if ($uid !== '0') {
                if (
                    trim($this->ssh->exec('command -v sudo >/dev/null 2>&1 && sudo -n id -u 2>/dev/null')) !==
                    '0'
                ) {
                    throw new Failure('登录成功，但需要 root 或免密 sudo 权限', 422, 'privilege');
                }
                $this->prefix = 'sudo -n ';
            }
        } catch (Failure $e) {
            $this->disconnect();
            throw $e;
        } catch (\Throwable) {
            $this->disconnect();
            throw new Failure('SSH 连接失败或超时', 422, 'ssh');
        }
    }
    public function observed(): ?string
    {
        return $this->seen;
    }
    public function publicAddress(bool $prepareDependencies = false): string
    {
        $result = $this->run('', '', 'public_address', ['PREPARE_DEPENDENCIES' => $prepareDependencies ? '1' : '0']);
        $value = base64_decode($result['address_base64'] ?? '', true);
        $ip = $value === false ? '' : trim($value, " \t\r\n");
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new Failure('远端公网 IP 查询返回了无效地址', 502, 'PUBLIC_ADDRESS_INVALID');
        }
        return inet_ntop(inet_pton($ip));
    }
    public function verifyListeners(string $owner, array $listeners): array
    {
        $keys = [];
        $rows = [];
        foreach ($listeners as $item) {
            $transport = $item['transport'] ?? null;
            $port = filter_var($item['guest_port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if (!in_array($transport, ['tcp', 'udp'], true) || $port === false) {
                throw new Failure('监听核验需要有效的协议和单个内部端口', 422, 'LISTENER_INVALID');
            }
            $keys[$transport . '_' . $port] = true;
            $rows[] = ['transport' => $transport, 'guest_port' => $port];
        }
        if (!$rows) {
            return [];
        }
        if (count($keys) > 120) {
            throw new Failure('超出单次监听核验数量', 422, 'LISTENER_INVALID');
        }
        $result = $this->run($owner, '', 'listeners', ['LISTENERS' => implode(' ', array_keys($keys))]);
        foreach ($rows as &$row) {
            $key = $row['transport'] . '_' . $row['guest_port'];
            if (!in_array($result[$key] ?? null, ['0', '1'], true)) {
                throw new Failure('远端监听核验结果不完整', 502, 'LISTENER_UNAVAILABLE');
            }
            $row['listening'] = $result[$key] === '1';
        }
        return $rows;
    }
    private function run(string $owner, string $nonce, string $action, array $vars = []): array
    {
        $head = "#!/bin/sh\nset -eu\numask 077\n";
        foreach (
            array_merge(
                ['ROOT' => Settings::ROOT, 'OWNER' => $owner, 'NONCE' => $nonce, 'ACTION' => $action],
                $vars,
            ) as $k => $v
        ) {
            $head .= $k . '=' . escapeshellarg((string) $v) . "\n";
        }
        $script = $head . file_get_contents(dirname(__DIR__) . '/resources/remote/agent.sh');
        if (!$this->ssh) {
            throw new Failure('SSH 未连接', 422, 'ssh');
        }
        $this->ssh->setTimeout(($vars['PREPARE_DEPENDENCIES'] ?? '0') === '1' ? 180 : 60);
        try {
            $output = $this->ssh->input($this->prefix . 'sh -s', $script, 65536);
        } catch (Failure $e) {
            if (in_array($e->kind, ['EGRESS_TOOLS_MISSING', 'EGRESS_INSTALL_FAILED'], true)) {
                throw $e;
            }
            if ($action === 'public_address' || $action === 'listeners') {
                throw new Failure(
                    $action === 'public_address' ? '远端公网 IP 查询失败，需 curl 与有效的 HTTPS 证书' : '无法核验远端 Xboard-Node 监听状态',
                    502,
                    $action === 'public_address' ? 'PUBLIC_ADDRESS_UNAVAILABLE' : 'LISTENER_UNAVAILABLE',
                );
            }
            throw $e;
        }
        $result = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^SM:([a-z0-9_]+)=([A-Za-z0-9+\/=._-]*)$/', $line, $m)) {
                $result[$m[1]] = $m[2];
            }
        }
        return $result;
    }
    public function inspect(string $owner, bool $sampleLoad = false): array
    {
        return $this->run($owner, '', 'inspect', ['SAMPLE_LOAD' => $sampleLoad ? '1' : '0']);
    }
    public function acquire(string $owner, string $nonce): void
    {
        $this->run($owner, $nonce, 'acquire');
    }
    public function upload(string $owner, string $nonce, array $artifact): void
    {
        $r = escapeshellarg(Settings::ROOT);
        $o = escapeshellarg($owner);
        $n = escapeshellarg($nonce);
        $hash = escapeshellarg($artifact['sha256']);
        $version = escapeshellarg($artifact['version']);
        $this->run($owner, $nonce, 'backup');
        $cmd = "set -eu; umask 077; r=$r; [ ! -L \"\$r\" ] && [ \"\$(cat \"\$r/.owner\")\" = $o ] && [ \"\$(cat \"\$r/.lock/nonce\")\" = $n ] || exit 1; cat > \"\$r/bin/xboard-node.part\"; [ \"\$(sha256sum \"\$r/bin/xboard-node.part\" | cut -d ' ' -f 1)\" = $hash ] || { echo SM_ERROR:CHECKSUM; exit 1; }; chmod 700 \"\$r/bin/xboard-node.part\"; mv \"\$r/bin/xboard-node.part\" \"\$r/bin/xboard-node\"; printf '%s' $hash > \"\$r/.binary-sha256\"; printf '%s' $version > \"\$r/.binary-version\"";
        $stream = fopen($artifact['path'], 'rb');
        if (!$stream) {
            throw new Failure('无法读取缓存程序');
        }
        try {
            $this->ssh->setTimeout(240);
            $this->ssh->input($this->prefix . 'sh -c ' . escapeshellarg($cmd), $stream);
        } finally {
            fclose($stream);
        }
    }
    public function apply(
        string $owner,
        string $nonce,
        array $p,
        int $machineId,
        string $token,
        string $panel,
        bool $restart,
    ): array {
        $root = Settings::ROOT;
        $cfg = [
          'instances' => [
            [
              'panel' => ['url' => $panel],
              'machine' => ['machine_id' => $machineId, 'token_env' => 'SERVER_MANAGER_MACHINE_TOKEN'],
              'kernel' => [
                'type' => $p['kernel'],
                'config_dir' => $root . '/data',
                'geo_data_dir' => $root . '/data',
                'log_level' => !empty($p['_debug']) ? 'debug' : $p['log_level'],
              ],
              'cert' => ['cert_dir' => $root . '/data/certs'],
              'log' => [
                'level' => !empty($p['_debug']) ? 'debug' : $p['log_level'],
                'output' => 'stdout',
              ],
              'runtime' => ['gomemlimit' => $p['gomemlimit'], 'gogc' => $p['gogc']],
              'health_port' => 0,
            ],
          ],
        ];
        // JSON is valid YAML and parsed by Xboard-Node's yaml loader.
        $json = json_encode($cfg, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $env = 'export SERVER_MANAGER_MACHINE_TOKEN=' . escapeshellarg($token) . "\n";
        $env .=
          'export GOMEMLIMIT=' .
          escapeshellarg($p['gomemlimit']) .
          "\nexport GOGC=" .
          (int) $p['gogc'] .
          "\n";
        $env .= $p['gomaxprocs']
          ? 'export GOMAXPROCS=' . (int) $p['gomaxprocs'] . "\n"
          : "unset GOMAXPROCS\n";
        $revision = hash('sha256', $json . $env);
        return $this->run($owner, $nonce, 'apply', [
          'CONFIG_B64' => base64_encode($json),
          'ENV_B64' => base64_encode($env),
          'REVISION' => $revision,
          'INSTANCE' => $p['_instance'] ?? $owner,
          'RESTART' => $restart ? '1' : '0',
        ]) + ['profile_revision' => $revision];
    }
    public function profileAction(string $owner, string $nonce, string $operation, string $action): array
    {
        if (!in_array($action, ['prepare', 'verify', 'restore', 'commit', 'status'], true) || !preg_match('/^[a-f0-9]{32}$/D', $operation)) {
            throw new Failure('运行模板操作标识无效', 422, 'INVALID_OPERATION');
        }
        return $this->run($owner, $nonce, 'profile_'.$action, ['OPERATION' => $operation]);
    }
    public function logs(string $owner): string
    {
        $data = $this->run($owner, '', 'logs');
        return base64_decode($data['log_base64'] ?? '', true) ?: '';
    }
    public function rollback(string $owner, string $nonce): array
    {
        return $this->run($owner, $nonce, 'rollback');
    }
    public function commit(string $owner, string $nonce): void
    {
        $this->run($owner, $nonce, 'commit');
    }
    public function remove(string $owner, string $nonce): void
    {
        $this->run($owner, $nonce, 'remove');
    }
    public function release(string $owner, string $nonce): void
    {
        $this->run($owner, $nonce, 'release');
    }
    public function disconnect(): void
    {
        $ssh = $this->ssh;
        $this->ssh = null;
        $this->prefix = '';
        $ssh?->disconnect();
    }
}
