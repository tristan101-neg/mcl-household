<?php
session_start();
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../audit/AuditLogger.php';

// ── Helpers ───────────────────────────────────────────────────────────────────
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function normaliseKey(string $s): string {
    return strtolower(trim(preg_replace('/\s+/', '_', $s)));
}

// ── Constants ─────────────────────────────────────────────────────────────────
const PERSON_COLS = [
    'Province'               => 'province',
    'Municipality'           => 'city_municipality',
    'Barangay'               => 'barangay',
    'Purok'                  => 'purok',
    'Last Name'              => 'last_name',
    'First Name'             => 'first_name',
    'Middle Name'            => 'middle_name',
    'Name Extension'         => 'name_ext',
    'Sex'                    => 'sex',
    'Civil Status'           => 'civil_status',
    'Birthday'               => 'birthday',
    'Age'                    => 'age',
    'Educational Attainment' => 'educational_attainment',
    'Occupation'             => 'occupation',
    'Religion'               => 'religion',
    'Status'                 => 'status',
    'Remarks'                => 'remarks',
    'Relationship'           => 'relationship',
];

const REQUIRED = [];

const DB_COLS = [
    'province', 'city_municipality', 'barangay', 'purok',
    'last_name', 'first_name', 'middle_name', 'name_ext',
    'sex', 'civil_status', 'birthday', 'age',
    'educational_attainment', 'occupation', 'religion',
    'status', 'remarks', 'relationship',
    'cellphone_no', 'course',
];

const CIVIL_STATUS_MAP = [
    'm'          => 'MARRIED',   's'         => 'SINGLE',
    'w'          => 'WIDOWED',   'sp'        => 'SEPARATED',
    'c'          => 'COHABITING','l'         => 'COHABITING',
    'di'         => 'DIVORCED',
    'married'    => 'MARRIED',   'single'    => 'SINGLE',
    'widow'      => 'WIDOWED',   'widower'   => 'WIDOWED',
    'widowed'    => 'WIDOWED',   'widow_er'  => 'WIDOWED',
    'separated'  => 'SEPARATED',
    'cohabiting' => 'COHABITING','live_in'   => 'COHABITING',
    'livein'     => 'COHABITING','live_in_partner' => 'COHABITING',
    'annulled'   => 'ANNULLED',
    'divorced'   => 'DIVORCED',
];

const VALID_REL = ['Family Head', 'Spouse', 'Son', 'Daughter', 'Other'];

$step    = (int)($_POST['step'] ?? $_GET['step'] ?? 1);
$errors  = [];
$success = '';

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

function splitXlsxName(string $raw): array {
    $raw = trim($raw);
    if ($raw === '') return ['', '', '', ''];
    $ext = '';
    if (strpos($raw, ',') !== false) {
        [$last, $rest] = explode(',', $raw, 2);
        $last  = trim($last);
        $rest  = trim($rest);
        if (preg_match('/\s+(jr\.?|sr\.?|ii|iii|iv|v)\.?\s*$/i', $rest, $m, PREG_OFFSET_CAPTURE)) {
            $ext  = strtoupper(rtrim($m[1][0], '.'));
            $rest = trim(substr($rest, 0, $m[0][1]));
        }
        $parts = preg_split('/\s+/', $rest, -1, PREG_SPLIT_NO_EMPTY);
        if (count($parts) === 0) return [$last, '', '', $ext];
        if (count($parts) === 1) return [$last, $parts[0], '', $ext];
        $middle = array_pop($parts);
        $first  = implode(' ', $parts);
        return [$last, $first, $middle, $ext];
    }
    $parts = preg_split('/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    if (preg_match('/^(jr\.?|sr\.?|ii|iii|iv|v)\.?$/i', end($parts))) {
        $ext = strtoupper(rtrim(array_pop($parts), '.'));
    }
    $last   = count($parts) ? array_pop($parts) : '';
    $first  = count($parts) ? array_shift($parts) : '';
    $middle = implode(' ', $parts);
    return [$last, $first, $middle, $ext];
}

function normaliseSex(string $raw): ?string {
    $v = strtoupper(trim(preg_replace('/\s+/', '', $raw)));
    if (in_array($v, ['MALE',   'M', 'LALAKI', 'LAL'], true)) return 'MALE';
    if (in_array($v, ['FEMALE', 'F', 'BABAE',  'BAB'], true)) return 'FEMALE';
    if (str_starts_with($v, 'MAL')) return 'MALE';
    if (str_starts_with($v, 'FEM')) return 'FEMALE';
    return null;
}

function parseDate(string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '' || $raw === '0') return null;

    // ISO format: YYYY-MM-DD (or with time suffix)
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) return substr($raw, 0, 10);

    // MM/DD/YYYY
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $m))
        return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);

    // MM-DD-YYYY — PHP's strtotime() treats dash dates as D-M-Y by default,
    // unlike slash dates which it reads as M-D-Y. That silently breaks on
    // any day > 12 written as month ("02-25-1978" → day=02, "month"=25 →
    // invalid → strtotime() returns false → birthday gets lost on import).
    // Your source files use dashes as MM-DD-YYYY, so handle it explicitly.
    if (preg_match('#^(\d{1,2})-(\d{1,2})-(\d{4})$#', $raw, $m))
        return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);

    $ts = strtotime($raw);
    return $ts ? date('Y-m-d', $ts) : null;
}


// ─────────────────────────────────────────────────────────────────────────────
// Birthday resolver. Replace your existing resolveExcelBirthday() with this.
// Changes: optional $order ('DMY' or 'MDY') for ambiguous slash dates, 2-digit
// years, checkdate() on every branch.
// LOGGING: error_log lines carry the Excel row number only — never the cell
// value or exception text (which may echo file data).
// ─────────────────────────────────────────────────────────────────────────────
function resolveExcelBirthday($raw, int $excelRowNum = 0, string $order = 'DMY'): ?string {
    if ($raw === null) return null;
 
    // Real date object
    if ($raw instanceof \DateTimeInterface) {
        return $raw->format('Y-m-d');
    }
 
    // Excel serial number (what PhpSpreadsheet returns for date-formatted cells)
    if (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric(trim($raw)))) {
        $num = (float) (is_string($raw) ? trim($raw) : $raw);
        if ($num > 0) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($num)->format('Y-m-d');
            } catch (\Throwable $e) {
                error_log("Birthday import: Excel row {$excelRowNum} — invalid date serial");
            }
        }
    }
 
    $str = trim((string) $raw);
    if ($str === '') return null;
 
    // ISO "YYYY-MM-DD"
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $str, $m)) {
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
 
    // Slash date, 4-digit or 2-digit year
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})$#', $str, $m)) {
        $a    = (int)$m[1];
        $b    = (int)$m[2];
        $year = (int)$m[3];
        if (strlen($m[3]) === 2) {
            // 03/15/38 → 1938 (a 2038 birthday is in the future), 03/15/05 → 2005
            $year += ($year > (int)date('y')) ? 1900 : 2000;
        }
 
        if     ($a > 12 && $b <= 12) { $day = $a; $mon = $b; }   // can only be DD/MM
        elseif ($b > 12 && $a <= 12) { $mon = $a; $day = $b; }   // can only be MM/DD
        elseif ($order === 'MDY')    { $mon = $a; $day = $b; }   // ambiguous → follow the file
        else                         { $day = $a; $mon = $b; }
 
        if (checkdate($mon, $day, $year)) {
            return sprintf('%04d-%02d-%02d', $year, $mon, $day);
        }
        error_log("Birthday import: Excel row {$excelRowNum} — invalid date");
        return null;
    }
 
    // Anything else (dash dates, month names…)
    $parsed = parseDate($str);
    if ($parsed === null) {
        error_log("Birthday import: Excel row {$excelRowNum} — unparseable date");
    }
    return $parsed;
}

// ─────────────────────────────────────────────────────────────────────────────
// Loads the workbook, then hands the rows to parseLeaderMemberRows().
// Replace your existing readXlsxLeaderMember() with this + the function below.
// ─────────────────────────────────────────────────────────────────────────────
function readXlsxLeaderMember(string $tmpFile, string $municipality = '', string $barangay = ''): array {
    require_once __DIR__ . '/../../vendor/autoload.php';
 
    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpFile);
    $rows = $spreadsheet->getActiveSheet()->toArray(null, false, false, false);
    return parseLeaderMemberRows($rows, $municipality, $barangay);
}
 
// Columns are found by HEADER NAME, not by fixed position, so it works for the
// layouts you have sent so far (with or without MIDDLE NAME / EXT columns,
// PRECINT NO. anywhere, one or two STREET columns, one or two header rows).
// The first LASTNAME/FIRST NAME/MIDDLE NAME/EXT/STREET column is the LEADER's,
// the second is the MEMBER's.
function parseLeaderMemberRows(array $rows, string $municipality = '', string $barangay = ''): array {
    $norm = fn($v) => preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim((string)$v), 'UTF-8'));
    $up   = function ($v): string {
        if (is_float($v) && floor($v) == $v) $v = (int)$v;        // 23.0 → "23"
        return mb_strtoupper(trim((string)$v), 'UTF-8');
    };
 
    // Header row = the row that contains LASTNAME twice (leader + member)
    $headerRowIdx = null;
    foreach ($rows as $i => $row) {
        $n = 0;
        foreach ($row as $v) {
            if (in_array($norm($v), ['LASTNAME', 'SURNAME'], true)) $n++;
        }
        if ($n >= 2) { $headerRowIdx = $i; break; }
    }
    if ($headerRowIdx === null) return [[], []];
 
    $synonyms = [
        'street'     => ['STREET', 'PUROK', 'SITIO'],
        'last'       => ['LASTNAME', 'SURNAME'],
        'first'      => ['FIRSTNAME', 'GIVENNAME'],
        'middle'     => ['MIDDLENAME'],
        'ext'        => ['EXT', 'EXTENSION', 'SUFFIX', 'NAMEEXT'],
        'birthday'   => ['BIRTHDATE', 'BITHDATE', 'BIRTHDAY', 'DATEOFBIRTH', 'DOB'],
        'age'        => ['AGE'],
        'sex'        => ['SEX', 'GENDER'],
        'civil'      => ['CIVILSTATUS'],
        'rel'        => ['RELATIONSHIP', 'RELATIONSHIPTOHEAD'],
        'contact'    => ['CONTACTNUMBER', 'CONTACTNO', 'CELLPHONE', 'CELLPHONENO', 'MOBILE', 'MOBILENO'],
        'precinct'   => ['PRECINTNO', 'PRECINTNUMBER', 'PRECINCTNO', 'PRECINCTNUMBER', 'PRECINT', 'PRECINCT'],
        'masterlist' => ['MASTERLISTNUMBER', 'MASTERLISTNO', 'MASTERLIST'],
        'idnum'      => ['IDNUMBER', 'IDNO', 'ID'],
        'idtype'     => ['IDTYPE', 'TYPEOFID', 'IDTYPES', 'VALIDID', 'TYPEOFVALIDID'],
        'occupation' => ['OCCUPATION'],
        'remarks'    => ['REMARKS', 'REMARK'],
    ];
 
    // Label of each column = header row, or the row above it when that cell is
    // empty (the sheet keeps PRECINT NO. / BIRTHDATE / SEX… on the upper row).
    $hdr   = $rows[$headerRowIdx];
    $above = $headerRowIdx > 0 ? $rows[$headerRowIdx - 1] : [];
    $cols  = [];
    $matchKey = function (string $label) use ($synonyms): ?string {
        if ($label === '') return null;
        foreach ($synonyms as $key => $names) {
            if (in_array($label, $names, true)) return $key;
        }
        return null;
    };
    for ($c = 0, $w = max(count($hdr), count($above)); $c < $w; $c++) {
        // header row first; if it's empty OR unrecognised, try the row above
        $key = $matchKey($norm($hdr[$c] ?? '')) ?? $matchKey($norm($above[$c] ?? ''));
        if ($key !== null) $cols[$key][] = $c;
    }
    $col = fn(string $key, int $n = 0): ?int => $cols[$key][$n] ?? null;
    $val = fn(array $row, ?int $c): string => $c === null ? '' : $up($row[$c] ?? '');
 
  $outHeaders = ['purok', 'last_name', 'first_name', 'middle_name', 'name_ext',
                'relationship', 'sex', 'civil_status', 'birthday', 'age',
                'educational_attainment', 'religion', 'cellphone_no',
                'city_municipality', 'barangay',
                'precinct_number', 'masterlist_number',
                'res_id', 'id_type',
                'occupation', 'remarks'];
 
    $municipality = $up($municipality);
    $barangay     = $up($barangay);
    $hasCityBrgy  = ($municipality !== '' && $barangay !== '');
 
    $dataRows = array_slice($rows, $headerRowIdx + 1, null, true);
 
    // Text dates like 07/20/1977: decide DD/MM or MM/DD from the whole file.
    // (a first number > 12 means DD/MM; a second number > 12 means MM/DD)
    $bdc = $col('birthday');
    $dmy = $mdy = 0;
    if ($bdc !== null) {
        foreach ($dataRows as $row) {
            $v = $row[$bdc] ?? null;
            if (is_string($v) && preg_match('#^(\d{1,2})/(\d{1,2})/#', trim($v), $m)) {
                if ((int)$m[1] > 12) $dmy++;
                elseif ((int)$m[2] > 12) $mdy++;
            }
        }
    }
    $order = ($mdy > $dmy) ? 'MDY' : 'DMY';
 
    $outRows       = [];
    $currentStreet = '';
 
    foreach ($dataRows as $i => $row) {
        $excelRowNum = $i + 1;
 
        $leaderLast  = $val($row, $col('last', 0));
        $leaderFirst = $val($row, $col('first', 0));
        $isHeadRow   = ($leaderLast !== '' && $leaderFirst !== '');
 
        if ($isHeadRow) {
            $last   = $leaderLast;
            $first  = $leaderFirst;
            $middle = $val($row, $col('middle', 0));
            $ext    = $val($row, $col('ext', 0));
            $street = $currentStreet = $val($row, $col('street', 0));
            $rel    = 'HOUSEHOLD HEAD';
        } else {
            $last   = $val($row, $col('last', 1));
            $first  = $val($row, $col('first', 1));
            if ($last === '' && $first === '') continue;      // blank / spacer row
            if (!$hasCityBrgy) continue;                      // same rule as before
            $middle = $val($row, $col('middle', 1));
            $ext    = $val($row, $col('ext', 1));
            $street = $val($row, $col('street', 1)) ?: $currentStreet;   // members inherit the head's street
            // CHANGED: empty relationship stays empty (no "OTHER" default)
            $rel    = $val($row, $col('rel'));
        }
 
        $bday = resolveExcelBirthday($row[$bdc] ?? null, $excelRowNum, $order);
        $age  = calculateAgeFromBirthday($bday) ?? (int)$val($row, $col('age'));
 
        $contact    = $val($row, $col('contact'));
        $idNumber   = $val($row, $col('idnum'));
        // Your sheet's CONTACT NUMBER column holds ID codes like "ARB-39992881".
        // A value with letters AND digits is an ID, not a phone number.
        if ($idNumber === '' && $contact !== '' && preg_match('/[A-Z]/', $contact) && preg_match('/\d/', $contact)) {
            $idNumber = $contact;
            $contact  = '';
        }
 
      $outRows[] = [
          $street, $last, $first, $middle, $ext,
          $rel, $val($row, $col('sex')), $val($row, $col('civil')), $bday ?? '', $age,
          '', '',
          $contact, $municipality, $barangay,
          $val($row, $col('precinct')), $val($row, $col('masterlist')),
          $idNumber, $val($row, $col('idtype')),
          $val($row, $col('occupation')), $val($row, $col('remarks')),
      ];
    }
 
    return [$outHeaders, $outRows];
}

// ── Age from birthday ─────────────────────────────────────────────────────
// Used at import time so the stored `age` column reflects the actual
// birthday whenever one is present, instead of relying on a hardcoded
// placeholder or a possibly-stale value from the source file.
function calculateAgeFromBirthday(?string $birthday): ?int {
    if (empty($birthday)) return null;
    try {
        $bday  = new DateTime($birthday);
        $today = new DateTime('today');
        if ($bday > $today) return null; // future date guard
        return (int) $today->diff($bday)->y;
    } catch (Exception $e) {
        return null;
    }
}

function buildAutoMap(array $headers): array {
    $map = [];
    foreach ($headers as $i => $h) {
        $key      = normaliseKey($h);
        $stripped = preg_replace('/^\d+[_.\s]+/', '', $key);
        $mapped   = AUTO_MAP[$key] ?? AUTO_MAP[$stripped] ?? '';
        if ($mapped === '') {
            $clean = strtolower(preg_replace('/^\d+[\s\.]+/', '', trim($h)));
            if (strpos($clean, 'name') !== false
                && strpos($clean, 'first')     === false
                && strpos($clean, 'last')      === false
                && strpos($clean, 'middle')    === false
                && strpos($clean, 'ext')       === false
                && strpos($clean, 'extension') === false
            ) {
                $mapped = '__fullname__';
            }
            if ($mapped === '' && strpos($clean, 'address') !== false) {
                $mapped = '__address__';
            }
        }
        $map[$i] = $mapped;
    }
    return $map;
}

function loadKnownBarangays(): array {
    // Try multiple possible locations
    $candidates = [
        __DIR__ . '/ph_municipal_brgy_2019v2.json',
        dirname(__DIR__) . '/ph_municipal_brgy_2019v2.json',
        __DIR__ . '/../../ph_municipal_brgy_2019v2.json',
    ];

    $path = null;
    foreach ($candidates as $c) {
        if (file_exists($c)) {
            $path = $c;
            break;
        }
    }

    if (!$path) return [];

    $decoded = json_decode(file_get_contents($path), true);
    if (!is_array($decoded)) return [];

    $result = [];
    foreach ($decoded as $muni => $brgys) {
        $result[strtoupper(trim($muni))] = array_map(
            fn($b) => strtoupper(trim($b)),
            $brgys
        );
    }
    return $result;
}

// ─────────────────────────────────────────────────────────────────────────────
// CHANGED: readUploadedFile() now forwards the selected municipality/barangay
// down to readXlsxLeaderMember() instead of letting it read them from the file.
// ─────────────────────────────────────────────────────────────────────────────
function readUploadedFile(string $tmpFile, string $origName, string $municipality = '', string $barangay = ''): array {
    return readXlsxLeaderMember($tmpFile, $municipality, $barangay);
}
function readCsv(string $tmpFile): array {
    $raw = file_get_contents($tmpFile);
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    file_put_contents($tmpFile, $raw);
    $handle  = fopen($tmpFile, 'r');
    $allRows = [];
    while (($row = fgetcsv($handle, 0, ',')) !== false) $allRows[] = $row;
    fclose($handle);
    if (count($allRows) > 0 && count($allRows[0]) === 1) {
        $handle  = fopen($tmpFile, 'r');
        $allRows = [];
        while (($row = fgetcsv($handle, 0, ';')) !== false) $allRows[] = $row;
        fclose($handle);
    }
    if (count($allRows) < 2) return [[], []];
    $headers = array_map('trim', $allRows[0]);
    $rows    = array_values(array_filter(
        array_slice($allRows, 1),
        fn($r) => (bool) array_filter(array_map('trim', $r), fn($v) => $v !== '')
    ));
    return [$headers, $rows];
}

function readXlsx(string $tmpFile): array {
    $script = <<<'PY'
import sys, json
import openpyxl
wb = openpyxl.load_workbook(sys.argv[1], data_only=True)
target = None
for name in wb.sheetnames:
    if 'consolidat' in name.lower():
        target = wb[name]
        break
if target is None:
    target = wb.active
rows = []
for row in target.iter_rows(values_only=True):
    rows.append(['' if v is None else str(v) for v in row])
print(json.dumps(rows))
PY;
    $scriptFile = sys_get_temp_dir() . '/xlsx_read_' . uniqid() . '.py';
    file_put_contents($scriptFile, $script);
    $jsonOut = shell_exec('python3 ' . escapeshellarg($scriptFile) . ' ' . escapeshellarg($tmpFile) . ' 2>/dev/null');
    unlink($scriptFile);
    if (!$jsonOut) return [[], []];
    $allRows = json_decode($jsonOut, true);
    if (!$allRows || count($allRows) < 2) return [[], []];
    $rawHeaders = $allRows[0];
    $iName = $iRel = $iOther = $iPurok = $iSex = $iCS = $iBday = $iAge = $iEduc = $iRelig = $iAssist = null;
    foreach ($rawHeaders as $i => $h) {
        $clean = strtolower(trim(preg_replace('/^\d+[\.\s]+/', '', $h)));
        if (strpos($clean, 'name of household')  !== false) { $iName  = $i; continue; }
        if (strpos($clean, 'if other')            !== false ||
            strpos($clean, 'other specify')       !== false) { $iOther = $i; continue; }
        if (strpos($clean, 'relationship')        !== false) { $iRel   = $i; continue; }
        if (strpos($clean, 'purok')               !== false) { $iPurok = $i; continue; }
        if ($clean === 'sex')                                { $iSex   = $i; continue; }
        if (strpos($clean, 'civil status')        !== false) { $iCS    = $i; continue; }
        if (strpos($clean, 'birthday')            !== false) { $iBday  = $i; continue; }
        if ($clean === 'age')                                { $iAge   = $i; continue; }
        if (strpos($clean, 'educational')         !== false) { $iEduc  = $i; continue; }
        if (strpos($clean, 'religion')            !== false) { $iRelig = $i; continue; }
        if (strpos($clean, 'assistance') !== false
         || strpos($clean, 'program')    !== false
         || strpos($clean, 'benefit')    !== false
         || strpos($clean, 'welfare')    !== false
         || strpos($clean, 'subsidy')    !== false
         || strpos($clean, 'aid')        !== false
         || strpos($clean, 'intervention') !== false)       { $iAssist = $i; continue; }
    }
    $outHeaders = ['purok', 'last_name', 'first_name', 'middle_name', 'name_ext',
                   'relationship', 'sex', 'civil_status', 'birthday', 'age',
                   'educational_attainment', 'religion', 'remarks'];
    $outRows   = [];
    $lastPurok = '';
    // NOTE: this legacy branch (readXlsx) is not part of the leader/member
    // import path used by readUploadedFile()/readXlsxLeaderMember() above,
    // and is left as-is / unused by the changes in this file.
    return [$outHeaders, $outRows];
}

// =============================================================================
// STEP 3 — Import
// =============================================================================
if ($step === 3 && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $rows    = $_SESSION['import_rows']    ?? [];
    $headers = $_SESSION['import_headers'] ?? [];
    $isXlsx  = $_SESSION['import_is_xlsx'] ?? false;

    if (empty($rows)) {
        $errors[] = 'Session expired — please re-upload your file.';
        $step = 1;
    }

    if ($step === 3) {
        $db = getDB();
        $db->beginTransaction();
        $audit = new AuditLogger($db, $_SESSION['user_id'] ?? null);

        $inserted = 0;
        $skipped = 0;
        $merged = 0;
        $updated = 0; 
        $errRows = [];
        $insertedRows = [];
        $skipRow = $_POST['skip_row'] ?? [];

        $hdrIdx = array_flip($headers);

        $knownBarangays = loadKnownBarangays();

        // TEMP DEBUG — remove after confirmed working
        error_log('JSON loaded: ' . count($knownBarangays) . ' municipalities');
        error_log('ARTECHE exists: ' . (isset($knownBarangays['ARTECHE']) ? 'YES' : 'NO'));

        $stmtHH = $db->prepare("
            INSERT INTO households (province, city_municipality, barangay)
            VALUES (:province, :city_municipality, :barangay)
        ");

        $stmtPerson = $db->prepare("
            INSERT INTO persons
                (household_id, province, city_municipality, barangay, purok,
                last_name, first_name, middle_name, name_ext,
                sex, civil_status, birthday, age,
                educational_attainment, occupation, religion,
                status, remarks, relationship,
                cellphone_no, precinct_number, masterlist_number, res_id, id_type)
            VALUES
                (:household_id, :province, :city_municipality, :barangay, :purok,
                :last_name, :first_name, :middle_name, :name_ext,
                :sex, :civil_status, :birthday, :age,
                :educational_attainment, :occupation, :religion,
                :status, :remarks, :relationship,
                :cellphone_no, :precinct_number, :masterlist_number, :res_id, :id_type)
        ");

        $stmtFindHeadWithMid = $db->prepare("
            SELECT * FROM persons
            WHERE relationship = 'HOUSEHOLD HEAD'
            AND UPPER(last_name)                        = UPPER(?)
            AND UPPER(first_name)                       = UPPER(?)
            AND UPPER(COALESCE(middle_name,''))         = UPPER(?)
            AND UPPER(COALESCE(province,''))            = UPPER(?)
            AND UPPER(COALESCE(city_municipality,''))   = UPPER(?)
            AND UPPER(COALESCE(barangay,''))            = UPPER(?)
            LIMIT 1
        ");

        $stmtFindHeadNoMid = $db->prepare("
            SELECT * FROM persons
            WHERE relationship = 'HOUSEHOLD HEAD'
            AND UPPER(last_name)                        = UPPER(?)
            AND UPPER(first_name)                       = UPPER(?)
            AND TRIM(COALESCE(middle_name,''))          = ''
            AND UPPER(COALESCE(province,''))            = UPPER(?)
            AND UPPER(COALESCE(city_municipality,''))   = UPPER(?)
            AND UPPER(COALESCE(barangay,''))            = UPPER(?)
            LIMIT 1
        ");

        $stmtDupeWithMid = $db->prepare("
            SELECT * FROM persons
            WHERE UPPER(last_name)                      = UPPER(?)
            AND UPPER(first_name)                       = UPPER(?)
            AND UPPER(COALESCE(middle_name,''))         = UPPER(?)
            AND UPPER(COALESCE(name_ext,''))            = UPPER(?)
            AND UPPER(COALESCE(city_municipality,''))   = UPPER(?)
            AND UPPER(COALESCE(barangay,''))            = UPPER(?)
            LIMIT 1
        ");

        $stmtDupeNoMid = $db->prepare("
            SELECT * FROM persons
            WHERE UPPER(last_name)                      = UPPER(?)
            AND UPPER(first_name)                       = UPPER(?)
            AND TRIM(COALESCE(middle_name,''))          = ''
            AND UPPER(COALESCE(name_ext,''))            = UPPER(?)
            AND UPPER(COALESCE(city_municipality,''))   = UPPER(?)
            AND UPPER(COALESCE(barangay,''))            = UPPER(?)
            LIMIT 1
        ");

        $stmtUpdatePerson = $db->prepare("
        UPDATE persons SET
            purok = :purok,
            sex = :sex,
            civil_status = :civil_status,
            birthday = :birthday,
            age = :age,
            educational_attainment = :educational_attainment,
            occupation = :occupation,
            religion = :religion,
            status = :status,
            remarks = :remarks,
            cellphone_no = :cellphone_no,
            course = :course,
            relationship = :relationship,
            precinct_number = :precinct_number,
            masterlist_number = :masterlist_number,
            res_id = :res_id,
            id_type = :id_type
            WHERE id = :id
        ");

    // Fields eligible for auto-correction on a matched duplicate. Deliberately
    // excludes last_name/first_name/middle_name/name_ext/city_municipality/
    // barangay/province/relationship/household_id — those are the identity
    // fields used to MATCH the duplicate in the first place, so overwriting
    // them here doesn't make sense.
    $updatableFields = [
        'purok', 'sex', 'civil_status', 'birthday', 'age',
        'educational_attainment', 'occupation', 'religion',
        'status', 'remarks', 'cellphone_no', 'course',
        'relationship', 'precinct_number', 'masterlist_number', 'res_id', 'id_type',
    ];

// Normalises a field's value before comparison ONLY — so formatting
    // differences (datetime suffix on birthday, numeric-string padding on
    // age, stray whitespace/case on text) never get reported as a "change"
    // when the underlying data is actually identical. The *stored* value on
    // an actual change still uses the real incoming value, not this
    // normalised form.
    $normaliseForCompare = function (string $field, string $val): string {
        $val = trim($val);
        if ($val === '') return '';

        if ($field === 'birthday') {
            // Accepts either separator ("1980-05-04" or "1980/05/04"), with or
            // without a time suffix, and normalises to a plain YYYY-MM-DD for
            // COMPARISON ONLY. The DB stores dates as YYYY/MM/DD while parseDate()
            // always outputs YYYY-MM-DD on import — without this, every re-import
            // of an unchanged birthday looked like a real change just because the
            // separators differed, and every row got flagged "UPDATED".
            if (preg_match('#^(\d{4})[-/](\d{2})[-/](\d{2})#', $val, $m)) {
                return $m[1] . '-' . $m[2] . '-' . $m[3];
            }
            return strtoupper($val);
        }

        if ($field === 'age') {
            // "45", "45.0", " 45 " all mean the same age
            return is_numeric($val) ? (string)(int)$val : strtoupper($val);
        }

        // Text fields: case- and whitespace-insensitive
        return strtoupper(preg_replace('/\s+/', ' ', $val));
    };

        // LOGGING: no per-row audit entry is written here — row data (before/after
        // values) must not go into the logs. Only the filename is logged, once,
        // at the end of the import.
        $diffAndUpdate = function (array $existing, array $incoming) use ($stmtUpdatePerson, $updatableFields, $normaliseForCompare): array {
        $changes = [];
        $merged  = $existing;

        foreach ($updatableFields as $field) {
            $newValRaw = trim((string)($incoming[$field] ?? ''));
            $oldValRaw = trim((string)($existing[$field] ?? ''));

            // Only overwrite when the imported row actually provides a value
            // AND it genuinely differs from what's already stored — never
            // blank out existing data just because the new row left it empty,
            // and never flag a change that's only a formatting artifact.
            if ($newValRaw === '') continue;

            $newCmp = $normaliseForCompare($field, $newValRaw);
            $oldCmp = $normaliseForCompare($field, $oldValRaw);

            if ($newCmp !== $oldCmp) {
                $changes[$field] = ['from' => $oldValRaw, 'to' => $newValRaw];
                $merged[$field]  = $newValRaw;
            }
        }

        if (!empty($changes)) {
            $stmtUpdatePerson->execute([
                ':purok'                  => $merged['purok'] ?? '',
                ':sex'                    => ($merged['sex'] ?? '') !== '' ? $merged['sex'] : null,
                ':civil_status'           => $merged['civil_status'] ?? '',
                ':birthday'               => $merged['birthday'] ?: null,
                ':age'                    => (int)($merged['age'] ?? 0),
                ':educational_attainment' => $merged['educational_attainment'] ?? '',
                ':occupation'             => $merged['occupation'] ?? '',
                ':religion'               => $merged['religion'] ?? '',
                ':status'                 => $merged['status'] ?? 'ALIVE',
                ':remarks'                => $merged['remarks'] ?? '',
                ':cellphone_no'           => $merged['cellphone_no'] ?? '',
                ':course'                 => $merged['course'] ?? '',
                ':relationship'           => $merged['relationship'] ?? '',
                ':precinct_number'        => $merged['precinct_number'] ?? '',
                ':masterlist_number'      => $merged['masterlist_number'] ?? '',
                ':res_id'              => $merged['res_id'] ?? '',
                ':id_type'                => $merged['id_type'] ?? '',
                ':id'                     => $existing['id'],
            ]);
        }

        return $changes;
    };

        $currentHhId = null;
        $currentHhAddr = [];

        $get = function (array $row, string $col) use ($hdrIdx): string {
            $i = $hdrIdx[$col] ?? null;
            return ($i !== null && isset($row[$i])) ? trim((string) $row[$i]) : '';
        };

        $findDuplicatePerson = function (array $d) use ($stmtDupeWithMid, $stmtDupeNoMid): ?array {
            $hasMid = trim($d['middle_name'] ?? '') !== '';
            if ($hasMid) {
                $stmtDupeWithMid->execute([
                    $d['last_name'], $d['first_name'], $d['middle_name'],
                    $d['name_ext'] ?? '', $d['city_municipality'] ?? '', $d['barangay'] ?? '',
                ]);
                $row = $stmtDupeWithMid->fetch(PDO::FETCH_ASSOC);
            } else {
                $stmtDupeNoMid->execute([
                    $d['last_name'], $d['first_name'],
                    $d['name_ext'] ?? '', $d['city_municipality'] ?? '', $d['barangay'] ?? '',
                ]);
                $row = $stmtDupeNoMid->fetch(PDO::FETCH_ASSOC);
            }
            return $row ?: null;
        };

        $displayName = function (array $d): string {
            $n = trim($d['last_name'] . ', ' . $d['first_name']);
            if (!empty($d['middle_name']))
                $n .= ' ' . $d['middle_name'];
            if (!empty($d['name_ext']))
                $n .= ' ' . $d['name_ext'];
            return $n;
        };

        foreach ($rows as $rowIdx => $row) {

            // A head row starts a new household: forget the previous one straight away.
            // Otherwise, if this head is skipped for any reason below (invalid sex, missing
            // address, manual skip, ...), the members under it get attached to the PREVIOUS
            // household instead of being reported as "No Family Head found above this row".
            if (strtoupper($get($row, 'relationship')) === 'HOUSEHOLD HEAD') {
                $currentHhId   = null;
                $currentHhAddr = [];
            }

            // ── Manual skip ──────────────────────────────────────────────────────────
            if (!empty($skipRow[$rowIdx])) {
                $skipped++;
                $errRows[] = [
                    'row'    => $rowIdx + 2,
                    'name'   => '(manually skipped)',
                    'reason' => 'Manually skipped by user',
                ];
                continue;
            }

            // ── Build $data ───────────────────────────────────────────────────────────
            if ($isXlsx) {
                $data = [
                    'purok'                  => strtoupper($get($row, 'purok')),
                    'last_name'              => strtoupper($get($row, 'last_name')),
                    'first_name'             => strtoupper($get($row, 'first_name')),
                    'middle_name'            => strtoupper($get($row, 'middle_name')),
                    'name_ext'               => strtoupper($get($row, 'name_ext')),
                    // CHANGED: empty relationship stays empty (no "OTHER" default)
                    'relationship'           => strtoupper($get($row, 'relationship')),
                    'sex'                    => strtoupper($get($row, 'sex')),
                    'civil_status'           => strtoupper($get($row, 'civil_status')),
                    'birthday'               => $get($row, 'birthday') ?: null,
                    'age'                    => calculateAgeFromBirthday($get($row, 'birthday') ?: null) ?? (int) $get($row, 'age'),
                    'educational_attainment' => strtoupper($get($row, 'educational_attainment')),
                    'occupation'             => strtoupper($get($row, 'occupation')),
                    'religion'               => strtoupper($get($row, 'religion')),
                    'status'                 => 'ALIVE',
                    'remarks'                => strtoupper($get($row, 'remarks')),
                    'cellphone_no'           => $get($row, 'cellphone_no'),
                    'province'               => strtoupper($_SESSION['import_province'] ?? ''),
                    // Municipality/Barangay now come straight from the row that
                    // readXlsxLeaderMember() stamped with the upload filter's
                    // selection — no fallback to a file-provided value needed.
                    'city_municipality'      => strtoupper($get($row, 'city_municipality')),
                    'barangay'               => strtoupper($get($row, 'barangay') ?: ($_SESSION['import_barangay'] ?? '')),
                    'precinct_number'   => $get($row, 'precinct_number'),
                    'masterlist_number' => $get($row, 'masterlist_number'),
                    'res_id'         => $get($row, 'res_id'),
                    'id_type'           => strtoupper($get($row, 'id_type')),
                ];
                // ── Default province ──────────────────────────────────────────────────
                if (trim($data['province']) === '') {
                    $data['province'] = 'EASTERN SAMAR';
                }

            } else {
                $data        = [];
                $fullnameRaw = '';
                $otherRelRaw = '';

                foreach ($liveMap as $csvColIdx => $dbCol) {
                    if (!$dbCol) continue;
                    $val = trim($row[(int)$csvColIdx] ?? '');

                    if ($dbCol === '__fullname__' || $dbCol === '__xlsx_name__') {
                        if ($val !== '') $fullnameRaw = $val;
                        continue;
                    }
                    if ($dbCol === '__other_rel__') {
                        if ($val !== '') $otherRelRaw = $val;
                        continue;
                    }
                    if ($dbCol === '__assistance__') {
                        if ($val !== '') {
                            $existing        = $data['remarks'] ?? '';
                            $data['remarks'] = $existing !== '' ? $existing . '; ' . $val : $val;
                        }
                        continue;
                    }

                    if ($dbCol === '__address__') {
                        if ($val !== '') {
                            $parts = array_values(array_filter(
                                array_map('trim', explode(',', $val)),
                                fn($p) => $p !== ''
                            ));

                            if (count($parts) >= 2) {
                                $partA = strtoupper($parts[0]);
                                $partB = strtoupper($parts[1]);

                                $aIsMuni = isset($knownBarangays[$partA]);
                                $bIsMuni = isset($knownBarangays[$partB]);
                                $aIsBrgy = $bIsMuni && in_array($partA, $knownBarangays[$partB], true);
                                $bIsBrgy = $aIsMuni && in_array($partB, $knownBarangays[$partA], true);

                                if ($aIsMuni && $bIsBrgy) {
                                    // ARTECHE, CARAPDAPAN → muni=ARTECHE brgy=CARAPDAPAN
                                    $data['city_municipality'] = $partA;
                                    $data['barangay']          = $partB;

                                } elseif ($bIsMuni && $aIsBrgy) {
                                    // CARAPDAPAN, ARTECHE → muni=ARTECHE brgy=CARAPDAPAN
                                    $data['city_municipality'] = $partB;
                                    $data['barangay']          = $partA;

                                } elseif ($aIsMuni && !$bIsMuni) {
                                    // partA is a known municipality, partB unknown — treat partB as barangay
                                    $data['city_municipality'] = $partA;
                                    $data['barangay']          = $partB;

                                } elseif ($bIsMuni && !$aIsMuni) {
                                    // partB is a known municipality, partA unknown — treat partA as barangay
                                    $data['city_municipality'] = $partB;
                                    $data['barangay']          = $partA;

                                } else {
                                    // Neither is a known municipality key
                                    // Scan all barangay lists to find which part belongs to which municipality
                                    $foundMuni = null;
                                    $foundBrgy = null;

                                    foreach ($knownBarangays as $muni => $brgys) {
                                        if (in_array($partA, $brgys, true)) {
                                            $foundMuni = $muni;
                                            $foundBrgy = $partA;
                                            break;
                                        }
                                        if (in_array($partB, $brgys, true)) {
                                            $foundMuni = $muni;
                                            $foundBrgy = $partB;
                                            break;
                                        }
                                    }

                                    if ($foundMuni) {
                                        $data['city_municipality'] = $foundMuni;
                                        $data['barangay']          = $foundBrgy;
                                    }
                                    // If still nothing found — leave both blank, inheritance or validation will handle it
                                }

                            } elseif (count($parts) === 1) {
                                $single = strtoupper($parts[0]);

                                if (isset($knownBarangays[$single])) {
                                    // Exact municipality match
                                    $data['city_municipality'] = $single;

                                } else {
                                    // Not a municipality — scan barangay lists
                                    foreach ($knownBarangays as $muni => $brgys) {
                                        if (in_array($single, $brgys, true)) {
                                            $data['city_municipality'] = $muni;
                                            $data['barangay']          = $single;
                                            break;
                                        }
                                    }
                                }
                            }
                        }
                        continue;
                    }

                    if (!in_array($dbCol, DB_COLS, true)) continue;
                    if (empty($data[$dbCol])) $data[$dbCol] = $val;
                }

                // ── Fullname split ────────────────────────────────────────────────────
                if ($fullnameRaw !== '') {
                    [$fnLast, $fnFirst, $fnMiddle, $fnExt] = splitXlsxName($fullnameRaw);
                    if (empty($data['last_name']))   $data['last_name']   = $fnLast;
                    if (empty($data['first_name']))  $data['first_name']  = $fnFirst;
                    if (empty($data['middle_name'])) $data['middle_name'] = $fnMiddle;
                    if (empty($data['name_ext']))    $data['name_ext']    = $fnExt;
                }

                // ── Fill missing DB cols ──────────────────────────────────────────────
                foreach (DB_COLS as $col) {
                    if (!isset($data[$col])) $data[$col] = '';
                }

                // ── Uppercase text fields ─────────────────────────────────────────────
                foreach (['province','city_municipality','barangay','purok',
                        'last_name','first_name','middle_name','name_ext',
                        'educational_attainment','occupation','religion','remarks'] as $uc) {
                    $v = $data[$uc] ?? '';
                    $data[$uc] = strtoupper($v);
                }

                $data['birthday'] = !empty($data['birthday']) ? parseDate($data['birthday']) : null;
                $data['age']      = calculateAgeFromBirthday($data['birthday']) ?? (int)($data['age'] ?? 0);
                $data['status']   = strtoupper($data['status'] ?: 'ALIVE');

                // ── Normalise sex ─────────────────────────────────────────────────────
                $sexN = normaliseSex($data['sex'] ?? '');
                if ($sexN === null && !empty($data['sex'])) {
                    $errRows[] = [
                        'row'    => $rowIdx + 2,
                        'name'   => trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                        'reason' => '[' . ($data['relationship'] ?: 'Unknown') . '] Invalid sex value "' . $data['sex'] . '" — must be MALE or FEMALE',
                    ];
                    $skipped++;
                    continue;
                }
                $data['sex'] = strtoupper($sexN ?? '');

                // ── Normalise civil status ────────────────────────────────────────────
                if (!empty($data['civil_status'])) {
                    $data['civil_status'] = normaliseCivilStatus($data['civil_status']);
                }

                // ── Normalise relationship ────────────────────────────────────────────
                $relRaw             = $data['relationship'] ?? '';
                $data['relationship'] = normaliseRelationship($relRaw, $otherRelRaw);
                if ($data['relationship'] === 'Other' && $otherRelRaw !== '' && empty($data['remarks'])) {
                    $data['remarks'] = strtoupper($otherRelRaw);
                }

                // ── Default province ──────────────────────────────────────────────────
                if (trim($data['province']) === '') {
                    $data['province'] = 'EASTERN SAMAR';
                }
            }

            // =========================================================================
            // AGE — always derived from birthday, as of today
            // =========================================================================
            $hasBirthday = trim((string)($data['birthday'] ?? '')) !== '';

            if ($hasBirthday) {
                $computedAge = calculateAgeFromBirthday($data['birthday']);

                if ($computedAge !== null) {
                    $data['age'] = $computedAge;
                } else {
                    $data['__age_note'] = 'Birthday present but invalid/unparseable — used source Age value instead';
                }
            } else {
                $data['__age_note'] = 'No birthday provided — used source Age value instead';
            }

            // =========================================================================
            // ADDRESS RESOLUTION
            // =========================================================================

            // Member has address but Family Head had none → backfill ────────
            if ($data['relationship'] !== 'FAMILY HEAD') {
                $cityPresent = trim($data['city_municipality'] ?? '') !== '';
                $brgyPresent = trim($data['barangay']          ?? '') !== '';
                $hhAddrEmpty = empty(array_filter($currentHhAddr ?? []));

                if ($cityPresent && $brgyPresent && $hhAddrEmpty && $currentHhId !== null) {
                    $currentHhAddr = [
                        'province'          => $data['province'],
                        'city_municipality' => $data['city_municipality'],
                        'barangay'          => $data['barangay'],
                    ];
                    $db->prepare("UPDATE households SET province=?, city_municipality=?, barangay=? WHERE id=?")
                    ->execute([$data['province'], $data['city_municipality'], $data['barangay'], $currentHhId]);
                    $db->prepare("UPDATE persons SET province=?, city_municipality=?, barangay=? WHERE household_id=? AND relationship='Family Head'")
                    ->execute([$data['province'], $data['city_municipality'], $data['barangay'], $currentHhId]);
                }
            }

            // =========================================================================
            // ADDRESS VALIDATION
            // =========================================================================
            $hasCity     = trim($data['city_municipality'] ?? '') !== '';
            $hasBarangay = trim($data['barangay']          ?? '') !== '';

            if (!$hasCity || !$hasBarangay) {
                $rawAddr = null;

                $rel = $data['relationship'] ?: 'Unknown';

                if ($rawAddr === null) {
                    $addrNote = ' — no address column in file';
                } elseif ($rawAddr === '') {
                    $addrNote = ' — address column is blank';
                } elseif ($rawAddr === ',') {
                    $addrNote = ' — address column contains only a comma';
                } else {
                    $addrNote = " — address \"$rawAddr\" could not be matched to any barangay or municipality in Eastern Samar";
                }

                if (!$hasCity && !$hasBarangay) {
                    $reason = "[$rel] Municipality and Barangay both missing$addrNote";
                } elseif (!$hasCity) {
                    $reason = "[$rel] Municipality missing — Barangay resolved to \"{$data['barangay']}\"$addrNote";
                } else {
                    $reason = "[$rel] Barangay missing — Municipality resolved to \"{$data['city_municipality']}\"$addrNote";
                }

                if ($rel !== 'HOUSEHOLD HEAD' && empty(array_filter($currentHhAddr ?? []))) {
                    $reason .= ' — Family Head also had no address to inherit from';
                }

                $errRows[] = [
                    'row'    => $rowIdx + 2,
                    'name'   => trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                    'reason' => $reason,
                ];
                $skipped++;
                continue;
            }

            // ── Barangay existence check ──────────────────────────────────────────────
            if (!empty($knownBarangays)) {
                $muniKey = strtoupper(trim($data['city_municipality']));
                $brgyVal = strtoupper(trim($data['barangay']));
                $rel     = $data['relationship'] ?: 'Unknown';

                if (!isset($knownBarangays[$muniKey])) {
                    $errRows[] = [
                        'row'    => $rowIdx + 2,
                        'name'   => trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                        'reason' => "[$rel] Municipality \"{$data['city_municipality']}\" not found in Eastern Samar",
                    ];
                    $skipped++;
                    continue;
                }

                if (!in_array($brgyVal, $knownBarangays[$muniKey], true)) {
                    $errRows[] = [
                        'row'    => $rowIdx + 2,
                        'name'   => trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                        'reason' => "[$rel] Barangay \"{$data['barangay']}\" does not exist under {$data['city_municipality']}",
                    ];
                    $skipped++;
                    continue;
                }
            }

            // ── Required fields ───────────────────────────────────────────────────────
            $rowErrors = [];
            foreach (REQUIRED as $req) {
                if (($data[$req] ?? '') === '') {
                    $label = $req;
                    foreach (PERSON_COLS as $l => $c) {
                        if ($c === $req) { $label = $l; break; }
                    }
                    $rowErrors[] = $label . ' is required';
                }
            }
            if ($rowErrors) {
                $errRows[] = [
                    'row'    => $rowIdx + 2,
                    'name'   => trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                    'reason' => '[' . ($data['relationship'] ?: 'Unknown') . '] ' . implode(', ', $rowErrors),
                ];
                $skipped++;
                continue;
            }

            // ── Sex double-check ──────────────────────────────────────────────────────
            if (!in_array($data['sex'], ['MALE', 'FEMALE'], true)) {
                $sexN = normaliseSex($data['sex']);
                if ($sexN === null) {
                    if ($data['sex'] !== '') {
                        $errRows[] = [
                            'row'    => $rowIdx + 2,
                            'name'   => $displayName($data),
                            'reason' => '[' . ($data['relationship'] ?: 'Unknown') . '] Invalid sex value "' . $data['sex'] . '" — must be MALE or FEMALE',
                        ];
                        $skipped++;
                        continue;
                    }
                } else {
                    $data['sex'] = strtoupper($sexN);
                }
            }

            // =========================================================================
            // HOUSEHOLD MATCHING
            // =========================================================================
            if ($data['relationship'] === 'HOUSEHOLD HEAD') {

                $hasMid = trim($data['middle_name'] ?? '') !== '';
                if ($hasMid) {
                    $stmtFindHeadWithMid->execute([
                        $data['last_name'], $data['first_name'], $data['middle_name'],
                        $data['province'], $data['city_municipality'], $data['barangay'],
                    ]);
                    $existingHead = $stmtFindHeadWithMid->fetch();
                } else {
                    $stmtFindHeadNoMid->execute([
                        $data['last_name'], $data['first_name'],
                        $data['province'], $data['city_municipality'], $data['barangay'],
                    ]);
                    $existingHead = $stmtFindHeadNoMid->fetch();
                }

                // before
                if ($existingHead) {
                    $currentHhId   = (int)$existingHead['household_id'];
                    $currentHhAddr = [
                        'province'          => $data['province'],
                        'city_municipality' => $data['city_municipality'],
                        'barangay'          => $data['barangay'],
                    ];

                    $changes = $diffAndUpdate($existingHead, $data);

                    if (!empty($changes)) {
                        $changeList = [];
                        foreach ($changes as $field => $c) {
                            $changeList[] = "$field: \"{$c['from']}\" → \"{$c['to']}\"";
                        }
                        $errRows[] = [
                            'row'          => $rowIdx + 2,
                            'name'         => $displayName($data),
                            'reason'       => '[Family Head] Already exists — household #' . $currentHhId
                                . ' reused, updated: ' . implode('; ', $changeList),
                            'relationship' => 'FAMILY HEAD',
                            'changed'      => true,
                        ];
                        $updated++;
                    } else {
                        $errRows[] = [
                            'row'          => $rowIdx + 2,
                            'name'         => $displayName($data),
                            'reason'       => '[Family Head] Already exists in DB — household #' . $currentHhId . ' reused for subsequent members (no changes)',
                            'relationship' => 'FAMILY HEAD',
                            'changed'      => false,
                        ];
                        $merged++;
                    }
                    continue;
                }

                // after
                if ($existingHead) {
                    $currentHhId   = (int)$existingHead['household_id'];
                    $currentHhAddr = [
                        'province'          => $data['province'],
                        'city_municipality' => $data['city_municipality'],
                        'barangay'          => $data['barangay'],
                    ];

                    // Household head already exists — reuse the household for subsequent
                    // members, but never touch existing data.
                    $errRows[] = [
                        'row'          => $rowIdx + 2,
                        'name'         => $displayName($data),
                        'reason'       => '[Family Head] Already exists in DB — household #' . $currentHhId . ' reused for subsequent members (existing data kept, no changes made)',
                        'relationship' => 'FAMILY HEAD',
                        'changed'      => false,
                    ];
                    $merged++;
                    continue;
                }

                try {
                    $stmtHH->execute([
                        ':province'          => $data['province'],
                        ':city_municipality' => $data['city_municipality'],
                        ':barangay'          => $data['barangay'],
                    ]);
                    $currentHhId   = (int)$db->lastInsertId();
                    $currentHhAddr = [
                        'province'          => $data['province'],
                        'city_municipality' => $data['city_municipality'],
                        'barangay'          => $data['barangay'],
                    ];
                } catch (PDOException $e) {
                    $errRows[] = [
                        'row'    => $rowIdx + 2,
                        'name'   => $displayName($data),
                        'reason' => '[Family Head] Household insert error: ' . $e->getMessage(),
                    ];
                    $skipped++;
                    continue;
                }

            } else {

                if ($currentHhId === null) {
                    $errRows[] = [
                        'row'    => $rowIdx + 2,
                        'name'   => $displayName($data),
                        'reason' => '[' . ($data['relationship'] ?: 'Unknown') . '] No Family Head found above this row — Family Head must appear first in the file',
                    ];
                    $skipped++;
                    continue;
                }
            }

            // ── Duplicate check ───────────────────────────────────────────────────────
            // FIX: never run it for a household head. A head that reaches this point has
            // just had its household created above, so skipping it here left that household
            // with NO head while its members were still inserted. The same name can
            // legitimately exist already as a *member* of another household (e.g. someone
            // listed under one leader and also as a leader themself) — the head row still has
            // to be inserted. Re-imports stay safe: an existing head is found by
            // $stmtFindHead* above and its household is reused.
            $existingPerson = ($data['relationship'] === 'HOUSEHOLD HEAD')
                ? null
                : $findDuplicatePerson($data);
            // SELF-HEAL: households left with no head by the old import. If this member already
            // exists but is stranded in a household that has NO head, move them into the household
            // of the head we are importing right now (and drop the old household once it is empty).
            // Only headless households are touched — a member who belongs to a normal household
            // is still skipped as a duplicate below.
            if ($existingPerson && $currentHhId !== null
                && (int)$existingPerson['household_id'] !== (int)$currentHhId) {

                $oldHhId = (int)$existingPerson['household_id'];
                $chk = $db->prepare("SELECT COUNT(*) FROM persons
                                     WHERE household_id = ?
                                       AND relationship IN ('HOUSEHOLD HEAD', 'FAMILY HEAD')");
                $chk->execute([$oldHhId]);

                if ((int)$chk->fetchColumn() === 0) {
                    $db->prepare("UPDATE persons SET household_id = ? WHERE id = ?")
                       ->execute([$currentHhId, $existingPerson['id']]);

                    $left = $db->prepare("SELECT COUNT(*) FROM persons WHERE household_id = ?");
                    $left->execute([$oldHhId]);
                    if ((int)$left->fetchColumn() === 0) {
                        $db->prepare("DELETE FROM households WHERE id = ?")->execute([$oldHhId]);
                    }

                    $errRows[] = [
                        'row'          => $rowIdx + 2,
                        'name'         => $displayName($data),
                        'reason'       => '[' . ($data['relationship'] ?: 'Unknown') . '] Was in household #' . $oldHhId
                            . ' which had no head — moved to household #' . $currentHhId,
                        'relationship' => $data['relationship'],
                        'changed'      => true,
                    ];
                    $updated++;
                    continue;
                }
            }

            // Same person already in THIS household → fill in / correct their data
            if ($existingPerson && (int)$existingPerson['household_id'] === (int)$currentHhId) {
                $changes = $diffAndUpdate($existingPerson, $data);
                if (!empty($changes)) {
                    $changeList = [];
                    foreach ($changes as $field => $c) {
                        $changeList[] = "$field: \"{$c['from']}\" → \"{$c['to']}\"";
                    }
                    $errRows[] = [
                        'row'          => $rowIdx + 2,
                        'name'         => $displayName($data),
                        'reason'       => '[' . ($data['relationship'] ?: 'Unknown') . '] Already exists — updated: ' . implode('; ', $changeList),
                        'relationship' => $data['relationship'],
                        'changed'      => true,
                    ];
                    $updated++;
                    continue;
                }
            }

            if ($existingPerson) {
                // Person already exists — never overwrite their data, just skip this row.
                $address = implode(', ', array_filter([
                    $data['barangay']          ?? '',
                    $data['city_municipality'] ?? '',
                    $data['province']          ?? '',
                ]));

                $errRows[] = [
                    'row'          => $rowIdx + 2,
                    'name'         => $displayName($data),
                    'reason'       => '[' . ($data['relationship'] ?: 'Unknown') . '] Duplicate — same name already exists'
                        . ($address ? ' in ' . $address : '')
                        . ' — existing data kept, skipped',
                    'relationship' => $data['relationship'],
                    'changed'      => false,
                ];
                $skipped++;
                continue;
            }

            // ── Insert person ─────────────────────────────────────────────────────────
            // LOGGING: no per-row audit entry (it would store the row's data).
            try {
                $stmtPerson->execute([
                    ':household_id'          => $currentHhId,
                    ':province'              => $data['province']              ?? '',
                    ':city_municipality'     => $data['city_municipality']     ?? '',
                    ':barangay'              => $data['barangay']              ?? '',
                    ':purok'                 => $data['purok']                 ?? '',
                    ':last_name'             => $data['last_name'],
                    ':first_name'            => $data['first_name'],
                    ':middle_name'           => $data['middle_name']           ?? '',
                    ':name_ext'              => $data['name_ext']              ?? '',
                    ':sex'                   => ($data['sex'] ?? '') !== '' ? $data['sex'] : null,
                    ':civil_status'          => $data['civil_status']          ?? '',
                    ':birthday'              => $data['birthday'],
                    ':age'                   => $data['age'],
                    ':educational_attainment'=> $data['educational_attainment']?? '',
                    ':occupation'            => $data['occupation']            ?? '',
                    ':religion'              => $data['religion']              ?? '',
                    ':status'                => $data['status']                ?? 'ALIVE',
                    ':remarks'               => $data['remarks']               ?? '',
                    ':relationship'          => $data['relationship']          ?? '',
                    ':cellphone_no'          => $data['cellphone_no']          ?? '',
                    ':precinct_number'       => $data['precinct_number']       ?? '',
                    ':masterlist_number'     => $data['masterlist_number']     ?? '',
                    ':res_id'             => $data['res_id']             ?? '',
                    ':id_type'               => $data['id_type']               ?? '',
                    ]);

                $insertedRows[] = [
                    'row'          => $rowIdx + 2,
                    'name'         => $displayName($data),
                    'relationship' => $data['relationship'],
                    'barangay'     => $data['barangay'] ?? '',
                    'municipality' => $data['city_municipality'] ?? '',
                    'purok'        => $data['purok'] ?? '',
                    'ageNote'      => $data['__age_note'] ?? '',
                ];
                $inserted++;

            } catch (PDOException $e) {
                $errRows[] = [
                    'row'    => $rowIdx + 2,
                    'name'   => $displayName($data),
                    'reason' => '[' . ($data['relationship'] ?: 'Unknown') . '] DB insert error: ' . $e->getMessage(),
                ];
                $skipped++;

                // A head that could not be saved must not leave an empty household behind
                // for its members to be inserted into. Drop it — the members that follow are
                // then reported as "No Family Head found above this row" instead of silently
                // becoming a household with no head.
                if ($data['relationship'] === 'HOUSEHOLD HEAD' && $currentHhId !== null) {
                    $db->prepare("DELETE FROM households WHERE id = ?")->execute([$currentHhId]);
                    $currentHhId   = null;
                    $currentHhAddr = [];
                }
            }
        }

        $nothingChanged = ($inserted === 0 && $updated === 0 && $merged === 0);

        if ($nothingChanged && $skipped > 0) {
            $db->rollBack();
            $status = 'error';
        } elseif (!empty($errRows)) {
            $db->commit();
            $status = 'partial';
        } else {
            $db->commit();
            $status = 'success';
        }

        $_SESSION['import_result'] = [
            'status' => $status,
            'inserted' => $inserted,
            'skipped' => $skipped,
            'merged' => $merged,
            'updated' => $updated,
            'insertedRows' => $insertedRows,
            'skippedRows' => $errRows,
            'total' => count($rows),
        ];

        // Audit log: only when the import actually succeeded (at least 1 row inserted).
        // new_values stores the filename, the file's row count, and how many rows were inserted.
        if ($inserted > 0 || $updated > 0) {
            $audit->logInsert('import_upload_history', 0, [
                'filename'      => $_SESSION['orig_filename'] ?? 'unknown',
                'total_rows'    => count($rows),
                'inserted_rows' => $inserted,
            ]);
        }

        unset(
            $_SESSION['import_rows'],
            $_SESSION['import_headers'],
            $_SESSION['auto_map'],
            $_SESSION['import_is_xlsx'],
            $_SESSION['import_mapping'],
            $_SESSION['orig_filename']
        );

        $step = 1;
        header('Location: import_csv.php');
        exit;
    }
// =============================================================================
// STEP 2 — Parse uploaded file
// =============================================================================
} elseif ($step === 2 && $_SERVER['REQUEST_METHOD'] === 'POST') {

    if (empty($_FILES['csv_file']['tmp_name'])) {
        $errors[] = 'Please select a file.';
        $step = 1;
    } else {
        $tmpFile  = $_FILES['csv_file']['tmp_name'];
        $origName = $_FILES['csv_file']['name'];
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        // CHANGED: Municipality/Barangay now come from the upload filter
        // (posted alongside the file), not from columns B/C of the sheet.
        $uploadMunicipality = strtoupper(trim($_POST['upload_municipality'] ?? ''));
        $uploadBarangay     = strtoupper(trim($_POST['upload_barangay'] ?? ''));

        if (!in_array($ext, ['xlsx', 'xls'], true)) {
            $errors[] = 'Only .xlsx files are accepted.';
            $step = 1;
        } elseif ($uploadMunicipality === '' || $uploadBarangay === '') {
            // CHANGED: filter is now required before we'll parse the file.
            $errors[] = 'Please select a Municipality and Barangay before uploading.';
            $step = 1;
        } else {
            [$headers, $rows] = readUploadedFile($tmpFile, $origName, $uploadMunicipality, $uploadBarangay);

            if (count($rows) < 1) {
                $_SESSION['import_swal_error'] = 'File is empty or has no data rows.';
                $step = 1;
            } else {

            $isXlsx = in_array($ext, ['xlsx', 'xls'], true);
            $_SESSION['import_is_xlsx']  = $isXlsx;
            $_SESSION['import_headers']  = $headers;
            $_SESSION['import_rows']     = $rows;
            $_SESSION['orig_filename']   = $origName;

            // ── Duplicate-import check ────────────────────────────────────────
            $dupCheckDb = getDB();
            $dupAudit   = new AuditLogger($dupCheckDb, $_SESSION['user_id'] ?? null);
            $dupImport  = $dupAudit->findDuplicateImport($origName, count($rows));
            $_SESSION['import_duplicate_warning'] = $dupImport ? [
                'filename'     => $origName,
                'total_rows'   => count($rows),
                'previous_at'  => $dupImport['created_at'],
            ] : null;

                if ($isXlsx) {
                    $metaScript = <<<'PY'
                    import sys, json
                    import openpyxl
                    wb = openpyxl.load_workbook(sys.argv[1], data_only=True)
                    province = city = barangay = ''
                    for sname in wb.sheetnames:
                        ws = wb[sname]
                        for i, row in enumerate(ws.iter_rows(values_only=True)):
                            for cell in row:
                                if cell and isinstance(cell, str):
                                    if 'province:' in cell.lower():
                                        import re
                                        m = re.search(r'province:\s*(.+)', cell, re.I)
                                        if m: province = m.group(1).strip()
                                    if 'municipality' in cell.lower() and ':' in cell:
                                        import re
                                        m = re.search(r'(?:municipality|city)[^:]*:\s*(.+)', cell, re.I)
                                        if m: city = m.group(1).strip()
                                    if 'barangay:' in cell.lower() and 'all' not in cell.lower():
                                        import re
                                        m = re.search(r'barangay:\s*(.+)', cell, re.I)
                                        if m: barangay = m.group(1).strip()
                            if i > 5: break
                    print(json.dumps({'province': province, 'city': city, 'barangay': barangay}))
                    PY;
                    $sf = sys_get_temp_dir() . '/meta_' . uniqid() . '.py';
                    file_put_contents($sf, $metaScript);
                    $metaJson = shell_exec('python3 ' . escapeshellarg($sf) . ' ' . escapeshellarg($tmpFile) . ' 2>/dev/null');
                    unlink($sf);
                    $meta = $metaJson ? json_decode($metaJson, true) : [];
                    // CHANGED: city_municipality/barangay now come from the
                    // upload filter, not from the sheet-text scrape above.
                    // Province is still scraped from the sheet (unaffected
                    // by this change).
                    $_SESSION['import_province']          = strtoupper($meta['province'] ?? '');
                    $_SESSION['import_city_municipality'] = $uploadMunicipality;
                    $_SESSION['import_barangay']          = $uploadBarangay;
                    $_SESSION['auto_map']                 = [];
                } else {
                    $autoMap = buildAutoMap($headers);
                    $_SESSION['auto_map']                 = $autoMap;
                    $_SESSION['import_mapping']           = $autoMap;
                    $_SESSION['import_province']          = '';
                    $_SESSION['import_city_municipality'] = $uploadMunicipality;
                    $_SESSION['import_barangay']          = $uploadBarangay;
                }
            }
        }
    }
}

$headers      = $_SESSION['import_headers'] ?? [];
$rows         = $_SESSION['import_rows']    ?? [];
$autoMap      = $_SESSION['auto_map']       ?? [];
$isXlsx       = $_SESSION['import_is_xlsx'] ?? false;
$importResult = null;

if (isset($_SESSION['import_result'])) {
    $importResult = $_SESSION['import_result'];
    unset($_SESSION['import_result']);
}

$importDuplicateWarning = $_SESSION['import_duplicate_warning'] ?? null;
unset($_SESSION['import_duplicate_warning']);

// Stepper display: step 2 has no real "preview" UI — it silently parses and
// auto-submits straight into the import, so visually treat it as step 3 (Import)
// rather than showing "Preview & Confirm" as active for a step the user never sees.
$displayStep = ($step === 2) ? 3 : $step;

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Eastern Samar Household</title>
<link rel="icon" type="image" href="/assets/logo/mcl-cares-lg.png">
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.js"></script>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">


<style>
:root { --blue-dark:#1d3e7a; --blue-mid:#2366CA; --ink:#1e1e1e; --muted:#6b6a66; --line:#dcdcde; --blue:#2631fd; --blue-deep:#1e3a8a; --panel:#f6f7f7; --value-bg:#e8f0fe; }
body { font-family:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif; font-size:.92rem; line-height:1.6; color:var(--ink); -webkit-font-smoothing:antialiased; }
.page-body { max-width:1180px; margin:0 auto; padding:0 24px; }
.step1-grid { display:flex; justify-content:center; align-items:center; min-height:70vh; max-width:none; margin:0 auto; }

/* ═══ Dashboard cards ═══ */
.dash-card { background:#fff; border:1px solid var(--line); border-radius:0; box-shadow:none; width:100%; max-width:320px; min-height:0; display:flex; flex-direction:column; align-items:flex-start; gap:0; padding:24px; text-align:left; transition:border-color .15s; }
.dash-card:hover { border-color:var(--blue); }
.dash-card .dash-icon { font-size:2rem; color:var(--blue); margin-bottom:14px; }
.dash-card h3 { font-size:1.15rem; font-weight:600; margin:0 0 6px; line-height:1.3; color:var(--ink); }
.dash-card p { font-size:.85rem; color:var(--muted); margin:0 0 18px; }
.dash-card .s-btn { margin-top:auto; }

/* ═══ Shared button design ═══ */
.s-btn, .btn-upload-file, #confirmUploadBtn { display:inline-flex !important; align-items:center; justify-content:center; gap:8px; font:600 .85rem 'Inter',sans-serif !important; padding:10px 22px !important; min-width:0 !important; background:#fff !important; background-image:none !important; color:var(--blue) !important; border:1px solid var(--blue) !important; border-radius:2px !important; box-shadow:none !important; cursor:pointer; transition:background-color .15s, color .15s, border-color .15s; }
.s-btn:hover:not(:disabled), .btn-upload-file:hover:not(:disabled), #confirmUploadBtn:hover:not(:disabled) { background:var(--blue) !important; color:#fff !important; border-color:var(--blue) !important; }
.btn-upload-file:disabled, #confirmUploadBtn:disabled { opacity:.65; }

/* ═══ Upload / photo modals ═══ */
#uploadModal .um-header, #photoModal .um-header { background:none; color:var(--ink); border-bottom:1px solid var(--line); padding:0 0 0 1rem !important; min-height:52px; align-items:stretch !important; }
#uploadModal .um-header .modal-title, #photoModal .um-header .modal-title { font-weight:600; font-size:.95rem; align-self:center; margin:0; padding:10px 12px 10px 0; }

/* Flat close button: fills the right corner, red on hover (upload, photo and import result windows) */
.um-header .vm-close, .res-header .vm-close {
    flex:none; width:52px; min-height:51px; margin:0 0 0 auto; padding:0;
    display:flex; align-items:center; justify-content:center;
    font-size:1rem; line-height:1; color:var(--ink);
    background:transparent; border:0; border-radius:0; outline:none; cursor:pointer;
    transition:background .12s, color .12s;
}
.um-header .vm-close:hover, .um-header .vm-close:focus-visible,
.res-header .vm-close:hover, .res-header .vm-close:focus-visible { background:#f11616; color:#fff; }
.um-label { font-weight:600; font-size:.85rem; color:var(--ink); }
#uploadModal .modal-footer, #photoModal .modal-footer { justify-content:center !important; border-top:1px solid var(--line); }
#uploadModal .modal-dialog { max-width:560px; }
#uploadModal .modal-content, #photoModal .modal-content { border:1px solid var(--line) !important; border-radius:0 !important; box-shadow:none; }
#uploadModal .form-select, #photoModal .form-select { border:1px solid var(--line); border-radius:2px; box-shadow:none; font-size:.85rem; }
#uploadModal .form-select:hover:not(:disabled), #photoModal .form-select:hover:not(:disabled), #uploadModal .form-select:focus, #photoModal .form-select:focus { border-color:var(--blue); box-shadow:none; }
#uploadModal .btn-secondary, #photoModal .btn-secondary { background:#fff; border:1px solid var(--line); color:var(--ink); border-radius:2px; font-weight:600; font-size:.85rem; }
#uploadModal .btn-secondary:hover:not(:disabled), #photoModal .btn-secondary:hover:not(:disabled) { background:#fff; border-color:var(--blue); color:var(--blue); }
.um-footer { position:relative; padding:18px 16px; }
.um-percent { position:absolute; right:24px; top:50%; transform:translateY(-50%); font-size:1.05rem; font-weight:700; color:var(--ink); font-variant-numeric:tabular-nums; }

/* ═══ Import result modal ═══ */
.swal2-popup.import-result-popup { display:flex !important; flex-direction:column !important; width:min(980px,94vw) !important; max-width:94vw !important; height:80vh !important; max-height:80vh !important; margin:0 !important; padding:0 !important; border:1px solid var(--line) !important; border-radius:0 !important; box-shadow:none !important; overflow:hidden !important; box-sizing:border-box !important; font-family:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif; }
.import-result-popup .swal2-title { display:none !important; }
.import-result-popup .swal2-html-container { flex:1 1 0 !important; min-height:0 !important; display:block !important; overflow:hidden !important; margin:0 !important; padding:0 !important; text-align:left !important; color:var(--ink) !important; line-height:1.55 !important; }
.import-result-popup .swal2-actions { flex:0 0 auto; width:100% !important; margin:0 !important; padding:14px 24px !important; gap:8px !important; justify-content:center; border-top:1px solid var(--line); box-sizing:border-box; }
.res-body { height:100%; min-height:0; display:flex; flex-direction:column; text-align:left; }
.res-header { flex:0 0 auto; display:flex; align-items:stretch; min-height:52px; padding:0 0 0 24px; border-bottom:1px solid var(--line); }
.res-title { align-self:center; font-size:.95rem; font-weight:600; color:var(--ink); }

/* the ONE scroll area */
.res-inner { flex:1 1 0; min-height:0; display:block !important; overflow-y:auto !important; overflow-x:hidden !important; padding:0 24px 16px !important; }

/* sticky stat cards */
.res-stats { position:sticky; top:0; z-index:5; display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:10px; background:#fff; margin:0 -24px 10px !important; padding:16px 24px 12px !important; border-bottom:1px solid var(--line); }
.res-stat { display:flex; flex-direction:column; align-items:flex-start; text-align:left; background:#fff; border:1px solid var(--line); border-radius:0; box-shadow:none; padding:14px 16px; min-width:0; transition:border-color .15s; }
.res-stat:hover { border-color:var(--blue); }
.res-stat-icon { font-size:1.4rem; line-height:1; color:var(--blue); margin-bottom:10px; }
.res-stat-label { font-size:.68rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--muted); margin-bottom:6px; line-height:1.3; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:100%; }
.res-stat-value { display:inline-block; background:var(--value-bg); padding:2px 10px; border-radius:2px; font-size:1.05rem; font-weight:600; line-height:1.3; color:var(--ink); font-variant-numeric:tabular-nums; }

/* toolbar / search / chips */
.res-toolbar { display:flex; align-items:center; gap:10px; margin-bottom:14px; flex-wrap:wrap; }
.res-search-wrap { position:relative; flex:0 0 auto; width:fit-content; }
.res-search-wrap i { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#adb5bd; font-size:.9rem; }
.res-search { width:280px; padding:8px 12px 8px 34px; border:1px solid var(--line); border-radius:2px; font-size:.85rem; color:var(--ink); outline:none; transition:border-color .15s; }
.res-search::placeholder { color:#adb5bd; text-transform:none; letter-spacing:normal; font-size:.85rem; }
.res-search:hover, .res-search:focus { border-color:var(--blue); box-shadow:none; }
.res-count { font-size:.78rem; color:var(--muted); white-space:nowrap; }
.res-chips { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px; }
.res-chips:empty { display:none; }
.res-chip { flex:0 0 auto; width:fit-content; text-align:center; padding:6px 14px; border-radius:2px; font-size:.75rem; font-weight:700; cursor:pointer; border:1px solid var(--line); background:#fff; color:#475569; transition:background .15s,color .15s,border-color .15s; user-select:none; letter-spacing:.2px; }
.res-chip:hover { border-color:var(--blue); color:var(--blue); }
.res-chip.active { background:var(--blue); color:#fff; border-color:var(--blue); }

/* results table */
.res-results-wrap { flex:none !important; overflow:visible !important; border:1px solid var(--line); }
.res-table { width:100%; border-collapse:collapse; font-size:.85rem; }
.res-table thead th { position:sticky; top:var(--stats-h,0px); z-index:4; background:#fff; color:var(--muted); font-size:.72rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; padding:10px 12px; text-align:left; border-bottom:1px solid var(--line); border-right:1px solid var(--line); white-space:nowrap; }
.res-table th.sortable { cursor:pointer; user-select:none; }
.res-table th.sortable:hover { color:var(--blue); }
.res-table th.sortable .sort-arrow { display:inline-block; width:10px; opacity:.35; font-size:.7rem; margin-left:2px; }
.res-table th.sortable.sort-asc .sort-arrow, .res-table th.sortable.sort-desc .sort-arrow { opacity:1; color:var(--blue); }
.res-table thead th:last-child, .res-table td:last-child { border-right:none; }
.res-table td { padding:10px 12px; border-bottom:1px solid #eef1f4; border-right:1px solid #eef1f4; vertical-align:top; color:#1e293b; }
.res-table tbody tr:nth-child(even) td { background:#f8f9fa; }
.res-table tbody tr:hover td { background:#eef4ff; }
.res-table tbody tr:last-child td { border-bottom:none; }
.res-table tr.res-hidden { display:none; }
.res-empty-row td { text-align:center; color:#94a3b8; padding:20px; font-style:italic; border-bottom:none; }
.res-table td.col-row { text-align:center; color:#64748b; font-variant-numeric:tabular-nums; }
.res-table td.col-name { color:#0f172a; font-weight:600; }
.res-table td.col-rel { color:#1f4e79; font-weight:600; text-align:center; }
.res-table td.col-rel.rel-family-head { background:#fef9c3; color:#854d0e; font-weight:700; }
.res-table td.col-status { color:#1f4e79; font-weight:600; text-align:center; font-size:.78rem; }
.res-table td.col-cat { font-weight:700; text-align:center; font-size:.78rem; }
.badge-cat { display:inline-block; padding:2px 9px; border-radius:3px; font-size:.75rem; font-weight:700; margin-right:6px; white-space:nowrap; }
.res-table tbody tr.row-household-head > td { background:#fef9c3 !important; }
.res-table tbody tr.row-household-head:hover > td { background:#fef08a !important; }

/* hide the scrollbar on the modal's scroll area (still scrolls) */
.res-inner { scrollbar-width:none; -ms-overflow-style:none; }
.res-inner::-webkit-scrollbar { display:none; }

/* ═══ Duplicate-import warning ═══ */
.swal2-popup.dup-import-popup { width:min(440px,92vw) !important; padding:24px 24px 20px !important; border:1px solid var(--line) !important; border-radius:0 !important; box-shadow:none !important; font-family:'Inter',-apple-system,'Helvetica Neue',Arial,sans-serif; }
.dup-import-popup .swal2-icon { transform:scale(.75); margin:0 auto 4px !important; }
.dup-import-popup .swal2-title { font-size:1.1rem !important; font-weight:600 !important; text-transform:none !important; letter-spacing:0 !important; color:var(--ink) !important; padding:0 !important; margin:0 0 8px !important; }
.dup-import-popup .swal2-html-container { font-size:.88rem !important; line-height:1.6 !important; color:var(--muted) !important; margin:0 !important; padding:0 !important; }
.dup-import-popup .swal2-html-container b { color:var(--ink); }
.swal2-popup.dup-import-popup .swal2-actions { margin:20px 0 0 !important; gap:8px !important; width:100%; }
.swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm, .swal2-popup.dup-import-popup .swal2-actions button.swal2-cancel { display:inline-flex !important; align-items:center; justify-content:center; gap:8px; min-width:120px; margin:0 !important; font:600 .85rem 'Inter',sans-serif !important; padding:10px 22px !important; border-radius:2px !important; box-shadow:none !important; background:#fff !important; background-image:none !important; transition:background-color .15s, color .15s, border-color .15s; }

/* Continue: blue outline, fills on hover */
.swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm, .swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm * { color:var(--blue) !important; -webkit-text-fill-color:var(--blue) !important; }
.swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm { border:1px solid var(--blue) !important; }
.swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm:hover, .swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm:focus { background:var(--blue) !important; }
.swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm:hover, .swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm:hover *, .swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm:focus, .swal2-popup.dup-import-popup .swal2-actions button.swal2-confirm:focus * { color:#fff !important; -webkit-text-fill-color:#fff !important; }

/* Stop: neutral outline, red on hover */
.swal2-popup.dup-import-popup .swal2-actions button.swal2-cancel { color:var(--ink) !important; -webkit-text-fill-color:var(--ink) !important; border:1px solid var(--line) !important; }
.swal2-popup.dup-import-popup .swal2-actions button.swal2-cancel:hover { background:#ef4444 !important; border-color:#ef4444 !important; color:#fff !important; -webkit-text-fill-color:#fff !important; }

/* ═══ Result popup buttons ═══ */
.swal2-popup.import-result-popup .swal2-actions button.swal2-confirm, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel { display:inline-flex !important; align-items:center; justify-content:center; gap:8px; min-width:170px; margin:0 !important; padding:10px 22px !important; font:600 .85rem 'Inter',sans-serif !important; background:#fff !important; background-image:none !important; border:1px solid var(--blue) !important; border-radius:2px !important; box-shadow:none !important; outline:none !important; cursor:pointer; transition:background-color .15s, color .15s, border-color .15s; }

/* normal: blue label + icon */
.swal2-popup.import-result-popup .swal2-actions button.swal2-confirm, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm *, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel * { color:var(--blue) !important; -webkit-text-fill-color:var(--blue) !important; }

/* hover / focus / pressed: filled blue, white label + icon */
.swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:hover, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:focus, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:active, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:hover, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:focus, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:active { background:var(--blue) !important; border-color:var(--blue) !important; }
.swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:hover *, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:focus *, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:active *, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:hover *, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:focus *, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:active *, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:hover, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:focus, .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm:active, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:hover, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:focus, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel:active { color:#fff !important; -webkit-text-fill-color:#fff !important; }

/* ═══ Responsive ═══ */
@media (max-width:991px) {
    .step1-grid { min-height:auto; padding:32px 0; }
    .res-search, .res-search-wrap { width:100%; }
    .res-stats { grid-template-columns:repeat(3,minmax(0,1fr)); }
}

@media (max-width:575px) {
    .page-body { padding:0 16px; }
    .dash-card { max-width:none; }
    .swal2-popup.import-result-popup { width:96vw !important; max-width:96vw !important; height:90vh !important; max-height:90vh !important; }
    .res-header { padding:0 0 0 14px; }
    .res-inner { padding:0 14px 12px !important; }
    .res-stats { margin:0 -14px 8px !important; padding:12px 14px 8px !important; grid-template-columns:repeat(5,minmax(76px,1fr)); overflow-x:auto; gap:6px; }
    .res-stat { padding:8px; }
    .res-stat-icon { display:none; }
    .res-stat-label { font-size:.6rem; letter-spacing:0; }
    .import-result-popup .swal2-confirm, .import-result-popup .swal2-cancel { flex:1; }
    .swal2-popup.import-result-popup .swal2-actions button.swal2-confirm, .swal2-popup.import-result-popup .swal2-actions button.swal2-cancel { min-width:0; flex:1; }
}
</style>

</head>
<body>

<?php include __DIR__ . '/../../includes/navbar.php'; ?>

<?php if ($importResult): ?>
<script>
window.__importResult = <?= json_encode($importResult, JSON_UNESCAPED_UNICODE) ?>;
</script>
<?php endif; ?>

<?php if ($importDuplicateWarning): ?>
<script>
window.__importDuplicateWarning = <?= json_encode($importDuplicateWarning, JSON_UNESCAPED_UNICODE) ?>;
</script>
<?php endif; ?>

<div class="page-body">

    <?php if ($errors): ?>
    <div class="alert alert-danger mb-3">
        <?php foreach ($errors as $e): ?><div><?= h($e) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($step === 1 || ($step === 2 && !empty($headers))): ?>
    <div class="step1-grid">
    <div class="d-flex flex-row align-items-stretch justify-content-center flex-wrap" style="gap:18px; width:100%;">

      <!-- ── HOUSEHOLD FILE CARD (opens modal) ───────────────────────── -->
      <div class="dash-card">
          <i class="bi bi-file-earmark-spreadsheet dash-icon"></i>
          <h3>Upload Household File</h3>
          <p>Upload an Excel file of household leaders and members into the registry.</p>
          <button type="button" class="s-btn" data-bs-toggle="modal" data-bs-target="#uploadModal">
              <i class="bi bi-upload"></i> Upload File
          </button>
      </div>

      <!-- ── PHOTO CARD (opens modal) ────────────────────────────────── -->
      <div class="dash-card" id="photoUploadCard">
          <i class="bi bi-images dash-icon"></i>
          <h3>Upload Resident Photos</h3>
          <p>Upload a folder of resident photos and match them to residents by name.</p>
          <button type="button" class="s-btn" data-bs-toggle="modal" data-bs-target="#photoModal">
              <i class="bi bi-folder2-open"></i> Upload Photos
          </button>
      </div>

    </div>
    </div>
    <?php endif; ?>

</div>

<!-- ── UPLOAD MODAL ───────────────────────────────────────────────────── -->
<?php $importing = ($step === 2 && !empty($headers)); ?>
<div class="modal fade" id="uploadModal" tabindex="-1" aria-labelledby="uploadModalLabel" aria-hidden="true"<?= $importing ? ' data-bs-backdrop="static" data-bs-keyboard="false"' : '' ?>>
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" enctype="multipart/form-data" id="uploadForm">
                <input type="hidden" name="step" value="2">
                <input type="file" name="csv_file" id="fileInput" accept=".xlsx,.xls" class="d-none">

                <div class="modal-header um-header">
                    <h5 class="modal-title" id="uploadModalLabel">Upload Household File</h5>
                    <?php if (!$importing): ?>
                    <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
                    <?php endif; ?>
                </div>

                <div class="modal-body p-4">
                    <div class="row align-items-center mb-3">
                        <label class="col-sm-3 um-label" for="uploadMunicipality">Municipality :</label>
                        <div class="col-sm-9">
                            <select name="upload_municipality" id="uploadMunicipality" class="form-select"<?= $importing ? ' disabled' : '' ?>>
                                <?php if ($importing): ?>
                                <option value="<?= h($_SESSION['import_city_municipality'] ?? '') ?>" selected><?= h($_SESSION['import_city_municipality'] ?? '') ?></option>
                                <?php else: ?>
                                <option value="">Select municipality</option>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row align-items-center mb-1">
                        <label class="col-sm-3 um-label" for="uploadBarangay">Barangay :</label>
                        <div class="col-sm-9">
                            <div class="input-group">
                                <select name="upload_barangay" id="uploadBarangay" class="form-select" disabled>
                                    <?php if ($importing): ?>
                                    <option value="<?= h($_SESSION['import_barangay'] ?? '') ?>" selected><?= h($_SESSION['import_barangay'] ?? '') ?></option>
                                    <?php else: ?>
                                    <option value="">Select Barangay</option>
                                    <?php endif; ?>
                                </select>
                                <button type="button" class="btn btn-secondary" id="uploadResetBtn"<?= $importing ? ' disabled' : '' ?>>Reset</button>
                            </div>
                        </div>
                    </div>

                    <div id="selectedFileName" class="small text-muted mt-3 d-none"></div>
                </div>

                <div class="modal-footer um-footer justify-content-center gap-2">
                    <button type="button" class="btn btn-danger btn-upload-file" id="submitBtn">
                        <?php if ($importing): ?>Importing…<?php else: ?>Upload File <i class="bi bi-upload ms-1"></i><?php endif; ?>
                    </button>
                    <button type="button" class="btn btn-success d-none" id="confirmUploadBtn" style="font-weight:600;padding:8px 20px;">
                        Upload <i class="bi bi-cloud-arrow-up ms-1"></i>
                    </button>
                    <span class="um-percent<?= $importing ? '' : ' d-none' ?>" id="zonePercent">0%</span>
                </div>
            </form>

            <?php if ($importing): ?>
            <form method="POST" id="autoImportForm" style="display:none;">
                <input type="hidden" name="step" value="3">
            <?php if (!$isXlsx): ?>
                <?php foreach ($autoMap as $colIdx => $dbCol): ?>
                <input type="hidden" name="map[<?= $colIdx ?>]" value="<?= h($dbCol) ?>">
                <?php endforeach; ?>
            <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($importing): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const totalRows = <?= count($rows) ?>;
    const dup = window.__importDuplicateWarning;
    const modalEl = document.getElementById('uploadModal');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();

    function goAhead() {
        showLoading(totalRows);
        document.getElementById('autoImportForm').submit();
    }

    if (dup) {
        Swal.fire({
            icon: 'warning',
            title: 'This file looks already imported',
            html: `<b>${dup.filename}</b> with the same <b>${dup.total_rows}</b> rows` +
                ` was already imported on ${new Date(dup.previous_at).toLocaleString()}.` +
                `<br><br>Continue importing anyway?`,
            showCancelButton: true,
            confirmButtonText: '<i class="bi bi-upload"></i> Continue',
            cancelButtonText:  '<i class="bi bi-x-lg"></i> Stop',
            focusConfirm: false,
            buttonsStyling: false,                       // let our CSS control the buttons
            customClass: { popup: 'dup-import-popup' },
        }).then(res => { 
            if (res.isConfirmed) {
                goAhead();
            } else {
                window.location.href = 'import_csv.php';
            }
        });
    } else {
        goAhead();
    }
});
</script>
<?php endif; ?>

<!-- ── PHOTO UPLOAD MODAL ─────────────────────────────────────────────── -->
<div class="modal fade" id="photoModal" tabindex="-1" aria-labelledby="photoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header um-header">
                <h5 class="modal-title" id="photoModalLabel">Upload Resident Photos</h5>
                <button type="button" class="vm-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
            </div>

            <div class="modal-body p-4">
                <input type="file" id="photoFolderInput" webkitdirectory directory multiple
                    accept="image/jpeg,image/png,image/gif,image/webp" class="d-none">

                <div class="row align-items-center mb-3">
                    <label class="col-sm-3 um-label" for="photoMunicipalityFilter">Municipality :</label>
                    <div class="col-sm-9">
                        <select id="photoMunicipalityFilter" class="form-select">
                            <option value="">Select municipality</option>
                        </select>
                    </div>
                </div>
                <div class="row align-items-center mb-1">
                    <label class="col-sm-3 um-label" for="photoBarangayFilter">Barangay :</label>
                    <div class="col-sm-9">
                        <div class="input-group">
                            <select id="photoBarangayFilter" class="form-select" disabled>
                                <option value="">Select Barangay</option>
                            </select>
                            <button type="button" class="btn btn-secondary" id="photoResetBtn">Reset</button>
                        </div>
                    </div>
                </div>

                <div id="photoMatchSummary" class="small text-muted mt-3" style="display:none;"></div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-upload-file" id="photoUploadBtn">
                    Select Photo Folder <i class="bi bi-folder2-open ms-1"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
const RING_CIRC = 2 * Math.PI * 86; // matches r="86" on the progress ring

function showLoading(totalRows) {
    const zone        = document.getElementById('dropZone');
    const zoneLabel    = document.getElementById('zoneLabel');
    const zonePercent = document.getElementById('zonePercent');

    if (zone) {
        zone.classList.add('loading');
        zone.style.pointerEvents = 'none';
    }
    if (zoneLabel) zoneLabel.textContent = totalRows > 0 ? `Importing ${totalRows} records…` : 'Processing file…';

    let pct = 0;
    const tick = setInterval(() => {
        pct += (85 - pct) * 0.035;
        if (pct > 84) pct = 84;
        if (zonePercent) zonePercent.textContent = Math.round(pct) + '%';
    }, 60);
    window.__ldrTick = tick;
}

function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g,
        c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function relCellClass(rel) {
    return rel === 'HOUSEHOLD HEAD' ? 'col-rel rel-family-head' : 'col-rel';
}

function categorizeReason(reason) {
    const r = reason || '';
    if (/manually skipped/i.test(r))                 return { label: 'MANUAL',    fg: '#374151', bg: '#f3f4f6' };
    if (/updated:/i.test(r))                          return { label: 'UPDATED',   fg: '#065f46', bg: '#d1fae5' };
    if (/already exists.*reused/i.test(r))           return { label: 'REUSED HH', fg: '#1e40af', bg: '#dbeafe' };
    if (/duplicate/i.test(r))                         return { label: 'DUPLICATE', fg: '#9d174d', bg: '#fce7f3' };
    if (/invalid sex/i.test(r))                      return { label: 'BAD SEX',   fg: '#92400e', bg: '#fef3c7' };
    if (/no family head found/i.test(r))             return { label: 'NO HEAD',   fg: '#991b1b', bg: '#fee2e2' };
    if (/municipality.*not found|does not exist|missing/i.test(r)) return { label: 'ADDRESS',  fg: '#b45309', bg: '#ffedd5' };
    if (/is required/i.test(r))                      return { label: 'MISSING',   fg: '#991b1b', bg: '#fee2e2' };
    if (/db insert error|household insert error/i.test(r)) return { label: 'DB ERROR', fg: '#7f1d1d', bg: '#fecaca' };
    return { label: 'OTHER', fg: '#374151', bg: '#f3f4f6' };
}

function buildCatBadge(reason) {
    const c = categorizeReason(reason);
    return `<span class="badge-cat" style="background:${c.bg};color:${c.fg};">${c.label}</span>`;
}

function classifyRecord(x) {
    const reason = x.reason || '';

    if (!reason) return { status: 'INSERTED', label: 'NEW', fg: '#1e3a8a', bg: '#dbeafe' };

    if (typeof x.changed === 'boolean') {
        return x.changed
            ? { status: 'UPDATED',   label: 'UPDATED',   fg: '#065f46', bg: '#d1fae5' }
            : { status: 'DUPLICATE', label: 'DUPLICATE', fg: '#9d174d', bg: '#fce7f3' };
    }

    if (/manually skipped/i.test(reason))                             return { status: 'SKIPPED', label: 'MANUAL',   fg: '#374151', bg: '#f3f4f6' };
    if (/invalid sex/i.test(reason))                                  return { status: 'SKIPPED', label: 'BAD SEX',  fg: '#92400e', bg: '#fef3c7' };
    if (/no family head found/i.test(reason))                         return { status: 'SKIPPED', label: 'NO HEAD',  fg: '#991b1b', bg: '#fee2e2' };
    if (/municipality.*not found|does not exist|missing/i.test(reason)) return { status: 'SKIPPED', label: 'ADDRESS', fg: '#b45309', bg: '#ffedd5' };
    if (/is required/i.test(reason))                                  return { status: 'SKIPPED', label: 'MISSING', fg: '#991b1b', bg: '#fee2e2' };
    if (/db insert error|household insert error/i.test(reason))       return { status: 'SKIPPED', label: 'DB ERROR', fg: '#7f1d1d', bg: '#fecaca' };
    return { status: 'SKIPPED', label: 'OTHER', fg: '#374151', bg: '#f3f4f6' };
}

// CHANGED: no "Other" fallback — an empty relationship stays empty.
// "[Unknown]" (the server's placeholder in skip messages) is also shown empty.
function extractRelationship(x) {
    if (x.relationship) return x.relationship;
    const m = (x.reason || '').match(/^\[([^\]]+)\]/);
    if (!m || m[1].toUpperCase() === 'UNKNOWN') return '';
    return m[1];
}

function buildResultModal(r) {
    // CHANGED: inserted rows also pass through extractRelationship so an empty
    // value stays '' (it used to fall back to 'Other').
    const records = [
        ...(r.insertedRows || []).map(x => ({ ...x, reason: '', relationship: x.relationship || '' })),
        ...(r.skippedRows  || []).map(x => ({ ...x, relationship: extractRelationship(x) })),
    ].map(x => ({ ...x, cls: classifyRecord(x) }));

    records.sort((a, b) => a.row - b.row);

    const insertedCount  = records.filter(x => x.cls.status === 'INSERTED').length;
    const updatedCount   = records.filter(x => x.cls.status === 'UPDATED').length;
    const duplicateCount = records.filter(x => x.cls.status === 'DUPLICATE').length;
    const skippedCount   = records.filter(x => x.cls.status === 'SKIPPED').length;

    const isError = insertedCount === 0 && updatedCount === 0 && skippedCount > 0;
    const hasPartial = skippedCount > 0;
    const titleTx = isError
        ? 'Import Failed'
        : (hasPartial ? 'Partial Import' : 'Import Complete');

    // Same card layout as the dashboard stat cards: icon, label, value
    const statCard = (icon, label, num) => `<div class="res-stat">
            <i class="bi ${icon} res-stat-icon"></i>
            <div class="res-stat-label">${label}</div>
            <div class="res-stat-value">${num}</div>
        </div>`;

    const statsHtml = `<div class="res-stats">
        ${statCard('bi-files', 'Total Rows', r.total)}
        ${statCard('bi-person-plus', 'Inserted', insertedCount)}
        ${statCard('bi-arrow-repeat', 'Updated', updatedCount)}
        ${statCard('bi-copy', 'Duplicate', duplicateCount)}
        ${statCard('bi-slash-circle', 'Skipped', skippedCount)}
    </div>`;

    const toolbarHtml = `
        <div class="res-toolbar">
            <div class="res-search-wrap">
                <i class="bi bi-search"></i>
                <input type="text" class="res-search" id="resSearch" placeholder="Search" oninput="filterResultTable()">
            </div>
            <span class="res-count" id="resCount"></span>
        </div>
        <div class="res-chips" id="resChips"></div>
    `;

    let tableHtml = `<div class="res-results-wrap">
        <table class="res-table" id="table-records">
            <thead><tr>
                <th class="sortable" data-key="row" data-type="num" style="text-align:center;" onclick="sortResultTable('row','num',this)">Row <span class="sort-arrow">▲</span></th>
                <th class="sortable" data-key="name" data-type="text" onclick="sortResultTable('name','text',this)">Name <span class="sort-arrow">▲</span></th>
                <th style="width:100px;text-align:center;">Status</th>
                <th style="width:100px;text-align:center;">Category</th>
                <th class="sortable" data-key="relationship" data-type="text" style="text-align:center;" onclick="sortResultTable('relationship','text',this)">Relationship <span class="sort-arrow">▲</span></th>
            </tr></thead>
            <tbody>`;

    records.forEach(x => {
        const name = esc(x.name || '—');
        const rel = esc(x.relationship || '');
        const search = esc((x.row + ' ' + (x.name || '') + ' ' + (x.reason || '') + ' ' + (x.relationship || '')).toLowerCase());
        const isHead = (x.relationship || '').toUpperCase() === 'HOUSEHOLD HEAD';

        tableHtml += `<tr data-row="${x.row}" data-name="${name}" data-relationship="${rel}" data-search="${search}"${isHead ? ' class="row-household-head"' : ''}>
            <td class="col-row">${x.row}</td>
            <td class="col-name">${name}</td>
            <td class="col-status">${x.cls.status}</td>
            <td class="col-cat" style="background:${x.cls.bg};color:${x.cls.fg};">${x.cls.label}</td>
            <td class="${relCellClass(x.relationship)}">${rel.toUpperCase()}</td>
        </tr>`;
    });

    if (records.length === 0) {
        tableHtml += `<tr class="res-empty-row"><td colspan="5">No rows to show</td></tr>`;
    }
    tableHtml += `</tbody></table></div>`;

    return `
        <div class="res-body">
            <div class="res-header">
                <div class="res-title">${titleTx}</div>
                <button type="button" class="vm-close" onclick="Swal.close()" aria-label="Close"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="res-inner">
                ${statsHtml}
                ${toolbarHtml}
                ${tableHtml}
            </div>
        </div>
    `;
}

function buildCategoryChips() {
    const chipsWrap = document.getElementById('resChips');
    const table = document.getElementById('table-records');
    if (!chipsWrap || !table) return;
    const seen = new Set();
    table.querySelectorAll('tbody tr').forEach(tr => {
        const v = tr.getAttribute('data-relationship');
        if (v) seen.add(v);
    });
    if (seen.size <= 1) { chipsWrap.innerHTML = ''; return; }
    let html = `<span class="res-chip active" data-filter="__all__" onclick="applyCategoryFilter('__all__', this)">All</span>`;
    const ordered = [...seen].sort((a, b) => (a === 'FAMILY HEAD' ? -1 : b === 'FAMILY HEAD' ? 1 : a.localeCompare(b)));
    ordered.forEach(v => {
        html += `<span class="res-chip" data-filter="${esc(v)}" onclick="applyCategoryFilter(this.dataset.filter, this)">${esc(v.toUpperCase())}</span>`;
    });
    chipsWrap.innerHTML = html;
}

window.applyCategoryFilter = function (value, el) {
    document.querySelectorAll('.res-chip').forEach(c => c.classList.remove('active'));
    if (el) el.classList.add('active');
    filterResultTable();
};

window.filterResultTable = function () {
    const table = document.getElementById('table-records');
    if (!table) return;
    const query = (document.getElementById('resSearch')?.value || '').toLowerCase().trim();
    const activeChip = document.querySelector('.res-chip.active');
    const filterVal = activeChip ? activeChip.getAttribute('data-filter') : '__all__';

    let shown = 0, total = 0;
    table.querySelectorAll('tbody tr').forEach(tr => {
        if (tr.classList.contains('res-empty-row')) return;
        total++;
        const searchBlob = tr.getAttribute('data-search') || '';
        const matchesSearch = !query || searchBlob.includes(query);
        const matchesFilter = filterVal === '__all__' || tr.getAttribute('data-relationship') === filterVal;
        const visible = matchesSearch && matchesFilter;
        tr.classList.toggle('res-hidden', !visible);
        if (visible) shown++;
    });

    const countEl = document.getElementById('resCount');
    if (countEl) countEl.textContent = `${shown} of ${total} shown`;
};

window.sortResultTable = function (key, type, thEl) {
    const table = document.getElementById('table-records');
    if (!table) return;
    const tbody = table.querySelector('tbody');
    const rowsArr = Array.from(tbody.querySelectorAll('tr')).filter(tr => !tr.classList.contains('res-empty-row'));

    const dir = thEl.classList.contains('sort-asc') ? -1 : 1;
    rowsArr.sort((a, b) => {
        let av = a.getAttribute('data-' + key) || '';
        let bv = b.getAttribute('data-' + key) || '';
        if (type === 'num') return (parseFloat(av) - parseFloat(bv)) * dir;
        return av.localeCompare(bv) * dir;
    });

    thEl.parentElement.querySelectorAll('th.sortable').forEach(th => th.classList.remove('sort-asc', 'sort-desc'));
    thEl.classList.add(dir === 1 ? 'sort-asc' : 'sort-desc');
    rowsArr.forEach(tr => tbody.appendChild(tr));
};

(function () {
    if (!window.__importResult) return;
    const r = window.__importResult;
    Swal.fire({
        html: buildResultModal(r),
        showConfirmButton: true,
        showCancelButton: true,
        confirmButtonText: '<i class="bi bi-upload"></i> Import Another File',
        cancelButtonText:  '<i class="bi bi-x-lg"></i> Close',
        focusConfirm: false,        // don't auto-focus (and auto-fill) the button
        buttonsStyling: false,      // let our CSS fully control the buttons
        reverseButtons: false,
        width: '980px',
        padding: '0',
        customClass: { popup: 'import-result-popup', htmlContainer: 'text-start' },
        didOpen: (popup) => {
            buildCategoryChips();
            filterResultTable();

            const inner = popup.querySelector('.res-inner');
            const stats = popup.querySelector('.res-stats');
            const syncStatsHeight = () => inner.style.setProperty('--stats-h', stats.offsetHeight + 'px');
            syncStatsHeight();
            new ResizeObserver(syncStatsHeight).observe(stats);

            // Start in the search box, so the X doesn't look selected when the window opens
            popup.querySelector('#resSearch').focus();
        },
    }).then(res => {
        if (res.isConfirmed) {
            // CHANGED: open the upload modal (municipality/barangay + file)
            const modalEl = document.getElementById('uploadModal');
            if (modalEl) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else {
                window.location.href = 'import_csv.php';
            }
        }
    });
})();

// ── Upload modal: location selects, reset, and file picker ──────────────
(function () {
    const muniSel    = document.getElementById('uploadMunicipality');
    const brgySel    = document.getElementById('uploadBarangay');
    const resetBtn   = document.getElementById('uploadResetBtn');
    const uploadBtn  = document.getElementById('submitBtn');
    const confirmBtn = document.getElementById('confirmUploadBtn');
    const fileNameEl = document.getElementById('selectedFileName');
    const fileInput  = document.getElementById('fileInput');
    const form       = document.getElementById('uploadForm');
    const modalEl    = document.getElementById('uploadModal');
    if (!muniSel || !brgySel || !uploadBtn || !confirmBtn || !fileInput || !form) return;

    let locationData = {};
    fetch('../../ph_municipal_brgy_2019v2.json')
        .then(r => r.json())
        .then(data => {
            locationData = data;
            Object.keys(data).sort().forEach(mun => {
                const opt = document.createElement('option');
                opt.value = mun;
                opt.textContent = mun;
                muniSel.appendChild(opt);
            });
        });

    function clearSelection() {
        fileInput.value = '';
        confirmBtn.classList.add('d-none');
        confirmBtn.disabled = false;
        fileNameEl.classList.add('d-none');
        fileNameEl.textContent = '';
    }

    function resetBarangay() {
        brgySel.innerHTML = '<option value="">Select Barangay</option>';
        brgySel.disabled = true;
    }

    muniSel.addEventListener('change', function () {
        const mun = this.value;
        resetBarangay();
        if (mun && locationData[mun]) {
            locationData[mun].forEach(brgy => {
                const opt = document.createElement('option');
                opt.value = brgy;
                opt.textContent = brgy;
                brgySel.appendChild(opt);
            });
            brgySel.disabled = false;
        }
    });

    function resetAll() {
        muniSel.value = '';
        resetBarangay();
        clearSelection();
    }

    resetBtn.addEventListener('click', resetAll);

    if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', function () {
            uploadBtn.disabled = false;
            uploadBtn.innerHTML = 'Upload File <i class="bi bi-upload ms-1"></i>';
            clearSelection();
        });
    }

    // "Upload File" → validate location, then open the file picker
    uploadBtn.addEventListener('click', function () {
        if (!muniSel.value || !brgySel.value) {
            Swal.fire({
                icon: 'warning',
                title: 'Select an address',
                text: 'Please select a Municipality and Barangay before uploading.',
                confirmButtonColor: '#2366CA',
                target: modalEl || undefined,
            });
            return;
        }
        clearSelection();
        fileInput.click();
    });

    // File picked → only show the name and reveal the Upload button (NO auto-submit)
    fileInput.addEventListener('change', function () {
        if (!this.files.length) { clearSelection(); return; }
        fileNameEl.textContent = 'Selected file: ' + this.files[0].name;
        fileNameEl.classList.remove('d-none');
        confirmBtn.classList.remove('d-none');
    });

    // "Upload" button → validate, then submit to step 2
    confirmBtn.addEventListener('click', function () {
        if (!fileInput.files.length) return;
        if (!muniSel.value || !brgySel.value) {
            Swal.fire({
                icon: 'warning',
                title: 'Select an address',
                text: 'Please select a Municipality and Barangay before uploading.',
                confirmButtonColor: '#2366CA',
                target: modalEl || undefined,
            });
            return;
        }
        confirmBtn.disabled = true;
        confirmBtn.classList.add('d-none');
        uploadBtn.disabled = true;
        uploadBtn.textContent = 'Uploading…';
        const pctEl = document.getElementById('zonePercent');
        if (pctEl) pctEl.classList.remove('d-none');
        muniSel.style.pointerEvents = 'none';
        showLoading(0);
        form.submit();
    });
})();

(function () {
    <?php if (!empty($_SESSION['import_swal_error'])): ?>
    Swal.fire({
        icon: 'error',
        title: 'Empty File',
        text: <?= json_encode($_SESSION['import_swal_error']) ?>,
        confirmButtonText: 'OK',
        confirmButtonColor: '#dc3545',
        width: '350px',
    });
    <?php unset($_SESSION['import_swal_error']); ?>
    <?php endif; ?>
})();
</script>

<script>
(function () {
    const folderInput  = document.getElementById('photoFolderInput');
    const uploadBtn    = document.getElementById('photoUploadBtn');
    const resetBtn     = document.getElementById('photoResetBtn');
    const muniFilter   = document.getElementById('photoMunicipalityFilter');
    const brgyFilter   = document.getElementById('photoBarangayFilter');
    const matchSummary = document.getElementById('photoMatchSummary');
    const modalEl      = document.getElementById('photoModal');
    if (!muniFilter) return;

    const esc = s => String(s ?? '').replace(/[&<>"']/g,
        c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    const allowedExt = /\.(jpe?g|jfif|png|gif|webp)$/i;
    const maxSizeMB  = 5;
    let pending   = [];      // image files chosen from the folder
    let uploading = false;

    const LABEL_SELECT = 'Select Photo Folder <i class="bi bi-folder2-open ms-1"></i>';
    const LABEL_UPLOAD = 'Upload Photos <i class="bi bi-upload ms-1"></i>';

    // ── Municipality / Barangay dropdowns ───────────────────────────────────
    let photoLocationData = {};
    fetch('../../ph_municipal_brgy_2019v2.json')
        .then(r => r.json())
        .then(data => {
            photoLocationData = data;
            Object.keys(data).sort().forEach(mun => {
                const opt = document.createElement('option');
                opt.value = mun;
                opt.textContent = mun;
                muniFilter.appendChild(opt);
            });
        });

    function resetBarangay() {
        brgyFilter.innerHTML = '<option value="">Select Barangay</option>';
        brgyFilter.disabled = true;
    }

    function resetPending() {
        pending = [];
        matchSummary.style.display = 'none';
        matchSummary.innerHTML = '';
        folderInput.value = '';
        uploadBtn.disabled = false;
        uploadBtn.innerHTML = LABEL_SELECT;
    }

    muniFilter.addEventListener('change', function () {
        const mun = this.value;
        resetBarangay();
        if (mun && photoLocationData[mun]) {
            photoLocationData[mun].forEach(brgy => {
                const opt = document.createElement('option');
                opt.value = brgy;
                opt.textContent = brgy;
                brgyFilter.appendChild(opt);
            });
            brgyFilter.disabled = false;
        }
        resetPending();
    });

    brgyFilter.addEventListener('change', resetPending);

    resetBtn.addEventListener('click', function () {
        muniFilter.value = '';
        resetBarangay();
        resetPending();
    });

    if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', function () {
            if (!uploading) resetPending();
        });
    }

    // ── Step 1: pick the folder (the server does the name matching) ─────────
    folderInput.addEventListener('change', function () {
        const all   = Array.from(this.files);
        const files = all.filter(f => allowedExt.test(f.name));

        if (!files.length) {
            Swal.fire({
                icon: 'error',
                title: 'No valid images',
                html: 'Found ' + all.length + ' file(s), none are JPG/PNG/GIF/WEBP.<br>' +
                      'Example: <b>' + (all[0] ? esc(all[0].name) : '—') + '</b>'
            });
            resetPending();
            return;
        }

        const oversized = files.filter(f => f.size > maxSizeMB * 1024 * 1024);
        pending = files.filter(f => f.size <= maxSizeMB * 1024 * 1024);

        let msg = `${pending.length} photo(s) ready to upload to ${brgyFilter.value}, ${muniFilter.value}.`;
        if (oversized.length) msg += ` ${oversized.length} skipped (over ${maxSizeMB}MB).`;
        matchSummary.textContent = msg;
        matchSummary.style.display = 'block';

        if (pending.length) {
            uploadBtn.innerHTML = LABEL_UPLOAD;
        } else {
            resetPending();
        }
    });

    // ── Step 2: upload one by one ───────────────────────────────────────────
    uploadBtn.addEventListener('click', function () {
        // Mode 1: no files chosen yet → validate address, open folder picker
        if (!pending.length) {
            if (!muniFilter.value || !brgyFilter.value) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Select an address',
                    text: 'Choose a municipality and barangay first, so names are matched within the correct area.',
                    confirmButtonColor: '#2366CA',
                });
                return;
            }
            folderInput.value = '';
            folderInput.click();
            return;
        }

        // Mode 2: upload
        uploading = true;
        uploadBtn.disabled = true;
        const files = pending.slice();
        const muni = muniFilter.value, brgy = brgyFilter.value;
        let done = 0, ok = 0, failed = 0;
        const results = [], ignoredList = [];
        uploadBtn.textContent = `Uploading 0/${files.length}...`;

        function next(i) {
            if (i >= files.length) {
                uploading = false;
                showUploadResult(results, ok, failed, ignoredList);
                resetPending();
                return;
            }

            const file = files[i];
            const fd = new FormData();
            fd.append('municipality', muni);
            fd.append('barangay', brgy);
            fd.append('profile_image', file, file.name);

            fetch('../residents/upload_photo.php', { method: 'POST', body: fd })
                .then(r => r.text().then(t => {
                    try { return JSON.parse(t); }
                    catch (e) { return { success: false, message: `Server error (HTTP ${r.status}): ` + t.slice(0, 200) }; }
                }))
                .then(res => {
                    if (res.success) {
                        ok++;
                        results.push({ name: file.name, personName: res.resident || '', success: true });
                    } else if (res.ignored) {
                        ignoredList.push({ name: file.name, message: res.message || 'Ignored' });
                    } else {
                        failed++;
                        results.push({ name: file.name, personName: '', success: false, message: res.message || 'Unknown error from server' });
                    }
                })
                .catch(err => {
                    failed++;
                    results.push({ name: file.name, personName: '', success: false, message: 'Network/request error: ' + err.message });
                })
                .finally(() => {
                    done++;
                    uploadBtn.textContent = `Uploading ${done}/${files.length}...`;
                    next(i + 1);
                });
        }
        next(0);
    });

    function showUploadResult(results, ok, failed, ignoredList) {
        let html = `<div class="text-start"><b>${ok}</b> uploaded, <b>${failed}</b> failed, <b>${ignoredList.length}</b> ignored.</div>`;

        const failures = results.filter(r => !r.success);
        if (failures.length) {
            html += `<div class="text-danger mt-2 mb-1 text-start"><b>Failed:</b></div><ul class="mb-2 ps-3 text-start">` +
                failures.map(r => `<li><b>${esc(r.name)}</b><br><span style="color:#991b1b;">${esc(r.message)}</span></li>`).join('') + `</ul>`;
        }
        if (ignoredList.length) {
            html += `<div class="text-muted mt-2 mb-1 text-start"><b>Ignored:</b></div><ul class="mb-2 ps-3 text-start small">` +
                ignoredList.map(r => `<li><b>${esc(r.name)}</b><br><span style="color:#6b7280;">${esc(r.message)}</span></li>`).join('') + `</ul>`;
        }
        const successes = results.filter(r => r.success);
        if (successes.length) {
            html += `<div class="text-success text-start"><b>Uploaded:</b></div><ul class="mb-0 ps-3 text-start">` +
                successes.map(r => `<li>${esc(r.name)} → ${esc(r.personName)}</li>`).join('') + `</ul>`;
        }

        Swal.fire({
            icon: failed === 0 ? (ok === 0 ? 'warning' : 'success') : (ok === 0 ? 'error' : 'warning'),
            title: failed === 0 ? (ok === 0 ? 'Nothing uploaded' : 'Upload complete') : (ok === 0 ? 'Upload failed' : 'Upload finished with errors'),
            html,
            confirmButtonText: 'OK',
            confirmButtonColor: failed === 0 ? '#198754' : '#dc3545',
        });
    }
})();
</script>

</body>
</html>