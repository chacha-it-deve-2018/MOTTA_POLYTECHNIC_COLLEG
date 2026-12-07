<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/profile_edit_helper.php";

$userId   = (int)($_SESSION["user_id"] ?? 0);
$userRole = strtolower(trim((string)($_SESSION["role"] ?? "student")));

if ($userId <= 0 || ($userRole !== "student" && $userRole !== "")) {
    header("Location: ../login.php");
    exit;
}

$mpNotice = "";
$mpError  = "";

if (isset($conn) && $conn instanceof mysqli) {
    mpEnsureProfileSchema($conn);
    mpHandleProfileUpdate($conn, $userId, $mpNotice, $mpError);

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        // Direct Photo Upload handling
        $photoRel = null;
        foreach (["student_photo", "mp_profile_photo", "profile_photo", "photo", "avatar"] as $fk) {
            if (!empty($_FILES[$fk]) && is_array($_FILES[$fk]) && (int)($_FILES[$fk]["error"] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmp  = (string)$_FILES[$fk]["tmp_name"];
                $orig = (string)$_FILES[$fk]["name"];
                $size = (int)$_FILES[$fk]["size"];
                $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
                $okEx = ["jpg", "jpeg", "png", "gif", "webp"];
                if ($size > 5 * 1024 * 1024) {
                    $mpError = "Photo must be 5MB or smaller.";
                } elseif (@getimagesize($tmp) === false || !in_array($ext, $okEx, true)) {
                    $mpError = "Please select a valid image (JPG, PNG, GIF, or WEBP).";
                } else {
                    $dir = __DIR__ . "/../assets/profiles";
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0775, true);
                    }
                    $fname = "stu_" . $userId . "_" . time() . "_" . bin2hex(random_bytes(3)) . "." . $ext;
                    if (move_uploaded_file($tmp, $dir . "/" . $fname)) {
                        $photoRel = "assets/profiles/" . $fname;
                    } else {
                        $mpError = "Failed to save uploaded photo on server.";
                    }
                }
                break;
            }
        }

        // Direct Password Change handling
        $pwNew  = "";
        $pwConf = "";
        foreach (["new_password", "mp_new_password", "password", "new_pass"] as $pk) {
            if (isset($_POST[$pk]) && (string)$_POST[$pk] !== "") {
                $pwNew = (string)$_POST[$pk];
                break;
            }
        }
        foreach (["confirm_password", "mp_confirm_password", "confirm_new_password", "password_confirm", "confirm_pass"] as $ck) {
            if (isset($_POST[$ck]) && (string)$_POST[$ck] !== "") {
                $pwConf = (string)$_POST[$ck];
                break;
            }
        }

        $wantsPw = isset($_POST["change_password"]) || isset($_POST["update_password"]) || isset($_POST["save_password"]) || ($pwNew !== "");

        if ($wantsPw && $mpError === "") {
            if (strlen($pwNew) < 4) {
                $mpError = "New password must be at least 4 characters.";
            } elseif ($pwConf !== "" && $pwNew !== $pwConf) {
                $mpError = "New password and confirmation do not match.";
            }
        }

        if ($mpError === "") {
            $sets = [];
            $params = [];
            $types = "";

            if ($photoRel !== null) {
                $sets[] = "profile_photo = ?";
                $params[] = $photoRel;
                $types .= "s";
            }
            if ($wantsPw && $pwNew !== "") {
                $sets[] = "password = ?";
                $params[] = password_hash($pwNew, PASSWORD_DEFAULT);
                $types .= "s";
            }

            if (!empty($sets)) {
                $params[] = $userId;
                $types .= "i";
                $st = $conn->prepare("UPDATE users SET " . implode(", ", $sets) . " WHERE id = ?");
                if ($st) {
                    $st->bind_param($types, ...$params);
                    if ($st->execute()) {
                        if ($photoRel !== null) {
                            $_SESSION["profile_photo"] = $photoRel;
                        }
                        $done = [];
                        if ($photoRel !== null) {
                            $done[] = "Profile Photo";
                        }
                        if ($wantsPw && $pwNew !== "") {
                            $done[] = "Password";
                        }
                        $mpNotice = implode(" and ", $done) . " updated successfully.";
                    } else {
                        $mpError = "Database update failed: " . $conn->error;
                    }
                    $st->close();
                }
            } elseif (isset($_POST["mp_student_photo_save"]) || isset($_POST["mp_save_profile"])) {
                $mpError = "Please choose a photo file first.";
            }
        }
    }
}

$studentInfo = [
    "full_name"    => (string)($_SESSION["full_name"] ?? "Student"),
    "email"        => (string)($_SESSION["email"] ?? ""),
    "profile_photo"=> (string)($_SESSION["profile_photo"] ?? ""),
    "dept_id"      => (int)($_SESSION["department_id"] ?? 0),
    "dept_name"    => (string)($_SESSION["department_name"] ?? ""),
    "year_level"   => "",
    "semester"     => "",
    "section"      => "",
];

if (isset($conn) && $conn instanceof mysqli && $userId > 0) {
    $colsRes = $conn->query("SHOW COLUMNS FROM `users`");
    $userCols = [];
    if ($colsRes) {
        while ($cRow = $colsRes->fetch_assoc()) {
            $userCols[] = $cRow["Field"];
        }
    }
    $selFields = ["full_name", "email", "profile_photo"];
    if (in_array("department_id", $userCols, true)) { $selFields[] = "department_id"; }
    if (in_array("year_level", $userCols, true)) { $selFields[] = "year_level"; }
    if (in_array("semester", $userCols, true)) { $selFields[] = "semester"; }
    if (in_array("section", $userCols, true)) { $selFields[] = "section"; }

    $stUser = $conn->prepare("SELECT " . implode(", ", $selFields) . " FROM users WHERE id = ? LIMIT 1");
    if ($stUser) {
        $stUser->bind_param("i", $userId);
        $stUser->execute();
        $rowU = $stUser->get_result()->fetch_assoc();
        if ($rowU) {
            $studentInfo["full_name"]     = trim((string)($rowU["full_name"] ?? $studentInfo["full_name"])) ?: "Student";
            $studentInfo["email"]         = (string)($rowU["email"] ?? $studentInfo["email"]);
            $studentInfo["profile_photo"] = (string)($rowU["profile_photo"] ?? $studentInfo["profile_photo"]);
            if (isset($rowU["department_id"])) { $studentInfo["dept_id"] = (int)$rowU["department_id"]; }
            $studentInfo["year_level"] = trim((string)($rowU["year_level"] ?? ""));
            $studentInfo["semester"]   = trim((string)($rowU["semester"] ?? ""));
            $studentInfo["section"]    = trim((string)($rowU["section"] ?? ""));
        }
        $stUser->close();
    }

    if ($studentInfo["dept_name"] === "" && $studentInfo["dept_id"] > 0) {
        $chkD = $conn->query("SHOW TABLES LIKE 'departments'");
        if ($chkD && $chkD->num_rows > 0) {
            $stD = $conn->prepare("SELECT name FROM departments WHERE id = ? LIMIT 1");
            if ($stD) {
                $stD->bind_param("i", $studentInfo["dept_id"]);
                $stD->execute();
                $rD = $stD->get_result()->fetch_assoc();
                if ($rD && !empty($rD["name"])) {
                    $studentInfo["dept_name"] = (string)$rD["name"];
                }
                $stD->close();
            }
        }
    }
}

$activeTab = trim((string)($_GET["tab"] ?? "home"));
if (!in_array($activeTab, ["home", "results", "profile"], true)) {
    $activeTab = "home";
}

$yearFilter = trim((string)($_GET["year"] ?? ""));
$semFilter  = trim((string)($_GET["semester"] ?? ""));

function mpScoreToGradePoint(float $score): array {
    if ($score >= 90) return ["A+", 4.00];
    if ($score >= 85) return ["A",  4.00];
    if ($score >= 80) return ["A-", 3.75];
    if ($score >= 75) return ["B+", 3.50];
    if ($score >= 70) return ["B",  3.00];
    if ($score >= 65) return ["B-", 2.75];
    if ($score >= 60) return ["C+", 2.50];
    if ($score >= 50) return ["C",  2.00];
    if ($score >= 45) return ["C-", 1.75];
    if ($score >= 40) return ["D",  1.50];
    return ["F", 0.00];
}

function mpResolveAssetUrl(string $raw): string {
    $p = trim($raw);
    if ($p === "") {
        return "";
    }
    if (preg_match("#^https?://#i", $p)) {
        return $p;
    }
    $clean = ltrim($p, "/");
    if (strpos($clean, "motta_poly/") === 0) {
        $relFromRoot = substr($clean, strlen("motta_poly/"));
    } else {
        $relFromRoot = $clean;
    }
    $rootDir = realpath(__DIR__ . "/..") ?: (__DIR__ . "/..");
    $candidate1 = $rootDir . "/" . ltrim($relFromRoot, "/");
    if (file_exists($candidate1)) {
        return "../" . ltrim($relFromRoot, "/");
    }
    $baseOnly = basename($relFromRoot);
    foreach (["uploads", "materials", "files", "assets/uploads", "assets/materials"] as $sub) {
        $candSub = $rootDir . "/" . $sub . "/" . $baseOnly;
        if ($baseOnly !== "" && file_exists($candSub)) {
            return "../" . $sub . "/" . $baseOnly;
        }
    }
    return "../" . ltrim($relFromRoot, "/");
}

// Results & GPA: every course the Head registered for the student's Department that is either in the
// student's current Year/Semester or already graded. A course with no result yet is shown as "Pending".
$enrollments = [];
$enrolledCourseIds = [];
if (isset($conn) && $conn instanceof mysqli && $userId > 0 && (int)$studentInfo["dept_id"] > 0) {
    $chkE = $conn->query("SHOW TABLES LIKE 'enrollments'");
    $chkC = $conn->query("SHOW TABLES LIKE 'courses'");
    if ($chkE && $chkE->num_rows > 0 && $chkC && $chkC->num_rows > 0) {
        $myY = preg_replace('/[^0-9]/', '', (string)$studentInfo["year_level"]);
        $myS = preg_replace('/[^0-9]/', '', (string)$studentInfo["semester"]);
        $sql = "SELECT c.id AS course_id, c.code AS course_code, c.title AS course_title, c.year_level, c.semester, 3 AS credit_hour,
                       e.id AS enrollment_id, e.mid_score, e.assignment_score, e.final_score, e.project_score, e.score, e.grade, e.grade_status
                FROM courses c
                LEFT JOIN enrollments e ON e.course_id = c.id AND e.student_id = ?
                WHERE c.department_id = ?";
        $params = [$userId, (int)$studentInfo["dept_id"]];
        $types  = "ii";
        if ($yearFilter !== "") { $sql .= " AND c.year_level = ?"; $params[] = $yearFilter; $types .= "s"; }
        if ($semFilter !== "")  { $sql .= " AND c.semester = ?";   $params[] = $semFilter;  $types .= "s"; }
        $sql .= " ORDER BY c.year_level ASC, c.semester ASC, c.code ASC";
        $stE = $conn->prepare($sql);
        if ($stE) {
            $stE->bind_param($types, ...$params);
            $stE->execute();
            $resE = $stE->get_result();
            while ($r = $resE->fetch_assoc()) {
                $stNow = strtolower(trim((string)($r["grade_status"] ?? "")));
                $graded = (trim((string)($r["grade"] ?? "")) !== "")
                       || in_array($stNow, ["submitted_to_head", "approved", "approved_by_head", "sent"], true);
                $inTerm = preg_replace('/[^0-9]/', '', (string)$r["year_level"]) === $myY
                       && preg_replace('/[^0-9]/', '', (string)$r["semester"]) === $myS;
                if (!$graded && !$inTerm) { continue; }
                $r["_graded"] = $graded;
                $enrollments[] = $r;
                $enrolledCourseIds[(int)$r["course_id"]] = true;
            }
            $stE->close();
        }
    }
}

$totalCredits = 0.0;
$weightedPoints = 0.0;
foreach ($enrollments as $en) {
    if (empty($en["_graded"])) { continue; }
    $cr = (float)($en["credit_hour"] ?? 3);
    $sc = min(100.0, (float)($en["score"] ?? 0));
    [$lg, $gp] = mpScoreToGradePoint($sc);
    if ($lg !== "F") {
        $totalCredits += $cr;
        $weightedPoints += ($cr * $gp);
    }
}
$cgpa = $totalCredits > 0 ? round($weightedPoints / $totalCredits, 2) : 0.00;

// Courses = only the ones the Department Head registered for the student's own Department, Year and Semester.
// (Lecturer files / materials are not part of this portal; it is a results portal.)
$stuTermMissing = ($studentInfo["year_level"] === "" || $studentInfo["semester"] === "" || $studentInfo["dept_id"] <= 0);
$studentCourses = [];
if (empty($stuTermMissing) && isset($conn) && $conn instanceof mysqli) {
    $myYd = preg_replace('/[^0-9]/', '', (string)$studentInfo["year_level"]);
    $mySd = preg_replace('/[^0-9]/', '', (string)$studentInfo["semester"]);
    $stCo = $conn->prepare("SELECT id, title, code, year_level, semester FROM courses WHERE department_id = ? ORDER BY id DESC");
    if ($stCo) {
        $coDept = (int)$studentInfo["dept_id"];
        $stCo->bind_param("i", $coDept);
        $stCo->execute();
        $rCo = $stCo->get_result();
        while ($coRow = $rCo->fetch_assoc()) {
            if (preg_replace('/[^0-9]/', '', (string)$coRow["year_level"]) === $myYd && preg_replace('/[^0-9]/', '', (string)$coRow["semester"]) === $mySd) {
                $studentCourses[] = $coRow;
            }
        }
        $stCo->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Portal — Motta Polytechnic College</title>
    <style>
        * { box-sizing: border-box; }
        body.dh-body {
            margin: 0;
            font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            background: #f1f5f9;
            color: #0f172a;
        }
        .mp-topbar {
            background: linear-gradient(90deg, #065f46, #047857);
            color: #ffffff;
            padding: 16px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }
        .mp-topbar-spacer {
            width: 90px;
            flex-shrink: 0;
        }
        .mp-brand-center {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
        }
        .mp-brand-center img {
            width: 52px;
            height: 52px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #a7f3d0;
            margin-bottom: 6px;
        }
        .mp-brand-title {
            font-size: 19px;
            font-weight: 800;
            margin: 0;
            line-height: 1.25;
        }
        .mp-brand-sub {
            font-size: 13px;
            opacity: 0.95;
            margin-top: 2px;
        }
        .mp-logout-btn {
            background: #dc2626;
            color: #ffffff;
            text-decoration: none;
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 13px;
            flex-shrink: 0;
        }
        .mp-layout {
            display: flex;
            min-height: calc(100vh - 96px);
        }
        .mp-sidebar {
            width: 260px;
            background: linear-gradient(180deg, #065f46, #064e3b);
            color: #ffffff;
            padding: 20px 14px;
            flex-shrink: 0;
        }
        .mp-sidebar-name {
            text-align: center;
            font-size: 16px;
            font-weight: 800;
            margin: 6px 0 18px;
            color: #ffffff;
        }
        .mp-nav-btn {
            display: block;
            width: 100%;
            text-align: left;
            text-decoration: none;
            background: rgba(255, 255, 255, 0.08);
            color: #ffffff;
            padding: 11px 14px;
            border-radius: 10px;
            margin-bottom: 8px;
            font-weight: 700;
            font-size: 14px;
            border: 1px solid rgba(255, 255, 255, 0.12);
        }
        .mp-nav-btn.active,
        .mp-nav-btn:hover {
            background: #ffffff;
            color: #065f46;
        }
        .mp-main {
            flex: 1;
            padding: 24px;
            max-width: 1140px;
        }
        .mp-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }
        .mp-stat-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px;
            box-shadow: 0 3px 10px rgba(15, 23, 42, 0.04);
        }
        .mp-stat-label {
            font-size: 12px;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
        }
        .mp-stat-val {
            font-size: 24px;
            font-weight: 800;
            color: #065f46;
            margin-top: 6px;
        }
        .mp-card {
            background: #ffffff;
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.06);
            border: 1px solid #e2e8f0;
        }
        .mp-card h2, .mp-card h3 {
            margin: 0 0 14px;
            color: #064e3b;
        }
        .mp-card h2 { font-size: 18px; }
        .mp-card h3 { font-size: 16px; margin-top: 18px; }
        .mp-label {
            display: block;
            font-weight: 700;
            font-size: 13px;
            margin-bottom: 6px;
            color: #1e293b;
        }
        .mp-input {
            width: 100%;
            max-width: 460px;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            margin-bottom: 14px;
        }
        .mp-input[readonly] {
            background: #f1f5f9;
            color: #475569;
        }
        .mp-btn-green {
            background: #047857;
            color: #ffffff;
            border: 0;
            padding: 9px 16px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }
        .mp-btn-blue {
            background: #0284c7;
            color: #ffffff;
            border: 0;
            padding: 9px 16px;
            border-radius: 8px;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }
        .mp-alert-ok {
            background: #dcfce7;
            color: #166534;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-weight: 700;
            border: 1px solid #86efac;
        }
        .mp-alert-err {
            background: #fee2e2;
            color: #991b1b;
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-weight: 700;
            border: 1px solid #fca5a5;
        }
        table.mp-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }
        table.mp-table th,
        table.mp-table td {
            padding: 10px 12px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            vertical-align: top;
        }
        table.mp-table th {
            background: #f8fafc;
            color: #0f172a;
            font-weight: 800;
        }
        @media (max-width: 780px) {
            .mp-topbar { flex-wrap: wrap; }
            .mp-topbar-spacer { display: none; }
            .mp-layout { flex-direction: column; }
            .mp-sidebar { width: 100%; }
        }
    
        .mp-mobile-toggle {
            display: none;
            background: #047857;
            color: #ffffff;
            border: 1px solid rgba(255,255,255,0.3);
            border-radius: 8px;
            padding: 8px 12px;
            font-size: 18px;
            font-weight: 800;
            cursor: pointer;
            line-height: 1;
        }
        @media (max-width: 900px) {
            .mp-mobile-toggle { display: inline-flex; align-items: center; justify-content: center; }
            .mp-sidebar { display: none; width: 100%; }
            .mp-sidebar.mp-open { display: block; }
        }

    </style>





<style>
/* mp-clean-mobile */
.mp-mobile-toggle {
  display: inline-flex !important;
  align-items: center !important;
  justify-content: center !important;
  background: #047857 !important;
  color: #ffffff !important;
  border: 1px solid rgba(255, 255, 255, 0.35) !important;
  border-radius: 8px !important;
  padding: 8px 12px !important;
  font-size: 18px !important;
  font-weight: 800 !important;
  cursor: pointer !important;
  line-height: 1 !important;
  flex-shrink: 0 !important;
}

.mp-sidebar {
  display: none !important;
  width: 270px !important;
  background: linear-gradient(180deg, #065f46, #064e3b) !important;
  color: #ffffff !important;
  padding: 18px 14px !important;
  flex-shrink: 0 !important;
}
.mp-sidebar.mp-open {
  display: flex !important;
  flex-direction: column !important;
}
.mp-sidebar img {
  display: block !important;
  margin: 0 auto 10px !important;
}

.mp-main {
  flex: 1 1 auto !important;
  width: 100% !important;
  max-width: 1040px !important;
  margin: 0 auto !important;
  padding: 20px 16px 32px !important;
}

.mp-sidebar .mp-nav-btn {
  display: flex !important;
  align-items: center !important;
  justify-content: space-between !important;
  gap: 10px !important;
  background: rgba(255, 255, 255, 0.10) !important;
  color: #ffffff !important;
  border: 1px solid rgba(255, 255, 255, 0.16) !important;
  border-radius: 10px !important;
  margin-bottom: 8px !important;
  padding: 11px 14px !important;
  font-weight: 700 !important;
  font-size: 14px !important;
  text-decoration: none !important;
}
.mp-sidebar .mp-nav-btn::after {
  content: "›";
  font-size: 18px;
  font-weight: 700;
  opacity: 0.85;
}
.mp-sidebar .mp-nav-btn:hover,
.mp-sidebar .mp-nav-btn.active {
  background: #ffffff !important;
  color: #065f46 !important;
}

@media (max-width: 900px) {
  html, body {
    width: 100% !important;
    max-width: 100vw !important;
    overflow-x: hidden !important;
  }
  .mp-layout {
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100vw !important;
  }
  .mp-sidebar {
    display: none !important;
    width: 100% !important;
    max-width: 100% !important;
  }
  .mp-sidebar.mp-open {
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
  }
  .mp-main {
    display: flex !important;
    flex-direction: column !important;
    gap: 14px !important;
    width: 100% !important;
    max-width: 100vw !important;
    margin: 0 !important;
    padding: 12px 10px 28px !important;
  }
  .mp-card {
    width: 100% !important;
    max-width: 100% !important;
    padding: 14px !important;
    border-radius: 12px !important;
    margin-bottom: 0 !important;
  }
  .mp-stats-grid {
    display: flex !important;
    flex-direction: column !important;
    gap: 10px !important;
  }
  .mp-stat-box {
    width: 100% !important;
  }
  .mp-input, select {
    width: 100% !important;
    max-width: 100% !important;
  }

  table.mp-table,
  table.mp-table thead,
  table.mp-table tbody,
  table.mp-table tr,
  table.mp-table th,
  table.mp-table td {
    display: block !important;
    width: 100% !important;
    max-width: 100% !important;
    box-sizing: border-box !important;
  }
  table.mp-table thead {
    display: none !important;
  }
  table.mp-table tr {
    background: #ffffff !important;
    border: 1px solid #cbd5e1 !important;
    border-radius: 10px !important;
    padding: 10px 12px !important;
    margin-bottom: 12px !important;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05) !important;
  }
  table.mp-table td {
    display: flex !important;
    justify-content: space-between !important;
    align-items: center !important;
    gap: 10px !important;
    border: 0 !important;
    border-bottom: 1px dashed #e2e8f0 !important;
    padding: 7px 2px !important;
    font-size: 13px !important;
    line-height: 1.4 !important;
    text-align: right !important;
    word-break: break-word !important;
  }
  table.mp-table td::before {
    content: attr(data-label);
    font-weight: 800;
    color: #065f46;
    text-align: left;
    flex-shrink: 0;
  }
  table.mp-table td:last-child {
    border-bottom: 0 !important;
    padding-top: 8px !important;
    justify-content: flex-start !important;
    flex-wrap: wrap !important;
  }
  table.mp-table td:last-child::before {
    margin-right: auto;
  }
  .mp-btn-green,
  .mp-btn-blue {
    padding: 6px 11px !important;
    font-size: 12px !important;
  }
}
</style>




<style>
/* mp-pro-left-drawer */
.mp-drawer-backdrop {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.45);
  z-index: 9990;
}
.mp-drawer-backdrop.active {
  display: block;
}

#mpSidebar.mp-pro-drawer {
  position: fixed !important;
  top: 0 !important;
  left: 0 !important;
  bottom: 0 !important;
  width: 285px !important;
  max-width: 85vw !important;
  height: 100vh !important;
  overflow-y: auto !important;
  background: linear-gradient(180deg, #065f46 0%, #064e3b 55%, #022c22 100%) !important;
  color: #ffffff !important;
  padding: 20px 16px 28px !important;
  box-shadow: 6px 0 28px rgba(0, 0, 0, 0.28) !important;
  z-index: 9999 !important;
  transform: translateX(-105%) !important;
  transition: transform 0.24s ease !important;
  display: flex !important;
  flex-direction: column !important;
}

#mpSidebar.mp-pro-drawer.open-left {
  transform: translateX(0) !important;
}

#mpSidebar.mp-pro-drawer img {
  max-width: 100% !important;
  border-radius: 12px !important;
  border: 2px solid rgba(255, 255, 255, 0.25) !important;
  box-shadow: 0 6px 18px rgba(0, 0, 0, 0.25) !important;
  margin: 0 auto 12px !important;
}

#mpSidebar.mp-pro-drawer .mp-nav-btn {
  display: flex !important;
  align-items: center !important;
  justify-content: space-between !important;
  gap: 10px !important;
  background: rgba(255, 255, 255, 0.12) !important;
  color: #ffffff !important;
  border: 1px solid rgba(255, 255, 255, 0.18) !important;
  border-radius: 10px !important;
  padding: 11px 14px !important;
  margin-bottom: 8px !important;
  font-weight: 700 !important;
  font-size: 14px !important;
  text-decoration: none !important;
  transition: background 0.18s ease, color 0.18s ease !important;
}

#mpSidebar.mp-pro-drawer .mp-nav-btn:hover,
#mpSidebar.mp-pro-drawer .mp-nav-btn.active {
  background: #ffffff !important;
  color: #065f46 !important;
}

.mp-main {
  width: 100% !important;
  max-width: 1080px !important;
  margin: 0 auto !important;
}
</style>
<style>
/* mp-mobile-header-polish */
@media (max-width: 900px) {
  .mp-topbar,
  header.mp-topbar {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    flex-wrap: nowrap !important;
    gap: 8px !important;
    padding: 10px 12px !important;
    background: linear-gradient(135deg, #065f46 0%, #047857 55%, #064e3b 100%) !important;
    box-shadow: 0 4px 16px rgba(6, 78, 59, 0.25) !important;
  }

  .mp-topbar #mpMenuToggle,
  .mp-topbar .mp-mobile-toggle {
    width: 38px !important;
    height: 38px !important;
    padding: 0 !important;
    border-radius: 10px !important;
    font-size: 17px !important;
    background: rgba(255, 255, 255, 0.16) !important;
    border: 1px solid rgba(255, 255, 255, 0.28) !important;
    color: #ffffff !important;
    flex-shrink: 0 !important;
  }

  .mp-topbar img {
    width: 34px !important;
    height: 34px !important;
    min-width: 34px !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    border: 2px solid rgba(255, 255, 255, 0.85) !important;
    margin: 0 !important;
    flex-shrink: 0 !important;
  }

  .mp-topbar h1,
  .mp-topbar .mp-brand-title,
  .mp-topbar .mp-title {
    font-size: 13.5px !important;
    line-height: 1.2 !important;
    font-weight: 800 !important;
    color: #ffffff !important;
    margin: 0 !important;
    letter-spacing: -0.2px !important;
  }

  .mp-topbar p,
  .mp-topbar .mp-brand-sub,
  .mp-topbar .mp-subtitle,
  .mp-topbar small {
    font-size: 10px !important;
    line-height: 1.15 !important;
    color: rgba(236, 253, 245, 0.88) !important;
    margin: 2px 0 0 !important;
  }

  .mp-topbar a[href*="logout"],
  .mp-topbar button[type="submit"],
  .mp-topbar .mp-logout-btn,
  .mp-topbar .logout-btn {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 7px 12px !important;
    border-radius: 999px !important;
    font-size: 11.5px !important;
    font-weight: 700 !important;
    line-height: 1 !important;
    white-space: nowrap !important;
    text-decoration: none !important;
    background: linear-gradient(135deg, #ef4444, #b91c1c) !important;
    color: #ffffff !important;
    border: 1px solid rgba(255, 255, 255, 0.25) !important;
    box-shadow: 0 3px 10px rgba(185, 28, 28, 0.35) !important;
    flex-shrink: 0 !important;
  }
}
</style>
<style>
/* mp-home-full-design */
body {
  background: linear-gradient(160deg, #ecfdf5 0%, #f0f9ff 48%, #f8fafc 100%) !important;
  color: #0f172a !important;
  font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif !important;
}

.mp-main {
  width: 100% !important;
  max-width: 1120px !important;
  margin: 0 auto !important;
  padding: 20px 16px 40px !important;
  box-sizing: border-box !important;
}

.mp-card {
  background: #ffffff !important;
  border: 1px solid #d1fae5 !important;
  border-top: 4px solid #059669 !important;
  border-radius: 16px !important;
  padding: 20px !important;
  margin-bottom: 18px !important;
  box-shadow: 0 8px 24px rgba(6, 78, 59, 0.08) !important;
  box-sizing: border-box !important;
}

.mp-card h2,
.mp-card h3 {
  color: #064e3b !important;
  font-weight: 800 !important;
  margin-top: 0 !important;
  margin-bottom: 12px !important;
}

.mp-stats-grid {
  display: grid !important;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)) !important;
  gap: 14px !important;
  margin-bottom: 18px !important;
}

.mp-stat-box {
  background: linear-gradient(135deg, #065f46 0%, #047857 65%, #0f766e 100%) !important;
  color: #ffffff !important;
  border-radius: 14px !important;
  padding: 18px 16px !important;
  box-shadow: 0 8px 20px rgba(4, 120, 87, 0.22) !important;
  border: 1px solid rgba(255, 255, 255, 0.18) !important;
}

.mp-stat-box:nth-child(2n) {
  background: linear-gradient(135deg, #0f766e 0%, #0284c7 100%) !important;
  box-shadow: 0 8px 20px rgba(2, 132, 199, 0.2) !important;
}

.mp-stat-box:nth-child(3n) {
  background: linear-gradient(135deg, #047857 0%, #65a30d 100%) !important;
  box-shadow: 0 8px 20px rgba(101, 163, 13, 0.2) !important;
}

.mp-stat-box * {
  color: #ffffff !important;
}

.mp-btn-green {
  background: linear-gradient(135deg, #059669, #047857) !important;
  color: #ffffff !important;
  border: 0 !important;
  border-radius: 10px !important;
  padding: 9px 15px !important;
  font-weight: 700 !important;
  box-shadow: 0 4px 12px rgba(5, 150, 105, 0.25) !important;
}

.mp-btn-blue {
  background: linear-gradient(135deg, #0284c7, #0369a1) !important;
  color: #ffffff !important;
  border: 0 !important;
  border-radius: 10px !important;
  padding: 9px 15px !important;
  font-weight: 700 !important;
  box-shadow: 0 4px 12px rgba(2, 132, 199, 0.25) !important;
}

@media (max-width: 900px) {
  .mp-main {
    padding: 12px 10px 32px !important;
  }
  .mp-card {
    padding: 15px !important;
    border-radius: 14px !important;
  }
  .mp-stats-grid {
    display: grid !important;
    grid-template-columns: 1fr !important;
    gap: 12px !important;
  }
  .mp-stat-box {
    width: 100% !important;
    box-sizing: border-box !important;
  }
}
</style>
</head>
<body class="dh-body">
    <header class="mp-topbar">
        <button type="button" class="mp-mobile-toggle" id="mpMenuToggle" aria-label="Toggle Menu">&#9776;</button>
        <div class="mp-topbar-spacer"></div>
        <div class="mp-brand-center">
            <img src="../assets/motta_logo.jpg" alt="Motta Polytechnic Logo" onerror="this.style.display='none'">
            <h1 class="mp-brand-title">Motta Polytechnic College — Student Portal</h1>
            <div class="mp-brand-sub">Official Student Academic System</div>
        </div>
        <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </header>

    <div class="mp-layout">
        <aside class="mp-sidebar" id="mpSidebar">
            <?php mpRenderSidebarCircle($studentInfo["full_name"], $studentInfo["profile_photo"], "#f59e0b"); ?>
            <div class="mp-sidebar-name"><?php echo htmlspecialchars($studentInfo["full_name"]); ?></div>

            <a href="student_dashboard.php?tab=home" class="mp-nav-btn <?php echo $activeTab === 'home' ? 'active' : ''; ?>">Home Page</a>
            <a href="student_dashboard.php?tab=results" class="mp-nav-btn <?php echo $activeTab === 'results' ? 'active' : ''; ?>">1. Results &amp; CGPA</a>
            <a href="student_dashboard.php?tab=profile" class="mp-nav-btn <?php echo $activeTab === 'profile' ? 'active' : ''; ?>">2. Profile &amp; Password</a>
        </aside>

        <main class="mp-main">
            <?php if ($mpNotice !== ""): ?>
                <div class="mp-alert-ok"><?php echo htmlspecialchars($mpNotice); ?></div>
            <?php endif; ?>
            <?php if ($mpError !== ""): ?>
                <div class="mp-alert-err"><?php echo htmlspecialchars($mpError); ?></div>
            <?php endif; ?>

            <?php mpRenderProfileDrawer($studentInfo["full_name"], $studentInfo["profile_photo"], false); ?>

            <?php if ($activeTab === "home"): ?>
                <div class="mp-card">
                    <h2>Welcome, <?php echo htmlspecialchars($studentInfo["full_name"]); ?></h2>
                    <p style="margin:0;color:#475569;">
                        <?php if ($studentInfo["dept_name"] !== ""): ?>
                            Department: <strong><?php echo htmlspecialchars($studentInfo["dept_name"]); ?></strong> &nbsp;|&nbsp;
                        <?php endif; ?>
                        <?php if ($studentInfo["year_level"] !== ""): ?>
                            Term: <strong><?php echo htmlspecialchars($studentInfo["year_level"] . " • " . $studentInfo["semester"] . ($studentInfo["section"] !== "" ? " • " . $studentInfo["section"] : "")); ?></strong> &nbsp;|&nbsp;
                        <?php endif; ?>
                        Courses this semester: <strong><?php echo count($studentCourses); ?></strong>
                    </p>
                </div>

                <div class="mp-stats-grid">
                    <div class="mp-stat-box">
                        <div class="mp-stat-label">Courses This Semester</div>
                        <div class="mp-stat-val"><?php echo count($studentCourses); ?></div>
                    </div>
                    <div class="mp-stat-box">
                        <div class="mp-stat-label">Results Received</div>
                        <div class="mp-stat-val"><?php echo count(array_filter($enrollments, function ($__e) { return !empty($__e["_graded"]); })); ?></div>
                    </div>
                    <div class="mp-stat-box">
                        <div class="mp-stat-label">Current CGPA</div>
                        <div class="mp-stat-val"><?php echo number_format($cgpa, 2); ?></div>
                    </div>
                </div>

            <?php elseif ($activeTab === "results"): ?>
                <div class="mp-card">
                    <h2>Results &amp; CGPA (Current CGPA: <?php echo number_format($cgpa, 2); ?>)</h2>
                    <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">
                        <input type="hidden" name="tab" value="results">
                        <select name="year" class="mp-input" style="max-width:180px;margin-bottom:0;">
                            <option value="">All Years</option>
                            <?php foreach (["1st Year", "2nd Year", "3rd Year", "4th Year"] as $yr): ?>
                                <option value="<?php echo htmlspecialchars($yr); ?>" <?php echo $yearFilter === $yr ? "selected" : ""; ?>><?php echo htmlspecialchars($yr); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="semester" class="mp-input" style="max-width:180px;margin-bottom:0;">
                            <option value="">All Semesters</option>
                            <option value="1st Semester" <?php echo $semFilter === "1st Semester" ? "selected" : ""; ?>>1st Semester</option>
                            <option value="2nd Semester" <?php echo $semFilter === "2nd Semester" ? "selected" : ""; ?>>2nd Semester</option>
                        </select>
                        <button type="submit" class="mp-btn-green">Filter</button>
                    </form>

                    <div style="width:100%;overflow-x:auto;"><div style="width:100%;overflow-x:auto;"><table class="mp-table">
                        <thead>
                            <tr>
                                <th>Course</th>
                                <th>Year &amp; Semester</th>
                                <th>Mid (20)</th>
                                <th>Assign (20)</th>
                                <th>Final (40)</th>
                                <th>Proj (20)</th>
                                <th>Total</th>
                                <th>Grade</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($enrollments)): ?>
                                <tr><td colspan="8">No course records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($enrollments as $en):
                                    $sc = min(100.0, (float)($en["score"] ?? 0));
                                    [$lg] = mpScoreToGradePoint($sc);
                                    if (trim((string)($en["grade"] ?? "")) !== "") { $lg = (string)$en["grade"]; }
                                ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars(($en["course_code"] ?? "") . " - " . ($en["course_title"] ?? "")); ?></td>
                                        <td><?php echo htmlspecialchars(($en["year_level"] ?? "") . " / " . ($en["semester"] ?? "")); ?></td>
                                        <?php if (empty($en["_graded"])): ?>
                                        <td colspan="6" style="color:#92400e;font-weight:700;">Pending &mdash; result not entered yet</td>
                                        <?php else: ?>
                                        <td><?php echo htmlspecialchars((string)($en["mid_score"] ?? 0)); ?></td>
                                        <td><?php echo htmlspecialchars((string)($en["assignment_score"] ?? 0)); ?></td>
                                        <td><?php echo htmlspecialchars((string)($en["final_score"] ?? 0)); ?></td>
                                        <td><?php echo htmlspecialchars((string)($en["project_score"] ?? 0)); ?></td>
                                        <td><strong><?php echo htmlspecialchars((string)$sc); ?></strong></td>
                                        <td><strong><?php echo htmlspecialchars($lg); ?></strong></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table></div></div>
                </div>
            <?php else: ?>
                <div class="mp-card">
                    <h2>Edit Student Profile &amp; Photo</h2>
                    <form method="POST" enctype="multipart/form-data">
                        <label class="mp-label" for="student_photo">Profile Photo (PC or Mobile)</label>
                        <input type="file" id="student_photo" name="student_photo" accept="image/*" class="mp-input">

                        <label class="mp-label" for="stu_full_name">Full Name (Read-Only)</label>
                        <input type="text" id="stu_full_name" value="<?php echo htmlspecialchars($studentInfo["full_name"]); ?>" readonly class="mp-input">

                        <label class="mp-label" for="stu_email">Email (Read-Only)</label>
                        <input type="text" id="stu_email" value="<?php echo htmlspecialchars($studentInfo["email"]); ?>" readonly class="mp-input">

                        <button type="submit" name="mp_student_photo_save" class="mp-btn-green">Save Photo</button>
                    </form>
                </div>

                <div class="mp-card">
                    <h2>Change Password</h2>
                    <form method="POST">
                        <label class="mp-label" for="new_password">New Password (min 4 chars)</label>
                        <input type="password" id="new_password" name="new_password" placeholder="Enter new password" class="mp-input" required>

                        <label class="mp-label" for="confirm_password">Confirm New Password</label>
                        <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter new password" class="mp-input" required>

                        <button type="submit" name="change_password" class="mp-btn-blue">Change Password</button>
                    </form>
                </div>
            <?php endif; ?>
        </main>
    </div>

<script>
(function() {
    var btn = document.getElementById("mpMenuToggle");
    var sb  = document.getElementById("mpSidebar");
    function syncViewport() {
        if (!sb) return;
        if (window.innerWidth > 900) {
            sb.classList.add("mp-open");
            sb.style.display = "";
        }
    }
    if (btn && sb) {
        btn.addEventListener("click", function() {
            sb.classList.toggle("mp-open");
            if (sb.classList.contains("mp-open")) {
                sb.style.display = "block";
            } else {
                sb.style.display = "none";
            }
        });
    }
    window.addEventListener("resize", syncViewport);
    syncViewport();
})();
</script>
<script>
/* mp-clean-label-helper */
(function() {
  document.querySelectorAll('table.mp-table').forEach(function(tbl) {
    var headers = Array.prototype.slice.call(tbl.querySelectorAll('thead th')).map(function(th) {
      return (th.textContent || '').trim();
    });
    tbl.querySelectorAll('tbody tr').forEach(function(tr) {
      Array.prototype.slice.call(tr.children).forEach(function(td, idx) {
        if (!td.getAttribute('data-label') && headers[idx]) {
          td.setAttribute('data-label', headers[idx]);
        }
      });
    });
  });
})();
</script>





<script>
/* mp-drawer-clean */
(function () {
  var openState = false;

  function applyDrawerState() {
    var side = document.getElementById('mpSidebar');
    if (!side) return;
    if (openState) {
      side.classList.add('mp-open');
      side.style.setProperty('display', 'flex', 'important');
      side.style.setProperty('flex-direction', 'column', 'important');
    } else {
      side.classList.remove('mp-open');
      side.style.setProperty('display', 'none', 'important');
    }
  }

  function onReady() {
    openState = false;
    applyDrawerState();

    document.addEventListener('click', function (e) {
      var target = e.target;
      var tgl = target && target.closest ? target.closest('#mpMenuToggle, .mp-mobile-toggle') : null;
      if (tgl) {
        e.preventDefault();
        openState = !openState;
        applyDrawerState();
      }
    }, true);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', onReady);
  } else {
    onReady();
  }
})();
</script>
<script>
/* mp-pro-left-drawer */
(function () {
  var isOpen = false;
  var backdrop = null;

  function ensureBackdrop() {
    if (!backdrop) {
      backdrop = document.createElement('div');
      backdrop.className = 'mp-drawer-backdrop';
      backdrop.addEventListener('click', function () {
        isOpen = false;
        syncDrawer();
      });
      document.body.appendChild(backdrop);
    }
  }

  function syncDrawer() {
    var side = document.getElementById('mpSidebar');
    ensureBackdrop();
    if (!side) return;
    side.classList.add('mp-pro-drawer');
    side.style.removeProperty('display');
    if (isOpen) {
      side.classList.add('open-left');
      backdrop.classList.add('active');
    } else {
      side.classList.remove('open-left');
      backdrop.classList.remove('active');
    }
  }

  function initLeftDrawer() {
    isOpen = false;
    syncDrawer();
    document.addEventListener('click', function (e) {
      var tgl = e.target && e.target.closest ? e.target.closest('#mpMenuToggle, .mp-mobile-toggle') : null;
      if (tgl) {
        e.preventDefault();
        isOpen = !isOpen;
        syncDrawer();
      }
    }, true);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initLeftDrawer);
  } else {
    initLeftDrawer();
  }
})();
</script>
<!-- MP_STUDENT_MOBILE_CARD_STYLE -->
<style>
@media (max-width: 768px) {
    .mp-main,
    .mp-content,
    .mp-grid,
    main {
        display: flex !important;
        flex-direction: column !important;
        gap: 14px !important;
        width: 100% !important;
        max-width: 100% !important;
    }
    .mp-result-card,
    .mp-mobile-card,
    .card {
        width: 100% !important;
        max-width: 100% !important;
        border-radius: 12px !important;
    }
}
</style>
<!-- /MP_STUDENT_MOBILE_CARD_STYLE -->
</body>
</html>