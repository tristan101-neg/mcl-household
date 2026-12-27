/* Household app — page script (was inside index.php). Settings come from window.APK (views/app.php). */
(function () {
  "use strict";
  var CAN_EDIT = !!(window.APK && APK.canEdit);
  var API = location.pathname + "?api=";
  var $ = function (id) {
    return document.getElementById(id);
  };
  var view = $("view");
  var META = null;

  /* ── Helpers ─────────────────────────────────────────────────────────── */
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return {
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#39;",
      }[c];
    });
  }
  function peso(n) {
    return (
      "₱" +
      Number(n || 0).toLocaleString("en-PH", {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
      })
    );
  }
  function num(n) {
    return Number(n || 0).toLocaleString("en-PH");
  }
  function today() {
    var d = new Date();
    return (
      d.getFullYear() +
      "-" +
      String(d.getMonth() + 1).padStart(2, "0") +
      "-" +
      String(d.getDate()).padStart(2, "0")
    );
  }
  function photo(list, alt) {
    list = (list || []).slice();
    if (!list.length) list.push(alt);
    return (
      '<img src="' +
      esc(list[0]) +
      '" alt="" loading="lazy" data-next="' +
      esc(JSON.stringify(list.slice(1).concat([alt]))) +
      '" onerror="apkImg(this)">'
    );
  }
  window.apkImg = function (img) {
    var n = [];
    try {
      n = JSON.parse(img.getAttribute("data-next") || "[]");
    } catch (e) {}
    if (!n.length) {
      img.onerror = null;
      return;
    }
    img.setAttribute("data-next", JSON.stringify(n.slice(1)));
    img.src = n[0];
  };
  function loading() {
    return '<div class="load"><div class="spin"></div></div>';
  }
  // Voting status icon (from the voters' list): Y SPG ✓ green, N MFA ✕ red, U unverified ? grey
  var HAS_VOTERS = !!(window.APK && APK.hasVoters);
  var VOTE = {
    Y: ["check-circle-fill", "vs-y", "SPG"],
    N: ["x-circle-fill", "vs-n", "MFA"],
    U: ["question-circle-fill", "vs-u", "Unverified"],
  };
  function vIcon(v) {
    var x = VOTE[String(v || "").toUpperCase()];
    return x
      ? ' <i class="bi bi-' +
          x[0] +
          " vs " +
          x[1] +
          '" title="' +
          x[2] +
          '" aria-label="' +
          x[2] +
          '"></i>'
      : "";
  }
  function vLabel(v) {
    var x = VOTE[String(v || "").toUpperCase()];
    if (!x && !HAS_VOTERS) return "";
    return x
      ? '<span class="vtag ' +
          x[1] +
          '"><i class="bi bi-' +
          x[0] +
          '"></i>' +
          x[2] +
          "</span>"
      : '<span class="vtag vs-u"><i class="bi bi-dash-circle"></i>Not in voters\' list</span>';
  }
  function emptyBox(icon, text) {
    return (
      '<div class="empty"><i class="bi bi-' +
      icon +
      '"></i>' +
      esc(text) +
      "</div>"
    );
  }

  var toastT;
  function toast(text, bad) {
    var t = $("toast");
    t.className = "toast on " + (bad ? "bad" : "ok");
    t.querySelector("i").className =
      "bi bi-" + (bad ? "exclamation-circle-fill" : "check-circle-fill");
    t.querySelector("span").textContent = text;
    clearTimeout(toastT);
    toastT = setTimeout(
      function () {
        t.classList.remove("on");
      },
      bad ? 4500 : 2600,
    );
  }
  var routeGen = 0; // goes up on every screen change / refresh; older replies are dropped
  function get(what, params) {
    var q = API + encodeURIComponent(what),
      gen = routeGen;
    Object.keys(params || {}).forEach(function (k) {
      if (params[k] !== "" && params[k] != null)
        q += "&" + k + "=" + encodeURIComponent(params[k]);
    });
    q += "&_=" + Date.now(); // never served from a cache (WebView, hosting cache, proxy)
    return fetch(q, {
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        "X-Requested-With": "XMLHttpRequest",
        "Cache-Control": "no-cache",
      },
    })
      .then(function (r) {
        if (gen !== routeGen && what !== "meta" && what !== "news")
          return new Promise(function () {}); // screen changed: ignore this old reply
        if (r.status === 401) {
          location.replace(location.pathname + "?expired=1");
          throw new Error("signed out");
        }
        return r.json().catch(function () {
          return { ok: false, msg: "The server sent an unexpected reply." };
        });
      })
      .then(function (d) {
        if (gen !== routeGen && what !== "meta" && what !== "news")
          return new Promise(function () {}); // checked again after reading the reply
        if (!d.ok) throw new Error(d.msg || "Something went wrong.");
        return d;
      });
  }
  function failBox(err, retry) {
    return (
      '<div class="empty"><i class="bi bi-exclamation-triangle"></i>' +
      esc(err.message || "Could not load.") +
      '<div style="margin-top:12px;"><button type="button" class="btn alt" data-retry>Try again</button></div></div>'
    );
  }
  function loadMeta() {
    if (META) return Promise.resolve(META);
    return get("meta").then(function (d) {
      META = d;
      return d;
    });
  }
  function opts(list, cur, blank) {
    var h = blank !== false ? '<option value=""></option>' : "",
      found = false;
    (list || []).forEach(function (v) {
      var sel = String(v).toUpperCase() === String(cur || "").toUpperCase();
      if (sel) found = true;
      h +=
        '<option value="' +
        esc(v) +
        '"' +
        (sel ? " selected" : "") +
        ">" +
        esc(v) +
        "</option>";
    });
    if (cur && !found)
      h +=
        '<option value="' + esc(cur) + '" selected>' + esc(cur) + "</option>";
    return h;
  }
  // Forms use the official list (same as the website's form); filters use what is saved in the records
  function towns(used) {
    return Object.keys((META && (used ? META.used : META.places)) || {}).sort();
  }
  function brgys(town, used) {
    return (
      ((META && (used ? META.used : META.places)) || {})[
        used ? town : String(town || "").toUpperCase()
      ] || []
    );
  }

  /* ── Top bar / nav state ─────────────────────────────────────────────── */
  var TITLES = {
    location: "House Location",
    home: "Household",
    residents: "Residents",
    households: "Households",
    assistance: "Assistance",
  };
  function setTop(title, sub, back) {
    $("topTitle").textContent = title;
    $("topSub").textContent = sub || (window.APK && APK.userName) || "";
    $("topBack").hidden = !back;
    $("topLogo").hidden = !!back;
  }
  function setTab(tab) {
    document.querySelectorAll("#nav a[data-tab]").forEach(function (a) {
      var on = a.getAttribute("data-tab") === tab,
        i = a.querySelector("i");
      a.classList.toggle("on", on);
      if (i && a.getAttribute("data-tab") !== "scan") {
        var base = i.className.replace(/-fill\b/, "");
        i.className = on ? base + "-fill" : base; // filled icon on the selected tab
      }
    });
  }
  $("topBack").addEventListener("click", function () {
    if (history.length > 1) history.back();
    else location.hash = "#home";
  });
  /* ── Refresh: reload this screen with fresh data (also drops the saved lists and form lists) ── */
  var refreshing = false,
    refreshDone = null;
  function refresh(quiet) {
    if (refreshing || sheetOpen || scanOpen) return;
    if (!navigator.onLine) {
      toast("No internet connection.", true);
      return;
    }
    refreshing = true;
    var btn = $("topRefresh");
    btn.classList.add("spinning");
    btn.disabled = true;
    META = null;
    Object.keys(LS).forEach(function (k) {
      LS[k].loaded = false;
    });
    scrollMem = {};
    window.scrollTo(0, 0);
    var done = (refreshDone = function (ok) {
      if (!refreshing) return;
      refreshing = false;
      refreshDone = null;
      btn.classList.remove("spinning");
      btn.disabled = false;
      if (!quiet)
        toast(ok ? "Updated." : "Could not refresh. Please try again.", !ok);
    });
    Promise.resolve(route(true)).then(
      function () {
        done(!view.querySelector("[data-retry]"));
      },
      function () {
        done(false);
      },
    );
    loadMeta().catch(function () {});
    checkNews();
  }
  $("topRefresh").addEventListener("click", function () {
    refresh(false);
  });

  /* Pull down at the top of the screen to refresh */
  (function () {
    var y0 = null,
      pull = 0,
      ind = document.createElement("div");
    ind.className = "ptr";
    ind.innerHTML = '<i class="bi bi-arrow-down"></i>';
    document.body.appendChild(ind);
    document.addEventListener(
      "touchstart",
      function (e) {
        y0 =
          window.scrollY <= 0 &&
          !sheetOpen &&
          !scanOpen &&
          !refreshing &&
          e.touches.length === 1
            ? e.touches[0].clientY
            : null;
        pull = 0;
      },
      { passive: true },
    );
    document.addEventListener(
      "touchmove",
      function (e) {
        if (y0 === null) return;
        pull = Math.max(0, Math.min(120, (e.touches[0].clientY - y0) * 0.5));
        if (window.scrollY > 0) {
          pull = 0;
          y0 = null;
        }
        ind.style.transform =
          "translate(-50%," + (pull - 48) + "px) rotate(" + pull * 3 + "deg)";
        ind.classList.toggle("ready", pull > 64);
        ind.style.opacity = pull > 8 ? 1 : 0;
      },
      { passive: true },
    );
    document.addEventListener("touchend", function () {
      if (y0 !== null && pull > 64) refresh(false);
      y0 = null;
      pull = 0;
      ind.style.transform = "";
      ind.style.opacity = 0;
      ind.classList.remove("ready");
    });
  })();

  /* ── "New" badges on the tabs ──────────────────────────────────────────
   Remembers (on this phone) the newest record you have seen per tab; the server counts what came after. */
  var NEWS_KEYS = ["residents", "households", "assistance"],
    newsMax = null,
    newsT = null;
  function seenGet() {
    try {
      return JSON.parse(localStorage.getItem("hhSeen") || "{}") || {};
    } catch (e) {
      return {};
    }
  }
  function seenSet(o) {
    try {
      localStorage.setItem("hhSeen", JSON.stringify(o));
    } catch (e) {}
  }
  function badge(tab, n) {
    var a = document.querySelector('#nav a[data-tab="' + tab + '"]');
    if (!a) return;
    var b = a.querySelector(".nb");
    if (n > 0) {
      if (!b) {
        b = document.createElement("span");
        b.className = "nb";
        a.appendChild(b);
      }
      b.textContent = n > 99 ? "99+" : n;
      a.classList.add("has-new");
      a.setAttribute(
        "aria-label",
        a.textContent.replace(/\d+\+?$/, "") + " (" + n + " new)",
      );
    } else {
      if (b) b.remove();
      a.classList.remove("has-new");
      a.removeAttribute("aria-label");
    }
  }
  function markSeen(tab) {
    if (NEWS_KEYS.indexOf(tab) === -1) return;
    badge(tab, 0);
    if (!newsMax) return;
    var s = seenGet();
    s[tab] = newsMax[tab];
    seenSet(s);
  }
  function checkNews() {
    if (!navigator.onLine || document.visibilityState === "hidden")
      return Promise.resolve();
    var s = seenGet(),
      q = {};
    NEWS_KEYS.forEach(function (k) {
      q[k] = s[k] == null ? -1 : s[k];
    });
    return get("news", q)
      .then(function (d) {
        newsMax = d.max;
        var cur = (location.hash || "#home").slice(1).split("/")[0],
          changed = false;
        NEWS_KEYS.forEach(function (k) {
          if (s[k] == null || k === cur) {
            s[k] = d.max[k];
            changed = true;
            badge(k, 0);
          } // first time, or you are on that tab
          else badge(k, d.new[k]);
        });
        if (changed) seenSet(s);
      })
      .catch(function () {});
  }
  // What you add yourself is not "new" for you
  function absorbOwn(keys) {
    get("news", {})
      .then(function (d) {
        newsMax = d.max;
        var s = seenGet();
        keys.forEach(function (k) {
          if (s[k] != null) s[k] = Math.max(s[k], d.max[k]);
          badge(k, 0);
        });
        seenSet(s);
      })
      .catch(function () {});
  }
  function newsLoop() {
    clearTimeout(newsT);
    newsT = setTimeout(function () {
      checkNews().then(newsLoop);
    }, 60000);
  }
  // Tapping the tab you are already on reloads it (and clears its badge)
  document.querySelectorAll("#nav a[data-tab]").forEach(function (a) {
    a.addEventListener("click", function (e) {
      var tab = a.getAttribute("data-tab");
      if (
        tab !== "scan" &&
        location.hash.slice(1).split("/")[0] === tab &&
        a.classList.contains("has-new")
      ) {
        e.preventDefault();
        markSeen(tab);
        LS[tab] && (LS[tab].loaded = false);
        route(true);
      }
    });
  });
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "visible") checkNews().then(newsLoop);
  });
  document.addEventListener("visibilitychange", function () {
    if ($("fc").hidden) return;
    if (document.hidden) fcStop();
    else if (!$("fcLive").hidden) fcStart();
  });

  /* Back in the app after a while (e.g. 5 minutes in another app): refresh quietly */
  var hiddenAt = 0;
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "hidden") hiddenAt = Date.now();
    else if (hiddenAt && Date.now() - hiddenAt > 5 * 60 * 1000) refresh(true);
  });
  $("topOut").addEventListener("click", function () {
    openSheet(
      '<i class="bi bi-box-arrow-right"></i>Sign out',
      '<p style="font-size:.9rem;line-height:1.5;">Sign out of the app on this phone?</p>',
      '<button type="button" class="btn ghost" data-close>Cancel</button><a class="btn" href="' +
        location.pathname +
        '?logout=1"><i class="bi bi-box-arrow-right"></i>Sign out</a>',
    );
  });

  /* ── Sheet (forms, filters, confirm) ─────────────────────────────────── */
  var sheetOpen = false,
    sheetOnClose = null,
    afterClose = null;
  function openSheet(title, body, foot, full, onClose) {
    $("shTitle").innerHTML = title;
    $("shBody").innerHTML = body;
    $("shFoot").innerHTML = foot || "";
    $("shFoot").hidden = !foot;
    $("sheet").classList.toggle("full", !!full);
    $("sheet").classList.add("on");
    $("dim").classList.add("on");
    $("shBody").scrollTop = 0;
    sheetOnClose = onClose || null;
    if (!sheetOpen) {
      sheetOpen = true;
      history.pushState({ sheet: 1 }, "");
    } // phone back button closes it
    document.body.style.overflow = "hidden";
  }
  // then(): runs after the sheet's history entry is gone (so a following navigation isn't undone)
  function closeSheet(fromPop, then) {
    if (!sheetOpen) {
      if (then) then();
      return;
    }
    var extraBack = 0;
    if (pickOpen) {
      var pk = document.querySelector("#sheet .pick");
      if (pk) pk.remove();
      pickOpen = false;
      extraBack = 1;
    }
    sheetOpen = false;
    $("sheet").classList.remove("on");
    $("dim").classList.remove("on");
    document.body.style.overflow = "";
    if (sheetOnClose) {
      var f = sheetOnClose;
      sheetOnClose = null;
      f();
    }
    if (fromPop) {
      if (then) then();
    } else {
      afterClose = then || null;
      history.go(-1 - extraBack);
    }
  }
  $("shX").addEventListener("click", function () {
    closeSheet();
  });
  $("dim").addEventListener("click", function () {
    closeSheet();
  });
  $("sheet").addEventListener("click", function (e) {
    if (e.target.closest("[data-close]")) closeSheet();
  });
  window.addEventListener("popstate", function () {
    if (ignorePop) {
      ignorePop = false;
      return;
    } // our own history.back() after closing the head picker / face camera
    if (hcClose) {
      hcClose(true);
      return;
    } // phone back button closes the house camera
    if (!$("fc").hidden) {
      closeFace(true);
      return;
    } // phone back button closes the face camera
    if (idOpen) {
      closeIdScan(true);
      return;
    } // phone back button closes the ID scanner
    if (scanOpen) {
      closeScanner(true);
      return;
    } // phone back button closes the scanner
    if (pickOpen) {
      var pk = document.querySelector("#sheet .pick");
      if (pk && pk._close) pk._close(true);
      return;
    }
    if (sheetOpen) closeSheet(true);
    else if (afterClose) {
      var f = afterClose;
      afterClose = null;
      f();
    }
  });

  /* ── Router ──────────────────────────────────────────────────────────── */
  var scrollMem = {};
  var lastKey = "";
  function route(force) {
    routeGen++;
    if (refreshing && !force && refreshDone) refreshDone(true); // moved to another screen while refreshing
    var h = (location.hash || "#home").slice(1);
    var parts = h.split("/");
    var key = parts[0] || "home";
    if (lastKey) scrollMem[lastKey] = window.scrollY;
    locLeave(h);
    var full = h;
    $("fab").hidden = true;
    if (key === "person" && parts[1]) {
      setTab("residents");
      return showPerson(+parts[1], full);
    }
    if (key === "household" && parts[1]) {
      setTab("households");
      return showHousehold(+parts[1], full);
    }
    if (key === "locate" && parts[1] && CAN_EDIT) {
      setTab("households");
      lastKey = "";
      return showLocate(+parts[1]);
    }
    if (!TITLES[key] || (key === "location" && !CAN_EDIT)) key = "home";
    setTab(key === "location" ? "households" : key);
    setTop(TITLES[key], "", key === "location");
    markSeen(key);
    lastKey = key;
    return {
      home: showHome,
      residents: showResidents,
      households: showHouseholds,
      assistance: showAssistance,
      location: showLocations,
    }[key](force);
  }
  window.addEventListener("hashchange", function () {
    if (!sheetOpen && !scanOpen) route();
  });

  /* ── HOME ─────────────────────────────────────────────────────────────── */
  function showHome() {
    view.innerHTML = loading();
    return get("stats")
      .then(function (d) {
        var pct = function (a, b) {
          return b ? (a / b) * 100 : 0;
        };
        var fmtPct = function (v) {
          return v > 0 && v < 0.1
            ? "&lt;0.1%"
            : v > 0 && v < 10
              ? v.toFixed(1) + "%"
              : Math.round(v) + "%";
        };
        var cover = pct(d.assisted, d.residents);
        var hr = new Date().getHours();
        var hello =
          hr < 12
            ? "Good morning"
            : hr < 18
              ? "Good afternoon"
              : "Good evening";
        var first = ((window.APK && APK.userName) || "" || "").split(" ")[0];
        var trend = d.monthCount - d.lastMonthCount;
        var mMax = Math.max(
          1,
          Math.max.apply(
            null,
            d.months.map(function (m) {
              return m.c;
            }),
          ),
        );
        var pMax = Math.max(1, (d.programs[0] || {}).c || 1);
        var tMax = Math.max(1, (d.towns[0] || {}).c || 1);
        var sexT = d.sex.m + d.sex.f,
          ageT = d.ages.kids + d.ages.adults + d.ages.seniors;

        var h = "";
        // Greeting + coverage
        h +=
          '<div class="hero"><div class="hi">' +
          hello +
          (first ? ", " + esc(first) : "") +
          "</div>" +
          '<div class="dt">' +
          new Date().toLocaleDateString("en-PH", {
            weekday: "long",
            month: "long",
            day: "numeric",
            year: "numeric",
          }) +
          "</div>" +
          '<div class="cov"><div class="cv"><b>' +
          fmtPct(cover) +
          "</b> of residents have received assistance</div>" +
          '<div class="meter"><u style="width:' +
          Math.min(100, cover).toFixed(1) +
          "%;min-width:" +
          (d.assisted ? "3px" : "0") +
          '"></u></div>' +
          '<div class="cs">' +
          num(d.assisted) +
          " of " +
          num(d.residents) +
          " residents</div></div></div>";
        // Counts
        h +=
          '<div class="stats">' +
          stat(
            "people",
            "Residents",
            num(d.residents),
            d.households
              ? (d.residents / d.households).toFixed(1) + " per household"
              : "",
          ) +
          stat("houses", "Households", num(d.households), "") +
          stat("person-check", "Assisted", num(d.assisted), "people") +
          stat(
            "gift",
            "Given",
            num(d.given),
            d.monthCount +
              " this month" +
              (trend
                ? " (" + (trend > 0 ? "▲" : "▼") + Math.abs(trend) + ")"
                : ""),
          ) +
          "</div>" +
          locLink();
        h += '<div class="dash">';
        // Assistance per month
        h +=
          '<div class="panel"><div class="ph-h"><i class="bi bi-bar-chart-fill"></i>Assistance per month<span>last 6 months</span></div>' +
          '<div class="cols6">' +
          d.months
            .map(function (m) {
              return (
                '<div class="c6' +
                (m.now ? " now" : "") +
                '"><em>' +
                (m.c ? num(m.c) : "") +
                '</em><i><u style="height:' +
                Math.max(m.c ? 4 : 0, (m.c / mMax) * 100).toFixed(1) +
                '%"></u></i><small>' +
                esc(m.m) +
                "</small></div>"
              );
            })
            .join("") +
          "</div></div>";
        // Programs
        h +=
          '<div class="panel"><div class="ph-h"><i class="bi bi-gift-fill"></i>Top programs<span>records</span></div>' +
          (d.programs.length
            ? '<div class="hb">' +
              d.programs
                .map(function (p) {
                  return (
                    '<a class="hrow" href="#assistance" data-program="' +
                    esc(p.n) +
                    '"><b>' +
                    esc(p.n) +
                    '</b><i><u style="width:' +
                    ((p.c / pMax) * 100).toFixed(1) +
                    '%"></u></i><span>' +
                    num(p.c) +
                    "</span></a>"
                  );
                })
                .join("") +
              "</div>"
            : emptyBox("gift", "No assistance recorded yet.")) +
          "</div>";
        // Who the residents are
        h +=
          '<div class="panel"><div class="ph-h"><i class="bi bi-person-lines-fill"></i>Residents<span>' +
          num(d.residents) +
          "</span></div>" +
          '<div class="split"><div class="sl"><span>Male</span><b>' +
          num(d.sex.m) +
          '</b></div><div class="sl r"><span>Female</span><b>' +
          num(d.sex.f) +
          "</b></div></div>" +
          '<div class="stack"><u class="m" style="width:' +
          pct(d.sex.m, sexT).toFixed(1) +
          '%"></u><u class="f" style="width:' +
          pct(d.sex.f, sexT).toFixed(1) +
          '%"></u></div>' +
          '<div class="ages">' +
          ageBox("Children", "0–17", d.ages.kids, ageT) +
          ageBox("Adults", "18–59", d.ages.adults, ageT) +
          ageBox("Seniors", "60+", d.ages.seniors, ageT) +
          "</div>" +
          (d.deceased
            ? '<div class="foot-n"><i class="bi bi-info-circle"></i>' +
              num(d.deceased) +
              " marked deceased</div>"
            : "") +
          "</div>";
        // By town
        h +=
          '<div class="panel"><div class="ph-h"><i class="bi bi-geo-alt-fill"></i>By town<span>residents · assisted</span></div>' +
          (d.towns.length
            ? '<div class="towns">' +
              d.towns
                .map(function (t) {
                  var ap = pct(+t.aid, +t.c);
                  return (
                    '<a class="tw" href="#residents" data-town="' +
                    esc(t.t) +
                    '"><div class="tt"><b>' +
                    esc(t.t) +
                    "</b><span>" +
                    num(t.c) +
                    " · <em>" +
                    fmtPct(ap) +
                    "</em></span></div>" +
                    '<div class="tb"><u style="width:' +
                    ((t.c / tMax) * 100).toFixed(1) +
                    '%"><s style="width:' +
                    ap.toFixed(1) +
                    '%"></s></u></div></a>'
                  );
                })
                .join("") +
              '</div><div class="legend"><span><i class="lg1"></i>Residents</span><span><i class="lg2"></i>Assisted</span></div>'
            : emptyBox("geo-alt", "No residents yet.")) +
          "</div>";
        h += "</div>";
        // Latest assistance
        h +=
          '<div class="sec">Latest assistance<span class="r"><a href="#assistance">See all</a></span></div>' +
          (d.recent.length
            ? '<div class="list grid home">' +
              d.recent
                .map(function (r) {
                  return (
                    '<a class="li" href="#person/' +
                    r.id +
                    '"><span class="ph">' +
                    photo(r.photos, r.alt) +
                    '</span><span class="tx"><div class="n">' +
                    esc(r.name) +
                    vIcon(r.vote) +
                    "</div>" +
                    '<div class="d">' +
                    esc(r.program) +
                    (r.type ? " · " + esc(r.type) : "") +
                    '</div></span><span class="m"><b class="peso">' +
                    peso(r.amount) +
                    "</b>" +
                    esc(r.date) +
                    "</span></a>"
                  );
                })
                .join("") +
              "</div>"
            : emptyBox("gift", "No assistance recorded yet."));
        view.innerHTML = h;
        // Tap a program / town → open its filtered list
        view.querySelectorAll("[data-program]").forEach(function (a) {
          a.onclick = function () {
            var s = LS.assistance;
            s.program = a.dataset.program;
            s.loaded = false;
          };
        });
        view.querySelectorAll("[data-town]").forEach(function (a) {
          a.onclick = function () {
            var s = LS.residents;
            s.town = a.dataset.town;
            s.brgy = "";
            s.loaded = false;
          };
        });
        restoreScroll("home");
      })
      .catch(function (e) {
        view.innerHTML = failBox(e);
      });
  }
  function ageBox(label, range, n, total) {
    var p = total ? (n / total) * 100 : 0;
    return (
      '<div class="ab"><small>' +
      label +
      " <span>" +
      range +
      "</span></small><b>" +
      num(n) +
      '</b><i><u style="width:' +
      p.toFixed(1) +
      '%"></u></i></div>'
    );
  }
  function stat(icon, k, v, s) {
    return (
      '<div class="stat"><div class="k"><i class="bi bi-' +
      icon +
      '"></i>' +
      k +
      '</div><div class="v">' +
      v +
      "</div>" +
      (s ? '<div class="s">' + esc(s) + "</div>" : "") +
      "</div>"
    );
  }
  function restoreScroll(key) {
    window.scrollTo(0, scrollMem[key] || 0);
  }

  /* ── Lists with search, filter and "load more" ───────────────────────── */
  var LS = {
    residents: {
      q: "",
      town: "",
      brgy: "",
      aid: "",
      rows: [],
      offset: 0,
      more: false,
      total: 0,
      loaded: false,
    },
    location: {
      q: "",
      town: "",
      brgy: "",
      on: "0",
      rows: [],
      offset: 0,
      more: false,
      loaded: false,
    },
    households: {
      q: "",
      town: "",
      brgy: "",
      rows: [],
      offset: 0,
      more: false,
      total: 0,
      loaded: false,
    },
    assistance: {
      q: "",
      program: "",
      from: "",
      to: "",
      town: "",
      rows: [],
      offset: 0,
      more: false,
      loaded: false,
      sum: null,
    },
  };
  function toolsBar(key, ph) {
    var s = LS[key];
    var filtered =
      key === "assistance"
        ? s.program || s.from || s.to || s.town
        : s.town || s.brgy;
    return (
      '<div class="tools"><div class="search"><div class="box"><i class="bi bi-search"></i>' +
      '<input type="search" id="q" placeholder="' +
      esc(ph) +
      '" value="' +
      esc(s.q) +
      '" enterkeyhint="search" autocomplete="off">' +
      '<button type="button" class="x" id="qx"' +
      (s.q ? "" : " hidden") +
      ' aria-label="Clear"><i class="bi bi-x-circle-fill"></i></button></div>' +
      '<button type="button" class="fbtn' +
      (filtered ? " on" : "") +
      '" id="fbtn" aria-label="Filter"><i class="bi bi-sliders"></i></button></div>' +
      '<div class="chips" id="chips"></div></div>'
    );
  }
  function chipsFor(key) {
    var s = LS[key],
      c = [];
    if (key === "residents")
      c.push(
        '<button type="button" class="chip' +
          (s.aid ? " on" : "") +
          '" data-chip="aid"><i class="bi bi-gift"></i>With assistance</button>',
      );
    if (s.program)
      c.push(
        '<button type="button" class="chip on" data-clear="program">' +
          esc(s.program) +
          '<i class="bi bi-x"></i></button>',
      );
    if (s.town)
      c.push(
        '<button type="button" class="chip on" data-clear="town">' +
          esc(s.town) +
          '<i class="bi bi-x"></i></button>',
      );
    if (s.brgy)
      c.push(
        '<button type="button" class="chip on" data-clear="brgy">' +
          esc(s.brgy) +
          '<i class="bi bi-x"></i></button>',
      );
    if (s.from || s.to)
      c.push(
        '<button type="button" class="chip on" data-clear="dates">' +
          esc((s.from || "…") + " → " + (s.to || "…")) +
          '<i class="bi bi-x"></i></button>',
      );
    $("chips").innerHTML = c.join("");
    $("chips").hidden = !c.length;
  }
  function wireTools(key, reload) {
    var s = LS[key],
      t = null;
    $("q").addEventListener("input", function () {
      var v = this.value;
      $("qx").hidden = !v;
      clearTimeout(t);
      t = setTimeout(function () {
        s.q = v.trim();
        reload(true);
      }, 350);
    });
    $("q").addEventListener("keydown", function (e) {
      if (e.key === "Enter") {
        this.blur();
      }
    });
    $("qx").addEventListener("click", function () {
      $("q").value = "";
      this.hidden = true;
      s.q = "";
      reload(true);
    });
    $("fbtn").addEventListener("click", function () {
      filterSheet(key, reload);
    });
    $("chips").addEventListener("click", function (e) {
      var b = e.target.closest("[data-chip],[data-clear]");
      if (!b) return;
      if (b.dataset.chip === "aid") s.aid = s.aid ? "" : "1";
      var c = b.dataset.clear;
      if (c === "town") {
        s.town = "";
        s.brgy = "";
      } else if (c === "dates") {
        s.from = "";
        s.to = "";
      } else if (c) s[c] = "";
      reload(true);
    });
    chipsFor(key);
  }
  function filterSheet(key, reload) {
    loadMeta()
      .then(function () {
        var s = LS[key],
          body = "";
        if (key === "assistance") {
          body +=
            '<div class="fg"><label>Program</label><select id="fProgram">' +
            opts(META.programs, s.program) +
            "</select></div>" +
            '<div class="fg2"><div class="fg"><label>From</label><input type="date" id="fFrom" value="' +
            esc(s.from) +
            '"></div>' +
            '<div class="fg"><label>To</label><input type="date" id="fTo" value="' +
            esc(s.to) +
            '"></div></div>';
        }
        body +=
          '<div class="fg"><label>Town / municipality</label><select id="fTown">' +
          opts(towns(true), s.town) +
          "</select></div>";
        if (key !== "assistance")
          body +=
            '<div class="fg"><label>Barangay</label><select id="fBrgy">' +
            opts(brgys(s.town, true), s.brgy) +
            "</select></div>";
        openSheet(
          '<i class="bi bi-sliders"></i>Filter',
          body,
          '<button type="button" class="btn ghost" id="fReset">Reset</button><button type="button" class="btn" id="fApply">Show results</button>',
        );
        if ($("fBrgy"))
          $("fTown").addEventListener("change", function () {
            $("fBrgy").innerHTML = opts(brgys(this.value, true), "");
          });
        $("fReset").addEventListener("click", function () {
          s.town = "";
          s.brgy = "";
          s.program = "";
          s.from = "";
          s.to = "";
          closeSheet(false, function () {
            reload(true);
          });
        });
        $("fApply").addEventListener("click", function () {
          s.town = $("fTown").value;
          if ($("fBrgy")) s.brgy = $("fBrgy").value;
          if ($("fProgram")) {
            s.program = $("fProgram").value;
            s.from = $("fFrom").value;
            s.to = $("fTo").value;
          }
          closeSheet(false, function () {
            reload(true);
          });
        });
      })
      .catch(function (e) {
        toast(e.message, true);
      });
  }
  function infinite(btnId, fn) {
    var b = $(btnId);
    if (!b) return;
    b.addEventListener("click", fn);
    if ("IntersectionObserver" in window) {
      var io = new IntersectionObserver(
        function (en) {
          if (en[0].isIntersecting && !b.disabled) fn();
        },
        { rootMargin: "300px" },
      );
      io.observe(b);
    }
  }

  /* ── RESIDENTS ───────────────────────────────────────────────────────── */
  function personLi(r) {
    var tags =
      (r.head ? '<span class="tag yel">Head</span>' : "") +
      (r.dead ? '<span class="tag red">Deceased</span>' : "");
    return (
      '<a class="li' +
      (r.head ? " head" : "") +
      '" href="#person/' +
      r.id +
      '"><span class="ph">' +
      photo(r.photos, r.alt) +
      "</span>" +
      '<span class="tx"><div class="n">' +
      esc(r.name) +
      vIcon(r.vote) +
      '</div><div class="d">' +
      (r.age ? esc(r.age) + " yrs · " : "") +
      esc(r.addr || "—") +
      "</div></span>" +
      '<span class="m">' +
      tags +
      '</span><i class="bi bi-chevron-right go"></i></a>'
    );
  }
  function showResidents(force) {
    var s = LS.residents;
    view.innerHTML =
      toolsBar("residents", "Search name or ID no.") +
      '<div id="lc"></div><div id="lm"></div>';
    wireTools("residents", load);
    if (CAN_EDIT) {
      $("fab").hidden = false;
      $("fab").onclick = function () {
        personForm({ mode: "new" });
      };
    }
    // saved list is used for 2 minutes when you come back to this tab; after that it reloads
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) {
      paint();
      restoreScroll("residents");
      return Promise.resolve();
    }
    return load(true);

    function load(reset) {
      if (reset) {
        s.offset = 0;
        s.rows = [];
        $("lc").innerHTML = loading();
        $("lm").innerHTML = "";
        chipsFor("residents");
        $("fbtn").classList.toggle("on", !!(s.town || s.brgy));
      }
      return get("residents", {
        q: s.q,
        town: s.town,
        brgy: s.brgy,
        aid: s.aid,
        offset: s.offset,
      })
        .then(function (d) {
          s.rows = s.rows.concat(d.rows);
          s.more = d.more;
          s.total = d.total;
          s.offset += d.rows.length;
          s.loaded = true;
          s.at = Date.now();
          paint();
        })
        .catch(function (e) {
          $("lc").innerHTML = failBox(e);
          $("lc").querySelector("[data-retry]").onclick = function () {
            load(true);
          };
        });
    }
    function paint() {
      $("lc").innerHTML = s.rows.length
        ? '<div class="count">' +
          num(s.total) +
          " resident" +
          (s.total === 1 ? "" : "s") +
          '</div><div class="list grid">' +
          s.rows.map(personLi).join("") +
          "</div>"
        : emptyBox(
            "person",
            s.q ? 'No resident matches "' + s.q + '".' : "No residents found.",
          );
      $("lm").innerHTML = s.more
        ? '<button type="button" class="more" id="lmore">Load more</button>'
        : "";
      infinite("lmore", function () {
        $("lmore").disabled = true;
        $("lmore").textContent = "Loading…";
        load(false);
      });
    }
  }

  /* ── RESIDENT PROFILE ────────────────────────────────────────────────── */
  var curPerson = null;
  function showPerson(id, key) {
    setTop("Resident", "", true);
    view.innerHTML = loading();
    window.scrollTo(0, 0);
    return get("person", { id: id })
      .then(function (d) {
        var p = d.person;
        curPerson = d;
        setTop(p.head ? "Household head" : "Resident", p.name, true);
        var tags = "";
        if (p.rel)
          tags +=
            '<span class="tag ' +
            (p.head ? "yel" : "blue") +
            '">' +
            esc(p.rel) +
            "</span>";
        if (p.status)
          tags +=
            '<span class="tag' +
            (/deceased/i.test(p.status) ? " red" : "") +
            '">' +
            esc(p.status) +
            "</span>";
        if (d.assistance.length)
          tags +=
            '<span class="tag green"><i class="bi bi-gift-fill"></i>' +
            d.assistance.length +
            " assistance</span>";
        var raw = p.raw || {};
        var headM = d.members.filter(function (m) {
          return m.head;
        })[0];
        // one box: label on top, value below (w = width out of 6)
        var cell = function (w, k, v) {
          v = String(v == null ? "" : v).trim();
          return (
            '<div class="dv-f w' +
            w +
            '"><dt>' +
            k +
            "</dt><dd" +
            (v ? "" : ' class="none"') +
            ">" +
            esc(v || "—") +
            "</dd></div>"
          );
        };
        var pane = function (id, on, cells) {
          return (
            '<dl class="dv-p' +
            (on ? " on" : "") +
            '" id="' +
            id +
            '">' +
            cells.join("") +
            "</dl>"
          );
        };
        var total = d.assistance.reduce(function (a, b) {
          return a + (b.amount || 0);
        }, 0);
        view.innerHTML =
          '<div class="who"><span class="ph">' +
          photo(p.photos, p.alt) +
          '</span><div style="min-width:0;"><h2>' +
          esc(p.name) +
          "</h2>" +
          vLabel(p.vote) +
          (p.res
            ? '<div class="sub">' +
              esc(p.idType || "ID") +
              ": " +
              esc(p.res) +
              "</div>"
            : "") +
          '<div class="tags">' +
          tags +
          "</div></div></div>" +
          '<div class="btns">' +
          (CAN_EDIT
            ? '<button type="button" class="btn green" id="bAid"><i class="bi bi-gift"></i>Give assistance</button>' +
              '<button type="button" class="btn alt" id="bEdit"><i class="bi bi-pencil"></i>Edit</button>'
            : "") +
          (p.hh
            ? '<a class="btn ghost" href="#household/' +
              p.hh +
              '"><i class="bi bi-houses"></i>Household</a>'
            : "") +
          (CAN_EDIT && p.hh
            ? '<button type="button" class="btn ghost" id="bAddM"><i class="bi bi-person-plus"></i>Add member</button>'
            : "") +
          "</div>" +
          '<div class="cols"><div>' +
          '<div class="sec">Details</div><div class="dv">' +
          '<div class="dv-t" id="dvTabs">' +
          '<button type="button" class="on" aria-pressed="true" data-p="dvInfo">Personal info</button>' +
          '<button type="button" aria-pressed="false" data-p="dvHome">Household and address</button>' +
          '<button type="button" aria-pressed="false" data-p="dvMore">Additional info</button>' +
          '</div><div class="dv-b">' +
          pane("dvInfo", true, [
            cell(6, "Last name", raw.last_name),
            cell(6, "First name", raw.first_name),
            cell(4, "Middle name", raw.middle_name),
            cell(2, "Ext.", raw.name_ext),
            cell(3, "Gender", p.sex),
            cell(3, "Marital status", p.civil),
            cell(4, "Birthday", p.birthday),
            cell(2, "Age", p.age),
            cell(3, "Living status", p.status),
            cell(3, "Religion", p.religion),
          ]) +
          pane("dvHome", false, [
            cell(6, "Relationship", p.rel),
            cell(6, "Household head", headM ? headM.name : ""),
            cell(6, "City / Municipality", raw.city_municipality),
            cell(6, "Barangay", raw.barangay),
            cell(6, "Street", raw.purok),
            cell(6, "Province", raw.province),
          ]) +
          pane("dvMore", false, [
            cell(6, "Educational attainment", p.educ),
            cell(6, "Course / Strand", p.course),
            cell(6, "Occupation", p.occupation),
            cell(6, "Cellphone no.", p.phone),
            cell(6, "Remarks", p.remarks),
          ]) +
          "</div></div></div><div>" +
          '<div class="sec">Assistance received' +
          (d.assistance.length
            ? '<span class="r peso">' + peso(total) + "</span>"
            : "") +
          "</div>" +
          (d.assistance.length
            ? '<div class="rows">' +
              d.assistance.map(aidRow).join("") +
              "</div>"
            : '<div class="card">' +
              emptyBox("gift", "No assistance recorded yet.") +
              "</div>") +
          (d.members.length
            ? '<div class="sec">Household · ' +
              d.members.length +
              " member" +
              (d.members.length === 1 ? "" : "s") +
              '</div><div class="list">' +
              d.members
                .map(function (m) {
                  var me = m.id === p.id;
                  return (
                    '<a class="li' +
                    (m.head ? " head" : "") +
                    '" href="#person/' +
                    m.id +
                    '"' +
                    (me ? ' style="background:#eef0ff;"' : "") +
                    '><span class="ph">' +
                    photo(m.photos, m.alt) +
                    "</span>" +
                    '<span class="tx"><div class="n">' +
                    esc(m.name) +
                    vIcon(m.vote) +
                    (me ? ' <span class="tag blue">Viewing</span>' : "") +
                    '</div><div class="d">' +
                    esc(m.rel || "") +
                    (m.age ? " · " + esc(m.age) + " yrs" : "") +
                    "</div></span>" +
                    '<i class="bi bi-chevron-right go"></i></a>'
                  );
                })
                .join("") +
              "</div>"
            : "") +
          "</div></div>";
        // Details: one section at a time
        $("dvTabs").onclick = function (e) {
          var b = e.target.closest("button");
          if (!b) return;
          this.querySelectorAll("button").forEach(function (x) {
            x.classList.toggle("on", x === b);
            x.setAttribute("aria-pressed", x === b ? "true" : "false");
            $(x.getAttribute("data-p")).classList.toggle("on", x === b);
          });
        };
        if ($("bAid"))
          $("bAid").onclick = function () {
            aidForm(p);
          };
        if ($("bEdit"))
          $("bEdit").onclick = function () {
            personForm({ mode: "edit", person: p });
          };
        if ($("bAddM"))
          $("bAddM").onclick = function () {
            personForm({
              mode: "member",
              hh: p.hh,
              hhHasHead: d.members.some(function (m) {
                return m.head;
              }),
            });
          };
      })
      .catch(function (e) {
        view.innerHTML = failBox(e);
        var r = view.querySelector("[data-retry]");
        if (r)
          r.onclick = function () {
            showPerson(id);
          };
      });
  }
  function aidRow(a) {
    return (
      '<div class="aid"><b>' +
      esc(a.program) +
      '</b><span class="amt peso">' +
      (a.amount ? peso(a.amount) : "") +
      "</span>" +
      "<small>" +
      esc([a.type, a.desc].filter(Boolean).join(" · ")) +
      (a.date ? " — " + esc(a.date) : "") +
      (a.remarks ? "<br>" + esc(a.remarks) : "") +
      "</small></div>"
    );
  }

  /* ── HOUSEHOLDS ──────────────────────────────────────────────────────── */
  function showHouseholds(force) {
    var s = LS.households;
    view.innerHTML =
      toolsBar("households", "Search a member's name") +
      locLink() +
      '<div id="lc"></div><div id="lm"></div>';
    wireTools("households", load);
    if (CAN_EDIT) {
      $("fab").hidden = false;
      $("fab").onclick = function () {
        personForm({ mode: "head" });
      };
    }
    // saved list is used for 2 minutes when you come back to this tab; after that it reloads
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) {
      paint();
      restoreScroll("households");
      return Promise.resolve();
    }
    return load(true);

    function load(reset) {
      if (reset) {
        s.offset = 0;
        s.rows = [];
        $("lc").innerHTML = loading();
        $("lm").innerHTML = "";
        chipsFor("households");
        $("fbtn").classList.toggle("on", !!(s.town || s.brgy));
      }
      return get("households", {
        q: s.q,
        town: s.town,
        brgy: s.brgy,
        offset: s.offset,
      })
        .then(function (d) {
          s.rows = s.rows.concat(d.rows);
          s.more = d.more;
          s.total = d.total;
          s.offset += d.rows.length;
          s.loaded = true;
          s.at = Date.now();
          paint();
        })
        .catch(function (e) {
          $("lc").innerHTML = failBox(e);
          $("lc").querySelector("[data-retry]").onclick = function () {
            load(true);
          };
        });
    }
    function paint() {
      $("lc").innerHTML = s.rows.length
        ? '<div class="count">' +
          num(s.total) +
          " household" +
          (s.total === 1 ? "" : "s") +
          '</div><div class="list grid">' +
          s.rows
            .map(function (h) {
              return (
                '<a class="li" href="#household/' +
                h.id +
                '"><span class="ph">' +
                photo(h.photos, h.alt) +
                '</span><span class="tx"><div class="n">' +
                esc(h.head) +
                vIcon(h.vote) +
                "</div>" +
                '<div class="d">' +
                esc(h.addr || "—") +
                '</div></span><span class="m"><b>' +
                h.members +
                "</b>member" +
                (h.members === 1 ? "" : "s") +
                (h.assisted
                  ? '<span class="tag green"><i class="bi bi-gift-fill"></i>' +
                    h.assisted +
                    "</span>"
                  : "") +
                "</span></a>"
              );
            })
            .join("") +
          "</div>"
        : emptyBox("houses", "No households found.");
      $("lm").innerHTML = s.more
        ? '<button type="button" class="more" id="lmore">Load more</button>'
        : "";
      infinite("lmore", function () {
        $("lmore").disabled = true;
        $("lmore").textContent = "Loading…";
        load(false);
      });
    }
  }
  function showHousehold(id) {
    setTop("Household", "", true);
    view.innerHTML = loading();
    window.scrollTo(0, 0);
    return get("household", { id: id })
      .then(function (d) {
        var h = d.household;
        setTop("Household no. " + h.id, h.head || "No household head", true);
        view.innerHTML =
          '<div class="who"><span class="ph" style="display:flex;align-items:center;justify-content:center;font-size:2.4rem;color:var(--blue);">' +
          (h.loc && h.loc.photo
            ? '<img src="' +
              housePic(h.id, h.loc.photo) +
              '" alt="Photo of the house">'
            : '<i class="bi bi-houses"></i>') +
          "</span>" +
          '<div style="min-width:0;"><h2>' +
          esc(h.head || "No household head yet") +
          '</h2><div class="sub">' +
          esc(h.address || "—") +
          "</div>" +
          '<div class="tags"><span class="tag blue">' +
          d.members.length +
          " member" +
          (d.members.length === 1 ? "" : "s") +
          "</span>" +
          (h.given
            ? '<span class="tag green"><i class="bi bi-gift-fill"></i>' +
              h.given +
              " · " +
              peso(h.total) +
              "</span>"
            : "") +
          "</div></div></div>" +
          (CAN_EDIT
            ? '<div class="btns"><button type="button" class="btn" id="bAddM"><i class="bi bi-person-plus"></i>Add member</button><a class="btn alt" href="#locate/' +
              h.id +
              '"><i class="bi bi-geo-alt' +
              (h.loc && h.loc.on ? "-fill" : "") +
              '"></i>' +
              (h.loc && h.loc.on ? "House location" : "Add house location") +
              "</a></div>"
            : "") +
          '<div class="sec">Members</div>' +
          (d.members.length
            ? '<div class="list grid">' +
              d.members
                .map(function (m) {
                  return (
                    '<a class="li' +
                    (m.head ? " head" : "") +
                    '" href="#person/' +
                    m.id +
                    '"><span class="ph">' +
                    photo(m.photos, m.alt) +
                    "</span>" +
                    '<span class="tx"><div class="n">' +
                    esc(m.name) +
                    vIcon(m.vote) +
                    '</div><div class="d">' +
                    esc(m.rel || "") +
                    (m.age ? " · " + esc(m.age) + " yrs" : "") +
                    "</div></span>" +
                    '<span class="m">' +
                    (m.aid
                      ? '<span class="tag green"><i class="bi bi-gift-fill"></i>' +
                        m.aid +
                        "</span>"
                      : "") +
                    '</span><i class="bi bi-chevron-right go"></i></a>'
                  );
                })
                .join("") +
              "</div>"
            : emptyBox("person", "No members in this household."));
        if ($("bAddM"))
          $("bAddM").onclick = function () {
            personForm({ mode: "member", hh: h.id, hhHasHead: h.hasHead });
          };
      })
      .catch(function (e) {
        view.innerHTML = failBox(e);
        var r = view.querySelector("[data-retry]");
        if (r)
          r.onclick = function () {
            showHousehold(id);
          };
      });
  }

  /* ── ASSISTANCE ──────────────────────────────────────────────────────── */
  function showAssistance(force) {
    var s = LS.assistance;
    view.innerHTML =
      toolsBar("assistance", "Search a name") +
      '<div id="sum"></div><div id="lc"></div><div id="lm"></div>';
    wireTools("assistance", load);
    // saved list is used for 2 minutes when you come back to this tab; after that it reloads
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) {
      paint();
      restoreScroll("assistance");
      return Promise.resolve();
    }
    return load(true);

    function load(reset) {
      if (reset) {
        s.offset = 0;
        s.rows = [];
        $("lc").innerHTML = loading();
        $("lm").innerHTML = "";
        chipsFor("assistance");
        $("fbtn").classList.toggle(
          "on",
          !!(s.program || s.from || s.to || s.town),
        );
      }
      return get("assistance", {
        q: s.q,
        program: s.program,
        from: s.from,
        to: s.to,
        town: s.town,
        offset: s.offset,
      })
        .then(function (d) {
          s.rows = s.rows.concat(d.rows);
          s.more = d.more;
          s.offset += d.rows.length;
          s.loaded = true;
          s.at = Date.now();
          s.sum = d;
          paint();
        })
        .catch(function (e) {
          $("lc").innerHTML = failBox(e);
          $("lc").querySelector("[data-retry]").onclick = function () {
            load(true);
          };
        });
    }
    function paint() {
      var d = s.sum || { count: 0, people: 0, sum: 0 };
      $("sum").innerHTML =
        '<div class="sum"><div><small>Records</small><b>' +
        num(d.count) +
        "</b></div><div><small>People</small><b>" +
        num(d.people) +
        '</b></div><div><small>Total</small><b class="peso">' +
        peso(d.sum) +
        "</b></div></div>";
      $("lc").innerHTML = s.rows.length
        ? '<div class="list grid" style="margin-top:12px;">' +
          s.rows
            .map(function (r) {
              return (
                '<a class="li" href="#person/' +
                r.pid +
                '"><span class="ph">' +
                photo(r.photos, r.alt) +
                '</span><span class="tx"><div class="n">' +
                esc(r.name) +
                vIcon(r.vote) +
                "</div>" +
                '<div class="d">' +
                esc(r.program) +
                (r.type ? " · " + esc(r.type) : "") +
                '</div><div class="d">' +
                esc(r.addr) +
                "</div></span>" +
                '<span class="m"><b class="peso">' +
                (r.amount ? peso(r.amount) : "") +
                "</b>" +
                esc(r.date) +
                "</span></a>"
              );
            })
            .join("") +
          "</div>"
        : emptyBox("gift", "No assistance records found.");
      $("lm").innerHTML = s.more
        ? '<button type="button" class="more" id="lmore">Load more</button>'
        : "";
      infinite("lmore", function () {
        $("lmore").disabled = true;
        $("lmore").textContent = "Loading…";
        load(false);
      });
    }
  }

  /* ── FORMS ───────────────────────────────────────────────────────────── */
  // Phone photos are big: shrink to max 1280 px JPG before upload (falls back to the original file)
  function shrinkPhoto(file) {
    return new Promise(function (resolve) {
      var url = URL.createObjectURL(file),
        img = new Image();
      img.onload = function () {
        var k = Math.min(
          1,
          1280 / Math.max(img.naturalWidth, img.naturalHeight),
        );
        var c = document.createElement("canvas");
        c.width = Math.max(1, Math.round(img.naturalWidth * k));
        c.height = Math.max(1, Math.round(img.naturalHeight * k));
        var g = c.getContext("2d");
        g.fillStyle = "#fff";
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        if (c.toBlob)
          c.toBlob(
            function (b) {
              resolve(b || file);
            },
            "image/jpeg",
            0.85,
          );
        else resolve(file);
      };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        resolve(file);
      };
      img.src = url;
    });
  }
  function submitBtn(label, icon) {
    return (
      '<button type="button" class="btn ghost" data-close>Cancel</button><button type="button" class="btn" id="fSave"><i class="bi bi-' +
      icon +
      '"></i>' +
      label +
      "</button>"
    );
  }
  function busy(on, label, icon) {
    var b = $("fSave");
    if (!b) return;
    b.disabled = on;
    b.innerHTML = on
      ? '<span class="spin"></span>'
      : '<i class="bi bi-' + icon + '"></i>' + label;
  }
  function formErr(msg) {
    var e = $("fErr");
    e.hidden = !msg;
    e.querySelector("span").innerHTML = msg || "";
    if (msg) $("shBody").scrollTop = 0;
  }
  function post(url, data) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) {
      fd.append(k, data[k] == null ? "" : data[k]);
    });
    return fetch(url, {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { "X-Requested-With": "XMLHttpRequest" },
    })
      .then(function (r) {
        return r.text();
      })
      .then(function (t) {
        var i = t.indexOf("{");
        try {
          return JSON.parse(i >= 0 ? t.slice(i) : t);
        } catch (e) {
          throw new Error(
            "The server sent an unexpected reply. Please try again.",
          );
        }
      });
  }

  /* Add / edit a resident  →  /backend/residents/add.php
   Same rules as the website form (add.php):
   - Household Head: needs town + barangay; editing a head's address updates the whole household
   - Any other relationship: pick the Household Head (search); the address comes from that household
   - a household can have only one Household Head and one Spouse
   - Gender follows the relationship (Son → Male, Daughter → Female, Spouse → opposite of the head)
   - Spouse changed to Household Head → asks first, a new household is made for them
   - editing with nothing changed → "No changes" */
  var MALE_RELS = [
    "SON",
    "FATHER",
    "FATHERINLAW",
    "SONINLAW",
    "BROTHER",
    "GRANDFATHER",
    "NEPHEW",
    "UNCLE",
    "GRANDSON",
  ];
  var FEMALE_RELS = [
    "DAUGHTER",
    "MOTHER",
    "MOTHERINLAW",
    "DAUGHTERINLAW",
    "SISTER",
    "GRANDMOTHER",
    "NIECE",
    "AUNT",
    "GRANDDAUGHTER",
  ];
  function relKey(v) {
    return String(v || "")
      .toUpperCase()
      .replace(/[^A-Z]/g, "");
  }
  function isHeadRel(v) {
    return relKey(v) === "HOUSEHOLDHEAD";
  }

  // Household facts used by the form: head, address, which relationships are taken
  function hhFacts(hhId, skipId) {
    if (!hhId) return Promise.resolve(null);
    return get("household", { id: hhId }).then(function (d) {
      var others = d.members.filter(function (m) {
        return m.id !== skipId;
      });
      var head =
        others.filter(function (m) {
          return m.head;
        })[0] || null;
      return {
        id: d.household.id,
        address: d.household.address,
        town: d.household.town,
        brgy: d.household.brgy,
        province: d.household.province,
        head: head,
        headSex: head ? head.sex || "" : "",
        hasHead: !!head,
        hasSpouse: others.some(function (m) {
          return relKey(m.rel) === "SPOUSE";
        }),
      };
    });
  }

  /* Household Head picker (full screen inside the form) */
  var pickOpen = false,
    ignorePop = false;
  function headPicker(onPick) {
    var box = document.createElement("div");
    box.className = "pick";
    box.innerHTML =
      '<div class="sh-h"><div class="t"><i class="bi bi-people-fill"></i>Select household head</div><button type="button" class="sh-x" data-pick-x aria-label="Close">&times;</button></div>' +
      '<div class="pick-s"><div class="search"><div class="box"><i class="bi bi-search"></i><input type="search" id="pq" placeholder="Type a name to search household heads" enterkeyhint="search" autocomplete="off">' +
      '<button type="button" class="x" id="pqx" hidden aria-label="Clear"><i class="bi bi-x-circle-fill"></i></button></div></div></div>' +
      '<div class="pick-l" id="pl">' +
      emptyBox("search", "Type a name above to search household heads.") +
      "</div>";
    $("sheet").appendChild(box);
    pickOpen = true;
    history.pushState({ pick: 1 }, "");
    var t = null,
      seq = 0;
    function close(fromPop) {
      if (!pickOpen) return;
      pickOpen = false;
      box.remove();
      if (!fromPop) {
        ignorePop = true;
        history.back();
      }
    }
    box._close = close;
    box.querySelector("[data-pick-x]").onclick = function () {
      close();
    };
    $("pqx").onclick = function () {
      $("pq").value = "";
      this.hidden = true;
      ++seq;
      clearTimeout(t);
      $("pl").innerHTML = emptyBox(
        "search",
        "Type a name above to search household heads.",
      );
      $("pq").focus();
    };
    $("pq").addEventListener("keydown", function (e) {
      if (e.key === "Enter") this.blur();
    });
    $("pq").addEventListener("input", function () {
      $("pqx").hidden = !this.value;
      var q = this.value.trim();
      clearTimeout(t);
      if (!q) {
        $("pl").innerHTML = emptyBox(
          "search",
          "Type a name above to search household heads.",
        );
        return;
      }
      t = setTimeout(function () {
        var my = ++seq;
        $("pl").innerHTML = loading();
        get("heads", { q: q })
          .then(function (d) {
            if (my !== seq) return;
            $("pl").innerHTML = d.rows.length
              ? '<div class="list">' +
                d.rows
                  .map(function (h, i) {
                    return (
                      '<button type="button" class="li" data-i="' +
                      i +
                      '"><span class="ph">' +
                      photo(h.photos, h.alt) +
                      '</span><span class="tx"><div class="n">' +
                      esc(h.name) +
                      vIcon(h.vote) +
                      "</div>" +
                      '<div class="d">' +
                      esc(h.addr || "—") +
                      (h.age ? " · " + esc(h.age) + " yrs" : "") +
                      '</div><div class="d">' +
                      h.members +
                      " member" +
                      (h.members === 1 ? "" : "s") +
                      '</div></span><i class="bi bi-chevron-right go"></i></button>'
                    );
                  })
                  .join("") +
                "</div>"
              : emptyBox("person-x", "No household heads found.");
            $("pl")
              .querySelectorAll("[data-i]")
              .forEach(function (b) {
                b.onclick = function () {
                  var h = d.rows[+b.dataset.i];
                  close();
                  onPick(h);
                };
              });
          })
          .catch(function (e) {
            if (my === seq) $("pl").innerHTML = failBox(e);
          });
      }, 250);
    });
    return box;
  }

  // Add: ask first, camera or manual
  function addMenu(o) {
    var title =
      { head: "New household", member: "Add member" }[o.mode] || "Add resident";
    function item(how, icon, name, note) {
      return (
        '<button type="button" data-how="' +
        how +
        '"><i class="bi bi-' +
        icon +
        '"></i><span><b>' +
        name +
        "</b><small>" +
        note +
        '</small></span><i class="bi bi-chevron-right"></i></button>'
      );
    }
    openSheet(
      '<i class="bi bi-person-plus"></i>' + title,
      '<div class="addm">' +
        item("camera", "camera", "Camera", "Scan the front and back of an ID") +
        item("manual", "pencil-square", "Manual", "Type the details yourself") +
        "</div>",
    );
    var all = document.querySelectorAll("#shBody [data-how]");
    all.forEach(function (b) {
      b.onclick = function () {
        all.forEach(function (x) {
          x.disabled = true;
        });
        personForm(Object.assign({}, o, { how: b.getAttribute("data-how") }));
      };
    });
  }
  function personForm(o) {
    if (o.mode !== "edit" && !o.how) {
      addMenu(o);
      return;
    }
    var mode = o.mode; // 'new' | 'head' | 'member' | 'edit'
    var r = (o.person && o.person.raw) || {};
    var hhId =
      mode === "member" ? o.hh : mode === "edit" ? +r.household_id || 0 : 0;
    Promise.all([loadMeta(), hhFacts(hhId, mode === "edit" ? o.person.id : 0)])
      .then(function (res) {
        var hh = res[1]; // household facts (null for a new household / new person)
        var L = META.lists || {};
        var origRel = r.relationship || "";
        var title = {
          new: "Add resident",
          head: "New household",
          member: "Add member",
          edit: "Edit resident",
        }[mode];
        var defRel =
          mode === "head"
            ? "Household Head"
            : mode === "member"
              ? hh && !hh.hasHead
                ? "Household Head"
                : hh && hh.hasSpouse
                  ? ""
                  : "Spouse"
              : mode === "new"
                ? "Household Head"
                : origRel;
        function relOptions(cur) {
          return (L.relationship || []).filter(function (v) {
            if (isHeadRel(v) && hh && hh.hasHead && mode !== "edit")
              return false; // only one head
            if (
              relKey(v) === "SPOUSE" &&
              hh &&
              hh.hasSpouse &&
              relKey(origRel) !== "SPOUSE"
            )
              return false; // only one spouse
            return true;
          });
        }
        var town = r.city_municipality || "",
          brgy = r.barangay || "";

        var b =
          '<div class="ferr" id="fErr" hidden><i class="bi bi-exclamation-circle-fill"></i><span></span></div>' +
          '<div class="fwarn" id="fPromote" hidden><i class="bi bi-exclamation-triangle-fill"></i><span>Changing to <b>Household Head</b> will <b>create a new household</b> for this person. The original household and its other members stay unchanged.</span></div>' +
          // Camera only: scan the ID again (not shown for Manual or Edit)
          (o.how !== "camera"
            ? ""
            : '<div class="idbox"><button type="button" class="pickbtn" id="fScanId"><i class="bi bi-person-vcard"></i>Scan ID to fill the form</button>' +
              "<small>The ID photos are sent to the AI to be read. Ask the resident first. Only the face is kept, as the resident's photo. The ID photos and ID number are not saved on this site.</small></div>" +
              '<div id="idRes"></div>') +
          '<div class="fsec">Photo</div>' +
          '<div class="fphoto-h"><small>Face camera adds a white background · or choose a JPG, PNG or WEBP (max 10 MB)</small>' +
          '<button type="button" class="ph-undo" id="fPhX" hidden></button></div>' +
          '<div class="fphoto"><span class="ph" id="fPh"></span><div class="fpb">' +
          '<button type="button" class="btn" id="fFace"><i class="bi bi-person-bounding-box"></i>Face camera</button>' +
          '<label class="btn alt"><i class="bi bi-image"></i><span id="fPhL">Choose photo</span><input type="file" id="f_photo" accept="image/*" hidden></label>' +
          "</div></div>" +
          '<div class="fsec">Personal info</div>' +
          '<div class="fg"><label>Last name <span class="req">*</span></label><input id="f_last_name" value="' +
          esc(r.last_name) +
          '" autocapitalize="characters" autocomplete="off" enterkeyhint="next"></div>' +
          '<div class="fg"><label>First name <span class="req">*</span></label><input id="f_first_name" value="' +
          esc(r.first_name) +
          '" autocapitalize="characters" autocomplete="off" enterkeyhint="next"></div>' +
          '<div class="fg2"><div class="fg"><label>Middle name</label><input id="f_middle_name" value="' +
          esc(r.middle_name) +
          '" autocapitalize="characters" autocomplete="off"></div>' +
          '<div class="fg"><label>Ext.</label><select id="f_name_ext">' +
          opts(["JR.", "SR.", "II", "III", "IV", "V"], r.name_ext) +
          "</select></div></div>" +
          '<div class="fg"><label>Cellphone no.</label><input type="tel" id="f_cellphone_no" inputmode="tel" value="' +
          esc(r.cellphone_no) +
          '" maxlength="20" placeholder="09XX XXX XXXX" autocomplete="off"></div>' +
          '<div class="fg2"><div class="fg"><label>Gender <span class="req">*</span></label><select id="f_sex">' +
          opts(["MALE", "FEMALE"], r.sex || "MALE", false) +
          "</select></div>" +
          '<div class="fg"><label>Marital status</label><select id="f_civil_status">' +
          opts(L.civil_status, r.civil_status || "SINGLE", false) +
          "</select></div></div>" +
          '<div class="fg2"><div class="fg"><label>Birthday</label><input type="date" id="f_birthday" value="' +
          esc(r.birthday) +
          '" max="' +
          today() +
          '"></div>' +
          '<div class="fg"><label>Age</label><input type="number" id="f_age" inputmode="numeric" min="0" max="150" value="' +
          esc(r.age && r.age !== "0" ? r.age : "") +
          '"></div></div>' +
          '<div class="fg"><label>Occupation</label><input id="f_occupation" list="dlOcc" value="' +
          esc(r.occupation) +
          '" autocapitalize="characters" autocomplete="off"></div>' +
          '<div class="fg"><label>Living status</label><select id="f_status">' +
          opts(["ALIVE", "DECEASED"], r.status || "ALIVE", false) +
          "</select></div>" +
          '<div class="fg"><label>Remarks</label><textarea id="f_remarks" rows="3">' +
          esc(r.remarks) +
          "</textarea></div>" +
          '<div class="fsec">Location &amp; household</div>' +
          '<div class="fg"><label>Relationship <span class="req">*</span></label>' +
          (mode === "head"
            ? '<input id="f_relationship" value="Household Head" readonly>'
            : '<select id="f_relationship">' +
              opts(relOptions(), defRel) +
              "</select>") +
          "</div>" +
          // Household Head picker / picked head
          '<div class="fg" id="headBox" hidden><label>Household head <span class="req">*</span></label>' +
          '<button type="button" class="pickbtn" id="pickBtn"><i class="bi bi-people-fill"></i>Browse &amp; select household head</button>' +
          '<div class="headcard" id="headCard" hidden><span class="ph" id="hcPh"></span><span class="tx"><b id="hcName"></b><small id="hcAddr"></small></span>' +
          '<button type="button" class="btn alt" id="hcChange"' +
          (mode === "member" ? " hidden" : "") +
          '><i class="bi bi-arrow-repeat"></i>Change</button></div></div>' +
          // Address
          '<div class="fnote" id="addrLocked" hidden><i class="bi bi-lock-fill"></i><span>The address comes from the household head.</span></div>' +
          '<div class="fg"><label>Province <span class="req" data-areq>*</span></label><input id="f_province" value="' +
          esc(r.province || "EASTERN SAMAR") +
          '" autocapitalize="characters"></div>' +
          '<div class="fg2"><div class="fg"><label>City / municipality <span class="req" data-areq>*</span></label><select id="f_city_municipality">' +
          opts(towns(), town) +
          "</select></div>" +
          '<div class="fg"><label>Barangay <span class="req" data-areq>*</span></label><select id="f_barangay">' +
          opts(brgys(town), brgy) +
          "</select></div></div>" +
          '<div class="fg"><label>Street</label><input id="f_purok" value="' +
          esc(r.purok) +
          '" placeholder="e.g. PUROK 3" autocapitalize="characters" autocomplete="off"></div>' +
          '<div class="fsec">Additional info</div>' +
          '<div class="fg"><label>Course / strand</label><input id="f_course" list="dlCourse" value="' +
          esc(r.course) +
          '" autocapitalize="characters" autocomplete="off"></div>' +
          '<div class="fg"><label>Educational attainment</label><select id="f_educational_attainment">' +
          opts(L.educational_attainment, r.educational_attainment) +
          "</select></div>" +
          '<div class="fg"><label>Religion</label><select id="f_religion">' +
          opts(META.religions, r.religion) +
          "</select></div>" +
          (mode === "edit" && isHeadRel(origRel)
            ? '<div class="fnote"><i class="bi bi-arrow-repeat"></i><span>Changing the address also updates all members of this household.</span></div>'
            : "") +
          '<datalist id="dlCourse">' +
          (L.course || [])
            .map(function (v) {
              return '<option value="' + esc(v) + '">';
            })
            .join("") +
          "</datalist>" +
          '<datalist id="dlOcc">' +
          (L.occupation || [])
            .map(function (v) {
              return '<option value="' + esc(v) + '">';
            })
            .join("") +
          "</datalist>";

        var label = mode === "edit" ? "Update record" : "Save record",
          icon = "save";
        openSheet(
          '<i class="bi bi-' +
            (mode === "edit" ? "pencil" : "person-plus") +
            '"></i>' +
            title,
          b,
          submitBtn(label, icon),
          true,
        );

        /* Photo: chosen here, uploaded after the record is saved (→ /assets/res-img/) */
        var curPhoto = r.profile_image || ""; // photo already uploaded for this resident
        var photoFile = null,
          photoRemove = false,
          photoUrl = "";
        var altPic =
          "/assets/icon/" +
          ((r.sex || "").toUpperCase() === "FEMALE" ? "female" : "male") +
          ".png";
        function paintPhoto() {
          var src = photoUrl || (!photoRemove && curPhoto) || "";
          $("fPh").innerHTML =
            '<img src="' +
            esc(src || altPic) +
            '" alt="" onerror="this.onerror=null;this.src=\'' +
            altPic +
            "'\">";
          $("fPhX").hidden = !(photoFile || (curPhoto && !photoRemove));
          var back = photoFile && curPhoto; // an earlier photo to go back to
          $("fPhX").classList.toggle("danger", !back);
          $("fPhX").innerHTML = back
            ? '<i class="bi bi-arrow-counterclockwise"></i>Keep old photo'
            : '<i class="bi bi-trash3"></i>Remove photo';
          $("fPhL").textContent = src ? "Choose other photo" : "Choose photo";
        }
        $("f_photo").addEventListener("change", function () {
          var f = this.files && this.files[0];
          this.value = "";
          if (!f) return;
          if (!/^image\//.test(f.type)) {
            toast("Please choose a photo.", true);
            return;
          }
          if (f.size > 10 * 1024 * 1024) {
            toast("The photo is too large (max 10 MB).", true);
            return;
          }
          shrinkPhoto(f).then(function (blob) {
            if (photoUrl) URL.revokeObjectURL(photoUrl);
            photoFile = blob;
            photoRemove = false;
            photoUrl = URL.createObjectURL(blob);
            paintPhoto();
          });
        });
        $("fPhX").addEventListener("click", function () {
          if (photoFile) {
            photoFile = null;
            if (photoUrl) URL.revokeObjectURL(photoUrl);
            photoUrl = "";
          } else photoRemove = true;
          paintPhoto();
        });
        // Face camera → white background, touch-up, then back here as the new photo
        $("fFace").addEventListener("click", function () {
          openFace(function (blob) {
            if (photoUrl) URL.revokeObjectURL(photoUrl);
            photoFile = blob;
            photoRemove = false;
            photoUrl = URL.createObjectURL(blob);
            paintPhoto();
          });
        });
        paintPhoto();
        function photoChanged() {
          return !!photoFile || (photoRemove && !!curPhoto);
        }
        function sendPhoto(pid) {
          if (!pid || !photoChanged()) return Promise.resolve("");
          var fd = new FormData();
          fd.append("id", pid);
          if (photoFile) fd.append("image", photoFile, "photo.jpg");
          else fd.append("remove", "1");
          return fetch(API + "photo", {
            method: "POST",
            body: fd,
            credentials: "same-origin",
            headers: { "X-Requested-With": "XMLHttpRequest" },
          })
            .then(function (x) {
              return x.json().catch(function () {
                return {
                  ok: false,
                  msg: "The server sent an unexpected reply.",
                };
              });
            })
            .then(function (d) {
              if (!d.ok) throw new Error(d.msg || "Could not save the photo.");
              return d.msg || "";
            });
        }

        var relEl = $("f_relationship");
        var picked = null; // { household_id, name, addr, sex, province, town, brgy, photos, alt }
        if (hh && hh.head && !isHeadRel(origRel))
          picked = {
            household_id: hh.id,
            name: hh.head.name,
            addr: hh.address,
            sex: hh.headSex,
            province: hh.province,
            town: hh.town,
            brgy: hh.brgy,
            photos: hh.head.photos,
            alt: hh.head.alt,
          };
        else if (hh && !isHeadRel(origRel))
          picked = {
            household_id: hh.id,
            name: "Household no. " + hh.id,
            addr: hh.address,
            sex: "",
            province: hh.province,
            town: hh.town,
            brgy: hh.brgy,
            photos: [],
            alt: "/assets/icon/male.png",
          };

        function setAddr(p, t, br, lock) {
          $("f_province").value = p || "EASTERN SAMAR";
          $("f_city_municipality").innerHTML = opts(towns(), t);
          $("f_barangay").innerHTML = opts(brgys(t), br);
          ["f_province", "f_city_municipality", "f_barangay"].forEach(
            function (id) {
              $(id).disabled = lock;
            },
          );
          $("addrLocked").hidden = !lock;
          document.querySelectorAll("[data-areq]").forEach(function (s) {
            s.hidden = lock;
          });
        }
        function showPicked() {
          $("pickBtn").hidden = !!picked;
          $("headCard").hidden = !picked;
          if (picked) {
            $("hcPh").innerHTML = photo(picked.photos, picked.alt);
            $("hcName").textContent = picked.name;
            $("hcAddr").textContent = picked.addr || "";
          }
        }
        // Show the right parts for the chosen relationship
        var firstRun = true;
        function applyRel() {
          var rel = relEl.value,
            head = isHeadRel(rel);
          var promoting =
            mode === "edit" && relKey(origRel) === "SPOUSE" && head;
          $("fPromote").hidden = !promoting;
          var sv = $("fSave");
          if (sv && sv.dataset.sure && !promoting) {
            delete sv.dataset.sure;
            sv.classList.remove("green");
            sv.innerHTML = '<i class="bi bi-' + icon + '"></i>' + label;
          }
          $("headBox").hidden = head || mode === "head";
          if (head || mode === "head") {
            // own address (a new household, or this head's household)
            if (!firstRun || promoting)
              setAddr(
                $("f_province").value,
                $("f_city_municipality").value || r.city_municipality,
                $("f_barangay").value || r.barangay,
                false,
              );
            else setAddr(r.province, r.city_municipality, r.barangay, false);
          } else if (picked) {
            setAddr(picked.province, picked.town, picked.brgy, true);
          } else {
            setAddr("EASTERN SAMAR", "", "", true);
          }
          showPicked();
          firstRun = false;
        }
        // Gender from relationship (new records, or when the relationship is changed)
        function applyGender() {
          var k = relKey(relEl.value),
            sex = "";
          if (k === "SPOUSE") {
            var hs = ((picked && picked.sex) || "").toUpperCase();
            sex = hs === "MALE" ? "FEMALE" : hs === "FEMALE" ? "MALE" : "";
          } else if (MALE_RELS.indexOf(k) !== -1) sex = "MALE";
          else if (FEMALE_RELS.indexOf(k) !== -1) sex = "FEMALE";
          if (sex) $("f_sex").value = sex;
        }
        if (relEl.tagName === "SELECT")
          relEl.addEventListener("change", function () {
            applyRel();
            applyGender();
          });
        $("f_city_municipality").addEventListener("change", function () {
          $("f_barangay").innerHTML = opts(brgys(this.value), "");
        });
        $("f_birthday").addEventListener("change", function () {
          if (!this.value) return;
          var bd = new Date(this.value + "T00:00:00"),
            n = new Date(),
            a = n.getFullYear() - bd.getFullYear();
          if (
            n.getMonth() < bd.getMonth() ||
            (n.getMonth() === bd.getMonth() && n.getDate() < bd.getDate())
          )
            a--;
          $("f_age").value = a >= 0 ? a : "";
        });
        function openPicker() {
          headPicker(function (h) {
            picked = h;
            // the picked head's household: hide relationships already taken
            hhFacts(h.household_id, mode === "edit" ? o.person.id : 0)
              .then(function (f) {
                hh = f;
                var cur = relEl.value;
                relEl.innerHTML = opts(
                  relOptions().filter(function (v) {
                    return !isHeadRel(v);
                  }),
                  isHeadRel(cur) ||
                    (relKey(cur) === "SPOUSE" && f && f.hasSpouse)
                    ? ""
                    : cur,
                );
                applyRel();
                applyGender();
              })
              .catch(function () {
                applyRel();
              });
          });
        }
        /* Scan ID → fill the form. Only what was found on the ID is changed; the encoder checks it, then saves. */
        var idFilled = {},
          idFace = null,
          idTurn = 0; // idFace: the photo that came from an ID
        // Face on the ID → the resident's photo. A photo the encoder took or chose is never replaced
        function useIdFace(face) {
          var my = ++idTurn,
            el = $("idFaceMsg");
          if (photoFile && photoFile === idFace) {
            photoFile = null;
            if (photoUrl) URL.revokeObjectURL(photoUrl);
            photoUrl = "";
            paintPhoto();
          }
          idFace = null;
          if (!face) {
            el.textContent = "Take the front of the ID to get the photo too.";
            return;
          }
          el.textContent = "Getting the photo from the ID…";
          face.then(function (blob) {
            if (my !== idTurn || !el.isConnected) return;
            if (!blob) {
              el.textContent =
                "No clear face found on the ID. Use Face camera or Choose photo.";
              return;
            }
            if (photoFile) {
              el.textContent = "Your own photo was kept.";
              return;
            }
            photoFile = idFace = blob;
            photoRemove = false;
            photoUrl = URL.createObjectURL(blob);
            paintPhoto();
            el.textContent = "Photo added from the ID.";
          });
        }
        function fillFromId(d) {
          var LBL = {
            last_name: "Last name",
            first_name: "First name",
            middle_name: "Middle name",
            name_ext: "Ext.",
            sex: "Gender",
            birthday: "Birthday",
            civil_status: "Marital status",
            street: "Street",
            city: "City / municipality",
            barangay: "Barangay",
            course: "Course / strand",
          };
          var check = (d.unclear || []).filter(function (k) {
              return LBL[k];
            }),
            got = 0;
          // Scanned again: drop what the last ID filled in (typed changes stay), so two people are never mixed
          Object.keys(idFilled).forEach(function (id) {
            var e = $(id);
            if (!e.disabled && e.value === idFilled[id]) {
              e.value = "";
              if (id === "f_birthday") $("f_age").value = "";
            }
          });
          idFilled = {};
          document.querySelectorAll("#shBody .got").forEach(function (e) {
            e.classList.remove("got", "chk");
          });
          function mark(id, k) {
            got++;
            $(id).classList.add("got");
            $(id).classList.toggle("chk", check.indexOf(k) !== -1);
          }
          function put(id, v, k) {
            var el = $(id);
            if (!v || el.disabled) return false;
            if (el.tagName === "SELECT") {
              var o1 = [].slice.call(el.options).filter(function (x) {
                return x.value.toUpperCase() === String(v).toUpperCase();
              })[0];
              if (!o1) return false;
              v = o1.value;
            }
            el.value = v;
            mark(id, k);
            return true;
          }
          // A new scan replaces the whole name, so nothing is left from the ID before it
          ["last_name", "first_name", "middle_name", "name_ext"].forEach(
            function (k) {
              $("f_" + k).value = "";
              put("f_" + k, d[k], k);
            },
          );
          put("f_sex", d.sex, "sex");
          put("f_civil_status", d.civil_status, "civil_status");
          put("f_course", d.course, "course");
          if (put("f_birthday", d.birthday, "birthday"))
            $("f_birthday").dispatchEvent(new Event("change"));
          // Address: only for a household head (other members take the address of the head)
          var addrNote = "";
          if (!$("f_city_municipality").disabled) {
            put("f_purok", d.street, "street");
            if (d.city) {
              var t = findPlace(towns(), d.city),
                br = t ? findPlace(brgys(t), d.barangay) : "";
              if (t) {
                setAddr($("f_province").value, t, br, false);
                mark("f_city_municipality", "city");
                if (br) mark("f_barangay", "barangay");
              }
              if (!t || (d.barangay && !br))
                addrNote =
                  "Address on the ID: " +
                  [d.barangay, d.city, d.province].filter(Boolean).join(", ") +
                  ". Please choose it from the list.";
            }
          }
          [
            "f_birthday",
            "f_purok",
            "f_city_municipality",
            "f_barangay",
            "f_course",
          ].forEach(function (id) {
            if ($(id).classList.contains("got")) idFilled[id] = $(id).value;
          });
          $("idRes").innerHTML =
            '<div class="idok"><i class="bi bi-check-circle-fill"></i><span><b>' +
            got +
            " detail" +
            (got === 1 ? "" : "s") +
            " filled from " +
            esc(d.id_type || "the ID") +
            ".</b> Check them before saving." +
            (check.length
              ? "<br>Hard to read: <b>" +
                check
                  .map(function (k) {
                    return LBL[k];
                  })
                  .join(", ") +
                "</b>"
              : "") +
            (addrNote ? "<br>" + esc(addrNote) : "") +
            '<br><span id="idFaceMsg"></span></span></div><div id="idDup"></div>';
          useIdFace(d.face);
          $("fScanId").innerHTML =
            '<i class="bi bi-person-vcard"></i>Scan again';
          formErr("");
          $("shBody").scrollTop = 0;
          // Already in the list?
          if (!d.last_name || !d.first_name) return;
          var box = $("idDup"),
            U = function (v) {
              return String(v || "").toUpperCase();
            };
          get("residents", { q: d.last_name + " " + d.first_name })
            .then(function (x) {
              var same = x.rows
                .filter(function (p) {
                  return (
                    U(p.name).indexOf(
                      U(d.last_name) + ", " + U(d.first_name),
                    ) === 0
                  );
                })
                .slice(0, 3);
              if (!same.length || !box.isConnected) return;
              box.innerHTML =
                '<div class="iddup"><b><i class="bi bi-exclamation-triangle-fill"></i> Maybe already in the list</b>' +
                same
                  .map(function (p) {
                    return (
                      '<button type="button" data-pid="' +
                      p.id +
                      '"><span><b>' +
                      esc(p.name) +
                      "</b><small>" +
                      esc(
                        [p.age ? p.age + " yrs" : "", p.addr]
                          .filter(Boolean)
                          .join(" · "),
                      ) +
                      '</small></span>Open<i class="bi bi-chevron-right"></i></button>'
                    );
                  })
                  .join("") +
                "</div>";
              box.querySelectorAll("[data-pid]").forEach(function (b1) {
                b1.onclick = function () {
                  done(b1.getAttribute("data-pid"));
                };
              });
            })
            .catch(function () {});
        }
        if ($("fScanId"))
          $("fScanId").onclick = function () {
            openIdScan(fillFromId);
          };
        if (o.scanned)
          setTimeout(function () {
            fillFromId(o.scanned);
          }, 0);
        // ID already scanned in the Scan tab
        else if (o.how === "camera") openIdScan(fillFromId);
        $("pickBtn").onclick = openPicker;
        $("hcChange").onclick = openPicker;
        applyRel();
        if (mode !== "edit") applyGender();

        // Snapshot for "nothing changed"
        var FIELDS = [
          "last_name",
          "first_name",
          "middle_name",
          "name_ext",
          "relationship",
          "sex",
          "civil_status",
          "birthday",
          "age",
          "cellphone_no",
          "religion",
          "status",
          "educational_attainment",
          "course",
          "occupation",
          "remarks",
          "province",
          "city_municipality",
          "barangay",
          "purok",
        ];
        function snap() {
          var s = {};
          FIELDS.forEach(function (k) {
            var el = $("f_" + k);
            s[k] = el ? String(el.value || "").trim() : "";
          });
          s.hh = picked ? String(picked.household_id) : "";
          return s;
        }
        var before = snap();

        function save(data) {
          var url =
            "/backend/residents/add.php" +
            (mode === "edit"
              ? "?edit=" + o.person.id
              : mode === "member"
                ? "?household_id=" + o.hh
                : "");
          busy(true);
          post(url, data)
            .then(function (res) {
              busy(false, label, icon);
              if (!res.ok) {
                formErr(
                  esc(res.msg || "Could not save. Please try again.").replace(
                    / \| /g,
                    "<br>",
                  ),
                );
                return;
              }
              var extra = [
                res.cascade ? "Address synced to all household members." : "",
                res.splitMsg,
                res.dupMsg,
              ]
                .filter(Boolean)
                .map(function (m) {
                  return m.replace(/<[^>]+>/g, "");
                })
                .join(" ");
              LS.residents.loaded = false;
              LS.households.loaded = false;
              absorbOwn(["residents", "households"]);
              var pid = res.personId || (o.person && o.person.id);
              busy(true);
              sendPhoto(pid)
                .then(
                  function () {
                    toast((res.msg || "Saved.") + (extra ? " " + extra : ""));
                  },
                  function (e) {
                    toast(
                      "Record saved, but the photo was not: " + e.message,
                      true,
                    );
                  },
                )
                .then(function () {
                  busy(false, label, icon);
                  done(pid);
                });
            })
            .catch(function (e) {
              busy(false, label, icon);
              formErr(esc(e.message));
            });
        }
        function done(pid) {
          closeSheet(false, function () {
            var target = "#person/" + pid;
            if (!pid || location.hash === target) route(true);
            else location.hash = target;
          });
        }
        // Only the photo changed (edit): upload it without saving the form again
        function savePhotoOnly() {
          busy(true);
          sendPhoto(o.person.id).then(
            function (m) {
              busy(false, label, icon);
              toast(m || "Photo saved.");
              LS.residents.loaded = false;
              LS.households.loaded = false;
              done(o.person.id);
            },
            function (e) {
              busy(false, label, icon);
              formErr(esc(e.message));
            },
          );
        }

        $("fSave").addEventListener("click", function () {
          formErr("");
          var now = snap();
          var rel = now.relationship,
            head = isHeadRel(rel) || mode === "head";
          var miss = [];
          if (!now.last_name) miss.push("Last name");
          if (!now.first_name) miss.push("First name");
          if (!now.sex) miss.push("Gender");
          if (!rel) miss.push("Relationship");
          if (head && !now.city_municipality) miss.push("City / municipality");
          if (head && !now.barangay) miss.push("Barangay");
          if (rel && !head && relKey(rel) !== "OTHER" && !picked)
            miss.push("Household head");
          if (miss.length) {
            formErr(
              "<b>Please complete the required field" +
                (miss.length > 1 ? "s" : "") +
                ":</b><br>" +
                miss.map(esc).join(", "),
            );
            return;
          }

          if (
            mode === "edit" &&
            JSON.stringify(now) === JSON.stringify(before)
          ) {
            if (photoChanged()) {
              savePhotoOnly();
              return;
            }
            toast("No changes — the record is already up to date.");
            return;
          }

          var data = {};
          FIELDS.forEach(function (k) {
            data[k] = now[k];
          });
          if (mode === "head") data.relationship = "Household Head";
          if (head) {
            data.household_id = mode === "edit" ? r.household_id || "" : "";
          } else {
            data.household_id = picked ? picked.household_id : "";
            // address comes from the household (the server fills it in)
            data.province = "";
            data.city_municipality = "";
            data.barangay = "";
          }
          // Spouse → Household Head: ask first (second tap confirms)
          if (
            mode === "edit" &&
            relKey(origRel) === "SPOUSE" &&
            isHeadRel(rel) &&
            !this.dataset.sure
          ) {
            this.dataset.sure = "1";
            this.classList.add("green");
            this.innerHTML =
              '<i class="bi bi-check2-circle"></i>Yes, promote &amp; create new household';
            $("fPromote").hidden = false;
            $("shBody").scrollTop = 0;
            return;
          }
          save(data);
        });
      })
      .catch(function (e) {
        toast(e.message, true);
      });
  }

  /* Give assistance  →  /backend/assistance/received.php?id=<person> */
  function aidForm(p) {
    loadMeta()
      .then(function () {
        var b =
          '<div class="ferr" id="fErr" hidden><i class="bi bi-exclamation-circle-fill"></i><span></span></div>' +
          '<div class="fnote"><i class="bi bi-person-fill"></i><span><b>' +
          esc(p.name) +
          "</b><br>" +
          esc(p.address || "") +
          "</span></div>" +
          '<div class="fg"><label>Program <span class="req">*</span></label><select id="a_program">' +
          opts(META.programs, "") +
          "</select></div>" +
          '<div class="fg"><label>Type <span class="req">*</span></label><select id="a_type">' +
          opts(META.types, "") +
          "</select></div>" +
          '<div class="fg"><label>Description</label><input id="a_desc" autocapitalize="sentences"></div>' +
          '<div class="fg2"><div class="fg"><label>Amount (₱) <span class="req">*</span></label><input type="number" id="a_amount" inputmode="decimal" min="0" step="0.01"></div>' +
          '<div class="fg"><label>Date received <span class="req">*</span></label><input type="date" id="a_date" value="' +
          today() +
          '" max="' +
          today() +
          '"></div></div>' +
          '<div class="fg"><label>Remarks</label><textarea id="a_remarks" rows="3"></textarea></div>';
        openSheet(
          '<i class="bi bi-gift"></i>Give assistance',
          b,
          submitBtn("Save", "check-lg"),
          true,
        );
        $("fSave").addEventListener("click", function () {
          formErr("");
          var d = {
            program_name: $("a_program").value,
            benefit_type: $("a_type").value,
            description: $("a_desc").value.trim(),
            amount: $("a_amount").value.trim(),
            date_received: $("a_date").value,
            remarks: $("a_remarks").value.trim(),
          };
          var miss = [];
          if (!d.program_name) miss.push("program");
          if (!d.benefit_type) miss.push("type");
          if (d.amount === "" || isNaN(+d.amount)) miss.push("amount");
          if (!d.date_received) miss.push("date received");
          if (miss.length) {
            formErr("Please fill in the " + miss.join(", ") + ".");
            return;
          }
          busy(true);
          post(
            "/backend/assistance/received.php?id=" + encodeURIComponent(p.id),
            d,
          )
            .then(function (res) {
              busy(false, "Save", "check-lg");
              if (!res.success) {
                formErr(esc(res.error || "Could not save. Please try again."));
                return;
              }
              toast("Assistance saved for " + p.name + ".");
              LS.assistance.loaded = false;
              absorbOwn(["assistance"]);
              closeSheet(false, function () {
                route(true);
              });
            })
            .catch(function (e) {
              busy(false, "Save", "check-lg");
              formErr(esc(e.message));
            });
        });
      })
      .catch(function (e) {
        toast(e.message, true);
      });
  }

  /* ══ FACE PHOTO (same as the MCL scanner): camera → background removed → touch-up → photo ══ */
  /* ── Face camera ── */
  var fcStream = null,
    fcFacing = "user",
    fcOnUse = null,
    fcOrig = null,
    fcBusy = false;
  function fcMsg(icon, text, spin) {
    var m = $("fcMsg");
    if (!text) {
      m.hidden = true;
      return;
    }
    m.innerHTML =
      (spin
        ? '<div class="spin"></div>'
        : '<i class="bi bi-' + icon + '"></i>') +
      "<div>" +
      text +
      "</div>";
    m.hidden = false;
  }
  function fcStop() {
    if (fcStream) {
      fcStream.getTracks().forEach(function (t) {
        t.stop();
      });
      fcStream = null;
    }
    $("fcVid").srcObject = null;
  }
  function fcStart() {
    fcStop();
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      fcMsg(
        "camera-video-off",
        "This phone or browser cannot open the camera here. Use <b>Choose photo</b> in Edit instead.",
      );
      $("fcShot").disabled = true;
      return Promise.resolve();
    }
    fcMsg("", "Starting the camera…", true);
    $("fcShot").disabled = true;
    return navigator.mediaDevices
      .getUserMedia({
        video: {
          facingMode: fcFacing,
          width: { ideal: 1280 },
          height: { ideal: 1280 },
        },
        audio: false,
      })
      .then(function (st) {
        if ($("fc").hidden) {
          st.getTracks().forEach(function (t) {
            t.stop();
          });
          return;
        }
        fcStream = st;
        var v = $("fcVid");
        v.srcObject = st;
        v.classList.toggle("mirror", fcFacing === "user");
        return v
          .play()
          .catch(function () {})
          .then(function () {
            fcMsg("");
            $("fcShot").disabled = false;
          });
      })
      .catch(function (err) {
        var t = String((err && err.name) || err || "");
        fcMsg(
          "camera-video-off",
          /NotAllowed|Permission/i.test(t)
            ? "Camera access is blocked. Allow the camera for this app in your phone settings."
            : "The camera could not start. Close other apps using the camera, then try again.",
        );
      });
  }
  function openFace(onUse) {
    fcOnUse = onUse;
    history.pushState({ fc: 1 }, ""); // phone back button closes the camera
    $("fc").hidden = false;
    fcLiveView();
    loadSegmenter().catch(function () {}); // start downloading the background remover now
  }
  function closeFace(fromPop) {
    fcStop();
    $("fc").hidden = true;
    endDraw();
    fcOrig = fcAuto = fcMask = null;
    fcUndo = [];
    fcRedo = [];
    fcOnUse = null;
    if (!fromPop) {
      ignorePop = true;
      history.back();
    }
  }
  function fcLiveView() {
    endDraw();
    $("fcCan").hidden = true;
    $("fcZoom").hidden = true;
    $("fcB").classList.remove("rev");
    $("fcVid").hidden = false;
    $("fcOval").hidden = false;
    $("fcLive").hidden = false;
    $("fcRev").hidden = true;
    fcStart();
  }
  $("fcX").addEventListener("click", function () {
    closeFace();
  });
  $("fcFlip").addEventListener("click", function () {
    if (!$("fcLive").hidden) {
      fcFacing = fcFacing === "user" ? "environment" : "user";
      fcStart();
    }
  });
  $("fcRetake").addEventListener("click", fcLiveView);

  /* ── Review & touch-up ──────────────────────────────────────────────────
   fcMask = what to keep (alpha). Shown picture = the original where the mask is, white elsewhere.
   Erase / Restore paint on the mask; every stroke, Auto and Original can be undone. */
  var fcMask = null,
    fcAuto = null,
    fcFg = null,
    fcTool = "erase",
    fcUndo = [],
    fcRedo = [],
    fcDraw = null;
  var FC_MAX_UNDO = 20;
  var can = $("fcCan");
  function newCanvas(w, h) {
    var c = document.createElement("canvas");
    c.width = w;
    c.height = h;
    return c;
  }
  function fullMask(w, h) {
    var m = newCanvas(w, h),
      x = m.getContext("2d");
    x.fillStyle = "#000";
    x.fillRect(0, 0, w, h);
    return m;
  }
  function compose() {
    if (!fcOrig || !fcMask) return;
    var W = fcOrig.width,
      H = fcOrig.height;
    if (can.width !== W || can.height !== H) {
      can.width = W;
      can.height = H;
    }
    if (!fcFg || fcFg.width !== W || fcFg.height !== H) fcFg = newCanvas(W, H);
    var fx = fcFg.getContext("2d");
    fx.globalCompositeOperation = "source-over";
    fx.clearRect(0, 0, W, H);
    fx.drawImage(fcOrig, 0, 0);
    fx.globalCompositeOperation = "destination-in";
    fx.drawImage(fcMask, 0, 0);
    fx.globalCompositeOperation = "source-over";
    var ox = can.getContext("2d");
    ox.fillStyle = "#fff";
    ox.fillRect(0, 0, W, H);
    ox.drawImage(fcFg, 0, 0);
  }
  function maskSnap() {
    return fcMask
      .getContext("2d")
      .getImageData(0, 0, fcMask.width, fcMask.height);
  }
  function undoBtns() {
    $("fcUndo").disabled = fcBusy || !fcUndo.length;
    $("fcRedo").disabled = fcBusy || !fcRedo.length;
  }
  function pushUndo() {
    fcUndo.push(maskSnap());
    if (fcUndo.length > FC_MAX_UNDO) fcUndo.shift();
    fcRedo = [];
    undoBtns();
  }
  function setMaskFrom(src) {
    var x = fcMask.getContext("2d");
    x.globalCompositeOperation = "copy";
    x.drawImage(src, 0, 0);
    x.globalCompositeOperation = "source-over";
    compose();
  }
  function fcToolsOff(off) {
    document
      .querySelectorAll("#fcRev button, #fcRev input, #fcZoom button")
      .forEach(function (b) {
        b.disabled = off;
      });
    if (!off) {
      $("fcAutoBtn").disabled = !fcAuto;
      undoBtns();
      zoomApply();
    }
  }
  function fcNote(text) {
    $("fcNote").textContent = text || "";
    $("fcNote").hidden = !text;
  }

  $("fcUndo").addEventListener("click", function () {
    if (!fcUndo.length) return;
    fcRedo.push(maskSnap());
    fcMask.getContext("2d").putImageData(fcUndo.pop(), 0, 0);
    compose();
    undoBtns();
  });
  $("fcRedo").addEventListener("click", function () {
    if (!fcRedo.length) return;
    fcUndo.push(maskSnap());
    fcMask.getContext("2d").putImageData(fcRedo.pop(), 0, 0);
    compose();
    undoBtns();
  });
  $("fcAutoBtn").addEventListener("click", function () {
    if (fcAuto) {
      pushUndo();
      setMaskFrom(fcAuto);
    }
  });
  $("fcOrigBtn").addEventListener("click", function () {
    if (fcOrig) {
      pushUndo();
      setMaskFrom(fullMask(fcOrig.width, fcOrig.height));
    }
  });
  document.querySelectorAll("#fcRev [data-tool]").forEach(function (b) {
    b.addEventListener("click", function () {
      fcTool = b.getAttribute("data-tool");
      $("fcB").setAttribute("data-tool", fcTool);
      document.querySelectorAll("#fcRev [data-tool]").forEach(function (x) {
        x.classList.toggle("on", x === b);
      });
    });
  });

  // Brush (finger or mouse); size is relative to the photo, so it feels the same on any phone
  function brushPx() {
    return (+$("fcSize").value * fcOrig.width) / 768 / fz;
  }
  function toCanvas(e) {
    var r = can.getBoundingClientRect();
    return {
      x: ((e.clientX - r.left) * can.width) / r.width,
      y: ((e.clientY - r.top) * can.height) / r.height,
    };
  }
  function ring(e) {
    var g = $("fcRing");
    if (!e) {
      g.style.display = "none";
      return;
    }
    var r = can.getBoundingClientRect(),
      b = $("fcB").getBoundingClientRect(),
      d = (brushPx() * r.width) / can.width;
    g.style.width = g.style.height = d + "px";
    g.style.left = e.clientX - b.left + "px";
    g.style.top = e.clientY - b.top + "px";
    g.style.display = "block";
  }
  function stroke(a, b) {
    var x = fcMask.getContext("2d");
    x.save();
    x.globalCompositeOperation =
      fcTool === "erase" ? "destination-out" : "source-over";
    x.strokeStyle = "#000";
    x.lineWidth = brushPx();
    x.lineCap = "round";
    x.lineJoin = "round";
    x.beginPath();
    x.moveTo(a.x, a.y);
    x.lineTo(b.x + 0.01, b.y);
    x.stroke();
    x.restore();
    compose();
  }
  /* ── Zoom & pan ──
   fz = zoom (1 = fit), ftx/fty = shift in screen px. Pinch with two fingers, mouse wheel,
   or the ± buttons; pan with two fingers or the Move tool. */
  var fz = 1,
    ftx = 0,
    fty = 0,
    FZ_MIN = 1,
    FZ_MAX = 6;
  var ptrs = {},
    pinch = null,
    pan = null,
    box = $("fcB");
  function zoomApply() {
    var bw = can.offsetWidth,
      bh = can.offsetHeight;
    var mx = fz > 1 ? Math.max(0, (bw * fz - box.clientWidth) / 2 + 40) : 0;
    var my = fz > 1 ? Math.max(0, (bh * fz - box.clientHeight) / 2 + 40) : 0;
    ftx = Math.max(-mx, Math.min(mx, ftx));
    fty = Math.max(-my, Math.min(my, fty));
    can.style.transform =
      "translate(" + ftx + "px," + fty + "px) scale(" + fz + ")";
    $("fcZoomV").textContent = Math.round(fz * 100) + "%";
    $("fcZoomOut").disabled = fz <= FZ_MIN + 0.001;
    $("fcZoomIn").disabled = fz >= FZ_MAX - 0.001;
  }
  function zoomReset() {
    fz = 1;
    ftx = 0;
    fty = 0;
    zoomApply();
  }
  // Point relative to the middle of the photo area (where the photo is centred)
  function fromMid(x, y) {
    var b = box.getBoundingClientRect();
    return { x: x - (b.left + b.width / 2), y: y - (b.top + b.height / 2) };
  }
  // Zoom keeping the point f (from fromMid) still
  function zoomAt(nz, f) {
    nz = Math.max(FZ_MIN, Math.min(FZ_MAX, nz));
    ftx = f.x - (nz * (f.x - ftx)) / fz;
    fty = f.y - (nz * (f.y - fty)) / fz;
    fz = nz;
    zoomApply();
  }
  $("fcZoomIn").addEventListener("click", function () {
    zoomAt(fz * 1.5, { x: 0, y: 0 });
  });
  $("fcZoomOut").addEventListener("click", function () {
    zoomAt(fz / 1.5, { x: 0, y: 0 });
  });
  $("fcZoomV").addEventListener("click", zoomReset);
  box.addEventListener(
    "wheel",
    function (e) {
      if (!reviewing()) return;
      e.preventDefault();
      zoomAt(fz * Math.exp(-e.deltaY * 0.0015), fromMid(e.clientX, e.clientY));
    },
    { passive: false },
  );
  window.addEventListener("resize", function () {
    if (reviewing()) zoomApply();
  });

  function reviewing() {
    return !!fcMask && !$("fcRev").hidden && !$("fc").hidden;
  }
  function two() {
    var ids = Object.keys(ptrs);
    return ids.length >= 2 ? [ptrs[ids[0]], ptrs[ids[1]]] : null;
  }
  function dist(a, b) {
    return Math.hypot(a.x - b.x, a.y - b.y) || 1;
  }
  // A second finger turns the stroke that just started into a pinch: take that stroke back
  function cancelStroke() {
    if (!fcDraw) return;
    if (fcUndo.length) {
      fcMask.getContext("2d").putImageData(fcUndo.pop(), 0, 0);
      compose();
      undoBtns();
    }
    fcDraw = null;
    ring(null);
  }

  box.addEventListener("pointerdown", function (e) {
    if (!reviewing() || fcBusy || e.target.closest(".fc-zoom")) return;
    e.preventDefault();
    try {
      box.setPointerCapture(e.pointerId);
    } catch (x) {}
    ptrs[e.pointerId] = { x: e.clientX, y: e.clientY };
    var t = two();
    if (t) {
      if (Object.keys(ptrs).length > 2) return;
      cancelStroke();
      pan = null;
      pinch = {
        d: dist(t[0], t[1]),
        z: fz,
        tx: ftx,
        ty: fty,
        m: fromMid((t[0].x + t[1].x) / 2, (t[0].y + t[1].y) / 2),
      };
      return;
    }
    if (fcTool === "move") {
      pan = { x: e.clientX, y: e.clientY, tx: ftx, ty: fty };
      return;
    }
    pushUndo();
    var p = toCanvas(e);
    fcDraw = { id: e.pointerId, last: p };
    stroke(p, p);
    ring(e);
  });
  box.addEventListener("pointermove", function (e) {
    if (!ptrs[e.pointerId]) return;
    e.preventDefault();
    ptrs[e.pointerId] = { x: e.clientX, y: e.clientY };
    if (pinch) {
      var t = two();
      if (!t) return;
      var m = fromMid((t[0].x + t[1].x) / 2, (t[0].y + t[1].y) / 2);
      var nz = Math.max(
        FZ_MIN,
        Math.min(FZ_MAX, (pinch.z * dist(t[0], t[1])) / pinch.d),
      );
      // the spot first under the fingers follows the fingers
      ftx = m.x - (nz * (pinch.m.x - pinch.tx)) / pinch.z;
      fty = m.y - (nz * (pinch.m.y - pinch.ty)) / pinch.z;
      fz = nz;
      zoomApply();
      return;
    }
    if (pan) {
      ftx = pan.tx + e.clientX - pan.x;
      fty = pan.ty + e.clientY - pan.y;
      zoomApply();
      return;
    }
    if (fcDraw && e.pointerId === fcDraw.id) {
      var p = toCanvas(e);
      stroke(fcDraw.last, p);
      fcDraw.last = p;
      ring(e);
    }
  });
  function ptrEnd(e) {
    delete ptrs[e.pointerId];
    var n = Object.keys(ptrs).length;
    if (pinch && n < 2) pinch = null;
    if (pan && !n) pan = null;
    endDraw(e);
  }
  box.addEventListener("pointerup", ptrEnd);
  box.addEventListener("pointercancel", ptrEnd);
  // endDraw() with no event = full reset (used when leaving the review)
  function endDraw(e) {
    if (fcDraw && (!e || e.pointerId === fcDraw.id)) fcDraw = null;
    if (!e) {
      ptrs = {};
      pinch = null;
      pan = null;
    }
    ring(null);
  }

  $("fcSize").addEventListener("input", function () {
    // show the new size for a moment
    if (!fcOrig) return;
    var r = can.getBoundingClientRect();
    ring({ clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 });
    clearTimeout(this._t);
    this._t = setTimeout(function () {
      if (!fcDraw) ring(null);
    }, 700);
  });

  // Take the picture: portrait 3:4 from the middle of the camera picture (what the oval shows)
  $("fcShot").addEventListener("click", function () {
    var v = $("fcVid");
    if (!fcStream || !v.videoWidth || fcBusy) return;
    var vw = v.videoWidth,
      vh = v.videoHeight;
    var ch = Math.min(vh, (vw * 4) / 3),
      cw = (ch * 3) / 4;
    var k = Math.min(1, 1024 / ch);
    var c = newCanvas(Math.round(cw * k), Math.round(ch * k));
    c.getContext("2d").drawImage(
      v,
      (vw - cw) / 2,
      (vh - ch) / 2,
      cw,
      ch,
      0,
      0,
      c.width,
      c.height,
    );
    if (navigator.vibrate) navigator.vibrate(30);
    fcOrig = c;
    fcAuto = null;
    fcUndo = [];
    fcRedo = [];
    fcMask = fullMask(c.width, c.height);
    fcStop();
    $("fcVid").hidden = true;
    $("fcOval").hidden = true;
    $("fcLive").hidden = true;
    $("fcRev").hidden = false;
    can.hidden = false;
    $("fcZoom").hidden = false;
    $("fcB").classList.add("rev");
    $("fcB").setAttribute("data-tool", fcTool);
    fcNote("");
    compose();
    zoomReset();
    fcBusy = true;
    fcToolsOff(true);
    fcMsg("", "Removing the background…", true);
    removeBg(fcOrig)
      .then(function (m) {
        if (fcOrig !== c) return; // retaken in the meantime
        fcAuto = m;
        setMaskFrom(m); // starting point, not an undo step
      })
      .catch(function (e) {
        console.error("Background removal:", e);
        fcNote(
          "The background could not be removed automatically (check your internet connection). Use Erase to paint it white.",
        );
      })
      .then(function () {
        fcBusy = false;
        fcMsg("");
        fcToolsOff(false);
      });
  });
  $("fcUse").addEventListener("click", function () {
    var cb = fcOnUse;
    if (!fcOrig || fcBusy) return;
    compose();
    can.toBlob(
      function (blob) {
        if (!blob) return;
        closeFace();
        if (cb) cb(blob);
      },
      "image/jpeg",
      0.9,
    );
  });

  /* ── Background removal (MediaPipe selfie segmentation, runs on the phone) ──
   The person is kept, everything else becomes white. Model + engine are
   downloaded the first time (a few MB), then cached by the browser. */
  var MP_VER = "0.10.14",
    segmenterP = null;
  function loadSegmenter() {
    if (segmenterP) return segmenterP;
    var base = "https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@" + MP_VER;
    segmenterP = import(base + "/vision_bundle.mjs").then(function (vision) {
      return vision.FilesetResolver.forVisionTasks(base + "/wasm").then(
        function (files) {
          return vision.ImageSegmenter.createFromOptions(files, {
            baseOptions: {
              modelAssetPath:
                "https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/latest/selfie_segmenter.tflite",
              delegate: "CPU",
            },
            runningMode: "IMAGE",
            outputCategoryMask: false,
            outputConfidenceMasks: true,
          });
        },
      );
    });
    segmenterP.catch(function () {
      segmenterP = null;
    }); // try again next time
    return segmenterP;
  }
  function removeBg(src) {
    return loadSegmenter().then(function (seg) {
      var data = null,
        w = 0,
        h = 0;
      seg.segment(src, function (r) {
        var m = r && r.confidenceMasks && r.confidenceMasks[0];
        if (!m) return;
        w = m.width;
        h = m.height;
        data = m.getAsFloat32Array().slice(); // copy: the mask is freed after this call
      });
      if (!data) throw new Error("No mask returned.");

      // The mask should be high on the person. If the middle is lower than the edges, it's the other way round.
      var cs = 0,
        cn = 0,
        es = 0,
        en = 0,
        x,
        y,
        i;
      for (y = 0; y < h; y++)
        for (x = 0; x < w; x++) {
          i = y * w + x;
          if (x > w * 0.38 && x < w * 0.62 && y > h * 0.3 && y < h * 0.6) {
            cs += data[i];
            cn++;
          } else if (x < w * 0.06 || x > w * 0.94) {
            es += data[i];
            en++;
          }
        }
      var inv = cn && en && cs / cn < es / en;

      // Mask → alpha (soft edge between 30% and 70% sure)
      var mc = newCanvas(w, h);
      var mx = mc.getContext("2d"),
        id = mx.createImageData(w, h);
      for (i = 0; i < w * h; i++) {
        var c = inv ? 1 - data[i] : data[i],
          a = (c - 0.3) / 0.4;
        id.data[i * 4 + 3] = Math.round((a < 0 ? 0 : a > 1 ? 1 : a) * 255);
      }
      mx.putImageData(id, 0, 0);

      // Full-size mask, scaled up smoothly with a soft edge
      var W = src.width,
        H = src.height;
      var full = newCanvas(W, H),
        fx = full.getContext("2d");
      fx.imageSmoothingEnabled = true;
      fx.imageSmoothingQuality = "high";
      if ("filter" in fx)
        fx.filter = "blur(" + Math.max(1, Math.round(W / 450)) + "px)";
      fx.drawImage(mc, 0, 0, W, H);
      if ("filter" in fx) fx.filter = "none";
      return full;
    });
  }

  /* ── QR SCANNER (built in): camera → lookup → resident page ─────────────
   Finds the code in the household list (ID no. / resident no.); if it is not there,
   looks in MCL Cares and opens the household resident with the same name + address. */
  var scanOpen = false,
    qr = null,
    qrRunning = false,
    qrBusy = false,
    qrLast = "",
    qrLastAt = 0;
  function loadQrLib() {
    if (window.Html5Qrcode) return Promise.resolve();
    return new Promise(function (ok, bad) {
      var sc = document.createElement("script");
      sc.src =
        "https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js";
      sc.onload = function () {
        ok();
      };
      sc.onerror = function () {
        bad(new Error("Could not load the scanner. Check your connection."));
      };
      document.head.appendChild(sc);
    });
  }
  function openScanner() {
    if (scanOpen || sheetOpen) return;
    scanOpen = true;
    history.pushState({ scan: 1 }, "");
    var box = document.createElement("div");
    box.className = "scn";
    box.id = "scn";
    box.innerHTML =
      '<div class="scn-h"><div class="t"><i class="bi bi-qr-code-scan"></i> Scan QR</div>' +
      '<button type="button" class="ic" id="scnFlip" title="Switch camera" hidden><i class="bi bi-arrow-repeat"></i></button>' +
      '<button type="button" class="ic" id="scnX" title="Close"><i class="bi bi-x-lg"></i></button></div>' +
      '<div class="scn-cam"><div id="qrCam"></div><div class="scn-frame" id="scnFrame" hidden></div>' +
      '<div class="scn-msg" id="scnMsg"><div class="spin" style="margin:0 auto 10px;"></div>Starting camera…</div>' +
      '<div class="scn-busy" id="scnBusy" hidden><div class="spin"></div></div></div>' +
      '<div class="scn-p"><div id="scnRes"></div><div class="hint">Point the camera at the resident\'s QR code or the QR code of a National ID, or type the ID number.</div>' +
      (CAN_EDIT
        ? '<button type="button" class="btn alt wide" id="scnId" style="margin-bottom:8px;"><i class="bi bi-person-vcard"></i>Scan an ID to search by name</button>'
        : "") +
      '<form class="scn-row" id="scnForm"><input id="scnCode" placeholder="ID no. / MCL no." inputmode="text" autocomplete="off" enterkeyhint="search">' +
      '<button type="submit" class="btn"><i class="bi bi-search"></i>Find</button></form></div>';
    document.body.appendChild(box);
    document.body.style.overflow = "hidden";
    $("scnX").onclick = function () {
      closeScanner();
    };
    if ($("scnId"))
      $("scnId").onclick = function () {
        closeScanner(false, function () {
          openIdScan(findByName, true);
        });
      };
    loadIdQr().catch(function () {});
    scnNational(box);
    $("scnForm").onsubmit = function (e) {
      e.preventDefault();
      var v = $("scnCode").value.trim();
      if (v) {
        $("scnCode").blur();
        scanFound(v);
      }
    };
    var cams = [],
      camIdx = 0;
    loadQrLib()
      .then(function () {
        if (!scanOpen) return;
        qr = new Html5Qrcode("qrCam", { verbose: false });
        return Html5Qrcode.getCameras()
          .then(
            function (l) {
              cams = l || [];
            },
            function () {
              cams = [];
            },
          )
          .then(function () {
            var back = cams.findIndex(function (c) {
              return /back|rear|environment/i.test(c.label);
            });
            camIdx = back >= 0 ? back : Math.max(0, cams.length - 1);
            $("scnFlip").hidden = cams.length < 2;
            return startCam();
          });
      })
      .catch(function (e) {
        camMsg("exclamation-triangle", e.message);
      });
    function startCam() {
      if (!scanOpen || !qr) return;
      var src = cams.length ? cams[camIdx].id : { facingMode: "environment" };
      var q = qr;
      return (qrStart = q
        .start(src, { fps: 12, disableFlip: false }, scanFound, function () {})
        .then(function () {
          if (qr !== q) return q.stop().catch(function () {}); // closed while the camera was starting: turn it off again
          qrRunning = true;
          $("scnMsg").hidden = true;
          $("scnFrame").hidden = false;
        })
        .catch(function () {
          camMsg(
            "camera-video-off",
            "The camera could not start. Allow camera access for this app, or type the ID number below.",
          );
        }));
    }
    $("scnFlip").onclick = function () {
      if (cams.length < 2 || !qr) return;
      camIdx = (camIdx + 1) % cams.length;
      (qrRunning ? qr.stop() : Promise.resolve())
        .catch(function () {})
        .then(function () {
          qrRunning = false;
          startCam();
        });
    };
  }
  function camMsg(icon, text) {
    var m = $("scnMsg");
    if (!m) return;
    m.hidden = false;
    m.innerHTML = '<i class="bi bi-' + icon + '"></i>' + esc(text);
    $("scnFrame").hidden = true;
  }
  var qrStart = null,
    camOff = Promise.resolve(); // camOff: done when the QR scanner's camera is really off
  function stopCam() {
    var q = qr;
    qr = null;
    if (q && qrRunning) {
      qrRunning = false;
      return q
        .stop()
        .catch(function () {})
        .then(function () {
          try {
            q.clear();
          } catch (e) {}
        });
    }
    qrRunning = false;
    return Promise.resolve();
  }
  function closeScanner(fromPop, then) {
    if (!scanOpen) {
      if (then) then();
      return;
    }
    scanOpen = false;
    qrBusy = false;
    var starting = qrStart,
      off = stopCam();
    qrStart = null;
    camOff = Promise.race([
      Promise.all([off, starting]).catch(function () {}),
      new Promise(function (ok) {
        setTimeout(ok, 3000);
      }),
    ]);
    var b = $("scn");
    if (b) b.remove();
    document.body.style.overflow = "";
    if (fromPop) {
      if (then) then();
    } else {
      afterClose = then || null;
      history.back();
    }
  }
  // The QR scanner cannot read the fine National ID code: also look for it in the full-size camera picture
  function scnNational(box) {
    if ($("scn") !== box) return;
    var v = document.querySelector("#qrCam video"),
      again = function () {
        setTimeout(function () {
          scnNational(box);
        }, 700);
      };
    if (qrBusy || !qrRunning || !v || !v.videoWidth || document.hidden) {
      again();
      return;
    }
    qrText(frame(v, v.videoWidth, v.videoHeight, 1280)).then(function (t) {
      if ($("scn") === box && t && nationalId(t)) scanFound(t);
      else again();
    });
  }
  function scanFound(text) {
    if (qrBusy || !scanOpen) return;
    var nat = nationalId(text); // National ID: search by the name in it (the card number is not used)
    if (nat) {
      qrBusy = true;
      if (navigator.vibrate) navigator.vibrate(60);
      closeScanner(false, function () {
        findByName(nat);
      });
      return;
    }
    var now = Date.now();
    if (text === qrLast && now - qrLastAt < 2500) return; // same code held in front of the camera
    qrLast = text;
    qrLastAt = now;
    qrBusy = true;
    if (navigator.vibrate) navigator.vibrate(60);
    if (qr && qrRunning) {
      try {
        qr.pause(true);
      } catch (e) {}
    }
    $("scnBusy").hidden = false;
    $("scnRes").innerHTML = "";
    get("lookup", { code: text })
      .then(function (d) {
        var id = d.id,
          via = d.viaMcl;
        closeScanner(false, function () {
          if (via)
            toast("Matched from the MCL Cares record (same name and address).");
          var target = "#person/" + id;
          if (location.hash === target) route(true);
          else location.hash = target;
        });
      })
      .catch(function (e) {
        if (!scanOpen) return;
        $("scnBusy").hidden = true;
        if (navigator.vibrate) navigator.vibrate([80, 60, 80]);
        $("scnRes").innerHTML =
          '<div class="scn-res"><i class="bi bi-x-circle-fill"></i><div style="flex:1;min-width:0;">' +
          esc(e.message) +
          "<br><code>" +
          esc(text) +
          '</code></div><button type="button" class="btn alt" id="scnAgain"><i class="bi bi-arrow-repeat"></i>Scan again</button></div>';
        $("scnAgain").onclick = function () {
          $("scnRes").innerHTML = "";
          qrBusy = false;
          qrLast = "";
          if (qr && qrRunning) {
            try {
              qr.resume();
            } catch (x) {}
          }
        };
      });
  }
  // Scan tab opens the built-in scanner (the link to /household_scanner/ stays as a fallback)
  document.querySelector("#nav a.scan").addEventListener("click", function (e) {
    e.preventDefault();
    openScanner();
  });

  /* ── ID SCANNER (Add resident) ───────────────────────────────────────────
   National ID: the QR code is read on the phone (no internet service, the card number is dropped here).
   Any other ID: a photo of the front → ?api=idscan → the printed details. Gives them to onDone(details). */
  var idOpen = false,
    idStream = null,
    idRun = false,
    idBusy = false,
    idDone = null,
    idSeen = "";
  var MONTHS = [
    "jan",
    "feb",
    "mar",
    "apr",
    "may",
    "jun",
    "jul",
    "aug",
    "sep",
    "oct",
    "nov",
    "dec",
  ];
  function idDate(v) {
    // "January 01, 1990", "01 January 1990", "1990-01-01", "1990/01/01" → 1990-01-01
    v = String(v || "").trim();
    var m, y, mo, d;
    if ((m = /^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})/.exec(v))) {
      y = +m[1];
      mo = +m[2];
      d = +m[3];
    } else if ((m = /^([a-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(\d{4})$/i.exec(v))) {
      y = +m[3];
      mo = MONTHS.indexOf(m[1].toLowerCase()) + 1;
      d = +m[2];
    } else if ((m = /^(\d{1,2})\s+([a-z]{3})[a-z]*\.?,?\s+(\d{4})$/i.exec(v))) {
      y = +m[3];
      mo = MONTHS.indexOf(m[2].toLowerCase()) + 1;
      d = +m[1];
    } else return "";
    var t = new Date(y, mo - 1, d),
      out =
        y +
        "-" +
        String(mo).padStart(2, "0") +
        "-" +
        String(d).padStart(2, "0");
    return mo >= 1 &&
      t.getMonth() === mo - 1 &&
      t.getDate() === d &&
      y >= 1900 &&
      out <= today()
      ? out
      : "";
  }
  function nationalId(text) {
    // details from a National ID / ePhilID QR code, null when it is another QR code
    var j;
    try {
      j = JSON.parse(text);
    } catch (e) {
      return null;
    }
    var src = (j && (j.subject || j.sb || j.Subject)) || j;
    if (!src || typeof src !== "object") return null;
    var k = {};
    Object.keys(src).forEach(function (x) {
      if (typeof src[x] === "string")
        k[x.toLowerCase()] = src[x].trim().replace(/\s+/g, " ").toUpperCase();
    });
    var pick = function () {
      for (var i = 0; i < arguments.length; i++)
        if (k[arguments[i]]) return k[arguments[i]];
      return "";
    };
    var ln = pick("lname", "ln", "last_name", "lastname"),
      fn = pick("fname", "fn", "first_name", "firstname");
    if (!ln || !fn) return null;
    var ext =
      { JR: "JR.", SR: "SR.", II: "II", III: "III", IV: "IV", V: "V" }[
        pick("suffix", "sf").replace(/\./g, "")
      ] || "";
    var sx = pick("sex", "s").charAt(0);
    return {
      id_type: "National ID",
      last_name: ln,
      first_name: fn,
      middle_name: pick("mname", "mn", "middle_name", "middlename"),
      name_ext: ext,
      sex: sx === "M" ? "MALE" : sx === "F" ? "FEMALE" : "",
      birthday: idDate(pick("dob", "birthdate", "birth_date")),
      unclear: [],
    };
  }
  function placeKey(v) {
    // "Brgy. Sto. Niño (Pob.)" and "SANTO NINO" are the same place
    return String(v || "")
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .toUpperCase()
      .replace(/\(.*?\)/g, " ")
      .replace(/\b(BRGY|BGY|BARANGAY|MUNICIPALITY|CITY|OF)\b\.?/g, " ")
      .replace(/\bSTO\b\.?/g, "SANTO")
      .replace(/\bSTA\b\.?/g, "SANTA")
      .replace(/\bPOB\b\.?/g, "POBLACION")
      .replace(/[^A-Z0-9]/g, "");
  }
  function findPlace(list, v) {
    // the one place in the list with that name; '' when none or more than one
    var k = placeKey(v);
    if (!k) return "";
    var exact = list.filter(function (x) {
      return String(x).toUpperCase() === String(v).toUpperCase();
    });
    var hit = exact.length
      ? exact
      : list.filter(function (x) {
          return placeKey(x) === k;
        });
    return hit.length === 1 ? hit[0] : "";
  }
  function openIdScan(onDone, find) {
    if (idOpen) return;
    idFind = !!find;
    idPics = {};
    idSide = "front";
    idNat = null;
    idOpen = true;
    idBusy = false;
    idSeen = "";
    idDone = onDone;
    history.pushState({ ids: 1 }, "");
    var box = document.createElement("div");
    box.className = "scn ids";
    box.id = "ids";
    box.innerHTML =
      '<div class="scn-h"><div class="t"><i class="bi bi-person-vcard"></i> Scan ID</div>' +
      '<button type="button" class="ic" id="idX" title="Close" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>' +
      '<div class="scn-cam"><video id="idVid" playsinline muted autoplay></video><div class="id-frame" id="idFrame" hidden></div>' +
      '<div class="scn-msg" id="idMsg"><div class="spin" style="margin:0 auto 10px;"></div>Starting camera…</div>' +
      '<div class="scn-busy" id="idBusy" hidden><div><div class="spin" style="margin:0 auto 10px;"></div>Reading the ID…</div></div></div>' +
      '<div class="scn-p"><div id="idErr"></div><div class="hint" id="idHint"></div>' +
      '<div class="id-sides"><button type="button" data-side="front"></button><button type="button" data-side="back"></button></div>' +
      '<div class="scn-row"><label class="btn alt"><i class="bi bi-image"></i>Choose photo<input type="file" id="idFile" accept="image/*" hidden></label>' +
      '<button type="button" class="btn" id="idShot" disabled><i class="bi bi-camera"></i>Take photo</button></div>' +
      '<button type="button" class="btn green wide" id="idGo" hidden><i class="bi bi-check-lg"></i>Read ID now</button></div>';
    document.body.appendChild(box);
    box.querySelectorAll("[data-side]").forEach(function (b) {
      b.onclick = function () {
        if (!idBusy) {
          idSide = b.getAttribute("data-side");
          idPaint();
        }
      };
    });
    $("idGo").onclick = function () {
      if (!idBusy) idSend();
    };
    idPaint();
    $("idX").onclick = function () {
      closeIdScan();
    };
    $("idFile").onchange = function () {
      var f = this.files && this.files[0];
      this.value = "";
      if (!f || idBusy) return;
      if (!/^image\//.test(f.type)) {
        idError("Please choose a photo.");
        return;
      }
      var url = URL.createObjectURL(f),
        im = new Image();
      im.onload = function () {
        URL.revokeObjectURL(url);
        idRead(im, im.naturalWidth, im.naturalHeight);
      };
      im.onerror = function () {
        URL.revokeObjectURL(url);
        idError("This photo could not be opened. Use a JPG or PNG.");
      };
      im.src = url;
    };
    $("idShot").onclick = function () {
      var v = $("idVid");
      if (v && v.videoWidth && !idBusy) {
        if (navigator.vibrate) navigator.vibrate(40);
        idRead(v, v.videoWidth, v.videoHeight);
      }
    };
    // Own camera at full size: the QR code of a National ID is too fine for the small picture the QR scanner reads
    var noCam = function () {
      var m = $("ids") === box && $("idMsg");
      if (m)
        m.innerHTML =
          '<i class="bi bi-camera-video-off"></i>The camera could not start. Allow camera access for this app, or use Choose photo.';
      if (m && idFind) {
        $("idShot").hidden = true;
        box.querySelector(".scn-row").hidden = false;
      }
    };
    loadIdQr().catch(function () {});
    loadFaceFinder().catch(function () {});
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      noCam();
      return;
    }
    camOff
      .then(function () {
        if ($("ids") !== box) return null;
        return navigator.mediaDevices.getUserMedia({
          video: {
            facingMode: "environment",
            width: { ideal: find ? 2560 : 1920 },
            height: { ideal: find ? 1440 : 1080 },
          },
          audio: false,
        });
      })
      .then(function (st) {
        if (!st) return;
        if ($("ids") !== box) {
          st.getTracks().forEach(function (t) {
            t.stop();
          });
          return;
        } // closed while the camera was starting
        idStream = st;
        var v = $("idVid");
        v.srcObject = st;
        return v
          .play()
          .catch(function () {})
          .then(function () {
            if ($("ids") !== box) return;
            idRun = true;
            $("idMsg").hidden = true;
            $("idFrame").hidden = false;
            $("idShot").disabled = idBusy;
            idLoop(box);
            if (idFind) idAuto(box);
          });
      })
      .catch(noCam);
  }
  // QR reader for IDs: the phone's own reader when it has one, else jsQR (html5-qrcode cannot read the fine National ID code)
  var idLibP = null,
    idDet = null;
  function loadIdQr() {
    if (idLibP) return idLibP;
    if ("BarcodeDetector" in window) {
      try {
        idDet = new BarcodeDetector({ formats: ["qr_code"] });
      } catch (e) {
        idDet = null;
      }
    }
    idLibP = new Promise(function (ok, bad) {
      var sc = document.createElement("script");
      sc.src = "https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js";
      sc.onload = function () {
        ok();
      };
      sc.onerror = function () {
        idLibP = null;
        bad(new Error("Could not load the QR reader."));
      };
      document.head.appendChild(sc);
    });
    return idLibP;
  }
  // Text of the QR code in a canvas, '' when there is none
  function qrText(c) {
    var own = idDet
      ? idDet.detect(c).then(
          function (l) {
            return l.length ? l[0].rawValue : "";
          },
          function () {
            return "";
          },
        )
      : Promise.resolve("");
    return own
      .then(function (t) {
        if (t) return t;
        return loadIdQr().then(function () {
          var r = window.jsQR(
            c.getContext("2d").getImageData(0, 0, c.width, c.height).data,
            c.width,
            c.height,
            { inversionAttempts: "dontInvert" },
          );
          return r ? r.data : "";
        });
      })
      .catch(function () {
        return "";
      });
  }
  function frame(src, w, h, max) {
    var k = Math.min(1, max / Math.max(w, h)),
      c = document.createElement("canvas");
    c.width = Math.max(1, Math.round(w * k));
    c.height = Math.max(1, Math.round(h * k));
    var g = c.getContext("2d");
    g.fillStyle = "#fff";
    g.fillRect(0, 0, c.width, c.height);
    g.drawImage(src, 0, 0, c.width, c.height);
    return c;
  }
  function idLoop(box) {
    // looks for a National ID QR code about twice a second
    if ($("ids") !== box) return;
    var v = $("idVid"),
      again = function () {
        setTimeout(function () {
          idLoop(box);
        }, 350);
      };
    if (idBusy || !v.videoWidth || document.hidden) {
      again();
      return;
    }
    qrText(frame(v, v.videoWidth, v.videoHeight, 1280)).then(function (t) {
      if (t && $("ids") === box) idCode(t);
      again();
    });
  }
  var idFind = false; // true: opened from the Scan tab to search by name (one photo is enough)
  var idPics = {},
    idSide = "front",
    idNat = null; // photos taken, side to take next, details from a National ID QR code
  // National ID QR code seen by the camera: counts as the back
  function idCode(text) {
    var d = nationalId(text),
      v = $("idVid");
    if (!d || idNat || idBusy || !idOpen) return;
    if (navigator.vibrate) navigator.vibrate(60);
    idNat = d;
    idKeep("back", frame(v, v.videoWidth, v.videoHeight, 1600), null);
  }
  function idHintText(t) {
    var h = $("idHint");
    t =
      '<b class="id-st">' +
      t +
      "</b><br>National ID: show the QR code on the back. Other IDs: show the front.<br>The photo is taken by itself.";
    if (h && h.innerHTML !== t) h.innerHTML = t;
  }
  /* Scan tab: takes the photo by itself when a card is in the frame, sharp and steady for about a second.
   After a photo that could not be read it waits until the picture changes, and stops after 4 tries (tap the screen to go on),
   so a phone left on a table does not keep sending photos to the AI. */
  var ID_TRIES = 4;
  function idCrop(v, more) {
    // the part of the camera picture inside the frame on the screen (plus a margin)
    var b = v.getBoundingClientRect(),
      f = $("idFrame").getBoundingClientRect(),
      k = Math.max(b.width / v.videoWidth, b.height / v.videoHeight);
    var w = (f.width / k) * (1 + more),
      h = (f.height / k) * (1 + more),
      cx = v.videoWidth / 2 + (f.left + f.width / 2 - b.left - b.width / 2) / k,
      cy =
        v.videoHeight / 2 + (f.top + f.height / 2 - b.top - b.height / 2) / k;
    var x = Math.max(0, cx - w / 2),
      y = Math.max(0, cy - h / 2);
    return {
      x: x,
      y: y,
      w: Math.min(v.videoWidth, cx + w / 2) - x,
      h: Math.min(v.videoHeight, cy + h / 2) - y,
    };
  }
  function idGrey(v, r, w, h) {
    var c = newCanvas(w, h),
      g = c.getContext("2d", { willReadFrequently: true });
    g.drawImage(v, r.x, r.y, r.w, r.h, 0, 0, w, h);
    var d = g.getImageData(0, 0, w, h).data,
      o = new Float32Array(w * h);
    for (var i = 0; i < o.length; i++)
      o[i] = d[i * 4] * 0.3 + d[i * 4 + 1] * 0.59 + d[i * 4 + 2] * 0.11;
    return o;
  }
  function idDiff(a, b) {
    if (!a || !b) return 255;
    var s = 0;
    for (var i = 0; i < a.length; i++) s += Math.abs(a[i] - b[i]);
    return s / a.length;
  }
  function idAuto(box) {
    var last = null,
      failed = null,
      still = 0,
      tries = 0,
      wasBusy = false;
    function shoot() {
      var v = $("idVid"),
        r = idCrop(v, 0.12),
        c = newCanvas(Math.round(r.w), Math.round(r.h));
      c.getContext("2d").drawImage(
        v,
        r.x,
        r.y,
        r.w,
        r.h,
        0,
        0,
        c.width,
        c.height,
      );
      if (navigator.vibrate) navigator.vibrate(40);
      still = 0;
      tries++;
      wasBusy = true;
      idRead(c, c.width, c.height);
    }
    box.querySelector(".scn-cam").onclick = function () {
      if (idRun && !idBusy && $("idVid").videoWidth) {
        tries = 0;
        shoot();
      }
    };
    (function tick() {
      if ($("ids") !== box) return;
      setTimeout(tick, 280);
      var v = $("idVid"),
        fr = $("idFrame");
      if (idBusy || !idRun || document.hidden || !v.videoWidth) {
        wasBusy = wasBusy || idBusy;
        still = 0;
        fr.classList.remove("ok");
        return;
      }
      var r = idCrop(v, 0),
        now = idGrey(v, r, 64, 40),
        moved = idDiff(now, last);
      last = now;
      if (wasBusy) {
        wasBusy = false;
        failed = now;
      } // the photo could not be read: remember how it looked
      if (tries >= ID_TRIES) {
        fr.classList.remove("ok");
        idHintText("Tap the screen to try again");
        return;
      }
      if (failed && idDiff(now, failed) < 7) {
        fr.classList.remove("ok");
        idHintText("Move the ID closer or away from glare");
        return;
      } // still the picture that could not be read
      failed = null;
      // A card has a lot of small sharp edges (print); a table, a hand or a blurred card does not
      var W = 400,
        H = 252,
        g = idGrey(v, r, W, H),
        n = 0;
      for (var y = 1; y < H - 1; y += 2)
        for (var x = 1; x < W - 1; x++) {
          var i = y * W + x;
          if (
            Math.abs(g[i + 1] - g[i - 1]) + Math.abs(g[i + W] - g[i - W]) >
            60
          )
            n++;
        }
      var card = n / ((W * H) / 2) > 0.02;
      still = card && moved < 7 ? still + 1 : 0;
      fr.classList.toggle("ok", still > 0);
      idHintText(
        !card ? "Fit the ID in the frame and hold it still" : "Hold still…",
      );
      if (still >= 4) shoot();
    })();
  }
  function idPaint() {
    if (idFind) {
      document.querySelector("#ids .id-sides").hidden = true;
      $("idGo").hidden = true;
      document.querySelector("#ids .scn-row").hidden = true; // no buttons: the photo is taken by itself (idAuto)
      idHintText("Fit the ID in the frame and hold it still");
      return;
    }
    var other = idSide === "front" ? "back" : "front";
    $("idHint").innerHTML =
      idNat && !idPics.front
        ? "<b>QR code read.</b> Take the front too for the address, or tap Read ID now."
        : idPics[idSide]
          ? "Take the <b>" + idSide + "</b> again, or tap Read ID now."
          : "Fit the <b>" +
            idSide +
            "</b> of the ID in the frame" +
            (idPics[other]
              ? ", or tap Read ID now to skip it."
              : ", then take the photo.");
    document.querySelectorAll("#ids [data-side]").forEach(function (b) {
      var s = b.getAttribute("data-side"),
        p = idPics[s];
      b.className = (s === idSide ? "on" : "") + (p ? " ok" : "");
      b.innerHTML =
        (p
          ? '<img src="' + p.url + '" alt="">'
          : '<i class="bi bi-person-vcard"></i>') +
        "<span>" +
        (s === "front" ? "Front" : "Back") +
        "<small>" +
        (p ? "Tap to retake" : "Not taken") +
        "</small></span>";
    });
    $("idGo").hidden = !(idPics.front || idPics.back);
  }
  // Keep a photo, go to the side that is missing; both there → read them
  function idKeep(side, c, blob, face) {
    idPics[side] = {
      blob: blob,
      face: face || null,
      url: frame(c, c.width, c.height, 200).toDataURL("image/jpeg", 0.7),
    };
    idSide = !idPics.front ? "front" : !idPics.back ? "back" : side;
    idPaint();
    if (idFind || (idPics.front && idPics.back)) idSend();
  }
  function idError(msg) {
    var e = $("idErr");
    if (e)
      e.innerHTML = msg
        ? '<div class="scn-res"><i class="bi bi-x-circle-fill"></i><div>' +
          esc(msg) +
          "</div></div>"
        : "";
  }
  function idWait(on) {
    idBusy = on;
    if ($("idBusy")) {
      $("idBusy").hidden = !on;
      $("idShot").disabled = on || !idRun;
    }
    var v = $("idVid");
    if (v) {
      if (on) v.pause();
      else v.play().catch(function () {});
    }
  }
  // A photo was taken or chosen → keep it as the front or back
  function idRead(src, w, h) {
    var me = $("ids"),
      c = frame(src, w, h, 1600),
      big = Math.max(w, h) > 1600 ? frame(src, w, h, 2800) : c; // the face is cut from the bigger one
    idError("");
    idWait(true);
    Promise.all([
      new Promise(function (ok) {
        c.toBlob(ok, "image/jpeg", 0.9);
      }),
      qrText(c),
    ]).then(function (r) {
      if ($("ids") !== me) return;
      idWait(false);
      if (!r[0]) {
        idError("The photo could not be read. Please try again.");
        return;
      }
      var d = nationalId(r[1]);
      if (idFind) {
        idPics = {};
        idSide = "front";
      }
      if (d) idNat = d;
      else if (idSide === "back") idNat = null;
      idKeep(
        d ? "back" : idSide,
        c,
        d ? null : r[0],
        !d && idSide === "front" ? idFaceFrom(big) : null,
      ); // the QR code is always on the back
    });
  }
  // Send the photos to be read. A National ID QR code is used as it is; then only the front is sent (for the address)
  function idSend() {
    var me = $("ids"),
      nat = idNat,
      f = idPics.front && idPics.front.blob,
      b = !nat && idPics.back && idPics.back.blob;
    if (!f && !b) {
      if (nat) idFinish(nat);
      return;
    }
    var fd = new FormData();
    fd.append("image", f || b, "id.jpg");
    if (f && b) fd.append("image_back", b, "back.jpg");
    idError("");
    idWait(true);
    fetch(API + "idscan", {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { "X-Requested-With": "XMLHttpRequest" },
    })
      .catch(function () {
        throw new Error("No connection. Check your internet, then try again.");
      })
      .then(function (r) {
        if (r.status === 401) {
          location.replace(location.pathname + "?expired=1");
          throw new Error("Your session has ended.");
        }
        return r.json().catch(function () {
          return {
            ok: false,
            msg: "The server sent an unexpected reply. Please try again.",
          };
        });
      })
      .then(function (x) {
        if (!x.ok) throw new Error(x.msg || "The ID could not be read.");
        if ($("ids") !== me) return;
        var d = x.id;
        if (nat) {
          ["last_name", "first_name", "middle_name", "name_ext"].forEach(
            function (k) {
              d[k] = nat[k];
            },
          );
          ["sex", "birthday"].forEach(function (k) {
            if (nat[k]) d[k] = nat[k];
          });
          d.id_type = nat.id_type;
          d.unclear = (d.unclear || []).filter(function (k) {
            return !nat[k];
          });
        }
        idFinish(d);
      })
      .catch(function (e) {
        if ($("ids") !== me) return;
        if (nat) {
          idFinish(nat);
          toast("The front could not be read. Please type the address.", true);
          return;
        }
        idWait(false);
        idError(e.message);
      });
  }
  function idFinish(d) {
    var f = idDone;
    d.face = idPics.front && idPics.front.face;
    if (idFind) {
      closeIdScan(false, function () {
        if (f) f(d);
      });
      return;
    }
    closeIdScan();
    if (f) f(d);
  }
  /* Residents with the same or a close name as the scanned ID (?api=match) */
  function findByName(d) {
    var full =
      d.last_name +
      ", " +
      [d.first_name, d.middle_name, d.name_ext].filter(Boolean).join(" ");
    openSheet(
      '<i class="bi bi-search"></i>Residents found',
      '<div id="mt"><div class="mt-id"><small>Name on the ' +
        esc(d.id_type || "ID") +
        "</small><b>" +
        esc(full) +
        '</b></div><div id="mtRes">' +
        loading() +
        "</div></div>",
      '<button type="button" class="btn ghost" id="mtAgain"><i class="bi bi-qr-code-scan"></i>Scan again</button>' +
        (CAN_EDIT
          ? '<button type="button" class="btn" id="mtAdd"><i class="bi bi-person-plus"></i>Add as new</button>'
          : ""),
    );
    var box = $("mt");
    function go(id) {
      closeSheet(false, function () {
        var t = "#person/" + id;
        if (location.hash === t) route(true);
        else location.hash = t;
      });
    }
    $("mtAgain").onclick = function () {
      closeSheet(false, openScanner);
    };
    if ($("mtAdd"))
      $("mtAdd").onclick = function () {
        this.disabled = true;
        personForm({ mode: "new", how: "camera", scanned: d });
      };
    function run() {
      $("mtRes").innerHTML = loading();
      post(API + "match", {
        last: d.last_name,
        first: d.first_name,
        middle: d.middle_name,
        birthday: d.birthday,
      })
        .then(function (x) {
          if (!sheetOpen || $("mt") !== box) return;
          if (!x.ok) throw new Error(x.msg || "Could not search.");
          // One resident with the same name and birthday: open it right away
          var sure = x.rows.filter(function (p) {
            return p.exact && p.sameB;
          });
          if (sure.length === 1) {
            toast("Found: " + sure[0].name);
            go(sure[0].id);
            return;
          }
          if (!x.rows.length) {
            $("mtRes").innerHTML = emptyBox(
              "person-x",
              "No resident has this name or a close one.",
            );
            return;
          }
          $("mtRes").innerHTML =
            '<div class="list">' +
            x.rows
              .map(function (p) {
                return (
                  '<button type="button" class="li" data-pid="' +
                  p.id +
                  '"><span class="ph">' +
                  photo(p.photos, p.alt) +
                  '</span><span class="tx"><div class="n">' +
                  esc(p.name) +
                  vIcon(p.vote) +
                  "</div>" +
                  '<div class="d">' +
                  (p.age ? esc(p.age) + " yrs · " : "") +
                  esc(p.addr || "—") +
                  '</div></span><span class="m"><span class="tag ' +
                  (p.exact ? 'green">Same name' : 'yel">Close name') +
                  "</span>" +
                  (p.sameB
                    ? '<span class="tag blue">Same birthday</span>'
                    : "") +
                  '</span><i class="bi bi-chevron-right go"></i></button>'
                );
              })
              .join("") +
            "</div>";
          $("mtRes")
            .querySelectorAll("[data-pid]")
            .forEach(function (b) {
              b.onclick = function () {
                go(b.getAttribute("data-pid"));
              };
            });
        })
        .catch(function (e) {
          if ($("mt") !== box) return;
          $("mtRes").innerHTML = failBox(e);
          $("mtRes").querySelector("[data-retry]").onclick = run;
        });
    }
    run();
  }
  /* Face picture on the front of the ID: found on the phone (nothing is sent anywhere), cut out as a 3:4 photo */
  var faceP = null;
  function loadFaceFinder() {
    if (faceP) return faceP;
    var base = "https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@" + MP_VER;
    faceP = import(base + "/vision_bundle.mjs").then(function (vision) {
      return vision.FilesetResolver.forVisionTasks(base + "/wasm").then(
        function (files) {
          return vision.FaceDetector.createFromOptions(files, {
            baseOptions: {
              modelAssetPath:
                "https://storage.googleapis.com/mediapipe-models/face_detector/blaze_face_short_range/float16/1/blaze_face_short_range.tflite",
              delegate: "CPU",
            },
            runningMode: "IMAGE",
            minDetectionConfidence: 0.7,
          });
        },
      );
    });
    faceP.catch(function () {
      faceP = null;
    }); // try again next time
    return faceP;
  }
  function idFaceFrom(c) {
    // → Promise of a JPG, or null when no clear face is found
    return loadFaceFinder()
      .then(function (finder) {
        // The face is small on the card, so look at the whole picture and at smaller and smaller overlapping parts of it
        var W = c.width,
          H = c.height,
          parts = [[0, 0, W, H]],
          found = [];
        [0.6, 0.4, 0.25].forEach(function (k) {
          var s = Math.min(Math.max(W, H) * k, W, H),
            nx = W > s ? Math.ceil((W - s) / (s / 2)) + 1 : 1,
            ny = H > s ? Math.ceil((H - s) / (s / 2)) + 1 : 1;
          for (var iy = 0; iy < ny; iy++)
            for (var ix = 0; ix < nx; ix++)
              parts.push([
                nx > 1 ? ((W - s) * ix) / (nx - 1) : 0,
                ny > 1 ? ((H - s) * iy) / (ny - 1) : 0,
                s,
                s,
              ]);
        });
        function look(p) {
          var z = 320 / Math.max(p[2], p[3]),
            t = newCanvas(Math.round(p[2] * z), Math.round(p[3] * z));
          t.getContext("2d").drawImage(
            c,
            p[0],
            p[1],
            p[2],
            p[3],
            0,
            0,
            t.width,
            t.height,
          );
          finder.detect(t).detections.forEach(function (d) {
            var b = d.boundingBox,
              f = {
                x: p[0] + b.originX / z,
                y: p[1] + b.originY / z,
                w: b.width / z,
                h: b.height / z,
                s: d.categories[0].score,
              };
            if (f.w >= 40) found.push(f);
          });
        }
        // one part at a time, so the screen stays smooth
        return parts
          .reduce(function (prev, p) {
            return prev.then(function () {
              look(p);
              return new Promise(function (ok) {
                setTimeout(ok, 0);
              });
            });
          }, Promise.resolve())
          .then(function () {
            // Some IDs also have a small second picture: take the large one, and of its matches the clearest
            var max = found.reduce(function (m, f) {
              return Math.max(m, f.w);
            }, 0);
            return (
              found
                .filter(function (f) {
                  return f.w >= max * 0.75;
                })
                .sort(function (x, y) {
                  return y.s - x.s;
                })[0] || null
            );
          });
      })
      .then(function (best) {
        if (!best) return null;
        // Head and shoulders, 3:4, kept inside the picture
        var W = c.width,
          H = c.height,
          cw = Math.min(best.w * 1.9, W, H * 0.75),
          ch = (cw * 4) / 3;
        var cx = Math.max(0, Math.min(W - cw, best.x + best.w / 2 - cw / 2)),
          cy = Math.max(0, Math.min(H - ch, best.y + best.h / 2 - ch * 0.5));
        var oh = Math.max(480, Math.min(960, Math.round(ch))),
          out = newCanvas(Math.round(oh * 0.75), oh),
          g = out.getContext("2d");
        g.imageSmoothingQuality = "high";
        g.drawImage(c, cx, cy, cw, ch, 0, 0, out.width, out.height);
        return new Promise(function (ok) {
          out.toBlob(ok, "image/jpeg", 0.92);
        });
      })
      .catch(function () {
        return null;
      });
  }
  // then(): runs after the scanner's history entry is gone, so a new window can be opened safely
  function closeIdScan(fromPop, then) {
    if (!idOpen) return;
    idOpen = false;
    idBusy = false;
    idDone = null;
    idRun = false;
    if (idStream) {
      idStream.getTracks().forEach(function (t) {
        t.stop();
      });
      idStream = null;
    }
    var b = $("ids");
    if (b) b.remove();
    if (then) {
      afterClose = then;
      history.back();
      return;
    }
    if (!fromPop) {
      ignorePop = true;
      history.back();
    }
  }

  /* Home "New household" button */
  document.addEventListener("click", function (e) {
    if (e.target.closest("[data-add-head]")) personForm({ mode: "head" });
  });

  /* ── HOUSE LOCATION (encoder and admin) ───────────────────────────────────
   #location      households not on the map yet / on the map
   #locate/<id>   pin (GPS or tap) + photo of one house. Saved by the website's Map Editor, so it shows on the Mapping page too */
  var MAP_EDITOR = "/backend/pages/map_editor.php";
  function housePic(id, ver) {
    return MAP_EDITOR + "?photo=" + id + "&v=" + ver;
  }
  function locLink() {
    return CAN_EDIT
      ? '<a class="loc-go" href="#location"><i class="bi bi-geo-alt-fill"></i><span><b>House Location</b><small>Put houses on the map with GPS and a photo</small></span><i class="bi bi-chevron-right"></i></a>'
      : "";
  }
  function showLocations(force) {
    var s = LS.location;
    view.innerHTML =
      toolsBar("location", "Search a name or household no.") +
      '<div class="loc-seg" id="locSeg"></div><div id="lc"></div><div id="lm"></div>';
    wireTools("location", load);
    seg();
    if (s.loaded && !force && Date.now() - (s.at || 0) < 120000) {
      paint();
      restoreScroll("location");
      return Promise.resolve();
    }
    return load(true);

    function seg() {
      $("locSeg").innerHTML = [
        ["0", "Not yet", s.off],
        ["1", "On the map", s.onN],
      ]
        .map(function (x) {
          return (
            '<button type="button" class="' +
            (s.on === x[0] ? "on" : "") +
            '" data-on="' +
            x[0] +
            '" aria-pressed="' +
            (s.on === x[0]) +
            '">' +
            x[1] +
            (x[2] == null ? "" : " (" + num(x[2]) + ")") +
            "</button>"
          );
        })
        .join("");
      $("locSeg")
        .querySelectorAll("button")
        .forEach(function (b) {
          b.onclick = function () {
            if (s.on === b.dataset.on) return;
            s.on = b.dataset.on;
            seg();
            load(true);
          };
        });
    }
    function load(reset) {
      if (reset) {
        s.offset = 0;
        s.rows = [];
        $("lc").innerHTML = loading();
        $("lm").innerHTML = "";
        chipsFor("location");
        $("fbtn").classList.toggle("on", !!(s.town || s.brgy));
      }
      var my = (s.seq = (s.seq || 0) + 1);
      return get("locations", {
        q: s.q,
        town: s.town,
        brgy: s.brgy,
        on: s.on,
        offset: s.offset,
      })
        .then(function (d) {
          if (my !== s.seq) return; // another list was asked for since
          s.rows = s.rows.concat(d.rows);
          s.more = d.more;
          s.onN = d.on;
          s.off = d.off;
          s.offset += d.rows.length;
          s.loaded = true;
          s.at = Date.now();
          seg();
          paint();
        })
        .catch(function (e) {
          if (my !== s.seq) return;
          $("lc").innerHTML = failBox(e);
          $("lc").querySelector("[data-retry]").onclick = function () {
            load(true);
          };
        });
    }
    function paint() {
      $("lc").innerHTML = s.rows.length
        ? '<div class="list grid">' +
          s.rows
            .map(function (h) {
              return (
                '<a class="li" href="#locate/' +
                h.id +
                '"><span class="ph loc-ph">' +
                (h.photo
                  ? '<img src="' +
                    housePic(h.id, h.photo) +
                    '" alt="" loading="lazy">'
                  : '<i class="bi bi-house-door"></i>') +
                "</span>" +
                '<span class="tx"><div class="n">' +
                esc(h.head) +
                '</div><div class="d">' +
                esc(h.addr || "—") +
                '</div><div class="d">No. ' +
                h.id +
                " · " +
                h.members +
                " member" +
                (h.members === 1 ? "" : "s") +
                "</div></span>" +
                (locDraft[h.id]
                  ? '<span class="m"><span class="tag yel">Not saved</span></span>'
                  : "") +
                '<i class="bi bi-chevron-right go"></i></a>'
              );
            })
            .join("") +
          "</div>"
        : emptyBox(
            "geo-alt",
            s.on === "1"
              ? "No houses on the map here yet."
              : "No households left to add here.",
          );
      $("lm").innerHTML = s.more
        ? '<button type="button" class="more" id="lmore">Load more</button>'
        : "";
      infinite("lmore", function () {
        $("lmore").disabled = true;
        $("lmore").textContent = "Loading…";
        load(false);
      });
    }
  }

  var leafletP = null,
    brgyP = null;
  function loadLeaflet() {
    if (window.L) return Promise.resolve();
    return (leafletP =
      leafletP ||
      new Promise(function (ok, bad) {
        var u =
            "https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.",
          css = document.createElement("link"),
          sc = document.createElement("script");
        css.rel = "stylesheet";
        css.href = u + "css";
        document.head.insertBefore(css, document.head.firstChild); // before app.css, so the app's styles win
        sc.src = u + "js";
        sc.onload = function () {
          ok();
        };
        sc.onerror = function () {
          leafletP = null;
          css.remove();
          sc.remove();
          bad(new Error("Could not load the map. Check your connection."));
        };
        document.head.appendChild(sc);
      }));
  }
  function loadBrgy() {
    return (brgyP =
      brgyP ||
      fetch(APK.home + "assets/brgy.json")
        .then(function (r) {
          if (!r.ok) throw 0;
          return r.json();
        })
        .catch(function () {
          brgyP = null;
          return [];
        }));
  }
  function findBrgy(list, town, brgy) {
    // "CITY OF BORONGAN" = "Borongan City", "BRGY 1" = "Brgy. 1 (Pob.)"
    var tk = function (s) {
      return String(s || "")
        .toUpperCase()
        .replace(/\bCITY\s+OF\b|\bCITY\b/g, "")
        .replace(/\bGEN\b\.?/g, "GENERAL")
        .replace(/[^A-Z]/g, "");
    };
    var bk = function (s) {
        return String(s || "")
          .toUpperCase()
          .replace(/[^A-Z0-9]/g, "");
      },
      base = function (s) {
        return bk(String(s || "").replace(/\(.*?\)/g, ""));
      };
    var here = list.filter(function (x) {
      return tk(x.t) === tk(town);
    });
    return {
      town: here,
      brgy: brgy
        ? here.filter(function (x) {
            return bk(x.b) === bk(brgy);
          })[0] ||
          here.filter(function (x) {
            return base(x.b) === base(brgy);
          })[0] ||
          null
        : null,
    };
  }
  /* "12.0353, 125.4323", 12°02'07.1"N 125°25'56.3"E or a full Google Maps link → [lat, lng]; null when it cannot be read */
  function readLatLng(t) {
    try {
      t = decodeURIComponent(t);
    } catch (e) {}
    var N = "(-?\\d{1,3}(?:\\.\\d+)?)",
      m,
      a,
      b;
    m =
      t.match(new RegExp("!3d" + N + "!4d" + N)) ||
      t.match(
        new RegExp(
          "[?&](?:q|query|ll|destination)=(?:loc:)?" + N + "\\s*,[\\s+]*" + N,
        ),
      ) ||
      t.match(new RegExp("@" + N + "," + N));
    if (!m && /^\s*https?:/i.test(t)) return null;
    if (!m && /°/.test(t)) {
      var d =
        t.match(
          /(\d+(?:\.\d+)?)\s*°\s*(?:(\d+(?:\.\d+)?)\s*['′’]\s*)?(?:(\d+(?:\.\d+)?)\s*(?:"|″|”|'')\s*)?/g,
        ) || [];
      if (d.length === 2)
        m = [0].concat(
          d.map(function (x) {
            var n = x.match(/\d+(?:\.\d+)?/g);
            return +n[0] + (n[1] || 0) / 60 + (n[2] || 0) / 3600;
          }),
        );
    }
    if (!m)
      m = t.match(new RegExp("^[\\s(]*" + N + "[\\s,;]+" + N + "[\\s)]*$"));
    if (!m) return null;
    a = +m[1];
    b = +m[2];
    return a > 90 && b <= 90 ? [b, a] : [a, b]; // longitude first: put in the right order
  }
  function metersFrom(g, lat, lng) {
    // 0 when the point is inside the barangay, else about how far from its border
    var kx = 111320 * Math.cos((lat * Math.PI) / 180),
      ky = 110574,
      inside = false,
      best = Infinity;
    (g.type === "Polygon" ? [g.coordinates] : g.coordinates).forEach(
      function (poly) {
        poly.forEach(function (ring) {
          for (var i = 1; i < ring.length; i++) {
            var ax = (ring[i - 1][0] - lng) * kx,
              ay = (ring[i - 1][1] - lat) * ky,
              bx = (ring[i][0] - lng) * kx,
              by = (ring[i][1] - lat) * ky;
            if (
              ay > 0 !== by > 0 &&
              ax + ((0 - ay) / (by - ay)) * (bx - ax) > 0
            )
              inside = !inside;
            var dx = bx - ax,
              dy = by - ay,
              t = Math.max(
                0,
                Math.min(1, -(ax * dx + ay * dy) / (dx * dx + dy * dy || 1)),
              );
            best = Math.min(best, Math.hypot(ax + t * dx, ay + t * dy));
          }
        });
      },
    );
    return inside ? 0 : best;
  }

  /* Camera for the house photo, inside the app: the Android app ignores "open the camera" on a file button and shows the gallery */
  var hcClose = null; // closes the open house camera
  function houseCam(onUse) {
    if (hcClose) return;
    var box = document.createElement("div"),
      st = null,
      run = 0,
      facing = "environment",
      live = true,
      url = "",
      shot = null;
    box.className = "fc";
    box.setAttribute("role", "dialog");
    box.setAttribute("aria-modal", "true");
    box.setAttribute("aria-label", "House photo");
    box.innerHTML =
      '<div class="fc-h"><div class="t"><i class="bi bi-camera"></i> House photo</div>' +
      '<button type="button" class="ic" id="hcFlip" title="Switch camera" aria-label="Switch camera"><i class="bi bi-arrow-repeat"></i></button>' +
      '<button type="button" class="ic" id="hcX" title="Close" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>' +
      '<div class="fc-b"><video id="hcVid" playsinline muted autoplay style="object-fit:contain"></video><img id="hcImg" alt="Your photo" hidden style="position:absolute;inset:0;width:100%;height:100%;object-fit:contain"><div class="fc-msg" id="hcMsg" hidden></div></div>' +
      '<div class="fc-f" id="hcLive"><div class="fc-hint">Stand back so the whole front of the house is in the picture</div><button type="button" class="fc-shot" id="hcShot" aria-label="Take photo" disabled></button></div>' +
      '<div class="fc-f" id="hcRev" hidden><div class="fc-row"><button type="button" class="btn dark" id="hcAgain"><i class="bi bi-camera"></i> Retake</button><button type="button" class="btn" id="hcUse"><i class="bi bi-check-lg"></i> Use photo</button></div></div>';
    document.body.appendChild(box);
    document.body.style.overflow = "hidden";
    box.addEventListener(
      "touchstart",
      function (e) {
        e.stopPropagation();
      },
      { passive: true },
    ); // no pull to refresh behind the camera
    history.pushState({ hc: 1 }, ""); // phone back button closes the camera

    function msg(icon, text) {
      $("hcMsg").hidden = !text;
      $("hcMsg").innerHTML = text
        ? (icon
            ? '<i class="bi bi-' + icon + '"></i>'
            : '<div class="spin"></div>') +
          "<div>" +
          text +
          "</div>"
        : "";
    }
    function stop() {
      run++;
      if (st) {
        st.getTracks().forEach(function (t) {
          t.stop();
        });
        st = null;
      }
      $("hcVid").srcObject = null;
      $("hcShot").disabled = true;
    }
    function start() {
      stop();
      var my = run,
        v = $("hcVid");
      live = true;
      shot = null;
      if (url) {
        URL.revokeObjectURL(url);
        url = "";
      }
      $("hcImg").hidden = true;
      v.hidden = false;
      $("hcLive").hidden = false;
      $("hcRev").hidden = true;
      $("hcFlip").hidden = false;
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        msg(
          "camera-video-off",
          "This phone cannot open the camera here. Close this and use <b>Choose photo</b>.",
        );
        return;
      }
      msg("", "Starting the camera…");
      navigator.mediaDevices
        .getUserMedia({
          video: {
            facingMode: facing,
            width: { ideal: 1920 },
            height: { ideal: 1080 },
          },
          audio: false,
        })
        .then(function (s) {
          if (my !== run) {
            s.getTracks().forEach(function (t) {
              t.stop();
            });
            return;
          } // closed or switched while starting
          st = s;
          v.srcObject = s;
          return v
            .play()
            .catch(function () {})
            .then(function () {
              if (my === run) {
                msg();
                $("hcShot").disabled = false;
              }
            });
        })
        .catch(function (e) {
          if (my !== run) return;
          msg(
            "camera-video-off",
            /NotAllowed|Permission/i.test(String((e && e.name) || e))
              ? "Camera access is blocked. Allow the camera for this app in your phone settings."
              : "The camera could not start. Close other apps using the camera, then try again.",
          );
        });
    }
    function onHide() {
      if (!live) return;
      if (document.hidden) stop();
      else start();
    }
    function close(fromPop) {
      if (!hcClose) return;
      stop();
      hcClose = null;
      document.removeEventListener("visibilitychange", onHide);
      if (url) URL.revokeObjectURL(url);
      box.remove();
      document.body.style.overflow = "";
      if (!fromPop) {
        ignorePop = true;
        history.back();
      }
    }
    hcClose = close;
    document.addEventListener("visibilitychange", onHide);
    $("hcX").onclick = function () {
      close();
    };
    $("hcFlip").onclick = function () {
      facing = facing === "user" ? "environment" : "user";
      start();
    };
    $("hcAgain").onclick = start;
    $("hcShot").onclick = function () {
      var v = $("hcVid"),
        w = v.videoWidth,
        h = v.videoHeight;
      if (!w || !h) return;
      var k = Math.min(1, 1280 / Math.max(w, h)),
        can = document.createElement("canvas");
      can.width = Math.round(w * k);
      can.height = Math.round(h * k);
      can.getContext("2d").drawImage(v, 0, 0, can.width, can.height);
      this.disabled = true;
      can.toBlob(
        function (b) {
          if (hcClose !== close) return;
          if (!b) {
            $("hcShot").disabled = false;
            toast("The photo could not be taken. Please try again.", true);
            return;
          }
          stop();
          live = false;
          shot = b;
          url = URL.createObjectURL(b);
          $("hcImg").src = url;
          $("hcImg").hidden = false;
          $("hcVid").hidden = true;
          $("hcLive").hidden = true;
          $("hcRev").hidden = false;
          $("hcFlip").hidden = true;
        },
        "image/jpeg",
        0.88,
      );
    };
    $("hcUse").onclick = function () {
      var b = shot;
      if (!b) return;
      close();
      onUse(b);
    };
    start();
  }

  var locCur = null,
    locDraft = {}; // the open house; unsaved work of houses that were left (kept until the app closes)
  function locLeave(to) {
    // runs on every screen change
    var c = locCur;
    if (!c) return;
    locCur = null;
    c.stopGps();
    if (c.map) {
      c.map.remove();
      c.map = null;
    }
    if (!c.dirty) return;
    locDraft[c.id] = {
      ll: c.ll,
      acc: c.acc,
      blob: c.blob,
      removePhoto: c.removePhoto,
    };
    if (to !== "locate/" + c.id)
      toast("Not saved yet. Open this house again to continue.", true);
  }
  function showLocate(id) {
    setTop("House Location", "", true);
    view.innerHTML = loading();
    window.scrollTo(0, 0);
    return get("location", { id: id })
      .then(function (r) {
        locPage(r.house);
      })
      .catch(function (e) {
        view.innerHTML = failBox(e);
        view.querySelector("[data-retry]").onclick = function () {
          showLocate(id);
        };
      });
  }
  function locPage(d) {
    var k = locDraft[d.id] || {},
      watch = null,
      watchT = null,
      saving = false,
      pin = null,
      ring = null,
      area = null;
    var c = (locCur = {
      id: d.id,
      map: null,
      dirty: !!locDraft[d.id],
      ll: k.ll || (d.lat !== null ? [d.lat, d.lng] : null),
      acc: k.acc || 0,
      blob: k.blob || null,
      removePhoto: !!k.removePhoto,
      stopGps: stopGps,
    });
    delete locDraft[d.id];
    setTop("House Location", d.head, true);
    view.innerHTML =
      '<div class="loc">' +
      '<div class="loc-who"><b>' +
      esc(d.head) +
      "</b><span>" +
      esc(d.addr || "—") +
      "</span><span>Household no. " +
      d.id +
      " · " +
      d.members +
      " member" +
      (d.members === 1 ? "" : "s") +
      "</span></div>" +
      '<div class="loc-map" id="locBox"><div id="locMap"><div class="load"><div class="spin"></div></div></div><button type="button" class="loc-lay" id="locLay" hidden><i class="bi bi-globe-asia-australia"></i><span>Satellite</span></button></div>' +
      '<div class="loc-side"><div class="loc-p"><button type="button" class="btn wide" id="locGps"></button><div class="loc-st" id="locSt" role="status"></div><div class="fwarn" id="locHelp" role="alert" hidden></div><div class="fwarn" id="locWarn" hidden></div>' +
      '<label for="locLL" style="display:block;margin:14px 0 5px;font-size:.78rem;color:var(--muted);">Or paste the latitude, longitude</label><div style="display:flex;gap:8px;">' +
      '<input type="text" id="locLL" placeholder="12.03530, 125.43230" autocomplete="off" spellcheck="false" enterkeyhint="go" style="flex:1;min-width:0;height:48px;padding:0 12px;border:1px solid var(--line);border-radius:2px;background:#fff;outline:none;">' +
      '<button type="button" class="btn alt" id="locLLGo">Set pin</button></div></div>' +
      '<div class="sec">House photo</div><div class="loc-p"><div class="loc-pic" id="locPic"></div><div class="loc-2">' +
      '<button type="button" class="btn alt" id="locCam"><i class="bi bi-camera"></i>Take photo</button>' +
      '<label class="btn alt"><i class="bi bi-images"></i>Choose photo<input type="file" accept="image/*" hidden></label></div>' +
      '<button type="button" class="ph-undo danger" id="locPicX"><i class="bi bi-trash3"></i>Remove photo</button></div>' +
      '<div class="loc-end">' +
      (d.lat !== null
        ? '<button type="button" class="btn ghost" id="locDel" aria-label="Remove from the map" title="Remove from the map"><i class="bi bi-trash3"></i></button>'
        : "") +
      '<button type="button" class="btn" id="locSave"><i class="bi bi-check-lg"></i>Save house</button></div></div></div>';

    function status(t) {
      if (locCur === c) $("locSt").textContent = t;
    }
    function touch() {
      c.dirty = true;
      $("locSave").disabled = saving;
    }
    function gpsBtn() {
      $("locGps").innerHTML =
        watch !== null
          ? '<span class="spin"></span>Finding your location… tap to stop'
          : '<i class="bi bi-crosshair"></i>Use my location';
    }
    function said() {
      return c.acc
        ? "Accurate to about " +
            Math.round(c.acc) +
            " m. " +
            (c.acc > 40
              ? "Not close enough: go outside and try again, or drag the pin."
              : "Drag the pin if it is not on the house.")
        : c.ll
          ? "Drag the pin, or tap the map, to move it."
          : "Stand at the house and press the button, or tap the house on the map.";
    }
    // Pin
    function setPin(ll, acc, zoom) {
      c.ll = ll;
      c.acc = acc || 0;
      $("locLL").value = ll[0].toFixed(6) + ", " + ll[1].toFixed(6);
      help("");
      if (!c.map) return;
      if (!pin) {
        pin = L.marker(ll, {
          draggable: true,
          zIndexOffset: 1000,
          icon: L.divIcon({
            className: "",
            html: '<div class="loc-pin"><i class="bi bi-house-door-fill"></i></div>',
            iconSize: [38, 38],
            iconAnchor: [19, 46],
          }),
        }).addTo(c.map);
        pin.on("dragstart", stopGps).on("dragend", function () {
          var p = pin.getLatLng();
          setPin([p.lat, p.lng], 0);
          touch();
        });
      } else pin.setLatLng(ll);
      if (ring) {
        ring.remove();
        ring = null;
      }
      if (c.acc)
        ring = L.circle(ll, {
          radius: c.acc,
          color: "#2631fd",
          weight: 1,
          fillOpacity: 0.12,
          interactive: false,
        }).addTo(c.map);
      if (zoom) c.map.setView(ll, Math.max(c.map.getZoom(), 18));
      status(said());
      far();
    }
    function far() {
      // a house far from its barangay is often a pin made in the office
      var m = area && c.ll ? metersFrom(area.g, c.ll[0], c.ll[1]) : 0,
        w = $("locWarn");
      w.hidden = m < 500;
      if (m >= 500)
        w.innerHTML =
          '<i class="bi bi-exclamation-triangle-fill"></i><span>This pin is about ' +
          (m >= 1000
            ? (m / 1000).toFixed(1) + " km"
            : Math.round(m / 100) * 100 + " m") +
          " outside " +
          esc(d.brgy) +
          ". Check that it is on the right house.</span>";
    }
    // GPS: keeps the most accurate reading for up to 20 seconds. A rough guess (over GPS_MAX) never moves the pin
    var GPS_GOOD = 8,
      GPS_MAX = 150;
    function help(html) {
      var w = $("locHelp");
      w.hidden = !html;
      w.innerHTML = html
        ? '<i class="bi bi-exclamation-triangle-fill"></i><span>' +
          html +
          "</span>"
        : "";
    }
    function stopGps() {
      if (watch === null) return;
      navigator.geolocation.clearWatch(watch);
      watch = null;
      clearTimeout(watchT);
      if (locCur === c) {
        gpsBtn();
        status(said());
      }
    }
    var ALLOW =
        "Open the phone <b>Settings › Apps › this app › Permissions › Location</b>, choose <b>Allow</b> and turn on <b>Use precise location</b>. Then close the app and open it again.",
      OTHER =
        "<br>You can also tap the house on the map, or paste its numbers from Google Maps below.";
    $("locGps").onclick = function () {
      if (watch !== null) {
        stopGps();
        return;
      }
      help("");
      if (!navigator.geolocation) {
        help("This phone cannot give its location here." + OTHER);
        return;
      }
      var best = null,
        my;
      my = watch = navigator.geolocation.watchPosition(
        function (p) {
          if (locCur !== c || watch === null || watch !== my) return;
          var a = p.coords.accuracy || 1,
            first = best === null || best > GPS_MAX;
          if (best !== null && a >= best) return;
          best = a;
          if (a > GPS_MAX) {
            status(
              "Rough location only (about " +
                dist(a) +
                "). Waiting for a better one…",
            );
            return;
          }
          setPin([p.coords.latitude, p.coords.longitude], a, first);
          touch();
          if (a <= GPS_GOOD) stopGps();
        },
        function (e) {
          if (
            locCur !== c ||
            watch === null ||
            watch !== my ||
            (best !== null && e.code !== 1)
          )
            return;
          stopGps();
          if (best !== null && best <= GPS_MAX) return;
          help(
            e.code === 1
              ? "This app is not allowed to use your location. " +
                  ALLOW +
                  "<br>If <b>Location</b> is not in that list, the Android app itself needs the location permission added." +
                  OTHER
              : "Your location was not found. Turn on <b>Location (GPS)</b>, go outside and try again." +
                  OTHER,
          );
        },
        { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 },
      );
      gpsBtn();
      status("Finding your location…");
      watchT = setTimeout(function () {
        stopGps();
        if (locCur !== c) return;
        if (best === null)
          help(
            "The phone did not send a location. Turn on <b>Location (GPS)</b> and go outside. If it still does not work: " +
              ALLOW +
              "<br>If <b>Location</b> is not in that list, the Android app itself needs the location permission added." +
              OTHER,
          );
        else if (best > GPS_MAX)
          help(
            "The phone gave only a rough location, about " +
              dist(best) +
              ", so it was not used. " +
              ALLOW +
              " Try again outside." +
              OTHER,
          );
      }, 22000);
    };
    function dist(m) {
      return m >= 1000
        ? (m / 1000).toFixed(m < 10000 ? 1 : 0) + " km"
        : Math.round(m) + " m";
    }

    // Latitude and longitude, pasted from Google Maps
    function useLL() {
      var ll = readLatLng($("locLL").value.trim());
      if (!ll) {
        toast(
          /goo\.gl/i.test($("locLL").value)
            ? "Short Google Maps links cannot be read. Open the link, then copy the numbers."
            : "Enter the latitude, a comma, then the longitude. Example: 12.0353, 125.4323",
          true,
        );
        return;
      }
      if (ll[0] < 10.4 || ll[0] > 12.9 || ll[1] < 124.6 || ll[1] > 126.3) {
        toast(
          "That place is outside Eastern Samar. Please check the numbers.",
          true,
        );
        return;
      }
      stopGps();
      $("locLL").blur();
      setPin(ll, 0, true);
      touch();
      $("locBox").scrollIntoView({ behavior: "smooth", block: "center" });
    }
    $("locLLGo").onclick = useLL;
    $("locLL").addEventListener("keydown", function (e) {
      if (e.key === "Enter") {
        e.preventDefault();
        useLL();
      }
    });
    if (c.ll)
      $("locLL").value = (+c.ll[0]).toFixed(6) + ", " + (+c.ll[1]).toFixed(6);

    // Photo
    function paintPic() {
      if (c.url) {
        URL.revokeObjectURL(c.url);
        c.url = "";
      }
      var src = c.blob
        ? (c.url = URL.createObjectURL(c.blob))
        : d.photo && !c.removePhoto
          ? housePic(d.id, d.photo)
          : "";
      $("locPic").innerHTML = src
        ? '<img src="' + src + '" alt="Photo of the house">'
        : '<span><i class="bi bi-image"></i>No photo yet</span>';
      $("locPicX").hidden = !src;
    }
    view.querySelectorAll(".loc input[type=file]").forEach(function (el) {
      el.addEventListener("change", function () {
        var f = this.files && this.files[0];
        this.value = "";
        if (!f) return;
        shrinkPhoto(f).then(gotPhoto);
      });
    });
    c.setPhoto = function (b) {
      c.blob = b;
      c.removePhoto = false;
      paintPic();
      touch();
    };
    function gotPhoto(b) {
      // the page may have been reloaded or left while the photo was made
      if (locCur && locCur.id === c.id) locCur.setPhoto(b);
      else if (locDraft[c.id]) {
        locDraft[c.id].blob = b;
        locDraft[c.id].removePhoto = false;
      }
    }
    $("locCam").onclick = function () {
      houseCam(gotPhoto);
    };
    $("locPicX").onclick = function () {
      if (c.blob) c.blob = null;
      else c.removePhoto = true;
      paintPic();
      touch();
    };

    // Save / remove
    function send(what, data, msg) {
      saving = true;
      $("locSave").disabled = true;
      $("locSave").innerHTML = '<span class="spin"></span>Saving…';
      data.token = APK.mapKey;
      data.id = d.id;
      post(MAP_EDITOR + "?api=" + what, data)
        .then(function (r) {
          if (!r.ok)
            throw new Error(r.msg || "Something went wrong. Please try again.");
          LS.location.loaded = false;
          delete locDraft[d.id];
          toast(msg);
          if (locCur !== c) return; // the user already moved on
          c.dirty = false;
          if (history.length > 1) history.back();
          else location.hash = "#location";
        })
        .catch(function (e) {
          toast(
            e instanceof TypeError
              ? "No connection. Nothing was lost: try again when you have signal."
              : e.message,
            true,
          );
          saving = false;
          if (locCur === c) {
            $("locSave").innerHTML = '<i class="bi bi-check-lg"></i>Save house';
            $("locSave").disabled = !c.dirty;
          }
        });
    }
    $("locSave").onclick = function () {
      if (!c.ll) {
        toast("Mark the house on the map first.", true);
        $("locBox").scrollIntoView({ behavior: "smooth", block: "center" });
        return;
      }
      stopGps();
      var data = { lat: c.ll[0], lng: c.ll[1] };
      if (c.blob) data.photo = c.blob;
      else if (c.removePhoto) data.remove_photo = 1;
      send("save_house", data, "House saved.");
    };
    if ($("locDel"))
      $("locDel").onclick = function () {
        openSheet(
          '<i class="bi bi-trash3"></i>Remove from the map',
          '<p style="font-size:.88rem;line-height:1.5;">Remove this house from the map? Its location and photo will be deleted. The household and its members stay.</p>',
          '<button type="button" class="btn ghost" data-close>Cancel</button><button type="button" class="btn" id="locYes"><i class="bi bi-trash3"></i>Remove</button>',
        );
        $("locYes").onclick = function () {
          closeSheet(false, function () {
            if (locCur === c) {
              stopGps();
              send("delete_house", {}, "Removed from the map.");
            }
          });
        };
      };

    gpsBtn();
    paintPic();
    status(said());
    $("locSave").disabled = !c.dirty;
    // A finger on the map moves the map, it does not pull the page to refresh
    $("locBox").addEventListener(
      "touchstart",
      function (e) {
        e.stopPropagation();
      },
      { passive: true },
    );

    function startMap() {
      Promise.all([loadLeaflet(), loadBrgy()])
        .then(function (x) {
          if (locCur !== c) return;
          $("locMap").innerHTML = "";
          var street = L.tileLayer(
            "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
            {
              maxZoom: 20,
              maxNativeZoom: 19,
              attribution: "&copy; OpenStreetMap",
            },
          );
          var sat = L.tileLayer(
            "https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}",
            {
              maxZoom: 20,
              maxNativeZoom: 18,
              attribution: "Powered by Esri | Maxar, Earthstar Geographics",
            },
          );
          var map = (c.map = L.map("locMap", {
              layers: [street],
              maxZoom: 20,
            })),
            f = findBrgy(x[1], d.town, d.brgy);
          map.attributionControl.setPrefix(false);
          area = f.brgy;
          if (area)
            L.geoJSON(area.g, {
              interactive: false,
              style: { color: "#2631fd", weight: 2, fillOpacity: 0.05 },
            }).addTo(map);
          var see = L.latLngBounds([]);
          (area ? [area] : f.town).forEach(function (p) {
            see.extend(L.geoJSON(p.g).getBounds());
          });
          if (c.ll) {
            map.setView(c.ll, 18);
            setPin(c.ll, c.acc);
          } else if (see.isValid())
            map.fitBounds(see, { padding: [10, 10], maxZoom: 17 });
          else map.setView([11.65, 125.4], 9);
          map.on("click", function (e) {
            stopGps();
            setPin([e.latlng.lat, e.latlng.lng], 0);
            touch();
          });
          $("locLay").hidden = false;
          $("locLay").onclick = function () {
            var on = map.hasLayer(sat);
            map.removeLayer(on ? sat : street);
            map.addLayer(on ? street : sat);
            this.querySelector("span").textContent = on
              ? "Satellite"
              : "Street";
          };
          if (window.ResizeObserver)
            new ResizeObserver(function () {
              if (c.map) c.map.invalidateSize();
            }).observe($("locMap"));
        })
        .catch(function (e) {
          if (locCur !== c) return;
          $("locMap").innerHTML = failBox(e);
          $("locMap").querySelector("[data-retry]").onclick = function () {
            $("locMap").innerHTML = loading();
            startMap();
          };
        });
    }
    startMap();
  }

  /* ── Connection ──────────────────────────────────────────────────────── */
  function net() {
    $("offline").hidden = navigator.onLine;
  }
  window.addEventListener("online", function () {
    net();
    toast("Back online.");
  });
  window.addEventListener("offline", net);
  net();

  /* ── Keep the session alive while the app is open ────────────────────── */
  setInterval(
    function () {
      if (navigator.onLine && document.visibilityState === "visible")
        fetch(API + "ping", { credentials: "same-origin" }).catch(
          function () {},
        );
    },
    10 * 60 * 1000,
  );

  route();
  loadMeta().catch(function () {});
  checkNews().then(newsLoop);
})();
