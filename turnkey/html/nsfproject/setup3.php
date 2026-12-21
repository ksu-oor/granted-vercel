<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/7/26
 * Time: 3:41 PM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/
// Refuse to run once the site is configured: re-running setup would let an
// unauthenticated visitor repoint the app at a database they control.
if (file_exists(__DIR__ . '/assets/nsfproject/settings/settings.php')) {
    header('Location: setup4.php');
    exit;
}
/**
 * 1. Validate the Database connection, and if valid, create tables.
 * 2. Write the config to the proper ini file (conf.ini)
 * 3. If no problems detected above, load the "final header" and "final footer" with create admin user dialog.
 *  4. If problems, load the setup header / footer and resolve the database issue.
 */

// validate connection information
$host = $_POST['host'];
$port = $_POST['port'];
$dbname = $_POST['dbname'];
$user = $_POST['user'];
$password = $_POST['password'];
$error = '';

// The includes directory comes from the form, and its path is both loaded
// (require_once below) and written into settings.php, a PHP file that every
// later request runs. So it has to be a place where this app's autoloader
// really is, on this server's own disk (realpath() fails for phar://, ftp://
// and other stream addresses). Anything else stops here, before a file is
// written. The path is then used as it was typed, not as realpath() resolved
// it, so an install reached through a symlink keeps following that symlink.
$includesdir = is_string($_POST['includesdir'] ?? null) ? $_POST['includesdir'] : '';
$autoloaddir = $includesdir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'nsfproject' . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if ($includesdir === '' || strpos($includesdir, "\0") !== false || realpath($includesdir) === false || !is_file($autoloaddir)) {
    include 'assets/nsfproject/header/setup-header.php';
    echo "<h2>The includes directory could not be found.</h2>\n";
    echo "<p class='error'>There is no <code>includes/nsfproject/vendor/autoload.php</code> under the path you gave. Please <a href='setup.php'>start setup again</a> and enter the absolute path of the folder that holds the <code>includes</code> directory.</p>\n";
    include 'assets/nsfproject/footer/setup-footer.php';
    exit;
}
require_once $autoloaddir;

// Validate the first admin account up front, before anything is written:
// once settings.php exists this wizard refuses to run again.
$adminEmailInput = trim((string)($_POST['adminEmail'] ?? ''));
$adminPasswordInput = (string)($_POST['adminPassword'] ?? '');
$adminInputValid = true;
if (!filter_var($adminEmailInput, FILTER_VALIDATE_EMAIL)) {
    $error .= '<p class="error">Please enter a valid administrator email address.</p>' . "\n";
    $adminInputValid = false;
}
if (strlen($adminPasswordInput) < 12) {
    $error .= '<p class="error">The administrator password must be at least 12 characters.</p>' . "\n";
    $adminInputValid = false;
}

// Links in password emails are built from this address, so it has to be a
// real one. It is asked for here rather than read from each request.
if (\Nsfproject\helper\helper::normalizeBaseUrl((string)($_POST['baseUrl'] ?? '')) === null) {
    $error .= '<p class="error">Please enter the site address, for example https://research.example.edu.</p>' . "\n";
    $adminInputValid = false;
}

$dbconnection=false;
if ($adminInputValid) {
    try {
        $pdo=new PDO("mysql:host=$host;port=$port;dbname=$dbname", $user, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $dbconnection=true;
    } catch (PDOException $e) {
        $error .= '<p class="error">Unable to connect to the database with the information provided.</p>' . "\n";
        $dbconnection=false;
    }
}
if ($dbconnection) {
    $inifilelocation = $includesdir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'nsfproject' . DIRECTORY_SEPARATOR . 'conf' . DIRECTORY_SEPARATOR . 'conf.ini';
    $sqlfileLocation = $includesdir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'nsfproject' . DIRECTORY_SEPARATOR . 'conf' . DIRECTORY_SEPARATOR . 'tables.sql';

    // Written as quoted PHP strings by var_export(), so a quote in the path
    // can't end the string and add code to the file.
    $fileContents = \Nsfproject\helper\helper::settingsFileContents($autoloaddir, $inifilelocation);
    $foundError = false;
    $error = '';

    $result = file_put_contents('assets/nsfproject/settings/settings.php', $fileContents);
    if ($result === false) {
        $error .= '<p class="error">Error writing settings file: ' . "</p>\n";
        $foundError = true;
    }


    try {
        require_once $autoloaddir;
        // $iniwriter = \Matomo\Ini\IniWriter::class;
        $iniwriter = new \Matomo\Ini\IniWriter();
        // Never take the pepper from the request; prepareIniFile() generates one.
        $ini = \Nsfproject\helper\helper::prepareIniFile(array_diff_key($_POST, ['pepper' => 1, 'legacyPepper' => 1, 'trustProxy' => 1]));
        $iniwriter->writeToFile($inifilelocation, $ini);
        \Nsfproject\helper\helper::loadSecurityConfig($ini);
    } catch (Exception $e) {
        $error .= '<p class="error">Error writing conf.ini file: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . "</p>\n";
        $foundError = true;
    }


    //do this later
    if (!$foundError) {
        $loadsqlReturn=\Nsfproject\helper\helper::loadSql($pdo,$sqlfileLocation);
        $adminError = null;
        $adminCreated = false;
        if ($loadsqlReturn) {
            try {
                $adminCreated = \Nsfproject\helper\helper::bootstrapAdmin(
                    $pdo,
                    (string)($_POST['adminEmail'] ?? ''),
                    (string)($_POST['adminPassword'] ?? ''),
                    (string)($_POST['adminFirst'] ?? ''),
                    (string)($_POST['adminLast'] ?? ''),
                    $adminError
                );
            } catch (PDOException $e) {
                $adminError = 'Database error creating the administrator account.';
                error_log('setup3 bootstrapAdmin: ' . $e->getMessage());
            }
        }
        define('NSF_SKIP_CSRF_CHECK', true);
        include 'assets/nsfproject/start/init.php';
        include 'assets/nsfproject/start/noLoginNeeded.php';
        $logger=\Nsfproject\helper\logger::getInstance();
        $logger->displayUserMessage();
        $logger->displaySuccessMessage();
        if ($loadsqlReturn && !$adminCreated) {
            echo "<h2>The database was set up, but the administrator account was not created.</h2>\n";
            echo "<p class='error'>" . htmlspecialchars((string)$adminError) . "</p>\n";
            echo "<p>To retry, drop the tables, delete <code>assets/nsfproject/settings/settings.php</code>, and run setup again.</p>\n";
        }
        if ($loadsqlReturn) {
            echo "<h2>Completed writing the files!</h2>\n";
            echo "<form action='setup4.php' method='post'>\n";
            echo "<div><label for='deleteSetup'>Would you like to delete your setup files now?</label>\n";
            echo "<input type='checkbox' name='deleteSetup' id='deleteSetup' value='yes'> YES </div>\n";
            echo "<input class='button' type='submit' name='submit' id='deleteSetup' value='submit'>\n";
            echo "</form>\n";
        } else {
            echo "<h2>There was an error loading the SQL file. Please review the errors, resolve and hit reload to continue setup.</h2>\n";
        }
        $finishedFooter=\Nsfproject\helper\helper::getFooter($ini);
        echo $finishedFooter;
        exit;
    }
}
use Nsfproject\helper\setupForm;
$ini = \Nsfproject\helper\helper::prepareIniFile($_POST);
include 'assets/nsfproject/header/setup-header.php';
echo "<h2>Please correct the following errors:</h2>\n";
echo "$error\n";
$form = new setupForm($ini,$includesdir);
$form->buildSetupForm();
$form->display('setup3.php');
include 'assets/nsfproject/footer/setup-footer.php';