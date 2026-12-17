(function () {
  'use strict';

  var root = document.getElementById('harika-admin-assistant');
  if (!root) return;
  var select = function (name) { return root.querySelector('[data-harika-' + name + ']'); };
  var ui = {};
  ['open', 'close', 'website', 'status', 'connection', 'connection-message', 'connect', 'settings',
    'workspace', 'history', 'proposal', 'revision', 'proposal-title', 'proposal-excerpt', 'proposal-content',
    'draft-status', 'save', 'editor', 'receipt', 'form', 'scope', 'model', 'instruction', 'send', 'cancel',
    'retry', 'disconnect'].forEach(function (name) { ui[name] = select(name); });
  var panel = document.getElementById('harika-assistant-panel');
  if (!panel || Object.keys(ui).some(function (key) { return !ui[key]; })) return;

  var rest;
  try {
    rest = new URL(root.dataset.restUrl, window.location.href);
    if (rest.origin !== window.location.origin) return;
  } catch (error) { return; }
  var nonce = root.dataset.nonce;
  var opened = false;
  var busy = false;
  var polling = false;
  var timer = null;
  var current = null;
  var pendingMessage = null;
  var pendingDraft = null;
  var lastInstruction = '';
  var choicesKey = '';
  var failureCount = 0;
  var connectingUntil = 0;
  var popup = null;
  var fallbackLink = null;
  var previousFocus = null;
  var pollController = null;
  var epoch = 0;
  var selectedModelId = '';
  var modelChangedNotice = false;

  var titleAction = document.querySelector('.wrap > .page-title-action');
  if (titleAction && typeof titleAction.insertAdjacentElement === 'function') {
    titleAction.insertAdjacentElement('afterend', ui.open);
  }

  function id() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var bytes = new Uint8Array(24);
    window.crypto.getRandomValues(bytes);
    return 'wp-' + Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
  }

  function status(message, error) {
    ui.status.textContent = message || '';
    ui.status.classList.toggle('is-error', Boolean(error));
    ui.status.setAttribute('role', error ? 'alert' : 'status');
  }

  function errorMessage(error) {
    return error && error.message ? error.message : 'Harika ist gerade nicht erreichbar. Bitte erneut versuchen.';
  }

  function connected() {
    return current && current.connection === 'connected';
  }

  function isRunning() {
    return connected() && current.request && current.request.state === 'running';
  }

  function selectedChoice() {
    var choices = current && current.ai && current.ai.choices;
    return Array.isArray(choices) ? choices.find(function (choice) { return choice.access_scope === ui.scope.value; }) : null;
  }

  function updateButtons() {
    var choice = selectedChoice();
    var proposal = current && current.proposal;
    var draft = current && current.draft;
    var frozen = proposal && proposal.state === 'saving';
    ui.send.disabled = busy || !connected() || isRunning() || Boolean(frozen) ||
      !choice || choice.ready !== true || choice.model_id !== selectedModelId || !ui.instruction.value.trim();
    ui.cancel.hidden = !isRunning();
    ui.cancel.disabled = busy;
    ui.connect.disabled = busy;
    ui.scope.disabled = busy || isRunning();
    ui.save.disabled = busy || isRunning() || !proposal || proposal.state !== 'proposed' || Boolean(draft);
    ui.receipt.disabled = busy;
    ui.retry.disabled = busy || polling;
    ui.disconnect.disabled = busy;
    ui.send.textContent = proposal && proposal.state === 'proposed' ? 'Vorschlag überarbeiten' : 'Vorschlag erstellen';
    ui.model.textContent = choice
      ? (choice.ready ? 'Modell: ' + (choice.model_name || choice.model_id || 'In Harika gewählt') : choice.message || 'Dieser KI-Zugang ist nicht verfügbar.')
      : 'Wähle den persönlichen oder den Organisationszugang aus Harika.';
    panel.setAttribute('aria-busy', busy ? 'true' : 'false');
  }

  async function api(action, body, externalController) {
    var controller = externalController || new AbortController();
    var timeout = window.setTimeout(function () { controller.abort(); }, 25000);
    try {
      var response = await window.fetch(rest.href + action, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
        body: JSON.stringify(body || {}),
        signal: controller.signal
      });
      var packet = await response.json();
      if (!response.ok || (packet && packet.error)) {
        var detail = packet && (packet.error || packet);
        var failure = new Error(detail && detail.message ? detail.message : 'Der Auftrag konnte nicht bestätigt werden.');
        failure.code = detail && detail.code;
        throw failure;
      }
      if (!packet || !packet.data || typeof packet.data !== 'object') throw new Error('Harika hat keinen gültigen Arbeitsstand geliefert.');
      return packet.data;
    } catch (error) {
      if (error && error.name === 'AbortError') {
        var timedOut = new Error('Die Antwort dauert länger. Bitte den Status prüfen; ein bestätigter Auftrag wird weiter bearbeitet.');
        timedOut.code = 'timeout';
        throw timedOut;
      }
      throw error;
    } finally {
      window.clearTimeout(timeout);
    }
  }

  function safeLink(anchor, value) {
    if (!value) {
      anchor.hidden = true;
      anchor.removeAttribute('href');
      return;
    }
    try {
      var url = new URL(value, window.location.href);
      if (url.origin !== window.location.origin || !/^https?:$/.test(url.protocol)) throw new Error('origin');
      anchor.href = url.href;
      anchor.hidden = false;
    } catch (error) {
      anchor.hidden = true;
      anchor.removeAttribute('href');
    }
  }

  function renderChoices() {
    var choices = current && current.ai && Array.isArray(current.ai.choices) ? current.ai.choices : [];
    var key = JSON.stringify(choices);
    if (key === choicesKey) return;
    choicesKey = key;
    var selected = ui.scope.value;
    ui.scope.replaceChildren();
    var empty = document.createElement('option');
    empty.value = '';
    empty.textContent = 'Bitte auswählen';
    ui.scope.appendChild(empty);
    choices.forEach(function (choice) {
      if (!choice || !['personal', 'organisation'].includes(choice.access_scope)) return;
      var option = document.createElement('option');
      option.value = choice.access_scope;
      var label = choice.access_scope === 'personal' ? 'Persönlich' : (current.ai.organisation_name || 'Organisation');
      option.textContent = label + ' · ' + (choice.ready ? choice.model_name || choice.model_id || 'Verfügbar' : 'Nicht verfügbar');
      option.disabled = choice.ready !== true;
      ui.scope.appendChild(option);
    });
    var unchanged = choices.some(function (choice) {
      return choice.access_scope === selected && choice.ready === true && choice.model_id === selectedModelId;
    });
    ui.scope.value = unchanged ? selected : '';
    if (!unchanged) {
      if (selected) modelChangedNotice = true;
      selectedModelId = '';
    }
  }

  function renderHistory() {
    ui.history.replaceChildren();
    if (current.history_has_earlier === true) {
      var earlier = document.createElement('p');
      earlier.className = 'description';
      earlier.textContent = 'Ältere Nachrichten bleiben im Harika-Verlauf.';
      ui.history.appendChild(earlier);
    }
    var messages = Array.isArray(current.messages) ? current.messages.slice(-12) : [];
    messages.forEach(function (message) {
      if (!message || typeof message.content !== 'string' || !message.content) return;
      var entry = document.createElement('div');
      entry.className = 'harika-assistant-message';
      var label = document.createElement('strong');
      label.textContent = message.role === 'user' ? 'Du' : 'Harika';
      var text = document.createElement('p');
      text.textContent = message.content;
      entry.appendChild(label);
      entry.appendChild(text);
      ui.history.appendChild(entry);
    });
  }

  function renderProposal() {
    var proposal = current.proposal;
    var draft = current.draft;
    ui.proposal.hidden = !proposal;
    ui.editor.hidden = true;
    ui.receipt.hidden = true;
    ui.save.hidden = false;
    ui['draft-status'].textContent = '';
    if (!proposal) return;
    ui.revision.textContent = 'Vorschlag · Fassung ' + proposal.revision;
    ui['proposal-title'].textContent = proposal.title;
    ui['proposal-excerpt'].textContent = proposal.excerpt || '';
    ui['proposal-content'].textContent = proposal.content;
    if (draft) {
      ui.save.hidden = true;
      safeLink(ui.editor, draft.editor_url);
      if (draft.state === 'verified') {
        ui['draft-status'].textContent = 'Als WordPress-Entwurf gespeichert und in Harika bestätigt.';
      } else if (draft.state === 'saved') {
        ui['draft-status'].textContent = 'Der Entwurf ist gespeichert. Die Bestätigung im Harika-Verlauf steht noch aus.';
        ui.receipt.hidden = false;
        ui.receipt.textContent = 'Bestätigung erneut prüfen';
      } else if (draft.state === 'mismatch') {
        ui['draft-status'].textContent = 'Der gespeicherte Beitrag weicht vom bestätigten Vorschlag ab. Bitte im Editor prüfen.';
      } else if (draft.state === 'uncertain' || draft.state === 'creating') {
        ui['draft-status'].textContent = 'Der Ausgang des Speichervorgangs wird geprüft. Es wird kein zweiter Beitrag angelegt.';
        ui.receipt.hidden = false;
        ui.receipt.textContent = 'Speichervorgang prüfen';
      } else {
        ui['draft-status'].textContent = 'Ein Speichervorgang wurde vorbereitet.';
        ui.receipt.hidden = false;
        ui.receipt.textContent = 'Speichervorgang fortsetzen';
      }
    } else if (proposal.state === 'saving') {
      ui.save.hidden = true;
      ui['draft-status'].textContent = 'Der Speichervorgang wird geprüft. Bitte den Status erneut laden.';
      ui.retry.hidden = false;
    } else if (proposal.state === 'verified' || proposal.state === 'mismatch') {
      ui.save.hidden = true;
      ui['draft-status'].textContent = proposal.state === 'verified'
        ? 'Der Entwurf wurde bereits angelegt. Bitte die Beitragsliste prüfen.'
        : 'Bitte den gespeicherten Beitrag in der Beitragsliste prüfen.';
    }
  }

  function render(data) {
    current = data;
    ui.connection.hidden = data.connection === 'connected';
    ui.workspace.hidden = data.connection !== 'connected';
    ui.disconnect.hidden = data.connection !== 'connected';
    if (data.connection !== 'connected') {
      ui['connection-message'].textContent = data.message || 'Bitte persönlich mit Harika verbinden.';
      ui.connect.hidden = data.connection === 'required';
      safeLink(ui.settings, data.settings_url);
      if (data.connection === 'required' && ui.settings.hidden) {
        ui['connection-message'].textContent += ' Bitte einen WordPress-Administrator um die Verbindung bitten.';
      }
      status(connectingUntil > Date.now() ? 'Die persönliche Verbindung wird in Harika bestätigt.' : 'Harika steht nach der Verbindung bereit.');
      updateButtons();
      return;
    }
    connectingUntil = 0;
    if (fallbackLink) {
      fallbackLink.remove();
      fallbackLink = null;
    }
    if (popup) {
      try { popup.close(); } catch (error) {}
      popup = null;
    }
    ui.website.textContent = data.website && data.website.name ? data.website.name : '';
    renderChoices();
    renderHistory();
    renderProposal();
    if (isRunning()) {
      status('Harika erarbeitet den Vorschlag. Du kannst diese Seitenleiste geöffnet lassen.');
    } else if (data.request && data.request.state === 'failed') {
      status(data.request.error && data.request.error.message ? data.request.error.message : 'Der Vorschlag konnte nicht erstellt werden.', true);
      if (!ui.instruction.value && lastInstruction) ui.instruction.value = lastInstruction;
      pendingMessage = null;
    } else if (data.request && data.request.state === 'cancelled') {
      status('Der Auftrag wurde abgebrochen.');
      if (!ui.instruction.value && lastInstruction) ui.instruction.value = lastInstruction;
      pendingMessage = null;
    } else {
      status(modelChangedNotice ? 'Der KI-Zugang oder das Modell wurde geändert. Bitte den aktuellen Zugang bewusst erneut auswählen.'
        : data.proposal ? 'Prüfe den Vorschlag oder gib eine Überarbeitung ein.' : 'Beschreibe, welchen Beitrag du erstellen möchtest.');
      if (data.request && data.request.state === 'succeeded') pendingMessage = null;
    }
    if (pendingDraft && data.proposal && (pendingDraft.proposal_id !== data.proposal.proposal_id || pendingDraft.revision !== data.proposal.revision)) {
      pendingDraft = null;
    }
    updateButtons();
  }

  function schedule() {
    if (timer) window.clearTimeout(timer);
    timer = null;
    if (!opened || failureCount >= 3) return;
    var needsPoll = connectingUntil > Date.now() || isRunning() ||
      (current && current.proposal && current.proposal.state === 'saving');
    if (needsPoll) timer = window.setTimeout(loadState, 2500);
  }

  async function loadState() {
    if (!opened || polling || busy) { schedule(); return; }
    polling = true;
    var controller = new AbortController();
    var version = epoch;
    pollController = controller;
    updateButtons();
    try {
      var data = await api('state', {}, controller);
      if (!opened || epoch !== version || pollController !== controller) return;
      failureCount = 0;
      ui.retry.hidden = false;
      render(data);
    } catch (error) {
      if (!opened || epoch !== version || pollController !== controller) return;
      failureCount += 1;
      status(errorMessage(error), true);
      ui.retry.hidden = false;
      if (error.code === 'harika_assistant_sign_in_required') {
        render({ connection: 'personal-required', message: error.message });
      }
    } finally {
      if (epoch === version && pollController === controller) {
        polling = false;
        pollController = null;
        updateButtons();
        schedule();
      }
    }
  }

  function invalidatePoll() {
    epoch += 1;
    if (pollController) pollController.abort();
    pollController = null;
    polling = false;
    if (timer) window.clearTimeout(timer);
    timer = null;
  }

  function openPanel() {
    previousFocus = document.activeElement;
    opened = true;
    panel.hidden = false;
    ui.open.setAttribute('aria-expanded', 'true');
    document.body.classList.add('harika-assistant-open');
    failureCount = 0;
    ui.close.focus();
    loadState();
  }

  function closePanel() {
    opened = false;
    invalidatePoll();
    panel.hidden = true;
    ui.open.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('harika-assistant-open');
    if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
    else ui.open.focus();
  }

  async function connect() {
    if (busy) return;
    invalidatePoll();
    // Open synchronously in the click handler; awaiting HTTP first is blocked
    // by browsers. The remote window receives no access to this admin page.
    popup = window.open('about:blank', '_blank', 'popup,width=820,height=760');
    if (popup) {
      try { popup.opener = null; } catch (error) {}
    }
    busy = true;
    updateButtons();
    status('Die persönliche Verbindung wird vorbereitet.');
    try {
      var result = await api('start', {});
      var url = new URL(result.authorization_url);
      if (url.origin !== 'https://app.getharika.com') throw new Error('Harika hat keine gültige Verbindungsadresse geliefert.');
      connectingUntil = Date.now() + 300000;
      if (popup && !popup.closed) {
        popup.location.replace(url.href);
      } else {
        fallbackLink = document.createElement('a');
        fallbackLink.className = 'button button-primary';
        fallbackLink.textContent = 'Harika in einem neuen Tab öffnen';
        fallbackLink.href = url.href;
        fallbackLink.target = '_blank';
        fallbackLink.rel = 'noopener noreferrer';
        ui.connection.appendChild(fallbackLink);
        status('Bitte Harika über den Link öffnen und die persönliche Verbindung bestätigen.');
      }
    } catch (error) {
      if (popup) {
        try { popup.close(); } catch (ignored) {}
        popup = null;
      }
      status(errorMessage(error), true);
    } finally {
      busy = false;
      updateButtons();
      schedule();
    }
  }

  async function send(event) {
    event.preventDefault();
    updateButtons();
    if (ui.send.disabled) return;
    var instruction = ui.instruction.value.trim();
    var payload = { request_id: id(), instruction: instruction, access_scope: ui.scope.value, expected_model_id: selectedModelId };
    if (current.proposal && current.proposal.state === 'proposed') {
      payload.proposal_id = current.proposal.proposal_id;
      payload.revision = current.proposal.revision;
    }
    if (pendingMessage && pendingMessage.instruction === instruction && pendingMessage.access_scope === payload.access_scope &&
      pendingMessage.expected_model_id === payload.expected_model_id &&
      pendingMessage.proposal_id === payload.proposal_id && pendingMessage.revision === payload.revision) {
      payload.request_id = pendingMessage.request_id;
    }
    pendingMessage = payload;
    lastInstruction = instruction;
    invalidatePoll();
    busy = true;
    var accepted = false;
    updateButtons();
    status('Der Auftrag wird an Harika übergeben.');
    try {
      var result = await api('proposal', payload);
      accepted = true;
      current.request = result.request;
      if (ui.instruction.value.trim() === instruction) ui.instruction.value = '';
      status('Harika erarbeitet den Vorschlag.');
    } catch (error) {
      status(errorMessage(error), true);
      ui.retry.hidden = false;
      if (error.code === 'assistant_model_changed') {
        modelChangedNotice = true;
        selectedModelId = '';
        ui.scope.value = '';
        choicesKey = '';
        accepted = true; // Refresh choices only; never resubmit the instruction.
      }
    } finally {
      busy = false;
      updateButtons();
      if (accepted) loadState();
    }
  }

  async function cancel() {
    if (busy || !isRunning()) return;
    invalidatePoll();
    busy = true;
    updateButtons();
    try {
      await api('cancel', { request_id: current.request.request_id });
      status('Der Auftrag wurde abgebrochen.');
    } catch (error) {
      status(errorMessage(error), true);
    } finally {
      busy = false;
      updateButtons();
      loadState();
    }
  }

  async function saveDraft() {
    if (busy || !current || !current.proposal) return;
    var proposal = current.proposal;
    var known = current.draft;
    if (!known && proposal.state !== 'proposed') return;
    if (known && !['preparing', 'prepared', 'creating', 'uncertain', 'saved'].includes(known.state)) return;
    var payload = {
      proposal_id: proposal.proposal_id,
      revision: proposal.revision,
      request_id: known ? known.request_id : (pendingDraft && pendingDraft.proposal_id === proposal.proposal_id &&
        pendingDraft.revision === proposal.revision ? pendingDraft.request_id : id())
    };
    pendingDraft = payload;
    invalidatePoll();
    busy = true;
    var completed = false;
    updateButtons();
    status(known && known.post_id ? 'Die Bestätigung wird geprüft.' : 'Der bestätigte Vorschlag wird als Entwurf gespeichert.');
    try {
      var result = await api('draft', payload);
      completed = true;
      current.draft = result.draft;
      renderProposal();
      status(result.message || (result.draft && result.draft.state === 'verified' ? 'Der Entwurf ist gespeichert und bestätigt.' : 'Der Speichervorgang wird geprüft.'));
    } catch (error) {
      status(errorMessage(error), true);
      ui.retry.hidden = false;
    } finally {
      busy = false;
      updateButtons();
      if (completed) loadState();
    }
  }

  async function disconnect() {
    if (busy) return;
    invalidatePoll();
    busy = true;
    updateButtons();
    try {
      await api('disconnect', {});
      pendingMessage = null;
      pendingDraft = null;
      choicesKey = '';
      ui.scope.value = '';
      selectedModelId = '';
      render({ connection: 'personal-required', message: 'Die persönliche Verbindung wurde getrennt.' });
    } catch (error) {
      status(errorMessage(error), true);
    } finally {
      busy = false;
      updateButtons();
    }
  }

  ui.open.addEventListener('click', function () { if (opened) closePanel(); else openPanel(); });
  ui.close.addEventListener('click', closePanel);
  ui.connect.addEventListener('click', connect);
  ui.form.addEventListener('submit', send);
  ui.scope.addEventListener('change', function () {
    var choice = selectedChoice();
    selectedModelId = choice && choice.ready === true ? choice.model_id : '';
    modelChangedNotice = false;
    updateButtons();
  });
  ui.instruction.addEventListener('input', updateButtons);
  ui.cancel.addEventListener('click', cancel);
  ui.save.addEventListener('click', saveDraft);
  ui.receipt.addEventListener('click', saveDraft);
  ui.disconnect.addEventListener('click', disconnect);
  ui.retry.addEventListener('click', function () { failureCount = 0; loadState(); });
  document.addEventListener('keydown', function (event) { if (opened && event.key === 'Escape') closePanel(); });
  window.addEventListener('focus', function () { if (opened && connectingUntil > Date.now()) loadState(); });
  if (new URL(window.location.href).searchParams.has('harika-assistant')) openPanel();
}());
