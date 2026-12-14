<?php
// SHARED STUDENT SELECTOR
// Select the student from the records available to the current user.
function resolveStudentRecordSelection(
    array $students,
    string $role,
    string $sessionId
): string {
    if ($role === 'student') {
        $_SESSION['selected_student_id'] = $sessionId;
        return $sessionId;
    }
    // Try the requested student first, then the saved selection, then the first available record.
    $requestedId = $_GET['student_id'] ?? '';
    $rememberedId = $_SESSION['selected_student_id'] ?? '';

    if (is_string($requestedId) && isset($students[$requestedId])) {
        $selectedId = $requestedId;
    } elseif (is_string($rememberedId) && isset($students[$rememberedId])) {
        $selectedId = $rememberedId;
    } else {
        $selectedId = (string) (array_key_first($students) ?? '');
    }

    $_SESSION['selected_student_id'] = $selectedId;
    return $selectedId;
}
// Render a searchable student selector for staff and examiners with available records.
function renderStudentRecordSelector(
    array $students,
    string $selectedId,
    string $role,
    array $query = []
): void {
    if ($role === 'student' || !$students) {
        return;
    }

    $escape = static function ($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };

    $selectedStudent = $students[$selectedId] ?? null;
    $selectedLabel = $selectedStudent
        ? $selectedStudent['student_name'] . ' (' . $selectedId . ')'
        : '';
    ?>

    <form method="GET" class="examiner-view-select-form student-record-selector">
        <!-- Preserve extra query parameters when switching students. -->
        <?php foreach ($query as $name => $value): ?>
            <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
        <?php endforeach; ?>

        <input type="hidden" name="student_id" id="recordSelectedStudent" value="<?= $escape($selectedId) ?>">

        <label for="recordStudentCombo">Select Student:</label>

        <div class="proposal-combobox" data-target="recordSelectedStudent">
            <div class="proposal-combo-control">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="recordStudentCombo" class="proposal-combo-input"
                    placeholder="Search student name or ID..." autocomplete="off" role="combobox" aria-autocomplete="list"
                    aria-expanded="false" aria-controls="recordStudentOptions" value="<?= $escape($selectedLabel) ?>">
            </div>

            <div class="proposal-combo-list" id="recordStudentOptions" role="listbox" hidden>
                <?php $optionNumber = 0; ?>
                <?php foreach ($students as $student): ?>
                    <?php
                    $optionNumber++;
                    $optionId = (string) $student['student_id'];
                    $optionLabel = $student['student_name'] . ' (' . $optionId . ')';
                    ?>
                    <button type="button" class="proposal-combo-option" role="option"
                        id="recordStudentOption<?= $optionNumber ?>" data-value="<?= $escape($optionId) ?>"
                        aria-selected="<?= $selectedId === $optionId ? 'true' : 'false' ?>">
                        <?= $escape($optionLabel) ?>
                    </button>
                <?php endforeach; ?>

                <div class="proposal-combo-empty" hidden>No matching student found.</div>
            </div>
        </div>
    </form>

    <?php
}
