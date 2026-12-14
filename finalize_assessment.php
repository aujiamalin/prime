<?php
// ASSESSMENT: EXAMINER SUBMISSION
// Checks the saved rubric and records the examiner's submission.
session_start();

date_default_timezone_set('Asia/Kuala_Lumpur');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ==================================================
// JSON RESPONSE
// ==================================================

function finalizeResponse(int $status, string $message): void
{
    http_response_code($status);

    echo json_encode([
        'success' => $status === 200,
        'message' => $message
    ]);

    exit;
}

// ==================================================
// ASSESSMENT TYPE
// ==================================================

$configs = require __DIR__ . '/assessment_config.php';

$type = $_GET['type'] ?? 'proposal';

if (!is_string($type) || !isset($configs[$type])) {
    finalizeResponse(
        400,
        'This assessment type is not supported.'
    );
}

$currentAssessment = $configs[$type];

$assessmentTable =
    $currentAssessment['storage']['assessment_table'] ?? '';

$marksTable =
    $currentAssessment['storage']['marks_table'] ?? '';

$examinerSchedule =
    $currentAssessment['schedule']['examiner'] ?? '';

$approvalTable = $currentAssessment['storage']['approval_table'] ?? '';
$validatedTables = [$assessmentTable, $marksTable];
if ($type === 'proposal') {
    $validatedTables[] = $approvalTable;
}
foreach ($validatedTables as $tableName) {
    if (
        !is_string($tableName) ||
        !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tableName)
    ) {
        finalizeResponse(
            500,
            'Assessment storage configuration is invalid.'
        );
    }
}

if (!is_string($examinerSchedule) || $examinerSchedule === '') {
    finalizeResponse(
        500,
        'Assessment schedule configuration is missing.'
    );
}
// ==================================================
// REQUEST VALIDATION
// ==================================================

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    finalizeResponse(405, 'Invalid request method.');
}

// Only logged-in Examiners can finalize.
if (
    empty($_SESSION['user_logged_in']) ||
    ($_SESSION['user_role'] ?? '') !== 'examiner'
) {
    finalizeResponse(
        403,
        'Only an Examiner can finalize an assessment.'
    );
}

// Read JSON sent by JavaScript.
$input = json_decode(
    file_get_contents('php://input'),
    true
);

if (!is_array($input)) {
    finalizeResponse(400, 'Invalid request data.');
}

// ==================================================
// SECURITY TOKEN
// ==================================================

$token = $input['csrf_token'] ?? null;

if (
    !is_string($token) ||
    !isset($_SESSION['proposal_csrf']) ||
    !is_string($_SESSION['proposal_csrf']) ||
    !hash_equals($_SESSION['proposal_csrf'], $token)
) {
    finalizeResponse(
        403,
        'Session expired. Refresh the page and try again.'
    );
}

// ==================================================
// STUDENT & EXAMINER
// ==================================================

$studentId = $input['student_id'] ?? null;

if (
    !is_string($studentId) ||
    trim($studentId) === ''
) {
    finalizeResponse(
        422,
        'Please select a student.'
    );
}

$studentId = trim($studentId);

// Examiner identity comes from login session.
$examinerId = (string) ($_SESSION['user_id'] ?? '');

if ($examinerId === '') {
    finalizeResponse(
        403,
        'Examiner login session is missing.'
    );
}

mysqli_report(
    MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT
);

$transactionStarted = false;

try {

    // ==================================================
    // LOAD ASSESSMENT HELPERS
    // ==================================================

    require_once __DIR__ . '/db_conn.php';
    require_once __DIR__ . '/db_data.php';
    require_once __DIR__ . '/assessment_period.php';
    require_once __DIR__ . '/assessment_rubric.php';

    $assignmentType =
        $currentAssessment['assignment_type'] ?? null;

    if (
        !is_string($assignmentType) ||
        $assignmentType === ''
    ) {
        throw new RuntimeException(
            'Assessment configuration is missing.'
        );
    }

    // ==================================================
    // VERIFY STUDENT
    // ==================================================

    $student = getStudentById($studentId);

    if (!$student) {
        throw new DomainException(
            'Student record not found.',
            404
        );
    }

    // ==================================================
    // LOAD OFFICIAL RUBRIC
    // ==================================================

    try {

        $rubricData = loadAssessmentRubric(
            $type,
            $student
        );

    } catch (RuntimeException $e) {

        throw new DomainException(
            'Assessment rubric is not configured for this student.',
            422
        );
    }

    // Get the required criteria codes.
    $requiredCodes = array_map(
        static fn($item): string => (string) $item['code'],
        $rubricData['criteria']
    );

    // Prevent finalizing with an invalid rubric.
    if (
        !$requiredCodes ||
        count($requiredCodes) !==
        count(array_unique($requiredCodes))
    ) {
        throw new RuntimeException(
            'Invalid assessment rubric configuration.'
        );
    }

    // ==================================================
    // START TRANSACTION
    // ==================================================

    $conn->begin_transaction();

    $transactionStarted = true;

    $attemptNo = assertAssessmentAttemptEditable($conn, $studentId, $type, $input['attempt_no'] ?? null);


    // ==================================================
    // CHECK EXAMINER ASSESSMENT PERIOD
    // ==================================================

    $period = getGlobalAssessmentPeriod(
        $conn,
        $examinerSchedule,
        true,
        $type === 'proposal' ? $studentId : ''
    );

    if ($type === 'proposal') {
        $period = getProposalExaminerWindow(
            $period,
            getProposalPresentationPeriod($conn, $studentId, true)
        );
    }
    $presentationDay = !empty($period['presentation_day']);

    if (getProposalPeriodStatus($period) !== 'open') {
        throw new DomainException(
            'Assessment period is not open. Finalize before the deadline.',
            409
        );
    }

    // ==================================================
    // VERIFY EXAMINER ASSIGNMENT
    // ==================================================

    // Only the assigned Examiner can finalize.
    $stmt = $conn->prepare(
        'SELECT assignment_id
         FROM examiner_assignment
         WHERE ' . assessmentLatestSql('examiner_assignment') . ' AND student_id = ?
           AND examiner_id = ?
           AND assessment_type = ?
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->bind_param(
        'sss',
        $studentId,
        $examinerId,
        $assignmentType
    );

    $stmt->execute();

    $assignment = $stmt
        ->get_result()
        ->fetch_assoc();

    $stmt->close();

    if (!$assignment) {
        throw new DomainException(
            'You are not assigned to this student for this assessment.',
            403
        );
    }

    $assignmentId = (int) $assignment['assignment_id'];

    // ==================================================
    // LOAD THE SAVED EXAMINER DRAFT
    // ==================================================

    $stmt = $conn->prepare(
        "SELECT
    assessment_id,
    submission_status,
    signature_file
 FROM `{$assessmentTable}`
 WHERE assignment_id = ?
 LIMIT 1
 FOR UPDATE"
    );

    $stmt->bind_param(
        'i',
        $assignmentId
    );

    $stmt->execute();

    $assessment = $stmt
        ->get_result()
        ->fetch_assoc();

    $stmt->close();

    // Examiner must save their Draft first.
    if (!$assessment) {
        throw new DomainException(
            'No saved assessment found. Please save the Draft first.',
            409
        );
    }

    // Only Draft or Returned assessment can finalize.
    if (
        !in_array(
            $assessment['submission_status'],
            ['draft', 'returned'],
            true
        )
    ) {
        throw new DomainException(
            'This assessment has already been finalized or locked.',
            409
        );
    }

    // ==================================================
    // CHECK THE REQUIRED SIGNATURE OR STAMP
    // ==================================================

    if (
        trim(
            (string) ($assessment['signature_file'] ?? '')
        ) === ''
    ) {
        throw new DomainException(
            'Save the Examiner signature before finalizing.',
            422
        );
    }

    $assessmentId = (int) $assessment['assessment_id'];

    // ==================================================
    // CHECK SAVED RATINGS FOR THE CURRENT SUBMISSIONS
    // ==================================================

    $stmt = $conn->prepare(
        "SELECT criterion_code, rating
 FROM `{$marksTable}`
 WHERE assessment_id = ?"
    );

    $stmt->bind_param(
        'i',
        $assessmentId
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $savedRatings = [];

    while ($row = $result->fetch_assoc()) {

        $code = (string) $row['criterion_code'];

        // Do not allow duplicate criteria.
        if (array_key_exists($code, $savedRatings)) {
            throw new DomainException(
                'Duplicate saved rubric criterion found.',
                422
            );
        }

        $savedRatings[$code] = $row['rating'];
    }

    $stmt->close();

    if ($type === 'proposal' && !$presentationDay) {
        $requiredCodes = array_values(array_filter(
            $requiredCodes,
            static fn(string $code): bool => proposalCriterionIsEditable($code, false)
        ));
        $savedRatings = array_intersect_key($savedRatings, array_flip($requiredCodes));
    }

    // Check the number of saved criteria.
    if (
        count($savedRatings) !== count($requiredCodes)
    ) {
        throw new DomainException(
            'Complete and save all ' .
            count($requiredCodes) .
            ' criteria before finalizing.',
            422
        );
    }

    // Validate every required rating.
    foreach ($requiredCodes as $code) {

        if (
            !array_key_exists($code, $savedRatings) ||
            !in_array(
                (string) $savedRatings[$code],
                ['1', '2', '3', '4', '5'],
                true
            )
        ) {
            throw new DomainException(
                'Criterion ' . $code .
                ' is incomplete. Please save it first.',
                422
            );
        }
    }

    // ==================================================
    // RECORD THE EXAMINER SUBMISSION
    // ==================================================

    // Keep all saved marks, comments and attachments.
    // Only update the submission status.
    $stmt = $conn->prepare(
        "UPDATE `{$assessmentTable}`
 SET submission_status = 'finalized',
     finalized_at = CURRENT_TIMESTAMP
 WHERE assessment_id = ?
   AND submission_status IN ('draft', 'returned')"
    );

    $stmt->bind_param(
        'i',
        $assessmentId
    );

    $stmt->execute();

    $updated = $stmt->affected_rows;

    $stmt->close();

    if ($updated !== 1) {
        throw new RuntimeException(
            'Finalize update failed.'
        );
    }

    // ==================================================
    // 	COMMIT THE SUBMISSION AND RETURN A RESPONSE
    // ==================================================

    $conn->commit();

    $transactionStarted = false;

    finalizeResponse(
        200,
        $type === 'proposal' && !$presentationDay
            ? 'Criteria A–K submitted. Return on presentation day to submit L and M.'
            : 'Assessment submitted successfully.'
    );

    // ==================================================
// EXPECTED VALIDATION ERRORS
// ==================================================

} catch (DomainException $e) {

    if ($transactionStarted && isset($conn)) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
    }

    finalizeResponse(
        (int) $e->getCode(),
        $e->getMessage()
    );

    // ==================================================
// UNEXPECTED SERVER ERRORS
// ==================================================

} catch (Throwable $e) {

    if ($transactionStarted && isset($conn)) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
    }

    error_log(
        'Finalize assessment error: ' . $e->getMessage()
    );

    finalizeResponse(
        500,
        'Unable to finalize. Please check the PHP error log.'
    );
}
