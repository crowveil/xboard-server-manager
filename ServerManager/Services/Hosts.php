<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\{DB, Validator};

final class Hosts
{
    public static function table()
    {
        return DB::table('server_manager_hosts');
    }
    public static function connection(array $v): array
    {
        $rules = [
          'host' => 'required|string|max:253',
          'port' => 'required|integer|min:1|max:65535',
          'username' => ['required', 'string', 'regex:/^[a-z_][a-z0-9_-]{0,31}$/i'],
        ];
        $c = Validator::make($v, $rules)->validate();
        $c['host'] = strtolower(trim($c['host']));
        $c['port'] = (int) $c['port'];
        if (
            !filter_var($c['host'], FILTER_VALIDATE_IP) &&
            !preg_match(
                '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i',
                $c['host'],
            )
        ) {
            throw new Failure('请输入有效 IP 或主机名，不含协议、路径或端口');
        }
        return $c;
    }
}
