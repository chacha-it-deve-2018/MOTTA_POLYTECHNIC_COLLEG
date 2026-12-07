<?php
if (!function_exists("mpEnsureProfileSchema")) {
    function mpEnsureProfileSchema(mysqli $conn): bool {
        $res = $conn->query("SHOW COLUMNS FROM `users` LIKE 'profile_photo'");
        if ($res && $res->num_rows > 0) {
            return true;
        }
        return (bool)$conn->query("ALTER TABLE `users` ADD COLUMN `profile_photo` VARCHAR(255) NULL DEFAULT NULL");
    }
}

if (!function_exists("mpGetPhotoUrl")) {
    function mpGetPhotoUrl(?string $photoPath): string {
        $p = trim((string)$photoPath);
        if ($p === "") {
            return "";
        }
        $clean = ltrim($p, "/");
        if (strpos($clean, "assets/") === 0) {
            return "../" . $clean;
        }
        return $clean;
    }
}

if (!function_exists("mpHandleProfileUpdate")) {
    function mpHandleProfileUpdate(mysqli $conn, int $userId, ?string &$msg, ?string &$err): void {
        if ($msg === null) { $msg = ""; }
        if ($err === null) { $err = ""; }

        if ($userId <= 0 || $_SERVER["REQUEST_METHOD"] !== "POST" || !isset($_POST["mp_save_profile"])) {
            return;
        }
        mpEnsureProfileSchema($conn);

        $newPassword = (string)($_POST["mp_new_password"] ?? "");
        $confPass    = (string)($_POST["mp_confirm_password"] ?? "");

        if ($newPassword !== "" && $newPassword !== $confPass) {
            $err = "New password and confirmation do not match.";
            return;
        }
        if ($newPassword !== "" && strlen($newPassword) < 4) {
            $err = "Password must be at least 4 characters.";
            return;
        }

        $photoRelPath = null;
        if (isset($_FILES["mp_profile_photo"]) && is_array($_FILES["mp_profile_photo"])) {
            $fErr = (int)($_FILES["mp_profile_photo"]["error"] ?? UPLOAD_ERR_NO_FILE);
            if ($fErr !== UPLOAD_ERR_NO_FILE) {
                if ($fErr !== UPLOAD_ERR_OK) {
                    $err = "Failed to upload profile photo (error code {$fErr}).";
                    return;
                }
                $tmpName  = (string)($_FILES["mp_profile_photo"]["tmp_name"] ?? "");
                $origName = (string)($_FILES["mp_profile_photo"]["name"] ?? "");
                $fSize    = (int)($_FILES["mp_profile_photo"]["size"] ?? 0);

                if ($fSize > 5 * 1024 * 1024) {
                    $err = "Profile photo must be 5MB or smaller.";
                    return;
                }

                $imgInfo = @getimagesize($tmpName);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                $allowedExts = ["jpg", "jpeg", "png", "gif", "webp"];
                if ($imgInfo === false || !in_array($ext, $allowedExts, true)) {
                    $err = "Please choose a valid image file (JPG, PNG, GIF, or WEBP).";
                    return;
                }

                $uploadDir = __DIR__ . "/../assets/profiles";
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0775, true);
                }

                $safeFile = "user_" . $userId . "_" . time() . "_" . bin2hex(random_bytes(4)) . "." . $ext;
                $destFull = $uploadDir . "/" . $safeFile;
                if (!move_uploaded_file($tmpName, $destFull)) {
                    $err = "Could not save uploaded profile photo on server.";
                    return;
                }
                $photoRelPath = "assets/profiles/" . $safeFile;
            }
        }

        $sets = [];
        $params = [];
        $types = "";

        if ($newPassword !== "") {
            $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
            $sets[] = "password = ?";
            $params[] = $hashed;
            $types .= "s";
        }

        if ($photoRelPath !== null) {
            $sets[] = "profile_photo = ?";
            $params[] = $photoRelPath;
            $types .= "s";
        }

        if (empty($sets)) {
            $msg = "No changes to photo or password were made (Name remains unchanged).";
            return;
        }

        $params[] = $userId;
        $types .= "i";

        $sql = "UPDATE users SET " . implode(", ", $sets) . " WHERE id = ?";
        $st = $conn->prepare($sql);
        if (!$st) {
            $err = "Database error while updating profile.";
            return;
        }
        $st->bind_param($types, ...$params);
        if ($st->execute()) {
            if ($photoRelPath !== null) {
                $_SESSION["profile_photo"] = $photoRelPath;
            }
            $updatedParts = [];
            if ($photoRelPath !== null) { $updatedParts[] = "Profile Photo"; }
            if ($newPassword !== "") { $updatedParts[] = "Password"; }
            $msg = implode(" and ", $updatedParts) . " updated successfully (Name kept unchanged).";
        } else {
            $err = "Unable to update profile in database.";
        }
        $st->close();
    }
}

if (!function_exists("mpRenderSidebarCircle")) {
    function mpRenderSidebarCircle(?string $fullName, ?string $photoPath, string $borderColor = "#f59e0b"): void {
        $fullName = trim((string)($fullName ?? "")) ?: "User";
        $url = mpGetPhotoUrl($photoPath);
        $initial = mb_strtoupper(mb_substr($fullName, 0, 1));
        ?>
        <div onclick="mpToggleProfileBox()" title="Click to Change Photo or Password" style="width:64px;height:64px;border-radius:50%;margin:0 auto 10px;overflow:hidden;border:3px solid <?php echo htmlspecialchars($borderColor); ?>;background:#f59e0b;color:#1e1b4b;display:flex;align-items:center;justify-content:center;font-size:24px;font-weight:800;cursor:pointer;">
            <?php if ($url !== ""): ?>
                <img src="<?php echo htmlspecialchars($url); ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;display:block;">
            <?php else: ?>
                <span><?php echo htmlspecialchars($initial); ?></span>
            <?php endif; ?>
        </div>
        <div style="text-align:center;margin-bottom:8px;">
            <button type="button" onclick="mpToggleProfileBox()" style="background:rgba(255,255,255,0.14);color:#fff;border:1px solid rgba(255,255,255,0.25);padding:4px 10px;border-radius:999px;font-size:11px;font-weight:700;cursor:pointer;">Edit Photo &amp; Password</button>
        </div>
        <?php
    }
}

if (!function_exists("mpRenderProfileDrawer")) {
    function mpRenderProfileDrawer(?string $currentName, ?string $currentPhoto, bool $openByDefault = false): void {
        $currentName = trim((string)($currentName ?? "")) ?: "User";
        $url = mpGetPhotoUrl($currentPhoto);
        $disp = $openByDefault ? "block" : "none";
        ?>
        <div id="mp-profile-drawer" style="display:<?php echo $disp; ?>;background:#ffffff;border:1px solid #cbd5e1;border-radius:14px;padding:18px;margin:14px 0;box-shadow:0 8px 20px rgba(15,23,42,0.08);">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h3 style="margin:0;color:#1e1b4b;font-size:16px;">Edit Photo &amp; Password Only (Name is Fixed)</h3>
                <button type="button" onclick="mpToggleProfileBox()" style="background:#e2e8f0;color:#0f172a;border:0;padding:4px 10px;border-radius:6px;font-weight:700;cursor:pointer;">Close</button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <div style="display:flex;align-items:center;gap:14px;margin-bottom:12px;flex-wrap:wrap;">
                    <div style="width:52px;height:52px;border-radius:50%;overflow:hidden;border:2px solid #6d28d9;background:#ede9fe;display:flex;align-items:center;justify-content:center;font-weight:800;color:#4c1d95;">
                        <?php if ($url !== ""): ?>
                            <img src="<?php echo htmlspecialchars($url); ?>" alt="Preview" style="width:100%;height:100%;object-fit:cover;">
                        <?php else: ?>
                            <span><?php echo htmlspecialchars(mb_strtoupper(mb_substr($currentName, 0, 1))); ?></span>
                        <?php endif; ?>
                    </div>
                    <div>
                        <label for="mp_profile_photo" style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;color:#1e1b4b;">Profile Photo (PC or Mobile)</label>
                        <input type="file" id="mp_profile_photo" name="mp_profile_photo" accept="image/*" style="font-size:13px;">
                    </div>
                </div>

                <div style="margin-bottom:10px;">
                    <label for="mp_fixed_name" style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;color:#1e1b4b;">Full Name (Read-Only)</label>
                    <input type="text" id="mp_fixed_name" value="<?php echo htmlspecialchars($currentName); ?>" readonly style="width:100%;max-width:400px;padding:8px 12px;border:1px solid #e2e8f0;border-radius:8px;background:#f1f5f9;color:#475569;cursor:not-allowed;">
                </div>

                <div style="margin-bottom:10px;">
                    <label for="mp_new_password" style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;color:#1e1b4b;">New Password (leave blank to keep current)</label>
                    <input type="password" id="mp_new_password" name="mp_new_password" placeholder="Enter new password" style="width:100%;max-width:400px;padding:8px 12px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>

                <div style="margin-bottom:14px;">
                    <label for="mp_confirm_password" style="display:block;font-weight:700;font-size:13px;margin-bottom:4px;color:#1e1b4b;">Confirm New Password</label>
                    <input type="password" id="mp_confirm_password" name="mp_confirm_password" placeholder="Re-enter new password" style="width:100%;max-width:400px;padding:8px 12px;border:1px solid #cbd5e1;border-radius:8px;">
                </div>

                <button type="submit" name="mp_save_profile" style="background:#6d28d9;color:#fff;border:0;padding:9px 18px;border-radius:8px;font-weight:700;cursor:pointer;">Save Photo / Password</button>
            </form>
        </div>
        <script>
        function mpToggleProfileBox() {
            var el = document.getElementById('mp-profile-drawer');
            if (!el) return;
            el.style.display = (el.style.display === 'none' || el.style.display === '') ? 'block' : 'none';
        }
        </script>
        <?php
    }
}
