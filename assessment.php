<?php
// Proposal Defense page. It loads the student, assessment attempt, and rubric
// that the signed-in user is allowed to open.
session_start();
// Malay labels printed below the English rubric headings.
$rubricMalayTitles = [
    'A' => 'KRITERIA A : CADANGAN TAJUK PENYELIDIKAN',
    'B' => 'KRITERIA B : RINGKASAN EKSEKUTIF',
    'C' => 'KRITERIA C : PENYATAAN MASALAH & KEPENTINGAN KAJIAN',
    'D' => 'KRITERIA D : OBJEKTIF PENYELIDIKAN',
    'E' => 'KRITERIA E : SOROTAN LITERATUR',
    'F' => 'KRITERIA F : METODOLOGI',
    'G' => 'KRITERIA G : DAPATAN AWAL / HASIL JANGKAAN',
    'H' => 'KRITERIA H : KEBOLEHPERCAYAAN METODOLOGI DAN ETIKA',
    'I' => 'KRITERIA I : SUSUN ATUR IDEA',
    'J' => 'KRITERIA J : GAYA BAHASA DAN PENULISAN',
    'K' => 'KRITERIA K : RUJUKAN DAN SITASI',
    'L' => 'KRITERIA L : KEMAHIRAN PEBENTANGAN LISAN',
    'M' => 'KRITERIA M : PENILAIAN LISAN SECARA DELIBERATIVE'
];

date_default_timezone_set('Asia/Kuala_Lumpur');
// Load shared assessment configuration.
$assessmentConfigs = require __DIR__ . '/assessment_config.php';

$assessmentType = $_GET['type'] ?? 'proposal';

// Only Proposal Defense is available at this stage.
if (
    !is_string($assessmentType) ||
    $assessmentType !== 'proposal' ||
    !isset($assessmentConfigs[$assessmentType])
) {
    http_response_code(404);
    exit('This assessment is not available yet.');
}

// Current assessment settings.
$currentAssessment = $assessmentConfigs[$assessmentType];
$resultGroups = $currentAssessment['result_groups'] ?? [];

if (!is_array($resultGroups)) {
    http_response_code(500);
    exit('Invalid result group configuration.');
}

foreach ($resultGroups as $groupCode => $groupLabel) {
    if (
        !is_string($groupCode) ||
        !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $groupCode) ||
        !is_string($groupLabel) ||
        trim($groupLabel) === ''
    ) {
        http_response_code(500);
        exit('Invalid result group configuration.');
    }
}

$showPhdUpgrade = (
    ($currentAssessment['phd_upgrade_threshold'] ?? null) !== null
);

$assessmentTitle = $currentAssessment['title'];
$assessmentSubtitle = $currentAssessment['subtitle'];
$assignmentType = $currentAssessment['assignment_type'];
$examinerSchedule =
    $currentAssessment['schedule']['examiner'] ?? '';

$chairpersonSchedule =
    $currentAssessment['schedule']['chairperson'] ?? '';

if (
    !is_string($examinerSchedule) ||
    $examinerSchedule === '' ||
    !is_string($chairpersonSchedule) ||
    $chairpersonSchedule === ''
) {
    http_response_code(500);
    exit('Assessment schedule configuration is missing.');
}
$assessmentTable =
    $currentAssessment['storage']['assessment_table'] ?? '';

$approvalTable =
    $currentAssessment['storage']['approval_table'] ?? '';

foreach ([$assessmentTable, $approvalTable] as $tableName) {
    if (
        !is_string($tableName) ||
        !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tableName)
    ) {
        http_response_code(500);
        exit('Invalid assessment storage configuration.');
    }
}

include('db_conn.php');
include('db_data.php');
if (isset($GLOBALS['assessmentFrozenRead'])) {
    $currentAssessment = $GLOBALS['assessmentFrozenRead']['frozen']['config'];
    $assessmentConfigs[$assessmentType] = $currentAssessment;
    $resultGroups = $currentAssessment['result_groups'] ?? [];
    $assessmentTitle = $currentAssessment['title'];
    $assessmentSubtitle = $currentAssessment['subtitle'];
    $assignmentType = $currentAssessment['assignment_type'];
    $examinerSchedule = $currentAssessment['schedule']['examiner'];
    $chairpersonSchedule = $currentAssessment['schedule']['chairperson'];
    $showPhdUpgrade = ($currentAssessment['phd_upgrade_threshold'] ?? null) !== null;
}

// Page heading uses the current assessment name.
$assessmentTitle = 'Research Proposal Evaluation';
require_once __DIR__ . '/assessment_period.php';

if (!isset($_SESSION['user_logged_in']) || $_SESSION['user_logged_in'] !== true) {
    header("Location: index.php");
    exit();
}

$user_role = $_SESSION['user_role'];
$session_name = $_SESSION['user_name'];
$session_id = $_SESSION['user_id'];

$sidebar_name = strtoupper($session_name);

if ($user_role == 'examiner') {
    $id_prefix = substr($session_id, 0, 2);

    if (strtoupper($id_prefix) == 'EX') {
        $sidebar_id = 'EXAMINER';
    } else {
        $sidebar_id = strtoupper($session_id);
    }
} else {
    $sidebar_id = strtoupper($session_id);
}

/* =========================
   STUDENT DATA
========================= */

$student_list = getStudentsByRole(
    $user_role,
    $session_id,
    $assignmentType
);

if ($user_role == 'student') {

    $selected_student_id = $session_id;

} else {

    if (isset($_GET['student_id']) && isset($student_list[$_GET['student_id']])) {

        $selected_student_id = $_GET['student_id'];
        $_SESSION['selected_student_id'] = $selected_student_id;

    } else if (
        isset($_SESSION['selected_student_id']) &&
        isset($student_list[$_SESSION['selected_student_id']])
    ) {

        $selected_student_id = $_SESSION['selected_student_id'];

    } else {

        $student_keys = array_keys($student_list);
        $selected_student_id = $student_keys[0] ?? "";
        $_SESSION['selected_student_id'] = $selected_student_id;

    }
}





/* =========================
   LINKED STUDENT / EXAMINER FILTERS
   Proposal Defense only
========================= */

// Keep the role's original access restrictions.
$accessible_student_list = getStudentsByRole(
    $user_role,
    $session_id,
    $assignmentType
);
if (isset($GLOBALS['assessmentAdminCatalog'])) {
    $accessible_student_list =
        $GLOBALS['assessmentAdminCatalog']['students'];
}

$student_list = $accessible_student_list;

// Staff can choose the filter direction.
$canSwitchProposalFilter = in_array(
    $user_role,
    ['admin', 'supervisor', 'chair', 'chairperson'],
    true
);

$proposalFilterBy = $_GET['filter_by']
    ?? ($_SESSION['proposal_filter_by'] ?? 'student');

if (
    !$canSwitchProposalFilter ||
    !is_string($proposalFilterBy) ||
    !in_array($proposalFilterBy, ['student', 'examiner'], true)
) {
    $proposalFilterBy = 'student';
}

// Chairperson views are student-based; do not inherit a previous Examiner filter.
if (
    in_array($user_role, ['chair', 'chairperson'], true) ||
    (
        in_array($user_role, ['admin'], true) &&
        ($_GET['schedule_stage'] ?? 'examiner') === 'chairperson'
    )
) {
    $proposalFilterBy = 'student';
}

// Remember filter direction when a dropdown is changed.
$_SESSION['proposal_filter_by'] = $proposalFilterBy;

$assessmentAdminCatalog =
    $GLOBALS['assessmentAdminCatalog'] ?? null;

$proposalAllExaminers =
    $assessmentAdminCatalog['examiners'] ?? [];

$proposalStudentsByExaminer =
    $assessmentAdminCatalog['examiner_students'] ?? [];

$accessibleIds = array_keys($accessible_student_list);

if (
    $canSwitchProposalFilter &&
    $accessibleIds &&
    $assessmentAdminCatalog === null
) {

    $placeholders = implode(
        ',',
        array_fill(0, count($accessibleIds), '?')
    );

    $filterStmt = $conn->prepare(
        "SELECT
            ea.student_id,
            ea.examiner_id,
            e.examiner_name
         FROM examiner_assignment ea
         INNER JOIN Examiner e
             ON e.examiner_id = ea.examiner_id
         WHERE " . assessmentLatestSql('ea') . " AND ea.assessment_type = ?
           AND ea.student_id IN ($placeholders)
         ORDER BY e.examiner_name, ea.examiner_no"
    );

    $bindValues = array_merge(
        [$assignmentType],
        $accessibleIds
    );

    $filterStmt->bind_param(
        str_repeat('s', count($bindValues)),
        ...$bindValues
    );

    $filterStmt->execute();
    $filterResult = $filterStmt->get_result();

    while ($assignment = $filterResult->fetch_assoc()) {

        $examinerId = (string) $assignment['examiner_id'];
        $assignedStudentId = (string) $assignment['student_id'];

        $proposalAllExaminers[$examinerId] = [
            'examiner_id' => $examinerId,
            'examiner_name' => $assignment['examiner_name']
        ];

        $proposalStudentsByExaminer[$examinerId][
            $assignedStudentId
        ] = true;
    }

    $filterStmt->close();
}

// ==================================================
// FILTER STUDENTS BY EXAMINER
// ==================================================
// Admin: select an assessor first, then an assigned student.
$adminAssessorView = in_array($user_role, ['admin'], true);

$adminAssessmentStage = $_GET['schedule_stage'] ?? 'examiner';

if (
    !is_string($adminAssessmentStage) ||
    !in_array($adminAssessmentStage, ['examiner', 'chairperson'], true)
) {
    $adminAssessmentStage = 'examiner';
}

$proposalAllChairpersons = [];
$proposalStudentsByChairperson = [];
$selectedChairpersonFilter = '';

if ($adminAssessorView) {
    // Use the existing Examiner filtering logic.
    $proposalFilterBy = $adminAssessmentStage === 'examiner'
        ? 'examiner'
        : 'student';

    $proposalAllChairpersons =
        $assessmentAdminCatalog['chairpersons'] ?? [];

    $proposalStudentsByChairperson =
        $assessmentAdminCatalog['chairperson_students'] ?? [];

    if ($adminAssessmentStage === 'chairperson') {
        $requestedChairperson = $_GET['chairperson_id'] ?? '';

        if (
            !is_string($requestedChairperson) ||
            !isset($proposalAllChairpersons[$requestedChairperson])
        ) {
            $requestedChairperson = (string) (
                array_key_first($proposalAllChairpersons) ?? ''
            );
        }

        $selectedChairpersonFilter = $requestedChairperson;

        $student_list = array_intersect_key(
            $accessible_student_list,
            $proposalStudentsByChairperson[
                $selectedChairpersonFilter
            ] ?? []
        );
    }
}

$selectedExaminerFilter = '';

if ($proposalFilterBy === 'examiner') {

    $requestedExaminer = $_GET['examiner_id'] ?? '';

    if (
        !is_string($requestedExaminer) ||
        !isset($proposalAllExaminers[$requestedExaminer])
    ) {
        $requestedExaminer = (string) (
            array_key_first($proposalAllExaminers) ?? ''
        );
    }

    $selectedExaminerFilter = $requestedExaminer;

    // Show only students assigned to this Examiner.
    $student_list = array_intersect_key(
        $accessible_student_list,
        $proposalStudentsByExaminer[
            $selectedExaminerFilter
        ] ?? []
    );
}

// ==================================================
// SELECT STUDENT
// ==================================================

if ($user_role === 'student') {

    $selected_student_id = (string) $session_id;

} else {

    $requestedStudent = $_GET['student_id'] ?? '';

    if (
        is_string($requestedStudent) &&
        isset($student_list[$requestedStudent])
    ) {

        $selected_student_id = $requestedStudent;

    } elseif (
        $proposalFilterBy === 'student' &&
        isset($_SESSION['selected_student_id']) &&
        isset($student_list[
            $_SESSION['selected_student_id']
        ])
    ) {

        $selected_student_id = (string) 
            $_SESSION['selected_student_id'];

    } else {

        $selected_student_id = (string) (
            array_key_first($student_list) ?? ''
        );
    }

    if ($selected_student_id !== '') {
        $_SESSION['selected_student_id'] =
            $selected_student_id;
    }
}

// ==================================================
// STUDENT INFORMATION
// ==================================================
$adminAttemptOptions = [];

if ($adminAssessorView && $selected_student_id !== '') {
    if ($adminAssessmentStage === 'chairperson') {
        $adminAttemptOptions =
            $assessmentAdminCatalog['chairperson_attempts'][
                $selectedChairpersonFilter
            ][$selected_student_id] ?? [];
    } else {
        $adminAttemptOptions =
            $assessmentAdminCatalog['examiner_attempts'][
                $selectedExaminerFilter
            ][$selected_student_id] ?? [];
    }

    krsort($adminAttemptOptions, SORT_NUMERIC);

    if (
        $adminAttemptOptions &&
        ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
        !isset($_GET['file']) &&
        !isset($_GET['chair_live_marks'])
    ) {
        $requestedAttempt = filter_var(
            $_GET['attempt_no'] ?? null,
            FILTER_VALIDATE_INT
        );

        $selectedAttempt = (
            $requestedAttempt !== false &&
            isset($adminAttemptOptions[$requestedAttempt])
        )
            ? (int) $requestedAttempt
            : (int) array_key_first($adminAttemptOptions);

        $frozenApproval =
            $GLOBALS['assessmentFrozenRead']['approval'] ?? null;

        $wrongFrozenContext = $frozenApproval !== null && (
            (string) $frozenApproval['student_id'] !==
            (string) $selected_student_id ||
            (int) $frozenApproval['attempt_no'] !==
            $selectedAttempt
        );

        if (
            $requestedAttempt !== $selectedAttempt ||
            $wrongFrozenContext
        ) {
            $query = $_GET;
            $query['student_id'] = $selected_student_id;
            $query['attempt_no'] = $selectedAttempt;
            $query['schedule_stage'] = $adminAssessmentStage;

            if ($adminAssessmentStage === 'chairperson') {
                unset($query['examiner_id']);

                $query['chairperson_id'] =
                    $selectedChairpersonFilter;

                $query['filter_by'] = 'student';
            } else {
                unset($query['chairperson_id']);

                $query['examiner_id'] =
                    $selectedExaminerFilter;

                $query['filter_by'] = 'examiner';
            }

            header(
                'Location: assessment.php?' .
                http_build_query($query),
                true,
                303
            );

            exit;
        }
    }
}
// Examiner and Chairperson open only their assigned attempts.
$examinerAttemptOptions = [];

$isAttemptAssessor = in_array(
    $user_role,
    ['examiner', 'chair', 'chairperson'],
    true
);

if ($isAttemptAssessor && $selected_student_id !== '') {
    $attemptCatalogKey = $user_role === 'examiner'
        ? 'examiner_attempts'
        : 'chairperson_attempts';

    $examinerAttemptOptions =
        $assessmentAdminCatalog[$attemptCatalogKey][
            (string) $session_id
        ][$selected_student_id] ?? [];

    krsort($examinerAttemptOptions, SORT_NUMERIC);

    if (!$examinerAttemptOptions) {
        http_response_code(403);
        exit('No assessment attempt is assigned to you for this student.');
    }

    if (
        ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
        && !isset($_GET['file'])
        && !isset($_GET['chair_live_marks'])
    ) {
        $requestedAssessorAttempt = filter_var(
            $_GET['attempt_no'] ?? null,
            FILTER_VALIDATE_INT
        );

        $selectedAssessorAttempt = (
            $requestedAssessorAttempt !== false
            && isset(
            $examinerAttemptOptions[$requestedAssessorAttempt]
        )
        )
            ? (int) $requestedAssessorAttempt
            : (int) array_key_first($examinerAttemptOptions);

        if ($requestedAssessorAttempt !== $selectedAssessorAttempt) {
            $query = [
                'type' => $assessmentType,
                'student_id' => $selected_student_id,
                'attempt_no' => $selectedAssessorAttempt,
                'schedule_stage' => $user_role === 'examiner'
                    ? 'examiner'
                    : 'chairperson'
            ];

            header(
                'Location: assessment.php?' . http_build_query($query),
                true,
                303
            );
            exit;
        }
    }
}
$student_data = $selected_student_id !== ''
    ? getStudentById($selected_student_id)
    : null;

$attemptNo = $student_data ? getAssessmentAttemptNo($selected_student_id, $assessmentType) : 1;
if ($student_data && !isset($GLOBALS['assessmentFrozenRead']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $review = assessmentRows(
        $conn,
        "SELECT admin_status FROM `{$approvalTable}` WHERE student_id = ? AND assessment_type = ? AND attempt_no = ?",
        [$selected_student_id, $assignmentType, $attemptNo]
    )[0] ?? [];
    if (in_array($review['admin_status'] ?? '', ['approved', 'returned'], true)) {
        $query = $_GET;
        $query['attempt_no'] = $attemptNo;
        $query['student_id'] = $selected_student_id;
        header('Location: assessment.php?' . http_build_query($query), true, 303);
        exit;
    }
}

$student_name = $student_data['student_name']
    ?? 'NO STUDENT FOUND';

$student_id = $student_data['student_id'] ?? '-';

$faculty = $student_data['faculty'] ?? '-';

$programme = $student_data['academic_programme'] ?? '-';

$level = $student_data['level_of_study'] ?? '-';

$research_title = $student_data['research_title'] ?? '-';

// ==================================================
// EXAMINER INFORMATION
// ==================================================

$student_examiners = $selected_student_id !== ''
    ? getExaminersByStudent(
        $selected_student_id,
        $assignmentType
    )
    : [];

if ($user_role === 'examiner') {

    $my_examiner = getMyExaminerInfo($session_id);

    $examiner_name = $my_examiner['examiner_name']
        ?? $session_name;

} else {

    $first_examiner = $student_examiners
        ? reset($student_examiners)
        : null;

    $examiner_name = $first_examiner['examiner_name']
        ?? '-';
}

// ==================================================
// SELECT EXAMINER ASSESSMENT TO VIEW
// ==================================================

$viewer_examiner_id = $user_role === 'examiner'
    ? $session_id
    : '';

$viewer_examiner_name = $examiner_name;

if ($user_role !== 'examiner') {

    if ($proposalFilterBy === 'examiner') {

        $viewer_examiner_id = $selectedExaminerFilter;

        $viewer_examiner_name =
            $proposalAllExaminers[
                $viewer_examiner_id
            ]['examiner_name'] ?? '-';

    } else {

        $requestedExaminer = $_GET['examiner_id'] ?? '';

        if (!is_string($requestedExaminer)) {
            $requestedExaminer = '';
        }

        foreach ($student_examiners as $assigned) {

            if (
                $assigned['examiner_id'] ===
                $requestedExaminer
            ) {

                $viewer_examiner_id = $requestedExaminer;

                $viewer_examiner_name =
                    $assigned['examiner_name'];

                break;
            }
        }

        if (
            $viewer_examiner_id === '' &&
            $student_examiners
        ) {

            $first = reset($student_examiners);

            $viewer_examiner_id =
                $first['examiner_id'];

            $viewer_examiner_name =
                $first['examiner_name'];
        }
    }
}

// In Examiner filter mode, show every Examiner
// assigned to a Student this account may access.
// In Student mode, retain the original filtered list.
if ($proposalFilterBy === 'examiner') {
    $student_examiners = array_values(
        $proposalAllExaminers
    );
}

// ==================================================
// EXISTING ASSESSMENT VARIABLES
// ==================================================

$assessment_save_key =
    'assessment_' .
    $assessmentType . '_' .
    $selected_student_id . '_' .
    $viewer_examiner_id . '_attempt_' . $attemptNo;

$is_view_only = ($user_role != 'examiner') || isset($GLOBALS['assessmentFrozenRead']);

$is_chairperson = (
    $user_role == 'chair' ||
    $user_role == 'chairperson'
);

// Temporary compatibility for Faculty/Admin accounts.
$isProposalAdmin = in_array(
    $user_role,
    ['admin'],
    true
);
/* =========================
   RUBRIC DATA
========================= */

require_once __DIR__ . '/assessment_rubric.php';
require_once __DIR__ . '/chair_assessment_api.php';

$rubricCategory = null;
$rubricError = '';
$criteria = [];

if ($student_data) {
    try {
        $rubricData = assessmentReadRubric(
            $assessmentType,
            $student_data
        );

        $criteria = $rubricData['criteria'];
        $rubricCategory = $rubricData['category'];

    } catch (RuntimeException $e) {
        $rubricError = $e->getMessage();
    }
} else {
    $rubricError = 'No student record found.';
}

$ratings = [
    'Exemplary' => 5,
    'Proficient' => 4,
    'Satisfactory' => 3,
    'Foundational' => 2,
    'Novice' => 1
];

function renderAssessmentPhdChoice(
    string $checkboxId,
    ?bool $selected = false,
    bool $disabled = false
): void {
    $id = htmlspecialchars($checkboxId, ENT_QUOTES, 'UTF-8');
    $disabledAttr = $disabled ? ' disabled' : '';
    $checkedAttr = $selected ? ' checked' : '';

    $statusClass = $selected === null
        ? 'phd-pending'
        : ($selected ? 'phd-yes' : 'phd-no');

    echo '<div class="assessment-phd-choice">'
        . '<input type="checkbox" class="assessment-phd-source"'
        . ' id="' . $id . '"'
        . $checkedAttr . $disabledAttr
        . ' hidden>'
        . '<div class="assessment-phd-value ' . $statusClass . '"'
        . ' id="' . $id . '_display"'
        . ' aria-live="polite">'
        . ($selected === null ? '—' : ($selected ? 'Yes' : 'No'))
        . '</div>'
        . '</div>';
}


// Security token for saving assessment.
if (empty($_SESSION['proposal_csrf'])) {
    $_SESSION['proposal_csrf'] = bin2hex(random_bytes(32));
}

function primeReleasedEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
// Set up the rubric view for students and supervisors after release.
$isReleasedRubricViewer = $assessmentType === 'proposal'
    && in_array($user_role, ['student', 'supervisor'], true);
$releasedRubricOptions = [];
$releasedExaminers = [];
$releasedChair = null;
$releasedRubricKey = '';

$ownsReleasedRubricStudent = $user_role === 'student'
    ? $selected_student_id === $session_id
    : ($student_data['supervisor_id'] ?? '') === $session_id;

$approvedRubricDecision = $selected_student_id !== '' && isset($student_list[$selected_student_id])
    ? primeChairReadDecision($conn, $selected_student_id, false, $assessmentType)
    : null;
$isAssessmentApproved = ($approvedRubricDecision['admin_status'] ?? '') === 'approved';
$isAssessmentReviewed = in_array(
    $approvedRubricDecision['admin_status'] ?? '',
    ['approved', 'returned'],
    true
);

if ($isReleasedRubricViewer && $selected_student_id !== '' && $ownsReleasedRubricStudent) {
    $releasePeriod = getAssignedAssessmentPeriod($conn, $chairpersonSchedule, $selected_student_id);

    if (
        getProposalPeriodStatus($releasePeriod) === 'closed'
        || ($releasePeriod === null && $isAssessmentReviewed)
    ) {
        $decision = $approvedRubricDecision;

        if (
            in_array($decision['admin_status'] ?? '', ['approved', 'returned'], true)
            && (
                in_array($decision['chair_status'] ?? '', ['submitted', 'finalized', 'completed'], true)
                || (
                    ($decision['admin_status'] ?? '') === 'approved'
                    && ($decision['chair_status'] ?? '') === 'draft'
                    && primeAssessmentApprovalState(
                        $conn,
                        $selected_student_id,
                        $student_data,
                        $assessmentType
                    )['ready']
                )
            )
        ) {
            $releasedChair = $decision;
            $releasedRubricOptions['chairperson'] = 'Chairperson';

            foreach (getExaminersByStudent($selected_student_id, $assignmentType) as $assignedExaminer) {
                $examinerId = (string) $assignedExaminer['examiner_id'];
                $draft = getAssessmentDraft($selected_student_id, $examinerId, $assessmentType);

                if ($draft !== null) {
                    $key = 'examiner:' . $examinerId;
                    $releasedRubricOptions[$key] = 'Examiner — ' . $assignedExaminer['examiner_name'];
                    $releasedExaminers[$key] = $examinerId;
                }
            }

            $requestedRubric = $_GET['rubric'] ?? '';
            $releasedRubricKey = is_string($requestedRubric) && isset($releasedRubricOptions[$requestedRubric])
                ? $requestedRubric
                : 'chairperson';
        }
    }
}

// LOAD SAVED PROPOSAL DEFENSE ASSESSMENT
$proposalDraft = null;

// Determine who is allowed to view the selected assessment.
$canViewProposalAssessment =
    (
        $user_role === 'examiner' &&
        $viewer_examiner_id === $session_id
    )
    ||
    in_array($user_role, ['admin'], true)
    ||
    (
        $is_chairperson &&
        ($student_data['chairperson_id'] ?? '') === $session_id
    );

if (
    $canViewProposalAssessment &&
    $selected_student_id !== '' &&
    $viewer_examiner_id !== ''
) {

    $verifyStmt = $conn->prepare(
        "SELECT assignment_id
     FROM examiner_assignment
     WHERE " . assessmentLatestSql('examiner_assignment') . " AND student_id = ?
       AND examiner_id = ?
       AND assessment_type = ?
     LIMIT 1"
    );

    $verifyStmt->bind_param(
        'sss',
        $selected_student_id,
        $viewer_examiner_id,
        $assignmentType
    );

    $verifyStmt->execute();

    $validAssignment = $verifyStmt->get_result()->fetch_assoc();

    $verifyStmt->close();

    if ($validAssignment) {
        $proposalDraft = getAssessmentDraft(
            $selected_student_id,
            $viewer_examiner_id,
            $assessmentType
        );

        // Admin sees finalized content, or any saved draft once the Examiner's
        // pre-presentation deadline has passed.
        if (
            $isProposalAdmin &&
            ($proposalDraft['submission_status'] ?? '') !== 'finalized' &&
            !primeExaminerEarlyDeadlinePassed($conn, $examinerSchedule, $selected_student_id)
        ) {
            $proposalDraft = null;
        }
    }
}

// GET SAVED PROPOSAL ATTACHMENTS
$proposalSignatureUrl = '';
$proposalPdfUrl = '';
$releasedSignatureFile = null;

if (isset($releasedExaminers[$releasedRubricKey])) {
    $viewer_examiner_id = $releasedExaminers[$releasedRubricKey];
    $viewer_examiner_name = preg_replace(
        '/^Examiner — /u',
        '',
        $releasedRubricOptions[$releasedRubricKey]
    );
    $examiner_name = $viewer_examiner_name;
    $proposalDraft = getAssessmentDraft($selected_student_id, $viewer_examiner_id, $assessmentType);
    if ($user_role === 'student' && empty($proposalDraft['consent_disclose'])) {
        $proposalDraft['brief_comment'] = '';
        $proposalDraft['remarks'] = [];
    }
}

$examinerSubmittedAt = null;
if ($selected_student_id !== '' && $viewer_examiner_id !== '') {

    $stmt = $conn->prepare(
        "SELECT p.assessment_id,
            p.signature_file,
            p.marked_pdf_file,
            p.submission_status,
            p.finalized_at,
            p.consent_disclose,
            COALESCE(pa.admin_status, 'pending') AS admin_status
     FROM `{$assessmentTable}` p
     JOIN examiner_assignment ea
         ON p.assignment_id = ea.assignment_id
     LEFT JOIN `{$approvalTable}` pa
    ON pa.attempt_no = ea.attempt_no AND pa.student_id = ea.student_id
   AND pa.assessment_type = ea.assessment_type
     WHERE " . assessmentLatestSql('ea') . " AND ea.student_id = ?
       AND ea.examiner_id = ?
       AND ea.assessment_type = ?
     LIMIT 1"
    );

    $stmt->bind_param(
        'sss',
        $selected_student_id,
        $viewer_examiner_id,
        $assignmentType
    );

    $stmt->execute();

    $files = $stmt->get_result()->fetch_assoc();

    if ($files) {
        if ($files['submission_status'] === 'finalized') {
            $examinerSubmittedAt = $files['finalized_at'] ?? null;
        }

        $isOwner = $user_role === 'examiner'
            && $session_id === $viewer_examiner_id;

        $isFaculty = in_array($user_role, ['admin'], true);

        $isFinalized = $files['submission_status'] === 'finalized';
        $isApproved = $files['admin_status'] === 'approved';

        $isChair = in_array($user_role, ['chair', 'chairperson'], true)
            && ($student_data['chairperson_id'] ?? '') === $session_id
            && getProposalPeriodStatus(
                getGlobalAssessmentPeriod($conn, $examinerSchedule)
            ) === 'closed';

        $isSupervisor = $user_role === 'supervisor'
            && ($student_data['supervisor_id'] ?? '') === $session_id
            && $isFinalized && $isApproved;

        $isStudent = $user_role === 'student'
            && $selected_student_id === $session_id
            && $isFinalized && $isApproved
            && (int) $files['consent_disclose'] === 1;

        $canViewSignature =
            $isOwner ||
            ($isFinalized && ($isFaculty || $isChair)) ||
            ($isFaculty && primeExaminerEarlyDeadlinePassed($conn, $examinerSchedule, $selected_student_id));

        $canViewPdf =
            $canViewSignature ||
            $isSupervisor ||
            $isStudent;

        $fileUrl = 'assessment_attachment.php?' . http_build_query([
            'assessment' => $assessmentType,
            'assessment_id' => (int) $files['assessment_id']
        ]);

        if ($canViewSignature && !empty($files['signature_file'])) {
            $proposalSignatureUrl = $fileUrl . '&type=signature';
        }

        if (isset($releasedExaminers[$releasedRubricKey]) && $isFinalized && $isApproved) {
            $releasedSignatureFile = $files['signature_file'];
        }

        if ($canViewPdf && !empty($files['marked_pdf_file'])) {
            $proposalPdfUrl = $fileUrl . '&type=pdf';
        }
    }
}
// Load the examiner and chairperson schedule for the selected student.
$proposalPeriod = getAssignedAssessmentPeriod(
    $conn,
    $examinerSchedule,
    $selected_student_id
);
$presentationPeriod = getProposalPresentationPeriod($conn, $selected_student_id);
$examinerWindow = getProposalExaminerWindow($proposalPeriod, $presentationPeriod);
$proposalPeriodStatus = getProposalPeriodStatus($examinerWindow);
$isExaminerPresentationDay = !empty($examinerWindow['presentation_day'])
    && $proposalPeriodStatus === 'open';

$chairpersonPeriod = getAssignedAssessmentPeriod(
    $conn,
    $chairpersonSchedule,
    $selected_student_id
);

$examinerFormDate = formatAssessmentFormDate($proposalPeriod);
if (!empty($examinerWindow['presentation_day'])) {
    $presentationDate = formatAssessmentFormDate($examinerWindow);
    if ($presentationDate !== '—') {
        $examinerFormDate = date('d/m/Y', strtotime($examinerWindow['opens_at']));
    }
}
$chairpersonFormDate = formatAssessmentFormDate($chairpersonPeriod);
$chairPhdUpgradeThreshold = 85;

// Older approved records may predate the per-student assessor schedules.
$examinerDateSource = '';
$chairpersonDateSource = '';
if ($isAssessmentApproved && ($examinerFormDate === '—' || $chairpersonFormDate === '—')) {
    $presentationKey = 'Date - ' . $assignmentType;
    $dateStmt = $conn->prepare(
        "SELECT assessment_at FROM assessment_periods
         WHERE assessment_type = ? AND student_id = ? AND semester_key = ''
         LIMIT 1"
    );
    $dateStmt->bind_param('ss', $presentationKey, $selected_student_id);
    $dateStmt->execute();
    $presentationDate = $dateStmt->get_result()->fetch_assoc()['assessment_at'] ?? null;
    $dateStmt->close();

    $readSavedDate = static function ($value): ?string {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime($value);
        return $timestamp === false || $timestamp <= 0 ? null : date('d/m/Y', $timestamp);
    };

    $presentation = $readSavedDate($presentationDate);
    $submitted = $readSavedDate($examinerSubmittedAt);
    $approved = $readSavedDate($approvedRubricDecision['admin_decided_at'] ?? null);

    if ($examinerFormDate === '—') {
        $examinerFormDate = $presentation ?? $submitted ?? $approved ?? '—';
        $examinerDateSource = $presentation !== null ? 'Recorded presentation date'
            : ($submitted !== null ? 'Examiner submission date' : ($approved !== null ? 'Admin approval date' : ''));
    }
    if ($chairpersonFormDate === '—') {
        $chairpersonFormDate = $approved ?? $presentation ?? '—';
        $chairpersonDateSource = $approved !== null ? 'Admin approval date'
            : ($presentation !== null ? 'Recorded presentation date' : '');
    }
}

// Chairperson summary and saved assessment.
// Examiner marks remain read-only.

$chairSummary = [
    'rows' => [],
    'ready' => false,
    'total' => null,
    'average' => null,
    'recommendation' => null
];

$chairCanSave = false;
$chairStored = null;
$chairDetails = [];
$chairStorageReady = false;
$chairFinalized = false;
$chairSignatureUrl = '';

$chairMaySeePresentationMarks = $is_chairperson
    && ($student_data['chairperson_id'] ?? '') === $session_id
    && $presentationPeriod !== null
    && getProposalPeriodStatus($presentationPeriod) !== 'scheduled'
    && in_array(getProposalPeriodStatus($chairpersonPeriod), ['open', 'closed'], true);

if (
    ($is_chairperson || $isProposalAdmin) &&
    $selected_student_id !== ''
) {
    $chairSummary = primeChairExaminerSummary(
        $conn,
        $selected_student_id,
        $criteria,
        $assessmentType,
        $chairMaySeePresentationMarks && !$isAssessmentApproved,
        $isAssessmentApproved ? null : ($presentationPeriod['opens_at'] ?? null),
        $proposalPeriod['opens_at'] ?? null
    );

    $chairStorageReady = primeChairHasDetailsColumn(
        $conn,
        $assessmentType
    );

    if ($chairStorageReady) {
        $chairStored = primeChairReadDecision(
            $conn,
            $selected_student_id,
            false,
            $assessmentType
        );

        $chairDetails = $chairStored['details'] ?? [];

        $chairFinalized =
            ($chairDetails['state'] ?? '') === 'finalized';

        if (!empty($chairDetails['signature_file'])) {
            $chairSignatureUrl =
                'chair_assessment_api.php?' . http_build_query([
                    'type' => $assessmentType,
                    'action' => 'signature_view',
                    'student_id' => $selected_student_id
                ]);
        }
    }

    $chairCanSave =
        $is_chairperson &&
        getProposalPeriodStatus($chairpersonPeriod) === 'open' &&
        $chairStorageReady &&
        primeChairCanEdit(
            $conn,
            $selected_student_id,
            $session_id,
            $chairSummary,
            $chairStored,
            $assessmentType
        );
}
if (($_GET['chair_live_marks'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$chairMaySeePresentationMarks || !$chairCanSave) {
        http_response_code(403);
        echo json_encode(['success' => false]);
        exit;
    }
    $rows = [];
    foreach ($chairSummary['rows'] as $row) {
        $rows[] = [
            'no' => (int) $row['examiner_no'],
            'total' => $row['total'],
        ];
    }
    echo json_encode([
        'success' => true,
        'rows' => $rows,
        'total' => $chairSummary['total'],
        'average' => $chairSummary['average'],
        'recommendation' => $chairSummary['recommendation'],
        'phd' => ($chairMaySeePresentationMarks || $isAssessmentApproved || ($isProposalAdmin && !$adminAssessmentHidden))
            && is_numeric($chairSummary['average'])
            ? ((float) $chairSummary['average'] >= $chairPhdUpgradeThreshold ? 'Yes' : 'No') : '—'
    ]);
    exit;
}
if ($releasedRubricKey === 'chairperson') {
    $chairStored = $releasedChair;
    $chairDetails = $chairStored['details'] ?? [];
    $chairDetails['recommendation'] ??= $chairStored['chair_recommendation'] ?? '';
    if (empty($chairDetails['consent'])) {
        $chairStored['chair_statement'] = '';
        $chairDetails['remarks'] = [];
    }
    $chairSummary = primeChairExaminerSummary($conn, $selected_student_id, $criteria, $assessmentType);
    if (is_numeric($chairDetails['average'] ?? null)) {
        $chairSummary['average'] = (float) $chairDetails['average'];
    }
    $chairStorageReady = true;
    $chairFinalized = true;
    $chairCanSave = false;
    $releasedSignatureFile = $chairDetails['signature_file'] ?? null;
}

// Prefer the approved snapshot for historical Chairperson results.
if ($isAssessmentApproved && is_numeric($chairDetails['average'] ?? null)) {
    $chairSummary['average'] = (float) $chairDetails['average'];
}

// Serve only the saved signature for the authorized, released rubric.
$isSignatureRequest = ($_GET['file'] ?? '') === 'released-signature';
if ($isSignatureRequest || $releasedSignatureFile !== null) {
    $signaturePath = null;
    if (
        $releasedRubricKey !== '' &&
        is_string($releasedSignatureFile) &&
        preg_match('/^[a-f0-9]{40}\.(png|jpg)\z/', $releasedSignatureFile)
    ) {
        $directory = realpath(primeChairStorage());
        if ($directory !== false) {
            $path = realpath($directory . DIRECTORY_SEPARATOR . $releasedSignatureFile);
            if ($path !== false && dirname($path) === $directory && is_file($path) && is_readable($path)) {
                $signaturePath = $path;
            }
        }
    }

    if ($isSignatureRequest) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            http_response_code(405);
            exit;
        }
        if (($_GET['rubric'] ?? '') !== $releasedRubricKey || $signaturePath === null) {
            http_response_code(404);
            exit;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($signaturePath);
        if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($signaturePath);
        exit;
    }

    if ($signaturePath !== null) {
        $signatureUrl = 'assessment.php?' . http_build_query([
            'type' => $assessmentType,
            'student_id' => $selected_student_id,
            'rubric' => $releasedRubricKey,
            'file' => 'released-signature'
        ]);
        if ($releasedRubricKey === 'chairperson') {
            $chairSignatureUrl = $signatureUrl;
        } else {
            $proposalSignatureUrl = $signatureUrl;
        }
    }
}

/* ========================================
   ADMIN APPROVAL
======================================== */

$adminApprovalError = '';
$adminApprovalNotice = '';

$adminApprovalState = null;
$adminCanApprove = false;
$adminCanReview = false;
$adminAlreadyApproved = false;

$approvalNoticeKey =
    'assessment_approval_' .
    $assessmentType . '_' .
    $selected_student_id;

if ($isProposalAdmin) {
    $adminApprovalNotice = $_SESSION[$approvalNoticeKey] ?? '';
    unset($_SESSION[$approvalNoticeKey]);
}

/*
 * Publish only the selected student's finalized Chairperson result.
 */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    in_array($_POST['action'] ?? '', ['approve_proposal_result', 'reevaluate_proposal_result'], true)
) {
    $approvalTransactionStarted = false;
    $reevaluate = $_POST['action'] === 'reevaluate_proposal_result';

    try {
        if (!$isProposalAdmin) {
            throw new DomainException(
                'Only Admin can approve assessment results.'
            );
        }

        $postedStudent = $_POST['student_id'] ?? '';
        $token = $_POST['csrf_token'] ?? '';

        if (
            !is_string($token) ||
            empty($_SESSION['proposal_csrf']) ||
            !hash_equals($_SESSION['proposal_csrf'], $token)
        ) {
            throw new DomainException(
                'Session expired. Refresh the page.'
            );
        }

        if (
            !is_string($postedStudent) ||
            $postedStudent === '' ||
            $postedStudent !== $selected_student_id ||
            !isset($accessible_student_list[$postedStudent]) ||
            ($_GET['schedule_stage'] ?? '') !== 'chairperson'
        ) {
            throw new DomainException(
                'Invalid student or assessment selection.'
            );
        }

        mysqli_report(
            MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT
        );

        $conn->begin_transaction();
        $approvalTransactionStarted = true;

        // Coordinate approval with individual reopening.
        $lockStudent = $conn->prepare(
            'SELECT *
             FROM student
             WHERE student_id = ?
             FOR UPDATE'
        );

        $lockStudent->bind_param('s', $postedStudent);
        $lockStudent->execute();

        $approvalStudent = $lockStudent
            ->get_result()
            ->fetch_assoc();

        $lockStudent->close();
        $attemptNo = assertAssessmentAttemptEditable($conn, $postedStudent, $assessmentType, $_POST['attempt_no'] ?? null, true);

        if (!$approvalStudent) {
            throw new DomainException('Student record not found.');
        }

        $lockedApproval = primeChairReadDecision(
            $conn,
            $postedStudent,
            true,
            $assessmentType
        );

        if (!$lockedApproval) {
            throw new DomainException(
                'No Chairperson assessment found.'
            );
        }

        if (
            ($lockedApproval['admin_status'] ?? '') === 'approved'
        ) {
            throw new DomainException(
                'This result has already been approved.'
            );
        }

        $lockAssignments = $conn->prepare(
            "SELECT assignment_id
     FROM examiner_assignment
     WHERE " . assessmentLatestSql('examiner_assignment') . " AND student_id = ?
       AND assessment_type = ?
     FOR UPDATE"
        );

        $lockAssignments->bind_param(
            'ss',
            $postedStudent,
            $assignmentType
        );

        $lockAssignments->execute();
        $lockAssignments->get_result()->fetch_all(MYSQLI_ASSOC);
        $lockAssignments->close();

        $lockAssessments = $conn->prepare(
            "SELECT a.assessment_id
     FROM `{$assessmentTable}` a
     JOIN examiner_assignment ea
         ON ea.assignment_id = a.assignment_id
     WHERE " . assessmentLatestSql('ea') . " AND ea.student_id = ?
       AND ea.assessment_type = ?
     FOR UPDATE"
        );

        $lockAssessments->bind_param(
            'ss',
            $postedStudent,
            $assignmentType
        );

        $lockAssessments->execute();
        $lockAssessments->get_result()->fetch_all(MYSQLI_ASSOC);
        $lockAssessments->close();

        foreach ([$examinerSchedule, $chairpersonSchedule] as $scheduleKey) {
            $approvalPeriod = getGlobalAssessmentPeriod($conn, $scheduleKey, true, $postedStudent);
            if ($scheduleKey === $examinerSchedule) {
                $approvalPeriod = getProposalExaminerWindow(
                    $approvalPeriod,
                    getProposalPresentationPeriod($conn, $postedStudent, true)
                );
            }
            if (getProposalPeriodStatus($approvalPeriod) !== 'closed') {
                throw new DomainException('Approval is available after both assessment deadlines.');
            }
        }

        // Recalculate on the server immediately before approval.
        $approvalCheck = primeAssessmentApprovalState(
            $conn,
            $postedStudent,
            $approvalStudent,
            $assessmentType
        );

        if (!$reevaluate && !$approvalCheck['ready']) {
            throw new DomainException(
                'All assigned Examiners and the Chairperson must '
                . 'submit their assessments before approval.'
            );
        }

        $adminId = (string) $_SESSION['user_id'];
        $approvedAt = date('Y-m-d H:i:s');

        $reviewStatus = $reevaluate ? 'returned' : 'approved';
        $savedReviewDetails = $approvalCheck['details'];
        if (!$reevaluate) {
            $results = $approvalCheck['summary'];
            $savedReviewDetails['average'] = $results['average'];
            $savedReviewDetails['recommendation'] = $results['recommendation'];
            $savedReviewDetails['phd_upgrade'] = (float) $results['average'] >= $chairPhdUpgradeThreshold;
        }
        $reviewDetails = json_encode($savedReviewDetails, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $approveStmt = $conn->prepare(
            "UPDATE `{$approvalTable}`
     SET admin_status = ?,
         admin_user_id = ?,
         admin_decided_at = ?,
         chair_details = ?
     WHERE student_id = ?
       AND assessment_type = ?
       AND attempt_no = {$attemptNo}
       AND admin_status = 'pending'"
        );
        $approveStmt->bind_param(
            'ssssss',
            $reviewStatus,
            $adminId,
            $approvedAt,
            $reviewDetails,
            $postedStudent,
            $assignmentType
        );

        $approveStmt->execute();

        if ($approveStmt->affected_rows !== 1) {
            throw new RuntimeException(
                'Approval record changed. Refresh and try again.'
            );
        }

        $approveStmt->close();
        freezeAssessmentAttempt($conn, $postedStudent, $assessmentType, $attemptNo);

        $conn->commit();
        $approvalTransactionStarted = false;

        $_SESSION[$approvalNoticeKey] =
            $reevaluate ? 'Returned for re-evaluation. Set the new schedule in Assignment Management.'
            : 'Result approved and published to Research Progress.';

        $redirectQuery = http_build_query([
            'type' => $assessmentType,
            'schedule_stage' => 'chairperson',
            'filter_by' => 'student',
            'chairperson_id' => $approvalStudent['chairperson_id'],
            'student_id' => $postedStudent
        ]);

        header(
            'Location: assessment.php?' .
            $redirectQuery .
            '#adminApprovalPanel'
        );
        exit;

    } catch (Throwable $e) {
        if ($approvalTransactionStarted) {
            $conn->rollback();
        }

        if ($e instanceof DomainException) {
            $adminApprovalError = $e->getMessage();
        } else {
            error_log(
                'PRIME Admin approval: ' . $e->getMessage()
            );

            $adminApprovalError =
                'Unable to approve the result. Check the PHP error log.';
        }
    }
}

/*
 * Read the panel state after loading the Chairperson assessment.
 */
if (
    $isProposalAdmin &&
    $student_data &&
    $chairStorageReady
) {
    try {
        $adminApprovalState = primeAssessmentApprovalState(
            $conn,
            $selected_student_id,
            $student_data,
            $assessmentType
        );

        $adminAlreadyApproved = (
            ($adminApprovalState['approval']['admin_status'] ?? '')
            === 'approved'
        );

        // Admin may review after both assessment deadlines have ended.
        $adminCanReview = (
            ($adminApprovalState['approval']['admin_status'] ?? '') === 'pending'
            && $proposalPeriodStatus === 'closed'
            && getProposalPeriodStatus($chairpersonPeriod) === 'closed'
        );
        $adminCanApprove = $adminCanReview && $adminApprovalState['ready'];

    } catch (Throwable $e) {
        error_log(
            'PRIME approval panel: ' . $e->getMessage()
        );

        $adminApprovalError =
            'Unable to load the approval information.';
    }
}

// Same recommendation status classes used by the Examiner rubric.
$chairRecommendationText = (string) ($chairSummary['recommendation'] ?? '—');
$chairRecommendationUpper = strtoupper(trim($chairRecommendationText));
$chairRecommendationClass = 'rec-pending';

if (strpos($chairRecommendationUpper, 'PASS') === 0) {
    $chairRecommendationClass = 'rec-pass';
} elseif (preg_match('/RE[\s-]*EVALUATION/i', $chairRecommendationUpper)) {
    $chairRecommendationClass = 'rec-correction';
} elseif (strpos($chairRecommendationUpper, 'FAIL') === 0) {
    $chairRecommendationClass = 'rec-fail';
}

/* ========================================
EXAMINER COMPLETION STATUS
======================================== */

$examinerCompletionList = [];

if (
    in_array($user_role, ['admin'], true) &&
    $selected_student_id !== ''
) {

    $completionStmt = $conn->prepare(
        "SELECT ea.examiner_id,
            e.examiner_name,
            p.signature_file
     FROM examiner_assignment ea
     JOIN examiner e
         ON e.examiner_id = ea.examiner_id
     LEFT JOIN `{$assessmentTable}` p
         ON p.assignment_id = ea.assignment_id
     WHERE " . assessmentLatestSql('ea') . " AND ea.student_id = ?
       AND ea.assessment_type = ?
     ORDER BY ea.examiner_no"
    );

    $completionStmt->bind_param(
        'ss',
        $selected_student_id,
        $assignmentType
    );

    $completionStmt->execute();

    $completionResult = $completionStmt->get_result();

    while ($examinerRow = $completionResult->fetch_assoc()) {

        $saved = getAssessmentDraft(
            $selected_student_id,
            $examinerRow['examiner_id'],
            $assessmentType
        );

        $savedRatings = $saved['ratings'] ?? [];
        $completedRatings = 0;

        foreach (array_column($criteria, 'code') as $code) {

            $rating = $savedRatings[$code] ?? null;

            if (
                $rating !== null &&
                in_array((string) $rating, ['1', '2', '3', '4', '5'], true)
            ) {
                $completedRatings++;
            }
        }

        $hasSignature = !empty($examinerRow['signature_file']);

        $isComplete = (
            count($criteria) > 0 &&
            $completedRatings === count($criteria) &&
            $hasSignature
        );

        $examinerCompletionList[] = [
            'examiner_id' => $examinerRow['examiner_id'],
            'examiner_name' => $examinerRow['examiner_name'],
            'ratings_completed' => $completedRatings,
            'has_signature' => $hasSignature,
            'status' => $isComplete ? 'Complete' : 'Incomplete'
        ];
    }

    $completionStmt->close();
}

// Shared stage selection for Admin/Faculty: one selector, used by the page and countdown.
$countdownStage = $is_chairperson ? 'chairperson' : 'examiner';
if ($isProposalAdmin) {
    $requestedStage = $_GET['schedule_stage'] ?? 'examiner';
    $countdownStage = in_array($requestedStage, ['examiner', 'chairperson'], true)
        ? $requestedStage : 'examiner';
}

// Resolve the Chairperson already assigned to the selected student (no duplicate selector).
$assignedChairpersonName = 'Not assigned';
if (!empty($student_data['chairperson_id'])) {
    $chairNameStmt = $conn->prepare('SELECT chairperson_name FROM chairperson WHERE staff_id = ? LIMIT 1');
    $chairId = (string) $student_data['chairperson_id'];
    $chairNameStmt->bind_param('s', $chairId);
    $chairNameStmt->execute();
    $chairNameRow = $chairNameStmt->get_result()->fetch_assoc();
    $chairNameStmt->close();
    $assignedChairpersonName = $chairNameRow['chairperson_name'] ?? $chairId;
}
?>

<!DOCTYPE html>

<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PRIME System - <?= htmlspecialchars(
        $assignmentType,
        ENT_QUOTES,
        'UTF-8'
    ) ?></title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet" href="assets/assessment.css?v=<?= filemtime(__DIR__ . '/assets/assessment.css') ?>">
    <link rel="stylesheet"
        href="assets/chairperson_assessment.css?v=<?= filemtime(__DIR__ . '/assets/chairperson_assessment.css') ?>">
    <?php if ($isReleasedRubricViewer): ?>
        <style>
            .examiner-view-select-form.released-rubric-picker {
                margin: 0 0 1.25rem;
                gap: .5rem;
            }

            .released-rubric-picker fieldset {
                margin: 0;
                padding: 0;
                border: 0;
                background: transparent;
                min-inline-size: 0;
            }

            .released-rubric-picker legend,
            .released-rubric-picker>label {
                color: #152652;
                font-size: .95rem;
                font-weight: 700;
            }

            .released-rubric-picker legend {
                margin-bottom: .45rem;
            }

            .released-rubric-picker select {
                width: min(100%, 31rem);
                padding: .55rem .3rem;
                background: transparent;
                border: 0;
                border-radius: 0;
                border-bottom: 1px solid #8495b4;
                font: inherit;
                color: #152652;
                cursor: pointer;
            }

            .released-rubric-picker fieldset label {
                display: flex;
                align-items: center;
                gap: .65rem;
                min-height: 2.4rem;
                color: #344361;
                font-weight: 500;
                cursor: pointer;
            }

            .released-rubric-picker input[type="radio"] {
                margin: 0;
                flex: none;
                accent-color: #000080;
                cursor: pointer;
            }

            .released-rubric-picker label:has(input:checked),
            .released-rubric-picker fieldset label:hover {
                color: #000080;
            }

            .released-rubric-picker label:has(input:checked) {
                font-weight: 700;
            }

            .released-rubric-picker :is(select, input):focus-visible {
                outline: 2px solid #000080;
                outline-offset: 3px;
            }
        </style>
    <?php endif; ?>

    <?= renderAssessmentAttemptClient($attemptNo) ?>

</head>

<body>

    <?php require __DIR__ . '/sidebar.php'; ?>
    <!-- Proposal Defense form and results for the current role. -->
    <main class="main-workspace proposal-workspace" data-user-role="<?php echo htmlspecialchars($user_role); ?>">

        <h1 class="proposal-title">
            <?php echo htmlspecialchars($assessmentTitle, ENT_QUOTES, 'UTF-8'); ?>
        </h1>

        <p class="proposal-subtitle">
            <?php echo htmlspecialchars($assessmentSubtitle, ENT_QUOTES, 'UTF-8'); ?>
        </p>

        <?php if ($rubricCategory !== null) { ?>

            <p class="proposal-subtitle">
                Rubric Category:
                <strong>
                    <?php echo $rubricCategory === 'ste'
                        ? 'Science, Technology and Engineering'
                        : 'Social Sciences'; ?>
                </strong>
            </p>

        <?php } else { ?>

            <p class="proposal-period-info">
                <?php echo htmlspecialchars($rubricError); ?>
            </p>

        <?php } ?>

        <?php if ($isProposalAdmin): ?>
            <?php
            $adminViewingChair = $countdownStage === 'chairperson';

            $adminAssessorOptions = $adminViewingChair
                ? $proposalAllChairpersons
                : $proposalAllExaminers;

            $adminAssessorField = $adminViewingChair
                ? 'chairperson_id'
                : 'examiner_id';

            $adminAssessorLabel = $adminViewingChair
                ? 'Chairperson'
                : 'Examiner';

            $adminSelectedAssessor = $adminViewingChair
                ? $selectedChairpersonFilter
                : $selectedExaminerFilter;
            ?>

            <!-- Change assessment stage. -->
            <form method="GET" action="assessment.php" class="examiner-view-select-form student-select-form"
                data-assessment-catalog>

                <input type="hidden" name="type" value="<?= htmlspecialchars($assessmentType, ENT_QUOTES, 'UTF-8') ?>">

                <label for="proposalScheduleStage">
                    View Assessment Stage:
                </label>

                <select id="proposalScheduleStage" name="schedule_stage" onchange="this.form.submit()">

                    <option value="examiner" <?= !$adminViewingChair ? 'selected' : '' ?>>
                        Examiner
                    </option>

                    <option value="chairperson" <?= $adminViewingChair ? 'selected' : '' ?>>
                        Chairperson
                    </option>
                </select>
            </form>

            <!-- Choose an Examiner or Chairperson. -->
            <form method="GET" action="assessment.php" class="examiner-view-select-form student-select-form"
                data-assessment-catalog>

                <input type="hidden" name="type" value="<?= htmlspecialchars($assessmentType, ENT_QUOTES, 'UTF-8') ?>">

                <input type="hidden" name="schedule_stage"
                    value="<?= htmlspecialchars($countdownStage, ENT_QUOTES, 'UTF-8') ?>">

                <input type="hidden" name="filter_by" value="<?= $adminViewingChair ? 'student' : 'examiner' ?>">

                <label for="proposalAdminAssessor">
                    Select <?= $adminAssessorLabel ?>:
                </label>

                <select id="proposalAdminAssessor" name="<?= $adminAssessorField ?>" onchange="this.form.submit()"
                    <?= empty($adminAssessorOptions) ? 'disabled' : '' ?>>

                    <?php if (empty($adminAssessorOptions)): ?>
                        <option value="">
                            No assigned <?= strtolower($adminAssessorLabel) ?> found
                        </option>
                    <?php endif; ?>

                    <?php foreach ($adminAssessorOptions as $assessorId => $assessor): ?>
                        <?php
                        $assessorName = $adminViewingChair
                            ? $assessor['chairperson_name']
                            : $assessor['examiner_name'];
                        ?>

                        <option value="<?= htmlspecialchars((string) $assessorId, ENT_QUOTES, 'UTF-8') ?>" <?= (string) $assessorId === $adminSelectedAssessor ? 'selected' : '' ?>>

                            <?= htmlspecialchars($assessorName, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <!-- Reuse the existing selectable-row design for students. -->
            <section class="proposal-card">
                <div class="section-title">
                    Select Student
                </div>

                <?php if (empty($student_list)): ?>
                    <p class="proposal-period-info">
                        No students assigned to this
                        <?= strtolower($adminAssessorLabel) ?>.
                    </p>
                <?php else: ?>
                    <form method="GET" action="assessment.php" class="proposal-completion-list" data-assessment-catalog>

                        <input type="hidden" name="type" value="<?= htmlspecialchars($assessmentType, ENT_QUOTES, 'UTF-8') ?>">

                        <input type="hidden" name="schedule_stage"
                            value="<?= htmlspecialchars($countdownStage, ENT_QUOTES, 'UTF-8') ?>">

                        <input type="hidden" name="filter_by" value="<?= $adminViewingChair ? 'student' : 'examiner' ?>">

                        <input type="hidden" name="<?= $adminAssessorField ?>"
                            value="<?= htmlspecialchars($adminSelectedAssessor, ENT_QUOTES, 'UTF-8') ?>">

                        <?php foreach ($student_list as $assignedStudent): ?>
                            <?php
                            $optionStudentId = (string) $assignedStudent['student_id'];
                            ?>

                            <label class="proposal-completion-option">
                                <input type="radio" name="student_id"
                                    value="<?= htmlspecialchars($optionStudentId, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $selected_student_id === $optionStudentId ? 'checked' : '' ?> onchange="this.form.submit()">

                                <span>
                                    <strong>
                                        <?= htmlspecialchars(
                                            $assignedStudent['student_name'],
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </strong>

                                    (<?= htmlspecialchars($optionStudentId, ENT_QUOTES, 'UTF-8') ?>)
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </form>
                <?php endif; ?>
            </section>
            <?php if ($adminAttemptOptions): ?>
                <form method="GET" action="assessment.php" class="examiner-view-select-form student-select-form">

                    <input type="hidden" name="type" value="<?= htmlspecialchars(
                        $assessmentType,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">

                    <input type="hidden" name="schedule_stage" value="<?= htmlspecialchars(
                        $countdownStage,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">

                    <input type="hidden" name="filter_by" value="<?= $adminViewingChair
                        ? 'student' : 'examiner' ?>">

                    <input type="hidden" name="<?= $adminAssessorField ?>" value="<?= htmlspecialchars(
                          $adminSelectedAssessor,
                          ENT_QUOTES,
                          'UTF-8'
                      ) ?>">

                    <input type="hidden" name="student_id" value="<?= htmlspecialchars(
                        $selected_student_id,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">

                    <label for="adminAssessmentAttempt">
                        Assessment Attempt:
                    </label>

                    <select id="adminAssessmentAttempt" name="attempt_no" onchange="this.form.submit()">

                        <?php foreach (
                            $adminAttemptOptions as $number => $state
                        ): ?>
                            <?php
                            $stateLabel = match ($state) {
                                'approved' => 'Approved',
                                'returned' => 'Re-evaluation',
                                default => 'In progress',
                            };
                            ?>

                            <option value="<?= (int) $number ?>" <?= (int) $number === (int) $attemptNo
                                   ? 'selected' : '' ?>>

                                Attempt <?= (int) $number ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <!-- =====================================
 SELECT EXAMINER - SEARCHABLE DROPDOWN

===================================== -->

        <?php if (!$isReleasedRubricViewer && $user_role !== 'examiner' && !$is_chairperson && !$isProposalAdmin) { ?>

            <form method="GET" action="assessment.php" class="examiner-view-select-form">

                <input type="hidden" name="filter_by" value="examiner">

                <input type="hidden" name="type"
                    value="<?php echo htmlspecialchars($assessmentType, ENT_QUOTES, 'UTF-8'); ?>">

                <input type="hidden" name="student_id" value="<?php echo htmlspecialchars($selected_student_id); ?>">

                <input type="hidden" name="examiner_id" id="proposalSelectedExaminer"
                    value="<?php echo htmlspecialchars($viewer_examiner_id); ?>">

                <label for="proposalExaminerCombo">
                    Select Examiner Assessment:
                </label>

                <div class="proposal-combobox" data-target="proposalSelectedExaminer">

                    <div class="proposal-combo-control">

                        <i class="fa-solid fa-magnifying-glass"></i>

                        <input type="text" id="proposalExaminerCombo" class="proposal-combo-input"
                            placeholder="Search examiner name or ID..." autocomplete="off" role="combobox"
                            aria-autocomplete="list" aria-expanded="false" aria-controls="proposalExaminerOptions" value="<?php
                            echo htmlspecialchars(
                                $viewer_examiner_id !== ''
                                ? $viewer_examiner_name
                                : '',
                                ENT_QUOTES,
                                'UTF-8'
                            );
                            ?>">

                    </div>

                    <div class="proposal-combo-list" id="proposalExaminerOptions" role="listbox" hidden>

                        <?php
                        $examiner_no = 1;

                        foreach ($proposalAllExaminers as $examiner_key => $examiner) {

                            $option_examiner_id =
                                $examiner['examiner_id'] ?? $examiner_key;

                            $option_examiner_name =
                                $examiner['examiner_name'] ?? 'Examiner';

                            $option_label = $option_examiner_name;
                            ?>

                            <button type="button" class="proposal-combo-option" role="option"
                                id="proposalExaminerOption<?php echo $examiner_no; ?>" data-value="<?php echo htmlspecialchars(
                                       (string) $option_examiner_id,
                                       ENT_QUOTES,
                                       'UTF-8'
                                   ); ?>" aria-selected="<?php echo
                                        $viewer_examiner_id == $option_examiner_id
                                        ? 'true'
                                        : 'false';
                                    ?>">

                                <?php echo htmlspecialchars(
                                    $option_label,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ); ?>

                            </button>

                            <?php
                            $examiner_no++;
                        }
                        ?>

                        <div class="proposal-combo-empty" hidden>
                            No matching examiner found.
                        </div>

                    </div>

                </div>

            </form>

        <?php } ?>
        <?php if (
            $isAttemptAssessor
            && !empty($examinerAttemptOptions)
        ): ?>
            <form method="GET" action="assessment.php" class="examiner-view-select-form student-select-form">

                <input type="hidden" name="type" value="<?= htmlspecialchars(
                    $assessmentType,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">

                <input type="hidden" name="student_id" value="<?= htmlspecialchars(
                    $selected_student_id,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">
                <input type="hidden" name="schedule_stage" value="<?= $user_role === 'examiner'
                    ? 'examiner'
                    : 'chairperson' ?>">

                <label for="examinerAttemptSelect">
                    Assessment Attempt:
                </label>

                <select id="examinerAttemptSelect" name="attempt_no" class="prime-filter-select"
                    onchange="this.form.submit()">

                    <?php foreach (
                        $examinerAttemptOptions as $number => $state
                    ): ?>
                        <option value="<?= (int) $number ?>" <?= (int) $number === (int) $attemptNo
                               ? 'selected' : '' ?>>
                            <?= htmlspecialchars(
                                'Attempt ' . $number,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </form>
        <?php endif; ?>


        <!-- =====================================
 SELECT STUDENT - SEARCHABLE DROPDOWN

===================================== -->

        <?php if (
            $user_role !== 'student' &&
            !$isProposalAdmin &&
            !empty($student_list)
        ) { ?>

            <form method="GET" action="assessment.php" class="examiner-view-select-form" data-assessment-catalog>

                <input type="hidden" name="filter_by" value="student">
                <?php if ($isProposalAdmin): ?>
                    <input type="hidden" name="schedule_stage"
                        value="<?= htmlspecialchars((string) ($_GET['schedule_stage'] ?? 'examiner'), ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>

                <input type="hidden" name="type"
                    value="<?php echo htmlspecialchars($assessmentType, ENT_QUOTES, 'UTF-8'); ?>">

                <input type="hidden" name="student_id" id="proposalSelectedStudent"
                    value="<?php echo htmlspecialchars($selected_student_id); ?>">

                <!-- Keep the current examiner when switching students -->
                <?php if ($user_role !== 'examiner' && $viewer_examiner_id !== '') { ?>

                    <input type="hidden" name="examiner_id"
                        value="<?php echo htmlspecialchars($viewer_examiner_id, ENT_QUOTES, 'UTF-8'); ?>">

                <?php } ?>

                <label for="proposalStudentCombo">
                    Select Student:
                </label>

                <div class="proposal-combobox" data-target="proposalSelectedStudent">

                    <div class="proposal-combo-control">

                        <i class="fa-solid fa-magnifying-glass"></i>

                        <input type="text" id="proposalStudentCombo" class="proposal-combo-input"
                            placeholder="Search student name or ID..." autocomplete="off" role="combobox"
                            aria-autocomplete="list" aria-expanded="false" aria-controls="proposalStudentOptions" value="<?php
                            echo htmlspecialchars(
                                $student_name . ' (' . $selected_student_id . ')',
                                ENT_QUOTES,
                                'UTF-8'
                            );
                            ?>">

                    </div>

                    <div class="proposal-combo-list" id="proposalStudentOptions" role="listbox" hidden>

                        <?php
                        $student_option_no = 1;

                        foreach ($student_list as $student) {

                            $option_student_id = $student['student_id'];

                            $option_student_label =
                                $student['student_name'] .
                                ' (' . $option_student_id . ')';
                            ?>

                            <button type="button" class="proposal-combo-option" role="option"
                                id="proposalStudentOption<?php echo $student_option_no; ?>" data-value="<?php echo htmlspecialchars(
                                       $option_student_id,
                                       ENT_QUOTES,
                                       'UTF-8'
                                   ); ?>" aria-selected="<?php echo
                                        $selected_student_id == $option_student_id
                                        ? 'true'
                                        : 'false';
                                    ?>">

                                <?php echo htmlspecialchars(
                                    $option_student_label,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ); ?>

                            </button>

                            <?php
                            $student_option_no++;
                        }
                        ?>

                        <div class="proposal-combo-empty" hidden>
                            No matching student found.
                        </div>

                    </div>

                </div>

            </form>

        <?php } ?>

        <?php if ($isReleasedRubricViewer): ?>
            <div>
                <?php
                $releasedAttempts = $GLOBALS['releasedProposalAttempts'][$selected_student_id] ?? [];
                $selectedReleasedAttempt = (int) ($_GET['attempt_no'] ?? 0);
                ?>

                <?php if ($releasedAttempts): ?>
                    <form method="get" action="assessment.php" class="examiner-view-select-form student-select-form">
                        <input type="hidden" name="type" value="proposal">
                        <input type="hidden" name="student_id" value="<?= primeReleasedEscape($selected_student_id) ?>">

                        <label for="releasedAttempt">Assessment Attempt:</label>
                        <select id="releasedAttempt" name="attempt_no" onchange="this.form.submit()">
                            <?php foreach ($releasedAttempts as $number): ?>
                                <option value="<?= $number ?>" <?= $number === $selectedReleasedAttempt ? 'selected' : '' ?>>
                                    Attempt <?= $number ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <noscript><button type="submit">View Attempt</button></noscript>
                    </form>
                <?php endif; ?>

                <?php if (!$releasedRubricOptions): ?>
                    <p>The assessment rubrics are not available yet.</p>
                <?php else: ?>
                    <form method="get" action="assessment.php" class="examiner-view-select-form released-rubric-picker">
                        <input type="hidden" name="type" value="<?= primeReleasedEscape($assessmentType) ?>">
                        <input type="hidden" name="student_id" value="<?= primeReleasedEscape($selected_student_id) ?>">

                        <?php if ($selectedReleasedAttempt > 0): ?>
                            <input type="hidden" name="attempt_no" value="<?= $selectedReleasedAttempt ?>">
                        <?php endif; ?>

                        <fieldset>
                            <legend>Select Rubric</legend>

                            <?php foreach ($releasedRubricOptions as $key => $label): ?>
                                <div>
                                    <label>
                                        <input type="radio" name="rubric" value="<?= primeReleasedEscape($key) ?>"
                                            <?= $key === $releasedRubricKey ? 'checked' : '' ?> onchange="this.form.submit()">
                                        <?= primeReleasedEscape($label) ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </fieldset>

                        <noscript><button type="submit">View Rubric</button></noscript>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php
        $countdownPeriod = $countdownStage === 'chairperson'
            ? $chairpersonPeriod
            : $examinerWindow;

        $countdownStatus = getProposalPeriodStatus($countdownPeriod);
        $countdownStageLabel = $countdownStage === 'chairperson'
            ? 'Chairperson'
            : 'Examiner';

        $show_assessment_form = $isReleasedRubricViewer
            ? $releasedRubricKey !== ''
            : ($selected_student_id !== '' && $student_data && $criteria
                && ($isProposalAdmin
                    || ($is_chairperson && ($student_data['chairperson_id'] ?? '') === $session_id)
                    || ($user_role === 'examiner' && isset($student_list[$selected_student_id]))));
        ?>

        <?php if (
            !$isReleasedRubricViewer
            && !$isAssessmentApproved
            && $countdownPeriod !== null
        ): ?>
            <section class="proposal-card" id="proposalPeriodSection">
                <div class="section-title">
                    <?= htmlspecialchars(
                        $assignmentType,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?> — <?= $countdownStageLabel ?> Assessment Countdown
                </div>

                <?php if ($countdownPeriod): ?>
                    <p class="proposal-period-info">
                        <strong>Opening:</strong>
                        <?= date('d M Y', strtotime($countdownPeriod['opens_at'])) ?>
                    </p>
                    <p class="proposal-period-info">
                        <strong>Closing:</strong>
                        <?php
                        // A date-only closing is stored as midnight of the next day; show the last open day.
                        $countdownCloseTs = strtotime($countdownPeriod['closes_at']);
                        if (date('H:i:s', $countdownCloseTs) === '00:00:00') {
                            $countdownCloseTs -= 1;
                        }
                        ?>
                        <?= date('d M Y', $countdownCloseTs) ?>
                    </p>
                <?php endif; ?>

                <!-- Preserve #proposalCountdown for the existing Examiner Auto-Save permission check. -->
                <div id="proposalCountdown" class="proposal-countdown-wrap" role="timer" aria-live="off"
                    data-open-ts="<?= $countdownPeriod ? strtotime($countdownPeriod['opens_at']) : 0 ?>"
                    data-close-ts="<?= $countdownPeriod ? strtotime($countdownPeriod['closes_at']) : 0 ?>"
                    data-server-now-ts="<?= time() ?>"
                    data-server-status="<?= htmlspecialchars($countdownStatus, ENT_QUOTES, 'UTF-8') ?>">

                    <div id="proposalCountdownLabel" class="proposal-countdown-label">
                        Loading assessment countdown...
                    </div>

                    <div id="proposalCountdownTime" class="proposal-countdown-clock">
                        --d : --h : --m : --s
                    </div>

                    <p id="proposalCountdownNote" class="proposal-countdown-note"></p>
                </div>

            </section>
        <?php endif; ?>

        <?php if (isset($_GET['saved'])) { ?>
            <div class="upload-status" style="display:block; margin-bottom:18px;">
                <i class="fa-solid fa-circle-check"></i>
                Assessment saved successfully.
            </div>
        <?php } ?>

        <?php
        $showChairAssessment =
            $releasedRubricKey === 'chairperson' ||
            $is_chairperson ||
            (
                $isProposalAdmin &&
                $countdownStage === 'chairperson'
            );
        // Admin may view saved assessment data only after the relevant deadline.
        // For Examiners, that is the deadline before the presentation date.
        $adminAssessmentHidden = (
            $isProposalAdmin
            && $countdownStatus !== 'closed'
            && !(
                $countdownPeriod === null
                && $isAssessmentApproved
            )
            && !(
                $countdownStage === 'examiner'
                && primeExaminerEarlyDeadlinePassed($conn, $examinerSchedule, $selected_student_id)
            )
        );
        ?>
        <?php if ($show_assessment_form): ?>

            <?php
            $chairAssessmentHidden = $is_chairperson
                && !$chairMaySeePresentationMarks
                && $proposalPeriodStatus !== 'closed'
                && !($proposalPeriod === null && $isAssessmentApproved);
            if ($adminAssessmentHidden || $chairAssessmentHidden) {
                $proposalDraft = null;
                $proposalSignatureUrl = '';
                $proposalPdfUrl = '';

                $chairStored = null;
                $chairDetails = [];
                $chairSignatureUrl = '';
                $chairCanSave = false;

                // Retain examiner names/status, but hide scores in this preview.
                foreach ($chairSummary['rows'] as &$previewExaminer) {
                    $previewExaminer['total'] = null;
                }
                unset($previewExaminer);

                $chairSummary['total'] = null;
                $chairSummary['average'] = null;
                $chairSummary['recommendation'] = null;

                $chairRecommendationText = '—';
                $chairRecommendationClass = 'rec-pending';
            }
            ?>

            <?php if ($showChairAssessment): ?>

                <div id="chairPrintReport">

                    <header class="chair-print-heading">
                        <div class="chair-print-header-row">
                            <h1><?= htmlspecialchars(
                                strtoupper($assessmentTitle),
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?></h1>

                            <img src="images/logouthm.png" alt="UTHM" class="chair-print-logo">
                        </div>

                        <div class="chair-print-header-lines"></div>
                    </header>

                    <!-- SECTION A: CANDIDATE DETAILS -->
                    <section class="proposal-card chair-section chair-section-a">
                        <div class="section-title">Section A: Candidate's and Examiners' Details
                            <span class="rubric-translation" lang="ms">SEKSYEN A : MAKLUMAT CALON DAN PENILAI</span>
                        </div>
                        <div class="chair-a-columns">

                            <!-- LEFT COLUMN -->
                            <div class="chair-a-column">
                                <div class="chair-detail-row">
                                    <div class="info-label">Candidate's Name
                                        <span class="rubric-translation" lang="ms">NAMA PELAJAR</span>
                                    </div>
                                    <div class="info-colon" aria-hidden="true">:</div>
                                    <div class="info-value"><?= htmlspecialchars(strtoupper($student_name)) ?></div>
                                </div>

                                <div class="chair-detail-row">
                                    <div class="info-label">Chairperson's Name
                                        <span class="rubric-translation" lang="ms">NAMA PENGERUSI</span>
                                    </div>
                                    <div class="info-colon" aria-hidden="true">:</div>
                                    <div class="info-value">
                                        <?= htmlspecialchars(strtoupper($assignedChairpersonName), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                </div>

                                <?php foreach ($chairSummary['rows'] as $examinerRow): ?>
                                    <div class="chair-detail-row">
                                        <div class="info-label">Examiner <?= (int) $examinerRow['examiner_no'] ?>
                                            <span class="rubric-translation" lang="ms">PEMERIKSA
                                                <?= (int) $examinerRow['examiner_no'] ?></span>
                                        </div>
                                        <div class="info-colon" aria-hidden="true">:</div>
                                        <div class="info-value">
                                            <?= htmlspecialchars(strtoupper($examinerRow['examiner_name']), ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <!-- RIGHT COLUMN -->
                            <div class="chair-a-column">
                                <div class="chair-detail-row">
                                    <div class="info-label">Matric Number
                                        <span class="rubric-translation" lang="ms">NOMBOR MATRIK</span>
                                    </div>
                                    <div class="info-colon" aria-hidden="true">:</div>
                                    <div class="info-value"><?= htmlspecialchars(strtoupper($student_id)) ?></div>
                                </div>

                                <div class="chair-detail-row">
                                    <div class="info-label">Faculty
                                        <span class="rubric-translation" lang="ms">FAKULTI</span>
                                    </div>
                                    <div class="info-colon" aria-hidden="true">:</div>
                                    <div class="info-value"><?= htmlspecialchars(strtoupper($faculty)) ?></div>
                                </div>

                                <div class="chair-detail-row">
                                    <div class="info-label">Academic Programme
                                        <span class="rubric-translation" lang="ms">PROGRAM AKADEMIK</span>
                                    </div>
                                    <div class="info-colon" aria-hidden="true">:</div>
                                    <div class="info-value"><?= htmlspecialchars(strtoupper($programme)) ?></div>
                                </div>

                                <div class="chair-detail-row">
                                    <div class="info-label">Date
                                        <span class="rubric-translation" lang="ms">TARIKH</span>
                                    </div>
                                    <div class="info-colon" aria-hidden="true">:</div>
                                    <div class="info-value"
                                        title="<?= htmlspecialchars($chairpersonDateSource, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= $chairpersonFormDate ?>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </section>



                    <?php if (!$chairStorageReady): ?>

                        <p class="proposal-period-info">
                            Chairperson storage is not configured yet.
                        </p>

                    <?php endif; ?>

                    <div id="chairAssessmentForm" data-can-save="<?= $chairCanSave ? 'yes' : 'no' ?>">

                        <!-- SECTION B -->

                        <section class="proposal-card chair-section">

                            <div class="section-title">
                                Section B: Brief Comments on the Proposal
                                <span class="rubric-translation" lang="ms">SEKSYEN B : KOMEN RINGKAS BERKENAAN CADANGAN
                                    PENYELIDIKAN</span>
                            </div>

                            <textarea id="chairBriefComments" class="comment-box" rows="5" placeholder="Enter brief comments..."
                                <?= $chairCanSave ? '' : 'disabled' ?>><?= htmlspecialchars(
                                          (string) ($chairStored['chair_statement'] ?? '')
                                      ) ?></textarea>

                        </section>

                        <!-- SECTION C -->

                        <section class="proposal-card chair-section">

                            <div class="section-title">
                                Section C: Chairperson's Consent
                                <span class="rubric-translation" lang="ms">SEKSYEN C : PERAKUAN PENGERUSI</span>
                            </div>

                            <div class="chair-consent-layout">

                                <div class="chair-consent-text">

                                    <p class="rubric-consent-paragraph">I hereby grant consent for the comments and
                                        recommendations recorded
                                        in
                                        this report to be disclosed to the candidate.
                                        <span class="rubric-translation" lang="ms">Saya dengan ini memberikan persetujuan agar
                                            komen dan cadangan yang direkodkan dalam laporan ini didedahkan kepada pelajar
                                            berkenaan.</span>
                                    </p>
                                    <input type="checkbox" id="chairConsent" hidden <?= !empty($chairDetails['consent']) ? 'checked' : '' ?>         <?= $chairCanSave ? '' : 'disabled' ?>>

                                </div>

                                <div class="chair-consent-signature">
                                    <div class="signature-combined-box">
                                        <canvas id="chairSignaturePad" width="620" height="150" class="signature-pad"></canvas>

                                        <?php if ($chairCanSave): ?>
                                            <div class="chair-sign-actions">
                                                <button type="button" id="chairClearSignature" class="small-action-btn">
                                                    Clear Signature
                                                </button>

                                                <label for="chairSignatureFile" class="small-action-btn">
                                                    Upload Signature / Stamp
                                                </label>

                                                <input type="file" id="chairSignatureFile" accept="image/png,image/jpeg" hidden>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <p class="chair-stamp-caption">
                                        (CHAIRPERSON'S NAME AND OFFICIAL STAMP)
                                        <span class="rubric-translation" lang="ms">(NAMA PENGERUSI DAN COP RASMI)</span>
                                    </p>
                                </div>

                            </div>

                        </section>


                        <!-- CRITERIA A–M -->

                        <section class="proposal-card chair-section">

                            <?php foreach ($criteria as $item): ?>
                                <div class="rubric-table-card chair-criterion">
                                    <div class="rubric-criteria-title">
                                        CRITERIA <?= htmlspecialchars($item['code'], ENT_QUOTES, 'UTF-8') ?>:
                                        <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                                        <span class="rubric-translation"
                                            lang="ms"><?= htmlspecialchars(($rubricMalayTitles[$item['code']] ?? '') . ($item['code'] === 'D' && stripos($item['title'], 'question') !== false ? ' DAN PERSOALAN PENYELIDIKAN' : ''), ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>

                                    <div class="rubric-cluster-box">
                                        <div>CLUSTERS OF LEARNING OUTCOMES:
                                            <?= htmlspecialchars($item['cluster'], ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                        <div>LEARNING OUTCOMES DOMAIN: <?= htmlspecialchars($item['domain'], ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                        <div>SUSTAINABLE COMPETENCY (SC):
                                            <?= htmlspecialchars($item['competency'], ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                        <?php if (!empty($item['vbe'])): ?>
                                            <div>VALUE BASED EDUCATION (VBE): <?= htmlspecialchars($item['vbe'], ENT_QUOTES, 'UTF-8') ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="remarks-header">Comments / Remarks</div>
                                    <textarea class="rubric-remarks chair-remark" rows="5"
                                        data-chair-code="<?= htmlspecialchars($item['code'], ENT_QUOTES, 'UTF-8') ?>"
                                        placeholder="Enter comments / remarks..." <?= $chairCanSave ? '' : 'disabled' ?>><?= htmlspecialchars((string) ($chairDetails['remarks'][$item['code']] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                                </div>
                            <?php endforeach; ?>

                        </section>


                        <!-- SECTION D -->

                        <section class="proposal-card chair-section">

                            <div class="section-title">
                                Section D: Verdict of the Evaluation
                                <span class="rubric-translation" lang="ms">SEKSYEN D : KEPUTUSAN PENILAIAN</span>
                            </div>

                            <div class="chair-verdict-layout">

                                <div class="chair-verdict-box">

                                    <table class="chair-verdict-table">

                                        <thead>
                                            <tr>
                                                <th>EXAMINER</th>
                                                <th>TOTAL MARKS</th>
                                            </tr>
                                        </thead>

                                        <tbody>

                                            <?php foreach ($chairSummary['rows'] as $examinerRow): ?>

                                                <tr>
                                                    <td>
                                                        EXAMINER <?= (int) $examinerRow['examiner_no'] ?>
                                                    </td>
                                                    <td data-chair-examiner-total="<?= (int) $examinerRow['examiner_no'] ?>">
                                                        <?= $examinerRow['total'] === null
                                                            ? '0'
                                                            : number_format((float) $examinerRow['total'], 2) ?>
                                                    </td>
                                                </tr>

                                            <?php endforeach; ?>

                                            <?php if (empty($chairSummary['rows'])): ?>
                                                <tr>
                                                    <td colspan="2">No Examiners assigned</td>
                                                </tr>
                                            <?php endif; ?>

                                        </tbody>

                                    </table>

                                    <table class="chair-verdict-table chair-verdict-summary">

                                        <tbody>

                                            <tr>
                                                <th>TOTAL</th>
                                                <td data-chair-score="total">
                                                    <?= $chairSummary['total'] === null
                                                        ? '0'
                                                        : number_format((float) $chairSummary['total'], 2) ?>
                                                </td>
                                            </tr>

                                            <tr>
                                                <th>AVERAGE</th>
                                                <td data-chair-score="average">
                                                    <?= $chairSummary['average'] === null
                                                        ? '0'
                                                        : number_format((float) $chairSummary['average'], 2) ?>
                                                </td>
                                            </tr>

                                            <tr>
                                                <th>RECOMMENDATION</th>
                                                <td class="chair-verdict-recommendation <?= $chairRecommendationClass ?>">
                                                    <?= htmlspecialchars($chairRecommendationText, ENT_QUOTES, 'UTF-8') ?>
                                                </td>
                                            </tr>

                                        </tbody>

                                    </table>

                                </div>

                            </div>

                        </section>



                        <!-- SECTION E -->

                        <section class="proposal-card chair-section">

                            <div class="section-title">
                                Section E: Chairperson's Declaration
                                <span class="rubric-translation" lang="ms">SEKSYEN E : PENGESAHAN PENGERUSI</span>
                            </div>

                            <div class="chair-declaration-text">

                                <p>
                                    I hereby affirm that I have accurately recorded the
                                    comments and recommendations raised by the examiners
                                    without prejudice and have not introduced any additional
                                    remarks based on personal views. I further declare
                                    that no conflict of interest exists in relation to
                                    the work conducted.
                                    <span class="rubric-translation" lang="ms">Saya dengan ini mengesahkan bahawa saya telah
                                        merekodkan komen dan cadangan yang dikemukakan oleh para pemeriksa dengan tepat tanpa
                                        sebarang prejudis dan tidak menambah sebarang ulasan berdasarkan pandangan peribadi.
                                        Saya juga mengesahkan bahawa tiada konflik kepentingan berkaitan dengan kajian yang
                                        dijalankan.</span>
                                </p>
                            </div>

                            <div class="chair-declaration-layout">

                                <!-- LEFT: CHAIRPERSON SIGNATURE -->

                                <div class="chair-declaration-left">
                                    <div class="section-f-sign-box">
                                        <div class="chair-declaration-signature-preview">
                                            <?php if ($chairSignatureUrl): ?>
                                                <img id="chairDeclarationSignature" src="<?= htmlspecialchars(
                                                    $chairSignatureUrl,
                                                    ENT_QUOTES,
                                                    'UTF-8'
                                                ) ?>" alt="Saved Chairperson signature">
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <p class="chair-stamp-caption">
                                        (CHAIRPERSON'S NAME AND OFFICIAL STAMP)
                                        <span class="rubric-translation" lang="ms">(NAMA PENGERUSI DAN COP RASMI)</span>
                                    </p>
                                </div>

                                <!-- RIGHT: RESULT SUMMARY -->

                                <div class="chair-declaration-right">

                                    <div class="chair-declaration-result-row">

                                        <div class="chair-declaration-result-label">
                                            <strong>Average Marks</strong>
                                            <span class="rubric-translation" lang="ms">Purata Markah</span>
                                        </div>

                                        <div class="section-f-result-value" data-chair-score="average">

                                            <?= $chairSummary['average'] === null
                                                ? '0'
                                                : number_format((float) $chairSummary['average'], 2) ?>

                                        </div>

                                    </div>

                                    <div class="chair-declaration-result-row">

                                        <div class="chair-declaration-result-label">
                                            <strong>Recommendation</strong>
                                            <span class="rubric-translation" lang="ms">Syor</span>
                                        </div>

                                        <div class="chair-declaration-recommendation <?= $chairRecommendationClass ?>">

                                            <?= htmlspecialchars($chairRecommendationText, ENT_QUOTES, 'UTF-8') ?>

                                        </div>

                                    </div>

                                    <div class="chair-declaration-result-row">
                                        <label class="chair-declaration-result-label" for="chairPhdUpgrade">
                                            <strong>Suitable to be upgraded to PhD</strong>
                                            <span class="rubric-translation" lang="ms">Sesuai untuk dinaik taraf ke
                                                PhD</span></label>

                                        <div class="section-f-phd-box">
                                            <?php
                                            $chairAverage = $chairSummary['average'] ?? null;
                                            $chairPhdResult = null;
                                            if (
                                                is_numeric($chairAverage) &&
                                                ($chairMaySeePresentationMarks || $isAssessmentApproved || ($isProposalAdmin && !$adminAssessmentHidden))
                                            ) {
                                                $chairPhdResult = (float) $chairAverage >= $chairPhdUpgradeThreshold;
                                            } elseif ($isAssessmentApproved && !$adminAssessmentHidden && !$chairAssessmentHidden) {
                                                $savedPhdResult = $chairDetails['phd_upgrade'] ?? null;
                                                if (is_scalar($savedPhdResult) && $savedPhdResult !== '') {
                                                    $chairPhdResult = filter_var(
                                                        $savedPhdResult,
                                                        FILTER_VALIDATE_BOOLEAN,
                                                        FILTER_NULL_ON_FAILURE
                                                    );
                                                }
                                            }
                                            renderAssessmentPhdChoice('chairPhdUpgrade', $chairPhdResult, true);
                                            ?>
                                        </div>
                                    </div>

                                </div>

                            </div>

                        </section>

                        <?php if ($chairCanSave): ?>

                            <div class="chair-action-footer">

                                <div class="chair-save-actions">

                                    <button type="button" id="chairFinalizeBtn" class="small-action-btn">
                                        Submit
                                    </button>

                                </div>

                            </div>

                        <?php endif; ?>

                    </div><!-- End chairAssessmentForm -->

                </div><!-- End chairPrintReport -->
                <?php if (
                    $isProposalAdmin &&
                    ($chairFinalized || $adminAlreadyApproved)
                ): ?>
                    <div class="admin-print-actions">
                        <button type="button" id="adminPrintRubricBtn" class="admin-print-button">
                            <i class="fa-solid fa-print" aria-hidden="true"></i>
                            Print
                        </button>
                    </div>
                <?php endif; ?>

                <?php
                $adminReviewDecision = $GLOBALS['assessmentFrozenRead']['approval']
                    ?? ($adminApprovalState['approval'] ?? []);

                $adminReviewStatus = $adminReviewDecision['admin_status'] ?? '';
                $adminDecisionRecorded = in_array(
                    $adminReviewStatus,
                    ['approved', 'returned'],
                    true
                );
                ?>
                <?php if (
                    $isProposalAdmin &&
                    ($adminDecisionRecorded || $adminCanReview || $adminApprovalNotice !== '' || $adminApprovalError !== '')
                ): ?>
                    <section id="adminApprovalPanel" class="admin-approval-panel">

                        <div class="admin-approval-heading">
                            <h2>Admin Approval</h2>

                            <span class="admin-approval-badge <?= match ($adminReviewStatus) {
                                'approved' => 'is-approved',
                                'returned' => 'is-reevaluation',
                                default => '',
                            } ?>">
                                <?= $adminReviewStatus === 'approved'
                                    ? 'Approved'
                                    : ($adminReviewStatus === 'returned' ? 'Re-evaluation' : 'Pending Review') ?>
                            </span>
                        </div>

                        <?php if ($adminApprovalError !== ''): ?>
                            <p class="admin-approval-message is-error" role="alert">
                                <?= htmlspecialchars(
                                    $adminApprovalError,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </p>
                        <?php endif; ?>

                        <?php if ($adminApprovalNotice !== ''): ?>
                            <p class="admin-approval-message" role="status">
                                <?= htmlspecialchars(
                                    $adminApprovalNotice,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </p>
                        <?php endif; ?>

                        <dl class="admin-approval-details">
                            <dt>Student</dt>
                            <dd>
                                <?= htmlspecialchars($student_name, ENT_QUOTES, 'UTF-8') ?>
                            </dd>

                            <dt>Average Marks</dt>
                            <dd>
                                <?= $chairSummary['average'] === null
                                    ? '—'
                                    : number_format((float) $chairSummary['average'], 2)
                                    . ' / 100' ?>
                            </dd>

                            <dt>Recommendation</dt>
                            <dd>
                                <?= htmlspecialchars(
                                    (string) ($chairDetails['recommendation'] ?? '—'),
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </dd>

                            <?php if ($adminDecisionRecorded): ?>
                                <dt>Reviewed By</dt>
                                <dd>
                                    <?php
                                    $approvedById = (string) (
                                        $adminReviewDecision['admin_user_id']
                                        ?? ''
                                    );

                                    $approvedByLabel = $approvedById === (string) $session_id
                                        ? $session_name . ' (' . $approvedById . ')'
                                        : $approvedById;

                                    echo htmlspecialchars(
                                        $approvedByLabel ?: '—',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    );
                                    ?>
                                </dd>

                                <dt>Reviewed At</dt>
                                <dd>
                                    <?php
                                    $approvedAtValue =
                                        $adminReviewDecision['admin_decided_at']
                                        ?? null;

                                    echo $approvedAtValue
                                        ? htmlspecialchars(
                                            date(
                                                'd M Y, h:i A',
                                                strtotime($approvedAtValue)
                                            ),
                                            ENT_QUOTES,
                                            'UTF-8'
                                        )
                                        : '—';
                                    ?>
                                </dd>
                            <?php endif; ?>
                        </dl>

                        <?php if ($adminCanReview): ?>
                            <?php
                            $approvalAction = 'assessment.php?' . http_build_query([
                                'type' => $assessmentType,
                                'schedule_stage' => 'chairperson',
                                'filter_by' => 'student',
                                'chairperson_id' => $student_data['chairperson_id'] ?? '',
                                'student_id' => $selected_student_id
                            ]) . '#adminApprovalPanel';
                            ?>

                            <form method="POST" class="admin-review-actions" action="<?= htmlspecialchars(
                                $approvalAction,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>">

                                <input type="hidden" name="student_id" value="<?= htmlspecialchars(
                                    $selected_student_id,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>">

                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(
                                    $_SESSION['proposal_csrf'],
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>">

                                <?php if ($adminCanApprove): ?>
                                    <button type="submit" name="action" value="approve_proposal_result" class="admin-approve-button"
                                        onclick="return confirm('Approve and publish this result?');">
                                        <i class="fa-solid fa-check" aria-hidden="true"></i>
                                        Approve &amp; Publish Result
                                    </button>
                                <?php endif; ?>
                                <button type="submit" name="action" value="reevaluate_proposal_result" class="admin-approve-button"
                                    onclick="return confirm('Return this result for re-evaluation?');">
                                    Re-evaluate
                                </button>
                            </form>

                        <?php elseif (!$adminDecisionRecorded): ?>
                            <p class="admin-approval-message">
                                Review actions become available when the assessment deadlines have ended.
                            </p>
                        <?php endif; ?>

                    </section>

                <?php endif; ?>

            <?php else: ?>

                <section class="proposal-card">

                    <div class="section-title">
                        Section A: Oral Examination Candidate's and Examiner's Details
                        <span class="rubric-translation" lang="ms">SEKSYEN A : MAKLUMAT CALON DAN PENILAI</span>
                    </div>

                    <div class="section-a-main-layout">

                        <!-- LEFT SIDE: Candidate + Examiner + Signature -->
                        <div class="section-a-left-column">

                            <div class="info-grid-one">

                                <div class="info-label">Candidate's Name
                                    <span class="rubric-translation" lang="ms">NAMA PELAJAR</span>
                                </div>
                                <div class="info-colon">:</div>
                                <div class="info-value"><?php echo htmlspecialchars(strtoupper($student_name)); ?></div>

                                <div class="info-label">Academic Programme
                                    <span class="rubric-translation" lang="ms">PROGRAM AKADEMIK</span>
                                </div>
                                <div class="info-colon">:</div>
                                <div class="info-value"><?php echo htmlspecialchars(strtoupper($programme)); ?></div>

                                <div class="info-label">Examiner's Name
                                    <span class="rubric-translation" lang="ms">NAMA PEMERIKSA</span>
                                </div>
                                <div class="info-colon">:</div>
                                <div class="info-value"><?php echo htmlspecialchars(strtoupper($viewer_examiner_name)); ?>
                                </div>

                            </div>

                            <div class="chair-consent-signature">
                                <div class="signature-combined-box">
                                    <canvas id="signaturePad" class="signature-pad" <?= $isReleasedRubricViewer ? ' data-drawing-locked="true"' : '' ?>></canvas>

                                    <div class="signature-action-row">
                                        <button type="button" class="small-action-btn" onclick="clearSignature()">
                                            Clear Signature
                                        </button>

                                        <button type="button" class="small-action-btn"
                                            onclick="document.getElementById('sectionAStampInput').click()">
                                            Upload Signature / Stamp
                                        </button>

                                        <input type="file" id="sectionAStampInput" name="section_a_signature"
                                            accept=".png,.jpg,.jpeg" hidden
                                            onchange="selectProposalFile(this, 'signature', 'signaturePad')">
                                    </div>

                                    <div id="stampStatus" class="stamp-status"></div>
                                </div>

                                <p class="chair-stamp-caption">(EXAMINER'S SIGNATURE AND OFFICIAL STAMP)</p>
                            </div>
                        </div>

                        <!-- RIGHT SIDE: Matric + Faculty + Date + Result -->
                        <div class="section-a-right-column">

                            <div class="info-grid-one">

                                <div class="info-label">Matric Number
                                    <span class="rubric-translation" lang="ms">NOMBOR MATRIK</span>
                                </div>
                                <div class="info-colon">:</div>
                                <div class="info-value"><?php echo htmlspecialchars(strtoupper($student_id)); ?></div>

                                <div class="info-label">Faculty
                                    <span class="rubric-translation" lang="ms">FAKULTI</span>
                                </div>
                                <div class="info-colon">:</div>
                                <div class="info-value"><?php echo htmlspecialchars(strtoupper($faculty)); ?></div>

                                <div class="info-label">Date
                                    <span class="rubric-translation" lang="ms">TARIKH</span>
                                </div>
                                <div class="info-colon">:</div>
                                <div class="info-value"
                                    title="<?= htmlspecialchars($examinerDateSource, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= $examinerFormDate ?>
                                </div>

                            </div>

                            <div class="section-a-result-side">

                                <div class="result-summary-title">Results</div>

                                <?php foreach ($resultGroups as $groupCode => $groupLabel): ?>
                                    <div class="result-side-row">
                                        <span><?= htmlspecialchars(
                                            $groupLabel,
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?></span>

                                        <strong id="headerTotal<?= htmlspecialchars(
                                            $groupCode,
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>" data-assessment-group="<?= htmlspecialchars(
                                             $groupCode,
                                             ENT_QUOTES,
                                             'UTF-8'
                                         ) ?>">0</strong>
                                    </div>
                                <?php endforeach; ?>

                                <div class="result-side-row">
                                    <span>Total Marks</span>
                                    <strong id="headerGrandTotal">0</strong>
                                </div>

                                <div class="result-side-row">
                                    <span>Recommendation</span>
                                    <strong id="headerRecommendationBox" class="result-fail">FAIL</strong>
                                </div>

                            </div>

                        </div>

                    </div>

                </section>



                <section class="proposal-card">
                    <div class="section-title">Section B: Brief Comments
                        <span class="rubric-translation" lang="ms">SEKSYEN B : KOMEN RINGKAS BERKENAAN CADANGAN
                            PENYELIDIKAN</span>
                    </div>

                    <textarea id="briefComment" class="comment-box"
                        placeholder="Enter brief comments about the assessment..."></textarea>
                </section>

                <section class="proposal-card">
                    <div class="section-title">Section C: Examiner's Consent
                        <span class="rubric-translation" lang="ms">SEKSYEN C : PERAKUAN PEMERIKSA</span>
                    </div>
                    <div class="chair-consent-layout">
                        <div class="chair-consent-text">
                            <p class="rubric-consent-paragraph">I hereby grant my consent for my comments and suggestions in
                                this report
                                to
                                be disclosed to the student.
                                <span class="rubric-translation" lang="ms">Saya dengan ini memberikan pengesahan agar komen dan
                                    cadangan yang saya usulkan di dalam laporan ini untuk didedahkan kepada pelajar.</span>
                            </p>
                            <input type="checkbox" id="consentDisclose" hidden>
                        </div>
                        <div class="chair-consent-signature">
                            <div class="signature-combined-box">
                                <canvas id="examinerConsentSignaturePad" class="signature-pad" role="img"
                                    aria-label="Signature preview from Section A"></canvas>
                            </div>
                            <p class="chair-stamp-caption">(EXAMINER'S NAME AND OFFICIAL STAMP)
                                <span class="rubric-translation" lang="ms">(NAMA PEMERIKSA DAN COP RASMI)</span>
                            </p>
                        </div>
                    </div>
                </section>

                <section class="proposal-card" id="proposalExaminerRubric">
                    <div class="section-title">Section D: Basis for Recommendation
                        <span class="rubric-translation" lang="ms">SEKSYEN D : ASAS CADANGAN</span>
                    </div>

                    <div class="basis-recommendation-text">
                        <p>
                            The following constitute the rationale upon which recommendations are based:
                            <span class="rubric-translation" lang="ms">Asas bagi cadangan yang diberikan ini adalah seperti
                                berikut:</span>
                        </p>

                        <br>

                        <p>
                            Please indicate your recommendation by ticking <strong>ONE (1)</strong> appropriate box that
                            best
                            reflects the level of alignment with the evaluation criteria.
                            <span class="rubric-translation" lang="ms">Sila nyatakan syor anda dengan menanda (✓) pada SATU (1)
                                kotak yang sesuai yang paling tepat menunjukkan tahap kesesuaian dengan kriteria
                                penilaian.</span>
                        </p>

                    </div>

                    <?php foreach ($criteria as $item) {
                        $canEditCriterion = $user_role === 'examiner'
                            && !$isAssessmentApproved
                            && $proposalPeriodStatus === 'open'
                            && proposalCriterionIsEditable((string) $item['code'], $isExaminerPresentationDay);
                        ?>

                        <div class="rubric-table-card criteria-card" data-code="<?php echo $item['code']; ?>"
                            data-weight="<?php echo $item['weight']; ?>" data-group="<?php echo $item['group']; ?>">

                            <div class="rubric-criteria-title">
                                <div>
                                    CRITERIA <?php echo $item['code']; ?> :
                                    <?php echo htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8'); ?>
                                    <span class="rubric-translation"
                                        lang="ms"><?= htmlspecialchars(($rubricMalayTitles[$item['code']] ?? '') . ($item['code'] === 'D' && stripos($item['title'], 'question') !== false ? ' DAN PERSOALAN PENYELIDIKAN' : ''), ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            </div>

                            <div class="rubric-cluster-box">
                                <div>
                                    CLUSTERS OF LEARNING OUTCOMES:
                                    <?php echo htmlspecialchars($item['cluster']); ?>
                                </div>

                                <div>
                                    LEARNING OUTCOMES DOMAIN:
                                    <?php echo htmlspecialchars($item['domain']); ?>
                                </div>

                                <div>
                                    SUSTAINABLE COMPETENCY (SC):
                                    <?php echo htmlspecialchars($item['competency']); ?>
                                </div>

                                <?php if (!empty($item['vbe'])) { ?>
                                    <div>
                                        VALUE BASED EDUCATION (VBE):
                                        <?php echo htmlspecialchars($item['vbe']); ?>
                                    </div>
                                <?php } ?>
                            </div>

                            <div class="proposal-rubric-scroll" role="region" aria-label="Assessment rubric" tabindex="0">
                                <table class="rubric-table" style="width: 100%; table-layout: fixed;">

                                    <colgroup>
                                        <col style="width: 49%;">
                                        <col style="width: 21%;">
                                        <col style="width: 15%;">
                                        <col style="width: 15%;">
                                    </colgroup>
                                    <thead>
                                        <tr>
                                            <th class="basis-col">BASIS OF RECOMMENDATION</th>
                                            <th class="rating-col">PERFORMANCE LEVEL</th>
                                            <th class="weight-col">WEIGHTAGE</th>
                                            <th class="mark-col">TOTAL MARKS</th>
                                        </tr>
                                    </thead>

                                    <tbody>
                                        <?php
                                        $rowIndex = 0;
                                        foreach ($ratings as $rating_name => $rating_score) {
                                            $rowIndex++;
                                            ?>
                                            <tr>
                                                <td class="basis-text">
                                                    <?php echo htmlspecialchars($item['descriptions'][$rating_name], ENT_QUOTES, 'UTF-8'); ?>
                                                </td>

                                                <td class="rating-cell">
                                                    <label class="rubric-radio-label">
                                                        <input type="radio" name="criteria_<?php echo $item['code']; ?>"
                                                            value="<?php echo $rating_score; ?>" onchange="calculateMarks()"
                                                            <?= $canEditCriterion ? '' : 'disabled' ?>>

                                                        <span><?php echo strtoupper($rating_name); ?></span>
                                                    </label>
                                                </td>

                                                <?php if ($rowIndex == 1) { ?>
                                                    <td class="weight-cell" rowspan="5">
                                                        <?php echo $item['weight']; ?>
                                                    </td>

                                                    <td class="mark-cell" rowspan="5">
                                                        <span id="mark_<?php echo $item['code']; ?>">0</span>
                                                    </td>
                                                <?php } ?>
                                            </tr>
                                        <?php } ?>

                                        <tr>
                                            <td colspan="4" class="remarks-header">
                                                Additional Comments / Remarks
                                            </td>
                                        </tr>

                                        <tr>
                                            <td colspan="4">
                                                <textarea class="rubric-remarks" data-code="<?php echo $item['code']; ?>"
                                                    placeholder="Enter additional comments or remarks." <?= $canEditCriterion ? '' : 'disabled' ?>></textarea>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                        </div>

                    <?php } ?>
                </section>

                <section class="proposal-card section-f-form">

                    <div class="section-f-header">
                        <div>SECTION F: EXAMINER'S DECLARATION
                            <span class="rubric-translation" lang="ms">SEKSYEN F : PENGESAHAN PEMERIKSA</span>
                        </div>
                    </div>

                    <div class="section-f-content">

                        <div class="section-f-declaration">
                            <p>
                                I hereby affirm that I have meticulously assessed the thesis without prejudice and declare
                                that
                                there is no conflict of interest concerning the work conducted.
                                <span class="rubric-translation" lang="ms">Saya dengan ini mengesahkan bahawa saya telah menilai
                                    tesis ini dengan teliti tanpa sebarang prejudis dan mengesahkan bahawa saya tidak ada
                                    konflik berkepentingan berkaitan dengan kajian yang dijalankan.</span>
                            </p>
                        </div>

                        <div class="section-f-layout">

                            <div class="section-f-left">
                                <div class="section-f-sign-box">
                                    <canvas id="sectionFSignaturePad" class="section-f-signature-pad" role="img"
                                        aria-label="Examiner signature preview from Section A"></canvas>

                                    <div id="sectionFSignatureStatus" class="section-f-status"></div>
                                </div>

                                <p class="chair-stamp-caption">
                                    (EXAMINER'S NAME AND OFFICIAL STAMP)
                                    <span class="rubric-translation" lang="ms">(NAMA PEMERIKSA DAN COP RASMI)</span>
                                </p>
                            </div>

                            <!-- RIGHT: Result -->
                            <div class="section-f-right">

                                <div class="section-f-result-row">
                                    <div class="section-f-result-label">
                                        <strong>Total Marks (Section G)</strong>
                                        <span class="rubric-translation" lang="ms">Jumlah Markah (Seksyen G)</span>
                                    </div>
                                    <div class="section-f-result-value" id="finalGrandTotal">0</div>
                                </div>

                                <div class="section-f-result-row">
                                    <div class="section-f-result-label">
                                        <strong>Recommendation</strong>
                                        <span class="rubric-translation" lang="ms">Syor</span>
                                    </div>
                                    <div class="section-f-recommendation rec-fail" id="finalRecommendationBox">
                                        FAIL
                                    </div>
                                </div>

                                <?php if ($showPhdUpgrade): ?>
                                    <div class="section-f-result-row">
                                        <div class="section-f-result-label">
                                            <strong>Suitable to be upgraded to PhD</strong>
                                            <span class="rubric-translation" lang="ms">Sesuai untuk dinaik taraf ke PhD</span>
                                        </div>

                                        <div class="section-f-phd-box">
                                            <?php renderAssessmentPhdChoice(
                                                'phdUpgradeCheckbox'
                                            ); ?>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <input type="checkbox" id="phdUpgradeCheckbox" hidden disabled>
                                <?php endif; ?>

                                <div class="section-f-upload-area proposal-pdf-area">

                                    <?php if ($user_role === 'examiner') { ?>

                                        <button type="button" class="proposal-btn proposal-pdf-upload-btn"
                                            onclick="document.getElementById('markedPdfInput').click()">

                                            <i class="fa-solid fa-cloud-arrow-up"></i>
                                            Upload PDF
                                        </button>

                                        <input type="file" id="markedPdfInput" name="marked_pdf_file" accept=".pdf,application/pdf"
                                            hidden onchange="selectProposalFile(this, 'pdf')">

                                        <p class="proposal-pdf-note">
                                            Only one PDF file is allowed.
                                        </p>

                                    <?php } ?>

                                    <div id="proposalPdfFileRow" class="assessment-file-actions"
                                        style="<?php echo $proposalPdfUrl ? 'display:flex;' : 'display:none;'; ?>">

                                        <a id="proposalPdfViewLink" class="view-file-link"
                                            href="<?= htmlspecialchars($proposalPdfUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank"
                                            rel="noopener noreferrer">
                                            <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                            View PDF
                                        </a>

                                        <?php if ($user_role === 'examiner') { ?>

                                            <button type="button" id="deleteProposalPdfBtn" class="proposal-pdf-delete-btn"
                                                onclick="deleteProposalPdf()" title="Delete uploaded PDF"
                                                aria-label="Delete uploaded PDF">

                                                <i class="fa-solid fa-trash-can"></i>
                                            </button>

                                        <?php } ?>

                                    </div>

                                    <div id="markedThesisStatus" class="marked-thesis-status"></div>
                                    <input type="hidden" id="markedFileUploaded" value="No">

                                </div>

                            </div>

                        </div>

                    </div>

                </section>
                <form method="POST" id="saveAssessmentForm" class="save-area"
                    data-save-key="<?php echo htmlspecialchars($assessment_save_key); ?>"
                    data-view-only="<?php echo ($is_view_only || $isAssessmentApproved || $proposalPeriodStatus !== 'open') ? 'yes' : 'no'; ?>">

                    <?php if ($user_role === 'examiner' && !$isAssessmentApproved && $proposalPeriodStatus === 'open'): ?>
                        <button type="button" id="finalizeProposalBtn" class="proposal-btn prime-action-button">Submit</button>
                    <?php endif; ?>

                    <div id="saveAssessmentStatus" class="save-assessment-status"></div>

                    <input type="hidden" id="proposalStudentId" value="<?php echo htmlspecialchars($selected_student_id); ?>">

                    <input type="hidden" id="proposalCsrfToken"
                        value="<?php echo htmlspecialchars($_SESSION['proposal_csrf']); ?>">

                </form>

            <?php endif; // End Chairperson / Examiner form ?>
        <?php endif; // End assessment form visibility ?>

    </main>

    <div id="primeToast" class="prime-toast" role="status" aria-live="polite"></div>

    <script>
        window.primeProposalDraft = <?= json_encode(
            (!$show_assessment_form || $showChairAssessment) ? null : $proposalDraft,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?>;
    </script>

    <script>
        window.primeProposalFiles = <?= json_encode([
            'signatureUrl' => (!$show_assessment_form || $showChairAssessment)
                ? ''
                : $proposalSignatureUrl,
            'pdfUrl' => (!$show_assessment_form || $showChairAssessment)
                ? ''
                : $proposalPdfUrl
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <!-- Shared searchable dropdown -->
    <script
        src="assets/searchable_dropdown.js?v=<?php echo filemtime(__DIR__ . '/assets/searchable_dropdown.js'); ?>"></script>

    <!-- Proposal Defense functions -->
    <script>
        window.primeAssessment = <?= json_encode([
            'type' => $assessmentType,
            'scheduleAssessmentType' => $currentAssessment['assignment_type'],
            'awaitingFinalization' => $adminAssessmentHidden,
            'examinerPresentationDay' => $isExaminerPresentationDay,
            'recommendations' =>
                $currentAssessment['recommendations'] ?? [],

            'phdUpgradeThreshold' =>
                $currentAssessment['phd_upgrade_threshold'] ?? null,
            'endpoints' => [
                'savePeriod' => 'manage_assessment_period.php',
                'saveDraft' => 'save_assessment_draft.php?' .
                    http_build_query(['type' => $assessmentType]),

                'finalize' => 'finalize_assessment.php?' .
                    http_build_query(['type' => $assessmentType]),

                'attachment' => 'assessment_attachment.php?' .
                    http_build_query(['assessment' => $assessmentType]),

                'chairSave' => 'chair_assessment_api.php?' .
                    http_build_query([
                        'type' => $assessmentType,
                        'action' => 'save'
                    ]),

                'chairUpload' => 'chair_assessment_api.php?' .
                    http_build_query([
                        'type' => $assessmentType,
                        'action' => 'signature_upload'
                    ]),

                'chairClear' => 'chair_assessment_api.php?' .
                    http_build_query([
                        'type' => $assessmentType,
                        'action' => 'clear_signature'
                    ])
            ]
        ], JSON_HEX_TAG | JSON_HEX_AMP |
            JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <script src="assets/assessment.js?v=<?= filemtime(__DIR__ . '/assets/assessment.js') ?>"></script>
    <script>
        // Reuse the existing Section A -> F sync for Section C's read-only preview.
        if (typeof window.syncSignatureToSectionF === 'function') {
            const originalSyncSignature = window.syncSignatureToSectionF;
            window.syncSignatureToSectionF = function () {
                originalSyncSignature();
                const from = document.getElementById('sectionFSignaturePad');
                const to = document.getElementById('examinerConsentSignaturePad');
                if (!from || !to) return;
                const ctx = to.getContext('2d');
                ctx.clearRect(0, 0, to.width, to.height);
                ctx.drawImage(from, 0, 0, to.width, to.height);
            };
            window.addEventListener('load', window.syncSignatureToSectionF);
        }
    </script>




    <script>
        window.addEventListener('load', function () {
            const role = <?= json_encode($user_role) ?>;

            const periodStatus = <?= json_encode($proposalPeriodStatus) ?>;

            const isFinalized =
                <?= $isAssessmentApproved ? 'true' : 'false' ?>;

            if (role !== 'examiner') {
                return;
            }

            if (periodStatus === 'open' && !isFinalized) {
                return;
            }

            // Reuse the existing read-only presentation.
            const form = document.getElementById('saveAssessmentForm');

            if (form) {
                form.dataset.viewOnly = 'yes';

                // Hide the old bottom status to avoid duplicate messages.
                form.querySelectorAll('.proposal-period-info').forEach(
                    function (element) {
                        element.style.display = 'none';
                    }
                );
            }

            if (typeof applyFinalViewOnlyMode === 'function') {
                applyFinalViewOnlyMode();
            }
            if (isFinalized || periodStatus !== 'closed') return;

            // One clear status above the assessment.
            const workspace = document.querySelector('.proposal-workspace');
            if (!workspace) return;

            let status = document.getElementById('proposalReadOnlyStatus');

            if (!status) {
                status = document.createElement('p');
                status.id = 'proposalReadOnlyStatus';
                status.className = 'proposal-period-info';
            }

            if (isFinalized) {
                status.textContent =
                    'Approved — This assessment is read-only.';
            } else if (periodStatus === 'closed') {
                status.textContent =
                    'Assessment period closed — This assessment is read-only.';
            } else {
                status.textContent =
                    'Assessment is not open — This assessment is read-only.';
            }

            const countdownSection =
                document.getElementById('proposalPeriodSection');

            if (countdownSection) {
                countdownSection.insertAdjacentElement('afterend', status);
            } else {
                workspace.prepend(status);
            }
        });
    </script>

    <?php if ($show_assessment_form && $showChairAssessment && !$adminAssessmentHidden): ?>

        <script>
            (() => {
                const panel = document.getElementById(
                    'chairAssessmentForm'
                );

                if (!panel) return;

                // Do not apply Examiner's old view-only DOM lock
                // to the separate Chairperson form.
                const originalViewLock =
                    window.applyFinalViewOnlyMode;

                if (typeof originalViewLock === 'function') {
                    window.applyFinalViewOnlyMode = function () {
                        if (
                            document.getElementById(
                                'chairAssessmentForm'
                            )
                        ) {
                            return;
                        }

                        return originalViewLock();
                    };
                }

                if (panel.dataset.canSave === 'yes') {
                    const marksUrl = new URL(window.location.href);
                    marksUrl.searchParams.set('chair_live_marks', '1');
                    marksUrl.searchParams.set('student_id', <?= json_encode($selected_student_id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
                    const formatMarks = value => value === null ? '—' : Number(value).toFixed(2);

                    async function refreshExaminerMarks() {
                        let keepPolling = true;
                        try {
                            const response = await fetch(marksUrl, { cache: 'no-store', credentials: 'same-origin' });
                            if (response.status === 403) {
                                keepPolling = false;
                                return;
                            }
                            if (!response.ok) return;
                            const data = await response.json();
                            if (!data.success) return;

                            data.rows.forEach(row => {
                                const cell = panel.querySelector(`[data-chair-examiner-total="${row.no}"]`);
                                if (cell) cell.textContent = formatMarks(row.total);
                            });
                            panel.querySelectorAll('[data-chair-score]').forEach(cell => {
                                cell.textContent = formatMarks(data[cell.dataset.chairScore]);
                            });
                            panel.querySelectorAll('.chair-verdict-recommendation, .chair-declaration-recommendation')
                                .forEach(cell => {
                                    const text = data.recommendation || '—';
                                    cell.textContent = text;
                                    cell.classList.remove('rec-pass', 'rec-correction', 'rec-fail', 'rec-pending');
                                    const recommendation = String(text).trim();

                                    cell.classList.add(
                                        /^PASS\b/i.test(recommendation) ? 'rec-pass'
                                            : /^FAIL\b/i.test(recommendation) ? 'rec-fail'
                                                : /CORRECTION|AMEND|RE[\s-]*EVALUATION/i.test(recommendation) ? 'rec-correction'
                                                    : 'rec-pending'
                                    );
                                });
                            const phd = panel.querySelector('#chairPhdUpgrade_display');

                            if (phd) {
                                phd.textContent = data.phd;

                                phd.classList.remove('phd-yes', 'phd-no', 'phd-pending');

                                const value = String(data.phd ?? '').trim().toLowerCase();

                                phd.classList.add(
                                    value === 'yes' ? 'phd-yes'
                                        : value === 'no' ? 'phd-no'
                                            : 'phd-pending'
                                );
                            }
                        } catch (error) {
                            console.debug('Chairperson marks refresh failed:', error);
                        } finally {
                            if (keepPolling) window.setTimeout(refreshExaminerMarks, 5000);
                        }
                    }
                    refreshExaminerMarks();
                }

                const canSave = panel.dataset.canSave === 'yes';

                const studentId = <?= json_encode(
                    $selected_student_id,
                    JSON_HEX_TAG | JSON_HEX_AMP |
                    JSON_HEX_APOS | JSON_HEX_QUOT
                ) ?>;

                const csrf = <?= json_encode(
                    $_SESSION['proposal_csrf'],
                    JSON_HEX_TAG | JSON_HEX_AMP |
                    JSON_HEX_APOS | JSON_HEX_QUOT
                ) ?>;

                const savedSignature = <?= json_encode(
                    $chairSignatureUrl,
                    JSON_HEX_TAG | JSON_HEX_AMP |
                    JSON_HEX_APOS | JSON_HEX_QUOT
                ) ?>;

                const canvas = document.getElementById(
                    'chairSignaturePad'
                );

                const ctx = canvas.getContext('2d');

                ctx.lineWidth = 2.5;
                ctx.strokeStyle = '#172331';
                ctx.lineCap = 'round';
                ctx.lineJoin = 'round';

                let drawn = false;
                let pointerDown = false;
                let pendingTimer = null;
                let saveQueue = Promise.resolve();
                let signatureRevision = 0;
                // Signature remains editable while the assessment allows saving.
                let signatureLocked = false;
                canvas.style.cursor = 'crosshair';

                const saveStatus = document.getElementById(
                    'chairSaveStatus'
                );

                const signatureStatus = document.getElementById(
                    'chairSignatureNote'
                );

                function showStatus(message) {
                    if (saveStatus) {
                        saveStatus.textContent = message;
                    }
                }

                function showSignatureStatus(message) {
                    if (signatureStatus) {
                        signatureStatus.textContent = message;
                    }
                }

                // Both sections show the SAME saved signature, not two uploads.
                function syncChairSignaturePreview(source) {
                    const preview = document.querySelector('.chair-declaration-signature-preview');
                    if (!preview) return;
                    preview.replaceChildren();
                    if (!source) {
                        return;
                    }
                    const img = document.createElement('img');
                    img.id = 'chairDeclarationSignature';
                    img.alt = 'Saved Chairperson signature';
                    img.src = source;
                    preview.appendChild(img);
                }

                // Use the same natural image proportions in Sections C and E.
                function paintSignatureImage(image) {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    const scale = Math.min(canvas.width / image.width, canvas.height / image.height);
                    const width = image.width * scale;
                    const height = image.height * scale;
                    ctx.drawImage(image, (canvas.width - width) / 2, (canvas.height - height) / 2, width, height);
                }

                // Load saved Chairperson signature.
                if (savedSignature) {
                    const img = new Image();

                    img.onload = () => {
                        paintSignatureImage(img);
                    };

                    img.onerror = () => {
                        showSignatureStatus(
                            'Saved signature could not be displayed.'
                        );
                    };

                    img.src = savedSignature;
                }

                if (!canSave) {
                    canvas.style.pointerEvents = 'none';
                    return;
                }

                // ==============================
                // SIGNATURE DRAWING
                // ==============================

                function getPosition(event) {
                    const rect = canvas.getBoundingClientRect();

                    return {
                        x: (
                            (event.clientX - rect.left)
                            * canvas.width
                            / rect.width
                        ),

                        y: (
                            (event.clientY - rect.top)
                            * canvas.height
                            / rect.height
                        )
                    };
                }

                canvas.style.touchAction = 'none';

                canvas.addEventListener('pointerdown', event => {
                    if (!event.isPrimary || event.button !== 0) return;

                    event.preventDefault();
                    clearTimeout(pendingTimer);

                    pointerDown = true;
                    drawn = true;
                    signatureRevision++;

                    canvas.setPointerCapture(event.pointerId);

                    const point = getPosition(event);

                    // A single click or tap draws a dot.
                    ctx.beginPath();
                    ctx.fillStyle = ctx.strokeStyle;
                    ctx.arc(
                        point.x,
                        point.y,
                        ctx.lineWidth / 2,
                        0,
                        Math.PI * 2
                    );
                    ctx.fill();

                    // Start a separate stroke without erasing previous strokes.
                    ctx.beginPath();
                    ctx.moveTo(point.x, point.y);
                });
                canvas.addEventListener('pointermove', event => {
                    if (!pointerDown) return;

                    const point = getPosition(event);

                    ctx.lineTo(point.x, point.y);
                    ctx.stroke();
                });

                // Same Auto-Save trigger as Examiner: after drawing ends.
                ['pointerup', 'pointercancel'].forEach(eventName => {
                    canvas.addEventListener(eventName, () => {
                        if (!pointerDown) return;
                        pointerDown = false;
                        clearTimeout(pendingTimer);
                        showStatus('Unsaved changes...');
                        pendingTimer = setTimeout(() => {
                            saveChairAssessment(false);
                        }, 1800);
                    });
                });

                document.getElementById(
                    'chairClearSignature'
                )?.addEventListener('click', () => {
                    clearTimeout(pendingTimer);
                    // Keep clearing in the same queue as saving.
                    saveQueue = saveQueue.catch(() => { }).then(async () => {
                        const response = await fetch(
                            getAssessmentEndpoint('chairClear'),
                            {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({
                                    student_id: studentId,
                                    csrf_token: csrf
                                })
                            }
                        );
                        const result = await response.json();
                        if (!response.ok || !result.success) {
                            throw new Error(result.message || 'Clear failed.');
                        }
                        ctx.clearRect(0, 0, canvas.width, canvas.height);
                        signatureRevision++;
                        drawn = false;
                        signatureLocked = false;
                        canvas.style.cursor = 'crosshair';
                        syncChairSignaturePreview('');
                        showSignatureStatus('No signature saved yet.');
                        showPrimeToast('Signature cleared successfully.', 'success');
                    });
                    saveQueue.catch(error => {
                        showSignatureStatus(error.message);
                        showPrimeToast(error.message, 'warning');
                    });
                });

                // ==============================
                // SIGNATURE UPLOAD
                // ==============================

                async function uploadSignature(blob, filename) {
                    const formData = new FormData();

                    formData.append('action', 'signature_upload');
                    formData.append('student_id', studentId);
                    formData.append('csrf_token', csrf);
                    formData.append('signature', blob, filename);

                    showSignatureStatus('Saving signature...');

                    const response = await fetch(
                        getAssessmentEndpoint('chairUpload'),
                        {
                            method: 'POST',
                            credentials: 'same-origin',
                            body: formData
                        }
                    );

                    const result = await response.json();

                    if (!response.ok || !result.success) {
                        throw new Error(
                            result.message || 'Signature upload failed.'
                        );
                    }

                    showSignatureStatus('Signature saved.');
                    signatureLocked = false;
                    canvas.style.cursor = 'crosshair';
                    const imageUrl = URL.createObjectURL(blob);
                    syncChairSignaturePreview(imageUrl);
                    showPrimeToast('Saved successfully.', 'success');
                    return true;
                }

                // Upload PNG / JPG signature file.
                document.getElementById(
                    'chairSignatureFile'
                )?.addEventListener('change', async event => {
                    const file = event.target.files?.[0];

                    if (!file) return;

                    try {
                        await uploadSignature(file, file.name);
                        const img = new Image();
                        const localUrl = URL.createObjectURL(file);

                        img.onload = () => {
                            ctx.clearRect(
                                0,
                                0,
                                canvas.width,
                                canvas.height
                            );

                            paintSignatureImage(img);

                            URL.revokeObjectURL(localUrl);
                            drawn = false;
                        };

                        img.src = localUrl;

                    } catch (error) {
                        showSignatureStatus(error.message);
                        showPrimeToast('Signature failed: ' + error.message, 'warning');
                    }

                    event.target.value = '';
                });

                // ==============================
                // CHAIRPERSON DRAFT DATA
                // ==============================

                function collectData(finalize = false) {
                    const remarks = {};

                    document.querySelectorAll(
                        '[data-chair-code]'
                    ).forEach(field => {
                        remarks[field.dataset.chairCode] =
                            field.value;
                    });

                    return {
                        student_id: studentId,
                        csrf_token: csrf,

                        brief_comments: document.getElementById(
                            'chairBriefComments'
                        ).value,

                        remarks: remarks,

                        consent: finalize || document.getElementById('chairConsent').checked,

                        declaration: finalize,

                        phd_upgrade: document.getElementById(
                            'chairPhdUpgrade'
                        ).checked,

                        finalize: finalize
                    };
                }

                // ==============================
                // AUTO-SAVE / SAVE DRAFT
                // ==============================

                // Shared by automatic Draft and Finalize: one drawing upload path.
                async function saveChairDrawing() {
                    if (!drawn) return;
                    const revision = signatureRevision;
                    const blob = await new Promise(resolve =>
                        canvas.toBlob(resolve, 'image/png')
                    );
                    if (!blob) throw new Error('Cannot prepare signature.');
                    await uploadSignature(blob, 'chair-signature.png');
                    if (revision === signatureRevision) drawn = false;
                }

                function saveChairAssessment(finalize = false) {
                    if (pendingTimer) {
                        clearTimeout(pendingTimer);
                        pendingTimer = null;
                    }

                    const data = collectData(finalize);

                    saveQueue = saveQueue
                        .catch(() => { })
                        .then(async () => {
                            showStatus(
                                finalize
                                    ? 'Submitting...'
                                    : 'Saving Draft...'
                            );

                            // Finalize requires the signature already on server.
                            if (finalize) await saveChairDrawing();

                            const response = await fetch(
                                getAssessmentEndpoint('chairSave'),
                                {
                                    method: 'POST',
                                    credentials: 'same-origin',

                                    headers: {
                                        'Content-Type': 'application/json'
                                    },

                                    body: JSON.stringify(data)
                                }
                            );

                            const result = await response.json();

                            if (!response.ok || !result.success) {
                                throw new Error(
                                    result.message || 'Save failed.'
                                );
                            }

                            // Draft must exist before first signature upload.
                            if (!finalize) await saveChairDrawing();
                            showStatus(result.message);
                            showPrimeToast(
                                finalize
                                    ? 'Submitted successfully. You can edit until the deadline.'
                                    : 'Saved successfully.',
                                'success'
                            );
                            // Do not lose new strokes made during an upload.
                            if (!finalize && drawn) {
                                clearTimeout(pendingTimer);
                                pendingTimer = setTimeout(() =>
                                    saveChairAssessment(false), 1800
                                );
                            }
                            return true;
                        });

                    saveQueue.catch(error => {
                        showStatus(error.message || 'Could not save.');
                        showPrimeToast('Save failed — ' + error.message, 'warning');
                    });

                    return saveQueue;
                }

                // Auto-save 900ms after changes.
                panel.querySelectorAll(
                    'textarea, input[type="checkbox"]'
                ).forEach(field => {
                    field.addEventListener('input', () => {
                        if (pendingTimer) {
                            clearTimeout(pendingTimer);
                        }

                        pendingTimer = setTimeout(() => {
                            saveChairAssessment(false);
                        }, 1800);

                        showStatus('Unsaved changes...');
                    });
                });

                document.getElementById(
                    'chairFinalizeBtn'
                )?.addEventListener('click', async (event) => {
                    const button = event.currentTarget;
                    button.disabled = true;
                    try {
                        await saveChairAssessment(true);
                    } catch (error) {
                        showStatus(
                            error.message || 'Submit failed.'
                        );
                    } finally {
                        button.disabled = false;
                    }
                });

            })();
        </script>

    <?php endif; ?>

    <script>
        // Shared Examiner/Chairperson Yes-No choice. One original field,
        // one save mechanism; no new API or database column.
        document.querySelectorAll('.assessment-phd-choice').forEach(group => {
            const source = group.querySelector('.assessment-phd-source');
            const radios = group.querySelectorAll('input[type="radio"]');

            function syncChoice() {
                radios.forEach(radio => {
                    radio.checked = radio.value === (source.checked ? 'yes' : 'no');
                    radio.disabled = source.disabled;
                });
            }

            group.addEventListener('change', event => {
                if (!event.target.matches('input[type="radio"]')) return;
                source.checked = event.target.value === 'yes';
                source.dispatchEvent(new Event('input', { bubbles: true }));
                source.dispatchEvent(new Event('change', { bubbles: true }));
            });

            syncChoice();
            window.addEventListener('load', syncChoice);
        });
    </script>
    <script>
        (() => {
            // Prepare the chairperson report for printing.
            const report = document.getElementById('chairPrintReport');
            const button = document.getElementById('adminPrintRubricBtn');

            if (!report || !button) return;

            function clearPrintCopies() {
                report.querySelectorAll('.chair-print-copy').forEach(
                    element => element.remove()
                );
            }

            function finishPrint() {
                document.body.classList.remove('printing-chair-report');
                clearPrintCopies();
            }

            // Turn the on-screen report into its print layout (comments as text, signatures as images).
            function preparePrint() {
                clearPrintCopies();

                report.querySelectorAll('textarea').forEach(field => {
                    const text = document.createElement('div');

                    text.className =
                        'chair-print-copy chair-print-comment';

                    text.textContent = field.value.trim() || '—';

                    field.insertAdjacentElement('afterend', text);
                });

                report.querySelectorAll('canvas').forEach(canvas => {
                    try {
                        const image = document.createElement('img');

                        image.className =
                            'chair-print-copy chair-print-signature';

                        image.alt = 'Chairperson signature or stamp';
                        image.src = canvas.toDataURL('image/png');

                        canvas.insertAdjacentElement('afterend', image);
                    } catch (error) {
                        console.warn('Unable to prepare stamp.', error);
                    }
                });

                document.body.classList.add('printing-chair-report');
            }

            let printStarted = false;

            // Everything runs synchronously inside the click: iPhone/iPad Safari only opens
            // the print dialog when window.print() is called directly from the tap.
            button.addEventListener('click', () => {
                try {
                    preparePrint();
                } catch (error) {
                    finishPrint();
                    console.error('Unable to prepare report.', error);
                    alert('Unable to prepare the report. Please try again.');
                    return;
                }

                printStarted = false;
                window.print();

                // Browsers inside other apps (e.g. a link opened from WhatsApp) and home-screen
                // shortcuts ignore print requests without any error. Explain what to do instead.
                setTimeout(() => {
                    if (printStarted) return;
                    finishPrint();
                    const message = 'Printing is not available in this browser. Open this page in Safari or Chrome and tap Print again, or use the browser\'s Share > Print.';
                    if (typeof showPrimeToast === 'function' && document.getElementById('primeToast')) {
                        showPrimeToast(message, 'warning');
                    } else {
                        alert(message);
                    }
                }, 1500);
            });

            // Printing from the browser menu (Share > Print, Ctrl+P) also prints just the report.
            window.addEventListener('beforeprint', () => {
                printStarted = true;
                if (!document.body.classList.contains('printing-chair-report')) {
                    try {
                        preparePrint();
                    } catch (error) {
                        finishPrint();
                    }
                }
            });

            window.addEventListener('afterprint', finishPrint);
        })();
    </script>

</body>

</html>
