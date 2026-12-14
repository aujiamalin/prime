<?php
// RESEARCH PERFORMANCE: STUDENT REPORT PAGE
// Shows marks, grade recommendations and academic standing by semester.
session_start();
include('db_conn.php');
include('db_data.php');
require_once __DIR__ . '/student_selector.php';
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
   STUDENT SELECTION FOR THE CURRENT USER
========================= */
$student_list = getStudentsByRole(
    $user_role,
    $session_id
);

$selected_student_id = resolveStudentRecordSelection(
    $student_list,
    $user_role,
    (string) $session_id
);
/* =========================
   SET UP ROWS FOR REGISTERED SEMESTERS
========================= */

$progress_semesters = [];

foreach (
    getRegisteredProgressSemesters($conn, (string) $selected_student_id)
    as $key => $label
) {
    $progress_semesters[$key] = [
        'label' => $label,
        'marks' => '',
        'recommendation' => '',
        'standing' => '',
    ];
}
if (
    $progress_semesters &&
    isset($student_list[$selected_student_id]) &&
    ($user_role !== 'student' || (string) $selected_student_id === (string) $session_id)
) {
    $schedule = getAssessmentScheduleConfig();
    $rubric = require __DIR__ . '/progress_rubric.php';
    $requiredCriteria = array_flip(array_column($rubric['criteria'], 'code'));
    // Load supervisor marks from approved Progress Reports, newest report first.
    $stmt = $conn->prepare(
        'SELECT r.report_id, r.academic_session, r.semester_number,
                m.criterion_code, m.supervisor_mark
         FROM progress_reports AS r
         INNER JOIN progress_report_marks AS m ON m.report_id = r.report_id
         WHERE r.student_id = ?
           AND r.approved_at IS NOT NULL
           AND m.supervisor_mark IS NOT NULL
         ORDER BY r.report_id DESC'
    );
    $stmt->bind_param('s', $selected_student_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $marksBySemester = [];

    while ($row = $result->fetch_assoc()) {
        $key = progressSemesterKey(
            $row['academic_session'],
            (int) $row['semester_number']
        );
        $code = $row['criterion_code'];

        if (isset($progress_semesters[$key], $requiredCriteria[$code])) {
            $marksBySemester[$key][$row['report_id']][$code] =
                (float) $row['supervisor_mark'];
        }
    }
    $stmt->close();

    foreach ($marksBySemester as $key => $reports) {
        $period = getGlobalAssessmentPeriod(
            $conn,
            $schedule['Progress Report']['supervisor'],
            false,
            $selected_student_id,
            $key
        );
        // Use the latest approved report and show the total only after the deadline and once all marks are present.
        $marks = reset($reports);

        if (
            getProposalPeriodStatus($period) !== 'closed' ||
            array_diff_key($requiredCriteria, $marks)
        ) {
            continue;
        }

        $total = array_sum($marks);

        $progress_semesters[$key]['marks'] = (string) $total;
        // Convert the total into a grade recommendation and academic standing.
        $progress_semesters[$key]['recommendation'] = match (true) {
            $total >= 84 => 'Pass With Distinction',
            $total >= 75 => 'Pass With Commendation',
            $total >= 70 => 'Pass With Merit',
            $total >= 65 => 'Good Pass',
            $total >= 60 => 'Pass',
            default => 'Fail',
        };
        $progress_semesters[$key]['standing'] = $total >= 65 ? 'KB'
            : ($total >= 60 ? 'KS' : 'KG');
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System - Research Performance Report</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet" href="assets/performance.css?v=<?= filemtime(__DIR__ . '/assets/performance.css') ?>">
    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">
</head>

<body>

    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace performance-workspace research-performance-workspace">

        <h1 class="report-title">Research Performance Report</h1>

        <?php
        renderStudentRecordSelector(
            $student_list,
            $selected_student_id,
            $user_role
        );
        ?>

        <section class="performance-table-wrapper">

            <table class="performance-table">
                <thead>
                    <tr>
                        <th colspan="3" class="performance-table-title">
                            PROGRESS PERFORMANCE REPORT
                        </th>
                    </tr>
                </thead>

                <tbody>
                    <?php
                    $display_semesters = $progress_semesters ?: [
                        'placeholder' => [
                            'label' => '—',
                            'marks' => '',
                            'recommendation' => '',
                            'standing' => '',
                        ],
                    ];
                    ?>

                    <?php foreach ($display_semesters as $sem_key => $sem_data): ?>
                        <tr>
                            <td class="performance-label-cell">Semester / Session</td>
                            <td class="performance-colon-cell">:</td>
                            <td><?= htmlspecialchars($sem_data['label']) ?></td>
                        </tr>

                        <tr>
                            <td class="performance-label-cell">Marks</td>
                            <td class="performance-colon-cell">:</td>
                            <td class="performance-mark" id="marks_<?= htmlspecialchars($sem_key) ?>">
                                <?= htmlspecialchars($sem_data['marks'] === '' ? '—' : $sem_data['marks']) ?>
                            </td>
                        </tr>

                        <tr>
                            <td class="performance-label-cell">Grade Recommendation</td>
                            <td class="performance-colon-cell">:</td>
                            <td id="recommendation_<?= htmlspecialchars($sem_key) ?>">
                                <?= htmlspecialchars($sem_data['recommendation'] === '' ? '—' : $sem_data['recommendation']) ?>
                            </td>
                        </tr>

                        <tr>
                            <td class="performance-label-cell">Academic Standing</td>
                            <td class="performance-colon-cell">:</td>
                            <td id="standing_<?= htmlspecialchars($sem_key) ?>">
                                <?= htmlspecialchars($sem_data['standing'] === '' ? '—' : $sem_data['standing']) ?>
                            </td>
                        </tr>

                        <?php if ($sem_key !== array_key_last($display_semesters)): ?>
                            <tr class="performance-gap-row">
                                <td colspan="3"></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>

        </section>

    </main>

    <script src="assets/searchable_dropdown.js?v=<?= filemtime(__DIR__ . '/assets/searchable_dropdown.js') ?>"></script>

</body>

</html>