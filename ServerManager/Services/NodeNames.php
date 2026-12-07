<?php

namespace Plugin\ServerManager\Services;

use App\Models\Server;
use Illuminate\Support\Facades\DB;

final class NodeNames
{
    private array $state;
    private array $bindings = [];
    private array $slots;
    private array $used;
    private array $conflicts = [];
    private int $next = 1;

    public function __construct(private string $prefix, private ?object $host = null, bool $lock = false)
    {
        $this->state = $host ? Store::read('node_names:'.$host->id) : [];
        $this->slots = $this->state['slots'] ?? [];
        $this->used = array_flip($this->slots);
        if (!$host) {
            return;
        }
        $rows = DB::table('server_manager_node_bindings as b')
            ->leftJoin('v2_server as n', 'n.id', '=', 'b.node_id')
            ->where('b.host_id', $host->id)
            ->orderBy('n.sort')->orderBy('b.node_id')->orderBy('b.id');
        if ($lock) {
            $rows->lockForUpdate();
        }
        foreach ($rows->get(['b.template_id', 'b.entry_id', 'b.node_id', 'n.id as native_id', 'n.machine_id', 'n.name']) as $binding) {
            if (!$binding->entry_id) {
                $this->conflicts[] = '节点 #'.$binding->node_id.' 的模板条目标识缺失。';
                continue;
            }
            $key = $binding->template_id.':'.$binding->entry_id;
            $this->bindings[$key] = $binding;
            if (!$binding->native_id) {
                continue;
            }
            if (!$host->machine_id || (int) $binding->machine_id !== (int) $host->machine_id ||
                DB::table('server_manager_node_bindings')->where('node_id', $binding->node_id)->count() !== 1 ||
                (int) ($this->state['owners'][$key] ?? $binding->node_id) !== (int) $binding->node_id) {
                $this->conflicts[] = '节点 #'.$binding->node_id.' 的原生记录或插件归属已变更。';
                continue;
            }
            // Before a position has a ledger, recognise existing A/B/... names first.
            if (!isset($this->slots[$key]) && str_starts_with($binding->name, $host->name)) {
                $ordinal = self::ordinal(substr($binding->name, strlen($host->name)));
                if ($ordinal !== null) {
                    if (isset($this->used[$ordinal])) {
                        $this->conflicts[] = '节点 #'.$binding->node_id.' 的字母已被另一个条目使用。';
                    } else {
                        $this->used[$ordinal] = $key;
                        $this->slots[$key] = $ordinal;
                    }
                }
            }
        }
        foreach ($this->state['owners'] ?? [] as $key => $nodeId) {
            if (!isset($this->bindings[$key]) && Server::whereKey($nodeId)->exists()) {
                $this->conflicts[] = '节点 #'.$nodeId.' 已脱离原插件绑定。';
            }
        }
        if (!empty($this->state['slots'])) {
            $this->next = max(array_keys($this->used));
        }
        foreach (array_keys($this->bindings) as $key) {
            $this->allocate($key);
        }
    }

    public static function ordinal(string $suffix): ?int
    {
        if (!preg_match('/^[A-Z]+$/D', $suffix)) {
            return null;
        }
        $n = 0;
        foreach (str_split($suffix) as $char) {
            $digit = ord($char) - 64;
            if ($n > intdiv(PHP_INT_MAX - $digit, 26)) {
                return null;
            }
            $n = $n * 26 + $digit;
        }
        return $n;
    }

    private function allocate(string $key): string
    {
        if (!isset($this->slots[$key])) {
            while (isset($this->used[$this->next])) {
                if ($this->next === PHP_INT_MAX) {
                    throw new Failure('此位置已没有可分配的节点序号。', 409, 'NODE_NAME_CONFLICT');
                }
                ++$this->next;
            }
            $this->slots[$key] = $this->next;
            $this->used[$this->next] = $key;
        }
        $index = $this->slots[$key];
        $letters = '';
        while ($index > 0) {
            --$index;
            $letters = chr(65 + $index % 26).$letters;
            $index = intdiv($index, 26);
        }
        return $this->prefix.$letters;
    }

    public function deploymentName(string $templateId, string $entryId): string
    {
        $binding = $this->bindings[$templateId.':'.$entryId] ?? null;
        return $binding?->native_id ? $binding->name : $this->targetName($templateId, $entryId);
    }

    private function targetName(string $templateId, string $entryId): string
    {
        $key = $templateId.':'.$entryId;
        $name = $this->allocate($key);
        $ownId = $this->bindings[$key]->node_id ?? null;
        $this->checkName($name, $ownId);
        return $name;
    }

    private function checkName(string $name, ?int $ownId): void
    {
        if (Server::where('name', $name)->when($ownId, fn ($q) => $q->where('id', '!=', $ownId))->exists()) {
            $this->conflicts[] = '节点名「'.$name.'」已被其他节点使用。';
        }
    }

    public function conflicts(): array
    {
        return array_values(array_unique($this->conflicts));
    }

    public function assertValid(): void
    {
        if ($this->conflicts) {
            throw new Failure('节点名称或归属冲突，请重新预览。', 409, 'NODE_NAME_CONFLICT', fields: ['conflicts' => $this->conflicts()]);
        }
    }

    public function remember(string $templateId, string $entryId, int $nodeId): void
    {
        $this->state['owners'][$templateId.':'.$entryId] = $nodeId;
    }

    public function save(): void
    {
        $this->assertValid();
        foreach ($this->bindings as $key => $binding) {
            $this->state['owners'][$key] ??= (int) $binding->node_id;
        }
        $this->state['slots'] = $this->slots;
        Store::put('node_names:'.$this->host->id, $this->state);
    }
}
