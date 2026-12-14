(() => {
    const page = document.querySelector('[data-assessment-kind="progress"]');
    if (!page) return;
    const { userRole, csrf, studentId, semesterKey, canEditProgress } = page.dataset;
    const criteria = [...page.querySelectorAll('.progress-criterion')];
    const submit = document.getElementById('progressSubmitButton');
    const identity = { student_id: studentId, semester_key: semesterKey };
    const value = id => document.getElementById(id)?.value ?? null;
    const notify = (message, type) => window.showPrimeToast?.(message, type);

    async function readResponse(response) {
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Unable to save. Please try again.');
        }
        return result;
    }

    let timer;
    let pendingSave = Promise.resolve();
    const pendingUploads = new Map();

    function save(action) {
        const answers = Object.fromEntries(criteria.map(card => {
            const { code, type } = card.dataset;
            const choice = card.querySelector(
                `input[name="progress_${userRole}_${code}"]:checked`
            );
            return [code, {
                choice: choice ? Number(choice.dataset.choice) : null,
                freq: type === 'activity'
                    ? [...card.querySelectorAll(`.progress-frequency[data-role="${userRole}"]`)].map(input => input.value)
                    : null,
                text: value(`progressObjective_${code}`),
                remark: value(`progressSupervisorRemark_${code}`),
                objective_brief: value(`progressObjectiveRemark_${code}`)
            }];
        }));
        const payload = {
            ...identity,
            action,
            csrf_token: csrf,
            criteria: answers,
            brief_comment: value('progressBriefComment')
        };
        pendingSave = pendingSave.catch(() => { }).then(async () => {
            const response = await fetch('progress_report_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const result = await readResponse(response);

            if (action === 'save') {
                notify('Saved successfully.', 'success');
            } else if (action === 'submit') {
                notify(result.message, 'success');
            }
        });
        return pendingSave;
    }

    if (canEditProgress === 'yes') {
        function scheduleSave(event) {
            if (event.target.disabled || !event.target.matches(
                '.progress-criterion textarea, .progress-criterion input[type="radio"], ' +
                '.progress-frequency, #progressBriefComment'
            )) return;
            clearTimeout(timer);
            timer = setTimeout(() => {
                save('save').catch(error => notify(error.message, 'warning'));
            }, 500);
        }
        page.addEventListener('input', scheduleSave);
        page.addEventListener('change', scheduleSave);
        submit?.addEventListener('click', async () => {
            clearTimeout(timer);
            submit.disabled = true;
            try {
                await Promise.all(pendingUploads.values());
                await save('submit');
            } catch (error) {
                notify(error.message, 'warning');
            } finally {
                submit.disabled = false;
            }
        });
    }

    for (const card of criteria) {
        const link = card.querySelector('[data-progress-evidence-link]');
        if (!link) continue;
        const input = card.querySelector('[data-progress-evidence-upload]');
        const deleteButton = card.querySelector('[data-progress-evidence-delete]');
        const params = { ...identity, criterion_code: card.dataset.code };
        const pdfUrl = 'assessment_attachment.php?' + new URLSearchParams({ assessment: 'progress', ...params });
        const showPdf = () => {
            link.href = pdfUrl;
            link.hidden = false;
            if (deleteButton) deleteButton.hidden = false;
        };
        fetch(pdfUrl, { method: 'HEAD', cache: 'no-store' })
            .then(response => { if (response.ok) showPdf(); })
            .catch(() => { });

        deleteButton?.addEventListener('click', async () => {
            if (!input || input.disabled || deleteButton.disabled) return;
            if (!window.confirm('Delete this PDF?')) return;

            const form = new FormData();
            for (const [key, val] of Object.entries(params)) {
                form.set(key, val);
            }
            form.set('csrf_token', csrf);
            form.set('action', 'delete_pdf');

            input.disabled = true;
            deleteButton.disabled = true;

            const request = fetch(pdfUrl, { method: 'POST', body: form })
                .then(readResponse)
                .then(() => {
                    link.hidden = true;
                    link.removeAttribute('href');
                    deleteButton.hidden = true;
                    notify('PDF deleted.', 'success');
                });

            pendingUploads.set(input, request);
            try {
                await request;
            } catch (error) {
                notify(error.message, 'warning');
            } finally {
                pendingUploads.delete(input);
                input.disabled = false;
                deleteButton.disabled = false;
            }
        });

        input?.addEventListener('change', () => {
            const file = input.files?.[0];
            if (!file) return;
            const form = new FormData();
            for (const [key, val] of Object.entries(params)) form.set(key, val);
            form.set('csrf_token', csrf);
            form.set('attachment', file);
            input.disabled = true;
            const upload = fetch(pdfUrl, { method: 'POST', body: form })
                .then(readResponse)
                .then(result => {
                    showPdf();
                    notify(result.message, 'success');
                });
            pendingUploads.set(input, upload);
            upload.catch(error => notify(error.message, 'warning')).finally(() => {
                pendingUploads.delete(input);
                input.value = '';
                input.disabled = false;
            });
        });
    }

    const stamp = document.getElementById('signaturePad');
    const stampInput = document.getElementById('progressStampInput');
    const clearStamp = document.getElementById('progressClearStamp');

    if (stamp && page.dataset.canReadSupervisorReport === 'yes') {
        const endpoint = 'assessment_attachment.php?' + new URLSearchParams({
            assessment: 'progress', kind: 'signature', ...identity
        });
        let drawing = false;
        let changed = false;
        let savedImage = null;
        let stampQueue = Promise.resolve();

        function paintStamp() {
            const context = stamp.getContext('2d');
            context.clearRect(0, 0, stamp.width, stamp.height);
            if (savedImage) context.drawImage(savedImage, 0, 0, stamp.width, stamp.height);
            window.syncSignatureToSectionF?.();
        }

        function loadStamp(blob) {
            return new Promise((resolve, reject) => {
                const image = new Image();
                const url = URL.createObjectURL(blob);
                image.onload = () => {
                    URL.revokeObjectURL(url);
                    resolve(image);
                };
                image.onerror = () => {
                    URL.revokeObjectURL(url);
                    reject(new Error('Unable to load the signature image.'));
                };
                image.src = url;
            });
        }

        function persistStamp(file, clear = false) {
            const form = new FormData();
            for (const [key, val] of Object.entries(identity)) form.set(key, val);
            form.set('csrf_token', csrf);
            if (clear) form.set('action', 'clear');
            else form.set('attachment', file, file.name || 'signature.png');

            stampQueue = stampQueue.catch(() => { }).then(async () => {
                await readResponse(await fetch(endpoint, { method: 'POST', body: form }));

                notify(
                    clear ? 'Signature cleared successfully.' : 'Saved successfully.',
                    'success'
                );
            });
            const request = stampQueue;
            pendingUploads.set(stamp, request);
            request.catch(error => notify(error.message, 'warning')).finally(() => {
                if (pendingUploads.get(stamp) === request) pendingUploads.delete(stamp);
            });
            return request;
        }

        async function restoreStamp() {
            stamp.dataset.drawingLocked = 'true';
            if (stampInput && clearStamp) stampInput.disabled = clearStamp.disabled = true;
            try {
                const response = await fetch(endpoint, { cache: 'no-store' });
                if (response.status !== 404) {
                    if (!response.ok) await readResponse(response);
                    savedImage = await loadStamp(await response.blob());
                    paintStamp();
                }
            } catch (error) {
                notify(error.message, 'warning');
            } finally {
                stamp.dataset.drawingLocked = !stampInput || savedImage ? 'true' : 'false';
                if (stampInput && clearStamp) stampInput.disabled = clearStamp.disabled = false;
            }
        }
        if (document.readyState === 'complete') restoreStamp();
        else window.addEventListener('load', restoreStamp, { once: true });
        window.addEventListener('resize', () => {
            if (savedImage) paintStamp();
        });

        if (!stampInput || !clearStamp) return;

        stamp.addEventListener('pointerdown', () => {
            drawing = stamp.dataset.drawingLocked !== 'true';
            changed = false;
        });
        stamp.addEventListener('pointermove', () => {
            if (drawing) changed = true;
        });

        function saveDrawing() {
            if (!drawing) return;
            drawing = false;
            if (!changed) return;
            // Snapshot immediately so rapid strokes are saved in order.
            const dataUrl = stamp.toDataURL('image/png');
            const bytes = Uint8Array.from(atob(dataUrl.split(',')[1]), char => char.charCodeAt(0));
            const blob = new Blob([bytes], { type: 'image/png' });
            persistStamp(blob).catch(() => { });
            loadStamp(blob).then(image => {
                if (!drawing && stamp.toDataURL('image/png') === dataUrl) savedImage = image;
            }).catch(() => { });
        }
        for (const event of ['pointerup', 'pointerleave', 'pointercancel']) {
            stamp.addEventListener(event, saveDrawing);
        }

        async function changeStamp(file, clear) {
            const previousLock = stamp.dataset.drawingLocked;
            stamp.dataset.drawingLocked = 'true';
            stampInput.disabled = clearStamp.disabled = true;
            try {
                const image = clear ? null : await loadStamp(file);
                await persistStamp(file, clear);
                savedImage = image;
                paintStamp();
                stamp.dataset.drawingLocked = clear ? 'false' : 'true';
            } catch (error) {
                stamp.dataset.drawingLocked = previousLock;
                notify(error.message, 'warning');
            } finally {
                stampInput.value = '';
                stampInput.disabled = clearStamp.disabled = false;
            }
        }

        stampInput.addEventListener('change', () => {
            const file = stampInput.files?.[0];
            if (!file) return;
            if (!['image/png', 'image/jpeg'].includes(file.type) || file.size > 5 * 1024 * 1024) {
                notify('Select a PNG or JPG up to 5 MB.', 'warning');
                stampInput.value = '';
                return;
            }
            changeStamp(file, false);
        });
        clearStamp.addEventListener('click', () => changeStamp(null, true));
    }

    window.calculateMarks?.();
})();
