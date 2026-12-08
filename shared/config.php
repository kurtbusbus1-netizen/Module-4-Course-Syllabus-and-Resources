<?php
// What this file does: Stores central app settings (SQLite DB path, 20 MB upload limit, allowed extensions & MIME types, session timeout).
// Who can use it: Internal config loaded once by shared/bootstrap.php.
// What it uses: APP_ROOT constant only.

return [
    // SQLite database file (created and seeded automatically on first run).
    'db' => [
        'path' => getenv('MOD4_DB_PATH') ?: __DIR__ . '/../database/mod4.sqlite',
    ],

    // Branding & regional settings
    'app' => [
        'name'     => 'SIS · Course Syllabus & Resources',
        'short'    => 'SIS Module 4',
        'school'   => 'College of Computer Studies',
        'timezone' => 'Asia/Manila',
    ],

    // Security settings
    'security' => [
        'idle_minutes' => 30, // Auto-logout after 30 idle minutes
    ],

    // Upload rules (20 MB limit, extension + real MIME validation)
    'uploads' => [
        'dir'        => __DIR__ . '/../database/uploads',
        'max_bytes'  => 20 * 1024 * 1024, // 20 MB
        'categories' => ['Lecture Notes', 'Modules', 'Presentations', 'References'],

        // Allowed extensions for learning resources and their accepted real MIME types
        'resource_types' => [
            'pdf'  => ['application/pdf'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/octet-stream',
            ],
            'pptx' => [
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/zip',
                'application/octet-stream',
            ],
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/octet-stream',
            ],
            'txt'  => [
                'text/plain',
                'application/octet-stream',
            ],
        ],

        // Allowed extensions for syllabus file attachments (PDF or DOCX only)
        'syllabus_types' => [
            'pdf'  => ['application/pdf'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/octet-stream',
            ],
        ],
    ],

    // Show error details on screen only when MOD4_DEBUG=1 (details always go to database/logs/)
    'debug' => (bool)getenv('MOD4_DEBUG'),
];
