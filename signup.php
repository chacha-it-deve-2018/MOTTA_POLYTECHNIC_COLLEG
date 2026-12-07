<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
require_once __DIR__ . "/config/db.php";

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $fullName   = trim((string)($_POST["full_name"] ?? ""));
    $email      = trim((string)($_POST["email"] ?? ""));
    $password   = (string)($_POST["password"] ?? "");
    $repassword = (string)($_POST["repassword"] ?? "");
    $role       = "staff"; // Default role is always staff; Admin assigns role & department later

    if ($fullName === "" || $email === "" || $password === "" || $repassword === "") {
        $error = "Please fill in all required fields.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif ($password !== $repassword) {
        $error = "Password and Re-Password do not match.";
    } elseif (isset($conn) && $conn instanceof mysqli) {
        $chk = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        if ($chk) {
            $chk->bind_param("s", $email);
            $chk->execute();
            $chk->store_result();
            if ($chk->num_rows > 0) {
                $error = "An account with this email already exists.";
            }
            $chk->close();
        }
        if ($error === "") {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $ins = $conn->prepare("INSERT INTO users (full_name, email, password, role, department_id, status) VALUES (?, ?, ?, ?, NULL, 'active')");
            if ($ins) {
                $ins->bind_param("ssss", $fullName, $email, $hash, $role);
                if ($ins->execute()) {
                    $ins->close();
                    header("Location: login.php?registered=1");
                    exit;
                } else {
                    $error = "Could not register account. Please try again.";
                }
                $ins->close();
            } else {
                $error = "Database query failed.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register &mdash; Motta Polytechnic College</title>
  <style>
    :root {
      --indigo-950: #1e1b4b;
      --indigo-900: #1e3a8a;
      --blue-700: #1d4ed8;
      --blue-600: #2563eb;
      --slate-50: #f8fafc;
      --slate-200: #e2e8f0;
      --slate-600: #475569;
      --slate-900: #0f172a;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
      background: linear-gradient(135deg, var(--indigo-950) 0%, var(--indigo-900) 55%, var(--blue-700) 100%);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 24px;
      color: var(--slate-900);
    }
    .reg-card {
      width: 100%;
      max-width: 430px;
      background: #ffffff;
      border-radius: 16px;
      box-shadow: 0 24px 60px rgba(15, 23, 42, 0.35);
      padding: 32px 28px;
    }
    .brand-box { text-align: center; margin-bottom: 20px; }
    .brand-logo {
      width: 74px; height: 74px; object-fit: cover; border-radius: 50%;
      border: 3px solid var(--blue-700); margin: 0 auto 10px; display: block;
    }
    .brand-title { margin: 0; font-size: 20px; font-weight: 800; color: var(--indigo-950); }
    .brand-sub { margin: 4px 0 0; font-size: 13px; color: var(--slate-600); }
    .form-group { margin-bottom: 14px; }
    label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 6px; color: var(--slate-900); }
    input {
      width: 100%; padding: 11px 13px; font-size: 14px;
      border: 1.5px solid var(--slate-200); border-radius: 10px; background: var(--slate-50);
    }
    input:focus { outline: none; background: #fff; border-color: var(--blue-600); }
    .btn-submit {
      width: 100%; padding: 12px; font-size: 15px; font-weight: 700; color: #fff;
      background: linear-gradient(135deg, var(--indigo-900), var(--blue-700));
      border: none; border-radius: 10px; cursor: pointer; margin-top: 4px;
    }
    .msg-err {
      background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca;
      padding: 10px 12px; border-radius: 9px; font-size: 13px; margin-bottom: 12px;
    }
    .back-link {
      display: block; text-align: center; margin-top: 16px; font-size: 13px;
      font-weight: 700; color: var(--blue-700); text-decoration: none;
    }
    .back-link:hover { text-decoration: underline; }
  </style>
</head>
<body>
  <div class="reg-card">
    <div class="brand-box">
      <img src="assets/motta_logo.png" alt="Logo" class="brand-logo" onerror="this.style.display='none'">
      <h1 class="brand-title">Create Account</h1>
      <p class="brand-sub">Motta Polytechnic College Portal</p>
    </div>
    <?php if ($error !== ""): ?>
      <div class="msg-err"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <form method="post" action="">
      <div class="form-group">
        <label for="full_name">Full Name</label>
        <input type="text" id="full_name" name="full_name" required placeholder="Enter full name" value="<?php echo htmlspecialchars((string)($_POST['full_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
      </div>
      <div class="form-group">
        <label for="email">Email Address</label>
        <input type="email" id="email" name="email" required placeholder="Enter email address" value="<?php echo htmlspecialchars((string)($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
      </div>
      <div class="form-group">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" required placeholder="Create a password">
      </div>
      <div class="form-group">
        <label for="repassword">Re-Password</label>
        <input type="password" id="repassword" name="repassword" required placeholder="Re-enter your password">
      </div>
      <button type="submit" class="btn-submit">Register</button>
    </form>
    <a href="login.php" class="back-link">Already have an account? Login</a>
  </div>
</body>
</html>