<?php
// Shared chairperson assessment functions and request handler.
// This file also supplies assessment results to other PRIME pages.
require_once __DIR__ . '/assessment_rubric.php';
date_default_timezone_set('Asia/Kuala_Lumpur');
function primeChairAssessmentConfig(
    string $assessmentType = 'proposal'
): array {
    if (isset($GLOBALS['assessmentFrozenRead']))
        return $GLOBALS['assessmentFrozenRead']['frozen']['config'];
    static $configs = null;
    if ($configs === null) {
        $configs = require __DIR__ . '/assessment_config.php';
    }
    if (!isset($configs[$assessmentType])) {
        throw new InvalidArgumentException(
            'Assessment type is not configured.'
        );
    }
    $config = $configs[$assessmentType];
    foreach (
        ['assessment_table', 'marks_table', 'approval_table']
        as $key
    ) {
        $table = $config['storage'][$key] ?? '';
        if (
            !is_string($table) ||
            !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)
        ) {
            throw new RuntimeException(
                'Invalid assessment storage configuration.'
            );
        }
    }
    $assignmentType = $config['assignment_type'] ?? '';
    if (!is_string($assignmentType) || $assignmentType === '') {
        throw new RuntimeException(
            'Assessment assignment type is missing.'
        );
    }
    foreach (['examiner', 'chairperson'] as $stage) {
        $schedule = $config['schedule'][$stage] ?? '';
        if (!is_string($schedule) || $schedule === '') {
            throw new RuntimeException(
                'Assessment schedule configuration is missing.'
            );
        }
    }
    return $config;
}
function primeChairGrade(
    float $average,
    string $assessmentType = 'proposal'
): string {
    $recommendation = getAssessmentRecommendation(
        $assessmentType,
        $average,
        1,
        1
    );
    if ($recommendation === null) {
        throw new RuntimeException(
            'Unable to determine assessment recommendation.'
        );
    }
    return $recommendation;
}
/**
 * Read finalized examiner marks without changing examiner data.
 */
// Collect examiner marks for the chairperson's summary.
function primeChairExaminerSummary(
    mysqli $conn,
    string $studentId,
    array $criteria,
    string $assessmentType = 'proposal',
    bool $allowPartial = false,
    ?string $presentationOpening = null,
    ?string $earlyOpening = null
): array {
    $config = primeChairAssessmentConfig($assessmentType);
    $assessmentTable = $config['storage']['assessment_table'];
    $assignmentType = $config['assignment_type'];
    $stmt = $conn->prepare(
        "SELECT ea.examiner_id,
                ea.examiner_no,
                e.examiner_name,
                p.finalized_at,
                COALESCE(
                    p.submission_status,
                    'not_started'
                ) AS status
         FROM examiner_assignment ea
         JOIN Examiner e
             ON e.examiner_id = ea.examiner_id
         LEFT JOIN `{$assessmentTable}` p
             ON p.assignment_id = ea.assignment_id
         WHERE " . assessmentLatestSql('ea') . " AND ea.student_id = ?
           AND ea.assessment_type = ?
         ORDER BY ea.examiner_no"
    );
    $stmt->bind_param(
        'ss',
        $studentId,
        $assignmentType
    );
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $totals = [];
    $ready = count($rows) > 0 && count($criteria) > 0;
    foreach ($rows as &$row) {
        $row['total'] = null;
        $submittedAt = $row['finalized_at'] ?? null;
        $completeSubmission = $row['status'] === 'finalized'
            && ($presentationOpening === null || ($submittedAt !== null && $submittedAt >= $presentationOpening));
        $partialSubmission = $allowPartial;
        if ((!$completeSubmission && !$partialSubmission) || !$criteria) {
            $ready = false;
            continue;
        }
        $draft = getAssessmentDraft(
            $studentId,
            $row['examiner_id'],
            $assessmentType
        );
        $ratings = $draft['ratings'] ?? [];
        $total = 0;
        $rated = 0;
        if (!$completeSubmission) {
            $ready = false;
        }
        foreach ($criteria as $item) {
            if (!$completeSubmission && !proposalCriterionIsEditable((string) $item['code'], false)) {
                continue;
            }
            $score = $ratings[$item['code']] ?? null;
            if (
                !is_scalar($score) ||
                !in_array(
                    (string) $score,
                    ['1', '2', '3', '4', '5'],
                    true
                )
            ) {
                $ready = false;
                if (!$allowPartial)
                    continue 2;
                continue;
            }
            $rated++;
            $total += (int) $score * (float) $item['weight'];
        }
        if ($rated === 0)
            continue;
        $row['total'] = $total;
        $totals[] = $total;
    }
    unset($row);
    $hasTotals = $ready || ($allowPartial && $totals !== []);
    $average = $hasTotals ? array_sum($totals) / count($totals) : null;
    return [
        'rows' => $rows,
        'ready' => $ready,
        'total' => $hasTotals ? array_sum($totals) : null,
        'average' => $average,
        'recommendation' => !$ready
            ? null
            : primeChairGrade($average, $assessmentType)
    ];
}
function primeChairHasDetailsColumn(
    mysqli $conn,
    string $assessmentType = 'proposal'
): bool {
    $config = primeChairAssessmentConfig($assessmentType);
    $approvalTable = $config['storage']['approval_table'];
    $result = $conn->query(
        "SHOW COLUMNS FROM `{$approvalTable}` LIKE 'chair_details'"
    );
    return $result->num_rows > 0;
}
// Determine the student's current assessment stage from recorded decisions.
function getCurrentAssignmentStage(mysqli $conn, string $studentId): array
{
    $configs = require __DIR__ . '/assessment_config.php';
    $stages = ['Proposal Defense', 'Pre-Viva', 'Oral Examination (Viva Voce)'];
    $keysByStage = [];
    foreach ($configs as $key => $config) {
        $name = $config['assignment_type'] ?? '';
        $keysByStage[$name] = $key;
    }
    foreach ($stages as $stage) {
        $current = ['assessment' => $stage, 'reschedule' => false];
        if (!isset($keysByStage[$stage])) {
            return $current;
        }
        $decision = primeChairReadDecision($conn, $studentId, false, $keysByStage[$stage]);
        if (($decision['admin_status'] ?? '') === 'returned') {
            return ['assessment' => $stage, 'reschedule' => true];
        }
        // Admin approval is required before checking the passing recommendation.
        if (($decision['admin_status'] ?? '') !== 'approved') {
            return $current;
        }
        $recommendation = strtoupper(trim((string) (
            $decision['details']['recommendation'] ?? $decision['chair_recommendation'] ?? ''
        )));
        if (
            in_array($recommendation, [
                'PASS',
                'PASS WITHOUT AMENDMENT',
                'PASS WITH MINOR AMENDMENT',
                'PASS WITH MAJOR AMENDMENT',
            ], true)
        ) {
            continue;
        }
        $current['reschedule'] = in_array($recommendation, [
            'FAIL',
            'FAILED',
            'RE-EVALUATION OF PROPOSAL',
        ], true);
        return $current;
    }
    return ['assessment' => '', 'reschedule' => false];
}
function primeChairReadDecision(
    mysqli $conn,
    string $studentId,
    bool $lock = false,
    string $assessmentType = 'proposal'
): ?array {
    $config = primeChairAssessmentConfig($assessmentType);
    $approvalTable = $config['storage']['approval_table'];
    $assignmentType = $config['assignment_type'];
    $sql = "SELECT chairperson_id, chair_statement,
                   chair_recommendation, chair_status,
                   admin_status, admin_user_id,
                   admin_decided_at, chair_details
            FROM `{$approvalTable}`
            WHERE " . assessmentLatestSql($approvalTable) . " AND student_id = ?
              AND assessment_type = ?
            LIMIT 1";
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ss', $studentId, $assignmentType);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if ($row) {
        $decoded = json_decode(
            (string) ($row['chair_details'] ?? ''),
            true
        );
        $row['details'] = is_array($decoded) ? $decoded : [];
    }
    return $row;
}
// Check whether the chairperson can edit the selected assessment.
function primeChairCanEdit(
    mysqli $conn,
    string $studentId,
    string $chairId,
    array $summary,
    ?array $decision,
    string $assessmentType = 'proposal'
): bool {
    if (($assessmentType !== 'proposal' && empty($summary['ready'])) || $chairId === '') {
        return false;
    }
    $config = primeChairAssessmentConfig($assessmentType);
    $stmt = $conn->prepare(
        'SELECT chairperson_id FROM Student
         WHERE student_id = ? LIMIT 1'
    );
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (
        !$student ||
        (string) ($student['chairperson_id'] ?? '') !== $chairId
    ) {
        return false;
    }
    $examinerPeriod = getGlobalAssessmentPeriod(
        $conn,
        $config['schedule']['examiner'],
        false,
        $assessmentType === 'proposal' ? $studentId : ''
    );
    $chairPeriod = getGlobalAssessmentPeriod(
        $conn,
        $config['schedule']['chairperson'],
        false,
        $assessmentType === 'proposal' ? $studentId : ''
    );
    if (getProposalPeriodStatus($chairPeriod) !== 'open') {
        return false;
    }
    if ($assessmentType === 'proposal') {
        $presentation = getProposalPresentationPeriod($conn, $studentId);
        if ($presentation === null || getProposalPeriodStatus($presentation) === 'scheduled') {
            return false;
        }
    } elseif (getProposalPeriodStatus($examinerPeriod) !== 'closed') {
        return false;
    }
    if (in_array($decision['admin_status'] ?? '', ['approved', 'returned'], true)) {
        return false;
    }
    if ($assessmentType === 'proposal') {
        return true;
    }
    if (
        in_array(
            (string) ($decision['chair_status'] ?? ''),
            ['submitted', 'finalized', 'completed'],
            true
        )
    ) {
        return false;
    }
    return ($decision['details']['state'] ?? 'draft')
        !== 'finalized';
}
function primeChairDbStatus(
    mysqli $conn,
    bool $finalized,
    string $assessmentType = 'proposal'
): string {
    $config = primeChairAssessmentConfig($assessmentType);
    $approvalTable = $config['storage']['approval_table'];
    $query = $conn->query(
        "SHOW COLUMNS FROM `{$approvalTable}` LIKE 'chair_status'"
    );
    $field = $query->fetch_assoc();
    $type = (string) ($field['Type'] ?? 'varchar(30)');
    if (stripos($type, 'enum(') !== 0) {
        return $finalized ? 'submitted' : 'pending';
    }
    preg_match_all("/'([^']+)'/", $type, $matches);
    $options = $matches[1] ?? [];
    $candidates = $finalized
        ? ['submitted', 'finalized', 'completed']
        : ['draft', 'pending', 'not_started'];
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $options, true)) {
            return $candidate;
        }
    }
    throw new DomainException(
        'Existing chair_status enum cannot represent this state.'
    );
}
function primeChairReply(int $status, string $message, array $data = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => $status === 200, 'message' => $message] + $data);
    exit;
}
function primeChairStorage(): string
{
    // Same protected storage that already works for Examiner signatures.
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'prime_private_uploads'
        . DIRECTORY_SEPARATOR . 'proposal';
}
function primeAssessmentApprovalState(
    mysqli $conn,
    string $studentId,
    array $student,
    string $assessmentType = 'proposal'
): array {
    $rubric = assessmentReadRubric(
        $assessmentType,
        $student
    );
    if (empty($rubric['criteria'])) {
        throw new RuntimeException(
            'Assessment rubric is missing.'
        );
    }
    $approval = primeChairReadDecision($conn, $studentId, false, $assessmentType);
    $presentation = ($assessmentType === 'proposal' && ($approval['admin_status'] ?? '') !== 'approved')
        ? getProposalPresentationPeriod($conn, $studentId) : null;
    $summary = primeChairExaminerSummary(
        $conn,
        $studentId,
        $rubric['criteria'],
        $assessmentType,
        false,
        $presentation['opens_at'] ?? null
    );
    $details = $approval['details'] ?? [];
    // Validate the saved chairperson result without requiring a finalized status.
    $chairFinalized = (
        trim((string) ($approval['chair_recommendation'] ?? '')) !== ''
        && !empty($details['consent'])
        && !empty($details['signature_file'])
    );
    $matchesCurrentResults = (
        $summary['ready'] &&
        isset($details['average']) &&
        is_numeric($details['average']) &&
        abs(
            (float) $details['average'] -
            (float) $summary['average']
        ) < 0.011 &&
        (string) ($details['recommendation'] ?? '') ===
        (string) $summary['recommendation']
    );
    $currentChair = (string) ($student['chairperson_id'] ?? '');
    $savedChair = (string) ($approval['chairperson_id'] ?? '');
    $chairMatches = (
        $currentChair !== '' &&
        ($savedChair === '' || $savedChair === $currentChair)
    );
    return [
        'summary' => $summary,
        'approval' => $approval,
        'details' => $details,
        'ready' => (
            $chairFinalized &&
            ($assessmentType === 'proposal' ? $summary['ready'] : $matchesCurrentResults) &&
            $chairMatches
        )
    ];
}
// Keep existing Research Progress callers working.
function primeProposalApprovalState(
    mysqli $conn,
    string $studentId,
    array $student
): array {
    return primeAssessmentApprovalState(
        $conn,
        $studentId,
        $student,
        'proposal'
    );
}
// Handle direct API requests. Other pages can include this file to use its functions.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (session_status() !== PHP_SESSION_ACTIVE)
        session_start();
    if (empty($_SESSION['user_logged_in']))
        primeChairReply(403, 'Login required.');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require_once __DIR__ . '/db_conn.php';
    require_once __DIR__ . '/db_data.php';
    require_once __DIR__ . '/assessment_period.php';
    require_once __DIR__ . '/assessment_rubric.php';
    $action = $_GET['action'] ?? ($_POST['action'] ?? 'save');
    $input = [];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $action !== 'signature_upload') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input))
            primeChairReply(400, 'Invalid request.');
    }
    $studentId = (string) (($input['student_id'] ?? null) ?? ($_POST['student_id'] ?? ($_GET['student_id'] ?? '')));
    $role = (string) ($_SESSION['user_role'] ?? '');
    $userId = (string) ($_SESSION['user_id'] ?? '');
    if ($studentId === '')
        primeChairReply(400, 'Student ID required.');
    $transactionStarted = false;
    $movedFile = null;
    try {
        $assessmentType = $_GET['type'] ?? 'proposal';
        if (!is_string($assessmentType)) {
            primeChairReply(400, 'Invalid assessment type.');
        }
        $config = primeChairAssessmentConfig($assessmentType);
        $approvalTable = $config['storage']['approval_table'];
        $assignmentType = $config['assignment_type'];
        $student = getStudentById($studentId);
        if (!$student)
            primeChairReply(404, 'Student not found.');
        $isChair = in_array($role, ['chair', 'chairperson'], true)
            && (string) ($student['chairperson_id'] ?? '') === $userId;
        $isAdmin = $role === 'admin';
        if (!$isChair && !$isAdmin)
            primeChairReply(403, 'Access denied.');
        if (!primeChairHasDetailsColumn($conn, $assessmentType))
            primeChairReply(409, 'Chairperson storage column is not set up yet.');
        if ($action === 'signature_view') {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET')
                primeChairReply(405, 'Invalid method.');
            $row = primeChairReadDecision(
                $conn,
                $studentId,
                false,
                $assessmentType
            );
            $reportFinalized = (
                in_array(
                    (string) ($row['chair_status'] ?? ''),
                    ['submitted', 'finalized', 'completed'],
                    true
                ) &&
                ($row['details']['state'] ?? '') === 'finalized'
            );
            $signaturePeriod = $assessmentType === 'proposal'
                ? getAssignedAssessmentPeriod($conn, $config['schedule']['chairperson'], $studentId)
                : null;
            $signatureReleased = $assessmentType !== 'proposal'
                || getProposalPeriodStatus($signaturePeriod) === 'closed'
                || ($signaturePeriod === null && ($row['admin_status'] ?? '') === 'approved');
            // Admin may view the saved signature after the chairperson deadline.
            if ($isAdmin && !$signatureReleased) {
                primeChairReply(
                    403,
                    'The chairperson assessment deadline has not ended.'
                );
            }
            $file = $row['details']['signature_file'] ?? '';
            if (!is_string($file) || !preg_match('/^[a-f0-9]{40}\.(png|jpg)$/D', $file)) {
                http_response_code(404);
                exit;
            }
            $base = realpath(primeChairStorage());
            $filePath = realpath(primeChairStorage() . DIRECTORY_SEPARATOR . $file);
            if (!$base || !$filePath || dirname($filePath) !== $base || !is_file($filePath)) {
                http_response_code(404);
                exit;
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
            if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
                http_response_code(404);
                exit;
            }
            header('Content-Type: ' . $mime);
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($filePath);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$isChair) {
            primeChairReply(403, 'Only the assigned Chairperson can save.');
        }
        $token = $input['csrf_token'] ?? ($_POST['csrf_token'] ?? null);
        if (
            !is_string($token) || empty($_SESSION['proposal_csrf'])
            || !hash_equals($_SESSION['proposal_csrf'], $token)
        ) {
            primeChairReply(403, 'Session expired. Reload the page.');
        }
        $rubricData = assessmentReadRubric(
            $assessmentType,
            $student
        );
        $summary = primeChairExaminerSummary(
            $conn,
            $studentId,
            $rubricData['criteria'],
            $assessmentType
        );
        $decision = primeChairReadDecision(
            $conn,
            $studentId,
            false,
            $assessmentType
        );
        if (
            !primeChairCanEdit(
                $conn,
                $studentId,
                $userId,
                $summary,
                $decision,
                $assessmentType
            )
        ) {
            primeChairReply(
                409,
                'Chairperson assessment is not open, finalized, or Examiner results are incomplete.'
            );
        }
        if (!in_array($action, ['save', 'signature_upload', 'clear_signature'], true)) {
            primeChairReply(400, 'Unknown action.');
        }
        $conn->begin_transaction();
        $transactionStarted = true;
        // Use the same student lock as Admin Approval.
        $studentLock = $conn->prepare(
            'SELECT *
     FROM Student
     WHERE student_id = ?
     FOR UPDATE'
        );
        $studentLock->bind_param('s', $studentId);
        $studentLock->execute();
        $student = $studentLock->get_result()->fetch_assoc();
        $studentLock->close();
        $attemptNo = assertAssessmentAttemptEditable($conn, $studentId, $assessmentType, $input['attempt_no'] ?? ($_POST['attempt_no'] ?? null), true);
        if (
            !$student ||
            (string) ($student['chairperson_id'] ?? '') !== $userId
        ) {
            throw new DomainException(
                'Chairperson assignment has changed. Refresh the page.'
            );
        }
        // Keep the schedule stable during this save.
        getGlobalAssessmentPeriod(
            $conn,
            $config['schedule']['examiner'],
            true,
            $assessmentType === 'proposal' ? $studentId : ''
        );
        getGlobalAssessmentPeriod(
            $conn,
            $config['schedule']['chairperson'],
            true,
            $assessmentType === 'proposal' ? $studentId : ''
        );
        $savedRow = primeChairReadDecision(
            $conn,
            $studentId,
            true,
            $assessmentType
        );
        // Recalculate using the current student and rubric.
        $rubricData = assessmentReadRubric(
            $assessmentType,
            $student
        );
        $summary = primeChairExaminerSummary(
            $conn,
            $studentId,
            $rubricData['criteria'],
            $assessmentType
        );
        if (
            !primeChairCanEdit(
                $conn,
                $studentId,
                $userId,
                $summary,
                $savedRow,
                $assessmentType
            )
        ) {
            throw new DomainException(
                'Assessment can no longer be edited. Refresh the page.'
            );
        }
        $details = $savedRow['details'] ?? [];
        if ($action === 'clear_signature') {
            // Clear saved reference, not just canvas pixels.
            unset($details['signature_file']);
            $details['state'] = 'draft';
            $statement = (string) ($savedRow['chair_statement'] ?? '');
            $recommendation = (string) ($savedRow['chair_recommendation'] ?? '');
            $reply = 'Signature cleared.';
        } elseif ($action === 'signature_upload') {
            $file = $_FILES['signature'] ?? null;
            if (
                !is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK ||
                ($file['size'] ?? 0) < 1 || $file['size'] > 5 * 1024 * 1024
            ) {
                $conn->rollback();
                primeChairReply(422, 'Upload a PNG/JPG signature up to 5 MB.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            if (!in_array($mime, ['image/png', 'image/jpeg'], true) || !getimagesize($file['tmp_name'])) {
                $conn->rollback();
                primeChairReply(422, 'Signature must be a valid PNG/JPG.');
            }
            $folder = primeChairStorage();
            if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
                throw new RuntimeException('Cannot create secure signature folder.');
            }
            $newName = bin2hex(random_bytes(20)) . ($mime === 'image/png' ? '.png' : '.jpg');
            $newPath = $folder . DIRECTORY_SEPARATOR . $newName;
            if (!move_uploaded_file($file['tmp_name'], $newPath)) {
                throw new RuntimeException('Signature upload failed.');
            }
            $movedFile = $newPath;
            $details['signature_file'] = $newName;
            $statement = (string) ($savedRow['chair_statement'] ?? '');
            $recommendation = (string) ($savedRow['chair_recommendation'] ?? '');
            $reply = 'Signature saved.';
        } else {
            $remarks = $input['remarks'] ?? [];
            if (!is_array($remarks)) {
                $conn->rollback();
                primeChairReply(422, 'Invalid remarks.');
            }
            $allowed = array_column($rubricData['criteria'], 'code');
            $cleanRemarks = [];
            foreach ($allowed as $code) {
                $value = $remarks[$code] ?? '';
                if (!is_string($value) || strlen($value) > 5000) {
                    $conn->rollback();
                    primeChairReply(422, 'One or more remarks are invalid or too long.');
                }
                $cleanRemarks[$code] = trim($value);
            }
            $statement = $input['brief_comments'] ?? '';
            if (!is_string($statement) || strlen($statement) > 10000) {
                $conn->rollback();
                primeChairReply(422, 'Invalid brief comments.');
            }
            $statement = trim($statement);
            $details['remarks'] = $cleanRemarks;
            $details['consent'] = ($input['consent'] ?? false) === true;
            // Preserve the submitted declaration during automatic saves.
            $details['declaration'] =
                ($input['declaration'] ?? false) === true
                || ($details['declaration'] ?? false) === true;
            $average = $summary['average'] ?? null;
            $details['phd_upgrade'] = is_numeric($average)
                && ($assessmentType === 'proposal'
                    ? (float) $average >= 85
                    : getAssessmentPhdUpgrade($assessmentType, (float) $average));
            $finalize = ($input['finalize'] ?? false) === true;
            if ($finalize) {
                $sig = $details['signature_file'] ?? '';
                if (
                    !$details['consent'] || !$details['declaration'] || !is_string($sig)
                    || !preg_match('/^[a-f0-9]{40}\.(png|jpg)$/D', $sig)
                    || !is_file(primeChairStorage() . DIRECTORY_SEPARATOR . $sig)
                ) {
                    $conn->rollback();
                    primeChairReply(422, 'Consent, declaration and Chairperson signature are required to submit.');
                }
            }
            // Automatic saves must not erase an existing submission.
            $wasSubmitted = in_array(
                $details['state'] ?? '',
                ['submitted', 'finalized', 'completed'],
                true
            );

            $details['state'] = ($finalize || $wasSubmitted)
                ? 'finalized'
                : 'draft';
            $details['recommendation'] = $summary['recommendation'];
            $details['average'] = $summary['average'];
            $recommendation = (string) $summary['recommendation']; // SERVER CALCULATED, not user-entered.
            $reply = $finalize ? 'Chairperson assessment submitted.' : 'Draft saved.';
        }
        $encoded = json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $dbStatus = primeChairDbStatus(
            $conn,
            ($details['state'] ?? '') === 'finalized',
            $assessmentType
        );
        $gradeColumn = $conn->query(
            "SHOW COLUMNS FROM `{$approvalTable}` LIKE 'chair_recommendation'"
        )->fetch_assoc();
        $gradeType = (string) ($gradeColumn['Type'] ?? 'varchar(100)');
        if (stripos($gradeType, 'enum(') === 0) {
            preg_match_all("/'([^']+)'/", $gradeType, $allowedGrades);
            if (!in_array($recommendation, $allowedGrades[1] ?? [], true)) {
                // Preserve legacy enum data. The exact new grade is in chair_details.
                $legacy = (string) ($savedRow['chair_recommendation'] ?? '');
                if ($legacy === '' || !in_array($legacy, $allowedGrades[1] ?? [], true)) {
                    throw new DomainException('The legacy chair_recommendation enum cannot store the official recommendation. Review the database column type first.');
                }
                $recommendation = $legacy;
            }
        }
        if ($savedRow !== null) {
            $reviewReset = $assessmentType === 'proposal'
                && $action === 'save'
                && !empty($finalize)
                && ($savedRow['admin_status'] ?? '') === 'returned'
                ? ", admin_status = 'pending'" : '';
            $stmt = $conn->prepare(
                "UPDATE `{$approvalTable}`
         SET chairperson_id = ?,
             chair_statement = ?,
             chair_recommendation = ?,
             chair_status = ?,
             chair_details = ?{$reviewReset}
         WHERE student_id = ?
           AND assessment_type = ? AND attempt_no = {$attemptNo}"
            );
            $stmt->bind_param(
                'sssssss',
                $userId,
                $statement,
                $recommendation,
                $dbStatus,
                $encoded,
                $studentId,
                $assignmentType
            );
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO `{$approvalTable}`
         (student_id, assessment_type, chairperson_id,
          chair_statement, chair_recommendation,
          chair_status, chair_details, attempt_no)
         VALUES (?, ?, ?, ?, ?, ?, ?, {$attemptNo})"
            );
            $stmt->bind_param(
                'sssssss',
                $studentId,
                $assignmentType,
                $userId,
                $statement,
                $recommendation,
                $dbStatus,
                $encoded
            );
        }
        $stmt->execute();
        $stmt->close();
        $conn->commit();
        $transactionStarted = false;
        $movedFile = null;
        primeChairReply(200, $reply, ['finalized' => ($details['state'] ?? '') === 'finalized']);
    } catch (Throwable $e) {
        if ($transactionStarted) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
            }
        }
        if ($movedFile !== null && is_file($movedFile))
            @unlink($movedFile);
        if ($e instanceof DomainException)
            primeChairReply((int) $e->getCode() ?: 409, $e->getMessage());
        error_log('Chairperson assessment: ' . $e->getMessage());
        primeChairReply(500, 'Could not save Chairperson assessment. Check PHP error log.');
    }
}
