<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role('student', '../login.php');

$studentId = (int)($user['id'] ?? 0);
$errors = [];

$stuInfo = $user;
$stU = $conn->prepare("
    SELECT u.id, u.student_id_no, u.full_name, u.department_id, u.year_level,
           u.semester, u.section, u.profile_photo, d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.id = ?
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

$hasTplTable = false;
$chkTpl = $conn->query("SHOW TABLES LIKE 'grade_sheet_templates'");
if ($chkTpl && $chkTpl->num_rows > 0) {
    $hasTplTable = true;
}

$hasHistTable = false;
$chkHist = $conn->query("SHOW TABLES LIKE 'result_history'");
if ($chkHist && $chkHist->num_rows > 0) {
    $hasHistTable = true;
}

$gradePoints = [
    'A+' => 4.0,
    'A'  => 4.0,
    'A-' => 3.75,
    'B+' => 3.5,
    'B'  => 3.0,
    'B-' => 2.75,
    'C+' => 2.5,
    'C'  => 2.0,
    'C-' => 1.75,
    'D'  => 1.0,
    'F'  => 0.0,
];

function infer_grade_from_score(?float $score): string {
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

$results = [];
$whereParts = ["r.student_id = ?"];
$types = "i";
$params = [$studentId];

if ($stuDeptId > 0) {
    $whereParts[] = "c.department_id = ?";
    $types .= "i";
    $params[] = $stuDeptId;
}
if ($stuYear !== '') {
    $whereParts[] = "TRIM(COALESCE(c.year_level, '')) = ?";
    $types .= "s";
    $params[] = $stuYear;
}
if ($stuSem !== '') {
    $whereParts[] = "TRIM(COALESCE(r.semester, c.semester, '')) = ?";
    $types .= "s";
    $params[] = $stuSem;
}

$st = $conn->prepare("
    SELECT r.id, r.course_id, r.academic_year, r.semester, r.status AS reg_status,
           r.score, r.grade, r.grade_status,
           c.code, c.title, c.credit_hours, c.year_level, c.lecturer_id,
           d.name AS dept_name, u.full_name AS lecturer_name
    FROM registrations r
    JOIN courses c ON c.id = r.course_id
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN users u ON u.id = c.lecturer_id
    WHERE " . implode(" AND ", $whereParts) . "
    ORDER BY r.academic_year DESC, r.semester DESC, c.code ASC
");
if ($st) {
    $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $regId    = (int)$row['id'];
            $courseId = (int)$row['course_id'];
            $lecId    = (int)($row['lecturer_id'] ?? 0);

            $row['template_components'] = [];
            $row['submitted_breakdown'] = [];

            // 1. Fetch created grade sheet template components (even before scores are entered)
            if ($hasTplTable && $courseId > 0) {
                $stT = $conn->prepare("
                    SELECT components_json
                    FROM grade_sheet_templates
                    WHERE course_id = ? AND (lecturer_id = ? OR ? = 0)
                    ORDER BY id DESC
                    LIMIT 1
                ");
                if ($stT) {
                    $stT->bind_param('iii', $courseId, $lecId, $lecId);
                    $stT->execute();
                    $resT = $stT->get_result();
                    if ($resT && ($tRow = $resT->fetch_assoc()) && !empty($tRow['components_json'])) {
                        $decT = json_decode((string)$tRow['components_json'], true);
                        if (is_array($decT)) {
                            $row['template_components'] = $decT;
                        }
                    }
                    $stT->close();
                }
            }

            // 2. Fetch submitted breakdown from result_history if available
            if ($hasHistTable && $regId > 0) {
                $stH = $conn->prepare("
                    SELECT breakdown_json, score AS hist_score, grade AS hist_grade
                    FROM result_history
                    WHERE registration_id = ? AND course_id = ?
                    ORDER BY id DESC
                    LIMIT 1
                ");
                if ($stH) {
                    $stH->bind_param('ii', $regId, $courseId);
                    $stH->execute();
                    $resH = $stH->get_result();
                    if ($resH && ($hRow = $resH->fetch_assoc())) {
                        if (($row['score'] === null || $row['score'] === '') && isset($hRow['hist_score'])) {
                            $row['score'] = $hRow['hist_score'];
                        }
                        if (trim((string)($row['grade'] ?? '')) === '' && !empty($hRow['hist_grade'])) {
                            $row['grade'] = $hRow['hist_grade'];
                        }
                        if (!empty($hRow['breakdown_json'])) {
                            $decH = json_decode((string)$hRow['breakdown_json'], true);
                            if (is_array($decH)) {
                                $row['submitted_breakdown'] = $decH;
                            }
                        }
                    }
                    $stH->close();
                }
            }

            $results[] = $row;
        }
    }
    $st->close();
} else {
    $errors[] = 'Failed to fetch academic results: ' . $conn->error;
}

$totalCredits = 0;
$gradedCredits = 0;
$weightedPoints = 0.0;
$scoreSum = 0.0;
$scoreCount = 0;
$publishedCount = 0;

foreach ($results as &$item) {
    $credits = (int)($item['credit_hours'] ?? 0);
    $totalCredits += $credits;

    $gStatus = strtolower(trim((string)($item['grade_status'] ?? 'pending')));
    $hasScore = ($item['score'] !== null && $item['score'] !== '');
    $numScore = $hasScore ? (float)$item['score'] : null;

    $rawGrade = trim((string)($item['grade'] ?? ''));
    if ($rawGrade === '' && $numScore !== null) {
        $rawGrade = infer_grade_from_score($numScore);
    }
    $item['display_grade'] = $rawGrade !== '' ? strtoupper($rawGrade) : '—';

    if ($numScore !== null) {
        $scoreSum += $numScore;
        $scoreCount++;
    }
    if (in_array($gStatus, ['published', 'approved', 'released', 'submitted'], true) || $hasScore) {
        $publishedCount++;
    }

    $gUpper = $item['display_grade'];
    if ($credits > 0 && isset($gradePoints[$gUpper]) && ($hasScore || $rawGrade !== '')) {
        $gradedCredits += $credits;
        $weightedPoints += ($gradePoints[$gUpper] * $credits);
    }
}
unset($item);

$gpa = $gradedCredits > 0 ? round($weightedPoints / $gradedCredits, 2) : 0.00;
$avgScore = $scoreCount > 0 ? round($scoreSum / $scoreCount, 1) : 0.0;

$avatarUrl = user_avatar_url($stuInfo['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($stuInfo['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Exam Results — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-res-head {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 14px;
    }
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
    .mp-grade-pill {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      font-weight: 800;
      font-size: 12px;
      background: #ede9fe;
      color: #5b21b6;
      border: 1px solid #c4b5fd;
    }
    .mp-badge {
      padding: 4px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      display: inline-block;
    }
    .mp-badge-pub { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pend { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }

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
    .mp-stat-box.s-purple { border-left-color: #7c3aed !important; background: #f5f3ff !important; }
    .mp-stat-box.s-amber  { border-left-color: #d97706 !important; background: #fffbeb !important; }
    .mp-stat-lbl { font-size: 13px !important; font-weight: 700 !important; color: #1e293b !important; }
    .mp-stat-val { font-size: 20px !important; font-weight: 900 !important; color: #0f172a !important; }

    .mp-res-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-res-line {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #047857;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f0fdf4;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-res-line:nth-child(3n+2) {
      border-left-color: #0284c7;
      background: #f0f9ff;
    }
    .mp-res-line:nth-child(3n) {
      border-left-color: #7c3aed;
      background: #f5f3ff;
    }
    .mp-res-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-res-scores {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      align-items: center;
    }
    .mp-bd-box {
      display: flex;
      flex-direction: column;
      gap: 6px;
      padding: 8px 10px;
      border-radius: 8px;
      background: #ffffff;
      border: 1px solid #cbd5e1;
    }
    .mp-bd-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 12px;
      color: #1e293b;
      padding-bottom: 4px;
      border-bottom: 1px dashed #e2e8f0;
    }
    .mp-bd-row:last-child {
      border-bottom: none;
      padding-bottom: 0;
    }
    .mp-res-meta {
      font-size: 12px;
      color: #334155;
      line-height: 1.45;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
    }

    @media print {
      .mp-nav, .mp-logout-btn, .no-print { display: none !important; }
      body { background: #ffffff; }
      .mp-card { box-shadow: none; border: 1px solid #cbd5e1; }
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
    .mp-res-head button.mp-btn,
    #resFilter {
      width: 100% !important;
      max-width: 100% !important;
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
      <a href="results.php" class="mp-stu-link active"><span>Results</span><span>&rsaquo;</span></a>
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
        <div class="mp-header-sub">Student Exam Results &amp; GPA</div>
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
    <a href="results.php" class="active">Results</a>
    <a href="payment.php">Payment</a>
    <a href="history.php">History</a>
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

    <section class="mp-card">
      <div class="mp-res-head">
        <div>
          <h2 style="margin:0;">Academic Results Summary</h2>
          <div style="font-size:13px;color:#334155;margin-top:4px;">
            <strong><?= e($stuInfo['full_name'] ?? 'Student') ?></strong> (<?= e($stuInfo['student_id_no'] ?: 'N/A') ?>) &bull;
            <?= e($stuInfo['dept_name'] ?: 'General') ?>
          </div>
        </div>
        <button type="button" onclick="window.print();" class="mp-btn no-print">Print Grade Sheet</button>
      </div>

      <div class="mp-stats">
        <div class="mp-stat-box">
          <div class="mp-stat-lbl">Cumulative GPA</div>
          <div class="mp-stat-val"><?= number_format($gpa, 2) ?></div>
        </div>
        <div class="mp-stat-box s-blue">
          <div class="mp-stat-lbl">Average Score</div>
          <div class="mp-stat-val"><?= number_format($avgScore, 1) ?>%</div>
        </div>
        <div class="mp-stat-box s-purple">
          <div class="mp-stat-lbl">Total Course Credits</div>
          <div class="mp-stat-val"><?= (int)$totalCredits ?> Cr</div>
        </div>
        <div class="mp-stat-box s-amber">
          <div class="mp-stat-lbl">Published Grades</div>
          <div class="mp-stat-val"><?= (int)$publishedCount ?> / <?= count($results) ?></div>
        </div>
      </div>
    </section>

    <section class="mp-card">
      <div class="mp-res-head">
        <h3 style="margin:0;">Course Scores &amp; Grades</h3>
        <input type="text" id="resFilter" class="mp-input no-print" placeholder="Filter by course, term, grade...">
      </div>

      <div class="mp-res-list" id="resultsList">
        <?php if (empty($results)): ?>
          <div class="mp-res-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No course results available for your current department and term yet.
          </div>
        <?php else: ?>
          <?php foreach ($results as $r): ?>
            <?php
              $gs = strtolower(trim((string)($r['grade_status'] ?? 'pending')));
              $hasSc = ($r['score'] !== null && $r['score'] !== '');
              $isPub = in_array($gs, ['published', 'approved', 'released', 'submitted'], true) || $hasSc;
              $scoreTxt = $hasSc ? number_format((float)$r['score'], 2) . '%' : '—';
              $subBd = is_array($r['submitted_breakdown'] ?? null) ? $r['submitted_breakdown'] : [];
              $tplBd = is_array($r['template_components'] ?? null) ? $r['template_components'] : [];
            ?>
            <div class="mp-res-line mp-res-item">
              <div class="mp-res-top">
                <div>
                  <span class="mp-code-pill"><?= e($r['code']) ?></span>
                  <strong style="margin-left:6px;"><?= e($r['title']) ?></strong>
                </div>
                <span class="mp-badge <?= $isPub ? 'mp-badge-pub' : 'mp-badge-pend' ?>">
                  <?= e($isPub ? ucfirst($gs ?: 'submitted') : (!empty($tplBd) ? 'Grade Sheet Ready' : 'Draft')) ?>
                </span>
              </div>
              <div class="mp-res-scores">
                <span class="mp-badge mp-badge-info">Total Score: <?= e($scoreTxt) ?></span>
                <span class="mp-grade-pill">Grade: <?= e($r['display_grade']) ?></span>
                <span class="mp-badge mp-badge-pub"><?= (int)$r['credit_hours'] ?> Cr</span>
              </div>

              <?php if (!empty($subBd)): ?>
                <div class="mp-bd-box">
                  <div style="font-size:11px;font-weight:800;color:#065f46;text-transform:uppercase;">Assessment Breakdown</div>
                  <?php foreach ($subBd as $bItem): ?>
                    <div class="mp-bd-row">
                      <span><strong><?= e((string)($bItem['label'] ?? 'Component')) ?></strong></span>
                      <span><strong><?= ($bItem['score'] !== null && $bItem['score'] !== '') ? e((string)$bItem['score']) : '—' ?></strong> / <?= e((string)($bItem['max'] ?? '100')) ?></span>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php elseif (!empty($tplBd)): ?>
                <div class="mp-bd-box">
                  <div style="font-size:11px;font-weight:800;color:#0284c7;text-transform:uppercase;">Assessment Structure (Awaiting Scores)</div>
                  <?php foreach ($tplBd as $tItem): ?>
                    <div class="mp-bd-row">
                      <span><strong><?= e((string)($tItem['label'] ?? 'Component')) ?></strong></span>
                      <span>— / <?= e((string)($tItem['max'] ?? '100')) ?></span>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>

              <div class="mp-res-meta">
                <div><strong>Lecturer:</strong> <?= e($r['lecturer_name'] ?: 'TBA') ?></div>
                <div><strong>Term:</strong> <?= e($r['academic_year']) ?> &bull; <?= e($r['semester']) ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const inp = document.getElementById('resFilter');
      const box = document.getElementById('resultsList');
      if (!inp || !box) return;
      inp.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        box.querySelectorAll('.mp-res-item').forEach(function (item) {
          item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
        });
      });
    })();
  </script>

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
