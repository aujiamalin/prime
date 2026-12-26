<?php
// Examiner CV page. Handles the form, autosaved drafts, submission, preview, and printing.
// Define the personal details and table fields used in the CV
function examinerCvFields(): array
{
    $personal = [
        'name' => 'Name',
        'gender' => 'Gender',
        'designation' => 'Designation',
        'nationality' => 'Nationality',
        'university' => 'University',
        'phone' => 'Phone No',
        'email' => 'E-mail',
        'research' => 'Research Area',
        'nec' => 'NEC',
        'h_index' => 'H-index (Scopus)',
    ];

    $supervision = [
        'level' => 'Level',
        'student' => 'Student Name',
        'role' => 'Role (Main Supervisor / Co-supervisor)',
    ];

    $sections = [
        'academic' => [
            'Academic Qualification',
            3,
            [
                'level' => 'Level of Education',
                'program' => 'Program',
                'university' => 'University',
                'year' => 'Year',
            ]
        ],
        'membership' => [
            'Professional Membership / Recognition',
            3,
            [
                'name' => 'Name of Membership / Recognition',
                'level' => 'Level',
                'role' => 'Role',
                'year' => 'Year',
            ]
        ],
        'ongoing' => ['Supervision (On-going)', 5, $supervision],
        'graduated' => ['Supervision (Graduated)', 5, $supervision],
        'publication' => [
            'Publication',
            5,
            [
                'article' => 'Article Title',
                'journal' => 'Journal Title',
                'year' => 'Year',
                'role' => 'Role',
            ]
        ],
    ];

    return [$personal, $sections];
}

function examinerCvIsComplete(array $cv): bool
{
    $photo = $cv['photo'] ?? null;

    if (
        !is_array($photo)
        || !in_array($photo['mime'] ?? '', ['image/jpeg', 'image/png'], true)
        || !is_string($photo['data'] ?? null)
        || $photo['data'] === ''
    ) {
        return false;
    }

    [$personal, $sections] = examinerCvFields();

    foreach (array_keys($personal) as $field) {
        $value = $cv['personal'][$field] ?? null;

        if (!is_string($value) || trim($value) === '') {
            return false;
        }
    }

    foreach ($sections as $key => [, , $columns]) {
        foreach (array_keys($columns) as $field) {
            $value = $cv[$key][0][$field] ?? null;

            if (!is_string($value) || trim($value) === '') {
                return false;
            }
        }
    }

    return true;
}

if (!empty($loadExaminerCvFieldsOnly)) {
    return;
}
$embeddedCv = !empty($embeddedCv);
$readOnlyCv = isset($authorizedCvExaminerId);
if (!$embeddedCv && !$readOnlyCv) {
    session_start();
}

if (($_SESSION['user_logged_in'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}

$isExaminer = ($_SESSION['user_role'] ?? '') === 'examiner';
$id = $readOnlyCv ? $authorizedCvExaminerId : (string) ($_SESSION['user_id'] ?? '');
if ((!$readOnlyCv && !$isExaminer) || $id === '') {
    http_response_code(403);
    exit('Examiner access required.');
}

if (!$embeddedCv) {
    header('Cache-Control: no-store, private');
}
require_once __DIR__ . '/db_data.php';

function cvEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cvFormatValue(string $value, string $field): string
{
    // Preserve the address itself, even though the CV displays it in uppercase.
    if ($field === 'email') {
        return $value;
    }

    return function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
}

$cvDigitsPattern = '[0-9]+|-';

[$personal, $sections] = examinerCvFields();

$minimumRows = ['academic' => 2, 'publication' => 3];

$sectionNotes = [
    'academic' => 'Complete at least 2 academic qualification records.',
    'membership' => '3 recent/active memberships and recognitions (if applicable)',
    'ongoing' => '5 latest supervisions',
    'graduated' => '5 latest supervisions',
    'publication' => 'Complete at least 3 recent and significant publication records (up to 5).',
];

$stmt = $conn->prepare('SELECT examiner_name, designation, affiliation, email_address, cv_form_data FROM Examiner WHERE examiner_id = ?');
$stmt->bind_param('s', $id);
$stmt->execute();
$examiner = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$examiner) {
    http_response_code(404);
    exit('Examiner profile not found.');
}
$profileIdentity = [
    'name' => (string) ($examiner['examiner_name'] ?? ''),
    'designation' => (string) ($examiner['designation'] ?? ''),
];

$saved = json_decode($examiner['cv_form_data'] ?? '', true);
$saved = is_array($saved) ? $saved : [];
$draft = is_array($saved['draft'] ?? null) ? $saved['draft'] : null;
$revision = $saved['revision'] ?? '';
// Identify background draft saves separately from final submissions.
$isDraftSave = !$readOnlyCv && !$embeddedCv && $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['cv_draft'] ?? '') === '1';
$data = $saved;

$_SESSION['examiner_cv_csrf'] ??= bin2hex(random_bytes(32));
// Profile details can be prefilled before the CV form has been submitted.
$hasSavedCv = is_array($saved['academic'][0] ?? null);
if ($embeddedCv && $hasSavedCv && ($_GET['cv'] ?? '') !== 'edit') {
    return;
}

if ($readOnlyCv && !examinerCvIsComplete($saved)) {
    http_response_code(404);
    exit('CV is not available.');
}
$isPreview = $readOnlyCv || (!$embeddedCv && ($_GET['view'] ?? '') === 'preview' && $hasSavedCv);
if (!$embeddedCv && $_SERVER['REQUEST_METHOD'] === 'GET' && !$isPreview) {
    header('Location: examiner_info.php?cv=edit#examiner-cv-form');
    exit;
}

if (!$isPreview && $draft !== null) {
    $data = $draft;
} elseif (!$isPreview && !isset($data['personal'])) {
    $data['personal'] = [
        'name' => $examiner['examiner_name'],
        'designation' => $examiner['designation'],
        'university' => $examiner['affiliation'],
        'email' => $examiner['email_address'],
    ];
}
$data['personal'] = array_replace($data['personal'] ?? [], $profileIdentity);
$identityLimits = ['name' => 100, 'designation' => 50];
foreach ($profileIdentity as $key => $value) {
    if (!$isPreview && ($draft[$key . '_base'] ?? null) === $value) {
        $data['personal'][$key] = $draft['personal'][$key] ?? $value;
    }
}
$savedPhoto = $data['photo'] ?? null;
$photo = $savedPhoto;
$photoSrc = static function ($value): string {
    if (!is_array($value) || !in_array($value['mime'] ?? '', ['image/jpeg', 'image/png'], true)) {
        return '';
    }
    return 'data:' . $value['mime'] . ';base64,' . $value['data'];
};
$error = '';

if (!$readOnlyCv && !$embeddedCv && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['examiner_cv_csrf'], $token)) {
        http_response_code(403);
        exit('Session expired. Reopen the CV form and try again.');
    }

    $isPreview = false;
    $readValue = static function ($value, string $field, bool $required = true) use (&$error, $cvDigitsPattern, $isDraftSave): string {
        $value = is_string($value) ? $value : '';
        $value = $isDraftSave ? $value : trim($value);
        if ($value === '') {
            if (!$isDraftSave && $required && $error === '') {
                $error = 'Fill all fields marked * in Personal Details and Row 1 of each table. Enter - if a required field does not apply.';
            }
            return $value;
        }
        if (!preg_match('/\A.{1,400}\z/us', $value)) {
            $error = $error ?: 'One or more fields exceed the supported length or contain invalid text.';
            return $value;
        }

        if ($isDraftSave) {
            return $value;
        }

        if (
            in_array($field, ['h_index', 'year', 'phone'], true) &&
            !preg_match('/\A(?:' . $cvDigitsPattern . ')\z/', $value)
        ) {
            $error = $error ?: 'Enter digits only.';
            return $value;
        }
        return cvFormatValue($value, $field);
    };

    $data = ['personal' => []];
    $identityBase = [];
    $identityChanges = [];
    foreach ($personal as $key => $label) {
        $value = $_POST['cv']['personal'][$key] ?? '';
        $data['personal'][$key] = $readValue($value, $key);
        if (!isset($identityLimits[$key])) {
            continue;
        }

        $original = $_POST['original_' . $key] ?? null;
        $identityBase[$key] = is_string($original) ? $original : $profileIdentity[$key];
        $submitted = is_string($value) ? trim($value) : '';
        if ($isDraftSave) {
            $data[$key . '_base'] = $identityBase[$key];
        } elseif ($submitted !== trim($identityBase[$key])) {
            if (
                !preg_match('/\A[^\r\n]{1,' . $identityLimits[$key] . '}\z/u', $submitted)
                || ($key === 'name' && $submitted === '-')
            ) {
                $error = $error ?: 'Enter a valid ' . strtolower($label) . ' of up to ' . $identityLimits[$key] . ' characters.';
            }
            $identityChanges[$key] = $submitted;
        }
    }
    foreach ($sections as $key => [, $rowCount, $columns]) {
        for ($row = 0; $row < $rowCount; ++$row) {
            $requiredRow = $row < ($minimumRows[$key] ?? 1);

            foreach ($columns as $field => $label) {
                $value = $readValue(
                    $_POST['cv'][$key][$row][$field] ?? '',
                    $field,
                    $requiredRow
                );

                if (!$isDraftSave && $requiredRow && isset($minimumRows[$key]) && $value === '-') {
                    $error = $error ?: 'Enter actual details for the required ' . $key . ' records.';
                }

                $data[$key][$row][$field] = $value;
            }
        }
    }

    $email = $data['personal']['email'];
    if (!$isDraftSave && $error === '' && $email !== '-' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid e-mail address or -.';
    }

    $upload = $_FILES['cv_photo'] ?? [];
    $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($uploadError !== UPLOAD_ERR_NO_FILE) {
        $tmp = $upload['tmp_name'] ?? '';
        $image = $uploadError === UPLOAD_ERR_OK &&
            is_uploaded_file($tmp) && filesize($tmp) <= 1048576
            ? @getimagesize($tmp)
            : false;

        if (
            !$image || !in_array($image['mime'], ['image/jpeg', 'image/png'], true)
            || $image[0] > 4096 || $image[1] > 4096
        ) {
            $error = 'Upload a JPG or PNG up to 1 MB and 4096 pixels per side.';
        } else {
            $bytes = file_get_contents($tmp);
            if ($bytes === false) {
                $error = 'Unable to read the selected photo.';
            } else {
                $photo = ['mime' => $image['mime'], 'data' => base64_encode($bytes)];
            }
        }
    } elseif (!$isDraftSave && !$photoSrc($photo)) {
        $error = 'Upload a photo before saving your CV.';
    }
    $data['photo'] = $photo;

    $statusCode = 422;
    if ($error === '') {
        $transactionOpen = false;
        try {
            if (!$conn->begin_transaction()) {
                throw new RuntimeException('Unable to start CV save.');
            }
            $transactionOpen = true;

            $stmt = $conn->prepare(
                primeExaminerWriteSql(
                    $id,
                    'SELECT cv_form_data, examiner_name, designation
         FROM Examiner
         WHERE examiner_id = ?
         FOR UPDATE'
                )
            );
            $stmt->bind_param('s', $id);
            if (!$stmt->execute()) {
                throw new RuntimeException('Unable to load CV for saving.');
            }
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                throw new RuntimeException('Examiner record not found.');
            }
            // Keep the existing CV field names for internal staff profiles.
            if (array_key_exists('staff_name', $row)) {
                $row['examiner_name'] = $row['staff_name'];
            }

            $latest = json_decode($row['cv_form_data'] ?? '', true);
            $latest = is_array($latest) ? $latest : [];
            $currentIdentity = [
                'name' => (string) ($row['examiner_name'] ?? ''),
                'designation' => (string) ($row['designation'] ?? ''),
            ];
            $cvChangedElsewhere = ($_POST['cv_revision'] ?? null) !== ($latest['revision'] ?? '');
            $identityConflict = false;
            foreach ($identityChanges as $key => $value) {
                if ($identityBase[$key] !== $currentIdentity[$key] && $value !== $currentIdentity[$key]) {
                    $identityConflict = true;
                    break;
                }
            }
            if ($cvChangedElsewhere || $identityConflict) {
                $conn->rollback();
                $transactionOpen = false;
                $statusCode = 409;
                $error = $identityConflict
                    ? 'Your profile details have changed. Reopen the form to load the latest version.'
                    : 'Your CV was saved in another tab. Reopen the form to load the latest version.';
            } else {
                if ($uploadError === UPLOAD_ERR_NO_FILE && isset($latest['draft']['photo'])) {
                    $data['photo'] = $latest['draft']['photo'];
                }
                if ($isDraftSave) {
                    $latest['draft'] = $data;
                } else {
                    $currentIdentity = array_replace($currentIdentity, $identityChanges);
                    $data['personal'] = array_replace($data['personal'], $currentIdentity);
                    $latest = $data;
                    $latest['revision'] = bin2hex(random_bytes(16));
                }

                $json = json_encode($latest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if ($isDraftSave) {
                    $stmt = $conn->prepare(
                        primeExaminerWriteSql(
                            $id,
                            'UPDATE Examiner SET cv_form_data = ? WHERE examiner_id = ?'
                        )
                    );
                    $stmt->bind_param('ss', $json, $id);
                } else {
                    $stmt = $conn->prepare(
                        primeExaminerWriteSql(
                            $id,
                            'UPDATE Examiner
         SET cv_form_data = ?, examiner_name = ?, designation = ?
         WHERE examiner_id = ?'
                        )
                    );
                    $stmt->bind_param('ssss', $json, $currentIdentity['name'], $currentIdentity['designation'], $id);
                }
                if (!$stmt->execute()) {
                    throw new RuntimeException('Examiner CV update failed.');
                }
                $stmt->close();
                if (!$conn->commit()) {
                    throw new RuntimeException('Unable to commit CV save.');
                }
                $transactionOpen = false;

                if ($isDraftSave) {
                    $statusCode = 200;
                } else {
                    header('Location: examiner_info.php?cv=saved', true, 303);
                    exit;
                }
            }
        } catch (Throwable $exception) {
            if ($transactionOpen) {
                $conn->rollback();
            }
            error_log('Examiner CV save failed: ' . $exception->getMessage());
            $statusCode = 500;
            $error = 'Unable to save your CV. Please try again.';
        }
    }
    if ($isDraftSave) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['message' => $error]);
        exit;
    }
    $photo = $savedPhoto;
}
$photoUrl = $photoSrc($photo);
?>
<?php if (!$embeddedCv): ?>
    <!doctype html>
    <html lang="en">

    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Examiner CV</title>
        <link rel="stylesheet" href="assets/examiner_cv.css?v=<?= filemtime(__DIR__ . '/assets/examiner_cv.css') ?>">
        <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
        <script src="assets/print_touch.js?v=<?= filemtime(__DIR__ . '/assets/print_touch.js') ?>"></script>
    </head>

    <body class="cv-standalone">
        <main class="cv-page">
            <nav class="cv-actions" aria-label="CV actions">
                <a class="cv-button cv-back-button" href="<?= cvEscape($cvBackUrl ?? 'examiner_info.php') ?>" title="Back"
                    aria-label="Back">
                    <span aria-hidden="true">←</span>
                </a>
                <?php if ($isPreview): ?>
                    <button class="cv-button prime-action-button cv-print-button" type="button" onclick="window.print()">
                        Print
                    </button>
                <?php elseif ($hasSavedCv): ?>
                    <a class="cv-button" href="examiner_cv.php?view=preview">View saved CV</a>
                <?php endif; ?>
            </nav>

        <?php endif; ?>

        <article class="cv-document" id="examiner-cv-form">
            <?php if ($error !== ''): ?>
                <p class="cv-error" role="alert"><?= cvEscape($error) ?> If you selected a new photo, select it again.</p>
            <?php endif; ?>
            <?php if (!$isPreview): ?>
                <div class="cv-instructions" id="cv-instructions">
                    <p><strong>How to fill in this CV</strong></p>
                    <ul>
                        <li>Complete all fields marked <span class="cv-required">*</span>.</li>
                        <li>If you have no information to enter in a required text box, type <strong>-</strong> instead of
                            leaving it blank.</li>
                    </ul>
                </div>
                <form method="post" action="examiner_cv.php" accept-charset="UTF-8" enctype="multipart/form-data"
                    aria-describedby="cv-instructions">
                    <input type="hidden" name="csrf" value="<?= cvEscape($_SESSION['examiner_cv_csrf']) ?>">
                    <input type="hidden" name="cv_revision" value="<?= cvEscape($revision) ?>">
                    <?php foreach ($profileIdentity as $key => $value): ?>
                        <input type="hidden" name="original_<?= $key ?>" value="<?= cvEscape($value) ?>">
                    <?php endforeach; ?>
                    <div id="cv-toast" class="cv-toast" role="status" aria-live="polite"></div>
                <?php endif; ?>

                <header class="cv-header">
                    <img class="cv-logo" src="images/logouthm.png" alt="UTHM">
                    <h1>Curriculum Vitae for the Purpose of Appointment as Thesis Examiner</h1>
                    <div class="cv-photo">
                        <div class="cv-photo-frame">
                            <?php if ($photoUrl !== ''): ?>
                                <img src="<?= cvEscape($photoUrl) ?>" alt="Examiner photo">
                            <?php else: ?>
                                <span>No upload photo</span>
                            <?php endif; ?>
                        </div>
                        <?php if (!$isPreview): ?>
                            <label for="cv-photo">Photo <span class="cv-required">*</span></label>
                            <input id="cv-photo" name="cv_photo" type="file" accept="image/jpeg,image/png"
                                aria-describedby="cv-photo-hint" <?= $photoUrl === '' ? 'required' : '' ?>>
                            <small id="cv-photo-hint">Frame: 35 × 35 mm. Upload a JPG or PNG.</small>
                            <script>
                                (() => {
                                    const input = document.getElementById('cv-photo');
                                    const frame = input.closest('.cv-photo').querySelector('.cv-photo-frame');

                                    function showSelectedPhoto() {
                                        const file = input.files[0];
                                        if (!file) return;

                                        const reader = new FileReader();

                                        reader.onload = () => {
                                            const image = new Image();
                                            image.alt = 'Examiner photo';

                                            image.onload = () => {
                                                if (input.files[0] === file) {
                                                    frame.replaceChildren(image);
                                                }
                                            };

                                            image.src = reader.result;
                                        };

                                        reader.readAsDataURL(file);
                                    }

                                    input.addEventListener('change', showSelectedPhoto);
                                })();
                            </script>
                        <?php endif; ?>
                    </div>
                </header>

                <section>
                    <h2>Personal Details</h2>
                    <dl class="cv-details">
                        <?php foreach ($personal as $key => $label): ?>
                            <dt<?= $isPreview ? ' class="cv-detail-label"' : '' ?>>
                                <?php if ($isPreview): ?>
                                    <span><?= cvEscape($label) ?></span>
                                    <span aria-hidden="true">:</span>
                                <?php else: ?>
                                    <label for="cv-<?= $key ?>"><?= cvEscape($label) ?> <span class="cv-required"
                                            aria-hidden="true">*</span></label>
                                <?php endif; ?>
                                </dt>
                                <dd<?= $key === 'email' ? ' class="cv-email-value"' : '' ?>>
                                    <?php if ($isPreview): ?>
                                        <?php $value = $data['personal'][$key] ?? ''; ?>
                                        <?= cvEscape(cvFormatValue($value === '' ? '-' : $value, $key)) ?>
                                    <?php else: ?>
                                        <input id="cv-<?= $key ?>" name="cv[personal][<?= $key ?>]"
                                            type="<?= $key === 'phone' ? 'tel' : 'text' ?>" <?php if (in_array($key, ['h_index', 'phone'], true)): ?> inputmode="numeric" pattern="<?= cvEscape($cvDigitsPattern) ?>"
                                                title="Enter digits only" <?php elseif ($key === 'email'): ?> inputmode="email"
                                                pattern="[^\s@]+@[^\s@]+\.[^\s@]+|-" title="Enter a valid e-mail address or -" <?php endif; ?> maxlength="<?= $identityLimits[$key] ?? 400 ?>"
                                            value="<?= cvEscape($data['personal'][$key] ?? '') ?>" required>
                                        <?php if ($key === 'nec'): ?>
                                            <small>
                                                <a href="https://www2.mqa.gov.my/TVET/2020/document/2025/Kod%20Pendidikan%20Nasional%202020%20%28NEC-2020%29.pdf"
                                                    target="_blank" rel="noopener">
                                                    View NEC-2020 codes and descriptions
                                                </a>
                                            </small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    </dd>
                                <?php endforeach; ?>
                    </dl>
                </section>

                <?php foreach ($sections as $key => [$title, $rowCount, $columns]): ?>
                    <section>
                        <h2><?= cvEscape($title) ?></h2>
                        <?php if (isset($sectionNotes[$key])): ?>
                            <p class="cv-section-note"><?= cvEscape($sectionNotes[$key]) ?></p>
                        <?php endif; ?>
                        <div class="cv-table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th scope="col">No.</th>
                                        <?php foreach ($columns as $label): ?>
                                            <th scope="col"><?= cvEscape($label) ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php for ($row = 0; $row < $rowCount; ++$row): ?>
                                        <?php
                                        $requiredRow = $row < ($isPreview ? 1 : ($minimumRows[$key] ?? 1));
                                        $rowValues = $data[$key][$row] ?? [];
                                        if ($isPreview && !$requiredRow && !array_diff($rowValues, ['', '-'])) {
                                            continue;
                                        }
                                        ?>
                                        <tr>
                                            <th scope="row"><?= $row + 1 ?></th>
                                            <?php foreach ($columns as $field => $label): ?>
                                                <?php $value = $rowValues[$field] ?? ''; ?>
                                                <td>
                                                    <?php if ($isPreview): ?>
                                                        <?= cvEscape(cvFormatValue($requiredRow && $value === '' ? '-' : $value, $field)) ?>
                                                    <?php else: ?>
                                                        <?php if ($requiredRow): ?>
                                                            <span class="cv-required" aria-hidden="true">*</span>
                                                        <?php endif; ?>
                                                        <input type="text" maxlength="400" <?= $requiredRow ? 'required' : '' ?>                 <?php if ($field === 'year'): ?> inputmode="numeric"
                                                                pattern="<?= cvEscape($cvDigitsPattern) ?>" title="Enter digits only" <?php endif; ?>
                                                            aria-label="<?= cvEscape($title . ', row ' . ($row + 1) . ', ' . $label) ?>"
                                                            name="cv[<?= $key ?>][<?= $row ?>][<?= $field ?>]"
                                                            value="<?= cvEscape($value) ?>">
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endfor; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endforeach; ?>

                <?php if (!$isPreview): ?>
                    <div class="cv-actions cv-form-actions">
                        <button class="cv-button prime-action-button" type="submit">Submit</button>
                    </div>
                </form>
                <script>
                    (() => {
                        const toast = document.getElementById('cv-toast');
                        const form = toast.closest('form');
                        const fieldErrors = new WeakMap();
                        let toastTimer;
                        let errorCount = 0;

                        function showToast(message, tone = 'success') {
                            toast.textContent = message;
                            toast.className = 'cv-toast show ' + tone;
                            clearTimeout(toastTimer);
                            toastTimer = setTimeout(() => toast.classList.remove('show'), 3500);
                        }

                        function filterNumericField(field) {
                            const value = field.value;
                            if (value === '-' || field.inputMode !== 'numeric') return;

                            const clean = text => text.replace(/[^0-9]/g, '');
                            const filtered = clean(value);
                            if (filtered === value) return;

                            const caret = field.selectionStart;
                            field.value = filtered;
                            if (caret !== null) {
                                const position = clean(value.slice(0, caret)).length;
                                field.setSelectionRange(position, position);
                            }
                            return true;
                        }

                        function showFieldHint(field, message) {
                            let hint = fieldErrors.get(field);
                            if (message && !hint) {
                                hint = document.createElement('small');
                                hint.className = 'cv-field-error';
                                hint.id = 'cv-field-error-' + (++errorCount);
                                hint.setAttribute('aria-live', 'polite');
                                field.insertAdjacentElement('afterend', hint);
                                field.setAttribute('aria-describedby',
                                    [field.getAttribute('aria-describedby'), hint.id].filter(Boolean).join(' '));
                                fieldErrors.set(field, hint);
                            }
                            if (hint) {
                                hint.textContent = message;
                                hint.hidden = !message;
                            }
                        }

                        function validateField(field) {
                            field.setCustomValidity('');
                            const file = field.type === 'file' ? field.files[0] : null;
                            if (file && (file.size > 1048576 || (file.type && !['image/jpeg', 'image/png'].includes(file.type)))) {
                                field.setCustomValidity('Upload a JPG or PNG up to 1 MB.');
                            }
                            if (field.validity.patternMismatch) {
                                field.setCustomValidity(field.title + '.');
                            }
                            if (field.type !== 'file' && field.required && !field.value.trim()) {
                                field.setCustomValidity('Fill in this field or enter - if it does not apply.');
                            }

                            field.toggleAttribute('aria-invalid', !field.validity.valid);
                            showFieldHint(field, field.validationMessage);
                        }

                        let timer;
                        let saving = false;
                        let submitting = false;
                        let changed = 0;
                        let saved = 0;

                        async function saveDraft() {
                            if (saving || submitting || saved === changed) return;

                            saving = true;
                            const version = changed;
                            const payload = new FormData(form);
                            payload.set('cv_draft', '1');

                            try {
                                const response = await fetch(form.action, {
                                    method: 'POST',
                                    body: payload,
                                    credentials: 'same-origin'
                                });
                                if (response.redirected || response.status === 403) {
                                    throw new Error('Session expired. Your latest changes were not saved.');
                                }
                                const result = await response.json();
                                if (!response.ok) {
                                    throw new Error(result.message || 'Draft could not be saved.');
                                }
                                saved = version;
                                const invalidEntry = Array.from(form.elements).some(field =>
                                    field.value && field.willValidate && !field.validity.valid
                                );
                                if (saved === changed && !invalidEntry && !form.querySelector('.cv-field-error:not([hidden])')) {
                                    showToast('Draft saved successfully.');
                                }
                            } catch (error) {
                                showToast(error instanceof TypeError
                                    ? 'Connection lost. Your latest changes have not been saved.'
                                    : error.message, 'warning');
                            } finally {
                                saving = false;
                                if (changed !== version && !submitting) scheduleDraft();
                            }
                        }

                        function scheduleDraft() {
                            clearTimeout(timer);
                            timer = setTimeout(saveDraft, 800);
                        }

                        function markChanged() {
                            changed++;
                            scheduleDraft();
                        }

                        form.querySelectorAll('input[inputmode="numeric"]').forEach(filterNumericField);

                        form.addEventListener('input', event => {
                            const field = event.target;
                            if (field.type === 'file') return;
                            const filtered = filterNumericField(field);
                            if (fieldErrors.has(field)) validateField(field);
                            if (filtered) showFieldHint(field, 'Enter digits only.');
                            markChanged();
                        });
                        form.addEventListener('focusout', event => {
                            if (event.target.matches('input:not([type="hidden"])')) {
                                validateField(event.target);
                            }
                        });
                        form.addEventListener('invalid', event => {
                            event.preventDefault();
                            validateField(event.target);
                            if (event.target === form.querySelector('input:invalid')) event.target.focus();
                        }, true);
                        form.addEventListener('submit', () => {
                            submitting = true;
                            clearTimeout(timer);
                        });
                        window.addEventListener('online', saveDraft);
                        window.addEventListener('beforeunload', event => {
                            if (!submitting && saved !== changed) {
                                event.preventDefault();
                                event.returnValue = '';
                            }
                        });
                    })();
                </script>
            <?php endif; ?>
        </article>
        <?php if (!$embeddedCv): ?>
        </main>
    </body>

    </html>
<?php endif; ?>