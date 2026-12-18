<?php
// =====================================================
// KLICKCARD — MERCHANT DASHBOARD
// Customer QR Scanner + Discount Transaction
// File: merchant/merchant_dashboard.php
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
    } elseif ($originalAmount <= 0 || !is_finite($originalAmount) || $originalAmount > 100000000) {
        $errorMsg = 'Please enter a valid original bill amount.';
    } elseif (!is_finite($discountPct) || $discountPct < 0 || $discountPct > 100) {
        $errorMsg = 'Discount percentage must be between 0% and 100%.';
    } else {
        $resolvedUid = (string)$verifiedCustomer['uid'];
        $resolvedCard = (string)$verifiedCustomer['card_number'];
        $resolvedCustomerName = (string)($verifiedCustomer['name'] ?? 'KLICKCard Customer');
        $resolvedEmail = (string)($verifiedCustomer['email'] ?? '');

        $discountAmount = round($originalAmount * ($discountPct / 100), 2);
        $finalAmount = round(max(0, $originalAmount - $discountAmount), 2);

        $txId = 'TX-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));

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

        $saveTx = firebaseRequest("transactions/{$txId}", 'PUT', $txPayload);

        if (!empty($saveTx['ok'])) {
            $successMsg = "Discount successfully recorded for {$resolvedCustomerName} ({$txId}). "
                . "Savings: " . money($discountAmount)
                . " | Final payment: " . money($finalAmount);
        } else {
            $errorMsg = 'Failed to save transaction to Firebase: ' . ($saveTx['error'] ?? 'Unknown error');
        }
    }
}

// -----------------------------------------------------
// LOAD TRANSACTIONS
// -----------------------------------------------------
$txRes = firebaseRequest('transactions', 'GET');
$rawTxData = [];

if (!empty($txRes['ok']) && is_array($txRes['data'] ?? null) && !empty($txRes['data'])) {
    $rawTxData = $txRes['data'];
} else {
    $altRes = firebaseRequest('discounts', 'GET');
    if (!empty($altRes['ok']) && is_array($altRes['data'] ?? null)) {
        $rawTxData = $altRes['data'];
    }
}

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
            ($merchantEmail !== '' && $txMemail !== '' && $txMemail === $merchantEmail);

        if (!$belongsToMerchant) {
            continue;
        }

        $merchantTxs[] = $tx;

        $orig = (float)($tx['original_amount'] ?? $tx['bill_amount'] ?? $tx['amount'] ?? 0);
        $final = (float)($tx['final_amount'] ?? $tx['discounted_amount'] ?? $orig);
        $disc = (float)($tx['discount_amount'] ?? max(0, $orig - $final));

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
            $tx['customer_uid'] ?? $tx['card_number'] ?? $tx['customer_email'] ?? $tx['customer_name'] ?? ''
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

<!-- QR SCANNER LIBRARY WITH FALLBACK -->
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js" onerror="loadQrFallback()"></script>
<script>
function loadQrFallback() {
    if (document.getElementById('qrFallbackScript')) return;
    const s = document.createElement('script');
    s.id = 'qrFallbackScript';
    s.src = 'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js';
    document.head.appendChild(s);
}
</script>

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
button,input,select{font:inherit}
button,a{-webkit-tap-highlight-color:transparent}

.merchant-page{
    width:100%;
    max-width:1500px;
    margin:auto;
    padding:30px 28px 60px;
}

.hero{
    position:relative;display:flex;align-items:center;justify-content:space-between;
    gap:25px;overflow:hidden;padding:35px;margin-bottom:25px;color:white;border-radius:23px;
    background:radial-gradient(circle at 88% 12%,rgba(243,198,35,.22),transparent 27%),linear-gradient(125deg,#1d102f,#39205e 58%,#5b3097);
    box-shadow:0 18px 40px rgba(40,19,66,.16);
}
.hero-content,.hero-actions{position:relative;z-index:1}
.hero-tag{
    display:inline-flex;align-items:center;gap:8px;padding:8px 12px;
    border:1px solid rgba(243,198,35,.4);background:rgba(243,198,35,.13);
    border-radius:30px;color:var(--gold);font-size:10px;font-weight:900;letter-spacing:1px;
}
.hero h2{margin:16px 0 9px;font-size:clamp(25px,3vw,36px);font-weight:900;letter-spacing:-1.3px;overflow-wrap:anywhere}
.hero h2 span{color:var(--gold)}
.hero p{max-width:620px;margin:0;color:#d9cde9;font-size:12px;line-height:1.8}
.hero-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.merchant-info{
    padding:12px 16px;border:1px solid rgba(255,255,255,.17);
    background:rgba(255,255,255,.08);border-radius:12px;color:white;font-size:11px;line-height:1.8;
}
.merchant-info strong{color:var(--gold)}

.status-pill{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:30px;font-size:9px;font-weight:900;text-transform:uppercase}
.status-dot{width:7px;height:7px;border-radius:50%;background:currentColor}
.status-active{background:#e8f8ef;color:#087647}
.status-pending{background:#fff5dc;color:#9a6208}
.status-suspended{background:#fff0f2;color:#b4233b}

.alert{display:flex;align-items:flex-start;gap:12px;padding:15px 17px;margin-bottom:20px;border-radius:12px;font-size:12px;line-height:1.6;font-weight:600}
.alert-success{color:#087647;background:#eaf9f1;border:1px solid #bcebd2}
.alert-error{color:#b4233b;background:#fff0f2;border:1px solid #f4c3ca}

.stats-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:14px;margin-bottom:25px}
.stat-card{padding:18px;background:white;border:1px solid var(--border);border-radius:17px;box-shadow:var(--shadow);transition:.25s}
.stat-card:hover{transform:translateY(-4px);box-shadow:0 15px 35px rgba(38,20,62,.09)}
.stat-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
.stat-label{color:var(--muted);font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.45px}
.stat-icon{display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:11px;background:var(--primary-light);color:var(--primary);flex-shrink:0}
.stat-value{margin-top:14px;color:var(--primary-dark);font-size:clamp(18px,1.7vw,24px);font-weight:900;overflow-wrap:anywhere}
.stat-foot{margin-top:6px;color:var(--muted);font-size:9.5px}

.workspace{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(300px,.9fr);gap:20px;margin-bottom:22px}
.panel{min-width:0;padding:25px;background:white;border:1px solid var(--border);border-radius:18px;box-shadow:var(--shadow)}
.panel-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:22px;padding-bottom:17px;border-bottom:1px solid var(--border)}
.panel-title{display:flex;align-items:center;gap:12px}
.panel-icon{display:flex;align-items:center;justify-content:center;width:41px;height:41px;flex-shrink:0;border-radius:12px;color:var(--primary);background:var(--primary-light)}
.panel-heading h3{margin:0;color:var(--primary-dark);font-size:15px;font-weight:900}
.panel-heading p{margin:5px 0 0;color:var(--muted);font-size:10px;line-height:1.5}

.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.form-group{min-width:0}
.form-group.full{grid-column:1/-1}
.form-group label{display:block;margin-bottom:8px;color:#493465;font-size:10px;font-weight:900;letter-spacing:.35px}
.form-control{width:100%;height:46px;padding:0 13px;outline:none;border:1px solid #e4ddea;border-radius:10px;background:#fcfbfe;color:var(--text);font-size:12px;transition:.2s}
.form-control:focus{background:white;border-color:var(--primary);box-shadow:0 0 0 3px rgba(81,37,141,.10)}
.form-control:disabled{background:#f0edf3;color:#9b92a4;cursor:not-allowed}
.form-control::placeholder{color:#aaa1b4}

.calculator{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:20px;padding:16px;background:#faf8fd;border:1px solid var(--border);border-radius:13px}
.calc-label{display:block;color:var(--muted);font-size:9px;font-weight:900;text-transform:uppercase}
.calc-value{display:block;margin-top:7px;color:var(--primary-dark);font-size:14px;font-weight:900;overflow-wrap:anywhere}
.calc-result .calc-value{color:var(--success)}
.form-footer{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-top:20px}
.btn-secondary{
    display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;
    padding:0 15px;border:1px solid #ded4ed;border-radius:10px;background:#faf7fd;
    color:var(--primary);font-size:11px;font-weight:800;cursor:pointer;
}
.btn-secondary:hover{background:var(--primary-light)}
.btn-primary{
    display:inline-flex;align-items:center;justify-content:center;gap:9px;min-height:45px;
    padding:0 21px;border:0;border-radius:10px;background:var(--primary);
    color:white;font-size:11px;font-weight:900;cursor:pointer;transition:.2s;
}
.btn-primary:hover{background:#3c196d}
.btn-primary:disabled{opacity:.45;cursor:not-allowed}

/* CUSTOMER QR SCANNER */
.scanner-panel{display:flex;flex-direction:column}
.scanner-status{display:flex;align-items:center;gap:8px;padding:11px 13px;margin-bottom:12px;border-radius:10px;background:#f5f1fa;color:var(--primary);font-size:10px;font-weight:800}
.scanner-status .status-light{width:8px;height:8px;border-radius:50%;background:#a69ab6}
.scanner-status.scanning{background:#fff8e5;color:#8b6500}
.scanner-status.scanning .status-light{background:#e6a900;box-shadow:0 0 0 4px rgba(230,169,0,.12)}
.scanner-status.verified{background:#eaf9f1;color:#087647}
.scanner-status.verified .status-light{background:#16a36a}
.scanner-status.failed{background:#fff0f2;color:#b4233b}
.scanner-status.failed .status-light{background:#c33d54}

.camera-picker{margin-bottom:12px}
.camera-picker select{height:40px;font-size:11px}

.reader-shell{
    position:relative;
    width:100%;
    max-width:420px;
    aspect-ratio:1 / 1;
    margin:0 auto;
    border:1px dashed #cdbce4;
    border-radius:14px;
    background:#140b22;
    overflow:hidden;
}
#reader{
    width:100% !important;
    height:100% !important;
}
#reader video{
    display:block !important;
    width:100% !important;
    height:100% !important;
    border-radius:12px;
    object-fit:cover !important;
}
#reader__dashboard_section_csr button,#reader button{
    border:0!important;border-radius:8px!important;background:var(--primary)!important;
    color:white!important;padding:8px 12px!important;font-size:11px!important;cursor:pointer!important;
}
.scanner-help{margin:12px 0 0;color:var(--muted);font-size:10px;line-height:1.7}
.scanner-actions{display:flex;flex-wrap:wrap;gap:9px;margin-top:14px}
.scanner-actions button,.scanner-actions label{
    flex:1 1 120px;min-height:42px;border:0;border-radius:9px;font-size:10px;font-weight:900;
    cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px;
}
.btn-scan{background:var(--primary);color:white}
.btn-stop{background:#f2ecfa;color:var(--primary)}
.btn-upload{background:#fff5dc;color:#7a5200;border:1px solid #f0d78c!important}
.scanner-actions button:disabled{opacity:.45;cursor:not-allowed}

.customer-verified{display:none;margin-top:15px;padding:15px;border:1px solid #bcebd2;border-radius:13px;background:#f0fbf5}
.customer-verified.show{display:block}
.verified-heading{display:flex;align-items:center;gap:9px;margin-bottom:12px;color:#087647;font-size:11px;font-weight:900}
.verified-avatar{display:flex;align-items:center;justify-content:center;width:38px;height:38px;flex-shrink:0;border-radius:50%;background:#d8f4e4;color:#087647}
.verified-name{font-size:13px;font-weight:900;color:#184b35}
.verified-detail{margin-top:5px;color:#527565;font-size:10px;overflow-wrap:anywhere}
.verified-tag{display:inline-block;margin-top:10px;padding:5px 9px;border-radius:20px;background:#d8f4e4;color:#087647;font-size:9px;font-weight:900}

.transaction-panel{margin-top:22px}
.transaction-tools{display:flex;flex-wrap:wrap;align-items:center;gap:10px}
.search-box{position:relative;width:250px;max-width:100%}
.search-box i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#968ba4;font-size:12px}
.search-box input{padding-left:36px}
.table-wrap{width:100%;overflow-x:auto;border:1px solid var(--border);border-radius:12px}
table{width:100%;min-width:830px;border-collapse:collapse;background:white}
thead th{padding:15px;text-align:left;color:#59496e;background:#f6f2fb;border-bottom:1px solid var(--border);font-size:9px;font-weight:900;text-transform:uppercase;white-space:nowrap}
tbody td{padding:15px;border-bottom:1px solid #f0edf4;color:#493f56;font-size:11px;vertical-align:middle}
tbody tr:last-child td{border-bottom:0}
tbody tr:hover td{background:#fbf9fe}
.tx-row-item{cursor:pointer}
.table-main{color:var(--primary-dark);font-weight:800}
.table-muted{display:block;margin-top:5px;color:var(--muted);font-size:9px}
.card-number{display:inline-block;padding:5px 8px;border:1px solid #e8def5;border-radius:6px;background:#f5f0fc;color:var(--primary);font-family:monospace;font-size:9px;font-weight:900}
.discount-amount{color:var(--success);font-weight:900}
.btn-slip{padding:6px 10px;border-radius:8px;border:1px solid #dfd3f2;background:#f5f0fc;color:var(--primary);font-size:10px;font-weight:800;cursor:pointer}
.btn-slip:hover{background:var(--primary);color:#fff}
.empty-state{padding:48px 20px;text-align:center}
.empty-state i{margin-bottom:13px;color:#b7a6cd;font-size:35px}
.empty-state h4{margin:0;color:var(--primary-dark);font-size:13px}
.empty-state p{margin:7px 0 0;color:var(--muted);font-size:10px}

.slip-backdrop{position:fixed;inset:0;background:rgba(24,13,39,.56);display:none;align-items:center;justify-content:center;padding:16px;z-index:9999}
.slip-backdrop.open{display:flex}
.slip-box{width:100%;max-width:440px;background:#fff;border-radius:18px;padding:22px;box-shadow:0 22px 50px rgba(24,13,39,.25)}
.slip-head{display:flex;justify-content:space-between;align-items:center;padding-bottom:12px;margin-bottom:14px;border-bottom:1px solid var(--border)}
.slip-head h4{margin:0;font-size:14px;font-weight:900;color:var(--primary-dark)}
.slip-line{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px dashed #efeaf5;font-size:11.5px}
.slip-line:last-child{border-bottom:0}
.slip-line span{color:var(--muted)}
.slip-line strong{color:var(--primary-dark);text-align:right;overflow-wrap:anywhere}
.slip-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px}

.toast-notice{
    position:fixed;right:22px;bottom:22px;z-index:99999;padding:13px 17px;
    border:1px solid rgba(243,198,35,.45);border-radius:11px;background:var(--primary-dark);
    color:var(--gold);font-size:11px;font-weight:800;box-shadow:0 12px 30px rgba(24,13,39,.25);
    opacity:0;transform:translateY(10px);pointer-events:none;transition:.2s;
}
.toast-notice.show{opacity:1;transform:translateY(0)}

@media(max-width:1280px){.stats-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:1100px){.workspace{grid-template-columns:1fr}}
@media(max-width:700px){
    .merchant-page{padding:20px 13px 35px}
    .hero{align-items:flex-start;flex-direction:column;padding:24px 20px;border-radius:17px}
    .hero h2{font-size:25px}
    .hero-actions{width:100%}
    .merchant-info{width:100%}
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
@media(max-width:380px){.stats-grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/header.php'; ?>

<main class="merchant-page">

    <section class="hero">
        <div class="hero-content">
            <span class="hero-tag"><i class="fa-solid fa-store"></i> PARTNER PORTAL</span>
            <h2>Welcome, <span><?= h($merchantName) ?></span></h2>
            <p>Verify active KLICKCard holders via live camera scan or QR image upload before applying discounts.</p>
        </div>
        <div class="hero-actions">
            <div class="merchant-info">
                <div><strong>Card:</strong> <?= h($merchantCard) ?></div>
                <div><strong>Status:</strong> <span class="status-pill <?= h($statusClass) ?>"><span class="status-dot"></span><?= h($merchantStatus) ?></span></div>
            </div>
        </div>
    </section>

    <?php if ($successMsg !== ''): ?>
        <div class="alert alert-success"><i class="fa-solid fa-circle-check"></i><span><?= h($successMsg) ?></span></div>
    <?php endif; ?>

    <?php if ($errorMsg !== ''): ?>
        <div class="alert alert-error"><i class="fa-solid fa-circle-exclamation"></i><span><?= h($errorMsg) ?></span></div>
    <?php endif; ?>

    <section class="stats-grid">
        <div class="stat-card">
            <div class="stat-top"><span class="stat-label">Total Sales</span><span class="stat-icon"><i class="fa-solid fa-peso-sign"></i></span></div>
            <div class="stat-value"><?= money($totalVolume) ?></div>
            <div class="stat-foot">Net discounted volume</div>
        </div>
        <div class="stat-card">
            <div class="stat-top"><span class="stat-label">Discounts Given</span><span class="stat-icon"><i class="fa-solid fa-tags"></i></span></div>
            <div class="stat-value"><?= money($totalDiscountGiven) ?></div>
            <div class="stat-foot">All-time member savings</div>
        </div>
        <div class="stat-card">
            <div class="stat-top"><span class="stat-label">Today Sales</span><span class="stat-icon"><i class="fa-solid fa-calendar-day"></i></span></div>
            <div class="stat-value"><?= money($todayVolume) ?></div>
            <div class="stat-foot"><?= (int)$todayCount ?> tx today</div>
        </div>
        <div class="stat-card">
            <div class="stat-top"><span class="stat-label">Today Savings</span><span class="stat-icon"><i class="fa-solid fa-percent"></i></span></div>
            <div class="stat-value"><?= money($todayDiscountGiven) ?></div>
            <div class="stat-foot">Recorded today</div>
        </div>
        <div class="stat-card">
            <div class="stat-top"><span class="stat-label">Transactions</span><span class="stat-icon"><i class="fa-solid fa-receipt"></i></span></div>
            <div class="stat-value"><?= (int)$txCount ?></div>
            <div class="stat-foot">Completed records</div>
        </div>
        <div class="stat-card">
            <div class="stat-top"><span class="stat-label">Members Served</span><span class="stat-icon"><i class="fa-solid fa-users"></i></span></div>
            <div class="stat-value"><?= (int)$customerServedCount ?></div>
            <div class="stat-foot">Unique customers</div>
        </div>
    </section>

    <section class="workspace">
        <div class="panel">
            <div class="panel-heading">
                <div class="panel-title">
                    <span class="panel-icon"><i class="fa-solid fa-calculator"></i></span>
                    <div>
                        <h3>Record Discount Transaction</h3>
                        <p>Scan and verify a customer QR code first to unlock submission.</p>
                    </div>
                </div>
            </div>

            <form method="POST" action="" id="discountForm">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="record_discount">
                <input type="hidden" name="verified_qr_payload" id="verifiedQrPayload" value="">

                <div class="form-grid">
                    <div class="form-group">
                        <label for="customerNameDisplay">Verified Customer</label>
                        <input type="text" id="customerNameDisplay" class="form-control" placeholder="Scan QR code first" disabled>
                    </div>
                    <div class="form-group">
                        <label for="customerCardDisplay">Card Number</label>
                        <input type="text" id="customerCardDisplay" class="form-control" placeholder="KC-XXXX-XXXXXX" disabled>
                    </div>
                    <div class="form-group">
                        <label for="originalAmount">Original Bill Amount (₱)</label>
                        <input type="number" step="0.01" min="0.01" id="originalAmount" name="original_amount" class="form-control" placeholder="0.00" required>
                    </div>
                    <div class="form-group">
                        <label for="discountPercent">Discount (%)</label>
                        <input type="number" step="0.01" min="0" max="100" id="discountPercent" name="discount_percent" class="form-control" value="<?= h($defaultDiscount) ?>" required>
                    </div>
                    <div class="form-group full">
                        <label for="notes">Notes (Optional)</label>
                        <input type="text" id="notes" name="notes" class="form-control" value="KLICKCard Discount">
                    </div>
                </div>

                <div class="calculator">
                    <div><span class="calc-label">Original Bill</span><span class="calc-value" id="calcOriginal">₱0.00</span></div>
                    <div><span class="calc-label">Discount Savings</span><span class="calc-value" id="calcDiscount">₱0.00</span></div>
                    <div class="calc-result"><span class="calc-label">Final Payment</span><span class="calc-value" id="calcFinal">₱0.00</span></div>
                </div>

                <div class="form-footer">
                    <button type="button" class="btn-secondary" id="clearVerifiedBtn"><i class="fa-solid fa-rotate-left"></i> Clear Verified QR</button>
                    <button type="submit" class="btn-primary" id="submitDiscountBtn" disabled><i class="fa-solid fa-check"></i> Record Discount</button>
                </div>
            </form>
        </div>

        <div class="panel scanner-panel">
            <div class="panel-heading">
                <div class="panel-title">
                    <span class="panel-icon"><i class="fa-solid fa-qrcode"></i></span>
                    <div>
                        <h3>Customer QR Scanner</h3>
                        <p>Use Chrome/Safari over HTTPS for best live camera focus.</p>
                    </div>
                </div>
            </div>

            <div class="scanner-status" id="scannerStatus">
                <span class="status-light"></span>
                <span id="scannerStatusText">Ready to scan customer QR code.</span>
            </div>

            <div class="camera-picker">
                <select id="cameraSelect" class="form-control" aria-label="Select camera">
                    <option value="">Auto camera (Rear / Default)</option>
                </select>
            </div>

            <div class="reader-shell" id="readerShell">
                <div id="reader"></div>
            </div>

            <p class="scanner-help">
                Kung naka-Messenger browser ka o may screen glare, gamitin ang <strong>Upload QR Image</strong> sa ibaba.
            </p>

            <div class="scanner-actions">
                <button type="button" class="btn-scan" id="startScanBtn"><i class="fa-solid fa-camera"></i> Start Camera</button>
                <button type="button" class="btn-stop" id="stopScanBtn" disabled><i class="fa-solid fa-stop"></i> Stop</button>
                <label class="btn-upload" for="qrFileInput"><i class="fa-solid fa-image"></i> Upload QR Image</label>
                <input type="file" id="qrFileInput" accept="image/*" style="display:none;">
            </div>

            <div class="customer-verified" id="customerVerifiedBox">
                <div class="verified-heading">
                    <span class="verified-avatar"><i class="fa-solid fa-user-check"></i></span>
                    <div>
                        <div class="verified-name" id="verifiedName">—</div>
                        <div class="verified-detail" id="verifiedDetail">—</div>
                    </div>
                </div>
                <span class="verified-tag">ACTIVE MEMBER VERIFIED</span>
            </div>
        </div>
    </section>

    <section class="panel transaction-panel">
        <div class="panel-heading">
            <div class="panel-title">
                <span class="panel-icon"><i class="fa-solid fa-clock-rotate-left"></i></span>
                <div>
                    <h3>Recent Transactions</h3>
                    <p>Click any row to view its transaction slip.</p>
                </div>
            </div>
            <div class="transaction-tools">
                <div class="search-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="txSearchInput" class="form-control" placeholder="Search customer, card, ID...">
                </div>
            </div>
        </div>

        <div class="table-wrap">
            <?php if (empty($merchantTxs)): ?>
                <div class="empty-state">
                    <i class="fa-solid fa-receipt"></i>
                    <h4>No transactions yet</h4>
                    <p>Verified customer QR discounts will appear here.</p>
                </div>
            <?php else: ?>
                <table id="txTable">
                    <thead>
                        <tr>
                            <th>TX ID</th>
                            <th>Customer</th>
                            <th>Card</th>
                            <th>Original</th>
                            <th>Discount</th>
                            <th>Final</th>
                            <th>Date</th>
                            <th>Slip</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($merchantTxs as $tx): ?>
                            <?php
                                $txIdRow = (string)($tx['id'] ?? '');
                                $custNameRow = (string)($tx['customer_name'] ?? 'Customer');
                                $custEmailRow = (string)($tx['customer_email'] ?? '');
                                $cardRow = (string)($tx['card_number'] ?? '');
                                $origRow = (float)($tx['original_amount'] ?? $tx['amount'] ?? 0);
                                $discPctRow = (float)($tx['discount_percent'] ?? 0);
                                $discAmtRow = (float)($tx['discount_amount'] ?? max(0, $origRow - (float)($tx['final_amount'] ?? $origRow)));
                                $finalRow = (float)($tx['final_amount'] ?? max(0, $origRow - $discAmtRow));
                                $dateRawRow = (string)($tx['created_at'] ?? $tx['date'] ?? '');
                                $dateDispRow = getMerchantDate($dateRawRow);
                                $notesRow = (string)($tx['notes'] ?? 'KLICKCard Discount');
                                $txJson = htmlspecialchars(json_encode([
                                    'id' => $txIdRow,
                                    'customer_name' => $custNameRow,
                                    'customer_email' => $custEmailRow,
                                    'card_number' => $cardRow,
                                    'original_amount' => money($origRow),
                                    'discount_percent' => $discPctRow . '%',
                                    'discount_amount' => money($discAmtRow),
                                    'final_amount' => money($finalRow),
                                    'notes' => $notesRow,
                                    'date' => $dateDispRow,
                                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                            ?>
                            <tr class="tx-row-item" data-tx="<?= $txJson ?>">
                                <td><span class="table-main"><?= h($txIdRow) ?></span></td>
                                <td>
                                    <span class="table-main"><?= h($custNameRow) ?></span>
                                    <?php if ($custEmailRow !== ''): ?><span class="table-muted"><?= h($custEmailRow) ?></span><?php endif; ?>
                                </td>
                                <td><span class="card-number"><?= h($cardRow !== '' ? $cardRow : '—') ?></span></td>
                                <td><?= money($origRow) ?></td>
                                <td><span class="discount-amount">-<?= money($discAmtRow) ?> (<?= h($discPctRow) ?>%)</span></td>
                                <td><span class="table-main"><?= money($finalRow) ?></span></td>
                                <td><?= h($dateDispRow) ?></td>
                                <td><button type="button" class="btn-slip open-slip-btn">Slip</button></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </section>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

<div class="slip-backdrop" id="slipModal" aria-hidden="true">
    <div class="slip-box">
        <div class="slip-head">
            <h4>Transaction Slip</h4>
            <button type="button" class="btn-slip" id="closeSlipBtn">Close</button>
        </div>
        <div id="slipBody"></div>
        <div class="slip-actions">
            <button type="button" class="btn-secondary" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
        </div>
    </div>
</div>

<div class="toast-notice" id="toastNotice"></div>

<script>
(function () {
    const customerDirectory = <?= json_encode($customerDirectory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const directoryByUid = {};
    customerDirectory.forEach(c => { directoryByUid[c.uid] = c; });

    const readerShell = document.getElementById('readerShell');
    const cameraSelect = document.getElementById('cameraSelect');
    const scannerStatus = document.getElementById('scannerStatus');
    const scannerStatusText = document.getElementById('scannerStatusText');
    const startScanBtn = document.getElementById('startScanBtn');
    const stopScanBtn = document.getElementById('stopScanBtn');
    const qrFileInput = document.getElementById('qrFileInput');
    const clearVerifiedBtn = document.getElementById('clearVerifiedBtn');
    const submitDiscountBtn = document.getElementById('submitDiscountBtn');
    const verifiedQrPayloadInput = document.getElementById('verifiedQrPayload');
    const customerNameDisplay = document.getElementById('customerNameDisplay');
    const customerCardDisplay = document.getElementById('customerCardDisplay');
    const verifiedBox = document.getElementById('customerVerifiedBox');
    const verifiedName = document.getElementById('verifiedName');
    const verifiedDetail = document.getElementById('verifiedDetail');
    const originalAmountInput = document.getElementById('originalAmount');
    const discountPercentInput = document.getElementById('discountPercent');
    const calcOriginal = document.getElementById('calcOriginal');
    const calcDiscount = document.getElementById('calcDiscount');
    const calcFinal = document.getElementById('calcFinal');
    const toastNotice = document.getElementById('toastNotice');

    let html5QrCode = null;
    let isScanning = false;
    let isStarting = false;
    let isHandlingScan = false;

    function showToast(msg) {
        if (!toastNotice) return;
        toastNotice.textContent = msg;
        toastNotice.classList.add('show');
        clearTimeout(showToast._t);
        showToast._t = setTimeout(() => toastNotice.classList.remove('show'), 2800);
    }

    function setScannerState(state, text) {
        scannerStatus.className = 'scanner-status ' + state;
        scannerStatusText.textContent = text;
    }

    function parsePayload(raw) {
        const text = String(raw || '').trim();
        if (!/^KLICKCard\|/i.test(text)) return null;
        const map = {};
        text.split('|').forEach(part => {
            const idx = part.indexOf(':');
            if (idx > 0) {
                map[part.slice(0, idx).trim().toUpperCase()] = part.slice(idx + 1).trim();
            }
        });
        if (!map.UID || !map.CARD || !map.TOKEN) return null;
        return { uid: map.UID, card: map.CARD.toUpperCase(), token: map.TOKEN, raw: text };
    }

    function applyVerifiedCustomer(parsed) {
        const record = directoryByUid[parsed.uid];
        if (!record) {
            setScannerState('failed', 'Customer not found in directory.');
            showToast('Unrecognized customer QR code.');
            return false;
        }
        if (record.card.toUpperCase() !== parsed.card) {
            setScannerState('failed', 'Card number mismatch.');
            showToast('Card number does not match customer record.');
            return false;
        }
        if (record.status !== 'active' && record.status !== '') {
            setScannerState('failed', 'Customer card is ' + record.status + '.');
            showToast('Customer card is not active.');
            return false;
        }

        verifiedQrPayloadInput.value = parsed.raw;
        customerNameDisplay.value = record.name;
        customerCardDisplay.value = record.card;
        verifiedName.textContent = record.name;
        verifiedDetail.textContent = (record.email ? record.email + ' • ' : '') + record.card;
        verifiedBox.classList.add('show');
        submitDiscountBtn.disabled = false;
        setScannerState('verified', 'Verified: ' + record.name);
        showToast('Customer QR verified.');
        return true;
    }

    function clearVerified() {
        verifiedQrPayloadInput.value = '';
        customerNameDisplay.value = '';
        customerCardDisplay.value = '';
        verifiedBox.classList.remove('show');
        submitDiscountBtn.disabled = true;
        setScannerState('', 'Ready to scan customer QR code.');
    }

    async function handleDecodedQr(decodedText) {
        if (isHandlingScan) return;
        isHandlingScan = true;

        const parsed = parsePayload(decodedText);
        if (!parsed) {
            setScannerState('failed', 'Invalid KLICKCard QR format.');
            showToast('Invalid QR format.');
            isHandlingScan = false;
            return;
        }

        await stopScanner();
        applyVerifiedCustomer(parsed);
        isHandlingScan = false;
    }

    async function waitForHtml5Qr(timeoutMs = 2500) {
        const start = Date.now();
        while (typeof Html5Qrcode === 'undefined' && (Date.now() - start) < timeoutMs) {
            await new Promise(r => setTimeout(r, 120));
        }
        return typeof Html5Qrcode !== 'undefined';
    }

    async function populateCameras() {
        if (!cameraSelect || typeof Html5Qrcode === 'undefined') return;
        try {
            const cameras = await Html5Qrcode.getCameras();
            if (!Array.isArray(cameras) || cameras.length === 0) return;

            const currentVal = cameraSelect.value;
            cameraSelect.innerHTML = '<option value="">Auto camera (Rear / Default)</option>';
            cameras.forEach((cam, idx) => {
                const opt = document.createElement('option');
                opt.value = cam.id;
                opt.textContent = cam.label || ('Camera ' + (idx + 1));
                cameraSelect.appendChild(opt);
            });

            if (currentVal && Array.from(cameraSelect.options).some(o => o.value === currentVal)) {
                cameraSelect.value = currentVal;
            }
        } catch (_) {}
    }

    async function unlockVideoPreview() {
        const vid = document.querySelector('#reader video');
        if (!vid) return false;
        vid.setAttribute('playsinline', 'true');
        vid.setAttribute('autoplay', 'true');
        vid.muted = true;
        try { await vid.play(); } catch (_) {}
        return vid.videoWidth > 0 || vid.readyState >= 2;
    }

    async function startScanner() {
        if (isScanning || isStarting) return;
        isStarting = true;

        if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setScannerState('failed', 'HTTPS and a modern browser (Chrome/Safari) are required for camera access.');
            isStarting = false;
            return;
        }

        const ready = await waitForHtml5Qr();
        if (!ready) {
            setScannerState('failed', 'QR library failed to load. Use Upload QR Image.');
            isStarting = false;
            return;
        }

        const readerEl = document.getElementById('reader');
        if (readerEl) readerEl.innerHTML = '';

        html5QrCode = new Html5Qrcode('reader', { verbose: false });

        const selectedId = cameraSelect ? cameraSelect.value : '';
        const sourcesToTry = selectedId
            ? [selectedId, { facingMode: 'environment' }, { facingMode: 'user' }]
            : [{ facingMode: 'environment' }, { facingMode: 'user' }];

        const qrConfig = {
            fps: 10,
            qrbox: { width: 200, height: 200 },
            disableFlip: false
        };

        setScannerState('scanning', 'Requesting camera permission...');
        startScanBtn.disabled = true;

        let started = false;
        let lastErr = null;

        for (const src of sourcesToTry) {
            try {
                await html5QrCode.start(
                    src,
                    qrConfig,
                    (decodedText) => { handleDecodedQr(decodedText); },
                    () => {}
                );
                started = true;
                break;
            } catch (err) {
                lastErr = err;
                try { await html5QrCode.clear(); } catch (_) {}
                html5QrCode = new Html5Qrcode('reader', { verbose: false });
            }
        }

        isStarting = false;

        if (!started) {
            isScanning = false;
            readerShell?.classList.remove('active');
            startScanBtn.disabled = false;
            stopScanBtn.disabled = true;
            const name = (lastErr && lastErr.name) ? lastErr.name : 'CameraError';
            const msg = (lastErr && lastErr.message) ? lastErr.message : 'Camera permission blocked or unavailable.';
            setScannerState('failed', 'Camera error (' + name + '): ' + msg);
            return;
        }

        isScanning = true;
        stopScanBtn.disabled = false;
        readerShell?.classList.add('active');

        const hasFrames = await unlockVideoPreview();
        await populateCameras();
        setScannerState(
            'scanning',
            hasFrames
                ? 'Camera live — itapat ang QR sa loob ng box.'
                : 'Camera active — naghihintay ng video frame...'
        );
    }

    async function stopScanner() {
        readerShell?.classList.remove('active');
        if (!html5QrCode || !isScanning) {
            isScanning = false;
            startScanBtn.disabled = false;
            stopScanBtn.disabled = true;
            return;
        }
        try {
            await html5QrCode.stop();
            await html5QrCode.clear();
        } catch (e) {}
        html5QrCode = null;
        isScanning = false;
        startScanBtn.disabled = false;
        stopScanBtn.disabled = true;
        if (!verifiedQrPayloadInput.value) {
            setScannerState('', 'Scanner stopped.');
        }
    }

    cameraSelect?.addEventListener('change', async () => {
        if (isScanning) {
            await stopScanner();
            await startScanner();
        }
    });

    qrFileInput.addEventListener('change', async (e) => {
        const file = e.target.files && e.target.files[0];
        if (!file) return;

        const ready = await waitForHtml5Qr();
        if (!ready) {
            setScannerState('failed', 'QR library failed to load.');
            return;
        }

        if (isScanning) {
            await stopScanner();
        }
        const readerEl = document.getElementById('reader');
        if (readerEl) readerEl.innerHTML = '';
        html5QrCode = new Html5Qrcode('reader', { verbose: false });

        setScannerState('scanning', 'Reading QR image...');
        try {
            const decodedText = await html5QrCode.scanFile(file, true);
            await handleDecodedQr(decodedText);
        } catch (err) {
            setScannerState('failed', 'Could not read QR from image. Try a clearer photo.');
            showToast('QR image unreadable.');
        } finally {
            qrFileInput.value = '';
        }
    });

    function updateCalculator() {
        const orig = Math.max(0, parseFloat(originalAmountInput.value) || 0);
        const pct = Math.min(100, Math.max(0, parseFloat(discountPercentInput.value) || 0));
        const disc = orig * (pct / 100);
        const finalAmt = Math.max(0, orig - disc);
        calcOriginal.textContent = '₱' + orig.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        calcDiscount.textContent = '₱' + disc.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        calcFinal.textContent = '₱' + finalAmt.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    originalAmountInput.addEventListener('input', updateCalculator);
    discountPercentInput.addEventListener('input', updateCalculator);
    startScanBtn.addEventListener('click', startScanner);
    stopScanBtn.addEventListener('click', stopScanner);
    clearVerifiedBtn.addEventListener('click', clearVerified);
    updateCalculator();

    const txSearchInput = document.getElementById('txSearchInput');
    if (txSearchInput) {
        txSearchInput.addEventListener('input', () => {
            const q = txSearchInput.value.trim().toLowerCase();
            document.querySelectorAll('#txTable tbody tr').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
        });
    }

    const slipModal = document.getElementById('slipModal');
    const slipBody = document.getElementById('slipBody');
    const closeSlipBtn = document.getElementById('closeSlipBtn');

    document.querySelectorAll('.tx-row-item').forEach(row => {
        row.addEventListener('click', () => {
            const raw = row.getAttribute('data-tx');
            if (!raw) return;
            const tx = JSON.parse(raw);
            slipBody.innerHTML = [
                ['TX ID', tx.id],
                ['Customer', tx.customer_name],
                ['Card', tx.card_number || '—'],
                ['Original Bill', tx.original_amount],
                ['Discount', '-' + tx.discount_amount + ' (' + tx.discount_percent + ')'],
                ['Final Payment', tx.final_amount],
                ['Notes', tx.notes || '—'],
                ['Date', tx.date]
            ].map(([k, v]) => `<div class="slip-line"><span>${k}</span><strong>${v}</strong></div>`).join('');
            slipModal.classList.add('open');
        });
    });

    closeSlipBtn.addEventListener('click', () => slipModal.classList.remove('open'));
    slipModal.addEventListener('click', (e) => {
        if (e.target === slipModal) slipModal.classList.remove('open');
    });
})();
</script>
</body>
</html>