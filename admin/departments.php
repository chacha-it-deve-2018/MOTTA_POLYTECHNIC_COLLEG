<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

$msg = "";
$err = "";

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = (string)($_POST["action"] ?? "");

    if ($action === "create_dept") {
        $name = trim((string)($_POST["name"] ?? ""));
        $code = strtoupper(trim((string)($_POST["code"] ?? "")));

        if ($name === "" || mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $err = "Department name must be between 2 and 120 characters.";
        } elseif ($code !== "" && (!preg_match("/^[A-Z0-9&-]{2,30}$/", $code))) {
            $err = "Department code must be 2-30 uppercase letters, numbers, & or -.";
        } else {
            $codeVal = ($code !== "") ? $code : null;
            $st = $conn->prepare("INSERT INTO departments (name, code) VALUES (?, ?)");
            if ($st) {
                $st->bind_param("ss", $name, $codeVal);
                try {
                    if ($st->execute()) {
                        $msg = "Department '{$name}' created successfully.";
                    } else {
                        $err = "Failed to create department: " . $st->error;
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = ((int)$ex->getCode() === 1062) ? "A department with that name or code already exists." : $ex->getMessage();
                }
                $st->close();
            }
        }
    } elseif ($action === "update_dept") {
        $deptId = (int)($_POST["id"] ?? 0);
        $name   = trim((string)($_POST["name"] ?? ""));
        $code   = strtoupper(trim((string)($_POST["code"] ?? "")));

        if ($deptId <= 0 || $name === "" || mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $err = "Valid department ID and name (2-120 chars) are required.";
        } elseif ($code !== "" && (!preg_match("/^[A-Z0-9&-]{2,30}$/", $code))) {
            $err = "Department code must be 2-30 uppercase letters, numbers, & or -.";
        } else {
            $codeVal = ($code !== "") ? $code : null;
            $st = $conn->prepare("UPDATE departments SET name = ?, code = ? WHERE id = ?");
            if ($st) {
                $st->bind_param("ssi", $name, $codeVal, $deptId);
                try {
                    if ($st->execute()) {
                        $msg = "Department updated successfully.";
                    } else {
                        $err = "Update failed: " . $st->error;
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = ((int)$ex->getCode() === 1062) ? "Department name or code already in use." : $ex->getMessage();
                }
                $st->close();
            }
        }
    } elseif ($action === "delete_dept") {
        $deptId = (int)($_POST["id"] ?? 0);
        if ($deptId <= 0) {
            $err = "Invalid department ID.";
        } else {
            $st = $conn->prepare("DELETE FROM departments WHERE id = ?");
            if ($st) {
                $st->bind_param("i", $deptId);
                try {
                    if ($st->execute() && $st->affected_rows > 0) {
                        $msg = "Department deleted.";
                    } else {
                        $err = "Could not delete department.";
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = "Cannot delete department because related records exist.";
                }
                $st->close();
            }
        }
    }
}

$editDept = null;
if (isset($_GET["edit"])) {
    $editId = (int)$_GET["edit"];
    if ($editId > 0) {
        $stE = $conn->prepare("SELECT * FROM departments WHERE id = ? LIMIT 1");
        if ($stE) {
            $stE->bind_param("i", $editId);
            $stE->execute();
            $resE = $stE->get_result();
            $editDept = $resE ? $resE->fetch_assoc() : null;
            $stE->close();
        }
    }
}

$departments = [];
$qDepts = $conn->query("
    SELECT d.*,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND LOWER(TRIM(u.role)) = 'student') AS student_cnt,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND LOWER(TRIM(u.role)) IN ('lecturer', 'head', 'department_head')) AS lecturer_cnt,
           (SELECT COUNT(*) FROM courses c WHERE c.department_id = d.id) AS course_cnt
    FROM departments d
    ORDER BY d.name ASC
");
if ($qDepts) {
    while ($r = $qDepts->fetch_assoc()) {
        $departments[] = $r;
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "A"), 0, 1));
$formData  = $editDept ?: ["id" => "", "name" => "", "code" => ""];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Departments — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-dept-stack {
      display: flex;
      flex-direction: column;
      gap: 14px;
      align-items: stretch;
    }
    .mp-dept-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 12px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-dept-card.c-blue { border-left-color: #0284c7; }
    .mp-dept-field {
      display: flex;
      flex-direction: column;
      gap: 5px;
      margin-bottom: 12px;
    }
    .mp-dept-field label { font-size: 13px; font-weight: 700; color: #1e293b; }
    .mp-dept-field input {
      width: 100%;
      max-width: 100%;
      padding: 10px 12px;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      font-size: 14px;
      color: #0f172a;
      background: #f8fafc;
      box-sizing: border-box;
    }
    .mp-dept-field input:focus {
      outline: none;
      border-color: #047857;
      box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.14);
    }
    .mp-dept-field.is-invalid input { border-color: #dc2626; background: #fef2f2; }
    .mp-dept-err { font-size: 12px; color: #b91c1c; font-weight: 600; min-height: 12px; }
    .mp-code-pill {
      display: inline-block;
      padding: 3px 10px;
      border-radius: 999px;
      background: #ecfdf5;
      color: #065f46;
      border: 1px solid #86efac;
      font-weight: 800;
      font-size: 11px;
      letter-spacing: 0.3px;
      text-transform: uppercase;
    }
    .mp-stat-pill {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 12px;
    }
    .mp-stat-stu { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-stat-lec { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
    .mp-stat-crs { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-dept-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 10px;
    }
    .mp-dept-item {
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
    .mp-dept-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-dept-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-dept-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-dept-counts {
      display: flex;
      flex-direction: column;
      gap: 6px;
      border-top: 1px dashed #cbd5e1;
      padding-top: 8px;
    }
    .mp-action-group {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 4px;
    }
    .mp-btn-sm { padding: 8px 12px; font-size: 13px; border-radius: 8px; text-align: center; width: 100%; box-sizing: border-box; }
    .mp-btn-save {
      background: #047857;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 11px 16px;
      font-size: 14px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-save:hover { background: #065f46; }
    .mp-btn-cancel {
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      padding: 10px 14px;
      font-size: 13px;
      font-weight: 700;
      text-decoration: none;
      text-align: center;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-cancel:hover { background: #e2e8f0; }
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
      <a href="departments.php" class="mp-adm-link active"><span>Departments</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-adm-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Academic Departments Management</div>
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
    <a href="departments.php" class="active">Departments</a>
    <a href="courses.php">Courses</a>
    <a href="payments.php">Payments</a>
    <a href="reports.php">Reports</a>
    <a href="studentresult.php">Student Results</a>
  </nav>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <div class="mp-dept-stack">
      <section class="mp-dept-card">
        <h2 style="margin-top:0;margin-bottom:12px;"><?= $editDept ? "Edit Department" : "Add Department" ?></h2>
        <form method="POST" id="deptForm" novalidate>
          <input type="hidden" name="action" value="<?= $editDept ? "update_dept" : "create_dept" ?>">
          <?php if ($editDept): ?>
            <input type="hidden" name="id" value="<?= (int)$editDept["id"] ?>">
          <?php endif; ?>

          <div class="mp-dept-field" id="field_name">
            <label for="dept_name">Department Name * (2-120 chars)</label>
            <input id="dept_name" type="text" name="name" minlength="2" maxlength="120" required value="<?= e($formData["name"]) ?>" placeholder="e.g. Information Technology">
            <span class="mp-dept-err"></span>
          </div>

          <div class="mp-dept-field" id="field_code">
            <label for="dept_code">Department Code (2-30 chars, A-Z, 0-9, -, &amp;)</label>
            <input id="dept_code" type="text" name="code" maxlength="30" value="<?= e($formData["code"]) ?>" placeholder="e.g. IT">
            <span class="mp-dept-err"></span>
          </div>

          <div class="mp-action-group">
            <button type="submit" class="mp-btn-save"><?= $editDept ? "Update Department" : "Save Department" ?></button>
            <?php if ($editDept): ?>
              <a href="departments.php" class="mp-btn-cancel">Cancel</a>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <section class="mp-dept-card c-blue">
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:10px;">
          <h2 style="margin:0;">Departments (<?= count($departments) ?>)</h2>
          <input type="text" id="deptSearch" class="mp-input" placeholder="Search department or code...">
        </div>

        <div class="mp-dept-list" id="departmentsList">
          <?php if (empty($departments)): ?>
            <div class="mp-dept-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
              No departments found.
            </div>
          <?php else: ?>
            <?php foreach ($departments as $d): ?>
              <div class="mp-dept-item">
                <div class="mp-dept-top">
                  <strong style="font-size:14px;color:#0f172a;"><?= e($d["name"]) ?></strong>
                  <span class="mp-code-pill"><?= e($d["code"] ?: "N/A") ?></span>
                </div>

                <div class="mp-dept-counts">
                  <span class="mp-stat-pill mp-stat-stu">Students: <?= (int)($d["student_cnt"] ?? 0) ?></span>
                  <span class="mp-stat-pill mp-stat-lec">Lecturers / Heads: <?= (int)($d["lecturer_cnt"] ?? 0) ?></span>
                  <span class="mp-stat-pill mp-stat-crs">Courses: <?= (int)($d["course_cnt"] ?? 0) ?></span>
                </div>

                <div class="mp-action-group">
                  <a href="departments.php?edit=<?= (int)$d["id"] ?>" class="mp-btn mp-btn-blue mp-btn-sm">Edit</a>
                  <form method="POST" onsubmit="return confirm('Delete this department?');">
                    <input type="hidden" name="action" value="delete_dept">
                    <input type="hidden" name="id" value="<?= (int)$d["id"] ?>">
                    <button type="submit" class="mp-btn mp-btn-danger mp-btn-sm">Delete</button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </main>

  <script>
    (function () {
      const form = document.getElementById("deptForm");
      const nameInp = document.getElementById("dept_name");
      const codeInp = document.getElementById("dept_code");

      function setFieldErr(inp, text) {
        if (!inp) return;
        const box = inp.closest(".mp-dept-field");
        if (!box) return;
        box.classList.add("is-invalid");
        const errEl = box.querySelector(".mp-dept-err");
        if (errEl) errEl.textContent = text;
      }

      function clearFieldErr(inp) {
        if (!inp) return;
        const box = inp.closest(".mp-dept-field");
        if (!box) return;
        box.classList.remove("is-invalid");
        const errEl = box.querySelector(".mp-dept-err");
        if (errEl) errEl.textContent = "";
      }

      if (codeInp) {
        codeInp.addEventListener("input", function () {
          this.value = this.value.toUpperCase();
          clearFieldErr(this);
        });
      }
      if (nameInp) {
        nameInp.addEventListener("input", function () { clearFieldErr(this); });
      }

      if (form) {
        form.addEventListener("submit", function (ev) {
          clearFieldErr(nameInp);
          clearFieldErr(codeInp);
          let valid = true;

          const nameVal = nameInp ? nameInp.value.trim() : "";
          const codeVal = codeInp ? codeInp.value.trim().toUpperCase() : "";

          if (nameVal.length < 2 || nameVal.length > 120) {
            setFieldErr(nameInp, "Department name must be 2 to 120 characters.");
            valid = false;
          }
          if (codeVal !== "" && !/^[A-Z0-9&-]{2,30}$/.test(codeVal)) {
            setFieldErr(codeInp, "Code must be 2-30 chars (A-Z, 0-9, -, &).");
            valid = false;
          }

          if (!valid) {
            ev.preventDefault();
            const firstBad = form.querySelector(".mp-dept-field.is-invalid input");
            if (firstBad) firstBad.focus();
          }
        });
      }

      const searchInput = document.getElementById("deptSearch");
      const list = document.getElementById("departmentsList");
      if (searchInput && list) {
        searchInput.addEventListener("input", function () {
          const q = this.value.trim().toLowerCase();
          list.querySelectorAll(".mp-dept-item").forEach(function (item) {
            item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
          });
        });
      }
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
