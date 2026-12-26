<?php
/**
 * GOVERNMENT STYLE PDF REPORT
 * Dynamic font size (scales down from 10pt until everything fits)
 * Optional font size override via POST font_size_override
 * Pre-flight WARNING (not hard block) — user can still Print Anyway via force=1
 * All data cells vertically centered (manual offset + Rect border)
 * "HH NO." column (first) counts each household head
 */

$tcpdfCandidates = [
    __DIR__ . '/../../vendor/tecnickcom/tcpdf/tcpdf.php',
    __DIR__ . '/../../../vendor/tecnickcom/tcpdf/tcpdf.php',
    '/usr/share/php/tcpdf/tcpdf.php',
];

$tcpdfPath = null;
foreach ($tcpdfCandidates as $candidate) {
    if (file_exists($candidate)) { $tcpdfPath = $candidate; break; }
}
if (!$tcpdfPath) { die("TCPDF not found."); }

require_once $tcpdfPath;

/* ─────────────────── CONSTANTS ─────────────────── */
define('MARGIN_LEFT',   6);
define('MARGIN_RIGHT',  6);
define('MARGIN_TOP',   22);   // room for the brand header on every page
define('MARGIN_BOTTOM', 15);
define('MAX_FONT_SIZE', 10);
define('MIN_FONT_SIZE',  3);
define('UPSIZE_MAX',    16);

/* ───────────────── INPUT ───────────────── */
$rows             = json_decode($_POST['rows']        ?? '[]', true) ?: [];
$headers          = json_decode($_POST['headers']     ?? '[]', true) ?: [];
$isHeadFlags      = json_decode($_POST['is_head']     ?? '[]', true) ?: [];
$title            = $_POST['title']            ?? 'ALL RESIDENTS';
$paperSize        = strtoupper($_POST['paper_size']   ?? 'A4');
$orientation      = strtoupper($_POST['orientation']  ?? 'L');
$force            = !empty($_POST['force']);
$fontSizeOverride = isset($_POST['font_size_override']) ? (float)$_POST['font_size_override'] : 0;
$highlightHeads   = ($_POST['highlight_heads'] ?? '0') === '1';
$groupHousehold   = ($_POST['group_household'] ?? '0') === '1';
$totalHouseholds  = isset($_POST['total_households']) ? max(0, (int)$_POST['total_households']) : null; // counted by report.php

/* ───────────────── PAPER DIMENSIONS ───────────────── */
$paperDimensions = [
    'A4'     => [210,   297  ],
    'LETTER' => [215.9, 279.4],
    'LEGAL'  => [215.9, 355.6],
    'A3'     => [297,   420  ],
];
$dims            = $paperDimensions[$paperSize] ?? [210, 297];
$portraitUsable  = $dims[0] - MARGIN_LEFT - MARGIN_RIGHT;
$landscapeUsable = $dims[1] - MARGIN_LEFT - MARGIN_RIGHT;

/* ───────────────── AUTO ORIENTATION ───────────────── */
$minColWidth   = 8;
$numColsRaw    = count($headers) + ($groupHousehold ? 1 : 0); // +1 for HH NO. column only when grouping
$minTotalWidth = $numColsRaw * $minColWidth;

if ($orientation === 'P' && $minTotalWidth > $portraitUsable) {
    $orientation = 'L';
}

$availableWidth = ($orientation === 'P') ? $portraitUsable : $landscapeUsable;

/* ───────────────── ADDRESS COLUMNS ───────────────── */
$addressColumnNames = ['barangay', 'municipality', 'province'];
$addressIndexes     = [];

foreach ($headers as $index => $h) {
    if (in_array(strtolower(trim($h)), $addressColumnNames, true)) {
        $addressIndexes[] = $index;
    }
}

$addressParts = [];
foreach ($addressIndexes as $idx) {
    $val = trim((string)($rows[0][$idx] ?? ''));
    if ($val !== '') $addressParts[] = $val;
}
$addressLine = implode(', ', $addressParts);

// Fallback: scan all headers for address-like columns not yet captured
if ($addressLine === '') {
    foreach ($headers as $hIdx => $h) {
        $hl = strtolower(trim($h));
        if (in_array($hl, $addressColumnNames, true)) {
            $val = trim((string)($rows[0][$hIdx] ?? ''));
            if ($val !== '') $addressParts[] = $val;
        }
    }
    $addressLine = implode(', ', $addressParts);
}

// Strip address columns from headers/rows
$filteredHeaders = [];
foreach ($headers as $oldIdx => $h) {
    if (!in_array($oldIdx, $addressIndexes, true)) $filteredHeaders[] = $h;
}
$filteredRows = [];
foreach ($rows as $row) {
    $newRow = [];
    foreach ($row as $oldIdx => $cell) {
        if (!in_array($oldIdx, $addressIndexes, true)) $newRow[] = $cell;
    }
    $filteredRows[] = $newRow;
}
$headers = $filteredHeaders;
$rows    = $filteredRows;

// Rename SPG → Voting Status
foreach ($headers as $index => $header) {
    if (strtolower(trim($header)) === 'spg') {
        $headers[$index] = 'Voting Status';
        break;
    }
}

/* ───────────────── DETECT HOUSEHOLD HEADS (before adding HH NO. column) ───────────────── */
$preRelIdx  = null;
$preNameIdx = null;
foreach ($headers as $index => $h) {
    $hl = strtolower(trim($h));
    if ($preRelIdx === null  && $hl === 'relationship')        $preRelIdx  = $index;
    if ($preNameIdx === null && strpos($hl, 'name') !== false) $preNameIdx = $index;
}

$headFlags = [];
foreach ($rows as $ri => $row) {
    if (!empty($isHeadFlags)) {
        $headFlags[$ri] = !empty($isHeadFlags[$ri]);
    } elseif ($preRelIdx !== null) {
        $relVal = strtolower(trim((string)($row[$preRelIdx] ?? '')));
        $headFlags[$ri] = in_array($relVal, ['household head', 'head'], true);
    } elseif ($preNameIdx !== null) {
        // Members are shown as "Head / Member", so no " / " means it's the head
        $headFlags[$ri] = strpos(trim((string)($row[$preNameIdx] ?? '')), ' / ') === false;
    } else {
        $headFlags[$ri] = false;
    }
}

/* ───────────────── ADD "HH NO." COLUMN (only when Group by Household is on) ───────────────── */
if ($groupHousehold) {
    $hhCounter = 0;
    foreach ($rows as $ri => $row) {
        $hhVal = '';
        if (!empty($headFlags[$ri])) { $hhCounter++; $hhVal = (string)$hhCounter; }
        array_unshift($rows[$ri], $hhVal);
    }
    array_unshift($headers, 'HH NO.');
}

/* ───────────────── CONFIG ───────────────── */
$total   = count($rows);
date_default_timezone_set('Asia/Manila');
$genDate = date('F d, Y h:i A');
$numCols = count($headers);

if (empty($rows) || empty($headers)) { die('No data received.'); }

/* ───────────────── PDF CLASS ─────────────────
   Same look as the Household pages: red bar, logo + title, thin grey lines,
   light-blue table header, yellow household heads. */
class MYPDF extends TCPDF
{
    public static $reportTitle = '';
    public static $genDate     = '';

    public function Header()
    {
        $pageW = $this->getPageWidth();
        $lm    = MARGIN_LEFT;
        $rm    = MARGIN_RIGHT;

        // Logo (left)
        $logo = null;
        foreach ([__DIR__ . '/../../assets/logo/mcl-cares-lg.png', __DIR__ . '/../../assets/logo.png'] as $p) {
            if (file_exists($p)) { $logo = $p; break; }
        }
        $textX = $lm;
        if ($logo) {
            $this->Image($logo, $lm, 5.2, 0, 11, '', '', '', true, 300);
            $textX = $lm + 16;
        }

        // System name (vertically centred on the logo)
        $this->SetTextColor(30, 30, 30);
        $this->SetFont('helvetica', 'B', 12);
        $this->SetXY($textX, 7.7);
        $this->Cell(120, 6, 'EASTERN SAMAR HOUSEHOLD', 0, 0, 'L');

        // Report title (right)
        $this->SetFont('helvetica', 'B', 9);
        $this->SetTextColor(38, 49, 253);
        $this->SetXY($pageW - $rm - 120, 5.6);
        $this->Cell(120, 6, strtoupper(self::$reportTitle), 0, 0, 'R');
        $this->SetFont('helvetica', '', 7.5);
        $this->SetTextColor(107, 106, 102);
        $this->SetXY($pageW - $rm - 120, 11.4);
        $this->Cell(120, 4, 'Generated ' . self::$genDate, 0, 0, 'R');

        // Line under the header, edge to edge
        $this->SetDrawColor(220, 220, 222);
        $this->SetLineWidth(0.2);
        $this->Line(0, 17.5, $pageW, 17.5);

        $this->SetTextColor(0, 0, 0);
    }

    public function Footer()
    {
        $pageW = $this->getPageWidth();
        $lineY = $this->getPageHeight() - 12;

        // Line above the page number, edge to edge
        $this->SetDrawColor(220, 220, 222);
        $this->SetLineWidth(0.2);
        $this->Line(0, $lineY, $pageW, $lineY);

        // Page number, centered on the paper. Placed by its real width, because TCPDF
        // centers the longer page-number placeholders and the text ends up too far left.
        $this->SetFont('helvetica', '', 7);
        $this->SetTextColor(107, 106, 102);
        $textW = $this->GetStringWidth('Page ' . $this->getPage() . ' of ' . $this->getPage());
        $this->SetXY(($pageW - $textW) / 2, $lineY + 1);
        $this->setCellPaddings(0, 0, 0, 0);
        $this->Cell(0, 5, 'Page ' . $this->getAliasNumPage() . ' of ' . $this->getAliasNbPages(), 0, 0, 'L');
    }
}

MYPDF::$reportTitle = $title;
MYPDF::$genDate     = $genDate;

/* ───────────────── NO-WRAP COLUMNS ───────────────── */
$noWrapKeywords = [
    'age', 'sex', 'birthday', 'birth', 'civil',
    'cellphone', 'phone', 'spg', 'purok', 'voting', 'hh no',
];
$noWrapCols = [];
foreach ($headers as $index => $h) {
    $hl = strtolower(trim($h));
    foreach ($noWrapKeywords as $kw) {
        if (strpos($hl, $kw) !== false) { $noWrapCols[$index] = true; break; }
    }
}

/* ───────────────── COLUMN WIDTHS — DATA-DRIVEN ───────────────── */
$measurePdf = new MYPDF($orientation, PDF_UNIT, $paperSize, true, 'UTF-8', false);

$colNeeds = [];

foreach ($headers as $index => $h) {
    $measurePdf->SetFont('helvetica', 'B', MAX_FONT_SIZE);
    $headerW = $measurePdf->GetStringWidth(strtoupper($h)) + 2.0;

    $measurePdf->SetFont('helvetica', '', MAX_FONT_SIZE);
    $maxCellW = 0;

    foreach ($rows as $row) {
        $cellText = trim((string)($row[$index] ?? ''));

        $hl = strtolower(trim($h));
        if (strpos($hl, 'name') !== false && strpos($cellText, ' / ') !== false) {
            $cellText = trim(explode(' / ', $cellText)[1]);
        }

        if (!empty($noWrapCols[$index])) {
            $tw = $measurePdf->GetStringWidth($cellText) + 2.0;
            if ($tw > $maxCellW) $maxCellW = $tw;
        } else {
            foreach (explode(' ', $cellText) as $word) {
                if ($word === '') continue;
                $tw = $measurePdf->GetStringWidth($word) + 2.0;
                if ($tw > $maxCellW) $maxCellW = $tw;
            }
        }
    }

    $colNeeds[$index] = max($headerW, $maxCellW);
}

// Boost name columns
$nameBoostFactor = 1.6;
foreach ($headers as $index => $h) {
    if (strpos(strtolower(trim($h)), 'name') !== false) {
        $colNeeds[$index] *= $nameBoostFactor;
    }
}

// Hard minimum per column (8mm)
$minCol = 8.0;
foreach ($colNeeds as $i => $need) {
    if ($colNeeds[$i] < $minCol) $colNeeds[$i] = $minCol;
}

// Scale proportionally to fill $availableWidth
$totalNeed = array_sum($colNeeds);
$colWidths = [];
$allocated = 0;

foreach ($headers as $index => $h) {
    $w = ($colNeeds[$index] / $totalNeed) * $availableWidth;
    $colWidths[$index] = round($w, 2);
    $allocated += $colWidths[$index];
}

// Distribute rounding remainder to the last column
$remainder = round($availableWidth - $allocated, 2);
if ($numCols > 0) {
    $lastIdx = array_key_last($headers);
    $colWidths[$lastIdx] += $remainder;
}

/* ───────────────── NAME COLUMN INDEX ───────────────── */
$nameColIndex = null;
foreach ($headers as $index => $h) {
    if (strpos(strtolower(trim($h)), 'name') !== false) { $nameColIndex = $index; break; }
}
/* ───────────────── RELATIONSHIP COLUMN INDEX ───────────────── */
$relationColIndex = null;
foreach ($headers as $index => $h) {
    if (strtolower(trim($h)) === 'relationship') { $relationColIndex = $index; break; }
}

/* ───────────────── PROBE MODE ───────────────── */
if (!empty($_POST['probe'])) {
    $probeHeaders = json_decode($_POST['headers'] ?? '[]', true) ?: [];
    $probeRows    = json_decode($_POST['rows']    ?? '[]', true) ?: [];
    $probePaper   = strtoupper($_POST['paper_size']  ?? 'A4');
    $probeOrient  = strtoupper($_POST['orientation'] ?? 'L');

    $probeDims  = ['A4' => [210, 297], 'LETTER' => [215.9, 279.4], 'LEGAL' => [215.9, 355.6], 'A3' => [297, 420]];
    $d          = $probeDims[$probePaper] ?? [210, 297];
    $probeAvail = ($probeOrient === 'P') ? ($d[0] - 12) : ($d[1] - 12);
    $numProbeCols = max(1, count($probeHeaders));

    $probeNoWrapKw = ['age', 'sex', 'birthday', 'birth', 'civil', 'cellphone', 'phone', 'spg', 'purok', 'voting'];

    $probePdf = new MYPDF($probeOrient, PDF_UNIT, $probePaper, true, 'UTF-8', false);
    $probeNeeds = [];

    foreach ($probeHeaders as $pi => $ph) {
        $probePdf->SetFont('helvetica', 'B', MAX_FONT_SIZE);
        $hw = $probePdf->GetStringWidth(strtoupper($ph)) + 2.0;

        $phl = strtolower(trim($ph));
        $isNoWrap = false;
        foreach ($probeNoWrapKw as $kw) {
            if (strpos($phl, $kw) !== false) { $isNoWrap = true; break; }
        }

        $probePdf->SetFont('helvetica', '', MAX_FONT_SIZE);
        $maxCW = 0;
        foreach ($probeRows as $pr) {
            $ct = trim((string)($pr[$pi] ?? ''));
            if ($ct === '') continue;
            if (strpos($phl, 'name') !== false && strpos($ct, ' / ') !== false) {
                $ct = trim(explode(' / ', $ct)[1]);
            }
            if ($isNoWrap) {
                $tw = $probePdf->GetStringWidth($ct) + 2.0;
                if ($tw > $maxCW) $maxCW = $tw;
            } else {
                foreach (explode(' ', $ct) as $word) {
                    if ($word === '') continue;
                    $tw = $probePdf->GetStringWidth($word) + 2.0;
                    if ($tw > $maxCW) $maxCW = $tw;
                }
            }
        }

        $probeNeeds[$pi] = max($hw, $maxCW, 8.0);
    }

    $probeTotalNeed = array_sum($probeNeeds);
    $probeColWidths = [];
    foreach ($probeHeaders as $pi => $ph) {
        $probeColWidths[$pi] = ($probeNeeds[$pi] / $probeTotalNeed) * $probeAvail;
    }

    $fontSize     = MIN_FONT_SIZE;
    $probeNoWrapK = ['age', 'sex', 'birthday', 'birth', 'civil', 'cellphone', 'phone', 'spg', 'purok', 'voting'];

    $probeFontFits = function(float $fs) use (
        $probePdf, $probeHeaders, $probeColWidths, $probeRows, $probeNoWrapK
    ): bool {
        $pad = 1.0;
        $probePdf->SetFont('helvetica', 'B', $fs);
        foreach ($probeHeaders as $pi => $ph) {
            $usable = ($probeColWidths[$pi] ?? 8) - ($pad * 2);
            foreach (explode(' ', strtoupper($ph)) as $word) {
                if ($word !== '' && $probePdf->GetStringWidth($word) > $usable) return false;
            }
        }
        $probePdf->SetFont('helvetica', '', $fs);
        foreach ($probeHeaders as $pi => $ph) {
            $usable  = ($probeColWidths[$pi] ?? 8) - ($pad * 2);
            $phl     = strtolower(trim($ph));
            $noWrap  = false;
            foreach ($probeNoWrapK as $kw) { if (strpos($phl, $kw) !== false) { $noWrap = true; break; } }
            foreach ($probeRows as $pr) {
                $ct = trim((string)($pr[$pi] ?? ''));
                if ($ct === '') continue;
                if (strpos($phl, 'name') !== false && strpos($ct, ' / ') !== false) {
                    $ct = trim(explode(' / ', $ct)[1]);
                }
                if ($noWrap) {
                    if ($probePdf->GetStringWidth($ct) > $usable) return false;
                } else {
                    foreach (explode(' ', $ct) as $word) {
                        if ($word !== '' && $probePdf->GetStringWidth($word) > $usable) return false;
                    }
                }
            }
        }
        return true;
    };

    for ($fs = MAX_FONT_SIZE; $fs <= UPSIZE_MAX; $fs += 0.5) {
        if (!$probeFontFits($fs)) { $fontSize = max(MIN_FONT_SIZE, $fs - 0.5); break; }
        $fontSize = $fs;
    }
    if ($fontSize < MAX_FONT_SIZE) {
        for ($fs = MAX_FONT_SIZE - 0.5; $fs >= MIN_FONT_SIZE; $fs -= 0.5) {
            if ($probeFontFits($fs)) { $fontSize = $fs; break; }
        }
    }

    header('Content-Type: application/json');
    die(json_encode([
        'font_size' => $fontSize,
        'avail'     => round($probeAvail, 1),
        'num_cols'  => $numProbeCols,
        'paper'     => $probePaper . ' ' . ($probeOrient === 'L' ? 'Landscape' : 'Portrait'),
        'safe'      => $fontSize >= 10,
        'warning'   => $fontSize < 10 && $fontSize >= 7,
        'critical'  => $fontSize < 7,
    ]));
}

/* ───────────────── CREATE PDF INSTANCE ───────────────── */
$pdf = $measurePdf;
$pdf->SetDrawColor(0, 0, 0);         // black table lines
$pdf->SetLineWidth(0.2);
$pdf->SetTextColor(0, 0, 0);
$pdf->SetCreator('ES Household System');
$pdf->SetAuthor('Barangay Office');
$pdf->SetTitle($title);
$pdf->SetMargins(MARGIN_LEFT, MARGIN_TOP, MARGIN_RIGHT);
$pdf->SetAutoPageBreak(true, MARGIN_BOTTOM);

/* ───────────────── DYNAMIC FONT SIZE ───────────────── */
function fontFitsAllCols(TCPDF $pdf, array $headers, array $colWidths,
                          array $noWrapCols, array $rows, float $fs): bool
{
    $innerPad = 1.0;

    $pdf->SetFont('helvetica', 'B', $fs);
    foreach ($headers as $index => $h) {
        $usable = ($colWidths[$index] ?? 10) - ($innerPad * 2);
        foreach (explode(' ', strtoupper($h)) as $word) {
            if ($word === '') continue;
            if ($pdf->GetStringWidth($word) > $usable) return false;
        }
    }

    $pdf->SetFont('helvetica', '', $fs);
    foreach ($headers as $index => $h) {
        $usable = ($colWidths[$index] ?? 10) - ($innerPad * 2);
        foreach ($rows as $row) {
            $cellText = trim((string)($row[$index] ?? ''));
            if ($cellText === '') continue;

            if (!empty($noWrapCols[$index])) {
                if ($pdf->GetStringWidth($cellText) > $usable) return false;
            } else {
                foreach (explode(' ', $cellText) as $word) {
                    if ($word !== '' && $pdf->GetStringWidth($word) > $usable) return false;
                }
            }
        }
    }
    return true;
}

if ($fontSizeOverride >= MIN_FONT_SIZE && $fontSizeOverride <= UPSIZE_MAX) {
    $actualFontSize = $fontSizeOverride;
} else {
    $actualFontSize = MIN_FONT_SIZE;

    for ($fs = MAX_FONT_SIZE; $fs <= UPSIZE_MAX; $fs += 0.5) {
        if (!fontFitsAllCols($pdf, $headers, $colWidths, $noWrapCols, $rows, $fs)) {
            $actualFontSize = max(MIN_FONT_SIZE, $fs - 0.5);
            break;
        }
        $actualFontSize = $fs;
    }

    if ($actualFontSize < MAX_FONT_SIZE) {
        for ($fs = MAX_FONT_SIZE - 0.5; $fs >= MIN_FONT_SIZE; $fs -= 0.5) {
            if (fontFitsAllCols($pdf, $headers, $colWidths, $noWrapCols, $rows, $fs)) {
                $actualFontSize = $fs;
                break;
            }
        }
    }
}

/* ───────────────── PRE-FLIGHT CHECK ───────────────── */
if (!$force) {
    $overflowCols = [];

    foreach ($headers as $index => $h) {
        $colW      = $colWidths[$index] ?? 10;
        $innerPad  = 1.0;
        $usable    = $colW - ($innerPad * 2);
        $worstText = '';
        $worstW    = 0.0;

        $pdf->SetFont('helvetica', 'B', $actualFontSize);
        foreach (explode(' ', strtoupper($h)) as $word) {
            $tw = $pdf->GetStringWidth($word);
            if ($tw > $usable && $tw > $worstW) { $worstText = $word; $worstW = $tw; }
        }

        $pdf->SetFont('helvetica', '', $actualFontSize);
        foreach ($rows as $row) {
            $cellText = trim((string)($row[$index] ?? ''));
            if ($cellText === '') continue;

            if (!empty($noWrapCols[$index])) {
                $tw = $pdf->GetStringWidth($cellText);
                if ($tw > $usable && $tw > $worstW) { $worstText = $cellText; $worstW = $tw; }
            } else {
                foreach (explode(' ', $cellText) as $word) {
                    if ($word === '') continue;
                    $tw = $pdf->GetStringWidth($word);
                    if ($tw > $usable && $tw > $worstW) { $worstText = $word; $worstW = $tw; }
                }
            }
        }

        if ($worstW > $usable) {
            $overflowCols[$index] = [
                'header' => $h,
                'worst'  => $worstText,
                'needed' => round($worstW + ($innerPad * 2), 1),
                'has'    => round($colW, 1),
            ];
        }
    }

    if (!empty($overflowCols)) {
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode([
            'error'     => true,
            'warn_only' => true,
            'font_used' => $actualFontSize,
            'message'   => 'OVERFLOW',
            'cols'      => array_values(array_map(fn($i) => [
                'header' => $overflowCols[$i]['header'],
                'worst'  => $overflowCols[$i]['worst'],
                'needed' => $overflowCols[$i]['needed'],
                'has'    => $overflowCols[$i]['has'],
            ], array_keys($overflowCols))),
            'paper'     => strtoupper($paperSize) . ' ' . ($orientation === 'L' ? 'Landscape' : 'Portrait'),
            'available' => round($availableWidth, 1),
            'totalCols' => $numCols,
        ]));
    }
}

/* ───────────────── FONT + CELL HEIGHT ───────────────── */
$baseFontSize   = $actualFontSize;
$headerFontSize = $actualFontSize;
$cellHeight     = max(5, round($actualFontSize * 0.75));

/* ───────────────── HELPER: draw one cell vertically centered ─────────────────
   $fill = [r,g,b] paints the cell background first; the border goes on top. */
function drawVCenteredCell(TCPDF $pdf, float $x, float $y, float $w, float $rowH,
                            string $text, string $align, float $fontSize, bool $bold = false,
                            ?array $fill = null, ?array $color = null): void
{
    if ($fill) {
        $pdf->SetFillColor($fill[0], $fill[1], $fill[2]);
        $pdf->Rect($x, $y, $w, $rowH, 'F');
    }
    $style = $bold ? 'B' : '';
    $pdf->SetFont('helvetica', $style, $fontSize);
    if ($color) $pdf->SetTextColor($color[0], $color[1], $color[2]);
    $textH   = $pdf->getStringHeight($w, $text);
    $offsetY = ($rowH - $textH) / 2;
    if ($offsetY < 0) $offsetY = 0;
    $pdf->SetXY($x, $y + $offsetY);
    $pdf->MultiCell($w, $textH, $text, 0, $align, false);
    if ($color) $pdf->SetTextColor(30, 30, 30);
    $pdf->Rect($x, $y, $w, $rowH, 'D');
}

/* Table header: light blue (like the Household Members table), repeats on every page */
const HDR_FILL = [207, 226, 255];
const HDR_TEXT = [12, 26, 85];
function drawTableHeader(TCPDF $pdf, array $headers, array $colWidths, float $fs, float $minH): void
{
    $pdf->SetFont('helvetica', 'B', $fs);
    $h = $minH;
    foreach ($headers as $i => $t) {
        $hh = $pdf->getStringHeight($colWidths[$i], strtoupper($t)) + 1;
        if ($hh > $h) $h = $hh;
    }
    $y = $pdf->GetY();
    $x = $pdf->GetX();
    foreach ($headers as $i => $t) {
        drawVCenteredCell($pdf, $x, $y, $colWidths[$i], $h, strtoupper($t), 'C', $fs, true, HDR_FILL, HDR_TEXT);
        $x += $colWidths[$i];
    }
    $pdf->SetY($y + $h);
}

/* ───────────────── ADD FIRST PAGE ───────────────── */
$pdf->AddPage();

/* ───────────────── REPORT INFO BLOCK ───────────────── */
$pdf->SetTextColor(0, 0, 0);
$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(44, 6, 'REPORT TITLE:', 0, 0);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(120, 6, strtoupper($title), 0, 1);

$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(44, 6, 'DATE GENERATED:', 0, 0);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(120, 6, $genDate, 0, 1);

$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(44, 6, 'TOTAL RECORDS:', 0, 0);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(120, 6, number_format($total), 0, 1);

if ($totalHouseholds !== null) {
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(44, 6, 'TOTAL HOUSEHOLDS:', 0, 0);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(120, 6, number_format($totalHouseholds), 0, 1);
}

$pdf->Ln(0);

/* ───────────────── ADDRESS BLOCK ───────────────── */
if ($addressLine !== '') {
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(44, 6, 'ADDRESS:', 0, 0);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell($availableWidth - 44, 6, strtoupper($addressLine), 0, 1);
    $pdf->Ln(0);
}

$pdf->Ln(3);

/* ───────────────── TABLE HEADER ───────────────── */
drawTableHeader($pdf, $headers, $colWidths, $headerFontSize, $cellHeight + 1);
$drawHeader = function () use ($pdf, $headers, $colWidths, $headerFontSize, $baseFontSize, $cellHeight) {
    drawTableHeader($pdf, $headers, $colWidths, $headerFontSize, $cellHeight + 1);
    $pdf->SetFont('helvetica', '', $baseFontSize);
};

/* ───────────────── TABLE BODY ───────────────── */
$pdf->SetFont('helvetica', '', $baseFontSize);
$pageBreakAt = $pdf->getPageHeight() - MARGIN_BOTTOM;

foreach ($rows as $rowIndex => $row) {

    // ── Calculate row height ──────────────────────────────────────────
    $rowH    = $cellHeight;
    $cellIdx = 0;

    foreach ($row as $cell) {
        $w        = $colWidths[$cellIdx] ?? 10;
        $cellText = trim((string)$cell);
        $hl       = strtolower(trim($headers[$cellIdx] ?? ''));

        if (strpos($hl, 'name') !== false && strpos($cellText, ' / ') !== false) {
            $cellText = trim(explode(' / ', $cellText)[1]);
        }

        // Voting Status: measure as single char
        if ($hl === 'voting status') {
            $cellText = $cellText ? '*' : '';
        }

        $pdf->SetFont('helvetica', '', $baseFontSize);
        $cellH = !empty($noWrapCols[$cellIdx])
            ? $pdf->getCellHeight($pdf->getFontSize())
            : $pdf->getStringHeight($w, $cellText);

        if ($cellH > $rowH) $rowH = $cellH;
        $cellIdx++;
    }

    // ── Page break check ─────────────────────────────────────────────
    if ($pdf->GetY() + $rowH > $pageBreakAt) {
        $pdf->AddPage();
        $drawHeader();
    }

    $startY  = $pdf->GetY();
    $curX    = $pdf->GetX();
    $cellIdx = 0;

    // ── Family head flag (computed once, before HH NO. column was added) ──
    $isFamilyHead = !empty($headFlags[$rowIndex]);

    // ── Row background: yellow for household heads, light grey every other row ──
    $rowFill = null;
    if ($highlightHeads && $isFamilyHead) {
        $rowFill = [255, 243, 205];                 // same yellow as the head row in Household Members
    } elseif ($rowIndex % 2 === 1) {
        $rowFill = [248, 249, 250];
    }

    foreach ($row as $cell) {
        $w           = $colWidths[$cellIdx] ?? 10;
        $cellText    = trim((string)$cell);
        $headerLabel = strtolower(trim($headers[$cellIdx] ?? ''));
        $isNameCol   = strpos($headerLabel, 'name') !== false;

        // Strip family head prefix in name column for display
        if ($isNameCol && strpos($cellText, ' / ') !== false) {
            $cellText = trim(explode(' / ', $cellText)[1]);
        }

        // Voting Status (SPG): display * if truthy
        if ($headerLabel === 'voting status') {
            $cellText = $cellText ? '*' : '';
        }

        $halign = $isNameCol ? 'L' : 'C';

        drawVCenteredCell($pdf, $curX, $startY, $w, $rowH,
                        $cellText, $halign, $baseFontSize, $isNameCol && $highlightHeads && $isFamilyHead, $rowFill);

        $curX += $w;
        $cellIdx++;
    }

    $pdf->SetFillColor(255, 255, 255);
    $pdf->SetY($startY + $rowH);
}

/* ───────────────── OUTPUT ───────────────── */
$pdf->Output('government_report_' . date('Ymd_His') . '.pdf', 'I');