<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role('student', '../login.php');

$studentId = (int)($user['id'] ?? 0);
$errors = [];

$stuInfo = $user;
$stU = $conn->prepare("
    SELECT u.id, u.student_id_no, u.full_name, u.email, u.department_id,
           u.year_level, u.semester, u.section, u.profile_photo, d.name AS dept_name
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

// Load all receipts belonging to this student
$receipts = [];
$stAll = $conn->prepare("
    SELECT p.id, p.receipt_no, p.student_id, p.payment_type, p.amount, p.payment_month, p.status, p.paid_at,
           u.full_name, u.student_id_no, u.email, u.year_level, u.semester, u.section,
           d.name AS dept_name
    FROM payments p
    JOIN users u ON u.id = p.student_id
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE p.student_id = ?
    ORDER BY p.id DESC
");
if ($stAll) {
    $stAll->bind_param('i', $studentId);
    $stAll->execute();
    $resAll = $stAll->get_result();
    if ($resAll) {
        while ($row = $resAll->fetch_assoc()) {
            $receipts[] = $row;
        }
    }
    $stAll->close();
} else {
    $errors[] = 'Failed to query payment receipts: ' . $conn->error;
}

// Select specific receipt by ?id=... or ?receipt=... or latest receipt
$selected = null;
$reqId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$reqNo = isset($_GET['receipt']) ? strtoupper(trim((string)$_GET['receipt'])) : '';

if ($reqId > 0) {
    foreach ($receipts as $r) {
        if ((int)$r['id'] === $reqId) {
            $selected = $r;
            break;
        }
    }
} elseif ($reqNo !== '') {
    foreach ($receipts as $r) {
        if (strtoupper((string)$r['receipt_no']) === $reqNo) {
            $selected = $r;
            break;
        }
    }
}

if (!$selected && !empty($receipts)) {
    $selected = $receipts[0];
}

$avatarUrl = user_avatar_url($stuInfo['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($stuInfo['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Payment Receipt — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-rcp-toolbar {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 12px;
    }
    .mp-rcp-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
      width: 100%;
    }
    .mp-rcp-sheet {
      background: #ffffff;
      border: 2px solid #cbd5e1;
      border-top: 6px solid #047857;
      border-radius: 12px;
      padding: 16px 14px;
      width: 100%;
      max-width: 100%;
      margin: 0 auto 14px auto;
      box-sizing: border-box;
    }
    .mp-rcp-top {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 10px;
      padding-bottom: 12px;
      border-bottom: 2px solid #047857;
      margin-bottom: 12px;
    }
    .mp-rcp-brand {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .mp-rcp-no-box {
      width: 100%;
      background: #f0f9ff;
      border-left: 4px solid #0284c7;
      border-radius: 8px;
      padding: 8px 12px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-rcp-stack {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-bottom: 12px;
      font-size: 13px;
    }
    .mp-rcp-box {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      border-left: 5px solid #059669;
      border-radius: 10px;
      padding: 12px;
      box-sizing: border-box;
    }
    .mp-rcp-box.b-sky {
      background: #f0f9ff;
      border-color: #bae6fd;
      border-left-color: #0284c7;
    }
    .mp-rcp-box.b-purple {
      background: #f5f3ff;
      border-color: #ddd6fe;
      border-left-color: #7c3aed;
    }
    .mp-rcp-line {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      padding: 5px 0;
      border-bottom: 1px dashed rgba(15, 23, 42, 0.12);
    }
    .mp-rcp-line:last-child {
      border-bottom: none;
    }
    .mp-rcp-amt-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      background: linear-gradient(135deg, #065f46 0%, #047857 100%);
      border-radius: 10px;
      padding: 14px 16px;
      margin-top: 10px;
      font-size: 16px;
      font-weight: 800;
      color: #ffffff;
      box-sizing: border-box;
    }
    .mp-badge {
      padding: 4px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      display: inline-block;
    }
    .mp-badge-paid { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    @media print {
      .mp-nav, .mp-logout-btn, .no-print { display: none !important; }
      body { background: #ffffff; }
      .mp-container { margin: 0; padding: 0; max-width: 100%; }
      .mp-rcp-sheet { border: 1px solid #94a3b8; max-width: 100%; }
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
    .mp-rcp-toolbar form,
    .mp-rcp-toolbar select,
    .mp-rcp-actions a,
    .mp-rcp-actions button {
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
      <a href="results.php" class="mp-stu-link"><span>Results</span><span>&rsaquo;</span></a>
      <a href="payment.php" class="mp-stu-link"><span>Payment</span><span>&rsaquo;</span></a>
      <a href="history.php" class="mp-stu-link"><span>History</span><span>&rsaquo;</span></a>
      <a href="receipt.php" class="mp-stu-link active"><span>Receipt</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Official Fee Payment Receipt</div>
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
    <a href="history.php">History</a>
    <a href="receipt.php" class="active">Receipt</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?>
          <div><?= e($eMsg) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <section class="mp-card no-print">
      <div class="mp-rcp-toolbar">
        <form method="GET" style="display:flex;flex-direction:column;gap:8px;width:100%;">
          <label class="mp-label" style="margin:0;">Select Receipt:</label>
          <select name="id" class="mp-select" onchange="this.form.submit();">
            <?php if (empty($receipts)): ?>
              <option value="">No receipts available</option>
            <?php else: ?>
              <?php foreach ($receipts as $rc): ?>
                <option value="<?= (int)$rc['id'] ?>" <?= ($selected && (int)$selected['id'] === (int)$rc['id']) ? 'selected' : '' ?>>
                  <?= e($rc['receipt_no']) ?> — <?= e($rc['payment_type']) ?> (<?= number_format((float)$rc['amount'], 2) ?> ETB)
                </option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
        </form>

        <div class="mp-rcp-actions">
          <a href="payment.php" class="mp-btn mp-btn-blue">New Payment</a>
          <?php if ($selected): ?>
            <button type="button" onclick="window.print();" class="mp-btn">Print Receipt</button>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <?php if (!$selected): ?>
      <section class="mp-card" style="text-align:center;color:#64748b;">
        <h3 style="margin-top:0;">No Payment Receipts Found</h3>
        <p>You have not made any fee payments yet. Go to <a href="payment.php">Payment</a> to submit a fee payment and generate a receipt.</p>
      </section>
    <?php else: ?>
      <?php $isPaid = (($selected['status'] ?? '') === 'Paid'); ?>
      <section class="mp-rcp-sheet">
        <div class="mp-rcp-top">
          <div class="mp-rcp-brand">
            <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College" class="mp-logo" onerror="this.style.display='none'">
            <div>
              <h2 style="margin:0;color:#065f46;font-size:17px;">Motta Polytechnic College</h2>
              <div style="font-size:12px;color:#475569;">Finance &amp; Bursar Office — Official Payment Receipt</div>
            </div>
          </div>
          <div class="mp-rcp-no-box">
            <div>
              <div style="font-size:11px;color:#0369a1;font-weight:700;">Receipt #<?= e($selected['receipt_no']) ?></div>
              <div style="font-size:12px;color:#334155;">Ref ID: #<?= (int)$selected['id'] ?></div>
            </div>
            <span class="mp-badge <?= $isPaid ? 'mp-badge-paid' : 'mp-badge-pending' ?>">
              <?= e($selected['status']) ?>
            </span>
          </div>
        </div>

        <div class="mp-rcp-stack">
          <div class="mp-rcp-box">
            <div style="font-weight:800;color:#065f46;margin-bottom:6px;">Student Details</div>
            <div class="mp-rcp-line"><span><strong>Name:</strong></span><span><?= e($selected['full_name']) ?></span></div>
            <div class="mp-rcp-line"><span><strong>Student ID:</strong></span><span><?= e($selected['student_id_no'] ?: 'N/A') ?></span></div>
            <div class="mp-rcp-line"><span><strong>Department:</strong></span><span><?= e($stuInfo['dept_name'] ?: ($selected['dept_name'] ?: 'General')) ?></span></div>
            <div class="mp-rcp-line"><span><strong>Level / Sem:</strong></span><span><?= e($stuInfo['year_level'] ?: ($selected['year_level'] ?: '1st Year')) ?> &bull; <?= e($stuInfo['semester'] ?: ($selected['semester'] ?: '1st Semester')) ?></span></div>
          </div>

          <div class="mp-rcp-box b-sky">
            <div style="font-weight:800;color:#0369a1;margin-bottom:6px;">Payment Details</div>
            <div class="mp-rcp-line"><span><strong>Fee Category:</strong></span><span><?= e($selected['payment_type']) ?></span></div>
            <div class="mp-rcp-line"><span><strong>Billing Period:</strong></span><span><?= e($selected['payment_month']) ?></span></div>
            <div class="mp-rcp-line"><span><strong>Issued Date:</strong></span><span><?= e($selected['paid_at'] ?: date('Y-m-d H:i:s')) ?></span></div>
          </div>

          <div class="mp-rcp-box b-purple">
            <div style="font-weight:800;color:#5b21b6;margin-bottom:6px;">Fee Breakdown</div>
            <div class="mp-rcp-line"><span><strong>Description:</strong></span><span><?= e($selected['payment_type']) ?></span></div>
            <div class="mp-rcp-line"><span><strong>Period:</strong></span><span><?= e($selected['payment_month']) ?></span></div>
            <div class="mp-rcp-line"><span><strong>Status:</strong></span><span><span class="mp-badge <?= $isPaid ? 'mp-badge-paid' : 'mp-badge-pending' ?>"><?= e($selected['status']) ?></span></span></div>
            <div class="mp-rcp-line"><span><strong>Amount:</strong></span><span><span class="mp-badge mp-badge-info"><?= number_format((float)$selected['amount'], 2) ?> ETB</span></span></div>
          </div>
        </div>

        <div class="mp-rcp-amt-row">
          <span>Total Amount</span>
          <span><?= number_format((float)$selected['amount'], 2) ?> ETB</span>
        </div>

        <div style="margin-top:14px;font-size:12px;color:#475569;display:flex;flex-direction:column;gap:4px;">
          <div><strong>System:</strong> Motta Polytechnic College Portal</div>
          <div><strong>Printed:</strong> <?= e(date('Y-m-d H:i')) ?></div>
        </div>
      </section>
    <?php endif; ?>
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
