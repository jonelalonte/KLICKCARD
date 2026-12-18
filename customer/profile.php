<?php
// customer/profile.php
ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/firebase.php';

// Redirect unauthenticated visitors to the login page
if (empty($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    ob_end_flush();
    exit;
}

$uid = (string) $_SESSION['user_id'];
$user = [
    'uid' => $uid,
    'name' => (string) ($_SESSION['user_name'] ?? 'KlickMo Member'),
    'email' => (string) ($_SESSION['user_email'] ?? ''),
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

// 1. Fetch latest user profile data from Firebase RTDB
$userRes = firebaseRequest("users/{$uid}", 'GET');
$dbUser = [];
if ($userRes['ok'] && is_array($userRes['data']) && !empty($userRes['data'])) {
    $dbUser = $userRes['data'];
    $user['name'] = (string) ($dbUser['name'] ?? $user['name']);
    $user['email'] = (string) ($dbUser['email'] ?? $user['email']);
    $user['mobile'] = (string) ($dbUser['mobile'] ?? '');
    $user['role'] = (string) ($dbUser['role'] ?? $user['role']);
    $user['card_status'] = (string) ($dbUser['card_status'] ?? $user['card_status']);
    $rawKyc = $dbUser['kyc_status'] ?? ($dbUser['kyc'] ?? ($dbUser['verification_status'] ?? $user['kyc_status']));
    $user['kyc_status'] = is_array($rawKyc)
        ? (string) ($rawKyc['status'] ?? 'pending')
        : (string) $rawKyc;
    $user['kyc_id'] = (string) ($dbUser['kyc_id'] ?? ($dbUser['reference_no'] ?? ''));
    $user['card_number'] = (string) ($dbUser['card_number'] ?? '');
    $user['qr_token'] = (string) ($dbUser['qr_token'] ?? '');
    $user['qr_payload'] = (string) ($dbUser['qr_payload'] ?? '');
    $user['discount_percent'] = (int) ($dbUser['discount_percent'] ?? 0);
    $user['created_at'] = (string) ($dbUser['created_at'] ?? '');
}

// Ensure the user has card_number and qr_payload stored in RTDB
$needsQrSave = false;
if ($user['card_number'] === '') {
    $user['card_number'] = 'KC-' . date('Y') . '-' . strtoupper(substr(hash('sha256', $uid), 0, 6));
    $needsQrSave = true;
}
if ($user['qr_token'] === '') {
    $user['qr_token'] = substr(hash('sha256', $uid . '|' . $user['card_number']), 0, 24);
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

// 2. Fetch transaction history and aggregate card usage across members
$allTxRes = firebaseRequest('transactions', 'GET');
$userTransactions = [];
$usageCountByUid = [];
$totalSavedByUid = [];
$savingsByMonth = [];

if ($allTxRes['ok'] && is_array($allTxRes['data'])) {
    foreach ($allTxRes['data'] as $txId => $tx) {
        if (!is_array($tx)) {
            continue;
        }

        $txUid = (string) ($tx['user_id'] ?? ($tx['uid'] ?? ($tx['customer_id'] ?? '')));
        $amount = (float) ($tx['amount'] ?? ($tx['original_amount'] ?? 0));
        $discPct = (int) ($tx['discount_percent'] ?? 0);
        $savedAmt = isset($tx['discount_amount'])
            ? (float) $tx['discount_amount']
            : round($amount * ($discPct / 100), 2);
        $finalAmt = isset($tx['final_amount'])
            ? (float) $tx['final_amount']
            : max(0, $amount - $savedAmt);

        if ($txUid !== '') {
            $usageCountByUid[$txUid] = ($usageCountByUid[$txUid] ?? 0) + 1;
            $totalSavedByUid[$txUid] = ($totalSavedByUid[$txUid] ?? 0) + $savedAmt;
        }

        if ($txUid === $uid) {
            $createdAt = (string) ($tx['created_at'] ?? '');
            $userTransactions[] = [
                'id' => (string) ($tx['id'] ?? $txId),
                'merchant' => (string) ($tx['merchant_name'] ?? ($tx['merchant'] ?? 'Partner Merchant')),
                'amount' => $amount,
                'discount_percent' => $discPct,
                'saved_amount' => $savedAmt,
                'final_amount' => $finalAmt,
                'status' => (string) ($tx['status'] ?? 'Completed'),
                'created_at' => $createdAt
            ];

            if ($createdAt !== '') {
                $ts = strtotime($createdAt);
                if ($ts !== false) {
                    $mk = date('Y-m', $ts);
                    $savingsByMonth[$mk] = ($savingsByMonth[$mk] ?? 0.0) + $savedAmt;
                }
            }
        }
    }
}

usort($userTransactions, static function (array $a, array $b): int {
    return strcmp($b['created_at'], $a['created_at']);
});

ksort($savingsByMonth);
$chartLabels = [];
$chartSavings = [];
foreach ($savingsByMonth as $ym => $sVal) {
    $dt = DateTime::createFromFormat('Y-m', $ym);
    $chartLabels[] = $dt ? $dt->format('M') : $ym;
    $chartSavings[] = round((float) $sVal, 2);
}

// 3. Build discount notifications
$notifications = [];
if ($user['discount_percent'] > 0) {
    $notifications[] = [
        'title' => 'Active Member Discount Rate',
        'message' => "You have a {$user['discount_percent']}% merchant discount privilege on your KLICKCard.",
        'badge' => "{$user['discount_percent']}% OFF",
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
            'message' => "{$recentTx['merchant']} applied a {$recentTx['discount_percent']}% discount (you saved ₱" . number_format($recentTx['saved_amount'], 2) . ").",
            'badge' => "{$recentTx['discount_percent']}% SAVED",
            'time' => $formattedTime
        ];
    }
}

// 4. Fetch top members leaderboard
$allUsersRes = firebaseRequest('users', 'GET');
$topMembers = [];

if ($allUsersRes['ok'] && is_array($allUsersRes['data'])) {
    foreach ($allUsersRes['data'] as $memberKey => $m) {
        if (!is_array($m)) {
            continue;
        }
        $role = strtolower((string) ($m['role'] ?? 'customer'));
        if ($role === 'admin' || $role === 'superadmin' || $role === 'super_admin') {
            continue;
        }

        $mUid = (string) ($m['uid'] ?? $memberKey);
        $txCount = $usageCountByUid[$mUid] ?? (int) ($m['card_uses'] ?? 0);
        $savedTotal = $totalSavedByUid[$mUid] ?? (float) ($m['total_saved'] ?? 0);
        $mStatus = strtolower((string) ($m['card_status'] ?? ($m['status'] ?? 'none')));
        $mName = trim((string) ($m['name'] ?? ($m['full_name'] ?? ($m['email'] ?? 'KLICKCard Member'))));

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

usort($topMembers, static function (array $a, array $b): int {
    if ($b['uses'] !== $a['uses']) {
        return $b['uses'] <=> $a['uses'];
    }
    if ($b['saved'] <=> $a['saved']) {
        return $b['saved'] <=> $a['saved'];
    }
    return strcasecmp($a['name'], $b['name']);
});
$topMembers = array_slice($topMembers, 0, 10);

$cardStatus = strtolower($user['card_status']);
$isActiveCard = ($cardStatus === 'active' || $cardStatus === 'approved');
$kycStatusClean = strtolower(trim($user['kyc_status']));
$kycLabel = strtoupper($kycStatusClean !== '' ? $kycStatusClean : 'UNVERIFIED');
$copyKycText = 'KYC Status: ' . $kycLabel
    . ' | Card: ' . $user['card_number']
    . ($user['kyc_id'] !== '' ? ' | Ref: ' . $user['kyc_id'] : '');
$displayCardNo = $user['card_number'];
$totalUserSavings = array_sum(array_column($userTransactions, 'saved_amount'));
$totalGrossSpend = array_sum(array_column($userTransactions, 'amount'));
$totalNetSpend = array_sum(array_column($userTransactions, 'final_amount'));
$klickPoints = (int) ($dbUser['klick_points'] ?? round($totalUserSavings * 10));
$klickCoins = (float) ($dbUser['klick_coins'] ?? round($totalUserSavings * 0.25, 2));
$memberTier = $isActiveCard ? 'PURPLE MEMBER' : strtoupper($cardStatus === 'none' ? 'STARTER MEMBER' : $cardStatus);
$initials = strtoupper(substr($user['name'] !== '' ? $user['name'] : 'M', 0, 1));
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
            --surface: #ffffff;
            --canvas: #f5f2fc;
            --ink: #19112b;
            --muted: #655b7a;
            --line: #e4dcf7;
            --brand: #6d28d9;
            --brand-dark: #4c1d95;
            --brand-soft: #ede9fe;
            --gold: #facc15;
            --gold-deep: #eab308;
            --gold-soft: #fef08a;
        }

        html, body {
            max-width: 100%;
            overflow-x: hidden;
            background-color: var(--canvas);
            color: var(--ink);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        }

        .bento-card {
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 1.25rem;
            box-shadow: 0 4px 20px rgba(41, 17, 84, 0.04);
            overflow: hidden;
        }

        .hero-member-card {
            background: linear-gradient(135deg, #240c4e 0%, #4c1d95 55%, #6d28d9 100%);
            color: #ffffff;
            border: none;
            border-radius: 1.5rem;
            box-shadow: 0 14px 32px rgba(59, 17, 133, 0.18);
            overflow: hidden;
        }

        .avatar-badge {
            width: 48px;
            height: 48px;
            border-radius: 14px;
            background: var(--gold);
            color: #19112b;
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
            box-shadow: 0 12px 26px rgba(10, 4, 24, 0.4);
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
            padding: 0.55rem 0.85rem;
            background: rgba(18, 7, 41, 0.82);
            backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
        }

        .metric-label {
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--muted);
        }

        .metric-value {
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--ink);
            letter-spacing: -0.02em;
        }

        .btn-km-gold {
            background: linear-gradient(180deg, #fde047 0%, #facc15 100%) !important;
            color: #19112b !important;
            border: 1px solid #ca8a04 !important;
            font-weight: 700 !important;
            border-radius: 0.7rem !important;
            box-shadow: 0 4px 12px rgba(250, 204, 21, 0.28);
        }

        .btn-km-gold:hover,
        .btn-km-gold:focus {
            background: linear-gradient(180deg, #fef08a 0%, #eab308 100%) !important;
            color: #19112b !important;
        }

        .btn-km-purple {
            background: linear-gradient(180deg, #7c3aed 0%, #5b21b6 100%) !important;
            color: #ffffff !important;
            border: 1px solid #4c1d95 !important;
            font-weight: 700 !important;
            border-radius: 0.7rem !important;
            box-shadow: 0 4px 12px rgba(109, 40, 217, 0.24);
        }

        .btn-km-purple:hover,
        .btn-km-purple:focus {
            background: linear-gradient(180deg, #6d28d9 0%, #4c1d95 100%) !important;
            color: #ffffff !important;
        }

        .btn-km-light {
            background: #ffffff !important;
            color: #3b0764 !important;
            border: 1.5px solid #ffffff !important;
            font-weight: 700 !important;
            border-radius: 0.7rem !important;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
        }

        .btn-km-light:hover,
        .btn-km-light:focus {
            background: #f3e8ff !important;
            color: #2e1065 !important;
        }

        .chip-purple {
            background: var(--brand-soft);
            color: var(--brand-dark);
            font-weight: 700;
        }

        .chip-gold {
            background: var(--gold);
            color: #19112b;
            font-weight: 800;
        }

        .alert-item {
            background: #faf8ff;
            border: 1px solid var(--line);
            border-radius: 0.9rem;
            padding: 0.8rem 0.95rem;
        }

        .leader-row {
            background: #faf8ff;
            border: 1px solid var(--line);
            border-radius: 0.9rem;
            padding: 0.65rem 0.85rem;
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
            font-size: 0.74rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border-bottom: 1px solid var(--line);
            white-space: nowrap;
        }

        .hub-toast {
            position: fixed;
            right: 20px;
            bottom: 20px;
            z-index: 2000;
            background: var(--ink);
            color: #fde047;
            border: 1px solid var(--gold);
            border-radius: 0.75rem;
            padding: 0.6rem 1rem;
            font-size: 0.82rem;
            font-weight: 700;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.22);
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s ease;
        }

        .hub-toast.show {
            opacity: 1;
        }
    </style>
</head>
<body>

    <?php require_once __DIR__ . '/../includes/header.php'; ?>

    <main class="py-4 pb-5">
        <div class="container-xl">

            <!-- Hero + Full KLICKCard Image -->
            <section id="overview" class="hero-member-card p-4 p-lg-5 mb-4">
                <div class="row g-4 align-items-center">
                    <div class="col-12 col-lg-7">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="avatar-badge"><?= htmlspecialchars($initials) ?></div>
                            <div class="min-w-0">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <span class="badge rounded-pill chip-gold"><?= htmlspecialchars($memberTier) ?></span>
                                    <span class="badge rounded-pill bg-white text-dark fw-bold">
                                        <?= $isActiveCard ? 'ACTIVE CARD' : strtoupper($cardStatus === '' ? 'NONE' : $cardStatus) ?>
                                    </span>
                                    <span class="badge rounded-pill bg-dark text-warning border border-warning fw-bold">
                                        KYC: <?= htmlspecialchars($kycLabel) ?>
                                    </span>
                                </div>
                                <h1 class="h3 fw-bold mb-0 wrap-any"><?= htmlspecialchars($user['name']) ?></h1>
                            </div>
                        </div>

                        <p class="text-light mb-4 wrap-any">
                            Card No: <strong class="text-warning"><?= htmlspecialchars($displayCardNo) ?></strong>
                            <?php if ($user['email'] !== ''): ?>
                                &bull; <?= htmlspecialchars($user['email']) ?>
                            <?php endif; ?>
                        </p>

                        <div class="d-flex flex-wrap gap-2">
                            <a href="../index.php#merchants" class="btn btn-km-gold btn-sm px-3 py-2">Explore Merchants</a>
                            <a href="#activity-section" class="btn btn-km-light btn-sm px-3 py-2">View Transactions</a>
                            <button type="button" class="btn btn-km-purple btn-sm px-3 py-2" id="btnCopyKyc" data-kyc="<?= htmlspecialchars($copyKycText, ENT_QUOTES, 'UTF-8') ?>">
                                Copy KYC
                            </button>
                        </div>
                    </div>

                    <div id="card-section" class="col-12 col-lg-5">
                        <div class="full-card-frame">
                            <img src="../assets/img/card.jpg" alt="KLICKCard" class="full-card-img">
                            <div class="full-card-footer-strip">
                                <span class="small fw-bold text-warning text-truncate" style="font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;">
                                    <?= htmlspecialchars($displayCardNo) ?>
                                </span>
                                <button type="button" class="btn btn-km-gold btn-sm py-1 px-2 flex-shrink-0" id="btnCopyCard">
                                    Copy Card
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <?php if (!$isActiveCard): ?>
                <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4 small wrap-any" role="alert">
                    <strong>Notice:</strong> Your card status is currently <strong><?= htmlspecialchars(strtoupper($cardStatus === '' ? 'NONE' : $cardStatus)) ?></strong>. Please contact support or an administrator if your card needs activation.
                </div>
            <?php endif; ?>

            <!-- 4 Clean KPI Cards -->
            <section class="row g-3 mb-4" aria-label="Key Metrics">
                <div class="col-6 col-xl-3">
                    <div class="bento-card p-3 p-md-4 h-100">
                        <div class="metric-label">Total Savings</div>
                        <div class="metric-value mt-1">&#8369;<?= number_format($totalUserSavings, 2) ?></div>
                        <div class="small text-muted mt-1 wrap-any">Gross &#8369;<?= number_format($totalGrossSpend, 2) ?> &rarr; Net &#8369;<?= number_format($totalNetSpend, 2) ?></div>
                    </div>
                </div>
                <div class="col-6 col-xl-3">
                    <div class="bento-card p-3 p-md-4 h-100">
                        <div class="metric-label">Card Uses</div>
                        <div class="metric-value mt-1"><?= count($userTransactions) ?></div>
                        <div class="small text-muted mt-1">Recorded checkouts</div>
                    </div>
                </div>
                <div class="col-6 col-xl-3">
                    <div class="bento-card p-3 p-md-4 h-100">
                        <div class="metric-label">Discount Rate</div>
                        <div class="metric-value mt-1"><?= (int) $user['discount_percent'] ?>%</div>
                        <div class="small text-muted mt-1">Assigned privilege</div>
                    </div>
                </div>
                <div class="col-6 col-xl-3">
                    <div class="bento-card p-3 p-md-4 h-100">
                        <div class="metric-label">KlickPoints &amp; Coins</div>
                        <div class="metric-value mt-1"><?= number_format($klickPoints, 0) ?> <span class="fs-6 fw-semibold text-muted">KP</span></div>
                        <div class="small text-muted mt-1"><?= number_format($klickCoins, 2) ?> KlickCoins</div>
                    </div>
                </div>
            </section>

            <!-- Main Bento Grid -->
            <div class="row g-4">
                <!-- Left 8 Columns: Chart + Transactions -->
                <div class="col-12 col-xl-8">
                    <div class="d-flex flex-column gap-4">
                        <section class="bento-card p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h2 class="h6 fw-bold mb-0">Savings Trend</h2>
                                    <div class="small text-muted">Monthly discount savings overview</div>
                                </div>
                                <span class="badge rounded-pill chip-purple">Monthly</span>
                            </div>
                            <div style="position: relative; height: 185px; width: 100%;">
                                <canvas id="savingsTrendChart"></canvas>
                            </div>
                        </section>

                        <section id="activity-section" class="bento-card p-4">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <div>
                                    <h2 class="h6 fw-bold mb-0">Transactions (<?= count($userTransactions) ?>)</h2>
                                    <div class="small text-muted">History of your discounts and net payments</div>
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    <select id="filterTx" class="form-select form-select-sm rounded-3" style="width: auto;">
                                        <option value="all">All</option>
                                        <option value="discounted">With Discount</option>
                                        <option value="none">No Discount</option>
                                    </select>
                                    <button type="button" class="btn btn-km-purple btn-sm px-3" id="btnExportCsv">Export CSV</button>
                                </div>
                            </div>

                            <input type="search" id="searchTx" class="form-control form-control-sm rounded-3 mb-3" placeholder="Search merchant or ID...">

                            <div class="table-responsive">
                                <table class="table table-hover align-middle hub-table mb-0" id="txHistoryTable">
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
                                                <td colspan="6" class="text-center text-muted py-4 small">No transactions recorded yet.</td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($userTransactions as $tx):
                                                $discKind = $tx['saved_amount'] > 0 ? 'discounted' : 'none';
                                                $shortDate = $tx['created_at'] !== '' ? substr($tx['created_at'], 0, 10) : '—';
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
                                                    data-kind="<?= htmlspecialchars($discKind) ?>"
                                                    data-search="<?= htmlspecialchars(strtolower($tx['merchant'] . ' ' . $tx['id'] . ' ' . $shortDate)) ?>"
                                                    data-csv="<?= htmlspecialchars(json_encode($csvRow, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>">
                                                    <td>
                                                        <div class="fw-semibold small"><?= htmlspecialchars($tx['merchant']) ?></div>
                                                        <div class="text-muted" style="font-size: 0.72rem;"><?= htmlspecialchars($tx['id']) ?></div>
                                                    </td>
                                                    <td class="small"><?= htmlspecialchars($shortDate) ?></td>
                                                    <td class="small">&#8369;<?= number_format($tx['amount'], 2) ?></td>
                                                    <td class="small fw-semibold text-success">
                                                        -&#8369;<?= number_format($tx['saved_amount'], 2) ?>
                                                        <?php if ($tx['discount_percent'] > 0): ?>
                                                            <span class="badge rounded-pill chip-gold ms-1"><?= (int) $tx['discount_percent'] ?>%</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="small fw-bold">&#8369;<?= number_format($tx['final_amount'], 2) ?></td>
                                                    <td><span class="badge rounded-pill chip-purple"><?= htmlspecialchars($tx['status']) ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </div>
                </div>

                <!-- Right 4 Columns: Alerts + Top Members -->
                <div class="col-12 col-xl-4">
                    <div class="d-flex flex-column gap-4">
                        <section class="bento-card p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Discount Alerts</h2>
                                <span class="badge rounded-pill chip-gold"><?= count($notifications) ?></span>
                            </div>
                            <?php if (empty($notifications)): ?>
                                <p class="small text-muted mb-0">No discount alerts yet.</p>
                            <?php else: ?>
                                <div class="d-flex flex-column gap-2">
                                    <?php foreach ($notifications as $n): ?>
                                        <div class="alert-item">
                                            <div class="d-flex justify-content-between align-items-start gap-2">
                                                <div class="fw-semibold small wrap-any"><?= htmlspecialchars($n['title']) ?></div>
                                                <span class="badge rounded-pill chip-purple"><?= htmlspecialchars($n['badge']) ?></span>
                                            </div>
                                            <div class="small text-muted mt-1 wrap-any"><?= htmlspecialchars($n['message']) ?></div>
                                            <div class="text-muted mt-1" style="font-size: 0.7rem;"><?= htmlspecialchars($n['time']) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </section>

                        <section id="leaderboard-section" class="bento-card p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Top Members</h2>
                                <span class="badge rounded-pill chip-purple">Top <?= count($topMembers) ?></span>
                            </div>
                            <?php if (empty($topMembers)): ?>
                                <p class="small text-muted mb-0">No member leaderboard data available.</p>
                            <?php else: ?>
                                <div class="d-flex flex-column gap-2">
                                    <?php foreach ($topMembers as $i => $tm):
                                        $isCurrent = ($tm['uid'] === $uid);
                                    ?>
                                        <div class="leader-row <?= $isCurrent ? 'is-me' : '' ?> d-flex justify-content-between align-items-center gap-2">
                                            <div class="min-w-0">
                                                <div class="small fw-bold text-truncate" title="<?= htmlspecialchars($tm['name']) ?>">
                                                    #<?= $i + 1 ?> <?= htmlspecialchars($tm['name']) ?>
                                                    <?php if ($isCurrent): ?><span class="badge rounded-pill chip-purple ms-1">YOU</span><?php endif; ?>
                                                </div>
                                                <div class="text-muted" style="font-size: 0.72rem;">
                                                    <?= (int) $tm['uses'] ?> uses &bull; Saved &#8369;<?= number_format((float) $tm['saved'], 2) ?>
                                                </div>
                                            </div>
                                            <?php if ((int) $tm['discount_percent'] > 0): ?>
                                                <span class="badge rounded-pill chip-gold"><?= (int) $tm['discount_percent'] ?>%</span>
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
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(() => toastEl.classList.remove('show'), 2200);
            }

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
                } catch (_) {
                    showToast('Unable to copy to clipboard.');
                }
            }

            document.getElementById('btnCopyCard')?.addEventListener('click', () => {
                copyText(<?= json_encode($displayCardNo) ?>, 'Card number copied!');
            });

            document.getElementById('btnCopyKyc')?.addEventListener('click', (e) => {
                const kycVal = e.currentTarget?.getAttribute('data-kyc') || '';
                copyText(kycVal, 'KYC details copied!');
            });

            const filterSelect = document.getElementById('filterTx');
            const searchInput = document.getElementById('searchTx');
            const rows = Array.from(document.querySelectorAll('#txHistoryTable tbody tr.tx-entry'));

            function applyTxFilter() {
                const kind = filterSelect ? filterSelect.value : 'all';
                const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
                rows.forEach((row) => {
                    const rowKind = row.getAttribute('data-kind') || 'none';
                    const hay = row.getAttribute('data-search') || '';
                    const matchKind = (kind === 'all') || (kind === rowKind);
                    const matchQuery = (q === '') || hay.includes(q);
                    row.style.display = (matchKind && matchQuery) ? '' : 'none';
                });
            }

            filterSelect?.addEventListener('change', applyTxFilter);
            searchInput?.addEventListener('input', applyTxFilter);

            document.getElementById('btnExportCsv')?.addEventListener('click', () => {
                const headers = ['ID', 'Merchant', 'Date', 'Original', 'Discount', 'Final', 'Status'];
                const lines = [headers.join(',')];
                rows.forEach((row) => {
                    if (row.style.display === 'none') return;
                    const raw = row.getAttribute('data-csv');
                    if (!raw) return;
                    try {
                        const cols = JSON.parse(raw);
                        lines.push(cols.map((v) => '"' + String(v ?? '').replace(/"/g, '""') + '"').join(','));
                    } catch (_) {}
                });
                const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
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
                            backgroundColor: 'rgba(109, 40, 217, 0.14)',
                            borderWidth: 2.5,
                            fill: true,
                            tension: 0.35,
                            pointBackgroundColor: '#facc15',
                            pointBorderColor: '#4c1d95',
                            pointRadius: 4
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: { legend: { display: false } },
                        scales: {
                            y: { beginAtZero: true }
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