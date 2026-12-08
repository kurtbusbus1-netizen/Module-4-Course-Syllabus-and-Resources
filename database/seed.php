<?php
// What this file does: Populates a fresh SQLite database with a compact, realistic demo dataset (2 terms, 3 subjects, 3 courses, 8 users, 5 materials).
// Who can use it: Run automatically on first launch by shared/migrate.php, or manually via CLI (`php database/seed.php`).
// What it uses: shared/bootstrap.php and writes 5 real sample PDF/DOCX files into database/uploads/.

declare(strict_types=1);

if (!function_exists('db')) {
    require_once __DIR__ . '/../shared/bootstrap.php';
}

/**
 * Generates a real single-page PDF file with readable Helvetica text.
 */
function build_sample_pdf(string $heading, array $lines): string
{
    $escapePdf = function (string $text): string {
        $text = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? $text;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    };

    $streamLines   = ['BT', '/F1 15 Tf', '54 748 Td', '(' . $escapePdf($heading) . ') Tj', '/F1 11 Tf', '0 -28 Td'];
    foreach ($lines as $line) {
        $streamLines[] = '(' . $escapePdf($line) . ') Tj';
        $streamLines[] = '0 -18 Td';
    }
    $streamLines[] = 'ET';

    $stream  = implode("\n", $streamLines) . "\n";
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        4 => "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];

    $pdf     = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= $num . " 0 obj\n" . $body . "\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($objects as $num => $_) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$num]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF\n";
    return $pdf;
}

/**
 * Generates a real, openable OpenXML Word document (.docx) in pure PHP (no zip extension needed).
 */
function build_sample_docx(string $heading, array $lines): string
{
    $xmlEsc = fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    $paragraphs = '<w:p><w:r><w:rPr><w:b/><w:sz w:val="30"/></w:rPr><w:t>' . $xmlEsc($heading) . '</w:t></w:r></w:p>';
    foreach ($lines as $line) {
        $paragraphs .= '<w:p><w:r><w:t xml:space="preserve">' . $xmlEsc($line) . '</w:t></w:r></w:p>';
    }

    $entries = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>',
        'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $paragraphs . '<w:sectPr/></w:body></w:document>',
    ];

    $localData = '';
    $central   = '';
    $count     = 0;
    foreach ($entries as $name => $data) {
        $offset = strlen($localData);
        $crc    = crc32($data);
        $size   = strlen($data);
        $nLen   = strlen($name);

        $localData .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, $nLen, 0) . $name . $data;
        $central   .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, $nLen, 0, 0, 0, 0, 0, $offset) . $name;
        $count++;
    }

    $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($localData), 0);
    return $localData . $central . $eocd;
}

function ensure_sample_file(string $storedName, string $content, string $mimeType): array
{
    $uploadDir = APP_ROOT . '/database/uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }
    $fullPath = $uploadDir . '/' . $storedName;
    file_put_contents($fullPath, $content);
    return [$storedName, filesize($fullPath) ?: strlen($content), $mimeType];
}

function seed_mod4_data(bool $force = false): bool
{
    $userCount = (int)q_val("SELECT COUNT(*) FROM users");
    if ($userCount > 0 && !$force) {
        return false;
    }

    // 1. Official Programs (BSCS & BSIT) and Compact Blocks (seed first so users can link program_id)
    $seedPrograms = [
        'BSCS' => ['Bachelor of Science in Computer Science',    ['2A', '2B', '3A']],
        'BSIT' => ['Bachelor of Science in Information Technology', ['2A', '2B', '3A', '3B']],
    ];
    $programIds = [];
    $sectionIds = [];
    foreach ($seedPrograms as $pCode => [$pName, $blocks]) {
        q("INSERT OR IGNORE INTO programs (code, name) VALUES (?, ?)", [$pCode, $pName]);
        $pid = (int)q_val("SELECT id FROM programs WHERE code = ?", [$pCode]);
        $programIds[$pCode] = $pid;
        foreach ($blocks as $blk) {
            $yr = (int)$blk[0];
            q("INSERT OR IGNORE INTO sections (program_id, code, year_level) VALUES (?, ?, ?)", [$pid, $blk, $yr]);
            $sectionIds[$pCode . '-' . $blk] = (int)q_val(
                "SELECT id FROM sections WHERE program_id = ? AND code = ?",
                [$pid, $blk]
            );
        }
    }

    // 2. Users (8 core CS/IT demo accounts + 1 college-wide Dean for final two-step approval)
    //    Admin & Dean have program_id = NULL; Chairs, Faculty, and Students are linked to BSCS or BSIT.
    $seedUsers = [
        ['Ana Reyes',            'admin@sis.demo',             'Admin123',   'admin',   null,                 ''],
        ['Dr. Ricardo Mendoza',  'dean@sis.demo',              'Dean123',    'dean',    null,                 ''],
        ['Dr. Ramon Bautista',   'chair.cs@sis.demo',          'Chair123',   'chair',   $programIds['BSCS'],  'CS'],
        ['Dr. Sofia Villanueva', 'chair@sis.demo',             'Chair123',   'chair',   $programIds['BSIT'],  'IT'],
        ['Prof. Elena Lim',      'elena.lim@sis.demo',         'Faculty123', 'faculty', $programIds['BSCS'],  'CS'],
        ['Prof. Marco Cruz',     'marco.cruz@sis.demo',        'Faculty123', 'faculty', $programIds['BSIT'],  'IT'],
        ['Maria Santos',         'maria.santos@student.demo',  'Student123', 'student', $programIds['BSCS'],  'CS'],
        ['John Dela Cruz',       'john.delacruz@student.demo', 'Student123', 'student', $programIds['BSIT'],  'IT'],
        ['Paolo Garcia',         'paolo.garcia@student.demo',  'Student123', 'student', $programIds['BSIT'],  'IT'],
    ];

    $userIds = [];
    foreach ($seedUsers as [$name, $email, $plainPass, $role, $progId, $dept]) {
        $existingId = q_val("SELECT id FROM users WHERE email = ?", [$email]);
        if ($existingId) {
            $userIds[$email] = (int)$existingId;
        } else {
            q(
                "INSERT INTO users (name, email, password_hash, role, program_id, department) VALUES (?, ?, ?, ?, ?, ?)",
                [$name, $email, password_hash($plainPass, PASSWORD_DEFAULT), $role, $progId, $dept]
            );
            $userIds[$email] = (int)db()->lastInsertId();
        }
    }

    $adminId     = $userIds['admin@sis.demo'];
    $deanId      = $userIds['dean@sis.demo'];
    $chairCsId   = $userIds['chair.cs@sis.demo'];
    $chairItId   = $userIds['chair@sis.demo'];
    $profElenaId = $userIds['elena.lim@sis.demo'];
    $profMarcoId = $userIds['marco.cruz@sis.demo'];

    // 3. Academic Terms (1 current + 1 past term for "Copy Previous Semester" demo)
    $seedTerms = [
        ['1st Semester 2026-2027', '2026-08-17', '2026-12-18', 1],
        ['2nd Semester 2025-2026', '2026-01-19', '2026-05-22', 0],
    ];
    $termIds = [];
    foreach ($seedTerms as [$termName, $startDate, $endDate, $isCurrent]) {
        $existingId = q_val("SELECT id FROM terms WHERE name = ?", [$termName]);
        if ($existingId) {
            $termIds[$termName] = (int)$existingId;
        } else {
            q(
                "INSERT INTO terms (name, start_date, end_date, is_current) VALUES (?, ?, ?, ?)",
                [$termName, $startDate, $endDate, $isCurrent]
            );
            $termIds[$termName] = (int)db()->lastInsertId();
        }
    }
    $currentTermId = $termIds['1st Semester 2026-2027'];

    // 4. Subjects (3 total — valid codes matching ^[A-Z]{2,4}[1-4][0-9]{2}$)
    $seedSubjects = [
        ['CS201', 'Data Structures and Algorithms', 'CS', 3.0, 'Linear and non-linear data structures, recursion, sorting, trees, and algorithm complexity.'],
        ['IT301', 'Database Management Systems',    'IT', 3.0, 'Relational database design, normalization, SQL querying, foreign keys, and data security.'],
        ['IT201', 'Web Systems and Technologies',   'IT', 3.0, 'Semantic HTML, responsive CSS, vanilla JavaScript, and server-side PHP web development.'],
    ];
    $subjectIds = [];
    foreach ($seedSubjects as [$code, $title, $dept, $units, $desc]) {
        $existingId = q_val("SELECT id FROM subjects WHERE code = ?", [$code]);
        if ($existingId) {
            $subjectIds[$code] = (int)$existingId;
        } else {
            q(
                "INSERT INTO subjects (code, title, department, units, description) VALUES (?, ?, ?, ?, ?)",
                [$code, $title, $dept, $units, $desc]
            );
            $subjectIds[$code] = (int)db()->lastInsertId();
        }
    }

    // 5. Course Offerings (3 total — 1 per subject, matching subject year level)
    $seedCourses = [
        'CS201' => [$subjectIds['CS201'], $currentTermId, $profElenaId, 'BSCS', '2A'],
        'IT301' => [$subjectIds['IT301'], $currentTermId, $profMarcoId, 'BSIT', '3A'],
        'IT201' => [$subjectIds['IT201'], $currentTermId, $profMarcoId, 'BSIT', '2B'],
    ];
    $courseIds = [];
    foreach ($seedCourses as $key => [$subId, $tId, $instId, $prog, $sec]) {
        $secCode    = $prog . '-' . $sec;
        $existingId = q_val(
            "SELECT id FROM courses WHERE subject_id = ? AND term_id = ? AND section_code = ?",
            [$subId, $tId, $secCode]
        );
        if ($existingId) {
            $courseIds[$key] = (int)$existingId;
        } else {
            q(
                "INSERT INTO courses (subject_id, term_id, instructor_id, program_id, section_id, program, section, section_code)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$subId, $tId, $instId, $programIds[$prog], $sectionIds[$secCode], $prog, $sec, $secCode]
            );
            $courseIds[$key] = (int)db()->lastInsertId();
        }
    }

    // 6. Enrollments (strictly matching each student's program; Paolo Garcia has NO enrollments)
    $students = [
        'maria' => $userIds['maria.santos@student.demo'],
        'john'  => $userIds['john.delacruz@student.demo'],
        'paolo' => $userIds['paolo.garcia@student.demo'],
    ];
    $enrollmentMap = [
        'CS201' => ['maria'],
        'IT301' => ['john'],
        'IT201' => ['john'],
    ];
    foreach ($enrollmentMap as $courseKey => $studentKeys) {
        foreach ($studentKeys as $sk) {
            q("INSERT OR IGNORE INTO enrollments (course_id, student_id) VALUES (?, ?)", [$courseIds[$courseKey], $students[$sk]]);
        }
    }

    // 7. Syllabi (3 total: 1 Published, 1 Pending Chair Review, 1 Draft)
    $now       = date('Y-m-d H:i:s');
    $twoDays   = date('Y-m-d H:i:s', strtotime('-2 days'));
    $nineDays  = date('Y-m-d H:i:s', strtotime('-9 days'));
    $tenDays   = date('Y-m-d H:i:s', strtotime('-10 days'));
    $fifteenDy = date('Y-m-d H:i:s', strtotime('-15 days'));

    $cs201SylPdf = build_sample_pdf(
        'CS201 - Data Structures and Algorithms Syllabus',
        [
            '1st Semester 2026-2027 | Block: BSCS-2A | 3 Units',
            'Instructor: Prof. Elena Lim | Approved by: Dean Dr. Ricardo Mendoza',
            '',
            'Course Overview:',
            'Introduces core data structures and algorithm analysis techniques',
            'used to build fast, reliable software applications.',
            '',
            'Grading Breakdown (100%):',
            '- Programming Labs: 35%',
            '- Quizzes & Exercises: 25%',
            '- Midterm Examination: 20%',
            '- Final Examination: 20%',
        ]
    );
    [$sylStored, $sylSize, $sylMime] = ensure_sample_file('seed_cs201_syllabus.pdf', $cs201SylPdf, 'application/pdf');

    $syllabiData = [
        'CS201' => [
            'status'            => 'published',
            'author_id'         => $profElenaId,
            'chair_approved_by' => $chairCsId,
            'chair_approved_at' => $tenDays,
            'reviewed_by'       => $deanId,
            'reviewed_at'       => $tenDays,
            'submitted_at'      => $fifteenDy,
            'review_note'       => 'Approved by Dean for 1st Semester 2026-2027.',
            'current_version'   => 2,
            'overview'          => 'Introduces essential linear and non-linear data structures alongside Big-O runtime analysis so students can choose the right structure for real software problems.',
            'objectives'        => [
                'Analyze algorithm time and space efficiency using Big-O notation.',
                'Implement stacks, queues, linked lists, and binary trees cleanly from scratch.',
                'Compare searching and sorting algorithms across realistic datasets.',
            ],
            'grading_policy'    => 'Students must achieve at least 60% overall and submit all programming labs. Late labs receive a 10% deduction per day.',
            'file_path'         => $sylStored,
            'file_name'         => 'CS201_Official_Syllabus_2026.pdf',
            'file_size'         => $sylSize,
            'mime_type'         => $sylMime,
            'components'        => [
                ['Programming Labs', 35],
                ['Quizzes & Exercises', 25],
                ['Midterm Examination', 20],
                ['Final Examination', 20],
            ],
            'units' => [
                [1, 'Algorithm Analysis & Big-O Complexity'],
                [2, 'Stacks, Queues & Linked Lists'],
                [3, 'Trees, Binary Search Trees & Traversals'],
                [4, 'Sorting & Searching Algorithms'],
            ],
        ],
        'IT301' => [
            'status'            => 'pending_chair',
            'author_id'         => $profMarcoId,
            'chair_approved_by' => null,
            'chair_approved_at' => null,
            'reviewed_by'       => null,
            'reviewed_at'       => null,
            'submitted_at'      => $twoDays,
            'review_note'       => '',
            'current_version'   => 1,
            'overview'          => 'Covers relational schema modeling, normalization up to Third Normal Form (3NF), SQL querying, foreign key integrity, and database security in web applications.',
            'objectives'        => [
                'Design normalized entity-relationship schemas up to 3NF.',
                'Write reliable SQL queries using joins, aggregates, and foreign key constraints.',
                'Protect database-backed web apps using prepared statements and role access checks.',
            ],
            'grading_policy'    => 'Hands-on SQL labs and the database design project account for 60% of the final grade.',
            'file_path'         => null, 'file_name' => null, 'file_size' => null, 'mime_type' => null,
            'components'        => [
                ['SQL Laboratory Exercises', 30],
                ['Quizzes & Seatwork', 20],
                ['Midterm Examination', 20],
                ['Final Database Project', 30],
            ],
            'units' => [
                [1, 'Relational Model & Entity-Relationship Diagrams'],
                [2, 'Normalization (1NF to 3NF) & Foreign Keys'],
                [3, 'SQL Joins, Grouping & Transactions'],
                [4, 'Database Security & Prepared Statements'],
            ],
        ],
        'IT201' => [
            'status'            => 'draft',
            'author_id'         => $profMarcoId,
            'chair_approved_by' => null,
            'chair_approved_at' => null,
            'reviewed_by'       => null,
            'reviewed_at'       => null,
            'submitted_at'      => null,
            'review_note'       => '',
            'current_version'   => 1,
            'overview'          => 'Introduces full-stack web fundamentals including semantic HTML5, responsive CSS layouts, progressive JavaScript, and server-side PHP with SQLite.',
            'objectives'        => [
                'Build accessible, responsive web layouts using clean HTML5 and CSS.',
                'Add client-side form validation and DOM interactivity with vanilla JavaScript.',
                'Connect server-side PHP pages safely to a relational SQLite database.',
            ],
            'grading_policy'    => 'Draft grading policy — to be finalized before submitting for Department Chair review.',
            'file_path'         => null, 'file_name' => null, 'file_size' => null, 'mime_type' => null,
            'components'        => [
                ['Weekly Coding Labs', 40],
                ['Midterm Practical Exam', 25],
                ['Final Web Application', 35],
            ],
            'units' => [
                [1, 'Web Architecture & Semantic HTML5'],
                [2, 'Responsive CSS Grid, Flexbox & Contrast'],
                [3, 'PHP Forms, Sessions & SQLite Integration'],
            ],
        ],
    ];

    $unitMap = [];
    foreach ($syllabiData as $courseKey => $data) {
        $courseId = $courseIds[$courseKey];
        if (q_val("SELECT id FROM syllabi WHERE course_id = ?", [$courseId])) {
            continue;
        }
        q(
            "INSERT INTO syllabi (course_id, overview, objectives, grading_policy, file_path, file_name, file_size, mime_type, status, submitted_by, submitted_at, chair_approved_by, chair_approved_at, reviewed_by, reviewed_at, review_note, current_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $courseId,
                $data['overview'],
                json_encode($data['objectives'], JSON_UNESCAPED_UNICODE),
                $data['grading_policy'],
                $data['file_path'],
                $data['file_name'],
                $data['file_size'],
                $data['mime_type'],
                $data['status'],
                $data['status'] === 'draft' ? null : $data['author_id'],
                $data['submitted_at'],
                $data['chair_approved_by'],
                $data['chair_approved_at'],
                $data['reviewed_by'],
                $data['reviewed_at'],
                $data['review_note'],
                $data['current_version'],
            ]
        );
        $sylId = (int)db()->lastInsertId();

        $compSnap = [];
        foreach ($data['components'] as $idx => [$compName, $pct]) {
            q("INSERT INTO grading_components (syllabus_id, name, percent, sort_order) VALUES (?, ?, ?, ?)", [$sylId, $compName, $pct, $idx + 1]);
            $compSnap[] = ['name' => $compName, 'percent' => $pct];
        }

        $unitSnap = [];
        foreach ($data['units'] as $idx => [$weekNum, $unitTitle]) {
            q("INSERT INTO units (syllabus_id, title, week_number, sort_order) VALUES (?, ?, ?, ?)", [$sylId, $unitTitle, $weekNum, $idx + 1]);
            $unitMap[$courseKey][$weekNum] = (int)db()->lastInsertId();
            $unitSnap[] = ['week_number' => $weekNum, 'title' => $unitTitle];
        }

        // Seed v1 + v2 on CS201 so Version History is ready to inspect, and v1 on the other two
        if ($courseKey === 'CS201') {
            q(
                "INSERT INTO syllabus_versions (syllabus_id, version_number, status_snapshot, overview, objectives, grading_policy, grading_components, units_snapshot, file_name, change_note, created_by, created_at)
                 VALUES (?, 1, 'draft', ?, ?, ?, ?, ?, NULL, ?, ?, ?)",
                [
                    $sylId,
                    'Initial draft overview covering linear structures and runtime complexity.',
                    json_encode(array_slice($data['objectives'], 0, 2), JSON_UNESCAPED_UNICODE),
                    'Initial draft grading breakdown prior to review.',
                    json_encode([['name' => 'Labs', 'percent' => 40], ['name' => 'Quizzes', 'percent' => 20], ['name' => 'Exams', 'percent' => 40]], JSON_UNESCAPED_UNICODE),
                    json_encode(array_slice($unitSnap, 0, 3), JSON_UNESCAPED_UNICODE),
                    'Initial draft saved before adding Week 4 sorting unit',
                    $data['author_id'],
                    $fifteenDy,
                ]
            );
            q(
                "INSERT INTO syllabus_versions (syllabus_id, version_number, status_snapshot, overview, objectives, grading_policy, grading_components, units_snapshot, file_name, change_note, created_by, created_at)
                 VALUES (?, 2, 'published', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $sylId,
                    $data['overview'],
                    json_encode($data['objectives'], JSON_UNESCAPED_UNICODE),
                    $data['grading_policy'],
                    json_encode($compSnap, JSON_UNESCAPED_UNICODE),
                    json_encode($unitSnap, JSON_UNESCAPED_UNICODE),
                    $data['file_name'],
                    'Final approval & published by Dean Dr. Ricardo Mendoza',
                    $deanId,
                    $tenDays,
                ]
            );
        } else {
            $vNote = $data['status'] === 'pending_chair' ? 'Submitted for Department Chair review' : 'Initial draft created';
            q(
                "INSERT INTO syllabus_versions (syllabus_id, version_number, status_snapshot, overview, objectives, grading_policy, grading_components, units_snapshot, file_name, change_note, created_by, created_at)
                 VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $sylId,
                    $data['status'],
                    $data['overview'],
                    json_encode($data['objectives'], JSON_UNESCAPED_UNICODE),
                    $data['grading_policy'],
                    json_encode($compSnap, JSON_UNESCAPED_UNICODE),
                    json_encode($unitSnap, JSON_UNESCAPED_UNICODE),
                    $data['file_name'],
                    $vNote,
                    $data['author_id'],
                    $data['submitted_at'] ?: $now,
                ]
            );
        }
    }

    // 8. Learning Resources (5 total: 3 active across PDF/DOCX/Link + 1 "New" PDF + 1 archived PDF)
    if ((int)q_val("SELECT COUNT(*) FROM resources") === 0) {
        $bigoPdf = build_sample_pdf('Week 1 Lecture Notes: Big-O & Algorithm Analysis', [
            'Course: CS201 - Data Structures and Algorithms (BSCS-2A)',
            'Instructor: Prof. Elena Lim',
            '',
            'Common Time Complexity Classes:',
            '- O(1)       : Constant time (array index lookup)',
            '- O(log n)   : Logarithmic time (binary search)',
            '- O(n)       : Linear time (single loop scan)',
            '- O(n log n) : Merge sort & balanced tree operations',
            '- O(n^2)     : Nested loops (bubble / insertion sort)',
        ]);
        [$f1, $s1, $m1] = ensure_sample_file('seed_cs201_week1_bigo.pdf', $bigoPdf, 'application/pdf');

        $labDocx = build_sample_docx('Week 2 Lab Module: Stacks and Linked Lists', [
            'Course: CS201 - Data Structures and Algorithms (BSCS-2A)',
            'Instructor: Prof. Elena Lim',
            '',
            'Lab Objectives:',
            '1. Implement a singly linked list with insertHead, deleteValue, and traverse methods.',
            '2. Build a stack using linked nodes and test balanced-parentheses checking.',
            '3. Document the Big-O runtime of every operation in your lab report.',
        ]);
        [$f2, $s2, $m2] = ensure_sample_file(
            'seed_cs201_week2_lab.docx',
            $labDocx,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );

        $treesPdf = build_sample_pdf('Week 3 Presentation: Binary Trees and Traversals', [
            'Course: CS201 - Data Structures and Algorithms (BSCS-2A)',
            'Instructor: Prof. Elena Lim',
            '',
            'Tree Traversal Orders:',
            '- Pre-order  : Root -> Left -> Right',
            '- In-order   : Left -> Root -> Right (sorted order for BST)',
            '- Post-order : Left -> Right -> Root',
            '- Level-order: Breadth-first traversal using a queue',
        ]);
        [$f3, $s3, $m3] = ensure_sample_file('seed_cs201_week3_trees.pdf', $treesPdf, 'application/pdf');

        $archPdf = build_sample_pdf('2025 Sorting Algorithms Slide Deck (Archived)', [
            'Course: CS201 - Data Structures and Algorithms (BSCS-2A)',
            'Archived previous-edition slide deck kept for instructor reference.',
            '',
            'Topics covered: Bubble Sort, Selection Sort, Merge Sort, Quick Sort.',
        ]);
        [$f4, $s4, $m4] = ensure_sample_file('seed_cs201_archived_sorting.pdf', $archPdf, 'application/pdf');

        $seedResources = [
            [
                'course_id' => $courseIds['CS201'], 'unit_id' => $unitMap['CS201'][1] ?? null,
                'title' => 'Week 1 Lecture Notes: Big-O & Algorithm Analysis',
                'description' => 'Core runtime complexity classes with side-by-side code examples.',
                'category' => 'Lecture Notes', 'type' => 'file',
                'file_name' => 'CS201_Week1_BigO_Notes.pdf', 'stored_name' => $f1, 'file_size' => $s1, 'mime_type' => $m1, 'url' => null,
                'status' => 'active', 'downloads' => 14, 'uploaded_by' => $profElenaId, 'uploaded_at' => $tenDays,
            ],
            [
                'course_id' => $courseIds['CS201'], 'unit_id' => $unitMap['CS201'][2] ?? null,
                'title' => 'Week 2 Lab Module: Stacks and Linked Lists',
                'description' => 'Hands-on laboratory instructions and rubric for singly linked lists and stack checks.',
                'category' => 'Modules', 'type' => 'file',
                'file_name' => 'CS201_Week2_Stacks_Lab.docx', 'stored_name' => $f2, 'file_size' => $s2, 'mime_type' => $m2, 'url' => null,
                'status' => 'active', 'downloads' => 9, 'uploaded_by' => $profElenaId, 'uploaded_at' => $nineDays,
            ],
            [
                'course_id' => $courseIds['CS201'], 'unit_id' => $unitMap['CS201'][3] ?? null,
                'title' => 'Week 3 Presentation: Binary Trees and Traversals',
                'description' => 'Illustrated slide summary of pre-order, in-order, post-order, and level-order traversals.',
                'category' => 'Presentations', 'type' => 'file',
                'file_name' => 'CS201_Week3_Binary_Trees.pdf', 'stored_name' => $f3, 'file_size' => $s3, 'mime_type' => $m3, 'url' => null,
                'status' => 'active', 'downloads' => 4, 'uploaded_by' => $profElenaId, 'uploaded_at' => $now,
            ],
            [
                'course_id' => $courseIds['IT301'], 'unit_id' => $unitMap['IT301'][2] ?? null,
                'title' => 'Official SQLite Foreign Keys & Integrity Reference',
                'description' => 'External technical guide for foreign key constraints and cascade rules in SQLite.',
                'category' => 'References', 'type' => 'link',
                'file_name' => null, 'stored_name' => null, 'file_size' => null, 'mime_type' => null, 'url' => 'https://www.sqlite.org/foreignkeys.html',
                'status' => 'active', 'downloads' => 5, 'uploaded_by' => $profMarcoId, 'uploaded_at' => $nineDays,
            ],
            [
                'course_id' => $courseIds['CS201'], 'unit_id' => $unitMap['CS201'][4] ?? null,
                'title' => '2025 Sorting Algorithms Slide Deck (Archived)',
                'description' => 'Previous-year presentation archived to keep the student course page focused.',
                'category' => 'Presentations', 'type' => 'file',
                'file_name' => 'CS201_2025_Sorting_Slides.pdf', 'stored_name' => $f4, 'file_size' => $s4, 'mime_type' => $m4, 'url' => null,
                'status' => 'archived', 'downloads' => 6, 'uploaded_by' => $profElenaId, 'uploaded_at' => $fifteenDy,
            ],
        ];

        foreach ($seedResources as $res) {
            q(
                "INSERT INTO resources (course_id, unit_id, title, description, category, type, file_name, stored_name, file_size, mime_type, url, status, download_count, uploaded_by, uploaded_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $res['course_id'], $res['unit_id'], $res['title'], $res['description'], $res['category'],
                    $res['type'], $res['file_name'], $res['stored_name'], $res['file_size'], $res['mime_type'],
                    $res['url'], $res['status'], $res['downloads'], $res['uploaded_by'], $res['uploaded_at'], $res['uploaded_at'],
                ]
            );
            $resId = (int)db()->lastInsertId();
            q(
                "INSERT INTO resource_history (resource_id, action, details, user_id, created_at) VALUES (?, ?, ?, ?, ?)",
                [$resId, 'uploaded', 'Initial upload: ' . $res['title'], $res['uploaded_by'], $res['uploaded_at']]
            );
            if ($res['status'] === 'archived') {
                q(
                    "INSERT INTO resource_history (resource_id, action, details, user_id, created_at) VALUES (?, ?, ?, ?, ?)",
                    [$resId, 'archived', 'Archived older edition to keep student view clean.', $res['uploaded_by'], $nineDays]
                );
            }
        }
    }

    // 9. Minimal, rule-compliant Notifications:
    //    - Maria Santos (BSCS, enrolled in CS201) gets the new CS201 resource notification.
    //    - Dr. Sofia Villanueva (BSIT Chair) gets the pending IT301 syllabus review notification.
    //    - John Dela Cruz (BSIT) gets NO CS201 notification; Paolo Garcia (not enrolled) gets NONE; Admin gets NONE.
    if ((int)q_val("SELECT COUNT(*) FROM notifications") === 0) {
        $treesResId = (int)q_val("SELECT id FROM resources WHERE title LIKE 'Week 3 Presentation%' LIMIT 1");
        q(
            "INSERT INTO notifications (user_id, course_id, resource_id, type, title, message, link, is_read, is_hidden, created_at)
             VALUES (?, ?, ?, 'resource', ?, ?, ?, 0, 0, ?)",
            [
                $students['maria'],
                $courseIds['CS201'],
                $treesResId ?: null,
                'New material in CS201 (BSCS-2A)',
                'Prof. Elena Lim uploaded "Week 3 Presentation: Binary Trees and Traversals" (Presentations).',
                '3-syllabus/view.php?course_id=' . $courseIds['CS201'] . '&tab=resources' . ($treesResId ? '&resource_id=' . $treesResId : ''),
                $now,
            ]
        );
        q(
            "INSERT INTO notifications (user_id, course_id, resource_id, type, title, message, link, is_read, is_hidden, created_at)
             VALUES (?, ?, NULL, 'approval', ?, ?, ?, 0, 0, ?)",
            [
                $chairItId,
                $courseIds['IT301'],
                'Syllabus awaiting Chair review: IT301',
                'Prof. Marco Cruz submitted IT301 (BSIT-3A · 1st Semester 2026-2027) for review.',
                '3-syllabus/approvals.php',
                $twoDays,
            ]
        );
    }

    // 10. Short Audit Log
    if ((int)q_val("SELECT COUNT(*) FROM audit_log") === 0) {
        q(
            "INSERT INTO audit_log (user_id, user_name, action, entity, entity_id, details, ip) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$adminId, 'Ana Reyes', 'seed_database', 'system', null, json_encode(['note' => 'Initial compact Module 4 demo data loaded']), '127.0.0.1']
        );
    }

    return true;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $seeded = seed_mod4_data(true);
    echo $seeded ? "Database seeded successfully.\n" : "Database already has data.\n";
}
