/**
 * QRIVO web client — the visible countdown under the live QR.
 *
 * Presentation only, and deliberately outside live.js: it makes no request and
 * drives nothing. It watches #qrCanvas and, each time live.js draws a new QR,
 * counts down the refresh interval live.js has already printed in #qrRefresh.
 * When no QR is on screen (closed or cancelled session) the countdown hides.
 *
 * It reports what is on screen; it does not decide whether a code is valid —
 * the server does.
 */
(function () {
  'use strict';

  var ENDING_SECONDS = 5;

  var canvas = document.getElementById('qrCanvas');
  var refresh = document.getElementById('qrRefresh');
  var box = document.getElementById('qrCountdown');
  if (!canvas || !refresh || !box) return;

  var label = box.querySelector('[data-countdown-label]');
  var value = box.querySelector('[data-countdown-value]');
  var bar = box.querySelector('[data-countdown-bar]');
  var total = 0;
  var drawnAt = 0;

  function paint() {
    if (box.hidden) return;

    // Clock-based, not tick-based: browsers throttle timers in hidden tabs.
    var left = Math.max(0, total - (Date.now() - drawnAt) / 1000);
    var shown = Math.ceil(left);

    label.textContent = shown > 0 ? 'Yeni kod' : 'Yeni kod bekleniyor…';
    value.textContent = shown > 0 ? shown + ' sn' : '';
    bar.style.transform = 'scaleX(' + (left / total) + ')';
    box.classList.toggle('is-ending', shown <= ENDING_SECONDS);
  }

  function onRedraw() {
    var seconds = parseInt(refresh.textContent, 10);
    box.hidden = !canvas.querySelector('svg') || !(seconds > 0);
    if (box.hidden) return;

    total = seconds;
    drawnAt = Date.now();
    paint();
  }

  new MutationObserver(onRedraw).observe(canvas, { childList: true });
  window.setInterval(paint, 250);
})();
