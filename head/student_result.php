<?php
require_once __DIR__ . "/../config/auth_helper.php";
require_once __DIR__ . "/../db.php";
$user = require_role(["head", "department_head", "admin"], "../login.php");

if (!isset($_SESSION["user"]) || !is_array($_SESSION["user"])) {
    $_SESSION["user"] = $user;
}

$errors = [];
$success = "";

// Ensure grade column can hold grades like A+, B+
$colGrade = $conn->query("SHOW COLUMNS FROM registrations LIKE 'grade'");
if ($colGrade && ($gRow = $colGrade->fetch_assoc())) {
    $gType = strtolower((string)($gRow["Type"] ?? ""));
    if ($gType !== "" && strpos($gType, "varchar(10)") === false && strpos($gType, "varchar(20)") === false) {
        $conn->query("ALTER TABLE registrations MODIFY COLUMN grade VARCHAR(10) NULL");
    }
}

function head_res_compute_grade(float $score): string {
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

function head_res_sync_history(mysqli $conn, int $regId, ?array $breakdown = null): void {
    $resTbl = $conn->query("SHOW TABLES LIKE 'result_history'");
    if (!$resTbl || $resTbl->num_rows === 0) {
        return;
    }

    $resCols = $conn->query("SHOW COLUMNS FROM result_history");
    $cols = [];
    if ($resCols) {
        while ($c = $resCols->fetch_assoc()) {
            if (!empty($c["Field"])) {
                $cols[(string)$c["Field"]] = true;
            }
        }
    }
    if (empty($cols) || !isset($cols["registration_id"])) {
        return;
    }

    $bdJson = ($breakdown !== null) ? json_encode($breakdown, JSON_UNESCAPED_UNICODE) : null;

    if (isset($cols["breakdown_json"]) && $bdJson !== null) {
        $stChkH = $conn->prepare("SELECT id FROM result_history WHERE registration_id = ? ORDER BY id DESC LIMIT 1");
        if ($stChkH) {
            $stChkH->bind_param("i", $regId);
            $stChkH->execute();
            $resChkH = $stChkH->get_result();
            $hRow = $resChkH ? $resChkH->fetch_assoc() : null;
            $stChkH->close();

            if ($hRow) {
                $stUpH = $conn->prepare("
                    UPDATE result_history h
                    JOIN registrations r ON r.id = h.registration_id
                    SET h.score = r.score, h.grade = r.grade, h.breakdown_json = ?
                    WHERE h.registration_id = ?
                ");
                if ($stUpH) {
                    $stUpH->bind_param("si", $bdJson, $regId);
                    $stUpH->execute();
                    $stUpH->close();
                }
                return;
            }
        }
    }

    $map = [
        "registration_id" => "r.id",
        "student_id"      => "u.id",
        "student_id_no"   => "COALESCE(u.student_id_no, '')",
        "student_name"    => "COALESCE(u.full_name, '')",
        "course_id"       => "c.id",
        "course_code"     => "COALESCE(c.code, '')",
        "course_title"    => "COALESCE(c.title, '')",
        "lecturer_id"     => "c.lecturer_id",
        "lecturer_name"   => "COALESCE(l.full_name, '')",
        "department_id"   => "c.department_id",
        "department_name" => "COALESCE(d.name, '')",
        "year_level"      => "COALESCE(u.year_level, '')",
        "semester"        => "COALESCE(r.semester, c.semester, '')",
        "section"         => "COALESCE(u.section, '')",
        "score"           => "r.score",
        "grade"           => "r.grade",
    ];
    if (isset($cols["breakdown_json"]) && $bdJson !== null) {
        $map["breakdown_json"] = "?";
    }

    $insCols = [];
    $selExpr = [];
    foreach ($map as $col => $expr) {
        if (isset($cols[$col])) {
            $insCols[] = "`{$col}`";
            $selExpr[] = $expr;
        }
    }
    if (empty($insCols)) {
        return;
    }

    $sql = "
        INSERT INTO result_history (" . implode(", ", $insCols) . ")
        SELECT " . implode(", ", $selExpr) . "
        FROM registrations r
        JOIN users u ON u.id = r.student_id
        JOIN courses c ON c.id = r.course_id
        LEFT JOIN departments d ON d.id = c.department_id
        LEFT JOIN users l ON l.id = c.lecturer_id
        WHERE r.id = ?
          AND NOT EXISTS (SELECT 1 FROM result_history h WHERE h.registration_id = r.id)
    ";
    $st = $conn->prepare($sql);
    if ($st) {
        if (isset($cols["breakdown_json"]) && $bdJson !== null) {
            $st->bind_param("si", $bdJson, $regId);
        } else {
            $st->bind_param("i", $regId);
        }
        $st->execute();
        $st->close();
    }
}

function head_res_get_breakdown(mysqli $conn, int $regId, int $courseId, float $currentScore): array {
    $defaultStructure = [
        ["label" => "Mid Exam",   "max" => 20.0, "score" => null],
        ["label" => "Project",    "max" => 20.0, "score" => null],
        ["label" => "Attendance", "max" => 20.0, "score" => null],
        ["label" => "Final Exam", "max" => 40.0, "score" => null],
    ];

    $resTplTbl = $conn->query("SHOW TABLES LIKE 'grade_sheet_templates'");
    if ($resTplTbl && $resTplTbl->num_rows > 0 && $courseId > 0) {
        $stTpl = $conn->prepare("SELECT components_json FROM grade_sheet_templates WHERE course_id = ? ORDER BY id DESC LIMIT 1");
        if ($stTpl) {
            $stTpl->bind_param("i", $courseId);
            $stTpl->execute();
            $rTpl = $stTpl->get_result()->fetch_assoc();
            $stTpl->close();
            if ($rTpl && !empty($rTpl["components_json"])) {
                $decT = json_decode((string)$rTpl["components_json"], true);
                if (is_array($decT) && !empty($decT)) {
                    $defaultStructure = [];
                    foreach ($decT as $item) {
                        $defaultStructure[] = [
                            "label" => (string)($item["label"] ?? "Component"),
                            "max"   => (float)($item["max"] ?? 0),
                            "score" => null,
                        ];
                    }
                }
            }
        }
    }

    $resHistTbl = $conn->query("SHOW TABLES LIKE 'result_history'");
    if ($resHistTbl && $resHistTbl->num_rows > 0) {
        $colBd = $conn->query("SHOW COLUMNS FROM result_history LIKE 'breakdown_json'");
        if ($colBd && $colBd->num_rows > 0) {
            $stH = $conn->prepare("SELECT breakdown_json FROM result_history WHERE registration_id = ? ORDER BY id DESC LIMIT 1");
            if ($stH) {
                $stH->bind_param("i", $regId);
                $stH->execute();
                $rH = $stH->get_result()->fetch_assoc();
                $stH->close();
                if ($rH && !empty($rH["breakdown_json"])) {
                    $decH = json_decode((string)$rH["breakdown_json"], true);
                    if (is_array($decH) && !empty($decH)) {
                        $out = [];
                        foreach ($decH as $idx => $b) {
                            $fbMax = (float)($defaultStructure[$idx]["max"] ?? 25.0);
                            $out[] = [
                                "label" => (string)($b["label"] ?? ($defaultStructure[$idx]["label"] ?? ("Item " . ($idx + 1)))),
                                "max"   => isset($b["max"]) && is_numeric($b["max"]) ? (float)$b["max"] : $fbMax,
                                "score" => (isset($b["score"]) && $b["score"] !== null && $b["score"] !== "" && is_numeric($b["score"])) ? round((float)$b["score"], 2) : null,
                            ];
                        }
                        return $out;
                    }
                }
            }
        }
    }

    // Distribute current score across components if breakdown_json is not stored
    $sumMax = 0.0;
    foreach ($defaultStructure as $ds) {
        $sumMax += max(0.0, (float)$ds["max"]);
    }
    if ($sumMax <= 0) { $sumMax = 100.0; }

    $rem = max(0.0, min($sumMax, $currentScore));
    $out = [];
    $count = count($defaultStructure);
    foreach ($defaultStructure as $i => $ds) {
        $mx = max(0.0, (float)$ds["max"]);
        if ($i === $count - 1) {
            $sc = round($rem, 2);
        } else {
            $share = ($mx / $sumMax) * max(0.0, min(100.0, $currentScore));
            $sc = round(min($mx, $rem, $share), 2);
            $rem = max(0.0, round($rem - $sc, 2));
        }
        $out[] = [
            "label" => (string)$ds["label"],
            "max"   => $mx,
            "score" => $sc,
        ];
    }
    return $out;
}

$headDeptId = (int)($user["department_id"] ?? ($_SESSION["department_id"] ?? 0));
if ($headDeptId <= 0 && isset($user["id"])) {
    $stH = $conn->prepare("SELECT department_id FROM users WHERE id = ? LIMIT 1");
    if ($stH) {
        $hid = (int)$user["id"];
        $stH->bind_param("i", $hid);
        $stH->execute();
        $resH = $stH->get_result();
        $rH = $resH ? $resH->fetch_assoc() : null;
        if ($rH) { $headDeptId = (int)($rH["department_id"] ?? 0); }
        $stH->close();
    }
}

$headDeptName = "Assigned Department";
if ($headDeptId > 0) {
    $stDn = $conn->prepare("SELECT name FROM departments WHERE id = ? LIMIT 1");
    if ($stDn) {
        $stDn->bind_param("i", $headDeptId);
        $stDn->execute();
        $resDn = $stDn->get_result();
        $rDn = $resDn ? $resDn->fetch_assoc() : null;
        if ($rDn && !empty($rDn["name"])) { $headDeptName = (string)$rDn["name"]; }
        $stDn->close();
    }
}

$addCourseUrl = "cours.php";
if (file_exists(__DIR__ . "/cours.php")) {
    $addCourseUrl = "cours.php";
} elseif (file_exists(__DIR__ . "/courses.php")) {
    $addCourseUrl = "courses.php";
} elseif (file_exists(__DIR__ . "/add_course.php")) {
    $addCourseUrl = "add_course.php";
}
$studentsUrl = file_exists(__DIR__ . "/students.php") ? "students.php" : "dashboard.php";
$lecturersUrl = file_exists(__DIR__ . "/lecture.php") ? "lecture.php" : (file_exists(__DIR__ . "/lecturers.php") ? "lecturers.php" : "dashboard.php");

$editingRegId = (int)($_GET["edit_reg_id"] ?? ($_POST["edit_reg_id"] ?? 0));

// Save edited component breakdown (Mid, Project, Attendance, Final...) and APPROVE + LOCK right on this page
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["save_edited_breakdown"])) {
    $regId = (int)($_POST["reg_id"] ?? 0);
    $compLabels = $_POST["comp_label"] ?? [];
    $compMaxes  = $_POST["comp_max"] ?? [];
    $compScores = $_POST["comp_score"] ?? [];

    if ($regId > 0 && is_array($compScores)) {
        $isAlreadyApproved = false;
        $stChkLock = $conn->prepare("SELECT LOWER(TRIM(COALESCE(grade_status, ''))) AS gst, COALESCE(approved_by_head, 0) AS abh FROM registrations WHERE id = ? LIMIT 1");
        if ($stChkLock) {
            $stChkLock->bind_param("i", $regId);
            $stChkLock->execute();
            $rLock = $stChkLock->get_result()->fetch_assoc();
            if ($rLock && (($rLock["gst"] ?? "") === "approved" || (int)($rLock["abh"] ?? 0) === 1)) {
                $isAlreadyApproved = true;
            }
            $stChkLock->close();
        }

        if ($isAlreadyApproved) {
            $errors[] = "Result #{$regId} is already APPROVED and locked.";
        } else {
            $totalScore = 0.0;
            $breakdownList = [];
            foreach ($compScores as $idx => $scRaw) {
                $lbl = trim((string)($compLabels[$idx] ?? ("Component " . ((int)$idx + 1))));
                $mx  = isset($compMaxes[$idx]) && is_numeric($compMaxes[$idx]) ? max(0.0, (float)$compMaxes[$idx]) : 100.0;
                $scVal = ($scRaw !== "" && $scRaw !== null && is_numeric($scRaw))
                    ? round(max(0.0, min($mx > 0 ? $mx : 100.0, (float)$scRaw)), 2)
                    : 0.0;
                $totalScore += $scVal;
                $breakdownList[] = [
                    "label" => $lbl !== "" ? $lbl : ("Component " . ((int)$idx + 1)),
                    "max"   => $mx,
                    "score" => $scVal,
                ];
            }

            $finalScore = round(max(0.0, min(100.0, $totalScore)), 2);
            $newGrade   = head_res_compute_grade($finalScore);

            $stEd = $conn->prepare("UPDATE registrations SET score = ?, grade = ?, grade_status = 'approved', approved_by_head = 1, grade_locked = 1 WHERE id = ?");
            if ($stEd) {
                $stEd->bind_param("dsi", $finalScore, $newGrade, $regId);
                if ($stEd->execute()) {
                    head_res_sync_history($conn, $regId, $breakdownList);
                    $success = "Updated from breakdown (Total: {$finalScore} / Grade: {$newGrade}) and set to APPROVED (LOCKED).";
                    $editingRegId = 0;
                } else {
                    $errors[] = "Could not save edited result: " . $stEd->error;
                }
                $stEd->close();
            }
        }
    }
}

// Approve result directly -> sets APPROVED and LOCKED right on this page
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["approve_reg_id"])) {
    $regId = (int)$_POST["approve_reg_id"];
    if ($regId > 0) {
        $stUp = $conn->prepare("UPDATE registrations SET grade_status = 'approved', approved_by_head = 1, grade_locked = 1 WHERE id = ?");
        if ($stUp) {
            $stUp->bind_param("i", $regId);
            if ($stUp->execute()) {
                head_res_sync_history($conn, $regId);
                $success = "Result #{$regId} is now APPROVED and LOCKED.";
            } else {
                $errors[] = "Failed to approve result: " . $stUp->error;
            }
            $stUp->close();
        }
    }
}

$filterYear    = trim((string)($_GET["year_level"] ?? ""));
$filterSem     = trim((string)($_GET["semester"] ?? ""));
$filterSection = trim((string)($_GET["section"] ?? ""));
$filterStudent = trim((string)($_GET["student_q"] ?? ""));

$where  = ["(r.score IS NOT NULL OR (r.grade IS NOT NULL AND r.grade != ''))"];
$types  = "";
$params = [];

if ($headDeptId > 0) {
    $where[] = "c.department_id = ?";
    $types .= "i";
    $params[] = $headDeptId;
}
if ($filterYear !== "") {
    $where[] = "TRIM(COALESCE(u.year_level, '')) = ?";
    $types .= "s";
    $params[] = $filterYear;
}
if ($filterSem !== "") {
    $where[] = "TRIM(COALESCE(r.semester, u.semester, '')) = ?";
    $types .= "s";
    $params[] = $filterSem;
}
if ($filterSection !== "") {
    $where[] = "LOWER(TRIM(COALESCE(u.section, ''))) LIKE ?";
    $types .= "s";
    $params[] = "%" . strtolower($filterSection) . "%";
}
if ($filterStudent !== "") {
    $where[] = "(LOWER(TRIM(COALESCE(u.full_name, ''))) LIKE ? OR LOWER(TRIM(COALESCE(u.student_id_no, ''))) LIKE ?)";
    $types .= "ss";
    $likeQ = "%" . strtolower($filterStudent) . "%";
    $params[] = $likeQ;
    $params[] = $likeQ;
}

$sql = "
    SELECT r.id AS reg_id, r.course_id, r.score, r.grade, r.grade_status, r.grade_locked, r.approved_by_head,
           COALESCE(r.semester, u.semester, '-') AS semester,
           u.full_name AS student_name, u.student_id_no, u.year_level, u.section,
           c.code AS course_code, c.title AS course_title,
           COALESCE(d.name, ?) AS dept_name
    FROM registrations r
    JOIN users u ON u.id = r.student_id
    JOIN courses c ON c.id = r.course_id
    LEFT JOIN departments d ON d.id = c.department_id
    WHERE " . implode(" AND ", $where) . "
    ORDER BY r.id DESC
";

$submissions = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    $bindTypes = "s" . $types;
    $bindVals  = array_merge([$headDeptName], $params);
    $stmt->bind_param($bindTypes, ...$bindVals);
    $stmt->execute();
    $resSub = $stmt->get_result();
    if ($resSub) {
        while ($row = $resSub->fetch_assoc()) {
            $submissions[] = $row;
        }
    }
    $stmt->close();
}

$editingSubmission = null;
$editingBreakdown  = [];
if ($editingRegId > 0) {
    foreach ($submissions as $subItem) {
        if ((int)$subItem["reg_id"] === $editingRegId) {
            $isAppEdit = (strtolower(trim((string)($subItem["grade_status"] ?? ""))) === "approved") || ((int)($subItem["approved_by_head"] ?? 0) === 1);
            if ($isAppEdit) {
                $errors[] = "Result #{$editingRegId} is already APPROVED and locked.";
                $editingRegId = 0;
            } else {
                $editingSubmission = $subItem;
                $editingBreakdown  = head_res_get_breakdown(
                    $conn,
                    (int)$subItem["reg_id"],
                    (int)($subItem["course_id"] ?? 0),
                    (float)($subItem["score"] ?? 0)
                );
            }
            break;
        }
    }
}

$headName  = (string)($user["full_name"] ?? "Head");
$avatarUrl = user_avatar_url($user["profile_photo"] ?? "", "../");
$initial   = strtoupper(substr($headName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Result — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    :root {
      --mp-head-bg: linear-gradient(135deg, #d1fae5 0%, #fef3c7 50%, #e0e7ff 100%);
      --mp-head-card: #ffffff;
      --mp-head-ink: #0f172a;
      --mp-head-border: #cbd5e1;
    }
    html, body {
      max-width: 100%;
      overflow-x: hidden;
      min-height: 100vh;
      background: var(--mp-head-bg) fixed !important;
      background-color: #e2e8f0 !important;
      color: var(--mp-head-ink);
      margin: 0;
    }
    main.mp-container {
      background: transparent !important;
      box-sizing: border-box;
      width: 100%;
    }
    .mp-top-bar {
      background: linear-gradient(135deg, #065f46 0%, #1d4ed8 100%) !important;
      background-color: #047857 !important;
      color: #ffffff;
      padding: 12px 18px;
      display: grid;
      grid-template-columns: auto 1fr auto;
      align-items: center;
      gap: 12px;
      box-shadow: 0 4px 16px rgba(15, 23, 42, 0.22);
      position: sticky;
      top: 0;
      z-index: 90;
      width: 100%;
      box-sizing: border-box;
    }
    .mp-menu-toggle {
      background: rgba(255, 255, 255, 0.16);
      color: #ffffff;
      border: 1px solid rgba(255, 255, 255, 0.35);
      border-radius: 10px;
      width: 42px;
      height: 40px;
      font-size: 20px;
      font-weight: 800;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }
    .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.26); }
    .mp-center-brand {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
    }
    .mp-center-logo {
      width: 48px;
      height: 48px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #ffffff;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
      margin-bottom: 3px;
    }
    .mp-center-title { margin: 0; font-size: 16px; font-weight: 800; }
    .mp-center-sub { font-size: 11px; color: #e0e7ff; }
    .mp-top-right { display: flex; align-items: center; gap: 8px; }
    .mp-drawer-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.55);
      z-index: 120;
    }
    .mp-drawer-backdrop.open { display: block; }
    .mp-drawer {
      position: fixed;
      top: 0;
      left: -300px;
      width: 280px;
      max-width: 85vw;
      height: 100vh;
      background: linear-gradient(180deg, #065f46 0%, #1e3a8a 100%);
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
    .mp-drawer.open { left: 0; }
    .mp-drawer-top { display: flex; justify-content: flex-end; }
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
    .mp-drawer-profile {
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      padding-bottom: 12px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.18);
    }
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
    .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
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
      background: rgba(255, 255, 255, 0.1);
      border: 1px solid rgba(255, 255, 255, 0.16);
    }
    .mp-drawer-link.active,
    .mp-drawer-link:hover {
      background: #ffffff;
      color: #065f46;
    }
    section.mp-card {
      background: var(--mp-head-card) !important;
      border-color: var(--mp-head-border) !important;
      box-shadow: 0 8px 22px rgba(15, 23, 42, 0.12) !important;
      box-sizing: border-box;
      border-top: 4px solid #2563eb !important;
    }
    .mp-banner-color {
      background: linear-gradient(135deg, #1d4ed8 0%, #059669 55%, #d97706 100%);
      color: #ffffff;
      border-radius: 14px;
      padding: 14px 16px;
      margin-bottom: 14px;
      box-shadow: 0 8px 20px rgba(15, 23, 42, 0.16);
    }
    .mp-badge-approved {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      background: #dcfce7;
      color: #166534;
      border: 1px solid #86efac;
    }
    .mp-badge-pending {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #fcd34d;
    }
    .mp-score-pill {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 8px;
      font-weight: 800;
      background: #eef2ff;
      color: #3730a3;
      border: 1px solid #c7d2fe;
    }
    .mp-locked-pill {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
    }
    .mp-btn-approve {
      background: linear-gradient(135deg, #059669 0%, #047857 100%) !important;
      color: #ffffff !important;
      border: none !important;
    }
    .mp-btn-update {
      background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%) !important;
      color: #ffffff !important;
      border: none !important;
    }
    .mp-edit-form-v {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-edit-comp-card {
      padding: 12px;
      border-radius: 12px;
      border: 1px solid #cbd5e1;
      border-left: 5px solid #2563eb;
      background: linear-gradient(180deg, #eff6ff 0%, #ffffff 45%);
      display: flex;
      flex-direction: column;
      gap: 6px;
    }
    .mp-edit-comp-card:nth-child(3n+2) {
      border-left-color: #059669;
      background: linear-gradient(180deg, #f0fdf4 0%, #ffffff 45%);
    }
    .mp-edit-comp-card:nth-child(3n) {
      border-left-color: #d97706;
      background: linear-gradient(180deg, #fffbeb 0%, #ffffff 45%);
    }
    .mp-edit-summary-bar {
      padding: 12px 14px;
      border-radius: 12px;
      background: linear-gradient(135deg, #065f46 0%, #1d4ed8 100%);
      color: #ffffff;
      display: flex;
      flex-direction: column;
      gap: 4px;
      font-weight: 800;
    }
    .mp-mobile-results {
      display: none;
    }

    @media (max-width: 768px) {
      main.mp-container {
        padding: 12px 10px !important;
      }
      section.mp-card {
        padding: 14px 12px !important;
        border-radius: 14px !important;
      }
      .mp-filter-form {
        display: flex !important;
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 10px !important;
      }
      .mp-filter-form > div,
      .mp-filter-form .mp-input,
      .mp-filter-form select,
      .mp-filter-form input,
      .mp-filter-form button,
      .mp-filter-form a.mp-btn {
        width: 100% !important;
        max-width: 100% !important;
        box-sizing: border-box !important;
      }
      .mp-desktop-table-wrap {
        display: none !important;
      }
      .mp-mobile-results {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
      }
      .mp-res-card {
        background: #ffffff;
        border-radius: 14px;
        padding: 14px;
        border: 1px solid #cbd5e1;
        box-shadow: 0 6px 16px rgba(15, 23, 42, 0.1);
        display: flex;
        flex-direction: column;
        gap: 8px;
      }
      .mp-res-card.is-approved {
        border-left: 6px solid #059669;
        background: linear-gradient(180deg, #f0fdf4 0%, #ffffff 35%);
      }
      .mp-res-card.is-pending {
        border-left: 6px solid #d97706;
        background: linear-gradient(180deg, #fffbeb 0%, #ffffff 35%);
      }
      .mp-res-head {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 8px;
      }
      .mp-res-meta {
        font-size: 13px;
        color: #334155;
        line-height: 1.45;
      }
      .mp-res-actions-v {
        display: flex;
        flex-direction: column;
        gap: 8px;
        margin-top: 4px;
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
  <div class="mp-drawer-backdrop" id="headDrawerBackdrop"></div>

  <aside class="mp-drawer" id="headDrawer" aria-label="Department Head Navigation Menu">
    <div class="mp-drawer-top">
      <button type="button" class="mp-drawer-close" id="headDrawerClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-drawer-profile">
      <?php if ($avatarUrl !== ""): ?>
        <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-drawer-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-drawer-avatar"><?= e($initial) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($headName) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Department Head — <?= e($headDeptName) ?></div>
    </div>
    <nav class="mp-drawer-nav">
      <a href="dashboard.php" class="mp-drawer-link"><span>1. Dashboard</span><span>&rsaquo;</span></a>
      <a href="<?= e($addCourseUrl) ?>" class="mp-drawer-link"><span>2. Add Course</span><span>&rsaquo;</span></a>
      <a href="<?= e($lecturersUrl) ?>" class="mp-drawer-link"><span>3. Lecturers</span><span>&rsaquo;</span></a>
      <a href="<?= e($studentsUrl) ?>" class="mp-drawer-link"><span>4. Total Students</span><span>&rsaquo;</span></a>
      <a href="student_result.php" class="mp-drawer-link active"><span>5. Student Result</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-top-bar">
    <button type="button" class="mp-menu-toggle" id="headMenuBtn" aria-label="Open Menu">&#9776;</button>
    <div class="mp-center-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-center-logo" onerror="this.style.display='none'">
      <h1 class="mp-center-title">Motta Polytechnic College</h1>
      <div class="mp-center-sub">Student Result — <?= e($headDeptName) ?></div>
    </div>
    <div class="mp-top-right">
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <main class="mp-container">
    <div class="mp-banner-color">
      <div style="font-size:16px;font-weight:800;">Student Result Management</div>
      <div style="font-size:12px;opacity:0.95;margin-top:2px;">Click Edit to open the breakdown form (Mid, Project, Attendance, Final), adjust scores, then approve &amp; lock</div>
    </div>

    <?php if (!empty($errors)): ?>
      <div class="mp-alert-err">
        <?php foreach ($errors as $eMsg): ?><div><?= e($eMsg) ?></div><?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($success !== ""): ?>
      <div class="mp-alert-ok"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($editingSubmission): ?>
      <section class="mp-card" id="edit-breakdown-form" style="border-top-color:#2563eb !important;">
        <h2 style="margin-top:0;color:#1e3a8a;">Edit Assessment Form — <?= e($editingSubmission["student_name"]) ?></h2>
        <div style="font-size:13px;color:#334155;margin-bottom:10px;">
          <strong>Course:</strong> <?= e($editingSubmission["course_code"]) ?> — <?= e($editingSubmission["course_title"]) ?>
          &bull; <strong>Year/Sem/Sec:</strong> <?= e((string)($editingSubmission["year_level"] ?: "-")) ?> / <?= e((string)($editingSubmission["semester"] ?: "-")) ?> / <?= e((string)($editingSubmission["section"] ?: "-")) ?>
        </div>

        <form method="POST" action="student_result.php" class="mp-edit-form-v" id="breakdownEditForm">
          <input type="hidden" name="save_edited_breakdown" value="1">
          <input type="hidden" name="reg_id" value="<?= (int)$editingSubmission["reg_id"] ?>">

          <?php foreach ($editingBreakdown as $idx => $bItem): ?>
            <?php
              $bLbl = (string)($bItem["label"] ?? ("Component " . ($idx + 1)));
              $bMax = (float)($bItem["max"] ?? 25);
              $bSc  = ($bItem["score"] !== null && $bItem["score"] !== "") ? (string)$bItem["score"] : "";
            ?>
            <div class="mp-edit-comp-card">
              <label style="font-weight:800;font-size:13px;color:#0f172a;">
                <?= e($bLbl) ?> (Max: <?= e((string)$bMax) ?>)
              </label>
              <input type="hidden" name="comp_label[<?= (int)$idx ?>]" value="<?= e($bLbl) ?>">
              <input type="hidden" name="comp_max[<?= (int)$idx ?>]" value="<?= e((string)$bMax) ?>">
              <input
                type="number"
                step="0.01"
                min="0"
                max="<?= e((string)$bMax) ?>"
                name="comp_score[<?= (int)$idx ?>]"
                class="mp-input mp-bd-score-inp"
                data-max="<?= e((string)$bMax) ?>"
                value="<?= e($bSc) ?>"
                placeholder="Enter <?= e($bLbl) ?> score (0 - <?= e((string)$bMax) ?>)"
                style="width:100%;box-sizing:border-box;"
              >
            </div>
          <?php endforeach; ?>

          <div class="mp-edit-summary-bar">
            <div style="display:flex;justify-content:space-between;align-items:center;">
              <span>Total Score (/ 100):</span>
              <span id="bdTotalVal">0.00</span>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;">
              <span>Calculated Grade:</span>
              <span id="bdGradeVal">F</span>
            </div>
          </div>

          <button type="submit" class="mp-btn mp-btn-approve" style="width:100%;">Save &amp; Approve (Lock Result)</button>
          <a href="student_result.php" class="mp-btn" style="text-align:center;width:100%;box-sizing:border-box;">Cancel</a>
        </form>
      </section>
    <?php endif; ?>

    <section class="mp-card" style="border-top-color:#059669 !important;">
      <h2 style="margin-top:0;color:#065f46;">Filter Student Results</h2>
      <form method="GET" action="student_result.php" class="mp-filter-form" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
        <div>
          <label style="display:block;font-weight:600;margin-bottom:4px;">Student Name / ID</label>
          <input type="text" name="student_q" class="mp-input" value="<?= e($filterStudent) ?>" placeholder="Search student...">
        </div>
        <div>
          <label style="display:block;font-weight:600;margin-bottom:4px;">Year Level</label>
          <select name="year_level" class="mp-input">
            <option value="">All Years (1st–4th)</option>
            <?php foreach (["1st Year", "2nd Year", "3rd Year", "4th Year"] as $yrOpt): ?>
              <option value="<?= e($yrOpt) ?>" <?= $filterYear === $yrOpt ? "selected" : "" ?>><?= e($yrOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label style="display:block;font-weight:600;margin-bottom:4px;">Semester</label>
          <select name="semester" class="mp-input">
            <option value="">All Semesters</option>
            <?php foreach (["1st Semester", "2nd Semester"] as $smOpt): ?>
              <option value="<?= e($smOpt) ?>" <?= $filterSem === $smOpt ? "selected" : "" ?>><?= e($smOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label style="display:block;font-weight:600;margin-bottom:4px;">Section</label>
          <input type="text" name="section" class="mp-input" value="<?= e($filterSection) ?>" placeholder="e.g. Section 1">
        </div>
        <button type="submit" class="mp-btn mp-btn-update">Filter</button>
        <a href="student_result.php" class="mp-btn" style="text-align:center;">Reset</a>
      </form>
    </section>

    <section class="mp-card" style="border-top-color:#d97706 !important;">
      <h3 style="margin-top:0;color:#1e3a8a;">Student Results (<?= count($submissions) ?>)</h3>

      <div class="mp-desktop-table-wrap" style="width:100%;overflow-x:auto;">
        <table class="mp-table">
          <thead>
            <tr>
              <th>Student</th>
              <th>Department</th>
              <th>Year / Sem / Sec</th>
              <th>Course</th>
              <th>Score / Grade</th>
              <th>Status</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($submissions)): ?>
              <tr><td colspan="7" style="text-align:center;color:#64748b;">No student results match your filter.</td></tr>
            <?php else: ?>
              <?php foreach ($submissions as $s): ?>
                <?php
                  $isApp = (strtolower(trim((string)($s["grade_status"] ?? ""))) === "approved") || ((int)($s["approved_by_head"] ?? 0) === 1);
                  $rid = (int)$s["reg_id"];
                ?>
                <tr>
                  <td>
                    <strong><?= e($s["student_name"]) ?></strong>
                    <?php if (!empty($s["student_id_no"])): ?>
                      <div style="font-size:12px;color:#64748b;"><?= e($s["student_id_no"]) ?></div>
                    <?php endif; ?>
                  </td>
                  <td><?= e($s["dept_name"] ?: "—") ?></td>
                  <td><?= e((string)($s["year_level"] ?: "-")) ?> / <?= e((string)($s["semester"] ?: "-")) ?> / <?= e((string)($s["section"] ?: "-")) ?></td>
                  <td><?= e($s["course_code"]) ?> — <?= e($s["course_title"]) ?></td>
                  <td><span class="mp-score-pill"><?= e((string)($s["score"] ?? "—")) ?> / <?= e((string)($s["grade"] ?? "—")) ?></span></td>
                  <td>
                    <span class="<?= $isApp ? "mp-badge-approved" : "mp-badge-pending" ?>">
                      <?= e($isApp ? "APPROVED" : strtoupper((string)($s["grade_status"] ?? "submitted"))) ?>
                    </span>
                  </td>
                  <td>
                    <?php if ($isApp): ?>
                      <span class="mp-locked-pill">LOCKED</span>
                    <?php else: ?>
                      <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                        <a href="student_result.php?edit_reg_id=<?= $rid ?>#edit-breakdown-form" class="mp-btn mp-btn-update" style="text-decoration:none;">Edit</a>
                        <form method="POST" action="student_result.php" style="display:inline;">
                          <input type="hidden" name="approve_reg_id" value="<?= $rid ?>">
                          <button type="submit" class="mp-btn mp-btn-approve">Approve</button>
                        </form>
                      </div>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div class="mp-mobile-results">
        <?php if (empty($submissions)): ?>
          <div style="text-align:center;color:#64748b;padding:12px;">No student results match your filter.</div>
        <?php else: ?>
          <?php foreach ($submissions as $s): ?>
            <?php
              $isApp = (strtolower(trim((string)($s["grade_status"] ?? ""))) === "approved") || ((int)($s["approved_by_head"] ?? 0) === 1);
              $rid = (int)$s["reg_id"];
            ?>
            <div class="mp-res-card <?= $isApp ? "is-approved" : "is-pending" ?>">
              <div class="mp-res-head">
                <div>
                  <div style="font-weight:800;font-size:15px;"><?= e($s["student_name"]) ?></div>
                  <?php if (!empty($s["student_id_no"])): ?>
                    <div style="font-size:12px;color:#64748b;"><?= e($s["student_id_no"]) ?></div>
                  <?php endif; ?>
                </div>
                <span class="<?= $isApp ? "mp-badge-approved" : "mp-badge-pending" ?>">
                  <?= e($isApp ? "APPROVED" : strtoupper((string)($s["grade_status"] ?? "submitted"))) ?>
                </span>
              </div>

              <div class="mp-res-meta">
                <div><strong>Department:</strong> <?= e($s["dept_name"] ?: "—") ?></div>
                <div><strong>Year / Sem / Sec:</strong> <?= e((string)($s["year_level"] ?: "-")) ?> / <?= e((string)($s["semester"] ?: "-")) ?> / <?= e((string)($s["section"] ?: "-")) ?></div>
                <div><strong>Course:</strong> <?= e($s["course_code"]) ?> — <?= e($s["course_title"]) ?></div>
              </div>

              <div>
                <span class="mp-score-pill">Result: <?= e((string)($s["score"] ?? "—")) ?> / <?= e((string)($s["grade"] ?? "—")) ?></span>
              </div>

              <div class="mp-res-actions-v">
                <?php if ($isApp): ?>
                  <div><span class="mp-locked-pill">LOCKED</span></div>
                <?php else: ?>
                  <a href="student_result.php?edit_reg_id=<?= $rid ?>#edit-breakdown-form" class="mp-btn mp-btn-update" style="text-align:center;text-decoration:none;width:100%;box-sizing:border-box;">Edit</a>
                  <form method="POST" action="student_result.php">
                    <input type="hidden" name="approve_reg_id" value="<?= $rid ?>">
                    <button type="submit" class="mp-btn mp-btn-approve" style="width:100%;">Approve</button>
                  </form>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const openBtn = document.getElementById("headMenuBtn");
      const closeBtn = document.getElementById("headDrawerClose");
      const drawer = document.getElementById("headDrawer");
      const backdrop = document.getElementById("headDrawerBackdrop");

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

      function gradeFromScore(sc) {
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

      const editForm = document.getElementById("breakdownEditForm");
      const totValEl = document.getElementById("bdTotalVal");
      const grdValEl = document.getElementById("bdGradeVal");

      function recalcBreakdown() {
        if (!editForm) return;
        let sum = 0;
        editForm.querySelectorAll(".mp-bd-score-inp").forEach(function (inp) {
          const mx = parseFloat(inp.getAttribute("data-max")) || 100;
          const raw = inp.value.trim();
          if (raw !== "" && !isNaN(raw)) {
            sum += Math.max(0, Math.min(mx, parseFloat(raw)));
          }
        });
        const clamped = Math.max(0, Math.min(100, sum));
        if (totValEl) totValEl.textContent = clamped.toFixed(2);
        if (grdValEl) grdValEl.textContent = gradeFromScore(clamped);
      }

      if (editForm) {
        editForm.addEventListener("input", recalcBreakdown);
        recalcBreakdown();
      }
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
