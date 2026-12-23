/* Admin account activity: checkbox selection with select-all (rendered rows only), clear, count, and a disabled empty submit. */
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
