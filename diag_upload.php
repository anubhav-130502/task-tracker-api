<?php
// TEMPORARY diagnostic script - delete after use, do not commit.
// Upload this to the server (e.g. alongside public/index.php, or anywhere
// reachable), then from your machine run:
//   curl -F "file=@/path/to/small/testfile.png" https://rxconnect.space/taskio/diag_upload.php
// (adjust the URL to wherever you place this file)
// It reports exactly what PHP itself sees for this request - $_FILES,
// $_POST, key ini limits, and raw input size - with no app code involved.

header('Content-Type: application/json');

echo json_encode([
    'php_version'          => PHP_VERSION,
    'sapi'                 => PHP_SAPI,
    'request_method'       => $_SERVER['REQUEST_METHOD'] ?? null,
    'content_type_header'  => $_SERVER['CONTENT_TYPE'] ?? null,
    'content_length_header'=> $_SERVER['CONTENT_LENGTH'] ?? null,
    'ini' => [
        'upload_max_filesize'   => ini_get('upload_max_filesize'),
        'post_max_size'         => ini_get('post_max_size'),
        'file_uploads'          => ini_get('file_uploads'),
        'max_file_uploads'      => ini_get('max_file_uploads'),
        'enable_post_data_reading' => ini_get('enable_post_data_reading'),
        'upload_tmp_dir'        => ini_get('upload_tmp_dir') ?: sys_get_temp_dir(),
    ],
    'upload_tmp_dir_writable' => is_writable(ini_get('upload_tmp_dir') ?: sys_get_temp_dir()),
    'FILES' => $_FILES,
    'POST_keys' => array_keys($_POST),
    'raw_input_bytes' => strlen(file_get_contents('php://input')),
], JSON_PRETTY_PRINT);
