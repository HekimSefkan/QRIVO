/**
 * QRIVO web client — light / dark theme toggle.
 *
 * Presentation only. The OS preference applies (tokens.css) until the user
 * presses the toggle; the choice is then kept in localStorage and written to
 * <html data-theme>, which out-ranks the media query.
 *
 * Loaded in <head> without `defer` on purpose: the stored theme has to be on
 * <html> before the first paint, or a dark page flashes white on a projector.
 */
(function () {
  'use strict';

  var STORAGE_KEY = 'qrivo.theme';
  var root = document.documentElement;
  var systemDark = window.matchMedia('(prefers-color-scheme: dark)');

  function stored() {
    try {
      var value = window.localStorage.getItem(STORAGE_KEY);
      return value === 'light' || value === 'dark' ? value : null;
    } catch (e) { return null; }
  }

  function current() {
    return root.dataset.theme || (systemDark.matches ? 'dark' : 'light');
  }

  /** The button names the theme it switches TO. */
  function label() {
    var text = current() === 'dark' ? 'Açık tema' : 'Koyu tema';
    document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
      button.textContent = text;
    });
  }

  function toggle() {
    var next = current() === 'dark' ? 'light' : 'dark';
    root.dataset.theme = next;
    try { window.localStorage.setItem(STORAGE_KEY, next); } catch (e) { /* private mode */ }
    label();
  }

  var initial = stored();
  if (initial) root.dataset.theme = initial;

  systemDark.addEventListener('change', label);
  document.addEventListener('DOMContentLoaded', function () {
    label();
    document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
      button.addEventListener('click', toggle);
    });
  });
})();
