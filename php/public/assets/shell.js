/* Services sheet behaviour from src/components/AppShell.tsx (moreOpen state). Plain script, no framework. */
(function () {
  var sheet = document.querySelector('[data-sheet]');
  var backdrop = document.querySelector('[data-sheet-backdrop]');
  var toggle = document.querySelector('[data-sheet-toggle]');
  if (!sheet) return;

  function setOpen(open) {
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
    if (target.closest('[data-sheet-open]')) { setOpen(true); return; }
    if (target.closest('[data-sheet-toggle]')) { setOpen(sheet.hidden); return; }
    if (target.closest('[data-sheet-close]') || target.closest('[data-sheet-backdrop]')) { setOpen(false); return; }
    if (!sheet.hidden && target.closest('[data-sheet] a')) { setOpen(false); }
  });
})();
