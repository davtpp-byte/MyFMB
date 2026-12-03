/* Services sheet behaviour from src/components/AppShell.tsx (moreOpen state). Plain script, no framework. */
(function () {
  // Services sheet and password show/hide. Both mirror the React state in the original components.
  var sheet = document.querySelector('[data-sheet]');
  var backdrop = document.querySelector('[data-sheet-backdrop]');
  var toggle = document.querySelector('[data-sheet-toggle]');
  function setOpen(open) {
    if (!sheet) return;
    sheet.hidden = !open;
    if (backdrop) backdrop.hidden = !open;
    if (toggle) {
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      var menuIcon = toggle.querySelector('[data-icon-menu]');
      var xIcon = toggle.querySelector('[data-icon-x]');
      if (menuIcon) menuIcon.hidden = open;
      if (xIcon) xIcon.hidden = !open;
    }
  }


  // MFA chooser: src/components/MfaForms.tsx (selected state, focus handoff, back to methods).
  var mfaRoot = document.querySelector('[data-mfa-root]');
  var lastMfaCard = null;
  function setMfa(method) {
    if (!mfaRoot) return;
    var chooser = mfaRoot.querySelector('[data-mfa-chooser]');
    var step = mfaRoot.querySelector('[data-mfa-step]');
    var title = mfaRoot.querySelector('[data-mfa-title]');
    if (method) {
      var card = mfaRoot.querySelector('[data-mfa-choose="' + method + '"]');
      lastMfaCard = card;
      mfaRoot.querySelector('[data-mfa-selected]').textContent = card.getAttribute('data-selected');
      mfaRoot.querySelector('[data-mfa-instructions]').textContent = card.getAttribute('data-instructions');
      chooser.hidden = true;
      step.hidden = false;
      title.textContent = 'Verify your sign-in';
      var code = document.getElementById('mfa-code');
      if (code) code.focus();
    } else {
      chooser.hidden = false;
      step.hidden = true;
      title.textContent = 'Choose a verification method';
      if (lastMfaCard) lastMfaCard.focus();
    }
  }
  if (mfaRoot && mfaRoot.getAttribute('data-initial') === 'step') {
    var code0 = document.getElementById('mfa-code');
    if (code0) code0.focus();
  }

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!(target instanceof Element)) return;
    var mfaChoice = target.closest('[data-mfa-choose]');
    if (mfaChoice) { setMfa(mfaChoice.getAttribute('data-mfa-choose')); return; }
    if (target.closest('[data-mfa-back]')) { setMfa(null); return; }
    var passwordToggle = target.closest('[data-password-toggle]');
    if (passwordToggle) {
      var field = document.getElementById(passwordToggle.getAttribute('data-password-toggle'));
      if (field) {
        var reveal = field.type === 'password';
        field.type = reveal ? 'text' : 'password';
        passwordToggle.textContent = reveal ? 'Hide' : 'Show';
        passwordToggle.setAttribute('aria-label', (reveal ? 'Hide' : 'Show') + ' password');
      }
      return;
    }
    if (target.closest('[data-sheet-open]')) { setOpen(true); return; }
    if (target.closest('[data-sheet-toggle]')) { setOpen(sheet ? sheet.hidden : false); return; }
    if (target.closest('[data-sheet-close]') || target.closest('[data-sheet-backdrop]')) { setOpen(false); return; }
    if (sheet && !sheet.hidden && target.closest('[data-sheet] a')) { setOpen(false); }
  });

  // Transfer form: "Transfer to" lists every account except the one chosen in "Transfer from" (TransferForm in MoneyForms.tsx).
  document.addEventListener('change', function (event) {
    var from = event.target;
    if (!(from instanceof HTMLSelectElement) || !from.hasAttribute('data-transfer-from')) return;
    var to = from.form ? from.form.querySelector('select[data-transfer-to]') : null;
    if (!to) return;
    var accounts;
    try { accounts = JSON.parse(to.getAttribute('data-accounts') || '[]'); } catch (error) { return; }
    var previous = to.value;
    to.innerHTML = '';
    var keep = '';
    accounts.forEach(function (account) {
      if (account.id === from.value) return;
      var option = document.createElement('option');
      option.value = account.id;
      option.textContent = account.label;
      to.appendChild(option);
      if (account.id === previous) keep = account.id;
    });
    if (keep) to.value = keep;
  });
})();

// Print / Save PDF button (original: src/components/PrintButton.tsx, onClick window.print()).
(function () {
  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('[data-print]') : null;
    if (button) window.print();
  });
})();

// Card number reveal (original: CardVisual in src/components/CardsClient.tsx, show / hide state).
(function () {
  document.addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('[data-card-reveal]') : null;
    if (!button) return;
    var visual = button.closest('[data-card-visual]');
    if (!visual) return;
    var number = visual.querySelector('[data-card-number]');
    var show = number.getAttribute('data-shown') !== '1';
    number.setAttribute('data-shown', show ? '1' : '0');
    number.textContent = show ? visual.getAttribute('data-full-number') : number.getAttribute('data-masked');
    button.title = show ? 'Hide number' : 'Show number';
    button.setAttribute('aria-label', button.title);
    button.querySelector('[data-icon-eye]').hidden = show;
    button.querySelector('[data-icon-eye-off]').hidden = !show;
  });
})();

  // Idle watchdog: src/components/IdleSession.tsx. Warns after 9 minutes without activity, signs out at 10.
  // Activity refreshes the server session (POST /session/touch, at most every 30 seconds). Expiry clears it
  // (POST /session/expire) and sends the member to /login?notice=idle, as the original does.
  (function () {
    var root = document.querySelector('[data-idle-root]');
    if (!root) return;
    var IDLE_MS = 600000;
    var WARNING_MS = IDLE_MS - 60000;
    var CHECK_MS = 1000;
    var TOUCH_EVERY_MS = 30000;
    var KEY = 'fmb_last_activity_v1';
    var EXPIRED = 'expired';
    var EVENTS = ['pointerdown', 'keydown', 'click', 'touchstart', 'scroll'];
    var remainingEl = root.querySelector('[data-idle-remaining]');
    var expiring = false;
    var warning = false;
    var lastActivity = 0;
    var lastTouch = 0;
    var interval = null;

    function readStored(now) {
      try {
        var raw = localStorage.getItem(KEY);
        if (raw === EXPIRED) return EXPIRED;
        var n = raw ? Number(raw) : NaN;
        return isFinite(n) ? n : now;
      } catch (e) { return now; }
    }
    function writeStored(value) {
      try { localStorage.setItem(KEY, value); } catch (e) { /* private mode */ }
    }
    function formatRemaining(ms) {
      var total = Math.max(0, Math.ceil(ms / 1000));
      var minutes = Math.floor(total / 60);
      var seconds = total % 60;
      if (minutes > 0) return minutes + ':' + (seconds < 10 ? '0' : '') + seconds;
      return total + ' second' + (total === 1 ? '' : 's');
    }
    function setWarning(on) {
      warning = on;
      root.hidden = !on;
    }
    function post(url, done) {
      var body = '_csrf=' + encodeURIComponent(root.getAttribute('data-idle-csrf') || '');
      return fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
      }).then(function (res) { return done ? done(res) : res; }, function () { return null; });
    }
    function expire() {
      if (expiring) return;
      expiring = true;
      setWarning(false);
      writeStored(EXPIRED);
      var go = function () { window.location.assign(root.getAttribute('data-idle-login')); };
      post(root.getAttribute('data-idle-expire'), null).then(go, go);
    }
    function touch() {
      lastTouch = Date.now();
      post(root.getAttribute('data-idle-touch'), function (res) {
        if (!res || !res.ok) expire();
        return res;
      });
    }
    function markActivity(force) {
      if (expiring || warning) return;
      var t = Date.now();
      lastActivity = t;
      writeStored(String(t));
      if (force || t - lastTouch >= TOUCH_EVERY_MS) touch();
    }
    function tick() {
      if (expiring) return;
      var idleFor = Date.now() - lastActivity;
      if (remainingEl) remainingEl.textContent = formatRemaining(Math.max(0, IDLE_MS - idleFor));
      if (idleFor >= IDLE_MS) { expire(); return; }
      if (idleFor >= WARNING_MS) {
        if (!warning) setWarning(true);
      } else if (warning) {
        setWarning(false);
      }
    }

    // On load the server session decides: a stale stored timestamp is not expiry by itself.
    // The touch below returns 401 when the server has already ended the session for idleness.
    var now = Date.now();
    var stored = readStored(now);
    lastActivity = stored === EXPIRED || stored > now ? now : stored;
    markActivity(true);
    tick();
    interval = window.setInterval(tick, CHECK_MS);

    EVENTS.forEach(function (name) {
      window.addEventListener(name, function () { markActivity(false); }, { passive: true });
    });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible') tick();
    });
    window.addEventListener('storage', function (event) {
      if (event.key !== KEY) return;
      if (!event.newValue || event.newValue === EXPIRED) { expire(); return; }
      var n = Number(event.newValue);
      if (isFinite(n)) lastActivity = n;
    });
    root.querySelector('[data-idle-stay]').addEventListener('click', function () {
      setWarning(false);
      markActivity(true);
    });
    root.querySelector('[data-idle-signout]').addEventListener('click', expire);
  })();
