<?php
require_once __DIR__ . '/../config/auth_helper.php';
require_once __DIR__ . '/../db.php';
$user = require_role('student', '../login.php');

$studentId = (int)($user['id'] ?? 0);
$stuDeptId = (int)($user['department_id'] ?? 0);
$stuYear   = trim((string)($user['year_level'] ?? ''));
$stuSem    = trim((string)($user['semester'] ?? ''));

$stU = $conn->prepare("
    SELECT id, department_id, year_level, semester, full_name, profile_photo
    FROM users
    WHERE id = ?
    LIMIT 1
");
if ($stU) {
    $stU->bind_param('i', $studentId);
    $stU->execute();
    $resU = $stU->get_result();
    if ($resU && ($rU = $resU->fetch_assoc())) {
        if ($stuDeptId <= 0) $stuDeptId = (int)($rU['department_id'] ?? 0);
        if ($stuYear === '')  $stuYear   = trim((string)($rU['year_level'] ?? ''));
        if ($stuSem === '')   $stuSem    = trim((string)($rU['semester'] ?? ''));
        $user = array_merge($user, $rU);
    }
    $stU->close();
}

$allowedYears = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
$allowedSems  = ['1st Semester', '2nd Semester'];

$selectedYear = in_array($stuYear, $allowedYears, true) ? $stuYear : '1st Year';
if (isset($_POST['year_level']) && in_array(trim((string)$_POST['year_level']), $allowedYears, true)) {
    $selectedYear = trim((string)$_POST['year_level']);
} elseif (isset($_GET['year_level']) && in_array(trim((string)$_GET['year_level']), $allowedYears, true)) {
    $selectedYear = trim((string)$_GET['year_level']);
}

$effSemScope = in_array($stuSem, $allowedSems, true) ? $stuSem : '1st Semester';
if (isset($_POST['semester']) && in_array(trim((string)$_POST['semester']), $allowedSems, true) && $stuSem === '') {
    $effSemScope = trim((string)$_POST['semester']);
} elseif (isset($_GET['semester']) && in_array(trim((string)$_GET['semester']), $allowedSems, true) && $stuSem === '') {
    $effSemScope = trim((string)$_GET['semester']);
}

// Check if registrations table has academic_year column
$hasAcadYearCol = false;
$resColChk = $conn->query("SHOW COLUMNS FROM registrations LIKE 'academic_year'");
if ($resColChk && $resColChk->num_rows > 0) {
    $hasAcadYearCol = true;
}

$msg = '';
$err = '';

function stu_course_matches_scope(array $courseRow, int $stuDeptId, string $chosenYear, string $chosenSem): bool {
    $cDept = (int)($courseRow['department_id'] ?? 0);
    $cYear = trim((string)($courseRow['year_level'] ?? ''));
    $cSem  = trim((string)($courseRow['semester'] ?? ''));

    if ($stuDeptId > 0 && $cDept !== $stuDeptId) {
        return false;
    }
    if ($chosenYear !== '' && $cYear !== '' && $cYear !== $chosenYear) {
        return false;
    }
    if ($chosenSem !== '' && $cSem !== '' && $cSem !== $chosenSem) {
        return false;
    }
    return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'enroll_course') {
        $courseId = (int)($_POST['course_id'] ?? 0);
        $chosenYr = trim((string)($_POST['year_level'] ?? $selectedYear));
        $chosenSm = ($stuSem !== '' ? $stuSem : trim((string)($_POST['semester'] ?? $effSemScope)));

        if ($courseId <= 0) {
            $err = 'Please select a valid course to register.';
        } elseif (!in_array($chosenYr, $allowedYears, true)) {
            $err = 'Invalid year selected.';
        } elseif (!in_array($chosenSm, $allowedSems, true)) {
            $err = 'Invalid semester selected.';
        } else {
            $stChkC = $conn->prepare("
                SELECT id, code, title, department_id, year_level, semester
                FROM courses
                WHERE id = ?
                LIMIT 1
            ");
            $courseRow = null;
            if ($stChkC) {
                $stChkC->bind_param('i', $courseId);
                $stChkC->execute();
                $resC = $stChkC->get_result();
                $courseRow = $resC ? $resC->fetch_assoc() : null;
                $stChkC->close();
            }

            if (!$courseRow) {
                $err = 'Selected course does not exist.';
            } elseif (!stu_course_matches_scope($courseRow, $stuDeptId, $chosenYr, $chosenSm)) {
                $err = "You can only register courses matching your department, {$chosenYr}, and {$chosenSm}.";
            } else {
                $stDup = $conn->prepare("
                    SELECT id, status FROM registrations
                    WHERE student_id = ? AND course_id = ?
                    LIMIT 1
                ");
                $dupRow = null;
                if ($stDup) {
                    $stDup->bind_param('ii', $studentId, $courseId);
                    $stDup->execute();
                    $resDup = $stDup->get_result();
                    $dupRow = $resDup ? $resDup->fetch_assoc() : null;
                    $stDup->close();
                }

                if ($dupRow) {
                    $dupSt = strtolower((string)($dupRow['status'] ?? 'pending')) === 'approved'
                        ? 'registered'
                        : (string)($dupRow['status'] ?? 'pending');
                    $err = "You already registered for {$courseRow['code']} — duplicate registration is not allowed (status: {$dupSt}).";
                } else {
                    if ($hasAcadYearCol) {
                        $stIns = $conn->prepare("
                            INSERT INTO registrations (student_id, course_id, academic_year, semester, status)
                            VALUES (?, ?, '', ?, 'pending')
                        ");
                        if ($stIns) {
                            $stIns->bind_param('iis', $studentId, $courseId, $chosenSm);
                        }
                    } else {
                        $stIns = $conn->prepare("
                            INSERT INTO registrations (student_id, course_id, semester, status)
                            VALUES (?, ?, ?, 'pending')
                        ");
                        if ($stIns) {
                            $stIns->bind_param('iis', $studentId, $courseId, $chosenSm);
                        }
                    }

                    if (isset($stIns) && $stIns) {
                        try {
                            if ($stIns->execute()) {
                                $msg = "Registration submitted for {$courseRow['code']} - {$courseRow['title']} ({$chosenYr} • {$chosenSm}).";
                            } else {
                                $err = 'Could not submit registration: ' . $stIns->error;
                            }
                        } catch (mysqli_sql_exception $ex) {
                            $err = 'Database error: ' . $ex->getMessage();
                        }
                        $stIns->close();
                    }
                }
            }
        }
    } elseif ($action === 'enroll_all_courses') {
        $chosenYr = trim((string)($_POST['year_level'] ?? $selectedYear));
        $chosenSm = ($stuSem !== '' ? $stuSem : trim((string)($_POST['semester'] ?? $effSemScope)));

        if (!in_array($chosenYr, $allowedYears, true)) {
            $err = 'Invalid year selected.';
        } elseif (!in_array($chosenSm, $allowedSems, true)) {
            $err = 'Invalid semester selected.';
        } else {
            $whereAll = [];
            $typesAll = '';
            $paramsAll = [];

            if ($stuDeptId > 0) {
                $whereAll[] = "c.department_id = ?";
                $typesAll .= 'i';
                $paramsAll[] = $stuDeptId;
            }
            $whereAll[] = "TRIM(COALESCE(c.year_level, '')) = ?";
            $typesAll .= 's';
            $paramsAll[] = $chosenYr;

            $whereAll[] = "TRIM(COALESCE(c.semester, '')) = ?";
            $typesAll .= 's';
            $paramsAll[] = $chosenSm;

            $sqlAll = "
                SELECT c.id
                FROM courses c
                WHERE " . implode(" AND ", $whereAll) . "
                  AND NOT EXISTS (
                      SELECT 1 FROM registrations r
                      WHERE r.student_id = ? AND r.course_id = c.id
                  )
                ORDER BY c.code ASC
            ";
            $typesAll .= 'i';
            $paramsAll[] = $studentId;

            $toEnroll = [];
            $stAll = $conn->prepare($sqlAll);
            if ($stAll) {
                $stAll->bind_param($typesAll, ...$paramsAll);
                $stAll->execute();
                $resAll = $stAll->get_result();
                if ($resAll) {
                    while ($rowA = $resAll->fetch_assoc()) {
                        $toEnroll[] = (int)$rowA['id'];
                    }
                }
                $stAll->close();
            }

            if (empty($toEnroll)) {
                $err = "All available courses for {$chosenYr} • {$chosenSm} are already registered.";
            } else {
                $conn->begin_transaction();
                try {
                    if ($hasAcadYearCol) {
                        $stInsAll = $conn->prepare("
                            INSERT INTO registrations (student_id, course_id, academic_year, semester, status)
                            VALUES (?, ?, '', ?, 'pending')
                        ");
                    } else {
                        $stInsAll = $conn->prepare("
                            INSERT INTO registrations (student_id, course_id, semester, status)
                            VALUES (?, ?, ?, 'pending')
                        ");
                    }
                    if (!$stInsAll) {
                        throw new Exception('Failed to prepare bulk registration: ' . $conn->error);
                    }
                    $addedCnt = 0;
                    foreach ($toEnroll as $cid) {
                        $stInsAll->bind_param('iis', $studentId, $cid, $chosenSm);
                        $stInsAll->execute();
                        if ($stInsAll->affected_rows > 0) {
                            $addedCnt++;
                        }
                    }
                    $stInsAll->close();
                    $conn->commit();
                    $msg = "Successfully registered {$addedCnt} course(s) at once for {$chosenYr} • {$chosenSm}.";
                } catch (Throwable $ex) {
                    $conn->rollback();
                    $err = 'Bulk registration failed: ' . $ex->getMessage();
                }
            }
        }
    } elseif ($action === 'edit_registration') {
        $regId    = (int)($_POST['registration_id'] ?? 0);
        $semester = trim((string)($_POST['semester'] ?? $effSemScope));

        if ($regId <= 0) {
            $err = 'Invalid registration selected for editing.';
        } elseif (!in_array($semester, $allowedSems, true)) {
            $err = 'Invalid semester selected.';
        } elseif ($stuSem !== '' && $semester !== $stuSem) {
            $err = "You can only set your course registration to your assigned semester ({$stuSem}).";
        } else {
            $stUpdR = $conn->prepare("
                UPDATE registrations r
                JOIN courses c ON c.id = r.course_id
                SET r.semester = ?
                WHERE r.id = ? AND r.student_id = ?
                  " . ($stuDeptId > 0 ? " AND c.department_id = ?" : "") . "
            ");
            if ($stUpdR) {
                if ($stuDeptId > 0) {
                    $stUpdR->bind_param('siii', $semester, $regId, $studentId, $stuDeptId);
                } else {
                    $stUpdR->bind_param('sii', $semester, $regId, $studentId);
                }
                if ($stUpdR->execute() && $stUpdR->affected_rows > 0) {
                    $msg = "Updated registration semester to {$semester}.";
                } elseif ($stUpdR->errno === 0) {
                    $msg = 'Registration semester is already set to ' . $semester . '.';
                } else {
                    $err = 'Could not update registration: ' . $stUpdR->error;
                }
                $stUpdR->close();
            }
        }
    } elseif ($action === 'cancel_pending') {
        $regId = (int)($_POST['registration_id'] ?? 0);
        if ($regId <= 0) {
            $err = 'Invalid registration ID.';
        } else {
            $stDel = $conn->prepare("
                DELETE r FROM registrations r
                JOIN courses c ON c.id = r.course_id
                WHERE r.id = ? AND r.student_id = ? AND r.status = 'pending'
                  " . ($stuDeptId > 0 ? " AND c.department_id = ?" : "") . "
            ");
            if ($stDel) {
                if ($stuDeptId > 0) {
                    $stDel->bind_param('iii', $regId, $studentId, $stuDeptId);
                } else {
                    $stDel->bind_param('ii', $regId, $studentId);
                }
                if ($stDel->execute() && $stDel->affected_rows > 0) {
                    $msg = 'Pending course registration removed.';
                } else {
                    $err = 'Only pending registrations belonging to your current department can be cancelled.';
                }
                $stDel->close();
            }
        }
    }
}

// Filter available courses to student's Department, selected Year (scroll/select), and student's Semester
$availableCourses = [];
$whereParts = [];
$types = '';
$params = [];

if ($stuDeptId > 0) {
    $whereParts[] = "c.department_id = ?";
    $types .= 'i';
    $params[] = $stuDeptId;
}
if ($selectedYear !== '') {
    $whereParts[] = "TRIM(COALESCE(c.year_level, '')) = ?";
    $types .= 's';
    $params[] = $selectedYear;
}
if ($effSemScope !== '') {
    $whereParts[] = "TRIM(COALESCE(c.semester, '')) = ?";
    $types .= 's';
    $params[] = $effSemScope;
}

$sqlCourses = "
    SELECT c.*, d.name AS dept_name, u.full_name AS lecturer_name,
           r.id AS existing_reg_id, r.status AS existing_reg_status
    FROM courses c
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN users u ON u.id = c.lecturer_id
    LEFT JOIN registrations r ON r.course_id = c.id AND r.student_id = ?
" . (!empty($whereParts) ? (" WHERE " . implode(" AND ", $whereParts)) : "") . "
    ORDER BY c.code ASC
";

array_unshift($params, $studentId);
$types = 'i' . $types;

$unregisteredCount = 0;
$stCourses = $conn->prepare($sqlCourses);
if ($stCourses) {
    $stCourses->bind_param($types, ...$params);
    $stCourses->execute();
    $resCourses = $stCourses->get_result();
    if ($resCourses) {
        while ($rowC = $resCourses->fetch_assoc()) {
            $availableCourses[] = $rowC;
            if (empty($rowC['existing_reg_id'])) {
                $unregisteredCount++;
            }
        }
    }
    $stCourses->close();
}

// Student's current registrations strictly scoped to current department & selected year/semester
$myRegs = [];
$totalCreditsApproved = 0;
$myWhere = ["r.student_id = ?"];
$myTypes = "i";
$myParams = [$studentId];

if ($stuDeptId > 0) {
    $myWhere[] = "c.department_id = ?";
    $myTypes .= "i";
    $myParams[] = $stuDeptId;
}
if ($selectedYear !== '') {
    $myWhere[] = "TRIM(COALESCE(c.year_level, '')) = ?";
    $myTypes .= "s";
    $myParams[] = $selectedYear;
}
if ($effSemScope !== '') {
    $myWhere[] = "TRIM(COALESCE(r.semester, c.semester, '')) = ?";
    $myTypes .= "s";
    $myParams[] = $effSemScope;
}

$stMyR = $conn->prepare("
    SELECT r.id, r.course_id, r.semester, r.status,
           c.code, c.title, c.credit_hours, c.year_level, d.name AS dept_name, u.full_name AS lecturer_name
    FROM registrations r
    JOIN courses c ON c.id = r.course_id
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN users u ON u.id = c.lecturer_id
    WHERE " . implode(" AND ", $myWhere) . "
    ORDER BY r.id DESC
");
if ($stMyR) {
    $stMyR->bind_param($myTypes, ...$myParams);
    $stMyR->execute();
    $resMyR = $stMyR->get_result();
    if ($resMyR) {
        while ($r = $resMyR->fetch_assoc()) {
            $myRegs[] = $r;
            if (strtolower((string)($r['status'] ?? '')) === 'approved') {
                $totalCreditsApproved += (int)($r['credit_hours'] ?? 0);
            }
        }
    }
    $stMyR->close();
}

$avatarUrl = user_avatar_url($user['profile_photo'] ?? '', '../');
$initial   = strtoupper(substr((string)($user['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Course Registration — Motta Polytechnic College</title>
  <link rel="stylesheet" href="../css/style.css">
  <style>
    .mp-form-vertical {
      display: flex;
      flex-direction: column;
      gap: 12px;
      align-items: stretch;
      margin-bottom: 12px;
    }
    .mp-scroll-select {
      overflow-y: auto;
    }
    .mp-bulk-bar {
      display: flex;
      flex-direction: column;
      align-items: stretch;
      gap: 10px;
      padding: 12px 14px;
      background: #f0f9ff;
      border: 1px solid #bae6fd;
      border-left: 5px solid #0284c7;
      border-radius: 10px;
      box-sizing: border-box;
    }
    .mp-code-pill {
      display: inline-block;
      padding: 3px 9px;
      border-radius: 999px;
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #34d399;
      font-weight: 800;
      font-size: 12px;
    }
    .mp-badge {
      padding: 4px 9px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      display: inline-block;
    }
    .mp-badge-approved, .mp-badge-registered { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .mp-badge-pending { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
    .mp-badge-rejected { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .mp-badge-info { background: #e0f2fe; color: #075985; border: 1px solid #7dd3fc; }
    .mp-btn-sm { padding: 7px 12px; font-size: 12px; font-weight: 700; }
    .mp-scope-note {
      font-size: 12px;
      color: #0f172a;
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      border-left: 5px solid #047857;
      border-radius: 10px;
      padding: 10px 12px;
      margin-bottom: 12px;
    }
    .mp-reg-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-reg-line {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #047857;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f0fdf4;
      display: flex;
      flex-direction: column;
      gap: 8px;
      box-sizing: border-box;
    }
    .mp-reg-line:nth-child(3n+2) {
      border-left-color: #0284c7;
      background: #f0f9ff;
    }
    .mp-reg-line:nth-child(3n) {
      border-left-color: #7c3aed;
      background: #f5f3ff;
    }
    .mp-reg-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .mp-reg-meta {
      font-size: 12px;
      color: #334155;
      line-height: 1.45;
      border-top: 1px dashed #cbd5e1;
      padding-top: 6px;
    }
    .mp-edit-box {
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding-top: 6px;
      border-top: 1px dashed #cbd5e1;
    }
    .mp-cat-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .mp-cat-line {
      border: 1px solid #cbd5e1;
      border-left: 5px solid #0284c7;
      border-radius: 10px;
      padding: 12px 14px;
      background: #f0f9ff;
      display: flex;
      flex-direction: column;
      gap: 6px;
      box-sizing: border-box;
    }
    .mp-cat-line:nth-child(even) {
      border-left-color: #059669;
      background: #f0fdf4;
    }
  </style>
<style id="mp-stu-theme-css">
  :root {
    --mp-stu-bg: linear-gradient(135deg, #cde3dc 0%, #e7f0ec 52%, #c3ddd5 100%);
    --mp-stu-card: #ffffff;
    --mp-stu-ink: #0f172a;
    --mp-stu-border: #cbd5e1;
  }
  html, body {
    max-width: 100%;
    overflow-x: hidden;
    min-height: 100vh;
    background: var(--mp-stu-bg) fixed !important;
    background-color: #d7e8e2 !important;
    color: var(--mp-stu-ink);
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
  .mp-stu-toggle,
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
  .mp-stu-toggle:hover,
  .mp-menu-toggle:hover { background: rgba(255, 255, 255, 0.24); }
  .mp-stu-backdrop,
  .mp-drawer-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 120;
  }
  .mp-stu-backdrop.open,
  .mp-drawer-backdrop.open { display: block; }
  .mp-stu-drawer,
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
  .mp-stu-drawer.open,
  .mp-drawer.open { left: 0; }
  .mp-stu-top,
  .mp-drawer-top { display: flex; justify-content: flex-end; }
  .mp-stu-close,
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
  .mp-stu-profile,
  .mp-drawer-profile {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding-bottom: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.18);
  }
  .mp-stu-avatar,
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
  .mp-stu-nav,
  .mp-drawer-nav { display: flex; flex-direction: column; gap: 8px; }
  .mp-stu-link,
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
  .mp-stu-link.active,
  .mp-stu-link:hover,
  .mp-drawer-link.active,
  .mp-drawer-link:hover {
    background: #ffffff;
    color: #065f46;
  }
  section.mp-card {
    background: var(--mp-stu-card) !important;
    border-color: var(--mp-stu-border) !important;
    box-shadow: 0 8px 22px rgba(15, 23, 42, 0.1) !important;
    box-sizing: border-box;
    max-width: 100%;
    overflow-x: hidden;
  }
  @media (max-width: 768px) {
    main.mp-container { padding: 10px 8px !important; }
    section.mp-card { padding: 12px 10px !important; border-radius: 12px !important; }
    section.mp-card form .mp-input,
    section.mp-card form .mp-select,
    section.mp-card form select,
    section.mp-card form input,
    section.mp-card form button,
    .mp-bulk-bar button,
    #regSearch,
    #catSearch {
      width: 100% !important;
      max-width: 100% !important;
      text-align: center !important;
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
  <div class="mp-stu-backdrop" id="mpStuBackdrop"></div>
  <aside class="mp-stu-drawer" id="mpStuDrawer" aria-label="Student Navigation Menu">
    <div class="mp-stu-top">
      <button type="button" class="mp-stu-close" id="mpStuClose" aria-label="Close Menu">&times;</button>
    </div>
    <div class="mp-stu-profile">
      <?php $__stSrc = $stuInfo ?? ($student ?? ($user ?? [])); ?>
      <?php $__stAv = function_exists('user_avatar_url') ? user_avatar_url($__stSrc['profile_photo'] ?? '', '../') : ''; ?>
      <?php $__stNm = (string)($__stSrc['full_name'] ?? 'Student'); ?>
      <?php $__stIn = strtoupper(substr($__stNm, 0, 1)); ?>
      <?php if ($__stAv !== ''): ?>
        <img src="<?= e($__stAv) ?>" alt="Profile" class="mp-stu-avatar" onerror="this.style.display='none'">
      <?php else: ?>
        <span class="mp-stu-avatar"><?= e($__stIn) ?></span>
      <?php endif; ?>
      <div style="font-weight:800;font-size:15px;"><?= e($__stNm) ?></div>
      <div style="font-size:12px;color:#d1fae5;">Student Portal</div>
    </div>
    <nav class="mp-stu-nav">
      <a href="dashboard.php" class="mp-stu-link"><span>Dashboard</span><span>&rsaquo;</span></a>
      <a href="profile.php" class="mp-stu-link"><span>Profile</span><span>&rsaquo;</span></a>
      <a href="registration.php" class="mp-stu-link active"><span>Registration</span><span>&rsaquo;</span></a>
      <a href="timetable.php" class="mp-stu-link"><span>Timetable</span><span>&rsaquo;</span></a>
      <a href="results.php" class="mp-stu-link"><span>Results</span><span>&rsaquo;</span></a>
      <a href="payment.php" class="mp-stu-link"><span>Payment</span><span>&rsaquo;</span></a>
      <a href="history.php" class="mp-stu-link"><span>History</span><span>&rsaquo;</span></a>
      <a href="receipt.php" class="mp-stu-link"><span>Receipt</span><span>&rsaquo;</span></a>
    </nav>
  </aside>

  <header class="mp-header">
    <div class="mp-header-brand">
      <img src="../images/motta_logo.jpg" alt="Motta Logo" class="mp-logo" onerror="this.style.display='none'">
      <div>
        <h1 class="mp-header-title"><strong>Motta Polytechnic College</strong></h1>
        <div class="mp-header-sub">Student Course Registration</div>
      </div>
    </div>
    <div class="mp-header-right">
      <div class="mp-user-chip">
        <?php if ($avatarUrl !== ''): ?>
          <img src="<?= e($avatarUrl) ?>" alt="Profile" class="mp-avatar" onerror="this.style.display='none'">
        <?php else: ?>
          <span class="mp-avatar"><?= e($initial) ?></span>
        <?php endif; ?>
        <span><?= e($user['full_name'] ?? 'Student') ?></span>
      </div>
      <a href="../logout.php" class="mp-logout-btn">Logout</a>
    </div>
  </header>

  <nav class="mp-nav">
    <a href="dashboard.php">Dashboard</a>
    <a href="profile.php">Profile</a>
    <a href="registration.php" class="active">Registration</a>
    <a href="timetable.php">Timetable</a>
    <a href="results.php">Results</a>
    <a href="payment.php">Payment</a>
    <a href="history.php">History</a>
    <a href="receipt.php">Receipt</a>
  </nav>

  <main class="mp-container">
    <?php if ($msg): ?><div class="mp-alert-ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mp-alert-err"><?= e($err) ?></div><?php endif; ?>

    <section class="mp-card">
      <h2 style="margin-top:0;">Enroll in a Course</h2>
      <div class="mp-scope-note">
        Year: <strong><?= e($selectedYear) ?></strong> &bull;
        Semester: <strong><?= e($effSemScope) ?></strong> —
        Showing courses and registrations for your current department and selected term only.
      </div>
      <form method="POST" id="enrollForm" class="mp-form-vertical" novalidate>
        <input type="hidden" name="action" value="enroll_course">

        <div class="mp-form-group" style="margin-bottom:0;">
          <label class="mp-label">Select Course *</label>
          <select name="course_id" class="mp-select" style="width:100%;" required>
            <option value="">-- Choose Course --</option>
            <?php foreach ($availableCourses as $ac): ?>
              <?php $already = !empty($ac['existing_reg_id']); ?>
              <option value="<?= (int)$ac['id'] ?>" <?= $already ? 'disabled' : '' ?>>
                <?= e($ac['code']) ?> — <?= e($ac['title']) ?> (<?= (int)$ac['credit_hours'] ?> Cr)<?= $already ? ' [Already Registered]' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-form-group" style="margin-bottom:0;">
          <label class="mp-label">Year (Scroll / Select) *</label>
          <select name="year_level" id="yearScrollSelect" class="mp-select mp-scroll-select" style="width:100%;">
            <?php foreach ($allowedYears as $yrOpt): ?>
              <option value="<?= e($yrOpt) ?>" <?= ($selectedYear === $yrOpt) ? 'selected' : '' ?>><?= e($yrOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="mp-form-group" style="margin-bottom:0;">
          <label class="mp-label">Semester *</label>
          <select name="semester" class="mp-select" style="width:100%;">
            <?php foreach ($allowedSems as $semOpt): ?>
              <?php if ($stuSem !== '' && $stuSem !== $semOpt) continue; ?>
              <option value="<?= e($semOpt) ?>" <?= ($effSemScope === $semOpt) ? 'selected' : '' ?>><?= e($semOpt) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <button type="submit" class="mp-btn" style="width:100%;">Register Course</button>
      </form>

      <form method="POST" class="mp-bulk-bar" onsubmit="return confirm('Register all available courses for <?= e($selectedYear) ?> • <?= e($effSemScope) ?> at once?');">
        <input type="hidden" name="action" value="enroll_all_courses">
        <input type="hidden" name="year_level" id="bulkYearInput" value="<?= e($selectedYear) ?>">
        <input type="hidden" name="semester" value="<?= e($effSemScope) ?>">
        <div style="font-size:13px;color:#0f172a;">
          Unregistered courses in <strong><?= e($selectedYear) ?> &bull; <?= e($effSemScope) ?></strong>:
          <span class="mp-badge mp-badge-info"><?= (int)$unregisteredCount ?></span>
        </div>
        <button type="submit" class="mp-btn mp-btn-blue" <?= $unregisteredCount <= 0 ? 'disabled' : '' ?>>
          Register All Available Courses (<?= (int)$unregisteredCount ?>)
        </button>
      </form>
    </section>

    <section class="mp-card">
      <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:14px;">
        <div>
          <h2 style="margin:0;">My Registered Courses (<?= count($myRegs) ?>)</h2>
          <div style="font-size:13px;color:#334155;margin-top:4px;">
            Approved Credits: <span class="mp-badge mp-badge-approved"><?= (int)$totalCreditsApproved ?> Cr</span>
          </div>
        </div>
        <input type="text" id="regSearch" class="mp-input" placeholder="Filter registered courses...">
      </div>

      <div class="mp-reg-list" id="myRegsList">
        <?php if (empty($myRegs)): ?>
          <div class="mp-reg-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No course registrations found for your current department and selected term.
          </div>
        <?php else: ?>
          <?php foreach ($myRegs as $mr): ?>
            <?php
              $stKey = strtolower((string)($mr['status'] ?? 'pending'));
              $isReg = ($stKey === 'approved');
              $stCls = $isReg ? 'mp-badge-registered' : ($stKey === 'rejected' ? 'mp-badge-rejected' : 'mp-badge-pending');
              $stLabel = $isReg ? 'Registered' : ucfirst($stKey);
              $curSem  = (string)($mr['semester'] ?? $effSemScope);
            ?>
            <div class="mp-reg-line mp-filter-item">
              <div class="mp-reg-top">
                <div>
                  <span class="mp-code-pill"><?= e($mr['code']) ?></span>
                  <strong style="margin-left:6px;"><?= e($mr['title']) ?></strong>
                </div>
                <span class="mp-badge <?= e($stCls) ?>"><?= e($stLabel) ?></span>
              </div>
              <div class="mp-reg-meta">
                <div><strong>Department:</strong> <?= e($mr['dept_name'] ?: 'General') ?> &bull; <strong>Year &amp; Sem:</strong> <?= e($mr['year_level']) ?> &bull; <?= e($curSem) ?></div>
                <div><strong>Lecturer:</strong> <?= e($mr['lecturer_name'] ?: 'TBA') ?> &bull; <strong>Credits:</strong> <?= (int)$mr['credit_hours'] ?> Cr</div>
              </div>
              <form method="POST" class="mp-edit-box">
                <input type="hidden" name="action" value="edit_registration">
                <input type="hidden" name="registration_id" value="<?= (int)$mr['id'] ?>">
                <select name="semester" class="mp-select" style="width:100%;">
                  <?php foreach ($allowedSems as $semOpt): ?>
                    <?php if ($stuSem !== '' && $stuSem !== $semOpt && $curSem !== $semOpt) continue; ?>
                    <option value="<?= e($semOpt) ?>" <?= ($curSem === $semOpt) ? 'selected' : '' ?>><?= e($semOpt) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="mp-btn mp-btn-blue mp-btn-sm">Edit Semester</button>
              </form>
              <?php if ($stKey === 'pending'): ?>
                <form method="POST" onsubmit="return confirm('Cancel this pending registration?');">
                  <input type="hidden" name="action" value="cancel_pending">
                  <input type="hidden" name="registration_id" value="<?= (int)$mr['id'] ?>">
                  <button type="submit" class="mp-btn mp-btn-danger mp-btn-sm" style="width:100%;">Cancel Pending</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <section class="mp-card">
      <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:14px;">
        <h3 style="margin:0;">Available Courses for <?= e($selectedYear) ?> &bull; <?= e($effSemScope) ?> (<?= count($availableCourses) ?>)</h3>
        <input type="text" id="catSearch" class="mp-input" placeholder="Search available courses...">
      </div>

      <div class="mp-cat-list" id="catalogList">
        <?php if (empty($availableCourses)): ?>
          <div class="mp-cat-line" style="text-align:center;color:#64748b;background:#f8fafc;border-left-color:#64748b;">
            No courses available for <?= e($selectedYear) ?> &bull; <?= e($effSemScope) ?>.
          </div>
        <?php else: ?>
          <?php foreach ($availableCourses as $ac): ?>
            <div class="mp-cat-line mp-filter-item">
              <div class="mp-reg-top">
                <div>
                  <span class="mp-code-pill"><?= e($ac['code']) ?></span>
                  <strong style="margin-left:6px;"><?= e($ac['title']) ?></strong>
                </div>
                <span class="mp-badge mp-badge-info"><?= (int)$ac['credit_hours'] ?> Cr</span>
              </div>
              <div class="mp-reg-meta">
                <div><strong>Department:</strong> <?= e($ac['dept_name'] ?: 'General') ?> &bull; <strong>Year &amp; Sem:</strong> <?= e($ac['year_level']) ?> &bull; <?= e($ac['semester']) ?></div>
                <div><strong>Lecturer:</strong> <?= e($ac['lecturer_name'] ?: 'TBA') ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <script>
    (function () {
      const yrSel = document.getElementById('yearScrollSelect');
      const bulkYr = document.getElementById('bulkYearInput');
      if (yrSel) {
        yrSel.addEventListener('change', function () {
          if (bulkYr) bulkYr.value = this.value;
          const url = new URL(window.location.href);
          url.searchParams.set('year_level', this.value);
          window.location.href = url.toString();
        });
      }

      const form = document.getElementById('enrollForm');
      if (form) {
        form.addEventListener('submit', function (ev) {
          const cid = (form.querySelector('[name="course_id"]')?.value || '').trim();
          if (!cid) {
            ev.preventDefault();
            alert('Please choose a course to register.');
          }
        });
      }

      function bindFilter(inputId, containerId) {
        const inp = document.getElementById(inputId);
        const box = document.getElementById(containerId);
        if (!inp || !box) return;
        inp.addEventListener('input', function () {
          const q = this.value.trim().toLowerCase();
          box.querySelectorAll('.mp-filter-item').forEach(function (item) {
            item.style.display = item.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
          });
        });
      }

      bindFilter('regSearch', 'myRegsList');
      bindFilter('catSearch', 'catalogList');
    })();
  </script>

<script id="mp-stu-drawer-js">
(function () {
  var hdr = document.querySelector("header.mp-header, .mp-top-bar");
  var existingToggles = hdr ? hdr.querySelectorAll(".mp-menu-toggle, .mp-stu-toggle") : [];
  if (hdr && existingToggles.length > 1) {
    for (var i = 1; i < existingToggles.length; i++) {
      existingToggles[i].remove();
    }
  }
  if (hdr && hdr.querySelectorAll(".mp-menu-toggle, .mp-stu-toggle").length === 0) {
    var btn = document.createElement("button");
    btn.type = "button";
    btn.id = "mpStuOpenBtn";
    btn.className = "mp-stu-toggle";
    btn.setAttribute("aria-label", "Open Menu");
    btn.innerHTML = "&#9776;";
    hdr.insertBefore(btn, hdr.firstChild);
  }
  var openBtn = document.querySelector("#mpStuOpenBtn, #stuMenuBtn, .mp-stu-toggle, .mp-menu-toggle");
  var closeBtn = document.querySelector("#mpStuClose, #stuDrawerClose");
  var drawer = document.querySelector("#mpStuDrawer, #stuDrawer");
  var backdrop = document.querySelector("#mpStuBackdrop, #stuDrawerBackdrop");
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

<!--MP_STUDENT_BREAKDOWN_SYNC-->
<script>
(function(){
  var rows = document.querySelectorAll("table tr, .mp-res-card, .mp-card");
  rows.forEach(function(el){
    var txt = el.textContent || "";
    if (txt.indexOf("breakdown_json") !== -1) {
      el.textContent = txt.replace(/breakdown_json/gi, "Breakdown");
    }
  });
})();
</script>
</body>
</html>
