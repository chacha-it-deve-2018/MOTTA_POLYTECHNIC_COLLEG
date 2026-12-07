<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role('student', '../login.php');

$studentId = (int)($user['id'] ?? 0);
$errors = [];

$stuInfo = $user;
$stU = $conn->prepare("
    SELECT id, full_name, department_id, year_level, semester, section, profile_photo
    FROM users
    WHERE id = ?
    LIMIT 1
");
if ($stU) {
    $stU->bind_param('i', $studentId);
    $stU->execute();
    $resU = $stU->get_result();
    if ($resU && ($rU = $resU->fetch_assoc())) {
        $stuInfo = array_merge($stuInfo, $rU);
        $_SESSION['user'] = array_merge($_SESSION['user'] ?? [], $rU);
    }
    $stU->close();
}

$stuDeptId = (int)($stuInfo['department_id'] ?? 0);
$stuYear   = trim((string)($stuInfo['year_level'] ?? ''));
$stuSem    = trim((string)($stuInfo['semester'] ?? ''));

function infer_history_grade(?float $score): string {
    if ($score === null) return '—';
    if ($score >= 90) return 'A+';
    if ($score >= 85) return 'A';
    if ($score >= 80) return 'A-';
    if ($score >= 75) return 'B+';
    if ($score >= 70) return 'B';
    if ($score >= 65) return 'B-';
    if ($score >= 60) return 'C+';
    if ($score >= 50) return 'C';
    if ($score >= 45) return 'C-';
    if ($score >= 40) return 'D';
    return 'F';
}

// 1. Course registration history scoped to current department & term
$regHistory = [];
$regWhere = ["r.student_id = ?"];
$regTypes = "i";
$regParams = [$studentId];

if ($stuDeptId > 0) {
    $regWhere[] = "c.department_id = ?";
    $regTypes .= "i";
    $regParams[] = $stuDeptId;
}
if ($stuYear !== '') {
    $regWhere[] = "TRIM(COALESCE(c.year_level, '')) = ?";
    $regTypes .= "s";
    $regParams[] = $stuYear;
}
if ($stuSem !== '') {
    $regWhere[] = "TRIM(COALESCE(r.semester, c.semester, '')) = ?";
    $regTypes .= "s";
    $regParams[] = $stuSem;
}

$stReg = $conn->prepare("
    SELECT r.id, r.academic_year, r.semester, r.status, r.score, r.grade,
           c.code, c.title, c.credit_hours, c.year_level, d.name AS dept_name
    FROM registrations r
    JOIN courses c ON c.id = r.course_id
    LEFT JOIN departments d ON d.id = c.department_id
    WHERE " . implode(" AND ", $regWhere) . "
    ORDER BY r.id DESC
");
if ($stReg) {
    $stReg->bind_param($regTypes, ...$regParams);
    $stReg->execute();
    $resReg = $stReg->get_result();
    if ($resReg) {
        while ($row = $resReg->fetch_assoc()) {
            $hasSc = ($row['score'] !== null && $row['score'] !== '');
            $numSc = $hasSc ? (float)$row['score'] : null;
            $rawGr = trim((string)($row['grade'] ?? ''));
            if ($rawGr === '' && $numSc !== null) {
                $rawGr = infer_history_grade($numSc);
            }
            $row['display_grade'] = $rawGr !== '' ? strtoupper($rawGr) : '—';
            $row['display_score'] = $hasSc ? number_format((float)$row['score'], 1) : '—';
            $regHistory[] = $row;
        }
    }
    $stReg->close();
} else {
    $errors[] = 'Failed to load course history: ' . $conn->error;
}

// 2. Attendance history scoped to current department & term
$attHistory = [];
$attWhere = ["a.student_id = ?"];
$attTypes = "i";
$attParams = [$studentId];

if ($stuDeptId > 0) {
    $attWhere[] = "c.department_id = ?";
    $attTypes .= "i";
    $attParams[] = $stuDeptId;
}
if ($stuYear !== '') {
    $attWhere[] = "TRIM(COALESCE(c.year_level, '')) = ?";
    $attTypes .= "s";
    $attParams[] = $stuYear;
}
if ($stuSem !== '') {
    $attWhere[] = "TRIM(COALESCE(c.semester, '')) = ?";
    $attTypes .= "s";
    $attParams[] = $stuSem;
}

$stAtt = $conn->prepare("
    SELECT a.id, a.attend_date, a.status,
           c.code, c.title, u.full_name AS recorded_by
    FROM attendance a
    JOIN courses c ON c.id = a.course_id
    LEFT JOIN users u ON u.id = c.lecturer_id
    WHERE " . implode(" AND ", $attWhere) . "
    ORDER BY a.attend_date DESC, a.id DESC
");
if ($stAtt) {
    $stAtt->bind_param($attTypes, ...$attParams);
    $stAtt->execute();
    $resAtt = $stAtt->get_result();
    if ($resAtt) {
        while ($row = $resAtt->fetch_assoc()) {
            $attHistory[] = $row;
        }
    }
    $stAtt->close();
} else {
    $errors[] = 'Failed to load attendance history: ' . $conn->error;
}

// 3. Payment history
$payHistory = [];
$stPay = $conn->prepare("
    SELECT id, receipt_no, payment_type, amount, payment_month, status, paid_at
    FROM payments
    WHERE student_id = ?
    ORDER BY id DESC
");
if ($stPay) {
    $stPay->bind_param('i', $studentId);
    $stPay->execute();
    $resPay = $stPay->get_result();
    if ($resPay) {
        while ($row = $resPay->fetch_assoc()) {
            $payHistory[] = $row;
        }
    }
    $stPay->close();
} else {
    $errors[] = 'Failed to load payment history: ' . $conn->error;
}

$avatarUrl = user_avatar_url($stuInfo['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($stuInfo['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Academic History — Motta Polytechnic College</title>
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
    .mp-badge-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-warn { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-bad { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-badge-purple { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
    .mp-btn-sm { padding: 7px 12px; font-size: 12px; font-weight: 700; }

    .mp-stats {
      display: flex !important;
      flex-direction: column !important;
      gap: 10px !important;
      margin-bottom: 14px !important;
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
    .mp-stat-box.s-blue  { border-left-color: #0284c7 !important; background: #f0f9ff !important; }
    .mp-stat-box.s-amber { border-left-color: #d97706 !important; background: #fffbeb !important; }
    .mp-stat-lbl { font-size: 13px !important; font-weight: 700 !important; color: #1e293b !important; }
    .mp-stat-val { font-size: 20px !important; font-weight: 900 !important; color: #0f172a !important; }

    .mp-hist-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-hist-line {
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
    .mp-hist-line:nth-child(3n+2) {
      border-left-color: #0284c7;
      background: #f0f9ff;
    }
    .mp-hist-line:nth-child(3n) {
      border-left-color: #7c3aed;
      background: #f5f3ff;
    }
    .mp-hist-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-hist-meta {
      font-size: 12px;
      color: #334155;
      line-height: 1.45;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
    }
    .mp-hist-badges {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      align-items: center;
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
  @media (max-width: 768px) {
    main.mp-container { padding: 10px 8px !important; }
    section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
    .mp-hist-line a.mp-btn {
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
      <?php $__stSrc = $stuInfo ?? ($student ?? ($user ?? [])); ?>
      <?php $__stAv = function_exists('user_avatar_url') ? user_avatar_url($__stSrc['profile_photo'] ?? '', '../') : ''; ?>
      <?php $__stNm = (string)($__stSrc['full_name'] ?? 'Student'); ?>
      <?php $__stIn = strtoupper(substr($__stNm, 0, 1)); ?>
      <?php if ($__stAv !== ''): ?>
        <img src="<?= e($__stAv) ?>" alt="Profile" class="mp-stu-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-stu-avatar"><?= e($__stIn) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($__stNm) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Student Portal</div>
    </div>
    <nav class="mp-stu-nav">
      <a href="dashboard.php" class="mp-stu-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="profile.php" class="mp-stu-link"><span>Profile</span><span>&rsaquo;</span></a>
      <a href="registration.php" class="mp-stu-link"><span>Registration</span><span>&rsaquo;</span></a>
      <a href="timetable.php" class="mp-stu-link"><span>Timetable</span><span>&rsaquo;</span></a>
      <a href="results.php" class="mp-stu-link"><span>Results</span><span>&rsaquo;</span></a>
      <a href="payment.php" class="mp-stu-link"><span>Payment</span><span>&rsaquo;</span></a>
      <a href="history.php" class="mp-stu-link active"><span>History</span><span>&rsaquo;</span></a>
      <a href="receipt.php" class="mp-stu-link"><span>Receipt</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Student Academic, Attendance &amp; Payment History</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ''): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($stuInfo['full_name'] ?? 'Student') ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="profile.php">Profile</a>
    <a href="registration.php">Registration</a>
    <a href="timetable.php">Timetable</a>
    <a href="results.php">Results</a>
    <a href="payment.php">Payment</a>
    <a href="history.php" class="active">History</a>
    <a href="receipt.php">Receipt</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?>
          <div><?= e($eMsg) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <div class="mp-stats">
      <div class="mp-stat-box">
        <div class="mp-stat-lbl">Course Registrations</div>
        <div class="mp-stat-val"><?= count($regHistory) ?></div>
      </div>
      <div class="mp-stat-box s-blue">
        <div class="mp-stat-lbl">Attendance Records</div>
        <div class="mp-stat-val"><?= count($attHistory) ?></div>
      </div>
      <div class="mp-stat-box s-amber">
        <div class="mp-stat-lbl">Payment Transactions</div>
        <div class="mp-stat-val"><?= count($payHistory) ?></div>
      </div>
    </div>

    <section class="mp-card">
      <h2 style="margin-top:0;">Course Registration History</h2>
      <div class="mp-hist-list">
        <?php if (empty($regHistory)): ?>
          <div class="mp-hist-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No course registration history for your current department and term yet.
          </div>
        <?php else: ?>
          <?php foreach ($regHistory as $r): ?>
            <?php
              $st = strtolower((string)($r['status'] ?? 'pending'));
              $cls = $st === 'approved' ? 'mp-badge-ok' : ($st === 'rejected' ? 'mp-badge-bad' : 'mp-badge-warn');
            ?>
            <div class="mp-hist-line">
              <div class="mp-hist-top">
                <div>
                  <span class="mp-badge mp-badge-info"><?= e($r['code']) ?></span>
                  <strong style="margin-left:6px;"><?= e($r['title']) ?></strong>
                </div>
                <span class="mp-badge <?= e($cls) ?>"><?= e(ucfirst($st)) ?></span>
              </div>
              <div class="mp-hist-badges">
                <span class="mp-badge mp-badge-purple"><?= (int)$r['credit_hours'] ?> Cr</span>
                <span class="mp-badge mp-badge-info">Score: <?= e($r['display_score']) ?></span>
                <span class="mp-badge mp-badge-ok">Grade: <?= e($r['display_grade']) ?></span>
              </div>
              <div class="mp-hist-meta">
                <div><strong>Department:</strong> <?= e($r['dept_name'] ?: 'General') ?></div>
                <div><strong>Term:</strong> <?= e($r['academic_year']) ?> &bull; <?= e($r['semester']) ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="mp-card">
      <h3 style="margin-top:0;">Attendance Log History</h3>
      <div class="mp-hist-list">
        <?php if (empty($attHistory)): ?>
          <div class="mp-hist-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No attendance entries recorded for your current department and term yet.
          </div>
        <?php else: ?>
          <?php foreach ($attHistory as $a): ?>
            <?php
              $ast = (string)($a['status'] ?? 'Present');
              $acls = ($ast === 'Present') ? 'mp-badge-ok' : (($ast === 'Absent') ? 'mp-badge-bad' : 'mp-badge-warn');
            ?>
            <div class="mp-hist-line">
              <div class="mp-hist-top">
                <strong style="font-size:14px;"><?= e($a['attend_date']) ?></strong>
                <span class="mp-badge <?= e($acls) ?>"><?= e($ast) ?></span>
              </div>
              <div class="mp-hist-meta">
                <div><strong>Course:</strong> <?= e($a['code']) ?> — <?= e($a['title']) ?></div>
                <div><strong>Lecturer:</strong> <?= e($a['recorded_by'] ?: 'Lecturer') ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="mp-card">
      <h3 style="margin-top:0;">Payment Transaction History</h3>
      <div class="mp-hist-list">
        <?php if (empty($payHistory)): ?>
          <div class="mp-hist-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No payment history available yet.
          </div>
        <?php else: ?>
          <?php foreach ($payHistory as $p): ?>
            <?php $isPaid = (($p['status'] ?? '') === 'Paid'); ?>
            <div class="mp-hist-line">
              <div class="mp-hist-top">
                <strong style="font-size:14px;">Receipt #<?= e($p['receipt_no']) ?></strong>
                <span class="mp-badge <?= $isPaid ? 'mp-badge-ok' : 'mp-badge-warn' ?>"><?= e($p['status']) ?></span>
              </div>
              <div class="mp-hist-badges">
                <span class="mp-badge mp-badge-info"><?= number_format((float)$p['amount'], 2) ?> ETB</span>
                <span class="mp-badge mp-badge-purple"><?= e($p['payment_month']) ?></span>
              </div>
              <div class="mp-hist-meta">
                <div><strong>Type:</strong> <?= e($p['payment_type']) ?></div>
                <div><strong>Date:</strong> <?= e(substr((string)($p['paid_at'] ?? ''), 0, 10)) ?></div>
              </div>
              <div>
                <a href="receipt.php?id=<?= (int)$p['id'] ?>" class="mp-btn mp-btn-blue mp-btn-sm">View Receipt</a>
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
