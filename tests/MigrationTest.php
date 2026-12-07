<?php

use Illuminate\Support\Facades\{DB, Schema};
use Plugin\ServerManager\Services\{Settings, Store};

final class MigrationTest extends ServerManagerTestCase
{
    public function testFreshInstallCreatesTheCurrentSchemaAndCanBeEnabledAgain(): void
    {
        self::assertTrue(Schema::hasColumns('server_manager_hosts', ['instance_id', 'revision', 'debug_until']));
        self::assertTrue(Schema::hasColumns('server_manager_instances', ['native_machine_id', 'entry_mode', 'provider_vm_id']));
        self::assertTrue(Schema::hasIndex('server_manager_node_bindings', 'sm_host_bundle_entry_unique', 'unique'));
        self::assertFalse(Schema::hasIndex('server_manager_node_bindings', 'sm_host_template_unique'));
        self::assertFalse(Schema::hasTable('server_manager_cleanups'));
        self::assertFalse(Schema::hasColumn('server_manager_certificates', 'token_hash'));
        self::assertFalse(Schema::hasColumn('server_manager_certificates', 'last_used_at'));
        self::assertSame(0, DB::table('server_manager_operations')->count());
        self::assertSame([], Settings::groupIds());

        Store::put('settings', ['default_group_ids' => [7]]);
        $this->migrate();
        self::assertSame([7], Store::read('settings')['default_group_ids']);
    }
}
