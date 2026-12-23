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
        var noun = passwordToggle.getAttribute('data-password-noun') || 'password';
        passwordToggle.setAttribute('aria-label', (reveal ? 'Hide' : 'Show') + ' ' + noun);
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

// Mobile deposit (original: src/components/MobileDepositForm.tsx). Check images are chosen and previewed in the
// browser only; Review and Edit switch the form in place, keeping every value and preview. Submitting posts the
// amount, check number, account and the two "selected" flags, as the original does. No image is uploaded.
(function () {
  var form = document.querySelector('[data-deposit-form]');
  var edit = form ? form.querySelector('[data-deposit-edit]') : null;
  if (!form || !edit) return;
  var review = form.querySelector('[data-deposit-review]');
  var errorBox = form.querySelector('[data-deposit-error]');
  var errorText = form.querySelector('[data-deposit-error-text]');
  var MAX_IMAGE_BYTES = 10 * 1024 * 1024;
  var urls = { front: null, back: null };
  var reviewing = false;

  // Money helpers mirror src/lib/money.ts (formatCents, parseCents).
  function parseCents(input) {
    var text = String(input == null ? '' : input).replace(/[$,\s]/g, '');
    if (!/^-?\d+(\.\d{1,2})?$/.test(text)) return null;
    var value = Math.round(Number(text) * 100);
    return isFinite(value) ? value : null;
  }
  function formatCents(cents) {
    var value = (Math.abs(cents) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return cents < 0 ? '-$' + value : '$' + value;
  }

  function setError(message) {
    if (!errorBox) return;
    errorBox.hidden = !message;
    if (errorText) errorText.textContent = message || '';
  }

  function field(side) {
    return form.querySelector('[data-check-field="' + side + '"]');
  }

  function showImage(side, file) {
    var label = field(side);
    if (!label) return;
    if (urls[side]) URL.revokeObjectURL(urls[side]);
    urls[side] = URL.createObjectURL(file);
    label.querySelector('[data-check-empty]').hidden = true;
    var preview = label.querySelector('[data-check-preview]');
    preview.hidden = false;
    var img = preview.querySelector('[data-check-img]');
    img.src = urls[side];
    img.alt = 'Selected image: ' + (side === 'front' ? 'Front of check' : 'Back of check');
    preview.querySelector('[data-check-name]').textContent = file.name;
    label.querySelector('[data-check-icon="camera"]').hidden = true;
    label.querySelector('[data-check-icon="file"]').hidden = false;
  }

  function clearImage(side) {
    var label = field(side);
    if (urls[side]) URL.revokeObjectURL(urls[side]);
    urls[side] = null;
    if (!label) return;
    label.querySelector('[data-check-empty]').hidden = false;
    var preview = label.querySelector('[data-check-preview]');
    preview.hidden = true;
    preview.querySelector('[data-check-img]').removeAttribute('src');
    preview.querySelector('[data-check-name]').textContent = '';
    label.querySelector('[data-check-icon="camera"]').hidden = false;
    label.querySelector('[data-check-icon="file"]').hidden = true;
  }

  // Original selectImage: wrong type or size clears that side with an error. The file input is reset too.
  function selectImage(side, input) {
    setError('');
    var file = input.files && input.files[0];
    if (!file) { clearImage(side); return; }
    if (file.type.indexOf('image/') !== 0) {
      input.value = '';
      clearImage(side);
      setError('Choose an image file for each side of the check.');
      return;
    }
    if (file.size > MAX_IMAGE_BYTES) {
      input.value = '';
      clearImage(side);
      setError('Each image must be smaller than 10 MB.');
      return;
    }
    showImage(side, file);
  }

  form.querySelectorAll('[data-check-input]').forEach(function (input) {
    input.addEventListener('change', function () { selectImage(input.getAttribute('data-check-input'), input); });
  });

  function setEditEnabled(enabled) {
    edit.querySelectorAll('input, select, button').forEach(function (control) { control.disabled = !enabled; });
    form.querySelectorAll('[data-review-hidden]').forEach(function (control) { control.disabled = enabled; });
  }

  function enterReview() {
    var account = form.querySelector('[data-deposit-account]');
    var amountInput = form.querySelector('input[name="amount"]');
    var numberInput = form.querySelector('input[name="checkNumber"]');
    var cents = parseCents(amountInput.value);
    var name = account.selectedOptions[0] ? account.selectedOptions[0].getAttribute('data-name') : '';
    review.querySelector('[data-review="account"]').textContent = name || 'Account';
    review.querySelector('[data-review="amount"]').textContent = formatCents(cents === null ? 0 : cents);
    review.querySelector('[data-review="number"]').textContent = numberInput.value;
    form.querySelector('[data-review-hidden="accountId"]').value = account.value;
    form.querySelector('[data-review-hidden="amount"]').value = amountInput.value;
    form.querySelector('[data-review-hidden="checkNumber"]').value = numberInput.value;
    form.querySelector('[data-review-hidden="frontSelected"]').value = urls.front ? 'yes' : '';
    form.querySelector('[data-review-hidden="backSelected"]').value = urls.back ? 'yes' : '';
    setEditEnabled(false);
    edit.hidden = true;
    review.hidden = false;
    reviewing = true;
  }

  function exitReview() {
    setEditEnabled(true);
    review.hidden = true;
    edit.hidden = false;
    reviewing = false;
  }

  form.addEventListener('submit', function (event) {
    var submitter = event.submitter;
    var step = submitter && submitter.name === 'step' ? submitter.value : '';
    if (step === 'review') {
      event.preventDefault();
      setError('');
      if (!form.reportValidity()) return;
      if (!urls.front || !urls.back) {
        setError('Add images of both the front and back of the check.');
        return;
      }
      enterReview();
      return;
    }
    if (step === 'edit') {
      event.preventDefault();
      setError('');
      exitReview();
      return;
    }
    if (!reviewing) event.preventDefault();
  });
})();

/* Admin section select and customer picker. The original navigates when the choice changes (AdminNavigation, CustomerSelector). */
(function () {
  var sectionSelect = document.querySelector('[data-admin-section-select]');
  if (sectionSelect) {
    sectionSelect.addEventListener('change', function () { window.location.href = sectionSelect.value; });
  }
  var customerSelect = document.querySelector('[data-admin-customer-select]');
  if (customerSelect && customerSelect.form) {
    customerSelect.addEventListener('change', function () { customerSelect.form.submit(); });
  }
})();

// Dashboard submission banner (server-rendered from ?toast=...). It is removed after 5 seconds.
// The toast parameter is removed from the address bar when the page loads, so a refresh does not show it again.
// Only that parameter is removed: the other parameters keep their exact text, and the hash is kept.
(function () {
  var banner = document.querySelector('[data-toast-banner]');
  if (!banner) return;
  try {
    var query = window.location.search.replace(/^\?/, '');
    if (query !== '') {
      var kept = query.split('&').filter(function (part) {
        if (part === '') return true;
        var name;
        try { name = decodeURIComponent(part.split('=')[0].replace(/\+/g, ' ')); } catch (e) { return true; }
        return name !== 'toast';
      });
      if (kept.length !== query.split('&').length) {
        var path = window.location.pathname + (kept.length ? '?' + kept.join('&') : '') + window.location.hash;
        window.history.replaceState(window.history.state, '', path);
      }
    }
  } catch (e) { /* the address bar is left as it is */ }
  window.setTimeout(function () {
    if (banner.parentNode) banner.parentNode.removeChild(banner);
  }, 5000);
})();

/* Admin account activity: checkbox selection (rendered rows only), clear, count, and a disabled empty submit. */
(function () {
  'use strict';

  function init(form) {
    var boxes = form.querySelectorAll('[data-activity-check]');
    var counter = form.querySelector('[data-activity-count]');
    var submit = form.querySelector('[data-activity-submit]');

    function refresh() {
      var n = 0;
      for (var i = 0; i < boxes.length; i++) {
        if (boxes[i].checked) {
          n++;
        }
      }
      if (counter) {
        counter.textContent = n + ' selected';
      }
      if (submit) {
        submit.disabled = n === 0;
      }
    }

    function setAll(value) {
      for (var i = 0; i < boxes.length; i++) {
        boxes[i].checked = value;
      }
      refresh();
    }

    form.addEventListener('change', function (event) {
      if (event.target && event.target.hasAttribute && event.target.hasAttribute('data-activity-check')) {
        refresh();
      }
    });
    form.addEventListener('click', function (event) {
      var target = event.target && event.target.closest ? event.target : null;
      if (!target) {
        return;
      }
      if (target.closest('[data-activity-select-all]')) {
        setAll(true);
      } else if (target.closest('[data-activity-clear]')) {
        setAll(false);
      }
    });
    form.addEventListener('submit', function (event) {
      var any = false;
      for (var i = 0; i < boxes.length; i++) {
        if (boxes[i].checked) {
          any = true;
          break;
        }
      }
      if (!any) {
        event.preventDefault();
      }
    });
    refresh();
  }

  var forms = document.querySelectorAll('form[data-activity-form]');
  for (var i = 0; i < forms.length; i++) {
    init(forms[i]);
  }
})();
