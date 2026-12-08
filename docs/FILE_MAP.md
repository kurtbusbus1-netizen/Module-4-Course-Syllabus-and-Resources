# File Map — Every Folder & File Explained

Every PHP file in this project begins with a 3-line header stating **What it does**, **Who can use it**, and **What it uses**. Use this map to jump straight to any file during your defense.

---

## Root Folder

| File | Purpose | Access |
| --- | --- | --- |
| `index.php` | Public landing page with live stats and role cards | Public |
| `router.php` | Built-in PHP server security router (blocks `database/`, `docs/`, `filesTeam/`, `shared/*.php`, root `.pdf`, `.md`, `.sql`, `.sqlite`) | Internal (PHP server) |
| `start.bat` | One-click Windows launcher (`http://localhost:8080`) | Local launcher |
| `README.md` | Quick-start setup, demo accounts, and feature summary | Documentation |

---

## `shared/` — Reusable Backend & UI Modules

| File | Purpose |
| --- | --- |
| `shared/config.php` | Central settings: SQLite path, 20 MB upload limit, allowed extensions & MIME map, session timeout (30 min). |
| `shared/bootstrap.php` | Loaded at the top of every page: error logger, security headers, session, SQLite PDO (`q`, `q_one`, `q_all`, `q_val`), CSRF (`csrf_field`, `verify_csrf`), URL/format helpers, and syllabus versioning helper. |
| `shared/validate.php` | All server-side validation rules (`validate_person_name`, `validate_int_range`, `parse_positive_id`, `validate_text`, `validate_code`, `validate_date_iso`, `validate_password`, `validate_http_url`, `escape_like`, `normalize_search_key`). |
| `shared/notifications.php` | All notification helpers (`notify_user`, `notify_enrolled_students`, `notify_role`, `notify_material_posted`, `get_visible_notifications`, `unread_notification_count`, `refresh_resource_notifications`, `refresh_course_notifications`, `cleanup_dropped_student_notifications`). |
| `shared/uploads.php` | Secure upload validation (`handle_secure_upload` with MIME + PDF/OpenXML checks) and disk cleanup (`delete_stored_file`, `duplicate_stored_file`, `delete_course_files`). |
| `shared/auth.php` | Login/logout, role guards (`require_login`, `require_role`), and course permission checks (`can_view_course`, `can_manage_course`, `can_approve_syllabus`, `accessible_courses_for`). |
| `shared/ui.php` | Official SIS logo (`sis_logo`), SVG icons, Aurora wave background, sidebar navigation, glass topbar, hero banner, footer, confirmation modal, pagination, and friendly error / unavailable-material pages. |
| `shared/migrate.php` | Creates SQLite tables on first launch, runs one-time upgrades via `PRAGMA user_version`, and triggers demo seeding. |
| `shared/css/styles.css` | Aurora Crimson Glassmorphism stylesheet (Light & Dark mode tokens, responsive breakpoints, and `@media print` syllabus sheet). |
| `shared/js/app.js` | Vanilla JS enhancements: Light/Dark toggle, mobile drawer, confirmation modal, password eye toggle, digits-only helper, live 100% grading bar, drag-and-drop weekly units, and unit dropdown filtering. |
| `shared/favicon.svg` & `shared/fonts/` | Official SIS crest icon and local Manrope, Plus Jakarta Sans, and JetBrains Mono `.woff2` fonts (works 100% offline). |

---

## `1-accounts/` — Login, Users, Notifications & Audit

| File | Purpose | Who Can Use It |
| --- | --- | --- |
| `1-accounts/login.php` | Sign-in form with official SIS logo and demo quick-fill pills | Public |
| `1-accounts/logout.php` | CSRF-protected POST logout | All signed-in roles |
| `1-accounts/account.php` | Update own display name and change password | All signed-in roles |
| `1-accounts/notifications.php` | Notification inbox (POST-only open/mark-read/clear + server validation) | All signed-in roles |
| `1-accounts/users.php` | Create, search, edit, reset passwords, and delete accounts (all 4 roles) | Admin |
| `1-accounts/audit.php` | Paginated, filterable security and activity log | Admin |

---

## `2-terms-subjects/` — Academic Setup (Admin)

| File | Purpose | Who Can Use It |
| --- | --- | --- |
| `2-terms-subjects/terms.php` | Add/edit/delete academic terms and choose active current semester | Admin |
| `2-terms-subjects/subjects.php` | Master subject catalog (code, title, department, 1–6 units, prerequisites, curriculum placement) | Admin |
| `2-terms-subjects/courses.php` | Class offerings, weekly schedules, rooms, seat limits, official programs/blocks, and faculty assignment | Admin |

---

## `3-syllabus/` — Syllabi, Approvals & Versions

| File | Purpose | Who Can Use It |
| --- | --- | --- |
| `3-syllabus/editor.php` | Edit overview, objectives, 100% grading, PDF/DOCX file, drag-and-drop weekly units, copy previous term, submit for Chair → Dean review | Assigned Faculty only |
| `3-syllabus/approvals.php` | Two-step approval queue (Chair endorses `pending_chair → pending_dean`; Dean publishes `pending_dean → published`; blocks self-approval) | Department Chair (own dept) & Dean |
| `3-syllabus/versions.php` | Inspect older syllabus snapshots (`v1`, `v2`, ...) and restore to Draft | Assigned Faculty (restore), Chair of dept (read-only), Dean (read-only), Admin (read-only) |
| `3-syllabus/view.php` | Unified Course Page with **Syllabus** (printable) and **Learning Resources** tabs | Enrolled Student, Assigned Faculty, Dept. Chair (own dept), Dean, Admin (read-only) |
| `3-syllabus/download.php` | Secure syllabus PDF/DOCX download & inline PDF view | Authorized course viewers |

---

## `4-resources/` — Learning Materials

| File | Purpose | Who Can Use It |
| --- | --- | --- |
| `4-resources/index.php` | Searchable, filterable, sortable, paginated Learning Materials list (Active/Archived tabs for Admin, Chair, Faculty) | All signed-in roles (scoped) |
| `4-resources/upload.php` | Upload PDF/DOCX/PPTX/XLSX/TXT (max 20 MB) or add external `http`/`https` link | Assigned Faculty, Admin |
| `4-resources/edit.php` | Edit material metadata, replace file/URL, archive/restore/delete, view update history | Assigned Faculty, Admin |
| `4-resources/action.php` | CSRF-protected POST handler for Archive, Restore, and Permanent Delete | Assigned Faculty, Admin |
| `4-resources/download.php` | Secure file download / inline PDF viewer with download counter | Authorized viewers |
| `4-resources/open.php` | Secure external link redirector with open counter | Authorized viewers |

---

## `5-dashboard/` — Role Home Pages

| File | Purpose | Who Can Use It |
| --- | --- | --- |
| `5-dashboard/admin.php` | System-wide stats, course syllabus overview (read-only), and recent audit activity | Admin |
| `5-dashboard/dean.php` | Final syllabus approval queue (`pending_dean`), college-wide stats, and most used materials | Dean |
| `5-dashboard/chair.php` | Department-scoped syllabus review queue (`pending_chair`), forwarded count, and top materials | Department Chair |
| `5-dashboard/faculty.php` | "My Courses & Syllabi" cards with status/version/downloads + top materials | Faculty |
| `5-dashboard/student.php` | Unread update alerts, current-term "My Courses" cards, and recently added materials | Student |

---

## `database/` & `docs/`

| Path | Purpose |
| --- | --- |
| `database/schema.sql` | Normalized SQLite schema with foreign keys & indexes |
| `database/seed.php` | Demo seed script (2 terms, 6 subjects, 7 offerings, 9 accounts, sample PDFs/TXTs) |
| `database/mod4.sqlite` | Live SQLite database file (auto-created on first run; blocked from web access) |
| `database/uploads/` | Randomly named uploaded binaries (blocked from direct web access) |
| `database/logs/` | Daily server error log files (blocked from web access) |
| `docs/` | Defense documentation (`HOW_IT_WORKS.md`, `DEMO_SCRIPT.md`, `DEFENSE_QA.md`, `DATABASE.md`, `FILE_MAP.md`) |
