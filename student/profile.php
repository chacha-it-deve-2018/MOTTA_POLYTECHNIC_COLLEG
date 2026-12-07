<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role('student', '../login.php');

$studentId = (int)($user['id'] ?? 0);
$msg = '';
$err = '';

$allowedSecs = ['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'];

function load_student_profile(mysqli $conn, int $id): ?array {
    $st = $conn->prepare("
        SELECT u.id, u.student_id_no, u.full_name, u.email, u.role, u.department_id,
               u.year_level, u.semester, u.section, u.profile_photo, u.status, u.created_at,
               d.name AS dept_name, d.code AS dept_code
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE u.id = ? AND u.role = 'student'
        LIMIT 1
    ");
    if (!$st) return null;
    $st->bind_param('i', $id);
    $st->execute();
    $res = $st->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $st->close();
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim((string)($_POST['full_name'] ?? ''));
    $section  = trim((string)($_POST['section'] ?? 'Section 1'));
    $newPass  = (string)($_POST['new_password'] ?? '');
    $confPass = (string)($_POST['confirm_password'] ?? '');

    if ($fullName === '' || mb_strlen($fullName) > 150) {
        $err = 'Full name is required and must be 150 characters or less.';
    } elseif (!in_array($section, $allowedSecs, true)) {
        $err = 'Please select a valid section.';
    } elseif ($newPass !== '' && strlen($newPass) < 4) {
        $err = 'New password must be at least 4 characters.';
    } elseif ($newPass !== '' && $newPass !== $confPass) {
        $err = 'New password and confirmation password do not match.';
    } else {
        $photoDb = null;
        if (!empty($_FILES['profile_photo']['name']) && (int)($_FILES['profile_photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $code = (int)$_FILES['profile_photo']['error'];
            $size = (int)($_FILES['profile_photo']['size'] ?? 0);
            if ($code !== UPLOAD_ERR_OK) {
                $err = 'Photo upload failed (error code ' . $code . ').';
            } elseif ($size <= 0 || $size > 3 * 1024 * 1024) {
                $err = 'Profile photo must be smaller than 3MB.';
            } else {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime  = $finfo ? finfo_file($finfo, $_FILES['profile_photo']['tmp_name']) : '';
                if ($finfo) finfo_close($finfo);
                $extMap = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];
                if (!isset($extMap[$mime])) {
                    $err = 'Only JPG, PNG, and WEBP images are supported.';
                } else {
                    $dir = __DIR__ . '/../uploads/profiles';
                    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                        $err = 'Unable to create profile upload folder.';
                    } else {
                        $fname = 'stu_' . $studentId . '_' . time() . '_' . random_int(100, 999) . '.' . $extMap[$mime];
                        if (move_uploaded_file($_FILES['profile_photo']['tmp_name'], $dir . '/' . $fname)) {
                            $photoDb = 'uploads/profiles/' . $fname;
                        } else {
                            $err = 'Failed to move uploaded profile image.';
                        }
                    }
                }
            }
        }

        if ($err === '') {
            if ($photoDb !== null && $newPass !== '') {
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $st = $conn->prepare("UPDATE users SET full_name = ?, section = ?, profile_photo = ?, password = ? WHERE id = ? AND role = 'student'");
                $st->bind_param('ssssi', $fullName, $section, $photoDb, $hash, $studentId);
            } elseif ($photoDb !== null) {
                $st = $conn->prepare("UPDATE users SET full_name = ?, section = ?, profile_photo = ? WHERE id = ? AND role = 'student'");
                $st->bind_param('sssi', $fullName, $section, $photoDb, $studentId);
            } elseif ($newPass !== '') {
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $st = $conn->prepare("UPDATE users SET full_name = ?, section = ?, password = ? WHERE id = ? AND role = 'student'");
                $st->bind_param('sssi', $fullName, $section, $hash, $studentId);
            } else {
                $st = $conn->prepare("UPDATE users SET full_name = ?, section = ? WHERE id = ? AND role = 'student'");
                $st->bind_param('ssi', $fullName, $section, $studentId);
            }

            if (isset($st) && $st) {
                if ($st->execute()) {
                    $msg = 'Your profile details have been updated successfully.';
                } else {
                    $err = 'Failed to update profile: ' . $st->error;
                }
                $st->close();
            }
        }
    }
}

$fresh = load_student_profile($conn, $studentId);
if ($fresh) {
    $user = array_merge($user, $fresh);
    $_SESSION['user'] = array_merge($_SESSION['user'], $fresh);
}

$avatarUrl = user_avatar_url($user['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($user['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Profile — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-grid-2 { display: grid; grid-template-columns: 1fr 1.4fr; gap: 18px; align-items: start; }
    @media (max-width: 900px) { .mp-grid-2 { grid-template-columns: 1fr; } }
    .mp-form-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    @media (max-width: 600px) { .mp-form-row-2 { grid-template-columns: 1fr; } }
    .mp-profile-card-top { text-align: center; padding-bottom: 14px; border-bottom: 1px solid #e2e8f0; margin-bottom: 14px; }
    .mp-big-pic {
      width: 104px;
      height: 104px;
      border-radius: 50%;
      object-fit: cover;
      border: 3px solid #047857;
      background: #ecfdf5;
      color: #065f46;
      font-size: 36px;
      font-weight: 800;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }
    .mp-info-list { list-style: none; padding: 0; margin: 0; font-size: 13px; }
    .mp-info-list li { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px dashed #e2e8f0; gap: 10px; }
    .mp-info-lbl { color: #64748b; font-weight: 700; }
    .mp-info-val { color: #0f172a; font-weight: 700; text-align: right; }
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
  }
  @media (max-width: 768px) {
    main.mp-container { padding: 12px 10px !important; }
    section.mp-card { padding: 14px 12px !important; border-radius: 12px !important; }
    section.mp-card form,
    .mp-stu-banner {
      flex-direction: column !important;
      align-items: stretch !important;
      gap: 10px !important;
    }
    .mp-stu-profile-left {
      flex-direction: column !important;
      align-items: flex-start !important;
      gap: 10px !important;
    }
    section.mp-card form > div,
    section.mp-card form .mp-input,
    section.mp-card form select,
    section.mp-card form input,
    section.mp-card form button,
    .mp-stu-banner .mp-btn {
      width: 100% !important;
      max-width: 100% !important;
      text-align: center !important;
      box-sizing: border-box !important;
    }
    .mp-quick-grid {
      grid-template-columns: 1fr !important;
    }
    .mp-table th, .mp-table td { padding: 8px 8px !important; font-size: 12px !important; }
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
      <a href="profile.php" class="mp-stu-link active"><span>Profile</span><span>&rsaquo;</span></a>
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
        <div class="mp-header-sub">Student Profile &amp; Account Settings</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ''): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($user['full_name'] ?? 'Student') ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="profile.php" class="active">Profile</a>
    <a href="registration.php">Registration</a>
    <a href="timetable.php">Timetable</a>
    <a href="results.php">Results</a>
    <a href="payment.php">Payment</a>
    <a href="history.php">History</a>
    <a href="receipt.php">Receipt</a>
  </nav>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <div class="mp-grid-2">
      <section class="mp-card">
        <div class="mp-profile-card-top">
          <?php if ($avatarUrl !== ''): ?>
            <img id="liveAvatarPreview" src="<?= e($avatarUrl) ?>" alt="Student Photo" class="mp-big-pic" onerror="this.style.display='none'">
          <?php else: ?>
            <img id="liveAvatarPreview" src="" alt="Preview" class="mp-big-pic" style="display:none;">
            <span id="fallbackInitial" class="mp-big-pic"><?= e($initial) ?></span>
          <?php endif; ?>
          <h3 style="margin:10px 0 2px 0;"><?= e($user['full_name'] ?? 'Student') ?></h3>
          <div style="font-size:13px;color:#64748b;"><?= e($user['email'] ?? '') ?></div>
        </div>

        <ul class="mp-info-list">
          <li><span class="mp-info-lbl">Student ID</span><span class="mp-info-val"><?= e($user['student_id_no'] ?: 'N/A') ?></span></li>
          <li><span class="mp-info-lbl">Department</span><span class="mp-info-val"><?= e($user['dept_name'] ?: 'General') ?></span></li>
          <li><span class="mp-info-lbl">Year Level</span><span class="mp-info-val"><?= e($user['year_level'] ?: '1st Year') ?></span></li>
          <li><span class="mp-info-lbl">Semester</span><span class="mp-info-val"><?= e($user['semester'] ?: '1st Semester') ?></span></li>
          <li><span class="mp-info-lbl">Section</span><span class="mp-info-val"><?= e($user['section'] ?: 'Section 1') ?></span></li>
          <li><span class="mp-info-lbl">Account Status</span><span class="mp-info-val"><?= e(ucfirst((string)($user['status'] ?? 'active'))) ?></span></li>
        </ul>
      </section>

      <section class="mp-card">
        <h2 style="margin-top:0;">Update Profile Information</h2>
        <form method="POST" enctype="multipart/form-data" id="profileForm" novalidate>
          <div class="mp-form-group">
            <label class="mp-label">Full Name * (max 150 chars)</label>
            <input type="text" name="full_name" class="mp-input" maxlength="150" required value="<?= e($user['full_name'] ?? '') ?>">
          </div>

          <div class="mp-form-group">
            <label class="mp-label">Email Address (Managed by Administration)</label>
            <input type="email" class="mp-input" value="<?= e($user['email'] ?? '') ?>" disabled style="background:#f8fafc;color:#64748b;">
          </div>

          <div class="mp-form-row-2">
            <div class="mp-form-group">
              <label class="mp-label">Department</label>
              <input type="text" class="mp-input" value="<?= e($user['dept_name'] ?: 'General') ?>" disabled style="background:#f8fafc;color:#64748b;">
            </div>
            <div class="mp-form-group">
              <label class="mp-label">Section</label>
              <select name="section" class="mp-select">
                <?php foreach ($allowedSecs as $sc): ?>
                  <option value="<?= e($sc) ?>" <?= (($user['section'] ?? 'Section 1') === $sc) ? 'selected' : '' ?>><?= e($sc) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="mp-form-group">
            <label class="mp-label">Change Profile Photo (JPG, PNG, WEBP — max 3MB)</label>
            <input type="file" name="profile_photo" id="profilePhotoInput" accept="image/jpeg,image/png,image/webp">
          </div>

          <div class="mp-form-row-2">
            <div class="mp-form-group">
              <label class="mp-label">New Password (optional, min 4 chars)</label>
              <input type="password" name="new_password" class="mp-input" minlength="4" placeholder="Leave blank to keep current">
            </div>
            <div class="mp-form-group">
              <label class="mp-label">Confirm New Password</label>
              <input type="password" name="confirm_password" class="mp-input" minlength="4" placeholder="Repeat new password">
            </div>
          </div>

          <button type="submit" class="mp-btn" style="margin-top:10px;">Save Changes</button>
        </form>
      </section>
    </div>
  </main>

  <script>
    (function () {
      const fileInp = document.getElementById('profilePhotoInput');
      const imgPrev = document.getElementById('liveAvatarPreview');
      const initSpan = document.getElementById('fallbackInitial');
      if (fileInp && imgPrev) {
        fileInp.addEventListener('change', function () {
          const file = this.files && this.files[0];
          if (!file) return;
          if (file.size > 3 * 1024 * 1024) {
            alert('Profile photo must be 3MB or smaller.');
            this.value = '';
            return;
          }
          const reader = new FileReader();
          reader.onload = function (ev) {
            imgPrev.src = ev.target.result;
            imgPrev.style.display = 'inline-flex';
            if (initSpan) initSpan.style.display = 'none';
          };
          reader.readAsDataURL(file);
        });
      }

      const form = document.getElementById('profileForm');
      if (form) {
        form.addEventListener('submit', function (ev) {
          const nameVal = (form.querySelector('[name="full_name"]')?.value || '').trim();
          const p1 = form.querySelector('[name="new_password"]')?.value || '';
          const p2 = form.querySelector('[name="confirm_password"]')?.value || '';
          if (!nameVal) {
            ev.preventDefault();
            alert('Full name cannot be empty.');
            return;
          }
          if (p1 !== '' && p1.length < 4) {
            ev.preventDefault();
            alert('New password must be at least 4 characters.');
            return;
          }
          if (p1 !== '' && p1 !== p2) {
            ev.preventDefault();
            alert('Passwords do not match.');
          }
        });
      }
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
