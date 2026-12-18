
<?php
// =====================================================
// KLICKCARD — CUSTOMER MEMBER PROFILE
// File: customer/profile.php
// =====================================================

ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/firebase.php';

// =====================================================
// AUTHENTICATION
// =====================================================

if (empty($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$uid = trim((string) $_SESSION['user_id']);
$email = strtolower(trim((string) ($_SESSION['user_email'] ?? '')));

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function moneyValue($value): float
{
    if (is_numeric($value)) {
        return (float) $value;
    }

    if (is_string($value)) {
        $value = str_replace([',', '₱', 'PHP', ' '], '', $value);
        return is_numeric($value) ? (float) $value : 0;
    }

    return 0;
}

function normalizeIdentifier($value): string
{
    if (!is_scalar($value)) {
        return '';
    }

    return strtolower(trim((string) $value));
}

function transactionBelongsToUser(array $tx, string $uid, string $email): bool
{
    $identifiers = [];

    $fields = [
        'user_id',
        'uid',
        'customer_id',
        'customer_uid',
        'member_id',
        'member_uid',
        'user_uid',
        'customer_email',
        'email',
        'member_email'
    ];

    foreach ($fields as $field) {
        if (isset($tx[$field]) && is_scalar($tx[$field])) {
            $identifiers[] = normalizeIdentifier($tx[$field]);
        }
    }

    // Support nested customer/user/member objects.
    foreach (['customer', 'user', 'member'] as $group) {
        if (!empty($tx[$group]) && is_array($tx[$group])) {
            foreach ([
                'uid',
                'user_id',
                'customer_id',
                'id',
                'email'
            ] as $field) {
                if (isset($tx[$group][$field])) {
                    $identifiers[] = normalizeIdentifier($tx[$group][$field]);
                }
            }
        }
    }

    $uid = normalizeIdentifier($uid);
    $email = normalizeIdentifier($email);

    foreach ($identifiers as $identifier) {
        if ($identifier === '') {
            continue;
        }

        if ($identifier === $uid) {
            return true;
        }

        if ($email !== '' && $identifier === $email) {
            return true;
        }
    }

    return false;
}

function getTransactionDate($value): string
{
    if ($value === null || $value === '') {
        return '';
    }

    if (is_numeric($value)) {
        $timestamp = (int) $value;

        // Support milliseconds timestamps.
        if ($timestamp > 9999999999) {
            $timestamp = (int) ($timestamp / 1000);
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    $timestamp = strtotime((string) $value);

    return $timestamp !== false
        ? date('Y-m-d H:i:s', $timestamp)
        : '';
}

// =====================================================
// DEFAULT USER PROFILE
// =====================================================

$user = [
    'uid' => $uid,
    'name' => (string) ($_SESSION['user_name'] ?? 'KLICKCard Member'),
    'email' => $email,
    'mobile' => '',
    'role' => (string) ($_SESSION['user_role'] ?? 'customer'),
    'card_status' => (string) ($_SESSION['card_status'] ?? 'none'),
    'kyc_status' => (string) ($_SESSION['kyc_status'] ?? 'unverified'),
    'kyc_id' => '',
    'card_number' => '',
    'qr_token' => '',
    'qr_payload' => '',
    'discount_percent' => 0,
    'created_at' => ''
];

// =====================================================
// FETCH USER FROM FIREBASE
// =====================================================

$userRes = firebaseRequest("users/{$uid}", 'GET');

$dbUser = [];

if (
    is_array($userRes) &&
    !empty($userRes['ok']) &&
    is_array($userRes['data'])
) {
    $dbUser = $userRes['data'];

    $user['name'] = (string) ($dbUser['name'] ?? $user['name']);
    $user['email'] = (string) ($dbUser['email'] ?? $user['email']);
    $user['mobile'] = (string) ($dbUser['mobile'] ?? '');
    $user['role'] = (string) ($dbUser['role'] ?? $user['role']);
    $user['card_status'] = (string) ($dbUser['card_status'] ?? $user['card_status']);

    $rawKyc = $dbUser['kyc_status']
        ?? $dbUser['kyc']
        ?? $dbUser['verification_status']
        ?? $user['kyc_status'];

    $user['kyc_status'] = is_array($rawKyc)
        ? (string) ($rawKyc['status'] ?? 'pending')
        : (string) $rawKyc;

    $user['kyc_id'] = (string) (
        $dbUser['kyc_id'] ?? $dbUser['reference_no'] ?? ''
    );

    $user['card_number'] = (string) ($dbUser['card_number'] ?? '');
    $user['qr_token'] = (string) ($dbUser['qr_token'] ?? '');
    $user['qr_payload'] = (string) ($dbUser['qr_payload'] ?? '');
    $user['discount_percent'] = (float) ($dbUser['discount_percent'] ?? 0);
    $user['created_at'] = (string) ($dbUser['created_at'] ?? '');
}

// =====================================================
// GENERATE CARD AND QR INFORMATION IF MISSING
// =====================================================

$needsQrSave = false;

if ($user['card_number'] === '') {
    $user['card_number'] = 'KC-' . date('Y') . '-'
        . strtoupper(substr(hash('sha256', $uid), 0, 6));

    $needsQrSave = true;
}

if ($user['qr_token'] === '') {
    $user['qr_token'] = substr(
        hash('sha256', $uid . '|' . $user['card_number']),
        0,
        24
    );

    $needsQrSave = true;
}

if ($user['qr_payload'] === '') {
    $user['qr_payload'] = "KLICKCard|UID:{$uid}|CARD:{$user['card_number']}|TOKEN:{$user['qr_token']}";

    $needsQrSave = true;
}

if ($needsQrSave && !empty($dbUser)) {
    firebaseRequest("users/{$uid}", 'PATCH', [
        'card_number' => $user['card_number'],
        'qr_token' => $user['qr_token'],
        'qr_payload' => $user['qr_payload']
    ]);
}

$_SESSION['user_name'] = $user['name'];
$_SESSION['card_status'] = $user['card_status'];
$_SESSION['kyc_status'] = $user['kyc_status'];
$_SESSION['discount_percent'] = $user['discount_percent'];

// =====================================================
// TRANSACTION HISTORY
// =====================================================

$allTxRes = firebaseRequest('transactions', 'GET');

$userTransactions = [];
$usageCountByUid = [];
$totalSavedByUid = [];
$savingsByMonth = [];

$transactionError = '';

if (!is_array($allTxRes) || empty($allTxRes['ok'])) {
    $transactionError = 'Unable to retrieve transactions from Firebase. Please check your connection and Firebase configuration.';
} elseif (is_array($allTxRes['data'] ?? null)) {

    foreach ($allTxRes['data'] as $txId => $tx) {

        if (!is_array($tx)) {
            continue;
        }

        // Identify the transaction owner.
        $txUid = '';

        foreach ([
            'user_id',
            'uid',
            'customer_id',
            'customer_uid',
            'member_id',
            'member_uid'
        ] as $field) {
            if (!empty($tx[$field])) {
                $txUid = normalizeIdentifier($tx[$field]);
                break;
            }
        }

        // Amount aliases.
        $amount = moneyValue(
            $tx['amount']
            ?? $tx['original_amount']
            ?? $tx['gross_amount']
            ?? $tx['subtotal']
            ?? $tx['total_amount']
            ?? 0
        );

        $discPct = moneyValue(
            $tx['discount_percent']
            ?? $tx['discount_rate']
            ?? $tx['discount']
            ?? 0
        );

        $savedAmt = moneyValue(
            $tx['discount_amount']
            ?? $tx['saved_amount']
            ?? $tx['savings']
            ?? 0
        );

        if ($savedAmt <= 0 && $discPct > 0) {
            $savedAmt = round($amount * ($discPct / 100), 2);
        }

        $finalAmt = moneyValue(
            $tx['final_amount']
            ?? $tx['net_amount']
            ?? $tx['paid_amount']
            ?? $tx['total_paid']
            ?? 0
        );

        if ($finalAmt <= 0 && $amount > 0) {
            $finalAmt = max(0, $amount - $savedAmt);
        }

        // Merchant information.
        $merchant = (string) (
            $tx['merchant_name']
            ?? $tx['merchant']
            ?? $tx['business_name']
            ?? $tx['store_name']
            ?? 'Partner Merchant'
        );

        // Date information.
        $createdAt = getTransactionDate(
            $tx['created_at']
            ?? $tx['timestamp']
            ?? $tx['transaction_date']
            ?? $tx['date']
            ?? $tx['createdAt']
            ?? ''
        );

        // Count transactions for leaderboard.
        if ($txUid !== '') {
            $usageCountByUid[$txUid] =
                ($usageCountByUid[$txUid] ?? 0) + 1;

            $totalSavedByUid[$txUid] =
                ($totalSavedByUid[$txUid] ?? 0) + $savedAmt;
        }

        // IMPORTANT: Match using multiple supported identifiers.
        if (!transactionBelongsToUser($tx, $uid, $user['email'])) {
            continue;
        }

        $userTransactions[] = [
            'id' => (string) ($tx['id'] ?? $txId),
            'merchant' => $merchant,
            'amount' => $amount,
            'discount_percent' => $discPct,
            'saved_amount' => $savedAmt,
            'final_amount' => $finalAmt,
            'status' => (string) ($tx['status'] ?? 'Completed'),
            'created_at' => $createdAt
        ];

        if ($createdAt !== '') {
            $mk = date('Y-m', strtotime($createdAt));

            $savingsByMonth[$mk] =
                ($savingsByMonth[$mk] ?? 0) + $savedAmt;
        }
    }
}

// =====================================================
// SORT TRANSACTIONS
// =====================================================

usort($userTransactions, static function ($a, $b) {
    return strcmp($b['created_at'], $a['created_at']);
});

ksort($savingsByMonth);

$chartLabels = [];
$chartSavings = [];

foreach ($savingsByMonth as $ym => $value) {
    $dt = DateTime::createFromFormat('Y-m', $ym);

    $chartLabels[] = $dt ? $dt->format('M Y') : $ym;
    $chartSavings[] = round((float) $value, 2);
}

// =====================================================
// NOTIFICATIONS
// =====================================================

$notifications = [];

if ($user['discount_percent'] > 0) {
    $notifications[] = [
        'title' => 'Active Member Discount Rate',
        'message' => "You have a {$user['discount_percent']}% merchant discount privilege on your KLICKCard.",
        'badge' => $user['discount_percent'] . '% OFF',
        'time' => 'Current Privilege'
    ];
}

foreach (array_slice($userTransactions, 0, 4) as $recentTx) {

    if ($recentTx['discount_percent'] > 0) {

        $formattedTime = $recentTx['created_at'] !== ''
            ? date('M d, Y h:i A', strtotime($recentTx['created_at']))
            : 'Recent Transaction';

        $notifications[] = [
            'title' => "Discount from {$recentTx['merchant']}",
            'message' => "{$recentTx['merchant']} applied a {$recentTx['discount_percent']}% discount. You saved ₱" . number_format($recentTx['saved_amount'], 2) . ".",
            'badge' => $recentTx['discount_percent'] . '% SAVED',
            'time' => $formattedTime
        ];
    }
}

// =====================================================
// TOP MEMBERS
// =====================================================

$allUsersRes = firebaseRequest('users', 'GET');
$topMembers = [];

if (
    is_array($allUsersRes) &&
    !empty($allUsersRes['ok']) &&
    is_array($allUsersRes['data'])
) {

    foreach ($allUsersRes['data'] as $memberKey => $m) {

        if (!is_array($m)) {
            continue;
        }

        $role = strtolower((string) ($m['role'] ?? 'customer'));

        if (in_array($role, ['admin', 'superadmin', 'super_admin'], true)) {
            continue;
        }

        $mUid = normalizeIdentifier($m['uid'] ?? $memberKey);

        $txCount = $usageCountByUid[$mUid] ?? (int) ($m['card_uses'] ?? 0);
        $savedTotal = $totalSavedByUid[$mUid] ?? (float) ($m['total_saved'] ?? 0);

        $mStatus = strtolower(
            (string) ($m['card_status'] ?? $m['status'] ?? 'none')
        );

        $mName = trim((string) (
            $m['name'] ?? $m['full_name'] ?? $m['email'] ?? 'KLICKCard Member'
        ));

        $topMembers[] = [
            'uid' => $mUid,
            'name' => $mName !== '' ? $mName : 'KLICKCard Member',
            'card_status' => $mStatus,
            'uses' => $txCount,
            'saved' => $savedTotal,
            'discount_percent' => (int) ($m['discount_percent'] ?? 0)
        ];
    }
}

usort($topMembers, static function ($a, $b) {
    if ($b['uses'] !== $a['uses']) {
        return $b['uses'] <=> $a['uses'];
    }

    if ($b['saved'] != $a['saved']) {
        return $b['saved'] <=> $a['saved'];
    }

    return strcasecmp($a['name'], $b['name']);
});

$topMembers = array_slice($topMembers, 0, 10);

// =====================================================
// SUMMARY
// =====================================================

$cardStatus = strtolower(trim($user['card_status']));

$isActiveCard = in_array(
    $cardStatus,
    ['active', 'approved'],
    true
);

$kycStatusClean = strtolower(trim($user['kyc_status']));
$kycLabel = strtoupper($kycStatusClean ?: 'UNVERIFIED');

$copyKycText = 'KYC Status: ' . $kycLabel
    . ' | Card: ' . $user['card_number']
    . ($user['kyc_id'] !== '' ? ' | Ref: ' . $user['kyc_id'] : '');

$displayCardNo = $user['card_number'];

$totalUserSavings = array_sum(array_column($userTransactions, 'saved_amount'));
$totalGrossSpend = array_sum(array_column($userTransactions, 'amount'));
$totalNetSpend = array_sum(array_column($userTransactions, 'final_amount'));

$klickPoints = (int) ($dbUser['klick_points'] ?? round($totalUserSavings * 10));
$klickCoins = (float) ($dbUser['klick_coins'] ?? round($totalUserSavings * 0.25, 2));

$memberTier = $isActiveCard
    ? 'PURPLE MEMBER'
    : strtoupper($cardStatus === 'none' ? 'STARTER MEMBER' : $cardStatus);

$initials = strtoupper(substr($user['name'] ?: 'M', 0, 1));

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Member Hub | KLICKCard</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

    <style>
        :root {
            --surface: #fff;
            --canvas: #f5f2fc;
            --ink: #19112b;
            --muted: #655b7a;
            --line: #e4dcf7;
            --brand: #6d28d9;
            --brand-dark: #4c1d95;
            --brand-soft: #ede9fe;
            --gold: #facc15;
        }

        * {
            box-sizing: border-box;
        }

        html, body {
            max-width: 100%;
            overflow-x: hidden;
            background: var(--canvas);
            color: var(--ink);
            font-family: 'Segoe UI', system-ui, sans-serif;
        }

        .bento-card {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 1.25rem;
            box-shadow: 0 4px 20px rgba(41,17,84,.04);
            overflow: hidden;
        }

        .hero-member-card {
            background: linear-gradient(135deg,#240c4e 0%,#4c1d95 55%,#6d28d9 100%);
            color: white;
            border-radius: 1.5rem;
            box-shadow: 0 14px 32px rgba(59,17,133,.18);
            overflow: hidden;
        }

        .avatar-badge {
            width: 48px;
            height: 48px;
            border-radius: 14px;
            background: var(--gold);
            color: var(--ink);
            font-weight: 900;
            font-size: 1.15rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .full-card-frame {
            position: relative;
            width: 100%;
            aspect-ratio: 16 / 10;
            border-radius: 1.1rem;
            overflow: hidden;
            border: 2px solid var(--gold);
            box-shadow: 0 12px 26px rgba(10,4,24,.4);
            background: #1a093b;
        }

        .full-card-img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .full-card-footer-strip {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            padding: .55rem .85rem;
            background: rgba(18,7,41,.82);
            backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .5rem;
        }

        .metric-label {
            font-size: .78rem;
            font-weight: 600;
            color: var(--muted);
        }

        .metric-value {
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--ink);
            letter-spacing: -.02em;
        }

        .btn-km-gold {
            background: linear-gradient(180deg,#fde047,#facc15)!important;
            color: #19112b!important;
            border: 1px solid #ca8a04!important;
            font-weight: 700!important;
            border-radius: .7rem!important;
        }

        .btn-km-purple {
            background: linear-gradient(180deg,#7c3aed,#5b21b6)!important;
            color: white!important;
            border: 1px solid #4c1d95!important;
            font-weight: 700!important;
            border-radius: .7rem!important;
        }

        .btn-km-light {
            background: white!important;
            color: #3b0764!important;
            border: 1.5px solid white!important;
            font-weight: 700!important;
            border-radius: .7rem!important;
        }

        .chip-purple {
            background: var(--brand-soft);
            color: var(--brand-dark);
            font-weight: 700;
        }

        .chip-gold {
            background: var(--gold);
            color: var(--ink);
            font-weight: 800;
        }

        .alert-item,
        .leader-row {
            background: #faf8ff;
            border: 1px solid var(--line);
            border-radius: .9rem;
            padding: .8rem .95rem;
        }

        .leader-row.is-me {
            background: #fef9c3;
            border-color: #eab308;
        }

        .wrap-any {
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .hub-table thead th {
            background: var(--brand-soft);
            color: var(--brand-dark);
            font-size: .74rem;
            text-transform: uppercase;
            letter-spacing: .04em;
            border-bottom: 1px solid var(--line);
            white-space: nowrap;
        }

        .hub-toast {
            position: fixed;
            right: 20px;
            bottom: 20px;
            z-index: 2000;
            background: var(--ink);
            color: var(--gold);
            border: 1px solid var(--gold);
            border-radius: .75rem;
            padding: .6rem 1rem;
            font-size: .82rem;
            font-weight: 700;
            box-shadow: 0 10px 25px rgba(0,0,0,.22);
            opacity: 0;
            pointer-events: none;
            transition: opacity .2s;
        }

        .hub-toast.show {
            opacity: 1;
        }

        .empty-icon {
            width: 55px;
            height: 55px;
            background: var(--brand-soft);
            color: var(--brand);
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 18px;
            font-size: 1.5rem;
            margin: auto auto 12px;
        }

        @media(max-width:576px) {
            .hero-member-card {
                padding: 1.1rem!important;
            }

            .metric-value {
                font-size: 1.25rem;
            }

            .bento-card {
                border-radius: 1rem;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/header.php'; ?>

<main class="py-4 pb-5">
<div class="container-xl">

    <!-- MEMBER CARD -->
    <section id="overview" class="hero-member-card p-4 p-lg-5 mb-4">
        <div class="row g-4 align-items-center">

            <div class="col-12 col-lg-7">

                <div class="d-flex align-items-center gap-3 mb-3">

                    <div class="avatar-badge">
                        <?= h($initials) ?>
                    </div>

                    <div class="min-w-0">
                        <div class="d-flex flex-wrap gap-2 mb-1">

                            <span class="badge rounded-pill chip-gold">
                                <?= h($memberTier) ?>
                            </span>

                            <span class="badge rounded-pill bg-white text-dark">
                                <?= $isActiveCard ? 'ACTIVE CARD' : h(strtoupper($cardStatus)) ?>
                            </span>

                            <span class="badge rounded-pill bg-dark text-warning border border-warning">
                                KYC: <?= h($kycLabel) ?>
                            </span>

                        </div>

                        <h1 class="h3 fw-bold mb-0 wrap-any">
                            <?= h($user['name']) ?>
                        </h1>
                    </div>
                </div>

                <p class="text-light mb-4 wrap-any">
                    Card No:
                    <strong class="text-warning"><?= h($displayCardNo) ?></strong>

                    <?php if ($user['email'] !== ''): ?>
                        &bull; <?= h($user['email']) ?>
                    <?php endif; ?>
                </p>

                <div class="d-flex flex-wrap gap-2">

                    <a href="../index.php#merchants"
                       class="btn btn-km-gold btn-sm px-3 py-2">
                        Explore Merchants
                    </a>

                    <a href="#activity-section"
                       class="btn btn-km-light btn-sm px-3 py-2">
                        View Transactions
                    </a>

                    <button type="button"
                            class="btn btn-km-purple btn-sm px-3 py-2"
                            id="btnCopyKyc"
                            data-kyc="<?= h($copyKycText) ?>">
                        Copy KYC
                    </button>

                </div>
            </div>

            <div id="card-section" class="col-12 col-lg-5">

                <div class="full-card-frame">

                    <img src="../assets/img/card.jpg"
                         alt="KLICKCard"
                         class="full-card-img">

                    <div class="full-card-footer-strip">

                        <span class="small fw-bold text-warning text-truncate">
                            <?= h($displayCardNo) ?>
                        </span>

                        <button type="button"
                                class="btn btn-km-gold btn-sm py-1 px-2"
                                id="btnCopyCard">
                            Copy Card
                        </button>

                    </div>
                </div>
            </div>

        </div>
    </section>

    <?php if (!$isActiveCard): ?>
        <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4">
            <strong>Notice:</strong>
            Your card status is currently
            <strong><?= h(strtoupper($cardStatus ?: 'NONE')) ?></strong>.
            Please contact support or an administrator if your card needs activation.
        </div>
    <?php endif; ?>

    <!-- KPI CARDS -->
    <section class="row g-3 mb-4">

        <div class="col-6 col-xl-3">
            <div class="bento-card p-3 p-md-4 h-100">
                <div class="metric-label">Total Savings</div>
                <div class="metric-value mt-1">
                    ₱<?= number_format($totalUserSavings, 2) ?>
                </div>
                <div class="small text-muted mt-1">
                    Gross ₱<?= number_format($totalGrossSpend, 2) ?>
                    → Net ₱<?= number_format($totalNetSpend, 2) ?>
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="bento-card p-3 p-md-4 h-100">
                <div class="metric-label">Card Uses</div>
                <div class="metric-value mt-1">
                    <?= count($userTransactions) ?>
                </div>
                <div class="small text-muted mt-1">Recorded checkouts</div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="bento-card p-3 p-md-4 h-100">
                <div class="metric-label">Discount Rate</div>
                <div class="metric-value mt-1">
                    <?= (int) $user['discount_percent'] ?>%
                </div>
                <div class="small text-muted mt-1">Assigned privilege</div>
            </div>
        </div>

        <div class="col-6 col-xl-3">
            <div class="bento-card p-3 p-md-4 h-100">
                <div class="metric-label">KlickPoints & Coins</div>
                <div class="metric-value mt-1">
                    <?= number_format($klickPoints) ?>
                    <span class="fs-6 fw-semibold text-muted">KP</span>
                </div>
                <div class="small text-muted mt-1">
                    <?= number_format($klickCoins, 2) ?> KlickCoins
                </div>
            </div>
        </div>

    </section>

    <!-- MAIN CONTENT -->
    <div class="row g-4">

        <div class="col-12 col-xl-8">

            <div class="d-flex flex-column gap-4">

                <!-- SAVINGS CHART -->
                <section class="bento-card p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div>
                            <h2 class="h6 fw-bold mb-0">Savings Trend</h2>
                            <div class="small text-muted">
                                Monthly discount savings overview
                            </div>
                        </div>

                        <span class="badge rounded-pill chip-purple">
                            Monthly
                        </span>
                    </div>

                    <div style="position:relative;height:220px;width:100%;">
                        <canvas id="savingsTrendChart"></canvas>
                    </div>

                </section>

                <!-- TRANSACTION HISTORY -->
                <section id="activity-section" class="bento-card p-4">

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">

                        <div>
                            <h2 class="h6 fw-bold mb-0">
                                Transactions (<?= count($userTransactions) ?>)
                            </h2>

                            <div class="small text-muted">
                                History of your discounts and net payments
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2">

                            <select id="filterTx"
                                    class="form-select form-select-sm rounded-3"
                                    style="width:auto;">

                                <option value="all">All</option>
                                <option value="discounted">With Discount</option>
                                <option value="none">No Discount</option>

                            </select>

                            <button type="button"
                                    class="btn btn-km-purple btn-sm px-3"
                                    id="btnExportCsv">
                                Export CSV
                            </button>

                        </div>
                    </div>

                    <input type="search"
                           id="searchTx"
                           class="form-control form-control-sm rounded-3 mb-3"
                           placeholder="Search merchant or transaction ID...">

                    <?php if ($transactionError !== ''): ?>
                        <div class="alert alert-danger small">
                            <?= h($transactionError) ?>
                        </div>
                    <?php endif; ?>

                    <div class="table-responsive">

                        <table class="table table-hover align-middle hub-table mb-0"
                               id="txHistoryTable">

                            <thead>
                                <tr>
                                    <th>Merchant</th>
                                    <th>Date</th>
                                    <th>Original</th>
                                    <th>Discount</th>
                                    <th>Final</th>
                                    <th>Status</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if (empty($userTransactions)): ?>

                                <tr>
                                    <td colspan="6" class="text-center py-5">

                                        <div class="empty-icon">
                                            ₱
                                        </div>

                                        <div class="fw-bold text-dark">
                                            No Transactions Yet
                                        </div>

                                        <div class="small text-muted mt-1">
                                            Your completed KLICKCard transactions
                                            will appear here.
                                        </div>

                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($userTransactions as $tx):

                                    $discKind = $tx['saved_amount'] > 0
                                        ? 'discounted'
                                        : 'none';

                                    $shortDate = $tx['created_at'] !== ''
                                        ? date('M d, Y', strtotime($tx['created_at']))
                                        : '—';

                                    $csvRow = [
                                        $tx['id'],
                                        $tx['merchant'],
                                        $shortDate,
                                        number_format($tx['amount'], 2, '.', ''),
                                        number_format($tx['saved_amount'], 2, '.', ''),
                                        number_format($tx['final_amount'], 2, '.', ''),
                                        $tx['status']
                                    ];

                                ?>

                                    <tr class="tx-entry"
                                        data-kind="<?= h($discKind) ?>"
                                        data-search="<?= h(strtolower($tx['merchant'] . ' ' . $tx['id'] . ' ' . $shortDate)) ?>"
                                        data-csv="<?= h(json_encode($csvRow)) ?>">

                                        <td>
                                            <div class="fw-semibold small">
                                                <?= h($tx['merchant']) ?>
                                            </div>

                                            <div class="text-muted"
                                                 style="font-size:.72rem;">
                                                <?= h($tx['id']) ?>
                                            </div>
                                        </td>

                                        <td class="small">
                                            <?= h($shortDate) ?>
                                        </td>

                                        <td class="small">
                                            ₱<?= number_format($tx['amount'], 2) ?>
                                        </td>

                                        <td class="small fw-semibold text-success">

                                            -₱<?= number_format($tx['saved_amount'], 2) ?>

                                            <?php if ($tx['discount_percent'] > 0): ?>
                                                <span class="badge rounded-pill chip-gold ms-1">
                                                    <?= (int) $tx['discount_percent'] ?>%
                                                </span>
                                            <?php endif; ?>

                                        </td>

                                        <td class="small fw-bold">
                                            ₱<?= number_format($tx['final_amount'], 2) ?>
                                        </td>

                                        <td>
                                            <span class="badge rounded-pill chip-purple">
                                                <?= h($tx['status']) ?>
                                            </span>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                            </tbody>
                        </table>
                    </div>

                </section>

            </div>
        </div>

        <!-- RIGHT SIDEBAR -->
        <div class="col-12 col-xl-4">

            <div class="d-flex flex-column gap-4">

                <!-- DISCOUNT ALERTS -->
                <section class="bento-card p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <h2 class="h6 fw-bold mb-0">
                            Discount Alerts
                        </h2>

                        <span class="badge rounded-pill chip-gold">
                            <?= count($notifications) ?>
                        </span>

                    </div>

                    <?php if (empty($notifications)): ?>

                        <p class="small text-muted mb-0">
                            No discount alerts yet.
                        </p>

                    <?php else: ?>

                        <div class="d-flex flex-column gap-2">

                            <?php foreach ($notifications as $n): ?>

                                <div class="alert-item">

                                    <div class="d-flex justify-content-between align-items-start gap-2">

                                        <div class="fw-semibold small wrap-any">
                                            <?= h($n['title']) ?>
                                        </div>

                                        <span class="badge rounded-pill chip-purple">
                                            <?= h($n['badge']) ?>
                                        </span>

                                    </div>

                                    <div class="small text-muted mt-1 wrap-any">
                                        <?= h($n['message']) ?>
                                    </div>

                                    <div class="text-muted mt-1"
                                         style="font-size:.7rem;">
                                        <?= h($n['time']) ?>
                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </section>

                <!-- TOP MEMBERS -->
                <section id="leaderboard-section" class="bento-card p-4">

                    <div class="d-flex justify-content-between align-items-center mb-3">

                        <h2 class="h6 fw-bold mb-0">
                            Top Members
                        </h2>

                        <span class="badge rounded-pill chip-purple">
                            Top <?= count($topMembers) ?>
                        </span>

                    </div>

                    <?php if (empty($topMembers)): ?>

                        <p class="small text-muted mb-0">
                            No member leaderboard data available.
                        </p>

                    <?php else: ?>

                        <div class="d-flex flex-column gap-2">

                            <?php foreach ($topMembers as $i => $tm):

                                $isCurrent = (
                                    $tm['uid'] === normalizeIdentifier($uid)
                                );

                            ?>

                                <div class="leader-row <?= $isCurrent ? 'is-me' : '' ?> d-flex justify-content-between align-items-center gap-2">

                                    <div class="min-w-0">

                                        <div class="small fw-bold text-truncate">

                                            #<?= $i + 1 ?>
                                            <?= h($tm['name']) ?>

                                            <?php if ($isCurrent): ?>
                                                <span class="badge rounded-pill chip-purple ms-1">
                                                    YOU
                                                </span>
                                            <?php endif; ?>

                                        </div>

                                        <div class="text-muted"
                                             style="font-size:.72rem;">

                                            <?= (int) $tm['uses'] ?> uses
                                            &bull;
                                            Saved ₱<?= number_format((float) $tm['saved'], 2) ?>

                                        </div>

                                    </div>

                                    <?php if ($tm['discount_percent'] > 0): ?>

                                        <span class="badge rounded-pill chip-gold">
                                            <?= (int) $tm['discount_percent'] ?>%
                                        </span>

                                    <?php endif; ?>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                </section>

            </div>
        </div>

    </div>

</div>
</main>

<div class="hub-toast" id="hubToast"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
(function () {

    const toastEl = document.getElementById('hubToast');
    let toastTimer = null;

    function showToast(msg) {
        if (!toastEl) return;

        toastEl.textContent = msg;
        toastEl.classList.add('show');

        if (toastTimer) {
            clearTimeout(toastTimer);
        }

        toastTimer = setTimeout(() => {
            toastEl.classList.remove('show');
        }, 2200);
    }

    // =================================================
    // COPY TEXT
    // =================================================

    async function copyText(text, successMsg) {

        if (!text) return;

        try {

            if (navigator.clipboard && navigator.clipboard.writeText) {

                await navigator.clipboard.writeText(text);

            } else {

                const ta = document.createElement('textarea');

                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';

                document.body.appendChild(ta);

                ta.select();
                document.execCommand('copy');

                document.body.removeChild(ta);
            }

            showToast(successMsg);

        } catch (error) {

            showToast('Unable to copy to clipboard.');

        }
    }

    document.getElementById('btnCopyCard')?.addEventListener('click', () => {

        copyText(
            <?= json_encode($displayCardNo) ?>,
            'Card number copied!'
        );

    });

    document.getElementById('btnCopyKyc')?.addEventListener('click', (e) => {

        const value = e.currentTarget.getAttribute('data-kyc') || '';

        copyText(value, 'KYC details copied!');

    });

    // =================================================
    // TRANSACTION SEARCH AND FILTER
    // =================================================

    const filterSelect = document.getElementById('filterTx');
    const searchInput = document.getElementById('searchTx');

    const rows = Array.from(
        document.querySelectorAll('#txHistoryTable tbody tr.tx-entry')
    );

    function applyTxFilter() {

        const kind = filterSelect ? filterSelect.value : 'all';

        const query = searchInput
            ? searchInput.value.trim().toLowerCase()
            : '';

        rows.forEach(row => {

            const rowKind = row.getAttribute('data-kind') || 'none';
            const searchData = row.getAttribute('data-search') || '';

            const matchKind =
                kind === 'all' || kind === rowKind;

            const matchQuery =
                query === '' || searchData.includes(query);

            row.style.display =
                matchKind && matchQuery ? '' : 'none';

        });
    }

    filterSelect?.addEventListener('change', applyTxFilter);
    searchInput?.addEventListener('input', applyTxFilter);

    // =================================================
    // EXPORT TRANSACTIONS CSV
    // =================================================

    document.getElementById('btnExportCsv')?.addEventListener('click', () => {

        const headers = [
            'ID',
            'Merchant',
            'Date',
            'Original',
            'Discount',
            'Final',
            'Status'
        ];

        const lines = [headers.join(',')];

        rows.forEach(row => {

            if (row.style.display === 'none') return;

            const raw = row.getAttribute('data-csv');

            if (!raw) return;

            try {

                const columns = JSON.parse(raw);

                lines.push(
                    columns.map(value =>
                        '"' + String(value ?? '').replace(/"/g, '""') + '"'
                    ).join(',')
                );

            } catch (error) {}

        });

        if (lines.length === 1) {
            showToast('No transactions to export.');
            return;
        }

        const blob = new Blob(
            ['\uFEFF' + lines.join('\n')],
            { type: 'text/csv;charset=utf-8;' }
        );

        const url = URL.createObjectURL(blob);

        const a = document.createElement('a');

        a.href = url;
        a.download = 'klickcard-transactions.csv';

        document.body.appendChild(a);

        a.click();

        document.body.removeChild(a);
        URL.revokeObjectURL(url);

        showToast('CSV exported!');

    });

    // =================================================
    // SAVINGS TREND CHART
    // =================================================

    const ctx = document.getElementById('savingsTrendChart');

    if (ctx && typeof Chart !== 'undefined') {

        const labels = <?= json_encode($chartLabels) ?>;
        const values = <?= json_encode($chartSavings) ?>;

        new Chart(ctx, {

            type: 'line',

            data: {

                labels: labels.length ? labels : ['No Data'],

                datasets: [{

                    label: 'Savings (₱)',

                    data: values.length ? values : [0],

                    borderColor: '#6d28d9',

                    backgroundColor: 'rgba(109,40,217,.14)',

                    borderWidth: 2.5,

                    fill: true,

                    tension: .35,

                    pointBackgroundColor: '#facc15',

                    pointBorderColor: '#4c1d95',

                    pointRadius: 4

                }]

            },

            options: {

                responsive: true,

                maintainAspectRatio: false,

                plugins: {
                    legend: {
                        display: false
                    }
                },

                scales: {

                    y: {
                        beginAtZero: true
                    }

                }

            }

        });

    }

})();
</script>

</body>
</html>

<?php
if (ob_get_level() > 0) {
    ob_end_flush();
}
