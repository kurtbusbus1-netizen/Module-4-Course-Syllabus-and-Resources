<?php
// What this file does: Validates file uploads (extension, real MIME, OpenXML/PDF structure, size) and manages stored files.
// Who can use it: Internal helper loaded automatically by shared/bootstrap.php.
// What it uses: $CONFIG['uploads'], database helpers (q_all, q_val), and format_bytes().

/**
 * Validates an uploaded file and saves it in database/uploads/ with a random filename.
 * Returns ['ok' => true, 'file_name' => ..., 'stored_name' => ..., 'file_size' => ..., 'mime_type' => ...]
 * or ['ok' => false, 'error' => '...'].
 */
function handle_secure_upload(array $file, string $typeGroup = 'resource_types'): array
{
    global $CONFIG;

    $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'The file is larger than the server upload limit.',
            UPLOAD_ERR_FORM_SIZE  => 'The file exceeds the 20 MB maximum size.',
            UPLOAD_ERR_PARTIAL    => 'The file was only partially uploaded. Please try again.',
            UPLOAD_ERR_NO_FILE    => 'Please choose a file to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload folder is missing.',
            UPLOAD_ERR_CANT_WRITE => 'Could not write uploaded file to disk.',
        ];
        return ['ok' => false, 'error' => $messages[$errCode] ?? 'Upload failed. Please try again.'];
    }

    $tmpPath  = (string)($file['tmp_name'] ?? '');
    $rawName  = (string)($file['name'] ?? '');
    $fileSize = (int)($file['size'] ?? 0);
    $maxBytes = (int)$CONFIG['uploads']['max_bytes'];

    // Reject path traversal tricks or null bytes in the uploaded filename
    if ($rawName === '' || str_contains($rawName, "\0") || str_contains($rawName, '..') || str_contains($rawName, '/') || str_contains($rawName, '\\')) {
        return ['ok' => false, 'error' => 'Invalid file name. Please rename the file and try again.'];
    }
    $originalName = basename($rawName);
    if ($originalName === '' || strlen($originalName) > 180 || !is_file($tmpPath)) {
        return ['ok' => false, 'error' => 'Invalid uploaded file.'];
    }
    if ($fileSize <= 0) {
        return ['ok' => false, 'error' => 'The selected file is empty.'];
    }
    if ($fileSize > $maxBytes) {
        return ['ok' => false, 'error' => 'File is too large. Maximum allowed size is ' . format_bytes($maxBytes) . '.'];
    }

    // Reject double / executable extensions (e.g., file.php.pdf, malware.exe.docx)
    if (preg_match('/\.(php\d*|phtml|phar|exe|bat|cmd|sh|js|mjs|html?|svg|asp|aspx|jsp|py|rb|pl|cgi|dll|msi|vbs|ps1|scr|com)\./i', $originalName)) {
        return ['ok' => false, 'error' => 'Double or executable file extensions (such as file.php.pdf) are not allowed.'];
    }

    $allowedMap = $CONFIG['uploads'][$typeGroup] ?? [];
    $ext        = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!isset($allowedMap[$ext])) {
        $allowedList = strtoupper(implode(', ', array_keys($allowedMap)));
        return ['ok' => false, 'error' => "File type .$ext is not allowed. Accepted formats: $allowedList."];
    }

    // Inspect real MIME type using fileinfo
    $detectedMime = '';
    if (class_exists('finfo')) {
        $finfo        = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)($finfo->file($tmpPath) ?: '');
    }
    if ($detectedMime === '' || !in_array($detectedMime, $allowedMap[$ext], true)) {
        return ['ok' => false, 'error' => "File content does not match the .$ext format (detected: " . ($detectedMime ?: 'unknown') . ")."];
    }

    // Extra structural checks for PDF, Office OpenXML, and plain text files
    if ($ext === 'pdf') {
        $head = (string)file_get_contents($tmpPath, false, null, 0, 5);
        if ($head !== '%PDF-') {
            return ['ok' => false, 'error' => 'This file does not appear to be a valid PDF document.'];
        }
    } elseif (in_array($ext, ['docx', 'pptx', 'xlsx'], true)) {
        $head = (string)file_get_contents($tmpPath, false, null, 0, 2);
        if ($head !== 'PK') {
            return ['ok' => false, 'error' => 'This file does not appear to be a valid .' . strtoupper($ext) . ' document.'];
        }
        // Verify genuine OpenXML structure (rejects plain .zip files renamed to .docx/.pptx/.xlsx)
        $hasOpenXml = false;
        if (class_exists('ZipArchive')) {
            $zip        = new ZipArchive();
            $opened     = ($zip->open($tmpPath) === true);
            $hasOpenXml = $opened && ($zip->locateName('[Content_Types].xml') !== false);
            if ($opened) {
                $zip->close();
            }
        } else {
            // Pure-PHP fallback when php_zip is not enabled: inspect ZIP header & central directory bytes
            $headChunk = (string)file_get_contents($tmpPath, false, null, 0, 65536);
            $tailOff   = max(0, $fileSize - 65536);
            $tailChunk = $tailOff > 0 ? (string)file_get_contents($tmpPath, false, null, $tailOff, 65536) : '';
            $hasOpenXml = str_contains($headChunk, '[Content_Types].xml') || str_contains($tailChunk, '[Content_Types].xml');
        }
        if (!$hasOpenXml) {
            return ['ok' => false, 'error' => 'This archive is not a valid .' . strtoupper($ext) . ' Office document.'];
        }
    } elseif ($ext === 'txt') {
        $sample = (string)file_get_contents($tmpPath, false, null, 0, 512);
        if (str_contains($sample, "\0") || str_starts_with($sample, 'MZ')) {
            return ['ok' => false, 'error' => 'This file contains binary data and is not a valid plain text (.txt) file.'];
        }
    }

    // Store with random filename inside database/uploads/
    $uploadDir = $CONFIG['uploads']['dir'];
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }
    $storedName = date('Ymd_His') . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
    $destPath   = $uploadDir . '/' . $storedName;

    $moved = is_uploaded_file($tmpPath)
        ? move_uploaded_file($tmpPath, $destPath)
        : rename($tmpPath, $destPath);

    if (!$moved) {
        return ['ok' => false, 'error' => 'Could not save the uploaded file on the server.'];
    }

    $safeDisplayName = preg_replace('/[^\w.\- ()]/u', '_', $originalName) ?: ('file.' . $ext);

    $canonicalMimes = [
        'pdf'  => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'txt'  => 'text/plain; charset=utf-8',
    ];

    return [
        'ok'          => true,
        'file_name'   => $safeDisplayName,
        'stored_name' => $storedName,
        'file_size'   => $fileSize,
        'mime_type'   => $canonicalMimes[$ext] ?? $detectedMime,
    ];
}

/**
 * Deletes a single file from database/uploads/ safely (using basename only).
 */
function delete_stored_file(?string $storedName): void
{
    global $CONFIG;
    if (!$storedName) {
        return;
    }
    $clean = basename($storedName);
    $full  = $CONFIG['uploads']['dir'] . '/' . $clean;
    if (is_file($full)) {
        @unlink($full);
    }
}

/**
 * Copies a stored upload file with a fresh random filename (used when copying a syllabus across terms).
 */
function duplicate_stored_file(?string $storedName): ?string
{
    global $CONFIG;
    if (!$storedName) {
        return null;
    }
    $clean = basename($storedName);
    $src   = $CONFIG['uploads']['dir'] . '/' . $clean;
    if (!is_file($src)) {
        return null;
    }
    $ext      = strtolower(pathinfo($clean, PATHINFO_EXTENSION)) ?: 'pdf';
    $copyName = date('Ymd_His') . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
    $dst      = $CONFIG['uploads']['dir'] . '/' . $copyName;
    return @copy($src, $dst) ? $copyName : null;
}

/**
 * Deletes all uploaded syllabus and resource files belonging to one or more courses.
 * Called before deleting a course, subject, or academic term so no orphan files stay on disk.
 */
function delete_course_files(array $courseIds): void
{
    foreach ($courseIds as $cid) {
        $cid = (int)$cid;
        if ($cid <= 0) {
            continue;
        }
        $sylFile = q_val("SELECT file_path FROM syllabi WHERE course_id = ?", [$cid]);
        if ($sylFile) {
            delete_stored_file((string)$sylFile);
        }
        $resFiles = q_all("SELECT stored_name FROM resources WHERE course_id = ? AND stored_name IS NOT NULL", [$cid]);
        foreach ($resFiles as $rf) {
            delete_stored_file((string)$rf['stored_name']);
        }
    }
}
