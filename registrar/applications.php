<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role(['registrar'], '../login.php');

if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
    $_SESSION['user'] = $user;
}

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'set_status') {
        $regId     = (int)($_POST['reg_id'] ?? 0);
        $newStatus = strtolower(trim((string)($_POST['new_status'] ?? '')));

        if ($regId <= 0 || !in_array($newStatus, ['pending', 'approved', 'rejected'], true)) {
            $err = 'Invalid application status update.';
        } else {
            $curStatus = '';
            $stCur = $conn->prepare("SELECT LOWER(TRIM(status)) AS st FROM registrations WHERE id = ? LIMIT 1");
            if ($stCur) {
                $stCur->bind_param('i', $regId);
                $stCur->execute();
                $resCur = $stCur->get_result();
                if ($resCur && ($rowCur = $resCur->fetch_assoc())) {
                    $curStatus = (string)($rowCur['st'] ?? '');
                }
                $stCur->close();
            }

            if ($curStatus === '') {
                $err = "Application record #{$regId} was not found.";
            } elseif ($curStatus === 'approved' && $newStatus === 'rejected') {
                $err = "Validation error: Application #{$regId} is already APPROVED and cannot be rejected.";
            } else {
                $stUp = $conn->prepare("UPDATE registrations SET status = ? WHERE id = ?");
                if ($stUp) {
                    $stUp->bind_param('si', $newStatus, $regId);
                    if ($stUp->execute()) {
                        $msg = "Application #{$regId} updated to " . strtoupper($newStatus) . ".";
                    } else {
                        $err = 'Failed to update application: ' . $stUp->error;
                    }
                    $stUp->close();
                }
            }
        }
    } elseif ($action === 'approve_all_pending') {
        $appVal = 'approved';
        $penVal = 'pending';
        $stAll = $conn->prepare("UPDATE registrations SET status = ? WHERE LOWER(TRIM(status)) = ?");
        if ($stAll) {
            $stAll->bind_param('ss', $appVal, $penVal);
            if ($stAll->execute()) {
                $msg = "Approved " . (int)$stAll->affected_rows . " pending application(s).";
            } else {
                $err = 'Batch approval failed: ' . $stAll->error;
            }
            $stAll->close();
        }
    }
}

$statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
if (!in_array($statusFilter, ['all', 'pending', 'approved', 'rejected'], true)) {
    $statusFilter = 'all';
}

$apps = [];
if ($statusFilter === 'all') {
    $sql = "
        SELECT r.id, r.academic_year, r.semester, r.status,
               u.student_id_no, u.full_name AS student_name, u.email, u.year_level, u.section,
               c.code AS course_code, c.title AS course_title, c.credit_hours,
               d.name AS dept_name
        FROM registrations r
        JOIN users u ON u.id = r.student_id
        JOIN courses c ON c.id = r.course_id
        LEFT JOIN departments d ON d.id = c.department_id
        ORDER BY FIELD(LOWER(TRIM(r.status)), 'pending', 'approved', 'rejected'), r.id DESC
    ";
    if ($res = $conn->query($sql)) {
        while ($row = $res->fetch_assoc()) $apps[] = $row;
        $res->free();
    } else {
        $err = 'Failed to load applications: ' . $conn->error;
    }
} else {
    $sql = "
        SELECT r.id, r.academic_year, r.semester, r.status,
               u.student_id_no, u.full_name AS student_name, u.email, u.year_level, u.section,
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
        $stF->bind_param('s', $statusFilter);
        $stF->execute();
        $resF = $stF->get_result();
        if ($resF) {
            while ($row = $resF->fetch_assoc()) $apps[] = $row;
        }
        $stF->close();
    }
}

$pendingCnt = 0;
if ($resP = $conn->query("SELECT COUNT(*) AS cnt FROM registrations WHERE LOWER(TRIM(status)) = 'pending'")) {
    if ($rP = $resP->fetch_assoc()) $pendingCnt = (int)($rP['cnt'] ?? 0);
    $resP->free();
}

$regName   = (string)($user['full_name'] ?? 'Registrar');
$avatarUrl = user_avatar_url($user['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr($regName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Registration Applications — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-deep: #064e3b;
      --mp-emerald-soft: #ecfdf5;
      --mp-slate-900: #0f172a;
      --mp-border: #cbd5e1;
      --mp-bg: #f1f5f9;
    }
    html, body { max-width: 100%; overflow-x: hidden; background: var(--mp-bg); color: var(--mp-slate-900); margin: 0; }
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #047857 100%);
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
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-app-head {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      margin-bottom: 12px;
    }
    .mp-badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; text-transform: uppercase; }
    .mp-badge-approved { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-rejected { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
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
  main.mp-container {
    background: transparent !important;
    box-sizing: border-box;
    width: 100%;
    max-width: 100%;
    overflow-x: hidden;
    padding: 10px 8px !important;
  }
  select.mp-select {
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
      <?php if ($avatarUrl !== ''): ?>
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
      <a href="approvals.php" class="mp-drawer-link"><span>Approvals</span><span>&rsaquo;</span></a>
      <a href="studentresul.php" class="mp-drawer-link"><span>Student Results</span><span>&rsaquo;</span></a>
      <a href="academic_records.php" class="mp-drawer-link"><span>Academic Records</span><span>&rsaquo;</span></a>
      <a href="applications.php" class="mp-drawer-link active"><span>Applications (<?= (int)$pendingCnt ?>)</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="regMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Polytechnic College Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Registrar Course &amp; Enrollment Applications</div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <section class="mp-app-card">
      <div class="mp-app-head">
        <div>
          <h2 style="margin:0;">Registration Applications (<?= count($apps) ?>)</h2>
          <div style="font-size:12px;color:#475569;margin-top:2px;">Pending applications: <strong><?= (int)$pendingCnt ?></strong></div>
        </div>

        <form method="GET">
          <select name="status" class="mp-select" onchange="this.form.submit();">
            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All</option>
            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
            <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
          </select>
        </form>

        <?php if ($pendingCnt > 0): ?>
          <form method="POST">
            <input type="hidden" name="action" value="approve_all_pending">
            <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Approve All Pending (<?= (int)$pendingCnt ?>)</button>
          </form>
        <?php endif; ?>
      </div>

      <div class="mp-app-list">
        <?php if (empty($apps)): ?>
          <div class="mp-app-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No applications found.
          </div>
        <?php else: ?>
          <?php foreach ($apps as $a): ?>
            <?php
              $st = strtolower(trim((string)($a['status'] ?? 'pending')));
              $cls = $st === 'approved' ? 'mp-badge-approved' : ($st === 'rejected' ? 'mp-badge-rejected' : 'mp-badge-pending');
            ?>
            <div class="mp-app-item">
              <div class="mp-app-top">
                <div>
                  <strong style="font-size:14px;color:#0f172a;"><?= e($a['student_name']) ?></strong>
                  <div style="font-size:12px;color:#475569;">ID: <?= e($a['student_id_no'] ?: 'N/A') ?></div>
                </div>
                <span class="mp-badge <?= e($cls) ?>"><?= e(ucfirst($st)) ?></span>
              </div>

              <div class="mp-app-meta">
                <div><strong>Email:</strong> <?= e($a['email']) ?></div>
                <div><strong>Course:</strong> <?= e($a['course_code']) ?> — <?= e($a['course_title']) ?> (<?= (int)$a['credit_hours'] ?> Cr)</div>
                <div><strong>Term:</strong> <?= e($a['academic_year']) ?> &bull; <?= e($a['semester']) ?></div>
              </div>

              <?php if ($st !== 'approved' || ($st !== 'rejected' && $st !== 'approved')): ?>
                <div class="mp-action-stack">
                  <?php if ($st !== 'approved'): ?>
                    <form method="POST">
                      <input type="hidden" name="action" value="set_status">
                      <input type="hidden" name="reg_id" value="<?= (int)$a['id'] ?>">
                      <input type="hidden" name="new_status" value="approved">
                      <button type="submit" class="mp-btn-approve">Approve</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($st !== 'rejected' && $st !== 'approved'): ?>
                    <form method="POST">
                      <input type="hidden" name="action" value="set_status">
                      <input type="hidden" name="reg_id" value="<?= (int)$a['id'] ?>">
                      <input type="hidden" name="new_status" value="rejected">
                      <button type="submit" class="mp-btn-reject">Reject</button>
                    </form>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById('regMenuBtn');
      const closeBtn = document.getElementById('regDrawerClose');
      const drawer = document.getElementById('regDrawer');
      const backdrop = document.getElementById('regDrawerBackdrop');

      function openMenu() {
        if (drawer) drawer.classList.add('open');
        if (backdrop) backdrop.classList.add('open');
      }
      function closeMenu() {
        if (drawer) drawer.classList.remove('open');
        if (backdrop) backdrop.classList.remove('open');
      }

      if (openBtn) openBtn.addEventListener('click', openMenu);
      if (closeBtn) closeBtn.addEventListener('click', closeMenu);
      if (backdrop) backdrop.addEventListener('click', closeMenu);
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
