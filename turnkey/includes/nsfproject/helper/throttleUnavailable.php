<?php
/**
 * Thrown when a login or password-reset attempt can't be counted, because
 * the auth_attempts table can't be read, written or created.
 *
 * The attempt must then be refused: letting it through would mean unlimited
 * password guesses for as long as the table stays broken. Code that counts
 * attempts lets this propagate, so a caller that forgets to handle it ends
 * in an error page rather than in an unlimited login.
 *
 * @category
 * @package  Nsfproject\helper
 **/

namespace Nsfproject\helper;

class throttleUnavailable extends \RuntimeException
{
}
