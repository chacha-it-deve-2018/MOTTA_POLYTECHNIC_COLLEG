<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["registrar"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$msg = "";
$err = "";

// Ensure student_notices table exists for registrar announcements/notices to students
$conn->query("
    CREATE TABLE IF NOT EXISTS student_notices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender_id INT NOT NULL,
        target_student_id INT NULL,
        target_scope VARCHAR(30) NOT NULL DEFAULT 'all',
        title VARCHAR(160) NOT NULL,
        message TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = trim((string)($_POST["action"] ?? ""));

    if ($action === "set_status") {
        $regId     = (int)($_POST["reg_id"] ?? 0);
        $newStatus = strtolower(trim((string)($_POST["new_status"] ?? "")));

        if ($regId <= 0 || !in_array($newStatus, ["approved", "rejected"], true)) {
            $err = "Invalid registration approval request.";
        } else {
            $curStatus = "";
            $stCur = $conn->prepare("SELECT LOWER(TRIM(status)) AS st FROM registrations WHERE id = ? LIMIT 1");
            if ($stCur) {
                $stCur->bind_param("i", $regId);
                $stCur->execute();
                $resCur = $stCur->get_result();
                if ($resCur && ($rowCur = $resCur->fetch_assoc())) {
                    $curStatus = (string)($rowCur["st"] ?? "");
                }
                $stCur->close();
            }

            if ($curStatus === "") {
                $err = "Registration record #{$regId} was not found.";
            } elseif ($curStatus !== "pending") {
                $err = "Decision already finalized (COMPLETED) for registration #{$regId} and cannot be changed.";
            } else {
                $stUp = $conn->prepare("UPDATE registrations SET status = ? WHERE id = ? AND LOWER(TRIM(status)) = 'pending'");
                if ($stUp) {
                    $stUp->bind_param("si", $newStatus, $regId);
                    if ($stUp->execute() && $stUp->affected_rows > 0) {
                        $labelOut = ($newStatus === "approved") ? "REGISTERED" : "REJECTED";
                        $msg = "Registration #{$regId} marked as {$labelOut} (COMPLETED).";
                    } else {
                        $err = "Failed to update registration status: " . $stUp->error;
                    }
                    $stUp->close();
                } else {
                    $err = "Database error preparing status update: " . $conn->error;
                }
            }
        }
    } elseif ($action === "approve_all_pending") {
        $approvedStat = "approved";
        $pendingStat  = "pending";
        $stAll = $conn->prepare("UPDATE registrations SET status = ? WHERE LOWER(TRIM(status)) = ?");
        if ($stAll) {
            $stAll->bind_param("ss", $approvedStat, $pendingStat);
            if ($stAll->execute()) {
                $msg = "Marked " . (int)$stAll->affected_rows . " pending registration(s) as REGISTERED (COMPLETED).";
            } else {
                $err = "Failed to approve pending registrations: " . $stAll->error;
            }
            $stAll->close();
        }
    } elseif ($action === "send_student_notice") {
        $scope       = strtolower(trim((string)($_POST["target_scope"] ?? "all")));
        $targetStuId = (int)($_POST["target_student_id"] ?? 0);
        $noticeTitle = trim((string)($_POST["notice_title"] ?? ""));
        $noticeBody  = trim((string)($_POST["notice_message"] ?? ""));

        if (!in_array($scope, ["all", "student"], true)) {
            $scope = "all";
        }

        if ($noticeTitle === "" || $noticeBody === "") {
            $err = "Please enter both Notice Title and Notice Message.";
        } elseif ($scope === "student" && $targetStuId <= 0) {
            $err = "Please select a target student for an individual notice.";
        } else {
            $senderId  = (int)($user["id"] ?? 0);
            $stuParam  = ($scope === "student") ? $targetStuId : null;
            $stNot = $conn->prepare("
                INSERT INTO student_notices (sender_id, target_student_id, target_scope, title, message)
                VALUES (?, ?, ?, ?, ?)
            ");
            if ($stNot) {
                $stNot->bind_param("iisss", $senderId, $stuParam, $scope, $noticeTitle, $noticeBody);
                if ($stNot->execute()) {
                    $msg = ($scope === "all")
                        ? "Notice sent to all students successfully."
                        : "Notice sent to selected student successfully.";
                } else {
                    $err = "Failed to send notice: " . $stNot->error;
                }
                $stNot->close();
            } else {
                $err = "Database error preparing notice: " . $conn->error;
            }
        }
    }
}

$filterStatus = strtolower(trim((string)($_GET["status"] ?? "all")));
if (!in_array($filterStatus, ["all", "pending", "approved", "rejected"], true)) {
    $filterStatus = "all";
}

$studentsList = [];
if ($resS = $conn->query("SELECT id, student_id_no, full_name FROM users WHERE LOWER(TRIM(role)) = 'student' ORDER BY full_name ASC")) {
    while ($sRow = $resS->fetch_assoc()) $studentsList[] = $sRow;
    $resS->free();
}

$recentNotices = [];
if ($resN = $conn->query("
    SELECT n.id, n.target_scope, n.title, n.message, n.created_at,
           u.full_name AS student_name, u.student_id_no
    FROM student_notices n
    LEFT JOIN users u ON u.id = n.target_student_id
    ORDER BY n.id DESC
    LIMIT 8
")) {
    while ($nRow = $resN->fetch_assoc()) $recentNotices[] = $nRow;
    $resN->free();
}

$registrations = [];
if ($filterStatus === "all") {
    $sql = "
        SELECT r.id, r.academic_year, r.semester, r.status,
               u.student_id_no, u.full_name AS student_name, u.year_level, u.section,
               c.code AS course_code, c.title AS course_title, c.credit_hours,
               d.name AS dept_name
        FROM registrations r
        JOIN users u ON u.id = r.student_id
        JOIN courses c ON c.id = r.course_id
        LEFT JOIN departments d ON d.id = c.department_id
        ORDER BY FIELD(LOWER(TRIM(r.status)), 'pending', 'approved', 'rejected'), r.id DESC
    ";
    if ($res = $conn->query($sql)) {
        while ($row = $res->fetch_assoc()) $registrations[] = $row;
        $res->free();
    } else {
        $err = "Failed to load registrations: " . $conn->error;
    }
} else {
    $sql = "
        SELECT r.id, r.academic_year, r.semester, r.status,
               u.student_id_no, u.full_name AS student_name, u.year_level, u.section,
               c.code AS course_code, c.title AS course_title, c.credit_hours,
               d.name AS dept_name
        FROM registrations r
        JOIN users u ON u.id = r.student_id
        JOIN courses c ON c.id = r.course_id
        LEFT JOIN departments d ON d.id = c.department_id
        WHERE LOWER(TRIM(r.status)) = ?
        ORDER BY r.id DESC
    ";
    $stF = $conn->prepare($sql);
    if ($stF) {
        $stF->bind_param("s", $filterStatus);
        $stF->execute();
        $resF = $stF->get_result();
        if ($resF) {
            while ($row = $resF->fetch_assoc()) $registrations[] = $row;
        }
        $stF->close();
    }
}

$pendingCount = 0;
if ($resP = $conn->query("SELECT COUNT(*) AS cnt FROM registrations WHERE LOWER(TRIM(status)) = 'pending'")) {
    if ($rP = $resP->fetch_assoc()) $pendingCount = (int)($rP["cnt"] ?? 0);
    $resP->free();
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
  <title>Course Registration Approvals — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-deep: #064e3b;
      --mp-emerald-soft: #ecfdf5;
      --mp-slate-900: #0f172a;
      --mp-border: #cbd5e1;
      --mp-bg: linear-gradient(135deg, #dceaf7 0%, #eef4fa 52%, #cfe1f2 100%);
    }
    html, body {
      max-width: 100%;
      overflow-x: hidden;
      min-height: 100vh;
      background: var(--mp-bg) fixed !important;
      background-color: #dceaf7 !important;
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
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
      background-color: #047857 !important;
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
      width: 100%;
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
    .mp-app-card {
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
    .mp-app-card.c-sky    { border-left-color: #0284c7; }
    .mp-app-card.c-purple { border-left-color: #7c3aed; }
    .mp-app-bar {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 12px;
      padding-bottom: 10px;
      border-bottom: 1px solid #e2e8f0;
    }
    .mp-filter-stack {
      display: flex;
      flex-direction: column;
      gap: 6px;
    }
    .mp-tab-link {
      padding: 8px 12px;
      border-radius: 8px;
      font-size: 12px;
      font-weight: 700;
      text-decoration: none;
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
      text-align: center;
    }
    .mp-tab-link.active {
      background: var(--mp-emerald);
      color: #ffffff;
      border-color: var(--mp-emerald);
    }
    .mp-badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; text-transform: uppercase; }
    .mp-badge-approved, .mp-badge-registered { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-rejected { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-completed-pill { display: inline-block; padding: 6px 10px; border-radius: 8px; font-size: 11px; font-weight: 800; background: #ffffff; color: #334155; border: 1px solid #cbd5e1; }
    .mp-action-stack {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 4px;
    }
    .mp-btn-approve {
      background: #047857;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 9px 12px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-approve:hover { background: #065f46; }
    .mp-btn-reject {
      background: #dc2626;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 9px 12px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-reject:hover { background: #b91c1c; }
    .mp-app-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-app-item {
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
    .mp-app-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-app-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-app-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-app-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-notice-form {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-notice-item {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #7c3aed;
      border-radius: 10px;
      padding: 12px;
      background: #f5f3ff;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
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
      <a href="admissions.php" class="mp-drawer-link"><span>Admissions</span><span>&rsaquo;</span></a>
      <a href="approvals.php" class="mp-drawer-link active"><span>Approvals (<?= (int)$pendingCount ?>)</span><span>&rsaquo;</span></a>
      <a href="studentresul.php" class="mp-drawer-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="regMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Registrar Course Registration Approvals &amp; Student Notices</div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <section class="mp-app-card">
      <div class="mp-app-bar">
        <div>
          <h2 style="margin:0;">Course Registration Requests (<?= count($registrations) ?>)</h2>
          <div style="font-size:12px;color:#475569;margin-top:2px;">Pending requests awaiting approval: <strong><?= (int)$pendingCount ?></strong></div>
        </div>

        <div class="mp-filter-stack">
          <?php foreach (["all" => "All", "pending" => "Pending", "approved" => "Registered", "rejected" => "Rejected"] as $k => $lbl): ?>
            <a href="approvals.php?status=<?= e($k) ?>" class="mp-tab-link <?= $filterStatus === $k ? "active" : "" ?>"><?= e($lbl) ?></a>
          <?php endforeach; ?>
        </div>

        <?php if ($pendingCount > 0): ?>
          <form method="POST" onsubmit="return confirm('Mark all <?= (int)$pendingCount ?> pending registrations as REGISTERED?');">
            <input type="hidden" name="action" value="approve_all_pending">
            <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Approve All Pending (<?= (int)$pendingCount ?>)</button>
          </form>
        <?php endif; ?>
      </div>

      <div style="margin-bottom:12px;">
        <input type="text" id="appSearch" class="mp-input" placeholder="Filter student, ID, or course...">
      </div>

      <div class="mp-app-list" id="appList">
        <?php if (empty($registrations)): ?>
          <div class="mp-app-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No course registrations match the selected filter.
          </div>
        <?php else: ?>
          <?php foreach ($registrations as $rg): ?>
            <?php
              $st = strtolower(trim((string)($rg["status"] ?? "pending")));
              $isReg = ($st === "approved");
              $isRej = ($st === "rejected");
              $cls = $isReg ? "mp-badge-registered" : ($isRej ? "mp-badge-rejected" : "mp-badge-pending");
              $statusLabel = $isReg ? "REGISTERED" : strtoupper($st);
            ?>
            <div class="mp-app-item">
              <div class="mp-app-top">
                <div>
                  <strong style="font-size:14px;color:#0f172a;"><?= e($rg["student_name"]) ?></strong>
                  <div style="font-size:12px;color:#475569;">
                    ID: <?= e($rg["student_id_no"] ?: "N/A") ?> &bull; <?= e($rg["year_level"] ?: "") ?> <?= e($rg["section"] ?: "") ?>
                  </div>
                </div>
                <span class="mp-badge <?= e($cls) ?>"><?= e($statusLabel) ?></span>
              </div>

              <div class="mp-app-meta">
                <div><strong>Course:</strong> <?= e($rg["course_code"]) ?> — <?= e($rg["course_title"]) ?></div>
                <div><strong>Department:</strong> <?= e($rg["dept_name"] ?: "General") ?></div>
                <div><strong>Term:</strong> <?= e($rg["academic_year"]) ?> &bull; <?= e($rg["semester"]) ?> (<?= (int)$rg["credit_hours"] ?> Cr)</div>
              </div>

              <?php if ($st === "pending"): ?>
                <div class="mp-action-stack">
                  <form method="POST">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="reg_id" value="<?= (int)$rg["id"] ?>">
                    <input type="hidden" name="new_status" value="approved">
                    <button type="submit" class="mp-btn-approve">Approve</button>
                  </form>
                  <form method="POST">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="reg_id" value="<?= (int)$rg["id"] ?>">
                    <input type="hidden" name="new_status" value="rejected">
                    <button type="submit" class="mp-btn-reject">Reject</button>
                  </form>
                </div>
              <?php else: ?>
                <div><span class="mp-completed-pill">COMPLETED</span></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="mp-app-card c-purple">
      <h3 style="margin-top:0;margin-bottom:6px;">Send Notice to Students</h3>
      <div style="font-size:12px;color:#475569;margin-bottom:12px;">
        Send an announcement to all students or a specific student regarding registration or academic updates.
      </div>

      <form method="POST" class="mp-notice-form" id="studentNoticeForm">
        <input type="hidden" name="action" value="send_student_notice">

        <div class="mp-form-group">
          <label class="mp-label">Recipient Scope</label>
          <select name="target_scope" id="noticeScope" class="mp-select">
            <option value="all">All Students</option>
            <option value="student">Specific Student</option>
          </select>
        </div>

        <div class="mp-form-group" id="specificStudentWrap" style="display:none;">
          <label class="mp-label">Select Student</label>
          <select name="target_student_id" class="mp-select">
            <option value="">-- Choose Student --</option>
            <?php foreach ($studentsList as $sItem): ?>
              <option value="<?= (int)$sItem["id"] ?>">
                <?= e($sItem["full_name"]) ?><?= !empty($sItem["student_id_no"]) ? " (" . e($sItem["student_id_no"]) . ")" : "" ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-form-group">
          <label class="mp-label">Notice Title *</label>
          <input type="text" name="notice_title" class="mp-input" required placeholder="e.g. Course Registration Deadline & Approval Notice">
        </div>

        <div class="mp-form-group">
          <label class="mp-label">Notice Message *</label>
          <textarea name="notice_message" rows="3" class="mp-textarea" required placeholder="Write clear instructions or announcement for students..."></textarea>
        </div>

        <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Send Notice to Students</button>
      </form>

      <?php if (!empty($recentNotices)): ?>
        <div style="margin-top:14px;display:flex;flex-direction:column;gap:8px;">
          <div style="font-size:13px;font-weight:800;color:#0f172a;">Recent Sent Notices</div>
          <?php foreach ($recentNotices as $nt): ?>
            <div class="mp-notice-item">
              <div class="mp-app-top">
                <strong style="font-size:13px;color:#0f172a;"><?= e($nt["title"]) ?></strong>
                <span class="mp-badge mp-badge-approved">
                  <?= strtolower((string)$nt["target_scope"]) === "all" ? "ALL STUDENTS" : e($nt["student_name"] ?: "STUDENT") ?>
                </span>
              </div>
              <div style="font-size:12px;color:#334155;"><?= e($nt["message"]) ?></div>
              <div style="font-size:11px;color:#64748b;"><?= e(substr((string)($nt["created_at"] ?? ""), 0, 16)) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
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

      const scopeSel = document.getElementById("noticeScope");
      const stuWrap = document.getElementById("specificStudentWrap");
      if (scopeSel && stuWrap) {
        scopeSel.addEventListener("change", function () {
          stuWrap.style.display = this.value === "student" ? "" : "none";
        });
      }

      const inp = document.getElementById("appSearch");
      const list = document.getElementById("appList");
      if (!inp || !list) return;
      inp.addEventListener("input", function () {
        const q = this.value.trim().toLowerCase();
        list.querySelectorAll(".mp-app-item").forEach(function (item) {
          item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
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
