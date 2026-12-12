/**
 * CineMagic Interactive Seat Selection:
 * Tiered pricing (Classic / Prime / Recliner VIP), Quick-Pick groups, Keyboard navigation,
 * Live 12s polling, Snacks & Combos stepper, Real Promo Code validation, and Payment Checkout Modal.
 */
(function () {
  var app = document.getElementById('seat-app');
  if (!app) return;

  var showId = app.dataset.showId;
  var basePrice = parseFloat(app.dataset.price || '0');
  var maxSeats = parseInt(app.dataset.maxSeats || '8', 10);
  var totalRows = parseInt(app.dataset.rows || '1', 10);
  var totalCols = parseInt(app.dataset.cols || '1', 10);
  var aisleAfter = parseInt(app.dataset.aisleAfter || '0', 10);
  var pollUrl = app.dataset.pollUrl || '';
  var couponUrl = app.dataset.couponUrl || '';
  var isGuest = app.dataset.isGuest === '1';
  var loginUrl = app.dataset.loginUrl || 'login.php';
  var storageKey = 'cinepass_seats_' + showId;
  var csrfToken = document.body.dataset.csrf || '';

  var seatGrid = document.getElementById('seat-grid');
  var stubPanel = document.getElementById('stub-panel');
  var stubExpandBtn = document.getElementById('stub-expand-btn');
  var stubMobileSummary = document.getElementById('stub-mobile-summary');
  var stubCountEl = document.getElementById('stub-count');
  var stubSeatsEl = document.getElementById('stub-seats');
  var stubSeatsSubEl = document.getElementById('stub-seats-sub');
  var stubSnacksRow = document.getElementById('stub-snacks-row');
  var stubSnacksSubEl = document.getElementById('stub-snacks-sub');
  var stubDiscountRow = document.getElementById('stub-discount-row');
  var stubPromoLabel = document.getElementById('stub-promo-label');
  var stubDiscountVal = document.getElementById('stub-discount-val');
  var stubPointsRow = document.getElementById('stub-points-row');
  var stubPointsUsed = document.getElementById('stub-points-used');
  var stubPointsVal = document.getElementById('stub-points-val');
  var redeemPointsChk = document.getElementById('redeem-points-chk');
  var redeemPointsInput = document.getElementById('redeem-points-input');
  var stubTotalEl = document.getElementById('stub-total');

  var seatsInput = document.getElementById('seats-input');
  var snacksInput = document.getElementById('snacks-input');
  var promoCodeInput = document.getElementById('promo-code-input');
  var paymentMethodInput = document.getElementById('payment-method-input');

  var promoInput = document.getElementById('promo-input');
  var promoApplyBtn = document.getElementById('promo-apply-btn');
  var promoMsg = document.getElementById('promo-msg');

  var desktopBtn = document.getElementById('desktop-continue-btn');
  var mobileBtn = document.getElementById('mobile-continue-btn');
  var bookingForm = document.getElementById('booking-form');
  var pollBanner = document.getElementById('poll-banner');
  var liveAnnouncer = document.getElementById('seat-live-announcer');

  // Payment modal elements
  var payModal = document.getElementById('payment-modal');
  var paySeatsText = document.getElementById('pay-seats-text');
  var payTotalText = document.getElementById('pay-total-text');
  var payConfirmBtn = document.getElementById('pay-confirm-btn');
  var payCancelBtn = document.getElementById('pay-cancel-btn');
  var payCloseBtn = document.getElementById('pay-close-btn');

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
  var snackQty = {}; // snackId -> qty
  var snackPrices = {}; // snackId -> price
  var appliedCoupon = null; // { code, discount }
  var isClosed = false;
  var isSubmitting = false;

  document.querySelectorAll('.snack-card').forEach(function (card) {
    var sid = card.dataset.snackId;
    snackPrices[sid] = parseFloat(card.dataset.snackPrice || '0');
    snackQty[sid] = 0;
  });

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

  function getSeatPrice(label) {
    var btn = buttonByLabel[label];
    if (btn && btn.dataset.seatPrice) {
      return parseFloat(btn.dataset.seatPrice);
    }
    return basePrice;
  }

  function computeTotals() {
    var seatsSub = 0;
    selected.forEach(function (lbl) {
      seatsSub += getSeatPrice(lbl);
    });
    var snacksSub = 0;
    Object.keys(snackQty).forEach(function (sid) {
      var q = snackQty[sid] || 0;
      if (q > 0) snacksSub += q * (snackPrices[sid] || 0);
    });
    var subtotal = seatsSub + snacksSub;
    var discount = appliedCoupon ? Math.min(appliedCoupon.discount, subtotal) : 0;
    var afterPromo = Math.max(0, subtotal - discount);
    var pointsUsed = 0;
    var pointsDiscount = 0;
    if (redeemPointsChk && redeemPointsChk.checked && afterPromo > 0) {
      var availPts = parseInt(redeemPointsChk.dataset.userPoints || '0', 10);
      var maxPtsByAmt = Math.floor(afterPromo / 5);
      pointsUsed = Math.max(0, Math.min(availPts, maxPtsByAmt));
      pointsDiscount = pointsUsed * 5;
    }
    var grandTotal = Math.max(0, afterPromo - pointsDiscount);
    return {
      seatsSub: seatsSub,
      snacksSub: snacksSub,
      subtotal: subtotal,
      discount: discount,
      pointsUsed: pointsUsed,
      pointsDiscount: pointsDiscount,
      grandTotal: grandTotal
    };
  }

  function saveSelection() {
    try {
      sessionStorage.setItem(storageKey, JSON.stringify(selected));
    } catch (err) {}
  }

  function updateUI(announce) {
    selected = sortSeats(selected);
    saveSelection();

    seatButtons.forEach(function (btn) {
      var label = btn.dataset.seat;
      var col = btn.dataset.col;
      var price = getSeatPrice(label);
      var tier = btn.dataset.tier || 'Classic';
      var shape = btn.querySelector('.seat-shape');
      var taken = btn.classList.contains('is-taken');
      var isSel = !taken && selected.indexOf(label) !== -1;

      btn.classList.toggle('is-selected', isSel);
      btn.setAttribute('aria-pressed', isSel ? 'true' : 'false');

      if (taken) {
        btn.disabled = true;
        btn.setAttribute('tabindex', '-1');
        if (shape) shape.innerHTML = '&times;';
        btn.setAttribute('aria-label', 'Row ' + label.charAt(0) + ' seat ' + col + ', taken');
      } else if (isClosed) {
        btn.disabled = true;
        if (shape) shape.textContent = isSel ? '✓' : col;
      } else {
        btn.disabled = false;
        btn.removeAttribute('tabindex');
        if (shape) shape.textContent = isSel ? '✓' : col;
        btn.setAttribute(
          'aria-label',
          'Row ' + label.charAt(0) + ' seat ' + col + ', ' + tier + ', ' + (isSel ? 'selected' : 'available') + ', ' + formatINR(price)
        );
      }
    });

    var count = selected.length;
    var totals = computeTotals();
    var seatListStr = count > 0 ? selected.join(', ') : '—';

    if (stubCountEl) stubCountEl.textContent = String(count);
    if (stubSeatsEl) stubSeatsEl.textContent = seatListStr;
    if (stubSeatsSubEl) stubSeatsSubEl.textContent = formatINR(totals.seatsSub);

    if (stubSnacksRow && stubSnacksSubEl) {
      stubSnacksRow.style.display = totals.snacksSub > 0 ? '' : 'none';
      stubSnacksSubEl.textContent = formatINR(totals.snacksSub);
    }
    if (stubDiscountRow && stubDiscountVal && stubPromoLabel) {
      if (appliedCoupon && totals.discount > 0) {
        stubDiscountRow.style.display = '';
        stubPromoLabel.textContent = appliedCoupon.code;
        stubDiscountVal.textContent = '-' + formatINR(totals.discount);
      } else {
        stubDiscountRow.style.display = 'none';
      }
    }
    if (stubPointsRow && stubPointsUsed && stubPointsVal) {
      if (totals.pointsUsed > 0) {
        stubPointsRow.style.display = '';
        stubPointsUsed.textContent = String(totals.pointsUsed);
        stubPointsVal.textContent = '-' + formatINR(totals.pointsDiscount);
      } else {
        stubPointsRow.style.display = 'none';
      }
    }
    if (redeemPointsInput) {
      redeemPointsInput.value = (redeemPointsChk && redeemPointsChk.checked && totals.pointsUsed > 0) ? '1' : '0';
    }

    var totalStr = formatINR(totals.grandTotal);
    if (stubTotalEl) stubTotalEl.textContent = totalStr;
    if (stubMobileSummary) {
      stubMobileSummary.textContent = count + (count === 1 ? ' seat · ' : ' seats · ') + totalStr;
    }

    if (seatsInput) seatsInput.value = selected.join(',');
    if (snacksInput) {
      var cleanSnacks = {};
      Object.keys(snackQty).forEach(function (sid) {
        if (snackQty[sid] > 0) cleanSnacks[sid] = snackQty[sid];
      });
      snacksInput.value = JSON.stringify(cleanSnacks);
    }
    if (promoCodeInput) {
      promoCodeInput.value = appliedCoupon ? appliedCoupon.code : '';
    }

    var disabled = isClosed || count === 0 || isSubmitting;
    if (desktopBtn) desktopBtn.disabled = disabled;
    if (mobileBtn) mobileBtn.disabled = disabled;

    if (announce && liveAnnouncer) {
      liveAnnouncer.textContent = count + (count === 1 ? ' seat selected, ' : ' seats selected, ') + totalStr;
    }
  }

  function clearCouponSilently() {
    if (appliedCoupon) {
      appliedCoupon = null;
      if (promoMsg) {
        promoMsg.textContent = 'Selection changed — re-apply promo code if needed.';
        promoMsg.className = 'promo-msg muted';
      }
    }
  }

  function toggleSeat(label) {
    if (isClosed || isSubmitting) return;
    var btn = buttonByLabel[label];
    if (!btn || btn.classList.contains('is-taken')) return;

    var idx = selected.indexOf(label);
    if (idx !== -1) {
      selected.splice(idx, 1);
      clearCouponSilently();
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
    clearCouponSilently();
    updateUI(true);
  }

  // Seat grid click
  seatGrid.addEventListener('click', function (ev) {
    var btn = ev.target.closest('.seat-hit');
    if (!btn || btn.disabled) return;
    toggleSeat(btn.dataset.seat);
  });

  // Keyboard arrow navigation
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

  // Snacks stepper interactions
  document.querySelectorAll('.snack-card').forEach(function (card) {
    var sid = card.dataset.snackId;
    var qtyEl = card.querySelector('[data-snack-qty]');
    var inc = card.querySelector('.snack-inc');
    var dec = card.querySelector('.snack-dec');

    if (inc) {
      inc.addEventListener('click', function () {
        if ((snackQty[sid] || 0) >= 10) return;
        snackQty[sid] = (snackQty[sid] || 0) + 1;
        if (qtyEl) qtyEl.textContent = String(snackQty[sid]);
        card.classList.toggle('is-active', snackQty[sid] > 0);
        clearCouponSilently();
        updateUI(false);
      });
    }
    if (dec) {
      dec.addEventListener('click', function () {
        if ((snackQty[sid] || 0) <= 0) return;
        snackQty[sid] = snackQty[sid] - 1;
        if (qtyEl) qtyEl.textContent = String(snackQty[sid]);
        card.classList.toggle('is-active', snackQty[sid] > 0);
        clearCouponSilently();
        updateUI(false);
      });
    }
  });

  // Promo code validation
  if (promoApplyBtn && promoInput && couponUrl) {
    promoApplyBtn.addEventListener('click', function () {
      var code = promoInput.value.trim().toUpperCase();
      if (!code) {
        if (promoMsg) {
          promoMsg.textContent = 'Enter a promo code first.';
          promoMsg.className = 'promo-msg is-err';
        }
        return;
      }
      var totals = computeTotals();
      if (totals.seatsSub <= 0) {
        if (promoMsg) {
          promoMsg.textContent = 'Please select at least 1 seat first.';
          promoMsg.className = 'promo-msg is-err';
        }
        return;
      }
      var fd = new FormData();
      fd.append('csrf_token', csrfToken);
      fd.append('code', code);
      fd.append('subtotal', totals.subtotal.toFixed(2));

      promoApplyBtn.disabled = true;
      fetch(couponUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data && data.ok) {
            appliedCoupon = { code: data.code, discount: parseFloat(data.discount || '0') };
            if (promoMsg) {
              promoMsg.textContent = data.message || 'Promo applied!';
              promoMsg.className = 'promo-msg is-ok';
            }
            if (window.cineToast) window.cineToast(data.message || 'Promo applied!', 'ok');
          } else {
            appliedCoupon = null;
            if (promoMsg) {
              promoMsg.textContent = (data && data.message) ? data.message : 'Invalid promo code.';
              promoMsg.className = 'promo-msg is-err';
            }
          }
          updateUI(false);
        })
        .catch(function () {
          if (promoMsg) {
            promoMsg.textContent = 'Could not verify promo code right now.';
            promoMsg.className = 'promo-msg is-err';
          }
        })
        .finally(function () {
          promoApplyBtn.disabled = false;
        });
    });
  }

  // Quick-pick helpers
  function isAvailable(r, c) {
    var btn = buttonMatrix[r] && buttonMatrix[r][c];
    return Boolean(btn && !btn.classList.contains('is-taken'));
  }

  function rowOrderFromMiddle() {
    var mid = (totalRows - 1) / 2;
    var rows = [];
    for (var r = 0; r < totalRows; r++) rows.push(r);
    rows.sort(function (a, b) { return Math.abs(a - mid) - Math.abs(b - mid); });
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
        if (aisleAfter > 0 && start <= aisleAfter && end > aisleAfter) continue;
        var ok = true;
        for (var c = start; c <= end; c++) {
          if (!isAvailable(r, c)) { ok = false; break; }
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
      if (window.cineToast) window.cineToast('No ' + count + ' seats together. Try fewer seats or another show.', 'warn');
      return;
    }
    selected = bestGroup;
    clearCouponSilently();
    updateUI(true);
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
          clearCouponSilently();
          updateUI(true);
          return;
        }
      }
    }
    if (window.cineToast) window.cineToast('No seats available for this show.', 'warn');
  }

  var aiInsightEl = document.getElementById('ai-seat-insight');

  function pickAIBestView() {
    // Optical sweet spot: ~65% row depth from screen + dead-center column + avoiding taken neighbors
    var idealRow = Math.min(totalRows - 1, Math.max(0, (totalRows - 1) * 0.65));
    var midCol = (totalCols + 1) / 2;
    var pairCount = selected.length >= 2 && selected.length <= 4 ? selected.length : 2;
    var bestGroup = null;
    var bestScore = -Infinity;
    var bestTier = 'Prime';
    var bestNeighborsFree = true;

    function searchGroup(cnt) {
      for (var r = 0; r < totalRows; r++) {
        for (var start = 1; start <= totalCols - cnt + 1; start++) {
          var end = start + cnt - 1;
          if (aisleAfter > 0 && start <= aisleAfter && end > aisleAfter) continue;
          var allOk = true;
          for (var c = start; c <= end; c++) {
            if (!isAvailable(r, c)) { allOk = false; break; }
          }
          if (!allOk) continue;

          var rowPenalty = Math.abs(r - idealRow) * 14;
          var colPenalty = Math.abs(((start + end) / 2) - midCol) * 6;
          var leftTaken = start > 1 && !isAvailable(r, start - 1);
          var rightTaken = end < totalCols && !isAvailable(r, end + 1);
          var neighborBonus = (!leftTaken && !rightTaken) ? 10 : ((!leftTaken || !rightTaken) ? 4 : 0);
          var score = 100 - rowPenalty - colPenalty + neighborBonus;

          if (score > bestScore) {
            bestScore = score;
            bestGroup = [];
            for (var k = start; k <= end; k++) bestGroup.push(buttonMatrix[r][k].dataset.seat);
            bestTier = buttonMatrix[r][start].dataset.tier || 'Prime';
            bestNeighborsFree = (!leftTaken && !rightTaken);
          }
        }
      }
    }

    searchGroup(pairCount);
    if (!bestGroup && pairCount > 1) searchGroup(1);

    if (!bestGroup) {
      if (window.cineToast) window.cineToast('No available seats left for AI recommendation.', 'warn');
      return;
    }

    selected = bestGroup;
    clearCouponSilently();
    updateUI(true);
    var pct = Math.max(82, Math.min(99, Math.round(bestScore)));
    var msg = '✨ AI Selected ' + bestGroup.join(', ') + ' — ' + pct + '% Optical Sweet Spot (' + bestTier + ' Row' + (bestNeighborsFree ? ', Open Neighbors' : '') + ')';
    if (aiInsightEl) {
      aiInsightEl.textContent = msg;
      aiInsightEl.style.display = '';
    }
    if (window.cineToast) window.cineToast(msg, 'ok');
  }

  document.querySelectorAll('.qp-btn').forEach(function (chip) {
    chip.addEventListener('click', function () {
      if (isClosed || isSubmitting) return;
      var mode = chip.dataset.qp;
      if (mode === 'ai') pickAIBestView();
      else if (mode === 'best') pickTogether(1);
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

  // Payment modal & final AJAX submission with live seat-conflict handling
  var seatConflictAlert = document.getElementById('seat-conflict-alert');
  var defaultDesktopLabel = desktopBtn ? desktopBtn.innerHTML : 'Proceed to Pay &rarr;';
  var defaultMobileLabel = mobileBtn ? mobileBtn.innerHTML : 'Continue &rarr;';
  var defaultPayLabel = payConfirmBtn ? payConfirmBtn.innerHTML : 'Pay &amp; Confirm Tickets';

  function resetSubmitButtons() {
    isSubmitting = false;
    if (desktopBtn) desktopBtn.innerHTML = defaultDesktopLabel;
    if (mobileBtn) mobileBtn.innerHTML = defaultMobileLabel;
    if (payConfirmBtn) {
      payConfirmBtn.disabled = false;
      payConfirmBtn.innerHTML = defaultPayLabel;
    }
    updateUI(false);
  }

  function applyTakenSeatList(takenList) {
    if (!Array.isArray(takenList)) return;
    var takenSet = {};
    takenList.forEach(function (s) { takenSet[s] = true; });
    seatButtons.forEach(function (btn) {
      var label = btn.dataset.seat;
      var nowTaken = Boolean(takenSet[label]);
      btn.classList.toggle('is-taken', nowTaken);
      if (nowTaken) {
        var idx = selected.indexOf(label);
        if (idx !== -1) selected.splice(idx, 1);
      }
    });
  }

  function finalizeBooking() {
    if (isClosed || isSubmitting || selected.length === 0 || !bookingForm) return;
    isSubmitting = true;
    updateUI(false);
    if (seatConflictAlert) seatConflictAlert.style.display = 'none';

    var chosenPay = document.querySelector('input[name="pay_mode"]:checked');
    if (paymentMethodInput && chosenPay) {
      paymentMethodInput.value = chosenPay.value;
    }

    [desktopBtn, mobileBtn, payConfirmBtn].forEach(function (b) {
      if (!b) return;
      b.disabled = true;
      b.innerHTML = '<span class="spinner" aria-hidden="true"></span> Booking...';
    });

    var fd = new FormData(bookingForm);
    fetch(bookingForm.getAttribute('action') || 'book.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    })
      .then(function (resp) {
        return resp.json().catch(function () {
          return { ok: false, error_type: 'server_error', message: 'Unexpected server response. Please try again.' };
        });
      })
      .then(function (data) {
        if (data && data.ok && data.redirect) {
          window.location.href = data.redirect;
          return;
        }

        if (payModal && payModal.open) payModal.close();

        var errType = (data && data.error_type) ? data.error_type : 'general';
        var errMsg = (data && data.message) ? data.message : 'Could not complete booking. Please try again.';

        if (errType === 'auth' && data.redirect) {
          saveSelection();
          window.location.href = data.redirect;
          return;
        }

        if (errType === 'seat_taken') {
          if (Array.isArray(data.all_taken)) {
            applyTakenSeatList(data.all_taken);
          } else if (Array.isArray(data.taken_seats)) {
            data.taken_seats.forEach(function (lbl) {
              var b = buttonByLabel[lbl];
              if (b) b.classList.add('is-taken');
              var ix = selected.indexOf(lbl);
              if (ix !== -1) selected.splice(ix, 1);
            });
          }
          clearCouponSilently();
          resetSubmitButtons();
          pollSeats();

          var swalTitle = (data && data.title) ? data.title : 'Seat Already Booked!';
          var swalText = errMsg || 'Sorry, this seat has just been booked by another user. Please select a different seat.';

          if (typeof window.Swal !== 'undefined' && typeof window.Swal.fire === 'function') {
            window.Swal.fire({
              icon: 'warning',
              title: swalTitle,
              text: swalText,
              confirmButtonText: 'Back to Seat Selection',
              confirmButtonColor: '#2563EB',
              allowOutsideClick: false
            }).then(function () {
              pollSeats();
              if (seatGrid && typeof seatGrid.scrollIntoView === 'function') {
                seatGrid.scrollIntoView({ behavior: 'smooth', block: 'center' });
              }
            });
          } else {
            if (seatConflictAlert) {
              seatConflictAlert.textContent = swalText;
              seatConflictAlert.style.display = '';
            }
            if (window.cineToast) window.cineToast(swalText, 'danger');
          }
          return;
        }

        if (errType === 'concurrency_retry') {
          if (Array.isArray(data.all_taken)) {
            applyTakenSeatList(data.all_taken);
          }
          resetSubmitButtons();
          pollSeats();
          if (typeof window.Swal !== 'undefined' && typeof window.Swal.fire === 'function') {
            window.Swal.fire({
              icon: 'info',
              title: 'Please Try Again',
              text: errMsg,
              confirmButtonText: 'Back to Seat Selection',
              confirmButtonColor: '#2563EB'
            });
          } else if (window.cineToast) {
            window.cineToast(errMsg, 'warn');
          }
          return;
        }

        if (errType === 'coupon_error') {
          appliedCoupon = null;
          if (promoMsg) {
            promoMsg.textContent = errMsg;
            promoMsg.className = 'promo-msg is-err';
          }
          if (window.cineToast) window.cineToast(errMsg, 'warn');
          resetSubmitButtons();
          return;
        }

        if (window.cineToast) window.cineToast(errMsg, 'danger');
        resetSubmitButtons();
      })
      .catch(function () {
        if (payModal && payModal.open) payModal.close();
        if (window.cineToast) window.cineToast('Network error while booking. Please check your connection and try again.', 'danger');
        resetSubmitButtons();
      });
  }

  function startContinue() {
    if (isClosed || isSubmitting || selected.length === 0) return;
    if (isGuest) {
      saveSelection();
      window.location.href = loginUrl;
      return;
    }
    if (payModal && typeof payModal.showModal === 'function') {
      var totals = computeTotals();
      if (paySeatsText) paySeatsText.textContent = selected.join(', ');
      if (payTotalText) payTotalText.textContent = formatINR(totals.grandTotal);
      payModal.showModal();
    } else {
      finalizeBooking();
    }
  }

  if (desktopBtn) desktopBtn.addEventListener('click', startContinue);
  if (mobileBtn) mobileBtn.addEventListener('click', startContinue);
  if (redeemPointsChk) redeemPointsChk.addEventListener('change', function () { updateUI(false); });
  if (payConfirmBtn) payConfirmBtn.addEventListener('click', finalizeBooking);
  if (payCancelBtn && payModal) payCancelBtn.addEventListener('click', function () { payModal.close(); });
  if (payCloseBtn && payModal) payCloseBtn.addEventListener('click', function () { payModal.close(); });

  document.querySelectorAll('.pay-method-opt').forEach(function (lbl) {
    lbl.addEventListener('click', function () {
      document.querySelectorAll('.pay-method-opt').forEach(function (x) { x.classList.remove('is-active'); });
      lbl.classList.add('is-active');
    });
  });

  // Restore selection
  (function restoreInitial() {
    var initial = null;
    if (app.dataset.restoreSeats) {
      try { initial = JSON.parse(app.dataset.restoreSeats); } catch (e) { initial = null; }
    }
    if (!Array.isArray(initial)) {
      try {
        var raw = sessionStorage.getItem(storageKey);
        if (raw) initial = JSON.parse(raw);
      } catch (e2) { initial = []; }
    }
    if (Array.isArray(initial)) {
      selected = initial.filter(function (label) {
        var btn = buttonByLabel[label];
        return Boolean(btn && !btn.classList.contains('is-taken'));
      }).slice(0, maxSeats);
    }
    updateUI(false);
  })();

  // Live availability polling every 12 seconds
  function pollSeats() {
    if (document.hidden || !pollUrl || isSubmitting) return;
    fetch(pollUrl, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (resp) {
        if (!resp.ok) throw new Error('HTTP ' + resp.status);
        return resp.json();
      })
      .then(function (data) {
        if (pollBanner && !data.closed) pollBanner.classList.remove('is-visible');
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
