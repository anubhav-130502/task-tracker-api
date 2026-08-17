<?php
header('Content-Type: application/json');
echo json_encode([
    'post_max_size_raw'   => ini_get('post_max_size'),
    'post_max_size_bytes' => (int) ini_get('post_max_size'),
    'upload_max_filesize' => ini_get('upload_max_filesize'),
    'loaded_ini'           => php_ini_loaded_file(),
    'scanned_inis'         => php_ini_scanned_files(),
    'sapi'                 => PHP_SAPI,
]);
