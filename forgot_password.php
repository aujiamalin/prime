<?php
// Forgot Password page. Handles the email form and displays the password reset result.
session_start();
require_once __DIR__ . '/db_conn.php';
require_once __DIR__ . '/db_data.php';

$email = '';
$error_message = '';
$passwordUpdated = false;

$_SESSION['forgot_csrf'] ??= bin2hex(random_bytes(32));

function primeFindAccountByEmail(mysqli $conn, string $email): ?array
{
    $targets = [
        [
            'table' => 'staff',
            'id_column' => 'staff_id',
            'email_column' => 'email_address',
            'password_column' => 'staff_password',
        ],
        [
            'table' => 'external_examiner',
            'id_column' => 'examiner_id',
            'email_column' => 'email_address',
            'password_column' => 'examiner_password',
        ],
    ];

    foreach ($targets as $target) {
        $table = $target['table'];
        $idCol = $target['id_column'];
        $emailCol = $target['email_column'];
        $passCol = $target['password_column'];

        $colCheck = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$emailCol'");
        if (!$colCheck || $colCheck->num_rows === 0) {
            continue;
        }

        $stmt = $conn->prepare(
            "SELECT `$idCol` AS account_id, `$emailCol` AS account_email
             FROM `$table`
             WHERE LOWER(`$emailCol`) = LOWER(?)
             LIMIT 1"
        );

        if (!$stmt) {
            continue;
        }

        $stmt->bind_param('s', $email);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row) {
            return [
                'table' => $table,
                'id_column' => $idCol,
                'id_value' => (string) $row['account_id'],
                'password_column' => $passCol,
                'email' => (string) $row['account_email'],
            ];
        }
    }

    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    unset($_SESSION['forgot_reset_target']);
} else {
    $csrf = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($csrf) || !hash_equals($_SESSION['forgot_csrf'], $csrf)) {
        $error_message = 'Please refresh the page and try again.';
    } elseif ($action === 'continue') {
        unset($_SESSION['forgot_reset_target']);

        $emailInput = $_POST['email'] ?? '';
        $email = is_string($emailInput) ? trim($emailInput) : '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_message = 'Please enter a valid email address.';
        } else {
            $account = primeFindAccountByEmail($conn, $email);

            if ($account === null) {
                $error_message = 'No account found for the email address entered.';
            } else {
                $_SESSION['forgot_reset_target'] = $account;
                $email = $account['email'];
            }
        }
    } elseif ($action === 'reset') {
        $target = $_SESSION['forgot_reset_target'] ?? null;

        if (
            !is_array($target)
            || empty($target['table'])
            || empty($target['id_column'])
            || !isset($target['id_value'])
            || empty($target['password_column'])
        ) {
            $error_message = 'Session expired. Please enter your email address again.';
        } else {
            $email = (string) ($target['email'] ?? '');
            $password = $_POST['new_password'] ?? '';
            $confirmation = $_POST['confirm_password'] ?? '';

            if (!is_string($password) || !is_string($confirmation)) {
                $error_message = 'Please enter a valid password.';
            } elseif ($password !== $confirmation) {
                $error_message = 'Passwords do not match.';
            } elseif (
                strlen($password) > 72
                || strpos($password, "\0") !== false
                || !preg_match('/\A.{8,}\z/us', $password)
                || !preg_match('/[A-Z]/', $password)
                || !preg_match('/[0-9]/', $password)
                || !preg_match('/[^A-Za-z0-9\s]/u', $password)
            ) {
                $error_message = 'Please meet all the password requirements.';
            } else {
                $table = $target['table'];
                $idCol = $target['id_column'];
                $idVal = $target['id_value'];
                $passCol = $target['password_column'];

                // The pilot flow stores the submitted password as plain
                $plainPassword = $password;

                $stmt = $conn->prepare(
                    "UPDATE `$table`
                     SET `$passCol` = ?
                     WHERE `$idCol` = ?
                     LIMIT 1"
                );
                $stmt->bind_param('ss', $plainPassword, $idVal);
                $stmt->execute();

                if ($stmt->errno === 0) {
                    $passwordUpdated = true;
                    unset($_SESSION['forgot_reset_target']);
                } else {
                    $error_message = 'Unable to update the password. Please try again.';
                }
                $stmt->close();
            }
        }
    }
}

$activeTarget = $_SESSION['forgot_reset_target'] ?? null;
$showResetForm = !$passwordUpdated && is_array($activeTarget);
if ($showResetForm && $email === '') {
    $email = (string) ($activeTarget['email'] ?? '');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System - Forgot Password</title>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
</head>

<body>
    <main class="outer-border forgot-page landing-page">
        <a href="login.php" class="back-btn" aria-label="Back to Login">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
        </a>

        <div class="forgot-brand">
            <img src="images/logouthm.png" class="logo" alt="UTHM Logo">
            <p class="system-title">
                Postgraduate Research Integrated Monitoring and Evaluation System (PRIME)
            </p>
        </div>

        <section class="forgot-wrapper" aria-labelledby="forgotTitle">
            <h1 class="forgot-title" id="forgotTitle">
                <?= $passwordUpdated
                    ? 'Password Updated'
                    : ($showResetForm ? 'Set New Password' : 'Forgot Password?') ?>
            </h1>

            <?php if ($passwordUpdated): ?>
                <p class="forgot-subtitle">
                    Password updated successfully. Please log in with your new password.
                </p>
                <a href="login.php" class="account-submit-button">Back to Login</a>
            <?php else: ?>
                <p class="forgot-subtitle">
                    <?= $showResetForm
                        ? 'Enter and confirm your new password.'
                        : 'Enter the email address associated with your account to continue.' ?>
                </p>

                <?php if ($error_message !== ''): ?>
                    <div class="register-alert" role="alert">
                        <p><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                <?php endif; ?>

                <form method="post">
                    <input type="hidden" name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['forgot_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="<?= $showResetForm ? 'reset' : 'continue' ?>">

                    <?php if ($showResetForm): ?>
                        <input type="hidden" name="reset_email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>">
                        <label class="forgot-label" for="newPassword">New Password</label>
                        <div class="input-group">
                            <div class="icon-container" aria-hidden="true">
                                <i class="fa-solid fa-lock"></i>
                            </div>
                            <input type="password" id="newPassword" name="new_password" placeholder="Create a password"
                                autocomplete="new-password" minlength="8" required>
                            <button type="button" class="toggle-password" aria-label="Show new password"
                                aria-controls="newPassword" data-password-toggle>
                                <i class="fa-solid fa-eye-slash" aria-hidden="true"></i>
                            </button>
                        </div>

                        <label class="forgot-label" for="confirmPassword">Confirm Password</label>
                        <div class="input-group">
                            <div class="icon-container" aria-hidden="true">
                                <i class="fa-solid fa-lock"></i>
                            </div>
                            <input type="password" id="confirmPassword" name="confirm_password"
                                placeholder="Confirm your password" autocomplete="new-password" minlength="8" required>
                            <button type="button" class="toggle-password" aria-label="Show confirmation password"
                                aria-controls="confirmPassword" data-password-toggle>
                                <i class="fa-solid fa-eye-slash" aria-hidden="true"></i>
                            </button>
                        </div>
                        <div id="resetPasswordMismatch" class="register-alert" role="alert" style="display: none;">
                            <p>Passwords do not match.</p>
                        </div>
                        <div class="password-requirements" id="resetPasswordRequirements">
                            <strong>Password requirements:</strong>
                            <ul>
                                <li data-rule="length">
                                    <i class="fa-regular fa-circle" aria-hidden="true"></i>
                                    At least 8 characters
                                </li>
                                <li data-rule="uppercase">
                                    <i class="fa-regular fa-circle" aria-hidden="true"></i>
                                    At least one uppercase letter (A–Z)
                                </li>
                                <li data-rule="number">
                                    <i class="fa-regular fa-circle" aria-hidden="true"></i>
                                    At least one number (0–9)
                                </li>
                                <li data-rule="special">
                                    <i class="fa-regular fa-circle" aria-hidden="true"></i>
                                    At least one special character (e.g., !, @, #)
                                </li>
                            </ul>
                        </div>
                    <?php else: ?>
                        <label class="forgot-label" for="resetEmail">Email Address</label>
                        <div class="input-group">
                            <div class="icon-container">
                                <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                            </div>
                            <input type="email" id="resetEmail" name="email"
                                value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter your registered email" autocomplete="email" required>
                        </div>
                    <?php endif; ?>

                    <div class="register-actions">
                        <?php if ($showResetForm): ?>
                            <button type="submit" class="account-submit-button">
                                Reset Password
                            </button>
                        <?php else: ?>
                            <button type="submit" class="forgot-continue">
                                Continue <span aria-hidden="true">→</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    </main>
    <script>
        (() => {
            const password = document.getElementById('newPassword');
            const confirmation = document.getElementById('confirmPassword');
            const message = document.getElementById('resetPasswordMismatch');

            if (!password || !confirmation || !message || !password.form) return;

            password.form.addEventListener('submit', event => {
                const value = password.value;
                let error = '';
                let field = password;

                if (value === '') {
                    error = 'Please enter your new password.';
                } else if (confirmation.value === '') {
                    error = 'Please confirm your new password.';
                    field = confirmation;
                } else if (value !== confirmation.value) {
                    error = 'Passwords do not match.';
                    field = confirmation;
                } else if (
                    Array.from(value).length < 8
                    || new TextEncoder().encode(value).length > 72
                    || !/[A-Z]/.test(value)
                    || !/[0-9]/.test(value)
                    || !/[^A-Za-z0-9\s]/.test(value)
                ) {
                    error = 'Please meet all the password requirements.';
                }

                if (!error) return;

                event.preventDefault();
                message.querySelector('p').textContent = error;
                message.style.display = '';
                field.setAttribute('aria-invalid', 'true');
                field.focus();
            });

            [password, confirmation].forEach(input => {
                input.addEventListener('input', () => {
                    message.style.display = 'none';
                    password.removeAttribute('aria-invalid');
                    confirmation.removeAttribute('aria-invalid');
                });
            });
        })();
    </script>
    <script>
        document.querySelectorAll('[data-password-toggle]').forEach(button => {
            const input = document.getElementById(button.getAttribute('aria-controls'));
            const icon = button.querySelector('i');
            const label = button.getAttribute('aria-label').replace(/^Show /, '');

            button.addEventListener('click', () => {
                const showPassword = input.type === 'password';
                input.type = showPassword ? 'text' : 'password';
                button.setAttribute('aria-label', `${showPassword ? 'Hide' : 'Show'} ${label}`);
                icon.classList.toggle('fa-eye', showPassword);
                icon.classList.toggle('fa-eye-slash', !showPassword);
            });
        });

        const resetPasswordInput = document.getElementById('newPassword');
        const resetPasswordRules = document.getElementById('resetPasswordRequirements');

        if (resetPasswordInput && resetPasswordRules) {
            const checks = {
                length: value => Array.from(value).length >= 8,
                uppercase: value => /[A-Z]/.test(value),
                number: value => /[0-9]/.test(value),
                special: value => /[^A-Za-z0-9\s]/.test(value)
            };

            function updateResetPasswordRequirements() {
                resetPasswordRules.querySelectorAll('[data-rule]').forEach(item => {
                    const passed = checks[item.dataset.rule](resetPasswordInput.value);
                    const icon = item.querySelector('i');

                    item.classList.toggle('valid', passed);
                    icon.classList.toggle('fa-circle', !passed);
                    icon.classList.toggle('fa-circle-check', passed);
                });
            }

            resetPasswordInput.addEventListener('input', updateResetPasswordRequirements);
            updateResetPasswordRequirements();
        }
    </script>
</body>

</html>