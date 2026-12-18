<?php
// GRADUATION REQUIREMENTS: STUDENT STATUS AND EVIDENCE
session_start();

if (($_SESSION['user_logged_in'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';
require_once __DIR__ . '/student_selector.php';
require_once __DIR__ . '/assessment_period.php';

$user_role = (string) ($_SESSION['user_role'] ?? '');
$session_name = (string) ($_SESSION['user_name'] ?? '');
$session_id = (string) ($_SESSION['user_id'] ?? '');
$is_student = $user_role === 'student';
$sidebar_name = strtoupper($session_name);
$sidebar_id = $user_role === 'examiner' && strtoupper(substr($session_id, 0, 2)) === 'EX'
    ? 'EXAMINER'
    : strtoupper($session_id);

$student_list = getStudentsByRole($user_role, $session_id);
$selected_student_id = resolveStudentRecordSelection($student_list, $user_role, $session_id);
$selectedStudent = $student_list[$selected_student_id] ?? null;

function graduationEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
// Set the default display values for each graduation requirement.
$requirements = [
    'research' => [
        'title' => 'Research Methodology',
        'fields' => ['Semester / Session' => '—', 'Verdict' => '—'],
        'passed' => false,
    ],
    'english' => [
        'title' => 'English Competency',
        'fields' => [
            'English Competency Test' => '—',
            'Competency Score' => '—',
            'Verdict' => '—',
            'Date' => '—',
        ],
        'passed' => false,
    ],
    'publication' => [
        'title' => 'Publication',
        'fields' => [
            'Publisher' => '—',
            'DOI Number' => '—',
            'Publication Rank' => '—',
        ],
        'passed' => false,
    ],
];

if ($selectedStudent) {
    $stmt = $conn->prepare(
        "SELECT semester_number, academic_session, research_methodology_verdict
         FROM student_semester_registrations
         WHERE student_id = ? AND research_methodology_verdict IS NOT NULL
         ORDER BY (research_methodology_verdict = 'PASS') DESC,
                  academic_session DESC, semester_number DESC, registration_id DESC
         LIMIT 1"
    );
    $stmt->bind_param('s', $selected_student_id);
    $stmt->execute();
    $stmt->bind_result($semesterNumber, $academicSession, $verdict);
    if ($stmt->fetch()) {
        $romanSemesters = [1 => 'I', 2 => 'II', 3 => 'III'];
        $semesterLabel = $romanSemesters[(int) $semesterNumber] ?? $semesterNumber;
        $requirements['research']['fields']['Semester / Session'] =
            "Semester {$semesterLabel} Session {$academicSession}";
        $requirements['research']['fields']['Verdict'] = $verdict;
        $requirements['research']['passed'] = $verdict === 'PASS';
    }
    $stmt->close();
    // Use the Progress Report rubric to interpret English and publication results.
    $rubric = require __DIR__ . '/progress_rubric.php';
    $schedule = getAssessmentScheduleConfig();
    $registeredSemesters = getRegisteredProgressSemesters($conn, $selected_student_id);
    $completedChoices = ['E' => [0, 1, 2], 'F' => [0]];
    $sections = ['E' => 'english', 'F' => 'publication'];
    $selectedResults = [];
    $closedSemesters = [];
    $passedPdfSemesters = [
        'english' => [],
        'publication' => []
    ];

    $stmt = $conn->prepare(
        "SELECT r.academic_session, r.semester_number, m.criterion_code, m.supervisor_choice
         FROM progress_reports AS r
         INNER JOIN progress_report_marks AS m ON m.report_id = r.report_id
         WHERE r.student_id = ?
           AND r.approved_at IS NOT NULL
           AND m.criterion_code IN ('E', 'F')
           AND m.supervisor_choice IS NOT NULL
         ORDER BY r.academic_session DESC, r.semester_number DESC, r.report_id DESC"
    );
    $stmt->bind_param('s', $selected_student_id);
    $stmt->execute();
    $results = $stmt->get_result();
    while ($row = $results->fetch_assoc()) {
        $code = $row['criterion_code'];
        $section = $sections[$code];
        $choice = (int) $row['supervisor_choice'];
        $label = $rubric['types'][$section]['rows'][$choice]['label'] ?? null;
        if ($label === null) {
            continue;
        }

        $semesterKey = progressSemesterKey($row['academic_session'], (int) $row['semester_number']);
        if (!isset($registeredSemesters[$semesterKey])) {
            continue;
        }
        if (!array_key_exists($semesterKey, $closedSemesters)) {
            $period = getGlobalAssessmentPeriod(
                $conn,
                $schedule['Progress Report']['supervisor'],
                false,
                $selected_student_id,
                $semesterKey
            );
            $closedSemesters[$semesterKey] = getProposalPeriodStatus($period) === 'closed';
        }
        $passed = in_array($choice, $completedChoices[$code], true);

        if ($passed && $closedSemesters[$semesterKey]) {
            $passedPdfSemesters[$section][$semesterKey] = true;
        }
        if (!$closedSemesters[$semesterKey] || (isset($selectedResults[$section]) && !$passed)) {
            continue;
        }

        if (!empty($selectedResults[$section]['passed'])) {
            continue;
        }

        $selectedResults[$section] = [
            'label' => $label,
            'passed' => $passed,
            'code' => $code,
            'semester_key' => $semesterKey,
        ];
    }
    $stmt->close();
    // Load saved English and publication details by semester.
    $graduationDetails = [];

    $detailsStmt = $conn->prepare(
        'SELECT academic_session, semester_number,
            english_test, english_score, english_test_date,
            publication_publisher, publication_doi, publication_rank
        FROM student_semester_registrations
        WHERE student_id = ?
        ORDER BY academic_session DESC, semester_number DESC'
    );

    $detailsStmt->bind_param('s', $selected_student_id);
    $detailsStmt->execute();
    $detailsResult = $detailsStmt->get_result();

    while ($detailsRow = $detailsResult->fetch_assoc()) {
        $key = progressSemesterKey(
            $detailsRow['academic_session'],
            (int) $detailsRow['semester_number']
        );

        $graduationDetails[$key] = $detailsRow;
    }

    $detailsStmt->close();

    foreach ($selectedResults as $section => $result) {
        $requirements[$section]['passed'] = $result['passed'];

        // Like Publication, English details appear only for a passing result; otherwise every field stays "—".
        if (!$result['passed']) {
            continue;
        }

        if ($section === 'english') {
            $requirements[$section]['fields']['Verdict'] = 'PASS';
        }

        $details = $graduationDetails[$result['semester_key']] ?? [];

        $detailFields = $section === 'english'
            ? ['english_test', 'english_score', 'english_test_date']
            : ['publication_publisher', 'publication_doi', 'publication_rank'];

        $hasDetails = static function (array $record) use ($detailFields): bool {
            foreach ($detailFields as $field) {
                if (trim((string) ($record[$field] ?? '')) !== '') {
                    return true;
                }
            }

            return false;
        };

        if (!$hasDetails($details)) {
            foreach ($graduationDetails as $candidateDetails) {
                if ($hasDetails($candidateDetails)) {
                    $details = $candidateDetails;
                    break;
                }
            }
        }

        if ($section === 'english') {
            $requirements[$section]['fields']['English Competency Test'] =
                trim((string) ($details['english_test'] ?? '')) ?: '—';

            $score = trim((string) ($details['english_score'] ?? ''));

            $requirements[$section]['fields']['Competency Score'] =
                $score !== '' ? $score : '—';

            $testDate = $details['english_test_date'] ?? null;

            $requirements[$section]['fields']['Date'] =
                $testDate && $testDate !== '0000-00-00'
                ? date('d/m/Y', strtotime($testDate))
                : '—';
        } else {
            $requirements[$section]['fields']['Publisher'] =
                trim((string) ($details['publication_publisher'] ?? '')) ?: '—';

            $requirements[$section]['fields']['DOI Number'] =
                trim((string) ($details['publication_doi'] ?? '')) ?: '—';

            $requirements[$section]['fields']['Publication Rank'] =
                trim((string) ($details['publication_rank'] ?? '')) ?: '—';
        }
    }

    if (
        in_array(
            $user_role,
            ['student', 'supervisor', 'chair', 'chairperson', 'admin'],
            true
        )
        && (!$is_student || $selected_student_id === $session_id)
    ) {

        // getRegisteredProgressSemesters() returns newest semesters first.
        $pdfSemesters = array_keys($registeredSemesters);

        if (!$is_student) {
            $stmt = $conn->prepare(
                'SELECT academic_session, semester_number, student_submitted_at
             FROM progress_reports
             WHERE student_id = ? AND approved_at IS NOT NULL'
            );
            $stmt->bind_param('s', $selected_student_id);
            $stmt->execute();
            $approvedReports = $stmt->get_result();
            $approvedKeys = [];

            while ($row = $approvedReports->fetch_assoc()) {
                if ($user_role === 'supervisor' && empty($row['student_submitted_at'])) {
                    continue;
                }

                $key = progressSemesterKey(
                    $row['academic_session'],
                    (int) $row['semester_number']
                );
                $approvedKeys[$key] = true;
            }
            $stmt->close();

            $pdfSemesters = array_values(array_filter(
                $pdfSemesters,
                static function (string $key) use ($approvedKeys, $conn, $schedule, $selected_student_id): bool {
                    if (!isset($approvedKeys[$key])) {
                        return false;
                    }

                    $period = getGlobalAssessmentPeriod(
                        $conn,
                        $schedule['Progress Report']['supervisor'],
                        false,
                        $selected_student_id,
                        $key
                    );

                    return getProposalPeriodStatus($period) === 'closed';
                }
            ));
        }
        // Look up saved evidence files and open them through the attachment endpoint.
        $storage = dirname(__DIR__, 2) . '/prime_private_uploads/progress/';

        foreach ($sections as $code => $section) {
            $result = $selectedResults[$section] ?? null;

            if (!$result || !$result['passed']) {
                continue;
            }

            $candidateSemesters = array_values(array_unique(array_merge(
                [$result['semester_key']],
                array_keys($passedPdfSemesters[$section])
            )));

            $candidateSemesters = array_values(array_filter(
                $candidateSemesters,
                static function ($key) use ($pdfSemesters) {
                    return in_array($key, $pdfSemesters, true);
                }
            ));

            foreach ($candidateSemesters as $key) {
                $hash = hash('sha256', json_encode([
                    $selected_student_id,
                    $key,
                    $code,
                    'student',
                ]));
                $path = $storage . $hash . '.pdf';

                if (!is_file($path) || !is_readable($path)) {
                    continue;
                }

                $requirements[$section]['file'] =
                    'assessment_attachment.php?' . http_build_query([
                        'assessment' => 'progress',
                        'student_id' => $selected_student_id,
                        'semester_key' => $key,
                        'criterion_code' => $code,
                    ]);
                break;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PRIME System - Graduation Requirements</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet"
        href="assets/student_selector.css?v=<?= filemtime(__DIR__ . '/assets/student_selector.css') ?>">
    <link rel="stylesheet"
        href="assets/research_progress.css?v=<?= filemtime(__DIR__ . '/assets/research_progress.css') ?>">
    <link rel="stylesheet"
        href="assets/graduation_requirements.css?v=<?= filemtime(__DIR__ . '/assets/graduation_requirements.css') ?>">
</head>

<body>
    <?php require __DIR__ . '/sidebar.php'; ?>

    <main class="main-workspace performance-workspace graduation-workspace">
        <h1 class="performance-title">Graduation Requirements</h1>
        <?php renderStudentRecordSelector($student_list, $selected_student_id, $user_role); ?>

        <?php if ($selectedStudent): ?>

            <div class="assessment-timeline graduation-timeline" aria-label="Requirement status">
                <?php foreach ($requirements as $requirement): ?>
                    <div class="stage-item<?= $requirement['passed'] ? ' is-passed' : '' ?>">
                        <div class="stage-circle<?= $requirement['passed'] ? ' is-passed' : '' ?>">
                            <i class="fa-solid <?= $requirement['passed'] ? 'fa-check' : 'fa-xmark' ?>" aria-hidden="true"></i>
                        </div>
                        <div class="stage-label"><?= graduationEscape($requirement['title']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="stage-navigation graduation-navigation-space" aria-hidden="true"></div>

            <div class="graduation-sections">
                <?php foreach ($requirements as $key => $requirement): ?>
                    <section class="graduation-card" aria-labelledby="heading-<?= graduationEscape($key) ?>">
                        <header class="graduation-card-header">
                            <h2 id="heading-<?= graduationEscape($key) ?>"><?= graduationEscape($requirement['title']) ?></h2>

                            <?php if ($key !== 'research' && !empty($requirement['file'])): ?>
                                <div class="graduation-file-actions">
                                    <a class="view-file-link" href="<?= graduationEscape($requirement['file']) ?>" target="_blank"
                                        rel="noopener">
                                        <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                        View File
                                    </a>
                                </div>
                            <?php endif; ?>
                        </header>

                        <dl class="graduation-details">
                            <?php foreach ($requirement['fields'] as $label => $value): ?>
                                <div class="graduation-detail-row">
                                    <dt><?= graduationEscape($label) ?></dt>
                                    <dd><?= graduationEscape($value) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>

                        <?php if ($key !== 'research' && !isset($requirement['file'])): ?>
                            <footer class="graduation-card-footer">
                                <span class="graduation-file-note">No file available.</span>
                            </footer>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="graduation-empty">No student available.</p>
        <?php endif; ?>
    </main>

    <script src="assets/searchable_dropdown.js?v=<?= filemtime(__DIR__ . '/assets/searchable_dropdown.js') ?>"></script>
</body>

</html>