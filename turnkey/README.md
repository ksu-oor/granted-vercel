# nsfproject
NSF Project standalone website to display research information

## Database files
Database files are seeded with 2 example pages,  the HERD dashboard, publicly available, and the R&D research page which is currently set to secure, meaning you must be logged in to see it. You can change the secure setting to false to make it public.  

No user accounts are seeded. The first admin account is created during setup, see [Admin Login](#admin-login).

## Setup
1. Download a copy of the repository.
2. Create a database and user with appropriate permissions.
3. Place the Includes directory in a location on your server that is not in the webpath, but PHP is able to access. (Check your php.ini file for open_base_dir settings if you are unsure where this is.) Please note: the includes directory is required to be the directory that contains the nsfproject folder.
4. Confirm that apache can write to the following directories:  nsfproject/assets/nsfproject/settings/ and includes/nsfproject/conf/.  This is needed for the setup process to write the necessary configuration files, and for the project to function properly.
   1. You will need to download the composer.phar file from https://getcomposer.org/download/ and place it in your includes folder.
   2. cd to your includes folder, then run 
```php composer.phar install  --optimize-autoloader --no-dev``` from the command line to install the necessary dependencies into includes/nsfproject/vendor, and to build your autoloader.  All of which is needed for the project to function. This step does not need to be done on the server, but it is recommended to do so, as it will save time and bandwidth on the server.  If you do not have access to the command line on your server, you can run this command on your local machine, and then upload the includes/nsfproject/vendor directory to your server.
4. Place the nsfproject folder in the webpath of your server.  Please note, the nsfproject folder is needed.
   1. If you place the nsfproject folder below the toplevel of the webpath (directly in the HTML directory), you will need to update the .htaccess file to include the webpath (from the html folder to the nsfproject folder) to the nsfproject folder in the RewriteBase directive.  For example, if you place the nsfproject folder in a subdirectory called "nsf", you would change the RewriteBase directive to "RewriteBase /nsf/nsfproject/".  If you place the nsfproject folder directly in the HTML directory, you can leave the RewriteBase directive as is.
5. point your browser to your server and webpath, and you should see page one of the setup process.  Follow the instructions to complete the setup.  You will need to provide the database credentials you created in step 2, the location of the Includes directory from step 3, the public address of the site (see [Site address](#site-address)), and an email and password (at least 12 characters) for the first admin account.
6. You will be given the opportunity to remove the setup files after the setup is complete, it is recommended to do so for security reasons. Once setup has written `assets/nsfproject/settings/settings.php`, the setup pages refuse to run again.  
7. Once the setup is complete, log in to the admin dashboard with the admin account you created during setup, see [Admin Login](#admin-login).  From there you can create new pages, edit existing pages, and manage users.

## Password pepper
Passwords are hashed with bcrypt after an HMAC with a secret "pepper". The pepper is never stored in source code. Setup generates a random one and writes it to the `[security]` section of `includes/nsfproject/conf/conf.ini`; the `APP_PEPPER` environment variable overrides it. If no pepper of at least 32 characters is configured, logins and password changes are refused.

**Upgrading an existing install:** earlier versions hardcoded the pepper in `helper.php`, and it is public in this repository's history. Add a new random pepper and keep the old one only for migration:

```ini
[security]
pepper = "<output of: openssl rand -hex 32>"
legacyPepper = "<the value previously in helper.php>"
```

Each user's hash is upgraded to the new pepper on their next login. Remove `legacyPepper` once everyone has logged in; anyone who hasn't will need to use "Forgot Password".

## Site address
<span id='site-address'></span>

Links in password reset and new-account emails are built from one configured address, `[site] baseUrl` in `includes/nsfproject/conf/conf.ini` (or the `APP_BASE_URL` environment variable, which overrides it). Setup asks for it, and an admin can change it under Configuration > edit. It is the address only, for example `https://research.example.edu`; the path to the site is added for you.

The address is never taken from the incoming request. A request can claim any host name, so a link built from it could send a user's reset token to someone else's server.

**Upgrading an existing install:** older `conf.ini` files have no site address. Until one is set, no password emails are sent, and every admin page shows a reminder. Add it under Configuration > edit, or by hand:

```ini
[site]
baseUrl = "https://research.example.edu"
```

## Login and password reset limits
Repeated failures are counted and refused for a while once a limit is reached:

| What | Limit |
|---|---|
| Failed logins for one account, from browsers that have not logged in to it before | 5 in 15 minutes |
| Failed logins from one browser that has logged in to the account before | 5 in 15 minutes |
| Failed logins from one client address | 20 in 15 minutes |
| Password reset emails for one account | 1 every 15 minutes |
| Password reset requests from one client address | 10 per hour |
| Invalid reset links opened from one client address | 10 in 15 minutes |

A blocked login is refused even with the right password, until the oldest failures are 15 minutes old. Completing a password reset lifts the block on that account. The limits are in `includes/nsfproject/helper/throttle.php`.

**Remembered browsers.** Anyone who knows a user's email address can use up that account's failed logins. So that this does not keep the user out, a successful login (or a completed password reset) leaves a cookie named `nsf_device` in the browser for 180 days. A login from a browser that has this cookie for the account is counted separately: failed attempts by other people, even from the same network, do not block it. The cookie is not a login and the password is still required. Clearing cookies, using a private window or changing the pepper makes a browser unknown again.

**Reset emails.** At most one reset email is sent per account every 15 minutes. A request inside that time gets the same answer on screen and sends nothing, because the earlier email is still in the user's inbox and its link still works: asking for a new link does not cancel earlier ones.

What these limits do not prevent:
- Someone who knows a user's address can still block logins to that account from browsers that have never logged in to it. The user is not affected in a remembered browser, and in any other browser Forgot Password gets them in.
- Everyone behind one network address shares the per-address limits, so one person on a network can use them up for the others there. Remembered browsers are not affected when logging in.
- Up to four reset emails an hour can be triggered for one account.

The counts are kept in the `auth_attempts` table, which stores a hash of the email address, client address or browser cookie, not the value itself. Setup creates the table. On an install from before this feature it is created the first time it is needed; if your database user is not allowed to create tables, create it yourself from the `auth_attempts` definition in `includes/nsfproject/conf/tables.sql` (or `tables_postgres.sql`). **If the table can't be used, sign-in and password reset are refused** with a "temporarily unavailable" message, and the reason is written to the PHP error log. Attempts that can't be counted are not let through, since that would allow unlimited password guessing. People who are already logged in stay logged in.

**Behind a reverse proxy or load balancer:** every visitor reaches PHP from the proxy's address, so they would all share one limit. If, and only if, your proxy sets the `X-Forwarded-For` header itself, tell the app to use it by adding `trustProxy = 1` to the `[security]` section of `conf.ini` (or setting `APP_TRUST_PROXY=1`). Leave it off when visitors connect to the web server directly: they could then send the header themselves and choose their own address. If forwarded requests arrive from a private address while this is off, the PHP error log says so.

## Users
This project supports regular users and admin users.  Regular users can view pages that are set to secure.  Admin users can view all pages, and can also create, edit, and delete pages, as well as manage users.  It is recommended to create a new admin user and delete the default admin user for security reasons.
### Passsword reset link / Password set email 
We utilize a token based system for password resets and password set emails.  When a user requests a password reset, they will be sent an email with a link to reset their password.  The link will contain a token that is valid for 1 hour.  If the token is expired, the user will need to request a new password reset email.  The same process is used for setting a password for a new user.  The user will be sent an email with a link to set their password, and the link will contain a token that is also valid for 1 hour.  If the token is expired, the user can get a new one with the forgot password link.

A link works once. Requesting a new link does not cancel earlier ones, so nobody else can invalidate the link you were just sent by asking for another; completing a reset cancels every outstanding link for that account. Only a hash of the token is stored in the database, so the `password_resets` table can't be used to reset anyone's password. Changing a password logs out every other session of that user.

### Email addresses ignore letter case
A user can type their email in any mix of upper and lower case when logging in or asking for a password reset; it is matched to the account either way, on every supported database.

### Changes to a user take effect immediately
The user's account is read from the database on every request. Deleting a user logs them out, and changing their level (for example from Administrator to Viewer) applies to their very next page.

## Pages
Pages can be set to secure or public, and you can set one page to be the homepage.  If a user tries to access a secure page without being logged in, they will be redirected to the login page.  Once they log in, they will be redirected back to the page they were trying to access.

A page that is not active is left out of the navigation and cannot be opened by its address either: visitors get the same "Page not found" (404) as for a page that doesn't exist. Administrators can still open it to preview it, with a notice that it is not active.

The content and embed of a page are HTML and are shown as written, so only give the admin level to people you trust to edit the site. Everything else (page titles, the site title, school name, footer links) is treated as plain text.

## CSS Overrides
Located in the css directory is a file called overrides.css.  This file is loaded after the default CSS files, and can be used to override any of the default styles.  This file is not included in the setup process, so you will need to modify the file as needed, setting your colors, fonts, and other styles to match your branding. If needed, you can also adjust the header-height, if your logo is a different shape, and the max-width of the site.  

## Admin login:
<span id='admin-login'></span>

There is no default admin account. The first admin is created from the email and password you enter during setup (or, for the container/Vercel deployment, from the `ADMIN_EMAIL` / `ADMIN_PASSWORD` environment variables; see the top-level README). Additional users are added from the admin dashboard and set their own password through the emailed link.

Earlier versions of this project seeded an `admin@admin.com` account whose password was published here. If your database still contains that account, logins to it are now refused: create a new admin, then delete it.
