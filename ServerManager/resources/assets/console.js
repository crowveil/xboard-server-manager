'use strict';
(() => {
  const K = window.Kit;
  const { el, field, fmt, stat, table, pageHead } = K;
  const base =
    new URL('../../..', location.href).pathname.replace(/\/$/, '') +
    '/api/v1/server-manager/admin/';
  const main = document.getElementById('sm-page');
  const notice = document.getElementById('sm-notice');
  const nav = el('nav', { class: 'kit-nav', 'aria-label': '管理页面', hidden: true });
  const header = K.header({ title: '服务器管理', version: '…', nav });
  document.getElementById('sm-header').append(header);
  const stack = (...c) => el('div', { class: 'stack sm-stack' }, c);
  const grid = (...c) => el('div', { class: 'sm-grid' }, c);
  const actions = (...c) => el('div', { class: 'actions' }, c);
  const hint = (text) => el('p', { class: 'subtle' }, text);
  const code = (text) => el('code', {}, text || '—');
  const btn = (text, click, cls = '', attrs = {}) =>
    el('button', { type: 'button', class: cls, onclick: click, ...attrs }, text);
  const card = (title, body, controls) =>
    el(
      'section',
      { class: 'card stack sm-stack' },
      el('div', { class: 'heading' }, el('h3', {}, title), controls),
      body,
    );
  const col = (label, render, num) => ({ label, render, num });
  const input = (value = '', attrs = {}) =>
    el('input', { value, autocomplete: 'off', spellcheck: 'false', ...attrs });
  const secret = () => input('', { type: 'password', autocomplete: 'new-password' });
  const area = (value = '') => el('textarea', { value, autocomplete: 'off', spellcheck: 'false' });
  const select = (options, value) => {
    const node = el(
      'select',
      {},
      options.map(([id, text]) => el('option', { value: id }, text)),
    );
    if (value != null) node.value = String(value);
    return node;
  };
  const check = (checked = false) => el('input', { type: 'checkbox', checked });
  const show = (value) => value ?? '—';
  const id = encodeURIComponent;
  function reqId() {
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    return Array.from(
      b,
      (n, i) => `${[4, 6, 8, 10].includes(i) ? '-' : ''}${n.toString(16).padStart(2, '0')}`,
    ).join('');
  }
  const endpoint = (host, port) =>
    !host
      ? '—'
      : !port
        ? host
        : `${host.includes(':') && !host.startsWith('[') ? `[${host}]` : host}:${port}`;
  const api = (path, body, method) => K.api(base, path, body, { method });
  const get = (path, params = {}) => {
    const query = new URLSearchParams(
      Object.entries(params).filter(([, value]) => value != null && value !== ''),
    );
    return api(path + (query.toString() ? `?${query}` : ''));
  };
  const messages = {
    NOT_SIGNED_IN: '请先在同一域名登录 XBoard 管理后台。',
    FORBIDDEN: '当前账号没有访问权限，或插件未启用。',
    NETWORK_ERROR: '网络请求未完成，请检查连接。',
    STALE_REVISION: '数据已更新，请重新读取后再修改。',
    LOCATION_BUSY: '该位置已有进行中的任务。',
    PLAN_CHANGED: '套餐报价已变化，请重新查询并确认新报价。',
    PURCHASE_UNCERTAIN: '订单待对账。不会再次下单，请先检查供应商订单。',
    REFUND_UNCERTAIN: '退款待对账。请先检查供应商账单。',
  };
  const errCode = (error) => error?.body?.code || error?.code;
  const explain = (error) =>
    messages[errCode(error)] ||
    (error?.status === 401
      ? messages.NOT_SIGNED_IN
      : error?.body?.error || error?.body?.message || error?.message || '请求失败');
  function announce(text, bad = false) {
    K.clear(notice, K.banner(bad ? 'bad' : 'info', text));
    notice.hidden = false;
  }
  const states = {
    online: ['ok', '在线'],
    offline: ['bad', '离线'],
    pending: ['warn', '待检查'],
    degraded: ['warn', '异常'],
    conflict: ['bad', '冲突'],
    managed: ['ok', '管理中'],
    paused: ['warn', '已暂停'],
    active: ['ok', '当前'],
    retained: ['', '已保留'],
    candidate: ['warn', '候选'],
    archived: ['', '已归档'],
    queued: ['', '排队中'],
    running: ['ok', '执行中'],
    waiting: ['warn', '等待中'],
    needs_review: ['warn', '待对账 / 人工复核'],
    succeeded: ['ok', '已完成'],
    failed: ['bad', '失败'],
    panel_updated: ['ok', '面板已更新'],
    rolled_back: ['warn', '已回滚'],
    skipped: ['', '已跳过'],
    ok: ['ok', '正常'],
    passed: ['ok', '已验证'],
    unverified: ['warn', '未验证'],
  };
  const badge = (value) => K.status(...(states[value] || ['', value || '未知']));
  const sourceName = (value) => ({ manual: '自有 SSH', narwhal: '独角鲸' })[value] || '来源未知';
  const kindName = (value) =>
    ({
      create: '部署节点',
      switch: '切换承载',
      deploy: '部署节点模板',
      runtime_profile: '更换运行模板',
      entry: '变更入口',
      trust: '更新指纹',
      cleanup: '清理承载',
      refund: '退款',
      upgrade: '升级',
      upgrade_all: '批量升级',
    })[value] || value;
  const view = (title, description, render) => ({
    title,
    render(root) {
      const scope = stack();
      root.append(scope);
      let generation = 0;
      const next = async () => {
        if (!scope.isConnected) return;
        const current = ++generation;
        const body = stack();
        K.clear(scope, pageHead(title, description), hint('正在加载…'));
        try {
          await render(body, title, description, next);
          if (scope.isConnected && generation === current) {
            K.clear(scope, body);
            body.dispatchEvent(new Event('sm:mounted'));
          }
        } catch (error) {
          if (scope.isConnected && generation === current)
            K.clear(
              scope,
              pageHead(title, description),
              K.banner('bad', explain(error)),
              actions(btn('重试读取', next)),
            );
        }
      };
      void next();
    },
  });
  const latest = (target, load, render) => {
    let version = 0;
    return async (...args) => {
      if (!target.isConnected) return;
      const current = ++version;
      target.setAttribute('aria-busy', 'true');
      try {
        const result = await load(...args);
        if (current === version && target.isConnected) render(result, ...args);
      } catch (error) {
        if (current === version && target.isConnected) announce(explain(error), true);
      } finally {
        if (current === version) target.removeAttribute('aria-busy');
      }
    };
  };
  const pagination = (data, change) => {
    const p = Number(data.page || 1),
      total = Number(data.total || 0);
    return actions(
      btn('上一页', () => change(p - 1), 'small', { disabled: p <= 1 }),
      hint(`第 ${p} 页 · ${total} 项`),
      btn('下一页', () => change(p + 1), 'small', { disabled: p * (data.per_page || 20) >= total }),
    );
  };
  let dialogId = 0;
  function modal(title, content, controls) {
    const focus = document.activeElement;
    const node = K.modal({
      title,
      content,
      actions: controls,
      wide: true,
      onClose: () => {
        // Native dialogs restore focus before dispatching close. Respect subsequent navigation.
        const active = document.activeElement;
        if (focus?.isConnected && (active === document.body || node.dialog.contains(active)))
          focus.focus();
      },
    });
    const h = node.dialog.querySelector('h2');
    h.id = `sm-dialog-${++dialogId}`;
    node.dialog.setAttribute('aria-labelledby', h.id);
    return node;
  }
  function formDialog(title, content, submit, label = '保存', canSubmit = () => true) {
    const feedback = el('div', { class: 'sm-note', role: 'alert' });
    const draft = el('fieldset', { class: 'stack sm-stack' }, content);
    const controls = el('fieldset', { class: 'stack sm-stack' }, draft);
    const submitLabel = () => (typeof label === 'function' ? label() : label);
    const save = el(
      'button',
      { type: 'submit', class: 'primary', disabled: !canSubmit() },
      submitLabel(),
    );
    if (typeof label === 'function')
      draft.addEventListener('change', () => {
        if (draft.disabled || controls.disabled) return;
        save.textContent = submitLabel();
        save.disabled = !canSubmit();
      });
    const form = el('form', { class: 'stack sm-stack' }, controls, feedback, actions(save));
    const { dialog, close } = modal(title, form);
    let busy = false;
    dialog.addEventListener('cancel', (event) => {
      if (busy) event.preventDefault();
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (busy) return;
      busy = true;
      save.disabled = controls.disabled = true;
      const exit = dialog.querySelector('button[aria-label="关闭"]');
      exit.disabled = true;
      K.clear(feedback);
      try {
        if ((await submit({ draft, save, label: submitLabel() })) !== false) close();
      } catch (error) {
        K.clear(feedback, K.banner('bad', explain(error)));
      } finally {
        busy = controls.disabled = exit.disabled = false;
        save.disabled = !draft.disabled && !canSubmit();
      }
    });
    return { dialog, close };
  }
  const confirmed = (title, message, label, submit) =>
    formDialog(title, K.banner('warn', message), submit, label);
  function accepted(data) {
    if (!data.operation) throw new Error('服务器未返回任务，请检查任务列表。');
    announce(
      `任务 ${data.operation.id} 已记录 · ${states[data.operation.state]?.[1] || '请查看任务'}。请在「设置与诊断」查看进度。`,
    );
  }
  function operation(path, read, after, onReject) {
    let pending;
    return async ({ save, draft, label }) => {
      pending ||= { request_id: reqId(), ...(await read()) };
      let data;
      try {
        data = await api(path, pending);
        if (!data?.operation?.id) throw new Error('任务响应不完整');
      } catch (error) {
        if (
          error.code !== 'NOT_SIGNED_IN' &&
          (![400, 401, 403, 404, 409, 422].includes(error.status) || !error.body?.code)
        ) {
          draft.disabled = true;
          save.textContent = '用原请求编号重试';
          throw new Error('未能确认任务是否已接收。可用相同请求编号重试，也可先到任务列表检查。');
        }
        pending = undefined;
        draft.disabled = false;
        save.textContent = label;
        onReject?.(error);
        throw error;
      }
      accepted(data);
      after?.();
    };
  }
  const queue = (title, message, label, path, read, after) =>
    confirmed(title, message, label, operation(path, read, after));
  const load = async (button, work) => {
    button.disabled = true;
    try {
      await work();
    } catch (error) {
      if (button.isConnected) announce(explain(error), true);
    } finally {
      button.disabled = false;
    }
  };
  function probePanel(machineId) {
    const summary = el('summary', {}, '探针测速');
    const body = stack();
    const panel = el('details', { class: 'sm-catalog-disclosure' }, summary, body);
    let loaded = false,
      loading = false;
    async function loadProbes() {
      if (loading || loaded || !panel.open) return;
      loading = true;
      K.clear(body, hint('正在读取探针…'));
      try {
        const data = await get('providers/narwhal/speedtest/nodes');
        if (!panel.isConnected) return;
        const probes = data.nodes || [];
        const controls = probes.map((probe) => {
          const control = check();
          const name =
            probe.label ||
            [probe.country, probe.group].filter(Boolean).join(' · ') ||
            String(probe.id);
          return { id: probe.id, control, field: field(name, control) };
        });
        const result = el('div', { role: 'status' });
        const run = btn(
          '开始测速',
          async () => {
            const nodes = controls.filter((p) => p.control.checked).map((p) => p.id);
            if (!nodes.length) return;
            run.disabled = true;
            choices.disabled = true;
            K.clear(result, hint('正在测量探针到母机的延迟与丢包…'));
            try {
              const d = await api(`providers/narwhal/machines/${id(machineId)}/test-speed`, {
                nodes,
              });
              if (!panel.isConnected) return;
              K.clear(
                result,
                el('h5', {}, '探针到母机'),
                (d.results || []).length
                  ? el(
                      'ul',
                      {},
                      d.results.map((r) =>
                        el(
                          'li',
                          {},
                          [r.probe_country, r.probe_city, r.probe_network]
                            .filter(Boolean)
                            .join(' · ') || '探针',
                          ' · ',
                          r.success ? `${r.avg_rtt} ms` : '测量失败',
                          r.packet_loss != null ? ' · 丢包 ' + r.packet_loss + '%' : '',
                        ),
                      ),
                    )
                  : hint('平台未返回测量结果。'),
              );
            } catch (error) {
              if (panel.isConnected) K.clear(result, K.banner('bad', explain(error)));
            } finally {
              choices.disabled = false;
              run.disabled = !controls.some((p) => p.control.checked);
            }
          },
          'small',
          { disabled: true },
        );
        const choices = el(
          'fieldset',
          {
            class: 'sm-probes',
            onchange: () => {
              const count = controls.filter((p) => p.control.checked).length;
              run.disabled = count === 0 || count > 10;
              controls.forEach(({ control }) => {
                control.disabled = count >= 10 && !control.checked;
              });
              K.clear(result);
            },
          },
          el('legend', {}, '选择测速探针（最多 10 个）'),
          controls.map((p) => p.field),
        );
        K.clear(
          body,
          controls.length ? [choices, actions(run), result] : hint('当前没有可用探针。'),
        );
        loaded = true;
      } catch (error) {
        if (panel.isConnected)
          K.clear(
            body,
            K.banner('bad', explain(error)),
            actions(btn('重新读取探针', loadProbes, 'small')),
          );
      } finally {
        loading = false;
      }
    }
    panel.addEventListener('toggle', loadProbes);
    return panel;
  }

  function cloudCatalog() {
    const regionSearch = input('', { type: 'search' }),
      machineSearch = input('', { type: 'search' });
    const regions = stack(),
      machines = stack(),
      details = stack();
    const heading = (label) => el('h4', { tabindex: '-1' }, label);
    const regionTitle = heading('国家/地区'),
      machineTitle = heading('母机'),
      planTitle = heading('套餐');
    const regionPane = el(
      'section',
      { class: 'sm-catalog-regions' },
      regionTitle,
      field('筛选地区', regionSearch),
      regions,
    );
    const machinePane = el(
      'section',
      { class: 'sm-catalog-machines' },
      machineTitle,
      field('筛选母机', machineSearch),
      machines,
    );
    const planPane = el('section', { class: 'sm-catalog-plans' }, planTitle, details);
    const columns = el('div', { class: 'sm-catalog-columns' }, regionPane, machinePane, planPane);
    const status = el('div', { role: 'status' }),
      quote = el('p', { class: 'sm-quote', 'aria-live': 'polite' });
    const coupon = input('', { maxlength: 128 }),
      applyCoupon = btn('核对优惠报价', checkCoupon, 'small'),
      couponStatus = el('div', { role: 'status', class: 'sm-note' });
    const couponFields = el(
      'div',
      { class: 'sm-coupon', hidden: true },
      field('优惠码（可选）', coupon),
      applyCoupon,
      couponStatus,
    );
    const back = btn(
      '返回地区',
      () => {
        if (selectedMachine) chooseMachine(null);
        else chooseRegion(null);
      },
      'small sm-catalog-back',
    );
    const refresh = btn('重新查询套餐', reload, 'small');
    const catalog = el(
      'div',
      { class: 'sm-catalog' },
      actions(back, refresh),
      status,
      columns,
      quote,
      couponFields,
    );
    const directory = new Map();
    let region = null,
      selectedMachine = null,
      selectedPlan = null,
      couponQuote = null,
      couponRequest = 0,
      page = 0,
      generation = 0;
    const pageSize = 16;
    const contains = (value, query) =>
      value.toLocaleLowerCase().includes(query.trim().toLocaleLowerCase());
    const available = (p) => !p.sold_out;
    const couponReady = () =>
      !coupon.value.trim() || couponQuote?.coupon_code === coupon.value.trim();
    const countries =
      typeof Intl.DisplayNames === 'function'
        ? new Intl.DisplayNames(['zh-CN'], { type: 'region', fallback: 'none' })
        : null;
    function regionLabel(name) {
      if (!/^[a-z]{2}$/i.test(name)) return name;
      const code = name.toUpperCase();
      const translated = countries?.of(code);
      return translated && translated !== code ? translated + ' · ' + code : code;
    }
    function clearQuote() {
      selectedPlan = null;
      quote.textContent = '';
      invalidateCoupon();
    }
    function invalidateCoupon() {
      ++couponRequest;
      couponQuote = null;
      couponFields.hidden = !selectedPlan;
      applyCoupon.disabled = !selectedPlan || !coupon.value.trim();
      couponStatus.textContent = applyCoupon.disabled ? '' : '请先核对当前套餐的优惠报价。';
      catalog.dispatchEvent(new Event('change', { bubbles: true }));
    }
    coupon.addEventListener('input', invalidateCoupon);
    async function checkCoupon() {
      const code = coupon.value.trim();
      if (!selectedPlan || !code || applyCoupon.disabled) return;
      const version = ++couponRequest;
      const plan = selectedPlan;
      couponQuote = null;
      applyCoupon.disabled = true;
      couponStatus.textContent = '正在核对优惠报价…';
      catalog.dispatchEvent(new Event('change', { bubbles: true }));
      try {
        const { quote } = await api(`providers/narwhal/plans/${id(plan.id)}/quote`, {
          coupon_code: code,
        });
        if (version !== couponRequest || !catalog.isConnected) return;
        if (
          quote?.coupon_code !== code ||
          quote.currency !== plan.currency ||
          !/^\d+(?:\.\d+)?$/.test(quote.price) ||
          !/^\d+(?:\.\d+)?$/.test(quote.original_price) ||
          typeof quote.allow_full_refund !== 'boolean'
        )
          throw new Error('优惠报价不完整，请重新核对。');
        couponQuote = quote;
        couponStatus.textContent = `原价 ${quote.original_price} ${quote.currency} · 优惠后应付 ${quote.price} ${quote.currency}`;
      } catch (error) {
        if (version === couponRequest && catalog.isConnected)
          K.clear(couponStatus, K.banner('bad', explain(error)));
      } finally {
        if (version === couponRequest && catalog.isConnected) {
          applyCoupon.disabled = false;
          catalog.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }
    }
    function layout() {
      catalog.dataset.step = selectedMachine ? 'plan' : region ? 'machine' : 'region';
      back.hidden = !region;
      back.textContent = selectedMachine ? '返回母机' : '返回地区';
      machinePane.hidden = !region;
      planPane.hidden = !selectedMachine;
    }
    function choice(label, accessible, selected, onClick, info, disabled = false) {
      return btn(
        [el('strong', {}, label), info ? el('span', {}, info) : null],
        onClick,
        'sm-catalog-choice',
        {
          'aria-label': accessible,
          'aria-pressed': String(selected),
          disabled,
        },
      );
    }
    function renderRegions() {
      const matches = [...directory.entries()].filter(([name]) =>
        contains(regionLabel(name), regionSearch.value),
      );
      matches.sort((a, b) => b[1].size - a[1].size || a[0].localeCompare(b[0], 'zh'));
      K.clear(
        regions,
        matches.length
          ? matches.map(([name, entries]) =>
              choice(
                regionLabel(name),
                '选择地区 ' + name,
                region === name,
                () => chooseRegion(name),
                `${entries.size} 台母机`,
              ),
            )
          : hint('没有匹配的地区。'),
      );
    }
    function chooseRegion(name) {
      region = name;
      selectedMachine = null;
      clearQuote();
      page = 0;
      machineSearch.value = '';
      K.clear(details);
      renderRegions();
      renderMachines();
      layout();
      (region ? machineTitle : regionTitle).focus();
    }
    function renderMachines() {
      const matches = [...(directory.get(region)?.values() || [])].filter(({ record: m }) =>
        contains([m.machine_name, m.owner_name].filter(Boolean).join(' '), machineSearch.value),
      );
      const visible = matches.slice(page * pageSize, (page + 1) * pageSize);
      K.clear(
        machines,
        visible.length
          ? visible.map((m) => {
              const name = m.record.machine_name || '未命名母机';
              return choice(
                name,
                '选择母机 ' + name,
                selectedMachine === m,
                () => chooseMachine(m),
                [
                  m.record.owner_name,
                  m.plans.some(available) ? `${m.plans.length} 款套餐` : '已售罄',
                ]
                  .filter(Boolean)
                  .join(' · '),
              );
            })
          : hint('没有匹配的母机。'),
        matches.length > pageSize
          ? pagination({ page: page + 1, total: matches.length, per_page: pageSize }, (next) => {
              page = next - 1;
              renderMachines();
              machineTitle.focus();
            })
          : null,
      );
    }
    function chooseMachine(machine) {
      selectedMachine = machine;
      clearQuote();
      renderMachines();
      renderDetails();
      layout();
      (machine ? planTitle : machineTitle).focus();
    }
    function catalogDate(value) {
      if (!value) return null;
      if (typeof value === 'number' || /^\d+$/.test(value)) {
        const n = Number(value);
        return fmt.date(n >= 1e12 ? n / 1000 : n);
      }
      return String(value).slice(0, 10);
    }
    function machineDescription(text) {
      if (!text) return null;
      const copy = el('p', { class: 'sm-catalog-copy' }, text);
      if (text.length <= 120 && text.split(/\r?\n/).length <= 3) return copy;
      const preview = text.trim().replace(/\s+/g, ' ');
      return el(
        'details',
        { class: 'sm-catalog-disclosure sm-long-description' },
        el(
          'summary',
          {},
          el(
            'span',
            { class: 'sm-description-preview' },
            preview.length <= 100 ? preview : preview.slice(0, 100) + '…',
          ),
          el('span', { class: 'sm-expand-label' }, '展开全文'),
          el('span', { class: 'sm-collapse-label' }, '收起说明'),
        ),
        copy,
      );
    }
    function renderDetails() {
      K.clear(details);
      if (!selectedMachine) return;
      const { record: m, plans } = selectedMachine;
      const dates = [
        '近 30 日在线率 ' + (m.machine_sla == null ? '未知' : m.machine_sla + '%'),
        '上架 ' + (catalogDate(m.machine_created_at) || '未知'),
        '到期 ' +
          (m.machine_expires_at === 0 ? '永不过期' : catalogDate(m.machine_expires_at) || '未知'),
      ].filter(Boolean);
      const tags = Array.isArray(m.machine_tags)
        ? m.machine_tags.filter((t) => typeof t === 'string' && t.trim())
        : [];
      details.append(
        el(
          'div',
          { class: 'sm-machine-info' },
          el('strong', {}, m.machine_name || '未命名母机'),
          hint([regionLabel(region), m.owner_name || '商家未提供'].join(' · ')),
          machineDescription(m.machine_description),
          dates.length ? hint(dates.join(' · ')) : null,
          tags.length
            ? el(
                'p',
                { class: 'sm-machine-tags' },
                tags.map((tag) => el('span', {}, tag)),
              )
            : null,
        ),
      );
      if (m.machine_id) details.append(probePanel(m.machine_id));
      for (const p of plans) {
        const title = p.name || '未命名套餐';
        const price = `${p.price} ${p.currency}/月`;
        const stock = !available(p)
          ? '已售罄'
          : p.remaining == null
            ? '库存未知'
            : p.remaining === 0
              ? '库存不限'
              : `库存 ${p.remaining}`;
        const specs = [
          `CPU ${show(p.cpu)} 核`,
          `内存 ${show(p.ram_mb)} MB`,
          `硬盘 ${show(p.disk_gb)} GB`,
          p.bandwidth_mbps === 0 ? '带宽不限' : `带宽 ${show(p.bandwidth_mbps)} Mbps`,
          `月流量 ${p.traffic_bytes === 0 ? '不限' : fmt.bytes(p.traffic_bytes)}`,
          stock,
          p.allow_full_refund ? '支持早期全额退款' : '不支持早期全额退款',
        ];
        const pick = choice(
          title,
          '选择套餐 ' + title,
          false,
          () => {
            selectedPlan = p;
            details
              .querySelectorAll('.sm-plan-card .sm-catalog-choice')
              .forEach((b) => b.setAttribute('aria-pressed', String(b === pick)));
            quote.textContent = `已选 ${regionLabel(region)} / ${m.machine_name || '未命名母机'} / ${title} · ${price}`;
            invalidateCoupon();
          },
          price,
          !available(p),
        );
        const info =
          p.description || p.limit_per_user != null
            ? el(
                'details',
                { class: 'sm-catalog-disclosure' },
                el('summary', {}, '套餐说明与限购'),
                p.description ? el('p', { class: 'sm-catalog-copy' }, p.description) : null,
                p.limit_per_user != null
                  ? hint(p.limit_per_user ? '每个账号限购 1 台' : '不限购')
                  : null,
              )
            : null;
        details.append(
          el('article', { class: 'sm-plan-card' }, pick, hint(specs.join(' · ')), info),
        );
      }
    }
    catalog.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && event.target.tagName === 'INPUT') event.preventDefault();
    });
    regionSearch.addEventListener('input', () => {
      if (region && !contains(regionLabel(region), regionSearch.value)) chooseRegion(null);
      else renderRegions();
      regionSearch.focus();
    });
    machineSearch.addEventListener('input', () => {
      page = 0;
      if (selectedMachine) chooseMachine(null);
      else renderMachines();
      machineSearch.focus();
    });
    function reset(keepCoupon = false) {
      ++generation;
      directory.clear();
      region = selectedMachine = null;
      page = 0;
      regionSearch.value = machineSearch.value = '';
      if (!keepCoupon) coupon.value = '';
      clearQuote();
      K.clear(regions);
      K.clear(machines);
      K.clear(details);
      K.clear(status);
      columns.hidden = true;
      refresh.disabled = false;
      layout();
    }
    async function reload() {
      reset(true);
      const version = generation;
      refresh.disabled = true;
      K.clear(status, hint('正在读取独角鲸套餐目录…'));
      try {
        const d = await get('providers/narwhal/plans');
        if (version !== generation || !catalog.isConnected) return;
        for (const p of d.plans || []) {
          const name = p.region?.trim() || '地区未标注';
          if (!directory.has(name)) directory.set(name, new Map());
          const map = directory.get(name);
          const key = p.machine_id ? 'machine:' + p.machine_id : 'plan:' + p.id;
          if (!map.has(key)) map.set(key, { record: p, plans: [] });
          map.get(key).plans.push(p);
        }
        columns.hidden = !directory.size;
        K.clear(status, directory.size ? null : hint('当前没有兼容套餐。'));
        renderRegions();
      } catch (error) {
        if (version === generation && catalog.isConnected)
          K.clear(status, K.banner('bad', explain(error)));
      } finally {
        if (version === generation) refresh.disabled = false;
      }
    }
    reset();
    return {
      node: catalog,
      reset,
      reload,
      invalidateCoupon,
      ready: () => !!selectedPlan && !refresh.disabled && couponReady(),
      planMemory: () => selectedPlan?.ram_mb,
      read() {
        if (
          refresh.disabled ||
          !selectedPlan ||
          !available(selectedPlan) ||
          !selectedMachine?.plans.includes(selectedPlan)
        )
          throw new Error('请选择地区、母机和可用套餐，然后确认报价。');
        if (!couponReady()) throw new Error('请先核对当前套餐的优惠报价。');
        return {
          source: 'narwhal',
          plan_id: String(selectedPlan.id),
          quote: coupon.value.trim()
            ? couponQuote
            : {
                price: String(selectedPlan.price),
                currency: selectedPlan.currency,
                allow_full_refund: selectedPlan.allow_full_refund,
              },
          confirm_purchase: true,
        };
      },
    };
  }
  function carrierForm(nodes, manualOnly = false) {
    const kind = select([
      ['manual', '自有 SSH'],
      ...(manualOnly ? [] : [['narwhal', '独角鲸（Narwhal Cloud）套餐']]),
    ]);
    const body = stack(),
      local = stack(),
      cloud = stack();
    const host = input('', { required: true }),
      port = input('22', { type: 'number', min: 1, max: 65535, required: true });
    const username = input('root', { required: true });
    const auth = select([
      ['password', '密码'],
      ['private_key', 'SSH 私钥'],
    ]);
    const password = secret(),
      key = area(),
      passphrase = secret(),
      method = stack();
    const resetAuth = () => {
      password.value = key.value = passphrase.value = '';
    };
    const authFields = () => {
      resetAuth();
      K.clear(
        method,
        auth.value === 'password'
          ? field('SSH 密码', password)
          : grid(field('SSH 私钥', key), field('私钥口令（可选）', passphrase)),
      );
    };
    auth.addEventListener('change', authFields);
    authFields();
    const mode = select([
      ['ssh_egress', '自动跟随 SSH 出口'],
      ['pinned', '固定公网入口'],
    ]);
    if (manualOnly) mode.value = 'pinned';
    const pinned = input(),
      pinField = field('固定公网入口', pinned);
    const updateMode = () => {
      pinField.hidden = mode.value !== 'pinned';
      pinned.required = !pinField.hidden;
    };
    mode.addEventListener('change', updateMode);
    updateMode();
    const portFields = grid();
    let overrides = [];
    const updatePorts = (items = []) => {
      const previous = new Map(
        overrides.map(([key, control]) => [JSON.stringify(key), control.value]),
      );
      overrides = items.map(([key, name]) => [
        key,
        input(previous.get(JSON.stringify(key)) || '', { type: 'number', min: 1, max: 65535 }),
        name,
      ]);
      K.clear(
        portFields,
        overrides.map(([, control, name]) => field(`${name} · 公网端口（可选）`, control)),
      );
    };
    updatePorts(nodes?.map((node) => [{ node_id: node.id }, node.name]));
    local.append(
      grid(field('SSH 主机', host), field('SSH 端口', port), field('SSH 用户', username)),
      hint('提交部署或更换服务器时自动记录 SSH 指纹。巡检发现身份变化时不会发送密码。'),
      grid(
        field('节点公网入口方式', mode, '自动模式会在 Alpine 上按需安装 curl 和 CA 证书。'),
        pinField,
      ),
      field('认证方式', auth),
      method,
      portFields,
    );
    const catalog = cloudCatalog();
    cloud.append(catalog.node);
    kind.addEventListener('change', () => {
      resetAuth();
      K.clear(body, kind.value === 'manual' ? local : cloud);
      if (kind.value === 'narwhal') void catalog.reload();
      else catalog.reset();
    });
    body.append(local);
    return {
      node: stack(field('承载来源', kind), body),
      updatePorts,
      isCloud: () => kind.value === 'narwhal',
      planMemory: () => (kind.value === 'narwhal' ? catalog.planMemory() : null),
      canSubmit: () => kind.value !== 'narwhal' || catalog.ready(),
      reject(error) {
        if (kind.value !== 'narwhal') return;
        if (errCode(error) === 'PLAN_CHANGED') void catalog.reload();
        else if (errCode(error) === 'COUPON_INVALID') catalog.invalidateCoupon();
      },
      async read() {
        if (kind.value === 'narwhal') return catalog.read();
        const connection = {
          host: host.value.trim(),
          port: Number(port.value),
          username: username.value.trim(),
        };
        if (auth.value === 'password' && password.value) connection.password = password.value;
        else if (auth.value === 'private_key' && key.value.trim()) {
          connection.private_key = key.value;
          if (passphrase.value) connection.passphrase = passphrase.value;
        } else throw new Error('请填写所选的 SSH 认证材料。');
        const public_ports = overrides
          .filter(([, control]) => control.value)
          .map(([key, control]) => ({ ...key, port: Number(control.value) }));
        return {
          source: 'manual',
          connection,
          fingerprint: (await api('probe', { host: connection.host, port: connection.port }))
            .fingerprint,
          entry_mode: mode.value,
          ...(mode.value === 'pinned' ? { pinned_address: pinned.value.trim() } : {}),
          ...(public_ports.length ? { public_ports } : {}),
        };
      },
    };
  }
  function planForm(
    templates,
    { nodes = [], locationId, name, cloud = () => false, onSelection = () => {}, active = true },
  ) {
    const managed = nodes.filter((n) => n.template_id && n.entry_id);
    const external = nodes.filter((n) => !n.template_id || !n.entry_id);
    const key = (templateId, entryId) => JSON.stringify([templateId, entryId]);
    const bindings = new Map(managed.map((n) => [key(n.template_id, n.entry_id), n]));
    const groups = [],
      list = stack(),
      preview = el('div', { class: 'sm-node-preview', 'aria-live': 'polite' });
    const node = card(
      '部署节点模板',
      stack(templates.length ? list : hint('请先在「部署模板」创建节点组合。'), preview),
    );
    let ready = false,
      version = 0,
      timer;
    function changed() {
      node.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function selectEntries() {
      return groups
        .filter((g) => g.enabled.checked)
        .flatMap((g) => g.entries.filter((e) => e.use.checked));
    }
    function planData() {
      return groups
        .filter((g) => g.enabled.checked)
        .map((g) => ({
          template_id: g.t.id,
          revision: g.t.revision,
          entries: g.entries
            .filter((e) => e.use.checked)
            .map((e) => ({
              entry_id: e.entry.id,
              ...(!e.bound && e.server.value ? { server_port: Number(e.server.value) } : {}),
              ...(!e.bound && !cloud() && e.pub.value.trim() ? { port: e.pub.value.trim() } : {}),
            })),
        }))
        .filter((g) => g.entries.length);
    }
    function effects(selected, results = []) {
      const names = new Map(results.map((n) => [key(n.template_id, n.entry_id), n.name]));
      const selectedKeys = new Set(selected.map((e) => e.key));
      const rows = selected.map((e) => ({
        name: names.get(e.key) || '等待名称预览',
        type: e.bound?.type || e.entry.type,
        action: selectedEffect(e.bound),
      }));
      for (const n of managed) {
        if (!selectedKeys.has(key(n.template_id, n.entry_id)))
          rows.push({
            name: n.name,
            type: n.type,
            action: !selected.length
              ? n.enabled
                ? '当前已启用'
                : '当前已停用'
              : n.enabled
                ? '将停用并隐藏'
                : '保持停用并隐藏',
          });
      }
      for (const n of external)
        rows.push({ name: n.name, type: n.type, action: '手工节点 · 保留当前状态' });
      return rows.length
        ? table(
            [
              col('最终节点名', (n) => n.name),
              col('协议类型', (n) => show(n.type)),
              col('生效后', (n) => n.action),
            ],
            rows,
          )
        : null;
    }
    function selectedEffect(bound) {
      if (!bound) return '新建并启用';
      if (!bound.template_suspended) return bound.enabled ? '保持启用' : '保持手动停用';
      if (bound.template_restore_enabled == null || bound.template_restore_show == null)
        return '恢复原启用与展示状态';
      return (
        (bound.template_restore_enabled ? '重新启用' : '保持停用') +
        ' · ' +
        (bound.template_restore_show ? '显示' : '隐藏')
      );
    }
    function update() {
      clearTimeout(timer);
      const seq = ++version;
      ready = false;
      changed();
      if (!active) {
        K.clear(preview);
        return;
      }
      const selected = selectEntries();
      onSelection(selected.map((e) => e.bound).filter(Boolean));
      const prefix = name?.().trim();
      const count = selected.length;
      if (!count || count > 30 || (name && !prefix)) {
        const message = !count
          ? '请选择组合和要部署的条目。'
          : count > 30
            ? '每次最多选择 30 个节点条目。'
            : '填写位置名称后可预览最终节点名。';
        K.clear(preview, hint(message), locationId ? effects(selected) : null);
        return;
      }
      const data = {
        ...(locationId ? { location_id: locationId } : {}),
        ...(prefix ? { name: prefix } : {}),
        node_plan: planData(),
      };
      K.clear(preview, hint('正在核对节点名称与变更…'), effects(selected));
      timer = setTimeout(async () => {
        if (!node.isConnected || seq !== version) return;
        try {
          const reply = await api('node-plans/preview', data);
          if (!node.isConnected || seq !== version) return;
          const lookup = new Map(
            (reply.entries || []).map((n) => [key(n.template_id, n.entry_id), n.name]),
          );
          if (!selected.every((e) => lookup.get(e.key)) || !Array.isArray(reply.conflicts))
            throw new Error('节点名称预览不完整，请重新读取。');
          ready = !reply.conflicts.length;
          K.clear(
            preview,
            effects(selected, reply.entries),
            reply.conflicts.length ? K.banner('warn', reply.conflicts.join('；')) : null,
          );
          changed();
        } catch (error) {
          if (node.isConnected && seq === version)
            K.clear(
              preview,
              K.banner('bad', explain(error)),
              actions(btn('重新读取节点预览', update, 'small')),
            );
        }
      }, 90);
    }
    for (const t of templates) {
      const current = managed.filter((n) => n.enabled && n.template_id === t.id);
      const enabled = check(current.length > 0);
      const entries = (t.entries || []).map((entry) => {
        const entryKey = key(t.id, entry.id),
          bound = bindings.get(entryKey);
        const use = check(current.length ? !!bound?.enabled : true);
        const server = input('', {
          type: 'number',
          min: 1,
          max: 65535,
          placeholder: entry.server_port || '',
        });
        const pub = input('', { placeholder: entry.port || '' });
        const publicField = field('公网端口（可选）', pub, null, 'sm-public-port');
        publicField.hidden = cloud();
        const options = el(
          'details',
          {},
          el('summary', {}, '调整端口'),
          grid(field('内部端口（可选）', server), publicField),
        );
        options.hidden = !!bound || !use.checked;
        use.addEventListener('change', () => {
          options.hidden = !!bound || !use.checked;
          update();
        });
        return { entry, key: entryKey, bound, use, server, pub, options };
      });
      const section = el(
        'fieldset',
        { class: 'stack sm-plan-entries', disabled: !enabled.checked, hidden: !enabled.checked },
        entries.map((e) =>
          el(
            'div',
            { class: 'sm-node-option' },
            field(e.entry.label || e.entry.name || e.entry.id, e.use),
            hint('协议类型 · ' + show(e.entry.type)),
            e.options,
          ),
        ),
      );
      enabled.addEventListener('change', () => {
        section.disabled = section.hidden = !enabled.checked;
        update();
      });
      list.append(field(t.name, enabled), section);
      groups.push({ t, enabled, entries });
    }
    update();
    return {
      node,
      update,
      ready: () => active && ready,
      setActive(value) {
        active = value;
        node.hidden = !active;
        update();
      },
      setCloud() {
        node.querySelectorAll('.sm-public-port').forEach((f) => {
          f.hidden = cloud();
        });
      },
      read() {
        if (!active || !ready) throw new Error('请在核对节点名称和启停变更后提交。');
        return planData();
      },
    };
  }
  const locationPath = (value) => `locations/${id(value)}`;
  const carrierPath = (value, action) => `carriers/${id(value)}/${action}`;
  const operationPath = (value) => `operations/${id(value)}`;
  function editLocation(location, refresh) {
    const name = input(location.name, { required: true });
    const desired = select(
      [
        ['managed', '管理中'],
        ['paused', '暂停巡检'],
      ],
      location.desired,
    );
    formDialog(
      '编辑节点位置',
      grid(field('位置名称', name), field('管理状态', desired)),
      async () => {
        await api(
          locationPath(location.id),
          { revision: location.revision, name: name.value.trim(), desired: desired.value },
          'PATCH',
        );
        announce('位置设置已保存。');
        refresh();
      },
    );
  }
  function runtimeFacts(profile) {
    if (!profile) return '暂无已保存的运行参数。';
    const mem = profile.gomemlimit?.replace(/(\d)MiB$/, '$1 MiB');
    return (
      [
        mem && `Go 软内存目标 ${mem}`,
        profile.kernel && `内核 ${profile.kernel === 'singbox' ? 'sing-box' : profile.kernel}`,
        profile.gogc != null && `GOGC ${profile.gogc}`,
        profile.gomaxprocs != null &&
          `并行度 ${Number(profile.gomaxprocs) === 0 ? '自动' : profile.gomaxprocs}`,
      ]
        .filter(Boolean)
        .join(' · ') || '暂无已保存的运行参数。'
    );
  }
  function runtimePicker(templates, location, allowKeep = false) {
    const keep = '__keep__';
    const current = location?.runtime_template;
    const currentName = current?.name || '已保存的运行参数';
    let choices = templates,
      memory = null;
    const selector = select([]);
    selector.setAttribute('aria-label', 'Xboard-Node 运行模板');
    const note = el('div', { class: 'sm-runtime-note', 'aria-live': 'polite' });
    const selected = () => choices.find((t) => String(t.id) === selector.value);
    function paint() {
      const t = selected();
      const p = selector.value === keep ? location?.profile : t?.profile;
      const effective = p || location?.profile;
      K.clear(note, p ? hint(runtimeFacts(p)) : null, t?.description ? hint(t.description) : null);
      if (!memory) return;
      const { mib, source, unit } = memory;
      const band =
        mib >= 512
          ? 'standard512'
          : mib >= 256
            ? 'balanced256'
            : mib >= 128
              ? 'light128'
              : mib >= 64
                ? 'low64'
                : null;
      const recommended = band && choices.find((v) => v.builtin && v.id === band);
      const subject = `${source} ${Number(mib.toFixed(1))} ${unit}`;
      note.append(hint(subject + (recommended ? ' · 建议运行档 ' + recommended.name : '')));
      if (effective && parseInt(effective.gomemlimit, 10) >= mib)
        note.append(
          K.banner(
            'warn',
            `当前 Go 软内存目标 ${effective.gomemlimit} 已达到或超过${subject}，需给系统和连接留出内存。`,
          ),
        );
      const active = t || (selector.value === keep ? current : null);
      if (
        recommended &&
        (active?.id !== recommended.id || active?.revision !== recommended.revision)
      ) {
        if (effective?.kernel && effective.kernel !== recommended.profile?.kernel)
          note.append(
            hint(`采用建议档将同时切换内核：${effective.kernel} → ${recommended.profile.kernel}。`),
          );
        note.append(
          actions(
            btn(
              '使用建议档 · ' + recommended.name,
              () => {
                selector.value = recommended.id;
                selector.dispatchEvent(new Event('change', { bubbles: true }));
              },
              'small',
            ),
          ),
        );
      }
    }
    function populate(initial) {
      K.clear(
        selector,
        !initial || (!allowKeep && (location || !choices.length))
          ? el('option', { value: '' }, '请选择要应用的运行模板')
          : null,
        allowKeep ? el('option', { value: keep }, '沿用当前 · ' + currentName) : null,
        choices.map((t) => el('option', { value: t.id }, t.name)),
      );
      if (!initial) selector.value = '';
      paint();
    }
    populate(true);
    selector.addEventListener('change', paint);
    const recovery = el('div', { hidden: true, role: 'alert' });
    const node = stack(field('Xboard-Node 运行模板', selector), note, recovery);
    async function invalidate() {
      recovery.hidden = true;
      choices = [];
      populate(false);
      selector.disabled = true;
      selector.dispatchEvent(new Event('change', { bubbles: true }));
      try {
        const d = await get('state');
        if (!node.isConnected) return;
        choices = d.templates || [];
        populate(false);
      } catch (error) {
        if (node.isConnected) {
          recovery.hidden = false;
          K.clear(
            recovery,
            K.banner('bad', explain(error)),
            actions(btn('重新读取运行模板', invalidate, 'small')),
          );
        }
      } finally {
        selector.disabled = false;
        selector.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }
    return {
      node,
      setMemory(value, source, unit = 'MiB') {
        const mib = Number(value);
        memory = Number.isFinite(mib) && mib > 0 ? { mib, source, unit } : null;
        paint();
      },
      ready: () => selector.value === keep || !!selected()?.revision,
      profile: () => (selector.value === keep ? location?.profile : selected()?.profile),
      changed: () =>
        !!selected()?.revision &&
        !(current?.id === selected().id && current?.revision === selected().revision),
      selection() {
        if (selector.value === keep) return {};
        const t = selected();
        if (!t?.revision) throw new Error('请选择有有效版本的运行模板。');
        return { runtime_template: { id: t.id, revision: t.revision } };
      },
      invalidate,
    };
  }
  function createLocation(config, refresh, existing) {
    const name = input(existing?.name || '', { required: true });
    const carrier = carrierForm(undefined, Boolean(existing));
    const plan = planForm(config.node_templates || [], {
      name: () => name.value,
      locationId: existing?.id,
      cloud: carrier.isCloud,
    });
    name.addEventListener('input', plan.update);
    carrier.node.addEventListener('change', plan.setCloud);
    const runtime = runtimePicker(
      config.templates || [],
      existing?.profile ? existing : null,
      !!existing?.profile,
    );
    carrier.node.addEventListener('change', () =>
      runtime.setMemory(carrier.planMemory(), '套餐标称内存', 'MB'),
    );
    formDialog(
      existing ? '修改配置并重新接入' : '部署节点',
      stack(
        field('位置名称', name, '例如 SG-01。它是一组节点的固定名称；更换服务器时不变。'),
        carrier.node,
        runtime.node,
        plan.node,
      ),
      operation(
        existing ? locationPath(existing.id) + '/reconnect' : 'locations',
        async () => {
          return {
            ...(existing ? { revision: existing.revision } : {}),
            ...runtime.selection(),
            name: name.value.trim(),
            carrier: await carrier.read(),
            deployment: { profile: runtime.profile(), node_plan: plan.read() },
          };
        },
        refresh,
        (error) => {
          carrier.reject(error);
          if (errCode(error) === 'RUNTIME_TEMPLATE_CHANGED') void runtime.invalidate();
        },
      ),
      () => (carrier.isCloud() ? '购买套餐并部署' : '提交部署任务'),
      () => carrier.canSubmit() && plan.ready() && runtime.ready(),
    );
  }
  function switchLocation(location, nodes, previous, config, refresh) {
    const currentPorts = nodes.filter((n) => !n.template_suspended || n.enabled || n.show);
    const carrier = carrierForm(currentPorts);
    const runtime = runtimePicker(config.templates || [], location, true);
    carrier.node.addEventListener('change', () =>
      runtime.setMemory(carrier.planMemory(), '套餐标称内存', 'MB'),
    );
    const mode = select([
      ['keep', '保留当前节点'],
      ['replace', '选择其他节点模板'],
    ]);
    mode.setAttribute('aria-label', '部署节点模板');
    const external = nodes.filter((n) => !n.template_id || !n.entry_id);
    const plan = planForm(config.node_templates || [], {
      locationId: location.id,
      nodes,
      active: false,
      cloud: carrier.isCloud,
      onSelection: (members) =>
        carrier.updatePorts(
          [...external.filter((n) => n.enabled), ...members].map((n) => [
            { node_id: n.id },
            n.name,
          ]),
        ),
    });
    plan.node.hidden = true;
    carrier.node.addEventListener('change', plan.setCloud);
    const existing = table(
      [
        col('当前节点名', (n) => n.name),
        col('协议类型', (n) => show(n.type)),
        col('状态', (n) => (n.enabled ? '已启用' : '已停用')),
      ],
      nodes,
    );
    mode.addEventListener('change', () => {
      const replace = mode.value === 'replace';
      existing.hidden = replace;
      plan.setActive(replace);
      if (!replace) carrier.updatePorts(currentPorts.map((n) => [{ node_id: n.id }, n.name]));
    });
    const retireCloud = previous?.source === 'narwhal';
    const oldName = previous?.name || previous?.id || '原服务器';
    const disposition = retireCloud
      ? `新机通过验证后，将核对「${oldName}」的原订单和可退金额，符合条件时自动卸载并申请删除云实例、退还套餐。退款资格和金额由独角鲸决定，请在换机任务中查看处理结果。`
      : `换机后保留「${oldName}」。`;
    formDialog(
      '更换服务器',
      stack(
        K.banner('warn', `原节点 ID 和权限组会保留，公网入口和端口可能变化。${disposition}`),
        field('部署节点模板', mode),
        existing,
        plan.node,
        runtime.node,
        carrier.node,
      ),
      operation(
        `${locationPath(location.id)}/switch`,
        async () => ({
          revision: location.revision,
          carrier: await carrier.read(),
          retire_previous_cloud: retireCloud,
          ...runtime.selection(),
          ...(mode.value === 'replace'
            ? { node_plan_mode: 'replace', node_plan: plan.read() }
            : {}),
        }),
        refresh,
        (error) => {
          carrier.reject(error);
          if (errCode(error) === 'RUNTIME_TEMPLATE_CHANGED') void runtime.invalidate();
        },
      ),
      () => {
        const submit = carrier.isCloud() ? '购买套餐并换机' : '确认换机';
        return retireCloud ? submit + '，授权旧云机卸载退款' : submit;
      },
      () => carrier.canSubmit() && runtime.ready() && (mode.value === 'keep' || plan.ready()),
    );
  }
  function deployLocation(location, nodes, current, config, refresh) {
    const plan = planForm(config.node_templates || [], {
      locationId: location.id,
      nodes,
      cloud: () => current?.source === 'narwhal',
    });
    formDialog(
      '更换部署节点模板',
      stack(
        hint('勾选要启用的组合和条目。未选的已托管节点会停用，手工节点保留当前状态。'),
        plan.node,
      ),
      operation(
        `${locationPath(location.id)}/deploy`,
        () => ({ revision: location.revision, node_plan_mode: 'replace', node_plan: plan.read() }),
        refresh,
      ),
      () => '确认更换节点模板',
      plan.ready,
    );
  }
  function runtimeProfileDialog(location, current, templates, assessment, refresh) {
    const picker = runtimePicker(templates, location);
    if (
      assessment?.source === 'cgroup_v2' &&
      ['normal', 'heavy', 'partial', 'collecting'].includes(assessment.status)
    ) {
      picker.setMemory(Number(assessment.memory_limit_bytes) / 1048576, '容器实测内存上限');
    }
    const currentName = location.runtime_template?.name || '已保存的运行参数';
    formDialog(
      '更换运行模板',
      stack(
        hint('当前 · ' + currentName + ' · ' + runtimeFacts(location.profile)),
        picker.node,
        K.banner(
          'warn',
          `本次只更新「${current.name || location.name}」上的 Xboard-Node。更改程序参数时服务可能短暂重启，节点组合和订阅配置保持当前设置。`,
        ),
      ),
      operation(
        `${locationPath(location.id)}/runtime-profile`,
        () => ({ revision: location.revision, ...picker.selection() }),
        refresh,
        (error) => {
          if (errCode(error) === 'RUNTIME_TEMPLATE_CHANGED') void picker.invalidate();
        },
      ),
      () => '确认应用到当前承载机',
      picker.changed,
    );
  }
  function loadSummary(assessment) {
    const labels = {
      heavy: '偏高',
      normal: '正常',
      partial: '部分数据',
      collecting: '采样中',
      stale: '采样已过期',
      offline: '承载机离线',
      unavailable: '暂无数据',
    };
    const a = assessment?.source === 'cgroup_v2' ? assessment : {};
    const reliable = ['normal', 'heavy'].includes(a.status) && Number.isFinite(a.score);
    const rating = reliable
      ? `压力 ${a.score}/100 · ` +
        (a.score === 0 ? '未见高负载' : a.score >= 75 ? '长期偏重' : '间歇高负载')
      : ['normal', 'heavy'].includes(a.status)
        ? '暂无评分'
        : labels[a.status] || '暂无数据';
    const title = `近 ${Number(a.window_hours) || 24} 小时容器负载 · ${rating}`;
    const details = [];
    if (a.source === 'cgroup_v2' && ['heavy', 'normal', 'partial'].includes(a.status)) {
      for (const [name, key] of [
        ['CPU', 'cpu'],
        ['CPU 等待', 'cpu_wait'],
        ['内存', 'memory'],
      ]) {
        const m = a.metrics?.[key];
        if (m?.sufficient && m.high_pct != null && m.threshold_pct != null)
          details.push(`${name} 高负载时段 ${m.high_pct}%（阈值 ${m.threshold_pct}%）`);
      }
    }
    if (
      a.source === 'cgroup_v2' &&
      ['collecting', 'partial'].includes(a.status) &&
      !a.metrics?.memory?.sufficient &&
      a.metrics?.memory?.latest_pct != null
    )
      details.push(`最近内存工作集 ${a.metrics.memory.latest_pct}%`);
    if (a.reason && (!details.length || !reliable)) details.push(a.reason);
    if (['stale', 'offline'].includes(a.status) && a.last_sample_at)
      details.push('最近采样 ' + fmt.datetime(a.last_sample_at));
    const explanation = (reliable ? '分数是高负载时段占比。' : '') + details.join(' · ');
    return el(
      'div',
      { class: 'sm-load-summary', role: 'group', 'aria-label': '容器负载摘要' },
      el('strong', {}, title),
      hint(explanation || '尚无可判定该位置负载的容器采样。'),
    );
  }
  function locationDetails(data, config, refresh) {
    const { location, nodes = [], carriers = [], operation: op } = data;
    const current = carriers.find((c) => c.id === location.active_carrier_id);
    return stack(
      current
        ? hint(
            '当前运行模板 · ' +
              (location.runtime_template?.name || '已保存的运行参数') +
              ' · ' +
              runtimeFacts(location.profile),
          )
        : null,
      current ? loadSummary(data.load_assessment) : null,
      actions(
        btn('编辑位置', () => editLocation(location, refresh)),
        location.active_carrier_id
          ? btn('更换部署节点模板', () => deployLocation(location, nodes, current, config, refresh))
          : null,
        location.active_carrier_id
          ? btn('更换服务器', () => switchLocation(location, nodes, current, config, refresh))
          : null,
        current?.lifecycle === 'active' &&
          location.desired === 'managed' &&
          ['online', 'offline'].includes(location.status)
          ? btn('更换运行模板', () =>
              runtimeProfileDialog(
                location,
                current,
                config.templates || [],
                data.load_assessment,
                refresh,
              ),
            )
          : null,
        !location.active_carrier_id &&
          !carriers.length &&
          op?.kind === 'create' &&
          op.state === 'failed' &&
          op.step === 'prepare'
          ? btn('修改配置并重新接入', () => createLocation(config, refresh, location))
          : null,
        op ? taskButton(refresh)(op) : null,
      ),
      nodes.some((n) => n.readiness === 'no_group')
        ? hint(`${nodes.filter((n) => n.readiness === 'no_group').length} 个节点未分配权限组`)
        : '',
      card(
        '原生节点与订阅入口',
        table(
          [
            col('节点', (n) => `#${n.id} · ${n.name}`),
            col('协议', (n) => show(n.type)),
            col('订阅入口', (n) => code(endpoint(n.host, n.port))),
            col('内部端口', (n) => show(n.server_port)),
            col(
              '启用 / 展示',
              (n) => `${n.enabled ? '已启用' : '已停用'} / ${n.show ? '显示' : '隐藏'}`,
            ),
            col(
              '节点状态',
              (n) =>
                ({
                  disabled: '已停用',
                  no_group: '待配置 · 未分配权限组',
                  no_users: '待配置 · 组内无有效用户',
                  listening: '监听正常',
                  missing: '监听异常',
                  unknown: '监听未确认',
                })[n.readiness] || '等待检查',
            ),
          ],
          nodes,
        ),
      ),
      card(
        '此位置的承载机',
        table(
          [
            col('主机', (c) => c.name || c.id),
            col('来源', (c) => sourceName(c.source)),
            col('角色', (c) => badge(c.lifecycle)),
            col('SSH 端点', (c) => code(endpoint(c.ssh_host, c.ssh_port))),
            col('公网入口', (c) => code(c.entry_address)),
            col('入口检查', (c) =>
              stack(badge(c.ip_status), hint(fmt.datetime(c.last_ip_check_at))),
            ),
            col('程序版本', (c) => show(c.installed_version)),
            col('操作', (c) => carrierActions(c, location, refresh)),
          ],
          carriers,
        ),
      ),
    );
  }
  const bulkUpgradeButton = (refresh) =>
    btn('批量升级 Xboard-Node', () =>
      queue(
        '批量升级 Xboard-Node',
        '逐台升级各位置的当前承载机。暂停的位置、候选机、保留和归档实例会跳过。',
        '确认批量升级',
        'carriers/upgrade-all',
        () => ({ confirm: true }),
        refresh,
      ),
    );
  function deploymentViews(current) {
    const link = (hash, label) =>
      el(
        'a',
        {
          href: '#' + hash,
          'aria-current': current === hash ? 'page' : null,
        },
        label,
      );
    return el(
      'nav',
      { class: 'actions sm-deployment-views', 'aria-label': '节点部署视图' },
      link('locations', '节点位置'),
      link('carriers', '全部承载机'),
    );
  }
  async function orderLocations(refresh) {
    try {
      const { items, revision } = await get('location-order');
      const list = el('ol', { class: 'stack sm-stack' });
      let dragged;
      function move(from, to) {
        if (from === to || to < 0 || to >= items.length) return;
        items.splice(to, 0, items.splice(from, 1)[0]);
        paint();
        list.children[to].focus();
      }
      function paint() {
        K.clear(
          list,
          ...items.map(({ name }, i) =>
            el(
              'li',
              {
                draggable: 'true',
                tabindex: -1,
                ondragstart: (e) => {
                  dragged = i;
                  e.dataTransfer.setData('text/plain', String(i));
                },
                ondragend: () => {
                  dragged = undefined;
                },
                ondragover: (e) => {
                  if (dragged !== undefined) e.preventDefault();
                },
                ondrop: (e) => {
                  e.preventDefault();
                  if (dragged !== undefined) move(dragged, i);
                  dragged = undefined;
                },
              },
              actions(
                el('strong', {}, name),
                btn('上移', () => move(i, i - 1), 'small', {
                  disabled: i === 0,
                  'aria-label': '上移' + name,
                }),
                btn('下移', () => move(i, i + 1), 'small', {
                  disabled: i === items.length - 1,
                  'aria-label': '下移' + name,
                }),
              ),
            ),
          ),
        );
      }
      paint();
      formDialog(
        '调整位置顺序',
        stack(
          hint('拖动位置或使用上下移按钮。保存后，客户端下次更新订阅时会按此顺序显示节点。'),
          list,
        ),
        async () => {
          await api('location-order', { ids: items.map((item) => item.id), revision }, 'PUT');
          await refresh();
        },
        '保存顺序',
      );
    } catch (error) {
      announce(explain(error), true);
    }
  }
  async function locationsPage(body, title, desc, refresh) {
    const [data, config] = await Promise.all([get('locations'), get('state')]);
    const q = input('', { placeholder: '位置名称', type: 'search' });
    const result = stack();
    const update = latest(
      result,
      (page = 1) => get('locations', { q: q.value.trim(), page }),
      paint,
    );
    const query = el(
      'form',
      {
        class: 'actions sm-location-search',
        onsubmit: (e) => {
          e.preventDefault();
          void update(1);
        },
      },
      field('查找位置', q),
      el('button', { type: 'submit' }, '搜索'),
    );
    const expanded = new Set();
    function paint(d) {
      const s = d.stats || {};
      const sections = [];
      const columns = [
        col('位置', (l) => l.name),
        col('当前承载机', (l) => l.active_carrier_name || code(l.active_carrier_id)),
        col('来源', (l) =>
          l.active_carrier_id ? sourceName(l.active_carrier_source) : '尚未接入',
        ),
        col(
          '节点（启用 / 总数）',
          (l) => `${l.enabled_node_count ?? 0} / ${l.node_count ?? 0}`,
          true,
        ),
        col('位置状态', (l) =>
          actions(badge(l.status), l.desired === 'paused' ? badge(l.desired) : null),
        ),
        col('最近任务', (l) => (l.operation_state ? badge(l.operation_state) : '—')),
        col('操作', (l) => {
          const panel = el('div', {
            id: 'sm-location-' + l.id,
            role: 'region',
            'aria-label': l.name + '的位置操作',
          });
          const row = el(
            'tr',
            { class: 'sm-location-detail', hidden: true },
            el('td', { colspan: columns.length }, panel),
          );
          let request = 0;
          async function open() {
            expanded.add(l.id);
            row.hidden = false;
            button.setAttribute('aria-expanded', 'true');
            const current = ++request;
            K.clear(panel, hint('正在读取位置…'));
            try {
              const detail = await get(locationPath(l.id));
              if (current === request && panel.isConnected)
                K.clear(
                  panel,
                  locationDetails(detail, config, () => update(d.page)),
                );
            } catch (error) {
              if (current === request && panel.isConnected)
                K.clear(panel, K.banner('bad', explain(error)), btn('重试读取位置', open));
            }
          }
          const button = btn(
            '更多操作',
            () => {
              if (row.hidden) return open();
              expanded.delete(l.id);
              request++;
              row.hidden = true;
              button.setAttribute('aria-expanded', 'false');
              K.clear(panel);
            },
            'small',
            { 'aria-expanded': 'false', 'aria-controls': panel.id },
          );
          sections.push({ button, row, open, id: l.id });
          return button;
        }),
      ];
      const list = table(columns, d.items || []);
      list.classList.add('sm-location-list');
      for (const { button, row, open, id } of sections) {
        const summary = button.closest('tr');
        Array.from(summary.cells).forEach((cell, i) => {
          cell.dataset.label = columns[i].label;
        });
        summary.after(row);
        if (expanded.has(id)) void open();
      }
      K.clear(
        result,
        grid(
          stat('节点位置数', show(s.locations), null, 'lead'),
          stat('在线位置', show(s.online_locations), null, 'ok'),
          stat('当前承载机', show(s.active_carriers)),
          stat('入口检查异常', show(s.abnormal_carriers), null, 'warn'),
        ),
        card(
          '位置清单',
          stack(list, pagination(d, update)),
          btn('调整位置顺序', () => orderLocations(() => update(1)), 'small', {
            disabled: s.locations < 2,
          }),
        ),
      );
    }
    body.append(
      pageHead(
        title,
        desc,
        actions(
          btn('部署节点', () => createLocation(config, () => update()), 'primary'),
          bulkUpgradeButton(() => update()),
        ),
      ),
      deploymentViews('locations'),
      query,
      result,
    );
    paint(data);
  }
  function editSsh(c, location, refresh) {
    const host = input(c.ssh_host, { required: true });
    const port = input(c.ssh_port, { type: 'number', min: 1, max: 65535, required: true });
    const user = input(c.ssh_username || 'root', { required: true });
    const mode = select([
      ['keep', '保留当前凭据'],
      ['password', '更新密码'],
      ['private_key', '更新私钥'],
    ]);
    const pw = secret(),
      key = area(),
      phrase = secret(),
      auth = stack();
    mode.onchange = () => {
      pw.value = key.value = phrase.value = '';
      K.clear(
        auth,
        mode.value === 'password'
          ? field('新密码', pw)
          : mode.value === 'private_key'
            ? grid(field('新私钥', key), field('私钥口令（可选）', phrase))
            : null,
      );
    };
    const runtime = runtimeFields(location.profile);
    const originalRuntime = JSON.stringify(runtime.read());
    formDialog(
      '编辑 SSH 配置',
      stack(
        grid(field('SSH 主机', host), field('SSH 端口', port), field('SSH 用户', user)),
        field('认证材料', mode),
        auth,
        runtime.node,
      ),
      async () => {
        const connection = {
          host: host.value.trim(),
          port: Number(port.value),
          username: user.value.trim(),
        };
        if (mode.value === 'password') connection.password = pw.value;
        if (mode.value === 'private_key') {
          connection.private_key = key.value;
          if (phrase.value) connection.passphrase = phrase.value;
        }
        await api(
          carrierPath(c.id, 'configuration'),
          {
            revision: location.revision,
            connection,
            ...(JSON.stringify(runtime.read()) !== originalRuntime
              ? { profile: runtime.read() }
              : {}),
          },
          'PATCH',
        );
        announce('SSH 配置已保存，后台将使用原主机指纹核验连接。');
        refresh();
      },
    );
  }
  function removeRegistrationButton(c, refresh) {
    if (
      c.source !== 'manual' ||
      !['retained', 'archived'].includes(c.lifecycle) ||
      !c.native_machine_id
    )
      return null;
    return btn(
      '从 XBoard 移除',
      () =>
        confirmed(
          '移除 XBoard 服务器登记',
          `将从 XBoard「服务器管理」移除「${c.name || c.id}」的登记（#${c.native_machine_id}）。该机器的面板令牌会失效，XBoard 负载历史会被删除。SSH 服务器及其程序、插件内的承载机记录都会保留。`,
          '确认移除服务器登记',
          async () => {
            await api(carrierPath(c.id, 'remove-registration'), {
              machine_id: c.native_machine_id,
              confirm: true,
            });
            announce('已从 XBoard 服务器管理移除该登记。');
            refresh();
          },
        ),
      'small danger',
    );
  }
  function returnCarrierButton(c, location, refresh) {
    if (
      c.source !== 'narwhal' ||
      c.lifecycle !== 'retained' ||
      !c.native_machine_id ||
      !c.location_id ||
      (location &&
        (location.id !== c.location_id ||
          location.desired !== 'managed' ||
          !location.active_carrier_id ||
          location.active_carrier_id === c.id))
    )
      return null;
    const button = btn(
      '切回旧机',
      () =>
        load(button, async () => {
          const { location: fresh, carriers = [] } = await get(locationPath(c.location_id));
          if (!button.isConnected) return;
          const current = carriers.find((item) => item.id === fresh.active_carrier_id);
          const target = carriers.find((item) => item.id === c.id);
          if (
            fresh.id !== c.location_id ||
            fresh.desired !== 'managed' ||
            (location &&
              (fresh.revision !== location.revision ||
                fresh.active_carrier_id !== location.active_carrier_id)) ||
            current?.location_id !== fresh.id ||
            current.lifecycle !== 'active' ||
            target?.location_id !== fresh.id ||
            target.native_machine_id !== c.native_machine_id ||
            target.source !== 'narwhal' ||
            target.lifecycle !== 'retained'
          )
            throw new Error('位置或承载机状态已变更，请重新读取并核对两台机器。');
          returnCarrierDialog(fresh, current, target, refresh);
        }),
      'small',
    );
    return button;
  }
  function returnCarrierDialog(location, current, target, refresh) {
    const identifier = (c) => (c.native_machine_id ? '#' + c.native_machine_id : c.id);
    const describe = (role, c) =>
      stat(
        role + ' · ' + sourceName(c.source),
        identifier(c) + ' ' + (c.name || ''),
        endpoint(c.ssh_host, c.ssh_port),
      );
    const remove = check(),
      zero = check();
    const canRemove = current.source === 'narwhal';
    const disposition = el('div', { 'aria-live': 'polite' });
    const { dialog } = formDialog(
      '切回旧机',
      stack(
        hint(
          `位置「${location.name}」将沿用当前节点和运行参数，无需购买套餐。公网入口和端口可能变化。提交后，旧机上待复核且尚未提交退款的清理任务会取消。`,
        ),
        grid(describe('当前使用，准备换下', current), describe('已保留，准备接管', target)),
        canRemove ? field('旧机接管后删除换下的云实例', remove) : null,
        disposition,
      ),
      operation(
        `${locationPath(location.id)}/switch`,
        () => ({
          revision: location.revision,
          current_carrier_id: current.id,
          carrier: { source: 'retained', carrier_id: target.id },
          retire_previous_cloud: canRemove && remove.checked,
          confirm_zero_refund: canRemove && remove.checked && zero.checked,
        }),
        refresh,
      ),
      () =>
        !remove.checked
          ? '切回并保留当前机'
          : zero.checked
            ? '切回，零退款也删除当前机'
            : '切回，有退款才删除当前机',
    );
    const update = () => {
      zero.checked = false;
      dialog.querySelector('button[type="submit"]').classList.toggle('danger-fill', remove.checked);
      K.clear(
        disposition,
        remove.checked
          ? stack(
              K.banner(
                'warn',
                `旧机通过验证后，才会申请删除当前云实例 ${identifier(current)}。删除后数据无法恢复。默认仅在独角鲸确认有可退金额时删除。`,
              ),
              field('可退金额为 0 时也永久删除该实例', zero),
            )
          : hint(
              canRemove ? '换下的云实例将保留，仍可能自动续费。' : '换下的自有 SSH 服务器将保留。',
            ),
      );
    };
    remove.addEventListener('change', update);
    update();
  }
  function carrierActions(c, active, refresh) {
    const current = c.lifecycle === 'active' || c.id === active?.active_carrier_id;
    const rev = c.revision ?? active?.revision;
    const entry = () => {
      const mode = select(
        [
          ['ssh_egress', '自动跟随 SSH 出口'],
          ['pinned', '固定公网入口'],
        ],
        c.entry_mode === 'pinned' ? 'pinned' : 'ssh_egress',
      );
      const address = input(c.pinned_address || ''),
        pin = field('固定公网入口', address);
      const toggle = () => {
        pin.hidden = mode.value !== 'pinned';
        address.required = !pin.hidden;
      };
      mode.addEventListener('change', toggle);
      toggle();
      formDialog(
        '修改公网入口',
        stack(
          K.banner('warn', '应用后，节点订阅入口可能更新，节点 ID 与权限组不变。'),
          field('入口方式', mode, '自动模式会在 Alpine 上按需安装 curl 和 CA 证书。'),
          pin,
        ),
        operation(
          carrierPath(c.id, 'entry'),
          () => ({
            revision: rev,
            entry_mode: mode.value,
            ...(mode.value === 'pinned' ? { pinned_address: address.value.trim() } : {}),
            confirm_apply: true,
          }),
          refresh,
        ),
        '确认变更入口',
      );
    };
    const cleanup = (refund) =>
      queue(
        refund ? '确认退款' : '确认卸载',
        refund
          ? `退款会删除云实例「${c.name || c.id}」。退款资格与金额由独角鲸决定。`
          : `只卸载「${c.name || c.id}」上的 Xboard-Node，保留服务器。`,
        refund ? '确认删除实例并退款' : '确认仅卸载',
        carrierPath(c.id, 'cleanup'),
        () => ({ revision: rev, mode: refund ? 'refund' : 'remove_install', confirm: true }),
        refresh,
      );
    return actions(
      current && c.source === 'manual' && active
        ? btn('编辑 SSH 配置', () => editSsh(c, active, refresh), 'small')
        : null,
      current && c.source === 'manual' && rev != null ? btn('设置入口', entry, 'small') : null,
      current
        ? btn(
            '升级 Xboard-Node',
            () =>
              queue(
                '升级单台承载机',
                `仅升级 ${c.name || c.id}，验证失败时将尝试回滚。`,
                '确认单台升级',
                carrierPath(c.id, 'upgrade'),
                () => ({}),
                refresh,
              ),
            'small',
          )
        : null,
      returnCarrierButton(c, active, refresh),
      !current && c.lifecycle !== 'archived' && c.ssh_port > 0 && rev != null
        ? btn('卸载', () => cleanup(false), 'small')
        : null,
      !current && c.lifecycle !== 'archived' && c.source === 'narwhal' && rev != null
        ? btn('退款', () => cleanup(true), 'small')
        : null,
      current ? null : removeRegistrationButton(c, refresh),
    );
  }
  async function carriersPage(body, title, desc) {
    const data = await get('carriers');
    const source = select([
      ['', '全部来源'],
      ['manual', '自有 SSH'],
      ['narwhal', '独角鲸'],
    ]);
    const lifecycle = select([
      ['', '非归档'],
      ['active', '当前'],
      ['candidate', '候选'],
      ['retained', '已保留'],
      ['archived', '已归档'],
    ]);
    const result = stack();
    let page = 1;
    const update = latest(
      result,
      (next = page) =>
        get('carriers', { page: next, source: source.value, lifecycle: lifecycle.value }),
      paint,
    );
    function paint(d) {
      page = d.page || 1;
      const s = d.stats || {};
      K.clear(
        result,
        grid(
          stat('当前承载机数', show(s.active), null, 'lead'),
          stat('已保留', show(s.retained)),
          stat('候选', show(s.candidates)),
          stat('入口检查异常', show(s.abnormal), null, 'warn'),
        ),
        card(
          '承载机清单',
          stack(
            table(
              [
                col('承载机 / 来源', (c) => stack(c.name || c.id, hint(sourceName(c.source)))),
                col('所属位置', (c) => c.location_name || show(c.location_id)),
                col('SSH 端点', (c) => code(endpoint(c.ssh_host, c.ssh_port))),
                col('公网入口', (c) => code(c.entry_address)),
                col('最近 IP 检查', (c) =>
                  stack(fmt.datetime(c.last_ip_check_at), badge(c.ip_status)),
                ),
                col('版本', (c) => show(c.installed_version)),
                col('状态', (c) =>
                  actions(badge(c.lifecycle), c.public_check ? badge(c.public_check) : null),
                ),
                col('操作', (c) => {
                  if (
                    c.lifecycle === 'archived' ||
                    c.location_available === false ||
                    !c.location_id
                  )
                    return removeRegistrationButton(c, update) || '—';
                  if (c.revision != null) return carrierActions(c, null, update);
                  const b = btn(
                    '管理承载机',
                    () =>
                      load(b, async () => {
                        const d = await get(locationPath(c.location_id));
                        if (!b.isConnected) return;
                        const fresh = d.carriers?.find((carrier) => carrier.id === c.id);
                        if (!fresh) throw new Error('承载机已变更，请刷新列表。');
                        const m = modal(
                          `承载机 · ${fresh.name || fresh.id}`,
                          carrierActions(fresh, d.location, () => {
                            m.close();
                            void update();
                          }),
                        );
                      }),
                    'small',
                  );
                  return actions(
                    b,
                    returnCarrierButton(c, null, update),
                    removeRegistrationButton(c, update),
                  );
                }),
              ],
              d.items || [],
            ),
            pagination(d, update),
          ),
        ),
      );
    }
    for (const filter of [source, lifecycle]) filter.addEventListener('change', () => update(1));
    body.append(
      pageHead(title, desc, bulkUpgradeButton(update)),
      deploymentViews('carriers'),
      grid(field('来源', source), field('角色', lifecycle)),
      result,
    );
    paint(data);
  }
  const json = (value) => JSON.stringify(value, null, 2);
  function configObject(text) {
    let value;
    try {
      value = JSON.parse(text);
    } catch {
      throw new Error('配置应为有效的 JSON 对象。');
    }
    if (!value || typeof value !== 'object' || Array.isArray(value))
      throw new Error('配置应为有效的 JSON 对象。');
    return value;
  }
  const runtimeDefaults = {
    kernel: 'singbox',
    gomemlimit: '32MiB',
    gogc: 20,
    gomaxprocs: 1,
    log_level: 'warn',
    check_minutes: 2,
  };
  function runtimeFields(profile) {
    const p = { ...runtimeDefaults, ...profile };
    const kernel = select(
      [
        ['singbox', 'sing-box'],
        ['xray', 'Xray'],
      ],
      p.kernel,
    );
    const mem = input(p.gomemlimit, { required: true });
    const gc = input(p.gogc, { type: 'number', min: 10, max: 500, required: true });
    const cpu = input(p.gomaxprocs, { type: 'number', min: 0, max: 64, required: true });
    const level = select(
      ['warn', 'info', 'error'].map((v) => [v, v]),
      p.log_level,
    );
    const checkEvery = input(p.check_minutes, { type: 'number', min: 1, max: 60, required: true });
    return {
      node: grid(
        field('内核', kernel),
        field('Go 软内存限制', mem),
        field('GOGC', gc),
        field('GOMAXPROCS', cpu),
        field('日志等级', level),
        field('检查间隔（分钟）', checkEvery),
      ),
      read: () => ({
        kernel: kernel.value,
        gomemlimit: mem.value.trim(),
        gogc: Number(gc.value),
        gomaxprocs: Number(cpu.value),
        log_level: level.value,
        check_minutes: Number(checkEvery.value),
      }),
    };
  }
  function runtimeEditor(row, refresh, copy = false) {
    const name = input(copy ? `${row.name} 副本` : row?.name || '', { required: true });
    const runtime = runtimeFields(row?.profile);
    formDialog('运行模板', stack(field('模板名称', name), runtime.node), async () => {
      await api('templates/save', {
        ...(row?.id && !copy ? { id: row.id } : {}),
        name: name.value.trim(),
        profile: runtime.read(),
      });
      announce('运行模板已保存。');
      refresh();
    });
  }
  function remove(title, message, path, value, refresh) {
    confirmed(title, message, '确认删除', async () => {
      await api(path, { id: value });
      announce('记录已删除。');
      refresh();
    });
  }
  function importEditor(onImport) {
    const mode = select([
      ['nodeSources', '按原生节点'],
      ['nodeMachines', '按原生服务器'],
    ]);
    const query = input('', { type: 'search' });
    const result = stack();
    const chosen = new Set();
    const update = latest(
      result,
      (page = 1) => get(mode.value, { q: query.value.trim(), page }),
      (data, page = 1) => {
        const multiple = mode.value === 'nodeSources';
        K.clear(
          result,
          table(
            [
              col('选择', (n) =>
                el('input', {
                  type: multiple ? 'checkbox' : 'radio',
                  name: 'node-source',
                  'aria-label': n.name,
                  checked: chosen.has(Number(n.id)),
                  onchange: (e) => {
                    if (!multiple) chosen.clear();
                    if (e.target.checked) chosen.add(Number(n.id));
                    else chosen.delete(Number(n.id));
                  },
                }),
              ),
              col('名称', (n) => n.name),
              col('协议', (n) => show(n.type)),
            ],
            data.nodes || [],
          ),
          pagination({ ...data, page, per_page: 50 }, update),
        );
      },
    );
    const search = btn('搜索来源', () => update(1));
    mode.addEventListener('change', () => {
      chosen.clear();
      K.clear(result);
      void update(1);
    });
    formDialog(
      '导入原生节点',
      stack(
        grid(field('导入方式', mode), field('搜索节点或服务器', query)),
        actions(search),
        result,
      ),
      async () => {
        const ids = [...chosen];
        if (!ids.length) throw new Error('请先选择节点或服务器。');
        const data = await api(
          'nodes/import',
          mode.value === 'nodeSources' ? { ids } : { machine_id: ids[0] },
        );
        onImport(data.entries || []);
      },
      '导入到草稿',
    );
    void update(1);
  }
  function nodeEditor(original, certs, refresh, opener) {
    const name = input(original?.name || '', { required: true });
    const rows = stack();
    let entries = [],
      stale = false;
    function add(entry = {}) {
      const label = input(entry.label || '', { required: true });
      const config = area(json(entry.config || {}));
      const ech = input(entry.ech_public_name || '');
      const cert = select(
        [['', '不绑定'], ...certs.map((c) => [c.id, c.name])],
        entry.certificate_id || '',
      );
      let revision = entry.certificate_revision;
      cert.addEventListener('change', () => {
        revision = certs.find((c) => String(c.id) === cert.value)?.revision;
      });
      const preview = btn('预览证书配置', () =>
        load(preview, async () => {
          if (!cert.value) throw new Error('请先选择证书。');
          const d = await api('certificatePreview', {
            id: cert.value,
            config: configObject(config.value),
          });
          if (preview.isConnected) modal('证书公开配置预览', el('pre', {}, json(d.config)));
        }),
      );
      const item = {
        read() {
          const node = configObject(config.value);
          for (const key of ['id', 'group_id', 'group_ids', 'machine_id', 'groups', 'parent_id'])
            delete node[key];
          return {
            ...(entry.id ? { id: entry.id } : {}),
            label: label.value.trim(),
            config: node,
            certificate_id: cert.value || null,
            ...(cert.value && revision ? { certificate_revision: revision } : {}),
            ...(ech.value.trim() ? { ech_public_name: ech.value.trim() } : {}),
          };
        },
      };
      const row = card(
        '节点条目',
        stack(
          grid(
            field('条目标签', label),
            field('绑定证书', cert),
            field('ECH 公共名称（可选）', ech),
          ),
          entry.protected_fields?.length
            ? hint(`受保护字段：已保存（${entry.protected_fields.join('、')}）。省略即保留。`)
            : null,
          field('节点配置 JSON', config),
          actions(
            preview,
            btn('移除条目', () => {
              entries = entries.filter((e) => e !== item);
              row.remove();
            }),
          ),
        ),
      );
      entries.push(item);
      rows.append(row);
    }
    original?.entries?.forEach(add);
    const reread = btn('放弃草稿并重新读取', async () => {
      editor.close();
      try {
        const row = await get('nodeTemplate', { id: original.id });
        if (!opener || opener.isConnected) nodeEditor(row, certs, refresh, opener);
      } catch (error) {
        announce(explain(error), true);
      }
    });
    reread.hidden = true;
    const editor = formDialog(
      '节点组合',
      stack(
        field('组合名称', name),
        actions(
          btn('导入节点', () => importEditor((items) => items.forEach(add))),
          btn('添加空白条目', () => add()),
          reread,
        ),
        rows,
      ),
      async () => {
        if (stale) throw new Error(messages.STALE_REVISION);
        if (!entries.length || entries.length > 30) throw new Error('请保留 1 至 30 个条目。');
        try {
          await api('node-templates/save', {
            ...(original?.id ? { id: original.id, revision: original.revision } : {}),
            name: name.value.trim(),
            entries: entries.map((item) => item.read()),
          });
        } catch (error) {
          if (original?.id && error.status === 409) {
            stale = true;
            reread.hidden = false;
          }
          throw error;
        }
        announce('节点组合已保存。已部署节点不受影响。');
        refresh();
      },
    );
  }
  async function templatesPage(body, title, desc, refresh) {
    const d = await get('state');
    const templates = d.node_templates || [],
      runtime = d.templates || [],
      certs = d.certificates || [];
    body.append(
      pageHead(
        title,
        desc,
        btn('新建节点组合', () => nodeEditor(null, certs, refresh), 'primary'),
      ),
      grid(stat('节点组合数', templates.length, null, 'lead'), stat('运行模板数', runtime.length)),
      card(
        '节点组合',
        table(
          [
            col('名称', (t) => t.name),
            col('条目数', (t) => t.entries?.length ?? 0, true),
            col('修订', (t) => show(t.revision)),
            col('最近修改', (t) => fmt.datetime(t.updated_at)),
            col('操作', (t) => {
              const edit = btn(
                '编辑组合',
                () =>
                  load(edit, async () => {
                    const row = await get('nodeTemplate', { id: t.id });
                    if (edit.isConnected) nodeEditor(row, certs, refresh, edit);
                  }),
                'small',
              );
              return actions(
                btn(
                  '预览条目',
                  () =>
                    modal(
                      `节点组合 · ${t.name}`,
                      table(
                        [
                          col('条目', (e) => e.label),
                          col('协议', (e) => e.type),
                          col('订阅端口', (e) => show(e.port)),
                          col('内部端口', (e) => show(e.server_port)),
                        ],
                        t.entries || [],
                      ),
                    ),
                  'small',
                ),
                edit,
                btn(
                  '删除组合',
                  () =>
                    remove(
                      '删除节点组合',
                      '已部署节点不会被删除。',
                      'node-templates/delete',
                      t.id,
                      refresh,
                    ),
                  'small',
                ),
              );
            }),
          ],
          templates,
        ),
      ),
      card(
        '运行模板',
        table(
          [
            col('名称', (t) => t.name),
            col('说明', (t) => show(t.description)),
            col('内核', (t) => show(t.profile?.kernel)),
            col('Go 软内存目标', (t) => show(t.profile?.gomemlimit)),
            col('操作', (t) =>
              actions(
                btn(
                  t.builtin ? '另存副本' : '编辑运行模板',
                  () => runtimeEditor(t, refresh, !!t.builtin),
                  'small',
                ),
                !t.builtin
                  ? btn(
                      '删除运行模板',
                      () =>
                        remove(
                          '删除运行模板',
                          '只删除模板，不改变运行中的承载机。',
                          'templates/delete',
                          t.id,
                          refresh,
                        ),
                      'small',
                    )
                  : null,
              ),
            ),
          ],
          runtime,
        ),
        btn('新建运行模板', () => runtimeEditor(null, refresh)),
      ),
    );
  }
  function certificateEditor(c, refresh) {
    const name = input(c?.name, { required: true }),
      sni = input(c?.sni, { required: true });
    const cert = input(c?.cert_path, { required: true }),
      key = input(c?.key_path, { required: true });
    const dirname = c?.cert_path?.match(/^\/certificates\/([^/]+)\/fullchain\.pem$/)?.[1];
    const standard = !c || (dirname && c.key_path === `/certificates/${dirname}/privkey.pem`);
    const mode = select(
      [
        ['directory', '标准目录'],
        ['files', '自定义文件路径'],
      ],
      standard ? 'directory' : 'files',
    );
    const directory = input(dirname || '', { required: true, placeholder: 'example.test' });
    const directoryField = field(
      '目录名',
      directory,
      '在 XBoard 容器的 /certificates/<目录名>/ 下放置 fullchain.pem 和 privkey.pem。',
    );
    const fileFields = grid(field('证书链路径', cert), field('私钥路径', key));
    const paths = stack();
    const showPaths = () =>
      K.clear(paths, mode.value === 'directory' ? directoryField : fileFields);
    mode.addEventListener('change', showPaths);
    showPaths();
    const affected = check();
    formDialog(
      c ? '编辑证书' : '登记证书',
      stack(
        grid(field('证书名称', name), field('SNI', sni)),
        field('来源路径', mode),
        paths,
        c ? field('确认来源或内容变化时同步所有关联模板与节点', affected) : null,
      ),
      async () => {
        const folder = directory.value.trim();
        if (
          mode.value === 'directory' &&
          (!folder || folder.includes('/') || folder === '.' || folder === '..')
        ) {
          throw new Error('请填写 /certificates 下的一个目录名。');
        }
        const basePath = `/certificates/${folder}/`;
        await api('certificateSave', {
          ...(c ? { id: c.id, revision: c.revision, confirm_affected: affected.checked } : {}),
          name: name.value.trim(),
          sni: sni.value.trim(),
          cert_path: mode.value === 'directory' ? basePath + 'fullchain.pem' : cert.value.trim(),
          key_path: mode.value === 'directory' ? basePath + 'privkey.pem' : key.value.trim(),
        });
        announce('证书已保存。');
        refresh();
      },
    );
  }
  function certificateBind(c, refresh, nodeId) {
    const node = input(nodeId || '', { type: 'number', min: 1, required: true });
    formDialog(
      c ? '绑定节点证书' : '解除节点证书绑定',
      stack(
        hint(c ? `为原生节点应用证书「${c.name}」。` : '解除关联不会删除节点。'),
        field('原生节点 ID', node),
      ),
      async () => {
        await api('certificateBind', {
          node_id: Number(node.value),
          ...(c ? { id: c.id } : {}),
          confirm: true,
        });
        announce(c ? '证书关联已保存。' : '证书关联已解除。');
        refresh();
      },
      c ? '确认绑定' : '确认解绑',
    );
  }
  function certificateDetails(c, d, refresh) {
    const result = modal(
      `证书 · ${c.name}`,
      stack(
        card(
          '关联节点',
          table(
            [
              col('节点', (n) => show(n.node_id)),
              col('机器', (n) => show(n.machine_id)),
              col('修订', (n) => show(n.revision)),
              col('状态', (n) => badge(n.status)),
              col('操作', (n) =>
                btn(
                  '解绑',
                  () =>
                    certificateBind(
                      null,
                      () => {
                        result.close();
                        refresh();
                      },
                      n.node_id,
                    ),
                  'small',
                ),
              ),
            ],
            d.nodes || [],
          ),
        ),
        card(
          '刷新记录',
          table(
            [
              col('时间', (e) => fmt.datetime(e.created_at)),
              col('等级', (e) => show(e.level)),
              col('消息', (e) => show(e.message)),
            ],
            d.events || [],
          ),
        ),
      ),
    );
  }
  function certificateDirectories(settings, refresh) {
    const roots = area((settings.roots ?? ['/certificates']).join('\n'));
    formDialog(
      '证书来源目录',
      field(
        '允许的目录（每行一个）',
        roots,
        '填写 XBoard 容器内的绝对路径。插件只读这些目录内的证书链和私钥。',
      ),
      async () => {
        await api('certificateSettings', {
          roots: roots.value
            .split(/\r?\n/)
            .map((s) => s.trim())
            .filter(Boolean),
        });
        announce('允许读取的证书目录已保存。');
        refresh();
      },
    );
  }
  async function certificatesPage(body, title, desc, refresh) {
    const d = await get('state'),
      certs = d.certificates || [];
    body.append(
      pageHead(
        title,
        desc,
        btn('登记证书', () => certificateEditor(null, refresh), 'primary'),
      ),
      grid(
        stat('已登记证书数', certs.length, null, 'lead'),
        stat(
          '待通知数',
          certs.reduce((sum, c) => sum + Number(c.pending_notifications || 0), 0),
          null,
          'warn',
        ),
      ),
      card(
        '已登记证书',
        table(
          [
            col('名称 / SNI', (c) => stack(c.name, hint(c.sni))),
            col('修订', (c) => show(c.revision)),
            col('节点数', (c) => show(c.node_count), true),
            col('待通知', (c) => show(c.pending_notifications), true),
            col('最近刷新', (c) => fmt.datetime(c.last_refresh_at)),
            col('操作', (c) => {
              const detail = btn(
                '查看关联',
                () =>
                  load(detail, async () => {
                    const data = await get('certificateDetails', { id: c.id });
                    if (detail.isConnected) certificateDetails(c, data, refresh);
                  }),
                'small',
              );
              return actions(
                detail,
                btn('编辑证书', () => certificateEditor(c, refresh), 'small'),
                btn('绑定节点', () => certificateBind(c, refresh), 'small'),
                btn(
                  '删除证书',
                  () =>
                    remove(
                      '删除证书',
                      '只可删除不再关联模板或节点的证书。',
                      'certificateDelete',
                      c.id,
                      refresh,
                    ),
                  'small',
                ),
              );
            }),
          ],
          certs,
        ),
      ),
      card(
        '证书同步',
        stack(
          hint('XBoard 计划任务每 5 分钟检查一次证书文件。文件有变化时会同步到关联的模板和节点。'),
          actions(
            btn('设置来源目录', () =>
              certificateDirectories(d.certificate_settings || {}, refresh),
            ),
            btn('检查并刷新证书', () =>
              confirmed(
                '刷新证书',
                '立即读取所有已登记的证书文件，将变化同步到关联的模板和节点。',
                '确认刷新',
                async () => {
                  const result = await api('certificateRefresh', {});
                  announce(
                    `检查 ${result.checked ?? 0} 项，更新 ${result.updated ?? 0} 项，失败 ${result.failed ?? 0} 项。`,
                    !!result.failed,
                  );
                  refresh();
                },
              ),
            ),
          ),
        ),
      ),
    );
  }
  const retirementName = (o) =>
    !o.result?.rebind
      ? '旧云机卸载与退款'
      : o.result.confirm_zero_refund
        ? '删除换下的云机（允许零退款）'
        : '删除换下的云机（有退款才删除）';
  const taskName = (o) => {
    if (o.kind === 'cleanup' && o.parent_id) return retirementName(o);
    if (o.kind === 'switch' && o.result?.rebind) return '切回旧机';
    return kindName(o.kind);
  };
  const stepName = ({ step, result }) =>
    ({
      queued: '初始检查',
      heartbeat: '等待首次心跳',
      verify: result?.rebind ? '验证旧机接管' : '验证新机',
      prepare: '准备',
      mapping: '核对端口转发',
      install: '安装程序',
      publish: '发布节点',
      accepted: result?.rebind ? '旧机已通过接管验证' : '新机已通过验证',
      uninstalled: result?.rebind ? '已卸载换下机器的程序' : '已卸载旧机程序',
      refund_submitting: result?.rebind ? '提交删除或核对结果' : '提交退款或核对结果',
      profile_backup: '备份当前运行参数',
      profile_apply: '应用运行参数',
      profile_verify: '验证程序与心跳',
      profile_rollback: '恢复原运行参数',
      profile_restore_verify: '核验恢复后的心跳与监听',
      profile_commit: '确认结果并清理临时备份',
    })[step] || show(step);
  const taskTable = (items, open) =>
    table(
      [
        col('任务', (o) => stack(taskName(o), hint(o.id))),
        col('状态', (o) => badge(o.state)),
        col('步骤', stepName),
        col('更新时间', (o) => fmt.datetime(o.updated_at)),
        col('说明', (o) => (o.error ? messages[o.error.code] || o.error.message : '—')),
        col('操作', (o) => open(o)),
      ],
      items,
    );
  function taskDetails(first, refresh) {
    const contents = stack(),
      children = stack();
    const detail = modal(`任务 ${first.id}`, stack(contents, children));
    let childPage = 1;
    const updateChildren = latest(
      children,
      (page = childPage) => get('operations', { parent_id: first.id, page }),
      (d) => {
        childPage = d.page || 1;
        K.clear(
          children,
          card(
            first.kind === 'switch' ? retirementName(first) : '子任务',
            stack(taskTable(d.items || [], taskButton(refresh)), pagination(d, updateChildren)),
          ),
        );
      },
    );
    const update = latest(
      contents,
      () => get(operationPath(first.id)),
      (d) => paint(d.operation),
    );
    function paint(o) {
      K.clear(
        contents,
        actions(badge(o.state), hint(`${taskName(o)} · ${stepName(o)}`)),
        o.error ? K.banner('warn', messages[o.error.code] || o.error.message) : null,
        o.result ? el('pre', {}, json(o.result)) : null,
        actions(
          btn('刷新任务', update),
          o.state === 'needs_review'
            ? btn('重试任务', () =>
                confirmed(
                  '恢复同一任务',
                  o.kind === 'cleanup' && o.result?.rebind && o.step !== 'refund_submitting'
                    ? `继续执行「${retirementName(o)}」。核验通过后会永久删除换下的云实例，数据无法恢复。`
                    : '状态不明的购买和退款只对账，不会再次下单或退款。其他任务将继续执行。',
                  '确认重试',
                  async () => {
                    accepted(await api(`${operationPath(o.id)}/retry`, {}));
                    void update();
                    refresh();
                  },
                ),
              )
            : null,
        ),
      );
      if (o.kind === 'upgrade_all' || o.result?.children?.length) void updateChildren();
    }
    paint(first);
    const timer = setInterval(() => {
      if (
        detail.dialog === [...document.querySelectorAll('dialog[open]')].at(-1) &&
        !contents.contains(document.activeElement) &&
        !children.contains(document.activeElement) &&
        contents.getAttribute('aria-busy') !== 'true'
      )
        void update();
    }, 8000);
    detail.dialog.addEventListener('close', () => clearInterval(timer));
  }
  function taskButton(refresh) {
    return (o) => {
      const b = btn(
        '查看任务',
        () =>
          load(b, async () => {
            const d = await get(operationPath(o.id));
            if (b.isConnected) taskDetails(d.operation, refresh);
          }),
        'small',
      );
      return b;
    };
  }
  function operationPanel(initial, metric) {
    const target = stack();
    const status = select([
      ['', '全部任务'],
      ...[
        'queued',
        'running',
        'waiting',
        'needs_review',
        'succeeded',
        'failed',
        'rolled_back',
        'skipped',
      ].map((s) => [s, states[s][1]]),
    ]);
    let page = 1;
    const update = latest(
      target,
      (p = page) => get('operations', { page: p, state: status.value }),
      paint,
    );
    function paint(d) {
      page = d.page || 1;
      K.clear(target, taskTable(d.items || [], taskButton(update)), pagination(d, update));
    }
    const root = card(
      '任务与对账',
      stack(grid(field('按状态筛选', status)), target),
      btn('刷新任务列表', update),
    );
    status.addEventListener('change', () => update(1));
    paint(initial);
    const timer = setInterval(() => {
      if (!root.isConnected) {
        clearInterval(timer);
        return;
      }
      if (!target.contains(document.activeElement) && target.getAttribute('aria-busy') !== 'true')
        void update();
      void metric();
    }, 8000);
    return root;
  }
  function settingsEditor(s, refresh) {
    const panel = input(s.panel_url || '', { type: 'url' });
    const key = secret();
    const restart = check(s.narwhal_auto_restart !== false);
    const selected = new Set((s.default_group_ids || []).map(String));
    const groups = (s.groups || []).map((g) => [g, check(selected.has(String(g.id)))]);
    formDialog(
      '部署与云凭据',
      stack(
        field('面板 API 地址', panel),
        card(
          '默认权限组',
          stack(
            hint('只影响以后创建的节点，不会改动已有节点。'),
            grid(groups.map(([g, control]) => field(g.name, control))),
          ),
        ),
        field('独角鲸 API 密钥（留空不变）', key, '仅用于服务器端供应商调用，保存后不回显。'),
        stack(
          field('独角鲸离线自动重启', restart),
          hint(
            '连续两次巡检未收到心跳且 SSH 连接失败时，若独角鲸仍显示当前实例运行中，插件会通过云面板重启它。每次离线仅尝试一次，两次重启至少间隔 30 分钟。',
          ),
        ),
      ),
      async () => {
        try {
          await api(
            'control-settings',
            {
              panel_url: panel.value.trim(),
              narwhal_auto_restart: restart.checked,
              default_group_ids: groups
                .filter(([, control]) => control.checked)
                .map(([g]) => String(g.id)),
              ...(key.value.trim() ? { narwhal_api_key: key.value.trim() } : {}),
            },
            'PATCH',
          );
        } finally {
          key.value = '';
        }
        announce('部署设置已保存。');
        refresh();
      },
    );
  }
  function logPanel(page) {
    const instance = select([['', '全部实例']]);
    const source = select([
      ['', '全部来源'],
      ['plugin', '插件'],
      ['remote', '远端'],
    ]);
    const level = select([
      ['', '全部等级'],
      ['debug', 'debug'],
      ['info', 'info'],
      ['warn', 'warn'],
      ['error', 'error'],
    ]);
    const since = input('', { type: 'datetime-local' }),
      until = input('', { type: 'datetime-local' });
    const result = stack(),
      meta = hint('请选择实例以导出或设置 Debug。');
    const output = el('pre', {}, '尚未读取日志。');
    let cursor,
      lastFilters,
      instances = [];
    const filters = () => ({
      instance_id: instance.value,
      source: source.value.trim(),
      level: level.value,
      since: since.value ? Math.floor(new Date(since.value).getTime() / 1000) : '',
      until: until.value ? Math.floor(new Date(until.value).getTime() / 1000) : '',
    });
    const update = latest(
      result,
      (more, query) => get('logs', { ...query, before: more ? cursor : undefined }),
      (d, more, query) => {
        cursor = d.next_before;
        lastFilters = query;
        const selected = instance.value;
        instances = d.instances || [];
        K.clear(
          instance,
          el('option', { value: '' }, '全部实例'),
          instances.map((i) =>
            el(
              'option',
              { value: i.id },
              `${i.name} · ${endpoint(i.address, i.port)}${i.ended_at ? '（归档）' : ''}`,
            ),
          ),
        );
        instance.value = instances.some((i) => String(i.id) === selected) ? selected : '';
        const text = (d.logs || [])
          .map(
            (l) =>
              `${fmt.datetime(l.created_at)} [${l.source}/${l.level}] ${l.instance_id || ''}\n${l.message}`,
          )
          .join('\n\n');
        output.textContent =
          more && text
            ? `${output.textContent}\n\n${text}`
            : more
              ? output.textContent
              : text || '暂无日志';
        moreBtn.disabled = !cursor;
        debugInfo();
      },
    );
    const search = () => {
      moreBtn.disabled = true;
      void update(false, filters());
    };
    const moreBtn = btn('加载更早日志', () => update(true, lastFilters), '', { disabled: true });
    const debug = btn(
      '开启 Debug',
      () =>
        load(debug, async () => {
          const item = instances.find((i) => String(i.id) === instance.value);
          if (!item) return;
          const enabled = Number(item.debug_until || 0) <= Date.now() / 1000;
          const d = await api('debug', { instance_id: item.id, enabled });
          item.debug_until = d.debug_until;
          debugInfo();
        }),
      '',
      { disabled: true },
    );
    const exportBtn = btn(
      '导出脱敏日志',
      () =>
        load(exportBtn, async () => {
          if (!instance.value) return;
          const d = await api('logs/export', { instance_id: instance.value });
          K.download('server-manager-logs.json', json(d));
        }),
      '',
      { disabled: true },
    );
    function debugInfo() {
      const i = instances.find((x) => String(x.id) === instance.value);
      const active = i?.debug_until > Date.now() / 1000;
      meta.textContent = i
        ? `${i.ended_at ? '归档实例' : '当前实例'} · ${active ? 'Debug 至 ' + fmt.datetime(i.debug_until) : 'Debug 已关闭'}`
        : '请选择实例以导出或设置 Debug。';
      debug.textContent = i?.ended_at
        ? active
          ? '关闭导出授权'
          : '授权导出归档日志'
        : active
          ? '关闭 Debug'
          : '开启 Debug';
      debug.disabled = !i;
      exportBtn.disabled = !active;
    }
    instance.addEventListener('change', () => {
      debugInfo();
      search();
    });
    result.append(output);
    page.addEventListener('sm:mounted', search, { once: true });
    return card(
      '脱敏日志',
      stack(
        grid(
          field('实例', instance),
          field('日志来源', source),
          field('日志等级', level),
          field('起始时间', since),
          field('结束时间', until),
        ),
        actions(btn('查询日志', search), moreBtn, debug, exportBtn),
        meta,
        result,
      ),
    );
  }
  const pendingStates = ['queued', 'running', 'waiting', 'needs_review'];
  async function pendingCount() {
    const rows = await Promise.all(pendingStates.map((state) => get('operations', { state })));
    return rows.reduce((sum, d) => sum + Number(d.total || 0), 0);
  }
  async function settingsPage(body, title, desc, refresh) {
    const [s, d, o, count] = await Promise.all([
      get('control-settings'),
      get('diagnostics'),
      get('operations'),
      pendingCount(),
    ]);
    const metric = grid(
      stat('待处理任务数', count, '含待对账与人工复核', 'lead'),
      stat('待人工复核', show(d.needs_review_count), null, 'warn'),
    );
    const update = latest(metric, pendingCount, (n) => {
      metric.querySelector('.lead strong').textContent = n;
    });
    const groupNames = (s.groups || [])
      .filter((g) => (s.default_group_ids || []).some((value) => String(value) === String(g.id)))
      .map((g) => g.name);
    body.append(
      pageHead(title, desc),
      metric,
      card(
        '部署与云凭据',
        stack(
          grid(
            stat('面板 API 地址', s.panel_url || '未设置'),
            stat('云凭据', s.narwhal?.configured ? '已保存' : '未配置'),
            stat('独角鲸离线自动重启', s.narwhal_auto_restart === false ? '已关闭' : '已开启'),
          ),
          hint(`默认权限组：${groupNames.join('、') || '未设置'}。只影响以后创建的节点。`),
        ),
        btn('修改设置', () => settingsEditor(s, refresh), 'primary'),
      ),
      operationPanel(o, update),
      card(
        '运行诊断',
        grid(
          stat('插件版本', show(d.version)),
          stat('本插件测试基线', d.built_for || d.commit || '—'),
          stat('PHP', show(d.php)),
          stat('最近任务检查', fmt.datetime(d.worker_last_tick)),
          stat('最近 IP 检查', fmt.datetime(d.poll_last_tick)),
        ),
        btn('导出诊断', () => K.download('server-manager-diagnostics.json', json(d))),
      ),
      logPanel(body),
    );
  }
  const pages = {
    locations: view('节点部署', '按位置部署节点、管理服务器和更换承载机。', locationsPage),
    carriers: {
      ...view('全部承载机', '按来源和角色查找各位置的服务器。', carriersPage),
      parent: 'locations',
    },
    templates: view(
      '部署模板',
      '管理节点组合和 Xboard-Node 运行参数，模板修改不覆盖已部署节点。',
      templatesPage,
    ),
    certificates: view(
      '节点证书',
      '登记 XBoard 容器内的证书文件，管理节点关联。',
      certificatesPage,
    ),
    settings: view('设置与诊断', '设置默认权限组和云凭据，查看任务与脱敏日志。', settingsPage),
  };
  const router = K.router({ nav, main, pages, fallback: 'locations' });
  // Do not render any admin data until the existing same-origin administrator session is checked.
  let ready = false;
  async function start() {
    K.clear(main, hint('正在检查管理员登录…'));
    try {
      const session = await get('session');
      header.querySelector('.version').textContent = session.version ? `v${session.version}` : '';
      ready = true;
      nav.hidden = false;
      void router.go();
    } catch (error) {
      K.clear(
        main,
        K.gate({
          title: error.status === 401 ? '需要管理员登录' : '无法加载管理控制台',
          message: explain(error),
          onAction: start,
        }),
      );
    }
  }
  for (const page of Object.values(pages)) {
    const render = page.render;
    page.render = (root) => {
      if (ready) render(root);
    };
  }
  void start();
})();
