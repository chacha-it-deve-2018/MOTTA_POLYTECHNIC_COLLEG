<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$errors = [];

// Export CSV when requested
if (isset($_GET["export"]) && $_GET["export"] === "dept_csv") {
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"motta_poly_department_report_" . date("Ymd") . ".csv\"");
    $out = fopen("php://output", "w");
    if ($out) {
        fputcsv($out, ["Department Code", "Department Name", "Students", "Lecturers", "Courses", "Paid Revenue (ETB)"]);
        $qCsv = $conn->query("
            SELECT d.code, d.name,
                   (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND LOWER(TRIM(u.role)) = 'student') AS stu_cnt,
                   (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND LOWER(TRIM(u.role)) IN ('lecturer', 'head', 'department_head')) AS lec_cnt,
                   (SELECT COUNT(*) FROM courses c WHERE c.department_id = d.id) AS crs_cnt,
                   (SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN users u2 ON u2.id = p.student_id WHERE u2.department_id = d.id AND LOWER(TRIM(p.status)) = 'paid') AS paid_amt
            FROM departments d
            ORDER BY d.name ASC
        ");
        if ($qCsv) {
            while ($row = $qCsv->fetch_assoc()) {
                fputcsv($out, [
                    $row["code"] ?? "N/A",
                    $row["name"] ?? "",
                    (int)($row["stu_cnt"] ?? 0),
                    (int)($row["lec_cnt"] ?? 0),
                    (int)($row["crs_cnt"] ?? 0),
                    number_format((float)($row["paid_amt"] ?? 0), 2, ".", ""),
                ]);
            }
        }
        fclose($out);
    }
    exit;
}

// Summary KPIs
$kpi = [
    "students" => 0,
    "lecturers" => 0,
    "courses" => 0,
    "registrations_approved" => 0,
    "registrations_pending" => 0,
    "attendance_total" => 0,
    "paid_total" => 0.00,
    "pending_total" => 0.00,
];

$qU = $conn->query("SELECT LOWER(TRIM(role)) AS r_role, COUNT(*) AS cnt FROM users GROUP BY LOWER(TRIM(role))");
if ($qU) {
    while ($r = $qU->fetch_assoc()) {
        $rk = (string)($r["r_role"] ?? "");
        if ($rk === "student") $kpi["students"] = (int)$r["cnt"];
        if (in_array($rk, ["lecturer", "head", "department_head"], true)) $kpi["lecturers"] += (int)$r["cnt"];
    }
} else {
    $errors[] = "User counts query failed: " . $conn->error;
}

$qC = $conn->query("SELECT COUNT(*) AS cnt FROM courses");
if ($qC && ($r = $qC->fetch_assoc())) $kpi["courses"] = (int)$r["cnt"];

$qR = $conn->query("SELECT LOWER(TRIM(status)) AS r_status, COUNT(*) AS cnt FROM registrations GROUP BY LOWER(TRIM(status))");
if ($qR) {
    while ($r = $qR->fetch_assoc()) {
        if (($r["r_status"] ?? "") === "approved") $kpi["registrations_approved"] = (int)$r["cnt"];
        if (($r["r_status"] ?? "") === "pending") $kpi["registrations_pending"] = (int)$r["cnt"];
    }
}

$qA = $conn->query("SELECT COUNT(*) AS cnt FROM attendance");
if ($qA && ($r = $qA->fetch_assoc())) $kpi["attendance_total"] = (int)$r["cnt"];

$qP = $conn->query("SELECT LOWER(TRIM(status)) AS p_status, COALESCE(SUM(amount), 0) AS amt FROM payments GROUP BY LOWER(TRIM(status))");
if ($qP) {
    while ($r = $qP->fetch_assoc()) {
        if (($r["p_status"] ?? "") === "paid") $kpi["paid_total"] = (float)$r["amt"];
        if (($r["p_status"] ?? "") === "pending") $kpi["pending_total"] = (float)$r["amt"];
    }
}

$deptRows = [];
$qDeptRep = $conn->query("
    SELECT d.id, d.code, d.name,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND LOWER(TRIM(u.role)) = 'student') AS stu_cnt,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND LOWER(TRIM(u.role)) IN ('lecturer', 'head', 'department_head')) AS lec_cnt,
           (SELECT COUNT(*) FROM courses c WHERE c.department_id = d.id) AS crs_cnt,
           (SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN users u2 ON u2.id = p.student_id WHERE u2.department_id = d.id AND LOWER(TRIM(p.status)) = 'paid') AS paid_amt
    FROM departments d
    ORDER BY d.name ASC
");
if ($qDeptRep) {
    while ($r = $qDeptRep->fetch_assoc()) {
        $deptRows[] = $r;
    }
} else {
    $errors[] = "Department report query failed: " . $conn->error;
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "A"), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>System Reports — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-rep-head {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 14px;
    }
    .mp-rep-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
    }
    .mp-rep-actions .mp-btn {
      width: 100%;
      box-sizing: border-box;
      text-align: center;
    }
    .mp-kpi-stack {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-kpi-card {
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
    .mp-kpi-card.k-sky    { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-kpi-card.k-purple { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-kpi-card.k-amber  { border-left-color: #d97706; background: #fffbeb; }
    .mp-kpi-card.k-rose   { border-left-color: #e11d48; background: #fff1f2; }
    .mp-kpi-card.k-teal   { border-left-color: #0d9488; background: #f0fdfa; }
    .mp-kpi-card.k-indigo { border-left-color: #4f46e5; background: #eef2ff; }
    .mp-kpi-card.k-orange { border-left-color: #ea580c; background: #fff7ed; }
    .mp-kpi-lbl { font-size: 12px; font-weight: 700; color: #334155; }
    .mp-kpi-val { font-size: 20px; font-weight: 800; color: #0f172a; }
    .mp-code-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      background: #ffffff;
      color: #065f46;
      border: 1px solid #86efac;
      font-weight: 800;
      font-size: 11px;
    }
    .mp-dept-rep-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-dept-rep-item {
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
    .mp-dept-rep-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-dept-rep-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-dept-rep-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-dept-rep-meta {
      font-size: 12px;
      color: #0f172a;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    @media print {
      .mp-nav, .mp-logout-btn, .no-print { display: none !important; }
      body { background: #ffffff; }
      .mp-card { box-shadow: none; border: 1px solid #cbd5e1; }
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
  section,
  .mp-card {
    background: var(--mp-card-bg) !important;
    background-color: var(--mp-card-bg) !important;
    border-color: var(--mp-border) !important;
    box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22) !important;
    padding: 14px 12px !important;
    box-sizing: border-box !important;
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
      <a href="courses.php" class="mp-adm-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link active"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Institutional &amp; Financial Reports</div>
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
    <a href="courses.php">Courses</a>
    <a href="payments.php">Payments</a>
    <a href="reports.php" class="active">Reports</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>

    <section class="mp-card">
      <div class="mp-rep-head">
        <div>
          <h2 style="margin:0;">Executive Summary Report</h2>
          <div style="font-size:12px;color:#475569;margin-top:4px;">
            Generated on <?= e(date("F d, Y — H:i")) ?> from <strong>chalachew_poly</strong>
          </div>
        </div>
        <div class="mp-rep-actions no-print">
          <a href="reports.php?export=dept_csv" class="mp-btn mp-btn-blue">Export CSV</a>
          <button type="button" onclick="window.print();" class="mp-btn">Print Report</button>
        </div>
      </div>

      <div class="mp-kpi-stack">
        <div class="mp-kpi-card">
          <div class="mp-kpi-lbl">Total Students</div>
          <div class="mp-kpi-val"><?= number_format($kpi["students"]) ?></div>
        </div>
        <div class="mp-kpi-card k-sky">
          <div class="mp-kpi-lbl">Total Lecturers &amp; Heads</div>
          <div class="mp-kpi-val"><?= number_format($kpi["lecturers"]) ?></div>
        </div>
        <div class="mp-kpi-card k-purple">
          <div class="mp-kpi-lbl">Total Courses</div>
          <div class="mp-kpi-val"><?= number_format($kpi["courses"]) ?></div>
        </div>
        <div class="mp-kpi-card k-teal">
          <div class="mp-kpi-lbl">Approved Registrations</div>
          <div class="mp-kpi-val"><?= number_format($kpi["registrations_approved"]) ?></div>
        </div>
        <div class="mp-kpi-card k-amber">
          <div class="mp-kpi-lbl">Pending Registrations</div>
          <div class="mp-kpi-val"><?= number_format($kpi["registrations_pending"]) ?></div>
        </div>
        <div class="mp-kpi-card k-indigo">
          <div class="mp-kpi-lbl">Attendance Logs</div>
          <div class="mp-kpi-val"><?= number_format($kpi["attendance_total"]) ?></div>
        </div>
        <div class="mp-kpi-card k-rose">
          <div class="mp-kpi-lbl">Collected Tuition (ETB)</div>
          <div class="mp-kpi-val"><?= number_format($kpi["paid_total"], 2) ?></div>
        </div>
        <div class="mp-kpi-card k-orange">
          <div class="mp-kpi-lbl">Pending Dues (ETB)</div>
          <div class="mp-kpi-val"><?= number_format($kpi["pending_total"], 2) ?></div>
        </div>
      </div>
    </section>

    <section class="mp-card">
      <div class="mp-rep-head">
        <h3 style="margin:0;">Department-by-Department Breakdown</h3>
        <input type="text" id="repFilter" class="mp-input no-print" placeholder="Filter department...">
      </div>

      <div class="mp-dept-rep-list" id="deptReportList">
        <?php if (empty($deptRows)): ?>
          <div class="mp-dept-rep-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No department records available.
          </div>
        <?php else: ?>
          <?php foreach ($deptRows as $dr): ?>
            <div class="mp-dept-rep-item">
              <div class="mp-dept-rep-top">
                <strong style="font-size:14px;color:#0f172a;"><?= e($dr["name"]) ?></strong>
                <span class="mp-code-pill"><?= e($dr["code"] ?: "N/A") ?></span>
              </div>
              <div class="mp-dept-rep-meta">
                <div><strong>Students:</strong> <?= (int)($dr["stu_cnt"] ?? 0) ?></div>
                <div><strong>Lecturers &amp; Heads:</strong> <?= (int)($dr["lec_cnt"] ?? 0) ?></div>
                <div><strong>Courses:</strong> <?= (int)($dr["crs_cnt"] ?? 0) ?></div>
                <div><strong>Paid Revenue:</strong> <?= number_format((float)($dr["paid_amt"] ?? 0), 2) ?> ETB</div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const inp = document.getElementById("repFilter");
      const list = document.getElementById("deptReportList");
      if (!inp || !list) return;
      inp.addEventListener("input", function () {
        const q = this.value.trim().toLowerCase();
        list.querySelectorAll(".mp-dept-rep-item").forEach(function (item) {
          item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
        });
      });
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
