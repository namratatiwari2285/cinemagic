/**
 * REELORA. — Cinematic Motion, Ambient Particles, Hero Slider, Carousels & UI Polish
 * Lightweight vanilla ES6+ with full prefers-reduced-motion & accessibility support.
 */
(function () {
  var prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ------------------------------------------------------------------------
     1. STICKY HEADER ELEVATION ON SCROLL
     ------------------------------------------------------------------------ */
  var siteHeader = document.querySelector('.site-header');
  if (siteHeader) {
    var onScrollHeader = function () {
      siteHeader.classList.toggle('is-scrolled', window.scrollY > 18);
    };
    window.addEventListener('scroll', onScrollHeader, { passive: true });
    onScrollHeader();
  }

  /* ------------------------------------------------------------------------
     2. FLOATING CINEMA VECTOR ITEMS (POPCORN, TICKET, REEL, CLAPPERBOARD, FILM STRIP, STAR)
     ------------------------------------------------------------------------ */
  var canvas = document.getElementById('reelora-particles');
  if (canvas && !prefersReduced) {
    var ctx = canvas.getContext('2d');
    if (ctx) {
      var dpr = Math.min(window.devicePixelRatio || 1, 2);
      var width = 0;
      var height = 0;
      var items = [];
      var rafId = null;
      var palette = [
        'rgba(255, 89, 56, ',
        'rgba(255, 135, 61, ',
        'rgba(255, 179, 66, ',
        'rgba(255, 225, 106, ',
        'rgba(255, 48, 56, '
      ];
      var types = ['popcorn', 'ticket', 'reel', 'clapper', 'filmstrip', 'star'];

      function resizeCanvas() {
        width = window.innerWidth;
        height = window.innerHeight;
        canvas.width = Math.floor(width * dpr);
        canvas.height = Math.floor(height * dpr);
        canvas.style.width = width + 'px';
        canvas.style.height = height + 'px';
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      }

      function initItems() {
        var count = width < 700 ? 10 : 18;
        items = [];
        for (var i = 0; i < count; i++) {
          items.push({
            type: types[i % types.length],
            x: Math.random() * width,
            y: Math.random() * height,
            size: 13 + Math.random() * 14,
            vx: (Math.random() - 0.5) * 0.24,
            vy: -0.18 - Math.random() * 0.3,
            rot: (Math.random() - 0.5) * 0.8,
            vrot: (Math.random() - 0.5) * 0.0045,
            alpha: 0.14 + Math.random() * 0.15,
            phase: Math.random() * Math.PI * 2,
            speed: 0.01 + Math.random() * 0.012,
            color: palette[i % palette.length]
          });
        }
      }

      function drawCinemaIcon(p, strokeCol, fillCol) {
        var s = p.size;
        ctx.strokeStyle = strokeCol;
        ctx.fillStyle = fillCol;
        ctx.lineWidth = 1.4;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';

        if (p.type === 'popcorn') {
          // Popcorn bucket
          ctx.beginPath();
          ctx.moveTo(-s * 0.45, -s * 0.15);
          ctx.lineTo(s * 0.45, -s * 0.15);
          ctx.lineTo(s * 0.32, s * 0.62);
          ctx.lineTo(-s * 0.32, s * 0.62);
          ctx.closePath();
          ctx.fill();
          ctx.stroke();
          // Vertical stripes
          ctx.beginPath();
          ctx.moveTo(-s * 0.14, -s * 0.15); ctx.lineTo(-s * 0.1, s * 0.62);
          ctx.moveTo(s * 0.14, -s * 0.15);  ctx.lineTo(s * 0.1, s * 0.62);
          ctx.stroke();
          // Fluffy popcorn puffs
          var puffs = [[-0.28, -0.26, 0.2], [0, -0.36, 0.22], [0.28, -0.26, 0.2], [-0.12, -0.18, 0.17], [0.14, -0.18, 0.17]];
          for (var k = 0; k < puffs.length; k++) {
            ctx.beginPath();
            ctx.arc(puffs[k][0] * s, puffs[k][1] * s, puffs[k][2] * s, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();
          }
        } else if (p.type === 'ticket') {
          // Notched movie ticket
          var w = s * 0.72, h = s * 0.42, n = s * 0.12;
          ctx.beginPath();
          ctx.moveTo(-w, -h);
          ctx.lineTo(w, -h);
          ctx.lineTo(w, -n);
          ctx.arc(w, 0, n, -Math.PI / 2, Math.PI / 2, true);
          ctx.lineTo(w, h);
          ctx.lineTo(-w, h);
          ctx.lineTo(-w, n);
          ctx.arc(-w, 0, n, Math.PI / 2, -Math.PI / 2, true);
          ctx.closePath();
          ctx.fill();
          ctx.stroke();
          // Perforation dashed line
          ctx.setLineDash([2.5, 2.5]);
          ctx.beginPath();
          ctx.moveTo(w * 0.35, -h + 2);
          ctx.lineTo(w * 0.35, h - 2);
          ctx.stroke();
          ctx.setLineDash([]);
        } else if (p.type === 'reel') {
          // Film reel
          var r = s * 0.56;
          ctx.beginPath();
          ctx.arc(0, 0, r, 0, Math.PI * 2);
          ctx.fill();
          ctx.stroke();
          ctx.beginPath();
          ctx.arc(0, 0, r * 0.2, 0, Math.PI * 2);
          ctx.stroke();
          for (var a = 0; a < 4; a++) {
            var ang = a * Math.PI / 2;
            ctx.beginPath();
            ctx.arc(Math.cos(ang) * r * 0.56, Math.sin(ang) * r * 0.56, r * 0.18, 0, Math.PI * 2);
            ctx.stroke();
          }
        } else if (p.type === 'clapper') {
          // Clapperboard
          var cw = s * 0.55, ch = s * 0.4;
          ctx.beginPath();
          ctx.rect(-cw, -ch * 0.45, cw * 2, ch * 1.45);
          ctx.fill();
          ctx.stroke();
          // Angled clapper bar
          ctx.beginPath();
          ctx.moveTo(-cw, -ch * 0.45);
          ctx.lineTo(cw, -ch * 0.95);
          ctx.lineTo(cw, -ch * 0.55);
          ctx.lineTo(-cw, -ch * 0.05);
          ctx.closePath();
          ctx.fill();
          ctx.stroke();
        } else if (p.type === 'filmstrip') {
          // 35mm Film strip frame
          var fw = s * 0.58, fh = s * 0.44;
          ctx.beginPath();
          ctx.rect(-fw, -fh, fw * 2, fh * 2);
          ctx.fill();
          ctx.stroke();
          ctx.beginPath();
          ctx.rect(-fw * 0.58, -fh * 0.65, fw * 1.16, fh * 1.3);
          ctx.stroke();
          for (var sy = -0.65; sy <= 0.65; sy += 0.65) {
            ctx.strokeRect(-fw * 0.88, sy * fh - 2, 3, 4);
            ctx.strokeRect(fw * 0.68, sy * fh - 2, 3, 4);
          }
        } else {
          // 4-point CineMagic sparkle star
          var sr = s * 0.52;
          ctx.beginPath();
          ctx.moveTo(0, -sr);
          ctx.quadraticCurveTo(sr * 0.14, -sr * 0.14, sr, 0);
          ctx.quadraticCurveTo(sr * 0.14, sr * 0.14, 0, sr);
          ctx.quadraticCurveTo(-sr * 0.14, sr * 0.14, -sr, 0);
          ctx.quadraticCurveTo(-sr * 0.14, -sr * 0.14, 0, -sr);
          ctx.closePath();
          ctx.fill();
          ctx.stroke();
        }
      }

      var lastFrame = 0;
      function drawParticles(ts) {
        if (document.hidden) {
          rafId = null;
          return;
        }
        rafId = window.requestAnimationFrame(drawParticles);
        if (ts - lastFrame < 33) return; // Smooth 30fps cap for ultra-fast UI responsiveness
        lastFrame = ts;
        ctx.clearRect(0, 0, width, height);
        for (var i = 0; i < items.length; i++) {
          var p = items[i];
          p.x += p.vx * 1.4;
          p.y += p.vy * 1.4;
          p.rot += p.vrot * 1.4;
          p.phase += p.speed * 1.4;

          var pad = p.size + 20;
          if (p.y < -pad) {
            p.y = height + pad;
            p.x = Math.random() * width;
          }
          if (p.x < -pad) p.x = width + pad;
          if (p.x > width + pad) p.x = -pad;

          var a = p.alpha * (0.72 + 0.28 * Math.sin(p.phase));
          ctx.save();
          ctx.translate(p.x, p.y);
          ctx.rotate(p.rot);
          drawCinemaIcon(p, p.color + (a * 1.45).toFixed(3) + ')', p.color + (a * 0.28).toFixed(3) + ')');
          ctx.restore();
        }
      }

      function startParticles() {
        if (!rafId && !document.hidden) {
          rafId = window.requestAnimationFrame(drawParticles);
        }
      }

      resizeCanvas();
      initItems();
      startParticles();

      var resizeTimer = null;
      window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
          resizeCanvas();
          initItems();
        }, 180);
      });

      document.addEventListener('visibilitychange', function () {
        if (!document.hidden) startParticles();
      });
    }
  }

  /* ------------------------------------------------------------------------
     3. SCROLL REVEAL (INTERSECTION OBSERVER)
     ------------------------------------------------------------------------ */
  var revealEls = Array.prototype.slice.call(document.querySelectorAll('.reveal'));
  if (revealEls.length > 0) {
    if (prefersReduced || !('IntersectionObserver' in window)) {
      revealEls.forEach(function (el) { el.classList.add('is-visible'); });
    } else {
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting || entry.boundingClientRect.top < window.innerHeight) {
            entry.target.classList.add('is-visible');
            io.unobserve(entry.target);
          }
        });
      }, { threshold: 0.04, rootMargin: '0px 0px -10px 0px' });

      revealEls.forEach(function (el) {
        if (el.getBoundingClientRect().top < window.innerHeight) {
          el.classList.add('is-visible');
        } else {
          io.observe(el);
        }
      });
    }
  }

  /* ------------------------------------------------------------------------
     4. ADVANCED AUTOMATIC CINEMATIC HERO SLIDER (4.5s AUTO + THUMBS + PLAY/PAUSE)
     ------------------------------------------------------------------------ */
  var heroSlider = document.querySelector('[data-hero-slider]');
  if (heroSlider) {
    var slides = Array.prototype.slice.call(heroSlider.querySelectorAll('.hero-slide'));
    var dots = Array.prototype.slice.call(heroSlider.querySelectorAll('.hero-dot'));
    var thumbs = Array.prototype.slice.call(heroSlider.querySelectorAll('[data-hero-thumb]'));
    var counterEl = heroSlider.querySelector('[data-hero-counter]');
    var toggleBtn = heroSlider.querySelector('[data-hero-toggle]');
    var prevBtn = heroSlider.querySelector('.hero-prev');
    var nextBtn = heroSlider.querySelector('.hero-next');
    var progressBar = heroSlider.querySelector('.hero-progress-bar');
    var currentIndex = 0;
    var intervalMs = 4500;
    var timer = null;
    var userPaused = false;

    function pad2(n) {
      return n < 10 ? '0' + n : String(n);
    }

    function restartProgress() {
      if (!progressBar) return;
      progressBar.classList.remove('is-running');
      void progressBar.offsetWidth;
      if (!userPaused && slides.length > 1) {
        progressBar.classList.add('is-running');
      }
    }

    function goToSlide(idx) {
      if (!slides.length) return;
      currentIndex = (idx + slides.length) % slides.length;
      slides.forEach(function (slide, i) {
        var active = i === currentIndex;
        slide.classList.toggle('is-active', active);
        slide.setAttribute('aria-hidden', active ? 'false' : 'true');
      });
      dots.forEach(function (dot, i) {
        var active = i === currentIndex;
        dot.classList.toggle('is-active', active);
        dot.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      thumbs.forEach(function (th, i) {
        th.classList.toggle('is-active', i === currentIndex);
      });
      if (counterEl) {
        counterEl.textContent = pad2(currentIndex + 1) + ' / ' + pad2(slides.length);
      }
      restartProgress();
    }

    function stopAuto() {
      if (timer) {
        clearInterval(timer);
        timer = null;
      }
      if (progressBar) progressBar.classList.remove('is-running');
    }

    function startAuto() {
      stopAuto();
      if (slides.length <= 1 || userPaused) return;
      restartProgress();
      timer = setInterval(function () {
        if (!document.hidden && !userPaused) {
          goToSlide(currentIndex + 1);
        }
      }, intervalMs);
    }

    if (prevBtn) {
      prevBtn.addEventListener('click', function () {
        goToSlide(currentIndex - 1);
        startAuto();
      });
    }
    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        goToSlide(currentIndex + 1);
        startAuto();
      });
    }
    if (toggleBtn) {
      toggleBtn.addEventListener('click', function () {
        userPaused = !userPaused;
        toggleBtn.innerHTML = userPaused ? '&#9654;' : '&#10074;&#10074;';
        toggleBtn.setAttribute('aria-label', userPaused ? 'Play slideshow' : 'Pause slideshow');
        if (userPaused) stopAuto();
        else startAuto();
      });
    }
    dots.forEach(function (dot, i) {
      dot.addEventListener('click', function () {
        goToSlide(i);
        startAuto();
      });
    });
    thumbs.forEach(function (th) {
      th.addEventListener('click', function () {
        var idx = parseInt(th.getAttribute('data-hero-thumb') || '0', 10);
        goToSlide(idx);
        startAuto();
      });
    });

    heroSlider.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowRight') {
        ev.preventDefault();
        goToSlide(currentIndex + 1);
        startAuto();
      } else if (ev.key === 'ArrowLeft') {
        ev.preventDefault();
        goToSlide(currentIndex - 1);
        startAuto();
      }
    });

    var touchStartX = 0;
    var touchStartY = 0;
    heroSlider.addEventListener('touchstart', function (ev) {
      if (!ev.touches || !ev.touches.length) return;
      touchStartX = ev.touches[0].clientX;
      touchStartY = ev.touches[0].clientY;
    }, { passive: true });

    heroSlider.addEventListener('touchend', function (ev) {
      if (!ev.changedTouches || !ev.changedTouches.length) return;
      var dx = ev.changedTouches[0].clientX - touchStartX;
      var dy = ev.changedTouches[0].clientY - touchStartY;
      if (Math.abs(dx) > 42 && Math.abs(dx) > Math.abs(dy)) {
        goToSlide(dx < 0 ? currentIndex + 1 : currentIndex - 1);
        startAuto();
      }
    }, { passive: true });

    goToSlide(0);
    startAuto();
  }

  /* ------------------------------------------------------------------------
     5. HORIZONTAL MOVIE CAROUSELS (ARROWS + KEYBOARD)
     ------------------------------------------------------------------------ */
  document.querySelectorAll('[data-carousel]').forEach(function (wrap) {
    var track = wrap.querySelector('[data-carousel-track]');
    var prev = wrap.querySelector('[data-carousel-prev]');
    var next = wrap.querySelector('[data-carousel-next]');
    if (!track) return;

    function scrollByCard(dir) {
      var firstCard = track.querySelector('.film-card');
      var step = firstCard ? firstCard.getBoundingClientRect().width + 18 : 280;
      track.scrollBy({ left: dir * step * 2, behavior: prefersReduced ? 'auto' : 'smooth' });
    }

    if (prev) prev.addEventListener('click', function () { scrollByCard(-1); });
    if (next) next.addEventListener('click', function () { scrollByCard(1); });

    track.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowRight') {
        ev.preventDefault();
        scrollByCard(1);
      } else if (ev.key === 'ArrowLeft') {
        ev.preventDefault();
        scrollByCard(-1);
      }
    });
  });

  /* ------------------------------------------------------------------------
     6. MOVIE DETAILS DATE TABS FILTER (movie.php)
     ------------------------------------------------------------------------ */
  var dayTabs = document.querySelector('[data-day-tabs]');
  if (dayTabs) {
    var tabBtns = Array.prototype.slice.call(dayTabs.querySelectorAll('[data-day-filter]'));
    var dayGroups = Array.prototype.slice.call(document.querySelectorAll('.show-day-group[data-day-key]'));

    tabBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-day-filter');
        tabBtns.forEach(function (b) {
          var active = b === btn;
          b.classList.toggle('active', active);
          b.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        dayGroups.forEach(function (grp) {
          var key = grp.getAttribute('data-day-key');
          grp.style.display = (target === 'all' || key === target) ? '' : 'none';
        });
      });
    });
  }

  /* ------------------------------------------------------------------------
     7. LIVE MOVIE SEARCH DROPDOWN (HEADER)
     ------------------------------------------------------------------------ */
  var searchInput = document.getElementById('live-search-input');
  var searchBox = document.getElementById('live-search-results');
  var searchUrl = document.body.dataset.searchUrl || '';
  if (searchInput && searchBox && searchUrl) {
    var searchTimer = null;

    function closeSearch() {
      searchBox.classList.remove('is-open');
      searchBox.innerHTML = '';
    }

    searchInput.addEventListener('input', function () {
      var q = searchInput.value.trim();
      clearTimeout(searchTimer);
      if (q.length < 1) {
        closeSearch();
        return;
      }
      searchTimer = setTimeout(function () {
        fetch(searchUrl + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (!data || !Array.isArray(data.results) || data.results.length === 0) {
              searchBox.innerHTML = '<div class="search-empty muted">No movies found for "' + q.replace(/</g, '&lt;') + '"</div>';
              searchBox.classList.add('is-open');
              return;
            }
            var html = '';
            data.results.forEach(function (item) {
              var star = item.avg_rating !== null ? (' · ★ ' + item.avg_rating) : '';
              html += '<a class="search-item" href="' + item.url + '" role="option">'
                   + '<img src="' + item.poster + '" alt="" class="search-thumb">'
                   + '<div class="search-info">'
                   + '<div class="search-title">' + item.title.replace(/</g, '&lt;') + '</div>'
                   + '<div class="search-meta">' + (item.genre || 'Film') + ' · ' + (item.language || '') + star + '</div>'
                   + '</div></a>';
            });
            searchBox.innerHTML = html;
            searchBox.classList.add('is-open');
          })
          .catch(function () { closeSearch(); });
      }, 220);
    });

    document.addEventListener('click', function (ev) {
      if (!ev.target.closest('.nav-search')) closeSearch();
    });
    searchInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') closeSearch();
    });
  }

  /* ------------------------------------------------------------------------
     8. WATCHLIST / WISHLIST TOGGLE
     ------------------------------------------------------------------------ */
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-watchlist-toggle]');
    if (!btn) return;
    ev.preventDefault();
    var movieId = btn.dataset.movieId;
    var wlUrl = document.body.dataset.watchlistUrl || '';
    var csrf = document.body.dataset.csrf || '';
    var loginUrl = document.body.dataset.loginUrl || 'login.php';
    if (!movieId || !wlUrl) return;

    var fd = new FormData();
    fd.append('csrf_token', csrf);
    fd.append('movie_id', movieId);

    btn.disabled = true;
    fetch(wlUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data && data.login_required) {
          if (window.cineToast) window.cineToast(data.message || 'Please sign in first.', 'info');
          setTimeout(function () { window.location.href = loginUrl; }, 750);
          return;
        }
        if (data && data.ok) {
          var saved = Boolean(data.saved);
          btn.classList.toggle('is-saved', saved);
          btn.classList.toggle('is-saved-btn', saved);
          if (btn.dataset.labelSaved && btn.dataset.labelUnsaved) {
            btn.innerHTML = saved ? btn.dataset.labelSaved : btn.dataset.labelUnsaved;
          }
          if (window.cineToast) window.cineToast(data.message || (saved ? 'Saved to Watchlist' : 'Removed from Watchlist'), 'ok');
        }
      })
      .catch(function () {
        if (window.cineToast) window.cineToast('Could not update watchlist.', 'warn');
      })
      .finally(function () { btn.disabled = false; });
  });

  /* ------------------------------------------------------------------------
     9. YOUTUBE TRAILER LIGHTBOX MODAL
     ------------------------------------------------------------------------ */
  var trailerModal = document.getElementById('trailer-modal');
  var trailerIframe = document.getElementById('trailer-iframe');
  var trailerTitleEl = document.getElementById('trailer-modal-title');
  var trailerCloseBtn = document.getElementById('trailer-modal-close');

  function closeTrailer() {
    if (trailerIframe) trailerIframe.src = '';
    if (trailerModal && trailerModal.open) trailerModal.close();
  }

  document.addEventListener('click', function (ev) {
    var trig = ev.target.closest('[data-trailer-open]');
    if (!trig || !trailerModal || !trailerIframe) return;
    ev.preventDefault();
    var embedUrl = trig.dataset.trailerUrl || '';
    if (!embedUrl) return;
    if (trailerTitleEl) trailerTitleEl.textContent = trig.dataset.trailerTitle || 'Official Trailer';
    trailerIframe.src = embedUrl;
    if (typeof trailerModal.showModal === 'function') {
      trailerModal.showModal();
    }
  });

  if (trailerCloseBtn) trailerCloseBtn.addEventListener('click', closeTrailer);
  if (trailerModal) {
    trailerModal.addEventListener('close', function () {
      if (trailerIframe) trailerIframe.src = '';
    });
    trailerModal.addEventListener('click', function (ev) {
      if (ev.target === trailerModal) closeTrailer();
    });
  }

  /* ------------------------------------------------------------------------
     10. 1-CLICK COPY CODE (PROMO CODES & BOOKING CODES)
     ------------------------------------------------------------------------ */
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-copy-code]');
    if (!btn) return;
    var code = btn.dataset.copyCode || '';
    if (!code) return;
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(code).then(function () {
        if (window.cineToast) window.cineToast('Copied ' + code + ' to clipboard!', 'ok');
      }).catch(function () {
        if (window.cineToast) window.cineToast('Code: ' + code, 'info');
      });
    } else {
      if (window.cineToast) window.cineToast('Code: ' + code, 'info');
    }
  });

  /* ------------------------------------------------------------------------
     11. SHOW / HIDE PASSWORD EYE TOGGLE
     ------------------------------------------------------------------------ */
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-toggle-password]');
    if (!btn) return;
    var input = document.getElementById(btn.getAttribute('data-toggle-password'));
    if (!input) return;
    var showing = input.type === 'text';
    input.type = showing ? 'password' : 'text';
    btn.classList.toggle('is-showing', !showing);
    btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    btn.setAttribute('title', showing ? 'Show password' : 'Hide password');
    btn.textContent = showing ? '👁' : '🙈';
  });

  /* ------------------------------------------------------------------------
     12. CINEBOT AI FLOATING ASSISTANT
     ------------------------------------------------------------------------ */
  var botFab = document.getElementById('cinebot-toggle');
  var botDrawer = document.getElementById('cinebot-drawer');
  var botClose = document.getElementById('cinebot-close');
  var botForm = document.getElementById('cinebot-form');
  var botInput = document.getElementById('cinebot-input');
  var botMsgs = document.getElementById('cinebot-messages');
  var botUrl = document.body.dataset.cinebotUrl || '';

  function setBotOpen(open) {
    if (!botDrawer || !botFab) return;
    botDrawer.classList.toggle('is-open', open);
    botDrawer.setAttribute('aria-hidden', open ? 'false' : 'true');
    botFab.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && botInput) setTimeout(function () { botInput.focus(); }, 80);
  }

  function appendBotMsg(text, isUser, links, engine) {
    if (!botMsgs) return;
    var div = document.createElement('div');
    div.className = 'cinebot-msg ' + (isUser ? 'is-user' : 'is-bot');
    var safe = String(text || '')
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/`([^`]+)`/g, '<code class="mono">$1</code>');
    div.innerHTML = safe;
    if (!isUser && Array.isArray(links) && links.length > 0) {
      var lWrap = document.createElement('div');
      lWrap.className = 'cinebot-links';
      links.forEach(function (lk) {
        var a = document.createElement('a');
        a.className = 'btn btn-primary btn-sm';
        a.style.minHeight = '32px';
        a.style.fontSize = '0.76rem';
        a.href = lk.url;
        a.textContent = lk.label + ' →';
        lWrap.appendChild(a);
      });
      div.appendChild(lWrap);
    }
    if (!isUser && engine) {
      var eng = document.createElement('div');
      eng.className = 'cinebot-engine';
      eng.textContent = '⚡ ' + engine;
      div.appendChild(eng);
    }
    botMsgs.appendChild(div);
    botMsgs.scrollTop = botMsgs.scrollHeight;
  }

  function sendBotMessage(q) {
    if (!q || !botUrl) return;
    appendBotMsg(q, true);
    var typing = document.createElement('div');
    typing.className = 'cinebot-msg is-bot muted';
    typing.textContent = 'Thinking...';
    botMsgs.appendChild(typing);
    botMsgs.scrollTop = botMsgs.scrollHeight;

    var fd = new FormData();
    fd.append('csrf_token', document.body.dataset.csrf || '');
    fd.append('message', q);

    fetch(botUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (typing.parentNode) typing.parentNode.removeChild(typing);
        if (data && data.ok) {
          appendBotMsg(data.reply, false, data.links || [], data.engine || '');
        } else {
          appendBotMsg((data && data.reply) ? data.reply : 'Sorry, I could not answer right now.', false);
        }
      })
      .catch(function () {
        if (typing.parentNode) typing.parentNode.removeChild(typing);
        appendBotMsg('Could not reach CineBot right now. Please try again.', false);
      });
  }

  if (botFab) botFab.addEventListener('click', function () { setBotOpen(!botDrawer.classList.contains('is-open')); });
  if (botClose) botClose.addEventListener('click', function () { setBotOpen(false); });
  if (botForm && botInput) {
    botForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var q = botInput.value.trim();
      if (!q) return;
      botInput.value = '';
      sendBotMessage(q);
    });
  }
  document.querySelectorAll('[data-cinebot-q]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      sendBotMessage(btn.getAttribute('data-cinebot-q'));
    });
  });

  /* ------------------------------------------------------------------------
     13. AI MOOD & PERSONALIZED MOVIE RECOMMENDER (HOMEPAGE)
     ------------------------------------------------------------------------ */
  var recoGrid = document.getElementById('ai-reco-grid');
  var moodPills = document.querySelectorAll('#ai-mood-pills [data-ai-mood]');
  var recoUrl = document.body.dataset.recommendUrl || '';

  function loadRecommendations(mood) {
    if (!recoGrid || !recoUrl) return;
    fetch(recoUrl + '?mood=' + encodeURIComponent(mood), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !Array.isArray(data.movies)) return;
        recoGrid.innerHTML = data.movies.map(function (m) {
          var safeTitle = String(m.title || '').replace(/</g, '&lt;');
          var safeReason = String(m.reason || '').replace(/</g, '&lt;');
          return '<article class="ai-reco-card">' +
            '<img src="' + m.poster + '" alt="' + safeTitle + '" class="ai-reco-poster" loading="lazy">' +
            '<div class="ai-reco-body">' +
              '<span class="badge badge-ok" style="align-self:flex-start;">&#10024; ' + m.match_pct + '% Match</span>' +
              '<h3 class="film-title" style="margin:0.35rem 0 0.2rem;">' + safeTitle + '</h3>' +
              '<div class="muted" style="font-size:0.78rem;">' + m.language + ' &bull; ' + m.genre + ' &bull; ' + m.duration_min + 'm</div>' +
              '<div style="font-size:0.78rem; color:var(--amber); margin:0.35rem 0 0.65rem;">' + safeReason + '</div>' +
              '<a class="btn btn-primary btn-sm" style="margin-top:auto;" href="' + m.url + '">Book Now &rarr;</a>' +
            '</div>' +
          '</article>';
        }).join('');
      })
      .catch(function () {});
  }

  if (recoGrid && moodPills.length) {
    moodPills.forEach(function (pill) {
      pill.addEventListener('click', function () {
        moodPills.forEach(function (p) { p.classList.remove('active'); });
        pill.classList.add('active');
        loadRecommendations(pill.getAttribute('data-ai-mood'));
      });
    });
    loadRecommendations('foryou');
  }
})();
