# Defense Q&A — 20 Panelist Questions & Simple Answers

Use these short, clear answers if a panelist asks about how the system works, how it is secured, or why you built it this way.

---

## Architecture & Tech Stack

### 1. Why did you use plain PHP and SQLite instead of Laravel/React/MySQL?
Because Module 4 is designed to be lightweight, self-contained, and easy to inspect or deploy on any laptop. With PHP 8 + SQLite and `start.bat`, there is no XAMPP MySQL setup, no `npm install`, and no hidden framework magic—every line of code is readable and easy to explain.

### 2. How does the website run without setting up a database manually?
`shared/bootstrap.php` runs `run_migrations()` from `shared/migrate.php` on startup. If `database/mod4.sqlite` has no tables yet, it executes `database/schema.sql`, sets SQLite's `PRAGMA user_version`, and seeds sample data from `database/seed.php`. On normal page loads, it sees `user_version` is already up to date and skips migrations.

### 3. Why is `shared/bootstrap.php` included at the top of every page?
It acts as one central starting point: it loads config, turns on security headers, starts the session with a 30-minute idle timeout, connects to SQLite with foreign keys enabled, and loads our helper files (`validate.php`, `notifications.php`, `uploads.php`, `auth.php`, `ui.php`, `migrate.php`).

### 4. Which features are Core requirements and which are Extras?
- **Core:** Role login, term/subject/course/enrollment setup, syllabus editor (overview, objectives, 100% grading, weekly units, Draft vs. Published, printable view), and learning material management (upload/edit/archive/delete, categories, search/filter, secure downloads).
- **Extras:** Department Chair approval workflow, in-app notifications, syllabus version history & restore, copy previous semester's syllabus, download/open counts, and update history/audit log.

---

## Security & Validation

### 5. How do you prevent SQL Injection?
Every database query uses PDO **prepared statements** with `?` placeholders (via `q()`, `q_one()`, `q_all()`, `q_val()`). User input is never concatenated directly into SQL. For `LIKE` searches, we also escape `%` and `_` with `escape_like()` and `ESCAPE '\'`.

### 6. How do you prevent XSS (Cross-Site Scripting)?
Two layers:
1. **Input validation:** `validate_text()` rejects `<` and `>` tags on text inputs, and `validate_person_name()` only allows letters, spaces, apostrophes, periods, and hyphens.
2. **Output escaping:** Every dynamic value printed in HTML goes through `e()` (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`), and inline JS JSON uses `JSON_HEX_TAG`. Even searching `<script>alert(1)</script>` prints safely as plain text.

### 7. How do you prevent CSRF (Cross-Site Request Forgery)?
Every `POST` form prints a hidden random token using `csrf_field()`, and the server checks it with `verify_csrf()` using `hash_equals()`. If the token is missing or expired, the server stops the request and shows a styled `419 Session expired` page. No data-changing action runs on a `GET` link.

### 8. How do you stop a student from accessing a draft syllabus or another course's file by changing the URL ID?
Every endpoint (`3-syllabus/view.php`, `3-syllabus/download.php`, `4-resources/download.php`, `4-resources/open.php`) checks **on the server**:
1. The user is logged in.
2. The ID is a valid positive integer (`parse_positive_id()`).
3. `can_view_course()` confirms the student is enrolled in that course.
4. For students, the syllabus must be `published` and the resource must be `active`.
Otherwise, the server returns `403 Access denied` or a friendly *"This material is no longer available"* page.

### 9. How do you prevent a faculty member from editing another faculty's course?
`3-syllabus/editor.php`, `4-resources/upload.php`, `4-resources/edit.php`, and `4-resources/action.php` all call `can_manage_course($user, $courseId)`, which checks `courses.instructor_id === $user['id']` (unless the user is an Admin). Attempts by another faculty return `403` and are recorded in `audit_log`.

### 10. How do you secure file uploads against malicious files?
In `shared/uploads.php` (`handle_secure_upload()`):
- Blocks path traversal (`..`, `/`, `\`) and double/executable extensions like `shell.php.pdf`.
- Enforces non-empty files and a 20 MB maximum size.
- Checks both the file extension **and** the real MIME content using PHP `finfo`.
- Checks file structure: `%PDF-` header for PDFs, `[Content_Types].xml` inside ZIP headers for `.docx`/`.pptx`/`.xlsx` (blocking renamed plain `.zip` files), and rejects binary/null bytes in `.txt`.
- Saves files with a random filename inside `database/uploads/`, which `router.php` and `.htaccess` block from direct URL access—files can only be downloaded through `download.php`.

### 11. How are passwords stored and validated?
Passwords are hashed with PHP's `password_hash(..., PASSWORD_DEFAULT)` (bcrypt) and verified with `password_verify()`. `validate_password()` requires 8–128 characters and rejects blank or spaces-only passwords.

### 12. Why did you add both JavaScript and server-side validation?
JavaScript (such as blocking letters on numeric fields and showing the live 100% grading bar) gives instant feedback to the user, **but** anyone can bypass JavaScript. Every rule—names, integer ranges, 100% grading total, dates, `http`/`https` URLs, and uploads—is enforced again on the server in PHP.

---

## Features & Database Logic

### 13. Why is there a Department Chair role if Admin already exists?
In a real college, the Registrar/Admin manages course setup and user accounts, while the **Department Chair** reviews academic content before students see it. Having a separate Chair role cleanly separates system administration from syllabus quality control.

### 14. Why do materials NOT need Chair approval, while syllabi DO?
A syllabus is the official semester contract (course overview, learning outcomes, grading breakdown), so the Department Chair approves it once before publishing. Individual lecture notes and slides are posted frequently by instructors during the term, so faculty can upload them directly—and the Chair and Admin are automatically notified whenever new materials are posted.

### 15. What happens to student notifications if a teacher archives or deletes a material?
All visibility logic is centralized in `refresh_resource_notifications()` inside `shared/notifications.php`. Archiving sets `is_hidden = 1` so it immediately disappears from the student's notification list and bell count. Restoring sets `is_hidden = 0` so it returns without duplicates. Deleting removes the notification completely. Dropping a student also removes their notifications for that course.

### 16. What is the difference between Archiving and Deleting a learning material?
- **Archive** sets `resources.status = 'archived'`. Students can no longer see or download it, and its notifications hide—but the file and its update history stay safe so faculty can restore it anytime.
- **Delete** permanently removes the database row, its history, its notifications, and the physical file from `database/uploads/`.

### 17. What happens to uploaded files if a faculty deletes a Weekly Unit vs. if an Admin deletes a Course/Subject/Term?
- Deleting a **Weekly Unit** uses `ON DELETE SET NULL` on `resources.unit_id` — the uploaded files are **not deleted**; they simply stay in the course as general materials.
- Deleting a **Course, Subject, or Term** calls `delete_course_files()` first to delete all physical files from `database/uploads/`, then lets SQLite `ON DELETE CASCADE` clean up all related database rows so no orphan records or orphan files remain.

### 18. How does wider search match `"BSCS 2A"`, `"BSCS-2A"`, and `"bscs2a"`?
In `4-resources/index.php`, `normalize_search_key()` strips spaces and hyphens and lowercases the search text (`"BSCS 2A"` → `"bscs2a"`). SQLite then compares it against `replace(replace(lower(c.program || c.section), ' ', ''), '-', '')` alongside title, description, subject code, and subject title—while still enforcing the student's enrollment, active status, and published syllabus rules.

### 19. How does Syllabus Versioning work without duplicating files endlessly?
Every time a syllabus is saved, copied, approved, or restored, `record_syllabus_version()` inserts a snapshot row into `syllabus_versions` containing the overview, objectives (JSON), grading components (JSON), weekly units (JSON), status, and change note, and increments `syllabi.current_version`. Restoring an older version loads that snapshot back into `Draft` mode as a new version so history is never lost.

### 20. How does the Printable Syllabus work without a PDF library?
`shared/css/styles.css` includes a `@media print` stylesheet that hides the sidebar, topbar, buttons, and background waves, turns the syllabus card into a clean black-and-white document with the official SIS crest header, and triggers the browser's native **Print / Save as PDF** dialog via `window.print()`.
