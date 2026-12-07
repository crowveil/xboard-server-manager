<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('server_manager_certificates')) {
            Schema::create('server_manager_certificates', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->text('payload');
                $t->bigInteger('updated_at');
            });
        }
        if (!Schema::hasTable('server_manager_certificate_nodes')) {
            Schema::create('server_manager_certificate_nodes', function (Blueprint $t) {
                $t->unsignedBigInteger('node_id')->primary();
                $t->string('certificate_id', 32)->index();
                $t->unsignedBigInteger('machine_id')->nullable();
                $t->string('host_id', 32)->nullable();
                $t->string('instance_id', 32)->nullable();
                $t->string('revision', 64);
                $t->string('managed_hash', 64);
                $t->string('status', 30)->default('panel_updated');
            });
        }
        if (!Schema::hasTable('server_manager_certificate_notifications')) {
            Schema::create('server_manager_certificate_notifications', function (Blueprint $t) {
                $t->unsignedBigInteger('node_id')->primary();
                $t->string('certificate_id', 32)->index();
                $t->string('revision', 64);
                $t->unsignedInteger('attempts')->default(0);
                $t->bigInteger('next_attempt_at')->default(0);
            });
        }
        if (!Schema::hasTable('server_manager_certificate_events')) {
            Schema::create('server_manager_certificate_events', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('certificate_id', 32)->index();
                $t->string('level', 10);
                $t->text('message');
                $t->bigInteger('created_at');
            });
        }
    }
    public function down(): void
    {
    } // Preserve references and audit records when disabling the plugin.
};
