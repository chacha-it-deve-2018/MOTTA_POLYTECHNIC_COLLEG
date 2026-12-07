<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
require_once __DIR__ . "/../config/db.php";
if (file_exists(__DIR__ . "/../profile_edit_helper.php")) {
    require_once __DIR__ . "/../profile_edit_helper.php";
}

if (empty($_SESSION["user_id"]) || (($_SESSION["role"] ?? "") !== "lecturer")) {
    header("Location: ../login.php");
    exit;
}

if (!function_exists('mp_head_rule_grade')) {
    function mp_head_rule_grade(float $total): string {
        if ($total >= 85) return 'A';
        if ($total >= 80) return 'A-';
        if ($total >= 75) return 'B+';
        if ($total >= 70) return 'B';
        if ($total >= 65) return 'B-';
        if ($total >= 60) return 'C+';
        if ($total >= 50) return 'C';
        if ($total >= 45) return 'D';
        return 'F';
    }
}

$lecturerId = (int)($_SESSION["user_id"] ?? 0);
$deptId = (int)($_SESSION["department_id"] ?? 0);
$flashMsg = "";
$flashErr = "";

// Fetch lecturer info & department first so $deptId is always accurate
$lecName = (string)($_SESSION["full_name"] ?? "Lecturer");
$lecEmail = (string)($_SESSION["email"] ?? "");
$lecPhoto = (string)($_SESSION["profile_photo"] ?? "");
$deptName = "ICT & Computer Science";

if (isset($conn) && $conn instanceof mysqli && $lecturerId > 0) {
    $stU = $conn->prepare("SELECT u.full_name, u.email, u.profile_photo, u.department_id, d.name AS dept_name FROM users u LEFT JOIN departments d ON u.department_id = d.id WHERE u.id = ? LIMIT 1");
    if ($stU) {
        $stU->bind_param("i", $lecturerId);
        $stU->execute();
        $resU = $stU->get_result();
        if ($resU && ($rowU = $resU->fetch_assoc())) {
            if (!empty($rowU["full_name"])) $lecName = (string)$rowU["full_name"];
            if (!empty($rowU["email"])) $lecEmail = (string)$rowU["email"];
            if (!empty($rowU["profile_photo"])) $lecPhoto = (string)$rowU["profile_photo"];
            if (!empty($rowU["department_id"])) $deptId = (int)$rowU["department_id"];
            if (!empty($rowU["dept_name"])) $deptName = (string)$rowU["dept_name"];
        }
        $stU->close();
    }
}

// 1. Handle Profile Photo & Password Update
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_profile"])) {
    $curPass = (string)($_POST["current_password"] ?? "");
    $newPass = (string)($_POST["new_password"] ?? "");
    $confPass = (string)($_POST["confirm_password"] ?? "");
    $photoPath = null;

    if (!empty($_FILES["profile_photo"]["name"]) && ($_FILES["profile_photo"]["error"] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo((string)$_FILES["profile_photo"]["name"], PATHINFO_EXTENSION));
        $allowed = ["jpg", "jpeg", "png", "gif", "webp"];
        if (!in_array($ext, $allowed, true)) {
            $flashErr = "Allowed photo formats: JPG, JPEG, PNG, GIF, WEBP.";
        } else {
            $uploadDir = __DIR__ . "/../uploads/profiles";
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0775, true);
            $fileName = "lect_" . $lecturerId . "_" . time() . "." . $ext;
            if (move_uploaded_file($_FILES["profile_photo"]["tmp_name"], $uploadDir . "/" . $fileName)) {
                $photoPath = "../uploads/profiles/" . $fileName;
            } else {
                $flashErr = "Failed to upload profile photo.";
            }
        }
    }

    if ($flashErr === "" && ($newPass !== "" || $confPass !== "" || $curPass !== "")) {
        if ($newPass === "" || $confPass === "") {
            $flashErr = "Please enter both New Password and Confirm Password.";
        } elseif ($newPass !== $confPass) {
            $flashErr = "New Password and Confirm Password do not match.";
        } elseif (strlen($newPass) < 4) {
            $flashErr = "New Password must be at least 4 characters.";
        } elseif (isset($conn) && $conn instanceof mysqli) {
            $stP = $conn->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
            if ($stP) {
                $stP->bind_param("i", $lecturerId);
                $stP->execute();
                $resP = $stP->get_result();
                $rowP = $resP ? $resP->fetch_assoc() : null;
                $stP->close();
                $stored = (string)($rowP["password"] ?? "");
                if (!password_verify($curPass, $stored) && !hash_equals($stored, $curPass)) {
                    $flashErr = "Current password is incorrect.";
                } else {
                    $hash = password_hash($newPass, PASSWORD_DEFAULT);
                    $upP = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                    if ($upP) {
                        $upP->bind_param("si", $hash, $lecturerId);
                        $upP->execute();
                        $upP->close();
                    }
                }
            }
        }
    }

    if ($flashErr === "" && $photoPath !== null && isset($conn) && $conn instanceof mysqli) {
        $upImg = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ?");
        if ($upImg) {
            $upImg->bind_param("si", $photoPath, $lecturerId);
            $upImg->execute();
            $upImg->close();
        }
        $lecPhoto = $photoPath;
        $_SESSION["profile_photo"] = $photoPath;
    }

    if ($flashErr === "") {
        $flashMsg = "Profile updated successfully.";
    }
}

// 2. Handle Result Save with Strict Bounds (Mid <= 20, Assign <= 20, Final <= 40, Project <= 20)
if ($_SERVER["REQUEST_METHOD"] === "POST" && (isset($_POST["save_result"]) || isset($_POST["mp_lec_submit_score"]) || isset($_POST["mp_lec_validated_save"]) || (isset($_POST["mid_score"]) && isset($_POST["final_score"])))) {
    $eid = (int)($_POST["enrollment_id"] ?? 0);
    $rawMid = trim((string)($_POST["mid_score"] ?? ""));
    $rawAsg = trim((string)($_POST["assignment_score"] ?? ""));
    $rawFin = trim((string)($_POST["final_score"] ?? ""));
    $rawPrj = trim((string)($_POST["project_score"] ?? ""));

    if (!is_numeric($rawMid) || !is_numeric($rawAsg) || !is_numeric($rawFin) || !is_numeric($rawPrj)) {
        $flashErr = "All scores must be valid numbers.";
    } else {
        $mid = round((float)$rawMid, 2);
        $asg = round((float)$rawAsg, 2);
        $fin = round((float)$rawFin, 2);
        $prj = round((float)$rawPrj, 2);

        if ($mid < 0 || $asg < 0 || $fin < 0 || $prj < 0) {
            $flashErr = "Scores cannot be negative.";
        } elseif ($mid > 20) {
            $flashErr = "Mid score cannot exceed 20! (Entered: " . $mid . ")";
        } elseif ($asg > 20) {
            $flashErr = "Assignment score cannot exceed 20! (Entered: " . $asg . ")";
        } elseif ($fin > 40) {
            $flashErr = "Final score cannot exceed 40! (Entered: " . $fin . ")";
        } elseif ($prj > 20) {
            $flashErr = "Project score cannot exceed 20! (Entered: " . $prj . ")";
        } elseif (!mp_lec_pair_ok($conn ?? null, $eid, (int)($_POST["student_id"] ?? 0), (int)($_POST["course_id"] ?? 0), (int)($deptId ?? 0))) {
            $flashErr = "You can only enter results for students of this department whose Year & Semester match the course.";
        } elseif ($eid <= 0) {
            $postSid = (int)($_POST["student_id"] ?? 0);
            $postCid = (int)($_POST["course_id"] ?? 0);
            if ($postCid <= 0 && isset($conn) && $conn instanceof mysqli) {
                $cQ = $conn->query("SELECT id FROM courses ORDER BY id ASC LIMIT 1");
                if ($cQ && $cR = $cQ->fetch_assoc()) { $postCid = (int)$cR["id"]; }
            }
            if ($postSid > 0 && $postCid > 0 && isset($conn) && $conn instanceof mysqli) {
                $ins = $conn->prepare("INSERT INTO enrollments (student_id, course_id, mid_score, assignment_score, final_score, project_score, score, grade, grade_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'submitted_to_head') ON DUPLICATE KEY UPDATE `mid_score` = VALUES(`mid_score`), `assignment_score` = VALUES(`assignment_score`), `final_score` = VALUES(`final_score`), `project_score` = VALUES(`project_score`), `score` = VALUES(`score`), `grade` = VALUES(`grade`), `grade_status` = VALUES(`grade_status`)");
                if ($ins) {
                    $totTmp = round($mid + $asg + $fin + $prj, 2);
                    $grdTmp = mp_head_rule_grade($totTmp);
                    $ins->bind_param("iiddddds", $postSid, $postCid, $mid, $asg, $fin, $prj, $totTmp, $grdTmp);
                    if ($ins->execute()) {
                        $flashMsg = "Result saved! Total: " . $totTmp . "/100 | Grade: " . $grdTmp;
                    } else {
                        $flashErr = "Failed to save result: " . $ins->error;
                    }
                    $ins->close();
                }
            } else {
                $flashErr = "Invalid student enrollment selected.";
            }
        } elseif (isset($conn) && $conn instanceof mysqli) {
            $total = round($mid + $asg + $fin + $prj, 2);
            $grade = mp_head_rule_grade($total);
            $st = $conn->prepare("UPDATE enrollments SET mid_score = ?, assignment_score = ?, final_score = ?, project_score = ?, score = ?, grade = ?, grade_status = 'submitted_to_head' WHERE id = ?");
            $savedOk = false;
            if ($st) {
                $st->bind_param("dddddsi", $mid, $asg, $fin, $prj, $total, $grade, $eid);
                if ($st->execute()) {
                    $savedOk = true;
                } elseif ($st->errno) {
                    $flashErr = "Failed to save result: " . $st->error;
                }
                $st->close();
            }
            if (!$savedOk && $flashErr === "") {
                $postSidU = (int)($_POST["student_id"] ?? 0);
                $postCidU = (int)($_POST["course_id"] ?? 0);
                if ($postCidU <= 0) {
                    $cQu = $conn->query("SELECT id FROM courses ORDER BY id ASC LIMIT 1");
                    if ($cQu && $cRu = $cQu->fetch_assoc()) { $postCidU = (int)$cRu["id"]; }
                }
                if ($postSidU <= 0 && (int)$deptId > 0) {
                    $sQu = $conn->query("SELECT id FROM users WHERE role = 'student' AND department_id = " . (int)$deptId . " ORDER BY id ASC LIMIT 1");
                    if ($sQu && $sRu = $sQu->fetch_assoc()) { $postSidU = (int)$sRu["id"]; }
                }
                if ($postSidU > 0 && $postCidU > 0) {
                    $chkE = $conn->prepare("SELECT id FROM enrollments WHERE student_id = ? AND course_id = ? LIMIT 1");
                    $foundEid = 0;
                    if ($chkE) {
                        $chkE->bind_param("ii", $postSidU, $postCidU);
                        $chkE->execute();
                        $chkE->bind_result($foundEid);
                        $chkE->fetch();
                        $chkE->close();
                    }
                    if ($foundEid > 0) {
                        $u2 = $conn->prepare("UPDATE enrollments SET mid_score = ?, assignment_score = ?, final_score = ?, project_score = ?, score = ?, grade = ?, grade_status = 'submitted_to_head' WHERE id = ?");
                        if ($u2) {
                            $u2->bind_param("dddddsi", $mid, $asg, $fin, $prj, $total, $grade, $foundEid);
                            if ($u2->execute()) { $savedOk = true; }
                            $u2->close();
                        }
                    } else {
                        $i2 = $conn->prepare("INSERT INTO enrollments (student_id, course_id, mid_score, assignment_score, final_score, project_score, score, grade, grade_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'submitted_to_head') ON DUPLICATE KEY UPDATE `mid_score` = VALUES(`mid_score`), `assignment_score` = VALUES(`assignment_score`), `final_score` = VALUES(`final_score`), `project_score` = VALUES(`project_score`), `score` = VALUES(`score`), `grade` = VALUES(`grade`), `grade_status` = VALUES(`grade_status`)");
                        if ($i2) {
                            $i2->bind_param("iiddddds", $postSidU, $postCidU, $mid, $asg, $fin, $prj, $total, $grade);
                            if ($i2->execute()) { $savedOk = true; }
                            $i2->close();
                        }
                    }
                }
            }
            if ($savedOk) {
                $flashMsg = "Result saved! Total: " . $total . "/100 | Grade: " . $grade;
            } elseif ($flashErr === "") {
                $flashErr = "Could not save result. Please check student enrollment.";
            }
        }
    }
}

// ---- Add Result: only students whose Year & Semester match the course's Year & Semester ----
function mp_lec_digits($v): string {
    return preg_replace('/[^0-9]/', '', (string)$v);
}

// Year/semester (digits only) of a student: users table first, else the term of his latest enrolled course.
function mp_lec_student_term($conn, int $sid): array {
    $yr = ""; $sm = "";
    $q = $conn->query("SELECT year_level, semester FROM users WHERE id = " . $sid . " LIMIT 1");
    if ($q && ($r = $q->fetch_assoc())) {
        $yr = mp_lec_digits($r["year_level"] ?? "");
        $sm = mp_lec_digits($r["semester"] ?? "");
    }
    if ($yr === "" || $sm === "") {
        $q2 = $conn->query("SELECT c.year_level, c.semester FROM enrollments e INNER JOIN courses c ON c.id = e.course_id WHERE e.student_id = " . $sid . " ORDER BY e.id DESC LIMIT 1");
        if ($q2 && ($r2 = $q2->fetch_assoc())) {
            if ($yr === "") { $yr = mp_lec_digits($r2["year_level"] ?? ""); }
            if ($sm === "") { $sm = mp_lec_digits($r2["semester"] ?? ""); }
        }
    }
    return [$yr, $sm];
}

// "Section" (Section 1 - 5) of a user, digits only. The column is created automatically if it does not exist yet.
function mp_lec_section_digits($conn, int $uid): string {
    static $ensured = false;
    if (!($conn instanceof mysqli)) { return ""; }
    if (!$ensured) {
        $ensured = true;
        try {
            $c = $conn->query("SHOW COLUMNS FROM users LIKE 'section'");
            if ($c && $c->num_rows === 0) { $conn->query("ALTER TABLE users ADD COLUMN section VARCHAR(20) NULL DEFAULT NULL AFTER semester"); }
        } catch (Throwable $e) { return ""; }
    }
    if ($uid <= 0) { return ""; }
    try {
        $q = $conn->query("SELECT section FROM users WHERE id = " . $uid . " LIMIT 1");
        if ($q && ($r = $q->fetch_assoc())) { return mp_lec_digits($r["section"] ?? ""); }
    } catch (Throwable $e) { return ""; }
    return "";
}

// Year & Semester (digits) assigned to a lecturer by the admin (users table)
function mp_lec_own_term($conn, int $lecId): array {
    $yr = ""; $sm = "";
    if ($conn instanceof mysqli && $lecId > 0) {
        $q = $conn->query("SELECT year_level, semester FROM users WHERE id = " . $lecId . " LIMIT 1");
        if ($q && ($r = $q->fetch_assoc())) {
            $yr = mp_lec_digits($r["year_level"] ?? "");
            $sm = mp_lec_digits($r["semester"] ?? "");
        }
    }
    return [$yr, $sm];
}

// Server-side check used when saving: student and course must be in this department and in the same Year & Semester.
function mp_lec_pair_ok($conn, int $eid, int $sid, int $cid, int $deptId): bool {
    if (!($conn instanceof mysqli) || $deptId <= 0) { return false; }
    if ($eid > 0) {
        $q = $conn->query("SELECT student_id, course_id FROM enrollments WHERE id = " . $eid . " LIMIT 1");
        if (!$q || !($r = $q->fetch_assoc())) { return false; }
        $sid = (int)$r["student_id"];
        $cid = (int)$r["course_id"];
    }
    if ($sid <= 0 || $cid <= 0) { return false; }
    $qc = $conn->query("SELECT department_id, year_level, semester FROM courses WHERE id = " . $cid . " LIMIT 1");
    if (!$qc || !($c = $qc->fetch_assoc()) || (int)$c["department_id"] !== $deptId) { return false; }
    $qs = $conn->query("SELECT department_id FROM users WHERE id = " . $sid . " AND role = 'student' LIMIT 1");
    if (!$qs || !($u = $qs->fetch_assoc()) || (int)$u["department_id"] !== $deptId) { return false; }
    $cy = mp_lec_digits($c["year_level"] ?? ""); $cm = mp_lec_digits($c["semester"] ?? "");
    [$sy, $sm] = mp_lec_student_term($conn, $sid);
    if ($cy === "" || $cm === "" || $cy !== $sy || $cm !== $sm) { return false; }
    [$ly, $lm] = mp_lec_own_term($conn, (int)($_SESSION["user_id"] ?? 0));
    if ($ly !== "" && $lm !== "" && ($ly !== $cy || $lm !== $cm)) { return false; }
    // Same Section: a lecturer with a Section only works with the students of that Section.
    $lecSec = mp_lec_section_digits($conn, (int)($_SESSION["user_id"] ?? 0));
    if ($lecSec !== "" && mp_lec_section_digits($conn, $sid) !== $lecSec) { return false; }
    return true;
}

$filterYr = trim((string)($_GET["yr"] ?? ""));
$filterSm = trim((string)($_GET["sem"] ?? ""));
$normYr = preg_replace('/[^0-9]/', '', $filterYr);
$normSm = preg_replace('/[^0-9]/', '', $filterSm);

// The admin gives every lecturer a Year & Semester. When set, the lecturer works ONLY in that term:
// the filter cannot be used to reach students of other years/semesters.
[$lecTermYr, $lecTermSm] = mp_lec_own_term($conn ?? null, (int)($lecturerId ?? 0));
$lecTermLocked = ($lecTermYr !== "" && $lecTermSm !== "");
$lecSecDigits = mp_lec_section_digits($conn ?? null, (int)($lecturerId ?? 0));
if ($lecTermLocked) {
    $normYr = $lecTermYr;
    $normSm = $lecTermSm;
}

// Default Year & Semester = the term of the department's newest course (the one the Head added)
if (!$lecTermLocked && $normYr === "" && !isset($_GET["yr"]) && isset($conn) && $conn instanceof mysqli && $deptId > 0) {
    $qDef = $conn->prepare("SELECT year_level, semester FROM courses WHERE department_id = ? AND year_level IS NOT NULL AND TRIM(year_level) <> '' ORDER BY id DESC LIMIT 1");
    if ($qDef) {
        $qDef->bind_param("i", $deptId);
        $qDef->execute();
        $rDef = $qDef->get_result();
        if ($rDef && ($rowDef = $rDef->fetch_assoc())) {
            $normYr = preg_replace('/[^0-9]/', '', (string)($rowDef["year_level"] ?? ""));
            if ($normSm === "" && !isset($_GET["sem"])) {
                $normSm = preg_replace('/[^0-9]/', '', (string)($rowDef["semester"] ?? ""));
            }
        }
        $qDef->close();
    }
}

$deptStudents = [];
if (isset($conn) && $conn instanceof mysqli && (int)$deptId > 0) {
    $dId = (int)$deptId;

    // 1) department courses that match the Year / Semester filter
    $matchCourses = [];
    $cRes = $conn->query("SELECT id, title, code, year_level, semester FROM courses WHERE department_id = " . $dId . " ORDER BY year_level ASC, semester ASC, id ASC");
    if ($cRes) {
        while ($cr = $cRes->fetch_assoc()) {
            $cy = mp_lec_digits($cr["year_level"] ?? "");
            $cm = mp_lec_digits($cr["semester"] ?? "");
            if ($cy === "" || $cm === "") { continue; }
            if ($normYr !== "" && $cy !== $normYr) { continue; }
            if ($normSm !== "" && $cm !== $normSm) { continue; }
            $cr["_y"] = $cy; $cr["_m"] = $cm;
            $matchCourses[] = $cr;
        }
    }

    if (!empty($matchCourses)) {
        // 2) department students with their own Year & Semester
        $stuList = [];
        $uRes = $conn->query("SELECT id, full_name, section FROM users WHERE role = 'student' AND department_id = " . $dId . " ORDER BY full_name ASC, id ASC");
        if ($uRes) {
            while ($u = $uRes->fetch_assoc()) {
                [$sy, $sm] = mp_lec_student_term($conn, (int)$u["id"]);
                if ($sy === "" || $sm === "") { continue; }
                $u["_y"] = $sy; $u["_m"] = $sm;
                $u["_s"] = mp_lec_digits($u["section"] ?? "");
                // Lecturer with a Section: only students of the same Section
                if ($lecSecDigits !== "" && $u["_s"] !== $lecSecDigits) { continue; }
                $stuList[] = $u;
            }
        }

        // 3) existing enrollments (saved or sent results)
        $enrMap = [];
        $eRes = $conn->query("SELECT e.id, e.student_id, e.course_id, e.mid_score, e.assignment_score, e.final_score, e.project_score, e.score, e.grade, e.grade_status FROM enrollments e INNER JOIN users u ON u.id = e.student_id WHERE u.role = 'student' AND u.department_id = " . $dId . " ORDER BY e.id ASC");
        if ($eRes) {
            while ($er = $eRes->fetch_assoc()) {
                $enrMap[(int)$er["student_id"] . "|" . (int)$er["course_id"]] = $er;
            }
        }

        // 4) one row per (course, student) where the Year & Semester are the same
        foreach ($matchCourses as $mc) {
            foreach ($stuList as $su) {
                if ($su["_y"] !== $mc["_y"] || $su["_m"] !== $mc["_m"]) { continue; }
                $key = (int)$su["id"] . "|" . (int)$mc["id"];
                $er = $enrMap[$key] ?? null;
                $eid = 0; $mid = ""; $asg = ""; $fin = ""; $prj = ""; $tot = ""; $grd = "";
                if ($er) {
                    $stNow = strtolower(trim((string)($er["grade_status"] ?? "")));
                    $gNow  = trim((string)($er["grade"] ?? ""));
                    if (in_array($stNow, ["submitted_to_head", "approved", "sent"], true) || $gNow !== "") {
                        continue; // already sent: shown in Student Result History
                    }
                    $eid = (int)$er["id"];
                    $mid = $er["mid_score"] ?? ""; $asg = $er["assignment_score"] ?? "";
                    $fin = $er["final_score"] ?? ""; $prj = $er["project_score"] ?? "";
                    $tot = $er["score"] ?? "";      $grd = $er["grade"] ?? "";
                }
                $deptStudents[] = [
                    "enrollment_id"    => $eid,
                    "student_id"       => (int)$su["id"],
                    "student_name"     => (string)$su["full_name"],
                    "course_id"        => (int)$mc["id"],
                    "course_title"     => (string)$mc["title"],
                    "year_level"       => (string)$mc["year_level"],
                    "semester"         => (string)$mc["semester"],
                    "mid_score"        => $mid,
                    "assignment_score" => $asg,
                    "final_score"      => $fin,
                    "project_score"    => $prj,
                    "score"            => $tot,
                    "grade"            => $grd
                ];
            }
        }
    }
}

// History of sent results for lecturer's department students (direct from DB so newly saved results appear immediately)
$historyRows = [];
if (isset($conn) && $conn instanceof mysqli && (int)$deptId > 0) {
    $dIdH = (int)$deptId;
    $sqlH = "SELECT e.id AS enrollment_id, e.student_id, e.course_id,
                    e.mid_score, e.assignment_score, e.final_score, e.project_score,
                    e.score, e.grade, e.grade_status,
                    u.full_name AS student_name, u.department_id AS student_dept_id,
                    u.year_level, u.semester,
                    COALESCE(c.title, 'Department Course') AS course_title,
                    COALESCE(c.code, '') AS course_code,
                    c.department_id AS course_dept_id
             FROM enrollments e
             INNER JOIN users u ON e.student_id = u.id
             LEFT JOIN courses c ON e.course_id = c.id
             WHERE u.role = 'student'
               AND (u.department_id = " . $dIdH . " OR c.department_id = " . $dIdH . ")
               AND ((e.grade IS NOT NULL AND TRIM(e.grade) <> '') OR LOWER(TRIM(COALESCE(e.grade_status, ''))) IN ('submitted_to_head', 'approved', 'sent'))
             ORDER BY e.id DESC";
    $resH = $conn->query($sqlH);
    if ($resH) {
        while ($rH = $resH->fetch_assoc()) {
            $historyRows[] = $rH;
        }
    }
}

$activeTab = strtolower(trim((string)($_GET["tab"] ?? $_POST["active_tab"] ?? "home")));
if (!in_array($activeTab, ["home", "add_result", "history"], true)) {
    $activeTab = "home";
}
?>
<?php
if (isset($conn) && ($conn instanceof mysqli)) {
    $chkE = $conn->query("SHOW TABLES LIKE 'enrollments'");
    if ($chkE && $chkE->num_rows > 0) {
        $eCols = [];
        $rC = $conn->query("SHOW COLUMNS FROM `enrollments`");
        if ($rC) {
            while ($c = $rC->fetch_assoc()) {
                $eCols[] = $c["Field"];
            }
        }
        $sCol = in_array("student_id", $eCols, true) ? "student_id" : (in_array("user_id", $eCols, true) ? "user_id" : "");
        $cCol = in_array("course_id", $eCols, true) ? "course_id" : "";
        if ($sCol !== "" && $cCol !== "" && in_array("id", $eCols, true)) {
            $conn->query("DELETE e1 FROM `enrollments` e1 INNER JOIN `enrollments` e2 ON e1.`" . $sCol . "` = e2.`" . $sCol . "` AND e1.`" . $cCol . "` = e2.`" . $cCol . "` AND e1.`id` > e2.`id`");
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Lecturer Portal — Motta Polytechnic College</title>
<style>
:root {
  --indigo-950: #1e1b4b;
  --blue-900: #1e3a8a;
  --blue-700: #1d4ed8;
  --blue-100: #dbeafe;
  --slate-50: #f8fafc;
  --slate-100: #f1f5f9;
  --slate-200: #e2e8f0;
  --slate-600: #475569;
  --slate-900: #0f172a;
}

*, *::before, *::after { box-sizing: border-box; }

body {
  margin: 0;
  font-family: system-ui, -apple-system, "Segoe UI", Roboto, Ubuntu, sans-serif;
  background: var(--slate-100);
  color: var(--slate-900);
  overflow-x: hidden;
}

.lect-topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 20px;
  background: linear-gradient(110deg, var(--indigo-950) 0%, var(--blue-900) 55%, var(--blue-700) 100%);
  color: #ffffff;
  box-shadow: 0 6px 20px rgba(30, 27, 75, 0.22);
  position: sticky;
  top: 0;
  z-index: 300;
}

.menu-btn {
  width: 42px;
  height: 42px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.25);
  background: rgba(255, 255, 255, 0.14);
  color: #ffffff;
  font-size: 20px;
  font-weight: 800;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.brand-center {
  flex: 1 1 auto;
  min-width: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}

.brand-logo {
  width: 48px;
  height: 48px;
  border-radius: 50%;
  object-fit: cover;
  border: 2px solid #93c5fd;
  background: #ffffff;
  margin-bottom: 5px;
}

.brand-title {
  margin: 0;
  font-size: 18px;
  font-weight: 800;
  line-height: 1.25;
  color: #ffffff;
}

.brand-sub {
  margin-top: 2px;
  font-size: 12.5px;
  color: var(--blue-100);
  line-height: 1.3;
}

.logout-link {
  background: #ef4444;
  color: #ffffff;
  text-decoration: none;
  font-size: 12.5px;
  font-weight: 700;
  padding: 8px 14px;
  border-radius: 9px;
  white-space: nowrap;
  flex-shrink: 0;
}

@media (max-width: 768px) {
  .lect-topbar { padding: 10px 12px; gap: 8px; }
  .menu-btn { width: 36px; height: 36px; font-size: 17px; }
  .brand-logo { width: 36px; height: 36px; margin-bottom: 3px; }
  .brand-title { font-size: 13.5px; line-height: 1.2; }
  .brand-sub { font-size: 10.5px; line-height: 1.2; }
  .logout-link { padding: 6px 10px; font-size: 11px; border-radius: 8px; }
}

.drawer-backdrop {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  z-index: 900;
}
.drawer-backdrop.open { display: block; }

#mpLectSidebar {
  position: fixed;
  top: 0;
  left: 0;
  height: 100vh;
  width: 280px;
  max-width: 85vw;
  background: linear-gradient(180deg, var(--indigo-950) 0%, var(--blue-900) 60%, #172554 100%);
  color: #ffffff;
  padding: 20px 16px 28px;
  z-index: 950;
  overflow-y: auto;
  transform: translateX(-105%);
  transition: transform 0.22s ease;
  box-shadow: 10px 0 30px rgba(15, 23, 42, 0.35);
}
#mpLectSidebar.open { transform: translateX(0); }

.drawer-profile {
  text-align: center;
  padding-bottom: 14px;
  margin-bottom: 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.18);
}

.drawer-avatar {
  width: 74px;
  height: 74px;
  border-radius: 50%;
  object-fit: cover;
  border: 2.5px solid #93c5fd;
  background: #312e81;
  display: block;
  margin: 0 auto 8px;
}

.drawer-name { font-size: 15px; font-weight: 800; color: #ffffff; }
.drawer-email { font-size: 12px; color: #cbd5e1; margin: 3px 0 6px; word-break: break-word; }
.drawer-dept {
  display: inline-block;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.14);
  color: #e0e7ff;
  padding: 3px 10px;
  border-radius: 999px;
  margin-bottom: 10px;
}

.edit-profile-btn {
  display: inline-block;
  background: #ffffff;
  color: var(--indigo-950);
  border: 0;
  border-radius: 999px;
  padding: 6px 14px;
  font-size: 12px;
  font-weight: 800;
  cursor: pointer;
}

.drawer-nav-btn {
  display: flex;
  align-items: center;
  width: 100%;
  text-align: left;
  padding: 11px 14px;
  margin-bottom: 8px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.11);
  color: #ffffff;
  font-size: 13.5px;
  font-weight: 700;
  border: 1px solid rgba(255, 255, 255, 0.15);
  cursor: pointer;
}
.drawer-nav-btn:hover,
.drawer-nav-btn.active {
  background: #ffffff;
  color: var(--indigo-950);
}

.portal-wrap {
  max-width: 1140px;
  margin: 18px auto 36px;
  padding: 0 16px;
}

.flash-ok {
  background: #dcfce7;
  color: #166534;
  border: 1px solid #86efac;
  padding: 11px 16px;
  border-radius: 10px;
  font-weight: 700;
  margin-bottom: 14px;
}

.flash-err {
  background: #fee2e2;
  color: #991b1b;
  border: 1px solid #fca5a5;
  padding: 11px 16px;
  border-radius: 10px;
  font-weight: 700;
  margin-bottom: 14px;
}

#mpLectHomePanel {
  background: #ffffff;
  border: 1px solid var(--slate-200);
  border-left: 5px solid var(--blue-700);
  border-radius: 14px;
  padding: 22px 24px;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
}

.home-header-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.home-title { margin: 0; font-size: 20px; font-weight: 800; }
.home-sub { margin: 4px 0 0; font-size: 13px; color: var(--slate-600); }
.home-badge {
  background: var(--blue-100);
  color: var(--blue-900);
  padding: 6px 12px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 800;
}

.home-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 16px;
  margin-top: 18px;
}

.home-card {
  background: var(--slate-50);
  border: 1px solid var(--slate-200);
  border-radius: 12px;
  padding: 16px;
}
.home-card h3 { margin: 0 0 6px; font-size: 15.5px; font-weight: 800; }
.home-card p { margin: 0 0 14px; font-size: 13px; color: var(--slate-600); }

.btn-primary {
  background: linear-gradient(135deg, var(--blue-900), var(--blue-700));
  color: #ffffff;
  border: 0;
  border-radius: 9px;
  padding: 9px 15px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.btn-primary:hover { background: var(--indigo-950); }

section[id^="tab-"] {
  display: none;
  background: #ffffff;
  border: 1px solid var(--slate-200);
  border-radius: 14px;
  padding: 20px 22px;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
}
section[id^="tab-"].active-sec { display: block; }

input[type="text"],
input[type="number"],
input[type="email"],
input[type="password"],
input[type="file"],
select,
textarea {
  width: 100%;
  padding: 10px 12px;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  font-size: 14px;
  background: #ffffff;
  color: var(--slate-900);
}

table {
  width: 100%;
  border-collapse: collapse;
  margin-top: 12px;
}
th {
  background: linear-gradient(90deg, var(--indigo-950), var(--blue-700));
  color: #ffffff;
  font-size: 13px;
  font-weight: 700;
  padding: 10px 12px;
  text-align: left;
}
td {
  padding: 10px 12px;
  border-bottom: 1px solid var(--slate-200);
  font-size: 13.5px;
}

.modal-backdrop {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.65);
  z-index: 1200;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.modal-backdrop.open { display: flex; }

.modal-box {
  width: 100%;
  max-width: 440px;
  background: #ffffff;
  border-radius: 16px;
  padding: 22px;
  box-shadow: 0 24px 50px rgba(0, 0, 0, 0.35);
  border-top: 5px solid var(--blue-700);
}
.modal-box label {
  display: block;
  font-size: 13px;
  font-weight: 700;
  margin: 11px 0 4px;
}
</style>
</head>
<body>

<header class="lect-topbar">
  <button type="button" class="menu-btn" id="openDrawerBtn" aria-label="Open Menu">&#9776;</button>
  <div class="brand-center">
    <img src="../assets/motta_logo.png" alt="Motta Polytechnic College Logo" class="brand-logo" onerror="this.style.display='none'">
    <h1 class="brand-title">Motta Polytechnic College &mdash; Lecturer Portal</h1>
    <div class="brand-sub"><?php echo htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8'); ?></div>
  </div>
  <a href="../logout.php" class="logout-link">Logout</a>
</header>

<div class="drawer-backdrop" id="drawerBackdrop"></div>

<aside id="mpLectSidebar" aria-label="Lecturer Navigation">
  <div class="drawer-profile">
    <?php if ($lecPhoto !== ""): ?>
      <img src="<?php echo htmlspecialchars($lecPhoto, ENT_QUOTES, 'UTF-8'); ?>" alt="Lecturer Photo" class="drawer-avatar">
    <?php else: ?>
      <div class="drawer-avatar" style="display:flex;align-items:center;justify-content:center;font-weight:800;font-size:22px;">
        <?php echo htmlspecialchars(strtoupper(substr($lecName, 0, 1)), ENT_QUOTES, 'UTF-8'); ?>
      </div>
    <?php endif; ?>
    <div class="drawer-name"><?php echo htmlspecialchars($lecName, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php if ($lecEmail !== ""): ?>
      <div class="drawer-email"><?php echo htmlspecialchars($lecEmail, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <div class="drawer-dept"><?php echo htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8'); ?></div>
    <div>
      <button type="button" class="edit-profile-btn" id="openProfileModalBtn">Edit Photo &amp; Password</button>
    </div>
  </div>

  <button type="button" class="drawer-nav-btn" data-tab="home">0. Home</button>
  <button type="button" class="drawer-nav-btn" data-tab="add_result">1. Add Result</button>
  <button type="button" class="drawer-nav-btn" data-tab="history">2. Student Result History</button>
</aside>

<main class="portal-wrap">
  <?php if ($flashMsg !== ""): ?>
    <div class="flash-ok"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
  <?php endif; ?>
  <?php if ($flashErr !== ""): ?>
    <div class="flash-err"><?php echo htmlspecialchars($flashErr, ENT_QUOTES, 'UTF-8'); ?></div>
  <?php endif; ?>

  <div id="mpLectHomePanel">
    <div class="home-header-row">
      <div>
        <h2 class="home-title">Lecturer Home &mdash; Motta Polytechnic College</h2>
        <p class="home-sub">Welcome, <?php echo htmlspecialchars($lecName, ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8'); ?></p>
      </div>
      <span class="home-badge">Home</span>
    </div>
    <div class="home-grid">
      <div class="home-card" style="border-top:4px solid #1d4ed8;">
        <h3>1. Add Result</h3>
        <p>View &amp; enter Mid (max 20), Assignment (max 20), Final (max 40), and Project (max 20) scores for department students.</p>
        <button type="button" class="btn-primary" data-tab="add_result">Open Add Result</button>
      </div>
      <div class="home-card" style="border-top:4px solid #1e1b4b;">
        <h3>2. Student Result History</h3>
        <p>Read-only record of submitted student results, totals, and grades.</p>
        <button type="button" class="btn-primary" data-tab="history">Open Result History</button>
      </div>
    </div>
  </div>

  <section id="tab-add_result">
    <div style="margin-bottom:14px;">
      <h2 style="margin:0;font-size:19px;font-weight:800;">Add Result &mdash; <?php echo htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($normYr !== "" ? "Year " . $normYr : "All Years", ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars($normSm !== "" ? "Semester " . $normSm : "All Semesters", ENT_QUOTES, 'UTF-8'); ?>)</h2>
      <?php if (!empty($lecTermLocked)): ?><p style="margin:3px 0 0;font-size:12.5px;color:#047857;font-weight:700;">Your assigned term: Year <?php echo (int)$lecTermYr; ?> &bull; Semester <?php echo (int)$lecTermSm; ?> <?php if (!empty($lecSecDigits)): ?>&bull; Section <?php echo (int)$lecSecDigits; ?><?php endif; ?> &mdash; only students of this department in this Year, Semester<?php echo !empty($lecSecDigits) ? ' &amp; Section' : ''; ?> are listed.</p><?php endif; ?>
      <p style="margin:3px 0 0;font-size:12.5px;color:#475569;">Filter by Year &amp; Semester. Enter Mid (/20), Assign (/20), Final (/40), Project (/20) to see Total (/100) &amp; Grade, then Save to send to Head, History &amp; Student.</p>
    </div>

    <form method="get" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-bottom:16px;background:#f8fafc;padding:12px;border-radius:10px;border:1px solid #e2e8f0;">
      <input type="hidden" name="tab" value="add_result">
      <div>
        <label style="display:block;font-size:12px;font-weight:700;margin-bottom:4px;">Year</label>
        <select name="yr" <?php echo !empty($lecTermLocked) ? 'disabled title="Your Year and Semester are set by the Admin"' : ''; ?>>
          <option value="">All Years</option>
          <option value="1" <?php echo $normYr==='1'?'selected':''; ?>>1st Year</option>
          <option value="2" <?php echo $normYr==='2'?'selected':''; ?>>2nd Year</option>
          <option value="3" <?php echo $normYr==='3'?'selected':''; ?>>3rd Year</option>
          <option value="4" <?php echo $normYr==='4'?'selected':''; ?>>4th Year</option>
        </select>
      </div>
      <div>
        <label style="display:block;font-size:12px;font-weight:700;margin-bottom:4px;">Semester</label>
        <select name="sem" <?php echo !empty($lecTermLocked) ? 'disabled title="Your Year and Semester are set by the Admin"' : ''; ?>>
          <option value="">All Semesters</option>
          <option value="1" <?php echo $normSm==='1'?'selected':''; ?>>1st Semester</option>
          <option value="2" <?php echo $normSm==='2'?'selected':''; ?>>2nd Semester</option>
        </select>
      </div>
      <div style="display:flex;align-items:flex-end;gap:8px;">
        <button type="submit" class="btn-primary">Filter</button>
        <a href="?tab=add_result" style="background:#10b981;color:#fff;text-decoration:none;padding:9px 14px;border-radius:9px;font-size:13px;font-weight:700;display:inline-flex;align-items:center;">Reset</a>
      </div>
    </form>

    <div style="overflow-x:auto;">
      <table>
        <thead>
          <tr>
            <th>Student</th>
            <th>Course &amp; Term</th>
            <th>Mid (/20)</th>
            <th>Assign (/20)</th>
            <th>Final (/40)</th>
            <th>Project (/20)</th>
            <th>Total (/100)</th>
            <th>Grade</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($deptStudents)): ?>
            <tr>
              <td colspan="9" style="text-align:center;color:#64748b;padding:18px;">
                No pending students waiting for result in this filter. Submitted results are in Student Result History.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($deptStudents as $ds): ?>
              <tr class="score-calc-row">
                <form method="post" class="result-row-form">
                  <input type="hidden" name="active_tab" value="add_result">
                  <input type="hidden" name="enrollment_id" value="<?php echo (int)$ds['enrollment_id']; ?>">
                            <input type="hidden" name="student_id" value="<?php echo (int)$ds['student_id']; ?>">
                            <input type="hidden" name="course_id" value="<?php echo (int)$ds['course_id']; ?>">
                  <td><strong><?php echo htmlspecialchars((string)$ds['student_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                  <td>
                    <?php echo htmlspecialchars((string)$ds['course_title'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if (!empty($ds['year_level']) || !empty($ds['semester'])): ?>
                      <br><small style="color:#64748b;"><?php echo htmlspecialchars((string)($ds['year_level'] ?: '-'), ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo htmlspecialchars((string)($ds['semester'] ?: '-'), ENT_QUOTES, 'UTF-8'); ?></small>
                    <?php endif; ?>
                  </td>
                  <td style="width:86px;"><input type="number" step="0.01" min="0" max="20" name="mid_score" class="sc-in sc-mid" value="<?php echo htmlspecialchars((string)($ds['mid_score'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required></td>
                  <td style="width:90px;"><input type="number" step="0.01" min="0" max="20" name="assignment_score" class="sc-in sc-asg" value="<?php echo htmlspecialchars((string)($ds['assignment_score'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required></td>
                  <td style="width:86px;"><input type="number" step="0.01" min="0" max="40" name="final_score" class="sc-in sc-fin" value="<?php echo htmlspecialchars((string)($ds['final_score'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required></td>
                  <td style="width:86px;"><input type="number" step="0.01" min="0" max="20" name="project_score" class="sc-in sc-prj" value="<?php echo htmlspecialchars((string)($ds['project_score'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required></td>
                  <td style="width:88px;font-weight:800;color:#1e3a8a;"><span class="sc-total">0</span>/100</td>
                  <td style="width:68px;font-weight:800;"><span class="sc-grade">-</span></td>
                  <td>
                    <button type="submit" name="save_result" value="1" class="btn-primary" style="padding:7px 12px;font-size:12px;">Save</button>
                  </td>
                </form>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <section id="tab-history">
    <div style="margin-bottom:14px;">
      <h2 style="margin:0;font-size:19px;font-weight:800;">Student Result History (Read-Only Record of Sent Results)</h2>
      <p style="margin:3px 0 0;font-size:12.5px;color:#475569;">Read-only history of submitted student results for <?php echo htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8'); ?>.</p>
    </div>
    <div style="overflow-x:auto;">
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Student</th>
            <th>Course</th>
            <th>Mid</th>
            <th>Assign</th>
            <th>Final</th>
            <th>Project</th>
            <th>Total</th>
            <th>Grade</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($historyRows)): ?>
            <tr><td colspan="10" style="text-align:center;color:#64748b;">No sent student results found yet.</td></tr>
          <?php else: ?>
            <?php foreach ($historyRows as $idx => $h):
              $mS = (float)($h['mid_score'] ?? 0);
              $aS = (float)($h['assignment_score'] ?? 0);
              $fS = (float)($h['final_score'] ?? 0);
              $pS = (float)($h['project_score'] ?? 0);
              $tot = !empty($h['score']) ? (float)$h['score'] : round($mS + $aS + $fS + $pS, 2);
              $grd = (string)($h['grade'] ?? mp_head_rule_grade($tot));
              $stTxt = (string)($h['grade_status'] ?? 'submitted');
            ?>
              <tr>
                <td><?php echo $idx + 1; ?></td>
                <td><strong><?php echo htmlspecialchars((string)$h['student_name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                <td><?php echo htmlspecialchars((string)$h['course_title'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?php echo $mS; ?></td>
                <td><?php echo $aS; ?></td>
                <td><?php echo $fS; ?></td>
                <td><?php echo $pS; ?></td>
                <td><strong><?php echo $tot; ?></strong></td>
                <td><strong><?php echo htmlspecialchars($grd, ENT_QUOTES, 'UTF-8'); ?></strong></td>
                <td><span style="background:#dbeafe;color:#1e3a8a;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;"><?php echo htmlspecialchars($stTxt, ENT_QUOTES, 'UTF-8'); ?></span></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>

<div class="modal-backdrop" id="profileModal">
  <div class="modal-box">
    <div style="display:flex;justify-content:space-between;align-items:center;">
      <h3 style="margin:0;font-size:18px;font-weight:800;">Edit Photo &amp; Password</h3>
      <button type="button" id="closeProfileModalBtn" style="background:#f1f5f9;border:0;border-radius:8px;padding:6px 10px;font-weight:800;cursor:pointer;">&#10005;</button>
    </div>
    <form method="post" enctype="multipart/form-data">
      <label for="f_photo">Profile Photo</label>
      <input id="f_photo" type="file" name="profile_photo" accept="image/*">

      <label for="f_cur">Current Password</label>
      <input id="f_cur" type="password" name="current_password" placeholder="Enter current password">

      <label for="f_new">New Password</label>
      <input id="f_new" type="password" name="new_password" placeholder="Enter new password">

      <label for="f_conf">Confirm New Password</label>
      <input id="f_conf" type="password" name="confirm_password" placeholder="Confirm new password">

      <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:16px;">
        <button type="button" id="cancelProfileModalBtn" style="background:#e2e8f0;border:0;padding:9px 15px;border-radius:10px;font-weight:700;cursor:pointer;">Cancel</button>
        <button type="submit" name="update_profile" value="1" class="btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var drawer = document.getElementById("mpLectSidebar");
  var backdrop = document.getElementById("drawerBackdrop");
  var openBtn = document.getElementById("openDrawerBtn");
  var homePanel = document.getElementById("mpLectHomePanel");
  var modal = document.getElementById("profileModal");

  var SECTIONS = {
    home: homePanel,
    add_result: document.getElementById("tab-add_result"),
    history: document.getElementById("tab-history")
  };

  function openDrawer() {
    if (drawer) drawer.classList.add("open");
    if (backdrop) backdrop.classList.add("open");
  }
  function closeDrawer() {
    if (drawer) drawer.classList.remove("open");
    if (backdrop) backdrop.classList.remove("open");
  }
  function openModal() {
    closeDrawer();
    if (modal) modal.classList.add("open");
  }
  function closeModal() {
    if (modal) modal.classList.remove("open");
  }

  function selectTab(tabName) {
    var key = SECTIONS[tabName] ? tabName : "home";
    closeDrawer();
    try {
      var u = new URL(window.location.href);
      u.searchParams.set("tab", key);
      window.history.replaceState({}, "", u.toString());
    } catch (e) {}

    Object.keys(SECTIONS).forEach(function (k) {
      var el = SECTIONS[k];
      if (!el) return;
      if (k === "home") {
        el.style.display = (key === "home") ? "block" : "none";
      } else {
        el.classList.toggle("active-sec", k === key);
        el.style.display = (k === key) ? "block" : "none";
      }
    });

    document.querySelectorAll(".drawer-nav-btn").forEach(function (b) {
      b.classList.toggle("active", b.getAttribute("data-tab") === key);
    });
  }

  window.mpExactTabSwitch = selectTab;

  if (openBtn) {
    openBtn.addEventListener("click", function (e) {
      e.preventDefault();
      e.stopPropagation();
      openDrawer();
    });
  }
  if (backdrop) {
    backdrop.addEventListener("click", closeDrawer);
  }
  document.getElementById("openProfileModalBtn").addEventListener("click", function (e) {
    e.preventDefault();
    openModal();
  });
  document.getElementById("closeProfileModalBtn").addEventListener("click", closeModal);
  document.getElementById("cancelProfileModalBtn").addEventListener("click", closeModal);
  if (modal) {
    modal.addEventListener("click", function (e) {
      if (e.target === modal) closeModal();
    });
  }

  document.addEventListener("click", function (e) {
    var btn = e.target && e.target.closest ? e.target.closest("[data-tab]") : null;
    if (!btn) return;
    var t = btn.getAttribute("data-tab");
    if (t) {
      e.preventDefault();
      selectTab(t);
    }
  });

  document.addEventListener("submit", function (e) {
    var form = e.target;
    if (!form || !form.classList || !form.classList.contains("result-row-form")) return;
    var mid = form.querySelector('input[name="mid_score"]');
    var asg = form.querySelector('input[name="assignment_score"]');
    var fin = form.querySelector('input[name="final_score"]');
    var prj = form.querySelector('input[name="project_score"]');
    var mVal = mid ? parseFloat(mid.value) : 0;
    var aVal = asg ? parseFloat(asg.value) : 0;
    var fVal = fin ? parseFloat(fin.value) : 0;
    var pVal = prj ? parseFloat(prj.value) : 0;

    if (isNaN(mVal) || mVal < 0 || mVal > 20) {
      e.preventDefault();
      alert("Mid score must be between 0 and 20!");
      if (mid) mid.focus();
      return;
    }
    if (isNaN(aVal) || aVal < 0 || aVal > 20) {
      e.preventDefault();
      alert("Assignment score must be between 0 and 20!");
      if (asg) asg.focus();
      return;
    }
    if (isNaN(fVal) || fVal < 0 || fVal > 40) {
      e.preventDefault();
      alert("Final score must be between 0 and 40!");
      if (fin) fin.focus();
      return;
    }
    if (isNaN(pVal) || pVal < 0 || pVal > 20) {
      e.preventDefault();
      alert("Project score must be between 0 and 20!");
      if (prj) prj.focus();
      return;
    }
  }, true);

  var initial = <?php echo json_encode($activeTab); ?>;
  try {
    var qp = new URL(window.location.href).searchParams.get("tab");
    if (qp && SECTIONS[qp]) initial = qp;
  } catch (e) {}
  selectTab(initial);
})();

</script>
<script>
(function() {
  function calcGrade(tot) {
    if (tot >= 85) return "A";
    if (tot >= 80) return "A-";
    if (tot >= 75) return "B+";
    if (tot >= 70) return "B";
    if (tot >= 65) return "B-";
    if (tot >= 60) return "C+";
    if (tot >= 50) return "C";
    if (tot >= 45) return "D";
    return "F";
  }

  function updateRow(tr) {
    if (!tr) return;
    var m = parseFloat((tr.querySelector(".sc-mid") || {}).value) || 0;
    var a = parseFloat((tr.querySelector(".sc-asg") || {}).value) || 0;
    var f = parseFloat((tr.querySelector(".sc-fin") || {}).value) || 0;
    var p = parseFloat((tr.querySelector(".sc-prj") || {}).value) || 0;
    var sum = Math.round((m + a + f + p) * 100) / 100;
    var totEl = tr.querySelector(".sc-total");
    var grdEl = tr.querySelector(".sc-grade");
    if (totEl) totEl.textContent = sum;
    if (grdEl) grdEl.textContent = calcGrade(sum);
  }

  document.addEventListener("input", function(e) {
    if (!e.target || !e.target.classList || !e.target.classList.contains("sc-in")) return;
    var tr = e.target.closest("tr");
    updateRow(tr);
  });

  document.querySelectorAll("tr.score-calc-row").forEach(updateRow);
})();
</script>


<!-- MP_DEDUP_ADD_RESULT_ROWS -->
<script>
document.addEventListener("DOMContentLoaded", function() {
    var tables = document.querySelectorAll("table");
    tables.forEach(function(tbl) {
        var headers = Array.from(tbl.querySelectorAll("thead th")).map(function(th) {
            return (th.textContent || "").trim().toLowerCase();
        });
        var hasMid = headers.some(function(h) { return h.indexOf("mid") !== -1; });
        if (!hasMid) return;

        var seen = new Set();
        tbl.querySelectorAll("tbody tr").forEach(function(tr) {
            var tds = tr.querySelectorAll("td");
            if (tds.length < 2) return;
            var stuName = (tds[0].textContent || "").trim().toLowerCase().replace(/\s+/g, " ");
            var crsName = (tds[1].textContent || "").trim().toLowerCase().replace(/\s+/g, " ");
            var key = stuName + "||" + crsName;
            if (seen.has(key)) {
                tr.remove();
            } else {
                seen.add(key);
            }
        });
    });
});
</script>
<!-- /MP_DEDUP_ADD_RESULT_ROWS -->

<!-- MP_LEC_MOBILE_VERTICAL -->
<style>
@media (max-width: 900px) {
    html, body {
        width: 100% !important;
        max-width: 100% !important;
        overflow-x: hidden !important;
        margin: 0 !important;
        padding: 0 !important;
        box-sizing: border-box !important;
    }

    .lec-layout,
    .main-grid,
    .grid-2,
    .row,
    .cards-grid,
    .dashboard-grid,
    .filter-bar {
        display: flex !important;
        flex-direction: column !important;
        grid-template-columns: 1fr !important;
        gap: 12px !important;
        width: 100% !important;
        max-width: 100% !important;
        box-sizing: border-box !important;
    }

    header, .lec-header, .topbar, .navbar, .lec-main, .lec-content, .card, section, form {
        width: 100% !important;
        max-width: 100% !important;
        box-sizing: border-box !important;
    }

    select, input, button {
        max-width: 100% !important;
        box-sizing: border-box !important;
    }

    .mp-table-wrap,
    .table-responsive {
        width: 100% !important;
        max-width: 100% !important;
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
<!-- /MP_LEC_MOBILE_VERTICAL -->
</body>
</html>