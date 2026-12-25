<!-- Account confirmation page. It returns the user to sign-in after five seconds. -->
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PRIME System - Account Created</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">

</head>

<body>

    <div class="outer-border landing-page">

        <div class="landing-container landing-success">

            <img src="images/logouthm.png" class="logo" alt="UTHM Logo">

            <h1 class="system-title">
                Postgraduate Research Integrated Monitoring and Evaluation System (PRIME)
            </h1>

            <div class="auth-card success-card">
                <div class="success-icon-wrapper">
                    <i class="fa-solid fa-check"></i>
                </div>

                <h2 class="success-title">Account Created Successfully!</h2>
                <p class="success-subtitle">Thank You for registering, your account is now ready to use.</p>

                <div class="redirect-text-only">
                    <i class="fa-solid fa-circle-notch fa-spin" style="color: #000080;"></i>
                    <span id="countdown-text">Redirecting to login page in 5 seconds...</span>
                </div>
            </div>

        </div>
    </div>

    <script>
        // Update the countdown before returning to the sign-in page.
        let timeLeft = 5;
        const countdownElement = document.getElementById('countdown-text');

        const countdownTimer = setInterval(function () {
            timeLeft--;

            if (timeLeft <= 0) {
                clearInterval(countdownTimer);
                countdownElement.textContent = 'Redirecting now...';
                window.location.replace('login.php');
                return;
            }

            countdownElement.textContent =
                `Redirecting to login page in ${timeLeft} ${timeLeft === 1 ? 'second' : 'seconds'}...`;
        }, 1000);
    </script>

</body>

</html>