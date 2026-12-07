<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["registrar"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$filterYear    = trim((string)($_GET["year_level"] ?? ""));
$filterSem     = trim((string)($_GET["semester"] ?? ""));
$filterSection = trim((string)($_GET["section"] ?? ""));

$where  = ["LOWER(COALESCE(r.grade_status, '')) = 'approved'"];
$types  = "";
$params = [];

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
    ORDER BY u.year_level ASC, r.semester ASC, u.section ASC, u.full_name ASC, c.code ASC
";

$rows = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    if ($types !== "") {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    $stmt->close();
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
  <title>Registrar Student Results — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-deep: #064e3b;
      --mp-emerald-soft: #ecfdf5;
      --mp-slate-900: #0f172a;
      --mp-border: #cbd5e1;
      --mp-bg: #f1f5f9;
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
    .mp-center-brand { display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; }
    .mp-center-logo { width: 44px; height: 44px; border-radius: 50%; object-fit: cover; border: 2px solid #ffffff; margin-bottom: 3px; }
    .mp-center-title { margin: 0; font-size: 15px; font-weight: 800; }
    .mp-center-sub { font-size: 11px; color: #d1fae5; }
    .mp-top-right { display: flex; align-items: center; gap: 8px; }
    .mp-drawer-backdrop { display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); z-index: 120; }
    .mp-drawer-backdrop.open { display: block; }
    .mp-drawer {
      position: fixed; top: 0; left: -300px; width: 280px; max-width: 85vw; height: 100vh;
      background: linear-gradient(180deg, #065f46 0%, #064e3b 100%); color: #ffffff; z-index: 130;
      padding: 20px 16px; box-sizing: border-box; transition: left 0.24s ease;
      display: flex; flex-direction: column; gap: 14px; overflow-y: auto;
    }
    .mp-drawer.open { left: 0; }
    .mp-drawer-top { display: flex; justify-content: flex-end; }
    .mp-drawer-close { background: rgba(255,255,255,0.15); color: #fff; border: 1px solid rgba(255,255,255,0.3); border-radius: 8px; padding: 4px 10px; font-size: 14px; font-weight: 700; cursor: pointer; }
    .mp-drawer-profile { display: flex; flex-direction: column; align-items: center; text-align: center; padding-bottom: 12px; border-bottom: 1px solid rgba(255,255,255,0.18); }
    .mp-drawer-avatar { width: 72px; height: 72px; border-radius: 50%; object-fit: cover; border: 3px solid #f59e0b; background: #047857; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 800; margin-bottom: 8px; }
    .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
    .mp-drawer-link { display: flex; justify-content: space-between; align-items: center; padding: 11px 14px; border-radius: 10px; text-decoration: none; color: #ecfdf5; font-weight: 700; font-size: 14px; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.14); }
    .mp-drawer-link.active, .mp-drawer-link:hover { background: #ffffff; color: #065f46; }
    .mp-sr-card {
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
    .mp-sr-card.c-emerald { border-left-color: #059669; }
    .mp-sr-form {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-sr-field { display: flex; flex-direction: column; gap: 5px; }
    .mp-sr-field label { font-size: 13px; font-weight: 700; color: #1e293b; }
    .mp-sr-field select,
    .mp-sr-field input {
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
    .mp-sr-field select:focus,
    .mp-sr-field input:focus {
      outline: none;
      border-color: var(--mp-emerald);
      box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.14);
    }
    .mp-sr-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 4px;
    }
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
    .mp-sr-head {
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
    .mp-final-badge {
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
    .mp-sr-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-sr-item {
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
    .mp-sr-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-sr-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-sr-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-sr-meta {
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
      <a href="dashboard.php" class="mp-drawer-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="admissions.php" class="mp-drawer-link"><span>Admissions</span><span>&rsaquo;</span></a>
      <a href="approvals.php" class="mp-drawer-link"><span>Approvals</span><span>&rsaquo;</span></a>
      <a href="studentresul.php" class="mp-drawer-link active"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="regMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Registrar Final Student Results</div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <section class="mp-sr-card">
      <h2 style="margin-top:0;margin-bottom:12px;">Filter Final Results</h2>
      <form method="GET" action="studentresul.php" class="mp-sr-form">
        <div class="mp-sr-field">
          <label for="sr_year">Year</label>
          <select id="sr_year" name="year_level">
            <option value="">All Years</option>
            <?php foreach (["1st Year","2nd Year","3rd Year","4th Year","1","2","3","4"] as $yr): ?>
              <option value="<?= e($yr) ?>" <?= $filterYear === $yr ? "selected" : "" ?>><?= e($yr) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-sr-field">
          <label for="sr_sem">Semester</label>
          <select id="sr_sem" name="semester">
            <option value="">All Semesters</option>
            <?php foreach (["1st Semester","2nd Semester"] as $sm): ?>
              <option value="<?= e($sm) ?>" <?= $filterSem === $sm ? "selected" : "" ?>><?= e($sm) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-sr-field">
          <label for="sr_sec">Section</label>
          <input id="sr_sec" type="text" name="section" value="<?= e($filterSection) ?>" placeholder="e.g. Section 1">
        </div>

        <div class="mp-sr-actions">
          <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Filter Results</button>
          <a href="studentresul.php" class="mp-btn-reset">Reset</a>
        </div>
      </form>
    </section>

    <section class="mp-sr-card c-emerald">
      <div class="mp-sr-head">
        <h3 style="margin:0;">Final Student Results Archive (<?= count($rows) ?>)</h3>
        <span class="mp-final-badge">Finalized Results</span>
      </div>

      <div class="mp-sr-list">
        <?php if (empty($rows)): ?>
          <div class="mp-sr-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No finalized student results match your filter.
          </div>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <div class="mp-sr-item">
              <div class="mp-sr-top">
                <strong style="font-size:14px;color:#0f172a;"><?= e($r["student_name"]) ?></strong>
                <span class="mp-final-badge">COMPLETED (FINAL)</span>
              </div>

              <div class="mp-sr-top">
                <span class="mp-grade-pill"><?= e((string)($r["score"] ?? "—")) ?> / <?= e((string)($r["grade"] ?? "—")) ?></span>
                <strong style="font-size:13px;color:#0f172a;"><?= e($r["course_code"]) ?></strong>
              </div>

              <div class="mp-sr-meta">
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
