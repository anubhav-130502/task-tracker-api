<?php
// TEMPORARY diagnostic - delete after use.
// Pinpoints exactly which ini file(s) PHP is really loading for this
// vhost/directory, and whether any .user.ini overrides exist in the path.

header('Content-Type: application/json');

$dir = __DIR__;
$userIniFiles = [];

// Walk from this file's directory up to the filesystem root, checking for
// a .user.ini at each level - LiteSpeed (like PHP-FPM) applies these
// per-directory, and it's the classic place a "200" ends up hiding even
// though the global php.ini says something else entirely.
while (true) {
    $candidate = $dir . DIRECTORY_SEPARATOR . '.user.ini';
    if (is_file($candidate)) {
        $userIniFiles[$candidate] = @file_get_contents($candidate);
    }
    $parent = dirname($dir);
    if ($parent === $dir) {
        break;
    }
    $dir = $parent;
}

echo json_encode([
    'post_max_size_effective'   => ini_get('post_max_size'),
    'upload_max_filesize_effective' => ini_get('upload_max_filesize'),
    'php_ini_loaded_file'       => php_ini_loaded_file(),
    'php_ini_scanned_files'     => php_ini_scanned_files(),
    'user_ini_filename_directive' => ini_get('user_ini.filename'),
    'user_ini_cache_ttl'        => ini_get('user_ini.cache_ttl'),
    'user_ini_files_found'      => $userIniFiles,
    'sapi'                      => PHP_SAPI,
    'this_script_path'          => __FILE__,
], JSON_PRETTY_PRINT);
