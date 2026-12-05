/**
 * Interactive seat selection, quick-pick groups, keyboard grid navigation,
 * live 12s availability polling, and sessionStorage persistence.
 */
(function () {
  var app = document.getElementById('seat-app');
  if (!app) return;

  var showId = app.dataset.showId;
  var seatPrice = parseFloat(app.dataset.price || '0');
  var maxSeats = parseInt(app.dataset.maxSeats || '8', 10);
  var totalRows = parseInt(app.dataset.rows || '1', 10);
  var totalCols = parseInt(app.dataset.cols || '1', 10);
  var aisleAfter = parseInt(app.dataset.aisleAfter || '0', 10);
  var pollUrl = app.dataset.pollUrl || '';
  var isGuest = app.dataset.isGuest === '1';
  var loginUrl = app.dataset.loginUrl || 'login.php';
  var storageKey = 'cinepass_seats_' + showId;

  var seatGrid = document.getElementById('seat-grid');
  var stubPanel = document.getElementById('stub-panel');
  var stubExpandBtn = document.getElementById('stub-expand-btn');
  var stubMobileSummary = document.getElementById('stub-mobile-summary');
  var stubCountEl = document.getElementById('stub-count');
  var stubSeatsEl = document.getElementById('stub-seats');
  var stubTotalEl = document.getElementById('stub-total');
  var seatsInput = document.getElementById('seats-input');
  var desktopBtn = document.getElementById('desktop-continue-btn');
  var mobileBtn = document.getElementById('mobile-continue-btn');
  var bookingForm = document.getElementById('booking-form');
  var pollBanner = document.getElementById('poll-banner');
  var liveAnnouncer = document.getElementById('seat-live-announcer');

  var seatButtons = Array.prototype.slice.call(seatGrid.querySelectorAll('.seat-hit'));
  var buttonByLabel = {};
  var buttonMatrix = [];
  for (var r = 0; r < totalRows; r++) {
    buttonMatrix[r] = [];
  }
  seatButtons.forEach(function (btn) {
    var label = btn.dataset.seat;
    var row = parseInt(btn.dataset.row, 10);
    var col = parseInt(btn.dataset.col, 10);
    buttonByLabel[label] = btn;
    if (buttonMatrix[row]) {
      buttonMatrix[row][col] = btn;
    }
  });

  var selected = [];
  var isClosed = false;
  var isSubmitting = false;

  function formatINR(amount) {
    var fixed = Math.abs(amount).toFixed(2);
    var parts = fixed.split('.');
    var intPart = parts[0];
    if (intPart.length > 3) {
      var last3 = intPart.slice(-3);
      var rest = intPart.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
      intPart = rest + ',' + last3;
    }
    return (amount < 0 ? '-' : '') + '₹' + intPart + '.' + parts[1];
  }

  function sortSeats(list) {
    return list.slice().sort(function (a, b) {
      var ra = a.charCodeAt(0) - b.charCodeAt(0);
      if (ra !== 0) return ra;
      return parseInt(a.slice(1), 10) - parseInt(b.slice(1), 10);
    });
  }

  function saveSelection() {
    try {
      sessionStorage.setItem(storageKey, JSON.stringify(selected));
    } catch (err) {
      // Ignore storage quota errors
    }
  }

  function updateUI(announce) {
    selected = sortSeats(selected);
    saveSelection();

    seatButtons.forEach(function (btn) {
      var label = btn.dataset.seat;
      var col = btn.dataset.col;
      var shape = btn.querySelector('.seat-shape');
      var taken = btn.classList.contains('is-taken');
      var isSel = !taken && selected.indexOf(label) !== -1;

      btn.classList.toggle('is-selected', isSel);
      btn.setAttribute('aria-pressed', isSel ? 'true' : 'false');

      if (taken) {
        btn.disabled = true;
        btn.setAttribute('tabindex', '-1');
        if (shape) shape.innerHTML = '&times;';
        btn.setAttribute('aria-label', 'Row ' + label.charAt(0) + ' seat ' + col + ', taken, ' + formatINR(seatPrice));
      } else if (isClosed) {
        btn.disabled = true;
        if (shape) shape.textContent = isSel ? '✓' : col;
      } else {
        btn.disabled = false;
        btn.removeAttribute('tabindex');
        if (shape) shape.textContent = isSel ? '✓' : col;
        btn.setAttribute(
          'aria-label',
          'Row ' + label.charAt(0) + ' seat ' + col + ', ' + (isSel ? 'selected' : 'available') + ', ' + formatINR(seatPrice)
        );
      }
    });

    var count = selected.length;
    var totalStr = formatINR(count * seatPrice);
    var seatListStr = count > 0 ? selected.join(', ') : '—';

    if (stubCountEl) stubCountEl.textContent = String(count);
    if (stubSeatsEl) stubSeatsEl.textContent = seatListStr;
    if (stubTotalEl) stubTotalEl.textContent = totalStr;
    if (stubMobileSummary) {
      stubMobileSummary.textContent = count + (count === 1 ? ' seat · ' : ' seats · ') + totalStr;
    }
    if (seatsInput) seatsInput.value = selected.join(',');

    var disabled = isClosed || count === 0 || isSubmitting;
    if (desktopBtn) desktopBtn.disabled = disabled;
    if (mobileBtn) mobileBtn.disabled = disabled;

    if (announce && liveAnnouncer) {
      liveAnnouncer.textContent = count + (count === 1 ? ' seat selected, ' : ' seats selected, ') + totalStr;
    }
  }

  function toggleSeat(label) {
    if (isClosed || isSubmitting) return;
    var btn = buttonByLabel[label];
    if (!btn || btn.classList.contains('is-taken')) return;

    var idx = selected.indexOf(label);
    if (idx !== -1) {
      selected.splice(idx, 1);
      updateUI(true);
      return;
    }
    if (selected.length >= maxSeats) {
      if (window.cineToast) {
        window.cineToast('Max ' + maxSeats + ' seats per booking', 'warn');
      }
      return;
    }
    selected.push(label);
    updateUI(true);
  }

  // Click handler
  seatGrid.addEventListener('click', function (ev) {
    var btn = ev.target.closest('.seat-hit');
    if (!btn || btn.disabled) return;
    toggleSeat(btn.dataset.seat);
  });

  // Keyboard arrow navigation across non-taken seats
  seatGrid.addEventListener('keydown', function (ev) {
    var btn = ev.target.closest('.seat-hit');
    if (!btn) return;
    var r = parseInt(btn.dataset.row, 10);
    var c = parseInt(btn.dataset.col, 10);
    var dr = 0;
    var dc = 0;
    if (ev.key === 'ArrowRight') dc = 1;
    else if (ev.key === 'ArrowLeft') dc = -1;
    else if (ev.key === 'ArrowDown') dr = 1;
    else if (ev.key === 'ArrowUp') dr = -1;
    else return;

    ev.preventDefault();
    var nr = r + dr;
    var nc = c + dc;
    while (nr >= 0 && nr < totalRows && nc >= 1 && nc <= totalCols) {
      var candidate = buttonMatrix[nr] && buttonMatrix[nr][nc];
      if (candidate && !candidate.disabled) {
        candidate.focus();
        return;
      }
      nr += dr;
      nc += dc;
    }
  });

  // Quick-pick helpers
  function isAvailable(r, c) {
    var btn = buttonMatrix[r] && buttonMatrix[r][c];
    return Boolean(btn && !btn.classList.contains('is-taken'));
  }

  function rowOrderFromMiddle() {
    var mid = (totalRows - 1) / 2;
    var rows = [];
    for (var r = 0; r < totalRows; r++) rows.push(r);
    rows.sort(function (a, b) {
      return Math.abs(a - mid) - Math.abs(b - mid);
    });
    return rows;
  }

  function pickTogether(count) {
    var rows = rowOrderFromMiddle();
    var midCol = (totalCols + 1) / 2;
    var bestGroup = null;
    var bestScore = Infinity;

    rows.forEach(function (r) {
      var rowDist = Math.abs(r - (totalRows - 1) / 2);
      for (var start = 1; start <= totalCols - count + 1; start++) {
        var end = start + count - 1;
        // Never cross an aisle
        if (aisleAfter > 0 && start <= aisleAfter && end > aisleAfter) {
          continue;
        }
        var ok = true;
        for (var c = start; c <= end; c++) {
          if (!isAvailable(r, c)) {
            ok = false;
            break;
          }
        }
        if (ok) {
          var groupCenter = (start + end) / 2;
          var score = rowDist * 10 + Math.abs(groupCenter - midCol);
          if (score < bestScore) {
            bestScore = score;
            bestGroup = [];
            for (var k = start; k <= end; k++) {
              bestGroup.push(buttonMatrix[r][k].dataset.seat);
            }
          }
        }
      }
    });

    if (!bestGroup) {
      if (window.cineToast) {
        window.cineToast('No ' + count + ' seats together. Try fewer seats or another show.', 'warn');
      }
      return;
    }
    selected = bestGroup;
    updateUI(true);
  }

  function pickBestAvailable() {
    pickTogether(1);
  }

  function pickBackRow() {
    var midCol = (totalCols + 1) / 2;
    for (var r = totalRows - 1; r >= 0; r--) {
      var cols = [];
      for (var c = 1; c <= totalCols; c++) cols.push(c);
      cols.sort(function (a, b) { return Math.abs(a - midCol) - Math.abs(b - midCol); });
      for (var i = 0; i < cols.length; i++) {
        if (isAvailable(r, cols[i])) {
          selected = [buttonMatrix[r][cols[i]].dataset.seat];
          updateUI(true);
          return;
        }
      }
    }
    if (window.cineToast) {
      window.cineToast('No seats available for this show.', 'warn');
    }
  }

  document.querySelectorAll('.qp-btn').forEach(function (chip) {
    chip.addEventListener('click', function () {
      if (isClosed || isSubmitting) return;
      var mode = chip.dataset.qp;
      if (mode === 'best') pickBestAvailable();
      else if (mode === 'back') pickBackRow();
      else {
        var n = parseInt(mode, 10);
        if (n >= 1 && n <= maxSeats) pickTogether(n);
      }
    });
  });

  // Mobile stub expand/collapse
  if (stubExpandBtn && stubPanel) {
    stubExpandBtn.addEventListener('click', function () {
      var expanded = stubPanel.classList.toggle('is-expanded');
      stubExpandBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    });
  }

  // Submit / Continue action
  function startSubmit() {
    if (isClosed || isSubmitting || selected.length === 0) return;
    if (isGuest) {
      saveSelection();
      window.location.href = loginUrl;
      return;
    }
    if (!bookingForm) return;
    isSubmitting = true;
    if (seatsInput) seatsInput.value = selected.join(',');

    [desktopBtn, mobileBtn].forEach(function (b) {
      if (!b) return;
      b.disabled = true;
      b.innerHTML = '<span class="spinner" aria-hidden="true"></span> Booking...';
    });
    bookingForm.submit();
  }

  if (bookingForm) {
    bookingForm.addEventListener('submit', function (ev) {
      if (isSubmitting) {
        ev.preventDefault();
        return;
      }
      if (selected.length === 0 || isClosed) {
        ev.preventDefault();
        return;
      }
      isSubmitting = true;
      if (seatsInput) seatsInput.value = selected.join(',');
      [desktopBtn, mobileBtn].forEach(function (b) {
        if (!b) return;
        b.disabled = true;
        b.innerHTML = '<span class="spinner" aria-hidden="true"></span> Booking...';
      });
    });
  } else if (desktopBtn) {
    desktopBtn.addEventListener('click', startSubmit);
  }

  if (mobileBtn) {
    mobileBtn.addEventListener('click', startSubmit);
  }

  // Restore selection (server redirect takes priority, else sessionStorage)
  (function restoreInitial() {
    var initial = null;
    if (app.dataset.restoreSeats) {
      try {
        initial = JSON.parse(app.dataset.restoreSeats);
      } catch (e) {
        initial = null;
      }
    }
    if (!Array.isArray(initial)) {
      try {
        var raw = sessionStorage.getItem(storageKey);
        if (raw) initial = JSON.parse(raw);
      } catch (e2) {
        initial = [];
      }
    }
    if (Array.isArray(initial)) {
      selected = initial.filter(function (label) {
        var btn = buttonByLabel[label];
        return Boolean(btn && !btn.classList.contains('is-taken'));
      }).slice(0, maxSeats);
    }
    updateUI(false);
  })();

  // Live availability polling every 12 seconds (pauses when tab hidden)
  function pollSeats() {
    if (document.hidden || !pollUrl || isSubmitting) return;
    fetch(pollUrl, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (resp) {
        if (!resp.ok) throw new Error('HTTP ' + resp.status);
        return resp.json();
      })
      .then(function (data) {
        if (pollBanner && !data.closed) {
          pollBanner.classList.remove('is-visible');
        }
        if (!data || !Array.isArray(data.taken)) return;

        var takenSet = {};
        data.taken.forEach(function (s) { takenSet[s] = true; });

        var bumped = [];
        seatButtons.forEach(function (btn) {
          var label = btn.dataset.seat;
          var nowTaken = Boolean(takenSet[label]);
          btn.classList.toggle('is-taken', nowTaken);
          if (nowTaken) {
            var idx = selected.indexOf(label);
            if (idx !== -1) {
              selected.splice(idx, 1);
              bumped.push(label);
            }
          }
        });

        if (bumped.length > 0 && window.cineToast) {
          window.cineToast(bumped.join(', ') + ' was taken, pick another', 'warn');
        }

        if (data.closed) {
          isClosed = true;
          if (pollBanner) {
            pollBanner.textContent = 'Booking for this show has closed.';
            pollBanner.classList.add('is-visible');
          }
        }
        updateUI(bumped.length > 0);
      })
      .catch(function () {
        if (pollBanner) {
          pollBanner.textContent = "Can't reach server, retrying…";
          pollBanner.classList.add('is-visible');
        }
      });
  }

  setInterval(pollSeats, 12000);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) pollSeats();
  });
})();
