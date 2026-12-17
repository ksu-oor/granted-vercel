<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/7/26
 * Time: 3:11 PM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/

namespace Nsfproject\helper;

class setupForm
{
    var $form;
    var $translate=array(
        'siteTitle'=>'Site Title',
        'schoolName'=>'School Name',
        'resourceLink'=>'Resource Link',
        'override'=>'CSS Override file name',
        'includesdir'=>'Includes Directory',
        'baseUrl'=>'Site Address'
    );
    var $header;
    var $footer;
    var $database;
    var $CSS;
    var $includesdir;
    var $site;
/* setupform works with the Ini file, example output from readini:
array ( 'header' =>
            array ( 'siteTitle' => 'NSF Project Dashboard',
                    'logo' => 'https://www.sandiego.edu/assets/global/images/sandiego-logo.png',
                    'schoolName' => 'University of San Diego', ),
        'footer' =>
            array ( 'email' => 'bryant@sandiego.edu',
                    'copyright' => 'Copyright 2024 University of San Diego. All rights reserved.',
                    'logo' => '',
                    'schoolName' => '',
                    'resourceLink' =>
                        array ( 0 => '[University of San Diego](https://www.sandiego.edu/)', ), ),
        'database' =>
            array ( 'host' => 'simmons.sandiego.edu',
                    'port' => 3306,
                    'dbname' => 'nsfproject',
                    'user' => 'nsfproject',
                    'password' => '********', ),
        'CSS' => array ( 'override' => '', ), )
*/
    public function __construct($array,$includesdir) {
        if ($this->validateArray($array)) {
            $this->header = $array['header'];
            $this->footer = $array['footer'];
            $this->database = $array['database'];
            $this->CSS = $array['CSS'];
            $this->site = ['baseUrl' => (string)($array['site']['baseUrl'] ?? '')];
            if ($this->site['baseUrl'] === '') {
                $this->site['baseUrl'] = self::currentOrigin();
            }
            if (!empty($array['includesdir']['includesdir'])) {
                $this->includesdir = $array['includesdir'];
            } else {
                $this->includesdir=['includesdir'=>$includesdir];
            }

        } else {
            throw new \InvalidArgumentException("Invalid configuration array provided to setupForm.");
        }
    }

    private function validateArray($array) {
        if (!is_array($array)) {
            return false;
        }
        $requiredSections = ['header', 'footer', 'database', 'CSS'];
        foreach ($requiredSections as $section) {
            if (!isset($array[$section])) {
                return false;
            }
        }
        return true;
    }
    
    /**
     * Address the installer is using right now, offered as the default for
     * the Site Address field. It is only a suggestion taken from the request:
     * the installer sees it, can change it, and what they submit is what gets
     * saved. Nothing after setup reads the address from a request.
     */
    private static function currentOrigin(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        return $host === '' ? '' : (string)helper::normalizeBaseUrl(($https ? 'https://' : 'http://') . $host);
    }

    private function labelInput($displaykey, $formvalue, $key,$required=true) {
        // Values can come back from a failed submission, so they are escaped.
        $formvalue = htmlspecialchars((string)$formvalue, ENT_QUOTES);
        $return = "<div class='labelInput'>";
        $return .="<label for='{$key}'>{$displaykey}</label>\r\n";
        $return .="<input type='text' name='{$key}' value='{$formvalue}' ".($required?"required":"")."/>\r\n";
        $return .="</div>";
        return $return;
    }

    private function labelTextArea($formkey, $formvalue)
    {
        $formvalue = htmlspecialchars((string)$formvalue, ENT_QUOTES);
        $return = "<div class= 'labelInput'>";
        $return .="<label for='{$formkey}'>{$formkey}</label>\r\n";
        $return .="<textarea id='{$formkey}'  name='{$formkey}'>{$formvalue}</textarea>\r\n";
        $return .="</div>";
        return $return;
    }

    public function buildSetupForm() {
        // This method would generate the HTML form based on the properties of the class.
        $this->form='<fieldset><legend>Header Settings</legend>' . "\r\n";
        foreach($this->header as $key => $value) {
            $formkey=$this->translate[$key]??$key;
            $formvalue=$value;
            $this->form .= $this->labelInput($formkey, $formvalue,$key);
        }
        $this->form .="</fieldset>\r\n";
        $this->form .='<fieldset><legend>Footer Settings</legend>' . "\r\n";
        foreach($this->footer as $key => $value) {
            $formkey=$this->translate[$key]??$key;
            if ($key === 'resourceLink') {
                $mykey=$key . "[]";
                foreach ($value as $link) {
                    $formvalue=$link;
                    $this->form .= $this->labelInput($formkey, $formvalue,$mykey);
                }
                $this->form .= "<p>You will be able to add more resource links after completing setup.</p>\r\n";
            } else {
                $formvalue = $value;
                $this->form .= $this->labelInput($formkey, $formvalue,$key);
            }
        }
        $this->form .="</fieldset>\r\n";
        $this->form .='<fieldset><legend>Database Connection Settings</legend>' . "\r\n";
        foreach ($this->database as $key => $value) {
            $formkey=$this->translate[$key]??$key;
            $formvalue=$value;
            $this->form .= $this->labelInput($formkey, $formvalue,$key);

        }
        $this->form .="</fieldset>\r\n";
        $this->form.='<fieldset><legend>Includes Directory Location</legend>' . "\r\n";
        foreach($this->includesdir as $key => $value) {
            $formkey=$this->translate[$key]??$key;
            $formvalue=$value;
            $this->form .= $this->labelInput($formkey, $formvalue,$key);
        }
        $this->form .="</fieldset>\r\n";
        $this->form .='<fieldset><legend>Site Address</legend>' . "\r\n";
        foreach ($this->site as $key => $value) {
            $formkey=$this->translate[$key]??$key;
            $this->form .= $this->labelInput($formkey, $value,$key);
            $this->form .= "<p>The public address people use to reach this site, for example https://research.example.edu. Password reset and new-account emails link to it.</p>\r\n";
        }
        $this->form .="</fieldset>\r\n";
        $this->form .='<fieldset><legend>CSS Override File</legend>' . "\r\n";
        foreach ($this->CSS as $key => $value) {
            $formkey=$this->translate[$key]??$key;
            $formvalue=$value;
            $this->form .= $this->labelInput($formkey, $formvalue,$key,false);
            $this->form .= "<p>This should be the webpath to where you have placed your CSS override file.  For example, if you have placed your CSS override file in the css directory of this project, you would enter '/nsfproject/assets/nsfproject/css/yourfilename.css'.</p>\r\n";
        }
        $this->form .="</fieldset>\r\n";
        $this->form .= $this->buildAdminFieldset();
    }

    /**
     * First administrator account. There is no seeded default admin, so setup
     * creates one from these fields. The password is never echoed back.
     */
    private function buildAdminFieldset() {
        $minLength = helper::MIN_ADMIN_PASSWORD_LENGTH;
        $email = htmlspecialchars((string)($_POST['adminEmail'] ?? ''), ENT_QUOTES);
        $first = htmlspecialchars((string)($_POST['adminFirst'] ?? ''), ENT_QUOTES);
        $last = htmlspecialchars((string)($_POST['adminLast'] ?? ''), ENT_QUOTES);
        $return = '<fieldset><legend>Administrator Account</legend>' . "\r\n";
        $return .= "<div class='labelInput'><label for='adminEmail'>Admin Email</label>\r\n<input type='email' id='adminEmail' name='adminEmail' value='{$email}' required/>\r\n</div>";
        $return .= "<div class='labelInput'><label for='adminFirst'>Admin First Name</label>\r\n<input type='text' id='adminFirst' name='adminFirst' value='{$first}' required/>\r\n</div>";
        $return .= "<div class='labelInput'><label for='adminLast'>Admin Last Name</label>\r\n<input type='text' id='adminLast' name='adminLast' value='{$last}' required/>\r\n</div>";
        $return .= "<div class='labelInput'><label for='adminPassword'>Admin Password</label>\r\n<input type='password' id='adminPassword' name='adminPassword' minlength='{$minLength}' autocomplete='new-password' required/>\r\n</div>";
        $return .= "<p>At least {$minLength} characters. You will use this account to log in once setup is complete.</p>\r\n";
        $return .= "</fieldset>\r\n";
        return $return;
    }

    public function display($url) {
        echo "<form action='{$url}' method='post'>\r\n";
        echo $this->form;
        echo "<button class='button' type='submit'>Submit Information</button>\r\n";
        echo "</form>\r\n";
    }
}