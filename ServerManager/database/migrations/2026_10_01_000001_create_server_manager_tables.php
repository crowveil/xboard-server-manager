<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('server_manager_state')) {
            Schema::create('server_manager_state', function (Blueprint $t) {
                $t->string('key')->primary();
                $t->text('value');
                $t->bigInteger('updated_at');
            });
        }
        if (!Schema::hasTable('server_manager_hosts')) {
            Schema::create('server_manager_hosts', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->unsignedBigInteger('machine_id')->nullable()->unique();
                $t->string('instance_id', 32)->nullable()->index();
                $t->unsignedInteger('generation')->default(1);
                $t->bigInteger('debug_until')->default(0);
                $t->boolean('debug_applied')->default(false);
                $t->bigInteger('last_remote_at')->nullable();
                $t->string('log_hash', 64)->nullable();
                $t->unsignedInteger('revision')->default(1);
                $t->string('name');
                $t->string('endpoint')->unique();
                $t->text('connection');
                $t->text('profile');
                $t->string('fingerprint', 100);
                $t->string('observed_fingerprint', 100)->nullable();
                $t->string('desired', 20)->default('managed');
                $t->string('action', 20)->nullable();
                $t->string('status', 40)->default('queued');
                $t->text('message')->nullable();
                $t->unsignedInteger('failures')->default(0);
                $t->bigInteger('next_check_at')->default(0)->index();
                $t->bigInteger('checked_at')->nullable();
                $t->text('metrics')->nullable();
                $t->string('lease', 32)->nullable();
                $t->bigInteger('lease_until')->default(0);
                $t->bigInteger('created_at');
                $t->bigInteger('updated_at');
            });
        }
        if (!Schema::hasTable('server_manager_events')) {
            Schema::create('server_manager_events', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('host_id', 32)->index();
                $t->string('level', 12);
                $t->string('message', 500);
                $t->bigInteger('created_at')->index();
            });
        }
        if (!Schema::hasTable('server_manager_templates')) {
            Schema::create('server_manager_templates', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->string('name', 80);
                $t->text('profile');
                $t->bigInteger('created_at');
            });
        }
    }
    // Uninstall preserves recovery records and encrypted credentials. See data-removal instructions.
    public function down(): void
    {
    }
};
