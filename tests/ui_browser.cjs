'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');
const { read, mock, response, url, token, machineA, rebind } = require('./ui_dom.cjs');

(async () => {
  const quotePath = 'providers/narwhal/plans/plan-a/quote';
  let returning = false;
  const api = mock(({ action, method, body }) => {
    if (returning && action === 'locations/loc-a' && method === 'GET') return response(rebind);
    return action === quotePath && method === 'POST'
      ? response({
          quote: {
            coupon_code: body.coupon_code,
            original_price: '1.20',
            price: '0.90',
            currency: 'USD',
            allow_full_refund: true,
          },
        })
      : null;
  });
  const portable = process.env.SM_CHROMIUM_MODULE ? require(process.env.SM_CHROMIUM_MODULE) : null;
  const browser = await chromium.launch(
    portable
      ? {
          executablePath: process.env.SM_CHROMIUM_EXECUTABLE || (await portable.executablePath()),
          args: portable.args,
        }
      : { executablePath: process.env.SM_CHROMIUM_EXECUTABLE },
  );
  const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
  page.setDefaultTimeout(7000);
  const errors = [];
  try {
    page.on('pageerror', (error) => errors.push(error.message));
    await page.addInitScript(
      (value) => localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value })),
      token,
    );
    await page.route('**/*', async (route) => {
      const req = route.request(),
        target = new URL(req.url());
      if (target.origin !== new URL(url).origin) return route.abort();
      const asset = target.pathname.split('/').pop();
      if (['console.html', 'kit.css', 'console.css', 'kit.js', 'console.js'].includes(asset)) {
        return route.fulfill({
          contentType: asset.endsWith('.html')
            ? 'text/html; charset=utf-8'
            : asset.endsWith('.css')
              ? 'text/css'
              : 'application/javascript',
          body: read(asset),
        });
      }
      if (!target.pathname.startsWith('/api/')) return route.abort();
      const { status, data } = await api.request(
        target.href,
        req.method(),
        req.headers().authorization,
        req.postData() && req.postDataJSON(),
      );
      return route.fulfill({ status, json: data });
    });
    await page.goto(url);
    await page.getByRole('heading', { name: '节点部署', exact: true }).waitFor();
    await page.locator('.stat.lead').waitFor();
    assert.equal(await page.getByRole('group', { name: '容器负载摘要' }).count(), 0);
    const noOverflow = () =>
      page.evaluate(() =>
        [
          document.documentElement,
          ...document.querySelectorAll(
            'dialog[open], dialog[open] .dialog-body, dialog[open] .sm-catalog-columns',
          ),
        ]
          .filter((node) => node.clientWidth)
          .every((node) => node.scrollWidth <= node.clientWidth + 1),
      );
    assert.ok(await noOverflow());
    const create = page.getByRole('button', { name: '部署节点' });
    await create.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: '部署节点' });
    await dialog.waitFor();
    await dialog.getByLabel('位置名称').fill('合成位置');
    const runtime = dialog.getByLabel('Xboard-Node 运行模板', { exact: true });
    assert.equal(await runtime.inputValue(), 'low64');
    await runtime.selectOption('custom-xray');
    await dialog.getByLabel('承载来源').selectOption('narwhal');
    const choice = (name) => dialog.getByRole('button', { name, exact: true });
    const regionChoice = choice('选择地区 JP');
    const machineChoice = choice('选择母机 合成母机');
    const planChoice = choice('选择套餐 经济实例');
    await regionChoice.click();
    assert.equal(await regionChoice.isVisible(), false);
    assert.ok(await machineChoice.isVisible());
    assert.ok(await noOverflow());
    await choice('返回地区').click();
    assert.ok(await regionChoice.isVisible());
    await regionChoice.click();
    await machineChoice.click();
    assert.equal(await machineChoice.isVisible(), false);
    assert.ok(await planChoice.isVisible());
    assert.ok(await choice('选择套餐 售罄实例').isDisabled());
    await choice('返回母机').click();
    assert.ok(await machineChoice.isVisible());
    assert.equal(await planChoice.isVisible(), false);
    await machineChoice.click();
    await planChoice.click();
    assert.equal(await planChoice.getAttribute('aria-pressed'), 'true');
    await dialog.getByText('样例组合', { exact: true }).click();
    assert.ok(await dialog.getByLabel('样例组合', { exact: true }).isChecked());
    await dialog.getByRole('cell', { name: '合成位置A', exact: true }).waitFor();
    assert.equal(await dialog.getByLabel('节点名（可选）').count(), 0);
    await dialog.getByRole('button', { name: '购买套餐并部署' }).waitFor();
    for (const width of [320, 390, 1100]) {
      await page.setViewportSize({ width, height: 844 });
      assert.equal(await regionChoice.isVisible(), width > 390);
      assert.equal(await machineChoice.isVisible(), width > 390);
      assert.ok(await planChoice.isVisible());
      for (const input of await dialog.getByRole('checkbox').all()) {
        const aligned = await input.evaluate((node) => {
          const box = node.getBoundingClientRect();
          const text = node.labels[0].querySelector('span').getBoundingClientRect();
          return (
            text.left >= box.right &&
            text.left - box.right <= 12 &&
            Math.abs(box.top + box.height / 2 - text.top - text.height / 2) < 2
          );
        });
        assert.ok(aligned, '勾选框与文字对齐 ' + width);
      }
      assert.ok(
        await dialog
          .locator('fieldset')
          .evaluateAll((groups) =>
            groups.every((group) => getComputedStyle(group).borderLeftWidth === '0px'),
          ),
      );
      assert.ok(await noOverflow());
      if (process.env.SM_MARKET_SCREENSHOTS && width !== 320) {
        await dialog
          .locator('.sm-catalog')
          .evaluate((node) => node.scrollIntoView({ block: 'start' }));
        await page.screenshot({
          path: path.join(
            process.env.SM_MARKET_SCREENSHOTS,
            width === 390 ? 'market-mobile.png' : 'market-desktop.png',
          ),
        });
      }
    }
    await page.setViewportSize({ width: 390, height: 844 });
    assert.deepEqual(
      api.calls.filter((c) => c.method === 'POST').map((c) => c.action),
      ['node-plans/preview'],
    );
    assert.match(await dialog.locator('.sm-quote').textContent(), /合成母机.*经济实例.*1\.20 USD/);
    const coupon = dialog.getByLabel('优惠码（可选）');
    const purchase = choice('购买套餐并部署');
    await coupon.fill('SAVE');
    assert.ok(await purchase.isDisabled());
    await coupon.press('Enter');
    assert.equal(api.calls.filter((c) => c.action === quotePath).length, 0);
    await choice('核对优惠报价').click();
    await dialog.getByText('原价 1.20 USD · 优惠后应付 0.90 USD').waitFor();
    assert.ok(await purchase.isEnabled());
    assert.ok(await noOverflow());
    assert.match(await planChoice.locator('..').textContent(), /支持早期全额退款/);
    assert.equal(
      api.calls.some((call) => call.action.includes('speedtest')),
      false,
    );
    await dialog.getByText('探针测速', { exact: true }).click();
    const probe = dialog.getByLabel('东京探针', { exact: true });
    await probe.check();
    await choice('开始测速').click();
    await dialog.getByRole('heading', { name: '探针到母机' }).waitFor();
    assert.match(await dialog.locator('details[open]').textContent(), /23 ms.*丢包 0%/);
    assert.ok(await noOverflow());
    await page.keyboard.press('Escape');
    await page.locator('dialog').waitFor({ state: 'detached' });
    assert.ok(await create.evaluate((button) => document.activeElement === button));
    assert.deepEqual(
      api.calls.filter((c) => c.method === 'POST').map((c) => c.action),
      ['node-plans/preview', quotePath, `providers/narwhal/machines/${machineA}/test-speed`],
    );
    const expand = page.getByRole('button', { name: '更多操作', exact: true });
    await expand.focus();
    await page.keyboard.press('Enter');
    const region = page.getByRole('region', { name: '样例位置 <img>的位置操作' });
    await region.getByRole('button', { name: '更换服务器' }).waitFor();
    await region.getByRole('button', { name: '编辑 SSH 配置' }).waitFor();
    assert.ok(await noOverflow());
    await region.getByRole('button', { name: '更换服务器' }).click();
    const replace = page.getByRole('dialog', { name: '更换服务器' });
    assert.equal(await replace.getByLabel('部署节点模板', { exact: true }).inputValue(), 'keep');
    await replace.getByLabel('部署节点模板', { exact: true }).selectOption('replace');
    await replace.getByLabel('样例组合', { exact: true }).uncheck();
    await replace.getByLabel('备用组合', { exact: true }).check();
    await replace.getByLabel('备用条目', { exact: true }).uncheck();
    const nextNode = replace.locator('.sm-node-preview tr').filter({ hasText: '样例位置 <img>C' });
    await nextNode.getByRole('cell', { name: 'trojan', exact: true }).waitFor();
    await nextNode.getByRole('cell', { name: '新建并启用', exact: true }).waitFor();
    assert.match(
      await replace
        .getByLabel('Xboard-Node 运行模板', { exact: true })
        .locator('option:checked')
        .textContent(),
      /沿用当前 · 自定义 Xray/,
    );
    assert.ok(await noOverflow());
    await replace.getByLabel('部署节点模板', { exact: true }).selectOption('keep');
    assert.equal(await nextNode.isVisible(), false);
    await replace.getByLabel('承载来源').selectOption('narwhal');
    for (const name of ['选择地区 JP', '选择母机 备用母机', '选择套餐 流量不限实例'])
      await replace.getByRole('button', { name, exact: true }).click();
    assert.match(
      await replace.locator('.sm-quote').textContent(),
      /备用母机.*流量不限实例.*2\.75 USD/,
    );
    await replace.getByText(/当前 Go 软内存目标 256MiB 已达到或超过套餐标称内存 128 MB/).waitFor();
    assert.equal(
      await replace.getByLabel('Xboard-Node 运行模板', { exact: true }).inputValue(),
      '__keep__',
    );
    await replace.getByRole('button', { name: '使用建议档 · 128 MiB · 轻量' }).click();
    assert.equal(
      await replace.getByLabel('Xboard-Node 运行模板', { exact: true }).inputValue(),
      'light128',
    );
    assert.equal(await replace.getByLabel('部署节点模板', { exact: true }).inputValue(), 'keep');
    const detail = replace.locator('details.sm-long-description');
    assert.equal(await detail.locator('p').isVisible(), false);
    await detail.getByText('展开全文', { exact: true }).click();
    assert.ok(await detail.locator('p').isVisible());
    await detail.getByText('收起说明', { exact: true }).click();
    assert.equal(await detail.locator('p').isVisible(), false);
    assert.ok(await noOverflow());
    // Move focus after native dismissal but before the queued close handler runs.
    await expand.evaluate((button) => {
      document.addEventListener('close', () => button.focus(), { capture: true, once: true });
    });
    await page.keyboard.press('Escape');
    await page.locator('dialog').waitFor({ state: 'detached' });
    assert.ok(await expand.evaluate((button) => document.activeElement === button));
    assert.equal(
      api.calls.filter((c) => c.method === 'POST' && c.action.startsWith('locations')).length,
      0,
    );
    await page.keyboard.press('Space');
    await region.waitFor({ state: 'hidden' });
    assert.equal(await expand.getAttribute('aria-expanded'), 'false');
    assert.ok(await expand.evaluate((b) => document.activeElement === b));
    for (const title of ['全部承载机', '部署模板', '节点证书', '设置与诊断']) {
      await page.getByRole('link', { name: title, exact: true }).click();
      await page.getByRole('heading', { name: title, exact: true }).waitFor();
      await page.locator('.stat.lead').waitFor();
      assert.ok(await noOverflow(), title);
    }
    await page.getByRole('button', { name: '修改设置', exact: true }).click();
    const settings = page.getByRole('dialog', { name: '部署与云凭据' });
    const restart = settings.getByLabel('独角鲸离线自动重启', { exact: true });
    assert.ok(await restart.isChecked());
    await restart.uncheck();
    for (const width of [320, 1100]) {
      await page.setViewportSize({ width, height: 844 });
      assert.ok(await noOverflow());
    }
    await settings.getByRole('button', { name: '保存', exact: true }).click();
    await settings.waitFor({ state: 'hidden' });
    assert.equal(
      api.calls.find((c) => c.action === 'control-settings' && c.method === 'PATCH').body
        .narwhal_auto_restart,
      false,
    );
    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('link', { name: '节点部署', exact: true }).click();
    await page.getByRole('button', { name: '更多操作', exact: true }).click();
    await page.getByRole('button', { name: '更换部署节点模板', exact: true }).click();
    const template = page.getByRole('dialog', { name: '更换部署节点模板' });
    await template.getByLabel('样例组合', { exact: true }).uncheck();
    assert.equal(
      await template.getByRole('button', { name: '确认更换节点模板' }).isEnabled(),
      false,
    );
    await template.getByLabel('备用组合', { exact: true }).check();
    await template.getByRole('cell', { name: '旧节点 B', exact: true }).waitFor();
    await template.getByRole('cell', { name: '重新启用 · 隐藏', exact: true }).waitFor();
    await template.getByRole('cell', { name: '将停用并隐藏', exact: true }).waitFor();
    await template.getByRole('cell', { name: '手工节点 · 保留当前状态', exact: true }).waitFor();
    for (const width of [320, 1100]) {
      await page.setViewportSize({ width, height: 844 });
      assert.ok(await noOverflow());
    }
    const listRefresh = page.waitForResponse(
      (res) =>
        res.request().method() === 'GET' && new URL(res.url()).pathname.endsWith('/locations'),
    );
    await template.getByRole('button', { name: '确认更换节点模板' }).click();
    await listRefresh;
    await template.waitFor({ state: 'hidden' });
    const submitted = api.calls.filter(
      (c) => c.method === 'POST' && c.action === 'locations/loc-a/deploy',
    );
    assert.equal(submitted.length, 1);
    assert.deepEqual(submitted[0].body.node_plan, [
      {
        template_id: 'bundle-b',
        revision: 'rev-b',
        entries: [{ entry_id: 'entry-b' }, { entry_id: 'entry-c' }],
      },
    ]);
    assert.equal(submitted[0].body.node_plan_mode, 'replace');
    const summary = page.getByRole('group', { name: '容器负载摘要' });
    await summary.getByText(/压力 80\/100/).waitFor();
    await summary.getByText(/分数是高负载时段占比/).waitFor();
    await page.getByRole('button', { name: '更换运行模板', exact: true }).click();
    const direct = page.getByRole('dialog', { name: '更换运行模板', exact: true });
    await direct.getByText(/^容器实测内存上限 128 MiB/).waitFor();
    await direct
      .getByText(/当前 Go 软内存目标 256MiB 已达到或超过容器实测内存上限 128 MiB/)
      .waitFor();
    await direct.getByRole('button', { name: '使用建议档 · 128 MiB · 轻量' }).click();
    for (const width of [320, 1100]) {
      await page.setViewportSize({ width, height: 844 });
      assert.ok(await noOverflow());
    }
    await direct.getByRole('button', { name: '确认应用到当前承载机' }).click();
    await direct.waitFor({ state: 'hidden' });
    const applied = api.calls.filter((c) => c.action === 'locations/loc-a/runtime-profile');
    assert.equal(applied.length, 1);
    assert.deepEqual(applied[0].body.runtime_template, {
      id: 'light128',
      revision: 'light128-rev',
    });
    returning = true;
    await page.getByRole('link', { name: '全部承载机', exact: true }).click();
    await page.getByRole('heading', { name: '承载机清单', exact: true }).waitFor();
    await page.getByRole('button', { name: '切回旧机', exact: true }).click();
    const back = page.getByRole('dialog', { name: '切回旧机', exact: true });
    await back.getByRole('button', { name: '切回并保留当前机' }).waitFor();
    const remove = back.getByLabel('旧机接管后删除换下的云实例');
    const zero = back.getByLabel('可退金额为 0 时也永久删除该实例');
    assert.equal(await remove.isChecked(), false);
    assert.equal(await zero.count(), 0);
    for (const width of [320, 390, 1100]) {
      await page.setViewportSize({ width, height: 844 });
      await remove.check();
      assert.equal(await zero.isChecked(), false);
      await zero.check();
      await back.getByRole('button', { name: '切回，零退款也删除当前机' }).waitFor();
      assert.ok(await noOverflow());
      await remove.uncheck();
    }
    assert.equal(api.calls.filter((c) => c.action === 'locations/loc-a/switch').length, 0);
    await remove.check();
    await back.getByRole('button', { name: '切回，有退款才删除当前机' }).click();
    await back.waitFor({ state: 'hidden' });
    const switched = api.calls.filter((c) => c.action === 'locations/loc-a/switch');
    assert.equal(switched.length, 1);
    assert.deepEqual(switched[0].body.carrier, { source: 'retained', carrier_id: 'carrier-b' });
    assert.equal(switched[0].body.current_carrier_id, 'carrier-a');
    assert.equal(switched[0].body.retire_previous_cloud, true);
    assert.equal(switched[0].body.confirm_zero_refund, false);
    assert.deepEqual(errors, []);
  } catch (error) {
    if (errors.length) console.error('浏览器错误：', errors);
    throw error;
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
