-- SIS Module 4: Course Syllabus and Resource Management
-- SQLite Schema (PRAGMA foreign_keys = ON enforced by bootstrap.php)

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS programs (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    code       TEXT NOT NULL UNIQUE,
    name       TEXT NOT NULL,
    sis_id     INTEGER DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS sections (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    program_id INTEGER NOT NULL,
    code       TEXT NOT NULL,
    year_level INTEGER NOT NULL CHECK (year_level BETWEEN 1 AND 4),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
    UNIQUE (program_id, code)
);

CREATE TABLE IF NOT EXISTS users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    name          TEXT NOT NULL,
    email         TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role          TEXT NOT NULL CHECK (role IN ('admin', 'dean', 'chair', 'faculty', 'student')),
    program_id    INTEGER DEFAULT NULL,
    department    TEXT NOT NULL DEFAULT '',
    sis_id        INTEGER DEFAULT NULL,
    created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS terms (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    name       TEXT NOT NULL UNIQUE,
    start_date TEXT NOT NULL,
    end_date   TEXT NOT NULL,
    is_current INTEGER NOT NULL DEFAULT 0 CHECK (is_current IN (0, 1)),
    sis_id     INTEGER DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS subjects (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    code        TEXT NOT NULL UNIQUE,
    title       TEXT NOT NULL,
    department  TEXT NOT NULL DEFAULT 'IT',
    units       REAL NOT NULL DEFAULT 3.0 CHECK (units >= 1 AND units <= 6),
    description TEXT NOT NULL DEFAULT '',
    sis_id      INTEGER DEFAULT NULL,
    created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS courses (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    subject_id    INTEGER NOT NULL,
    term_id       INTEGER NOT NULL,
    instructor_id INTEGER NOT NULL,
    program_id    INTEGER DEFAULT NULL,
    section_id    INTEGER DEFAULT NULL,
    program       TEXT NOT NULL DEFAULT '',
    section       TEXT NOT NULL DEFAULT '',
    section_code  TEXT NOT NULL DEFAULT 'A',
    room          TEXT NOT NULL DEFAULT '' CHECK (length(room) <= 25),
    capacity      INTEGER NOT NULL DEFAULT 40 CHECK (capacity BETWEEN 5 AND 100),
    sis_id        INTEGER DEFAULT NULL,
    created_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
    FOREIGN KEY (term_id) REFERENCES terms(id) ON DELETE CASCADE,
    FOREIGN KEY (instructor_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE SET NULL,
    FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE SET NULL,
    UNIQUE (subject_id, term_id, section_code)
);

CREATE TABLE IF NOT EXISTS enrollments (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id   INTEGER NOT NULL,
    student_id  INTEGER NOT NULL,
    enrolled_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE (course_id, student_id)
);

CREATE TABLE IF NOT EXISTS syllabi (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id       INTEGER NOT NULL UNIQUE,
    overview        TEXT NOT NULL DEFAULT '',
    objectives      TEXT NOT NULL DEFAULT '[]',
    grading_policy  TEXT NOT NULL DEFAULT '',
    file_path       TEXT DEFAULT NULL,
    file_name       TEXT DEFAULT NULL,
    file_size       INTEGER DEFAULT NULL,
    mime_type       TEXT DEFAULT NULL,
    status            TEXT NOT NULL DEFAULT 'draft'
                      CHECK (status IN ('draft', 'pending_chair', 'pending_dean', 'published', 'returned')),
    submitted_by      INTEGER DEFAULT NULL,
    submitted_at      TEXT DEFAULT NULL,
    chair_approved_by INTEGER DEFAULT NULL,
    chair_approved_at TEXT DEFAULT NULL,
    reviewed_by       INTEGER DEFAULT NULL,
    reviewed_at       TEXT DEFAULT NULL,
    review_note       TEXT NOT NULL DEFAULT '',
    current_version   INTEGER NOT NULL DEFAULT 1,
    updated_at        TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (chair_approved_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS syllabus_versions (
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    syllabus_id        INTEGER NOT NULL,
    version_number     INTEGER NOT NULL,
    status_snapshot    TEXT NOT NULL DEFAULT 'draft',
    overview           TEXT NOT NULL DEFAULT '',
    objectives         TEXT NOT NULL DEFAULT '[]',
    grading_policy     TEXT NOT NULL DEFAULT '',
    grading_components TEXT NOT NULL DEFAULT '[]',
    units_snapshot     TEXT NOT NULL DEFAULT '[]',
    file_name          TEXT DEFAULT NULL,
    change_note        TEXT NOT NULL DEFAULT '',
    created_by         INTEGER DEFAULT NULL,
    created_at         TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (syllabus_id) REFERENCES syllabi(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS grading_components (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    syllabus_id INTEGER NOT NULL,
    name        TEXT NOT NULL,
    percent     REAL NOT NULL CHECK (percent >= 1 AND percent <= 100),
    sort_order  INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (syllabus_id) REFERENCES syllabi(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS units (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    syllabus_id INTEGER NOT NULL,
    title       TEXT NOT NULL,
    week_number INTEGER NOT NULL DEFAULT 1 CHECK (week_number BETWEEN 1 AND 20),
    sort_order  INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (syllabus_id) REFERENCES syllabi(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS resources (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id      INTEGER NOT NULL,
    unit_id        INTEGER DEFAULT NULL,
    title          TEXT NOT NULL,
    description    TEXT NOT NULL DEFAULT '',
    category       TEXT NOT NULL DEFAULT 'Lecture Notes'
                   CHECK (category IN ('Lecture Notes', 'Modules', 'Presentations', 'References')),
    type           TEXT NOT NULL DEFAULT 'file' CHECK (type IN ('file', 'link')),
    file_name      TEXT DEFAULT NULL,
    stored_name    TEXT DEFAULT NULL,
    file_size      INTEGER DEFAULT NULL,
    mime_type      TEXT DEFAULT NULL,
    url            TEXT DEFAULT NULL,
    status         TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    download_count INTEGER NOT NULL DEFAULT 0,
    uploaded_by    INTEGER DEFAULT NULL,
    uploaded_at    TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at     TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (unit_id) REFERENCES units(id) ON DELETE SET NULL,
    FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS resource_downloads (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    resource_id   INTEGER NOT NULL,
    user_id       INTEGER DEFAULT NULL,
    mode          TEXT NOT NULL DEFAULT 'download' CHECK (mode IN ('download', 'inline', 'link')),
    downloaded_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (resource_id) REFERENCES resources(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS resource_history (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    resource_id INTEGER NOT NULL,
    action      TEXT NOT NULL,
    details     TEXT NOT NULL DEFAULT '',
    user_id     INTEGER DEFAULT NULL,
    created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (resource_id) REFERENCES resources(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS notifications (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER NOT NULL,
    course_id   INTEGER DEFAULT NULL,
    resource_id INTEGER DEFAULT NULL,
    type        TEXT NOT NULL DEFAULT 'info',
    title       TEXT NOT NULL,
    message     TEXT NOT NULL DEFAULT '',
    link        TEXT NOT NULL DEFAULT '',
    is_read     INTEGER NOT NULL DEFAULT 0 CHECK (is_read IN (0, 1)),
    is_hidden   INTEGER NOT NULL DEFAULT 0 CHECK (is_hidden IN (0, 1)),
    created_at  TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    FOREIGN KEY (resource_id) REFERENCES resources(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS audit_log (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER DEFAULT NULL,
    user_name  TEXT NOT NULL DEFAULT 'System',
    action     TEXT NOT NULL,
    entity     TEXT DEFAULT NULL,
    entity_id  INTEGER DEFAULT NULL,
    details    TEXT DEFAULT NULL,
    ip         TEXT DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS subject_prerequisites (
    subject_id        INTEGER NOT NULL,
    prereq_subject_id INTEGER NOT NULL,
    PRIMARY KEY (subject_id, prereq_subject_id),
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
    FOREIGN KEY (prereq_subject_id) REFERENCES subjects(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS curricula (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    program_id     INTEGER NOT NULL,
    name           TEXT NOT NULL,
    effective_year INTEGER NOT NULL,
    sis_id         INTEGER DEFAULT NULL,
    created_at     TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
    UNIQUE (program_id, name)
);

CREATE TABLE IF NOT EXISTS curriculum_subjects (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    curriculum_id INTEGER NOT NULL,
    subject_id    INTEGER NOT NULL,
    year_level    INTEGER NOT NULL CHECK (year_level BETWEEN 1 AND 4),
    semester      TEXT NOT NULL,
    FOREIGN KEY (curriculum_id) REFERENCES curricula(id) ON DELETE CASCADE,
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
    UNIQUE (curriculum_id, subject_id)
);

CREATE TABLE IF NOT EXISTS course_meetings (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id      INTEGER NOT NULL,
    day            INTEGER NOT NULL CHECK (day BETWEEN 1 AND 7),
    start_time     TEXT NOT NULL,
    end_time       TEXT NOT NULL,
    room           TEXT NOT NULL DEFAULT '',
    sis_section_id INTEGER DEFAULT NULL,
    FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    UNIQUE (course_id, day, start_time, end_time)
);

CREATE INDEX IF NOT EXISTS idx_users_program ON users(program_id, role);
CREATE INDEX IF NOT EXISTS idx_sections_program ON sections(program_id, year_level, code);
CREATE INDEX IF NOT EXISTS idx_subject_prereqs_sub ON subject_prerequisites(subject_id);
CREATE INDEX IF NOT EXISTS idx_curricula_program ON curricula(program_id);
CREATE INDEX IF NOT EXISTS idx_cur_subjects_sub ON curriculum_subjects(subject_id);
CREATE INDEX IF NOT EXISTS idx_course_meetings_course ON course_meetings(course_id, day, start_time);
CREATE INDEX IF NOT EXISTS idx_courses_term ON courses(term_id);
CREATE INDEX IF NOT EXISTS idx_courses_instructor ON courses(instructor_id);
CREATE INDEX IF NOT EXISTS idx_enrollments_student ON enrollments(student_id);
CREATE INDEX IF NOT EXISTS idx_units_syllabus ON units(syllabus_id, sort_order);
CREATE INDEX IF NOT EXISTS idx_syllabus_versions_syl ON syllabus_versions(syllabus_id, version_number);
CREATE INDEX IF NOT EXISTS idx_resources_course ON resources(course_id, status);
CREATE INDEX IF NOT EXISTS idx_resources_unit ON resources(unit_id);
CREATE INDEX IF NOT EXISTS idx_resource_downloads_res ON resource_downloads(resource_id);
CREATE INDEX IF NOT EXISTS idx_resource_history_res ON resource_history(resource_id);
CREATE INDEX IF NOT EXISTS idx_notifications_user ON notifications(user_id, is_hidden, is_read, id);
CREATE INDEX IF NOT EXISTS idx_notifications_resource ON notifications(resource_id);
CREATE INDEX IF NOT EXISTS idx_notifications_course ON notifications(course_id);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at);
