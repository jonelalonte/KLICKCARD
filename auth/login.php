<?php
// auth/login.php
ob_start();
session_start();
require_once __DIR__ . '/../config/firebase.php';

$error = '';
$info = '';

if (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $info = 'Your account has been registered! Please log in to continue.';
}

$prefillEmail = $_SESSION['registered_email'] ?? ($_POST['email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $prefillEmail = $email;

    if ($email === '' || $password === '') {
        $error = 'Please enter both your email address and password.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $uid = preg_replace('/[^a-z0-9]/', '_', $email);
        $userRes = firebaseRequest("users/{$uid}", 'GET');

        if (!$userRes['ok'] || !is_array($userRes['data']) || empty($userRes['data'])) {
            $status = $userRes['status'] ?? 0;
            $fbErr = $userRes['error'] ?? 'No data found in node';
            $error = "No account was found for that email address. (UID: {$uid} | Status: {$status} | Info: {$fbErr})";
        } else {
            $user = $userRes['data'];
            $hash = $user['password_hash'] ?? '';
            $plain = $user['password'] ?? '';

            $validPassword = ($hash !== '' && password_verify($password, $hash))
                || ($plain !== '' && hash_equals((string)$plain, $password));

            if (!$validPassword) {
                $error = 'Incorrect password. Please try again.';
            } else {
                $role = strtolower(trim((string)($user['role'] ?? 'customer')));

                $_SESSION['user_id'] = $user['uid'] ?? $uid;
                $_SESSION['user_name'] = $user['name'] ?? 'KlickMo Member';
                $_SESSION['user_email'] = $user['email'] ?? $email;
                $_SESSION['user_role'] = $role;
                $_SESSION['card_status'] = $user['card_status'] ?? 'none';
                unset($_SESSION['registered_email']);

                $redirect = '../index.php';
                if ($role === 'super_admin' || $role === 'superadmin') {
                    $redirect = '../super_admin/dashboard.php';
                } elseif ($role === 'admin') {
                    $redirect = '../admin/admindashboard.php';
                } elseif ($role === 'merchant') {
                    $redirect = '../merchant/merchant_dashboard.php';
                } elseif ($role === 'agent') {
                    $redirect = '../agent/index.php';
                }

                header('Location: ' . $redirect);
                ob_end_flush();
                exit;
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
    <title>Login | KLICKCard</title>
    <style>
        :root {
            --purple-dark: #22173B;
            --purple-main: #4C248A;
            --purple-hover: #371868;
            --yellow: #F5C518;
            --yellow-dark: #D4A307;
            --bg-white: #FFFFFF;
            --text-main: #231934;
            --text-muted: #6E6482;
            --border: #E4DFF0;
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        body {
            background-color: var(--bg-white);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            overflow-x: hidden;
            margin: 0;
        }

        .main-wrap {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 32px 16px;
            background: radial-gradient(circle at top right, rgba(245, 197, 24, 0.08), transparent 42%), var(--bg-white);
        }

        .split-card {
            background-color: var(--bg-white);
            border: 1px solid var(--border);
            border-radius: 22px;
            width: 100%;
            max-width: 900px;
            display: grid;
            grid-template-columns: 1.05fr 0.95fr;
            overflow: hidden;
            box-shadow: 0 20px 50px rgba(34, 23, 59, 0.14);
            animation: cardEnter 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        .visual-side {
            position: relative;
            background: linear-gradient(155deg, #1B1130 0%, #22173B 48%, #4C248A 100%);
            padding: 40px 28px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: #FFFFFF;
            overflow: hidden;
        }

        .visual-side::before {
            content: "";
            position: absolute;
            width: 280px;
            height: 280px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(245, 197, 24, 0.24) 0%, rgba(245, 197, 24, 0) 70%);
            top: 44%;
            left: 50%;
            transform: translate(-50%, -50%);
            pointer-events: none;
            animation: pulseGlow 3.6s ease-in-out infinite;
        }

        /* =====================================================
           TILTED 3D HORIZONTAL KLICKCARD (card.jpg & cardback.jpg)
        ===================================================== */
        .kc-3d-stage {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: 340px;
            aspect-ratio: 8 / 5;
            perspective: 1100px;
            margin: 6px auto 26px;
            cursor: grab;
        }

        .kc-3d-stage:active {
            cursor: grabbing;
        }

        .kc-3d-card {
            position: relative;
            width: 100%;
            height: 100%;
            border-radius: 16px;
            transform-style: preserve-3d;
            transform: rotateY(-22deg) rotateX(12deg) rotateZ(-6deg);
            box-shadow: 0 26px 46px rgba(8, 3, 20, 0.55);
            animation: kcTiltFloat 6.5s ease-in-out infinite;
            transition: transform 0.16s ease-out;
            will-change: transform;
        }

        .kc-3d-face {
            position: absolute;
            inset: 0;
            border-radius: 16px;
            overflow: hidden;
            backface-visibility: hidden;
            -webkit-backface-visibility: hidden;
            background: linear-gradient(135deg, #5d2ba8 0%, #3d1875 56%, #240f4a 100%);
            border: 1.5px solid rgba(245, 197, 24, 0.65);
            color: #FFFFFF;
        }

        .kc-3d-face--back {
            transform: rotateY(180deg);
        }

        .kc-card-img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
            user-select: none;
            -webkit-user-drag: none;
        }

        /* Glare Sweep */
        .kc-glare {
            position: absolute;
            inset: 0;
            pointer-events: none;
            z-index: 4;
            background: linear-gradient(
                115deg,
                transparent 20%,
                rgba(255, 255, 255, 0.24) 45%,
                rgba(245, 197, 24, 0.22) 52%,
                transparent 72%
            );
            transform: translateX(-110%);
            animation: kcGlareSweep 4.8s ease-in-out infinite;
        }

        .visual-pill {
            position: relative;
            z-index: 1;
            display: inline-block;
            background: rgba(245, 197, 24, 0.14);
            color: var(--yellow);
            border: 1px solid rgba(245, 197, 24, 0.35);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            padding: 4px 12px;
            border-radius: 999px;
            margin-bottom: 10px;
            animation: fadeText 0.65s ease 0.1s both;
        }

        .visual-title {
            position: relative;
            z-index: 1;
            font-size: 23px;
            font-weight: 900;
            color: #FFFFFF;
            margin-bottom: 8px;
            letter-spacing: 0.2px;
            animation: fadeText 0.65s ease 0.14s both;
        }

        .visual-title span {
            color: var(--yellow);
        }

        .visual-sub {
            position: relative;
            z-index: 1;
            font-size: 13px;
            color: #E3D9F7;
            max-width: 280px;
            line-height: 1.55;
            margin: 0;
            animation: fadeText 0.65s ease 0.22s both;
        }

        .form-side {
            background-color: var(--bg-white);
            padding: 40px 36px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            animation: fadeText 0.65s ease 0.14s both;
        }

        .form-side h2 {
            font-size: 25px;
            font-weight: 800;
            color: var(--purple-main);
            margin: 0 0 6px;
        }

        .form-side p {
            font-size: 13px;
            color: var(--text-muted);
            margin: 0 0 20px;
        }

        .alert-error {
            background: #FDECEE;
            color: #C93B4B;
            border: 1px solid #F5C2C7;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 16px;
            animation: shakeAlert 0.42s ease;
        }

        .alert-info {
            background: #FFFBEB;
            color: var(--purple-dark);
            border: 1px solid var(--yellow);
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 16px;
            animation: fadeText 0.45s ease;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 6px;
            color: var(--purple-main);
        }

        .form-control {
            width: 100%;
            padding: 11px 13px;
            border: 1.5px solid #D8CFE9;
            border-radius: 10px;
            font-size: 14px;
            background-color: #FCFAFF;
            transition: border-color 0.2s ease, box-shadow 0.2s ease, background-color 0.2s ease, transform 0.2s ease;
        }

        .form-control:focus {
            outline: none;
            background-color: var(--bg-white);
            border-color: var(--purple-main);
            box-shadow: 0 0 0 3.5px rgba(245, 197, 24, 0.35);
            transform: translateY(-1px);
        }

        /* Password eye toggle */
        .password-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .password-wrap .form-control {
            padding-right: 44px;
        }

        .toggle-password-btn {
            position: absolute;
            right: 8px;
            top: 50%;
            transform: translateY(-50%);
            width: 32px;
            height: 32px;
            border: none;
            background: transparent;
            color: var(--text-muted);
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: color 0.2s ease, background-color 0.2s ease;
        }

        .toggle-password-btn:hover,
        .toggle-password-btn:focus-visible {
            color: var(--purple-main);
            background-color: rgba(76, 36, 138, 0.08);
            outline: none;
        }

        .toggle-password-btn svg {
            width: 18px;
            height: 18px;
            display: block;
        }

        .btn-submit {
            position: relative;
            overflow: hidden;
            width: 100%;
            background-color: var(--purple-main);
            color: var(--yellow);
            border: 2px solid var(--purple-main);
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 0.3px;
            cursor: pointer;
            margin-top: 6px;
            transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
        }

        .btn-submit::after {
            content: "";
            position: absolute;
            top: 0;
            left: -120%;
            width: 75%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(245, 197, 24, 0.3), transparent);
            transition: left 0.55s ease;
        }

        .btn-submit:hover {
            background-color: var(--purple-hover);
            border-color: var(--purple-hover);
            color: #FFE066;
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(76, 36, 138, 0.26);
        }

        .btn-submit:hover::after {
            left: 130%;
        }

        .btn-submit:active {
            transform: translateY(0);
        }

        .auth-footer {
            margin-top: 18px;
            text-align: center;
            font-size: 13px;
            color: var(--text-muted);
        }

        .auth-footer a {
            color: var(--purple-main);
            font-weight: 800;
            text-decoration: none;
            border-bottom: 2px solid var(--yellow);
            padding-bottom: 1px;
            transition: color 0.2s ease, border-color 0.2s ease;
        }

        .auth-footer a:hover {
            color: var(--purple-hover);
            border-bottom-color: var(--yellow-dark);
        }

        @keyframes cardEnter {
            from {
                opacity: 0;
                transform: translateY(18px) scale(0.985);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @keyframes kcTiltFloat {
            0% {
                transform: rotateY(-22deg) rotateX(12deg) rotateZ(-6deg) translateY(0);
            }
            45% {
                transform: rotateY(158deg) rotateX(-8deg) rotateZ(4deg) translateY(-8px);
            }
            55% {
                transform: rotateY(198deg) rotateX(-8deg) rotateZ(4deg) translateY(-8px);
            }
            100% {
                transform: rotateY(338deg) rotateX(12deg) rotateZ(-6deg) translateY(0);
            }
        }

        @keyframes kcGlareSweep {
            0%, 25% {
                transform: translateX(-115%);
            }
            65%, 100% {
                transform: translateX(125%);
            }
        }

        @keyframes pulseGlow {
            0%, 100% {
                opacity: 0.7;
                transform: translate(-50%, -50%) scale(0.96);
            }
            50% {
                opacity: 1;
                transform: translate(-50%, -50%) scale(1.06);
            }
        }

        @keyframes fadeText {
            from {
                opacity: 0;
                transform: translateY(8px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes shakeAlert {
            0%, 100% { transform: translateX(0); }
            20% { transform: translateX(-6px); }
            40% { transform: translateX(6px); }
            60% { transform: translateX(-4px); }
            80% { transform: translateX(4px); }
        }

        @media (prefers-reduced-motion: reduce) {
            .split-card,
            .kc-3d-card,
            .kc-glare,
            .visual-side::before,
            .visual-pill,
            .visual-title,
            .visual-sub,
            .form-side,
            .alert-error,
            .alert-info,
            .btn-submit::after {
                animation: none !important;
                transition: none !important;
            }
        }

        @media (max-width: 768px) {
            .split-card {
                grid-template-columns: 1fr;
                max-width: 450px;
            }

            .visual-side {
                padding: 28px 20px;
            }

            .kc-3d-stage {
                max-width: 280px;
                margin-bottom: 18px;
            }

            .form-side {
                padding: 28px 24px;
            }
        }
    </style>
</head>
<body>

    <?php require_once __DIR__ . '/../includes/header.php'; ?>

    <main class="main-wrap">
        <div class="split-card">
            <div class="visual-side">
                <!-- TILTED 3D KLICKCARD (card.jpg front & cardback.jpg back) -->
                <div class="kc-3d-stage" id="kcLoginStage" aria-label="Interactive 3D KLICKCard">
                    <div class="kc-3d-card" id="kcLoginCard">
                        <div class="kc-3d-face">
                            <div class="kc-glare"></div>
                            <img src="../assets/img/card.jpg" alt="KLICKCard Front" class="kc-card-img">
                        </div>
                        <div class="kc-3d-face kc-3d-face--back">
                            <div class="kc-glare"></div>
                            <img src="../assets/img/cardback.jpg" alt="KLICKCard Back" class="kc-card-img">
                        </div>
                    </div>
                </div>

                <span class="visual-pill">Member Portal</span>
                <div class="visual-title">KLICK<span>Card</span></div>
                <p class="visual-sub">Log in to access merchant promos, rewards, and your member discounts.</p>
            </div>

            <div class="form-side">
                <h2>Login</h2>
                <p>Enter your account email and password.</p>

                <?php if ($info !== ''): ?>
                    <div class="alert-info"><?= htmlspecialchars($info) ?></div>
                <?php endif; ?>

                <?php if ($error !== ''): ?>
                    <div class="alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="POST" action="">
                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" id="email" name="email" class="form-control" placeholder="juan@example.com" value="<?= htmlspecialchars($prefillEmail) ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <div class="password-wrap">
                            <input type="password" id="password" name="password" class="form-control" placeholder="Enter your password" required>
                            <button type="button" class="toggle-password-btn" id="togglePasswordBtn" aria-label="Show password" aria-pressed="false" title="Show password">
                                <!-- Eye (shown when password is hidden) -->
                                <svg id="iconEyeOpen" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <!-- Eye-off (shown when password is visible) -->
                                <svg id="iconEyeClosed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none;">
                                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7a21.77 21.77 0 0 1 5.06-5.94"></path>
                                    <path d="M9.9 4.24A9.12 9.12 0 0 1 12 5c7 0 11 7 11 7a21.78 21.78 0 0 1-3.17 4.42"></path>
                                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-submit">Login</button>
                </form>

                <div class="auth-footer">
                    Don't have an account yet? <a href="register.php">Register here</a>
                </div>
            </div>
        </div>
    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script>
        // Interactive mouse-tilt for the 3D KLICKCard on Login
        (function () {
            const stage = document.getElementById('kcLoginStage');
            const card = document.getElementById('kcLoginCard');
            if (!stage || !card) return;

            stage.addEventListener('pointermove', function (e) {
                const rect = stage.getBoundingClientRect();
                const x = (e.clientX - rect.left) / rect.width - 0.5;
                const y = (e.clientY - rect.top) / rect.height - 0.5;
                card.style.animation = 'none';
                card.style.transform =
                    'rotateY(' + (x * 38) + 'deg) rotateX(' + (-y * 26) + 'deg) rotateZ(-4deg) translateY(-4px)';
            });

            stage.addEventListener('pointerleave', function () {
                card.style.transform = '';
                card.style.animation = 'kcTiltFloat 6.5s ease-in-out infinite';
            });
        })();

        // Show/hide password toggle
        (function () {
            const input = document.getElementById('password');
            const btn = document.getElementById('togglePasswordBtn');
            const eyeOpen = document.getElementById('iconEyeOpen');
            const eyeClosed = document.getElementById('iconEyeClosed');
            if (!input || !btn || !eyeOpen || !eyeClosed) return;

            btn.addEventListener('click', function () {
                const isHidden = input.type === 'password';
                input.type = isHidden ? 'text' : 'password';
                btn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
                btn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
                btn.setAttribute('title', isHidden ? 'Hide password' : 'Show password');
                eyeOpen.style.display = isHidden ? 'none' : 'block';
                eyeClosed.style.display = isHidden ? 'block' : 'none';
            });
        })();
    </script>

</body>
</html>