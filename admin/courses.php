<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$msg = "";
$err = "";

$allowedYears = ["1st Year", "2nd Year", "3rd Year", "4th Year"];
$allowedSems  = ["1st Semester", "2nd Semester"];

$depts = [];
$qD = $conn->query("SELECT id, name, code FROM departments ORDER BY name ASC");
if ($qD) {
    while ($r = $qD->fetch_assoc()) {
        $depts[] = $r;
    }
}

$lecturers = [];
$qL = $conn->query("
    SELECT u.id, u.full_name, u.student_id_no, d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE LOWER(TRIM(u.role)) = 'lecturer' AND LOWER(TRIM(u.status)) = 'active'
    ORDER BY u.full_name ASC
");
if ($qL) {
    while ($r = $qL->fetch_assoc()) {
        $lecturers[] = $r;
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = (string)($_POST["action"] ?? "");

    if ($action === "create_course") {
        $deptId   = (int)($_POST["department_id"] ?? 0);
        $lecRaw   = (int)($_POST["lecturer_id"] ?? 0);
        $lecId    = $lecRaw > 0 ? $lecRaw : null;
        $code     = strtoupper(trim((string)($_POST["code"] ?? "")));
        $title    = trim((string)($_POST["title"] ?? ""));
        $credits  = (int)($_POST["credit_hours"] ?? 3);
        $yearLvl  = trim((string)($_POST["year_level"] ?? "1st Year"));
        $semester = trim((string)($_POST["semester"] ?? "1st Semester"));

        if ($deptId <= 0) {
            $err = "Please select a valid department.";
        } elseif ($code === "" || !preg_match("/^[A-Z0-9-]{2,30}$/", $code)) {
            $err = "Course code is required (2-30 chars: A-Z, 0-9, or -).";
        } elseif ($title === "" || mb_strlen($title) < 2 || mb_strlen($title) > 150) {
            $err = "Course title must be between 2 and 150 characters.";
        } elseif ($credits < 1 || $credits > 10) {
            $err = "Credit hours must be between 1 and 10.";
        } elseif (!in_array($yearLvl, $allowedYears, true) || !in_array($semester, $allowedSems, true)) {
            $err = "Invalid year level or semester.";
        } else {
            $st = $conn->prepare("
                INSERT INTO courses (department_id, lecturer_id, code, title, credit_hours, year_level, semester)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            if ($st) {
                $st->bind_param("iississ", $deptId, $lecId, $code, $title, $credits, $yearLvl, $semester);
                try {
                    if ($st->execute()) {
                        $msg = "Course '{$code} - {$title}' added successfully.";
                    } else {
                        $err = "Failed to create course: " . $st->error;
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = ((int)$ex->getCode() === 1062) ? "A course with that code already exists." : ("Database error: " . $ex->getMessage());
                }
                $st->close();
            }
        }
    } elseif ($action === "update_course") {
        $courseId = (int)($_POST["id"] ?? 0);
        $deptId   = (int)($_POST["department_id"] ?? 0);
        $lecRaw   = (int)($_POST["lecturer_id"] ?? 0);
        $lecId    = $lecRaw > 0 ? $lecRaw : null;
        $code     = strtoupper(trim((string)($_POST["code"] ?? "")));
        $title    = trim((string)($_POST["title"] ?? ""));
        $credits  = (int)($_POST["credit_hours"] ?? 3);
        $yearLvl  = trim((string)($_POST["year_level"] ?? "1st Year"));
        $semester = trim((string)($_POST["semester"] ?? "1st Semester"));

        if ($courseId <= 0 || $deptId <= 0) {
            $err = "Invalid course or department selection.";
        } elseif ($code === "" || !preg_match("/^[A-Z0-9-]{2,30}$/", $code)) {
            $err = "Course code must be 2-30 chars (A-Z, 0-9, or -).";
        } elseif ($title === "" || mb_strlen($title) < 2 || mb_strlen($title) > 150) {
            $err = "Course title must be between 2 and 150 characters.";
        } elseif ($credits < 1 || $credits > 10) {
            $err = "Credit hours must be between 1 and 10.";
        } elseif (!in_array($yearLvl, $allowedYears, true) || !in_array($semester, $allowedSems, true)) {
            $err = "Invalid year level or semester.";
        } else {
            $st = $conn->prepare("
                UPDATE courses
                SET department_id = ?, lecturer_id = ?, code = ?, title = ?, credit_hours = ?, year_level = ?, semester = ?
                WHERE id = ?
            ");
            if ($st) {
                $st->bind_param("iississi", $deptId, $lecId, $code, $title, $credits, $yearLvl, $semester, $courseId);
                try {
                    if ($st->execute()) {
                        $msg = "Course updated successfully.";
                    } else {
                        $err = "Update failed: " . $st->error;
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = ((int)$ex->getCode() === 1062) ? "Course code already used by another course." : ("Database error: " . $ex->getMessage());
                }
                $st->close();
            }
        }
    } elseif ($action === "delete_course") {
        $courseId = (int)($_POST["id"] ?? 0);
        if ($courseId <= 0) {
            $err = "Invalid course ID.";
        } else {
            $st = $conn->prepare("DELETE FROM courses WHERE id = ?");
            if ($st) {
                $st->bind_param("i", $courseId);
                try {
                    if ($st->execute() && $st->affected_rows > 0) {
                        $msg = "Course deleted.";
                    } else {
                        $err = "Could not delete course.";
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = "Cannot delete course because student registrations exist.";
                }
                $st->close();
            }
        }
    }
}

$editCourse = null;
if (isset($_GET["edit"])) {
    $editId = (int)$_GET["edit"];
    if ($editId > 0) {
        $stE = $conn->prepare("SELECT * FROM courses WHERE id = ? LIMIT 1");
        if ($stE) {
            $stE->bind_param("i", $editId);
            $stE->execute();
            $resE = $stE->get_result();
            $editCourse = $resE ? $resE->fetch_assoc() : null;
            $stE->close();
        }
    }
}

$courses = [];
$qC = $conn->query("
    SELECT c.*, d.name AS dept_name, u.full_name AS lecturer_name,
           (SELECT COUNT(*) FROM registrations r WHERE r.course_id = c.id) AS reg_cnt
    FROM courses c
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN users u ON u.id = c.lecturer_id
    ORDER BY c.id DESC
");
if ($qC) {
    while ($r = $qC->fetch_assoc()) {
        $courses[] = $r;
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "A"), 0, 1));
$formData  = $editCourse ?: [
    "id" => "",
    "department_id" => 0,
    "lecturer_id" => 0,
    "code" => "",
    "title" => "",
    "credit_hours" => 3,
    "year_level" => "1st Year",
    "semester" => "1st Semester",
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Courses — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-soft: #ecfdf5;
      --mp-slate-900: #0f172a;
      --mp-border: #cbd5e1;
      --mp-bg: #f1f5f9;
    }
    body { background: var(--mp-bg); color: var(--mp-slate-900); }
    .mp-crs-stack {
      display: flex;
      flex-direction: column;
      gap: 14px;
      align-items: stretch;
    }
    .mp-crs-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 14px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-crs-card.c-purple { border-left-color: #7c3aed; }
    .mp-form-col {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-crs-field {
      display: flex;
      flex-direction: column;
      gap: 4px;
      margin-bottom: 4px;
    }
    .mp-crs-field label { font-size: 13px; font-weight: 700; color: #1e293b; }
    .mp-crs-field input,
    .mp-crs-field select {
      width: 100%;
      max-width: 100%;
      padding: 9px 12px;
      border: 1px solid var(--mp-border);
      border-radius: 8px;
      font-size: 14px;
      color: #0f172a;
      background: #f8fafc;
      box-sizing: border-box;
    }
    .mp-crs-field input:focus,
    .mp-crs-field select:focus {
      outline: none;
      border-color: var(--mp-emerald);
      box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.14);
    }
    .mp-crs-field.is-invalid input,
    .mp-crs-field.is-invalid select { border-color: #dc2626; background: #fef2f2; }
    .mp-crs-err { font-size: 12px; color: #b91c1c; font-weight: 600; min-height: 12px; }
    .mp-code-pill {
      display: inline-block;
      padding: 3px 10px;
      border-radius: 999px;
      background: var(--mp-emerald-soft);
      color: var(--mp-emerald-dark);
      border: 1px solid #86efac;
      font-weight: 800;
      font-size: 11px;
    }
    .mp-cr-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 8px;
      background: #e0f2fe;
      color: #075985;
      border: 1px solid #7dd3fc;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-enr-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 8px;
      background: #ede9fe;
      color: #5b21b6;
      border: 1px solid #c4b5fd;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-crs-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 10px;
    }
    .mp-crs-item {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #0284c7;
      border-radius: 10px;
      padding: 12px;
      background: #f0f9ff;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-crs-item:nth-child(3n+2) { border-left-color: #059669; background: #ecfdf5; }
    .mp-crs-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-crs-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-crs-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-btn-save {
      background: var(--mp-emerald);
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 11px 16px;
      font-size: 14px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-save:hover { background: var(--mp-emerald-dark); }
    .mp-btn-cancel {
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      padding: 10px 14px;
      font-size: 13px;
      font-weight: 700;
      text-decoration: none;
      text-align: center;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-cancel:hover { background: #e2e8f0; }
    .mp-action-group {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 4px;
    }
    .mp-btn-sm { padding: 8px 12px; font-size: 13px; border-radius: 8px; text-align: center; width: 100%; box-sizing: border-box; }
  </style>
<style id="mp-admin-drawer-css">
  :root {
    --mp-admin-bg: #f5f3ef;
    --mp-emerald: #047857;
    --mp-emerald-dark: #065f46;
    --mp-emerald-deep: #064e3b;
    --mp-slate-900: #0f172a;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    background: var(--mp-admin-bg) !important;
    color: var(--mp-slate-900);
    margin: 0;
  }
  main.mp-container {
    background: transparent !important;
    box-sizing: border-box;
    width: 100%;
    max-width: 100%;
    overflow-x: hidden;
    padding: 10px 8px !important;
  }
  header.mp-header {
    display: grid !important;
    grid-template-columns: auto 1fr auto !important;
    align-items: center !important;
    gap: 10px !important;
    padding: 12px 14px !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 90 !important;
  }
  header.mp-header .mp-header-brand {
    flex-direction: column !important;
    justify-content: center !important;
    text-align: center !important;
    gap: 3px !important;
  }
  header.mp-header .mp-logo {
    width: 44px !important;
    height: 44px !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    border: 2px solid #ffffff !important;
  }
  header.mp-header .mp-header-right {
    justify-content: flex-end !important;
  }
  header.mp-header .mp-user-chip {
    display: none !important;
  }
  nav.mp-nav {
    display: none !important;
  }
  .mp-adm-toggle {
    background: rgba(255, 255, 255, 0.14);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.35);
    border-radius: 10px;
    width: 40px;
    height: 38px;
    font-size: 20px;
    font-weight: 800;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  .mp-adm-toggle:hover { background: rgba(255, 255, 255, 0.24); }
  .mp-adm-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 120;
  }
  .mp-adm-backdrop.open { display: block; }
  .mp-adm-drawer {
    position: fixed;
    top: 0;
    left: -300px;
    width: 280px;
    max-width: 85vw;
    height: 100vh;
    background: linear-gradient(180deg, #065f46 0%, #064e3b 100%);
    color: #ffffff;
    z-index: 130;
    padding: 20px 16px;
    box-sizing: border-box;
    transition: left 0.24s ease;
    display: flex;
    flex-direction: column;
    gap: 14px;
    overflow-y: auto;
  }
  .mp-adm-drawer.open { left: 0; }
  .mp-adm-top { display: flex; justify-content: flex-end; }
  .mp-adm-close {
    background: rgba(255, 255, 255, 0.15);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.3);
    border-radius: 8px;
    padding: 4px 10px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
  }
  .mp-adm-profile {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.18);
  }
  .mp-adm-avatar {
    width: 72px;
    height: 72px;
    border-radius: 50%;
    object-fit: cover;
    border: 3px solid #f59e0b;
    background: #047857;
    color: #ffffff;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 26px;
    font-weight: 800;
    margin-bottom: 8px;
  }
  .mp-adm-nav { display: flex; flex-direction: column; gap: 8px; }
  .mp-adm-link {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 11px 14px;
    border-radius: 10px;
    text-decoration: none;
    color: #ecfdf5;
    font-weight: 700;
    font-size: 14px;
    background: rgba(255, 255, 255, 0.08);
    border: 1px solid rgba(255, 255, 255, 0.14);
  }
  .mp-adm-link.active,
  .mp-adm-link:hover {
    background: #ffffff;
    color: #065f46;
  }
</style>
<style id="mp-wabi-sabi-theme">
  :root {
    --mp-bg-grad: linear-gradient(125deg, #1b287a 0%, #5b216b 36%, #b51f3b 66%, #e28a14 100%);
    --mp-card-bg: #ffffff;
    --mp-row-bg: #fcfcfd;
    --mp-row-alt: #f1f5f9;
    --mp-input-bg: #f8fafc;
    --mp-ink: #0f172a;
    --mp-border: #cbd5e1;
    --mp-sage: #2c4c3b;
    --mp-sage-deep: #1e3629;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    min-height: 100vh;
    background: var(--mp-bg-grad) fixed !important;
    background-color: #2b235c !important;
    color: var(--mp-ink) !important;
    margin: 0;
  }
  input.mp-input {
    background: var(--mp-input-bg) !important;
    border-color: var(--mp-border) !important;
    color: var(--mp-ink) !important;
    width: 100% !important;
    max-width: 100% !important;
    box-sizing: border-box !important;
  }
  .mp-top-bar,
  header.mp-header {
    background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
    background-color: #047857 !important;
  }
  .mp-drawer,
  .mp-adm-drawer {
    background: linear-gradient(180deg, #1b287a 0%, #162238 100%) !important;
  }
</style>

<style id="mp-big-crisp-motta-logo-css">
  img[src*="motta_logo" i],
  img[alt*="Motta" i],
  .mp-logo,
  .mp-center-logo {
    width: 66px !important;
    height: 66px !important;
    min-width: 66px !important;
    min-height: 66px !important;
    max-width: none !important;
    max-height: none !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    object-position: center !important;
    image-rendering: -webkit-optimize-contrast !important;
    image-rendering: crisp-edges !important;
    border: 3px solid #ffffff !important;
    box-shadow: 0 4px 14px rgba(15, 23, 42, 0.24) !important;
  }
  .mp-landing-emblem,
  .mp-index-card-logo,
  .mp-login-emblem,
  main img[src*="motta_logo" i],
  main img[alt*="Motta" i] {
    width: 124px !important;
    height: 124px !important;
    min-width: 124px !important;
    min-height: 124px !important;
    max-width: none !important;
    max-height: none !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    object-position: center !important;
    image-rendering: -webkit-optimize-contrast !important;
    image-rendering: crisp-edges !important;
    border: 4px solid #059669 !important;
    box-shadow: 0 8px 22px rgba(5, 150, 105, 0.25) !important;
  }
</style>

<style id="mp-bold-brand-title-css">
  .mp-header-title, header h1 {
    font-weight: 900 !important;
    letter-spacing: 0.2px !important;
  }
  .mp-header-sub {
    font-weight: 800 !important;
    letter-spacing: 0.15px !important;
  }
</style>
</head>
<body>
  <div class="mp-adm-backdrop" id="mpAdmBackdrop"></div>
  <aside class="mp-adm-drawer" id="mpAdmDrawer" aria-label="Administrator Navigation Menu">
    <div class="mp-adm-top">
      <button type="button" class="mp-adm-close" id="mpAdmClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-adm-profile">
      <?php $__admAv = function_exists('user_avatar_url') ? user_avatar_url($user['profile_photo'] ?? '', '../') : ''; ?>
      <?php $__admNm = (string)($user['full_name'] ?? 'Admin'); ?>
      <?php $__admIn = strtoupper(substr($__admNm, 0, 1)); ?>
      <?php if ($__admAv !== ''): ?>
        <img src="<?= e($__admAv) ?>" alt="Profile" class="mp-adm-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-adm-avatar"><?= e($__admIn) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($__admNm) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Administrator</div>
    </div>
    <nav class="mp-adm-nav">
      <a href="dashboard.php" class="mp-adm-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="students.php" class="mp-adm-link"><span>Students</span><span>&rsaquo;</span></a>
      <a href="lecturers.php" class="mp-adm-link"><span>Lecturers</span><span>&rsaquo;</span></a>
      <a href="departments.php" class="mp-adm-link"><span>Departments</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-adm-link active"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Curriculum &amp; Course Assignment</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($user["full_name"] ?? "Admin") ?> (Admin)</span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="students.php">Students</a>
    <a href="lecturers.php">Lecturers</a>
    <a href="departments.php">Departments</a>
    <a href="courses.php" class="active">Courses</a>
    <a href="payments.php">Payments</a>
    <a href="reports.php">Reports</a>
    <a href="studentresult.php">Student Results</a>
  </nav>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <div class="mp-crs-stack">
      <section class="mp-crs-card">
        <h2 style="margin-top:0;margin-bottom:12px;"><?= $editCourse ? "Edit Course" : "Add New Course" ?></h2>
        <form method="POST" id="courseForm" class="mp-form-col" novalidate>
          <input type="hidden" name="action" value="<?= $editCourse ? "update_course" : "create_course" ?>">
          <?php if ($editCourse): ?>
            <input type="hidden" name="id" value="<?= (int)$editCourse["id"] ?>">
          <?php endif; ?>

          <div class="mp-crs-field" id="field_dept">
            <label for="crs_dept">Department *</label>
            <select id="crs_dept" name="department_id" required>
              <option value="">-- Select Department --</option>
              <?php foreach ($depts as $d): ?>
                <option value="<?= (int)$d["id"] ?>" <?= ((int)$formData["department_id"] === (int)$d["id"]) ? "selected" : "" ?>>
                  <?= e($d["name"]) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-crs-field" id="field_lec">
            <label for="crs_lec">Assigned Lecturer (Optional)</label>
            <select id="crs_lec" name="lecturer_id">
              <option value="">-- Unassigned --</option>
              <?php foreach ($lecturers as $l): ?>
                <option value="<?= (int)$l["id"] ?>" <?= ((int)$formData["lecturer_id"] === (int)$l["id"]) ? "selected" : "" ?>>
                  <?= e($l["full_name"]) ?><?= !empty($l["dept_name"]) ? " (" . e($l["dept_name"]) . ")" : "" ?>
                </option>
              <?php endforeach; ?>
            </select>
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-crs-field" id="field_code">
            <label for="crs_code">Course Code *</label>
            <input id="crs_code" type="text" name="code" maxlength="30" required value="<?= e($formData["code"]) ?>" placeholder="e.g. IT-301">
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-crs-field" id="field_credits">
            <label for="crs_credits">Credit Hours * (1-10)</label>
            <input id="crs_credits" type="number" name="credit_hours" min="1" max="10" required value="<?= (int)$formData["credit_hours"] ?>">
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-crs-field" id="field_title">
            <label for="crs_title">Course Title * (2-150 chars)</label>
            <input id="crs_title" type="text" name="title" minlength="2" maxlength="150" required value="<?= e($formData["title"]) ?>" placeholder="e.g. Database Systems">
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-crs-field" id="field_year">
            <label for="crs_year">Year Level</label>
            <select id="crs_year" name="year_level">
              <?php foreach ($allowedYears as $yl): ?>
                <option value="<?= e($yl) ?>" <?= ($formData["year_level"] === $yl) ? "selected" : "" ?>><?= e($yl) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-crs-field" id="field_sem">
            <label for="crs_sem">Semester</label>
            <select id="crs_sem" name="semester">
              <?php foreach ($allowedSems as $sm): ?>
                <option value="<?= e($sm) ?>" <?= ($formData["semester"] === $sm) ? "selected" : "" ?>><?= e($sm) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="mp-crs-err"></span>
          </div>

          <div class="mp-action-group">
            <button type="submit" class="mp-btn-save"><?= $editCourse ? "Update Course" : "Save Course" ?></button>
            <?php if ($editCourse): ?>
              <a href="courses.php" class="mp-btn-cancel">Cancel</a>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <section class="mp-crs-card c-purple">
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:10px;">
          <h2 style="margin:0;">Courses Catalog (<?= count($courses) ?>)</h2>
          <input type="text" id="courseSearch" class="mp-input" placeholder="Search code, title, dept, lecturer...">
        </div>

        <div class="mp-crs-list" id="coursesList">
          <?php if (empty($courses)): ?>
            <div class="mp-crs-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
              No courses available yet.
            </div>
          <?php else: ?>
            <?php foreach ($courses as $c): ?>
              <div class="mp-crs-item">
                <div class="mp-crs-top">
                  <span class="mp-code-pill"><?= e($c["code"]) ?></span>
                  <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <span class="mp-cr-pill"><?= (int)$c["credit_hours"] ?> Cr</span>
                    <span class="mp-enr-pill">Enrolled: <?= (int)($c["reg_cnt"] ?? 0) ?></span>
                  </div>
                </div>

                <strong style="font-size:14px;color:#0f172a;"><?= e($c["title"]) ?></strong>

                <div class="mp-crs-meta">
                  <div><strong>Department:</strong> <?= e($c["dept_name"] ?: "General") ?></div>
                  <div><strong>Level:</strong> <?= e($c["year_level"]) ?> &bull; <?= e($c["semester"]) ?></div>
                  <div><strong>Lecturer:</strong> <?= e($c["lecturer_name"] ?: "Unassigned") ?></div>
                </div>

                <div class="mp-action-group">
                  <a href="courses.php?edit=<?= (int)$c["id"] ?>" class="mp-btn mp-btn-blue mp-btn-sm">Edit</a>
                  <form method="POST" onsubmit="return confirm('Delete this course?');">
                    <input type="hidden" name="action" value="delete_course">
                    <input type="hidden" name="id" value="<?= (int)$c["id"] ?>">
                    <button type="submit" class="mp-btn mp-btn-danger mp-btn-sm">Delete</button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </main>

  <script>
    (function () {
      const form = document.getElementById("courseForm");
      const deptSel = document.getElementById("crs_dept");
      const codeInp = document.getElementById("crs_code");
      const credInp = document.getElementById("crs_credits");
      const titleInp = document.getElementById("crs_title");

      function setFieldErr(inp, text) {
        if (!inp) return;
        const box = inp.closest(".mp-crs-field");
        if (!box) return;
        box.classList.add("is-invalid");
        const errEl = box.querySelector(".mp-crs-err");
        if (errEl) errEl.textContent = text;
      }

      function clearFieldErr(inp) {
        if (!inp) return;
        const box = inp.closest(".mp-crs-field");
        if (!box) return;
        box.classList.remove("is-invalid");
        const errEl = box.querySelector(".mp-crs-err");
        if (errEl) errEl.textContent = "";
      }

      if (codeInp) {
        codeInp.addEventListener("input", function () {
          this.value = this.value.toUpperCase();
          clearFieldErr(this);
        });
      }
      [deptSel, credInp, titleInp].forEach(function (el) {
        if (!el) return;
        el.addEventListener("input", function () { clearFieldErr(this); });
        el.addEventListener("change", function () { clearFieldErr(this); });
      });

      if (form) {
        form.addEventListener("submit", function (ev) {
          [deptSel, codeInp, credInp, titleInp].forEach(clearFieldErr);
          let valid = true;

          const deptVal = deptSel ? deptSel.value.trim() : "";
          const codeVal = codeInp ? codeInp.value.trim().toUpperCase() : "";
          const titleVal = titleInp ? titleInp.value.trim() : "";
          const credVal = parseInt(credInp ? credInp.value : "0", 10);

          if (!deptVal) {
            setFieldErr(deptSel, "Please choose a department.");
            valid = false;
          }
          if (!/^[A-Z0-9-]{2,30}$/.test(codeVal)) {
            setFieldErr(codeInp, "Course code must be 2-30 chars (A-Z, 0-9, or -).");
            valid = false;
          }
          if (titleVal.length < 2 || titleVal.length > 150) {
            setFieldErr(titleInp, "Course title must be 2 to 150 characters.");
            valid = false;
          }
          if (isNaN(credVal) || credVal < 1 || credVal > 10) {
            setFieldErr(credInp, "Credit hours must be between 1 and 10.");
            valid = false;
          }

          if (!valid) {
            ev.preventDefault();
            const firstBad = form.querySelector(".mp-crs-field.is-invalid input, .mp-crs-field.is-invalid select");
            if (firstBad) firstBad.focus();
          }
        });
      }

      const searchInput = document.getElementById("courseSearch");
      const list = document.getElementById("coursesList");
      if (searchInput && list) {
        searchInput.addEventListener("input", function () {
          const q = this.value.trim().toLowerCase();
          list.querySelectorAll(".mp-crs-item").forEach(function (item) {
            item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
          });
        });
      }
    })();
  </script>

<script id="mp-admin-drawer-js">
(function () {
  var hdr = document.querySelector("header.mp-header");
  if (hdr && !document.getElementById("mpAdmOpenBtn")) {
    var btn = document.createElement("button");
    btn.type = "button";
    btn.id = "mpAdmOpenBtn";
    btn.className = "mp-adm-toggle";
    btn.setAttribute("aria-label", "Open Menu");
    btn.innerHTML = "&#9776;";
    hdr.insertBefore(btn, hdr.firstChild);
  }
  var openBtn = document.getElementById("mpAdmOpenBtn");
  var closeBtn = document.getElementById("mpAdmClose");
  var drawer = document.getElementById("mpAdmDrawer");
  var backdrop = document.getElementById("mpAdmBackdrop");
  function openMenu() {
    if (drawer) drawer.classList.add("open");
    if (backdrop) backdrop.classList.add("open");
  }
  function closeMenu() {
    if (drawer) drawer.classList.remove("open");
    if (backdrop) backdrop.classList.remove("open");
  }
  if (openBtn) openBtn.addEventListener("click", openMenu);
  if (closeBtn) closeBtn.addEventListener("click", closeMenu);
  if (backdrop) backdrop.addEventListener("click", closeMenu);
})();
</script>

<script id="mp-profile-link-injected">
(function(){
  var navs = document.querySelectorAll(".mp-drawer-nav, .mp-lec-nav, nav.mp-nav");
  navs.forEach(function(nv){
    if (nv.querySelector("a[href*=\"../profile.php\"]")) return;
    var a = document.createElement("a");
    a.href = "../profile.php";
    if (nv.classList.contains("mp-drawer-nav") || nv.classList.contains("mp-lec-nav")) {
      a.className = nv.classList.contains("mp-lec-nav") ? "mp-lec-link" : "mp-drawer-link";
      a.innerHTML = "<span>Change Photo / Profile</span><span>&rsaquo;</span>";
    } else {
      a.textContent = "Change Photo";
    }
    nv.appendChild(a);
  });
})();
</script>
</body>
</html>
