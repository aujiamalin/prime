<?php
// Assignment Management page for the CGS admin. It manages assessor assignments,
// assessment dates, and the academic calendar.
session_start();

if (empty($_SESSION['user_logged_in'])) {
    header('Location: index.php');
    exit;
}

$userRole = $_SESSION['user_role'] ?? '';

if ($userRole !== 'admin') {
    http_response_code(403);
    exit('Access denied. Admin only.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/db_data.php';
require_once __DIR__ . '/assessment_period.php';
require_once __DIR__ . '/student_selector.php';
date_default_timezone_set('Asia/Kuala_Lumpur');

function assignmentEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function getSavedExaminerSlots(
    mysqli $conn,
    string $studentId,
    string $assessmentType
): array {
    $configs = require __DIR__ . '/assessment_config.php';
    $selectedConfig = null;

    foreach ($configs as $config) {
        if (($config['assignment_type'] ?? '') === $assessmentType) {
            $selectedConfig = $config;
            break;
        }
    }

    // An assessment without a configuration has no active rubric.
    if ($selectedConfig === null) {
        return [];
    }

    $assessmentTable =
        $selectedConfig['storage']['assessment_table'] ?? '';
    $marksTable =
        $selectedConfig['storage']['marks_table'] ?? '';

    foreach ([$assessmentTable, $marksTable] as $table) {
        if (
            !is_string($table) ||
            !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)
        ) {
            throw new RuntimeException(
                'Invalid assessment storage configuration.'
            );
        }
    }

    $stmt = $conn->prepare(
        "SELECT DISTINCT ea.examiner_no
         FROM examiner_assignment ea
         JOIN `{$assessmentTable}` p
           ON p.assignment_id = ea.assignment_id
         WHERE " . assessmentLatestSql('ea') . " AND ea.student_id = ?
           AND ea.assessment_type = ?
           AND (
               p.submission_status = 'finalized'
               OR TRIM(COALESCE(p.brief_comment, '')) <> ''
               OR EXISTS (
                   SELECT 1
                   FROM `{$marksTable}` m
                   WHERE m.assessment_id = p.assessment_id
               )
           )"
    );
    $stmt->bind_param('ss', $studentId, $assessmentType);
    $stmt->execute();

    $slots = [];
    $rows = $stmt->get_result();

    while ($row = $rows->fetch_assoc()) {
        $slots[(int) $row['examiner_no']] = true;
    }

    $stmt->close();
    return $slots;
}

/**
 * Existing Chairperson decision storage is independent of Examiner work.
 * A default/pending row without actual content does not lock the Chair.
 */
function chairpersonHasSavedWork(
    mysqli $conn,
    string $studentId
): bool {
    $configs = require __DIR__ . '/assessment_config.php';
    $checkedTables = [];

    foreach ($configs as $config) {
        $table = $config['storage']['approval_table'] ?? '';

        if (
            !is_string($table) ||
            !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)
        ) {
            throw new RuntimeException(
                'Invalid approval table configuration.'
            );
        }

        if (isset($checkedTables[$table])) {
            continue;
        }
        $checkedTables[$table] = true;

        $stmt = $conn->prepare(
            "SELECT 1
             FROM `{$table}`
             WHERE " . assessmentLatestSql($table) . " AND student_id = ?
               AND (
                   TRIM(COALESCE(chair_statement, '')) <> ''
                   OR TRIM(COALESCE(
                       chair_recommendation, ''
                   )) <> ''
                   OR COALESCE(chair_status, '') NOT IN
                       ('', 'pending', 'not_started')
               )
             LIMIT 1"
        );
        $stmt->bind_param('s', $studentId);
        $stmt->execute();
        $hasWork = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();

        if ($hasWork) {
            return true;
        }
    }

    return false;
}


if (empty($_SESSION['assignment_csrf'])) {
    $_SESSION['assignment_csrf'] = bin2hex(random_bytes(32));
}

$adminId = (string) ($_SESSION['user_id'] ?? '');
$students = getStudentsByRole($userRole, $adminId);

// Get Examiners
$examiners = $conn->query(
    "SELECT examiner_id, examiner_name
     FROM Examiner
     ORDER BY examiner_name"
)->fetch_all(MYSQLI_ASSOC);

// Get Supervisors
$supervisors = $conn->query(
    "SELECT staff_id, supervisor_name
     FROM supervisor
     ORDER BY supervisor_name"
)->fetch_all(MYSQLI_ASSOC);

// Get Chairpersons
$chairpersons = $conn->query(
    "SELECT staff_id, chairperson_name
     FROM chairperson
     ORDER BY chairperson_name"
)->fetch_all(MYSQLI_ASSOC);

// Lookup arrays
$examinerIds = array_fill_keys(
    array_column($examiners, 'examiner_id'),
    true
);

$supervisorNames = array_column(
    $supervisors,
    'supervisor_name',
    'staff_id'
);

$chairpersonNames = array_column(
    $chairpersons,
    'chairperson_name',
    'staff_id'
);

// Assessment types
$assessmentOptions = [
    'Proposal Defense' => 'Proposal Defense',
    'Upgrading' => 'Upgrading',
    'Pre-Viva' => 'Pre-Viva',
    'Oral Examination (Viva Voce)' => 'Viva Voce',
    'Re-Viva' => 'Re-Viva'
];

$isPost = (
    $_SERVER['REQUEST_METHOD'] ?? 'GET'
) === 'POST';

// Selected student
$selectedStudentId = $isPost
    ? ($_POST['student_id'] ?? '')
    : ($_GET['student_id'] ?? '');

if (!is_string($selectedStudentId)) {
    $selectedStudentId = '';
}

if (!$isPost && !isset($students[$selectedStudentId])) {
    $selectedStudentId = (string) (
        array_key_first($students) ?? ''
    );
}
if (isset($students[$selectedStudentId])) {
    $roleStmt = $conn->prepare(
        'SELECT supervisor_id, chairperson_id
         FROM student
         WHERE student_id = ?'
    );
    $roleStmt->bind_param('s', $selectedStudentId);
    $roleStmt->execute();
    $studentRoles = $roleStmt->get_result()->fetch_assoc() ?? [];
    $roleStmt->close();

    $blockedExaminerIds = [
        (string) ($studentRoles['supervisor_id'] ?? ''),
        (string) ($studentRoles['chairperson_id'] ?? ''),
    ];

    $examiners = array_filter(
        $examiners,
        static fn(array $examiner): bool => !in_array(
            (string) $examiner['examiner_id'],
            $blockedExaminerIds,
            true
        )
    );
}
$managementView = $_GET['view'] ?? 'assignments';

if (!in_array($managementView, ['assignments', 'schedule', 'semesters'], true)) {
    $managementView = 'assignments';
}

$semesterError = '';
$academicCalendar = [];
$academicSession = '';
$semesterNumber = '1';
$semesterStart = '';
$semesterEnd = '';
$editingSemester = null;

// Load the academic calendar and process semester changes.
if ($managementView === 'semesters') {
    if ($isPost) {
        $token = $_POST['csrf_token'] ?? '';
        $sessionInput = $_POST['academic_session'] ?? '';
        $semesterInput = $_POST['semester_number'] ?? '';
        $startInput = $_POST['start_date'] ?? '';
        $endInput = $_POST['end_date'] ?? '';

        $academicSession = is_string($sessionInput) ? trim($sessionInput) : '';
        $semesterNumber = is_string($semesterInput) ? $semesterInput : '';
        $semesterStart = is_string($startInput) ? $startInput : '';
        $semesterEnd = is_string($endInput) ? $endInput : '';

        $tz = new DateTimeZone('Asia/Kuala_Lumpur');
        $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $semesterStart, $tz);
        $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $semesterEnd, $tz);
        $datesValid = $startDate && $endDate
            && $startDate->format('Y-m-d') === $semesterStart
            && $endDate->format('Y-m-d') === $semesterEnd;

        if (!is_string($token) || !hash_equals($_SESSION['assignment_csrf'], $token)) {
            http_response_code(403);
            $semesterError = 'Please refresh the page and try again.';
        } elseif (
            !preg_match('/^([0-9]{4})\/([0-9]{4})$/D', $academicSession, $years) ||
            (int) $years[2] !== (int) $years[1] + 1
        ) {
            $semesterError = 'Enter an academic session such as 2026/2027.';
        } elseif (!in_array($semesterNumber, ['1', '2'], true)) {
            $semesterError = 'Please select Semester 1 or Semester 2.';
        } elseif (!$datesValid) {
            $semesterError = 'Select a valid start date and end date.';
        } elseif ($endDate < $startDate) {
            $semesterError = 'End date must be on or after the start date.';
        } else {
            try {
                $semesterKeyToSave = progressSemesterKey($academicSession, (int) $semesterNumber);
                $startDb = $startDate->format('Y-m-d 00:00:00');
                $endDb = $endDate->format('Y-m-d 23:59:59');

                $stmt = $conn->prepare(
                    "SELECT semester_key
                     FROM assessment_periods
                     WHERE assessment_type = 'Academic Semester'
                       AND student_id = ''
                       AND semester_key <> ?
                       AND opens_at <= ?
                       AND closes_at >= ?
                     LIMIT 1"
                );
                $stmt->bind_param('sss', $semesterKeyToSave, $endDb, $startDb);
                $stmt->execute();
                $overlap = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($overlap) {
                    $semesterError = 'These dates overlap another semester. Adjust the other semester first.';
                } else {
                    $stmt = $conn->prepare(
                        "INSERT INTO assessment_periods
                            (assessment_type, student_id, semester_key,
                             opens_at, closes_at, updated_by)
                         VALUES ('Academic Semester', '', ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                            opens_at = VALUES(opens_at),
                            closes_at = VALUES(closes_at),
                            updated_by = VALUES(updated_by)"
                    );
                    $stmt->bind_param('ssss', $semesterKeyToSave, $startDb, $endDb, $adminId);
                    $stmt->execute();
                    $stmt->close();

                    $savedFlag = ($_POST['editing_key'] ?? '') === $semesterKeyToSave ? 'semester_updated' : 'semester';
                    header('Location: assignment_management.php?view=semesters&saved=' . $savedFlag, true, 303);
                    exit;
                }
            } catch (mysqli_sql_exception $e) {
                error_log('Academic calendar: ' . $e->getMessage());
                $semesterError = 'Unable to save the academic semester.';
            }
        }
    }

    try {
        $academicCalendar = array_reverse(getAcademicCalendar($conn), true);
    } catch (mysqli_sql_exception $e) {
        error_log('Load academic calendar: ' . $e->getMessage());
        if ($semesterError === '') {
            $semesterError = 'Unable to load the academic calendar.';
        }
    }

    // Edit an existing semester: keep its session and number, change only the dates.
    $editKey = $isPost ? ($_POST['editing_key'] ?? '') : ($_GET['edit'] ?? '');
    if (is_string($editKey) && isset($academicCalendar[$editKey])) {
        $editingSemester = $academicCalendar[$editKey];
        if (!$isPost) {
            $academicSession = $editingSemester['session'];
            $semesterNumber = (string) $editingSemester['number'];
            $semesterStart = substr((string) $editingSemester['start'], 0, 10);
            $semesterEnd = substr((string) $editingSemester['end'], 0, 10);
        }
    }
}

// Research milestones follow the student's approved result.
require_once __DIR__ . '/chair_assessment_api.php';
$currentAssessment = '';
$needsReschedule = false;
if ($managementView !== 'semesters' && isset($students[$selectedStudentId])) {
    $stageState = getCurrentAssignmentStage($conn, $selectedStudentId);
    $currentAssessment = $stageState['assessment'];
    $needsReschedule = $stageState['reschedule'];
}
$upgradeEligibility = 'Pending';

if ($managementView === 'assignments' && isset($students[$selectedStudentId])) {
    $proposalDecision = primeChairReadDecision(
        $conn,
        $selectedStudentId,
        false,
        'proposal'
    );

    if (($proposalDecision['admin_status'] ?? '') === 'approved') {
        $details = $proposalDecision['details'] ?? [];
        $average = $details['average'] ?? null;
        $recommendation = strtoupper(trim((string) (
            $details['recommendation']
            ?? $proposalDecision['chair_recommendation']
            ?? ''
        )));

        if (is_numeric($average) && $recommendation !== '') {
            $passed = in_array($recommendation, [
                'PASS',
                'PASS WITHOUT AMENDMENT',
                'PASS WITH MINOR AMENDMENT',
                'PASS WITH MAJOR AMENDMENT',
            ], true);

            $upgradeEligibility = $passed && (float) $average >= 85
                ? 'YES'
                : 'NO';
        }
    }
}
$isUpgradingSelected = false;

if ($managementView === 'assignments' && isset($students[$selectedStudentId])) {
    if ($isPost && isset($_POST['select_upgrading'])) {
        $token = $_POST['csrf_token'] ?? '';

        if (!is_string($token) || !hash_equals($_SESSION['assignment_csrf'], $token)) {
            http_response_code(403);
            exit('Please refresh the page and try again.');
        }

        if ($upgradeEligibility !== 'YES') {
            http_response_code(409);
            exit('This student is not eligible for upgrading.');
        }

        $stmt = $conn->prepare(
            'UPDATE `Student` SET upgrading_selected = 1 WHERE student_id = ?'
        );
        $stmt->bind_param('s', $selectedStudentId);
        $stmt->execute();
        $stmt->close();

        header('Location: assignment_management.php?' . http_build_query([
            'view' => 'assignments',
            'student_id' => $selectedStudentId,
        ]), true, 303);
        exit;
    }

    $stmt = $conn->prepare(
        'SELECT upgrading_selected FROM `Student` WHERE student_id = ?'
    );
    $stmt->bind_param('s', $selectedStudentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $isUpgradingSelected = $upgradeEligibility === 'YES'
        && (int) ($row['upgrading_selected'] ?? 0) === 1;
}
$assessmentType = $currentAssessment ?: 'Proposal Defense';
if (
    $isPost && in_array($managementView, ['assignments', 'schedule'], true) &&
    ($currentAssessment === '' || ($_POST['assessment_type'] ?? '') !== $currentAssessment)
) {
    http_response_code(409);
    exit('The current assessment has changed. Refresh Assignment Management.');
}

// Choose the schedule for the current assessment or the selected semester.
$scheduleConfig = getAssessmentScheduleConfig();
$isRecurringSchedule = $managementView === 'schedule'
    && ($_GET['schedule_assessment_type'] ?? '') === 'Progress Report';
$scheduleAssessmentType = $assessmentType;

if ($isRecurringSchedule) {
    $scheduleAssessmentType = 'Progress Report';
} elseif (!empty($isUpgradingSelected)) {
    $scheduleAssessmentType = 'Upgrading';
}
// Every schedule is picked by date only; closing stays open through that whole day.
$scheduleDateOnly = true;
if (
    $isPost && $managementView === 'schedule' && isset($_POST['save_assessment_date']) &&
    ($_POST['scheduled_assessment_type'] ?? '') !== $scheduleAssessmentType
) {
    http_response_code(409);
    exit('The current assessment has changed. Refresh Assessment Schedule.');
}

$scheduleStageLabels = [
    'examiner' => 'Examiner',
    'chairperson' => 'Chairperson',
    'student' => 'Student',
    'supervisor' => 'Supervisor (SV)'
];
$scheduleSelectedStage = $_GET['schedule_stage'] ?? '';
if (
    !is_string($scheduleSelectedStage) ||
    !isset($scheduleConfig[$scheduleAssessmentType][$scheduleSelectedStage])
) {
    $scheduleSelectedStage = array_key_first($scheduleConfig[$scheduleAssessmentType]);
}

$currentSemesterLabel = '';
$currentSemesterKey = '';
$progressSemesterEnd = '';
$currentSemester = null;

if (
    $managementView === 'schedule'
    && $scheduleAssessmentType === 'Progress Report'
) {
    $currentSemester = getCurrentAcademicSemester($conn);
    $currentSemesterKey = $currentSemester['key'] ?? '';
    $currentSemesterLabel = $currentSemester['label'] ?? '';
    $progressSemesterEnd = $currentSemester['end'] ?? '';
}
$isProgressSchedule = $scheduleAssessmentType === 'Progress Report';
$dateSemesterKey = $isProgressSchedule ? $currentSemesterKey : '';

// Decide when the admin can save an assessment date.
$canSetAssessmentDate = $managementView === 'schedule'
    && ($isRecurringSchedule || $currentAssessment !== '')
    && ($isProgressSchedule || isset($students[$selectedStudentId]))
    && (!$isProgressSchedule || $dateSemesterKey !== '');

$assessmentDateValue = '';
$assessmentDateError = '';

if ($canSetAssessmentDate && !$isProgressSchedule) {
    $assessmentDateKey = 'Date - ' . $scheduleAssessmentType;

    try {
        if ($isPost && isset($_POST['save_assessment_date'])) {
            $token = $_POST['csrf_token'] ?? '';
            $rawDate = $_POST['assessment_at'] ?? '';

            $date = is_string($rawDate)
                ? DateTimeImmutable::createFromFormat(
                    '!Y-m-d',
                    $rawDate,
                    new DateTimeZone('Asia/Kuala_Lumpur')
                )
                : false;

            if (!is_string($token) || !hash_equals($_SESSION['assignment_csrf'], $token)) {
                $assessmentDateError = 'Please refresh the page and try again.';
            } elseif (!$date || $date->format('Y-m-d') !== $rawDate) {
                $assessmentDateError = 'Please select a valid date.';
            } else {
                $conn->begin_transaction();
                assessmentRows($conn, 'SELECT student_id FROM student WHERE student_id = ? FOR UPDATE', [$selectedStudentId]);
                $attemptKey = assessmentAttemptKey($scheduleAssessmentType);
                if ($attemptKey !== null)
                    beginNextAssessmentAttempt($conn, $selectedStudentId, $attemptKey, $_POST['attempt_no'] ?? null);
                $dateForDb = $date->format('Y-m-d H:i:s');

                $stmt = $conn->prepare(
                    'INSERT INTO assessment_periods
                        (assessment_type, student_id, semester_key,
                         assessment_at, opens_at, closes_at, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        assessment_at = VALUES(assessment_at),
                        opens_at = VALUES(opens_at),
                        closes_at = VALUES(closes_at),
                        updated_by = VALUES(updated_by)'
                );
                $stmt->bind_param(
                    'sssssss',
                    $assessmentDateKey,
                    $selectedStudentId,
                    $dateSemesterKey,
                    $dateForDb,
                    $dateForDb,
                    $dateForDb,
                    $adminId
                );
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                header('Location: assignment_management.php?' . http_build_query([
                    'view' => 'schedule',
                    'student_id' => $selectedStudentId,
                    'schedule_assessment_type' => $scheduleAssessmentType,
                    'date_saved' => '1',
                ]), true, 303);
                exit;
            }
        }

        $stmt = $conn->prepare(
            'SELECT assessment_at
             FROM assessment_periods
             WHERE assessment_type = ? AND student_id = ? AND semester_key = ?'
        );
        $stmt->bind_param('sss', $assessmentDateKey, $selectedStudentId, $dateSemesterKey);
        $stmt->execute();
        $savedDate = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!empty($savedDate['assessment_at'])) {
            $assessmentDateValue = date('Y-m-d', strtotime($savedDate['assessment_at']));
        }
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Assessment date: ' . $e->getMessage());
        $assessmentDateError = $e instanceof DomainException ? $e->getMessage() : 'Unable to load or save the assessment date.';
    }
}

$progressSemesterLimit = $progressSemesterEnd === '' ? ''
    : date('Y-m-d', strtotime($progressSemesterEnd));

$globalSchedules = [];
if ($managementView === 'schedule') {
    if (empty($_SESSION['proposal_csrf'])) {
        $_SESSION['proposal_csrf'] = bin2hex(random_bytes(32));
    }

    foreach ($scheduleConfig[$scheduleAssessmentType] as $stage => $periodKey) {
        $period = null;
        if ($canSetAssessmentDate && ($isProgressSchedule || $assessmentDateValue !== '')) {
            $stmt = $conn->prepare(
                'SELECT opens_at, closes_at FROM assessment_periods
                 WHERE assessment_type = ? AND student_id = ? AND semester_key = ?'
            );
            $scheduleStudentId = $isProgressSchedule ? '' : $selectedStudentId;
$stmt->bind_param('sss', $periodKey, $scheduleStudentId, $dateSemesterKey);
            $stmt->execute();
            $period = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
        $dateOnly = $scheduleDateOnly;
        $openingDisplay = $period ? strtotime($period['opens_at']) : null;
        $closingDisplay = $period ? strtotime($period['closes_at']) : null;
        if ($dateOnly && $closingDisplay !== null && date('H:i:s', $closingDisplay) === '00:00:00') {
            $closingDisplay = strtotime('-1 day', $closingDisplay);
        }
        if ($scheduleAssessmentType === 'Proposal Defense' && $stage === 'chairperson' && $assessmentDateValue !== '') {
            $openingDisplay = strtotime($assessmentDateValue);
        }
        $globalSchedules[$stage] = [
            'opens_at' => $period
                ? date('Y-m-d\TH:i', strtotime($period['opens_at'])) : '',
            'closes_at' => $period
                ? date('Y-m-d\TH:i', strtotime($period['closes_at'])) : '',
            'opening_display' => $openingDisplay !== null
                ? date($dateOnly ? 'Y-m-d' : 'Y-m-d\TH:i', $openingDisplay) : '',
            'closing_display' => $closingDisplay !== null
                ? date($dateOnly ? 'Y-m-d' : 'Y-m-d\TH:i', $closingDisplay) : '',
            'opening_label' => $openingDisplay !== null
                ? date($dateOnly ? 'd M Y' : 'd M Y, h:i A', $openingDisplay) : 'Not scheduled',
            'closing_label' => $closingDisplay !== null
                ? date($dateOnly ? 'd M Y' : 'd M Y, h:i A', $closingDisplay) : 'Not scheduled',
            'status' => getProposalPeriodStatus($period)
        ];
    }
}

$error = '';

// =====================================================
// SAVE ASSIGNMENT / EDIT ASSIGNMENT
// =====================================================

if ($isPost && $managementView === 'assignments') {

    $kind = $_POST['assignment_kind'] ?? '';

    // Detect Edit Examiner action
    if (isset($_POST['edit_examiner_no'])) {
        $kind = 'examiner_replace';
    }

    $token = $_POST['csrf_token'] ?? null;

    if (!isset($students[$selectedStudentId])) {

        $error = 'Please select a valid student.';

    } elseif (
        !is_string($token) ||
        !hash_equals(
            $_SESSION['assignment_csrf'],
            $token
        )
    ) {

        $error = 'Session expired. Refresh the page and try again.';

    } elseif (
        !is_string($kind) ||
        !in_array(
            $kind,
            [
                'supervisor',
                'chairperson',
                'examiner',
                'examiner_replace'
            ],
            true
        )
    ) {

        $error = 'Invalid assignment action.';

    } else {

        $inTransaction = false;

        try {

            $conn->begin_transaction();
            $inTransaction = true;

            // Lock selected student
            $stmt = $conn->prepare(
                "SELECT supervisor_id, chairperson_id
                 FROM student
                 WHERE student_id = ?
                 FOR UPDATE"
            );

            $stmt->bind_param(
                's',
                $selectedStudentId
            );

            $stmt->execute();

            $currentStudent = $stmt
                ->get_result()
                ->fetch_assoc();

            if (!$currentStudent) {
                throw new InvalidArgumentException(
                    'Student not found.'
                );
            }
            foreach (['supervisor_id', 'chairperson_id'] as $roleColumn) {
    $assignedStaffId = (string) ($currentStudent[$roleColumn] ?? '');
    if ($assignedStaffId !== '') {
        unset($examinerIds[$assignedStaffId]);
    }
}

            $attemptNo = 1;
            $attemptKey = assessmentAttemptKey($assessmentType);
            if ($kind !== 'supervisor' && $attemptKey !== null) {
                $attemptNo = beginNextAssessmentAttempt($conn, $selectedStudentId, $attemptKey, $_POST['attempt_no'] ?? null);
            }
            // ==========================================
            // SUPERVISOR / CHAIRPERSON ASSIGNMENT & EDIT
            // ==========================================

            if (
                $kind === 'supervisor' ||
                $kind === 'chairperson'
            ) {

                $column = $kind === 'supervisor'
                    ? 'supervisor_id'
                    : 'chairperson_id';

                $availableNames = $kind === 'supervisor'
                    ? $supervisorNames
                    : $chairpersonNames;

                $newStaffId = $_POST['staff_id'] ?? '';
                $expectedId = $_POST['expected_staff_id'] ?? '';

                $currentId = trim(
                    (string) ($currentStudent[$column] ?? '')
                );

                if ($kind === 'supervisor' && $currentId !== '') {
                    throw new InvalidArgumentException(
                        'Supervisor is already assigned in the student record.'
                    );
                }

                // Validate selected staff
                if (
                    !is_string($newStaffId) ||
                    !isset($availableNames[$newStaffId])
                ) {
                    throw new InvalidArgumentException(
                        'Please select a registered ' . $kind . '.'
                    );
                }

                // Prevent changes from an outdated page
                if (
                    !is_string($expectedId) ||
                    $expectedId !== $currentId
                ) {
                    throw new InvalidArgumentException(
                        'Assignment has changed. Please refresh the page.'
                    );
                }

                // Prevent saving the same person again
                if ($newStaffId === $currentId) {
                    throw new InvalidArgumentException(
                        'Please select a different ' . $kind . '.'
                    );
                }
$otherRoleColumn = $kind === 'supervisor'
    ? 'chairperson_id'
    : 'supervisor_id';

$existingExaminers = getExaminersByStudent(
    $selectedStudentId,
    $assessmentType
);

if (
    $newStaffId === (string) ($currentStudent[$otherRoleColumn] ?? '')
    || in_array(
        $newStaffId,
        array_map('strval', array_column($existingExaminers, 'examiner_id')),
        true
    )
) {
    throw new InvalidArgumentException(
        'This person already has another role for this student in the current assessment.'
    );
}
                // Update Student relationship
                $stmt = $conn->prepare(
                    "UPDATE student
                     SET {$column} = ?
                     WHERE student_id = ?"
                );

                $stmt->bind_param(
                    'ss',
                    $newStaffId,
                    $selectedStudentId
                );

                $stmt->execute();

                // ==========================================
                // EDIT EXISTING EXAMINER
                // ==========================================

            } elseif ($kind === 'examiner_replace') {

                $slotInput = $_POST['edit_examiner_no'] ?? null;

                if (
                    !is_string($slotInput) ||
                    !in_array($slotInput, ['1', '2', '3'], true)
                ) {
                    throw new InvalidArgumentException(
                        'Invalid Examiner slot.'
                    );
                }

                $slot = (int) $slotInput;

                $replacementInputs =
                    $_POST['replacement_examiner'] ?? [];

                if (!is_array($replacementInputs)) {
                    throw new InvalidArgumentException(
                        'Invalid replacement data.'
                    );
                }

                $newExaminerId =
                    $replacementInputs[$slot] ?? '';

                if (
                    !is_string($newExaminerId) ||
                    !isset($examinerIds[$newExaminerId])
                ) {
                    throw new InvalidArgumentException(
                        'Please select a registered replacement Examiner.'
                    );
                }

                // Get existing assignments
                $stmt = $conn->prepare(
                    "SELECT
                        assignment_id,
                        examiner_no,
                        examiner_id
                     FROM examiner_assignment
                     WHERE " . assessmentLatestSql('examiner_assignment') . " AND student_id = ?
                       AND assessment_type = ?
                     FOR UPDATE"
                );

                $stmt->bind_param(
                    'ss',
                    $selectedStudentId,
                    $assessmentType
                );

                $stmt->execute();

                $existing = $stmt
                    ->get_result()
                    ->fetch_all(MYSQLI_ASSOC);

                $target = null;

                foreach ($existing as $row) {

                    if (
                        (int) $row['examiner_no'] === $slot
                    ) {
                        $target = $row;
                    }

                    if (
                        $row['examiner_id'] === $newExaminerId
                    ) {
                        throw new InvalidArgumentException(
                            'This Examiner is already assigned to this assessment.'
                        );
                    }
                }

                if (!$target) {
                    throw new InvalidArgumentException(
                        'This Examiner slot is not assigned.'
                    );
                }

                $assignmentId =
                    (int) $target['assignment_id'];

                // Update Examiner
                $stmt = $conn->prepare(
                    "UPDATE examiner_assignment
                     SET examiner_id = ?
                     WHERE assignment_id = ?
                       AND student_id = ?
                       AND assessment_type = ? AND attempt_no = {$attemptNo}"
                );

                $stmt->bind_param(
                    'siss',
                    $newExaminerId,
                    $assignmentId,
                    $selectedStudentId,
                    $assessmentType
                );

                $stmt->execute();

                if ($stmt->affected_rows !== 1) {
                    throw new RuntimeException(
                        'Examiner replacement was not saved.'
                    );
                }

                // ==========================================
                // ADD NEW EXAMINER
                // ==========================================

            } else {

                $inputs = $_POST['examiner'] ?? [];

                if (!is_array($inputs)) {
                    throw new InvalidArgumentException(
                        'Invalid Examiner selection.'
                    );
                }

                $requested = [];

                foreach ([1, 2, 3] as $slot) {

                    $examinerId =
                        $inputs[$slot] ?? '';

                    if (!is_string($examinerId)) {
                        throw new InvalidArgumentException(
                            'Invalid Examiner selection.'
                        );
                    }

                    $examinerId = trim($examinerId);

                    if ($examinerId !== '') {

                        if (!isset($examinerIds[$examinerId])) {
                            throw new InvalidArgumentException(
                                'Please select a registered Examiner.'
                            );
                        }

                        $requested[$slot] = $examinerId;
                    }
                }

                if (!$requested) {
                    throw new InvalidArgumentException(
                        'Select at least one Examiner.'
                    );
                }

                // Get existing examiner assignments
                $stmt = $conn->prepare(
                    "SELECT examiner_no, examiner_id
                     FROM examiner_assignment
                     WHERE " . assessmentLatestSql('examiner_assignment') . " AND student_id = ?
                       AND assessment_type = ?
                     FOR UPDATE"
                );

                $stmt->bind_param(
                    'ss',
                    $selectedStudentId,
                    $assessmentType
                );

                $stmt->execute();

                $existing = $stmt
                    ->get_result()
                    ->fetch_all(MYSQLI_ASSOC);

                $usedSlots = [];
                $usedIds = [];

                foreach ($existing as $row) {
                    $usedSlots[
                        (int) $row['examiner_no']
                    ] = true;

                    $usedIds[
                        $row['examiner_id']
                    ] = true;
                }

                if (count($usedSlots) + count($requested) < 2) {
                    throw new InvalidArgumentException('Assign at least two Examiners.');
                }

                // Insert only empty slots
                $stmt = $conn->prepare(
                    "INSERT INTO examiner_assignment
                     (
                        student_id,
                        examiner_id,
                        examiner_no,
                        assessment_type,
                        assigned_by, attempt_no
                     )
                     VALUES (?, ?, ?, ?, ?, {$attemptNo})"
                );

                foreach ($requested as $slot => $examinerId) {

                    if (isset($usedSlots[$slot])) {
                        throw new InvalidArgumentException(
                            "Examiner {$slot} is already assigned."
                        );
                    }

                    if (isset($usedIds[$examinerId])) {
                        throw new InvalidArgumentException(
                            'The same Examiner cannot occupy two slots.'
                        );
                    }

                    $stmt->bind_param(
                        'ssiss',
                        $selectedStudentId,
                        $examinerId,
                        $slot,
                        $assessmentType,
                        $adminId
                    );

                    $stmt->execute();

                    $usedSlots[$slot] = true;
                    $usedIds[$examinerId] = true;
                }
            }

            $conn->commit();
            $inTransaction = false;

            // Redirect after saving
            header(
                'Location: assignment_management.php?student_id=' .
                rawurlencode($selectedStudentId) .
                '&assessment_type=' .
                rawurlencode($assessmentType) .
                '&saved=' .
                rawurlencode($kind)
            );

            exit;

        } catch (Throwable $e) {

            if ($inTransaction) {
                $conn->rollback();
            }

            if ($e instanceof InvalidArgumentException) {
                $error = $e->getMessage();
            } else {
                error_log(
                    'Assignment Management: ' .
                    $e->getMessage()
                );

                $error = 'Unable to save. Check the PHP error log.';
            }
        }
    }
}

// =====================================================
// LOAD STUDENT & ASSIGNMENTS
// =====================================================

$student = isset($students[$selectedStudentId])
    ? getStudentById($selectedStudentId)
    : null;

$assignedBySlot = [];

if ($student) {
    $assignedExaminers = getExaminersByStudent(
        $selectedStudentId,
        $assessmentType
    );

    foreach ($assignedExaminers as $row) {
        $assignedBySlot[(int) $row['examiner_no']] = $row;
    }
}
$supervisorId = (string) ($student['supervisor_id'] ?? '');
$chairpersonId = (string) ($student['chairperson_id'] ?? '');
$assignedExaminerIds = array_map(
    'strval',
    array_column($assignedBySlot, 'examiner_id')
);

$supervisors = array_filter(
    $supervisors,
    static fn(array $person): bool => !in_array(
        (string) $person['staff_id'],
        [$chairpersonId, ...$assignedExaminerIds],
        true
    )
);

$chairpersons = array_filter(
    $chairpersons,
    static fn(array $person): bool => !in_array(
        (string) $person['staff_id'],
        [$supervisorId, ...$assignedExaminerIds],
        true
    )
);

$examiners = array_filter(
    $examiners,
    static fn(array $person): bool => !in_array(
        (string) $person['examiner_id'],
        [$supervisorId, $chairpersonId, ...$assignedExaminerIds],
        true
    )
);
// Shared Supervisor and Chairperson configuration
$staffGroups = [

    [
        'kind' => 'supervisor',
        'title' => 'Supervisor Assignment',
        'column' => 'supervisor_id',
        'names' => $supervisorNames,
        'options' => $supervisors,
        'nameColumn' => 'supervisor_name'
    ],

    [
        'kind' => 'chairperson',
        'title' => 'Chairperson Assignment',
        'column' => 'chairperson_id',
        'names' => $chairpersonNames,
        'options' => $chairpersons,
        'nameColumn' => 'chairperson_name'
    ]

];
?>

<?php
$attemptKey = assessmentAttemptKey($assessmentType);
$attemptNo = $student && $attemptKey !== null ? getAssessmentAttemptNo($selectedStudentId, $attemptKey) : 1;
?>

<!DOCTYPE html>

<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Assignment Management - PRIME</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <link rel="stylesheet" href="assets/assessment.css?v=<?= filemtime(__DIR__ . '/assets/assessment.css') ?>">

    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet"
        href="assets/assignment_management.css?v=<?= filemtime(__DIR__ . '/assets/assignment_management.css') ?>">
    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">

    <?= renderAssessmentAttemptClient($attemptNo) ?>

</head>

<body>

    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace assignment-workspace">

        <div class="assignment-page">

            <h1>Assignment Management</h1>

            <p>
                Manage Supervisor, Chairperson and Examiner
                assignments for postgraduate students.
            </p>

            <nav class="assignment-tabs assignment-section-nav" aria-label="Assessment management sections">
                <a class="assignment-tab" <?= $managementView === 'assignments' ? 'aria-current="page"' : '' ?>
                    href="assignment_management.php?view=assignments&amp;student_id=<?= rawurlencode($selectedStudentId) ?>&amp;assessment_type=<?= rawurlencode($assessmentType) ?>">
                    <i class="fa-solid fa-user-group" aria-hidden="true"></i> Assignments
                </a>
                <a class="assignment-tab" <?= $managementView === 'schedule' && !$isRecurringSchedule ? 'aria-current="page"' : '' ?>
                    href="assignment_management.php?view=schedule&amp;student_id=<?= rawurlencode($selectedStudentId) ?>&amp;assessment_type=<?= rawurlencode($assessmentType) ?>">
                    <i class="fa-solid fa-calendar-days" aria-hidden="true"></i> Assessment Schedule
                </a>
                <a class="assignment-tab" <?= $isRecurringSchedule ? 'aria-current="page"' : '' ?>
                    href="assignment_management.php?view=schedule&amp;schedule_assessment_type=Progress%20Report&amp;student_id=<?= rawurlencode($selectedStudentId) ?>">
                    <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Progress Report Schedule
                </a>
                <a class="assignment-tab" <?= $managementView === 'semesters' ? 'aria-current="page"' : '' ?>
                    href="assignment_management.php?view=semesters&amp;student_id=<?= rawurlencode($selectedStudentId) ?>">
                    <i class="fa-solid fa-calendar-week" aria-hidden="true"></i> Academic Calendar
                </a>
            </nav>

            <?php if ($managementView === 'schedule'): ?>

                <section class="assignment-panel">
                    <h2><?= $isProgressSchedule ? 'Progress Report Schedule' : 'Assessment Schedule' ?></h2>

                    <?php
                    $scheduleSelectorQuery = [
                        'view' => 'schedule',
                        'assessment_type' => $assessmentType,
                        'schedule_stage' => $scheduleSelectedStage,
                    ];
                    if ($isRecurringSchedule) {
                        $scheduleSelectorQuery['schedule_assessment_type'] = 'Progress Report';
                    }

                    if (!$isProgressSchedule) {
    renderStudentRecordSelector(
        $students,
        $selectedStudentId,
        $userRole,
        $scheduleSelectorQuery
    );
}
                    ?>

                    <dl class="assignment-current-summary">
                        <dt>Current Assessment</dt>
                        <dd><?= assignmentEscape(
                            ($currentAssessment === '' && !$isRecurringSchedule)
                            ? 'No active assessment'
                            : ($assessmentOptions[$scheduleAssessmentType] ?? $scheduleAssessmentType)
                        ) ?></dd>
                    </dl>

                    <?php if ($scheduleAssessmentType === 'Progress Report'): ?>
                        <p class="assignment-note">
                            <strong>Current Semester</strong><br>
                            <?= assignmentEscape(
                                $currentSemesterLabel !== ''
                                ? $currentSemesterLabel
                                : 'No current semester registered.'
                            ) ?>
                            <?php if (!empty($currentSemester['start']) && !empty($currentSemester['end'])): ?>
                                <br><span class="assignment-semester-dates">
                                    <?= assignmentEscape(date('d M Y', strtotime($currentSemester['start']))) ?>
                                    – <?= assignmentEscape(date('d M Y', strtotime($currentSemester['end']))) ?>
                                </span>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <?php if ($needsReschedule && !$isRecurringSchedule): ?>
                        <p class="assignment-note">The approved result requires a new assessment date for this stage.</p>
                    <?php endif; ?>

                    <?php if ($canSetAssessmentDate && !$isProgressSchedule): ?>
                        <form method="post" action="assignment_management.php?<?= assignmentEscape(http_build_query([
                            'view' => 'schedule',
                            'schedule_assessment_type' => $scheduleAssessmentType,
                        ])) ?>">
                            <input type="hidden" name="student_id" value="<?= assignmentEscape($selectedStudentId) ?>">
                            <input type="hidden" name="assessment_type" value="<?= assignmentEscape($assessmentType) ?>">
                            <input type="hidden" name="scheduled_assessment_type"
                                value="<?= assignmentEscape($scheduleAssessmentType) ?>">
                            <input type="hidden" name="semester_key" value="<?= assignmentEscape($dateSemesterKey) ?>">
                            <input type="hidden" name="csrf_token"
                                value="<?= assignmentEscape($_SESSION['assignment_csrf']) ?>">

                            <div class="assignment-field">
                                <label for="assessmentDate">Presentation Date</label>
                                <input type="date" id="assessmentDate" name="assessment_at"
                                    value="<?= assignmentEscape($assessmentDateValue) ?>" required>
                            </div>

                            <button type="submit" class="assignment-save" name="save_assessment_date" value="1">
                                Save Assessment Date
                            </button>

                            <?php if ($assessmentDateError !== ''): ?>
                                <p class="assignment-alert" role="alert">
                                    <?= assignmentEscape($assessmentDateError) ?>
                                </p>
                            <?php elseif (($_GET['date_saved'] ?? '') === '1'): ?>
                                <p class="assignment-success" role="status">Assessment date saved.</p>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                    <?php if ($canSetAssessmentDate && ($isProgressSchedule || $assessmentDateValue !== '')): ?>
                        <div class="assignment-period-grid">
                            <?php foreach ($scheduleConfig[$scheduleAssessmentType] as $stage => $key): ?>
                                <?php $schedule = $globalSchedules[$stage]; ?>
                                <div class="assignment-period-card">
                                    <strong><?= assignmentEscape($scheduleStageLabels[$stage]) ?> Period</strong>
                                    <span class="assignment-status"
                                        data-status="<?= assignmentEscape($schedule['status']) ?>"><?= assignmentEscape(ucwords(str_replace('_', ' ', $schedule['status']))) ?></span>
                                    <p>Opening: <?= assignmentEscape($schedule['opening_label']) ?></p>
                                    <p>Closing: <?= assignmentEscape($schedule['closing_label']) ?></p>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="assignment-field">
                            <label for="scheduleStage">Edit Schedule</label>
                            <select id="scheduleStage" onchange="fillGlobalSchedule()">
                                <?php foreach ($scheduleConfig[$scheduleAssessmentType] as $stage => $key): ?>
                                    <option value="<?= assignmentEscape($stage) ?>" <?= $scheduleSelectedStage === $stage ? 'selected' : '' ?>>
                                        <?= assignmentEscape($scheduleStageLabels[$stage]) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class=" assignment-date-grid">
                            <div class="assignment-field">
                                <label for="scheduleOpening">Opening Date</label>
                                <input type="date" id="scheduleOpening"
                                    oninput="updateScheduleClosingMinimum()"
                                    <?php if ($isProgressSchedule): ?>max="<?= assignmentEscape($progressSemesterLimit) ?>"
                                    <?php endif; ?> required>
                            </div>
                            <div class="assignment-field">
                                <label for="scheduleClosing">Closing Date</label>
                                <input type="date" id="scheduleClosing"
                                    <?php if ($isProgressSchedule): ?>max="<?= assignmentEscape($progressSemesterLimit) ?>"
                                    <?php endif; ?> required>
                            </div>
                        </div>

                        <button type="button" class="assignment-save" id="saveScheduleButton" onclick="saveGlobalSchedule()">
                            Save Schedule
                        </button>
                        <p id="scheduleSaveStatus" role="status" aria-live="polite"></p>
                    <?php endif; ?>
                </section>
            <?php elseif ($managementView === 'semesters'): ?>

                <?php
                $calendarCurrent = getCurrentAcademicSemester($conn);
                $calendarCurrentKey = $calendarCurrent['key'] ?? '';
                ?>

                <section class="assignment-panel">
                    <h2>Academic Calendar</h2>

                    <dl class="assignment-current-summary">
                        <dt>Current Semester</dt>
                        <dd><?= assignmentEscape($calendarCurrent['label'] ?? 'No active semester') ?></dd>
                    </dl>

                    <?php if ($semesterError !== ''): ?>
                        <p class="assignment-alert" role="alert">
                            <?= assignmentEscape($semesterError) ?>
                        </p>
                    <?php elseif (in_array($_GET['saved'] ?? '', ['semester', 'semester_updated'], true)): ?>
                        <p class="assignment-success" role="status">
                            <?= ($_GET['saved'] === 'semester_updated') ? 'Academic semester updated.' : 'Academic semester saved.' ?>
                        </p>
                    <?php endif; ?>

                    <?php if ($editingSemester): ?>
                        <h3 class="assignment-calendar-heading assignment-calendar-editing">
                            Editing <?= assignmentEscape($editingSemester['label']) ?>
                        </h3>
                    <?php endif; ?>

                    <form method="post" action="assignment_management.php?view=semesters" class="assignment-calendar-form">
                        <input type="hidden" name="csrf_token"
                            value="<?= assignmentEscape($_SESSION['assignment_csrf']) ?>">

                        <?php if ($editingSemester): ?>
                            <input type="hidden" name="editing_key" value="<?= assignmentEscape($editingSemester['key']) ?>">
                            <input type="hidden" name="academic_session" value="<?= assignmentEscape($editingSemester['session']) ?>">
                            <input type="hidden" name="semester_number" value="<?= assignmentEscape((string) $editingSemester['number']) ?>">

                            <div class="assignment-field">
                                <label for="academicSession">Academic Session</label>
                                <input type="text" id="academicSession" readonly
                                    value="<?= assignmentEscape($editingSemester['session']) ?>">
                            </div>

                            <div class="assignment-field">
                                <label for="semesterNumber">Semester</label>
                                <input type="text" id="semesterNumber" readonly
                                    value="Semester <?= assignmentEscape((string) $editingSemester['number']) ?>">
                            </div>
                        <?php else: ?>
                            <div class="assignment-field">
                                <label for="academicSession">Academic Session</label>
                                <input type="text" name="academic_session" id="academicSession" placeholder="2026/2027"
                                    maxlength="9" required value="<?= assignmentEscape($academicSession) ?>">
                            </div>

                            <div class="assignment-field">
                                <label for="semesterNumber">Semester</label>
                                <select name="semester_number" id="semesterNumber" required>
                                    <option value="1" <?= $semesterNumber === '1' ? 'selected' : '' ?>>Semester 1</option>
                                    <option value="2" <?= $semesterNumber === '2' ? 'selected' : '' ?>>Semester 2</option>
                                </select>
                            </div>
                        <?php endif; ?>

                        <div class="assignment-field">
                            <label for="semesterStart">Start Date</label>
                            <input type="date" name="start_date" id="semesterStart" required
                                value="<?= assignmentEscape($semesterStart) ?>">
                        </div>

                        <div class="assignment-field">
                            <label for="semesterEnd">End Date</label>
                            <input type="date" name="end_date" id="semesterEnd"
                                required value="<?= assignmentEscape($semesterEnd) ?>">
                        </div>

                        <div class="assignment-calendar-actions">
                            <?php if ($editingSemester): ?>
                                <a class="assignment-calendar-cancel" href="assignment_management.php?view=semesters">Cancel</a>
                            <?php endif; ?>
                            <button type="submit" class="assignment-save">
                                <?= $editingSemester ? 'Update Semester' : 'Save Semester' ?>
                            </button>
                        </div>
                    </form>

                    <h3 class="assignment-calendar-heading">Semesters</h3>

                    <?php if ($academicCalendar): ?>
                        <ul class="assignment-calendar-list">
                            <?php foreach ($academicCalendar as $semester): ?>
                                <li>
                                    <div>
                                        <strong><?= assignmentEscape($semester['label']) ?></strong>
                                        <span class="assignment-calendar-dates">
                                            <?= assignmentEscape(date('d M Y', strtotime($semester['start']))) ?>
                                            – <?= assignmentEscape(date('d M Y', strtotime($semester['end']))) ?>
                                        </span>
                                    </div>
                                    <div class="assignment-calendar-tools">
                                        <?php if ($semester['key'] === $calendarCurrentKey): ?>
                                            <span class="assignment-calendar-current">Current</span>
                                        <?php endif; ?>
                                        <a class="assignment-calendar-edit"
                                            href="assignment_management.php?view=semesters&amp;edit=<?= rawurlencode($semester['key']) ?>"
                                            aria-label="Edit <?= assignmentEscape($semester['label']) ?>">
                                            <i class="fa-solid fa-pen" aria-hidden="true"></i> Edit
                                        </a>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php elseif ($semesterError === ''): ?>
                        <p>No semester configured yet.</p>
                    <?php endif; ?>
                </section>

            <?php else: ?>

                <!-- MESSAGES -->

                <?php if ($error !== ''): ?>

                    <p class="assignment-alert">
                        <?= assignmentEscape($error) ?>
                    </p>

                <?php elseif (
                    isset($_GET['saved']) &&
                    is_string($_GET['saved'])
                ): ?>

                    <?php
                    $messages = [
                        'supervisor' =>
                            'Supervisor assignment updated successfully.',
                        'chairperson' =>
                            'Chairperson assignment updated successfully.',
                        'examiner' =>
                            'Examiner assignment saved successfully.',
                        'examiner_replace' =>
                            'Examiner changed successfully.'
                    ];
                    ?>

                    <?php if (isset($messages[$_GET['saved']])): ?>

                        <p class="assignment-success">
                            <?= assignmentEscape(
                                $messages[$_GET['saved']]
                            ) ?>
                        </p>

                    <?php endif; ?>

                <?php endif; ?>

                <?php if (!$student): ?>

                    <p>No students available.</p>

                <?php else: ?>

                    <!STUDENT SELECTION>

                    <?php renderStudentRecordSelector(
                        $students,
                        $selectedStudentId,
                        $userRole,
                        ['view' => 'assignments']

                    ); ?>

                    <dl class="assignment-current-summary">
    <dt>Current Assessment</dt>
    <dd><?= assignmentEscape(
        $isUpgradingSelected
            ? 'Upgrading'
            : ($currentAssessment === ''
                ? 'No active assessment'
                : $assessmentOptions[$assessmentType])
    ) ?></dd>

    <dt style="margin-top: 10px;">PhD Upgrade Eligibility</dt>
    <dd><?= assignmentEscape($upgradeEligibility) ?></dd>
</dl>

<?php if ($upgradeEligibility === 'YES' && !$isUpgradingSelected): ?>
    <form method="post" action="assignment_management.php?view=assignments">
        <input type="hidden" name="csrf_token"
            value="<?= assignmentEscape($_SESSION['assignment_csrf']) ?>">
        <input type="hidden" name="student_id"
            value="<?= assignmentEscape($selectedStudentId) ?>">

        <button type="submit" name="select_upgrading" value="1"
            class="prime-action-button">
            Set to Upgrading
        </button>
    </form>
<?php endif; ?>

                    <!-- =====================================
         SUPERVISOR & CHAIRPERSON
         ===================================== -->

                    <?php if ($currentAssessment === ''): ?>
                        <p class="assignment-note">No active assessment for this student.</p>
                    <?php else: ?>
                        <div class="assignment-staff-grid">
                            <?php foreach ($staffGroups as $group): ?>

                                <?php

                                $currentId = trim(
                                    (string) (
                                        $student[$group['column']] ?? ''
                                    )
                                );

                                $isAssigned = $currentId !== '';

                                $currentName = $group['names'][$currentId]
                                    ?? 'Unknown Staff';

                                $groupLocked = $isAssigned && $group['kind'] === 'supervisor';
                                ?>

                                <div class="assignment-panel">

                                    <h2>
                                        <?= assignmentEscape($group['title']) ?>
                                    </h2>

                                    <!-- Show current assignment -->
                                    <?php if ($isAssigned): ?>

                                        <div class="assignment-current">

                                            <?= assignmentEscape(
                                                $currentName .
                                                ' (' . $currentId . ')'
                                            ) ?>
                                            <span class="assignment-status" data-status="assigned">Assigned</span>

                                        </div>

                                    <?php endif; ?>

                                    <!-- Edit button -->
                                    <?php if ($isAssigned && !$groupLocked): ?>

                                        <details class="examiner-change">

                                            <summary>
                                                <i class="fa-solid fa-pen-to-square"></i>
                                                Edit <?= assignmentEscape(
                                                    ucfirst($group['kind'])
                                                ) ?>
                                            </summary>

                                        <?php endif; ?>

                                        <?php if (!$isAssigned || !$groupLocked): ?>
                                            <form method="POST" action="assignment_management.php">

                                                <input type="hidden" name="assignment_kind" value="<?= assignmentEscape(
                                                    $group['kind']
                                                ) ?>">

                                                <input type="hidden" name="student_id" value="<?= assignmentEscape(
                                                    $selectedStudentId
                                                ) ?>">

                                                <input type="hidden" name="assessment_type" value="<?= assignmentEscape(
                                                    $assessmentType
                                                ) ?>">

                                                <input type="hidden" name="csrf_token" value="<?= assignmentEscape(
                                                    $_SESSION['assignment_csrf']
                                                ) ?>">

                                                <input type="hidden" name="expected_staff_id" value="<?= assignmentEscape($currentId) ?>">

                                                <div class="assignment-field">

                                                    <label for="<?= assignmentEscape(
                                                        $group['kind']
                                                    ) ?>Staff">
                                                        <?= $isAssigned ? 'Replacement ' : '' ?>                     <?= assignmentEscape(
                                                                                       ucfirst($group['kind'])
                                                                                   ) ?>
                                                    </label>

                                                    <select name="staff_id" id="<?= assignmentEscape(
                                                        $group['kind']
                                                    ) ?>Staff" required>

                                                        <option value="">
                                                            — Select <?= $isAssigned ? 'new ' : '' ?><?= assignmentEscape(
                                                                      ucfirst($group['kind'])
                                                                  ) ?> —
                                                        </option>

                                                        <?php foreach (
                                                            $group['options'] as $person
                                                        ):
                                                            if ($isAssigned && $currentId === (string) $person['staff_id']) {
                                                                continue;
                                                            }
                                                            ?>

                                                            <option value="<?= assignmentEscape(
                                                                $person['staff_id']
                                                            ) ?>">
                                                                <?= assignmentEscape(
                                                                    $person[$group['nameColumn']] .
                                                                    ' (' . $person['staff_id'] . ')'
                                                                ) ?>
                                                            </option>

                                                        <?php endforeach; ?>

                                                    </select>

                                                </div>

                                                <button type="submit" class="assignment-save">
                                                    <?php if ($isAssigned): ?>

                                                        Save <?= assignmentEscape(
                                                            ucfirst($group['kind'])
                                                        ) ?> Change

                                                    <?php else: ?>

                                                        Save <?= assignmentEscape(
                                                            ucfirst($group['kind'])
                                                        ) ?> Assignment

                                                    <?php endif; ?>
                                                </button>

                                            </form>
                                        <?php endif; ?>

                                        <?php if ($isAssigned && !$groupLocked): ?>
                                        </details>
                                    <?php endif; ?>

                                </div>

                            <?php endforeach; ?>

                        </div>

                        <!-- =====================================
         EXAMINER ASSIGNMENT
         ===================================== -->

                        <div class="assignment-panel">

                            <h2>
                                <?= assignmentEscape(
                                    $assessmentOptions[$assessmentType]
                                ) ?>
                                — Assigned Panel
                            </h2>

                            <form method="POST" action="assignment_management.php">

                                <input type="hidden" name="assignment_kind" value="examiner">

                                <input type="hidden" name="student_id" value="<?= assignmentEscape(
                                    $selectedStudentId
                                ) ?>">

                                <input type="hidden" name="assessment_type" value="<?= assignmentEscape(
                                    $assessmentType
                                ) ?>">

                                <input type="hidden" name="csrf_token" value="<?= assignmentEscape(
                                    $_SESSION['assignment_csrf']
                                ) ?>">

                                <?php

                                $hasEmptySlot = false;

                                foreach ([1, 2, 3] as $slot):

                                    ?>

                                    <div class="assignment-field">

                                        <label>
                                            Examiner <?= $slot ?><?= $slot === 3 ? ' (Optional)' : '' ?>
                                        </label>

                                        <?php if (
                                            isset($assignedBySlot[$slot])
                                        ): ?>

                                            <!-- Assigned Examiner -->
                                            <div class="assignment-current">

                                                <?= assignmentEscape(
                                                    $assignedBySlot[$slot]['examiner_name'] .
                                                    ' (' .
                                                    $assignedBySlot[$slot]['examiner_id'] .
                                                    ')'
                                                ) ?>
                                                <span class="assignment-status" data-status="assigned">Assigned</span>

                                            </div>

                                            <details class="examiner-change">

                                                <summary>
                                                    <i class="fa-solid fa-pen-to-square"></i>
                                                    Edit Examiner <?= $slot ?>
                                                </summary>

                                                <div class="assignment-field">

                                                    <label for="replaceExaminer<?= $slot ?>">
                                                        Replacement Examiner
                                                    </label>

                                                    <select id="replaceExaminer<?= $slot ?>" name="replacement_examiner[<?= $slot ?>]">

                                                        <option value="">
                                                            — Select new Examiner —
                                                        </option>

                                                        <?php foreach (
                                                            $examiners as $person
                                                        ): ?>

                                                            <?php if (
                                                                $person['examiner_id'] ===
                                                                $assignedBySlot[$slot]['examiner_id']
                                                            ) {
                                                                continue;
                                                            } ?>

                                                            <option value="<?= assignmentEscape(
                                                                $person['examiner_id']
                                                            ) ?>">
                                                                <?= assignmentEscape(
                                                                    $person['examiner_name'] .
                                                                    ' (' .
                                                                    $person['examiner_id'] .
                                                                    ')'
                                                                ) ?>
                                                            </option>

                                                        <?php endforeach; ?>

                                                    </select>

                                                    <button type="submit" class="assignment-save" name="edit_examiner_no"
                                                        value="<?= $slot ?>">
                                                        Save Examiner Change
                                                    </button>

                                                </div>

                                            </details>

                                        <?php else: ?>

                                            <!-- Empty Examiner Slot -->
                                            <?php $hasEmptySlot = true; ?>

                                            <select name="examiner[<?= $slot ?>]">

                                                <option value="">
                                                    — Select Examiner —
                                                </option>

                                                <?php foreach (
                                                    $examiners as $person
                                                ): ?>

                                                    <option value="<?= assignmentEscape(
                                                        $person['examiner_id']
                                                    ) ?>">
                                                        <?= assignmentEscape(
                                                            $person['examiner_name'] .
                                                            ' (' .
                                                            $person['examiner_id'] .
                                                            ')'
                                                        ) ?>
                                                    </option>

                                                <?php endforeach; ?>

                                            </select>

                                        <?php endif; ?>

                                    </div>

                                <?php endforeach; ?>

                                <?php if ($hasEmptySlot): ?>

                                    <button type="submit" class="assignment-save">
                                        Save Examiner Assignment
                                    </button>

                                <?php else: ?>


                                <?php endif; ?>

                            </form>

                        </div>

                    <?php endif; ?>
                <?php endif; ?>

            <?php endif; // managementView ?>

        </div>

    </main>

    <?php if ($managementView === 'schedule'): ?>
        <script>
            const primeGlobalSchedules = <?= json_encode(
                $globalSchedules,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ) ?>;
            const primeScheduleToken = <?= json_encode(
                $_SESSION['proposal_csrf'],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ) ?>;
            const primeScheduleAssessmentType = <?= json_encode(
                $scheduleAssessmentType,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ) ?>;

            const primeScheduleStudentId = <?= json_encode($selectedStudentId, JSON_HEX_TAG) ?>;
            const primeScheduleSemester = <?= json_encode($dateSemesterKey, JSON_HEX_TAG) ?>;

            function updateScheduleClosingMinimum() {
                const opening = document.getElementById('scheduleOpening');
                const closing = document.getElementById('scheduleClosing');
                // Past dates are allowed; closing only has to be on or after opening.
                closing.min = opening.value;
            }

            function fillGlobalSchedule() {
                const selector = document.getElementById('scheduleStage');
                if (!selector) return;

                const stage = selector.value;
                const saved = primeGlobalSchedules[stage] || {};
                const opening = document.getElementById('scheduleOpening');
                const closing = document.getElementById('scheduleClosing');

                opening.value = saved.opening_display || '';
                closing.value = saved.closing_display || '';
                opening.readOnly = primeScheduleAssessmentType === 'Proposal Defense' && stage === 'chairperson';
                updateScheduleClosingMinimum();
                document.getElementById('scheduleSaveStatus').textContent = '';
            }

            async function saveGlobalSchedule() {
                const stage = document.getElementById('scheduleStage').value;
                const openingInput = document.getElementById('scheduleOpening');
                const closingInput = document.getElementById('scheduleClosing');
                const opening = openingInput.value;
                const closing = closingInput.value;
                const status = document.getElementById('scheduleSaveStatus');
                const button = document.getElementById('saveScheduleButton');

                if (!opening || !closing || closing < opening) {
                    status.textContent = 'Select a valid opening and closing date.';
                    return;
                }

                if (closingInput.max && closing > closingInput.max) {
                    status.textContent = 'Closing cannot be after the semester ends.';
                    return;
                }
                button.disabled = true;
                status.textContent = 'Saving schedule…';
                try {
                    const response = await fetch('manage_assessment_period.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            action: 'save',
                            stage,
                            assessment_type: primeScheduleAssessmentType,
                            student_id: primeScheduleStudentId,
                            semester_key: primeScheduleSemester,
                            opens_at: opening,
                            closes_at: closing,
                            csrf_token: primeScheduleToken
                        })
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'Unable to save schedule.');
                    }

                    const url = new URL(window.location.href);
                    url.searchParams.set('schedule_stage', stage);
                    url.searchParams.delete('date_saved');
                    window.location.assign(url);
                } catch (error) {
                    status.textContent = error.message || 'Unable to save schedule.';
                    button.disabled = false;
                }
            }

            document.addEventListener('DOMContentLoaded', fillGlobalSchedule);
        </script>
    <?php endif; ?>

    <script src="assets/searchable_dropdown.js"></script>

</body>

</html>
