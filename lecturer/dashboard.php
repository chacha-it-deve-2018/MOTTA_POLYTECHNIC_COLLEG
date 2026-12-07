<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["lecturer", "head", "department_head", "admin"], "../login.php");

$lecturerId = (int)($user["id"] ?? 0);
$errors = [];

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$lecInfo = $user;
$stU = $conn->prepare("
    SELECT u.id, u.student_id_no, u.full_name, u.email, u.role, u.department_id,
           u.year_level, u.semester, u.section, u.profile_photo, u.status,
           d.name AS dept_name, d.code AS dept_code
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.id = ? AND LOWER(TRIM(u.role)) IN ('lecturer', 'head', 'department_head', 'admin')
    LIMIT 1
");
if ($stU) {
    $stU->bind_param("i", $lecturerId);
    $stU->execute();
    $resU = $stU->get_result();
    if ($resU && ($rowU = $resU->fetch_assoc())) {
        $lecInfo = $rowU;
        $_SESSION["user"] = array_merge($_SESSION["user"], $rowU);
    }
    $stU->close();
}

$lecDeptId = (int)($lecInfo["department_id"] ?? 0);
$lecYear   = trim((string)($lecInfo["year_level"] ?? ""));
$lecSem    = trim((string)($lecInfo["semester"] ?? ""));

$hasRegTable = ($conn->query("SHOW TABLES LIKE 'registrations'") && $conn->query("SHOW TABLES LIKE 'registrations'")->num_rows > 0);
$hasAttTable = ($conn->query("SHOW TABLES LIKE 'attendance'") && $conn->query("SHOW TABLES LIKE 'attendance'")->num_rows > 0);

$assignedCourses = [];
$totalCourses = 0;
$totalStudents = 0;
$gradedEntries = 0;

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

if ($hasRegTable) {
    $courseSql = "
        SELECT c.id, c.code, c.title, c.credit_hours, c.year_level, c.semester, c.department_id,
               d.name AS dept_name,
               (SELECT COUNT(*)
                FROM registrations r
                JOIN users u ON u.id = r.student_id
                WHERE r.course_id = c.id AND r.status = 'approved'
                  AND (c.department_id IS NULL OR c.department_id = 0 OR u.department_id = c.department_id)
                  AND (TRIM(COALESCE(c.year_level, '')) = '' OR TRIM(COALESCE(u.year_level, '')) = TRIM(COALESCE(c.year_level, '')))
                  AND (TRIM(COALESCE(c.semester, '')) = '' OR TRIM(COALESCE(r.semester, c.semester, '')) = TRIM(COALESCE(c.semester, '')))
               ) AS approved_stu,
               (SELECT COUNT(*)
                FROM registrations r
                JOIN users u ON u.id = r.student_id
                WHERE r.course_id = c.id
                  AND (c.department_id IS NULL OR c.department_id = 0 OR u.department_id = c.department_id)
                  AND (TRIM(COALESCE(c.year_level, '')) = '' OR TRIM(COALESCE(u.year_level, '')) = TRIM(COALESCE(c.year_level, '')))
                  AND (TRIM(COALESCE(c.semester, '')) = '' OR TRIM(COALESCE(r.semester, c.semester, '')) = TRIM(COALESCE(c.semester, '')))
               ) AS all_stu,
               (SELECT COUNT(*)
                FROM registrations r
                JOIN users u ON u.id = r.student_id
                WHERE r.course_id = c.id AND r.score IS NOT NULL
                  AND (c.department_id IS NULL OR c.department_id = 0 OR u.department_id = c.department_id)
                  AND (TRIM(COALESCE(c.year_level, '')) = '' OR TRIM(COALESCE(u.year_level, '')) = TRIM(COALESCE(c.year_level, '')))
                  AND (TRIM(COALESCE(c.semester, '')) = '' OR TRIM(COALESCE(r.semester, c.semester, '')) = TRIM(COALESCE(c.semester, '')))
               ) AS scored_stu
        FROM courses c
        LEFT JOIN departments d ON d.id = c.department_id
        WHERE " . implode(" AND ", $cWhere) . "
        ORDER BY c.code ASC
    ";
} else {
    $courseSql = "
        SELECT c.id, c.code, c.title, c.credit_hours, c.year_level, c.semester, c.department_id,
               d.name AS dept_name,
               0 AS approved_stu, 0 AS all_stu, 0 AS scored_stu
        FROM courses c
        LEFT JOIN departments d ON d.id = c.department_id
        WHERE " . implode(" AND ", $cWhere) . "
        ORDER BY c.code ASC
    ";
}

$stC = $conn->prepare($courseSql);
if ($stC) {
    $stC->bind_param($cTypes, ...$cParams);
    $stC->execute();
    $resC = $stC->get_result();
    if ($resC) {
        while ($row = $resC->fetch_assoc()) {
            $assignedCourses[] = $row;
            $totalCourses++;
            $totalStudents += (int)($row["all_stu"] ?? 0);
            $gradedEntries += (int)($row["scored_stu"] ?? 0);
        }
    }
    $stC->close();
} else {
    $errors[] = "Failed to load assigned courses: " . $conn->error;
}

$attendanceCount = 0;
if ($hasAttTable) {
    $stA = $conn->prepare("SELECT COUNT(*) AS cnt FROM attendance a JOIN courses c ON c.id = a.course_id WHERE c.lecturer_id = ?");
    if ($stA) {
        $stA->bind_param("i", $lecturerId);
        $stA->execute();
        $resA = $stA->get_result();
        if ($resA && ($rA = $resA->fetch_assoc())) {
            $attendanceCount = (int)($rA["cnt"] ?? 0);
        }
        $stA->close();
    }
}

$lecName   = (string)($lecInfo["full_name"] ?? "Lecturer");
$avatarUrl = user_avatar_url($lecInfo["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($lecName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Lecturer Dashboard — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-lec-bg: linear-gradient(135deg, #d8ede4 0%, #eef6f2 52%, #cbe5da 100%);
      --mp-lec-card: #ffffff;
      --mp-ink: #0f172a;
      --mp-border: #cbd5e1;
    }
    html, body {
      max-width: 100%;
      overflow-x: hidden;
      min-height: 100vh;
      background: var(--mp-lec-bg) fixed !important;
      background-color: #dceee6 !important;
      color: var(--mp-ink);
      margin: 0;
    }
    main.mp-container {
      background: transparent !important;
      box-sizing: border-box;
      width: 100%;
      overflow-x: hidden;
    }
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
      background-color: #047857 !important;
      color: #ffffff;
      padding: 12px 14px;
      display: grid;
      grid-template-columns: auto 1fr auto;
      align-items: center;
      gap: 10px;
      box-shadow: 0 4px 16px rgba(6, 78, 59, 0.22);
      position: sticky;
      top: 0;
      z-index: 90;
      width: 100%;
      box-sizing: border-box;
    }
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
    .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
    .mp-center-brand {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      min-width: 0;
    }
    .mp-center-logo {
      width: 44px;
      height: 44px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #ffffff;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
      margin-bottom: 3px;
    }
    .mp-center-title { margin: 0; font-size: 15px; font-weight: 800; line-height: 1.2; }
    .mp-center-sub { font-size: 11px; color: #d1fae5; }
    .mp-top-right { display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
    .mp-drawer-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.55);
      z-index: 120;
    }
    .mp-drawer-backdrop.open { display: block; }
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
    .mp-drawer.open { left: 0; }
    .mp-drawer-top { display: flex; justify-content: flex-end; }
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
    .mp-drawer-profile {
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      padding-bottom: 12px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.18);
    }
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
    .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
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
    .mp-drawer-link.active,
    .mp-drawer-link:hover {
      background: #ffffff;
      color: #065f46;
    }
    .mp-lec-top {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 12px;
      padding-bottom: 14px;
      border-bottom: 2px solid #e2e8f0;
      margin-bottom: 16px;
    }
    .mp-code-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #34d399;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-action-group {
      display: flex;
      flex-direction: column;
      gap: 8px;
      width: 100%;
    }
    .mp-action-group a,
    .mp-action-group button {
      width: 100%;
      text-align: center;
      box-sizing: border-box;
      display: block;
    }
    .mp-btn-sm { padding: 8px 12px; font-size: 13px; font-weight: 700; }

    /* Colorful vertical stat stack */
    .mp-stats {
      display: flex !important;
      flex-direction: column !important;
      gap: 10px !important;
    }
    .mp-stat-box {
      display: flex !important;
      justify-content: space-between !important;
      align-items: center !important;
      padding: 12px 14px !important;
      border-radius: 10px !important;
      border-left: 5px solid #059669 !important;
      background: #ecfdf5 !important;
      box-sizing: border-box !important;
    }
    .mp-stat-box.stat-blue {
      border-left-color: #0284c7 !important;
      background: #f0f9ff !important;
    }
    .mp-stat-box.stat-amber {
      border-left-color: #d97706 !important;
      background: #fffbeb !important;
    }
    .mp-stat-box.stat-purple {
      border-left-color: #7c3aed !important;
      background: #f5f3ff !important;
    }
    .mp-stat-lbl {
      font-size: 13px !important;
      font-weight: 700 !important;
      color: #1e293b !important;
    }
    .mp-stat-val {
      font-size: 20px !important;
      font-weight: 900 !important;
      color: #0f172a !important;
    }

    /* Colorful vertical line items for assigned courses */
    .mp-course-line-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-course-line {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #047857;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f8fafc;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
    }
    .mp-course-line:nth-child(even) {
      border-left-color: #0284c7;
      background: #f0f9ff;
    }
    .mp-course-line-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-course-meta {
      font-size: 12px;
      color: #334155;
      line-height: 1.45;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
    }

    section.mp-card {
      background: var(--mp-lec-card) !important;
      border-color: var(--mp-border) !important;
      box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1) !important;
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    @media (min-width: 769px) {
      .mp-lec-top {
        flex-direction: row;
        justify-content: space-between;
        align-items: center;
      }
      .mp-action-group {
        flex-direction: row;
        width: auto;
      }
      .mp-action-group a,
      .mp-action-group button {
        width: auto;
        display: inline-flex;
        align-items: center;
        justify-content: center;
      }
    }
    @media (max-width: 768px) {
      main.mp-container { padding: 10px 8px !important; }
      section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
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
  <div class="mp-drawer-backdrop" id="lecDrawerBackdrop"></div>

  <aside class="mp-drawer" id="lecDrawer" aria-label="Lecturer Navigation Menu">
    <div class="mp-drawer-top">
      <button type="button" class="mp-drawer-close" id="lecDrawerClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-drawer-profile">
      <?php if ($avatarUrl !== ""): ?>
        <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-drawer-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-drawer-avatar"><?= e($initial) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($lecName) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Lecturer Portal</div>
    </div>
    <nav class="mp-drawer-nav">
      <a href="dashboard.php" class="mp-drawer-link active"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-drawer-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="attendance.php" class="mp-drawer-link"><span>Attendance</span><span>&rsaquo;</span></a>
      <a href="grades.php" class="mp-drawer-link"><span>Grades</span><span>&rsaquo;</span></a>
      <a href="result_history.php" class="mp-drawer-link"><span>Result History</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="lecMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Lecturer Teaching Portal</div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
<!--MP_WELCOME_PROFILE_START-->
<?php
$__mpU = (isset($user) && is_array($user)) ? $user : ((isset($_SESSION["user"]) && is_array($_SESSION["user"])) ? $_SESSION["user"] : []);
$__mpUid = (int)($__mpU["id"] ?? 0);
if ($__mpUid > 0 && isset($conn) && $conn instanceof mysqli) {
    $__mpSt = $conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    if ($__mpSt) {
        $__mpSt->bind_param("i", $__mpUid);
        $__mpSt->execute();
        $__mpRes = $__mpSt->get_result();
        if ($__mpRes && ($__mpRow = $__mpRes->fetch_assoc())) {
            $__mpU = array_merge($__mpU, $__mpRow);
        }
        $__mpSt->close();
    }
}
$__mpName = (string)($__mpU["full_name"] ?? ($__mpU["username"] ?? "User"));
$__mpEmail = (string)($__mpU["email"] ?? "");
$__mpDept = (string)($__mpU["department_name"] ?? (isset($headDeptName) ? $headDeptName : ""));
$__mpInit = strtoupper(substr(trim($__mpName) !== "" ? trim($__mpName) : "U", 0, 1));
$__mpRawPhoto = trim((string)($__mpU["profile_photo"] ?? ""));
$__mpPhoto = "";
if ($__mpRawPhoto !== "") {
    if (preg_match("#^https?://#i", $__mpRawPhoto)) {
        $__mpPhoto = $__mpRawPhoto;
    } else {
        $__mpClean = ltrim(str_replace("\\", "/", $__mpRawPhoto), "/");
        if (strpos($__mpClean, "motta_poly/") === 0) {
            $__mpClean = substr($__mpClean, strlen("motta_poly/"));
        }
        $__mpPhoto = "../" . $__mpClean;
    }
}
?>
<style id="mp-welcome-profile-css">
.mp-welcome-hero {
  background: #ffffff;
  border-radius: 16px;
  padding: 18px 16px;
  margin-bottom: 14px;
  border: 1px solid #cbd5e1;
  border-top: 5px solid #2563eb;
  box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1);
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 8px;
  box-sizing: border-box;
}
.mp-welcome-avatar {
  width: 88px;
  height: 88px;
  border-radius: 50%;
  object-fit: cover;
  border: 3px solid #f59e0b;
  background: linear-gradient(135deg, #065f46 0%, #2563eb 100%);
  color: #ffffff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 32px;
  font-weight: 800;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.18);
}
.mp-welcome-title {
  margin: 0;
  font-size: 20px;
  font-weight: 800;
  color: #0f172a;
}
.mp-welcome-sub {
  font-size: 13px;
  color: #475569;
}
.mp-welcome-pills {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  margin-top: 2px;
}
.mp-wpill {
  padding: 5px 12px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 800;
  color: #ffffff;
  background: #047857;
}
.mp-wpill-blue { background: #2563eb; }
.mp-wpill-purple { background: #7c3aed; }
.mp-wpill-amber { background: #d97706; }
.mp-welcome-edit-btn {
  display: inline-block;
  margin-top: 4px;
  padding: 7px 14px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
  font-size: 12px;
  font-weight: 800;
  text-decoration: none;
}
</style>
<section class="mp-welcome-hero" aria-label="Welcome Profile">
  <?php if ($__mpPhoto !== ""): ?>
    <img src="<?= e($__mpPhoto) ?>" alt="Profile Photo" class="mp-welcome-avatar" onerror="this.style.display='none'">
  <?php else: ?>
    <span class="mp-welcome-avatar"><?= e($__mpInit) ?></span>
  <?php endif; ?>
  <h2 class="mp-welcome-title">Welcome, <?= e($__mpName) ?></h2>
  <?php if ($__mpEmail !== ""): ?>
    <div class="mp-welcome-sub"><?= e($__mpEmail) ?></div>
  <?php endif; ?>
  <div class="mp-welcome-pills">
    <span class="mp-wpill">Lecturer</span>
    <?php if ($__mpDept !== ""): ?>
      <span class="mp-wpill mp-wpill-blue"><?= e($__mpDept) ?></span>
    <?php endif; ?>
  </div>
  <a href="../profile.php" class="mp-welcome-edit-btn">Change Photo / Profile</a>
</section>
<!--MP_WELCOME_PROFILE_END-->

    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?>
          <div><?= e($eMsg) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <section class="mp-card">
      <div class="mp-lec-top">
        <div>
          <h2 style="margin:0;">Welcome, <?= e($lecInfo["full_name"] ?? "Lecturer") ?></h2>
          <div style="font-size:13px;color:#334155;margin-top:4px;">
            Department: <strong><?= e($lecInfo["dept_name"] ?: "General") ?></strong>
            <?php if ($lecYear !== "" || $lecSem !== ""): ?>
              &bull; Term: <strong><?= e(trim($lecYear . ($lecYear !== "" && $lecSem !== "" ? " • " : "") . $lecSem)) ?></strong>
            <?php endif; ?>
          </div>
          <div style="font-size:12px;color:#64748b;margin-top:2px;">
            Email: <strong><?= e($lecInfo["email"] ?? "") ?></strong>
          </div>
        </div>
        <div class="mp-action-group">
          <a href="attendance.php" class="mp-btn">Mark Attendance</a>
          <a href="grades.php" class="mp-btn mp-btn-blue">Enter Grades</a>
          <a href="result_history.php" class="mp-btn">Result History</a>
        </div>
      </div>

      <div class="mp-stats">
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Assigned Courses</div>
          <div class="mp-stat-val"><?= (int)$totalCourses ?></div>
        </div>
        <div class="mp-stat-box stat-blue">
          <div class="mp-stat-lbl">Enrolled Students</div>
          <div class="mp-stat-val"><?= (int)$totalStudents ?></div>
        </div>
        <div class="mp-stat-box stat-purple">
          <div class="mp-stat-lbl">Attendance Logs</div>
          <div class="mp-stat-val"><?= (int)$attendanceCount ?></div>
        </div>
        <div class="mp-stat-box stat-amber">
          <div class="mp-stat-lbl">Scores Entered</div>
          <div class="mp-stat-val"><?= (int)$gradedEntries ?></div>
        </div>
      </div>
    </section>

    <section class="mp-card">
      <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
        <h3 style="margin:0;">My Assigned Courses (<?= count($assignedCourses) ?>)</h3>
        <a href="courses.php" class="mp-btn mp-btn-blue mp-btn-sm" style="width:100%;text-align:center;box-sizing:border-box;">Full Course View</a>
      </div>

      <div class="mp-course-line-list">
        <?php if (empty($assignedCourses)): ?>
          <div class="mp-course-line" style="text-align:center;color:#64748b;">
            No courses assigned for your current department and term. Contact Admin to assign courses.
          </div>
        <?php else: ?>
          <?php foreach ($assignedCourses as $c): ?>
            <div class="mp-course-line">
              <div class="mp-course-line-top">
                <span class="mp-code-pill"><?= e($c["code"]) ?></span>
                <strong style="font-size:14px;color:#0f172a;"><?= e($c["title"]) ?></strong>
              </div>
              <div class="mp-course-meta">
                <div><strong>Department:</strong> <?= e($c["dept_name"] ?: "General") ?> &bull; <strong>Credits:</strong> <?= (int)$c["credit_hours"] ?> Cr</div>
                <div><strong>Level &amp; Term:</strong> <?= e($c["year_level"]) ?> &bull; <?= e($c["semester"]) ?></div>
                <div><strong>Students:</strong> <strong><?= (int)($c["approved_stu"] ?? 0) ?></strong> approved (<?= (int)($c["all_stu"] ?? 0) ?> total)</div>
              </div>
              <div class="mp-action-group" style="margin-top:4px;">
                <a href="attendance.php?course_id=<?= (int)$c["id"] ?>" class="mp-btn mp-btn-sm">Attendance</a>
                <a href="grades.php?course_id=<?= (int)$c["id"] ?>" class="mp-btn mp-btn-blue mp-btn-sm">Grades</a>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById("lecMenuBtn");
      const closeBtn = document.getElementById("lecDrawerClose");
      const drawer = document.getElementById("lecDrawer");
      const backdrop = document.getElementById("lecDrawerBackdrop");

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
