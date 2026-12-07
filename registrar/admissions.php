<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["registrar"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$msg = "";
$err = "";

// Load departments
$departments = [];
if ($resD = $conn->query("SELECT id, code, name FROM departments ORDER BY name ASC")) {
    while ($rowD = $resD->fetch_assoc()) {
        $departments[] = $rowD;
    }
    $resD->free();
}

// Handle new student admission or student status/academic update
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = trim((string)($_POST["action"] ?? ""));

    if ($action === "admit_student") {
        $stuIdNo   = strtoupper(trim((string)($_POST["student_id_no"] ?? "")));
        $fullName  = trim((string)($_POST["full_name"] ?? ""));
        $email     = strtolower(trim((string)($_POST["email"] ?? "")));
        $password  = (string)($_POST["password"] ?? "");
        $deptId    = (int)($_POST["department_id"] ?? 0);
        $yearLevel = trim((string)($_POST["year_level"] ?? "1st Year"));
        $semester  = trim((string)($_POST["semester"] ?? "1st Semester"));
        $section   = trim((string)($_POST["section"] ?? "Section A"));
        $status    = strtolower(trim((string)($_POST["status"] ?? "active")));

        if (!in_array($status, ["active", "inactive", "suspended"], true)) {
            $status = "active";
        }

        if ($stuIdNo === "" || $fullName === "" || $email === "" || $password === "") {
            $err = "Student ID, Full Name, Email, and Password are required.";
        } elseif (!preg_match("/^[A-Z0-9\/_-]{3,30}$/", $stuIdNo)) {
            $err = "Student ID must be 3-30 characters (letters, numbers, /, _, -).";
        } elseif (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) {
            $err = "Full name must be between 2 and 120 characters.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = "Please enter a valid student email address.";
        } elseif (strlen($password) < 6) {
            $err = "Initial password must be at least 6 characters.";
        } else {
            $dup = false;
            $stChk = $conn->prepare("SELECT id FROM users WHERE LOWER(email) = ? OR (student_id_no != '' AND UPPER(student_id_no) = ?) LIMIT 1");
            if ($stChk) {
                $stChk->bind_param("ss", $email, $stuIdNo);
                $stChk->execute();
                $resChk = $stChk->get_result();
                if ($resChk && $resChk->num_rows > 0) {
                    $dup = true;
                }
                $stChk->close();
            }

            if ($dup) {
                $err = "A user with that email or Student ID already exists.";
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $role = "student";
                $deptParam = ($deptId > 0) ? $deptId : null;
                $secParam  = ($section !== "") ? $section : null;

                $stIns = $conn->prepare("
                    INSERT INTO users (student_id_no, full_name, email, password, role, department_id, year_level, semester, section, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                if ($stIns) {
                    $stIns->bind_param("sssssissss", $stuIdNo, $fullName, $email, $hash, $role, $deptParam, $yearLevel, $semester, $secParam, $status);
                    if ($stIns->execute()) {
                        $msg = "Student '{$fullName}' ({$stuIdNo}) admitted successfully.";
                    } else {
                        $err = "Failed to admit student: " . $stIns->error;
                    }
                    $stIns->close();
                } else {
                    $err = "Database error preparing admission: " . $conn->error;
                }
            }
        }
    } elseif ($action === "update_student") {
        $targetId  = (int)($_POST["student_id"] ?? 0);
        $deptId    = (int)($_POST["department_id"] ?? 0);
        $yearLevel = trim((string)($_POST["year_level"] ?? "1st Year"));
        $semester  = trim((string)($_POST["semester"] ?? "1st Semester"));
        $section   = trim((string)($_POST["section"] ?? "Section A"));
        $status    = strtolower(trim((string)($_POST["status"] ?? "active")));

        if ($targetId <= 0 || !in_array($status, ["active", "inactive", "suspended"], true)) {
            $err = "Invalid student update parameters.";
        } else {
            $deptParam = ($deptId > 0) ? $deptId : null;
            $secParam  = ($section !== "") ? $section : null;
            $stUp = $conn->prepare("
                UPDATE users
                SET department_id = ?, year_level = ?, semester = ?, section = ?, status = ?
                WHERE id = ? AND LOWER(TRIM(role)) = 'student'
            ");
            if ($stUp) {
                $stUp->bind_param("issssi", $deptParam, $yearLevel, $semester, $secParam, $status, $targetId);
                if ($stUp->execute()) {
                    $msg = "Student academic profile and account status updated.";
                } else {
                    $err = "Failed to update student: " . $stUp->error;
                }
                $stUp->close();
            }
        }
    }
}

$students = [];
$sqlStu = "
    SELECT u.id, u.student_id_no, u.full_name, u.email, u.department_id,
           u.year_level, u.semester, u.section, u.status, u.profile_photo,
           d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE LOWER(TRIM(u.role)) = 'student'
    ORDER BY u.id DESC
";
if ($resStu = $conn->query($sqlStu)) {
    while ($row = $resStu->fetch_assoc()) {
        $students[] = $row;
    }
    $resStu->free();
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
  <title>Student Admissions — Motta Polytechnic College</title>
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
      margin-bottom: 3px;
    }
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
    .mp-adm-card {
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
    .mp-adm-card.c-sky { border-left-color: #0284c7; }
    .mp-adm-stack { display: flex; flex-direction: column; gap: 10px; }
    .mp-sec-status-stack { display: flex; flex-direction: column; gap: 8px; }
    .mp-badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; text-transform: uppercase; }
    .mp-badge-active { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-inactive { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-suspended { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-id-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      background: #ffffff;
      color: var(--mp-emerald-dark);
      border: 1px solid #86efac;
      font-weight: 800;
      font-size: 11px;
    }
    .mp-stu-list { display: flex; flex-direction: column; gap: 10px; }
    .mp-stu-card {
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
    .mp-stu-card:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-stu-card:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-stu-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-stu-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-upd-form {
      display: flex;
      flex-direction: column;
      gap: 8px;
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      padding: 10px;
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
  input.mp-input,
  select.mp-select,
  textarea.mp-textarea {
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
      <a href="admissions.php" class="mp-drawer-link active"><span>Admissions</span><span>&rsaquo;</span></a>
      <a href="approvals.php" class="mp-drawer-link"><span>Approvals</span><span>&rsaquo;</span></a>
      <a href="studentresul.php" class="mp-drawer-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="regMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Registrar Student Admissions</div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <section class="mp-adm-card">
      <h2 style="margin-top:0;margin-bottom:12px;">Admit New Student</h2>
      <form method="POST" id="admitStudentForm" novalidate>
        <input type="hidden" name="action" value="admit_student">
        <div class="mp-adm-stack">
          <div class="mp-form-group">
            <label class="mp-label">Student ID No *</label>
            <input type="text" name="student_id_no" class="mp-input" required placeholder="e.g. MPC/STU/010">
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Full Name *</label>
            <input type="text" name="full_name" class="mp-input" required placeholder="Student full name">
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Email Address *</label>
            <input type="email" name="email" class="mp-input" required placeholder="student@mottapoly.edu.et">
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Initial Password *</label>
            <input type="password" name="password" class="mp-input" required minlength="6" placeholder="Min 6 characters">
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Department</label>
            <select name="department_id" class="mp-select">
              <option value="">-- Select Department --</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d["id"] ?>"><?= e($d["name"]) ?><?= !empty($d["code"]) ? " (" . e($d["code"]) . ")" : "" ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Year Level</label>
            <select name="year_level" class="mp-select">
              <?php foreach (["1st Year", "2nd Year", "3rd Year", "4th Year"] as $yl): ?>
                <option value="<?= e($yl) ?>"><?= e($yl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Semester</label>
            <select name="semester" class="mp-select">
              <?php foreach (["1st Semester", "2nd Semester"] as $sm): ?>
                <option value="<?= e($sm) ?>"><?= e($sm) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mp-form-group">
            <label class="mp-label">Section &amp; Status</label>
            <div class="mp-sec-status-stack">
              <input type="text" name="section" class="mp-input" value="Section A" placeholder="Section">
              <select name="status" class="mp-select">
                <option value="active">Active</option>
                <option value="inactive">Inactive</option>
                <option value="suspended">Suspended</option>
              </select>
            </div>
          </div>
        </div>
        <button type="submit" class="mp-btn" style="width:100%;margin-top:8px;">Admit Student</button>
      </form>
    </section>

    <section class="mp-adm-card c-sky">
      <div style="display:flex;flex-direction:column;align-items:stretch;gap:10px;margin-bottom:12px;">
        <h3 style="margin:0;">Admitted Students Directory (<?= count($students) ?>)</h3>
        <input type="text" id="admSearch" class="mp-input" placeholder="Search student name, ID, email...">
      </div>

      <div class="mp-stu-list" id="admStudentList">
        <?php if (empty($students)): ?>
          <div class="mp-stu-card" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No students found.
          </div>
        <?php else: ?>
          <?php foreach ($students as $s): ?>
            <?php
              $st = strtolower((string)($s["status"] ?? "active"));
              $cls = $st === "active" ? "mp-badge-active" : ($st === "suspended" ? "mp-badge-suspended" : "mp-badge-inactive");
              $sAv = user_avatar_url($s["profile_photo"] ?? "", "../");
              $sIn = strtoupper(substr((string)($s["full_name"] ?? "S"), 0, 1));
            ?>
            <div class="mp-stu-card">
              <div class="mp-stu-top">
                <div style="display:flex;align-items:center;gap:8px;">
                  <?php if ($sAv !== ""): ?>
                    <img src="<?= e($sAv) ?>" alt="Avatar" class="mp-avatar" onerror="this.style.display='none'">
                  <?php else: ?>
                    <span class="mp-avatar"><?= e($sIn) ?></span>
                  <?php endif; ?>
                  <div>
                    <div style="font-size:14px;"><strong><?= e($s["full_name"]) ?></strong></div>
                    <div style="font-size:12px;color:#475569;"><?= e($s["email"]) ?></div>
                  </div>
                </div>
                <span class="mp-badge <?= e($cls) ?>"><?= e(ucfirst($st)) ?></span>
              </div>

              <div class="mp-stu-meta">
                <div><strong>ID:</strong> <span class="mp-id-pill"><?= e($s["student_id_no"] ?: "N/A") ?></span></div>
                <div><strong>Department:</strong> <?= e($s["dept_name"] ?: "General") ?></div>
                <div><strong>Term:</strong> <?= e($s["year_level"] ?: "1st Year") ?> &bull; <?= e($s["semester"] ?: "1st Semester") ?> &bull; <?= e($s["section"] ?: "Section A") ?></div>
              </div>

              <form method="POST" class="mp-upd-form">
                <input type="hidden" name="action" value="update_student">
                <input type="hidden" name="student_id" value="<?= (int)$s["id"] ?>">
                <select name="department_id" class="mp-select">
                  <option value="">-- Department --</option>
                  <?php foreach ($departments as $d): ?>
                    <option value="<?= (int)$d["id"] ?>" <?= ((int)($s["department_id"] ?? 0) === (int)$d["id"]) ? "selected" : "" ?>><?= e($d["name"]) ?></option>
                  <?php endforeach; ?>
                </select>
                <input type="text" name="section" class="mp-input" value="<?= e($s["section"] ?: "Section A") ?>" placeholder="Section">
                <input type="hidden" name="year_level" value="<?= e($s["year_level"] ?: "1st Year") ?>">
                <input type="hidden" name="semester" value="<?= e($s["semester"] ?: "1st Semester") ?>">
                <select name="status" class="mp-select">
                  <option value="active" <?= $st === "active" ? "selected" : "" ?>>Active</option>
                  <option value="inactive" <?= $st === "inactive" ? "selected" : "" ?>>Inactive</option>
                  <option value="suspended" <?= $st === "suspended" ? "selected" : "" ?>>Suspended</option>
                </select>
                <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Save Changes</button>
              </form>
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

      const admitForm = document.getElementById("admitStudentForm");
      if (admitForm) {
        admitForm.addEventListener("submit", function (ev) {
          const idNo = (admitForm.querySelector('[name="student_id_no"]')?.value || "").trim();
          const fullName = (admitForm.querySelector('[name="full_name"]')?.value || "").trim();
          const email = (admitForm.querySelector('[name="email"]')?.value || "").trim();
          const pass = admitForm.querySelector('[name="password"]')?.value || "";

          if (!idNo || !fullName || !email || !pass) {
            ev.preventDefault();
            alert("Please fill in Student ID, Full Name, Email, and Initial Password.");
            return;
          }
          if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            ev.preventDefault();
            alert("Please enter a valid student email address.");
            return;
          }
          if (pass.length < 6) {
            ev.preventDefault();
            alert("Initial password must be at least 6 characters.");
          }
        });
      }

      const inp = document.getElementById("admSearch");
      const list = document.getElementById("admStudentList");
      if (!inp || !list) return;
      inp.addEventListener("input", function () {
        const q = this.value.trim().toLowerCase();
        list.querySelectorAll(".mp-stu-card").forEach(function (card) {
          card.style.display = card.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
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
