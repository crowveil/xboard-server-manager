<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('server_manager_instances')) {
            Schema::create('server_manager_instances', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->string('host_id', 32)->index();
                $t->string('name');
                $t->string('address');
                $t->integer('port');
                $t->string('fingerprint', 100);
                $t->longText('snapshot')->nullable();
                $t->bigInteger('debug_until')->default(0);
                $t->bigInteger('created_at');
                $t->bigInteger('ended_at')->nullable();
                $t->string('source', 16)->nullable();
                $t->string('lifecycle', 20)->default('archived');
                $t->unsignedBigInteger('native_machine_id')->nullable();
                $t->string('provider_vm_id', 128)->nullable();
                $t->longText('connection')->nullable();
                $t->string('entry_mode', 20)->nullable();
                $t->string('entry_address', 253)->nullable();
                $t->string('pinned_address', 253)->nullable();
                $t->bigInteger('last_ip_check_at')->nullable();
                $t->bigInteger('next_ip_check_at')->default(0);
                $t->unsignedInteger('ip_failures')->default(0);
                $t->string('ip_status', 20)->default('pending');
                $t->unique(['source', 'provider_vm_id'], 'sm_instances_provider_vm_unique');
                $t->index(['lifecycle', 'next_ip_check_at'], 'sm_instances_poll_index');
                $t->index(['host_id', 'lifecycle'], 'sm_instances_location_index');
            });
        }
        if (!Schema::hasTable('server_manager_logs')) {
            Schema::create('server_manager_logs', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('host_id', 32)->index();
                $t->string('instance_id', 32)->index();
                $t->string('source', 16);
                $t->string('level', 12);
                $t->text('payload');
                $t->bigInteger('created_at')->index();
            });
        }
    }
    public function down(): void
    {
    }
};
