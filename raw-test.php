<?php
header('Content-Type: application/json');
echo json_encode([
    'files_raw'       => $_FILES,
    'post_raw'        => $_POST,
    'upload_tmp_dir'  => ini_get('upload_tmp_dir') ?: '(default: ' . sys_get_temp_dir() . ')',
    'tmp_dir_writable' => is_writable(ini_get('upload_tmp_dir') ?: sys_get_temp_dir()),
    'upload_max_filesize' => ini_get('upload_max_filesize'),
    'post_max_size'   => ini_get('post_max_size'),
    'max_file_uploads' => ini_get('max_file_uploads'),
    'content_length_header' => $_SERVER['CONTENT_LENGTH'] ?? null,
    'request_method'  => $_SERVER['REQUEST_METHOD'] ?? null,
], JSON_PRETTY_PRINT);