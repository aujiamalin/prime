<?php
/**
 * ASSESSMENT: SHARED RUBRIC AND SCORING HELPERS
 *
 * Selects the rubric, calculates marks and recommendations,
 * and prepares criterion details to save with the results.
 */

function getAssessmentRubricCategory(array $student): string
{
    $faculty = (string) ($student['faculty'] ?? '');
    $faculty = strtoupper(str_replace('&', ' AND ', $faculty));
    $faculty = trim(preg_replace('/\s+/', ' ', $faculty));
// Match both faculty codes and full names to the Social Sciences rubric.
    $socialSciencesFaculties = [
        'FPTP',
        'FACULTY OF TECHNOLOGY MANAGEMENT AND BUSINESS',
        'FPTV',
        'FACULTY OF TECHNICAL AND VOCATIONAL EDUCATION',
        'PPUK',
        'CENTRE FOR GENERAL STUDIES AND CO-CURRICULAR',
        'JBS',
        'JOHOR BUSINESS SCHOOL',
    ];

    return in_array($faculty, $socialSciencesFaculties, true)
        ? 'social'
        : 'ste';
}


function loadAssessmentRubric(
    string $assessmentType,
    array $student
): array {

    // Load shared assessment configuration.
    $config = require __DIR__ . '/assessment_config.php';

    if (!isset($config[$assessmentType])) {
        throw new RuntimeException(
            'Assessment type is not configured.'
        );
    }

    $category = getAssessmentRubricCategory($student);

    $rubricFile =
        $config[$assessmentType]['rubrics'][$category] ?? null;

    if (!$rubricFile || !is_file($rubricFile)) {
        throw new RuntimeException(
            'Rubric file is not available.'
        );
    }

    $criteria = require $rubricFile;

    if (!is_array($criteria)) {
        throw new RuntimeException('Invalid rubric data.');
    }

    return [
        'category' => $category,
        'criteria' => $criteria
    ];
}

// Return a grade recommendation once all criteria have been rated.
function getAssessmentRecommendation(
    string $assessmentType,
    float $grandTotal,
    int $ratedCount,
    int $totalCriteria
): ?string {
    if ($totalCriteria <= 0 || $ratedCount !== $totalCriteria) {
        return null;
    }

    if (!is_finite($grandTotal) || $grandTotal < 0 || $grandTotal > 100) {
        throw new InvalidArgumentException(
            'Assessment total must be between 0 and 100.'
        );
    }

    $configs = require __DIR__ . '/assessment_config.php';

    $rules = $configs[$assessmentType]['recommendations'] ?? null;

    if (!is_array($rules) || !$rules) {
        throw new RuntimeException(
            'Grading is not configured for this assessment type.'
        );
    }

    foreach ($rules as $rule) {
        if (
            !is_array($rule) ||
            !isset($rule['minimum'], $rule['label']) ||
            !is_numeric($rule['minimum']) ||
            !is_string($rule['label'])
        ) {
            throw new RuntimeException(
                'Invalid assessment grading configuration.'
            );
        }

        if ($grandTotal >= (float) $rule['minimum']) {
            return $rule['label'];
        }
    }

    throw new RuntimeException(
        'Assessment grading does not cover this total.'
    );
}
// Check the configured PhD upgrade threshold against the assessment total.
function getAssessmentPhdUpgrade(
    string $assessmentType,
    float $total
): bool {
    $configs = require __DIR__ . '/assessment_config.php';

    if (!isset($configs[$assessmentType])) {
        throw new RuntimeException(
            'Assessment type is not configured.'
        );
    }

    $threshold =
        $configs[$assessmentType]['phd_upgrade_threshold'] ?? null;

    // Assessment types without this feature return false.
    if ($threshold === null) {
        return false;
    }

    if (!is_numeric($threshold)) {
        throw new RuntimeException(
            'Invalid PhD upgrade threshold.'
        );
    }

    return is_finite($total) &&
        $total >= 0 &&
        $total <= 100 &&
        $total >= (float) $threshold;
}
/**
 * Build a server-side copy of criterion metadata.
 * Marks remain stored separately in component_mark.
 */
function buildAssessmentCriterionSnapshot(array $item): array
{
    $mappings = [];

    // Extract CLO / learning outcome clusters from the rubric.
    $cluster = trim((string) ($item['cluster'] ?? ''));

    if ($cluster !== '') {
        // Some criteria contain more than one cluster.
        foreach (explode(',', $cluster) as $value) {
            $label = trim($value);

            if ($label === '' || strtoupper($label) === 'NOT APPLICABLE') {
                continue;
            }

            $key = strtoupper($label);

            $mappings['CLO'][$key] = [
                'key' => $key,
                'label' => $label
            ];
        }
    }


    // Extract every LOD, including criteria with multiple LODs.
    $domain = trim((string) ($item['domain'] ?? ''));

    preg_match_all(
        '/(.*?)\(LOD\s*(\d+)\)/i',
        $domain,
        $matches,
        PREG_SET_ORDER
    );

    foreach ($matches as $match) {
        $key = 'LOD ' . (int) $match[2];
        $label = trim($match[1], " \t\n\r\0\x0B,");
        $label = trim(preg_replace('/^(and|&)\s+/i', '', $label));

        $mappings['LOD'][$key] = [
            'key' => $key,
            'label' => $label
        ];
    }

    // Current rubric separates multiple SC entries with commas.
    $competency = trim((string) ($item['competency'] ?? ''));

    foreach (explode(',', $competency) as $value) {
        $label = trim($value);

        if (
            $label === '' ||
            strtoupper($label) === 'NOT APPLICABLE'
        ) {
            continue;
        }

        $key = strtoupper($label);

        $mappings['SC'][$key] = [
            'key' => $key,
            'label' => $label
        ];
    }

    // Keep a VBE phrase intact; do not split words joined by "AND".
    $vbe = trim((string) ($item['vbe'] ?? ''));

    if ($vbe !== '' && strtoupper($vbe) !== 'NOT APPLICABLE') {
        $key = strtoupper($vbe);

        $mappings['VBE'][$key] = [
            'key' => $key,
            'label' => $vbe
        ];
    }

    foreach ($mappings as $category => $entries) {
        $mappings[$category] = array_values($entries);
    }

    /*
     * Future rubrics may define explicit mappings.
     * Each supplied category replaces its derived category.
     *
     * Example:
     * 'outcome_mappings' => [
     *     'OTHER' => [
     *         ['key' => 'OTHER 1', 'label' => 'Category name']
     *     ]
     * ]
     */
    $explicit = $item['outcome_mappings'] ?? [];

    if (!is_array($explicit)) {
        throw new RuntimeException('Invalid outcome mappings.');
    }

    foreach ($explicit as $category => $entries) {
        if (
            !is_string($category) ||
            trim($category) === '' ||
            !is_array($entries)
        ) {
            throw new RuntimeException('Invalid outcome category.');
        }

        $clean = [];

        foreach ($entries as $entry) {
            if (
                !is_array($entry) ||
                !isset($entry['key'], $entry['label']) ||
                !is_string($entry['key']) ||
                !is_string($entry['label']) ||
                trim($entry['key']) === '' ||
                trim($entry['label']) === ''
            ) {
                throw new RuntimeException('Invalid outcome mapping.');
            }

            $key = trim($entry['key']);

            $clean[$key] = [
                'key' => $key,
                'label' => trim($entry['label'])
            ];
        }

        $mappings[strtoupper(trim($category))] =
            array_values($clean);
    }

    // Preserve other metadata too, including future rubric fields.
    $metadata = $item;

    unset(
        $metadata['descriptions'],
        $metadata['code'],
        $metadata['title'],
        $metadata['weight'],
        $metadata['group']
    );

    return [
        'schema_version' => 1,
        'criterion_code' => (string) $item['code'],
        'title' => (string) ($item['title'] ?? ''),
        'group' => (string) ($item['group'] ?? ''),
        'weight' => (int) $item['weight'],
        'maximum_rating' => 5,
        'maximum_mark' => 5 * (int) $item['weight'],
        'metadata' => $metadata,
        'mappings' => $mappings
    ];
}
/**
 * Progress Report criterion snapshot.
 * CLO (Clusters of Learning Outcomes) comes from the rubric's own
 * 'cluster' value and is passed as an explicit mapping, so other
 * assessments keep their existing snapshot shape.
 * Only mappings defined in the rubric are stored (no invented VBE).
 */
function buildProgressCriterionSnapshot(array $criterion, array $rubricType): array
{
    $cluster = trim((string) ($rubricType['cluster'] ?? ''));

    $item = [
        'code' => (string) $criterion['code'],
        'title' => (string) ($criterion['title'] ?? ''),
        'group' => (string) ($criterion['section'] ?? ''),
        'weight' => (int) $criterion['weight'],
        'cluster' => $cluster,
        'domain' => (string) ($rubricType['domain'] ?? ''),
        'competency' => (string) ($rubricType['competency'] ?? '')
    ];

    if ($cluster !== '') {
        $item['outcome_mappings'] = [
            'CLO' => [
                [
                    'key' => strtoupper($cluster),
                    'label' => $cluster
                ]
            ]
        ];
    }

    $snapshot = buildAssessmentCriterionSnapshot($item);

    // The mapping is already stored under 'mappings'; avoid duplicating it.
    unset($snapshot['metadata']['outcome_mappings']);

    $snapshot['assessment_type'] = 'progress';
    $snapshot['rubric_category'] = 'progress';

    return $snapshot;
}
// Validate ratings and remarks, then calculate weighted marks and group totals.
function calculateAssessmentMarks(
    array $criteria,
    array $ratings,
    array $remarks
): array {

    $componentRows = [];
    $groupTotals = [];
    $ratedCount = 0;

    foreach ($criteria as $item) {

        $code = $item['code'];
        $weight = (int) $item['weight'];
        $group = $item['group'];
        $rating = $ratings[$code] ?? null;

        if ($rating === '') {
            $rating = null;
        }

        if (
            $rating !== null &&
            (
                !is_scalar($rating) ||
                !in_array((string) $rating, ['1', '2', '3', '4', '5'], true)
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid rating for Criterion ' . $code
            );
        }

        $rating = $rating === null ? null : (int) $rating;

        $mark = $rating === null
            ? null
            : $rating * $weight;

        $remark = $remarks[$code] ?? '';

        if (!is_string($remark) || strlen($remark) > 20000) {
            throw new InvalidArgumentException(
                'Invalid remarks for Criterion ' . $code
            );
        }

        if ($mark !== null) {

            $ratedCount++;

            $groupTotals[$group] =
                ($groupTotals[$group] ?? 0) + $mark;
        }

        $componentRows[] = [
            $code,
            $rating,
            $weight,
            $mark,
            trim($remark)
        ];
    }

    return [
        'component_rows' => $componentRows,
        'group_totals' => $groupTotals,
        'total_ak' => $groupTotals['AK'] ?? 0,
        'total_lm' => $groupTotals['LM'] ?? 0,
        'grand_total' => array_sum($groupTotals),
        'rated_count' => $ratedCount
    ];
}

