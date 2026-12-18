<?php
// =====================================================
// KLICKCARD — MERCHANT DASHBOARD
// Customer QR Scanner + Discount Transaction
// File: merchant/dashboard.php
// =====================================================

ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/firebase.php';

// -----------------------------------------------------
// ACCESS CONTROL
// -----------------------------------------------------
$currentRole = strtolower((string)($_SESSION['user_role'] ?? ''));

if (
    empty($_SESSION['user_id']) ||
    !in_array($currentRole, ['merchant', 'admin'], true)
) {
    header('Location: ../auth/login.php');
    exit;
}

if (empty($_SESSION['merchant_csrf_token'])) {
    $_SESSION['merchant_csrf_token'] = bin2hex(random_bytes(24));
}
$csrfToken = (string)$_SESSION['merchant_csrf_token'];

$sessionUid   = (string)$_SESSION['user_id'];
$sessionEmail = strtolower(trim((string)($_SESSION['user_email'] ?? '')));
$merchantUid  = $sessionUid;

$successMsg = '';
$errorMsg   = '';

// -----------------------------------------------------
// HELPERS
// -----------------------------------------------------
if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('money')) {
    function money($amount): string
    {
        return '₱' . number_format((float)$amount, 2);
    }
}

if (!function_exists('getMerchantDate')) {
    function getMerchantDate($value): string
    {
        if ($value === '' || $value === null) {
            return '—';
        }

        $timestamp = is_numeric($value)
            ? (int)$value
            : strtotime((string)$value);

        return $timestamp
            ? date('M d, Y • h:i A', $timestamp)
            : (string)$value;
    }
}

/**
 * Parse KLICKCard QR payload.
 * Expected format:
 * KLICKCard|UID:...|CARD:...|TOKEN:...
 */
if (!function_exists('parseKlickCardQR')) {
    function parseKlickCardQR(string $payload): array
    {
        $payload = trim($payload);

        if (stripos($payload, 'KLICKCard|') !== 0) {
            return [];
        }

        $parts = explode('|', $payload);
        $data = [];

        foreach ($parts as $part) {
            $pair = explode(':', $part, 2);

            if (count($pair) !== 2) {
                continue;
            }

            $key = strtoupper(trim($pair[0]));
            $value = trim($pair[1]);

            if ($key !== '') {
                $data[$key] = $value;
            }
        }

        if (
            empty($data['UID']) ||
            empty($data['CARD']) ||
            empty($data['TOKEN'])
        ) {
            return [];
        }

        return [
            'uid'   => $data['UID'],
            'card'  => strtoupper($data['CARD']),
            'token' => $data['TOKEN']
        ];
    }
}

/**
 * Verify scanned QR against Firebase user data.
 * Never trust QR data by itself.
 */
if (!function_exists('verifyCustomerQR')) {
    function verifyCustomerQR(string $payload, array $usersByUid): ?array
    {
        $qr = parseKlickCardQR($payload);

        if (empty($qr)) {
            return null;
        }

        $uid = $qr['uid'];

        if (!isset($usersByUid[$uid])) {
            return null;
        }

        $user = $usersByUid[$uid];

        $firebaseCard = strtoupper(trim(
            (string)($user['card_number'] ?? '')
        ));

        if ($firebaseCard === '' || $firebaseCard !== $qr['card']) {
            return null;
        }

        $expectedToken = trim((string)($user['qr_token'] ?? ''));

        if ($expectedToken === '') {
            $storedPayload = (string)($user['qr_payload'] ?? '');
            $storedQR = parseKlickCardQR($storedPayload);

            if (!empty($storedQR['token'])) {
                $expectedToken = $storedQR['token'];
            } else {
                $expectedToken = substr(md5($uid . $firebaseCard), 0, 24);
            }
        }

        if (!hash_equals($expectedToken, $qr['token'])) {
            return null;
        }

        $cardStatus = strtolower(trim(
            (string)($user['card_status'] ?? 'active')
        ));

        if (!in_array($cardStatus, ['active', ''], true)) {
            return null;
        }

        $accountStatus = strtolower(trim(
            (string)($user['status'] ?? 'active')
        ));

        if (!in_array($accountStatus, ['active', ''], true)) {
            return null;
        }

        $userRole = strtolower(trim(
            (string)($user['role'] ?? $user['user_role'] ?? '')
        ));

        if ($userRole !== '' && $userRole !== 'customer') {
            return null;
        }

        $user['uid'] = $uid;
        $user['card_number'] = $firebaseCard;

        return $user;
    }
}

// -----------------------------------------------------
// LOAD USERS FROM FIREBASE
// -----------------------------------------------------
$usersRes = firebaseRequest('users', 'GET');

$usersByUid = [];
$merchantRecord = null;

if (
    !empty($usersRes['ok']) &&
    is_array($usersRes['data'] ?? null)
) {
    foreach ($usersRes['data'] as $key => $user) {
        if (!is_array($user)) {
            continue;
        }

        $uid = (string)($user['uid'] ?? $key);

        if ($uid === '') {
            continue;
        }

        $user['uid'] = $uid;
        $usersByUid[$uid] = $user;

        $email = strtolower(trim((string)($user['email'] ?? '')));

        if (
            $uid === $merchantUid ||
            ($sessionEmail !== '' && $email === $sessionEmail)
        ) {
            $merchantRecord = $user;
            $merchantUid = $uid;
        }
    }
}

// -----------------------------------------------------
// MERCHANT INFORMATION
// -----------------------------------------------------
$merchantRes = firebaseRequest("merchants/{$merchantUid}", 'GET');

$merchantExtra = (
    !empty($merchantRes['ok']) &&
    is_array($merchantRes['data'] ?? null)
)
    ? $merchantRes['data']
    : [];

$merchantName = (string)(
    $merchantExtra['owner_name']
    ?? $merchantRecord['name']
    ?? $_SESSION['user_name']
    ?? 'Merchant Partner'
);

$storeName = (string)(
    $merchantExtra['store_name']
    ?? $merchantRecord['store_name']
    ?? $merchantName
);

$merchantEmail = strtolower(trim((string)(
    $merchantExtra['email']
    ?? $merchantRecord['email']
    ?? $sessionEmail
)));

$merchantCard = (string)(
    $merchantRecord['card_number']
    ?? 'KC-' . date('Y') . '-' . strtoupper(substr(md5($merchantUid), 0, 6))
);

$merchantStatus = strtolower((string)(
    $merchantExtra['status']
    ?? $merchantRecord['card_status']
    ?? 'active'
));

$fallbackDiscount = function_exists('getDefaultDiscountPercent')
    ? (float)getDefaultDiscountPercent()
    : 10.0;

$defaultDiscount = (float)(
    $merchantExtra['default_discount']
    ?? $merchantExtra['discount_percent']
    ?? $merchantRecord['discount_percent']
    ?? $fallbackDiscount
);

$statusClass = in_array(
    $merchantStatus,
    ['active', 'pending', 'suspended'],
    true
) ? 'status-' . $merchantStatus : 'status-active';

// -----------------------------------------------------
// CUSTOMER DIRECTORY FOR SCANNER DISPLAY
// -----------------------------------------------------
$customerDirectory = [];

foreach ($usersByUid as $uid => $user) {
    $card = strtoupper(trim((string)($user['card_number'] ?? '')));

    if ($card === '') {
        continue;
    }

    $role = strtolower(trim((string)(
        $user['role'] ?? $user['user_role'] ?? ''
    )));

    if ($role !== '' && $role !== 'customer') {
        continue;
    }

    $token = trim((string)($user['qr_token'] ?? ''));

    if ($token === '') {
        $storedQR = parseKlickCardQR((string)($user['qr_payload'] ?? ''));

        $token = $storedQR['token']
            ?? substr(md5($uid . $card), 0, 24);
    }

    $acctStatus = strtolower((string)($user['status'] ?? 'active'));
    $cardSt = strtolower((string)($user['card_status'] ?? 'active'));
    $effectiveStatus = (!in_array($acctStatus, ['active', ''], true))
        ? $acctStatus
        : ($cardSt !== '' ? $cardSt : 'active');

    $customerDirectory[] = [
        'uid' => $uid,
        'card' => $card,
        'token' => $token,
        'name' => (string)($user['name'] ?? 'KLICKCard Customer'),
        'email' => (string)($user['email'] ?? ''),
        'status' => $effectiveStatus
    ];
}

// -----------------------------------------------------
// RECORD DISCOUNT
// -----------------------------------------------------
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'record_discount'
) {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $scannedPayload = trim((string)(
        $_POST['verified_qr_payload'] ?? ''
    ));

    $originalAmount = (float)($_POST['original_amount'] ?? 0);
    $discountPct = (float)($_POST['discount_percent'] ?? $defaultDiscount);
    $notes = trim((string)($_POST['notes'] ?? 'KLICKCard Discount'));

    $verifiedCustomer = verifyCustomerQR(
        $scannedPayload,
        $usersByUid
    );

    if (!hash_equals($csrfToken, $postedCsrf)) {
        $errorMsg = 'Invalid security token. Please refresh the page and try again.';

    } elseif ($merchantStatus !== 'active') {
        $errorMsg = 'Cannot record a discount while the merchant account is not active.';

    } elseif (!$verifiedCustomer) {
        $errorMsg = 'Invalid customer QR Code. Please scan a valid and active KLICKCard customer QR code first.';

    } elseif ($originalAmount <= 0) {
        $errorMsg = 'Please enter a valid original bill amount.';

    } elseif (!is_finite($originalAmount) || $originalAmount > 100000000) {
        $errorMsg = 'Invalid bill amount.';

    } elseif (
        !is_finite($discountPct) ||
        $discountPct < 0 ||
        $discountPct > 100
    ) {
        $errorMsg = 'Discount percentage must be between 0% and 100%.';

    } else {
        $resolvedUid = (string)$verifiedCustomer['uid'];
        $resolvedCard = (string)$verifiedCustomer['card_number'];
        $resolvedCustomerName = (string)(
            $verifiedCustomer['name'] ?? 'KLICKCard Customer'
        );
        $resolvedEmail = (string)(
            $verifiedCustomer['email'] ?? ''
        );

        $discountAmount = round(
            $originalAmount * ($discountPct / 100),
            2
        );

        $finalAmount = round(
            max(0, $originalAmount - $discountAmount),
            2
        );

        $txId = 'TX-' . date('YmdHis') . '-' .
            strtoupper(bin2hex(random_bytes(3)));

        $txPayload = [
            'id' => $txId,
            'merchant_uid' => $merchantUid,
            'merchant_name' => $merchantName,
            'store_name' => $storeName,
            'merchant_email' => $merchantEmail,

            'customer_uid' => $resolvedUid,
            'customer_name' => $resolvedCustomerName,
            'customer_email' => $resolvedEmail,
            'card_number' => $resolvedCard,

            'original_amount' => $originalAmount,
            'discount_percent' => $discountPct,
            'discount_amount' => $discountAmount,
            'final_amount' => $finalAmount,

            'notes' => $notes !== '' ? $notes : 'Merchant Discount',
            'status' => 'completed',
            'type' => 'discount',
            'verification_method' => 'customer_qr_scan',
            'created_at' => date('c')
        ];

        $saveTx = firebaseRequest(
            "transactions/{$txId}",
            'PUT',
            $txPayload
        );

        if (!empty($saveTx['ok'])) {
            $successMsg = "Discount successfully recorded for {$resolvedCustomerName} ({$txId}). "
                . "Savings: " . money($discountAmount)
                . " | Final payment: " . money($finalAmount);
        } else {
            $errorMsg = 'Failed to save transaction to Firebase: '
                . ($saveTx['error'] ?? 'Unknown error');
        }
    }
}

// -----------------------------------------------------
// LOAD TRANSACTIONS
// -----------------------------------------------------
$txRes = firebaseRequest('transactions', 'GET');

$rawTxData = [];
$txSourceNode = 'transactions';

if (
    !empty($txRes['ok']) &&
    is_array($txRes['data'] ?? null) &&
    !empty($txRes['data'])
) {
    $rawTxData = $txRes['data'];
} else {
    $altRes = firebaseRequest('discounts', 'GET');

    if (
        !empty($altRes['ok']) &&
        is_array($altRes['data'] ?? null)
    ) {
        $rawTxData = $altRes['data'];
        $txSourceNode = 'discounts';
    }
}

// -----------------------------------------------------
// FILTER MERCHANT TRANSACTIONS
// -----------------------------------------------------
$merchantTxs = [];
$totalVolume = 0;
$totalDiscountGiven = 0;
$todayVolume = 0;
$todayDiscountGiven = 0;
$todayCount = 0;
$uniqueCustomers = [];
$todayKey = date('Y-m-d');

foreach ($rawTxData as $txId => $item) {
    if (!is_array($item)) {
        continue;
    }

    $candidates = [];
    $isNested = false;

    foreach ($item as $subKey => $subVal) {
        if (
            is_array($subVal) &&
            (
                isset($subVal['amount']) ||
                isset($subVal['original_amount']) ||
                isset($subVal['final_amount']) ||
                isset($subVal['merchant_uid']) ||
                isset($subVal['merchant_email'])
            )
        ) {
            $isNested = true;
            $subVal['id'] = $subVal['id'] ?? ($txId . '/' . $subKey);
            $candidates[] = $subVal;
        }
    }

    if (!$isNested) {
        $item['id'] = $item['id'] ?? (string)$txId;
        $candidates[] = $item;
    }

    foreach ($candidates as $tx) {
        $txMuid = (string)($tx['merchant_uid'] ?? '');
        $txMemail = strtolower(trim((string)($tx['merchant_email'] ?? '')));

        $belongsToMerchant =
            ($merchantUid !== '' && $txMuid === $merchantUid) ||
            (
                $merchantEmail !== '' &&
                $txMemail !== '' &&
                $txMemail === $merchantEmail
            );

        if (!$belongsToMerchant) {
            continue;
        }

        $merchantTxs[] = $tx;

        $orig = (float)(
            $tx['original_amount']
            ?? $tx['bill_amount']
            ?? $tx['amount']
            ?? 0
        );

        $final = (float)(
            $tx['final_amount']
            ?? $tx['discounted_amount']
            ?? $orig
        );

        $disc = (float)(
            $tx['discount_amount']
            ?? max(0, $orig - $final)
        );

        $netAmt = $final > 0 ? $final : $orig;
        $totalVolume += $netAmt;
        $totalDiscountGiven += $disc;

        $rawDate = (string)($tx['created_at'] ?? $tx['timestamp'] ?? $tx['date'] ?? '');
        $ts = is_numeric($rawDate) ? (int)$rawDate : strtotime($rawDate);
        if ($ts && date('Y-m-d', $ts) === $todayKey) {
            $todayVolume += $netAmt;
            $todayDiscountGiven += $disc;
            $todayCount++;
        }

        $custKey = strtolower(trim((string)(
            $tx['customer_uid']
            ?? $tx['card_number']
            ?? $tx['customer_email']
            ?? $tx['customer_name']
            ?? ''
        )));

        if ($custKey !== '') {
            $uniqueCustomers[$custKey] = true;
        }
    }
}

usort($merchantTxs, function ($a, $b) {
    $dateA = (string)($a['created_at'] ?? $a['timestamp'] ?? $a['date'] ?? '');
    $dateB = (string)($b['created_at'] ?? $b['timestamp'] ?? $b['date'] ?? '');

    return strcmp($dateB, $dateA);
});

$txCount = count($merchantTxs);
$customerServedCount = count($uniqueCustomers);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Merchant Dashboard | KLICKCard</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<!-- QR SCANNER LIBRARY -->
<script src="https://unpkg.com/html5-qrcode"></script>

<style>
:root {
    --primary:#51258d;
    --primary-dark:#241139;
    --primary-light:#f2ecfa;
    --gold:#f3c623;
    --bg:#f7f6fa;
    --white:#fff;
    --text:#241a31;
    --muted:#8b8295;
    --border:#ebe6f0;
    --success:#12875b;
    --danger:#c33d54;
    --shadow:0 8px 30px rgba(38,20,62,.055);
}

*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{
    margin:0;
    min-height:100vh;
    background:var(--bg);
    color:var(--text);
    font-family:Inter,Arial,sans-serif;
}
button,input{font:inherit}
button,a{-webkit-tap-highlight-color:transparent}

.merchant-page{
    width:100%;
    max-width:1500px;
    margin:auto;
    padding:30px 28px 60px;
}

.page-heading{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:20px;
    margin-bottom:25px;
}
.heading-title h1{
    margin:0;
    font-size:25px;
    font-weight:900;
    letter-spacing:-.8px;
}
.heading-title p{
    margin:7px 0 0;
    color:var(--muted);
    font-size:12px;
}
.heading-badge{
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:10px 14px;
    background:#fff;
    border:1px solid var(--border);
    border-radius:30px;
    color:var(--primary);
    font-size:11px;
    font-weight:800;
}
.heading-badge i{color:var(--gold)}

.hero{
    position:relative;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:25px;
    overflow:hidden;
    padding:35px;
    margin-bottom:25px;
    color:white;
    border-radius:23px;
    background:
        radial-gradient(circle at 88% 12%,rgba(243,198,35,.22),transparent 27%),
        linear-gradient(125deg,#1d102f,#39205e 58%,#5b3097);
    box-shadow:0 18px 40px rgba(40,19,66,.16);
}
.hero-content,.hero-actions{position:relative;z-index:1}
.hero-tag{
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:8px 12px;
    border:1px solid rgba(243,198,35,.4);
    background:rgba(243,198,35,.13);
    border-radius:30px;
    color:var(--gold);
    font-size:10px;
    font-weight:900;
    letter-spacing:1px;
}
.hero h2{
    margin:16px 0 9px;
    font-size:clamp(25px,3vw,36px);
    font-weight:900;
    letter-spacing:-1.3px;
    overflow-wrap:anywhere;
}
.hero h2 span{color:var(--gold)}
.hero p{
    max-width:620px;
    margin:0;
    color:#d9cde9;
    font-size:12px;
    line-height:1.8;
}
.hero-actions{
    display:flex;
    flex-wrap:wrap;
    align-items:center;
    gap:12px;
}
.merchant-info{
    padding:12px 16px;
    border:1px solid rgba(255,255,255,.17);
    background:rgba(255,255,255,.08);
    border-radius:12px;
    color:white;
    font-size:11px;
    line-height:1.8;
}
.merchant-info strong{color:var(--gold)}
.btn-hero{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:9px;
    padding:13px 18px;
    border-radius:11px;
    background:var(--gold);
    color:#281a38;
    font-size:11px;
    font-weight:900;
    text-decoration:none;
}
.btn-hero:hover{background:#ffe17a}

.status-pill{
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:5px 10px;
    border-radius:30px;
    font-size:9px;
    font-weight:900;
    text-transform:uppercase;
}
.status-dot{
    width:7px;height:7px;border-radius:50%;
    background:currentColor;
}
.status-active{background:#e8f8ef;color:#087647}
.status-pending{background:#fff5dc;color:#9a6208}
.status-suspended{background:#fff0f2;color:#b4233b}

.alert{
    display:flex;
    align-items:flex-start;
    gap:12px;
    padding:15px 17px;
    margin-bottom:20px;
    border-radius:12px;
    font-size:12px;
    line-height:1.6;
    font-weight:600;
}
.alert-success{color:#087647;background:#eaf9f1;border:1px solid #bcebd2}
.alert-error{color:#b4233b;background:#fff0f2;border:1px solid #f4c3ca}

.stats-grid{
    display:grid;
    grid-template-columns:repeat(6,minmax(0,1fr));
    gap:14px;
    margin-bottom:25px;
}
.stat-card{
    padding:18px;
    background:white;
    border:1px solid var(--border);
    border-radius:17px;
    box-shadow:var(--shadow);
    transition:.25s;
}
.stat-card:hover{
    transform:translateY(-4px);
    box-shadow:0 15px 35px rgba(38,20,62,.09);
}
.stat-top{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:8px;
}
.stat-label{
    color:var(--muted);
    font-size:9.5px;
    font-weight:900;
    text-transform:uppercase;
    letter-spacing:.45px;
}
.stat-icon{
    display:flex;
    align-items:center;
    justify-content:center;
    width:36px;height:36px;
    border-radius:11px;
    background:var(--primary-light);
    color:var(--primary);
    flex-shrink:0;
}
.stat-value{
    margin-top:14px;
    color:var(--primary-dark);
    font-size:clamp(18px,1.7vw,24px);
    font-weight:900;
    overflow-wrap:anywhere;
}
.stat-foot{margin-top:6px;color:var(--muted);font-size:9.5px}

.workspace{
    display:grid;
    grid-template-columns:minmax(0,1.35fr) minmax(300px,.9fr);
    gap:20px;
    margin-bottom:22px;
}
.panel{
    min-width:0;
    padding:25px;
    background:white;
    border:1px solid var(--border);
    border-radius:18px;
    box-shadow:var(--shadow);
}
.panel-heading{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
    margin-bottom:22px;
    padding-bottom:17px;
    border-bottom:1px solid var(--border);
}
.panel-title{display:flex;align-items:center;gap:12px}
.panel-icon{
    display:flex;
    align-items:center;
    justify-content:center;
    width:41px;height:41px;
    flex-shrink:0;
    border-radius:12px;
    color:var(--primary);
    background:var(--primary-light);
}
.panel-heading h3{
    margin:0;
    color:var(--primary-dark);
    font-size:15px;
    font-weight:900;
}
.panel-heading p{
    margin:5px 0 0;
    color:var(--muted);
    font-size:10px;
    line-height:1.5;
}

.form-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:16px;
}
.form-group{min-width:0}
.form-group.full{grid-column:1/-1}
.form-group label{
    display:block;
    margin-bottom:8px;
    color:#493465;
    font-size:10px;
    font-weight:900;
    letter-spacing:.35px;
}
.form-control{
    width:100%;
    height:46px;
    padding:0 13px;
    outline:none;
    border:1px solid #e4ddea;
    border-radius:10px;
    background:#fcfbfe;
    color:var(--text);
    font-size:12px;
    transition:.2s;
}
.form-control:focus{
    background:white;
    border-color:var(--primary);
    box-shadow:0 0 0 3px rgba(81,37,141,.10);
}
.form-control:disabled{
    background:#f0edf3;
    color:#9b92a4;
    cursor:not-allowed;
}
.form-control::placeholder{color:#aaa1b4}

.calculator{
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:10px;
    margin-top:20px;
    padding:16px;
    background:#faf8fd;
    border:1px solid var(--border);
    border-radius:13px;
}
.calc-label{
    display:block;
    color:var(--muted);
    font-size:9px;
    font-weight:900;
    text-transform:uppercase;
}
.calc-value{
    display:block;
    margin-top:7px;
    color:var(--primary-dark);
    font-size:14px;
    font-weight:900;
    overflow-wrap:anywhere;
}
.calc-result .calc-value{color:var(--success)}
.form-footer{
    display:flex;
    flex-wrap:wrap;
    justify-content:space-between;
    align-items:center;
    gap:10px;
    margin-top:20px;
}
.btn-secondary{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    min-height:42px;
    padding:0 15px;
    border:1px solid #ded4ed;
    border-radius:10px;
    background:#faf7fd;
    color:var(--primary);
    font-size:11px;
    font-weight:800;
    cursor:pointer;
}
.btn-secondary:hover{background:var(--primary-light)}
.btn-primary{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:9px;
    min-height:45px;
    padding:0 21px;
    border:0;
    border-radius:10px;
    background:var(--primary);
    color:white;
    font-size:11px;
    font-weight:900;
    cursor:pointer;
    transition:.2s;
}
.btn-primary:hover{background:#3c196d}
.btn-primary:disabled{opacity:.45;cursor:not-allowed}

/* CUSTOMER QR SCANNER */
.scanner-panel{display:flex;flex-direction:column}
.scanner-status{
    display:flex;
    align-items:center;
    gap:8px;
    padding:11px 13px;
    margin-bottom:14px;
    border-radius:10px;
    background:#f5f1fa;
    color:var(--primary);
    font-size:10px;
    font-weight:800;
}
.scanner-status .status-light{
    width:8px;height:8px;border-radius:50%;
    background:#a69ab6;
}
.scanner-status.scanning{
    background:#fff8e5;
    color:#8b6500;
}
.scanner-status.scanning .status-light{
    background:#e6a900;
    box-shadow:0 0 0 4px rgba(230,169,0,.12);
}
.scanner-status.verified{
    background:#eaf9f1;
    color:#087647;
}
.scanner-status.verified .status-light{background:#16a36a}
.scanner-status.failed{
    background:#fff0f2;
    color:#b4233b;
}
.scanner-status.failed .status-light{background:#c33d54}

#reader{
    width:100%;
    min-height:250px;
    overflow:hidden;
    border:1px dashed #cdbce4;
    border-radius:14px;
    background:#faf8fd;
}
#reader video{
    border-radius:12px;
    object-fit:cover;
}
#reader__dashboard_section_csr button,
#reader button{
    border:0!important;
    border-radius:8px!important;
    background:var(--primary)!important;
    color:white!important;
    padding:8px 12px!important;
    font-size:11px!important;
    cursor:pointer!important;
}
.scanner-help{
    margin:12px 0 0;
    color:var(--muted);
    font-size:10px;
    line-height:1.7;
}
.scanner-actions{
    display:flex;
    gap:9px;
    margin-top:14px;
}
.scanner-actions button{
    flex:1;
    min-height:42px;
    border:0;
    border-radius:9px;
    font-size:10px;
    font-weight:900;
    cursor:pointer;
}
.btn-scan{background:var(--primary);color:white}
.btn-stop{background:#f2ecfa;color:var(--primary)}
.scanner-actions button:disabled{opacity:.45;cursor:not-allowed}

.customer-verified{
    display:none;
    margin-top:15px;
    padding:15px;
    border:1px solid #bcebd2;
    border-radius:13px;
    background:#f0fbf5;
}
.customer-verified.show{display:block}
.verified-heading{
    display:flex;
    align-items:center;
    gap:9px;
    margin-bottom:12px;
    color:#087647;
    font-size:11px;
    font-weight:900;
}
.verified-avatar{
    display:flex;
    align-items:center;
    justify-content:center;
    width:38px;height:38px;
    flex-shrink:0;
    border-radius:50%;
    background:#d8f4e4;
    color:#087647;
}
.verified-name{font-size:13px;font-weight:900;color:#184b35}
.verified-detail{margin-top:5px;color:#527565;font-size:10px;overflow-wrap:anywhere}
.verified-tag{
    display:inline-block;
    margin-top:10px;
    padding:5px 9px;
    border-radius:20px;
    background:#d8f4e4;
    color:#087647;
    font-size:9px;
    font-weight:900;
}

.transaction-panel{margin-top:22px}
.transaction-tools{display:flex;flex-wrap:wrap;align-items:center;gap:10px}
.search-box{position:relative;width:250px;max-width:100%}
.search-box i{
    position:absolute;left:13px;top:50%;
    transform:translateY(-50%);
    color:#968ba4;font-size:12px;
}
.search-box input{padding-left:36px}
.table-wrap{
    width:100%;
    overflow-x:auto;
    border:1px solid var(--border);
    border-radius:12px;
}
table{
    width:100%;
    min-width:830px;
    border-collapse:collapse;
    background:white;
}
thead th{
    padding:15px;
    text-align:left;
    color:#59496e;
    background:#f6f2fb;
    border-bottom:1px solid var(--border);
    font-size:9px;
    font-weight:900;
    text-transform:uppercase;
    white-space:nowrap;
}
tbody td{
    padding:15px;
    border-bottom:1px solid #f0edf4;
    color:#493f56;
    font-size:11px;
    vertical-align:middle;
}
tbody tr:last-child td{border-bottom:0}
tbody tr:hover td{background:#fbf9fe}
.tx-row-item{cursor:pointer}
.table-main{color:var(--primary-dark);font-weight:800}
.table-muted{display:block;margin-top:5px;color:var(--muted);font-size:9px}
.card-number{
    display:inline-block;
    padding:5px 8px;
    border:1px solid #e8def5;
    border-radius:6px;
    background:#f5f0fc;
    color:var(--primary);
    font-family:monospace;
    font-size:9px;
    font-weight:900;
}
.discount-amount{color:var(--success);font-weight:900}
.btn-slip{
    padding:6px 10px;
    border-radius:8px;
    border:1px solid #dfd3f2;
    background:#f5f0fc;
    color:var(--primary);
    font-size:10px;
    font-weight:800;
    cursor:pointer;
}
.btn-slip:hover{background:var(--primary);color:#fff}
.empty-state{padding:48px 20px;text-align:center}
.empty-state i{margin-bottom:13px;color:#b7a6cd;font-size:35px}
.empty-state h4{margin:0;color:var(--primary-dark);font-size:13px}
.empty-state p{margin:7px 0 0;color:var(--muted);font-size:10px}

/* RECEIPT MODAL */
.slip-backdrop{
    position:fixed;
    inset:0;
    background:rgba(24,13,39,.56);
    display:none;
    align-items:center;
    justify-content:center;
    padding:16px;
    z-index:9999;
}
.slip-backdrop.open{display:flex}
.slip-box{
    width:100%;
    max-width:440px;
    background:#fff;
    border-radius:18px;
    padding:22px;
    box-shadow:0 22px 50px rgba(24,13,39,.25);
}
.slip-head{
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding-bottom:12px;
    margin-bottom:14px;
    border-bottom:1px solid var(--border);
}
.slip-head h4{margin:0;font-size:14px;font-weight:900;color:var(--primary-dark)}
.slip-line{
    display:flex;
    justify-content:space-between;
    gap:12px;
    padding:7px 0;
    border-bottom:1px dashed #efeaf5;
    font-size:11.5px;
}
.slip-line:last-child{border-bottom:0}
.slip-line span{color:var(--muted)}
.slip-line strong{color:var(--primary-dark);text-align:right;overflow-wrap:anywhere}
.slip-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px}

.toast-notice{
    position:fixed;
    right:22px;
    bottom:22px;
    z-index:99999;
    padding:13px 17px;
    border:1px solid rgba(243,198,35,.45);
    border-radius:11px;
    background:var(--primary-dark);
    color:var(--gold);
    font-size:11px;
    font-weight:800;
    box-shadow:0 12px 30px rgba(24,13,39,.25);
    opacity:0;
    transform:translateY(10px);
    pointer-events:none;
    transition:.2s;
}
.toast-notice.show{opacity:1;transform:translateY(0)}

@media(max-width:1280px){
    .stats-grid{grid-template-columns:repeat(3,minmax(0,1fr))}
}
@media(max-width:1100px){
    .workspace{grid-template-columns:1fr}
}
@media(max-width:700px){
    .merchant-page{padding:20px 13px 35px}
    .page-heading{align-items:flex-start;flex-direction:column}
    .heading-title h1{font-size:22px}
    .hero{align-items:flex-start;flex-direction:column;padding:24px 20px;border-radius:17px}
    .hero h2{font-size:25px}
    .hero-actions{width:100%}
    .merchant-info,.btn-hero{width:100%}
    .stats-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
    .stat-card{padding:15px}
    .stat-label{font-size:8px}
    .stat-icon{width:33px;height:33px;font-size:13px}
    .stat-value{font-size:18px}
    .stat-foot{font-size:9px}
    .panel{padding:18px 14px;border-radius:15px}
    .form-grid{grid-template-columns:1fr}
    .form-group.full{grid-column:auto}
    .calculator{grid-template-columns:1fr;gap:13px}
    .form-footer,.form-footer button{width:100%}
    .panel-heading{align-items:flex-start}
    .transaction-tools,.search-box{width:100%}
    .transaction-panel .panel-heading{flex-direction:column}
    .scanner-actions{flex-direction:column}
}
@media(max-width:380px){
    .stats-grid{grid-template-columns:1fr}
}
@media print{
    body *{visibility:hidden}
    .slip-box,.slip-box *{visibility:visible}
    .slip-box{position:fixed;left:0;top:0;width:100%;max-width:none;box-shadow:none}
    .slip-actions{display:none}
}
</style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/header.php'; ?>

<main class="merchant-page">

    <!-- PAGE HEADING -->
    <div class="page-heading">
        <div class="heading-title">
            <h1>Merchant Overview</h1>
            <p>Scan customer cards, apply discounts and monitor your store performance.</p>
        </div>

        <div class="heading-badge">
            <i class="fa-solid fa-shield-halved"></i>
            KLICKCard Merchant Portal
        </div>
    </div>

    <!-- HERO -->
    <section class="hero">
        <div class="hero-content">
            <span class="hero-tag">
                <i class="fa-solid fa-circle"></i>
                OFFICIAL MERCHANT PARTNER
            </span>

            <h2><?= h($storeName) ?> <span>KLICKCard</span></h2>

            <p>
                Welcome to your merchant dashboard. Scan a customer's
                KLICKCard QR Code to verify membership before applying
                an exclusive member discount.
            </p>
        </div>

        <div class="hero-actions">
            <div class="merchant-info">
                <div>Merchant: <strong><?= h($merchantName) ?></strong></div>
                <div>Store Card #: <strong><?= h($merchantCard) ?></strong></div>
                <div>
                    Account Status:
                    <span class="status-pill <?= h($statusClass) ?>">
                        <span class="status-dot"></span>
                        <?= h(ucfirst($merchantStatus)) ?>
                    </span>
                </div>
            </div>

            <a href="#customerScanner" class="btn-hero">
                <i class="fa-solid fa-qrcode"></i>
                Scan Customer QR
            </a>
        </div>
    </section>

    <!-- ALERTS -->
    <?php if ($successMsg !== ''): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-circle-check"></i>
            <div><?= h($successMsg) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($errorMsg !== ''): ?>
        <div class="alert alert-error">
            <i class="fa-solid fa-circle-exclamation"></i>
            <div><?= h($errorMsg) ?></div>
        </div>
    <?php endif; ?>

    <!-- STATISTICS -->
    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-label">Total Discounts Given</div>
                <div class="stat-icon"><i class="fa-solid fa-tags"></i></div>
            </div>
            <div class="stat-value"><?= money($totalDiscountGiven) ?></div>
            <div class="stat-foot">All-time member savings</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-label">Net Transaction Volume</div>
                <div class="stat-icon"><i class="fa-solid fa-wallet"></i></div>
            </div>
            <div class="stat-value"><?= money($totalVolume) ?></div>
            <div class="stat-foot"><?= number_format($txCount) ?> total transactions</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-label">Today's Discounts</div>
                <div class="stat-icon"><i class="fa-solid fa-calendar-day"></i></div>
            </div>
            <div class="stat-value"><?= money($todayDiscountGiven) ?></div>
            <div class="stat-foot"><?= number_format($todayCount) ?> transactions today</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-label">Today's Net Volume</div>
                <div class="stat-icon"><i class="fa-solid fa-coins"></i></div>
            </div>
            <div class="stat-value"><?= money($todayVolume) ?></div>
            <div class="stat-foot">Recorded on <?= h(date('M d')) ?></div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-label">Customers Served</div>
                <div class="stat-icon"><i class="fa-solid fa-users"></i></div>
            </div>
            <div class="stat-value"><?= number_format($customerServedCount) ?></div>
            <div class="stat-foot">Unique verified cardholders</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <div class="stat-label">Default Discount</div>
                <div class="stat-icon"><i class="fa-solid fa-percent"></i></div>
            </div>
            <div class="stat-value"><?= number_format($defaultDiscount, 0) ?>%</div>
            <div class="stat-foot">Standard member discount rate</div>
        </div>

    </section>

    <!-- WORKSPACE: DISCOUNT FORM + CUSTOMER QR SCANNER -->
    <section class="workspace">

        <!-- RECORD DISCOUNT FORM -->
        <div class="panel">
            <div class="panel-heading">
                <div class="panel-title">
                    <div class="panel-icon"><i class="fa-solid fa-receipt"></i></div>
                    <div>
                        <h3>Record Member Discount</h3>
                        <p>Verify a customer's KLICKCard QR first, then enter the bill amount and discount rate.</p>
                    </div>
                </div>
            </div>

            <form method="POST" action="" id="discountForm">
                <input type="hidden" name="action" value="record_discount">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="verified_qr_payload" id="verifiedQrPayload" value="">

                <div class="form-grid">
                    <div class="form-group">
                        <label for="customerCardDisplay">Customer Card Number</label>
                        <input type="text" id="customerCardDisplay" class="form-control" placeholder="Scan customer QR first" readonly disabled>
                    </div>

                    <div class="form-group">
                        <label for="customerNameDisplay">Verified Customer</label>
                        <input type="text" id="customerNameDisplay" class="form-control" placeholder="Waiting for QR verification" readonly disabled>
                    </div>

                    <div class="form-group">
                        <label for="originalAmount">Original Bill Amount (₱) *</label>
                        <input type="number" step="0.01" min="0.01" id="originalAmount" name="original_amount" class="form-control" placeholder="0.00" required disabled>
                    </div>

                    <div class="form-group">
                        <label for="discountPercent">Discount Rate (%) *</label>
                        <input type="number" step="0.5" min="0" max="100" id="discountPercent" name="discount_percent" class="form-control" value="<?= h($defaultDiscount) ?>" required disabled>
                    </div>

                    <div class="form-group full">
                        <label for="notes">Transaction Notes (Optional)</label>
                        <input type="text" id="notes" name="notes" class="form-control" placeholder="e.g., Dining bill, promo bundle, or order #104" disabled>
                    </div>
                </div>

                <div class="calculator">
                    <div>
                        <span class="calc-label">Original Bill</span>
                        <span class="calc-value" id="calcOriginal">₱0.00</span>
                    </div>
                    <div>
                        <span class="calc-label">Member Savings</span>
                        <span class="calc-value" id="calcDiscount">-₱0.00</span>
                    </div>
                    <div class="calc-result">
                        <span class="calc-label">Final Payable</span>
                        <span class="calc-value" id="calcFinal">₱0.00</span>
                    </div>
                </div>

                <div class="form-footer">
                    <button type="button" class="btn-secondary" id="btnClearCustomer" disabled>
                        <i class="fa-solid fa-rotate-left"></i>
                        Clear / Scan Next
                    </button>

                    <button type="submit" class="btn-primary" id="btnSubmitDiscount" disabled>
                        <i class="fa-solid fa-check-double"></i>
                        Record Discount Transaction
                    </button>
                </div>
            </form>
        </div>

        <!-- CUSTOMER QR SCANNER -->
        <div class="panel scanner-panel" id="customerScanner">
            <div class="panel-heading">
                <div class="panel-title">
                    <div class="panel-icon"><i class="fa-solid fa-qrcode"></i></div>
                    <div>
                        <h3>Customer QR Scanner</h3>
                        <p>Point camera at the customer's KLICKCard QR code to verify membership.</p>
                    </div>
                </div>
            </div>

            <div class="scanner-status" id="scannerStatus">
                <span class="status-light"></span>
                <span id="scannerStatusText">Ready to scan customer KLICKCard QR</span>
            </div>

            <div id="reader"></div>

            <p class="scanner-help">
                Hold the customer's QR code steady inside the camera frame. Once verified, the scanner locks onto that customer until you record the transaction or click Clear / Scan Next.
            </p>

            <div class="scanner-actions">
                <button type="button" class="btn-scan" id="btnStartScan">
                    <i class="fa-solid fa-camera"></i> Start Camera
                </button>
                <button type="button" class="btn-stop" id="btnStopScan" disabled>
                    <i class="fa-solid fa-stop"></i> Stop Camera
                </button>
            </div>

            <div class="customer-verified" id="customerVerifiedBox">
                <div class="verified-heading">
                    <div class="verified-avatar"><i class="fa-solid fa-user-check"></i></div>
                    <div>
                        <div class="verified-name" id="vCustomerName">—</div>
                        <div class="verified-detail" id="vCustomerMeta">—</div>
                    </div>
                </div>
                <span class="verified-tag">VERIFIED ACTIVE MEMBER</span>
            </div>
        </div>

    </section>

    <!-- TRANSACTION HISTORY -->
    <section class="panel transaction-panel">
        <div class="panel-heading">
            <div class="panel-title">
                <div class="panel-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
                <div>
                    <h3>Recent Discount Transactions</h3>
                    <p>Showing transactions recorded under <?= h($storeName) ?> (source: <?= h($txSourceNode) ?>). Click a row for receipt slip.</p>
                </div>
            </div>

            <div class="transaction-tools">
                <div class="search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" id="txSearchInput" class="form-control" placeholder="Search customer, card #, or ID...">
                </div>
                <button type="button" class="btn-secondary" id="btnExportCsv">
                    <i class="fa-solid fa-file-csv"></i>
                    Export CSV
                </button>
            </div>
        </div>

        <div class="table-wrap">
            <table id="merchantTxTable">
                <thead>
                    <tr>
                        <th>Transaction ID</th>
                        <th>Customer</th>
                        <th>Card #</th>
                        <th>Original Bill</th>
                        <th>Discount</th>
                        <th>Final Amount</th>
                        <th>Date</th>
                        <th>Slip</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($merchantTxs)): ?>
                        <tr>
                            <td colspan="8">
                                <div class="empty-state">
                                    <i class="fa-solid fa-receipt"></i>
                                    <h4>No discount transactions yet</h4>
                                    <p>Scan a verified customer's QR code above to record your first discount.</p>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($merchantTxs as $tx):
                            $txIdStr = (string)($tx['id'] ?? '—');
                            $custName = (string)($tx['customer_name'] ?? 'KLICKCard Customer');
                            $custEmail = (string)($tx['customer_email'] ?? '');
                            $cardNo = (string)($tx['card_number'] ?? '—');
                            $origAmt = (float)($tx['original_amount'] ?? $tx['bill_amount'] ?? $tx['amount'] ?? 0);
                            $discPct = (float)($tx['discount_percent'] ?? 0);
                            $discAmt = (float)($tx['discount_amount'] ?? max(0, $origAmt - (float)($tx['final_amount'] ?? $origAmt)));
                            $finalAmt = (float)($tx['final_amount'] ?? $tx['discounted_amount'] ?? max(0, $origAmt - $discAmt));
                            $notesTxt = (string)($tx['notes'] ?? 'Merchant Discount');
                            $dtStr = getMerchantDate($tx['created_at'] ?? $tx['timestamp'] ?? $tx['date'] ?? '');
                            $hay = strtolower($txIdStr . ' ' . $custName . ' ' . $custEmail . ' ' . $cardNo . ' ' . $notesTxt);
                        ?>
                            <tr class="tx-row-item"
                                data-search="<?= h($hay) ?>"
                                data-tx-id="<?= h($txIdStr) ?>"
                                data-cust-name="<?= h($custName) ?>"
                                data-cust-email="<?= h($custEmail) ?>"
                                data-card="<?= h($cardNo) ?>"
                                data-orig="<?= h(money($origAmt)) ?>"
                                data-disc="<?= h('-' . money($discAmt) . ' (' . number_format($discPct, 1) . '%)') ?>"
                                data-final="<?= h(money($finalAmt)) ?>"
                                data-notes="<?= h($notesTxt) ?>"
                                data-date="<?= h($dtStr) ?>">
                                <td><span class="table-main"><?= h($txIdStr) ?></span></td>
                                <td>
                                    <span class="table-main"><?= h($custName) ?></span>
                                    <?php if ($custEmail !== ''): ?>
                                        <span class="table-muted"><?= h($custEmail) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="card-number"><?= h($cardNo) ?></span></td>
                                <td><?= money($origAmt) ?></td>
                                <td>
                                    <span class="discount-amount">-<?= money($discAmt) ?></span>
                                    <?php if ($discPct > 0): ?>
                                        <span class="table-muted"><?= number_format($discPct, 1) ?>% off</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="table-main"><?= money($finalAmt) ?></span></td>
                                <td><?= h($dtStr) ?></td>
                                <td onclick="event.stopPropagation()">
                                    <button type="button" class="btn-slip btn-view-slip">Slip</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</main>

<!-- TRANSACTION RECEIPT MODAL -->
<div class="slip-backdrop" id="slipModal">
    <div class="slip-box" onclick="event.stopPropagation()">
        <div class="slip-head">
            <h4>Discount Transaction Slip</h4>
            <button type="button" class="btn-slip" id="btnCloseSlip">&times;</button>
        </div>
        <div class="slip-line"><span>Store</span><strong id="slipStore"><?= h($storeName) ?></strong></div>
        <div class="slip-line"><span>Transaction ID</span><strong id="slipTxId">—</strong></div>
        <div class="slip-line"><span>Date</span><strong id="slipDate">—</strong></div>
        <div class="slip-line"><span>Customer</span><strong id="slipCustomer">—</strong></div>
        <div class="slip-line"><span>Card Number</span><strong id="slipCard">—</strong></div>
        <div class="slip-line"><span>Original Bill</span><strong id="slipOrig">—</strong></div>
        <div class="slip-line"><span>Discount</span><strong id="slipDisc" style="color:var(--success);">—</strong></div>
        <div class="slip-line"><span>Final Payable</span><strong id="slipFinal">—</strong></div>
        <div class="slip-line"><span>Notes</span><strong id="slipNotes">—</strong></div>
        <div class="slip-actions">
            <button type="button" class="btn-secondary" id="btnPrintSlip">
                <i class="fa-solid fa-print"></i> Print
            </button>
            <button type="button" class="btn-primary" id="btnDoneSlip">Close</button>
        </div>
    </div>
</div>

<div class="toast-notice" id="toastNotice"></div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

<script>
(function () {
    const customers = <?= json_encode($customerDirectory, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const customerMap = new Map();
    customers.forEach((c) => {
        customerMap.set(String(c.uid).toLowerCase(), c);
    });

    const toastEl = document.getElementById('toastNotice');
    let toastTimer = null;
    function showToast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.add('show');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('show'), 2500);
    }

    const statusBox = document.getElementById('scannerStatus');
    const statusText = document.getElementById('scannerStatusText');
    const verifiedBox = document.getElementById('customerVerifiedBox');
    const vName = document.getElementById('vCustomerName');
    const vMeta = document.getElementById('vCustomerMeta');

    const hiddenPayload = document.getElementById('verifiedQrPayload');
    const cardDisp = document.getElementById('customerCardDisplay');
    const nameDisp = document.getElementById('customerNameDisplay');
    const origInput = document.getElementById('originalAmount');
    const discInput = document.getElementById('discountPercent');
    const notesInput = document.getElementById('notes');
    const submitBtn = document.getElementById('btnSubmitDiscount');
    const clearBtn = document.getElementById('btnClearCustomer');

    const btnStart = document.getElementById('btnStartScan');
    const btnStop = document.getElementById('btnStopScan');
    let qrScanner = null;
    let isRunning = false;
    let scanLocked = false;

    function setScannerState(mode, text) {
        if (!statusBox || !statusText) return;
        statusBox.classList.remove('scanning', 'verified', 'failed');
        if (mode) statusBox.classList.add(mode);
        statusText.textContent = text;
    }

    function parseQR(raw) {
        const str = String(raw || '').trim();
        if (!/^KLICKCard\|/i.test(str)) return null;
        const parts = str.split('|');
        const map = {};
        parts.forEach((p) => {
            const idx = p.indexOf(':');
            if (idx > 0) {
                const k = p.slice(0, idx).trim().toUpperCase();
                const v = p.slice(idx + 1).trim();
                if (k) map[k] = v;
            }
        });
        if (!map.UID || !map.CARD || !map.TOKEN) return null;
        return {
            uid: map.UID,
            card: map.CARD.toUpperCase(),
            token: map.TOKEN,
            raw: str
        };
    }

    async function stopScanner() {
        if (!qrScanner || !isRunning) return;
        try {
            await qrScanner.stop();
        } catch (_) {}
        isRunning = false;
        if (btnStart) btnStart.disabled = false;
        if (btnStop) btnStop.disabled = true;
    }

    function clearVerifiedCustomer() {
        scanLocked = false;
        if (hiddenPayload) hiddenPayload.value = '';
        if (cardDisp) cardDisp.value = '';
        if (nameDisp) nameDisp.value = '';
        if (origInput) {
            origInput.value = '';
            origInput.disabled = true;
        }
        if (discInput) {
            discInput.value = '<?= h($defaultDiscount) ?>';
            discInput.disabled = true;
        }
        if (notesInput) {
            notesInput.value = '';
            notesInput.disabled = true;
        }
        if (submitBtn) submitBtn.disabled = true;
        if (clearBtn) clearBtn.disabled = true;
        verifiedBox?.classList.remove('show');
        updateCalculator();
        setScannerState('', 'Ready to scan next customer KLICKCard QR');
    }

    async function handleDecodedQR(decodedText) {
        if (scanLocked) return;

        const parsed = parseQR(decodedText);
        if (!parsed) {
            setScannerState('failed', 'Unrecognized QR format. Expected a KLICKCard customer QR.');
            return;
        }

        const matched = customerMap.get(parsed.uid.toLowerCase());
        if (!matched) {
            setScannerState('failed', 'Customer account not found in directory.');
            return;
        }

        if (String(matched.card).toUpperCase() !== parsed.card) {
            setScannerState('failed', 'Card number mismatch for this customer.');
            return;
        }

        if (String(matched.token) !== parsed.token) {
            setScannerState('failed', 'QR token is outdated or invalid. Ask customer to refresh.');
            return;
        }

        if (!['active', ''].includes(String(matched.status || '').toLowerCase())) {
            setScannerState('failed', 'Customer card status is ' + String(matched.status).toUpperCase() + '.');
            return;
        }

        scanLocked = true;
        await stopScanner();

        hiddenPayload.value = parsed.raw;
        cardDisp.value = matched.card;
        nameDisp.value = matched.name;

        [origInput, discInput, notesInput, submitBtn, clearBtn].forEach((el) => {
            if (el) el.disabled = false;
        });

        if (vName) vName.textContent = matched.name;
        if (vMeta) {
            vMeta.textContent = matched.card + (matched.email ? ' • ' + matched.email : '');
        }
        verifiedBox?.classList.add('show');
        setScannerState('verified', 'Verified active customer: ' + matched.name);
        showToast('Customer QR verified: ' + matched.name);
        origInput?.focus();
    }

    clearBtn?.addEventListener('click', clearVerifiedCustomer);

    // Live discount calculator
    const calcOrig = document.getElementById('calcOriginal');
    const calcDisc = document.getElementById('calcDiscount');
    const calcFinal = document.getElementById('calcFinal');

    function formatPeso(n) {
        return '₱' + Number(n || 0).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function updateCalculator() {
        const amt = Math.max(0, parseFloat(origInput?.value || '0') || 0);
        const pct = Math.min(100, Math.max(0, parseFloat(discInput?.value || '0') || 0));
        const saved = Math.round(amt * (pct / 100) * 100) / 100;
        const net = Math.max(0, Math.round((amt - saved) * 100) / 100);

        if (calcOrig) calcOrig.textContent = formatPeso(amt);
        if (calcDisc) calcDisc.textContent = '-' + formatPeso(saved);
        if (calcFinal) calcFinal.textContent = formatPeso(net);
    }

    origInput?.addEventListener('input', updateCalculator);
    discInput?.addEventListener('input', updateCalculator);
    updateCalculator();

    // Camera scanner controls
    async function startScanner() {
        if (typeof Html5Qrcode === 'undefined') {
            setScannerState('failed', 'QR scanner library failed to load.');
            return;
        }
        if (isRunning) return;

        try {
            if (!qrScanner) {
                qrScanner = new Html5Qrcode('reader');
            }
            setScannerState('scanning', 'Starting camera...');
            await qrScanner.start(
                { facingMode: 'environment' },
                { fps: 10, qrbox: { width: 220, height: 220 } },
                (decodedText) => {
                    handleDecodedQR(decodedText);
                },
                () => {}
            );
            isRunning = true;
            if (btnStart) btnStart.disabled = true;
            if (btnStop) btnStop.disabled = false;
            setScannerState('scanning', 'Scanning customer QR code...');
        } catch (err) {
            setScannerState('failed', 'Unable to access camera. Please check browser permissions.');
        }
    }

    btnStart?.addEventListener('click', startScanner);
    btnStop?.addEventListener('click', async () => {
        await stopScanner();
        if (!scanLocked) {
            setScannerState('', 'Camera stopped.');
        }
    });

    // Transaction search filter
    const txSearch = document.getElementById('txSearchInput');
    const txRows = Array.from(document.querySelectorAll('#merchantTxTable tbody tr.tx-row-item'));
    txSearch?.addEventListener('input', () => {
        const q = txSearch.value.trim().toLowerCase();
        txRows.forEach((r) => {
            const hay = r.getAttribute('data-search') || '';
            r.style.display = (q === '' || hay.includes(q)) ? '' : 'none';
        });
    });

    // Transaction slip modal
    const slipModal = document.getElementById('slipModal');
    function openSlipFromRow(row) {
        if (!slipModal || !row) return;
        document.getElementById('slipTxId').textContent = row.getAttribute('data-tx-id') || '—';
        document.getElementById('slipDate').textContent = row.getAttribute('data-date') || '—';
        const cName = row.getAttribute('data-cust-name') || '—';
        const cMail = row.getAttribute('data-cust-email') || '';
        document.getElementById('slipCustomer').textContent = cMail ? `${cName} (${cMail})` : cName;
        document.getElementById('slipCard').textContent = row.getAttribute('data-card') || '—';
        document.getElementById('slipOrig').textContent = row.getAttribute('data-orig') || '—';
        document.getElementById('slipDisc').textContent = row.getAttribute('data-disc') || '—';
        document.getElementById('slipFinal').textContent = row.getAttribute('data-final') || '—';
        document.getElementById('slipNotes').textContent = row.getAttribute('data-notes') || '—';
        slipModal.classList.add('open');
    }

    txRows.forEach((row) => {
        row.addEventListener('click', () => openSlipFromRow(row));
        row.querySelector('.btn-view-slip')?.addEventListener('click', (e) => {
            e.stopPropagation();
            openSlipFromRow(row);
        });
    });

    function closeSlip() {
        slipModal?.classList.remove('open');
    }
    document.getElementById('btnCloseSlip')?.addEventListener('click', closeSlip);
    document.getElementById('btnDoneSlip')?.addEventListener('click', closeSlip);
    slipModal?.addEventListener('click', closeSlip);
    document.getElementById('btnPrintSlip')?.addEventListener('click', () => window.print());

    // CSV Export of visible rows
    document.getElementById('btnExportCsv')?.addEventListener('click', () => {
        const visibleRows = txRows.filter((r) => r.style.display !== 'none');
        if (!visibleRows.length) {
            showToast('No transactions to export.');
            return;
        }
        const headers = ['Transaction ID', 'Customer', 'Email', 'Card Number', 'Original Bill', 'Discount', 'Final Amount', 'Notes', 'Date'];
        const lines = [headers.join(',')];
        visibleRows.forEach((r) => {
            const cols = [
                r.getAttribute('data-tx-id') || '',
                r.getAttribute('data-cust-name') || '',
                r.getAttribute('data-cust-email') || '',
                r.getAttribute('data-card') || '',
                r.getAttribute('data-orig') || '',
                r.getAttribute('data-disc') || '',
                r.getAttribute('data-final') || '',
                r.getAttribute('data-notes') || '',
                r.getAttribute('data-date') || ''
            ].map((val) => `"${String(val).replace(/"/g, '""')}"`);
            lines.push(cols.join(','));
        });

        const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'merchant-transactions-<?= date('Y-m-d') ?>.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        showToast('CSV exported.');
    });
})();
</script>

</body>
</html>
<?php
if (ob_get_level() > 0) {
    ob_end_flush();
}