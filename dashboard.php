<?php
// Student Information page. Shows the selected student and assessment reminders.
session_start();
include('db_conn.php');
include('db_data.php');
require_once __DIR__ . '/student_selector.php';

// Redirect visitors who have not signed in.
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

// Load the students available to the signed-in user.
$student_list = getStudentsByRole($user_role, $session_id);

$selected_student_id = resolveStudentRecordSelection(
    $student_list,
    $user_role,
    (string) $session_id
);

// Set display defaults in case no student record is found.
$student_data = getStudentById($selected_student_id);

// Default value kalau tiada student
$student_name = "NO STUDENT FOUND";
$student_id = "-";
$faculty = "-";
$programme = "-";
$prog_code = "-";
$level = "-";
$research_title = "-";
$supervisor = "-";
$current_semester = "-";
$student_session = "-";
$email_address = "-";
$contact_number = "-";

if ($student_data) {
    $student_name = $student_data['student_name'] ?? "STUDENT";
    $student_id = $student_data['student_id'] ?? "-";
    $faculty = $student_data['faculty'] ?? "-";
    $programme = $student_data['academic_programme'] ?? "-";
    $prog_code = $student_data['programme_code'] ?? "-";
    $level = $student_data['level_of_study'] ?? "-";
    $research_title = $student_data['research_title'] ?? "-";
    $supervisor = $student_data['supervisor_name'] ?? ($student_data['supervisor_id'] ?? "-");
    $current_semester = $student_data['current_semester'] ?? "-";
    $student_session = $student_data['session'] ?? "-";
    $email_address = $student_data['email_address'] ?? "-";
    $contact_number = $student_data['contact_number'] ?? "-";
}
// Show upcoming assessment deadlines once after sign-in.
$assessmentReminders = [];
$showReminder = !empty($_SESSION['show_assessment_reminder']);
unset($_SESSION['show_assessment_reminder']);

if (
    $showReminder &&
    in_array($user_role, ['student', 'supervisor', 'examiner', 'chairperson'], true)
) {
    try {
        require_once __DIR__ . '/assessment_period.php';

        $timezone = new DateTimeZone('Asia/Kuala_Lumpur');
        $now = new DateTimeImmutable('now', $timezone);
        $schedule = getAssessmentScheduleConfig();

        $isProgressRole = in_array($user_role, ['student', 'supervisor'], true);
        $assessmentName = $isProgressRole ? 'Progress Report' : 'Proposal Defense';
        $semester = $isProgressRole ? getCurrentAcademicSemester($conn) : null;
        $semesterKey = $semester['key'] ?? '';

        $candidates = $user_role === 'examiner'
            ? getStudentsByRole($user_role, $session_id, 'Proposal Defense')
            : $student_list;

        if (!$isProgressRole || $semesterKey !== '') {
            foreach ($candidates as $candidateId => $candidate) {
                $candidateId = (string) $candidateId;
                $period = getGlobalAssessmentPeriod(
                    $conn,
                    $schedule[$assessmentName][$user_role],
                    false,
                    $candidateId,
                    $semesterKey
                );

                if (getProposalPeriodStatus($period) !== 'open') {
                    continue;
                }

                $deadline = new DateTimeImmutable($period['closes_at'], $timezone);
                $seconds = $deadline->getTimestamp() - $now->getTimestamp();

                if ($seconds <= 0 || $seconds >= 10 * 86400) {
                    continue;
                }

                $url = $isProgressRole
                    ? 'progress_report.php?' . http_build_query([
                        'student_id' => $candidateId,
                        'semester_key' => $semesterKey,
                    ])
                    : 'assessment.php?' . http_build_query([
                        'type' => 'proposal',
                        'student_id' => $candidateId,
                    ]);

                // Date-only schedules close at 00:00 of the next day; show the last open day.
                $dueDay = $deadline->format('H:i:s') === '00:00:00'
                    ? $deadline->modify('-1 day')
                    : $deadline;

                $assessmentReminders[] = [
                    'assessment' => $assessmentName,
                    'student' => (string) ($candidate['student_name'] ?? $candidateId),
                    'student_id' => $candidateId,
                    'due' => $dueDay->format('d M Y'),
                    'seconds' => $seconds,
                    'days' => (int) floor($seconds / 86400),
                    'url' => $url,
                ];
            }

            // Most urgent first.
            usort($assessmentReminders, static fn($a, $b) => $a['seconds'] <=> $b['seconds']);
        }
    } catch (Throwable $error) {
        error_log('PRIME assessment reminder: ' . $error->getMessage());
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System - Student Information</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">

    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">
</head>

<body>

    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace student-info-workspace">

        <h1 class="student-info-title">Student Information</h1>

        <?php
        renderStudentRecordSelector(
            $student_list,
            $selected_student_id,
            $user_role
        );
        ?>

        <div class="profile-display-card student-info-card">

            <div class="large-avatar-frame">
                <img src="images/user_profile.png" alt="" class="large-avatar">
            </div>

            <div class="details-table-grid">

                <div class="field-label">Name</div>
                <div class="field-separator">:</div>
                <div class="field-value"><?php echo htmlspecialchars(strtoupper($student_name)); ?></div>

                <div class="field-label">Student ID</div>
                <div class="field-separator">:</div>
                <div class="field-value"><?php echo htmlspecialchars(strtoupper($student_id)); ?></div>

                <div class="field-label">Faculty</div>
                <div class="field-separator">:</div>
                <div class="field-value"><?php echo htmlspecialchars($faculty); ?></div>

                <div class="field-label">Academic Programme</div>
                <div class="field-separator">:</div>
                <div class="field-value"><?php echo htmlspecialchars($programme); ?></div>

                <div class="field-label">Programme Code</div>
                <div class="field-separator">:</div>
                <div class="field-value"><?php echo htmlspecialchars(strtoupper($prog_code)); ?></div>

                <div class="field-label">Level of Study</div>
                <div class="field-separator">:</div>
                <div class="field-value"><?php echo htmlspecialchars($level); ?></div>

            </div>

        </div>
    </main>
    <?php if ($assessmentReminders): ?>
        <?php
        $reminderCount = count($assessmentReminders);
        $reminderIsStudent = $user_role === 'student';
        ?>
        <dialog id="assessmentReminder" aria-labelledby="assessmentReminderTitle">
            <div class="reminder-header">
                <span class="reminder-header-icon" aria-hidden="true">
                    <i class="fa-solid fa-bell"></i>
                </span>
                <div>
                    <h2 id="assessmentReminderTitle">Assessment Reminder</h2>
                    <p class="reminder-subtitle">
                        <?= $reminderIsStudent
                            ? 'Please complete and submit your assessment before the deadline.'
                            : $reminderCount . ($reminderCount === 1 ? ' student needs' : ' students need')
                            . ' your assessment before the deadline.' ?>
                    </p>
                </div>

                <form method="dialog" class="reminder-close-form">
                    <button type="submit" class="reminder-close-icon" aria-label="Close reminder" autofocus>
                        &times;
                    </button>
                </form>
            </div>

            <ul class="reminder-list">
                <?php foreach ($assessmentReminders as $reminder): ?>
                    <?php
                    $reminderName = htmlspecialchars($reminder['student'], ENT_QUOTES, 'UTF-8');
                    $reminderAssessment = htmlspecialchars($reminder['assessment'], ENT_QUOTES, 'UTF-8');
                    $reminderLeft = $reminder['days'] === 0
                        ? 'Due today'
                        : $reminder['days'] . ($reminder['days'] === 1 ? ' day left' : ' days left');
                    ?>
                    <li class="reminder-item<?= $reminder['days'] <= 2 ? ' is-urgent' : '' ?>">
                        <div class="reminder-item-top">
                            <div class="reminder-student">
                                <span class="reminder-student-name"><?= $reminderName ?></span>
                                <span class="reminder-meta">
                                    <?= htmlspecialchars($reminder['student_id'], ENT_QUOTES, 'UTF-8') ?>
                                    · <?= $reminderAssessment ?>
                                    · Due <?= htmlspecialchars($reminder['due'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                            <span class="reminder-badge"><?= $reminderLeft ?></span>
                        </div>

                        <a class="reminder-action" href="<?= htmlspecialchars($reminder['url'], ENT_QUOTES, 'UTF-8') ?>">
                            <?php if ($reminderIsStudent): ?>
                                Open <?= $reminderAssessment ?>
                            <?php else: ?>
                                Assess <?= $reminderName ?>
                            <?php endif; ?>
                            <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </dialog>

        <script>
            document.getElementById('assessmentReminder').showModal();
        </script>
    <?php endif; ?>

    <script src="assets/searchable_dropdown.js?v=<?= filemtime(__DIR__ . '/assets/searchable_dropdown.js') ?>"></script>

</body>

</html>