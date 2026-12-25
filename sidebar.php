<?php
// Shared sidebar. Shows the signed-in user's profile and navigation for their role.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db_data.php';
$user_role = $_SESSION['user_role'] ?? '';

$isExaminerSidebar = ($user_role === 'examiner');

$isAdminSidebar = in_array(
    $user_role,
    ['admin'],
    true
);
// Prepare the name and ID shown in the sidebar profile.
$sidebar_name = strtoupper((string) ($_SESSION['user_name'] ?? 'USER'));
$session_id = (string) ($_SESSION['user_id'] ?? '');

$sidebar_id = (
    $isExaminerSidebar &&
    strtoupper(substr($session_id, 0, 2)) === 'EX'
)
    ? 'EXAMINER'
    : strtoupper($session_id);

$current_page = basename($_SERVER['SCRIPT_NAME'] ?? '');

$sidebarAssessmentType = '';

if ($current_page === 'assessment.php') {
    $sidebarAssessmentType = $_GET['type'] ?? 'proposal';

    if (!is_string($sidebarAssessmentType)) {
        $sidebarAssessmentType = '';
    }
}
?>
<script>
    (() => {
        const body = document.body;
        body.classList.add('prime-shell');

        if (window.matchMedia('(max-width: 900px)').matches) return;

        try {
            if (sessionStorage.getItem('prime.sidebar.desktopCollapsed') === 'true') {
                body.classList.add('prime-sidebar-collapsed');
            }
        } catch {
            // Use the default sidebar layout if storage is unavailable.
        }
    })();
</script>

<div class="sidebar-wrapper">
    <div class="sidebar-red-line"></div>

    <div class="sidebar-blue-content">

        <div class="sidebar-header">
            Postgraduate Research<br>
            Integrated Monitoring &amp;<br>
            Evaluation System (PRIME)
        </div>

        <div class="sidebar-profile">
            <img src="images/user_profile.png" alt="" class="sidebar-avatar">

            <div class="profile-info-mini">
                <?php if ($isAdminSidebar): ?>
                    <span class="mini-id">Admin</span>
                <?php endif; ?>

                <span class="mini-name">
                    <?= htmlspecialchars($sidebar_name, ENT_QUOTES, 'UTF-8') ?>
                </span>

                <span class="mini-id">
                    <?= htmlspecialchars($sidebar_id, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        </div>
        <?php if (!empty($_SESSION['staff_account_id'])): ?>
            <?php
            $sidebarStaffRoles = $GLOBALS['assessmentSidebarStaffRoles']
                ?? primeStaffAvailableRoles(
                    $conn,
                    (string) $_SESSION['staff_account_id']
                );
            ?>

            <form class="sidebar-role-switch" action="login.php" method="post">
                <input type="hidden" name="action" value="switch_role">

                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(
                    $_SESSION['role_switch_csrf'] ?? '',
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>">

                <label for="sidebarActiveRole">Active Role</label>

                <?php if ($sidebarStaffRoles): ?>
                    <select id="sidebarActiveRole" name="active_role" onchange="this.form.requestSubmit()">
                        <?php foreach ($sidebarStaffRoles as $roleKey => $roleLabel): ?>
                            <option value="<?= htmlspecialchars(
                                $roleKey,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>" <?= $user_role === $roleKey ? 'selected' : '' ?>>
                                <?= htmlspecialchars(
                                    $roleLabel,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <noscript>
                        <button type="submit">Change Role</button>
                    </noscript>
                <?php else: ?>
                    <span>No assignments yet</span>
                <?php endif; ?>
            </form>
        <?php endif; ?>

        <!-- ONLY THIS MENU AREA SCROLLS -->
        <nav class="menu-container">

            <!-- STUDENT RECORD -->
            <div class="menu-section">

                <button type="button" class="menu-header" aria-expanded="true" aria-controls="sidebarStudentMenu">

                    <span class="menu-title-wrapper">
                        <span class="menu-icon-circle bg-orange">
                            <i class="fa-solid fa-folder" aria-hidden="true"></i>
                        </span>

                        <span class="menu-title">
                            Student Record
                        </span>
                    </span>

                    <i class="fa-solid fa-chevron-down fa-xs" aria-hidden="true"></i>
                </button>

                <ul class="submenu-list" id="sidebarStudentMenu">

                    <li class="submenu-item <?= $current_page === 'dashboard.php' ? 'active' : '' ?>">
                        <a href="dashboard.php">
                            <i class="fa-solid fa-fingerprint"></i>
                            Student Information
                        </a>
                    </li>

                    <!-- Hidden for all Examiners -->
                    <?php if (!$isExaminerSidebar): ?>

                        <li class="submenu-item <?= $current_page === 'research_progress.php' ? 'active' : '' ?>">
                            <a href="research_progress.php">
                                <i class="fa-solid fa-lightbulb"></i>
                                Research Progress
                            </a>
                        </li>

                        <li class="submenu-item <?= $current_page === 'graduation_requirements.php' ? 'active' : '' ?>">
                            <a href="graduation_requirements.php">
                                <i class="fa-solid fa-graduation-cap"></i>
                                Graduation Requirements
                            </a>
                        </li>

                        <li class="submenu-item <?= $current_page === 'research_performance.php' ? 'active' : '' ?>">
                            <a href="research_performance.php">
                                <i class="fa-solid fa-file-invoice"></i>
                                Research Performance Report
                            </a>
                        </li>

                    <?php endif; ?>

                    <?php if ($isAdminSidebar): ?>

                        <li class="submenu-item <?= $current_page === 'review_mapping.php' ? 'active' : '' ?>">
                            <a href="review_mapping.php">
                                <i class="fa-solid fa-chart-column"></i>
                                Review &amp; Mapping
                            </a>
                        </li>

                    <?php endif; ?>

                </ul>
            </div>

            <!-- EXAMINER RECORD -->
            <div class="menu-section">

                <button type="button" class="menu-header" aria-expanded="true" aria-controls="sidebarExaminerMenu">

                    <span class="menu-title-wrapper">
                        <span class="menu-icon-circle bg-blue">
                            <i class="fa-solid fa-id-card" aria-hidden="true"></i>
                        </span>

                        <span class="menu-title">
                            Examiner Record
                        </span>
                    </span>

                    <i class="fa-solid fa-chevron-down fa-xs" aria-hidden="true"></i>
                </button>

                <ul class="submenu-list" id="sidebarExaminerMenu">

                    <li class="submenu-item <?= $current_page === 'examiner_info.php' ? 'active' : '' ?>">
                        <a href="examiner_info.php">
                            <i class="fa-solid fa-book-open"></i>
                            Examiner Information
                        </a>
                    </li>

                </ul>
            </div>

            <!-- ASSESSMENT -->
            <div class="menu-section">

                <button type="button" class="menu-header" aria-expanded="true" aria-controls="sidebarAssessmentMenu">

                    <span class="menu-title-wrapper">
                        <span class="menu-icon-circle bg-teal">
                            <i class="fa-solid fa-comments" aria-hidden="true"></i>
                        </span>

                        <span class="menu-title">
                            Assessment
                        </span>
                    </span>

                    <i class="fa-solid fa-chevron-down fa-xs" aria-hidden="true"></i>
                </button>

                <ul class="submenu-list" id="sidebarAssessmentMenu">

                    <?php if ($isAdminSidebar): ?>
                        <li class="submenu-item <?= $current_page === 'assignment_management.php' ? 'active' : '' ?>">
                            <a href="assignment_management.php">
                                <i class="fa-solid fa-users-gear"></i>
                                Assignment Management
                            </a>
                        </li>
                    <?php endif; ?>
                    <?php
                    $proposalRole = (string) ($_SESSION['user_role'] ?? '');
                    $showProposalDefense = true;

                    if (in_array($proposalRole, ['chair', 'chairperson', 'examiner'], true)) {
                        $showProposalDefense = false;

                        if (isset($conn) && function_exists('loadAssessmentAdminCatalog')) {
                            $proposalCatalog = $GLOBALS['assessmentAdminCatalog']
                                ?? loadAssessmentAdminCatalog($conn, 'proposal');

                            $attemptKey = $proposalRole === 'examiner'
                                ? 'examiner_attempts'
                                : 'chairperson_attempts';

                            $myProposalAttempts = $proposalCatalog[$attemptKey][
                                (string) ($_SESSION['user_id'] ?? '')
                            ] ?? [];

                            $showProposalDefense = !empty($myProposalAttempts);
                        }
                    }
                    ?>

                    <?php if ($showProposalDefense): ?>
                        <li class="submenu-item <?= (
                            $current_page === 'assessment.php' && $sidebarAssessmentType === 'proposal'
                        ) ? 'active' : '' ?>">
                            <a href="assessment.php?type=proposal">
                                <i class="fa-solid fa-file-signature"></i>
                                Proposal Defense
                            </a>
                        </li>
                    <?php endif; ?>
                    <?php
                    $pendingSidebarAssessments = ['Pre-Viva'];
                    $pendingSidebarRole = (string) ($_SESSION['user_role'] ?? '');
                    $pendingSidebarUserId = (string) ($_SESSION['user_id'] ?? '');

                    if (
                        isset($conn)
                        && function_exists('getStudentsByRole')
                        && $pendingSidebarUserId !== ''
                        && in_array($pendingSidebarRole, ['chair', 'chairperson', 'examiner'], true)
                    ):
                        require_once __DIR__ . '/chair_assessment_api.php';

                        foreach ($pendingSidebarAssessments as $pendingAssessment):
                            $assignedStudents = getStudentsByRole(
                                $pendingSidebarRole,
                                $pendingSidebarUserId,
                                $pendingAssessment
                            );

                            $showPendingAssessment = false;

                            foreach ($assignedStudents as $pendingStudentId => $pendingStudent) {
                                if (
                                    $pendingSidebarRole !== 'examiner'
                                    && (string) ($pendingStudent['chairperson_id'] ?? '') !== $pendingSidebarUserId
                                ) {
                                    continue;
                                }

                                $pendingStage = getCurrentAssignmentStage($conn, (string) $pendingStudentId);

                                if (($pendingStage['assessment'] ?? '') === $pendingAssessment) {
                                    $showPendingAssessment = true;
                                    break;
                                }
                            }
                            ?>
                            <?php if ($showPendingAssessment): ?>
                                <li class="submenu-item">
                                    <a href="#" aria-disabled="true" onclick="event.preventDefault();">
                                        <i class="fa-solid fa-file-signature" aria-hidden="true"></i>
                                        <?= htmlspecialchars($pendingAssessment, ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                </li>
                            <?php endif; ?>
                            <?php
                        endforeach;
                    endif;
                    ?>

                    <?php if (
                        !$isExaminerSidebar
                        && !in_array(
                            $_SESSION['user_role'] ?? '',
                            ['chair', 'chairperson'],
                            true
                        )
                    ): ?>
                        <li class="submenu-item <?= $current_page === 'progress_report.php' ? 'active' : '' ?>">
                            <a href="progress_report.php">
                                <i class="fa-solid fa-triangle-exclamation"></i>
                                Progress Report
                            </a>
                        </li>
                    <?php endif; ?>

                    <?php if (false): // Tukar false kepada true bila nak paparkan semula tiga pautan ini. ?>
                        <li class="submenu-item <?= (
                            $current_page === 'upgrading.php' ||
                            ($current_page === 'assessment.php' && $sidebarAssessmentType === 'upgrading')
                        ) ? 'active' : '' ?>">
                            <a href="upgrading.php">
                                <i class="fa-solid fa-arrow-up-right-dots"></i>
                                Upgrading
                            </a>
                        </li>

                        <li class="submenu-item <?= (
                            $current_page === 'pre_viva.php' ||
                            ($current_page === 'assessment.php' && $sidebarAssessmentType === 'pre_viva')
                        ) ? 'active' : '' ?>">
                            <a href="pre_viva.php">
                                <i class="fa-solid fa-book"></i>
                                Pre-Viva
                            </a>
                        </li>

                        <li class="submenu-item <?= (
                            $current_page === 'oral_exam.php' ||
                            ($current_page === 'assessment.php' && $sidebarAssessmentType === 'viva')
                        ) ? 'active' : '' ?>">
                            <a href="oral_exam.php">
                                <i class="fa-solid fa-brain"></i>
                                Oral Examination (Viva Voce)
                            </a>
                        </li>
                    <?php endif; ?>

                </ul>
            </div>

        </nav>

        <!-- LOGOUT IS OUTSIDE THE SCROLLING MENU -->
        <div class="logout-section-container">
            <hr class="logout-divider">

            <a href="index.php?logout=true" class="logout-btn-link">
                <i class="fa-solid fa-arrow-right-from-bracket"></i>
                Logout
            </a>
        </div>

    </div>
</div>

<?php
function renderPrimeSidebarToolbar(): void
{
    ?>
    <div class="prime-sidebar-toolbar">
        <button type="button" class="prime-sidebar-button" aria-controls="prime-sidebar" aria-label="Open menu"
            aria-expanded="false">
            <span class="prime-sidebar-menu-icon" aria-hidden="true"></span>
        </button>
    </div>
    <?php
}
?>
<template id="prime-sidebar-toolbar-template">
    <?php renderPrimeSidebarToolbar(); ?>
</template>

<script>
    (() => {
        const sidebar = document.querySelector('.sidebar-wrapper');
        if (!sidebar) return;

        sidebar.querySelectorAll('.menu-section').forEach(function (section) {
            const header = section.querySelector('button.menu-header');
            const submenu = section.querySelector('.submenu-list');

            if (!header || !submenu) return;

            function setExpanded(expanded) {
                header.setAttribute('aria-expanded', String(expanded));
                submenu.hidden = !expanded;
            }

            // Open the section containing the current page.
            setExpanded(Boolean(submenu.querySelector('.submenu-item.active')));

            header.addEventListener('click', function () {
                const expanded =
                    header.getAttribute('aria-expanded') === 'true';

                setExpanded(!expanded);
            });
        });
    })();

    function initializePrimeSidebar() {
        const sidebar = document.querySelector('.sidebar-wrapper');
        const workspace = document.querySelector('.main-workspace');
        if (!sidebar || !workspace) return;

        const body = document.body;
        if (!document.querySelector('meta[name="viewport"]')) {
            const viewport = document.createElement('meta');
            viewport.name = 'viewport';
            viewport.content = 'width=device-width, initial-scale=1';
            document.head.append(viewport);
        }
        const mobile = window.matchMedia('(max-width: 900px)');
        sidebar.id ||= 'prime-sidebar';

        let toolbar = workspace.querySelector(':scope > .prime-sidebar-toolbar');
        if (!toolbar) {
            toolbar = document.getElementById('prime-sidebar-toolbar-template')
                .content.firstElementChild.cloneNode(true);
            workspace.prepend(toolbar);
        }
        const toggle = toolbar.querySelector('.prime-sidebar-button');
        toggle.setAttribute('aria-controls', sidebar.id);
        toggle.classList.remove('prime-sidebar-button', 'prime-sidebar-edge-toggle');
        toggle.id = 'prime-sidebar-edge-button';

        body.append(toggle);
        toolbar.remove();

        function positionToggle() {
            const panel = sidebar.querySelector('.sidebar-blue-content') || sidebar;
            const edge = panel.getBoundingClientRect().right;
            toggle.style.setProperty('--sidebar-edge', `${edge}px`);
        }

        sidebar.addEventListener('transitionend', positionToggle);

        if ('ResizeObserver' in window) {
            new ResizeObserver(positionToggle).observe(sidebar);
        }
        window.addEventListener('resize', positionToggle);

        const backdrop = document.createElement('div');
        backdrop.className = 'prime-sidebar-backdrop';
        backdrop.setAttribute('aria-hidden', 'true');
        body.append(backdrop);

        const sidebarStorageKey = 'prime.sidebar.desktopCollapsed';
        let desktopExpanded = true;
        try {
            desktopExpanded = sessionStorage.getItem(sidebarStorageKey) !== 'true';
        } catch {
            // The menu still works if browser storage is unavailable.
        }
        let mobileExpanded = false;

        function updateLayout() {
            const isMobile = mobile.matches;
            const expanded = isMobile ? mobileExpanded : desktopExpanded;
            body.classList.toggle('prime-sidebar-open', isMobile && expanded);
            body.classList.toggle('prime-sidebar-collapsed', !isMobile && !expanded);
            sidebar.inert = !expanded;
            workspace.inert = isMobile && expanded;
            toggle.setAttribute('aria-expanded', String(expanded));
            const label = expanded ? 'Close menu' : 'Open menu';
            toggle.textContent = expanded ? '‹' : '›';
            toggle.title = label;
            toggle.setAttribute('aria-label', label);
            positionToggle();
        }

        function closeMobileMenu() {
            if (!mobile.matches || !mobileExpanded) return;
            mobileExpanded = false;
            updateLayout();
            toggle.focus();
        }

        toggle.addEventListener('click', () => {
            if (mobile.matches) {
                mobileExpanded = !mobileExpanded;
                updateLayout();
            } else {
                desktopExpanded = !desktopExpanded;
                try {
                    sessionStorage.setItem(sidebarStorageKey, String(!desktopExpanded));
                } catch {
                    // Keep the current state for this page.
                }
                updateLayout();
            }
        });

        // Choosing a menu page tucks the sidebar away; the › button brings it back.
        sidebar.addEventListener('click', event => {
            const link = event.target.closest('.submenu-item a[href]');
            if (
                !link || event.defaultPrevented || event.button !== 0 ||
                event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ||
                link.target === '_blank'
            ) return;

            if (mobile.matches) {
                mobileExpanded = false;
            } else {
                desktopExpanded = false;
                try {
                    sessionStorage.setItem(sidebarStorageKey, 'true');
                } catch {
                    // The page still opens; the sidebar just stays as it was.
                }
            }
            updateLayout();
        });

        backdrop.addEventListener('click', closeMobileMenu);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') closeMobileMenu();
        });
        mobile.addEventListener('change', () => {
            const wasInSidebar = sidebar.contains(document.activeElement);
            mobileExpanded = false;
            updateLayout();
            if (wasInSidebar && sidebar.inert) toggle.focus();
        });

        body.classList.add('prime-shell');
        updateLayout();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializePrimeSidebar, { once: true });
    } else {
        initializePrimeSidebar();
    }
</script>