import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../wordpress/assets/harika-admin-assistant.js', import.meta.url), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
const initialState = () => ({
  connection: 'connected',
  thread_id: 'thread-12345678',
  website: { id: 'website-12345678', name: 'Customer' },
  ai: {
    choices: [
      { access_scope: 'personal', ready: true, model_id: 'personal-model', model_name: 'Personal model', message: null },
      { access_scope: 'organisation', ready: true, model_id: 'org-model', model_name: 'Organisation model', message: null },
    ],
    organisation_name: 'Agency',
  },
  messages: [],
  proposal: null,
  request: null,
  draft: null,
});
const proposal = () => ({
  proposal_id: 'proposal-12345678', revision: 1, title: '<script>title()</script>',
  content: '<img src=x onerror=alert(1)>\n\nPlain text', excerpt: 'Excerpt & [shortcode]',
  state: 'proposed', operation_id: null, post_id: null,
});

function browser({ state = initialState(), handler, blockedPopup = false, missingRoot = false } = {}) {
  const calls = [], events = [], timers = new Map(), nodes = new Map();
  let nextTimer = 1, nextId = 1;
  const listeners = {};
  const document = { activeElement: null };
  class Element {
    constructor(name) {
      this.name = name;
      this.children = [];
      this.dataset = {};
      this.attributes = {};
      this.listeners = {};
      this._text = '';
      this.value = '';
      this.hidden = false;
      this.disabled = false;
      this.classes = new Set();
      this.classList = {
        add: value => this.classes.add(value),
        remove: value => this.classes.delete(value),
        toggle: (value, yes) => yes ? this.classes.add(value) : this.classes.delete(value),
      };
    }
    set textContent(value) { this._text = String(value); this.children = []; }
    get textContent() { return this._text + this.children.map(node => node.textContent).join(''); }
    set innerHTML(value) { throw new Error('Untrusted HTML must never be rendered: ' + value); }
    appendChild(child) { this.children.push(child); child.parent = this; return child; }
    replaceChildren(...children) { this._text = ''; this.children = []; children.forEach(child => this.appendChild(child)); }
    remove() { if (this.parent) this.parent.children = this.parent.children.filter(child => child !== this); }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    removeAttribute(name) { delete this.attributes[name]; if (name === 'href') delete this.href; }
    addEventListener(name, callback) { (this.listeners[name] ??= []).push(callback); }
    focus() { document.activeElement = this; }
    insertAdjacentElement(position, child) { this.inserted = { position, child }; }
    async emit(name, event = {}) {
      event.preventDefault ??= () => {};
      for (const callback of this.listeners[name] ?? []) await callback(event);
      await flush();
    }
  }
  const names = ['open', 'close', 'website', 'status', 'connection', 'connection-message', 'connect', 'settings',
    'workspace', 'history', 'proposal', 'revision', 'proposal-title', 'proposal-excerpt', 'proposal-content',
    'draft-status', 'save', 'editor', 'receipt', 'form', 'scope', 'model', 'instruction', 'send', 'cancel', 'retry', 'disconnect'];
  const ui = Object.fromEntries(names.map(name => [name, new Element(name)]));
  const root = new Element('root');
  root.dataset = { restUrl: 'https://customer.example/wp-json/ccf-sites/v1/assistant/', nonce: 'nonce-ok' };
  root.querySelector = query => ui[/^\[data-harika-(.+)\]$/.exec(query)?.[1]] ?? null;
  const panel = new Element('panel');
  panel.hidden = true;
  const title = new Element('title-action');
  document.body = new Element('body');
  document.activeElement = ui.open;
  document.getElementById = name => name === 'harika-admin-assistant' ? (missingRoot ? null : root) : name === 'harika-assistant-panel' ? panel : null;
  document.querySelector = name => name === '.wrap > .page-title-action' ? title : null;
  document.createElement = name => {
    const node = new Element(name);
    nodes.set(nodes.size, node);
    return node;
  };
  document.addEventListener = (name, callback) => { (listeners[name] ??= []).push(callback); };
  const popup = { closed: false, opener: document, location: { replace(value) { this.href = value; } }, close() { this.closed = true; } };
  const window = {
    location: { href: 'https://customer.example/wp-admin/edit.php', origin: 'https://customer.example' },
    crypto: { randomUUID: () => 'request-' + String(nextId++).padStart(8, '0') },
    setTimeout(callback, delay) { const id = nextTimer++; timers.set(id, { callback, delay }); return id; },
    clearTimeout(id) { timers.delete(id); },
    addEventListener(name, callback) { (listeners['window:' + name] ??= []).push(callback); },
    open(url) { events.push('open:' + url); return blockedPopup ? null : popup; },
    async fetch(url, options) {
      const action = url.split('/').at(-1);
      const call = { action, body: JSON.parse(options.body), options };
      calls.push(call);
      events.push('fetch:' + action);
      assert.equal(options.credentials, 'same-origin');
      assert.equal(options.headers['X-WP-Nonce'], 'nonce-ok');
      let result = handler ? await handler(action, call.body, state, call) : undefined;
      if (result === undefined) {
        if (action === 'state') result = { data: structuredClone(state) };
        else if (action === 'proposal') {
          state.request = { request_id: call.body.request_id, state: 'running', error: null };
          result = { data: { thread_id: state.thread_id, request: structuredClone(state.request) } };
        } else if (action === 'cancel') {
          state.request.state = 'cancelled';
          result = { data: { thread_id: state.thread_id, request: structuredClone(state.request) } };
        } else if (action === 'start') {
          result = { data: { authorization_url: 'https://app.getharika.com/wordpress-assistant?intent=fixture' } };
        } else if (action === 'disconnect') result = { data: { disconnected: true } };
        else throw new Error('Unexpected action ' + action);
      }
      return { ok: result.ok !== false, json: async () => ({ ...result, error: result.error ?? null }) };
    },
  };
  vm.runInNewContext(source, { window, document, URL, AbortController, Uint8Array, Date, console }, { filename: 'harika-admin-assistant.js' });
  return {
    ui, panel, root, title, window, document, calls, events, popup, nodes, timers, state,
    async open() { await ui.open.emit('click'); await flush(); },
    async refresh() { await ui.retry.emit('click'); await flush(); },
    async input(value, scope = 'personal') {
      ui.instruction.value = value;
      ui.scope.value = scope;
      await ui.scope.emit('change');
      await ui.instruction.emit('input');
    },
    async key(key) { for (const fn of listeners.keydown ?? []) fn({ key }); await flush(); },
    async poll() {
      const match = [...timers.entries()].find(([, timer]) => timer.delay === 2500);
      if (match) { timers.delete(match[0]); await match[1].callback(); await flush(); }
    },
  };
}

test('post-list panel opens on demand, keeps focus and closes with Escape', async () => {
  const app = browser();
  assert.equal(app.calls.length, 0);
  assert.equal(app.title.inserted.child, app.ui.open);
  await app.open();
  assert.equal(app.panel.hidden, false);
  assert.equal(app.ui.open.attributes['aria-expanded'], 'true');
  assert.equal(app.document.activeElement, app.ui.close);
  assert.equal(app.ui.website.textContent, 'Customer');
  await app.key('Escape');
  assert.equal(app.panel.hidden, true);
  assert.equal(app.document.activeElement, app.ui.open);
  assert.equal(app.document.body.classes.has('harika-assistant-open'), false);
  const absent = browser({ missingRoot: true });
  assert.equal(absent.calls.length, 0);
});

test('older central history is disclosed only when the server flags it', async () => {
  const state = initialState();
  const app = browser({ state });
  await app.open();
  assert.doesNotMatch(app.ui.history.textContent, /Ältere Nachrichten/);
  state.history_has_earlier = true;
  await app.refresh();
  assert.match(app.ui.history.textContent, /Ältere Nachrichten bleiben im Harika-Verlauf\./);
  state.history_has_earlier = false;
  await app.refresh();
  assert.doesNotMatch(app.ui.history.textContent, /Ältere Nachrichten/);
});

test('scope is chosen explicitly and async generation never writes a post', async () => {
  const app = browser();
  await app.open();
  await app.input('Ein Beitrag über Sonnenschutz.', '');
  assert.equal(app.ui.send.disabled, true);
  await app.input('Ein Beitrag über Sonnenschutz.', 'organisation');
  assert.equal(app.ui.send.disabled, false);
  assert.match(app.ui.model.textContent, /Organisation model/);
  await app.ui.form.emit('submit');
  const sent = app.calls.find(call => call.action === 'proposal');
  assert.equal(sent.body.instruction, 'Ein Beitrag über Sonnenschutz.');
  assert.equal(sent.body.access_scope, 'organisation');
  assert.equal(sent.body.expected_model_id, 'org-model');
  assert.equal(sent.body.proposal_id, undefined);
  assert.equal(app.ui.instruction.value, '');
  assert.equal(app.ui.cancel.hidden, false);
  assert.equal(app.calls.some(call => call.action === 'draft'), false);
  assert.equal(app.ui.send.disabled, true);
});

test('proposal and history use text nodes and revisions are explicit', async () => {
  const state = initialState();
  state.proposal = proposal();
  state.messages = [{ role: 'user', content: '<img onerror=alert(1)>' }];
  const app = browser({ state });
  await app.open();
  assert.equal(app.ui['proposal-title'].textContent, state.proposal.title);
  assert.equal(app.ui['proposal-content'].textContent, state.proposal.content);
  assert.match(app.ui.history.textContent, /<img onerror=alert\(1\)>/);
  await app.input('Kürzer, bitte.');
  await app.ui.form.emit('submit');
  const sent = app.calls.find(call => call.action === 'proposal');
  assert.equal(sent.body.proposal_id, 'proposal-12345678');
  assert.equal(sent.body.revision, 1);
  assert.equal(sent.body.title, undefined);
  assert.equal(sent.body.content, undefined);
});

test('network failure preserves text and reuses the same request ID on a deliberate retry', async () => {
  let attempts = 0;
  const app = browser({ handler(action) {
    if (action === 'proposal' && attempts++ === 0) throw new Error('Network interrupted');
  } });
  await app.open();
  await app.input('Diesen Text behalten.');
  await app.ui.form.emit('submit');
  assert.equal(app.ui.instruction.value, 'Diesen Text behalten.');
  assert.match(app.ui.status.textContent, /Network interrupted/);
  assert.equal(app.calls.filter(call => call.action === 'proposal').length, 1);
  await app.ui.form.emit('submit');
  const attemptsMade = app.calls.filter(call => call.action === 'proposal');
  assert.equal(attemptsMade.length, 2);
  assert.equal(attemptsMade[0].body.request_id, attemptsMade[1].body.request_id);
});

test('failed generation restores the accepted instruction and exposes its error', async () => {
  const app = browser();
  await app.open();
  await app.input('Bitte merken.');
  await app.ui.form.emit('submit');
  app.state.request.state = 'failed';
  app.state.request.error = { code: 'ai_unavailable', message: 'Der gewählte Zugang fehlt.' };
  await app.refresh();
  assert.equal(app.ui.instruction.value, 'Bitte merken.');
  assert.match(app.ui.status.textContent, /gewählte Zugang fehlt/);
});

test('an unavailable selected model never falls back to another access scope', async () => {
  const app = browser();
  await app.open();
  await app.input('Text', 'personal');
  assert.equal(app.ui.send.disabled, false);
  app.state.ai.choices[0].ready = false;
  app.state.ai.choices[0].message = 'Zugang geändert';
  await app.refresh();
  assert.equal(app.ui.scope.value, '');
  assert.equal(app.ui.send.disabled, true);
  assert.equal(app.calls.some(call => call.action === 'proposal'), false);
});

test('cancellation targets the current request and sends no other action', async () => {
  const app = browser();
  await app.open();
  await app.input('Noch nicht fertig.');
  await app.ui.form.emit('submit');
  await app.ui.cancel.emit('click');
  const cancel = app.calls.find(call => call.action === 'cancel');
  const request = app.calls.find(call => call.action === 'proposal');
  assert.deepEqual(cancel.body, { request_id: request.body.request_id });
  assert.equal(app.ui.instruction.value, 'Noch nicht fertig.');
  assert.equal(app.ui.cancel.hidden, true);
});

test('saved draft with a pending receipt resumes the same operation', async () => {
  const state = initialState();
  state.proposal = proposal();
  let saves = 0;
  const app = browser({ state, handler(action, input) {
    if (action !== 'draft') return;
    saves++;
    state.proposal.state = saves === 1 ? 'saving' : 'verified';
    state.draft = {
      state: saves === 1 ? 'saved' : 'verified', history: saves === 1 ? 'pending' : 'confirmed',
      proposal_id: input.proposal_id, revision: input.revision, request_id: input.request_id,
      operation_id: 'operation-12345678', post_id: 123,
      editor_url: 'https://customer.example/wp-admin/post.php?post=123&action=edit',
    };
    return { data: { draft: structuredClone(state.draft) } };
  } });
  await app.open();
  await app.ui.save.emit('click');
  assert.equal(app.ui.save.hidden, true);
  assert.equal(app.ui.editor.hidden, false);
  assert.equal(app.ui.receipt.hidden, false);
  const first = app.calls.find(call => call.action === 'draft');
  assert.deepEqual(Object.keys(first.body).sort(), ['proposal_id', 'request_id', 'revision']);
  await app.ui.receipt.emit('click');
  const writes = app.calls.filter(call => call.action === 'draft');
  assert.equal(writes.length, 2);
  assert.equal(writes[0].body.request_id, writes[1].body.request_id);
  assert.equal(app.ui.receipt.hidden, true);
  assert.match(app.ui['draft-status'].textContent, /bestätigt/);
});

test('an uncertain local save offers reconciliation and never generates a new save ID', async () => {
  const state = initialState();
  state.proposal = proposal();
  state.proposal.state = 'saving';
  state.draft = {
    state: 'uncertain', history: 'pending', request_id: 'previous-save-12345678',
    proposal_id: state.proposal.proposal_id, revision: 1, operation_id: 'operation-12345678',
    post_id: null, editor_url: null,
  };
  const app = browser({ state, handler(action) {
    if (action === 'draft') return { data: { draft: structuredClone(state.draft) } };
  } });
  await app.open();
  assert.equal(app.ui.save.hidden, true);
  assert.equal(app.ui.receipt.hidden, false);
  await app.ui.receipt.emit('click');
  assert.equal(app.calls.find(call => call.action === 'draft').body.request_id, 'previous-save-12345678');
  assert.equal(app.ui.editor.hidden, true);
});

test('personal sign-in opens a safe window synchronously before requesting the handoff', async () => {
  const state = { connection: 'personal-required', message: 'Bitte verbinden.' };
  let resolveStart;
  const app = browser({ state, handler(action) {
    if (action === 'start') return new Promise(resolve => { resolveStart = resolve; });
  } });
  await app.open();
  const connecting = app.ui.connect.emit('click');
  assert.equal(app.events.at(-2), 'open:about:blank');
  assert.equal(app.events.at(-1), 'fetch:start');
  assert.equal(app.popup.opener, null);
  resolveStart({ data: { authorization_url: 'https://app.getharika.com/wordpress-assistant?intent=fixture' } });
  await connecting;
  assert.equal(app.popup.location.href, 'https://app.getharika.com/wordpress-assistant?intent=fixture');
  assert.equal(app.window.location.href, 'https://customer.example/wp-admin/edit.php');
});

test('a late poll cannot restore a disconnected workspace', async () => {
  const state = initialState();
  let stateCalls = 0, releaseOldState;
  const app = browser({ state, handler(action) {
    if (action === 'state' && ++stateCalls === 2) {
      const stale = structuredClone(state);
      return new Promise(resolve => { releaseOldState = () => resolve({ data: stale }); });
    }
  } });
  await app.open();
  await app.refresh();
  const oldPoll = app.calls.filter(call => call.action === 'state').at(-1);
  await app.ui.disconnect.emit('click');
  assert.equal(oldPoll.options.signal.aborted, true);
  assert.equal(app.ui.workspace.hidden, true);
  assert.equal(app.ui.connect.hidden, false);
  releaseOldState();
  await flush();
  await flush();
  assert.equal(app.ui.workspace.hidden, true);
  assert.equal(app.ui.connect.hidden, false);
  assert.match(app.ui['connection-message'].textContent, /getrennt/);
});

test('a model changed after display needs a new explicit choice and never resends automatically', async () => {
  const state = initialState();
  let changed = false;
  const app = browser({ state, handler(action) {
    if (action === 'proposal' && !changed) {
      changed = true;
      state.ai.choices[0].model_id = 'personal-new-model';
      state.ai.choices[0].model_name = 'New personal model';
      return { ok: false, error: { code: 'assistant_model_changed', message: 'Das Modell wurde geändert.' } };
    }
  } });
  await app.open();
  await app.input('Diesen Text bitte prüfen.');
  await app.ui.form.emit('submit');
  const first = app.calls.find(call => call.action === 'proposal');
  assert.equal(first.body.expected_model_id, 'personal-model');
  assert.equal(app.ui.instruction.value, 'Diesen Text bitte prüfen.');
  assert.equal(app.ui.scope.value, '');
  assert.equal(app.ui.send.disabled, true);
  assert.match(app.ui.status.textContent, /erneut auswählen/);
  await app.refresh();
  await app.ui.form.emit('submit');
  assert.equal(app.calls.filter(call => call.action === 'proposal').length, 1);
  await app.input('Diesen Text bitte prüfen.');
  await app.ui.form.emit('submit');
  const proposals = app.calls.filter(call => call.action === 'proposal');
  assert.equal(proposals.length, 2);
  assert.equal(proposals[1].body.expected_model_id, 'personal-new-model');
  assert.notEqual(proposals[1].body.request_id, first.body.request_id);
});

test('blocked popups get a deliberate new-tab link and preserve the working page', async () => {
  const app = browser({ state: { connection: 'personal-required' }, blockedPopup: true });
  await app.open();
  await app.ui.connect.emit('click');
  const link = app.ui.connection.children.find(node => node.name === 'a');
  assert.ok(link);
  assert.equal(link.rel, 'noopener noreferrer');
  assert.equal(link.target, '_blank');
  assert.match(link.href, /^https:\/\/app\.getharika\.com\/wordpress-assistant/);
  assert.equal(app.window.location.href, 'https://customer.example/wp-admin/edit.php');
});

test('connection state and editor links cannot navigate to a foreign origin', async () => {
  const state = { connection: 'required', message: 'Website verbinden', settings_url: 'https://foreign.example/phish' };
  const app = browser({ state });
  await app.open();
  assert.equal(app.ui.settings.hidden, true);
  assert.equal(app.ui.connect.hidden, true);
  assert.match(app.ui['connection-message'].textContent, /Administrator/);
});
