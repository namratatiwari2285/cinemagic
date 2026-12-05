/**
 * Admin UI behaviors: confirm dialogs, Report Builder rule-row cloning & field-type operator toggling,
 * and print triggers.
 */
(function () {
  // 1. Confirm modal for destructive POST forms
  var dialog = document.getElementById('confirm-dialog');
  var msgEl = document.getElementById('confirm-dialog-message');
  var okBtn = document.getElementById('confirm-dialog-ok');
  var cancelBtn = document.getElementById('confirm-dialog-cancel');
  var pendingForm = null;

  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.matches('form[data-confirm]')) return;
    if (form.dataset.confirmed === '1') {
      form.dataset.confirmed = '';
      return;
    }
    ev.preventDefault();
    var text = form.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
    if (dialog && typeof dialog.showModal === 'function') {
      pendingForm = form;
      if (msgEl) msgEl.textContent = text;
      dialog.showModal();
    } else if (window.confirm(text)) {
      form.dataset.confirmed = '1';
      form.submit();
    }
  });

  if (okBtn && dialog) {
    okBtn.addEventListener('click', function () {
      dialog.close();
      if (pendingForm) {
        var f = pendingForm;
        pendingForm = null;
        f.dataset.confirmed = '1';
        f.submit();
      }
    });
  }
  if (cancelBtn && dialog) {
    cancelBtn.addEventListener('click', function () {
      pendingForm = null;
      dialog.close();
    });
  }

  // 2. Print button helper
  document.querySelectorAll('[data-print]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      window.print();
    });
  });

  // 3. Report Builder dynamic rule rows
  var builder = document.getElementById('report-builder-form');
  if (!builder) return;

  var rulesWrap = document.getElementById('rules-container');
  var addBtn = document.getElementById('add-rule-btn');
  var template = document.getElementById('rule-row-template');
  var datasetSelect = document.getElementById('rb-dataset');

  function syncRuleRow(row) {
    var fieldSel = row.querySelector('.rb-field');
    var opSel = row.querySelector('.rb-op');
    var val2Input = row.querySelector('.rb-val2');
    var val1Input = row.querySelector('.rb-val1');
    if (!fieldSel || !opSel) return;

    var opt = fieldSel.options[fieldSel.selectedIndex];
    var fType = opt ? (opt.dataset.type || 'text') : 'text';

    // Show only operators matching field type
    Array.prototype.forEach.call(opSel.options, function (o) {
      var allowed = (o.dataset.types || '').split(',');
      var ok = allowed.indexOf(fType) !== -1;
      o.hidden = !ok;
      o.disabled = !ok;
    });
    if (opSel.selectedOptions[0] && opSel.selectedOptions[0].disabled) {
      var firstValid = Array.prototype.find.call(opSel.options, function (o) { return !o.disabled; });
      if (firstValid) opSel.value = firstValid.value;
    }

    var isBetween = opSel.value === 'between';
    if (val2Input) {
      val2Input.style.display = isBetween ? '' : 'none';
      val2Input.disabled = !isBetween;
    }
    var inputType = (fType === 'date' || fType === 'datetime') ? 'date' : (fType === 'number' ? 'number' : 'text');
    if (val1Input) {
      val1Input.type = inputType;
      if (inputType === 'number') val1Input.step = 'any';
    }
    if (val2Input) {
      val2Input.type = inputType;
      if (inputType === 'number') val2Input.step = 'any';
    }
  }

  function reindexRows() {
    var rows = rulesWrap.querySelectorAll('.rule-row');
    rows.forEach(function (row, idx) {
      row.querySelectorAll('[data-name]').forEach(function (el) {
        el.name = 'rules[' + idx + '][' + el.dataset.name + ']';
      });
    });
  }

  if (rulesWrap) {
    rulesWrap.querySelectorAll('.rule-row').forEach(syncRuleRow);
    rulesWrap.addEventListener('change', function (ev) {
      var row = ev.target.closest('.rule-row');
      if (row) syncRuleRow(row);
    });
    rulesWrap.addEventListener('click', function (ev) {
      var rm = ev.target.closest('.rb-remove-rule');
      if (!rm) return;
      var rows = rulesWrap.querySelectorAll('.rule-row');
      var row = rm.closest('.rule-row');
      if (rows.length <= 1 && row) {
        row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      } else if (row) {
        row.remove();
        reindexRows();
      }
    });
  }

  if (addBtn && template && rulesWrap) {
    addBtn.addEventListener('click', function () {
      var clone = template.content.firstElementChild.cloneNode(true);
      rulesWrap.appendChild(clone);
      reindexRows();
      syncRuleRow(clone);
    });
  }

  if (datasetSelect) {
    datasetSelect.addEventListener('change', function () {
      // Reload clean builder for the chosen dataset
      var base = builder.getAttribute('action') || 'reports.php';
      window.location.href = base + '?dataset=' + encodeURIComponent(datasetSelect.value);
    });
  }
})();
