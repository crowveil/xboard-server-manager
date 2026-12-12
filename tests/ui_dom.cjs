'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const assets = path.join(__dirname, '../ServerManager/resources/assets');
const url = 'https://panel.test/plugins/server_manager/console.html';
const token = 'synthetic-admin';
const prefix = '/api/v1/server-manager/admin/';
const read = (name) => fs.readFileSync(path.join(assets, name), 'utf8');
const carrier = {
  id: 'carrier-a',
  name: '样例主机',
  location_id: 'loc-a',
  source: 'manual',
  lifecycle: 'active',
  ssh_host: 'test.invalid',
  ssh_port: 22,
  entry_address: 'entry.invalid',
  ip_status: 'ok',
  installed_version: 'v0.1',
};
const cloud = {
  ...carrier,
  id: 'carrier-b',
  name: '备用云实例',
  source: 'narwhal',
  lifecycle: 'retained',
  native_machine_id: 19,
};
const location = {
  id: 'loc-a',
  name: '样例位置 <img>',
  revision: 4,
  desired: 'managed',
  status: 'online',
  active_carrier_id: carrier.id,
  active_carrier_name: carrier.name,
  active_carrier_source: carrier.source,
  node_count: 1,
  enabled_node_count: 1,
};
const rebind = {
  location: { ...location, active_carrier_source: 'narwhal' },
  carriers: [
    { ...carrier, source: 'narwhal', native_machine_id: 27 },
    { ...cloud, name: carrier.name, ssh_host: 'retained.invalid' },
  ],
};
const task = {
  id: 'task-a',
  kind: 'create',
  state: 'needs_review',
  step: 'reconcile',
  error: { code: 'PURCHASE_UNCERTAIN', message: '需要核对订单' },
};
const combo = {
  id: 'bundle-a',
  name: '样例组合',
  revision: 'rev-a',
  entries: [
    {
      id: 'entry-a',
      label: '样例条目',
      type: 'vless',
      name: '样例节点',
      port: '443',
      server_port: 443,
    },
  ],
};
const nodes = [
  {
    id: 100,
    name: '样例节点',
    type: 'vless',
    host: 'entry.invalid',
    port: '443',
    server_port: 443,
    enabled: true,
    show: true,
    template_id: combo.id,
    entry_id: 'entry-a',
  },
  {
    id: 101,
    name: '旧节点 B',
    type: 'hysteria',
    template_id: 'bundle-b',
    entry_id: 'entry-b',
    template_suspended: true,
    template_restore_enabled: true,
    template_restore_show: false,
    enabled: false,
    show: false,
    port: '8443',
    server_port: 8443,
  },
  {
    id: 102,
    name: '手工节点',
    type: 'trojan',
    template_id: null,
    entry_id: null,
    enabled: true,
    show: true,
    port: '7443',
    server_port: 7443,
  },
];
const alternate = {
  id: 'bundle-b',
  revision: 'rev-b',
  name: '备用组合',
  entries: [
    { id: 'entry-b', label: '备用条目', type: 'hysteria', server_port: 8443, port: '8443' },
    { id: 'entry-c', label: '新条目', type: 'trojan', server_port: 6443, port: '6443' },
  ],
};
const machineA = '11111111-1111-4111-8111-111111111111';
const machineB = '22222222-2222-4222-8222-222222222222';
const planA = {
  id: 'plan-a',
  name: '经济实例',
  region: 'JP',
  machine_id: machineA,
  machine_name: '合成母机',
  machine_description: '东京机房的合成说明',
  machine_vm_type: 'podman',
  machine_status: 'online',
  machine_sla: 99.8,
  machine_created_at: 1704067200,
  machine_expires_at: 0,
  machine_tags: ['双线'],
  owner_name: '合成商家',
  owner_id: '6dfbe5ac-fixture',
  cpu: 2,
  ram_mb: 512,
  disk_gb: 8,
  bandwidth_mbps: 300,
  traffic_bytes: 1073741824,
  description: '合成套餐说明',
  limit_per_user: true,
  price: '1.20',
  currency: 'USD',
  remaining: 3,
  allow_full_refund: true,
  sold_out: false,
};
const plans = [
  planA,
  { ...planA, id: 'plan-full', name: '售罄实例', remaining: 0, sold_out: true },
  {
    ...planA,
    id: 'plan-b',
    name: '流量不限实例',
    machine_id: machineB,
    machine_name: '备用母机',
    ram_mb: 128,
    machine_description: '备用母机的合成线路说明。'.repeat(16),
    price: '2.75',
    remaining: 0,
    traffic_bytes: 0,
    allow_full_refund: false,
  },
  {
    ...planA,
    id: 'plan-sg',
    name: '狮城实例',
    region: 'SG',
    machine_id: '33333333-3333-4333-8333-333333333333',
    machine_name: '狮城母机',
    remaining: 0,
    sold_out: true,
  },
];
const probes = [
  { id: 'jp-tokyo', label: '东京探针', country: 'JP', group: 'asia' },
  { id: 'sg', label: '新加坡探针', country: 'SG', group: 'asia' },
];
const speedResults = [
  {
    node_id: probes[0].id,
    probe_country: 'JP',
    probe_city: 'Tokyo',
    probe_network: '合成网络',
    avg_rtt: 23,
    packet_loss: 0,
    success: true,
    is_up: true,
  },
];
const runtime = {
  id: 'low64',
  revision: '64-rev',
  name: '64 MiB · 极低内存',
  builtin: true,
  profile: {
    kernel: 'singbox',
    gomemlimit: '32MiB',
    gogc: 20,
    gomaxprocs: 1,
    log_level: 'warn',
    check_minutes: 2,
  },
};
const runtimeTemplates = [
  runtime,
  ...[
    ['light128', '128 MiB · 轻量', '64MiB'],
    ['balanced256', '256 MiB · 均衡', '128MiB'],
    ['standard512', '512 MiB 及以上 · 常规', '256MiB'],
  ].map(([id, name, mem]) => ({
    id,
    name,
    builtin: true,
    revision: id + '-rev',
    profile: { ...runtime.profile, gomemlimit: mem },
  })),
  {
    id: 'custom-xray',
    name: '自定义 Xray',
    builtin: false,
    revision: 'custom-rev',
    profile: { ...runtime.profile, kernel: 'xray', gomemlimit: '256MiB' },
  },
];
const currentRuntime = runtimeTemplates.at(-1);
const loadAssessment = {
  source: 'cgroup_v2',
  status: 'heavy',
  score: 80,
  sample_count: 90,
  window_hours: 24,
  memory_limit_bytes: 128 * 1048576,
  last_sample_at: Math.floor(Date.now() / 1000),
  metrics: {
    cpu: { sufficient: true, high_pct: 75, threshold_pct: 80 },
    memory: { sufficient: true, high_pct: 70, threshold_pct: 80 },
  },
};
const response = (data, status = 200) => ({ data, status });
function mock(override) {
  const calls = [];
  const page = (items, extra = {}) => ({
    items,
    page: 1,
    per_page: 20,
    total: items.length,
    ...extra,
  });
  async function request(target, method, authorization, body) {
    const { pathname, searchParams } = new URL(target, url);
    assert.ok(pathname.startsWith(prefix), pathname);
    assert.equal(authorization, token);
    const action = pathname.slice(prefix.length),
      query = Object.fromEntries(searchParams);
    const entry = { action, method, query, body };
    calls.push(entry);
    const custom = await override?.(entry);
    if (custom) return custom;
    if (action === 'session') return response({ version: '0.2.0' });
    if (action === 'state')
      return response({
        templates: runtimeTemplates,
        node_templates: [combo, alternate],
        certificates: [
          {
            id: 'cert-a',
            name: '样例证书',
            sni: 'example.test',
            revision: 'cert-r1',
            node_count: 1,
            pending_notifications: 0,
          },
        ],
        certificate_settings: {},
      });
    if (action === 'node-plans/preview' && method === 'POST') {
      const selected = body.node_plan.flatMap((g) =>
        g.entries.map((e) => ({
          template_id: g.template_id,
          entry_id: e.entry_id,
        })),
      );
      const letters = { 'entry-a': 'A', 'entry-b': 'B', 'entry-c': 'C' };
      return response({
        entries: selected.map((e, index) => ({
          ...e,
          name: body.location_id
            ? nodes.find((n) => n.template_id === e.template_id && n.entry_id === e.entry_id)
                ?.name || location.name + letters[e.entry_id]
            : body.name + String.fromCharCode(65 + index),
        })),
        conflicts: [],
      });
    }
    if (action === 'locations' && method === 'GET')
      return response(
        page([location], {
          stats: { locations: 1, online_locations: 1, active_carriers: 1, abnormal_carriers: 0 },
        }),
      );
    if (action === 'locations/loc-a' && method === 'GET')
      return response({
        location: {
          ...location,
          profile: currentRuntime.profile,
          runtime_template: {
            id: currentRuntime.id,
            name: currentRuntime.name,
            revision: currentRuntime.revision,
            builtin: false,
          },
        },
        carriers: [carrier, cloud],
        nodes,
        operation: task,
        load_assessment: loadAssessment,
      });
    if (action === 'carriers' && method === 'GET')
      return response(
        page([carrier, cloud], { stats: { active: 1, retained: 1, candidates: 0, abnormal: 0 } }),
      );
    if (action === 'control-settings')
      return response({
        panel_url: 'https://panel.test',
        default_group_ids: ['1'],
        groups: [{ id: 1, name: '样例权限组' }],
        narwhal: { configured: true },
      });
    if (action === 'diagnostics') return response({ version: '0.2.0', needs_review_count: 1 });
    if (action === 'operations')
      return response(page(!query.state || query.state === 'needs_review' ? [task] : []));
    if (action === 'operations/task-a') return response({ operation: task });
    if (action === 'logs') return response({ logs: [], instances: [], next_before: null });
    if (action === 'nodeTemplate')
      return response({
        ...combo,
        entries: [
          {
            id: 'entry-a',
            label: '样例条目',
            protected_fields: ['protocol_settings.reality_settings.private_key'],
            config: { type: 'vless', protocol_settings: { reality_settings: {} } },
          },
        ],
      });
    if (action === 'node-templates/save')
      return response({ id: combo.id, revision: 'rev-b', templates: [combo] });
    if (action === 'probe') return response({ fingerprint: 'SHA256:synthetic-test-fingerprint' });
    if (action === 'providers/narwhal/plans' && method === 'GET') return response({ plans });
    if (action === 'providers/narwhal/speedtest/nodes' && method === 'GET')
      return response({ nodes: probes });
    if (action === `providers/narwhal/machines/${machineA}/test-speed` && method === 'POST')
      return response({ results: speedResults });
    if (method === 'POST')
      return response({ operation: { ...task, id: 'task-accepted', state: 'queued' } }, 202);
    throw new Error(`未匹配合成请求：${method} ${action}`);
  }
  return { calls, request };
}
async function waitFor(check) {
  for (let i = 0; i < 60; i++) {
    const value = check();
    if (value) return value;
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
  assert.fail('等待 DOM 状态超时');
}
function boot(t, api = mock(), authenticated = true) {
  const { JSDOM } = require('jsdom');
  const dom = new JSDOM(read('console.html'), {
    url,
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const { window: w } = dom;
  t.after(async () => {
    await new Promise((resolve) => setImmediate(resolve));
    w.close();
  });
  w.matchMedia = () => ({ matches: false, addEventListener() {} });
  w.HTMLDialogElement.prototype.showModal = function () {
    this.open = true;
    this.querySelector('button')?.focus();
  };
  w.HTMLDialogElement.prototype.close = function () {
    this.open = false;
    this.dispatchEvent(new w.Event('close'));
  };
  if (authenticated)
    w.localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: token }));
  w.fetch = async (target, options) => {
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.cache, 'no-store');
    const { status, data } = await api.request(
      target,
      options.method,
      options.headers.Authorization,
      options.body && JSON.parse(options.body),
    );
    return { ok: status < 400, status, text: async () => JSON.stringify(data) };
  };
  w.eval(read('kit.js'));
  w.eval(read('console.js'));
  const doc = w.document;
  const visible = () => [...doc.querySelectorAll('dialog[open]')].at(-1) || doc;
  const button = (name, scope = visible()) =>
    [...scope.querySelectorAll('button')].find(
      (b) => (b.getAttribute('aria-label') || b.textContent.trim()) === name,
    );
  const label = (name, scope = visible()) =>
    [...scope.querySelectorAll('label.field')]
      .find((l) => l.firstElementChild.textContent === name)
      ?.querySelector('input, select, textarea');
  function set(name, value) {
    const node = label(name);
    assert.ok(node, name);
    if (node.type === 'checkbox') node.checked = value;
    else node.value = value;
    node.dispatchEvent(new w.Event('input', { bubbles: true }));
    node.dispatchEvent(new w.Event('change', { bubbles: true }));
    return node;
  }
  const click = async (name, scope) => (await waitFor(() => button(name, scope))).click();
  async function go(hash) {
    w.location.hash = hash;
    await waitFor(
      () =>
        doc.querySelector(`nav a[aria-current="page"][href="#${hash}"]`) &&
        doc.querySelector('#sm-page .stat.lead'),
    );
  }
  return { doc, w, visible, button, label, set, click, go };
}
module.exports = {
  runtimeTemplates,
  loadAssessment,
  location,
  rebind,
  carrier,
  assets,
  boot,
  mock,
  response,
  read,
  url,
  token,
  waitFor,
  task,
  plans,
  probes,
  machineA,
  machineB,
  speedResults,
};

if (require.main === module) {
  test('四个主导航与承载机子视图，保留旧页面深链和唯一主指标', async (t) => {
    const { doc, go } = boot(t);
    await waitFor(() => doc.querySelector('.stat.lead'));
    const topNav = doc.querySelector('nav[aria-label="管理页面"]');
    assert.deepEqual(
      [...topNav.querySelectorAll('a')].map((a) => a.textContent),
      ['节点部署', '部署模板', '节点证书', '设置与诊断'],
    );
    const pages = [
      ['locations', '节点部署', '节点位置数'],
      ['carriers', '全部承载机', '当前承载机数'],
      ['templates', '部署模板', '节点组合数'],
      ['certificates', '节点证书', '已登记证书数'],
      ['settings', '设置与诊断', '待处理任务数'],
    ];
    assert.equal(doc.querySelector('.page-title').textContent, '节点部署');
    assert.match(doc.body.textContent, /样例位置 <img>/);
    assert.equal(doc.querySelector('img'), null);
    for (const [hash, title, lead] of pages) {
      await go(hash);
      assert.equal(doc.querySelector('.page-title').textContent, title);
      if (hash === 'carriers')
        assert.equal(topNav.querySelector('[aria-current="page"]').hash, '#locations');
      assert.equal(doc.querySelector('.stat.lead .label').textContent, lead);
      assert.equal(doc.querySelectorAll('.stat.lead').length, 1);
    }
    assert.doesNotMatch(doc.body.textContent, /关闭控制台|续期|访问窗口/);
    assert.match(doc.body.textContent, /只影响以后创建的节点/);
  });
  test('无管理员令牌时不发请求', async (t) => {
    const api = mock();
    const { doc } = boot(t, api, false);
    await waitFor(() => doc.querySelector('.kit-gate'));
    assert.match(doc.body.textContent, /需要管理员登录/);
    assert.equal(api.calls.length, 0);
  });
  test('按标准目录登记证书，保留旧记录的自定义路径', async (t) => {
    const legacy = {
      id: 'cert-a',
      revision: 'cert-r1',
      name: '已有证书',
      sni: 'old.example.test',
      cert_path: '/mounted/certs/chain.pem',
      key_path: '/mounted/keys/key.pem',
    };
    const api = mock(({ action }) =>
      action === 'state' ? response({ certificates: [legacy] }) : null,
    );
    const ui = boot(t, api);
    await ui.go('certificates');
    await ui.click('登记证书');
    assert.equal(ui.label('来源路径').value, 'directory');
    ui.set('证书名称', '测试证书');
    ui.set('SNI', 'example.test');
    ui.set('目录名', '../other');
    await ui.click('保存');
    await waitFor(() => /请填写 \/certificates 下的一个目录名/.test(ui.visible().textContent));
    assert.equal(api.calls.filter((r) => r.action === 'certificateSave').length, 0);
    ui.set('目录名', 'edge');
    await ui.click('保存');
    await waitFor(() => !ui.doc.querySelector('dialog'));
    assert.deepEqual(api.calls.find((r) => r.action === 'certificateSave').body, {
      name: '测试证书',
      sni: 'example.test',
      cert_path: '/certificates/edge/fullchain.pem',
      key_path: '/certificates/edge/privkey.pem',
    });
    await ui.click('编辑证书');
    assert.equal(ui.label('来源路径').value, 'files');
    assert.equal(ui.label('证书链路径').value, legacy.cert_path);
    assert.equal(ui.label('私钥路径').value, legacy.key_path);
    await ui.click('保存');
    await waitFor(() => !ui.doc.querySelector('dialog'));
    assert.deepEqual(api.calls.filter((r) => r.action === 'certificateSave')[1].body, {
      ...legacy,
      confirm_affected: false,
    });
  });
  test('证书目录设置仅保存路径，管理员可以立即检查已登记文件', async (t) => {
    const api = mock(({ action }) => {
      if (action === 'state')
        return response({ certificate_settings: { roots: ['/certificates'] } });
      if (action === 'certificateRefresh') return response({ checked: 2, updated: 1, failed: 0 });
      return null;
    });
    const ui = boot(t, api);
    await ui.go('certificates');
    assert.match(ui.doc.body.textContent, /每 5 分钟/);
    await ui.click('设置来源目录');
    assert.equal(ui.label('允许的目录（每行一个）').value, '/certificates');
    ui.set('允许的目录（每行一个）', '/certificates\n/mounted\n');
    await ui.click('保存');
    await waitFor(() => !ui.doc.querySelector('dialog'));
    assert.deepEqual(api.calls.find((r) => r.action === 'certificateSettings').body, {
      roots: ['/certificates', '/mounted'],
    });
    await ui.click('检查并刷新证书');
    await ui.click('确认刷新');
    await waitFor(() => !ui.doc.querySelector('dialog'));
    assert.deepEqual(api.calls.find((r) => r.action === 'certificateRefresh').body, {});
    assert.match(ui.doc.getElementById('sm-notice').textContent, /检查 2 项，更新 1 项，失败 0 项/);
  });
  test('模板 409 后重读；受保护值不回写占位符', async (t) => {
    let conflicts = 0;
    const api = mock(({ action }) =>
      action === 'node-templates/save' && conflicts++ === 0
        ? response({ code: 'STALE_REVISION' }, 409)
        : null,
    );
    const ui = boot(t, api);
    await ui.go('templates');
    await ui.click('编辑组合');
    await waitFor(() => ui.label('节点配置 JSON'));
    assert.match(ui.visible().textContent, /已保存/);
    assert.doesNotMatch(ui.label('节点配置 JSON').value, /已保存|private_key/);
    await ui.click('保存');
    await waitFor(() => !ui.button('放弃草稿并重新读取')?.hidden);
    await ui.click('放弃草稿并重新读取');
    await waitFor(
      () =>
        api.calls.filter((r) => r.action === 'nodeTemplate').length === 2 &&
        ui.label('节点配置 JSON'),
    );
    await ui.click('保存');
    await waitFor(() => api.calls.filter((r) => r.action === 'node-templates/save').length === 2);
    assert.deepEqual(
      api.calls.find((r) => r.action === 'node-templates/save').body.entries[0].config
        .protocol_settings.reality_settings,
      {},
    );
  });
  test('设置页自动加载日志；更早日志沿用已提交的筛选条件', async (t) => {
    const api = mock(({ action, query }) => {
      if (action !== 'logs') return null;
      return response({
        logs: [{ source: 'plugin', level: 'info', message: query.before ? '旧记录' : '新记录' }],
        next_before: query.before ? null : 22,
        instances: [],
      });
    });
    const ui = boot(t, api);
    await waitFor(() => ui.button('部署节点'));
    await ui.go('settings');
    const logs = () => api.calls.filter((r) => r.action === 'logs');
    await waitFor(() => !ui.button('加载更早日志')?.disabled && logs().length === 1);
    ui.set('日志等级', 'error');
    await ui.click('加载更早日志');
    await waitFor(() => ui.doc.body.textContent.includes('旧记录'));
    assert.deepEqual(logs()[1].query, { before: '22' });
    await ui.click('查询日志');
    await waitFor(() => logs().length === 3);
    assert.deepEqual(logs()[2].query, { level: 'error' });
  });
  test('换页后丢弃旧请求结果', async (t) => {
    let release;
    const api = mock(({ action, query }) =>
      action === 'locations' && query.q
        ? new Promise((resolve) => {
            release = resolve;
          })
        : null,
    );
    const ui = boot(t, api);
    await waitFor(() => ui.button('搜索'));
    ui.set('查找位置', '过期查询');
    await ui.click('搜索');
    await waitFor(() => release);
    await ui.go('carriers');
    release(response({ items: [{ name: '旧请求不应显示' }], stats: {}, total: 1 }));
    await new Promise((resolve) => setTimeout(resolve, 40));
    assert.equal(ui.doc.querySelector('.page-title').textContent, '全部承载机');
    assert.doesNotMatch(ui.doc.body.textContent, /旧请求不应显示/);
  });
}
