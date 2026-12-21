<?php
defined('MCL_APP') || exit;   // part of mcl_scanner/index.php — not opened on its own
/* Result sheet, dialogs, Edit info page, face camera and photo viewer */
?>
<!-- Result -->
<section class="sc-sheet" id="scSheet" aria-live="polite">
    <div class="sc-sheet-h">
        <div class="t" id="scSheetTitle"><i class="bi bi-check-circle-fill ok"></i> Record found</div>
        <div class="sc-nav" id="scNav" hidden>
            <button type="button" id="scPrev" aria-label="Previous member"><i class="bi bi-chevron-left"></i></button>
            <button type="button" id="scNextMem" aria-label="Next member"><i class="bi bi-chevron-right"></i></button>
        </div>
        <button type="button" class="sc-x" id="scSheetX" aria-label="Close">&times;</button>
    </div>
    <div class="sc-switch" id="scSwitchBar" hidden></div>
    <div class="sc-sheet-b" id="scSheetBody"></div>
    <div class="sc-sheet-f">
        <button type="button" class="sc-btn ghost mini" id="scEditBtn" hidden><i class="bi bi-pencil-square"></i> Edit</button>
        <button type="button" class="sc-btn ghost mini" id="scQrBtn" hidden><i class="bi bi-qr-code"></i> QR</button>
        <button type="button" class="sc-btn" id="scNext"><i class="bi bi-qr-code-scan"></i> Scan next</button>
    </div>
</section>

<!-- Sign out -->
<div class="sc-rm" id="scOutDlg" role="dialog" aria-modal="true" aria-labelledby="scOutT">
    <div class="box">
        <div class="sc-sheet-h">
            <div class="t" id="scOutT"><i class="bi bi-box-arrow-right"></i> Sign out</div>
            <button type="button" class="sc-x" data-close-out aria-label="Close">&times;</button>
        </div>
        <div class="b" style="white-space:normal;">Sign out of MCL Cares on this phone?</div>
        <div class="sc-sheet-f">
            <button type="button" class="sc-btn ghost" data-close-out>Cancel</button>
            <a class="sc-btn" href="/logout.php" style="text-decoration:none;"><i class="bi bi-box-arrow-right"></i> Sign out</a>
        </div>
    </div>
</div>

<!-- Filter (same design as the Household app) -->
<section class="sc-sheet db-fsheet" id="dbFilter" aria-labelledby="dbFilterT">
    <div class="sc-sheet-h">
        <div class="t" id="dbFilterT"><i class="bi bi-sliders" style="color:var(--blue);"></i> Filter</div>
        <button type="button" class="sc-x" data-close-filter aria-label="Close">&times;</button>
    </div>
    <div class="sc-sheet-b db-fb">
        <div class="fg"><label for="fTown">Town / municipality</label><select id="fTown"></select></div>
        <div class="fg"><label for="fBrgy">Barangay</label><select id="fBrgy"></select></div>
    </div>
    <div class="sc-sheet-f">
        <button type="button" class="sc-btn ghost" id="fReset">Reset</button>
        <button type="button" class="sc-btn" id="fApply">Show results</button>
    </div>
</section>

<!-- Type the code -->
<div class="sc-rm" id="scRemarks" role="dialog" aria-modal="true" aria-labelledby="scRemarksT">
    <div class="box">
        <div class="sc-sheet-h">
            <div class="t" id="scRemarksT"><i class="bi bi-chat-left-text"></i> Remarks</div>
            <button type="button" class="sc-x" data-close-remarks aria-label="Close">&times;</button>
        </div>
        <div class="b" id="scRemarksBody"></div>
        <div class="sc-sheet-f"><button type="button" class="sc-btn" data-close-remarks>Close</button></div>
    </div>
</div>

<div class="sc-manual" id="scManual">
    <div class="sc-sheet-h">
        <div class="t" id="scManualT"><i class="bi bi-search"></i> Search</div>
    </div>
    <form class="b" id="scManualForm" autocomplete="off">
        <label for="scManualInput">MCL ID / code or name</label>
        <input type="text" id="scManualInput" inputmode="text" placeholder="e.g. 0123-4567-8901 or Dela Cruz Juan">
    </form>
    <div class="sc-found" id="scFound"></div>
    <div class="sc-sheet-f">
        <button type="submit" class="sc-btn" form="scManualForm"><i class="bi bi-search"></i> Find</button>
    </div>
</div>

<!-- Edit info: find a person, then edit every field -->
<div class="ed-page" id="edPage">
    <div class="sc-sheet-h"><div class="t" id="edPageT"><i class="bi bi-pencil-square"></i> Edit info</div></div>
    <div class="ed-step" id="edFind">
        <form class="b" id="edFindForm" autocomplete="off">
            <label for="edQ">MCL ID / code or name</label>
            <input type="text" id="edQ" inputmode="text" placeholder="e.g. 0123-4567-8901 or Dela Cruz Juan">
        </form>
        <div class="sc-found" id="edList"></div>
        <div class="sc-sheet-f"><button type="submit" class="sc-btn" form="edFindForm"><i class="bi bi-search"></i> Find</button></div>
    </div>
    <div class="ed-step" id="edForm" hidden>
        <div class="ed-top"><button type="button" class="sc-back" id="edBack"><i class="bi bi-arrow-left"></i> Back to list</button></div>
        <div class="ed-body" id="edBody"></div>
        <div class="sc-sheet-f"><button type="button" class="sc-btn" id="edUpdate"><i class="bi bi-check-lg"></i> Update</button></div>
    </div>
</div>

<!-- Confirm before updating -->
<div class="sc-rm" id="edConfirm" role="dialog" aria-modal="true" aria-labelledby="edConfirmT">
    <div class="box">
        <div class="sc-sheet-h">
            <div class="t" id="edConfirmT"><i class="bi bi-question-circle" style="color:var(--blue);"></i> Update this record?</div>
            <button type="button" class="sc-x" data-close-edconfirm aria-label="Close">&times;</button>
        </div>
        <div class="b" style="white-space:normal;">
            <div id="edConfirmBody"></div>
            <form class="ed-pw" id="edPwForm" autocomplete="off" onsubmit="return false;">
                <label for="edPw"><i class="bi bi-shield-lock"></i> Admin password</label>
                <input type="password" id="edPw" autocomplete="new-password" placeholder="Type the admin password">
                <small><?= ($_SESSION['role'] ?? '') === 'admin' ? 'Type your own password to confirm.' : 'Ask an admin to type their password.' ?></small>
                <div class="ed-pw-err" id="edPwErr" hidden></div>
            </form>
        </div>
        <div class="sc-sheet-f">
            <button type="button" class="sc-btn ghost" data-close-edconfirm>Cancel</button>
            <button type="button" class="sc-btn" id="edConfirmYes"><i class="bi bi-check-lg"></i> Yes, update</button>
        </div>
    </div>
</div>

<!-- Edit birthday / remarks -->
<div class="sc-rm" id="scEdit" role="dialog" aria-modal="true" aria-labelledby="scEditT">
    <div class="box">
        <div class="sc-sheet-h">
            <div class="t" id="scEditT"><i class="bi bi-pencil-square" style="color:var(--blue);"></i> Edit record</div>
            <button type="button" class="sc-x" data-close-edit aria-label="Close">&times;</button>
        </div>
        <form class="b ed-b" id="scEditForm" autocomplete="off" novalidate>
            <div class="ed-who" id="scEditWho"></div>
            <div class="ed-err" id="scEditErr" hidden></div>
            <div class="ed-phg" id="edPhG">
                <div class="ed-lb">Photo <span class="ed-new" id="edPhNew" hidden>new</span>
                    <button type="button" class="ed-undo" id="edPhX" hidden><i class="bi bi-arrow-counterclockwise"></i> Keep old photo</button></div>
                <small class="ed-help">Face camera adds a white background · or choose a JPG, PNG or WEBP (max 10 MB)</small>
                <div class="ed-ph">
                    <span class="ph" id="edPh"></span>
                    <div class="ed-pb">
                        <button type="button" class="sc-btn" id="edFace"><i class="bi bi-person-bounding-box"></i> Face camera</button>
                        <label class="sc-btn ghost" for="edFile"><i class="bi bi-image"></i> <span id="edPhL">Choose photo</span></label>
                    </div>
                </div>
                <input type="file" id="edFile" accept="image/*" hidden>
            </div>
            <div class="fg" id="edBdG">
                <label for="edBd">Birthday</label>
                <input type="date" id="edBd">
                <small class="ed-age" id="edAge"></small>
            </div>
            <div class="fg" id="edRmG">
                <label for="edRm">Remarks</label>
                <textarea id="edRm" rows="5" maxlength="2000" placeholder="Optional remarks…"></textarea>
                <small class="ed-cnt" id="edCnt"></small>
            </div>
            <div class="ed-pw" style="margin:4px 0 12px;">
                <label for="edPw2"><i class="bi bi-shield-lock"></i> Admin password</label>
                <input type="password" id="edPw2" autocomplete="new-password" placeholder="Type the admin password">
                <small><?= ($_SESSION['role'] ?? '') === 'admin' ? 'Type your own password to save.' : 'Ask an admin to type their password to save.' ?></small>
            </div>
        </form>
        <div class="sc-sheet-f">
            <button type="button" class="sc-btn ghost" data-close-edit>Cancel</button>
            <button type="submit" class="sc-btn" id="edSave" form="scEditForm"><i class="bi bi-check-lg"></i> Save</button>
        </div>
    </div>
</div>

<!-- QR codes of the record -->
<div class="sc-rm" id="scQr" role="dialog" aria-modal="true" aria-labelledby="scQrT">
    <div class="box">
        <div class="sc-sheet-h">
            <div class="t" id="scQrT"><i class="bi bi-qr-code" style="color:var(--blue);"></i> QR code</div>
            <button type="button" class="sc-x" data-close-qr aria-label="Close">&times;</button>
        </div>
        <div class="b qr-b" id="scQrBody"></div>
        <div class="sc-sheet-f"><button type="button" class="sc-btn" data-close-qr>Close</button></div>
    </div>
</div>

<!-- Face camera -->
<div class="fc" id="fc" hidden role="dialog" aria-modal="true" aria-labelledby="fcT">
    <div class="fc-h">
        <div class="t" id="fcT"><i class="bi bi-person-bounding-box"></i> Face photo</div>
        <button type="button" class="sc-ic" id="fcFlip" title="Switch camera" aria-label="Switch camera"><i class="bi bi-arrow-repeat"></i></button>
        <button type="button" class="sc-ic" id="fcX" title="Close" aria-label="Close"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="fc-b" id="fcB">
        <video id="fcVid" playsinline muted autoplay></video>
        <div class="fc-oval" id="fcOval"></div>
        <canvas class="fc-out" id="fcCan" hidden aria-label="Photo: draw to erase or restore the background"></canvas>
        <div class="fc-ring" id="fcRing"></div>
        <div class="fc-zoom" id="fcZoom" hidden>
            <button type="button" id="fcZoomOut" aria-label="Zoom out" title="Zoom out"><i class="bi bi-zoom-out"></i></button>
            <button type="button" id="fcZoomV" aria-label="Fit to screen" title="Fit to screen">100%</button>
            <button type="button" id="fcZoomIn" aria-label="Zoom in" title="Zoom in"><i class="bi bi-zoom-in"></i></button>
        </div>
        <div class="fc-msg" id="fcMsg" hidden></div>
    </div>
    <div class="fc-f" id="fcLive">
        <div class="fc-hint">Put the face inside the oval · good light · no cap or sunglasses</div>
        <button type="button" class="fc-shot" id="fcShot" aria-label="Take photo"></button>
    </div>
    <div class="fc-f" id="fcRev" hidden>
        <div class="fc-note" id="fcNote" hidden></div>
        <div class="fc-hint2">Draw: <b>Erase</b> paints white, <b>Restore</b> brings it back. Pinch or <i class="bi bi-zoom-in"></i> to zoom · two fingers or <b>Move</b> to pan.</div>
        <div class="fc-tools">
            <button type="button" class="fc-tb on" data-tool="erase"><i class="bi bi-eraser-fill"></i>Erase</button>
            <button type="button" class="fc-tb" data-tool="restore"><i class="bi bi-brush-fill"></i>Restore</button>
            <button type="button" class="fc-tb" data-tool="move"><i class="bi bi-arrows-move"></i>Move</button>
            <label class="fc-size" title="Brush size"><i class="bi bi-circle-fill"></i><input type="range" id="fcSize" min="8" max="140" value="44" aria-label="Brush size"><i class="bi bi-circle-fill"></i></label>
        </div>
        <div class="fc-tools">
            <button type="button" class="fc-tb" id="fcUndo" disabled><i class="bi bi-arrow-counterclockwise"></i>Undo</button>
            <button type="button" class="fc-tb" id="fcRedo" disabled><i class="bi bi-arrow-clockwise"></i>Redo</button>
            <button type="button" class="fc-tb" id="fcAutoBtn" disabled><i class="bi bi-magic"></i>Auto</button>
            <button type="button" class="fc-tb" id="fcOrigBtn"><i class="bi bi-image"></i>Original</button>
        </div>
        <div class="fc-row">
            <button type="button" class="sc-btn dark" id="fcRetake"><i class="bi bi-camera"></i> Retake</button>
            <button type="button" class="sc-btn" id="fcUse"><i class="bi bi-check-lg"></i> Use photo</button>
        </div>
    </div>
</div>

<!-- Full-screen photo -->
<div class="sc-view" id="scView" role="dialog" aria-modal="true" aria-labelledby="scViewT">
    <div class="sc-view-h">
        <div class="t" id="scViewT">Photo</div>
        <button type="button" id="scViewZoom" aria-label="Zoom"><i class="bi bi-zoom-in"></i></button>
        <button type="button" id="scViewX" aria-label="Close"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="sc-view-b" id="scViewB"><div class="ld" id="scViewLd"></div><img id="scViewImg" alt=""></div>
    <div class="sc-view-f">Double-tap or use <i class="bi bi-zoom-in"></i> to zoom · Back to close</div>
</div>

<div class="sc-busy" id="scBusy"><div class="sc-spin"></div></div>
