<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["head", "department_head", "admin"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$headDeptId = (int)($user["department_id"] ?? ($_SESSION["department_id"] ?? 0));
if ($headDeptId <= 0 && isset($user["id"])) {
    $stH = $conn->prepare("SELECT department_id FROM users WHERE id = ? LIMIT 1");
    if ($stH) {
        $hid = (int)$user["id"];
        $stH->bind_param("i", $hid);
        $stH->execute();
        $resH = $stH->get_result();
        $rH = $resH ? $resH->fetch_assoc() : null;
        if ($rH) { $headDeptId = (int)($rH["department_id"] ?? 0); }
        $stH->close();
    }
}

$headDeptName = "Assigned Department";
if ($headDeptId > 0) {
    $stDn = $conn->prepare("SELECT name FROM departments WHERE id = ? LIMIT 1");
    if ($stDn) {
        $stDn->bind_param("i", $headDeptId);
        $stDn->execute();
        $resDn = $stDn->get_result();
        $rDn = $resDn ? $resDn->fetch_assoc() : null;
        if ($rDn && !empty($rDn["name"])) { $headDeptName = (string)$rDn["name"]; }
        $stDn->close();
    }
}

$addCourseUrl = "cours.php";
if (file_exists(__DIR__ . "/cours.php")) {
    $addCourseUrl = "cours.php";
} elseif (file_exists(__DIR__ . "/courses.php")) {
    $addCourseUrl = "courses.php";
} elseif (file_exists(__DIR__ . "/add_course.php")) {
    $addCourseUrl = "add_course.php";
}

$studentsUrl = file_exists(__DIR__ . "/students.php") ? "students.php" : "dashboard.php";
$lecturersUrl = file_exists(__DIR__ . "/lecture.php") ? "lecture.php" : (file_exists(__DIR__ . "/lecturers.php") ? "lecturers.php" : "dashboard.php");
$studentResultUrl = "student_result.php";

$totalStudents = 0;
if ($headDeptId > 0) {
    $stTs = $conn->prepare("SELECT COUNT(*) AS cnt FROM users WHERE LOWER(TRIM(role)) = 'student' AND department_id = ?");
    if ($stTs) {
        $stTs->bind_param("i", $headDeptId);
        $stTs->execute();
        $rTs = $stTs->get_result()->fetch_assoc();
        $totalStudents = (int)($rTs["cnt"] ?? 0);
        $stTs->close();
    }
} else {
    $rTs = $conn->query("SELECT COUNT(*) AS cnt FROM users WHERE LOWER(TRIM(role)) = 'student'");
    if ($rTs) { $totalStudents = (int)($rTs->fetch_assoc()["cnt"] ?? 0); }
}

$totalLecturers = 0;
if ($headDeptId > 0) {
    $stTl = $conn->prepare("SELECT COUNT(*) AS cnt FROM users WHERE LOWER(TRIM(role)) = 'lecturer' AND department_id = ?");
    if ($stTl) {
        $stTl->bind_param("i", $headDeptId);
        $stTl->execute();
        $rTl = $stTl->get_result()->fetch_assoc();
        $totalLecturers = (int)($rTl["cnt"] ?? 0);
        $stTl->close();
    }
} else {
    $rTl = $conn->query("SELECT COUNT(*) AS cnt FROM users WHERE LOWER(TRIM(role)) = 'lecturer'");
    if ($rTl) { $totalLecturers = (int)($rTl->fetch_assoc()["cnt"] ?? 0); }
}

$totalCourses = 0;
if ($headDeptId > 0) {
    $stTc = $conn->prepare("SELECT COUNT(*) AS cnt FROM courses WHERE department_id = ?");
    if ($stTc) {
        $stTc->bind_param("i", $headDeptId);
        $stTc->execute();
        $rTc = $stTc->get_result()->fetch_assoc();
        $totalCourses = (int)($rTc["cnt"] ?? 0);
        $stTc->close();
    }
} else {
    $rTc = $conn->query("SELECT COUNT(*) AS cnt FROM courses");
    if ($rTc) { $totalCourses = (int)($rTc->fetch_assoc()["cnt"] ?? 0); }
}

$totalResults = 0;
if ($headDeptId > 0) {
    $stTr = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM registrations r
        JOIN courses c ON c.id = r.course_id
        WHERE c.department_id = ? AND (r.score IS NOT NULL OR (r.grade IS NOT NULL AND r.grade != ''))
    ");
    if ($stTr) {
        $stTr->bind_param("i", $headDeptId);
        $stTr->execute();
        $rTr = $stTr->get_result()->fetch_assoc();
        $totalResults = (int)($rTr["cnt"] ?? 0);
        $stTr->close();
    }
} else {
    $rTr = $conn->query("SELECT COUNT(*) AS cnt FROM registrations WHERE score IS NOT NULL OR (grade IS NOT NULL AND grade != '')");
    if ($rTr) { $totalResults = (int)($rTr->fetch_assoc()["cnt"] ?? 0); }
}

$headName  = (string)($user["full_name"] ?? "Head");
$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($headName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Head Portal — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-head-bg: linear-gradient(135deg, #c7d6cf 0%, #e5dfd5 55%, #d2dfda 100%);
      --mp-head-card: #ffffff;
      --mp-head-ink: #0f172a;
      --mp-head-border: #cbd5e1;
    }
    html, body {
      max-width: 100%;
      overflow-x: hidden;
      min-height: 100vh;
      background: var(--mp-head-bg) fixed !important;
      background-color: #d7e0dc !important;
      color: var(--mp-head-ink);
      margin: 0;
    }
    main.mp-container {
      background: transparent !important;
      box-sizing: border-box;
      width: 100%;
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
      box-shadow: 0 4px 16px rgba(6, 78, 59, 0.25);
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
    }
    .mp-center-logo {
      width: 48px;
      height: 48px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #ffffff;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
      margin-bottom: 3px;
    }
    .mp-center-title { margin: 0; font-size: 16px; font-weight: 800; }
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
    .mp-links-5 {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
      gap: 14px;
    }
    .mp-color-link {
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      gap: 8px;
      text-decoration: none;
      color: #ffffff;
      border-radius: 14px;
      padding: 18px 16px;
      box-shadow: 0 8px 20px rgba(15, 23, 42, 0.16);
      transition: transform 0.16s ease, box-shadow 0.16s ease;
    }
    .mp-color-link:hover {
      transform: translateY(-2px);
      box-shadow: 0 12px 24px rgba(15, 23, 42, 0.22);
    }
    .mp-c-dash   { background: linear-gradient(135deg, #047857 0%, #059669 100%); }
    .mp-c-course { background: linear-gradient(135deg, #b45309 0%, #d97706 100%); }
    .mp-c-lec    { background: linear-gradient(135deg, #1d4ed8 0%, #2563eb 100%); }
    .mp-c-stu    { background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%); }
    .mp-c-res    { background: linear-gradient(135deg, #be123c 0%, #e11d48 100%); }
    .mp-c-title  { font-size: 16px; font-weight: 800; }
    .mp-c-sub    { font-size: 12px; opacity: 0.92; }
    .mp-c-val    { font-size: 24px; font-weight: 800; }
    @media (max-width: 768px) {
      main.mp-container { padding: 12px 10px !important; }
      .mp-links-5 { grid-template-columns: 1fr !important; gap: 10px !important; }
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
  <div class="mp-drawer-backdrop" id="headDrawerBackdrop"></div>

  <aside class="mp-drawer" id="headDrawer" aria-label="Department Head Navigation Menu">
    <div class="mp-drawer-top">
      <button type="button" class="mp-drawer-close" id="headDrawerClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-drawer-profile">
      <?php if ($avatarUrl !== ""): ?>
        <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-drawer-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-drawer-avatar"><?= e($initial) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($headName) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Department Head — <?= e($headDeptName) ?></div>
    </div>
    <nav class="mp-drawer-nav">
      <a href="dashboard.php" class="mp-drawer-link active"><span>1. Dashboard</span><span>&rsaquo;</span></a>
      <a href="<?= e($addCourseUrl) ?>" class="mp-drawer-link"><span>2. Add Course</span><span>&rsaquo;</span></a>
      <a href="<?= e($lecturersUrl) ?>" class="mp-drawer-link"><span>3. Lecturers</span><span>&rsaquo;</span></a>
      <a href="<?= e($studentsUrl) ?>" class="mp-drawer-link"><span>4. Total Students</span><span>&rsaquo;</span></a>
      <a href="<?= e($studentResultUrl) ?>" class="mp-drawer-link"><span>5. Student Result</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="headMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Department Head Portal — <?= e($headDeptName) ?></div>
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
  border-top: 5px solid #059669;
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
    <span class="mp-wpill">Department Head</span>
    <?php if ($__mpDept !== ""): ?>
      <span class="mp-wpill mp-wpill-blue"><?= e($__mpDept) ?></span>
    <?php endif; ?>
  </div>
  <a href="../profile.php" class="mp-welcome-edit-btn">Change Photo / Profile</a>
</section>
<!--MP_WELCOME_PROFILE_END-->

    <div class="mp-links-5">
      <a href="dashboard.php" class="mp-color-link mp-c-dash">
        <div class="mp-c-title">1. Dashboard</div>
        <div class="mp-c-sub"><?= e($headDeptName) ?></div>
        <div class="mp-c-val">Home</div>
      </a>
      <a href="<?= e($addCourseUrl) ?>" class="mp-color-link mp-c-course">
        <div class="mp-c-title">2. Add Course</div>
        <div class="mp-c-sub">Total Courses</div>
        <div class="mp-c-val"><?= (int)$totalCourses ?></div>
      </a>
      <a href="<?= e($lecturersUrl) ?>" class="mp-color-link mp-c-lec">
        <div class="mp-c-title">3. Lecturers</div>
        <div class="mp-c-sub">Total Lecturers</div>
        <div class="mp-c-val"><?= (int)$totalLecturers ?></div>
      </a>
      <a href="<?= e($studentsUrl) ?>" class="mp-color-link mp-c-stu">
        <div class="mp-c-title">4. Total Students</div>
        <div class="mp-c-sub">Department Students</div>
        <div class="mp-c-val"><?= (int)$totalStudents ?></div>
      </a>
      <a href="<?= e($studentResultUrl) ?>" class="mp-color-link mp-c-res">
        <div class="mp-c-title">5. Student Result</div>
        <div class="mp-c-sub">Approve &amp; Edit Results</div>
        <div class="mp-c-val"><?= (int)$totalResults ?></div>
      </a>
    </div>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById("headMenuBtn");
      const closeBtn = document.getElementById("headDrawerClose");
      const drawer = document.getElementById("headDrawer");
      const backdrop = document.getElementById("headDrawerBackdrop");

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
