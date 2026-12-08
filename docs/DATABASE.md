# Database Guide (SQLite — `database/mod4.sqlite`)

Module 4 stores all data in a single normalized SQLite database (`database/mod4.sqlite`) defined by `database/schema.sql`. Every connection enforces **`PRAGMA foreign_keys = ON`** and **`PRAGMA journal_mode = WAL`** (set in `shared/bootstrap.php`).

---

## 1. Entity Relationship Overview

```text
users ──(instructor_id)──> courses <──(subject_id)── subjects
  │                           │   <──(term_id)───── terms
  │                           │
  ├──(student_id)──> enrollments <──(course_id)──┘
  │
  ├──(course_id 1:1)──> syllabi ──> grading_components
  │                        │    ──> units
  │                        │    ──> syllabus_versions
  │                        │
  └──(course_id 1:N)──> resources ──> resource_history
                           │      ──> resource_downloads
                           │
                           └──> notifications (linked to user_id, course_id, resource_id)

audit_log (linked to user_id via ON DELETE SET NULL)
```

---

## 2. All 12 Tables Explained Simply

### Core Academic Setup
1. **`users`** — Every account (`id`, `name`, `email` UNIQUE, `password_hash`, `role` in `admin`/`dean`/`chair`/`faculty`/`student`, `department`, `created_at`).
2. **`terms`** — Semesters (`id`, `name` UNIQUE, `start_date`, `end_date`, `is_current` `0`/`1`, `created_at`). Only one term is active (`is_current = 1`) at a time.
3. **`subjects`** — Master subject catalog (`id`, `code` UNIQUE like `IT202`, `title`, `units`, `description`, `created_at`).
4. **`programs` & `sections`** — Official degree programs (`BSCS`, `BSIT`) and valid blocks (`1A`–`4C`, `year_level` 1–4) with `UNIQUE (program_id, code)`.
5. **`courses`** — Course offerings connecting one subject, one term, one faculty instructor, plus official `program_id`/`section_id` and `program`/`section`/`section_code` (`BSCS-2A`). Unique on `(subject_id, term_id, section_code)`.
6. **`enrollments`** — Links a `student_id` to a `course_id` (`enrolled_at`). Unique on `(course_id, student_id)` so a student cannot be enrolled twice in the same offering.

### Course Syllabus Tables
6. **`syllabi`** — One syllabus per course (`course_id` UNIQUE). Holds `overview`, `objectives` (JSON array), `grading_policy`, optional uploaded file (`file_path`, `file_name`, `file_size`, `mime_type`), two-step approval fields (`status` in `draft`/`pending_chair`/`pending_dean`/`published`/`returned`, `submitted_by`, `submitted_at`, `chair_approved_by`, `chair_approved_at`, `reviewed_by`, `reviewed_at`, `review_note`), and `current_version`.
7. **`grading_components`** — Individual grading rows (`syllabus_id`, `name`, `percent` 0–100, `sort_order`). Server & JS enforce that all rows for a syllabus total **100%**.
8. **`units`** — Weekly topic units (`syllabus_id`, `title`, `week_number` 1–20, `sort_order`). Drag-and-drop updates `sort_order`.
9. **`syllabus_versions`** — Snapshot history (`syllabus_id`, `version_number`, `status_snapshot`, `overview`, `objectives`, `grading_policy`, `grading_components`, `units_snapshot`, `file_name`, `change_note`, `created_by`, `created_at`).

### Learning Material & Tracking Tables
10. **`resources`** — Uploaded files or external links (`course_id`, optional `unit_id`, `title`, `description`, `category`, `type` in `file`/`link`, `file_name`, `stored_name`, `file_size`, `mime_type`, `url`, `status` in `active`/`archived`, `download_count`, `uploaded_by`, `uploaded_at`, `updated_at`).
11. **`resource_history`** — Timeline of changes per resource (`resource_id`, `action` like `uploaded`/`edited`/`archived`/`restored`, `details`, `user_id`, `created_at`).
12. **`resource_downloads`** — Log of each file download, inline PDF view, or external link open (`resource_id`, `user_id`, `mode`, `downloaded_at`).

### Alerts & Security Tables
- **`notifications`** — Per-user inbox (`user_id`, optional `course_id`, optional `resource_id`, `type`, `title`, `message`, `link`, `is_read`, `is_hidden`, `created_at`).
- **`audit_log`** — System-wide security & admin log (`user_id`, `user_name`, `action`, `entity`, `entity_id`, `details`, `ip`, `created_at`).

*(Total: 14 tables — 12 core/feature tables plus `notifications` and `audit_log`.)*

---

## 3. Foreign Key & Cleanup Rules (Great Defense Talking Point!)

- **`ON DELETE CASCADE`** (child rows clean up automatically):
  - Deleting a **Term** or **Subject** deletes its **Courses** → which deletes their **Syllabi**, **Units**, **Grading Components**, **Enrollments**, **Resources**, **History**, **Downloads**, and **Notifications**.
  - Before SQLite deletes the rows, our PHP code (`delete_course_files()` in `shared/uploads.php`) deletes the physical uploaded files from `database/uploads/` so zero orphan files are left on disk.
- **`ON DELETE SET NULL`** (protects important data):
  - Deleting a **Weekly Unit** sets `resources.unit_id = NULL` instead of deleting the teacher's uploaded files.
  - Deleting a **User** sets `uploaded_by` / `reviewed_by` / `audit_log.user_id` to `NULL` so history logs stay intact.
- **`ON DELETE RESTRICT`**:
  - `courses.instructor_id` uses `RESTRICT` so an Admin cannot accidentally delete a Faculty user who is still assigned to active classes (the UI warns them to reassign those courses first).

---

## 4. Schema Versioning (`PRAGMA user_version`)

`shared/migrate.php` tracks the database version using SQLite's built-in `PRAGMA user_version` (currently version **`6`**).
- **Fresh install:** Runs `database/schema.sql`, sets `user_version = 6`, and seeds demo data via `database/seed.php`.
- **Upgrading an older database:** Runs non-destructive `ALTER TABLE` / table-rebuild upgrades **once** (adding `programs`, `sections`, `courses.program_id`/`section_id`, `department`, `submitted_by`, `dean` role, and mapping existing courses without deleting unmatched rows), then sets `user_version = 6`.
- **Resetting for a demo:** Delete `database/mod4.sqlite` and reload any page (or run `php database/seed.php`).
