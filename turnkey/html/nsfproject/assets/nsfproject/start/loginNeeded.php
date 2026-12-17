<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/10/26
 * Time: 11:55 AM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/


use Matomo\Ini\IniReader;
use Nsfproject\helper\dbModel;
use Nsfproject\helper\helper;
use Nsfproject\helper\logger;
use Nsfproject\models\user;

$currentDir = realpath(__DIR__ . '/../../..');
helper::setWebPath($currentDir);

$loginUrl = WEB_PATH . '/login.php?return=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '/'));
if (!isset($_SESSION['email'])) {
    header('Location: ' . $loginUrl);
    exit;
}

if (!isset($inifilelocation)) {
    exit('Settings file incomplete. Missing the $inifilelocation variable. Please run the setup process to create the settings file.');
}
$reader=new IniReader();
$ini = $reader->readFile($inifilelocation);
helper::setDatabaseConnect($ini);

// The account behind the session must still exist (see user::syncSession()).
if (!(new user(dbModel::getInstance()))->syncSession()) {
    header('Location: ' . $loginUrl);
    exit;
}

$logger = logger::getInstance();
$helper = new helper();
if (file_exists(PROJECT_ROOT.'/setup.php')) {
    $error='Your setup.php still exists.  This is a security issue. Please remove the setup files as you have already configured your system manually, or visit <a href="' . WEB_PATH.'/setup4.php">system setup step 4</a>';
    error_log("recording the settings error: $error");
    $logger->logUserMessage($error, true);
}

echo helper::getHeader($ini);
$logger->displayUserMessage();
$logger->displaySuccessMessage();