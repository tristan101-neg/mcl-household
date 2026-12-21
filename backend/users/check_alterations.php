<?php

// Check alteration from audit_logs table for navbar alert

date_default_timezone_set('Asia/Manila');
session_start();
require_once __DIR__ . '/../../includes/config.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    session_write_close();
    http_response_code(401);
    echo json_encode([]);
    exit;
}

// Read what we need from the session, then release the session lock
// right away so other requests from this user are not blocked while
// the database work below runs.
$myId = (int) $_SESSION['user_id'];
session_write_close();

/** Build "Last, First Middle" from a persons row. */
function formatPersonName(array $p): string
{
    $ln = $p['last_name']   ?? '';
    $fn = $p['first_name']  ?? '';
    $mn = $p['middle_name'] ?? '';
    return trim($ln . ($ln ? ', ' : '') . $fn . ($mn ? ' ' . $mn : ''));
}

try {
    $db = getDB();
    $db->exec("SET time_zone = '+08:00'");

    $since = date('Y-m-d H:i:s', strtotime('-1 day'));

    $stmt = $db->prepare("
        SELECT
            al.id, al.action, al.table_name, al.record_id, al.created_at,
            al.old_values, al.new_values,
            u.first_name, u.last_name, u.username,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.username) AS device_name,
            (al.user_id = ?) AS is_mine,
            al.ip_address
        FROM audit_logs al
        JOIN users u ON u.id = al.user_id
        LEFT JOIN audit_log_dismissals d
            ON d.audit_log_id = al.id AND d.user_id = ?
        WHERE al.action IN ('INSERT','UPDATE','DELETE')
        AND al.created_at >= ?
        AND d.id IS NULL
        ORDER BY al.created_at DESC
        LIMIT 30
    ");
    $stmt->execute([$myId, $myId, $since]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ---- Pass 1: decode JSON and collect every person id we may need ----
    $personIds = [];
    foreach ($rows as &$row) {
        $old = $row['old_values'] ? (json_decode($row['old_values'], true) ?: []) : [];
        $new = $row['new_values'] ? (json_decode($row['new_values'], true) ?: []) : [];
        $row['_old'] = $old;
        $row['_new'] = $new;

        if ($row['table_name'] === 'persons' && !empty($row['record_id'])) {
            $personIds[(int) $row['record_id']] = true;
        }
        if ($row['table_name'] === 'received_benefits') {
            $src = $row['action'] === 'DELETE' ? $old : $new;
            if (!empty($src['person_id'])) {
                $personIds[(int) $src['person_id']] = true;
            }
        }
    }
    unset($row);

    // ---- One query for all persons instead of one per row ----
    $persons = [];
    if ($personIds) {
        $ids = array_keys($personIds);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $pStmt = $db->prepare("
            SELECT id, first_name, last_name, middle_name,
                   barangay, city_municipality, province
            FROM persons
            WHERE id IN ($in)
        ");
        $pStmt->execute($ids);
        foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $persons[(int) $p['id']] = $p;
        }
    }

    // ---- Pass 2: build summary / detail / record_name ----
    foreach ($rows as &$row) {
        $old = $row['_old'];
        $new = $row['_new'];

        // Short one-line summary for the collapsed row.
        $row['summary'] = null;
        if ($row['action'] === 'UPDATE' && $old && $new) {
            $changed = [];
            foreach ($new as $field => $newVal) {
                $oldVal = $old[$field] ?? null;
                if ($oldVal != $newVal) {
                    $changed[] = "$field: \"$oldVal\" → \"$newVal\"";
                }
            }
            $row['summary'] = implode(', ', array_slice($changed, 0, 3));
        }

        // Full plain-text detail for the click-to-expand view — every
        // field, not just the first 3, and includes unchanged fields too
        // so the full record state is visible. id/created_at are internal
        // bookkeeping columns, not meaningful "changes" to show an admin.
        $hiddenFields = ['id', 'created_at'];
        $row['detail'] = [];
        if ($row['action'] === 'INSERT') {
            foreach ($new as $field => $val) {
                if (in_array($field, $hiddenFields, true)) continue;
                $row['detail'][] = ['field' => $field, 'old' => null, 'new' => $val, 'changed' => true];
            }
        } elseif ($row['action'] === 'DELETE') {
            foreach ($old as $field => $val) {
                if (in_array($field, $hiddenFields, true)) continue;
                $row['detail'][] = ['field' => $field, 'old' => $val, 'new' => null, 'changed' => true];
            }
        } elseif ($row['action'] === 'UPDATE') {
            $fields = array_unique(array_merge(array_keys($old), array_keys($new)));
            foreach ($fields as $field) {
                if (in_array($field, $hiddenFields, true)) continue;
                $oldVal = $old[$field] ?? null;
                $newVal = $new[$field] ?? null;
                $row['detail'][] = [
                    'field'   => $field,
                    'old'     => $oldVal,
                    'new'     => $newVal,
                    'changed' => $oldVal != $newVal,
                ];
            }
        }

        // Resolve a human-readable name for the affected record, when available.
        $row['record_name'] = '';
        if ($row['table_name'] === 'persons') {
            $src  = $row['action'] === 'DELETE' ? $old : $new;
            $name = formatPersonName($src);

            // old/new_values may only contain the changed fields (not a full
            // row snapshot), so fall back to the preloaded person row when
            // name parts are missing — covers UPDATEs that didn't touch the name.
            if ($name === '' && !empty($row['record_id'])) {
                $p = $persons[(int) $row['record_id']] ?? null;
                if ($p) {
                    $name = formatPersonName($p);
                }
            }

            $row['record_name'] = $name;
        }

        // received_benefits rows reference a person via person_id — resolve
        // that to a readable name (swapped in place of the raw numeric id)
        // and insert an address row right after it.
        if ($row['table_name'] === 'received_benefits') {
            $src      = $row['action'] === 'DELETE' ? $old : $new;
            $personId = $src['person_id'] ?? null;

            if (!empty($personId) && isset($persons[(int) $personId])) {
                $p       = $persons[(int) $personId];
                $name    = formatPersonName($p);
                $address = implode(', ', array_filter([
                    $p['barangay'] ?? '',
                    $p['city_municipality'] ?? '',
                    $p['province'] ?? '',
                ]));
                $row['record_name'] = $name;

                $newDetail = [];
                foreach ($row['detail'] as $d) {
                    if ($d['field'] === 'person_id') {
                        $d['field'] = 'name';
                        if ($d['old'] !== null) $d['old'] = $name;
                        if ($d['new'] !== null) $d['new'] = $name;
                        $newDetail[] = $d;

                        $newDetail[] = [
                            'field'   => 'address',
                            'old'     => $row['action'] === 'DELETE' ? ($address !== '' ? $address : null) : null,
                            'new'     => $row['action'] !== 'DELETE' ? ($address !== '' ? $address : null) : null,
                            'changed' => true,
                        ];
                    } else {
                        $newDetail[] = $d;
                    }
                }
                $row['detail'] = $newDetail;
            }
        }

        if (empty($row['device_name'])) {
            $row['device_name'] = 'Unknown device';
        }

        unset($row['old_values'], $row['new_values'], $row['_old'], $row['_new']);
    }
    unset($row);

    echo json_encode($rows);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([]);
}