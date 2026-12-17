<?php
/**
 * Shown for a page that doesn't exist or isn't active. Both cases get the
 * same response so an inactive page can't be told apart from a missing one.
 *
 * @category
 * @package  Nsfproject\helper
 **/
?>
<h2>Page not found</h2>
<p>The page you are looking for doesn't exist or is no longer available.</p>
<p><a href="<?php echo \Nsfproject\helper\helper::e(WEB_PATH); ?>/">Return to the home page</a></p>
