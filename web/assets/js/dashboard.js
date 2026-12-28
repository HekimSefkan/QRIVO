/**
 * QRIVO web client — teacher dashboard (PROJECT_SPECIFICATION.md §12).
 *
 * Renders the four blocks the specification names: bugünkü dersler, aktif
 * yoklama, son yoklamalar, toplam katılım — all from GET /teacher/dashboard.
 *
 * The "YOKLAMA BAŞLAT" button is gated by GET /teacher/attendance/eligibility:
 * the SERVER decides whether the teacher may open a session. The client only
 * renders that answer; it never evaluates schedules or assignments itself.
 */
(function () {
  'use strict';

  var el = window.QrivoUi.el;

  if (!window.QrivoAuth.requireSession()) return;

  var todayList = document.getElementById('todayList');
  var activeSection = document.getElementById('activeSection');
  var activeList = document.getElementById('activeList');
  var recentBody = document.getElementById('recentBody');
  var totalsGrid = document.getElementById('totalsGrid');
  var totalsSummary = document.getElementById('totalsSummary');

  document.getElementById('refreshBtn').addEventListener('click', load);

  function load() {
    window.QrivoApi.get('/teacher/dashboard').then(function (res) {
      var data = res.data || {};
      window.QrivoAuth.mountChrome();
      renderActive(data.active_sessions || []);
      renderToday(data.today_schedule || []);
      renderRecent(data.recent_sessions || []);
      renderTotals(data.totals || {});
    }).catch(function (error) {
      if (error.status === 401) { window.QrivoAuth.redirectToLogin(); return; }
      window.QrivoUi.showError(error);
      todayList.replaceChildren(
        el('div', { class: 'q-grid__full' }, [
          el('div', { class: 'q-empty q-empty--boxed q-empty--error', text: error.message })
        ])
      );
    });
  }

  // ─── aktif yoklama ────────────────────────────────────────────────────────

  function renderActive(sessions) {
    activeSection.hidden = sessions.length === 0;
    activeList.replaceChildren();

    sessions.forEach(function (s) {
      activeList.appendChild(
        el('div', { class: 'q-grid__item' }, [
          el('div', { class: 'q-card q-card--active' }, [
            el('div', { class: 'q-card__body' }, [
              el('div', { class: 'q-card__header' }, [
                el('h3', { class: 'q-card__title', text: s.course_code + ' — ' + s.course_name }),
                window.QrivoUi.sessionBadge(s.status)
              ]),
              el('p', { class: 'q-card__text' }, [
                s.class_name + ' · ' + s.room_name + ' · ' + window.QrivoUi.timeOnly(s.start_time)
              ]),
              el('p', { class: 'q-card__figure' }, [
                el('strong', { text: String(s.counts.PRESENT) }),
                ' / ' + s.counts.TOTAL + ' katıldı'
              ]),
              el('a', {
                class: 'q-btn q-btn--success q-btn--block',
                href: 'live.html?session=' + encodeURIComponent(s.id),
                text: 'CANLI YOKLAMAYA GİT'
              })
            ])
          ])
        ])
      );
    });
  }

  // ─── bugünkü dersler ──────────────────────────────────────────────────────

  function renderToday(slots) {
    todayList.replaceChildren();

    if (slots.length === 0) {
      todayList.appendChild(
        el('div', { class: 'q-grid__full' }, [
          el('div', { class: 'q-empty q-empty--boxed', text: 'Bugün planlanmış ders bulunmuyor.' })
        ])
      );
      return;
    }

    slots.forEach(function (slot) {
      var startBtn = el('button', {
        class: 'q-btn q-btn--primary q-btn--block',
        type: 'button',
        text: 'YOKLAMA BAŞLAT',
        disabled: 'disabled'
      });

      var statusNote = el('div', { class: 'q-note', text: 'Yetki kontrol ediliyor…' });

      var card = el('div', { class: 'q-grid__item' }, [
        el('div', { class: 'q-card' }, [
          el('div', { class: 'q-card__body' }, [
            el('h3', { class: 'q-card__title q-card__title--spaced', text: slot.course_code + ' — ' + slot.course_name }),
            el('dl', { class: 'q-facts' }, [
              el('dt', { class: 'q-facts__term', text: 'Sınıf' }),
              el('dd', { class: 'q-facts__value', text: slot.class_name }),
              el('dt', { class: 'q-facts__term', text: 'Derslik' }),
              el('dd', { class: 'q-facts__value', text: slot.room_name }),
              el('dt', { class: 'q-facts__term', text: 'Saat' }),
              el('dd', { class: 'q-facts__value', text: slot.start_time + ' – ' + slot.end_time })
            ]),
            el('div', { class: 'q-card__actions' }, [statusNote, startBtn])
          ])
        ])
      ]);

      todayList.appendChild(card);

      // Server-side gate. The button stays disabled until the API says yes.
      window.QrivoApi.get('/teacher/attendance/eligibility', {
        class_id: slot.class_id,
        course_id: slot.course_id,
        academic_term_id: slot.academic_term_id
      }).then(function (res) {
        var result = res.data || {};
        if (result.authorized) {
          startBtn.disabled = false;
          statusNote.textContent = 'Yoklama başlatılabilir.';
          statusNote.className = 'q-note q-note--success';
          startBtn.addEventListener('click', function () { startSession(slot, startBtn); });
        } else {
          // Show the API's own reason text — no client-side interpretation.
          statusNote.textContent = result.message || 'Şu anda yoklama başlatılamaz.';
          statusNote.className = 'q-note';
        }
      }).catch(function (error) {
        statusNote.textContent = error.message;
        statusNote.className = 'q-note q-note--danger';
      });
    });
  }

  function startSession(slot, button) {
    window.QrivoUi.confirmDialog({
      title: 'Yoklama Başlat',
      body: slot.course_code + ' — ' + slot.class_name + ' için yoklama oturumu başlatılsın mı?',
      confirmText: 'YOKLAMA BAŞLAT',
      variant: 'primary'
    }).then(function (ok) {
      if (!ok) return;

      window.QrivoUi.setBusy(button, true, 'Başlatılıyor…');
      window.QrivoApi.post('/teacher/attendance/start', {
        class_id: slot.class_id,
        course_id: slot.course_id
      }).then(function (res) {
        window.location.href = 'live.html?session=' + encodeURIComponent(res.data.session.id);
      }).catch(function (error) {
        window.QrivoUi.showError(error);
        window.QrivoUi.setBusy(button, false);
      });
    });
  }

  // ─── son yoklamalar ───────────────────────────────────────────────────────

  function renderRecent(sessions) {
    recentBody.replaceChildren();

    if (sessions.length === 0) {
      recentBody.appendChild(
        el('tr', {}, [el('td', { colspan: '6', class: 'q-empty', text: 'Henüz kapatılmış yoklama yok.' })])
      );
      return;
    }

    sessions.forEach(function (s) {
      recentBody.appendChild(
        el('tr', {}, [
          el('td', {}, [
            el('div', { class: 'q-table__strong', text: s.course_code }),
            el('div', { class: 'q-table__sub', text: s.course_name })
          ]),
          el('td', { text: s.class_name }),
          el('td', { text: window.QrivoUi.dateTime(s.start_time) }),
          el('td', {}, [window.QrivoUi.sessionBadge(s.status)]),
          el('td', { class: 'q-table__end' }, [
            el('span', { class: 'q-table__strong', text: String(s.counts.PRESENT) }),
            ' / ' + s.counts.TOTAL
          ]),
          el('td', { class: 'q-table__end' }, [
            el('a', {
              class: 'q-btn q-btn--sm',
              href: 'live.html?session=' + encodeURIComponent(s.id),
              text: 'Görüntüle'
            })
          ])
        ])
      );
    });
  }

  // ─── toplam katılım ───────────────────────────────────────────────────────

  function renderTotals(totals) {
    var tiles = [
      { key: 'total', label: 'KAYIT', cls: 'is-total' },
      { key: 'present', label: 'VAR', cls: 'is-present' },
      { key: 'absent', label: 'YOK', cls: 'is-absent' },
      { key: 'late', label: 'GEÇ', cls: 'is-late' },
      { key: 'excused', label: 'MAZERETLİ', cls: 'is-excused' },
      { key: 'waiting', label: 'BEKLİYOR', cls: 'is-waiting' }
    ];

    totalsGrid.replaceChildren();
    tiles.forEach(function (tile) {
      totalsGrid.appendChild(
        el('div', { class: 'q-stat ' + tile.cls }, [
          el('div', { class: 'q-stat__value', text: String(totals[tile.key] || 0) }),
          el('div', { class: 'q-stat__label', text: tile.label })
        ])
      );
    });

    var marked = (totals.total || 0) - (totals.waiting || 0);
    var rate = marked > 0 ? Math.round(((totals.present || 0) / marked) * 100) : 0;
    totalsSummary.textContent = (totals.sessions || 0) + ' oturum · katılım oranı %' + rate;
  }

  load();
})();
