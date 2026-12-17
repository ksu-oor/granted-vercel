<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 3/13/26
 * Time: 2:05 PM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/

namespace Nsfproject\helper;

class logger
{
    private static ?\Nsfproject\helper\logger $instance = null;
    private array $messages = [];
    /** Positions in $messages that hold trusted HTML rather than text. */
    private array $htmlMessages = [];
    private array $errors = [];
    private array $success = [];

//    private function __construct() {
//        return self::getInstance();
//    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new logger();
        }
        return self::$instance;
    }

    /**
     * Queue a message for the user. It is escaped when displayed; pass
     * $trustedHtml = true only for fixed markup written in this codebase,
     * never for anything containing request or database values.
     */
    public function logUserMessage($message, bool $trustedHtml = false) {
        $this->messages[] = $message;
        if ($trustedHtml) {
            $this->htmlMessages[array_key_last($this->messages)] = true;
        }
    }

//    public function logSuccessMessage($message) {
//        $this->success[] = $message;
//    }

    public function logErrorMessage($message) {
        $this->errors[] = $message;
    }
    public function writeErrors() {
        foreach ($this->errors as $error) {
            error_log($error);
        }
    }

    public function logSuccessMessage($message) {
        $this->success[] = $message;
    }

    public function getSuccessMessages() {
        return $this->success;
    }

    public function getUserMessages() {
        return $this->messages;
    }

//    public function getErrors() {
//        return implode(', ', $this->errors);
//    }

//    public function getSuccessMessages() {
//        return implode(', ', $this->success);
//    }

    public function displaySuccessMessage() {
        if (!empty($this->success)) : ?>
            <ul class="success-messages">
                <?php foreach ($this->success as $error): ?>
                    <li><?php echo htmlspecialchars($error); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif;
    }
    public function displayUserMessage() {
        if (!empty($this->messages)) : ?>
            <ul class="error">
                <?php foreach ($this->messages as $index => $error): ?>
                    <li><?php echo isset($this->htmlMessages[$index]) ? $error : htmlspecialchars((string)$error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif;
        $this->messages=[];
        $this->htmlMessages=[];
    }
}
