# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

PRIME (Postgraduate Research Integrated Monitoring and Evaluation System) is a UTHM portal for postgraduate research students. It is plain procedural PHP with mysqli and no framework, Composer, npm, build step or test suite. Each top-level `*.php` file is either a page or a JSON endpoint. Frontend code is vanilla JS and CSS in `assets/`. Pages use cache-busted `?v=<?= filemtime(...) ?>` links and load Font Awesome and Google Fonts from CDNs.

## Running and checking

- Local: XAMPP at `C:\xampp1`. Open the app at `http://localhost/prime/`. It uses MySQL database `prime_db` as `root` with no password (`db_conn.php`). The schema is **not** in the repo, so infer it from the queries.
- Lint one file: `C:\xampp1\php\php.exe -l path\to\file.php` (PHP 8.2 locally; the code uses 8.x features such as `never`, `??=` and arrow functions).
- Lint all files: `Get-ChildItem *.php | % { C:\xampp1\php\php.exe -l $_.FullName }`
- There are no automated tests. To verify a change, load the page in a browser while logged in with the role in question.

## Deployment

Every push to `main` deploys to production (`.github/workflows/deploy.yml`). It rsyncs the repo over SSH to `/srv/apps/auji/` on a Linux server, leaving out `.git/`, `.github/`, `_backup/` and `CLAUDE.md`. Anything else in the repo root becomes web-accessible, so add an `--exclude` for new non-app files.

The live site is the `prime-app` Docker container (Apache, PHP 8.4, code at `/var/www/html`) behind Caddy. It talks to the `prime-mysql` container, which runs MySQL 8.0 with `lower-case-table-names=1`. `Dockerfile`, `docker-compose.yml`, `docker/` and `.env` exist only on the server. The image copies the code at build time, so the workflow runs `docker compose up -d --build app` after the rsync. Signatures and progress PDFs are stored outside the web root, at `dirname(__DIR__, 2)/prime_private_uploads/{proposal,progress}`. That is `C:\xampp1\prime_private_uploads` on XAMPP and `/var/prime_private_uploads` in the container, where the `prime-private-uploads` Docker volume is mounted, so files survive rebuilds. The database stores only file names, so moving data between environments means copying this folder too. `db_conn.php` must keep reading `DB_HOST`/`DB_USERNAME`/`DB_PASSWORD`/`DB_DATABASE` from the environment, falling back to the XAMPP defaults. **Committing to main is a production release.** Never commit `db_conn.php` credential changes made for local work.

**Table-name case:** production MySQL ignores case (`lower-case-table-names=1`), so the mix of `Student`/`student` and `Examiner`/`examiner` in the code works there. Still, prefer lowercase names in new SQL so the code also runs on a default case-sensitive Linux MySQL. `bootAssessmentHistory()` creates temporary tables under both `Examiner` and `examiner` in case the server is case-sensitive.

**Production MySQL is strict** (MySQL 8 defaults include `NO_ZERO_DATE`), whereas XAMPP accepts `0000-00-00` dates. Some existing rows hold zero dates, so code that copies rows must allow for them.

## Architecture

### Shared includes
- `db_conn.php` creates the global `$conn` (mysqli).
- `db_data.php` is the shared data layer that nearly every page includes. **It has side effects when included at the top level.** When the current script is `assessment.php`, it loads the admin catalog into `$GLOBALS`, may send a 303 redirect for student and supervisor users to the latest reviewed attempt, and runs `bootAssessmentHistory($conn)` at the bottom.
- `assessment_period.php` holds the schedule and deadline helpers. All time logic uses `Asia/Kuala_Lumpur`.
- `assessment_rubric.php` handles loading rubrics, snapshots, marks calculation and recommendations.
- `sidebar.php` is the role-aware navigation, included by every logged-in page. It expects a `.main-workspace` element.
- `student_selector.php` provides the student dropdown used on record pages.
- Several files (`chair_assessment_api.php`, `manage_assessment_period.php`, `save_assessment_draft.php`, `finalize_assessment.php`, `progress_report_api.php`, `review_mapping.php`) are both libraries and endpoints. Request handling runs only when the file is the executing script, for example `realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__`. Other files `require_once` them for their functions.

### Auth and roles
- Session keys are `user_logged_in`, `user_id`, `user_role`, `user_name`, and for staff also `staff_account_id`.
- Roles: `student`, `supervisor`, `chair`/`chairperson` (both spellings appear; check for both), `examiner`, `admin`.
- **Staff migration duality:** `primeStaffMigrationIsActive()` checks whether `supervisor` is a SQL VIEW.
  - If it is, the newer layout is in use: one `staff` table (`SF…` IDs) and an `external_examiner` table (`EX…` IDs). Staff switch between their active roles through the sidebar form, handled by the `switch_role` POST in `login.php`.
  - If not, the legacy per-role tables (`Supervisor`, `Chairperson`, `Examiner`, `admin`) are used.
  - Legacy and new IDs are mapped by `primeStaffCanonicalId()`/`primeStaffLegacyId()`. Writes go through `primeExaminerWriteSql()`. Code that touches accounts must work under both layouts.

### Assessment model
- `assessment_config.php` defines assessment types: storage table names, schedule keys, grade thresholds, and the rubric file for each faculty (`proposal_rubric.php` is STE, `proposal_rubric_social.php` is social sciences). Only `proposal` (Proposal Defense) is live. Upgrading, Pre-Viva and Viva are stubbed or hidden (see the `if (false)` block in `sidebar.php`).
- Table names in SQL are interpolated from config and always checked against `/^[A-Za-z_][A-Za-z0-9_]*$/` first. Keep that check, and never take a table name from request data.
- Core tables:
  - `examiner_assignment` links student, examiner, assessment_type and attempt_no.
  - `assessments` holds one row per assignment; `assessment_marks` holds its per-criterion marks.
  - `assessment_approvals` holds the chairperson decision and admin review (`admin_status` is pending, approved or returned) and stores JSON in `chair_details`.
- **Attempts:** each student and assessment type has numbered attempts.
  - Writers must call `assertAssessmentAttemptEditable()`, which locks the student row `FOR UPDATE` and checks that the posted `attempt_no` matches.
  - An attempt is locked once `admin_status` is approved or returned.
  - `beginNextAssessmentAttempt()` freezes the old attempt and copies examiner assignments into a new one.
- **Freezing and history:** `freezeAssessmentAttempt()` saves a snapshot of identities, rubric, config and periods into `chair_details._frozen`. Credential fields are stripped from the snapshot.
- **Viewing a past attempt:** when `?attempt_no=` is present on GET to `assessment.php`, `assessment_attachment.php` or `chair_assessment_api.php`, `bootAssessmentHistory()` shadows the real tables with **MySQL TEMPORARY TABLEs** filled from the snapshot. The existing page code then renders the history without changes. In that state `$GLOBALS['assessmentFrozenRead']` is set, and the page must stay read-only.
- `renderAssessmentAttemptClient()` emits a JS `fetch` wrapper. It adds `attempt_no` to POSTs sent to the assessment endpoints and blocks writes while viewing a frozen attempt.
- **Proposal Defense windows:** Examiners mark criteria A–K during the early period and L–M only on the presentation day (`proposalCriterionIsEditable`, `getProposalExaminerWindow`). The chairperson has a separate schedule key.
- **Periods table:**
  - `assessment_periods` keys rows by `assessment_type` + `student_id` + `semester_key`.
  - `student_id = ''` marks a global or shared period.
  - The academic calendar is stored there as `assessment_type = 'Academic Semester'` with keys like `sem1_2025_2026`.

### Progress Report
This is a separate flow per semester (`progress_report.php`, `progress_report_api.php`, `progress_rubric.php`, `assets/progress_report_workflow.js`). The student fills it in, the supervisor reviews it, and it is then approved. It uses tables `progress_reports`/`progress_report_marks` and `student_semester_registrations`, keyed by academic session and semester number rather than by attempt.

## Conventions
- Use prepared statements. `assessmentRows()` and `assessmentExecute()` in `db_data.php` are the compact helpers; they bind every parameter as a string. The legacy login branch still builds SQL by string interpolation.
- JSON endpoints set `Content-Type: application/json` and reply with `{success, message, ...}` through a local helper such as `sendProposalResponse` or `primeChairReply`. Business-rule errors are raised as `DomainException` with an HTTP status code, often 409.
- User-facing text is English. Some code comments and rubric labels are in Malay.
- `_backup/` is denied by `.htaccess` and is not deployed.
