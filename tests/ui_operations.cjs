'use strict';
const assert = require('node:assert/strict');
const test = require('node:test');
const {
  boot,
  mock,
  response,
  waitFor,
  task,
  plans,
  probes,
  machineA,
  speedResults,
  runtimeTemplates,
  loadAssessment,
  location,
  rebind,
  carrier,
} = require('./ui_dom.cjs');

const posts = (api, action) => api.calls.filter((c) => c.method === 'POST' && c.action === action);
async function create(ui) {
  await ui.click('部署节点');
  ui.set('位置名称', '新位置');
  ui.set('样例组合', true);
  await waitFor(() => !ui.button('提交部署任务').disabled);
}
async function ssh(ui, key = false) {
  ui.set('SSH 主机', 'synthetic.invalid');
  if (key) {
    ui.set('认证方式', 'private_key');
    ui.set('SSH 私钥', 'synthetic-key-not-a-real-key');
  } else ui.set('SSH 密码', 'synthetic-password');
}
async function selectMachine(ui, name = '合成母机') {
  await ui.click('选择地区 JP');
  await ui.click('选择母机 ' + name);
}
async function showProbes(ui) {
  const summary = await waitFor(() =>
    [...ui.visible().querySelectorAll('summary')].find((node) =>
      node.textContent.includes('探针测速'),
    ),
  );
  if (!summary.parentElement.open) summary.click();
}

test('自有 SSH 创建，重复点击锁定，网络重试固定请求 ID', async (t) => {
  let reject;
  let attempts = 0;
  const api = mock(({ action, method }) =>
    action === 'locations' && method === 'POST' && attempts++ === 0
      ? new Promise((_, no) => {
          reject = no;
        })
      : null,
  );
  const ui = boot(t, api);
  await create(ui);
  await ssh(ui);
  await ui.click('提交部署任务');
  await waitFor(() => reject);
  assert.ok(ui.button('提交部署任务').disabled);
  await ui.click('提交部署任务');
  assert.equal(posts(api, 'locations').length, 1);
  reject(new Error('synthetic network failure'));
  await waitFor(() => ui.button('用原请求编号重试'));
  assert.ok(ui.label('SSH 密码').matches(':disabled'));
  await ui.click('用原请求编号重试');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  const [first, second] = posts(api, 'locations');
  assert.deepEqual(first.body, second.body);
  assert.match(first.body.request_id, /^[0-9a-f]{8}-[0-9a-f]{4}-4/);
  assert.equal(first.body.carrier.connection.password, 'synthetic-password');
  assert.deepEqual(first.body.deployment.node_plan, [
    { template_id: 'bundle-a', revision: 'rev-a', entries: [{ entry_id: 'entry-a' }] },
  ]);
  assert.match(ui.doc.getElementById('sm-notice').textContent, /排队中/);
  assert.doesNotMatch(ui.doc.documentElement.outerHTML, /synthetic-password/);
  assert.equal(ui.w.localStorage.length, 1);
});

test('云套餐报价明确确认；待对账不重下单', async (t) => {
  const api = mock(({ action, method }) =>
    action === 'locations' && method === 'POST' ? response({ operation: task }, 202) : null,
  );
  const ui = boot(t, api);
  await create(ui);
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui);
  assert.ok(ui.button('选择套餐 售罄实例').disabled);
  assert.ok(ui.button('购买套餐并部署').disabled);
  await ui.click('选择套餐 售罄实例');
  assert.notEqual(ui.button('选择套餐 售罄实例').getAttribute('aria-pressed'), 'true');
  assert.equal(posts(api, 'locations').length, 0);
  await ui.click('选择套餐 经济实例');
  assert.equal(ui.button('选择套餐 经济实例').getAttribute('aria-pressed'), 'true');
  assert.equal(ui.button('购买套餐并部署').disabled, false);
  const selection = ui.button('选择套餐 经济实例').closest('article').textContent;
  for (const field of [
    /1\.20 USD\/月/,
    /2\s*核/,
    /512\s*MB/,
    /8\s*GB/,
    /300\s*Mbps/i,
    /1(?:\.0)?\s*GB/,
    /库存\s*3/,
    /支持早期全额退款/,
    /合成套餐说明/,
    /每个账号限购 1 台/,
  ])
    assert.match(selection, field);
  for (const hostField of ['合成商家', '东京机房的合成说明', '双线', '99.8%'])
    assert.ok(ui.visible().textContent.includes(hostField), hostField);
  assert.doesNotMatch(ui.visible().innerHTML, /粘贴|#商家短码/);
  assert.equal(posts(api, 'locations').length, 0);
  await ui.click('购买套餐并部署');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  assert.deepEqual(posts(api, 'locations')[0].body.carrier, {
    source: 'narwhal',
    plan_id: 'plan-a',
    quote: { price: '1.20', currency: 'USD', allow_full_refund: true },
    confirm_purchase: true,
  });
  assert.match(ui.doc.getElementById('sm-notice').textContent, /待对账/);
  await ui.go('settings');
  await ui.click('查看任务');
  await waitFor(() => ui.button('重试任务'));
  assert.match(ui.visible().textContent, /不会再次下单/);
  assert.equal(posts(api, 'operations/task-a/retry').length, 0);
  await ui.click('重试任务');
  await ui.click('确认重试');
  await waitFor(() => posts(api, 'operations/task-a/retry').length === 1);
  assert.equal(posts(api, 'locations').length, 1);
});

test('报价变化后重新读取，必须重新确认才提交', async (t) => {
  let price = '1.20';
  const api = mock(({ action, method }) => {
    if (action === 'providers/narwhal/plans') return response({ plans: [{ ...plans[0], price }] });
    if (action === 'locations' && method === 'POST' && price === '1.20') {
      price = '1.35';
      return response({ code: 'PLAN_CHANGED' }, 409);
    }
    return null;
  });
  const ui = boot(t, api);
  await create(ui);
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui);
  await ui.click('选择套餐 经济实例');
  await ui.click('购买套餐并部署');
  await waitFor(() => api.calls.filter((c) => c.action === 'providers/narwhal/plans').length === 2);
  assert.ok(ui.button('购买套餐并部署').disabled);
  await selectMachine(ui);
  await ui.click('选择套餐 经济实例');
  assert.match(ui.visible().textContent, /1\.35/);
  assert.equal(posts(api, 'locations').length, 1);
  await ui.click('购买套餐并部署');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  const [first, second] = posts(api, 'locations');
  assert.notEqual(first.body.request_id, second.body.request_id);
  assert.equal(second.body.carrier.quote.price, '1.35');
});

test('核对优惠不下单，换码后忽略迟到报价，明确提交当前折后价', async (t) => {
  const quotePath = 'providers/narwhal/plans/plan-a/quote';
  const quote = {
    coupon_code: 'SAVE',
    original_price: '1.20',
    price: '0.90',
    currency: 'USD',
    allow_full_refund: true,
  };
  let release;
  const api = mock(({ action, body }) => {
    if (action !== quotePath) return null;
    if (body.coupon_code === 'OLD')
      return new Promise((resolve) => {
        release = resolve;
      });
    if (body.coupon_code === 'BAD') return response({ error: '优惠码不适用于该套餐' }, 422);
    return response({ quote });
  });
  const ui = boot(t, api);
  await create(ui);
  assert.equal(ui.label('优惠码（可选）'), undefined);
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui);
  await ui.click('选择套餐 经济实例');
  ui.set('优惠码（可选）', 'OLD');
  assert.ok(ui.button('购买套餐并部署').disabled);
  await ui.click('核对优惠报价');
  await waitFor(() => release);
  ui.set('优惠码（可选）', 'BAD');
  await ui.click('核对优惠报价');
  await waitFor(() => ui.visible().textContent.includes('优惠码不适用于该套餐'));
  assert.ok(ui.button('购买套餐并部署').disabled);
  ui.set('优惠码（可选）', ' SAVE ');
  await ui.click('核对优惠报价');
  await waitFor(() => /优惠后应付 0\.90 USD/.test(ui.visible().textContent));
  release(response({ quote: { ...quote, coupon_code: 'OLD', price: '0.01' } }));
  await new Promise((resolve) => setImmediate(resolve));
  assert.doesNotMatch(ui.visible().textContent, /0\.01/);
  assert.equal(posts(api, 'locations').length, 0);
  assert.deepEqual(
    posts(api, quotePath).map((c) => c.body.coupon_code),
    ['OLD', 'BAD', 'SAVE'],
  );
  await ui.click('购买套餐并部署');
  const call = await waitFor(() => posts(api, 'locations')[0]);
  assert.deepEqual(call.body.carrier, {
    source: 'narwhal',
    plan_id: 'plan-a',
    quote,
    confirm_purchase: true,
  });
});

test('购机换机清除上一套餐的优惠报价，清空优惠码恢复目录价', async (t) => {
  const quote = {
    coupon_code: 'SAVE',
    original_price: '2.75',
    price: '1.75',
    currency: 'USD',
    allow_full_refund: false,
  };
  const api = mock(({ action }) =>
    action === 'providers/narwhal/plans/plan-b/quote' ? response({ quote }) : null,
  );
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('更换服务器');
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui, '备用母机');
  await ui.click('选择套餐 流量不限实例');
  ui.set('优惠码（可选）', 'SAVE');
  await ui.click('核对优惠报价');
  await waitFor(() => !ui.button('购买套餐并换机').disabled);
  await ui.click('选择母机 合成母机');
  await ui.click('选择套餐 经济实例');
  assert.ok(ui.button('购买套餐并换机').disabled);
  assert.doesNotMatch(ui.visible().textContent, /优惠后应付/);
  ui.set('优惠码（可选）', '');
  assert.equal(ui.button('购买套餐并换机').disabled, false);
  ui.set('承载来源', 'manual');
  assert.equal(ui.label('优惠码（可选）'), undefined);
  assert.equal(posts(api, 'locations/loc-a/switch').length, 0);
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui, '备用母机');
  await ui.click('选择套餐 流量不限实例');
  ui.set('优惠码（可选）', 'SAVE');
  await ui.click('核对优惠报价');
  await waitFor(() => !ui.button('购买套餐并换机').disabled);
  await ui.click('购买套餐并换机');
  const call = await waitFor(() => posts(api, 'locations/loc-a/switch')[0]);
  assert.equal(call.body.carrier.plan_id, 'plan-b');
  assert.deepEqual(call.body.carrier.quote, quote);
});

test('云换机切换母机和地区会丢弃旧套餐，确认时只提交当前报价', async (t) => {
  const api = mock();
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('更换服务器');
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui);
  await ui.click('选择套餐 经济实例');
  await ui.click('选择母机 备用母机');
  assert.equal(ui.button('选择套餐 经济实例'), undefined);
  assert.ok(ui.button('购买套餐并换机').disabled);
  await ui.click('购买套餐并换机');
  assert.equal(posts(api, 'locations/loc-a/switch').length, 0);
  await ui.click('选择套餐 流量不限实例');
  await ui.click('选择地区 SG');
  assert.equal(ui.button('选择套餐 流量不限实例'), undefined);
  assert.match(ui.button('选择母机 狮城母机').textContent, /售罄/);
  await ui.click('选择母机 狮城母机');
  assert.ok(ui.button('选择套餐 狮城实例').disabled);
  assert.ok(ui.button('购买套餐并换机').disabled);
  await ui.click('购买套餐并换机');
  assert.equal(posts(api, 'locations/loc-a/switch').length, 0);

  await selectMachine(ui, '备用母机');
  await ui.click('选择套餐 流量不限实例');
  assert.equal(ui.button('购买套餐并换机').disabled, false);
  assert.match(ui.visible().textContent, /月流量 不限/);
  assert.match(ui.visible().textContent, /库存不限/);
  assert.match(ui.visible().textContent, /不支持早期全额退款/);
  await ui.click('购买套餐并换机');
  const call = await waitFor(() => posts(api, 'locations/loc-a/switch')[0]);
  assert.equal(call.body.revision, 4);
  assert.equal(call.body.retire_previous_cloud, false);
  assert.deepEqual(call.body.carrier, {
    source: 'narwhal',
    plan_id: 'plan-b',
    quote: { price: '2.75', currency: 'USD', allow_full_refund: false },
    confirm_purchase: true,
  });
  assert.equal(posts(api, 'locations').length, 0);
});

test('目录和探针可重试，切换母机后丢弃尚未返回的测速结果', async (t) => {
  let catalogLoads = 0;
  let probeLoads = 0;
  let measurements = 0;
  let release;
  const probePath = 'providers/narwhal/speedtest/nodes';
  const speedPath = `providers/narwhal/machines/${machineA}/test-speed`;
  const api = mock(({ action }) => {
    if (action === 'providers/narwhal/plans' && catalogLoads++ === 0)
      return response({ error: '目录暂不可用' }, 503);
    if (action === probePath && probeLoads++ === 0) return response({ error: '探针暂不可用' }, 503);
    if (action === speedPath) {
      if (measurements++ === 0) return response({ error: '测量暂不可用' }, 503);
      return new Promise((resolve) => {
        release = resolve;
      });
    }
    return null;
  });
  const ui = boot(t, api);
  await create(ui);
  ui.set('承载来源', 'narwhal');
  await waitFor(() => ui.visible().textContent.includes('目录暂不可用'));
  await ui.click('重新查询套餐');
  await selectMachine(ui);
  assert.equal(probeLoads, 0);
  assert.equal(posts(api, speedPath).length, 0);

  await showProbes(ui);
  await ui.click('重新读取探针');
  const probeLabel = await waitFor(() =>
    [...ui.visible().querySelectorAll('label')].find(
      (node) =>
        node.textContent.includes(probes[0].label) && node.querySelector('input[type="checkbox"]'),
    ),
  );
  const checkbox = probeLabel.querySelector('input[type="checkbox"]');
  if (!checkbox.checked) checkbox.click();
  assert.equal(posts(api, speedPath).length, 0);
  await ui.click('开始测速');
  await waitFor(() => ui.visible().textContent.includes('测量暂不可用'));
  await ui.click('开始测速');
  await waitFor(() => release);
  assert.deepEqual(
    posts(api, speedPath).map((call) => call.body),
    [{ nodes: [probes[0].id] }, { nodes: [probes[0].id] }],
  );
  await ui.click('选择母机 备用母机');
  release(response({ results: [{ ...speedResults[0], avg_rtt: 8765 }] }));
  await new Promise((resolve) => setImmediate(resolve));
  assert.doesNotMatch(ui.visible().textContent, /8765/);
  assert.deepEqual(
    api.calls.filter((call) => call.method === 'POST').map((call) => call.action),
    ['node-plans/preview', speedPath, speedPath],
  );
});

test('大型目录支持按中文和代码筛选国家或地区，长说明收起且零带宽显示不限', async (t) => {
  const regionCodes = (
    'AD AE AR AT AU BD BE BG BH BR BY CA CH CL CN CO CR CY CZ DE DK EE EG ES FI FR GB GE ' +
    'GR GT HK HR HU ID IE IL IN IS IT JO JP KE KH KR KW KZ LA LT LU LV MA MD ME MK MT MX ' +
    'MY NG NL NO NZ PA PE PH PK PL PT QA RO RS RU SA SE SG SI SK TH TR TW UA US UY VN ZA'
  ).split(' ');
  const description = '这是用于检验折叠的母机线路说明。'.repeat(30);
  const records = regionCodes.map((region, index) => ({
    ...plans[0],
    id: 'plan-' + region,
    machine_id: '00000000-0000-4000-8000-' + String(index + 1).padStart(12, '0'),
    region,
    machine_description: description,
    bandwidth_mbps: 0,
  }));
  const api = mock(({ action }) =>
    action === 'providers/narwhal/plans' ? response({ plans: records }) : null,
  );
  const ui = boot(t, api);
  await create(ui);
  ui.set('承载来源', 'narwhal');
  await waitFor(() => ui.button('选择地区 JP'));
  assert.ok([...ui.visible().querySelectorAll('h4')].some((el) => el.textContent === '国家/地区'));
  for (const query of ['日本', 'jp']) {
    ui.set('筛选地区', query);
    assert.match(ui.button('选择地区 JP').textContent, /日本/);
    assert.equal(ui.button('选择地区 SG'), undefined);
  }
  await selectMachine(ui);
  const disclosure = [...ui.visible().querySelectorAll('details')].find((el) =>
    el.textContent.includes(description),
  );
  assert.ok(disclosure);
  assert.equal(disclosure.open, false);
  const toggle = disclosure.querySelector('summary');
  assert.match(toggle.textContent, /展开全文/);
  toggle.click();
  await waitFor(() => disclosure.open && toggle.textContent.includes('收起说明'));
  toggle.click();
  assert.equal(disclosure.open, false);
  assert.match(ui.button('选择套餐 经济实例').closest('article').textContent, /带宽不限/);
  assert.deepEqual(
    api.calls.filter((call) => call.method === 'POST').map((call) => call.action),
    ['node-plans/preview'],
  );
});

test('位置详情可查看后台变价失败，不会自动重发订单', async (t) => {
  const changed = {
    ...task,
    state: 'failed',
    error: { code: 'PLAN_CHANGED', message: '套餐变价' },
  };
  const api = mock(({ action, method }) =>
    action === 'operations/task-a' && method === 'GET' ? response({ operation: changed }) : null,
  );
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('查看任务');
  await waitFor(() => /套餐报价已变化，请重新查询并确认新报价/.test(ui.visible().textContent));
  assert.equal(ui.button('重试任务'), undefined);
  assert.equal(api.calls.filter((c) => c.method === 'POST').length, 0);
});

test('换机使用位置修订和承载配置，不重发节点配置', async (t) => {
  const api = mock();
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('更换服务器');
  assert.match(ui.visible().textContent, /原节点 ID 和权限组会保留.*换机后保留「样例主机」/);
  await ssh(ui, true);
  ui.set('样例节点 · 公网端口（可选）', 9443);
  await ui.click('确认换机');
  await waitFor(() => posts(api, 'locations/loc-a/switch').length);
  const [{ body }] = posts(api, 'locations/loc-a/switch');
  assert.deepEqual(Object.keys(body).sort(), [
    'carrier',
    'request_id',
    'retire_previous_cloud',
    'revision',
  ]);
  assert.equal(body.revision, 4);
  assert.equal(body.retire_previous_cloud, false);
  assert.deepEqual(body.carrier.public_ports, [{ node_id: 100, port: 9443 }]);
  assert.equal(body.carrier.connection.password, undefined);
  assert.equal(body.carrier.connection.private_key, 'synthetic-key-not-a-real-key');
});

test('每个位置显示实际来源，展开后按承载机角色提供操作', async (t) => {
  const api = mock(({ action }) => {
    if (action !== 'locations') return null;
    return response({
      items: [
        {
          id: 'loc-a',
          name: '位置 A',
          active_carrier_id: 'carrier-a',
          active_carrier_source: 'manual',
        },
        {
          id: 'loc-b',
          name: '位置 B',
          active_carrier_id: 'carrier-b',
          active_carrier_source: 'narwhal',
        },
        { id: 'loc-c', name: '位置 C', active_carrier_id: 'unknown' },
        { id: 'loc-d', name: '位置 D', active_carrier_id: null },
      ],
    });
  });
  const ui = boot(t, api);
  await waitFor(() => ui.button('更多操作'));
  assert.ok(ui.button('批量升级 Xboard-Node'));
  assert.equal(ui.button('批量升级 Xboard-Node').classList.contains('primary'), false);
  const sources = Array.from(
    ui.doc.querySelectorAll('td[data-label="来源"]'),
    (cell) => cell.textContent,
  );
  assert.deepEqual(sources, ['自有 SSH', '独角鲸', '来源未知', '尚未接入']);
  await ui.click('更多操作');
  const button = ui.button('更多操作');
  const panel = ui.doc.getElementById(button.getAttribute('aria-controls'));
  await waitFor(() => ui.button('更换服务器', panel));
  assert.equal(button.getAttribute('aria-expanded'), 'true');
  const rows = Array.from(panel.querySelectorAll('tr'));
  const current = rows.find((r) => r.textContent.includes('样例主机'));
  const previous = rows.find((r) => r.textContent.includes('备用云实例'));
  assert.ok(ui.button('升级 Xboard-Node', current));
  assert.equal(ui.button('退款', current), undefined);
  assert.ok(ui.button('退款', previous));
  assert.ok(ui.button('切回旧机', previous));
  assert.equal(ui.button('切回旧机', current), undefined);
  assert.equal(ui.button('编辑 SSH 配置', previous), undefined);
  button.click();
  assert.equal(button.getAttribute('aria-expanded'), 'false');
  assert.ok(panel.closest('tr').hidden);
});

test('已归档或原位置已删除的云承载机仅供查看', async (t) => {
  const api = mock(({ action, query }) => {
    if (action !== 'carriers') return null;
    const archived = query.lifecycle === 'archived';
    return response({
      items: [
        {
          id: 'old',
          name: archived ? '归档机' : '已移除位置的旧机',
          lifecycle: archived ? 'archived' : 'retained',
          location_id: 'removed',
          location_available: archived,
          source: 'narwhal',
        },
      ],
    });
  });
  const ui = boot(t, api);
  await ui.go('carriers');
  assert.match(ui.doc.body.textContent, /已移除位置的旧机/);
  assert.equal(ui.button('管理承载机'), undefined);
  ui.set('角色', 'archived');
  await waitFor(() => ui.doc.body.textContent.includes('归档机'));
  assert.equal(ui.button('管理承载机'), undefined);
});

test('归档 SSH 可以单独移除 XBoard 登记，保留历史并刷新当前筛选', async (t) => {
  let machine = 31;
  const path = 'carriers/old-ssh/remove-registration';
  const api = mock(({ action, method, query }) => {
    if (action === path && method === 'POST') {
      machine = null;
      return response({ ok: true });
    }
    if (action !== 'carriers') return null;
    const old = {
      id: 'old-ssh',
      source: 'manual',
      name: '退役 SSH',
      location_available: false,
      lifecycle: 'archived',
      native_machine_id: machine,
    };
    return response({ items: query.lifecycle === 'archived' ? [old] : [] });
  });
  const ui = boot(t, api);
  await ui.go('carriers');
  ui.set('角色', 'archived');
  await ui.click('从 XBoard 移除');
  assert.match(ui.visible().textContent, /退役 SSH.*#31/);
  ui.visible().close();
  assert.ok(!api.calls.some((c) => c.action === path));
  await ui.click('从 XBoard 移除');
  await ui.click('确认移除服务器登记');
  await waitFor(() => !ui.doc.querySelector('dialog') && !ui.button('从 XBoard 移除'));
  const [removed] = api.calls.filter((c) => c.action === path);
  assert.equal(removed.method, 'POST');
  assert.deepEqual(removed.body, { machine_id: 31, confirm: true });
  assert.match(ui.doc.body.textContent, /退役 SSH/);
  assert.equal(ui.label('角色').value, 'archived');
  assert.ok(!api.calls.some((c) => c.action.endsWith('/cleanup')));
});

test('已保留的 SSH 可从承载机清单直接移除登记，在用、候选、云及无登记的记录不显示该操作', async (t) => {
  const retained = {
    ...carrier,
    id: 'retained',
    name: '保留 SSH',
    lifecycle: 'retained',
    native_machine_id: 31,
  };
  const cases = [
    retained,
    { ...retained, id: 'current', name: '在用 SSH', lifecycle: 'active' },
    { ...retained, id: 'next', name: '候选 SSH', lifecycle: 'candidate' },
    { ...retained, id: 'cloud', name: '保留云机', source: 'narwhal' },
    { ...retained, id: 'cleared', name: '已清理 SSH', native_machine_id: null },
  ];
  const api = mock(({ action }) => {
    if (action === 'carriers') return response({ items: cases });
    if (action === 'carriers/retained/remove-registration') {
      return response({ error: '仍有关联节点', code: 'MACHINE_IN_USE' }, 409);
    }
    if (action === 'locations/loc-a') return response({ location, nodes: [], carriers: cases });
    return null;
  });
  const ui = boot(t, api);
  await ui.go('carriers');
  const label = '从 XBoard 移除';
  for (const c of cases) {
    const row = [...ui.doc.querySelectorAll('tr')].find((r) => r.textContent.includes(c.name));
    assert.equal(!!ui.button(label, row), c === retained);
  }
  await ui.click(label);
  await ui.click('确认移除服务器登记');
  await waitFor(() => ui.visible().textContent.includes('仍有关联节点'));
  assert.equal(posts(api, 'carriers/retained/remove-registration').length, 1);
  ui.visible().close();
  await ui.go('locations');
  await ui.click('更多操作');
  await waitFor(() => ui.button(label));
  await ui.click(label);
  assert.match(ui.visible().textContent, /保留 SSH.*#31/);
});

test('换走云机显式确认自动卸载退款；后续处理单独展示', async (t) => {
  const sw = {
    id: 'switch-a',
    kind: 'switch',
    state: 'succeeded',
    step: 'accepted',
    result: { children: ['retire-a'] },
  };
  const retirement = {
    id: 'retire-a',
    parent_id: sw.id,
    kind: 'cleanup',
    state: 'needs_review',
    step: 'uninstalled',
    error: { code: 'REFUND_NOT_AVAILABLE', message: '退款资格待核对' },
  };
  const api = mock(({ action, method, query }) => {
    if (action === 'locations/loc-a' && method === 'GET')
      return response({
        location: { id: 'loc-a', name: '云位置', active_carrier_id: 'cloud-old', revision: 7 },
        carriers: [{ id: 'cloud-old', name: '原云机', source: 'narwhal', lifecycle: 'active' }],
        nodes: [],
        operation: sw,
      });
    if (action === 'operations/switch-a') return response({ operation: sw });
    if (action === 'operations' && query.parent_id === sw.id)
      return response({ items: [retirement] });
    if (action === 'operations/retire-a') return response({ operation: retirement });
    return null;
  });
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('更换服务器');
  assert.match(
    ui.visible().textContent,
    /原云机.*自动卸载.*删除云实例.*退款资格和金额由独角鲸决定/,
  );
  await ssh(ui);
  assert.equal(posts(api, 'locations/loc-a/switch').length, 0);
  await ui.click('确认换机，授权旧云机卸载退款');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  assert.equal(posts(api, 'locations/loc-a/switch')[0].body.retire_previous_cloud, true);
  await ui.click('查看任务');
  await waitFor(() => ui.visible().textContent?.includes('退款资格待核对'));
  const child = [...ui.visible().querySelectorAll('tr')].find((r) =>
    r.textContent.includes('retire-a'),
  );
  assert.match(child.textContent, /旧云机卸载与退款.*待对账.*已卸载旧机程序/);
  await ui.click('查看任务', child);
  await waitFor(() => ui.button('重试任务'));
});

for (const [name, remove, zero] of [
  ['切回并保留当前机', false, false],
  ['切回，有退款才删除当前机', true, false],
  ['切回，零退款也删除当前机', true, true],
]) {
  test('切回独角鲸旧机 · ' + name, async (t) => {
    const api = mock(({ action }) => (action === 'locations/loc-a' ? response(rebind) : null));
    const ui = boot(t, api);
    await ui.click('更多操作');
    await ui.click('切回旧机');
    const retire = '旧机接管后删除换下的云实例';
    const noRefund = '可退金额为 0 时也永久删除该实例';
    await waitFor(() => ui.label(retire));
    assert.match(ui.visible().textContent, /当前使用.*#27.*已保留.*#19.*retained\.invalid/);
    assert.equal(ui.label(retire).checked, false);
    assert.equal(ui.label(noRefund), undefined);
    ui.set(retire, true);
    ui.set(noRefund, true);
    ui.set(retire, false);
    assert.equal(ui.label(noRefund), undefined);
    if (remove) {
      ui.set(retire, true);
      assert.equal(ui.label(noRefund).checked, false);
      if (zero) ui.set(noRefund, true);
    }
    assert.equal(ui.button(name).classList.contains('danger-fill'), remove);
    assert.equal(api.calls.filter((c) => c.method !== 'GET').length, 0);
    await ui.click(name);
    await waitFor(() => !ui.doc.querySelector('dialog'));
    const calls = api.calls.filter((c) => c.method !== 'GET');
    assert.deepEqual(
      calls.map((c) => [c.method, c.action]),
      [['POST', 'locations/loc-a/switch']],
    );
    const { request_id, ...body } = calls[0].body;
    assert.ok(request_id);
    assert.deepEqual(body, {
      revision: 4,
      carrier: { source: 'retained', carrier_id: 'carrier-b' },
      current_carrier_id: 'carrier-a',
      retire_previous_cloud: remove,
      confirm_zero_refund: zero,
    });
  });
}

test('从全部承载机直接切回，换下的自有 SSH 只能保留', async (t) => {
  const api = mock();
  const ui = boot(t, api);
  await ui.go('carriers');
  await ui.click('切回旧机');
  await waitFor(() => ui.button('切回并保留当前机'));
  assert.equal(ui.visible().querySelectorAll('input[type="checkbox"]').length, 0);
  assert.match(ui.visible().textContent, /自有 SSH 服务器将保留/);
  await ui.click('切回并保留当前机');
  const { body } = await waitFor(() => posts(api, 'locations/loc-a/switch')[0]);
  assert.equal(body.retire_previous_cloud, false);
  assert.equal(body.confirm_zero_refund, false);
});

test('只允许已保留的同位置云机切回，打开确认前核对最新绑定', async (t) => {
  const [current, old] = rebind.carriers;
  let changed = false;
  const api = mock(({ action }) =>
    action === 'locations/loc-a'
      ? response({
          location: changed ? { ...rebind.location, revision: 5 } : rebind.location,
          carriers: [
            current,
            old,
            { ...old, id: 'candidate', lifecycle: 'candidate' },
            { ...old, id: 'archived', lifecycle: 'archived' },
            { ...old, id: 'manual', source: 'manual' },
            { ...old, id: 'missing', native_machine_id: null },
            { ...old, id: 'foreign', location_id: 'loc-b' },
          ],
        })
      : null,
  );
  const ui = boot(t, api);
  await ui.click('更多操作');
  await waitFor(() => ui.button('切回旧机'));
  assert.equal(
    [...ui.doc.querySelectorAll('button')].filter((b) => b.textContent === '切回旧机').length,
    1,
  );
  changed = true;
  await ui.click('切回旧机');
  await waitFor(() => ui.doc.body.textContent.includes('重新读取并核对两台机器'));
  assert.equal(ui.doc.querySelector('dialog'), null);
  assert.equal(posts(api, 'locations/loc-a/switch').length, 0);
});

test('切回清理子任务和重试提示明确显示零退款授权', async (t) => {
  const operation = {
    ...task,
    kind: 'cleanup',
    parent_id: 'return-a',
    result: { rebind: true, confirm_zero_refund: true },
    error: { code: 'SSH_UNAVAILABLE', message: '旧机连接失败' },
    step: 'queued',
  };
  const api = mock(({ action }) => {
    if (action === 'operations') return response({ items: [operation] });
    if (action === 'operations/task-a') return response({ operation });
    return null;
  });
  const ui = boot(t, api);
  await ui.go('settings');
  assert.match(ui.doc.body.textContent, /删除换下的云机（允许零退款）.*初始检查/);
  await ui.click('查看任务');
  await ui.click('重试任务');
  assert.match(ui.visible().textContent, /允许零退款.*永久删除/);
  assert.equal(posts(api, 'operations/task-a/retry').length, 0);
});

test('卸载、退款、单台与全部升级独立确认', async (t) => {
  const api = mock();
  const ui = boot(t, api);
  await ui.go('carriers');
  const findRow = (text) =>
    [...ui.doc.querySelectorAll('tr')].find((r) => r.textContent.includes(text));
  await ui.click('管理承载机', findRow('样例主机'));
  await waitFor(() => ui.button('升级 Xboard-Node'));
  assert.equal(ui.button('退款'), undefined);
  assert.equal(ui.button('卸载'), undefined);
  await ui.click('升级 Xboard-Node');
  assert.equal(posts(api, 'carriers/carrier-a/upgrade').length, 0);
  await ui.click('确认单台升级');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  assert.deepEqual(Object.keys(posts(api, 'carriers/carrier-a/upgrade')[0].body), ['request_id']);
  await ui.click('管理承载机', await waitFor(() => findRow('备用云实例')));
  await ui.click('卸载');
  assert.match(ui.visible().textContent, /保留服务器/);
  ui.visible().close();
  assert.equal(posts(api, 'carriers/carrier-b/cleanup').length, 0);
  await ui.click('退款');
  assert.match(ui.visible().textContent, /删除云实例/);
  await ui.click('确认删除实例并退款');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  assert.equal(posts(api, 'carriers/carrier-b/cleanup')[0].body.mode, 'refund');
  assert.equal(posts(api, 'carriers/carrier-b/cleanup')[0].body.confirm, true);
  await ui.click('批量升级 Xboard-Node');
  assert.equal(posts(api, 'carriers/upgrade-all').length, 0);
  await ui.click('确认批量升级');
  await waitFor(() => posts(api, 'carriers/upgrade-all').length);
  assert.equal(posts(api, 'carriers/upgrade-all')[0].body.confirm, true);
});

test('设置 PATCH 不预填密钥且不持久化', async (t) => {
  const api = mock();
  const ui = boot(t, api);
  await ui.go('settings');
  await ui.click('修改设置');
  const label = '独角鲸 API 密钥（留空不变）';
  assert.equal(ui.label(label).value, '');
  assert.equal(ui.label('独角鲸离线自动重启').checked, true);
  ui.set('独角鲸离线自动重启', false);
  ui.set(label, 'synthetic-provider-secret');
  await ui.click('保存');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  assert.deepEqual(api.calls.find((c) => c.method === 'PATCH').body.default_group_ids, ['1']);
  assert.equal(api.calls.find((c) => c.method === 'PATCH').body.narwhal_auto_restart, false);
  assert.doesNotMatch(ui.doc.documentElement.outerHTML, /synthetic-provider-secret/);
  assert.equal(ui.w.localStorage.length, 1);
});

test('云面板重启开关回显关闭并可单独启用', async (t) => {
  const api = mock(({ action, method }) =>
    action === 'control-settings' && method === 'GET'
      ? response({ panel_url: 'https://panel.test', narwhal_auto_restart: false })
      : null,
  );
  const ui = boot(t, api);
  await ui.go('settings');
  assert.match(ui.doc.body.textContent, /独角鲸离线自动重启已关闭/);
  await ui.click('修改设置');
  assert.equal(ui.label('独角鲸离线自动重启').checked, false);
  ui.set('独角鲸离线自动重启', true);
  await ui.click('保存');
  const { body } = await waitFor(() => api.calls.find((c) => c.method === 'PATCH'));
  assert.equal(body.narwhal_auto_restart, true);
  assert.equal(body.narwhal_api_key, undefined);
});

test('编辑自有 SSH 配置时默认保留凭据', async (t) => {
  const api = mock(({ action, method }) =>
    action === 'carriers/carrier-a/configuration' && method === 'PATCH'
      ? response({ ok: true })
      : null,
  );
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('编辑 SSH 配置');
  ui.set('SSH 用户', 'ops');
  await ui.click('保存');
  const call = await waitFor(() => api.calls.find((c) => c.method === 'PATCH'));
  assert.equal(call.action, 'carriers/carrier-a/configuration');
  assert.equal(call.body.revision, 4);
  assert.deepEqual(Object.keys(call.body.connection).sort(), ['host', 'port', 'username']);
  assert.equal(call.body.profile, undefined);
});

test('未生成承载机的位置可重新配置 SSH 固定入口', async (t) => {
  const api = mock(({ action, method }) =>
    action === 'locations/loc-a' && method === 'GET'
      ? response({
          location: { id: 'loc-a', name: '失败位置', revision: 2 },
          carriers: [],
          nodes: [],
          operation: { kind: 'create', state: 'failed', step: 'prepare' },
        })
      : null,
  );
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('修改配置并重新接入');
  assert.equal(ui.label('位置名称').value, '失败位置');
  assert.equal(ui.label('承载来源').options.length, 1);
  await ssh(ui);
  ui.set('节点公网入口方式', 'pinned');
  ui.set('固定公网入口', 'entry.example.test');
  ui.set('样例组合', true);
  await waitFor(() => !ui.button('提交部署任务').disabled);
  await ui.click('提交部署任务');
  const call = await waitFor(() => posts(api, 'locations/loc-a/reconnect')[0]);
  assert.equal(call.body.revision, 2);
  assert.equal(call.body.carrier.pinned_address, 'entry.example.test');
});

test('新建节点只选择组合和条目，过期名称预览和冲突均不能提交', async (t) => {
  let release;
  const api = mock(({ action, body }) => {
    if (action !== 'node-plans/preview') return null;
    const entries = body.node_plan.flatMap((g) =>
      g.entries.map((e, i) => ({
        template_id: g.template_id,
        entry_id: e.entry_id,
        name: body.name + String.fromCharCode(65 + i),
      })),
    );
    if (body.name === '旧位置')
      return new Promise((resolve) => {
        release = () => resolve(response({ entries, conflicts: [] }));
      });
    return response({ entries, conflicts: body.name === '重名' ? ['面板已有同名节点'] : [] });
  });
  const ui = boot(t, api);
  await ui.click('部署节点');
  assert.equal(ui.button('提交部署任务').disabled, true);
  ui.set('位置名称', '旧位置');
  ui.set('备用组合', true);
  await waitFor(() => release);
  ui.set('位置名称', '重名');
  await waitFor(() => ui.visible().textContent.includes('面板已有同名节点'));
  assert.equal(ui.button('提交部署任务').disabled, true);
  release();
  await new Promise((resolve) => setImmediate(resolve));
  assert.ok(ui.visible().textContent.includes('面板已有同名节点'));
  ui.set('位置名称', '位置');
  await waitFor(() => !ui.button('提交部署任务').disabled);
  const rows = () =>
    [...ui.visible().querySelectorAll('.sm-node-preview tbody tr')].map((row) =>
      [...row.cells].map((c) => c.textContent),
    );
  assert.deepEqual(rows(), [
    ['位置A', 'hysteria', '新建并启用'],
    ['位置B', 'trojan', '新建并启用'],
  ]);
  assert.equal(ui.label('节点名（可选）'), undefined);
  ui.set('备用条目', false);
  await waitFor(() => !ui.button('提交部署任务').disabled);
  assert.deepEqual(rows(), [['位置A', 'trojan', '新建并启用']]);
  assert.equal(posts(api, 'locations').length, 0);
  await ssh(ui);
  await ui.click('提交部署任务');
  const sent = await waitFor(() => posts(api, 'locations')[0]);
  assert.deepEqual(sent.body.deployment.node_plan, [
    { template_id: 'bundle-b', revision: 'rev-b', entries: [{ entry_id: 'entry-c' }] },
  ]);
  assert.ok(sent.body.deployment.profile);
});

test('更换部署节点模板预选正在启用的绑定，分列显示停用、恢复、创建及手工保留', async (t) => {
  const api = mock();
  const ui = boot(t, api);
  await ui.click('更多操作');
  await ui.click('更换部署节点模板');
  assert.equal(ui.label('样例组合').checked, true);
  assert.equal(ui.label('备用组合').checked, false);
  ui.set('样例组合', false);
  assert.equal(ui.button('确认更换节点模板').disabled, true);
  ui.set('备用组合', true);
  await waitFor(() => !ui.button('确认更换节点模板').disabled);
  const rows = [...ui.visible().querySelectorAll('.sm-node-preview tbody tr')].map((row) =>
    [...row.cells].map((c) => c.textContent),
  );
  assert.deepEqual(rows, [
    ['旧节点 B', 'hysteria', '重新启用 · 隐藏'],
    ['样例位置 <img>C', 'trojan', '新建并启用'],
    ['样例节点', 'vless', '将停用并隐藏'],
    ['手工节点', 'trojan', '手工节点 · 保留当前状态'],
  ]);
  assert.equal(ui.label('运行配置'), undefined);
  await ui.click('确认更换节点模板');
  const { body } = await waitFor(() => posts(api, 'locations/loc-a/deploy')[0]);
  assert.equal(body.node_plan_mode, 'replace');
  assert.equal(body.revision, 4);
  assert.deepEqual(body.node_plan, [
    {
      template_id: 'bundle-b',
      revision: 'rev-b',
      entries: [{ entry_id: 'entry-b' }, { entry_id: 'entry-c' }],
    },
  ]);
  assert.equal(body.deployment, undefined);
});

test('换机选择模板后只提交最终选择，返回保留当前则丢弃整份草稿', async (t) => {
  for (const mode of ['replace', 'keep']) {
    const api = mock(),
      ui = boot(t, api);
    await ui.click('更多操作');
    await ui.click('更换服务器');
    assert.equal(ui.label('部署节点模板').value, 'keep');
    assert.equal(ui.label('旧节点 B · 公网端口（可选）'), undefined);
    assert.equal(posts(api, 'node-plans/preview').length, 0);
    ui.set('部署节点模板', 'replace');
    ui.set('样例组合', false);
    ui.set('备用组合', true);
    ui.set('备用条目', false);
    await waitFor(() => !ui.button('确认换机').disabled);
    assert.ok(ui.visible().textContent.includes('样例位置 <img>C'));
    if (mode === 'keep') {
      ui.set('部署节点模板', 'keep');
      assert.equal(ui.label('旧节点 B · 公网端口（可选）'), undefined);
    }
    await ssh(ui);
    await ui.click('确认换机');
    const { body } = await waitFor(() => posts(api, 'locations/loc-a/switch')[0]);
    assert.equal(body.node_plan_mode, mode === 'keep' ? undefined : 'replace');
    assert.deepEqual(
      body.node_plan,
      mode === 'keep'
        ? undefined
        : [{ template_id: 'bundle-b', revision: 'rev-b', entries: [{ entry_id: 'entry-c' }] }],
    );
    assert.equal(body.deployment, undefined);
    assert.equal(body.retire_previous_cloud, false);
  }
});

test('新建明确显示 Go 软目标，套餐建议不会覆盖手选内核，提交运行模板版本和对应参数', async (t) => {
  const api = mock(),
    ui = boot(t, api);
  await create(ui);
  assert.equal(ui.label('Xboard-Node 运行模板').value, 'low64');
  assert.match(ui.visible().textContent, /Go 软内存目标 32 MiB/);
  ui.set('Xboard-Node 运行模板', 'custom-xray');
  ui.set('承载来源', 'narwhal');
  await selectMachine(ui, '备用母机');
  await ui.click('选择套餐 流量不限实例');
  assert.equal(ui.label('Xboard-Node 运行模板').value, 'custom-xray');
  assert.match(ui.visible().textContent, /套餐标称内存 128 MB.*建议运行档 128 MiB · 轻量/);
  assert.match(ui.visible().textContent, /256MiB 已达到或超过套餐标称内存 128 MB/);
  assert.match(ui.visible().textContent, /xray → singbox/);
  await ui.click('使用建议档 · 128 MiB · 轻量');
  assert.equal(ui.label('Xboard-Node 运行模板').value, 'light128');
  assert.equal(posts(api, 'locations').length, 0);
  await ui.click('购买套餐并部署');
  const { body } = await waitFor(() => posts(api, 'locations')[0]);
  assert.deepEqual(body.runtime_template, { id: 'light128', revision: 'light128-rev' });
  assert.deepEqual(body.deployment.profile, runtimeTemplates[1].profile);
  assert.equal(body.deployment.node_plan[0].template_id, 'bundle-a');
});

test('换机的运行模板独立于协议模板，保留当前不会将新机标称内存视为当前 cgroup 限制', async (t) => {
  for (const choose of [true, false]) {
    const api = mock(),
      ui = boot(t, api);
    await ui.click('更多操作');
    await ui.click('更换服务器');
    assert.equal(ui.label('部署节点模板').value, 'keep');
    const active = ui.label('Xboard-Node 运行模板');
    assert.match(active.selectedOptions[0].textContent, /沿用当前 · 自定义 Xray/);
    assert.doesNotMatch(ui.visible().textContent, /容器实测内存上限/);
    ui.set('承载来源', 'narwhal');
    await selectMachine(ui, '备用母机');
    await ui.click('选择套餐 流量不限实例');
    assert.match(ui.visible().textContent, /建议运行档 128 MiB · 轻量/);
    if (choose) await ui.click('使用建议档 · 128 MiB · 轻量');
    else {
      ui.set('承载来源', 'manual');
      assert.doesNotMatch(ui.visible().textContent, /套餐标称内存/);
      await ssh(ui);
    }
    await ui.click(choose ? '购买套餐并换机' : '确认换机');
    const { body } = await waitFor(() => posts(api, 'locations/loc-a/switch')[0]);
    assert.deepEqual(
      body.runtime_template,
      choose ? { id: 'light128', revision: 'light128-rev' } : undefined,
    );
    assert.equal(body.node_plan_mode, undefined);
    assert.equal(body.node_plan, undefined);
  }
});

test('自有 SSH 与云位置单独更换运行模板，按版本重读并重新确认，不提交节点或云订单', async (t) => {
  for (const source of ['manual', 'narwhal']) {
    let stale = true;
    const updated = runtimeTemplates.map((p) =>
      p.id === 'light128' ? { ...p, revision: 'changed' } : p,
    );
    const api = mock(({ action, method }) => {
      if (action === 'locations/loc-a' && method === 'GET')
        return response({
          location: {
            ...location,
            profile: runtimeTemplates.at(-1).profile,
            runtime_template: runtimeTemplates.at(-1),
          },
          carriers: [{ ...carrier, source }],
          load_assessment: loadAssessment,
        });
      if (action === 'state' && !stale) return response({ templates: updated });
      if (action === 'locations/loc-a/runtime-profile' && stale) {
        stale = false;
        return response({ code: 'RUNTIME_TEMPLATE_CHANGED', error: '运行模板已更新' }, 409);
      }
    });
    const ui = boot(t, api);
    await waitFor(() => ui.button('更多操作'));
    assert.equal(ui.button('更换运行模板'), undefined);
    assert.equal(ui.doc.querySelector('.sm-load-summary'), null);
    await ui.click('更多操作');
    await waitFor(() => ui.button('更换运行模板'));
    assert.match(
      ui.doc.querySelector('.sm-load-summary').textContent,
      /压力 80\/100.*分数是高负载时段占比。.*CPU 高负载时段 75%.*内存 高负载时段 70%/,
    );
    await ui.click('更换运行模板');
    assert.match(ui.visible().textContent, /容器实测内存上限 128 MiB/);
    assert.match(ui.visible().textContent, /只更新「样例主机」上的 Xboard-Node.*可能短暂重启/);
    assert.equal(ui.button('确认应用到当前承载机').disabled, true);
    await ui.click('使用建议档 · 128 MiB · 轻量');
    assert.equal(posts(api, 'locations/loc-a/runtime-profile').length, 0);
    await ui.click('确认应用到当前承载机');
    await waitFor(
      () =>
        ui.label('Xboard-Node 运行模板').options.length === updated.length + 1 &&
        ui.label('Xboard-Node 运行模板').value === '' &&
        ui.button('确认应用到当前承载机').disabled,
    );
    await ui.click('使用建议档 · 128 MiB · 轻量');
    await ui.click('确认应用到当前承载机');
    const sent = await waitFor(
      () =>
        posts(api, 'locations/loc-a/runtime-profile').length === 2 &&
        posts(api, 'locations/loc-a/runtime-profile'),
    );
    assert.deepEqual(
      sent.map((c) => c.body.runtime_template),
      [
        { id: 'light128', revision: 'light128-rev' },
        { id: 'light128', revision: 'changed' },
      ],
    );
    assert.deepEqual(Object.keys(sent[1].body).sort(), [
      'request_id',
      'revision',
      'runtime_template',
    ]);
    assert.equal(sent[1].body.revision, 4);
    assert.notEqual(sent[0].body.request_id, sent[1].body.request_id);
    assert.ok(
      api.calls
        .filter((c) => c.method === 'POST')
        .every((c) => c.action === 'locations/loc-a/runtime-profile'),
    );
  }
});

test('负载区分采样不足、部分观测、过期和离线，旧上限不生成当前模板建议', async (t) => {
  for (const [status, title] of [
    ['collecting', '采样中'],
    ['partial', '部分数据'],
    ['stale', '采样已过期'],
    ['offline', '承载机离线'],
    ['unavailable', '暂无数据'],
  ]) {
    const api = mock(({ action }) =>
      action === 'locations/loc-a'
        ? response({
            location: { ...location, profile: runtimeTemplates[0].profile },
            carriers: [carrier],
            load_assessment: {
              ...loadAssessment,
              status,
              score: null,
              reason: '合成原因',
              metrics: {
                memory: { latest_pct: 42, sufficient: false },
                cpu: { sufficient: false },
              },
            },
          })
        : null,
    );
    const ui = boot(t, api);
    await ui.click('更多操作');
    const summary = await waitFor(() => ui.doc.querySelector('.sm-load-summary'));
    assert.match(summary.textContent, new RegExp(title));
    assert.doesNotMatch(summary.textContent, /压力 [0-9]|高负载时段/);
    if (status === 'partial' || status === 'collecting')
      assert.match(summary.textContent, /最近内存工作集 42%/);
    if (status === 'offline' || status === 'stale') assert.match(summary.textContent, /最近采样/);
    await ui.click('更换运行模板');
    if (!['collecting', 'partial'].includes(status))
      assert.doesNotMatch(ui.visible().textContent, /容器实测内存上限|使用建议档/);
  }
});

test('容器 CPU 等待参与已评分的摘要；宿主来源不显示压力或内存上限', async (t) => {
  for (const source of ['cgroup_v2', 'native']) {
    const a = {
      ...loadAssessment,
      source,
      metrics: {
        cpu_wait: { sufficient: true, threshold_pct: 20, high_pct: 83 },
        memory: { sufficient: true, threshold_pct: 80, high_pct: 0 },
      },
    };
    const ui = boot(
      t,
      mock(({ action }) =>
        action === 'locations/loc-a'
          ? response({
              location: { ...location, profile: runtimeTemplates[3].profile },
              carriers: [carrier],
              load_assessment: a,
            })
          : null,
      ),
    );
    await ui.click('更多操作');
    const summary = await waitFor(() => ui.doc.querySelector('.sm-load-summary'));
    if (source === 'cgroup_v2')
      assert.match(summary.textContent, /压力 80\/100.*CPU 等待 高负载时段 83%（阈值 20%）/);
    else {
      assert.doesNotMatch(summary.textContent, /压力 80|长期偏重/);
      await ui.click('更换运行模板');
      assert.doesNotMatch(ui.visible().textContent, /容器实测内存上限|使用建议档/);
    }
  }
});

test('排序窗口使用完整位置清单，保存调整后的顺序', async (t) => {
  const items = [
    { id: 'two', name: '香港' },
    { id: 'one', name: '新加坡' },
  ];
  const api = mock(({ action, method }) => {
    if (action === 'locations')
      return response({ items: [location], total: 1, page: 1, stats: { locations: 2 } });
    if (action === 'location-order')
      return response(method === 'GET' ? { items, revision: 'v1' } : { saved: true });
  });
  const ui = boot(t, api);
  await ui.click('调整位置顺序');
  await ui.click('上移新加坡');
  assert.ok(ui.button('上移新加坡').disabled);
  assert.equal(ui.doc.querySelector('dialog li').draggable, true);
  await ui.click('保存顺序');
  await waitFor(() => !ui.doc.querySelector('dialog'));
  assert.deepEqual(api.calls.find((c) => c.method === 'PUT').body, {
    ids: ['one', 'two'],
    revision: 'v1',
  });
});
