<?php
// Shared assessment schedule functions. This file works with schedules
// for individual students and shared Progress Report semesters.
function getAssessmentScheduleConfig(): array
{
    return [
        'Proposal Defense' => [
            'examiner' => 'Proposal Defense',
            'chairperson' => 'Proposal Defense - Chairperson'
        ],
        'Upgrading' => [
            'examiner' => 'Upgrading',
            'chairperson' => 'Upgrading - Chairperson'
        ],
        'Pre-Viva' => [
            'examiner' => 'Pre-Viva',
            'chairperson' => 'Pre-Viva - Chairperson'
        ],
        'Oral Examination (Viva Voce)' => [
            'examiner' => 'Oral Examination (Viva Voce)',
            'chairperson' => 'Oral Examination (Viva Voce) - Chairperson'
        ],
        'Re-Viva' => [
            'examiner' => 'Re-Viva',
            'chairperson' => 'Re-Viva - Chairperson'
        ],
        'Progress Report' => [
            'student' => 'Progress Report - Student',
            'supervisor' => 'Progress Report - Supervisor'
        ]
    ];
}
// Load a saved period. For Progress Reports, use the shared semester schedule first.
function getGlobalAssessmentPeriod(
    mysqli $conn,
    string $assessmentKey,
    bool $forUpdate = false,
    string $studentId = '',
    string $semesterKey = ''
): ?array {
    // Prefer the shared semester schedule for Progress Report roles.
    if (
        in_array(
            $assessmentKey,
            ['Progress Report - Student', 'Progress Report - Supervisor'],
            true
        )
        && $semesterKey !== ''
        && $studentId !== ''
    ) {
        $sharedPeriod = getGlobalAssessmentPeriod(
            $conn,
            $assessmentKey,
            $forUpdate,
            '',
            $semesterKey
        );

        if ($sharedPeriod !== null) {
            return $sharedPeriod;
        }
    }

    $sql = "SELECT opens_at, closes_at
            FROM assessment_periods
            WHERE assessment_type = ?
              AND student_id = ?
              AND semester_key = ?";

    if ($forUpdate) {
        $sql .= " FOR UPDATE";
    }

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sss', $assessmentKey, $studentId, $semesterKey);
    $stmt->execute();

    $period = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return primeNormalizeChairOpening($assessmentKey, $period ?: null);
}
/**
 * Chairperson periods open on the presentation day. Presentation dates saved before
 * schedules became date-only can still carry a time of day (e.g. 14:39), which made
 * the countdown run to that time. Treat the opening as 00:00 Malaysia time of that day.
 */
function primeNormalizeChairOpening(string $assessmentKey, ?array $period): ?array
{
    if (
        $period === null
        || !str_ends_with($assessmentKey, ' - Chairperson')
        || empty($period['opens_at'])
        || !preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})/', (string) $period['opens_at'], $day)
    ) {
        return $period;
    }

    $period['opens_at'] = $day[1] . ' 00:00:00';

    return $period;
}
/** True once the Examiner's marking period before the presentation date has closed (Malaysia time). */
function primeExaminerEarlyDeadlinePassed(mysqli $conn, string $examinerSchedule, string $studentId): bool
{
    if ($examinerSchedule === '' || $studentId === '') {
        return false;
    }

    return getProposalPeriodStatus(
        getAssignedAssessmentPeriod($conn, $examinerSchedule, $studentId)
    ) === 'closed';
}
// Load the period used by the form for this student or semester.
function getAssignedAssessmentPeriod(
    mysqli $conn,
    string $assessmentType,
    string $studentId,
    string $semesterKey = ''
): ?array {
    // Use the same semester schedule as the Progress Report forms.
    if (
        in_array(
            $assessmentType,
            ['Progress Report - Student', 'Progress Report - Supervisor'],
            true
        )
        && $semesterKey !== ''
    ) {
        return getGlobalAssessmentPeriod(
            $conn,
            $assessmentType,
            false,
            $studentId,
            $semesterKey
        );
    }
    if ($studentId === '') {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT opens_at, closes_at
         FROM assessment_periods
         WHERE assessment_type = ?
           AND student_id = ?
           AND semester_key = ?
           AND opens_at IS NOT NULL
           AND closes_at > opens_at
         LIMIT 1"
    );
    $stmt->bind_param('sss', $assessmentType, $studentId, $semesterKey);
    $stmt->execute();
    $period = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return primeNormalizeChairOpening($assessmentType, $period ?: null);
}

/* ========================================
   KEEP EXISTING EXAMINER FUNCTION
======================================== */
function getProposalPeriod(
    mysqli $conn,
    string $studentId = '',
    bool $forUpdate = false
): ?array {

    // Keep existing callers working.
    // This period is GLOBAL, not per student.
    return getGlobalAssessmentPeriod(
        $conn,
        'Proposal Defense',
        $forUpdate
    );
}

/* ========================================
   SHARED PERIOD STATUS
======================================== */
function getProposalPeriodStatus(?array $period): string
{
    if (!$period) {
        return 'not_set';
    }

    $now = (
        new DateTimeImmutable(
            'now',
            new DateTimeZone('Asia/Kuala_Lumpur')
        )
    )->format('Y-m-d H:i:s');

    if ($now < $period['opens_at']) {
        return 'scheduled';
    }

    if ($now >= $period['closes_at']) {
        return 'closed';
    }

    return 'open';
}
// Show a blank date before opening and the closing date after the period ends.
function formatAssessmentFormDate(
    ?array $period,
    ?DateTimeImmutable $now = null
): string {
    if ($period === null) {
        return '—';
    }

    $timezone = new DateTimeZone('Asia/Kuala_Lumpur');
    $now = ($now ?? new DateTimeImmutable('now', $timezone))->setTimezone($timezone);
    $opensAt = new DateTimeImmutable($period['opens_at'], $timezone);
    $closesAt = new DateTimeImmutable($period['closes_at'], $timezone);

    if ($now < $opensAt) {
        return '—';
    }

    return ($now < $closesAt ? $now : $closesAt)->format('d/m/Y');
}
// Build the assessment window for the student's presentation day.
function getProposalPresentationPeriod(
    mysqli $conn,
    string $studentId,
    bool $forUpdate = false
): ?array {
    if ($studentId === '') {
        return null;
    }
    $sql = "SELECT assessment_at FROM assessment_periods
            WHERE assessment_type = 'Date - Proposal Defense'
              AND student_id = ? AND semester_key = '' LIMIT 1";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $studentId);
    $stmt->execute();
    $date = $stmt->get_result()->fetch_assoc()['assessment_at'] ?? null;
    $stmt->close();
    if (!$date || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}/', $date)) {
        return null;
    }
    $start = (new DateTimeImmutable($date, new DateTimeZone('Asia/Kuala_Lumpur')))->setTime(0, 0);
    return [
        'opens_at' => $start->format('Y-m-d H:i:s'),
        'closes_at' => $start->modify('+1 day')->format('Y-m-d H:i:s'),
        'presentation_day' => true
    ];
}
// Choose between the early marking period and the presentation-day period.
function getProposalExaminerWindow(
    ?array $early,
    ?array $presentation,
    ?DateTimeImmutable $now = null
): ?array {
    $timezone = new DateTimeZone('Asia/Kuala_Lumpur');
    $current = ($now ?? new DateTimeImmutable('now', $timezone))
        ->setTimezone($timezone)->format('Y-m-d H:i:s');
    if ($presentation && $current >= $presentation['opens_at']) {
        return $presentation;
    }
    if ($early && $current < $early['closes_at']) {
        if ($presentation && $early['closes_at'] > $presentation['opens_at']) {
            $early['closes_at'] = $presentation['opens_at'];
        }
        return $early;
    }
    return $presentation ?? $early;
}
// Criteria L and M are edited on presentation day. Other criteria are edited earlier.
function proposalCriterionIsEditable(string $code, bool $presentationDay): bool
{
    return in_array($code, ['L', 'M'], true) === $presentationDay;
}
