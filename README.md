# SIS Module 4: Course Syllabus and Resource Management

Standalone PHP 8.1+ and SQLite web application for **Module 4: Course Syllabus and Resource Management** of the Student Information System (SIS), styled in **Design 3 · Aurora (Crimson Glassmorphism)** with Light and Dark modes.

No MySQL, no XAMPP control panel, no npm, and no build step required.

---

## How to Run

### Windows (Quick Start)
1. Double-click **`start.bat`** in this folder (or run `.\start.bat` in PowerShell).
2. Your browser will open **http://localhost:8080**.
3. Keep the terminal window open while using the site; close it to stop the server.

`start.bat` automatically detects XAMPP's `php.exe` (`C:\xampp\php\php.exe`) or any PHP 8.1+ on your `PATH`, enables `pdo_sqlite`, `mbstring`, `fileinfo`, and `openssl`, and launches PHP's built-in server with `router.php`.

### macOS / Linux (Manual Command)
From this project folder, run:

```bash
php -d upload_max_filesize=24M -d post_max_size=26M -S localhost:8080 router.php
```

Then open **http://localhost:8080** in your browser.

---

## Demo Logins & Sample Data

On first run, `shared/migrate.php` automatically creates `database/mod4.sqlite` from `database/schema.sql` and seeds a compact, defense-ready sample dataset via `database/seed.php`:
- **2 Academic Terms:** `1st Semester 2026-2027` (Current) and `2nd Semester 2025-2026` (Past, for demoing *Copy Previous Semester*).
- **2 Programs & 7 Blocks:** `BSCS` (`2A`, `2B`, `3A`) and `BSIT` (`2A`, `2B`, `3A`, `3B`).
- **3 Subjects & 3 Course Offerings (each in a different syllabus state):**
  - `CS201` (*Data Structures and Algorithms*, `BSCS-2A`, Prof. Elena Lim) — **Published** (with v1/v2 history & syllabus PDF)
  - `IT301` (*Database Management Systems*, `BSIT-3A`, Prof. Marco Cruz) — **Pending Chair Review** (waiting in IT Chair's queue)
  - `IT201` (*Web Systems and Technologies*, `BSIT-2B`, Prof. Marco Cruz) — **Draft**
- **5 Learning Materials:** 3 active across PDF, DOCX, and External Link + 1 recently uploaded PDF (*"New"* badge) + 1 archived PDF.
- **9 Demo Users (8 program-scoped & system accounts + 1 college-wide Dean):** 1 Admin (no program), 2 Department Chairs (`BSCS` & `BSIT`), 2 Faculty (`BSCS` & `BSIT`), 3 Students (`BSCS` enrolled in `CS201`, `BSIT` enrolled in `IT301` & `IT201`, and 1 `BSIT` student not enrolled in any course), plus 1 Dean (college-wide final approver).

| Role | Program | Name | Email | Password | Notes |
| --- | --- | --- | --- | --- | --- |
| **Admin** | None | Ana Reyes | `admin@sis.demo` | `Admin123` | System manager (no syllabus/resource alerts) |
| **Dean** | None (All) | Dr. Ricardo Mendoza | `dean@sis.demo` | `Dean123` | Final syllabus approver across all programs |
| **Chair (CS)** | BSCS | Dr. Ramon Bautista | `chair.cs@sis.demo` | `Chair123` | First reviewer for BSCS syllabi only |
| **Chair (IT)** | BSIT | Dr. Sofia Villanueva | `chair@sis.demo` | `Chair123` | First reviewer for BSIT syllabi only (`IT301` pending) |
| **Faculty (CS)** | BSCS | Prof. Elena Lim | `elena.lim@sis.demo` | `Faculty123` | Teaches `CS201` (`BSCS-2A`, Published) |
| **Faculty (IT)** | BSIT | Prof. Marco Cruz | `marco.cruz@sis.demo` | `Faculty123` | Teaches `IT301` (`BSIT-3A`) & `IT201` (`BSIT-2B`) |
| **Student (CS)** | BSCS | Maria Santos | `maria.santos@student.demo` | `Student123` | Enrolled in `CS201` (`BSCS-2A`) |
| **Student (IT)** | BSIT | John Dela Cruz | `john.delacruz@student.demo` | `Student123` | Enrolled in `IT301` (`BSIT-3A`) & `IT201` (`BSIT-2B`) |
| **Student (not enrolled)** | BSIT | Paolo Garcia | `paolo.garcia@student.demo` | `Student123` | Account active, 0 enrollments, 0 notifications |

> Tip: The login page (`1-accounts/login.php`) includes one-click demo buttons to fill credentials during testing.

To reset the database from scratch: stop the server, delete `database/mod4.sqlite`, and start again (or run `php database/seed.php`).

---

## Folder Map

```text
.
├── index.php                 # Public landing page with live Module 4 counts
├── router.php                # Security router for PHP built-in server (blocks database/ & internal PHP)
├── start.bat                 # Windows one-click launcher
├── README.md                 # Documentation
├── shared/
│   ├── config.php            # DB path, 20 MB upload limit, allowed extensions & MIME map
│   ├── bootstrap.php         # Session (30-min idle timeout), PDO SQLite, CSRF, formatting, error logger
│   ├── validate.php          # Server-side input validation (names, digits, text, codes, dates, passwords, URLs)
│   ├── notifications.php     # Notification creation, student visibility guards, and archive/unpublish sync
│   ├── uploads.php           # Secure upload validator (MIME + PDF/OpenXML checks) and orphan-file cleanup
│   ├── auth.php              # Login/logout, role guards, course authorization helpers
│   ├── ui.php                # sis_logo(), icons, side rail, glass topbar, hero, footer, confirmation modal
│   ├── migrate.php           # Auto-creates tables, versioned upgrades (PRAGMA user_version), and initial seed
│   ├── favicon.svg           # Official SIS crest logo
│   ├── css/styles.css        # Design 3 · Aurora Crimson Glassmorphism (Light & Dark mode tokens)
│   ├── js/app.js             # Theme toggle, modal confirm, drag-and-drop units, 100% grading check, live filters
│   └── fonts/                # Local Manrope, Plus Jakarta Sans, and JetBrains Mono (.woff2)
├── database/
│   ├── schema.sql            # Normalized SQLite schema with foreign keys & cascade rules
│   ├── seed.php              # Sample terms, subjects, users, syllabi, units, and real sample PDFs/TXT
│   ├── mod4.sqlite           # SQLite database file (auto-created on first run)
│   ├── uploads/              # Randomly named binary uploads (blocked from direct web access)
│   ├── logs/                 # Daily error logs
│   └── .htaccess             # Denies direct Apache access
├── docs/                     # Student defense guides (HOW_IT_WORKS, DEMO_SCRIPT, DEFENSE_QA, DATABASE, FILE_MAP)
├── 1-accounts/               # Authentication, profile, notifications, admin user management, audit log
├── 2-terms-subjects/         # Admin term, subject/prerequisite catalog, class offering, schedule, and seat setup
├── 3-syllabus/               # Syllabus editor, Chair approval queue, version history, unified view, download
├── 4-resources/              # Learning materials search/filter, upload, edit/history, archive/restore/delete, download
└── 5-dashboard/              # Role-specific home dashboards (Admin, Dean, Department Chair, Faculty, Student)
```

---

## Table of Pages

| Module | File | Roles Allowed | Description |
| --- | --- | --- | --- |
| Public | `index.php` | Public | Landing page with live stats and sign-in link |
| Accounts | `1-accounts/login.php` | Public | Login form with official SIS logo and demo quick-fill |
| Accounts | `1-accounts/logout.php` | Signed-in (POST) | CSRF-protected logout |
| Accounts | `1-accounts/account.php` | All roles | Update display name and change password |
| Accounts | `1-accounts/notifications.php` | All roles | Notification inbox for newly posted materials and syllabus approval updates |
| Accounts | `1-accounts/users.php` | Admin | Create, edit, reset passwords, and delete accounts (including Department Chair) |
| Accounts | `1-accounts/audit.php` | Admin | Filterable security and activity audit log |
| Course Setup | `2-terms-subjects/terms.php` | Admin | Add/edit/delete academic terms and set current semester |
| Course Setup | `2-terms-subjects/subjects.php` | Admin | Manage subject codes (`^[A-Z]{2,4}[1-4][0-9]{2}$`, e.g. `IT301`), department (`IT`/`CS`), titles, 1–6 units, and descriptions |
| Course Setup | `2-terms-subjects/courses.php` | Admin | Set up class offerings (official **Programs**, **Blocks/Sections** `^[1-4][A-Z]$`, year-level matching, **Rooms**, **Seat Capacity**, and weekly **Class Schedules**) plus manage official programs and blocks |
| Syllabus | `3-syllabus/editor.php` | Assigned Faculty only | Edit overview, objectives, 100% grading breakdown, PDF/DOCX upload, drag-and-drop weekly units, copy previous semester's syllabus, submit for Chair → Dean approval (Admins cannot edit or publish) |
| Syllabus | `3-syllabus/approvals.php` | Dept. Chair (own dept) & Dean (all depts) | Two-step approval queue: Chair endorses `pending_chair → pending_dean`; Dean gives final approval `pending_dean → published` or returns with feedback (blocks self-approval) |
| Syllabus | `3-syllabus/versions.php` | Assigned Faculty (restore), Dept. Chair (own dept, read-only), Dean (read-only), Admin (read-only) | Browse older saved syllabus snapshots (`v1`, `v2`, ...); only the assigned faculty can restore previous copies to Draft |
| Syllabus | `3-syllabus/view.php` | Student (enrolled), Faculty (assigned), Dept. Chair (own dept), Dean, Admin (read-only) | Unified Course Page with **Syllabus** (printable with SIS logo) and **Resources** tabs |
| Syllabus | `3-syllabus/download.php` | Authorized viewers | Secure syllabus PDF/DOCX download & inline PDF view (blocks drafts/unapproved for students) |
| Resources | `4-resources/index.php` | All roles (scoped) | Zero-horizontal-scroll resource list with search, multi-filter, sort (including Most Downloaded), pagination, Active/Archived tabs, and download counts |
| Resources | `4-resources/upload.php` | Faculty (assigned), Admin | Upload PDF/DOCX/PPTX/XLSX/TXT (max 20 MB) or add external reference link (auto-notifies enrolled students) |
| Resources | `4-resources/edit.php` | Faculty (assigned), Admin | Edit metadata, replace file, archive/restore/delete, download count, and resource update history |
| Resources | `4-resources/action.php` | Faculty (assigned), Admin (POST) | CSRF-protected Archive, Restore, and Permanent Delete handler |
| Resources | `4-resources/download.php` | Authorized viewers | Secure file streaming & inline PDF viewer with download counter |
| Resources | `4-resources/open.php` | Authorized viewers | Tracked redirector for external reference links (records open counts) |
| Dashboards | `5-dashboard/admin.php` | Admin | Stat cards (subjects, courses, published/pending/draft syllabi, active/archived resources, weekly uploads, total downloads) & recent activity |
| Dashboards | `5-dashboard/dean.php` | Dean | Final syllabus approval queue (`pending_dean`), college-wide syllabus stats, and most downloaded materials |
| Dashboards | `5-dashboard/chair.php` | Dept. Chair | Department-scoped syllabus review queue (`pending_chair`), forwarded-to-Dean count, and most downloaded materials |
| Dashboards | `5-dashboard/faculty.php` | Faculty | "My Courses" cards with status/version chips, download counts, and "Most Downloaded Materials" panel |
| Dashboards | `5-dashboard/student.php` | Student | Unread update alerts, current-term "My Courses" cards (with New badges), and "Recently Added Materials" |

---

## Security & Design Highlights

- **Strict Input Validation (`shared/validate.php`)**: Dedicated server-side validators enforce subject code format (`^[A-Z]{2,4}[1-4][0-9]{2}$`), block/section format (`^[1-4][A-Z]$`, auto-uppercased) verified against the `sections` table, official programs verified against the `programs` table, subject-to-block year-level matching, real person names, digits-only numeric ranges, 100% grading totals, `http`/`https` URLs, and HTML tag rejection.
- **SQLite with Foreign Keys (`PRAGMA foreign_keys = ON`)**: Prepared statements everywhere, cascade deletes on courses/syllabi/resources, and `ON DELETE SET NULL` when removing weekly units so materials stay intact.
- **Upload Security**: Validates both file extension and real MIME type (`finfo`), checks PDF/OpenXML file headers, enforces a 20 MB ceiling, stores files under `database/uploads/` with randomized filenames, blocks direct access in `router.php` and `.htaccess`, and streams files exclusively through authenticated download scripts.
- **Role & Visibility Enforcement**: Draft syllabi and archived learning resources are strictly hidden and download-blocked for students; faculty can only manage courses assigned to them; every form uses a CSRF token; idle sessions auto-logout after 30 minutes; errors are logged cleanly to `database/logs/`.
- **Design 3 · Aurora (Crimson Glassmorphism)**: Built directly from `SIS-Color-Palette.pdf` with 12:1+ contrast in Light and Dark modes, official unmodified SIS crest logo, animated SVG aurora waves, frosted glass surfaces, Manrope + JetBrains Mono typography, and a clean print stylesheet for syllabi.
