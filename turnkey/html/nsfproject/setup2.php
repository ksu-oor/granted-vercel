<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 3/13/26
 * Time: 4:27 PM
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


include 'assets/nsfproject/header/setup-header.php';

$includesdir=is_string($_POST["includesdir"]??null) ? rtrim($_POST["includesdir"],"/") : '';
$includesdirSafe=htmlspecialchars($includesdir, ENT_QUOTES);
$autoloaddir=$includesdir . DIRECTORY_SEPARATOR . 'includes'.DIRECTORY_SEPARATOR.'nsfproject' . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

// Only load the autoloader if it is really there, on this server's own disk
// (realpath() fails for phar://, ftp:// and the like): the path comes from the form.
if ($includesdir !== '' && strpos($includesdir, "\0") === false && realpath($includesdir) !== false && is_file($autoloaddir)) {
    require_once $autoloaddir;
} else {
    ?>
    <form action="setup2.php" method="post">
<label for="includesdir">We checked your <?php echo $includesdirSafe?>, but could not load the autoloader.  Please check the absolute path you provided, and try again.<br> Reminder: It is where you placed the includes directory.</label>
    <div class="flex-container">
<input type="text" name="includesdir" id="includesdir" placeholder="Absolute path of includes directory" class="flex-input" value="<?php echo $includesdirSafe?>" required>
    </div>
    <div>
    <input type="submit" value="Next" class="button">
    </div>
</form>
<?php
    include 'assets/nsfproject/footer/setup-footer.php';
    exit;
}
use Matomo\Ini\IniReader;
use Matomo\Ini\IniWriter;
use Matomo\Ini\IniReadingException;
use Matomo\Ini\IniWritingException;
use Nsfproject\helper\setupForm;

$iniread= new IniReader();
$array = $iniread->readFile($includesdir . DIRECTORY_SEPARATOR . 'includes'.DIRECTORY_SEPARATOR.'nsfproject'.DIRECTORY_SEPARATOR.'conf'.DIRECTORY_SEPARATOR.'example.ini');
?>
<h1>Congratulations Just a few more questions and your site will be ready to launch!</h1>

<?php
$form = new setupForm($array,$includesdir);
$form->buildSetupForm();
$form->display('setup3.php');

include 'assets/nsfproject/footer/setup-footer.php';

