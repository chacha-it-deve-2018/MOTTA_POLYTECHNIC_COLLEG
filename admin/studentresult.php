<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$filterDeptId  = (int)($_GET["department_id"] ?? 0);
$filterYear    = trim((string)($_GET["year_level"] ?? ""));
$filterSem     = trim((string)($_GET["semester"] ?? ""));
$filterSection = trim((string)($_GET["section"] ?? ""));

$departments = [];
$resD = $conn->query("SELECT id, name FROM departments ORDER BY name ASC");
if ($resD) {
    while ($dRow = $resD->fetch_assoc()) {
        $departments[] = $dRow;
    }
}

$where  = ["LOWER(COALESCE(r.grade_status, '')) = 'approved'"];
$types  = "";
$params = [];

if ($filterDeptId > 0) {
    $where[]  = "c.department_id = ?";
    $types   .= "i";
    $params[] = $filterDeptId;
}
if ($filterYear !== "") {
    $where[]  = "u.year_level = ?";
    $types   .= "s";
    $params[] = $filterYear;
}
if ($filterSem !== "") {
    $where[]  = "r.semester = ?";
    $types   .= "s";
    $params[] = $filterSem;
}
if ($filterSection !== "") {
    $where[]  = "u.section LIKE ?";
    $types   .= "s";
    $params[] = "%" . $filterSection . "%";
}

$sql = "
    SELECT r.id AS reg_id, r.score, r.grade, r.grade_status, r.semester,
           u.full_name AS student_name, u.year_level, u.section,
           c.code AS course_code, c.title AS course_title,
           d.name AS dept_name, l.full_name AS lecturer_name
    FROM registrations r
    JOIN users u ON u.id = r.student_id
    JOIN courses c ON c.id = r.course_id
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN users l ON l.id = c.lecturer_id
    WHERE " . implode(" AND ", $where) . "
    ORDER BY d.name ASC, u.year_level ASC, u.full_name ASC, c.code ASC
";

$results = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    if ($types !== "") {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $results[] = $row;
        }
    }
    $stmt->close();
}

$adminName = (string)($user["full_name"] ?? "Admin");
$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($adminName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Completed Student Results — Motta Polytechnic College</title>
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
    .mp-res-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #0284c7;
      border-radius: 14px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      margin-bottom: 14px;
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-res-card.c-emerald { border-left-color: #059669; }
    .mp-filter-form {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-filter-field { display: flex; flex-direction: column; gap: 5px; }
    .mp-filter-field label { font-size: 13px; font-weight: 700; color: #1e293b; }
    .mp-filter-field select,
    .mp-filter-field input {
      width: 100%;
      max-width: 100%;
      padding: 9px 12px;
      border: 1px solid var(--mp-border);
      border-radius: 8px;
      font-size: 14px;
      background: #f8fafc;
      color: #0f172a;
      box-sizing: border-box;
    }
    .mp-filter-field select:focus,
    .mp-filter-field input:focus {
      outline: none;
      border-color: var(--mp-emerald);
      box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.14);
    }
    .mp-filter-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 4px;
    }
    .mp-btn-filter {
      background: #0284c7;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 10px 16px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-filter:hover { background: #0369a1; }
    .mp-btn-reset {
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      padding: 9px 14px;
      font-size: 13px;
      font-weight: 700;
      text-decoration: none;
      text-align: center;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-reset:hover { background: #e2e8f0; }
    .mp-res-head {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 8px;
      margin-bottom: 12px;
    }
    .mp-grade-pill {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 8px;
      background: #ffffff;
      color: #1e40af;
      border: 1px solid #93c5fd;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-done-badge {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      background: var(--mp-emerald-soft);
      color: var(--mp-emerald-dark);
      border: 1px solid #86efac;
      font-size: 11px;
      font-weight: 800;
      letter-spacing: 0.4px;
    }
    .mp-res-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-res-item {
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
    .mp-res-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-res-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-res-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-res-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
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
    gap: 12px !important;
    padding: 12px 14px !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 90 !important;
  }
  header.mp-header .mp-header-brand {
    flex-direction: column !important;
    justify-content: center !important;
    text-align: center !important;
    gap: 4px !important;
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
      <a href="courses.php" class="mp-adm-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link active"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Completed Student Results Archive</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($adminName) ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="students.php">Students</a>
    <a href="lecturers.php">Lecturers</a>
    <a href="departments.php">Departments</a>
    <a href="courses.php">Courses</a>
    <a href="payments.php">Payments</a>
    <a href="reports.php">Reports</a>
    <a href="studentresult.php" class="active">Student Results</a>
  </nav>

  <main class="mp-container">
    <section class="mp-res-card">
      <h2 style="margin-top:0;margin-bottom:12px;">Filter Completed Results</h2>
      <form method="GET" action="studentresult.php" class="mp-filter-form">
        <div class="mp-filter-field">
          <label for="res_dept">Department</label>
          <select id="res_dept" name="department_id">
            <option value="0">All Departments</option>
            <?php foreach ($departments as $d): ?>
              <option value="<?= (int)$d["id"] ?>" <?= $filterDeptId === (int)$d["id"] ? "selected" : "" ?>><?= e($d["name"]) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-filter-field">
          <label for="res_year">Year</label>
          <select id="res_year" name="year_level">
            <option value="">All Years</option>
            <?php foreach (["1st Year","2nd Year","3rd Year","4th Year","1","2","3","4"] as $yr): ?>
              <option value="<?= e($yr) ?>" <?= $filterYear === $yr ? "selected" : "" ?>><?= e($yr) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-filter-field">
          <label for="res_sem">Semester</label>
          <select id="res_sem" name="semester">
            <option value="">All Semesters</option>
            <?php foreach (["1st Semester","2nd Semester"] as $sm): ?>
              <option value="<?= e($sm) ?>" <?= $filterSem === $sm ? "selected" : "" ?>><?= e($sm) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-filter-field">
          <label for="res_sec">Section</label>
          <input id="res_sec" type="text" name="section" value="<?= e($filterSection) ?>" placeholder="e.g. Section 1">
        </div>

        <div class="mp-filter-actions">
          <button type="submit" class="mp-btn-filter">Filter Results</button>
          <a href="studentresult.php" class="mp-btn-reset">Reset</a>
        </div>
      </form>
    </section>

    <section class="mp-res-card c-emerald">
      <div class="mp-res-head">
        <h3 style="margin:0;">Completed Student Results (<?= count($results) ?>)</h3>
        <span class="mp-done-badge">Approved Archive</span>
      </div>

      <div class="mp-res-list">
        <?php if (empty($results)): ?>
          <div class="mp-res-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No completed results found for this filter.
          </div>
        <?php else: ?>
          <?php foreach ($results as $r): ?>
            <div class="mp-res-item">
              <div class="mp-res-top">
                <strong style="font-size:14px;color:#0f172a;"><?= e($r["student_name"]) ?></strong>
                <span class="mp-done-badge">COMPLETED</span>
              </div>

              <div class="mp-res-top">
                <span class="mp-grade-pill"><?= e((string)($r["score"] ?? "—")) ?> / <?= e((string)($r["grade"] ?? "—")) ?></span>
                <strong style="font-size:13px;color:#0f172a;"><?= e($r["course_code"]) ?></strong>
              </div>

              <div class="mp-res-meta">
                <div><strong>Course:</strong> <?= e($r["course_title"]) ?></div>
                <div><strong>Department:</strong> <?= e($r["dept_name"] ?: "—") ?></div>
                <div><strong>Year / Sem / Sec:</strong> <?= e((string)($r["year_level"] ?? "-")) ?> / <?= e((string)($r["semester"] ?? "-")) ?> / <?= e((string)($r["section"] ?? "-")) ?></div>
                <div><strong>Lecturer:</strong> <?= e($r["lecturer_name"] ?: "—") ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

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
