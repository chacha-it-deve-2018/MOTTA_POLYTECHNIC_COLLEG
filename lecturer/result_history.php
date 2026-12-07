<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["lecturer", "head", "department_head", "admin"], "../login.php");

$lecturerId   = (int)($user["id"] ?? 0);
$lecturerName = (string)($user["full_name"] ?? "Lecturer");
$roleLower    = strtolower(trim((string)($user["role"] ?? "lecturer")));
$isPrivileged = in_array($roleLower, ["head", "department_head", "admin"], true);

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$hasHistTable = false;
$resHistTbl = $conn->query("SHOW TABLES LIKE 'result_history'");
if ($resHistTbl && $resHistTbl->num_rows > 0) {
    $hasHistTable = true;
}

$hasRegTable = false;
$resRegTbl = $conn->query("SHOW TABLES LIKE 'registrations'");
if ($resRegTbl && $resRegTbl->num_rows > 0) {
    $hasRegTable = true;
}

$histCols = [];
if ($hasHistTable) {
    $resCols = $conn->query("SHOW COLUMNS FROM result_history");
    if ($resCols) {
        while ($cRow = $resCols->fetch_assoc()) {
            $colName = (string)($cRow["Field"] ?? "");
            if ($colName !== "") {
                $histCols[$colName] = true;
            }
        }
    }
}

if ($hasHistTable && $hasRegTable && !empty($histCols)) {
    $insertCols = [];
    $selectExprs = [];

    $colMap = [
        "registration_id" => "r.id",
        "student_id"      => "u.id",
        "student_id_no"   => "COALESCE(u.student_id_no, '')",
        "student_name"    => "COALESCE(u.full_name, '')",
        "course_id"       => "c.id",
        "course_code"     => "COALESCE(c.code, '')",
        "course_title"    => "COALESCE(c.title, '')",
        "lecturer_id"     => "c.lecturer_id",
        "lecturer_name"   => "COALESCE(l.full_name, ?)",
        "department_id"   => "c.department_id",
        "department_name" => "COALESCE(d.name, '')",
        "year_level"      => "COALESCE(u.year_level, '')",
        "semester"        => "COALESCE(r.semester, c.semester, '')",
        "section"         => "COALESCE(u.section, '')",
        "score"           => "r.score",
        "grade"           => "r.grade",
    ];

    foreach ($colMap as $col => $expr) {
        if (isset($histCols[$col])) {
            $insertCols[]  = "`{$col}`";
            $selectExprs[] = $expr;
        }
    }

    if (!empty($insertCols) && isset($histCols["registration_id"])) {
        $syncSql = "
            INSERT INTO result_history (" . implode(", ", $insertCols) . ")
            SELECT " . implode(", ", $selectExprs) . "
            FROM registrations r
            JOIN users u ON u.id = r.student_id
            JOIN courses c ON c.id = r.course_id
            LEFT JOIN departments d ON d.id = c.department_id
            LEFT JOIN users l ON l.id = c.lecturer_id
            WHERE LOWER(TRIM(COALESCE(r.grade_status, ''))) IN ('submitted', 'approved')
              AND r.score IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM result_history h2 WHERE h2.registration_id = r.id
              )
        ";
        if (!$isPrivileged) {
            $syncSql .= " AND c.lecturer_id = ?";
        }

        $stSync = $conn->prepare($syncSql);
        if ($stSync) {
            if (isset($histCols["lecturer_name"]) && !$isPrivileged) {
                $stSync->bind_param("si", $lecturerName, $lecturerId);
            } elseif (isset($histCols["lecturer_name"]) && $isPrivileged) {
                $stSync->bind_param("s", $lecturerName);
            } elseif (!$isPrivileged) {
                $stSync->bind_param("i", $lecturerId);
            }
            $stSync->execute();
            $stSync->close();
        }
    }
}

$rows = [];
if ($hasHistTable) {
    $histSql = "
        SELECT h.*, COALESCE(NULLIF(TRIM(r.grade_status), ''), 'submitted') AS grade_status
        FROM result_history h
        LEFT JOIN registrations r ON r.id = h.registration_id
        WHERE (
            LOWER(TRIM(COALESCE(r.grade_status, ''))) IN ('submitted', 'approved', '')
            OR r.id IS NULL
        )
    ";
    if (!$isPrivileged) {
        $histSql .= " AND h.lecturer_id = ?";
    }
    $histSql .= " ORDER BY h.id DESC";

    $stmt = $conn->prepare($histSql);
    if ($stmt) {
        if (!$isPrivileged) {
            $stmt->bind_param("i", $lecturerId);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $bdParts = [];
                if (!empty($row["breakdown_json"])) {
                    $dec = json_decode((string)$row["breakdown_json"], true);
                    if (is_array($dec)) {
                        foreach ($dec as $item) {
                            if (isset($item["label"], $item["max"]) && $item["score"] !== null && $item["score"] !== "") {
                                $bdParts[] = (string)$item["label"] . ": " . (string)$item["score"] . "/" . (string)$item["max"];
                            }
                        }
                    }
                }
                $row["breakdown_summary"] = implode(" | ", $bdParts);
                $rows[] = $row;
            }
        }
        $stmt->close();
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($lecturerName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Result History — Motta Polytechnic College</title>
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
    .mp-badge-info { background:#e0f2fe; color:#075985; border:1px solid #7dd3fc; }
    .mp-badge-purple { background:#ede9fe; color:#5b21b6; border:1px solid #c4b5fd; }

    .mp-hist-list {
      display:flex;
      flex-direction:column;
      gap:10px;
    }
    .mp-hist-line {
      border:1px solid #cbd5e1;
      border-left:5px solid #047857;
      border-radius:10px;
      padding:12px 14px;
      background:#f0fdf4;
      display:flex;
      flex-direction:column;
      gap:6px;
      box-sizing:border-box;
    }
    .mp-hist-line:nth-child(3n+2) {
      border-left-color:#0284c7;
      background:#f0f9ff;
    }
    .mp-hist-line:nth-child(3n) {
      border-left-color:#7c3aed;
      background:#f5f3ff;
    }
    .mp-hist-top {
      display:flex;
      justify-content:space-between;
      align-items:center;
      gap:8px;
      flex-wrap:wrap;
    }
    .mp-hist-badges {
      display:flex;
      flex-wrap:wrap;
      gap:6px;
      align-items:center;
    }
    .mp-hist-meta {
      font-size:12px;
      color:#334155;
      line-height:1.45;
      border-top:1px dashed #cbd5e1;
      padding-top:6px;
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
      <a href="attendance.php" class="mp-lec-link"><span>Attendance</span><span>&rsaquo;</span></a>
      <a href="grades.php" class="mp-lec-link"><span>Grades</span><span>&rsaquo;</span></a>
      <a href="result_history.php" class="mp-lec-link active"><span>Result History</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Submitted &amp; Approved Result History</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($lecturerName) ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="courses.php">My Courses</a>
    <a href="attendance.php">Attendance</a>
    <a href="grades.php">Grades</a>
    <a href="result_history.php" class="active">Result History</a>
  </nav>

  <main class="mp-container">
    <section class="mp-card">
      <h2 style="margin-top:0;">Result History (<?= count($rows) ?>)</h2>
      <div class="mp-hist-list">
        <?php if (empty($rows)): ?>
          <div class="mp-hist-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No result history records yet.
          </div>
        <?php else: ?>
          <?php foreach ($rows as $h): ?>
            <div class="mp-hist-line">
              <div class="mp-hist-top">
                <div>
                  <strong style="font-size:14px;color:#0f172a;"><?= e($h["student_name"] ?? "") ?></strong>
                  <span class="mp-badge mp-badge-info"><?= e($h["student_id_no"] ?? "N/A") ?></span>
                </div>
                <div class="mp-hist-badges">
                  <span class="mp-badge mp-badge-purple"><?= e($h["score"] ?? "") ?> (<?= e($h["grade"] ?? "") ?>)</span>
                  <span class="mp-badge mp-badge-ok"><?= e(strtoupper((string)($h["grade_status"] ?? "submitted"))) ?></span>
                </div>
              </div>
              <div class="mp-hist-meta">
                <div><strong>Course:</strong> <?= e($h["course_code"] ?? "") ?> — <?= e($h["course_title"] ?? "") ?></div>
                <?php if (!empty($h["breakdown_summary"])): ?>
                  <div><strong>Breakdown:</strong> <?= e($h["breakdown_summary"]) ?></div>
                <?php endif; ?>
                <div><strong>Department:</strong> <?= e($h["department_name"] ?? "—") ?> &bull; <strong>Lecturer:</strong> <?= e($h["lecturer_name"] ?? "") ?></div>
                <div><strong>Year:</strong> <?= e($h["year_level"] ?? "—") ?> &bull; <strong>Semester:</strong> <?= e($h["semester"] ?? "—") ?> &bull; <strong>Section:</strong> <?= e($h["section"] ?? "—") ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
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
