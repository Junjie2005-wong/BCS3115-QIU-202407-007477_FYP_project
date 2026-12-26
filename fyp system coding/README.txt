PERFORMANCE-PREDICTION-BASED TAEKWONDO STUDENT MANAGEMENT SYSTEM

The core workflow is to record student activity, collect coach-verified
performance outcomes, and train a stacked Decision Tree + Random Forest
classifier to predict a student's performance level (Low, Medium, or High).

Stage 1 — Four Domain Specialist Decision Trees (CART, Gini impurity):
  1. Attendance Decision Tree:
     - attended_sessions: valid/eligible Thu/Sat/Sun & special training sessions attended in period
     - eligible_sessions: expected/eligible non-holiday training sessions in period
       (bounded by student's eligibility start date and observation window)
     - attendance_rate: independently calculated as (attended_sessions / eligible_sessions) * 100%
     - recent_30d_attendance_rate: student's last-30-day attendance momentum (%)
     - max_consecutive_absences: longest streak of missed sessions in period
  2. Competition Decision Tree:
     - competition_count: total verified competitions attended (podium medals + losses)
     - competition_wins: podium finishes (Gold / Silver / Bronze)
     - competition_losses: attended competition but lost / did not place
       (recorded via "Competition Participant (No Medal)" or unmatched competition attendance)
     - competition_win_rate: (competition_wins / competition_count) * 100%
     - competition_outcome: standardized placement encoding (0=None, 1=Participant/Lost, 2=Bronze, 3=Silver, 4=Gold)
     - competition_result_score: weighted medal points (Gold=3, Silver=2, Bronze=1, Participant/Lost=0)
  3. Achievement Decision Tree:
     - achievement_count: total earned achievements/awards in period (excludes competition losses)
     - achievement_type_code: highest earned tier (0=None, 1=General, 2=Bronze, 3=Silver, 4=Gold)
     - gold_count, silver_count, bronze_count, general_achievement_count
  4. Belt Progression Decision Tree:
     - current_belt / previous_belt: ITF ordinal encoding across the 19-level belt hierarchy
       (0=Unassigned, 1=White 10th Gup ... 10=Black Tip 1st Gup, 11-19=1st-9th Dan)
     - belt_change: ordinal promotion steps during period (max(0, current_belt_rank - previous_belt_rank))
     - belt_progression: count of passed belt gradings in period
     - grading_attempts & grading_pass_rate: total grading attempts (Passed/Failed/Absent) and pass percentage

Optional Context (included ONLY when recorded consistently: >= 90% coverage & >= 2 distinct values):
  - period_length: observation/reporting period duration in days
  - training_type: dominant session type (Regular=0, Online=1, Special=2)

Stage 2 — 101-Tree Random Forest Combiner & Report:
The four specialist Decision Trees produce leak-free Stratified 5-Fold
Out-of-Fold (OOF) expected performance scores (0.00-2.00 = 0*P(Low) +
1*P(Medium) + 2*P(High)). Those four specialist outputs (+ active context
features) are passed to a 101-tree Random Forest to produce the final Low,
Medium, or High result. Coaches must use a consistent assessment rubric when
recording Low, Medium, or High outcomes. Predictions remain unavailable until
there are at least 30 assessments and at least 5 examples of each level. When
ready, both the Performance Prediction page and Reports -> Random Forest
Performance Report (4 Decision Trees) display all 4 specialist Decision Tree
verdicts combined into the final Random Forest prediction (with PDF export).

MYSQL WORKBENCH SETUP
1. Open MySQL Workbench 8.0 CE and connect to your local MySQL server.
2. Open database.sql and execute it. This creates the database and tables,
   including student QR credentials, training sessions, coach assessments,
   and prediction history.
3. Confirm that taekwondo_management appears under Schemas, then refresh it.

IMPORTING THE 500-STUDENT WORKBOOK
The workbook is imported into student profiles and the separate
student_dataset_features table. Its attendance figures are aggregate
summaries, not individual attendance records, and are kept separate from the
live attendance tables. The workbook has no Low/Medium/High outcome labels,
so importing it alone does not add training examples to the prediction model.

1. Run the updated database.sql in MySQL Workbench to create the feature table.
2. From the project folder, install the import-only Python dependencies:
   py -m pip install -r requirements-import.txt
3. Preview and validate the workbook without writing to MySQL:
   py import_student_dataset.py
4. After confirming the preview, import it:
   py import_student_dataset.py --apply

The importer defaults to ..\dataset\500_student_dataset.xlsx. Use
--file "C:\path\to\500_student_dataset.xlsx" to select another copy. Existing
student codes with matching names are reused; a name conflict stops the
transaction. Re-running the import updates the separate feature snapshots.
It does not create login accounts or fabricate raw attendance records. Set
TAEKWONDO_DB_HOST, TAEKWONDO_DB_PORT, TAEKWONDO_DB_NAME,
TAEKWONDO_DB_USER, and TAEKWONDO_DB_PASS if your database settings differ
from the defaults in config.php.

IMPORTING HISTORICAL ATTENDANCE AND GENERATING FORECASTS
The Taekwondo_Individual_Student_Attendance_2021_2026-v3.xlsx workbook has
individual Present, Absent, and Holiday outcomes. Import it into the
attendance_history table to train a separate Random Forest that forecasts
Present or Absent for a future Thursday, Saturday, or Sunday session. This
does not create login accounts or replace the existing coach-labeled
Low/Medium/High performance model.

1. Execute the updated database.sql so attendance_history and
   attendance_predictions are available.
2. From the project folder, preview the workbook:
   py import_attendance_history.py
3. After reviewing the validated student, date, and status totals, import it:
   py import_attendance_history.py --apply
4. Open Performance Prediction in the authenticated staff interface, select a
   future scheduled training date, and generate the attendance forecast.

The attendance importer defaults to
..\dataset\Taekwondo_Individual_Student_Attendance_2021_2026-v3.xlsx. It checks
the full student/date grid, duplicate rows, dates, session-day columns, and
statuses before writing. Re-running it updates the same historical records;
student-code/name conflicts abort the transaction. Holiday rows are retained
in attendance_history but are excluded from training-session dates and model
examples. Historical outcomes are not added to the live attendance check-in
table.

IMPORTING COMPETITION RECORDS (PERAK TOURISM INTERNATIONAL INVITATION TAEKWON-DO CHAMPIONSHIP 2026 / PTIITC 2026)
The competition importer reads ..\dataset\competirion record.xlsx (Friday 13-17,
Saturday 12 and below, Sunday Black Belt) and writes normalized records into
competition_records, competitions, attendance (Competition), and achievements
while updating missing student belt levels and contact numbers:
  - Null/blank METAL cells are recorded as Competition Participant (No Medal) (Lose).
  - Gift/trophy symbols (e.g. 🎁(sparring)) are recorded as Champion (Gold).
  - Special category codes (BC30??-) are ignored; only IND vs Team and
    Pattern/Sparring are stored. Only Sunday includes Team events.

1. Close competirion record.xlsx in Excel and start MySQL.
2. Preview and validate without writing to MySQL:
   py import_competition_dataset.py
3. Apply the import (adjust --friday-date if needed):
   py import_competition_dataset.py --friday-date 2026-04-24 --apply
4. Retrain the 4-Decision-Tree + 101-Tree Random Forest model with full history:
   py train_random_forest.py --period-days 0 --refresh-rubric --apply

SYNCING STUDENT BELT GRADES AND PHONE NUMBERS
To backfill or update students.belt_level and students.phone across
competirion record.xlsx, share_file3.xlsx, and share_file.xlsx (using the most
recent 2026 records first and preserving any higher existing belt ranks):
   py sync_student_profiles.py
   py sync_student_profiles.py --apply

The attendance forest uses only information available before each historical
session: prior and recent attendance, the previous session outcome, absence
streak, number of earlier sessions, and scheduled weekday. It skips each
student's first eight sessions, trains 61 bootstrap trees on up to 2,500
sampled examples, and reports accuracy against a chronological 20% holdout
alongside the majority-class baseline. The holdout is sampled to at most 5,000
examples. Vote support is not a calibrated probability, and validation
performance does not guarantee future attendance.

If the database was created from an earlier version of database.sql, execute
the updated file again. This creates missing tables such as
training_sessions, performance_assessments, and model_predictions without
replacing existing tables or records. Existing installations also receive the
new QR and prediction feature columns when their pages are opened; historical
medal scores are backfilled from dated achievement records. The database user
must have permission to alter the affected tables. Attendance and QR pages
also add a unique student/activity/date constraint to older schemas after
checking for duplicate records; resolve any existing duplicates before using
those pages.
Student-account links, approval status, emergency-contact, and ID photo path
columns are also added automatically when an existing installation opens the
app.

PHP CONFIGURATION
Open config.php and confirm:
  DB_HOST = 127.0.0.1
  DB_PORT = 3306
  DB_NAME = taekwondo_management
  DB_USER = root
  DB_PASS = your MySQL password (blank for some local installations)

ID PHOTO STORAGE
ID card photos are limited to JPEG, PNG, and WebP files up to 5 MB. They are
stored outside the web root and served only to the signed-in owner or staff.
Set PHP upload_max_filesize to at least 5M and post_max_size to at least 6M.
The default storage folder is a taekwondo-id-photos folder beside the web root.
The PHP process must be allowed to create and write to that folder. To select a
different private folder, set TAEKWONDO_ID_PHOTO_DIR before starting PHP, for
example:
  $env:TAEKWONDO_ID_PHOTO_DIR = "C:\private\taekwondo-id-photos"
Keep this folder outside the public web root.

OPEN THE SYSTEM IN CHROME
1. Make sure MySQL Server is running.
2. Open PowerShell in this project folder.
3. Run .\start-local.ps1. Google OAuth credentials are optional; if enabled,
   the client secret is entered securely. The script then optionally asks for
   SMTP details for registration emails. Install Composer dependencies once
   with composer install if vendor/autoload.php is missing. Update the PHP
   executable path in start-local.ps1 if XAMPP is installed elsewhere.
4. Before registering or creating any other account, visit
   http://localhost:8000/setup.php once and create the administrator account.
   Use a password of at least 8 characters.
5. Open Google Chrome and visit: http://localhost:8000/Login.php and sign in.
   Do not use the file:/// address for the HTML preview; it cannot run PHP.
   After signing in, use Students to search the database-backed student list.

GMAIL REGISTRATION CONFIRMATIONS
When a student successfully submits registration, the system emails the address
they provided to confirm receipt and explain that staff approval is pending.
This email is sent from the configured Gmail account. A failed email does not
undo the student registration; the registration page will say the email failed,
and the server log will contain the mail error.

1. Enable 2-Step Verification on the Gmail account used to send messages.
2. Create a Google App Password for this application. Use that App Password,
   not the Gmail account's normal password. App Passwords may not be available
   for some managed accounts or accounts without 2-Step Verification.
3. Start the system using .\start-local.ps1. Enter the sender Gmail address and
   App Password when prompted. The password is not saved in the project; start
   the script again and enter it again after restarting the web server.
4. Test with an email address you control by submitting a student registration.
   Check its inbox and spam folder. The account remains pending until staff
   approve it in the Students page.

GOOGLE MAPS LOCATION SEARCH (OPTIONAL API SETUP)
Competition locations use Google Maps for venue search and map selection.
1. In Google Cloud Console, create or select a project.
2. Enable Maps JavaScript API and Places API.
3. Create a browser API key. Restrict it to localhost:8000 and your deployed
   website domains, and to Maps JavaScript API / Places API.
4. Before starting PHP, set the key in the same PowerShell window:
     $env:TAEKWONDO_GOOGLE_MAPS_API_KEY = "your-google-maps-api-key"
5. Start the PHP server again so the environment variable is available.

When no key is configured, the location picker still shows Google Maps in an
embedded fallback, but place results and map pins require the API key.

GOOGLE SIGN-IN (OPTIONAL)
Google sign-in accepts consumer Google accounts; an education/school account is
not required. It signs in to an existing active account only when the verified
Google email matches that account's login username or linked student email.
Google registration creates a pending student account from the verified name
and email; staff approval is required before access is enabled. It cannot
create an admin or coach account.

1. In Google Cloud Console, create an OAuth client ID for a Web application.
   Configure the OAuth consent screen for an External audience. While the app is
   in testing, add the Google accounts that will test it as test users. To let
   any consumer account sign in publicly, publish the consent screen and
   complete any Google verification it requires.
2. Add the authorized redirect URI matching how you serve the app:
   http://localhost:8000/google_callback.php (built-in PHP server), or
   http://localhost/your-app/google_callback.php (XAMPP example).
   For a deployed site, use its exact HTTPS callback URL instead.
3. In Google Auth Platform, add the Gmail account(s) that will sign in under
   Audience > Test users while the app is in Testing mode.
4. Start PHP with .\start-local.ps1. Enter the OAuth client ID and client secret
   when prompted; the secret is hidden and is not saved in the project. Leave
   the client ID blank to disable Google sign-in while keeping password sign-in
   available. Rotate
   any OAuth client secret that was ever pasted into a project file or shared. The
   local redirect URI is configured as
   http://localhost:8000/google_callback.php.

For XAMPP Apache, add the following lines to
C:\xampp\apache\conf\extra\httpd-xampp.conf (adjust the path and redirect URI
for your installation). Replace the client values locally; do not share or
commit the client secret:
  SetEnv TAEKWONDO_GOOGLE_CLIENT_ID "your-client-id"
  SetEnv TAEKWONDO_GOOGLE_CLIENT_SECRET "your-client-secret"
  SetEnv TAEKWONDO_GOOGLE_REDIRECT_URI "http://localhost/your-app/google_callback.php"
Restart Apache after saving the file. The redirect URI in this configuration
must exactly match the URI registered in Google Cloud and the URL used to open
the app. If the project is served at the web root, use
"http://localhost/google_callback.php" instead.

Never put the client secret in browser code or commit it to the project. Google
sign-in requires PHP HTTPS stream support and a valid system date/time. Use an
HTTPS redirect URI outside localhost.

ACCOUNT ROLES AND STUDENT REGISTRATION
The unified Login.php page accepts a username, student email, or student ID.
After verification, staff are routed to admin_dashboard.php and students to
student_dashboard.php. Passwords are stored as hashes.

Students may register through register.php. Registration always creates a
student-role account with pending status; it cannot create an admin or coach.
The standard form collects a name, email, phone, optional emergency contact,
and password of more than 8 characters containing at least one letter and one
special symbol. Google registration uses the verified name and email; staff can
add the phone number during review. The standard registration form includes
password show/hide controls. The system generates a student ID. Staff review requests under
Students and approve them before the student can sign in. Pending profiles
are excluded from student counts, activity, and QR attendance.

Admins and coaches can manage the academy system. Both roles can create coach
accounts, manage staff accounts, edit student profiles, set student status to
active or inactive, record activities, run predictions, and download reports.
Only admins can create another administrator account.

Students have read-only access to their own profile and progress, academy
events, achievements, and belt grading. Students cannot edit account details,
change passwords, submit attendance, or access staff management pages.
Students may upload or replace only their own ID photo. Staff record student
attendance by scanning the student's ID QR or using the manual attendance form.
Permissions are enforced by the PHP pages as well as reflected in the navigation.

Admins and coaches can upload their own ID photo and upload photos for student
ID cards; students can upload only their own photo. Uploads are validated by
file content and size; photos appear with the student's QR code on their ID card.

Staff can add competition events and edit saved event names, dates, and
locations. The location field accepts manual text or a venue selected from the
OpenStreetMap search/map picker. Searches are sent to OpenStreetMap's public
Nominatim service; map tiles are credited to OpenStreetMap contributors. Use
the staff account to make event updates.

MODEL DATA WORKFLOW
1. Register students and approve their pending requests, or create active
   student profiles directly from the staff Students page.
   Each profile displays a QR code containing a random, unique student
   credential. The human-readable student code remains visible on the profile.
   Treat the QR as a private card: it is a static credential and can be copied
   if someone photographs or shares it.
2. In Attendance, the weekly training schedule is Thursday 7:30–9:00 pm,
   Saturday 11:00 am–1:30 pm, and Sunday 11:30 am–1:00 pm. Opening Attendance
   creates scheduled session dates for those days from 1 January 2021 through
   today. These are schedule entries only; they do not create student
   attendance. Record a student only when they were actually present. The
   attendance history and manual attendance form cover 1 January 2021 through
   today. Staff can open QR Attendance and use the laptop or phone camera to
   scan the student's private, static ID QR credential. This records Training,
   Competition, or Belt Grading attendance. Training
   requires a scheduled session for the current date. Attendance is recorded
   once per student, activity, and date. Students can view their attendance
   history but cannot submit or change attendance. The authenticated manual
   attendance form remains available as a fallback for staff.
3. Record dated achievements and belt grading results for students.
4. In Achievements, select General achievement or the appropriate competition
   result medal: Champion (Gold), First Runner-up (Silver), or Second Runner-up
   (Bronze). In Performance Prediction, save each coach assessment. The system
   stores a snapshot of the five feature values as of that assessment date,
   together with its coach-assigned Low/Medium/High outcome.
5. When the training-data minimums are met, generate predictions for all
   students. Each result shows the student's predicted level, forest vote
   support, and the five input values used at prediction time: attendance,
   competition participation, medal points, achievement count, and passed
   gradings. The result also records how many coach-labeled assessments trained
   the model. Vote support is not a calibrated probability or validated
   accuracy measure.

The attendance page displays live attendance together with imported training
history; imported history is read-only there. The Students page lists all active
profiles by default, including profiles created by the attendance importer.

The database starts without student, attendance, achievement, grading, or
assessment records. Importing the historical attendance workbook adds student
profiles and a separate attendance-history table; it does not create login
accounts. Scheduled training dates are created when the Attendance page is
opened; live attendance still has to be recorded by staff or a student
check-in. Only dated achievements and passed, dated belt gradings are included
in historical performance feature snapshots.

The authenticated PHP pages are the database-backed application. The
standalone HTML files are presentation prototypes. When opened as local files,
their PHP links route to localhost:8000; start the PHP server first. Prototype
form values are not saved. Use the PHP login flow for the working system.
student_management.php is a compatibility route to the current Students page.
database.py is a separate legacy prototype generator and is not used by this
application; use database.sql and config.php for the current MySQL system.
