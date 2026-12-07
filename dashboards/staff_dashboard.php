<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$dbCandidates = [
    __DIR__ . '/../config/db.php',
    __DIR__ . '/../../config/db.php',
    getenv('HOME') . '/www/motta_poly/config/db.php',
];
foreach ($dbCandidates as $dbFile) {
    if ($dbFile && file_exists($dbFile)) {
        require_once $dbFile;
        break;
    }
}

if (isset($conn) && $conn instanceof mysqli) {
    @$conn->set_charset('utf8mb4');
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    @session_destroy();
    header('Location: ../login.php');
    exit;
}

$msg = '';
$err = '';

$staffId = (int)($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
$staffName = (string)($_SESSION['full_name'] ?? 'Staff Member');
$staffEmail = (string)($_SESSION['email'] ?? '');
$staffRole = strtolower(trim((string)($_SESSION['role'] ?? 'staff')));
$staffDept = 'Administration';
$staffStatus = 'active';
$collegeLogo = '../assets/motta_logo.jpg';
$staffPhoto = $collegeLogo;

if (isset($conn) && $conn instanceof mysqli) {
    if ($staffId > 0) {
        $st = $conn->prepare("SELECT u.id, u.full_name, u.email, u.role, u.status, u.profile_photo, COALESCE(d.name, 'Administration') AS dept_name
                              FROM users u
                              LEFT JOIN departments d ON d.id = u.department_id
                              WHERE u.id = ? LIMIT 1");
        if ($st) {
            $st->bind_param("i", $staffId);
            $st->execute();
            $res = $st->get_result();
            if ($res && $row = $res->fetch_assoc()) {
                $staffName = (string)($row['full_name'] ?: $staffName);
                $staffEmail = (string)($row['email'] ?: $staffEmail);
                $staffRole = strtolower(trim((string)($row['role'] ?: 'staff')));
                $staffStatus = (string)($row['status'] ?: 'active');
                $staffDept = (string)($row['dept_name'] ?: 'Administration');
                if (!empty($row['profile_photo'])) {
                    $staffPhoto = (string)$row['profile_photo'];
                }
            }
            $st->close();
        }
    } else {
        $q = $conn->query("SELECT u.id, u.full_name, u.email, u.role, u.status, u.profile_photo, COALESCE(d.name, 'Administration') AS dept_name
                           FROM users u
                           LEFT JOIN departments d ON d.id = u.department_id
                           WHERE u.role = 'staff' ORDER BY u.id DESC LIMIT 1");
        if ($q && $row = $q->fetch_assoc()) {
            $staffId = (int)$row['id'];
            $staffName = (string)($row['full_name'] ?: $staffName);
            $staffEmail = (string)($row['email'] ?: $staffEmail);
            $staffRole = 'staff';
            $staffStatus = (string)($row['status'] ?: 'active');
            $staffDept = (string)($row['dept_name'] ?: 'Administration');
            if (!empty($row['profile_photo'])) {
                $staffPhoto = (string)$row['profile_photo'];
            }
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_update_staff_profile']) && $staffId > 0) {
        $didUpdate = false;
        if (!empty($_FILES['staff_photo']['name']) && (int)($_FILES['staff_photo']['error'] ?? 4) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo((string)$_FILES['staff_photo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                $upDir = __DIR__ . '/../uploads/profiles';
                if (!is_dir($upDir)) @mkdir($upDir, 0777, true);
                $fname = 'staff_' . $staffId . '_' . time() . '.' . $ext;
                $target = $upDir . '/' . $fname;
                if (@move_uploaded_file($_FILES['staff_photo']['tmp_name'], $target) || @copy($_FILES['staff_photo']['tmp_name'], $target)) {
                    @chmod($target, 0644);
                    $dbPath = '../uploads/profiles/' . $fname;
                    $stP = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                    if ($stP) {
                        $stP->bind_param("si", $dbPath, $staffId);
                        $stP->execute();
                        $stP->close();
                    }
                    $staffPhoto = $dbPath;
                    $didUpdate = true;
                    $msg = 'Profile photo updated.';
                }
            }
        }

        $p1 = (string)($_POST['new_password'] ?? '');
        $p2 = (string)($_POST['confirm_password'] ?? '');
        if ($p1 !== '' || $p2 !== '') {
            if (strlen($p1) < 4) {
                $err = 'Password must be at least 4 characters.';
            } elseif ($p1 !== $p2) {
                $err = 'Passwords do not match.';
            } else {
                $hash = password_hash($p1, PASSWORD_DEFAULT);
                $stPw = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                if ($stPw) {
                    $stPw->bind_param("si", $hash, $staffId);
                    if ($stPw->execute()) {
                        $didUpdate = true;
                        $msg = ($msg !== '' ? $msg . ' ' : '') . 'Password updated.';
                    }
                    $stPw->close();
                }
            }
        }

        if (!$didUpdate && $err === '') {
            $err = 'Select a photo or enter a new password.';
        }
    }
}

$paymentsFile = __DIR__ . '/../config/monthly_payments.json';
$noticesFile  = __DIR__ . '/../config/student_notices.json';
$allPayments  = file_exists($paymentsFile) ? (json_decode((string)file_get_contents($paymentsFile), true) ?: []) : [];
$allNotices   = file_exists($noticesFile) ? (json_decode((string)file_get_contents($noticesFile), true) ?: []) : [];

$myPayments = array_values(array_filter($allPayments, static function($p) use ($staffName) {
    $u = trim((string)($p['user'] ?? ''));
    return $u === '' || stripos($u, $staffName) !== false;
}));
if (empty($myPayments) && !empty($allPayments)) {
    $myPayments = $allPayments;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Staff Portal — Motta Polytechnic College</title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; background: #f1f5f9; color: #0f172a; }
    .mp-hdr {
      background: linear-gradient(90deg, #065f46, #047857);
      color: #ffffff;
      padding: 16px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
    }
    .mp-hdr-center { flex: 1; text-align: center; }
    .mp-college-logo {
      width: 56px; height: 56px; border-radius: 50%; object-fit: cover;
      background: #ffffff; border: 2px solid rgba(255,255,255,0.9);
      display: block; margin: 0 auto 6px auto;
    }
    .mp-title { margin: 0; font-size: 20px; font-weight: 800; }
    .mp-sub { font-size: 13px; opacity: 0.92; margin-top: 3px; }
    .mp-logout {
      background: #dc2626; color: #ffffff; text-decoration: none;
      padding: 9px 15px; border-radius: 8px; font-size: 13px; font-weight: 700;
      white-space: nowrap;
    }

    .mp-nav-bar { padding: 14px 24px 0 24px; }
    .mp-ham-btn {
      width: 42px; height: 42px; border-radius: 8px;
      border: 1px solid #cbd5e1; background: #0f172a; color: #ffffff;
      font-size: 20px; font-weight: 800; cursor: pointer;
      display: inline-flex; align-items: center; justify-content: center;
    }

    /* Sidebar card matching the reference image */
    .mp-side-drawer {
      display: none;
      margin-top: 10px;
      width: 280px;
      background: #1b184a;
      color: #ffffff;
      border-radius: 16px;
      padding: 18px 14px;
      box-shadow: 0 14px 30px rgba(15, 23, 42, 0.28);
    }
    .mp-side-drawer.open { display: block; }

    .mp-profile-box {
      text-align: center;
      padding-bottom: 14px;
      border-bottom: 1px solid rgba(255,255,255,0.14);
      margin-bottom: 12px;
    }
    .mp-avatar-ring {
      width: 78px; height: 78px; border-radius: 50%;
      padding: 3px; background: #f59e0b;
      margin: 0 auto 10px auto;
    }
    .mp-avatar-img {
      width: 100%; height: 100%; border-radius: 50%;
      object-fit: cover; background: #ffffff; display: block;
    }
    .mp-edit-pill {
      display: inline-block;
      background: rgba(255,255,255,0.14);
      color: #ffffff;
      border: 1px solid rgba(255,255,255,0.22);
      border-radius: 999px;
      padding: 6px 14px;
      font-size: 12px;
      font-weight: 700;
      cursor: pointer;
      margin-bottom: 10px;
    }
    .mp-edit-pill:hover { background: rgba(255,255,255,0.24); }
    .mp-side-name { font-size: 16px; font-weight: 800; margin: 0; }
    .mp-side-email { font-size: 12px; opacity: 0.85; margin-top: 3px; word-break: break-all; }
    .mp-dept-badge {
      display: inline-block;
      margin-top: 8px;
      background: rgba(255,255,255,0.14);
      color: #f8fafc;
      padding: 5px 12px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 600;
    }

    .mp-menu-list { display: flex; flex-direction: column; gap: 6px; }
    .mp-menu-btn {
      width: 100%;
      text-align: left;
      padding: 11px 14px;
      border-radius: 10px;
      border: none;
      background: rgba(255,255,255,0.06);
      color: #f8fafc;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
    }
    .mp-menu-btn:hover { background: rgba(255,255,255,0.14); }
    .mp-menu-btn.active {
      background: #ffffff;
      color: #1b184a;
    }

    .mp-panel {
      display: none;
      background: #ffffff;
      border-radius: 12px;
      padding: 18px;
      margin: 14px 24px 28px 24px;
      box-shadow: 0 6px 18px rgba(15, 23, 42, 0.06);
    }
    .mp-panel.visible { display: block; }

    .mp-cards {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-top: 12px;
    }
    .mp-stat {
      background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px;
    }
    .mp-lbl { font-size: 11px; font-weight: 700; color: #475569; text-transform: uppercase; }
    .mp-val { font-size: 20px; font-weight: 800; color: #0f172a; margin-top: 5px; }

    table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
    th, td { padding: 9px 8px; border-bottom: 1px solid #e2e8f0; text-align: left; }
    .mp-input { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; }
    .mp-btn {
      padding: 8px 14px; border: none; border-radius: 8px;
      background: #4f46e5; color: #ffffff; font-weight: 700; cursor: pointer;
    }
    .mp-ok { background: #dcfce7; color: #166534; padding: 10px 14px; border-radius: 8px; margin: 12px 24px 0 24px; font-weight: 700; }
    .mp-err { background: #fee2e2; color: #991b1b; padding: 10px 14px; border-radius: 8px; margin: 12px 24px 0 24px; font-weight: 700; }
  </style>
</head>
<body>

<header class="mp-hdr">
  <div style="width:80px;"></div>
  <div class="mp-hdr-center">
    <img src="<?php echo htmlspecialchars($collegeLogo, ENT_QUOTES, 'UTF-8'); ?>" alt="Motta Polytechnic College Logo" class="mp-college-logo" onerror="this.style.display='none';">
    <h1 class="mp-title">Motta Polytechnic College &mdash; Staff Portal</h1>
    <div class="mp-sub"><?php echo htmlspecialchars($staffName, ENT_QUOTES, 'UTF-8'); ?> &bull; Staff Member</div>
  </div>
  <div>
    <a href="?logout=1" class="mp-logout">Logout</a>
  </div>
</header>

<div class="mp-nav-bar">
  <button type="button" id="mpHamBtn" class="mp-ham-btn" aria-label="Toggle Menu">&#9776;</button>

  <aside id="mpSideDrawer" class="mp-side-drawer">
    <div class="mp-profile-box">
      <div class="mp-avatar-ring">
        <img src="<?php echo htmlspecialchars($staffPhoto, ENT_QUOTES, 'UTF-8'); ?>" alt="Staff Photo" class="mp-avatar-img" onerror="this.style.display='none';">
      </div>
      <button type="button" class="mp-edit-pill" data-target="view-photo-pass">Edit Photo &amp; Password</button>
      <div class="mp-side-name"><?php echo htmlspecialchars($staffName, ENT_QUOTES, 'UTF-8'); ?></div>
      <?php if ($staffEmail !== ''): ?>
        <div class="mp-side-email"><?php echo htmlspecialchars($staffEmail, ENT_QUOTES, 'UTF-8'); ?></div>
      <?php endif; ?>
      <div class="mp-dept-badge"><?php echo htmlspecialchars($staffDept, ENT_QUOTES, 'UTF-8'); ?></div>
    </div>

    <div class="mp-menu-list">
      <button type="button" class="mp-menu-btn active" data-target="view-home">Homepage</button>
      <button type="button" class="mp-menu-btn" data-target="view-payments">Salary &amp; Work Payment Records</button>
      <button type="button" class="mp-menu-btn" data-target="view-notices">College Notices &amp; Updates</button>
      <button type="button" class="mp-menu-btn" data-target="view-photo-pass">Update Photo &amp; Password</button>
    </div>
  </aside>
</div>

<?php if ($msg !== ''): ?><div class="mp-ok"><?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="mp-err"><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<!-- Default Homepage View -->
<section id="view-home" class="mp-panel visible">
  <h2 style="margin:0 0 4px 0;font-size:18px;">Staff Homepage</h2>
  <p style="margin:0;color:#475569;font-size:13px;">Motta Polytechnic College staff overview.</p>
  <div class="mp-cards">
    <div class="mp-stat"><div class="mp-lbl">Staff Name</div><div class="mp-val"><?php echo htmlspecialchars($staffName, ENT_QUOTES, 'UTF-8'); ?></div></div>
    <div class="mp-stat"><div class="mp-lbl">Department</div><div class="mp-val"><?php echo htmlspecialchars($staffDept, ENT_QUOTES, 'UTF-8'); ?></div></div>
    <div class="mp-stat"><div class="mp-lbl">Status</div><div class="mp-val"><?php echo htmlspecialchars(strtoupper($staffStatus), ENT_QUOTES, 'UTF-8'); ?></div></div>
    <div class="mp-stat"><div class="mp-lbl">Payment Records</div><div class="mp-val"><?php echo count($myPayments); ?></div></div>
  </div>
</section>

<!-- Salary & Work Payment Records -->
<section id="view-payments" class="mp-panel">
  <h3 style="margin:0 0 8px 0;">Salary &amp; Work Payment Records</h3>
  <table>
    <thead><tr><th>User</th><th>Month</th><th>Type</th><th>Amount</th><th>Status</th></tr></thead>
    <tbody>
      <?php if (empty($myPayments)): ?>
        <tr><td colspan="5">No salary/payment records found yet.</td></tr>
      <?php else: ?>
        <?php foreach ($myPayments as $p): ?>
          <tr>
            <td><?php echo htmlspecialchars((string)($p['user'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars((string)($p['month'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars((string)($p['type'] ?? 'Salary'), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><strong><?php echo htmlspecialchars((string)($p['amount'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
            <td><?php echo htmlspecialchars((string)($p['status'] ?? 'Paid'), ENT_QUOTES, 'UTF-8'); ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</section>

<!-- College Notices & Updates -->
<section id="view-notices" class="mp-panel">
  <h3 style="margin:0 0 8px 0;">College Notices &amp; Updates</h3>
  <?php if (empty($allNotices)): ?>
    <p style="margin:0;color:#475569;font-size:13px;">No notices posted yet.</p>
  <?php else: ?>
    <?php foreach ($allNotices as $n): ?>
      <div style="padding:10px;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:8px;">
        <strong><?php echo htmlspecialchars((string)($n['title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong>
        <small style="color:#64748b;margin-left:8px;"><?php echo htmlspecialchars((string)($n['date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></small>
        <p style="margin:4px 0 0 0;font-size:13px;"><?php echo htmlspecialchars((string)($n['body'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</section>

<!-- Update Photo & Password -->
<section id="view-photo-pass" class="mp-panel">
  <h3 style="margin:0 0 10px 0;">Update Photo &amp; Password</h3>
  <form method="POST" enctype="multipart/form-data" style="max-width:440px;display:flex;flex-direction:column;gap:10px;">
    <input type="hidden" name="action_update_staff_profile" value="1">
    <label style="font-size:13px;font-weight:700;">Staff Photo</label>
    <input type="file" name="staff_photo" accept="image/*">
    <label style="font-size:13px;font-weight:700;">New Password</label>
    <input type="password" name="new_password" class="mp-input" placeholder="Enter new password">
    <label style="font-size:13px;font-weight:700;">Confirm Password</label>
    <input type="password" name="confirm_password" class="mp-input" placeholder="Confirm new password">
    <button type="submit" class="mp-btn">Save Changes</button>
  </form>
</section>

<script>
(function() {
  var hamBtn = document.getElementById("mpHamBtn");
  var drawer = document.getElementById("mpSideDrawer");

  function openView(targetId) {
    if (!targetId) return;
    document.querySelectorAll(".mp-panel").forEach(function(p) {
      p.classList.toggle("visible", p.id === targetId);
    });
    document.querySelectorAll(".mp-menu-btn").forEach(function(b) {
      b.classList.toggle("active", b.getAttribute("data-target") === targetId);
    });
    if (drawer) drawer.classList.remove("open");
  }

  if (hamBtn && drawer) {
    hamBtn.addEventListener("click", function(e) {
      e.preventDefault();
      e.stopPropagation();
      drawer.classList.toggle("open");
    });
  }

  document.addEventListener("click", function(e) {
    var btn = e.target && e.target.closest ? e.target.closest("[data-target]") : null;
    if (!btn) return;
    openView(btn.getAttribute("data-target"));
  });
})();
</script>

</body>
</html>
