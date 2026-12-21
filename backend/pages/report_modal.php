<?php
/**
 * includes/report_modal.php
 * Generate Report modal: HTML + CSS + JS in one file.
 *
 * Usage (in the page, AFTER the jQuery / Bootstrap / SweetAlert <script> tags,
 * just before </body>):
 *
 *     <?php include __DIR__ . '/../../includes/report_modal.php'; ?>
 *
 * Variables the page must define before including this file:
 *   $reportJson     JSON string of the report rows (built in the single pass)
 *   $municipalities array of municipality names
 *   $programs       array of program names
 *
 * Optional (used if present): window.sharedLocationData in the page JS
 *   (municipality => [barangays]). If missing, the Barangay filter stays empty.
 */
if (!isset($reportJson, $municipalities, $programs)) {
    echo '<!-- report_modal.php: $reportJson, $municipalities and $programs must be defined first -->';
    return;
}
?>

<style>
/* ── Generate Report modal ── */
.report-panel-left { width:210px; min-width:200px; border-right:1px solid var(--line, #dcdcde); padding:14px 12px; background:var(--panel, #f6f7f7); overflow-y:auto; flex-shrink:0; }
.report-panel-right { flex:1; padding:14px 16px; overflow-y:auto; background:#fff; }
.panel-section-title { font-size:.82rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:var(--muted, #6b6a66); margin-bottom:8px; display:flex; align-items:center; gap:5px; }
#fontSizeBadge { font-size:.95rem; padding:3px 10px; border-radius:2px; color:#fff; font-weight:700; transition:background .3s; min-width:52px; text-align:center; }
#fontSizeNote { font-size:.87rem; transition:color .3s; }
.hr-full-bleed { margin-left:-16px; margin-right:-16px; }

/* Bigger, readable text inside the modal */
#residentReportModal .form-label { font-size:.9rem !important; }
#residentReportModal .form-select-sm,
#residentReportModal .form-control-sm { font-size:.9rem !important; }
#residentReportModal .form-check-label { font-size:.95rem !important; }
#residentReportModal #columnCheckboxes .form-check-label { font-size:.9rem !important; }

/* Normal input borders (light gray, rounded, soft focus) */
#residentReportModal .form-control,
#residentReportModal .form-select {
    border: 1px solid #ced4da;
    border-radius: .375rem;
}
#residentReportModal .form-control:focus,
#residentReportModal .form-select:focus {
    border-color: #86b7fe;
    box-shadow: 0 0 0 .2rem rgba(38,49,253,.15);
}

@media (max-width:991px) {
    #residentReportModal .modal-dialog { max-width:calc(100% - 1rem) !important; margin:.5rem auto; }
}
@media (max-width:767px) {
    #residentReportModal .modal-body { flex-direction:column !important; overflow-y:auto !important; }
    .report-panel-left { width:100%; min-width:0; border-right:none; border-bottom:1px solid var(--line, #dcdcde); max-height:190px; }
    .report-panel-right { overflow-y:visible; }
    #residentReportModal .report-panel-right > div[style*="grid-template-columns"] { grid-template-columns:1fr !important; }
    #residentReportModal .modal-footer { flex-wrap:wrap; }
    #residentReportModal .modal-footer .me-auto { margin-right:0 !important; }
}
</style>

<!-- ══════════════════════════════════════════════════════════════════
     RESIDENT REPORT MODAL
═══════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="residentReportModal" tabindex="-1" style="z-index:1055;">
    <div class="modal-dialog modal-dialog-centered" style="max-width:900px; width:auto;">
        <div class="modal-content" style="min-height:520px; display:flex; flex-direction:column;">

            <div class="modal-header py-2 flex-shrink-0" style="background:#2631fd; border:none;">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2">
                    <i class="bi bi-file-earmark-bar-graph"></i> Generate Report
                    <span class="badge bg-white text-primary ms-1" style="font-size:.75rem; border-radius:2px;">
                        <span id="reportVisibleCount">0</span> shown
                    </span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-0 d-flex flex-grow-1" style="overflow:hidden; min-height:400px;">

                <!-- LEFT PANEL: Column checkboxes -->
                <div class="report-panel-left">
                    <div class="panel-section-title"><i class="bi bi-layout-three-columns"></i> Columns</div>
                    <div class="d-flex gap-1 mb-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="colSelectAll" style="font-size:.8rem;">All</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="colSelectNone" style="font-size:.8rem;">None</button>
                    </div>
                    <div id="columnCheckboxes" style="display:flex; flex-direction:column; gap:3px;"></div>
                </div>

                <!-- RIGHT PANEL: Meters + filters -->
                <div class="report-panel-right">

                    <div class="mt-2" style="display:grid;grid-template-columns:130px 1fr;gap:6px 10px;align-items:center;font-size:.9rem;color:#6c757d;">

                        <span style="white-space:nowrap;">Column usage:</span>
                        <div class="d-flex align-items-center gap-2">
                            <div style="flex:1;height:6px;background:#e9ecef;overflow:hidden;">
                                <div id="colMeterFill" style="height:100%;width:0%;transition:width .3s,background .3s;"></div>
                            </div>
                            <span id="colMeterPct" style="min-width:32px;text-align:right;font-weight:600;">0%</span>
                            <span id="colMeterText" style="white-space:nowrap;"></span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-fonts me-1"></i>Est. font size:</span>
                        <div class="d-flex align-items-center gap-2">
                            <span id="fontSizeBadge" style="background:#198754;">10 pt</span>
                            <span id="fontSizeNote"></span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-phone-landscape me-1"></i>Orientation:</span>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <div class="form-check form-check-inline mb-0">
                                <input class="form-check-input" type="radio" name="reportOrientation" id="orientLandscape" value="L" checked>
                                <label class="form-check-label" for="orientLandscape">Landscape</label>
                            </div>
                            <div class="form-check form-check-inline mb-0">
                                <input class="form-check-input" type="radio" name="reportOrientation" id="orientPortrait" value="P">
                                <label class="form-check-label" for="orientPortrait">Portrait</label>
                            </div>
                            <span id="orientWarn" style="font-size:.85rem;color:#fd7e14;display:none;">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Columns may be clipped in portrait
                            </span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-sliders me-1"></i>Font size override:</span>
                        <div class="d-flex align-items-center gap-2">
                            <select id="fontSizeOverride" class="form-select form-select-sm" style="max-width:110px;">
                                <option value="">Auto</option>
                                <?php foreach ([3,4,5,6,7,8,9,10,11,12,13,14,16] as $fs): ?>
                                    <option value="<?= $fs ?>"><?= $fs ?> pt</option>
                                <?php endforeach; ?>
                            </select>
                            <span style="font-size:.85rem;color:#9ca3af;">Leave Auto to let the PDF pick the best size</span>
                        </div>

                        <span style="white-space:nowrap;"><i class="bi bi-card-heading me-1"></i>Report Title:</span>
                        <div>
                            <input type="text" id="reportTitleInput" class="form-control form-control-sm mb-2"
                                value="ALL RESIDENTS" placeholder="ALL RESIDENTS" style="max-width:280px;">
                        </div>
                    </div>

                    <div id="colWarningBanner" class="mt-2" style="display:none;">
                        <div id="colWarningInner" class="d-flex align-items-start gap-2 p-2 rounded" style="font-size:.9rem;">
                            <i id="colWarningIcon" class="bi" style="font-size:1rem;flex-shrink:0;margin-top:1px;"></i>
                            <div>
                                <div id="colWarningTitle" class="fw-semibold mb-1"></div>
                                <div id="colWarningSub" style="opacity:.85;"></div>
                            </div>
                        </div>
                    </div>

                    <hr class="hr-full-bleed">

                    <div class="panel-section-title"><i class="bi bi-funnel-fill"></i> Filters</div>
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Municipality</label>
                            <select id="reportMuniFilter" class="form-select form-select-sm">
                                <option value="">All Municipalities</option>
                                <?php foreach ($municipalities as $m): ?>
                                    <option value="<?= htmlspecialchars($m) ?>"><?= htmlspecialchars($m) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Barangay</label>
                            <select id="reportBrgyFilter" class="form-select form-select-sm" disabled>
                                <option value="">All Barangays</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Program</label>
                            <select id="reportAssistFilter" class="form-select form-select-sm">
                                <option value="">All Programs</option>
                                <?php foreach ($programs as $pg): ?>
                                    <option value="<?= htmlspecialchars($pg) ?>"><?= htmlspecialchars($pg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Sex</label>
                            <select id="reportSexFilter" class="form-select form-select-sm">
                                <option value="">All</option>
                                <option value="MALE">Male</option>
                                <option value="FEMALE">Female</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-semibold mb-1">Date From</label>
                            <input type="date" id="reportDateFrom" class="form-control form-control-sm">
                        </div>
                        <div class="col-6 mb-2">
                            <label class="form-label fw-semibold mb-1">Date To</label>
                            <input type="date" id="reportDateTo" class="form-control form-control-sm">
                        </div>
                    </div>

                    <hr class="hr-full-bleed">

                    <div class="d-flex flex-column gap-2">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportSpgFilter">
                            <label class="form-check-label fw-semibold" for="reportSpgFilter">
                                <i class="bi bi-person-check-fill text-success me-1"></i> SPG Voters Only
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportAssistOnlyFilter">
                            <label class="form-check-label fw-semibold" for="reportAssistOnlyFilter">
                                <i class="bi bi-gift-fill text-warning me-1"></i> With Assistance Only
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportHouseholdFilter">
                            <label class="form-check-label fw-semibold" for="reportHouseholdFilter">
                                <i class="bi bi-house-fill text-primary me-1"></i> Group by Household
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="reportHighlightHeadFilter">
                            <label class="form-check-label fw-semibold" for="reportHighlightHeadFilter">
                                <i class="bi bi-highlighter text-warning me-1"></i> Highlight Family Head
                            </label>
                        </div>
                    </div>
                </div><!-- /.report-panel-right -->

            </div><!-- /.modal-body -->

            <div class="modal-footer py-2 flex-shrink-0 gap-2" style="border-top:1px solid #dee2e6;">
                <button type="button" class="btn btn-sm btn-outline-danger me-auto d-flex align-items-center gap-1" id="reportResetBtn">
                    <i class="bi bi-arrow-counterclockwise"></i> Reset Filters
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary d-flex align-items-center gap-1" id="reportClearDates">
                    <i class="bi bi-x-circle"></i> Clear Dates
                </button>
                <button type="button" id="reportPrintBtn" class="btn btn-sm btn-outline-primary d-flex align-items-center gap-1">
                    <i class="bi bi-printer-fill"></i> Print PDF
                </button>
                <button type="button" id="reportExcelBtn" class="btn btn-sm btn-outline-success d-flex align-items-center gap-1">
                    <i class="bi bi-file-earmark-excel"></i> Export CSV
                </button>
            </div>

        </div>
    </div>
</div><!-- /#residentReportModal -->

<!-- Report data: inert JSON, parsed only when the modal is first opened -->
<script type="application/json" id="reportData"><?= $reportJson ?></script>

<script>
(function () {
    'use strict';

    // Local helpers (kept inside this closure so they never clash with the page's own)
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const readJson = id => JSON.parse(document.getElementById(id).textContent || '[]');

    const locationData  = window.sharedLocationData || {};
    let pdfCritical     = false;   // set by the font probe
    const isPortraitNow = () => document.querySelector('input[name="reportOrientation"]:checked')?.value === 'P';
    const maxSafeCols   = () => Math.floor(((isPortraitNow() ? 210 : 297) - 12) / 8);
    const warnThreshold = () => Math.ceil(maxSafeCols() * 0.80);

    const HEADERS = ['#','Full Name','Purok','Barangay','Municipality','Province','Sex','Birthday','Age',
                     'Civil Status','Relationship','Education','Occupation','Religion','Cellphone','Course',
                     'Status','Remarks','SPG','Assistance','Date Received'];

    const COLUMNS = [
        { idx:0,  label:'#',                      locked:true  },
        { idx:1,  label:'Full Name',              locked:true  },
        { idx:2,  label:'Purok',                  locked:false },
        { idx:3,  label:'Barangay',               locked:false },
        { idx:4,  label:'Municipality',           locked:false },
        { idx:5,  label:'Province',               locked:false },
        { idx:6,  label:'Sex',                    locked:false },
        { idx:7,  label:'Birthday',               locked:false },
        { idx:8,  label:'Age',                    locked:false },
        { idx:9,  label:'Civil Status',           locked:false },
        { idx:10, label:'Relationship',           locked:false },
        { idx:11, label:'Educational Attainment', locked:false },
        { idx:12, label:'Occupation',             locked:false },
        { idx:13, label:'Religion',               locked:false },
        { idx:14, label:'Cellphone No',           locked:false },
        { idx:15, label:'Course',                 locked:false },
        { idx:16, label:'Status',                 locked:false },
        { idx:17, label:'Remarks',                locked:false },
        { idx:18, label:'SPG',                    locked:false },
        { idx:19, label:'Assistance',             locked:false },
        { idx:20, label:'Date Received',          locked:false },
    ];

    /* Row = { c:[col1..col20], h, d, s, a, x, n } */
    let REPORT = null;
    let reportView = [];
    const cellVal = (row, ci) => ci === 0 ? String(row._i ?? '') : (row.c[ci - 1] ?? '');

    let visibleCols = new Set(COLUMNS.map(c => c.idx));
    const colCheckboxesEl = document.getElementById('columnCheckboxes');

    function buildColumnCheckboxes() {
        colCheckboxesEl.innerHTML = '';
        COLUMNS.forEach(col => {
            const wrapper = document.createElement('div');
            wrapper.className = 'form-check mb-0';
            wrapper.innerHTML = `
                <input class="form-check-input col-check" type="checkbox"
                    id="col_check_${col.idx}" value="${col.idx}"
                    ${visibleCols.has(col.idx) ? 'checked' : ''}
                    ${col.locked ? 'disabled' : ''}>
                <label class="form-check-label" for="col_check_${col.idx}"
                    style="cursor:${col.locked ? 'default' : 'pointer'};color:${col.locked ? '#aaa' : '#333'};">
                    ${col.label}
                </label>`;
            colCheckboxesEl.appendChild(wrapper);
        });
    }

    function syncVisibleColsFromCheckboxes() {
        visibleCols = new Set();
        colCheckboxesEl.querySelectorAll('.col-check').forEach(cb => {
            if (cb.checked) visibleCols.add(parseInt(cb.value));
        });
        COLUMNS.filter(c => c.locked).forEach(c => visibleCols.add(c.idx));
    }

    document.getElementById('colSelectAll').addEventListener('click', function () {
        colCheckboxesEl.querySelectorAll('.col-check:not([disabled])').forEach(cb => cb.checked = true);
        syncVisibleColsFromCheckboxes();
        onColumnChange();
    });
    document.getElementById('colSelectNone').addEventListener('click', function () {
        colCheckboxesEl.querySelectorAll('.col-check:not([disabled])').forEach(cb => cb.checked = false);
        syncVisibleColsFromCheckboxes();
        onColumnChange();
    });
    colCheckboxesEl.addEventListener('change', function (e) {
        if (e.target.classList.contains('col-check')) {
            syncVisibleColsFromCheckboxes();
            onColumnChange();
        }
    });

    document.getElementById('residentReportModal').addEventListener('shown.bs.modal', function () {
        if (REPORT === null) REPORT = readJson('reportData');
        buildColumnCheckboxes();
        filterReportTable();
        onColumnChange();
    });

    const colMeterFill     = document.getElementById('colMeterFill');
    const colMeterPct      = document.getElementById('colMeterPct');
    const colMeterText     = document.getElementById('colMeterText');
    const colWarningBanner = document.getElementById('colWarningBanner');
    const colWarningInner  = document.getElementById('colWarningInner');
    const colWarningIcon   = document.getElementById('colWarningIcon');
    const colWarningTitle  = document.getElementById('colWarningTitle');
    const colWarningSub    = document.getElementById('colWarningSub');
    const fontSizeBadge    = document.getElementById('fontSizeBadge');
    const fontSizeNote     = document.getElementById('fontSizeNote');
    const fontOverrideEl   = document.getElementById('fontSizeOverride');

    document.querySelectorAll('input[name="reportOrientation"]').forEach(el => {
        el.addEventListener('change', function () {
            updateColumnMeter();
            const orientWarn = document.getElementById('orientWarn');
            if (this.value === 'P') {
                orientWarn.style.display = colWarningBanner.style.display !== 'none' ? '' : 'none';
            } else {
                orientWarn.style.display = 'none';
            }
            scheduleFontProbe();
        });
    });

    let fontProbeTimer = null;

    function onColumnChange() {
        updateColumnMeter();
        scheduleFontProbe();
    }

    function updateColumnMeter() {
        const maxCols = maxSafeCols();
        const warnAt  = warnThreshold();
        const checked = document.querySelectorAll('#columnCheckboxes .col-check:checked').length;
        const pct     = Math.min(100, Math.round((checked / maxCols) * 100));

        colMeterPct.textContent  = pct + '%';
        colMeterText.textContent = checked + ' / ' + maxCols + ' safe';

        const overflow = checked > maxCols || pdfCritical;
        const caution  = !overflow && checked >= warnAt;

        colMeterFill.style.width      = pct + '%';
        colMeterFill.style.background = overflow ? '#dc3545' : caution ? '#fd7e14' : '#198754';

        if (overflow) {
            colWarningBanner.style.display = '';
            colWarningInner.style.cssText  = 'background:#fee2e2;border:1px solid #dc3545;color:#7f1d1d;font-size:.9rem;display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border-radius:2px;';
            colWarningIcon.className       = 'bi bi-exclamation-triangle-fill';
            if (checked > maxCols) {
                colWarningTitle.textContent = `Too many columns (${checked}) — font will be forced smaller`;
                colWarningSub.textContent   = `Safe maximum for A4 ${isPortraitNow() ? 'Portrait' : 'Landscape'} is ${maxCols} columns. Remove columns or use a wider paper size.`;
            } else {
                colWarningTitle.textContent = `Text is too small to read with ${checked} columns`;
                colWarningSub.textContent   = 'Remove wide columns (Remarks, Occupation, Education) or switch to Landscape.';
            }
        } else if (caution) {
            colWarningBanner.style.display = '';
            colWarningInner.style.cssText  = 'background:#fff3cd;border:1px solid #fd7e14;color:#6b3700;font-size:.9rem;display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border-radius:2px;';
            colWarningIcon.className       = 'bi bi-exclamation-circle-fill';
            colWarningTitle.textContent    = `Approaching column limit (${checked} of ${maxCols} safe)`;
            colWarningSub.textContent      = 'Readability may decrease. Consider removing low-priority columns.';
        } else {
            colWarningBanner.style.display = 'none';
        }
    }

    function applyManualFont() {
        const fs = parseFloat(fontOverrideEl.value);
        pdfCritical = false;
        updateColumnMeter();
        fontSizeBadge.textContent      = fs + ' pt (manual)';
        fontSizeBadge.style.background = fs < 6 ? '#dc3545' : fs < 7 ? '#fd7e14' : '#198754';
        fontSizeNote.style.color       = fs < 6 ? '#dc3545' : fs < 7 ? '#fd7e14' : '#6c757d';
        fontSizeNote.textContent       = fs < 6 ? 'Manual size — may be too small to read' : 'Manual size — the PDF will use this';
    }

    function scheduleFontProbe() {
        if (fontOverrideEl.value) { clearTimeout(fontProbeTimer); applyManualFont(); return; }
        clearTimeout(fontProbeTimer);
        fontSizeBadge.textContent      = '…';
        fontSizeBadge.style.background = '#6c757d';
        fontSizeNote.textContent       = '';

        fontProbeTimer = setTimeout(function () {
            const colIdxs = getVisibleColIdxs();
            const headers = colIdxs.map(ci => HEADERS[ci] || '').filter(Boolean);

            if (headers.length === 0) { fontSizeBadge.textContent = '—'; return; }

            const rowsData = reportView.slice(0, 80).map(row => colIdxs.map(ci => cellVal(row, ci)));

            const body = new URLSearchParams();
            body.append('probe',       '1');
            body.append('headers',     JSON.stringify(headers));
            body.append('rows',        JSON.stringify(rowsData));
            body.append('orientation', document.querySelector('input[name="reportOrientation"]:checked')?.value || 'L');

            fetch('/backend/reports/print_report.php', { method: 'POST', body })
                .then(r => r.json())
                .then(data => {
                    const fs = parseFloat(data.font_size);
                    fontSizeBadge.textContent = fs + ' pt';
                    pdfCritical = !!data.critical;
                    updateColumnMeter();

                    if (data.critical) {
                        const over = data.num_cols - Math.floor(data.avail / 8);
                        fontSizeBadge.style.background = '#dc3545';
                        fontSizeNote.style.color       = '#dc3545';
                        fontSizeNote.textContent       = over > 0
                            ? '\u26a0 Too small to read — remove ' + over + ' column(s)'
                            : '\u26a0 Too small to read — remove wide columns (Remarks, Occupation, Education) or fewer columns';
                    } else if (data.warning) {
                        fontSizeBadge.style.background = '#fd7e14';
                        fontSizeNote.style.color       = '#fd7e14';
                        fontSizeNote.textContent       = 'Small but printable — consider fewer columns';
                    } else {
                        fontSizeBadge.style.background = '#198754';
                        fontSizeNote.style.color       = '#6c757d';
                        fontSizeNote.textContent       = 'Good \u2014 fits comfortably on ' + data.paper;
                    }
                })
                .catch(() => {
                    fontSizeBadge.textContent      = '? pt';
                    fontSizeBadge.style.background = '#6c757d';
                    fontSizeNote.textContent       = 'Could not estimate font size';
                    fontSizeNote.style.color       = '#6c757d';
                });
        }, 350);
    }

    fontOverrideEl.addEventListener('change', scheduleFontProbe);

    // ── Filters ──────────────────────────────────────────────────────────
    const reportMuniFilter   = document.getElementById('reportMuniFilter');
    const reportBrgyFilter   = document.getElementById('reportBrgyFilter');
    const reportAssistFilter = document.getElementById('reportAssistFilter');
    const reportDateFrom     = document.getElementById('reportDateFrom');
    const reportDateTo       = document.getElementById('reportDateTo');
    const reportSpgFilter    = document.getElementById('reportSpgFilter');
    const reportAssistOnly   = document.getElementById('reportAssistOnlyFilter');
    const reportVisibleCount = document.getElementById('reportVisibleCount');

    reportMuniFilter.addEventListener('change', function () {
        reportBrgyFilter.innerHTML = '<option value="">All Barangays</option>';
        if (this.value && locationData[this.value]) {
            locationData[this.value].forEach(b => {
                const o = document.createElement('option'); o.value = b; o.textContent = b; reportBrgyFilter.appendChild(o);
            });
            reportBrgyFilter.disabled = false;
        } else {
            reportBrgyFilter.disabled = true;
        }
        filterReportTable();
    });

    [reportBrgyFilter, reportAssistFilter, reportDateFrom, reportDateTo,
     reportSpgFilter, reportAssistOnly,
     document.getElementById('reportSexFilter'),
     document.getElementById('reportHouseholdFilter')
    ].forEach(el => { if (el) el.addEventListener('change', filterReportTable); });

    document.getElementById('reportClearDates').addEventListener('click', function () {
        reportDateFrom.value = ''; reportDateTo.value = ''; filterReportTable();
    });

    document.getElementById('reportResetBtn').addEventListener('click', function () {
        reportMuniFilter.value = '';
        reportBrgyFilter.innerHTML = '<option value="">All Barangays</option>';
        reportBrgyFilter.disabled  = true;
        reportBrgyFilter.value     = '';
        reportAssistFilter.value   = '';
        reportDateFrom.value       = '';
        reportDateTo.value         = '';
        reportSpgFilter.checked    = false;
        reportAssistOnly.checked   = false;
        document.getElementById('reportHouseholdFilter').checked     = false;
        document.getElementById('reportHighlightHeadFilter').checked = false;
        document.getElementById('reportSexFilter').value             = '';
        filterReportTable();
    });

    /* Filters the in-memory array (no DOM work), sorts it, numbers it. */
    function filterReportTable() {
        if (REPORT === null) return;

        const filterMuni          = reportMuniFilter.value.trim();
        const filterBrgy          = reportBrgyFilter.value.trim();
        const filterAssist        = reportAssistFilter.value.toLowerCase().trim();
        const dateFrom            = reportDateFrom.value;
        const dateTo              = reportDateTo.value;
        const filterSpg           = reportSpgFilter.checked;
        const filterAssistOnlyVal = reportAssistOnly.checked;
        const filterHousehold     = document.getElementById('reportHouseholdFilter').checked;
        const filterSex           = (document.getElementById('reportSexFilter')?.value || '').trim();

        const matched = REPORT.filter(r => {
            if (filterMuni && r.c[3] !== filterMuni) return false;   // Municipality
            if (filterBrgy && r.c[2] !== filterBrgy) return false;   // Barangay
            if (filterAssist && !r.c[18].toLowerCase().includes(filterAssist)) return false;
            if (filterSpg && r.s !== 1) return false;
            if (filterSex && r.x !== filterSex) return false;
            if (filterAssistOnlyVal && r.a !== 1) return false;
            if (dateFrom || dateTo) {
                if (!r.d.length) return false;
                const ok = r.d.some(d => !(dateFrom && d < dateFrom) && !(dateTo && d > dateTo));
                if (!ok) return false;
            }
            return true;
        });

        let view;
        if (filterHousehold) {
            const groups = new Map();
            let orphan = 0;
            matched.forEach(r => {
                const key = r.h !== '' ? r.h : ('__orphan_' + (orphan++));
                const isHead = (r.c[9] || '').trim().toUpperCase() === 'HOUSEHOLD HEAD';
                if (!groups.has(key)) groups.set(key, { head: null, members: [] });
                if (isHead) groups.get(key).head = r; else groups.get(key).members.push(r);
            });
            const sorted = [...groups.values()].sort((a, b) =>
                ((a.head || a.members[0])?.n || '').localeCompare((b.head || b.members[0])?.n || ''));
            view = [];
            sorted.forEach(g => { if (g.head) view.push(g.head); g.members.forEach(m => view.push(m)); });
        } else {
            view = matched.slice().sort((a, b) => (a.n || '').localeCompare(b.n || ''));
        }

        view.forEach((r, i) => { r._i = i + 1; });
        reportView = view;
        if (reportVisibleCount) reportVisibleCount.textContent = view.length.toLocaleString();
        scheduleFontProbe();
    }

    function getVisibleColIdxs() {
        return [...visibleCols].sort((a, b) => a - b);
    }

    function requireAddress(action) {
        const muniVal = reportMuniFilter.value.trim();
        const brgyVal = reportBrgyFilter.value.trim();
        if (muniVal && brgyVal) return true;
        Swal.fire({
            icon: 'warning',
            title: 'Address Required',
            html: !muniVal && !brgyVal
                ? 'Please select a <b>Municipality</b> and <b>Barangay</b> before ' + action + '.'
                : !muniVal
                    ? 'Please select a <b>Municipality</b> before ' + action + '.'
                    : 'Please select a <b>Barangay</b> before ' + action + '.',
            confirmButtonColor: '#2631fd',
            confirmButtonText: 'OK'
        });
        return false;
    }

    const openPdf = blob => {
        const url = URL.createObjectURL(blob);
        window.open(url, '_blank');
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    };

    // ── Print PDF ────────────────────────────────────────────────────────
    document.getElementById('reportPrintBtn').addEventListener('click', function () {
        if (!requireAddress('printing')) return;

        const colIdxs  = getVisibleColIdxs();
        const headers  = colIdxs.map(ci => HEADERS[ci] || '');
        const rowsData = reportView.map(row => colIdxs.map(ci => cellVal(row, ci)));

        // Address columns are always appended to the PDF if not already chosen
        const ADDRESS_IDXS  = [3, 4, 5].filter(ci => !colIdxs.includes(ci));
        const mergedHeaders = [...headers, ...ADDRESS_IDXS.map(ci => HEADERS[ci])];
        const mergedRows    = reportView.map((row, i) => [...rowsData[i], ...ADDRESS_IDXS.map(ci => cellVal(row, ci))]);

        const body = new URLSearchParams();
        const fontOverride = fontOverrideEl.value;
        if (fontOverride) body.append('font_size_override', fontOverride);
        body.append('rows',            JSON.stringify(mergedRows));
        body.append('headers',         JSON.stringify(mergedHeaders));
        body.append('title',           document.getElementById('reportTitleInput').value.trim() || 'ALL RESIDENTS');
        body.append('orientation',     document.querySelector('input[name="reportOrientation"]:checked')?.value || 'L');
        body.append('highlight_heads', document.getElementById('reportHighlightHeadFilter').checked ? '1' : '0');
        body.append('group_household', document.getElementById('reportHouseholdFilter').checked ? '1' : '0');

        fetch('/backend/reports/print_report.php', { method: 'POST', body })
            .then(res => {
                const ct = res.headers.get('Content-Type') || '';
                if (ct.includes('application/json')) {
                    return res.json().then(data => {
                        if (!data.error) return;
                        const tableRows = data.cols.map(c =>
                            `<tr>
                                <td style="text-align:left;padding:3px 8px;">${esc(c.header)}</td>
                                <td style="padding:3px 8px;font-size:.8rem;">${esc(c.worst)}</td>
                                <td style="padding:3px 8px;">${c.has} mm</td>
                                <td style="padding:3px 8px;color:#dc2626;">${c.needed} mm</td>
                            </tr>`
                        ).join('');

                        Swal.fire({
                            icon: 'warning',
                            title: '\u26a0 Some Columns May Be Clipped',
                            width: 680,
                            html: `
                                <p style="margin-bottom:10px;font-size:.88rem;">
                                    <b>${data.cols.length}</b> column(s) may overflow at
                                    <b>${data.font_used}pt</b> on <b>${data.paper}</b>
                                    (${data.available} mm available).
                                    You can still print — text in these columns may wrap tightly.
                                </p>
                                <table style="width:100%;border-collapse:collapse;font-size:.82rem;text-align:center;">
                                    <thead>
                                        <tr style="background:#fff3cd;">
                                            <th style="padding:4px 8px;text-align:left;">Column</th>
                                            <th style="padding:4px 8px;">Longest Value</th>
                                            <th style="padding:4px 8px;">Has (mm)</th>
                                            <th style="padding:4px 8px;">Needs (mm)</th>
                                        </tr>
                                    </thead>
                                    <tbody>${tableRows}</tbody>
                                </table>`,
                            showCancelButton: true,
                            confirmButtonColor: '#2631fd',
                            confirmButtonText: '<i class="bi bi-printer-fill me-1"></i> Print Anyway',
                            cancelButtonText: 'Cancel',
                        }).then(result => {
                            if (!result.isConfirmed) return;
                            const forceBody = new URLSearchParams(body);
                            forceBody.set('force', '1');
                            fetch('/backend/reports/print_report.php', { method: 'POST', body: forceBody })
                                .then(r => r.blob())
                                .then(openPdf)
                                .catch(() => Swal.fire('Error', 'Could not connect to the print server.', 'error'));
                        });
                    });
                }
                return res.blob().then(openPdf);
            })
            .catch(() => Swal.fire('Error', 'Could not connect to the print server.', 'error'));
    });

    // ── Export CSV ───────────────────────────────────────────────────────
    document.getElementById('reportExcelBtn').addEventListener('click', function () {
        if (!requireAddress('exporting')) return;

        const colIdxs = getVisibleColIdxs();
        const csvRows = [colIdxs.map(ci => HEADERS[ci] || '').join(',')];
        reportView.forEach(row => {
            csvRows.push(colIdxs.map(ci => {
                let t = cellVal(row, ci);
                if (t.includes(',') || t.includes('"') || t.includes('\n')) t = '"' + t.replace(/"/g, '""') + '"';
                return t;
            }).join(','));
        });
        const blob = new Blob([csvRows.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const url  = URL.createObjectURL(blob);
        const a    = document.createElement('a');
        a.href = url; a.download = 'report_export.csv'; a.click();
        URL.revokeObjectURL(url);
    });
})();
</script>