<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["lecturer", "head", "department_head", "admin"], "../login.php");

$lecturerId = (int)($user["id"] ?? 0);
$errors = [];
$success = "";

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

// Fetch lecturer's assigned department / year / semester scope if set
$lecDeptId = (int)($user["department_id"] ?? 0);
$lecYear   = trim((string)($user["year_level"] ?? ""));
$lecSem    = trim((string)($user["semester"] ?? ""));

$stLec = $conn->prepare("
    SELECT department_id, year_level, semester
    FROM users
    WHERE id = ?
    LIMIT 1
");
if ($stLec) {
    $stLec->bind_param("i", $lecturerId);
    $stLec->execute();
    $resLec = $stLec->get_result();
    if ($resLec && ($rL = $resLec->fetch_assoc())) {
        if ($lecDeptId <= 0) $lecDeptId = (int)($rL["department_id"] ?? 0);
        if ($lecYear === "")  $lecYear   = trim((string)($rL["year_level"] ?? ""));
        if ($lecSem === "")   $lecSem    = trim((string)($rL["semester"] ?? ""));
    }
    $stLec->close();
}

// Load ONLY courses strictly assigned to this lecturer
$courses = [];
$cWhere = ["c.lecturer_id = ?"];
$cTypes = "i";
$cParams = [$lecturerId];

if ($lecDeptId > 0) {
    $cWhere[] = "c.department_id = ?";
    $cTypes .= "i";
    $cParams[] = $lecDeptId;
}
if ($lecYear !== "") {
    $cWhere[] = "TRIM(COALESCE(c.year_level, '')) = ?";
    $cTypes .= "s";
    $cParams[] = $lecYear;
}
if ($lecSem !== "") {
    $cWhere[] = "TRIM(COALESCE(c.semester, '')) = ?";
    $cTypes .= "s";
    $cParams[] = $lecSem;
}

$stCourses = $conn->prepare("
    SELECT c.id, c.code, c.title, c.department_id, c.year_level, c.semester, d.name AS dept_name
    FROM courses c
    LEFT JOIN departments d ON d.id = c.department_id
    WHERE " . implode(" AND ", $cWhere) . "
    ORDER BY c.code ASC
");
if ($stCourses) {
    $stCourses->bind_param($cTypes, ...$cParams);
    $stCourses->execute();
    $resCourses = $stCourses->get_result();
    if ($resCourses) {
        while ($row = $resCourses->fetch_assoc()) {
            $courses[] = $row;
        }
    }
    $stCourses->close();
}

$requestedCourseId = (int)($_GET["course_id"] ?? ($_POST["course_id"] ?? 0));
$attendDate = trim((string)($_GET["attend_date"] ?? ($_POST["attend_date"] ?? date("Y-m-d"))));
if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", $attendDate)) {
    $attendDate = date("Y-m-d");
}

$validCourse = null;
foreach ($courses as $c) {
    if ((int)$c["id"] === $requestedCourseId) {
        $validCourse = $c;
        break;
    }
}
if (!$validCourse && !empty($courses)) {
    $validCourse = $courses[0];
}
$selectedCourseId = $validCourse ? (int)$validCourse["id"] : 0;

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["save_attendance"])) {
    if (!$validCourse || $selectedCourseId <= 0) {
        $errors[] = "No valid course assigned to your account.";
    } else {
        $statuses = $_POST["status"] ?? [];
        $allowedStatuses = ["Present", "Absent", "Late"];
        $savedCount = 0;

        $conn->begin_transaction();
        try {
            $stEnrolled = $conn->prepare("
                SELECT 1
                FROM registrations r
                JOIN courses c ON c.id = r.course_id
                WHERE r.course_id = ?
                  AND c.lecturer_id = ?
                  AND r.student_id = ?
                  AND LOWER(TRIM(COALESCE(r.status, ''))) = 'approved'
                LIMIT 1
            ");
            $stCheck = $conn->prepare("SELECT id FROM attendance WHERE course_id = ? AND student_id = ? AND attend_date = ? LIMIT 1");
            $stInsert = $conn->prepare("INSERT INTO attendance (course_id, student_id, attend_date, status) VALUES (?, ?, ?, ?)");
            $stUpdate = $conn->prepare("UPDATE attendance SET status = ? WHERE id = ?");

            if (!$stEnrolled || !$stCheck || !$stInsert || !$stUpdate) {
                throw new Exception("Failed to prepare attendance statement: " . $conn->error);
            }

            foreach ($statuses as $stuIdRaw => $stValRaw) {
                $stuId = (int)$stuIdRaw;
                $stVal = (string)$stValRaw;
                if ($stuId <= 0 || !in_array($stVal, $allowedStatuses, true)) {
                    continue;
                }

                $stEnrolled->bind_param("iii", $selectedCourseId, $lecturerId, $stuId);
                $stEnrolled->execute();
                $resEnrolled = $stEnrolled->get_result();
                if (!$resEnrolled || $resEnrolled->num_rows === 0) {
                    continue;
                }

                $stCheck->bind_param("iis", $selectedCourseId, $stuId, $attendDate);
                $stCheck->execute();
                $resCheck = $stCheck->get_result();
                $existing = $resCheck ? $resCheck->fetch_assoc() : null;

                if ($existing) {
                    $attId = (int)$existing["id"];
                    $stUpdate->bind_param("si", $stVal, $attId);
                    $stUpdate->execute();
                } else {
                    $stInsert->bind_param("iiss", $selectedCourseId, $stuId, $attendDate, $stVal);
                    $stInsert->execute();
                }
                $savedCount++;
            }

            $stEnrolled->close();
            $stCheck->close();
            $stInsert->close();
            $stUpdate->close();
            $conn->commit();
            if ($savedCount > 0) {
                $success = "Attendance saved for {$savedCount} approved student(s) on {$attendDate}.";
            } else {
                $errors[] = "Attendance can only be saved for APPROVED registered students in your assigned course.";
            }
        } catch (Throwable $ex) {
            $conn->rollback();
            $errors[] = "Failed to save attendance: " . $ex->getMessage();
        }
    }
}

$students = [];
if ($validCourse) {
    $cDeptId = (int)($validCourse["department_id"] ?? 0);
    $cYear   = trim((string)($validCourse["year_level"] ?? ""));
    $cSem    = trim((string)($validCourse["semester"] ?? ""));

    $stuSql = "
        SELECT u.id, u.student_id_no, u.full_name, u.year_level, u.semester, u.section,
               r.status AS reg_status,
               a.id AS att_id, a.status AS att_status
        FROM registrations r
        JOIN courses c ON c.id = r.course_id
        JOIN users u ON u.id = r.student_id
        LEFT JOIN attendance a
               ON a.course_id = r.course_id
              AND a.student_id = r.student_id
              AND a.attend_date = ?
        WHERE r.course_id = ?
          AND c.lecturer_id = ?
          AND LOWER(TRIM(u.role)) = 'student'
          AND LOWER(TRIM(COALESCE(r.status, ''))) = 'approved'
    ";
    $types = "sii";
    $params = [$attendDate, $selectedCourseId, $lecturerId];

    if ($cDeptId > 0) {
        $stuSql .= " AND u.department_id = ?";
        $types .= "i";
        $params[] = $cDeptId;
    }
    if ($cYear !== "") {
        $stuSql .= " AND TRIM(COALESCE(u.year_level, '')) = ?";
        $types .= "s";
        $params[] = $cYear;
    }
    if ($cSem !== "") {
        $stuSql .= " AND TRIM(COALESCE(r.semester, '')) = ?";
        $types .= "s";
        $params[] = $cSem;
    }

    $stuSql .= " ORDER BY u.full_name ASC, u.id ASC";

    $stStudents = $conn->prepare($stuSql);
    if ($stStudents) {
        $stStudents->bind_param($types, ...$params);
        $stStudents->execute();
        $resStudents = $stStudents->get_result();
        if ($resStudents) {
            while ($row = $resStudents->fetch_assoc()) {
                $students[] = $row;
            }
        }
        $stStudents->close();
    } else {
        $errors[] = "Failed to load students: " . $conn->error;
    }
}

$recentLogs = [];
if ($validCourse) {
    $stLogs = $conn->prepare("
        SELECT a.attend_date,
               SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_cnt,
               SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_cnt,
               SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_cnt,
               COUNT(*) AS total_cnt
        FROM attendance a
        JOIN courses c ON c.id = a.course_id
        WHERE a.course_id = ? AND c.lecturer_id = ?
        GROUP BY a.attend_date
        ORDER BY a.attend_date DESC
        LIMIT 10
    ");
    if ($stLogs) {
        $stLogs->bind_param("ii", $selectedCourseId, $lecturerId);
        $stLogs->execute();
        $resLogs = $stLogs->get_result();
        if ($resLogs) {
            while ($row = $resLogs->fetch_assoc()) {
                $recentLogs[] = $row;
            }
        }
        $stLogs->close();
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "L"), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Attendance — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-badge {
      padding:4px 9px;
      border-radius:999px;
      font-size:11px;
      font-weight:800;
      text-transform:uppercase;
      display:inline-block;
    }
    .mp-badge-ok { background:#dcfce7; color:#166534; border:1px solid #86efac; }
    .mp-badge-warn { background:#fef3c7; color:#92400e; border:1px solid #fcd34d; }
    .mp-badge-bad { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
    .mp-badge-info { background:#e0f2fe; color:#075985; border:1px solid #7dd3fc; }
    .mp-btn-sm { padding:7px 12px; font-size:12px; font-weight:700; }

    .mp-att-form-vertical {
      display:flex;
      flex-direction:column;
      gap:12px;
      align-items:stretch;
    }
    .mp-att-list {
      display:flex;
      flex-direction:column;
      gap:10px;
    }
    .mp-att-row {
      border:1px solid #cbd5e1;
      border-left:5px solid #059669;
      border-radius:10px;
      padding:12px 14px;
      background:#f0fdf4;
      display:flex;
      flex-direction:column;
      gap:8px;
      box-sizing:border-box;
    }
    .mp-att-row.st-late {
      border-left-color:#d97706;
      background:#fffbeb;
    }
    .mp-att-row.st-absent {
      border-left-color:#dc2626;
      background:#fef2f2;
    }
    .mp-att-row-top {
      display:flex;
      justify-content:space-between;
      align-items:center;
      gap:8px;
      flex-wrap:wrap;
    }
    .mp-att-sub {
      font-size:12px;
      color:#334155;
    }

    .mp-log-list {
      display:flex;
      flex-direction:column;
      gap:10px;
    }
    .mp-log-line {
      border:1px solid #cbd5e1;
      border-left:5px solid #0284c7;
      border-radius:10px;
      padding:12px 14px;
      background:#f0f9ff;
      display:flex;
      flex-direction:column;
      gap:8px;
      box-sizing:border-box;
    }
    .mp-log-line:nth-child(even) {
      border-left-color:#7c3aed;
      background:#f5f3ff;
    }
    .mp-log-badges {
      display:flex;
      flex-wrap:wrap;
      gap:6px;
    }
  </style>
<style id="mp-lec-theme-css">
  :root {
    --mp-lec-bg: linear-gradient(135deg, #d8ede4 0%, #eef6f2 52%, #cbe5da 100%);
    --mp-lec-card: #ffffff;
    --mp-lec-ink: #0f172a;
    --mp-lec-border: #cbd5e1;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    min-height: 100vh;
    background: var(--mp-lec-bg) fixed !important;
    background-color: #dceee6 !important;
    color: var(--mp-lec-ink);
    margin: 0;
  }
  main.mp-container {
    background: transparent !important;
    box-sizing: border-box;
    width: 100%;
    overflow-x: hidden;
  }
  header.mp-header,
  .mp-top-bar {
    background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
    background-color: #047857 !important;
    display: grid !important;
    grid-template-columns: auto 1fr auto !important;
    align-items: center !important;
    gap: 10px !important;
    padding: 12px 14px !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 90 !important;
    width: 100% !important;
    box-sizing: border-box !important;
  }
  header.mp-header .mp-header-brand,
  .mp-top-bar .mp-center-brand {
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    text-align: center !important;
    gap: 3px !important;
    min-width: 0 !important;
  }
  header.mp-header .mp-logo,
  .mp-top-bar .mp-center-logo {
    width: 44px !important;
    height: 44px !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    border: 2px solid #ffffff !important;
  }
  header.mp-header .mp-header-title,
  .mp-top-bar .mp-center-title {
    margin: 0 !important;
    font-size: 15px !important;
    font-weight: 800 !important;
    line-height: 1.2 !important;
  }
  header.mp-header .mp-header-sub,
  .mp-top-bar .mp-center-sub {
    font-size: 11px !important;
    color: #d1fae5 !important;
  }
  header.mp-header .mp-header-right,
  .mp-top-bar .mp-top-right {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 6px !important;
  }
  header.mp-header .mp-user-chip {
    display: none !important;
  }
  nav.mp-nav {
    display: none !important;
  }
  .mp-lec-toggle,
  .mp-menu-toggle {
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
    flex-shrink: 0;
  }
  .mp-lec-toggle:hover,
  .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
  .mp-lec-backdrop,
  .mp-drawer-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 120;
  }
  .mp-lec-backdrop.open,
  .mp-drawer-backdrop.open { display: block; }
  .mp-lec-drawer,
  .mp-drawer {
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
  .mp-lec-drawer.open,
  .mp-drawer.open { left: 0; }
  .mp-lec-top,
  .mp-drawer-top { display: flex; justify-content: flex-end; }
  .mp-lec-close,
  .mp-drawer-close {
    background: rgba(255, 255, 255, 0.15);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.3);
    border-radius: 8px;
    padding: 4px 10px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
  }
  .mp-lec-profile,
  .mp-drawer-profile {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.18);
  }
  .mp-lec-avatar,
  .mp-drawer-avatar {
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
  .mp-lec-nav,
  .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
  .mp-lec-link,
  .mp-drawer-link {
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
  .mp-lec-link.active,
  .mp-lec-link:hover,
  .mp-drawer-link.active,
  .mp-drawer-link:hover {
    background: #ffffff;
    color: #065f46;
  }
  section.mp-card {
    background: var(--mp-lec-card) !important;
    border-color: var(--mp-lec-border) !important;
    box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1) !important;
    box-sizing: border-box;
    max-width: 100%;
    overflow-x: hidden;
  }
  @media (max-width: 768px) {
    main.mp-container { padding: 10px 8px !important; }
    section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
    section.mp-card form > div,
    section.mp-card form .mp-input,
    section.mp-card form select,
    section.mp-card form input,
    section.mp-card form button {
      width: 100% !important;
      max-width: 100% !important;
      box-sizing: border-box !important;
    }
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
  <div class="mp-lec-backdrop" id="mpLecBackdrop"></div>
  <aside class="mp-lec-drawer" id="mpLecDrawer" aria-label="Lecturer Navigation Menu">
    <div class="mp-lec-top">
      <button type="button" class="mp-lec-close" id="mpLecClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-lec-profile">
      <?php $__lcAv = function_exists('user_avatar_url') ? user_avatar_url($user['profile_photo'] ?? '', '../') : ''; ?>
      <?php $__lcNm = (string)($user['full_name'] ?? 'Lecturer'); ?>
      <?php $__lcIn = strtoupper(substr($__lcNm, 0, 1)); ?>
      <?php if ($__lcAv !== ''): ?>
        <img src="<?= e($__lcAv) ?>" alt="Profile" class="mp-lec-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-lec-avatar"><?= e($__lcIn) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($__lcNm) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Lecturer Portal</div>
    </div>
    <nav class="mp-lec-nav">
      <a href="dashboard.php" class="mp-lec-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-lec-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="attendance.php" class="mp-lec-link active"><span>Attendance</span><span>&rsaquo;</span></a>
      <a href="grades.php" class="mp-lec-link"><span>Grades</span><span>&rsaquo;</span></a>
      <a href="result_history.php" class="mp-lec-link"><span>Result History</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Lecturer Attendance Management (Own Courses Only)</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($user["full_name"] ?? "Lecturer") ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="courses.php">My Courses</a>
    <a href="attendance.php" class="active">Attendance</a>
    <a href="grades.php">Grades</a>
    <a href="result_history.php">Result History</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($success !== ""): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <section class="mp-card">
      <h2 style="margin-top:0;">Select Your Assigned Course &amp; Date</h2>
      <form method="GET" action="attendance.php" class="mp-att-form-vertical">
        <div>
          <label for="course_id" style="display:block;font-weight:700;margin-bottom:4px;">Your Assigned Course</label>
          <select id="course_id" name="course_id" class="mp-input" style="width:100%;">
            <?php if (empty($courses)): ?>
              <option value="0">No courses assigned to you</option>
            <?php else: ?>
              <?php foreach ($courses as $c): ?>
                <option value="<?= (int)$c["id"] ?>" <?= ((int)$c["id"] === $selectedCourseId) ? "selected" : "" ?>>
                  <?= e($c["code"]) ?> — <?= e($c["title"]) ?><?= !empty($c["year_level"]) || !empty($c["semester"]) ? " (" . e(trim(($c["year_level"] ?? "") . " " . ($c["semester"] ?? ""))) . ")" : "" ?>
                </option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
        </div>

        <div>
          <label for="attend_date" style="display:block;font-weight:700;margin-bottom:4px;">Attendance Date</label>
          <input id="attend_date" type="date" name="attend_date" class="mp-input" style="width:100%;" value="<?= e($attendDate) ?>">
        </div>

        <div>
          <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Load Approved Roster</button>
        </div>
      </form>
    </section>

    <?php if ($validCourse): ?>
      <section class="mp-card">
        <h3 style="margin-top:0;">Mark Attendance — <?= e($validCourse["code"]) ?> (<?= e($attendDate) ?>)</h3>
        <div style="font-size:12px;color:#334155;margin-bottom:10px;">Showing only your assigned course and <strong>APPROVED</strong> registered students.</div>
        <form method="POST" action="attendance.php?course_id=<?= (int)$selectedCourseId ?>&amp;attend_date=<?= e($attendDate) ?>" class="mp-att-form-vertical">
          <input type="hidden" name="course_id" value="<?= (int)$selectedCourseId ?>">
          <input type="hidden" name="attend_date" value="<?= e($attendDate) ?>">

          <div class="mp-att-list">
            <?php if (empty($students)): ?>
              <div class="mp-att-row" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
                No APPROVED students registered in this course yet.
              </div>
            <?php else: ?>
              <?php foreach ($students as $idx => $s): ?>
                <?php
                  $sid = (int)$s["id"];
                  $curStatus = (string)($s["att_status"] ?? "Present");
                  if (!in_array($curStatus, ["Present", "Absent", "Late"], true)) { $curStatus = "Present"; }
                  $rowCls = $curStatus === "Late" ? "st-late" : ($curStatus === "Absent" ? "st-absent" : "");
                  $badgeCls = $curStatus === "Late" ? "mp-badge-warn" : ($curStatus === "Absent" ? "mp-badge-bad" : "mp-badge-ok");
                ?>
                <div class="mp-att-row <?= e($rowCls) ?>">
                  <div class="mp-att-row-top">
                    <div>
                      <strong>#<?= $idx + 1 ?> &bull; <?= e($s["full_name"]) ?></strong>
                      <span class="mp-badge mp-badge-info"><?= e($s["student_id_no"] ?: "N/A") ?></span>
                      <span class="mp-badge mp-badge-ok">APPROVED</span>
                    </div>
                    <span class="mp-badge <?= e($badgeCls) ?>"><?= e($curStatus) ?></span>
                  </div>
                  <div class="mp-att-sub">
                    Year <?= e((string)($s["year_level"] ?? "-")) ?> &bull;
                    Sem <?= e((string)($s["semester"] ?? "-")) ?> &bull;
                    Sec <?= e((string)($s["section"] ?? "-")) ?>
                  </div>
                  <div>
                    <select name="status[<?= $sid ?>]" class="mp-input" style="width:100%;">
                      <option value="Present" <?= $curStatus === "Present" ? "selected" : "" ?>>Present</option>
                      <option value="Late" <?= $curStatus === "Late" ? "selected" : "" ?>>Late</option>
                      <option value="Absent" <?= $curStatus === "Absent" ? "selected" : "" ?>>Absent</option>
                    </select>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>

          <?php if (!empty($students)): ?>
            <div>
              <button type="submit" name="save_attendance" value="1" class="mp-btn mp-btn-blue" style="width:100%;">Save Attendance</button>
            </div>
          <?php endif; ?>
        </form>
      </section>

      <section class="mp-card">
        <h3 style="margin-top:0;">Recent Attendance Summaries</h3>
        <div class="mp-log-list">
          <?php if (empty($recentLogs)): ?>
            <div class="mp-log-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
              No attendance dates recorded yet.
            </div>
          <?php else: ?>
            <?php foreach ($recentLogs as $lg): ?>
              <div class="mp-log-line">
                <div class="mp-att-row-top">
                  <strong style="font-size:14px;"><?= e($lg["attend_date"]) ?></strong>
                  <a href="attendance.php?course_id=<?= (int)$selectedCourseId ?>&amp;attend_date=<?= e($lg["attend_date"]) ?>" class="mp-btn mp-btn-blue mp-btn-sm">Open</a>
                </div>
                <div class="mp-log-badges">
                  <span class="mp-badge mp-badge-ok">Present: <?= (int)$lg["present_cnt"] ?></span>
                  <span class="mp-badge mp-badge-warn">Late: <?= (int)$lg["late_cnt"] ?></span>
                  <span class="mp-badge mp-badge-bad">Absent: <?= (int)$lg["absent_cnt"] ?></span>
                  <span class="mp-badge mp-badge-info">Total: <?= (int)$lg["total_cnt"] ?></span>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
  </main>

<script id="mp-lec-drawer-js">
(function () {
  var hdr = document.querySelector("header.mp-header, .mp-top-bar");
  var existingToggles = hdr ? hdr.querySelectorAll(".mp-menu-toggle, .mp-lec-toggle") : [];
  if (hdr && existingToggles.length > 1) {
    for (var i = 1; i < existingToggles.length; i++) {
      existingToggles[i].remove();
    }
  }
  if (hdr && hdr.querySelectorAll(".mp-menu-toggle, .mp-lec-toggle").length === 0) {
    var btn = document.createElement("button");
    btn.type = "button";
    btn.id = "mpLecOpenBtn";
    btn.className = "mp-lec-toggle";
    btn.setAttribute("aria-label", "Open Menu");
    btn.innerHTML = "&#9776;";
    hdr.insertBefore(btn, hdr.firstChild);
  }
  var openBtn = document.querySelector("#mpLecOpenBtn, #lecMenuBtn, .mp-lec-toggle, .mp-menu-toggle");
  var closeBtn = document.querySelector("#mpLecClose, #lecDrawerClose");
  var drawer = document.querySelector("#mpLecDrawer, #lecDrawer");
  var backdrop = document.querySelector("#mpLecBackdrop, #lecDrawerBackdrop");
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
