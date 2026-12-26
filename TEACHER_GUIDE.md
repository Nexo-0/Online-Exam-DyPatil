# Teacher Admin Operating Guide — DY Patil Polytechnic, Ambi

This guide is for faculty operating the Online Examination System. It does **not** contain Super Admin credentials or privileged console instructions.

## 1. Sign In
- Open the Teacher Admin sign-in page: `/admin/login.php`
- Sign in with your faculty email and password issued by the institution administrator.
- Always sign out after finishing on a shared computer.

## 2. Configure Subject & Active Syllabus Scope
- Open **Subjects** (`/admin/subjects.php`).
- Select the subject (e.g., `316313`).
- Under **Syllabus Scope & Unit Weightages**, check **In active syllabus** only for units included in the upcoming examination.
  - To limit a unit to specific topics (for example, the first half of Unit III), list one exact topic name per line in the unit's topic box and click **Update Scope**.
  - Leave the box blank to allow all topics in that unit.
- Retired questions and excluded units/topics cannot enter new examinations.

## 3. Import Clean Questions (CSV)
- Open **CSV Import** (`/admin/import-questions.php`).
- Select the target **Subject** first (mandatory).
- Upload a 13-column CSV matching `dypp-question-bank-template.csv`.
- Review the preview (valid rows, duplicate warnings, invalid rows), then confirm import.
- CSV import populates the master bank only; it never creates or publishes an exam automatically.

## 4. Create an Examination & Set Independent Policies
- Open **Exams → New Examination** (`/admin/quizzes.php?action=new`).
- Configure each examination's policies independently:
  - Subject, Title, Description, Instructions
  - **Passing Percentage (%)**
  - **Duration (minutes)** (leave blank while undecided; required before publishing)
  - **Number of Questions**, **Marks per Question**, **Negative Marking**
  - **Maximum Attempts** (`0` = unlimited, `1+` = exact limit)
  - **Tab-Switch Warning Limit** & **Integrity Policy** (`Log`, `Warn`, `Warn & Flag`, `Auto-submit`)
  - **Availability Window** (`Available From` / `Available Until`)
  - **Allow student retake requests** checkbox
- Once an examination is **published** or **policy-locked**, its policies cannot be altered by Teacher Admin. To run a different policy/question set, use **Create New Version Draft**.

## 5. Select Questions & Lock the Snapshot
- Open **Question Bank** (`/admin/master-bank.php`) and choose your draft exam.
- Check the counters: **Eligible**, **Excluded by syllabus**, **Retired**, **Selected**, **Required**.
- Choose questions via:
  - Manual checkboxes (with unit, topic, difficulty, and search filters),
  - **Hamilton Balanced**, or
  - **Random Pick (CSPRNG)**.
- Optionally exclude questions already used in previous exams of the same subject.
- Click **Verify & Lock Snapshot**. The server validates exact count, 4 options per question, exactly 1 correct answer, and syllabus eligibility inside a transaction before locking.
- Return to **Exams → Edit** and tick **Publish examination** when ready.

## 6. Student Accounts & Supervised Registration
- Open **Students** (`/admin/users.php`).
- Toggle **Allow Student Registration** (with optional auto-close time) during lab onboarding.
- Create individual accounts or bulk import (`name,roll_no,password`).
- Edit details, reset passwords, suspend/restore accounts, or safely delete & **release a roll number** for legitimate account replacement. Historical attempts and scores are never erased.

## 7. Monitor Incidents, Results & Retakes
- **Incidents** (`/admin/incidents.php`): review recorded browser focus/tab/fullscreen/reload/offline events. (Browser monitoring assists supervision; it cannot detect external devices or OS shortcuts.)
- **Results** (`/admin/attempts.php`): view official submitted results, filter by exam/pass/fail, search by name/roll number, and export the 9-column CSV (free of timestamps, passwords, answer keys, and internal audit data).
- **Retakes** (`/admin/retakes.php`): approve or reject student retake requests. Approved retakes create a new attempt without overwriting the previous attempt.

## 8. Lifecycle Safety (Delete vs Archive)
- Examinations with **0 attempts** (draft or published) can be permanently deleted after confirmation.
- Examinations with **1 or more attempts** cannot be deleted — use **Archive / Cancel** to hide them from students while preserving all historical attempts, scores, and audit records.
