<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role(['admin'], '../login.php');

if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
    $_SESSION['user'] = $user;
}

$errors = [];

function safe_count(mysqli $conn, string $table, string $where = '', array &$errors = []): int {
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
        $errors[] = "Invalid table reference.";
        return 0;
    }
    $sql = "SELECT COUNT(*) AS cnt FROM `{$table}`" . ($where !== '' ? " WHERE {$where}" : '');
    $res = $conn->query($sql);
    if (!$res) {
        $errors[] = "Could not load count for {$table}: " . $conn->error;
        return 0;
    }
    $row = $res->fetch_assoc();
    $res->free();
    return (int)($row['cnt'] ?? 0);
}

$totalStudents   = safe_count($conn, 'users', "role = 'student'", $errors);
$totalLecturers  = safe_count($conn, 'users', "role = 'lecturer'", $errors);
$totalRegistrar  = safe_count($conn, 'users', "role = 'registrar'", $errors);
$totalDepts      = safe_count($conn, 'departments', '', $errors);
$totalCourses    = safe_count($conn, 'courses', '', $errors);
$pendingRegs     = safe_count($conn, 'registrations', "status = 'pending'", $errors);
$pendingGrades   = safe_count($conn, 'registrations', "grade_status IN ('submitted','approved')", $errors);

$totalPayments = 0.00;
$qPay = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total_amt FROM payments WHERE LOWER(status) = 'approved'");
if ($qPay && ($rPay = $qPay->fetch_assoc())) {
    $totalPayments = (float)$rPay['total_amt'];
    $qPay->free();
} elseif (!$qPay) {
    $errors[] = "Could not load payment summary: " . $conn->error;
}

$recentUsers = [];
$qRecent = $conn->query("
    SELECT u.id, u.student_id_no, u.full_name, u.email, u.role, u.status, u.profile_photo, d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    ORDER BY u.id DESC
    LIMIT 6
");
if ($qRecent) {
    while ($r = $qRecent->fetch_assoc()) {
        $recentUsers[] = $r;
    }
    $qRecent->free();
} else {
    $errors[] = "Could not load recent users: " . $conn->error;
}

$adminName = (string)($user['full_name'] ?? 'Admin');
$avatarUrl = user_avatar_url($user['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr($adminName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Dashboard — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-admin-bg: #f5f3ef;
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-deep: #064e3b;
      --mp-slate-900: #0f172a;
      --mp-border: #cbd5e1;
    }
    html, body {
      max-width: 100%;
      overflow-x: hidden;
      background: var(--mp-admin-bg);
      color: var(--mp-slate-900);
      margin: 0;
    }
    main.mp-container {
      background: transparent !important;
      box-sizing: border-box;
      width: 100%;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
      background-color: #047857 !important;
      color: #ffffff;
      padding: 12px 18px;
      display: grid;
      grid-template-columns: auto 1fr auto;
      align-items: center;
      gap: 12px;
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
      width: 42px;
      height: 40px;
      font-size: 20px;
      font-weight: 800;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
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
      width: 46px;
      height: 46px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #ffffff;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
      margin-bottom: 3px;
    }
    .mp-center-title { margin: 0; font-size: 15px; font-weight: 800; line-height: 1.2; }
    .mp-center-sub { font-size: 11px; color: #d1fae5; }
    .mp-top-right { display: flex; align-items: center; gap: 8px; }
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
      background: linear-gradient(180deg, #1b287a 0%, #162238 100%) !important;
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
      background: rgba(255,255,255,0.15);
      color: #fff;
      border: 1px solid rgba(255,255,255,0.3);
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
      border-bottom: 1px solid rgba(255,255,255,0.18);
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
      background: rgba(255,255,255,0.08);
      border: 1px solid rgba(255,255,255,0.14);
    }
    .mp-drawer-link.active,
    .mp-drawer-link:hover {
      background: #ffffff;
      color: #065f46;
    }
    .mp-toolbar {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 14px;
    }
    .mp-stats {
      display: flex !important;
      flex-direction: column !important;
      gap: 10px !important;
      margin-bottom: 14px !important;
    }
    .mp-stat-box {
      display: flex !important;
      justify-content: space-between !important;
      align-items: center !important;
      padding: 12px 14px !important;
      border-radius: 10px !important;
      border: 1px solid #cbd5e1 !important;
      border-left: 6px solid #059669 !important;
      background: #ecfdf5 !important;
      box-sizing: border-box !important;
    }
    .mp-stat-box:nth-child(4n+2) { border-left-color: #0284c7 !important; background: #f0f9ff !important; }
    .mp-stat-box:nth-child(4n+3) { border-left-color: #7c3aed !important; background: #f5f3ff !important; }
    .mp-stat-box:nth-child(4n)   { border-left-color: #d97706 !important; background: #fffbeb !important; }
    .mp-stat-lbl { font-size: 13px !important; font-weight: 800 !important; color: #1e293b !important; }
    .mp-stat-val { font-size: 20px !important; font-weight: 900 !important; color: #0f172a !important; }

    .mp-quick-stack {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 12px;
    }
    .mp-quick-link {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 12px 14px;
      border-radius: 10px;
      background: #f0fdf4;
      border: 1px solid #bbf7d0;
      border-left: 5px solid #059669;
      color: #0f172a;
      text-decoration: none;
      font-weight: 700;
      font-size: 14px;
      box-sizing: border-box;
    }
    .mp-quick-link:nth-child(3n+2) { background: #f0f9ff; border-color: #bae6fd; border-left-color: #0284c7; }
    .mp-quick-link:nth-child(3n)   { background: #f5f3ff; border-color: #ddd6fe; border-left-color: #7c3aed; }

    .mp-users-stack {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 10px;
    }
    .mp-user-item {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #0284c7;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f0f9ff;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
    }
    .mp-user-item:nth-child(3n+2) { border-left-color: #059669; background: #ecfdf5; }
    .mp-user-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-user-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-user-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 3px;
    }
    .mp-badge {
      padding: 3px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      display: inline-block;
    }
    .mp-badge-active { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-inactive { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-row-avatar {
      width: 36px;
      height: 36px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #047857;
      background: #ecfdf5;
      flex-shrink: 0;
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
  section,
  .mp-card {
    background: var(--mp-card-bg) !important;
    background-color: var(--mp-card-bg) !important;
    border-color: var(--mp-border) !important;
    box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22) !important;
    box-sizing: border-box;
    max-width: 100%;
    overflow-x: hidden;
  }
  input.mp-input {
    background: var(--mp-input-bg) !important;
    border-color: var(--mp-border) !important;
    color: var(--mp-ink) !important;
    width: 100% !important;
    max-width: 100% !important;
    box-sizing: border-box !important;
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
  <div class="mp-drawer-backdrop" id="adminDrawerBackdrop"></div>

  <aside class="mp-drawer" id="adminDrawer" aria-label="Administrator Navigation Menu">
    <div class="mp-drawer-top">
      <button type="button" class="mp-drawer-close" id="adminDrawerClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-drawer-profile">
      <?php if ($avatarUrl !== ''): ?>
        <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-drawer-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-drawer-avatar"><?= e($initial) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($adminName) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Administrator</div>
    </div>
    <nav class="mp-drawer-nav">
      <a href="dashboard.php" class="mp-drawer-link active"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="students.php" class="mp-drawer-link"><span>Students</span><span>&rsaquo;</span></a>
      <a href="lecturers.php" class="mp-drawer-link"><span>Lecturers</span><span>&rsaquo;</span></a>
      <a href="departments.php" class="mp-drawer-link"><span>Departments</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-drawer-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-drawer-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-drawer-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-drawer-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="adminMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Administrator Control Center</div>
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
  border-top: 5px solid #7c3aed;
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
    <span class="mp-wpill">Administrator</span>
    <?php if ($__mpDept !== ""): ?>
      <span class="mp-wpill mp-wpill-blue"><?= e($__mpDept) ?></span>
    <?php endif; ?>
  </div>
  <a href="../profile.php" class="mp-welcome-edit-btn">Change Photo / Profile</a>
</section>
<!--MP_WELCOME_PROFILE_END-->

    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $errMsg): ?>
          <div><?= e($errMsg) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <section class="mp-card">
      <div class="mp-toolbar">
        <div>
          <h2 style="margin:0;">System Overview</h2>
          <div style="font-size:12px;color:#475569;margin-top:4px;">
            Live academic and financial summary
          </div>
        </div>
        <div><span class="mp-badge mp-badge-active">System Online</span></div>
      </div>

      <div class="mp-stats">
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Students</div>
          <div class="mp-stat-val"><?= number_format($totalStudents) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Lecturers</div>
          <div class="mp-stat-val"><?= number_format($totalLecturers) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Departments</div>
          <div class="mp-stat-val"><?= number_format($totalDepts) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Courses</div>
          <div class="mp-stat-val"><?= number_format($totalCourses) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Pending Registrations</div>
          <div class="mp-stat-val"><?= number_format($pendingRegs) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Submitted Grades</div>
          <div class="mp-stat-val"><?= number_format($pendingGrades) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Paid Tuition (ETB)</div>
          <div class="mp-stat-val"><?= number_format($totalPayments, 2) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Registrar Staff</div>
          <div class="mp-stat-val"><?= number_format($totalRegistrar) ?></div>
        </div>
      </div>

      <div class="mp-quick-stack">
        <a href="students.php" class="mp-quick-link"><span>Manage Students</span><span>&rsaquo;</span></a>
        <a href="lecturers.php" class="mp-quick-link"><span>Manage Lecturers</span><span>&rsaquo;</span></a>
        <a href="departments.php" class="mp-quick-link"><span>Departments</span><span>&rsaquo;</span></a>
        <a href="courses.php" class="mp-quick-link"><span>Courses</span><span>&rsaquo;</span></a>
        <a href="payments.php" class="mp-quick-link"><span>Payments</span><span>&rsaquo;</span></a>
        <a href="reports.php" class="mp-quick-link"><span>Reports</span><span>&rsaquo;</span></a>
      </div>
    </section>

    <section class="mp-card">
      <div class="mp-toolbar">
        <h3 style="margin:0;">Recently Added Users</h3>
        <input type="text" id="userQuickFilter" class="mp-input" placeholder="Filter by name, email, or role...">
      </div>

      <div class="mp-users-stack" id="recentUsersList">
        <?php if (empty($recentUsers)): ?>
          <div class="mp-user-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No users found yet.
          </div>
        <?php else: ?>
          <?php foreach ($recentUsers as $u): ?>
            <?php
              $uAv = user_avatar_url($u['profile_photo'] ?? '', '../');
              $stVal = strtolower((string)($u['status'] ?? 'active'));
              $badgeCls = $stVal === 'active' ? 'mp-badge-active' : ($stVal === 'pending' ? 'mp-badge-pending' : 'mp-badge-inactive');
            ?>
            <div class="mp-user-item">
              <div class="mp-user-top">
                <div style="display:flex;align-items:center;gap:8px;min-width:0;">
                  <?php if ($uAv !== ''): ?>
                    <img src="<?= e($uAv) ?>" alt="Avatar" class="mp-row-avatar" onerror="this.style.display='none'">
                  <?php else: ?>
                    <span class="mp-row-avatar" style="display:inline-flex;align-items:center;justify-content:center;font-weight:800;color:#065f46;">
                      <?= e(strtoupper(substr((string)($u['full_name'] ?? 'U'), 0, 1))) ?>
                    </span>
                  <?php endif; ?>
                  <strong style="font-size:14px;"><?= e($u['full_name']) ?></strong>
                </div>
                <span class="mp-badge <?= e($badgeCls) ?>"><?= e(ucfirst($stVal)) ?></span>
              </div>
              <div class="mp-user-meta">
                <div><strong>ID No:</strong> <?= e($u['student_id_no'] ?: '-') ?></div>
                <div><strong>Email:</strong> <?= e($u['email']) ?></div>
                <div><strong>Role:</strong> <?= e(ucfirst((string)$u['role'])) ?></div>
                <div><strong>Department:</strong> <?= e($u['dept_name'] ?: 'General') ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById('adminMenuBtn');
      const closeBtn = document.getElementById('adminDrawerClose');
      const drawer = document.getElementById('adminDrawer');
      const backdrop = document.getElementById('adminDrawerBackdrop');

      function openMenu() {
        if (drawer) drawer.classList.add('open');
        if (backdrop) backdrop.classList.add('open');
      }
      function closeMenu() {
        if (drawer) drawer.classList.remove('open');
        if (backdrop) backdrop.classList.remove('open');
      }

      if (openBtn) openBtn.addEventListener('click', openMenu);
      if (closeBtn) closeBtn.addEventListener('click', closeMenu);
      if (backdrop) backdrop.addEventListener('click', closeMenu);

      const filterInput = document.getElementById('userQuickFilter');
      const list = document.getElementById('recentUsersList');
      if (!filterInput || !list) return;
      filterInput.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        const items = list.querySelectorAll('.mp-user-item');
        items.forEach(function (item) {
          const text = item.textContent.toLowerCase();
          item.style.display = text.indexOf(q) !== -1 ? '' : 'none';
        });
      });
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
