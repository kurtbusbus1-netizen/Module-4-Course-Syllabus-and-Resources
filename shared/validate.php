<?php
// What this file does: Validates all user inputs on the server (rooms, person names, labels, numbers, codes, terms, dates, schedules, passwords, URLs).
// Who can use it: Internal helper loaded automatically by shared/bootstrap.php.
// What it uses: Built-in PHP string, regex, filter_var, and DateTime functions only.

/**
 * Validates a person's name (user, faculty, student, instructor).
 * Allows letters (including accented), single spaces, apostrophes, periods, and hyphens only.
 * Rejects digits, HTML/script tags, emojis, symbols, consecutive punctuation, and spaces-only values.
 */
function validate_person_name(string $raw, int $min = 2, int $max = 60): array
{
    $clean = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    $len   = mb_strlen($clean);

    if ($clean === '') {
        return ['ok' => false, 'value' => '', 'error' => 'Name is required and cannot be blank.'];
    }
    if ($len < $min || $len > $max) {
        return ['ok' => false, 'value' => '', 'error' => "Name must be between $min and $max characters."];
    }
    // Reject digits, symbols, and repeated punctuation jokes (e.g., "A...B", "John--Doe")
    if (!preg_match("/^[\p{L}][\p{L}\s'.\-]*[\p{L}\.]$/u", $clean) || preg_match("/[.'\-]{2,}/u", $clean)) {
        return ['ok' => false, 'value' => '', 'error' => "Name may only contain letters, spaces, apostrophes ('), periods (.), and hyphens (-), with no numbers or repeated symbols."];
    }
    preg_match_all('/\p{L}/u', $clean, $letters);
    if (count($letters[0]) < 2) {
        return ['ok' => false, 'value' => '', 'error' => 'Please enter a valid name with at least 2 letters.'];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Validates an integer field strictly (digits only — rejects letters, decimals, negatives, leading-zero padding, arrays, symbols).
 */
function validate_int_range($raw, int $min, int $max, string $label): array
{
    if (!is_string($raw) && !is_int($raw)) {
        return ['ok' => false, 'value' => 0, 'error' => "$label must be a whole number between $min and $max."];
    }
    $str = trim((string)$raw);
    if ($str === '' || !preg_match('/^(0|[1-9]\d*)$/', $str)) {
        return ['ok' => false, 'value' => 0, 'error' => "$label must be a whole number with digits only (no decimals, signs, or leading zeros)."];
    }
    if (strlen($str) > 9) {
        return ['ok' => false, 'value' => 0, 'error' => "$label must be between $min and $max."];
    }
    $num = (int)$str;
    if ($num < $min || $num > $max) {
        return ['ok' => false, 'value' => 0, 'error' => "$label must be between $min and $max."];
    }
    return ['ok' => true, 'value' => $num, 'error' => ''];
}

/**
 * Validates a positive integer ID from GET/POST. Returns 0 if invalid.
 */
function parse_positive_id($raw): int
{
    $str = is_string($raw) || is_int($raw) ? trim((string)$raw) : '';
    if ($str === '' || !preg_match('/^[1-9]\d*$/', $str) || strlen($str) > 9) {
        return 0;
    }
    $val = (int)$str;
    return $val > 0 ? $val : 0;
}

/**
 * Validates a plain text field (descriptions, overview, policies, notes).
 * Explicitly rejects raw HTML tags (< or >), strips control characters, trims whitespace, and enforces min/max length.
 */
function validate_text(string $raw, string $label, bool $required = true, int $maxLen = 255, int $minLen = 0): array
{
    if (preg_match('/[<>]/', $raw)) {
        return ['ok' => false, 'value' => '', 'error' => "$label cannot contain HTML tags (< or >)."];
    }
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw) ?? $raw;
    $clean = trim($clean);

    if ($required && $clean === '') {
        return ['ok' => false, 'value' => '', 'error' => "$label is required and cannot be blank."];
    }
    $len = mb_strlen($clean);
    if ($clean !== '' && $minLen > 0 && $len < $minLen) {
        return ['ok' => false, 'value' => '', 'error' => "$label must be at least $minLen characters."];
    }
    if ($len > $maxLen) {
        return ['ok' => false, 'value' => '', 'error' => "$label must be $maxLen characters or fewer."];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Validates a meaningful title or label (Subject title, Resource title, Unit title, Grading component, Objective).
 * Blocks digits-only jokes (e.g., "6767676") and punctuation-only text by requiring at least 2 real letters.
 */
function validate_label_text(string $raw, string $label, int $minLen = 3, int $maxLen = 120): array
{
    $collapsed = preg_replace('/\s+/u', ' ', $raw) ?? $raw;
    $chk       = validate_text($collapsed, $label, true, $maxLen, $minLen);
    if (!$chk['ok']) {
        return $chk;
    }
    preg_match_all('/\p{L}/u', $chk['value'], $letters);
    if (count($letters[0]) < 2) {
        return ['ok' => false, 'value' => '', 'error' => "$label must contain a real descriptive name (at least 2 letters, not numbers or symbols only)."];
    }
    return $chk;
}

/**
 * Validates a Room / Lab label (single realistic campus venue).
 * Allowed formats:
 * - "Room 100" .. "Room 599" (also accepts "Rm 203" or bare 3-digit "203", normalized to "Room 203")
 * - "Lab 1" .. "Lab 20" (also accepts "ComLab 1" / "Computer Lab 1", normalized to "Lab 1")
 * - "Lecture Hall 1" .. "Lecture Hall 10"
 * - Standard campus rooms: AVR, Gymnasium, Auditorium, Library, Online, TBA
 * Rejects joke/absurd numbers (e.g., 6767676, Room 67676, Lab 999), multi-room comma strings, and symbols.
 */
function validate_room_label(string $raw, bool $required = false): array
{
    $clean = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    if ($clean === '') {
        return $required
            ? ['ok' => false, 'value' => '', 'error' => 'Room / Lab is required (e.g., Room 203, Lab 1, AVR).']
            : ['ok' => true, 'value' => '', 'error' => ''];
    }
    if (mb_strlen($clean) > 25) {
        return ['ok' => false, 'value' => '', 'error' => 'Room / Lab must be 25 characters or fewer (enter one venue only, e.g., Room 203 or Lab 1).'];
    }
    if (preg_match('/[<>,"\'`;]/', $clean)) {
        return ['ok' => false, 'value' => '', 'error' => 'Enter one Room / Lab only without commas or special symbols (e.g., Room 203, Lab 1, AVR).'];
    }

    // 1. Bare 3-digit room number (100–599) or "Room 100".."Room 599" / "Rm 203"
    if (preg_match('/^(?:(?:room|rm)\.?\s+)?([1-5][0-9]{2})$/i', $clean, $m)) {
        return ['ok' => true, 'value' => 'Room ' . $m[1], 'error' => ''];
    }

    // 2. Computer/Science Lab: "Lab 1" .. "Lab 20" (or "ComLab 1" / "Computer Lab 1")
    if (preg_match('/^(?:computer\s+lab|comlab|lab)\s+([1-9]|1[0-9]|20)$/i', $clean, $m)) {
        return ['ok' => true, 'value' => 'Lab ' . (int)$m[1], 'error' => ''];
    }

    // 3. Lecture Hall: "Lecture Hall 1" .. "Lecture Hall 10"
    if (preg_match('/^lecture\s+hall\s+([1-9]|10)$/i', $clean, $m)) {
        return ['ok' => true, 'value' => 'Lecture Hall ' . (int)$m[1], 'error' => ''];
    }

    // 4. Standard named campus venues
    $namedVenues = [
        'avr'        => 'AVR',
        'gymnasium'  => 'Gymnasium',
        'gym'        => 'Gymnasium',
        'auditorium' => 'Auditorium',
        'library'    => 'Library',
        'online'     => 'Online',
        'tba'        => 'TBA',
    ];
    $lower = strtolower($clean);
    if (isset($namedVenues[$lower])) {
        return ['ok' => true, 'value' => $namedVenues[$lower], 'error' => ''];
    }

    return [
        'ok'    => false,
        'value' => '',
        'error' => 'Enter a valid single room or lab: Room 100–599 (e.g., Room 203), Lab 1–20 (e.g., Lab 1), Lecture Hall 1–10, AVR, Gymnasium, Auditorium, Library, Online, or TBA.',
    ];
}

/**
 * Validates an academic program full name (5–120 chars, letters/spaces/hyphens/ampersands/parentheses only — no digits).
 */
function validate_program_name(string $raw): array
{
    $clean = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    $len   = mb_strlen($clean);
    if ($clean === '') {
        return ['ok' => false, 'value' => '', 'error' => 'Program name is required.'];
    }
    if ($len < 5 || $len > 120) {
        return ['ok' => false, 'value' => '', 'error' => 'Program name must be between 5 and 120 characters.'];
    }
    if (!preg_match('/^[\p{L}][\p{L}\s&\-\(\)\.,]+$/u', $clean)) {
        return ['ok' => false, 'value' => '', 'error' => 'Program name must contain letters only (no numbers or special symbols, e.g., Bachelor of Science in Computer Science).'];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Validates an Academic Term name (e.g., "1st Semester 2026-2027", "Summer 2026").
 * Must be 6–60 chars, contain letters AND a realistic 4-digit year (2000–2099).
 */
function validate_term_name(string $raw): array
{
    $chk = validate_label_text($raw, 'Term name', 6, 60);
    if (!$chk['ok']) {
        return $chk;
    }
    if (!preg_match('/\b20[0-9]{2}\b/', $chk['value'])) {
        return ['ok' => false, 'value' => '', 'error' => 'Term name must include a valid school year (e.g., 1st Semester 2026-2027 or Summer 2026).'];
    }
    if (!preg_match('/^[A-Za-z0-9\s\-\/\.]+$/', $chk['value'])) {
        return ['ok' => false, 'value' => '', 'error' => 'Term name may only contain letters, numbers, spaces, hyphens, and slashes.'];
    }
    return $chk;
}

/**
 * Validates a class meeting start & end time (HH:MM, realistic school hours 06:00–21:30, duration 30 mins – 6 hours).
 */
function validate_meeting_time_range(string $startRaw, string $endRaw): array
{
    $start = trim($startRaw);
    $end   = trim($endRaw);
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $start, $ms) || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $end, $me)) {
        return ['ok' => false, 'start' => '', 'end' => '', 'error' => 'Please enter valid start and end times (HH:MM).'];
    }
    $sMin = ((int)$ms[1] * 60) + (int)$ms[2];
    $eMin = ((int)$me[1] * 60) + (int)$me[2];

    if ($sMin < 360 || $eMin > 1290) { // 06:00 to 21:30
        return ['ok' => false, 'start' => '', 'end' => '', 'error' => 'Class schedules must be within campus hours (06:00 to 21:30).'];
    }
    if ($eMin <= $sMin) {
        return ['ok' => false, 'start' => '', 'end' => '', 'error' => 'End time must be after start time.'];
    }
    $duration = $eMin - $sMin;
    if ($duration < 30 || $duration > 360) {
        return ['ok' => false, 'start' => '', 'end' => '', 'error' => 'Class duration must be between 30 minutes and 6 hours.'];
    }
    return ['ok' => true, 'start' => $start, 'end' => $end, 'error' => ''];
}

/**
 * Validates an email address strictly (max 120 chars, valid syntax, requires domain dot — allows .demo).
 */
function validate_email_address(string $raw): array
{
    $clean = strtolower(trim($raw));
    if ($clean === '' || strlen($clean) > 120 || !filter_var($clean, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'value' => '', 'error' => 'Please enter a valid email address (e.g., name@sis.demo).'];
    }
    $parts = explode('@', $clean, 2);
    if (count($parts) !== 2 || !str_contains($parts[1], '.')) {
        return ['ok' => false, 'value' => '', 'error' => 'Email address must include a valid domain (e.g., name@sis.demo).'];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Validates uppercase alphanumeric codes (generic fallback helper).
 */
function validate_code(string $raw, string $label, int $min = 1, int $max = 20): array
{
    $clean = strtoupper(trim($raw));
    if ($clean === '') {
        return ['ok' => false, 'value' => '', 'error' => "$label is required."];
    }
    $len = strlen($clean);
    if ($len < $min || $len > $max) {
        return ['ok' => false, 'value' => '', 'error' => "$label must be between $min and $max characters."];
    }
    if (!preg_match('/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/', $clean)) {
        return ['ok' => false, 'value' => '', 'error' => "$label may only contain letters, numbers, and optional hyphens."];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Validates a Subject Code: 2–4 uppercase letters + 3 digits whose first digit is year level 1–4.
 * Examples: CS201, IT301, CSP212. Rejects spaces inside, hyphens, symbols, extra/fewer digits, or year 0/5+.
 */
function validate_subject_code(string $raw): array
{
    $clean = strtoupper(trim($raw));
    if ($clean === '') {
        return ['ok' => false, 'value' => '', 'year_level' => 0, 'error' => 'Subject code is required (e.g., CS201, IT301, CSP212).'];
    }
    if (!preg_match('/^[A-Z]{2,4}[1-4][0-9]{2}$/', $clean)) {
        return [
            'ok'         => false,
            'value'      => '',
            'year_level' => 0,
            'error'      => 'Subject code must be 2–4 letters followed by 3 digits starting with year 1–4 (no spaces or hyphens, e.g., CS201, IT301, CSP212).',
        ];
    }
    $yearDigit = (int)$clean[strlen($clean) - 3];
    return ['ok' => true, 'value' => $clean, 'year_level' => $yearDigit, 'error' => ''];
}

/**
 * Extracts the expected year level (1–4) from a valid subject code, or 0 if not determinable.
 */
function subject_year_level(string $subjectCode): int
{
    $clean = strtoupper(trim($subjectCode));
    if (preg_match('/^[A-Z]{2,4}([1-4])[0-9]{2}$/', $clean, $m)) {
        return (int)$m[1];
    }
    return 0;
}

/**
 * Validates a Block / Section format: year level 1–4 followed by ONE uppercase letter (e.g., 2A, 3C).
 * Automatically trims spaces and converts lowercase to uppercase ("2a " -> "2A").
 */
function validate_section(string $raw): array
{
    $clean = strtoupper(trim($raw));
    if ($clean === '') {
        return ['ok' => false, 'value' => '', 'year_level' => 0, 'error' => 'Block / Section is required (year 1–4 + one letter, e.g., 2A, 3C).'];
    }
    if (!preg_match('/^[1-4][A-Z]$/', $clean)) {
        return [
            'ok'         => false,
            'value'      => '',
            'year_level' => 0,
            'error'      => 'Block / Section must be a year level (1–4) followed by one uppercase letter (e.g., 1A, 2B, 3C).',
        ];
    }
    return ['ok' => true, 'value' => $clean, 'year_level' => (int)$clean[0], 'error' => ''];
}

/**
 * Validates a new Program code when adding a program to the programs table (2–10 uppercase letters, e.g., BSCS, BSIT).
 */
function validate_program_code(string $raw): array
{
    $clean = strtoupper(trim($raw));
    if ($clean === '') {
        return ['ok' => false, 'value' => '', 'error' => 'Program code is required (e.g., BSCS, BSIT).'];
    }
    if (!preg_match('/^[A-Z]{2,10}$/', $clean)) {
        return ['ok' => false, 'value' => '', 'error' => 'Program code must be 2–10 letters only (e.g., BSCS, BSIT, BSIS).'];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Verifies on the server that a submitted program exists in the official programs table.
 */
function validate_program(string $rawCode): array
{
    $clean = strtoupper(trim($rawCode));
    if ($clean === '') {
        return ['ok' => false, 'id' => 0, 'code' => '', 'name' => '', 'error' => 'Please select a valid program.'];
    }
    $row = q_one("SELECT id, code, name FROM programs WHERE upper(code) = ?", [$clean]);
    if (!$row) {
        return ['ok' => false, 'id' => 0, 'code' => '', 'name' => '', 'error' => 'Selected program is not in the official Programs list.'];
    }
    return ['ok' => true, 'id' => (int)$row['id'], 'code' => (string)$row['code'], 'name' => (string)$row['name'], 'error' => ''];
}

/**
 * Verifies on the server that a submitted block matches ^[1-4][A-Z]$ AND exists in sections for the chosen program.
 */
function validate_section_for_program(int $programId, string $rawSection): array
{
    $fmt = validate_section($rawSection);
    if (!$fmt['ok']) {
        return ['ok' => false, 'id' => 0, 'code' => '', 'year_level' => 0, 'error' => $fmt['error']];
    }
    $row = q_one(
        "SELECT id, code, year_level FROM sections WHERE program_id = ? AND upper(code) = ?",
        [$programId, $fmt['value']]
    );
    if (!$row) {
        return [
            'ok'         => false,
            'id'         => 0,
            'code'       => '',
            'year_level' => 0,
            'error'      => 'Block "' . $fmt['value'] . '" does not exist for the selected program. Choose an existing block or add it under Programs & Blocks.',
        ];
    }
    return ['ok' => true, 'id' => (int)$row['id'], 'code' => (string)$row['code'], 'year_level' => (int)$row['year_level'], 'error' => ''];
}

/**
 * Validates a YYYY-MM-DD calendar date.
 */
function validate_date_iso(string $raw, string $label): array
{
    $clean = trim($raw);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
        return ['ok' => false, 'value' => '', 'error' => "$label must be a valid date (YYYY-MM-DD)."];
    }
    $dt = DateTime::createFromFormat('Y-m-d', $clean);
    if (!$dt || $dt->format('Y-m-d') !== $clean) {
        return ['ok' => false, 'value' => '', 'error' => "$label is not a valid calendar date."];
    }
    $year = (int)$dt->format('Y');
    if ($year < 2000 || $year > 2100) {
        return ['ok' => false, 'value' => '', 'error' => "$label year must be between 2000 and 2100."];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Validates a password (length 8–128, cannot be blank or spaces-only).
 */
function validate_password(string $raw, string $label = 'Password', int $min = 8, int $max = 128): array
{
    if (trim($raw) === '') {
        return ['ok' => false, 'error' => "$label cannot be blank or spaces only."];
    }
    $len = strlen($raw);
    if ($len < $min) {
        return ['ok' => false, 'error' => "$label must be at least $min characters long."];
    }
    if ($len > $max) {
        return ['ok' => false, 'error' => "$label must be $max characters or fewer."];
    }
    return ['ok' => true, 'error' => ''];
}

/**
 * Validates an external reference URL (http or https only, with a real external domain — rejects localhost/loopback).
 */
function validate_http_url(string $raw): array
{
    $clean = trim($raw);
    if ($clean === '' || strlen($clean) > 500) {
        return ['ok' => false, 'value' => '', 'error' => 'Please enter a valid URL (up to 500 characters).'];
    }
    if (!preg_match('#^https?://#i', $clean) || !filter_var($clean, FILTER_VALIDATE_URL)) {
        return ['ok' => false, 'value' => '', 'error' => 'Only valid http:// or https:// web links are allowed.'];
    }
    $host = strtolower((string)(parse_url($clean, PHP_URL_HOST) ?? ''));
    if ($host === '' || !str_contains($host, '.') || in_array($host, ['localhost', '127.0.0.1', '0.0.0.0'], true)) {
        return ['ok' => false, 'value' => '', 'error' => 'Please enter a valid public web link with a domain name (e.g., https://www.sqlite.org/...).'];
    }
    return ['ok' => true, 'value' => $clean, 'error' => ''];
}

/**
 * Escapes SQL LIKE wildcards (% and _) and backslash for safe ESCAPE '\' queries.
 */
function escape_like(string $raw): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $raw);
}

/**
 * Normalizes a search string for space- and hyphen-insensitive matching (e.g., "BSCS 2A" -> "bscs2a").
 */
function normalize_search_key(string $raw): string
{
    return preg_replace('/[\s\-]+/u', '', mb_strtolower(trim($raw))) ?? '';
}
