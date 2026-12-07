<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\{Crypt, DB};

final class Store
{
    public static function pack(array $v): string
    {
        return Crypt::encryptString(json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
    public static function unpack(?string $v): array
    {
        return $v === null ? [] : json_decode(Crypt::decryptString($v), true, 64, JSON_THROW_ON_ERROR);
    }
    public static function read(string $k): array
    {
        return self::unpack(DB::table('server_manager_state')->where('key', $k)->value('value'));
    }
    public static function put(string $k, array $v): void
    {
        DB::table('server_manager_state')->updateOrInsert(
            ['key' => $k],
            ['value' => self::pack($v), 'updated_at' => time()],
        );
    }
    public static function locked(string $k, callable $fn): mixed
    {
        DB::table('server_manager_state')->insertOrIgnore([
          'key' => $k,
          'value' => self::pack([]),
          'updated_at' => time(),
        ]);
        return DB::transaction(function () use ($k, $fn) {
            $r = DB::table('server_manager_state')->where('key', $k)->lockForUpdate()->first();
            return $fn(self::unpack($r->value));
        }, 3);
    }
    public static function event(string $id, string $message, string $level = 'info'): void
    {
        $r = Hosts::table()->where('id', $id)->first();
        if ($r && $r->instance_id) {
            Logs::write($id, $r->instance_id, $message, $level);
        }
    }
}
