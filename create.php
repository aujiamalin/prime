<?php
// External examiner registration page. Checks form input and creates the account.
require_once __DIR__ . '/db_data.php';

$externalAccountTable = primeStaffMigrationIsActive()
    ? 'external_examiner'
    : 'Examiner';

$email = '';
$error = '';

// Validate and process the registration form.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $emailInput = $_POST['email'] ?? '';
    $email = is_string($emailInput) ? trim($emailInput) : '';
    $password = $_POST['examiner_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (
        !is_string($password) ||
        strlen($password) < 8 ||
        strlen($password) > 72 ||
        strpos($password, "\0") !== false ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !preg_match('/[^A-Za-z0-9]/', $password)
    ) {
        $error = 'Please meet all password requirements.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Password and Confirm Password must match.';
    } else {
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

            $check = $conn->prepare(
                "SELECT examiner_id, examiner_password
                 FROM `$externalAccountTable`
                 WHERE email_address = ?
                   AND examiner_id LIKE 'EX%'
                 LIMIT 2"
            );
            $check->bind_param('s', $email);
            $check->execute();
            $accounts = $check->get_result()->fetch_all(MYSQLI_ASSOC);
            $check->close();

            if (count($accounts) === 0) {
                $error =  'Email not found. Please contact Admin to add your email before registering.';
            } elseif (count($accounts) > 1) {
                $error = 'Duplicate email records found. Please contact Admin.';
            } elseif (
                $accounts[0]['examiner_password'] !== null &&
                $accounts[0]['examiner_password'] !== ''
            ) {
                $error = 'This account is already registered. Please log in.';
            } else {
                $examinerId = $accounts[0]['examiner_id'];

                $update = $conn->prepare(
                    "UPDATE `$externalAccountTable`
                     SET examiner_password = ?
                     WHERE examiner_id = ?
                       AND email_address = ?
                       AND (
                           examiner_password IS NULL
                           OR examiner_password = ''
                       )"
                );
                $update->bind_param(
                    'sss',
                    $password,
                    $examinerId,
                    $email
                );
                $update->execute();
                $registered = $update->affected_rows === 1;
                $update->close();

                if ($registered) {
                    header('Location: create_success.php', true, 303);
                    exit;
                }

                $error = 'Registration could not be completed. Please refresh and try again.';
            }
        } catch (Throwable $exception) {
            error_log('Registration error: ' . $exception->getMessage());
            $error = 'Registration could not be completed. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System - Create Account</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
</head>

<body>
    <div class="outer-border landing-page">
        <a href="login.php" class="back-btn" aria-label="Back to Login">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
        </a>

        <div class="landing-container landing-create">
            <img src="images/logouthm.png" class="logo" alt="UTHM Logo">

            <h1 class="system-title">
                Postgraduate Research Integrated Monitoring and Evaluation System (PRIME)
            </h1>

            <div class="register-form-wrapper">
                <div class="register-header-group">
                    <h2 class="register-header">Create Account</h2>
                    <p class="register-subheader">External Examiner Registration</p>
                </div>

                <?php if ($error !== ''): ?>
                    <div class="register-alert" role="alert">
                        <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                        <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                <?php endif; ?>

                <form method="post" id="registerForm">
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="email">Email Address</label>

                            <div class="input-group">
                                <div class="icon-container">
                                    <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                                </div>

                                <input type="email" id="email" name="email"
                                    value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                                    placeholder="Enter your email address" autocomplete="username" required>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="password">Password</label>

                            <div class="input-group">
                                <div class="icon-container">
                                    <i class="fa-solid fa-lock" aria-hidden="true"></i>
                                </div>

                                <input type="password" name="examiner_password" id="password"
                                    placeholder="Create a password" autocomplete="new-password"
                                    aria-describedby="passwordRequirements" minlength="8" maxlength="72" required>

                                <button type="button" id="togglePassword" class="toggle-password"
                                    aria-label="Show password">
                                    <i class="fa-solid fa-eye-slash" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password">Confirm Password</label>

                            <div class="input-group">
                                <div class="icon-container">
                                    <i class="fa-solid fa-lock" aria-hidden="true"></i>
                                </div>

                                <input type="password" name="confirm_password" id="confirm_password"
                                    placeholder="Confirm your password" autocomplete="new-password" minlength="8"
                                    maxlength="72" required>

                                <button type="button" id="toggleConfirmPassword" class="toggle-password"
                                    aria-label="Show confirm password">
                                    <i class="fa-solid fa-eye-slash" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="form-group">
                            <div class="password-requirements" id="passwordRequirements">
                                <strong>Password requirements:</strong>
                                <ul>
                                    <li id="req-length"><i class="fa-regular fa-circle" aria-hidden="true"></i> At least
                                        8 characters</li>
                                    <li id="req-uppercase"><i class="fa-regular fa-circle" aria-hidden="true"></i> At
                                        least one uppercase letter (A–Z)</li>
                                    <li id="req-number"><i class="fa-regular fa-circle" aria-hidden="true"></i> At least
                                        one number (0–9)</li>
                                    <li id="req-special"><i class="fa-regular fa-circle" aria-hidden="true"></i> At
                                        least one special character (e.g., !, @, #)</li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <div class="register-actions">
                        <button type="submit" class="account-submit-button">
                            Register Account
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const form = document.getElementById('registerForm');
        const passwordInput = document.getElementById('password');
        const confirmPasswordInput = document.getElementById('confirm_password');

        function connectPasswordToggle(buttonId, input, fieldLabel) {
            const button = document.getElementById(buttonId);
            const icon = button.querySelector('i');

            button.addEventListener('click', function () {
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                icon.className = show ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
                button.setAttribute('aria-label', `${show ? 'Hide' : 'Show'} ${fieldLabel}`);
            });
        }

        connectPasswordToggle('togglePassword', passwordInput, 'password');
        connectPasswordToggle('toggleConfirmPassword', confirmPasswordInput, 'confirm password');

        function updateRequirements() {
            const value = passwordInput.value;
            const checks = {
                'req-length': value.length >= 8,
                'req-uppercase': /[A-Z]/.test(value),
                'req-number': /[0-9]/.test(value),
                'req-special': /[^A-Za-z0-9]/.test(value)
            };

            for (const [id, valid] of Object.entries(checks)) {
                const item = document.getElementById(id);
                item.classList.toggle('valid', valid);
                item.querySelector('i').className = valid
                    ? 'fa-solid fa-circle-check'
                    : 'fa-regular fa-circle';
            }

            return Object.values(checks).every(Boolean);
        }

        passwordInput.addEventListener('input', updateRequirements);
        form.addEventListener('submit', function (event) {
            if (!updateRequirements()) {
                event.preventDefault();
                alert('Please meet all password requirements.');
                passwordInput.focus();
            } else if (passwordInput.value !== confirmPasswordInput.value) {
                event.preventDefault();
                alert('Password and Confirm Password must match.');
                confirmPasswordInput.focus();
            }
        });
    </script>
</body>

</html>