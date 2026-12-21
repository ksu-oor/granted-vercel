<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/13/26
 * Time: 2:16 PM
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
use Nsfproject\helper\throttleUnavailable;
use Nsfproject\models\user;
/*
Step 1:  check if user is in DB.
Step 2:  if user is in DB, generate a random token and save it to the DB with an expiration time.
Step 3:  send an email to the user with a link to reset their password, including the token as a parameter.
Step 4:  when the user clicks the link, verify the token and expiration time. If valid, allow the user to reset their password.
Step 5:  after the password is reset, invalidate the token so it cannot be used again.
*/
if (isset($_GET['token'])) {
    $token = $_GET['token'];
    $dbh = dbModel::getInstance();
    $user = new user($dbh);
    $unavailable = false;
    try {
        $email = $user->checkTokenFrom($token, helper::clientIp());
    } catch (throttleUnavailable $e) {
        // The attempt couldn't be counted (already logged), so the link is
        // not checked: otherwise links could be guessed without limit.
        $unavailable = true;
    }
    if ($unavailable) {
        http_response_code(503);
        $logger = logger::getInstance();
        $logger->logUserMessage("Password links can't be checked right now. Please try again in a few minutes; if this continues, contact the site administrator.");
        $logger->displayUserMessage();
    } elseif ($email === null) {
        http_response_code(429);
        header('Retry-After: ' . $user->getRetryAfter());
        $logger = logger::getInstance();
        $logger->logUserMessage('Too many invalid password links were opened from your network. Please wait a few minutes and try again.');
        $logger->displayUserMessage();
    } elseif ($email !== false) {
        // Keep the token itself (not just the email) so updatePassword.php can
        // re-check it is still valid and then consume it.
        $_SESSION['reset_token'] = $token;
        $_SESSION['reset_email'] = $email;
        helper::updatePasswordform();
    } else {
        $logger = logger::getInstance();
        $logger->logUserMessage('Token invalid. Please try the reset password link again.');
        $logger->displayUserMessage();
    }
}

echo helper::getFooter($ini);




