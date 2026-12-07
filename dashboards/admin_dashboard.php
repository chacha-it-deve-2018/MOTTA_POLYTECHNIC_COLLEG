<?php
function mp_admin_valid_course_id($conn, $deptId = 0) {
    if (!($conn instanceof mysqli)) { return 1; }
    $deptId = (int)$deptId;
    if ($deptId > 0) {
        $q = $conn->query("SELECT id FROM courses WHERE department_id = " . $deptId . " ORDER BY id ASC LIMIT 1");
        if ($q && ($r = $q->fetch_assoc()) && (int)($r["id"] ?? 0) > 0) {
            return (int)$r["id"];
        }
    }
    $q2 = $conn->query("SELECT id FROM courses ORDER BY id ASC LIMIT 1");
    if ($q2 && ($r2 = $q2->fetch_assoc()) && (int)($r2["id"] ?? 0) > 0) {
        return (int)$r2["id"];
    }
    $fallbackDept = $deptId > 0 ? $deptId : 1;
    $chkD = $conn->query("SELECT id FROM departments WHERE id = " . $fallbackDept . " LIMIT 1");
    if (!$chkD || $chkD->num_rows === 0) {
        $qD = $conn->query("SELECT id FROM departments ORDER BY id ASC LIMIT 1");
        if ($qD && ($rD = $qD->fetch_assoc()) && (int)($rD["id"] ?? 0) > 0) {
            $fallbackDept = (int)$rD["id"];
        }
    }
    $conn->query("INSERT IGNORE INTO courses (title, code, department_id, year_level, semester) VALUES ('General Course', 'GEN101', " . $fallbackDept . ", '1st Year', '1st Semester')");
    $q3 = $conn->query("SELECT id FROM courses ORDER BY id ASC LIMIT 1");
    if ($q3 && ($r3 = $q3->fetch_assoc()) && (int)($r3["id"] ?? 0) > 0) {
        return (int)$r3["id"];
    }
    return 1;
}

function mp_resolve_valid_course_id($conn, $preferredCid = 0, $deptId = 0) {
    $preferredCid = (int)$preferredCid;
    $deptId = (int)$deptId;
    if (!($conn instanceof mysqli)) {
        return 0;
    }
    if ($preferredCid > 0) {
        $st = $conn->prepare("SELECT id FROM courses WHERE id = ? LIMIT 1");
        if ($st) {
            $st->bind_param("i", $preferredCid);
            $st->execute();
            $st->bind_result($foundId);
            if ($st->fetch() && (int)$foundId > 0) {
                $st->close();
                return (int)$foundId;
            }
            $st->close();
        }
    }
    if ($deptId > 0) {
        $st = $conn->prepare("SELECT id FROM courses WHERE department_id = ? ORDER BY id ASC LIMIT 1");
        if ($st) {
            $st->bind_param("i", $deptId);
            $st->execute();
            $st->bind_result($foundId);
            if ($st->fetch() && (int)$foundId > 0) {
                $st->close();
                return (int)$foundId;
            }
            $st->close();
        }
    }
    $res = $conn->query("SELECT id FROM courses ORDER BY id ASC LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        return (int)$row["id"];
    }
    return 0;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$dbCandidates = [
    __DIR__ . '/../config/db.php',
    __DIR__ . '/../../config/db.php',
    getenv('HOME') . '/www/motta_poly/config/db.php',
];
foreach ($dbCandidates as $dbFile) {
    if ($dbFile && file_exists($dbFile)) {
        require_once $dbFile;
        break;
    }
}

if (isset($conn) && $conn instanceof mysqli) {
    @$conn->set_charset('utf8mb4');
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    @session_destroy();
    header('Location: ../index.php');
    exit;
}

$msg = '';
$err = '';

$cfgDir = __DIR__ . '/../config';
if (!is_dir($cfgDir)) {
    @mkdir($cfgDir, 0777, true);
}
$deadlineFile = $cfgDir . '/head_course_deadline.txt';
$noticesFile  = $cfgDir . '/student_notices.json';
$paymentsFile = $cfgDir . '/monthly_payments.json';

$headDeadline = file_exists($deadlineFile) ? trim((string)file_get_contents($deadlineFile)) : '';
$noticesList  = file_exists($noticesFile) ? (json_decode((string)file_get_contents($noticesFile), true) ?: []) : [];
$paymentsList = file_exists($paymentsFile) ? (json_decode((string)file_get_contents($paymentsFile), true) ?: []) : [];
$adminId = (int)($_SESSION['user_id'] ?? $_SESSION['id'] ?? 0);

// A "Section" (Section 1 - Section 5) separates classes inside the same Department / Year / Semester.
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $__cs = $conn->query("SHOW COLUMNS FROM users LIKE 'section'");
        if ($__cs && $__cs->num_rows === 0) {
            $conn->query("ALTER TABLE users ADD COLUMN section VARCHAR(20) NULL DEFAULT NULL AFTER semester");
        }
    } catch (Throwable $__e) { /* column could not be added automatically; see phpMyAdmin note */ }
}
$adminName = (string)($_SESSION['full_name'] ?? 'System Administrator');
$adminLogo  = '../assets/motta_logo.jpg';
$adminPhoto = '';

if (isset($conn) && $conn instanceof mysqli) {
    if ($adminId <= 0) {
        $qAdm = $conn->query("SELECT id, full_name, profile_photo FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
        if ($qAdm && $rAdm = $qAdm->fetch_assoc()) {
            $adminId = (int)$rAdm['id'];
            $adminName = (string)($rAdm['full_name'] ?: $adminName);
            if (!empty($rAdm['profile_photo'])) {
                $adminPhoto = (string)$rAdm['profile_photo'];
            }
        }
    } else {
        $stAdm = $conn->prepare("SELECT full_name, profile_photo FROM users WHERE id = ? LIMIT 1");
        if ($stAdm) {
            $stAdm->bind_param("i", $adminId);
            $stAdm->execute();
            $resAdm = $stAdm->get_result();
            if ($resAdm && $rAdm = $resAdm->fetch_assoc()) {
                if (!empty($rAdm['full_name'])) $adminName = (string)$rAdm['full_name'];
                if (!empty($rAdm['profile_photo'])) $adminPhoto = (string)$rAdm['profile_photo'];
            }
            $stAdm->close();
        }
    }
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($conn) && $conn instanceof mysqli) {
    // 1. Update Admin Photo & Password
    if (isset($_POST['action_save_profile'])) {
        $didSomething = false;
        if (!empty($_FILES['admin_photo']['name']) && (int)($_FILES['admin_photo']['error'] ?? 4) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo((string)$_FILES['admin_photo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                $upDir = __DIR__ . '/../uploads/profiles';
                if (!is_dir($upDir)) @mkdir($upDir, 0777, true);
                $fname = 'admin_' . $adminId . '_' . time() . '.' . $ext;
                $target = $upDir . '/' . $fname;
                if (@move_uploaded_file($_FILES['admin_photo']['tmp_name'], $target) || @copy($_FILES['admin_photo']['tmp_name'], $target)) {
                    @chmod($target, 0644);
                    $dbPath = '../uploads/profiles/' . $fname;
                    $stP = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
                    if ($stP) {
                        $stP->bind_param("si", $dbPath, $adminId);
                        $stP->execute();
                        $stP->close();
                    }
                    $adminPhoto = $dbPath;
                    $_SESSION['profile_photo'] = $dbPath;
                    $didSomething = true;
                    $msg = 'Admin photo updated successfully.';
                }
            } else {
                $err = 'Allowed image types: JPG, JPEG, PNG, GIF, WEBP.';
            }
        }

        $np1 = (string)($_POST['new_password'] ?? '');
        $np2 = (string)($_POST['confirm_password'] ?? '');
        if ($np1 !== '' || $np2 !== '') {
            if (strlen($np1) < 4) {
                $err = 'Password must be at least 4 characters.';
            } elseif ($np1 !== $np2) {
                $err = 'Passwords do not match.';
            } else {
                $hash = password_hash($np1, PASSWORD_DEFAULT);
                $stPw = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                if ($stPw) {
                    $stPw->bind_param("si", $hash, $adminId);
                    if ($stPw->execute()) {
                        $didSomething = true;
                        $msg = ($msg !== '' ? $msg . ' ' : '') . 'Admin password updated successfully.';
                    }
                    $stPw->close();
                }
            }
        }

        if (!$didSomething && $err === '') {
            $err = 'Please choose a photo or enter a new password.';
        }
    }

    // 2. Add Department
    if (isset($_POST['action_add_dept'])) {
        $dName = trim((string)($_POST['dept_name'] ?? ''));
        $dCode = trim((string)($_POST['dept_code'] ?? ''));
        if ($dName !== '') {
            $stD = $conn->prepare("INSERT INTO departments (name, code) VALUES (?, ?)");
            if ($stD) {
                $stD->bind_param("ss", $dName, $dCode);
                if ($stD->execute()) {
                    $msg = 'Department "' . $dName . '" added.';
                } else {
                    $err = 'Error adding department: ' . $stD->error;
                }
                $stD->close();
            }
        } else {
            $err = 'Department name is required.';
        }
    }

    // 3. Create User Account
    if (isset($_POST['action_create_user'])) {
        $uName = trim((string)($_POST['full_name'] ?? ''));
        $uMail = trim((string)($_POST['email'] ?? ''));
        $uPass = (string)($_POST['password'] ?? '');
        $uRole = trim((string)($_POST['role'] ?? 'student'));
        $uDept = (int)($_POST['department_id'] ?? 0);
        $uYear = trim((string)($_POST['year_level'] ?? ''));
        $uSem  = trim((string)($_POST['semester'] ?? ''));
        if (!in_array($uRole, ['student', 'lecturer'], true)) { $uYear = ''; $uSem = ''; }
        $yearDb = $uYear !== '' ? $uYear : null;
        $semDb  = $uSem !== '' ? $uSem : null;
        $uSec = trim((string)($_POST['section'] ?? ''));
        if (!in_array($uRole, ['student', 'lecturer'], true)) { $uSec = ''; }
        $secDb = $uSec !== '' ? $uSec : null;
        $allowedRoles = ['admin', 'department_head', 'lecturer', 'student', 'staff'];
        if ($uName !== '' && $uMail !== '' && strlen($uPass) >= 4 && in_array($uRole, $allowedRoles, true)) {
            $hash = password_hash($uPass, PASSWORD_DEFAULT);
            $deptVal = $uDept > 0 ? $uDept : null;
            $stU = $conn->prepare("INSERT INTO users (full_name, email, password, role, department_id, year_level, semester, section, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')");
            if ($stU) {
                $stU->bind_param("ssssisss", $uName, $uMail, $hash, $uRole, $deptVal, $yearDb, $semDb, $secDb);
                if ($stU->execute()) {
                    $msg = 'User account created for ' . $uName . ' (' . $uRole . ').';
                } else {
                    $err = 'Error creating account: ' . $stU->error;
                }
                $stU->close();
            }
        } else {
            $err = 'Fill full name, email, password (min 4 chars), and role.';
        }
    }

    // 4. Toggle User Status
    if (isset($_POST['action_toggle_user'])) {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid > 0 && $uid !== $adminId) {
            $cur = $conn->query("SELECT status FROM users WHERE id = " . $uid . " LIMIT 1");
            if ($cur && $rCur = $cur->fetch_assoc()) {
                $next = ($rCur['status'] === 'active') ? 'inactive' : 'active';
                $stT = $conn->prepare("UPDATE users SET status = ? WHERE id = ?");
                if ($stT) {
                    $stT->bind_param("si", $next, $uid);
                    $stT->execute();
                    $stT->close();
                    $msg = 'User status changed to ' . $next . '.';
                }
            }
        }
    }

    // 5. Update Lecturer / Department Head
    if (isset($_POST['action_update_leader'])) {
        $lid = (int)($_POST['leader_id'] ?? 0);
        $lname = trim((string)($_POST['full_name'] ?? ''));
        $lmail = trim((string)($_POST['email'] ?? ''));
        $lrole = trim((string)($_POST['role'] ?? 'lecturer'));
        $ldept = (int)($_POST['department_id'] ?? 0);
        if ($lid > 0 && $lname !== '' && in_array($lrole, ['lecturer', 'department_head'], true)) {
            $deptVal = $ldept > 0 ? $ldept : null;
            $stL = $conn->prepare("UPDATE users SET full_name = ?, email = ?, role = ?, department_id = ? WHERE id = ?");
            if ($stL) {
                $stL->bind_param("sssii", $lname, $lmail, $lrole, $deptVal, $lid);
                if ($stL->execute()) {
                    $msg = 'Updated ' . $lname . ' (' . $lrole . ').';
                } else {
                    $err = 'Update failed: ' . $stL->error;
                }
                $stL->close();
            }
        }
    }

    // 6. Send Course by Year & Semester to Department + Deadline
    if (isset($_POST['action_send_course'])) {
        $cDept = (int)($_POST['course_dept_id'] ?? 0);
        $cLec  = (int)($_POST['course_lec_id'] ?? 0);
        $cYear = trim((string)($_POST['year_level'] ?? '1st Year'));
        $cSem  = trim((string)($_POST['semester'] ?? '1st Semester'));
        $cCode = trim((string)($_POST['course_code'] ?? ''));
        $cTitle = trim((string)($_POST['course_title'] ?? ''));
        $cDesc = trim((string)($_POST['course_desc'] ?? ''));
        $newDead = trim((string)($_POST['head_deadline'] ?? ''));

        if ($newDead !== '') {
            file_put_contents($deadlineFile, $newDead);
            $headDeadline = $newDead;
        }

        if ($cDept > 0 && $cTitle !== '') {
            $lecVal = $cLec > 0 ? $cLec : null;
            $stC = $conn->prepare("INSERT INTO courses (department_id, year_level, semester, lecturer_id, title, code, description) VALUES (?, ?, ?, ?, ?, ?, ?)");
            if ($stC) {
                $stC->bind_param("ississs", $cDept, $cYear, $cSem, $lecVal, $cTitle, $cCode, $cDesc);
                if ($stC->execute()) {
                    $msg = 'Course "' . $cTitle . '" sent for ' . $cYear . ' / ' . $cSem . '.';
                } else {
                    $err = 'Error sending course: ' . $stC->error;
                }
                $stC->close();
            }
        } elseif ($newDead !== '') {
            $msg = 'Department head course-add deadline saved: ' . $headDeadline;
        } else {
            $err = 'Select department and enter course title.';
        }
    }

    // 7. Approve Result
    if (isset($_POST['action_approve_result'])) {
        $eid = (int)($_POST['enrollment_id'] ?? 0);
        if ($eid > 0) {
            $stA = $conn->prepare("UPDATE enrollments SET status = 'approved', grade_status = 'approved' WHERE id = ?");
            if ($stA) {
                $stA->bind_param("i", $eid);
                if ($stA->execute()) {
                    $msg = 'Result approved.';
                } else {
                    $err = 'Approval error: ' . $stA->error;
                }
                $stA->close();
            }
        }
    }

    // 8. Save Monthly Payment
    if (isset($_POST['action_save_payment'])) {
        $pUser = trim((string)($_POST['pay_user'] ?? ''));
        $pMonth = trim((string)($_POST['pay_month'] ?? date('Y-m')));
        $pAmt = (float)($_POST['pay_amount'] ?? 0);
        $pType = trim((string)($_POST['pay_type'] ?? 'Salary'));
        $pStatus = trim((string)($_POST['pay_status'] ?? 'Paid'));
        if ($pUser !== '' && $pAmt >= 0) {
            array_unshift($paymentsList, [
                'id' => count($paymentsList) + 1,
                'user' => $pUser,
                'month' => $pMonth,
                'type' => $pType,
                'amount' => number_format($pAmt, 2) . ' ETB',
                'status' => $pStatus,
            ]);
            file_put_contents($paymentsFile, json_encode($paymentsList, JSON_PRETTY_PRINT));
            $msg = 'Payment recorded for ' . $pUser . '.';
        }
    }

    // 9. Publish Student Notice
    if (isset($_POST['action_save_notice'])) {
        $nTitle = trim((string)($_POST['notice_title'] ?? ''));
        $nBody = trim((string)($_POST['notice_body'] ?? ''));
        if ($nTitle !== '' && $nBody !== '') {
            array_unshift($noticesList, [
                'title' => $nTitle,
                'body' => $nBody,
                'date' => date('Y-m-d H:i'),
            ]);
            file_put_contents($noticesFile, json_encode($noticesList, JSON_PRETTY_PRINT));
            $msg = 'Student notice published.';
        }
    }
}

// Load Data for Views
$departments = [];
$usersAll = [];
$studentsRows = [];
$resultsRows = [];
$approvedGpaRows = [];
$leadersRows = [];
$lecturersList = [];

$fDept = (int)($_GET['f_dept'] ?? 0);
$fYear = trim((string)($_GET['f_year'] ?? ''));
$fSem  = trim((string)($_GET['f_sem'] ?? ''));
$fSec  = trim((string)($_GET['f_sec'] ?? ''));

$buildStudentsSql = static function($conn, $fDept, $fYear, $fSem, $fSec) {
    $sql = "SELECT u.id AS student_id, u.full_name, u.email, u.status,
                   COALESCE(d.name, 'Unassigned') AS dept_name,
                   u.year_level, u.semester, u.section
            FROM users u
            LEFT JOIN departments d ON d.id = u.department_id
            WHERE u.role = 'student'";
    if ($fDept > 0) $sql .= " AND u.department_id = " . (int)$fDept;
    if ($fYear !== '') $sql .= " AND u.year_level = '" . $conn->real_escape_string($fYear) . "'";
    if ($fSem !== '')  $sql .= " AND u.semester = '" . $conn->real_escape_string($fSem) . "'";
    if ($fSec !== '')  $sql .= " AND u.section = '" . $conn->real_escape_string($fSec) . "'";
    $sql .= " ORDER BY u.id ASC";
    return $sql;
};

if (isset($conn) && $conn instanceof mysqli) {
    $rD = $conn->query("SELECT id, name, code FROM departments ORDER BY name ASC");
    if ($rD) while ($row = $rD->fetch_assoc()) $departments[] = $row;

    $rU = $conn->query("SELECT u.id, u.full_name, u.email, u.role, u.status, u.department_id, COALESCE(d.name, '-') AS dept_name FROM users u LEFT JOIN departments d ON d.id = u.department_id ORDER BY u.id DESC");
    if ($rU) while ($row = $rU->fetch_assoc()) {
        $usersAll[] = $row;
        if ($row['role'] === 'lecturer') {
            $lecturersList[] = $row;
        }
        if (in_array($row['role'], ['lecturer', 'department_head'], true)) {
            $leadersRows[] = $row;
        }
    }

    $rS = $conn->query($buildStudentsSql($conn, $fDept, $fYear, $fSem, $fSec));
    if ($rS) while ($row = $rS->fetch_assoc()) $studentsRows[] = $row;

    $resSql = "SELECT e.id AS enrollment_id, u.full_name AS student_name, COALESCE(d.name, 'Department') AS dept_name,
                      c.year_level, c.semester, c.title AS course_title, e.score, e.grade, e.grade_status, e.status
               FROM enrollments e
               INNER JOIN users u ON u.id = e.student_id
               INNER JOIN courses c ON c.id = e.course_id
               LEFT JOIN departments d ON d.id = c.department_id
               WHERE 1=1";
    if ($fDept > 0) $resSql .= " AND c.department_id = " . $fDept;
    if ($fYear !== '') $resSql .= " AND c.year_level = '" . $conn->real_escape_string($fYear) . "'";
    if ($fSem !== '')  $resSql .= " AND c.semester = '" . $conn->real_escape_string($fSem) . "'";
    $resSql .= " ORDER BY e.id DESC";
    $rRes = $conn->query($resSql);
    if ($rRes) while ($row = $rRes->fetch_assoc()) $resultsRows[] = $row;

    $gpaSql = "SELECT u.full_name, COALESCE(d.name, 'Department') AS dept_name,
                      c.year_level, c.semester, c.title AS course_title, e.score, e.grade
               FROM enrollments e
               INNER JOIN users u ON u.id = e.student_id
               INNER JOIN courses c ON c.id = e.course_id
               LEFT JOIN departments d ON d.id = c.department_id
               WHERE e.grade_status IN ('approved', 'approved_by_head') OR e.status = 'approved'
               ORDER BY u.full_name ASC";
    $rGpa = $conn->query($gpaSql);
    if ($rGpa) while ($row = $rGpa->fetch_assoc()) $approvedGpaRows[] = $row;
}

$studentCountUnique = count(array_unique(array_map(static function($r) { return (int)($r['student_id'] ?? 0); }, $studentsRows)));

$statDepts = count($departments) > 0 ? count($departments) : 4;
$statUsers = count($usersAll) > 0 ? count($usersAll) : 7;
$statGpa   = count($approvedGpaRows) > 0 ? count(array_unique(array_map(static function($r) { return $r['full_name']; }, $approvedGpaRows))) : 1;
$statPays  = count($paymentsList) > 0 ? count($paymentsList) : 1;

$activePanel = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['active_panel'] ?? $_POST['active_panel'] ?? 'panel-home'));
if ($activePanel === '') $activePanel = 'panel-home';

$fRole = trim((string)($_GET['f_role'] ?? ''));
$fLeaderDept = (int)($_GET['f_leader_dept'] ?? 0);

$filteredLeaders = array_values(array_filter($leadersRows, static function($ld) use ($fRole, $fLeaderDept) {
    if ($fRole !== '' && ($ld['role'] ?? '') !== $fRole) return false;
    if ($fLeaderDept > 0 && (int)($ld['department_id'] ?? 0) !== $fLeaderDept) return false;
    return true;
}));

$gpaByStudent = [];
foreach ($approvedGpaRows as $gRow) {
    $sname = (string)($gRow['full_name'] ?? 'Student');
    $sc = (float)($gRow['score'] ?? 0);
    if ($sc >= 85) $pts = 4.0;
    elseif ($sc >= 75) $pts = 3.5;
    elseif ($sc >= 65) $pts = 3.0;
    elseif ($sc >= 50) $pts = 2.0;
    elseif ($sc >= 40) $pts = 1.0;
    else $pts = 0.0;

    if (!isset($gpaByStudent[$sname])) {
        $gpaByStudent[$sname] = ['sum' => 0.0, 'n' => 0, 'dept' => (string)($gRow['dept_name'] ?? '-')];
    }
    $gpaByStudent[$sname]['sum'] += $pts;
    $gpaByStudent[$sname]['n'] += 1;
}

$enrCols = [];
if (isset($conn) && $conn instanceof mysqli) {
    $qCols = $conn->query("SHOW COLUMNS FROM enrollments");
    if ($qCols) {
        while ($cRow = $qCols->fetch_assoc()) {
            $enrCols[strtolower((string)$cRow['Field'])] = (string)$cRow['Field'];
        }
    }
}

$yrCol = $enrCols['year_level'] ?? ($enrCols['year'] ?? ($enrCols['academic_year'] ?? null));
$smCol = $enrCols['semester'] ?? ($enrCols['sem'] ?? null);
$stCol = $enrCols['student_id'] ?? ($enrCols['user_id'] ?? 'student_id');
$dpCol = $enrCols['department_id'] ?? ($enrCols['dept_id'] ?? null);
$crCol = $enrCols['course_id'] ?? null;

if (isset($conn) && $conn instanceof mysqli && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_full_edit_user'])) {
    $uid    = (int)($_POST['edit_user_id'] ?? 0);
    $fname  = trim((string)($_POST['edit_full_name'] ?? ''));
    $femail = trim((string)($_POST['edit_email'] ?? ''));
    $frole  = strtolower(trim((string)($_POST['edit_role'] ?? 'staff')));
    $fdept  = (int)($_POST['edit_dept_id'] ?? 0);
    $fyear  = trim((string)($_POST['edit_year_level'] ?? ''));
    $fsem   = trim((string)($_POST['edit_semester'] ?? ''));
    $fsec   = trim((string)($_POST['edit_section'] ?? ''));
    $validSecs = ['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'];
    $fstatus = strtolower(trim((string)($_POST['edit_status'] ?? 'active')));

    $validRoles    = ['staff', 'lecturer', 'department_head', 'student', 'admin'];
    $validStatuses = ['active', 'inactive', 'suspended', 'pending'];
    $validYears    = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
    $validSems     = ['1st Semester', '2nd Semester'];

    if (!in_array($fstatus, $validStatuses, true)) { $fstatus = 'active'; }

    if ($uid <= 0 || $fname === '' || $femail === '') {
        $err = 'Name and email are required to edit a user.';
    } elseif (!in_array($frole, $validRoles, true)) {
        $err = 'Invalid role selected.';
    } elseif ($uid === (int)$adminId && ($frole !== 'admin' || $fstatus !== 'active')) {
        $err = 'You cannot change your own role or deactivate your own account.';
    } elseif (in_array($frole, ['student', 'lecturer'], true) && (!in_array($fyear, $validYears, true) || !in_array($fsem, $validSems, true))) {
        $err = 'Choose Year and Semester for a ' . $frole . ' account.';
    } elseif (in_array($frole, ['student', 'lecturer'], true) && !in_array($fsec, $validSecs, true)) {
        $err = 'Choose a Section (1 to 5) for a ' . $frole . ' account.';
    } elseif (in_array($frole, ['lecturer', 'department_head', 'student'], true) && $fdept <= 0) {
        $err = 'Choose a Department for ' . str_replace('_', ' ', $frole) . ' accounts.';
    } else {
        $deptVal = $fdept > 0 ? $fdept : null;
        $hasTerm = in_array($frole, ['student', 'lecturer'], true);
        $yearVal = $hasTerm ? $fyear : null;
        $semVal  = $hasTerm ? $fsem  : null;
        $secVal  = $hasTerm ? $fsec  : null;

        $stEdit = $conn->prepare("UPDATE users SET full_name = ?, email = ?, role = ?, department_id = ?, year_level = ?, semester = ?, section = ?, status = ? WHERE id = ?");
        if ($stEdit) {
            $stEdit->bind_param("sssissssi", $fname, $femail, $frole, $deptVal, $yearVal, $semVal, $secVal, $fstatus, $uid);
            try {
                if ($stEdit->execute()) {
                    $msg = 'Saved ' . $fname . ' — Role: ' . str_replace('_', ' ', $frole)
                         . ($hasTerm ? ', ' . $fyear . ' / ' . $fsem . ' / ' . $fsec : '') . '.';
                } else {
                    $err = 'Failed to update user: ' . $stEdit->error;
                }
            } catch (mysqli_sql_exception $eUp) {
                $err = ((int)$eUp->getCode() === 1062)
                    ? 'That email is already used by another account.'
                    : 'Failed to update user: ' . $eUp->getMessage();
            }
            $stEdit->close();
        }
    }
}

if (isset($conn) && $conn instanceof mysqli) {
    $usersAll = [];
    $qUsers = $conn->query("SELECT u.id, u.full_name, u.email, u.role, u.department_id, u.status,
                                   COALESCE(d.name, 'Unassigned') AS dept_name,
                                   u.year_level AS year_level,
                                   u.semester AS semester,
                                   u.section AS section
                            FROM users u
                            LEFT JOIN departments d ON d.id = u.department_id
                            ORDER BY u.id DESC");
    if ($qUsers) {
        while ($rowU = $qUsers->fetch_assoc()) {
            $usersAll[] = $rowU;
        }
    }
    $statUsers = count($usersAll);

    // Refresh students list after any edit (respecting Department, Year, Semester & Section filters)
    $studentsRows = [];
    $rS2 = $conn->query($buildStudentsSql($conn, $fDept, $fYear, $fSem, $fSec));
    if ($rS2) while ($row = $rS2->fetch_assoc()) $studentsRows[] = $row;
    $studentCountUnique = count(array_unique(array_map(static function($r) { return (int)($r['student_id'] ?? 0); }, $studentsRows)));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Portal — Motta Polytechnic College</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: Arial, Helvetica, sans-serif;
      background: #f1f5f9;
      color: #0f172a;
    }
    .mp-header {
      background: linear-gradient(90deg, #065f46, #047857);
      color: #ffffff;
      padding: 16px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
    }
    .mp-header-center {
      flex: 1;
      text-align: center;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
    }
    .mp-college-logo {
      width: 54px;
      height: 54px;
      border-radius: 50%;
      object-fit: cover;
      background: #ffffff;
      border: 2px solid rgba(255,255,255,0.9);
      margin-bottom: 6px;
    }
    .mp-header-title {
      margin: 0;
      font-size: 20px;
      font-weight: 800;
      line-height: 1.25;
    }
    .mp-header-sub {
      margin-top: 3px;
      font-size: 13px;
      opacity: 0.92;
    }
    .mp-logout-btn {
      background: #dc2626;
      color: #ffffff;
      text-decoration: none;
      padding: 9px 15px;
      border-radius: 8px;
      font-size: 13px;
      font-weight: 700;
      white-space: nowrap;
    }
    .mp-logout-btn:hover { background: #b91c1c; }

    .mp-nav-bar { padding: 0 24px; position: relative; }
    .mp-header-side { width: 96px; flex-shrink: 0; display: flex; align-items: center; }
    .mp-header-right { justify-content: flex-end; }
    .mp-header-pics { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 6px; }
    .mp-header-pics .mp-college-logo { margin-bottom: 0; }
    .mp-admin-initial { display: inline-flex; align-items: center; justify-content: center; color: #065f46; font-weight: 800; font-size: 22px; }
    .mp-header .mp-hamburger { background: rgba(255,255,255,0.16); border: 1px solid rgba(255,255,255,0.7); }
    .mp-header .mp-hamburger:hover { background: rgba(255,255,255,0.28); }
    .mp-drawer { position: absolute; left: 24px; top: 6px; z-index: 50; min-width: 250px; }
    @media (max-width: 640px) {
      .mp-header { padding: 10px 12px; }
      .mp-header-side { width: 70px; }
      .mp-header-title { font-size: 14px; }
      .mp-header-sub { font-size: 11px; }
      .mp-college-logo { width: 42px; height: 42px; }
      .mp-logout-btn { padding: 7px 10px; font-size: 12px; }
    }
    .mp-hamburger {
      width: 42px;
      height: 42px;
      border-radius: 8px;
      border: 1px solid #cbd5e1;
      background: #0f172a;
      color: #ffffff;
      font-size: 20px;
      font-weight: 800;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }
    .mp-drawer {
      display: none;
      flex-direction: column;
      gap: 5px;
      background: #0f172a;
      padding: 12px;
      border-radius: 12px;
      margin-top: 8px;
      max-width: 360px;
      box-shadow: 0 12px 28px rgba(15, 23, 42, 0.25);
    }
    .mp-drawer.open { display: flex; }
    .mp-drawer-btn {
      width: 100%;
      text-align: left;
      padding: 8px 12px;
      border-radius: 8px;
      border: 1px solid rgba(255,255,255,0.12);
      background: #1e293b;
      color: #f8fafc;
      font-size: 13px;
      font-weight: 600;
      cursor: pointer;
    }
    .mp-drawer-btn:hover,
    .mp-drawer-btn.active {
      background: #4f46e5;
      border-color: #6366f1;
      color: #ffffff;
    }

    .mp-alert-ok {
      margin: 12px 24px 0 24px;
      padding: 10px 14px;
      border-radius: 8px;
      background: #dcfce7;
      color: #166534;
      font-weight: 700;
      font-size: 13px;
    }
    .mp-alert-err {
      margin: 12px 24px 0 24px;
      padding: 10px 14px;
      border-radius: 8px;
      background: #fee2e2;
      color: #991b1b;
      font-weight: 700;
      font-size: 13px;
    }

    .mp-isolated-panel {
      display: none;
      background: #ffffff;
      border-radius: 12px;
      padding: 18px;
      margin: 14px 24px 28px 24px;
      box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
    }
    .mp-isolated-panel.visible-panel { display: block; }

    .mp-stats-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
      gap: 14px;
      margin-top: 12px;
    }
    .mp-stat-box {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 16px;
    }
    .mp-stat-lbl {
      font-size: 12px;
      font-weight: 700;
      color: #475569;
      text-transform: uppercase;
    }
    .mp-stat-val {
      font-size: 26px;
      font-weight: 800;
      color: #0f172a;
      margin-top: 6px;
    }

    .mp-form-vertical {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 10px;
    }
    .mp-form-vertical .mp-input,
    .mp-form-vertical .mp-select,
    .mp-form-vertical .mp-textarea {
      width: 100%;
    }
    .mp-form-vertical .mp-btn {
      align-self: flex-start;
    }

    .mp-grid-form {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      gap: 10px;
      margin-top: 10px;
    }
    .mp-input, .mp-select, .mp-textarea {
      width: 100%;
      padding: 8px 10px;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      font-size: 13px;
      background: #ffffff;
    }
    .mp-btn {
      padding: 8px 14px;
      border: none;
      border-radius: 8px;
      background: #4f46e5;
      color: #ffffff;
      font-weight: 700;
      font-size: 13px;
      cursor: pointer;
    }
    .mp-btn-dark { background: #0f172a; }
    .mp-btn-green { background: #16a34a; }
    .mp-btn-blue { background: #0284c7; }

    table.mp-table {
      width: 100%;
      border-collapse: collapse;
      margin-top: 12px;
      font-size: 13px;
    }
    table.mp-table th, table.mp-table td {
      padding: 9px 8px;
      border-bottom: 1px solid #e2e8f0;
      text-align: left;
    }

    .mp-vlist {
      display: flex;
      flex-direction: column;
      gap: 12px;
      margin-top: 12px;
    }
    .mp-vcard {
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 14px;
      background: #f8fafc;
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-vcard-title {
      font-size: 14px;
      font-weight: 800;
      color: #0f172a;
      margin: 0 0 4px 0;
      word-break: break-word;
    }
    .mp-vcard-row {
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .mp-vcard-lbl {
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      color: #475569;
      letter-spacing: .3px;
    }
    .mp-vcard-val {
      font-size: 13px;
      color: #0f172a;
      word-break: break-word;
    }
    .mp-vcard-actions {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      margin-top: 4px;
    }
    .mp-vcard-badge {
      display: inline-block;
      padding: 3px 8px;
      border-radius: 6px;
      font-size: 11px;
      font-weight: 700;
      background: #e0e7ff;
      color: #3730a3;
    }
    .mp-vcard-badge.ok { background: #dcfce7; color: #166534; }
    .mp-vcard-badge.warn { background: #fef3c7; color: #92400e; }
    .mp-vcard-badge.err { background: #fee2e2; color: #991b1b; }

    *, *::before, *::after { box-sizing: border-box; }
    html, body { max-width: 100%; overflow-x: hidden; }
    .mp-header { position: relative; }
    .mp-header-pics .mp-college-logo { width: 58px; height: 58px; }
    .mp-nav-bar { padding: 0 !important; position: static !important; height: 0; }
    .mp-drawer { display: flex !important; flex-direction: column; position: fixed !important; top: 0; left: 0; bottom: 0;
      width: 290px; max-width: 86vw; margin: 0 !important; border-radius: 0 !important; padding: 16px 14px !important;
      background: linear-gradient(180deg, #065f46 0%, #022c22 100%) !important; overflow-y: auto; z-index: 10001; gap: 8px !important;
      transform: translateX(-105%); visibility: hidden; transition: transform .28s ease, visibility .28s; box-shadow: none !important; }
    .mp-drawer.open { transform: translateX(0); visibility: visible; box-shadow: 10px 0 30px rgba(0,0,0,.4) !important; }
    #mpDrawerBackdrop { display: none; position: fixed; inset: 0; background: rgba(2,6,23,.55); z-index: 10000; }
    #mpDrawerBackdrop.show { display: block; }
    .mp-drawer-profile { text-align: center; padding: 6px 0 14px; border-bottom: 1px solid rgba(255,255,255,.18); margin-bottom: 6px; }
    .mp-drawer-photo { width: 78px; height: 78px; border-radius: 50%; object-fit: cover; border: 3px solid #f59e0b; background: #fff; display: inline-flex; }
    .mp-drawer-photo.mp-admin-initial { align-items: center; justify-content: center; font-size: 30px; font-weight: 800; color: #065f46; }
    .mp-drawer-name { margin-top: 8px; font-size: 16px; font-weight: 800; color: #fff; word-break: break-word; }
    .mp-drawer-role { font-size: 12px; color: #a7f3d0; margin-top: 2px; }
    .mp-drawer .mp-drawer-btn { background: rgba(255,255,255,.10); border: 1px solid rgba(255,255,255,.18); color: #fff; padding: 12px 14px; border-radius: 10px; font-size: 14px; }
    .mp-drawer .mp-drawer-btn:hover { background: rgba(255,255,255,.2); }
    .mp-drawer .mp-drawer-btn.active { background: #ffffff; color: #065f46; border-color: #fff; font-weight: 800; }

    .mp-isolated-panel { min-width: 0; max-width: 100%; }
    table.mp-table { display: block; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .mp-isolated-panel form, .mp-grid-form, .mp-form-vertical { max-width: 100%; }
    .mp-input, .mp-select, .mp-textarea { max-width: 100%; min-width: 0; }

    @media (max-width: 768px) {
      .mp-header { padding: 10px 12px; gap: 6px; }
      .mp-header-side { width: 74px; }
      .mp-header-title { font-size: 14px; }
      .mp-header-sub { font-size: 11px; }
      .mp-header-pics .mp-college-logo { width: 44px; height: 44px; }
      .mp-logout-btn { padding: 7px 10px; font-size: 12px; }
      .mp-isolated-panel { margin: 10px 8px 20px 8px; padding: 12px; }
      .mp-alert-ok, .mp-alert-err { margin: 10px 8px 0 8px; }
      #panel-home .mp-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
      .mp-stat-box { padding: 12px; }
      .mp-stat-val { font-size: 22px; }
      .mp-form-vertical { gap: 8px; }
      .mp-form-vertical .mp-btn { align-self: stretch; text-align: center; }
      table.mp-table { font-size: 12px; }
      table.mp-table th, table.mp-table td { padding: 8px 6px; white-space: normal; }
      table.mp-table td .mp-select, table.mp-table td .mp-input { min-width: 130px; }
    }
    @media (max-width: 420px) {
      #panel-home .mp-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    }
  </style>
</head>
<body>

<?php
$__photoSrc = trim((string)$adminPhoto);
if ($__photoSrc !== '' && !preg_match('#^(https?:)?//|^/|^\.\./#', $__photoSrc)) { $__photoSrc = '../' . ltrim($__photoSrc, '/'); }
$__initial = strtoupper(substr(trim((string)$adminName) !== '' ? trim((string)$adminName) : 'A', 0, 1));
?>
<header class="mp-header">
  <div class="mp-header-side mp-header-left">
    <button type="button" id="mpHamBtn" class="mp-hamburger" title="Toggle Menu" aria-label="Toggle Menu">&#9776;</button>
  </div>
  <div class="mp-header-center">
    <div class="mp-header-pics">
      <img src="<?php echo htmlspecialchars($adminLogo, ENT_QUOTES, 'UTF-8'); ?>" alt="Motta Polytechnic College Logo" class="mp-college-logo" onerror="this.style.display='none';">
    </div>
    <h1 class="mp-header-title">Motta Polytechnic College &mdash; Administration</h1>
    <div class="mp-header-sub">System Administrator Portal</div>
  </div>
  <div class="mp-header-side mp-header-right">
    <a href="?logout=1" class="mp-logout-btn">Logout</a>
  </div>
</header>
<div id="mpDrawerBackdrop"></div>

<div class="mp-nav-bar">
  <nav id="mpDrawerMenu" class="mp-drawer" aria-label="Admin Navigation">
    <div class="mp-drawer-profile">
      <?php if ($__photoSrc !== ''): ?>
        <img src="<?php echo htmlspecialchars($__photoSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="Admin profile" class="mp-drawer-photo" onerror="this.outerHTML='<span class=&quot;mp-drawer-photo mp-admin-initial&quot;><?php echo htmlspecialchars($__initial, ENT_QUOTES, 'UTF-8'); ?></span>';">
      <?php else: ?>
        <span class="mp-drawer-photo mp-admin-initial"><?php echo htmlspecialchars($__initial, ENT_QUOTES, 'UTF-8'); ?></span>
      <?php endif; ?>
      <div class="mp-drawer-name"><?php echo htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8'); ?></div>
      <div class="mp-drawer-role">System Administrator</div>
    </div>
    <button type="button" class="mp-drawer-btn active" data-panel="panel-home">Homepage</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-students">Students (<?php echo (int)$studentCountUnique; ?>)</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-results-history">Results &amp; History</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-lecturers-heads">Lecturers &amp; Heads</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-staff-salary">Staff Salary &amp; Work</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-send-course">Send Course by Year &amp; Semester to Department</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-add-dept">Add Department</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-create-user">Create User Account</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-users-dir">Users Directory</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-payments-notices">Monthly Payments &amp; Student Notices</button>
    <button type="button" class="mp-drawer-btn" data-panel="panel-photo-pass">Photo &amp; Password</button>
  </nav>
</div>

<?php if ($msg !== ''): ?>
  <div class="mp-alert-ok"><?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>
<?php if ($err !== ''): ?>
  <div class="mp-alert-err"><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<!-- 1. Homepage -->
<section id="panel-home" class="mp-isolated-panel visible-panel">
  <h2 style="margin:0 0 4px 0;font-size:18px;">Admin Homepage</h2>
  <p style="margin:0;font-size:13px;color:#475569;">Overview of Motta Polytechnic College administration records.</p>
  <div class="mp-stats-grid">
    <div class="mp-stat-box"><div class="mp-stat-lbl">Departments</div><div class="mp-stat-val"><?php echo (int)$statDepts; ?></div></div>
    <div class="mp-stat-box"><div class="mp-stat-lbl">Total Users</div><div class="mp-stat-val"><?php echo (int)$statUsers; ?></div></div>
    <div class="mp-stat-box"><div class="mp-stat-lbl">Students with GPA</div><div class="mp-stat-val"><?php echo (int)$statGpa; ?></div></div>
    <div class="mp-stat-box"><div class="mp-stat-lbl">Payment Records</div><div class="mp-stat-val"><?php echo (int)$statPays; ?></div></div>
  </div>
</section>

<!-- 2. Students (Filter by Department, Year, Semester & Section + Section shown per student) -->
<section id="panel-students" class="mp-isolated-panel">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
    <h3 style="margin:0;">Students</h3>
    <strong>Total Students: <?php echo (int)$studentCountUnique; ?></strong>
  </div>
  <form method="GET" class="mp-form-vertical" data-keep-panel="1">
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Department</label>
      <select name="f_dept" class="mp-select">
        <option value="0">All Departments</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?php echo (int)$d['id']; ?>" <?php echo $fDept === (int)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Year</label>
      <select name="f_year" class="mp-select">
        <option value="">All Years</option>
        <?php foreach (['1st Year', '2nd Year', '3rd Year', '4th Year'] as $yr): ?>
          <option value="<?php echo $yr; ?>" <?php echo $fYear === $yr ? 'selected' : ''; ?>><?php echo $yr; ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Semester</label>
      <select name="f_sem" class="mp-select">
        <option value="">All Semesters</option>
        <?php foreach (['1st Semester', '2nd Semester'] as $sm): ?>
          <option value="<?php echo $sm; ?>" <?php echo $fSem === $sm ? 'selected' : ''; ?>><?php echo $sm; ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Section</label>
      <select name="f_sec" class="mp-select">
        <option value="">All Sections</option>
        <?php foreach (['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'] as $sc): ?>
          <option value="<?php echo $sc; ?>" <?php echo $fSec === $sc ? 'selected' : ''; ?>><?php echo $sc; ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="mp-btn">Filter Students</button>
  </form>

  <div class="mp-vlist">
    <?php if (empty($studentsRows)): ?>
      <div class="mp-vcard"><div class="mp-vcard-val">No student records matched.</div></div>
    <?php else: ?>
      <?php $idx = 0; foreach ($studentsRows as $st): $idx++;
        $termParts = [];
        if (!empty($st['year_level'])) $termParts[] = (string)$st['year_level'];
        if (!empty($st['semester']))   $termParts[] = (string)$st['semester'];
        $termDisplay = !empty($termParts) ? implode(' • ', $termParts) : '-';
        $secDisplay = !empty($st['section']) ? (string)$st['section'] : '-';
      ?>
        <div class="mp-vcard">
          <div class="mp-vcard-title"><?php echo $idx . '. ' . htmlspecialchars((string)$st['full_name'], ENT_QUOTES, 'UTF-8'); ?></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Email</div><div class="mp-vcard-val"><?php echo htmlspecialchars((string)($st['email'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></div></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Department</div><div class="mp-vcard-val"><?php echo htmlspecialchars((string)$st['dept_name'], ENT_QUOTES, 'UTF-8'); ?></div></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Year &amp; Semester</div><div class="mp-vcard-val"><?php echo htmlspecialchars($termDisplay, ENT_QUOTES, 'UTF-8'); ?></div></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Section</div><div class="mp-vcard-val"><strong><?php echo htmlspecialchars($secDisplay, ENT_QUOTES, 'UTF-8'); ?></strong></div></div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>

<!-- 3. Results & History -->
<section id="panel-results-history" class="mp-isolated-panel">
  <h3 style="margin:0 0 8px 0;">Results &amp; History (GPA / CGPA)</h3>
  <form method="GET" class="mp-form-vertical" data-keep-panel="1">
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Department</label>
      <select name="f_dept" class="mp-select">
        <option value="0">All Departments</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?php echo (int)$d['id']; ?>" <?php echo $fDept === (int)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Year</label>
      <select name="f_year" class="mp-select">
        <option value="">All Years</option>
        <?php foreach (['1st Year', '2nd Year', '3rd Year', '4th Year'] as $yr): ?>
          <option value="<?php echo $yr; ?>" <?php echo $fYear === $yr ? 'selected' : ''; ?>><?php echo $yr; ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Semester</label>
      <select name="f_sem" class="mp-select">
        <option value="">All Semesters</option>
        <?php foreach (['1st Semester', '2nd Semester'] as $sm): ?>
          <option value="<?php echo $sm; ?>" <?php echo $fSem === $sm ? 'selected' : ''; ?>><?php echo $sm; ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="mp-btn">Filter Results</button>
  </form>

  <?php if (!empty($gpaByStudent)): ?>
    <h4 style="margin:16px 0 0 0;font-size:14px;">GPA / CGPA Summary</h4>
    <div class="mp-vlist">
      <?php foreach ($gpaByStudent as $stName => $gInfo):
        $valGpa = $gInfo['n'] > 0 ? number_format($gInfo['sum'] / $gInfo['n'], 2) : '0.00';
      ?>
        <div class="mp-vcard">
          <div class="mp-vcard-title"><?php echo htmlspecialchars($stName, ENT_QUOTES, 'UTF-8'); ?></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Department</div><div class="mp-vcard-val"><?php echo htmlspecialchars($gInfo['dept'], ENT_QUOTES, 'UTF-8'); ?></div></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">GPA / CGPA</div><div class="mp-vcard-val"><strong><?php echo $valGpa; ?> / 4.00</strong></div></div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <h4 style="margin:16px 0 0 0;font-size:14px;">Result Records</h4>
  <div class="mp-vlist">
    <?php if (empty($resultsRows)): ?>
      <div class="mp-vcard"><div class="mp-vcard-val">No result history found for selected filter.</div></div>
    <?php else: ?>
      <?php foreach ($resultsRows as $r): ?>
        <div class="mp-vcard">
          <div class="mp-vcard-title"><?php echo htmlspecialchars((string)$r['student_name'], ENT_QUOTES, 'UTF-8'); ?></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Department &amp; Term</div><div class="mp-vcard-val"><?php echo htmlspecialchars((string)$r['dept_name'], ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars((string)$r['year_level'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars((string)$r['semester'], ENT_QUOTES, 'UTF-8'); ?>)</div></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Course</div><div class="mp-vcard-val"><?php echo htmlspecialchars((string)$r['course_title'], ENT_QUOTES, 'UTF-8'); ?></div></div>
          <div class="mp-vcard-row"><div class="mp-vcard-lbl">Score &amp; Grade</div><div class="mp-vcard-val"><strong><?php echo htmlspecialchars((string)($r['score'] ?? 0), ENT_QUOTES, 'UTF-8'); ?></strong> (<?php echo htmlspecialchars((string)($r['grade'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?>)</div></div>
          <div class="mp-vcard-row">
            <div class="mp-vcard-lbl">Status</div>
            <div class="mp-vcard-val">
              <span class="mp-vcard-badge <?php echo (($r['grade_status'] ?? '') === 'approved') ? 'ok' : 'warn'; ?>">
                <?php echo htmlspecialchars((string)($r['grade_status'] ?: $r['status']), ENT_QUOTES, 'UTF-8'); ?>
              </span>
            </div>
          </div>
          <?php if (($r['grade_status'] ?? '') !== 'approved'): ?>
            <div class="mp-vcard-actions">
              <form method="POST" data-keep-panel="1">
                <input type="hidden" name="action_approve_result" value="1">
                <input type="hidden" name="enrollment_id" value="<?php echo (int)$r['enrollment_id']; ?>">
                <button type="submit" class="mp-btn mp-btn-green">Approve Result</button>
              </form>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>

<!-- 4. Lecturers & Heads -->
<section id="panel-lecturers-heads" class="mp-isolated-panel">
  <h3 style="margin:0 0 8px 0;">Lecturers &amp; Heads</h3>
  <form method="GET" class="mp-form-vertical" data-keep-panel="1">
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Role</label>
      <select name="f_role" class="mp-select">
        <option value="">All Roles (Lecturer &amp; Head)</option>
        <option value="lecturer" <?php echo $fRole === 'lecturer' ? 'selected' : ''; ?>>Lecturer</option>
        <option value="department_head" <?php echo $fRole === 'department_head' ? 'selected' : ''; ?>>Department Head</option>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Department</label>
      <select name="f_leader_dept" class="mp-select">
        <option value="0">All Departments</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?php echo (int)$d['id']; ?>" <?php echo $fLeaderDept === (int)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="mp-btn">Filter</button>
  </form>

  <div class="mp-vlist">
    <?php if (empty($filteredLeaders)): ?>
      <div class="mp-vcard"><div class="mp-vcard-val">No lecturers or heads matched.</div></div>
    <?php else: ?>
      <?php foreach ($filteredLeaders as $ld): ?>
        <form method="POST" data-keep-panel="1" class="mp-vcard">
          <input type="hidden" name="action_update_leader" value="1">
          <input type="hidden" name="leader_id" value="<?php echo (int)$ld['id']; ?>">
          <div class="mp-vcard-title"><?php echo htmlspecialchars((string)$ld['full_name'], ENT_QUOTES, 'UTF-8'); ?></div>
          <div class="mp-vcard-row">
            <label class="mp-vcard-lbl">Full Name</label>
            <input type="text" name="full_name" class="mp-input" value="<?php echo htmlspecialchars((string)$ld['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
          </div>
          <div class="mp-vcard-row">
            <label class="mp-vcard-lbl">Email</label>
            <input type="email" name="email" class="mp-input" value="<?php echo htmlspecialchars((string)$ld['email'], ENT_QUOTES, 'UTF-8'); ?>">
          </div>
          <div class="mp-vcard-row">
            <label class="mp-vcard-lbl">Role</label>
            <select name="role" class="mp-select">
              <option value="lecturer" <?php echo $ld['role'] === 'lecturer' ? 'selected' : ''; ?>>Lecturer</option>
              <option value="department_head" <?php echo $ld['role'] === 'department_head' ? 'selected' : ''; ?>>Department Head</option>
            </select>
          </div>
          <div class="mp-vcard-row">
            <label class="mp-vcard-lbl">Department</label>
            <select name="department_id" class="mp-select">
              <option value="0">Unassigned</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)$ld['department_id'] === (int)$d['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mp-vcard-actions">
            <button type="submit" class="mp-btn">Save Changes</button>
          </div>
        </form>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>

<!-- 5. Staff Salary & Work -->
<section id="panel-staff-salary" class="mp-isolated-panel">
  <h3 style="margin:0 0 8px 0;">Staff Salary &amp; Work</h3>
  <p style="margin:0 0 8px 0;font-size:13px;color:#475569;">Record salary payments and track staff work assignments.</p>
  <form method="POST" class="mp-grid-form" data-keep-panel="1">
    <input type="hidden" name="action_save_payment" value="1">
    <input type="text" name="pay_user" class="mp-input" placeholder="Staff / Lecturer Name" required>
    <input type="month" name="pay_month" class="mp-input" value="<?php echo date('Y-m'); ?>">
    <input type="number" step="0.01" min="0" name="pay_amount" class="mp-input" placeholder="Salary Amount (ETB)" required>
    <select name="pay_type" class="mp-select"><option value="Salary">Salary</option><option value="Work Allowance">Work Allowance</option></select>
    <select name="pay_status" class="mp-select"><option value="Paid">Paid</option><option value="Active Work">Active Work</option></select>
    <button type="submit" class="mp-btn mp-btn-blue">Save Salary &amp; Work</button>
  </form>
</section>

<!-- 6. Send Course by Year & Semester to Department -->
<section id="panel-send-course" class="mp-isolated-panel">
  <h3 style="margin:0 0 8px 0;">Send Course by Year &amp; Semester to Department</h3>
  <form method="POST" class="mp-grid-form" data-keep-panel="1">
    <input type="hidden" name="action_send_course" value="1">
    <select name="course_dept_id" class="mp-select" required>
      <option value="">-- Select Department --</option>
      <?php foreach ($departments as $d): ?>
        <option value="<?php echo (int)$d['id']; ?>"><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
      <?php endforeach; ?>
    </select>
    <select name="course_lec_id" class="mp-select">
      <option value="0">-- Assign Lecturer --</option>
      <?php foreach ($lecturersList as $lec): ?>
        <option value="<?php echo (int)$lec['id']; ?>"><?php echo htmlspecialchars((string)$lec['full_name'], ENT_QUOTES, 'UTF-8'); ?></option>
      <?php endforeach; ?>
    </select>
    <select name="year_level" class="mp-select">
      <option value="1st Year">1st Year</option>
      <option value="2nd Year">2nd Year</option>
      <option value="3rd Year">3rd Year</option>
      <option value="4th Year">4th Year</option>
    </select>
    <select name="semester" class="mp-select">
      <option value="1st Semester">1st Semester</option>
      <option value="2nd Semester">2nd Semester</option>
    </select>
    <input type="text" name="course_code" class="mp-input" placeholder="Course Code">
    <input type="text" name="course_title" class="mp-input" placeholder="Course Title" required>
    <input type="date" name="head_deadline" class="mp-input" value="<?php echo htmlspecialchars($headDeadline, ENT_QUOTES, 'UTF-8'); ?>" title="Optional Dept Head Deadline">
    <button type="submit" class="mp-btn">Send Course</button>
  </form>
</section>

<!-- 7. Add Department -->
<section id="panel-add-dept" class="mp-isolated-panel">
  <h3 style="margin:0 0 8px 0;">Add Department</h3>
  <form method="POST" class="mp-grid-form" data-keep-panel="1" style="max-width:560px;">
    <input type="hidden" name="action_add_dept" value="1">
    <input type="text" name="dept_name" class="mp-input" placeholder="Department Name" required>
    <input type="text" name="dept_code" class="mp-input" placeholder="Department Code">
    <button type="submit" class="mp-btn mp-btn-dark">Save Department</button>
  </form>
</section>

<!-- 8. Create User Account -->
<section id="panel-create-user" class="mp-isolated-panel">
  <h3 style="margin:0 0 8px 0;">Create User Account</h3>
  <form method="POST" class="mp-form-vertical" data-keep-panel="1">
    <input type="hidden" name="action_create_user" value="1">
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Full Name</label>
      <input type="text" name="full_name" class="mp-input" placeholder="Full Name" required>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Email Address</label>
      <input type="email" name="email" class="mp-input" placeholder="Email Address" required>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Password</label>
      <input type="password" name="password" class="mp-input" placeholder="Password (min 4 chars)" required>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Role</label>
      <select name="role" class="mp-select">
        <option value="student">Student</option>
        <option value="lecturer">Lecturer</option>
        <option value="department_head">Department Head</option>
        <option value="staff">Staff</option>
        <option value="admin">Admin</option>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Department</label>
      <select name="department_id" class="mp-select">
        <option value="0">-- None --</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?php echo (int)$d['id']; ?>"><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Year (student / lecturer)</label>
      <select name="year_level" class="mp-select">
        <option value="">Year (student / lecturer)</option>
        <option>1st Year</option><option>2nd Year</option><option>3rd Year</option><option>4th Year</option>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Semester (student / lecturer)</label>
      <select name="semester" class="mp-select">
        <option value="">Semester (student / lecturer)</option>
        <option>1st Semester</option><option>2nd Semester</option>
      </select>
    </div>
    <div class="mp-vcard-row">
      <label class="mp-vcard-lbl">Section (student / lecturer)</label>
      <select name="section" class="mp-select">
        <option value="">Section (student / lecturer)</option>
        <option>Section 1</option><option>Section 2</option><option>Section 3</option><option>Section 4</option><option>Section 5</option>
      </select>
    </div>
    <button type="submit" class="mp-btn mp-btn-green">Create User</button>
  </form>
</section>

<!-- 9. Users Directory -->
<section id="panel-users-dir" class="mp-isolated-panel">
  <h3 style="margin:0 0 6px 0;">Users Directory (All Accounts &amp; Edit)</h3>
  <p style="margin:0 0 10px 0;font-size:13px;color:#475569;">New sign-ups arrive as <strong>Staff</strong>. Set the Role and Department, then (for Students and Lecturers) the Year, Semester and <strong>Section</strong> (Section 1 to 5), and press <strong>Save Edit</strong>. A lecturer works only with the students of the <em>same Department, Year, Semester and Section</em>; those students also see their courses and results on their own page. Profile photos and passwords are never changed here.</p>
  <div class="mp-vlist">
    <?php if (empty($usersAll)): ?>
      <div class="mp-vcard"><div class="mp-vcard-val">No users found.</div></div>
    <?php else: ?>
      <?php foreach ($usersAll as $u):
        $curRole = strtolower((string)($u['role'] ?? 'staff'));
        $curDept = (int)($u['department_id'] ?? 0);
        $curYear = (string)($u['year_level'] ?? '');
        $curSem  = (string)($u['semester'] ?? '');
        $curSec  = (string)($u['section'] ?? '');
        $curStatus = strtolower((string)($u['status'] ?? 'active'));
      ?>
        <div class="mp-vcard">
          <div class="mp-vcard-title"><?php echo '#' . (int)$u['id'] . ' — ' . htmlspecialchars((string)$u['full_name'], ENT_QUOTES, 'UTF-8'); ?></div>

          <form method="POST" data-keep-panel="1" class="mp-form-vertical" style="margin-top:0;">
            <input type="hidden" name="action_full_edit_user" value="1">
            <input type="hidden" name="edit_user_id" value="<?php echo (int)$u['id']; ?>">

            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Full Name</label>
              <input type="text" name="edit_full_name" class="mp-input" value="<?php echo htmlspecialchars((string)$u['full_name'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Email</label>
              <input type="email" name="edit_email" class="mp-input" value="<?php echo htmlspecialchars((string)$u['email'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Role</label>
              <select name="edit_role" class="mp-select js-role-sel">
                <?php foreach (['staff' => 'Staff', 'lecturer' => 'Lecturer', 'department_head' => 'Department Head', 'student' => 'Student', 'admin' => 'Admin'] as $rKey => $rLbl): ?>
                  <option value="<?php echo $rKey; ?>" <?php echo $curRole === $rKey ? 'selected' : ''; ?>><?php echo $rLbl; ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Department</label>
              <select name="edit_dept_id" class="mp-select">
                <option value="0">-- Unassigned --</option>
                <?php foreach ($departments as $d): ?>
                  <option value="<?php echo (int)$d['id']; ?>" <?php echo $curDept === (int)$d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Year</label>
              <select name="edit_year_level" class="mp-select js-yr-sel">
                <option value="">— Year —</option>
                <?php foreach (['1st Year', '2nd Year', '3rd Year', '4th Year'] as $yr): ?>
                  <option value="<?php echo $yr; ?>" <?php echo $curYear === $yr ? 'selected' : ''; ?>><?php echo $yr; ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Semester</label>
              <select name="edit_semester" class="mp-select js-sm-sel">
                <option value="">— Semester —</option>
                <?php foreach (['1st Semester', '2nd Semester'] as $sm): ?>
                  <option value="<?php echo $sm; ?>" <?php echo $curSem === $sm ? 'selected' : ''; ?>><?php echo $sm; ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Section</label>
              <select name="edit_section" class="mp-select js-sc-sel">
                <option value="">— Section —</option>
                <?php foreach (['Section 1', 'Section 2', 'Section 3', 'Section 4', 'Section 5'] as $sc): ?>
                  <option value="<?php echo $sc; ?>" <?php echo $curSec === $sc ? 'selected' : ''; ?>><?php echo $sc; ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mp-vcard-row">
              <label class="mp-vcard-lbl">Status</label>
              <select name="edit_status" class="mp-select">
                <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'pending' => 'Pending', 'suspended' => 'Suspended'] as $sKey => $sLbl): ?>
                  <option value="<?php echo $sKey; ?>" <?php echo $curStatus === $sKey ? 'selected' : ''; ?>><?php echo $sLbl; ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mp-vcard-actions">
              <button type="submit" class="mp-btn mp-btn-green">Save Edit</button>
            </div>
          </form>

          <?php if ((int)$u['id'] !== $adminId): ?>
            <form method="POST" data-keep-panel="1" onsubmit="return confirm('Change this account between Active and Inactive?');">
              <input type="hidden" name="action_toggle_user" value="1">
              <input type="hidden" name="user_id" value="<?php echo (int)$u['id']; ?>">
              <div class="mp-vcard-actions">
                <button type="submit" class="mp-btn mp-btn-dark">Toggle Active / Inactive</button>
              </div>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>

<!-- 10. Monthly Payments & Student Notices -->
<section id="panel-payments-notices" class="mp-isolated-panel">
  <h3 style="margin:0 0 6px 0;">Monthly Payments &amp; Student Notices</h3>
  <p style="margin:0 0 10px 0;font-size:13px;color:#475569;">Record monthly payments/salaries and post notices for students.</p>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
    <form method="POST" data-keep-panel="1" style="border:1px solid #e2e8f0;padding:12px;border-radius:10px;">
      <h4 style="margin:0 0 8px 0;">Record Monthly Payment</h4>
      <input type="hidden" name="action_save_payment" value="1">
      <input type="text" name="pay_user" class="mp-input" style="margin-bottom:8px;" placeholder="User Name" required>
      <input type="month" name="pay_month" class="mp-input" style="margin-bottom:8px;" value="<?php echo date('Y-m'); ?>">
      <input type="number" step="0.01" min="0" name="pay_amount" class="mp-input" style="margin-bottom:8px;" placeholder="Amount (ETB)" required>
      <button type="submit" class="mp-btn mp-btn-blue">Record Payment</button>
    </form>

    <form method="POST" data-keep-panel="1" style="border:1px solid #e2e8f0;padding:12px;border-radius:10px;">
      <h4 style="margin:0 0 8px 0;">Publish Student Notice</h4>
      <input type="hidden" name="action_save_notice" value="1">
      <input type="text" name="notice_title" class="mp-input" style="margin-bottom:8px;" placeholder="Notice Title" required>
      <textarea name="notice_body" rows="3" class="mp-textarea" style="margin-bottom:8px;" placeholder="Notice details..." required></textarea>
      <button type="submit" class="mp-btn">Publish Notice</button>
    </form>
  </div>

  <?php if (!empty($paymentsList)): ?>
    <div style="width:100%;overflow-x:auto;"><div style="width:100%;overflow-x:auto;"><table class="mp-table">
      <thead><tr><th>User</th><th>Month</th><th>Type</th><th>Amount</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($paymentsList as $p): ?>
          <tr>
            <td><?php echo htmlspecialchars((string)($p['user'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars((string)($p['month'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars((string)($p['type'] ?? 'Salary'), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><strong><?php echo htmlspecialchars((string)($p['amount'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong></td>
            <td><?php echo htmlspecialchars((string)($p['status'] ?? 'Paid'), ENT_QUOTES, 'UTF-8'); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div></div>
  <?php endif; ?>
</section>

<!-- 11. Photo & Password -->
<section id="panel-photo-pass" class="mp-isolated-panel">
  <h3 style="margin:0 0 10px 0;">Photo &amp; Password</h3>
  <form method="POST" enctype="multipart/form-data" data-keep-panel="1" style="max-width:440px;display:flex;flex-direction:column;gap:10px;">
    <input type="hidden" name="action_save_profile" value="1">
    <label style="font-size:13px;font-weight:700;">Admin Photo / College Logo</label>
    <input type="file" name="admin_photo" accept="image/*">
    <label style="font-size:13px;font-weight:700;">New Password</label>
    <input type="password" name="new_password" class="mp-input" placeholder="Enter new password">
    <label style="font-size:13px;font-weight:700;">Confirm Password</label>
    <input type="password" name="confirm_password" class="mp-input" placeholder="Confirm new password">
    <button type="submit" class="mp-btn">Save Changes</button>
  </form>
</section>

<script>
(function () {
  function sync(form) {
    var role = form.querySelector('.js-role-sel');
    var yr = form.querySelector('.js-yr-sel');
    var sm = form.querySelector('.js-sm-sel');
    var sc = form.querySelector('.js-sc-sel');
    if (!role || !yr || !sm) return;
    var isStu = role.value === 'student' || role.value === 'lecturer';
    yr.disabled = !isStu; sm.disabled = !isStu;
    yr.style.opacity = sm.style.opacity = isStu ? '1' : '.45';
    if (sc) { sc.disabled = !isStu; sc.style.opacity = isStu ? '1' : '.45'; }
  }
  document.querySelectorAll('form').forEach(function (f) {
    var role = f.querySelector('.js-role-sel');
    if (!role) return;
    sync(f);
    role.addEventListener('change', function () { sync(f); });
  });
})();
</script>
<script>
(function() {
  var hamBtn = document.getElementById("mpHamBtn");
  var drawer = document.getElementById("mpDrawerMenu");
  var initialPanel = <?php echo json_encode($activePanel); ?>;

  function showPanel(panelId) {
    if (!panelId) return;
    document.querySelectorAll(".mp-drawer-btn").forEach(function(b) {
      b.classList.toggle("active", b.getAttribute("data-panel") === panelId);
    });
    document.querySelectorAll(".mp-isolated-panel").forEach(function(p) {
      p.classList.toggle("visible-panel", p.id === panelId);
    });
    document.querySelectorAll("form[data-keep-panel='1']").forEach(function(f) {
      var hid = f.querySelector("input[name='active_panel']");
      if (!hid) {
        hid = document.createElement("input");
        hid.type = "hidden";
        hid.name = "active_panel";
        f.appendChild(hid);
      }
      hid.value = panelId;
    });
  }

  if (initialPanel) {
    showPanel(initialPanel);
  }

  if (drawer) drawer.classList.remove("open");

  if (hamBtn && drawer) {
    hamBtn.addEventListener("click", function(e) {
      e.preventDefault();
      e.stopPropagation();
      drawer.classList.toggle("open");
      var bdp = document.getElementById("mpDrawerBackdrop");
      if (bdp) bdp.classList.toggle("show", drawer.classList.contains("open"));
    });
  }
  var bd0 = document.getElementById("mpDrawerBackdrop");
  if (bd0) bd0.addEventListener("click", function () {
    if (drawer) drawer.classList.remove("open");
    bd0.classList.remove("show");
  });

  document.addEventListener("click", function(e) {
    var btn = e.target && e.target.closest ? e.target.closest(".mp-drawer-btn") : null;
    if (!btn) return;
    var panelId = btn.getAttribute("data-panel");
    if (!panelId) return;

    document.querySelectorAll(".mp-drawer-btn").forEach(function(b) {
      b.classList.remove("active");
    });
    btn.classList.add("active");

    document.querySelectorAll(".mp-isolated-panel").forEach(function(p) {
      p.classList.remove("visible-panel");
    });

    showPanel(panelId);

    if (drawer) drawer.classList.remove("open");
    var bd1 = document.getElementById("mpDrawerBackdrop");
    if (bd1) bd1.classList.remove("show");
  });
})();
</script>

</body>
</html>