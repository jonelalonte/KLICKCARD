<?php
// =====================================================
// KLICKCARD — SUPER ADMIN DASHBOARD
// File: super_admin/dashboard.php
// =====================================================

ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/firebase.php';

// -----------------------------------------------------
// SUPER ADMIN ACCESS GUARD
// -----------------------------------------------------
$currentRole = strtolower(trim((string)($_SESSION['user_role'] ?? '')));

if (empty($_SESSION['user_id']) || !in_array($currentRole, ['super_admin', 'superadmin'], true)) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Location: ../auth/login.php');
    exit;
}

$superAdminEmail = (string)($_SESSION['user_email'] ?? 'Super Administrator');
$superAdminName = (string)($_SESSION['user_name'] ?? 'Super Admin');
$currentSessionUid = preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string)($_SESSION['user_id'] ?? ''))));

$successMsg = '';
$errorMsg = '';

// -----------------------------------------------------
// HELPERS
// -----------------------------------------------------
function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($amount): string
{
    return '₱' . number_format((float)$amount, 2);
}

function getRoleClass($role): string
{
    $role = strtolower(trim((string)$role));
    if ($role === 'superadmin') {
        $role = 'super_admin';
    }
    return in_array($role, ['super_admin', 'admin', 'merchant', 'agent', 'customer'], true)
        ? 'role-' . $role
        : 'role-customer';
}

function getStatusClass($status): string
{
    $status = strtolower(trim((string)$status));
    return in_array($status, ['active', 'pending', 'suspended'], true)
        ? 'status-' . $status
        : 'status-pending';
}

function appendAuditLog(string $actorEmail, string $actionType, string $targetUid, string $summary): void
{
    $entry = [
        'actor' => $actorEmail,
        'action' => $actionType,
        'target_uid' => $targetUid,
        'summary' => $summary,
        'created_at' => date('c'),
    ];
    firebaseRequest('audit_logs', 'POST', $entry);
}

// -----------------------------------------------------
// UPDATE USER ROLE / CARD STATUS
// -----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_account') {
    $targetUid = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($_POST['target_uid'] ?? '')));
    $newRole = strtolower(trim($_POST['new_role'] ?? 'customer'));
    if ($newRole === 'superadmin') $newRole = 'super_admin';
    $newStatus = strtolower(trim($_POST['new_status'] ?? 'active'));

    $validRoles = ['customer', 'merchant', 'agent', 'admin', 'super_admin'];
    $validStatuses = ['active', 'pending', 'suspended'];

    if ($targetUid === '') {
        $errorMsg = 'Invalid account UID.';
    } elseif (!in_array($newRole, $validRoles, true)) {
        $errorMsg = 'Invalid account role.';
    } elseif ($currentSessionUid !== '' && $targetUid === $currentSessionUid && $newRole !== 'super_admin') {
        $errorMsg = 'Hindi maaaring alisin ang sariling Super Admin access.';
    } elseif (!in_array($newStatus, $validStatuses, true)) {
        $errorMsg = 'Invalid card status.';
    } else {
        $patchRes = firebaseRequest("users/{$targetUid}", 'PATCH', [
            'role' => $newRole,
            'card_status' => $newStatus,
            'updated_at' => date('c'),
            'updated_by' => $superAdminEmail
        ]);

        if ($patchRes['ok']) {
            if ($newRole === 'merchant') {
                $existingUser = firebaseRequest("users/{$targetUid}", 'GET');
                $uData = is_array($existingUser['data'] ?? null) ? $existingUser['data'] : [];
                $existingMerchant = firebaseRequest("merchants/{$targetUid}", 'GET');
                $mData = is_array($existingMerchant['data'] ?? null) ? $existingMerchant['data'] : [];

                firebaseRequest("merchants/{$targetUid}", 'PUT', [
                    'uid' => $targetUid,
                    'owner_name' => (string)($uData['name'] ?? ($mData['owner_name'] ?? $targetUid)),
                    'store_name' => (string)($uData['store_name'] ?? ($mData['store_name'] ?? ($uData['name'] ?? $targetUid))),
                    'email' => (string)($uData['email'] ?? ($mData['email'] ?? '')),
                    'mobile' => (string)($uData['mobile'] ?? ($mData['mobile'] ?? '')),
                    'discount_percent' => (float)($mData['discount_percent'] ?? 10),
                    'min_spend' => (float)($mData['min_spend'] ?? 0),
                    'status' => $newStatus,
                    'updated_at' => date('c')
                ]);
            }
            appendAuditLog(
                $superAdminEmail,
                'UPDATE_ACCOUNT',
                $targetUid,
                "Role -> {$newRole}, Status -> {$newStatus}"
            );
            $successMsg = "Updated account ({$targetUid}) to role: " . strtoupper($newRole) . " • status: " . strtoupper($newStatus) . ".";
        } else {
            $errorMsg = 'Hindi na-update ang account sa Firebase: ' . ($patchRes['error'] ?? 'Unknown error');
        }
    }
}

// -----------------------------------------------------
// ROTATE QR TOKEN / RE-ISSUE CARD NUMBER
// -----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rotate_qr') {
    $targetUid = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($_POST['target_uid'] ?? '')));
    $reissueCard = !empty($_POST['reissue_card']);

    if ($targetUid === '') {
        $errorMsg = 'Invalid account UID for QR rotation.';
    } else {
        $userLookup = firebaseRequest("users/{$targetUid}", 'GET');
        if (!$userLookup['ok'] || !is_array($userLookup['data'] ?? null) || empty($userLookup['data'])) {
            $errorMsg = 'Hindi nahanap ang account para i-rotate ang QR.';
        } else {
            try {
                $uData = $userLookup['data'];
                $cardNumber = (string)($uData['card_number'] ?? '');
                if ($reissueCard || $cardNumber === '') {
                    $year = date('Y');
                    $randHex = strtoupper(bin2hex(random_bytes(3)));
                    $cardNumber = "KC-{$year}-{$randHex}";
                }
                $newQrToken = bin2hex(random_bytes(12));
                $newQrPayload = "KLICKCard|UID:{$targetUid}|CARD:{$cardNumber}|TOKEN:{$newQrToken}";

                $patchRes = firebaseRequest("users/{$targetUid}", 'PATCH', [
                    'card_number' => $cardNumber,
                    'qr_token' => $newQrToken,
                    'qr_payload' => $newQrPayload,
                    'qr_rotated_at' => date('c'),
                    'updated_at' => date('c'),
                    'updated_by' => $superAdminEmail,
                ]);

                if ($patchRes['ok']) {
                    appendAuditLog(
                        $superAdminEmail,
                        'ROTATE_QR',
                        $targetUid,
                        ($reissueCard ? 'Re-issued card ' . $cardNumber . ' & rotated QR token' : 'Rotated QR token for ' . $cardNumber)
                    );
                    $successMsg = "Na-rotate ang QR ng {$targetUid}" . ($reissueCard ? " at na-issue ang bagong card: {$cardNumber}." : ".");
                } else {
                    $errorMsg = 'Hindi na-rotate ang QR sa Firebase: ' . ($patchRes['error'] ?? 'Unknown error');
                }
            } catch (Throwable $e) {
                $errorMsg = 'May error sa pag-rotate ng QR: ' . $e->getMessage();
            }
        }
    }
}

// -----------------------------------------------------
// UPDATE MERCHANT DISCOUNT & SETTINGS
// -----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_merchant_settings') {
    $targetUid = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($_POST['target_uid'] ?? '')));
    $discountPercent = (float)($_POST['discount_percent'] ?? 0);
    $minSpend = (float)($_POST['min_spend'] ?? 0);

    if ($targetUid === '') {
        $errorMsg = 'Invalid merchant UID.';
    } elseif ($discountPercent < 0 || $discountPercent > 90) {
        $errorMsg = 'Ang discount % ay dapat nasa pagitan ng 0% hanggang 90%.';
    } elseif ($minSpend < 0) {
        $errorMsg = 'Ang minimum spend ay hindi maaaring negative.';
    } else {
        $patchMerchant = firebaseRequest("merchants/{$targetUid}", 'PATCH', [
            'discount_percent' => $discountPercent,
            'min_spend' => $minSpend,
            'updated_at' => date('c'),
            'updated_by' => $superAdminEmail,
        ]);

        if ($patchMerchant['ok']) {
            firebaseRequest("users/{$targetUid}", 'PATCH', [
                'discount_percent' => $discountPercent,
                'min_spend' => $minSpend,
                'updated_at' => date('c'),
            ]);
            appendAuditLog(
                $superAdminEmail,
                'MERCHANT_SETTINGS',
                $targetUid,
                "Discount: {$discountPercent}%, Min Spend: ₱" . number_format($minSpend, 2)
            );
            $successMsg = "Na-save ang merchant settings para sa {$targetUid} ({$discountPercent}% discount, min spend ₱" . number_format($minSpend, 2) . ").";
        } else {
            $errorMsg = 'Hindi na-save ang merchant settings: ' . ($patchMerchant['error'] ?? 'Unknown error');
        }
    }
}

// -----------------------------------------------------
// ADD ACCOUNT
// -----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_account') {
    $role = strtolower(trim($_POST['role'] ?? 'merchant'));
    if ($role === 'superadmin') $role = 'super_admin';
    $name = trim($_POST['name'] ?? '');
    $storeName = trim($_POST['store_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $mobile = trim($_POST['mobile'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $cardStatus = strtolower(trim($_POST['card_status'] ?? 'active'));

    $allowedRoles = ['merchant', 'customer', 'agent', 'admin', 'super_admin'];
    $allowedStatuses = ['active', 'pending', 'suspended'];

    if (!in_array($role, $allowedRoles, true)) {
        $errorMsg = 'Invalid role selected.';
    } elseif (!in_array($cardStatus, $allowedStatuses, true)) {
        $cardStatus = 'active';
    } elseif ($name === '' || $email === '') {
        $errorMsg = 'Ilagay ang Full Name at Email Address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Maglagay ng valid na email address.';
    } elseif (strlen($password) > 0 && strlen($password) < 8) {
        $errorMsg = 'Ang password ay dapat may minimum na 8 characters.';
    } else {
        $uid = preg_replace('/[^a-z0-9]/', '_', $email);
        $existing = firebaseRequest("users/{$uid}", 'GET');

        if (!$existing['ok']) {
            $errorMsg = 'Hindi ma-check ang Firebase account: ' . ($existing['error'] ?? 'Connection error');
        } elseif (is_array($existing['data'] ?? null) && !empty($existing['data'])) {
            $errorMsg = "May existing account na para sa {$email}.";
        } else {
            try {
                $year = date('Y');
                $randHex = strtoupper(bin2hex(random_bytes(3)));
                $cardNumber = "KC-{$year}-{$randHex}";
                $qrToken = bin2hex(random_bytes(12));
                $qrPayload = "KLICKCard|UID:{$uid}|CARD:{$cardNumber}|TOKEN:{$qrToken}";
                $rawPassword = $password !== '' ? $password : 'KlickCard123!';

                $newUser = [
                    'uid' => $uid,
                    'name' => $name,
                    'email' => $email,
                    'mobile' => $mobile,
                    'password_hash' => password_hash($rawPassword, PASSWORD_DEFAULT),
                    'role' => $role,
                    'card_number' => $cardNumber,
                    'card_status' => $cardStatus,
                    'qr_token' => $qrToken,
                    'qr_payload' => $qrPayload,
                    'created_at' => date('c'),
                    'created_by' => $superAdminEmail
                ];
                if ($role === 'merchant') {
                    $newUser['store_name'] = $storeName !== '' ? $storeName : $name;
                    $newUser['discount_percent'] = 10;
                    $newUser['min_spend'] = 0;
                }

                $saveRes = firebaseRequest("users/{$uid}", 'PUT', $newUser);
                if ($saveRes['ok']) {
                    if ($role === 'merchant') {
                        firebaseRequest("merchants/{$uid}", 'PUT', [
                            'uid' => $uid,
                            'owner_name' => $name,
                            'store_name' => $storeName !== '' ? $storeName : $name,
                            'email' => $email,
                            'mobile' => $mobile,
                            'discount_percent' => 10,
                            'min_spend' => 0,
                            'status' => $cardStatus,
                            'created_at' => date('c')
                        ]);
                    }
                    appendAuditLog(
                        $superAdminEmail,
                        'CREATE_ACCOUNT',
                        $uid,
                        "Created {$role} ({$email}) with card {$cardNumber}"
                    );
                    $successMsg = strtoupper($role) . " account successfully created for {$name}. Card Number: {$cardNumber}";
                } else {
                    $errorMsg = 'Hindi na-save sa Firebase: ' . ($saveRes['error'] ?? 'Unknown error');
                }
            } catch (Throwable $e) {
                $errorMsg = 'May error sa paggawa ng account: ' . $e->getMessage();
            }
        }
    }
}

// -----------------------------------------------------
// DELETE ACCOUNT
// -----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_account') {
    $targetUid = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($_POST['target_uid'] ?? '')));

    if ($targetUid === '') {
        $errorMsg = 'Invalid account UID.';
    } elseif ($currentSessionUid !== '' && $targetUid === $currentSessionUid) {
        $errorMsg = 'Hindi maaaring i-delete ang kasalukuyang Super Admin account.';
    } else {
        $deleteRes = firebaseRequest("users/{$targetUid}", 'DELETE');
        if (!empty($deleteRes['ok'])) {
            firebaseRequest("merchants/{$targetUid}", 'DELETE');
            appendAuditLog(
                $superAdminEmail,
                'DELETE_ACCOUNT',
                $targetUid,
                "Deleted account {$targetUid}"
            );
            $successMsg = "Account {$targetUid} successfully deleted.";
        } else {
            $errorMsg = 'Hindi ma-delete ang account sa Firebase: ' . ($deleteRes['error'] ?? 'Unknown error');
        }
    }
}

// -----------------------------------------------------
// FETCH USERS & MERCHANTS SETTINGS
// -----------------------------------------------------
$usersRes = firebaseRequest('users', 'GET');
$merchantsRes = firebaseRequest('merchants', 'GET');
$merchantsMap = (is_array($merchantsRes['data'] ?? null)) ? $merchantsRes['data'] : [];

$usersList = [];
$merchantCount = 0;
$customerCount = 0;
$agentCount = 0;
$adminCount = 0;
$superAdminCount = 0;
$joinsByMonth = [];

if ($usersRes['ok'] && is_array($usersRes['data'])) {
    foreach ($usersRes['data'] as $key => $user) {
        if (!is_array($user)) continue;

        $uid = (string)($user['uid'] ?? $key);
        $cardNumber = (string)($user['card_number'] ?? '');
        $qrToken = (string)($user['qr_token'] ?? '');
        $qrPayload = (string)($user['qr_payload'] ?? '');

        if ($qrPayload === '') {
            $token = $qrToken !== '' ? $qrToken : substr(md5($uid . $cardNumber), 0, 24);
            $qrPayload = "KLICKCard|UID:{$uid}|CARD:{$cardNumber}|TOKEN:{$token}";
        }

        $mRecord = is_array($merchantsMap[$uid] ?? null) ? $merchantsMap[$uid] : [];
        $user['uid'] = $uid;
        $user['qr_payload'] = $qrPayload;
        $user['discount_percent'] = isset($mRecord['discount_percent'])
            ? (float)$mRecord['discount_percent']
            : (float)($user['discount_percent'] ?? 10);
        $user['min_spend'] = isset($mRecord['min_spend'])
            ? (float)$mRecord['min_spend']
            : (float)($user['min_spend'] ?? 0);

        $role = strtolower(trim((string)($user['role'] ?? 'customer')));
        switch ($role) {
            case 'super_admin':
            case 'superadmin':
                $superAdminCount++;
                break;
            case 'admin':
                $adminCount++;
                break;
            case 'merchant':
                $merchantCount++;
                break;
            case 'agent':
                $agentCount++;
                break;
            default:
                $customerCount++;
                break;
        }

        $createdRaw = trim((string)($user['created_at'] ?? ''));
        if ($createdRaw !== '') {
            $ts = strtotime($createdRaw);
            if ($ts !== false) {
                $monthKey = date('Y-m', $ts);
                $joinsByMonth[$monthKey] = ($joinsByMonth[$monthKey] ?? 0) + 1;
            }
        }
        $usersList[] = $user;
    }
}

ksort($joinsByMonth);
usort($usersList, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));

// -----------------------------------------------------
// FETCH TRANSACTIONS
// -----------------------------------------------------
$txRes = firebaseRequest('transactions', 'GET');
$txSourceNode = 'transactions';
$rawTxData = [];

if ($txRes['ok'] && is_array($txRes['data']) && !empty($txRes['data'])) {
    $rawTxData = $txRes['data'];
} else {
    $altRes = firebaseRequest('discounts', 'GET');
    if ($altRes['ok'] && is_array($altRes['data'])) {
        $rawTxData = $altRes['data'];
        $txSourceNode = 'discounts';
    }
}

$transactions = [];
$totalVolume = 0;
$totalDiscountGiven = 0;
$merchantCardUsage = [];
$txByMonth = [];

foreach ($rawTxData as $txId => $item) {
    if (!is_array($item)) continue;
    $isNested = false;
    foreach ($item as $subKey => $subValue) {
        if (is_array($subValue) && (
            isset($subValue['amount']) ||
            isset($subValue['original_amount']) ||
            isset($subValue['final_amount']) ||
            isset($subValue['customer_email']) ||
            isset($subValue['card_number'])
        )) {
            $isNested = true;
            $subValue['id'] = $subValue['id'] ?? ($txId . '/' . $subKey);
            $transactions[] = $subValue;
        }
    }
    if (!$isNested) {
        $item['id'] = $item['id'] ?? (string)$txId;
        $transactions[] = $item;
    }
}

usort($transactions, function ($a, $b) {
    $dateA = (string)($a['created_at'] ?? $a['timestamp'] ?? $a['date'] ?? '');
    $dateB = (string)($b['created_at'] ?? $b['timestamp'] ?? $b['date'] ?? '');
    return strcmp($dateB, $dateA);
});

foreach ($transactions as $transaction) {
    $original = (float)($transaction['original_amount'] ?? $transaction['bill_amount'] ?? $transaction['amount'] ?? 0);
    $final = (float)($transaction['final_amount'] ?? $transaction['discounted_amount'] ?? $original);
    $discount = (float)($transaction['discount_amount'] ?? max(0, $original - $final));

    $totalVolume += $final > 0 ? $final : $original;
    $totalDiscountGiven += $discount;

    $mName = trim((string)($transaction['merchant_name'] ?? $transaction['store_name'] ?? $transaction['merchant'] ?? ''));
    if ($mName !== '') {
        $merchantCardUsage[$mName] = ($merchantCardUsage[$mName] ?? 0) + 1;
    }

    $txDateRaw = trim((string)($transaction['created_at'] ?? $transaction['timestamp'] ?? $transaction['date'] ?? ''));
    if ($txDateRaw !== '') {
        $ts = strtotime($txDateRaw);
        if ($ts !== false) {
            $mk = date('Y-m', $ts);
            $txByMonth[$mk] = ($txByMonth[$mk] ?? 0) + 1;
        }
    }
}

arsort($merchantCardUsage);
ksort($txByMonth);

// -----------------------------------------------------
// FETCH AUDIT LOGS
// -----------------------------------------------------
$auditRes = firebaseRequest('audit_logs', 'GET');
$auditLogs = [];
if ($auditRes['ok'] && is_array($auditRes['data'])) {
    foreach ($auditRes['data'] as $logItem) {
        if (is_array($logItem)) {
            $auditLogs[] = $logItem;
        }
    }
    usort($auditLogs, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    $auditLogs = array_slice($auditLogs, 0, 8);
}

$monthLabels = [];
$monthCounts = [];
foreach ($joinsByMonth as $ym => $cnt) {
    $dt = DateTime::createFromFormat('Y-m', $ym);
    $monthLabels[] = $dt ? $dt->format('M') : $ym;
    $monthCounts[] = $cnt;
}

$sparkLabels = [];
$sparkCounts = [];
foreach ($txByMonth as $ym => $cnt) {
    $dt = DateTime::createFromFormat('Y-m', $ym);
    $sparkLabels[] = $dt ? $dt->format('M') : $ym;
    $sparkCounts[] = $cnt;
}

$topMerchants = array_slice($merchantCardUsage, 0, 5, true);
$totalAccounts = count($usersList);
$totalTransactions = count($transactions);
$staffAndAdminsCount = $adminCount + $superAdminCount + $agentCount;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Super Admin Dashboard | KLICKCard</title>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

<style>
:root {
    --primary: #51258d;
    --primary-dark: #281342;
    --primary-light: #f2ecfa;
    --primary-hover: #3c196d;

    --gold: #f3c623;
    --gold-light: #fff8df;

    --background: #f6f5f9;
    --surface: #ffffff;

    --text: #21172e;
    --muted: #82788f;
    --border: #eae5f0;

    --green: #159b63;
    --red: #d63b50;
    --orange: #d68a19;
    --blue: #3974cb;

    --shadow: 0 8px 28px rgba(38, 20, 62, .055);
}

*, *::before, *::after { box-sizing: border-box; }
html { scroll-behavior: smooth; }
body {
    margin: 0;
    min-height: 100vh;
    background:
        radial-gradient(circle at 12% 6%, rgba(81, 37, 141, .06), transparent 34%),
        radial-gradient(circle at 92% 14%, rgba(243, 198, 35, .10), transparent 30%),
        var(--background);
    color: var(--text);
    font-family: 'Inter', 'Segoe UI', sans-serif;
}
button, input, select { font: inherit; }

/* DARK MODE & TOPBAR EXTRAS */
body.dark-mode {
    --background: #140d1f;
    --surface: #1e142e;
    --text: #f5effd;
    --muted: #a699ba;
    --border: #32234b;
    --primary-light: #2b1b42;
    --gold-light: #382d12;
}
body.dark-mode .topbar {
    background: rgba(24, 15, 38, .92);
}
body.dark-mode .top-search input,
body.dark-mode .form-control,
body.dark-mode table,
body.dark-mode .modal-box {
    background: #241838;
    color: #f5effd;
    border-color: #382754;
}
body.dark-mode tbody td {
    border-bottom-color: #2f2047;
    color: #e4daf2;
}
body.dark-mode .clickable-row:hover td {
    background: #2e1f47;
}
body.dark-mode .detail-grid,
body.dark-mode .qr-box,
body.dark-mode .filter-pill,
body.dark-mode .gov-box {
    background: #1b122b;
    border-color: #382754;
    color: #e4daf2;
}
body.dark-mode .filter-pill.active {
    background: var(--primary);
    color: var(--gold);
}

.app-grid.sidebar-collapsed {
    grid-template-columns: 0px minmax(0, 1fr) 295px;
    gap: 0 20px;
}
.app-grid.sidebar-collapsed .sidebar {
    opacity: 0;
    pointer-events: none;
    overflow: hidden;
    width: 0;
    padding: 0;
    margin: 0;
}
.sidebar {
    transition: opacity .18s ease, width .2s ease;
}

.notif-wrap {
    position: relative;
}
.notif-badge {
    position: absolute;
    top: -4px;
    right: -4px;
    min-width: 17px;
    height: 17px;
    padding: 0 4px;
    border-radius: 999px;
    background: var(--gold);
    color: var(--primary-dark);
    font-size: 9.5px;
    font-weight: 900;
    display: flex;
    align-items: center;
    justify-content: center;
}
.notif-menu {
    position: fixed;
    top: 68px;
    right: 28px;
    width: 300px;
    max-width: calc(100vw - 24px);
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 16px;
    box-shadow: 0 18px 42px rgba(24, 13, 39, .22);
    padding: 14px;
    display: none;
    z-index: 1000;
}
.notif-menu.open {
    display: block;
}
.notif-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 12px;
    font-weight: 900;
    color: var(--primary-dark);
    padding-bottom: 8px;
    margin-bottom: 8px;
    border-bottom: 1px solid var(--border);
}
body.dark-mode .notif-head { color: var(--gold); }
.notif-item {
    padding: 8px 6px;
    border-bottom: 1px solid var(--border);
    font-size: 11px;
    line-height: 1.45;
}
.notif-item:last-child { border-bottom: none; }

/* TOP HEADER */
.topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 14px 28px;
    background: rgba(255, 255, 255, .88);
    backdrop-filter: blur(8px);
    border-bottom: 1px solid var(--border);
    position: sticky;
    top: 0;
    z-index: 40;
}
.brand-box {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 220px;
}
.brand-logo {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    background: var(--primary-dark);
    color: #fff;
    padding: 6px 14px;
    border-radius: 13px;
    box-shadow: var(--shadow);
    min-height: 40px;
}
.brand-logo-img {
    display: block;
    height: 28px;
    width: auto;
    max-width: 150px;
    object-fit: contain;
}
.brand-logo-fallback {
    font-weight: 900;
    font-size: 15px;
    letter-spacing: -0.4px;
}
.brand-logo-fallback span { color: var(--gold); }
.menu-pill {
    width: 38px;
    height: 38px;
    border-radius: 11px;
    background: var(--primary-light);
    color: var(--primary);
    border: 1px solid #dfd3f2;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    cursor: pointer;
}
.top-search {
    flex: 1;
    max-width: 480px;
    position: relative;
}
.top-search input {
    width: 100%;
    height: 42px;
    padding: 0 42px 0 16px;
    border: 1px solid #e2dbea;
    border-radius: 13px;
    background: #fcfbfe;
    color: var(--text);
    font-size: 12.5px;
    outline: none;
}
.top-search input:focus {
    background: #fff;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(81,37,141,.1);
}
.top-search .s-ico {
    position: absolute;
    right: 14px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    pointer-events: none;
}
.top-icons {
    display: flex;
    align-items: center;
    gap: 10px;
}
.icon-btn {
    width: 40px;
    height: 40px;
    border-radius: 11px;
    border: 1px solid var(--border);
    background: var(--primary-light);
    color: var(--primary-dark);
    font-size: 15px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
}
.icon-btn:hover { background: #e6dbf7; }

/* APP 3-COLUMN GRID */
.app-grid {
    display: grid;
    grid-template-columns: 240px minmax(0, 1fr) 295px;
    gap: 20px;
    max-width: 1500px;
    margin: 0 auto;
    padding: 22px 24px 50px;
    align-items: start;
}

/* LEFT SIDEBAR */
.sidebar {
    display: flex;
    flex-direction: column;
    gap: 14px;
    position: sticky;
    top: 84px;
}
.side-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 18px;
    padding: 12px;
    box-shadow: var(--shadow);
}
.profile-mini {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 10px;
}
.avatar {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--primary-dark), var(--primary));
    color: var(--gold);
    font-weight: 900;
    font-size: 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.profile-mini .p-name {
    font-size: 12.5px;
    font-weight: 800;
    color: var(--primary-dark);
    line-height: 1.25;
}
.profile-mini .p-role {
    font-size: 10px;
    font-weight: 800;
    color: var(--primary);
    margin-top: 2px;
}
.profile-mini .p-mail {
    font-size: 9.5px;
    color: var(--muted);
    overflow-wrap: anywhere;
}
.nav-list {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.nav-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 11px 13px;
    border-radius: 12px;
    text-decoration: none;
    color: #493465;
    font-size: 12px;
    font-weight: 700;
    transition: background .16s ease, color .16s ease;
}
.nav-item .nl {
    display: flex;
    align-items: center;
    gap: 10px;
}
.nav-item:hover { background: var(--primary-light); color: var(--primary); }
.nav-item.active {
    background: var(--primary);
    color: var(--gold);
}
.nav-item.logout { color: var(--red); }
.nav-item.logout:hover { background: #fff0f2; color: #b4233b; }

/* CENTER COLUMN */
.center-col {
    display: flex;
    flex-direction: column;
    gap: 20px;
    min-width: 0;
}

/* ALERTS */
.alert {
    padding: 13px 16px;
    border-radius: 13px;
    font-size: 12.5px;
    font-weight: 600;
    display: flex;
    gap: 10px;
    align-items: center;
}
.alert-success { background: #eaf9f1; color: #087647; border: 1px solid #bcebd2; }
.alert-error { background: #fff0f2; color: #b4233b; border: 1px solid #f4c3ca; }

/* 5 KPI CARDS IN PURPLE & GOLD THEME */
.kpi-row {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 12px;
}
.kpi-card {
    position: relative;
    overflow: hidden;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 17px;
    padding: 17px 13px;
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    box-shadow: var(--shadow);
    min-width: 0;
}
.kpi-card::before {
    content: "";
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--primary), var(--gold));
}
.kpi-icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: var(--primary-light);
    color: var(--primary);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 17px;
    margin-bottom: 11px;
}
.kpi-card.gold-accent .kpi-icon {
    background: var(--gold-light);
    color: var(--primary-dark);
}
.kpi-title { font-size: 10.5px; font-weight: 800; color: #493465; }
.kpi-sub { font-size: 9.5px; color: var(--muted); margin-top: 2px; }
.kpi-val {
    margin-top: 10px;
    font-size: 18.5px;
    font-weight: 900;
    letter-spacing: -0.5px;
    color: var(--primary-dark);
    overflow-wrap: anywhere;
}

/* WHITE PANEL CARDS */
.panel {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 19px;
    padding: 20px 22px;
    box-shadow: var(--shadow);
}
.panel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 16px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--border);
}
.panel-head h2 {
    margin: 0;
    font-size: 15.5px;
    font-weight: 900;
    color: var(--primary-dark);
}
.panel-sub {
    font-size: 11px;
    color: var(--muted);
    margin-top: 3px;
}
.chart-wrap {
    position: relative;
    height: 220px;
    width: 100%;
}

/* FILTER PILLS */
.filter-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.filter-pill {
    padding: 6px 11px;
    border-radius: 999px;
    border: 1px solid #e2dbea;
    background: #faf8fd;
    color: #5a496e;
    font-size: 10.5px;
    font-weight: 800;
    cursor: pointer;
}
.filter-pill.active {
    background: var(--primary);
    border-color: var(--primary);
    color: var(--gold);
}

/* TABLE WITH PURPLE HEADER */
.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 13px;
}
table {
    width: 100%;
    min-width: 640px;
    border-collapse: collapse;
    background: #fff;
}
thead th {
    padding: 12px 14px;
    text-align: left;
    color: #fff;
    background: var(--primary-dark);
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .5px;
    white-space: nowrap;
}
tbody td {
    padding: 12px 14px;
    font-size: 11.5px;
    color: #493f56;
    border-bottom: 1px solid #f0edf4;
    vertical-align: middle;
}
tbody tr:last-child td { border-bottom: none; }
.clickable-row { cursor: pointer; }
.clickable-row:hover td { background: #f5effc; }
.row-name { font-weight: 800; color: var(--primary-dark); display: block; }
.row-muted { font-size: 10px; color: var(--muted); display: block; margin-top: 2px; }
.price-accent { color: var(--primary); font-weight: 900; white-space: nowrap; }

.badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 9px;
    border-radius: 20px;
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
}
.role-super_admin { color: #251735; background: var(--gold); }
.role-merchant { color: #93600b; background: #fff2cf; }
.role-customer { color: #5932a1; background: #eee6fb; }
.role-admin { color: #fff; background: #2d1947; }
.role-agent { color: #2459a6; background: #e5efff; }

.status-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: 800;
}
.status-dot { width: 6px; height: 6px; border-radius: 50%; }
.status-active { color: #087647; background: #e9f9f0; }
.status-active .status-dot { background: #16a36b; }
.status-pending { color: #9a6208; background: #fff5dc; }
.status-pending .status-dot { background: #e6a12b; }
.status-suspended { color: #b4233b; background: #fff0f2; }
.status-suspended .status-dot { background: #df465b; }

/* ADD ACCOUNT FORM */
.form-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}
.form-group label {
    display: block;
    font-size: 11px;
    font-weight: 800;
    color: #493465;
    margin-bottom: 6px;
}
.form-control {
    width: 100%;
    height: 42px;
    padding: 0 12px;
    border: 1px solid #e2dbea;
    border-radius: 10px;
    background: #fcfbfe;
    font-size: 12px;
    color: var(--text);
    outline: none;
}
.form-control:focus {
    border-color: var(--primary);
    background: #fff;
    box-shadow: 0 0 0 3px rgba(81,37,141,.11);
}
.btn-primary {
    height: 42px;
    padding: 0 20px;
    border: none;
    border-radius: 10px;
    background: var(--primary);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
}
.btn-primary:hover { background: var(--primary-hover); }

/* RIGHT COLUMN */
.right-col {
    display: flex;
    flex-direction: column;
    gap: 18px;
}
.balance-card {
    background:
        radial-gradient(circle at 90% 10%, rgba(243,198,35,.26), transparent 34%),
        linear-gradient(135deg, #160b26, #321857 58%, #542b91);
    color: #fff;
    border-radius: 20px;
    padding: 22px 20px;
    box-shadow: 0 16px 34px rgba(40,19,66,.18);
}
.balance-num {
    font-size: 25px;
    font-weight: 900;
    letter-spacing: -0.6px;
    color: var(--gold);
}
.balance-sub {
    font-size: 11px;
    color: #d9cde9;
    margin-bottom: 18px;
}
.bal-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 12px;
    font-size: 12px;
    font-weight: 700;
}
.bal-label {
    display: flex;
    align-items: center;
    gap: 9px;
}
.bal-ico {
    width: 26px;
    height: 26px;
    border-radius: 8px;
    background: rgba(255,255,255,.12);
    color: var(--gold);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 13px;
}

/* TOP MERCHANTS & AUDIT LIST */
.merchant-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 9px 0;
    border-bottom: 1px solid #f0edf4;
    font-size: 12px;
}
.merchant-item:last-child { border-bottom: none; }
.m-left {
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 700;
    color: var(--primary-dark);
    min-width: 0;
}
.m-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex-shrink: 0;
}
.m-pill {
    background: var(--primary-light);
    color: var(--primary);
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}
.audit-item {
    padding: 8px 0;
    border-bottom: 1px solid #f0edf4;
    font-size: 11px;
    line-height: 1.4;
}
.audit-item:last-child { border-bottom: none; }
.audit-action {
    font-weight: 900;
    color: var(--primary);
    font-size: 9.5px;
    text-transform: uppercase;
}
.audit-meta {
    font-size: 9.5px;
    color: var(--muted);
    margin-top: 2px;
}
.status-chip-gold {
    background: var(--gold-light);
    color: var(--primary-dark);
    border: 1px solid rgba(243, 198, 35, .5);
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
}
.spark-wrap {
    position: relative;
    height: 110px;
    width: 100%;
    margin-top: 8px;
}

/* MODAL & GOVERNANCE CONTROLS */
.modal-backdrop {
    position: fixed;
    inset: 0;
    z-index: 9999;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 16px;
    background: rgba(34, 18, 56, .48);
    backdrop-filter: blur(5px);
}
.modal-backdrop.open { display: flex; }
.modal-box {
    width: 100%;
    max-width: 540px;
    max-height: calc(100vh - 32px);
    overflow-y: auto;
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 20px;
    padding: 22px;
    box-shadow: 0 24px 60px rgba(34, 18, 56, .24);
}
.modal-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding-bottom: 12px;
    margin-bottom: 14px;
    border-bottom: 1px solid var(--border);
}
.modal-head h3 { margin: 0; font-size: 16px; font-weight: 900; color: var(--primary-dark); }
.btn-close {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    border: none;
    background: var(--primary-light);
    color: var(--primary);
    font-size: 20px;
    cursor: pointer;
}
.btn-close:hover { background: var(--primary); color: #fff; }
.detail-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
    background: #faf8fd;
    border: 1px solid var(--border);
    padding: 12px;
    border-radius: 13px;
    margin-bottom: 12px;
    font-size: 11px;
}
.detail-grid .k { color: #93869f; font-size: 9px; font-weight: 900; text-transform: uppercase; display: block; }
.detail-grid .v { font-weight: 800; color: var(--primary-dark); overflow-wrap: anywhere; }
.gov-box {
    background: #faf8fd;
    border: 1px solid var(--border);
    border-radius: 13px;
    padding: 12px;
    margin-bottom: 12px;
}
.gov-title {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    color: var(--primary);
    margin-bottom: 8px;
}
.gov-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}
.gov-select,
.gov-input {
    height: 35px;
    padding: 0 10px;
    border: 1px solid #d9cde8;
    border-radius: 9px;
    background: #fff;
    color: var(--primary-dark);
    font-size: 11px;
    font-weight: 700;
}
.gov-input { width: 105px; }
.btn-mini-primary {
    height: 35px;
    padding: 0 12px;
    border: none;
    border-radius: 9px;
    background: var(--primary);
    color: #fff;
    font-size: 10.5px;
    font-weight: 800;
    cursor: pointer;
}
.btn-mini-primary:hover { background: var(--primary-hover); }
.btn-mini-danger {
    height: 35px;
    padding: 0 12px;
    border: 1px solid #f4c3ca;
    border-radius: 9px;
    background: #fff0f2;
    color: #b4233b;
    font-size: 10.5px;
    font-weight: 800;
    cursor: pointer;
}
.btn-mini-danger:hover {
    background: #d63b50;
    color: #fff;
    border-color: #d63b50;
}
.btn-gold {
    height: 39px;
    padding: 0 14px;
    border: none;
    border-radius: 9px;
    background: var(--gold);
    color: #291b36;
    font-size: 10px;
    font-weight: 900;
    cursor: pointer;
}
.btn-gold:hover { background: #ffdf72; }
.qr-box {
    display: flex;
    flex-direction: column;
    align-items: center;
    background: #fcfbfe;
    border: 1px dashed #cdbce4;
    border-radius: 14px;
    padding: 14px;
    margin-bottom: 14px;
}
.qr-payload-text {
    margin-top: 8px;
    font-family: monospace;
    font-size: 9px;
    color: var(--muted);
    text-align: center;
    overflow-wrap: anywhere;
}
.modal-actions {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 8px;
}
.btn-secondary {
    height: 36px;
    padding: 0 13px;
    border-radius: 9px;
    border: 1px solid #e5d9f3;
    background: var(--primary-light);
    color: var(--primary);
    font-size: 10.5px;
    font-weight: 800;
    cursor: pointer;
}
.btn-secondary:hover { background: #e9def6; }

.toast-notice {
    position: fixed;
    right: 20px;
    bottom: 20px;
    background: var(--primary-dark);
    color: var(--gold);
    border: 1px solid rgba(243, 198, 35, .45);
    padding: 10px 16px;
    border-radius: 12px;
    font-size: 11.5px;
    font-weight: 800;
    opacity: 0;
    pointer-events: none;
    transition: opacity .2s ease;
    z-index: 10000;
}
.toast-notice.show { opacity: 1; }

/* RESPONSIVE */
@media (max-width: 1200px) {
    .app-grid { grid-template-columns: 215px minmax(0, 1fr); }
    .right-col { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 900px) {
    .app-grid { grid-template-columns: 1fr; }
    .sidebar { position: static; }
    .kpi-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .form-grid { grid-template-columns: 1fr; }
    .right-col { grid-template-columns: 1fr; }
    .detail-grid { grid-template-columns: 1fr; }
}

html, body {
    max-width: 100%;
    overflow-x: hidden;
}

@media (max-width: 1180px) {
    .app-grid,
    .app-grid.sidebar-collapsed {
        grid-template-columns: 220px minmax(0, 1fr);
        padding: 18px 16px 44px;
    }
    .right-col {
        grid-column: 1 / -1;
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px;
    }
    .kpi-row {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 820px) {
    .topbar {
        flex-wrap: wrap;
        padding: 12px 14px;
        gap: 10px;
    }
    .brand-box {
        min-width: 0;
        flex: 1 1 auto;
    }
    .top-search {
        order: 3;
        flex: 1 1 100%;
        max-width: 100%;
    }
    .app-grid,
    .app-grid.sidebar-collapsed {
        grid-template-columns: minmax(0, 1fr);
        gap: 14px;
        padding: 14px 12px 36px;
    }
    .sidebar {
        position: static;
        width: 100%;
    }
    .app-grid.sidebar-collapsed .sidebar {
        display: none;
    }
    .right-col {
        grid-template-columns: minmax(0, 1fr);
    }
    .form-grid {
        grid-template-columns: minmax(0, 1fr);
    }
    .notif-menu {
        top: 60px;
        right: 12px;
        left: 12px;
        width: auto;
    }
}

@media (max-width: 560px) {
    .kpi-row {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }
    .kpi-val {
        font-size: 16px;
    }
    .panel {
        padding: 15px 14px;
        border-radius: 15px;
    }
    .mini-search {
        width: 100%;
        min-width: 0;
    }
}
</style>
</head>
<body>

<!-- TOPBAR -->
<header class="topbar">
    <div class="brand-box">
        <a href="#top-kpis" class="brand-logo" aria-label="KLICKCard Super Admin Home">
            <img src="../assets/img/logo.png" alt="KLICKCard Logo" class="brand-logo-img" onerror="this.style.display='none'; this.nextElementSibling.style.display='inline';">
            <span class="brand-logo-fallback" style="display:none;">KLICK<span>Card</span></span>
        </a>
        <button type="button" class="menu-pill" id="toggleSidebarBtn" title="Toggle Sidebar" aria-label="Toggle Sidebar">☰</button>
    </div>

    <div class="top-search">
        <input type="search" id="globalSearch" placeholder="Search users, email, card number...">
        <span class="s-ico">🔍</span>
    </div>

    <div class="top-icons">
        <button type="button" class="icon-btn" id="themeToggleBtn" title="Toggle Theme" aria-label="Toggle Theme">☾</button>
        <div class="notif-wrap">
            <button type="button" class="icon-btn" id="notifBtn" title="Notifications" aria-label="Notifications">
                🔔
                <span class="notif-badge" id="notifCountBadge">3</span>
            </button>
        </div>
    </div>
</header>

<div class="notif-menu" id="notifMenu" role="region" aria-label="Super Admin Notifications">
    <div class="notif-head">
        <span>Super Admin Alerts</span>
        <button type="button" id="clearNotifBtn" style="background:none;border:none;color:var(--primary);font-size:10px;font-weight:800;cursor:pointer;">Mark read</button>
    </div>
    <div class="notif-item">👥 <strong><?= number_format($totalAccounts) ?></strong> total accounts in Firebase <code>users</code>.</div>
    <div class="notif-item">🛡️ <strong><?= number_format($staffAndAdminsCount) ?></strong> staff/admin accounts &amp; <strong><?= number_format($merchantCount) ?></strong> merchants.</div>
    <div class="notif-item">🧾 <strong><?= number_format($totalTransactions) ?></strong> transactions recorded (<?= h(money($totalVolume)) ?>).</div>
</div>

<div class="app-grid">
    <!-- LEFT SIDEBAR -->
    <aside class="sidebar">
        <div class="side-card profile-mini">
            <div class="avatar"><?= h(strtoupper(substr($superAdminName, 0, 1))) ?></div>
            <div style="min-width:0;">
                <div class="p-name"><?= h($superAdminName) ?></div>
                <div class="p-role">Super Admin</div>
                <div class="p-mail"><?= h($superAdminEmail) ?></div>
            </div>
        </div>

        <nav class="side-card nav-list">
            <a href="#top-kpis" class="nav-item active"><span class="nl">▦ Dashboard</span><span>▾</span></a>
            <a href="#accounts-section" class="nav-item"><span class="nl">👥 Users &amp; Roles</span><span>›</span></a>
            <a href="#add-account-section" class="nav-item"><span class="nl">➕ Add Account</span><span>›</span></a>
        </nav>

        <nav class="side-card nav-list">
            <a href="#analytics-section" class="nav-item"><span class="nl">📈 Statistics</span><span>›</span></a>
            <a href="#transactions-section" class="nav-item"><span class="nl">🧾 Transactions</span><span>›</span></a>
            <a href="#audit-log-card" class="nav-item"><span class="nl">🛡️ Audit Logs</span><span>›</span></a>
        </nav>

        <nav class="side-card nav-list">
            <a href="../auth/logout.php" class="nav-item logout"><span class="nl">⏻ Logout</span><span>›</span></a>
        </nav>
    </aside>

    <!-- CENTER COLUMN -->
    <main class="center-col" id="top-kpis">
        <?php if ($successMsg !== ''): ?>
            <div class="alert alert-success">✅ <?= h($successMsg) ?></div>
        <?php endif; ?>
        <?php if ($errorMsg !== ''): ?>
            <div class="alert alert-error">⚠️ <?= h($errorMsg) ?></div>
        <?php endif; ?>

        <!-- 5 KPI CARDS -->
        <section class="kpi-row">
            <div class="kpi-card gold-accent">
                <div class="kpi-icon">💰</div>
                <div class="kpi-title">Total Volume</div>
                <div class="kpi-sub">All processed</div>
                <div class="kpi-val"><?= h(money($totalVolume)) ?></div>
            </div>

            <div class="kpi-card">
                <div class="kpi-icon">🧾</div>
                <div class="kpi-title">Transactions</div>
                <div class="kpi-sub"><?= h($txSourceNode) ?> node</div>
                <div class="kpi-val"><?= number_format($totalTransactions) ?></div>
            </div>

            <div class="kpi-card">
                <div class="kpi-icon">👥</div>
                <div class="kpi-title">Total Accounts</div>
                <div class="kpi-sub"><?= number_format($staffAndAdminsCount) ?> staff/admins</div>
                <div class="kpi-val"><?= number_format($totalAccounts) ?></div>
            </div>

            <div class="kpi-card gold-accent">
                <div class="kpi-icon">🏪</div>
                <div class="kpi-title">Merchants</div>
                <div class="kpi-sub">Partner stores</div>
                <div class="kpi-val"><?= number_format($merchantCount) ?></div>
            </div>

            <div class="kpi-card">
                <div class="kpi-icon">💳</div>
                <div class="kpi-title">Customers</div>
                <div class="kpi-sub">Cardholders</div>
                <div class="kpi-val"><?= number_format($customerCount) ?></div>
            </div>
        </section>

        <!-- SUMMARY MONTHLY SIGNUPS CHART -->
        <section class="panel" id="analytics-section">
            <div class="panel-head">
                <div>
                    <h2>Summary Monthly Signups</h2>
                    <div class="panel-sub">Bilang ng nag-join na accounts kada buwan</div>
                </div>
                <span class="status-chip-gold">Month</span>
            </div>
            <div class="chart-wrap">
                <canvas id="monthlyJoinsChart"></canvas>
            </div>
        </section>

        <!-- ACCOUNTS DIRECTORY -->
        <section class="panel" id="accounts-section">
            <div class="panel-head">
                <div>
                    <h2>Accounts &amp; Governance Directory</h2>
                    <div class="panel-sub">I-click ang row para magpalit ng role/status, mag-rotate ng QR, o mag-configure ng merchant</div>
                </div>
                <div class="filter-pills" id="roleFilterPills">
                    <button type="button" class="filter-pill active" data-role="all">All (<?= $totalAccounts ?>)</button>
                    <button type="button" class="filter-pill" data-role="merchant">Merchants (<?= $merchantCount ?>)</button>
                    <button type="button" class="filter-pill" data-role="customer">Customers (<?= $customerCount ?>)</button>
                    <button type="button" class="filter-pill" data-role="staff">Staff/Admin (<?= $staffAndAdminsCount ?>)</button>
                </div>
            </div>

            <div class="table-wrap">
                <table id="accountsTable">
                    <thead>
                        <tr>
                            <th>User / Store</th>
                            <th>Role</th>
                            <th>Card Number</th>
                            <th>Status</th>
                            <th>Joined</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($usersList)): ?>
                            <tr><td colspan="5" style="text-align:center;color:#82788f;padding:24px;">No accounts found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($usersList as $u):
                                $uRoleRaw = strtolower(trim((string)($u['role'] ?? 'customer')));
                                $uRoleNorm = $uRoleRaw === 'superadmin' ? 'super_admin' : $uRoleRaw;
                                $uStatus = strtolower(trim((string)($u['card_status'] ?? 'pending')));
                                $uCard = (string)($u['card_number'] ?? '—');
                                $uName = (string)($u['name'] ?? $u['uid']);
                                $uEmail = (string)($u['email'] ?? '');
                                $uStore = (string)($u['store_name'] ?? '');
                                $uCreated = (string)($u['created_at'] ?? '');
                                $uDisc = (float)($u['discount_percent'] ?? 10);
                                $uMinSpend = (float)($u['min_spend'] ?? 0);
                                $userJson = json_encode([
                                    'uid' => (string)$u['uid'],
                                    'name' => $uName,
                                    'email' => $uEmail,
                                    'mobile' => (string)($u['mobile'] ?? ''),
                                    'store_name' => $uStore,
                                    'role' => $uRoleNorm,
                                    'card_number' => $uCard,
                                    'card_status' => $uStatus,
                                    'discount_percent' => $uDisc,
                                    'min_spend' => $uMinSpend,
                                    'qr_payload' => (string)$u['qr_payload'],
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                            ?>
                            <tr class="clickable-row"
                                data-role="<?= h($uRoleNorm) ?>"
                                data-search="<?= h(strtolower($uName . ' ' . $uEmail . ' ' . $uCard . ' ' . $uStore . ' ' . $uRoleNorm . ' ' . $u['uid'])) ?>"
                                data-user="<?= h($userJson) ?>">
                                <td>
                                    <span class="row-name"><?= h($uName) ?></span>
                                    <span class="row-muted"><?= h($uStore !== '' ? $uStore . ' • ' : '') ?><?= h($uEmail) ?></span>
                                </td>
                                <td><span class="badge <?= h(getRoleClass($uRoleNorm)) ?>"><?= h($uRoleNorm) ?></span></td>
                                <td style="font-family:monospace;font-weight:800;color:#51258d;"><?= h($uCard) ?></td>
                                <td><span class="status-pill <?= h(getStatusClass($uStatus)) ?>"><span class="status-dot"></span><?= h(ucfirst($uStatus)) ?></span></td>
                                <td><?= h($uCreated !== '' ? substr($uCreated, 0, 10) : '—') ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- RECENT TRANSACTIONS TABLE -->
        <section class="panel" id="transactions-section">
            <div class="panel-head">
                <div>
                    <h2>Recent Transactions (<?= number_format($totalTransactions) ?>)</h2>
                    <div class="panel-sub">Source node: <code><?= h($txSourceNode) ?></code></div>
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Customer</th>
                            <th>Date</th>
                            <th>Merchant</th>
                            <th>Discount</th>
                            <th>Final Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transactions)): ?>
                            <tr><td colspan="5" style="text-align:center;color:#82788f;padding:24px;">No transactions recorded yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($transactions as $tx):
                                $orig = (float)($tx['original_amount'] ?? $tx['bill_amount'] ?? $tx['amount'] ?? 0);
                                $fin = (float)($tx['final_amount'] ?? $tx['discounted_amount'] ?? $orig);
                                $disc = (float)($tx['discount_amount'] ?? max(0, $orig - $fin));
                                $txDate = (string)($tx['created_at'] ?? $tx['timestamp'] ?? $tx['date'] ?? '—');
                            ?>
                            <tr>
                                <td>
                                    <span class="row-name"><?= h($tx['customer_name'] ?? $tx['customer_email'] ?? 'Member') ?></span>
                                    <span class="row-muted"><?= h($tx['card_number'] ?? $tx['id'] ?? '') ?></span>
                                </td>
                                <td><?= h(substr($txDate, 0, 10)) ?></td>
                                <td><?= h($tx['merchant_name'] ?? $tx['store_name'] ?? $tx['merchant'] ?? '—') ?></td>
                                <td><?= h(money($disc)) ?></td>
                                <td class="price-accent"><?= h(money($fin > 0 ? $fin : $orig)) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ADD ACCOUNT FORM -->
        <section class="panel" id="add-account-section">
            <div class="panel-head">
                <div>
                    <h2>Create Account (All Roles)</h2>
                    <div class="panel-sub">Default password if blank: <code>KlickCard123!</code></div>
                </div>
            </div>

            <form method="POST" action="">
                <input type="hidden" name="action" value="add_account">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="roleSelect">Account Role *</label>
                        <select name="role" id="roleSelect" class="form-control">
                            <option value="merchant">Merchant</option>
                            <option value="customer">Customer (User)</option>
                            <option value="agent">Agent</option>
                            <option value="admin">Admin</option>
                            <option value="super_admin">Super Admin</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="fullNameInput">Full Name *</label>
                        <input type="text" id="fullNameInput" name="name" class="form-control" required placeholder="Juan Dela Cruz">
                    </div>
                    <div class="form-group">
                        <label for="storeNameInput">Store Name (Merchants)</label>
                        <input type="text" id="storeNameInput" name="store_name" class="form-control" placeholder="Optional">
                    </div>
                    <div class="form-group">
                        <label for="emailInput">Email *</label>
                        <input type="email" id="emailInput" name="email" class="form-control" required placeholder="name@example.com">
                    </div>
                    <div class="form-group">
                        <label for="mobileInput">Mobile</label>
                        <input type="text" id="mobileInput" name="mobile" class="form-control" placeholder="09XXXXXXXXX">
                    </div>
                    <div class="form-group">
                        <label for="cardStatusSelect">Card Status</label>
                        <select name="card_status" id="cardStatusSelect" class="form-control">
                            <option value="active">Active</option>
                            <option value="pending">Pending</option>
                            <option value="suspended">Suspended</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="passwordInput">Password (min. 8)</label>
                        <input type="password" id="passwordInput" name="password" class="form-control" placeholder="Optional">
                    </div>
                </div>
                <div style="display:flex;justify-content:flex-end;margin-top:16px;">
                    <button type="submit" class="btn-primary">Create Account</button>
                </div>
            </form>
        </section>
    </main>

    <!-- RIGHT COLUMN -->
    <aside class="right-col">
        <!-- PURPLE-GOLD SUMMARY CARD -->
        <div class="balance-card">
            <div class="balance-num"><?= h(money($totalVolume)) ?></div>
            <div class="balance-sub">Total Transaction Volume</div>

            <div class="bal-row">
                <span class="bal-label"><span class="bal-ico">↑</span> Discounts</span>
                <span><?= h(money($totalDiscountGiven)) ?></span>
            </div>
            <div class="bal-row">
                <span class="bal-label"><span class="bal-ico">🏪</span> Merchants</span>
                <span><?= number_format($merchantCount) ?></span>
            </div>
            <div class="bal-row">
                <span class="bal-label"><span class="bal-ico">🛡️</span> Staff &amp; Admins</span>
                <span><?= number_format($staffAndAdminsCount) ?></span>
            </div>
        </div>

        <!-- TOP MERCHANTS CARD -->
        <div class="panel" id="top-merchants-card">
            <div class="panel-head" style="margin-bottom:8px;">
                <h2>Top Merchants</h2>
            </div>
            <?php
            $dotColors = ['#51258d', '#f3c623', '#281342', '#7c4dcc', '#d68a19'];
            $idx = 0;
            if (empty($topMerchants)): ?>
                <div style="font-size:11.5px;color:#82788f;padding:8px 0;">Wala pang card usage data.</div>
            <?php else:
                foreach ($topMerchants as $mName => $cnt):
                    $c = $dotColors[$idx % count($dotColors)];
                    $idx++;
            ?>
                <div class="merchant-item">
                    <span class="m-left"><span class="m-dot" style="background:<?= $c ?>;"></span><?= h($mName) ?></span>
                    <span class="m-pill"><?= number_format($cnt) ?> uses</span>
                </div>
            <?php endforeach; endif; ?>
        </div>

        <!-- AUDIT LOGS CARD -->
        <div class="panel" id="audit-log-card">
            <div class="panel-head" style="margin-bottom:8px;">
                <h2>Governance Audit Log</h2>
                <span class="status-chip-gold">Live</span>
            </div>
            <?php if (empty($auditLogs)): ?>
                <div style="font-size:11.5px;color:#82788f;padding:8px 0;">Wala pang audit log entries.</div>
            <?php else:
                foreach ($auditLogs as $log):
            ?>
                <div class="audit-item">
                    <div class="audit-action"><?= h($log['action'] ?? 'ACTION') ?> • <?= h($log['target_uid'] ?? '') ?></div>
                    <div><?= h($log['summary'] ?? '') ?></div>
                    <div class="audit-meta"><?= h($log['actor'] ?? '') ?> • <?= h(substr((string)($log['created_at'] ?? ''), 0, 16)) ?></div>
                </div>
            <?php endforeach; endif; ?>
        </div>

        <!-- MINI SPARKLINE CARD -->
        <div class="panel">
            <div class="panel-head" style="margin-bottom:4px;">
                <h2>Card Usage Status</h2>
                <span class="status-chip-gold">On Track</span>
            </div>
            <div class="spark-wrap">
                <canvas id="txSparkChart"></canvas>
            </div>
        </div>
    </aside>
</div>

<!-- ACCOUNT, GOVERNANCE & QR MODAL -->
<div class="modal-backdrop" id="accountModal">
    <div class="modal-box">
        <div class="modal-head">
            <h3 id="modalTitle">Account Details</h3>
            <button type="button" class="btn-close" id="closeModalBtn" aria-label="Close">&times;</button>
        </div>

        <div class="detail-grid">
            <div><span class="k">UID</span><span class="v" id="mUid">—</span></div>
            <div><span class="k">Email</span><span class="v" id="mEmail">—</span></div>
            <div><span class="k">Card Number</span><span class="v" id="mCard">—</span></div>
            <div><span class="k">Role &amp; Status</span><span class="v" id="mRoleStatus">—</span></div>
            <div style="grid-column: 1 / -1;"><span class="k">Mobile / Store</span><span class="v" id="mExtra">—</span></div>
        </div>

        <!-- ROLE & STATUS GOVERNANCE -->
        <form method="POST" action="" class="gov-box">
            <input type="hidden" name="action" value="update_account">
            <input type="hidden" name="target_uid" id="govRoleUid" value="">
            <div class="gov-title">Role &amp; Card Status Control</div>
            <div class="gov-row">
                <select name="new_role" id="govNewRole" class="gov-select">
                    <option value="customer">Customer</option>
                    <option value="merchant">Merchant</option>
                    <option value="agent">Agent</option>
                    <option value="admin">Admin</option>
                    <option value="super_admin">Super Admin</option>
                </select>
                <select name="new_status" id="govNewStatus" class="gov-select">
                    <option value="active">Active</option>
                    <option value="pending">Pending</option>
                    <option value="suspended">Suspended</option>
                </select>
                <button type="submit" class="btn-mini-primary">Save Role/Status</button>
            </div>
        </form>

        <!-- MERCHANT DISCOUNT & RULE SETTINGS -->
        <form method="POST" action="" class="gov-box" id="merchantSettingsBox">
            <input type="hidden" name="action" value="update_merchant_settings">
            <input type="hidden" name="target_uid" id="govMerchantUid" value="">
            <div class="gov-title">Merchant Discount Rule</div>
            <div class="gov-row">
                <label style="font-size:10.5px;font-weight:700;">Discount %:
                    <input type="number" step="0.5" min="0" max="90" name="discount_percent" id="govDiscountPct" class="gov-input">
                </label>
                <label style="font-size:10.5px;font-weight:700;">Min Spend (₱):
                    <input type="number" step="1" min="0" name="min_spend" id="govMinSpend" class="gov-input">
                </label>
                <button type="submit" class="btn-mini-primary">Save Rule</button>
            </div>
        </form>

        <!-- QR ROTATION & ACCOUNT DELETE -->
        <div class="gov-box">
            <div class="gov-title">Credential &amp; Account Actions</div>
            <div class="gov-row" style="justify-content:space-between;">
                <form method="POST" action="" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                    <input type="hidden" name="action" value="rotate_qr">
                    <input type="hidden" name="target_uid" id="govQrUid" value="">
                    <label style="font-size:10.5px;font-weight:700;display:flex;align-items:center;gap:4px;">
                        <input type="checkbox" name="reissue_card" value="1"> Re-issue Card #
                    </label>
                    <button type="submit" class="btn-secondary">Rotate QR</button>
                </form>

                <form method="POST" action="" onsubmit="return confirm('Sigurado ka bang gusto mong i-delete ang account na ito?');">
                    <input type="hidden" name="action" value="delete_account">
                    <input type="hidden" name="target_uid" id="govDeleteUid" value="">
                    <button type="submit" class="btn-mini-danger">Delete Account</button>
                </form>
            </div>
        </div>

        <div class="qr-box">
            <div id="qrCodeContainer"></div>
            <div class="qr-payload-text" id="mQrPayload"></div>
        </div>

        <div class="modal-actions">
            <button type="button" class="btn-secondary" id="copyPayloadBtn">Copy QR</button>
            <button type="button" class="btn-secondary" id="copyCardBtn">Copy Card #</button>
            <button type="button" class="btn-gold" id="downloadQrBtn">Download QR</button>
        </div>
    </div>
</div>

<div class="toast-notice" id="toastNotice"></div>

<script>
(function () {
    const monthLabels = <?= json_encode($monthLabels) ?>;
    const monthCounts = <?= json_encode($monthCounts) ?>;
    const sparkLabels = <?= json_encode($sparkLabels) ?>;
    const sparkCounts = <?= json_encode($sparkCounts) ?>;

    if (typeof Chart !== 'undefined') {
        const jCanvas = document.getElementById('monthlyJoinsChart');
        if (jCanvas) {
            const ctx = jCanvas.getContext('2d');
            const grad = ctx.createLinearGradient(0, 0, 0, 220);
            grad.addColorStop(0, 'rgba(81, 37, 141, 0.28)');
            grad.addColorStop(1, 'rgba(81, 37, 141, 0.0)');

            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: monthLabels.length ? monthLabels : ['No Data'],
                    datasets: [{
                        label: 'Joined Accounts',
                        data: monthCounts.length ? monthCounts : [0],
                        borderColor: '#51258d',
                        backgroundColor: grad,
                        fill: true,
                        tension: 0.45,
                        borderWidth: 2.5,
                        pointRadius: 3,
                        pointBackgroundColor: '#f3c623',
                        pointBorderColor: '#51258d'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { grid: { display: false } },
                        y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#f0edf4' } }
                    }
                }
            });
        }

        const sCanvas = document.getElementById('txSparkChart');
        if (sCanvas) {
            new Chart(sCanvas, {
                type: 'line',
                data: {
                    labels: sparkLabels.length ? sparkLabels : ['—'],
                    datasets: [{
                        data: sparkCounts.length ? sparkCounts : [0],
                        borderColor: '#51258d',
                        borderWidth: 2.5,
                        tension: 0.45,
                        pointRadius: 0
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        x: { display: false },
                        y: { display: false, beginAtZero: true }
                    }
                }
            });
        }
    }

    const modal = document.getElementById('accountModal');
    const qrContainer = document.getElementById('qrCodeContainer');
    const toast = document.getElementById('toastNotice');
    const searchInput = document.getElementById('globalSearch');
    const pills = document.querySelectorAll('#roleFilterPills .filter-pill');
    const rows = document.querySelectorAll('#accountsTable tbody tr.clickable-row');

    let activeRole = 'all';
    let currentPayload = '';
    let currentCard = '';
    let toastTimer = null;

    function showToast(msg) {
        if (!toast) return;
        toast.textContent = msg;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toast.classList.remove('show'), 2000);
    }

    function roleMatches(rRole, filterRole) {
        if (filterRole === 'all') return true;
        if (filterRole === 'staff') {
            return ['admin', 'super_admin', 'superadmin', 'agent'].includes(rRole);
        }
        return rRole === filterRole;
    }

    function applyFilters() {
        const q = (searchInput?.value || '').trim().toLowerCase();
        rows.forEach((row) => {
            const rRole = row.getAttribute('data-role') || '';
            const rSearch = row.getAttribute('data-search') || '';
            const ok = roleMatches(rRole, activeRole) && (q === '' || rSearch.includes(q));
            row.style.display = ok ? '' : 'none';
        });
    }

    pills.forEach((pill) => {
        pill.addEventListener('click', () => {
            pills.forEach((p) => p.classList.remove('active'));
            pill.classList.add('active');
            activeRole = pill.getAttribute('data-role') || 'all';
            applyFilters();
        });
    });

    searchInput?.addEventListener('input', applyFilters);

    function openUserModal(user) {
        if (!user || !modal) return;
        const roleVal = (user.role || 'customer').toLowerCase();
        const statusVal = ['active', 'pending', 'suspended'].includes((user.card_status || '').toLowerCase())
            ? user.card_status.toLowerCase()
            : 'pending';

        document.getElementById('modalTitle').textContent = user.name || 'Account Details';
        document.getElementById('mUid').textContent = user.uid || '—';
        document.getElementById('mEmail').textContent = user.email || '—';
        document.getElementById('mCard').textContent = user.card_number || '—';
        document.getElementById('mRoleStatus').textContent = `${roleVal.toUpperCase()} • ${statusVal.toUpperCase()}`;
        document.getElementById('mExtra').textContent = [user.mobile, user.store_name].filter(Boolean).join(' • ') || '—';

        document.getElementById('govRoleUid').value = user.uid || '';
        document.getElementById('govNewRole').value = ['customer', 'merchant', 'agent', 'admin', 'super_admin'].includes(roleVal) ? roleVal : 'customer';
        document.getElementById('govNewStatus').value = statusVal;

        const mBox = document.getElementById('merchantSettingsBox');
        if (mBox) {
            mBox.style.display = roleVal === 'merchant' ? 'block' : 'none';
        }
        document.getElementById('govMerchantUid').value = user.uid || '';
        document.getElementById('govDiscountPct').value = user.discount_percent ?? 10;
        document.getElementById('govMinSpend').value = user.min_spend ?? 0;

        document.getElementById('govQrUid').value = user.uid || '';
        document.getElementById('govDeleteUid').value = user.uid || '';

        currentPayload = user.qr_payload || '';
        currentCard = user.card_number || '';
        document.getElementById('mQrPayload').textContent = currentPayload;
        qrContainer.innerHTML = '';
        if (currentPayload && typeof QRCode !== 'undefined') {
            new QRCode(qrContainer, { text: currentPayload, width: 164, height: 164, colorDark: '#281342', colorLight: '#ffffff' });
        }
        modal.classList.add('open');
    }

    rows.forEach((row) => {
        row.addEventListener('click', () => {
            const raw = row.getAttribute('data-user');
            if (!raw) return;
            try {
                openUserModal(JSON.parse(raw));
            } catch (e) {
                console.error('Invalid account data', e);
            }
        });
    });

    document.getElementById('closeModalBtn')?.addEventListener('click', () => modal.classList.remove('open'));
    modal?.addEventListener('click', (e) => { if (e.target === modal) modal.classList.remove('open'); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') modal.classList.remove('open'); });

    document.getElementById('copyPayloadBtn')?.addEventListener('click', () => {
        if (currentPayload && navigator.clipboard) navigator.clipboard.writeText(currentPayload).then(() => showToast('QR Payload copied!'));
    });
    document.getElementById('copyCardBtn')?.addEventListener('click', () => {
        if (currentCard && navigator.clipboard) navigator.clipboard.writeText(currentCard).then(() => showToast('Card number copied!'));
    });
    document.getElementById('downloadQrBtn')?.addEventListener('click', () => {
        const img = qrContainer?.querySelector('img');
        const canvas = qrContainer?.querySelector('canvas');
        const dataUrl = img?.src || (canvas ? canvas.toDataURL('image/png') : '');
        if (!dataUrl) {
            showToast('No QR code available to download');
            return;
        }
        const link = document.createElement('a');
        link.href = dataUrl;
        link.download = `${currentCard || 'klickcard-qr'}.png`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        showToast('QR code downloaded!');
    });

    // Topbar buttons: Sidebar toggle, Theme toggle, Notifications popover
    const appGrid = document.querySelector('.app-grid');
    const toggleSidebarBtn = document.getElementById('toggleSidebarBtn');
    const themeToggleBtn = document.getElementById('themeToggleBtn');
    const notifBtn = document.getElementById('notifBtn');
    const notifMenu = document.getElementById('notifMenu');
    const notifBadge = document.getElementById('notifCountBadge');
    const clearNotifBtn = document.getElementById('clearNotifBtn');

    toggleSidebarBtn?.addEventListener('click', () => {
        if (window.innerWidth <= 900) {
            const sb = document.querySelector('.sidebar');
            if (sb) sb.style.display = (sb.style.display === 'none') ? 'flex' : 'none';
            return;
        }
        appGrid?.classList.toggle('sidebar-collapsed');
        showToast(appGrid?.classList.contains('sidebar-collapsed') ? 'Sidebar hidden' : 'Sidebar shown');
    });

    if (localStorage.getItem('klickcard_theme') === 'dark') {
        document.body.classList.add('dark-mode');
        if (themeToggleBtn) themeToggleBtn.textContent = '☀';
    }

    themeToggleBtn?.addEventListener('click', () => {
        const isDark = document.body.classList.toggle('dark-mode');
        localStorage.setItem('klickcard_theme', isDark ? 'dark' : 'light');
        themeToggleBtn.textContent = isDark ? '☀' : '☾';
        showToast(isDark ? 'Dark mode enabled' : 'Light mode enabled');
    });

    notifBtn?.addEventListener('click', (e) => {
        e.stopPropagation();
        notifMenu?.classList.toggle('open');
    });

    clearNotifBtn?.addEventListener('click', () => {
        if (notifBadge) notifBadge.textContent = '0';
        showToast('Notifications marked as read');
    });

    document.addEventListener('click', (e) => {
        if (notifMenu && !notifMenu.contains(e.target) && e.target !== notifBtn) {
            notifMenu.classList.remove('open');
        }
    });
})();
</script>
</body>
</html>
<?php
if (ob_get_level() > 0) {
    ob_end_flush();
}