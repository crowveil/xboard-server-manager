<?php

namespace {
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    final class HarnessSchema
    {
        public static function create(): void
        {
            Schema::create('v2_plugins', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->string('code')->unique();
                $t->string('version');
                $t->string('type');
                $t->boolean('is_enabled');
                $t->json('config')->nullable();
                $t->timestamp('installed_at')->nullable();
                $t->timestamps();
            });
            Schema::create('v2_server_group', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->timestamps();
            });
            Schema::create('v2_server_machine', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->string('token')->unique();
                $t->text('notes')->nullable();
                $t->boolean('is_active')->default(true);
                $t->unsignedInteger('last_seen_at')->nullable();
                $t->json('load_status')->nullable();
                $t->timestamps();
            });
            Schema::create('v2_server', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('machine_id')->nullable();
                $t->unsignedBigInteger('parent_id')->nullable();
                $t->string('type');
                $t->string('code')->nullable();
                $t->string('name');
                $t->string('host');
                $t->string('port');
                $t->integer('server_port');
                $t->decimal('rate', 8, 2)->default(1);
                $t->boolean('show')->default(true);
                $t->boolean('enabled')->nullable();
                $t->integer('sort')->nullable();
                $t->unsignedBigInteger('u')->default(0);
                $t->unsignedBigInteger('d')->default(0);
                foreach (['group_ids', 'route_ids', 'protocol_settings', 'tags', 'cert_config', 'custom_config'] as $name) {
                    $t->json($name)->nullable();
                }
                $t->timestamps();
            });
        }
    }
}

namespace App\Services {
    final class ServerService
    {
        public static array $usersByNode = [];

        public static function getAvailableUsers($node)
        {
            return collect(self::$usersByNode[$node->id] ?? []);
        }
    }


    final class NodeSyncService
    {
        public static array $notified = [];
        public static array $notifiedMachines = [];

        public static function notifyMachineNodesChanged(int $machineId): void
        {
            self::$notifiedMachines[] = $machineId;
        }

        public static function notifyConfigUpdated($id): void
        {
            self::$notified[] = $id;
        }
    }
}
