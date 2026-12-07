<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["registrar"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$errors = [];

$totalStudents = 0;
$activeStudents = 0;
$pendingApprovals = 0;
$approvedRegs = 0;
$rejectedRegs = 0;

if ($res = $conn->query("SELECT COUNT(*) AS cnt FROM users WHERE LOWER(TRIM(role)) = 'student'")) {
    if ($r = $res->fetch_assoc()) $totalStudents = (int)($r["cnt"] ?? 0);
    $res->free();
}
if ($res = $conn->query("SELECT COUNT(*) AS cnt FROM users WHERE LOWER(TRIM(role)) = 'student' AND LOWER(TRIM(status)) = 'active'")) {
    if ($r = $res->fetch_assoc()) $activeStudents = (int)($r["cnt"] ?? 0);
    $res->free();
}
if ($res = $conn->query("SELECT COUNT(*) AS cnt FROM registrations WHERE LOWER(TRIM(status)) = 'pending'")) {
    if ($r = $res->fetch_assoc()) $pendingApprovals = (int)($r["cnt"] ?? 0);
    $res->free();
}
if ($res = $conn->query("SELECT COUNT(*) AS cnt FROM registrations WHERE LOWER(TRIM(status)) = 'approved'")) {
    if ($r = $res->fetch_assoc()) $approvedRegs = (int)($r["cnt"] ?? 0);
    $res->free();
}
if ($res = $conn->query("SELECT COUNT(*) AS cnt FROM registrations WHERE LOWER(TRIM(status)) = 'rejected'")) {
    if ($r = $res->fetch_assoc()) $rejectedRegs = (int)($r["cnt"] ?? 0);
    $res->free();
}

$recentRegs = [];
$regDateCol = null;
if ($resCols = $conn->query("SHOW COLUMNS FROM registrations")) {
    $availCols = [];
    while ($cRow = $resCols->fetch_assoc()) {
        $availCols[] = strtolower((string)($cRow["Field"] ?? ""));
    }
    $resCols->free();
    foreach (["registered_at", "created_at", "submitted_at", "date_registered", "reg_date", "updated_at"] as $cand) {
        if (in_array($cand, $availCols, true)) {
            $regDateCol = $cand;
            break;
        }
    }
}
$dateSelectExpr = $regDateCol ? "r.`" . $regDateCol . "` AS reg_date_val" : "NULL AS reg_date_val";

$sqlRec = "
    SELECT r.id, r.academic_year, r.semester, r.status, {$dateSelectExpr},
           u.student_id_no, u.full_name AS student_name,
           c.code AS course_code, c.title AS course_title, c.credit_hours
    FROM registrations r
    JOIN users u ON u.id = r.student_id
    JOIN courses c ON c.id = r.course_id
    ORDER BY r.id DESC
    LIMIT 10
";
if ($resRec = $conn->query($sqlRec)) {
    while ($row = $resRec->fetch_assoc()) {
        $recentRegs[] = $row;
    }
    $resRec->free();
} else {
    $errors[] = "Failed to load recent registrations: " . $conn->error;
}

$regName   = (string)($user["full_name"] ?? "Registrar");
$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($regName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Registrar Dashboard — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-deep: #064e3b;
      --mp-emerald-soft: #ecfdf5;
      --mp-slate-900: #0f172a;
      --mp-border: #cbd5e1;
      --mp-bg: #e6eef8;
    }
    body { background: var(--mp-bg); color: var(--mp-slate-900); margin: 0; }
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #047857 100%);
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
    }
    .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
    .mp-center-brand {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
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
    .mp-center-title { margin: 0; font-size: 15px; font-weight: 800; letter-spacing: 0.2px; }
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
    .mp-reg-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 14px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      margin-bottom: 14px;
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-reg-card.c-sky { border-left-color: #0284c7; }
    .mp-three-tiles {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-bottom: 14px;
    }
    .mp-tile-btn {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      text-decoration: none;
      padding: 14px 12px;
      border-radius: 12px;
      font-weight: 800;
      font-size: 14px;
      color: #ffffff;
      box-shadow: 0 4px 12px rgba(15, 23, 42, 0.14);
      transition: transform 0.15s ease, filter 0.15s ease;
    }
    .mp-tile-btn:hover { transform: translateY(-2px); filter: brightness(0.96); }
    .mp-tile-blue { background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%); }
    .mp-tile-green { background: linear-gradient(135deg, #059669 0%, #047857 100%); }
    .mp-tile-amber { background: linear-gradient(135deg, #d97706 0%, #b45309 100%); }
    .mp-tile-sub { font-size: 12px; font-weight: 600; opacity: 0.94; margin-top: 3px; }
    .mp-stat-stack {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-stat-tile {
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 10px;
      padding: 12px 14px;
      background: #ecfdf5;
      display: flex;
      flex-direction: column;
      gap: 4px;
      box-sizing: border-box;
    }
    .mp-stat-tile.s-sky    { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-stat-tile.s-amber  { border-left-color: #d97706; background: #fffbeb; }
    .mp-stat-tile.s-purple { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-stat-tile-lbl { font-size: 12px; font-weight: 700; color: #334155; }
    .mp-stat-tile-val { font-size: 20px; font-weight: 800; color: #0f172a; }
    .mp-badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; text-transform: uppercase; }
    .mp-badge-approved { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-rejected { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-reg-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-reg-item {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #059669;
      border-radius: 10px;
      padding: 12px;
      background: #ecfdf5;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-reg-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-reg-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-reg-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-reg-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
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
  main.mp-container {
    background: transparent !important;
    box-sizing: border-box;
    width: 100%;
    max-width: 100%;
    overflow-x: hidden;
    padding: 10px 8px !important;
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
  <div class="mp-drawer-backdrop" id="regDrawerBackdrop"></div>

  <aside class="mp-drawer" id="regDrawer" aria-label="Registrar Navigation Menu">
    <div class="mp-drawer-top">
      <button type="button" class="mp-drawer-close" id="regDrawerClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-drawer-profile">
      <?php if ($avatarUrl !== ""): ?>
        <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-drawer-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-drawer-avatar"><?= e($initial) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($regName) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Registrar Office</div>
    </div>
    <nav class="mp-drawer-nav">
      <a href="dashboard.php" class="mp-drawer-link active"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="admissions.php" class="mp-drawer-link"><span>Admissions</span><span>&rsaquo;</span></a>
      <a href="approvals.php" class="mp-drawer-link"><span>Approvals (<?= (int)$pendingApprovals ?>)</span><span>&rsaquo;</span></a>
      <a href="studentresul.php" class="mp-drawer-link"><span>Student Results</span><span>&rsaquo;</span></a>
      <a href="academic_records.php" class="mp-drawer-link"><span>Academic Records</span><span>&rsaquo;</span></a>
      <a href="applications.php" class="mp-drawer-link"><span>Applications</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="regMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Office of the Registrar</div>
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
  border-top: 5px solid #d97706;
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
    <span class="mp-wpill">Registrar</span>
    <?php if ($__mpDept !== ""): ?>
      <span class="mp-wpill mp-wpill-blue"><?= e($__mpDept) ?></span>
    <?php endif; ?>
  </div>
  <a href="../profile.php" class="mp-welcome-edit-btn">Change Photo / Profile</a>
</section>
<!--MP_WELCOME_PROFILE_END-->

    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>

    <section class="mp-reg-card">
      <div style="margin-bottom:12px;">
        <h2 style="margin:0;">Registrar Overview</h2>
        <div style="font-size:12px;color:#475569;margin-top:3px;">
          Manage student admission records, course registration approvals, and student results.
        </div>
      </div>

      <div class="mp-three-tiles">
        <a href="admissions.php" class="mp-tile-btn mp-tile-blue">
          <span>Student Admissions</span>
          <span class="mp-tile-sub">Enroll &amp; manage students</span>
        </a>
        <a href="approvals.php" class="mp-tile-btn mp-tile-green">
          <span>Course Approvals (<?= (int)$pendingApprovals ?>)</span>
          <span class="mp-tile-sub">Approve or reject requests</span>
        </a>
        <a href="studentresul.php" class="mp-tile-btn mp-tile-amber">
          <span>Student Results</span>
          <span class="mp-tile-sub">View academic records</span>
        </a>
      </div>

      <div class="mp-stat-stack">
        <div class="mp-stat-tile">
          <div class="mp-stat-tile-lbl">Total Students</div>
          <div class="mp-stat-tile-val"><?= (int)$totalStudents ?></div>
        </div>
        <div class="mp-stat-tile s-sky">
          <div class="mp-stat-tile-lbl">Active Students</div>
          <div class="mp-stat-tile-val"><?= (int)$activeStudents ?></div>
        </div>
        <div class="mp-stat-tile s-amber">
          <div class="mp-stat-tile-lbl">Pending Approvals</div>
          <div class="mp-stat-tile-val"><?= (int)$pendingApprovals ?></div>
        </div>
        <div class="mp-stat-tile s-purple">
          <div class="mp-stat-tile-lbl">Approved / Rejected</div>
          <div class="mp-stat-tile-val"><?= (int)$approvedRegs ?> / <?= (int)$rejectedRegs ?></div>
        </div>
      </div>
    </section>

    <section class="mp-reg-card c-sky">
      <div style="display:flex;flex-direction:column;align-items:flex-start;gap:8px;margin-bottom:12px;">
        <h3 style="margin:0;">Recent Course Registrations</h3>
        <a href="approvals.php" class="mp-btn mp-btn-sm">Review All</a>
      </div>

      <div class="mp-reg-list">
        <?php if (empty($recentRegs)): ?>
          <div class="mp-reg-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No course registrations found yet.
          </div>
        <?php else: ?>
          <?php foreach ($recentRegs as $rg): ?>
            <?php
              $st = strtolower((string)($rg["status"] ?? "pending"));
              $cls = $st === "approved" ? "mp-badge-approved" : ($st === "rejected" ? "mp-badge-rejected" : "mp-badge-pending");
            ?>
            <div class="mp-reg-item">
              <div class="mp-reg-top">
                <div>
                  <strong style="font-size:14px;color:#0f172a;"><?= e($rg["student_name"]) ?></strong>
                  <div style="font-size:12px;color:#475569;"><?= e($rg["student_id_no"] ?: "N/A") ?></div>
                </div>
                <span class="mp-badge <?= e($cls) ?>"><?= e(ucfirst($st)) ?></span>
              </div>

              <div class="mp-reg-meta">
                <div><strong>Course:</strong> <?= e($rg["course_code"]) ?> — <?= e($rg["course_title"]) ?></div>
                <div><strong>Term:</strong> <?= e($rg["academic_year"]) ?> &bull; <?= e($rg["semester"]) ?></div>
                <div><strong>Date:</strong> <?= e(substr((string)($rg["reg_date_val"] ?? ""), 0, 10) ?: "—") ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById("regMenuBtn");
      const closeBtn = document.getElementById("regDrawerClose");
      const drawer = document.getElementById("regDrawer");
      const backdrop = document.getElementById("regDrawerBackdrop");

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
