<?php
// =====================================================
// KLICKCARD — PROFESSIONAL GLOBAL HEADER
// File: includes/header.php
// STATIC LOGO — NO ANIMATION / NO GLOW / NO EFFECTS
// =====================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// -----------------------------------------------------
// FIREBASE CONFIG (SAFE ROOT-RELATIVE PATH)
// -----------------------------------------------------
$firebaseConfigPath = __DIR__ . '/../config/firebase.php';
if (file_exists($firebaseConfigPath)) {
    require_once $firebaseConfigPath;
}

// -----------------------------------------------------
// PATH CONFIGURATION
// -----------------------------------------------------
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$scriptDir = str_replace('\\', '/', dirname($scriptName));

$inSubfolder = preg_match(
    '#/(auth|customer|merchant|admin|agent)$#',
    $scriptDir
) === 1;

$basePath = $inSubfolder ? '..' : '.';

$logoPath = $basePath . '/assets/img/logo.png';
$homeUrl = $basePath . '/index.php';
$loginUrl = $basePath . '/auth/login.php';
$registerUrl = $basePath . '/auth/register.php';
$logoutUrl = $basePath . '/auth/logout.php';

// -----------------------------------------------------
// SESSION INFORMATION
// -----------------------------------------------------
$isLoggedIn = !empty($_SESSION['user_id']);

$rawRole = $_SESSION['user_role'] ?? ($_SESSION['role'] ?? '');
$currentRole = strtolower(trim((string) $rawRole));

$dashboardUrl = match ($currentRole) {
    'merchant' => $basePath . '/merchant/dashboard.php',
    'admin', 'super_admin', 'super_admins' => $basePath . '/admin/dashboard.php',
    'agent' => $basePath . '/agent/dashboard.php',
    default => $basePath . '/customer/profile.php',
};

$currentUserName = trim((string) ($_SESSION['user_name'] ?? ''));
$currentUserName = $currentUserName !== ''
    ? $currentUserName
    : 'KLICKCard Member';

$userInitial = function_exists('mb_substr') && function_exists('mb_strtoupper')
    ? mb_strtoupper(mb_substr($currentUserName, 0, 1, 'UTF-8'), 'UTF-8')
    : strtoupper(substr($currentUserName, 0, 1));

// -----------------------------------------------------
// HTML ESCAPE HELPER
// -----------------------------------------------------
if (!function_exists('kcHeaderEscape')) {
    function kcHeaderEscape($value): string
    {
        return htmlspecialchars(
            (string) $value,
            ENT_QUOTES,
            'UTF-8'
        );
    }
}
?>

<!-- =====================================================
     EXTERNAL STYLESHEETS
===================================================== -->

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
    rel="stylesheet"
>

<link
    href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    rel="stylesheet"
>

<style>

/* =====================================================
   KLICKCARD — GLOBAL DESIGN VARIABLES
===================================================== */

:root {
    --kc-primary: #241638;
    --kc-primary-dark: #191027;
    --kc-primary-light: #35234f;

    --kc-gold: #e9bd43;
    --kc-gold-light: #f8d978;

    --kc-white: #ffffff;
    --kc-text: #f4effb;
    --kc-muted: #c5b8d8;

    --kc-border: rgba(255,255,255,.12);
    --kc-shadow: 0 8px 25px rgba(15,8,28,.18);
}

/* =====================================================
   MAIN HEADER
===================================================== */

.kc-header {
    position: sticky;
    top: 0;
    z-index: 1030;

    width: 100%;

    background: linear-gradient(
        110deg,
        var(--kc-primary-dark),
        var(--kc-primary) 55%,
        var(--kc-primary-light)
    );

    border-bottom: 1px solid rgba(233,189,67,.38);

    box-shadow: var(--kc-shadow);

    padding: 12px 0;
}

.kc-header-container {
    max-width: 1180px;
    margin: auto;
    padding: 0 22px;
}

/* =====================================================
   BRAND IDENTITY — STATIC LOGO
   NO GLOW
   NO ANIMATION
   NO TRANSFORM
   NO TRANSITION
===================================================== */

.kc-brand {
    display: inline-flex;
    align-items: center;
    gap: 12px;

    text-decoration: none;
    min-width: 0;
}

.kc-brand-logo-box {
    width: 43px;
    height: 43px;

    display: flex;
    align-items: center;
    justify-content: center;

    flex-shrink: 0;
    overflow: hidden;

    background: rgba(255,255,255,.07);
    border: 1px solid rgba(233,189,67,.45);
    border-radius: 10px;

    box-shadow: none !important;
    transition: none !important;
    transform: none !important;
    filter: none !important;
}

.kc-brand:hover .kc-brand-logo-box,
.kc-brand:focus .kc-brand-logo-box {
    background: rgba(255,255,255,.07);
    border-color: rgba(233,189,67,.45);

    box-shadow: none !important;
    transition: none !important;
    transform: none !important;
    filter: none !important;
}

.kc-brand-logo {
    display: block;

    width: 31px;
    height: 31px;

    object-fit: contain;

    box-shadow: none !important;
    transition: none !important;
    transform: none !important;
    filter: none !important;
}

.kc-brand:hover .kc-brand-logo,
.kc-brand:focus .kc-brand-logo {
    box-shadow: none !important;
    transition: none !important;
    transform: none !important;
    filter: none !important;
}

.kc-brand-fallback {
    display: none;

    align-items: center;
    justify-content: center;

    width: 100%;
    height: 100%;

    background: var(--kc-gold);
    color: var(--kc-primary-dark);

    font-size: 15px;
    font-weight: 900;
}

.kc-brand-info {
    display: flex;
    flex-direction: column;
    line-height: 1.15;
}

.kc-brand-name {
    color: var(--kc-white);

    font-family: Arial, Helvetica, sans-serif;
    font-size: 22px;
    font-weight: 800;

    letter-spacing: .3px;
}

.kc-brand-name span {
    color: var(--kc-gold);
}

.kc-brand-caption {
    color: var(--kc-muted);

    font-size: 9px;
    font-weight: 600;

    letter-spacing: 1.2px;
    text-transform: uppercase;

    margin-top: 4px;
}

/* =====================================================
   DESKTOP NAVIGATION
===================================================== */

.kc-navigation {
    display: flex;
    align-items: center;
    gap: 7px;
}

/* =====================================================
   ACCOUNT AREA
===================================================== */

.kc-account {
    display: flex;
    align-items: center;
    gap: 10px;

    padding-left: 14px;
    margin-left: 5px;

    border-left: 1px solid var(--kc-border);
}

.kc-account-info {
    display: flex;
    align-items: center;
    gap: 9px;
}

.kc-avatar {
    width: 36px;
    height: 36px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 50%;

    background: var(--kc-gold);
    color: var(--kc-primary-dark);

    font-size: 13px;
    font-weight: 900;

    flex-shrink: 0;
}

.kc-account-details {
    display: flex;
    flex-direction: column;
    line-height: 1.2;
}

.kc-account-name {
    color: var(--kc-white);

    font-size: 12px;
    font-weight: 800;

    max-width: 160px;

    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.kc-account-role {
    color: var(--kc-muted);

    font-size: 9px;
    font-weight: 700;

    letter-spacing: .8px;
    text-transform: uppercase;

    margin-top: 3px;
}

/* =====================================================
   LOGOUT BUTTON
===================================================== */

.kc-logout {
    display: inline-flex;
    align-items: center;
    gap: 7px;

    padding: 9px 14px;

    border: 1px solid rgba(233,189,67,.55);
    border-radius: 9px;

    background: rgba(233,189,67,.10);

    color: var(--kc-gold-light);

    font-size: 12px;
    font-weight: 800;

    text-decoration: none;
}

.kc-logout:hover {
    background: var(--kc-gold);
    border-color: var(--kc-gold);
    color: var(--kc-primary-dark);
}

/* =====================================================
   GUEST NAV & LOGIN LINK
===================================================== */

.kc-nav-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;

    padding: 10px 15px;

    color: var(--kc-white);

    font-size: 12px;
    font-weight: 700;

    text-decoration: none;
    border-radius: 9px;
}

.kc-nav-link:hover {
    color: var(--kc-gold);
    background: rgba(255,255,255,.06);
}

/* =====================================================
   REGISTER BUTTON
===================================================== */

.kc-register {
    display: inline-flex;
    align-items: center;
    gap: 8px;

    padding: 10px 17px;

    background: var(--kc-gold);

    border: 1px solid var(--kc-gold);
    border-radius: 9px;

    color: var(--kc-primary-dark);

    font-size: 12px;
    font-weight: 900;

    text-decoration: none;
}

.kc-register:hover {
    background: var(--kc-gold-light);
    border-color: var(--kc-gold-light);
    color: var(--kc-primary-dark);
}

/* =====================================================
   MOBILE MENU BUTTON
===================================================== */

.kc-mobile-toggle {
    width: 43px;
    height: 43px;

    display: flex;
    align-items: center;
    justify-content: center;

    background: rgba(255,255,255,.07);

    border: 1px solid rgba(233,189,67,.4);
    border-radius: 10px;

    color: var(--kc-gold);
    font-size: 23px;
}

.kc-mobile-toggle:hover,
.kc-mobile-toggle:focus {
    background: rgba(255,255,255,.12);
    border-color: var(--kc-gold);
    color: var(--kc-gold);
}

/* =====================================================
   MOBILE DROPDOWN
===================================================== */

.kc-mobile-menu {
    min-width: 255px;

    padding: 9px;

    background: linear-gradient(
        160deg,
        #35234f,
        #191027
    );

    border: 1px solid rgba(233,189,67,.35);
    border-radius: 13px;

    box-shadow: 0 12px 28px rgba(0,0,0,.25);
}

.kc-mobile-user {
    display: flex;
    align-items: center;
    gap: 10px;

    padding: 12px 10px;
    margin-bottom: 7px;

    border-bottom: 1px solid var(--kc-border);
}

.kc-mobile-user .kc-avatar {
    width: 38px;
    height: 38px;
}

.kc-mobile-user-name {
    color: var(--kc-white);

    font-size: 13px;
    font-weight: 800;
}

.kc-mobile-user-role {
    color: var(--kc-muted);

    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .8px;
}

.kc-mobile-item {
    display: flex;
    align-items: center;
    gap: 11px;

    padding: 11px 12px;

    color: var(--kc-text);

    font-size: 13px;
    font-weight: 700;

    border-radius: 8px;
}

.kc-mobile-item i {
    width: 18px;
    color: var(--kc-gold);
    font-size: 15px;
}

.kc-mobile-item:hover {
    color: var(--kc-white);
    background: rgba(255,255,255,.10);
}

.kc-mobile-item.kc-danger {
    color: #ffb9b9;
}

.kc-mobile-item.kc-danger i {
    color: #ffb9b9;
}

/* =====================================================
   RESPONSIVE DESIGN
===================================================== */

@media (max-width: 767.98px) {

    .kc-header {
        padding: 10px 0;
    }

    .kc-header-container {
        padding: 0 16px;
    }

    .kc-brand-logo-box {
        width: 39px;
        height: 39px;
    }

    .kc-brand-logo {
        width: 29px;
        height: 29px;
    }

    .kc-brand-name {
        font-size: 19px;
    }

    .kc-brand-caption {
        font-size: 8px;
        letter-spacing: 1px;
    }
}

@media (max-width: 360px) {

    .kc-brand-name {
        font-size: 17px;
    }

    .kc-brand-caption {
        font-size: 7px;
    }
}

</style>

<!-- =====================================================
     GLOBAL HEADER
===================================================== -->

<header class="kc-header">

    <div class="kc-header-container d-flex align-items-center justify-content-between">

        <!-- BRAND IDENTITY -->

        <a href="<?= kcHeaderEscape($homeUrl) ?>" class="kc-brand">

            <span class="kc-brand-logo-box">

                <img
                    src="<?= kcHeaderEscape($logoPath) ?>"
                    alt="KLICKCard Logo"
                    class="kc-brand-logo"
                    onerror="
                        this.style.display='none';
                        this.nextElementSibling.style.display='flex';
                    "
                >

                <span class="kc-brand-fallback" aria-hidden="true">
                    KC
                </span>

            </span>

            <span class="kc-brand-info">

                <span class="kc-brand-name">
                    KLICK<span>Card</span>
                </span>

                <span class="kc-brand-caption">
                    Membership &amp; Merchant Services
                </span>

            </span>

        </a>

        <!-- =================================================
             DESKTOP NAVIGATION
        ================================================== -->

        <nav
            class="kc-navigation d-none d-md-flex"
            aria-label="Main Navigation"
        >

            <?php if ($isLoggedIn): ?>

                <div class="kc-account">

                    <a
                        href="<?= kcHeaderEscape($dashboardUrl) ?>"
                        class="kc-nav-link"
                    >
                        <i class="bi bi-speedometer2"></i>
                        <span>Dashboard</span>
                    </a>

                    <div class="kc-account-info">

                        <span class="kc-avatar">
                            <?= kcHeaderEscape($userInitial) ?>
                        </span>

                        <span class="kc-account-details">

                            <span class="kc-account-name">
                                <?= kcHeaderEscape($currentUserName) ?>
                            </span>

                            <span class="kc-account-role">
                                <?= kcHeaderEscape(
                                    $currentRole !== ''
                                        ? $currentRole
                                        : 'Member'
                                ) ?>
                            </span>

                        </span>

                    </div>

                    <a
                        href="<?= kcHeaderEscape($logoutUrl) ?>"
                        class="kc-logout"
                    >
                        <i class="bi bi-box-arrow-right"></i>
                        Logout
                    </a>

                </div>

            <?php else: ?>

                <a
                    href="<?= kcHeaderEscape($homeUrl) ?>"
                    class="kc-nav-link"
                >
                    <i class="bi bi-house-door"></i>
                    <span>Home</span>
                </a>

                <a
                    href="<?= kcHeaderEscape($loginUrl) ?>"
                    class="kc-nav-link"
                >
                    <i class="bi bi-box-arrow-in-right"></i>
                    <span>Login</span>
                </a>

                <a
                    href="<?= kcHeaderEscape($registerUrl) ?>"
                    class="kc-register"
                >
                    <i class="bi bi-person-plus"></i>
                    Join
                </a>

            <?php endif; ?>

        </nav>

        <!-- =================================================
             MOBILE NAVIGATION
        ================================================== -->

        <div class="dropdown d-md-none">

            <button
                type="button"
                class="kc-mobile-toggle"
                id="kcMobileMenu"
                data-bs-toggle="dropdown"
                data-bs-auto-close="outside"
                aria-expanded="false"
                aria-label="Open navigation menu"
            >
                <i class="bi bi-list"></i>
            </button>

            <ul
                class="dropdown-menu dropdown-menu-end kc-mobile-menu mt-2"
                aria-labelledby="kcMobileMenu"
            >

                <?php if ($isLoggedIn): ?>

                    <li>

                        <div class="kc-mobile-user">

                            <span class="kc-avatar">
                                <?= kcHeaderEscape($userInitial) ?>
                            </span>

                            <span>

                                <div class="kc-mobile-user-name">
                                    <?= kcHeaderEscape($currentUserName) ?>
                                </div>

                                <div class="kc-mobile-user-role">
                                    <?= kcHeaderEscape(
                                        $currentRole !== ''
                                            ? $currentRole
                                            : 'Member'
                                    ) ?>
                                </div>

                            </span>

                        </div>

                    </li>

                    <li>

                        <a
                            class="dropdown-item kc-mobile-item"
                            href="<?= kcHeaderEscape($dashboardUrl) ?>"
                        >
                            <i class="bi bi-speedometer2"></i>
                            Dashboard
                        </a>

                    </li>

                    <li>

                        <a
                            class="dropdown-item kc-mobile-item kc-danger"
                            href="<?= kcHeaderEscape($logoutUrl) ?>"
                        >
                            <i class="bi bi-box-arrow-right"></i>
                            Sign Out
                        </a>

                    </li>

                <?php else: ?>

                    <li>

                        <a
                            class="dropdown-item kc-mobile-item"
                            href="<?= kcHeaderEscape($homeUrl) ?>"
                        >
                            <i class="bi bi-house-door"></i>
                            Home
                        </a>

                    </li>

                    <li>

                        <a
                            class="dropdown-item kc-mobile-item"
                            href="<?= kcHeaderEscape($loginUrl) ?>"
                        >
                            <i class="bi bi-box-arrow-in-right"></i>
                            Login
                        </a>

                    </li>

                    <li>

                        <a
                            class="dropdown-item kc-mobile-item"
                            href="<?= kcHeaderEscape($registerUrl) ?>"
                        >
                            <i class="bi bi-person-plus"></i>
                            Join
                        </a>

                    </li>

                <?php endif; ?>

            </ul>

        </div>

    </div>

</header>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>