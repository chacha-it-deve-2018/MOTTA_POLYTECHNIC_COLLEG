<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role("student", "../login.php");

$studentId = (int)($user["id"] ?? 0);

$stuInfo = $user;
$stU = $conn->prepare("
    SELECT u.id, u.student_id_no, u.full_name, u.email, u.role,
           u.department_id, u.year_level, u.semester, u.section, u.profile_photo,
           d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.id = ? AND LOWER(TRIM(u.role)) = 'student'
    LIMIT 1
");
if ($stU) {
    $stU->bind_param("i", $studentId);
    $stU->execute();
    $resU = $stU->get_result();
    if ($resU && ($rowU = $resU->fetch_assoc())) {
        $stuInfo = $rowU;
        $_SESSION["user"] = array_merge($_SESSION["user"] ?? [], $rowU);
    }
    $stU->close();
}

$stuDeptId = (int)($stuInfo["department_id"] ?? 0);
$stuYear   = trim((string)($stuInfo["year_level"] ?? ""));
$stuSem    = trim((string)($stuInfo["semester"] ?? ""));
$stuSec    = trim((string)($stuInfo["section"] ?? ""));

$hasRegTable    = ($conn->query("SHOW TABLES LIKE 'registrations'") && $conn->query("SHOW TABLES LIKE 'registrations'")->num_rows > 0);
$hasAttTable    = ($conn->query("SHOW TABLES LIKE 'attendance'") && $conn->query("SHOW TABLES LIKE 'attendance'")->num_rows > 0);
$hasPayTable    = ($conn->query("SHOW TABLES LIKE 'payments'") && $conn->query("SHOW TABLES LIKE 'payments'")->num_rows > 0);
$hasNoticeTable = ($conn->query("SHOW TABLES LIKE 'student_notices'") && $conn->query("SHOW TABLES LIKE 'student_notices'")->num_rows > 0);

$seenNoticeKey = "mp_seen_notice_max_" . $studentId;
$lastSeenNoticeId = (int)($_SESSION[$seenNoticeKey] ?? 0);

if ($_SERVER["REQUEST_METHOD"] === "POST" && trim((string)($_POST["action"] ?? "")) === "mark_notices_read") {
    $maxIdPosted = (int)($_POST["max_notice_id"] ?? 0);
    if ($maxIdPosted > $lastSeenNoticeId) {
        $_SESSION[$seenNoticeKey] = $maxIdPosted;
        $lastSeenNoticeId = $maxIdPosted;
    }
}

$studentNotices = [];
$newNoticeCount = 0;
$maxNoticeId    = 0;

if ($hasNoticeTable) {
    $stN = $conn->prepare("
        SELECT n.id, n.target_scope, n.title, n.message, n.created_at,
               u.full_name AS sender_name
        FROM student_notices n
        LEFT JOIN users u ON u.id = n.sender_id
        WHERE LOWER(TRIM(n.target_scope)) = 'all'
           OR (LOWER(TRIM(n.target_scope)) = 'student' AND n.target_student_id = ?)
        ORDER BY n.id DESC
        LIMIT 10
    ");
    if ($stN) {
        $stN->bind_param("i", $studentId);
        $stN->execute();
        $resN = $stN->get_result();
        if ($resN) {
            while ($nRow = $resN->fetch_assoc()) {
                $nid = (int)($nRow["id"] ?? 0);
                if ($nid > $maxNoticeId) {
                    $maxNoticeId = $nid;
                }
                $isUnread = ($nid > $lastSeenNoticeId);
                if ($isUnread) {
                    $newNoticeCount++;
                }
                $nRow["is_unread"] = $isUnread;
                $studentNotices[] = $nRow;
            }
        }
        $stN->close();
    }
}

$regCount = 0;
$approvedCount = 0;
$pendingCount = 0;
$recentRegs = [];

if ($hasRegTable) {
    $regWhere = ["r.student_id = ?"];
    $regTypes = "i";
    $regParams = [$studentId];

    if ($stuDeptId > 0) {
        $regWhere[] = "u.department_id = ?";
        $regTypes .= "i";
        $regParams[] = $stuDeptId;

        $regWhere[] = "c.department_id = ?";
        $regTypes .= "i";
        $regParams[] = $stuDeptId;
    }
    if ($stuYear !== "") {
        $regWhere[] = "TRIM(COALESCE(c.year_level, u.year_level, '')) = ?";
        $regTypes .= "s";
        $regParams[] = $stuYear;
    }
    if ($stuSem !== "") {
        $regWhere[] = "TRIM(COALESCE(r.semester, c.semester, '')) = ?";
        $regTypes .= "s";
        $regParams[] = $stuSem;
    }

    $sqlRecent = "
        SELECT r.id, r.semester, r.status, c.code, c.title, c.credit_hours,
               c.year_level, d.name AS dept_name, u.full_name AS lecturer_name
        FROM registrations r
        JOIN users u ON u.id = r.student_id
        JOIN courses c ON c.id = r.course_id
        LEFT JOIN departments d ON d.id = c.department_id
        LEFT JOIN users lec ON lec.id = c.lecturer_id
        WHERE " . implode(" AND ", $regWhere) . "
        ORDER BY r.id DESC
        LIMIT 10
    ";
    $stR = $conn->prepare($sqlRecent);
    if ($stR) {
        $stR->bind_param($regTypes, ...$regParams);
        $stR->execute();
        $resR = $stR->get_result();
        if ($resR) {
            while ($row = $resR->fetch_assoc()) {
                $recentRegs[] = $row;
                $regCount++;
                $stLow = strtolower(trim((string)($row["status"] ?? "pending")));
                if ($stLow === "approved") {
                    $approvedCount++;
                } elseif ($stLow === "pending") {
                    $pendingCount++;
                }
            }
        }
        $stR->close();
    }
}

$attRateText = "0.0%";
if ($hasAttTable) {
    $stA = $conn->prepare("
        SELECT COUNT(*) AS total_cnt,
               SUM(CASE WHEN status = 'Present' THEN 1 WHEN status = 'Late' THEN 0.5 ELSE 0 END) AS weighted_present
        FROM attendance
        WHERE student_id = ?
    ");
    if ($stA) {
        $stA->bind_param("i", $studentId);
        $stA->execute();
        $resA = $stA->get_result();
        if ($resA && ($rowA = $resA->fetch_assoc())) {
            $totA = (int)($rowA["total_cnt"] ?? 0);
            if ($totA > 0) {
                $pct = ((float)($rowA["weighted_present"] ?? 0) / $totA) * 100;
                $attRateText = number_format($pct, 1) . "%";
            }
        }
        $stA->close();
    }
}

$paidTotal = 0.0;
$pendingFeeTotal = 0.0;
if ($hasPayTable) {
    $stP = $conn->prepare("
        SELECT COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) = 'approved' THEN amount ELSE 0 END), 0) AS paid_amt,
               COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) = 'pending' THEN amount ELSE 0 END), 0) AS pend_amt
        FROM payments
        WHERE student_id = ?
    ");
    if ($stP) {
        $stP->bind_param("i", $studentId);
        $stP->execute();
        $resP = $stP->get_result();
        if ($resP && ($rowP = $resP->fetch_assoc())) {
            $paidTotal = (float)($rowP["paid_amt"] ?? 0);
            $pendingFeeTotal = (float)($rowP["pend_amt"] ?? 0);
        }
        $stP->close();
    }
}

$stuName   = (string)($stuInfo["full_name"] ?? "Student");
$avatarUrl = user_avatar_url($stuInfo["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($stuName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Dashboard — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-badge {
      padding: 4px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      display: inline-block;
    }
    .mp-badge-approved { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending  { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-rejected { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-badge-notice   { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
    .mp-code-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #34d399;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-stu-banner {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      gap: 14px;
      padding-bottom: 18px;
      border-bottom: 2px solid #e2e8f0;
      margin-bottom: 16px;
    }
    .mp-stu-profile-left {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      gap: 10px;
      width: 100%;
    }
    .mp-stu-meta-pills {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      align-items: center;
      gap: 8px;
      margin-top: 8px;
    }
    .mp-meta-chip {
      padding: 5px 12px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 800;
      color: #ffffff;
      border: none;
      box-shadow: 0 3px 8px rgba(15, 23, 42, 0.16);
      letter-spacing: 0.2px;
    }
    .mp-meta-chip:nth-child(1) {
      background: linear-gradient(135deg, #047857 0%, #059669 100%);
    }
    .mp-meta-chip:nth-child(2) {
      background: linear-gradient(135deg, #1d4ed8 0%, #0284c7 100%);
    }
    .mp-meta-chip:nth-child(3) {
      background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
    }
    .mp-meta-chip:nth-child(4) {
      background: linear-gradient(135deg, #d97706 0%, #ea580c 100%);
    }
    .mp-meta-chip:nth-child(5) {
      background: linear-gradient(135deg, #be123c 0%, #e11d48 100%);
    }
    .mp-stats {
      display: flex !important;
      flex-direction: column !important;
      gap: 10px !important;
    }
    .mp-stat-box {
      display: flex !important;
      justify-content: space-between !important;
      align-items: center !important;
      padding: 12px 14px !important;
      border-radius: 10px !important;
      border-left: 5px solid #059669 !important;
      background: #ecfdf5 !important;
      box-sizing: border-box !important;
    }
    .mp-stat-box.s-blue   { border-left-color: #0284c7 !important; background: #f0f9ff !important; }
    .mp-stat-box.s-amber  { border-left-color: #d97706 !important; background: #fffbeb !important; }
    .mp-stat-box.s-purple { border-left-color: #7c3aed !important; background: #f5f3ff !important; }
    .mp-stat-box.s-rose   { border-left-color: #e11d48 !important; background: #fff1f2 !important; }
    .mp-stat-lbl { font-size: 13px !important; font-weight: 700 !important; color: #1e293b !important; }
    .mp-stat-val { font-size: 20px !important; font-weight: 900 !important; color: #0f172a !important; }

    .mp-quick-links {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: 14px;
    }
    .mp-notice-list,
    .mp-recent-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-notice-box {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #7c3aed;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f5f3ff;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
    }
    .mp-notice-box.unread {
      border-left-color: #d97706;
      background: #fffbeb;
    }
    .mp-notice-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-notice-body {
      font-size: 13px;
      color: #1e293b;
      line-height: 1.5;
      white-space: pre-line;
    }
    .mp-notice-meta {
      font-size: 11px;
      color: #475569;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 2px;
    }
    .mp-recent-line {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #047857;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f0fdf4;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
    }
    .mp-recent-line:nth-child(3n+2) {
      border-left-color: #0284c7;
      background: #f0f9ff;
    }
    .mp-recent-line:nth-child(3n) {
      border-left-color: #7c3aed;
      background: #f5f3ff;
    }
    .mp-recent-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-recent-meta {
      font-size: 12px;
      color: #334155;
      line-height: 1.45;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
    }
  </style>
<style id="mp-stu-theme-css">
  :root {
    --mp-stu-bg: linear-gradient(135deg, #cde3dc 0%, #e7f0ec 52%, #c3ddd5 100%);
    --mp-stu-card: #ffffff;
    --mp-stu-ink: #0f172a;
    --mp-stu-border: #cbd5e1;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    min-height: 100vh;
    background: var(--mp-stu-bg) fixed !important;
    background-color: #d7e8e2 !important;
    color: var(--mp-stu-ink);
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
  .mp-stu-toggle,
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
  .mp-stu-toggle:hover,
  .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
  .mp-stu-backdrop,
  .mp-drawer-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 120;
  }
  .mp-stu-backdrop.open,
  .mp-drawer-backdrop.open { display: block; }
  .mp-stu-drawer,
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
  .mp-stu-drawer.open,
  .mp-drawer.open { left: 0; }
  .mp-stu-top,
  .mp-drawer-top { display: flex; justify-content: flex-end; }
  .mp-stu-close,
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
  .mp-stu-profile,
  .mp-drawer-profile {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.18);
  }
  .mp-stu-avatar,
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
  .mp-stu-nav,
  .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
  .mp-stu-link,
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
  .mp-stu-link.active,
  .mp-stu-link:hover,
  .mp-drawer-link.active,
  .mp-drawer-link:hover {
    background: #ffffff;
    color: #065f46;
  }
  section.mp-card {
    background: var(--mp-stu-card) !important;
    border-color: var(--mp-stu-border) !important;
    box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1) !important;
    box-sizing: border-box;
    max-width: 100%;
    overflow-x: hidden;
  }
  @media (min-width: 769px) {
    .mp-quick-links {
      flex-direction: row;
      flex-wrap: wrap;
      justify-content: center;
    }
  }
  @media (max-width: 768px) {
    main.mp-container { padding: 10px 8px !important; }
    section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
    .mp-quick-links a.mp-btn {
      width: 100% !important;
      text-align: center !important;
      box-sizing: border-box !important;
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
  <div class="mp-stu-backdrop" id="mpStuBackdrop"></div>
  <aside class="mp-stu-drawer" id="mpStuDrawer" aria-label="Student Navigation Menu">
    <div class="mp-stu-top">
      <button type="button" class="mp-stu-close" id="mpStuClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-stu-profile">
      <?php if ($avatarUrl !== ""): ?>
        <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-stu-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-stu-avatar"><?= e($initial) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($stuName) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Student Portal</div>
    </div>
    <nav class="mp-stu-nav">
      <a href="dashboard.php" class="mp-stu-link active"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="dashboard.php#new-notice-section" class="mp-stu-link"><span>New Notice (<?= (int)$newNoticeCount ?>)</span><span>&rsaquo;</span></a>
      <a href="profile.php" class="mp-stu-link"><span>Profile</span><span>&rsaquo;</span></a>
      <a href="registration.php" class="mp-stu-link"><span>Registration</span><span>&rsaquo;</span></a>
      <a href="timetable.php" class="mp-stu-link"><span>Timetable</span><span>&rsaquo;</span></a>
      <a href="results.php" class="mp-stu-link"><span>Results</span><span>&rsaquo;</span></a>
      <a href="payment.php" class="mp-stu-link"><span>Payment</span><span>&rsaquo;</span></a>
      <a href="history.php" class="mp-stu-link"><span>History</span><span>&rsaquo;</span></a>
      <a href="receipt.php" class="mp-stu-link"><span>Receipt</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Student Portal Dashboard</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($stuName) ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php" class="active">Dashboard</a>
    <a href="profile.php">Profile</a>
    <a href="registration.php">Registration</a>
    <a href="timetable.php">Timetable</a>
    <a href="results.php">Results</a>
    <a href="payment.php">Payment</a>
    <a href="history.php">History</a>
    <a href="receipt.php">Receipt</a>
  </nav>

  <main class="mp-container">
    <section class="mp-card">
      <div class="mp-stu-banner">
        <div class="mp-stu-profile-left">
          <?php if ($avatarUrl !== ""): ?>
            <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-stu-avatar" style="width:68px;height:68px;font-size:24px;margin-bottom:0;" onerror="this.style.display='none'">
          <?php else: ?>
            <span class="mp-stu-avatar" style="width:68px;height:68px;font-size:24px;margin-bottom:0;"><?= e($initial) ?></span>
          <?php endif; ?>
          <div>
            <h2 style="margin:0;"><?= e($stuName) ?></h2>
            <div style="font-size:13px;color:#475569;"><?= e($stuInfo["email"] ?? "") ?></div>
            <div class="mp-stu-meta-pills">
              <span class="mp-meta-chip">ID: <?= e($stuInfo["student_id_no"] ?: "N/A") ?></span>
              <span class="mp-meta-chip"><?= e($stuInfo["dept_name"] ?: "General") ?></span>
              <?php if ($stuYear !== ""): ?><span class="mp-meta-chip"><?= e($stuYear) ?></span><?php endif; ?>
              <?php if ($stuSem !== ""): ?><span class="mp-meta-chip"><?= e($stuSem) ?></span><?php endif; ?>
              <?php if ($stuSec !== ""): ?><span class="mp-meta-chip"><?= e($stuSec) ?></span><?php endif; ?>
            </div>
          </div>
        </div>
        <a href="profile.php" class="mp-btn" style="text-align:center;">Edit Profile &amp; Photo</a>
      </div>

      <div class="mp-stats">
        <div class="mp-stat-box s-purple">
          <div class="mp-stat-lbl">New Notice</div>
          <div class="mp-stat-val"><?= (int)$newNoticeCount ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Registered Courses</div>
          <div class="mp-stat-val"><?= (int)$regCount ?></div>
        </div>
        <div class="mp-stat-box s-blue">
          <div class="mp-stat-lbl">Approved Courses</div>
          <div class="mp-stat-val"><?= (int)$approvedCount ?></div>
        </div>
        <div class="mp-stat-box s-amber">
          <div class="mp-stat-lbl">Pending Approvals</div>
          <div class="mp-stat-val"><?= (int)$pendingCount ?></div>
        </div>
        <div class="mp-stat-box s-purple">
          <div class="mp-stat-lbl">Attendance Rate</div>
          <div class="mp-stat-val"><?= e($attRateText) ?></div>
        </div>
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Paid Fees (ETB)</div>
          <div class="mp-stat-val"><?= number_format($paidTotal, 2) ?></div>
        </div>
        <div class="mp-stat-box s-rose">
          <div class="mp-stat-lbl">Pending Fees (ETB)</div>
          <div class="mp-stat-val"><?= number_format($pendingFeeTotal, 2) ?></div>
        </div>
      </div>

      <div class="mp-quick-links">
        <a href="#new-notice-section" class="mp-btn mp-btn-blue">New Notice (<?= (int)$newNoticeCount ?>)</a>
        <a href="registration.php" class="mp-btn">Course Registration</a>
        <a href="timetable.php" class="mp-btn mp-btn-blue">Class Timetable</a>
        <a href="results.php" class="mp-btn">Exam Results</a>
        <a href="payment.php" class="mp-btn mp-btn-blue">Make Payment</a>
        <a href="history.php" class="mp-btn">Academic History</a>
        <a href="receipt.php" class="mp-btn mp-btn-blue">Fee Receipts</a>
      </div>
    </section>

    <section class="mp-card" id="new-notice-section" style="border-left:6px solid #7c3aed;">
      <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
          <h3 style="margin:0;">New Notice</h3>
          <span class="mp-badge mp-badge-notice"><?= (int)$newNoticeCount ?> New</span>
        </div>
        <?php if ($newNoticeCount > 0 && $maxNoticeId > 0): ?>
          <form method="POST">
            <input type="hidden" name="action" value="mark_notices_read">
            <input type="hidden" name="max_notice_id" value="<?= (int)$maxNoticeId ?>">
            <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;box-sizing:border-box;">Mark Notices as Read</button>
          </form>
        <?php endif; ?>
      </div>

      <div class="mp-notice-list">
        <?php if (empty($studentNotices)): ?>
          <div class="mp-notice-box" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#94a3b8;">
            No registrar notices available right now.
          </div>
        <?php else: ?>
          <?php foreach ($studentNotices as $nt): ?>
            <?php $isUnread = !empty($nt["is_unread"]); ?>
            <div class="mp-notice-box <?= $isUnread ? "unread" : "" ?>">
              <div class="mp-notice-top">
                <strong style="font-size:14px;color:#0f172a;"><?= e($nt["title"]) ?></strong>
                <span class="mp-badge <?= $isUnread ? "mp-badge-pending" : "mp-badge-notice" ?>">
                  <?= $isUnread ? "NEW" : (strtolower((string)$nt["target_scope"]) === "all" ? "ALL STUDENTS" : "DIRECT") ?>
                </span>
              </div>
              <div class="mp-notice-body"><?= e($nt["message"]) ?></div>
              <div class="mp-notice-meta">
                <div><strong>From:</strong> <?= e($nt["sender_name"] ?: "Registrar Office") ?></div>
                <div><strong>Date:</strong> <?= e(substr((string)($nt["created_at"] ?? ""), 0, 16)) ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="mp-card">
      <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
        <h3 style="margin:0;">Recent Course Registrations (Current Dept &amp; Term)</h3>
        <a href="registration.php" class="mp-btn mp-btn-blue" style="width:100%;text-align:center;box-sizing:border-box;">Manage Courses</a>
      </div>

      <div class="mp-recent-list">
        <?php if (empty($recentRegs)): ?>
          <div class="mp-recent-line" style="text-align:center;color:#64748b;">
            No course registrations found for your current department and semester.
          </div>
        <?php else: ?>
          <?php foreach ($recentRegs as $rr): ?>
            <?php
              $stKey = strtolower(trim((string)($rr["status"] ?? "pending")));
              $bCls = $stKey === "approved" ? "mp-badge-approved" : ($stKey === "rejected" ? "mp-badge-rejected" : "mp-badge-pending");
            ?>
            <div class="mp-recent-line">
              <div class="mp-recent-top">
                <div>
                  <span class="mp-code-pill"><?= e($rr["code"]) ?></span>
                  <strong style="margin-left:6px;"><?= e($rr["title"]) ?></strong>
                </div>
                <span class="mp-badge <?= e($bCls) ?>"><?= e(strtoupper($stKey)) ?></span>
              </div>
              <div class="mp-recent-meta">
                <div><strong>Lecturer:</strong> <?= e($rr["lecturer_name"] ?: "TBA") ?> &bull; <strong>Credits:</strong> <?= (int)$rr["credit_hours"] ?> Cr</div>
                <div><strong>Department:</strong> <?= e($rr["dept_name"] ?: "General") ?> &bull; <strong>Term:</strong> <?= e($rr["year_level"] ?: "") ?> &bull; <?= e($rr["semester"] ?: "") ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

<script id="mp-stu-drawer-js">
(function () {
  var hdr = document.querySelector("header.mp-header, .mp-top-bar");
  var existingToggles = hdr ? hdr.querySelectorAll(".mp-menu-toggle, .mp-stu-toggle") : [];
  if (hdr && existingToggles.length > 1) {
    for (var i = 1; i < existingToggles.length; i++) {
      existingToggles[i].remove();
    }
  }
  if (hdr && hdr.querySelectorAll(".mp-menu-toggle, .mp-stu-toggle").length === 0) {
    var btn = document.createElement("button");
    btn.type = "button";
    btn.id = "mpStuOpenBtn";
    btn.className = "mp-stu-toggle";
    btn.setAttribute("aria-label", "Open Menu");
    btn.innerHTML = "&#9776;";
    hdr.insertBefore(btn, hdr.firstChild);
  }
  var openBtn = document.querySelector("#mpStuOpenBtn, #stuMenuBtn, .mp-stu-toggle, .mp-menu-toggle");
  var closeBtn = document.querySelector("#mpStuClose, #stuDrawerClose");
  var drawer = document.querySelector("#mpStuDrawer, #stuDrawer");
  var backdrop = document.querySelector("#mpStuBackdrop, #stuDrawerBackdrop");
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

<!--MP_STUDENT_BREAKDOWN_SYNC-->
<script>
(function(){
  var rows = document.querySelectorAll("table tr, .mp-res-card, .mp-card");
  rows.forEach(function(el){
    var txt = el.textContent || "";
    if (txt.indexOf("breakdown_json") !== -1) {
      el.textContent = txt.replace(/breakdown_json/gi, "Breakdown");
    }
  });
})();
</script>
</body>
</html>
