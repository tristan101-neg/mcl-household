<?php
/**
 * includes/lists.php
 * Editable dropdown lists (stored in table `list_options`).
 * Table is auto-created and seeded with the old hard-coded values on first use.
 */

const LIST_META = [
    'educational_attainment' => ['label' => 'Educational Attainment', 'upper' => true,  'import' => null],
    'occupation'             => ['label' => 'Occupation',             'upper' => true,  'import' => 'occupation'],
    'course'                 => ['label' => 'Course / Strand',        'upper' => true,  'import' => 'course'],
    'relationship'           => ['label' => 'Relationship',           'upper' => false, 'import' => null],
    'civil_status'           => ['label' => 'Marital Status',         'upper' => true,  'import' => null],
];

// Values add.php has logic for — cannot be renamed or deleted.
const LIST_PROTECTED = [
    'relationship' => ['Household Head', 'Spouse', 'Other'],
];

function listDefaults(): array {
    return [
        'educational_attainment' => [
            'NO FORMAL EDUCATION','ELEMENTARY LEVEL','ELEMENTARY GRADUATE',
            'HIGH SCHOOL LEVEL','HIGH SCHOOL GRADUATE',
            'SENIOR HIGH SCHOOL LEVEL','SENIOR HIGH SCHOOL GRADUATE',
            'COLLEGE LEVEL','COLLEGE GRADUATE','VOCATIONAL / TECHNICAL','POST GRADUATE',
        ],
        'occupation' => [],
        'course'     => [],
        'relationship' => [
            'Household Head','Spouse','Son','Daughter','Father','Mother',
            'Father-in-Law','Mother-in-Law','Son-in-Law','Daughter-in-Law',
            'Brother','Sister','Grandfather','Grandmother','Grandchild',
            'Nephew','Niece','Uncle','Aunt','Cousin','Boarder','House Helper','Other',
        ],
        'civil_status' => ['SINGLE','MARRIED','WIDOWED','SEPARATED','LIVE-IN'],
    ];
}

function ensureListTable(PDO $db): void {
    static $done = false;
    if ($done) return;
    $exists = $db->query("SHOW TABLES LIKE 'list_options'")->fetchColumn();
    if (!$exists) {
        $db->exec("CREATE TABLE list_options (
            id INT AUTO_INCREMENT PRIMARY KEY,
            list_key VARCHAR(40) NOT NULL,
            value VARCHAR(120) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            UNIQUE KEY uq_list_value (list_key, value),
            KEY idx_list_sort (list_key, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ins = $db->prepare("INSERT IGNORE INTO list_options (list_key, value, sort_order) VALUES (?,?,?)");
        foreach (listDefaults() as $key => $vals) {
            foreach ($vals as $i => $v) $ins->execute([$key, $v, $i + 1]);
        }
    }
    $done = true;
}

/** Returns plain array of strings for a list. Falls back to defaults on DB error. */
function getListOptions(string $key): array {
    try {
        $db = getDB();
        ensureListTable($db);
        $st = $db->prepare("SELECT value FROM list_options WHERE list_key = ? ORDER BY sort_order, id");
        $st->execute([$key]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        error_log('getListOptions: ' . $e->getMessage());
        return listDefaults()[$key] ?? [];
    }
}

/** Ensures a record's current value still shows in the dropdown even if removed from the list. */
function withCurrent(array $list, ?string $current): array {
    $current = trim((string)$current);
    if ($current !== '') {
        foreach ($list as $v) if (strcasecmp($v, $current) === 0) return $list;
        $list[] = $current;
    }
    return $list;
}