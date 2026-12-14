<?php
// ASSESSMENT: EXAMINER DRAFT SAVE
// Saves rubric ratings, remarks and calculated marks for an assigned examiner.
session_start();
header('Content-Type: application/json; charset=utf-8');

function sendProposalResponse($status, $message, $extra = [])
{
    http_response_code($status);

    echo json_encode(array_merge([
        'success' => ($status === 200),
        'message' => $message
    ], $extra));

    exit;
}
$assessmentConfigs = require __DIR__ . '/assessment_config.php';

$requestedAssessmentType = $_GET['type'] ?? 'proposal';

if (
    !is_string($requestedAssessmentType) ||
    !isset($assessmentConfigs[$requestedAssessmentType])
) {
    sendProposalResponse(
        400,
        'This assessment type is not supported.'
    );
}

$assessmentType = $requestedAssessmentType;
$currentAssessment = $assessmentConfigs[$assessmentType];

$assessmentTable =
    $currentAssessment['storage']['assessment_table'] ?? '';

$marksTable =
    $currentAssessment['storage']['marks_table'] ?? '';

$examinerSchedule =
    $currentAssessment['schedule']['examiner'] ?? '';

/*
 * Table names must come from server configuration,
 * never from POST data.
 */
$approvalTable = $currentAssessment['storage']['approval_table'] ?? '';
$validatedTables = [$assessmentTable, $marksTable];
if ($assessmentType === 'proposal') {
    $validatedTables[] = $approvalTable;
}
foreach ($validatedTables as $tableName) {
    if (
        !is_string($tableName) ||
        !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tableName)
    ) {
        sendProposalResponse(
            500,
            'Assessment storage configuration is invalid.'
        );
    }
}

if (!is_string($examinerSchedule) || $examinerSchedule === '') {
    sendProposalResponse(
        500,
        'Assessment schedule configuration is missing.'
    );
}
// Only POST requests are accepted.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendProposalResponse(405, 'Invalid request method.');
}

// Only logged-in examiners can save.
if (
    empty($_SESSION['user_logged_in']) ||
    $_SESSION['user_role'] !== 'examiner'
) {
    sendProposalResponse(403, 'Only an examiner can save an assessment.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendProposalResponse(400, 'Invalid assessment data.');
}

// Check security token.
$token = $input['csrf_token'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['proposal_csrf']) ||
    !hash_equals($_SESSION['proposal_csrf'], $token)
) {
    sendProposalResponse(403, 'Session expired. Please refresh the page.');
}

$studentId = $input['student_id'] ?? '';

if (!is_string($studentId) || trim($studentId) === '') {
    sendProposalResponse(422, 'Student ID is missing.');
}

$studentId = trim($studentId);

$ratings = $input['ratings'] ?? [];
$remarks = $input['remarks'] ?? [];

if (!is_array($ratings) || !is_array($remarks)) {
    sendProposalResponse(422, 'Invalid rubric data.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    require_once __DIR__ . '/db_conn.php';
    require_once __DIR__ . '/assessment_period.php';

    // Load the official rubric based on the student's faculty.
    require_once __DIR__ . '/db_data.php';
    require_once __DIR__ . '/assessment_rubric.php';

    $assignmentType = $assessmentConfigs[$assessmentType]['assignment_type'] ?? null;

    if (!is_string($assignmentType) || $assignmentType === '') {
        sendProposalResponse(500, 'Assessment configuration is missing.');
    }

    $student = getStudentById($studentId);

    if (!$student) {
        sendProposalResponse(404, 'Student record not found.');
    }

    try {
        $rubricData = loadAssessmentRubric($assessmentType, $student);
        $criteria = $rubricData['criteria'];

    } catch (RuntimeException $e) {
        sendProposalResponse(422, 'Assessment rubric is not configured for this student.');
    }


    $briefComment = $input['brief_comment'] ?? '';

    if (!is_string($briefComment) || strlen($briefComment) > 50000) {
        sendProposalResponse(422, 'Invalid brief comment.');
    }

    $briefComment = trim($briefComment);
    $consent = !empty($input['consent_disclose']) ? 1 : 0;
    // Examiner ID must come from the login session.
    $examinerId = (string) $_SESSION['user_id'];

    // Verify examiner is assigned to this student.
    $assignmentStmt = $conn->prepare(
        "SELECT assignment_id
     FROM examiner_assignment
     WHERE " . assessmentLatestSql('examiner_assignment') . " AND student_id = ?
       AND examiner_id = ?
       AND assessment_type = ?
     LIMIT 1"
    );

    $assignmentStmt->bind_param(
        "sss",
        $studentId,
        $examinerId,
        $assignmentType
    );

    $assignmentStmt->execute();

    $assignment = $assignmentStmt->get_result()->fetch_assoc();

    if (!$assignment) {
        sendProposalResponse(
            403,
            'You are not assigned to this student for Proposal Defense.'
        );
    }

    $assignmentId = (int) $assignment['assignment_id'];

    $conn->begin_transaction();

    $attemptNo = assertAssessmentAttemptEditable($conn, $studentId, $assessmentType, $input['attempt_no'] ?? null);


    $freshAssignment = assessmentRows(
        $conn,
        'SELECT assignment_id FROM examiner_assignment WHERE student_id = ? AND examiner_id = ? AND assessment_type = ? AND attempt_no = ?',
        [$studentId, $examinerId, $assignmentType, $attemptNo]
    )[0] ?? [];
    if ((int) ($freshAssignment['assignment_id'] ?? 0) !== $assignmentId) {
        throw new DomainException('The Examiner assignment changed. Refresh the page.', 409);
    }
    // Lock the assigned student's assessment period while saving.
    $period = getGlobalAssessmentPeriod(
        $conn,
        $examinerSchedule,
        true,
        $assessmentType === 'proposal' ? $studentId : ''
    );

    if ($assessmentType === 'proposal') {
        $period = getProposalExaminerWindow(
            $period,
            getProposalPresentationPeriod($conn, $studentId, true)
        );
    }
    $presentationDay = !empty($period['presentation_day']);

    if (getProposalPeriodStatus($period) !== 'open') {

        $conn->rollback();

        sendProposalResponse(
            409,
            'Assessment period is not open. Changes cannot be saved.'
        );
    }

    // Load and lock the saved assessment for this examiner assignment.
    $checkStmt = $conn->prepare(
        "SELECT assessment_id, submission_status
 FROM `{$assessmentTable}`
 WHERE assignment_id = ?
 FOR UPDATE"
    );

    $checkStmt->bind_param("i", $assignmentId);
    $checkStmt->execute();

    $existing = $checkStmt->get_result()->fetch_assoc();

    // Assessment can reopen a submitted record for the next allowed editing window.
    if (
        $existing &&
        !in_array(
            $existing['submission_status'],
            $assessmentType === 'proposal' ? ['draft', 'returned', 'finalized'] : ['draft', 'returned'],
            true
        )
    ) {
        $conn->rollback();

        sendProposalResponse(
            409,
            'This assessment has been finalized and cannot be edited.'
        );
    }

    if ($assessmentType === 'proposal') {
        // Keep the saved ratings and remarks for criteria outside the current editing window.
        $stored = [];
        if ($existing) {
            $assessmentId = (int) $existing['assessment_id'];
            $saved = $conn->prepare(
                "SELECT criterion_code, rating, remarks FROM `{$marksTable}`
                 WHERE assessment_id = ? FOR UPDATE"
            );
            $saved->bind_param('i', $assessmentId);
            $saved->execute();
            $savedRows = $saved->get_result();
            while ($row = $savedRows->fetch_assoc()) {
                $stored[$row['criterion_code']] = $row;
            }
            $saved->close();
        }
        foreach ($criteria as $criterion) {
            $code = (string) $criterion['code'];
            if (!proposalCriterionIsEditable($code, $presentationDay)) {
                $ratings[$code] = $stored[$code]['rating'] ?? null;
                $remarks[$code] = $stored[$code]['remarks'] ?? '';
            }
        }
    }

    // Calculate marks and totals from the official rubric and saved ratings.
    try {

        $calculated = calculateAssessmentMarks(
            $criteria,
            $ratings,
            $remarks
        );

    } catch (InvalidArgumentException $e) {

        $conn->rollback();
        sendProposalResponse(422, $e->getMessage());
    }

    $componentRows = $calculated['component_rows'];

    $totalAK = $calculated['total_ak'];
    $totalLM = $calculated['total_lm'];

    $grandTotal = $calculated['grand_total'];
    $ratedCount = $calculated['rated_count'];


    $phdUpgrade = getAssessmentPhdUpgrade(
        $assessmentType,
        (float) $grandTotal
    ) ? 1 : 0;

    // Calculate recommendation using the shared grading function.
    $recommendation = getAssessmentRecommendation(
        $assessmentType,
        (float) $grandTotal,
        $ratedCount,
        count($criteria)
    );

    if ($existing) {

        // Save the changes and set the existing record back to draft.
        $assessmentId = (int) $existing['assessment_id'];

        $submissionReset = $assessmentType === 'proposal' && !$presentationDay
            ? ', finalized_at = NULL' : '';
        $updateStmt = $conn->prepare(
            "UPDATE `{$assessmentTable}`
 SET brief_comment = ?,
     consent_disclose = ?,
     phd_upgrade = ?,
     total_ak = ?,
     total_lm = ?,
     grand_total = ?,
     recommendation = ?,
     submission_status = 'draft'{$submissionReset}
 WHERE assessment_id = ?"
        );

        $updateStmt->bind_param(
            "siidddsi",
            $briefComment,
            $consent,
            $phdUpgrade,
            $totalAK,
            $totalLM,
            $grandTotal,
            $recommendation,
            $assessmentId
        );

        $updateStmt->execute();

    } else {

        // Create first draft.
        $insertStmt = $conn->prepare(
            "INSERT INTO `{$assessmentTable}`
 (
    assignment_id,
    brief_comment,
    consent_disclose,
    phd_upgrade,
    total_ak,
    total_lm,
    grand_total,
    recommendation,
    submission_status
 )
 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'draft')"
        );

        $insertStmt->bind_param(
            "isiiddds",
            $assignmentId,
            $briefComment,
            $consent,
            $phdUpgrade,
            $totalAK,
            $totalLM,
            $grandTotal,
            $recommendation
        );

        $insertStmt->execute();

        $assessmentId = $conn->insert_id;
    }

    // Save the rubric details used to calculate these marks
    $criterionSnapshots = [];

    foreach ($criteria as $item) {
        $snapshot = buildAssessmentCriterionSnapshot($item);

        $snapshot['assessment_type'] = $assessmentType;
        $snapshot['rubric_category'] = $rubricData['category'];

        $criterionSnapshots[$item['code']] = json_encode(
            $snapshot,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    }

    // Save each examiner's individual criterion marks and metadata.
    $markStmt = $conn->prepare(
        "INSERT INTO `{$marksTable}`
     (
         assessment_id,
         criterion_code,
         rating,
         weightage,
         component_mark,
         remarks,
         criterion_snapshot
     )
     VALUES (?, ?, ?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE
         rating = VALUES(rating),
         weightage = VALUES(weightage),
         component_mark = VALUES(component_mark),
         remarks = VALUES(remarks),
         criterion_snapshot = VALUES(criterion_snapshot)"
    );

    foreach ($componentRows as $row) {
        [$code, $rating, $weight, $mark, $remark] = $row;

        if (!isset($criterionSnapshots[$code])) {
            throw new RuntimeException(
                'Criterion snapshot is missing: ' . $code
            );
        }

        $snapshotJson = $criterionSnapshots[$code];

        $markStmt->bind_param(
            'isiidss',
            $assessmentId,
            $code,
            $rating,
            $weight,
            $mark,
            $remark,
            $snapshotJson
        );

        $markStmt->execute();
    }

    $markStmt->close();

    // Only commit when everything has saved successfully.
    $conn->commit();

    sendProposalResponse(200, 'Draft saved to MySQL successfully.', [
        'grand_total' => $grandTotal,
        'rated_count' => $ratedCount,
        'recommendation' => $recommendation ?? 'INCOMPLETE'
    ]);

} catch (Throwable $e) {

    if (isset($conn)) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
    }

    if ($e instanceof DomainException)
        sendProposalResponse((int) $e->getCode() ?: 409, $e->getMessage());
    error_log('Proposal draft error: ' . $e->getMessage());

    sendProposalResponse(
        500,
        'Unable to save draft. Please try again.'
    );
}
