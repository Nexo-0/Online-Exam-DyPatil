# Student & Teacher Admin User Guide

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

---

## Part 1 — Student Workflow

The student interface is intentionally distraction-free with only three navigation items:

1. **Dashboard** (`/dashboard.php`) — welcome summary, roll number, available examinations, and status.
2. **Examination** (`/exams.php`) — browse active examinations open for attempt.
3. **Account Management** (`/profile.php`) — view basic profile, change password, and sign out securely.

### Registration & Sign-In
- When Teacher Admin opens the registration window, students can self-register at `/register.php` using **Full Name**, **Unique Roll Number**, and **Password**.
- Sign in at `/login.php` with roll number or email and password.
- On shared laboratory computers, always click **Sign out** after submitting.

### Taking an Examination
1. Open **Examination** and select the assigned exam to view **Instructions** (`/exam-instructions.php`).
2. Click **Begin Examination**. When fullscreen is required, the browser requests fullscreen mode; if the browser declines or resets fullscreen on navigation, a prompt bar appears inside the exam screen to re-enter fullscreen.
3. Questions and options are shuffled independently per attempt and persisted on the server — refreshing restores the exact same order and remaining time.
4. Selected answers autosave automatically via secure POST requests. Wait for the saved confirmation before closing or submitting.
5. **Integrity policy:** Tab switches, window blur, and fullscreen exits are recorded with timestamps. When configured for 3 counted violations (`auto_submit`), the server automatically finalizes the attempt on the 3rd counted violation and preserves all saved answers. Network offline/online events are recorded as informational only.
6. Click **Submit Examination** and confirm to finalize. Only score and pass/fail status are shown (correct answer keys are never sent to students).

---

## Part 2 — Teacher Admin Workflow

Sign in at `/admin/login.php` with your faculty account.

### 1. Subjects & Syllabus Scope (`/admin/subjects.php`)
- View each subject's explicit **Active** / **Inactive** status badge and toggle only with confirmation.
- Configure **Syllabus Scope & Unit Weightages**: enable only units in the upcoming exam. For partial units (e.g., first half of Unit III), enter allowed topic names one per line and save.
- Manage retired questions safely:
  - **Delete Active Question Bank** retires active questions (`status = 'inactive'`) without deleting historical records.
  - **View Retired Questions** (`?view=retired`) allows selective reactivation of syllabus-eligible retired rows after explicit confirmation, preserving original IDs, content, and answer keys.

### 2. CSV Question Bank Import (`/admin/import-questions.php`)
- Select the target **Subject** first (mandatory).
- Download the exact 13-column template via `admin/template-csv.php`.
- Upload CSV to preview all 3 duplicate cases:
  - **New question** — validated and inserted as active.
  - **Active duplicate** — rejected automatically.
  - **Retired matching question** — offered for explicit confirmation & reactivation (subject to syllabus eligibility).
- Use **Replace Question Bank** to atomically retire the current active bank and import a replacement CSV in one transaction.
- CSV import never automatically creates or publishes an examination.

### 3. Examination Creation & Independent Policies (`/admin/quizzes.php`)
Configure every examination independently:
- Subject, Title, Description, Instructions
- **Number of Questions** & **Marks per Question** (determines Total Marks)
- **Passing Marks** (absolute value, entered explicitly — no hardcoded default; validated `0 <= passing_marks <= total_marks`)
- **Duration (minutes)** (configurable; leave blank while undecided)
- **Negative Marking** (enabled/disabled + deduction value)
- **Maximum Attempts**, **Retake Requests toggle**
- **Tab-Switch Warning Limit** (default `3`), **Integrity Policy** (default `auto_submit`), **Require Fullscreen** (default enabled)
- **Availability Window** (`Available From` / `Available Until`)

Once published or policy-locked, examination policies and question snapshots cannot be altered. Use **Archive / Cancel** (with **Restore / Reactivate** supported) for exams with attempts, or **Delete** only for exams with zero attempts.

### 4. Question Selection & Snapshot Locking (`/admin/master-bank.php`)
- Filter eligible active questions by search, unit, topic, and difficulty.
- Select manually, with **Hamilton Balanced** proportional allocation, or **Random Pick (CSPRNG)**.
- Optionally exclude questions used in earlier exams of the same subject.
- Click **Verify & Lock Snapshot**. The server verifies exact count, 4 options, 1 correct answer, and syllabus eligibility inside a database transaction before locking.

### 5. Student Accounts (`/admin/users.php`)
- Toggle supervised self-registration on/off (with optional auto-close timestamp).
- Create individual accounts or bulk-import students (`name,roll_no,password`).
- Edit, reset passwords, suspend/restore, or soft-delete accounts (releasing a roll number while preserving historical attempts and audit logs).

### 6. Integrity Incidents (`/admin/incidents.php`)
- Review recorded tab-switch, blur, fullscreen exit, reload, and offline/online events per exam and attempt.
- Deduplicated events are marked clearly.

### 7. Results & CSV Export (`/admin/attempts.php` & `/export.php`)
- Select an examination, search by student name or roll number, and filter by Pass/Fail.
- Displays **Student Name**, **Roll Number**, **Examination**, **Marks Obtained**, **Total Marks**, **Passing**, **PASS/FAIL**, and **View Result**.
- Export the simplified 7-column CSV (`Student Name`, `Roll Number`, `Examination`, `Marks Obtained`, `Total Marks`, `Passing`, `Result`). Contains no passwords, answer keys, timestamps, or internal audit data.

### 8. Retake Requests (`/admin/retakes.php`)
- Approve or reject student retake requests. Approved retakes grant a new attempt without modifying previous attempts.
