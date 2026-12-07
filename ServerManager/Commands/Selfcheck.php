<?php

namespace Plugin\ServerManager\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Schema};
use Plugin\ServerManager\Services\{CarrierOperations, ConsoleAssets, Hosts, Instances, Store};

final class Selfcheck extends Command
{
    protected $signature = 'server-manager:selfcheck {--json}';
    protected $description = '只读核对服务器管理表、绑定、凭据密文和页面资源';

    public function handle(): int
    {
        $report = ['schema' => true, 'assets' => ConsoleAssets::healthy(), 'invalid_ciphertexts' => 0,
            'binding_conflicts' => 0, 'needs_review_count' => 0];
        foreach ([
            'server_manager_hosts' => ['revision'], 'server_manager_instances' => ['source', 'entry_mode'],
            'server_manager_operations' => ['request_id', 'lease'], 'server_manager_port_forwards' => ['live_key'],
            'server_manager_state' => ['key'],
            'server_manager_node_bindings' => ['node_id'], 'v2_server' => ['machine_id'],
            'v2_server_machine' => ['id'],
        ] as $table => $columns) {
            if (!Schema::hasColumns($table, $columns)) {
                $report['schema'] = false;
            }
        }
        if ($report['schema']) {
            foreach (['hosts' => 'connection', 'instances' => 'connection', 'operations' => 'payload', 'state' => 'value'] as $table => $column) {
                foreach (DB::table('server_manager_'.$table)->whereNotNull($column)->select($column)->cursor() as $row) {
                    try {
                        Store::unpack($row->$column);
                    } catch (\Throwable) {
                        $report['invalid_ciphertexts']++;
                    }
                }
            }
            foreach (Hosts::table()->whereNotIn('desired', ['deleting', 'deleted'])->cursor() as $host) {
                if ($host->instance_id && !Instances::table()->where('id', $host->instance_id)->where('host_id', $host->id)
                    ->where('lifecycle', 'active')->where('native_machine_id', $host->machine_id)->exists()) {
                    $report['binding_conflicts']++;
                }
                if ($host->machine_id && !DB::table('v2_server_machine')->where('id', $host->machine_id)->exists()) {
                    $report['binding_conflicts']++;
                }
                $report['binding_conflicts'] += DB::table('server_manager_node_bindings as b')->leftJoin('v2_server as s', 's.id', '=', 'b.node_id')
                    ->where('b.host_id', $host->id)->where(fn ($q) => $q->whereNull('s.id')->orWhereNull('s.machine_id')->orWhere('s.machine_id', '!=', $host->machine_id))->count();
            }
            $report['needs_review_count'] = CarrierOperations::table()->where('state', 'needs_review')->count();
        }
        $report['ok'] = $report['schema'] && $report['assets'] && !$report['invalid_ciphertexts'] && !$report['binding_conflicts']
            && !$report['needs_review_count'];
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));
        } else {
            $this->table(['检查项', '结果'], collect($report)->map(fn ($value, $key) => [$key, is_bool($value) ? ($value ? '通过' : '失败') : $value])->values()->all());
        }
        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
