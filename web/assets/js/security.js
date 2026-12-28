/**
 * QRIVO web client — admin security console (PROJECT_SPECIFICATION.md §6.15).
 *
 * Read-only. The page first asks the server who the caller is (/auth/me) and only
 * then requests the admin data, so a teacher gets a clean "no permission" page
 * instead of a row of failed requests. That check is NOT the security boundary:
 * every admin endpoint requires its own permission and answers 403 without it.
 *
 * All API text is written with textContent through QrivoUi.el().
 */
(function () {
  'use strict';

  var ui = window.QrivoUi;
  var el = ui.el;

  if (!window.QrivoAuth.requireSession()) return;
  window.QrivoAuth.mountChrome();

  // ─── vocabulary (unknown codes fall back to the code itself) ──────────────

  var LEVEL = {
    LOW:      { label: 'DÜŞÜK',      cls: 'q-badge--low' },
    MEDIUM:   { label: 'ORTA',       cls: 'q-badge--medium' },
    HIGH:     { label: 'YÜKSEK',     cls: 'q-badge--high' },
    CRITICAL: { label: 'KRİTİK',     cls: 'q-badge--critical' },
    BLOCKED:  { label: 'ENGELLENDİ', cls: 'q-badge--critical' }
  };

  var EVENT = {
    LOGIN_FAILURE: 'Başarısız giriş',
    LOGIN_SUCCESS: 'Başarılı giriş',
    SUSPICIOUS_AUTH: 'Şüpheli kimlik doğrulama',
    TOKEN_REUSE: 'Eski oturum anahtarı kullanımı',
    QR_REPLAY: 'Kullanılmış QR tekrar denendi',
    QR_INVALID: 'Geçersiz QR',
    QR_EXPIRED: 'Süresi dolmuş QR',
    CHALLENGE_INVALID: 'Geçersiz doğrulama yanıtı',
    CHALLENGE_EXPIRED: 'Süresi dolmuş doğrulama',
    DUPLICATE_ATTENDANCE: 'Mükerrer yoklama denemesi',
    UNAUTHORIZED_ATTENDANCE: 'Yetkisiz yoklama denemesi',
    UNAUTHORIZED_ACCESS: 'Yetkisiz erişim denemesi',
    IDOR_ATTEMPT: 'Başkasının kaydına erişim denemesi',
    PRIVILEGE_ESCALATION: 'Yetki yükseltme denemesi',
    NEW_DEVICE: 'Yeni cihaz',
    SUSPICIOUS_DEVICE: 'Şüpheli cihaz',
    RISK_ESCALATION: 'Risk seviyesi yükseldi',
    BLOCKED_ATTENDANCE: 'Yoklama engellendi'
  };

  var SIGNAL = {
    UNAUTHORIZED_RELATIONSHIP: 'Derse kayıtlı olmayan öğrenci',
    REPLAY_ATTEMPT: 'Kullanılmış QR tekrar denendi',
    DUPLICATE_ATTENDANCE: 'Mükerrer yoklama denemesi',
    MULTIPLE_DEVICE_ACTIVITY: 'Birden çok cihazdan etkinlik',
    LOCATION_MISMATCH: 'Konum uyuşmazlığı',
    EXCESSIVE_RETRY: 'Çok sayıda deneme',
    INVALID_CHALLENGE: 'Geçersiz doğrulama yanıtı',
    EXPIRED_QR: 'Süresi dolmuş QR',
    NEW_DEVICE: 'Yeni cihaz',
    SUSPICIOUS_IP: 'Şüpheli IP adresi'
  };

  /** What the attempt led to at that moment; a teacher may have decided since. */
  var OUTCOME = {
    PRESENT: 'VAR olarak kaydedildi',
    PENDING_REVIEW: 'Öğretmen incelemesine gönderildi',
    BLOCKED: 'Yoklama reddedildi'
  };

  var DETAIL = {
    reason: 'Neden',
    stage: 'Aşama',
    email: 'E-posta',
    action: 'İşlem',
    signals: 'Sinyaller',
    risk_score: 'Puan',
    risk_level: 'Seviye',
    actor_roles: 'Rol',
    required_permission: 'Gereken yetki',
    active_sessions: 'Açık oturum',
    ceiling: 'Sınır',
    attendance_session_id: 'Yoklama no',
    class_id: 'Sınıf no',
    course_id: 'Ders no'
  };

  function levelBadge(code, what) {
    var def = LEVEL[code] || { label: code || '—', cls: 'q-badge--low' };
    return el('span', { class: 'q-badge ' + def.cls, text: def.label, 'aria-label': what + ': ' + def.label });
  }

  // ─── access ───────────────────────────────────────────────────────────────

  function byId(id) { return document.getElementById(id); }

  function show(id) {
    ['consoleLoading', 'consoleDenied', 'consoleError', 'console'].forEach(function (key) {
      byId(key).hidden = key !== id;
    });
  }

  function mountNav(user, allowed) {
    var teacher = window.QrivoAuth.isTeacher(user);
    document.querySelectorAll('[data-teacher-nav]').forEach(function (item) { item.hidden = !teacher; });
    document.querySelectorAll('[data-admin-nav]').forEach(function (item) { item.hidden = !allowed; });
    byId('brandLink').setAttribute('href', window.QrivoAuth.homeFor(user));
  }

  function denied() {
    mountNav(window.QrivoApi.currentUser(), false);
    show('consoleDenied');
  }

  /** @returns {boolean} true when the failure took over the whole page */
  function handledAsAccess(error) {
    if (error.status === 401) { window.QrivoAuth.redirectToLogin(); return true; }
    if (error.status === 403) { denied(); return true; }
    return false;
  }

  // ─── summary and chart ────────────────────────────────────────────────────

  function tile(value, label, sub, cls) {
    return el('div', { class: 'q-stat ' + (cls || '') }, [
      el('div', { class: 'q-stat__value', text: String(value) }),
      el('div', { class: 'q-stat__label', text: label }),
      sub ? el('div', { class: 'q-stat__sub', text: sub }) : null
    ]);
  }

  function renderSummary(data) {
    var counts = data.last_24h || {};
    byId('severityGrid').replaceChildren(
      tile(counts.LOW || 0, 'DÜŞÜK', 'olay', 'is-waiting'),
      tile(counts.MEDIUM || 0, 'ORTA', 'olay', 'is-late'),
      tile(counts.HIGH || 0, 'YÜKSEK', 'olay', 'is-absent'),
      tile(counts.CRITICAL || 0, 'KRİTİK', 'olay')
    );

    var window14 = 'son ' + data.window_days + ' gün';
    byId('watchGrid').replaceChildren(
      tile(data.pending_review, 'İnceleme bekleyen', 'şu anda'),
      tile(data.failed_logins, 'Başarısız giriş', window14),
      tile(data.replay_attempts, 'QR tekrar denemesi', window14)
    );
    renderDaily(data.daily || []);
  }

  function renderDaily(days) {
    var max = days.reduce(function (top, day) { return Math.max(top, day.total); }, 0);

    byId('dailyBars').replaceChildren.apply(byId('dailyBars'), days.map(function (day, index) {
      var today = index === days.length - 1;
      var parts = day.date.split('-');
      var bar = el('span', { class: 'q-bars__bar', 'aria-hidden': 'true' });
      bar.style.setProperty('--share', String(max ? day.total / max : 0));

      return el('li', {
        class: 'q-bars__day' + (today ? ' is-today' : '') + (day.total ? '' : ' is-zero'),
        title: day.date + ': ' + day.total + ' olay'
      }, [
        el('div', { class: 'q-bars__plot' }, [
          el('span', { class: 'q-bars__value', text: String(day.total) }),
          bar
        ]),
        el('div', { class: 'q-bars__label', text: today ? 'Bugün' : parts[2] + '.' + parts[1] })
      ]);
    }));
  }

  function loadSummary() {
    return window.QrivoApi.get('/admin/security-summary').then(function (res) {
      renderSummary(res.data || {});
    }).catch(function (error) {
      if (handledAsAccess(error)) return;
      byId('consoleError').textContent = error.message;
      byId('consoleError').hidden = false;
    });
  }

  // ─── paginated tables ─────────────────────────────────────────────────────

  /**
   * One table with its pager. `query()` supplies the current filters; `row()`
   * turns one record into a list of cells.
   */
  function pagedTable(key, path, query, row, onMeta) {
    var body = byId(key + 'Body');
    var pager = byId(key + 'Pager');
    var prev = pager.querySelector('[data-pager-prev]');
    var next = pager.querySelector('[data-pager-next]');
    var columns = body.parentNode.querySelectorAll('th').length;
    var page = 1;
    var latest = 0;

    function message(text, cls) {
      body.replaceChildren(el('tr', {}, [el('td', { colspan: String(columns), class: cls, text: text })]));
      pager.hidden = true;
    }

    function load(toPage) {
      page = toPage;
      var request = ++latest;
      prev.disabled = next.disabled = true;
      if (!body.children.length) message('Yükleniyor…', 'q-loading');

      return window.QrivoApi.get(path, Object.assign({ page: page, per_page: 10 }, query())).then(function (res) {
        if (request !== latest) return;   // a newer filter or page overtook this answer
        var rows = res.data || [];
        var meta = res.meta;
        if (onMeta) onMeta(meta);
        if (!rows.length) { message('Kayıt bulunamadı.', 'q-empty'); return; }

        body.replaceChildren.apply(body, rows.map(function (record) { return el('tr', {}, row(record)); }));
        pager.hidden = false;
        pager.querySelector('[data-pager-info]').textContent =
          'Sayfa ' + meta.page + ' / ' + meta.total_pages + ' · toplam ' + meta.total + ' kayıt';
        prev.disabled = meta.page <= 1;
        next.disabled = meta.page >= meta.total_pages;
      }).catch(function (error) {
        if (request !== latest || handledAsAccess(error)) return;
        message(error.message, 'q-empty q-empty--error');
      });
    }

    prev.addEventListener('click', function () { load(page - 1); });
    next.addEventListener('click', function () { load(page + 1); });

    return { reload: function () { return load(1); } };
  }

  function timeCell(value) {
    return el('td', { class: 'q-table__nowrap', text: ui.dateTime(value) });
  }

  function personCell(name, sub) {
    return el('td', {}, [
      el('div', { class: 'q-table__strong', text: name || '—' }),
      sub ? el('div', { class: 'q-table__sub q-table__nowrap', text: sub }) : null
    ]);
  }

  // ─── security events ──────────────────────────────────────────────────────

  function detailValue(key, value) {
    if (Array.isArray(value)) {
      return value.map(function (item) { return SIGNAL[item] || String(item); }).join(', ');
    }
    if (key === 'risk_level') return (LEVEL[value] || {}).label || String(value);
    if (value !== null && typeof value === 'object') return JSON.stringify(value);
    return String(value);
  }

  function detailCell(details) {
    var lines = Object.keys(details || {})
      .filter(function (key) { return DETAIL[key] && details[key] !== null; })
      .sort(function (a, b) { return (b === 'reason') - (a === 'reason'); })
      .map(function (key) {
        return el('div', {}, [
          el('span', { class: 'q-table__sub', text: DETAIL[key] + ': ' }),
          detailValue(key, details[key])
        ]);
      });
    return el('td', { class: 'q-table__text' }, lines.length ? lines : ['—']);
  }

  var events = pagedTable('events', '/admin/security-events', function () {
    return { event_type: byId('eventType').value, severity: byId('eventSeverity').value };
  }, function (r) {
    return [
      timeCell(r.created_at),
      personCell(EVENT[r.event_type] || r.event_type, r.event_type),
      el('td', {}, [levelBadge(r.severity, 'Önem')]),
      personCell(r.user_name, r.user_email),
      el('td', { class: 'q-table__nowrap', text: r.ip_address || '—' }),
      detailCell(r.details)
    ];
  });

  Object.keys(EVENT).forEach(function (code) {
    byId('eventType').appendChild(el('option', { value: code, text: EVENT[code] }));
  });
  byId('eventType').addEventListener('change', events.reload);
  byId('eventSeverity').addEventListener('change', events.reload);

  // ─── risk assessments ─────────────────────────────────────────────────────

  var scoreCap = 100;

  function signalsCell(signals) {
    if (!signals.length) return el('td', { class: 'q-table__text', text: 'Sinyal tetiklenmedi' });

    var known = signals.every(function (s) { return s.points !== null; });
    var sum = signals.reduce(function (total, s) { return total + s.points; }, 0);
    var items = signals.map(function (s) {
      return el('li', { class: 'q-signals__item' }, [
        el('span', { class: 'q-signals__name', text: SIGNAL[s.signal] || s.signal }),
        known ? el('span', { class: 'q-signals__points', text: '+' + s.points }) : null
      ]);
    });

    if (!known) {
      items.push(el('li', { class: 'q-table__sub', text: 'Puan ağırlıkları o tarihten sonra değişti.' }));
    } else if (signals.length > 1) {
      items.push(el('li', { class: 'q-signals__item q-signals__sum' }, [
        el('span', { text: sum > scoreCap ? 'Toplam (üst sınır ' + scoreCap + ')' : 'Toplam' }),
        el('span', { class: 'q-signals__points', text: String(sum) })
      ]));
    }
    return el('td', {}, [el('ul', { class: 'q-signals' }, items)]);
  }

  var risk = pagedTable('risk', '/admin/risk-assessments', function () {
    var choice = byId('riskFilter').value;
    if (choice === 'all') return {};
    return choice === 'signals' ? { min_score: 1 } : { risk_level: choice };
  }, function (r) {
    return [
      timeCell(r.created_at),
      personCell(r.student_name, r.student_number),
      personCell(r.course_code, r.course_name),
      el('td', { class: 'q-score', text: String(r.risk_score) }),
      el('td', {}, [levelBadge(r.risk_level, 'Risk seviyesi')]),
      signalsCell(r.signals || []),
      el('td', { class: 'q-table__text', text: OUTCOME[r.outcome] || r.outcome })
    ];
  }, function (meta) {
    scoreCap = meta.score_cap;
    byId('riskNote').textContent = 'Doğrulama adımına ulaşan her yoklama denemesi puanlanır; tetiklenen sinyallerin puanları toplanır. '
      + 'Orta: ' + meta.thresholds.medium + ' ve üzeri · Yüksek: ' + meta.thresholds.high
      + ' ve üzeri · Engellendi: ' + meta.thresholds.blocked + '.';
  });
  byId('riskFilter').addEventListener('change', risk.reload);

  // ─── audit trail ──────────────────────────────────────────────────────────

  function valueCell(value) {
    if (!value) return el('td', { text: '—' });
    return el('td', {}, [el('div', { class: 'q-change' }, [
      ui.statusBadge(value.status),
      value.source ? ui.sourceBadge(value.source) : null
    ])]);
  }

  var audit = pagedTable('audit', '/admin/audit-logs', function () {
    return { event_type: 'ATTENDANCE_STATUS_CHANGED' };
  }, function (r) {
    return [
      timeCell(r.created_at),
      personCell(r.actor_name),
      personCell(r.student_name, r.student_number),
      valueCell(r.old_value),
      valueCell(r.new_value),
      el('td', { class: 'q-table__text', text: r.reason || '— (gerekçe yazılmamış)' })
    ];
  });

  // ─── start ────────────────────────────────────────────────────────────────

  window.QrivoApi.get('/auth/me').then(function (res) {
    if (!window.QrivoAuth.isAdmin(res.data)) { denied(); return; }

    mountNav(res.data, true);
    show('console');
    loadSummary();
    events.reload();
    risk.reload();
    audit.reload();
  }).catch(function (error) {
    if (handledAsAccess(error)) return;
    byId('consoleError').textContent = error.message;
    show('consoleError');
  });
})();
