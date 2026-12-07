<?php

use App\Models\{Server, ServerMachine};
use Illuminate\Support\Facades\DB;
use Plugin\ServerManager\Services\{Failure, NodeTemplates, Store};

final class NodeNamesTest extends ServerManagerTestCase
{
    private function position(string $name = '东京'): int
    {
        $machine = ServerMachine::create(['name' => $name, 'token' => ServerMachine::generateToken()]);
        $this->carrier('carrier-a', 'location-a', 'pinned', $machine->id);
        DB::table('server_manager_hosts')->where('id', 'location-a')->update(['name' => $name]);
        return $machine->id;
    }

    private function server(int $machine, string $name, int $port, int $sort): int
    {
        return DB::table('v2_server')->insertGetId(['machine_id' => $machine, 'name' => $name,
            'type' => 'trojan', 'host' => 'example.test', 'port' => (string) $port, 'server_port' => $port,
            'sort' => $sort, 'enabled' => true, 'show' => true, 'u' => 321]);
    }

    private function binding(int $node, string $entry): void
    {
        DB::table('server_manager_node_bindings')->insert(['host_id' => 'location-a', 'template_id' => str_repeat('f', 32),
            'template_name' => 'Fixture', 'entry_id' => $entry, 'entry_name' => 'entry', 'node_id' => $node, 'created_at' => 20]);
    }

    private function plan(int $count): array
    {
        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $entries[] = ['label' => 'Entry '.$index, 'config' => [
                'type' => 'trojan', 'name' => 'Template name', 'host' => '{{server_address}}', 'server_port' => 4000 + $index,
                'port' => (string) (4000 + $index), 'rate' => 1, 'show' => true, 'enabled' => true,
                'protocol_settings' => ['network' => 'tcp'],
            ]];
        }
        $template = NodeTemplates::save(['name' => 'Name tests', 'entries' => $entries]);
        return ['template_id' => $template['id'], 'revision' => $template['revision'],
            'entries' => array_map(fn ($e) => ['entry_id' => $e['id']], NodeTemplates::detail($template['id'])['entries'])];
    }

    public function testSelectionOrderCreatesStableNamesAcrossZAndReselection(): void
    {
        $plan = $this->plan(27);
        $plan['entries'] = array_reverse($plan['entries']);
        $this->position();
        $preview = NodeTemplates::previewNames('东京', 'location-a', [$plan]);
        self::assertSame([], $preview['conflicts']);
        self::assertSame(['东京A', '东京Z', '东京AA'], array_map(fn ($i) => $preview['entries'][$i]['name'], [0, 25, 26]));
        self::assertSame(array_column($plan['entries'], 'entry_id'), array_column($preview['entries'], 'entry_id'));
        self::assertSame([], Store::read('node_names:location-a'));

        $plan['entries'][0]['name'] = 'Legacy override';
        $created = NodeTemplates::applyLocked('location-a', [$plan], null);
        self::assertSame(array_column($preview['entries'], 'name'), Server::orderBy('id')->pluck('name')->all());
        $plan['entries'] = [$plan['entries'][26], $plan['entries'][0]];
        $again = NodeTemplates::applyLocked('location-a', [$plan], null);
        self::assertSame([$created[26]['id'], $created[0]['id']], array_column($again, 'id'));
        self::assertSame([false, false], array_column($again, 'created'));
        self::assertSame(['东京AA', '东京A'], array_column(NodeTemplates::previewNames('东京', 'location-a', [$plan])['entries'], 'name'));
    }

    public function testPortReuseRequiresAnOwnedRetiredBindingAndAnInactiveHiddenNode(): void
    {
        $machine = $this->position();
        $plan = $this->plan(1);
        $old = $this->server($machine, '原节点', 4000, 1);
        Server::whereKey($old)->update(['enabled' => false, 'show' => false]);
        try {
            NodeTemplates::applyLocked('location-a', [$plan], null, [$old]);
            self::fail('Unmanaged port owners must be protected');
        } catch (Failure $e) {
            self::assertSame(409, $e->status);
        }
        $this->binding($old, md5('old entry'));
        Server::whereKey($old)->update(['enabled' => true]);
        try {
            NodeTemplates::applyLocked('location-a', [$plan], null, [$old]);
            self::fail('Enabled listeners must be protected');
        } catch (Failure $e) {
            self::assertSame(409, $e->status);
        }
        Server::whereKey($old)->update(['enabled' => false]);
        $new = NodeTemplates::applyLocked('location-a', [$plan], null, [$old])[0]['id'];
        self::assertSame('东京B', Server::find($new)->name);
        self::assertSame('原节点', Server::find($old)->name);
    }

    public function testExplicitReapplyRestoresADeletedNodeButNeverTakesOneFromAnotherMachine(): void
    {
        $this->position();
        $plan = $this->plan(1);
        $gone = NodeTemplates::applyLocked('location-a', [$plan], null)[0]['id'];
        Server::whereKey($gone)->delete();
        $fresh = NodeTemplates::applyLocked('location-a', [$plan], null)[0];
        self::assertTrue($fresh['created']);
        self::assertNotSame($gone, $fresh['id']);
        self::assertSame('东京A', Server::find($fresh['id'])->name);

        $other = ServerMachine::create(['name' => 'Other', 'token' => ServerMachine::generateToken()]);
        Server::whereKey($fresh['id'])->update(['machine_id' => $other->id]);
        try {
            NodeTemplates::applyLocked('location-a', [$plan], null);
            self::fail('Must not take a node back from its new machine');
        } catch (Failure $e) {
            self::assertSame('NODE_NAME_CONFLICT', $e->kind);
        }
        self::assertSame($other->id, (int) Server::find($fresh['id'])->machine_id);
        self::assertSame(1, Server::count());
    }

    public function testEstablishedSparseLedgerAllocatesNewLettersAfterItsHighestSlot(): void
    {
        $machine = $this->position();
        $ledger = ['slots' => [], 'owners' => []];
        foreach (['A' => 1, 'C' => 3] as $suffix => $ordinal) {
            $entry = md5($suffix);
            $node = $this->server($machine, '东京'.$suffix, 10000 + $ordinal, $ordinal);
            $this->binding($node, $entry);
            $key = str_repeat('f', 32).':'.$entry;
            $ledger['slots'][$key] = $ordinal;
            $ledger['owners'][$key] = $node;
        }
        Store::put('node_names:location-a', $ledger);
        $plan = $this->plan(1);
        self::assertSame('东京D', NodeTemplates::previewNames('东京', 'location-a', [$plan])['entries'][0]['name']);
        self::assertSame('东京D', Server::find(NodeTemplates::applyLocked('location-a', [$plan], null)[0]['id'])->name);
    }

    public function testAReusedNodeKeepsItsRealNameEvenIfAnotherNodeTookTheComputedName(): void
    {
        $machine = $this->position();
        $plan = $this->plan(1);
        $id = NodeTemplates::applyLocked('location-a', [$plan], null)[0]['id'];
        Server::whereKey($id)->update(['name' => '用户熟悉的旧名']);
        $manual = $this->server($machine, '东京A', 9001, 1);
        $preview = NodeTemplates::previewNames('新的位置名', 'location-a', [$plan]);
        self::assertSame(['用户熟悉的旧名'], array_column($preview['entries'], 'name'));
        self::assertSame([], $preview['conflicts']);
        self::assertSame($id, NodeTemplates::applyLocked('location-a', [$plan], null)[0]['id']);
        self::assertSame('用户熟悉的旧名', Server::find($id)->name);
        self::assertSame('东京A', Server::find($manual)->name);
    }

    public function testPreviewReportsDuplicatePortMappingKeysAcrossCopiedTemplates(): void
    {
        $first = $this->plan(1);
        $copy = NodeTemplates::save(['name' => 'A copy', 'entries' => NodeTemplates::read($first['template_id'])['entries']]);
        $second = ['template_id' => $copy['id'], 'revision' => $copy['revision'], 'entries' => $first['entries']];
        $preview = NodeTemplates::previewNames('0', null, [$first, $second]);
        self::assertNotEmpty($preview['conflicts']);
        self::assertSame(['0A', '0B'], array_column($preview['entries'], 'name'));
        self::assertSame(0, Server::count());
    }
}
