<?php
require_once __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$proofDirectory = getenv('DELIVERY_PROOF_DIR') ?: dirname(__DIR__) . '/uploads/delivery_proofs';

if ($method === 'POST') {
    $driver = api_current_driver();
    $data = $_POST;
    if (!$data) $data = api_input();
    $orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$orderId) api_json(422, ['success' => false, 'error' => 'Choose a valid delivery.']);

    $temporaryFile = '';
    $uploadError = null;
    if (isset($_FILES['image']) && is_array($_FILES['image'])) {
        $upload = $_FILES['image'];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $uploadError = match ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE)) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The photo is too large for the server. Retake it and try again.',
                UPLOAD_ERR_PARTIAL => 'The photo upload was interrupted. Try again with a stronger connection.',
                UPLOAD_ERR_NO_FILE => 'Choose or take a delivery photo first.',
                default => 'The server could not receive the photo. Try again.',
            };
        } else {
            $temporaryFile = (string)($upload['tmp_name'] ?? '');
        }
    } else {
        // Keep compatibility with older driver APKs that upload a base64 JSON image.
        $encoded = is_string($data['image'] ?? null) ? $data['image'] : '';
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $encoded, $matches)) {
            api_json(422, ['success' => false, 'error' => 'Take a delivery photo first.']);
        }
        $bytes = base64_decode($matches[1], true);
        if ($bytes === false || strlen($bytes) > 8_000_000 || @getimagesizefromstring($bytes) === false) {
            api_json(422, ['success' => false, 'error' => 'The photo is invalid or too large. Retake it and try again.']);
        }
        $temporaryFile = tempnam(sys_get_temp_dir(), 'pod-');
        if ($temporaryFile === false || file_put_contents($temporaryFile, $bytes, LOCK_EX) === false) {
            api_json(500, ['success' => false, 'error' => 'The server could not prepare the photo. Please try again.']);
        }
    }

    if ($uploadError !== null) api_json(422, ['success' => false, 'error' => $uploadError]);
    if ($temporaryFile === '' || !is_file($temporaryFile)) api_json(422, ['success' => false, 'error' => 'The photo did not reach the server. Retake it and try again.']);
    $size = filesize($temporaryFile);
    $imageInfo = @getimagesize($temporaryFile);
    if ($size === false || $size > 8_000_000 || $imageInfo === false || ($imageInfo['mime'] ?? '') !== 'image/jpeg') {
        if (!isset($_FILES['image'])) @unlink($temporaryFile);
        api_json(422, ['success' => false, 'error' => 'The photo must be a valid JPEG under 8 MB. Retake it and try again.']);
    }

    $pdo = db();
    $stmt = $pdo->prepare("SELECT id, booking_group_id, status FROM orders WHERE id = ? AND assigned_driver_id = ? AND order_type = 'delivery_request'");
    $stmt->execute([$orderId, (int)$driver['id']]);
    $order = $stmt->fetch();
    if (!$order || !in_array($order['status'], ['out_for_delivery', 'completed'], true)) {
        if (!isset($_FILES['image'])) @unlink($temporaryFile);
        api_json(409, ['success' => false, 'error' => 'This delivery is not assigned to you or is no longer eligible for a photo.']);
    }

    if (!is_dir($proofDirectory) && !mkdir($proofDirectory, 0750, true) && !is_dir($proofDirectory)) {
        if (!isset($_FILES['image'])) @unlink($temporaryFile);
        api_json(500, ['success' => false, 'error' => 'The photo storage folder is unavailable. Please contact the shop.']);
    }

    @file_put_contents(rtrim($proofDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\n");
    $name = bin2hex(random_bytes(24)) . '.jpg';
    $destination = rtrim($proofDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    if (isset($_FILES['image'])) {
        $saved = move_uploaded_file($temporaryFile, $destination);
    } else {
        $saved = copy($temporaryFile, $destination);
        @unlink($temporaryFile);
    }
    if (!$saved) {
        if (!isset($_FILES['image'])) @unlink($temporaryFile);
        api_json(500, ['success' => false, 'error' => 'The server could not save the photo. Please try again.']);
    }
    @chmod($destination, 0640);

    $relativePath = 'uploads/delivery_proofs/' . $name;
    try {
        if (!empty($order['booking_group_id'])) {
            $save = $pdo->prepare('UPDATE orders SET delivery_proof_path = ? WHERE booking_group_id = ?');
            $save->execute([$relativePath, $order['booking_group_id']]);
        } else {
            $save = $pdo->prepare('UPDATE orders SET delivery_proof_path = ? WHERE id = ?');
            $save->execute([$relativePath, $orderId]);
        }
    } catch (Throwable $error) {
        @unlink($destination);
        error_log('Could not save delivery proof path for order ' . $orderId . '.');
        api_json(500, ['success' => false, 'error' => 'The photo was received but could not be linked to the delivery. Please try again.']);
    }

    api_json(200, ['success' => true, 'message' => 'Delivery photo saved.']);
}

if ($method !== 'GET') api_json(405, ['success' => false, 'error' => 'Method not allowed.']);
$orderId = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT);
if (!$orderId) api_json(422, ['success' => false, 'error' => 'Choose a valid order.']);

$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($authorization === '' && function_exists('getallheaders')) {
    $headers = getallheaders();
    $authorization = $headers['Authorization'] ?? $headers['authorization'] ?? '';
}
if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($authorization), $matches)) {
    api_json(401, ['success' => false, 'error' => 'Please sign in to view this photo.']);
}

$pdo = db();
$tokenHash = hash('sha256', strtolower($matches[1]));
$stmt = $pdo->prepare('SELECT COALESCE(o.delivery_proof_path, (SELECT gp.delivery_proof_path FROM orders gp WHERE gp.booking_group_id = o.booking_group_id AND gp.booking_group_primary = 1 LIMIT 1)) FROM orders o JOIN customer_sessions s ON s.customer_id = o.customer_id WHERE o.id = ? AND s.token_hash = ? AND s.expires_at > NOW()');
$stmt->execute([$orderId, $tokenHash]);
$path = $stmt->fetchColumn();
if (!$path) {
    $stmt = $pdo->prepare("SELECT o.delivery_proof_path FROM orders o JOIN delivery_driver_sessions s ON s.driver_id = o.assigned_driver_id JOIN delivery_drivers d ON d.id = s.driver_id WHERE o.id = ? AND s.token_hash = ? AND s.expires_at > NOW() AND d.is_active = 1");
    $stmt->execute([$orderId, $tokenHash]);
    $path = $stmt->fetchColumn();
}

$fileName = is_string($path) && preg_match('#^uploads/delivery_proofs/([a-f0-9]{48})\.jpg$#', $path, $fileMatches)
    ? $fileMatches[1] . '.jpg'
    : '';
$file = $fileName !== '' ? rtrim($proofDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName : '';
if ($file === '' || !is_file($file)) api_json(404, ['success' => false, 'error' => 'Delivery photo is unavailable. Ask the driver to upload it again.']);

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($file);
