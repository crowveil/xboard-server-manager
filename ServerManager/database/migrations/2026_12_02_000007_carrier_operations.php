<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('server_manager_operations')) {
            Schema::create('server_manager_operations', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->char('request_id', 36)->unique();
                $t->char('request_hash', 64);
                $t->string('kind', 24);
                foreach (['host_id', 'instance_id', 'parent_id', 'lease'] as $column) {
                    $t->string($column, 32)->nullable();
                }
                $t->unsignedInteger('expected_revision')->nullable();
                $t->string('state', 24);
                $t->string('step', 32);
                $t->longText('payload');
                $t->text('result')->nullable();
                $t->string('error_code', 48)->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->bigInteger('next_run_at')->default(0);
                $t->bigInteger('lease_until')->default(0);
                $t->bigInteger('created_at');
                $t->bigInteger('updated_at');
                $t->bigInteger('finished_at')->nullable();
                $t->index(['state', 'next_run_at'], 'sm_operations_queue_index');
                $t->index(['host_id', 'state'], 'sm_operations_location_index');
                $t->index(['parent_id', 'state'], 'sm_operations_batch_index');
            });
        }
        if (!Schema::hasTable('server_manager_port_forwards')) {
            Schema::create('server_manager_port_forwards', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->string('instance_id', 32);
                $t->string('provider_forward_id', 128)->nullable();
                $t->string('entry_address', 253);
                $t->string('transport', 3);
                $t->unsignedSmallInteger('host_port');
                $t->unsignedSmallInteger('guest_port');
                $t->string('state', 16);
                $t->char('live_key', 64)->nullable()->unique();
                $t->bigInteger('created_at');
                $t->bigInteger('updated_at');
                $t->unique(['instance_id', 'transport', 'guest_port'], 'sm_forwards_guest_unique');
            });
        }
    }

    public function down(): void
    {
    }
};
