<?php
require_once __DIR__ . '/bootstrap.php';
$orderId = filter_input(INPUT_GET, 'order_id', FILTER_VALIDATE_INT);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $driver = api_current_driver(); $data = api_input();
    $orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);
    $encoded = is_string($data['image'] ?? null) ? $data['image'] : '';
    if (!$orderId || !preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $encoded, $m)) api_json(422, ['success'=>false,'error'=>'Capture a delivery photo first.']);
    $bytes = base64_decode($m[1], true);
    if ($bytes === false || strlen($bytes) > 2500000 || @getimagesizefromstring($bytes) === false) api_json(422, ['success'=>false,'error'=>'The delivery photo is invalid or too large. Please take another photo.']);
    $pdo = db(); $stmt = $pdo->prepare("SELECT id, booking_group_id FROM orders WHERE id = ? AND assigned_driver_id = ? AND order_type = 'delivery_request' AND status = 'out_for_delivery'");
    $stmt->execute([$orderId, (int)$driver['id']]); $order = $stmt->fetch();
    if (!$order) api_json(409, ['success'=>false,'error'=>'This delivery is not assigned to you or is no longer out for delivery.']);
    $dir = dirname(__DIR__) . '/uploads/delivery_proofs';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) api_json(500, ['success'=>false,'error'=>'Could not save the delivery photo.']);
    file_put_contents($dir . '/.htaccess', "Require all denied\n");
    $name = bin2hex(random_bytes(24)) . '.jpg';
    if (file_put_contents($dir . '/' . $name, $bytes, LOCK_EX) === false) api_json(500, ['success'=>false,'error'=>'Could not save the delivery photo.']);
    $path = 'uploads/delivery_proofs/' . $name;
    if (!empty($order['booking_group_id'])) { $save = $pdo->prepare('UPDATE orders SET delivery_proof_path = ? WHERE booking_group_id = ?'); $save->execute([$path, $order['booking_group_id']]); }
    else { $save = $pdo->prepare('UPDATE orders SET delivery_proof_path = ? WHERE id = ?'); $save->execute([$path, $orderId]); }
    api_json(200, ['success'=>true,'message'=>'Delivery photo saved.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') api_json(405, ['success'=>false,'error'=>'Method not allowed.']);
if (!$orderId) api_json(422, ['success'=>false,'error'=>'Choose a valid order.']);
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($authorization), $m)) api_json(401, ['success'=>false,'error'=>'Please sign in to view this photo.']);
$pdo = db(); $tokenHash = hash('sha256', strtolower($m[1]));
$stmt = $pdo->prepare('SELECT o.delivery_proof_path FROM orders o JOIN customer_sessions s ON s.customer_id = o.customer_id WHERE o.id = ? AND s.token_hash = ? AND s.expires_at > NOW()');
$stmt->execute([$orderId, $tokenHash]); $path = $stmt->fetchColumn();
if (!$path) { $stmt = $pdo->prepare("SELECT o.delivery_proof_path FROM orders o JOIN delivery_driver_sessions s ON s.driver_id = o.assigned_driver_id JOIN delivery_drivers d ON d.id = s.driver_id WHERE o.id = ? AND s.token_hash = ? AND s.expires_at > NOW() AND d.is_active = 1"); $stmt->execute([$orderId, $tokenHash]); $path = $stmt->fetchColumn(); }
$file = is_string($path) && preg_match('#^uploads/delivery_proofs/[a-f0-9]{48}\.jpg$#', $path) ? dirname(__DIR__) . '/' . $path : '';
if ($file === '' || !is_file($file)) api_json(404, ['success'=>false,'error'=>'Delivery photo not found.']);
while (ob_get_level() > 0) ob_end_clean(); header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($file)); header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff'); readfile($file);
