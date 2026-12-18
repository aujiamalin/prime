<?php
// PROGRESS REPORT: FORM PAGE
// Shows the selected student's report and controls which parts each role can see or edit.
session_start();
$progressMalayHeadings = ["objective" => "SEKSYEN D : KEMAJUAN PENYELIDIKAN SECARA KESELURUHAN (30%)", "english" => "KRITERIA E : PENCAPAIAN KELAYAKAN BAHASA INGGERIS (10%)", "publication" => "KRITERIA F : PENCAPAIAN SYARAT PENERBITAN/HARTA INTELEK (10%)", "commitment" => "KRITERIA G : KOMITMEN PELAJAR (20%)", "activity" => "KRITERIA H : AKTIVITI PENYELIDIKAN (30%)"];

date_default_timezone_set('Asia/Kuala_Lumpur');

if (
    !isset($_SESSION['user_logged_in']) ||
    $_SESSION['user_logged_in'] !== true
) {
    header('Location: index.php');
    exit();
}

require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';
require_once __DIR__ . '/assessment_period.php';
require_once __DIR__ . '/student_selector.php';

/* =========================
   HELPERS
========================= */

function progressEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

/* =========================
   SESSION / SIDEBAR
========================= */

$user_role = (string) ($_SESSION['user_role'] ?? '');
$session_name = (string) ($_SESSION['user_name'] ?? '');
$session_id = (string) ($_SESSION['user_id'] ?? '');
if (empty($_SESSION['progress_csrf'])) {
    $_SESSION['progress_csrf'] = bin2hex(random_bytes(32));
}

$sidebar_name = strtoupper($session_name);

$sidebar_id = (
    $user_role === 'examiner' &&
    strtoupper(substr($session_id, 0, 2)) === 'EX'
) ? 'EXAMINER' : strtoupper($session_id);

/* =========================
STUDENT AND SEMESTER SELECTION.
========================= */

$student_list = getStudentsByRole(
    $user_role,
    $session_id
);

$selected_student_id = resolveStudentRecordSelection(
    $student_list,
    $user_role,
    $session_id
);

$student_data = null;

if (isset($student_list[$selected_student_id])) {
    $student_data = getStudentById($selected_student_id);

    if (!$student_data) {
        $student_data = $student_list[$selected_student_id];
    }
}

if ($student_data && trim((string) ($student_data['supervisor_name'] ?? '')) === '') {
    $stmt = $conn->prepare(
        'SELECT sv.supervisor_name
         FROM student AS s
         JOIN supervisor AS sv ON sv.staff_id = s.supervisor_id
         WHERE s.student_id = ?'
    );
    $stmt->bind_param('s', $selected_student_id);
    $stmt->execute();

    $supervisor = $stmt->get_result()->fetch_assoc();
    $student_data['supervisor_name'] = $supervisor['supervisor_name'] ?? '';

    $stmt->close();
}

$progress_semesters = $student_data
    ? getRegisteredProgressSemesters($conn, (string) $selected_student_id)
    : [];

$requested_semester = $_GET['semester_key'] ?? '';
$latest_semester_key = array_key_first($progress_semesters) ?? '';

$selected_semester_key = is_string($requested_semester)
    && isset($progress_semesters[$requested_semester])
    ? $requested_semester
    : $latest_semester_key;

$is_current_progress_semester = $selected_semester_key !== ''
    && $selected_semester_key === (getCurrentAcademicSemester($conn)['key'] ?? '');

/* =========================
SCHEDULE, EDITING ACCESS AND RESULT VISIBILITY
========================= */

$progress_results_released = false;
$progress_semester_label = '';
$progress_report_date = '—';

$is_student_progress = $user_role === 'student';
$is_supervisor_progress = $user_role === 'supervisor';

$is_admin_progress = $user_role === 'admin';

$period = null;
$progress_period_status = 'not_set';
$can_edit_student = false;
$can_edit_supervisor = false;
$can_read_supervisor_report = false;
$selectedSemester = $selected_semester_key === ''
    ? null
    : (getAcademicCalendar($conn)[$selected_semester_key] ?? null);

$studentPeriod = null;
$supervisorPeriod = null;

if ($student_data && $selectedSemester !== null) {
    $schedule = getAssessmentScheduleConfig()['Progress Report'];
    $studentScheduleKey = $schedule['student'];
    $supervisorScheduleKey = $schedule['supervisor'];

    // Read the shared semester schedules using the central period helper.
    $studentPeriod = getGlobalAssessmentPeriod(
        $conn,
        $studentScheduleKey,
        false,
        $selected_student_id,
        $selected_semester_key
    );

    $supervisorPeriod = getGlobalAssessmentPeriod(
        $conn,
        $supervisorScheduleKey,
        false,
        $selected_student_id,
        $selected_semester_key
    );

    $formPeriod = $is_student_progress ? $studentPeriod : $supervisorPeriod;
    $progress_report_date = formatAssessmentFormDate($formPeriod);
}

$progress_is_approved = false;
$progress_approved_at = '';
$progress_approved_by = '';

// Name and ID of the admin who approved the report, under either account layout.
function progressApproverLabel(mysqli $conn, string $adminId): string
{
    if ($adminId === '') {
        return '—';
    }

    // Admin accounts stay in the admin table under both layouts; staff accounts may also hold the admin role.
    $lookups = ['SELECT admin_name FROM admin WHERE staff_id = ? LIMIT 1'];
    if (primeStaffMigrationIsActive()) {
        $lookups[] = 'SELECT staff_name FROM staff WHERE staff_id = ? LIMIT 1';
    }

    $name = '';
    foreach ($lookups as $sql) {
        try {
            $stmt = $conn->prepare($sql);
            $stmt->bind_param('s', $adminId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();
            $name = trim((string) ($row[0] ?? ''));
        } catch (mysqli_sql_exception $e) {
            error_log('Progress approver lookup: ' . $e->getMessage());
        }
        if ($name !== '') {
            break;
        }
    }

    return $name !== '' ? "{$name} ({$adminId})" : $adminId;
}

/**
 * Reviewed At for display only: the later of the form date and the approval date,
 * always with the original approval time. The stored approved_at is not changed.
 */
function progressReviewedAtLabel(string $approvedAt, string $formDate): string
{
    $tz = new DateTimeZone('Asia/Kuala_Lumpur');

    try {
        $approved = new DateTimeImmutable($approvedAt, $tz);
    } catch (Exception $e) {
        return '—';
    }

    $form = DateTimeImmutable::createFromFormat('!d/m/Y', trim($formDate), $tz);
    if ($form && $form->format('d/m/Y') === trim($formDate)
        && $form->format('Y-m-d') > $approved->format('Y-m-d')) {
        $approved = $form->setTime(
            (int) $approved->format('H'),
            (int) $approved->format('i'),
            (int) $approved->format('s')
        );
    }

    return $approved->format('d M Y, h:i A');
}

if ($student_data && $selectedSemester !== null) {
    $stmt = $conn->prepare(
        'SELECT approved_at, approved_by FROM progress_reports
         WHERE student_id = ? AND academic_session = ? AND semester_number = ?
         LIMIT 1'
    );
    $stmt->bind_param('ssi', $selected_student_id, $selectedSemester['session'], $selectedSemester['number']);
    $stmt->execute();
    $approvedReport = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $progress_is_approved = !empty($approvedReport['approved_at']);
    if ($progress_is_approved) {
        $progress_approved_at = (string) $approvedReport['approved_at'];
        $progress_approved_by = progressApproverLabel($conn, (string) ($approvedReport['approved_by'] ?? ''));
    }
    if ($progress_is_approved && $is_student_progress) {
        $progress_results_released = getProposalPeriodStatus($supervisorPeriod) === 'closed';
    }
}

$can_view_supervisor = (
    in_array($user_role, ['admin', 'chair', 'chairperson', 'supervisor'], true) ||
    ($is_student_progress && $progress_results_released)
);

if (
    $student_data && $selectedSemester &&
    ($is_admin_progress || $is_supervisor_progress || ($is_student_progress && $is_current_progress_semester))
) {
    $period = $is_student_progress ? $studentPeriod : $supervisorPeriod;
    $progress_period_status = getProposalPeriodStatus($period);
    $can_edit_student = $is_student_progress && $is_current_progress_semester && $progress_period_status === 'open';
    if ($is_admin_progress && $progress_period_status === 'closed') {
        $can_read_supervisor_report = true;
    }

    if ($is_supervisor_progress && in_array($progress_period_status, ['open', 'closed'], true)) {
        $stmt = $conn->prepare(
            'SELECT student_submitted_at FROM progress_reports
             WHERE student_id = ? AND academic_session = ? AND semester_number = ?'
        );
        $stmt->bind_param('ssi', $selected_student_id, $selectedSemester['session'], $selectedSemester['number']);
        $stmt->execute();
        $report = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $can_read_supervisor_report = !empty($report['student_submitted_at']);
        $can_edit_supervisor = $can_read_supervisor_report &&
            $is_current_progress_semester && $progress_period_status === 'open';
    }
}

if ($progress_is_approved) {
    $can_edit_student = false;
    $can_edit_supervisor = false;
}

if ($is_student_progress && $progress_results_released) {
    $can_read_supervisor_report = true;
}

$student_disabled = $can_edit_student ? '' : 'disabled';
$supervisor_disabled = $can_edit_supervisor ? '' : 'disabled';

/* =========================
   LOAD THE RUBRIC USED TO RENDER SECTIONS D–H
========================= */

$progress_rubric = require __DIR__ . '/progress_rubric.php';

$rubric_types = $progress_rubric['types'];
$criteria = $progress_rubric['criteria'];
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>PRIME System - Progress Report</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">

    <link rel="stylesheet" href="assets/assessment.css?v=<?= filemtime(__DIR__ . '/assets/assessment.css') ?>">

    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">
    <link rel="stylesheet"
    href="assets/chairperson_assessment.css?v=<?= filemtime(__DIR__ . '/assets/chairperson_assessment.css') ?>">
</head>

<body>

    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace proposal-workspace progress-report-workspace"
        data-user-role="<?= progressEscape($user_role) ?>" data-assessment-kind="progress"
        data-csrf="<?= progressEscape($_SESSION['progress_csrf']) ?>"
        data-student-id="<?= progressEscape($selected_student_id) ?>"
        data-semester-key="<?= progressEscape($selected_semester_key) ?>"
        data-can-read-supervisor-report="<?= $can_read_supervisor_report ? 'yes' : 'no' ?>"
        data-can-edit-progress="<?= ($can_edit_student || $can_edit_supervisor) ? 'yes' : 'no' ?>"
        data-can-view-supervisor="<?= $can_view_supervisor ? 'yes' : 'no' ?>">

        <h1 class="proposal-title">
            Research Milestone Evaluation Report
        </h1>

        <p class="proposal-subtitle">
            Progress Report
        </p>

        <?php
        renderStudentRecordSelector(
            $student_list,
            $selected_student_id,
            $user_role
        );
        ?>
        <?php if (!empty($student_data)): ?>
            <form method="get" action="progress_report.php" class="student-record-selector progress-semester-selector">

                <input type="hidden" name="student_id"
                    value="<?= htmlspecialchars((string) $selected_student_id, ENT_QUOTES, 'UTF-8') ?>">

                <label for="progressSemester">Semester / Session</label>

                <select id="progressSemester" name="semester_key" onchange="this.form.submit()"
                    <?= empty($progress_semesters) ? 'disabled' : '' ?>>

                    <option value="">
                        <?= empty($progress_semesters)
                            ? 'No semester available'
                            : 'Select Semester / Session' ?>
                    </option>

                    <?php foreach ($progress_semesters as $key => $label): ?>
                        <option value="<?= htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8') ?>"
                            <?= $selected_semester_key === (string) $key ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        <?php endif; ?>


        <?php if ($student_data): ?>
            <?php if (
                !$progress_is_approved &&
                $period !== null &&
                $is_current_progress_semester &&
                ($is_student_progress || $is_supervisor_progress)
            ): ?>

                <div id="proposalCountdown" class="proposal-countdown-wrap" role="timer" aria-live="off"
                    data-open-ts="<?= $period ? (int) strtotime($period['opens_at']) : 0 ?>"
                    data-close-ts="<?= $period ? (int) strtotime($period['closes_at']) : 0 ?>"
                    data-server-now-ts="<?= time() ?>" data-server-status="<?= progressEscape($progress_period_status) ?>">

                    <div id="proposalCountdownLabel" class="proposal-countdown-label"></div>
                    <div id="proposalCountdownTime" class="proposal-countdown-clock"></div>
                    <div id="proposalCountdownNote" class="proposal-countdown-note"></div>
                </div>

                <?php if (
                    $is_supervisor_progress &&
                    $progress_period_status === 'open' && !$can_edit_supervisor
                ): ?>
                    <p class="viewer-note">Menunggu Student submit Progress Report. Refresh selepas Student submit.</p>
                <?php endif; ?>

            <?php endif; ?>
            <?php
            $show_progress_form = $selected_semester_key !== '';
            ?>

            <?php if ($show_progress_form): ?>
                <?php
                $saved_student_marks = [];
                $saved_supervisor_marks = [];
                $savedBriefComment = '';
                $canReadStudent = ($is_student_progress &&
                    (!$is_current_progress_semester ||
                        in_array($progress_period_status, ['open', 'closed'], true)))
                    || $can_read_supervisor_report;

                $canReadProgressHistory = $student_data && (
                    $is_student_progress ||
                    $is_supervisor_progress ||
                    $is_admin_progress
                );

                $history = $canReadProgressHistory
                    ? getProgressHistory($conn, $selected_student_id, $selected_semester_key)
                    : ['remarks' => [], 'completed' => []];

                if ($canReadStudent) {
                    $semester = $selectedSemester;

                    if ($semester !== null) {
                        $stmt = $conn->prepare(
                            'SELECT r.brief_comment, m.criterion_code, m.student_text,
                                    m.student_choice, m.student_data, m.supervisor_choice,
                                    m.supervisor_remark, m.supervisor_data
                             FROM progress_reports AS r
                             LEFT JOIN progress_report_marks AS m ON m.report_id = r.report_id
                             WHERE r.student_id = ? AND r.academic_session = ?
                               AND r.semester_number = ?'
                        );
                        $stmt->bind_param('ssi', $selected_student_id, $semester['session'], $semester['number']);
                        $stmt->execute();
                        $result = $stmt->get_result();

                        while ($row = $result->fetch_assoc()) {
                            $savedBriefComment = $can_read_supervisor_report ? ($row['brief_comment'] ?? '') : '';
                            if ($row['criterion_code'] !== null) {
                                $saved_student_marks[$row['criterion_code']] = $row;
                                if ($can_read_supervisor_report) {
                                    $saved_supervisor_marks[$row['criterion_code']] = $row;
                                }
                            }
                        }

                        $stmt->close();
                    }
                }
                ?>
                <?php
                $previousObjectives = [];

                if ($can_edit_student) {
                    $previousSemester = getPreviousAcademicSemester($conn, $selected_semester_key);

                    if ($previousSemester !== null) {
                        $previousSession = $previousSemester['session'];
                        $previousNumber = (int) $previousSemester['number'];

                        $stmt = $conn->prepare(
                            "SELECT m.criterion_code, m.student_text
             FROM progress_reports AS r
             JOIN progress_report_marks AS m ON m.report_id = r.report_id
             WHERE r.student_id = ?
               AND r.academic_session = ?
               AND r.semester_number = ?
               AND m.criterion_code IN ('D1', 'D2', 'D3')"
                        );
                        $stmt->bind_param('ssi', $selected_student_id, $previousSession, $previousNumber);
                        $stmt->execute();
                        $result = $stmt->get_result();

                        while ($row = $result->fetch_assoc()) {
                            $previousObjectives[$row['criterion_code']] = $row['student_text'] ?? '';
                        }

                        $stmt->close();
                    }
                }
                ?>

                <!-- SECTION A -->

                <section class="proposal-card">

                    <div class="section-title">
                        Section A: Candidate's and Supervisor's Details
                        <span class="rubric-translation" lang="ms">SEKSYEN A : MAKLUMAT CALON DAN PENYELIA</span>
                    </div>

                    <div class="section-a-main-layout">

                        <div class="section-a-left-column">

                            <div class="info-grid-one">

                                <div class="info-label">
                                    Candidate's Name
                                    <span class="rubric-translation" lang="ms">NAMA PELAJAR</span>
                                </div>

                                <div class="info-colon">:</div>

                                <div class="info-value">
                                    <?= progressEscape(strtoupper(
                                        (string) ($student_data['student_name'] ?? '')
                                    )) ?>
                                </div>

                                <div class="info-label">Academic Programme
                                    <span class="rubric-translation" lang="ms">PROGRAM AKADEMIK</span>
                                </div>

                                <div class="info-colon">:</div>

                                <div class="info-value">
                                    <?= progressEscape(
                                        $student_data['academic_programme'] ?? ''
                                    ) ?>
                                </div>

                                <div class="info-label">Supervisor's Name
                                    <span class="rubric-translation" lang="ms">NAMA PENYELIA</span>
                                </div>

                                <div class="info-colon">:</div>

                                <div class="info-value">
                                    <?= progressEscape(
                                        $student_data['supervisor_name'] ?? ''
                                    ) ?>
                                </div>

                            </div>

                                                        <div class="chair-consent-signature">
                                <div class="signature-combined-box">
                                    <?php if ($can_view_supervisor): ?>
                                        <canvas id="signaturePad" class="signature-pad"
                                            data-drawing-locked="<?= $can_edit_supervisor ? 'false' : 'true' ?>"
                                            aria-label="Supervisor signature and official stamp"></canvas>
                                    <?php else: ?>
                                        <div class="signature-pad progress-empty-stamp"></div>
                                    <?php endif; ?>

                                    <?php if ($can_edit_supervisor): ?>
                                        <div class="signature-action-row">
                                            <button type="button" class="small-action-btn" id="progressClearStamp">
                                                Clear Signature
                                            </button>

                                            <button type="button" class="small-action-btn"
                                                onclick="document.getElementById('progressStampInput').click()">
                                                Upload Signature / Stamp
                                            </button>

                                            <input type="file" id="progressStampInput"
                                                accept=".png,.jpg,.jpeg" hidden>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <p class="chair-stamp-caption">
                                    SUPERVISOR'S SIGNATURE AND OFFICIAL STAMP
                                </p>
                            </div>
                        </div>

                        <div class="section-a-right-column">

                            <div class="info-grid-one">

                                <div class="info-label">Matric Number
                                    <span class="rubric-translation" lang="ms">NOMBOR MATRIK</span>
                                </div>

                                <div class="info-colon">:</div>

                                <div class="info-value">
                                    <?= progressEscape(
                                        $student_data['student_id']
                                        ?? $selected_student_id
                                    ) ?>
                                </div>

                                <div class="info-label">Faculty
                                    <span class="rubric-translation" lang="ms">FAKULTI</span>
                                </div>

                                <div class="info-colon">:</div>

                                <div class="info-value">
                                    <?= progressEscape(
                                        $student_data['faculty'] ?? ''
                                    ) ?>
                                </div>

                                <div class="info-label">Date
                                    <span class="rubric-translation" lang="ms">TARIKH</span>
                                </div>

                                <div class="info-colon">:</div>

                                <div class="info-value">
                                    <?= progressEscape($progress_report_date) ?>
                                </div>

                            </div>

                            <div class="section-a-result-side">

                                <div class="result-summary-title">
                                    Results
                                </div>

                                <?php
                                $progress_result_rows = [
                                    'Section D' => 'progressSectionD',
                                    'Section E and F' => 'progressSectionEF',
                                    'Section G and H' => 'progressSectionGH',
                                    'Total' => 'progressSupervisorTotal',
                                    'Recommendation' => 'progressRecommendation'
                                ];
                                ?>

                                <?php foreach ($progress_result_rows as $label => $id): ?>

                                    <div class="result-side-row">

                                        <span>
                                            <?= progressEscape($label) ?>
                                        </span>

                                        <strong>
                                            <span<?= $can_view_supervisor
                                                ? ' id="' . progressEscape($id) . '"'
                                                : '' ?>>
                    <?= in_array(
                        $id,
                        [
                            'progressRecommendation',
                            'progressFinalRecommendation',
                            'progressAcademicStanding'
                        ],
                        true
                    ) ? '—' : '0' ?>
                                                </span>
                                        </strong>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                        </div>

                    </div>

                </section>

                <!-- SECTION B -->

                <section class="proposal-card">

                    <div class="section-title">
                        Section B: Brief Comments from Supervisor
                        on Student's Research Progress
                        <span class="rubric-translation" lang="ms">SEKSYEN B : KOMEN RINGKAS PENYELIA UTAMA BERKENAAN KEMAJUAN
                            PENYELIDIKAN PELAJAR</span>
                    </div>

                    <textarea id="progressBriefComment" class="comment-box" aria-label="Supervisor brief comments"
                        <?= $supervisor_disabled ?>><?= progressEscape($savedBriefComment) ?></textarea>

                </section>

                <!-- SECTION C -->

                <section class="proposal-card">
                    <div class="section-title">Section C: Supervisor's Consent
                        <span class="rubric-translation" lang="ms">SEKSYEN C : PERAKUAN PENYELIA</span>
                    </div>

                    <div class="chair-consent-layout">
                        <div class="chair-consent-text">
                            <p class="rubric-consent-paragraph">
                                I hereby grant my consent for my comments and suggestions
                                in this report to be disclosed to the student.
                                <span class="rubric-translation" lang="ms">Saya dengan ini memberikan pengesahan agar komen dan
                                    cadangan yang saya usulkan di dalam laporan ini untuk didedahkan kepada pelajar.</span>
                            </p>
                        </div>

                        <div class="chair-consent-signature">
                            <div class="signature-combined-box">
                                <canvas id="progressConsentStamp" class="signature-pad" width="620" height="150" role="img"
                                    aria-label="Supervisor's signature and official stamp from Section A"></canvas>
                            </div>

                            <p class="chair-stamp-caption">
                                (SUPERVISOR'S NAME AND OFFICIAL STAMP)
                                <span class="rubric-translation" lang="ms">(NAMA PENYELIA DAN COP RASMI)</span>
                            </p>
                        </div>
                    </div>
                </section>

                <!-- SECTIONS D–H -->

                <?php foreach ($criteria as $item): ?>

                    <?php
                    $code = $item['code'];
                    $type = $item['type'];

                    $rubric = $rubric_types[$type];
                    $rows = $rubric['rows'];

                    $completedRequirement = $history['completed'][$code] ?? null;
                    $canEditCriterion = $completedRequirement === null;
                    $row_count = count($rows);
                    $is_activity = $type === 'activity';

                    /*Section H uses seven base columns. The other criteria use six. */
                    $table_columns = $is_activity ? 7 : 6;

                    if ($type === 'objective') {
                        $section_heading =
                            'Section D: Completion of Objective Progress (30%)';
                    } else {
                        $section_heading =
                            $item['section'] . ': ' .
                            $item['title'] . ' (' .
                            $item['maximum'] . '%)';
                    }
                    ?>

                    <section class="proposal-card progress-criterion" data-code="<?= progressEscape($code) ?>"
                        data-type="<?= progressEscape($type) ?>" data-weight="<?= (int) $item['weight'] ?>"
                        data-maximum="<?= (int) $item['maximum'] ?>">

                        <div class="section-title">
                            <?= progressEscape($section_heading) ?>
                            <span class="rubric-translation"
                                lang="ms"><?= progressEscape($progressMalayHeadings[$type] ?? '') ?></span>
                        </div>

                        <div class="rubric-table-card">

                            <div class="rubric-cluster-box">

                                <div>
                                    CLUSTERS OF LEARNING OUTCOMES:
                                    <?= progressEscape($rubric['cluster']) ?>
                                </div>

                                <div>
                                    LEARNING OUTCOMES DOMAIN:
                                    <?= progressEscape($rubric['domain']) ?>
                                </div>

                                <div>
                                    SUSTAINABLE COMPETENCY (SC):
                                    <?= progressEscape($rubric['competency']) ?>
                                </div>

                            </div>

                            <?php if ($type === 'objective'): ?>

                                <?php
                                $objective_number = substr($code, 1);
                                ?>

                                <div class="progress-objective-fields">

                                    <div class="progress-objective-row">

                                        <label for="progressObjective_<?= progressEscape($code) ?>">
                                            Objective <?= progressEscape($objective_number) ?>
                                        </label>

                                        <textarea id="progressObjective_<?= progressEscape($code) ?>" class="comment-box"
                                            <?= $student_disabled ?>><?= progressEscape(
                                                  array_key_exists($code, $saved_student_marks)
                                                  ? ($saved_student_marks[$code]['student_text'] ?? '')
                                                  : ($previousObjectives[$code] ?? '')
                                              ) ?></textarea>

                                    </div>

                                    <div class="progress-objective-row">

                                        <label for="progressObjectiveRemark_<?= progressEscape($code) ?>">
                                            Brief Remarks on the Progress
                                            of Objective <?= progressEscape($objective_number) ?>
                                        </label>

                                        <?php
                                        $objectiveBrief = json_decode(
                                            $saved_supervisor_marks[$code]['supervisor_data'] ?? 'null',
                                            true
                                        )['objective_brief'] ?? '';
                                        ?>

                                        <?php if ($can_edit_supervisor): ?>
                                            <textarea id="progressObjectiveRemark_<?= progressEscape($code) ?>"
                                                class="comment-box"><?= progressEscape($objectiveBrief) ?></textarea>
                                        <?php else: ?>
                                            <div id="progressObjectiveRemark_<?= progressEscape($code) ?>" class="progress-remarks-view"><?= progressEscape(
                                                  trim($objectiveBrief) !== '' ? $objectiveBrief : ''
                                              ) ?></div>
                                        <?php endif; ?>

                                    </div>

                                    <?php if ($selected_semester_key !== array_key_last($progress_semesters)): ?>
                                        <div class="progress-objective-row">
                                            <label for="previousObjectiveRemark_<?= progressEscape($code) ?>">
                                                Previous Semester Remarks
                                            </label>
                                            <div id="previousObjectiveRemark_<?= progressEscape($code) ?>" class="progress-remarks-view"><?= progressEscape(
                                                  $history['remarks'][$code] ?? 'No previous semester remarks available.'
                                              ) ?></div>
                                        </div>
                                    <?php endif; ?>

                                </div>

                            <?php endif; ?>

                            <div class="progress-table-wrap">

                                <table class="rubric-table progress-rubric-table">

                                    <thead>
                                        <tr>

                                            <th scope="col" class="basis-col">
                                                Basis of Recommendation
                                                <?php if ($type === 'objective'): ?>
                                                    <span class="progress-objective-instruction">Please mark the current status of the
                                                        objective in the corresponding box.</span>
                                                    <span class="rubric-translation" lang="ms">Sila nyatakan tahap kemajuan semasa bagi
                                                        objektif dalam kotak yang bersesuaian.</span>
                                                <?php endif; ?>
                                            </th>

                                            <th scope="col" class="rating-col">
                                                <?= $is_activity
                                                    ? 'Activity Marks'
                                                    : 'Performance Level' ?>
                                            </th>

                                            <th scope="col">
                                                <?= $is_activity
                                                    ? 'Student Frequency'
                                                    : 'Student Assessment' ?>
                                            </th>

                                            <th scope="col">
                                                <?= $is_activity
                                                    ? 'Supervisor Frequency'
                                                    : 'Supervisor Assessment' ?>
                                            </th>

                                            <th scope="col" class="weight-col">
                                                Weightage
                                            </th>

                                            <?php if ($is_activity): ?>

                                                <th scope="col" class="mark-col">Total Marks</th>

                                            <?php else: ?>

                                                <th scope="col" class="mark-col">
                                                    Total Marks
                                                </th>

                                            <?php endif; ?>

                                        </tr>
                                    </thead>

                                    <tbody>

                                        <?php foreach ($rows as $index => $row): ?>

                                            <tr>

                                                <td class="basis-text">

                                                    <?php if ($is_activity): ?>

                                                        <strong>
                                                            <?= progressEscape($row['label']) ?>
                                                        </strong>

                                                        <br>

                                                    <?php endif; ?>

                                                    <?= progressEscape($row['description']) ?>

                                                </td>

                                                <td class="rating-cell">
                                                    <?php if ($is_activity): ?>
                                                        <?= (int) $row['score'] ?>
                                                    <?php else: ?>
                                                        <?= progressEscape($row['label']) ?>
                                                    <?php endif; ?>
                                                </td>

                                                <?php foreach (['student', 'supervisor'] as $rating_role): ?>

                                                    <?php
                                                    $disabled = $rating_role === 'student'
                                                        ? $student_disabled
                                                        : $supervisor_disabled;
                                                    if (!$canEditCriterion) {
                                                        $disabled = 'disabled';
                                                    }

                                                    $show_input = (
                                                        $rating_role === 'student' ||
                                                        $can_view_supervisor ||
                                                        $completedRequirement !== null
                                                    );

                                                    $savedRow = $rating_role === 'student'
                                                        ? ($saved_student_marks[$code] ?? [])
                                                        : ($saved_supervisor_marks[$code] ?? []);
                                                    if ($completedRequirement !== null) {
                                                        $savedRow = $completedRequirement;
                                                    }
                                                    $savedChoice = $savedRow[$rating_role . '_choice'] ?? null;
                                                    $savedFrequency = json_decode($savedRow[$rating_role . '_data'] ?? 'null', true);
                                                    $input_id =
                                                        'progress_' .
                                                        $rating_role . '_' .
                                                        $code . '_' .
                                                        $index;
                                                    ?>

                                                    <td class="rating-cell">

                                                        <?php if ($show_input): ?>

                                                            <?php if ($is_activity): ?>

                                                                <input type="number" id="<?= progressEscape($input_id) ?>" min="0" step="1"
                                                                    class="progress-frequency" data-role="<?= progressEscape($rating_role) ?>"
                                                                    data-unit="<?= (int) $row['score'] ?>" value="<?= progressEscape(
                                                                           $savedFrequency[$index] ?? ''
                                                                       ) ?>" aria-label="<?= progressEscape(
                                                                            ucfirst($rating_role) .
                                                                            ' frequency: ' .
                                                                            $row['label']
                                                                        ) ?>" <?= $disabled ?>
                                                                    oninput="calculateMarks()">

                                                            <?php else: ?>

                                                                <label class="rubric-radio-label">

                                                                    <input type="radio" id="<?= progressEscape($input_id) ?>" name="<?= progressEscape(
                                                                          'progress_' .
                                                                          $rating_role . '_' .
                                                                          $code
                                                                      ) ?>" value="<?= (int) $row['score'] ?>"
                                                                        data-choice="<?= (int) $index ?>" <?= $disabled ?>
                                                          <?= $savedChoice !== null && (int) $savedChoice === (int) $index ? 'checked' : '' ?>
                                                                        onchange="calculateMarks()">

                                                                </label>

                                                            <?php endif; ?>

                                                        <?php endif; ?>

                                                    </td>

                                                <?php endforeach; ?>

                                                <?php if ($index === 0): ?>

                                                    <td class="weight-cell" rowspan="<?= $row_count ?>">

                                                        <?= (int) $item['weight'] ?>

                                                    </td>

                                                    <td class="mark-cell" rowspan="<?= $row_count ?>">

                                                        <?php if ($can_view_supervisor || $completedRequirement !== null): ?>

                                                            <span id="<?= progressEscape(
                                                                $is_activity
                                                                ? 'progressActivityRaw'
                                                                : 'progressSupervisorMark_' . $code
                                                            ) ?>"></span>

                                                        <?php endif; ?>

                                                    </td>

                                                <?php endif; ?>

                                            </tr>

                                        <?php endforeach; ?>

                                        <?php if ($is_activity): ?>

                                            <tr>

                                                <td colspan="5" class="remarks-header">
                                                    Counted Marks
                                                </td>

                                                <td class="mark-cell">

                                                    <?php if ($can_view_supervisor): ?>
                                                        <span id="progressSupervisorMark_H"></span>
                                                    <?php endif; ?>

                                                </td>

                                            </tr>

                                        <?php endif; ?>

                                        <tr>

                                            <td colspan="6" class="remarks-header">

                                                Additional Comments /
                                                Remarks<?= in_array(
                                                    $type,
                                                    ['english', 'publication', 'commitment', 'activity'],
                                                    true
                                                ) && $can_edit_student && $canEditCriterion ? ' / Document Upload' : '' ?>

                                            </td>

                                        </tr>

                                        <tr>

                                            <td colspan="6">

                                                <textarea id="progressSupervisorRemark_<?= progressEscape($code) ?>"
                                                    class="rubric-remarks" aria-label="<?= progressEscape(
                                                        'Supervisor remarks: ' .
                                                        $item['title']
                                                    ) ?>" <?= $canEditCriterion ? $supervisor_disabled : 'disabled' ?>><?= progressEscape(
                                                               $completedRequirement !== null
                                                               ? ($completedRequirement['supervisor_remark'] ?? '')
                                                               : ($saved_supervisor_marks[$code]['supervisor_remark'] ?? '')
                                                           ) ?></textarea>

                                                <?php if (
                                                    in_array(
                                                        $type,
                                                        ['english', 'publication', 'commitment', 'activity'],
                                                        true
                                                    ) &&
                                                    ($canReadStudent)
                                                ): ?>

                                                    <div class="signature-action-row progress-evidence-actions">

                                                        <?php if ($can_edit_student && $canEditCriterion): ?>
                                                            <label class="small-action-btn"
                                                                for="progressEvidence_<?= progressEscape($code) ?>">

                                                                <i class="fa-solid fa-upload" aria-hidden="true"></i>

                                                                Upload PDF

                                                            </label>

                                                            <input type="file" id="progressEvidence_<?= progressEscape($code) ?>"
                                                                accept=".pdf" hidden data-progress-evidence-upload>
                                                        <?php endif; ?>
                                                        <a class="view-file-link" data-progress-evidence-link hidden target="_blank"
                                                            rel="noopener">
                                                            <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                                            View PDF
                                                        </a>

                                                        <?php if ($can_edit_student && $canEditCriterion): ?>
                                                            <button type="button" class="small-action-btn" data-progress-evidence-delete
                                                                hidden aria-label="Delete PDF" title="Delete PDF">
                                                                <span aria-hidden="true"><i class="fa-solid fa-trash-can"
                                                                        aria-hidden="true"></i></span>
                                                            </button>
                                                        <?php endif; ?>

                                                    </div>

                                                <?php endif; ?>

                                            </td>

                                        </tr>

                                    </tbody>

                                </table>

                            </div>

                        </div>

                    </section>

                <?php endforeach; ?>
                <?php if ($can_edit_student || $can_edit_supervisor): ?>
                    <div class="progress-submit-actions">
                        <button type="button" id="progressSubmitButton" class="small-action-btn prime-action-button">
                            Submit Progress Report
                        </button>
                    </div>
                <?php endif; ?>

                <!-- SECTION I -->

                <section class="proposal-card section-f-form">

                    <div class="section-f-header">
                        Section I: Supervisor's Declaration
                        <span class="rubric-translation" lang="ms">SEKSYEN I : PENGESAHAN PENYELIA</span>
                    </div>

                    <div class="section-f-content">

                        <div class="section-f-declaration">

                            <p>
                                I hereby affirm that I have meticulously assessed
                                the thesis without prejudice and declare that
                                there is no conflict of interest concerning
                                the work conducted.
                                <span class="rubric-translation" lang="ms">Saya dengan ini mengesahkan bahawa saya telah menilai
                                    tesis ini dengan teliti tanpa sebarang prejudis dan mengesahkan bahawa saya tidak ada
                                    konflik berkepentingan berkaitan dengan kajian yang dijalankan.</span>
                            </p>

                        </div>

                        <div class="section-f-layout">

                            <div class="section-f-left">
    <div class="section-f-sign-box">
        <canvas id="sectionFSignaturePad" class="section-f-signature-pad progress-stamp-copy"
            aria-label="Copy of supervisor signature and official stamp"></canvas>
    </div>

    <p class="chair-stamp-caption">
        (SUPERVISOR'S NAME AND OFFICIAL STAMP)
        <span class="rubric-translation" lang="ms">(NAMA PENYELIA DAN COP RASMI)</span>
    </p>
</div>

                            <div class="section-f-right">

                                <?php
                                $final_results = [
                                    'Total Marks' =>
                                        'progressFinalSupervisorTotal',

                                    'Recommendation' =>
                                        'progressFinalRecommendation',

                                    'Academic Standing' =>
                                        'progressAcademicStanding'
                                ];
                                ?>
                                <?php
                                $final_result_translations = [
                                    'Total Marks' => 'Jumlah Markah',
                                    'Recommendation' => 'Syor',
                                    'Academic Standing' => 'Kedudukan Akademik'
                                ];
                                ?>

                                <?php foreach ($final_results as $label => $id): ?>

                                    <div class="section-f-result-row">

                                        <div class="section-f-result-label">

                                            <strong>
                                                <?= progressEscape($label) ?>
                                            </strong>

                                            <span class="rubric-translation" lang="ms">
                                                <?= progressEscape($final_result_translations[$label] ?? '') ?>
                                            </span>

                                        </div>

                                        <div class="section-f-result-value">
                                            <span<?= $can_view_supervisor
                                                ? ' id="' . progressEscape($id) . '"'
                                                : '' ?>>
                    <?= $id === 'progressFinalSupervisorTotal' ? '0' : '—' ?>
                                                </span>
                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                        </div>

                    </div>

                </section>

                <?php if ($progress_is_approved && $can_view_supervisor): ?>
                    <!-- Same layout as the Admin Approval panel on the Proposal Defense report. -->
                    <section class="admin-approval-panel progress-approval-panel">
                        <div class="admin-approval-heading">
                            <h2>Admin Approval</h2>
                            <span class="admin-approval-badge is-approved">Approved</span>
                        </div>

                        <dl class="admin-approval-details">
                            <dt>Student</dt>
                            <dd><?= progressEscape((string) ($student_data['student_name'] ?? '—')) ?></dd>

                            <dt>Semester</dt>
                            <dd><?= progressEscape((string) ($selectedSemester['label'] ?? '—')) ?></dd>

                            <dt>Reviewed By</dt>
                            <dd><?= progressEscape($progress_approved_by ?: '—') ?></dd>

                            <dt>Reviewed At</dt>
                            <dd><?= progressEscape(progressReviewedAtLabel($progress_approved_at, $progress_report_date)) ?></dd>
                        </dl>
                    </section>
                <?php endif; ?>

            <?php endif; // End Progress Report form ?>

        <?php endif; ?>

    </main>
    <div id="primeToast" class="prime-toast" role="status" aria-live="polite"></div>

    <script src="assets/searchable_dropdown.js?v=<?= filemtime(__DIR__ . '/assets/searchable_dropdown.js') ?>"></script>

    <script src="assets/assessment.js?v=<?= filemtime(__DIR__ . '/assets/assessment.js') ?>"></script>

    <script src="assets/progress_report_workflow.js?v=<?= filemtime(__DIR__ . '/assets/progress_report_workflow.js') ?>"
        defer></script>

</body>

</html>