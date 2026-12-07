<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';

$user = require_role(['head', 'department_head', 'lecturer', 'admin'], '../login.php');
$headId = (int)($_SESSION['user_id'] ?? ($user['id'] ?? 0));
$deptId = (int)($_SESSION['department_id'] ?? ($user['department_id'] ?? 0));

$msg = '';
$err = '';

$validTabs = ['home', 'students', 'results', 'courses_lecturers'];
$reqTab = strtolower(trim((string)($_POST['active_tab'] ?? ($_GET['tab'] ?? 'home'))));
$activeTab = in_array($reqTab, $validTabs, true) ? $reqTab : 'home';

$reqResSub = strtolower(trim((string)($_POST['res_sub'] ?? ($_GET['res_sub'] ?? 'pending'))));
$resSub = in_array($reqResSub, ['pending', 'history'], true) ? $reqResSub : 'pending';

function dhColExists(mysqli $conn, string $table, string $col): bool {
    $tEsc = $conn->real_escape_string($table);
    $cEsc = $conn->real_escape_string($col);
    $res = $conn->query("SHOW COLUMNS FROM `{$tEsc}` LIKE '{$cEsc}'");
    return ($res && $res->num_rows > 0);
}

function dhTableExists(mysqli $conn, string $table): bool {
    $tEsc = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '{$tEsc}'");
    return ($res && $res->num_rows > 0);
}

function dhGenerateCode(string $title, string $yearVal): string {
    $words = preg_split('/[^A-Za-z0-9]+/', strtoupper($title), -1, PREG_SPLIT_NO_EMPTY);
    $prefix = '';
    if (!empty($words)) {
        $prefix = count($words) >= 2
            ? substr($words[0], 0, 2) . substr($words[1], 0, 2)
            : substr($words[0], 0, 4);
    }
    if (strlen($prefix) < 2) {
        $prefix = 'CRS';
    }
    $yrNum = preg_match('/([1-4])/', $yearVal, $m) ? $m[1] : '1';
    return $prefix . $yrNum . random_int(10, 99);
}

function dhCalcGrade(float $total): string {
    $t = min(100.0, max(0.0, $total));
    if ($t >= 90) return 'A+';
    if ($t >= 85) return 'A';
    if ($t >= 80) return 'A-';
    if ($t >= 75) return 'B+';
    if ($t >= 70) return 'B';
    if ($t >= 65) return 'B-';
    if ($t >= 60) return 'C+';
    if ($t >= 50) return 'C';
    if ($t >= 45) return 'C-';
    if ($t >= 40) return 'D';
    return 'F';
}

$hasCourseCode = dhColExists($conn, 'courses', 'code');
$hasCourseYear = dhColExists($conn, 'courses', 'year_level');
$hasCourseSem  = dhColExists($conn, 'courses', 'semester');
$hasCourseDept = dhColExists($conn, 'courses', 'department_id');

$hasUserYear   = dhColExists($conn, 'users', 'year_level');
$hasUserSem    = dhColExists($conn, 'users', 'semester');
$hasUserSec    = dhColExists($conn, 'users', 'section');
$hasUserDept   = dhColExists($conn, 'users', 'department_id');

$regTable = dhTableExists($conn, 'enrollments') ? 'enrollments' : 'registrations';
$hasMidCol     = dhColExists($conn, $regTable, 'mid_score');
$hasAsgCol     = dhColExists($conn, $regTable, 'assignment_score');
$hasFinalCol   = dhColExists($conn, $regTable, 'final_score');
$hasProjectCol = dhColExists($conn, $regTable, 'project_score');
$hasApprovedAt = dhColExists($conn, $regTable, 'approved_at');
$hasApprovedBy = dhColExists($conn, $regTable, 'approved_by');

$yearsList = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
$semsList  = ['1st Semester', '2nd Semester'];
$secsList  = ['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'];

// Resolve valid department_id for head
if ($deptId <= 0 && $headId > 0 && $hasUserDept) {
    $dSt = $conn->prepare("SELECT department_id FROM users WHERE id = ? LIMIT 1");
    if ($dSt) {
        $dSt->bind_param('i', $headId);
        $dSt->execute();
        $dRes = $dSt->get_result();
        if ($dRow = $dRes->fetch_assoc()) {
            $deptId = (int)($dRow['department_id'] ?? 0);
        }
        $dSt->close();
    }
}
if ($deptId <= 0 && dhTableExists($conn, 'departments')) {
    $fbRes = $conn->query("SELECT id FROM departments ORDER BY id ASC LIMIT 1");
    if ($fbRes && $fbRow = $fbRes->fetch_assoc()) {
        $deptId = (int)$fbRow['id'];
    }
}
if ($deptId > 0) {
    $_SESSION['department_id'] = $deptId;
}

// Profile photo & password update handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mp_update_profile_account'])) {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } elseif ($headId > 0) {
        $didUpdate = false;
        if (!empty($_FILES['mp_profile_photo']['name']) && (int)($_FILES['mp_profile_photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo((string)$_FILES['mp_profile_photo']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                $err = 'Allowed photo types: JPG, JPEG, PNG, GIF, WEBP.';
            } elseif ((int)$_FILES['mp_profile_photo']['size'] > 3 * 1024 * 1024) {
                $err = 'Profile photo must be 3MB or smaller.';
            } else {
                $upDir = __DIR__ . '/../uploads/profiles';
                if (!is_dir($upDir)) {
                    @mkdir($upDir, 0775, true);
                }
                $fname = 'dh_' . $headId . '_' . time() . '.' . $ext;
                if (@move_uploaded_file($_FILES['mp_profile_photo']['tmp_name'], $upDir . '/' . $fname)) {
                    $relPath = 'uploads/profiles/' . $fname;
                    $stP = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                    if ($stP) {
                        $stP->bind_param('si', $relPath, $headId);
                        $stP->execute();
                        $stP->close();
                        $_SESSION['user']['profile_photo'] = $relPath;
                        $didUpdate = true;
                        $msg = 'Profile photo updated successfully.';
                    }
                } else {
                    $err = 'Failed to save uploaded photo.';
                }
            }
        }

        $newPass = (string)($_POST['mp_new_password'] ?? '');
        $confPass = (string)($_POST['mp_confirm_password'] ?? '');
        if ($err === '' && ($newPass !== '' || $confPass !== '')) {
            if (strlen($newPass) < 4) {
                $err = 'New password must be at least 4 characters.';
            } elseif ($newPass !== $confPass) {
                $err = 'New password and confirmation do not match.';
            } else {
                $hash = password_hash($newPass, PASSWORD_DEFAULT);
                $stW = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                if ($stW) {
                    $stW->bind_param('si', $hash, $headId);
                    $stW->execute();
                    $stW->close();
                    $didUpdate = true;
                    $msg = ($msg !== '' ? $msg . ' ' : '') . 'Password updated successfully.';
                }
            }
        }
        if ($err === '' && !$didUpdate) {
            $err = 'Select a photo or enter a new password.';
        }
    }
}

// Add Course
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_course'])) {
    $title     = trim((string)($_POST['title'] ?? ''));
    $codeVal   = strtoupper(trim((string)($_POST['course_code'] ?? '')));
    $yearVal   = trim((string)($_POST['year_level'] ?? '1st Year'));
    $semVal    = trim((string)($_POST['semester'] ?? '1st Semester'));
    $activeTab = 'courses_lecturers';

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } elseif ($title === '') {
        $err = 'Course title is required.';
    } else {
        if ($codeVal === '') {
            $codeVal = dhGenerateCode($title, $yearVal);
        }
        $cols = ['title'];
        $vals = [$title];
        $types = 's';
        if ($hasCourseCode) { $cols[] = 'code'; $vals[] = $codeVal; $types .= 's'; }
        if ($hasCourseYear) { $cols[] = 'year_level'; $vals[] = $yearVal; $types .= 's'; }
        if ($hasCourseSem)  { $cols[] = 'semester'; $vals[] = $semVal; $types .= 's'; }
        if ($hasCourseDept && $deptId > 0) { $cols[] = 'department_id'; $vals[] = $deptId; $types .= 'i'; }

        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $st = $conn->prepare("INSERT INTO courses (" . implode(', ', $cols) . ") VALUES ({$placeholders})");
        if ($st) {
            $st->bind_param($types, ...$vals);
            if ($st->execute()) {
                $msg = "Course '{$title}' ({$codeVal}) added for {$yearVal} - {$semVal}.";
            } else {
                $err = 'Failed to add course: ' . $st->error;
            }
            $st->close();
        }
    }
}

// Edit / Update Course
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_course'])) {
    $courseId  = (int)($_POST['course_id'] ?? 0);
    $title     = trim((string)($_POST['edit_title'] ?? ''));
    $codeVal   = strtoupper(trim((string)($_POST['edit_code'] ?? '')));
    $yearVal   = trim((string)($_POST['edit_year'] ?? '1st Year'));
    $semVal    = trim((string)($_POST['edit_sem'] ?? '1st Semester'));
    $activeTab = 'courses_lecturers';

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } elseif ($courseId <= 0 || $title === '') {
        $err = 'Valid course and title are required to update.';
    } else {
        if ($codeVal === '') {
            $codeVal = dhGenerateCode($title, $yearVal);
        }
        $sets = ['title = ?'];
        $params = [$title];
        $types = 's';
        if ($hasCourseCode) { $sets[] = 'code = ?'; $params[] = $codeVal; $types .= 's'; }
        if ($hasCourseYear) { $sets[] = 'year_level = ?'; $params[] = $yearVal; $types .= 's'; }
        if ($hasCourseSem)  { $sets[] = 'semester = ?'; $params[] = $semVal; $types .= 's'; }

        $where = 'id = ?';
        $params[] = $courseId;
        $types .= 'i';
        if ($hasCourseDept && $deptId > 0) {
            $where .= ' AND department_id = ?';
            $params[] = $deptId;
            $types .= 'i';
        }
        $st = $conn->prepare("UPDATE courses SET " . implode(', ', $sets) . " WHERE {$where}");
        if ($st) {
            $st->bind_param($types, ...$params);
            if ($st->execute()) {
                $msg = "Course '{$title}' ({$codeVal}) updated successfully.";
            } else {
                $err = 'Failed to update course.';
            }
            $st->close();
        }
    }
}

// Delete Course
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_course'])) {
    $courseId  = (int)($_POST['course_id'] ?? 0);
    $activeTab = 'courses_lecturers';

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } elseif ($courseId > 0) {
        $delEnroll = $conn->prepare("DELETE FROM `{$regTable}` WHERE course_id = ?");
        if ($delEnroll) {
            $delEnroll->bind_param('i', $courseId);
            $delEnroll->execute();
            $delEnroll->close();
        }
        $where = 'id = ?';
        $params = [$courseId];
        $types = 'i';
        if ($hasCourseDept && $deptId > 0) {
            $where .= ' AND department_id = ?';
            $params[] = $deptId;
            $types .= 'i';
        }
        $st = $conn->prepare("DELETE FROM courses WHERE {$where}");
        if ($st) {
            $st->bind_param($types, ...$params);
            if ($st->execute()) {
                $msg = 'Course deleted successfully.';
            } else {
                $err = 'Failed to delete course.';
            }
            $st->close();
        }
    }
}

// Edit Result
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_edit_result'])) {
    $enrollId  = (int)($_POST['enrollment_id'] ?? 0);
    $mid       = min(20.0, max(0.0, round((float)($_POST['mid_score'] ?? 0), 2)));
    $asg       = min(20.0, max(0.0, round((float)($_POST['assignment_score'] ?? 0), 2)));
    $finalSc   = min(40.0, max(0.0, round((float)($_POST['final_score'] ?? 0), 2)));
    $proj      = min(20.0, max(0.0, round((float)($_POST['project_score'] ?? 0), 2)));
    $activeTab = 'results';
    $resSub    = 'pending';

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } elseif ($enrollId > 0) {
        $total = min(100.0, round($mid + $asg + $finalSc + $proj, 2));
        $grade = dhCalcGrade($total);
        $sets = [];
        $params = [];
        $types = '';
        if ($hasMidCol)     { $sets[] = 'mid_score = ?'; $params[] = $mid; $types .= 'd'; }
        if ($hasAsgCol)     { $sets[] = 'assignment_score = ?'; $params[] = $asg; $types .= 'd'; }
        if ($hasFinalCol)   { $sets[] = 'final_score = ?'; $params[] = $finalSc; $types .= 'd'; }
        if ($hasProjectCol) { $sets[] = 'project_score = ?'; $params[] = $proj; $types .= 'd'; }
        $sets[] = 'score = ?'; $params[] = $total; $types .= 'd';
        $sets[] = 'grade = ?'; $params[] = $grade; $types .= 's';
        $params[] = $enrollId; $types .= 'i';

        $st = $conn->prepare("UPDATE `{$regTable}` SET " . implode(', ', $sets) . " WHERE id = ?");
        if ($st) {
            $st->bind_param($types, ...$params);
            if ($st->execute()) {
                $msg = "Student result updated ({$total} / 100, Grade {$grade}).";
            } else {
                $err = 'Failed to update student result.';
            }
            $st->close();
        }
    }
}

// Approve Result
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_result'])) {
    $enrollId  = (int)($_POST['enrollment_id'] ?? 0);
    $activeTab = 'results';
    $resSub    = 'history';

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } elseif ($enrollId > 0) {
        $sqlUp = "UPDATE `{$regTable}` SET grade_status = 'approved'";
        if ($hasApprovedAt) { $sqlUp .= ', approved_at = NOW()'; }
        if ($hasApprovedBy) { $sqlUp .= ', approved_by = ' . (int)$headId; }
        $sqlUp .= ' WHERE id = ?';
        $st = $conn->prepare($sqlUp);
        if ($st) {
            $st->bind_param('i', $enrollId);
            if ($st->execute()) {
                $msg = 'Result approved and locked in history.';
            } else {
                $err = 'Failed to approve result.';
            }
            $st->close();
        }
    }
}

$headInfo = [
    'full_name' => (string)($user['full_name'] ?? 'Department Head'),
    'email' => (string)($user['email'] ?? ''),
    'dept_name' => 'Department',
    'profile_photo' => (string)($user['profile_photo'] ?? ''),
];
$hSql = "SELECT u.full_name, u.email, u.profile_photo"
    . ($hasUserDept ? ", COALESCE(d.name, 'Department') AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id WHERE u.id = ? LIMIT 1"
                   : ", 'Department' AS dept_name FROM users u WHERE u.id = ? LIMIT 1");
$hSt = $conn->prepare($hSql);
if ($hSt) {
    $hSt->bind_param('i', $headId);
    $hSt->execute();
    $hR = $hSt->get_result();
    if ($hRow = $hR->fetch_assoc()) {
        $headInfo['full_name'] = (string)$hRow['full_name'];
        $headInfo['email'] = (string)$hRow['email'];
        $headInfo['dept_name'] = (string)$hRow['dept_name'];
        $headInfo['profile_photo'] = (string)($hRow['profile_photo'] ?? '');
    }
    $hSt->close();
}

$stuYear = trim((string)($_GET['stu_year'] ?? ''));
$stuSem  = trim((string)($_GET['stu_sem'] ?? ''));
$stuSec  = in_array(trim((string)($_GET['stu_sec'] ?? '')), $secsList, true) ? trim((string)$_GET['stu_sec']) : '';

$resYear = trim((string)($_GET['res_year'] ?? ''));
$resSem  = trim((string)($_GET['res_sem'] ?? ''));
$resSec  = in_array(trim((string)($_GET['res_sec'] ?? '')), $secsList, true) ? trim((string)$_GET['res_sec']) : '';

$crsYear = trim((string)($_GET['crs_year'] ?? ''));
$crsSem  = trim((string)($_GET['crs_sem'] ?? ''));
$crsFiltered = isset($_GET['crs_filter']) && $_GET['crs_filter'] === '1';

$lecYear = trim((string)($_GET['lec_year'] ?? ''));
$lecSem  = trim((string)($_GET['lec_sem'] ?? ''));
$lecSec  = in_array(trim((string)($_GET['lec_sec'] ?? '')), $secsList, true) ? trim((string)$_GET['lec_sec']) : '';

$editCourseId = (int)($_GET['edit_course'] ?? 0);
$editResultId = (int)($_GET['edit_result'] ?? 0);

// Students list
$students = [];
$sSql = "SELECT DISTINCT u.id, u.full_name, u.email"
    . ($hasUserYear ? ", COALESCE(NULLIF(TRIM(u.year_level), ''), '-') AS year_level" : ", '-' AS year_level")
    . ($hasUserSem  ? ", COALESCE(NULLIF(TRIM(u.semester), ''), '-') AS semester"     : ", '-' AS semester")
    . ($hasUserSec  ? ", COALESCE(NULLIF(TRIM(u.section), ''), '-') AS section"       : ", '-' AS section")
    . ($hasUserDept ? ", COALESCE(d.name, ?) AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id" : ", ? AS dept_name FROM users u");
$sWhere = ["LOWER(TRIM(u.role)) = 'student'"];
$sParams = [$headInfo['dept_name']];
$sTypes = 's';
if ($hasUserDept && $deptId > 0) { $sWhere[] = 'u.department_id = ?'; $sParams[] = $deptId; $sTypes .= 'i'; }
if ($stuYear !== '' && $hasUserYear) { $sWhere[] = "LOWER(TRIM(COALESCE(u.year_level, ''))) = LOWER(TRIM(?))"; $sParams[] = $stuYear; $sTypes .= 's'; }
if ($stuSem !== '' && $hasUserSem)   { $sWhere[] = "LOWER(TRIM(COALESCE(u.semester, ''))) = LOWER(TRIM(?))";   $sParams[] = $stuSem;  $sTypes .= 's'; }
if ($stuSec !== '' && $hasUserSec)   { $sWhere[] = "LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))";    $sParams[] = $stuSec;  $sTypes .= 's'; }
$sSql .= ' WHERE ' . implode(' AND ', $sWhere) . ' ORDER BY u.full_name ASC';
$sSt = $conn->prepare($sSql);
if ($sSt) {
    $sSt->bind_param($sTypes, ...$sParams);
    $sSt->execute();
    $sR = $sSt->get_result();
    while ($row = $sR->fetch_assoc()) { $students[] = $row; }
    $sSt->close();
}

// Results
$pendingResults = [];
$historyResults = [];
$midSel = $hasMidCol ? 'e.mid_score' : '0 AS mid_score';
$asgSel = $hasAsgCol ? 'e.assignment_score' : '0 AS assignment_score';
$finSel = $hasFinalCol ? 'e.final_score' : '0 AS final_score';
$prjSel = $hasProjectCol ? 'e.project_score' : '0 AS project_score';

$rBase = "SELECT e.id, {$midSel}, {$asgSel}, {$finSel}, {$prjSel}, e.score, e.grade, e.grade_status,
                 u.full_name AS student_name, u.email AS student_email, c.title AS course_title"
    . ($hasCourseYear ? ", COALESCE(c.year_level, '-') AS year_level" : ", '-' AS year_level")
    . ($hasCourseSem  ? ", COALESCE(c.semester, '-') AS semester"   : ", '-' AS semester")
    . ($hasUserSec    ? ", COALESCE(NULLIF(TRIM(u.section), ''), '-') AS section" : ", '-' AS section")
    . " FROM `{$regTable}` e JOIN users u ON e.student_id = u.id JOIN courses c ON e.course_id = c.id WHERE 1=1";
$rParams = [];
$rTypes = '';
if ($hasCourseDept && $deptId > 0) { $rBase .= ' AND c.department_id = ?'; $rParams[] = $deptId; $rTypes .= 'i'; }
if ($hasCourseYear && $resYear !== '') { $rBase .= ' AND c.year_level = ?'; $rParams[] = $resYear; $rTypes .= 's'; }
if ($hasCourseSem && $resSem !== '')   { $rBase .= ' AND c.semester = ?';   $rParams[] = $resSem;  $rTypes .= 's'; }
if ($hasUserSec && $resSec !== '')     { $rBase .= " AND LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))"; $rParams[] = $resSec; $rTypes .= 's'; }

$pSt = $conn->prepare($rBase . " AND LOWER(TRIM(COALESCE(e.grade_status, ''))) IN ('submitted_to_head', 'pending_head', 'submitted') ORDER BY e.id DESC");
if ($pSt) {
    if (!empty($rParams)) { $pSt->bind_param($rTypes, ...$rParams); }
    $pSt->execute();
    $pR = $pSt->get_result();
    while ($row = $pR->fetch_assoc()) { $pendingResults[] = $row; }
    $pSt->close();
}

$hStRes = $conn->prepare($rBase . " AND LOWER(TRIM(COALESCE(e.grade_status, ''))) IN ('approved', 'approved_by_head', 'published') ORDER BY e.id DESC");
if ($hStRes) {
    if (!empty($rParams)) { $hStRes->bind_param($rTypes, ...$rParams); }
    $hStRes->execute();
    $hRRes = $hStRes->get_result();
    while ($row = $hRRes->fetch_assoc()) { $historyResults[] = $row; }
    $hStRes->close();
}

// Courses
$courses = [];
$cSql = "SELECT c.id, c.title"
    . ($hasCourseCode ? ", COALESCE(NULLIF(TRIM(c.code), ''), '-') AS code" : ", '-' AS code")
    . ($hasCourseYear ? ", COALESCE(c.year_level, '-') AS year_level"        : ", '-' AS year_level")
    . ($hasCourseSem  ? ", COALESCE(c.semester, '-') AS semester"          : ", '-' AS semester")
    . " FROM courses c";
$cWhere = [];
$cParams = [];
$cTypes = '';
if ($hasCourseDept && $deptId > 0) { $cWhere[] = 'c.department_id = ?'; $cParams[] = $deptId; $cTypes .= 'i'; }
if ($hasCourseYear && $crsYear !== '') { $cWhere[] = 'c.year_level = ?'; $cParams[] = $crsYear; $cTypes .= 's'; }
if ($hasCourseSem && $crsSem !== '')   { $cWhere[] = 'c.semester = ?';   $cParams[] = $crsSem;  $cTypes .= 's'; }
if (!empty($cWhere)) { $cSql .= ' WHERE ' . implode(' AND ', $cWhere); }
$cSql .= ' ORDER BY c.id DESC';
$cSt = $conn->prepare($cSql);
if ($cSt) {
    if (!empty($cParams)) { $cSt->bind_param($cTypes, ...$cParams); }
    $cSt->execute();
    $cR = $cSt->get_result();
    while ($row = $cR->fetch_assoc()) {
        if ($row['code'] === '-') {
            $row['code'] = dhGenerateCode((string)$row['title'], (string)$row['year_level']);
        }
        $courses[] = $row;
    }
    $cSt->close();
}

// Lecturers & Heads in department
$lecturers = [];
$lSql = "SELECT u.id, u.full_name, u.email, u.role"
    . ($hasUserYear ? ", COALESCE(NULLIF(TRIM(u.year_level), ''), '-') AS year_level" : ", '-' AS year_level")
    . ($hasUserSem  ? ", COALESCE(NULLIF(TRIM(u.semester), ''), '-') AS semester"     : ", '-' AS semester")
    . ($hasUserSec  ? ", COALESCE(NULLIF(TRIM(u.section), ''), '-') AS section"       : ", '-' AS section")
    . ($hasUserDept ? ", COALESCE(d.name, ?) AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id" : ", ? AS dept_name FROM users u")
    . " WHERE LOWER(TRIM(u.role)) IN ('lecturer', 'head', 'department_head', 'instructor', 'teacher')";
$lParams = [$headInfo['dept_name']];
$lTypes = 's';
if ($hasUserDept && $deptId > 0) { $lSql .= ' AND u.department_id = ?'; $lParams[] = $deptId; $lTypes .= 'i'; }
if ($hasUserYear && $lecYear !== '') { $lSql .= " AND LOWER(TRIM(COALESCE(u.year_level, ''))) = LOWER(TRIM(?))"; $lParams[] = $lecYear; $lTypes .= 's'; }
if ($hasUserSem && $lecSem !== '')   { $lSql .= " AND LOWER(TRIM(COALESCE(u.semester, ''))) = LOWER(TRIM(?))";   $lParams[] = $lecSem;  $lTypes .= 's'; }
if ($hasUserSec && $lecSec !== '')   { $lSql .= " AND LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))";    $lParams[] = $lecSec;  $lTypes .= 's'; }
$lSql .= ' ORDER BY u.full_name ASC';
$lSt = $conn->prepare($lSql);
if ($lSt) {
    $lSt->bind_param($lTypes, ...$lParams);
    $lSt->execute();
    $lR = $lSt->get_result();
    while ($row = $lR->fetch_assoc()) { $lecturers[] = $row; }
    $lSt->close();
}

$avatarUrl = user_avatar_url($headInfo['profile_photo'] ?? '', '../');
$initial = mb_strtoupper(mb_substr($headInfo['full_name'], 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Department Head Portal - <?= e($headInfo['dept_name']) ?></title>
  <link rel="stylesheet" href="../css/motta.css">
  <style>
    .dh-grid { display:grid; grid-template-columns:260px 1fr; gap:18px; align-items:start; }
    @media (max-width:850px) { .dh-grid { grid-template-columns:1fr; } }
    .dh-tabs { display:flex; flex-direction:column; gap:8px; }
    .dh-tab-btn { text-align:left; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; background:#f8fafc; color:#0f172a; font-weight:600; cursor:pointer; }
    .dh-tab-btn.active { background:#0b5d3b; color:#fff; border-color:#0b5d3b; }
    .dh-sec { display:none; }
    .dh-sec.active { display:block; }
    .dh-table { width:100%; border-collapse:collapse; margin-top:10px; }
    .dh-table th, .dh-table td { border:1px solid #cbd5e1; padding:8px; text-align:left; }
    .dh-table th { background:#f1f5f9; }
    .dh-filters { display:flex; gap:8px; flex-wrap:wrap; margin:10px 0; }
    .dh-filters select, .dh-filters input { padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; }
  </style>
</head>
<body class="mp-body">
<?php
motta_render_nav('../', [
    ['label' => '1. Students (' . count($students) . ')', 'url' => '?tab=students'],
    ['label' => '2. Results (' . count($pendingResults) . ')', 'url' => '?tab=results'],
    ['label' => '3. Courses & Lecturers', 'url' => '?tab=courses_lecturers'],
]);
?>
<div class="mp-container">
  <?php if ($msg !== ''): ?><div class="mp-ok"><?= e($msg) ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="mp-err"><?= e($err) ?></div><?php endif; ?>

  <div class="dh-grid">
    <aside class="mp-card">
      <div style="text-align:center;margin-bottom:14px;">
        <?php if ($avatarUrl !== ''): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar">
        <?php else: ?>
          <div class="mp-avatar" style="margin:0 auto;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:1.5rem;"><?= e($initial) ?></div>
        <?php endif; ?>
        <div style="font-weight:700;margin-top:8px;"><?= e($headInfo['full_name']) ?></div>
        <div style="font-size:0.85rem;color:#475569;"><?= e($headInfo['dept_name']) ?></div>
      </div>
      <div class="dh-tabs">
        <button type="button" class="dh-tab-btn <?= $activeTab === 'home' ? 'active' : '' ?>" onclick="showDhTab('home', this)">Home</button>
        <button type="button" class="dh-tab-btn <?= $activeTab === 'students' ? 'active' : '' ?>" onclick="showDhTab('students', this)">1. Students (<?= count($students) ?>)</button>
        <button type="button" class="dh-tab-btn <?= $activeTab === 'results' ? 'active' : '' ?>" onclick="showDhTab('results', this)">2. Results (<?= count($pendingResults) ?>)</button>
        <button type="button" class="dh-tab-btn <?= $activeTab === 'courses_lecturers' ? 'active' : '' ?>" onclick="showDhTab('courses_lecturers', this)">3. Courses &amp; Lecturers</button>
      </div>
    </aside>

    <main>
      <section id="dh-sec-home" class="mp-card dh-sec <?= $activeTab === 'home' ? 'active' : '' ?>">
        <h2 style="margin-top:0;">Welcome, <?= e($headInfo['full_name']) ?></h2>
        <p class="mp-subtitle">Department Head Portal — <strong><?= e($headInfo['dept_name']) ?></strong></p>

        <form method="POST" enctype="multipart/form-data" style="margin-top:16px;">
          <?= csrf_field() ?>
          <input type="hidden" name="mp_update_profile_account" value="1">
          <div class="mp-group"><label>Update Profile Photo</label><input type="file" name="mp_profile_photo" accept="image/*"></div>
          <div class="mp-group"><label>New Password</label><input type="password" name="mp_new_password"></div>
          <div class="mp-group"><label>Confirm Password</label><input type="password" name="mp_confirm_password"></div>
          <button type="submit" class="mp-btn">Save Profile Changes</button>
        </form>
      </section>

      <section id="dh-sec-students" class="mp-card dh-sec <?= $activeTab === 'students' ? 'active' : '' ?>">
        <h2 style="margin-top:0;">Department Students (<?= count($students) ?>)</h2>
        <form method="GET" class="dh-filters">
          <input type="hidden" name="tab" value="students">
          <select name="stu_year">
            <option value="">All Years</option>
            <?php foreach ($yearsList as $yl): ?><option value="<?= e($yl) ?>" <?= $stuYear === $yl ? 'selected' : '' ?>><?= e($yl) ?></option><?php endforeach; ?>
          </select>
          <select name="stu_sem">
            <option value="">All Semesters</option>
            <?php foreach ($semsList as $sm): ?><option value="<?= e($sm) ?>" <?= $stuSem === $sm ? 'selected' : '' ?>><?= e($sm) ?></option><?php endforeach; ?>
          </select>
          <select name="stu_sec">
            <option value="">All Sections</option>
            <?php foreach ($secsList as $sc): ?><option value="<?= e($sc) ?>" <?= $stuSec === $sc ? 'selected' : '' ?>><?= e($sc) ?></option><?php endforeach; ?>
          </select>
          <button type="submit" class="mp-btn" style="width:auto;">Filter</button>
        </form>
        <table class="dh-table">
          <thead><tr><th>#</th><th>Name</th><th>Email</th><th>Year</th><th>Semester</th><th>Section</th></tr></thead>
          <tbody>
          <?php if (empty($students)): ?>
            <tr><td colspan="6">No students found.</td></tr>
          <?php else: foreach ($students as $i => $stRow): ?>
            <tr>
              <td><?= $i + 1 ?></td>
              <td><?= e($stRow['full_name']) ?></td>
              <td><?= e($stRow['email']) ?></td>
              <td><?= e($stRow['year_level']) ?></td>
              <td><?= e($stRow['semester']) ?></td>
              <td><?= e($stRow['section']) ?></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </section>

      <section id="dh-sec-results" class="mp-card dh-sec <?= $activeTab === 'results' ? 'active' : '' ?>">
        <h2 style="margin-top:0;">Pending Results (<?= count($pendingResults) ?>) &amp; Approved History (<?= count($historyResults) ?>)</h2>
        <table class="dh-table">
          <thead><tr><th>Student</th><th>Course</th><th>Score</th><th>Grade</th><th>Status</th><th>Action</th></tr></thead>
          <tbody>
          <?php if (empty($pendingResults)): ?>
            <tr><td colspan="6">No pending results to approve.</td></tr>
          <?php else: foreach ($pendingResults as $rl): ?>
            <tr>
              <td><?= e($rl['student_name']) ?></td>
              <td><?= e($rl['course_title']) ?></td>
              <td><?= e((string)($rl['score'] ?? 0)) ?></td>
              <td><?= e((string)($rl['grade'] ?? '-')) ?></td>
              <td><?= e((string)($rl['grade_status'] ?? 'submitted')) ?></td>
              <td>
                <form method="POST" style="display:inline;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="active_tab" value="results">
                  <input type="hidden" name="enrollment_id" value="<?= (int)$rl['id'] ?>">
                  <button type="submit" name="approve_result" class="mp-btn" style="width:auto;padding:6px 12px;">Approve</button>
                </form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </section>

      <section id="dh-sec-courses_lecturers" class="mp-card dh-sec <?= $activeTab === 'courses_lecturers' ? 'active' : '' ?>">
        <h2 style="margin-top:0;">Add Course</h2>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="active_tab" value="courses_lecturers">
          <div class="mp-group"><label>Course Title</label><input type="text" name="title" required></div>
          <div class="mp-group"><label>Course Code (Optional)</label><input type="text" name="course_code"></div>
          <div class="mp-group"><label>Year Level</label><select name="year_level"><?php foreach ($yearsList as $yl): ?><option value="<?= e($yl) ?>"><?= e($yl) ?></option><?php endforeach; ?></select></div>
          <div class="mp-group"><label>Semester</label><select name="semester"><?php foreach ($semsList as $sm): ?><option value="<?= e($sm) ?>"><?= e($sm) ?></option><?php endforeach; ?></select></div>
          <button type="submit" name="add_course" class="mp-btn">Add Course</button>
        </form>

        <h3 style="margin-top:20px;">Courses (<?= count($courses) ?>)</h3>
        <table class="dh-table">
          <thead><tr><th>Code</th><th>Title</th><th>Year</th><th>Semester</th><th>Action</th></tr></thead>
          <tbody>
          <?php if (empty($courses)): ?>
            <tr><td colspan="5">No courses found.</td></tr>
          <?php else: foreach ($courses as $cRow): ?>
            <tr>
              <td><?= e($cRow['code']) ?></td>
              <td><?= e($cRow['title']) ?></td>
              <td><?= e($cRow['year_level']) ?></td>
              <td><?= e($cRow['semester']) ?></td>
              <td>
                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete course?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="active_tab" value="courses_lecturers">
                  <input type="hidden" name="course_id" value="<?= (int)$cRow['id'] ?>">
                  <button type="submit" name="delete_course" class="mp-btn" style="width:auto;padding:6px 12px;background:#991b1b;">Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>

        <h3 style="margin-top:20px;">Department Lecturers &amp; Heads (<?= count($lecturers) ?>)</h3>
        <table class="dh-table">
          <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Section</th></tr></thead>
          <tbody>
          <?php if (empty($lecturers)): ?>
            <tr><td colspan="4">No lecturers found.</td></tr>
          <?php else: foreach ($lecturers as $lec): ?>
            <tr>
              <td><?= e($lec['full_name']) ?></td>
              <td><?= e($lec['email']) ?></td>
              <td><?= e($lec['role']) ?></td>
              <td><?= e($lec['section']) ?></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </section>
    </main>
  </div>
</div>
<script src="../js/motta.js"></script>
<script>
function showDhTab(tabName, btn) {
  document.querySelectorAll('.dh-sec').forEach(function (s) { s.classList.remove('active'); });
  document.querySelectorAll('.dh-tab-btn').forEach(function (b) { b.classList.remove('active'); });
  var el = document.getElementById('dh-sec-' + tabName);
  if (el) el.classList.add('active');
  if (btn) btn.classList.add('active');
}
</script>
</body>
</html>