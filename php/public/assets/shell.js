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

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!(target instanceof Element)) return;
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
})();
