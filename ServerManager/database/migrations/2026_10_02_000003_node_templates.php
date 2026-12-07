<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('server_manager_node_templates')) {
            Schema::create('server_manager_node_templates', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->string('name', 80);
                $t->string('type', 30);
                $t->longText('payload');
                $t->bigInteger('created_at');
                $t->bigInteger('updated_at');
            });
        }
        if (!Schema::hasTable('server_manager_node_bindings')) {
            Schema::create('server_manager_node_bindings', function (Blueprint $t) {
                $t->increments('id');
                $t->string('host_id', 32);
                $t->string('template_id', 32);
                $t->bigInteger('node_id');
                $t->string('template_name', 80);
                $t->bigInteger('created_at');
                $t->string('entry_id', 32);
                $t->string('entry_name', 80);
                $t->unique(['host_id', 'template_id', 'entry_id'], 'sm_host_bundle_entry_unique');
            });
        }
    }
    public function down(): void
    {
    } // Preserve templates and binding identities on disable/uninstall.
};
