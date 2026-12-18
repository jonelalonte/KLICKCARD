<?php
// auth/register.php
ob_start();
session_start();
require_once __DIR__ . '/../config/firebase.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $mobile = trim($_POST['mobile'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($name === '' || $email === '' || $password === '') {
        $error = 'Please fill in all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Password and confirm password do not match.';
    } else {
        // Generate a safe Firebase key from the email address
        $uid = preg_replace('/[^a-z0-9]/', '_', $email);

        // Check if the email is already registered in Firebase
        $existing = firebaseRequest("users/{$uid}", 'GET');
        if ($existing['ok'] && is_array($existing['data']) && !empty($existing['data'])) {
            $error = 'This email address is already registered. Please log in instead.';
        } else {
            // Automatically generate a unique card number and QR payload for the user
            $cardNumber = 'KC-' . date('Y') . '-' . strtoupper(substr(hash('sha256', $uid . '|' . microtime(true)), 0, 6));
            $qrToken = bin2hex(random_bytes(12));
            $qrPayload = "KLICKCard|UID:{$uid}|CARD:{$cardNumber}|TOKEN:{$qrToken}";

            $userData = [
                'uid' => $uid,
                'name' => $name,
                'email' => $email,
                'mobile' => $mobile,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'customer',
                'card_status' => 'pending',
                'card_number' => $cardNumber,
                'qr_token' => $qrToken,
                'qr_payload' => $qrPayload,
                'discount_percent' => 0,
                'created_at' => date('c')
            ];

            $saveRes = firebaseRequest("users/{$uid}", 'PUT', $userData);

            if ($saveRes['ok']) {
                $_SESSION['registered_email'] = $email;
                header('Location: login.php?registered=1');
                ob_end_flush();
                exit;
            } else {
                $status = $saveRes['status'] ?? 0;
                $detail = $saveRes['error'] ?? ($saveRes['data']['error'] ?? 'Check FIREBASE_URL or database rules.');
                $error = "Failed to save to Firebase (HTTP {$status}): {$detail}";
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
    <title>Register Account | KLICKCard</title>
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
            max-width: 920px;
            display: grid;
            grid-template-columns: 0.92fr 1.08fr;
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
            width: 260px;
            height: 260px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(245, 197, 24, 0.24) 0%, rgba(245, 197, 24, 0) 70%);
            top: 42%;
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
            max-width: 300px;
            aspect-ratio: 8 / 5;
            perspective: 1100px;
            margin: 6px auto 22px;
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
            max-width: 265px;
            line-height: 1.55;
            margin: 0;
            animation: fadeText 0.65s ease 0.22s both;
        }

        .form-side {
            background-color: var(--bg-white);
            padding: 34px 36px;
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
            margin: 0 0 16px;
        }

        .alert-error {
            background: #FDECEE;
            color: #C93B4B;
            border: 1px solid #F5C2C7;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 14px;
            animation: shakeAlert 0.42s ease;
        }

        .form-group {
            margin-bottom: 13px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 5px;
            color: var(--purple-main);
        }

        .form-control {
            width: 100%;
            padding: 10px 13px;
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
            margin-top: 16px;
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
                max-width: 240px;
                margin-bottom: 16px;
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
                <div class="kc-3d-stage" id="kcRegisterStage" aria-label="Interactive 3D KLICKCard">
                    <div class="kc-3d-card" id="kcRegisterCard">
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

                <span class="visual-pill">New Member</span>
                <div class="visual-title">KLICK<span>Card</span></div>
                <p class="visual-sub">Create a free account and automatically get your own KLICKCard and QR code.</p>
            </div>

            <div class="form-side">
                <h2>Create Account</h2>
                <p>Register first so you can log in and view your KLICKCard and QR code.</p>

                <?php if ($error !== ''): ?>
                    <div class="alert-error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="POST" action="">
                    <div class="form-group">
                        <label for="name">Full Name</label>
                        <input type="text" id="name" name="name" class="form-control" placeholder="e.g., Juan Dela Cruz" value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" id="email" name="email" class="form-control" placeholder="juan@example.com" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="mobile">Mobile Number (Optional)</label>
                        <input type="text" id="mobile" name="mobile" class="form-control" placeholder="09171234567" value="<?= htmlspecialchars($_POST['mobile'] ?? '') ?>">
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <div class="password-wrap">
                            <input type="password" id="password" name="password" class="form-control" placeholder="Minimum 6 characters" required>
                            <button type="button" class="toggle-password-btn" data-target="password" aria-label="Show password" aria-pressed="false" title="Show password">
                                <svg class="icon-eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="icon-eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none;">
                                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7a21.77 21.77 0 0 1 5.06-5.94"></path>
                                    <path d="M9.9 4.24A9.12 9.12 0 0 1 12 5c7 0 11 7 11 7a21.78 21.78 0 0 1-3.17 4.42"></path>
                                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirm_password">Confirm Password</label>
                        <div class="password-wrap">
                            <input type="password" id="confirm_password" name="confirm_password" class="form-control" placeholder="Re-type password" required>
                            <button type="button" class="toggle-password-btn" data-target="confirm_password" aria-label="Show confirm password" aria-pressed="false" title="Show confirm password">
                                <svg class="icon-eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="icon-eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none;">
                                    <path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7a21.77 21.77 0 0 1 5.06-5.94"></path>
                                    <path d="M9.9 4.24A9.12 9.12 0 0 1 12 5c7 0 11 7 11 7a21.78 21.78 0 0 1-3.17 4.42"></path>
                                    <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-submit">Register Account</button>
                </form>

                <div class="auth-footer">
                    Already have an account? <a href="login.php">Log in here</a>
                </div>
            </div>
        </div>
    </main>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script>
        // Interactive mouse-tilt for the 3D KLICKCard on Register
        (function () {
            const stage = document.getElementById('kcRegisterStage');
            const card = document.getElementById('kcRegisterCard');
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

        // Show/hide password toggles for Password & Confirm Password
        (function () {
            const buttons = document.querySelectorAll('.toggle-password-btn[data-target]');
            buttons.forEach(function (btn) {
                const input = document.getElementById(btn.getAttribute('data-target'));
                const eyeOpen = btn.querySelector('.icon-eye-open');
                const eyeClosed = btn.querySelector('.icon-eye-closed');
                if (!input || !eyeOpen || !eyeClosed) return;

                btn.addEventListener('click', function () {
                    const isHidden = input.type === 'password';
                    const isConfirm = input.id === 'confirm_password';
                    const label = isHidden
                        ? (isConfirm ? 'Hide confirm password' : 'Hide password')
                        : (isConfirm ? 'Show confirm password' : 'Show password');

                    input.type = isHidden ? 'text' : 'password';
                    btn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
                    btn.setAttribute('aria-label', label);
                    btn.setAttribute('title', label);
                    eyeOpen.style.display = isHidden ? 'none' : 'block';
                    eyeClosed.style.display = isHidden ? 'block' : 'none';
                });
            });
        })();
    </script>

</body>
</html>