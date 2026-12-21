<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/8/26
 * Time: 2:10 PM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/

namespace Nsfproject\helper;
use Nsfproject\controllers\NSFsettingsController;
use Nsfproject\helper\logger;
use Nsfproject\helper\dbModel;
use Nsfproject\models\navigation;
use Nsfproject\models\pages;
use PDO;

class helper
{
    var $error=array();
    /**
     * Password pepper (HMAC key applied before bcrypt). Never hardcoded: it
     * comes from the APP_PEPPER env var or [security] pepper in conf.ini, via
     * loadSecurityConfig(). Password operations fail closed if it is unset.
     */
    private static ?string $pepper = null;
    /** Previous pepper, only used to migrate existing hashes on login. */
    private static ?string $legacyPepper = null;
    public const MIN_PEPPER_LENGTH = 32;
    /**
     * Path of the reset page, relative to WEB_PATH. WEB_PATH is added when a
     * link is built (passwordResetUrl()), not here: a default that used the
     * constant made every use of this class's static properties fail until
     * WEB_PATH was defined, which broke step 3 of the setup wizard.
     */
    public static $forgotPasswordLink = "/forgotPassword.php?token=";
    /**
     * Canonical origin of the site ("https://research.example.edu"), used for
     * links in emails. Comes from APP_BASE_URL or [site] baseUrl in conf.ini,
     * never from the incoming request.
     */
    private static ?string $baseUrl = null;
    /** Whether X-Forwarded-For is set by a proxy we control. See clientIp(). */
    private static bool $trustProxy = false;
    /** @var callable|null replaces mail() in tests */
    public static $mailer = null;

    /**
     * Hash of the default admin@admin.com password that older versions of
     * tables.sql seeded and that was published in the README. Any account
     * still carrying it is refused at login and doesn't count as an admin
     * for bootstrapAdmin().
     */
    public const LEAKED_DEFAULT_ADMIN_HASH = '$2y$10$eXE3WfNSXi5kpEikpJPdsuFa5tLVwK1L3w3oc3fjapvQ5yewUv1H.';

    public const MIN_PASSWORD_LENGTH = 12;
    public const MIN_ADMIN_PASSWORD_LENGTH = self::MIN_PASSWORD_LENGTH;

    /**
     * Return $path if it is a same-site absolute path ("/manage/user"),
     * otherwise the site root. Blocks open redirects such as
     * "https://evil.example", "//evil.example" and "/\\evil.example".
     */
    public static function safeLocalPath(string $path): string
    {
        $fallback = (defined('WEB_PATH') ? WEB_PATH : '') . '/';
        if ($path === '' || $path[0] !== '/' || preg_match('#^/[/\\\\]#', $path) || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return $fallback;
        }
        return $path;
    }

    public static function setPepper(?string $pepper, ?string $legacyPepper = null): void
    {
        self::$pepper = ($pepper === null || $pepper === '') ? null : $pepper;
        self::$legacyPepper = ($legacyPepper === null || $legacyPepper === '') ? null : $legacyPepper;
    }

    /**
     * Load secrets from the environment (preferred) or the [security] section
     * of conf.ini. Called whenever the ini file is applied.
     */
    public static function loadSecurityConfig(array $ini): void
    {
        $pepper = getenv('APP_PEPPER') ?: ($ini['security']['pepper'] ?? null);
        $legacy = getenv('APP_LEGACY_PEPPER') ?: ($ini['security']['legacyPepper'] ?? null);
        self::setPepper($pepper === null ? null : (string)$pepper, $legacy === null ? null : (string)$legacy);
        self::setBaseUrl((string)(getenv('APP_BASE_URL') ?: ($ini['site']['baseUrl'] ?? '')));
        $trustProxy = getenv('APP_TRUST_PROXY');
        self::setTrustProxy(($trustProxy !== false && $trustProxy !== '') ? $trustProxy : ($ini['security']['trustProxy'] ?? false));
    }

    /**
     * Escape a value for HTML text or a quoted attribute.
     */
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Whether a boolean column is set. MySQL/SQLite return 1 or '1' and
     * PostgreSQL returns true; anything else (0, false, null) is "off".
     */
    public static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    /**
     * Reduce a URL to its origin ("https://host[:port]"), or null if it is
     * not a usable http(s) address. A bare host name is taken as https.
     */
    public static function normalizeBaseUrl(?string $url): ?string
    {
        $url = trim((string)$url);
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return null;
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host']);
        if (!in_array($scheme, ['http', 'https'], true) || !preg_match('/^([a-z0-9.-]+|\[[0-9a-f:.]+\])$/', $host)) {
            return null;
        }
        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    }

    public static function setBaseUrl(?string $url): void
    {
        self::$baseUrl = self::normalizeBaseUrl($url);
    }

    /** Configured site origin, or null if none has been set. */
    public static function baseUrl(): ?string
    {
        return self::$baseUrl;
    }

    public static function setTrustProxy(mixed $trust): void
    {
        self::$trustProxy = filter_var($trust, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Address of the client, for rate limiting.
     *
     * X-Forwarded-For is only believed when the site is known to sit behind a
     * proxy that sets it (APP_TRUST_PROXY / [security] trustProxy), and then
     * only its last entry, which is the one that proxy added. Otherwise any
     * visitor could pick their own address by sending the header.
     */
    public static function clientIp(): string
    {
        if (self::$trustProxy) {
            $hops = array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
            $nearest = end($hops);
            if ($nearest !== false && filter_var($nearest, FILTER_VALIDATE_IP)) {
                return $nearest;
            }
        }
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!filter_var($remote, FILTER_VALIDATE_IP)) {
            return 'unknown';
        }
        if (!self::$trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])
            && !filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            // A forwarded address arriving from a private or loopback peer
            // usually means a proxy is in front that nobody declared. Every
            // visitor then counts as that one peer and shares its limits.
            error_log('Rate limiting: this request came through a proxy at ' . $remote
                . ', but the proxy is not trusted, so all visitors are counted as one address. If that proxy sets X-Forwarded-For itself, set APP_TRUST_PROXY=1 (or trustProxy = 1 under [security] in conf.ini).');
        }
        return $remote;
    }

    /**
     * Link emailed to a user to set or reset their password.
     *
     * Built from the configured site address. It is never taken from
     * SERVER_NAME or the Host header: on many servers those echo whatever the
     * client sent, which would let an attacker have the victim's reset link
     * point at a host the attacker controls.
     */
    public static function passwordResetUrl(string $token): string
    {
        if (self::$baseUrl === null) {
            throw new \RuntimeException(
                'The site address is not configured, so password emails cannot be sent. Set [site] baseUrl in conf.ini (Configuration > edit) or the APP_BASE_URL environment variable.'
            );
        }
        return self::$baseUrl . (defined('WEB_PATH') ? WEB_PATH : '') . self::$forgotPasswordLink . rawurlencode($token);
    }

    public static function generatePepper(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function requirePepper(): string
    {
        if (self::$pepper === null || strlen(self::$pepper) < self::MIN_PEPPER_LENGTH) {
            throw new \RuntimeException(
                'Password pepper is not configured. Set the APP_PEPPER environment variable or [security] pepper in conf.ini (at least '
                . self::MIN_PEPPER_LENGTH . ' characters).'
            );
        }
        return self::$pepper;
    }

    /**
     * A secret key for one named purpose, derived from the pepper.
     *
     * Lets other features sign things (see deviceCookie) without using the
     * pepper itself as their key or needing a second secret to configure.
     *
     * @throws \RuntimeException if no pepper is configured
     */
    public static function deriveKey(string $purpose): string
    {
        return hash_hmac('sha256', 'nsfproject|' . $purpose, self::requirePepper());
    }

    /**
     * Contents of assets/nsfproject/settings/settings.php, the file that
     * tells every request where the autoloader and conf.ini are.
     *
     * The paths are written with var_export(), so whatever characters they
     * contain they stay string values and can't add code to the file.
     */
    public static function settingsFileContents(string $autoload, string $iniPath): string
    {
        return "<?php \r\n"
            . 'require_once ' . var_export($autoload, true) . ";\r\n"
            . '$inifilelocation=' . var_export($iniPath, true) . ";\r\n";
    }

    public static function hashPassword(string $password): string
    {
        return password_hash(hash_hmac("sha256", $password, self::requirePepper()), PASSWORD_DEFAULT);
    }

    /**
     * @param bool|null $needsRehash set to true when the hash should be
     *        replaced (made with the legacy pepper or outdated bcrypt cost).
     */
    public static function verifyPassword(string $password, ?string $hash, ?bool &$needsRehash = null): bool
    {
        $needsRehash = false;
        if ($hash === null || $hash === '' || hash_equals(self::LEAKED_DEFAULT_ADMIN_HASH, $hash)) {
            return false;
        }
        if (password_verify(hash_hmac("sha256", $password, self::requirePepper()), $hash)) {
            $needsRehash = password_needs_rehash($hash, PASSWORD_DEFAULT);
            return true;
        }
        if (self::$legacyPepper !== null && password_verify(hash_hmac("sha256", $password, self::$legacyPepper), $hash)) {
            $needsRehash = true;
            return true;
        }
        return false;
    }

    /**
     * Create the first admin account if the database has no usable admin yet.
     *
     * Replaces the old hardcoded admin@admin.com seed. Returns true if an
     * admin was created; false if one already existed or input was invalid
     * (the reason is passed back through $error).
     */
    public static function bootstrapAdmin(PDO $pdo, string $email, string $password, string $first = 'Site', string $last = 'Administrator', ?string &$error = null): bool
    {
        $error = null;
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'A valid administrator email address is required.';
            return false;
        }
        if (strlen($password) < self::MIN_ADMIN_PASSWORD_LENGTH) {
            $error = 'The administrator password must be at least ' . self::MIN_ADMIN_PASSWORD_LENGTH . ' characters.';
            return false;
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE level = 'admin' AND (passwordhash IS NULL OR passwordhash <> ?)");
        $stmt->execute([self::LEAKED_DEFAULT_ADMIN_HASH]);
        if ((int)$stmt->fetchColumn() > 0) {
            $error = 'An administrator account already exists; no new admin was created.';
            return false;
        }

        $stmt = $pdo->prepare("INSERT INTO users (email, passwordhash, first, last, level) VALUES (?, ?, ?, ?, 'admin')");
        $stmt->execute([$email, self::hashPassword($password), trim($first) ?: 'Site', trim($last) ?: 'Administrator']);
        return true;
    }
    public static function prepareIniFile($array)
    {
//        array(
//    'Section1'=>array(
//          'value1'=>'hello',
//          'value2'=>'world',
//      ),
//      'Section2'=>array(
//          'value3'=>'foo',
//         )
//      );
        $inifile=array(
            'header'=>array(
                'siteTitle'=>$array['siteTitle'],
                'logo'=>$array['logo'],
                'schoolName'=>$array['schoolName'],
            ),
            'footer'=>array(
                'emailSender'=>$array['emailSender'],
                'copyright'=>$array['copyright'],
                'logo'=>$array['logo'],
                'schoolName'=>$array['schoolName'],
                'resourceLink'=>$array['resourceLink'],
            ),
            'database'=>array(
                'host'=>$array['host'],
                'port'=>$array['port'],
                'dbname'=>$array['dbname'],
                'user'=>$array['user'],
                'password'=>$array['password'],
            ),
            'CSS'=>array(
                'override'=>$array['override'],
            ),
            'includesdir'=>array(
                'includesdir'=>$array['includesdir'],
            ),
            'site'=>array(
                'baseUrl'=>self::normalizeBaseUrl($array['baseUrl'] ?? null) ?? '',
            ),
            'security'=>array(
                'pepper'=>$array['pepper'] ?? self::generatePepper(),
            ),
        );
        if (!empty($array['legacyPepper'])) {
            $inifile['security']['legacyPepper'] = $array['legacyPepper'];
        }
        if (!empty($array['trustProxy'])) {
            $inifile['security']['trustProxy'] = 1;
        }
        return $inifile;
    }

    public static function hydrateHTML($HTML, $part, $array) {
        $headerVars=$array[$part];
        if ($part === 'footer') {
            $resourceLinks=self::prepareResourceLinks($array['footer']['resourceLink'] ?? []);
            $updatedHeader=str_replace('MYRESOURCELINKS', $resourceLinks, $HTML);
            unset($headerVars['resourceLink']);
            $updatedHeader= str_replace(array_keys($headerVars), self::escapeAll($headerVars), $updatedHeader);
        } else {
            $keys=array_map('strtoupper', array_keys($headerVars));
            $updatedHeader = str_replace($keys, self::escapeAll($headerVars), $HTML);
        }
        return $updatedHeader;
    }

    /**
     * Configuration values (site title, school name, logo URL, ...) are plain
     * text: escape them before they are dropped into the page templates.
     */
    private static function escapeAll(array $values): array
    {
        return array_map(fn($value) => is_scalar($value) ? self::e($value) : '', array_values($values));
    }

    /**
     * $url if it is safe to use as a link target (http, https, mailto or a
     * relative path), otherwise null. Rejects javascript:, data: and the like.
     */
    private static function safeHref(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return null;
        }
        if (preg_match('#^(https?|mailto):#i', $url)) {
            return $url;
        }
        return preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) ? null : $url;
    }

    /**
     * Turn the footer's Markdown links ("[Text](https://example.edu)") into
     * an HTML list. The text, the URL and anything around them are escaped,
     * and a link whose target isn't a safe URL is shown as plain text.
     */
    private static function prepareResourceLinks($array) {
        $return='<ul class="site-footer__links">'."\n";
        foreach ((array)$array as $value) {
            $value = (string)$value;
            $link = '';
            $offset = 0;
            preg_match_all('/\[([^\]]+)\]\(([^)]+)\)/', $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $link .= self::e(substr($value, $offset, $match[0][1] - $offset));
                $text = self::e($match[1][0]);
                $href = self::safeHref($match[2][0]);
                $link .= $href === null ? $text : '<a href="' . self::e($href) . '">' . $text . '</a>';
                $offset = $match[0][1] + strlen($match[0][0]);
            }
            $link .= self::e(substr($value, $offset));
            $return .= "<li>$link</li>\n";
        }
        $return.="</ul>\n";
        return $return;
    }

    public static function getHeader($ini) {
        ob_start();
        include PROJECT_ROOT . '/assets/nsfproject/header/regular-header.php';
        $header = ob_get_clean();
        $finishedHeader=\Nsfproject\helper\helper::hydrateHTML($header,'header',$ini);
        $dbh=dbModel::getInstance();
        $nav=new navigation($dbh);
        $secure=false;
        if (isset($_SESSION['email'])) {
            $secure=true;
        }
        $nav->getPages($secure);
        $mynav=$nav->buildNestedNavigation();
        $finishedHeader = str_replace('NAVIGATION', $mynav, $finishedHeader);
        if (isset($ini['CSS']['override']) && !empty($ini['CSS']['override'])) {
            $finishedHeader = str_replace('<OVERRIDECSS>', '<link rel="stylesheet" href="' . self::e($ini['CSS']['override']) . '">', $finishedHeader);
        } else {
            $finishedHeader = str_replace('<OVERRIDECSS>', '', $finishedHeader);
        }
        return $finishedHeader;
    }

    public static function getFooter($ini) {
        ob_start();
        include PROJECT_ROOT . '/assets/nsfproject/footer/regular-footer.php';
        $footer=ob_get_clean();
        $finishedFooter=\Nsfproject\helper\helper::hydrateHTML($footer,'footer',$ini);
        return $finishedFooter;
    }

    public function recordError($message) {
        $this->error[] = $message;
    }

    public function writeError() {
        $report='';
        foreach ($this->error as $error) {
            $report.='<p class="error">'.$error."</p>\n";
        }
        return $report;
    }

    public static function setWebPath($currentDir) {
        $webroot = $_SERVER['DOCUMENT_ROOT'];

        $computedWebPath = str_replace($webroot, '', $currentDir);
        // Fix for Windows systems (backslash vs forward slash)
        // Uncomment this line if you are using Windows and experiencing issues with backslashes in the path
       # $computedWebPath = str_replace('\\', '/', $computedWebPath);

// Ensure it starts with a slash but doesn't end with one
        #$computedWebPath = '/' . trim($computedWebPath, '/');

// Define the constant
        define('WEB_PATH', $computedWebPath);

    }

    private static function checkIfTableExists($dbh,$table) {
        // Detect database type
        $driver = $dbh->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'pgsql') {
            // PostgreSQL
            $sql = "SELECT EXISTS (
                SELECT 1
                FROM information_schema.tables
                WHERE table_schema = 'public'
                AND table_name = :tableName
            )";
            $params = ['tableName' => $table];
        } elseif ($driver === 'sqlite') {
            // SQLite
            $sql = "SELECT name FROM sqlite_master WHERE type='table' AND name=:tableName";
            $params = ['tableName' => $table];
        } else {
            // MySQL/MariaDB
            $sql = "select count(*) from information_schema.tables where table_schema = :dbName and table_name = :tableName";
            $params = ['dbName' => 'nsfproject', 'tableName' => $table];
        }

        $query = $dbh->prepare($sql);
        $query->execute($params);

        if ($driver === 'sqlite') {
            return $query->fetchColumn() !== false;
        } else {
            return $query->fetchColumn() > 0;
        }
    }

    public static function loadSql($dbh,$sqlfile = null) {
        $usercheck=self::checkIfTableExists($dbh,'users');
        $adminpagescheck=self::checkIfTableExists($dbh,'adminpages');
        $pagescheck=self::checkIfTableExists($dbh,'pages');
        $password_resetscheck=self::checkIfTableExists($dbh,'password_resets');
        if ($usercheck || $adminpagescheck || $pagescheck || $password_resetscheck) {
            $logger=logger::getInstance();
            $logger->logUserMessage("One or more tables already exist in the database.  Please drop the existing tables before running the setup. Database was NOT setup");
            $logger->logErrorMessage("One or more tables already exist in the database.  Please drop the existing tables before running the setup.");
            $logger->writeErrors();
            return false;
        }

        // Auto-detect appropriate SQL file if not provided
        if ($sqlfile === null) {
            $driver = $dbh->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'pgsql') {
                $sqlfile = __DIR__ . '/../conf/tables_postgres.sql';
            } elseif ($driver === 'sqlite') {
                $sqlfile = __DIR__ . '/../conf/tables_sqlite.sql';
            } else {
                $sqlfile = __DIR__ . '/../conf/tables.sql';
            }
        }

        if (!file_exists($sqlfile)) {
            $logger=logger::getInstance();
            $logger->logUserMessage("SQL file not found: $sqlfile");
            $logger->logErrorMessage("SQL file not found: $sqlfile");
            $logger->writeErrors();
            return false;
        }

        $sql = file_get_contents($sqlfile);
        try {
            $dbh->exec($sql);
            return true;
        } catch (\PDOException $e) {
            $logger = logger::getInstance();
            $logger->logUserMessage("Database error setting up database: " . $e->getMessage());
            $logger->logErrorMessage("Database error setting up database: " . $e->getMessage());
            $logger->writeErrors();
            return false;
        }
    }

    public static function AdminWelcome($ini) {
        include 'views/adminwelcome.php';
    }

    public static function setDatabaseConnect($ini) {
        define('DB_HOST',$ini['database']['host']);
        define('DB_NAME',$ini['database']['dbname']);
        define('DB_USER',$ini['database']['user']);
        define('DB_PASS',$ini['database']['password']);
        define('DB_PORT',$ini['database']['port']);
        self::loadSecurityConfig($ini);

    }

    public static function displayAddUserForm() {
        $logger=logger::getInstance();
        $email = htmlspecialchars($_POST['email']?? null);
        $first = htmlspecialchars($_POST['first']?? null);
        $last = htmlspecialchars($_POST['last']?? null);
        $level = htmlspecialchars($_POST['level']?? null);
        $button = 'Add User';

        include 'views/addedituser.php';

    }

    public static function displayEditUserForm($id) {

        $logger=logger::getInstance();
        $dbh=dbModel::getInstance();
        $user=new \Nsfproject\models\user($dbh);
        $user->fetchUser($id,how:'id');
        $email = htmlspecialchars($user->getEmail())?? null;
        $first = htmlspecialchars($user->getFirst())?? null;
        $last = htmlspecialchars($user->getLast())?? null;
        $level = htmlspecialchars($user->getLevel())?? null;
        $button = 'Update User';
        include 'views/addedituser.php';

    }

    public static function displayAddPageForm() {
        $logger=logger::getInstance();
        $title = htmlspecialchars($_POST['title']?? null);
        $parentid = is_numeric($_POST['parentid']??null) ? $_POST['parentid'] : null;
        $embed = $_POST['embed']?? null;
        $content = $_POST['content']??null;
        $active = htmlspecialchars($_POST['active']??null);
        $secure = htmlspecialchars($_POST['secure']??null);
        $is_default = htmlspecialchars($_POST['is_default']??null);
        $button = 'Add Page';
        $logger->displayUserMessage();
        include 'views/addeditpage.php';
    }

    public static function displayEditPageForm($id) {
        $logger=logger::getInstance();
        $dbh=dbModel::getInstance();
        $pages=new pages($dbh);
        $pages->fetchPage($id, doDisplay:false);
        $title = htmlspecialchars((string)$pages->getTitle());
        $parentid = htmlspecialchars((string)$pages->getParentid());
        $embed = $pages->getEmbed()?? null;
        $content = $pages->getContent()??null;
        // As 1/0 whatever the database returns (PostgreSQL gives true/false),
        // so the form's Yes/No selects always show the stored value. Left as
        // '' for false, neither option matched and the browser preselected
        // "Active: Yes", which re-activated the page on the next save.
        $active = self::flag($pages->getActive()) ? 1 : 0;
        $secure = self::flag($pages->getSecure()) ? 1 : 0;
        $is_default = self::flag($pages->getDefault()) ? 1 : 0;
        $button = 'Update Page';
        include 'views/addeditpage.php';

    }

    public static function sendPasswordResetEmail($user,$token,$newUser) {
        $email = $user['email'] ?? '';
        $first = $user['first'] ?? '';
        $last = $user['last'] ?? '';
        $id = $user['id'] ?? '';
        $url = self::passwordResetUrl($token);
        //todo:  look at what is needed to make the headers non-static.
        $controller=new NSFsettingsController();
        $controller->readConfig();
        $ini=$controller->getSettings();
        $fromemail=trim((string)($ini['footer']['emailSender'] ?? ''));
        $siteName=(string)($ini['header']['siteTitle'] ?? '');
        if (!filter_var($fromemail, FILTER_VALIDATE_EMAIL)) {
            // "Site <>" is not a sender any mail server will accept.
            throw new \RuntimeException('no sender address is configured. Set footer > emailSender under Configuration > edit (APP_EMAIL_SENDER in the container deployment).');
        }
        // The name goes in quotes: unquoted, a comma in the site title would
        // split the From header into two (invalid) addresses.
        $from = '"' . addcslashes(preg_replace('/[\r\n]+/', ' ', $siteName), '"\\') . '" <'.$fromemail.'>';
        $headers = [
            'From'     => $from,
            'X-Mailer' => 'PHP/' . phpversion()
        ];
        if (!$newUser) {
            $subject = $siteName . ' - Password Reset';
            $message = <<<EOL
Hello {$first} {$last},
You or someone else has requested to reset your password.  If you did not generate this request, you can ignore this email.
If you requested a password reset, please visit {$url} to reset your password.  This token is only valid for one (1) hour only.

Thank you.
{$siteName} team
EOL;
        } else {
            $subject = $siteName . ' - Set Password';
            $message = <<<EOL
Hello {$first} {$last},
An account has been created for you on the {$siteName} application.  Please visit {$url} to set your password and access the application. This token is only valid for one (1) hour only. if the time has passed, you may reset your password using the forgot password link on the site. 

Thank you.
{$siteName} team
EOL;
        }
        $send = self::$mailer ?? 'mail';
        return (bool)$send($email, $subject, $message, $headers);
    }

    public static function updatePasswordform() {
        include 'views/resetpassword.php';
    }

    public static function displayUsers($users) {
        include 'views/display_users.php';
    }

    public static function displayPage($page) {
        $isAdmin = ($_SESSION['level'] ?? null) === 'admin';
        $active = is_array($page) && self::flag($page['active'] ?? null);
        // A page that is switched off (a draft, or one taken down) is only
        // there for administrators. Everyone else gets the same answer as for
        // a page that doesn't exist, so its ID gives nothing away.
        if (!is_array($page) || (!$active && !$isAdmin)) {
            if (!headers_sent()) {
                http_response_code(404);
            }
            include 'views/notfound.php';
            return;
        }
        if (!empty($page['secure']) && !(isset($_SESSION['id']))) {
            include 'views/noaccess.php';
            return;
        }
        $content = $page['content'] ?? null;
        $embed = $page['embed'] ?? null;
        if (!$active) {
            echo '<p class="error">This page is not active. Only administrators can see it.</p>';
        }
        include 'views/displayPage.php';
    }

    public static function displayPages($pages) {
        include 'views/displayPageList.php';
    }

    public static function displayConfForm($ini) {
        include 'views/confform.php';
    }

    public static function displayConfiguration($ini) {
        include 'views/configuration.php';
    }
}