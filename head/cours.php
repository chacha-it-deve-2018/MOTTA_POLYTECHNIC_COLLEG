<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["head", "department_head"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$errors = [];
$success = "";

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

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_head_course"])) {
    $cCode = strtoupper(trim((string)($_POST["course_code"] ?? "")));
    $cTitle = trim((string)($_POST["course_title"] ?? ""));
    $cYear = trim((string)($_POST["year_level"] ?? ""));
    $cSem = trim((string)($_POST["semester"] ?? ""));
    $cCredits = max(1, min(10, (int)($_POST["credit_hours"] ?? 3)));
    $cLecId = (int)($_POST["lecturer_id"] ?? 0);

    if ($headDeptId <= 0) {
        $errors[] = "Your Head account does not have a department assigned.";
    }
    if ($cCode === "" || $cTitle === "" || $cYear === "" || $cSem === "") {
        $errors[] = "Please enter Course Code, Course Title, Year Level, and Semester.";
    }

    if (empty($errors)) {
        $lecVal = $cLecId > 0 ? $cLecId : null;
        $stAdd = $conn->prepare("INSERT INTO courses (code, title, department_id, year_level, semester, credit_hours, lecturer_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($stAdd) {
            $stAdd->bind_param("ssissii", $cCode, $cTitle, $headDeptId, $cYear, $cSem, $cCredits, $lecVal);
            if ($stAdd->execute()) {
                $success = "Course {$cCode} ({$cTitle}) added for {$headDeptName} — {$cYear}, {$cSem}.";
            } else {
                $errors[] = "Failed to add course: " . $stAdd->error;
            }
            $stAdd->close();
        } else {
            $errors[] = "Database error preparing course insert: " . $conn->error;
        }
    }
}

$allLecturers = [];
$resAl = $headDeptId > 0
    ? $conn->query("SELECT id, full_name FROM users WHERE LOWER(TRIM(role)) IN ('lecturer', 'head', 'department_head') AND department_id = " . (int)$headDeptId . " ORDER BY full_name ASC")
    : $conn->query("SELECT id, full_name FROM users WHERE LOWER(TRIM(role)) IN ('lecturer', 'head', 'department_head') ORDER BY full_name ASC");
if ($resAl) { while ($lRow = $resAl->fetch_assoc()) { $allLecturers[] = $lRow; } }

$courses = [];
$sqlC = $headDeptId > 0
    ? "SELECT c.id, c.code, c.title, c.year_level, c.semester, c.credit_hours, u.full_name AS lecturer_name
       FROM courses c
       LEFT JOIN users u ON u.id = c.lecturer_id
       WHERE c.department_id = " . (int)$headDeptId . "
       ORDER BY c.id DESC"
    : "SELECT c.id, c.code, c.title, c.year_level, c.semester, c.credit_hours, u.full_name AS lecturer_name
       FROM courses c
       LEFT JOIN users u ON u.id = c.lecturer_id
       ORDER BY c.id DESC";
if ($resC = $conn->query($sqlC)) {
    while ($rowC = $resC->fetch_assoc()) { $courses[] = $rowC; }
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
  <title>Add Course — Motta Polytechnic College</title>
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
    main.mp-container { background: transparent !important; box-sizing: border-box; width: 100%; max-width: 100%; overflow-x: hidden; }
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
      background-color: #047857 !important;
      color: #ffffff;
      padding: 12px 16px;
      display: grid;
      grid-template-columns: auto 1fr auto;
      align-items: center;
      gap: 10px;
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
    .mp-center-brand { display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; min-width: 0; }
    .mp-center-logo { width: 44px; height: 44px; border-radius: 50%; object-fit: cover; border: 2px solid #ffffff; margin-bottom: 3px; }
    .mp-center-title { margin: 0; font-size: 15px; font-weight: 800; line-height: 1.2; }
    .mp-center-sub { font-size: 11px; color: #d1fae5; }
    .mp-top-right { display: flex; align-items: center; gap: 8px; }
    .mp-drawer-backdrop { display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); z-index: 120; }
    .mp-drawer-backdrop.open { display: block; }
    .mp-drawer {
      position: fixed; top: 0; left: -300px; width: 280px; max-width: 85vw; height: 100vh;
      background: linear-gradient(180deg, #065f46 0%, #064e3b 100%); color: #ffffff; z-index: 130;
      padding: 20px 16px; box-sizing: border-box; transition: left 0.24s ease; display: flex; flex-direction: column; gap: 14px; overflow-y: auto;
    }
    .mp-drawer.open { left: 0; }
    .mp-drawer-top { display: flex; justify-content: flex-end; }
    .mp-drawer-close { background: rgba(255, 255, 255, 0.15); color: #ffffff; border: 1px solid rgba(255, 255, 255, 0.3); border-radius: 8px; padding: 4px 10px; font-size: 14px; font-weight: 700; cursor: pointer; }
    .mp-drawer-profile { display: flex; flex-direction: column; align-items: center; text-align: center; padding-bottom: 12px; border-bottom: 1px solid rgba(255, 255, 255, 0.18); }
    .mp-drawer-avatar { width: 72px; height: 72px; border-radius: 50%; object-fit: cover; border: 3px solid #f59e0b; background: #047857; color: #ffffff; display: inline-flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 800; margin-bottom: 8px; }
    .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
    .mp-drawer-link { display: flex; justify-content: space-between; align-items: center; padding: 11px 14px; border-radius: 10px; text-decoration: none; color: #ecfdf5; font-weight: 700; font-size: 14px; background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.14); }
    .mp-drawer-link.active, .mp-drawer-link:hover { background: #ffffff; color: #065f46; }
    section.mp-card { background: var(--mp-head-card) !important; border-color: var(--mp-head-border) !important; box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1) !important; box-sizing: border-box; max-width: 100%; overflow-x: hidden; }
    .mp-form-stack { display: flex; flex-direction: column; gap: 10px; }
    .mp-badge { padding: 3px 8px; border-radius: 999px; font-size: 11px; font-weight: 800; display: inline-block; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-badge-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-purple { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
    .mp-course-list { display: flex; flex-direction: column; gap: 10px; }
    .mp-course-item {
      border: 1px solid #cbd5e1; border-left: 5px solid #059669; border-radius: 10px; padding: 12px;
      background: #ecfdf5; display: flex; flex-direction: column; gap: 6px; box-sizing: border-box;
    }
    .mp-course-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-course-item:nth-child(3n) { border-left-color: #7c3aed; background: #f5f3ff; }
    @media (max-width: 768px) {
      main.mp-container { padding: 10px 8px !important; }
      section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
      .mp-form-stack .mp-input, .mp-form-stack select, .mp-form-stack input, .mp-form-stack button {
        width: 100% !important; max-width: 100% !important; box-sizing: border-box !important;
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
      <a href="dashboard.php" class="mp-drawer-link"><span>1. Dashboard</span><span>&rsaquo;</span></a>
      <a href="cours.php" class="mp-drawer-link active"><span>2. Add Course</span><span>&rsaquo;</span></a>
      <a href="lecture.php" class="mp-drawer-link"><span>3. Lecturers</span><span>&rsaquo;</span></a>
      <a href="students.php" class="mp-drawer-link"><span>4. Total Students</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="headMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Add Course — <?= e($headDeptName) ?></div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err"><?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if ($success !== ""): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <section class="mp-card">
      <h2 style="margin-top:0;">Add New Course (<?= e($headDeptName) ?>)</h2>
      <form method="POST" action="cours.php" class="mp-form-stack">
        <input type="hidden" name="add_head_course" value="1">
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Course Code *</label>
          <input type="text" name="course_code" class="mp-input" placeholder="e.g. IT-301" required>
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Course Title *</label>
          <input type="text" name="course_title" class="mp-input" placeholder="e.g. Database Systems" required>
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Year Level *</label>
          <select name="year_level" class="mp-input" required>
            <option value="1st Year">1st Year</option>
            <option value="2nd Year">2nd Year</option>
            <option value="3rd Year">3rd Year</option>
            <option value="4th Year">4th Year</option>
          </select>
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Semester *</label>
          <select name="semester" class="mp-input" required>
            <option value="1st Semester">1st Semester</option>
            <option value="2nd Semester">2nd Semester</option>
          </select>
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Credit Hours *</label>
          <input type="number" name="credit_hours" class="mp-input" value="3" min="1" max="10" required>
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Assign Lecturer</label>
          <select name="lecturer_id" class="mp-input">
            <option value="0">-- Assign Later --</option>
            <?php foreach ($allLecturers as $l): ?>
              <option value="<?= (int)$l["id"] ?>"><?= e($l["full_name"]) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button type="submit" class="mp-btn mp-btn-blue">Save Course</button>
      </form>
    </section>

    <section class="mp-card">
      <h3 style="margin-top:0;">Department Courses (<?= count($courses) ?>)</h3>
      <div class="mp-course-list">
        <?php if (empty($courses)): ?>
          <div class="mp-course-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">No courses added yet.</div>
        <?php else: ?>
          <?php foreach ($courses as $c): ?>
            <div class="mp-course-item">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                <strong style="font-size:14px;"><?= e($c["code"]) ?> — <?= e($c["title"]) ?></strong>
                <span class="mp-badge mp-badge-ok"><?= (int)$c["credit_hours"] ?> Cr</span>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <span class="mp-badge mp-badge-info"><?= e($c["year_level"] ?: "—") ?></span>
                <span class="mp-badge mp-badge-purple"><?= e($c["semester"] ?: "—") ?></span>
              </div>
              <div style="font-size:12px;color:#334155;">
                <strong>Lecturer:</strong> <?= e($c["lecturer_name"] ?: "Unassigned") ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById("headMenuBtn");
      const closeBtn = document.getElementById("headDrawerClose");
      const drawer = document.getElementById("headDrawer");
      const backdrop = document.getElementById("headDrawerBackdrop");
      function openMenu() { if (drawer) drawer.classList.add("open"); if (backdrop) backdrop.classList.add("open"); }
      function closeMenu() { if (drawer) drawer.classList.remove("open"); if (backdrop) backdrop.classList.remove("open"); }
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
