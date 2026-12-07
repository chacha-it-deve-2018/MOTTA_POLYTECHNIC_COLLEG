<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

$msg = "";
$err = "";

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$allowedYears = ["1st Year", "2nd Year", "3rd Year", "4th Year"];
$allowedSems  = ["1st Semester", "2nd Semester"];
$allowedSecs  = ["Section 1", "Section 2", "Section 3", "Section 4", "Section 5"];
$allowedStats = ["active", "pending", "inactive"];

$depts = [];
$qD = $conn->query("SELECT id, name FROM departments ORDER BY name ASC");
if ($qD) {
    while ($r = $qD->fetch_assoc()) {
        $depts[] = $r;
    }
}

function handle_student_photo_upload(string $fieldName, string &$errOut): ?string {
    if (empty($_FILES[$fieldName]["name"])) {
        return null;
    }
    $code = (int)($_FILES[$fieldName]["error"] ?? UPLOAD_ERR_NO_FILE);
    if ($code === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($code !== UPLOAD_ERR_OK) {
        $errOut = "Image upload failed with error code " . $code . ".";
        return null;
    }
    $size = (int)($_FILES[$fieldName]["size"] ?? 0);
    if ($size <= 0 || $size > 3 * 1024 * 1024) {
        $errOut = "Profile photo must be smaller than 3MB.";
        return null;
    }
    $finfo = function_exists("finfo_open") ? finfo_open(FILEINFO_MIME_TYPE) : false;
    $mime  = $finfo ? finfo_file($finfo, $_FILES[$fieldName]["tmp_name"]) : "";
    if ($finfo) {
        finfo_close($finfo);
    }
    $mimeToExt = [
        "image/jpeg" => "jpg",
        "image/png"  => "png",
        "image/webp" => "webp",
    ];
    if ($mime !== "" && !isset($mimeToExt[$mime])) {
        $errOut = "Only JPG, PNG, and WEBP images are allowed.";
        return null;
    }
    $ext = $mimeToExt[$mime] ?? strtolower(pathinfo((string)$_FILES[$fieldName]["name"], PATHINFO_EXTENSION));
    if (!in_array($ext, ["jpg", "jpeg", "png", "webp"], true)) {
        $errOut = "Invalid image file extension.";
        return null;
    }
    if ($ext === "jpeg") $ext = "jpg";
    $dir = __DIR__ . "/../uploads/profiles";
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        $errOut = "Could not create uploads/profiles directory.";
        return null;
    }
    $fname = "stu_" . time() . "_" . random_int(1000, 9999) . "." . $ext;
    if (!move_uploaded_file($_FILES[$fieldName]["tmp_name"], $dir . "/" . $fname)) {
        $errOut = "Failed to save uploaded profile photo.";
        return null;
    }
    return "uploads/profiles/" . $fname;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = (string)($_POST["action"] ?? "");

    if ($action === "create_student") {
        $idNo     = trim((string)($_POST["student_id_no"] ?? ""));
        $fullName = trim((string)($_POST["full_name"] ?? ""));
        $email    = trim((string)($_POST["email"] ?? ""));
        $pass     = (string)($_POST["password"] ?? "");
        $deptId   = (int)($_POST["department_id"] ?? 0);
        $year     = trim((string)($_POST["year_level"] ?? "1st Year"));
        $sem      = trim((string)($_POST["semester"] ?? "1st Semester"));
        $sec      = trim((string)($_POST["section"] ?? "Section 1"));
        $status   = trim((string)($_POST["status"] ?? "active"));

        if ($fullName === "" || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150) {
            $err = "Full name must be between 2 and 150 characters.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
            $err = "Please provide a valid email address.";
        } elseif (strlen($pass) < 4 || strlen($pass) > 128) {
            $err = "Password must be between 4 and 128 characters.";
        } elseif ($deptId <= 0) {
            $err = "Please select a valid department.";
        } elseif (!in_array($year, $allowedYears, true) || !in_array($sem, $allowedSems, true) || !in_array($sec, $allowedSecs, true) || !in_array($status, $allowedStats, true)) {
            $err = "Invalid academic level, section, or status value.";
        } else {
            $photoPath = handle_student_photo_upload("profile_photo", $err);
            if ($err === "") {
                if ($idNo === "") {
                    $idNo = "MPC-" . date("y") . "-" . random_int(1000, 9999);
                } elseif (mb_strlen($idNo) > 40) {
                    $err = "Student ID must not exceed 40 characters.";
                }
            }
            if ($err === "") {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $st = $conn->prepare("
                    INSERT INTO users
                    (student_id_no, full_name, email, password, role, department_id, year_level, semester, section, profile_photo, status)
                    VALUES (?, ?, ?, ?, 'student', ?, ?, ?, ?, ?, ?)
                ");
                if ($st) {
                    $st->bind_param("ssssisssss", $idNo, $fullName, $email, $hash, $deptId, $year, $sem, $sec, $photoPath, $status);
                    try {
                        if ($st->execute()) {
                            $msg = "Student '{$fullName}' ({$idNo}) added successfully.";
                        } else {
                            $err = "Failed to add student: " . $st->error;
                        }
                    } catch (mysqli_sql_exception $ex) {
                        $err = ((int)$ex->getCode() === 1062) ? "That email address is already in use." : $ex->getMessage();
                    }
                    $st->close();
                }
            }
        }
    } elseif ($action === "update_student") {
        $stuId    = (int)($_POST["id"] ?? 0);
        $idNo     = trim((string)($_POST["student_id_no"] ?? ""));
        $fullName = trim((string)($_POST["full_name"] ?? ""));
        $email    = trim((string)($_POST["email"] ?? ""));
        $deptId   = (int)($_POST["department_id"] ?? 0);
        $year     = trim((string)($_POST["year_level"] ?? "1st Year"));
        $sem      = trim((string)($_POST["semester"] ?? "1st Semester"));
        $sec      = trim((string)($_POST["section"] ?? "Section 1"));
        $status   = trim((string)($_POST["status"] ?? "active"));
        $newPass  = (string)($_POST["new_password"] ?? "");

        if ($stuId <= 0 || $fullName === "" || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150 || $deptId <= 0) {
            $err = "Invalid student record or required fields missing/invalid.";
        } elseif (!in_array($year, $allowedYears, true) || !in_array($sem, $allowedSems, true) || !in_array($sec, $allowedSecs, true) || !in_array($status, $allowedStats, true)) {
            $err = "Invalid academic selection or status.";
        } else {
            $photoPath = handle_student_photo_upload("profile_photo", $err);
            if ($err === "") {
                $idNoClean = $idNo !== "" ? mb_substr($idNo, 0, 40) : null;
                if ($photoPath !== null && $newPass !== "") {
                    if (strlen($newPass) < 4 || strlen($newPass) > 128) {
                        $err = "New password must be between 4 and 128 characters.";
                    } else {
                        $hash = password_hash($newPass, PASSWORD_DEFAULT);
                        $st = $conn->prepare("UPDATE users SET student_id_no=?, full_name=?, email=?, password=?, department_id=?, year_level=?, semester=?, section=?, profile_photo=?, status=? WHERE id=? AND role='student'");
                        $st->bind_param("ssssisssssi", $idNoClean, $fullName, $email, $hash, $deptId, $year, $sem, $sec, $photoPath, $status, $stuId);
                    }
                } elseif ($photoPath !== null) {
                    $st = $conn->prepare("UPDATE users SET student_id_no=?, full_name=?, email=?, department_id=?, year_level=?, semester=?, section=?, profile_photo=?, status=? WHERE id=? AND role='student'");
                    $st->bind_param("sssisssssi", $idNoClean, $fullName, $email, $deptId, $year, $sem, $sec, $photoPath, $status, $stuId);
                } elseif ($newPass !== "") {
                    if (strlen($newPass) < 4 || strlen($newPass) > 128) {
                        $err = "New password must be between 4 and 128 characters.";
                    } else {
                        $hash = password_hash($newPass, PASSWORD_DEFAULT);
                        $st = $conn->prepare("UPDATE users SET student_id_no=?, full_name=?, email=?, password=?, department_id=?, year_level=?, semester=?, section=?, status=? WHERE id=? AND role='student'");
                        $st->bind_param("ssssissssi", $idNoClean, $fullName, $email, $hash, $deptId, $year, $sem, $sec, $status, $stuId);
                    }
                } else {
                    $st = $conn->prepare("UPDATE users SET student_id_no=?, full_name=?, email=?, department_id=?, year_level=?, semester=?, section=?, status=? WHERE id=? AND role='student'");
                    $st->bind_param("sssissssi", $idNoClean, $fullName, $email, $deptId, $year, $sem, $sec, $status, $stuId);
                }

                if ($err === "" && isset($st) && $st) {
                    try {
                        if ($st->execute()) {
                            $msg = "Student record updated successfully.";
                        } else {
                            $err = "Update failed: " . $st->error;
                        }
                    } catch (mysqli_sql_exception $ex) {
                        $err = ((int)$ex->getCode() === 1062) ? "Email already used by another account." : $ex->getMessage();
                    }
                    $st->close();
                }
            }
        }
    } elseif ($action === "delete_student") {
        $stuId = (int)($_POST["id"] ?? 0);
        if ($stuId <= 0) {
            $err = "Invalid student ID.";
        } else {
            $st = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'student'");
            if ($st) {
                $st->bind_param("i", $stuId);
                try {
                    if ($st->execute() && $st->affected_rows > 0) {
                        $msg = "Student account deleted.";
                    } else {
                        $err = "Could not delete student account.";
                    }
                } catch (mysqli_sql_exception $ex) {
                    $err = "Cannot delete student account because related records exist.";
                }
                $st->close();
            }
        }
    }
}

$editStudent = null;
if (isset($_GET["edit"])) {
    $editId = (int)$_GET["edit"];
    if ($editId > 0) {
        $stE = $conn->prepare("SELECT * FROM users WHERE id = ? AND role = 'student' LIMIT 1");
        if ($stE) {
            $stE->bind_param("i", $editId);
            $stE->execute();
            $resE = $stE->get_result();
            $editStudent = $resE ? $resE->fetch_assoc() : null;
            $stE->close();
        }
    }
}

$students = [];
$qStu = $conn->query("
    SELECT u.*, d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE LOWER(TRIM(u.role)) = 'student'
    ORDER BY u.id DESC
");
if ($qStu) {
    while ($r = $qStu->fetch_assoc()) {
        $students[] = $r;
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "A"), 0, 1));
$formData  = $editStudent ?: [
    "id" => "",
    "student_id_no" => "",
    "full_name" => "",
    "email" => "",
    "department_id" => 0,
    "year_level" => "1st Year",
    "semester" => "1st Semester",
    "section" => "Section 1",
    "status" => "active",
    "profile_photo" => "",
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Students — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-stu-stack {
      display: flex;
      flex-direction: column;
      gap: 14px;
      align-items: stretch;
    }
    .mp-stu-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 12px;
      padding: 14px 12px;
      box-shadow: 0 8px 22px rgba(15, 23, 42, 0.14);
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-stu-card.c-blue { border-left-color: #0284c7; }
    .mp-form-col {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-stu-field {
      display: flex;
      flex-direction: column;
      gap: 4px;
      margin-bottom: 4px;
    }
    .mp-stu-field label { font-size: 13px; font-weight: 700; color: #1e293b; }
    .mp-stu-field input[type="text"],
    .mp-stu-field input[type="email"],
    .mp-stu-field input[type="password"],
    .mp-stu-field input[type="file"],
    .mp-stu-field select {
      width: 100%;
      max-width: 100%;
      padding: 9px 12px;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      font-size: 14px;
      color: #0f172a;
      background: #f8fafc;
      box-sizing: border-box;
    }
    .mp-stu-field input:focus,
    .mp-stu-field select:focus {
      outline: none;
      border-color: #047857;
      box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.14);
    }
    .mp-stu-field.is-invalid input,
    .mp-stu-field.is-invalid select { border-color: #dc2626; background: #fef2f2; }
    .mp-stu-err { font-size: 12px; color: #b91c1c; font-weight: 600; min-height: 12px; }
    .mp-badge {
      padding: 3px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      display: inline-block;
    }
    .mp-badge-active { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-inactive { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-badge-purple { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
    .mp-stu-img {
      width: 40px;
      height: 40px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #047857;
      background: #ecfdf5;
      flex-shrink: 0;
    }
    .mp-preview-box {
      width: 72px;
      height: 72px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #047857;
      margin-top: 6px;
      display: none;
    }
    .mp-action-group { display: flex; flex-direction: column; gap: 8px; }
    .mp-btn-sm { padding: 8px 12px; font-size: 13px; border-radius: 8px; text-align: center; width: 100%; box-sizing: border-box; }
    .mp-btn-save {
      background: #047857;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      padding: 11px 16px;
      font-size: 14px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-save:hover { background: #065f46; }
    .mp-btn-cancel {
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      padding: 10px 14px;
      font-size: 13px;
      font-weight: 700;
      text-decoration: none;
      text-align: center;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-stu-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 10px;
    }
    .mp-stu-item {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #0284c7;
      border-radius: 10px;
      padding: 12px;
      background: #f0f9ff;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-stu-item:nth-child(3n+2) { border-left-color: #059669; background: #ecfdf5; }
    .mp-stu-item:nth-child(3n)   { border-left-color: #7c3aed; background: #f5f3ff; }
    .mp-stu-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-stu-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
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
  main.mp-container {
    background: transparent !important;
  }
  section,
  .mp-card,
  .mp-stu-card {
    background: var(--mp-card-bg) !important;
    background-color: var(--mp-card-bg) !important;
    border-color: var(--mp-border) !important;
    box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22) !important;
  }
  input.mp-input,
  select.mp-select,
  textarea.mp-textarea {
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
      <a href="students.php" class="mp-adm-link active"><span>Students</span><span>&rsaquo;</span></a>
      <a href="lecturers.php" class="mp-adm-link"><span>Lecturers</span><span>&rsaquo;</span></a>
      <a href="departments.php" class="mp-adm-link"><span>Departments</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-adm-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Student Accounts Management</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($user["full_name"] ?? "Admin") ?> (Admin)</span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="students.php" class="active">Students</a>
    <a href="lecturers.php">Lecturers</a>
    <a href="departments.php">Departments</a>
    <a href="courses.php">Courses</a>
    <a href="payments.php">Payments</a>
    <a href="reports.php">Reports</a>
    <a href="studentresult.php">Student Results</a>
  </nav>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <div class="mp-stu-stack">
      <section class="mp-stu-card">
        <h2 style="margin-top:0;margin-bottom:12px;"><?= $editStudent ? "Edit Student" : "Add New Student" ?></h2>
        <form method="POST" enctype="multipart/form-data" id="studentForm" class="mp-form-col" novalidate>
          <input type="hidden" name="action" value="<?= $editStudent ? "update_student" : "create_student" ?>">
          <?php if ($editStudent): ?>
            <input type="hidden" name="id" value="<?= (int)$editStudent["id"] ?>">
          <?php endif; ?>

          <div class="mp-stu-field" id="field_id_no">
            <label for="stu_id_no">Student ID No (Optional — auto-generated if empty)</label>
            <input id="stu_id_no" type="text" name="student_id_no" maxlength="40" value="<?= e($formData["student_id_no"]) ?>" placeholder="e.g. MPC-26-1042">
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_full_name">
            <label for="stu_full_name">Full Name *</label>
            <input id="stu_full_name" type="text" name="full_name" minlength="2" maxlength="150" required value="<?= e($formData["full_name"]) ?>" placeholder="Enter student full name">
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_email">
            <label for="stu_email">Email Address *</label>
            <input id="stu_email" type="email" name="email" maxlength="150" required value="<?= e($formData["email"]) ?>" placeholder="student@example.com">
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_password">
            <label for="stu_password"><?= $editStudent ? "New Password (leave blank to keep current)" : "Password * (min 4 chars)" ?></label>
            <input id="stu_password" type="password" name="<?= $editStudent ? "new_password" : "password" ?>" minlength="4" maxlength="128" <?= $editStudent ? "" : "required" ?>>
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_department">
            <label for="stu_department">Department *</label>
            <select id="stu_department" name="department_id" required>
              <option value="">-- Select Department --</option>
              <?php foreach ($depts as $d): ?>
                <option value="<?= (int)$d["id"] ?>" <?= ((int)$formData["department_id"] === (int)$d["id"]) ? "selected" : "" ?>>
                  <?= e($d["name"]) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_year">
            <label for="stu_year">Year Level</label>
            <select id="stu_year" name="year_level">
              <?php foreach ($allowedYears as $yl): ?>
                <option value="<?= e($yl) ?>" <?= ($formData["year_level"] === $yl) ? "selected" : "" ?>><?= e($yl) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_sem">
            <label for="stu_sem">Semester</label>
            <select id="stu_sem" name="semester">
              <?php foreach ($allowedSems as $sm): ?>
                <option value="<?= e($sm) ?>" <?= ($formData["semester"] === $sm) ? "selected" : "" ?>><?= e($sm) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_sec">
            <label for="stu_sec">Section</label>
            <select id="stu_sec" name="section">
              <?php foreach ($allowedSecs as $sc): ?>
                <option value="<?= e($sc) ?>" <?= ($formData["section"] === $sc) ? "selected" : "" ?>><?= e($sc) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_status">
            <label for="stu_status">Status</label>
            <select id="stu_status" name="status">
              <?php foreach ($allowedStats as $stOpt): ?>
                <option value="<?= e($stOpt) ?>" <?= ($formData["status"] === $stOpt) ? "selected" : "" ?>><?= e(ucfirst($stOpt)) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-stu-field" id="field_photo">
            <label for="stuPhotoInput">Profile Photo (JPG, PNG, WEBP — max 3MB)</label>
            <input type="file" name="profile_photo" id="stuPhotoInput" accept="image/jpeg,image/png,image/webp">
            <?php $curAv = user_avatar_url($formData["profile_photo"] ?? "", "../"); ?>
            <img id="stuPhotoPreview" src="<?= e($curAv) ?>" alt="Preview" class="mp-preview-box" style="<?= $curAv !== "" ? "display:block;" : "" ?>">
            <span class="mp-stu-err"></span>
          </div>

          <div class="mp-action-group" style="margin-top:6px;">
            <button type="submit" class="mp-btn-save"><?= $editStudent ? "Update Student" : "Create Student" ?></button>
            <?php if ($editStudent): ?>
              <a href="students.php" class="mp-btn-cancel">Cancel</a>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <section class="mp-stu-card c-blue">
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:10px;">
          <h2 style="margin:0;">Registered Students (<?= count($students) ?>)</h2>
          <input type="text" id="stuSearch" class="mp-input" placeholder="Search student ID, name, dept...">
        </div>

        <div class="mp-stu-list" id="studentsList">
          <?php if (empty($students)): ?>
            <div class="mp-stu-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
              No student accounts found.
            </div>
          <?php else: ?>
            <?php foreach ($students as $s): ?>
              <?php
                $sAv = user_avatar_url($s["profile_photo"] ?? "", "../");
                $stV = strtolower((string)($s["status"] ?? "active"));
                $bCls = $stV === "active" ? "mp-badge-active" : ($stV === "pending" ? "mp-badge-pending" : "mp-badge-inactive");
              ?>
              <div class="mp-stu-item">
                <div class="mp-stu-top">
                  <div style="display:flex;align-items:center;gap:8px;min-width:0;">
                    <?php if ($sAv !== ""): ?>
                      <img src="<?= e($sAv) ?>" alt="Photo" class="mp-stu-img" onerror="this.style.display='none'">
                    <?php else: ?>
                      <span class="mp-stu-img" style="display:inline-flex;align-items:center;justify-content:center;font-weight:800;color:#065f46;">
                        <?= e(strtoupper(substr((string)($s["full_name"] ?? "S"), 0, 1))) ?>
                      </span>
                    <?php endif; ?>
                    <strong style="font-size:14px;"><?= e($s["full_name"]) ?></strong>
                  </div>
                  <span class="mp-badge <?= e($bCls) ?>"><?= e(ucfirst($stV)) ?></span>
                </div>

                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                  <span class="mp-badge mp-badge-info"><?= e($s["student_id_no"] ?: "ID: N/A") ?></span>
                  <span class="mp-badge mp-badge-purple"><?= e($s["year_level"]) ?></span>
                  <span class="mp-badge mp-badge-active"><?= e($s["semester"]) ?> &bull; <?= e($s["section"]) ?></span>
                </div>

                <div class="mp-stu-meta">
                  <div><strong>Email:</strong> <?= e($s["email"]) ?></div>
                  <div><strong>Department:</strong> <?= e($s["dept_name"] ?: "General") ?></div>
                </div>

                <div class="mp-action-group">
                  <a href="students.php?edit=<?= (int)$s["id"] ?>" class="mp-btn mp-btn-blue mp-btn-sm">Edit</a>
                  <form method="POST" onsubmit="return confirm('Delete this student account?');">
                    <input type="hidden" name="action" value="delete_student">
                    <input type="hidden" name="id" value="<?= (int)$s["id"] ?>">
                    <button type="submit" class="mp-btn mp-btn-danger mp-btn-sm">Delete</button>
                  </form>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </main>

  <script>
    (function () {
      const form = document.getElementById("studentForm");
      const nameInp = document.getElementById("stu_full_name");
      const emailInp = document.getElementById("stu_email");
      const passInp = document.getElementById("stu_password");
      const deptSel = document.getElementById("stu_department");
      const photoInput = document.getElementById("stuPhotoInput");
      const preview = document.getElementById("stuPhotoPreview");
      const isEditMode = <?= $editStudent ? "true" : "false" ?>;

      function setFieldErr(inp, text) {
        if (!inp) return;
        const box = inp.closest(".mp-stu-field");
        if (!box) return;
        box.classList.add("is-invalid");
        const errEl = box.querySelector(".mp-stu-err");
        if (errEl) errEl.textContent = text;
      }

      function clearFieldErr(inp) {
        if (!inp) return;
        const box = inp.closest(".mp-stu-field");
        if (!box) return;
        box.classList.remove("is-invalid");
        const errEl = box.querySelector(".mp-stu-err");
        if (errEl) errEl.textContent = "";
      }

      [nameInp, emailInp, passInp, deptSel, photoInput].forEach(function (el) {
        if (!el) return;
        el.addEventListener("input", function () { clearFieldErr(this); });
        el.addEventListener("change", function () { clearFieldErr(this); });
      });

      if (photoInput && preview) {
        photoInput.addEventListener("change", function () {
          const file = this.files && this.files[0];
          if (!file) return;
          const allowedTypes = ["image/jpeg", "image/png", "image/webp"];
          if (!allowedTypes.includes(file.type)) {
            setFieldErr(photoInput, "Only JPG, PNG, or WEBP images are allowed.");
            this.value = "";
            return;
          }
          if (file.size > 3 * 1024 * 1024) {
            setFieldErr(photoInput, "Photo must be 3MB or smaller.");
            this.value = "";
            return;
          }
          const reader = new FileReader();
          reader.onload = function (ev) {
            preview.src = ev.target.result;
            preview.style.display = "block";
          };
          reader.readAsDataURL(file);
        });
      }

      if (form) {
        form.addEventListener("submit", function (ev) {
          [nameInp, emailInp, passInp, deptSel, photoInput].forEach(clearFieldErr);
          let valid = true;

          const nameVal = nameInp ? nameInp.value.trim() : "";
          if (nameVal.length < 2 || nameVal.length > 150) {
            setFieldErr(nameInp, "Full name must be between 2 and 150 characters.");
            valid = false;
          }

          const emailVal = emailInp ? emailInp.value.trim() : "";
          if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal)) {
            setFieldErr(emailInp, "Please enter a valid email address.");
            valid = false;
          }

          const passVal = passInp ? passInp.value : "";
          if (!isEditMode && passVal.length < 4) {
            setFieldErr(passInp, "Password must be at least 4 characters.");
            valid = false;
          } else if (isEditMode && passVal.length > 0 && passVal.length < 4) {
            setFieldErr(passInp, "New password must be at least 4 characters.");
            valid = false;
          }

          if (!deptSel || deptSel.value === "") {
            setFieldErr(deptSel, "Please select a department.");
            valid = false;
          }

          if (!valid) {
            ev.preventDefault();
            const firstBad = form.querySelector(".mp-stu-field.is-invalid input, .mp-stu-field.is-invalid select");
            if (firstBad) firstBad.focus();
          }
        });
      }

      const searchInput = document.getElementById("stuSearch");
      const list = document.getElementById("studentsList");
      if (searchInput && list) {
        searchInput.addEventListener("input", function () {
          const q = this.value.trim().toLowerCase();
          list.querySelectorAll(".mp-stu-item").forEach(function (item) {
            item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? "" : "none";
          });
        });
      }
    })();
  </script>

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
