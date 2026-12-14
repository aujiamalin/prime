<?php
// PROPOSAL DEFENSE: ASSESSMENT SETTINGS
// Defines the database tables, schedule keys, grading rules and rubric files.
return [
    'proposal' => [
        'title' => 'Proposal Defense',
        'subtitle' => 'Proposal Defense Assessment Form',
        'assignment_type' => 'Proposal Defense',
        // Database tables for assessment records, criterion marks and approvals.
        'storage' => [
            'assessment_table' => 'assessments',
            'marks_table' => 'assessment_marks',
            'approval_table' => 'assessment_approvals'
        ],
        // Schedule keys for the Examiner and Chairperson assessment periods.
        'schedule' => [
            'examiner' => 'Proposal Defense',
            'chairperson' => 'Proposal Defense - Chairperson'
        ],
        // Group results by criteria A-K and criteria L-M.
        'result_groups' => [
            'AK' => 'Criteria A-K',
            'LM' => 'Criteria L-M'
        ],
        // Minimum total used by the shared PhD upgrade eligibility check.
        'phd_upgrade_threshold' => 85,
        // List grade thresholds from highest to lowest. The first match is used.
        'recommendations' => [
            [
                'minimum' => 90,
                'label' => 'PASS WITHOUT AMENDMENT',
                'css_class' => 'rec-pass'
            ],
            [
                'minimum' => 80,
                'phd_upgrade_threshold' => 80,
                'label' => 'PASS WITH MINOR AMENDMENT',
                'css_class' => 'rec-pass'
            ],
            [
                'minimum' => 65,
                'label' => 'PASS WITH MAJOR AMENDMENT',
                'css_class' => 'rec-pass'
            ],
            [
                'minimum' => 50,
                'label' => 'RE-EVALUATION OF PROPOSAL',
                'css_class' => 'rec-correction'
            ],
            [
                'minimum' => 0,
                'label' => 'FAIL',
                'css_class' => 'rec-fail'
            ]
        ],
        // Rubric files selected according to the student's faculty.
        'rubrics' => [
            'ste' => __DIR__ . '/proposal_rubric.php',
            'social' => __DIR__ . '/proposal_rubric_social.php'
        ]
    ]
];