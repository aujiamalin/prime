<?php
// Shared database functions for accounts, student records, and assessments.
include_once('db_conn.php');

// Check which account structure PRIME is using.
function primeStaffMigrationIsActive(): bool
{
    global $conn;
    static $active = null;

    if ($active === null) {
        $result = $conn->query(
            "SELECT TABLE_TYPE
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'supervisor'"
        );

        $row = $result->fetch_assoc();
        $active = ($row['TABLE_TYPE'] ?? '') === 'VIEW';
    }

    return $active;
}

function primeStaffCanonicalId(string $id): string
{
    if (!primeStaffMigrationIsActive()) {
        return $id;
    }

    $mapping = [
        'CH260011' => 'SF260011',
        'CH260012' => 'SF260012',
        'SV260011' => 'SF260013',
        'SV260012' => 'SF260014',
        'IN260011' => 'SF260015'
    ];

    return $mapping[$id] ?? $id;
}

function primeStaffReadFrozen(array $data): array
{
    $idFields = [
        'staff_id',
        'supervisor_id',
        'chairperson_id',
        'examiner_id',
        'assigned_by',
        'updated_by',
        'approved_by',
        'admin_user_id'
    ];

    foreach ($data as $key => &$value) {
        if (is_array($value)) {
            $value = primeStaffReadFrozen($value);
        } elseif (
            in_array($key, $idFields, true)
            && is_string($value)
        ) {
            $value = primeStaffCanonicalId($value);
        }
    }

    unset($value);

    return $data;
}

function primeStaffLegacyId(string $id): string
{
    $mapping = [
        'SF260011' => 'CH260011',
        'SF260012' => 'CH260012',
        'SF260013' => 'SV260011',
        'SF260014' => 'SV260012',
        'SF260015' => 'IN260011'
    ];

    return $mapping[$id] ?? $id;
}

function primeStaffAvailableRoles(
    mysqli $conn,
    string $staffId
): array {
    if (!primeStaffMigrationIsActive()) {
        return [];
    }

    $legacyId = primeStaffLegacyId($staffId);

    $stmt = $conn->prepare(
        "SELECT
            (
                EXISTS (
                    SELECT 1
                    FROM student
                    WHERE supervisor_id = ?
                )
                OR EXISTS (
                    SELECT 1
                    FROM assessment_approvals
                    WHERE admin_status IN ('approved', 'returned')
                      AND JSON_UNQUOTE(
                          JSON_EXTRACT(
                              IF(
                                  JSON_VALID(chair_details),
                                  chair_details,
                                  '{}'
                              ),
                              '$._frozen.identities.Student[0].supervisor_id'
                          )
                      ) IN (?, ?)
                )
            ) AS supervisor,

            (
                EXISTS (
                    SELECT 1
                    FROM student
                    WHERE chairperson_id = ?
                )
                OR EXISTS (
                    SELECT 1
                    FROM assessment_approvals
                    WHERE chairperson_id = ?
                )
            ) AS chairperson,

            EXISTS (
                SELECT 1
                FROM examiner_assignment
                WHERE examiner_id = ?
            ) AS examiner"
    );

    $stmt->bind_param(
        'ssssss',
        $staffId,
        $staffId,
        $legacyId,
        $staffId,
        $staffId,
        $staffId
    );

    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $labels = [
        'supervisor' => 'Supervisor',
        'chairperson' => 'Chairperson',
        'examiner' => 'Examiner'
    ];

    $roles = [];

    foreach ($labels as $role => $label) {
        if (!empty($result[$role])) {
            $roles[$role] = $label;
        }
    }

    return $roles;
}
// Route profile updates to the correct physical account table.
function primeExaminerWriteSql(string $id, string $sql): string
{
    // Keep existing queries working before the migration.
    if (!primeStaffMigrationIsActive()) {
        return $sql;
    }

    if (preg_match('/^SF[0-9]+$/D', $id)) {
        $sql = preg_replace(
            '/\bexaminer_name\b/i',
            'staff_name',
            $sql
        );

        $sql = preg_replace(
            '/\bexaminer_id\b/i',
            'staff_id',
            $sql
        );

        return preg_replace('/\bExaminer\b/i', 'staff', $sql);
    }

    if (preg_match('/^EX[0-9]+$/D', $id)) {
        return preg_replace(
            '/\bExaminer\b/i',
            'external_examiner',
            $sql
        );
    }

    throw new DomainException('Unknown examiner identity.', 422);
}
	// Load student records and examiner assignments.
function getStudentsByRole($user_role, $user_id, $assessment_type = null)
{
    global $conn;

    $students = [];

    if ($user_role == 'student') {
        $sql = "SELECT * FROM student WHERE student_id = ?";
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "s", $user_id);

    } else if ($user_role == 'supervisor') {
        $sql = "SELECT * FROM student WHERE supervisor_id = ?";
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, "s", $user_id);

    } else if ($user_role == 'chair' || $user_role == 'chairperson') {
        $sql = "SELECT s.*
                FROM student s
                WHERE s.chairperson_id = ?
                   OR EXISTS (
                       SELECT 1
                       FROM assessment_approvals pa
                       WHERE pa.student_id = s.student_id
                         AND pa.chairperson_id = ?
                         AND pa.admin_status IN ('approved', 'returned')";

        if ($assessment_type !== null) {
            $sql .= " AND pa.assessment_type = ?";
        }

        $sql .= ")";

        $stmt = mysqli_prepare($conn, $sql);

        if ($assessment_type !== null) {
            mysqli_stmt_bind_param(
                $stmt,
                "sss",
                $user_id,
                $user_id,
                $assessment_type
            );
        } else {
            mysqli_stmt_bind_param(
                $stmt,
                "ss",
                $user_id,
                $user_id
            );
        }

    } else if ($user_role == 'examiner') {
        $sql = "SELECT DISTINCT s.*
                FROM student s
                INNER JOIN examiner_assignment ea
                    ON s.student_id = ea.student_id
                WHERE ea.examiner_id = ?";

        if ($assessment_type !== null) {
            $sql .= " AND ea.assessment_type = ?";
        }

        $stmt = mysqli_prepare($conn, $sql);

        if ($assessment_type !== null) {
            mysqli_stmt_bind_param(
                $stmt,
                "ss",
                $user_id,
                $assessment_type
            );
        } else {
            mysqli_stmt_bind_param($stmt, "s", $user_id);
        }

    } else if ($user_role == 'admin') {
        $sql = "SELECT * FROM student";
        $stmt = mysqli_prepare($conn, $sql);

    } else {
        return [];
    }

    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($result)) {
        $students[$row['student_id']] = $row;
    }

    mysqli_stmt_close($stmt);

    return $students;
}


function getStudentById($student_id)
{
    global $conn;

    $sql = "SELECT * FROM student WHERE student_id = ? LIMIT 1";
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, "s", $student_id);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    return mysqli_fetch_assoc($result);
}


function getExaminersByStudent(
    $student_id,
    $assessment_type = null,
    ?int $attemptNo = null
): array {
    global $conn;

    if ($attemptNo !== null && $attemptNo < 1) {
        throw new InvalidArgumentException('Invalid assessment attempt.');
    }

    $condition = $attemptNo === null
        ? assessmentLatestSql('ea')
        : 'ea.attempt_no = ' . $attemptNo;

    $sql = "SELECT ea.assignment_id, ea.examiner_no,
                   ea.examiner_role, ea.assessment_type, ea.attempt_no,
                   e.examiner_id, e.examiner_name, e.designation,
                   e.affiliation, e.email_address
            FROM examiner_assignment ea
            JOIN Examiner e ON e.examiner_id = ea.examiner_id
            WHERE ea.student_id = ? AND {$condition}";

    $params = [(string) $student_id];

    if ($assessment_type !== null) {
        $sql .= ' AND ea.assessment_type = ?';
        $params[] = $assessment_type;
    }

    $sql .= ' ORDER BY ea.assessment_type, ea.examiner_no';

    return assessmentRows($conn, $sql, $params);
}

function getMyExaminerInfo($examiner_id)
{
    global $conn;

    $sql = "SELECT examiner_id, examiner_name, designation,
                   affiliation, email_address
            FROM examiner
            WHERE examiner_id = ?
            LIMIT 1";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 's', $examiner_id);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);
    $examiner = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    return $examiner;
}

function getAssessmentDraft(
    $studentId,
    $examinerId,
    string $assessmentType = 'proposal',
    ?int $attemptNo = null
): ?array {
    global $conn;

    $configs = require __DIR__ . '/assessment_config.php';

    if (!isset($configs[$assessmentType])) {
        throw new InvalidArgumentException(
            'Assessment type is not configured.'
        );
    }

    $config = $configs[$assessmentType];

    $assessmentTable = $config['storage']['assessment_table'] ?? '';
    $marksTable = $config['storage']['marks_table'] ?? '';
    $assignmentType = $config['assignment_type'] ?? '';

    foreach ([$assessmentTable, $marksTable] as $tableName) {
        if (
            !is_string($tableName) ||
            !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tableName)
        ) {
            throw new RuntimeException(
                'Invalid assessment storage configuration.'
            );
        }
    }

    if (!is_string($assignmentType) || $assignmentType === '') {
        throw new RuntimeException(
            'Assessment assignment type is missing.'
        );
    }

    $attemptNo ??= getAssessmentAttemptNo((string) $studentId, $assessmentType);
    if ($attemptNo < 1)
        throw new InvalidArgumentException('Invalid assessment attempt.');
    $stmt = $conn->prepare(
        "SELECT p.assessment_id,
                p.brief_comment,
                p.consent_disclose,
                p.phd_upgrade,
                p.submission_status,
                p.recommendation, ea.attempt_no
         FROM `{$assessmentTable}` p
         INNER JOIN examiner_assignment ea
             ON p.assignment_id = ea.assignment_id
         WHERE ea.attempt_no = {$attemptNo} AND ea.student_id = ?
           AND ea.examiner_id = ?
           AND ea.assessment_type = ?
         LIMIT 1"
    );

    $stmt->bind_param(
        'sss',
        $studentId,
        $examinerId,
        $assignmentType
    );

    $stmt->execute();
    $saved = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$saved) {
        return null;
    }

    $saved['attempt_no'] = (int) $saved['attempt_no'];
    $saved['ratings'] = [];
    $saved['remarks'] = [];

    $marksStmt = $conn->prepare(
        "SELECT criterion_code, rating, remarks
         FROM `{$marksTable}`
         WHERE assessment_id = ?"
    );

    $assessmentId = (int) $saved['assessment_id'];

    $marksStmt->bind_param('i', $assessmentId);
    $marksStmt->execute();

    $result = $marksStmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $code = $row['criterion_code'];

        $saved['ratings'][$code] = $row['rating'] === null
            ? null
            : (int) $row['rating'];

        $saved['remarks'][$code] = $row['remarks'] ?? '';
    }

    $marksStmt->close();

    return $saved;
}

// Keep existing callers working during the refactor.
function getProposalDefenseDraft($studentId, $examinerId, ?int $attemptNo = null): ?array
{
    return getAssessmentDraft(
        $studentId,
        $examinerId,
        'proposal',
        $attemptNo
    );
}
// Handle the academic calendar and Progress Report history
function progressSemesterKey(string $session, int $number): string
{
    return 'sem' . $number . '_' . str_replace('/', '_', $session);
}

function progressSemesterLabel(string $session, int $number): string
{
    $roman = [1 => 'I', 2 => 'II'][$number] ?? (string) $number;

    return "Semester {$roman} Session {$session}";
}

function primeNowString(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kuala_Lumpur')))
        ->format('Y-m-d H:i:s');
}

/**
 * Shared academic calendar (all students), oldest first.
 * Stored in assessment_periods:
 * assessment_type = 'Academic Semester', student_id = '',
 * semester_key = semN_YYYY_YYYY, opens_at = start, closes_at = end.
 */
function getAcademicCalendar(mysqli $conn): array
{
    static $calendar = null;

    if ($calendar !== null) {
        return $calendar;
    }

    $calendar = [];
    $result = $conn->query(
        "SELECT semester_key, opens_at, closes_at
         FROM assessment_periods
         WHERE assessment_type = 'Academic Semester'
           AND student_id = ''
           AND semester_key <> ''
         ORDER BY opens_at ASC"
    );

    while ($row = $result->fetch_assoc()) {
        if (!preg_match('/^sem([12])_([0-9]{4})_([0-9]{4})$/D', $row['semester_key'], $m)) {
            continue;
        }

        $session = $m[2] . '/' . $m[3];
        $number = (int) $m[1];

        $calendar[$row['semester_key']] = [
            'key' => $row['semester_key'],
            'session' => $session,
            'number' => $number,
            'label' => progressSemesterLabel($session, $number),
            'start' => $row['opens_at'],
            'end' => $row['closes_at'],
        ];
    }

    $result->free();

    return $calendar;
}

/** Current semester from today's date, or null if no semester covers today. */
function getCurrentAcademicSemester(mysqli $conn): ?array
{
    $now = primeNowString();

    foreach (getAcademicCalendar($conn) as $semester) {
        if ($now >= $semester['start'] && $now <= $semester['end']) {
            return $semester;
        }
    }

    return null;
}

/** Immediately preceding semester in the calendar, or null. */
function getPreviousAcademicSemester(mysqli $conn, string $semesterKey): ?array
{
    $previous = null;

    foreach (getAcademicCalendar($conn) as $key => $semester) {
        if ((string) $key === $semesterKey) {
            return $previous;
        }

        $previous = $semester;
    }

    return null;
}

/**
 * Semesters shown in the dropdown for one student (newest first):
 * the current semester, plus started semesters that have a saved
 * Progress Report or an older registration for this student.
 */
function getRegisteredProgressSemesters(mysqli $conn, string $studentId): array
{
    if ($studentId === '') {
        return [];
    }

    $calendar = getAcademicCalendar($conn);

    if (!$calendar) {
        return [];
    }

    $valid = [];
    $current = getCurrentAcademicSemester($conn);

    if ($current) {
        $valid[$current['key']] = true;
    }

    $stmt = $conn->prepare(
        'SELECT academic_session, semester_number
         FROM student_semester_registrations
         WHERE student_id = ?'
    );
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $valid[progressSemesterKey(
            $row['academic_session'],
            (int) $row['semester_number']
        )] = true;
    }

    $stmt->close();

    try {
        $stmt = $conn->prepare(
            'SELECT academic_session, semester_number
             FROM progress_reports
             WHERE student_id = ?'
        );
        $stmt->bind_param('s', $studentId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $valid[progressSemesterKey(
                $row['academic_session'],
                (int) $row['semester_number']
            )] = true;
        }

        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('Progress semesters: ' . $e->getMessage());
    }

    $now = primeNowString();
    $semesters = [];

    foreach (array_reverse($calendar, true) as $key => $semester) {
        if (isset($valid[$key]) && $semester['start'] <= $now) {
            $semesters[$key] = $semester['label'];
        }
    }

    return $semesters;
}

function getProgressHistory(mysqli $conn, string $studentId, string $semesterKey): array
{
    $history = ['remarks' => [], 'completed' => []];
    $calendar = getAcademicCalendar($conn);

    if (!isset($calendar[$semesterKey])) {
        return $history;
    }

    $prior = [];
    foreach ($calendar as $key => $entry) {
        if ($key === $semesterKey) {
            break;
        }

        $prior[$key] = $entry;
    }

    $previousKey = array_key_last($prior);
    if ($previousKey === null) {
        return $history;
    }

    $stmt = $conn->prepare(
        "SELECT r.academic_session, r.semester_number, m.criterion_code,
                m.supervisor_data, m.supervisor_remark,
                m.supervisor_choice, m.student_choice
         FROM progress_reports AS r
         JOIN progress_report_marks AS m ON m.report_id = r.report_id
         WHERE r.student_id = ? AND r.approved_at IS NOT NULL
           AND m.criterion_code IN ('D1', 'D2', 'D3', 'E', 'F')"
    );
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $result = $stmt->get_result();

    $bySemester = [];
    while ($row = $result->fetch_assoc()) {
        $key = progressSemesterKey(
            $row['academic_session'],
            (int) $row['semester_number']
        );

        if (isset($prior[$key])) {
            $bySemester[$key][$row['criterion_code']] = $row;
        }
    }
    $stmt->close();

    foreach (array_reverse($prior, true) as $key => $entry) {
        if (empty($bySemester[$key])) {
            continue;
        }

        $period = getGlobalAssessmentPeriod(
            $conn,
            'Progress Report - Supervisor',
            false,
            $studentId,
            $key
        );

        if (getProposalPeriodStatus($period) !== 'closed') {
            continue;
        }

        foreach ($bySemester[$key] as $code => $row) {
            if ($key === $previousKey && in_array($code, ['D1', 'D2', 'D3'], true)) {
                $data = json_decode($row['supervisor_data'] ?? '', true);
                $remark = $data['objective_brief'] ?? '';

                if (is_string($remark) && trim($remark) !== '') {
                    $history['remarks'][$code] = $remark;
                }
            }

            $choice = $row['supervisor_choice'];
            $completed = $choice !== null && (
                ($code === 'E' && in_array((int) $choice, [0, 1, 2], true))
                || ($code === 'F' && (int) $choice === 0)
            );

            if ($completed && !isset($history['completed'][$code])) {
                $history['completed'][$code] = $row + [
                    'semester_key' => $key,
                    'semester_label' => $entry['label'],
                ];
            }
        }
    }

    return $history;
}
// Read assessment data and manage assessment attempts.
function assessmentRows(mysqli $conn, string $sql, array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($params)
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
function assessmentExecute(mysqli $conn, string $sql, array $params = []): void
{
    $stmt = $conn->prepare($sql);
    if ($params)
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
    $stmt->execute();
    $stmt->close();
}
function assessmentAttemptConfig(string $type): array
{
    static $configs = null;
    $configs ??= require __DIR__ . '/assessment_config.php';
    if (!isset($configs[$type]))
        throw new DomainException('Unknown assessment type.', 422);
    $config = $configs[$type];
    foreach (['assessment_table', 'marks_table', 'approval_table'] as $name) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $config['storage'][$name] ?? '')) {
            throw new RuntimeException('Invalid assessment storage configuration.');
        }
    }
    return $config;
}
function getAssessmentAttemptNo(string $studentId, string $assessmentType = 'proposal'): int
{
    global $conn;
    $config = assessmentAttemptConfig($assessmentType);
    $table = $config['storage']['approval_table'];
    $label = $config['assignment_type'];
    $row = assessmentRows(
        $conn,
        "SELECT MAX(attempt_no) AS latest_attempt FROM (
            SELECT attempt_no FROM examiner_assignment WHERE student_id = ? AND assessment_type = ?
            UNION ALL
            SELECT attempt_no FROM `{$table}` WHERE student_id = ? AND assessment_type = ?
         ) AS attempt_numbers",
        [$studentId, $label, $studentId, $label]
    )[0] ?? [];
    return max(1, (int) ($row['latest_attempt'] ?? 1));
}
/* One indexed condition shared by existing SELECTs. No user-supplied SQL identifiers. */
function assessmentLatestSql(string $alias): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias))
        throw new RuntimeException('Invalid SQL alias.');
    if (isset($GLOBALS['assessmentFrozenRead']))
        return '1 = 1';
    $tables = [];
    foreach (require __DIR__ . '/assessment_config.php' as $key => $config) {
        $tables[assessmentAttemptConfig($key)['storage']['approval_table']] = true;
    }
    $parts = [
        "COALESCE((SELECT MAX(latest_assignment.attempt_no) FROM examiner_assignment latest_assignment
        WHERE latest_assignment.student_id = `{$alias}`.student_id
          AND latest_assignment.assessment_type = `{$alias}`.assessment_type), 1)"
    ];
    foreach (array_keys($tables) as $table) {
        $parts[] = "COALESCE((SELECT MAX(latest_decision.attempt_no) FROM `{$table}` latest_decision
            WHERE latest_decision.student_id = `{$alias}`.student_id
              AND latest_decision.assessment_type = `{$alias}`.assessment_type), 1)";
    }
    return "`{$alias}`.attempt_no = GREATEST(" . implode(',', $parts) . ')';
}
function assessmentAttemptKey(string $label): ?string
{
    foreach (require __DIR__ . '/assessment_config.php' as $key => $config) {
        if ($config['assignment_type'] === $label)
            return $key;
    }
    return null;
}
/* All writers acquire this same Student lock before checking attempt and deadlines. */
function assertAssessmentAttemptEditable(mysqli $conn, string $studentId, string $type, $postedAttempt, bool $alreadyLocked = false): int
{
    if (isset($GLOBALS['assessmentFrozenRead']))
        throw new DomainException('This assessment is read-only.', 409);
    if (!$alreadyLocked)
        assessmentRows($conn, 'SELECT student_id FROM student WHERE student_id = ? FOR UPDATE', [$studentId]);
    $attempt = getAssessmentAttemptNo($studentId, $type);
    if ((!is_int($postedAttempt) && !is_string($postedAttempt)) || (string) $postedAttempt !== (string) $attempt) {
        throw new DomainException('The assessment attempt changed. Refresh the page before saving.', 409);
    }
    $config = assessmentAttemptConfig($type);
    $table = $config['storage']['approval_table'];
    $row = assessmentRows(
        $conn,
        "SELECT admin_status FROM `{$table}` WHERE student_id = ? AND assessment_type = ? AND attempt_no = ? FOR UPDATE",
        [$studentId, $config['assignment_type'], $attempt]
    )[0] ?? [];
    if (in_array($row['admin_status'] ?? '', ['approved', 'returned'], true)) {
        throw new DomainException('This attempt is locked. Use a new attempt for re-evaluation.', 409);
    }
    return $attempt;
}
/* Only identity, rubric definitions and schedule are frozen here. Marks remain in their existing tables. */
function freezeAssessmentAttempt(mysqli $conn, string $studentId, string $type, int $attempt): array
{
    $config = assessmentAttemptConfig($type);
    $table = $config['storage']['approval_table'];
    $row = assessmentRows(
        $conn,
        "SELECT * FROM `{$table}` WHERE student_id = ? AND assessment_type = ? AND attempt_no = ? FOR UPDATE",
        [$studentId, $config['assignment_type'], $attempt]
    )[0] ?? null;
    if (!$row || !in_array($row['admin_status'], ['approved', 'returned'], true)) {
        throw new DomainException('This attempt has not been reviewed.', 409);
    }
    $details = json_decode($row['chair_details'] ?? '', true) ?: [];
    if (isset($details['_frozen']))
        return $details['_frozen'];
    $student = assessmentRows($conn, 'SELECT * FROM student WHERE student_id = ?', [$studentId])[0] ?? null;
    if (!$student)
        throw new DomainException('Student not found.', 404);
    if (!empty($row['chairperson_id']))
        $student['chairperson_id'] = $row['chairperson_id'];
    $examiners = assessmentRows(
        $conn,
        'SELECT e.* FROM Examiner e JOIN examiner_assignment ea ON ea.examiner_id = e.examiner_id
         WHERE ea.student_id = ? AND ea.assessment_type = ? AND ea.attempt_no = ? ORDER BY ea.examiner_no',
        [$studentId, $config['assignment_type'], $attempt]
    );
    $chair = empty($student['chairperson_id']) ? [] : assessmentRows(
        $conn,
        'SELECT * FROM chairperson WHERE staff_id = ?',
        [$student['chairperson_id']]
    );
    $supervisor = empty($student['supervisor_id']) ? [] : assessmentRows(
        $conn,
        'SELECT * FROM supervisor WHERE staff_id = ?',
        [$student['supervisor_id']]
    );
    // Credentials are unrelated to an assessment and must not be archived.
    $identities = ['Student' => [$student], 'Examiner' => $examiners, 'chairperson' => $chair, 'supervisor' => $supervisor];
    foreach ($identities as &$records) {
        foreach ($records as &$identity) {
            foreach ($identity as $field => $value) {
                if (preg_match('/password|(?:^|_)secret$|(?:^|_)(?:reset|remember|verification)_token$/i', $field)) {
                    $identity[$field] = $value === null ? null : '';
                }
            }
        }
        unset($identity);
    }
    unset($records);
    require_once __DIR__ . '/assessment_rubric.php';
    $periodKeys = array_values(array_unique(array_merge(array_values($config['schedule']), ['Date - ' . $config['assignment_type']])));
    $periodPlaceholders = implode(',', array_fill(0, count($periodKeys), '?'));
    $periodRows = assessmentRows(
        $conn,
        "SELECT * FROM assessment_periods WHERE (student_id = ? OR student_id = '') AND assessment_type IN ({$periodPlaceholders})",
        array_merge([$studentId], $periodKeys)
    );
    $details['_frozen'] = [
        'version' => 1,
        'config' => $config,
        'rubric' => loadAssessmentRubric($type, $student),
        'identities' => $identities,
        'periods' => $periodRows,
    ];
    assessmentExecute($conn, "UPDATE `{$table}` SET chair_details = ?, updated_at = updated_at WHERE approval_id = ?", [
        json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        $row['approval_id']
    ]);
    return $details['_frozen'];
}
function beginNextAssessmentAttempt(mysqli $conn, string $studentId, string $type, $postedAttempt): int
{
    assessmentRows($conn, 'SELECT student_id FROM student WHERE student_id = ? FOR UPDATE', [$studentId]);
    $attempt = getAssessmentAttemptNo($studentId, $type);
    if ((!is_int($postedAttempt) && !is_string($postedAttempt)) || (string) $postedAttempt !== (string) $attempt) {
        throw new DomainException('This page is outdated. Refresh before changing the assessment.', 409);
    }
    $config = assessmentAttemptConfig($type);
    $table = $config['storage']['approval_table'];
    $label = $config['assignment_type'];
    $row = assessmentRows(
        $conn,
        "SELECT * FROM `{$table}` WHERE student_id = ? AND assessment_type = ? AND attempt_no = ? FOR UPDATE",
        [$studentId, $label, $attempt]
    )[0] ?? [];
    if (!in_array($row['admin_status'] ?? '', ['approved', 'returned'], true))
        return $attempt;
    $details = json_decode($row['chair_details'] ?? '', true) ?: [];
    $recommendation = strtoupper(trim($details['recommendation'] ?? $row['chair_recommendation'] ?? ''));
    if ($row['admin_status'] === 'approved' && !in_array($recommendation, ['FAIL', 'FAILED', 'RE-EVALUATION OF PROPOSAL'], true)) {
        throw new DomainException('This approved assessment is locked. Continue to the next assessment stage.', 409);
    }
    freezeAssessmentAttempt($conn, $studentId, $type, $attempt);
    $next = $attempt + 1;
    assessmentExecute(
        $conn,
        "INSERT INTO `{$table}` (student_id, assessment_type, attempt_no, chair_details) VALUES (?, ?, ?, '{}')",
        [$studentId, $label, $next]
    );
    assessmentExecute(
        $conn,
        'INSERT INTO examiner_assignment (student_id, examiner_id, examiner_no, assessment_type, examiner_role, assigned_by, assigned_date, attempt_no)
         SELECT student_id, examiner_id, examiner_no, assessment_type, examiner_role, ?, NOW(), ?
         FROM examiner_assignment WHERE student_id = ? AND assessment_type = ? AND attempt_no = ?',
        [(string) ($_SESSION['user_id'] ?? ''), $next, $studentId, $label, $attempt]
    );
    foreach (array_unique(array_merge(array_values($config['schedule']), ['Date - ' . $label])) as $periodKey) {
        assessmentExecute(
            $conn,
            "DELETE FROM assessment_periods WHERE student_id = ? AND assessment_type = ? AND semester_key = ''",
            [$studentId, $periodKey]
        );
    }
    return $next;
}
function assessmentReadRubric(string $type, array $student): array
{
    return $GLOBALS['assessmentFrozenRead']['frozen']['rubric'] ?? loadAssessmentRubric($type, $student);
}
function assessmentHistoryCanRead(array $student, array $assignments): bool
{
    if (empty($_SESSION['user_logged_in']))
        return false;
    $role = (string) ($_SESSION['user_role'] ?? '');
    $id = (string) ($_SESSION['user_id'] ?? '');
    if (in_array($role, ['admin'], true))
        return true;
    if ($role === 'student')
        return $id === (string) $student['student_id'];
    if ($role === 'supervisor')
        return $id === (string) ($student['supervisor_id'] ?? '');
    if (in_array($role, ['chair', 'chairperson'], true))
        return $id === (string) ($student['chairperson_id'] ?? '');
    if ($role === 'examiner')
        foreach ($assignments as $assignment) {
            if ($id === (string) $assignment['examiner_id'])
                return true;
        }
    return false;
}
function assessmentInsertTemporaryRow(
    mysqli $conn,
    string $table,
    array $row
): void {
    static $columnCache = [];

    $cacheKey = spl_object_id($conn) . ':' . $table;

    if (!isset($columnCache[$cacheKey])) {
        $columnCache[$cacheKey] = [];

        $result = $conn->query("SHOW COLUMNS FROM `{$table}`");

        while ($column = $result->fetch_assoc()) {
            if (
                !preg_match(
                    '/\b(?:VIRTUAL|STORED) GENERATED\b/i',
                    $column['Extra']
                )
            ) {
                $columnCache[$cacheKey][] = $column['Field'];
            }
        }

        $result->free();
    }

    $columns = array_values(array_filter(
        $columnCache[$cacheKey],
        static fn($column) => array_key_exists($column, $row)
    ));

    if (!$columns) {
        return;
    }

    assessmentExecute(
        $conn,
        "INSERT INTO `{$table}` (`"
        . implode('`,`', $columns)
        . '`) VALUES ('
        . implode(',', array_fill(0, count($columns), '?'))
        . ')',
        array_map(
            static fn($column) => $row[$column],
            $columns
        )
    );
}
// Load the saved record for an earlier assessment attempt.
function bootAssessmentHistory(mysqli $conn): void
{
    if (!isset($_GET['attempt_no']))
        return;
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (
        !in_array($script, ['assessment.php', 'assessment_attachment.php', 'chair_assessment_api.php'], true)
        || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
    )
        return;
    $studentId = $_GET['student_id'] ?? '';
    $type = $script === 'assessment_attachment.php' ? ($_GET['assessment'] ?? 'proposal') : ($_GET['type'] ?? 'proposal');
    $attempt = filter_var($_GET['attempt_no'], FILTER_VALIDATE_INT);
    if (!is_string($studentId) || $studentId === '' || !is_string($type) || !$attempt || $attempt < 1) {
        http_response_code(400);
        exit('Invalid assessment history selection.');
    }
    $config = assessmentAttemptConfig($type);
    $pt = $config['storage']['approval_table'];
    $at = $config['storage']['assessment_table'];
    $mt = $config['storage']['marks_table'];
    $approval = assessmentRows(
        $conn,
        "SELECT * FROM `{$pt}` WHERE student_id = ? AND assessment_type = ? AND attempt_no = ?",
        [$studentId, $config['assignment_type'], $attempt]
    )[0] ?? null;
    if (!$approval || !in_array($approval['admin_status'], ['approved', 'returned'], true)) {
        if ($attempt === getAssessmentAttemptNo($studentId, $type))
            return;
        http_response_code(403);
        exit('This attempt is not published.');
    }
    $details = json_decode($approval['chair_details'] ?? '', true) ?: [];
    $assignments = assessmentRows(
        $conn,
        'SELECT * FROM examiner_assignment WHERE student_id = ? AND assessment_type = ? AND attempt_no = ? ORDER BY examiner_no',
        [$studentId, $config['assignment_type'], $attempt]
    );
    $student = $details['_frozen']['identities']['Student'][0] ?? (assessmentRows(
        $conn,
        'SELECT * FROM student WHERE student_id = ?',
        [$studentId]
    )[0] ?? []);
    if (!isset($details['_frozen']) && !empty($approval['chairperson_id']))
        $student['chairperson_id'] = $approval['chairperson_id'];
    $student = primeStaffReadFrozen($student);
    if (!$student || !assessmentHistoryCanRead($student, $assignments)) {
        http_response_code(403);
        exit('This assessment history is not available to your account.');
    }
    if (!isset($details['_frozen'])) {
        $conn->begin_transaction();
        try {
            assessmentRows($conn, 'SELECT student_id FROM student WHERE student_id = ? FOR UPDATE', [$studentId]);
            freezeAssessmentAttempt($conn, $studentId, $type, $attempt);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        $approval = assessmentRows($conn, "SELECT * FROM `{$pt}` WHERE approval_id = ?", [$approval['approval_id']])[0];
        $details = json_decode($approval['chair_details'], true, 512, JSON_THROW_ON_ERROR);
    }
    $frozen = primeStaffReadFrozen($details['_frozen']);
    $assessments = assessmentRows(
        $conn,
        "SELECT p.* FROM `{$at}` p JOIN examiner_assignment ea ON ea.assignment_id = p.assignment_id
         WHERE ea.student_id = ? AND ea.assessment_type = ? AND ea.attempt_no = ?",
        [$studentId, $config['assignment_type'], $attempt]
    );
    $marks = assessmentRows(
        $conn,
        "SELECT m.* FROM `{$mt}` m JOIN `{$at}` p ON p.assessment_id = m.assessment_id
         JOIN examiner_assignment ea ON ea.assignment_id = p.assignment_id
         WHERE ea.student_id = ? AND ea.assessment_type = ? AND ea.attempt_no = ?",
        [$studentId, $config['assignment_type'], $attempt]
    );
    $GLOBALS['assessmentFrozenRead'] = ['approval' => $approval, 'frozen' => $frozen];
    // Existing release checks can render a deliberately published Returned result.
    // This applies only to this temporary read-only connection, never to the stored row.
    $readApproval = $approval;
    $readApproval['admin_status'] = 'approved';
    $tables = $frozen['identities'] + [
        'examiner_assignment' => $assignments,
        $at => $assessments,
        $mt => $marks,
        $pt => [$readApproval],
        'assessment_periods' => $frozen['periods'],
    ];
    $allowed = array_merge(['Student', 'Examiner', 'chairperson', 'supervisor', 'examiner_assignment', 'assessment_periods'], array_values($config['storage']));
    // Stored rows can hold zero dates ('0000-00-00 00:00:00'). Servers whose sql_mode
    // has NO_ZERO_DATE reject copying them, so allow zero dates only while the
    // read-only temporary copies are filled, then restore the session mode.
    $sqlMode = (string) $conn->query('SELECT @@SESSION.sql_mode')->fetch_row()[0];
    $copyMode = implode(',', array_diff(explode(',', $sqlMode), ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE']));
    $conn->query("SET SESSION sql_mode = '" . $conn->real_escape_string($copyMode) . "'");
    try {
        foreach ($tables as $table => $rows) {
            if (!in_array($table, $allowed, true))
                throw new RuntimeException('Invalid historical table.');
            $conn->query(
                "CREATE TEMPORARY TABLE `{$table}` AS
     SELECT history_source.*
     FROM `{$table}` AS history_source
     WHERE 1 = 0"
            );
            foreach ($rows as $row)
                assessmentInsertTemporaryRow($conn, $table, $row);
        }
        if ((int) $conn->query('SELECT @@lower_case_table_names')->fetch_row()[0] === 0) {
            $conn->query(
                'CREATE TEMPORARY TABLE examiner AS
     SELECT history_source.*
     FROM Examiner AS history_source
     WHERE 1 = 0'
            );
            foreach ($frozen['identities']['Examiner'] as $row)
                assessmentInsertTemporaryRow($conn, 'examiner', $row);
        }
    } finally {
        $conn->query("SET SESSION sql_mode = '" . $conn->real_escape_string($sqlMode) . "'");
    }
    if ($script === 'assessment.php')
        ob_start(static function (string $html) use ($attempt, $studentId, $approval): string {
            if (strpos($html, '<html') === false)
                return $html;
            $query = 'attempt_no=' . $attempt . '&student_id=' . rawurlencode($studentId) . '&';
            $html = preg_replace('/\b(assessment|assessment_attachment|chair_assessment_api|save_assessment_draft|finalize_assessment)\.php\?(?!attempt_no=)/', '$1.php?' . $query, $html);
            return $html;
        });
}
/* This one shared browser guard is emitted by both existing PHP pages. */
function renderAssessmentAttemptClient(int $attempt): string
{
    $frozen = isset($GLOBALS['assessmentFrozenRead']) ? 'true' : 'false';
    return '<script>window.assessmentAttemptNo=' . $attempt . ';window.assessmentAttemptFrozen=' . $frozen . ';</script>' . <<<'HTML'
<script>
(() => {
    if (window.assessmentAttemptGuard) return;
    window.assessmentAttemptGuard = true;
    const nativeFetch = window.fetch.bind(window);
    const endpoints = new Set(['save_assessment_draft.php','finalize_assessment.php','assessment_attachment.php','chair_assessment_api.php','manage_assessment_period.php']);
    window.fetch = function(resource, options = {}) {
        const url = new URL(resource instanceof Request ? resource.url : resource, location.href);
        const method = String(options.method || (resource instanceof Request ? resource.method : 'GET')).toUpperCase();
        if (url.origin === location.origin && endpoints.has(url.pathname.split('/').pop()) && method === 'POST'
            && url.searchParams.get('assessment') !== 'progress') {
            options = {...options};
            if (options.body instanceof FormData) {
                if (window.assessmentAttemptFrozen) return Promise.reject(new Error('Historical assessment is read-only.'));
                options.body.set('attempt_no', String(window.assessmentAttemptNo));
            } else if (typeof options.body === 'string') {
                try {
                    const data = JSON.parse(options.body);
                    if (data.assessment_type !== 'Progress Report') {
                        if (window.assessmentAttemptFrozen) return Promise.reject(new Error('Historical assessment is read-only.'));
                        options.body = JSON.stringify({...data, attempt_no: window.assessmentAttemptNo});
                    }
                } catch (_) {}
            }
        }
        return nativeFetch(resource, options);
    };
    document.addEventListener('DOMContentLoaded', () => {
        for (const form of document.querySelectorAll('main form[method="post" i]')) {
            const input = document.createElement('input');
            input.type='hidden'; input.name='attempt_no'; input.value=String(window.assessmentAttemptNo); form.append(input);
            if (window.assessmentAttemptFrozen) form.addEventListener('submit', event => event.preventDefault());
        }
        if (!window.assessmentAttemptFrozen) return;
        document.body.classList.add('assessment-history-read-only');
        const historyStudentId =
    new URLSearchParams(window.location.search).get('student_id') ||
    document.querySelector('main input[name="student_id"]')?.value ||
    '';

for (const form of document.querySelectorAll('main form[method="get" i]')) {
    if (form.hasAttribute('data-assessment-catalog')) {
    continue;
}
    if (!form.querySelector('[name="student_id"]') && historyStudentId) {
        const studentInput = document.createElement('input');
        studentInput.type = 'hidden';
        studentInput.name = 'student_id';
        studentInput.value = historyStudentId;
        form.append(studentInput);
    }

    if (!form.querySelector('[name="attempt_no"]')) {
        const attemptInput = document.createElement('input');
        attemptInput.type = 'hidden';
        attemptInput.name = 'attempt_no';
        attemptInput.value = String(window.assessmentAttemptNo);
        form.append(attemptInput);
    }
}
        for (const input of document.querySelectorAll('main input,main select,main textarea')) {
            const form=input.closest('form');
            if (!form || String(form.method).toLowerCase() !== 'get') input.disabled=true;
        }
        for (const button of document.querySelectorAll('main button')) {
            const form=button.closest('form');
            if ((!form || String(form.method).toLowerCase() !== 'get') && !/print/i.test(button.textContent+' '+(button.getAttribute('onclick')||'')+' '+button.id)) button.hidden=true;
        }
    });
})();
</script>
HTML;
}

function getReviewedAssessmentDisplays(mysqli $conn, string $studentId, string $type = 'proposal'): array
{
    $config = assessmentAttemptConfig($type);
    $pt = $config['storage']['approval_table'];
    $at = $config['storage']['assessment_table'];
    $mt = $config['storage']['marks_table'];
    $reviews = assessmentRows(
        $conn,
        "SELECT * FROM `{$pt}` WHERE student_id = ? AND assessment_type = ?
         AND admin_status IN ('approved','returned') ORDER BY attempt_no DESC",
        [$studentId, $config['assignment_type']]
    );
    $displays = [];
    foreach ($reviews as $review) {
        $details = json_decode($review['chair_details'] ?? '', true) ?: [];
        if (!isset($details['_frozen'])) {
            $conn->begin_transaction();
            try {
                assessmentRows($conn, 'SELECT student_id FROM student WHERE student_id = ? FOR UPDATE', [$studentId]);
                $details['_frozen'] = freezeAssessmentAttempt($conn, $studentId, $type, (int) $review['attempt_no']);
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }
        $frozen = primeStaffReadFrozen($details['_frozen']);
        $names = [];
        foreach ($frozen['identities']['Examiner'] as $person)
            $names[$person['examiner_id']] = $person['examiner_name'];
        $chairName = $frozen['identities']['chairperson'][0]['chairperson_name'] ?? '—';
        $recommendation = $details['recommendation'] ?? $review['chair_recommendation'] ?? '—';
        $approved = $review['admin_status'] === 'approved';
        $display = [
            'title' => strtoupper($config['assignment_type']),
            'date' => !empty($review['admin_decided_at']) ? date('d/m/Y', strtotime($review['admin_decided_at'])) : '—',
            'overallName' => $chairName . ' (CHAIRPERSON)',
            'overallGrade' => $recommendation,
            'approved' => $approved,
            'returned' => !$approved,
            'accessible' => true,
            'completed' => $approved && in_array(strtoupper($recommendation), ['PASS', 'PASS WITHOUT AMENDMENT', 'PASS WITH MINOR AMENDMENT', 'PASS WITH MAJOR AMENDMENT'], true),
            'status' => $approved ? 'Admin approved.' : 'Re-evaluation required.',
            'attemptNo' => (int) $review['attempt_no'],
            'rubricUrl' => 'assessment.php?' . http_build_query(['type' => $type, 'student_id' => $studentId, 'attempt_no' => $review['attempt_no']]),
        ];
        $rows = assessmentRows(
            $conn,
            "SELECT ea.examiner_id, ea.examiner_no, p.recommendation,
                COALESCE(p.grand_total, (SELECT SUM(m.component_mark) FROM `{$mt}` m WHERE m.assessment_id = p.assessment_id)) AS total
             FROM examiner_assignment ea LEFT JOIN `{$at}` p ON p.assignment_id = ea.assignment_id
             WHERE ea.student_id = ? AND ea.assessment_type = ? AND ea.attempt_no = ? ORDER BY ea.examiner_no",
            [$studentId, $config['assignment_type'], $review['attempt_no']]
        );
        $display['examinerCount'] = count($rows);
        foreach ($rows as $position => $row) {
            $i = $position + 1;
            $display["examiner{$i}Name"] = $names[$row['examiner_id']] ?? '—';
            $display["examiner{$i}Marks"] = is_numeric($row['total']) ? number_format((float) $row['total'], 2) . ' / 100' : '—';
            $display["examiner{$i}Grade"] = $row['recommendation'] ?? '—';
        }
        $displays[] = $display;
    }
    return $displays;
}

function loadAssessmentAdminCatalog(
    mysqli $conn,
    string $type = 'proposal'
): array {
    $config = assessmentAttemptConfig($type);
    $approvalTable = $config['storage']['approval_table'];
    $assignmentType = $config['assignment_type'];

    $students = getStudentsByRole(
        (string) $_SESSION['user_role'],
        (string) $_SESSION['user_id'],
        $assignmentType
    );

    $catalog = [
        'students' => $students,
        'examiners' => [],
        'examiner_students' => [],
        'examiner_attempts' => [],
        'chairpersons' => [],
        'chairperson_students' => [],
        'chairperson_attempts' => [],
    ];

    if (!$students) {
        return $catalog;
    }

    $studentIds = array_keys($students);
    $placeholders = implode(
        ',',
        array_fill(0, count($studentIds), '?')
    );

    $params = array_merge(
        [$assignmentType],
        $studentIds
    );

    $assignments = assessmentRows(
        $conn,
        "SELECT ea.student_id,
                ea.examiner_id,
                ea.attempt_no,
                COALESCE(e.examiner_name, ea.examiner_id)
                    AS examiner_name
         FROM examiner_assignment ea
         LEFT JOIN Examiner e
             ON e.examiner_id = ea.examiner_id
         WHERE ea.assessment_type = ?
           AND ea.student_id IN ($placeholders)",
        $params
    );

    $approvals = assessmentRows(
        $conn,
        "SELECT student_id,
                attempt_no,
                chairperson_id,
                admin_status
         FROM `{$approvalTable}`
         WHERE assessment_type = ?
           AND student_id IN ($placeholders)",
        $params
    );

    $latest = array_fill_keys($studentIds, 1);
    $states = [];

    foreach ($assignments as $row) {
        $studentId = (string) $row['student_id'];
        $attemptNo = (int) $row['attempt_no'];

        $latest[$studentId] = max(
            $latest[$studentId],
            $attemptNo
        );
    }

    foreach ($approvals as $row) {
        $studentId = (string) $row['student_id'];
        $attemptNo = (int) $row['attempt_no'];

        $latest[$studentId] = max(
            $latest[$studentId],
            $attemptNo
        );

        $states[$studentId][$attemptNo] =
            (string) $row['admin_status'];
    }

    // Include current assignments and reviewed historical attempts.
    foreach ($assignments as $row) {
        $studentId = (string) $row['student_id'];
        $examinerId = (string) $row['examiner_id'];
        $attemptNo = (int) $row['attempt_no'];

        $status = $states[$studentId][$attemptNo]
            ?? 'pending';

        if (
            $attemptNo !== $latest[$studentId] &&
            !in_array($status, ['approved', 'returned'], true)
        ) {
            continue;
        }

        $catalog['examiners'][$examinerId] = [
            'examiner_id' => $examinerId,
            'examiner_name' => $row['examiner_name'],
        ];

        $catalog['examiner_students'][$examinerId][
            $studentId
        ] = true;

        $catalog['examiner_attempts'][$examinerId][
            $studentId
        ][$attemptNo] = $status;
    }

    $chairNames = array_column(
        assessmentRows(
            $conn,
            'SELECT staff_id, chairperson_name FROM chairperson'
        ),
        'chairperson_name',
        'staff_id'
    );

    $addChair = static function (string $chairId, string $studentId, int $attemptNo, string $status) use (&$catalog, $chairNames): void {
        if ($chairId === '') {
            return;
        }

        $catalog['chairpersons'][$chairId] = [
            'chairperson_name' =>
                $chairNames[$chairId] ?? $chairId,
        ];

        $catalog['chairperson_students'][$chairId][
            $studentId
        ] = true;

        $catalog['chairperson_attempts'][$chairId][
            $studentId
        ][$attemptNo] = $status;
    };

    // Historical Chairperson comes from the saved decision.
    foreach ($approvals as $row) {
        $status = (string) $row['admin_status'];

        if (!in_array($status, ['approved', 'returned'], true)) {
            continue;
        }

        $addChair(
            (string) ($row['chairperson_id'] ?? ''),
            (string) $row['student_id'],
            (int) $row['attempt_no'],
            $status
        );
    }

    // The Student relationship is used only for an active attempt.
    foreach ($students as $studentId => $student) {
        $studentId = (string) $studentId;
        $attemptNo = $latest[$studentId];
        $status = $states[$studentId][$attemptNo] ?? 'pending';

        if (in_array($status, ['approved', 'returned'], true)) {
            continue;
        }
        if (
            $assignmentType === 'Proposal Defense'
            && in_array($_SESSION['user_role'] ?? '', ['chair', 'chairperson'], true)
        ) {
            require_once __DIR__ . '/chair_assessment_api.php';

            $stage = getCurrentAssignmentStage($conn, $studentId);

            if (($stage['assessment'] ?? '') !== 'Proposal Defense') {
                continue;
            }
        }

        $addChair(
            (string) ($student['chairperson_id'] ?? ''),
            $studentId,
            $attemptNo,
            $status
        );
    }

    uasort(
        $catalog['examiners'],
        static fn($a, $b) => strnatcasecmp(
            $a['examiner_name'],
            $b['examiner_name']
        )
    );

    uasort(
        $catalog['chairpersons'],
        static fn($a, $b) => strnatcasecmp(
            $a['chairperson_name'],
            $b['chairperson_name']
        )
    );

    return $catalog;
}

// Capture the navigation list before loading a historical rubric.
if (
    ($_SESSION['user_logged_in'] ?? false) === true &&
    in_array(
        $_SESSION['user_role'] ?? '',
        ['admin', 'examiner', 'chair', 'chairperson', 'supervisor'],
        true
    ) &&
    basename($_SERVER['SCRIPT_NAME'] ?? '') === 'assessment.php'
) {
    $GLOBALS['assessmentAdminCatalog'] =
        loadAssessmentAdminCatalog(
            $conn,
            (string) ($_GET['type'] ?? 'proposal')
        );
}
// Student and Supervisor open the latest reviewed attempt.
// An ongoing new attempt must not hide previous reviewed results.
if (
    ($_SESSION['user_logged_in'] ?? false) === true
    && in_array(
        $_SESSION['user_role'] ?? '',
        ['student', 'supervisor'],
        true
    )
    && basename($_SERVER['SCRIPT_NAME'] ?? '') === 'assessment.php'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && ($_GET['type'] ?? 'proposal') === 'proposal'
) {
    $historyRole = (string) $_SESSION['user_role'];
    $historyUserId = (string) $_SESSION['user_id'];

    $historyStudents =
        $GLOBALS['assessmentAdminCatalog']['students']
        ?? getStudentsByRole(
            $historyRole,
            $historyUserId,
            'Proposal Defense'
        );

    if ($historyRole === 'student') {
        $historyStudentId = $historyUserId;
    } else {
        $requestedId = $_GET['student_id'] ?? '';
        $rememberedId = $_SESSION['selected_student_id'] ?? '';

        if (
            is_string($requestedId)
            && isset($historyStudents[$requestedId])
        ) {
            $historyStudentId = $requestedId;
        } elseif (
            is_string($rememberedId)
            && isset($historyStudents[$rememberedId])
        ) {
            $historyStudentId = $rememberedId;
        } else {
            $historyStudentId = (string) (
                array_key_first($historyStudents) ?? ''
            );
        }
    }

    if (
        $historyStudentId !== ''
        && isset($historyStudents[$historyStudentId])
    ) {
        $reviewedAttempts = assessmentRows(
            $conn,
            "SELECT attempt_no
     FROM assessment_approvals
     WHERE student_id = ?
       AND assessment_type = 'Proposal Defense'
       AND admin_status IN ('approved', 'returned')
     ORDER BY attempt_no DESC",
            [$historyStudentId]
        );

        $GLOBALS['releasedProposalAttempts'][$historyStudentId] =
            array_map('intval', array_column($reviewedAttempts, 'attempt_no'));

        $latestReviewed = $reviewedAttempts[0] ?? null;

        if ($latestReviewed && !isset($_GET['attempt_no'])) {
            $query = $_GET;
            $query['type'] = 'proposal';
            $query['student_id'] = $historyStudentId;
            $query['attempt_no'] = (int) $latestReviewed['attempt_no'];

            header(
                'Location: assessment.php?' . http_build_query($query),
                true,
                303
            );
            exit;
        }
    }
}
if (
    basename($_SERVER['SCRIPT_NAME'] ?? '') === 'assessment.php'
    && !empty($_SESSION['staff_account_id'])
) {
    $GLOBALS['assessmentSidebarStaffRoles'] = primeStaffAvailableRoles(
        $conn,
        (string) $_SESSION['staff_account_id']
    );
}

bootAssessmentHistory($conn);
