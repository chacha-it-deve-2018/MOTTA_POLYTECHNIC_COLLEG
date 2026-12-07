<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$errors = [];
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["payment_id"], $_POST["decision"])) {
    $paymentId = (int)$_POST["payment_id"];
    $decision  = (string)$_POST["decision"];

    if ($paymentId <= 0) {
        $errors[] = "Invalid payment record selected.";
    } elseif (!in_array($decision, ["Approved", "Rejected", "Pending"], true)) {
        $errors[] = "Invalid decision value.";
    } else {
        $stChk = $conn->prepare("SELECT status FROM payments WHERE id = ? LIMIT 1");
        $curPayStatus = "";
        if ($stChk) {
            $stChk->bind_param("i", $paymentId);
            $stChk->execute();
            $resChk = $stChk->get_result();
            $rChk = $resChk ? $resChk->fetch_assoc() : null;
            if ($rChk) {
                $curPayStatus = strtolower(trim((string)($rChk["status"] ?? "")));
            }
            $stChk->close();
        }

        if (in_array($curPayStatus, ["approved", "rejected"], true)) {
            $errors[] = "This payment is already " . $curPayStatus . " and cannot be changed.";
        } else {
            $stmt = $conn->prepare("UPDATE payments SET status = ?, reviewed_at = NOW() WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("si", $decision, $paymentId);
                if ($stmt->execute()) {
                    $success = "Payment #{$paymentId} marked as {$decision}.";
                } else {
                    $errors[] = "Failed to update payment status: " . $stmt->error;
                }
                $stmt->close();
            }
        }
    }
}

$rows = [];
$sql = "
    SELECT p.id, p.receipt_no, p.payment_type, p.payment_method, p.reference_no,
           p.receipt_photo, p.amount, p.payment_month, p.status, p.paid_at, p.reviewed_at,
           u.full_name AS student_name, u.student_id_no
    FROM payments p
    JOIN users u ON u.id = p.student_id
    ORDER BY FIELD(p.status, 'Pending', 'Approved', 'Paid', 'Rejected'), p.id DESC
";
$res = $conn->query($sql);
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "A"), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Verify Payments — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-emerald: #047857;
      --mp-emerald-dark: #065f46;
      --mp-emerald-soft: #ecfdf5;
      --mp-slate-900: #0f172a;
      --mp-slate-700: #334155;
      --mp-slate-500: #64748b;
      --mp-border: #cbd5e1;
      --mp-surface: #ffffff;
      --mp-bg: #f1f5f9;
    }
    body { background: var(--mp-bg); color: var(--mp-slate-900); }
    .mp-pay-card {
      background: var(--mp-surface);
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 14px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-pay-header-bar {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 8px;
      margin-bottom: 12px;
      padding-bottom: 10px;
      border-bottom: 1px solid #e2e8f0;
    }
    .mp-pay-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-pay-item {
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
    .mp-pay-item:nth-child(3n+2) { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-pay-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-pay-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-pay-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-badge {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.4px;
    }
    .mp-badge-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-warn { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-bad { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-amt-pill {
      display: inline-block;
      padding: 5px 10px;
      border-radius: 8px;
      background: #ffffff;
      color: var(--mp-emerald-dark);
      border: 1px solid #86efac;
      font-weight: 800;
      font-size: 13px;
    }
    .mp-rcp-box {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 6px;
      padding-top: 4px;
    }
    .mp-rcp-img {
      width: 100%;
      max-width: 180px;
      height: 110px;
      object-fit: cover;
      border-radius: 10px;
      border: 2px solid #cbd5e1;
    }
    .mp-photo-link {
      display: inline-block;
      font-size: 12px;
      font-weight: 700;
      color: #0369a1;
      text-decoration: none;
    }
    .mp-photo-link:hover { text-decoration: underline; }
    .mp-action-btns {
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
    .mp-locked-tag {
      display: inline-block;
      font-size: 12px;
      font-weight: 700;
      color: var(--mp-slate-700);
      background: #ffffff;
      border: 1px solid #cbd5e1;
      padding: 6px 10px;
      border-radius: 8px;
    }
  </style>
<style id="mp-admin-drawer-css">
  :root {
    --mp-admin-bg: #f5f3ef;
    --mp-emerald: #047857;
    --mp-emerald-dark: #065f46;
    --mp-emerald-deep: #064e3b;
    --mp-slate-900: #0f172a;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    background: var(--mp-admin-bg) !important;
    color: var(--mp-slate-900);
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
  header.mp-header {
    display: grid !important;
    grid-template-columns: auto 1fr auto !important;
    align-items: center !important;
    gap: 10px !important;
    padding: 12px 14px !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 90 !important;
  }
  header.mp-header .mp-header-brand {
    flex-direction: column !important;
    justify-content: center !important;
    text-align: center !important;
    gap: 3px !important;
  }
  header.mp-header .mp-logo {
    width: 44px !important;
    height: 44px !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    border: 2px solid #ffffff !important;
  }
  header.mp-header .mp-header-right {
    justify-content: flex-end !important;
  }
  header.mp-header .mp-user-chip {
    display: none !important;
  }
  nav.mp-nav {
    display: none !important;
  }
  .mp-adm-toggle {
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
  .mp-adm-toggle:hover { background: rgba(255, 255, 255, 0.24); }
  .mp-adm-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 120;
  }
  .mp-adm-backdrop.open { display: block; }
  .mp-adm-drawer {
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
  .mp-adm-drawer.open { left: 0; }
  .mp-adm-top { display: flex; justify-content: flex-end; }
  .mp-adm-close {
    background: rgba(255, 255, 255, 0.15);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.3);
    border-radius: 8px;
    padding: 4px 10px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
  }
  .mp-adm-profile {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.18);
  }
  .mp-adm-avatar {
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
  .mp-adm-nav { display: flex; flex-direction: column; gap: 8px; }
  .mp-adm-link {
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
  .mp-adm-link.active,
  .mp-adm-link:hover {
    background: #ffffff;
    color: #065f46;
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
  <div class="mp-adm-backdrop" id="mpAdmBackdrop"></div>
  <aside class="mp-adm-drawer" id="mpAdmDrawer" aria-label="Administrator Navigation Menu">
    <div class="mp-adm-top">
      <button type="button" class="mp-adm-close" id="mpAdmClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-adm-profile">
      <?php $__admAv = function_exists('user_avatar_url') ? user_avatar_url($user['profile_photo'] ?? '', '../') : ''; ?>
      <?php $__admNm = (string)($user['full_name'] ?? 'Admin'); ?>
      <?php $__admIn = strtoupper(substr($__admNm, 0, 1)); ?>
      <?php if ($__admAv !== ''): ?>
        <img src="<?= e($__admAv) ?>" alt="Profile" class="mp-adm-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-adm-avatar"><?= e($__admIn) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($__admNm) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Administrator</div>
    </div>
    <nav class="mp-adm-nav">
      <a href="dashboard.php" class="mp-adm-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="students.php" class="mp-adm-link"><span>Students</span><span>&rsaquo;</span></a>
      <a href="lecturers.php" class="mp-adm-link"><span>Lecturers</span><span>&rsaquo;</span></a>
      <a href="departments.php" class="mp-adm-link"><span>Departments</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-adm-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link active"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Administrator Payment &amp; Receipt Verification</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($user["full_name"] ?? "Admin") ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="payments.php" class="active">Payments</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($success !== ""): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <section class="mp-pay-card">
      <div class="mp-pay-header-bar">
        <h2 style="margin:0;">Student Payment Submissions &amp; Receipt Photos</h2>
        <span class="mp-badge mp-badge-ok">Total: <?= count($rows) ?></span>
      </div>

      <div class="mp-pay-list">
        <?php if (empty($rows)): ?>
          <div class="mp-pay-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No payments submitted yet.
          </div>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <?php
              $st = strtolower((string)($r["status"] ?? "pending"));
              $cls = in_array($st, ["approved", "paid"], true) ? "mp-badge-ok" : ($st === "rejected" ? "mp-badge-bad" : "mp-badge-warn");
              $imgUrl = !empty($r["receipt_photo"]) ? ("../" . ltrim((string)$r["receipt_photo"], "/")) : "";
              $isFinal = in_array($st, ["approved", "rejected"], true);
            ?>
            <div class="mp-pay-item">
              <div class="mp-pay-top">
                <div>
                  <strong style="font-size:14px;color:#0f172a;"><?= e($r["student_name"]) ?></strong>
                  <div style="font-size:12px;color:#475569;"><?= e($r["student_id_no"] ?: "N/A") ?></div>
                </div>
                <span class="mp-badge <?= e($cls) ?>"><?= e(strtoupper($st)) ?></span>
              </div>

              <div class="mp-pay-top">
                <span class="mp-amt-pill"><?= number_format((float)$r["amount"], 2) ?> ETB</span>
                <strong style="font-size:13px;color:#0f172a;"><?= e($r["receipt_no"]) ?></strong>
              </div>

              <div class="mp-pay-meta">
                <div><strong>Type:</strong> <?= e($r["payment_type"]) ?> (<?= e($r["payment_month"]) ?>)</div>
                <div><strong>Ref:</strong> <?= e($r["reference_no"] ?: "—") ?> &bull; <?= e($r["payment_method"] ?: "Bank") ?></div>
              </div>

              <?php if ($imgUrl !== ""): ?>
                <div class="mp-rcp-box">
                  <a href="<?= e($imgUrl) ?>" target="_blank" title="Open full receipt image" style="width:100%;">
                    <img src="<?= e($imgUrl) ?>" alt="Receipt Photo" class="mp-rcp-img" onerror="this.style.display='none'">
                  </a>
                  <a href="<?= e($imgUrl) ?>" target="_blank" class="mp-photo-link">Open Photo &rsaquo;</a>
                </div>
              <?php else: ?>
                <div style="color:#64748b;font-size:12px;">No photo</div>
              <?php endif; ?>

              <?php if ($isFinal): ?>
                <div><span class="mp-locked-tag">Reviewed (<?= e(ucfirst($st)) ?>)</span></div>
              <?php else: ?>
                <form method="POST" action="payments.php" class="mp-action-btns">
                  <input type="hidden" name="payment_id" value="<?= (int)$r["id"] ?>">
                  <button type="submit" name="decision" value="Approved" class="mp-btn-approve">Approve</button>
                  <button type="submit" name="decision" value="Rejected" class="mp-btn-reject">Reject</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

<script id="mp-admin-drawer-js">
(function () {
  var hdr = document.querySelector("header.mp-header");
  if (hdr && !document.getElementById("mpAdmOpenBtn")) {
    var btn = document.createElement("button");
    btn.type = "button";
    btn.id = "mpAdmOpenBtn";
    btn.className = "mp-adm-toggle";
    btn.setAttribute("aria-label", "Open Menu");
    btn.innerHTML = "&#9776;";
    hdr.insertBefore(btn, hdr.firstChild);
  }
  var openBtn = document.getElementById("mpAdmOpenBtn");
  var closeBtn = document.getElementById("mpAdmClose");
  var drawer = document.getElementById("mpAdmDrawer");
  var backdrop = document.getElementById("mpAdmBackdrop");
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
</body>
</html>
