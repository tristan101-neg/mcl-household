(function(){
  "use strict";

  const API = "api/api.php";
  const AUTH = "api/auth.php";

const state = { user: null, projects: [], billings: [], expenses: [], minMarginPct: 25, csrfToken: null };

  const $ = (sel, root) => (root || document).querySelector(sel);
  const $all = (sel, root) => Array.from((root || document).querySelectorAll(sel));
  const fmt = (n) => "₱" + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const fmtDate = (d) => { if(!d) return "—"; const dt = new Date(d + "T00:00:00"); return dt.toLocaleDateString(undefined, { month:"short", day:"numeric", year:"numeric" }); };

  function parseAmt(v){
    if(typeof v === "number") return v;
    const cleaned = String(v || "").replace(/,/g, "").trim();
    const n = parseFloat(cleaned);
    return isNaN(n) ? 0 : n;
  }

  function formatMoney(n){
    return Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function attachAmountFormatting(el){
    if(!el || el.dataset.amountFormatted === "true") return;
    el.dataset.amountFormatted = "true";
    el.addEventListener("input", function(){
      const cursorFromEnd = this.value.length - (this.selectionStart === null ? this.value.length : this.selectionStart);
      let raw = this.value.replace(/[^\d.]/g, "");
      const firstDot = raw.indexOf(".");
      if(firstDot !== -1){
        raw = raw.slice(0, firstDot + 1) + raw.slice(firstDot + 1).replace(/\./g, "");
      }
      let [intPart, decPart] = raw.split(".");
      intPart = (intPart || "").replace(/^0+(?=\d)/, "");
      const grouped = intPart ? Number(intPart).toLocaleString("en-US") : intPart;
      this.value = decPart !== undefined ? `${grouped}.${decPart}` : grouped;
      const newPos = Math.max(0, this.value.length - cursorFromEnd);
      this.setSelectionRange(newPos, newPos);
    });
    el.addEventListener("blur", function(){
      if(this.value.trim() === "") return;
      this.value = formatMoney(parseAmt(this.value));
    });
  }

  const projectName = (id) => { const p = state.projects.find(p => p && p.id === id); return p ? p.title : "Unknown project"; };
  function escapeHtml(str){ return String(str || "").replace(/[&<>"']/g, m => ({ "&":"&amp;", "<":"&lt;", ">":"&gt;", '"':"&quot;", "'":"&#39;" }[m])); }

  function expenseLabel(x){
    if(!x) return "(no description)";
    const desc = (x.desc || "").trim();
    if(desc) return desc;
    const qty = x.qty || 0;
    const unit = (x.unit || "").trim();
    if(qty || unit){
      return (qty ? Number(qty).toLocaleString(undefined,{maximumFractionDigits:2}) : "") + (unit ? " " + unit : "");
    }
    if(x.remarks) return x.remarks;
    return "(no description)";
  }

  const GLOBAL_LOADING_DELAY_MS = 400;
  let activeRequestCount = 0;
  let globalLoadingTimer = null;

  function showGlobalLoadingBar(){
    const bar = $("#global-loading-bar");
    if(!bar) return;
    bar.classList.remove("done");
    void bar.offsetWidth;
    bar.classList.add("active");
  }
  function hideGlobalLoadingBar(){
    const bar = $("#global-loading-bar");
    if(!bar) return;
    bar.classList.remove("active");
    bar.classList.add("done");
    setTimeout(() => { if(activeRequestCount === 0) bar.classList.remove("done"); }, 400);
  }
  function beginGlobalLoading(){
    activeRequestCount++;
    if(activeRequestCount === 1){
      clearTimeout(globalLoadingTimer);
      globalLoadingTimer = setTimeout(showGlobalLoadingBar, GLOBAL_LOADING_DELAY_MS);
    }
  }
  function endGlobalLoading(){
    activeRequestCount = Math.max(0, activeRequestCount - 1);
    if(activeRequestCount === 0){
      clearTimeout(globalLoadingTimer);
      hideGlobalLoadingBar();
    }
  }

  async function api(resource, action, payload, method, extraParams){
    method = method || (payload ? "POST" : "GET");
    let url = `${API}?resource=${encodeURIComponent(resource)}&action=${encodeURIComponent(action)}`;
    if(extraParams){
      for(const k in extraParams){
        url += `&${encodeURIComponent(k)}=${encodeURIComponent(extraParams[k])}`;
      }
    }
    const opts = { method, credentials: "same-origin", headers: {} };
    if(payload){ opts.headers["Content-Type"] = "application/json"; opts.body = JSON.stringify(payload); }
    if(method === "POST" && state.csrfToken){ opts.headers["X-CSRF-Token"] = state.csrfToken; }
    beginGlobalLoading();
    try {
      const res = await fetch(url, opts);
      let data;
      try { data = await res.json(); } catch(e){ data = null; }
      if(!res.ok){ throw new Error((data && data.error) || ("Request failed (" + res.status + ")")); }
      return data;
    } finally {
      endGlobalLoading();
    }
  }

  async function authApi(action, payload){
      const requestData = { action, ...payload };
      beginGlobalLoading();
      try {
        const res = await fetch(AUTH, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(requestData)
        });
        const text = await res.text();
        let data = {};
        try { data = JSON.parse(text); } catch (e) { throw new Error("Invalid JSON returned from auth.php"); }
        if (!res.ok) { throw new Error(data.error || ("Request failed (" + res.status + ")")); }
        return data;
      } finally {
        endGlobalLoading();
      }
  }

  function openModal(id){
    const el = document.getElementById(id);
    if(!el) return;
    el.classList.add("active");
    document.body.style.overflow = "hidden";
  }
  function closeModal(id){
    const el = document.getElementById(id);
    if(!el) return;
    el.classList.remove("active");
    if(!document.querySelector(".modal-overlay.active")) document.body.style.overflow = "";
  }

  document.addEventListener("click", function(e){
    const closeBtn = e.target.closest("[data-modal-close]");
    const overlay = closeBtn ? closeBtn.closest(".modal-overlay") : (e.target.classList && e.target.classList.contains("modal-overlay") ? e.target : null);
    if(!overlay) return;
    if(overlay.id === "billing-modal" && editingBillingId !== null){ exitBillingEditMode(); }
    else if(overlay.id === "expense-modal" && editingExpenseId !== null){ exitExpenseEditMode(); }
    else if(overlay.id === "project-modal" && editingProjectId !== null){ exitProjectEditMode(); }
    else { closeModal(overlay.id); }
  });

  function toast(msg, isError){
    let el = $("#toast");
    if(!el){
      el = document.createElement("div");
      el.id = "toast";
      el.style.cssText = "position:fixed;bottom:22px;left:50%;transform:translateX(-50%);padding:11px 18px;border-radius:8px;font-size:13.5px;z-index:999;border:1px solid var(--line);box-shadow:0 8px 24px rgba(11,42,74,0.18);font-weight:500;";
      document.body.appendChild(el);
    }
    el.textContent = msg;
    el.style.background = isError ? "#FBEBE9" : "#EAF6EF";
    el.style.color = isError ? "#B23B2F" : "#166B48";
    el.style.borderColor = isError ? "#F3C6BE" : "#BEE6D2";
    el.style.display = "block";
    clearTimeout(el._t);
    el._t = setTimeout(() => { el.style.display = "none"; }, 3200);
  }

  function mapProject(r){
    if(!r) return null;
    if(Array.isArray(r)) r = r[0];
    if(!r) return null;
    return {
      id: +r.id || 0,
      projectCode: r.project_code || r.projectCode || "",
      title: r.title || "",
      location: r.location || "",
      contractor: r.contractor || "",
      contractAmount: parseFloat(r.contract_amount !== undefined ? r.contract_amount : r.contractAmount) || 0,
      targetMarginPct: (r.target_margin_pct !== null && r.target_margin_pct !== undefined && r.target_margin_pct !== "") ? parseFloat(r.target_margin_pct) : ((r.targetMarginPct !== null && r.targetMarginPct !== undefined) ? parseFloat(r.targetMarginPct) : 20)
    };
  }

  function mapBilling(r){
    if(!r) return null;
    if(Array.isArray(r)) r = r[0];
    if(!r) return null;
    const id = parseInt(r.id, 10);
    const projectId = parseInt(r.project_id !== undefined ? r.project_id : r.projectId, 10);
    return {
      id: isNaN(id) ? 0 : id,
      projectId: isNaN(projectId) ? 0 : projectId,
      billingName: r.billing_name || r.billingName || "",
      projectTitle: r.project_title || r.projectTitle || "",
      scopeOfWork: r.scope_of_work || r.scopeOfWork || "",
      billingNumber: r.billing_number || r.billingNumber || "",
      billingDate: r.billing_date || r.billingDate || "",
      accomplishment: parseFloat(r.accomplishment) || 0,
      net: parseFloat(r.net) || 0,
      collectionDate: r.collection_date || r.collectionDate || ""
    };
  }

  function mapExpense(r){
    if(!r) return null;
    if(Array.isArray(r)) r = r[0];
    if(!r) return null;
    const billingIdRaw = (r.billing_id !== undefined) ? r.billing_id : r.billingId;
    const qty = parseFloat(r.qty) || 0;
    const unitCost = parseFloat(r.unit_cost !== undefined ? r.unit_cost : r.unitCost) || 0;
    const matCost = parseFloat(r.material_cost !== undefined ? r.material_cost : r.materialCost) || (qty * unitCost);
    const laborPct = parseFloat(r.labor_pct !== undefined ? r.labor_pct : r.laborPct) || 0;
    const equipCost = parseFloat(r.equipment_cost !== undefined ? r.equipment_cost : r.equipmentCost) || 0;
    const labCost = parseFloat(r.labor_cost !== undefined ? r.labor_cost : r.laborCost) || (matCost * (laborPct / 100));
    const totCost = parseFloat(r.total_cost !== undefined ? r.total_cost : r.totalCost) || (matCost + labCost + equipCost);

    return {
      id: +r.id || 0,
      projectId: +(r.project_id !== undefined ? r.project_id : r.projectId) || 0,
      billingId: (billingIdRaw === null || billingIdRaw === undefined || billingIdRaw === "") ? null : +billingIdRaw,
      date: r.expense_date || r.date || "",
      desc: r.description || r.desc || "",
      scopeOfWork: r.scope_of_work || r.scopeOfWork || "",
      unit: r.unit || "",
      qty: qty,
      unitCost: unitCost,
      materialCost: matCost,
      laborPct: laborPct,
      equipmentCost: equipCost,
      laborCost: labCost,
      totalCost: totCost,
      remarks: r.remarks || "",
      receiptUrl: r.receipt_path || r.receiptUrl || null
    };
  }

  function cashOut(x){
    if(!x) return 0;
    if(x.totalCost !== undefined && x.totalCost !== null && !isNaN(x.totalCost) && x.totalCost > 0) return x.totalCost;
    const mat = (x.qty || 0) * (x.unitCost || 0);
    const lab = mat * ((x.laborPct || 0) / 100);
    const eq = x.equipmentCost || 0;
    return mat + lab + eq;
  }

  function localTodayStr(){
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0,10);
  }

  function isCollected(b){
    if(!b || !b.collectionDate) return false;
    return b.collectionDate <= localTodayStr();
  }

  function isExpenseBilled(x){
    return !!(x && x.billingId && state.billings.some(b => b && b.id === x.billingId));
  }

  function projectUnbilled(pid){
    return state.expenses
      .filter(x => x && x.projectId === pid && !isExpenseBilled(x))
      .reduce((s,x) => s + cashOut(x), 0);
  }

  // Total Cost Disbursement = every peso actually spent on the project so far,
  // whether or not it has been attached to a billing yet. Billing linkage only
  // affects invoicing/collection tracking (see projectUnbilled), not whether
  // the money left your pocket. Previously this only summed expenses already
  // tied to a billing, so freshly-added items (billingId still null) showed
  // up as $0 disbursement on the Reports page and Report Designer even
  // though the expense data existed.
  function projectCashOut(pid){
    return state.expenses
      .filter(x => x && x.projectId === pid)
      .reduce((s,x) => s + cashOut(x), 0);
  }
  function projectCashIn(pid){ return state.billings.filter(b => b && b.projectId === pid && isCollected(b)).reduce((s,b) => s + (b.net || 0), 0); }

  function projectBillingsSorted(pid){
    return state.billings.filter(b => b && b.projectId === pid).sort((a,b) => {
      const d = (a.billingDate || "").localeCompare(b.billingDate || "");
      if(d !== 0) return d;
      return a.id - b.id;
    });
  }
  function billingSeq(b){
    if(!b) return "00";
    const list = projectBillingsSorted(b.projectId);
    const idx = list.findIndex(x => x && x.id === b.id);
    if(idx === -1) return "00";
    return String(idx + 1).padStart(2, "0");
  }

  function profitStatus(p){
    if(!p) return { out: 0, contract: 0, projectedProfit: 0, marginPct: null, status: "unknown", target: 20 };
    const out = projectCashOut(p.id);
    const contract = p.contractAmount || 0;
    const projectedProfit = contract - out;
    const marginPct = contract > 0 ? (projectedProfit / contract * 100) : null;
    const target = (p.targetMarginPct !== null && p.targetMarginPct !== undefined) ? p.targetMarginPct : 20;
    let status = "unknown";
    if(marginPct !== null){
      if(marginPct < 0) status = "critical";
      else if(marginPct <= target) status = "warning";
      else status = "healthy";
    }
    return { out, contract, projectedProfit, marginPct, status, target };
  }

  function daysOutstanding(dateStr){
    if(!dateStr) return 0;
    const billed = new Date(dateStr + "T00:00:00");
    const now = new Date();
    return Math.max(0, Math.floor((now - billed) / 86400000));
  }
  function agingBucket(days){
    if(days <= 30) return "0-30";
    if(days <= 60) return "31-60";
    if(days <= 90) return "61-90";
    return "90+";
  }

  function outstandingBillings(){
    return state.billings
      .filter(b => b && !isCollected(b))
      .map(b => {
        const days = daysOutstanding(b.billingDate);
        return Object.assign({}, b, { days, bucket: agingBucket(days) });
      })
      .sort((a,b) => b.days - a.days);
  }

  let isLoggingIn = false;
  async function doLogin() {
    if (isLoggingIn) return;
    const userEl = $("#login-user");
    const passEl = $("#login-pass");
    const errEl = $("#login-error");
    if (!userEl || !passEl) return;
    const user = userEl.value.trim();
    const pass = passEl.value.trim();
    if (errEl) errEl.style.display = "none";
    if (!user || !pass) {
        if (errEl) { errEl.textContent = "Enter username and password."; errEl.style.display = "block"; }
        return;
    }
    isLoggingIn = true;
    try {
        const res = await authApi("login", { username: user, password: pass });
        if (!res || !res.ok) throw new Error(res?.error || "Login failed.");
        state.user = res.user;
        state.csrfToken = res.csrf || null;
        if ($("#current-user")) $("#current-user").textContent = res.user;
        $("#login-screen").classList.remove("active");
        $("#main-app").classList.add("active");
        await loadAll();
    } catch (e) {
        if (errEl) { errEl.textContent = e.message || "Sign in failed."; errEl.style.display = "block"; }
    } finally { isLoggingIn = false; }
  }

  $all(".amount-input").forEach(attachAmountFormatting);

  if ($("#login-submit")) $("#login-submit").addEventListener("click", doLogin);
  if ($("#login-form")) $("#login-form").addEventListener("submit", function (e) { e.preventDefault(); doLogin(); });

  const passToggle = $("#login-pass-toggle");
  const passInput = $("#login-pass");

  if (passToggle && passInput) {
    passToggle.addEventListener("click", function () {
      const isPassword = passInput.getAttribute("type") === "password";
      passInput.setAttribute("type", isPassword ? "text" : "password");
      passToggle.setAttribute("aria-pressed", !isPassword);
      
      const eyeSvg = $("#login-pass-eye");
      if (eyeSvg) {
        if (isPassword) {
          eyeSvg.innerHTML = `
            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
            <line x1="1" y1="1" x2="23" y2="23"></line>
          `;
        } else {
          eyeSvg.innerHTML = `
            <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7Z"></path>
            <circle cx="12" cy="12" r="3"></circle>
          `;
        }
      }
    });
  }

  $all(".nav-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
          const target = btn.getAttribute("data-page");
          if (!target) return;
          $all(".nav-btn").forEach(b => b.classList.remove("active"));
          btn.classList.add("active");
          $all(".page").forEach(p => p.classList.remove("active"));
          const targetPage = $("#page-" + target);
          if (targetPage) targetPage.classList.add("active");

          if (target === "dashboard") { renderDashChart(); renderBudgetProfitChart(); }
          if (target === "reports") renderReportCharts();
          if (target === "ar") renderARChart();

          if ($("#main-app")) $("#main-app").classList.remove("mobile-nav-open");
      });
  });

  // Mobile off-canvas nav: hamburger opens the sidebar drawer, tapping the
  // backdrop (or picking a page, above) closes it again.
  if ($("#mobile-nav-toggle")) $("#mobile-nav-toggle").addEventListener("click", () => {
    if ($("#main-app")) $("#main-app").classList.toggle("mobile-nav-open");
  });
  if ($("#mobile-nav-backdrop")) $("#mobile-nav-backdrop").addEventListener("click", () => {
    if ($("#main-app")) $("#main-app").classList.remove("mobile-nav-open");
  });

  if ($("#logout-btn")) {
    $("#logout-btn").addEventListener("click", async function () {
        try { await authApi("logout", {}); } catch (e) {}
        state.user = null; state.projects = []; state.billings = []; state.expenses = [];
        $("#main-app").classList.remove("active");
        $("#login-screen").classList.add("active");
    });
  }

  function applySheetExpandLabels(){
    const expanded = $("#main-app") && $("#main-app").classList.contains("sheet-expanded");
    $all(".sheet-expand-btn").forEach(function(btn){
      const icon = btn.querySelector(".expand-icon");
      if (icon) icon.textContent = expanded ? "⤡" : "⤢";
      btn.title = expanded ? "Collapse sheet, show sidebar" : "Expand sheet, hide sidebar";
    });
  }
  $all("[data-expand-toggle]").forEach(function(btn){
    btn.addEventListener("click", function(){
      if (!$("#main-app")) return;
      $("#main-app").classList.toggle("sheet-expanded");
      applySheetExpandLabels();
    });
  });
  applySheetExpandLabels();

  function applyChartDefaults(){
    if (!window.Chart) return;
    const isDark = document.documentElement.getAttribute("data-theme") === "dark";
    Chart.defaults.color = isDark ? "#AEC2DA" : "#64748B";
    Chart.defaults.borderColor = isDark ? "#334155" : "#DDE3ED";
  }
  function applyThemeToggleLabel(){
    const isDark = document.documentElement.getAttribute("data-theme") === "dark";
    if ($("#theme-toggle-icon")) $("#theme-toggle-icon").textContent = isDark ? "☀️" : "🌙";
    if ($("#theme-toggle-label")) $("#theme-toggle-label").textContent = isDark ? "Light mode" : "Dark mode";
  }
  applyChartDefaults();
  applyThemeToggleLabel();
  if ($("#theme-toggle")) {
    $("#theme-toggle").addEventListener("click", function(){
      const isDark = document.documentElement.getAttribute("data-theme") === "dark";
      if (isDark) {
        document.documentElement.removeAttribute("data-theme");
        try { localStorage.setItem("ledger-theme", "light"); } catch(e) {}
      } else {
        document.documentElement.setAttribute("data-theme", "dark");
        try { localStorage.setItem("ledger-theme", "dark"); } catch(e) {}
      }
      applyThemeToggleLabel();
      applyChartDefaults();
      refreshVisibleCharts();
    });
  }

  function refreshProjectSelects(){
    const billingProj = $("#billing-project");
    const expenseProj = $("#expense-project");
    [billingProj, expenseProj].forEach(sel => {
      if(!sel) return;
      sel.innerHTML = "";
      if(state.projects.length === 0){ sel.innerHTML = '<option value="">Add a project first</option>'; return; }
      // A blank placeholder as the first option matters here: without it, the
      // <select> has no neutral state, so form.reset() (called every time the
      // modal opens fresh) falls back to selecting the first project in the
      // list automatically — silently "choosing" a project the person never
      // picked.
      const placeholder = document.createElement("option");
      placeholder.value = "";
      placeholder.textContent = "Select a project…";
      sel.appendChild(placeholder);
      state.projects.forEach(p => {
        if(!p) return;
        const opt = document.createElement("option");
        opt.value = p.id; opt.textContent = p.title;
        sel.appendChild(opt);
      });
    });
    refreshLedgerProjectFilter();
    refreshBillingProjectFilter();
  }

  function refreshLedgerProjectFilter(){
    const sel = $("#ledger-project-filter");
    if(!sel) return;
    const prevValue = sel.value;
    sel.innerHTML = '<option value="">All projects</option>';
    state.projects.filter(Boolean).forEach(p => {
      const opt = document.createElement("option");
      opt.value = p.id; opt.textContent = p.title;
      sel.appendChild(opt);
    });
    if (prevValue && state.projects.some(p => p && String(p.id) === prevValue)) {
      sel.value = prevValue;
    }
    refreshLedgerBillingFilter();
  }
  if ($("#ledger-project-filter")) $("#ledger-project-filter").addEventListener("change", () => {
    refreshLedgerBillingFilter();
    ledgerPage = 1;
    renderExpenses();
  });

  function refreshLedgerBillingFilter(){
    const sel = $("#ledger-billing-filter");
    if(!sel) return;
    if (!sel.dataset.built) {
      sel.innerHTML = '<option value="">All</option><option value="billed">Billed</option><option value="unbilled">Unbilled</option>';
      sel.dataset.built = "true";
    }
  }
  if ($("#ledger-billing-filter")) $("#ledger-billing-filter").addEventListener("change", () => {
    ledgerPage = 1;
    renderExpenses();
  });

  // Live search over the expense/ledger sheet (item description, remarks,
  // unit). Debounced so fast typing doesn't re-render the whole table on
  // every keystroke.
  if ($("#ledger-search")) {
    let searchDebounce = null;
    $("#ledger-search").addEventListener("input", () => {
      clearTimeout(searchDebounce);
      searchDebounce = setTimeout(() => { ledgerPage = 1; renderExpenses(); }, 150);
    });
  }
  if ($("#ledger-dupes-toggle")) $("#ledger-dupes-toggle").addEventListener("click", (e) => {
    e.target.dataset.active = e.target.dataset.active === "true" ? "false" : "true";
    ledgerPage = 1;
    renderExpenses();
  });
  if ($("#ledger-pager-prev")) $("#ledger-pager-prev").addEventListener("click", () => {
    ledgerPage -= 1;
    renderExpenses();
  });
  if ($("#ledger-pager-next")) $("#ledger-pager-next").addEventListener("click", () => {
    ledgerPage += 1;
    renderExpenses();
  });

  function refreshBillingProjectFilter(){
    const sel = $("#billing-project-filter");
    if(!sel) return;
    const prevValue = sel.value;
    sel.innerHTML = '<option value="">All projects</option>';
    state.projects.filter(Boolean).forEach(p => {
      const opt = document.createElement("option");
      opt.value = p.id; opt.textContent = p.title;
      sel.appendChild(opt);
    });
    if (prevValue && state.projects.some(p => p && String(p.id) === prevValue)) {
      sel.value = prevValue;
    }
  }
  if ($("#billing-project-filter")) $("#billing-project-filter").addEventListener("change", renderBilling);

  // Opens the expense modal with a project pre-selected — used by the "+ Item"
  // shortcut on each project row.
  function openExpenseModalForProject(pid){
    exitExpenseEditMode();
    openModal("expense-modal");
    if ($("#expense-project")) $("#expense-project").value = pid;
  }

  let editingProjectId = null;
  function startEditProject(id){
    const p = state.projects.find(item => item && item.id === id);
    if(!p) return;
    editingProjectId = id;
    if($("#proj-title")) $("#proj-title").value = p.title || "";
    if($("#proj-idno")) $("#proj-idno").value = p.projectCode || "";
    if($("#proj-location")) $("#proj-location").value = p.location || "";
    if($("#proj-contractor")) $("#proj-contractor").value = p.contractor || "";
    if($("#proj-amount")) $("#proj-amount").value = formatMoney(p.contractAmount || 0);
    if($("#proj-margin")) $("#proj-margin").value = p.targetMarginPct !== undefined ? p.targetMarginPct : 20;

    if($("#project-form-title")) $("#project-form-title").textContent = "Edit Project";
    if($("#project-submit")) $("#project-submit").textContent = "Update Project";
    openModal("project-modal");
  }

  function exitProjectEditMode(){
    editingProjectId = null;
    if($("#project-form-title")) $("#project-form-title").textContent = "Add project";
    if($("#project-submit")) $("#project-submit").textContent = "Add project";
    if ($("#project-form")) $("#project-form").reset();
    closeModal("project-modal");
  }

  async function doAddProject(){
    const titleEl = $("#proj-title");
    if(!titleEl || !titleEl.value.trim()) return;
    const payload = {
      title: titleEl.value.trim(),
      project_code: $("#proj-idno") ? $("#proj-idno").value.trim() : "",
      location: $("#proj-location") ? $("#proj-location").value.trim() : "",
      contractor: $("#proj-contractor") ? $("#proj-contractor").value.trim() : "",
      contract_amount: parseAmt($("#proj-amount") ? $("#proj-amount").value : 0),
      target_margin_pct: parseFloat($("#proj-margin")?.value) || 20
    };
    try {
      if(editingProjectId !== null){
        const res = await api("projects", "edit", Object.assign({ id: editingProjectId }, payload));
        const updated = mapProject(Object.assign({}, payload, Array.isArray(res)?res[0]:res, { id: editingProjectId }));
        state.projects = state.projects.map(p => p && p.id === updated.id ? updated : p);
        exitProjectEditMode();
      } else {
        const res = await api("projects", "add", payload);
        const newProj = mapProject(Object.assign({}, payload, Array.isArray(res)?res[0]:res));
        if(newProj) state.projects.unshift(newProj);
        exitProjectEditMode();
      }
      renderAll();
      toast("Project saved.");
    } catch(e){ toast(e.message, true); }
  }

  if($("#project-submit")) $("#project-submit").addEventListener("click", doAddProject);
  if($("#open-project-modal")) $("#open-project-modal").addEventListener("click", () => {
    exitProjectEditMode();
    openModal("project-modal");
  });

  let editingBillingId = null;
  function startEditBilling(id){
    const b = state.billings.find(item => item && item.id === id);
    if(!b) return;
    editingBillingId = id;
    if($("#billing-project")) $("#billing-project").value = b.projectId;
    if($("#billing-name")) $("#billing-name").value = b.billingName || "";
    if($("#billing-number")) $("#billing-number").value = b.billingNumber || "";
    if($("#billing-date")) $("#billing-date").value = b.billingDate || "";
    if($("#billing-accomplishment")) $("#billing-accomplishment").value = b.accomplishment || "";
    if($("#billing-net")) $("#billing-net").value = formatMoney(b.net || 0);
    if($("#billing-collection")) $("#billing-collection").value = b.collectionDate || "";

    billingItemSelection = new Set(state.expenses.filter(x => x && x.billingId === id).map(x => x.id));
    refreshBillingItemsChecklist();
    updateBillingProfitInfo();

    if($("#billing-form-title")) $("#billing-form-title").textContent = "Edit Billing";
    if($("#billing-submit")) $("#billing-submit").textContent = "Update Billing";
    if($("#billing-cancel-edit")) $("#billing-cancel-edit").style.display = "inline-block";
    openModal("billing-modal");
  }

  function exitBillingEditMode(){
    editingBillingId = null;
    billingItemSelection = new Set();
    if($("#billing-form-title")) $("#billing-form-title").textContent = "Record billing";
    if($("#billing-submit")) $("#billing-submit").textContent = "Record billing";
    if($("#billing-cancel-edit")) $("#billing-cancel-edit").style.display = "none";
    if ($("#billing-form")) $("#billing-form").reset();
    if ($("#billing-net-hint")) { $("#billing-net-hint").style.display = "none"; $("#billing-net-hint").innerHTML = ""; }
    closeModal("billing-modal");
  }

  if($("#billing-cancel-edit")) $("#billing-cancel-edit").addEventListener("click", exitBillingEditMode);

  // Read-only profit/margin readout for the billing modal. Replaces the old
  // "suggested amount" that silently wrote into Total Amount — this only
  // ever displays numbers, never sets the field. Shows how much is left to
  // bill on the contract and, from that, how much profit/margin is still on
  // the table after costs.
  function updateBillingProfitInfo(){
    const hint = $("#billing-net-hint");
    if (!hint) return;

    const pid = parseInt($("#billing-project")?.value, 10);
    const p = state.projects.find(x => x && x.id === pid);
    if (!p) { hint.style.display = "none"; hint.innerHTML = ""; return; }

    const alreadyBilled = state.billings
      .filter(b => b && b.projectId === pid && b.id !== editingBillingId)
      .reduce((s,b) => s + (b.net || 0), 0);
    const remainingToBill = Math.max(0, (p.contractAmount || 0) - alreadyBilled);
    const remainingPct = p.contractAmount > 0 ? (remainingToBill / p.contractAmount * 100) : null;

    // Cost basis: whatever items are checked for this billing, if any —
    // otherwise fall back to the project's total unbilled expenses so the
    // number still means something before items are picked.
    const selectedCost = state.expenses
      .filter(x => x && x.projectId === pid && billingItemSelection.has(x.id))
      .reduce((s,x) => s + cashOut(x), 0);
    const costBasis = billingItemSelection.size > 0 ? selectedCost : projectUnbilled(pid);

    const entered = parseAmt($("#billing-net")?.value || 0);
    const basisAmount = entered > 0 ? entered : remainingToBill;
    const profit = basisAmount - costBasis;
    const margin = basisAmount > 0 ? (profit / basisAmount * 100) : null;

    const remainingLine = `${fmt(remainingToBill)} left to bill on this contract` + (remainingPct !== null ? ` (${remainingPct.toFixed(1)}% remaining)` : "");
    const profitLabel = entered > 0 ? "At this amount" : "If you bill the full remaining balance";
    const profitLine = `${profitLabel}: ${fmt(profit)} profit` + (margin !== null ? ` (${margin.toFixed(1)}% margin)` : "") + ` after ${fmt(costBasis)} in costs`;

    hint.style.display = "block";
    hint.innerHTML = `${escapeHtml(remainingLine)}<br>${escapeHtml(profitLine)}`;
  }
  if ($("#billing-project")) $("#billing-project").addEventListener("change", updateBillingProfitInfo);
  if ($("#billing-net")) $("#billing-net").addEventListener("input", updateBillingProfitInfo);

  // Shows the selected project's expense items as checkboxes so the client
  // can pick exactly which items this billing covers. Checking an item
  // that's currently on a different billing will move it to this one.
  function refreshBillingItemsChecklist(){
    const wrap = $("#billing-items-checklist");
    const hint = $("#billing-items-hint");
    if(!wrap) return;
    const pid = parseInt($("#billing-project")?.value, 10);

    if(!pid){
      wrap.innerHTML = '<div style="color:var(--muted); font-size:12.5px; padding:10px 6px;">Pick a project first.</div>';
      if (hint) hint.textContent = "";
      updateBillingItemsSummary();
      return;
    }

    // Not-yet-billed items surface first (so the client sees what's still
    // available to add), then items already on this billing being edited,
    // then items already billed elsewhere — newest first within each group.
    const billedRank = x => {
      if (!x.billingId) return 0;
      if (x.billingId === editingBillingId) return 1;
      return 2;
    };
    const items = state.expenses
      .filter(x => x && x.projectId === pid)
      .sort((a,b) => {
        const r = billedRank(a) - billedRank(b);
        if (r !== 0) return r;
        return (b.date || "").localeCompare(a.date || "");
      });

    if(items.length === 0){
      wrap.innerHTML = '<div style="color:var(--muted); font-size:12.5px; padding:10px 6px;">No expense items logged for this project yet.</div>';
      if (hint) hint.textContent = "";
      updateBillingItemsSummary();
      return;
    }

    wrap.innerHTML = items.map(x => {
      const checked = billingItemSelection.has(x.id);
      const elsewhere = (x.billingId && x.billingId !== editingBillingId)
        ? state.billings.find(b => b && b.id === x.billingId)
        : null;
      const onThisBilling = x.billingId && x.billingId === editingBillingId;

      let tag = "";
      let elsewhereAttr = "";
      if (elsewhere) {
        const label = `Billing ${billingSeq(elsewhere)}${elsewhere.billingName ? " (" + elsewhere.billingName + ")" : ""}`;
        tag = `<span class="billing-item-tag hazard">⚠ Already billed — ${escapeHtml(label)}</span>`;
        elsewhereAttr = ` data-elsewhere="${escapeHtml(label)}"`;
      } else if (onThisBilling) {
        tag = `<span class="billing-item-tag included">On this billing</span>`;
      } else {
        tag = `<span class="billing-item-tag unbilled">Not yet billed</span>`;
      }

      return `
        <label class="billing-item-row${checked ? " checked" : ""}${elsewhere ? " hazard" : ""}">
          <input type="checkbox" data-billing-item="${x.id}"${elsewhereAttr} ${checked ? "checked" : ""}>
          <span class="bi-main">
            <span class="bi-desc">${escapeHtml(expenseLabel(x))}</span>
            <span class="bi-meta">${x.date ? fmtDate(x.date) : "—"}${tag}</span>
          </span>
          <span class="bi-amount">${fmt(cashOut(x))}</span>
        </label>
      `;
    }).join("");

    if (hint) hint.textContent = "Checking an item already on another billing will move it to this one.";
    updateBillingItemsSummary();
  }

  // Live "N selected · ₱total" readout above the checklist, plus the
  // Select all / Clear buttons — kept in its own function so a single
  // checkbox toggle can refresh it without re-rendering the whole list.
  function updateBillingItemsSummary(){
    const summary = $("#billing-items-summary");
    if(summary){
      const pid = parseInt($("#billing-project")?.value, 10);
      if(!pid){
        summary.textContent = "";
      } else {
        const selected = state.expenses.filter(x => x && x.projectId === pid && billingItemSelection.has(x.id));
        const total = selected.reduce((s,x) => s + cashOut(x), 0);
        summary.textContent = selected.length ? `${selected.length} selected · ${fmt(total)}` : "0 selected";
      }
    }
    updateBillingProfitInfo();
  }

  if ($("#billing-items-select-all")) $("#billing-items-select-all").addEventListener("click", () => {
    const pid = parseInt($("#billing-project")?.value, 10);
    if(!pid) return;
    const projectItems = state.expenses.filter(x => x && x.projectId === pid);
    const safe = projectItems.filter(x => !x.billingId || x.billingId === editingBillingId);
    const hazardCount = projectItems.length - safe.length;

    safe.forEach(x => billingItemSelection.add(x.id));

    // Items already billed elsewhere are left unchecked by "Select all" —
    // pulling them in bulk without a heads-up is exactly the kind of
    // mis-click this is meant to prevent. Offer it as an explicit extra step.
    if (hazardCount > 0) {
      const pullIn = confirm(`${hazardCount} item${hazardCount === 1 ? "" : "s"} on this project ${hazardCount === 1 ? "is" : "are"} already billed elsewhere. Select all was applied to the rest. Also move ${hazardCount === 1 ? "that item" : "those items"} onto this billing?`);
      if (pullIn) {
        projectItems.filter(x => x.billingId && x.billingId !== editingBillingId).forEach(x => billingItemSelection.add(x.id));
      }
    }
    refreshBillingItemsChecklist();
  });
  if ($("#billing-items-clear-sel")) $("#billing-items-clear-sel").addEventListener("click", () => {
    billingItemSelection.clear();
    refreshBillingItemsChecklist();
  });

  if ($("#billing-project")) $("#billing-project").addEventListener("change", refreshBillingItemsChecklist);

  document.addEventListener("change", function(e){
    const cb = e.target.closest("[data-billing-item]");
    if(!cb) return;
    const id = parseInt(cb.dataset.billingItem, 10);

    // Checking an item already billed elsewhere moves it off that billing —
    // that's a real change to a billing record the client may have already
    // sent out, so make them confirm it instead of letting a stray click
    // quietly re-assign it.
    if (cb.checked && cb.dataset.elsewhere) {
      const proceed = confirm(`This item is already billed under ${cb.dataset.elsewhere}. Checking it here will remove it from that billing and add it to this one instead. Continue?`);
      if (!proceed) {
        cb.checked = false;
        return;
      }
    }

    if(cb.checked) billingItemSelection.add(id); else billingItemSelection.delete(id);
    const row = cb.closest(".billing-item-row");
    if(row) row.classList.toggle("checked", cb.checked);
    updateBillingItemsSummary();
    updateBillingProfitInfo();
  });

  async function doSaveBilling(){
    const projSelect = $("#billing-project");
    const projId = projSelect ? parseInt(projSelect.value, 10) : 0;

    if (!projId || isNaN(projId)) {
      toast("Please select a valid project first.", true);
      return;
    }

    const payload = {
      project_id: projId,
      billing_name: $("#billing-name") ? $("#billing-name").value.trim() : "",
      billing_number: $("#billing-number") ? $("#billing-number").value.trim() : "",
      billing_date: $("#billing-date") ? $("#billing-date").value : "",
      accomplishment: parseFloat($("#billing-accomplishment")?.value) || 0,
      gross: parseAmt($("#billing-net")?.value || 0),
      net: parseAmt($("#billing-net")?.value || 0),
      collection_date: $("#billing-collection") ? $("#billing-collection").value : "",
      item_ids: Array.from(billingItemSelection)
    };

    const proj = state.projects.find(p => p && p.id === projId);
    if (proj && proj.contractAmount > 0) {
      const otherBilled = state.billings
        .filter(b => b && b.projectId === projId && b.id !== editingBillingId)
        .reduce((s,b) => s + (b.net || 0), 0);
      const wouldTotal = otherBilled + payload.net;
      if (wouldTotal > proj.contractAmount) {
        const remaining = Math.max(0, proj.contractAmount - otherBilled);
        toast(`This billing would bring total billed to ${fmt(wouldTotal)}, over the ${fmt(proj.contractAmount)} contract amount. Only ${fmt(remaining)} is left to bill.`, true);
        return;
      }
    }

    try {
      let targetBillingId = null;
      if(editingBillingId !== null){
        const res = await api("billings", "edit", Object.assign({ id: editingBillingId }, payload));
        const updated = mapBilling(Object.assign({}, payload, Array.isArray(res)?res[0]:res, { id: editingBillingId }));
        state.billings = state.billings.map(b => b && b.id === updated.id ? updated : b);
        targetBillingId = editingBillingId;
      } else {
        const res = await api("billings", "add", payload);
        const newB = mapBilling(Object.assign({}, payload, Array.isArray(res)?res[0]:res));
        if(newB) state.billings.unshift(newB);
        targetBillingId = newB ? newB.id : null;
      }

      // Mirror the server's item-linking locally: selected items now point
      // at this billing; anything that used to be on it but got unchecked
      // is unlinked again — so the ledger reflects it without a full reload.
      if (targetBillingId) {
        state.expenses = state.expenses.map(x => {
          if(!x) return x;
          if (billingItemSelection.has(x.id)) return Object.assign({}, x, { billingId: targetBillingId, projectId: projId });
          if (x.billingId === targetBillingId) return Object.assign({}, x, { billingId: null });
          return x;
        });
      }

      selectedExpenseIds.clear();
      exitBillingEditMode();
      renderAll();
      toast("Billing saved.");
    } catch(e){ toast(e.message, true); }
  }

  if($("#billing-submit")) $("#billing-submit").addEventListener("click", doSaveBilling);
  if($("#open-billing-modal")) $("#open-billing-modal").addEventListener("click", () => {
    exitBillingEditMode();
    openModal("billing-modal");
    refreshBillingItemsChecklist();
    updateBillingProfitInfo();
  });

  let editingExpenseId = null;

  // --- Ledger table pagination (paginated by billing group, not raw row
  // count, so a group's header/lines/subtotal never get split across pages) ---
  const LEDGER_PAGE_SIZE = 25; // billing groups per page
  let ledgerPage = 1;

  // --- "Create billing for selected items" — expense ids picked in the
  // ledger, to be linked to a new (or existing) billing in one shot. ---
  let selectedExpenseIds = new Set();

  // --- Items to bill, tracked while the billing modal is open (checkboxes
  // in #billing-items-checklist) — see refreshBillingItemsChecklist(). ---
  let billingItemSelection = new Set();

  function updateLedgerSelectionBar(){
    const bar = $("#ledger-selection-bar");
    if(!bar) return;
    // Drop any selected ids that no longer exist (e.g. the expense was deleted).
    const validIds = new Set(state.expenses.filter(Boolean).map(x => x.id));
    Array.from(selectedExpenseIds).forEach(id => { if(!validIds.has(id)) selectedExpenseIds.delete(id); });

    if(selectedExpenseIds.size === 0){
      bar.style.display = "none";
      return;
    }
    const items = state.expenses.filter(x => x && selectedExpenseIds.has(x.id));
    const total = items.reduce((s,x) => s + cashOut(x), 0);
    bar.style.display = "flex";
    const summary = $("#ledger-selection-summary");
    if(summary) summary.textContent = `${items.length} item${items.length === 1 ? "" : "s"} selected · ${fmt(total)}`;
  }

  if ($("#ledger-clear-selection-btn")) $("#ledger-clear-selection-btn").addEventListener("click", () => {
    selectedExpenseIds.clear();
    renderExpenses();
    updateLedgerSelectionBar();
  });

  // Plain shortcut: open Record Billing straight from the Expense sheet,
  // without going through the Billing nav. Pre-fills the project if the
  // sheet is currently filtered to one.
  if ($("#ledger-add-billing")) $("#ledger-add-billing").addEventListener("click", () => {
    const pid = $("#ledger-project-filter")?.value || "";
    exitBillingEditMode();
    openModal("billing-modal");
    if ($("#billing-project") && pid) $("#billing-project").value = pid;
    refreshBillingItemsChecklist();
    updateBillingProfitInfo();
  });

  if ($("#ledger-create-billing-btn")) $("#ledger-create-billing-btn").addEventListener("click", () => {
    if (selectedExpenseIds.size === 0) return;
    const items = state.expenses.filter(x => x && selectedExpenseIds.has(x.id));
    const projectIds = new Set(items.map(x => x.projectId));
    if (projectIds.size > 1) {
      toast("Selected items span more than one project — pick items from a single project to bill together.", true);
      return;
    }
    const pid = items[0].projectId;
    exitBillingEditMode();
    billingItemSelection = new Set(items.map(x => x.id));
    openModal("billing-modal");
    if ($("#billing-project")) $("#billing-project").value = pid;
    refreshBillingItemsChecklist();
    updateBillingProfitInfo();
  });

  document.addEventListener("click", function(e){
    const toggleBtn = e.target.closest("[data-bill-toggle]");
    if(!toggleBtn) return;
    const id = parseInt(toggleBtn.dataset.billToggle, 10);
    if(selectedExpenseIds.has(id)) selectedExpenseIds.delete(id); else selectedExpenseIds.add(id);
    renderExpenses();
    updateLedgerSelectionBar();
  });

  // --- Receipt photo attachment state (for the expense form) ---
  let pendingReceiptDataUrl = null; // base64 data URL of a newly picked file, if any
  let removeExistingReceipt = false; // true when editing and the saved receipt was removed

  function resetReceiptField(){
    pendingReceiptDataUrl = null;
    removeExistingReceipt = false;
    const fileInput = $("#expense-receipt");
    if (fileInput) fileInput.value = "";
    const preview = $("#expense-receipt-preview");
    if (preview) preview.style.display = "none";
    const thumb = $("#expense-receipt-thumb");
    if (thumb) { thumb.style.display = "none"; thumb.src = ""; }
    const nameEl = $("#expense-receipt-filename");
    if (nameEl) nameEl.textContent = "";
    const viewLink = $("#expense-receipt-view-link");
    if (viewLink) { viewLink.style.display = "none"; viewLink.href = "#"; }
  }

  function showReceiptPreview(opts){
    const { imageSrc, filename, viewUrl } = opts || {};
    const preview = $("#expense-receipt-preview");
    if (preview) preview.style.display = "flex";
    const thumb = $("#expense-receipt-thumb");
    if (thumb) {
      if (imageSrc) { thumb.src = imageSrc; thumb.style.display = "block"; }
      else { thumb.style.display = "none"; thumb.src = ""; }
    }
    const nameEl = $("#expense-receipt-filename");
    if (nameEl) nameEl.textContent = filename || "";
    const viewLink = $("#expense-receipt-view-link");
    if (viewLink) {
      if (viewUrl) { viewLink.href = viewUrl; viewLink.style.display = "inline"; }
      else { viewLink.style.display = "none"; viewLink.href = "#"; }
    }
  }

  if ($("#expense-receipt")) $("#expense-receipt").addEventListener("change", function(e){
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    const maxBytes = 8 * 1024 * 1024;
    if (file.size > maxBytes) {
      toast("That file is too large — please attach something under 8MB.", true);
      e.target.value = "";
      return;
    }
    const allowedTypes = ["image/jpeg","image/jpg","image/png","image/webp","image/gif","image/heic","application/pdf"];
    if (file.type && !allowedTypes.includes(file.type)) {
      toast("Unsupported file type. Please attach a JPG, PNG, WEBP, GIF, HEIC, or PDF.", true);
      e.target.value = "";
      return;
    }
    const reader = new FileReader();
    reader.onload = function(){
      pendingReceiptDataUrl = reader.result;
      removeExistingReceipt = false;
      showReceiptPreview({
        imageSrc: file.type && file.type.startsWith("image/") ? reader.result : null,
        filename: file.name
      });
    };
    reader.onerror = function(){
      toast("Could not read that file.", true);
    };
    reader.readAsDataURL(file);
  });

  if ($("#expense-receipt-remove")) $("#expense-receipt-remove").addEventListener("click", function(){
    const hadExisting = editingExpenseId !== null && !pendingReceiptDataUrl;
    resetReceiptField();
    if (hadExisting) removeExistingReceipt = true;
  });

  function startEditExpense(id){
    const x = state.expenses.find(item => item && item.id === id);
    if(!x) return;
    editingExpenseId = id;
    if($("#expense-project")) $("#expense-project").value = x.projectId;
    if($("#expense-date")) $("#expense-date").value = x.date || "";
    if($("#expense-desc")) $("#expense-desc").value = x.desc || "";
    if($("#expense-unit")) $("#expense-unit").value = x.unit || "";
    if($("#expense-qty")) $("#expense-qty").value = x.qty || "";
    if($("#expense-unitcost")) $("#expense-unitcost").value = formatMoney(x.unitCost || 0);
    if($("#expense-remarks")) $("#expense-remarks").value = x.remarks || "";

    resetReceiptField();
    if (x.receiptUrl) {
      const isImg = /\.(jpe?g|png|webp|gif|heic)$/i.test(x.receiptUrl);
      showReceiptPreview({
        imageSrc: isImg ? x.receiptUrl : null,
        filename: x.receiptUrl.split("/").pop(),
        viewUrl: x.receiptUrl
      });
    }

    if($("#expense-form-title")) $("#expense-form-title").textContent = "Edit Expense";
    if($("#expense-submit")) $("#expense-submit").textContent = "Update Expense";
    openModal("expense-modal");
  }

  function exitExpenseEditMode(){
    editingExpenseId = null;
    if($("#expense-form-title")) $("#expense-form-title").textContent = "Log Expense";
    if($("#expense-submit")) $("#expense-submit").textContent = "Log Expense";
    if ($("#expense-form")) $("#expense-form").reset();
    resetReceiptField();
    closeModal("expense-modal");
  }

  function setExpenseSubmitLoading(isLoading, loadingLabel) {
    const btn = $("#expense-submit");
    if (!btn) return;
    if (isLoading) {
      if (btn.dataset.originalLabel === undefined) btn.dataset.originalLabel = btn.textContent;
      btn.disabled = true;
      btn.classList.add("is-loading");
      btn.innerHTML = '<span class="btn-spinner"></span>' + (loadingLabel || "Saving\u2026");
    } else {
      btn.disabled = false;
      btn.classList.remove("is-loading");
      btn.textContent = btn.dataset.originalLabel !== undefined ? btn.dataset.originalLabel : "Log Expense";
      delete btn.dataset.originalLabel;
    }
  }

  async function doAddExpense(forceContinue = false) {
    const projectId = parseInt($("#expense-project").value, 10);
    const expDate = $("#expense-date")?.value || localTodayStr();
    const desc = $("#expense-desc")?.value.trim() || "";
    const unit = $("#expense-unit")?.value.trim() || "";
    const qty = parseAmt($("#expense-qty")?.value || 0);
    const unitCost = parseAmt($("#expense-unitcost")?.value || 0);
    const remarks = $("#expense-remarks")?.value.trim() || "";

    if (!projectId) {
      toast("Please pick a project for this expense.", true);
      return;
    }

    if (!desc && qty === 0 && unitCost === 0) {
      toast("Please enter expense details.", true);
      return;
    }

    const payload = {
      project_id: projectId,
      expense_date: expDate,
      description: desc,
      unit: unit,
      qty: qty,
      unit_cost: unitCost,
      remarks: remarks,
      force_continue: forceContinue,
      items: [{ description: desc, unit: unit, qty: qty, unit_cost: unitCost, remarks: remarks }]
    };

    if (pendingReceiptDataUrl) {
      payload.receipt = pendingReceiptDataUrl;
    } else if (editingExpenseId !== null && removeExistingReceipt) {
      payload.remove_receipt = true;
    }

    setExpenseSubmitLoading(true, forceContinue ? "Saving\u2026" : "Checking margin\u2026");
    try {
      const res = await api("expenses", editingExpenseId !== null ? "edit" : "add", editingExpenseId !== null ? Object.assign({ id: editingExpenseId }, payload) : payload);

      const resItem = Array.isArray(res) ? res[0] : res;
      if(editingExpenseId !== null){
        const updated = mapExpense(Object.assign({}, payload, resItem, { id: editingExpenseId }));
        state.expenses = state.expenses.map(x => x && x.id === updated.id ? updated : x);
        exitExpenseEditMode();
      } else {
        const newExpense = mapExpense(Object.assign({}, payload, resItem));
        if (newExpense) state.expenses.unshift(newExpense);
        exitExpenseEditMode();
      }
      renderAll();
      toast("Expense saved.");
    } catch(e) { 
      if (e.message && e.message.includes("Target profit margin")) {
        setExpenseSubmitLoading(false);
        if (window.confirm(e.message + "\n\nDo you want to continue and save this expense anyway?")) {
          return doAddExpense(true);
        } else {
          return;
        }
      } else {
        toast(e.message, true); 
        setExpenseSubmitLoading(false);
      }
      return;
    }
    setExpenseSubmitLoading(false);
  }

  if($("#expense-submit")) $("#expense-submit").addEventListener("click", () => doAddExpense(false));
  if($("#open-expense-modal")) $("#open-expense-modal").addEventListener("click", () => {
    exitExpenseEditMode();
    openModal("expense-modal");
  });

  function renderBilling() {
    const body = $("#billing-excel-body");
    if (!body) return;

    const filterVal = $("#billing-project-filter")?.value;
    const filterPid = filterVal ? parseInt(filterVal, 10) : null;

    const validBillings = state.billings.filter(b => {
      if (!b) return false;
      if (!filterPid) return true;
      return Number(b.projectId) === Number(filterPid);
    });

    if ($("#billing-count")) $("#billing-count").textContent = validBillings.length + " entries";

    if (validBillings.length === 0) {
      body.innerHTML = '<tr><td colspan="7" style="color:var(--muted); text-align:center; padding:16px;">No billing entries recorded yet.</td></tr>';
      return;
    }

    const sorted = [...validBillings].sort((a,b) => (b.billingDate || "").localeCompare(a.billingDate || ""));
    body.innerHTML = sorted.map(b => {
      const delLabel = `billing ${billingSeq(b)} — ${b.billingName || 'Billing'} (${projectName(b.projectId)})`;
      return `
      <tr>
        <td class="mono">${escapeHtml(b.billingNumber || billingSeq(b))}</td>
        <td>${fmtDate(b.billingDate)}</td>
        <td>${escapeHtml(b.billingName || "—")}</td>
        <td class="num">${b.accomplishment}%</td>
        <td class="num cash-in">${fmt(b.net)}</td>
        <td>${b.collectionDate ? fmtDate(b.collectionDate) : "Pending"}</td>
        <td>
          <button class="btn-outline" data-edit="billing:${b.id}" style="padding:2px 6px; font-size:11px; margin-right:4px;">Edit</button>
          <button class="btn-danger" data-del="billing:${b.id}" data-del-label="${escapeHtml(delLabel)}" style="padding:2px 6px; font-size:11px;">Delete</button>
        </td>
      </tr>
    `;
    }).join("");
  }

  function renderExpenses() {
    const body = $("#ledger-excel-body");
    if (!body) return;

    const filterPid = $("#ledger-project-filter")?.value ? parseInt($("#ledger-project-filter").value, 10) : null;
    const filterStatus = $("#ledger-billing-filter")?.value || "";
    const searchQuery = ($("#ledger-search")?.value || "").trim().toLowerCase();
    const dupesToggle = $("#ledger-dupes-toggle");
    const dupesOnly = !!dupesToggle && dupesToggle.dataset.active === "true";

    const validBillings = filterStatus === "unbilled"
      ? []
      : state.billings.filter(b => b && (!filterPid || b.projectId === filterPid));
    const validExpenses = state.expenses.filter(x => {
      if (!x || (filterPid && x.projectId !== filterPid)) return false;
      if (filterStatus === "billed") return isExpenseBilled(x);
      if (filterStatus === "unbilled") return !isExpenseBilled(x);
      return true;
    });
    const totalEntries = validBillings.length + validExpenses.length;
    if ($("#expenses-count")) $("#expenses-count").textContent = totalEntries + " entries";

    // Duplicate detection: two expense entries count as a likely duplicate
    // when they share the same project, item description, date, quantity
    // and unit cost — i.e. the same line item looks like it was logged
    // twice. Computed over the full filtered set (not just what's on
    // screen) so the badge/count stays accurate regardless of search text.
    const dupKey = (x) => [
      x.projectId || "",
      (x.desc || "").trim().toLowerCase(),
      x.date || "",
      x.qty || 0,
      x.unitCost || 0
    ].join("|");
    const dupCounts = new Map();
    validExpenses.forEach(x => {
      const k = dupKey(x);
      dupCounts.set(k, (dupCounts.get(k) || 0) + 1);
    });
    const totalDupEntries = validExpenses.filter(x => dupCounts.get(dupKey(x)) > 1).length;
    if (dupesToggle) {
      if (totalDupEntries > 0) {
        dupesToggle.style.display = "inline";
        dupesToggle.textContent = dupesOnly ? "Show all" : `${totalDupEntries} possible duplicate${totalDupEntries === 1 ? "" : "s"}`;
      } else {
        dupesToggle.style.display = "none";
        dupesToggle.dataset.active = "false";
      }
    }

    if (totalEntries === 0) {
      body.innerHTML = '<tr><td colspan="11" style="color:var(--muted); text-align:center; padding:16px;">No ledger entries yet.</td></tr>';
      if ($("#exp-total-expense")) $("#exp-total-expense").textContent = fmt(0);
      if ($("#exp-total-cashin")) $("#exp-total-cashin").textContent = fmt(0);
      if ($("#exp-total-cashout")) $("#exp-total-cashout").textContent = fmt(0);
      if ($("#exp-total-balance")) {
        $("#exp-total-balance").textContent = fmt(0);
        $("#exp-total-balance").className = "num";
      }
      return;
    }

    const sortedBillings = [...validBillings].sort((a,b) => (b.billingDate || "").localeCompare(a.billingDate || "") || (b.id - a.id));
    const validBillingIds = new Set(validBillings.map(b => b.id));
    const expenseByBilling = new Map();
    validExpenses.forEach(x => {
      if (x.billingId){
        if(!expenseByBilling.has(x.billingId)) expenseByBilling.set(x.billingId, []);
        expenseByBilling.get(x.billingId).push(x);
      }
    });

    // Expenses with no billing_id, or a billing_id that no longer points to an
    // existing billing (e.g. the billing was deleted before cascade-delete was
    // added). These used to be silently skipped below — never shown, never
    // totaled here — even though the dashboard and the server's contract-amount
    // check both still count them. Surface them explicitly so the ledger total
    // matches the dashboard and these rows are visible/fixable instead of hidden.
    const orphanExpenses = validExpenses
      .filter(x => !x.billingId || !validBillingIds.has(x.billingId))
      .sort((a,b) => (b.date || "").localeCompare(a.date || ""));

    const rows = [];
    let calculatedTotalExpense = 0;

    sortedBillings.forEach((b, billingIdx) => {
      rows.push({
        type: "billing",
        date: b.billingDate,
        desc: `Billing ${billingSeq(b)} (${b.billingName || "Billing"}) — ${projectName(b.projectId)}`,
        unit: "—",
        qty: 0,
        unitCost: 0,
        expense: 0,
        cashIn: isCollected(b) ? b.net : 0,
        cashOut: 0,
        remarks: "",
        billStatus: isCollected(b) ? "billed" : "pending",
        id: b.id,
        blockIndex: billingIdx
      });
      const linked = (expenseByBilling.get(b.id) || []).sort((a,c) => (c.date || "").localeCompare(a.date || ""));
      linked.forEach(x => {
        const totalExp = cashOut(x);
        rows.push({
          type: "out",
          date: x.date,
          desc: expenseLabel(x),
          unit: x.unit || "—",
          qty: x.qty || 0,
          unitCost: x.unitCost || 0,
          expense: totalExp,
          cashIn: 0,
          cashOut: totalExp,
          remarks: x.remarks || "",
          id: x.id,
          receiptUrl: x.receiptUrl || null,
          isDup: dupCounts.get(dupKey(x)) > 1,
          blockIndex: billingIdx
        });
      });
      if (linked.length){
        const billingSubtotal = linked.reduce((s,x) => s + cashOut(x), 0);
        calculatedTotalExpense += billingSubtotal;
        rows.push({ type: "subtotal", label: `Total for Billing ${billingSeq(b)} (${b.billingName || "Billing"})`, value: billingSubtotal, blockIndex: billingIdx });
      }
    });

    if (orphanExpenses.length){
      const orphanBlockIndex = sortedBillings.length;
      rows.push({
        type: "group",
        badge: "unbilled",
        desc: `${orphanExpenses.length} item(s) not yet linked to a billing`,
        blockIndex: orphanBlockIndex
      });
      orphanExpenses.forEach(x => {
        const totalExp = cashOut(x);
        rows.push({
          type: "out",
          date: x.date,
          desc: expenseLabel(x),
          unit: x.unit || "—",
          qty: x.qty || 0,
          unitCost: x.unitCost || 0,
          expense: totalExp,
          cashIn: 0,
          cashOut: totalExp,
          remarks: x.remarks || "",
          id: x.id,
          receiptUrl: x.receiptUrl || null,
          isDup: dupCounts.get(dupKey(x)) > 1,
          blockIndex: orphanBlockIndex
        });
      });
      const orphanSubtotal = orphanExpenses.reduce((s,x) => s + cashOut(x), 0);
      calculatedTotalExpense += orphanSubtotal;
      rows.push({ type: "subtotal", label: "Total not yet billed", value: orphanSubtotal, blockIndex: orphanBlockIndex });
    }

    // Paginate by billing group, not raw row count, so a group's header,
    // its expense lines, and its subtotal never get split across pages.
    // Cumulative expense / cash balance below still walk every row in
    // order regardless of page, so the running totals shown stay correct
    // no matter which page you're looking at — only the HTML/DOM output
    // is limited to the current page's groups. This is what actually keeps
    // the sheet responsive once the ledger has thousands of rows: without
    // it, every render (including every search keystroke) rebuilds and
    // re-lays-out every row in the whole table, visible or not.
    //
    // When a search/duplicates-only filter is active, pagination runs over
    // only the groups that contain a match — so a match on "page 6" is
    // never invisible just because you happened to have page 1 open.
    const totalBlocksRaw = sortedBillings.length + (orphanExpenses.length ? 1 : 0);
    let eligibleBlocks;
    if (searchQuery || dupesOnly) {
      const matchingBlocks = new Set();
      rows.forEach(r => {
        if (r.type !== "out") return;
        if (dupesOnly && !r.isDup) return;
        if (searchQuery) {
          const haystack = `${r.desc} ${r.remarks} ${r.unit}`.toLowerCase();
          if (!haystack.includes(searchQuery)) return;
        }
        matchingBlocks.add(r.blockIndex);
      });
      eligibleBlocks = [];
      for (let i = 0; i < totalBlocksRaw; i++) if (matchingBlocks.has(i)) eligibleBlocks.push(i);
    } else {
      eligibleBlocks = [];
      for (let i = 0; i < totalBlocksRaw; i++) eligibleBlocks.push(i);
    }
    const totalLedgerPages = Math.max(1, Math.ceil(eligibleBlocks.length / LEDGER_PAGE_SIZE));
    if (ledgerPage > totalLedgerPages) ledgerPage = totalLedgerPages;
    if (ledgerPage < 1) ledgerPage = 1;
    const pageBlockSet = new Set(eligibleBlocks.slice((ledgerPage - 1) * LEDGER_PAGE_SIZE, ledgerPage * LEDGER_PAGE_SIZE));

    let cumulativeExpense = 0;
    let cashBalance = 0;

    const rowsHtml = rows.map(r => {
      const onPage = pageBlockSet.has(r.blockIndex);

      if (r.type === "group") {
        if (!onPage) return "";
        const badgeHtml = r.badge ? `<span class="status-pill status-${r.badge}">${r.badge === "unbilled" ? "Unbilled" : escapeHtml(r.badge)}</span> ` : "";
        return `<tr style="background:var(--navy-dim);"><td colspan="11" style="padding:6px 10px; font-weight:600; color:#b45309;">${badgeHtml}${escapeHtml(r.desc)}</td></tr>`;
      }
      if (r.type === "subtotal") {
        if (!onPage) return "";
        return `<tr class="subtotal-row"><td colspan="5" style="text-align:right; font-weight:600; color:var(--muted); padding:6px 10px;">${escapeHtml(r.label)}</td><td class="num cash-out" style="font-weight:600;">${fmt(r.value)}</td><td colspan="5"></td></tr>`;
      }

      if (r.type === "out") cumulativeExpense += r.expense;
      cashBalance += (r.cashIn - r.cashOut);

      if (!onPage) return "";

      const balClass = cashBalance < 0 ? "balance-neg" : "";
      const isBillingRow = r.type === "billing";

      // Search and "duplicates only" only ever hide expense ("out") rows —
      // billing headers, group banners, and subtotals stay put so the sheet
      // still reads as a coherent grouped ledger while you filter.
      let rowHidden = false;
      if (r.type === "out") {
        if (searchQuery) {
          const haystack = `${r.desc} ${r.remarks} ${r.unit}`.toLowerCase();
          if (!haystack.includes(searchQuery)) rowHidden = true;
        }
        if (!rowHidden && dupesOnly && !r.isDup) rowHidden = true;
      }
      const rowClasses = [];
      if (rowHidden) rowClasses.push("search-hidden");
      if (r.type === "out" && r.isDup) rowClasses.push("dup-row");
      if (r.type === "out" && selectedExpenseIds.has(r.id)) rowClasses.push("bill-selected-row");
      const classAttr = rowClasses.length ? ` class="${rowClasses.join(" ")}"` : "";

      return `
        <tr${classAttr}${isBillingRow ? ' style="background:var(--navy-dim); font-weight:600;"' : ''}>
          <td>${fmtDate(r.date)}</td>
          <td>${escapeHtml(r.desc)}</td>
          <td>${escapeHtml(r.unit)}</td>
          <td class="num">${r.qty ? Number(r.qty).toLocaleString() : ""}</td>
          <td class="num">${r.unitCost ? fmt(r.unitCost) : ""}</td>
          <td class="num">${r.expense ? fmt(r.expense) : ""}</td>
          <td class="num cash-out">${fmt(cumulativeExpense)}</td>
          <td class="num cash-in">${r.cashIn ? fmt(r.cashIn) : ""}</td>
          <td class="num ${balClass}">${fmt(cashBalance)}</td>
          <td>${r.billStatus ? `<span class="status-pill status-${r.billStatus}">${r.billStatus === "billed" ? "Billed" : "Pending"}</span>` : escapeHtml(r.remarks)}</td>
          <td>
            ${isBillingRow ? `
              <button class="btn-outline" data-edit="billing:${r.id}" style="padding:2px 6px; font-size:11px; margin-right:4px;">Edit</button>
              <button class="btn-danger" data-del="billing:${r.id}" data-del-label="${escapeHtml(r.desc)}" style="padding:2px 6px; font-size:11px;">Delete</button>
            ` : `
              <button class="btn-outline" data-bill-toggle="${r.id}" title="${selectedExpenseIds.has(r.id) ? 'Remove from billing selection' : 'Select to bill'}" style="padding:2px 6px; font-size:11px; margin-right:4px; ${selectedExpenseIds.has(r.id) ? 'background:var(--navy); color:#fff; border-color:var(--navy);' : ''}">${selectedExpenseIds.has(r.id) ? '✓' : '☐'}</button>
              ${r.receiptUrl ? `<a href="${escapeHtml(r.receiptUrl)}" target="_blank" rel="noopener" class="btn-outline" style="padding:2px 6px; font-size:11px; margin-right:4px; text-decoration:none; display:inline-block;" title="View receipt">🧾</a>` : ''}
              <button class="btn-outline" data-edit="expense:${r.id}" style="padding:2px 6px; font-size:11px; margin-right:4px;">Edit</button>
              <button class="btn-danger" data-del="expense:${r.id}" data-del-label="${escapeHtml('expense — ' + r.desc)}" style="padding:2px 6px; font-size:11px;">Delete</button>
            `}
          </td>
        </tr>
      `;
    }).join("");

    let noMatchHtml = "";
    if (searchQuery || dupesOnly) {
      const matchCount = validExpenses.filter(x => {
        if (dupesOnly && !(dupCounts.get(dupKey(x)) > 1)) return false;
        if (searchQuery) {
          const haystack = `${expenseLabel(x)} ${x.remarks || ""} ${x.unit || ""}`.toLowerCase();
          if (!haystack.includes(searchQuery)) return false;
        }
        return true;
      }).length;
      if (matchCount === 0) {
        noMatchHtml = `<tr><td colspan="11" style="color:var(--muted); text-align:center; padding:16px;">No items match ${dupesOnly ? "the duplicate filter" : "your search"}.</td></tr>`;
      }
    }

    body.innerHTML = rowsHtml + noMatchHtml;

    const pagerEl = $("#ledger-pager");
    if (pagerEl) {
      pagerEl.style.display = totalLedgerPages > 1 ? "flex" : "none";
      const label = $("#ledger-pager-label");
      if (label) label.textContent = `Page ${ledgerPage} of ${totalLedgerPages} · ${eligibleBlocks.length} billing group${eligibleBlocks.length === 1 ? "" : "s"}`;
      const prevBtn = $("#ledger-pager-prev");
      const nextBtn = $("#ledger-pager-next");
      if (prevBtn) prevBtn.disabled = ledgerPage <= 1;
      if (nextBtn) nextBtn.disabled = ledgerPage >= totalLedgerPages;
    }

    const totalCashInAll = validBillings.reduce((s,b) => s + (b.net || 0), 0);
    const totalCashOutAll = calculatedTotalExpense;
    const totalBalance = totalCashInAll - totalCashOutAll;

    if ($("#exp-total-expense")) $("#exp-total-expense").textContent = fmt(calculatedTotalExpense);
    if ($("#exp-total-cashin")) $("#exp-total-cashin").textContent = fmt(totalCashInAll);
    if ($("#exp-total-cashout")) $("#exp-total-cashout").textContent = fmt(totalCashOutAll);
    const balEl = $("#exp-total-balance");
    if (balEl) {
      balEl.textContent = fmt(totalBalance);
      balEl.className = "num " + (totalBalance < 0 ? "balance-neg" : "");
    }
    const balElMobile = $("#exp-total-balance-mobile");
    if (balElMobile) {
      balElMobile.textContent = "Balance: " + fmt(totalBalance);
      balElMobile.className = "num " + (totalBalance < 0 ? "balance-neg" : "");
    }
    updateLedgerSelectionBar();
  }

  function getLedgerExportRows(filterProjectId, filterStatus){
    // Unfiltered by default (used by the legacy exportLedgerExcel() below).
    // The report designer passes explicit project/status filters when the
    // person narrows the "Generate Report" dialog to a specific project or
    // to Billed/Unbilled only, instead of the whole ledger.
    const validBillings = filterStatus === "unbilled"
      ? []
      : state.billings.filter(b => b && (!filterProjectId || b.projectId === filterProjectId));
    const validExpenses = state.expenses.filter(x => {
      if (!x || (filterProjectId && x.projectId !== filterProjectId)) return false;
      if (filterStatus === "billed") return isExpenseBilled(x);
      if (filterStatus === "unbilled") return !isExpenseBilled(x);
      return true;
    });

    const sortedBillings = [...validBillings].sort((a,b) => a.id - b.id);
    const validBillingIds = new Set(validBillings.map(b => b.id));
    const expenseByBilling = new Map();
    validExpenses.forEach(x => {
      if (x.billingId){
        if(!expenseByBilling.has(x.billingId)) expenseByBilling.set(x.billingId, []);
        expenseByBilling.get(x.billingId).push(x);
      }
    });
    const orphanExpenses = validExpenses
      .filter(x => !x.billingId || !validBillingIds.has(x.billingId))
      .sort((a,b) => (a.date || "").localeCompare(b.date || ""));

    const rows = [];

    sortedBillings.forEach(b => {
      rows.push({
        type: "billing",
        date: b.billingDate,
        desc: `Billing ${billingSeq(b)} (${b.billingName || "Billing"}) — ${projectName(b.projectId)}`,
        unit: "—",
        qty: 0,
        unitCost: 0,
        expense: 0,
        cashIn: isCollected(b) ? b.net : 0,
        cashOut: 0,
        remarks: isCollected(b) ? "Collected" : "Pending collection"
      });
      const linked = (expenseByBilling.get(b.id) || []).sort((a,c) => (a.date || "").localeCompare(c.date || ""));
      linked.forEach(x => {
        const totalExp = cashOut(x);
        rows.push({
          type: "out",
          date: x.date,
          desc: expenseLabel(x),
          unit: x.unit || "—",
          qty: x.qty || 0,
          unitCost: x.unitCost || 0,
          expense: totalExp,
          cashIn: 0,
          cashOut: totalExp,
          remarks: x.remarks || ""
        });
      });
      if (linked.length){
        const billingSubtotal = linked.reduce((s,x) => s + cashOut(x), 0);
        rows.push({ type: "subtotal", label: `Total for Billing ${billingSeq(b)} (${b.billingName || "Billing"})`, value: billingSubtotal });
      }
    });

    if (orphanExpenses.length){
      rows.push({
        type: "out",
        date: "",
        desc: "Not yet billed",
        unit: "—", qty: "", unitCost: "", expense: 0, cashIn: 0, cashOut: 0, remarks: ""
      });
      orphanExpenses.forEach(x => {
        const totalExp = cashOut(x);
        rows.push({
          type: "out",
          date: x.date,
          desc: expenseLabel(x),
          unit: x.unit || "—",
          qty: x.qty || 0,
          unitCost: x.unitCost || 0,
          expense: totalExp,
          cashIn: 0,
          cashOut: totalExp,
          remarks: x.remarks || ""
        });
      });
      const orphanSubtotal = orphanExpenses.reduce((s,x) => s + cashOut(x), 0);
      rows.push({ type: "subtotal", label: "Total not yet billed", value: orphanSubtotal });
    }

    return rows;
  }

  function exportLedgerExcel(){
    const rows = getLedgerExportRows();
    if(rows.length === 0){ toast("No ledger entries to export yet.", true); return; }
    if(!window.XLSX){ toast("Excel export library failed to load. Check your connection and reload.", true); return; }

    const header = ["Date", "Description / Item Name", "Unit", "Quantity", "Unit Cost", "Expense", "Cumulative Expense", "Cash In", "Cash Balance", "Remarks"];
    const data = [header];

    let cumulativeExpense = 0;
    let cashBalance = 0;
    let totalCashIn = 0;

    rows.forEach(r => {
      if (r.type === "subtotal") {
        data.push([r.label, "", "", "", "", r.value, "", "", "", ""]);
        return;
      }
      if (r.type === "out") cumulativeExpense += r.expense;
      cashBalance += (r.cashIn - r.cashOut);
      totalCashIn += r.cashIn;

      data.push([
        r.date ? fmtDate(r.date) : "—",
        r.desc,
        r.unit,
        r.qty || "",
        r.unitCost || "",
        r.expense || "",
        cumulativeExpense,
        r.cashIn || "",
        cashBalance,
        r.remarks || ""
      ]);
    });

    data.push(["Totals / Balance Summary", "", "", "", "", cumulativeExpense, "", totalCashIn, cashBalance, ""]);

    const ws = XLSX.utils.aoa_to_sheet(data);
    ws["!cols"] = [
      { wch: 14 }, { wch: 38 }, { wch: 10 }, { wch: 10 }, { wch: 12 },
      { wch: 14 }, { wch: 18 }, { wch: 14 }, { wch: 14 }, { wch: 24 }
    ];
    const moneyFmt = "#,##0.00";
    for(let i = 1; i < data.length; i++){
      ["E","F","G","H","I","J"].forEach(col => {
        const cell = ws[col + (i+1)];
        if(cell && typeof cell.v === "number") cell.z = moneyFmt;
      });
    }

    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, "Expense Ledger");
    XLSX.writeFile(wb, `Expense-Ledger-${reportFileStamp()}.xlsx`);
    toast("Excel file downloaded.");
  }

  // Generate Report button for this sheet is bound further below,
  // alongside the other sheets' Generate Report bindings, and now opens
  // the Report Designer instead of exporting straight away.

  function renderReport() {
    const body = $("#report-excel-body");
    if (!body) return;

    const validProjects = state.projects.filter(Boolean);
    if (validProjects.length === 0) {
      body.innerHTML = '<tr><td colspan="6" style="color:var(--muted); text-align:center; padding:16px;">No projects recorded yet.</td></tr>';
      return;
    }

    let totContract = 0, totReceived = 0, totOut = 0, totNet = 0;

    body.innerHTML = validProjects.map(p => {
      const received = projectCashIn(p.id);
      const out = projectCashOut(p.id);
      const netProfit = received - out;
      const marginNum = p.contractAmount > 0 ? (netProfit / p.contractAmount * 100) : null;
      const margin = marginNum === null ? "—" : marginNum.toFixed(1) + "%";

      totContract += (p.contractAmount || 0);
      totReceived += received;
      totOut += out;
      totNet += netProfit;

      return `
        <tr>
          <td><strong>${escapeHtml(p.title)}</strong></td>
          <td class="num">${fmt(p.contractAmount)}</td>
          <td class="num cash-in">${fmt(received)}</td>
          <td class="num cash-out">${fmt(out)}</td>
          <td class="num ${netProfit >= 0 ? 'cash-in' : 'balance-neg'}">${fmt(netProfit)}</td>
          <td class="num">${margin}</td>
        </tr>
      `;
    }).join("");

    if ($("#rt-contract")) $("#rt-contract").textContent = fmt(totContract);
    if ($("#rt-collected")) $("#rt-collected").textContent = fmt(totReceived);
    if ($("#rt-out")) $("#rt-out").textContent = fmt(totOut);
    if ($("#rt-net")) $("#rt-net").textContent = fmt(totNet);
    if ($("#rt-margin")) $("#rt-margin").textContent = totContract > 0 ? (totNet / totContract * 100).toFixed(1) + "%" : "—";
  }

  function getReportData(){
    const validProjects = state.projects.filter(Boolean);
    const rows = validProjects.map(p => {
      const received = projectCashIn(p.id);
      const out = projectCashOut(p.id);
      const netProfit = received - out;
      const marginNum = p.contractAmount > 0 ? (netProfit / p.contractAmount * 100) : null;
      return { project: p.title || "Untitled project", contract: p.contractAmount || 0, received, cost: out, net: netProfit, margin: marginNum };
    });
    const totals = rows.reduce((acc, r) => {
      acc.contract += r.contract; acc.received += r.received; acc.cost += r.cost; acc.net += r.net;
      return acc;
    }, { contract: 0, received: 0, cost: 0, net: 0 });
    totals.margin = totals.contract > 0 ? (totals.net / totals.contract * 100) : null;
    return { rows, totals };
  }

  function reportFileStamp(){
    return new Date().toISOString().slice(0,10);
  }

  function downloadBlob(blob, filename){
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  // Endpoint for the PDF report engine. Adjust this path to wherever
  // generate_report.php is deployed relative to this page.
  const REPORT_PDF_ENDPOINT = "generate_report.php";

  function reportPdfFields(title, headers, rows, isTotal, extra){
    return new URLSearchParams(Object.assign({
      title: title,
      headers: JSON.stringify(headers),
      rows: JSON.stringify(rows),
      is_total: JSON.stringify(isTotal),
      paper_size: "A4",
      orientation: "L",
      highlight_totals: "1"
    }, extra || {}));
  }

  async function requestReportPdf(title, headers, rows, isTotal, extra){
    const res = await fetch(REPORT_PDF_ENDPOINT, {
      method: "POST",
      body: reportPdfFields(title, headers, rows, isTotal, extra)
    });
    const contentType = res.headers.get("content-type") || "";
    if(contentType.includes("application/json")){
      return { ok: false, info: await res.json() };
    }
    if(!res.ok){
      return { ok: false, info: null };
    }
    return { ok: true, blob: await res.blob() };
  }

  function openPdfBlob(blob){
    const url = URL.createObjectURL(blob);
    window.open(url, "_blank");
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  }

  function slugify(str){
    return String(str || "Report").replace(/[^a-z0-9]+/gi, "-").replace(/^-+|-+$/g, "") || "Report";
  }

  // ==================================================================
  // Report Designer — a single "Generate Report" flow, shared by every
  // sheet, that lets the user pick which columns go in, a color/font/
  // density style, and an output format (PDF / Excel / Word) before
  // anything is actually generated.
  // ==================================================================

  const REPORT_THEMES = [
    { id: "navy",    label: "Navy",    hex: "#0B2A4A" },
    { id: "emerald", label: "Emerald", hex: "#047857" },
    { id: "amber",   label: "Amber",   hex: "#B45309" },
    { id: "slate",   label: "Slate",   hex: "#334155" },
    { id: "crimson", label: "Crimson", hex: "#B91C1C" },
    { id: "violet",  label: "Violet",  hex: "#6D28D9" }
  ];
  const REPORT_FONTS = [
    { id: "inter", label: "Sans (Inter)",        css: "'Inter', Arial, sans-serif" },
    { id: "serif", label: "Serif (Fraunces)",    css: "'Fraunces', Georgia, serif" },
    { id: "mono",  label: "Mono (IBM Plex Mono)", css: "'IBM Plex Mono', monospace" }
  ];
  const REPORT_DENSITIES = [
    { id: "comfortable", label: "Comfortable" },
    { id: "compact",     label: "Compact" }
  ];

  function moneyVal(n){ return Number(n || 0); }

  // ---- Per-sheet report definitions: columns + row data, built fresh
  // from current state each time the designer opens. ----

  function buildSummaryReportDef(){
    const { rows, totals } = getReportData();
    const marginText = (m) => (m === null || m === undefined) ? "—" : m.toFixed(1) + "%";
    return {
      key: "summary",
      title: "Project Summary Report",
      sheetName: "Project Summary",
      columns: [
        { key: "project",  label: "Project Name",             type: "text",  default: true },
        { key: "contract", label: "Contract Amount",          type: "money", default: true },
        { key: "received", label: "Received Amount",          type: "money", default: true },
        { key: "cost",     label: "Total Cost Disbursement",  type: "money", default: true },
        { key: "net",      label: "Net Profit",               type: "money", default: true },
        { key: "margin",   label: "Profit Margin",            type: "text",  default: true }
      ],
      rows: rows.map(r => ({ project: r.project, contract: moneyVal(r.contract), received: moneyVal(r.received), cost: moneyVal(r.cost), net: moneyVal(r.net), margin: marginText(r.margin) })),
      totalsRow: { project: "Grand Totals", contract: moneyVal(totals.contract), received: moneyVal(totals.received), cost: moneyVal(totals.cost), net: moneyVal(totals.net), margin: marginText(totals.margin) },
      formats: ["pdf", "excel", "word"]
    };
  }

  function buildProjectsReportDef(){
    const valid = state.projects.filter(Boolean);
    const totalContract = valid.reduce((s,p) => s + (p.contractAmount || 0), 0);
    return {
      key: "projects",
      title: "Projects Directory",
      sheetName: "Projects",
      columns: [
        { key: "title",       label: "Project Title",  type: "text",  default: true },
        { key: "code",        label: "Reference No.",  type: "text",  default: true },
        { key: "location",    label: "Location",       type: "text",  default: true },
        { key: "contractor",  label: "Contractor",     type: "text",  default: true },
        { key: "contract",    label: "Contract Amount", type: "money", default: true }
      ],
      rows: valid.map(p => ({ title: p.title || "Untitled project", code: p.projectCode || "—", location: p.location || "—", contractor: p.contractor || "—", contract: moneyVal(p.contractAmount) })),
      totalsRow: { title: "Grand Totals", code: "", location: "", contractor: "", contract: moneyVal(totalContract) },
      formats: ["pdf", "excel", "word"]
    };
  }

  function buildBillingReportDef(){
    const filterVal = $("#billing-project-filter")?.value;
    const filterPid = filterVal ? parseInt(filterVal, 10) : null;
    const valid = state.billings.filter(b => b && (!filterPid || Number(b.projectId) === Number(filterPid)));
    const sorted = [...valid].sort((a,b) => (b.billingDate || "").localeCompare(a.billingDate || ""));
    const totalAmount = sorted.reduce((s,b) => s + (b.net || 0), 0);
    return {
      key: "billing",
      title: "Billing Records",
      sheetName: "Billing",
      columns: [
        { key: "no",             label: "Billing No.",         type: "text",   default: true },
        { key: "date",           label: "Billing Date",        type: "text",   default: true },
        { key: "name",           label: "Billing Name",        type: "text",   default: true },
        { key: "accomplishment", label: "Accomplishment (%)",  type: "number", default: true },
        { key: "amount",         label: "Total Amount",        type: "money",  default: true },
        { key: "collection",     label: "Collection Date",     type: "text",   default: true }
      ],
      rows: sorted.map(b => ({
        no: b.billingNumber || billingSeq(b),
        date: b.billingDate ? fmtDate(b.billingDate) : "—",
        name: b.billingName || "—",
        accomplishment: b.accomplishment || 0,
        amount: moneyVal(b.net),
        collection: b.collectionDate ? fmtDate(b.collectionDate) : "Pending"
      })),
      totalsRow: { no: "Grand Totals", date: "", name: "", accomplishment: "", amount: moneyVal(totalAmount), collection: "" },
      formats: ["pdf", "excel", "word"]
    };
  }

  function buildLedgerReportDef(filterProjectId, filterStatus){
    const rows = getLedgerExportRows(filterProjectId, filterStatus);
    let cashBalance = 0, totalCashIn = 0, totalExpense = 0;
    const dataRows = [];

    rows.forEach(r => {
      if (r.type === "subtotal") {
        dataRows.push({ __subtotal: true, date: r.label, desc: "", unit: "", qty: "", unitCost: "", expense: moneyVal(r.value), cashIn: "", balance: "", remarks: "" });
        return;
      }
      if (r.type === "out") totalExpense += r.expense;
      cashBalance += (r.cashIn - r.cashOut);
      totalCashIn += r.cashIn;
      dataRows.push({
        date: r.date ? fmtDate(r.date) : "—", desc: r.desc, unit: r.unit || "—", qty: r.qty || "",
        unitCost: r.unitCost ? moneyVal(r.unitCost) : "", expense: r.expense ? moneyVal(r.expense) : "",
        cashIn: r.cashIn ? moneyVal(r.cashIn) : "",
        balance: moneyVal(cashBalance), remarks: r.remarks || ""
      });
    });

    return {
      key: "ledger",
      title: "General Expense & Cash Flow",
      sheetName: "Expense Ledger",
      filterable: true,
      columns: [
        { key: "date",     label: "Date",                     type: "text",   default: true },
        { key: "desc",     label: "Description / Item Name",  type: "text",   default: true },
        { key: "unit",     label: "Unit",                     type: "text",   default: false },
        { key: "qty",      label: "Quantity",                 type: "number", default: false },
        { key: "unitCost", label: "Unit Cost",                type: "money",  default: false },
        { key: "expense",  label: "Expense",                  type: "money",  default: true },
        { key: "cashIn",   label: "Cash In",                  type: "money",  default: true },
        { key: "balance",  label: "Cash Balance",             type: "money",  default: true },
        { key: "remarks",  label: "Remarks",                  type: "text",   default: false }
      ],
      rows: dataRows,
      totalsRow: { date: "Totals / Balance Summary", desc: "", unit: "", qty: "", unitCost: "", expense: moneyVal(totalExpense), cashIn: moneyVal(totalCashIn), balance: moneyVal(cashBalance), remarks: "" },
      formats: ["pdf", "excel", "word"]
    };
  }

  const REPORT_BUILDERS = {
    summary: buildSummaryReportDef,
    projects: buildProjectsReportDef,
    billing: buildBillingReportDef,
    ledger: buildLedgerReportDef
  };

  function reportCellDisplay(col, row){
    const v = row[col.key];
    if (v === "" || v === undefined || v === null) return "";
    if (col.type === "money") return fmt(v);
    return String(v);
  }
  function reportCellRaw(col, row){
    const v = row[col.key];
    if (col.type === "money") return (v === "" || v === undefined || v === null) ? "" : Number(v);
    return (v === undefined || v === null) ? "" : v;
  }

  let rdReportDef = null;
  let rdState = null;

  function defaultRdState(def){
    const cols = {};
    def.columns.forEach(c => { cols[c.key] = c.default !== false; });
    return {
      title: def.title,
      subtitle: "",
      columns: cols,
      includeTotals: true,
      theme: "navy",
      font: "inter",
      density: "comfortable",
      format: def.formats[0],
      paper: "A4",
      orientation: "L"
    };
  }

  function setRdTab(name){
    $all(".rd-tab").forEach(t => t.classList.toggle("active", t.dataset.rdTab === name));
    $all(".rd-panel").forEach(p => p.classList.toggle("active", p.dataset.rdPanel === name));
  }

  function renderRdColumns(){
    const wrap = $("#rd-col-list");
    if(!wrap) return;
    wrap.innerHTML = rdReportDef.columns.map(c => `
      <label class="rd-col-item">
        <input type="checkbox" data-rd-col="${c.key}" ${rdState.columns[c.key] ? "checked" : ""}>
        <span>${escapeHtml(c.label)}</span>
      </label>
    `).join("");
    wrap.querySelectorAll("[data-rd-col]").forEach(cb => {
      cb.addEventListener("change", () => {
        const key = cb.dataset.rdCol;
        const checkedCount = Object.values(rdState.columns).filter(Boolean).length;
        if (!cb.checked && checkedCount <= 1 && rdState.columns[key]) {
          cb.checked = true;
          toast("At least one column must stay selected.", true);
          return;
        }
        rdState.columns[key] = cb.checked;
        updateRdPreview();
      });
    });
  }

  function renderRdSwatches(){
    const wrap = $("#rd-swatches");
    if(!wrap) return;
    wrap.innerHTML = REPORT_THEMES.map(t => `<div class="rd-swatch${rdState.theme === t.id ? " selected" : ""}" data-rd-theme="${t.id}" style="background:${t.hex};" title="${escapeHtml(t.label)}"></div>`).join("");
    wrap.querySelectorAll("[data-rd-theme]").forEach(sw => {
      sw.addEventListener("click", () => {
        rdState.theme = sw.dataset.rdTheme;
        renderRdSwatches();
        updateRdPreview();
      });
    });
  }

  function renderRdFonts(){
    const wrap = $("#rd-fonts");
    if(!wrap) return;
    wrap.innerHTML = REPORT_FONTS.map(f => `
      <label class="rd-radio-opt"><input type="radio" name="rd-font" value="${f.id}" ${rdState.font === f.id ? "checked" : ""}><span>${escapeHtml(f.label)}</span></label>
    `).join("");
    wrap.querySelectorAll('input[name="rd-font"]').forEach(r => r.addEventListener("change", () => { rdState.font = r.value; updateRdPreview(); }));
  }

  function renderRdDensity(){
    const wrap = $("#rd-density");
    if(!wrap) return;
    wrap.innerHTML = REPORT_DENSITIES.map(d => `
      <label class="rd-radio-opt"><input type="radio" name="rd-density" value="${d.id}" ${rdState.density === d.id ? "checked" : ""}><span>${escapeHtml(d.label)}</span></label>
    `).join("");
    wrap.querySelectorAll('input[name="rd-density"]').forEach(r => r.addEventListener("change", () => { rdState.density = r.value; updateRdPreview(); }));
  }

  function updateRdPdfOptionsVisibility(){
    const isPdf = rdState.format === "pdf";
    if($("#rd-pdf-options")) $("#rd-pdf-options").style.display = isPdf ? "" : "none";
    if($("#rd-orientation-wrap")) $("#rd-orientation-wrap").style.display = isPdf ? "" : "none";
  }

  function updateRdGenerateLabel(){
    const labels = { pdf: "Generate & Download PDF", excel: "Generate & Download Excel", word: "Generate & Download Word" };
    if($("#rd-generate-btn")) $("#rd-generate-btn").textContent = labels[rdState.format] || "Generate & Download";
  }

  function renderRdFormats(){
    const icons = { pdf: "📄", excel: "📊", word: "📝" };
    const labels = { pdf: "PDF", excel: "Excel", word: "Word" };
    const wrap = $("#rd-format-row");
    if(!wrap) return;
    wrap.innerHTML = rdReportDef.formats.map(f => `
      <div class="rd-format-opt${rdState.format === f ? " selected" : ""}" data-rd-format="${f}">
        <span class="rd-format-icon">${icons[f]}</span><span>${labels[f]}</span>
      </div>`).join("");
    wrap.querySelectorAll("[data-rd-format]").forEach(opt => {
      opt.addEventListener("click", () => {
        rdState.format = opt.dataset.rdFormat;
        renderRdFormats();
        updateRdPdfOptionsVisibility();
        updateRdGenerateLabel();
        updateRdPreview();
      });
    });
    updateRdPdfOptionsVisibility();
    updateRdGenerateLabel();
  }

  function updateRdPreview(){
    if(!rdReportDef || !rdState) return;
    const theme = REPORT_THEMES.find(t => t.id === rdState.theme) || REPORT_THEMES[0];
    const font = REPORT_FONTS.find(f => f.id === rdState.font) || REPORT_FONTS[0];
    const cols = rdReportDef.columns.filter(c => rdState.columns[c.key]);
    const title = ($("#rd-title")?.value || "").trim() || rdReportDef.title;
    const subtitle = ($("#rd-subtitle")?.value || "").trim();
    const cellPad = rdState.density === "compact" ? "4px 7px" : "6px 8px";

    const previewRows = rdReportDef.rows.slice(0, 8);
    const rowsHtml = previewRows.map(r => `
      <tr class="${r.__subtotal ? "rd-total-row" : ""}">
        ${cols.map(c => `<td style="padding:${cellPad};">${escapeHtml(reportCellDisplay(c, r))}</td>`).join("")}
      </tr>
    `).join("");

    let totalsHtml = "";
    if (rdState.includeTotals && rdReportDef.totalsRow) {
      totalsHtml = `<tr class="rd-total-row">${cols.map(c => `<td style="padding:${cellPad};">${escapeHtml(reportCellDisplay(c, rdReportDef.totalsRow))}</td>`).join("")}</tr>`;
    }

    const doc = $("#rd-preview-doc");
    if(doc){
      doc.style.fontFamily = font.css;
      doc.innerHTML = `
        <div class="rd-preview-title" style="color:${theme.hex};">${escapeHtml(title)}</div>
        ${subtitle ? `<div class="rd-preview-sub">${escapeHtml(subtitle)}</div>` : `<div class="rd-preview-sub">Generated ${new Date().toLocaleDateString(undefined, { month: "long", day: "numeric", year: "numeric" })}</div>`}
        <table class="rd-preview-table">
          <thead><tr style="background:${theme.hex};">${cols.map(c => `<th style="padding:${cellPad};">${escapeHtml(c.label)}</th>`).join("")}</tr></thead>
          <tbody>${rowsHtml}${totalsHtml}</tbody>
        </table>
      `;
    }

    const remaining = rdReportDef.rows.length - previewRows.length;
    if($("#rd-preview-note")) $("#rd-preview-note").textContent = remaining > 0 ? `+ ${remaining} more row${remaining === 1 ? "" : "s"} in the full export` : "";

    let filterNote = "";
    if (rdReportDef.filterable && (rdState.filterProjectId || rdState.filterStatus)) {
      const parts = [];
      if (rdState.filterProjectId) parts.push(projectName(rdState.filterProjectId));
      if (rdState.filterStatus) parts.push(rdState.filterStatus === "billed" ? "Billed" : "Unbilled");
      filterNote = ` · Filtered: ${parts.join(" — ")}`;
    }
    if($("#rd-row-count")) $("#rd-row-count").textContent = `${rdReportDef.rows.length} data row${rdReportDef.rows.length === 1 ? "" : "s"} · ${cols.length} of ${rdReportDef.columns.length} columns selected${filterNote}`;
  }

  function refreshRdLedgerFilters(){
    const projSel = $("#rd-filter-project");
    const billSel = $("#rd-filter-billing");
    if (!projSel || !billSel || !rdState) return;

    projSel.innerHTML = '<option value="">All projects</option>';
    state.projects.filter(Boolean).forEach(p => {
      const opt = document.createElement("option");
      opt.value = p.id; opt.textContent = p.title;
      projSel.appendChild(opt);
    });
    projSel.value = rdState.filterProjectId ? String(rdState.filterProjectId) : "";

    if (!billSel.dataset.built) {
      billSel.innerHTML = '<option value="">All</option><option value="billed">Billed</option><option value="unbilled">Unbilled</option>';
      billSel.dataset.built = "true";
    }
    billSel.value = rdState.filterStatus || "";
  }

  function rebuildLedgerRdRows(){
    if (!rdReportDef || !rdState || rdReportDef.key !== "ledger") return;
    const fresh = buildLedgerReportDef(rdState.filterProjectId, rdState.filterStatus);
    rdReportDef.rows = fresh.rows;
    rdReportDef.totalsRow = fresh.totalsRow;
    updateRdPreview();
  }

  function openReportDesigner(key){
    const builder = REPORT_BUILDERS[key];
    if(!builder) return;

    let initFilterProjectId = null, initFilterStatus = null;
    let def;
    if (key === "ledger") {
      initFilterProjectId = $("#ledger-project-filter")?.value ? parseInt($("#ledger-project-filter").value, 10) : null;
      initFilterStatus = $("#ledger-billing-filter")?.value || null;
      def = buildLedgerReportDef(initFilterProjectId, initFilterStatus);
      if (def.rows.length === 0 && (initFilterProjectId || initFilterStatus)) {
        // Nothing under the on-screen filter — open with the full ledger
        // instead of refusing outright; the person can narrow it from here.
        initFilterProjectId = null;
        initFilterStatus = null;
        def = buildLedgerReportDef(null, null);
      }
    } else {
      def = builder();
    }
    if (def.rows.length === 0) { toast("No data to generate a report from yet.", true); return; }

    rdReportDef = def;
    rdState = defaultRdState(def);
    rdState.filterProjectId = initFilterProjectId;
    rdState.filterStatus = initFilterStatus;

    if($("#rd-subheading")) $("#rd-subheading").textContent = `${def.title} — choose what's included and how it looks before you export.`;
    if($("#rd-title")) $("#rd-title").value = rdState.title;
    if($("#rd-subtitle")) $("#rd-subtitle").value = rdState.subtitle;
    if($("#rd-include-totals")) $("#rd-include-totals").checked = rdState.includeTotals;
    if($("#rd-paper")) $("#rd-paper").value = rdState.paper;
    if($("#rd-orientation")) $("#rd-orientation").value = rdState.orientation;

    if($("#rd-filter-section")) $("#rd-filter-section").style.display = def.filterable ? "" : "none";
    if (def.filterable) refreshRdLedgerFilters();

    renderRdColumns();
    renderRdSwatches();
    renderRdFonts();
    renderRdDensity();
    renderRdFormats();
    setRdTab("content");
    updateRdPreview();
    openModal("report-designer-modal");
  }

  // ---- Generators: take the finished def + designer state and cols,
  // and actually produce/download the file in the chosen format. ----

  function generateDesignedExcel(def, st, cols){
    if(!window.XLSX){ toast("Excel export library failed to load. Check your connection and reload.", true); return; }

    const header = cols.map(c => c.label);
    const data = [header];
    def.rows.forEach(r => data.push(cols.map(c => reportCellRaw(c, r))));
    if (st.includeTotals && def.totalsRow) data.push(cols.map(c => reportCellRaw(c, def.totalsRow)));

    const ws = XLSX.utils.aoa_to_sheet(data);
    ws["!cols"] = cols.map(c => ({ wch: c.type === "text" ? 26 : 16 }));
    const moneyFmt = "#,##0.00";
    for (let i = 1; i < data.length; i++){
      cols.forEach((c, ci) => {
        if (c.type !== "money") return;
        const cell = ws[XLSX.utils.encode_col(ci) + (i + 1)];
        if (cell && typeof cell.v === "number") cell.z = moneyFmt;
      });
    }

    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, (def.sheetName || "Report").slice(0, 31));
    XLSX.writeFile(wb, `${slugify(st.title || def.title)}-${reportFileStamp()}.xlsx`);
    toast("Excel report downloaded.");
  }

  function generateDesignedWord(def, st, cols){
    const theme = REPORT_THEMES.find(t => t.id === st.theme) || REPORT_THEMES[0];
    const font = REPORT_FONTS.find(f => f.id === st.font) || REPORT_FONTS[0];
    const title = st.title || def.title;
    const cellPad = st.density === "compact" ? "4px 7px" : "6px 9px";

    const rowsHtml = def.rows.map(r => `
      <tr>${cols.map(c => `<td${c.type !== "text" ? ' align="right"' : ""}>${escapeHtml(reportCellDisplay(c, r))}</td>`).join("")}</tr>
    `).join("");
    let totalsHtml = "";
    if (st.includeTotals && def.totalsRow) {
      totalsHtml = `<tr style="font-weight:bold; background:#EEF2F8;">${cols.map(c => `<td${c.type !== "text" ? ' align="right"' : ""}>${escapeHtml(reportCellDisplay(c, def.totalsRow))}</td>`).join("")}</tr>`;
    }

    const html = `<!DOCTYPE html>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">
<head>
<meta charset="utf-8">
<title>${escapeHtml(title)}</title>
<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom></w:WordDocument></xml><![endif]-->
<style>
  body{ font-family:${font.css}, Calibri, Arial, sans-serif; color:#1E293B; }
  h1{ font-size:20px; color:${theme.hex}; margin-bottom:2px; }
  .sub{ font-size:11px; color:#64748B; margin-bottom:18px; }
  table{ border-collapse:collapse; width:100%; font-size:12px; }
  th,td{ border:1px solid #999999; padding:${cellPad}; }
  th{ background:${theme.hex}; color:#ffffff; text-align:left; font-size:11px; text-transform:uppercase; }
</style>
</head>
<body>
  <h1>${escapeHtml(title)}</h1>
  <div class="sub">${st.subtitle ? escapeHtml(st.subtitle) + " — " : ""}Generated ${new Date().toLocaleDateString(undefined, { month: "long", day: "numeric", year: "numeric" })}</div>
  <table>
    <thead><tr>${cols.map(c => `<th>${escapeHtml(c.label)}</th>`).join("")}</tr></thead>
    <tbody>${rowsHtml}${totalsHtml}</tbody>
  </table>
</body>
</html>`;

    const blob = new Blob(["\ufeff", html], { type: "application/msword" });
    downloadBlob(blob, `${slugify(title)}-${reportFileStamp()}.doc`);
    toast("Word report downloaded.");
  }

  async function generateDesignedPdf(def, st, cols){
    const headers = cols.map(c => c.label);
    const dataRows = def.rows.map(r => cols.map(c => reportCellRaw(c, r)));
    const isTotal = dataRows.map(() => false);
    if (st.includeTotals && def.totalsRow) {
      dataRows.push(cols.map(c => reportCellRaw(c, def.totalsRow)));
      isTotal.push(true);
    }
    const theme = REPORT_THEMES.find(t => t.id === st.theme) || REPORT_THEMES[0];
    const title = st.title || def.title;
    const extra = { paper_size: st.paper, orientation: st.orientation, accent_color: theme.hex, subtitle: st.subtitle || "" };

    try {
      // First attempt at the default font size. If the server reports
      // overflow (a value too wide for its column), retry once at a
      // smaller font instead of surfacing a raw error to the user.
      let result = await requestReportPdf(title, headers, dataRows, isTotal, extra);
      if(!result.ok && result.info && result.info.warn_only){
        toast("Some values are wide for the page — generating at a smaller font size.");
        result = await requestReportPdf(title, headers, dataRows, isTotal, Object.assign({}, extra, { font_size_override: "7" }));
      }
      if(!result.ok){
        toast("Could not generate the PDF report. Please try again.", true);
        return;
      }
      openPdfBlob(result.blob);
      toast("PDF report generated.");
    } catch(e){
      toast("Could not reach the report server. Please try again.", true);
    }
  }

  // ---- Wiring ----

  $all(".rd-tab").forEach(t => t.addEventListener("click", () => setRdTab(t.dataset.rdTab)));
  if($("#rd-title")) $("#rd-title").addEventListener("input", updateRdPreview);
  if($("#rd-subtitle")) $("#rd-subtitle").addEventListener("input", updateRdPreview);
  if($("#rd-include-totals")) $("#rd-include-totals").addEventListener("change", (e) => { if(rdState){ rdState.includeTotals = e.target.checked; updateRdPreview(); } });

  if($("#rd-generate-btn")) $("#rd-generate-btn").addEventListener("click", async () => {
    if(!rdReportDef || !rdState) return;
    rdState.title = ($("#rd-title")?.value || "").trim() || rdReportDef.title;
    rdState.subtitle = ($("#rd-subtitle")?.value || "").trim();
    rdState.paper = $("#rd-paper")?.value || "A4";
    rdState.orientation = $("#rd-orientation")?.value || "L";

    const cols = rdReportDef.columns.filter(c => rdState.columns[c.key]);
    if (cols.length === 0) { toast("Select at least one column.", true); return; }
    if (rdReportDef.rows.length === 0) { toast("No data matches the selected filter.", true); return; }

    const btn = $("#rd-generate-btn");
    const prevLabel = btn ? btn.textContent : "";
    if(btn){ btn.disabled = true; btn.textContent = "Generating…"; }
    try {
      if (rdState.format === "excel") generateDesignedExcel(rdReportDef, rdState, cols);
      else if (rdState.format === "word") generateDesignedWord(rdReportDef, rdState, cols);
      else await generateDesignedPdf(rdReportDef, rdState, cols);
      closeModal("report-designer-modal");
    } finally {
      if(btn){ btn.disabled = false; btn.textContent = prevLabel; }
    }
  });

  if($("#report-generate-summary")) $("#report-generate-summary").addEventListener("click", () => openReportDesigner("summary"));
  if($("#projects-generate-report")) $("#projects-generate-report").addEventListener("click", () => openReportDesigner("projects"));
  if($("#billing-generate-report")) $("#billing-generate-report").addEventListener("click", () => openReportDesigner("billing"));
  if($("#ledger-generate-report")) $("#ledger-generate-report").addEventListener("click", () => openReportDesigner("ledger"));

  // Project/status filter within the report designer — only relevant to the
  // ledger (Expense sheet) report, shown/hidden per-report in openReportDesigner.
  if ($("#rd-filter-project")) $("#rd-filter-project").onchange = () => {
    if (!rdState) return;
    rdState.filterProjectId = $("#rd-filter-project").value ? parseInt($("#rd-filter-project").value, 10) : null;
    refreshRdLedgerFilters();
    rebuildLedgerRdRows();
  };
  if ($("#rd-filter-billing")) $("#rd-filter-billing").onchange = () => {
    if (!rdState) return;
    rdState.filterStatus = $("#rd-filter-billing").value || null;
    rebuildLedgerRdRows();
  };

  function renderProjects() {
    const body = $("#projects-excel-body");
    if (!body) return;
    const valid = state.projects.filter(Boolean);
    if ($("#projects-count")) $("#projects-count").textContent = valid.length + " total";
    if (valid.length === 0) {
      body.innerHTML = '<tr><td colspan="6" style="color:var(--muted); text-align:center; padding:16px;">No projects added yet.</td></tr>';
      return;
    }
    body.innerHTML = valid.map(p => {
      const unbilled = projectUnbilled(p.id);
      return `
      <tr>
        <td>${escapeHtml(p.title)}${unbilled > 0 ? ` <span class="status-pill status-unbilled" title="${fmt(unbilled)} in unbilled expenses">Unbilled · ${fmt(unbilled)}</span>` : ""}</td>
        <td>${escapeHtml(p.projectCode || "—")}</td>
        <td>${escapeHtml(p.location || "—")}</td>
        <td>${escapeHtml(p.contractor || "—")}</td>
        <td class="num">${fmt(p.contractAmount)}</td>
        <td>
          <button class="btn-outline" data-add-item="${p.id}" style="padding:2px 6px; font-size:11px; margin-right:4px;">+ Item</button>
          <button class="btn-outline" data-edit="project:${p.id}" style="padding:2px 6px; font-size:11px; margin-right:4px;">Edit</button>
          <button class="btn-danger" data-del="project:${p.id}" data-del-label="${escapeHtml('project — ' + p.title)}" style="padding:2px 6px; font-size:11px;">Delete</button>
        </td>
      </tr>
    `;
    }).join("");
  }

  function renderDashboard() {
    const validProjects = state.projects.filter(Boolean);
    const validBillings = state.billings.filter(Boolean);
    const validExpenses = state.expenses.filter(Boolean);

    const totalContract = validProjects.reduce((s,p) => s + (p.contractAmount || 0), 0);
    const totalCashIn = validBillings.filter(isCollected).reduce((s,b) => s + (b.net || 0), 0);
    const totalCashOut = validExpenses.reduce((s,x) => s + cashOut(x), 0);
    const net = totalCashIn - totalCashOut;

    if ($("#stat-projects")) $("#stat-projects").textContent = validProjects.length;
    if ($("#stat-contract")) $("#stat-contract").textContent = fmt(totalContract);
    if ($("#stat-cashin")) $("#stat-cashin").textContent = fmt(totalCashIn);
    if ($("#stat-cashout")) $("#stat-cashout").textContent = fmt(totalCashOut);
    if ($("#stat-net")) $("#stat-net").textContent = fmt(net);
  }

  function renderActivity(){
    const list = $("#activity-list");
    if (!list) return;

    const items = [];
    state.billings.filter(Boolean).forEach(b => {
      items.push({
        date: b.billingDate,
        name: `Billing ${billingSeq(b)} — ${projectName(b.projectId)}`,
        meta: (b.billingName || "Billing") + (isCollected(b) ? " · Collected" : " · Pending collection"),
        amount: b.net,
        credit: true
      });
    });
    state.expenses.filter(Boolean).forEach(x => {
      items.push({
        date: x.date,
        name: expenseLabel(x),
        meta: projectName(x.projectId),
        amount: cashOut(x),
        credit: false
      });
    });

    items.sort((a,b) => (b.date || "").localeCompare(a.date || ""));
    const recent = items.slice(0, 8);

    if (recent.length === 0) { list.innerHTML = '<div class="empty-note">No activity yet.</div>'; return; }
    list.innerHTML = recent.map(it => `
      <div class="activity-row">
        <div class="activity-left">
          <div class="name">${escapeHtml(it.name)}</div>
          <div class="meta">${escapeHtml(it.meta)} · ${fmtDate(it.date)}</div>
        </div>
        <div class="amt ${it.credit ? "credit" : "debit"}">${it.credit ? "+" : "-"}${fmt(it.amount)}</div>
      </div>
    `).join("");
  }

  function renderRecommendations(){
    const list = $("#recommendations-list");
    if (!list) return;

    const valid = state.projects.filter(Boolean);
    if (valid.length === 0) { list.innerHTML = '<div class="empty-note">No projects yet.</div>'; return; }

    const order = { bad: 0, warn: 1, nudge: 2, info: 3, good: 4 };
    const items = valid.map(p => {
      const s = profitStatus(p);
      if (s.status === "critical") {
        return { cls: "bad", icon: "!", text: `${p.title} is over budget — projected loss of ${fmt(Math.abs(s.projectedProfit))}.` };
      }
      if (s.status === "warning") {
        return { cls: "warn", icon: "!", text: `${p.title} margin is ${s.marginPct.toFixed(1)}%, at or below its ${s.target}% target.` };
      }
      if (s.status === "healthy") {
        return { cls: "good", icon: "✓", text: `${p.title} is tracking above its ${s.target}% margin target.` };
      }
      return { cls: "info", icon: "i", text: `${p.title} has no billed contract value yet.` };
    });

    // Nudge: flag projects sitting on a meaningful pile of unbilled expenses
    // so billing (the last step in the flow) doesn't get forgotten.
    const UNBILLED_NUDGE_THRESHOLD = 1000;
    valid.forEach(p => {
      const unbilled = projectUnbilled(p.id);
      if (unbilled >= UNBILLED_NUDGE_THRESHOLD) {
        items.push({ cls: "nudge", icon: "₱", text: `${p.title} has ${fmt(unbilled)} unbilled — ready to invoice?`, billNowId: p.id });
      }
    });

    items.sort((a,b) => order[a.cls] - order[b.cls]);

    list.innerHTML = items.map(it => `
      <div class="rec-item ${it.cls}">
        <span class="rec-icon">${it.icon}</span>
        <span>${escapeHtml(it.text)}${it.billNowId ? ` <button type="button" class="link-btn" data-bill-now="${it.billNowId}">Bill now</button>` : ""}</span>
      </div>
    `).join("");
  }

  document.addEventListener("click", function(e){
    const billNowBtn = e.target.closest("[data-bill-now]");
    if (!billNowBtn) return;
    const pid = parseInt(billNowBtn.getAttribute("data-bill-now"), 10);
    exitBillingEditMode();
    openModal("billing-modal");
    const billingProjSel = $("#billing-project");
    if (billingProjSel && pid) billingProjSel.value = pid;
    refreshBillingItemsChecklist();
    updateBillingProfitInfo();
  });

  function renderAR(){
    const body = $("#ar-body");
    if(!body) return;
    const outstanding = outstandingBillings();
    body.innerHTML = outstanding.map(b => `<tr>
      <td>${billingSeq(b)}</td>
      <td>${escapeHtml(projectName(b.projectId))}</td>
      <td>${fmtDate(b.billingDate)}</td>
      <td class="num">${b.days}</td>
      <td class="num">${fmt(b.net)}</td>
      <td><span class="tag warning">${b.bucket} days</span></td>
    </tr>`).join("");
  }

  let dashChartInst, budgetProfitChartInst, profitChartInst, budgetChartInst, arChartInst;

  function createAdaptiveGradient(ctx, colorTopLight, colorBottomLight, colorTopDark, colorBottomDark) {
    const isDark = document.documentElement.getAttribute("data-theme") === "dark";
    const gradient = ctx.createLinearGradient(0, 0, 0, 250);
    gradient.addColorStop(0, isDark ? colorTopDark : colorTopLight);
    gradient.addColorStop(1, isDark ? colorBottomDark : colorBottomLight);
    return gradient;
  }

  function renderDashChart(){
    const ctx = $("#dashChart");
    if(!ctx || !window.Chart) return;
    const chartCtx = ctx.getContext('2d');
    const valid = state.projects.filter(Boolean);
    if(dashChartInst) dashChartInst.destroy();
    dashChartInst = new Chart(ctx, {
      type: "bar",
      data: { labels: valid.map(p => p.title), datasets: [
        { 
          label: "Cash in", 
          data: valid.map(p => projectCashIn(p.id)), 
          backgroundColor: createAdaptiveGradient(chartCtx, "#34D399", "#059669", "#6EE7B7", "#10B981"),
          borderRadius: 6,
          borderSkipped: false
        },
        { 
          label: "Cash out", 
          data: valid.map(p => projectCashOut(p.id)), 
          backgroundColor: createAdaptiveGradient(chartCtx, "#FBBF24", "#D97706", "#FCD34D", "#F59E0B"),
          borderRadius: 6,
          borderSkipped: false
        }
      ]},
      options: { 
        responsive: true, 
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, font: { weight: '500' } } }
        }
      }
    });
  }

  function renderBudgetProfitChart(){
    const ctx = $("#budgetProfitChart");
    if(!ctx || !window.Chart) return;
    const chartCtx = ctx.getContext('2d');
    const valid = state.projects.filter(Boolean);
    if(budgetProfitChartInst) budgetProfitChartInst.destroy();
    budgetProfitChartInst = new Chart(ctx, {
      type: "bar",
      data: { labels: valid.map(p => p.title), datasets: [
        { 
          label: "Spent", 
          data: valid.map(p => projectCashOut(p.id)), 
          backgroundColor: createAdaptiveGradient(chartCtx, "#F87171", "#DC2626", "#FCA5A5", "#EF4444"),
          borderRadius: 6,
          borderSkipped: false
        },
        { 
          label: "Contract", 
          data: valid.map(p => p.contractAmount), 
          backgroundColor: createAdaptiveGradient(chartCtx, "#60A5FA", "#2563EB", "#93C5FD", "#3B82F6"),
          borderRadius: 6,
          borderSkipped: false
        }
      ]},
      options: { 
        responsive: true, 
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, font: { weight: '500' } } }
        }
      }
    });
  }

  function renderReportCharts(){
    const ctx1 = $("#profitChart");
    if(ctx1 && window.Chart){
      const chartCtx1 = ctx1.getContext('2d');
      if(profitChartInst) profitChartInst.destroy();
      profitChartInst = new Chart(ctx1, {
        type: "bar",
        data: { labels: state.projects.map(p => p.title), datasets: [{ 
          label: "Net Profit", 
          data: state.projects.map(p => projectCashIn(p.id) - projectCashOut(p.id)), 
          backgroundColor: createAdaptiveGradient(chartCtx1, "#34D399", "#059669", "#6EE7B7", "#059669"),
          borderRadius: 6,
          borderSkipped: false
        }] },
        options: { 
          responsive: true, 
          maintainAspectRatio: false,
          plugins: { legend: { display: false } }
        }
      });
    }

    const ctx2 = $("#budgetChart");
    if (ctx2 && window.Chart) {
      const valid = state.projects.filter(Boolean);
      const isDark = document.documentElement.getAttribute("data-theme") === "dark";
      const palette = isDark 
        ? ["#3B82F6", "#10B981", "#F59E0B", "#8B5CF6", "#EF4444", "#06B6D4", "#D97706", "#6366F1"]
        : ["#2563EB", "#059669", "#D97706", "#7C3AED", "#DC2626", "#0EA5E9", "#B45309", "#4F46E5"];
      
      if (budgetChartInst) budgetChartInst.destroy();
      budgetChartInst = new Chart(ctx2, {
        type: "doughnut",
        data: { labels: valid.map(p => p.title), datasets: [
          { 
            label: "Budget utilized (%)", 
            data: valid.map(p => p.contractAmount > 0 ? (projectCashOut(p.id) / p.contractAmount * 100) : 0), 
            backgroundColor: palette.slice(0, valid.length),
            borderWidth: 2,
            borderColor: isDark ? "#1B2536" : "#FFFFFF"
          }
        ]},
        options: {
          responsive: true, 
          maintainAspectRatio: false,
          cutout: '65%',
          plugins: { 
            legend: { position: 'bottom', labels: { boxWidth: 12 } },
            tooltip: { callbacks: { label: (item) => ` ${item.label}: ${item.parsed.toFixed(1)}%` } } 
          }
        }
      });
    }
  }

  function renderARChart(){
    const ctx = $("#arChart");
    if(!ctx || !window.Chart) return;
    const chartCtx = ctx.getContext('2d');
    if(arChartInst) arChartInst.destroy();
    const buckets = ["0-30", "31-60", "61-90", "90+"];
    const totals = outstandingBillings().reduce((acc, b) => {
      acc[b.bucket] = (acc[b.bucket] || 0) + (b.net || 0);
      return acc;
    }, {});
    arChartInst = new Chart(ctx, {
      type: "bar",
      data: { labels: buckets, datasets: [{ 
        label: "Outstanding", 
        data: buckets.map(b => totals[b] || 0), 
        backgroundColor: createAdaptiveGradient(chartCtx, "#FBBF24", "#D97706", "#FCD34D", "#D97706"),
        borderRadius: 6,
        borderSkipped: false
      }] },
      options: { 
        responsive: true, 
        maintainAspectRatio: false,
        plugins: { legend: { display: false } }
      }
    });
  }

  document.addEventListener("click", async function(e){
    const addItemBtn = e.target.closest("[data-add-item]");
    if(addItemBtn){
      const pid = parseInt(addItemBtn.dataset.addItem, 10);
      openExpenseModalForProject(pid);
      return;
    }

    const editBtn = e.target.closest("[data-edit]");
    if(editBtn){
      const [kind, idStr] = editBtn.dataset.edit.split(":");
      const id = parseInt(idStr, 10);
      if(kind === "billing"){
        startEditBilling(id);
      } else if(kind === "expense"){
        startEditExpense(id);
      } else if(kind === "project"){
        startEditProject(id);
      }
      return;
    }

    const del = e.target.closest("[data-del]");
    if(!del) return;
    const [kind, idStr] = del.dataset.del.split(":");
    const id = parseInt(idStr, 10);
    const delLabel = del.dataset.delLabel;
    const confirmMsg = delLabel ? `Delete ${delLabel}? This can't be undone.` : "Are you sure you want to delete this entry?";
    if(!window.confirm(confirmMsg)) return;

    try {
      if(kind === "project"){
        await api("projects", "delete", { id });
        state.projects = state.projects.filter(p => p && p.id !== id);
      } else if(kind === "billing"){
        await api("billings", "delete", { id });
        state.billings = state.billings.filter(b => b && b.id !== id);
        // Expenses belong to the project, not the billing — the server just
        // unlinks them (billing_id -> null) rather than deleting them, so mirror
        // that here instead of dropping them from local state.
        state.expenses = state.expenses.map(x => (x && x.billingId === id) ? Object.assign({}, x, { billingId: null }) : x);
      } else if(kind === "expense"){
        await api("expenses", "delete", { id });
        state.expenses = state.expenses.filter(x => x && x.id !== id);
      }
      renderAll();
      toast("Deleted successfully.");
    } catch(err){ toast(err.message, true); }
  });

  function renderAll(){
    refreshProjectSelects();
    renderProjects();
    renderBilling();
    renderExpenses();
    renderDashboard();
    renderActivity();
    renderRecommendations();
    renderReport();
    renderAR();
    refreshVisibleCharts();
  }

  function refreshVisibleCharts(){
    const isVisible = (el) => !!el && el.offsetParent !== null;
    if (isVisible($("#dashChart"))) renderDashChart();
    if (isVisible($("#budgetProfitChart"))) renderBudgetProfitChart();
    if (isVisible($("#profitChart")) || isVisible($("#budgetChart"))) renderReportCharts();
    if (isVisible($("#arChart"))) renderARChart();
  }

  async function loadAll(){
    try {
      const [projects, billings, expenses] = await Promise.all([
        api("projects", "list", null, "GET", { all: 1 }),
        api("billings", "list", null, "GET", { all: 1 }),
        api("expenses", "list", null, "GET", { all: 1 })
      ]);
      state.projects = Array.isArray(projects) ? projects.map(mapProject).filter(Boolean) : [];
      state.billings = Array.isArray(billings) ? billings.map(mapBilling).filter(Boolean) : [];
      state.expenses = Array.isArray(expenses) ? expenses.map(mapExpense).filter(Boolean) : [];
      renderAll();
    } catch(e){ toast(e.message, true); }
  }

  (async function tryResume(){
    try {
      const res = await authApi("check", {});
      if(res && res.user){
        state.user = res.user;
        state.csrfToken = res.csrf || null;
        if($("#current-user")) $("#current-user").textContent = res.user;
        $("#login-screen").classList.remove("active");
        $("#main-app").classList.add("active");
        await loadAll();
      }
    } catch(e){}
  })();
})();