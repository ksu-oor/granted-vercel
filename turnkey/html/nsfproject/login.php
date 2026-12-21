<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/10/26
 * Time: 11:48 AM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/
include 'assets/nsfproject/start/init.php';
include 'assets/nsfproject/start/noLoginNeeded.php';
use Matomo\Ini\IniReader;
use Nsfproject\helper\helper;
use Nsfproject\helper\logger;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\deviceCookie;
use Nsfproject\helper\throttle;
use Nsfproject\helper\throttleUnavailable;
use Nsfproject\models\user;

$logger = logger::getInstance();

if (isset($_GET['return'])) {
    // Only same-site paths: "?return=https://evil.example" must not redirect off-site.
    $_SESSION['return'] = helper::safeLocalPath((string)$_GET['return']);
}
$action = is_string($_POST['submit'] ?? null) ? $_POST['submit'] : '';
$postedEmail = is_string($_POST['email'] ?? null) ? $_POST['email'] : null;
if ($action === 'Login' && $postedEmail !== null) {
    $email = filter_var(trim($postedEmail), FILTER_SANITIZE_EMAIL);
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $dbh=dbModel::getInstance();
    $user = new user($dbh);
    // attemptLogin() counts failures and refuses further tries once a limit
    // is reached. A browser that has logged in to the account before sends a
    // device cookie and is counted separately, so it can't be locked out by
    // other people's failures.
    try {
        $result = $user->attemptLogin($email, $password, helper::clientIp(), deviceCookie::fromRequest());
    } catch (throttleUnavailable $e) {
        // The attempt couldn't be counted (already logged). Refuse it:
        // otherwise passwords could be guessed without limit.
        $result = null;
    }
    if ($result === user::LOGIN_OK) {
        $user->setSession();
        deviceCookie::issue($user->getId());

        $logger->writeErrors();
        if (isset($_SESSION['return'])) {
            $return = helper::safeLocalPath((string)$_SESSION['return']);
            unset($_SESSION['return']);
            header("Location: $return");
            exit;
        } else {
            header("Location: ". WEB_PATH . "/");
            exit;
        }
    } elseif ($result === user::LOGIN_THROTTLED) {
        $minutes = max(1, (int)ceil($user->getRetryAfter() / 60));
        http_response_code(429);
        header('Retry-After: ' . $user->getRetryAfter());
        echo "<p class='error'>Too many failed login attempts. Please wait about {$minutes} minute" . ($minutes === 1 ? '' : 's') . " and try again, or use Forgot Password to set a new password now.</p>";
    } elseif ($result === null) {
        http_response_code(503);
        echo "<p class='error'>Sign-in is temporarily unavailable. Please try again in a few minutes; if this continues, contact the site administrator.</p>";
    } else {
        $logger->logErrorMessage("Login failed for email: $email");
        $logger->writeErrors();
        echo "<p class='error'>Invalid email or password. Please try again.</p>";
    }
} else if ($action === 'Send Reset Link' && $postedEmail !== null) {
    $email = filter_var(trim($postedEmail), FILTER_SANITIZE_EMAIL);
    $dbh= dbModel::getInstance();
    $user = new user($dbh);
    try {
        $accepted = $user->requestPasswordReset($email, helper::clientIp());
    } catch (throttleUnavailable $e) {
        $accepted = null;
    }
    if ($accepted === true) {
        // The same answer whether or not the address has an account, and
        // whether or not an email went out just now.
        echo "<p class='success'>If that email address has an account, a password reset link has been sent to it. Links are sent at most once every " . (int)(throttle::LIMITS['reset_account'][1] / 60) . " minutes; if you asked recently, use the newest email.</p>";
    } elseif ($accepted === null) {
        http_response_code(503);
        echo "<p class='error'>Password reset is temporarily unavailable. Please try again in a few minutes; if this continues, contact the site administrator.</p>";
    } else {
        $minutes = max(1, (int)ceil($user->getRetryAfter() / 60));
        http_response_code(429);
        header('Retry-After: ' . $user->getRetryAfter());
        echo "<p class='error'>Too many password reset requests. Please wait about {$minutes} minute" . ($minutes === 1 ? '' : 's') . " and try again.</p>";
    }
}
?>

<?php
$forgotPassword = isset($_GET['forgotPassword']) && $_GET['forgotPassword'] === '1';
?>

<div class="login-container">
     <?php if ($forgotPassword): ?>
        <h2>Reset Password</h2>
        <form method="post">
            <?php echo \Nsfproject\helper\csrf::field(); ?>
            <label for="email">Email:</label>
            <input type="email" id="email" name="email" required><br>

            <input type="submit" name="submit" value="Send Reset Link">
        </form>
        <p><a href="login.php">Back to Login</a></p>
    <?php else: ?>
        <h2>Login</h2>
        <form method="post">
            <?php echo \Nsfproject\helper\csrf::field(); ?>
            <label for="email">Email:</label>
            <input type="email" id="email" name="email" required><br>

            <label for="password">Password:</label>
            <input type="password" id="password" name="password" required><br>

            <input type="submit" name="submit" value="Login">
        </form>
        <p><a href="login.php?forgotPassword=1">Forgot Password?</a></p>
    <?php endif; ?>
</div>

<?php

echo helper::getFooter($ini);
?>
