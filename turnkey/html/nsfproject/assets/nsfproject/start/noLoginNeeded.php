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
use Nsfproject\helper\helper;
use Nsfproject\helper\logger;

$currentDir = realpath(__DIR__ . '/../../..');
helper::setWebPath($currentDir);

if (file_exists(PROJECT_ROOT.'/setup.php')) {
    $error='Your setup.php still exists.  This is a security issue. Please remove the setup files as you have already configured your system manually, or visit <a href="'.WEB_PATH. '/setup4.php">system setup step 4</a>';
}

$logger = logger::getInstance();
// ?error= selects one of these notices; it is not shown as given, so a link
// can't be crafted to put arbitrary text on the page.
$notices = ['denied' => 'Access Denied to Administrative Area'];
if (isset($_GET['error']) && is_string($_GET['error']) && isset($notices[$_GET['error']])) {
    $logger->logUserMessage($notices[$_GET['error']]);
}
if (isset($error) && !empty($error)) {
    $logger->logErrorMessage("recording the settings error: $error");
    $logger->writeErrors();
  //  $logger->logUserMessage($error);
}


$helper = new helper();
if (isset($inifilelocation)) {
    $reader=new IniReader();
    $ini = $reader->readFile($inifilelocation);
    helper::setDatabaseConnect($ini);
    // Refresh the logged-in user (if any) from the database before anything
    // is rendered: a deleted account is logged out and a changed role or
    // name applies to this request.
    (new \Nsfproject\models\user(\Nsfproject\helper\dbModel::getInstance()))->syncSession();
    echo helper::getHeader($ini);
}
else {
    exit('Settings file incomplete. Missing the $inifilelocation variable. Please run the setup process to create the settings file.');
}
