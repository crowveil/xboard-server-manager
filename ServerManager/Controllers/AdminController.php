<?php

namespace Plugin\ServerManager\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB};
use Plugin\ServerManager\Providers\NarwhalClient;
use Plugin\ServerManager\Services\{
    Failure,
    Hosts,
    Instances,
    NativeConfig,
    Profiles,
    Settings,
    Store,
    CarrierOperations,
    LocationOrder,
    Locations,
    Logs,
    NodeTemplates,
    NodeSecrets,
    Certificates,
    CertificateProtocols,
    CertificateAccess,
};
use Plugin\ServerManager\Transport\Ssh;

final class AdminController
{
    private function action(callable $fn, int $status = 200)
    {
        try {
            $u = Auth::guard('sanctum')->user();
            if (!$u || !$u->is_admin || $u->banned || !Settings::enabled()) {
                throw new Failure('需要有效的 XBoard 管理员登录并启用插件', 403);
            }
            return response()->json($fn(), $status)->header('Cache-Control', 'private, no-store');
        } catch (Failure $e) {
            return response()
              ->json(['error' => $e->reason, 'code' => $e->kind === 'error' ? 'REQUEST_FAILED' : $e->kind, 'fields' => (object) $e->fields], $e->status)
              ->header('Cache-Control', 'private, no-store');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['error' => '请检查表单字段', 'code' => 'VALIDATION_FAILED', 'fields' => $e->errors()], 422)->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $e) {
            return response()
              ->json(['error' => '操作失败，请检查插件运行环境', 'code' => 'OPERATION_FAILED', 'fields' => (object) []], 502)
              ->header('Cache-Control', 'private, no-store');
        }
    }
    public function session()
    {
        return $this->action(fn () => [
            'version' => Settings::version(),
            'baseline' => Settings::BASELINE,
        ]);
    }
    public function state(Request $request)
    {
        return $this->action(function () use ($request) {
            $saved = Store::read('settings');
            $panel =
              $saved['panel_url'] ??
              ((string) admin_setting('app_url', '') ?: NativeConfig::origin($request));
            return [
              'version' => Settings::version(),
              'baseline' => Settings::BASELINE,
              'root' => Settings::ROOT,
              'panel_url' => $panel,
              'worker' => Store::read('worker'),
              'heartbeat_grace' => \Plugin\ServerManager\Services\Worker::grace(),
              'templates' => Profiles::all(),
              'node_templates' => NodeTemplates::all(),
              'certificates' => Certificates::all(),
              'certificate_rules' => CertificateProtocols::rules(),
              'certificate_settings' => CertificateAccess::settings(),
              'key_generators' => ['vless_encryption' => NodeSecrets::vlessTool() !== null],
            ];
        });
    }
    public function probe(Request $request)
    {
        return $this->action(function () use ($request) {
            $c = Hosts::connection(array_merge($request->all(), ['username' => 'root']));
            return ['fingerprint' => Ssh::probe($c['host'], $c['port'])];
        });
    }
    public function logs(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate([
              'instance_id' => 'nullable|string|size:32',
              'source' => 'nullable|in:plugin,remote',
              'level' => 'nullable|in:info,warn,error,debug',
              'since' => 'nullable|integer|min:0',
              'until' => 'nullable|integer|min:0',
              'before' => 'nullable|integer|min:1',
            ]);
            return Logs::query($v) + [
              'instances' => DB::table('server_manager_instances')
                ->orderByDesc('created_at')
                ->limit(300)
                ->get([
                  'id',
                  'host_id',
                  'name',
                  'address',
                  'port',
                  'created_at',
                  'ended_at',
                  'debug_until',
                ]),
            ];
        });
    }
    public function debug(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate([
              'instance_id' => 'required|string|size:32',
              'enabled' => 'required|boolean',
            ]);
            $i = DB::table('server_manager_instances')->where('id', $v['instance_id'])->first();
            if (!$i) {
                throw new Failure('实例不存在', 404);
            }
            $until = $v['enabled'] ? time() + 3600 : 0;
            DB::transaction(function () use ($i, $until) {
                $r = Hosts::table()->where('instance_id', $i->id)->lockForUpdate()->first();
                if ($r && $r->lease_until > time()) {
                    throw new Failure('正在执行任务，请稍后切换 Debug', 409);
                }
                DB::table('server_manager_instances')
                  ->where('id', $i->id)
                  ->update(['debug_until' => $until]);
                if ($r && !$i->ended_at) {
                    Hosts::table()
                      ->where('id', $r->id)
                      ->update(['debug_until' => $until, 'action' => 'ensure', 'next_check_at' => 0]);
                }
            });
            Logs::write(
                $i->host_id,
                $i->id,
                $until
                ? '已开启 Debug 60 分钟；当前托管实例将在下一次任务启用详细日志，归档实例只开放导出。'
                : '已关闭 Debug；当前实例将在下一次任务恢复原日志级别。',
            );
            return ['ok' => true, 'debug_until' => $until];
        });
    }
    public function exportLogs(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['instance_id' => 'required|string|size:32']);
            $i = DB::table('server_manager_instances')->where('id', $v['instance_id'])->first();
            if (!$i) {
                throw new Failure('实例不存在', 404);
            }
            return Logs::export($i);
        });
    }
    public function nodeSources(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate([
              'q' => 'nullable|string|max:120',
              'page' => 'nullable|integer|min:1',
            ]);
            return NodeTemplates::sources($v['q'] ?? '', $v['page'] ?? 1);
        });
    }
    public function nodeMachines(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate([
              'q' => 'nullable|string|max:120',
              'page' => 'nullable|integer|min:1',
            ]);
            return NodeTemplates::sources($v['q'] ?? '', $v['page'] ?? 1, true);
        });
    }
    public function nodeImport(Request $request)
    {
        return $this->action(fn () => NodeTemplates::import($request->all()));
    }
    public function nodeTemplate(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['id' => 'required|string|size:32']);
            return NodeTemplates::detail($v['id']);
        });
    }
    public function saveNodeTemplate(Request $request)
    {
        return $this->action(fn () => NodeTemplates::save($request->all()));
    }
    public function deleteNodeTemplate(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['id' => 'required|string|size:32']);
            NodeTemplates::delete($v['id']);
            return ['ok' => true];
        });
    }
    public function saveTemplate(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate([
              'id' => 'nullable|string|size:32',
              'name' => 'required|string|max:80',
              'profile' => 'required|array',
            ]);
            $p = Profiles::validate($v['profile']);
            if (!empty($v['id'])) {
                if (!DB::table('server_manager_templates')->where('id', $v['id'])->exists()) {
                    throw new Failure('运行模板不存在，请重新加载', 404);
                }
                DB::table('server_manager_templates')
                  ->where('id', $v['id'])
                  ->update([
                    'name' => $v['name'],
                    'profile' => json_encode($p),
                  ]);
                return ['templates' => Profiles::all()];
            }
            if (DB::table('server_manager_templates')->count() >= 100) {
                throw new Failure('自定义模板最多保存 100 个');
            }
            DB::table('server_manager_templates')->insert([
              'id' => bin2hex(random_bytes(16)),
              'name' => $v['name'],
              'profile' => json_encode($p),
              'created_at' => time(),
            ]);
            return ['templates' => Profiles::all()];
        });
    }
    public function deleteTemplate(Request $request)
    {
        return $this->action(function () use ($request) {
            $v = $request->validate(['id' => 'required|string|size:32']);
            DB::table('server_manager_templates')->where('id', $v['id'])->delete();
            return ['templates' => Profiles::all()];
        });
    }
    public function certificateSettings(Request $r)
    {
        return $this->action(fn () => ['settings' => CertificateAccess::save($r->all())]);
    }
    public function certificateSave(Request $r)
    {
        return $this->action(fn () => Certificates::save($r->all()));
    }
    public function certificateDelete(Request $r)
    {
        return $this->action(function () use ($r) {
            $v = $r->validate(['id' => 'required|string|size:32']);
            Certificates::delete($v['id']);
            return ['ok' => true];
        });
    }
    public function certificatePreview(Request $r)
    {
        return $this->action(function () use ($r) {
            $v = $r->validate(['id' => 'required|string|size:32', 'config' => 'required|array']);
            return Certificates::preview($v['id'], $v['config']);
        });
    }
    public function certificateRefresh()
    {
        return $this->action(fn () => Certificates::refreshAll());
    }
    public function certificateBind(Request $r)
    {
        return $this->action(function () use ($r) {
            $v = $r->validate([
              'node_id' => 'required|integer|min:1',
              'id' => 'nullable|string|size:32',
              'confirm' => 'required|boolean',
            ]);
            Certificates::bindNode($v['node_id'], $v['id'] ?? null, $v['confirm']);
            return ['ok' => true];
        });
    }
    public function certificateDetails(Request $r)
    {
        return $this->action(function () use ($r) {
            $v = $r->validate(['id' => 'required|string|size:32']);
            return Certificates::details($v['id']);
        });
    }
    public function locations(Request $r)
    {
        return $this->action(fn () => Locations::list($r->only(['page', 'q'])));
    }

    public function locationOrder(Request $r)
    {
        return $this->action(fn () => LocationOrder::edit($r->isMethod('PUT') ? $r->validate([
            'revision' => 'required|string|size:64', 'ids' => 'present|array|list', 'ids.*' => 'required|string|distinct:strict',
        ]) : null));
    }

    public function location(string $id)
    {
        return $this->action(fn () => Locations::get($id));
    }

    public function patchLocation(Request $r, string $id)
    {
        return $this->action(function () use ($r, $id) {
            $v = $r->validate(['revision' => 'required|integer|min:1', 'name' => 'sometimes|required|string|max:120', 'desired' => 'sometimes|in:managed,paused']);
            return ['location' => Locations::patch($id, (int) $v['revision'], $v)];
        });
    }

    public function reconnect(Request $r, string $id)
    {
        return $this->submit($r, 'create', ['location_id' => $id]);
    }

    public function editCarrier(Request $r, string $id)
    {
        return $this->action(function () use ($r, $id) {
            $v = $r->validate([
                'revision' => 'required|integer|min:1', 'connection' => 'required|array:host,port,username,password,private_key,passphrase',
                'connection.password' => 'sometimes|required|string|max:1024|prohibits:connection.private_key',
                'connection.private_key' => 'sometimes|required|string|max:16384',
                'connection.passphrase' => 'sometimes|prohibits:connection.password|string|max:1024',
                'profile' => 'sometimes|required|array',
            ]);
            Locations::editCarrier($id, $v);
            return ['ok' => true];
        });
    }

    public function removeRegistration(Request $r, string $id)
    {
        return $this->action(function () use ($r, $id) {
            $input = $r->validate(['machine_id' => 'required|integer|min:1', 'confirm' => 'required|boolean']);
            if ($input['confirm'] !== true) {
                throw new Failure('请确认移除此承载机的 XBoard 服务器登记', 422, 'CONFIRM_REQUIRED');
            }
            return ['ok' => true, 'removed' => Instances::removeRegistration($id, (int) $input['machine_id'])];
        });
    }

    public function carriers(Request $r)
    {
        return $this->action(fn () => Locations::carriers($r->only(['page', 'source', 'lifecycle', 'location_id'])));
    }

    public function operations(Request $r)
    {
        return $this->action(fn () => CarrierOperations::list($r->only(['page', 'location_id', 'parent_id', 'state'])));
    }

    public function operation(string $id)
    {
        return $this->action(fn () => ['operation' => app(CarrierOperations::class)->get($id)]);
    }

    public function retry(string $id)
    {
        return $this->action(fn () => ['operation' => app(CarrierOperations::class)->retry($id)], 202);
    }

    public function plans()
    {
        return $this->action(function () {
            $plans = app(NarwhalClient::class)->plans();
            $fields = array_flip(['id', 'name', 'region', 'price', 'currency', 'traffic_bytes', 'allow_full_refund', 'sold_out', 'owner_id', 'owner_name',
                'machine_id', 'machine_name', 'cpu', 'ram_mb', 'disk_gb', 'bandwidth_mbps', 'remaining', 'description', 'machine_description', 'machine_sla',
                'machine_created_at', 'machine_expires_at', 'machine_tags', 'machine_status', 'machine_vm_type', 'limit_per_user']);
            $supported = array_filter($plans, fn ($plan) => $plan['supports_image']);
            return ['plans' => array_values(array_map(fn ($plan) => array_intersect_key($plan, $fields), $supported))];
        });
    }

    public function speedTestNodes()
    {
        return $this->action(fn () => ['nodes' => app(NarwhalClient::class)->speedTestNodes()]);
    }

    public function couponQuote(Request $request, string $id)
    {
        return $this->action(function () use ($request, $id) {
            $input = $request->validate(['coupon_code' => 'required|string|max:128']);
            return ['quote' => app(NarwhalClient::class)->quote($id, $input['coupon_code'])];
        });
    }

    public function testSpeed(Request $request, string $id)
    {
        return $this->action(function () use ($request, $id) {
            $input = $request->validate(['nodes' => 'required|array|list|min:1|max:10', 'nodes.*' => 'required|string|max:128|distinct:strict']);
            return ['results' => app(NarwhalClient::class)->testSpeed($id, $input['nodes'])];
        });
    }

    public function controlSettings(Request $r)
    {
        return $this->action(fn () => Settings::control($r->isMethod('PATCH') ? $r->validate([
          'panel_url' => 'sometimes|required|string|max:1000', 'default_group_ids' => 'sometimes|array|max:500',
          'narwhal_auto_restart' => 'sometimes|required|boolean:strict',
          'default_group_ids.*' => 'required|integer|min:1', 'narwhal_api_key' => ['sometimes', 'required', 'string', 'max:1024', 'regex:/^[!-~]+$/D'],
        ]) : null, NativeConfig::origin($r)));
    }

    public function createLocation(Request $r)
    {
        return $this->submit($r, 'create');
    }
    public function switchLocation(Request $r, string $id)
    {
        return $this->submit($r, 'switch', ['location_id' => $id]);
    }
    public function runtimeProfile(Request $r, string $id)
    {
        return $this->submit($r, 'runtime_profile', ['location_id' => $id]);
    }
    public function deployLocation(Request $r, string $id)
    {
        return $this->submit($r, 'deploy', ['location_id' => $id]);
    }

    private function nodePlanRules(string $path, bool $required): array
    {
        return [
            $path => ($required ? 'required|array|list|min:1' : 'present|array|list').'|max:30',
            "$path.*" => 'required|array:template_id,revision,entries', "$path.*.template_id" => 'required|string|size:32|distinct',
            "$path.*.revision" => 'required|string|size:64', "$path.*.entries" => 'required|array|list|min:1|max:30',
            "$path.*.entries.*" => 'required|array:entry_id,name,server_port,port', "$path.*.entries.*.entry_id" => 'required|string|size:32',
            "$path.*.entries.*.name" => 'nullable|string|max:200', "$path.*.entries.*.server_port" => 'nullable|integer|min:1|max:65535',
            "$path.*.entries.*.port" => ['nullable', 'regex:/^[0-9]{1,5}(?:-[0-9]{1,5})?$/D'],
        ];
    }

    public function previewNodePlan(Request $r)
    {
        return $this->action(function () use ($r) {
            $v = $r->validate($this->nodePlanRules('node_plan', true) + [
                'location_id' => 'sometimes|required|string|max:32', 'name' => 'required_without:location_id|string|max:120',
            ]);
            $id = $v['location_id'] ?? null;
            $row = $id === null ? null : Locations::row($id);
            $name = $row === null || (isset($v['name']) && CarrierOperations::canReconnect($row)) ? $v['name'] : $row->name;
            return NodeTemplates::previewNames($name, $id, $v['node_plan']);
        });
    }
    public function entry(Request $r, string $id)
    {
        return $this->submit($r, 'entry', ['carrier_id' => $id]);
    }
    public function trust(Request $r, string $id)
    {
        return $this->submit($r, 'trust', ['carrier_id' => $id]);
    }
    public function cleanup(Request $r, string $id)
    {
        return $this->submit($r, 'cleanup', ['carrier_id' => $id]);
    }
    public function upgrade(Request $r, string $id)
    {
        return $this->submit($r, 'upgrade', ['carrier_id' => $id]);
    }
    public function upgradeAll(Request $r)
    {
        return $this->submit($r, 'upgrade_all');
    }

    private function submit(Request $r, string $kind, array $target = [])
    {
        return $this->action(function () use ($r, $kind, $target) {
            $fingerprint = ['required', 'regex:/^SHA256:[A-Za-z0-9+\/]{43}$/D'];
            $rules = ['request_id' => 'required|uuid'];
            if (isset($target['location_id']) || in_array($kind, ['switch', 'deploy', 'entry', 'trust', 'cleanup'], true)) {
                $rules['revision'] = 'required|integer|min:1';
            }
            if ($kind === 'switch' && $r->input('carrier.source') === 'retained') {
                $input = $r->validate($rules + [
                    'carrier' => 'required|array:source,carrier_id',
                    'carrier.source' => 'required|in:retained',
                    'carrier.carrier_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D'],
                    'current_carrier_id' => ['required', 'string', 'different:carrier.carrier_id', 'regex:/^[a-f0-9]{32}$/D'],
                    'retire_previous_cloud' => 'sometimes|boolean:strict',
                    'confirm_zero_refund' => 'sometimes|boolean:strict',
                    'node_plan_mode' => 'missing', 'node_plan' => 'missing', 'runtime_template' => 'missing',
                    'retire_cloud' => 'missing', 'deployment' => 'missing',
                ]);
                if (($input['confirm_zero_refund'] ?? false) && !($input['retire_previous_cloud'] ?? false)) {
                    throw new Failure('必须先确认删除换下的云实例', 422, 'CONFIRM_REQUIRED');
                }
                $requestId = $input['request_id'];
                unset($input['request_id']);
                return ['operation' => app(CarrierOperations::class)->submit('switch', $requestId, $input + $target)];
            }
            $rules['confirm_zero_refund'] = 'missing';
            if ($kind === 'create') {
                $rules += ['name' => 'required|string|max:120', 'deployment' => 'required|array:profile,node_plan', 'deployment.profile' => 'required|array'];
            }
            if (in_array($kind, ['create', 'switch', 'runtime_profile'], true)) {
                $rules += [
                    'runtime_template' => ($kind === 'runtime_profile' ? 'required' : 'sometimes|required').'|array:id,revision',
                    'runtime_template.id' => 'required_with:runtime_template|string|max:32',
                    'runtime_template.revision' => ['required_with:runtime_template', 'string', 'regex:/^[0-9a-f]{64}$/D'],
                ];
            }
            if (in_array($kind, ['deploy', 'switch'], true)) {
                $rules['node_plan_mode'] = 'sometimes|required|in:replace';
            }
            $replace = $r->input('node_plan_mode') === 'replace';
            if ($kind === 'create' || $kind === 'deploy' || ($kind === 'switch' && $replace)) {
                $rules += $this->nodePlanRules($kind === 'create' ? 'deployment.node_plan' : 'node_plan', $kind === 'create' || $replace);
            } elseif ($kind === 'switch') {
                $rules['node_plan'] = 'prohibited';
            }
            if (in_array($kind, ['create', 'switch'], true)) {
                $rules['carrier.source'] = 'required|in:manual,narwhal';
                if ($r->input('carrier.source') === 'manual') {
                    $rules += [
                      'carrier' => 'required|array:source,connection,fingerprint,entry_mode,pinned_address,public_ports',
                      'carrier.connection' => 'required|array:host,port,username,password,private_key,passphrase',
                      'carrier.connection.host' => 'required|string|max:253', 'carrier.connection.port' => 'required|integer|min:1|max:65535',
                      'carrier.connection.username' => ['required', 'regex:/^[a-z_][a-z0-9_-]{0,31}$/iD'],
                      'carrier.connection.password' => 'required_without:carrier.connection.private_key|prohibits:carrier.connection.private_key|nullable|string|max:1024',
                      'carrier.connection.private_key' => 'required_without:carrier.connection.password|nullable|string|max:16384',
                      'carrier.connection.passphrase' => 'nullable|string|max:1024', 'carrier.fingerprint' => $fingerprint,
                      'carrier.entry_mode' => 'required|in:ssh_egress,pinned', 'carrier.pinned_address' => 'required_if:carrier.entry_mode,pinned|nullable|string|max:253',
                      'carrier.public_ports' => 'sometimes|array|max:120', 'carrier.public_ports.*' => 'required|array:node_id,entry_id,port',
                      'carrier.public_ports.*.node_id' => 'nullable|integer|min:1', 'carrier.public_ports.*.entry_id' => 'nullable|string|size:32',
                      'carrier.public_ports.*.port' => 'required|integer|min:1|max:65535',
                    ];
                } else {
                    $rules += ['carrier' => 'required|array:source,plan_id,quote,confirm_purchase', 'carrier.plan_id' => 'required|string|max:128',
                      'carrier.quote' => 'required|array:price,original_price,currency,allow_full_refund,coupon_code',
                      'carrier.quote.price' => ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+)?$/D'],
                      'carrier.quote.original_price' => ['required_with:carrier.quote.coupon_code', 'string', 'max:32', 'regex:/^\d+(?:\.\d+)?$/D'],
                      'carrier.quote.coupon_code' => 'required_with:carrier.quote.original_price|string|max:128',
                      'carrier.quote.currency' => ['required', 'regex:/^[A-Z]{3}$/D'], 'carrier.quote.allow_full_refund' => 'present|boolean', 'carrier.confirm_purchase' => 'required|boolean'];
                }
            }
            $rules += match ($kind) {
                'switch' => ['retire_previous_cloud' => 'sometimes|boolean'],
                'entry' => ['entry_mode' => 'required|in:ssh_egress,pinned', 'pinned_address' => 'required_if:entry_mode,pinned|nullable|string|max:253', 'confirm_apply' => 'required|boolean'],
                'trust' => ['fingerprint' => $fingerprint, 'confirm' => 'required|boolean'],
                'cleanup' => ['mode' => 'required|in:remove_install,refund', 'confirm' => 'required|boolean'],
                'upgrade_all' => ['confirm' => 'required|boolean'],
                default => [],
            };
            $input = $r->validate($rules);
            foreach (['confirm', 'confirm_apply'] as $confirm) {
                if (isset($rules[$confirm]) && $input[$confirm] !== true) {
                    throw new Failure('请明确确认此操作', 422, 'CONFIRM_REQUIRED');
                }
            }
            if (($input['carrier']['source'] ?? null) === 'narwhal' && ($input['carrier']['confirm_purchase'] !== true || !is_bool($input['carrier']['quote']['allow_full_refund']))) {
                throw new Failure('请明确确认套餐报价', 422, 'PURCHASE_CONFIRM_REQUIRED');
            }
            foreach ($input['carrier']['public_ports'] ?? [] as $port) {
                if (isset($port['entry_id']) === isset($port['node_id']) || ($kind === 'create' && !isset($port['entry_id']))
                    || ($kind === 'switch' && !$replace && !isset($port['node_id']))) {
                    throw new Failure('公网端口覆盖必须指向本次操作的条目或节点', 422, 'PORT_INVALID');
                }
            }
            $requestId = $input['request_id'];
            unset($input['request_id']);
            return ['operation' => app(CarrierOperations::class)->submit($kind, $requestId, $input + $target)];
        }, 202);
    }

    public function diagnostics()
    {
        return $this->action(function () {
            $worker = Store::read('worker');
            return [
              'version' => Settings::version(),
              'built_for' => Settings::BASELINE,
              'commit' => Settings::COMMIT,
              'php' => PHP_VERSION,
              'worker_last_tick' => $worker['last_tick'] ?? null,
              'poll_last_tick' => Store::read('address_poll')['last_tick'] ?? null,
              'needs_review_count' => CarrierOperations::table()->where('state', 'needs_review')->count(),
              'enabled' => Settings::enabled(),
              'servers' => Hosts::table()
                ->where('desired', '!=', 'deleted')
                ->get()
                ->map(
                    fn ($r) => [
                    'id' => $r->id,
                    'status' => $r->status,
                    'failures' => $r->failures,
                    'lease_until' => $r->lease_until,
                    'checked_at' => $r->checked_at,
                    'next_check_at' => $r->next_check_at,
            ],
                )
                ->all(),
            ];
        });
    }
}
