/**
 * session_timeout.js
 * Drop this <script src="session_timeout.js"> at the bottom of nav.php,
 * AFTER the Bootstrap/jQuery scripts.
 *
 * What it does:
 *  - Tracks user activity (mouse, keyboard, touch, scroll).
 *  - When the tab becomes idle for SESSION_MINUTES, it does a HARD
 *    window.location.href redirect — never an AJAX/fetch call — so the
 *    login page always opens as a full page, not inside the current layout.
 *  - Shows a SweetAlert2 warning 60 s before the deadline with a live
 *    countdown so the user can click "Stay logged in" to reset the timer.
 *  - If the user clicks anywhere on the page while the warning is visible,
 *    the warning is dismissed and the timer resets.
 */

(function () {
  "use strict";

  /* ── Config ─────────────────────────────────────── */
  const SESSION_MINUTES = 30; // must match your PHP session lifetime
  const WARN_BEFORE_SEC = 60; // show warning this many seconds before logout
  const LOGOUT_URL = "/login.php?reason=timeout";
  const PING_URL = "backend/ping.php"; // optional keep-alive endpoint (can be empty string '')

  /* ── State ──────────────────────────────────────── */
  const SESSION_MS = SESSION_MINUTES * 60 * 1000;
  const WARN_MS = WARN_BEFORE_SEC * 1000;
  let idleTimer = null;
  let warnTimer = null;
  let countdown = null;
  let swalWarning = null;
  let lastActive = Date.now();
  let warningOpen = false;

  /* ── Hard redirect (always full-page) ───────────── */
  function forceLogout() {
    clearAllTimers();
    // Use replace() so the back-button can't return to the authenticated page
    window.location.replace(LOGOUT_URL);
  }

  /* ── Reset all timers ───────────────────────────── */
  function clearAllTimers() {
    clearTimeout(idleTimer);
    clearTimeout(warnTimer);
    clearInterval(countdown);
  }

  /* ── Dismiss the warning popup ──────────────────── */
  function dismissWarning() {
    if (swalWarning && warningOpen) {
      warningOpen = false;
      swalWarning.close();
      swalWarning = null;
    }
  }

  /* ── Optional: ping the server to keep PHP session alive ── */
  function pingServer() {
    if (!PING_URL) return;
    fetch(PING_URL, { method: "POST", credentials: "same-origin" }).catch(
      () => {},
    );
  }

  /* ── Show the 60-second warning ─────────────────── */
  function showWarning() {
    if (warningOpen) return;
    warningOpen = true;

    let remaining = WARN_BEFORE_SEC;

    /* Use the same SweetAlert2 instance already loaded by nav.php */
    Swal.fire({
      icon: "warning",
      title: "Still there?",
      html: `You'll be logged out in <strong id="swal-countdown">${remaining}</strong> seconds due to inactivity.`,
      showCancelButton: false,
      confirmButtonText:
        '<i class="bi bi-check-circle me-1"></i> Stay logged in',
      confirmButtonColor: "#c01a1a",
      allowOutsideClick: false,
      allowEscapeKey: false,
      width: "360px",
      customClass: {
        popup: "swal-logout-popup",
        title: "swal-logout-title",
        htmlContainer: "swal-logout-text",
        confirmButton: "swal-logout-confirm",
      },
    }).then(function (result) {
      clearInterval(countdown);
      warningOpen = false;
      swalWarning = null;
      if (result.isConfirmed) {
        /* User clicked Stay — reset the idle timer and ping server */
        pingServer();
        resetTimer();
      }
    });

    /* Tick the countdown every second */
    countdown = setInterval(function () {
      remaining -= 1;
      const el = document.getElementById("swal-countdown");
      if (el) el.textContent = remaining;
      if (remaining <= 0) {
        clearInterval(countdown);
        forceLogout();
      }
    }, 1000);
  }

  /* ── Arm (or re-arm) the two-stage timer ────────── */
  function resetTimer() {
    clearAllTimers();
    lastActive = Date.now();

    /* Stage 1 — show warning */
    warnTimer = setTimeout(function () {
      showWarning();
    }, SESSION_MS - WARN_MS);

    /* Stage 2 — force logout (safety net if warning is somehow missed) */
    idleTimer = setTimeout(function () {
      dismissWarning();
      forceLogout();
    }, SESSION_MS);
  }

  /* ── Activity listeners ─────────────────────────── */
  const ACTIVITY_EVENTS = [
    "mousemove",
    "mousedown",
    "keydown",
    "touchstart",
    "scroll",
    "click",
  ];

  ACTIVITY_EVENTS.forEach(function (evt) {
    document.addEventListener(
      evt,
      function () {
        /* If the warning is open, any activity dismisses it and resets */
        if (warningOpen) {
          dismissWarning();
          clearInterval(countdown);
          pingServer();
        }
        /* Throttle: only reset if >10 s since last reset to avoid hammering */
        if (Date.now() - lastActive > 10000) {
          resetTimer();
        }
      },
      { passive: true },
    );
  });

  /* ── Handle tab visibility change ───────────────── */
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "visible") {
      /* Tab came back into focus — check if session would have expired */
      if (Date.now() - lastActive >= SESSION_MS) {
        forceLogout();
      } else {
        resetTimer();
      }
    }
  });

  /* ── Kick off the timer immediately on page load ── */
  resetTimer();
})();
