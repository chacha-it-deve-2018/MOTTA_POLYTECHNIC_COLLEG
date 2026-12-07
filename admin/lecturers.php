<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["admin"], "../login.php");

$msg = "";
$err = "";

$allowedStats = ["active", "pending", "inactive"];
$allowedRoles = ["lecturer", "head"];
$allowedYears = ["1st Year", "2nd Year", "3rd Year", "4th Year"];
$allowedSems  = ["1st Semester", "2nd Semester"];

$depts = [];
$qD = $conn->query("SELECT id, name FROM departments ORDER BY name ASC");
if ($qD) {
    while ($r = $qD->fetch_assoc()) {
        $depts[] = $r;
    }
}

function handle_lecturer_photo_upload(string $fieldName, string &$errOut): ?string {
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
    $fname = "lec_" . time() . "_" . random_int(1000, 9999) . "." . $ext;
    if (!move_uploaded_file($_FILES[$fieldName]["tmp_name"], $dir . "/" . $fname)) {
        $errOut = "Failed to save uploaded profile photo.";
        return null;
    }
    return "uploads/profiles/" . $fname;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!verify_csrf($_POST["csrf_token"] ?? "")) {
        $err = "Invalid security token. Please refresh and try again.";
    } else {
        $roleInput = strtolower(trim((string)($_POST["account_role"] ?? "lecturer")));
        if (!in_array($roleInput, $allowedRoles, true)) {
            $err = "Invalid account role selected.";
        }
        $roleVal = in_array($roleInput, $allowedRoles, true) ? $roleInput : "lecturer";

        $lecYearInput = trim((string)($_POST["year_level"] ?? ""));
        $lecSemInput  = trim((string)($_POST["semester"] ?? ""));
        $lecSecInput  = trim((string)($_POST["section"] ?? ""));

        if ($roleVal === "head") {
            $yearVal = null;
            $semVal  = null;
            $secVal  = null;
        } else {
            if ($lecYearInput !== "" && !in_array($lecYearInput, $allowedYears, true)) {
                $err = "Invalid year level selected.";
            }
            if ($err === "" && $lecSemInput !== "" && !in_array($lecSemInput, $allowedSems, true)) {
                $err = "Invalid semester selected.";
            }
            if ($err === "" && $lecSecInput !== "" && mb_strlen($lecSecInput) > 30) {
                $err = "Section must not exceed 30 characters.";
            }
            $yearVal = $lecYearInput !== "" ? $lecYearInput : null;
            $semVal  = $lecSemInput !== "" ? $lecSemInput : null;
            $secVal  = $lecSecInput !== "" ? $lecSecInput : null;
        }

        $action = (string)($_POST["action"] ?? "");

        if ($err === "" && $action === "create_lecturer") {
            $staffCode = trim((string)($_POST["staff_code"] ?? ""));
            $fullName  = trim((string)($_POST["full_name"] ?? ""));
            $email     = trim((string)($_POST["email"] ?? ""));
            $pass      = (string)($_POST["password"] ?? "");
            $deptId    = (int)($_POST["department_id"] ?? 0);
            $status    = trim((string)($_POST["status"] ?? "active"));

            if ($fullName === "" || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150) {
                $err = "Full name must be between 2 and 150 characters.";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
                $err = "Please provide a valid email address.";
            } elseif (strlen($pass) < 4 || strlen($pass) > 128) {
                $err = "Password must be between 4 and 128 characters.";
            } elseif ($deptId <= 0) {
                $err = "Please select a valid department.";
            } elseif (!in_array($status, $allowedStats, true)) {
                $err = "Invalid account status selected.";
            } else {
                $photoPath = handle_lecturer_photo_upload("profile_photo", $err);
                if ($err === "") {
                    if ($staffCode === "") {
                        $prefix = ($roleVal === "head") ? "HEAD-" : "LEC-";
                        $staffCode = $prefix . date("y") . "-" . random_int(100, 999);
                    } elseif (mb_strlen($staffCode) > 40) {
                        $err = "Staff ID must not exceed 40 characters.";
                    }
                }
                if ($err === "") {
                    $hash = password_hash($pass, PASSWORD_DEFAULT);
                    $st = $conn->prepare("
                        INSERT INTO users (student_id_no, full_name, email, password, role, department_id, profile_photo, status, year_level, semester, section)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    if ($st) {
                        $st->bind_param("sssssisssss", $staffCode, $fullName, $email, $hash, $roleVal, $deptId, $photoPath, $status, $yearVal, $semVal, $secVal);
                        try {
                            if ($st->execute()) {
                                $roleLabel = ($roleVal === "head") ? "Department Head" : "Lecturer";
                                $msg = "{$roleLabel} '{$fullName}' ({$staffCode}) added successfully.";
                            } else {
                                $err = "Failed to add account: " . $st->error;
                            }
                        } catch (mysqli_sql_exception $ex) {
                            $err = ((int)$ex->getCode() === 1062) ? "That email address is already registered." : $ex->getMessage();
                        }
                        $st->close();
                    }
                }
            }
        } elseif ($err === "" && $action === "update_lecturer") {
            $lecId     = (int)($_POST["id"] ?? 0);
            $staffCode = trim((string)($_POST["staff_code"] ?? ""));
            $fullName  = trim((string)($_POST["full_name"] ?? ""));
            $email     = trim((string)($_POST["email"] ?? ""));
            $deptId    = (int)($_POST["department_id"] ?? 0);
            $status    = trim((string)($_POST["status"] ?? "active"));
            $newPass   = (string)($_POST["new_password"] ?? "");

            if ($lecId <= 0 || $fullName === "" || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150) {
                $err = "Invalid record or full name must be 2–150 characters.";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
                $err = "Please provide a valid email address.";
            } elseif ($deptId <= 0) {
                $err = "Please select a valid department.";
            } elseif (!in_array($status, $allowedStats, true)) {
                $err = "Invalid status value.";
            } else {
                $photoPath = handle_lecturer_photo_upload("profile_photo", $err);
                if ($err === "") {
                    $codeClean = $staffCode !== "" ? mb_substr($staffCode, 0, 40) : null;
                    if ($photoPath !== null && $newPass !== "") {
                        if (strlen($newPass) < 4 || strlen($newPass) > 128) {
                            $err = "New password must be between 4 and 128 characters.";
                        } else {
                            $hash = password_hash($newPass, PASSWORD_DEFAULT);
                            $st = $conn->prepare("
                                UPDATE users
                                SET student_id_no=?, full_name=?, email=?, password=?, role=?, department_id=?, profile_photo=?, status=?, year_level=?, semester=?, section=?
                                WHERE id=? AND role IN ('lecturer','head')
                            ");
                            $st->bind_param("sssssisssssi", $codeClean, $fullName, $email, $hash, $roleVal, $deptId, $photoPath, $status, $yearVal, $semVal, $secVal, $lecId);
                        }
                    } elseif ($photoPath !== null) {
                        $st = $conn->prepare("
                            UPDATE users
                            SET student_id_no=?, full_name=?, email=?, role=?, department_id=?, profile_photo=?, status=?, year_level=?, semester=?, section=?
                            WHERE id=? AND role IN ('lecturer','head')
                        ");
                        $st->bind_param("ssssisssssi", $codeClean, $fullName, $email, $roleVal, $deptId, $photoPath, $status, $yearVal, $semVal, $secVal, $lecId);
                    } elseif ($newPass !== "") {
                        if (strlen($newPass) < 4 || strlen($newPass) > 128) {
                            $err = "New password must be between 4 and 128 characters.";
                        } else {
                            $hash = password_hash($newPass, PASSWORD_DEFAULT);
                            $st = $conn->prepare("
                                UPDATE users
                                SET student_id_no=?, full_name=?, email=?, password=?, role=?, department_id=?, status=?, year_level=?, semester=?, section=?
                                WHERE id=? AND role IN ('lecturer','head')
                            ");
                            $st->bind_param("sssssissssi", $codeClean, $fullName, $email, $hash, $roleVal, $deptId, $status, $yearVal, $semVal, $secVal, $lecId);
                        }
                    } else {
                        $st = $conn->prepare("
                            UPDATE users
                            SET student_id_no=?, full_name=?, email=?, role=?, department_id=?, status=?, year_level=?, semester=?, section=?
                            WHERE id=? AND role IN ('lecturer','head')
                        ");
                        $st->bind_param("sssssissssi", $codeClean, $fullName, $email, $roleVal, $deptId, $status, $yearVal, $semVal, $secVal, $lecId);
                    }

                    if ($err === "" && isset($st) && $st) {
                        try {
                            if ($st->execute()) {
                                $msg = "Account updated successfully.";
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
        } elseif ($err === "" && $action === "delete_lecturer") {
            $lecId = (int)($_POST["id"] ?? 0);
            if ($lecId <= 0) {
                $err = "Invalid account ID.";
            } else {
                $st = $conn->prepare("DELETE FROM users WHERE id = ? AND role IN ('lecturer','head')");
                if ($st) {
                    $st->bind_param("i", $lecId);
                    if ($st->execute() && $st->affected_rows > 0) {
                        $msg = "Account deleted.";
                    } else {
                        $err = "Could not delete account.";
                    }
                    $st->close();
                }
            }
        }
    }
}

$editLecturer = null;
if (isset($_GET["edit"])) {
    $editId = (int)$_GET["edit"];
    if ($editId > 0) {
        $stE = $conn->prepare("SELECT * FROM users WHERE id = ? AND role IN ('lecturer','head') LIMIT 1");
        if ($stE) {
            $stE->bind_param("i", $editId);
            $stE->execute();
            $resE = $stE->get_result();
            $editLecturer = $resE ? $resE->fetch_assoc() : null;
            $stE->close();
        }
    }
}

$lecturers = [];
$qLec = $conn->query("
    SELECT u.*, d.name AS dept_name,
           (SELECT COUNT(*) FROM courses c WHERE c.lecturer_id = u.id) AS course_count
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.role IN ('lecturer','head')
    ORDER BY u.id DESC
");
if ($qLec) {
    while ($r = $qLec->fetch_assoc()) {
        $lecturers[] = $r;
    }
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr((string)($user["full_name"] ?? "A"), 0, 1));
$editRow   = $editLecturer ?: [];
$formData  = $editLecturer ?: [
    "id" => "",
    "student_id_no" => "",
    "full_name" => "",
    "email" => "",
    "role" => "lecturer",
    "department_id" => 0,
    "status" => "active",
    "profile_photo" => "",
];
$currentRole = (string)($formData["role"] ?? "lecturer");
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Lecturers &amp; Heads — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-lec-wrap {
      width: 100%;
      max-width: 100%;
      margin: 0 auto;
      padding: 10px 8px;
      box-sizing: border-box;
      overflow-x: hidden;
      display: flex;
      flex-direction: column;
      gap: 14px;
    }
    .mp-lec-card {
      background: #ffffff;
      border: 1px solid #cbd5e1;
      border-left: 6px solid #059669;
      border-radius: 12px;
      padding: 14px 12px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.22);
      box-sizing: border-box;
      max-width: 100%;
      overflow-x: hidden;
    }
    .mp-lec-card.c-purple { border-left-color: #7c3aed; }
    .mp-lec-grid {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }
    .mp-lec-field {
      display: flex;
      flex-direction: column;
      gap: 5px;
    }
    .mp-lec-field label { font-size: 13px; font-weight: 700; color: #1e293b; }
    .mp-lec-field input,
    .mp-lec-field select {
      width: 100%;
      max-width: 100%;
      padding: 10px 12px;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      font-size: 14px;
      color: #0f172a;
      background: #f8fafc;
      box-sizing: border-box;
    }
    .mp-lec-field input:focus,
    .mp-lec-field select:focus {
      outline: none;
      border-color: #047857;
      box-shadow: 0 0 0 3px rgba(4, 120, 87, 0.14);
    }
    .mp-lec-field.is-invalid input,
    .mp-lec-field.is-invalid select { border-color: #dc2626; background: #fef2f2; }
    .mp-lec-err { font-size: 12px; color: #b91c1c; font-weight: 600; min-height: 12px; }
    .mp-lec-hint { font-size: 12px; color: #475569; }
    .mp-lec-actions {
      margin-top: 14px;
      display: flex;
      flex-direction: column;
      gap: 8px;
    }
    .mp-lec-btn {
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
    .mp-lec-btn:hover { background: #065f46; }
    .mp-lec-cancel {
      display: block;
      text-align: center;
      padding: 10px 14px;
      border-radius: 8px;
      border: 1px solid #cbd5e1;
      color: #334155;
      text-decoration: none;
      font-size: 13px;
      font-weight: 700;
      background: #f8fafc;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-lec-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-lec-item {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #7c3aed;
      border-radius: 10px;
      padding: 12px;
      background: #f5f3ff;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-lec-item:nth-child(3n+2) { border-left-color: #059669; background: #ecfdf5; }
    .mp-lec-item:nth-child(3n)   { border-left-color: #0284c7; background: #f0f9ff; }
    .mp-lec-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-lec-meta {
      font-size: 12px;
      color: #334155;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-role-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
    }
    .mp-role-head { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
    .mp-role-lec  { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-lec-actions-row {
      display: flex;
      flex-direction: column;
      gap: 8px;
    }
    .mp-link-edit {
      display: block;
      text-align: center;
      background: #0284c7;
      color: #ffffff;
      font-weight: 700;
      font-size: 13px;
      text-decoration: none;
      padding: 8px 12px;
      border-radius: 8px;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-del {
      background: #fee2e2;
      color: #991b1b;
      border: 1px solid #fca5a5;
      border-radius: 8px;
      padding: 8px 12px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-btn-del:hover { background: #fecaca; }
    .is-hidden-field { display: none !important; }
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
<body class="mp-body">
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
      <a href="lecturers.php" class="mp-adm-link active"><span>Lecturers</span><span>&rsaquo;</span></a>
      <a href="departments.php" class="mp-adm-link"><span>Departments</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-adm-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="payments.php" class="mp-adm-link"><span>Payments</span><span>&rsaquo;</span></a>
      <a href="reports.php" class="mp-adm-link"><span>Reports</span><span>&rsaquo;</span></a>
      <a href="studentresult.php" class="mp-adm-link"><span>Student Results</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

<?php
motta_render_nav("../", [
    ["label" => "1. Departments & Courses", "url" => "departments.php"],
    ["label" => "2. Lecturers & Heads", "url" => "lecturers.php"],
    ["label" => "3. Reports", "url" => "reports.php"],
]);
?>
<div class="mp-lec-wrap">
  <?php if ($msg !== ""): ?><div class="mp-ok"><?= e($msg) ?></div><?php endif; ?>
  <?php if ($err !== ""): ?><div class="mp-err"><?= e($err) ?></div><?php endif; ?>

  <div class="mp-lec-card">
    <h2 style="margin-top:0;margin-bottom:14px;"><?= $editLecturer ? "Edit Lecturer / Head" : "Add Lecturer or Department Head" ?></h2>
    <form id="lecAccountForm" method="POST" enctype="multipart/form-data" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editLecturer ? "update_lecturer" : "create_lecturer" ?>">
      <?php if ($editLecturer): ?><input type="hidden" name="id" value="<?= (int)$editLecturer["id"] ?>"><?php endif; ?>

      <div class="mp-lec-grid">
        <div class="mp-lec-field" id="group_role">
          <label for="account_role">Account Role *</label>
          <select id="account_role" name="account_role" required>
            <option value="lecturer" <?= ($currentRole === "lecturer") ? "selected" : "" ?>>Lecturer</option>
            <option value="head" <?= ($currentRole === "head") ? "selected" : "" ?>>Department / Academic Head</option>
          </select>
          <span class="mp-lec-hint" id="role_hint">Department Head requires Department only (no Year/Semester/Section).</span>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_dept">
          <label for="department_id">Department *</label>
          <select id="department_id" name="department_id" required>
            <option value="">-- Select Department --</option>
            <?php foreach ($depts as $d): ?>
              <option value="<?= (int)$d["id"] ?>" <?= ((int)($formData["department_id"] ?? 0) === (int)$d["id"]) ? "selected" : "" ?>><?= e($d["name"]) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_staff_code">
          <label for="staff_code">Staff ID (Optional)</label>
          <input id="staff_code" type="text" name="staff_code" maxlength="40" value="<?= e($formData["student_id_no"] ?? "") ?>" placeholder="Auto-generated if blank">
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_full_name">
          <label for="full_name">Full Name *</label>
          <input id="full_name" type="text" name="full_name" maxlength="150" value="<?= e($formData["full_name"] ?? "") ?>" placeholder="Enter full name" required>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_email">
          <label for="email">Email Address *</label>
          <input id="email" type="email" name="email" maxlength="150" value="<?= e($formData["email"] ?? "") ?>" placeholder="name@example.com" required>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_password">
          <label for="password_input"><?= $editLecturer ? "New Password (Optional, min 4 chars)" : "Password * (min 4 chars)" ?></label>
          <input id="password_input" type="password" name="<?= $editLecturer ? "new_password" : "password" ?>" minlength="4" maxlength="128" <?= $editLecturer ? "" : "required" ?>>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field lec-only-field" id="group_year_level">
          <label for="year_level">Year Level (Lecturer)</label>
          <select id="year_level" name="year_level">
            <option value="">-- Select Year --</option>
            <?php foreach ($allowedYears as $yl): ?>
              <option value="<?= e($yl) ?>" <?= (($editRow["year_level"] ?? "") === $yl) ? "selected" : "" ?>><?= e($yl) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field lec-only-field" id="group_semester">
          <label for="semester">Semester (Lecturer)</label>
          <select id="semester" name="semester">
            <option value="">-- Select Semester --</option>
            <?php foreach ($allowedSems as $sm): ?>
              <option value="<?= e($sm) ?>" <?= (($editRow["semester"] ?? "") === $sm) ? "selected" : "" ?>><?= e($sm) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field lec-only-field" id="group_section">
          <label for="section">Section (Lecturer)</label>
          <input id="section" type="text" name="section" maxlength="30" value="<?= e((string)($editRow["section"] ?? "")) ?>" placeholder="e.g. Section A or 1">
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_status">
          <label for="status">Status *</label>
          <select id="status" name="status" required>
            <?php foreach ($allowedStats as $stOpt): ?>
              <option value="<?= e($stOpt) ?>" <?= (($formData["status"] ?? "active") === $stOpt) ? "selected" : "" ?>><?= e(ucfirst($stOpt)) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="mp-lec-err"></span>
        </div>

        <div class="mp-lec-field" id="group_photo">
          <label for="profile_photo">Profile Photo (JPG, PNG, WEBP — max 3MB)</label>
          <input id="profile_photo" type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp">
          <span class="mp-lec-err"></span>
        </div>
      </div>

      <div class="mp-lec-actions">
        <button type="submit" class="mp-lec-btn"><?= $editLecturer ? "Update Account" : "Create Account" ?></button>
        <?php if ($editLecturer): ?>
          <a href="lecturers.php" class="mp-lec-cancel">Cancel Edit</a>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <div class="mp-lec-card c-purple">
    <h3 style="margin-top:0;margin-bottom:12px;">Lecturers &amp; Heads List (<?= count($lecturers) ?>)</h3>
    <div class="mp-lec-list">
      <?php if (empty($lecturers)): ?>
        <div class="mp-lec-item" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">No records found.</div>
      <?php else: foreach ($lecturers as $l): ?>
        <?php $isHeadRow = (strtolower((string)($l["role"] ?? "")) === "head"); ?>
        <div class="mp-lec-item">
          <div class="mp-lec-top">
            <strong style="font-size:14px;color:#0f172a;"><?= e($l["full_name"]) ?></strong>
            <span class="mp-role-pill <?= $isHeadRow ? "mp-role-head" : "mp-role-lec" ?>"><?= e($l["role"]) ?></span>
          </div>
          <div class="mp-lec-meta">
            <div><strong>Staff ID:</strong> <?= e($l["student_id_no"] ?: "-") ?></div>
            <div><strong>Email:</strong> <?= e($l["email"]) ?></div>
            <div><strong>Department:</strong> <?= e($l["dept_name"] ?: "General") ?></div>
            <div><strong>Year / Sem / Sec:</strong> <?= $isHeadRow ? "— (Dept Head)" : e((($l["year_level"] ?: "-") . " / " . ($l["semester"] ?: "-") . " / " . ($l["section"] ?: "-"))) ?></div>
          </div>
          <div class="mp-lec-actions-row">
            <a href="lecturers.php?edit=<?= (int)$l["id"] ?>" class="mp-link-edit">Edit</a>
            <form method="POST" onsubmit="return confirm('Delete this account?');">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_lecturer">
              <input type="hidden" name="id" value="<?= (int)$l["id"] ?>">
              <button type="submit" class="mp-btn-del">Delete</button>
            </form>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>

<script>
(function () {
  const form = document.getElementById("lecAccountForm");
  const roleSel = document.getElementById("account_role");
  const deptSel = document.getElementById("department_id");
  const nameInp = document.getElementById("full_name");
  const emailInp = document.getElementById("email");
  const passInp = document.getElementById("password_input");
  const yearSel = document.getElementById("year_level");
  const semSel = document.getElementById("semester");
  const secInp = document.getElementById("section");
  const photoInp = document.getElementById("profile_photo");
  const lecOnlyFields = document.querySelectorAll(".lec-only-field");
  const isEditMode = <?= $editLecturer ? "true" : "false" ?>;

  function syncRoleFields() {
    const isHead = (roleSel && roleSel.value === "head");
    lecOnlyFields.forEach(function (el) {
      if (isHead) {
        el.classList.add("is-hidden-field");
      } else {
        el.classList.remove("is-hidden-field");
      }
    });
    if (isHead) {
      if (yearSel) { yearSel.value = ""; clearError(yearSel); }
      if (semSel)  { semSel.value = "";  clearError(semSel); }
      if (secInp)  { secInp.value = "";  clearError(secInp); }
    }
  }

  function setError(input, message) {
    if (!input) return;
    const field = input.closest(".mp-lec-field");
    if (!field) return;
    field.classList.add("is-invalid");
    const errEl = field.querySelector(".mp-lec-err");
    if (errEl) errEl.textContent = message;
  }

  function clearError(input) {
    if (!input) return;
    const field = input.closest(".mp-lec-field");
    if (!field) return;
    field.classList.remove("is-invalid");
    const errEl = field.querySelector(".mp-lec-err");
    if (errEl) errEl.textContent = "";
  }

  if (roleSel) {
    roleSel.addEventListener("change", syncRoleFields);
    syncRoleFields();
  }

  if (form) {
    form.addEventListener("submit", function (e) {
      let ok = true;
      [nameInp, emailInp, passInp, deptSel, yearSel, semSel, secInp, photoInp].forEach(clearError);

      const fullName = nameInp ? nameInp.value.trim() : "";
      if (fullName.length < 2) {
        setError(nameInp, "Full name must be at least 2 characters.");
        ok = false;
      }

      const email = emailInp ? emailInp.value.trim() : "";
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        setError(emailInp, "Enter a valid email address.");
        ok = false;
      }

      const passVal = passInp ? passInp.value : "";
      if (!isEditMode && passVal.length < 4) {
        setError(passInp, "Password must be at least 4 characters.");
        ok = false;
      } else if (isEditMode && passVal.length > 0 && passVal.length < 4) {
        setError(passInp, "New password must be at least 4 characters.");
        ok = false;
      }

      if (!deptSel || deptSel.value === "") {
        setError(deptSel, "Please select a department.");
        ok = false;
      }

      if (photoInp && photoInp.files && photoInp.files.length > 0) {
        const f = photoInp.files[0];
        const allowedTypes = ["image/jpeg", "image/png", "image/webp"];
        if (!allowedTypes.includes(f.type)) {
          setError(photoInp, "Only JPG, PNG, or WEBP images allowed.");
          ok = false;
        } else if (f.size > 3 * 1024 * 1024) {
          setError(photoInp, "Photo must be 3MB or smaller.");
          ok = false;
        }
      }

      if (!ok) {
        e.preventDefault();
        const firstErr = form.querySelector(".mp-lec-field.is-invalid input, .mp-lec-field.is-invalid select");
        if (firstErr) firstErr.focus();
      }
    });
  }
})();
</script>
<script src="../js/motta.js"></script>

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
