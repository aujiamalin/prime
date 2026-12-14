<?php
// RESEARCH PROGRESS: READ-ONLY ASSESSMENT TIMELINE
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');

if (
    !isset($_SESSION['user_logged_in']) ||
    $_SESSION['user_logged_in'] !== true
) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';
require_once __DIR__ . '/student_selector.php';
require_once __DIR__ . '/assessment_period.php';
require_once __DIR__ . '/assessment_rubric.php';
require_once __DIR__ . '/chair_assessment_api.php';

$user_role = (string) ($_SESSION['user_role'] ?? '');
$session_name = (string) ($_SESSION['user_name'] ?? '');
$session_id = (string) ($_SESSION['user_id'] ?? '');

$sidebar_name = strtoupper($session_name);

$sidebar_id = (
    $user_role === 'examiner' &&
    strtoupper(substr($session_id, 0, 2)) === 'EX'
)
    ? 'EXAMINER'
    : strtoupper($session_id);

$isProgressAdmin = $user_role === 'admin';

function progressEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}
// Load Proposal Defense students available to the current user.
$progressStudents = getStudentsByRole(
    $user_role,
    $session_id,
    'Proposal Defense'
);

$selectedStudentId = resolveStudentRecordSelection(
    $progressStudents,
    $user_role,
    (string) $session_id
);

if (empty($_SESSION['progress_csrf'])) {
    $_SESSION['progress_csrf'] = bin2hex(random_bytes(32));
}

$progressError = '';
$progressNotice = $_SESSION['progress_notice'] ?? '';
unset($_SESSION['progress_notice']);

$progressStudent = $selectedStudentId !== ''
    ? getStudentById($selectedStudentId)
    : null;

$progressApproval = null;
$progressSummary = [
    'rows' => [],
    'ready' => false,
    'average' => null,
    'recommendation' => null
];

$progressChairDetails = [];
$progressChairName = '—';
$progressCanApprove = false;
$progressIsApproved = false;
// Load the Proposal Defense summary and approval state.
function loadProgressProposal(
    mysqli $conn,
    string $studentId,
    array $student
): array {
    return primeProposalApprovalState(
        $conn,
        $studentId,
        $student
    );
}

// Research Progress only displays results.
// Approval is handled on the Chairperson assessment page.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('This page is read-only.');
}

// Prepare the result status and chairperson details for the selected student.
if ($progressStudent) {
    try {
        $loaded = loadProgressProposal(
            $conn,
            $selectedStudentId,
            $progressStudent
        );

        $progressSummary = $loaded['summary'];
        $progressApproval = $loaded['approval'];
        $progressChairDetails = $loaded['details'];

        $progressIsApproved = (
            $loaded['ready'] &&
            ($progressApproval['admin_status'] ?? '') === 'approved'
        );

        $progressCanApprove = (
            $isProgressAdmin &&
            $loaded['ready'] &&
            !$progressIsApproved &&
            !empty($progressStudent['chairperson_id'])
        );

        $chairId = (string) (
            $progressStudent['chairperson_id'] ?? ''
        );

        if ($chairId !== '') {
            $chairStmt = $conn->prepare(
                'SELECT chairperson_name
                 FROM chairperson
                 WHERE staff_id = ?
                 LIMIT 1'
            );

            $chairStmt->bind_param('s', $chairId);
            $chairStmt->execute();

            $progressChairName = $chairStmt
                ->get_result()
                ->fetch_assoc()['chairperson_name'] ?? '—';

            $chairStmt->close();
        }

    } catch (Throwable $e) {
        error_log('PRIME progress load: ' . $e->getMessage());

        $progressError =
            'Unable to load the research assessment results.';
    }
}

// An approved passing recommendation allows progression to Pre-Viva.
$passingRecommendations = [
    'PASS WITHOUT AMENDMENT',
    'PASS WITH MINOR AMENDMENT',
    'PASS WITH MAJOR AMENDMENT'
];

$canProgressToPreViva = (
    $progressIsApproved &&
    in_array(
        $progressSummary['recommendation'],
        $passingRecommendations,
        true
    )
);

if (!$progressStudent) {
    $proposalProgressStatus = 'No accessible student found.';
} elseif ($progressIsApproved) {
    $proposalProgressStatus = $canProgressToPreViva
        ? 'Completed — Admin approved. Next stage: Pre-Viva.'
        : 'Admin approved — Further progression is pending review.';
} elseif (
    ($progressApproval['admin_status'] ?? '') === 'returned'
) {
    $proposalProgressStatus = 'Returned by Admin for correction.';
} elseif (
    ($progressChairDetails['state'] ?? '') === 'finalized'
) {
    $proposalProgressStatus = $progressCanApprove
        ? 'Awaiting Admin Approval'
        : 'Awaiting Admin review of the current results.';
} elseif ($progressSummary['ready']) {
    $proposalProgressStatus = 'Awaiting Chairperson Finalization';
} else {
    $proposalProgressStatus = 'Awaiting Examiner Finalization';
}

// Prepare the Proposal Defense card and show marks after approval.
$proposalDisplay = [
    'title' => 'PROPOSAL DEFENSE',
    'status' => $proposalProgressStatus,
    'date' => '—',
    'overallName' => '—',
    'overallGrade' => '—',
    'approved' => $progressIsApproved,
    'returned' => ($progressApproval['admin_status'] ?? '') === 'returned',
    'examinerCount' => count($progressSummary['rows'] ?? []),
    'completed' => $canProgressToPreViva,
    'accessible' => true,
];

for ($i = 1; $i <= 3; $i++) {
    $proposalDisplay["examiner{$i}Name"] = '—';
    $proposalDisplay["examiner{$i}Marks"] = '—';
    $proposalDisplay["examiner{$i}Grade"] = '—';
}

if ($progressIsApproved) {
    $approvedAt = $progressApproval['admin_decided_at'] ?? null;

    $approvedTimestamp = $approvedAt
        ? strtotime($approvedAt)
        : false;

    $proposalDisplay['date'] = $approvedTimestamp !== false
        ? date('d/m/Y', $approvedTimestamp)
        : 'Not recorded';

    foreach ($progressSummary['rows'] as $position => $row) {
        if ($position >= 3) {
            break;
        }

        $i = $position + 1;

        $saved = getProposalDefenseDraft(
            $selectedStudentId,
            $row['examiner_id']
        );

        $proposalDisplay["examiner{$i}Name"] =
            $row['examiner_name'];

        $proposalDisplay["examiner{$i}Marks"] =
            number_format((float) $row['total'], 2) . ' / 100';

        $proposalDisplay["examiner{$i}Grade"] =
            $saved['recommendation'] ?? '—';
    }

    $proposalDisplay['overallName'] =
        $progressChairName . ' (CHAIRPERSON)';

    $proposalDisplay['overallGrade'] =
        $progressSummary['recommendation'];
}
// Load reviewed attempts and use the latest reviewed attempt for the timeline.
$proposalHistory = $progressStudent
    ? getReviewedAssessmentDisplays($conn, $selectedStudentId, 'proposal')
    : [];

if ($proposalHistory) {
    $latestReviewedProposal = $proposalHistory[0];
    $proposalDisplay = array_replace($proposalDisplay, $latestReviewedProposal);
    $canProgressToPreViva = ($latestReviewedProposal['completed'] ?? false) === true;
}

$proposalDisplay['attempts'] = $proposalHistory;

$progressStages = [
    $proposalDisplay,
    [
        'title' => 'PRE-VIVA',
        'status' => $canProgressToPreViva
            ? 'Next stage — Awaiting assessment setup and schedule.'
            : 'Locked — Complete the previous stage first.',
        'approved' => false,
        'completed' => false,
        'accessible' => $canProgressToPreViva
    ],
    [
        'title' => 'ORAL EXAMINATION',
        'status' => 'Locked — Complete the previous stage first.',
        'approved' => false,
        'completed' => false,
        'accessible' => false
    ],
    [
        'title' => 'RE-VIVA',
        'status' => 'Conditional stage — Requirement has not been determined.',
        'approved' => false,
        'completed' => false,
        'accessible' => false,
        'conditional' => true
    ]
];
?>

<!DOCTYPE html>

<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>PRIME System - Research Progress</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet"
        href="assets/research_progress.css?v=<?= filemtime(__DIR__ . '/assets/research_progress.css') ?>">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">

</head>

<body>
    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace performance-workspace">

        <h1 class="performance-title">Research Progress</h1>

        <?php
        renderStudentRecordSelector(
            $progressStudents,
            $selectedStudentId,
            $user_role
        );
        ?>

        <?php if ($progressError !== ''): ?>
            <div class="progress-notice error" role="alert">
                <?= progressEscape($progressError) ?>
            </div>
        <?php endif; ?>

        <?php if ($progressNotice !== ''): ?>
            <div class="progress-notice" role="status">
                <?= progressEscape($progressNotice) ?>
            </div>
        <?php endif; ?>

        <!-- TIMELINE -->
        <div class="assessment-timeline">

            <div class="stage-item">
                <div class="stage-circle">
                    <i class="fa-solid fa-check"></i>
                </div>
                <div class="stage-label">
                    Proposal<br>Defense
                </div>
            </div>

            <div class="stage-item">
                <div class="stage-circle">
                    <i class="fa-solid fa-xmark"></i>
                </div>
                <div class="stage-label">
                    Pre-Viva
                </div>
            </div>

            <div class="stage-item">
                <div class="stage-circle">
                    <i class="fa-solid fa-xmark"></i>
                </div>
                <div class="stage-label">
                    Oral<br>Examination
                </div>
            </div>

            <div class="stage-item conditional">
                <div class="stage-circle">
                    <i class="fa-solid fa-lock"></i>
                </div>

                <div class="stage-label">
                    Re-Viva
                </div>

                <div class="stage-condition">
                    If required
                </div>
            </div>

        </div>

        <div class="stage-navigation">
            <button type="button" id="previousStageBtn" class="stage-nav-btn" onclick="previousAssessmentStage()"
                aria-label="Previous stage" title="Previous stage">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
            </button>

            <button type="button" id="nextStageBtn" class="stage-nav-btn" onclick="nextAssessmentStage()"
                aria-label="Next stage" title="Next stage">
                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
        </div>

        <!-- Result details for the selected timeline stage. -->
        <div class="assessment-history-nav" id="attemptHistoryNav" hidden>
            <button type="button" id="olderAttemptBtn" class="stage-nav-btn" onclick="changeAssessmentAttempt(1)"
                aria-label="Older attempt" title="Older attempt">&#8249;</button>
            <span id="attemptHistoryLabel"></span>
            <button type="button" id="newerAttemptBtn" class="stage-nav-btn" onclick="changeAssessmentAttempt(-1)"
                aria-label="Newer attempt" title="Newer attempt">&#8250;</button>
        </div>
        <table class="assessment-summary-table">

            <tr>
                <th colspan="5" id="assessmentTitle">PROPOSAL DEFENSE</th>
            </tr>

            <tr>
                <td class="main-label">Date</td>
                <td class="colon-cell">:</td>
                <td colspan="3" id="assessmentDate" class="value-cell"></td>
            </tr>

            <tr>
                <td class="main-label">Examiner 1</td>
                <td class="colon-cell">:</td>
                <td colspan="3" id="examiner1Name" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Marks</td>
                <td class="colon-cell">:</td>
                <td id="examiner1Marks" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Grade Recommendation</td>
                <td class="colon-cell">:</td>
                <td id="examiner1Grade" class="value-cell"></td>
            </tr>

            <tr>
                <td class="main-label">Examiner 2</td>
                <td class="colon-cell">:</td>
                <td colspan="3" id="examiner2Name" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Marks</td>
                <td class="colon-cell">:</td>
                <td id="examiner2Marks" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Grade Recommendation</td>
                <td class="colon-cell">:</td>
                <td id="examiner2Grade" class="value-cell"></td>
            </tr>

            <tr>
                <td class="main-label">Examiner 3</td>
                <td class="colon-cell">:</td>
                <td colspan="3" id="examiner3Name" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Marks</td>
                <td class="colon-cell">:</td>
                <td id="examiner3Marks" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Grade Recommendation</td>
                <td class="colon-cell">:</td>
                <td id="examiner3Grade" class="value-cell"></td>
            </tr>

            <tr class="empty-row">
                <td colspan="5"></td>
            </tr>

            <tr>
                <td class="main-label">Overall</td>
                <td class="colon-cell">:</td>
                <td colspan="3" id="overallName" class="value-cell"></td>
            </tr>

            <tr>
                <td></td>
                <td></td>
                <td class="sub-label">Grade Recommendation</td>
                <td class="colon-cell">:</td>
                <td id="overallGrade" class="value-cell"></td>
            </tr>

        </table>

    </main>

    <script>
        let currentStageIndex = 0;
        let currentAttemptIndex = 0;

        const assessmentStages = <?= json_encode(
            $progressStages,
            JSON_HEX_TAG |
            JSON_HEX_AMP |
            JSON_HEX_APOS |
            JSON_HEX_QUOT
        ) ?>;

        function setText(id, value) {
            const element = document.getElementById(id);

            if (element) {
                element.textContent = value ?? '—';
            }
        }

        function applyGradeClass(id, grade) {
            const element = document.getElementById(id);
            if (!element) return;

            element.classList.remove(
                'grade-pass',
                'grade-correction',
                'grade-fail'
            );

            const text = String(grade || '').trim().toUpperCase();

            if (text.includes('FAIL')) {
                element.classList.add('grade-fail');
            } else if (/RE[\s-]?EVALUAT/.test(text)) {
                element.classList.add('grade-correction');
            } else if (text.startsWith('PASS')) {
                element.classList.add('grade-pass');
            }
        }

        function updateStageIcons(activeIndex) {
            document.querySelectorAll('.stage-item').forEach(
                function (stage, index) {
                    const data = assessmentStages[index];
                    const icon = stage.querySelector('i');

                    const completed = data?.completed === true;

                    // Completion comes from server approval, never from clicking.
                    stage.classList.toggle('completed', completed);
                    stage.classList.toggle('active', index === activeIndex);

                    if (index === activeIndex) {
                        stage.setAttribute('aria-current', 'step');
                    } else {
                        stage.removeAttribute('aria-current');
                    }

                    if (!icon) return;

                    icon.classList.remove(
                        'fa-check',
                        'fa-xmark',
                        'fa-xmark',
                        'fa-xmark',
                        'fa-circle-exclamation'
                    );

                    if (completed) {
                        icon.classList.add('fa-check');
                    } else if (data?.approved) {
                        icon.classList.add('fa-xmark');
                    } else if (
                        index === 0 ||
                        (
                            index === 1 &&
                            assessmentStages[0].completed
                        )
                    ) {
                        icon.classList.add('fa-xmark');
                    } else {
                        icon.classList.add('fa-xmark');
                    }
                }
            );
        }

        function showAssessmentStage(index) {
            if (
                !Number.isInteger(index) ||
                index < 0 ||
                index >= assessmentStages.length
            ) { return; }
            if (assessmentStages[index].accessible !== true) return;

            if (index !== currentStageIndex) currentAttemptIndex = 0;
            currentStageIndex = index;
            const stage = assessmentStages[index];
            const attempts = stage.attempts || [];
            const data = attempts[currentAttemptIndex] || stage;
            const nav = document.getElementById('attemptHistoryNav');
            nav.hidden = attempts.length === 0;
            nav.style.display = attempts.length ? 'flex' : 'none';
            setText('attemptHistoryLabel', `Attempt ${data.attemptNo || 1}`);
            document.getElementById('olderAttemptBtn').disabled = currentAttemptIndex >= attempts.length - 1;
            document.getElementById('newerAttemptBtn').disabled = currentAttemptIndex === 0;

            setText('assessmentTitle', data.title);
            setText('assessmentDate', data.date);

            for (let i = 1; i <= 3; i++) {
                const showExaminer = !(data.approved === true || data.returned === true) || i <= (data.examinerCount || 0);
                ['Name', 'Marks', 'Grade'].forEach(field => {
                    const row = document.getElementById(`examiner${i}${field}`)?.closest('tr');
                    if (row) { row.hidden = !showExaminer; row.style.display = showExaminer ? '' : 'none'; }
                });
                setText(`examiner${i}Name`, data[`examiner${i}Name`]);
                setText(`examiner${i}Marks`, data[`examiner${i}Marks`]);
                setText(`examiner${i}Grade`, data[`examiner${i}Grade`]);

                applyGradeClass(
                    `examiner${i}Grade`,
                    data[`examiner${i}Grade`]
                );
            }

            setText('overallName', data.overallName);
            setText('overallGrade', data.overallGrade);
            applyGradeClass('overallGrade', data.overallGrade);

            updateStageIcons(index);

            const previousStage = assessmentStages[index - 1];
            const nextStage = assessmentStages[index + 1];

            document.getElementById('previousStageBtn').disabled =
                previousStage?.accessible !== true;

            document.getElementById('nextStageBtn').disabled =
                nextStage?.accessible !== true;
        }

        function changeAssessmentAttempt(delta) {
            const attempts = assessmentStages[currentStageIndex].attempts || [];
            const next = currentAttemptIndex + delta;
            if (next < 0 || next >= attempts.length) return;
            currentAttemptIndex = next;
            showAssessmentStage(currentStageIndex);
        }
        function nextAssessmentStage() {
            showAssessmentStage(currentStageIndex + 1);
        }

        function previousAssessmentStage() {
            showAssessmentStage(currentStageIndex - 1);
        }

        showAssessmentStage(0);
    </script>
    <script src="assets/searchable_dropdown.js?v=<?= filemtime(__DIR__ . '/assets/searchable_dropdown.js') ?>"></script>

</body>

</html>