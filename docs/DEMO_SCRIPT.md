# Live Demo Script (5–7 Minutes)

Follow this step-by-step script during your class presentation so every core feature and extra feature is shown smoothly without awkward pauses.

---

## Before the Demo (1-Minute Prep)

1. To start with clean sample data: stop the server, delete `database/mod4.sqlite`, and double-click **`start.bat`**.
2. Browser opens **`http://localhost:8080`** automatically.
3. Keep one sample `.pdf` file on your Desktop ready to upload during Step 3.

### Demo Accounts (also on the Login page quick-fill buttons)
- **Admin:** `admin@sis.demo` / `Admin123`
- **Dean:** `dean@sis.demo` / `Dean123`
- **Department Chair (IT):** `chair@sis.demo` / `Chair123`
- **Department Chair (CS):** `chair.cs@sis.demo` / `Chair123`
- **Faculty:** `marco.cruz@sis.demo` / `Faculty123` (also `elena.lim@sis.demo` / `Faculty123`)
- **Student:** `maria.santos@student.demo` / `Student123`

---

## Part 1: Landing Page & Design (30 seconds)

- Show **`http://localhost:8080`**.
- **What to say:** *"This is SIS Module 4: Course Syllabus and Resource Management. It runs on plain PHP 8 and SQLite with zero external frameworks, using the official SIS crest and Aurora crimson theme with light and dark mode."*
- Click the sun/moon icon in the top-right to briefly show **Light / Dark mode**, then click **Sign in to Portal**.

---

## Part 2: Admin Setup (1 minute)

1. Click the **Admin** demo button and log in (`admin@sis.demo`).
2. Point out the **Admin Dashboard** (stat cards + live syllabus status table + recent audit activity).
3. Click **Course Offerings** in the sidebar.
   - **What to say:** *"Admins set up semesters, subjects, and course offerings—including Program and Block/Section like `BSIT-2A` or `BSCS-2A`—and assign a faculty instructor."*
4. Click **Enrollments** briefly to show how students are enrolled per course.
5. Click **Log out** in the bottom-left sidebar.

---

## Part 3: Faculty — Syllabus Editor, Copy Past Term & Upload (2 minutes)

1. Log in as **Faculty — Prof. Marco Cruz** (`marco.cruz@sis.demo`).
2. On **My Courses & Syllabi**, point out his courses (`IT202` is Published, `CS304` is Draft).
3. Click **Syllabus** on **`CS304 (BSCS-3A)`** (currently Draft).
   - **Copy Previous Term (Extra):** Select `★ Same Subject · CS304 (BSCS-3A) — 2nd Semester 2025-2026` in the **Copy from Previous Term** bar and click **Copy Into Draft**.
   - **What to say:** *"Instead of retyping every semester, faculty can copy last term's syllabus—overview, objectives, 100% grading weights, and weekly units—into a new draft."*
   - Show the **100% Grading Breakdown** live meter (change a number briefly to show it blocks saving unless the total is 100%, then set it back).
   - Drag one **Weekly Unit** up or down to show drag-and-drop reordering saving automatically.
   - Click **Versions** in the top-right to show automatic snapshots (`v1`, `v2`, ...) with one-click Restore.
   - Go back to the editor and click **Submit for Chair Approval**.
4. Click **Upload Material** in the sidebar:
   - Choose **`IT202 (BSIT-2A)`**, enter a title (e.g., *"Week 4 Lecture Notes: SQL Joins"*), pick **Lecture Notes**, upload your sample `.pdf`, and click **Save Resource**.
   - **What to say:** *"Every upload checks file extension, real MIME content, file size, and blocks double extensions like `file.php.pdf`. Once saved, enrolled students, the Department Chair, and Admin are notified."*
5. Log out.

---

## Part 4: Two-Step Review — Department Chair → Dean (1.5 minutes)

1. Log in as **Chair (CS) — Dr. Mateo Soriano** (`chair.cs@sis.demo`).
2. On **Chair Dashboard**, point out that he only sees **CS** department syllabi (`CS304` just submitted — not IT's `IT301`!).
3. Click **Review & Decide** on **`CS304`**, enter a note like *"Verified 100% grading and units — endorsing to Dean"*, and click **Approve & Forward to Dean**.
4. Log out, then log in as **Dean — Dr. Ricardo Mendoza** (`dean@sis.demo`).
5. On **Dean Dashboard**, open **`CS304`** (now `Pending Dean Approval`), and click **Approve & Publish**.
   - **What to say:** *"Until both the Department Chair and the Dean approve a syllabus, students cannot view it or download its files—and neither Admin nor the submitter can self-approve."*
6. Log out.

---

## Part 5: Student — Notifications, Wider Search & Printable Syllabus (1.5 minutes)

1. Log in as **Student — Maria Santos** (`maria.santos@student.demo`).
2. Point out the **Notification Bell** badge and the **New Updates** panel showing the newly uploaded `IT202` PDF and the newly approved `CS304` syllabus.
3. Click **Open** on the `IT202` notification to jump straight to the course's materials.
4. Click **Syllabus** tab → click **Print / Save as PDF** to show the clean printable syllabus with the official SIS logo.
5. Click **Learning Materials** in the sidebar:
   - Type **`bscs 2a`** (or **`BSCS-2A`** or **`CS210`**) in the search box to show **wider search** matching course code, subject name, program, and section regardless of spaces or hyphens.
   - Click **View PDF** or **Download** to show secure file access (which also increments the faculty's download count).

---

## Optional Bonus Moment (30 seconds — If Panelists Ask About Security/Bugs)

- Log back in as **Prof. Marco Cruz**, go to **Learning Materials**, and click **Archive** on the PDF you uploaded.
- Switch to **Maria Santos** → show that the material vanished from search **and** its notification vanished from her bell/inbox immediately (no broken links!).
- Mention: *"If Maria had bookmarked the link, the server still blocks it and shows a friendly 'This material is no longer available' page."*
