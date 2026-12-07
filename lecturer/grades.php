<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["lecturer", "head", "department_head", "admin"], "../login.php");

$lecturerId   = (int)($user["id"] ?? 0);
$lecturerName = (string)($user["full_name"] ?? "Lecturer");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$lecDeptId  = (int)($user["department_id"] ?? 0);
$lecYearRaw = trim((string)($user["year_level"] ?? ""));
$lecSemRaw  = trim((string)($user["semester"] ?? ""));
$lecSecRaw  = trim((string)($user["section"] ?? ""));

if ($lecturerId > 0) {
    $uColsRes = $conn->query("SHOW COLUMNS FROM users");
    $uCols = [];
    if ($uColsRes) {
        while ($uc = $uColsRes->fetch_assoc()) {
            if (!empty($uc["Field"])) {
                $uCols[(string)$uc["Field"]] = true;
            }
        }
    }
    $selFields = ["department_id"];
    if (isset($uCols["year_level"])) { $selFields[] = "year_level"; }
    if (isset($uCols["semester"]))   { $selFields[] = "semester"; }
    if (isset($uCols["section"]))    { $selFields[] = "section"; }

    $stMeta = $conn->prepare("SELECT " . implode(", ", $selFields) . " FROM users WHERE id = ? LIMIT 1");
    if ($stMeta) {
        $stMeta->bind_param("i", $lecturerId);
        $stMeta->execute();
        $resM = $stMeta->get_result();
        if ($rowM = $resM->fetch_assoc()) {
            if ($lecDeptId <= 0) { $lecDeptId = (int)($rowM["department_id"] ?? 0); }
            if ($lecYearRaw === "" && isset($rowM["year_level"])) { $lecYearRaw = trim((string)$rowM["year_level"]); }
            if ($lecSemRaw === "" && isset($rowM["semester"]))   { $lecSemRaw = trim((string)$rowM["semester"]); }
            if ($lecSecRaw === "" && isset($rowM["section"]))    { $lecSecRaw = trim((string)$rowM["section"]); }
        }
        $stMeta->close();
    }
}

$errors = [];
$success = "";

// Ensure result_history table exists
$conn->query("
    CREATE TABLE IF NOT EXISTS result_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        registration_id INT NOT NULL,
        student_id INT NOT NULL,
        course_id INT NOT NULL,
        lecturer_id INT NOT NULL,
        department_name VARCHAR(150) NOT NULL DEFAULT 'General',
        student_name VARCHAR(150) NOT NULL DEFAULT '',
        student_id_no VARCHAR(80) NOT NULL DEFAULT '',
        course_code VARCHAR(50) NOT NULL DEFAULT '',
        course_title VARCHAR(200) NOT NULL DEFAULT '',
        lecturer_name VARCHAR(150) NOT NULL DEFAULT '',
        section VARCHAR(80) NOT NULL DEFAULT '',
        year_level VARCHAR(80) NOT NULL DEFAULT '',
        semester VARCHAR(80) NOT NULL DEFAULT '',
        score DECIMAL(6,2) NOT NULL DEFAULT 0.00,
        grade VARCHAR(10) NOT NULL DEFAULT 'F',
        breakdown_json TEXT NULL,
        submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_reg_course (registration_id, course_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$colChk = $conn->query("SHOW COLUMNS FROM result_history LIKE 'breakdown_json'");
if ($colChk && $colChk->num_rows === 0) {
    $conn->query("ALTER TABLE result_history ADD COLUMN breakdown_json TEXT NULL AFTER grade");
}

// Ensure grade_sheet_templates table exists
$conn->query("
    CREATE TABLE IF NOT EXISTS grade_sheet_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        course_id INT NOT NULL,
        lecturer_id INT NOT NULL,
        components_json TEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_course_lec (course_id, lecturer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

function compute_letter_grade(float $score): string {
    if ($score >= 90) return "A+";
    if ($score >= 85) return "A";
    if ($score >= 80) return "A-";
    if ($score >= 75) return "B+";
    if ($score >= 70) return "B";
    if ($score >= 65) return "B-";
    if ($score >= 60) return "C+";
    if ($score >= 50) return "C";
    if ($score >= 40) return "D";
    return "F";
}

function norm_year_key(string $val): string {
    $v = strtolower(trim($val));
    if ($v === "") return "";
    if (preg_match('/\b1\b|^1st\b/', $v)) return "1";
    if (preg_match('/\b2\b|^2nd\b/', $v)) return "2";
    if (preg_match('/\b3\b|^3rd\b/', $v)) return "3";
    if (preg_match('/\b4\b|^4th\b/', $v)) return "4";
    return preg_replace('/\s+/', ' ', $v);
}

function norm_sem_key(string $val): string {
    $v = strtolower(trim($val));
    if ($v === "") return "";
    if (preg_match('/\b1\b|^1st\b/', $v)) return "1";
    if (preg_match('/\b2\b|^2nd\b/', $v)) return "2";
    if (preg_match('/\b3\b|^3rd\b/', $v)) return "3";
    return preg_replace('/\s+/', ' ', $v);
}

$courses = [];
$stC = $conn->prepare("
    SELECT c.id, c.code, c.title, c.credit_hours, c.department_id,
           c.year_level AS course_year, c.semester AS course_sem, d.name AS dept_name
    FROM courses c
    LEFT JOIN departments d ON d.id = c.department_id
    WHERE c.lecturer_id = ?
    ORDER BY c.code ASC
");
if ($stC) {
    $stC->bind_param("i", $lecturerId);
    $stC->execute();
    $resC = $stC->get_result();
    if ($resC) {
        while ($r = $resC->fetch_assoc()) {
            $courses[] = $r;
        }
    }
    $stC->close();
}

$selectedCourseId = (int)($_GET["course_id"] ?? ($_POST["course_id"] ?? ($courses[0]["id"] ?? 0)));
$validCourse = null;
foreach ($courses as $c) {
    if ((int)$c["id"] === $selectedCourseId) {
        $validCourse = $c;
        break;
    }
}
if (!$validCourse && !empty($courses)) {
    $validCourse = $courses[0];
    $selectedCourseId = (int)$validCourse["id"];
}

// Blank/starter item for lecturer to name freely (e.g. type "Mid" then enter score like 20 or 30, or add as many items as desired)
$draftComponents = [
    ["label" => "", "max" => ""],
];
$savedComponents = [];
$isSheetCreated = false;

if ($validCourse && $selectedCourseId > 0) {
    $stTpl = $conn->prepare("SELECT components_json FROM grade_sheet_templates WHERE course_id = ? AND lecturer_id = ? LIMIT 1");
    if ($stTpl) {
        $stTpl->bind_param("ii", $selectedCourseId, $lecturerId);
        $stTpl->execute();
        $resTpl = $stTpl->get_result();
        if ($resTpl && ($tplRow = $resTpl->fetch_assoc()) && !empty($tplRow["components_json"])) {
            $decodedTpl = json_decode((string)$tplRow["components_json"], true);
            if (is_array($decodedTpl) && !empty($decodedTpl)) {
                $savedComponents = $decodedTpl;
                $draftComponents = $decodedTpl;
                $isSheetCreated = true;
            }
        }
        $stTpl->close();
    }
}

// Create / Save Custom Grade Sheet Structure defined freely by the lecturer
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["create_sheet"])) {
    if (!$validCourse) {
        $errors[] = "No valid course assigned to your account.";
    } else {
        $rawLabels = $_POST["comp_label"] ?? [];
        $rawMaxes  = $_POST["comp_max"] ?? [];
        $parsedComps = [];
        $draftPreview = [];
        $totalMaxCheck = 0.0;
        $hasNegative = false;

        foreach ($rawLabels as $idx => $lblRaw) {
            $lbl = trim((string)$lblRaw);
            $mxRaw = trim((string)($rawMaxes[$idx] ?? ""));
            $mx = ($mxRaw !== "" && is_numeric($mxRaw)) ? round((float)$mxRaw, 2) : 0.0;

            if ($mx < 0) {
                $hasNegative = true;
            }

            if ($lbl !== "" || $mxRaw !== "") {
                $draftPreview[] = ["label" => $lbl, "max" => $mxRaw];
            }

            if ($lbl !== "" && $mx > 0) {
                $parsedComps[] = ["label" => $lbl, "max" => $mx];
                $totalMaxCheck += $mx;
            }
        }

        if (!empty($draftPreview)) {
            $draftComponents = $draftPreview;
        }

        if ($hasNegative) {
            $errors[] = "Component score cannot be less than 0.";
        } elseif (empty($parsedComps)) {
            $errors[] = "Enter at least one assessment name (e.g., Mid) and its score greater than 0.";
        } elseif ($totalMaxCheck > 100.0 + 0.0001) {
            $errors[] = "Total score across all components cannot exceed 100 (currently {$totalMaxCheck}).";
        } else {
            $savedComponents = $parsedComps;
            $draftComponents = $parsedComps;
            $tplJson = json_encode($savedComponents, JSON_UNESCAPED_UNICODE);

            $stSaveTpl = $conn->prepare("
                INSERT INTO grade_sheet_templates (course_id, lecturer_id, components_json)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE components_json = VALUES(components_json)
            ");
            if ($stSaveTpl) {
                $stSaveTpl->bind_param("iis", $selectedCourseId, $lecturerId, $tplJson);
                if ($stSaveTpl->execute()) {
                    $isSheetCreated = true;
                    $success = "Grade sheet structure saved (Total: {$totalMaxCheck} / 100). Enter student scores below.";
                } else {
                    $errors[] = "Failed to save grade sheet form: " . $stSaveTpl->error;
                }
                $stSaveTpl->close();
            }
        }
    }
}

// Submit Grades -> Move to Result History & Lock/Remove from active entry list
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["save_grades"])) {
    if (!$validCourse) {
        $errors[] = "No valid course assigned to your account.";
    } elseif (!$isSheetCreated || empty($savedComponents)) {
        $errors[] = "Create and save your assessment components first before entering student scores.";
    } else {
        $compScoresInput = $_POST["comp_scores"] ?? [];
        $updatedCount = 0;
        $skippedNotApproved = 0;
        $validationFailed = false;

        if (is_array($compScoresInput)) {
            foreach ($compScoresInput as $regIdRaw => $stuCompMap) {
                if (!is_array($stuCompMap)) continue;
                $rowSum = 0.0;
                foreach ($savedComponents as $cIdx => $cDef) {
                    $valRaw = trim((string)($stuCompMap[$cIdx] ?? ""));
                    $cMax = (float)($cDef["max"] ?? 0);
                    $cLbl = (string)($cDef["label"] ?? ("Item " . ((int)$cIdx + 1)));
                    if ($valRaw !== "") {
                        if (!is_numeric($valRaw)) {
                            $errors[] = "Invalid score entered for {$cLbl}.";
                            $validationFailed = true;
                            break 2;
                        }
                        $numV = (float)$valRaw;
                        if ($numV < 0) {
                            $errors[] = "{$cLbl} score cannot be less than 0.";
                            $validationFailed = true;
                            break 2;
                        }
                        if ($cMax > 0 && $numV > $cMax + 0.0001) {
                            $errors[] = "{$cLbl} score ({$numV}) cannot exceed its maximum ({$cMax}).";
                            $validationFailed = true;
                            break 2;
                        }
                        $rowSum += $numV;
                    }
                }
                if ($rowSum > 100.0 + 0.0001) {
                    $errors[] = "Total score for a student cannot exceed 100.";
                    $validationFailed = true;
                    break;
                }
            }
        }

        if (!$validationFailed) {
            $conn->begin_transaction();
            try {
                $stFetch = $conn->prepare("
                    SELECT r.id AS reg_id, r.student_id, r.semester, r.status AS reg_status, r.grade_locked, r.approved_by_head, r.grade_status,
                           u.full_name AS student_name, u.student_id_no, u.year_level, u.section
                    FROM registrations r
                    JOIN courses c ON c.id = r.course_id
                    JOIN users u ON u.id = r.student_id
                    WHERE r.id = ? AND r.course_id = ? AND c.lecturer_id = ?
                    LIMIT 1
                ");
                $stUpd = $conn->prepare("
                    UPDATE registrations
                    SET score = ?, grade = ?, grade_status = 'submitted', grade_locked = 1
                    WHERE id = ? AND course_id = ?
                      AND LOWER(TRIM(COALESCE(status, ''))) = 'approved'
                      AND COALESCE(grade_locked, 0) = 0
                      AND COALESCE(approved_by_head, 0) = 0
                      AND LOWER(TRIM(COALESCE(grade_status, ''))) != 'approved'
                ");
                $stHist = $conn->prepare("
                    INSERT INTO result_history (
                        registration_id, student_id, course_id, lecturer_id,
                        department_name, student_name, student_id_no,
                        course_code, course_title, lecturer_name,
                        section, year_level, semester, score, grade, breakdown_json, submitted_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                if (!$stFetch || !$stUpd || !$stHist) {
                    throw new Exception("Failed to prepare statements: " . $conn->error);
                }

                $deptName    = (string)($validCourse["dept_name"] ?? "General");
                $courseCode  = (string)($validCourse["code"] ?? "");
                $courseTitle = (string)($validCourse["title"] ?? "");

                if (is_array($compScoresInput)) {
                    foreach ($compScoresInput as $regIdRaw => $stuCompMap) {
                        $regId = (int)$regIdRaw;
                        if ($regId <= 0 || !is_array($stuCompMap)) {
                            continue;
                        }

                        $hasAnyScore = false;
                        $totalScore = 0.0;
                        $breakdownList = [];

                        foreach ($savedComponents as $cIdx => $cDef) {
                            $valRaw = trim((string)($stuCompMap[$cIdx] ?? ""));
                            $cMax = (float)($cDef["max"] ?? 0);
                            $cLbl = (string)($cDef["label"] ?? ("Item " . ($cIdx + 1)));
                            if ($valRaw !== "" && is_numeric($valRaw)) {
                                $hasAnyScore = true;
                                $numV = max(0.0, min($cMax > 0 ? $cMax : 100.0, (float)$valRaw));
                                $totalScore += $numV;
                                $breakdownList[] = [
                                    "label" => $cLbl,
                                    "score" => round($numV, 2),
                                    "max"   => $cMax,
                                ];
                            } else {
                                $breakdownList[] = [
                                    "label" => $cLbl,
                                    "score" => null,
                                    "max"   => $cMax,
                                ];
                            }
                        }

                        if (!$hasAnyScore) {
                            continue;
                        }

                        $scoreVal = round(max(0.0, min(100.0, $totalScore)), 2);

                        $stFetch->bind_param("iii", $regId, $selectedCourseId, $lecturerId);
                        $stFetch->execute();
                        $resF = $stFetch->get_result();
                        $stuRow = $resF ? $resF->fetch_assoc() : null;
                        if (!$stuRow) {
                            continue;
                        }

                        $regSt = strtolower(trim((string)($stuRow["reg_status"] ?? "")));
                        if ($regSt !== "approved") {
                            $skippedNotApproved++;
                            continue;
                        }
                        if ((int)($stuRow["grade_locked"] ?? 0) === 1 || (int)($stuRow["approved_by_head"] ?? 0) === 1) {
                            continue;
                        }

                        $gradeLetter = compute_letter_grade($scoreVal);
                        $stUpd->bind_param("dsii", $scoreVal, $gradeLetter, $regId, $selectedCourseId);
                        $stUpd->execute();

                        if ($stUpd->affected_rows > 0) {
                            $stuId   = (int)$stuRow["student_id"];
                            $stuName = (string)($stuRow["student_name"] ?? "");
                            $stuIdNo = (string)($stuRow["student_id_no"] ?? "");
                            $yrLvl   = (string)($stuRow["year_level"] ?? "");
                            $sec     = (string)($stuRow["section"] ?? "");
                            $sem     = (string)($stuRow["semester"] ?? "");
                            $bdJson  = json_encode($breakdownList, JSON_UNESCAPED_UNICODE);

                            $stHist->bind_param(
                                "iiiisssssssssdss",
                                $regId,
                                $stuId,
                                $selectedCourseId,
                                $lecturerId,
                                $deptName,
                                $stuName,
                                $stuIdNo,
                                $courseCode,
                                $courseTitle,
                                $lecturerName,
                                $sec,
                                $yrLvl,
                                $sem,
                                $scoreVal,
                                $gradeLetter,
                                $bdJson
                            );
                            $stHist->execute();
                            $updatedCount++;
                        }
                    }
                }

                $stFetch->close();
                $stUpd->close();
                $stHist->close();
                $conn->commit();

                if ($updatedCount > 0) {
                    $success = "Submitted {$updatedCount} student result(s) to Result History and cleared them from the active form.";
                    if ($skippedNotApproved > 0) {
                        $success .= " ({$skippedNotApproved} non-approved registration(s) skipped.)";
                    }
                } else {
                    $errors[] = "Enter scores for at least one unlocked APPROVED student before submitting.";
                }
            } catch (Throwable $ex) {
                $conn->rollback();
                $errors[] = "Error saving grades: " . $ex->getMessage();
            }
        }
    }
}

// Load ONLY unlocked APPROVED students matching Lecturer's Department, Year, Semester, and Section
$students = [];
$activeFilterSummary = "";
if ($validCourse && $isSheetCreated && !empty($savedComponents)) {
    $effDept = (int)($validCourse["department_id"] ?? 0);
    if ($effDept <= 0) { $effDept = $lecDeptId; }

    $effYearRaw = trim((string)($validCourse["course_year"] ?? ""));
    if ($effYearRaw === "") { $effYearRaw = $lecYearRaw; }

    $effSemRaw = trim((string)($validCourse["course_sem"] ?? ""));
    if ($effSemRaw === "") { $effSemRaw = $lecSemRaw; }

    $effSecRaw = $lecSecRaw;

    $stuSql = "
        SELECT r.id AS reg_id, r.status AS reg_status,
               u.department_id, u.student_id_no, u.full_name, u.section, u.year_level,
               COALESCE(r.semester, c.semester, '') AS semester
        FROM registrations r
        JOIN courses c ON c.id = r.course_id
        JOIN users u ON u.id = r.student_id
        WHERE r.course_id = ?
          AND c.lecturer_id = ?
          AND LOWER(TRIM(u.role)) = 'student'
          AND LOWER(TRIM(COALESCE(r.status, ''))) = 'approved'
          AND COALESCE(r.grade_locked, 0) = 0
          AND COALESCE(r.approved_by_head, 0) = 0
    ";
    $types = "ii";
    $params = [$selectedCourseId, $lecturerId];

    if ($effDept > 0) {
        $stuSql .= " AND u.department_id = ?";
        $types .= "i";
        $params[] = $effDept;
    }
    if ($lecDeptId > 0) {
        $stuSql .= " AND u.department_id = ?";
        $types .= "i";
        $params[] = $lecDeptId;
    }
    if ($effSecRaw !== "") {
        $stuSql .= " AND LOWER(TRIM(COALESCE(u.section, ''))) = LOWER(TRIM(?))";
        $types .= "s";
        $params[] = $effSecRaw;
    }

    $stuSql .= " ORDER BY u.full_name ASC, r.id ASC";

    $candidateStudents = [];
    $stS = $conn->prepare($stuSql);
    if ($stS) {
        $stS->bind_param($types, ...$params);
        $stS->execute();
        $resS = $stS->get_result();
        if ($resS) {
            while ($r = $resS->fetch_assoc()) {
                $candidateStudents[] = $r;
            }
        }
        $stS->close();
    }

    $wantYearKey = norm_year_key($effYearRaw);
    $wantLecYearKey = norm_year_key($lecYearRaw);
    $wantSemKey = norm_sem_key($effSemRaw);
    $wantLecSemKey = norm_sem_key($lecSemRaw);

    foreach ($candidateStudents as $cand) {
        $candYearKey = norm_year_key((string)($cand["year_level"] ?? ""));
        $candSemKey  = norm_sem_key((string)($cand["semester"] ?? ""));

        if ($wantYearKey !== "" && $candYearKey !== $wantYearKey) {
            continue;
        }
        if ($wantLecYearKey !== "" && $candYearKey !== $wantLecYearKey) {
            continue;
        }
        if ($wantSemKey !== "" && $candSemKey !== $wantSemKey) {
            continue;
        }
        if ($wantLecSemKey !== "" && $candSemKey !== $wantLecSemKey) {
            continue;
        }

        $students[] = $cand;
    }

    $filterParts = [];
    $filterParts[] = "Dept: " . ($validCourse["dept_name"] ?: ($lecDeptId > 0 ? "Dept #{$lecDeptId}" : "All"));
    $filterParts[] = "Year: " . ($effYearRaw !== "" ? $effYearRaw : "All");
    $filterParts[] = "Semester: " . ($effSemRaw !== "" ? $effSemRaw : "All");
    $filterParts[] = "Section: " . ($effSecRaw !== "" ? $effSecRaw : "All");
    $activeFilterSummary = implode(" | ", $filterParts);
}

$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($lecturerName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Grades — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-badge {
      padding:4px 9px;
      border-radius:999px;
      font-size:11px;
      font-weight:800;
      text-transform:uppercase;
      display:inline-block;
    }
    .mp-badge-info { background:#e0f2fe; color:#075985; border:1px solid #7dd3fc; }
    .mp-badge-ok { background:#dcfce7; color:#166534; border:1px solid #86efac; }
    .mp-badge-purple { background:#ede9fe; color:#5b21b6; border:1px solid #c4b5fd; }

    .mp-grade-form-vertical {
      display:flex;
      flex-direction:column;
      gap:12px;
      align-items:stretch;
    }
    .mp-comp-builder {
      display:flex;
      flex-direction:column;
      gap:8px;
      padding:12px;
      border-radius:10px;
      background:#f8fafc;
      border:1px solid #cbd5e1;
      border-left:5px solid #0284c7;
    }
    .mp-comp-row {
      display:flex;
      flex-direction:column;
      gap:6px;
      padding:10px;
      border-radius:8px;
      background:#ffffff;
      border:1px solid #e2e8f0;
    }
    .mp-comp-actions {
      display:flex;
      flex-direction:column;
      gap:8px;
    }
    .mp-btn-remove {
      background:#fee2e2;
      color:#991b1b;
      border:1px solid #fca5a5;
      border-radius:8px;
      padding:7px 10px;
      font-size:12px;
      font-weight:700;
      cursor:pointer;
      width:100%;
    }
    .mp-grade-list {
      display:flex;
      flex-direction:column;
      gap:10px;
    }
    .mp-grade-line {
      border:1px solid #cbd5e1;
      border-left:5px solid #047857;
      border-radius:10px;
      padding:12px 14px;
      background:#f0fdf4;
      display:flex;
      flex-direction:column;
      gap:8px;
      box-sizing:border-box;
    }
    .mp-grade-line:nth-child(3n+2) {
      border-left-color:#0284c7;
      background:#f0f9ff;
    }
    .mp-grade-line:nth-child(3n) {
      border-left-color:#7c3aed;
      background:#f5f3ff;
    }
    .mp-grade-top {
      display:flex;
      justify-content:space-between;
      align-items:center;
      gap:8px;
      flex-wrap:wrap;
    }
    .mp-grade-sub {
      font-size:12px;
      color:#334155;
    }
    .mp-grade-input-row {
      display:flex;
      flex-direction:column;
      gap:8px;
      padding-top:8px;
      border-top:1px dashed #cbd5e1;
    }
    .mp-comp-input-item {
      display:flex;
      flex-direction:column;
      gap:4px;
    }
    .mp-total-bar {
      display:flex;
      justify-content:space-between;
      align-items:center;
      padding:8px 10px;
      border-radius:8px;
      background:#ffffff;
      border:1px solid #cbd5e1;
      font-size:13px;
      font-weight:800;
      color:#0f172a;
    }
    .mp-filter-strip {
      padding:8px 12px;
      border-radius:8px;
      background:#eff6ff;
      border:1px solid #bfdbfe;
      color:#1e3a8a;
      font-size:12px;
      font-weight:700;
    }
  </style>
<style id="mp-lec-theme-css">
  :root {
    --mp-lec-bg: linear-gradient(135deg, #d8ede4 0%, #eef6f2 52%, #cbe5da 100%);
    --mp-lec-card: #ffffff;
    --mp-lec-ink: #0f172a;
    --mp-lec-border: #cbd5e1;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    min-height: 100vh;
    background: var(--mp-lec-bg) fixed !important;
    background-color: #dceee6 !important;
    color: var(--mp-lec-ink);
    margin: 0;
  }
  main.mp-container {
    background: transparent !important;
    box-sizing: border-box;
    width: 100%;
    overflow-x: hidden;
  }
  header.mp-header,
  .mp-top-bar {
    background: linear-gradient(135deg, #065f46 0%, #047857 100%) !important;
    background-color: #047857 !important;
    display: grid !important;
    grid-template-columns: auto 1fr auto !important;
    align-items: center !important;
    gap: 10px !important;
    padding: 12px 14px !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 90 !important;
    width: 100% !important;
    box-sizing: border-box !important;
  }
  header.mp-header .mp-header-brand,
  .mp-top-bar .mp-center-brand {
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    text-align: center !important;
    gap: 3px !important;
    min-width: 0 !important;
  }
  header.mp-header .mp-logo,
  .mp-top-bar .mp-center-logo {
    width: 44px !important;
    height: 44px !important;
    border-radius: 50% !important;
    object-fit: cover !important;
    border: 2px solid #ffffff !important;
  }
  header.mp-header .mp-header-title,
  .mp-top-bar .mp-center-title {
    margin: 0 !important;
    font-size: 15px !important;
    font-weight: 800 !important;
    line-height: 1.2 !important;
  }
  header.mp-header .mp-header-sub,
  .mp-top-bar .mp-center-sub {
    font-size: 11px !important;
    color: #d1fae5 !important;
  }
  header.mp-header .mp-header-right,
  .mp-top-bar .mp-top-right {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 6px !important;
  }
  header.mp-header .mp-user-chip {
    display: none !important;
  }
  nav.mp-nav {
    display: none !important;
  }
  .mp-lec-toggle,
  .mp-menu-toggle {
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
    flex-shrink: 0;
  }
  .mp-lec-toggle:hover,
  .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
  .mp-lec-backdrop,
  .mp-drawer-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 120;
  }
  .mp-lec-backdrop.open,
  .mp-drawer-backdrop.open { display: block; }
  .mp-lec-drawer,
  .mp-drawer {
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
  .mp-lec-drawer.open,
  .mp-drawer.open { left: 0; }
  .mp-lec-top,
  .mp-drawer-top { display: flex; justify-content: flex-end; }
  .mp-lec-close,
  .mp-drawer-close {
    background: rgba(255, 255, 255, 0.15);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.3);
    border-radius: 8px;
    padding: 4px 10px;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
  }
  .mp-lec-profile,
  .mp-drawer-profile {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.18);
  }
  .mp-lec-avatar,
  .mp-drawer-avatar {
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
  .mp-lec-nav,
  .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
  .mp-lec-link,
  .mp-drawer-link {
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
  .mp-lec-link.active,
  .mp-lec-link:hover,
  .mp-drawer-link.active,
  .mp-drawer-link:hover {
    background: #ffffff;
    color: #065f46;
  }
  section.mp-card {
    background: var(--mp-lec-card) !important;
    border-color: var(--mp-lec-border) !important;
    box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1) !important;
    box-sizing: border-box;
    max-width: 100%;
    overflow-x: hidden;
  }
  @media (max-width: 768px) {
    main.mp-container { padding: 10px 8px !important; }
    section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
    section.mp-card form .mp-input,
    section.mp-card form select,
    section.mp-card form input,
    section.mp-card form button,
    section.mp-card a.mp-btn {
      width: 100% !important;
      max-width: 100% !important;
      box-sizing: border-box !important;
    }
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
  <div class="mp-lec-backdrop" id="mpLecBackdrop"></div>
  <aside class="mp-lec-drawer" id="mpLecDrawer" aria-label="Lecturer Navigation Menu">
    <div class="mp-lec-top">
      <button type="button" class="mp-lec-close" id="mpLecClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-lec-profile">
      <?php $__lcAv = function_exists('user_avatar_url') ? user_avatar_url($user['profile_photo'] ?? '', '../') : ''; ?>
      <?php $__lcNm = (string)($user['full_name'] ?? 'Lecturer'); ?>
      <?php $__lcIn = strtoupper(substr($__lcNm, 0, 1)); ?>
      <?php if ($__lcAv !== ''): ?>
        <img src="<?= e($__lcAv) ?>" alt="Profile" class="mp-lec-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-lec-avatar"><?= e($__lcIn) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($__lcNm) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Lecturer Portal</div>
    </div>
    <nav class="mp-lec-nav">
      <a href="dashboard.php" class="mp-lec-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="courses.php" class="mp-lec-link"><span>Courses</span><span>&rsaquo;</span></a>
      <a href="attendance.php" class="mp-lec-link"><span>Attendance</span><span>&rsaquo;</span></a>
      <a href="grades.php" class="mp-lec-link active"><span>Grades</span><span>&rsaquo;</span></a>
      <a href="result_history.php" class="mp-lec-link"><span>Result History</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Lecturer Grade Sheet Builder &amp; Entry</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ""): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($lecturerName) ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="courses.php">My Courses</a>
    <a href="attendance.php">Attendance</a>
    <a href="grades.php" class="active">Grades</a>
    <a href="result_history.php">Result History</a>
  </nav>

  <main class="mp-container">
    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($success !== ""): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <section class="mp-card">
      <h2 style="margin-top:0;">Select Assigned Course</h2>
      <form method="GET" action="grades.php" class="mp-grade-form-vertical" id="courseFilterForm">
        <div>
          <label for="course_id" style="display:block;font-weight:700;margin-bottom:4px;">Course</label>
          <select id="course_id" name="course_id" class="mp-input" style="width:100%;" onchange="this.form.submit()">
            <?php foreach ($courses as $c): ?>
              <option value="<?= (int)$c["id"] ?>" <?= ((int)$c["id"] === $selectedCourseId) ? "selected" : "" ?>>
                <?= e($c["code"]) ?> — <?= e($c["title"]) ?> (<?= (int)$c["credit_hours"] ?> Cr)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <button type="submit" class="mp-btn mp-btn-blue" style="width:100%;">Filter Students &amp; Sheet</button>
        </div>
      </form>
    </section>

    <?php if ($validCourse): ?>
      <section class="mp-card">
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;">
          <h3 style="margin:0;">Create Assessment Form — <?= e($validCourse["code"]) ?></h3>
          <div style="font-size:13px;color:#334155;">Type any assessment name you want (for example <strong>Mid</strong>, then enter <strong>20</strong> or <strong>30</strong>, add more components as needed; total must not exceed <strong>100</strong> and each value must be &ge; 0).</div>
          <a href="result_history.php" class="mp-btn mp-btn-blue" style="text-align:center;">View Result History</a>
        </div>

        <form method="POST" action="grades.php?course_id=<?= (int)$selectedCourseId ?>" class="mp-grade-form-vertical" id="sheetBuilderForm">
          <input type="hidden" name="course_id" value="<?= (int)$selectedCourseId ?>">

          <div class="mp-comp-builder">
            <div style="font-weight:800;font-size:13px;color:#0f172a;">Assessment Items (Total: <span id="compTotalMaxLbl">0</span> / 100 max)</div>
            <div id="compRowsWrap" style="display:flex;flex-direction:column;gap:8px;">
              <?php foreach ($draftComponents as $idx => $comp): ?>
                <div class="mp-comp-row" data-comp-idx="<?= (int)$idx ?>">
                  <label style="font-size:11px;font-weight:700;color:#475569;">Assessment Name (e.g. Mid)</label>
                  <input type="text" name="comp_label[<?= (int)$idx ?>]" class="mp-input mp-comp-label-inp" value="<?= e((string)($comp["label"] ?? "")) ?>" placeholder="Enter name (e.g. Mid)" required>
                  <label style="font-size:11px;font-weight:700;color:#475569;">Points / Weight (0 to 100 total)</label>
                  <input type="number" step="0.01" min="0" max="100" name="comp_max[<?= (int)$idx ?>]" class="mp-input mp-comp-max-inp" value="<?= e((string)($comp["max"] ?? "")) ?>" placeholder="Enter score (e.g. 20 or 30)" required>
                  <button type="button" class="mp-btn-remove mp-remove-comp-btn">Remove Component</button>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="mp-comp-actions">
              <button type="button" class="mp-btn" id="addCompBtn" style="width:100%;">+ Add Component</button>
              <button type="submit" name="create_sheet" value="1" class="mp-btn mp-btn-blue" style="width:100%;">Create / Save Grade Sheet</button>
            </div>
          </div>
        </form>
      </section>

      <?php if ($isSheetCreated && !empty($savedComponents)): ?>
        <section class="mp-card">
          <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;">
            <h3 style="margin:0;">Student Result Entry — <?= e($validCourse["code"]) ?>: <?= e($validCourse["title"]) ?></h3>
            <?php if ($activeFilterSummary !== ""): ?>
              <div class="mp-filter-strip">Matched Filter: <?= e($activeFilterSummary) ?></div>
            <?php endif; ?>
            <div style="font-size:13px;color:#334155;">Showing only approved students matching your Department, Year, Semester, and Section. Once submitted, results move to <strong>Result History</strong>.</div>
          </div>

          <form method="POST" action="grades.php?course_id=<?= (int)$selectedCourseId ?>" class="mp-grade-form-vertical" id="gradeEntryForm">
            <input type="hidden" name="course_id" value="<?= (int)$selectedCourseId ?>">

            <div class="mp-grade-list">
              <?php if (empty($students)): ?>
                <div class="mp-grade-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
                  No ungraded approved students match your Department, Year, Semester, and Section for this course.
                </div>
              <?php else: ?>
                <?php foreach ($students as $s): ?>
                  <?php $regId = (int)$s["reg_id"]; ?>
                  <div class="mp-grade-line" data-reg-id="<?= $regId ?>">
                    <div class="mp-grade-top">
                      <div>
                        <strong><?= e($s["full_name"]) ?></strong>
                        <span class="mp-badge mp-badge-info"><?= e($s["student_id_no"] ?: "N/A") ?></span>
                        <span class="mp-badge mp-badge-ok">APPROVED</span>
                      </div>
                      <span class="mp-badge mp-badge-purple" id="gbadge_<?= $regId ?>">Total / 100</span>
                    </div>
                    <div class="mp-grade-sub">
                      Year <?= e((string)($s["year_level"] ?? "-")) ?> &bull;
                      Sem <?= e((string)($s["semester"] ?? "-")) ?> &bull;
                      Sec <?= e((string)($s["section"] ?? "-")) ?>
                    </div>

                    <div class="mp-grade-input-row mp-student-comps" data-reg-id="<?= $regId ?>">
                      <?php foreach ($savedComponents as $cIdx => $comp): ?>
                        <?php
                          $cLbl = (string)$comp["label"];
                          $cMax = (float)$comp["max"];
                        ?>
                        <div class="mp-comp-input-item">
                          <label style="font-size:12px;font-weight:700;color:#1e293b;">
                            <?= e($cLbl) ?> (Max: <?= e((string)$cMax) ?>)
                          </label>
                          <input
                            type="number"
                            step="0.01"
                            min="0"
                            max="<?= e((string)$cMax) ?>"
                            name="comp_scores[<?= $regId ?>][<?= (int)$cIdx ?>]"
                            class="mp-input mp-stu-comp-inp"
                            data-max="<?= e((string)$cMax) ?>"
                            value=""
                            placeholder="0 - <?= e((string)$cMax) ?>"
                          >
                        </div>
                      <?php endforeach; ?>

                      <div class="mp-total-bar">
                        <span>Total Score / 100</span>
                        <span id="gtotal_<?= $regId ?>">0.00</span>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>

            <?php if (!empty($students)): ?>
              <div>
                <button type="submit" name="save_grades" value="1" class="mp-btn mp-btn-blue" style="width:100%;">Submit &amp; Send Grades</button>
              </div>
            <?php endif; ?>
          </form>
        </section>
      <?php else: ?>
        <section class="mp-card">
          <div style="text-align:center;color:#475569;padding:10px;">
            Type your assessment name(s) and score(s) above (e.g., <strong>Mid</strong> = <strong>20</strong> or <strong>30</strong>, up to <strong>100</strong> total) and click <strong>Create / Save Grade Sheet</strong> to activate student result entry.
          </div>
        </section>
      <?php endif; ?>
    <?php endif; ?>
  </main>

  <script>
    (function () {
      function calcGrade(sc) {
        if (sc >= 90) return "A+";
        if (sc >= 85) return "A";
        if (sc >= 80) return "A-";
        if (sc >= 75) return "B+";
        if (sc >= 70) return "B";
        if (sc >= 65) return "B-";
        if (sc >= 60) return "C+";
        if (sc >= 50) return "C";
        if (sc >= 40) return "D";
        return "F";
      }

      var compWrap = document.getElementById("compRowsWrap");
      var addCompBtn = document.getElementById("addCompBtn");
      var totalMaxLbl = document.getElementById("compTotalMaxLbl");

      function syncBuilder() {
        var rows = compWrap ? Array.from(compWrap.querySelectorAll(".mp-comp-row")) : [];
        var maxSum = 0;
        rows.forEach(function (r, idx) {
          var lblInp = r.querySelector(".mp-comp-label-inp");
          var maxInp = r.querySelector(".mp-comp-max-inp");
          r.setAttribute("data-comp-idx", idx);
          if (lblInp) lblInp.name = "comp_label[" + idx + "]";
          if (maxInp) maxInp.name = "comp_max[" + idx + "]";
          var mx = maxInp ? (parseFloat(maxInp.value) || 0) : 0;
          if (mx > 0) maxSum += mx;
        });
        if (totalMaxLbl) {
          var rounded = String(Math.round(maxSum * 100) / 100);
          totalMaxLbl.textContent = rounded;
          totalMaxLbl.style.color = (maxSum > 100.0001) ? "#b91c1c" : "#0f172a";
        }
      }

      function syncStudentTotals() {
        document.querySelectorAll(".mp-student-comps").forEach(function (box) {
          var regId = box.getAttribute("data-reg-id");
          var sumScore = 0;
          var hasVal = false;
          box.querySelectorAll(".mp-stu-comp-inp").forEach(function (inp) {
            var mx = parseFloat(inp.getAttribute("data-max")) || 100;
            var raw = inp.value.trim();
            if (raw !== "" && !isNaN(raw)) {
              hasVal = true;
              var v = Math.max(0, Math.min(mx, parseFloat(raw)));
              sumScore += v;
            }
          });
          var totEl = document.getElementById("gtotal_" + regId);
          var badgeEl = document.getElementById("gbadge_" + regId);
          var finalTot = Math.max(0, Math.min(100, sumScore));
          if (totEl) {
            totEl.textContent = finalTot.toFixed(2);
          }
          if (badgeEl) {
            badgeEl.textContent = hasVal ? ("Grade: " + calcGrade(finalTot)) : "Total / 100";
          }
        });
      }

      if (addCompBtn && compWrap) {
        addCompBtn.addEventListener("click", function () {
          var nextIdx = compWrap.querySelectorAll(".mp-comp-row").length;
          var row = document.createElement("div");
          row.className = "mp-comp-row";
          row.setAttribute("data-comp-idx", nextIdx);
          row.innerHTML =
            '<label style="font-size:11px;font-weight:700;color:#475569;">Assessment Name (e.g. Mid)</label>' +
            '<input type="text" name="comp_label[' + nextIdx + ']" class="mp-input mp-comp-label-inp" value="" placeholder="Enter name (e.g. Mid)" required>' +
            '<label style="font-size:11px;font-weight:700;color:#475569;">Points / Weight (0 to 100 total)</label>' +
            '<input type="number" step="0.01" min="0" max="100" name="comp_max[' + nextIdx + ']" class="mp-input mp-comp-max-inp" value="" placeholder="Enter score (e.g. 20 or 30)" required>' +
            '<button type="button" class="mp-btn-remove mp-remove-comp-btn">Remove Component</button>';
          compWrap.appendChild(row);
          syncBuilder();
        });
      }

      document.addEventListener("click", function (e) {
        if (e.target && e.target.classList.contains("mp-remove-comp-btn")) {
          if (!compWrap) return;
          var allRows = compWrap.querySelectorAll(".mp-comp-row");
          if (allRows.length <= 1) {
            alert("At least one assessment item is required.");
            return;
          }
          var row = e.target.closest(".mp-comp-row");
          if (row) row.remove();
          syncBuilder();
        }
      });

      document.addEventListener("input", function (e) {
        if (e.target && (e.target.classList.contains("mp-comp-label-inp") || e.target.classList.contains("mp-comp-max-inp"))) {
          syncBuilder();
        }
        if (e.target && e.target.classList.contains("mp-stu-comp-inp")) {
          syncStudentTotals();
        }
      });

      syncBuilder();
      syncStudentTotals();
    })();
  </script>

<script id="mp-lec-drawer-js">
(function () {
  var hdr = document.querySelector("header.mp-header, .mp-top-bar");
  var existingToggles = hdr ? hdr.querySelectorAll(".mp-menu-toggle, .mp-lec-toggle") : [];
  if (hdr && existingToggles.length > 1) {
    for (var i = 1; i < existingToggles.length; i++) {
      existingToggles[i].remove();
    }
  }
  if (hdr && hdr.querySelectorAll(".mp-menu-toggle, .mp-lec-toggle").length === 0) {
    var btn = document.createElement("button");
    btn.type = "button";
    btn.id = "mpLecOpenBtn";
    btn.className = "mp-lec-toggle";
    btn.setAttribute("aria-label", "Open Menu");
    btn.innerHTML = "&#9776;";
    hdr.insertBefore(btn, hdr.firstChild);
  }
  var openBtn = document.querySelector("#mpLecOpenBtn, #lecMenuBtn, .mp-lec-toggle, .mp-menu-toggle");
  var closeBtn = document.querySelector("#mpLecClose, #lecDrawerClose");
  var drawer = document.querySelector("#mpLecDrawer, #lecDrawer");
  var backdrop = document.querySelector("#mpLecBackdrop, #lecDrawerBackdrop");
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
