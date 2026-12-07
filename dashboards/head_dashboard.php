<?php

$__mp_profile_msg = '';
$__mp_profile_err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mp_update_profile_account'])) {
    $__uid = (int)($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
    if ($__uid <= 0 && isset($conn) && $conn instanceof mysqli) {
        $__ur = $conn->query("SELECT id FROM users WHERE role = 'department_head' ORDER BY id ASC LIMIT 1");
        if ($__ur && $__uRow = $__ur->fetch_assoc()) {
            $__uid = (int)$__uRow['id'];
        }
    }

    if ($__uid > 0 && isset($conn) && $conn instanceof mysqli) {
        // 1. Handle profile photo upload if provided
        if (!empty($_FILES['mp_profile_photo']['name']) && (int)$_FILES['mp_profile_photo']['error'] === UPLOAD_ERR_OK) {
            $__tmp = $_FILES['mp_profile_photo']['tmp_name'];
            $__orig = basename((string)$_FILES['mp_profile_photo']['name']);
            $__ext = strtolower(pathinfo($__orig, PATHINFO_EXTENSION));
            $__allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            if (in_array($__ext, $__allowed, true)) {
                $__upDir = __DIR__ . '/../uploads/profiles';
                if (!is_dir($__upDir)) {
                    @mkdir($__upDir, 0775, true);
                }
                $__newName = 'dh_' . $__uid . '_' . time() . '.' . $__ext;
                $__dest = $__upDir . '/' . $__newName;
                if (@move_uploaded_file($__tmp, $__dest)) {
                    $__relPath = 'uploads/profiles/' . $__newName;
                    $__stP = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                    if ($__stP) {
                        $__stP->bind_param("si", $__relPath, $__uid);
                        $__stP->execute();
                        $__stP->close();
                        $_SESSION['profile_photo'] = $__relPath;
                        $__mp_profile_msg = 'Profile photo updated successfully.';
                    }
                } else {
                    $__mp_profile_err = 'Failed to save uploaded photo.';
                }
            } else {
                $__mp_profile_err = 'Allowed photo types: JPG, JPEG, PNG, GIF, WEBP.';
            }
        }

        // 2. Handle password update if new password provided
        $__newPass = (string)($_POST['mp_new_password'] ?? '');
        $__confPass = (string)($_POST['mp_confirm_password'] ?? '');
        if ($__newPass !== '' || $__confPass !== '') {
            if (strlen($__newPass) < 4) {
                $__mp_profile_err = 'New password must be at least 4 characters.';
            } elseif ($__newPass !== $__confPass) {
                $__mp_profile_err = 'New password and confirmation do not match.';
            } else {
                $__hash = password_hash($__newPass, PASSWORD_DEFAULT);
                $__stW = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                if ($__stW) {
                    $__stW->bind_param("si", $__hash, $__uid);
                    $__stW->execute();
                    $__stW->close();
                    $__mp_profile_msg = ($__mp_profile_msg !== '' ? $__mp_profile_msg . ' ' : '') . 'Password updated successfully.';
                }
            }
        }
    }
}


if (!function_exists('mp_get_student_year_sem_map')) {
    function mp_get_student_year_sem_map(mysqli $conn): array {
        $map = [];
        $sql = "SELECT e.student_id, c.year_level, c.semester
                FROM enrollments e
                INNER JOIN courses c ON c.id = e.course_id
                ORDER BY e.id DESC";
        $res = $conn->query($sql);
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $sid = (int)($r['student_id'] ?? 0);
                if ($sid > 0 && !isset($map[$sid])) {
                    $yr = trim((string)($r['year_level'] ?? ''));
                    $sm = trim((string)($r['semester'] ?? ''));
                    if ($yr !== '' || $sm !== '') {
                        $map[$sid] = [
                            'year' => $yr !== '' ? $yr : '-',
                            'semester' => $sm !== '' ? $sm : '-',
                        ];
                    }
                }
            }
        }
        return $map;
    }
}


// Resolve student Year & Semester from enrollments + courses (with users fallback)
if (!function_exists('mp_resolve_student_term')) {
    function mp_resolve_student_term(mysqli $conn, array $studentRow): array {
        $yearVal = trim((string)($studentRow['year_level'] ?? $studentRow['year'] ?? ''));
        $semVal  = trim((string)($studentRow['semester'] ?? $studentRow['sem'] ?? ''));

        if ($yearVal !== '' && $semVal !== '') {
            return [$yearVal, $semVal];
        }

        $sid = (int)($studentRow['student_id'] ?? $studentRow['user_id'] ?? $studentRow['id'] ?? 0);
        if ($sid > 0) {
            $sql = "SELECT c.year_level, c.semester
                    FROM enrollments e
                    INNER JOIN courses c ON c.id = e.course_id
                    WHERE e.student_id = ?
                    ORDER BY e.id DESC LIMIT 1";
            $st = $conn->prepare($sql);
            if ($st) {
                $st->bind_param("i", $sid);
                $st->execute();
                $rs = $st->get_result();
                if ($rs && $row = $rs->fetch_assoc()) {
                    if ($yearVal === '' && !empty($row['year_level'])) {
                        $yearVal = trim((string)$row['year_level']);
                    }
                    if ($semVal === '' && !empty($row['semester'])) {
                        $semVal = trim((string)$row['semester']);
                    }
                }
                $st->close();
            }
        }

        return [
            $yearVal !== '' ? $yearVal : '-',
            $semVal  !== '' ? $semVal  : '-',
        ];
    }
}


session_start();
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/profile_edit_helper.php";

$roleLower = strtolower(trim((string)($_SESSION["role"] ?? "")));
if (empty($_SESSION["user_id"]) || !in_array($roleLower, ["head", "department_head", "dept_head"], true)) {
    header("Location: ../login.php");
    exit;
}

$headId = (int)$_SESSION["user_id"];
$msg = "";
$err = "";
mpEnsureProfileSchema($conn);
mpHandleProfileUpdate($conn, $headId, $msg, $err);
$deptId = (int)($_SESSION["department_id"] ?? 0);
$msg = "";
$err = "";

$validTabs = ["home", "students", "results", "courses_lecturers"];
$reqTab = strtolower(trim((string)($_POST["active_tab"] ?? ($_GET["tab"] ?? "home"))));
$activeTab = in_array($reqTab, $validTabs, true) ? $reqTab : "home";

$reqResSub = strtolower(trim((string)($_POST["res_sub"] ?? ($_GET["res_sub"] ?? "pending"))));
$resSub = in_array($reqResSub, ["pending", "history"], true) ? $reqResSub : "pending";

function dhColExists(mysqli $conn, string $table, string $col): bool {
    $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$col}'");
    return ($res && $res->num_rows > 0);
}

function dhGenerateCode(string $title, string $yearVal): string {
    $words = preg_split('/[^A-Za-z0-9]+/', strtoupper($title), -1, PREG_SPLIT_NO_EMPTY);
    $prefix = "";
    if (!empty($words)) {
        if (count($words) >= 2) {
            $prefix = substr($words[0], 0, 2) . substr($words[1], 0, 2);
        } else {
            $prefix = substr($words[0], 0, 4);
        }
    }
    if (strlen($prefix) < 2) {
        $prefix = "CRS";
    }
    $yrNum = preg_match('/([1-4])/', $yearVal, $m) ? $m[1] : "1";
    return $prefix . $yrNum . rand(10, 99);
}

function dhCalcGrade(float $total): string {
    $t = min(100.0, max(0.0, $total));
    if ($t >= 90) return "A+";
    if ($t >= 85) return "A";
    if ($t >= 80) return "A-";
    if ($t >= 75) return "B+";
    if ($t >= 70) return "B";
    if ($t >= 65) return "B-";
    if ($t >= 60) return "C+";
    if ($t >= 50) return "C";
    if ($t >= 45) return "C-";
    if ($t >= 40) return "D";
    return "F";
}

$hasCourseCode = dhColExists($conn, "courses", "code");
$hasCourseYear = dhColExists($conn, "courses", "year_level");
$hasCourseSem  = dhColExists($conn, "courses", "semester");
$hasCourseDept = dhColExists($conn, "courses", "department_id");
$hasCourseLec  = dhColExists($conn, "courses", "lecturer_id");

$hasUserYear   = dhColExists($conn, "users", "year_level");
$hasUserSem    = dhColExists($conn, "users", "semester");
$hasUserDept   = dhColExists($conn, "users", "department_id");

$hasProjectCol = dhColExists($conn, "enrollments", "project_score");
$hasApprovedAt = dhColExists($conn, "enrollments", "approved_at");
$hasApprovedBy = dhColExists($conn, "enrollments", "approved_by");

$yearsList = ["1st Year", "2nd Year", "3rd Year", "4th Year"];
$semsList  = ["1st Semester", "2nd Semester"];

// Add Course
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_course"])) {
    $title     = trim((string)($_POST["title"] ?? ""));
    $codeVal   = strtoupper(trim((string)($_POST["course_code"] ?? "")));
    $yearVal   = trim((string)($_POST["year_level"] ?? "1st Year"));
    $semVal    = trim((string)($_POST["semester"] ?? "1st Semester"));
    $activeTab = "courses_lecturers";

    if ($title === "") {
        $err = "Course title is required.";
    } else {
        if ($codeVal === "") {
            $codeVal = dhGenerateCode($title, $yearVal);
        }

        $cols  = ["title"];
        $vals  = [$title];
        $types = "s";

        if ($hasCourseCode) { $cols[] = "code";          $vals[] = $codeVal; $types .= "s"; }

// Ensure valid department_id before inserting into courses
$mp_valid_dept_id = 0;
if (isset($_SESSION['department_id']) && (int)$_SESSION['department_id'] > 0) {
    $mp_valid_dept_id = (int)$_SESSION['department_id'];
} elseif (isset($department_id) && (int)$department_id > 0) {
    $mp_valid_dept_id = (int)$department_id;
}
if (isset($conn) && $conn instanceof mysqli) {
    if ($mp_valid_dept_id > 0) {
        $chkStmt = $conn->prepare("SELECT id FROM departments WHERE id = ? LIMIT 1");
        if ($chkStmt) {
            $chkStmt->bind_param("i", $mp_valid_dept_id);
            try { $chkStmt->execute(); } catch (mysqli_sql_exception $e) { $courseError = "Unable to save course: please verify your department assignment (" . $e->getMessage() . ")"; }
            $chkRes = $chkStmt->get_result();
            if (!$chkRes || $chkRes->num_rows === 0) {
                $mp_valid_dept_id = 0;
            }
            $chkStmt->close();
        }
    }
    if ($mp_valid_dept_id <= 0) {
        $fbRes = $conn->query("SELECT id FROM departments ORDER BY id ASC LIMIT 1");
        if ($fbRes && $fbRow = $fbRes->fetch_assoc()) {
            $mp_valid_dept_id = (int)$fbRow['id'];
        }
    }
}
if ($mp_valid_dept_id > 0) {
    $department_id = $mp_valid_dept_id;
    $_SESSION['department_id'] = $mp_valid_dept_id;
}

        if ($hasCourseYear) { $cols[] = "year_level";    $vals[] = $yearVal; $types .= "s"; }
        if ($hasCourseSem)  { $cols[] = "semester";      $vals[] = $semVal;  $types .= "s"; }
        if ($hasCourseDept && $deptId > 0) { $cols[] = "department_id"; $vals[] = $deptId; $types .= "i"; }

        $placeholders = implode(", ", array_fill(0, count($cols), "?"));
        $colList      = implode(", ", $cols);
        $st = $conn->prepare("INSERT INTO courses ({$colList}) VALUES ({$placeholders})");
        if ($st) {
            $st->bind_param($types, ...$vals);
            if ($st->execute()) {
                $msg = "Course '{$title}' ({$codeVal}) added for {$yearVal} - {$semVal}.";
            } else {
                $err = "Failed to add course.";
            }
            $st->close();
        }
    }
}

// Edit / Update Course
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_course"])) {
    $courseId  = (int)($_POST["course_id"] ?? 0);
    $title     = trim((string)($_POST["edit_title"] ?? ""));
    $codeVal   = strtoupper(trim((string)($_POST["edit_code"] ?? "")));
    $yearVal   = trim((string)($_POST["edit_year"] ?? "1st Year"));
    $semVal    = trim((string)($_POST["edit_sem"] ?? "1st Semester"));
    $activeTab = "courses_lecturers";

    if ($courseId <= 0 || $title === "") {
        $err = "Valid course and title are required to update.";
    } else {
        if ($codeVal === "") {
            $codeVal = dhGenerateCode($title, $yearVal);
        }

        $sets   = ["title = ?"];
        $params = [$title];
        $types  = "s";

        if ($hasCourseCode) { $sets[] = "code = ?";       $params[] = $codeVal; $types .= "s"; }
        if ($hasCourseYear) { $sets[] = "year_level = ?"; $params[] = $yearVal; $types .= "s"; }
        if ($hasCourseSem)  { $sets[] = "semester = ?";   $params[] = $semVal;  $types .= "s"; }

        $where = "id = ?";
        $params[] = $courseId;
        $types .= "i";

        if ($hasCourseDept && $deptId > 0) {
            $where .= " AND department_id = ?";
            $params[] = $deptId;
            $types .= "i";
        }

        $st = $conn->prepare("UPDATE courses SET " . implode(", ", $sets) . " WHERE {$where}");
        if ($st) {
            $st->bind_param($types, ...$params);
            if ($st->execute()) {
                $msg = "Course '{$title}' ({$codeVal}) updated successfully.";
            } else {
                $err = "Failed to update course.";
            }
            $st->close();
        }
    }
}

// Delete Course
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["delete_course"])) {
    $courseId  = (int)($_POST["course_id"] ?? 0);
    $activeTab = "courses_lecturers";

    if ($courseId > 0) {
        $delEnroll = $conn->prepare("DELETE FROM enrollments WHERE course_id = ?");
        if ($delEnroll) {
            $delEnroll->bind_param("i", $courseId);
            try { $delEnroll->execute(); } catch (mysqli_sql_exception $e) { $courseError = "Unable to save course: please verify your department assignment (" . $e->getMessage() . ")"; }
            $delEnroll->close();
        }

        $where = "id = ?";
        $params = [$courseId];
        $types = "i";
        if ($hasCourseDept && $deptId > 0) {
            $where .= " AND department_id = ?";
            $params[] = $deptId;
            $types .= "i";
        }
        $st = $conn->prepare("DELETE FROM courses WHERE {$where}");
        if ($st) {
            $st->bind_param($types, ...$params);
            if ($st->execute()) {
                $msg = "Course deleted successfully.";
            } else {
                $err = "Failed to delete course.";
            }
            $st->close();
        }
    }
}

// Save Edited Student Result by Head (Before Sending / Approving)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["save_edit_result"])) {
    $enrollId  = (int)($_POST["enrollment_id"] ?? 0);
    $mid       = (float)($_POST["mid_score"] ?? 0);
    $asg       = (float)($_POST["assignment_score"] ?? 0);
    $finalSc   = (float)($_POST["final_score"] ?? 0);
    $proj      = (float)($_POST["project_score"] ?? 0);
    $activeTab = "results";
    $resSub    = "pending";

    if ($enrollId > 0) {
        $mid     = min(20.0, max(0.0, round($mid, 2)));
        $asg     = min(20.0, max(0.0, round($asg, 2)));
        $finalSc = min(40.0, max(0.0, round($finalSc, 2)));
        $proj    = min(20.0, max(0.0, round($proj, 2)));

        $total = min(100.0, round($mid + $asg + $finalSc + $proj, 2));
        $grade = dhCalcGrade($total);

        $sqlUp = "UPDATE enrollments SET mid_score = ?, assignment_score = ?, final_score = ?";
        $params = [$mid, $asg, $finalSc];
        $types  = "ddd";

        if ($hasProjectCol) {
            $sqlUp .= ", project_score = ?";
            $params[] = $proj;
            $types .= "d";
        }

        $sqlUp .= ", score = ?, grade = ? WHERE id = ?";
        $params[] = $total;
        $params[] = $grade;
        $params[] = $enrollId;
        $types .= "dsi";

        $st = $conn->prepare($sqlUp);
        if ($st) {
            $st->bind_param($types, ...$params);
            if ($st->execute()) {
                $msg = "Student result updated ({$total} / 100, Grade {$grade}). Ready to Approve & Send to Admin.";
            } else {
                $err = "Failed to update student result.";
            }
            $st->close();
        }
    }
}

// Approve Result -> Moves to Locked History & Publishes to Student & Admin
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["approve_result"])) {
    $enrollId  = (int)($_POST["enrollment_id"] ?? 0);
    $activeTab = "results";
    $resSub    = "history";

    if ($enrollId > 0) {
        $sqlUp = "UPDATE enrollments SET grade_status = 'approved'";
        if ($hasApprovedAt) { $sqlUp .= ", approved_at = NOW()"; }
        if ($hasApprovedBy) { $sqlUp .= ", approved_by = " . (int)$headId; }
        $sqlUp .= " WHERE id = ?";

        $st = $conn->prepare($sqlUp);
        if ($st) {
            $st->bind_param("i", $enrollId);
            if ($st->execute()) {
                $msg = "Result approved, locked in History, and sent to Student and Admin.";
            } else {
                $err = "Failed to approve result.";
            }
            $st->close();
        }
    }
}

$headInfo = [
    "full_name" => (string)($_SESSION["full_name"] ?? "Department Head"),
    "email"     => "",
    "dept_name" => "Department",
    "profile_photo" => (string)($_SESSION["profile_photo"] ?? "")
];
$hSql = "SELECT u.full_name, u.email, u.profile_photo";
$hSql .= $hasUserDept ? ", COALESCE(d.name, 'Department') AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id WHERE u.id = ? LIMIT 1" : ", 'Department' AS dept_name FROM users u WHERE u.id = ? LIMIT 1";
$hSt = $conn->prepare($hSql);
if ($hSt) {
    $hSt->bind_param("i", $headId);
    $hSt->execute();
    $hR = $hSt->get_result();
    if ($hRow = $hR->fetch_assoc()) {
        $headInfo["full_name"] = (string)$hRow["full_name"];
        $headInfo["email"]     = (string)$hRow["email"];
        $headInfo["dept_name"] = (string)$hRow["dept_name"];
        $headInfo["profile_photo"] = (string)($hRow["profile_photo"] ?? "");
    }
    $hSt->close();

/* MP_PROFILE_HANDLER_START */
$__mp_profile_msg = '';
$__mp_profile_err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mp_update_profile_account'])) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $__uid = (int)($headId ?? $_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);
    if ($__uid <= 0 && isset($conn) && $conn instanceof mysqli) {
        $__r = $conn->query("SELECT id FROM users WHERE role = 'department_head' ORDER BY id ASC LIMIT 1");
        if ($__r && $__row = $__r->fetch_assoc()) {
            $__uid = (int)$__row['id'];
        }
    }

    if ($__uid > 0 && isset($conn) && $conn instanceof mysqli) {
        $__did = false;

        if (!empty($_FILES['mp_profile_photo']['name'])) {
            $__err = (int)($_FILES['mp_profile_photo']['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($__err === UPLOAD_ERR_OK) {
                $__ext = strtolower(pathinfo((string)$_FILES['mp_profile_photo']['name'], PATHINFO_EXTENSION));
                if (in_array($__ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                    $__dir = __DIR__ . '/../uploads/profiles';
                    if (!is_dir($__dir)) {
                        @mkdir($__dir, 0777, true);
                    }
                    $__fname = 'dh_' . $__uid . '_' . time() . '.' . $__ext;
                    $__full = $__dir . '/' . $__fname;
                    if (@move_uploaded_file($_FILES['mp_profile_photo']['tmp_name'], $__full) || @copy($_FILES['mp_profile_photo']['tmp_name'], $__full)) {
                        @chmod($__full, 0644);
                        $__dbPath = '../uploads/profiles/' . $__fname;
                        $__st = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                        if ($__st) {
                            $__st->bind_param("si", $__dbPath, $__uid);
                            $__st->execute();
                            $__st->close();
                        }
                        $_SESSION['profile_photo'] = $__dbPath;
                        if (isset($headInfo) && is_array($headInfo)) {
                            $headInfo['profile_photo'] = $__dbPath;
                        }
                        $__did = true;
                        $__mp_profile_msg = 'Profile photo updated.';
                    } else {
                        $__mp_profile_err = 'Failed to save uploaded image file.';
                    }
                } else {
                    $__mp_profile_err = 'Allowed formats: JPG, JPEG, PNG, GIF, WEBP.';
                }
            } elseif ($__err !== UPLOAD_ERR_NO_FILE) {
                $__mp_profile_err = 'Upload error: ' . $__err;
            }
        }

        $__p1 = (string)($_POST['mp_new_password'] ?? '');
        $__p2 = (string)($_POST['mp_confirm_password'] ?? '');
        if ($__p1 !== '' || $__p2 !== '') {
            if (strlen($__p1) < 4) {
                $__mp_profile_err = 'New password must be at least 4 characters.';
            } elseif ($__p1 !== $__p2) {
                $__mp_profile_err = 'Passwords do not match.';
            } else {
                $__hash = password_hash($__p1, PASSWORD_DEFAULT);
                $__st2 = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                if ($__st2) {
                    $__st2->bind_param("si", $__hash, $__uid);
                    $__st2->execute();
                    $__st2->close();
                    $__did = true;
                    $__mp_profile_msg = ($__mp_profile_msg !== '' ? $__mp_profile_msg . ' ' : '') . 'Password updated.';
                }
            }
        }

        if (!$__did && $__mp_profile_err === '') {
            $__mp_profile_err = 'Select a photo or enter a new password.';
        }
    }
}
/* MP_PROFILE_HANDLER_END */

}

// "Section" (Section 1 - 5) separates classes inside the same Department / Year / Semester.
try {
    $__sc = $conn->query("SHOW COLUMNS FROM users LIKE 'section'");
    if ($__sc && $__sc->num_rows === 0) {
        $conn->query("ALTER TABLE users ADD COLUMN section VARCHAR(20) NULL DEFAULT NULL AFTER semester");
    }
} catch (Throwable $__e) { /* see phpMyAdmin note */ }
$__sc2 = $conn->query("SHOW COLUMNS FROM users LIKE 'section'");
$hasUserSec = ($__sc2 && $__sc2->num_rows > 0);
$secsList = ['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'];
$stuSec = trim((string)($_GET["stu_sec"] ?? ""));
$resSec = trim((string)($_GET["res_sec"] ?? ""));
$lecSec = trim((string)($_GET["lec_sec"] ?? ""));
if (!in_array($stuSec, $secsList, true)) { $stuSec = ""; }
if (!in_array($resSec, $secsList, true)) { $resSec = ""; }
if (!in_array($lecSec, $secsList, true)) { $lecSec = ""; }

$stuYear      = trim((string)($_GET["stu_year"] ?? ""));
$stuSem       = trim((string)($_GET["stu_sem"] ?? ""));
$resYear      = trim((string)($_GET["res_year"] ?? ""));
$resSem       = trim((string)($_GET["res_sem"] ?? ""));
$crsYear      = trim((string)($_GET["crs_year"] ?? ""));
$crsSem       = trim((string)($_GET["crs_sem"] ?? ""));
$crsFiltered  = isset($_GET["crs_filter"]) && $_GET["crs_filter"] === "1";
$lecYear      = trim((string)($_GET["lec_year"] ?? ""));
$lecSem       = trim((string)($_GET["lec_sem"] ?? ""));
$editCourseId = (int)($_GET["edit_course"] ?? 0);
$editResultId = (int)($_GET["edit_result"] ?? 0);

// 1. Students
$students = [];
$sSql = "SELECT DISTINCT u.id, u.full_name, u.email";
$sSql .= $hasUserYear ? ", COALESCE(NULLIF(TRIM(u.year_level), ''), '-') AS year_level" : ", '-' AS year_level";
$sSql .= $hasUserSem ? ", COALESCE(NULLIF(TRIM(u.semester), ''), '-') AS semester" : ", '-' AS semester";
$sSql .= $hasUserSec ? ", COALESCE(NULLIF(TRIM(u.section), ''), '-') AS section" : ", '-' AS section";
$sSql .= $hasUserDept ? ", COALESCE(d.name, ?) AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id" : ", ? AS dept_name FROM users u";
$sWhere = ["LOWER(TRIM(u.role)) = 'student'"];
$sParams = [$headInfo["dept_name"]];
$sTypes = "s";

if ($hasUserDept && $deptId > 0) {
    $sWhere[] = "u.department_id = ?";
    $sParams[] = $deptId;
    $sTypes .= "i";
}
// Year, Semester and Section come from the user's own record (set by the Admin).
if ($stuYear !== "" && $hasUserYear) {
    $sWhere[] = "LOWER(TRIM(COALESCE(u.year_level, ''))) = LOWER(TRIM(?))";
    $sParams[] = $stuYear; $sTypes .= "s";
}
if ($stuSem !== "" && $hasUserSem) {
    $sWhere[] = "LOWER(TRIM(COALESCE(u.semester, ''))) = LOWER(TRIM(?))";
    $sParams[] = $stuSem; $sTypes .= "s";
}
if ($stuSec !== "" && $hasUserSec) {
    $sWhere[] = "LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))";
    $sParams[] = $stuSec; $sTypes .= "s";
}

$sSql .= " WHERE " . implode(" AND ", $sWhere) . " ORDER BY u.full_name ASC";
$sSt = $conn->prepare($sSql);
if ($sSt) {
    if (!empty($sParams)) {
        $sSt->bind_param($sTypes, ...$sParams);
    }
    $sSt->execute();
    $sR = $sSt->get_result();
    while ($row = $sR->fetch_assoc()) {
        $students[] = $row;
    }
    $sSt->close();
}

// 2. Results (Pending Approval vs Locked History by Year & Semester)
$projSel = $hasProjectCol ? "e.project_score" : "0 AS project_score";
$pendingResults = [];
$historyResults = [];

$rBase = "SELECT e.id, e.mid_score, e.assignment_score, e.final_score, {$projSel},
                 e.score, e.grade, e.grade_status,
                 u.full_name AS student_name, u.email AS student_email,
                 c.title AS course_title";
$rBase .= $hasCourseYear ? ", COALESCE(c.year_level, '-') AS year_level" : ", '-' AS year_level";
$rBase .= $hasCourseSem  ? ", COALESCE(c.semester, '-') AS semester"   : ", '-' AS semester";
$rBase .= $hasUserSec ? ", COALESCE(NULLIF(TRIM(u.section), ''), '-') AS section" : ", '-' AS section";
$rBase .= " FROM enrollments e
           JOIN users u ON e.student_id = u.id
           JOIN courses c ON e.course_id = c.id WHERE 1=1";
$rParams = []; $rTypes = "";
if ($hasCourseDept && $deptId > 0) { $rBase .= " AND c.department_id = ?"; $rParams[] = $deptId;  $rTypes .= "i"; }
if ($hasCourseYear && $resYear !== "") { $rBase .= " AND c.year_level = ?"; $rParams[] = $resYear; $rTypes .= "s"; }
if ($hasCourseSem && $resSem !== "")   { $rBase .= " AND c.semester = ?";   $rParams[] = $resSem;  $rTypes .= "s"; }
if ($hasUserSec && $resSec !== "")     { $rBase .= " AND LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))"; $rParams[] = $resSec; $rTypes .= "s"; }

$pSt = $conn->prepare($rBase . " AND LOWER(TRIM(COALESCE(e.grade_status, ''))) IN ('submitted_to_head', 'pending_head', 'submitted') ORDER BY e.id DESC");
if ($pSt) {
    if (!empty($rParams)) { $pSt->bind_param($rTypes, ...$rParams); }
    $pSt->execute();
    $pR = $pSt->get_result();
    while ($row = $pR->fetch_assoc()) { $pendingResults[] = $row; }
    $pSt->close();
}

$hStRes = $conn->prepare($rBase . " AND LOWER(TRIM(COALESCE(e.grade_status, ''))) IN ('approved', 'approved_by_head', 'published') ORDER BY c.year_level ASC, c.semester ASC, e.id DESC");
if ($hStRes) {
    if (!empty($rParams)) { $hStRes->bind_param($rTypes, ...$rParams); }
    $hStRes->execute();
    $hRRes = $hStRes->get_result();
    while ($row = $hRRes->fetch_assoc()) { $historyResults[] = $row; }
    $hStRes->close();
}

// 3A. Courses
$courses = [];
$cSql = "SELECT c.id, c.title";
$cSql .= $hasCourseCode ? ", COALESCE(NULLIF(TRIM(c.code), ''), '-') AS code" : ", '-' AS code";
$cSql .= $hasCourseYear ? ", COALESCE(c.year_level, '-') AS year_level"        : ", '-' AS year_level";
$cSql .= $hasCourseSem  ? ", COALESCE(c.semester, '-') AS semester"          : ", '-' AS semester";
$cSql .= " FROM courses c";
$cWhere = []; $cParams = []; $cTypes = "";
if ($hasCourseDept && $deptId > 0) { $cWhere[] = "c.department_id = ?"; $cParams[] = $deptId;  $cTypes .= "i"; }
if ($hasCourseYear && $crsYear !== "") { $cWhere[] = "c.year_level = ?"; $cParams[] = $crsYear; $cTypes .= "s"; }
if ($hasCourseSem && $crsSem !== "")   { $cWhere[] = "c.semester = ?";   $cParams[] = $crsSem;  $cTypes .= "s"; }
if (!empty($cWhere)) { $cSql .= " WHERE " . implode(" AND ", $cWhere); }
$cSql .= " ORDER BY c.id DESC";
$cSt = $conn->prepare($cSql);
if ($cSt) {
    if (!empty($cParams)) { $cSt->bind_param($cTypes, ...$cParams); }
    $cSt->execute();
    $cR = $cSt->get_result();
    while ($row = $cR->fetch_assoc()) {
        if ($row["code"] === "-") {
            $row["code"] = dhGenerateCode((string)$row["title"], (string)$row["year_level"]);
        }
        $courses[] = $row;
    }
    $cSt->close();
}

// 3B. Lecturers (Year, Semester and Section are the ones the Admin assigned to the lecturer)
$lecturers = [];
$lSql = "SELECT u.id, u.full_name, u.email";
$lSql .= $hasUserYear ? ", COALESCE(NULLIF(TRIM(u.year_level), ''), '-') AS year_level" : ", '-' AS year_level";
$lSql .= $hasUserSem  ? ", COALESCE(NULLIF(TRIM(u.semester), ''), '-') AS semester"     : ", '-' AS semester";
$lSql .= $hasUserSec  ? ", COALESCE(NULLIF(TRIM(u.section), ''), '-') AS section"       : ", '-' AS section";
$lSql .= $hasUserDept ? ", COALESCE(d.name, ?) AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id" : ", ? AS dept_name FROM users u";
$lSql .= " WHERE LOWER(TRIM(u.role)) IN ('lecturer', 'instructor', 'teacher')";
$lParams = [$headInfo["dept_name"]]; $lTypes = "s";
if ($hasUserDept && $deptId > 0) { $lSql .= " AND u.department_id = ?"; $lParams[] = $deptId; $lTypes .= "i"; }
if ($hasUserYear && $lecYear !== "") { $lSql .= " AND LOWER(TRIM(COALESCE(u.year_level, ''))) = LOWER(TRIM(?))"; $lParams[] = $lecYear; $lTypes .= "s"; }
if ($hasUserSem && $lecSem !== "")   { $lSql .= " AND LOWER(TRIM(COALESCE(u.semester, ''))) = LOWER(TRIM(?))";   $lParams[] = $lecSem;  $lTypes .= "s"; }
if ($hasUserSec && $lecSec !== "")   { $lSql .= " AND LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))";    $lParams[] = $lecSec;  $lTypes .= "s"; }
$lSql .= " ORDER BY " . ($hasUserSec ? "u.section ASC, " : "") . "u.full_name ASC";
$lSt = $conn->prepare($lSql);
if ($lSt) {
    $lSt->bind_param($lTypes, ...$lParams);
    $lSt->execute();
    $lR = $lSt->get_result();
    while ($row = $lR->fetch_assoc()) { $lecturers[] = $row; }
    $lSt->close();
}

$initials = mb_strtoupper(mb_substr($headInfo["full_name"], 0, 1));
$hasLogo = is_file(__DIR__ . "/../assets/motta_logo.jpg");

if (isset($conn) && $conn instanceof mysqli) {
    foreach (get_defined_vars() as $__k => $__v) {
        if (is_array($__v) && !empty($__v)) {
            $__first = reset($__v);
            if (is_array($__first) && (isset($__first['full_name']) || isset($__first['email'])) && (!isset($__first['role']) || $__first['role'] === 'student')) {
                foreach (${$__k} as $__idx => $__stRow) {
                    if (is_array($__stRow)) {
                        list($__yr, $__sm) = mp_resolve_student_term($conn, $__stRow);
                        if (empty(${$__k}[$__idx]['year_level']) && $__yr !== '-') {
                            ${$__k}[$__idx]['year_level'] = $__yr;
                        }
                        if (empty(${$__k}[$__idx]['year']) && $__yr !== '-') {
                            ${$__k}[$__idx]['year'] = $__yr;
                        }
                        if (empty(${$__k}[$__idx]['semester']) && $__sm !== '-') {
                            ${$__k}[$__idx]['semester'] = $__sm;
                        }
                    }
                }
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
    <title>Department Head Portal - <?php echo htmlspecialchars($headInfo["dept_name"]); ?></title>
    





<!-- DH_ASSETS_CSS --><link rel="stylesheet" href="../assets/dept_head_dashboard.css?v=1796285882"><!-- /DH_ASSETS_CSS -->
</head>
<body class="dh-body">

<header class="dh-topbar">
    <div class="dh-brand">
        <?php if ($hasLogo): ?>
            <img src="../assets/motta_logo.jpg" alt="Motta Polytechnic College" class="dh-logo">
        <?php endif; ?>
        <div>
            <div class="dh-title">Motta Polytechnic College &mdash; <?php echo htmlspecialchars($headInfo["dept_name"]); ?> Head</div>
            <div class="dh-sub">Department Head Portal &bull; <?php echo htmlspecialchars($headInfo["dept_name"]); ?></div>
        </div>
    </div>
    <a href="../logout.php" class="dh-logout">Logout</a>
</header>

<div class="dh-layout">
    <aside class="dh-sidebar">
        <div class="dh-profile">
            <?php mpRenderSidebarCircle($headInfo["full_name"], $headInfo["profile_photo"] ?? null, "#f59e0b"); ?>
            <div class="dh-name"><?php echo htmlspecialchars($headInfo["full_name"]); ?></div>
            <div class="dh-email"><?php echo htmlspecialchars($headInfo["email"]); ?></div>
            <div class="dh-dept-badge"><?php echo htmlspecialchars($headInfo["dept_name"]); ?></div>
        </div>

        <nav class="dh-menu" aria-label="Department Head Menu">
            <button type="button" class="dh-menu-item <?php echo $activeTab === 'home' ? 'active' : ''; ?>" onclick="openMainTab('home', this)">Home (<?php echo htmlspecialchars($headInfo["dept_name"]); ?>)</button>

            <button type="button" class="dh-menu-item <?php echo $activeTab === 'students' ? 'active' : ''; ?>" onclick="openMainTab('students', this)">1. Students (<?php echo count($students); ?>)</button>

            <button type="button" class="dh-menu-item <?php echo $activeTab === 'results' ? 'active' : ''; ?>" onclick="toggleResultSub(this)">2. Student Result (<?php echo count($pendingResults); ?>)</button>
            <div id="dh-result-sub" class="dh-sub-menu <?php echo $activeTab === 'results' ? 'open' : ''; ?>">
                <button type="button" id="sub-btn-pending" class="dh-sub-btn <?php echo $resSub === 'pending' ? 'active' : ''; ?>" onclick="openResultSub('pending')">Approve Result (<?php echo count($pendingResults); ?>)</button>
                <button type="button" id="sub-btn-history" class="dh-sub-btn <?php echo $resSub === 'history' ? 'active' : ''; ?>" onclick="openResultSub('history')">Result History (<?php echo count($historyResults); ?>)</button>
            </div>

            <button type="button" class="dh-menu-item <?php echo $activeTab === 'courses_lecturers' ? 'active' : ''; ?>" onclick="openMainTab('courses_lecturers', this)">3. Courses &amp; Lecturers (<?php echo count($courses); ?>)</button>
        </nav>
    </aside>

    <main class="dh-main">
        <?php if ($msg): ?><div class="alert-ok"><?php echo htmlspecialchars($msg); ?></div><?php endif; ?>
        <?php if ($err): ?><div class="alert-err"><?php echo htmlspecialchars($err); ?></div><?php endif; ?>

        <!-- HOMEPAGE -->
        <section id="sec-home" class="dh-section <?php echo $activeTab === 'home' ? 'active' : ''; ?>">
            <div class="dh-home-hero">
                <h1>Welcome, <?php echo htmlspecialchars($headInfo["full_name"]); ?></h1>
                <p>Department Head Dashboard &mdash; <strong><?php echo htmlspecialchars($headInfo["dept_name"]); ?></strong>. Manage your department's students (1st to 4th year), review/edit lecturer-submitted results before sending to Admin, manage courses by year and semester, and filter lecturers.</p>
            </div>

            <div class="dh-stats">
                <div class="dh-stat-box" onclick="openMainTab('students')">
                    <div class="dh-stat-num"><?php echo count($students); ?></div>
                    <div class="dh-stat-lbl">1. <?php echo htmlspecialchars($headInfo["dept_name"]); ?> Students</div>
                </div>
                <div class="dh-stat-box amber" onclick="openResultDirect('pending')">
                    <div class="dh-stat-num"><?php echo count($pendingResults); ?></div>
                    <div class="dh-stat-lbl">2. Pending Results to Approve</div>
                </div>
                <div class="dh-stat-box teal" onclick="openMainTab('courses_lecturers')">
                    <div class="dh-stat-num"><?php echo count($courses); ?> / <?php echo count($lecturers); ?></div>
                    <div class="dh-stat-lbl">3. Courses / Lecturers</div>
                </div>
            </div>
            <?php mpRenderProfileDrawer($headInfo["full_name"], $headInfo["profile_photo"] ?? null, isset($_POST["mp_save_profile"])); ?>
        </section>

        <!-- 1. STUDENTS -->
        <section id="sec-students" class="dh-section <?php echo $activeTab === 'students' ? 'active' : ''; ?>">
            <div class="dh-card">
                <h2>1. <?php echo htmlspecialchars($headInfo["dept_name"]); ?> Students (by Year, Semester &amp; Section)</h2>
                <form method="GET" class="dh-filter-row">
                    <input type="hidden" name="tab" value="students">
                    <select name="stu_year">
                        <option value="">All Years (1st - 4th)</option>
                        <?php foreach ($yearsList as $yl): ?>
                            <option value="<?php echo htmlspecialchars($yl); ?>" <?php echo $stuYear === $yl ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="stu_sem">
                        <option value="">All Semesters</option>
                        <?php foreach ($semsList as $sm): ?>
                            <option value="<?php echo htmlspecialchars($sm); ?>" <?php echo $stuSem === $sm ? 'selected' : ''; ?>><?php echo htmlspecialchars($sm); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="stu_sec">
                        <option value="">All Sections</option>
                        <?php foreach ($secsList as $sc): ?>
                            <option value="<?php echo htmlspecialchars($sc); ?>" <?php echo $stuSec === $sc ? 'selected' : ''; ?>><?php echo htmlspecialchars($sc); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-purple">View Students</button>
                    <a href="dept_head_dashboard.php?tab=students" class="btn btn-teal">Reset</a>
                </form>

                <?php
                $secCounts = [];
                foreach ($students as $__st) { $__k = (string)($__st["section"] ?? "-"); $secCounts[$__k] = ($secCounts[$__k] ?? 0) + 1; }
                ksort($secCounts);
                ?>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px 0;">
                    <span class="badge badge-code">Total: <?php echo count($students); ?></span>
                    <?php foreach ($secCounts as $__sn => $__cnt): ?>
                        <span class="badge badge-ok"><?php echo $__sn === "-" ? "No section" : htmlspecialchars($__sn); ?>: <?php echo (int)$__cnt; ?> student<?php echo $__cnt === 1 ? "" : "s"; ?></span>
                    <?php endforeach; ?>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>#</th><th>Student Name</th><th>Email</th><th>Department</th><th>Year</th><th>Semester</th><th>Section</th></tr>
                        </thead>
                        <tbody>
                        <?php if (empty($students)): ?>
                            <tr><td colspan="7">No students found in <?php echo htmlspecialchars($headInfo["dept_name"]); ?> for the selected filter.</td></tr>
                        <?php else: ?>
                            <?php foreach ($students as $i => $stRow): ?>
                                <tr>
                                    <td><?php echo $i + 1; ?></td>
                                    <td><strong><?php echo htmlspecialchars($stRow["full_name"]); ?></strong></td>
                                    <td><?php echo htmlspecialchars($stRow["email"]); ?></td>
                                    <td><?php echo htmlspecialchars($stRow["dept_name"]); ?></td>
                                    <td><?php echo htmlspecialchars($stRow["year_level"]); ?></td>
                                    <td><?php echo htmlspecialchars($stRow["semester"]); ?></td>
                                    <td><strong><?php echo htmlspecialchars($stRow["section"] ?? "-"); ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- 2. STUDENT RESULT -->
        <section id="sec-results" class="dh-section <?php echo $activeTab === 'results' ? 'active' : ''; ?>">
            <div id="res-panel-pending" class="dh-card res-sub-panel <?php echo $resSub === 'pending' ? 'active' : ''; ?>">
                <h2>2A. Pending Lecturer Results (Filter by Year &amp; Semester &mdash; Edit or Approve for Admin)</h2>

                <form method="GET" class="dh-filter-row">
                    <input type="hidden" name="tab" value="results">
                    <input type="hidden" name="res_sub" value="pending">
                    <select name="res_year">
                        <option value="">All Years</option>
                        <?php foreach ($yearsList as $yl): ?>
                            <option value="<?php echo htmlspecialchars($yl); ?>" <?php echo $resYear === $yl ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="res_sem">
                        <option value="">All Semesters</option>
                        <?php foreach ($semsList as $sm): ?>
                            <option value="<?php echo htmlspecialchars($sm); ?>" <?php echo $resSem === $sm ? 'selected' : ''; ?>><?php echo htmlspecialchars($sm); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="res_sec">
                        <option value="">All Sections</option>
                        <?php foreach ($secsList as $sc): ?>
                            <option value="<?php echo htmlspecialchars($sc); ?>" <?php echo $resSec === $sc ? 'selected' : ''; ?>><?php echo htmlspecialchars($sc); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-purple">Filter</button>
                    <a href="dept_head_dashboard.php?tab=results&res_sub=pending" class="btn btn-teal">Reset</a>
                </form>

                <?php
                $resultToEdit = null;
                if ($editResultId > 0) {
                    foreach ($pendingResults as $pItem) {
                        if ((int)$pItem["id"] === $editResultId) {
                            $resultToEdit = $pItem;
                            break;
                        }
                    }
                }
                ?>

                <?php if ($resultToEdit): ?>
                    <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:16px;margin-bottom:16px;">
                        <h3>Edit Result Before Sending to Admin: <?php echo htmlspecialchars($resultToEdit["student_name"]); ?> (<?php echo htmlspecialchars($resultToEdit["course_title"]); ?>)</h3>
                        <form method="POST" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
                            <input type="hidden" name="active_tab" value="results">
                            <input type="hidden" name="res_sub" value="pending">
                            <input type="hidden" name="enrollment_id" value="<?php echo (int)$resultToEdit["id"]; ?>">
                            <div class="dh-form-group" style="margin-bottom:0;">
                                <label>Mid (Max 20)</label>
                                <input type="number" step="0.01" min="0" max="20" name="mid_score" value="<?php echo htmlspecialchars((string)min(20, max(0, (float)($resultToEdit["mid_score"] ?? 0)))); ?>" style="width:110px;" required>
                            </div>
                            <div class="dh-form-group" style="margin-bottom:0;">
                                <label>Assignment (Max 20)</label>
                                <input type="number" step="0.01" min="0" max="20" name="assignment_score" value="<?php echo htmlspecialchars((string)min(20, max(0, (float)($resultToEdit["assignment_score"] ?? 0)))); ?>" style="width:125px;" required>
                            </div>
                            <div class="dh-form-group" style="margin-bottom:0;">
                                <label>Final (Max 40)</label>
                                <input type="number" step="0.01" min="0" max="40" name="final_score" value="<?php echo htmlspecialchars((string)min(40, max(0, (float)($resultToEdit["final_score"] ?? 0)))); ?>" style="width:115px;" required>
                            </div>
                            <div class="dh-form-group" style="margin-bottom:0;">
                                <label>Project (Max 20)</label>
                                <input type="number" step="0.01" min="0" max="20" name="project_score" value="<?php echo htmlspecialchars((string)min(20, max(0, (float)($resultToEdit["project_score"] ?? 0)))); ?>" style="width:115px;" required>
                            </div>
                            <button type="submit" name="save_edit_result" class="btn btn-edit">Save Edit</button>
                            <a href="dept_head_dashboard.php?tab=results&res_sub=pending&res_year=<?php echo urlencode($resYear); ?>&res_sem=<?php echo urlencode($resSem); ?>&res_sec=<?php echo urlencode($resSec); ?>" class="btn btn-teal">Cancel</a>
                        </form>
                    </div>
                <?php endif; ?>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Student</th><th>Section</th><th>Course &amp; Term</th><th>Mid</th><th>Asg</th><th>Final</th><th>Proj</th><th>Total &amp; Grade</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                        <?php if (empty($pendingResults)): ?>
                            <tr><td colspan="9">No pending lecturer results found for the selected Year or Semester.</td></tr>
                        <?php else: ?>
                            <?php foreach ($pendingResults as $rl): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($rl["student_name"]); ?></strong><br><span style="font-size:12px;color:#64748b;"><?php echo htmlspecialchars($rl["student_email"]); ?></span></td>
                                    <td><strong><?php echo htmlspecialchars($rl["section"] ?? "-"); ?></strong></td>
                                    <td><strong><?php echo htmlspecialchars($rl["course_title"]); ?></strong><br><span style="font-size:12px;color:#64748b;"><?php echo htmlspecialchars($rl["year_level"] . " - " . $rl["semester"]); ?></span></td>
                                    <td><?php echo htmlspecialchars((string)($rl["mid_score"] ?? 0)); ?></td>
                                    <td><?php echo htmlspecialchars((string)($rl["assignment_score"] ?? 0)); ?></td>
                                    <td><?php echo htmlspecialchars((string)($rl["final_score"] ?? 0)); ?></td>
                                    <td><?php echo htmlspecialchars((string)($rl["project_score"] ?? 0)); ?></td>
                                    <td><strong><?php echo htmlspecialchars((string)($rl["score"] ?? 0)); ?> / 100</strong> <span class="badge badge-ok"><?php echo htmlspecialchars((string)($rl["grade"] ?? "-")); ?></span></td>
                                    <td style="white-space:nowrap;">
                                        <a href="dept_head_dashboard.php?tab=results&res_sub=pending&res_year=<?php echo urlencode($resYear); ?>&res_sem=<?php echo urlencode($resSem); ?>&res_sec=<?php echo urlencode($resSec); ?>&edit_result=<?php echo (int)$rl["id"]; ?>" class="btn btn-edit btn-sm">Edit</a>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="active_tab" value="results">
                                            <input type="hidden" name="res_sub" value="history">
                                            <input type="hidden" name="enrollment_id" value="<?php echo (int)$rl["id"]; ?>">
                                            <button type="submit" name="approve_result" class="btn btn-approve btn-sm">Approve</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div id="res-panel-history" class="dh-card res-sub-panel <?php echo $resSub === 'history' ? 'active' : ''; ?>">
                <h2>2B. Approved Result History (Locked &mdash; Filter by Year &amp; Semester)</h2>
                <form method="GET" class="dh-filter-row">
                    <input type="hidden" name="tab" value="results">
                    <input type="hidden" name="res_sub" value="history">
                    <select name="res_year">
                        <option value="">All Years</option>
                        <?php foreach ($yearsList as $yl): ?>
                            <option value="<?php echo htmlspecialchars($yl); ?>" <?php echo $resYear === $yl ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="res_sem">
                        <option value="">All Semesters</option>
                        <?php foreach ($semsList as $sm): ?>
                            <option value="<?php echo htmlspecialchars($sm); ?>" <?php echo $resSem === $sm ? 'selected' : ''; ?>><?php echo htmlspecialchars($sm); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="res_sec">
                        <option value="">All Sections</option>
                        <?php foreach ($secsList as $sc): ?>
                            <option value="<?php echo htmlspecialchars($sc); ?>" <?php echo $resSec === $sc ? 'selected' : ''; ?>><?php echo htmlspecialchars($sc); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-purple">Filter History</button>
                    <a href="dept_head_dashboard.php?tab=results&res_sub=history" class="btn btn-teal">Reset</a>
                </form>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>Student</th><th>Section</th><th>Course</th><th>Year &amp; Semester</th><th>Mid</th><th>Asg</th><th>Final</th><th>Proj</th><th>Total &amp; Grade</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                        <?php if (empty($historyResults)): ?>
                            <tr><td colspan="10">No approved results in history for the selected Year or Semester.</td></tr>
                        <?php else: ?>
                            <?php foreach ($historyResults as $hr): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($hr["student_name"]); ?></strong></td>
                                    <td><strong><?php echo htmlspecialchars($hr["section"] ?? "-"); ?></strong></td>
                                    <td><?php echo htmlspecialchars($hr["course_title"]); ?></td>
                                    <td><?php echo htmlspecialchars($hr["year_level"] . " - " . $hr["semester"]); ?></td>
                                    <td><?php echo htmlspecialchars((string)($hr["mid_score"] ?? 0)); ?></td>
                                    <td><?php echo htmlspecialchars((string)($hr["assignment_score"] ?? 0)); ?></td>
                                    <td><?php echo htmlspecialchars((string)($hr["final_score"] ?? 0)); ?></td>
                                    <td><?php echo htmlspecialchars((string)($hr["project_score"] ?? 0)); ?></td>
                                    <td><strong><?php echo htmlspecialchars((string)($hr["score"] ?? 0)); ?> / 100</strong> <span class="badge badge-ok"><?php echo htmlspecialchars((string)($hr["grade"] ?? "-")); ?></span></td>
                                    <td><span class="badge badge-ok">Approved (Locked)</span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- 3. COURSES & LECTURERS -->
        <section id="sec-courses_lecturers" class="dh-section <?php echo $activeTab === 'courses_lecturers' ? 'active' : ''; ?>">
            <div class="dh-card">
                <h2>3A. Add Course (By Year &amp; Semester)</h2>
                <form method="POST">
                    <input type="hidden" name="active_tab" value="courses_lecturers">
                    <div class="dh-form-group">
                        <label for="c_title">Course Title</label>
                        <input type="text" id="c_title" name="title" placeholder="e.g., Data Structures" required>
                    </div>
                    <div class="dh-form-group">
                        <label for="c_code">Course Code (Auto-generated if left blank)</label>
                        <input type="text" id="c_code" name="course_code" placeholder="e.g., IT205">
                    </div>
                    <div class="dh-form-group">
                        <label for="c_year">Year Level</label>
                        <select id="c_year" name="year_level">
                            <?php foreach ($yearsList as $yl): ?>
                                <option value="<?php echo htmlspecialchars($yl); ?>"><?php echo htmlspecialchars($yl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="dh-form-group">
                        <label for="c_sem">Semester</label>
                        <select id="c_sem" name="semester">
                            <?php foreach ($semsList as $sm): ?>
                                <option value="<?php echo htmlspecialchars($sm); ?>"><?php echo htmlspecialchars($sm); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" name="add_course" class="btn btn-purple">Add Course</button>
                </form>

                <h3>Select Year &amp; Semester and Click View to See <?php echo htmlspecialchars($headInfo["dept_name"]); ?> Courses</h3>
                <form method="GET" class="dh-filter-row">
                    <input type="hidden" name="tab" value="courses_lecturers">
                    <input type="hidden" name="crs_filter" value="1">
                    <select name="crs_year">
                        <option value="">All Years</option>
                        <?php foreach ($yearsList as $yl): ?>
                            <option value="<?php echo htmlspecialchars($yl); ?>" <?php echo $crsYear === $yl ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="crs_sem">
                        <option value="">All Semesters</option>
                        <?php foreach ($semsList as $sm): ?>
                            <option value="<?php echo htmlspecialchars($sm); ?>" <?php echo $crsSem === $sm ? 'selected' : ''; ?>><?php echo htmlspecialchars($sm); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-purple">View</button>
                    <a href="dept_head_dashboard.php?tab=courses_lecturers" class="btn btn-teal">Show All</a>
                </form>

                <?php
                $courseToEdit = null;
                if ($editCourseId > 0) {
                    foreach ($courses as $cItem) {
                        if ((int)$cItem["id"] === $editCourseId) {
                            $courseToEdit = $cItem;
                            break;
                        }
                    }
                }
                ?>

                <?php if ($courseToEdit): ?>
                    <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:12px;padding:16px;margin-bottom:16px;">
                        <h3>Edit Course: <?php echo htmlspecialchars($courseToEdit["title"]); ?></h3>
                        <form method="POST">
                            <input type="hidden" name="active_tab" value="courses_lecturers">
                            <input type="hidden" name="course_id" value="<?php echo (int)$courseToEdit["id"]; ?>">
                            <div class="dh-form-group">
                                <label>Course Title</label>
                                <input type="text" name="edit_title" value="<?php echo htmlspecialchars($courseToEdit["title"]); ?>" required>
                            </div>
                            <div class="dh-form-group">
                                <label>Course Code</label>
                                <input type="text" name="edit_code" value="<?php echo htmlspecialchars($courseToEdit["code"]); ?>">
                            </div>
                            <div class="dh-form-group">
                                <label>Year Level</label>
                                <select name="edit_year">
                                    <?php foreach ($yearsList as $yl): ?>
                                        <option value="<?php echo htmlspecialchars($yl); ?>" <?php echo $courseToEdit["year_level"] === $yl ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="dh-form-group">
                                <label>Semester</label>
                                <select name="edit_sem">
                                    <?php foreach ($semsList as $sm): ?>
                                        <option value="<?php echo htmlspecialchars($sm); ?>" <?php echo $courseToEdit["semester"] === $sm ? 'selected' : ''; ?>><?php echo htmlspecialchars($sm); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" name="update_course" class="btn btn-approve">Save Changes</button>
                            <a href="dept_head_dashboard.php?tab=courses_lecturers&crs_filter=1&crs_year=<?php echo urlencode($crsYear); ?>&crs_sem=<?php echo urlencode($crsSem); ?>" class="btn btn-teal">Cancel</a>
                        </form>
                    </div>
                <?php endif; ?>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>#</th><th>Course Code</th><th>Course Title</th><th>Year</th><th>Semester</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                        <?php if (!$crsFiltered && $crsYear === "" && $crsSem === "" && empty($courses)): ?>
                            <tr><td colspan="6">Select Year &amp; Semester and click View to see courses.</td></tr>
                        <?php elseif (empty($courses)): ?>
                            <tr><td colspan="6">No courses matched the selected Year and Semester.</td></tr>
                        <?php else: ?>
                            <?php foreach ($courses as $i => $cRow): ?>
                                <tr>
                                    <td><?php echo $i + 1; ?></td>
                                    <td><span class="badge badge-code"><?php echo htmlspecialchars($cRow["code"]); ?></span></td>
                                    <td><strong><?php echo htmlspecialchars($cRow["title"]); ?></strong></td>
                                    <td><?php echo htmlspecialchars($cRow["year_level"]); ?></td>
                                    <td><?php echo htmlspecialchars($cRow["semester"]); ?></td>
                                    <td style="white-space:nowrap;">
                                        <a href="dept_head_dashboard.php?tab=courses_lecturers&crs_filter=1&crs_year=<?php echo urlencode($crsYear); ?>&crs_sem=<?php echo urlencode($crsSem); ?>&edit_course=<?php echo (int)$cRow["id"]; ?>" class="btn btn-edit btn-sm">Edit</a>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this course?');">
                                            <input type="hidden" name="active_tab" value="courses_lecturers">
                                            <input type="hidden" name="course_id" value="<?php echo (int)$cRow["id"]; ?>">
                                            <button type="submit" name="delete_course" class="btn btn-delete btn-sm">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="dh-card">
                <h2>3B. <?php echo htmlspecialchars($headInfo["dept_name"]); ?> Lecturers (By Year, Semester &amp; Section)</h2>
                <form method="GET" class="dh-filter-row">
                    <input type="hidden" name="tab" value="courses_lecturers">
                    <select name="lec_year">
                        <option value="">All Years</option>
                        <?php foreach ($yearsList as $yl): ?>
                            <option value="<?php echo htmlspecialchars($yl); ?>" <?php echo $lecYear === $yl ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="lec_sem">
                        <option value="">All Semesters</option>
                        <?php foreach ($semsList as $sm): ?>
                            <option value="<?php echo htmlspecialchars($sm); ?>" <?php echo $lecSem === $sm ? 'selected' : ''; ?>><?php echo htmlspecialchars($sm); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="lec_sec">
                        <option value="">All Sections</option>
                        <?php foreach ($secsList as $sc): ?>
                            <option value="<?php echo htmlspecialchars($sc); ?>" <?php echo $lecSec === $sc ? 'selected' : ''; ?>><?php echo htmlspecialchars($sc); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="dh-filter-right">
                        <button type="submit" class="btn btn-purple">Filter Lecturers</button>
                        <a href="dept_head_dashboard.php?tab=courses_lecturers" class="btn btn-teal">Reset</a>
                    </div>
                </form>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr><th>#</th><th>Lecturer Name</th><th>Email</th><th>Department</th><th>Year</th><th>Semester</th><th>Section</th></tr>
                        </thead>
                        <tbody>
                        <?php if (empty($lecturers)): ?>
                            <tr><td colspan="7">No lecturers found for the selected criteria.</td></tr>
                        <?php else: ?>
                            <?php foreach ($lecturers as $i => $lec): ?>
                                <tr>
                                    <td><?php echo $i + 1; ?></td>
                                    <td><strong><?php echo htmlspecialchars($lec["full_name"]); ?></strong></td>
                                    <td><?php echo htmlspecialchars($lec["email"]); ?></td>
                                    <td><?php echo htmlspecialchars($lec["dept_name"]); ?></td>
                                    <td><?php echo htmlspecialchars($lec["year_level"] ?? "-"); ?></td>
                                    <td><?php echo htmlspecialchars($lec["semester"] ?? "-"); ?></td>
                                    <td><strong><?php echo htmlspecialchars($lec["section"] ?? "-"); ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </main>
</div>

<script>
function setActiveMenuBtn(btnEl) {
    document.querySelectorAll('.dh-menu-item').forEach(function(b) { b.classList.remove('active'); });
    if (btnEl) btnEl.classList.add('active');
}

function openMainTab(tabName, btnEl) {
    document.querySelectorAll('.dh-section').forEach(function(s) { s.classList.remove('active'); });
    var target = document.getElementById('sec-' + tabName);
    if (target) target.classList.add('active');
    if (btnEl) {
        setActiveMenuBtn(btnEl);
    } else {
        document.querySelectorAll('.dh-menu-item').forEach(function(b) {
            if ((b.getAttribute('onclick') || '').indexOf("'" + tabName + "'") !== -1) {
                setActiveMenuBtn(b);
            }
        });
    }
    try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', tabName);
        window.history.replaceState({}, '', u.toString());
    } catch (e) {}
}

function toggleResultSub(btnEl) {
    document.querySelectorAll('.dh-section').forEach(function(s) { s.classList.remove('active'); });
    var resSec = document.getElementById('sec-results');
    if (resSec) resSec.classList.add('active');
    setActiveMenuBtn(btnEl);
    var box = document.getElementById('dh-result-sub');
    if (box) box.classList.toggle('open');
    openResultSub('pending');
}

function openResultDirect(subName) {
    document.querySelectorAll('.dh-section').forEach(function(s) { s.classList.remove('active'); });
    var resSec = document.getElementById('sec-results');
    if (resSec) resSec.classList.add('active');
    var box = document.getElementById('dh-result-sub');
    if (box) box.classList.add('open');
    document.querySelectorAll('.dh-menu-item').forEach(function(b) {
        if ((b.getAttribute('onclick') || '').indexOf('toggleResultSub') !== -1) {
            setActiveMenuBtn(b);
        }
    });
    openResultSub(subName);
}

function openResultSub(subName) {
    document.querySelectorAll('.res-sub-panel').forEach(function(p) { p.classList.remove('active'); });
    var panel = document.getElementById('res-panel-' + subName);
    if (panel) panel.classList.add('active');
    var bp = document.getElementById('sub-btn-pending');
    var bh = document.getElementById('sub-btn-history');
    if (bp) bp.classList.toggle('active', subName === 'pending');
    if (bh) bh.classList.toggle('active', subName === 'history');
    try {
        var u = new URL(window.location.href);
        u.searchParams.set('tab', 'results');
        u.searchParams.set('res_sub', subName);
        window.history.replaceState({}, '', u.toString());
    } catch (e) {}
}
</script>





<?php
$__mpTermJson = '[]';
if (isset($conn) && $conn instanceof mysqli) {
    $__rows = [];
    $q = $conn->query("SELECT u.id, u.full_name, u.email, c.year_level, c.semester
                        FROM users u
                        LEFT JOIN enrollments e ON e.student_id = u.id
                        LEFT JOIN courses c ON c.id = e.course_id
                        WHERE u.role = 'student'
                        ORDER BY e.id DESC");
    if ($q) {
        while ($rr = $q->fetch_assoc()) {
            $yr = trim((string)($rr['year_level'] ?? ''));
            $sm = trim((string)($rr['semester'] ?? ''));
            if ($yr !== '' || $sm !== '') {
                $__rows[] = [
                    'id' => (string)$rr['id'],
                    'name' => strtolower(trim((string)$rr['full_name'])),
                    'email' => strtolower(trim((string)$rr['email'])),
                    'year' => $yr !== '' ? $yr : '-',
                    'semester' => $sm !== '' ? $sm : '-',
                ];
            }
        }
    }
    $__mpTermJson = json_encode($__rows, JSON_UNESCAPED_UNICODE) ?: '[]';
}
?>
<script id="mp-dh-student-term-fill">
(function() {
  var termData = <?php echo $__mpTermJson; ?>;
  if (!Array.isArray(termData) || termData.length === 0) return;

  function fillStudentTable() {
    document.querySelectorAll("table tr").forEach(function(tr) {
      var cells = tr.querySelectorAll("td");
      if (cells.length < 3) return;
      var rowText = (tr.innerText || tr.textContent || "").toLowerCase();
      var matched = null;
      for (var i = 0; i < termData.length; i++) {
        var item = termData[i];
        if ((item.email && rowText.indexOf(item.email) !== -1) ||
            (item.name && rowText.indexOf(item.name) !== -1)) {
          matched = item;
          break;
        }
      }
      if (!matched) return;

      // Replace '-' or empty cells in year/semester columns (typically index 2 & 3 or similar)
      var dashCells = [];
      cells.forEach(function(td) {
        var val = (td.innerText || td.textContent || "").trim();
        if (val === "-" || val === "" || val === "—") {
          dashCells.push(td);
        }
      });
      if (dashCells.length >= 2) {
        if (matched.year && matched.year !== "-") dashCells[0].textContent = matched.year;
        if (matched.semester && matched.semester !== "-") dashCells[1].textContent = matched.semester;
      } else if (dashCells.length === 1) {
        if (matched.year && matched.year !== "-") dashCells[0].textContent = matched.year;
      }
    });
  }

  fillStudentTable();
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", fillStudentTable);
  }
  window.addEventListener("load", fillStudentTable);
  setTimeout(fillStudentTable, 120);
})();
</script>

<?php if ($__mp_profile_msg !== '' || $__mp_profile_err !== ''): ?>
<div id="mpProfileAlertBanner" style="position:fixed;top:16px;right:16px;z-index:99999;max-width:420px;padding:12px 16px;border-radius:10px;color:#fff;font-weight:600;box-shadow:0 8px 24px rgba(0,0,0,0.22);background:<?php echo $__mp_profile_err !== '' ? '#dc2626' : '#16a34a'; ?>;">
  <?php echo htmlspecialchars($__mp_profile_err !== '' ? $__mp_profile_err : $__mp_profile_msg, ENT_QUOTES, 'UTF-8'); ?>
</div>
<script>
  setTimeout(function(){
    var b = document.getElementById('mpProfileAlertBanner');
    if (b) b.style.display = 'none';
  }, 4500);
</script>
<?php endif; ?>

<div id="mpEditPhotoPassModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.65);z-index:99990;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#ffffff;color:#0f172a;width:100%;max-width:440px;border-radius:14px;padding:22px;box-shadow:0 20px 50px rgba(0,0,0,0.35);position:relative;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
      <h3 style="margin:0;font-size:18px;font-weight:700;">Edit Photo &amp; Password</h3>
      <button type="button" id="mpClosePhotoPassModal" style="border:none;background:#e2e8f0;color:#0f172a;width:30px;height:30px;border-radius:8px;cursor:pointer;font-weight:700;">✕</button>
    </div>
    <form method="POST" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:12px;">
      <input type="hidden" name="mp_update_profile_account" value="1">
      <div>
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">Profile Photo</label>
        <input type="file" name="mp_profile_photo" accept="image/*" style="width:100%;padding:6px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;">
      </div>
      <div>
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">New Password (leave blank to keep current)</label>
        <input type="password" name="mp_new_password" placeholder="Enter new password" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;">
      </div>
      <div>
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">Confirm New Password</label>
        <input type="password" name="mp_confirm_password" placeholder="Confirm new password" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:6px;">
        <button type="button" id="mpCancelPhotoPassModal" style="padding:8px 14px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;border-radius:8px;cursor:pointer;font-weight:600;">Cancel</button>
        <button type="submit" style="padding:8px 16px;border:none;background:#4f46e5;color:#ffffff;border-radius:8px;cursor:pointer;font-weight:700;">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script id="mp-dh-edit-photo-pass-js">
(function() {
  function openModal() {
    var m = document.getElementById("mpEditPhotoPassModal");
    if (m) m.style.display = "flex";
  }
  function closeModal() {
    var m = document.getElementById("mpEditPhotoPassModal");
    if (m) m.style.display = "none";
  }

  document.addEventListener("click", function(e) {
    var target = e.target;
    if (!target) return;
    if (target.id === "mpClosePhotoPassModal" || target.id === "mpCancelPhotoPassModal") {
      e.preventDefault();
      closeModal();
      return;
    }
    var modal = document.getElementById("mpEditPhotoPassModal");
    if (modal && e.target === modal) {
      closeModal();
      return;
    }
    var btn = target.closest("button, a, div, span");
    if (btn) {
      var txt = (btn.innerText || btn.textContent || "").trim().toLowerCase();
      if (txt === "edit photo & password" || txt.indexOf("edit photo") !== -1 || txt.indexOf("edit password") !== -1) {
        e.preventDefault();
        e.stopPropagation();
        openModal();
      }
    }
  }, true);
})();
</script>


<script id="mp-dh-refresh-photo-js">
(function(){
  <?php if (!empty($_SESSION['profile_photo'])): ?>
  var pUrl = <?php echo json_encode($_SESSION['profile_photo'] . '?v=' . time()); ?>;
  document.querySelectorAll("img").forEach(function(img){
    var src = img.getAttribute("src") || "";
    if (src.indexOf("profile") !== -1 || src.indexOf("avatar") !== -1 || src.indexOf("uploads/") !== -1 || img.closest(".sidebar, aside, .mp-sidebar, header")) {
      if (src.indexOf("logo") === -1) {
        img.setAttribute("src", pUrl);
      }
    }
  });
  <?php endif; ?>
})();
</script>



<?php if (!empty($__mp_profile_msg) || !empty($__mp_profile_err)): ?>
<div id="mpDhProfileToast" style="position:fixed;top:16px;right:16px;z-index:99999;padding:12px 16px;border-radius:10px;color:#fff;font-weight:700;box-shadow:0 8px 24px rgba(0,0,0,0.22);background:<?php echo !empty($__mp_profile_err) ? '#dc2626' : '#16a34a'; ?>;">
  <?php echo htmlspecialchars(!empty($__mp_profile_err) ? $__mp_profile_err : $__mp_profile_msg, ENT_QUOTES, 'UTF-8'); ?>
</div>
<script>setTimeout(function(){var t=document.getElementById('mpDhProfileToast');if(t)t.style.display='none';},4000);</script>
<?php endif; ?>

<div id="mpDhPhotoPassModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.65);z-index:99990;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#fff;color:#0f172a;width:100%;max-width:430px;border-radius:14px;padding:22px;box-shadow:0 20px 50px rgba(0,0,0,0.35);">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
      <h3 style="margin:0;font-size:18px;font-weight:700;">Edit Photo &amp; Password</h3>
      <button type="button" id="mpDhCloseModalBtn" style="border:none;background:#e2e8f0;color:#0f172a;width:30px;height:30px;border-radius:8px;cursor:pointer;font-weight:700;">✕</button>
    </div>
    <form method="POST" enctype="multipart/form-data" style="display:flex;flex-direction:column;gap:12px;">
      <input type="hidden" name="mp_update_profile_account" value="1">
      <div>
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">Profile Photo</label>
        <input type="file" name="mp_profile_photo" accept="image/*" style="width:100%;padding:6px;border:1px solid #cbd5e1;border-radius:8px;">
      </div>
      <div>
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">New Password</label>
        <input type="password" name="mp_new_password" placeholder="New password" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
      </div>
      <div>
        <label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px;">Confirm Password</label>
        <input type="password" name="mp_confirm_password" placeholder="Confirm password" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:6px;">
        <button type="button" id="mpDhCancelModalBtn" style="padding:8px 14px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;border-radius:8px;cursor:pointer;font-weight:600;">Cancel</button>
        <button type="submit" style="padding:8px 16px;border:none;background:#4f46e5;color:#fff;border-radius:8px;cursor:pointer;font-weight:700;">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script id="mp-dh-photo-pass-modal-js">
(function(){
  var latestPhoto = <?php echo json_encode(!empty($headInfo['profile_photo']) ? ($headInfo['profile_photo'] . '?v=' . time()) : ''); ?>;
  if (latestPhoto) {
    document.querySelectorAll("img").forEach(function(img){
      var altTxt = (img.getAttribute("alt") || "").toLowerCase();
      var srcTxt = (img.getAttribute("src") || "").toLowerCase();
      if (img.closest(".sidebar, aside, .mp-sidebar") && srcTxt.indexOf("logo") === -1 && altTxt.indexOf("logo") === -1) {
        img.setAttribute("src", latestPhoto);
      }
    });
  }

  document.addEventListener("click", function(e){
    var el = e.target;
    if (!el) return;
    var modal = document.getElementById("mpDhPhotoPassModal");
    if (!modal) return;

    if (el.id === "mpDhCloseModalBtn" || el.id === "mpDhCancelModalBtn" || el === modal) {
      e.preventDefault();
      modal.style.display = "none";
      return;
    }

    var trigger = el.closest("button, a, div, span");
    if (trigger) {
      var t = (trigger.innerText || trigger.textContent || "").trim().toLowerCase();
      if (t === "edit photo & password" || t.indexOf("edit photo") !== -1) {
        e.preventDefault();
        e.stopPropagation();
        modal.style.display = "flex";
      }
    }
  }, true);
})();
</script>




<!-- DH_ASSETS_JS --><script src="../assets/dept_head_drawer.js?v=1796280909"></script><!-- /DH_ASSETS_JS -->
<!-- MP_DH_VERTICAL_CARDS -->
<style>
@media (max-width: 900px) {
    html, body {
        width: 100% !important;
        max-width: 100% !important;
        overflow-x: hidden !important;
    }

    .mp-table-wrap,
    .table-responsive,
    .card,
    .dh-card,
    section,
    main {
        max-width: 100% !important;
        box-sizing: border-box !important;
    }

    .mp-table-wrap,
    .table-responsive {
        width: 100% !important;
        overflow-x: visible !important;
        padding: 0 !important;
    }

    table,
    table thead,
    table tbody,
    table tr,
    table th,
    table td {
        display: block !important;
        width: 100% !important;
        max-width: 100% !important;
        min-width: 0 !important;
        box-sizing: border-box !important;
    }

    table thead {
        display: none !important;
    }

    table tbody tr {
        background: #ffffff !important;
        border: 1px solid #dbe4f0 !important;
        border-radius: 12px !important;
        padding: 8px 12px !important;
        margin: 0 0 12px 0 !important;
        box-shadow: 0 3px 10px rgba(30, 27, 75, 0.06) !important;
    }

    table tbody td {
        display: flex !important;
        flex-direction: row !important;
        justify-content: space-between !important;
        align-items: center !important;
        gap: 10px !important;
        padding: 7px 2px !important;
        border: none !important;
        border-bottom: 1px solid #eef2f7 !important;
        font-size: 13px !important;
        line-height: 1.35 !important;
        text-align: right !important;
        white-space: normal !important;
        overflow-wrap: anywhere !important;
        word-break: break-word !important;
    }

    table tbody td:last-child {
        border-bottom: none !important;
    }

    table tbody td::before {
        content: attr(data-label);
        font-weight: 700;
        color: #1e1b4b;
        text-align: left !important;
        flex: 0 0 40%;
        max-width: 42%;
        min-width: 0;
        overflow-wrap: anywhere !important;
    }

    table tbody td > * {
        max-width: 58% !important;
        min-width: 0 !important;
        text-align: right !important;
    }
}
</style>
<script>
document.addEventListener("DOMContentLoaded", function() {
    document.querySelectorAll("table").forEach(function(tbl) {
        var headers = [];
        tbl.querySelectorAll("thead th").forEach(function(th) {
            headers.push(th.textContent.trim());
        });
        if (!headers.length) {
            var firstRow = tbl.querySelector("tr");
            if (firstRow) {
                firstRow.querySelectorAll("th").forEach(function(th) {
                    headers.push(th.textContent.trim());
                });
            }
        }
        tbl.querySelectorAll("tbody tr").forEach(function(tr) {
            var idx = 0;
            tr.querySelectorAll("td").forEach(function(td) {
                if (!td.getAttribute("data-label")) {
                    var label = headers[idx] || ("Field " + (idx + 1));
                    td.setAttribute("data-label", label);
                }
                idx++;
            });
        });
    });
});
</script>
<!-- /MP_DH_VERTICAL_CARDS -->
<!-- MP_DH_EDIT_DELETE_BTN_FIX -->
<style id="mp-dh-edit-delete-fix">
@media (max-width: 900px) {
    table tbody td[data-label*="Action"] {
        display: flex !important;
        flex-direction: row !important;
        flex-wrap: wrap !important;
        justify-content: flex-end !important;
        align-items: center !important;
        gap: 8px !important;
    }

    table tbody td[data-label*="Action"] form {
        display: inline-flex !important;
        align-items: center !important;
        width: auto !important;
        max-width: none !important;
        min-width: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
        flex: 0 0 auto !important;
    }

    .btn.btn-edit.btn-sm,
    .btn.btn-edit,
    a.btn-edit,
    table tbody td[data-label*="Action"] a,
    table tbody td[data-label*="Action"] button,
    table tbody td[data-label*="Action"] input[type="submit"],
    table tbody td[data-label*="Action"] .btn {
        display: inline-flex !important;
        flex-direction: row !important;
        align-items: center !important;
        justify-content: center !important;
        white-space: nowrap !important;
        word-break: normal !important;
        overflow-wrap: normal !important;
        width: auto !important;
        max-width: none !important;
        min-width: max-content !important;
        padding: 7px 14px !important;
        border-radius: 8px !important;
        font-size: 13px !important;
        font-weight: 600 !important;
        line-height: 1.2 !important;
        flex: 0 0 auto !important;
        flex-shrink: 0 !important;
        box-sizing: border-box !important;
    }
}
</style>
<!-- /MP_DH_EDIT_DELETE_BTN_FIX -->
</body>
</html>