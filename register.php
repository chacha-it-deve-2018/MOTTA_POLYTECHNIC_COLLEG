<?php
session_start();
require_once __DIR__ . '/db.php';

if (!function_exists('e')) {
    function e($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    }
}

$msg = '';
$err = '';

$depts = [];
$qD = $conn->query("SELECT id, name FROM departments ORDER BY name ASC");
if ($qD) {
    while ($r = $qD->fetch_assoc()) {
        $depts[] = $r;
    }
}

$fullName = trim((string)($_POST['full_name'] ?? ''));
$email    = trim((string)($_POST['email'] ?? ''));
$deptId   = (int)($_POST['department_id'] ?? 0);
$year     = trim((string)($_POST['year_level'] ?? '1st Year'));
$sem      = trim((string)($_POST['semester'] ?? '1st Semester'));
$sec      = trim((string)($_POST['section'] ?? 'Section 1'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass     = (string)($_POST['password'] ?? '');
    $repass   = (string)($_POST['confirm_password'] ?? '');

    if ($fullName === '' || $email === '' || $deptId <= 0) {
        $err = 'Please fill in your full name, email address, and department.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'Please enter a valid email address.';
    } elseif (strlen($pass) < 4) {
        $err = 'Password must be at least 4 characters long.';
    } elseif ($pass !== $repass) {
        $err = 'Password and Confirm Password do not match.';
    } else {
        $photoDb = null;
        if (!empty($_FILES['profile_photo']['name']) && (int)$_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo((string)$_FILES['profile_photo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $dir = __DIR__ . '/uploads/profiles';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                $fname = 'user_' . time() . '_' . rand(100, 999) . '.' . $ext;
                if (move_uploaded_file($_FILES['profile_photo']['tmp_name'], $dir . '/' . $fname)) {
                    $photoDb = 'uploads/profiles/' . $fname;
                }
            } else {
                $err = 'Profile photo must be JPG, JPEG, PNG, or WEBP.';
            }
        }

        if ($err === '') {
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            $idNo = 'MPC-' . date('y') . '-' . rand(1000, 9999);
            $st = $conn->prepare("INSERT INTO users (student_id_no, full_name, email, password, role, department_id, year_level, semester, section, profile_photo, status) VALUES (?, ?, ?, ?, 'student', ?, ?, ?, ?, ?, 'active')");
            if ($st) {
                $st->bind_param('ssssissss', $idNo, $fullName, $email, $hash, $deptId, $year, $sem, $sec, $photoDb);
                try {
                    if ($st->execute()) {
                        $_SESSION['flash_login_msg'] = 'Registration successful! Your Student ID is ' . $idNo . '. Please sign in.';
                        header('Location: login.php?registered=1&id=' . urlencode($idNo));
                        exit;
                    } else {
                        $err = 'Registration failed: ' . $st->error;
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = ((int)$ex->getCode() === 1062) ? 'This email address is already registered.' : $ex->getMessage();
                }
                $st->close();
            } else {
                $err = 'Database error: ' . $conn->error;
            }
        }
    }
}

$mpLogoSrc = "images/motta_logo.jpg";
if (!is_file(__DIR__ . "/" . $mpLogoSrc)) {
    foreach (["images/motta_logo.jpg", "images/logo.png", "images/logo.jpg", "images/motta_logo.png"] as $c) {
        if (is_file(__DIR__ . "/" . $c)) {
            $mpLogoSrc = $c;
            break;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register — Motta Polytechnic College</title>
  <link rel="stylesheet" href="css/style.css">
  <style>
    * { box-sizing: border-box; }
    body.mp-reg-body {
      margin: 0;
      min-height: 100vh;
      background: linear-gradient(135deg, #d1fae5 0%, #dbeafe 50%, #fef3c7 100%);
      color: #0f172a;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }
    .mp-reg-header {
      background: linear-gradient(135deg, #065f46 0%, #2563eb 100%);
      color: #ffffff;
      padding: 14px 16px;
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      gap: 6px;
      box-shadow: 0 6px 18px rgba(15, 23, 42, 0.15);
    }
    .mp-reg-logo {
      width: 54px;
      height: 54px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #fbbf24;
      background: #ffffff;
    }
    .mp-reg-wrap {
      max-width: 540px;
      margin: 22px auto 44px;
      padding: 24px 20px;
      background: #ffffff;
      border-radius: 20px;
      border: 1px solid #cbd5e1;
      border-top: 6px solid #059669;
      box-shadow: 0 14px 32px rgba(15, 23, 42, 0.12);
    }
    .mp-reg-title {
      margin: 0 0 6px;
      font-size: 22px;
      font-weight: 800;
      text-align: center;
      color: #065f46;
    }
    .mp-reg-sub {
      margin: 0 0 18px;
      font-size: 13px;
      text-align: center;
      color: #475569;
    }
    .mp-form-group {
      margin-bottom: 13px;
      display: flex;
      flex-direction: column;
      gap: 5px;
    }
    .mp-label {
      font-size: 13px;
      font-weight: 800;
      color: #1e293b;
    }
    .mp-input, .mp-select {
      width: 100%;
      padding: 10px 12px;
      border-radius: 10px;
      border: 1.5px solid #cbd5e1;
      background: #f8fafc;
      font-size: 14px;
      color: #0f172a;
      transition: border-color 0.15s ease, background 0.15s ease;
    }
    .mp-input:focus, .mp-select:focus {
      outline: none;
      border-color: #2563eb;
      background: #ffffff;
      box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15);
    }
    .mp-file-box {
      padding: 10px;
      border-radius: 10px;
      background: #eff6ff;
      border: 1.5px dashed #3b82f6;
    }
    .mp-btn-submit {
      width: 100%;
      padding: 12px 16px;
      border-radius: 12px;
      border: none;
      background: linear-gradient(135deg, #059669 0%, #2563eb 100%);
      color: #ffffff;
      font-size: 15px;
      font-weight: 800;
      cursor: pointer;
      margin-top: 6px;
      box-shadow: 0 6px 16px rgba(37, 99, 235, 0.25);
    }
    .mp-btn-submit:hover { filter: brightness(1.05); }
    .mp-reg-actions {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      justify-content: center;
      margin-top: 16px;
    }
    .mp-link-pill {
      display: inline-block;
      padding: 9px 16px;
      border-radius: 10px;
      font-size: 13px;
      font-weight: 800;
      text-decoration: none;
      color: #ffffff;
    }
    .mp-pill-green { background: linear-gradient(135deg, #059669, #047857); }
    .mp-pill-amber { background: linear-gradient(135deg, #d97706, #b45309); }
    .mp-alert-ok {
      padding: 11px 14px;
      border-radius: 10px;
      background: #dcfce7;
      border: 1px solid #86efac;
      color: #166534;
      font-weight: 700;
      font-size: 13px;
      margin-bottom: 14px;
    }
    .mp-alert-err {
      padding: 11px 14px;
      border-radius: 10px;
      background: #fee2e2;
      border: 1px solid #fca5a5;
      color: #991b1b;
      font-weight: 700;
      font-size: 13px;
      margin-bottom: 14px;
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
<body class="mp-reg-body">
  <header class="mp-reg-header">
    <img src="<?= e($mpLogoSrc) ?>" alt="Motta Logo" class="mp-reg-logo" onerror="this.style.display='none'">
    <div>
      <h1 style="margin:0;font-size:18px;font-weight:800;">Motta Polytechnic College</h1>
      <div style="font-size:12px;color:#d1fae5;">Student Account Registration</div>
    </div>
  </header>

  <main class="mp-reg-wrap">
    <h2 class="mp-reg-title">Create Student Account</h2>
    <p class="mp-reg-sub">Fill in your details below. After registering, you will be taken straight to Sign In.</p>

    <?php if ($msg !== ''): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <form method="POST" enctype="multipart/form-data" id="regForm">
      <div class="mp-form-group">
        <label class="mp-label">Full Name</label>
        <input type="text" name="full_name" class="mp-input" value="<?= e($fullName) ?>" placeholder="Enter your full name" required>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Email Address</label>
        <input type="email" name="email" class="mp-input" value="<?= e($email) ?>" placeholder="name@example.com" required>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Password (min 4 characters)</label>
        <input type="password" name="password" id="regPass" class="mp-input" minlength="4" placeholder="Enter password" required>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Confirm Password</label>
        <input type="password" name="confirm_password" id="regRepass" class="mp-input" minlength="4" placeholder="Re-enter password" required>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Department</label>
        <select name="department_id" class="mp-select" required>
          <option value="">-- Select Department --</option>
          <?php foreach ($depts as $d): ?>
            <option value="<?= (int)$d['id'] ?>" <?= ($deptId === (int)$d['id']) ? 'selected' : '' ?>><?= e($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Year Level</label>
        <select name="year_level" class="mp-select">
          <?php foreach (['1st Year', '2nd Year', '3rd Year', '4th Year'] as $yl): ?>
            <option <?= ($year === $yl) ? 'selected' : '' ?>><?= e($yl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Semester</label>
        <select name="semester" class="mp-select">
          <?php foreach (['1st Semester', '2nd Semester'] as $sm): ?>
            <option <?= ($sem === $sm) ? 'selected' : '' ?>><?= e($sm) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Section</label>
        <select name="section" class="mp-select">
          <?php foreach (['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'] as $sc): ?>
            <option <?= ($sec === $sc) ? 'selected' : '' ?>><?= e($sc) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mp-form-group">
        <label class="mp-label">Profile Photo (Optional)</label>
        <div class="mp-file-box">
          <input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp">
        </div>
      </div>

      <button type="submit" class="mp-btn-submit">Register &amp; Go to Login</button>
    </form>

    <div class="mp-reg-actions">
      <a href="login.php" class="mp-link-pill mp-pill-green">Already Registered? Sign In</a>
      <a href="index.php" class="mp-link-pill mp-pill-amber">Back to Home</a>
    </div>
  </main>

  <script>
    (function () {
      var frm = document.getElementById("regForm");
      var p1 = document.getElementById("regPass");
      var p2 = document.getElementById("regRepass");
      if (frm && p1 && p2) {
        frm.addEventListener("submit", function (e) {
          if (p1.value !== p2.value) {
            e.preventDefault();
            alert("Password and Confirm Password do not match.");
            p2.focus();
          }
        });
      }
    })();
  </script>
</body>
</html>
