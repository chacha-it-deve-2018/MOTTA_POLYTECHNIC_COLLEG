<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["lecturer", "head", "department_head", "admin"], "../login.php");

$lecturerId = (int)($user["id"] ?? 0);
$errors = [];

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

// Fetch lecturer's current assigned department, year_level, semester, and section
$lecDeptId = (int)($user["department_id"] ?? 0);
$lecYear   = trim((string)($user["year_level"] ?? ""));
$lecSem    = trim((string)($user["semester"] ?? ""));
$lecSec    = trim((string)($user["section"] ?? ""));

$stLec = $conn->prepare("
    SELECT department_id, year_level, semester, section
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
        if ($lecSec === "")   $lecSec    = trim((string)($rL["section"] ?? ""));
    }
    $stLec->close();
}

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

$stC = $conn->prepare("
    SELECT c.id, c.code, c.title, c.credit_hours, c.year_level, c.semester, c.department_id,
           d.name AS dept_name,
           (SELECT COUNT(*)
            FROM registrations r
            JOIN users u ON u.id = r.student_id
            WHERE r.course_id = c.id
              AND r.status = 'approved'
              AND (c.department_id IS NULL OR c.department_id = 0 OR u.department_id = c.department_id)
              AND (TRIM(COALESCE(c.year_level, '')) = '' OR TRIM(COALESCE(u.year_level, '')) = TRIM(COALESCE(c.year_level, '')))
              AND (TRIM(COALESCE(c.semester, '')) = '' OR TRIM(COALESCE(r.semester, c.semester, '')) = TRIM(COALESCE(c.semester, '')))
           ) AS approved_cnt,
           (SELECT COUNT(*)
            FROM registrations r
            JOIN users u ON u.id = r.student_id
            WHERE r.course_id = c.id
              AND r.status = 'pending'
              AND (c.department_id IS NULL OR c.department_id = 0 OR u.department_id = c.department_id)
              AND (TRIM(COALESCE(c.year_level, '')) = '' OR TRIM(COALESCE(u.year_level, '')) = TRIM(COALESCE(c.year_level, '')))
              AND (TRIM(COALESCE(c.semester, '')) = '' OR TRIM(COALESCE(r.semester, c.semester, '')) = TRIM(COALESCE(c.semester, '')))
           ) AS pending_cnt
    FROM courses c
    LEFT JOIN departments d ON d.id = c.department_id
    WHERE " . implode(" AND ", $cWhere) . "
    ORDER BY c.code ASC
");
if ($stC) {
    $stC->bind_param($cTypes, ...$cParams);
    $stC->execute();
    $resC = $stC->get_result();
    if ($resC) {
        while ($row = $resC->fetch_assoc()) {
            $courses[] = $row;
        }
    }
    $stC->close();
} else {
    $errors[] = "Failed to fetch assigned courses: " . $conn->error;
}

$selectedCourseId = isset($_GET["course_id"]) ? (int)$_GET["course_id"] : 0;
if ($selectedCourseId <= 0 && !empty($courses)) {
    $selectedCourseId = (int)$courses[0]["id"];
}

$selectedCourse = null;
foreach ($courses as $c) {
    if ((int)$c["id"] === $selectedCourseId) {
        $selectedCourse = $c;
        break;
    }
}

$selectedSection = isset($_GET["section"]) ? trim((string)$_GET["section"]) : $lecSec;

$enrolledStudents = [];
if ($selectedCourse) {
    $cDeptId = (int)($selectedCourse["department_id"] ?? 0);
    $cYear   = trim((string)($selectedCourse["year_level"] ?? ""));
    $cSem    = trim((string)($selectedCourse["semester"] ?? ""));

    $rosterSql = "
        SELECT r.id AS reg_id, r.academic_year, r.semester, r.status AS reg_status,
               r.score, r.grade, r.grade_status,
               u.id AS student_id, u.student_id_no, u.full_name, u.email,
               u.year_level, u.section, d.name AS dept_name
        FROM registrations r
        JOIN courses c ON c.id = r.course_id
        JOIN users u ON u.id = r.student_id
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE r.course_id = ? AND c.lecturer_id = ?
    ";
    $types = "ii";
    $params = [$selectedCourseId, $lecturerId];

    if ($cDeptId > 0) {
        $rosterSql .= " AND u.department_id = ?";
        $types .= "i";
        $params[] = $cDeptId;
    }
    if ($cYear !== "") {
        $rosterSql .= " AND TRIM(COALESCE(u.year_level, '')) = ?";
        $types .= "s";
        $params[] = $cYear;
    }
    if ($cSem !== "") {
        $rosterSql .= " AND TRIM(COALESCE(r.semester, c.semester, '')) = ?";
        $types .= "s";
        $params[] = $cSem;
    }
    if ($selectedSection !== "") {
        $rosterSql .= " AND TRIM(COALESCE(u.section, '')) = ?";
        $types .= "s";
        $params[] = $selectedSection;
    }

    $rosterSql .= " ORDER BY u.section ASC, u.full_name ASC";

    $stStu = $conn->prepare($rosterSql);
    if ($stStu) {
        $stStu->bind_param($types, ...$params);
        $stStu->execute();
        $resStu = $stStu->get_result();
        if ($resStu) {
            while ($sRow = $resStu->fetch_assoc()) {
                $enrolledStudents[] = $sRow;
            }
        }
        $stStu->close();
    } else {
        $errors[] = "Failed to load enrolled students: " . $conn->error;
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
  <title>Assigned Courses — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-code-pill { display:inline-block; padding:3px 8px; border-radius:6px; background:#ecfdf5; color:#065f46; border:1px solid #a7f3d0; font-weight:800; font-size:12px; }
    .mp-badge { padding:3px 8px; border-radius:999px; font-size:11px; font-weight:800; text-transform:uppercase; display:inline-block; }
    .mp-badge-approved { background:#dcfce7; color:#166534; }
    .mp-badge-pending { background:#fef3c7; color:#92400e; }
    .mp-badge-rejected { background:#fee2e2; color:#991b1b; }
    .mp-action-group { display:flex; gap:6px; flex-wrap:wrap; }
    .mp-btn-sm { padding:6px 10px; font-size:12px; }
    .mp-sec-head {
      display:flex;
      flex-wrap:wrap;
      justify-content:space-between;
      align-items:center;
      gap:10px;
      margin-bottom:14px;
    }
    .mp-filter-input {
      max-width:260px;
      width:100%;
      box-sizing:border-box;
    }
  </style>
<style id="mp-lec-theme-css">
  :root {
    --mp-lec-bg: linear-gradient(135deg, #e7d4c3 0%, #f4eae0 52%, #decab9 100%);
    --mp-lec-card: #ffffff;
    --mp-lec-ink: #0f172a;
    --mp-lec-border: #cbd5e1;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    min-height: 100vh;
    background: var(--mp-lec-bg) fixed !important;
    background-color: #ead8c8 !important;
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
    main.mp-container {
      padding: 10px 8px !important;
      overflow-x: hidden !important;
    }
    section.mp-card {
      padding: 12px 10px !important;
      border-radius: 12px !important;
      margin-bottom: 12px !important;
    }
    .mp-sec-head {
      flex-direction: column !important;
      align-items: stretch !important;
      gap: 8px !important;
    }
    .mp-filter-input {
      max-width: 100% !important;
      width: 100% !important;
    }
    /* Convert tables into clean vertical stacked cards on mobile so nothing hides off-screen */
    .mp-table,
    .mp-table thead,
    .mp-table tbody,
    .mp-table tr,
    .mp-table th,
    .mp-table td {
      display: block !important;
      width: 100% !important;
      max-width: 100% !important;
      box-sizing: border-box !important;
    }
    .mp-table thead {
      display: none !important;
    }
    .mp-table tr {
      background: #f8fafc !important;
      border: 1px solid #cbd5e1 !important;
      border-radius: 10px !important;
      padding: 10px 12px !important;
      margin-bottom: 10px !important;
    }
    .mp-table tr:last-child {
      margin-bottom: 0 !important;
    }
    .mp-table td {
      padding: 4px 0 !important;
      border: none !important;
      font-size: 13px !important;
      word-break: break-word !important;
      overflow-wrap: anywhere !important;
    }
    .mp-table td[data-label]::before {
      content: attr(data-label) ": ";
      font-weight: 700;
      color: #334155;
    }
    .mp-action-group {
      flex-direction: column !important;
      gap: 6px !important;
      margin-top: 6px !important;
    }
    .mp-action-group .mp-btn,
    .mp-action-group a {
      width: 100% !important;
      text-align: center !important;
      box-sizing: border-box !important;
      display: block !important;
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
      <a href="courses.php" class="mp-lec-link active"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="attendance.php" class="mp-lec-link"><span>Attendance</span><span>&rsaquo;</span></a>
      <a href="grades.php" class="mp-lec-link"><span>Grades</span><span>&rsaquo;</span></a>
      <a href="result_history.php" class="mp-lec-link"><span>Result History</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Lecturer Assigned Courses &amp; Class Rosters</div>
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
    <a href="courses.php" class="active">Courses</a>
    <a href="attendance.php">Attendance</a>
    <a href="grades.php">Grades</a>
    <a href="result_history.php">Result History</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>

    <section class="mp-card">
      <div class="mp-sec-head">
        <div>
          <h2 style="margin:0;">My Assigned Courses (<?= count($courses) ?>)</h2>
          <div style="font-size:12px;color:#475569;margin-top:2px;">
            Scoped to your Department<?= $lecYear !== "" ? " &bull; " . e($lecYear) : "" ?><?= $lecSem !== "" ? " &bull; " . e($lecSem) : "" ?>.
          </div>
        </div>
        <input type="text" id="lecCourseFilter" class="mp-input mp-filter-input" placeholder="Search course code or title...">
      </div>

      <table class="mp-table" id="lecCoursesTable">
        <thead>
          <tr>
            <th>Code</th>
            <th>Course Title</th>
            <th>Department</th>
            <th>Level &amp; Term</th>
            <th>Credits</th>
            <th>Roster</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($courses)): ?>
            <tr><td colspan="7" style="text-align:center;color:#64748b;">No courses assigned for your current department, year, and semester.</td></tr>
          <?php else: ?>
            <?php foreach ($courses as $c): ?>
              <?php $isSel = ($selectedCourse && (int)$selectedCourse["id"] === (int)$c["id"]); ?>
              <tr style="<?= $isSel ? "background:#f0fdf4;" : "" ?>">
                <td data-label="Code"><span class="mp-code-pill"><?= e($c["code"]) ?></span></td>
                <td data-label="Course Title"><strong><?= e($c["title"]) ?></strong></td>
                <td data-label="Department"><?= e($c["dept_name"] ?: "General") ?></td>
                <td data-label="Level &amp; Term"><?= e($c["year_level"]) ?> &bull; <?= e($c["semester"]) ?></td>
                <td data-label="Credits"><?= (int)$c["credit_hours"] ?> Cr</td>
                <td data-label="Roster">
                  <strong><?= (int)($c["approved_cnt"] ?? 0) ?></strong> approved
                  <?php if ((int)($c["pending_cnt"] ?? 0) > 0): ?>
                    <span style="color:#b45309;">(<?= (int)$c["pending_cnt"] ?> pending)</span>
                  <?php endif; ?>
                </td>
                <td data-label="Actions">
                  <div class="mp-action-group">
                    <a href="courses.php?course_id=<?= (int)$c["id"] ?><?= $selectedSection !== "" ? "&section=" . urlencode($selectedSection) : "" ?>" class="mp-btn mp-btn-blue mp-btn-sm">Roster</a>
                    <a href="attendance.php?course_id=<?= (int)$c["id"] ?>" class="mp-btn mp-btn-sm">Attendance</a>
                    <a href="grades.php?course_id=<?= (int)$c["id"] ?>" class="mp-btn mp-btn-blue mp-btn-sm">Grades</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </section>

    <?php if ($selectedCourse): ?>
      <section class="mp-card">
        <div class="mp-sec-head">
          <div>
            <h3 style="margin:0;">Class Roster — <?= e($selectedCourse["code"]) ?>: <?= e($selectedCourse["title"]) ?> (<?= count($enrolledStudents) ?>)</h3>
            <div style="font-size:13px;color:#475569;margin-top:2px;">
              <?= e($selectedCourse["dept_name"] ?: "General") ?> &bull; <?= e($selectedCourse["year_level"]) ?> &bull; <?= e($selectedCourse["semester"]) ?><?= $selectedSection !== "" ? " &bull; " . e($selectedSection) : "" ?> &bull; <?= (int)$selectedCourse["credit_hours"] ?> Credits
            </div>
          </div>
          <input type="text" id="rosterFilter" class="mp-input mp-filter-input" placeholder="Filter student name or ID...">
        </div>

        <table class="mp-table" id="rosterTable">
          <thead>
            <tr>
              <th>Student ID</th>
              <th>Full Name</th>
              <th>Department / Year / Sem / Section</th>
              <th>Reg. Status</th>
              <th>Score</th>
              <th>Grade</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($enrolledStudents)): ?>
              <tr><td colspan="6" style="text-align:center;color:#64748b;">No matching students (department, course, year, semester, and section) registered for this course yet.</td></tr>
            <?php else: ?>
              <?php foreach ($enrolledStudents as $st): ?>
                <?php
                  $rs = strtolower((string)($st["reg_status"] ?? "pending"));
                  $rCls = $rs === "approved" ? "mp-badge-approved" : ($rs === "rejected" ? "mp-badge-rejected" : "mp-badge-pending");
                  $scTxt = ($st["score"] !== null && $st["score"] !== "") ? number_format((float)$st["score"], 1) : "—";
                  $stSemDisp = (string)($st["semester"] ?? $selectedCourse["semester"] ?? "—");
                ?>
                <tr>
                  <td data-label="Student ID"><strong><?= e($st["student_id_no"] ?: "N/A") ?></strong></td>
                  <td data-label="Full Name">
                    <div><strong><?= e($st["full_name"]) ?></strong></div>
                    <div style="font-size:12px;color:#64748b;"><?= e($st["email"]) ?></div>
                  </td>
                  <td data-label="Dept / Year / Sem / Sec"><?= e($st["dept_name"] ?: "General") ?> &bull; <?= e($st["year_level"] ?: "—") ?> &bull; <?= e($stSemDisp) ?> &bull; <?= e($st["section"] ?: "Section 1") ?></td>
                  <td data-label="Reg. Status"><span class="mp-badge <?= e($rCls) ?>"><?= e(ucfirst($rs)) ?></span></td>
                  <td data-label="Score"><strong><?= e($scTxt) ?></strong></td>
                  <td data-label="Grade"><strong><?= e($st["grade"] ?: "—") ?></strong></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </section>
    <?php endif; ?>
  </main>

  <script>
    (function () {
      function bindFilter(inputId, tableId) {
        const inp = document.getElementById(inputId);
        const tbl = document.getElementById(tableId);
        if (!inp || !tbl) return;
        inp.addEventListener("input", function () {
          const q = this.value.trim().toLowerCase();
          tbl.querySelectorAll("tbody tr").forEach(function (tr) {
            tr.style.display = tr.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
          });
        });
      }
      bindFilter("lecCourseFilter", "lecCoursesTable");
      bindFilter("rosterFilter", "rosterTable");
    })();
  </script>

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
