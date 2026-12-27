const fs = require('fs');
const { JSDOM } = require('jsdom');
const code = fs.readFileSync(__dirname + '/../js/dist/forum.js', 'utf8');
let failures = 0;
function check(name, cond) { console.log((cond ? 'ok   ' : 'FAIL ') + name); if (!cond) failures++; }
const sleep = ms => new Promise(r => setTimeout(r, ms));
(async () => {
  const calls = [];
  let privacy = { enabled: true, is_dating: true, discussion_id: 48, visibility: 'certified',
    show_contact: false, contact: 'wx-test', can_edit: true, is_certified: true, logged_in: true };
  const dom = new JSDOM(`<!doctype html><html><head></head><body>
    <div class="DiscussionPage-stream"><div class="PostStream"><article>post</article></div></div>
    <div class="Composer">单身姻缘 发帖</div></body></html>`,
    { url: 'https://example.test/d/48-x', runScripts: 'outside-only', pretendToBeVisual: true });
  let initFn = null;
  const app = {
    initializers: { add: (name, fn) => { initFn = fn; } },
    request: (opts) => {
      calls.push(opts);
      let data;
      if (opts.url.endsWith('/status')) data = { enabled: true, logged_in: true, is_certified: true, tag_slug: 'dating' };
      else if (opts.method === 'POST') { privacy = { ...privacy, visibility: opts.body.visibility, show_contact: opts.body.show_contact, contact: opts.body.contact }; data = privacy; }
      else data = privacy;
      return Promise.resolve({ data });
    },
    forum: { attribute: () => null },
    session: { user: null }, routes: {},
  };
  class Comp { }
  dom.window.flarum = { reg: {
    get: (ns, name) => name === 'forum/app' ? app : name === 'common/extend' ? { extend: () => {} } : Comp,
    onLoad: () => {},
  } };
  dom.window.m = () => null;
  try { dom.window.eval(code); } catch (e) { console.log('eval note', e.message); }
  check('initializer registered', typeof initFn === 'function');
  if (initFn) { try { initFn(); } catch (e) { console.log('init note', e.message); } }
  await sleep(200);
  const html = dom.window.document.body.innerHTML;
  check('dating card certified-only', html.includes('单身姻缘') && html.includes('仅认证住户可见'));
  check('author controls + contact field', html.includes('hooey-dating-visibility') && html.includes('显示联系方式'));
  check('composer hint', html.includes('联系方式默认隐藏'));
  const save = dom.window.document.getElementById('hooey-dating-save');
  if (save) {
    dom.window.document.getElementById('hooey-dating-visibility').value = 'public';
    dom.window.document.getElementById('hooey-dating-show').checked = true;
    save.click(); await sleep(100);
  }
  check('save POST public+contact', calls.some(c => c.method === 'POST' && c.body && c.body.visibility === 'public' && c.body.show_contact === true));
  check('my-houses dating section in bundle', code.includes('dating-privacy/mine') && code.includes('单身姻缘隐私'));
  check('tag banner entry in bundle', code.includes('我的姻缘帖隐私设置') && code.includes('/my-houses#dating-privacy'));
  console.log(failures ? failures + ' FAILURES' : 'ALL PASS');
  process.exit(failures ? 1 : 0);
})();
