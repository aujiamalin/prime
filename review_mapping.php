<?php
// REVIEW AND MAPPING: ADMIN PAGE
// Lists pending reviews and displays student outcome mappings.
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');

if (empty($_SESSION['user_logged_in'])) {
    header('Location: index.php');
    exit;
}

$userRole = (string) ($_SESSION['user_role'] ?? '');

if ($userRole !== 'admin') {
    http_response_code(403);
    exit('Access denied. Admin only.');
}

function reportEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function reportInput(string $key): string
{
    return isset($_GET[$key]) && is_string($_GET[$key])
        ? trim($_GET[$key])
        : '';
}

function reportFetch(
    mysqli $conn,
    string $sql,
    array $params = []
): array {
    $stmt = $conn->prepare($sql);

    if ($params) {
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

// Use the published Proposal Defense mapping when saved mappings are incomplete and criterion weights match.
function reportPublishedProposalMapping(array $rows): array
{
    $rubric = [
        'A' => [1, 'Proposed Research Title', ['CLO' => [['key' => 'knowledge & understanding', 'label' => 'Knowledge & Understanding']], 'LOD' => [['key' => '1', 'label' => 'Knowledge & Understanding (LOD 1)']], 'SC' => [['key' => 'systems thinking competency', 'label' => 'Systems Thinking Competency']]]],
        'B' => [2, 'Executive Summary', ['CLO' => [['key' => 'cognitive skills', 'label' => 'Cognitive Skills']], 'LOD' => [['key' => '2', 'label' => 'Cognitive Skills / Problem Solving (LOD 2)']], 'SC' => [['key' => 'integrated problem-solving competency', 'label' => 'Integrated Problem-Solving Competency']]]],
        'C' => [2, 'Problem Statement & Significance of Study', ['CLO' => [['key' => 'cognitive skills', 'label' => 'Cognitive Skills']], 'LOD' => [['key' => '2', 'label' => 'Cognitive Skills / Problem Solving (LOD 2)']], 'SC' => [['key' => 'critical thinking competency', 'label' => 'Critical Thinking Competency']]]],
        'D' => [2, 'Objective of Study', ['CLO' => [['key' => 'knowledge & understanding', 'label' => 'Knowledge & Understanding']], 'LOD' => [['key' => '1', 'label' => 'Knowledge & Understanding (LOD 1)']], 'SC' => [['key' => 'strategic competency', 'label' => 'Strategic Competency']]]],
        'E' => [1, 'Literature Review', ['CLO' => [['key' => 'functional work skills', 'label' => 'Functional Work Skills']], 'LOD' => [['key' => '6', 'label' => 'Digital Skills (LOD 6)']], 'SC' => [['key' => 'normative competency', 'label' => 'Normative Competency']]]],
        'F' => [2, 'Methodology', ['CLO' => [['key' => 'functional work skills', 'label' => 'Functional Work Skills']], 'LOD' => [['key' => '3', 'label' => 'Practical Skills (LOD 3)']], 'SC' => [['key' => 'integrated problem-solving competency', 'label' => 'Integrated Problem-Solving Competency']]]],
        'G' => [2, 'Preliminary Results / Expected Outcome', ['CLO' => [['key' => 'functional work skills', 'label' => 'Functional Work Skills']], 'LOD' => [['key' => '6', 'label' => 'Digital Skills (LOD 6)'], ['key' => '7', 'label' => 'Numeracy Skills (LOD 7)']], 'SC' => [['key' => 'systems thinking competency', 'label' => 'Systems Thinking Competency'], ['key' => 'anticipatory competency (future thinking)', 'label' => 'Anticipatory Competency (Future Thinking)']]]],
        'H' => [2, 'Method Reliability, Validity and Ethics', ['CLO' => [['key' => 'ethics and professionalism', 'label' => 'Ethics And Professionalism']], 'LOD' => [['key' => '11', 'label' => 'Ethics And Professionalism (LOD 11)']], 'SC' => [['key' => 'normative competency', 'label' => 'Normative Competency']], 'VBE' => [['key' => 'professional integrity and ethical reasoning', 'label' => 'Professional Integrity And Ethical Reasoning']]]],
        'I' => [2, 'Organization of Ideas', ['CLO' => [['key' => 'personal skills', 'label' => 'Personal Skills']], 'LOD' => [['key' => '6', 'label' => 'Digital Skills (LOD 6)'], ['key' => '9', 'label' => 'Personal Skills (LOD 9)']], 'SC' => [['key' => 'self-awareness competency', 'label' => 'Self-Awareness Competency']]]],
        'J' => [1, 'Language and Writing Style', ['CLO' => [['key' => 'functional work skills', 'label' => 'Functional Work Skills']], 'LOD' => [['key' => '5', 'label' => 'Communication Skills (LOD 5)']]]],
        'K' => [1, 'References and Citation', ['CLO' => [['key' => 'knowledge & understanding', 'label' => 'Knowledge & Understanding'], ['key' => 'ethics and professionalism', 'label' => 'Ethics And Professionalism']], 'LOD' => [['key' => '1', 'label' => 'Knowledge & Understanding (LOD 1)'], ['key' => '11', 'label' => 'Ethics And Professionalism (LOD 11)']], 'VBE' => [['key' => 'ethical reasoning', 'label' => 'Ethical Reasoning']]]],
        'L' => [1, 'Oral Presentation Skills', ['CLO' => [['key' => 'functional work skills', 'label' => 'Functional Work Skills']], 'LOD' => [['key' => '4', 'label' => 'Interpersonal Skills (LOD 4)']], 'SC' => [['key' => 'collaboration competency', 'label' => 'Collaboration Competency']], 'VBE' => [['key' => 'professional integrity and ethical reasoning', 'label' => 'Professional Integrity And Ethical Reasoning']]]],
        'M' => [1, 'Deliberative Oral Evaluation', ['CLO' => [['key' => 'functional work skills', 'label' => 'Functional Work Skills']], 'LOD' => [['key' => '8', 'label' => 'Leadership, Autonomy And Responsibility (LOD 8)']], 'SC' => [['key' => 'self-awareness competency', 'label' => 'Self-Awareness Competency']], 'VBE' => [['key' => 'professional integrity and ethical reasoning', 'label' => 'Professional Integrity And Ethical Reasoning']]]],
    ];
    $forms = [];
    foreach ($rows as $row) {
        if ($row['criterion_code'] !== null) {
            $forms[$row['assessment_id']][$row['criterion_code']] = $row;
        }
    }
    if (!$forms) {
        return [];
    }
    foreach ($forms as $marks) {
        if (count($marks) !== count($rubric)) {
            return [];
        }
        foreach ($rubric as $code => [$weight]) {
            if (!isset($marks[$code]) || (float) $marks[$code]['weightage'] !== (float) $weight) {
                return [];
            }
        }
    }
    return $rubric;
}
// Build outcome results from saved Proposal Defense marks and mappings.
function reportBuildAnalysis(array $rows, array $publishedMapping = []): array
{
    $assessments = [];
    foreach ($rows as $row) {
        $id = (string) $row['assessment_id'];
        $assessments[$id]['owner'] = $row;
        if ($row['criterion_code'] !== null)
            $assessments[$id]['marks'][] = $row;
    }
    $samples = [];
    $missing = 0;
    $invalid = 0;
    foreach ($assessments as $assessment) {
        $owner = $assessment['owner'];
        $marks = $assessment['marks'] ?? [];
        $criteria = [];
        $outcomes = [];
        $shape = [];
        $allMapped = count($marks) > 0;
        $valid = count($marks) > 0;
        $total = 0;
        $maximumTotal = 0;
        foreach ($marks as $mark) {
            $code = (string) $mark['criterion_code'];
            $weight = (float) $mark['weightage'];
            $value = $mark['component_mark'];
            if (
                isset($criteria[$code]) || $weight <= 0 || !is_numeric($value) ||
                !in_array((string) $mark['rating'], ['1', '2', '3', '4', '5'], true) ||
                abs((float) $value - (int) $mark['rating'] * $weight) > 0.011
            ) {
                $valid = false;
                break;
            }
            $snapshot = json_decode((string) ($mark['criterion_snapshot'] ?? ''), true);
            if (isset($publishedMapping[$code])) {
                [$rubricWeight, $rubricTitle, $mappings] = $publishedMapping[$code];
                $snapshot = [
                    'schema_version' => 1,
                    'assessment_type' => 'proposal',
                    'criterion_code' => $code,
                    'title' => $rubricTitle,
                    'maximum_mark' => 5 * $rubricWeight,
                    'mappings' => $mappings,
                ];
            }
            $hasSnapshot = is_array($snapshot) &&
                ($snapshot['schema_version'] ?? null) === 1 &&
                ($snapshot['assessment_type'] ?? '') === 'proposal' &&
                ($snapshot['criterion_code'] ?? '') === $code &&
                isset($snapshot['mappings']) && is_array($snapshot['mappings']) &&
                isset($snapshot['maximum_mark']) && is_numeric($snapshot['maximum_mark']) &&
                abs((float) $snapshot['maximum_mark'] - 5 * $weight) < 0.011;
            $maximum = 5 * $weight;
            $maximumTotal += $maximum;
            $title = $hasSnapshot ? (string) ($snapshot['title'] ?? $code) : 'Criterion ' . $code;
            $criteria[$code] = [
                'label' => $code . ' — ' . $title,
                'percent' => (float) $value / $maximum * 100
            ];
            $total += (float) $value;
            $shape[$code] = [
                $weight,
                $hasSnapshot ? $snapshot['title'] ?? '' : '',
                $hasSnapshot ? $snapshot['rubric_category'] ?? '' : '',
                $hasSnapshot ? $snapshot['mappings'] : null
            ];
            if (!$hasSnapshot) {
                $allMapped = false;
                continue;
            }
            foreach ($snapshot['mappings'] as $category => $entries) {
                if (!is_array($entries)) {
                    $allMapped = false;
                    continue;
                }
                $seen = [];
                foreach ($entries as $entry) {
                    if (
                        !is_array($entry) || !is_string($entry['key'] ?? null) ||
                        !is_string($entry['label'] ?? null) || trim($entry['key']) === ''
                    ) {
                        $allMapped = false;
                        continue;
                    }
                    $key = $entry['key'];
                    if (isset($seen[$key]))
                        continue;
                    $seen[$key] = true;
                    if (!isset($outcomes[$category][$key])) {
                        $outcomes[$category][$key] = ['label' => $entry['label'], 'earned' => 0, 'maximum' => 0];
                    }
                    $outcomes[$category][$key]['earned'] += (float) $value;
                    $outcomes[$category][$key]['maximum'] += $maximum;
                }
            }
        }
        // Incomplete or inconsistent finalized data must not appear as a complete result.
        if (
            !$valid || abs($maximumTotal - 100) > 0.011 || !is_numeric($owner['grand_total']) ||
            abs($total - (float) $owner['grand_total']) > 0.011
        ) {
            $invalid++;
            continue;
        }
        if (!$allMapped)
            $missing++;
        ksort($shape);
        $fingerprint = hash('sha256', json_encode($shape));
        $categoryLabel = $publishedMapping ? 'Published Proposal Defense rubric mapping'
            : ($allMapped ? 'Saved rubric mapping' : 'Legacy marks — mapping unavailable');
        $groups = ['Criteria' => $criteria];
        if ($allMapped) {
            foreach ($outcomes as $category => $entries) {
                foreach ($entries as $key => $entry) {
                    $groups[$category][$key] = [
                        'label' => $entry['label'],
                        'percent' => $entry['earned'] / $entry['maximum'] * 100
                    ];
                }
            }
        }
        $samples[] = [
            'student_id' => $owner['student_id'],
            'fingerprint' => $fingerprint,
            'label' => $categoryLabel,
            'faculty' => $owner['faculty'],
            'groups' => $groups
        ];
    }
    // Average examiners within each student first, then average students equally.
    $perStudent = [];
    $cohorts = [];
    foreach ($samples as $sample) {
        $cohort = $sample['faculty'] . '|' . $sample['fingerprint'];
        $cohorts[$cohort]['label'] = $sample['faculty'];
        $cohorts[$cohort]['students'][$sample['student_id']] = true;
        foreach ($sample['groups'] as $category => $entries) {
            foreach ($entries as $key => $entry) {
                $bucket = &$perStudent[$cohort][$category][$key][$sample['student_id']];
                if (!$bucket)
                    $bucket = ['sum' => 0, 'count' => 0, 'label' => $entry['label']];
                $bucket['sum'] += $entry['percent'];
                $bucket['count']++;
                unset($bucket);
            }
        }
    }
    foreach ($perStudent as $cohort => $categories) {
        foreach ($categories as $category => $entries) {
            foreach ($entries as $key => $students) {
                $sum = 0;
                foreach ($students as $student)
                    $sum += $student['sum'] / $student['count'];
                $cohorts[$cohort]['groups'][$category][$key] = [
                    'label' => reset($students)['label'],
                    'percent' => $sum / count($students),
                    'students' => count($students)
                ];
            }
        }
    }
    return [
        'cohorts' => $cohorts,
        'missing' => $missing,
        'invalid' => $invalid,
        'included' => count($samples),
        'finalized' => count($assessments)
    ];
}
// Calculate CLO, LOD and SC percentages from supervisor marks for one semester.
function reportProgressAnalysis(array $marks, array $rubric, string $semesterLabel): array
{
    $outcomes = [];
    $analysis = ['cohorts' => [], 'missing' => 0, 'invalid' => 0];
    $marks = array_column($marks, 'supervisor_mark', 'criterion_code');

    foreach ($rubric['criteria'] as $criterion) {
        $maximum = (float) $criterion['maximum'];
        $mark = $marks[$criterion['code']] ?? null;
        if (!is_numeric($mark) || $mark < 0 || $mark > $maximum || $maximum <= 0) {
            $analysis['invalid'] = 1;
            return $analysis;
        }

        $type = $rubric['types'][$criterion['type']];
        preg_match_all('/([^()]+)\(LOD\s*(\d+)\)/i', $type['domain'] ?? '', $domains, PREG_SET_ORDER);
        $lod = [];
        foreach ($domains as [, $label, $number]) {
            $label = preg_replace('/^(?:and\s+)/i', '', trim($label, " ,\t\n\r"));
            $lod[] = $label . ' (LOD ' . $number . ')';
        }

        $mappings = [
            'CLO' => [$type['cluster'] ?? ''],
            'LOD' => $lod,
            'SC' => explode(',', $type['competency'] ?? ''),
        ];
        foreach ($mappings as $category => $labels) {
            foreach (array_unique(array_map('trim', $labels)) as $label) {
                if ($label === '') {
                    continue;
                }
                $key = strtolower($label);
                $outcomes[$category][$key] ??= ['label' => $label, 'marks' => 0, 'maximum' => 0];
                $outcomes[$category][$key]['marks'] += $mark;
                $outcomes[$category][$key]['maximum'] += $maximum;
            }
        }
    }

    $groups = [];
    foreach ($outcomes as $category => $entries) {
        foreach ($entries as $entry) {
            $groups[$category][] = [
                'label' => $entry['label'],
                'percent' => 100 * $entry['marks'] / $entry['maximum'],
            ];
        }
    }
    $analysis['cohorts'][] = ['label' => $semesterLabel, 'groups' => $groups];
    return $analysis;
}

function reportRenderAnalysis(array $analysis, string $id): void
{
    if (!$analysis['cohorts']) {
        echo '<p class="monitor-empty">No complete reviewed marks available for this selection.</p>';
        return;
    }
    if ($analysis['missing'] > 0) {
        echo '<p class="monitor-notice" role="status">Some finalized rubrics have no complete saved outcome mapping. '
            . 'Confirm the original rubric mapping to include these marks in CLO, LOD, SC and VBE.</p>';
    }
    if ($analysis['invalid'] > 0) {
        echo '<p class="monitor-muted">' . (int) $analysis['invalid'] . ' assessment(s) with incomplete or inconsistent marks excluded.</p>';
    }
    foreach (array_values($analysis['cohorts']) as $index => $cohort) {
        $prefix = $id . '-' . $index;
        echo '<section class="report-chart-group" data-report-chart>';
        echo '<h3>' . reportEscape($cohort['label']) . '</h3>';
        // Only outcome categories present in the saved rubric, in a stable order.
        $categories = array_values(array_filter(
            ['LOD', 'VBE'],
            static fn($category) => !empty($cohort['groups'][$category])
        ));
        if (!$categories) {
            echo '<p class="monitor-empty">No CLO, LOD, SC or VBE mapping was saved for this assessment. Existing finalized snapshots are not changed.</p>';
            echo '</section>';
            continue;
        }
        echo '<div class="report-chart-tabs" role="tablist" aria-label="Analysis category">';
        foreach (array_values($categories) as $n => $category) {
            $panelId = $prefix . '-' . $n;
            echo '<button type="button" role="tab" id="tab-' . $panelId . '" aria-controls="' . $panelId
                . '" aria-selected="' . ($n === 0 ? 'true' : 'false') . '" data-chart-target="' . $panelId . '">'
                . reportEscape($category) . '</button>';
        }
        echo '</div>';
        foreach (array_values($categories) as $n => $category) {
            $panelId = $prefix . '-' . $n;
            echo '<div role="tabpanel" id="' . $panelId . '" aria-labelledby="tab-' . $panelId . '"'
                . ($n ? ' hidden' : '') . '>';
            $entries = $cohort['groups'][$category] ?? [];
            if ($category === 'LOD') {
                uasort($entries, static fn($a, $b) => strnatcasecmp(
                    preg_replace('/^.*\bLOD\s*(\d+).*$/i', '$1', $a['label']),
                    preg_replace('/^.*\bLOD\s*(\d+).*$/i', '$1', $b['label'])
                ));
            }
            if (!$entries) {
                echo '<p class="monitor-empty">No saved results for this category.</p>';
            } else {
                $showRadar = count($entries) >= 2;
                $axes = [];
                foreach (array_values($entries) as $index => $entry) {
                    $axes[] = [
                        'number' => $category === 'LOD' && preg_match('/\bLOD\s*(\d+)/i', $entry['label'], $match)
                            ? $match[1] : (string) ($index + 1),
                        'label' => $entry['label'],
                        'percent' => round((float) $entry['percent'], 1),
                    ];
                }
                if ($showRadar) {
                    echo '<div class="report-radar-layout"><canvas class="report-radar" width="380" height="380"'
                        . ' data-radar-axes="' . reportEscape(json_encode($axes, JSON_INVALID_UTF8_SUBSTITUTE)) . '" aria-hidden="true"></canvas>';
                }
                echo '<div class="report-bars">';
                $axis = 0;
                foreach ($entries as $entry) {
                    $percentage = round($entry['percent'], 2);
                    echo '<div class="report-bar-row"><span>'
                        . ($showRadar ? '<span class="report-radar-axis">' . $axes[$axis]['number'] . '</span> ' : '')
                        . reportEscape($entry['label']) . '</span>'
                        . '<progress max="100" value="' . $percentage . '" aria-label="' . reportEscape($entry['label'])
                        . '"></progress><strong>' . number_format($percentage, 1) . '%</strong></div>';
                    $axis++;
                }
                echo '</div>';
                if ($showRadar)
                    echo '</div>';
            }
            echo '</div>';
        }
        echo '</section>';
    }
}

function reportAssessmentUrl(
    array $student,
    string $stage = 'examiner',
    string $examinerId = ''
): string {
    $query = [
        'type' => 'proposal',
        'schedule_stage' => $stage,
        'student_id' => $student['student_id']
    ];

    if ($stage === 'chairperson') {
        $query['filter_by'] = 'student';

        if (!empty($student['chairperson_id'])) {
            $query['chairperson_id'] = $student['chairperson_id'];
        }

    } else {
        $query['filter_by'] = 'examiner';

        if ($examinerId !== '') {
            $query['examiner_id'] = $examinerId;
        }
    }

    return 'assessment.php?' . http_build_query($query);
}

function reportPeriodClosed(mysqli $conn, string $schedule, string $studentId, string $semesterKey = ''): bool
{
    return getProposalPeriodStatus(
        getGlobalAssessmentPeriod($conn, $schedule, false, $studentId, $semesterKey)
    ) === 'closed';
}

function reportHasSupervisorMarksSql(): string
{
    return 'EXISTS (
        SELECT 1 FROM progress_report_marks m
        WHERE m.report_id = r.report_id AND m.supervisor_mark IS NOT NULL
    )';
}

$tab = reportInput('tab') === 'student' ? 'student' : 'tracking';
$selectedId = reportInput('analysis_student');
$mappingAssessment = reportInput('mapping_assessment') === 'progress' ? 'progress' : 'proposal';
$mappingSemesters = [];
$flash = $_SESSION['reporting_flash'] ?? '';
unset($_SESSION['reporting_flash']);
$_SESSION['reporting_csrf'] ??= bin2hex(random_bytes(32));

$queue = [];
$students = [];
$studentAnalysis = null;
$errors = [];

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require_once __DIR__ . '/db_conn.php';
    require_once __DIR__ . '/db_data.php';
    require_once __DIR__ . '/assessment_period.php';
    $schedule = getAssessmentScheduleConfig();
    // Load approved Progress Reports for registered semesters with a closed supervisor period.
    if ($tab === 'student' && $mappingAssessment === 'progress') {
        $students = reportFetch($conn, 'SELECT DISTINCT s.student_id, s.student_name
            FROM student s JOIN progress_reports r ON r.student_id = s.student_id
            WHERE r.approved_at IS NOT NULL
            ORDER BY s.student_name, s.student_id');

        if (in_array($selectedId, array_column($students, 'student_id'), true)) {
            $registered = getRegisteredProgressSemesters($conn, $selectedId);
            $progressReports = reportFetch($conn, 'SELECT report_id, academic_session, semester_number
                FROM progress_reports
                WHERE student_id = ? AND approved_at IS NOT NULL
                ORDER BY report_id DESC', [$selectedId]);
            $reportIds = [];
            foreach ($progressReports as $report) {
                $key = progressSemesterKey($report['academic_session'], (int) $report['semester_number']);
                if (
                    isset($registered[$key]) && !isset($reportIds[$key]) && reportPeriodClosed(
                        $conn,
                        $schedule['Progress Report']['supervisor'],
                        $selectedId,
                        $key
                    )
                ) {
                    $reportIds[$key] = $report['report_id'];
                }
            }
            $mappingSemesters = array_intersect_key($registered, $reportIds);
            if ($mappingSemesters) {
                $rubric = require __DIR__ . '/progress_rubric.php';
                $studentAnalysis = ['cohorts' => [], 'missing' => 0, 'invalid' => 0];

                foreach ($mappingSemesters as $semesterKey => $semesterLabel) {
                    $marks = reportFetch(
                        $conn,
                        'SELECT criterion_code, supervisor_mark
             FROM progress_report_marks
             WHERE report_id = ?',
                        [$reportIds[$semesterKey]]
                    );

                    $semesterAnalysis = reportProgressAnalysis($marks, $rubric, $semesterLabel);

                    $studentAnalysis['cohorts'][] = $semesterAnalysis['cohorts'][0] ?? [
                        'label' => $semesterLabel,
                        'groups' => [],
                    ];
                    $studentAnalysis['invalid'] += $semesterAnalysis['invalid'];
                }
            }
        } else {
            $selectedId = '';
        }
    } elseif ($tab === 'student') {
        // Include both approved and re-evaluation results.
        $students = reportFetch(
            $conn,
            "SELECT DISTINCT s.student_id, s.student_name
             FROM student s
             JOIN assessment_approvals pa
               ON pa.student_id = s.student_id
             WHERE pa.assessment_type = ?
               AND pa.admin_status IN ('approved', 'returned')
             ORDER BY s.student_name, s.student_id",
            ['Proposal Defense']
        );

        if (in_array($selectedId, array_column($students, 'student_id'), true)) {
            // Keep each reviewed attempt separate.
            $mappingAttempts = reportFetch(
                $conn,
                "SELECT attempt_no, admin_status, defense_date
                 FROM assessment_approvals
                 WHERE student_id = ?
                   AND assessment_type = ?
                   AND admin_status IN ('approved', 'returned')
                 ORDER BY attempt_no DESC",
                [$selectedId, 'Proposal Defense']
            );

            $requestedAttempt = reportInput('analysis_attempt');
            $selectedMappingAttempt = (int) $mappingAttempts[0]['attempt_no'];

            foreach ($mappingAttempts as $attempt) {
                if ((string) $attempt['attempt_no'] === $requestedAttempt) {
                    $selectedMappingAttempt = (int) $attempt['attempt_no'];
                    break;
                }
            }

            $rows = reportFetch(
                $conn,
                "SELECT s.student_id, s.faculty,
                        ea.examiner_id, e.examiner_name,
                        a.assessment_id, a.submission_status, a.grand_total,
                        m.criterion_code, m.rating, m.weightage,
                        m.component_mark, m.remarks, m.criterion_snapshot
                 FROM examiner_assignment ea
                 JOIN student s
                   ON s.student_id = ea.student_id
                 LEFT JOIN Examiner e
                   ON e.examiner_id = ea.examiner_id
                 JOIN assessments a
                   ON a.assignment_id = ea.assignment_id
                 LEFT JOIN assessment_marks m
                   ON m.assessment_id = a.assessment_id
                 WHERE ea.student_id = ?
                   AND ea.assessment_type = ?
                   AND ea.attempt_no = ?
                 ORDER BY ea.examiner_no, ea.examiner_id, m.criterion_code",
                [
                    $selectedId,
                    'Proposal Defense',
                    (string) $selectedMappingAttempt
                ]
            );
            // Try the saved Proposal Defense mappings first.
            $studentAnalysis = reportBuildAnalysis($rows);

            $completeSavedMapping =
                $studentAnalysis['included'] > 0
                && $studentAnalysis['missing'] === 0
                && count($studentAnalysis['cohorts']) === 1
                && !empty(
                array_values($studentAnalysis['cohorts'])[0]['groups']['CLO']
            );

            if (!$completeSavedMapping) {
                $mapping = reportPublishedProposalMapping($rows);

                if ($mapping) {
                    $studentAnalysis = reportBuildAnalysis($rows, $mapping);
                }
            }
        } else {
            $selectedId = '';
        }
    } else {
        try {
            // Load Proposal Defense records that still need admin review.
            $proposals = reportFetch($conn, "SELECT s.student_id, s.student_name, s.chairperson_id,
                  pa.chair_status, pa.admin_status, pa.chair_recommendation
                FROM student s
                LEFT JOIN assessment_approvals pa ON pa.approval_id = (
                    SELECT MAX(p.approval_id) FROM assessment_approvals p
                    WHERE p.student_id = s.student_id AND p.assessment_type = 'Proposal Defense'
                )
                WHERE s.chairperson_id IS NOT NULL AND s.chairperson_id <> ''
                  AND COALESCE(pa.admin_status, '') NOT IN ('approved', 'returned')
                  AND EXISTS (SELECT 1 FROM examiner_assignment ea
                    WHERE ea.student_id = s.student_id AND ea.assessment_type = 'Proposal Defense')
                ORDER BY s.student_name, s.student_id");
            foreach ($proposals as $proposal) {
                if (!reportPeriodClosed($conn, $schedule['Proposal Defense']['chairperson'], $proposal['student_id'])) {
                    continue;
                }
                // After the deadline, identify saved results without relying on submission status.
                $hasChairResult = trim(
                    (string) ($proposal['chair_recommendation'] ?? '')
                ) !== '';
                $queue[] = [
                    'student' => $proposal['student_name'],
                    'student_id' => $proposal['student_id'],
                    'assessment' => 'Proposal Defense',
                    'semester' => '',
                    'status' => $hasChairResult
                        ? 'Ready for review'
                        : 'No chairperson result saved',
                    'url' => reportAssessmentUrl($proposal, 'chairperson'),
                ];
            }
        } catch (Throwable $error) {
            error_log('PRIME proposal queue: ' . $error->getMessage());
            $errors[] = 'Unable to load Proposal Defense reviews.';
        }

        try {
            $semesterKeys = [];
            foreach (getAcademicCalendar($conn) as $key => $semester) {
                $semesterKeys[$semester['session']][(int) $semester['number']] = (string) $key;
            }
            $hasMarks = reportHasSupervisorMarksSql();
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                $token = $_POST['csrf_token'] ?? null;
                $reportId = $_POST['approve_progress'] ?? null;
                $adminId = (string) ($_SESSION['user_id'] ?? '');
                if (
                    !is_string($token) || !hash_equals($_SESSION['reporting_csrf'], $token) ||
                    !is_string($reportId) || !ctype_digit($reportId) || $adminId === ''
                ) {
                    http_response_code(403);
                    exit('Invalid approval request.');
                }

                $conn->begin_transaction();
                try {
                    $report = reportFetch($conn, "SELECT r.student_id, r.academic_session,
                        r.semester_number, r.approved_at, r.student_submitted_at,
                        $hasMarks AS has_marks
                        FROM progress_reports r WHERE r.report_id = ? FOR UPDATE", [$reportId])[0] ?? null;
                    $key = $report
                        ? ($semesterKeys[$report['academic_session']][(int) $report['semester_number']] ?? '')
                        : '';
                    if (
                        !$report || $report['approved_at'] !== null || empty($report['student_submitted_at']) ||
                        !$report['has_marks'] || $key === '' || !reportPeriodClosed(
                            $conn,
                            $schedule['Progress Report']['supervisor'],
                            $report['student_id'],
                            $key
                        )
                    ) {
                        throw new DomainException('This Progress Report is no longer available for approval.');
                    }
                    $stmt = $conn->prepare(
                        'UPDATE progress_reports SET approved_at = ?, approved_by = ? WHERE report_id = ?'
                    );
                    $approvedAt = date('Y-m-d H:i:s');
                    $stmt->bind_param('sss', $approvedAt, $adminId, $reportId);
                    $stmt->execute();
                    $stmt->close();
                    $conn->commit();
                    $_SESSION['reporting_flash'] = 'Progress Report approved.';
                } catch (Throwable $error) {
                    $conn->rollback();
                    if (!$error instanceof DomainException) {
                        error_log('PRIME progress approval: ' . $error->getMessage());
                    }
                    $_SESSION['reporting_flash'] = $error instanceof DomainException
                        ? $error->getMessage()
                        : 'Unable to approve the Progress Report.';
                }
                header('Location: review_mapping.php', true, 303);
                exit;
            }
            $reports = reportFetch($conn, "SELECT r.report_id, r.student_id, r.academic_session, r.semester_number,
                    r.student_submitted_at, s.student_name, $hasMarks AS has_marks
                FROM progress_reports r JOIN student s ON s.student_id = r.student_id
                WHERE r.approved_at IS NULL
                ORDER BY s.student_name, r.academic_session DESC, r.semester_number DESC");
            foreach ($reports as $report) {
                $semesterKey = $semesterKeys[$report['academic_session']][(int) $report['semester_number']] ?? '';
                if (
                    $semesterKey === '' || !reportPeriodClosed(
                        $conn,
                        $schedule['Progress Report']['supervisor'],
                        $report['student_id'],
                        $semesterKey
                    )
                ) {
                    continue;
                }
                $ready = !empty($report['student_submitted_at']) && (bool) $report['has_marks'];
                $roman = [1 => 'I', 2 => 'II', 3 => 'III'];
                $semesterNumber = (int) $report['semester_number'];
                $queue[] = [
                    'student' => $report['student_name'],
                    'student_id' => $report['student_id'],
                    'assessment' => 'Progress Report',
                    'semester' => 'Semester ' . ($roman[$semesterNumber] ?? $semesterNumber)
                        . ' Session ' . $report['academic_session'],
                    'status' => $ready ? 'Pending decision' : 'Progress Report incomplete',
                    'approve_id' => $ready ? $report['report_id'] : null,
                    'url' => 'progress_report.php?' . http_build_query([
                        'student_id' => $report['student_id'],
                        'semester_key' => $semesterKey,
                    ]),
                ];
            }
        } catch (Throwable $error) {
            error_log('PRIME progress queue: ' . $error->getMessage());
            $errors[] = 'Unable to load Progress Report reviews.';
        }
    }
} catch (Throwable $error) {
    error_log('PRIME reporting: ' . $error->getMessage());
    $errors[] = 'Unable to load reporting records.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review &amp; Mapping - PRIME</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
    <link rel="stylesheet" href="assets/review_mapping.css?v=<?= filemtime(__DIR__ . '/assets/review_mapping.css') ?>">
    <script src="assets/print_touch.js?v=<?= filemtime(__DIR__ . '/assets/print_touch.js') ?>"></script>
</head>

<body>
    <?php require __DIR__ . '/sidebar.php'; ?>
    <main class="main-workspace monitor-workspace">
        <div class="monitor-page">
            <header class="monitor-heading">
                <h1>Review &amp; Mapping</h1>
            </header>
            <nav class="report-main-tabs" aria-label="Report sections">
                <a href="review_mapping.php" <?= $tab === 'tracking' ? 'aria-current="page"' : '' ?>>Pending Reviews</a>
                <a href="review_mapping.php?tab=student" <?= $tab === 'student' ? 'aria-current="page"' : '' ?>>Student
                    Outcome
                    Mapping</a>
            </nav>

            <?php if ($flash !== ''): ?>
                <p class="monitor-notice" role="status"><?= reportEscape($flash) ?></p>
            <?php endif; ?>

            <?php foreach ($errors as $error): ?>
                <p class="monitor-notice" role="alert"><?= reportEscape($error) ?></p>
            <?php endforeach; ?>

            <?php if ($tab === 'tracking'): ?>
                <section class="monitor-panel">
                    <h2>Pending Reviews (<?= count($queue) ?>)</h2>
                    <?php if ($queue): ?>
                        <div class="monitor-table-wrap">
                            <table class="monitor-table">
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        <th>Assessment</th>
                                        <th>Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queue as $row): ?>
                                        <tr>
                                            <td><strong><?= reportEscape($row['student']) ?></strong>
                                                <small><?= reportEscape($row['student_id']) ?></small>
                                            </td>
                                            <td><?= reportEscape($row['assessment']) ?>
                                                <?php if ($row['semester'] !== ''): ?>
                                                    <small><?= reportEscape($row['semester']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= reportEscape($row['status']) ?></td>
                                            <td class="report-review-actions">
                                                <a class="monitor-action" href="<?= reportEscape($row['url']) ?>">Review
                                                    Assessment</a>
                                                <?php if (!empty($row['approve_id'])): ?>
                                                    <form method="post" action="review_mapping.php"
                                                        onsubmit="return confirm('Approve this Progress Report?')">
                                                        <input type="hidden" name="csrf_token"
                                                            value="<?= reportEscape($_SESSION['reporting_csrf']) ?>">
                                                        <button class="monitor-action" name="approve_progress"
                                                            value="<?= reportEscape($row['approve_id']) ?>">Approve</button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php elseif (!$errors): ?>
                        <p class="monitor-empty">No assessments awaiting review.</p>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <section class="monitor-panel">
                    <h2>Student Outcome Mapping</h2>
                    <form method="get" action="review_mapping.php" class="report-student-filters">
                        <input type="hidden" name="tab" value="student">
                        <label>Assessment
                            <select name="mapping_assessment"
                                onchange="this.form.querySelectorAll('[name=analysis_attempt], [name=analysis_semester]').forEach(field => field.disabled = true); this.form.submit();">
                                <option value="proposal" <?= $mappingAssessment === 'proposal' ? 'selected' : '' ?>>Proposal
                                    Defense</option>
                                <option value="progress" <?= $mappingAssessment === 'progress' ? 'selected' : '' ?>>Progress
                                    Report</option>
                            </select>
                        </label>
                        <label>Student
                            <select name="analysis_student"
                                onchange="this.form.querySelectorAll('[name=analysis_attempt], [name=analysis_semester]').forEach(field => field.disabled = true); this.form.submit();">
                                <option value="">Select Student</option>
                                <?php foreach ($students as $student): ?>
                                    <option value="<?= reportEscape($student['student_id']) ?>"
                                        <?= $selectedId === $student['student_id'] ? 'selected' : '' ?>>
                                        <?= reportEscape($student['student_name'] . ' (' . $student['student_id'] . ')') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?php if (
                            $mappingAssessment === 'proposal'
                            && !empty($mappingAttempts)
                        ): ?>
                            <label>Assessment Attempt
                                <select name="analysis_attempt" onchange="this.form.submit()">
                                    <?php foreach ($mappingAttempts as $index => $attempt): ?>
                                        <option value="<?= (int) $attempt['attempt_no'] ?>" <?= (int) $attempt['attempt_no'] === $selectedMappingAttempt
                                               ? 'selected' : '' ?>>
                                            <?= reportEscape('Attempt ' . $attempt['attempt_no']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endif; ?>

                    </form>
                    <?php if ($mappingAssessment === 'progress' && $selectedId !== '' && !$mappingSemesters): ?>
                        <p class="monitor-empty">No released Progress Report for this student.</p>
                    <?php endif; ?>
                    <?php if ($studentAnalysis !== null): ?>
                        <div class="report-print-actions">
                            <button type="button" class="prime-action-button" onclick="printStudentMapping()">
                                Print Mapping
                            </button>
                        </div>

                        <div id="studentMappingPrintSource">
                            <?php reportRenderAnalysis($studentAnalysis, 'individual'); ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
    </main>
    <script>
        // Draw the radar charts using the calculated outcome percentages.
        document.querySelectorAll('[data-radar-axes]').forEach(canvas => {
            const axes = JSON.parse(canvas.dataset.radarAxes);
            const ctx = canvas.getContext('2d');
            if (!ctx) return;

            const center = 190;
            const radius = 145;
            const twoAxes = axes.length === 2;
            const point = (index, fraction) => {
                const startAngle = twoAxes ? Math.PI : -Math.PI / 2;
                const angle = startAngle + index * 2 * Math.PI / axes.length;
                return [center + Math.cos(angle) * radius * fraction,
                center + Math.sin(angle) * radius * fraction];
            };
            const labels = axes.map((_, index) => point(index, 1.13));
            const markers = axes.map((axis, index) => point(index, axis.percent / 100));

            function line(points, closed = false) {
                ctx.beginPath();
                points.forEach(([x, y], index) => {
                    if (index === 0) ctx.moveTo(x, y);
                    else ctx.lineTo(x, y);
                });
                if (closed) ctx.closePath();
            }

            function draw(active = -1) {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                ctx.lineWidth = 1;
                ctx.strokeStyle = '#cbd5e1';
                if (twoAxes) {
                    line([point(0, 1), point(1, 1)]);
                    ctx.stroke();
                    for (let step = -4; step <= 4; step++) {
                        const x = center + radius * step / 4;
                        line([[x, center - 7], [x, center + 7]]);
                        ctx.stroke();
                    }
                } else {
                    for (let ring = 1; ring <= 4; ring++) {
                        line(axes.map((_, index) => point(index, ring / 4)), true);
                        ctx.stroke();
                    }
                    axes.forEach((_, index) => {
                        line([[center, center], point(index, 1)]);
                        ctx.stroke();
                    });
                }

                line(markers, !twoAxes);
                if (!twoAxes) {
                    ctx.fillStyle = 'rgba(0, 0, 128, 0.17)';
                    ctx.fill();
                }
                ctx.lineWidth = 2.5;
                ctx.strokeStyle = '#000080';
                ctx.stroke();

                ctx.fillStyle = '#000080';
                markers.forEach(([x, y]) => {
                    ctx.beginPath();
                    ctx.arc(x, y, 3.5, 0, 2 * Math.PI);
                    ctx.fill();
                });

                ctx.fillStyle = '#18243b';
                ctx.font = 'bold 14px sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                axes.forEach((axis, index) => ctx.fillText(axis.number, ...labels[index]));
                if (active < 0) return;

                const axis = axes[active];
                const [anchorX, anchorY] = markers[active];
                const caption = axis.label + ' · ' + axis.percent.toFixed(1) + '%';
                ctx.font = '12px sans-serif';
                const width = Math.min(canvas.width - 20, Math.ceil(ctx.measureText(caption).width) + 22);
                const x = Math.max(10, Math.min(anchorX - width / 2, canvas.width - width - 10));
                const y = anchorY < 42 ? anchorY + 10 : anchorY - 36;
                ctx.beginPath();
                ctx.roundRect(x, y, width, 26, 6);
                ctx.fillStyle = '#fff';
                ctx.fill();
                ctx.lineWidth = 1;
                ctx.strokeStyle = '#dce3ed';
                ctx.stroke();
                ctx.fillStyle = '#18243b';
                ctx.fillText(caption, x + width / 2, y + 13, width - 16);
            }

            let active = -1;
            canvas.addEventListener('pointermove', event => {
                const bounds = canvas.getBoundingClientRect();
                const x = (event.clientX - bounds.left) * canvas.width / bounds.width;
                const y = (event.clientY - bounds.top) * canvas.height / bounds.height;
                let closest = -1;
                let distance = 18;
                axes.forEach((_, index) => {
                    const candidate = Math.min(...[labels[index], markers[index]].map(
                        ([px, py]) => Math.hypot(x - px, y - py)
                    ));
                    if (candidate < distance) {
                        closest = index;
                        distance = candidate;
                    }
                });
                if (active !== closest) {
                    active = closest;
                    draw(active);
                }
            });
            canvas.addEventListener('pointerleave', () => {
                active = -1;
                draw();
            });
            draw();
        });

        document.querySelectorAll('[data-report-chart]').forEach(group => {
            const buttons = Array.from(group.querySelectorAll('[role="tab"]'));
            function activate(button) {
                buttons.forEach(item => item.setAttribute('aria-selected', String(item === button)));
                group.querySelectorAll('[role="tabpanel"]').forEach(panel => {
                    panel.hidden = panel.id !== button.dataset.chartTarget;
                });
            }
            buttons.forEach((button, index) => {
                button.addEventListener('click', () => activate(button));
                button.addEventListener('keydown', event => {
                    let next;
                    if (event.key === 'ArrowRight') next = (index + 1) % buttons.length;
                    if (event.key === 'ArrowLeft') next = (index - 1 + buttons.length) % buttons.length;
                    if (event.key === 'Home') next = 0;
                    if (event.key === 'End') next = buttons.length - 1;
                    if (next !== undefined) { event.preventDefault(); buttons[next].focus(); activate(buttons[next]); }
                });
            });
        });
    </script>
    <style>
        /* Student Outcome Mapping print view. It is built inside this page (no pop-up window),
           so it also prints on iPhone and iPad, where pop-ups are blocked. */
        #mappingPrintArea {
            display: none;
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 10mm;

                /* Page number only. Empty boxes stop Chrome adding its own date, title and link. */
                @top-left { content: ""; }
                @top-center { content: ""; }
                @top-right { content: ""; }
                @bottom-left { content: ""; }
                @bottom-right { content: ""; }
                @bottom-center {
                    content: "Page " counter(page) " of " counter(pages);
                    font-family: Arial, sans-serif;
                    font-size: 8pt;
                    color: #444;
                }
            }

            html,
            body.printing-mapping {
                display: block !important;
                width: auto !important;
                height: auto !important;
                min-height: 0 !important;
                overflow: visible !important;
                background: #fff !important;
            }

            body.printing-mapping> :not(#mappingPrintArea) {
                display: none !important;
            }

            body.printing-mapping #mappingPrintArea {
                display: block !important;
                color: #172033;
                font-family: Arial, sans-serif;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            #mappingPrintArea * {
                box-sizing: border-box;
            }

            #mappingPrintArea .mapping-page {
                break-after: page;
            }

            #mappingPrintArea .mapping-page:last-child {
                break-after: auto;
            }

            #mappingPrintArea .mapping-semester+.mapping-semester {
                margin-top: 5mm;
            }

            #mappingPrintArea .print-semester-heading {
                break-after: avoid;
            }

            #mappingPrintArea .print-header {
                margin-bottom: 4mm;
                padding-bottom: 3mm;
                border-bottom: 2px solid #000080;
            }

            #mappingPrintArea h1 {
                margin: 0 0 3mm;
                color: #000080;
                font-size: 16pt;
            }

            #mappingPrintArea .student-details {
                display: grid;
                grid-template-columns: minmax(0, 1fr);
                gap: 2mm 8mm;
                font-size: 10pt;
                line-height: 1.35;
            }

            #mappingPrintArea .student-details p {
                margin: 0;
                overflow-wrap: anywhere;
            }

            #mappingPrintArea .mapping-grid {
                display: grid;
                grid-template-columns: minmax(0, 1fr);
                gap: 4mm;
            }

            #mappingPrintArea .mapping-card {
                min-width: 0;
                padding: 3mm;
                border: 1px solid #cbd2df;
                border-radius: 2mm;
                break-inside: avoid;
            }

            #mappingPrintArea h2 {
                margin: 0 0 2mm;
                padding-bottom: 2mm;
                border-bottom: 1px solid #e2e6ee;
                color: #000080;
                font-size: 11pt;
            }

            #mappingPrintArea .report-radar-layout {
                display: grid;
                grid-template-columns: 42mm minmax(0, 1fr);
                align-items: center;
                gap: 3mm;
            }

            #mappingPrintArea .print-radar {
                display: block;
                width: 42mm;
                height: 42mm;
            }

            #mappingPrintArea .report-bars {
                display: grid;
                gap: 2mm;
                margin: 0;
            }

            #mappingPrintArea .report-bar-row {
                display: grid;
                grid-template-columns: minmax(0, 1fr) 13mm;
                align-items: start;
                gap: 1mm 2mm;
                font-size: 8pt;
                line-height: 1.25;
            }

            #mappingPrintArea .report-bar-row>span {
                overflow-wrap: anywhere;
            }

            #mappingPrintArea .report-bar-row strong {
                text-align: right;
                white-space: nowrap;
            }

            #mappingPrintArea .report-bar-row progress {
                display: none;
            }

            #mappingPrintArea .report-radar-axis {
                font-weight: bold;
                color: #000080;
            }

            #mappingPrintArea .monitor-empty {
                font-size: 9pt;
                color: #596579;
            }
        }
    </style>
    <script>
        // Build a print view from the selected student's mapping results.
        function buildStudentMappingPrint() {
            const source = document.getElementById('studentMappingPrintSource');
            const filters = document.querySelector('.report-student-filters');

            if (!source || !filters) return false;

            const selectedText = name => {
                const select = filters.querySelector(`[name="${name}"]`);
                return select?.selectedOptions[0]?.textContent.trim() || '';
            };

            const studentText = selectedText('analysis_student');
            const studentMatch = studentText.match(/^(.*)\s+\(([^()]*)\)$/);
            const studentName = studentMatch ? studentMatch[1].trim() : studentText;
            const studentId = studentMatch ? studentMatch[2] : '';
            const assessment = selectedText('mapping_assessment');
            const isProgress = filters.querySelector('[name="mapping_assessment"]').value === 'progress';

            document.getElementById('mappingPrintArea')?.remove();
            const area = document.createElement('div');
            area.id = 'mappingPrintArea';

            const titles = {
                CLO: 'CLO — Clusters of Learning Outcomes',
                LOD: 'LOD — Learning Outcomes Domain',
                SC: 'SC — Sustainable Competency',
                VBE: 'VBE — Value Based Education'
            };

            source.querySelectorAll('[data-report-chart]').forEach((group, index) => {
                const page = document.createElement('section');
                page.className = isProgress ? 'mapping-semester' : 'mapping-page';

                const header = document.createElement('header');
                header.className = 'print-header';

                const heading = document.createElement('h1');
                heading.textContent = 'STUDENT OUTCOME MAPPING';
                header.append(heading);

                const details = document.createElement('div');
                details.className = 'student-details';

                [
                    ['Student Name', studentName],
                    ['Student ID', studentId],
                    ['Assessment', assessment],
                ].forEach(([label, value]) => {
                    const row = document.createElement('p');
                    const title = document.createElement('strong');
                    title.textContent = label + ': ';
                    row.append(title, document.createTextNode(value || '—'));
                    details.append(row);
                });

                header.append(details);
                if (!isProgress || index === 0) {
                    page.append(header);
                }

                if (isProgress) {
                    const semesterHeading = document.createElement('h2');
                    semesterHeading.className = 'print-semester-heading';

                    const semesterLabel = group.querySelector('h3')?.textContent.trim() || '—';
                    semesterHeading.textContent = 'Semester / Session: ' + semesterLabel;

                    page.append(semesterHeading);
                }

                const grid = document.createElement('div');
                grid.className = 'mapping-grid';

                ['LOD', 'VBE']
                    .filter(category => !isProgress || category !== 'VBE')
                    .forEach(category => {
                        const tab = Array.from(
                            group.querySelectorAll('[role="tab"]')
                        ).find(item => item.textContent.trim() === category);

                        const panelId = tab?.getAttribute('aria-controls');
                        const originalPanel = panelId
                            ? document.getElementById(panelId)
                            : null;

                        const card = document.createElement('section');
                        card.className = 'mapping-card';

                        const title = document.createElement('h2');
                        title.textContent = titles[category];
                        card.append(title);

                        if (originalPanel) {
                            const copy = originalPanel.cloneNode(true);
                            copy.removeAttribute('hidden');

                            // Copy each chart canvas as an image for reliable printing.
                            const originals = originalPanel.querySelectorAll('canvas');

                            copy.querySelectorAll('canvas').forEach((canvas, canvasIndex) => {
                                const image = document.createElement('img');
                                image.className = 'print-radar';
                                image.alt = category + ' outcome chart';
                                try {
                                    image.src = originals[canvasIndex].toDataURL('image/png');
                                } catch (error) {
                                    console.warn('Unable to copy chart.', error);
                                }
                                canvas.replaceWith(image);
                            });

                            copy.querySelectorAll('[id]').forEach(element => {
                                element.removeAttribute('id');
                            });

                            card.append(copy);
                        } else {
                            const empty = document.createElement('p');
                            empty.className = 'monitor-empty';
                            empty.textContent = 'No saved mapping for this category.';
                            card.append(empty);
                        }

                        grid.append(card);
                    });

                page.append(grid);
                area.append(page);
            });

            document.body.append(area);
            document.body.classList.add('printing-mapping');
            return true;
        }

        function finishStudentMappingPrint() {
            document.body.classList.remove('printing-mapping');
            document.getElementById('mappingPrintArea')?.remove();
        }

        // Runs synchronously inside the tap, which iPhone/iPad Safari requires for printing.
        // No timer clean-up: iOS Safari does not fire beforeprint and Android prints later,
        // so clearing early printed a blank page. The print area is hidden on screen.
        function printStudentMapping() {
            if (!buildStudentMappingPrint()) return;
            window.print();
        }
    </script>

</body>

</html>
