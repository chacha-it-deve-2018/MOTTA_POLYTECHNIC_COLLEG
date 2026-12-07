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

$courses = [];
$whereParts = [
    "r.student_id = ?",
    "LOWER(TRIM(COALESCE(r.status, ''))) IN ('approved', 'pending')"
];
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
    SELECT r.id AS reg_id, r.academic_year, r.semester, r.status AS reg_status,
           c.id AS course_id, c.code, c.title, c.credit_hours, c.year_level,
           d.name AS dept_name, u.full_name AS lecturer_name
    FROM registrations r
    JOIN courses c ON c.id = r.course_id
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN users u ON u.id = c.lecturer_id
    WHERE " . implode(" AND ", $whereParts) . "
    ORDER BY c.code ASC
");
if ($st) {
    $st->bind_param($types, ...$params);
    $st->execute();
    $res = $st->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $courses[] = $row;
        }
    }
    $st->close();
} else {
    $errors[] = 'Failed to load registered courses for timetable: ' . $conn->error;
}

$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$slots = [
    '08:30 - 10:00',
    '10:15 - 11:45',
    '02:00 - 03:30',
    '03:45 - 05:15',
];

$scheduleGrid = [];
foreach ($slots as $s) {
    foreach ($days as $d) {
        $scheduleGrid[$s][$d] = [];
    }
}

$courseSlots = [];
foreach ($courses as $idx => $c) {
    $day1 = $days[$idx % count($days)];
    $slot1 = $slots[$idx % count($slots)];
    $day2 = $days[($idx + 2) % count($days)];
    $slot2 = $slots[($idx + 1) % count($slots)];

    $scheduleGrid[$slot1][$day1][] = $c;
    if ((int)($c['credit_hours'] ?? 3) >= 3) {
        $scheduleGrid[$slot2][$day2][] = $c;
    }
    $courseSlots[(int)$c['course_id']] = [
        $day1 . ' (' . $slot1 . ')',
        ((int)($c['credit_hours'] ?? 3) >= 3) ? ($day2 . ' (' . $slot2 . ')') : null,
    ];
}

$avatarUrl = user_avatar_url($stuInfo['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($stuInfo['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Class Timetable — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-tt-head {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 14px;
    }
    .mp-tt-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
    }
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
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-badge-purple { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }

    .mp-day-stack {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }
    .mp-day-card {
      border: 1px solid #cbd5e1;
      border-left: 6px solid #047857;
      border-radius: 12px;
      padding: 12px 14px;
      background: #f0fdf4;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-day-card.d-tue { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-day-card.d-wed { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-day-card.d-thu { border-left-color: #d97706; background: #fffbeb; }
    .mp-day-card.d-fri { border-left-color: #db2777; background: #fdf2f8; }

    .mp-day-title {
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-weight: 800;
      font-size: 14px;
      color: #0f172a;
      padding-bottom: 4px;
      border-bottom: 1px dashed #cbd5e1;
    }
    .mp-slot-box {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 4px solid #047857;
      border-radius: 8px;
      padding: 9px 11px;
      font-size: 12px;
      display: flex;
      flex-direction: column;
      gap: 3px;
    }
    .mp-slot-time {
      font-size: 11px;
      font-weight: 800;
      color: #075985;
    }
    .mp-slot-code { font-weight: 800; color: #065f46; }
    .mp-slot-title { color: #0f172a; font-weight: 700; }
    .mp-slot-lec { color: #475569; font-size: 11px; }

    .mp-sum-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-sum-line {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #0284c7;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f0f9ff;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
    }
    .mp-sum-line:nth-child(3n+2) {
      border-left-color: #059669;
      background: #f0fdf4;
    }
    .mp-sum-line:nth-child(3n) {
      border-left-color: #7c3aed;
      background: #f5f3ff;
    }
    .mp-sum-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-sum-meta {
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
    .mp-tt-actions a.mp-btn,
    .mp-tt-actions button.mp-btn {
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
      <a href="timetable.php" class="mp-stu-link active"><span>Timetable</span><span>&rsaquo;</span></a>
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
        <div class="mp-header-sub">Weekly Class Timetable</div>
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
    <a href="timetable.php" class="active">Timetable</a>
    <a href="results.php">Results</a>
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
      <div class="mp-tt-head">
        <div>
          <h2 style="margin:0;">Weekly Class Schedule</h2>
          <div style="font-size:13px;color:#334155;margin-top:4px;">
            <strong><?= e($stuInfo['full_name'] ?? 'Student') ?></strong> &bull;
            Section: <strong><?= e($stuInfo['section'] ?: 'Section 1') ?></strong> &bull;
            Courses: <span class="mp-badge mp-badge-info"><?= count($courses) ?></span>
          </div>
        </div>
        <div class="mp-tt-actions no-print">
          <a href="registration.php" class="mp-btn mp-btn-blue">Add / Drop Courses</a>
          <button type="button" onclick="window.print();" class="mp-btn">Print Timetable</button>
        </div>
      </div>

      <?php if (empty($courses)): ?>
        <div class="mp-alert-err">
          You have no active or pending registered courses for your current department and term. Visit <a href="registration.php">Registration</a> to enroll in courses.
        </div>
      <?php else: ?>
        <div class="mp-day-stack">
          <?php
            $dayClsMap = [
              'Monday'    => '',
              'Tuesday'   => 'd-tue',
              'Wednesday' => 'd-wed',
              'Thursday'  => 'd-thu',
              'Friday'    => 'd-fri',
            ];
          ?>
          <?php foreach ($days as $dayName): ?>
            <?php
              $dayTotal = 0;
              foreach ($slots as $sChk) {
                $dayTotal += count($scheduleGrid[$sChk][$dayName] ?? []);
              }
              $dCls = $dayClsMap[$dayName] ?? '';
            ?>
            <div class="mp-day-card <?= e($dCls) ?>">
              <div class="mp-day-title">
                <span><?= e($dayName) ?></span>
                <span class="mp-badge mp-badge-purple"><?= (int)$dayTotal ?> Session(s)</span>
              </div>
              <?php foreach ($slots as $slotLabel): ?>
                <?php $items = $scheduleGrid[$slotLabel][$dayName] ?? []; ?>
                <?php foreach ($items as $it): ?>
                  <div class="mp-slot-box">
                    <div class="mp-slot-time"><?= e($slotLabel) ?></div>
                    <div class="mp-slot-code"><?= e($it['code']) ?> — <span class="mp-slot-title"><?= e($it['title']) ?></span></div>
                    <div class="mp-slot-lec">Lecturer: <?= e($it['lecturer_name'] ?: 'TBA') ?></div>
                  </div>
                <?php endforeach; ?>
              <?php endforeach; ?>
              <?php if ($dayTotal === 0): ?>
                <div style="font-size:12px;color:#64748b;">No scheduled sessions on <?= e($dayName) ?>.</div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="mp-card">
      <h3 style="margin-top:0;">Enrolled Courses Session Summary</h3>
      <div class="mp-sum-list">
        <?php if (empty($courses)): ?>
          <div class="mp-sum-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No courses to display.
          </div>
        <?php else: ?>
          <?php foreach ($courses as $c): ?>
            <?php
              $sList = array_filter($courseSlots[(int)$c['course_id']] ?? []);
              $stLow = strtolower(trim((string)($c['reg_status'] ?? 'pending')));
              $stBadge = $stLow === 'approved' ? 'mp-badge-ok' : 'mp-badge-warn';
            ?>
            <div class="mp-sum-line">
              <div class="mp-sum-top">
                <div>
                  <span class="mp-badge mp-badge-info"><?= e($c['code']) ?></span>
                  <strong style="margin-left:6px;"><?= e($c['title']) ?></strong>
                </div>
                <div>
                  <span class="mp-badge mp-badge-purple"><?= (int)$c['credit_hours'] ?> Cr</span>
                  <span class="mp-badge <?= e($stBadge) ?>"><?= e(ucfirst((string)$c['reg_status'])) ?></span>
                </div>
              </div>
              <div class="mp-sum-meta">
                <div><strong>Lecturer:</strong> <?= e($c['lecturer_name'] ?: 'TBA') ?></div>
                <div><strong>Sessions:</strong> <?= e(implode(', ', $sList)) ?></div>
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
