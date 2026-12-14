// ASSESSMENT: SCORING, SIGNATURES, DRAFT SAVE AND SUBMISSION
let primeToastTimer;
function getAssessmentEndpoint(action) {
    const endpoint =
        window.primeAssessment?.endpoints?.[action];
    if (typeof endpoint !== 'string' || endpoint === '') {
        throw new Error(
            'Assessment settings are unavailable. Please refresh the page.'
        );
    }
    return endpoint;
}
function showPrimeToast(message, type = 'success') {
    if (
        type === 'success' &&
        document.querySelector('[data-assessment-kind="progress"]') &&
        /^(?:✓\s*)?changes saved\.?$/i.test(message.trim())
    ) {
        message = 'Saved successfully.';
    }
    const toast = document.getElementById('primeToast');
    if (!toast) return;
    toast.textContent = message;
    toast.className = 'prime-toast ' + type + ' show';
    clearTimeout(primeToastTimer);
    primeToastTimer = setTimeout(function () {
        toast.classList.remove('show');
    }, 3500);
}
let signatureCanvas = null;
let signatureContext = null;
let isDrawing = false;
let proposalSignatureDirty = false;
/* =========================
   AUTO CALCULATE MARKS
========================= */
function updateAutoPhdChoice(checkboxId, totalMarks) {
    const checkbox = document.getElementById(checkboxId);
    if (!checkbox) return;
    const threshold =
        window.primeAssessment?.phdUpgradeThreshold;
    const total = Number(totalMarks);
    const suitable =
        typeof threshold === 'number' &&
        Number.isFinite(threshold) &&
        Number.isFinite(total) &&
        total >= 0 &&
        total <= 100 &&
        total >= threshold;
    checkbox.checked = totalMarks !== null && suitable;
    const display = document.getElementById(
        checkboxId + '_display'
    );
    if (display) {
        display.textContent = totalMarks === null
            ? '—'
            : (suitable ? 'Yes' : 'No');

        display.classList.remove(
            'phd-yes',
            'phd-no',
            'phd-pending'
        );

        display.classList.add(
            totalMarks === null
                ? 'phd-pending'
                : (suitable ? 'phd-yes' : 'phd-no')
        );
    }
}
function calculateMarks() {
    if (document.querySelector('[data-assessment-kind="progress"]')) {
        calculateProgressAssessmentMarks();
        return;
    }
    const hasRubricMarks = Array.from(
        document.querySelectorAll('.criteria-card input[type="radio"]:checked')
    ).some(input => ['1', '2', '3', '4', '5'].includes(input.value));

    if (window.primeAssessment?.awaitingFinalization === true || !hasRubricMarks) {
        document.querySelectorAll(
            '[data-assessment-group]'
        ).forEach(element => {
            element.textContent = '0';
        });
        [
            'totalAK',
            'totalLM',
            'headerTotalAK',
            'headerTotalLM',
            'grandTotal',
            'headerGrandTotal',
            'finalGrandTotal'
        ].forEach(id => setTextIfExists(id, '0'));
        [
            'recommendationBox',
            'headerRecommendationBox',
            'finalRecommendationBox'
        ].forEach(id => {
            const box = document.getElementById(id);
            if (!box) return;
            box.textContent = '—';
            box.classList.remove(
                'rec-pass',
                'rec-correction',
                'rec-fail',
                'result-fail'
            );
        });
        const examinerPhdValue = document.getElementById('phdUpgradeCheckbox_display');

        if (examinerPhdValue) {
            examinerPhdValue.textContent = '—';
            examinerPhdValue.classList.remove('phd-yes', 'phd-no');
            examinerPhdValue.classList.add('phd-pending');
        }

        return;
    }
    const groupTotals = {};
    let grandTotal = 0;
    const criteriaCards = document.querySelectorAll(
        '.criteria-card'
    );
    criteriaCards.forEach(card => {
        const code = card.dataset.code;
        const group = card.dataset.group || '';
        const weight = Number(card.dataset.weight);
        const selected = card.querySelector(
            'input[type="radio"]:checked'
        );
        let mark = 0;
        if (
            selected &&
            ['1', '2', '3', '4', '5'].includes(selected.value) &&
            Number.isFinite(weight) &&
            weight >= 0
        ) {
            mark = Number(selected.value) * weight;
        }
        const markElement = document.getElementById(
            'mark_' + code
        );
        if (markElement) {
            markElement.textContent = mark;
        }
        groupTotals[group] =
            (groupTotals[group] || 0) + mark;
        grandTotal += mark;
    });
    document.querySelectorAll(
        '[data-assessment-group]'
    ).forEach(element => {
        const group = element.dataset.assessmentGroup;
        element.textContent = groupTotals[group] || 0;
    });
    // Keep the existing Proposal component displays working.
    const totalAK = groupTotals.AK || 0;
    const totalLM = groupTotals.LM || 0;
    setTextIfExists('totalAK', totalAK);
    setTextIfExists('totalLM', totalLM);
    setTextIfExists('grandTotal', grandTotal + ' / 100');
    setTextIfExists('headerTotalAK', totalAK);
    setTextIfExists('headerTotalLM', totalLM);
    setTextIfExists('headerGrandTotal', grandTotal);
    setTextIfExists('finalGrandTotal', grandTotal);
    updateRecommendation(grandTotal);
    const allCriteriaComplete = Array.from(criteriaCards).every(card => {
        const selected = card.querySelector('input[type="radio"]:checked');

        return selected !== null &&
            ['1', '2', '3', '4', '5'].includes(selected.value);
    });

    const canShowPhdResult =
        window.primeAssessment?.examinerPresentationDay === true ||
        allCriteriaComplete;

    updateAutoPhdChoice(
        'phdUpgradeCheckbox',
        canShowPhdResult ? grandTotal : null
    );
}
function setTextIfExists(id, value) {
    const element = document.getElementById(id);
    if (element) {
        element.innerText = value;
    }
}
function updateRecommendation(grandTotal) {
    const cards = Array.from(
        document.querySelectorAll('.criteria-card')
    );
    const complete = cards.length > 0 && cards.every(card => {
        const selected = card.querySelector(
            'input[type="radio"]:checked'
        );
        return selected !== null &&
            ['1', '2', '3', '4', '5'].includes(selected.value);
    });
    let text = 'INCOMPLETE';
    let statusClass = '';
    if (complete) {
        const total = Number(grandTotal);
        const rules =
            window.primeAssessment?.recommendations;
        const validRules =
            Array.isArray(rules) &&
            rules.length > 0 &&
            rules.every(rule =>
                rule !== null &&
                typeof rule === 'object' &&
                typeof rule.minimum === 'number' &&
                Number.isFinite(rule.minimum) &&
                typeof rule.label === 'string' &&
                rule.label.trim() !== ''
            );
        if (
            !validRules ||
            !Number.isFinite(total) ||
            total < 0 ||
            total > 100
        ) {
            text = 'UNAVAILABLE';
        } else {
            // Follow the same rule order used by PHP.
            const matchedRule = rules.find(
                rule => total >= rule.minimum
            );
            if (matchedRule) {
                text = matchedRule.label;

                const allowedClasses = ['rec-pass', 'rec-correction', 'rec-fail'];
                const recommendation = text.trim();

                if (/^PASS\b/i.test(recommendation)) {
                    statusClass = 'rec-pass';
                } else if (/^RE[\s-]*EVALUATION\b/i.test(recommendation)) {
                    statusClass = 'rec-correction';
                } else {
                    statusClass = allowedClasses.includes(matchedRule.css_class)
                        ? matchedRule.css_class
                        : '';
                }
            } else {
                text = 'UNAVAILABLE';
            }
        }
    }
    const boxes = [
        document.getElementById('recommendationBox'),
        document.getElementById('headerRecommendationBox'),
        document.getElementById('finalRecommendationBox')
    ];
    boxes.forEach(box => {
        if (!box) return;
        box.textContent = text;
        box.classList.remove(
            'rec-pass',
            'rec-correction',
            'rec-fail'
        );
        if (statusClass) {
            box.classList.add(statusClass);
        }
    });
}
/* =========================
   SIGNATURE PAD
========================= */
function initSignaturePad() {
    signatureCanvas = document.getElementById('signaturePad');
    if (!signatureCanvas) {
        return;
    }
    signatureContext = signatureCanvas.getContext('2d');
    resizeSignatureCanvas();
    signatureContext.lineWidth = 2;
    signatureContext.lineCap = 'round';
    signatureContext.strokeStyle = '#000000';
    signatureCanvas.addEventListener('pointerdown', startDrawing);
    signatureCanvas.addEventListener('pointermove', drawSignature);
    signatureCanvas.addEventListener('pointerup', stopDrawing);
    signatureCanvas.addEventListener('pointerleave', stopDrawing);
}
function resizeSignatureCanvas() {
    resizeSignatureBitmap(signatureCanvas);
}

function resizeSignatureBitmap(canvas) {
    if (!canvas) return;

    const rect = canvas.getBoundingClientRect();
    const width = Math.round(rect.width);
    const height = Math.round(rect.height);

    if (!width || !height || (width === canvas.width && height === canvas.height)) {
        return;
    }

    const context = canvas.getContext('2d');
    const { lineWidth, lineCap, lineJoin, strokeStyle } = context;

    // Keep a copy of the signature before resizing the canvas.
    const previous = document.createElement('canvas');
    previous.width = canvas.width;
    previous.height = canvas.height;

    if (previous.width && previous.height) {
        previous.getContext('2d').drawImage(canvas, 0, 0);
    }

    canvas.width = width;
    canvas.height = height;

    if (previous.width && previous.height) {
        context.drawImage(previous, 0, 0, width, height);
    }

    Object.assign(context, { lineWidth, lineCap, lineJoin, strokeStyle });
}
function getPointerPosition(event) {
    const rect = signatureCanvas.getBoundingClientRect();
    return {
        x: event.clientX - rect.left,
        y: event.clientY - rect.top
    };
}
function startDrawing(event) {
    if (
        !signatureContext ||
        signatureCanvas?.dataset.drawingLocked === 'true'
    ) {
        return;
    }
    isDrawing = true;
    const position = getPointerPosition(event);
    signatureContext.beginPath();
    signatureContext.moveTo(position.x, position.y);
    updateSignatureFromSectionA();
}
function drawSignature(event) {
    if (
        !isDrawing ||
        !signatureContext ||
        signatureCanvas?.dataset.drawingLocked === 'true'
    ) {
        return;
    }
    const position = getPointerPosition(event);
    signatureContext.lineTo(position.x, position.y);
    signatureContext.stroke();
}
function stopDrawing() {
    if (!isDrawing) return;
    isDrawing = false;
    proposalSignatureDirty = true;
    syncSignatureToSectionF();
}
function syncSignatureToSectionF() {
    const source = document.getElementById('signaturePad');
    const target = document.getElementById('sectionFSignaturePad');
    if (!source || !target) return;
    const context = target.getContext('2d');
    context.clearRect(0, 0, target.width, target.height);
    context.drawImage(
        source,
        0, 0,
        target.width,
        target.height
    );
}
async function clearSignature() {
    if (!signatureCanvas || !signatureContext) return;
    try {
        await requestProposalAttachment('clear_signature');
        isDrawing = false;
        delete signatureCanvas.dataset.drawingLocked;
        signatureContext.clearRect(
            0,
            0,
            signatureCanvas.width,
            signatureCanvas.height
        );
        syncSignatureToSectionF();
        proposalSignatureDirty = false;
        if (window.primeProposalFiles) {
            window.primeProposalFiles.signatureUrl = '';
        }
        const input = document.getElementById('sectionAStampInput');
        if (input) input.value = '';
        showPrimeToast('Signature cleared successfully.', 'success');
    } catch (error) {
        showPrimeToast(error.message, 'warning');
    }
}
function updateSignatureFromSectionA() {
    const sectionFSignatureStatus = document.getElementById('sectionFSignatureStatus');
    const sectionFSignatureBox = document.getElementById('sectionFSignatureBox');
    if (sectionFSignatureStatus) {
        sectionFSignatureStatus.innerHTML =
            '<i class="fa-solid fa-circle-check"></i> Signature drawn from Section A.';
        sectionFSignatureStatus.classList.add('active');
    }
    if (sectionFSignatureBox) {
        sectionFSignatureBox.innerHTML = "Signature Drawn";
    }
}

/* =========================
   SECTION F SIGNATURE PAD
========================= */
let sectionFSignatureCanvas = null;
let sectionFSignatureContext = null;
let isDrawingSectionF = false;
function initSectionFSignaturePad() {
    sectionFSignatureCanvas = document.getElementById('sectionFSignaturePad');
    if (!sectionFSignatureCanvas) {
        return;
    }
    sectionFSignatureContext = sectionFSignatureCanvas.getContext('2d');
    resizeSectionFSignatureCanvas();
    sectionFSignatureContext.lineWidth = 2;
    sectionFSignatureContext.lineCap = 'round';
    sectionFSignatureContext.strokeStyle = '#000000';
}
function resizeSectionFSignatureCanvas() {
    resizeSignatureBitmap(sectionFSignatureCanvas);
}
function getSectionFPointerPosition(event) {
    const rect = sectionFSignatureCanvas.getBoundingClientRect();
    return {
        x: event.clientX - rect.left,
        y: event.clientY - rect.top
    };
}
function startDrawingSectionF(event) {
    if (!sectionFSignatureContext) {
        return;
    }
    isDrawingSectionF = true;
    const position = getSectionFPointerPosition(event);
    sectionFSignatureContext.beginPath();
    sectionFSignatureContext.moveTo(position.x, position.y);
    const status = document.getElementById('sectionFSignatureStatus');
    if (status) {
        status.style.display = 'block';
        status.innerHTML =
            '<i class="fa-solid fa-circle-check"></i> Signature drawn successfully.';
    }
}
function drawSectionFSignature(event) {
    if (!isDrawingSectionF || !sectionFSignatureContext) {
        return;
    }
    const position = getSectionFPointerPosition(event);
    sectionFSignatureContext.lineTo(position.x, position.y);
    sectionFSignatureContext.stroke();
}
function stopDrawingSectionF() {
    isDrawingSectionF = false;
}
function clearSectionFSignature() {
    if (!sectionFSignatureCanvas || !sectionFSignatureContext) {
        return;
    }
    sectionFSignatureContext.clearRect(
        0,
        0,
        sectionFSignatureCanvas.width,
        sectionFSignatureCanvas.height
    );
    const status = document.getElementById('sectionFSignatureStatus');
    if (status) {
        status.style.display = 'none';
        status.innerHTML = '';
    }
}
function saveAssessmentToSession() {
    calculateMarks();
    const totalAK = document.getElementById('headerTotalAK')
        ? document.getElementById('headerTotalAK').innerText
        : "0";
    const totalLM = document.getElementById('headerTotalLM')
        ? document.getElementById('headerTotalLM').innerText
        : "0";
    const grandTotal = document.getElementById('headerGrandTotal')
        ? document.getElementById('headerGrandTotal').innerText
        : "0";
    const recommendation = document.getElementById('headerRecommendationBox')
        ? document.getElementById('headerRecommendationBox').innerText
        : "FAIL";
    const phdUpgrade = document.getElementById('phdUpgradeCheckbox') &&
        document.getElementById('phdUpgradeCheckbox').checked
        ? "Yes"
        : "No";
    const markedFileUploaded = document.getElementById('markedFileUploaded')
        ? document.getElementById('markedFileUploaded').value
        : "No";
    document.getElementById('saveTotalAK').value = totalAK;
    document.getElementById('saveTotalLM').value = totalLM;
    document.getElementById('saveGrandTotal').value = grandTotal;
    document.getElementById('saveRecommendation').value = recommendation;
    document.getElementById('savePhdUpgrade').value = phdUpgrade;
    document.getElementById('saveMarkedFileUploaded').value = markedFileUploaded;
    document.getElementById('saveAssessmentForm').submit();
}
/* =========================
   PAGE LOAD
========================= */
window.addEventListener('load', function () {
    initSignaturePad();
    initSectionFSignaturePad();
    calculateMarks();
});
window.addEventListener('resize', function () {
    resizeSignatureCanvas();
    resizeSectionFSignatureCanvas();
});
/* ========================================
   HELPER FUNCTIONS
======================================== */
function getTextValueSafe(id, defaultValue) {
    const element = document.getElementById(id);
    if (element) {
        return element.innerText.trim();
    }
    return defaultValue;
}
function getInputValueSafe(id) {
    const element = document.getElementById(id);
    if (element) {
        return element.value;
    }
    return '';
}
function setInputValueSafe(id, value) {
    const element = document.getElementById(id);
    if (element) {
        element.value = value;
    }
}
function isCheckedSafe(id) {
    const element = document.getElementById(id);
    if (element) {
        return element.checked;
    }
    return false;
}
function setCheckedSafe(id, value) {
    const element = document.getElementById(id);
    if (element) {
        element.checked = value;
    }
}
function isVisibleSafe(id) {
    const element = document.getElementById(id);
    if (!element) {
        return false;
    }
    return element.style.display === 'block';
}

function getCanvasImageIfNotBlank(canvasId) {
    const canvas = document.getElementById(canvasId);
    if (!canvas) {
        return '';
    }
    const blankCanvas = document.createElement('canvas');
    blankCanvas.width = canvas.width;
    blankCanvas.height = canvas.height;
    if (canvas.toDataURL() === blankCanvas.toDataURL()) {
        return '';
    }
    return canvas.toDataURL('image/png');
}
function drawImageToCanvas(canvasId, imageData) {
    const canvas = document.getElementById(canvasId);
    if (!canvas || !imageData) return;
    // Uploaded or restored images cannot be drawn over.
    canvas.dataset.drawingLocked = 'true';
    if (canvasId === 'signaturePad') {
        isDrawing = false;
    }
    const context = canvas.getContext('2d');
    const image = new Image();
    image.onload = function () {
        context.clearRect(
            0,
            0,
            canvas.width,
            canvas.height
        );
        context.drawImage(
            image,
            0,
            0,
            canvas.width,
            canvas.height
        );
        if (canvasId === 'signaturePad') {
            syncSignatureToSectionF();
        }
    };
    image.src = imageData;
}
/* VIEW-ONLY MODE: LOCK EDITING AND HIDE UPLOAD FEEDBACK */
function isProposalViewOnlyUser() {
    if (document.getElementById('chairAssessmentForm')) {
        return false;
    }
    const workspace = document.querySelector('.proposal-workspace');
    const form = document.getElementById('saveAssessmentForm');
    const countdown = document.getElementById('proposalCountdown');
    const role = workspace?.dataset.userRole || '';
    if (role && role !== 'examiner') {
        return true;
    }
    if (form?.dataset.viewOnly === 'yes') {
        return true;
    }
    if (role === 'examiner') {
        const periodOpen =
            countdown?.dataset.serverStatus === 'open';
        return !periodOpen;
    }
    return false;
}
// Show status messages while keeping upload feedback hidden in view-only mode.
function showStatusMessage(id, message) {
    const element = document.getElementById(id);
    if (!element) {
        return;
    }
    if (
        isProposalViewOnlyUser() &&
        (
            id === 'stampStatus' ||
            id === 'sectionFSignatureStatus' ||
            id === 'markedThesisStatus' ||
            id === 'uploadStatus'
        )
    ) {
        element.style.display = 'none';
        element.innerHTML = '';
        return;
    }
    element.style.display = 'block';
    element.innerHTML = message;
}
function applyFinalViewOnlyMode() {
    if (document.querySelector('[data-assessment-kind="progress"]')) {
        return;
    }
    if (!isProposalViewOnlyUser()) {
        return;
    }
    const workspace = document.querySelector('.proposal-workspace');
    if (!workspace) {
        return;
    }
    /* Disable all input and textarea except examiner dropdown */
    const fields = workspace.querySelectorAll('input, textarea, select');
    fields.forEach(function (field) {
        if (
            field.closest('#proposalPeriodSection') &&
            ['faculty', 'admin'].includes(workspace.dataset.userRole)
        ) {
            return;
        }
        if (
            field.closest('.examiner-view-select-form') ||
            field.name === 'examiner_id' ||
            field.name === 'student_id'
        ) {
            return;
        }
        field.disabled = true;
    });
    /* Hide all buttons except View File */
    const buttons = workspace.querySelectorAll(
        'button:not(.prime-sidebar-toolbar button)'
    );
    buttons.forEach(function (button) {
        // Keep searchable dropdown options available.
        if (button.closest('.proposal-combobox')) {
            return;
        }
        // Keep Faculty assessment period button available.
        if (
            button.closest('#proposalPeriodSection') &&
            ['faculty', 'admin'].includes(workspace.dataset.userRole)
        ) {
            button.disabled = false;
            button.style.display = '';
            return;
        }
        const text = button.innerText.toLowerCase();
        if (text.includes('view file')) {
            button.disabled = false;
            button.style.display = 'inline-flex';
            return;
        }
        button.disabled = true;
        button.style.display = 'none';
    });
    // Hide editing containers and upload instructions.
    workspace.querySelectorAll(
        '.signature-action-row, .proposal-pdf-note'
    ).forEach(function (element) {
        element.style.display = 'none';
    });
    // Keep saved signature previews visible without drawing controls.
    workspace.querySelectorAll('canvas').forEach(function (canvas) {
        canvas.style.pointerEvents = 'none';
        canvas.style.cursor = 'default';
    });
    // Remove empty PDF space when no saved PDF is available.
    const pdfArea = workspace.querySelector('.proposal-pdf-area');
    const pdfLink = document.getElementById('proposalPdfViewLink');
    if (pdfArea && !pdfLink?.getAttribute('href')?.trim()) {
        pdfArea.style.display = 'none';
    }
    /* Stop signature drawing */
    const signaturePad = document.getElementById('signaturePad');
    const sectionFSignaturePad = document.getElementById('sectionFSignaturePad');
    if (signaturePad) {
        signaturePad.style.pointerEvents = 'none';
    }
    if (sectionFSignaturePad) {
        sectionFSignaturePad.style.pointerEvents = 'none';
    }
    /* Hide upload success messages for non-examiner */
    const uploadMessages = [
        'stampStatus',
        'sectionFSignatureStatus',
        'markedThesisStatus',
        'uploadStatus',
        'saveAssessmentStatus'
    ];
    uploadMessages.forEach(function (id) {
        const element = document.getElementById(id);
        if (element) {
            element.style.display = 'none';
            element.innerHTML = '';
        }
    });
}
/* Make sure saved data load first, then lock page */
window.addEventListener('load', function () {
    setTimeout(function () {
        applyFinalViewOnlyMode();
    }, 700);
});
// PROPOSAL DEFENSE: UPLOAD AND REMOVE ATTACHMENTS
async function requestProposalAttachment(kind, file = null) {
    const studentId = document.getElementById('proposalStudentId')?.value;
    const token = document.getElementById('proposalCsrfToken')?.value;
    if (!studentId || !token) {
        throw new Error('Please refresh the Proposal Defense page.');
    }
    const data = new FormData();
    data.append('kind', kind);
    data.append('student_id', studentId);
    data.append('csrf_token', token);
    if (file) {
        data.append('attachment', file, file.name || 'signature.png');
    }
    const response = await fetch(getAssessmentEndpoint('attachment'), {
        method: 'POST',
        credentials: 'same-origin',
        body: data
    });
    let result;
    try {
        result = await response.json();
    } catch (error) {
        throw new Error('Invalid server response. Check PHP upload settings.');
    }
    if (!response.ok || !result.success) {
        throw new Error(result.message || 'File upload failed.');
    }
    return result;
}
async function selectProposalFile(input, type) {
    const file = input.files?.[0];
    if (!file) return;
    const fileName = file.name.toLowerCase();
    if (type === 'signature') {
        if (!/\.(png|jpg|jpeg)$/.test(fileName) ||
            file.size > 5 * 1024 * 1024) {
            showPrimeToast(
                'Please select PNG/JPG below 5 MB.',
                'warning'
            );
            input.value = '';
            return;
        }
    } else if (type === 'pdf') {
        if (!fileName.endsWith('.pdf') ||
            file.size > 10 * 1024 * 1024) {
            showPrimeToast(
                'Please select PDF below 10 MB.',
                'warning'
            );
            input.value = '';
            return;
        }
    } else {
        return;
    }
    input.disabled = true;
    showPrimeToast('Uploading file to PRIME...', 'info');
    try {
        const result = await requestProposalAttachment(type, file);
        if (type === 'signature') {
            const reader = new FileReader();
            reader.onload = function () {
                drawImageToCanvas('signaturePad', reader.result);
            };
            reader.readAsDataURL(file);
            proposalSignatureDirty = false;
            window.primeProposalFiles.signatureUrl = result.view_url;
            showPrimeToast(
                'Saved successfully.',
                'success'
            );
        } else {
            const link = document.getElementById('proposalPdfViewLink');
            const fileRow = document.getElementById('proposalPdfFileRow');
            if (link) {
                link.href = result.view_url;
                link.style.display = 'inline-flex';
            }
            if (fileRow) {
                fileRow.style.display = 'flex';
            }
            window.primeProposalFiles.pdfUrl = result.view_url;
            showPrimeToast(
                'PDF uploaded successfully.',
                'success'
            );
        }
    } catch (error) {
        showPrimeToast(
            error.message || 'Upload failed.',
            'warning'
        );
    } finally {
        input.disabled = false;
        input.value = '';
    }
}
/* ===========================================
   PROPOSAL DEFENSE - AUTO SAVE DRAFT
   =========================================== */
let primeAutoSaveTimer = null;
let primeSaveInProgress = null;
let primeEditVersion = 0;
let primeSavedVersion = 0;
let primeSignatureVersion = 0;
// Check whether Examiner is allowed to save.
function primeCanAutoSave() {
    const workspace = document.querySelector(
        '.proposal-workspace'
    );
    const countdown = document.getElementById(
        'proposalCountdown'
    );
    return (
        workspace?.dataset.userRole === 'examiner' &&
        !!document.getElementById('saveAssessmentForm') &&
        countdown?.dataset.serverStatus === 'open' &&
        document.getElementById('saveAssessmentForm')?.dataset.viewOnly !== 'yes'
    );
}
// Show Auto-Save status.
function primeDraftStatus(message, failed = false) {
    const status = document.getElementById(
        'saveAssessmentStatus'
    );
    if (!status) return;
    status.style.display = 'block';
    status.style.fontSize = '13px';
    status.style.color = failed ? '#b91c1c' : '#475569';
    status.textContent = message;
    status.setAttribute('role', 'status');
}
// Collect all current assessment fields.
function primeReadDraftForm() {
    const ratings = {};
    const remarks = {};
    document.querySelectorAll('.criteria-card').forEach(
        function (card) {
            const code = card.dataset.code;
            const selected = card.querySelector(
                'input[type="radio"]:checked'
            );
            ratings[code] = selected
                ? Number(selected.value)
                : null;
            remarks[code] =
                card.querySelector('.rubric-remarks')?.value || '';
        }
    );
    return {
        student_id:
            document.getElementById('proposalStudentId')?.value || '',
        csrf_token:
            document.getElementById('proposalCsrfToken')?.value || '',
        ratings: ratings,
        remarks: remarks,
        brief_comment:
            document.getElementById('briefComment')?.value || '',
        consent_disclose:
            document.getElementById('consentDisclose')?.checked || false,
        phd_upgrade:
            document.getElementById('phdUpgradeCheckbox')?.checked || false
    };
}
// Schedule Auto-Save when Examiner makes a change.
function primeScheduleDraftSave() {
    if (!primeCanAutoSave()) return;
    primeEditVersion++;
    primeDraftStatus('Unsaved changes...');
    clearTimeout(primeAutoSaveTimer);
    primeAutoSaveTimer = setTimeout(function () {
        if (!primeFinalizeRequestRunning) saveProposalDraft(true);
    }, 1800);
}
// Save marks, comments and drawn signature.
async function primePostSavedDraft(payload, signatureRevision) {
    const needsSignature = proposalSignatureDirty;
    const canvas = document.getElementById(
        'signaturePad'
    );
    // Prepare the current signature before any newer edits.
    const blobPromise = needsSignature && canvas
        ? new Promise(resolve => {
            canvas.toBlob(resolve, 'image/png');
        })
        : Promise.resolve(null);
    const response = await fetch(
        getAssessmentEndpoint('saveDraft'),
        {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(payload)
        }
    );
    const result = await response.json();
    if (!response.ok || !result.success) {
        throw new Error(
            result.message || 'Unable to save draft.'
        );
    }
    // Upload drawn signature after the draft exists.
    if (needsSignature) {
        const blob = await blobPromise;
        if (!blob) {
            throw new Error(
                'Draft saved but signature could not be prepared.'
            );
        }
        const file = new File(
            [blob],
            'drawn-signature.png',
            { type: 'image/png' }
        );
        const uploaded = await requestProposalAttachment(
            'signature',
            file
        );
        window.primeProposalFiles =
            window.primeProposalFiles || {};
        window.primeProposalFiles.signatureUrl =
            uploaded.view_url;
        // Keep newer signature edits unsaved until their own save.
        if (primeSignatureVersion === signatureRevision) {
            proposalSignatureDirty = false;
        }
    }
}
// Shared function for Auto-Save and manual Save.
async function saveProposalDraft(automatic = false) {
    if (!primeCanAutoSave()) {
        return false;
    }
    clearTimeout(primeAutoSaveTimer);
    // Prevent overlapping database saves.
    if (primeSaveInProgress) {
        const previousSucceeded =
            await primeSaveInProgress;
        if (!previousSucceeded) {
            return false;
        }
        if (
            primeSavedVersion === primeEditVersion &&
            !proposalSignatureDirty
        ) {
            return true;
        }
        if (automatic) {
            primeAutoSaveTimer = setTimeout(
                function () {
                    saveProposalDraft(true);
                },
                1800
            );
            return true;
        }
    }
    const version = primeEditVersion;
    const signatureRevision = primeSignatureVersion;
    const payload = primeReadDraftForm();
    if (!payload.student_id || !payload.csrf_token) {
        primeDraftStatus(
            'Save failed — session information missing.',
            true
        );
        return false;
    }
    primeDraftStatus('Saving draft...');
    const saveButton = document.getElementById(
        'saveProposalDraftBtn'
    );
    if (saveButton) {
        saveButton.disabled = true;
    }
    const work = primePostSavedDraft(
        payload,
        signatureRevision
    )
        .then(function () {
            return true;
        })
        .catch(function (error) {
            console.error('Proposal Auto-Save:', error);
            primeDraftStatus(
                'Save failed — ' + error.message,
                true
            );
            return false;
        });
    primeSaveInProgress = work;
    const success = await work;
    if (primeSaveInProgress === work) {
        primeSaveInProgress = null;
    }
    if (saveButton) {
        saveButton.disabled = false;
    }
    if (!success) {
        return false;
    }
    primeSavedVersion = Math.max(
        primeSavedVersion,
        version
    );
    // Save newer edits made during the previous request.
    if (
        primeEditVersion !== primeSavedVersion ||
        proposalSignatureDirty
    ) {
        primeDraftStatus(
            'New changes waiting to save...'
        );
        if (automatic) {
            primeAutoSaveTimer = setTimeout(
                function () {
                    saveProposalDraft(true);
                },
                1800
            );
            return true;
        }
        // Save the latest changes before manual save or submission completes
        return saveProposalDraft(false);
    }
    primeDraftStatus(
        'All changes saved to MySQL (Draft).'
    );
    // Show notification after successful Auto-Save
    showPrimeToast('Saved successfully.', 'success');
    return true;
}
// Initialize Auto-Save events.
window.addEventListener('load', function () {
    if (!primeCanAutoSave()) {
        return;
    }
    const workspace = document.querySelector(
        '.proposal-workspace'
    );
    primeDraftStatus(
        'Auto-Save enabled — Draft.'
    );
    // Rating and checkbox selections
    workspace.addEventListener('change', function (event) {
        if (
            event.target.matches(
                '.criteria-card input, ' +
                '#consentDisclose, ' +
                '#phdUpgradeCheckbox'
            )
        ) {
            primeScheduleDraftSave();
        }
    });
    // Remarks and brief comments
    workspace.addEventListener('input', function (event) {
        if (
            event.target.matches(
                '.rubric-remarks, #briefComment'
            )
        ) {
            primeScheduleDraftSave();
        }
    });
    // Auto-Save drawn signature.
    const signaturePad = document.getElementById(
        'signaturePad'
    );
    if (signaturePad) {
        ['pointerup', 'pointerleave'].forEach(
            function (eventName) {
                signaturePad.addEventListener(
                    eventName,
                    function () {
                        if (!proposalSignatureDirty) {
                            return;
                        }
                        primeSignatureVersion++;
                        primeScheduleDraftSave();
                    }
                );
            }
        );
    }
    // One click handler; validation, confirmation and save live in one function.
    document.getElementById('finalizeProposalBtn')?.addEventListener(
        'click',
        finalizeProposalAssessment
    );
});
// Warn if Examiner leaves with unsaved changes.
window.addEventListener('beforeunload', function (event) {
    if (!primeCanAutoSave()) {
        return;
    }
    if (
        primeEditVersion > primeSavedVersion ||
        primeSaveInProgress ||
        proposalSignatureDirty
    ) {
        event.preventDefault();
        event.returnValue = '';
    }
});
function loadProposalDraftFromDatabase() {
    const saved = window.primeProposalDraft;
    if (!saved) return;
    // Load brief comments.
    const commentField = document.getElementById('briefComment');
    if (commentField) {
        commentField.value = saved.brief_comment || '';
    }
    // Load consent.
    const consentField = document.getElementById('consentDisclose');
    if (consentField) {
        consentField.checked = Number(saved.consent_disclose) === 1;
    }
    // Load PhD upgrade selection.
    const phdField = document.getElementById('phdUpgradeCheckbox');
    if (phdField) {
        phdField.checked = Number(saved.phd_upgrade) === 1;
    }
    // Load ratings A-M.
    Object.entries(saved.ratings || {}).forEach(function ([code, rating]) {
        if (rating === null) return;
        const radio = document.querySelector(
            'input[name="criteria_' + code + '"][value="' + rating + '"]'
        );
        if (radio) radio.checked = true;
    });
    // Load remarks A-M.
    Object.entries(saved.remarks || {}).forEach(function ([code, remark]) {
        const textarea = document.querySelector(
            '.rubric-remarks[data-code="' + code + '"]'
        );
        if (textarea) textarea.value = remark;
    });
    // Refresh calculated marks.
    calculateMarks();
}
window.addEventListener('load', loadProposalDraftFromDatabase);
window.addEventListener('load', function () {
    const savedFiles = window.primeProposalFiles || {};
    // Load saved signature into Section A and Section F.
    if (savedFiles.signatureUrl) {
        const image = new Image();
        image.onload = function () {
            drawImageToCanvas('signaturePad', savedFiles.signatureUrl);
        };
        image.onerror = function () {
            console.error('Cannot load saved signature:', savedFiles.signatureUrl);
            showPrimeToast(
                'Saved signature could not be loaded from the server.',
                'warning'
            );
        };
        image.src = savedFiles.signatureUrl;
    }
    // Restore the PDF view link.
    const pdfLink = document.getElementById('proposalPdfViewLink');
    if (pdfLink) {
        if (savedFiles.pdfUrl) {
            pdfLink.href = savedFiles.pdfUrl;
            pdfLink.style.display = 'inline-flex';
        } else {
            pdfLink.removeAttribute('href');
            pdfLink.style.display = 'none';
        }
    }
});
async function deleteProposalPdf() {
    if (!confirm('Are you sure you want to delete this uploaded PDF?')) {
        return;
    }
    const button = document.getElementById('deleteProposalPdfBtn');
    const fileRow = document.getElementById('proposalPdfFileRow');
    const pdfLink = document.getElementById('proposalPdfViewLink');
    if (button) button.disabled = true;
    try {
        await requestProposalAttachment('delete_pdf');
        if (fileRow) {
            fileRow.style.display = 'none';
        }
        if (pdfLink) {
            pdfLink.removeAttribute('href');
        }
        if (window.primeProposalFiles) {
            window.primeProposalFiles.pdfUrl = '';
        }
        showPrimeToast(
            'PDF deleted successfully.',
            'success'
        );
    } catch (error) {
        showPrimeToast(
            error.message || 'Failed to delete PDF.',
            'warning'
        );
    } finally {
        if (button) button.disabled = false;
    }
}
/* ========================================
   FACULTY ASSESSMENT PERIOD
======================================== */
function formatProposalLocalMinute(date) {
    const pad = value => String(value).padStart(2, '0');
    return (
        date.getFullYear() + '-' +
        pad(date.getMonth() + 1) + '-' +
        pad(date.getDate()) + 'T' +
        pad(date.getHours()) + ':' +
        pad(date.getMinutes())
    );
}
function updateProposalDateLimits() {
    const opening = document.getElementById('proposalOpeningDate');
    const closing = document.getElementById('proposalClosingDate');
    if (!opening || !closing) return;
    // Get current date and time
    const now = new Date();
    now.setSeconds(0, 0);
    const currentTime = formatProposalLocalMinute(now);
    // Opening cannot be earlier than current time
    opening.min = currentTime;
    // Auto-fill opening with current date and time
    // Only update automatically if user has not chosen a value
    if (!opening.value || opening.dataset.autoTime === 'true') {
        opening.value = currentTime;
        opening.dataset.autoTime = 'true';
    }
    // Closing must be later than opening and current time
    const openingDate = new Date(opening.value);
    const minimumClosing = new Date(
        Math.max(Date.now(), openingDate.getTime())
    );
    minimumClosing.setSeconds(0, 0);
    minimumClosing.setMinutes(minimumClosing.getMinutes() + 1);
    const closingTime = formatProposalLocalMinute(minimumClosing);
    closing.min = closingTime;
    // Auto-fill closing with earliest allowed future time
    if (!closing.value || closing.dataset.autoTime === 'true') {
        closing.value = closingTime;
        closing.dataset.autoTime = 'true';
    }
}
async function manageProposalPeriod() {
    const studentId =
        document.getElementById('proposalPeriodStudentId')?.value;
    const token =
        document.getElementById('proposalPeriodCsrf')?.value;
    const opening =
        document.getElementById('proposalOpeningDate');
    const closing =
        document.getElementById('proposalClosingDate');
    if (!studentId || !token || !opening || !closing) {
        showPrimeToast('Student or session is missing.', 'warning');
        return;
    }
    updateProposalDateLimits();
    if (!opening.value || !closing.value) {
        showPrimeToast(
            'Please select opening and closing dates.',
            'warning'
        );
        return;
    }
    const now = new Date();
    const currentMinute = new Date(now);
    currentMinute.setSeconds(0, 0);
    const openingDate = new Date(opening.value);
    const closingDate = new Date(closing.value);
    // Allow the original opening date to remain unchanged
    // when Faculty only extends the closing deadline.
    const isExistingOpening =
        opening.defaultValue !== '' &&
        opening.value === opening.defaultValue;
    if (!isExistingOpening && openingDate < currentMinute) {
        showPrimeToast(
            'Opening date cannot be in the past.',
            'warning'
        );
        return;
    }
    if (closingDate <= now) {
        showPrimeToast(
            'Closing date and time must be in the future.',
            'warning'
        );
        return;
    }
    if (closingDate <= openingDate) {
        showPrimeToast(
            'Closing date must be later than opening date.',
            'warning'
        );
        return;
    }
    const payload = {
        action: 'save',
        assessment_type: window.primeAssessment.scheduleAssessmentType,
        stage: document.getElementById('proposalScheduleStage')?.value || 'examiner',
        student_id: studentId,
        csrf_token: token,
        opens_at: opening.value,
        closes_at: closing.value
    };
    try {
        const response = await fetch(getAssessmentEndpoint('savePeriod'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(payload)
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            showPrimeToast(
                result.message || 'Unable to save period.',
                'warning'
            );
            return;
        }
        window.location.reload();
    } catch (error) {
        showPrimeToast(
            'Unable to contact the server.',
            'warning'
        );
        console.error(error);
    }
}
document.addEventListener('DOMContentLoaded', function () {
    const opening = document.getElementById('proposalOpeningDate');
    const closing = document.getElementById('proposalClosingDate');
    if (!opening || !closing) return;
    // Set current date and time when page loads
    updateProposalDateLimits();
    // Refresh minimum time when fields are opened
    opening.addEventListener('focus', updateProposalDateLimits);
    closing.addEventListener('focus', updateProposalDateLimits);
    // Stop auto-updating when Faculty selects a value
    opening.addEventListener('input', function () {
        opening.dataset.autoTime = 'false';
        updateProposalDateLimits();
    });
    closing.addEventListener('input', function () {
        closing.dataset.autoTime = 'false';
    });
});
/* ========================================
   PROPOSAL DEFENSE COUNTDOWN
======================================== */
function initProposalAssessmentCountdown() {
    const countdown = document.getElementById('proposalCountdown');
    if (!countdown) return;
    const label = document.getElementById('proposalCountdownLabel');
    const clock = document.getElementById('proposalCountdownTime');
    const note = document.getElementById('proposalCountdownNote');
    const opensAt = Number(countdown.dataset.openTs) * 1000;
    const closesAt = Number(countdown.dataset.closeTs) * 1000;
    const serverNow = Number(countdown.dataset.serverNowTs) * 1000;
    const start = performance.now();
    function currentTime() {
        return serverNow + (performance.now() - start);
    }
    function formatRemaining(milliseconds) {
        const seconds = Math.max(
            0,
            Math.ceil(milliseconds / 1000)
        );
        const days = Math.floor(seconds / 86400);
        const hours = Math.floor((seconds % 86400) / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        const remainingSeconds = seconds % 60;
        const pad = value => String(value).padStart(2, '0');
        return (
            pad(days) + 'd : ' +
            pad(hours) + 'h : ' +
            pad(minutes) + 'm : ' +
            pad(remainingSeconds) + 's'
        );
    }
    function updateCountdown() {
        const now = currentTime();
        if (!opensAt || !closesAt) {
            label.textContent = 'Assessment Not Available Yet';
            clock.hidden = true;
            note.textContent = 'Admin has not set the schedule yet.';
            return;
        }
        let status;
        if (now < opensAt) {
            status = 'scheduled';
        } else if (now >= closesAt) {
            status = 'closed';
        } else {
            status = 'open';
        }

        if (status !== countdown.dataset.serverStatus) {
            window.location.reload();
            return;
        }
        if (status === 'scheduled') {
            label.textContent = 'Assessment Opens In';
            clock.textContent = formatRemaining(opensAt - now);
            note.textContent =
                'The assessment will become available when the countdown ends.';
        } else if (status === 'open') {
            label.textContent = 'Time Remaining to Complete Assessment';
            clock.textContent = formatRemaining(closesAt - now);
            note.textContent =
                'Please submit your assessment before the countdown ends.';
        } else {
            label.textContent = 'Assessment Closed';
            clock.textContent = '00d : 00h : 00m : 00s';
            note.textContent =
                'The assessment deadline has ended. Editing is disabled.';
        }
    }
    updateCountdown();
    setInterval(updateCountdown, 1000);
}
document.addEventListener(
    'DOMContentLoaded',
    initProposalAssessmentCountdown
);
// Shared examiner finalization. Settings come from window.primeAssessment.
let primeFinalizeRequestRunning = false;
function validateExaminerBeforeFinalize() {
    const cards = Array.from(
        document.querySelectorAll('.criteria-card')
    );
    if (cards.length === 0) {
        alert('The assessment rubric is unavailable. Please refresh the page.');
        return false;
    }
    const requiredCards = window.primeAssessment?.examinerPresentationDay === false
        ? cards.filter(card => !['L', 'M'].includes(card.dataset.code))
        : cards;
    const incomplete = requiredCards.filter(card => {
        const selected = card.querySelector(
            'input[type="radio"]:checked'
        );
        return !selected ||
            !['1', '2', '3', '4', '5'].includes(selected.value);
    });
    if (incomplete.length > 0) {
        alert(
            'Please complete the required criteria before submitting. '
        );
        incomplete[0].scrollIntoView({
            behavior: 'smooth',
            block: 'center'
        });
        incomplete[0].querySelector(
            'input[type="radio"]:not(:disabled)'
        )?.focus({ preventScroll: true });
        return false;
    }
    // A saved stamp/signature or a newly drawn one is required.
    let hasSignature = Boolean(
        window.primeProposalFiles?.signatureUrl
    );
    if (typeof getCanvasImageIfNotBlank === 'function') {
        hasSignature = hasSignature ||
            Boolean(getCanvasImageIfNotBlank('signaturePad')) ||
            Boolean(getCanvasImageIfNotBlank('sectionFSignaturePad'));
    }
    if (!hasSignature) {
        alert(
            'Please provide the Examiner signature or official stamp before submitting.'
        );
        return false;
    }
    return true;
}
// PROPOSAL DEFENSE: SUBMIT THE EXAMINER ASSESSMENT
async function finalizeProposalAssessment() {
    if (primeFinalizeRequestRunning || !primeCanAutoSave()) return;
    if (!validateExaminerBeforeFinalize()) return;

    primeFinalizeRequestRunning = true;
    const button = document.getElementById(
        'finalizeProposalBtn'
    );
    if (button) button.disabled = true;
    try {
        // Make sure the latest changes are saved first.
        if (typeof saveProposalDraft !== 'function') {
            throw new Error('Auto-Save function is missing.');
        }
        // Confirmation above includes consent to disclosure; keep existing save logic.
        const consentField = document.getElementById('consentDisclose');
        if (consentField) consentField.checked = true;
        const saved = await saveProposalDraft(false);
        if (saved !== true) {
            throw new Error(
                'Latest changes could not be saved. Submit cancelled.'
            );
        }
        const studentId = document.getElementById(
            'proposalStudentId'
        )?.value;
        const csrfToken = document.getElementById(
            'proposalCsrfToken'
        )?.value;
        const response = await fetch(
            getAssessmentEndpoint('finalize'),
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    student_id: studentId,
                    csrf_token: csrfToken
                })
            }
        );
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(
                result.message || 'Unable to submit.'
            );
        }
        showPrimeToast(
            'Submitted successfully. You can still edit until the deadline.',
            'success'
        );
    } catch (error) {
        showPrimeToast(
            error.message || 'Submit failed.',
            'warning'
        );
        console.error(error);
    } finally {
        primeFinalizeRequestRunning = false;
        if (button) button.disabled = !primeCanAutoSave();
        if (primeEditVersion !== primeSavedVersion || proposalSignatureDirty) {
            primeScheduleDraftSave();
        }
    }
}
/* ========================================
   PROGRESS REPORT — CALCULATION
======================================== */

function readProgressAssessmentMark(card) {
    if (card.dataset.type === "activity") {
        const inputs = Array.from(
            card.querySelectorAll(
                '.progress-frequency[data-role="supervisor"]'
            )
        );

        let hasValue = false;
        let valid = true;
        let rawTotal = 0;

        inputs.forEach(function (input) {
            const frequency = input.value === ""
                ? 0
                : Number(input.value);

            if (
                input.value !== "" ||
                input.validity.badInput
            ) {
                hasValue = true;
            }

            const inputValid = (
                !input.validity.badInput &&
                Number.isSafeInteger(frequency) &&
                frequency >= 0
            );

            input.setCustomValidity(
                inputValid
                    ? ""
                    : "Enter a whole number of zero or more."
            );

            if (!inputValid) {
                valid = false;
                return;
            }

            rawTotal += (
                frequency *
                Number(input.dataset.unit) *
                Number(card.dataset.weight)
            );
        });

        if (!hasValue || !valid) {
            return null;
        }

        return {
            raw: rawTotal,
            counted: Math.min(
                Number(card.dataset.maximum),
                rawTotal
            )
        };
    }

    const selected = card.querySelector(
        'input[name="progress_supervisor_' +
        card.dataset.code +
        '"]:checked'
    );

    if (!selected) {
        return null;
    }

    const mark = (
        Number(selected.value) *
        Number(card.dataset.weight)
    );

    return {
        raw: mark,
        counted: mark
    };
}

function calculateProgressAssessmentMarks() {
    const workspace = document.querySelector(
        '[data-assessment-kind="progress"]'
    );

    if (
        !workspace ||
        workspace.dataset.canViewSupervisor !== "yes"
    ) {
        return;
    }

    const groups = {
        D: { total: 0, count: 0 },
        EF: { total: 0, count: 0 },
        GH: { total: 0, count: 0 }
    };

    let grandTotal = 0;
    let ratedCount = 0;

    workspace.querySelectorAll(
        ".progress-criterion"
    ).forEach(function (card) {
        const code = card.dataset.code;
        const result = readProgressAssessmentMark(card);

        setTextIfExists(
            "progressSupervisorMark_" + code,
            result === null ? "" : result.counted
        );

        if (code === "H") {
            setTextIfExists(
                "progressActivityRaw",
                result === null ? "" : result.raw
            );
        }

        if (result === null) {
            return;
        }

        grandTotal += result.counted;
        ratedCount++;

        let group = null;

        if (["D1", "D2", "D3"].includes(code)) {
            group = groups.D;
        } else if (["E", "F"].includes(code)) {
            group = groups.EF;
        } else if (["G", "H"].includes(code)) {
            group = groups.GH;
        }

        if (group) {
            group.total += result.counted;
            group.count++;
        }
    });

    setTextIfExists(
        "progressSectionD",
        groups.D.count ? groups.D.total : 0
    );

    setTextIfExists(
        "progressSectionEF",
        groups.EF.count ? groups.EF.total : 0
    );

    setTextIfExists(
        "progressSectionGH",
        groups.GH.count ? groups.GH.total : 0
    );

    setTextIfExists(
        "progressSupervisorTotal",
        ratedCount ? grandTotal : 0
    );

    setTextIfExists(
        "progressFinalSupervisorTotal",
        ratedCount ? grandTotal : 0
    );

    const complete = groups.D.count === 3 &&
        groups.EF.count === 2 &&
        groups.GH.count === 2;

    const recommendation = grandTotal >= 84 ? 'Pass With Distinction'
        : grandTotal >= 75 ? 'Pass With Commendation'
            : grandTotal >= 70 ? 'Pass With Merit'
                : grandTotal >= 65 ? 'Good Pass'
                    : grandTotal >= 60 ? 'Pass'
                        : 'Fail';

    const standing = grandTotal >= 65 ? 'KB · Good Standing'
        : grandTotal >= 60 ? 'KS · Conditional Standing'
            : 'KG · Fail Standing';

    const color = grandTotal >= 65 ? 'rec-pass'
        : grandTotal >= 60 ? 'rec-correction'
            : 'rec-fail';

    for (const [id, label, statusClass] of [
        ['progressRecommendation', recommendation, grandTotal >= 60 ? 'rec-pass' : 'rec-fail'],
        ['progressFinalRecommendation', recommendation, grandTotal >= 60 ? 'rec-pass' : 'rec-fail'],
        ['progressAcademicStanding', standing, color]
    ]) {
        const box = document.getElementById(id);
        if (!box) continue;

        box.textContent = complete ? label : '—';
        box.classList.remove(
            'section-f-recommendation', 'rec-pass', 'rec-correction', 'rec-fail'
        );

        if (complete) {
            box.classList.add('section-f-recommendation', statusClass);
        }
    }
}

/* ========================================
   PROGRESS REPORT — STAMP SHARING

   Reuses existing assessment signature pad.
   Section A is the source.
   Sections C and I display the same stamp.
======================================== */

(function initialiseProgressStampSharing() {
    const workspace = document.querySelector(
        '[data-assessment-kind="progress"]'
    );

    if (!workspace) {
        return;
    }

    const originalSync = window.syncSignatureToSectionF;

    window.syncSignatureToSectionF = function () {
        if (typeof originalSync === "function") {
            originalSync();
        }

        const source = document.getElementById(
            "signaturePad"
        );

        const preview = document.getElementById(
            "progressConsentStamp"
        );

        if (!source || !preview) {
            return;
        }

        const context = preview.getContext("2d");

        context.clearRect(
            0,
            0,
            preview.width,
            preview.height
        );

        context.drawImage(
            source,
            0,
            0,
            preview.width,
            preview.height
        );
    };

    window.addEventListener("load", function () {
        const preview = document.getElementById(
            "progressConsentStamp"
        );

        if (preview) {
            const bounds = preview.getBoundingClientRect();

            preview.width = Math.max(
                1,
                Math.round(bounds.width)
            );

            preview.height = Math.max(
                1,
                Math.round(bounds.height)
            );
        }

        window.syncSignatureToSectionF();
    });
})();

function clearProgressStamp() {
    const workspace = document.querySelector(
        '[data-assessment-kind="progress"]'
    );

    if (workspace?.dataset.userRole !== "supervisor") {
        return;
    }

    const source = document.getElementById(
        "signaturePad"
    );

    if (!source) {
        return;
    }

    delete source.dataset.drawingLocked;

    source.getContext("2d").clearRect(
        0,
        0,
        source.width,
        source.height
    );

    const input = document.getElementById(
        "progressStampInput"
    );

    if (input) {
        input.value = "";
    }

    syncSignatureToSectionF();
}

function selectProgressStamp(input) {
    const workspace = document.querySelector(
        '[data-assessment-kind="progress"]'
    );

    if (workspace?.dataset.userRole !== "supervisor") {
        return;
    }

    const file = input.files?.[0];

    if (!file) {
        return;
    }

    if (!["image/png", "image/jpeg"].includes(file.type)) {
        showPrimeToast(
            "Please select a PNG or JPG image.",
            "warning"
        );

        input.value = "";
        return;
    }

    if (file.size > 5 * 1024 * 1024) {
        showPrimeToast(
            "Please select an image smaller than 5 MB.",
            "warning"
        );

        input.value = "";
        return;
    }

    const reader = new FileReader();

    reader.onload = function () {
        drawImageToCanvas(
            "signaturePad",
            reader.result
        );
    };

    reader.onerror = function () {
        showPrimeToast(
            "Unable to read the selected image.",
            "warning"
        );
    };

    reader.readAsDataURL(file);
}

/* ========================================
   PROGRESS REPORT — PDF PREVIEW
======================================== */

function previewProgressEvidence(input) {
    const file = input.files?.[0];

    const container = input.closest(
        ".signature-action-row"
    );

    const link = container?.querySelector(
        "[data-progress-evidence-link]"
    );

    if (!link) {
        return;
    }

    if (link.dataset.objectUrl) {
        URL.revokeObjectURL(
            link.dataset.objectUrl
        );

        delete link.dataset.objectUrl;
    }

    link.hidden = true;
    link.removeAttribute("href");

    if (!file) {
        return;
    }

    if (
        file.type !== "application/pdf" &&
        !file.name.toLowerCase().endsWith(".pdf")
    ) {
        input.value = "";

        showPrimeToast(
            "Please select a PDF file.",
            "warning"
        );

        return;
    }

    const url = URL.createObjectURL(file);

    link.href = url;
    link.dataset.objectUrl = url;
    link.hidden = false;
    showPrimeToast('PDF selected.');
}
function getProgressEvidenceUrl(link) {
    const report = link.closest('[data-assessment-kind="progress"]');
    const card = link.closest('.progress-criterion');

    if (!report?.dataset.studentId || !report.dataset.semesterKey || !card?.dataset.code) {
        return null;
    }

    const params = new URLSearchParams({
        assessment: 'progress',
        student_id: report.dataset.studentId,
        semester_key: report.dataset.semesterKey,
        criterion_code: card.dataset.code
    });

    return `assessment_attachment.php?${params}`;
}

async function previewProgressEvidence(input) {
    const file = input.files?.[0];
    const link = input.closest('.progress-evidence-actions')
        ?.querySelector('[data-progress-evidence-link]');
    if (!file || !link) return;

    const viewUrl = getProgressEvidenceUrl(link);
    if (!viewUrl) {
        showPrimeToast('Please select a semester and refresh the page.', 'warning');
        return;
    }

    const report = input.closest('[data-assessment-kind="progress"]');
    const params = new URL(viewUrl, window.location.href).searchParams;
    const data = new FormData();

    for (const key of ['student_id', 'semester_key', 'criterion_code']) {
        data.append(key, params.get(key));
    }

    data.append('csrf_token', report.dataset.csrf);
    data.append('attachment', file);

    input.disabled = true;
    showPrimeToast('Uploading PDF…', 'info');

    try {
        const response = await fetch('assessment_attachment.php?assessment=progress', {
            method: 'POST',
            body: data
        });
        const result = await response.json().catch(() => null);

        if (!response.ok || !result?.success) {
            throw new Error(result?.message || 'PDF upload failed.');
        }

        link.href = viewUrl;
        link.hidden = false;
        showPrimeToast('PDF uploaded successfully.');
    } catch (error) {
        showPrimeToast(error.message || 'PDF upload failed.', 'warning');
    } finally {
        input.disabled = false;
        input.value = '';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-progress-evidence-link]').forEach(async link => {
        const viewUrl = getProgressEvidenceUrl(link);
        if (!viewUrl) return;

        try {
            const response = await fetch(viewUrl, { method: 'HEAD' });
            if (response.ok && !link.hasAttribute('href')) {
                link.href = viewUrl;
                link.hidden = false;
            }
        } catch {
            // Keep the link hidden until the server confirms the PDF is available.
        }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const report = document.querySelector(
        '[data-assessment-kind="progress"][data-user-role="student"]'
    );
    const submitButton = document.getElementById('progressSubmitButton');

    if (!report || !submitButton || !report.dataset.semesterKey) {
        return;
    }

    let saveTimer;
    let requests = Promise.resolve();

    function saveProgress(action) {
        const criteria = {};

        report.querySelectorAll('.progress-criterion').forEach(card => {
            const code = card.dataset.code;
            const selected = card.querySelector(
                'input[type="radio"][name^="progress_student_"]:checked'
            );
            const fields = { choice: selected?.dataset.choice ?? null };

            if (card.dataset.type === 'activity') {
                fields.freq = Array.from(
                    card.querySelectorAll('.progress-frequency[data-role="student"]'),
                    input => input.value
                );
            }

            if (card.dataset.type === 'objective') {
                fields.text = document.getElementById(`progressObjective_${code}`).value;
                fields.brief = document.getElementById(`progressObjectiveRemark_${code}`).value;
            }

            criteria[code] = fields;
        });

        requests = requests.then(async () => {

            try {
                const response = await fetch('progress_report_api.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action,
                        csrf_token: report.dataset.csrf,
                        student_id: report.dataset.studentId,
                        semester_key: report.dataset.semesterKey,
                        criteria
                    })
                });
                const result = await response.json();

                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Unable to save the report.');
                }

                showPrimeToast(action === 'save' ? 'Changes saved.' : result.message);
            } catch (error) {
                showPrimeToast(error.message, 'warning');
            }
        });

        return requests;
    }

    report.addEventListener('input', event => {
        if (!event.target.matches(
            'input[type="radio"][name^="progress_student_"], ' +
            '.progress-frequency[data-role="student"], ' +
            'textarea[id^="progressObjective_"], textarea[id^="progressObjectiveRemark_"]'
        )) {
            return;
        }

        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => saveProgress('save'), 800);
    });

    submitButton.addEventListener('click', async () => {
        clearTimeout(saveTimer);
        submitButton.disabled = true;
        await saveProgress('submit');
        submitButton.disabled = false;
    });
});
