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

