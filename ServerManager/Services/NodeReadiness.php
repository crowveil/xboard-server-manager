<?php

namespace Plugin\ServerManager\Services;

use App\Models\Server;
use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Plugin\ServerManager\Transport\Remote;

final class NodeReadiness
{
    private static function key(object $host, Server $node): string
    {
        return 'server-manager:listener:'.$host->instance_id.':'.$node->id.':'.$node->server_port.':'.$node->type.':'.sha1(json_encode($node->protocol_settings));
    }

    public static function status(object $host, Server $node): string
    {
        if (!$node->enabled) {
            return 'disabled';
        }
        if (!$node->group_ids) {
            return 'no_group';
        }
        if (ServerService::getAvailableUsers($node)->isEmpty()) {
            return 'no_users';
        }
        return Cache::get(self::key($host, $node), 'unknown');
    }

    public static function inspect(object $host, Remote $remote, ?callable $onLoad = null): void
    {
        $expected = [];
        $requests = [];
        $connected = false;
        try {
            foreach (Locations::nodes($host) as $node) {
                if (!$node->enabled || !$node->group_ids || ServerService::getAvailableUsers($node)->isEmpty()) {
                    continue;
                }
                foreach (Locations::transports($node->type, (array) $node->protocol_settings) as $transport) {
                    $key = $transport.':'.$node->server_port;
                    $requests[$key] = ['transport' => $transport, 'guest_port' => (int) $node->server_port];
                    $expected[self::key($host, $node)][] = $key;
                }
            }
            $sample = $onLoad && ContainerLoad::due($host, (bool) $requests);
            if (!$requests && !$sample) {
                return;
            }
            $remote->connect(Store::unpack($host->connection), $host->fingerprint);
            $connected = true;
            $info = $remote->inspect($host->id, $sample);
            if (($info['instance'] ?? '') !== $host->instance_id) {
                return;
            }
            if ($sample) {
                $onLoad($info);
            }
            if (!$requests) {
                return;
            }
            $observed = [];
            foreach ($remote->verifyListeners($host->id, array_values($requests)) as $row) {
                $observed[$row['transport'].':'.$row['guest_port']] = $row['listening'];
            }
            foreach ($expected as $key => $ports) {
                $checks = array_map(fn ($port) => $observed[$port] ?? null, $ports);
                Cache::put($key, in_array(null, $checks, true) ? 'unknown' : (in_array(false, $checks, true) ? 'missing' : 'listening'), 120);
            }
        } catch (\Throwable) {
            // Diagnostics expire independently of machine heartbeat and recovery.
        } finally {
            if ($connected) {
                $remote->disconnect();
            }
        }
    }
}
