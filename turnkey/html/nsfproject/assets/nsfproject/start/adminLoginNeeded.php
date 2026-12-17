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

// The session only says who logged in. Whether that account still exists and
// is still an administrator is read from the database on every request, so
// deleting or demoting an admin takes effect immediately.
if (!(new user(dbModel::getInstance()))->syncSession()) {
    header('Location: ' . $loginUrl);
    exit;
}

if (($_SESSION['level'] ?? null) !== 'admin') {
    header('Location: '.WEB_PATH .'/?error=denied');
    exit;

}

$logger = logger::getInstance();

if (file_exists(PROJECT_ROOT.'/setup.php')) {
    $error='Your setup.php still exists.  This is a security issue. Please remove the setup files as you have already configured your system manually, or visit <a href="'.WEB_PATH.'/setup4.php">system setup step 4</a>';
    error_log("recording the settings error: $error");
    $logger->logUserMessage($error, true);
}
if (helper::baseUrl() === null) {
    $logger->logUserMessage('The site address is not set, so password reset and new-account emails are not being sent. Set it under <a href="'.WEB_PATH.'/manage/conf/edit">Configuration &gt; edit &gt; site &gt; baseUrl</a>.', true);
}


$helper = new helper();
echo helper::getHeader($ini);
$logger->displayUserMessage();
$logger->displaySuccessMessage();