<?php
// PRIME sign-in page. Checks credentials and starts the user's session.
session_start();
include('db_conn.php');
require_once __DIR__ . '/db_data.php';

// Set the initial form values and error state.
$user_error = false;
$pass_error = false;
$error_msg = '';
$placeholder_text = 'ID / Email Address';
$typed_username = '';

// Remove cookies left by the old Remember Me option.
foreach (['remember_username', 'remember_password'] as $cookieName) {
    if (isset($_COOKIE[$cookieName])) {
        setcookie($cookieName, '', time() - 3600, '/');
    }
}
// Look up an account for the legacy sign-in flow.
// Function untuk check user dalam table
function checkUser($conn, $sql, $password_column, $role_name, $id_column, $name_column)
{
    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        $user_data = $result->fetch_assoc();

        return [
            'found' => true,
            'role' => $role_name,
            'data' => $user_data,
            'password_column' => $password_column,
            'id_column' => $id_column,
            'name_column' => $name_column
        ];
    }

    return ['found' => false];
}
function primeActivateAccount(
    array $account,
    string $role,
    array $roles = []
): void {
    session_regenerate_id(true);
    $_SESSION = [];

    $_SESSION['user_logged_in'] = true;
    $_SESSION['user_id'] = $account['id'];
    $_SESSION['user_name'] = $account['name'];
    $_SESSION['user_role'] = $role;
    $_SESSION['email_address'] = $account['email'] ?? '';
    $_SESSION['show_assessment_reminder'] = true;

    if (!empty($account['is_staff'])) {
        $_SESSION['staff_account_id'] = $account['id'];
        $_SESSION['staff_roles'] = $roles;
        $_SESSION['role_switch_csrf'] = bin2hex(random_bytes(32));
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && primeStaffMigrationIsActive()
) {
    if (($_POST['action'] ?? '') === 'switch_role') {
        $staffId = $_SESSION['staff_account_id'] ?? '';
        $token = $_POST['csrf_token'] ?? null;
        $nextRole = $_POST['active_role'] ?? null;

        if (
            empty($_SESSION['user_logged_in'])
            || !is_string($staffId)
            || $staffId === ''
            || !is_string($token)
            || !is_string($nextRole)
            || empty($_SESSION['role_switch_csrf'])
            || !hash_equals($_SESSION['role_switch_csrf'], $token)
        ) {
            http_response_code(403);
            exit('Please log in again.');
        }

        $stmt = $conn->prepare(
            'SELECT staff_id, staff_name, email_address
             FROM staff WHERE staff_id = ?'
        );

        $stmt->bind_param('s', $staffId);
        $stmt->execute();
        $staff = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $roles = $staff
            ? primeStaffAvailableRoles($conn, $staffId)
            : [];

        if (!isset($roles[$nextRole])) {
            http_response_code(403);
            exit('This role is not assigned to your account.');
        }

        primeActivateAccount([
            'id' => $staffId,
            'name' => $staff['staff_name'],
            'email' => $staff['email_address'],
            'is_staff' => true
        ], $nextRole, $roles);

        header('Location: dashboard.php');
        exit;
    }

    $username = is_string($_POST['username'] ?? null)
        ? trim($_POST['username'])
        : '';

    $password = is_string($_POST['password'] ?? null)
        ? $_POST['password']
        : '';

    $typed_username = $username;

    $accounts = [
        [
            'student',
            'student_id',
            'student_name',
            'student_password',
            'student'
        ],
        [
            'staff',
            'staff_id',
            'staff_name',
            'staff_password',
            'staff'
        ],
        [
            'external_examiner',
            strpos($username, '@') !== false
            ? 'email_address'
            : 'examiner_id',
            'examiner_name',
            'examiner_password',
            'examiner'
        ],
        [
            'admin',
            'staff_id',
            'admin_name',
            'admin_password',
            'admin'
        ]
    ];

    $matched = null;

    foreach ($accounts as $definition) {
        [
            $table,
            $lookupColumn,
            $nameColumn,
            $passwordColumn,
            $accountRole
        ] = $definition;

        $stmt = $conn->prepare(
            "SELECT *
             FROM `$table`
             WHERE `$lookupColumn` = ?
             LIMIT 1"
        );

        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row) {
            $matched = $definition;
            break;
        }
    }

    $validPassword = false;

    if ($matched) {
        $stored = (string) ($row[$passwordColumn] ?? '');

        $validPassword = $stored !== '' && (
            !empty(password_get_info($stored)['algo'])
            ? password_verify($password, $stored)
            : hash_equals($stored, $password)
        );
    }

    if ($validPassword) {
        $idColumn = $accountRole === 'student'
            ? 'student_id'
            : (
                $accountRole === 'examiner'
                ? 'examiner_id'
                : 'staff_id'
            );

        $isStaff = $accountRole === 'staff';

        $roles = $isStaff
            ? primeStaffAvailableRoles(
                $conn,
                (string) $row[$idColumn]
            )
            : [];

        $activeRole = $isStaff
            ? (string) (array_key_first($roles) ?? 'staff')
            : $accountRole;

        primeActivateAccount([
            'id' => (string) $row[$idColumn],
            'name' => (string) $row[$nameColumn],
            'email' => $row['email_address'] ?? '',
            'is_staff' => $isStaff
        ], $activeRole, $roles);

        header('Location: dashboard.php');
        exit;
    }

    $error_msg = 'Invalid ID or Email Address and Password!';
    $user_error = true;
    $pass_error = true;
}

// Handle sign-in when the staff account migration is inactive.
if (
    $_SERVER["REQUEST_METHOD"] == "POST"
    && !primeStaffMigrationIsActive()
) {

    $username = mysqli_real_escape_string($conn, $_POST['username']);
    $password = is_string($_POST['password'] ?? null)
        ? $_POST['password']
        : '';

    $typed_username = $username;

    $matched_user = ['found' => false];

    // 1. Check Student
    $sql = "SELECT * FROM `student`
            WHERE `student_id` = '$username' 
            LIMIT 1";

    $matched_user = checkUser(
        $conn,
        $sql,
        'student_password',
        'student',
        'student_id',
        'student_name'
    );


    // 2. Check Supervisor
    if (!$matched_user['found']) {
        $sql = "SELECT * FROM `Supervisor` 
                WHERE `staff_id` = '$username' 
                LIMIT 1";

        $matched_user = checkUser(
            $conn,
            $sql,
            'supervisor_password',
            'supervisor',
            'staff_id',
            'supervisor_name'
        );
    }


    // 3. Check Chairperson
    if (!$matched_user['found']) {
        $sql = "SELECT * FROM `Chairperson` 
                WHERE `staff_id` = '$username' 
                LIMIT 1";

        $matched_user = checkUser(
            $conn,
            $sql,
            'chairperson_password',
            'chairperson',
            'staff_id',
            'chairperson_name'
        );
    }


    // 4. Check Examiner
    if (!$matched_user['found']) {

        if (strpos($username, '@') !== false) {
            $sql = "SELECT * FROM `Examiner` 
                    WHERE `email_address` = '$username' 
                    LIMIT 1";
        } else {
            $sql = "SELECT * FROM `Examiner` 
                    WHERE `examiner_id` = '$username' 
                    LIMIT 1";
        }

        $matched_user = checkUser(
            $conn,
            $sql,
            'examiner_password',
            'examiner',
            'examiner_id',
            'examiner_name'
        );
    }


    // 5. Check Faculty / CGS Admin
    if (!$matched_user['found']) {
        $sql = "SELECT * FROM `admin`
                WHERE `staff_id` = '$username' 
                LIMIT 1";

        $matched_user = checkUser(
            $conn,
            $sql,
            'admin_password',
            'admin',
            'staff_id',
            'admin_name'
        );
    }
    // Check the password for the account found in the legacy tables.
    if ($matched_user['found']) {

        $user_data = $matched_user['data'];
        $db_password = $user_data[$matched_user['password_column']];

        $storedPassword = (string) $db_password;
        $isHashed = !empty(password_get_info($storedPassword)['algo']);

        if (
            $storedPassword !== '' && (
                $isHashed
                ? password_verify($password, $storedPassword)
                : hash_equals($storedPassword, $password)
            )
        ) {

            $_SESSION['user_logged_in'] = true;
            $_SESSION['user_role'] = $matched_user['role'];
            $_SESSION['user_id'] = $user_data[$matched_user['id_column']];
            $_SESSION['user_name'] = $user_data[$matched_user['name_column']];

            if (isset($user_data['email_address'])) {
                $_SESSION['email_address'] = $user_data['email_address'];
            }
            $_SESSION['show_assessment_reminder'] = true;

            header("Location: dashboard.php");
            exit();

        } else {
            $error_msg = "Invalid Password!";
            $pass_error = true;
        }

    } else {
        $error_msg = "Invalid ID or Email Address and Password!";
        $user_error = true;
        $pass_error = true;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System - Login</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">

</head>

<body>

    <div class="outer-border landing-page">
        <a href="index.php" class="back-btn">
            <i class="fa-solid fa-arrow-left"></i>
        </a>
        <div class="landing-container landing-login">

            <img src="images/logouthm.png" class="logo" alt="UTHM Logo">

            <h1 class="system-title">
                Postgraduate Research Integrated Monitoring and Evaluation System (PRIME)
            </h1>

            <div class="login-form-wrapper">
                <h2 class="login-header">Login</h2>

                <?php if (!empty($error_msg)): ?>
                    <div class="error-text-container">
                        <i class="fa-solid fa-circle-exclamation"></i> <?php echo $error_msg; ?>
                    </div>
                <?php endif; ?>

                <form action="login.php" method="POST">

                    <div class="input-group"
                        style="<?php echo $user_error ? 'border: 2px solid #D9383A; background-color: #FCE8E6;' : ''; ?>">
                        <div class="icon-container">
                            <i class="fa-solid fa-user" style="<?php echo $user_error ? 'color: #D9383A;' : ''; ?>"></i>
                        </div>
                        <input type="text" name="username" placeholder="<?php echo $placeholder_text; ?>"
                            value="<?php echo htmlspecialchars($typed_username); ?>" required>
                    </div>

                    <div class="input-group"
                        style="<?php echo $pass_error ? 'border: 2px solid #D9383A; background-color: #FCE8E6;' : ''; ?>">
                        <div class="icon-container">
                            <i class="fa-solid fa-lock" style="<?php echo $pass_error ? 'color: #D9383A;' : ''; ?>"></i>
                        </div>
                        <input type="password" name="password" id="passwordField" placeholder="Password"
                            autocomplete="current-password" required>

                        <button type="button" class="toggle-password" id="togglePasswordBtn"
                            onclick="togglePasswordVisibility()">
                            <i class="fa-solid fa-eye-slash" id="eyeIcon"
                                style="<?php echo $pass_error ? 'color: #D9383A;' : ''; ?>"></i>
                        </button>
                    </div>

                    <div class="form-options">
                        <a href="forgot_password.php" class="forgot-link" style="margin-inline-start: auto;">
                            Forgot password
                        </a>
                    </div>

                    <div class="register-actions">
                        <button type="submit" class="account-submit-button">
                            Login
                        </button>
                    </div>
                </form>

                <div class="create-account-container">
                    <a href="create.php" class="create-account">Create Account</a>
                </div>
            </div>

        </div>
    </div>

    <script>
        function togglePasswordVisibility() {
            const passwordField = document.getElementById('passwordField');
            const toggleButton = document.getElementById('togglePasswordBtn');
            const eyeIcon = document.getElementById('eyeIcon');

            if (passwordField.value === '') {
                passwordField.focus();
                return;
            }

            const showPassword = passwordField.type === 'password';

            passwordField.type = showPassword ? 'text' : 'password';
            eyeIcon.classList.toggle('fa-eye', showPassword);
            eyeIcon.classList.toggle('fa-eye-slash', !showPassword);
            toggleButton.setAttribute(
                'aria-label',
                showPassword ? 'Hide password' : 'Show password'
            );
        }
    </script>

</body>

</html>
