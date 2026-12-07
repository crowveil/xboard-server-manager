<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\DB;

final class LocationOrder
{
    private const KEY = 'location-order';

    public static function apply($query, ?array $saved = null): void
    {
        $ids = $saved ?? Store::read(self::KEY);
        if ($ids) {
            $cases = [];
            foreach (array_keys($ids) as $index) {
                $cases[] = 'WHEN ? THEN '.(int) $index;
            }
            $query->orderByRaw('CASE id '.implode(' ', $cases).' ELSE '.count($ids).' END', $ids);
        }
    }

    private static function rows(?array $saved = null)
    {
        $q = Hosts::table()->whereNotIn('desired', ['deleted', 'deleting']);
        self::apply($q, $saved);
        return $q->orderByDesc('created_at')->orderBy('id')->get(['id', 'name', 'machine_id']);
    }

    public static function edit(?array $input): array
    {
        $snapshot = static function ($rows) {
            $items = $rows->map(fn ($row) => ['id' => $row->id, 'name' => $row->name])->values()->all();
            return ['items' => $items, 'revision' => hash('sha256', json_encode(array_column($items, 'id'), JSON_THROW_ON_ERROR))];
        };
        if ($input === null) {
            return $snapshot(self::rows());
        }
        return Store::locked(self::KEY, function ($saved) use ($input, $snapshot) {
            $current = $snapshot(self::rows($saved));
            $ids = array_values($input['ids']);
            $expected = array_column($current['items'], 'id');
            if ($current['revision'] !== $input['revision'] || count($expected) !== count($ids) || array_diff($expected, $ids)) {
                throw new Failure('位置清单已变化，请重新打开排序窗口。', 409, 'STALE_REVISION');
            }
            Store::put(self::KEY, $ids);
            return ['saved' => true];
        });
    }

    public static function subscription(array $servers): array
    {
        if (count($servers) < 2) {
            return $servers;
        }
        $machines = [];
        foreach (self::rows() as $rank => $row) {
            if ($row->machine_id) {
                $machines[$row->machine_id] = [$rank, $row];
            }
        }
        $keys = [];
        $managed = [];
        foreach ($servers as $key => $server) {
            $machine = $machines[$server['machine_id'] ?? 0] ?? null;
            if ($machine) {
                [$rank, $row] = $machine;
                $keys[] = $key;
                $managed[] = [$rank, $row, $server];
            }
        }
        if (count($managed) < 2) {
            return $servers;
        }
        $states = DB::table('server_manager_state')->whereIn('key', array_unique(array_map(fn ($m) => 'node_names:'.$m[1]->id, $managed)))->pluck('value', 'key');
        $slots = [];
        foreach ($states as $key => $value) {
            $state = Store::unpack($value);
            foreach ($state['owners'] ?? [] as $entry => $id) {
                $slots[$key][$id] = $state['slots'][$entry] ?? null;
            }
        }
        $sorted = [];
        foreach ($managed as [$rank, $row, $server]) {
            $name = $server['name'];
            $suffix = str_starts_with($name, $row->name) ? substr($name, strlen($row->name)) : '';
            $slot = $slots['node_names:'.$row->id][$server['id']] ?? NodeNames::ordinal($suffix) ?? PHP_INT_MAX;
            $sorted[] = [[$rank, $slot, count($sorted)], $server];
        }
        usort($sorted, fn ($a, $b) => $a[0] <=> $b[0]);
        foreach ($keys as $index => $key) {
            $servers[$key] = $sorted[$index][1];
        }
        return $servers;
    }
}
