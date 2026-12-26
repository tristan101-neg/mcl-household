<?php
// backend/residents/members_table.php
// Loaded into #membersModal. Lists household members with a checkbox to pick the Household Head.
session_start();
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/lists.php';

if (!in_array($_SESSION['role'] ?? '', ['encoder', 'admin'])) {
    http_response_code(403);
    echo "<div class='alert alert-danger m-3'>Not allowed.</div>";
    exit;
}

$householdId = isset($_GET['household_id']) ? (int) $_GET['household_id'] : 0;
if (!$householdId) {
    echo "<div class='p-3'>Invalid request.</div>";
    exit;
}

try {
    $db = getDB();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stmt = $db->prepare("
        SELECT id, last_name, first_name, middle_name, name_ext, relationship, sex, age, birthday
        FROM persons
        WHERE household_id = ?
        ORDER BY (LOWER(relationship) IN ('household head','family head')) DESC, age DESC
    ");
    $stmt->execute([$householdId]);
    $members = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    echo "<div class='p-3 text-danger'>Query error: " . htmlspecialchars($e->getMessage()) . "</div>";
    exit;
}

if (!$members) {
    echo "<div class='p-3'>No members found for this household.</div>";
    exit;
}

function memAge(array $m): string {
    if (!empty($m['age']) && (int) $m['age'] > 0) return (string) (int) $m['age'];
    if (empty($m['birthday'])) return '';
    try {
        $b = new DateTime($m['birthday']);
        $t = new DateTime('today');
        return $b > $t ? '' : (string) $t->diff($b)->y;
    } catch (Exception $e) {
        return '';
    }
}

$isHead = fn(array $m): bool =>
    in_array(strtolower(trim($m['relationship'] ?? '')), ['household head', 'family head'], true);

$currentHeadId = 0;
foreach ($members as $m) {
    if ($isHead($m)) { $currentHeadId = (int) $m['id']; break; }
}

// Relationship choices come from the Lists tab (list_options). Change 'relationship' if your list_key differs.
const REL_LIST_KEY = 'relationship';
$relOptions = [];
try {
    if (function_exists('ensureListTable')) ensureListTable($db);
    $ls = $db->prepare("SELECT value FROM list_options WHERE list_key = ? ORDER BY sort_order, id");
    $ls->execute([REL_LIST_KEY]);
    $relOptions = $ls->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
    $relOptions = [];
}
// A former head can't stay a head
$relOptions = array_values(array_filter($relOptions, fn($v) =>
    !in_array(strtolower(trim($v)), ['household head', 'family head'], true)));
if (!$relOptions) {
    $relOptions = ['Spouse', 'Son', 'Daughter', 'Father', 'Mother', 'Sibling', 'Grandparent', 'Grandchild', 'Other'];
}
?>
<style>
/* iPad and laptop screens: the window uses 90% of the screen width.
   Phones and large desktop monitors keep the normal size. */
@media (min-width:768px) and (max-width:1600px) {
    #membersModal .modal-dialog { width:90%; max-width:90%; margin-left:auto; margin-right:auto; }
}

/* Leave Blank: gray outline, blue on hover. While turned on it is red and says "Change".
   !important keeps the site-wide button styles from overriding these colors. */
#oldHeadBlankBtn { min-width:122px; }
#oldHeadBlankBtn:hover, #oldHeadBlankBtn:focus-visible { background:#2631fd !important; border-color:#2631fd !important; color:#fff !important; }
#oldHeadBlankBtn[aria-pressed="true"] { background:#f11616 !important; border-color:#f11616 !important; color:#fff !important; }
#oldHeadBlankBtn[aria-pressed="true"]:hover { background:#c90f0f !important; border-color:#c90f0f !important; }
</style>
<div class="modal-header" style="background:#fff;border-bottom:1px solid #dee2e6;">
    <h5 class="modal-title">Household Members</h5>
    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>

<div class="modal-body" id="membersBody" style="background:#fff;"
     data-household-id="<?= $householdId ?>"
     data-current-head="<?= $currentHeadId ?>">

    <p class="text-muted small mb-2">Tick one member to make them the Household Head.</p>

    <div class="table-responsive">
        <table class="table table-bordered table-sm align-middle mb-0">
            <thead class="table-primary">
                <tr>
                    <th class="text-center" style="width:70px;">HEAD</th>
                    <th>NAME</th>
                    <th class="text-center">RELATIONSHIP</th>
                    <th class="text-center">GENDER</th>
                    <th class="text-center">AGE</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($members as $m):
                $mid  = (int) $m['id'];
                $head = ($mid === $currentHeadId);
                $name = trim(
                    ($m['last_name'] ?? '') . ', ' .
                    ($m['first_name'] ?? '') . ' ' .
                    ($m['middle_name'] ?? '') . ' ' .
                    ($m['name_ext'] ?? '')
                );
                $name = trim(preg_replace('/\s+/', ' ', $name), ' ,');
            ?>
                <tr class="<?= $head ? 'table-warning' : '' ?>">
                    <td class="text-center">
                        <input type="checkbox" class="form-check-input head-check"
                               style="width:1.2rem;height:1.2rem;cursor:pointer;"
                               data-id="<?= $mid ?>" <?= $head ? 'checked' : '' ?>>
                    </td>
                    <td class="text-start"><?= htmlspecialchars($name) ?></td>
                    <td class="text-center"><?= htmlspecialchars($m['relationship'] ?? '') ?></td>
                    <td class="text-center"><?= htmlspecialchars($m['sex'] ?? '') ?></td>
                    <td class="text-center"><?= htmlspecialchars(memAge($m)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($currentHeadId): ?>
    <div id="oldHeadWrap" class="mt-3 d-none">
        <label for="oldHeadRel" class="form-label small mb-1">
            Current head will become (relationship to the new head)
        </label>
        <div class="input-group">
            <select id="oldHeadRel" class="form-select rounded-0">
                <option value="">— Select —</option>
                <?php foreach ($relOptions as $o): ?>
                    <option value="<?= htmlspecialchars($o, ENT_QUOTES) ?>"><?= htmlspecialchars($o) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" id="oldHeadBlankBtn" class="btn btn-outline-secondary rounded-0"
                    aria-pressed="false" title="Save the current head with an empty relationship">Leave Blank</button>
        </div>
    </div>
    <?php endif; ?>
</div>

<div class="modal-footer" style="background:#fff;">
    <button type="button" class="btn btn-secondary rounded-0" data-bs-dismiss="modal">Close</button>
    <button type="button" id="saveHeadBtn" class="btn btn-primary rounded-0" disabled>
        <i class="bi bi-check2-circle me-1"></i> Save Head
    </button>
</div>

<script>
(function () {
    const body        = document.getElementById('membersBody');
    const saveBtn     = document.getElementById('saveHeadBtn');
    const oldWrap     = document.getElementById('oldHeadWrap');
    const oldRel      = document.getElementById('oldHeadRel');
    const blankBtn    = document.getElementById('oldHeadBlankBtn');
    let   leaveBlank  = false;   // true = save the old head with an empty relationship
    const householdId = body.dataset.householdId;
    const currentHead = body.dataset.currentHead;
    const checks      = body.querySelectorAll('.head-check');

    function selectedId() {
        const c = body.querySelector('.head-check:checked');
        return c ? c.dataset.id : '';
    }

    function refresh() {
        const sel     = selectedId();
        const changed = sel !== '' && sel !== currentHead;
        saveBtn.disabled = !changed;
        if (oldWrap) oldWrap.classList.toggle('d-none', !(changed && currentHead !== '0'));
    }

    checks.forEach(function (c) {
        c.addEventListener('change', function () {
            if (c.checked) checks.forEach(o => { if (o !== c) o.checked = false; });
            refresh();
        });
    });

    // "Leave Blank" turns it on, "Change" turns it off; picking a relationship turns it off
    function setBlank(on) {
        leaveBlank = on;
        if (on) oldRel.value = '';
        oldRel.options[0].textContent = on ? '— Blank (no relationship) —' : '— Select —';
        blankBtn.textContent = on ? 'Change' : 'Leave Blank';
        blankBtn.title = on ? 'Pick a relationship instead' : 'Save the current head with an empty relationship';
        blankBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    if (blankBtn && oldRel) {
        blankBtn.addEventListener('click', function () { setBlank(!leaveBlank); });
        oldRel.addEventListener('change', function () { setBlank(false); });
    }

    saveBtn.addEventListener('click', function () {
        const newHead = selectedId();
        if (!newHead || newHead === currentHead) return;

        if (oldRel && !oldRel.value && !leaveBlank) {
            Swal.fire({ icon: 'warning', title: 'Select relationship',
                        text: 'Choose what the current head becomes, or click Leave Blank.' });
            return;
        }

        saveBtn.disabled = true;
        $.ajax({
            url: '../residents/set_head_api.php',
            type: 'POST',
            dataType: 'json',
            data: {
                household_id: householdId,
                new_head_id: newHead,
                old_head_relationship: oldRel ? oldRel.value : ''
            }
        }).done(function (res) {
            if (!res.success) {
                saveBtn.disabled = false;
                Swal.fire({ icon: 'error', title: 'Error', text: res.message || 'Could not save.' });
                return;
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('membersModal')).hide();
            document.dispatchEvent(new Event('household:updated'));
            Swal.fire({ icon: 'success', title: 'Saved', text: res.message || 'Household head updated.',
                        confirmButtonColor: '#198754' });
        }).fail(function (xhr) {
            saveBtn.disabled = false;
            Swal.fire({ icon: 'error', title: 'Error',
                        text: (xhr.responseJSON && xhr.responseJSON.message) || 'Network error.' });
        });
    });

    refresh();
})();
</script>