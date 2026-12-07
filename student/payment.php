<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role('student', '../login.php');

$studentId = (int)($user['id'] ?? 0);
$errors = [];
$success = '';

$stuInfo = $user;
$stU = $conn->prepare("
    SELECT u.id, u.student_id_no, u.full_name, u.department_id,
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

// College receiving account details (customize as needed)
$collegeAccounts = [
    ['bank' => 'Commercial Bank of Ethiopia (CBE)', 'account_name' => 'Motta Polytechnic College', 'account_no' => '1000456789123'],
    ['bank' => 'Telebirr Merchant / Agent', 'account_name' => 'Motta Polytechnic College', 'account_no' => '0911223344'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_payment'])) {
    $paymentType   = trim((string)($_POST['payment_type'] ?? 'Semester Tuition'));
    $paymentMethod = trim((string)($_POST['payment_method'] ?? 'Bank Transfer'));
    $referenceNo   = trim((string)($_POST['reference_no'] ?? ''));
    $amountRaw     = trim((string)($_POST['amount'] ?? ''));
    $paymentMonth  = trim((string)($_POST['payment_month'] ?? ''));

    if ($paymentType === '') {
        $errors[] = 'Please select a payment type.';
    }
    if (!is_numeric($amountRaw) || (float)$amountRaw <= 0) {
        $errors[] = 'Please enter a valid amount greater than 0 ETB.';
    }
    if ($paymentMonth === '' || strlen($paymentMonth) > 30) {
        $errors[] = 'Please enter a valid payment month/term (max 30 characters).';
    }
    if ($referenceNo === '') {
        $errors[] = 'Please enter the bank or transaction reference number.';
    }

    // Validate & upload receipt photo
    $receiptPhotoPath = null;
    if (!isset($_FILES['receipt_photo']) || (int)($_FILES['receipt_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Please attach a photo/scan of your payment receipt.';
    } else {
        $errCode = (int)$_FILES['receipt_photo']['error'];
        if ($errCode !== UPLOAD_ERR_OK) {
            $errors[] = 'Failed to upload receipt photo (error code ' . $errCode . ').';
        } else {
            $tmpName = (string)$_FILES['receipt_photo']['tmp_name'];
            $size    = (int)$_FILES['receipt_photo']['size'];
            if ($size > 5 * 1024 * 1024) {
                $errors[] = 'Receipt photo must be 5 MB or smaller.';
            } else {
                $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
                $mime  = $finfo ? finfo_file($finfo, $tmpName) : mime_content_type($tmpName);
                if ($finfo) {
                    finfo_close($finfo);
                }
                $allowedMimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];
                if (!isset($allowedMimes[(string)$mime])) {
                    $errors[] = 'Only JPG, PNG, or WEBP receipt photos are allowed.';
                } else {
                    $ext = $allowedMimes[(string)$mime];
                    $fileName = 'rcp_' . $studentId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                    $targetDir = __DIR__ . '/../uploads/receipts';
                    if (!is_dir($targetDir)) {
                        @mkdir($targetDir, 0755, true);
                    }
                    $dest = $targetDir . '/' . $fileName;
                    if (!move_uploaded_file($tmpName, $dest)) {
                        $errors[] = 'Could not save uploaded receipt photo on server.';
                    } else {
                        $receiptPhotoPath = 'uploads/receipts/' . $fileName;
                    }
                }
            }
        }
    }

    if (empty($errors)) {
        $amount = round((float)$amountRaw, 2);
        $receiptNo = 'RCP-' . date('ymd') . '-' . random_int(1000, 9999);
        $status = 'Pending';

        $stmt = $conn->prepare("
            INSERT INTO payments (student_id, receipt_no, payment_type, payment_method, reference_no, receipt_photo, amount, payment_month, status, paid_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        if ($stmt) {
            $stmt->bind_param(
                'isssssdss',
                $studentId,
                $receiptNo,
                $paymentType,
                $paymentMethod,
                $referenceNo,
                $receiptPhotoPath,
                $amount,
                $paymentMonth,
                $status
            );
            if ($stmt->execute()) {
                $success = "Payment submitted ({$receiptNo}) with receipt photo. Status is Pending until Admin verifies.";
            } else {
                $errors[] = 'Database error saving payment: ' . $stmt->error;
            }
            $stmt->close();
        } else {
            $errors[] = 'Failed to prepare payment insert: ' . $conn->error;
        }
    }
}

// Fetch student's payments
$payments = [];
$totalApproved = 0.0;
$totalPending  = 0.0;

$stList = $conn->prepare("
    SELECT id, receipt_no, payment_type, payment_method, reference_no, receipt_photo, amount, payment_month, status, paid_at
    FROM payments
    WHERE student_id = ?
    ORDER BY id DESC
");
if ($stList) {
    $stList->bind_param('i', $studentId);
    $stList->execute();
    $res = $stList->get_result();
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $payments[] = $row;
            $amt = (float)($row['amount'] ?? 0);
            $stLower = strtolower((string)($row['status'] ?? 'pending'));
            if (in_array($stLower, ['approved', 'paid'], true)) {
                $totalApproved += $amt;
            } elseif ($stLower === 'pending') {
                $totalPending += $amt;
            }
        }
    }
    $stList->close();
}

$avatarUrl = user_avatar_url($stuInfo['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($stuInfo['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Fee Payment — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-stack-col {
      display: flex;
      flex-direction: column;
      gap: 14px;
      align-items: stretch;
    }
    .mp-field {
      margin-bottom: 12px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-field label {
      display: block;
      font-weight: 700;
      font-size: 13px;
      color: #0f172a;
      margin-bottom: 2px;
    }
    .mp-acct-box {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      border-left: 5px solid #059669;
      border-radius: 10px;
      padding: 12px 14px;
      margin-bottom: 10px;
      box-sizing: border-box;
    }
    .mp-acct-box:nth-child(even) {
      background: #f0f9ff;
      border-color: #bae6fd;
      border-left-color: #0284c7;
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
    .mp-badge-bad { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-btn-sm { padding: 7px 12px; font-size: 12px; font-weight: 700; }
    .mp-thumb {
      width: 56px;
      height: 56px;
      object-fit: cover;
      border-radius: 8px;
      border: 2px solid #0284c7;
    }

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
    .mp-stat-box.s-amber { border-left-color: #d97706 !important; background: #fffbeb !important; }
    .mp-stat-box.s-blue  { border-left-color: #0284c7 !important; background: #f0f9ff !important; }
    .mp-stat-lbl { font-size: 13px !important; font-weight: 700 !important; color: #1e293b !important; }
    .mp-stat-val { font-size: 20px !important; font-weight: 900 !important; color: #0f172a !important; }

    .mp-pay-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 12px;
    }
    .mp-pay-line {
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
    .mp-pay-line:nth-child(3n+2) {
      border-left-color: #0284c7;
      background: #f0f9ff;
    }
    .mp-pay-line:nth-child(3n) {
      border-left-color: #7c3aed;
      background: #f5f3ff;
    }
    .mp-pay-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-pay-body {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      border-top: 1px dashed #cbd5e1;
      padding-top: 8px;
      font-size: 12px;
      color: #334155;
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
    section.mp-card form .mp-input,
    section.mp-card form select,
    section.mp-card form input,
    section.mp-card form button,
    .mp-pay-line a.mp-btn {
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
      <a href="payment.php" class="mp-stu-link active"><span>Payment</span><span>&rsaquo;</span></a>
      <a href="history.php" class="mp-stu-link"><span>History</span><span>&rsaquo;</span></a>
      <a href="receipt.php" class="mp-stu-link"><span>Receipt</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Student Tuition &amp; Fee Payment Verification</div>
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
    <a href="payment.php" class="active">Payment</a>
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

    <?php if ($success !== ''): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <div class="mp-stats">
      <div class="mp-stat-box">
        <div class="mp-stat-lbl">APPROVED / PAID (ETB)</div>
        <div class="mp-stat-val"><?= number_format($totalApproved, 2) ?></div>
      </div>
      <div class="mp-stat-box s-amber">
        <div class="mp-stat-lbl">PENDING VERIFICATION (ETB)</div>
        <div class="mp-stat-val"><?= number_format($totalPending, 2) ?></div>
      </div>
      <div class="mp-stat-box s-blue">
        <div class="mp-stat-lbl">PAYMENT RECORDS</div>
        <div class="mp-stat-val"><?= count($payments) ?></div>
      </div>
    </div>

    <div class="mp-stack-col">
      <section class="mp-card">
        <h2 style="margin-top:0;">1. College Receiving Accounts</h2>
        <p style="color:#475569;margin-top:0;font-size:13px;">Transfer your fee to one of the college accounts below, then submit the amount, reference number, and receipt photo.</p>
        <?php foreach ($collegeAccounts as $acc): ?>
          <div class="mp-acct-box">
            <div><strong><?= e($acc['bank']) ?></strong></div>
            <div style="font-size:13px;color:#334155;">Account Name: <strong><?= e($acc['account_name']) ?></strong></div>
            <div style="font-size:14px;color:#0f172a;">Account / No: <strong><?= e($acc['account_no']) ?></strong></div>
          </div>
        <?php endforeach; ?>

        <h3 style="margin-top:16px;">2. Submit Payment &amp; Receipt Photo</h3>
        <form method="POST" action="payment.php" enctype="multipart/form-data">
          <div class="mp-field">
            <label for="payment_type">Payment Type *</label>
            <select id="payment_type" name="payment_type" class="mp-input" required>
              <option value="Semester Tuition">Semester Tuition</option>
              <option value="Registration Fee">Registration Fee</option>
              <option value="Exam / ID Fee">Exam / ID Fee</option>
              <option value="Other College Fee">Other College Fee</option>
            </select>
          </div>

          <div class="mp-field">
            <label for="payment_method">Payment Channel *</label>
            <select id="payment_method" name="payment_method" class="mp-input" required>
              <option value="Bank Transfer (CBE)">Bank Transfer (CBE)</option>
              <option value="Telebirr">Telebirr</option>
              <option value="Other Bank">Other Bank</option>
            </select>
          </div>

          <div class="mp-field">
            <label for="amount">Amount Sent (ETB) *</label>
            <input id="amount" type="number" step="0.01" min="1" name="amount" class="mp-input" placeholder="1200.00" required>
          </div>

          <div class="mp-field">
            <label for="reference_no">Transaction / Bank Reference No *</label>
            <input id="reference_no" type="text" name="reference_no" class="mp-input" placeholder="e.g. FT26339XXXXX" required>
          </div>

          <div class="mp-field">
            <label for="payment_month">Payment Month / Term (max 30 chars) *</label>
            <input id="payment_month" type="text" name="payment_month" maxlength="30" class="mp-input" value="December 2026" required>
          </div>

          <div class="mp-field">
            <label for="receipt_photo">Receipt Photo (JPG, PNG, WEBP — max 5 MB) *</label>
            <input id="receipt_photo" type="file" name="receipt_photo" accept="image/jpeg,image/png,image/webp" class="mp-input" required>
          </div>

          <button type="submit" name="submit_payment" value="1" class="mp-btn mp-btn-blue">Submit for Admin Approval</button>
        </form>
      </section>

      <section class="mp-card">
        <div style="display:flex;flex-direction:column;gap:8px;">
          <h2 style="margin:0;">My Payments (<?= count($payments) ?>)</h2>
          <a href="receipt.php" class="mp-btn mp-btn-blue mp-btn-sm">View Receipts</a>
        </div>

        <div class="mp-pay-list">
          <?php if (empty($payments)): ?>
            <div class="mp-pay-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
              No payment records yet.
            </div>
          <?php else: ?>
            <?php foreach ($payments as $p): ?>
              <?php
                $st = strtolower((string)($p['status'] ?? 'pending'));
                $cls = in_array($st, ['approved', 'paid'], true) ? 'mp-badge-ok' : ($st === 'rejected' ? 'mp-badge-bad' : 'mp-badge-warn');
                $photoSrc = !empty($p['receipt_photo']) ? ('../' . ltrim((string)$p['receipt_photo'], '/')) : '';
              ?>
              <div class="mp-pay-line">
                <div class="mp-pay-top">
                  <div>
                    <strong style="font-size:14px;"><?= e($p['receipt_no']) ?></strong>
                    <div style="font-size:12px;color:#334155;"><?= e($p['payment_type']) ?> &bull; <?= e($p['payment_month']) ?></div>
                  </div>
                  <span class="mp-badge <?= e($cls) ?>"><?= e(strtoupper($st)) ?></span>
                </div>
                <div class="mp-pay-body">
                  <div>
                    <div><span class="mp-badge mp-badge-info"><?= number_format((float)$p['amount'], 2) ?> ETB</span></div>
                    <div style="margin-top:4px;"><strong>Ref:</strong> <?= e($p['reference_no'] ?: '—') ?></div>
                  </div>
                  <?php if ($photoSrc !== ''): ?>
                    <a href="<?= e($photoSrc) ?>" target="_blank">
                      <img src="<?= e($photoSrc) ?>" alt="Receipt" class="mp-thumb" onerror="this.style.display='none'">
                    </a>
                  <?php else: ?>
                    <span>—</span>
                  <?php endif; ?>
                </div>
                <div>
                  <a href="receipt.php?id=<?= (int)$p['id'] ?>" class="mp-btn mp-btn-blue mp-btn-sm">View Receipt</a>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    </div>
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
