<?php
// PRIME landing page. It also handles logout requests from the sidebar.
session_start();
// Clear the login session and return to the landing page.
if (isset($_GET['logout'])) {
    session_unset();
    session_destroy();
    header("Location: index.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet"
      href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">

</head>

<body>
    <div class="outer-border landing-page">
        <!-- Landing page content: UTHM logo, login link, and PRIME introduction. -->
        <div class="landing-container landing-home">
            <img src="images/logouthm.png" class="logo" alt="UTHM Logo">
            <h1 class="system-title">
                Postgraduate Research Integrated Monitoring and Evaluation System (PRIME)
            </h1>

            <div class="auth-card home-card">
                <div class="login-box">
                    <a href="login.php">
                        <button class="login-btn">LOGIN</button>
                    </a>
                </div>

                <div class="welcome-section">
                    <h2>Welcome to the Postgraduate Research Integrated Monitoring and Evaluation System (PRIME)</h2>
                    <p>
                        PRIME is a centralized one-stop portal for Universiti Tun Hussein Onn Malaysia (UTHM) postgraduate
                        candidates in research mode, designed to support continuous assessment, structured monitoring, and
                        systematic evaluation of research progress. The system enables transparent tracking of milestones,
                        supervisory feedback, and performance records throughout the candidature period, ensuring effective
                        governance, academic accountability, and timely completion of postgraduate research.
                    </p>
                </div>
            </div>
        </div>
    </div>
</body>

</html>
