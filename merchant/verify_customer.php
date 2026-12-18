
<?php
session_start();

require_once __DIR__ . '/../config/firebase.php';

header('Content-Type: application/json; charset=utf-8');

function jsonResponse($success, $message, $customer = null, $status = 400) {
    http_response_code($status);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'customer' => $customer
    ]);
    exit;
}

$role = strtolower($_SESSION['user_role'] ?? '');

if (
    empty($_SESSION['user_id']) ||
    !in_array($role, ['merchant', 'admin'], true)
) {
    jsonResponse(false, 'Unauthorized access.', null, 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, 'Invalid request.', null, 405);
}

$data = json_decode(file_get_contents('php://input'), true);

$uid = trim((string)($data['uid'] ?? ''));
$card = strtoupper(trim((string)($data['card_number'] ?? '')));
$token = trim((string)($data['token'] ?? ''));

if ($uid === '' || $card === '' || $token === '') {
    jsonResponse(false, 'Incomplete QR information.');
}

$result = firebaseRequest("users/{$uid}", 'GET');

if (
    empty($result['ok']) ||
    !is_array($result['data'] ?? null)
) {
    jsonResponse(false, 'Customer not found in Firebase.');
}

$user = $result['data'];

$actualUid = (string)($user['uid'] ?? $uid);
$actualCard = strtoupper(trim((string)($user['card_number'] ?? '')));
$actualToken = trim((string)($user['qr_token'] ?? ''));

if ($actualUid !== $uid || $actualCard !== $card) {
    jsonResponse(false, 'Customer QR does not match the account.');
}

if ($actualToken === '' || !hash_equals($actualToken, $token)) {
    jsonResponse(false, 'Invalid customer QR token.');
}

$status = strtolower((string)($user['card_status'] ?? 'active'));

if (in_array($status, ['blocked', 'suspended', 'inactive', 'disabled'], true)) {
    jsonResponse(false, 'Customer card is inactive.');
}

jsonResponse(true, 'Customer successfully verified.', [
    'uid' => $actualUid,
    'card_number' => $actualCard,
    'name' => $user['name'] ?? 'KLICKCard Customer',
    'email' => $user['email'] ?? '',
    'status' => $status
], 200);
