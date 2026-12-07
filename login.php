<?php
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}
require_once __DIR__ . "/db.php";

if (!function_exists("e")) {
    function e($v): string {
        return htmlspecialchars((string)$v, ENT_QUOTES, "UTF-8");
    }
}

$roleDashMap = [
    "admin"           => "admin/dashboard.php",
    "registrar"       => "registrar/dashboard.php",
    "head"            => "head/dashboard.php",
    "department_head" => "head/dashboard.php",
    "lecturer"        => "lecturer/dashboard.php",
    "student"         => "student/dashboard.php",
];

if (!empty($_SESSION["user_id"]) && !empty($_SESSION["role"])) {
    $curRole = strtolower(trim((string)$_SESSION["role"]));
    if (isset($roleDashMap[$curRole])) {
        header("Location: " . $roleDashMap[$curRole]);
        exit;
    }
}

$err = "";
$flashMsg = "";
if (!empty($_SESSION["flash_login_msg"])) {
    $flashMsg = (string)$_SESSION["flash_login_msg"];
    unset($_SESSION["flash_login_msg"]);
} elseif (!empty($_GET["registered"])) {
    $regId = trim((string)($_GET["id"] ?? ""));
    $flashMsg = $regId !== ""
        ? "Registration successful! Your Student ID is " . $regId . ". Please sign in."
        : "Registration successful! Please sign in with your email and password.";
}

$emailVal = trim((string)($_POST["email"] ?? ""));

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $email = $emailVal;
    $pass  = (string)($_POST["password"] ?? "");

    if ($email === "" || $pass === "") {
        $err = "Please enter both email and password.";
    } else {
        $st = $conn->prepare("SELECT u.*, d.name AS dept_name FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.email = ? LIMIT 1");
        if ($st) {
            $st->bind_param("s", $email);
            $st->execute();
            $res = $st->get_result();
            $user = $res ? $res->fetch_assoc() : null;
            $st->close();

            if ($user && password_verify($pass, (string)$user["password"])) {
                if (strtolower(trim((string)($user["status"] ?? "active"))) !== "active") {
                    $err = "Your account is currently " . (string)$user["status"] . ". Contact administration.";
                } else {
                    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                        @session_regenerate_id(true);
                    }
                    unset($user["password"]);
                    $role = strtolower(trim((string)($user["role"] ?? "")));
                    $_SESSION["user"] = $user;
                    $_SESSION["user_id"] = (int)$user["id"];
                    $_SESSION["role"] = $role;
                    $_SESSION["full_name"] = (string)($user["full_name"] ?? "");
                    $_SESSION["email"] = (string)($user["email"] ?? "");
                    $_SESSION["department_id"] = (int)($user["department_id"] ?? 0);
                    $_SESSION["profile_photo"] = (string)($user["profile_photo"] ?? "");

                    if (isset($roleDashMap[$role])) {
                        header("Location: " . $roleDashMap[$role]);
                        exit;
                    }
                    $err = "Invalid user role assigned.";
                }
            } else {
                $err = "Invalid email or password.";
            }
        } else {
            $err = "Database error: " . $conn->error;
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
  <title>Login — Motta Polytechnic College</title>
  <link rel="stylesheet" href="css/style.css">
  <style>
    * { box-sizing: border-box; }
    body.mp-login-body {
      margin: 0;
      min-height: 100vh;
      background: linear-gradient(135deg, #d1fae5 0%, #dbeafe 50%, #fef3c7 100%);
      color: #0f172a;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }
    .mp-login-header {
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
    .mp-login-top-logo {
      width: 54px;
      height: 54px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #fbbf24;
      background: #ffffff;
    }
    .mp-login-wrap {
      max-width: 460px;
      margin: 28px auto 48px;
      padding: 24px 20px;
      background: #ffffff;
      border-radius: 20px;
      border: 1px solid #cbd5e1;
      border-top: 6px solid #2563eb;
      box-shadow: 0 14px 32px rgba(15, 23, 42, 0.12);
    }
    .mp-login-emblem {
      width: 82px;
      height: 82px;
      border-radius: 50%;
      object-fit: cover;
      border: 3px solid #059669;
      background: #ffffff;
      padding: 2px;
      box-shadow: 0 6px 16px rgba(5, 150, 105, 0.2);
    }
    .mp-form-group {
      margin-bottom: 14px;
      display: flex;
      flex-direction: column;
      gap: 6px;
    }
    .mp-label {
      font-size: 13px;
      font-weight: 800;
      color: #1e293b;
    }
    .mp-input {
      width: 100%;
      padding: 11px 12px;
      border-radius: 10px;
      border: 1.5px solid #cbd5e1;
      background: #f8fafc;
      font-size: 14px;
      color: #0f172a;
      transition: border-color 0.15s ease, background 0.15s ease;
    }
    .mp-input:focus {
      outline: none;
      border-color: #059669;
      background: #ffffff;
      box-shadow: 0 0 0 3px rgba(5, 150, 105, 0.15);
    }
    .mp-btn-login {
      width: 100%;
      padding: 12px 16px;
      border-radius: 12px;
      border: none;
      background: linear-gradient(135deg, #059669 0%, #047857 100%);
      color: #ffffff;
      font-size: 15px;
      font-weight: 800;
      cursor: pointer;
      box-shadow: 0 6px 16px rgba(5, 150, 105, 0.28);
    }
    .mp-btn-login:hover { filter: brightness(1.06); }
    .mp-login-links {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      justify-content: center;
      margin-top: 16px;
    }
    .mp-pill {
      display: inline-block;
      padding: 9px 16px;
      border-radius: 10px;
      font-size: 13px;
      font-weight: 800;
      text-decoration: none;
      color: #ffffff;
    }
    .mp-pill-blue  { background: linear-gradient(135deg, #2563eb, #1d4ed8); }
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
<body class="mp-login-body">
  <header class="mp-login-header">
    <img src="<?= e($mpLogoSrc) ?>" alt="Motta Logo" class="mp-login-top-logo" onerror="this.style.display='none'">
    <div>
      <h1 style="margin:0;font-size:18px;font-weight:800;">Motta Polytechnic College</h1>
      <div style="font-size:12px;color:#d1fae5;">Portal Sign In</div>
    </div>
  </header>

  <main class="mp-login-wrap">
    <div style="text-align:center;margin-bottom:16px;">
      <img src="<?= e($mpLogoSrc) ?>" alt="Motta Logo" class="mp-login-emblem" onerror="this.style.display='none'">
      <h2 style="margin:10px 0 2px;font-size:22px;font-weight:800;color:#1e3a8a;">Portal Login</h2>
      <div style="font-size:13px;color:#475569;">Sign in to access your role dashboard</div>
    </div>

    <?php if ($flashMsg !== ""): ?><div class="mp-alert-ok"><?= e($flashMsg) ?></div><?php endif; ?>
    <?php if ($err !== ""): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <form method="POST">
      <div class="mp-form-group">
        <label class="mp-label">Email</label>
        <input type="email" name="email" class="mp-input" value="<?= e($emailVal) ?>" placeholder="admin@motta.edu.et" required>
      </div>
      <div class="mp-form-group">
        <label class="mp-label">Password</label>
        <input type="password" name="password" class="mp-input" placeholder="********" required>
      </div>
      <button type="submit" class="mp-btn-login">Login</button>
    </form>

    <div class="mp-login-links">
      <a href="register.php" class="mp-pill mp-pill-blue">Create Account (Register)</a>
      <a href="index.php" class="mp-pill mp-pill-amber">Back to Home</a>
    </div>
  </main>
</body>
</html>
