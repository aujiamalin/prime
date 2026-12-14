<?php
/**
 * PROPOSAL DEFENSE: SOCIAL SCIENCES RUBRIC
 *
 * Uses the Science and Technology rubric as its base and replaces
 * the criterion titles and rating descriptions listed below.
 */
$criteria = require __DIR__ . '/proposal_rubric.php';

$overrides = [
    'A' => [
        'descriptions' => [
            'Exemplary' => 'The candidate’s proposed research title is concise, conceptually sound, and appropriately aligned with the stated purpose and objectives of the study. It reflects a strong command of the subject matter, and the proposed research direction is suitable and commensurate with the level of the academic programme.',
            'Proficient' => 'The candidate’s proposed research title is clearly articulated and appropriately aligned with the study’s purpose and objectives. It demonstrates a competent understanding of the subject matter, and the research direction is appropriate for the academic programme level.',
            'Satisfactory' => 'The candidate’s proposed research title is generally relevant and adequately aligned with the study’s purpose and objectives. Although the research direction is acceptable for the academic level, additional conceptual refinement is required.',
            'Foundational' => 'The candidate’s proposed research title demonstrates limited clarity and only partial alignment with the study’s purpose and objectives. The research direction is marginally suitable for the academic programme and requires substantial refinement.',
            'Novice' => 'The candidate’s proposed research title lacks clarity, coherence, and alignment with the study’s purpose and objectives. The research direction is unsuitable for the academic programme level and requires comprehensive revision.',
        ],
    ],

    'B' => [
        'descriptions' => [
            'Exemplary' => 'The candidate’s executive summary presents a clear, coherent overview of the research proposal. The problem, purpose/objectives, and rationale are logically structured and well integrated. High-level cognitive skills are demonstrated through critical synthesis and alignment of concepts. The content reflects analytical depth, contextual relevance, and is highly suitable for the level of the academic programme enrolled.',
            'Proficient' => 'The candidate’s executive summary effectively communicates the core components of the proposal. The research problem and purpose/objectives are clearly stated, and there is evidence of logical reasoning and conceptual understanding. Problem-solving elements are present, and the summary is suitably aligned with the level of the academic programme enrolled, with minor areas for refinement.',
            'Satisfactory' => 'The candidate’s executive summary provides a basic structure and covers the main aspects of the research. The problem and purpose/objectives are stated, though connections may be weak or uneven. Cognitive engagement is present but limited in depth. The research direction is acceptable for the level of academic programme enrolled, but clarity and integration could be improved.',
            'Foundational' => 'The candidate’s executive summary lacks clarity and cohesion. The problem, purpose/objectives, or rationale may be unclear or disconnected. The application of cognitive skills is minimal, with weak logical flow and limited relevance. The research direction is only marginally suitable for the level of academic programme enrolled and requires substantial revision.',
        ],
    ],

    'D' => [
        'title' => 'Objective of Study and Research Questions',
        'descriptions' => [
            'Exemplary' => 'The research objectives are clearly defined, focused, and aligned with the research problem, structured to be measurable, achievable, and academically pertinent, thereby providing a coherent foundation to guide the study. Correspondingly, the research questions are precise, methodologically appropriate, and directly linked to the objectives, ensuring feasibility, academic relevance, and overall methodological coherence.',
            'Proficient' => 'The research objectives are clear, relevant, and generally well-aligned with the research problem, offering measurable and structured guidance, though minor adjustments in scope or clarity may enhance precision. The research questions correspond to the objectives, are methodologically appropriate, and largely specific and researchable, with slight refinement potentially required for integration in mixed-methods designs, thereby supporting a coherent and methodologically sound research framework.',
            'Satisfactory' => 'The research objectives are generally understandable but show limited clarity, specificity, and alignment with the research problem, with some lacking full measurability and requiring refinement to provide coherent guidance. The research questions are broadly relevant but require greater precision, clarity, and methodological alignment, particularly for effective integration in mixed-methods designs, to establish a more robust research framework.',
            'Foundational' => 'The research objectives are unclear, overly broad, and weakly connected to the research problem, with poor structure, inconsistent wording, and limited measurability, providing an insufficient foundation for the study. The research questions are vague, poorly structured, and loosely linked to the problem or methodology, often being too broad, too narrow, or not fully researchable, thereby undermining the study’s coherence.',
            'Novice' => 'The research objectives are absent or entirely unclear, showing no alignment with the research problem and lacking structure, measurability, or academic grounding. The research questions are also absent or irrelevant, with no connection to the research problem or methodology, failing to meet basic standards of research focus, coherence, or academic purpose.',
        ],
    ],

    'E' => [
        'descriptions' => [
            'Exemplary' => 'The literature review demonstrates critical engagement with a wide range of relevant and credible sources, clearly identifying key debates and gaps. It is well-structured, coherent, and original, with any visuals or conceptual tools effectively enhancing understanding. All sources are accurately cited, reflecting strong academic integrity.',
            'Proficient' => 'The literature review is well-organised and clearly written, using relevant sources to support the research context. Evidence of critical discussion and synthesis is present, though depth varies across sections. Sources are mostly credible and correctly cited, and any digital or visual elements enhance clarity. Minor refinements could improve coherence and critical depth.',
            'Satisfactory' => 'The literature review adequately covers relevant sources but is largely descriptive rather than analytical. Some key authors or themes are underrepresented, and the thematic structure lacks clarity. Use of digital tools or visuals is minimal, and citations are mostly correct with occasional inconsistencies. Overall, it demonstrates a general understanding of ethical academic practices.',
            'Foundational' => 'The literature review is loosely structured and shows limited critical insight. Coverage of relevant literature is incomplete, with reliance on outdated or marginal sources, and the connection to the research problem is weak. Any visuals or digital tools are poorly integrated, and referencing is inconsistent, outdated, and demonstrates limited understanding of citation standards and ethical academic practice.',
            'Novice' => 'The literature review is poorly constructed, showing minimal critical engagement and limited relevance. It reflects little understanding of the research context, with few, poorly selected, or improperly cited sources. The review lacks logical flow, synthesis, and structure, and demonstrates serious lapses in academic integrity, including referencing errors and potential plagiarism.',
        ],
    ],

    'F' => [
        'descriptions' => [
            'Exemplary' => 'The methodology is comprehensive, clearly aligned with the research objectives, and well justified. The research design, data collection, and analysis methods are methodologically sound and feasible, with ethical and contextual considerations appropriately addressed. The approach demonstrates strong integration and advanced problem-solving skills, making it highly suitable for the academic programme level.',
            'Proficient' => 'The methodology is coherent and appropriately structured, with relevant research design and methods that are clearly explained and generally well justified. Practical and ethical considerations are addressed, and the approach demonstrates adequate integration and problem-solving, making it suitable for the academic programme level.',
            'Satisfactory' => 'The methodology outlines the basic research procedures with moderate alignment to the objectives. Justification is provided but limited, and practical application and problem-solving elements are present yet underdeveloped. It is acceptable for the academic programme level, though improvements are necessary.',
            'Foundational' => 'The methodology lacks clarity and consistency, with weak alignment to the research objectives and inadequate justification. Practical and ethical considerations receive limited attention, and problem-solving is minimally demonstrated. It is marginally suitable for the academic programme level and requires substantial revision.',
            'Novice' => 'The methodology is poorly structured or largely absent, with research methods that are inappropriate, unjustified, or disconnected from the objectives. Practical and ethical considerations are neglected, rendering it unsuitable for the academic programme level and in need of complete redevelopment.',
        ],
    ],

    'G' => [
        'descriptions' => [
            'Exemplary' => 'Preliminary findings (where applicable), are presented clearly and supported by rigorous analysis using appropriate digital or analytical tools. Expected outcomes are precisely formulated, logically derived, and well aligned with the research objectives. The study’s significance is clearly established, demonstrating systems thinking and forward-looking insight. Overall, the presentation of preliminary results and expected outcomes is highly suitable for the academic programme level.',
        ],
    ],

    'H' => [
        'descriptions' => [
            'Exemplary' => 'Methodological reliability and validity are comprehensively addressed with well-reasoned justification and supported by appropriate references. Ethical considerations are thoroughly integrated into the research design and reflect advanced awareness of professional standards and institutional requirements. Research risks, permissions, and compliance measures are clearly articulated, demonstrating a standard that is highly appropriate for the level of the academic programme enrolled.',
        ],
    ],

    'K' => [
        'descriptions' => [
            'Exemplary' => 'The candidate demonstrates precise and consistent use of the required referencing style throughout the proposal. All citations are accurate and correctly formatted, with in-text references and the reference list fully aligned. Sources are critically selected, highly relevant, and directly support the proposal’s objectives, rationale, and conceptual framework. Referencing practices reflect a sophisticated understanding of academic conventions and a strong commitment to ethical scholarship.',
        ],
    ],

    'M' => [
        'descriptions' => [
            'Exemplary' => 'The candidate demonstrates outstanding academic leadership, full autonomy, and strong responsibility in defending the thesis. Responses are precise, critically insightful, and original, reflecting high ethical awareness. The candidate anticipates evaluative challenges and thoughtfully considers the significance, implications, and limitations of the research, engaging with professional confidence, clarity, and intellectual maturity.',
            'Proficient' => 'The candidate demonstrates a high degree of academic independence and responsibility. The defence is coherent, well-structured, and underpinned by sound justification. Responses to examiners’ inquiries are considered and demonstrate awareness of research boundaries and ethical obligations. Leadership in managing the deliberation is evident, with minimal reliance on external prompts.',
            'Satisfactory' => 'The candidate demonstrates adequate autonomy and a satisfactory level of responsibility in presenting and defending the research. Core arguments are clearly articulated, though depth and consistency vary. Responses to questions are generally competent, but reflection on limitations and ethical considerations may require prompting. Academic maturity and self-awareness are evident, albeit inconsistently.',
            'Foundational' => 'The candidate demonstrates limited autonomy and developing responsibility in managing the oral defence. Responses are frequently unclear or underdeveloped, with justifications that are superficial or reliant on guidance. Ethical and reflective considerations are minimal or only evident when prompted. Overall engagement lacks clarity and reflects underdeveloped academic leadership.',
            'Novice' => 'The candidate does not demonstrate autonomy, responsibility, or leadership during the oral evaluation. Responses are fragmented, inaccurate, or irrelevant, with minimal engagement in reflective or ethical reasoning. The candidate is unable to meaningfully justify research decisions and shows no awareness of scholarly accountability or self-directed learning.',
        ],
    ],
];

// Apply the Social Sciences differences to the shared rubric.
foreach ($criteria as &$item) {

    $code = $item['code'];

    if (!isset($overrides[$code])) {
        continue;
    }

    if (isset($overrides[$code]['title'])) {
        $item['title'] = $overrides[$code]['title'];
    }

    foreach ($overrides[$code]['descriptions'] ?? [] as $rating => $text) {
        $item['descriptions'][$rating] = $text;
    }
}

unset($item);

return $criteria;
