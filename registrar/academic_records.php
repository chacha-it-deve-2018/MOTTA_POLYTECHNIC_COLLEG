<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["registrar"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$errors = [];
$search = trim((string)($_GET["q"] ?? ""));

$students = [];
if ($search !== "") {
    $like = "%" . $search . "%";
    $stS = $conn->prepare("
        SELECT u.id, u.student_id_no, u.full_name, u.email, u.year_level, u.semester, u.section, u.status,
               d.name AS dept_name
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE LOWER(TRIM(u.role)) = 'student'
          AND (u.full_name LIKE ? OR u.student_id_no LIKE ? OR u.email LIKE ?)
        ORDER BY u.full_name ASC
    ");
    if ($stS) {
        $stS->bind_param("sss", $like, $like, $like);
        $stS->execute();
        $resS = $stS->get_result();
        if ($resS) while ($r = $resS->fetch_assoc()) $students[] = $r;
        $stS->close();
    }
} else {
    $resS = $conn->query("
        SELECT u.id, u.student_id_no, u.full_name, u.email, u.year_level, u.semester, u.section, u.status,
               d.name AS dept_name
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE LOWER(TRIM(u.role)) = 'student'
        ORDER BY u.full_name ASC
    ");
    if ($resS) {
        while ($r = $resS->fetch_assoc()) $students[] = $r;
        $resS->free();
    } else {
        $errors[] = "Failed to load students: " . $conn->error;
    }
}

$selectedStudentId = isset($_GET["student_id"]) ? (int)$_GET["student_id"] : 0;
if ($selectedStudentId <= 0 && !empty($students)) {
    $selectedStudentId = (int)$students[0]["id"];
}

$selectedStudent = null;
foreach ($students as $stRow) {
    if ((int)$stRow["id"] === $selectedStudentId) {
        $selectedStudent = $stRow;
        break;
    }
}
if (!$selectedStudent && $selectedStudentId > 0) {
    $stOne = $conn->prepare("
        SELECT u.id, u.student_id_no, u.full_name, u.email, u.year_level, u.semester, u.section, u.status,
               d.name AS dept_name
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE u.id = ? AND LOWER(TRIM(u.role)) = 'student'
        LIMIT 1
    ");
    if ($stOne) {
        $stOne->bind_param("i", $selectedStudentId);
        $stOne->execute();
        $resOne = $stOne->get_result();
        if ($resOne && ($oneRow = $resOne->fetch_assoc())) {
            $selectedStudent = $oneRow;
        }
        $stOne->close();
    }
}

$records = [];
$totalCredits = 0;
$totalPoints  = 0.0;
$gradedCredits = 0;

$gradePoints = [
    "A+" => 4.00, "A" => 4.00, "A-" => 3.75,
    "B+" => 3.50, "B" => 3.00, "B-" => 2.75,
    "C+" => 2.50, "C" => 2.00, "C-" => 1.75,
    "D"  => 1.00, "F" => 0.00,
];

if ($selectedStudent) {
    $sid = (int)$selectedStudent["id"];
    $stRec = $conn->prepare("
        SELECT r.id, r.academic_year, r.semester, r.status, r.score, r.grade, r.grade_status,
               c.code, c.title, c.credit_hours
        FROM registrations r
        JOIN courses c ON c.id = r.course_id
        WHERE r.student_id = ?
        ORDER BY r.academic_year DESC, r.semester ASC, c.code ASC
    ");
    if ($stRec) {
        $stRec->bind_param("i", $sid);
        $stRec->execute();
        $resRec = $stRec->get_result();
        if ($resRec) {
            while ($row = $resRec->fetch_assoc()) {
                $records[] = $row;
                $cr = (int)($row["credit_hours"] ?? 0);
                if (strtolower(trim((string)($row["status"] ?? ""))) === "approved") {
                    $totalCredits += $cr;
                }
                $gr = strtoupper(trim((string)($row["grade"] ?? "")));
                if ($gr !== "" && isset($gradePoints[$gr]) && $cr > 0) {
                    $totalPoints += ($gradePoints[$gr] * $cr);
                    $gradedCredits += $cr;
                }
            }
        }
        $stRec->close();
    }
}

$cgpa = ($gradedCredits > 0) ? round($totalPoints / $gradedCredits, 2) : 0.00;

$regName   = (string)($user["full_name"] ?? "Registrar");
$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($regName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Academic Records — Motta Polytechnic College</title>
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
    html, body { max-width: 100%; overflow-x: hidden; background: var(--mp-bg); color: var(--mp-slate-900); margin: 0; }
    main.mp-container { max-width: 100%; overflow-x: hidden; box-sizing: border-box; padding: 10px 8px !important; }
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
      max-width: 100%;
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
    }
    .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
    .mp-center-brand { display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; min-width: 0; }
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
    .mp-rec-layout {
      display: flex;
      flex-direction: column;
      gap: 14px;
      width: 100%;
      max-width: 100%;
      box-sizing: border-box;
    }
    .mp-rec-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #0284c7;
      border-radius: 14px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      width: 100%;
      max-width: 100%;
      box-sizing: border-box;
    }
    .mp-rec-card.c-emerald { border-left-color: #059669; }
    .mp-find-stack {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-bottom: 12px;
    }
    .mp-stu-list-scroll {
      max-height: 260px;
      overflow-y: auto;
      overflow-x: hidden;
      display: flex;
      flex-direction: column;
      gap: 8px;
    }
    .mp-stu-link {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      padding: 10px 12px;
      border-radius: 10px;
      text-decoration: none;
      color: #0f172a;
      border: 1px solid #cbd5e1;
      border-left: 4px solid #0284c7;
      font-size: 13px;
      background: #f8fafc;
      box-sizing: border-box;
    }
    .mp-stu-link:hover { background: #f1f5f9; }
    .mp-stu-link.active {
      background: var(--mp-emerald-soft);
      border-color: var(--mp-emerald);
      border-left-color: #059669;
      color: var(--mp-emerald-dark);
      font-weight: 700;
    }
    .mp-rec-stats {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-bottom: 14px;
    }
    .mp-rec-stat-box {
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
    .mp-rec-stat-box.s-sky   { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-rec-stat-box.s-amber { border-left-color: #d97706; background: #fffbeb; }
    .mp-rec-stat-lbl { font-size: 12px; font-weight: 700; color: #334155; }
    .mp-rec-stat-val { font-size: 20px; font-weight: 800; color: #0f172a; }
    .mp-course-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-course-item {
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
    .mp-course-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-course-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-course-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-grade-badge {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 8px;
      background: #ffffff;
      color: #1e40af;
      border: 1px solid #93c5fd;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-status-pill {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      background: #ffffff;
      color: #065f46;
      border: 1px solid #86efac;
      font-weight: 800;
      font-size: 11px;
      text-transform: uppercase;
    }
    .mp-course-meta {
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
      <a href="studentresul.php" class="mp-drawer-link"><span>Student Results</span><span>&rsaquo;</span></a>
      <a href="academic_records.php" class="mp-drawer-link active"><span>Academic Records</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="regMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Registrar Student Academic Records &amp; GPA</div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?>
          <div><?= e($eMsg) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <div class="mp-rec-layout">
      <section class="mp-rec-card">
        <h3 style="margin-top:0;margin-bottom:10px;">Students (<?= count($students) ?>)</h3>
        <form method="GET" class="mp-find-stack">
          <input type="text" name="q" class="mp-input" value="<?= e($search) ?>" placeholder="Search name, ID, or email...">
          <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Find Student</button>
        </form>

        <div class="mp-stu-list-scroll">
          <?php if (empty($students)): ?>
            <div style="color:#64748b;font-size:13px;">No student records found.</div>
          <?php else: ?>
            <?php foreach ($students as $stRow): ?>
              <?php $isAct = ($selectedStudent && (int)$selectedStudent["id"] === (int)$stRow["id"]); ?>
              <a href="academic_records.php?student_id=<?= (int)$stRow["id"] ?>&amp;q=<?= urlencode($search) ?>" class="mp-stu-link <?= $isAct ? "active" : "" ?>">
                <div>
                  <div><?= e($stRow["full_name"]) ?></div>
                  <div style="font-size:11px;color:#64748b;"><?= e($stRow["student_id_no"] ?: "N/A") ?> &bull; <?= e($stRow["dept_name"] ?: "General") ?></div>
                </div>
                <span>&rsaquo;</span>
              </a>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>

      <section class="mp-rec-card c-emerald">
        <?php if (!$selectedStudent): ?>
          <div style="color:#64748b;text-align:center;">Select a student above to view academic records.</div>
        <?php else: ?>
          <h2 style="margin-top:0;margin-bottom:6px;"><?= e($selectedStudent["full_name"]) ?></h2>
          <div style="font-size:12px;color:#475569;margin-bottom:12px;line-height:1.5;">
            <div><strong>ID:</strong> <?= e($selectedStudent["student_id_no"] ?: "N/A") ?></div>
            <div><strong>Department:</strong> <?= e($selectedStudent["dept_name"] ?: "General") ?></div>
            <div><strong>Term:</strong> <?= e($selectedStudent["year_level"] ?: "1st Year") ?> &bull; <?= e($selectedStudent["semester"] ?: "1st Semester") ?></div>
          </div>

          <div class="mp-rec-stats">
            <div class="mp-rec-stat-box">
              <div class="mp-rec-stat-lbl">Approved Credits</div>
              <div class="mp-rec-stat-val"><?= (int)$totalCredits ?></div>
            </div>
            <div class="mp-rec-stat-box s-sky">
              <div class="mp-rec-stat-lbl">Cumulative GPA</div>
              <div class="mp-rec-stat-val"><?= number_format($cgpa, 2) ?></div>
            </div>
            <div class="mp-rec-stat-box s-amber">
              <div class="mp-rec-stat-lbl">Enrolled Courses</div>
              <div class="mp-rec-stat-val"><?= count($records) ?></div>
            </div>
          </div>

          <div class="mp-course-list">
            <?php if (empty($records)): ?>
              <div class="mp-course-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
                No course records for this student.
              </div>
            <?php else: ?>
              <?php foreach ($records as $rc): ?>
                <?php
                  $scoreTxt = ($rc["score"] !== null && $rc["score"] !== "") ? number_format((float)$rc["score"], 1) : "—";
                  $gradeTxt = $rc["grade"] ?: "—";
                ?>
                <div class="mp-course-item">
                  <div class="mp-course-top">
                    <strong style="font-size:14px;color:#0f172a;"><?= e($rc["code"]) ?></strong>
                    <span class="mp-status-pill"><?= e(ucfirst((string)($rc["status"] ?? "pending"))) ?></span>
                  </div>

                  <div class="mp-course-top">
                    <span class="mp-grade-badge">Score: <?= e($scoreTxt) ?> &bull; Grade: <?= e($gradeTxt) ?></span>
                    <strong style="font-size:12px;color:#334155;"><?= (int)$rc["credit_hours"] ?> Cr</strong>
                  </div>

                  <div class="mp-course-meta">
                    <div><strong>Course:</strong> <?= e($rc["title"]) ?></div>
                    <div><strong>Term:</strong> <?= e($rc["academic_year"]) ?> &bull; <?= e($rc["semester"]) ?></div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </section>
    </div>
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
