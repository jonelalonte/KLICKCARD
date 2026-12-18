<?php
// admin/set-discount.php
session_start();
require_once __DIR__ . '/../config/firebase.php';

$message = '';
$error = '';

// 1. I-save ang default % OFF setting ni Admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_discount'])) {
    $newPercent = isset($_POST['discount_percent']) ? (float) $_POST['discount_percent'] : 0;
    if ($newPercent < 0 || $newPercent > 90) {
        $error = 'Ang % OFF ay dapat nasa pagitan ng 0% at 90%.';
    } else {
        $res = firebaseRequest('settings', 'PATCH', [
            'default_card_discount' => $newPercent,
            'updated_at' => date('c')
        ]);
        if ($res['ok']) {
            $message = "Na-update na ang product discount sa {$newPercent}% OFF para sa mga cardholders!";
        } else {
            $error = 'Hindi na-save ang % OFF setting sa Firebase.';
        }
    }
}

// 2. I-approve ang card ng user at mag-set ng custom % OFF (kung gusto ni Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_user_card'])) {
    $targetUserId = trim($_POST['target_user_id'] ?? '');
    $customDiscount = isset($_POST['user_discount_percent']) ? (float) $_POST['user_discount_percent'] : getDefaultDiscountPercent();

    if ($targetUserId !== '') {
        $res = firebaseRequest("users/{$targetUserId}", 'PATCH', [
            'card_status' => 'active',
            'discount_percent' => max(0, min(90, $customDiscount)),
            'approved_at' => date('c')
        ]);
        if ($res['ok']) {
            $message = "Approved na ang card ni {$targetUserId} na may {$customDiscount}% OFF!";
        } else {
            $error = 'Hindi na-approve ang card ng user.';
        }
    }
}

$currentDiscount = getDefaultDiscountPercent();
$usersRes = firebaseRequest('users', 'GET');
$users = ($usersRes['ok'] && is_array($usersRes['data'])) ? $usersRes['data'] : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin % OFF &amp; Card Approval | KLICK MO</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand">
                <div class="brand-badge">AD</div>
                <div class="brand-text">
                    <h1>KLICK MO ADMIN</h1>
                    <span>% OFF DISCOUNT &amp; CARD CONTROL</span>
                </div>
            </div>
            <nav class="nav-tabs">
                <a href="../customer/index.php" class="nav-link">View Shop</a>
                <a href="set-discount.php" class="nav-link active">% OFF Settings</a>
            </nav>
        </div>
    </header>

    <main class="container">
        <?php if ($message): ?>
            <div style="padding:12px; background:#E8F6EE; color:#1E7E4B; border-radius:8px; margin-bottom:16px; font-weight:700;">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div style="padding:12px; background:#FDECEE; color:#C93B4B; border-radius:8px; margin-bottom:16px; font-weight:700;">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <div class="generator-grid">
            <!-- SET GLOBAL % OFF -->
            <section class="card">
                <div class="card-header">
                    <h3>Set Product % OFF for Cardholders</h3>
                </div>
                <form method="POST">
                    <div class="form-group">
                        <label for="discount_percent">Discount Percentage (% OFF)</label>
                        <input type="number" step="0.5" min="0" max="90" id="discount_percent" name="discount_percent" class="form-control" value="<?= htmlspecialchars((string)$currentDiscount) ?>" required>
                    </div>
                    <button type="submit" name="save_discount" class="btn-gold" style="width:100%;">Save % OFF Setting</button>
                </form>
            </section>

            <!-- APPROVE USER CARDS -->
            <section class="card">
                <div class="card-header">
                    <h3>Users &amp; Card Approvals</h3>
                </div>
                <?php if (empty($users)): ?>
                    <p>Wala pang user records sa Firebase <code>/users</code>.</p>
                <?php else: ?>
                    <?php foreach ($users as $uid => $u): ?>
                        <div style="padding:12px; border:1px solid #E4DFF0; border-radius:10px; margin-bottom:10px; background:#FAF8FE;">
                            <strong><?= htmlspecialchars($u['name'] ?? $uid) ?></strong> (<?= htmlspecialchars($u['email'] ?? '') ?>)<br>
                            <span style="font-size:12px;">
                                Status: <strong><?= htmlspecialchars($u['card_status'] ?? 'none') ?></strong> |
                                Card: <strong><?= htmlspecialchars($u['card_number'] ?? '-') ?></strong>
                            </span>
                            <form method="POST" style="display:flex; gap:8px; margin-top:8px; align-items:center;">
                                <input type="hidden" name="target_user_id" value="<?= htmlspecialchars((string)$uid) ?>">
                                <input type="number" step="0.5" min="0" max="90" name="user_discount_percent" class="form-control" style="max-width:110px;" value="<?= htmlspecialchars((string)($u['discount_percent'] ?? $currentDiscount)) ?>">
                                <button type="submit" name="approve_user_card" class="btn-primary" style="padding:9px 14px; font-size:12px; width:auto;">Approve / Set %</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>