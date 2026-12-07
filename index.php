<?php
session_start();
if (!empty($_SESSION["user_id"]) && !empty($_SESSION["role"])) {
    $r = $_SESSION["role"];
    if ($r === "admin") { header("Location: admin/dashboard.php"); exit; }
    if ($r === "registrar") { header("Location: registrar/dashboard.php"); exit; }
    if ($r === "head") { header("Location: head/dashboard.php"); exit; }
    if ($r === "lecturer") { header("Location: lecturer/dashboard.php"); exit; }
    if ($r === "student") { header("Location: student/dashboard.php"); exit; }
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

$collegePhone = "0919961315";
$collegeEmail = "chalachewbelay43@gmail.com";
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Motta Polytechnic College — Academic &amp; Student Management Portal</title>
  <link rel="stylesheet" href="css/style.css">
  <style>
    * { box-sizing: border-box; }
    body.mp-landing-body {
      margin: 0;
      min-height: 100vh;
      background: linear-gradient(135deg, #ecfdf5 0%, #eff6ff 50%, #fef3c7 100%);
      color: #0f172a;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }
    .mp-index-brand {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      gap: 6px;
    }
    .mp-index-header-logo {
      width: 56px;
      height: 56px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #ffffff;
      background: #ffffff;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
    }
    .mp-hero-shell {
      max-width: 980px;
      margin: 24px auto 48px;
      padding: 0 14px;
      display: flex;
      flex-direction: column;
      gap: 18px;
    }
    .mp-card-box {
      background: #ffffff;
      border-radius: 18px;
      padding: 22px 18px;
      border: 1px solid #cbd5e1;
      box-shadow: 0 10px 26px rgba(15, 23, 42, 0.08);
    }
    .mp-index-card-logo {
      width: 96px;
      height: 96px;
      border-radius: 50%;
      object-fit: cover;
      border: 3px solid #059669;
      background: #ffffff;
      padding: 2px;
      margin: 10px auto 12px;
      display: block;
      box-shadow: 0 6px 18px rgba(5, 150, 105, 0.2);
    }
    .mp-btn-rainbow-row {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      justify-content: center;
      margin-top: 14px;
    }
    .mp-cbtn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      padding: 11px 18px;
      border-radius: 12px;
      font-weight: 800;
      font-size: 14px;
      text-decoration: none;
      color: #ffffff;
      border: none;
      cursor: pointer;
      transition: transform 0.15s ease, box-shadow 0.15s ease;
      box-shadow: 0 4px 12px rgba(15, 23, 42, 0.14);
    }
    .mp-cbtn:hover { transform: translateY(-2px); }
    .mp-cbtn-emerald { background: linear-gradient(135deg, #059669, #047857); }
    .mp-cbtn-blue    { background: linear-gradient(135deg, #2563eb, #1d4ed8); }
    .mp-cbtn-purple  { background: linear-gradient(135deg, #7c3aed, #6d28d9); }
    .mp-cbtn-amber   { background: linear-gradient(135deg, #d97706, #b45309); }
    .mp-cbtn-rose    { background: linear-gradient(135deg, #e11d48, #be123c); }
    .mp-cbtn-teal    { background: linear-gradient(135deg, #0d9488, #0f766e); }

    .mp-sec-title {
      margin: 0 0 8px;
      font-size: 20px;
      font-weight: 800;
      color: #065f46;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .mp-grid-info {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
      gap: 12px;
      margin-top: 12px;
    }
    .mp-info-tile {
      padding: 14px;
      border-radius: 14px;
      border: 1px solid #e2e8f0;
      background: #f8fafc;
    }
    .mp-info-tile.t-green  { background: #f0fdf4; border-left: 5px solid #059669; }
    .mp-info-tile.t-blue   { background: #eff6ff; border-left: 5px solid #2563eb; }
    .mp-info-tile.t-purple { background: #f5f3ff; border-left: 5px solid #7c3aed; }
    .mp-info-tile.t-amber  { background: #fffbeb; border-left: 5px solid #d97706; }
    .mp-tile-label {
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.4px;
      color: #475569;
      margin-bottom: 4px;
    }
    .mp-tile-val {
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
      margin-bottom: 4px;
    }
    .mp-tile-desc {
      font-size: 13px;
      color: #334155;
      line-height: 1.45;
    }
    .mp-steps-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 10px;
    }
    .mp-step-item {
      display: flex;
      flex-direction: column;
      gap: 4px;
      padding: 12px 14px;
      border-radius: 12px;
      background: #f8fafc;
      border: 1px solid #cbd5e1;
      border-left: 5px solid #2563eb;
    }
    .mp-step-item:nth-child(2) { border-left-color: #7c3aed; background: #faf5ff; }
    .mp-step-item:nth-child(3) { border-left-color: #059669; background: #f0fdf4; }
    .mp-step-item:nth-child(4) { border-left-color: #d97706; background: #fffbeb; }
    .mp-contact-box {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      align-items: center;
      margin-top: 10px;
    }
    .mp-dir-note {
      margin-top: 10px;
      padding: 10px 14px;
      border-radius: 10px;
      background: #ecfeff;
      border: 1px solid #a5f3fc;
      color: #155e75;
      font-size: 13px;
      font-weight: 700;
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
<body class="mp-landing-body">

  <header class="mp-header">
    <div class="mp-header-brand mp-index-brand">
      <img src="<?= htmlspecialchars($mpLogoSrc, ENT_QUOTES, "UTF-8") ?>" alt="Motta Polytechnic College Logo" class="mp-logo mp-index-header-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub"><strong>Academic &amp; Student Management Portal</strong></div>
      </div>
    </div>
  </header>

  <main class="mp-hero-shell">
    <section class="mp-card-box" style="text-align:center;">
      <div class="mp-landing-badge">Official College Portal</div>
      <img src="<?= htmlspecialchars($mpLogoSrc, ENT_QUOTES, "UTF-8") ?>" alt="Motta Polytechnic College Emblem" class="mp-landing-emblem mp-index-card-logo" onerror="this.style.display='none'">
      <h2 class="mp-landing-heading">Welcome to Motta Polytechnic Portal</h2>
      <p class="mp-landing-desc">
        Manage student registrations, course schedules, attendance, grades, approvals, and digital academic records in one unified platform.
      </p>

      <div class="mp-btn-rainbow-row">
        <a href="login.php" class="mp-cbtn mp-cbtn-emerald">1. Sign In</a>
        <a href="register.php" class="mp-cbtn mp-cbtn-blue">2. Create Account</a>
        <a href="#about-us" class="mp-cbtn mp-cbtn-purple">About Us</a>
        <a href="#steps-account" class="mp-cbtn mp-cbtn-amber">Steps Account</a>
        <a href="#contact-us" class="mp-cbtn mp-cbtn-rose">Contact Us</a>
      </div>

      <div class="mp-dir-note">
        Click Direction: New users click <strong>Create Account</strong> first; existing users click <strong>Sign In</strong> to open their role dashboard.
      </div>

      <div class="mp-landing-roles" style="margin-top:14px;">
        <span>Student</span>
        <span>&bull;</span>
        <span>Lecturer</span>
        <span>&bull;</span>
        <span>Department Head</span>
        <span>&bull;</span>
        <span>Registrar</span>
        <span>&bull;</span>
        <span>Admin</span>
      </div>
    </section>

    <section id="about-us" class="mp-card-box">
      <h2 class="mp-sec-title">About Motta Polytechnic College</h2>
      <p style="margin:0;font-size:14px;line-height:1.6;color:#1e293b;">
        Motta Polytechnic College is a technical and academic training institution located in <strong>Motta (Amhara Region, Ethiopia)</strong>, dedicated to equipping learners and professionals with practical skills, structured academic evaluation, and transparent institutional management.
      </p>

      <div class="mp-grid-info">
        <div class="mp-info-tile t-green">
          <div class="mp-tile-label">Location &amp; Area</div>
          <div class="mp-tile-val">Motta Town, Amhara Region</div>
          <div class="mp-tile-desc">Serves local and regional learners with accessible technical, practical, and career-focused training programs.</div>
        </div>

        <div class="mp-info-tile t-blue">
          <div class="mp-tile-label">Current Stage (Dereja)</div>
          <div class="mp-tile-val">Modernized Polytechnic &amp; Digital Portal</div>
          <div class="mp-tile-desc">Operating structured academic workflows across Student, Lecturer, Department Head, Registrar, and Admin portals.</div>
        </div>

        <div class="mp-info-tile t-purple">
          <div class="mp-tile-label">Establishment &amp; Students</div>
          <div class="mp-tile-val">Established Institutional Training</div>
          <div class="mp-tile-desc">Supports enrolled students and graduated cohorts across academic terms and technical training cycles.</div>
        </div>

        <div class="mp-info-tile t-amber">
          <div class="mp-tile-label">Departments &amp; Faculty</div>
          <div class="mp-tile-val">Multi-Department &amp; Qualified Instructors</div>
          <div class="mp-tile-desc">Covers core academic and technical departments staffed by dedicated lecturers, department heads, and registrars.</div>
        </div>
      </div>

      <div class="mp-btn-rainbow-row" style="justify-content:flex-start;">
        <a href="register.php" class="mp-cbtn mp-cbtn-teal">Get Started — Create Account</a>
        <a href="login.php" class="mp-cbtn mp-cbtn-emerald">Go to Sign In</a>
      </div>
    </section>

    <section id="steps-account" class="mp-card-box">
      <h2 class="mp-sec-title">Steps Account — What To Do When Entering</h2>
      <p style="margin:0;font-size:14px;color:#334155;">
        Follow these steps when accessing the Motta Polytechnic College portal for the first time:
      </p>

      <div class="mp-steps-list">
        <div class="mp-step-item">
          <strong>Step 1 — Open Create Account</strong>
          <span style="font-size:13px;color:#334155;">Click the blue <strong>Create Account</strong> button and fill in your full name, email/username, ID details, and password.</span>
        </div>
        <div class="mp-step-item">
          <strong>Step 2 — Role / Department &amp; Registration Verification</strong>
          <span style="font-size:13px;color:#334155;">Ensure your account role (Student, Lecturer, Department Head, Registrar, or Admin) and department/course assignment are active.</span>
        </div>
        <div class="mp-step-item">
          <strong>Step 3 — Sign In to Your Dashboard</strong>
          <span style="font-size:13px;color:#334155;">Click the green <strong>Sign In</strong> button with your credentials to enter your personalized portal dashboard.</span>
        </div>
        <div class="mp-step-item">
          <strong>Step 4 — Update Profile Photo &amp; Security</strong>
          <span style="font-size:13px;color:#334155;">Open <strong>Change Photo / Profile</strong> from your dashboard menu to upload your profile photo and keep your password secure.</span>
        </div>
      </div>

      <div class="mp-btn-rainbow-row" style="justify-content:flex-start;">
        <a href="register.php" class="mp-cbtn mp-cbtn-blue">Start Step 1: Create Account</a>
        <a href="login.php" class="mp-cbtn mp-cbtn-emerald">Already Have Account: Sign In</a>
      </div>
    </section>

    <section id="contact-us" class="mp-card-box">
      <h2 class="mp-sec-title">Contact Us</h2>
      <p style="margin:0;font-size:14px;color:#334155;">
        Need help with your account, registration, department assignment, or portal access? Reach out directly:
      </p>

      <div class="mp-contact-box">
        <a href="tel:<?= htmlspecialchars($collegePhone, ENT_QUOTES, "UTF-8") ?>" class="mp-cbtn mp-cbtn-emerald">
          Call Phone: <?= htmlspecialchars($collegePhone, ENT_QUOTES, "UTF-8") ?>
        </a>
        <a href="mailto:<?= htmlspecialchars($collegeEmail, ENT_QUOTES, "UTF-8") ?>" class="mp-cbtn mp-cbtn-blue">
          Email: <?= htmlspecialchars($collegeEmail, ENT_QUOTES, "UTF-8") ?>
        </a>
        <a href="#steps-account" class="mp-cbtn mp-cbtn-amber">Review Steps Account</a>
      </div>
    </section>
  </main>

</body>
</html>
