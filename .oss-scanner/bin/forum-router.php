<?php
// Router for PHP's built-in server: files under public/ are served as they are, everything else goes to Flarum.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file('/opt/flarum/public'.$path)) {
    return false;
}
chdir('/opt/flarum/public');
require '/opt/flarum/public/index.php';
