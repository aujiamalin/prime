<?php
/**
 * PROGRESS REPORT: SHARED RUBRIC
 *
 * Defines rating choices, descriptions and learning outcome mappings.
 * The form and save endpoint use the same criteria and scoring rules.
 *
 * cluster    = Cluster of Learning Outcomes (CLO)
 * domain     = Learning Outcomes Domain (LOD)
 * competency = Sustainable Competency (SC)
 */

// Rating choices, descriptions and outcome mappings for each criterion type
$rubric_types = [
    'objective' => [
        'cluster' => 'Cognitive Skills',
        'domain' => 'Cognitive Skills / Problem Solving (LOD 2)',
        'competency' => 'Integrated Problem Solving Competency',

        'rows' => [
            [
                'label' => 'Exemplary',
                'score' => 5,
                'description' =>
                    'The research is fully completed to a high scholarly standard. All research objectives are achieved in full. The outcomes are rigorous, validated, and demonstrate originality with clear scholarly significance. The work consistently upholds exemplary standards of integrity, professionalism, and integrated sustainability and strategic competencies.'
            ],
            [
                'label' => 'Proficient',
                'score' => 4,
                'description' =>
                    'The research is at an advanced stage. Research objectives are largely fulfilled, with complete data collection and systematic analysis. Findings are logically developed and well-supported, requiring only minor technical or interpretive revisions. Ethical, professional, and sustainability considerations are explicitly and consistently embedded.'
            ],
            [
                'label' => 'Satisfactory',
                'score' => 3,
                'description' =>
                    'Clear and measurable progress has been achieved. The majority of research objectives are met. Data collection is substantially completed, and preliminary analyses are conducted with appropriate methodological justification. The research reflects responsible conduct, academic integrity, and developing alignment with sustainability and strategic competencies.'
            ],
            [
                'label' => 'Foundational',
                'score' => 2,
                'description' =>
                    'Partial progress is evident. Approximately half of the research objectives have been addressed. The research design is defined and limited data have been obtained; however, analytical work is incomplete and inconsistently applied. Compliance with ethical and professional standards is evident but remains insufficiently demonstrated.'
            ],
            [
                'label' => 'Novice',
                'score' => 1,
                'description' =>
                    'Progress is negligible. Work is restricted to rudimentary preparatory tasks. Research objectives have not been meaningfully addressed, and the work fails to demonstrate acceptable levels of academic rigor, relevance, or scholarly integrity.'
            ]
        ]
    ],

    'english' => [
        'cluster' => 'Functional Work Skills',
        'domain' => 'Communication Skills (LOD 5)',
        'competency' => 'Collaboration Competency',

        'rows' => [
            [
                'label' => 'Pass — Exempted',
                'score' => 5,
                'description' =>
                    'The student is exempted from the English language requirement, having graduated from a local university or an English-speaking country where English was the medium of instruction.'
            ],
            [
                'label' => 'Pass — Qualified via Approved English Test',
                'score' => 5,
                'description' =>
                    'The student has fulfilled the institutional English language requirement by attaining the minimum approved score in a recognised English proficiency test (e.g., MUET, IELTS, TOEFL, or other English proficiency tests), as endorsed by the Senate.'
            ],
            [
                'label' => 'Pass — Qualified via English Exit Course',
                'score' => 5,
                'description' =>
                    'The student has successfully completed and passed the institutional English exit course and is therefore deemed to have fulfilled the English language requirement.'
            ],
            [
                'label' => 'Fail — Second Attempt',
                'score' => 3,
                'description' =>
                    'The student did not meet the required English language proficiency standard after the second attempt and is eligible to enrol in the English Exit Course.'
            ],
            [
                'label' => 'Fail — First Attempt',
                'score' => 2,
                'description' =>
                    'The student failed to meet the required English language proficiency standard on the first attempt at enrollment and is yet to undertake the second attempt.'
            ]
        ]
    ],

    'publication' => [
        'cluster' => 'Functional Work Skills',
        'domain' =>
            'Digital Skills (LOD 6), Numeracy Skills (LOD 7) and Entrepreneurial Skills (LOD 10)',
        'competency' => 'Critical Thinking, Strategic Competency',

        'rows' => [
            [
                'label' => 'Published',
                'score' => 5,
                'description' =>
                    'The scholarly work or intellectual property has been officially published in a recognised journal or formally registered, rendering it publicly accessible.'
            ],
            [
                'label' => 'Accepted',
                'score' => 4,
                'description' =>
                    'The scholarly work or intellectual property has been formally accepted by the journal or authority, pending publication or registration.'
            ],
            [
                'label' => 'Under Review',
                'score' => 3,
                'description' =>
                    'The submitted scholarly work or intellectual property is undergoing formal peer review or assessment by the designated authority.'
            ],
            [
                'label' => 'Submitted',
                'score' => 2,
                'description' =>
                    'The student has formally submitted scholarly work or intellectual property to a recognised journal or authority and is awaiting evaluation.'
            ],
            [
                'label' => 'Manuscript Preparation',
                'score' => 1,
                'description' =>
                    'Manuscript is in the early stages of drafting, with limited content prepared and requiring substantial development.'
            ],
            [
                'label' => 'No Publication',
                'score' => 0,
                'description' =>
                    'The student has not prepared or submitted any scholarly work or intellectual property for consideration.'
            ]
        ]
    ],

    'commitment' => [
        'cluster' => 'Functional Work Skills',
        'domain' => 'Leadership, Autonomy and Responsibility (LOD 8)',
        'competency' => 'Self-Awareness Competency',

        'rows' => [
            [
                'label' => 'Frequent',
                'score' => 5,
                'description' =>
                    'The student has attended MORE THAN SIX (6) meetings with the supervisor, demonstrating strong commitment, active participation, and continuous engagement in the research supervision process. Meetings may be conducted face-to-face, online, via WhatsApp, or through email correspondence.'
            ],
            [
                'label' => 'Consistent',
                'score' => 4,
                'description' =>
                    'The student has attended FIVE (5) to SIX (6) meetings with the supervisor, indicating consistent engagement and proactive involvement in supervisory guidance. Meetings may be conducted face-to-face, online, via WhatsApp, or through email correspondence.'
            ],
            [
                'label' => 'Moderate',
                'score' => 3,
                'description' =>
                    'The student has attended THREE (3) to FOUR (4) meetings with the supervisor, reflecting moderate engagement and participation in supervisory discussions. Meetings may be conducted face-to-face, online, via WhatsApp, or through email correspondence.'
            ],
            [
                'label' => 'Few',
                'score' => 2,
                'description' =>
                    'The student has attended ONE (1) to TWO (2) meetings with the supervisor, demonstrating limited engagement in supervisory guidance. Meetings may be conducted face-to-face, online, via WhatsApp, or through email correspondence.'
            ],
            [
                'label' => 'None',
                'score' => 0,
                'description' =>
                    'The student has NOT ATTENDED any scheduled meetings with the supervisor during the reporting period.'
            ]
        ]
    ],

    'activity' => [
        'cluster' => 'Functional Work Skills',
        'domain' => 'Interpersonal Skills (LOD 4)',
        'competency' => 'Collaboration Competency',

        'rows' => [
            [
                'label' => 'Academic Conference',
                'score' => 3,
                'description' =>
                    'The student has participated in a recognised academic or professional conference, either as an attendee, presenter, or contributor, to enhance knowledge and professional exposure.'
            ],
            [
                'label' => 'Competition / Exhibition',
                'score' => 3,
                'description' =>
                    'The student has engaged in a recognised competition or exhibition, demonstrating innovation, application of knowledge, or presentation of work to a wider audience.'
            ],
            [
                'label' => 'Symposium / Colloquium / Student Activity',
                'score' => 2,
                'description' =>
                    'The student has actively participated in a symposium, colloquium, or structured student activity, contributing to academic discussion, networking, and skill development.'
            ],
            [
                'label' => 'Course / Workshop / Training',
                'score' => 1,
                'description' =>
                    'The student has attended a formal course, workshop, or training program designed to develop specific skills, competencies, or professional knowledge relevant to their field.'
            ]
        ]
    ]
];
// Section D uses the same rating scale for Objectives 1 to 3.
$criteria = [];

foreach ([1, 2, 3] as $objective_number) {
    $criteria[] = [
        'code' => 'D' . $objective_number,
        'section' => 'Section D',
        'title' =>
            'Completion of Objective Progress — Objective ' .
            $objective_number,
        'weight' => 2,
        'maximum' => 10,
        'type' => 'objective'
    ];
}
// Sections E to H define each criterion's code, weight and maximum mark.
$criteria = array_merge($criteria, [
    [
        'code' => 'E',
        'section' => 'Section E',
        'title' => 'Fulfilment of English Requirements',
        'weight' => 2,
        'maximum' => 10,
        'type' => 'english'
    ],
    [
        'code' => 'F',
        'section' => 'Section F',
        'title' =>
            'Fulfilment of Publication / Intellectual Property Requirements',
        'weight' => 2,
        'maximum' => 10,
        'type' => 'publication'
    ],
    [
        'code' => 'G',
        'section' => 'Section G',
        'title' => "Student's Commitment",
        'weight' => 4,
        'maximum' => 20,
        'type' => 'commitment'
    ],
    [
        'code' => 'H',
        'section' => 'Section H',
        'title' => 'Research Activities',
        'weight' => 6,
        'maximum' => 30,
        'type' => 'activity'
    ]
]);

return [
    'types' => $rubric_types,
    'criteria' => $criteria
];