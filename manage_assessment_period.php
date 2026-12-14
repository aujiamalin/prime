<?php
// Schedule API used by Assignment Management. It validates and saves
// assessment opening and closing dates, then returns a JSON response.
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json; charset=utf-8');
function periodResponse(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['success' => $code === 200, 'message' => $message]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
    periodResponse(405, 'Invalid request.');
$userRole = $_SESSION['user_role'] ?? '';
if (empty($_SESSION['user_logged_in']) || $userRole !== 'admin') {
    periodResponse(403, 'Admin access required.');
}
// Read the schedule request and check its session token.
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || ($input['action'] ?? '') !== 'save')
    periodResponse(400, 'Invalid request data.');
$token = $input['csrf_token'] ?? null;
if (!is_string($token) || empty($_SESSION['proposal_csrf']) || !hash_equals($_SESSION['proposal_csrf'], $token)) {
    periodResponse(403, 'Session expired.');
}
require_once __DIR__ . '/assessment_period.php';
$type = $input['assessment_type'] ?? 'Proposal Defense';
$stage = $input['stage'] ?? 'examiner';
$config = getAssessmentScheduleConfig();
if (!is_string($type) || !is_string($stage) || !isset($config[$type][$stage])) {
    periodResponse(422, 'Invalid assessment type or stage.');
}
$isProposal = $type === 'Proposal Defense';
$isProgress = $type === 'Progress Report';
$studentId = $input['student_id'] ?? '';
$semesterKey = $isProgress ? ($input['semester_key'] ?? '') : '';
if (!is_string($studentId)) {
    periodResponse(422, 'Invalid student selection.');
}

if ($isProgress) {
    // One schedule per semester and role applies to all students.
    $studentId = '';
} elseif ($studentId === '') {
    periodResponse(422, 'Please select a student.');
}
if ($isProgress && (!is_string($semesterKey) || $semesterKey === '')) {
    periodResponse(422, 'The student has no current semester.');
}
// Parse the dates submitted by the schedule form.
$timezone = new DateTimeZone('Asia/Kuala_Lumpur');
$format = $isProgress ? 'Y-m-d\TH:i' : 'Y-m-d';
$parseDate = static function ($value) use ($format, $timezone): ?DateTimeImmutable {
    if (!is_string($value))
        return null;
    $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $timezone);
    return $date && $date->format($format) === $value ? $date : null;
};
$openDate = $parseDate($input['opens_at'] ?? null);
$closeDate = $parseDate($input['closes_at'] ?? null);
if (!$closeDate || (!$openDate && !($isProposal && $stage === 'chairperson'))) {
    periodResponse(422, 'Select a valid opening and closing date.');
}
if (!$isProgress)
    // Keep the selected closing date open through the end of that day.
    $closeDate = $closeDate->modify('+1 day');
$adminId = (string) ($_SESSION['user_id'] ?? '');
$transactionStarted = false;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require_once __DIR__ . '/db_conn.php';
    require_once __DIR__ . '/db_data.php';
    $students = getStudentsByRole($userRole, $adminId);
    if (!$isProgress && !isset($students[$studentId])) {
        periodResponse(422, 'Please select a valid student.');
    }
    if ($isProgress) {
        $semester = getCurrentAcademicSemester($conn);
        if (($semester['key'] ?? '') !== $semesterKey || empty($semester['end'])) {
            periodResponse(409, 'The current semester has changed. Please refresh.');
        }
    } else {
        require_once __DIR__ . '/chair_assessment_api.php';
        $stageState = getCurrentAssignmentStage($conn, $studentId);
        if ($stageState['assessment'] !== $type)
            periodResponse(409, 'The current assessment has changed. Please refresh.');
    }
    $conn->begin_transaction();
    $transactionStarted = true;
    if (!$isProgress) {
        $attemptKey = assessmentAttemptKey($type);
        if ($attemptKey !== null)
            assertAssessmentAttemptEditable($conn, $studentId, $attemptKey, $input['attempt_no'] ?? null);
    }
    // Lock the saved periods while checking the new schedule.
    $readPeriod = $conn->prepare(
        'SELECT assessment_at, opens_at, closes_at FROM assessment_periods
         WHERE assessment_type = ? AND student_id = ? AND semester_key = ? FOR UPDATE'
    );
    $readKey = '';
    $readPeriod->bind_param('sss', $readKey, $studentId, $semesterKey);
    $assessmentAt = null;
    if (!$isProgress) {
        $readKey = 'Date - ' . $type;
        $readPeriod->execute();
        $dateRow = $readPeriod->get_result()->fetch_assoc();
        $assessmentAt = $dateRow['assessment_at'] ?? null;
        if ($assessmentAt === null)
            throw new DomainException('Save the assessment date first.', 409);
    }
    $existing = [];
    foreach ($config[$type] as $role => $periodKey) {
        $readKey = $periodKey;
        $readPeriod->execute();
        $existing[$role] = $readPeriod->get_result()->fetch_assoc() ?: null;
    }
    $readPeriod->close();
    if ($isProposal && $stage === 'chairperson')
        $openDate = new DateTimeImmutable($assessmentAt, $timezone);
    $now = new DateTimeImmutable('now', $timezone);
    $openDb = $openDate->format('Y-m-d H:i:s');
    $closeDb = $closeDate->format('Y-m-d H:i:s');
    if ($closeDate <= $openDate || $closeDate <= $now) {
        throw new DomainException('Closing must be after opening and in the future.', 422);
    }
    $earliestOpening = $isProgress ? $now->modify('+1 minute')->format('Y-m-d H:i:00') : $now->format('Y-m-d 00:00:00');
    $savedOpening = $existing[$stage]['opens_at'] ?? null;
    $automaticOpening = $isProposal && $stage === 'chairperson';
    if ($openDb < $earliestOpening && $openDb !== $savedOpening && !$automaticOpening) {
        throw new DomainException('Opening date cannot be in the past.', 422);
    }
    if ($isProposal) {
        if ($stage === 'examiner' && $closeDb > $assessmentAt) {
            throw new DomainException('The Examiner early period must close before the presentation. Select an earlier closing date.', 422);
        }
    } elseif ($isProgress) {
        if ($closeDb > $semester['end'])
            throw new DomainException('Closing cannot be after the semester ends.', 422);
        if ($stage === 'supervisor' && $existing['student'] === null)
            throw new DomainException('Save the Student schedule first.', 409);
    } elseif ($stage === 'chairperson') {
        $examinerClosing = $existing['examiner']['closes_at'] ?? null;
        if ($examinerClosing === null)
            throw new DomainException('Set Examiner schedule first.', 409);
        if ($openDb < $examinerClosing)
            throw new DomainException('Chairperson opening must be on or after Examiner closing.', 422);
    } elseif ($stage === 'examiner') {
        $chairOpening = $existing['chairperson']['opens_at'] ?? null;
        if ($chairOpening !== null && $closeDb > $chairOpening)
            throw new DomainException('Examiner closing cannot overlap Chairperson opening.', 422);
    }
    // Save the validated schedule and record which admin made the change.
    $assessmentKey = $config[$type][$stage];
    $stmt = $conn->prepare(
        'INSERT INTO assessment_periods 
        (assessment_type, student_id, 
        semester_key, opens_at, closes_at, updated_by)
         VALUES (?, ?, ?, ?, ?, ?) 
         ON DUPLICATE KEY UPDATE 
         opens_at = VALUES(opens_at), 
         closes_at = VALUES(closes_at),
        updated_by = VALUES(updated_by)'
    );
    $stmt->bind_param(
        'ssssss',
        $assessmentKey,
        $studentId,
        $semesterKey,
        $openDb,
        $closeDb,
        $adminId
    );
    $stmt->execute();
    $stmt->close();
    $conn->commit();
    $transactionStarted = false;
    periodResponse(200, 'Schedule saved successfully.');
} catch (DomainException $e) {
    if ($transactionStarted)
        $conn->rollback();
    periodResponse((int) $e->getCode() ?: 409, $e->getMessage());
} catch (Throwable $e) {
    if ($transactionStarted)
        $conn->rollback();
    error_log('Assessment schedule error: ' . $e->getMessage());
    periodResponse(500, 'Unable to save schedule. Check PHP error log.');
}
