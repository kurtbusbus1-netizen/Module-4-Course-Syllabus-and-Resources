# How SIS Module 4 Works (Plain-English Guide)

This guide explains how **Module 4: Course Syllabus and Resource Management** works from start to finish so anyone on the team can explain it clearly during a class defense.

---

## 1. What Problem Does Module 4 Solve?

In a school Student Information System (SIS), teachers need one organized place to write course syllabi and share lecture files, and students need one safe place to read approved syllabi and download materials.

Module 4 handles:
1. **Class, Schedule & Seat Setup** — Academic terms (semesters), master subject/prerequisite catalog, class offerings (subject + term + program/block + room + seat capacity + assigned faculty), and weekly class schedules. Student enrollments are read-only from the shared SIS `enrollments` table.
2. **Course Syllabi** — Overview, learning objectives, grading breakdown (must equal **100%**), weekly topic units (drag-and-drop order), optional PDF/DOCX attachment, printable syllabus page, version history, and copying last semester's syllabus.
3. **Learning Materials** — Uploading files (PDF, DOCX, PPTX, XLSX, TXT up to 20 MB) or external `http`/`https` links, grouping them by category and weekly unit, searching/filtering, archiving/restoring, and tracking downloads.
4. **Approval & Notifications** — Department Chair review before a syllabus goes live, plus automatic notifications that stay in sync if a file is archived or deleted.

---

## 2. How the App Runs (No Frameworks, No Build Step)

- **Backend:** Plain **PHP 8** + **SQLite** (`database/mod4.sqlite`) using PDO prepared statements.
- **Frontend:** Plain **HTML**, **CSS** (`shared/css/styles.css`), and **vanilla JavaScript** (`shared/js/app.js`).
- **Local Server:** Double-clicking `start.bat` starts PHP's built-in web server on `http://localhost:8080` using `router.php`.
- **First Launch:** You never have to import SQL manually. On the very first request, `shared/migrate.php` creates all 12 tables from `database/schema.sql` and loads realistic demo accounts and sample files from `database/seed.php`.

---

## 3. What Happens When Someone Opens a Page?

Every single PHP page follows the exact same 4 steps:

1. **Startup (`shared/bootstrap.php`):**
   - Loads settings (`shared/config.php`) and security headers.
   - Starts the PHP session (with automatic 30-minute idle logout).
   - Opens SQLite with `PRAGMA foreign_keys = ON`.
   - Loads helper modules: `validate.php`, `notifications.php`, `uploads.php`, `auth.php`, `ui.php`, and `migrate.php`.
2. **Access Check (`shared/auth.php`):**
   - `require_login()` checks that the user is signed in.
   - `require_role(...)` checks their role (`admin`, `chair`, `faculty`, or `student`).
   - `can_view_course()` / `can_manage_course()` verifies they are enrolled in or assigned to that exact course ID.
3. **Form Handling (on `POST`):**
   - `verify_csrf()` checks the hidden security token so another website cannot forge form submissions.
   - `shared/validate.php` validates every field on the server (names, whole numbers, dates, URLs, HTML tag blocking, 100% grading total, and real file MIME/structure).
   - Runs parameterized SQL queries (`?` placeholders) so SQL injection is impossible.
4. **Render HTML (`shared/ui.php`):**
   - Outputs the Aurora Crimson Glassmorphism layout (sidebar, glass topbar, light/dark toggle, hero banner, and content).
   - Every piece of dynamic text is escaped with `e()` (`htmlspecialchars`) so `<script>` tags can never execute.

---

## 4. The Five User Roles

| Role | Main Job | What They Can & Cannot See |
| --- | --- | --- |
| **Administrator** | Sets up terms, subjects (with prerequisites & curriculum links), class offerings, schedules, rooms, seat limits, and user accounts. | Sees all courses and audit logs (**read-only** on syllabi — cannot edit, submit, approve, or publish syllabi). |
| **Department Chair** | First reviewer: inspects submitted syllabi **in their own department** (`IT` or `CS`) and endorses them to the Dean or returns with notes. | Can only view/review courses in their own department; self-approval is blocked on the server. |
| **Dean** | Final approver: reviews Chair-endorsed syllabi (`pending_dean`) across all departments and approves to publish or returns with notes. | Can view all courses; cannot self-approve any syllabus they submitted or previously endorsed. |
| **Faculty** | Writes syllabi, copies past-term syllabi, submits for Chair approval, uploads/edits/archives materials. | Can **only** manage courses assigned to them (blocked with `403` on other faculty's courses). |
| **Student** | Reads published syllabi, prints PDFs, searches/filters/downloads active materials, receives alerts. | Can **only** see courses they are enrolled in, and **only** published syllabi + active materials. |

---

## 5. Core Features vs. Value-Added Extras

When panelists ask what was required vs. what your team added:

- **Core (Required by Proposals):**
  - Role-based login & user management
  - Terms, subjects, course offerings (with program & section), enrollments
  - Syllabus editor (overview, objectives, 100% grading breakdown, weekly units, PDF/DOCX upload, Draft vs. Published, printable view)
  - Learning Materials (upload files & links, 4 categories, upload date, edit/archive/delete, wider search, filters, sorting, pagination, secure downloads)
  - Role dashboards
- **Extras (Added by the Team):**
  1. **Two-Step Chair & Dean Approval Queue** — Syllabi go `Draft → Pending Chair → Pending Dean → Published` (or `Returned` with notes at either step; no self-approval).
  2. **In-App Notifications** — Alerts on new materials and approvals, automatically hidden if a resource is archived, deleted, unpublished, or the student is dropped.
  3. **Syllabus Version History** — Every save creates a backup copy (`v1`, `v2`, ...) that faculty can view or restore.
  4. **Copy Previous Semester's Syllabus** — One-click reuse of last term's syllabus into a new term's draft.
  5. **Download / Link-Open Counts** — Shows faculty and the Chair which materials students use most.
  6. **Update History & Audit Log** — Tracks changes to resources and sensitive system actions.

---

## 6. How Notifications Stay Clean (No Broken Links)

All notification visibility rules live in **one file**: `shared/notifications.php`.
- When faculty **upload** a material, `notify_material_posted()` notifies enrolled students, the Chair, and Admin. If the course syllabus is still a Draft, student alerts stay hidden until the syllabus is published.
- When faculty **archive** or **delete** a material—or when a syllabus is **unpublished**—`refresh_resource_notifications()` / `refresh_course_notifications()` hides or removes the student notifications immediately and updates the bell badge.
- When faculty **restore** an archived material, the original notification becomes visible again with **no duplicates**.
- Even if a student bookmarked an old link, `notifications.php`, `view.php`, `download.php`, and `open.php` re-check status on the server and show a friendly *"This material is no longer available"* page instead of an error.
