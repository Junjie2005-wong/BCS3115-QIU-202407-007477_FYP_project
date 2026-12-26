from pathlib import Path
import zipfile, textwrap, shutil

project = Path("/mnt/data/taekwondo_mysql_system")
if project.exists():
    shutil.rmtree(project)
(project / "config").mkdir(parents=True)
(project / "api").mkdir()
(project / "assets").mkdir()

# Use the styling from the previously generated standalone prototype when available.
old_css = Path("/mnt/data/taekwondo_real_website/Taekwondo_Management_System.html")
if old_css.exists():
    full = old_css.read_text(encoding="utf-8")
    # Extract the inline CSS.
    import re
    m = re.search(r"<style>(.*?)</style>", full, re.S)
    css = m.group(1) if m else ""
else:
    css = ""

if not css:
    css = """
:root{--blue:#1f4e79;--purple:#7030a0;--green:#548235;--yellow:#bf9000;--red:#c00000;--bg:#f5f7fb;--text:#1f2937;--muted:#667085;--border:#d9e2f3}
*{box-sizing:border-box}body{margin:0;font-family:Arial,sans-serif;background:var(--bg);color:var(--text)}
.app{display:flex;min-height:100vh}.sidebar{width:230px;background:var(--blue);color:white;position:fixed;inset:0 auto 0 0;padding:24px 14px}.brand{font-weight:700;text-align:center;margin-bottom:28px}.nav{display:flex;flex-direction:column;gap:7px}.nav a{padding:12px 14px;border-radius:9px;color:#eef5ff}.nav a.active{background:var(--purple);font-weight:700}
.main{margin-left:230px;flex:1}.topbar{height:78px;background:#f8fafc;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;padding:0 28px}.topbar h1{margin:0;font-size:24px}.content{padding:28px}.container{max-width:1200px;margin:auto}.grid{display:grid;gap:18px}.grid-2{grid-template-columns:repeat(2,1fr)}.grid-3{grid-template-columns:repeat(3,1fr)}.grid-4{grid-template-columns:repeat(4,1fr)}
.card,.stat{background:#fff;border:1px solid var(--border);border-radius:12px;box-shadow:0 4px 14px rgba(31,78,121,.08);padding:20px}.stat .label{color:var(--muted);font-size:13px}.stat .value{font-size:28px;font-weight:700}.btn{border:0;border-radius:9px;padding:10px 15px;cursor:pointer;font-weight:700}.btn-primary{background:var(--purple);color:#fff}.btn-secondary{background:#d9eaf7;color:#1f2937}.btn-success{background:var(--green);color:#fff}.btn-warning{background:#fff2cc;color:#7a5b00}.form-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:14px}.field{display:flex;flex-direction:column;gap:6px}.full{grid-column:1/-1}input,select,textarea{padding:10px;border:1px solid #cfd8e3;border-radius:8px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:11px;border-bottom:1px solid #edf1f6;font-size:13px}.table-wrap{overflow:auto;border:1px solid var(--border);border-radius:10px}.badge{display:inline-block;padding:4px 8px;border-radius:99px;font-size:12px;font-weight:700}.green{background:#e2f0d9;color:#35601f}.yellow{background:#fff2cc;color:#7a5b00}.red{background:#fde9e7;color:#a30000}.purple{background:#eadcf8;color:#5b2480}.notice{padding:12px;border-radius:9px;margin-top:10px}.ok{background:#e2f0d9;border:1px solid #bad9aa}.error{background:#fde9e7;border:1px solid #efb2ac;color:#a30000}
@media(max-width:900px){.sidebar{width:190px}.main{margin-left:190px}.grid-4,.grid-3,.grid-2,.form-grid{grid-template-columns:1fr}}
"""
    
# Database configuration
db_php = r'''<?php
declare(strict_types=1);

$host = '127.0.0.1';
$db   = 'taekwondo_management_system';
$user = 'root';
$pass = ''; // XAMPP default
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    http_response_code(500);
    die("Database connection failed. Check XAMPP MySQL and config/database.php.");
}
?>
'''

# SQL schema; only anonymised demo data.
sql = r'''CREATE DATABASE IF NOT EXISTS taekwondo_management_system
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE taekwondo_management_system;

CREATE TABLE IF NOT EXISTS users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('Administrator','Coach') NOT NULL DEFAULT 'Coach',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS students (
    student_id INT AUTO_INCREMENT PRIMARY KEY,
    student_code VARCHAR(30) NOT NULL UNIQUE,
    display_name VARCHAR(120) NULL,
    belt_level VARCHAR(40) NULL,
    qr_token VARCHAR(120) NOT NULL UNIQUE,
    status ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS attendance (
    attendance_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    activity_type ENUM('Training','Competition','Belt Grading') NOT NULL DEFAULT 'Training',
    attendance_date DATE NOT NULL,
    attendance_time TIME NOT NULL,
    status ENUM('Present','Duplicate','Invalid') NOT NULL DEFAULT 'Present',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_attendance (student_id, activity_type, attendance_date),
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS competitions (
    competition_id INT AUTO_INCREMENT PRIMARY KEY,
    competition_name VARCHAR(150) NOT NULL,
    competition_date DATE NULL,
    location VARCHAR(150) NULL,
    category VARCHAR(80) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS competition_results (
    result_id INT AUTO_INCREMENT PRIMARY KEY,
    competition_id INT NOT NULL,
    student_id INT NOT NULL,
    result VARCHAR(80) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (competition_id) REFERENCES competitions(competition_id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS achievements (
    achievement_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    achievement_title VARCHAR(150) NOT NULL,
    category VARCHAR(80) NULL,
    achievement_date DATE NULL,
    description TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS belt_grading (
    grading_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    previous_belt VARCHAR(40) NULL,
    new_belt VARCHAR(40) NULL,
    grading_date DATE NULL,
    result ENUM('Pass','Fail','Pending') NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS performance_predictions (
    prediction_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    attendance_rate DECIMAL(5,2) NULL,
    competition_count INT NULL,
    achievement_count INT NULL,
    belt_progression VARCHAR(80) NULL,
    predicted_level ENUM('Low','Medium','High') NULL,
    generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
);

-- Demo login:
INSERT INTO users (username, password_hash, role)
SELECT 'admin', SHA2('admin123',256), 'Administrator'
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username='admin');

-- Anonymised demo students
INSERT INTO students (student_code, display_name, belt_level, qr_token)
SELECT 'STU-001', 'Demo Student 001', 'Yellow', 'QR-STU-001'
WHERE NOT EXISTS (SELECT 1 FROM students WHERE student_code='STU-001');

INSERT INTO students (student_code, display_name, belt_level, qr_token)
SELECT 'STU-002', 'Demo Student 002', 'Green', 'QR-STU-002'
WHERE NOT EXISTS (SELECT 1 FROM students WHERE student_code='STU-002');

INSERT INTO students (student_code, display_name, belt_level, qr_token)
SELECT 'STU-003', 'Demo Student 003', 'Blue', 'QR-STU-003'
WHERE NOT EXISTS (SELECT 1 FROM students WHERE student_code='STU-003');
'''

def api_php(content):
    return """<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
require_once __DIR__ . '/../config/database.php';

function json_input(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}

""" + content

dashboard_api = api_php(r'''
$students = (int)$pdo->query("SELECT COUNT(*) FROM students WHERE status='Active'")->fetchColumn();
$todayAttendance = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE() AND status='Present'")->fetchColumn();
$competitions = (int)$pdo->query("SELECT COUNT(*) FROM competitions")->fetchColumn();
$predictions = (int)$pdo->query("SELECT COUNT(*) FROM performance_predictions")->fetchColumn();

echo json_encode([
  'success' => true,
  'students' => $students,
  'today_attendance' => $todayAttendance,
  'competitions' => $competitions,
  'predictions' => $predictions
]);
''')

students_api = api_php(r'''
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query("SELECT student_id, student_code, display_name, belt_level, status, qr_token FROM students ORDER BY student_id DESC");
    echo json_encode(['success'=>true,'data'=>$stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_input();
    $code = trim((string)($data['student_code'] ?? ''));
    $name = trim((string)($data['display_name'] ?? ''));
    $belt = trim((string)($data['belt_level'] ?? ''));
    $qr   = trim((string)($data['qr_token'] ?? ''));

    if ($code === '' || $qr === '') {
        http_response_code(422);
        echo json_encode(['success'=>false,'message'=>'student_code and qr_token are required']);
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO students (student_code, display_name, belt_level, qr_token) VALUES (?, ?, ?, ?)");
    $stmt->execute([$code, $name ?: null, $belt ?: null, $qr]);
    echo json_encode(['success'=>true,'message'=>'Student created','id'=>$pdo->lastInsertId()]);
    exit;
}

http_response_code(405);
echo json_encode(['success'=>false,'message'=>'Method not allowed']);
''')

attendance_api = api_php(r'''
$data = json_input();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success'=>false,'message'=>'POST required']);
    exit;
}

$qr = trim((string)($data['qr_token'] ?? ''));
$activity = trim((string)($data['activity_type'] ?? 'Training'));
$activity = in_array($activity, ['Training','Competition','Belt Grading'], true) ? $activity : 'Training';

$stmt = $pdo->prepare("SELECT student_id, student_code, display_name, belt_level FROM students WHERE qr_token=? AND status='Active'");
$stmt->execute([$qr]);
$student = $stmt->fetch();

if (!$student) {
    http_response_code(404);
    echo json_encode(['success'=>false,'message'=>'Invalid QR Code']);
    exit;
}

$check = $pdo->prepare("SELECT attendance_id FROM attendance WHERE student_id=? AND activity_type=? AND attendance_date=CURDATE()");
$check->execute([$student['student_id'], $activity]);

if ($check->fetch()) {
    echo json_encode([
      'success'=>false,
      'duplicate'=>true,
      'message'=>'Attendance already recorded for this activity today',
      'student'=>$student
    ]);
    exit;
}

$insert = $pdo->prepare("INSERT INTO attendance (student_id, activity_type, attendance_date, attendance_time, status) VALUES (?, ?, CURDATE(), CURTIME(), 'Present')");
$insert->execute([$student['student_id'], $activity]);

echo json_encode([
  'success'=>true,
  'message'=>'Attendance recorded successfully',
  'student'=>$student
]);
''')

competitions_api = api_php(r'''
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query("SELECT competition_id, competition_name, competition_date, location, category FROM competitions ORDER BY competition_date DESC, competition_id DESC");
    echo json_encode(['success'=>true,'data'=>$stmt->fetchAll()]);
    exit;
}

$data = json_input();
$name = trim((string)($data['competition_name'] ?? ''));
$date = trim((string)($data['competition_date'] ?? ''));
$location = trim((string)($data['location'] ?? ''));
$category = trim((string)($data['category'] ?? ''));

if ($name === '') {
    http_response_code(422);
    echo json_encode(['success'=>false,'message'=>'Competition name is required']);
    exit;
}

$stmt = $pdo->prepare("INSERT INTO competitions (competition_name, competition_date, location, category) VALUES (?, NULLIF(?, ''), NULLIF(?, ''), NULLIF(?, ''))");
$stmt->execute([$name, $date, $location, $category]);
echo json_encode(['success'=>true,'id'=>$pdo->lastInsertId()]);
''')

achievements_api = api_php(r'''
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query("SELECT a.achievement_id, s.student_code, a.achievement_title, a.category, a.achievement_date, a.description
                         FROM achievements a JOIN students s ON s.student_id=a.student_id
                         ORDER BY a.achievement_date DESC, a.achievement_id DESC");
    echo json_encode(['success'=>true,'data'=>$stmt->fetchAll()]);
    exit;
}

$data = json_input();
$studentCode = trim((string)($data['student_code'] ?? ''));
$title = trim((string)($data['achievement_title'] ?? ''));
$category = trim((string)($data['category'] ?? ''));
$date = trim((string)($data['achievement_date'] ?? ''));
$description = trim((string)($data['description'] ?? ''));

$stmt = $pdo->prepare("SELECT student_id FROM students WHERE student_code=?");
$stmt->execute([$studentCode]);
$studentId = $stmt->fetchColumn();

if (!$studentId || $title === '') {
    http_response_code(422);
    echo json_encode(['success'=>false,'message'=>'Valid student_code and achievement_title are required']);
    exit;
}

$insert = $pdo->prepare("INSERT INTO achievements (student_id, achievement_title, category, achievement_date, description) VALUES (?, ?, NULLIF(?, ''), NULLIF(?, ''), NULLIF(?, ''))");
$insert->execute([$studentId, $title, $category, $date, $description]);
echo json_encode(['success'=>true,'id'=>$pdo->lastInsertId()]);
''')

belt_api = api_php(r'''
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query("SELECT b.grading_id, s.student_code, b.previous_belt, b.new_belt, b.grading_date, b.result
                         FROM belt_grading b JOIN students s ON s.student_id=b.student_id
                         ORDER BY b.grading_date DESC, b.grading_id DESC");
    echo json_encode(['success'=>true,'data'=>$stmt->fetchAll()]);
    exit;
}

$data = json_input();
$studentCode = trim((string)($data['student_code'] ?? ''));
$previous = trim((string)($data['previous_belt'] ?? ''));
$newBelt = trim((string)($data['new_belt'] ?? ''));
$date = trim((string)($data['grading_date'] ?? ''));
$result = trim((string)($data['result'] ?? 'Pending'));

if (!in_array($result, ['Pass','Fail','Pending'], true)) $result = 'Pending';

$stmt = $pdo->prepare("SELECT student_id FROM students WHERE student_code=?");
$stmt->execute([$studentCode]);
$studentId = $stmt->fetchColumn();

if (!$studentId) {
    http_response_code(422);
    echo json_encode(['success'=>false,'message'=>'Student not found']);
    exit;
}

$insert = $pdo->prepare("INSERT INTO belt_grading (student_id, previous_belt, new_belt, grading_date, result) VALUES (?, NULLIF(?, ''), NULLIF(?, ''), NULLIF(?, ''), ?)");
$insert->execute([$studentId, $previous, $newBelt, $date, $result]);

if ($result === 'Pass' && $newBelt !== '') {
    $update = $pdo->prepare("UPDATE students SET belt_level=? WHERE student_id=?");
    $update->execute([$newBelt, $studentId]);
}

echo json_encode(['success'=>true,'id'=>$pdo->lastInsertId()]);
''')

reports_api = api_php(r'''
$type = trim((string)($_GET['type'] ?? 'attendance'));

if ($type === 'attendance') {
    $sql = "SELECT COUNT(*) AS total_records,
                   COUNT(DISTINCT student_id) AS students,
                   ROUND(100 * SUM(status='Present') / NULLIF(COUNT(*),0),2) AS attendance_rate
            FROM attendance";
    $summary = $pdo->query($sql)->fetch();
    echo json_encode(['success'=>true,'type'=>'attendance','summary'=>$summary]);
    exit;
}

if ($type === 'competition') {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM competitions")->fetchColumn();
    echo json_encode(['success'=>true,'type'=>'competition','summary'=>['competitions'=>$count]]);
    exit;
}

if ($type === 'achievement') {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM achievements")->fetchColumn();
    echo json_encode(['success'=>true,'type'=>'achievement','summary'=>['achievements'=>$count]]);
    exit;
}

if ($type === 'performance') {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM performance_predictions")->fetchColumn();
    echo json_encode(['success'=>true,'type'=>'performance','summary'=>['predictions'=>$count]]);
    exit;
}

http_response_code(400);
echo json_encode(['success'=>false,'message'=>'Unknown report type']);
''')

for name, content in {
    "database.php": db_php
}.items():
    (project / "config" / name).write_text(content, encoding="utf-8")

for name, content in {
    "dashboard.php": dashboard_api,
    "students.php": students_api,
    "attendance.php": attendance_api,
    "competitions.php": competitions_api,
    "achievements.php": achievements_api,
    "belt_grading.php": belt_api,
    "reports.php": reports_api,
}.items():
    (project / "api" / name).write_text(content, encoding="utf-8")

(project / "database.sql").write_text(sql, encoding="utf-8")
(project / "assets" / "styles.css").write_text(css, encoding="utf-8")

# PHP front-end. It is intentionally a single-page dashboard with API calls.
index_php = r'''<?php
// Front-end entry point. Database access is performed through /api/*.php using PDO.
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Performance Prediction-Based Taekwondo Student Management System</title>
<link rel="stylesheet" href="assets/styles.css">
</head>
<body data-page="dashboard">
<div class="app">
  <aside class="sidebar">
    <div class="brand">TAEKWONDO<br>MANAGEMENT</div>
    <nav class="nav">
      <a href="#dashboard" data-page="dashboard">Dashboard</a>
      <a href="#qr" data-page="qr">QR Attendance</a>
      <a href="#competition" data-page="competition">Competitions</a>
      <a href="#achievement" data-page="achievement">Achievements</a>
      <a href="#belt" data-page="belt">Belt Grading</a>
      <a href="#prediction" data-page="prediction">Performance Prediction</a>
      <a href="#reports" data-page="reports">Reports</a>
    </nav>
  </aside>

  <main class="main">
    <header class="topbar">
      <h1 id="pageTitle">Dashboard</h1>
      <div>Administrator / Coach</div>
    </header>

    <section class="content">
      <div class="container" id="pageContent"></div>
    </section>
  </main>
</div>

<script>
const api = (path, options={}) =>
  fetch(path, options).then(async r => {
    const data = await r.json().catch(() => ({success:false,message:'Invalid server response'}));
    if (!r.ok) throw new Error(data.message || 'Request failed');
    return data;
  });

const templates = {
dashboard: `
<div class="grid grid-4">
  <div class="stat"><div class="label">Total Students</div><div class="value" id="kStudents">...</div></div>
  <div class="stat"><div class="label">Today's Attendance</div><div class="value" id="kAttendance">...</div></div>
  <div class="stat"><div class="label">Competitions</div><div class="value" id="kCompetitions">...</div></div>
  <div class="stat"><div class="label">Predictions</div><div class="value" id="kPredictions">...</div></div>
</div>
<div class="card" style="margin-top:18px">
  <h2>MySQL Connection Test</h2>
  <p id="dbStatus" class="notice">Testing database connection...</p>
  <button class="btn btn-secondary" onclick="loadDashboard()">Refresh</button>
</div>
<div class="grid grid-3" style="margin-top:18px">
  <a class="stat" href="#qr"><div class="label">Authentication</div><div class="value" style="font-size:20px">QR Attendance</div></a>
  <a class="stat" href="#prediction"><div class="label">AI Module</div><div class="value" style="font-size:20px">Prediction</div></a>
  <a class="stat" href="#reports"><div class="label">Output</div><div class="value" style="font-size:20px">Reports</div></a>
</div>`,

qr: `
<div class="grid grid-2">
  <div class="card">
    <h2>QR Code Attendance</h2>
    <div class="field"><label>Activity Type</label>
      <select id="activityType"><option>Training</option><option>Competition</option><option>Belt Grading</option></select>
    </div>
    <div class="field" style="margin-top:12px"><label>QR Token</label>
      <input id="qrToken" placeholder="Example: QR-STU-001">
    </div>
    <button class="btn btn-primary" style="margin-top:14px" onclick="recordAttendance()">Record Attendance</button>
    <div id="qrMessage"></div>
  </div>
  <div class="card">
    <h2>How it works</h2>
    <p class="muted">The browser sends the scanned QR token to PHP. PHP validates the token in MySQL, prevents duplicate attendance for the same student/activity/date, and records the attendance.</p>
    <div class="notice ok">Database table: attendance</div>
  </div>
</div>
<div class="card" style="margin-top:18px">
  <h2>Students / QR Tokens</h2>
  <div class="table-wrap"><table id="studentTable"><thead><tr><th>Student</th><th>Belt</th><th>QR Token</th><th>Status</th></tr></thead><tbody></tbody></table></div>
</div>`,

competition: `
<div class="grid grid-2">
  <div class="card">
    <h2>Add Competition</h2>
    <div class="form-grid">
      <div class="field full"><label>Competition Name</label><input id="compName"></div>
      <div class="field"><label>Date</label><input type="date" id="compDate"></div>
      <div class="field"><label>Location</label><input id="compLocation"></div>
      <div class="field full"><label>Category</label><input id="compCategory" placeholder="Sparring / Poomsae"></div>
    </div>
    <button class="btn btn-primary" style="margin-top:14px" onclick="saveCompetition()">Save Competition</button>
    <div id="compMessage"></div>
  </div>
  <div class="card">
    <h2>Competition Records</h2>
    <div class="table-wrap"><table id="competitionTable"><thead><tr><th>Name</th><th>Date</th><th>Location</th><th>Category</th></tr></thead><tbody></tbody></table></div>
  </div>
</div>`,

achievement: 
<div class="grid grid-2">
  <div class="card">
    <h2>Add Achievement</h2>
    <div class="form-grid">
      <div class="field"><label>Student ID</label><input id="achStudent" placeholder="STU-001"></div>
      <div class="field"><label>Date</label><input type="date" id="achDate"></div>
      <div class="field full"><label>Achievement Title</label><input id="achTitle"></div>
      <div class="field full"><label>Category</label><input id="achCategory" placeholder="Competition / Training / Other"></div>
      <div class="field full"><label>Description</label><textarea id="achDescription"></textarea></div>
    </div>
    <button class="btn btn-primary" style="margin-top:14px" onclick="saveAchievement()">Save Achievement</button>
    <div id="achMessage"></div>
  </div>
  <div class="card">
    <h2>Achievement Records</h2>
    <div class="table-wrap"><table id="achievementTable"><thead><tr><th>Student</th><th>Achievement</th><th>Date</th><th>Category</th></tr></thead><tbody></tbody></table></div>
  </div>
</div>`,

belt: `
<div class="grid grid-2">
  <div class="card">
    <h2>Belt Grading Assessment</h2>
    <div class="form-grid">
      <div class="field"><label>Student ID</label><input id="beltStudent" placeholder="STU-001"></div>
      <div class="field"><label>Date</label><input type="date" id="beltDate"></div>
      <div class="field"><label>Previous Belt</label><input id="previousBelt"></div>
      <div class="field"><label>New Belt</label><input id="newBelt"></div>
      <div class="field full"><label>Result</label>
        <select id="beltResult"><option>Pending</option><option>Pass</option><option>Fail</option></select>
      </div>
    </div>
    <button class="btn btn-success" style="margin-top:14px" onclick="saveBelt()">Save Grading Result</button>
    <div id="beltMessage"></div>
  </div>
  <div class="card">
    <h2>Belt Progression History</h2>
    <div class="table-wrap"><table id="beltTable"><thead><tr><th>Student</th><th>Previous</th><th>New</th><th>Date</th><th>Result</th></tr></thead><tbody></tbody></table></div>
  </div>
</div>`,

prediction: `
<div class="card">
  <h2>Performance Prediction</h2>
  <p class="muted">This page is prepared for the Random Forest module. The current demo stores verified student data in MySQL. The trained Python model can be connected to this page through a PHP/Python API in the next step.</p>
  <div class="notice ok">No private information is required as a model feature.</div>
</div>
<div class="card" style="margin-top:18px">
  <h2>Prediction History</h2>
  <div id="predictionNote">Connect the trained Random Forest model to populate this table.</div>
</div>`,

reports: `
<div class="card">
  <h2>Report Generation</h2>
  <div class="form-grid">
    <div class="field"><label>Report Type</label>
      <select id="reportType">
        <option value="attendance">Attendance Report</option>
        <option value="competition">Competition Report</option>
        <option value="achievement">Achievement Report</option>
        <option value="performance">Performance Report</option>
      </select>
    </div>
  </div>
  <button class="btn btn-primary" style="margin-top:14px" onclick="loadReport()">Generate Summary</button>
  <div id="reportMessage"></div>
</div>
<div class="card" style="margin-top:18px">
  <h2>Report Summary</h2>
  <div id="reportSummary">No report generated.</div>
</div>`
};

function page() {
  const key = location.hash.replace('#','') || 'dashboard';
  return templates[key] ? key : 'dashboard';
}

async function render() {
  const key = page();
  document.getElementById('pageTitle').textContent = {
    dashboard:'Dashboard', qr:'QR Code Attendance', competition:'Competition Management',
    achievement:'Achievement Management', belt:'Belt Grading Management',
    prediction:'Performance Prediction', reports:'Report Generation'
  }[key];

  document.getElementById('pageContent').innerHTML = templates[key];

  document.querySelectorAll('.nav a').forEach(a =>
    a.classList.toggle('active', a.dataset.page === key)
  );

  if (key === 'dashboard') loadDashboard();
  if (key === 'qr') loadStudents();
  if (key === 'competition') loadCompetitions();
  if (key === 'achievement') loadAchievements();
  if (key === 'belt') loadBelts();
}

async function loadDashboard() {
  try {
    const d = await api('api/dashboard.php');
    document.getElementById('kStudents').textContent = d.students;
    document.getElementById('kAttendance').textContent = d.today_attendance;
    document.getElementById('kCompetitions').textContent = d.competitions;
    document.getElementById('kPredictions').textContent = d.predictions;
    document.getElementById('dbStatus').className = 'notice ok';
    document.getElementById('dbStatus').textContent = 'MySQL connection is working.';
  } catch (e) {
    document.getElementById('dbStatus').className = 'notice error';
    document.getElementById('dbStatus').textContent = e.message;
  }
}

async function loadStudents() {
  const d = await api('api/students.php');
  const body = document.querySelector('#studentTable tbody');
  body.innerHTML = d.data.map(s => `<tr>
    <td>${s.student_code}</td><td>${s.belt_level || '-'}</td><td>${s.qr_token}</td>
    <td><span class="badge green">${s.status}</span></td>
  </tr>`).join('');
}

async function recordAttendance() {
  const msg = document.getElementById('qrMessage');
  try {
    const d = await api('api/attendance.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        qr_token:document.getElementById('qrToken').value,
        activity_type:document.getElementById('activityType').value
      })
    });
    msg.innerHTML = `<div class="notice ok">${d.message} — ${d.student.student_code}</div>`;
    loadStudents();
  } catch(e) {
    msg.innerHTML = `<div class="notice error">${e.message}</div>`;
  }
}

async function loadCompetitions() {
  const d = await api('api/competitions.php');
  document.querySelector('#competitionTable tbody').innerHTML = d.data.map(c => `<tr>
    <td>${c.competition_name}</td><td>${c.competition_date || '-'}</td>
    <td>${c.location || '-'}</td><td>${c.category || '-'}</td>
  </tr>`).join('');
}

async function saveCompetition() {
  const msg = document.getElementById('compMessage');
  try {
    const d = await api('api/competitions.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        competition_name:document.getElementById('compName').value,
        competition_date:document.getElementById('compDate').value,
        location:document.getElementById('compLocation').value,
        category:document.getElementById('compCategory').value
      })
    });
    msg.innerHTML = `<div class="notice ok">Competition saved.</div>`;
    loadCompetitions();
  } catch(e) {
    msg.innerHTML = `<div class="notice error">${e.message}</div>`;
  }
}

async function loadAchievements() {
  const d = await api('api/achievements.php');
  document.querySelector('#achievementTable tbody').innerHTML = d.data.map(a => `<tr>
    <td>${a.student_code}</td><td>${a.achievement_title}</td>
    <td>${a.achievement_date || '-'}</td><td>${a.category || '-'}</td>
  </tr>`).join('');
}

async function saveAchievement() {
  const msg = document.getElementById('achMessage');
  try {
    await api('api/achievements.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        student_code:document.getElementById('achStudent').value,
        achievement_title:document.getElementById('achTitle').value,
        achievement_date:document.getElementById('achDate').value,
        category:document.getElementById('achCategory').value,
        description:document.getElementById('achDescription').value
      })
    });
    msg.innerHTML = `<div class="notice ok">Achievement saved.</div>`;
    loadAchievements();
  } catch(e) {
    msg.innerHTML = `<div class="notice error">${e.message}</div>`;
  }
}

async function loadBelts() {
  const d = await api('api/belt_grading.php');
  document.querySelector('#beltTable tbody').innerHTML = d.data.map(b => `<tr>
    <td>${b.student_code}</td><td>${b.previous_belt || '-'}</td>
    <td>${b.new_belt || '-'}</td><td>${b.grading_date || '-'}</td><td>${b.result}</td>
  </tr>`).join('');
}

async function saveBelt() {
  const msg = document.getElementById('beltMessage');
  try {
    await api('api/belt_grading.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body:JSON.stringify({
        student_code:document.getElementById('beltStudent').value,
        previous_belt:document.getElementById('previousBelt').value,
        new_belt:document.getElementById('newBelt').value,
        grading_date:document.getElementById('beltDate').value,
        result:document.getElementById('beltResult').value
      })
    });
    msg.innerHTML = `<div class="notice ok">Grading result saved.</div>`;
    loadBelts();
  } catch(e) {
    msg.innerHTML = `<div class="notice error">${e.message}</div>`;
  }
}

async function loadReport() {
  const type = document.getElementById('reportType').value;
  const box = document.getElementById('reportSummary');
  const msg = document.getElementById('reportMessage');
  try {
    const d = await api('api/reports.php?type=' + encodeURIComponent(type));
    box.innerHTML = '<pre style="white-space:pre-wrap">' +
      JSON.stringify(d.summary, null, 2) + '</pre>';
    msg.innerHTML = '<div class="notice ok">Report summary loaded from MySQL.</div>';
  } catch(e) {
    msg.innerHTML = `<div class="notice error">${e.message}</div>`;
  }
}

window.addEventListener('hashchange', render);
render();
</script>
</body>
</html>
'''
(project / "index.php").write_text(index_php, encoding="utf-8")

readme = r'''PERFORMANCE PREDICTION-BASED TAEKWONDO STUDENT MANAGEMENT SYSTEM
PHP + MySQL starter project for XAMPP

REQUIREMENTS
- XAMPP
- Apache
- MySQL
- PHP 8.x or newer recommended

INSTALLATION
1. Copy this folder into:
   C:\xampp\htdocs\taekwondo_management_system

2. Start Apache and MySQL in XAMPP.

3. Open phpMyAdmin:
   http://localhost/phpmyadmin/

4. Import:
   database.sql

5. Open:
   http://localhost/taekwondo_management_system/

DATABASE SETTINGS
Edit:
   config/database.php

Default XAMPP settings:
   host = 127.0.0.1
   database = taekwondo_management_system
   username = root
   password = blank

DEMO LOGIN RECORD
Username: admin
Password: admin123

IMPORTANT
This starter system uses anonymised demo student identifiers only.
Do not import IC numbers, contact numbers, dates of birth, or other private
information into this project.

CURRENTLY CONNECTED MODULES
- Dashboard -> MySQL counts
- QR Attendance -> MySQL attendance validation and duplicate checking
- Competition Management -> MySQL competitions
- Achievement Management -> MySQL achievements
- Belt Grading -> MySQL belt records and belt update
- Reports -> MySQL summary queries

PERFORMANCE PREDICTION
The front-end placeholder is ready, but the Random Forest Python model
still needs to be connected through a Python API/service after the final
verified dataset and target labels are established.
'''
(project / "README.txt").write_text(readme, encoding="utf-8")

zip_path = Path("/mnt/data/taekwondo_mysql_system_xampp.zip")
with zipfile.ZipFile(zip_path, "w", zipfile.ZIP_DEFLATED) as z:
    for f in project.rglob("*"):
        if f.is_file():
            z.write(f, arcname=f.relative_to(project))

print(f"Project created: {zip_path}")
print("Main files:", "index.php, database.sql, config/database.php, api/*.php, assets/styles.css")
