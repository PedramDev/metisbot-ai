'use strict';
// 2.3.6: assets/widget-boot.js adds the MetisBot loader only after the page's load event, so the page never waits for MetisBot.
const fs = require('fs');
const vm = require('vm');
const path = require('path');
const source = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'widget-boot.js'), 'utf8');
let tests = 0, passed = 0, failed = 0, assertions = 0;
function assert(cond, msg) { assertions++; if (!cond) throw new Error(msg || 'assertion failed'); }
function same(a, b, msg) { assert(a === b, (msg ? msg + ' | ' : '') + `expected=${JSON.stringify(a)} actual=${JSON.stringify(b)}`); }
async function test(name, fn) { tests++; try { await fn(); passed++; console.log('PASS | ' + name); } catch (e) { failed++; console.log('FAIL | ' + name + ' | ' + e.message); } }

const LOADER = 'https://metisbot.ir/Widget/download/LoaderV3.js?apiKey=PUBLIC&ver=2.3.6-abc';
function element(tag, attrs = {}) {
  return {
    tagName: tag.toUpperCase(), attrs: { ...attrs }, children: [], async: false, src: '', id: '',
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    appendChild(c) { this.children.push(c); return c; }
  };
}
function page(opts = {}) {
  const listeners = {};
  const body = element('body');
  const created = [];
  const boot = opts.boot === null ? null : element('script', opts.boot || { 'data-metisbot-loader': LOADER });
  const document = {
    readyState: opts.readyState || 'interactive',
    currentScript: boot,
    body: opts.noBody ? null : body,
    documentElement: element('html'),
    createElement(tag) { const e = element(tag); created.push(e); return e; },
    getElementById(id) { return [...body.children, ...document.documentElement.children].find(c => c.id === id) || null; }
  };
  const window = { addEventListener(type, fn) { (listeners[type] ||= []).push(fn); } };
  vm.runInNewContext(source, { window, document });
  return { listeners, body, created, document, boot, fireLoad() { (listeners.load || []).forEach(fn => fn()); } };
}

(async () => {
  await test('nothing is added before the page has loaded; on load the loader is added once, async, at the given URL', async () => {
    const p = page();
    same(0, p.created.length, 'no script while the page is still loading');
    same(1, (p.listeners.load || []).length, 'waits for the window load event');
    p.fireLoad();
    same(1, p.body.children.length);
    const s = p.body.children[0];
    same('SCRIPT', s.tagName); same(LOADER, s.src); same(true, s.async); same('metisbot-ai-widget-loader-v3', s.id);
    p.fireLoad();
    same(1, p.body.children.length, 'a second load event adds nothing');
  });
  await test('a page that has already loaded (late insertion) adds the loader at once', async () => {
    const p = page({ readyState: 'complete' });
    same(1, p.body.children.length); same(undefined, p.listeners.load);
  });
  await test('the WooCommerce cart hints, the page context (2.4.1) and the optimizer exclusions are copied to the loader tag', async () => {
    const attrs = {
      'data-metisbot-loader': LOADER,
      'data-metisbot-store-api': 'https://shop.example/wp-json/wc/store/v1', 'data-metisbot-cart-url': 'https://shop.example/cart/',
      'data-metisbot-checkout-url': 'https://shop.example/checkout/', 'data-metisbot-page-type': 'cart', 'data-metisbot-product-id': '4321', 'data-metisbot-page-language': 'pt-br',
      'data-cfasync': 'false', 'data-no-optimize': '1',
      'data-no-defer': '1', 'data-no-minify': '1', 'data-litespeed-no-optimize': '1', 'data-nowprocket': '1', 'data-other': 'x'
    };
    const p = page({ boot: attrs, readyState: 'complete' });
    const s = p.body.children[0];
    for (const k of Object.keys(attrs)) {
      if (k === 'data-metisbot-loader' || k === 'data-other') same(null, s.getAttribute(k), k + ' is not copied');
      else same(attrs[k], s.getAttribute(k), k);
    }
  });
  await test('no loader URL, a non-web URL or no current script: nothing is added', async () => {
    for (const boot of [{}, { 'data-metisbot-loader': '' }, { 'data-metisbot-loader': 'javascript:alert(1)' }, { 'data-metisbot-loader': '//metisbot.ir/x.js' }, null]) {
      const p = page({ boot, readyState: 'complete' });
      same(0, p.body.children.length, JSON.stringify(boot));
    }
  });
  await test('a loader already on the page (the old tag from a cached page) is not added twice', async () => {
    const p = page({ readyState: 'interactive' });
    const old = element('script'); old.id = 'metisbot-ai-widget-loader-v3'; p.body.children.push(old);
    p.fireLoad();
    same(1, p.body.children.length);
  });
  await test('no body yet: the loader goes to the document element', async () => {
    const p = page({ readyState: 'complete', noBody: true });
    same(1, p.document.documentElement.children.length);
  });
  await test('the boot file never writes to the console, uses no eval and no inline HTML', async () => {
    assert(!/console\./.test(source), 'no console'); assert(!/eval\(|new Function|innerHTML|document\.write/.test(source), 'no eval / HTML');
  });
  console.log('=== SUMMARY ===');console.log(`tests=${tests} pass=${passed} fail=${failed} assertions=${assertions}`);console.log(failed?'RESULT=FAIL':'RESULT=PASS');process.exit(failed?1:0);
})();
