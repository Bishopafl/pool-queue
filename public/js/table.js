// Pool Queue Table Mode: dialogs, double-tap guards, keep-screen-on, and the setup picker.
// No framework and no build step. Every action still works as a plain form post.
(function () {
  'use strict';

  // ---- Dialogs: [data-open="id"] opens <dialog id>, [data-close] closes it, focus returns to the opener.
  var opener = null;
  document.addEventListener('click', function (e) {
    var open = e.target.closest('[data-open]');
    if (open) {
      var dlg = document.getElementById(open.getAttribute('data-open'));
      if (dlg && dlg.showModal) { opener = open; dlg.showModal(); }
      return;
    }
    var close = e.target.closest('[data-close]');
    if (close) { var d = close.closest('dialog'); if (d) d.close(); }
  });
  document.querySelectorAll('dialog').forEach(function (d) {
    d.addEventListener('close', function () { if (opener) { opener.focus(); opener = null; } });
    // Tap outside the sheet to cancel.
    d.addEventListener('click', function (e) { if (e.target === d) d.close(); });
  });

  // ---- One submit per form: a second tap while the first is in flight does nothing.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    var question = form.getAttribute('data-confirm');
    if (question && !window.confirm(question)) { e.preventDefault(); return; }
    if (e.defaultPrevented || !form.hasAttribute('data-guard')) return;
    if (form.dataset.sent === '1') { e.preventDefault(); return; }
    form.dataset.sent = '1';
    // Disable after the browser has read the clicked button's name/value.
    setTimeout(function () {
      form.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    }, 0);
  });
  // Back/forward cache: forms come back usable.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('form[data-sent]').forEach(function (f) {
      delete f.dataset.sent;
      f.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
    });
  });

  // ---- Keep screen on (Wake Lock), only where the browser supports it.
  var wakeBtn = document.querySelector('[data-wake]');
  if (wakeBtn && 'wakeLock' in navigator) {
    var lock = null, wanted = false;
    wakeBtn.hidden = false;
    var acquire = function () {
      navigator.wakeLock.request('screen').then(function (l) {
        lock = l;
        l.addEventListener('release', function () { lock = null; });
      }).catch(function () { wanted = false; showWake(); });
    };
    var showWake = function () {
      wakeBtn.setAttribute('aria-pressed', wanted ? 'true' : 'false');
      wakeBtn.textContent = wanted ? 'Screen stays on ✓' : 'Keep screen on';
    };
    wakeBtn.addEventListener('click', function () {
      wanted = !wanted;
      if (wanted) acquire(); else if (lock) lock.release();
      showWake();
    });
    document.addEventListener('visibilitychange', function () {
      if (wanted && document.visibilityState === 'visible' && !lock) acquire();
    });
  }

  // ---- Setup: tap a side, then tap players.
  var form = document.querySelector('[data-setup]');
  if (!form) return;

  var STORE = 'pool-queue-setup-v1';
  var active = 'a';
  var inputs = {};
  form.querySelectorAll('[data-assign]').forEach(function (i) { inputs[i.getAttribute('data-assign')] = i; });
  var buttons = form.querySelectorAll('[data-player]');
  var hint = form.querySelector('[data-lineup-hint]');
  var start = form.querySelector('[data-start]');
  var unnamedBtn = form.querySelector('[data-start-unnamed]');
  var unnamed = form.querySelector('[data-unnamed]');
  var balls = form.querySelector('[data-balls]');

  var value = function (name) { var c = form.querySelector('input[name="' + name + '"]:checked'); return c ? c.value : null; };
  var sideOf = function (id) { return inputs[id] ? inputs[id].value : 'out'; };
  var members = function (side) { return Object.keys(inputs).filter(function (id) { return inputs[id].value === side; }); };
  var maxFor = function (format) { return format === '1v1' ? 1 : 2; };
  var nameOf = function (id) { var b = form.querySelector('[data-player="' + id + '"]'); return b ? b.getAttribute('data-name') : ''; };

  function valid() {
    var a = members('a').length, b = members('b').length, f = value('format');
    if (f === '1v1') return a === 1 && b === 1;
    if (f === '2v2') return a === 2 && b === 2;
    return (a === 2 && b === 1) || (a === 1 && b === 2);
  }

  function save() {
    try {
      var assign = {};
      Object.keys(inputs).forEach(function (id) { assign[id] = inputs[id].value; });
      sessionStorage.setItem(STORE, JSON.stringify({
        mode: value('play_mode'), game: value('game_type'), format: value('format'), assign: assign, balls: balls ? balls.value : ''
      }));
    } catch (err) { /* storage off: nothing to remember */ }
  }

  function render() {
    ['a', 'b'].forEach(function (side) {
      var slot = form.querySelector('[data-slot="' + side + '"]');
      if (!slot) return;
      slot.setAttribute('aria-pressed', side === active ? 'true' : 'false');
      var names = members(side).map(nameOf);
      form.querySelector('[data-slot-names="' + side + '"]').textContent = names.length ? names.join(' & ') : 'Choose players';
    });
    buttons.forEach(function (b) {
      var s = sideOf(b.getAttribute('data-player'));
      b.classList.toggle('is-active', s === active);
      b.classList.toggle('is-taken', s !== 'out' && s !== active);
      b.setAttribute('aria-pressed', s === active ? 'true' : 'false');
      b.querySelector('[data-tag]').textContent = s === 'out' ? '' : ' · ' + s.toUpperCase();
    });
    var ok = valid();
    if (start) start.disabled = !ok;
    if (unnamedBtn) unnamedBtn.hidden = value('play_mode') !== 'quick';
    if (hint) {
      var f = value('format'), a = members('a').length, b = members('b').length;
      hint.textContent = ok ? 'Ready: ' + a + ' v ' + b + '.'
        : 'Side ' + active.toUpperCase() + ' selected. ' + (f === '2v1' ? 'One side gets two players, the other one.' : 'Each side needs ' + maxFor(f) + '.');
    }
    save();
  }

  form.querySelectorAll('[data-slot]').forEach(function (slot) {
    slot.addEventListener('click', function () { active = slot.getAttribute('data-slot'); render(); });
  });

  buttons.forEach(function (b) {
    b.addEventListener('click', function () {
      var id = b.getAttribute('data-player'), current = sideOf(id), f = value('format'), max = maxFor(f);
      if (current === active) { inputs[id].value = 'out'; render(); return; }
      var mine = members(active), other = members(active === 'a' ? 'b' : 'a').filter(function (x) { return x !== id; });
      if (mine.length >= max) {
        if (max === 1) { inputs[mine[0]].value = 'out'; } else { return; }
      }
      // 2 on 1: only one side may hold the pair.
      if (f === '2v1' && mine.length === 1 && other.length === 2) return;
      inputs[id].value = active;
      // Singles: once A has a player, move on to B.
      if (f === '1v1' && members(active).length === 1 && members(active === 'a' ? 'b' : 'a').length === 0) active = active === 'a' ? 'b' : 'a';
      render();
    });
  });

  form.addEventListener('change', function (e) {
    if (e.target.name === 'format') {
      var max = maxFor(e.target.value);
      ['a', 'b'].forEach(function (side) { members(side).slice(max).forEach(function (id) { inputs[id].value = 'out'; }); });
      if (e.target.value === '2v1' && members('a').length === 2 && members('b').length === 2) inputs[members('b')[1]].value = 'out';
    }
    if (e.target.name === 'game_type' && balls && ['8', '9'].indexOf(balls.value) !== -1) {
      balls.value = e.target.getAttribute('data-target');
    }
    render();
  });

  var repeat = form.querySelector('[data-repeat]');
  if (repeat) repeat.addEventListener('click', function () {
    var a = repeat.getAttribute('data-a').split(',').filter(Boolean), b = repeat.getAttribute('data-b').split(',').filter(Boolean);
    Object.keys(inputs).forEach(function (id) { inputs[id].value = a.indexOf(id) !== -1 ? 'a' : (b.indexOf(id) !== -1 ? 'b' : 'out'); });
    var f = form.querySelector('input[name="format"][value="' + repeat.getAttribute('data-format') + '"]');
    if (f) f.checked = true;
    render();
  });

  form.addEventListener('submit', function (e) {
    var isUnnamed = e.submitter && e.submitter.hasAttribute('data-start-unnamed');
    unnamed.value = isUnnamed ? '1' : '0';
    if (!isUnnamed && !valid()) { e.preventDefault(); }
    else { try { sessionStorage.removeItem(STORE); } catch (err) { /* ignore */ } }
  }, true);

  // Coming back from "Add player": put the half-built game back.
  var newPlayer = document.querySelector('.tm-newplayer');
  if (newPlayer) newPlayer.addEventListener('submit', function () { try { sessionStorage.setItem(STORE + '-pending', '1'); } catch (err) { /* ignore */ } });
  try {
    if (sessionStorage.getItem(STORE + '-pending') === '1') {
      sessionStorage.removeItem(STORE + '-pending');
      var saved = JSON.parse(sessionStorage.getItem(STORE) || 'null');
      if (saved) {
        ['play_mode', 'game_type', 'format'].forEach(function (n, i) {
          var v = [saved.mode, saved.game, saved.format][i];
          var r = v && form.querySelector('input[name="' + n + '"][value="' + v + '"]');
          if (r) r.checked = true;
        });
        Object.keys(saved.assign || {}).forEach(function (id) { if (inputs[id]) inputs[id].value = saved.assign[id]; });
        if (balls && saved.balls) balls.value = saved.balls;
      }
    }
  } catch (err) { /* storage off */ }

  render();
})();
