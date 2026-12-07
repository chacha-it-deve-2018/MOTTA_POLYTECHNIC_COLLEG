<?php
require_once __DIR__ . "/config/auth_helper.php";
require_once __DIR__ . "/db.php";

$user = require_role(["student", "lecturer", "head", "department_head", "admin", "registrar"], "login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$userId = (int)($user["id"] ?? 0);
$roleRaw = strtolower(trim((string)($user["role"] ?? "student")));

function mp_portal_home_url(string $role): string {
    if ($role === "student") return "student/dashboard.php";
    if ($role === "lecturer") return "lecturer/dashboard.php";
    if ($role === "head" || $role === "department_head") return "head/dashboard.php";
    if ($role === "admin") return "admin/dashboard.php";
    if ($role === "registrar") return "registrar/dashboard.php";
    return "index.php";
}

function mp_resolve_photo_src(string $photoVal): string {
    $p = trim($photoVal);
    if ($p === "") return "";
    if (preg_match('#^https?://#i', $p)) return $p;
    $p = ltrim(str_replace("\\", "/", $p), "/");
    if (strpos($p, "motta_poly/") === 0) {
        $p = substr($p, strlen("motta_poly/"));
    }
    return $p;
}

// Fetch latest user row from DB
$dbUser = $user;
if ($userId > 0) {
    $stU = $conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    if ($stU) {
        $stU->bind_param("i", $userId);
        $stU->execute();
        $resU = $stU->get_result();
        if ($resU && ($rowU = $resU->fetch_assoc())) {
            $dbUser = array_merge($user, $rowU);
        }
        $stU->close();
    }
}

$errors = [];
$success = "";

// Ensure profile_photo column exists
$colPhoto = $conn->query("SHOW COLUMNS FROM users LIKE 'profile_photo'");
if ($colPhoto && $colPhoto->num_rows === 0) {
    $conn->query("ALTER TABLE users ADD COLUMN profile_photo VARCHAR(255) NULL");
}

// 1. Update Profile Photo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_photo"])) {
    if (!isset($_FILES["profile_photo"]) || !is_array($_FILES["profile_photo"])) {
        $errors[] = "Please choose an image file first.";
    } else {
        $errCode = (int)($_FILES["profile_photo"]["error"] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            $errors[] = "Upload failed (error code {$errCode}). Please select a valid image.";
        } else {
            $tmpPath = (string)($_FILES["profile_photo"]["tmp_name"] ?? "");
            $origName = (string)($_FILES["profile_photo"]["name"] ?? "avatar.jpg");
            $fileSize = (int)($_FILES["profile_photo"]["size"] ?? 0);

            if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                $errors[] = "Profile photo must be smaller than 5 MB.";
            } else {
                $imgInfo = @getimagesize($tmpPath);
                $mime = is_array($imgInfo) ? strtolower((string)($imgInfo["mime"] ?? "")) : "";
                $extMap = [
                    "image/jpeg" => "jpg",
                    "image/jpg"  => "jpg",
                    "image/png"  => "png",
                    "image/webp" => "webp",
                    "image/gif"  => "gif",
                ];
                if (!isset($extMap[$mime])) {
                    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    if (!in_array($ext, ["jpg", "jpeg", "png", "webp", "gif"], true)) {
                        $errors[] = "Only JPG, PNG, WEBP, or GIF images are allowed.";
                    } else {
                        $mime = "image/" . ($ext === "jpg" ? "jpeg" : $ext);
                    }
                }

                if (empty($errors)) {
                    $extFinal = $extMap[$mime] ?? "jpg";
                    $uploadDir = __DIR__ . "/uploads/profiles";
                    if (!is_dir($uploadDir)) {
                        @mkdir($uploadDir, 0775, true);
                    }
                    $newFileName = "user_" . $userId . "_" . time() . "_" . bin2hex(random_bytes(4)) . "." . $extFinal;
                    $destAbs = $uploadDir . "/" . $newFileName;
                    $relDbPath = "uploads/profiles/" . $newFileName;

                    if (@move_uploaded_file($tmpPath, $destAbs)) {
                        @chmod($destAbs, 0644);
                        $stSave = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                        if ($stSave) {
                            $stSave->bind_param("si", $relDbPath, $userId);
                            if ($stSave->execute()) {
                                $dbUser["profile_photo"] = $relDbPath;
                                $_SESSION["user"]["profile_photo"] = $relDbPath;
                                $success = "Profile photo updated successfully!";
                            } else {
                                $errors[] = "Failed to save profile photo in database: " . $stSave->error;
                            }
                            $stSave->close();
                        }
                    } else {
                        $errors[] = "Could not move uploaded file. Check directory permissions on uploads/profiles.";
                    }
                }
            }
        }
    }
}

// 2. Change Password
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["change_password"])) {
    $currPass = (string)($_POST["current_password"] ?? "");
    $newPass  = (string)($_POST["new_password"] ?? "");
    $confPass = (string)($_POST["confirm_password"] ?? "");

    if ($currPass === "" || $newPass === "" || $confPass === "") {
        $errors[] = "Please fill in current password, new password, and confirm password.";
    } elseif (strlen($newPass) < 4) {
        $errors[] = "New password must be at least 4 characters.";
    } elseif ($newPass !== $confPass) {
        $errors[] = "New password and confirm password do not match.";
    } else {
        $storedHash = (string)($dbUser["password_hash"] ?? ($dbUser["password"] ?? ""));
        $passCol = isset($dbUser["password_hash"]) ? "password_hash" : "password";

        $verified = false;
        if ($storedHash !== "") {
            if (password_verify($currPass, $storedHash)) {
                $verified = true;
            } elseif (hash_equals($storedHash, $currPass) || hash_equals($storedHash, md5($currPass)) || hash_equals($storedHash, sha1($currPass))) {
                $verified = true;
            }
        }

        if (!$verified) {
            $errors[] = "Current password is incorrect.";
        } else {
            $newHash = password_hash($newPass, PASSWORD_DEFAULT);
            $stPw = $conn->prepare("UPDATE users SET `{$passCol}` = ? WHERE id = ?");
            if ($stPw) {
                $stPw->bind_param("si", $newHash, $userId);
                if ($stPw->execute()) {
                    $dbUser[$passCol] = $newHash;
                    $success = "Password updated successfully!";
                } else {
                    $errors[] = "Failed to update password: " . $stPw->error;
                }
                $stPw->close();
            }
        }
    }
}

$fullName = (string)($dbUser["full_name"] ?? "User");
$initial  = strtoupper(substr($fullName, 0, 1));
$photoSrc = mp_resolve_photo_src((string)($dbUser["profile_photo"] ?? ""));
$homeUrl  = mp_portal_home_url($roleRaw);
$roleLabel = strtoupper(str_replace("_", " ", $roleRaw));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Change Profile Photo — Motta Polytechnic College</title>
  <link rel="stylesheet" href="css/style.css">
  <style>
    body {
      margin: 0;
      font-family: system-ui, -apple-system, sans-serif;
      background: linear-gradient(135deg, #d1fae5 0%, #e0e7ff 55%, #fef3c7 100%) fixed;
      color: #0f172a;
      min-height: 100vh;
    }
    .mp-prof-top {
      background: linear-gradient(135deg, #065f46 0%, #1d4ed8 100%);
      color: #ffffff;
      padding: 14px 18px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      box-shadow: 0 4px 16px rgba(15, 23, 42, 0.2);
    }
    .mp-prof-wrap {
      max-width: 680px;
      margin: 18px auto;
      padding: 0 12px 28px;
      display: flex;
      flex-direction: column;
      gap: 14px;
      box-sizing: border-box;
    }
    .mp-prof-card {
      background: #ffffff;
      border-radius: 14px;
      padding: 16px;
      border: 1px solid #cbd5e1;
      border-top: 4px solid #059669;
      box-shadow: 0 8px 20px rgba(15, 23, 42, 0.1);
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-prof-preview-box {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
      padding: 12px;
      border-radius: 12px;
      background: #f8fafc;
      border: 1px dashed #94a3b8;
      text-align: center;
    }
    .mp-prof-img {
      width: 96px;
      height: 96px;
      border-radius: 50%;
      object-fit: cover;
      border: 3px solid #059669;
      background: #047857;
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 34px;
      font-weight: 800;
    }
    .mp-btn-primary {
      background: linear-gradient(135deg, #059669 0%, #047857 100%);
      color: #ffffff;
      border: none;
      border-radius: 10px;
      padding: 10px 14px;
      font-weight: 800;
      cursor: pointer;
      width: 100%;
    }
    .mp-btn-blue {
      background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
      color: #ffffff;
      border: none;
      border-radius: 10px;
      padding: 10px 14px;
      font-weight: 800;
      cursor: pointer;
      width: 100%;
    }
    .mp-back-link {
      display: inline-block;
      text-decoration: none;
      background: #ffffff;
      color: #065f46;
      font-weight: 800;
      padding: 8px 12px;
      border-radius: 8px;
      font-size: 13px;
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
  <header class="mp-prof-top">
    <a href="<?= e($homeUrl) ?>" class="mp-back-link">&larr; Back to Portal</a>
    <div style="text-align:center;">
      <div style="font-weight:800;font-size:15px;">Profile &amp; Photo Settings</div>
      <div style="font-size:11px;color:#d1fae5;"><?= e($roleLabel) ?></div>
    </div>
    <a href="logout.php" class="mp-back-link" style="color:#991b1b;">Logout</a>
  </header>

  <main class="mp-prof-wrap">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($success !== ""): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <section class="mp-prof-card">
      <h2 style="margin:0;color:#065f46;">Change Profile Photo</h2>
      <div class="mp-prof-preview-box">
        <?php if ($photoSrc !== ""): ?>
          <img id="mpPhotoPreview" src="<?= e($photoSrc) ?>" alt="Profile Photo" class="mp-prof-img" onerror="this.style.display='none'">
        <?php else: ?>
          <span id="mpPhotoInitial" class="mp-prof-img"><?= e($initial) ?></span>
        <?php endif; ?>
        <div style="font-weight:800;font-size:15px;"><?= e($fullName) ?></div>
        <div style="font-size:12px;color:#475569;">Role: <?= e($roleLabel) ?></div>
      </div>

      <form method="POST" action="profile.php" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:10px;">
        <label style="font-weight:700;font-size:13px;">Select New Photo (JPG, PNG, WEBP, GIF — Max 5MB)</label>
        <input type="file" name="profile_photo" id="mpPhotoInput" accept="image/*" class="mp-input" required style="width:100%;box-sizing:border-box;">
        <button type="submit" name="update_photo" value="1" class="mp-btn-primary">Save New Profile Photo</button>
      </form>
    </section>

    <section class="mp-prof-card" style="border-top-color:#2563eb;">
      <h3 style="margin:0;color:#1e3a8a;">Change Password</h3>
      <form method="POST" action="profile.php" style="display:flex;flex-direction:column;gap:10px;">
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Current Password</label>
          <input type="password" name="current_password" class="mp-input" required style="width:100%;box-sizing:border-box;">
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">New Password</label>
          <input type="password" name="new_password" class="mp-input" required style="width:100%;box-sizing:border-box;">
        </div>
        <div>
          <label style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;">Confirm New Password</label>
          <input type="password" name="confirm_password" class="mp-input" required style="width:100%;box-sizing:border-box;">
        </div>
        <button type="submit" name="change_password" value="1" class="mp-btn-blue">Update Password</button>
      </form>
    </section>
  </main>

  <script>
    (function () {
      var inp = document.getElementById("mpPhotoInput");
      if (!inp) return;
      inp.addEventListener("change", function () {
        var file = inp.files && inp.files[0];
        if (!file) return;
        var reader = new FileReader();
        reader.onload = function (ev) {
          var img = document.getElementById("mpPhotoPreview");
          var initEl = document.getElementById("mpPhotoInitial");
          if (!img) {
            img = document.createElement("img");
            img.id = "mpPhotoPreview";
            img.className = "mp-prof-img";
            img.alt = "Preview";
            if (initEl && initEl.parentNode) {
              initEl.parentNode.insertBefore(img, initEl);
              initEl.style.display = "none";
            }
          }
          img.style.display = "inline-flex";
          img.src = ev.target.result;
        };
        reader.readAsDataURL(file);
      });
    })();
  </script>
</body>
</html>
