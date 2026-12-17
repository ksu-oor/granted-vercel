<?php
/**
 * Created by PHPStorm
 * User: bteague
 * Date: 4/27/26
 * Time: 4:58 PM
 * PHP Version: 7.4+
 *
 * @category
 * @package
 * @author   Bryan Teague <bryant@sandiego.edu>
 * @license  https://github.sandiego.edu.com/ GPL
 * @link     https://github.sandiego.edu.com/
 **/
?>
<h2>You must be logged in to view this page.</h2>
<p>You will be redirected to login in 5 seconds.</p>
<?php
// REQUEST_URI is whatever the visitor typed. URL-encode it as a query value,
// then emit the whole address as a JSON string (with <, >, &, ' and " as \u
// escapes) so it can't close the string or the <script> block.
$loginUrl = WEB_PATH . '/login.php?return=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '/'));
?>
<script>
    setTimeout(function() {
        window.location.href = <?php echo json_encode($loginUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    }, 5000);
</script>
<noscript><p><a href="<?php echo \Nsfproject\helper\helper::e($loginUrl); ?>">Log in</a></p></noscript>