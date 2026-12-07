<?php
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

if (!function_exists("e")) {
    function e($val) {
        return htmlspecialchars((string)($val ?? ""), ENT_QUOTES, "UTF-8");
    }
}

if (!function_exists("user_avatar_url")) {
    function user_avatar_url($photo, $prefix = "") {
        $clean = ltrim(trim((string)($photo ?? "")), "/");
        return $clean !== "" ? $prefix . $clean : "";
    }
}

if (!function_exists("require_role")) {
    function require_role($roles, $redirect = "../login.php") {
        $allowed = is_array($roles) ? $roles : [$roles];
        $allowedLower = array_map(function($r) { return strtolower(trim((string)$r)); }, $allowed);
        $uid = (int)($_SESSION["user_id"] ?? ($_SESSION["user"]["id"] ?? 0));
        $role = strtolower(trim((string)($_SESSION["role"] ?? ($_SESSION["user"]["role"] ?? ""))));
        if ($uid <= 0 || !in_array($role, $allowedLower, true)) {
            header("Location: " . $redirect);
            exit;
        }
        return is_array($_SESSION["user"] ?? null) ? $_SESSION["user"] : [
            "id" => $uid,
            "role" => $role,
            "full_name" => $_SESSION["full_name"] ?? "User",
            "email" => $_SESSION["email"] ?? "",
            "department_id" => $_SESSION["department_id"] ?? 0,
            "profile_photo" => $_SESSION["profile_photo"] ?? "",
        ];
    }
}

if (!function_exists("csrf_token")) {
    function csrf_token() {
        if (empty($_SESSION["csrf_token"])) { $_SESSION["csrf_token"] = bin2hex(random_bytes(16)); }
        return $_SESSION["csrf_token"];
    }
}
if (!function_exists("csrf_field")) {
    function csrf_field() {
        return "<input type=\"hidden\" name=\"csrf_token\" value=\"" . htmlspecialchars(csrf_token(), ENT_QUOTES, "UTF-8") . "\">";
    }
}
if (!function_exists("verify_csrf")) {
    function verify_csrf($t) {
        return !empty($t) && !empty($_SESSION["csrf_token"]) && hash_equals($_SESSION["csrf_token"], (string)$t);
    }
}
if (!function_exists("motta_render_nav")) {
    function motta_render_nav($prefix = "../", $links = []) {
        $u = $_SESSION["user"] ?? [];
        $name = htmlspecialchars((string)($u["full_name"] ?? ($_SESSION["full_name"] ?? "User")), ENT_QUOTES, "UTF-8");
        $role = htmlspecialchars(ucfirst((string)($u["role"] ?? ($_SESSION["role"] ?? ""))), ENT_QUOTES, "UTF-8");
        echo "<header class=\"mp-header\"><div class=\"mp-header-brand\"><img src=\"{$prefix}images/motta_logo.jpg\" class=\"mp-logo\" onerror=\"this.style.display='none'\"><div><h1 class=\"mp-header-title\">Motta Polytechnic College</h1><div class=\"mp-header-sub\">{$role} Portal</div></div></div><div class=\"mp-header-right\"><span class=\"mp-user-chip\">{$name} ({$role})</span><a href=\"{$prefix}logout.php\" class=\"mp-logout-btn\">Logout</a></div></header>";
        if (!empty($links)) {
            echo "<nav class=\"mp-nav\">";
            foreach ($links as $lk) {
                $lbl = htmlspecialchars((string)$lk["label"], ENT_QUOTES, "UTF-8");
                $url = htmlspecialchars((string)$lk["url"], ENT_QUOTES, "UTF-8");
                echo "<a href=\"{$url}\">{$lbl}</a>";
            }
            echo "</nav>";
        }
    }
}
