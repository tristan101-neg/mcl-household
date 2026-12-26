<?php
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

$db = getDB();

$programs = $db->query("
    SELECT program_name
    FROM programs
    ORDER BY program_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// ── Assistance types, pulled from DB (same source as add.php) ──────────────
$assistanceTypesList = [];
try {
    $raw = $db->query("SELECT * FROM assistance_types ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($raw as $row) {
        $labelCol = null;
        foreach (['name', 'type_name', 'title', 'label'] as $try) {
            if (array_key_exists($try, $row) && trim($row[$try]) !== '') {
                $labelCol = $try;
                break;
            }
        }
        if (!$labelCol) continue;
        $assistanceTypesList[] = trim($row[$labelCol]);
    }
    sort($assistanceTypesList, SORT_STRING | SORT_FLAG_CASE);
} catch (Throwable $e) {
    // Fallback so the form still works if the table doesn't exist yet
    $assistanceTypesList = ['Cash','Goods','Food','Medical','Educational','Other'];
}

$id = intval($_GET['id'] ?? 0);

if (!$id) {
    echo "<div class='p-4'>Invalid request.</div>";
    exit;
}

$stmt = $db->prepare("SELECT * FROM persons WHERE id = ?");
$stmt->execute([$id]);
$person = $stmt->fetch();

if (!$person) {
    echo "<div class='p-4'>Person not found.</div>";
    exit;
}

/* ── AUDIT LOGGER ──────────────────────────────────────────────────────────
   Writes one row to audit_logs per INSERT/UPDATE/DELETE.
   user_id is the id of the logged-in account, confirmed against the users
   table — never a client-supplied value. device_name is filled by
   AuditLogger from the users table. */
$sessionUserId = (int)($_SESSION['user_id'] ?? 0);
$uStmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
$uStmt->execute([$sessionUserId]);
$logUserId = (int)$uStmt->fetchColumn();

if (!$logUserId && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Session expired. Please log in again.']);
    exit;
}

$audit = new AuditLogger($db, $logUserId ?: null);

/* ── DELETE BENEFIT ── */
if (isset($_POST['delete_id'])) {
    header('Content-Type: application/json');
    try {
        $deleteId = intval($_POST['delete_id']);

        // Capture the row before it's gone, so the audit trail keeps a
        // record of what was deleted (old_values), not just that it was.
        $preDelete = $db->prepare("SELECT * FROM received_benefits WHERE id = ? AND person_id = ?");
        $preDelete->execute([$deleteId, $id]);
        $oldRow = $preDelete->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("DELETE FROM received_benefits WHERE id = ? AND person_id = ?");
        $stmt->execute([$deleteId, $id]);

        if ($stmt->rowCount() > 0 && $oldRow) {
            $audit->logDelete('received_benefits', $deleteId, $oldRow);
        }

        echo json_encode(['success' => true]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ── SAVE BENEFIT ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        if (!$id || $id <= 0) throw new Exception("Invalid person ID.");

        $programName  = trim($_POST['program_name']  ?? '');
        $benefitType  = trim($_POST['benefit_type']  ?? '');
        $description  = trim($_POST['description']   ?? '');
        $amount       = $_POST['amount']              ?? null;
        $dateReceived = $_POST['date_received']       ?? null;
        $remarks      = trim($_POST['remarks']        ?? '');

        if ($programName === '')                 throw new Exception("Program name is required.");
        if ($benefitType === '')                 throw new Exception("Benefit type is required.");
        if ($amount === null || $amount === '')  throw new Exception("Amount is required.");
        if (!is_numeric($amount))                throw new Exception("Amount must be a valid number.");
        if (empty($dateReceived))                throw new Exception("Date received is required.");

        $checkPerson = $db->prepare("SELECT COUNT(*) FROM persons WHERE id = ?");
        $checkPerson->execute([$id]);
        if ($checkPerson->fetchColumn() == 0) throw new Exception("Person does not exist.");

        $stmt = $db->prepare("
            INSERT INTO received_benefits
                (person_id, program_name, benefit_type, description, amount, date_received, remarks)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$id, $programName, $benefitType, $description, $amount, $dateReceived, $remarks]);

        $newId = (int) $db->lastInsertId();

        $audit->logInsert('received_benefits', $newId, [
            'person_id'     => $id,
            'program_name'  => $programName,
            'benefit_type'  => $benefitType,
            'description'   => $description,
            'amount'        => $amount,
            'date_received' => $dateReceived,
            'remarks'       => $remarks,
        ]);

        echo json_encode(['success' => true]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ── GET BENEFITS ── */
$getBenefits = $db->prepare("
    SELECT * FROM received_benefits
    WHERE person_id = ?
    ORDER BY date_received DESC, id DESC
");
$getBenefits->execute([$id]);
$benefits = $getBenefits->fetchAll();

function benefitBadge($type) {
    return '';
}

// ── Self URL: always resolves to the real path of this file, ─────────────
// so the AJAX calls below never depend on a guessed folder structure.
$selfUrl = strtok($_SERVER['PHP_SELF'] ?? '/backend/pages/assistance/received.php', '?');
?>

<style>
/* Tablet / iPad only: 90% of the screen width. The second line is the large iPad Pro
   in landscape (touch screen). Phones and desktops keep the normal modal size. */
@media (min-width:600px) and (max-width:1199.98px),
       (min-width:1200px) and (max-width:1400px) and (pointer:coarse) {
    .modal-dialog:has(#benefitForm) { max-width:90%; margin-left:auto; margin-right:auto; }
}

#benefitForm .form-control,
#benefitForm .form-select { margin: 0; border: none; box-shadow: none; border-radius: 0; }
#benefitForm .form-control:focus,
#benefitForm .form-select:focus { border: none; box-shadow: none; outline: none;}
#benefitForm table td { padding: 2px 6px; }

/* Light border around the modal, and the flat close button that fills the right corner
   and turns red on hover (same as view.php and add.php) */
.modal-content:has(#benefitForm) { border:1px solid #dcdcde; }
.rc-head { padding:0 0 0 1rem; min-height:52px; align-items:stretch; border-bottom:1px solid #dcdcde; }
.rc-head .modal-title { align-self:center; min-width:0; margin:0; padding:10px 12px 10px 0; overflow-wrap:anywhere; }
.rc-head .vm-close, .rm-head .vm-close {
    flex:none; align-self:stretch; width:52px; min-height:51px; margin:0 0 0 auto; padding:0;
    display:flex; align-items:center; justify-content:center;
    font-size:1rem; line-height:1; color:#1e1e1e;
    background:transparent; border:0; border-radius:0; cursor:pointer;
    transition:background .12s, color .12s;
}
.rc-head .vm-close { border-top-right-radius:var(--bs-modal-inner-border-radius, 0); }
.rc-head .vm-close:hover, .rc-head .vm-close:focus-visible,
.rm-head .vm-close:hover, .rm-head .vm-close:focus-visible { background:#f11616; color:#fff; outline:none; }

/* Delete button: fixed square, icon perfectly centered */
.deleteBenefitBtn {
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 38px;
    padding: 0 !important;
    line-height: 1;
}
.deleteBenefitBtn i {
    font-size: 1.3rem;
    line-height: 1;
    display: block;
}
#benefitHistoryWrapper td { vertical-align: middle; }

.badge { border-radius: 10px; padding: 3px 8px; }
#saveBenefitBtn { font-size: 1rem; }

/* Type column: badge fills the entire cell */
#benefitHistoryWrapper td.type-cell {
    padding: 0 !important;
    height: 1px; /* lets the flex child stretch to full row height */
}
#benefitHistoryWrapper td.type-cell .badge {
    display: flex !important;
    align-items: center;
    justify-content: center;
    width: 100% !important;
    height: 100%;
    border-radius: 0 !important;
    padding: 0.5rem !important;
    margin: 0 !important;
    font-size: 1rem;
    font-weight: 400;
    background: transparent !important;
    color: #000 !important;
}

#viewModal .modal-content:has(.three-body) { background: transparent !important; border: none !important; box-shadow: none !important; }

/* Scrollable body region only — header (outside this wrapper) stays fixed */
.modal-scroll-body {
    max-height: 50vh;
    overflow-y: auto;
}

/* Assistance History table: square corners everywhere */
#benefitHistoryWrapper .table-responsive,
#benefitHistoryWrapper table,
#benefitHistoryWrapper thead,
#benefitHistoryWrapper tbody,
#benefitHistoryWrapper tr,
#benefitHistoryWrapper th,
#benefitHistoryWrapper td,
#benefitHistoryWrapper thead th:first-child,
#benefitHistoryWrapper thead th:last-child,
#benefitHistoryWrapper tbody tr:last-child td:first-child,
#benefitHistoryWrapper tbody tr:last-child td:last-child {
    border-radius: 0 !important;
}
#benefitHistoryWrapper table {
    overflow: visible !important;
}

/* ── Remarks modals (view + edit): match the main modal's look ── */
.rm-overlay {
    position: fixed; inset: 0; z-index: 2000;
    background: rgba(0,0,0,.5);
    display: flex; align-items: center; justify-content: center;
    padding: 16px;
    animation: rmFade .15s ease-out;
}
.rm-box {
    background: #fff;
    width: 100%; max-width: 560px; max-height: 80vh;
    display: flex; flex-direction: column;
    border: 1px solid #dcdcde;
    border-radius: 0;
    box-shadow: none;
    animation: rmPop .18s ease-out;
}
.rm-head {
    display: flex; align-items: stretch; justify-content: space-between;
    flex: none; min-height: 52px; padding: 0 0 0 1rem;
    background: #fff;
    color: #212529;
    border-bottom: 1px solid #dcdcde;
}
.rm-title { align-self: center; min-width: 0; margin: 0; padding: 10px 12px 10px 0; overflow-wrap: anywhere; font-size: 1.25rem; font-weight: 500; line-height: 1.5; }
.rm-title i { margin-right: .5rem; }
.rm-body { padding: 1rem; overflow-y: auto; }
.rm-text {
    white-space: pre-wrap; word-break: break-word;
    font-size: 1rem; line-height: 1.6;
    background: #f8fafc; border: 1px solid #e2e8f0;
    padding: 12px 14px; min-height: 90px;
}
.rm-textarea {
    display: block; width: 100%;
    min-height: 150px; resize: vertical;
    font-size: 1rem; line-height: 1.5;
    border: 1px solid #ced4da !important;
    border-radius: 0 !important;
    padding: 10px 12px;
}
.rm-textarea:focus {
    outline: none;
    border-color: #86b7fe !important;
    box-shadow: none !important;
}
.rm-hint { font-size: .85rem; color: #6c757d; margin-top: 6px; }
.rm-foot {
    display: flex; justify-content: flex-end; gap: 8px;
    padding: .75rem 1rem;
    border-top: 1px solid #dee2e6;
}
.rm-foot .btn { border-radius: 0; min-width: 90px; font-size: 1rem; }
@keyframes rmFade { from { opacity: 0; } to { opacity: 1; } }
@keyframes rmPop  { from { transform: scale(.96); opacity: 0; } to { transform: scale(1); opacity: 1; } }
</style>

<!-- MODAL HEADER -->
<div class="modal-header rc-head bg-white text-dark">
    <h5 class="modal-title">
        <i class="bi bi-box-seam me-2"></i>
        Received Assistance —
        <?= htmlspecialchars($person['last_name']) ?>,
        <?= htmlspecialchars($person['first_name']) ?>
        <?= htmlspecialchars($person['middle_name']) ?>
        <?= htmlspecialchars($person['name_ext']) ?>
    </h5>
    <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
</div>

<!-- MODAL BODY -->
<div class="modal-body p-0">
  <div class="modal-scroll-body">

    <h6 class="fw-bold m-3 mb-0">ADD ASSISTANCE</h6>

    <form id="benefitForm" class="p-3 pb-0" novalidate>

        <table class="table table-bordered table-sm align-middle mb-3">
            <tr>
                <th style="width:25%">Assistance Name <span class="text-danger">*</span></th>
                <td colspan="3">
                    <select name="program_name" class="form-select form-select-sm" required>
                        <option value="">— Select Program —</option>
                        <?php foreach ($programs as $p): ?>
                        <option value="<?= htmlspecialchars($p['program_name']) ?>">
                            <?= htmlspecialchars($p['program_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback">Please select a program.</div>
                </td>
            </tr>
            <tr>
                <th>Assistance Type <span class="text-danger">*</span></th>
                <td>
                    <select name="benefit_type" class="form-select form-select-sm" required>
                        <option value="">— Select —</option>
                        <?php foreach ($assistanceTypesList as $t): ?>
                        <option value="<?= htmlspecialchars($t) ?>"><?= htmlspecialchars($t) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback">Please select a benefit type.</div>
                </td>
                <th style="width:15%">Amount <span class="text-danger">*</span></th>
                <td>
                    <input type="number" step="0.01" min="0" name="amount"
                           class="form-control form-control-sm"
                           placeholder="0.00" required>
                    <div class="invalid-feedback">Please enter an amount.</div>
                </td>
            </tr>
            <tr>
                <th>Date Received <span class="text-danger">*</span></th>
                <td>
                    <input type="date" name="date_received"
                           class="form-control form-control-sm" required>
                    <div class="invalid-feedback">Please select a date.</div>
                </td>
                <th>Remarks</th>
                <td>
                    <input type="text" name="remarks"
                        class="form-control form-control-sm"
                        placeholder="Click to add remarks (optional)"
                        readonly
                        style="cursor:pointer;text-overflow:ellipsis;">
                </td>
            </tr>
        </table>

        <div class="mb-3">
            <button type="submit" class="btn btn-success btn-sm" id="saveBenefitBtn">
                Save Assistance
            </button>
        </div>

    </form>

    <hr>

    <div id="benefitHistoryWrapper" class="mx-3">
        <h6 class="fw-bold mb-2">ASSISTANCE HISTORY (<?= count($benefits) ?>)</h6>
        <?php if ($benefits): ?>
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle">
                <thead class="table-primary">
                    <tr>
                        <th class="text-center">#</th>
                        <th class="text-center">Program</th>
                        <th class="text-center">Type</th>
                        <th class="text-center">Amount</th>
                        <th class="text-center">Date</th>
                        <th class="text-center">Remarks</th>
                        <th class="text-center" style="width:90px;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($benefits as $i => $b): ?>
                    <tr>
                        <td class="text-center"><?= $i + 1 ?></td>
                        <td class="text-center"><?= htmlspecialchars($b['program_name']) ?></td>
                        <td class="text-center type-cell">
                            <span class="badge <?= benefitBadge($b['benefit_type']) ?>">
                                <?= htmlspecialchars($b['benefit_type']) ?>
                            </span>
                        </td>
                        <td class="text-center">
                            <?= $b['amount'] ? '₱ ' . number_format($b['amount'], 2) : '-' ?>
                        </td>
                        <td class="text-center">
                            <?= $b['date_received'] ? date('m/d/Y', strtotime($b['date_received'])) : '-' ?>
                        </td>
                        <td class="text-center">
                            <?php $rm = trim($b['remarks'] ?? ''); ?>
                            <?php if ($rm !== ''): ?>
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary view-remarks-btn"
                                        style="white-space:nowrap;"
                                        data-program="<?= htmlspecialchars($b['program_name'] ?? '') ?>"
                                        data-remarks="<?= htmlspecialchars($rm) ?>">
                                    <i class="bi bi-chat-left-text"></i> View
                                </button>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <button type="button"
                                class="btn btn-outline-danger btn-sm deleteBenefitBtn"
                                data-id="<?= $b['id'] ?>">
                                <i class="bi bi-trash3"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <p class="text-muted small">No benefits recorded yet.</p>
        <?php endif; ?>
    </div>

  </div>
</div>

<script>
(function () {
/* ── Real URL of this file, injected by PHP — always correct, ────────────
   no matter what folder received.php physically lives in. */
const RECEIVED_URL = <?= json_encode($selfUrl) ?>;
const PERSON_ID     = <?= json_encode($id) ?>;

/* ── Alerts: same animated images as add.php (embedded, no files needed) ──
   success → green check circle, error → red X circle, warning → yellow "!" square.
   Any other icon (e.g. info / question) keeps SweetAlert's built-in one. */
var ALERT_SVG = {"warning-square": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><rect x=\"14\" y=\"14\" width=\"92\" height=\"92\" fill=\"#fff8e1\" stroke=\"#ffc107\" stroke-width=\"3\"/></g><path class=\"d\" style=\"--l:30\" d=\"M60 40 V66\" stroke=\"#1e1e1e\" stroke-width=\"7\"/><rect class=\"f\" style=\"animation-delay:.6s\" x=\"56.5\" y=\"78\" width=\"7\" height=\"7\" fill=\"#1e1e1e\"/></svg>", "error-circle": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><circle cx=\"60\" cy=\"60\" r=\"46\" fill=\"#f11616\"/></g><path class=\"d\" style=\"--l:50\" d=\"M43 43 L77 77\" stroke=\"#fff\" stroke-width=\"7\"/><path class=\"d\" style=\"--l:50;animation-delay:.45s\" d=\"M77 43 L43 77\" stroke=\"#fff\" stroke-width=\"7\"/></svg>", "success-circle": "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"120\" height=\"120\" viewBox=\"0 0 120 120\" fill=\"none\" stroke-linecap=\"square\" stroke-linejoin=\"miter\"><style>.d{stroke-dasharray:var(--l);stroke-dashoffset:var(--l);animation:draw .45s .25s ease-out forwards}.f{opacity:0;animation:fade .3s ease-out forwards}.p{transform-origin:60px 60px;animation:pop .35s ease-out}@keyframes draw{to{stroke-dashoffset:0}}@keyframes fade{to{opacity:1}}@keyframes pop{0%{transform:scale(.6);opacity:0}70%{transform:scale(1.06)}100%{transform:scale(1);opacity:1}}</style><g class=\"p\"><circle cx=\"60\" cy=\"60\" r=\"46\" fill=\"#198754\"/></g><path class=\"d\" style=\"--l:80\" d=\"M38 61 L53 76 L83 45\" stroke=\"#fff\" stroke-width=\"7\"/></svg>"};
var ALERT_IMG = { success: 'success-circle', error: 'error-circle', warning: 'warning-square' };

// A unique comment each time makes the browser treat it as a new image,
// so the draw-in animation plays on every popup.
function svgUrl(name) {
    return 'data:image/svg+xml;charset=utf-8,' +
        encodeURIComponent('<!--' + Date.now() + '-->' + ALERT_SVG[name]);
}

function fire(opts) {
    opts = Object.assign({}, opts);
    var img = ALERT_IMG[opts.icon];
    if (img && ALERT_SVG[img]) {
        delete opts.icon;
        opts.imageUrl    = svgUrl(img);
        opts.imageWidth  = 96;
        opts.imageHeight = 96;
        opts.imageAlt    = img;
    }
    opts.customClass = Object.assign({ popup: 'rounded-0' }, opts.customClass || {});
    return Swal.fire(opts);
}

/* ── Save Benefit ── */
$('#benefitForm').on('submit', function (e) {
    e.preventDefault();

    const form = this;
    const btn  = $('#saveBenefitBtn');

    if (!form.checkValidity()) {
        $(form).find(':input').each(function () {
            if (!this.checkValidity()) $(this).addClass('is-invalid');
        });
        fire({
            icon : 'warning',
            title: 'Required Fields',
            text : 'Please fill in all required fields before saving.'
        });
        return;
    }

    $(form).find('.is-invalid').removeClass('is-invalid');

    btn.prop('disabled', true)
       .html('<span class="spinner-border spinner-border-sm me-1"></span>Saving…');

    $.ajax({
        url      : RECEIVED_URL + '?id=' + PERSON_ID,
        type     : 'POST',
        data     : $(this).serialize(),
        dataType : 'json',
        success: function (res) {
            if (res.success) {
                fire({
                    icon : 'success',
                    title: 'Saved!',
                    text : 'Benefit record has been saved successfully.',
                    width: 'auto'
                });
                form.reset();
                $(form).find('.is-invalid').removeClass('is-invalid');
                $('#benefitHistoryWrapper').load(RECEIVED_URL + '?id=' + PERSON_ID + ' #benefitHistoryWrapper > *');
            } else {
                fire({
                    icon : 'error',
                    title: 'Error',
                    text : res.error ?? 'Could not save the record. Please try again.'
                });
            }
        },
        error: function (xhr) {
            fire({
                icon : 'error',
                title: 'Server Error',
                text : 'Server error occurred (HTTP ' + xhr.status + '). Please try again.'
            });
        },
        complete: function () {
            btn.prop('disabled', false)
               .html('<i class="bi bi-save me-1"></i>Save Assistance');
        }
    });
});

$('#benefitForm').on('change input', ':input', function () {
    if (this.checkValidity()) $(this).removeClass('is-invalid');
});

/* ── Delete Benefit ── */
$(document).off('click.delbenefit').on('click.delbenefit', '.deleteBenefitBtn', function () {
    const deleteId = $(this).data('id');

    fire({
        icon             : 'warning',
        title            : 'Delete Benefit?',
        text             : 'This benefit record will be permanently removed and cannot be recovered.',
        showCancelButton : true,
        confirmButtonText: 'Yes, Delete',
        cancelButtonText : 'Cancel'
    }).then(function (result) {
        if (!result.isConfirmed) return;

        $.ajax({
            url      : RECEIVED_URL + '?id=' + PERSON_ID,
            type     : 'POST',
            data     : { delete_id: deleteId },
            dataType : 'json',
            success: function (res) {
                if (res.success) {
                    fire({
                        icon : 'success',
                        title: 'Deleted!',
                        text : 'Benefit record has been deleted.',
                        width: 'auto'
                    });
                    $('#benefitHistoryWrapper')
                        .load(RECEIVED_URL + '?id=' + PERSON_ID + ' #benefitHistoryWrapper > *');
                } else {
                    fire({
                        icon : 'error',
                        title: 'Error',
                        text : res.error ?? 'Could not delete the record.'
                    });
                }
            },
            error: function (xhr) {
                fire({
                    icon : 'error',
                    title: 'Error',
                    text : 'Delete failed (HTTP ' + xhr.status + '). Please try again.'
                });
            }
        });
    });
});

/* ── Remarks overlay (View button in the history table) ── */
function closeRemarksOverlay() {
    const o = document.getElementById('remarksOverlay');
    if (o) o.remove();
    document.removeEventListener('keydown', window._remarksEsc, true);
}
window._remarksEsc = function (e) {
    if (e.key === 'Escape') {
        e.stopPropagation();   // don't let Esc close the main modal too
        closeRemarksOverlay();
    }
};

/* Shared header builder for both remarks modals */
function buildRemarksHead(iconClass, titleText, onClose) {
    const head = document.createElement('div');
    head.className = 'rm-head';
    const title = document.createElement('h5');
    title.className = 'rm-title';
    const icon = document.createElement('i');
    icon.className = 'bi ' + iconClass;
    title.append(icon, document.createTextNode(titleText));
    const x = document.createElement('button');
    x.type = 'button';
    x.className = 'vm-close';
    x.innerHTML = '<i class="bi bi-x-lg"></i>';
    x.setAttribute('aria-label', 'Close');
    x.addEventListener('click', onClose);
    head.append(title, x);
    return head;
}

function showRemarksOverlay(titleText, text) {
    closeRemarksOverlay();

    const overlay = document.createElement('div');
    overlay.id = 'remarksOverlay';
    overlay.className = 'rm-overlay';

    const box = document.createElement('div');
    box.className = 'rm-box';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');

    const head = buildRemarksHead('bi-chat-left-text', titleText, closeRemarksOverlay);

    const body = document.createElement('div');
    body.className = 'rm-body';
    const content = document.createElement('div');
    content.className = 'rm-text';
    content.textContent = text;
    body.appendChild(content);

    const foot = document.createElement('div');
    foot.className = 'rm-foot';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn btn-secondary btn-sm';
    close.textContent = 'Close';
    close.addEventListener('click', closeRemarksOverlay);
    foot.appendChild(close);

    box.append(head, body, foot);
    overlay.appendChild(box);
    overlay.addEventListener('click', ev => { if (ev.target === overlay) closeRemarksOverlay(); });
    document.body.appendChild(overlay);
    document.addEventListener('keydown', window._remarksEsc, true);
}

// Delegated + namespaced: still works after the history table reloads,
// and reopening the modal won't stack duplicate handlers.
$(document).off('click.remarks').on('click.remarks', '.view-remarks-btn', function () {
    const program = this.dataset.program;
    showRemarksOverlay('Remarks' + (program ? ' — ' + program : ''), this.dataset.remarks);
});

/* ── Remarks editor (click the Remarks input to edit in a bigger box) ── */
let _editModalEl = null, _editBsModal = null;

function closeRemarksEditor() {
    const o = document.getElementById('remarksEditOverlay');
    if (o) o.remove();
    document.removeEventListener('keydown', window._remarksEditEsc, true);

    // Give the Bootstrap modal its focus trap back
    if (_editBsModal && _editBsModal._focustrap) _editBsModal._focustrap.activate();
    if (_editModalEl) _editModalEl.setAttribute('aria-modal', 'true');
    _editModalEl = _editBsModal = null;
}
window._remarksEditEsc = function (e) {
    if (e.key === 'Escape') {
        e.stopPropagation();   // don't close the main modal too
        closeRemarksEditor();
    }
};

function openRemarksEditor($input) {
    closeRemarksEditor();

    // Release the Bootstrap focus trap so the textarea can be typed in
    _editModalEl = document.querySelector('.modal.show');
    _editBsModal = _editModalEl ? bootstrap.Modal.getInstance(_editModalEl) : null;
    if (_editModalEl) _editModalEl.removeAttribute('aria-modal');
    if (_editBsModal && _editBsModal._focustrap) _editBsModal._focustrap.deactivate();

    const overlay = document.createElement('div');
    overlay.id = 'remarksEditOverlay';
    overlay.className = 'rm-overlay';

    const box = document.createElement('div');
    box.className = 'rm-box';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');

    const head = buildRemarksHead('bi-pencil-square', 'Edit Remarks', closeRemarksEditor);

    const body = document.createElement('div');
    body.className = 'rm-body';
    const ta = document.createElement('textarea');
    ta.className = 'form-control rm-textarea';
    ta.rows = 6;
    ta.placeholder = 'Type remarks here…';
    ta.value = $input.val() || '';
    const hint = document.createElement('div');
    hint.className = 'rm-hint';
    hint.textContent = 'Press Ctrl + Enter to apply.';
    body.append(ta, hint);

    const foot = document.createElement('div');
    foot.className = 'rm-foot';
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'btn btn-outline-secondary btn-sm';
    cancel.textContent = 'Cancel';
    cancel.addEventListener('click', closeRemarksEditor);
    const done = document.createElement('button');
    done.type = 'button';
    done.className = 'btn btn-primary btn-sm';
    done.innerHTML = '<i class="bi bi-check2 me-1"></i>Done';
    function apply() {
        // Collapse line breaks: the field is a single-line input
        $input.val(ta.value.replace(/\s*\n+\s*/g, ' ').trim()).trigger('input');
        closeRemarksEditor();
    }
    done.addEventListener('click', apply);
    ta.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); apply(); }
    });
    foot.append(cancel, done);

    box.append(head, body, foot);
    overlay.appendChild(box);
    overlay.addEventListener('click', ev => { if (ev.target === overlay) closeRemarksEditor(); });
    document.body.appendChild(overlay);
    document.addEventListener('keydown', window._remarksEditEsc, true);

    ta.focus();
    ta.setSelectionRange(ta.value.length, ta.value.length);   // cursor at the end
}

// Click, or Enter on the focused field, opens the editor
$(document).off('click.remarksEdit').on('click.remarksEdit', '#benefitForm [name="remarks"]', function () {
    openRemarksEditor($(this));
});
$(document).off('keydown.remarksEdit').on('keydown.remarksEdit', '#benefitForm [name="remarks"]', function (e) {
    if (e.key === 'Enter') {
        e.preventDefault();   // don't submit the form
        openRemarksEditor($(this));
    }
});
})();
</script>