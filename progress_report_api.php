<?php
// PROGRESS REPORT: SAVE AND SUBMIT
// Validates and saves the Student or Supervisor section for the selected semester.
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json; charset=utf-8');

function progressApiResponse(int $code, string $message, array $extra = []): void
{
    http_response_code($code);
    echo json_encode(['success' => $code === 200, 'message' => $message] + $extra);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    progressApiResponse(405, 'Invalid request.');
}

$role = (string) ($_SESSION['user_role'] ?? '');
$userId = (string) ($_SESSION['user_id'] ?? '');

if (
    empty($_SESSION['user_logged_in']) ||
    !in_array($role, ['student', 'supervisor'], true)
) {
    progressApiResponse(403, 'Only the Student or Supervisor can edit this report.');
}
// Read the save or submit request and validate its security token.
$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input) || !in_array($input['action'] ?? '', ['save', 'submit'], true)) {
    progressApiResponse(400, 'Invalid request data.');
}

$token = $input['csrf_token'] ?? null;

if (
    !is_string($token) ||
    empty($_SESSION['progress_csrf']) ||
    !hash_equals($_SESSION['progress_csrf'], $token)
) {
    progressApiResponse(403, 'Session expired. Please refresh the page.');
}

$studentId = $input['student_id'] ?? '';
$semesterKey = $input['semester_key'] ?? '';
$fields = $input['criteria'] ?? [];
$isSubmit = $input['action'] === 'submit';

if (
    !is_string($studentId) || $studentId === '' ||
    !is_string($semesterKey) || !is_array($fields)
) {
    progressApiResponse(422, 'Invalid request data.');
}

if ($role === 'student' && $studentId !== $userId) {
    progressApiResponse(403, 'You can only edit your own report.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';
require_once __DIR__ . '/assessment_period.php';
require_once __DIR__ . '/assessment_rubric.php';

$transactionStarted = false;

try {
    // Check that the user can edit this student's report.
    $stmt = $conn->prepare(
        'SELECT supervisor_id FROM student WHERE student_id = ?'
    );
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $student = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (
        !$student ||
        ($role === 'supervisor' && (string) $student['supervisor_id'] !== $userId)
    ) {
        progressApiResponse(403, 'You are not authorised for this student.');
    }

    // Allow edits only for the current academic semester
    $current = getCurrentAcademicSemester($conn);

    if (!$current) {
        progressApiResponse(409, 'There is no current academic semester.');
    }

    if ($semesterKey !== $current['key']) {
        progressApiResponse(409, 'Only the current semester can be edited.');
    }

    // Check the schedule for the Student or Supervisor section.
    $periodKey = $role === 'student'
        ? 'Progress Report - Student'
        : 'Progress Report - Supervisor';

    $status = getProposalPeriodStatus(
        getGlobalAssessmentPeriod($conn, $periodKey, false, $studentId, $current['key'])
    );

    if ($status !== 'open') {
        $messages = [
            'not_set' => 'The deadline has not been set by Admin yet.',
            'scheduled' => 'This report is not open yet.',
            'closed' => 'The deadline has passed. This report is now read-only.'
        ];

        progressApiResponse(409, $messages[$status] ?? 'This report is locked.', [
            'locked' => true
        ]);
    }

    /* ---------- Validate and prepare every criterion ---------- */
    $rubric = require __DIR__ . '/progress_rubric.php';

    $clean = static function ($value): ?string {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || mb_strlen($value) > 5000) {
            throw new DomainException('Text is too long (maximum 5000 characters).', 422);
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    };
    // Load requirements the student completed in earlier semesters.
    $completedRequirements = getProgressHistory($conn, $studentId, $semesterKey)['completed'];
    $rows = [];

    foreach ($rubric['criteria'] as $criterion) {
        $code = (string) $criterion['code'];
        $type = (string) $criterion['type'];
        $levels = $rubric['types'][$type]['rows'];
        $weight = (int) $criterion['weight'];
        $maximum = (int) $criterion['maximum'];
        $raw = is_array($fields[$code] ?? null) ? $fields[$code] : [];
        if (isset($completedRequirements[$code])) {
            $approved = $completedRequirements[$code];
            $raw = [
                'choice' => $approved[$role . '_choice'],
                'remark' => $approved['supervisor_remark'],
            ];
        }

        $choice = null;
        $rating = null;
        $mark = null;
        $frequency = null;

        if ($type === 'activity') {
            $entries = $raw['freq'] ?? null;

            if ($entries !== null) {
                if (!is_array($entries) || count($entries) !== count($levels)) {
                    throw new DomainException('Invalid activity data.', 422);
                }

                $values = [];
                $hasValue = false;
                $rawTotal = 0;

                foreach ($levels as $index => $level) {
                    $entry = $entries[$index] ?? null;

                    if ($entry === null || $entry === '') {
                        $values[] = 0;
                        continue;
                    }

                    $number = filter_var($entry, FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0, 'max_range' => 9999]
                    ]);

                    if ($number === false) {
                        throw new DomainException('Enter a whole number of zero or more.', 422);
                    }

                    $hasValue = true;
                    $values[] = $number;
                    $rawTotal += $number * (int) $level['score'] * $weight;
                }

                if ($hasValue) {
                    $frequency = json_encode($values);
                    $mark = min($maximum, $rawTotal);
                }
            }
        } else {
            $entry = $raw['choice'] ?? null;

            if ($entry !== null && $entry !== '') {
                $choice = filter_var($entry, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0, 'max_range' => count($levels) - 1]
                ]);

                if ($choice === false) {
                    throw new DomainException('Invalid rubric selection.', 422);
                }

                $rating = (int) $levels[$choice]['score'];
                $mark = $rating * $weight;
            }
        }

        $text = null;
        $brief = null;
        $remark = null;

        if ($role === 'student' && $type === 'objective') {
            $text = $clean($raw['text'] ?? null);
            $brief = $clean($raw['brief'] ?? null);
        }

        if ($role === 'supervisor') {
            $remark = $clean($raw['remark'] ?? null);
            if ($type === 'objective') {
                $frequency = json_encode([
                    'objective_brief' => $clean($raw['objective_brief'] ?? null)
                ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }

        $rows[] = [
            'code' => $code,
            'weight' => $weight,
            'choice' => $choice,
            'rating' => $rating,
            'mark' => $mark,
            'text' => $text,
            'brief' => $brief,
            'remark' => $remark,
            'frequency' => $frequency,
            'snapshot' => json_encode(
                buildProgressCriterionSnapshot($criterion, $rubric['types'][$type]),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        ];
    }

    $briefComment = $role === 'supervisor'
        ? $clean($input['brief_comment'] ?? null)
        : null;

    // Save the report and criterion marks in one transaction.
    $conn->begin_transaction();
    $transactionStarted = true;

    $stmt = $conn->prepare(
        'INSERT INTO progress_reports (student_id, academic_session, semester_number)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE report_id = LAST_INSERT_ID(report_id)'
    );
    $stmt->bind_param('ssi', $studentId, $current['session'], $current['number']);
    $stmt->execute();
    $reportId = (int) $conn->insert_id;
    $stmt->close();

    $stmt = $conn->prepare(
        'SELECT student_submitted_at, approved_at FROM progress_reports WHERE report_id = ? FOR UPDATE'
    );
    $stmt->bind_param('i', $reportId);
    $stmt->execute();
    $report = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!empty($report['approved_at'])) {
        throw new DomainException('This Progress Report has been approved and is read-only.', 409);
    }

    if ($role === 'supervisor' && empty($report['student_submitted_at'])) {
        throw new DomainException('The student must submit their report before you can save your assessment.', 409);
    }

    $now = primeNowString();

    if ($role === 'student') {
        if ($isSubmit) {
            $stmt = $conn->prepare(
                'UPDATE progress_reports SET student_submitted_at = ? WHERE report_id = ?'
            );
            $stmt->bind_param('si', $now, $reportId);
            $stmt->execute();
            $stmt->close();
        }

        $stmt = $conn->prepare(
            'INSERT INTO progress_report_marks
                (report_id, criterion_code, weightage, student_choice, student_rating,
                 student_mark, student_text, objective_remark, student_data,
                 criterion_snapshot)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                student_choice = VALUES(student_choice),
                student_rating = VALUES(student_rating),
                student_mark = VALUES(student_mark),
                student_text = VALUES(student_text),
                objective_remark = VALUES(objective_remark),
                student_data = VALUES(student_data)'
        );

        foreach ($rows as $row) {
            $stmt->bind_param(
                'isiiidssss',
                $reportId,
                $row['code'],
                $row['weight'],
                $row['choice'],
                $row['rating'],
                $row['mark'],
                $row['text'],
                $row['brief'],
                $row['frequency'],
                $row['snapshot']
            );
            $stmt->execute();
        }

        $stmt->close();
    } else {
        $sql = 'UPDATE progress_reports SET brief_comment = ?'
            . ($isSubmit ? ', supervisor_submitted_at = ?' : '')
            . ' WHERE report_id = ?';

        $stmt = $conn->prepare($sql);

        if ($isSubmit) {
            $stmt->bind_param('ssi', $briefComment, $now, $reportId);
        } else {
            $stmt->bind_param('si', $briefComment, $reportId);
        }

        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare(
            'INSERT INTO progress_report_marks
                (report_id, criterion_code, weightage, supervisor_choice, supervisor_rating,
                 supervisor_mark, supervisor_remark, supervisor_data, criterion_snapshot)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                supervisor_choice = VALUES(supervisor_choice),
                supervisor_rating = VALUES(supervisor_rating),
                supervisor_mark = VALUES(supervisor_mark),
                supervisor_remark = VALUES(supervisor_remark),
                supervisor_data = VALUES(supervisor_data)'
        );

        foreach ($rows as $row) {
            $stmt->bind_param(
                'isiiidsss',
                $reportId,
                $row['code'],
                $row['weight'],
                $row['choice'],
                $row['rating'],
                $row['mark'],
                $row['remark'],
                $row['frequency'],
                $row['snapshot']
            );
            $stmt->execute();
        }

        $stmt->close();
    }

    $conn->commit();

    progressApiResponse(
        200,
        $isSubmit
        ? 'Submitted successfully. You can still edit until the deadline.'
        : 'Saved.',
        [
            'submitted' => $isSubmit,
            'saved_at' => date('H:i:s')
        ]
    );
} catch (DomainException $e) {
    if ($transactionStarted) {
        $conn->rollback();
    }

    $code = (int) $e->getCode();
    progressApiResponse($code >= 400 && $code < 600 ? $code : 422, $e->getMessage());
} catch (Throwable $e) {
    if ($transactionStarted) {
        $conn->rollback();
    }

    error_log('Progress report save: ' . $e->getMessage());
    progressApiResponse(500, 'Unable to save. Your changes were not saved.');
}
