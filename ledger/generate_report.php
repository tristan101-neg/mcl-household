<?php
/**
 * LEDGER — PROJECT SUMMARY PDF REPORT
 * Same engine as the barangay-report generator:
 *   - Dynamic font size (scales down from 10pt until everything fits)
 *   - Optional font size override via POST font_size_override
 *   - Pre-flight WARNING (not hard block) — client can still Print Anyway via force=1
 *   - All data cells vertically centered (manual offset + Rect border)
 * Adapted for financial data: currency formatting, right-aligned money
 * columns, and a shaded/bold Grand Totals row instead of family-head rows.
 */

// Path detection is independent of any other subsystem on the server —
// it just walks upward from wherever this file is placed until it finds
// a vendor/tecnickcom/tcpdf folder, so it works regardless of how deep
// the Ledger app itself is nested.
$tcpdfCandidates = [
    __DIR__ . '/vendor/tecnickcom/tcpdf/tcpdf.php',
    __DIR__ . '/../vendor/tecnickcom/tcpdf/tcpdf.php',
    __DIR__ . '/../../vendor/tecnickcom/tcpdf/tcpdf.php',
    __DIR__ . '/../../../vendor/tecnickcom/tcpdf/tcpdf.php',
    __DIR__ . '/../../../../vendor/tecnickcom/tcpdf/tcpdf.php',
    '/usr/share/php/tcpdf/tcpdf.php',
];

$tcpdfPath = null;
foreach ($tcpdfCandidates as $candidate) {
    if (file_exists($candidate)) { $tcpdfPath = $candidate; break; }
}
if (!$tcpdfPath) { die("TCPDF not found. Place the vendor/ folder from vendor.zip somewhere above this file, or edit \$tcpdfCandidates with the correct path."); }

require_once $tcpdfPath;

/* ─────────────────── CONSTANTS ─────────────────── */
define('MARGIN_LEFT',   6);
define('MARGIN_RIGHT',  6);
define('MARGIN_TOP',   10);
define('MARGIN_BOTTOM', 15);
define('MAX_FONT_SIZE', 10);
define('MIN_FONT_SIZE',  3);
define('UPSIZE_MAX',    16);

/* ───────────────── INPUT ───────────────── */
$rows             = json_decode($_POST['rows']        ?? '[]', true) ?: [];
$headers          = json_decode($_POST['headers']     ?? '[]', true) ?: [];
$isTotalFlags     = json_decode($_POST['is_total']    ?? '[]', true) ?: [];
$title            = $_POST['title']            ?? 'PROJECT SUMMARY REPORT';
$paperSize        = strtoupper($_POST['paper_size']   ?? 'A4');
$orientation      = strtoupper($_POST['orientation']  ?? 'L');
$force            = !empty($_POST['force']);
$fontSizeOverride = isset($_POST['font_size_override']) ? (float)$_POST['font_size_override'] : 0;
$highlightTotals  = ($_POST['highlight_totals'] ?? '1') === '1';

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
$numColsRaw    = count($headers);
$minTotalWidth = $numColsRaw * $minColWidth;

if ($orientation === 'P' && $minTotalWidth > $portraitUsable) {
    $orientation = 'L';
}

$availableWidth = ($orientation === 'P') ? $portraitUsable : $landscapeUsable;

/* ───────────────── CONFIG ───────────────── */
$total   = count($rows);
date_default_timezone_set('Asia/Manila');
$genDate = date('F d, Y h:i A');
$numCols = count($headers);

if (empty($rows) || empty($headers)) { die('No data received.'); }

/* ───────────────── MONEY / PERCENT COLUMNS ───────────────── */
// Any header containing these keywords is treated as a right-aligned
// numeric/currency column instead of left-aligned text.
$numericKeywords = ['amount', 'cost', 'profit', 'margin', 'disbursement', 'received', 'total'];
$numericCols = [];
foreach ($headers as $index => $h) {
    $hl = strtolower(trim($h));
    foreach ($numericKeywords as $kw) {
        if (strpos($hl, $kw) !== false) { $numericCols[$index] = true; break; }
    }
}
$percentCols = [];
foreach ($headers as $index => $h) {
    if (strpos(strtolower(trim($h)), 'margin') !== false) $percentCols[$index] = true;
}

/* ───────────────── PDF CLASS ───────────────── */
class MYPDF extends TCPDF
{
    public function Header()
    {
        // Same "search upward" approach as the vendor path — no dependency
        // on any other subsystem's folder depth.
        $logoCandidates = [
            __DIR__ . '/assets/logo.png',
            __DIR__ . '/../assets/logo.png',
            __DIR__ . '/../../assets/logo.png',
            __DIR__ . '/../../../assets/logo.png',
        ];
        foreach ($logoCandidates as $rightLogo) {
            if (file_exists($rightLogo)) {
                $pageW = $this->getPageWidth();
                $this->Image($rightLogo, $pageW - 13, 3, 6);
                break;
            }
        }
    }

    public function Footer()
    {
        $this->SetY(-12);
        $this->SetFont('freesans', 'I', 7);
        $this->SetTextColor(100, 100, 100);
        $this->Cell(
            0, 5,
            'Page ' . $this->getAliasNumPage() . ' of ' . $this->getAliasNbPages(),
            0, 0, 'C'
        );
    }
}

/* ───────────────── NO-WRAP COLUMNS ───────────────── */
// Numeric/currency cells never need word-wrapping.
$noWrapCols = $numericCols;

/* ───────────────── COLUMN WIDTHS — DATA-DRIVEN ───────────────── */
$measurePdf = new MYPDF($orientation, PDF_UNIT, $paperSize, true, 'UTF-8', false);

$colNeeds = [];

foreach ($headers as $index => $h) {
    $measurePdf->SetFont('freesans', 'B', MAX_FONT_SIZE);
    $headerW = $measurePdf->GetStringWidth(strtoupper($h)) + 2.0;

    $measurePdf->SetFont('freesans', '', MAX_FONT_SIZE);
    $maxCellW = 0;

    foreach ($rows as $row) {
        $cellText = trim((string)($row[$index] ?? ''));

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

// Boost the project/name column so it doesn't get squeezed by numeric columns
$nameBoostFactor = 1.6;
foreach ($headers as $index => $h) {
    $hl = strtolower(trim($h));
    if (strpos($hl, 'project') !== false || strpos($hl, 'name') !== false) {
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

/* ───────────────── VALUE FORMATTING ───────────────── */
function formatCellValue($cellText, bool $isNumeric, bool $isPercent): string
{
    if ($cellText === '' || $cellText === null) return '';
    if (!$isNumeric) return $cellText;

    // Already-formatted text like "—" passes through untouched.
    $numeric = preg_replace('/[^0-9.\-]/', '', $cellText);
    if ($numeric === '' || $numeric === '-' || !is_numeric($numeric)) {
        return $cellText;
    }

    if ($isPercent) {
        return number_format((float)$numeric, 1) . '%';
    }
    return "\u{20B1}" . number_format((float)$numeric, 2);
}

/* ───────────────── DYNAMIC FONT SIZE LOOP ───────────────── */
$pdf = new MYPDF($orientation, PDF_UNIT, $paperSize, true, 'UTF-8', false);
$pdf->SetMargins(MARGIN_LEFT, MARGIN_TOP, MARGIN_RIGHT);
$pdf->SetAutoPageBreak(false, MARGIN_BOTTOM);
$pdf->SetPrintHeader(true);
$pdf->SetPrintFooter(true);

$actualFontSize = MAX_FONT_SIZE;
if ($fontSizeOverride > 0) {
    $actualFontSize = max(MIN_FONT_SIZE, min(UPSIZE_MAX, $fontSizeOverride));
} elseif (!$force) {
    // Pre-flight overflow check at MAX_FONT_SIZE: does any single word/value
    // not fit in its column? If so, warn the client instead of silently
    // truncating — the client can retry with force=1 or a smaller font.
    $overflowCols = [];
    $innerPad = 1.0;

    foreach ($headers as $index => $h) {
        $colW  = $colWidths[$index];
        $usable = $colW - ($innerPad * 2);

        $pdf->SetFont('freesans', 'B', $actualFontSize);
        $worstText = '';
        $worstW = 0;
        $tw = $pdf->GetStringWidth(strtoupper($h));
        if ($tw > $usable && $tw > $worstW) { $worstText = $h; $worstW = $tw; }

        $pdf->SetFont('freesans', '', $actualFontSize);
        foreach ($rows as $row) {
            $rawText  = trim((string)($row[$index] ?? ''));
            $cellText = formatCellValue($rawText, !empty($numericCols[$index]), !empty($percentCols[$index]));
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

/* ───────────────── HELPER: draw one cell vertically centered ───────────────── */
function drawVCenteredCell(TCPDF $pdf, float $x, float $y, float $w, float $rowH,
                            string $text, string $align, float $fontSize, bool $bold = false): void
{
    $style = $bold ? 'B' : '';
    $pdf->SetFont('freesans', $style, $fontSize);
    $textH   = $pdf->getStringHeight($w, $text);
    $offsetY = ($rowH - $textH) / 2;
    if ($offsetY < 0) $offsetY = 0;
    $pdf->SetXY($x, $y + $offsetY);
    $pdf->MultiCell($w, $textH, $text, 0, $align, false);
    // Draw border over full cell height
    $pdf->Rect($x, $y, $w, $rowH);
}

/* ───────────────── ADD FIRST PAGE ───────────────── */
$pdf->AddPage();

/* ───────────────── REPORT INFO BLOCK ───────────────── */
$pdf->SetFont('freesans', 'B', 10);
$pdf->Cell(40, 6, 'REPORT TITLE:', 0, 0);
$pdf->SetFont('freesans', '', 10);
$pdf->Cell(120, 6, strtoupper($title), 0, 1);

$pdf->SetFont('freesans', 'B', 10);
$pdf->Cell(40, 6, 'DATE GENERATED:', 0, 0);
$pdf->SetFont('freesans', '', 10);
$pdf->Cell(120, 6, $genDate, 0, 1);

$pdf->SetFont('freesans', 'B', 10);
$pdf->Cell(40, 6, 'TOTAL PROJECTS:', 0, 0);
$pdf->SetFont('freesans', '', 10);
$totalDataRows = count(array_filter(array_keys($rows), fn($i) => empty($isTotalFlags[$i])));
$pdf->Cell(120, 6, number_format($totalDataRows), 0, 1);

$pdf->Ln(3);

/* ───────────────── TABLE HEADER ───────────────── */
$pdf->SetFillColor(255, 255, 255);
$pdf->SetTextColor(0, 0, 0);
$pdf->SetFont('freesans', 'B', $headerFontSize);

// Pre-calculate header row height (tallest wrapped header)
$maxHeaderH = $cellHeight + 1;
foreach ($headers as $index => $h) {
    $pdf->SetFont('freesans', 'B', $headerFontSize);
    $hh = $pdf->getStringHeight($colWidths[$index], strtoupper($h));
    if ($hh > $maxHeaderH) $maxHeaderH = $hh;
}

$hStartY = $pdf->GetY();
$hCurX   = $pdf->GetX();
foreach ($headers as $index => $h) {
    drawVCenteredCell($pdf, $hCurX, $hStartY, $colWidths[$index], $maxHeaderH,
                      strtoupper($h), 'C', $headerFontSize, true);
    $hCurX += $colWidths[$index];
}
$pdf->SetY($hStartY + $maxHeaderH);

/* ───────────────── DRAW HEADER (repeats on new pages) ───────────────── */
$drawHeader = function () use (
    $pdf, $headers, $colWidths, $headerFontSize, $baseFontSize, $cellHeight
) {
    $pdf->SetFont('freesans', 'B', $headerFontSize);
    $maxHdrH = $cellHeight + 1;
    foreach ($headers as $index => $h) {
        $hh = $pdf->getStringHeight($colWidths[$index], strtoupper($h));
        if ($hh > $maxHdrH) $maxHdrH = $hh;
    }
    $dhStartY = $pdf->GetY();
    $dhCurX   = $pdf->GetX();
    foreach ($headers as $index => $h) {
        drawVCenteredCell($pdf, $dhCurX, $dhStartY, $colWidths[$index], $maxHdrH,
                          strtoupper($h), 'C', $headerFontSize, true);
        $dhCurX += $colWidths[$index];
    }
    $pdf->SetY($dhStartY + $maxHdrH);
    $pdf->SetFont('freesans', '', $baseFontSize);
};

/* ───────────────── TABLE BODY ───────────────── */
$pdf->SetFont('freesans', '', $baseFontSize);
$pageBreakAt = $pdf->getPageHeight() - MARGIN_BOTTOM;

foreach ($rows as $rowIndex => $row) {

    $isTotalRow = !empty($isTotalFlags[$rowIndex]);

    // ── Calculate row height ──────────────────────────────────────────
    $rowH    = $cellHeight;
    $cellIdx = 0;

    foreach ($row as $cell) {
        $w        = $colWidths[$cellIdx] ?? 10;
        $rawText  = trim((string)$cell);
        $cellText = formatCellValue($rawText, !empty($numericCols[$cellIdx]), !empty($percentCols[$cellIdx]));

        $pdf->SetFont('freesans', $isTotalRow ? 'B' : '', $baseFontSize);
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

    // ── Shade the Grand Totals row ─────────────────────────────────
    if ($highlightTotals && $isTotalRow) {
        $pdf->SetFillColor(230, 236, 245); // light steel-blue
        $pdf->Rect($curX, $startY, $availableWidth, $rowH, 'F');
    }

    foreach ($row as $cell) {
        $w           = $colWidths[$cellIdx] ?? 10;
        $rawText     = trim((string)$cell);
        $headerLabel = strtolower(trim($headers[$cellIdx] ?? ''));
        $isNumeric   = !empty($numericCols[$cellIdx]);
        $isPercent   = !empty($percentCols[$cellIdx]);
        $cellText    = formatCellValue($rawText, $isNumeric, $isPercent);

        $halign = $isNumeric ? 'R' : 'L';

        drawVCenteredCell($pdf, $curX, $startY, $w, $rowH,
                        $cellText, $halign, $baseFontSize, $isTotalRow);

        $curX += $w;
        $cellIdx++;
    }

    // Reset fill color back to white after a shaded row
    $pdf->SetFillColor(255, 255, 255);
    $pdf->SetY($startY + $rowH);
}

/* ───────────────── OUTPUT ───────────────── */
$pdf->Output('Project-Summary-Report_' . date('Ymd_His') . '.pdf', 'I');