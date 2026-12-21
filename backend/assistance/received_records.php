<?php
// backend/pages/assistance/received_records.php
// Shows ONLY the recorded assistance of one person, with edit / delete.
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'], true)) {
    http_response_code(403);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Not allowed.']);
    } else {
        echo "<div class='alert alert-danger m-3'>Not allowed.</div>";
    }
    exit;
}

$db = getDB();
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

/* ── Audit logger (same setup as received.php) ── */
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

/* ── UPDATE RECORD ── */
if (isset($_POST['update_id'])) {
    header('Content-Type: application/json');
    try {
        $rid          = intval($_POST['update_id']);
        $programName  = trim($_POST['program_name']  ?? '');
        $benefitType  = trim($_POST['benefit_type']  ?? '');
        $amount       = $_POST['amount']             ?? null;
        $dateReceived = $_POST['date_received']      ?? null;
        $remarks      = trim($_POST['remarks']       ?? '');

        if (!$rid)                               throw new Exception("Invalid record.");
        if ($programName === '')                 throw new Exception("Program name is required.");
        if ($benefitType === '')                 throw new Exception("Benefit type is required.");
        if ($amount === null || $amount === '')  throw new Exception("Amount is required.");
        if (!is_numeric($amount))                throw new Exception("Amount must be a valid number.");
        if (empty($dateReceived))                throw new Exception("Date received is required.");

        $pre = $db->prepare("SELECT * FROM received_benefits WHERE id = ? AND person_id = ?");
        $pre->execute([$rid, $id]);
        $oldRow = $pre->fetch(PDO::FETCH_ASSOC);
        if (!$oldRow) throw new Exception("Record not found.");

        $up = $db->prepare("
            UPDATE received_benefits
            SET program_name = ?, benefit_type = ?, amount = ?, date_received = ?, remarks = ?
            WHERE id = ? AND person_id = ?
        ");
        $up->execute([$programName, $benefitType, $amount, $dateReceived, $remarks, $rid, $id]);

        $newRow = array_merge($oldRow, [
            'program_name'  => $programName,
            'benefit_type'  => $benefitType,
            'amount'        => $amount,
            'date_received' => $dateReceived,
            'remarks'       => $remarks,
        ]);
        if (method_exists($audit, 'logUpdate')) {
            $audit->logUpdate('received_benefits', $rid, $oldRow, $newRow);
        }

        echo json_encode(['success' => true]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ── DELETE RECORD ── */
if (isset($_POST['delete_id'])) {
    header('Content-Type: application/json');
    try {
        $rid = intval($_POST['delete_id']);

        $pre = $db->prepare("SELECT * FROM received_benefits WHERE id = ? AND person_id = ?");
        $pre->execute([$rid, $id]);
        $oldRow = $pre->fetch(PDO::FETCH_ASSOC);

        $del = $db->prepare("DELETE FROM received_benefits WHERE id = ? AND person_id = ?");
        $del->execute([$rid, $id]);

        if ($del->rowCount() > 0 && $oldRow) {
            $audit->logDelete('received_benefits', $rid, $oldRow);
        }
        echo json_encode(['success' => true]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/* ── Dropdown sources for the edit form ── */
$programs = $db->query("SELECT program_name FROM programs ORDER BY program_name ASC")
               ->fetchAll(PDO::FETCH_COLUMN);

$types = [];
try {
    $raw = $db->query("SELECT * FROM assistance_types ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($raw as $row) {
        foreach (['name', 'type_name', 'title', 'label'] as $try) {
            if (array_key_exists($try, $row) && trim($row[$try]) !== '') {
                $types[] = trim($row[$try]);
                break;
            }
        }
    }
    sort($types, SORT_STRING | SORT_FLAG_CASE);
} catch (Throwable $e) {
    $types = ['Cash', 'Goods', 'Food', 'Medical', 'Educational', 'Other'];
}

/* ── Records ── */
$g = $db->prepare("
    SELECT * FROM received_benefits
    WHERE person_id = ?
    ORDER BY date_received DESC, id DESC
");
$g->execute([$id]);
$benefits = $g->fetchAll(PDO::FETCH_ASSOC);

$selfUrl = strtok($_SERVER['PHP_SELF'] ?? '/backend/pages/assistance/received_records.php', '?');
?>
<style>
#recordsWrap td { vertical-align: middle; }
#recordsWrap table, #recordsWrap th, #recordsWrap td { border-radius: 0 !important; }
#recordsWrap .rec-btn {
    display: inline-flex; align-items: center; justify-content: center;
    width: 28px; height: 28px; padding: 0;
}
#recordsWrap .rec-btn i { font-size: 1rem; line-height: 1; }
#recordsWrap .rec-remarks-btn { padding: 0 .4rem; }
#recordsWrap td { padding-top: .25rem; padding-bottom: .25rem; }
.rec-scroll { max-height: 50vh; overflow-y: auto; }
.rec-scroll thead th { position: sticky; top: 0; z-index: 1; }
</style>

<div class="modal-header" style="background:#fff;border-bottom:1px solid #dee2e6;">
    <h5 class="modal-title">
        Assistance Records —
        <?= htmlspecialchars($person['last_name']) ?>,
        <?= htmlspecialchars($person['first_name']) ?>
        <?= htmlspecialchars($person['middle_name'] ?? '') ?>
        <?= htmlspecialchars($person['name_ext'] ?? '') ?>
    </h5>
    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>

<div class="modal-body" style="background:#fff;">
  <div class="rec-scroll">
    <div id="recordsWrap">
        <p class="text-muted small mb-2">Recorded assistance (<?= count($benefits) ?>)</p>
        <?php if ($benefits): ?>
        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle mb-0">
                <thead class="table-primary">
                    <tr>
                        <th class="text-center">#</th>
                        <th class="text-center">PROGRAM</th>
                        <th class="text-center">TYPE</th>
                        <th class="text-center">AMOUNT</th>
                        <th class="text-center">DATE</th>
                        <th class="text-center">REMARKS</th>
                        <th class="text-center" style="width:100px;">ACTION</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($benefits as $i => $b):
                    $rec = [
                        'id'            => (int)$b['id'],
                        'program_name'  => $b['program_name'] ?? '',
                        'benefit_type'  => $b['benefit_type'] ?? '',
                        'amount'        => $b['amount'] ?? '',
                        'date_received' => !empty($b['date_received']) ? date('Y-m-d', strtotime($b['date_received'])) : '',
                        'remarks'       => $b['remarks'] ?? '',
                    ];
                    $rm = trim($b['remarks'] ?? '');
                ?>
                    <tr>
                        <td class="text-center"><?= $i + 1 ?></td>
                        <td class="text-center"><?= htmlspecialchars($b['program_name']) ?></td>
                        <td class="text-center"><?= htmlspecialchars($b['benefit_type']) ?></td>
                        <td class="text-center"><?= $b['amount'] !== null && $b['amount'] !== '' ? '₱ ' . number_format($b['amount'], 2) : '-' ?></td>
                        <td class="text-center"><?= !empty($b['date_received']) ? date('m/d/Y', strtotime($b['date_received'])) : '-' ?></td>
                        <td class="text-center">
                            <?php if ($rm !== ''): ?>
                            <button type="button" class="btn btn-sm btn-outline-primary rounded-0 rec-remarks-btn"
                                    data-program="<?= htmlspecialchars($b['program_name'] ?? '', ENT_QUOTES) ?>"
                                    data-remarks="<?= htmlspecialchars($rm, ENT_QUOTES) ?>">
                                <i class="bi bi-chat-left-text"></i> View
                            </button>
                            <?php else: ?>-<?php endif; ?>
                        </td>
                        <td class="text-center">
                            <div class="d-flex gap-1 justify-content-center">
                                <button type="button" class="btn btn-outline-warning rounded-0 rec-btn recEditBtn" title="Edit"
                                        data-record="<?= htmlspecialchars(json_encode($rec), ENT_QUOTES) ?>">
                                    <i class="bi bi-pencil-square"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger rounded-0 rec-btn recDeleteBtn" title="Delete"
                                        data-id="<?= (int)$b['id'] ?>">
                                    <i class="bi bi-trash3"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <p class="text-muted small mb-0">No assistance recorded yet.</p>
        <?php endif; ?>
    </div>
  </div>
</div>

<div class="modal-footer" style="background:#fff;">
    <button type="button" class="btn btn-secondary rounded-0" data-bs-dismiss="modal">Close</button>
</div>

<script>
(function () {
const URL_SELF = <?= json_encode($selfUrl) ?>;
const PID      = <?= json_encode($id) ?>;
const PROGRAMS = <?= json_encode(array_values($programs)) ?>;
const TYPES    = <?= json_encode(array_values($types)) ?>;

function esc(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

function reload() {
    $('#recordsWrap').load(URL_SELF + '?id=' + PID + ' #recordsWrap > *');
}

/* Release Bootstrap's focus trap while a SweetAlert is open, restore after */
function swalFree(opts) {
    const el = document.querySelector('.modal.show');
    const bs = el ? bootstrap.Modal.getInstance(el) : null;
    if (el) el.removeAttribute('aria-modal');
    if (bs && bs._focustrap) bs._focustrap.deactivate();
    return Swal.fire(Object.assign({ heightAuto: false, backdrop: false, allowOutsideClick: false }, opts))
        .then(function (r) {
            if (bs && bs._focustrap) bs._focustrap.activate();
            if (el) el.setAttribute('aria-modal', 'true');
            return r;
        });
}

function options(list, current) {
    const items = list.slice();
    if (current && items.indexOf(current) === -1) items.unshift(current);
    return items.map(v => `<option value="${esc(v)}" ${v === current ? 'selected' : ''}>${esc(v)}</option>`).join('');
}

/* ── Edit ── */
$(document).off('click.recEdit').on('click.recEdit', '.recEditBtn', function () {
    const r = JSON.parse(this.getAttribute('data-record'));

    swalFree({
        title: 'Edit Assistance',
        width: 520,
        html: `
            <table class="table table-bordered table-sm text-start align-middle mb-0">
                <tr><th style="width:32%">Program</th>
                    <td><select id="re_program" class="form-select form-select-sm">${options(PROGRAMS, r.program_name)}</select></td></tr>
                <tr><th>Type</th>
                    <td><select id="re_type" class="form-select form-select-sm">${options(TYPES, r.benefit_type)}</select></td></tr>
                <tr><th>Amount</th>
                    <td><input id="re_amount" type="number" step="0.01" min="0" class="form-control form-control-sm" value="${esc(r.amount)}"></td></tr>
                <tr><th>Date Received</th>
                    <td><input id="re_date" type="date" class="form-control form-control-sm" value="${esc(r.date_received)}"></td></tr>
                <tr><th>Remarks</th>
                    <td><textarea id="re_remarks" rows="3" class="form-control form-control-sm">${esc(r.remarks)}</textarea></td></tr>
            </table>`,
        showCancelButton: true,
        confirmButtonText: 'Save Changes',
        focusConfirm: false,
        preConfirm: function () {
            const v = {
                program_name:  $('#re_program').val(),
                benefit_type:  $('#re_type').val(),
                amount:        $('#re_amount').val(),
                date_received: $('#re_date').val(),
                remarks:       $('#re_remarks').val().trim()
            };
            if (!v.program_name)  { Swal.showValidationMessage('Program is required.'); return false; }
            if (!v.benefit_type)  { Swal.showValidationMessage('Type is required.'); return false; }
            if (v.amount === '' || isNaN(v.amount)) { Swal.showValidationMessage('Enter a valid amount.'); return false; }
            if (!v.date_received) { Swal.showValidationMessage('Date is required.'); return false; }
            return v;
        }
    }).then(function (res) {
        if (!res.isConfirmed) return;
        const data = Object.assign({ update_id: r.id }, res.value);
        $.ajax({
            url: URL_SELF + '?id=' + PID, type: 'POST', data: data, dataType: 'json',
            success: function (out) {
                if (out.success) {
                    Swal.fire({ icon: 'success', title: 'Updated!', width: 'auto', timer: 1400, showConfirmButton: false });
                    reload();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: out.error || 'Could not update.' });
                }
            },
            error: function (xhr) {
                Swal.fire({ icon: 'error', title: 'Server Error', text: 'HTTP ' + xhr.status });
            }
        });
    });
});

/* ── Delete ── */
$(document).off('click.recDel').on('click.recDel', '.recDeleteBtn', function () {
    const rid = $(this).data('id');
    swalFree({
        icon: 'warning',
        title: 'Delete record?',
        text: 'This assistance record will be permanently removed.',
        showCancelButton: true,
        confirmButtonText: 'Yes, Delete',
        confirmButtonColor: '#dc3545'
    }).then(function (res) {
        if (!res.isConfirmed) return;
        $.ajax({
            url: URL_SELF + '?id=' + PID, type: 'POST', data: { delete_id: rid }, dataType: 'json',
            success: function (out) {
                if (out.success) {
                    Swal.fire({ icon: 'success', title: 'Deleted!', width: 'auto', timer: 1400, showConfirmButton: false });
                    reload();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: out.error || 'Could not delete.' });
                }
            },
            error: function (xhr) {
                Swal.fire({ icon: 'error', title: 'Server Error', text: 'HTTP ' + xhr.status });
            }
        });
    });
});

/* ── Remarks viewer ── */
$(document).off('click.recRem').on('click.recRem', '.rec-remarks-btn', function () {
    swalFree({
        title: 'Remarks' + (this.dataset.program ? ' — ' + this.dataset.program : ''),
        text: this.dataset.remarks,
        confirmButtonText: 'Close'
    });
});
})();
</script>