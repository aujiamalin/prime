<?php
// Examiner Information page. Shows examiner profiles, assignments, and CV links.
session_start();

if (
    !isset($_SESSION['user_logged_in']) ||
    $_SESSION['user_logged_in'] !== true
) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';
// Use the current physical table for external account management.
$externalAccountTable = primeStaffMigrationIsActive()
    ? 'external_examiner'
    : 'Examiner';

$user_role = (string) ($_SESSION['user_role'] ?? '');
$session_id = (string) ($_SESSION['user_id'] ?? '');

$isAdmin = $user_role === 'admin';
$isExaminer = ($user_role === 'examiner');
$designationError = '';
$designationInput = '';

if ($isExaminer && $session_id !== '') {
    $_SESSION['examiner_designation_csrf'] ??= bin2hex(random_bytes(32));
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['profile_action'] ?? '') === 'update_designation'
) {
    $token = $_POST['designation_csrf'] ?? '';

    if (
        !$isExaminer
        || $session_id === ''
        || !is_string($token)
        || !hash_equals($_SESSION['examiner_designation_csrf'], $token)
    ) {
        http_response_code(403);
        exit('You cannot update this designation.');
    }

    $submitted = $_POST['designation'] ?? '';
    $designationInput = is_string($submitted) ? trim($submitted) : '';

    if (!preg_match('/\A[^\r\n]{1,50}\z/u', $designationInput)) {
        $designationError = 'Enter a designation of up to 50 characters.';
    } else {
        try {
            $stmt = $conn->prepare(
                primeExaminerWriteSql(
                    $session_id,
                    'UPDATE Examiner SET designation = ? WHERE examiner_id = ?'
                )
            );
            $stmt->bind_param('ss', $designationInput, $session_id);

            if (!$stmt->execute()) {
                throw new RuntimeException('Designation update failed.');
            }

            $stmt->close();
            header('Location: examiner_info.php?cv=designation-saved', true, 303);
            exit;
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
            $designationError = 'Unable to save the designation. Please try again.';
        }
    }
}

function examinerEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// External examiner management: Admin only.
$externalView = $isAdmin && (($_GET['view'] ?? '') === 'external');
$externalError = '';
$externalRows = [];
$externalEdit = null;
$externalForm = ['examiner_name' => '', 'designation' => '', 'affiliation' => '', 'email_address' => ''];
$externalMode = 'list';
if ($isAdmin) {
    if (empty($_SESSION['external_examiner_csrf'])) {
        $_SESSION['external_examiner_csrf'] = bin2hex(random_bytes(32));
    }
    if ($externalView) {
        $externalMode = (string) ($_GET['mode'] ?? 'list');
        if (!in_array($externalMode, ['list', 'add', 'edit'], true))
            $externalMode = 'list';
        $editId = (string) ($_GET['id'] ?? '');
        if ($externalMode === 'edit') {
            $stmt = $conn->prepare("SELECT examiner_id, examiner_name, designation, affiliation, email_address FROM Examiner WHERE examiner_id LIKE 'EX%' AND examiner_id = ? LIMIT 1");
            $stmt->bind_param('s', $editId);
            $stmt->execute();
            $externalEdit = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$externalEdit) {
                $externalMode = 'list';
                $externalError = 'External examiner not found.';
            } else
                $externalForm = array_intersect_key($externalEdit, $externalForm);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $action = (string) ($_POST['external_action'] ?? '');
            $token = $_POST['csrf_token'] ?? '';
            if (!is_string($token) || !hash_equals($_SESSION['external_examiner_csrf'], $token)) {
                $externalError = 'Session expired. Refresh and try again.';
            } elseif (!in_array($action, ['add', 'edit', 'delete'], true)) {
                $externalError = 'Invalid action.';
            } else {
                try {
                    if ($action === 'add' || $action === 'edit') {
                        foreach ($externalForm as $key => $_) {
                            $value = $_POST[$key] ?? '';
                            $value = is_string($value) ? trim($value) : '';

                            if (in_array($key, ['examiner_name', 'designation', 'affiliation'], true)) {
                                $value = function_exists('mb_strtoupper')
                                    ? mb_strtoupper($value, 'UTF-8')
                                    : strtoupper($value);
                            }

                            $externalForm[$key] = $value;
                        }
                        $max = ['examiner_name' => 100, 'designation' => 50, 'affiliation' => 100, 'email_address' => 100];
                        foreach ($externalForm as $key => $value) {
                            if ($value === '' || strlen($value) > $max[$key])
                                throw new InvalidArgumentException('Please complete all fields within their length limits.');
                        }
                        if (!filter_var($externalForm['email_address'], FILTER_VALIDATE_EMAIL))
                            throw new InvalidArgumentException('Enter a valid email address.');
                        $id = (string) ($_POST['examiner_id'] ?? '');
                        $stmt = $conn->prepare('SELECT examiner_id FROM Examiner WHERE LOWER(email_address) = LOWER(?) AND examiner_id <> ? LIMIT 1');
                        $stmt->bind_param('ss', $externalForm['email_address'], $id);
                        $stmt->execute();
                        $duplicate = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if ($duplicate)
                            throw new InvalidArgumentException('This email address is already used by another examiner.');
                        if ($action === 'edit') {
                            $stmt = $conn->prepare(
                                "UPDATE `$externalAccountTable`
     SET examiner_name = ?,
         designation = ?,
         affiliation = ?,
         email_address = ?
     WHERE examiner_id = ?
       AND examiner_id LIKE 'EX%'"
                            );
                            $stmt->bind_param('sssss', $externalForm['examiner_name'], $externalForm['designation'], $externalForm['affiliation'], $externalForm['email_address'], $id);
                            $stmt->execute();
                            $stmt->close();
                            header('Location: examiner_info.php?view=external&saved=edit', true, 303);
                            exit;
                        }
                        // Serialize EX ID allocation without changing the existing schema.
                        $lock = $conn->query("SELECT GET_LOCK('prime_external_examiner_id', 10) AS acquired")->fetch_assoc();
                        if ((int) ($lock['acquired'] ?? 0) !== 1)
                            throw new RuntimeException('Unable to allocate examiner ID.');
                        try {
                            $row = $conn->query("SELECT MAX(CAST(SUBSTRING(examiner_id, 7) AS UNSIGNED)) AS last_sequence FROM Examiner WHERE examiner_id REGEXP '^EX2600[0-9]+$'")->fetch_assoc();
                            $next = max(10, (int) ($row['last_sequence'] ?? 0)) + 1;
                            $newId = 'EX2600' . str_pad((string) $next, 2, '0', STR_PAD_LEFT);
                            $stmt = $conn->prepare(
                                "INSERT INTO `$externalAccountTable`
        (
            examiner_id,
            examiner_password,
            examiner_name,
            email_address,
            designation,
            affiliation
        )
     VALUES (?, NULL, ?, ?, ?, ?)"
                            );
                            $stmt->bind_param('sssss', $newId, $externalForm['examiner_name'], $externalForm['email_address'], $externalForm['designation'], $externalForm['affiliation']);
                            $stmt->execute();
                            $stmt->close();
                        } finally {
                            $conn->query("SELECT RELEASE_LOCK('prime_external_examiner_id')");
                        }
                        header('Location: examiner_info.php?view=external&saved=add', true, 303);
                        exit;
                    }
                    // Do not delete examiners referenced by student assignments.
                    $id = (string) ($_POST['examiner_id'] ?? '');
                    if (strncmp($id, 'EX', 2) !== 0)
                        throw new InvalidArgumentException('Only external examiners can be deleted.');
                    $conn->begin_transaction();
                    try {
                        $stmt = $conn->prepare(
                            "SELECT examiner_id
     FROM `$externalAccountTable`
     WHERE examiner_id = ?
       AND examiner_id LIKE 'EX%'
     FOR UPDATE"
                        );
                        $stmt->bind_param('s', $id);
                        $stmt->execute();
                        $exists = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if (!$exists)
                            throw new InvalidArgumentException('External examiner not found.');
                        $stmt = $conn->prepare('SELECT 1 FROM examiner_assignment WHERE examiner_id = ? LIMIT 1');
                        $stmt->bind_param('s', $id);
                        $stmt->execute();
                        $assigned = (bool) $stmt->get_result()->fetch_row();
                        $stmt->close();
                        if ($assigned)
                            throw new InvalidArgumentException('Cannot delete: this examiner has student assignments.');
                        $stmt = $conn->prepare(
                            "DELETE FROM `$externalAccountTable`
     WHERE examiner_id = ?
       AND examiner_id LIKE 'EX%'"
                        );
                        $stmt->bind_param('s', $id);
                        $stmt->execute();
                        $stmt->close();
                        $conn->commit();
                    } catch (Throwable $e) {
                        $conn->rollback();
                        throw $e;
                    }
                    header('Location: examiner_info.php?view=external&saved=delete', true, 303);
                    exit;
                } catch (InvalidArgumentException $e) {
                    $externalError = $e->getMessage();
                    if ($action !== 'delete')
                        $externalMode = $action;
                } catch (Throwable $e) {
                    error_log('External examiner management: ' . $e->getMessage());
                    $externalError = 'Unable to save. Check existing relationships or server logs.';
                    if ($action !== 'delete')
                        $externalMode = $action;
                }
            }
        }
        $externalRows = $conn->query("SELECT examiner_id, examiner_name, designation, affiliation, email_address, examiner_password FROM Examiner WHERE examiner_id LIKE 'EX%' ORDER BY examiner_name, examiner_id")->fetch_all(MYSQLI_ASSOC);
    }
}

$allExaminers = [];
$displayExaminers = [];
$selectedExaminerId = '';
$selectedExaminerLabel = '';

/* ========================================
   ADMIN: SELECT ANY EXAMINER
======================================== */

if ($isAdmin) {
    $result = $conn->query(
        'SELECT examiner_id, examiner_name
         FROM Examiner
         ORDER BY examiner_name, examiner_id'
    );

    while ($row = $result->fetch_assoc()) {
        $allExaminers[(string) $row['examiner_id']] = $row;
    }

    $requestedId = $_GET['examiner_id'] ?? '';
    $rememberedId = $_SESSION['selected_examiner_id'] ?? '';

    if (
        is_string($requestedId) &&
        isset($allExaminers[$requestedId])
    ) {
        $selectedExaminerId = $requestedId;

    } elseif (
        is_string($rememberedId) &&
        isset($allExaminers[$rememberedId])
    ) {
        $selectedExaminerId = $rememberedId;

    } else {
        $selectedExaminerId = (string) (
            array_key_first($allExaminers) ?? ''
        );
    }

    if ($selectedExaminerId !== '') {
        $_SESSION['selected_examiner_id'] = $selectedExaminerId;

        $selectedExaminerLabel =
            $allExaminers[$selectedExaminerId]['examiner_name']
            . ' (' . $selectedExaminerId . ')';

        $examiner = getMyExaminerInfo($selectedExaminerId);

        if ($examiner) {
            $displayExaminers[] = $examiner;
        }
    }

    /* ========================================
       EXAMINER: OWN PROFILE ONLY
    ======================================== */

} elseif ($isExaminer) {
    // Ignore examiner_id/student_id supplied through the URL.
    $examiner = getMyExaminerInfo($session_id);

    if ($examiner) {
        $displayExaminers[] = $examiner;
    }

    /* ========================================
       STUDENT / SUPERVISOR / CHAIRPERSON
    ======================================== */

} elseif (
    in_array(
        $user_role,
        ['student', 'supervisor', 'chair', 'chairperson'],
        true
    )
) {
    $studentList = getStudentsByRole(
        $user_role,
        $session_id
    );

    $selectedStudentId = '';

    if ($user_role === 'student') {
        // Student always sees their own assignments.
        $selectedStudentId = isset($studentList[$session_id])
            ? $session_id
            : '';

    } else {
        // Preserve existing access to assigned students.
        $requestedStudentId = $_GET['student_id'] ?? '';

        if (
            is_string($requestedStudentId) &&
            isset($studentList[$requestedStudentId])
        ) {
            $selectedStudentId = $requestedStudentId;
        } else {
            $selectedStudentId = (string) (
                array_key_first($studentList) ?? ''
            );
        }
    }

    $availableAssessments = [];
    $selectedAssessment = '';

    if ($selectedStudentId !== '') {
        $assessmentName = 'Proposal Defense';

        $stmt = $conn->prepare(
            "SELECT attempt_no, chair_details
         FROM assessment_approvals
         WHERE student_id = ?
           AND assessment_type = ?
           AND admin_status IN ('approved', 'returned')
         ORDER BY attempt_no DESC"
        );

        $stmt->bind_param(
            'ss',
            $selectedStudentId,
            $assessmentName
        );

        $stmt->execute();
        $reviewedAttempts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        foreach ($reviewedAttempts as $review) {
            $attemptNo = (int) $review['attempt_no'];

            $details = json_decode(
                (string) ($review['chair_details'] ?? ''),
                true
            );

            $savedExaminers = [];

            foreach (
                $details['_frozen']['identities']['Examiner'] ?? []
                as $savedExaminer
            ) {
                $savedExaminers[
                    (string) $savedExaminer['examiner_id']
                ] = $savedExaminer;
            }

            foreach (
                getExaminersByStudent(
                    $selectedStudentId,
                    $assessmentName,
                    $attemptNo
                ) as $examiner
            ) {
                $examinerId = (string) $examiner['examiner_id'];

                // Same examiner appears once.
                // Use information from their latest reviewed attempt.
                if (
                    isset(
                    $availableAssessments[$assessmentName][$examinerId]
                )
                ) {
                    continue;
                }

                if (isset($savedExaminers[$examinerId])) {
                    foreach (
                        [
                            'examiner_name',
                            'designation',
                            'affiliation',
                            'email_address'
                        ] as $field
                    ) {
                        if (
                            array_key_exists(
                                $field,
                                $savedExaminers[$examinerId]
                            )
                        ) {
                            $examiner[$field] =
                                $savedExaminers[$examinerId][$field];
                        }
                    }
                }

                $availableAssessments[$assessmentName][$examinerId] =
                    $examiner;
            }
        }
        if (
            in_array($user_role, ['chair', 'chairperson'], true)
            && isset($availableAssessments['Proposal Defense'])
        ) {
            $chairApproval = assessmentRows(
                $conn,
                "SELECT attempt_no
         FROM assessment_approvals
         WHERE student_id = ?
           AND assessment_type = 'Proposal Defense'
           AND chairperson_id = ?
           AND admin_status = 'approved'
         ORDER BY attempt_no DESC, approval_id DESC
         LIMIT 1",
                [$selectedStudentId, $session_id]
            )[0] ?? null;

            unset($availableAssessments['Proposal Defense']);

            if ($chairApproval !== null) {
                $assignments = assessmentRows(
                    $conn,
                    "SELECT examiner_id
             FROM examiner_assignment
             WHERE student_id = ?
               AND assessment_type = 'Proposal Defense'
               AND attempt_no = ?
             ORDER BY examiner_no",
                    [$selectedStudentId, (int) $chairApproval['attempt_no']]
                );

                foreach ($assignments as $assignment) {
                    $examinerId = (string) $assignment['examiner_id'];
                    $examiner = getMyExaminerInfo($examinerId);

                    if ($examiner) {
                        $availableAssessments['Proposal Defense'][$examinerId] = $examiner;
                    }
                }
            }
        }

        $requestedAssessment = $_GET['assessment'] ?? '';

        $selectedAssessment = (
            is_string($requestedAssessment)
            && isset($availableAssessments[$requestedAssessment])
        )
            ? $requestedAssessment
            : (array_key_first($availableAssessments) ?? '');

        $displayExaminers = array_values(
            $availableAssessments[$selectedAssessment] ?? []
        );
    }

} else {
    http_response_code(403);
    exit('Access denied.');
}
$cvLinks = [];
if (!$isExaminer && !$externalView && $displayExaminers) {
    $selection = $isAdmin
        ? ['examiner_id' => $selectedExaminerId]
        : ['student_id' => $selectedStudentId, 'assessment' => $selectedAssessment];

    $cvBackUrl = 'examiner_info.php?' . http_build_query($selection);
    $cvTarget = $_GET['cv_examiner'] ?? null;
    if ($cvTarget !== null) {
        if (
            $_SERVER['REQUEST_METHOD'] !== 'GET' || !is_string($cvTarget)
            || !in_array($cvTarget, array_map('strval', array_column($displayExaminers, 'examiner_id')), true)
        ) {
            http_response_code(403);
            exit('CV access denied.');
        }

        $authorizedCvExaminerId = $cvTarget;
        require __DIR__ . '/examiner_cv.php';
        exit;
    }

    $loadExaminerCvFieldsOnly = true;
    require __DIR__ . '/examiner_cv.php';
    unset($loadExaminerCvFieldsOnly);

    $stmt = $conn->prepare('SELECT cv_form_data FROM Examiner WHERE examiner_id = ?');
    $cvExaminerId = '';
    $stmt->bind_param('s', $cvExaminerId);
    foreach ($displayExaminers as $listedExaminer) {
        $cvExaminerId = (string) $listedExaminer['examiner_id'];
        $stmt->execute();
        $cvRow = $stmt->get_result()->fetch_assoc();
        $storedCv = json_decode($cvRow['cv_form_data'] ?? '', true);
        if (is_array($storedCv) && examinerCvIsComplete($storedCv)) {
            $cvLinks[$cvExaminerId] = 'examiner_info.php?' . http_build_query(
                $selection + ['cv_examiner' => $cvExaminerId]
            );
        }
    }
    $stmt->close();
} elseif (isset($_GET['cv_examiner'])) {
    http_response_code(403);
    exit('CV access denied.');
}

$examinerCvForm = '';
$hasSavedCv = false;
if ($isExaminer && $displayExaminers) {
    header('Cache-Control: private, no-store');
    $examinerCvForm = (static function ($conn, &$hasSavedCv): string{
        $embeddedCv = true;
        ob_start();
        require __DIR__ . '/examiner_cv.php';
        return ob_get_clean();
    })($conn, $hasSavedCv);
}
?>

<!DOCTYPE html>

<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>PRIME System - Examiner Information</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">

    <link rel="stylesheet" href="assets/examiner.css?v=<?= filemtime(__DIR__ . '/assets/examiner.css') ?>">

    <link rel="stylesheet" href="assets/examiner_cv.css?v=<?= filemtime(__DIR__ . '/assets/examiner_cv.css') ?>">

    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">

</head>

<body>

    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace examiner-workspace">

        <div class="external-page-heading">
            <h1 class="examiner-page-title">Examiner Information</h1>

            <?php if ($isAdmin): ?>
                <?php if ($externalView): ?>
                    <a class="external-back-arrow" href="examiner_info.php" title="Back"
                        aria-label="Back to Examiner Information">
                        <span aria-hidden="true">←</span>
                    </a>
                <?php else: ?>
                    <a class="external-primary-btn" href="examiner_info.php?view=external">
                        <i class="fa-solid fa-plus" aria-hidden="true"></i>
                        Manage Examiners
                    </a>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($externalView): ?>
            <section class="external-management">
                <div class="external-management-header">
                    <div>
                        <h2>External Examiner Management</h2>
                        <p>Manage external examiner profiles and registration status.</p>
                    </div>
                    <?php if ($externalMode === 'list'): ?>
                        <a class="external-primary-btn" href="examiner_info.php?view=external&amp;mode=add">
                            <i class="fa-solid fa-plus" aria-hidden="true"></i>
                            Add Examiner
                        </a>
                    <?php else: ?>
                        <a class="external-secondary-btn" href="examiner_info.php?view=external">
                            Back to List
                        </a>
                    <?php endif; ?>
                </div>
                <?php if ($externalError !== ''): ?>
                    <p class="external-alert" role="alert"><?= examinerEscape($externalError) ?></p><?php endif; ?>
                <?php if (isset($_GET['saved'])): ?>
                    <p class="external-success" role="status">External examiner
                        <?= examinerEscape($_GET['saved'] === 'delete' ? 'deleted' : ($_GET['saved'] === 'edit' ? 'updated' : 'added')) ?>
                        successfully.
                    </p><?php endif; ?>
                <?php if ($externalMode === 'add' || $externalMode === 'edit'): ?>
                    <h3><?= $externalMode === 'edit' ? 'Edit External Examiner' : 'Add External Examiner' ?></h3>
                    <!-- External examiner details form. -->
                     <form method="post"
                        action="examiner_info.php?view=external&amp;mode=<?= examinerEscape($externalMode) ?><?= $externalMode === 'edit' ? '&amp;id=' . rawurlencode((string) ($externalEdit['examiner_id'] ?? '')) : '' ?>"
                        class="external-examiner-form">
                        <input type="hidden" name="csrf_token"
                            value="<?= examinerEscape($_SESSION['external_examiner_csrf']) ?>">
                        <input type="hidden" name="external_action" value="<?= examinerEscape($externalMode) ?>">
                        <?php if ($externalMode === 'edit'): ?><input type="hidden" name="examiner_id"
                                value="<?= examinerEscape($externalEdit['examiner_id'] ?? '') ?>"><?php endif; ?>
                        <?php foreach (['examiner_name' => 'Name', 'designation' => 'Designation', 'affiliation' => 'Affiliation', 'email_address' => 'E-mail Address'] as $field => $label): ?>
                            <label><?= examinerEscape($label) ?>
                                <input name="<?= examinerEscape($field) ?>"
                                    type="<?= $field === 'email_address' ? 'email' : 'text' ?>" <?php if ($field !== 'email_address'): ?> oninput="if (!event.isComposing) this.value = this.value.toUpperCase()"
                                    <?php endif; ?> maxlength="<?= $field === 'designation' ? 50 : 100 ?>"
                                    value="<?= examinerEscape($externalForm[$field] ?? '') ?>" required>
                            </label>
                        <?php endforeach; ?>
                        <button type="submit"
                            class="external-primary-btn"><?= $externalMode === 'edit' ? 'Save Changes' : 'Add Examiner' ?></button>
                    </form>
                <?php else: ?>
                    <div class="external-table-wrap">
                        <table class="external-table">
                            <thead>
                                <tr>
                                    <th>Examiner ID</th>
                                    <th>Name</th>
                                    <th>Designation</th>
                                    <th>Affiliation</th>
                                    <th>Email</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($externalRows as $item): ?>
                                    <tr>
                                        <td><?= examinerEscape($item['examiner_id']) ?></td>
                                        <td><?= examinerEscape($item['examiner_name']) ?></td>
                                        <td><?= examinerEscape($item['designation']) ?></td>
                                        <td><?= examinerEscape($item['affiliation']) ?></td>
                                        <td><?= examinerEscape($item['email_address']) ?></td>
                                        <td>
                                            <span class="external-status <?= empty($item['examiner_password'])
                                                ? 'external-status-pending'
                                                : 'external-status-registered' ?>">
                                                <?= empty($item['examiner_password'])
                                                    ? 'Pending Registration'
                                                    : 'Registered' ?>
                                            </span>
                                        </td>
                                        <td class="external-actions">
                                            <a class="external-secondary-btn"
                                                href="examiner_info.php?view=external&amp;mode=edit&amp;id=<?= rawurlencode($item['examiner_id']) ?>">Edit</a>
                                            <form method="post" action="examiner_info.php?view=external"
                                                onsubmit="return confirm('Delete this external examiner? This cannot be undone.');">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?= examinerEscape($_SESSION['external_examiner_csrf']) ?>">
                                                <input type="hidden" name="external_action" value="delete">
                                                <input type="hidden" name="examiner_id"
                                                    value="<?= examinerEscape($item['examiner_id']) ?>">
                                                <button class="external-delete-btn" type="submit">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$externalRows): ?>
                                    <tr>
                                        <td colspan="7">No external examiners added yet.</td>
                                    </tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>

            <!-- ADMIN SEARCH ONLY -->
            <?php if ($isAdmin && $allExaminers): ?>

                <form method="GET" class="examiner-view-select-form student-record-selector">

                    <input type="hidden" name="examiner_id" id="infoSelectedExaminer"
                        value="<?= examinerEscape($selectedExaminerId) ?>">

                    <label for="infoExaminerCombo">
                        Select Examiner:
                    </label>

                    <div class="proposal-combobox" data-target="infoSelectedExaminer">

                        <div class="proposal-combo-control">
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>

                            <input type="text" id="infoExaminerCombo" class="proposal-combo-input"
                                placeholder="Search examiner name or ID..." autocomplete="off" role="combobox"
                                aria-autocomplete="list" aria-expanded="false" aria-controls="infoExaminerOptions"
                                value="<?= examinerEscape($selectedExaminerLabel) ?>">
                        </div>

                        <div class="proposal-combo-list" id="infoExaminerOptions" role="listbox" hidden>

                            <?php $optionNumber = 0; ?>

                            <?php foreach ($allExaminers as $optionId => $option): ?>
                                <?php
                                $optionNumber++;

                                $optionLabel =
                                    $option['examiner_name']
                                    . ' (' . $optionId . ')';
                                ?>

                                <button type="button" class="proposal-combo-option" role="option"
                                    id="infoExaminerOption<?= $optionNumber ?>" data-value="<?= examinerEscape($optionId) ?>"
                                    aria-selected="<?= $selectedExaminerId === (string) $optionId
                                        ? 'true' : 'false' ?>">

                                    <?= examinerEscape($optionLabel) ?>
                                </button>
                            <?php endforeach; ?>

                            <div class="proposal-combo-empty" hidden>
                                No matching examiner found.
                            </div>
                        </div>
                    </div>
                </form>

            <?php endif; ?>

            <?php if (!$isAdmin && !$isExaminer): ?>
                <form method="get" action="examiner_info.php" class="student-record-selector">
                    <?php if ($user_role !== 'student' && !empty($studentList)): ?>
                        <label for="examinerProfileStudent">Select Student</label>
                        <select class="prime-filter-select" id="examinerProfileStudent" name="student_id"
                            onchange="this.form.submit()">
                            <?php foreach ($studentList as $id => $student): ?>
                                <option value="<?= examinerEscape($id) ?>" <?= (string) $id === $selectedStudentId ? 'selected' : '' ?>>
                                    <?= examinerEscape($student['student_name'] ?? $id) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>

                    <?php if (!empty($availableAssessments)): ?>
                        <label for="examinerProfileAssessment">Assessment</label>
                        <select class="prime-filter-select" id="examinerProfileAssessment" name="assessment"
                            onchange="this.form.submit()">
                            <?php foreach (array_keys($availableAssessments) as $name): ?>
                                <option value="<?= examinerEscape($name) ?>" <?= $name === $selectedAssessment ? 'selected' : '' ?>>
                                    <?= examinerEscape($name) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <h2><?= examinerEscape($selectedAssessment) ?></h2>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

            <?php if (!$displayExaminers): ?>

                <p class="examiner-empty">
                    <?= ($isAdmin || $isExaminer)
                        ? 'No examiner information found.'
                        : 'Examiner profiles are not available yet.' ?>
                </p>

            <?php else: ?>

                <div class="examiner-card-list">

                    <?php foreach ($displayExaminers as $examiner): ?>
                        <?php
                        $canManageCv = (
                            $isExaminer &&
                            (string) $examiner['examiner_id'] === $session_id
                        );
                        ?>

                        <section class="examiner-profile-card">

                            <div class="examiner-avatar-frame">
                                <img src="images/user_profile.png" alt="" class="examiner-profile-photo">
                            </div>

                            <div class="examiner-profile-content">

                                <dl class="examiner-profile-details">

                                    <dt>Name</dt>
                                    <dd class="examiner-profile-value">
                                        <?= examinerEscape(
                                            $examiner['examiner_name'] ?? '—'
                                        ) ?>
                                    </dd>

                                    <dt>Designation</dt>
                                    <dd class="examiner-profile-value">
                                        <?php if ($canManageCv): ?>
                                            <details class="examiner-designation-editor" <?= $designationError !== '' ? 'open' : '' ?>>
                                                <summary title="Edit designation">
                                                    <span><?= examinerEscape($examiner['designation'] ?: '—') ?></span>
                                                    <i class="fa-regular fa-pen-to-square" aria-hidden="true"></i>
                                                    <span class="designation-edit-label">Edit designation</span>
                                                </summary>

                                                <form method="post" action="examiner_info.php">
                                                    <input type="hidden" name="profile_action" value="update_designation">
                                                    <input type="hidden" name="designation_csrf"
                                                        value="<?= examinerEscape($_SESSION['examiner_designation_csrf']) ?>">
                                                    <input class="examiner-designation-input" type="text" name="designation"
                                                        aria-label="Designation" value="<?= examinerEscape($designationError !== ''
                                                            ? $designationInput
                                                            : ($examiner['designation'] ?? '')) ?>" maxlength="50"
                                                        required>
                                                    <button class="prime-action-button" type="submit">Save</button>
                                                    <button class="prime-action-button examiner-designation-cancel" type="button"
                                                        onclick="const editor = this.closest('details'); this.form.reset(); editor.open = false; editor.querySelector('summary').focus();">
                                                        Cancel
                                                    </button>
                                                </form>
                                                <?php if ($designationError !== ''): ?>
                                                    <small class="cv-field-error"
                                                        role="alert"><?= examinerEscape($designationError) ?></small>
                                                <?php endif; ?>
                                            </details>
                                        <?php else: ?>
                                            <?= examinerEscape($examiner['designation'] ?: '—') ?>
                                        <?php endif; ?>
                                    </dd>

                                    <dt>Affiliation</dt>
                                    <dd class="examiner-profile-value">
                                        <?= examinerEscape(
                                            $examiner['affiliation'] ?: '—'
                                        ) ?>
                                    </dd>

                                    <dt>E-mail Address</dt>
                                    <dd class="examiner-profile-email">
                                        <?= examinerEscape(
                                            $examiner['email_address'] ?: '—'
                                        ) ?>
                                    </dd>

                                    <dt>CV</dt>
                                    <dd>
                                        <div class="examiner-cv-actions">

                                            <?php
                                            $viewCvUrl = $canManageCv && $hasSavedCv
                                                ? 'examiner_cv.php?view=preview'
                                                : ($cvLinks[(string) $examiner['examiner_id']] ?? '');
                                            ?>
                                            <?php if ($viewCvUrl !== ''): ?>
                                                <a href="<?= examinerEscape($viewCvUrl) ?>" class="cv-document-link">
                                                    <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                                    <span>View CV</span>
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($canManageCv && $hasSavedCv): ?>
                                                <a class="examiner-cv-link cv-edit-link"
                                                    href="examiner_info.php?cv=edit#examiner-cv-form" title="Edit CV"
                                                    aria-label="Edit CV">
                                                    <i class="fa-regular fa-pen-to-square" aria-hidden="true"></i>
                                                </a>
                                            <?php elseif ($canManageCv): ?>
                                                <a href="#examiner-cv-form" class="examiner-cv-link">
                                                    <i class="fa-regular fa-pen-to-square" aria-hidden="true"></i>
                                                    Fill CV
                                                </a>
                                            <?php elseif ($viewCvUrl === ''): ?>
                                                <span class="examiner-muted">-</span>
                                            <?php endif; ?>

                                        </div>
                                    </dd>

                                </dl>
                            </div>

                        </section>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>
        <?php endif; // End external management view ?>

        <?= $examinerCvForm ?>
    </main>

    <?php if (
        $isExaminer && (
            ($_GET['cv'] ?? '') === 'designation-saved'
            || ($hasSavedCv && ($_GET['cv'] ?? '') === 'saved')
        )
    ): ?>
        <div id="cv-saved-toast" class="cv-toast show success" role="status">Submitted successfully.</div>
        <script>
            setTimeout(() => document.getElementById('cv-saved-toast').classList.remove('show'), 3500);
        </script>
    <?php endif; ?>

    <script src="assets/searchable_dropdown.js?v=<?= filemtime(__DIR__ . '/assets/searchable_dropdown.js') ?>"></script>

</body>

</html>