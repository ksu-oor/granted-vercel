<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/9/26
 * Time: 3:46 PM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/

namespace Nsfproject\models;

use Nsfproject\helper\dbModel;
use Nsfproject\helper\deviceCookie;
use Nsfproject\helper\helper;
use Nsfproject\helper\logger;
use Nsfproject\helper\throttle;

class user
{
    /** Results of attemptLogin(). */
    public const LOGIN_OK = 'ok';
    public const LOGIN_INVALID = 'invalid';
    public const LOGIN_THROTTLED = 'throttled';

    /** Session keys that identify the logged-in user. */
    private const SESSION_KEYS = ['id', 'email', 'first', 'last', 'level', 'auth'];

    private int $id;
    private string $email;
    private string $first;
    private string $last;
    private string $level;
    private dbModel $dbh;
    private string $passwordHash;
    private ?throttle $limiter = null;
    /** Seconds the caller was told to wait by the last throttled attempt. */
    private int $retryAfter = 0;


    public function __construct(dbModel $dbh)
    {
        $this->dbh = $dbh;
    }

    private function limiter(): throttle
    {
        return $this->limiter ??= new throttle($this->dbh->getDB());
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    /** Printable form of a user-supplied value, safe to put in the error log. */
    private static function forLog(string $value): string
    {
        return substr(preg_replace('/[^\x21-\x7e]/', '?', $value), 0, 100);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    public function getFirst(): string
    {
        return $this->first;
    }

    public function setFirst(string $first): void
    {
        $this->first = $first;
    }

    public function getLast(): string
    {
        return $this->last;
    }

    public function setLast(string $last): void
    {
        $this->last = $last;
    }

    public function getLevel(): string
    {
        return $this->level;
    }
    public function setLevel(string $level): void
    {
        $this->level = $level;
    }

    private function pepperPassword($password) {
        $this->passwordHash=helper::hashPassword($password);
    }

    public function useradd() {
        $problem=false;
        try {
            $email=$_POST['email'];
            // No password is collected when an admin adds a user; the user sets
            // their own via the emailed link. Use an unguessable placeholder
            // rather than a shared literal so the account can't be logged into
            // in the meantime.
            $password=$_POST['password']??bin2hex(random_bytes(32));
            $first=$_POST['first'];
            $last=$_POST['last'];
            $level=$_POST['level']??'user';
            $this->pepperPassword($password);
            $sql = "INSERT INTO users (email, passwordhash, first, last, level) VALUES (?, ?, ?, ?, ?)";
            $dbh = $this->dbh;
            $stmt = $dbh->getDB()->prepare($sql);
            $stmt->execute([$email, $this->passwordHash, $first, $last, $level]);
        } catch (\PDOException $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Database error adding user: " . $e->getMessage());
            $logger->logUserMessage('Database error adding user: ' . $e->getMessage());
            $logger->writeErrors();
            $problem=true;
            helper::displayAddUserForm();
        } catch (\Exception $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Error adding user: " . $e->getMessage());
            $logger->logUserMessage('Error adding user: '.$e->getMessage());
            $logger->writeErrors();
            $problem=true;
            helper::displayAddUserForm();
        }
        if (!$problem) {
            $logger = logger::getInstance();
            $logger->logSuccessMessage("User added successfully: " . $email);
            $logger->displaySuccessMessage();
        }
    }

    /**
     * @param int $id
     * @return bool
     */
    public function userUpdate(int $id):bool {
        try {
            $dbh = $this->dbh;
            $email=$_POST['email'];
            $first=$_POST['first'];
            $last=$_POST['last'];
            $level=$_POST['level'];
            $sql = "update users set email=?, first=?, last=?, level=? where id=?";
            $stmt = $dbh->getDB()->prepare($sql);
            $stmt->execute([$email, $first, $last, $level, $id]);
            $dbh = null;
            $logger = logger::getInstance();
            $logger->logSuccessMessage("User updated successfully: " . $email);
            return true;
        } catch (\PDOException $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Database error updating user: " . $e->getMessage());
            $logger->logUserMessage("Database error updating user.");
            $logger->writeErrors();
            return false;
        } catch (\Exception $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Error updating user: " . $e->getMessage());
            $logger->logUserMessage("Error updating user.");
            $logger->writeErrors();
            return false;
        }
    }

    /**
     * Find a user by email address, ignoring letter case.
     *
     * MySQL compares the email column that way already; PostgreSQL and SQLite
     * compare exactly, so "Ada@Example.edu" could not log in to (or reset the
     * password of) an account stored as "ada@example.edu". If two accounts
     * differ only by case, the one spelled exactly as given wins.
     *
     * @return array|false the users row
     */
    private function findByEmail(string $email)
    {
        $sql = "SELECT * FROM users WHERE LOWER(email)=LOWER(?) ORDER BY CASE WHEN email=? THEN 0 ELSE 1 END, id LIMIT 1";
        $stmt = $this->dbh->getDB()->prepare($sql);
        $stmt->execute([$email, $email]);
        return $stmt->fetch();
    }

    /**
     * @param string $email
     * @param string $password
     * @return bool
     */
    public function validateUser(string $email, string $password):bool {
        $user = $this->findByEmail($email);
        if ($user && hash_equals(helper::LEAKED_DEFAULT_ADMIN_HASH, (string)$user['passwordhash'])) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Refused login for {$email}: account still uses the published default password. Create a new admin and delete this account.");
            $logger->writeErrors();
            return false;
        }
        if ($user) {
            try {
                $verified = helper::verifyPassword($password, $user['passwordhash'], $needsRehash);
            } catch (\RuntimeException $e) {
                // Pepper missing/misconfigured: fail closed, but say why.
                $logger = logger::getInstance();
                $logger->logErrorMessage($e->getMessage());
                $logger->logUserMessage('Login is unavailable because the server is not fully configured. Please contact the site administrator.');
                $logger->writeErrors();
                return false;
            }
            if ($verified && $needsRehash) {
                // Migrate hashes made with the legacy pepper (or an old bcrypt
                // cost) to the current pepper now that we know the password.
                $rehash = $this->dbh->getDB()->prepare("UPDATE users SET passwordhash=? WHERE id=?");
                $user['passwordhash'] = helper::hashPassword($password);
                $rehash->execute([$user['passwordhash'], $user['id']]);
            }
            if ($verified) {
                $this->first=$user['first'];
                $this->last=$user['last'];
                $this->level=$user['level'];
                $this->email=$user['email'];
                $this->id=$user['id'];
                $this->passwordHash=(string)$user['passwordhash'];
                return true;
            }
        }
        return false;
    }

    /**
     * validateUser() with brute-force protection, for the login form.
     *
     * Failed logins are counted (see throttle::LIMITS). Once a limit is
     * reached, further attempts are refused without checking the password
     * until the oldest failures age out; getRetryAfter() then says how long
     * that is.
     *
     * Which counters apply depends on the browser:
     *  - one that has logged in to this account before, and so carries a
     *    device cookie for it, is counted on its own. Failures by anyone
     *    else, even from the same network address, don't block it;
     *  - any other is counted per account and per client address. Unknown
     *    email addresses are counted the same way, so being throttled says
     *    nothing about whether an account exists.
     *
     * The attempt is counted before the password is checked and un-counted
     * if the password is right, so an attempt that can't be counted is never
     * made.
     *
     * @param string|null $deviceCookie value of the browser's device cookie
     * @return string one of the LOGIN_* constants
     * @throws \Nsfproject\helper\throttleUnavailable if the attempt can't be
     *         counted; the login must then be refused
     */
    public function attemptLogin(string $email, string $password, string $ip, ?string $deviceCookie = null): string
    {
        // Only to choose the counter. The password is checked further down.
        $account = $this->findByEmail($email);
        $nonce = $account ? deviceCookie::verify($deviceCookie, (int)$account['id']) : null;
        $keys = $nonce !== null
            ? [['login_device', $account['id'] . '|' . $nonce]]
            : [['login_ip', $ip], ['login_account', $email]];

        $limiter = $this->limiter();
        [$this->retryAfter, $counted] = $limiter->hit($keys);
        if ($this->retryAfter > 0) {
            $logger = logger::getInstance();
            $logger->logErrorMessage('Login refused (too many failed attempts) for ' . self::forLog($email) . ' from ' . self::forLog($ip));
            $logger->writeErrors();
            return self::LOGIN_THROTTLED;
        }
        if ($this->validateUser($email, $password)) {
            $limiter->release($counted);
            if ($nonce === null) {
                $limiter->clear('login_account', $email);
            }
            return self::LOGIN_OK;
        }
        return self::LOGIN_INVALID;
    }

    /**
     * Forget failed logins for $email, e.g. once its owner has proved who
     * they are by completing a password reset.
     */
    public function clearLoginFailures(string $email): void
    {
        $this->limiter()->clear('login_account', $email);
    }

    /**
     * Handle a "forgot password" request made from $ip.
     *
     * Returns false only when this client has asked too often (see
     * getRetryAfter()). Otherwise it returns true whether or not the address
     * has an account or an email actually went out, so the answer can't be
     * used to find out which addresses are registered.
     *
     * Each account gets at most one email per cooldown period (throttle rule
     * reset_account), so the form can't be used to flood someone's inbox.
     * A request inside the cooldown sends nothing, and that is safe for the
     * owner whoever made the earlier request: the email it produced is still
     * in their inbox and its link still works, because issuing a link does
     * not cancel earlier ones.
     *
     * @throws \Nsfproject\helper\throttleUnavailable if the request can't be
     *         counted; it must then be refused
     */
    public function requestPasswordReset(string $email, string $ip): bool
    {
        $limiter = $this->limiter();
        [$this->retryAfter] = $limiter->hit([['reset_ip', $ip]]);
        if ($this->retryAfter > 0) {
            return false;
        }
        [$cooldown, $counted] = $limiter->hit([['reset_account', $email]]);
        if ($cooldown > 0) {
            $logger = logger::getInstance();
            $logger->logErrorMessage('Password reset email not sent (one was requested in the last few minutes) for ' . self::forLog($email));
            $logger->writeErrors();
            return true;
        }
        if (!$this->sendPasswordResetLink($email)) {
            // Nothing left the server, so don't make the owner wait to retry.
            $limiter->release($counted);
        }
        return true;
    }

    public function sendPasswordResetLink($email,$newUser=false) {
        $problem=false;
        if (helper::baseUrl() === null) {
            // Checked before the account lookup, so the outcome is the same
            // whether or not the address is registered.
            $logger = logger::getInstance();
            $logger->logErrorMessage('Password email not sent: the site address is not configured. Set [site] baseUrl in conf.ini or the APP_BASE_URL environment variable.');
            $logger->logUserMessage('No email was sent because the site address is not configured. Set it under Configuration > edit > site > baseUrl.');
            $logger->writeErrors();
            return false;
        }
        $user = $this->findByEmail((string)$email);
        if ($user) {
            // From here on use the address as the account has it, not as it
            // was typed: updatePassword() later matches on it exactly.
            $email = $user['email'];
            $token = bin2hex(random_bytes(16));
            $expires = date('Y-m-d H:i:s', time() + 3600);
            try {
                // Earlier links for this user are left alone: if a new request
                // cancelled them, anyone could keep invalidating the link the
                // owner has just been sent. They expire after an hour, and all
                // of them are consumed when a reset is completed.
                $dbh = $this->dbh;
                $dbh->getDB()->prepare("DELETE FROM password_resets WHERE expires < ?")->execute([date('Y-m-d H:i:s')]);
                // The token itself only ever exists in the email. The table
                // gets a hash of it, so reading the table isn't enough to
                // reset anyone's password.
                $sql = "INSERT INTO password_resets (email, token, expires) VALUES (?, ?, ?)";
                $stmt = $dbh->getDB()->prepare($sql);
                $stmt->execute([$email, self::hashResetToken($token), $expires]);
                if (!helper::sendPasswordResetEmail($user, $token,$newUser)) {
                    $logger = logger::getInstance();
                    $logger->logErrorMessage('The mail server did not accept the password email for ' . self::forLog((string)$email));
                    $logger->logUserMessage('The password email could not be sent. Please check the mail configuration of the server.');
                    $logger->writeErrors();
                    return false;
                }
            } catch (\PDOException $e) {
                $logger = logger::getInstance();
                $logger->logErrorMessage("Database error sending password reset link: " . $e->getMessage());
                $logger->logUserMessage('Database error sending password reset link: ' . $e->getMessage());
                $logger->writeErrors();
                return false;
            } catch (\Exception $e) {
                $logger = logger::getInstance();
                $logger->logErrorMessage("Error sending password reset link: " . $e->getMessage());
                $logger->logUserMessage('Error sending password reset link: '.$e->getMessage());
                $logger->writeErrors();
                return false;
            }

        }
        return true;
    }
    public function updatePassword($email, $password) {
        try {
            $this->pepperPassword($password);
            $sql = "UPDATE users SET passwordhash=? WHERE email=?";
            $dbh = $this->dbh;
            $stmt = $dbh->getDB()->prepare($sql);
            $stmt->execute([$this->passwordHash, $email]);
            $dbh = null;
            $logger = logger::getInstance();
            $logger->logSuccessMessage("Password updated successfully: " . $email);
        } catch (\PDOException $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Database error updating password: " . $e->getMessage());
            $logger->logUserMessage("Database error updating password.");
            $logger->writeErrors();
            return false;
        } catch (\Exception $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Error updating password: " . $e->getMessage());
            $logger->logUserMessage("Error updating password");
            $logger->writeErrors();
            return false;
        }
        return true;
    }

    /**
     * Invalidate every outstanding reset/set-password token for $email.
     * Called after a successful reset so a link can't be replayed.
     */
    public function consumeResetTokens(string $email): void
    {
        $stmt = $this->dbh->getDB()->prepare("DELETE FROM password_resets WHERE email=?");
        $stmt->execute([$email]);
    }

    /**
     * What is stored in password_resets.token for an emailed token: a SHA-256
     * of it, cut to 50 hex characters (200 bits) to fit the CHAR(50) column.
     */
    public static function hashResetToken(string $token): string
    {
        return substr(hash('sha256', $token), 0, 50);
    }

    public function checkToken($token) {
        if (!is_string($token) || $token === '') {
            return false;
        }
        $dbh = $this->dbh;
        // "expires" was written from PHP's clock, so compare against PHP's
        // clock too rather than the database's now(), which may be in a
        // different time zone.
        $sql = "SELECT * FROM password_resets WHERE token=? and expires >= ?";
        $stmt = $dbh->getDB()->prepare($sql);
        $stmt->execute([self::hashResetToken($token), date('Y-m-d H:i:s')]);
        $user = $stmt->fetch();
        $dbh = null;
        if ($user) {
            return $user['email'];
        }
        return false;
    }

    /**
     * checkToken() for a reset link opened from $ip. Clients that keep
     * opening invalid links are cut off, so tokens can't be guessed in bulk.
     *
     * @return string|false|null the account's email, false if the link is not
     *         valid, or null if this client has to wait (see getRetryAfter())
     * @throws \Nsfproject\helper\throttleUnavailable if the attempt can't be
     *         counted; the link must then not be checked
     */
    public function checkTokenFrom($token, string $ip)
    {
        $limiter = $this->limiter();
        [$this->retryAfter, $counted] = $limiter->hit([['reset_token_ip', $ip]]);
        if ($this->retryAfter > 0) {
            return null;
        }
        $email = $this->checkToken($token);
        if ($email !== false) {
            $limiter->release($counted);
        }
        return $email;
    }

    public function setSession() {
        // New session ID on login so a pre-planted session ID can't be reused.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['email'] = $this->getEmail();
        //error_log($this->getEmail() . " " . $this->getFirst() . " " . $this->getLast() . "email, first and last");
        $_SESSION['first'] = $this->getFirst();
        $_SESSION['last'] = $this->getLast();
        $_SESSION['level'] = $this->getLevel();
        $_SESSION['id'] = $this->getId();
        if (isset($this->passwordHash)) {
            $_SESSION['auth'] = self::credentialStamp($this->passwordHash);
        } else {
            unset($_SESSION['auth']);
        }
        //error_log('Session has been set to the above');
    }

    /**
     * Value kept in the session to tie it to the password it was opened with.
     */
    private static function credentialStamp(?string $passwordHash): string
    {
        return hash('sha256', 'session|' . (string)$passwordHash);
    }

    /**
     * Re-check the logged-in user against the database. Run on every request.
     *
     * The session only remembers who logged in; what they may do is read
     * fresh each time. A user who has been deleted, or whose password has
     * changed since this session was opened, is logged out, and a change of
     * role, name or email takes effect on their next request.
     *
     * @return bool true if a valid login remains
     */
    public function syncSession(): bool
    {
        if (!isset($_SESSION['id'])) {
            self::clearSession();
            return false;
        }
        try {
            $stmt = $this->dbh->getDB()->prepare("SELECT id, email, first, last, level, passwordhash FROM users WHERE id=?");
            $stmt->execute([$_SESSION['id']]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            // Can't confirm the account: treat the session as not logged in.
            $logger = logger::getInstance();
            $logger->logErrorMessage('Database error re-checking the logged-in user: ' . $e->getMessage());
            $logger->writeErrors();
            $row = false;
        }
        $stamp = $row ? self::credentialStamp($row['passwordhash']) : '';
        if (!$row || (isset($_SESSION['auth']) && !hash_equals($stamp, (string)$_SESSION['auth']))) {
            self::clearSession();
            return false;
        }
        // A session opened before this check existed adopts the current stamp.
        $_SESSION['auth'] = $stamp;
        $_SESSION['email'] = $row['email'];
        $_SESSION['first'] = $row['first'];
        $_SESSION['last'] = $row['last'];
        $_SESSION['level'] = $row['level'];
        return true;
    }

    /**
     * Log the current session out, keeping unrelated data such as the CSRF token.
     */
    public static function clearSession(): void
    {
        foreach (self::SESSION_KEYS as $key) {
            unset($_SESSION[$key]);
        }
    }

    public function fetchUsers() {
        $dbh = $this->dbh;
        $sql = "select id, email, first, last, level from users order by last asc";
        $stmt = $dbh->getDB()->prepare($sql);
        $stmt->execute();
        $users = $stmt->fetchAll();
        $dbh = null;
        return $users;
    }

    public function deleteUser() {
        try {
            $dbh = $this->dbh;
            $sql = "DELETE FROM users WHERE id=?";
            $stmt = $dbh->getDB()->prepare($sql);
            $stmt->execute([$this->id]);
            $dbh = null;
            $logger = logger::getInstance();
            $logger->logSuccessMessage("User deleted successfully: " . $this->email);
            return true;
        } catch (\PDOException $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Database error deleting user: " . $e->getMessage());
            $logger->logUserMessage("Database error deleting user.");
            $logger->writeErrors();
            return false;
        } catch (\Exception $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Error deleting user: " . $e->getMessage());
            $logger->logUserMessage("Error deleting user.");
            $logger->writeErrors();
            return false;
        }
    }

    public function fetchUser($id,$how='id') {
        try {
            $dbh = $this->dbh;
            $sql = "select id, email, first, last, level from users where $how=?";
            $stmt = $dbh->getDB()->prepare($sql);
            $stmt->execute([$id]);
            $user = $stmt->fetch();
            $dbh = null;
            $this->setEmail($user['email']);
            $this->setFirst($user['first']);
            $this->setLast($user['last']);
            $this->setLevel($user['level']);
            $this->setid($user['id']);
        } catch (\PDOException $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Database error fetching user: " . $e->getMessage());
            $logger->logUserMessage("Database error fetching user.");
            $logger->writeErrors();
        } catch (\Exception $e) {
            $logger = logger::getInstance();
            $logger->logErrorMessage("Error fetching user: " . $e->getMessage());
            $logger->logUserMessage("Error fetching user.");
            $logger->writeErrors();
        }
    }

    public static function validateaddedituserform($id=null) {

        $problem = false;
        $logger = logger::getInstance();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $email = trim($_POST['email'] ?? '');
            $first = trim($_POST['first'] ?? '');
            $last = trim($_POST['last'] ?? '');
            $level = trim($_POST['level'] ?? '');

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $problem = true;
                $logger->logUserMessage('Valid email is required.');
            }
            if (empty($first)) {
                $problem = true;
                $logger->logUserMessage('First name is required.');
            }
            if (empty($last)) {
                $problem = true;
                $logger->logUserMessage('Last name is required.');
            }
            if (empty($level)) {
                $problem = true;
                $logger->logUserMessage('Level is required.');
            }

            if (!$problem) {
                return true;
            } else {
                $logger->writeErrors();
                if ($_POST['submit'] ==='Add User') {
                    helper::displayAddUserForm();
                } else {
                    helper::displayEditUserForm($id);
                }
                // include 'views/addedituser.php';
                return false;
            }
        }
        return true;
    }
}