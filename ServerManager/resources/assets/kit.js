/* XBoard plugin console kit — shared by FriendInvite, ServerManager and ExternalNodeBridge.
   Source of truth: xboard-plugins workspace `shared/console-kit/`; plugin copies are synced by
   `scripts/sync-kit.sh` and must stay byte-identical. Classic script: defines window.Kit. */
(function () {
  'use strict';

  const THEME_KEY = 'xboard-plugin-console-theme';
  const THEMES = ['system', 'light', 'dark'];
  const THEME_LABEL = { system: '跟随系统', light: '浅色', dark: '深色' };

  const ICONS = {
    refresh: 'M20 11a8 8 0 0 0-14.9-3.9M4 5v3.5h3.5M4 13a8 8 0 0 0 14.9 3.9M20 19v-3.5h-3.5',
    edit: 'M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4',
    plus: 'M12 5v14M5 12h14',
    trash: 'M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12',
    info: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 11v5M12 8h.01',
    warn: 'M12 4 3 20h18L12 4zM12 10v4M12 17h.01',
    check: 'M5 12.5 10 17l9-10',
    close: 'M6 6l12 12M18 6 6 18',
    copy: 'M9 9h10v10H9zM5 15V5h10',
    download: 'M12 4v11M7 10l5 5 5-5M5 20h14',
    external: 'M14 5h5v5M19 5l-8 8M18 14v5H5V6h5',
    lock: 'M7 11V8a5 5 0 0 1 10 0v3M6 11h12v9H6z',
    server: 'M4 5h16v6H4zM4 13h16v6H4zM8 8h.01M8 16h.01',
    link: 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1',
    user: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 20a8 8 0 0 1 16 0',
    send: 'M4 12 20 4l-6 16-3-7-7-1z',
  };

  function svg(name, cls) {
    const ns = 'http://www.w3.org/2000/svg';
    const el = document.createElementNS(ns, 'svg');
    el.setAttribute('viewBox', '0 0 24 24');
    el.setAttribute('aria-hidden', 'true');
    el.setAttribute('class', cls || 'icon');
    if (name === 'theme') {
      const c = document.createElementNS(ns, 'circle');
      c.setAttribute('cx', '12');
      c.setAttribute('cy', '12');
      c.setAttribute('r', '8');
      const p = document.createElementNS(ns, 'path');
      p.setAttribute('class', 'fill');
      p.setAttribute('d', 'M12 4a8 8 0 0 1 0 16z');
      el.append(c, p);
      return el;
    }
    const p = document.createElementNS(ns, 'path');
    p.setAttribute('d', ICONS[name] || ICONS.info);
    el.append(p);
    return el;
  }

  /** Small safe DOM builder: strings become text nodes, never HTML. */
  function el(tag, attrs, ...children) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs || {})) {
      if (value === null || value === undefined || value === false) continue;
      if (key === 'class') node.className = value;
      else if (key === 'dataset') Object.assign(node.dataset, value);
      else if (key.startsWith('on') && typeof value === 'function')
        node.addEventListener(key.slice(2), value);
      else if (key === 'value') node.value = value;
      else if (key === 'checked') node.checked = !!value;
      else if (value === true) node.setAttribute(key, '');
      else node.setAttribute(key, String(value));
    }
    append(node, children);
    return node;
  }

  function append(node, children) {
    for (const child of children.flat(Infinity)) {
      if (child === null || child === undefined || child === false) continue;
      node.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
    return node;
  }

  function clear(node, ...children) {
    node.replaceChildren();
    return append(node, children);
  }

  // Theme: system / light / dark, shared by every plugin console on this origin.
  function storedTheme() {
    try {
      const value = localStorage.getItem(THEME_KEY);
      return THEMES.includes(value) ? value : 'system';
    } catch {
      return 'system';
    }
  }
  function applyTheme(mode) {
    const dark =
      mode === 'dark' || (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    for (const button of document.querySelectorAll('[data-kit-theme]')) {
      const label = button.querySelector('span');
      if (label) label.textContent = THEME_LABEL[mode];
      button.setAttribute('aria-label', '切换主题（当前：' + THEME_LABEL[mode] + '）');
    }
  }
  function initTheme() {
    applyTheme(storedTheme());
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () =>
      applyTheme(storedTheme()),
    );
    window.addEventListener('storage', (event) => {
      if (event.key === THEME_KEY) applyTheme(storedTheme());
    });
  }
  function themeButton() {
    const button = el(
      'button',
      { class: 'quiet', type: 'button', 'data-kit-theme': true },
      svg('theme'),
      el('span', {}, ''),
    );
    button.addEventListener('click', () => {
      const next = THEMES[(THEMES.indexOf(storedTheme()) + 1) % THEMES.length];
      try {
        localStorage.setItem(THEME_KEY, next);
      } catch {
        /* private mode: apply for this page only */
      }
      applyTheme(next);
    });
    queueMicrotask(() => applyTheme(storedTheme()));
    return button;
  }

  // XBoard stores the administrator token in localStorage on the same origin.
  function token() {
    try {
      const value = JSON.parse(localStorage.getItem('XBOARD_ACCESS_TOKEN'));
      return typeof value === 'string' ? value : value?.value || '';
    } catch {
      return '';
    }
  }

  class ApiError extends Error {
    constructor(status, code, body) {
      super(code || 'HTTP_' + status);
      this.status = status;
      this.code = code || 'HTTP_' + status;
      this.body = body || {};
    }
  }

  /** JSON API call. GET when body is undefined, otherwise POST JSON. */
  async function api(base, path, body, options) {
    const auth = token();
    if (!auth) throw new ApiError(401, 'NOT_SIGNED_IN');
    let response;
    try {
      response = await fetch(base + path, {
        method: options?.method || (body === undefined ? 'GET' : 'POST'),
        headers: {
          Accept: 'application/json',
          Authorization: auth,
          ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        credentials: 'same-origin',
        cache: 'no-store',
      });
    } catch {
      throw new ApiError(0, 'NETWORK_ERROR');
    }
    let data = {};
    const text = await response.text();
    try {
      data = text ? JSON.parse(text) : {};
    } catch {
      data = { raw: text.slice(0, 200) };
    }
    if (!response.ok) {
      const code =
        data.error ||
        (response.status === 401
          ? 'NOT_SIGNED_IN'
          : response.status === 403
            ? 'FORBIDDEN'
            : data.message
              ? 'VALIDATION_FAILED'
              : '');
      throw new ApiError(response.status, code, data);
    }
    return data;
  }

  // Toasts
  function toast(message, kind) {
    let box = document.querySelector('.kit-toasts');
    if (!box) {
      box = el('div', {
        class: 'kit-toasts',
        role: 'status',
        'aria-live': 'polite',
      });
      document.body.append(box);
    }
    const item = el('div', { class: 'kit-toast ' + (kind || '') }, message);
    box.append(item);
    setTimeout(() => item.remove(), kind === 'bad' ? 7000 : 3500);
  }

  /** Confirmation dialog. Resolves true when confirmed. */
  function confirmDialog({ title, message, confirmText, danger, detail }) {
    return new Promise((resolve) => {
      const dialog = el('dialog', {});
      const ok = el(
        'button',
        {
          class: danger ? 'primary danger-fill' : 'primary',
          type: 'submit',
          value: 'ok',
        },
        confirmText || '确定',
      );
      const form = el(
        'form',
        { method: 'dialog' },
        el('h2', {}, title || '确认操作'),
        message ? el('p', {}, message) : null,
        detail ? el('p', { class: 'subtle' }, detail) : null,
        el(
          'div',
          { class: 'dialog-actions' },
          el('button', { type: 'submit', value: 'cancel' }, '取消'),
          ok,
        ),
      );
      dialog.append(form);
      dialog.addEventListener('close', () => {
        resolve(dialog.returnValue === 'ok');
        dialog.remove();
      });
      document.body.append(dialog);
      dialog.showModal();
      ok.focus();
    });
  }

  /** Modal dialog with arbitrary content; returns { dialog, close }. */
  function modal({ title, content, actions, wide, onClose }) {
    const dialog = el('dialog', { class: wide ? 'wide' : '' });
    const body = el(
      'div',
      { class: 'dialog-body' },
      el(
        'div',
        { class: 'heading' },
        el('h2', {}, title || ''),
        el(
          'button',
          {
            class: 'quiet',
            type: 'button',
            'aria-label': '关闭',
            onclick: () => dialog.close(),
          },
          svg('close'),
        ),
      ),
      content,
      actions ? el('div', { class: 'dialog-actions' }, actions) : null,
    );
    dialog.append(body);
    dialog.addEventListener('close', () => {
      onClose?.();
      dialog.remove();
    });
    document.body.append(dialog);
    dialog.showModal();
    return { dialog, close: () => dialog.close() };
  }

  // Formatting
  function pad(n) {
    return String(n).padStart(2, '0');
  }
  function datetime(ts) {
    if (!ts) return '—';
    const d = new Date(ts * 1000);
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
  }
  function date(ts) {
    if (!ts) return '—';
    const d = new Date(ts * 1000);
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }
  function relative(ts) {
    if (!ts) return '—';
    const diff = Math.round(Date.now() / 1000 - ts);
    const abs = Math.abs(diff);
    const suffix = diff >= 0 ? '前' : '后';
    if (abs < 45) return diff >= 0 ? '刚刚' : '即将';
    if (abs < 3600) return Math.round(abs / 60) + ' 分钟' + suffix;
    if (abs < 86400) return Math.round(abs / 3600) + ' 小时' + suffix;
    if (abs < 86400 * 45) return Math.round(abs / 86400) + ' 天' + suffix;
    return date(ts);
  }
  function bytes(value) {
    if (value === null || value === undefined || value === '') return '—';
    let n = Number(value);
    const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    let i = 0;
    while (Math.abs(n) >= 1024 && i < units.length - 1) {
      n /= 1024;
      i++;
    }
    return (i === 0 ? n : n.toFixed(n >= 100 ? 0 : 1)) + ' ' + units[i];
  }

  async function copy(text) {
    try {
      await navigator.clipboard.writeText(text);
      toast('已复制', 'ok');
      return true;
    } catch {
      const area = el('textarea', {
        readonly: true,
        style: 'position:fixed;opacity:0',
      });
      area.value = text;
      document.body.append(area);
      area.select();
      const ok = document.execCommand('copy');
      area.remove();
      toast(ok ? '已复制' : '复制失败，请手动选择复制', ok ? 'ok' : 'bad');
      return ok;
    }
  }

  function download(filename, text, type) {
    const blob = new Blob([text], { type: type || 'application/json' });
    const url = URL.createObjectURL(blob);
    const link = el('a', { href: url, download: filename });
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  /** Hash router: pages = { id: { title, render(container) } }. */
  function router({ nav, main, pages, fallback }) {
    const links = new Map();
    for (const [id, page] of Object.entries(pages)) {
      if (page.parent) continue;
      const link = el('a', { href: '#' + id }, page.title);
      links.set(id, link);
      nav.append(link);
    }
    async function go() {
      const id = location.hash.slice(1) in pages ? location.hash.slice(1) : fallback;
      for (const [key, link] of links) {
        if (key === (pages[id].parent || id)) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
      }
      clear(main);
      try {
        await pages[id].render(main);
      } catch (error) {
        main.append(errorBanner(error));
      }
    }
    window.addEventListener('hashchange', go);
    return { go, refresh: go };
  }

  function banner(kind, ...content) {
    return el(
      'div',
      { class: 'banner ' + (kind || '') },
      svg(kind === 'warn' || kind === 'bad' ? 'warn' : 'info'),
      el('div', {}, content),
    );
  }

  function errorBanner(error, messages) {
    const text = (messages && messages[error?.code]) || error?.message || String(error);
    const trace = error?.body?.trace ? '（诊断编号 ' + error.body.trace + '）' : '';
    return banner('bad', text + trace);
  }

  function header({ title, version, iconPath, nav, extra }) {
    const brandIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    brandIcon.setAttribute('viewBox', '0 0 24 24');
    brandIcon.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', iconPath || ICONS.link);
    brandIcon.append(path);
    return el(
      'header',
      { class: 'kit-header' },
      el(
        'div',
        { class: 'kit-brand' },
        brandIcon,
        el('h1', {}, title),
        version ? el('span', { class: 'version' }, 'v' + version) : null,
      ),
      nav,
      el('div', { class: 'spacer' }),
      extra,
      themeButton(),
    );
  }

  // kind: '' | 'ok' | 'warn' | 'bad' | 'lead' — colors the number so the eye lands on what matters.
  function stat(label, value, hint, kind) {
    return el(
      'div',
      { class: 'stat' + (kind ? ' ' + kind : '') },
      el('div', { class: 'label' }, label),
      el('strong', {}, value),
      hint ? el('div', { class: 'hint' }, hint) : null,
    );
  }

  // Page title row: one bold title, one sentence of purpose, optional primary actions on the right.
  function pageHead(title, description, actions) {
    return el(
      'div',
      { class: 'page-head' },
      el(
        'div',
        {},
        el('h2', { class: 'page-title' }, title),
        description ? el('p', { class: 'page-desc' }, description) : null,
      ),
      actions ? el('div', { class: 'actions' }, actions) : null,
    );
  }

  function status(kind, text) {
    return el('span', { class: 'status ' + (kind || '') }, text);
  }

  function field(label, control, help, cls) {
    return el(
      'label',
      { class: 'field ' + (cls || '') },
      el('span', {}, label),
      control,
      help ? el('span', { class: 'help' }, help) : null,
    );
  }

  function toggle(label, checked, attrs) {
    return el(
      'label',
      { class: 'switch' },
      el('input', { type: 'checkbox', checked, ...(attrs || {}) }),
      el('span', {}, label),
    );
  }

  function table(columns, rows, empty) {
    if (!rows.length) return el('div', { class: 'empty' }, empty || '暂无数据');
    return el(
      'div',
      { class: 'table-wrap' },
      el(
        'table',
        {},
        el(
          'thead',
          {},
          el(
            'tr',
            {},
            columns.map((c) => el('th', { class: c.num ? 'num' : '' }, c.label)),
          ),
        ),
        el(
          'tbody',
          {},
          rows.map((row) =>
            el(
              'tr',
              {},
              columns.map((c) => el('td', { class: c.num ? 'num' : '' }, c.render(row))),
            ),
          ),
        ),
      ),
    );
  }

  function gate({ title, message, actionText, onAction }) {
    return el(
      'div',
      { class: 'kit-gate' },
      el(
        'div',
        { class: 'card' },
        svg('lock', 'icon'),
        el('h2', {}, title),
        el('p', { class: 'subtle' }, message),
        onAction
          ? el(
              'button',
              { class: 'primary', type: 'button', onclick: onAction },
              actionText || '重新检查',
            )
          : null,
      ),
    );
  }

  initTheme();

  window.Kit = {
    el,
    append,
    clear,
    svg,
    api,
    ApiError,
    token,
    toast,
    confirm: confirmDialog,
    modal,
    router,
    banner,
    errorBanner,
    header,
    stat,
    pageHead,
    status,
    field,
    toggle,
    table,
    gate,
    copy,
    download,
    fmt: { datetime, date, relative, bytes },
  };
})();
