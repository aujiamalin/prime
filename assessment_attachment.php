<?php
// ASSESSMENT AND PROGRESS REPORT: ATTACHMENTS
// Handles access to evidence PDFs, signatures and stamps.
ob_start();
session_start();
// Progress Report evidence and signatures are handled by semester.
if (($_GET['assessment'] ?? '') === 'progress') {
    date_default_timezone_set('Asia/Kuala_Lumpur');
    function progressAttachmentError(int $status, string $message): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        progressAttachmentError(405, 'Invalid request.');
    }
    $role = $_SESSION['user_role'] ?? '';
    $userId = (string) ($_SESSION['user_id'] ?? '');
    $isAdmin = $role === 'admin';
    $isChair = in_array($role, ['chair', 'chairperson'], true);

    if (
        empty($_SESSION['user_logged_in'])
        || $userId === ''
        || (
            !in_array($role, ['student', 'supervisor'], true)
            && !(($isAdmin || $isChair) && $method !== 'POST')
        )
    ) {
        progressAttachmentError(403, 'You cannot access this attachment.');
    }
    $input = $method === 'POST' ? $_POST : $_GET;
    $studentId = $input['student_id'] ?? null;
    $semesterKey = $input['semester_key'] ?? null;
    $isSignature = ($_GET['kind'] ?? '') === 'signature';
    $code = $isSignature ? '' : ($input['criterion_code'] ?? null);
    if (!is_string($studentId) || !is_string($semesterKey) || !is_string($code)) {
        progressAttachmentError(422, 'Invalid attachment details.');
    }
    if ($method === 'POST') {
        $token = $input['csrf_token'] ?? null;
        if (
            !is_string($token) || empty($_SESSION['progress_csrf']) ||
            !hash_equals($_SESSION['progress_csrf'], $token)
        ) {
            progressAttachmentError(403, 'Session expired. Please refresh the page.');
        }
    }
    try {
        require_once __DIR__ . '/db_conn.php';
        require_once __DIR__ . '/db_data.php';
        require_once __DIR__ . '/assessment_period.php';
        $students = getStudentsByRole($role, $userId);
        if (
            !isset($students[$studentId]) ||
            ($role === 'student' && $studentId !== $userId)
        ) {
            progressAttachmentError(403, 'You cannot access this attachment.');
        }
        if (!isset(getRegisteredProgressSemesters($conn, $studentId)[$semesterKey])) {
            progressAttachmentError(404, 'Semester unavailable.');
        }
        $rubric = require __DIR__ . '/progress_rubric.php';
        // Use the shared rubric to identify the criterion for this attachment.
        $criterionTypes = array_column($rubric['criteria'], 'type', 'code');

        // Chairpersons may only read English and Publication evidence.
        if (
            $isChair
            && (
                $isSignature
                || !in_array(
                    $criterionTypes[$code] ?? null,
                    ['english', 'publication'],
                    true
                )
            )
        ) {
            progressAttachmentError(403, 'You cannot access this attachment.');
        }
        $isStudentSignatureRead = $isSignature && $role === 'student' && $method !== 'POST';
        if ($isSignature && $role !== 'supervisor' && !$isAdmin && !$isStudentSignatureRead) {
            progressAttachmentError(403, 'You cannot access this signature.');
        }
        if (
            !$isSignature && !in_array(
                $criterionTypes[$code] ?? null,
                ['english', 'publication', 'commitment', 'activity'],
                true
            )
        ) {
            progressAttachmentError(422, 'This criterion does not accept PDF evidence.');
        }
        if ($role === 'supervisor' || $isAdmin || $isChair || $isStudentSignatureRead) {
            if (!$isSignature && $method === 'POST') {
                progressAttachmentError(403, 'Only the Student can upload a PDF.');
            }
            $semester = getAcademicCalendar($conn)[$semesterKey] ?? null;
            $period = getGlobalAssessmentPeriod(
                $conn,
                'Progress Report - Supervisor',
                false,
                $studentId,
                $semesterKey
            );
            $allowedStatuses = ($isAdmin || $isChair || $isStudentSignatureRead)
                ? ['closed']
                : ($method === 'POST' ? ['open'] : ['open', 'closed']);
            if (!$semester || !in_array(getProposalPeriodStatus($period), $allowedStatuses, true)) {
                progressAttachmentError(403, 'The Supervisor report is unavailable.');
            }
            $stmt = $conn->prepare(
                'SELECT student_submitted_at, approved_at FROM progress_reports
                 WHERE student_id = ? AND academic_session = ? AND semester_number = ?'
            );
            $stmt->bind_param('ssi', $studentId, $semester['session'], $semester['number']);
            $stmt->execute();
            $report = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (($isStudentSignatureRead || $isChair) && empty($report['approved_at'])) {
                progressAttachmentError(403, 'The Progress Report has not been approved.');
            }
        }
        $storage = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
            . 'prime_private_uploads' . DIRECTORY_SEPARATOR . 'progress';
        $key = hash('sha256', json_encode([$studentId, $semesterKey, $code, 'student']));
        if ($isSignature) {
            $signerId = $role === 'supervisor'
                ? $userId
                : (string) ($students[$studentId]['supervisor_id'] ?? '');
            if ($signerId === '') {
                progressAttachmentError(404, 'No signature saved.');
            }
            // Preserve existing signature storage keys after staff ID migration.
            $storageSignerId = primeStaffLegacyId($signerId);

            $key = hash(
                'sha256',
                json_encode([
                    $studentId,
                    $semesterKey,
                    $storageSignerId,
                    'signature'
                ])
            );
            ;
        }
        $path = $storage . DIRECTORY_SEPARATOR . $key . ($isSignature ? '.stamp' : '.pdf');
        // Read the saved file or find earlier evidence for a completed requirement
        if ($method !== 'POST') {
            if (
                !$isSignature && in_array($code, ['E', 'F'], true)
                && (!is_file($path) || !is_readable($path))
            ) {
                $history = getProgressHistory($conn, $studentId, $semesterKey);
                $sourceSemester = $history['completed'][$code]['semester_key'] ?? null;
                if ($sourceSemester !== null) {
                    $sourceHash = hash('sha256', json_encode([
                        $studentId,
                        $sourceSemester,
                        $code,
                        'student',
                    ]));
                    $path = $storage . DIRECTORY_SEPARATOR . $sourceHash . '.pdf';
                }
            }
            if (!is_file($path) || !is_readable($path)) {
                progressAttachmentError(404, 'No attachment saved.');
            }
            $mime = $isSignature
                ? (new finfo(FILEINFO_MIME_TYPE))->file($path)
                : 'application/pdf';
            if ($isSignature && !in_array($mime, ['image/png', 'image/jpeg'], true)) {
                progressAttachmentError(404, 'No signature saved.');
            }
            header('Content-Type: ' . $mime);
            header('Content-Disposition: inline');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            if ($method === 'GET') {
                readfile($path);
            }
            exit;
        }
        $semester = getCurrentAcademicSemester($conn);
        if (($semester['key'] ?? null) !== $semesterKey) {
            progressAttachmentError(409, 'Only the current semester can be edited.');
        }
        if (!$isSignature && in_array($code, ['E', 'F'], true)) {
            $history = getProgressHistory($conn, $studentId, $semesterKey);
            if (isset($history['completed'][$code])) {
                progressAttachmentError(409, 'This requirement is complete. The PDF is read-only.');
            }
        }
        $schedule = getAssessmentScheduleConfig();
        $period = getGlobalAssessmentPeriod(
            $conn,
            $schedule['Progress Report'][$role],
            false,
            $studentId,
            $semesterKey
        );
        if (getProposalPeriodStatus($period) !== 'open') {
            progressAttachmentError(409, 'Your upload period is not open.');
        }
        if ($isSignature && ($_POST['action'] ?? '') === 'clear') {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Unable to clear the signature.');
            }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'message' => 'Signature cleared.']);
            exit;
        }
        if (
            !$isSignature &&
            $role === 'student' &&
            ($_POST['action'] ?? '') === 'delete_pdf'
        ) {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Unable to delete the PDF.');
            }

            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => true, 'message' => 'PDF deleted.']);
            exit;
        }
        $file = $_FILES['attachment'] ?? null;
        if (
            !is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK ||
            !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
        ) {
            progressAttachmentError(422, 'Select a file within the server upload limit.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($isSignature) {
            if (!in_array($mime, ['image/png', 'image/jpeg'], true) || $file['size'] > 5 * 1024 * 1024) {
                progressAttachmentError(422, 'Select a valid PNG or JPG up to 5 MB.');
            }
        } elseif ($mime !== 'application/pdf') {
            progressAttachmentError(422, 'Please select a valid PDF.');
        }
        if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
            throw new RuntimeException('Unable to create Progress Report attachment directory.');
        }
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (
                !move_uploaded_file($file['tmp_name'], $temporaryPath) ||
                !rename($temporaryPath, $path)
            ) {
                throw new RuntimeException('Unable to store Progress Report attachment.');
            }
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => true, 'message' => $isSignature ? 'Signature saved.' : 'PDF uploaded successfully.']);
    } catch (Throwable $error) {
        error_log('Progress Report attachment: ' . $error->getMessage());
        progressAttachmentError(500, 'Unable to access the attachment. Please try again.');
    }
    exit;
}
if (empty($_SESSION['user_logged_in'])) {
    http_response_code(403);
    exit('Please log in to PRIME.');
}
require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';
require_once __DIR__ . '/assessment_period.php';
$role = $_SESSION['user_role'] ?? '';
$userId = (string) ($_SESSION['user_id'] ?? '');
$storage = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
    . 'prime_private_uploads' . DIRECTORY_SEPARATOR . 'proposal';
function proposalReply(int $code, string $message, array $extra = []): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array_merge([
        'success' => ($code === 200),
        'message' => $message
    ], $extra));
    exit;
}
$assessmentConfigs = require __DIR__ . '/assessment_config.php';
$attachmentAssessmentType = $_GET['assessment'] ?? 'proposal';
if (
    !is_string($attachmentAssessmentType) ||
    !isset($assessmentConfigs[$attachmentAssessmentType])
) {
    proposalReply(400, 'This assessment type is not supported.');
}
$attachmentConfig =
    $assessmentConfigs[$attachmentAssessmentType];
$assessmentTable =
    $attachmentConfig['storage']['assessment_table'] ?? '';
$approvalTable =
    $attachmentConfig['storage']['approval_table'] ?? '';
$assignmentType =
    $attachmentConfig['assignment_type'] ?? '';
$examinerSchedule =
    $attachmentConfig['schedule']['examiner'] ?? '';
foreach ([$assessmentTable, $approvalTable] as $tableName) {
    if (
        !is_string($tableName) ||
        !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tableName)
    ) {
        proposalReply(500, 'Invalid assessment storage configuration.');
    }
}
if (
    !is_string($assignmentType) || $assignmentType === '' ||
    !is_string($examinerSchedule) || $examinerSchedule === ''
) {
    proposalReply(500, 'Assessment configuration is missing.');
}
/* =========================================
   VIEW A SAVED ASSESSMENT ATTACHMEN
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $assessmentId = filter_input(
        INPUT_GET,
        'assessment_id',
        FILTER_VALIDATE_INT
    );
    $type = $_GET['type'] ?? '';
    if (!$assessmentId || !in_array($type, ['signature', 'pdf'], true)) {
        http_response_code(400);
        exit('Invalid file request.');
    }
    $stmt = $conn->prepare(
        "SELECT p.signature_file,
        p.marked_pdf_file,
        p.submission_status,
        p.consent_disclose,
        ea.student_id,
        ea.examiner_id,
        s.supervisor_id,
        s.chairperson_id,
        COALESCE(pa.admin_status, 'pending') AS admin_status
 FROM `{$assessmentTable}` p
 JOIN examiner_assignment ea
     ON ea.assignment_id = p.assignment_id
 JOIN student s
     ON s.student_id = ea.student_id
 LEFT JOIN `{$approvalTable}` pa
    ON pa.attempt_no = ea.attempt_no AND pa.student_id = ea.student_id
   AND pa.assessment_type = ea.assessment_type
 WHERE " . assessmentLatestSql('ea') . " AND p.assessment_id = ?
   AND ea.assessment_type = ?
 LIMIT 1"
    );
    $stmt->bind_param(
        'is',
        $assessmentId,
        $assignmentType
    );
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    if (!$record) {
        http_response_code(404);
        exit('Assessment not found.');
    }
    $owner = $role === 'examiner'
        && $userId === $record['examiner_id'];
    $faculty = $role === 'admin';
    $finalized = $record['submission_status'] === 'finalized';
    $approved = $record['admin_status'] === 'approved';
    $examinerPeriod = $attachmentAssessmentType === 'proposal'
        ? getAssignedAssessmentPeriod($conn, $examinerSchedule, $record['student_id'])
        : getGlobalAssessmentPeriod($conn, $examinerSchedule);
    if ($attachmentAssessmentType === 'proposal') {
        $examinerPeriod = getProposalExaminerWindow(
            $examinerPeriod,
            getProposalPresentationPeriod($conn, $record['student_id'])
        );
    }
    $examinerClosed = getProposalPeriodStatus($examinerPeriod) === 'closed'
        || ($attachmentAssessmentType === 'proposal' && $examinerPeriod === null && $approved);
    $chair = in_array($role, ['chair', 'chairperson'], true)
        && $userId === $record['chairperson_id']
        && getProposalPeriodStatus(
            $examinerPeriod
        ) === 'closed';
    $supervisor = $role === 'supervisor'
        && $userId === $record['supervisor_id']
        && $approved && $finalized;
    $student = $role === 'student'
        && $userId === $record['student_id']
        && $approved && $finalized
        && (int) $record['consent_disclose'] === 1;
    // Admin may also open saved files once the Examiner's pre-presentation deadline has passed,
    // matching the marks and comments shown on the page.
    $facultyAfterDeadline = $faculty
        && $attachmentAssessmentType === 'proposal'
        && primeExaminerEarlyDeadlinePassed($conn, $examinerSchedule, (string) $record['student_id']);
    $allowed =
        $owner ||
        $facultyAfterDeadline ||
        ($finalized && (($faculty && ($attachmentAssessmentType !== 'proposal' || $examinerClosed)) || $chair)) ||
        (
            $type === 'pdf' &&
            ($supervisor || $student)
        );
    if (!$allowed) {
        http_response_code(403);
        exit('You are not allowed to view this file.');
    }
    $file = $type === 'signature'
        ? $record['signature_file']
        : $record['marked_pdf_file'];
    if (
        !$file ||
        !preg_match('/^[a-f0-9]{40}\.(png|jpg|pdf)$/D', $file)
    ) {
        http_response_code(404);
        exit('No file available.');
    }
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (
        ($type === 'pdf' && $extension !== 'pdf') ||
        ($type === 'signature' && !in_array($extension, ['png', 'jpg'], true))
    ) {
        http_response_code(404);
        exit('Invalid file type.');
    }
    $base = realpath($storage);
    $path = realpath($storage . DIRECTORY_SEPARATOR . $file);
    if (!$base || !$path || dirname($path) !== $base || !is_file($path)) {
        http_response_code(404);
        exit('File not found on the server.');
    }
    $mimeTypes = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'pdf' => 'application/pdf'
    ];
    // Remove unexpected output before sending image/PDF bytes.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mimeTypes[$extension]);
    header(
        'Content-Disposition: inline; filename="proposal_'
        . $type . '.' . $extension . '"'
    );
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}
/* =========================================
   UPLOAD OR REMOVE AN EXAMINER ATTACHMENT
========================================= */
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $role !== 'examiner') {
    proposalReply(403, 'Only an examiner can upload or remove files.');
}
$token = $_POST['csrf_token'] ?? '';
if (
    !is_string($token) ||
    empty($_SESSION['proposal_csrf']) ||
    !hash_equals($_SESSION['proposal_csrf'], $token)
) {
    proposalReply(403, 'Session expired. Please refresh the page.');
}
$studentId = $_POST['student_id'] ?? '';
$kind = $_POST['kind'] ?? '';
if (
    !is_string($studentId) ||
    trim($studentId) === '' ||
    !in_array($kind, ['signature', 'pdf', 'clear_signature', 'delete_pdf'], true)
) {
    proposalReply(422, 'Invalid student or file type.');
}
$studentId = trim($studentId);
$fileData = null;
$extension = '';
if (!in_array($kind, ['clear_signature', 'delete_pdf'], true)) {
    $fileData = $_FILES['attachment'] ?? null;
    if (
        !$fileData ||
        !is_array($fileData) ||
        ($fileData['error'] ?? -1) !== UPLOAD_ERR_OK ||
        !is_uploaded_file($fileData['tmp_name'])
    ) {
        proposalReply(422, 'No valid file received. Check PHP upload settings.');
    }
    $maxSize = $kind === 'signature'
        ? 5 * 1024 * 1024
        : 10 * 1024 * 1024;
    if ($fileData['size'] < 1 || $fileData['size'] > $maxSize) {
        proposalReply(422, 'The selected file exceeds the size limit.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file(
        $fileData['tmp_name']
    );
    if ($kind === 'signature') {
        if (
            !in_array($mime, ['image/png', 'image/jpeg'], true) ||
            !getimagesize($fileData['tmp_name'])
        ) {
            proposalReply(422, 'Please upload a valid PNG or JPG signature.');
        }
        $extension = $mime === 'image/png' ? 'png' : 'jpg';
    } else {
        if ($mime !== 'application/pdf') {
            proposalReply(422, 'Please upload a valid PDF file.');
        }
        $extension = 'pdf';
    }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$newPath = null;
$inTransaction = false;
try {
    // Check the examiner's real assignment.
    $assignmentStmt = $conn->prepare(
        "SELECT assignment_id
 FROM examiner_assignment
 WHERE " . assessmentLatestSql('examiner_assignment') . " AND student_id = ?
   AND examiner_id = ?
   AND assessment_type = ?
 LIMIT 1"
    );
    $assignmentStmt->bind_param(
        'sss',
        $studentId,
        $userId,
        $assignmentType
    );
    $assignmentStmt->execute();
    $assignment = $assignmentStmt->get_result()->fetch_assoc();
    if (!$assignment) {
        proposalReply(403, 'You are not assigned to assess this student.');
    }
    $assignmentId = (int) $assignment['assignment_id'];
    $conn->begin_transaction();
    $inTransaction = true;
    $attemptNo = assertAssessmentAttemptEditable($conn, $studentId, $attachmentAssessmentType, $_POST['attempt_no'] ?? null);
    // Check assessment period before any file change.
    $period = getGlobalAssessmentPeriod(
        $conn,
        $examinerSchedule,
        true,
        $attachmentAssessmentType === 'proposal' ? $studentId : ''
    );
    if ($attachmentAssessmentType === 'proposal') {
        $period = getProposalExaminerWindow(
            $period,
            getProposalPresentationPeriod($conn, $studentId, true)
        );
    }
    if (getProposalPeriodStatus($period) !== 'open') {
        $conn->rollback();
        $inTransaction = false;
        proposalReply(
            409,
            'Assessment period is closed. File changes are not allowed.'
        );
    }
    // Create draft if this is the first upload.
    $freshAssignment = assessmentRows(
        $conn,
        'SELECT assignment_id FROM examiner_assignment WHERE student_id = ? AND examiner_id = ? AND assessment_type = ? AND attempt_no = ?',
        [$studentId, $userId, $assignmentType, $attemptNo]
    )[0] ?? [];
    if ((int) ($freshAssignment['assignment_id'] ?? 0) !== $assignmentId) {
        throw new DomainException('The Examiner assignment changed. Refresh the page.', 409);
    }
    if (!in_array($kind, ['clear_signature', 'delete_pdf'], true)) {
        $create = $conn->prepare(
            "INSERT INTO `{$assessmentTable}` (assignment_id)
     VALUES (?)
     ON DUPLICATE KEY UPDATE assessment_id = assessment_id"
        );
        $create->bind_param('i', $assignmentId);
        $create->execute();
    }
    $lookup = $conn->prepare(
        "SELECT assessment_id,
                submission_status,
                signature_file,
                marked_pdf_file
         FROM `{$assessmentTable}`
         WHERE assignment_id = ?
         FOR UPDATE"
    );
    $lookup->bind_param('i', $assignmentId);
    $lookup->execute();
    $record = $lookup->get_result()->fetch_assoc();
    if (
        !$record &&
        in_array($kind, ['clear_signature', 'delete_pdf'], true)
    ) {
        $conn->commit();
        proposalReply(
            200,
            $kind === 'delete_pdf'
            ? 'No PDF to delete.'
            : 'Signature cleared.'
        );
    }
    if (
        !$record ||
        !in_array($record['submission_status'], $attachmentAssessmentType === 'proposal' ? ['draft', 'returned', 'finalized'] : ['draft', 'returned'], true)
    ) {
        $conn->rollback();
        proposalReply(409, 'Assessment is finalized. Files cannot be changed.');
    }
    $assessmentId = (int) $record['assessment_id'];
    $oldFile = in_array($kind, ['pdf', 'delete_pdf'], true)
        ? $record['marked_pdf_file']
        : $record['signature_file'];
    if ($kind === 'delete_pdf') {
        $update = $conn->prepare(
            "UPDATE `{$assessmentTable}`
         SET marked_pdf_file = NULL
         WHERE assessment_id = ?"
        );
        $update->bind_param('i', $assessmentId);
    } elseif ($kind === 'clear_signature') {
        $update = $conn->prepare(
            "UPDATE `{$assessmentTable}`
             SET signature_file = NULL,
                 declaration_signature_file = NULL
             WHERE assessment_id = ?"
        );
        $update->bind_param('i', $assessmentId);
    } else {
        if (
            !is_dir($storage) &&
            !mkdir($storage, 0700, true) &&
            !is_dir($storage)
        ) {
            throw new RuntimeException('Cannot create uploads folder.');
        }
        $filename = bin2hex(random_bytes(20)) . '.' . $extension;
        $newPath = $storage . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($fileData['tmp_name'], $newPath)) {
            throw new RuntimeException('Cannot save uploaded file.');
        }
        if ($kind === 'signature') {
            $update = $conn->prepare(
                "UPDATE `{$assessmentTable}`
                 SET signature_file = ?,
                     declaration_signature_file = ?
                 WHERE assessment_id = ?"
            );
            $update->bind_param(
                'ssi',
                $filename,
                $filename,
                $assessmentId
            );
        } else {
            $update = $conn->prepare(
                "UPDATE `{$assessmentTable}`
                 SET marked_pdf_file = ?
                 WHERE assessment_id = ?"
            );
            $update->bind_param('si', $filename, $assessmentId);
        }
    }
    $update->execute();
    if ($attachmentAssessmentType === 'proposal' && $record['submission_status'] === 'finalized') {
        $draft = $conn->prepare(
            "UPDATE `{$assessmentTable}` SET submission_status = 'draft' WHERE assessment_id = ?"
        );
        $draft->bind_param('i', $assessmentId);
        $draft->execute();
        $draft->close();
    }
    $conn->commit();
    $inTransaction = false;
    // Remove previous file only after saving the new one.
    if (
        $oldFile &&
        preg_match('/^[a-f0-9]{40}\.(png|jpg|pdf)$/D', $oldFile)
    ) {
        $oldPath = $storage . DIRECTORY_SEPARATOR . $oldFile;
        if (is_file($oldPath) && $oldPath !== $newPath) {
            @unlink($oldPath);
        }
    }
    proposalReply(200, 'File saved successfully.', [
        'view_url' => in_array(
            $kind,
            ['clear_signature', 'delete_pdf'],
            true
        )
            ? ''
            : 'assessment_attachment.php?' . http_build_query([
                'assessment' => $attachmentAssessmentType,
                'assessment_id' => $assessmentId,
                'type' => $kind === 'pdf' ? 'pdf' : 'signature'
            ])
    ]);
} catch (Throwable $e) {
    if ($inTransaction) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
    }
    if ($newPath && is_file($newPath)) {
        @unlink($newPath);
    }
    if ($e instanceof DomainException)
        proposalReply((int) $e->getCode() ?: 409, $e->getMessage());
    error_log('Proposal upload error: ' . $e->getMessage());
    proposalReply(
        500,
        'Unable to save file. Check server permissions.'
    );
}
