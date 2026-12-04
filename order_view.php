<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/includes/feature_schema.php';
require_once __DIR__ . '/includes/service_pricing.php';
ensure_feature_schema();
ensure_workflow_schema();
ensure_service_load_capacity_schema();

$pdo = db();
$id = (int)($_GET['id'] ?? 0);

/* ---------- Handle status update ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['update_status']) || isset($_POST['cancel_order']) || isset($_POST['refund_order']) || isset($_POST['record_payment']) || isset($_POST['record_weight']) || isset($_POST['assign_delivery_driver']) || isset($_POST['verify_gcash']) || isset($_POST['reject_gcash']) || isset($_POST['notify_customer']))) {
    if (is_admin() && !isset($_POST['refund_order']) && !isset($_POST['verify_gcash']) && !isset($_POST['reject_gcash']) && !isset($_POST['notify_customer'])) {
        flash_set('error', 'Admin accounts can monitor orders. Staff accounts handle order processing and payments.');
        redirect("order_view.php?id=$id");
    }
    if (!csrf_verify($_POST['csrf'] ?? null)) {
        flash_set('error', 'This form has expired. Refresh the page and try again.');
    } else {
        try {
            $current = $pdo->prepare('SELECT o.*, c.name AS customer_name FROM orders o LEFT JOIN customers c ON c.id = o.customer_id WHERE o.id = ?');
            $current->execute([$id]);
            $currentOrder = $current->fetch();
            if (!$currentOrder) throw new InvalidArgumentException('Order not found.');
            if ($currentOrder['payment_method'] === 'gcash_pending' && (isset($_POST['update_status']) || isset($_POST['record_payment']) || isset($_POST['record_weight']) || isset($_POST['assign_delivery_driver']))) {
                $paymentCheck = $pdo->prepare('SELECT status FROM gcash_payment_submissions WHERE order_id = COALESCE((SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1), ?) ORDER BY id DESC LIMIT 1');
                $paymentCheck->execute([$currentOrder['booking_group_id'], $id]);
                if ($paymentCheck->fetchColumn() !== 'verified') throw new InvalidArgumentException('Verify the customer GCash transfer before processing this order.');
            }
            $processStmt = $pdo->prepare('SELECT oi.service_name, s.category FROM order_items oi LEFT JOIN services s ON s.id = oi.service_id WHERE oi.order_id = ?');
            $processStmt->execute([$id]);
            $processItems = $processStmt->fetchAll();
            $isFullService = order_has_full_service($processItems);

            if (isset($_POST['notify_customer'])) {
                if (!$currentOrder['customer_id']) throw new InvalidArgumentException('This order is not linked to a customer account.');
                $message = trim((string)($_POST['customer_message'] ?? ''));
                if ($message === '') throw new InvalidArgumentException('Type a message for the customer first.');
                if (mb_strlen($message) > 500) throw new InvalidArgumentException('The customer message must be 500 characters or fewer.');
                $title = 'Message from ' . get_setting('shop_name', "Pia's Laundry Shop");
                add_notification('customer', (int)$currentOrder['customer_id'], $id, $title, $message);
                add_audit_log('Customer order update sent', 'orders', $id, null, $message);
                flash_set('success', 'Message saved to the customer Alerts page and sent as a phone push if notifications are enabled.');
            } elseif (isset($_POST['verify_gcash'])) {
                $pdo->beginTransaction();
                $lockedOrderStmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
                $lockedOrderStmt->execute([$id]);
                $lockedOrder = $lockedOrderStmt->fetch();
                $submissionStmt = $pdo->prepare('SELECT * FROM gcash_payment_submissions WHERE order_id = COALESCE((SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1), ?) ORDER BY id DESC LIMIT 1 FOR UPDATE');
                $submissionStmt->execute([$lockedOrder['booking_group_id'] ?? null, $id]);
                $submission = $submissionStmt->fetch();
                $groupTotal = (float)($lockedOrder['booking_group_total'] ?? $lockedOrder['total'] ?? 0);
                if (!$lockedOrder || !$submission || !$lockedOrder['booking_group_primary'] || $lockedOrder['payment_method'] !== 'gcash_pending' || $submission['status'] !== 'pending' || (float)$lockedOrder['amount_paid'] > 0 || round((float)$submission['amount'], 2) !== round($groupTotal, 2) || in_array($lockedOrder['status'], ['cancelled', 'rejected', 'completed', 'picked_up'], true)) {
                    throw new InvalidArgumentException('This GCash transfer is no longer eligible for verification. Refresh the order and check its payment status.');
                }
                $paid = round((float)$submission['amount'], 2);
                $pdo->prepare("INSERT INTO payments (order_id, amount, payment_method, reference_number, received_by) VALUES (?, ?, 'gcash', ?, ?)")->execute([$id, $paid, $submission['reference_number'], $_SESSION['user_id']]);
                if (!empty($lockedOrder['booking_group_id'])) {
                    $pdo->prepare("UPDATE orders SET amount_paid = total, change_due = 0, payment_method = 'gcash' WHERE booking_group_id = ?")->execute([$lockedOrder['booking_group_id']]);
                } else {
                    $pdo->prepare("UPDATE orders SET amount_paid = ?, change_due = 0, payment_method = 'gcash' WHERE id = ?")->execute([$paid, $id]);
                }
                $pdo->prepare("UPDATE gcash_payment_submissions SET status = 'verified', reviewed_at = NOW(), reviewed_by = ?, review_note = NULL WHERE id = ?")->execute([$_SESSION['user_id'], $submission['id']]);
                add_order_history($id, (string)$lockedOrder['status'], 'GCash transfer verified by shop', (int)$_SESSION['user_id']);
                if ($lockedOrder['customer_id']) add_notification('customer', (int)$lockedOrder['customer_id'], $id, 'GCash payment verified', 'The shop verified your GCash payment for ' . $lockedOrder['order_number'] . '. Your order can now be processed.');
                $pdo->commit();
                add_audit_log('GCash payment verified', 'payments', $id, 'pending', ['amount' => $paid, 'reference' => $submission['reference_number']]);
                flash_set('success', 'GCash payment verified. Staff can now process this order.');
            } elseif (isset($_POST['reject_gcash'])) {
                $reason = trim((string)($_POST['gcash_review_note'] ?? ''));
                if (strlen($reason) > 255) throw new InvalidArgumentException('The review note must be 255 characters or fewer.');
                if ($reason === '') $reason = 'Transfer could not be verified. Please check the amount and reference, then submit a new reference.';
                $pdo->beginTransaction();
                $lockedOrderStmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
                $lockedOrderStmt->execute([$id]);
                $lockedOrder = $lockedOrderStmt->fetch();
                $submissionStmt = $pdo->prepare('SELECT * FROM gcash_payment_submissions WHERE order_id = COALESCE((SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1), ?) ORDER BY id DESC LIMIT 1 FOR UPDATE');
                $submissionStmt->execute([$lockedOrder['booking_group_id'] ?? null, $id]);
                $submission = $submissionStmt->fetch();
                if (!$lockedOrder || !$submission || $lockedOrder['payment_method'] !== 'gcash_pending' || $submission['status'] !== 'pending' || (float)$lockedOrder['amount_paid'] > 0) {
                    throw new InvalidArgumentException('This GCash submission has already been reviewed or cannot be rejected.');
                }
                $pdo->prepare("UPDATE gcash_payment_submissions SET status = 'rejected', reviewed_at = NOW(), reviewed_by = ?, review_note = ? WHERE id = ?")->execute([$_SESSION['user_id'], $reason, $submission['id']]);
                add_order_history($id, (string)$lockedOrder['status'], 'GCash transfer rejected: ' . $reason, (int)$_SESSION['user_id']);
                if ($lockedOrder['customer_id']) add_notification('customer', (int)$lockedOrder['customer_id'], $id, 'GCash payment needs attention', $reason);
                $pdo->commit();
                add_audit_log('GCash payment rejected', 'payments', $id, 'pending', $reason);
                flash_set('success', 'GCash payment submission rejected. The customer can submit a corrected reference.');
            } elseif (isset($_POST['assign_delivery_driver'])) {
                if ($currentOrder['order_type'] !== 'delivery_request') throw new InvalidArgumentException('Only delivery orders can be assigned to a driver.');
                if (in_array($currentOrder['status'], ['out_for_delivery', 'completed', 'picked_up', 'cancelled', 'rejected'], true)) {
                    throw new InvalidArgumentException('A driver can only be assigned or changed before the delivery starts.');
                }
                $driverId = filter_var($_POST['driver_id'] ?? null, FILTER_VALIDATE_INT);
                if ($driverId === false || $driverId < 0) throw new InvalidArgumentException('Choose a valid driver.');
                $assignmentWhere = !empty($currentOrder['booking_group_id']) ? 'booking_group_id = ?' : 'id = ?';
                $assignmentKey = !empty($currentOrder['booking_group_id']) ? $currentOrder['booking_group_id'] : $id;
                if ($driverId > 0) {
                    $driverCheck = $pdo->prepare('SELECT id FROM delivery_drivers WHERE id = ? AND is_active = 1 LIMIT 1');
                    $driverCheck->execute([(int)$driverId]);
                    if (!$driverCheck->fetchColumn()) throw new InvalidArgumentException('That driver account is inactive or unavailable.');
                    $pdo->prepare("UPDATE orders SET assigned_driver_id = ? WHERE $assignmentWhere")->execute([(int)$driverId, $assignmentKey]);
                } else {
                    $pdo->prepare("UPDATE orders SET assigned_driver_id = NULL WHERE $assignmentWhere")->execute([$assignmentKey]);
                }
                add_order_history($id, (string)$currentOrder['status'], $driverId > 0 ? 'Delivery driver assigned' : 'Delivery driver assignment removed', (int)$_SESSION['user_id']);
                add_audit_log('Delivery driver assignment changed', 'orders', $id, $currentOrder['assigned_driver_id'] ?? null, $driverId > 0 ? (int)$driverId : null);
                flash_set('success', $driverId > 0 ? 'Delivery driver assigned.' : 'Delivery driver unassigned.');
            } elseif (isset($_POST['record_payment'])) {
                if (in_array($currentOrder['status'], ['cancelled', 'rejected'], true)) throw new InvalidArgumentException('Payments cannot be recorded for a cancelled or rejected order.');
                $pdo->beginTransaction();
                $paymentAnchorId = $id;
                $paymentTotal = (float)($currentOrder['booking_group_total'] ?? $currentOrder['total']);
                if (!empty($currentOrder['booking_group_id'])) {
                    $anchorStmt = $pdo->prepare('SELECT id, amount_paid, change_due FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1 FOR UPDATE');
                    $anchorStmt->execute([$currentOrder['booking_group_id']]);
                    $paymentAnchor = $anchorStmt->fetch();
                    if (!$paymentAnchor) throw new InvalidArgumentException('The shared booking payment record could not be found.');
                    $paymentAnchorId = (int)$paymentAnchor['id'];
                } else {
                    $anchorStmt = $pdo->prepare('SELECT id, amount_paid, change_due FROM orders WHERE id = ? FOR UPDATE');
                    $anchorStmt->execute([$id]);
                    $paymentAnchor = $anchorStmt->fetch();
                }
                $amountInput = trim((string)($_POST['payment_amount'] ?? ''));
                if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amountInput)) throw new InvalidArgumentException('Enter a valid positive payment amount.');
                $amount = round((float)$amountInput, 2);
                if (!is_finite($amount) || $amount > 99999999.99) throw new InvalidArgumentException('Enter a valid payment amount.');
                $method = $_POST['payment_method'] ?? '';
                $reference = $method === 'gcash' ? trim((string)($_POST['reference_number'] ?? '')) : '';
                $validMethods = ['cash', 'gcash'];
                if (!empty($currentOrder['booking_group_id'])) {
                    $groupPaidQuery = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = ? AND status = 'paid'");
                    $groupPaidQuery->execute([$paymentAnchorId]);
                    $alreadyPaid = (float)$groupPaidQuery->fetchColumn();
                    if ($alreadyPaid <= 0) $alreadyPaid = max(0, (float)$paymentAnchor['amount_paid'] - (float)$paymentAnchor['change_due']);
                } else {
                    $alreadyPaid = max(0, (float)$paymentAnchor['amount_paid'] - (float)$paymentAnchor['change_due']);
                }
                $balance = max(0, $paymentTotal - $alreadyPaid);
                if (!in_array($method, $validMethods, true) || $amount <= 0 || ($method === 'gcash' && $amount > $balance) || strlen($reference) > 120) throw new InvalidArgumentException('Enter a valid payment amount. GCash payments cannot exceed the remaining balance.');
                $appliedAmount = min($amount, $balance);
                $change = $method === 'cash' ? max(0, round($amount - $balance, 2)) : 0.0;
                $pdo->prepare("INSERT INTO payments (order_id, amount, payment_method, reference_number, received_by) VALUES (?, ?, ?, ?, ?)")->execute([$paymentAnchorId, $appliedAmount, $method, $reference !== '' ? $reference : null, $_SESSION['user_id']]);
                $newPaid = round($alreadyPaid + $amount, 2);
                if (!empty($currentOrder['booking_group_id'])) {
                    $remainingToAllocate = max(0, $newPaid - $change);
                    $groupTicketsStmt = $pdo->prepare('SELECT id, total FROM orders WHERE booking_group_id = ? ORDER BY booking_group_primary DESC, id FOR UPDATE');
                    $groupTicketsStmt->execute([$currentOrder['booking_group_id']]);
                    $allocateStmt = $pdo->prepare('UPDATE orders SET amount_paid = ?, change_due = ?, payment_method = ? WHERE id = ?');
                    foreach ($groupTicketsStmt->fetchAll() as $groupTicket) {
                        $allocated = min((float)$groupTicket['total'], $remainingToAllocate);
                        $remainingToAllocate = max(0, $remainingToAllocate - $allocated);
                        $allocateStmt->execute([$allocated, (int)$groupTicket['id'] === $paymentAnchorId ? $change : 0, $method, (int)$groupTicket['id']]);
                    }
                } else {
                    $pdo->prepare('UPDATE orders SET amount_paid = ?, change_due = ?, payment_method = ? WHERE id = ?')->execute([$newPaid, $change, $method, $id]);
                }
                $pdo->commit();
                if ($currentOrder['customer_id']) add_notification('customer', (int)$currentOrder['customer_id'], $id, 'Payment recorded', money($appliedAmount) . ' payment received for ' . $currentOrder['order_number'] . '.');
                add_audit_log('Payment recorded', 'payments', $id, $alreadyPaid, $newPaid - $change);
                flash_set('success', 'Payment recorded for booking.' . ($change > 0 ? ' Change: ' . money($change) . '.' : '') . ' Remaining balance: ' . money(max(0, $paymentTotal - ($newPaid - $change))));
            } elseif (isset($_POST['record_weight'])) {
                if (in_array($currentOrder['status'], ['cancelled', 'rejected', 'completed', 'picked_up'], true)) throw new InvalidArgumentException('Actual weight cannot be changed for this order.');
                $weight = round((float)($_POST['actual_weight'] ?? 0), 2);
                if ($weight <= 0 || $weight > 1000) throw new InvalidArgumentException('Enter an actual weight between 0.01 and 1,000 kg.');
                $itemStmt = $pdo->prepare('SELECT i.*, s.category, s.kg_per_load FROM order_items i LEFT JOIN services s ON s.id = i.service_id WHERE i.order_id = ? ORDER BY i.id');
                $itemStmt->execute([$id]);
                $orderLines = $itemStmt->fetchAll();
                $hasKg = false;
                $estimatedKgTotal = 0.0;
                foreach ($orderLines as $line) {
                    $estimate = $line['estimated_weight_kg'] !== null
                        ? (float)$line['estimated_weight_kg']
                        : ($line['unit'] === 'kg' ? (float)$line['quantity'] : 0.0);
                    if ($estimate > 0) {
                        $hasKg = true;
                        $estimatedKgTotal += $estimate;
                    }
                }
                $newSubtotal = 0.0;
                $updates = [];
                foreach ($orderLines as $line) {
                    if ($line['estimated_weight_kg'] !== null) {
                        $estimatedQty = (float)$line['estimated_weight_kg'];
                        $actualQty = $estimatedKgTotal > 0 ? $weight * $estimatedQty / $estimatedKgTotal : $weight;
                        $unitPrice = (float)$line['unit_price'];
                        $category = (string)($line['category'] ?? 'Wash');
                        $kgPerLoad = $line['kg_per_load'] !== null ? (float)$line['kg_per_load'] : null;
                        $lineTotal = service_weight_load_price($actualQty, $unitPrice, $category, $kgPerLoad);
                        $loadCount = service_weight_load_count($actualQty, $category, $kgPerLoad);
                        $updates[] = [$loadCount, $unitPrice, $lineTotal, $line['id'], $estimatedQty, $actualQty];
                        $newSubtotal += $lineTotal;
                    } elseif ($line['unit'] === 'kg') {
                        $estimatedQty = (float)$line['quantity'];
                        $actualQty = $estimatedKgTotal > 0 ? $weight * $estimatedQty / $estimatedKgTotal : $weight;
                        $perKg = (float)$line['subtotal'] / max(7.0, $estimatedQty);
                        $lineTotal = round($perKg * max(7.0, $actualQty), 2);
                        $updates[] = [$actualQty, $perKg, $lineTotal, $line['id'], $estimatedQty, $actualQty];
                        $newSubtotal += $lineTotal;
                    } else {
                        $newSubtotal += (float)$line['subtotal'];
                    }
                }
                $newSubtotal = round($newSubtotal, 2);
                $newTotal = round(max(0, $newSubtotal - (float)$currentOrder['discount']) + (float)$currentOrder['delivery_fee'], 2);
                $alreadyPaid = max(0, (float)$currentOrder['amount_paid'] - (float)$currentOrder['change_due']);
                if (!$hasKg) throw new InvalidArgumentException('This order has no weight-based service.');
                if ($alreadyPaid > $newTotal) throw new InvalidArgumentException('The new total is below the amount already paid. The recorded weight was not changed.');
                if (!empty($currentOrder['booking_group_id'])) {
                    $groupPaidCheck = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = (SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1) AND status = 'paid'");
                    $groupPaidCheck->execute([$currentOrder['booking_group_id']]);
                    $groupOtherTotals = $pdo->prepare('SELECT COALESCE(SUM(total), 0) FROM orders WHERE booking_group_id = ? AND id <> ?');
                    $groupOtherTotals->execute([$currentOrder['booking_group_id'], $id]);
                    if ((float)$groupPaidCheck->fetchColumn() > (float)$groupOtherTotals->fetchColumn() + $newTotal) throw new InvalidArgumentException('The new booking total is below the amount already paid. The recorded weight was not changed.');
                }
                $pdo->beginTransaction();
                foreach ($updates as [$qty, $unitPrice, $lineTotal, $lineId, $estimatedQty, $actualQty]) {
                    $pdo->prepare('UPDATE order_items SET quantity = ?, unit_price = ?, subtotal = ?, estimated_weight_kg = COALESCE(estimated_weight_kg, ?), actual_weight_kg = ? WHERE id = ?')->execute([$qty, $unitPrice, $lineTotal, $estimatedQty, $actualQty, $lineId]);
                }
                $pdo->prepare('UPDATE orders SET actual_weight = ?, subtotal = ?, total = ? WHERE id = ?')->execute([$weight, $newSubtotal, $newTotal, $id]);
                if (!empty($currentOrder['booking_group_id'])) {
                    $groupTotalStmt = $pdo->prepare('SELECT COALESCE(SUM(total), 0) FROM orders WHERE booking_group_id = ?');
                    $groupTotalStmt->execute([$currentOrder['booking_group_id']]);
                    $groupTotal = (float)$groupTotalStmt->fetchColumn();
                    $pdo->prepare('UPDATE orders SET booking_group_total = ? WHERE booking_group_id = ?')->execute([$groupTotal, $currentOrder['booking_group_id']]);
                    $paidAllocationStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE order_id = (SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1) AND status = 'paid'");
                    $paidAllocationStmt->execute([$currentOrder['booking_group_id']]);
                    $remainingPaid = (float)$paidAllocationStmt->fetchColumn();
                    $groupTicketStmt = $pdo->prepare('SELECT id, total FROM orders WHERE booking_group_id = ? ORDER BY booking_group_primary DESC, id');
                    $groupTicketStmt->execute([$currentOrder['booking_group_id']]);
                    $allocatePaymentStmt = $pdo->prepare('UPDATE orders SET amount_paid = ? WHERE id = ?');
                    foreach ($groupTicketStmt->fetchAll() as $groupTicket) {
                        $allocated = min((float)$groupTicket['total'], $remainingPaid);
                        $remainingPaid = max(0, $remainingPaid - $allocated);
                        $allocatePaymentStmt->execute([$allocated, (int)$groupTicket['id']]);
                    }
                }
                add_order_history($id, (string)$currentOrder['status'], 'Actual weight recorded: ' . number_format($weight, 2) . ' kg. Total recalculated to ' . money($newTotal), (int)$_SESSION['user_id']);
                $pdo->commit();
                if ($currentOrder['customer_id']) add_notification('customer', (int)$currentOrder['customer_id'], $id, 'Order weighed', 'Actual weight for ' . $currentOrder['order_number'] . ' is ' . number_format($weight, 2) . ' kg. Updated total: ' . money($newTotal) . '.');
                add_audit_log('Actual weight recorded', 'orders', $id, null, ['weight' => $weight, 'total' => $newTotal]);
                flash_set('success', 'Actual weight saved and order total recalculated.');
            } elseif (isset($_POST['refund_order'])) {
                if (!is_admin()) throw new InvalidArgumentException('Only an administrator can record a refund.');
                $amount = round((float)($_POST['refund_amount'] ?? 0), 2);
                $reason = trim($_POST['refund_reason'] ?? '');
                $refundMethod = $_POST['refund_method'] ?? $currentOrder['payment_method'];
                if (!in_array($refundMethod, ['cash', 'gcash'], true)) throw new InvalidArgumentException('Choose a valid refund method.');
                $refundOrderId = $id;
                if (!empty($currentOrder['booking_group_id'])) {
                    $refundAnchorStmt = $pdo->prepare('SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1');
                    $refundAnchorStmt->execute([$currentOrder['booking_group_id']]);
                    $refundOrderId = (int)$refundAnchorStmt->fetchColumn();
                    if (!$refundOrderId) throw new InvalidArgumentException('The shared booking payment could not be found.');
                }
                $sum = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM order_adjustments WHERE order_id = ? AND adjustment_type = 'refund'");
                $sum->execute([$refundOrderId]);
                $ledger = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END),0) FROM payments WHERE order_id = ?");
                $ledger->execute([$refundOrderId]);
                [$paymentCount, $ledgerPaid] = $ledger->fetch(PDO::FETCH_NUM);
                $paidAmount = (int)$paymentCount > 0 ? (float)$ledgerPaid : max(0, (float)($currentOrder['booking_group_total'] ?? $currentOrder['total']) - (float)$currentOrder['change_due']);
                $remaining = max(0, $paidAmount - (float)$sum->fetchColumn());
                if ($currentOrder['status'] === 'cancelled' || $amount <= 0 || $amount > $remaining || $reason === '') throw new InvalidArgumentException('Enter a refund amount up to the remaining refundable balance and a reason.');
                $pdo->prepare("INSERT INTO order_adjustments (order_id, adjustment_type, amount, payment_method, reason, created_by) VALUES (?, 'refund', ?, ?, ?, ?)")->execute([$refundOrderId, $amount, $refundMethod, $reason, $_SESSION['user_id']]);
                flash_set('success', 'Refund recorded.');
            } elseif (isset($_POST['cancel_order'])) {
                $reason = trim($_POST['cancel_reason'] ?? '');
                $refund = round((float)($_POST['cancel_refund'] ?? 0), 2);
                $cancelRefundMethod = $_POST['cancel_refund_method'] ?? $currentOrder['payment_method'];
                if (in_array($currentOrder['status'], ['cancelled', 'picked_up', 'completed', 'rejected'], true) || $reason === '') throw new InvalidArgumentException('Enter a reason. Completed, rejected or already cancelled orders cannot be cancelled.');
                if (!empty($currentOrder['booking_group_id'])) {
                    $startedGroupStmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE booking_group_id = ? AND status NOT IN ('pending', 'confirmed', 'rejected', 'cancelled')");
                    $startedGroupStmt->execute([$currentOrder['booking_group_id']]);
                    if ((int)$startedGroupStmt->fetchColumn() > 0) throw new InvalidArgumentException('This shared booking has started processing and can no longer be cancelled as a group.');
                }
                if ($refund > 0 && !is_admin()) throw new InvalidArgumentException('An administrator must record a refund.');
                if (!in_array($cancelRefundMethod, ['cash', 'gcash', 'maya', 'card'], true)) throw new InvalidArgumentException('Choose a valid refund method.');
                $cancelOrderId = $id;
                $cancelWhere = 'id = ?';
                $cancelKey = $id;
                if (!empty($currentOrder['booking_group_id'])) {
                    $cancelAnchorStmt = $pdo->prepare('SELECT id FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1');
                    $cancelAnchorStmt->execute([$currentOrder['booking_group_id']]);
                    $cancelOrderId = (int)$cancelAnchorStmt->fetchColumn();
                    if (!$cancelOrderId) throw new InvalidArgumentException('The shared booking payment could not be found.');
                    $cancelWhere = 'booking_group_id = ?';
                    $cancelKey = $currentOrder['booking_group_id'];
                }
                $sum = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM order_adjustments WHERE order_id = ? AND adjustment_type = 'refund'");
                $sum->execute([$cancelOrderId]);
                $ledger = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END),0) FROM payments WHERE order_id = ?");
                $ledger->execute([$cancelOrderId]);
                [$paymentCount, $ledgerPaid] = $ledger->fetch(PDO::FETCH_NUM);
                $paidAmount = (int)$paymentCount > 0 ? (float)$ledgerPaid : max(0, (float)($currentOrder['booking_group_total'] ?? $currentOrder['total']) - (float)$currentOrder['change_due']);
                if ($refund < 0 || $refund > max(0, $paidAmount - (float)$sum->fetchColumn())) throw new InvalidArgumentException('Refund cannot exceed the amount already paid.');
                $pdo->beginTransaction();
                $pdo->prepare("INSERT INTO order_adjustments (order_id, adjustment_type, amount, reason, created_by) VALUES (?, 'cancellation', 0, ?, ?)")->execute([$cancelOrderId, $reason, $_SESSION['user_id']]);
                if ($refund > 0) $pdo->prepare("INSERT INTO order_adjustments (order_id, adjustment_type, amount, payment_method, reason, created_by) VALUES (?, 'refund', ?, ?, ?, ?)")->execute([$cancelOrderId, $refund, $cancelRefundMethod, 'Refund on cancellation: ' . $reason, $_SESSION['user_id']]);
                $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE $cancelWhere")->execute([$cancelKey]);
                $pdo->prepare('UPDATE delivery_tracking SET is_active = 0, latitude = NULL, longitude = NULL, accuracy = NULL, heading = NULL, speed = NULL, customer_location_shared = 0, customer_latitude = NULL, customer_longitude = NULL, customer_accuracy = NULL, customer_location_updated_at = NULL, customer_shared_at = NULL, stopped_at = NOW() WHERE order_id = ?')->execute([$cancelOrderId]);
                if (!empty($currentOrder['booking_group_id'])) {
                    $cancelTicketsStmt = $pdo->prepare('SELECT id FROM orders WHERE booking_group_id = ?');
                    $cancelTicketsStmt->execute([$currentOrder['booking_group_id']]);
                    foreach ($cancelTicketsStmt->fetchAll(PDO::FETCH_COLUMN) as $ticketId) add_order_history((int)$ticketId, 'cancelled', 'Booking cancelled: ' . $reason, (int)$_SESSION['user_id']);
                } else {
                    add_order_history($id, 'cancelled', 'Cancelled: ' . $reason, (int)$_SESSION['user_id']);
                }
                $pdo->commit();
                if ($currentOrder['customer_id']) add_notification('customer', (int)$currentOrder['customer_id'], $id, 'Order cancelled', $currentOrder['order_number'] . ' was cancelled.');
                add_audit_log('Order cancelled', 'orders', $id, $currentOrder['status'], 'cancelled');
                flash_set('success', 'Order cancelled and reason recorded.');
            } else {
                $status = $_POST['status'] ?? '';
                if (!in_array($status, order_next_statuses($currentOrder['status'], $processItems), true)) throw new InvalidArgumentException('That status change is not allowed from the current stage.');
                $isDeliveryOrder = $currentOrder['order_type'] === 'delivery_request';
                if ($status === 'out_for_delivery' && !$isDeliveryOrder) throw new InvalidArgumentException('Only delivery requests can be sent out for delivery.');
                if ($status === 'out_for_delivery' && !empty($currentOrder['booking_group_id'])) {
                    $unfinishedTickets = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE booking_group_id = ? AND status <> 'ready_for_pickup'");
                    $unfinishedTickets->execute([$currentOrder['booking_group_id']]);
                    if ((int)$unfinishedTickets->fetchColumn() > 0) throw new InvalidArgumentException('All service tickets in this booking must be ready before the shared delivery starts.');
                }
                if ($isDeliveryOrder && $currentOrder['status'] === 'ready_for_pickup' && $status !== 'out_for_delivery') throw new InvalidArgumentException('Delivery requests must be sent out for delivery before completion.');
                if ($isDeliveryOrder && $status === 'completed' && $currentOrder['status'] !== 'out_for_delivery') throw new InvalidArgumentException('Mark this delivery as Out for Delivery before completing it.');
                if ($status === 'out_for_delivery' && trim((string)($currentOrder['delivery_address'] ?? '')) === '') throw new InvalidArgumentException('Add a delivery address before sending this order out.');
                if ($status === 'completed') {
                    $kgCheck = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ? AND (unit = 'kg' OR estimated_weight_kg IS NOT NULL)");
                    $kgCheck->execute([$id]);
                    if ((int)$kgCheck->fetchColumn() > 0 && $currentOrder['actual_weight'] === null) throw new InvalidArgumentException('Record the actual weight before completing this order.');
                    $alreadyPaid = max(0, (float)$currentOrder['amount_paid'] - (float)$currentOrder['change_due']);
                    if ($alreadyPaid < (float)$currentOrder['total']) throw new InvalidArgumentException('Record the remaining payment before completing this order.');
                }
                $pdo->beginTransaction();
                $assignedSql = $status === 'confirmed' ? ', assigned_staff_id = COALESCE(assigned_staff_id, ?)' : '';
                $statusStmt = $pdo->prepare('UPDATE orders SET status = ?' . $assignedSql . ($status === 'completed' ? ', completed_at = NOW()' : '') . ' WHERE id = ?');
                $status === 'confirmed' ? $statusStmt->execute([$status, $_SESSION['user_id'], $id]) : $statusStmt->execute([$status, $id]);
                if ($status === 'out_for_delivery') {
                    $assignedDriver = $pdo->prepare('SELECT id FROM delivery_drivers WHERE id = ? AND is_active = 1 LIMIT 1');
                    $assignedDriver->execute([(int)($currentOrder['assigned_driver_id'] ?? 0)]);
                    if (!$assignedDriver->fetchColumn()) throw new InvalidArgumentException('Assign an active delivery driver before sending this order out.');
                    $pdo->prepare(
                        'INSERT INTO delivery_tracking (order_id, driver_code_hash, is_active, started_at)
                         VALUES (?, NULL, 1, NOW())
                         ON DUPLICATE KEY UPDATE driver_code_hash = NULL, is_active = 1,
                             latitude = NULL, longitude = NULL, accuracy = NULL, heading = NULL, speed = NULL,
                             started_at = NOW(), updated_at = NULL, stopped_at = NULL'
                    )->execute([$id]);
                } elseif ($status === 'completed') {
                    $pdo->prepare('UPDATE delivery_tracking SET is_active = 0, latitude = NULL, longitude = NULL, accuracy = NULL, heading = NULL, speed = NULL, customer_location_shared = 0, customer_latitude = NULL, customer_longitude = NULL, customer_accuracy = NULL, customer_location_updated_at = NULL, customer_shared_at = NULL, stopped_at = NOW() WHERE order_id = ?')->execute([$id]);
                }
                $label = order_status_labels()[$status] ?? ucwords(str_replace('_', ' ', $status));
                add_order_history($id, $status, 'Status changed to ' . $label, (int)$_SESSION['user_id']);
                if ($currentOrder['customer_id']) {
                    $readyLabel = $isDeliveryOrder ? 'Delivery' : 'Pick-up';
                    $message = $isFullService && $status === 'ready_for_pickup'
                        ? $currentOrder['order_number'] . ' completed Full Service (Wash, Dry, Fold) and is Ready for ' . $readyLabel . '.'
                        : $currentOrder['order_number'] . ' is now ' . $label . '.';
                    add_notification('customer', (int)$currentOrder['customer_id'], $id, 'Laundry status updated', $message);
                }
                add_audit_log('Order status changed', 'orders', $id, $currentOrder['status'], $status);
                $pdo->commit();

                flash_set('success', 'Order status updated to ' . $label . '.');
            }
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash_set('error', $e->getMessage());
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Order update failed for order ' . $id . ': ' . $e->getMessage());
            flash_set('error', 'Unable to save this order update. Refresh the page and try again.');
        }
    }
    redirect("order_view.php?id=$id");
}

$stmt = $pdo->prepare("SELECT o.*, u.full_name AS created_by_name, assigned.full_name AS assigned_staff_name, driver.full_name AS assigned_driver_name, driver.username AS assigned_driver_username, c.phone AS customer_phone
                       FROM orders o LEFT JOIN users u ON u.id = o.created_by
                       LEFT JOIN users assigned ON assigned.id = o.assigned_staff_id
                       LEFT JOIN delivery_drivers driver ON driver.id = o.assigned_driver_id
                       LEFT JOIN customers c ON c.id = o.customer_id
                       WHERE o.id = ?");
$stmt->execute([$id]);
$order = $stmt->fetch();

if (!$order) {
    flash_set('error', 'Order not found.');
    redirect('orders.php');
}
$bookingTickets = [];
if (!empty($order['booking_group_id'])) {
    $bookingTicketsStmt = $pdo->prepare('SELECT id, order_number, status, total FROM orders WHERE booking_group_id = ? ORDER BY booking_group_primary DESC, id');
    $bookingTicketsStmt->execute([$order['booking_group_id']]);
    $bookingTickets = $bookingTicketsStmt->fetchAll();
}

$availableDrivers = $pdo->query('SELECT id, full_name, username FROM delivery_drivers WHERE is_active = 1 ORDER BY full_name')->fetchAll();
$items = $pdo->prepare("SELECT oi.*, s.category FROM order_items oi LEFT JOIN services s ON s.id = oi.service_id WHERE oi.order_id = ?");
$items->execute([$id]);
$lines = $items->fetchAll();
$isFullService = order_has_full_service($lines);
$hasWeightService = false;
$estimatedWeightTotal = 0.0;
foreach ($lines as $line) {
    if ($line['unit'] === 'kg' || $line['estimated_weight_kg'] !== null) {
        $hasWeightService = true;
        $estimatedWeightTotal += $line['estimated_weight_kg'] !== null ? (float)$line['estimated_weight_kg'] : ($line['unit'] === 'kg' ? (float)$line['quantity'] : 0.0);
    }
}

$statusFlow   = order_next_statuses($order['status'], $lines);
if ($order['order_type'] === 'delivery_request') {
    if ($order['status'] === 'confirmed' && ($order['handoff_type'] ?? '') === 'pickup_delivery') $statusFlow = [];
    if ($order['status'] === 'confirmed' && ($order['handoff_type'] ?? '') === 'dropoff_delivery') $statusFlow = ['received'];
    if ($order['status'] === 'picked_up_for_service') $statusFlow = ['received'];
    if ($order['status'] === 'ready_for_pickup') $statusFlow = ['out_for_delivery'];
} else {
    $statusFlow = array_values(array_diff($statusFlow, ['out_for_delivery']));
}
$statusLabels = order_status_labels();
$statusActionLabels = [
    'confirmed' => 'Accept Request',
    'picked_up_for_service' => 'Driver Picked Up',
    'received' => 'Mark Received at Shop',
    'washing' => 'Washing',
    'drying' => 'Drying',
    'folding' => 'Mark as Folding',
    'ready_for_pickup' => 'Ready for Pickup',
    'out_for_delivery' => 'Send for Delivery',
    'completed' => 'Complete Order',
];
if ($order['order_type'] === 'delivery_request') {
    $statusLabels['ready_for_pickup'] = 'Ready for Delivery';
    $statusActionLabels['ready_for_pickup'] = 'Ready for Delivery';
}
$gcashStmt = $pdo->prepare('SELECT g.*, u.full_name AS reviewer_name FROM gcash_payment_submissions g LEFT JOIN users u ON u.id = g.reviewed_by WHERE g.order_id = COALESCE((SELECT gp.id FROM orders gp WHERE gp.booking_group_id = ? AND gp.booking_group_primary = 1 LIMIT 1), ?) ORDER BY g.id DESC LIMIT 1');
$gcashStmt->execute([$order['booking_group_id'], $id]);
$gcashSubmission = $gcashStmt->fetch();
$gcashUnverified = $order['payment_method'] === 'gcash_pending' && (!$gcashSubmission || $gcashSubmission['status'] !== 'verified');
$paymentStmt = $pdo->prepare('SELECT p.*, u.full_name AS received_by_name FROM payments p LEFT JOIN users u ON u.id = p.received_by WHERE p.order_id = COALESCE((SELECT gp.id FROM orders gp WHERE gp.booking_group_id = ? AND gp.booking_group_primary = 1 LIMIT 1), ?) ORDER BY p.paid_at, p.id');
$paymentStmt->execute([$order['booking_group_id'], $id]);
$payments = $paymentStmt->fetchAll();
$paidTotal = 0.0;
foreach ($payments as $payment) if ($payment['status'] === 'paid') $paidTotal += (float)$payment['amount'];
if (!$payments) {
    if (!empty($order['booking_group_id'])) {
        $groupPaidStmt = $pdo->prepare('SELECT amount_paid, change_due FROM orders WHERE booking_group_id = ? AND booking_group_primary = 1 LIMIT 1');
        $groupPaidStmt->execute([$order['booking_group_id']]);
        $groupPaid = $groupPaidStmt->fetch();
        $paidTotal = $groupPaid ? max(0, (float)$groupPaid['amount_paid'] - (float)$groupPaid['change_due']) : 0;
    } else {
        $paidTotal = max(0, (float)$order['amount_paid'] - (float)$order['change_due']);
    }
}
$remainingBalance = max(0, (float)($order['booking_group_total'] ?? $order['total']) - $paidTotal);

/* ---------- Status timeline for this order ---------- */
$history = order_history($id);
$adjustmentStmt = $pdo->prepare('SELECT a.*, u.full_name FROM order_adjustments a LEFT JOIN users u ON u.id = a.created_by WHERE a.order_id = ? ORDER BY a.id DESC');
$adjustmentStmt->execute([$id]);
$adjustments = $adjustmentStmt->fetchAll();
$refundTotal = 0.0;
foreach ($adjustments as $adjustment) if ($adjustment['adjustment_type'] === 'refund') $refundTotal += (float)$adjustment['amount'];
$refundableBalance = max(0, $paidTotal - $refundTotal);
$smsPhone = preg_replace('/[^0-9+]/', '', (string)($order['customer_phone'] ?? ''));

$pageTitle = 'Order ' . $order['order_number'];
$pageSubtitle = 'Order details';
include __DIR__ . '/includes/header.php';
?>

<div class="row-between mb-16">
  <a class="btn btn-outline btn-sm" href="orders.php">← All orders</a>
  <div>
    <a class="btn btn-outline btn-sm" href="receipt.php?id=<?= (int)$id ?>" target="_blank">🖨️ Receipt</a>
  </div>
</div>

<div class="grid two">
  <div class="card">
    <h2>Summary</h2>
    <table>
      <tbody>
        <tr><td class="muted">Order #</td><td><strong><?= e($order['order_number']) ?></strong></td></tr>
        <?php if ($bookingTickets): ?><tr><td class="muted">Shared booking</td><td><?= count($bookingTickets) ?> separate service tickets · Combined total <?= money($order['booking_group_total']) ?><br><?php foreach ($bookingTickets as $bookingTicket): ?><a href="order_view.php?id=<?= (int)$bookingTicket['id'] ?>"><?= e($bookingTicket['order_number']) ?></a> (<?= e($statusLabels[$bookingTicket['status']] ?? $bookingTicket['status']) ?>)<?= $bookingTicket['id'] === end($bookingTickets)['id'] ? '' : ' · ' ?><?php endforeach; ?></td></tr><?php endif; ?>
        <tr><td class="muted">Date</td><td><?= e(date('M j, Y g:i A', strtotime($order['created_at']))) ?></td></tr>
        <tr><td class="muted">Type</td><td><span class="badge badge-<?= e($order['order_type']) ?>"><?= $order['order_type'] === 'delivery_request' ? (($order['handoff_type'] ?? '') === 'pickup_delivery' ? 'Pickup & Delivery' : 'Drop-off & Delivery') : ($order['order_type'] === 'drop_off' ? 'Drop-off' : 'Walk-in') ?></span></td></tr>
        <tr><td class="muted">Service Status</td><td><span class="badge badge-<?= e($order['status']) ?>"><?= e($statusLabels[$order['status']] ?? $order['status']) ?></span></td></tr>
        <tr><td class="muted">Customer</td><td><?= e($order['customer_name'] ?: 'Walk-in') ?></td></tr>
        <?php if ($isFullService): ?><tr><td class="muted">Process</td><td>Full Service (Wash, Dry, Fold)</td></tr><?php endif; ?>
        <?php $serviceAddress = $order['order_type'] === 'delivery_request' ? ($order['delivery_address'] ?? '') : ($order['pickup_address'] ?? ''); ?>
        <?php if ($serviceAddress !== ''): ?>
          <tr><td class="muted"><?= $order['order_type'] === 'delivery_request' ? 'Delivery address' : 'Pick-up address' ?></td><td><?= e($serviceAddress) ?><br><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= rawurlencode($serviceAddress) ?>" target="_blank" rel="noopener">Open location in Maps</a></td></tr>
        <?php endif; ?>
        <?php if ($order['expected_pickup']): ?>
          <tr><td class="muted"><?= ($order['handoff_type'] ?? '') === 'pickup_delivery' ? 'Preferred pickup' : 'Preferred drop-off' ?></td><td><?= e(date('M j, Y g:i A', strtotime($order['expected_pickup']))) ?></td></tr>
        <?php endif; ?>
        <tr><td class="muted">Payment Method</td><td><?= $order['payment_method'] === 'gcash_pending' ? 'GCash (awaiting verification)' : ($order['payment_method'] === 'cash_on_handoff' ? (($order['handoff_type'] ?? '') === 'pickup_delivery' ? 'Cash to driver upon pickup' : 'Cash at shop upon drop-off') : e(strtoupper($order['payment_method']))) ?></td></tr>
        <?php if ($order['actual_weight'] !== null): ?><tr><td class="muted">Actual Weight</td><td><?= e($order['actual_weight']) ?> kg</td></tr><?php endif; ?>
        <?php if ($order['assigned_staff_name']): ?><tr><td class="muted">Assigned Staff</td><td><?= e($order['assigned_staff_name']) ?></td></tr><?php endif; ?>
        <?php if ($order['assigned_driver_name']): ?><tr><td class="muted">Delivery Driver</td><td><?= e($order['assigned_driver_name']) ?></td></tr><?php endif; ?>
        <?php if ($order['notes']): ?>
          <tr><td class="muted">Notes</td><td><?= e($order['notes']) ?></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h2>Items</h2>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Service</th><th>Qty</th><th class="num">Price</th><th class="num">Amount</th></tr></thead>
        <tbody>
          <?php foreach ($lines as $l): ?>
          <tr>
            <td><?= e($l['service_name']) ?></td>
            <td><?= e(rtrim(rtrim(number_format($l['quantity'], 2), '0'), '.')) ?> <?= e($l['unit']) ?><?php if ($l['estimated_weight_kg'] !== null): ?> (<?= e(rtrim(rtrim(number_format($l['estimated_weight_kg'], 2), '0'), '.')) ?> kg estimated)<?php endif; ?></td>
            <td class="num"><?= money($l['unit_price']) ?><?= $l['unit'] === 'kg' ? ' / kg' : ($l['unit'] === 'load' ? ' / load' : ' / piece') ?></td>
            <td class="num"><?= money($l['subtotal']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <td colspan="3" class="right"><strong>Subtotal</strong></td>
            <td class="num"><?= money($order['subtotal']) ?></td>
          </tr>
          <?php if ($order['discount'] > 0): ?>
          <tr>
            <td colspan="3" class="right muted">Discount</td>
            <td class="num">-<?= money($order['discount']) ?></td>
          </tr>
          <?php endif; ?>
          <?php if ((float)($order['delivery_fee'] ?? 0) > 0): ?>
          <tr>
            <td colspan="3" class="right muted">Delivery fee</td>
            <td class="num"><?= money($order['delivery_fee']) ?></td>
          </tr>
          <?php endif; ?>
          <tr>
            <td colspan="3" class="right"><strong>Total</strong></td>
            <td class="num"><strong><?= money($order['total']) ?></strong></td>
          </tr>
          <?php if ($order['payment_method'] === 'cash'): ?>
          <tr>
            <td colspan="3" class="right muted">Tendered</td>
            <td class="num"><?= money($order['amount_paid']) ?></td>
          </tr>
          <tr>
            <td colspan="3" class="right muted">Change</td>
            <td class="num"><?= money($order['change_due']) ?></td>
          </tr>
          <?php endif; ?>
        </tfoot>
      </table>
    </div>
  </div>
</div>


<?php if (!is_admin() && !$gcashUnverified && $hasWeightService): ?>
<div class="card mt-16">
  <h2>Actual weight and billing</h2>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Service</th><th>Quantity / loads</th><th class="num">Estimated kg</th><th class="num">Actual kg</th><th class="num">Updated billing</th></tr></thead>
      <tbody>
        <?php foreach ($lines as $line): ?>
          <?php
            $estimatedKg = $line['estimated_weight_kg'] !== null ? (float)$line['estimated_weight_kg'] : ($line['unit'] === 'kg' ? (float)$line['quantity'] : null);
            $actualKg = $estimatedKg !== null
                ? ($line['actual_weight_kg'] !== null
                    ? (float)$line['actual_weight_kg']
                    : ($order['actual_weight'] !== null && $estimatedWeightTotal > 0 ? (float)$order['actual_weight'] * $estimatedKg / $estimatedWeightTotal : null))
                : null;
          ?>
          <tr>
            <td><?= e($line['service_name']) ?></td>
            <td><?= e(rtrim(rtrim(number_format((float)$line['quantity'], 2), '0'), '.')) ?> <?= e($line['unit'] === 'load' && (float)$line['quantity'] !== 1.0 ? 'loads' : $line['unit']) ?></td>
            <td class="num"><?= $estimatedKg !== null ? e(rtrim(rtrim(number_format($estimatedKg, 2), '0'), '.')) . ' kg' : '—' ?></td>
            <td class="num"><?= $actualKg !== null ? e(rtrim(rtrim(number_format($actualKg, 2), '0'), '.')) . ' kg' : '—' ?></td>
            <td class="num"><?= money($line['subtotal']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr><td colspan="4" class="right"><strong>Updated total</strong></td><td class="num"><strong><?= money($order['total']) ?></strong></td></tr></tfoot>
    </table>
  </div>
  <p><?= $bookingTickets ? 'This ticket' : 'Current total' ?>: <strong><?= money($order['total']) ?></strong><?php if ($bookingTickets): ?> · Booking total: <strong><?= money($order['booking_group_total']) ?></strong><?php endif; ?> · Booking paid: <strong><?= money($paidTotal) ?></strong> · Booking balance: <strong><?= money($remainingBalance) ?></strong></p>
  <?php if (!in_array($order['status'], ['cancelled', 'rejected', 'completed', 'picked_up'], true)): ?>
  <form method="post" action="order_view.php?id=<?= (int)$id ?>" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="record_weight" value="1">
    <div><label for="actualWeight">Actual laundry weight (kg)</label><input id="actualWeight" name="actual_weight" type="number" min="0.01" max="1000" step="0.01" value="<?= e($order['actual_weight'] ?? '') ?>" required></div>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Save weight and recalculate</button></div>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!is_admin() && !$gcashUnverified && $order['order_type'] === 'delivery_request' && !in_array($order['status'], ['completed', 'picked_up', 'cancelled', 'rejected'], true)): ?>
<div class="card mt-16">
  <h2>Assign delivery driver</h2>
  <p class="muted">Assign an active driver for customer pickup and final delivery. The assigned driver can update collection/delivery status and share live location.</p>
  <form method="post" action="order_view.php?id=<?= (int)$id ?>" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="assign_delivery_driver" value="1">
    <div>
      <label for="deliveryDriver">Driver</label>
      <select id="deliveryDriver" name="driver_id" required <?= $order['status'] === 'out_for_delivery' ? 'disabled' : '' ?>>
        <option value="0">Unassigned</option>
        <?php foreach ($availableDrivers as $driver): ?>
          <option value="<?= (int)$driver['id'] ?>" <?= (int)($order['assigned_driver_id'] ?? 0) === (int)$driver['id'] ? 'selected' : '' ?>><?= e($driver['full_name']) ?> (<?= e($driver['username']) ?>)</option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php if ($order['status'] !== 'out_for_delivery'): ?><div class="form-actions"><button class="btn btn-outline" type="submit">Save driver assignment</button></div><?php endif; ?>
  </form>
  <?php if ($order['status'] === 'out_for_delivery'): ?><p class="success mt-16">Assigned to <?= e($order['assigned_driver_name'] ?: 'driver') ?>. The driver signs into the Driver screen in the mobile app.</p><?php endif; ?>
</div>
<?php endif; ?>
<div class="card mt-16">
  <h2>Payments</h2>
  <?php if ($gcashSubmission): ?>
    <div class="<?= $gcashSubmission['status'] === 'verified' ? 'success' : ($gcashSubmission['status'] === 'rejected' ? 'error' : 'notice') ?> mt-16">
      <strong>Mobile GCash transfer: <?= e(ucfirst($gcashSubmission['status'])) ?></strong><br>
      Amount: <?= money($gcashSubmission['amount']) ?> | Reference: <?= e($gcashSubmission['reference_number']) ?><br>
      Submitted: <?= e(date('M j, Y g:i A', strtotime($gcashSubmission['submitted_at']))) ?>
      <?php if ($gcashSubmission['review_note']): ?><br>Review note: <?= e($gcashSubmission['review_note']) ?><?php endif; ?>
      <?php if ($gcashSubmission['reviewer_name']): ?><br>Reviewed by: <?= e($gcashSubmission['reviewer_name']) ?><?php endif; ?>
    </div>
      <?php if ($gcashSubmission['status'] === 'pending' && $order['payment_method'] === 'gcash_pending' && (!isset($order['booking_group_id']) || empty($order['booking_group_id']) || !empty($order['booking_group_primary']))): ?>
      <div class="form-actions mt-16">
        <form method="post" action="order_view.php?id=<?= (int)$id ?>" onsubmit="return confirm('Confirm this transfer in the Admin GCash account before verifying it. Continue?');">
          <?= csrf_field() ?><input type="hidden" name="verify_gcash" value="1"><button class="btn btn-primary" type="submit">Verify GCash payment</button>
        </form>
        <form method="post" action="order_view.php?id=<?= (int)$id ?>">
          <?= csrf_field() ?><input type="hidden" name="reject_gcash" value="1"><label for="gcashReviewNote">Reason if rejecting (optional)</label><input id="gcashReviewNote" name="gcash_review_note" maxlength="255" placeholder="Reference not found or amount mismatch"><button class="btn btn-danger mt-16" type="submit">Reject reference</button>
        </form>
      </div>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($gcashUnverified): ?><p class="notice mt-16">This order is on hold until the GCash transfer is verified.</p><?php endif; ?>
  <?php if ($payments): ?><div class="table-wrap"><table><thead><tr><th>Date</th><th>Method</th><th>Reference</th><th>Received by</th><th class="num">Amount</th></tr></thead><tbody><?php foreach ($payments as $payment): ?><tr><td><?= e(date('M j, Y g:i A', strtotime($payment['paid_at']))) ?></td><td><?= e(strtoupper($payment['payment_method'])) ?></td><td><?= e($payment['reference_number'] ?: '—') ?></td><td><?= e($payment['received_by_name'] ?: '—') ?></td><td class="num"><?= money($payment['amount']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><p class="muted">No payment ledger entries yet.</p><?php endif; ?>
  <?php if (!is_admin() && !$gcashUnverified && $order['payment_method'] !== 'gcash_pending' && $remainingBalance > 0 && !in_array($order['status'], ['cancelled', 'rejected'], true)): ?>
  <form method="post" action="order_view.php?id=<?= (int)$id ?>" class="form-row mt-16">
    <?= csrf_field() ?><input type="hidden" name="record_payment" value="1">
    <div><label for="paymentAmount">Amount tendered (balance <?= money($remainingBalance) ?>)</label><input id="paymentAmount" name="payment_amount" type="number" min="0.01" step="0.01" data-balance="<?= e($remainingBalance) ?>" required><p id="changePreview" class="muted" aria-live="polite" hidden>Change: <strong><?= money(0) ?></strong></p></div>
    <div><label for="paymentMethod">Payment Method</label><select id="paymentMethod" name="payment_method" required><?php foreach (['cash' => 'Cash', 'gcash' => 'GCash'] as $value => $label): ?><option value="<?= e($value) ?>" <?= $value === $order['payment_method'] ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div id="referenceNumberField" <?= $order['payment_method'] === 'gcash' ? '' : 'hidden' ?>><label for="referenceNumber">Reference number (optional)</label><input id="referenceNumber" name="reference_number" maxlength="120"></div>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Record Payment</button></div>
  </form>
  <script>
  (function () {
    var amount = document.getElementById('paymentAmount');
    var method = document.getElementById('paymentMethod');
    var referenceField = document.getElementById('referenceNumberField');
    var reference = document.getElementById('referenceNumber');
    var changePreview = document.getElementById('changePreview');
    if (!amount || !method) return;
    function updatePaymentFields() {
      var isCash = method.value === 'cash';
      var balance = Number(amount.dataset.balance || 0);
      var tendered = Number(amount.value || 0);
      referenceField.hidden = isCash;
      reference.disabled = isCash;
      amount.max = isCash ? '' : String(balance);
      changePreview.hidden = !isCash || tendered <= balance;
      if (!changePreview.hidden) changePreview.querySelector('strong').textContent = peso(Math.max(0, tendered - balance));
    }
    method.addEventListener('change', updatePaymentFields);
    amount.addEventListener('input', updatePaymentFields);
    updatePaymentFields();
  })();
  </script>
  <?php endif; ?>
</div>

<?php if ($order['customer_id']): ?>
<div class="card mt-16">
  <h2>Notify customer</h2>
  <p class="muted">Write an order update. It will appear in the customer Alerts page and be sent as a phone push if notifications are enabled.</p>
  <form method="post" action="order_view.php?id=<?= (int)$id ?>" onsubmit="return confirm('Send this message to the customer Alerts page and phone notifications?');">
    <?= csrf_field() ?><input type="hidden" name="notify_customer" value="1">
    <label for="customerMessage">Message to customer</label>
    <textarea id="customerMessage" name="customer_message" maxlength="500" rows="4" required placeholder="Type an update about this order..."></textarea>
    <button type="submit" class="btn btn-primary mt-16">Send to customer</button>
  </form>
</div>
<?php endif; ?>

<?php if (!is_admin() && !$gcashUnverified && !in_array($order['status'], ['cancelled', 'rejected', 'completed', 'picked_up'], true)): ?>
<div class="card mt-16">
  <h2>Update Status</h2>
  <?php if ($isFullService && in_array($order['status'], ['drying', 'folding'], true)): ?><p class="muted">Mark the order as Folding after drying. Once folding is complete, mark it Ready for Delivery or Pickup.</p><?php endif; ?>
  <div class="row-between">
    <?php foreach ($statusFlow as $st): ?>
      <form method="post" action="order_view.php?id=<?= (int)$id ?>" style="display:inline;">
        <?= csrf_field() ?>
        <input type="hidden" name="update_status" value="1">
        <input type="hidden" name="status" value="<?= e($st) ?>">
        <button type="submit" class="btn <?= $st === 'rejected' ? 'btn-danger' : 'btn-primary' ?> btn-sm">
          <?= e($statusActionLabels[$st] ?? $statusLabels[$st]) ?>
        </button>
      </form>
    <?php endforeach; ?>

    <?php if (!in_array($order['status'], ['picked_up', 'completed', 'rejected'], true)): ?><form method="post" action="order_view.php?id=<?= (int)$id ?>"
          onsubmit="return confirm('<?= $bookingTickets ? 'Cancel this entire booking and all service tickets? This cannot be undone.' : 'Cancel this order? This cannot be undone.' ?>');">
      <?= csrf_field() ?><input type="hidden" name="cancel_order" value="1">
      <label for="cancelReason">Cancellation reason</label><input id="cancelReason" name="cancel_reason" maxlength="255" required placeholder="Reason for cancellation">
      <?php if (is_admin()): ?><label for="cancelRefund">Refund now (optional)</label><input id="cancelRefund" name="cancel_refund" type="number" min="0" max="<?= e($order['booking_group_total'] ?? $order['total']) ?>" step="0.01" value="0"><label for="cancelRefundMethod">Refund method</label><select id="cancelRefundMethod" name="cancel_refund_method"><?php foreach (['cash' => 'Cash', 'gcash' => 'GCash'] as $method => $methodLabel): ?><option value="<?= e($method) ?>" <?= $method === $order['payment_method'] ? 'selected' : '' ?>><?= e($methodLabel) ?></option><?php endforeach; ?></select><?php endif; ?>
      <button type="submit" class="btn btn-danger btn-sm"><?= $bookingTickets ? 'Cancel entire booking' : 'Cancel order' ?></button>
    </form><?php endif; ?>
  </div>
</div>
<?php else: ?>
<div class="card mt-16">
  <p class="muted mb-0">This order is <?= e(strtolower($statusLabels[$order['status']] ?? $order['status'])) ?>.</p>
</div>
<?php endif; ?>


<?php if ($adjustments): ?><div class="card mt-16"><h2>Cancellations &amp; refunds</h2><div class="table-wrap"><table><thead><tr><th>Date</th><th>Action</th><th>Reason</th><th>Method</th><th class="num">Amount</th><th>Recorded by</th></tr></thead><tbody>
<?php foreach ($adjustments as $adj): ?><tr><td><?= e(date('M j, Y g:i A', strtotime($adj['created_at']))) ?></td><td><?= $adj['adjustment_type'] === 'refund' ? 'Refund' : 'Cancelled' ?></td><td><?= e($adj['reason']) ?></td><td><?= e($adj['payment_method'] ? strtoupper($adj['payment_method']) : '—') ?></td><td class="num"><?= $adj['adjustment_type'] === 'refund' ? money($adj['amount']) : '—' ?></td><td><?= e($adj['full_name'] ?: '—') ?></td></tr><?php endforeach; ?>
</tbody></table></div></div><?php endif; ?>

<!-- ================= Status Timeline ================= -->
<?php
$isDeliveryTimeline = $order['order_type'] === 'delivery_request';
$timelineStages = [
    ['key' => 'pending', 'label' => 'Pending', 'detail' => 'Service request submitted through the mobile app.'],
    ['key' => 'confirmed', 'label' => 'Accepted', 'detail' => 'The shop accepted your request.'],
];
if ($isDeliveryTimeline && ($order['handoff_type'] ?? '') === 'pickup_delivery') {
    $timelineStages[] = ['key' => 'picked_up_for_service', 'label' => 'Picked Up by Driver', 'detail' => 'Driver collected the laundry for service.'];
}
$timelineStages[] = ['key' => 'received', 'label' => 'Received at Shop', 'detail' => 'Laundry arrived at the shop.'];
foreach (order_process_statuses($lines) as $processStatus) {
    $timelineStages[] = [
        'key' => $processStatus,
        'label' => $statusLabels[$processStatus] ?? ucwords(str_replace('_', ' ', $processStatus)),
        'detail' => $processStatus === 'folding'
            ? 'Laundry is being folded.'
            : 'Laundry is being ' . strtolower($statusLabels[$processStatus] ?? $processStatus) . '.',
    ];
}
$timelineStages[] = [
    'key' => 'ready_for_pickup',
    'label' => $isDeliveryTimeline ? 'Ready for Delivery' : 'Ready for Pickup',
    'detail' => $isDeliveryTimeline ? 'Laundry is ready for the assigned driver.' : 'Laundry is ready for customer pickup.',
];
if ($isDeliveryTimeline) {
    $timelineStages[] = ['key' => 'out_for_delivery', 'label' => 'Out for Delivery', 'detail' => 'Driver is bringing the laundry to the customer.'];
}
$timelineStages[] = ['key' => 'completed', 'label' => $isDeliveryTimeline ? 'Delivered' : 'Completed', 'detail' => $isDeliveryTimeline ? 'Laundry was delivered successfully.' : 'Laundry was picked up successfully.'];
$timelineCurrentMap = [
    'pending' => 'pending', 'confirmed' => 'confirmed', 'picked_up_for_service' => 'picked_up_for_service',
    'received' => 'received', 'weighing' => (order_process_statuses($lines)[0] ?? 'received'),
    'washing' => 'washing', 'drying' => 'drying', 'folding' => 'folding',
    'ready' => 'ready_for_pickup', 'ready_for_pickup' => 'ready_for_pickup',
    'out_for_delivery' => 'out_for_delivery', 'completed' => 'completed', 'picked_up' => 'completed',
];
$timelineCurrentKey = $timelineCurrentMap[$order['status']] ?? 'pending';
$timelineCurrentIndex = 0;
foreach ($timelineStages as $timelineIndex => $timelineStage) {
    if ($timelineStage['key'] === $timelineCurrentKey) { $timelineCurrentIndex = $timelineIndex; break; }
}
$timelineHistory = [];
foreach ($history as $historyEntry) {
    $historyKey = $timelineCurrentMap[$historyEntry['status']] ?? null;
    if ($historyKey && !isset($timelineHistory[$historyKey])) $timelineHistory[$historyKey] = $historyEntry;
}
?>
<style>
/* Original web Status Timeline: completed/current green, future muted. */
.order-status-timeline { position:relative; padding-left:22px; margin:4px 0 0; }
.order-status-timeline::before { content:''; position:absolute; left:6px; top:6px; bottom:6px; width:2px; background:#ded3df; border-radius:2px; }
.order-status-timeline .timeline-item { position:relative; padding-bottom:16px; }
.order-status-timeline .timeline-item:last-child { padding-bottom:0; }
.order-status-timeline .timeline-dot { position:absolute; left:-22px; top:3px; width:14px; height:14px; border-radius:50%; background:#c6bec7; border:3px solid #fffaf2; box-shadow:0 0 0 2px #e4dde5; }
.order-status-timeline .timeline-head { display:flex; flex-wrap:wrap; gap:4px 10px; align-items:baseline; font-size:13px; }
.order-status-timeline .timeline-body .small { margin-top:1px; }
.order-status-timeline .timeline-item.is-complete .timeline-dot,
.order-status-timeline .timeline-item.is-current .timeline-dot { background:#5e9b69; box-shadow:0 0 0 2px rgba(94,155,105,.28); }
.order-status-timeline .timeline-item.is-current .timeline-dot { box-shadow:0 0 0 3px rgba(94,155,105,.40); }
.order-status-timeline .timeline-item.is-complete .timeline-head strong,
.order-status-timeline .timeline-item.is-current .timeline-head strong { color:#201820; }
.order-status-timeline .timeline-item.is-complete .timeline-body,
.order-status-timeline .timeline-item.is-current .timeline-body { color:#526858; }
.order-status-timeline .timeline-item.is-future .timeline-head strong,
.order-status-timeline .timeline-item.is-future .timeline-body { color:#aaa1aa; }
</style>
<div class="card mt-16">
  <h2>Status Timeline</h2>
  <?php if (in_array($order['status'], ['cancelled', 'rejected'], true)): ?>
    <p class="error mb-0"><?= $order['status'] === 'cancelled' ? 'This order was cancelled.' : 'This request was declined.' ?></p>
  <?php else: ?>
    <div class="timeline order-status-timeline">
      <?php foreach ($timelineStages as $timelineIndex => $timelineStage): ?>
        <?php
          $isCurrentTimelineStage = $timelineIndex === $timelineCurrentIndex;
          $isCompletedTimelineStage = $timelineIndex < $timelineCurrentIndex;
          $isFutureTimelineStage = $timelineIndex > $timelineCurrentIndex;
          $timelineEvent = $timelineHistory[$timelineStage['key']] ?? null;
        ?>
        <div class="timeline-item <?= $isCurrentTimelineStage ? 'is-current' : ($isCompletedTimelineStage ? 'is-complete' : 'is-future') ?>">
          <span class="timeline-dot" aria-hidden="true"></span>
          <div class="timeline-head">
            <strong><?= e($timelineStage['label']) ?><?= $isCurrentTimelineStage ? ' · Current' : '' ?></strong>
            <?php if ($timelineEvent): ?><span class="small muted"><?= e(date('M j, Y g:i A', strtotime($timelineEvent['created_at']))) ?></span><?php endif; ?>
          </div>
          <div class="timeline-body">
            <div class="small"><?= e($timelineEvent['note'] ?? $timelineStage['detail']) ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<script>
(function () {
  var scrollKey = 'orderViewScroll:' + <?= json_encode((string)$id) ?>;
  var savedScroll = sessionStorage.getItem(scrollKey);
  if (savedScroll !== null) {
    sessionStorage.removeItem(scrollKey);
    window.scrollTo(0, Number(savedScroll) || 0);
  }

  window.setInterval(function () {
    if (document.visibilityState !== 'visible') return;
    if (document.querySelector('input:focus, textarea:focus, select:focus')) return;
    if (Array.from(document.forms).some(function (form) { return form.dataset.submitting === '1'; })) return;
    sessionStorage.setItem(scrollKey, String(window.scrollY));
    window.location.reload();
  }, 2000);

  document.querySelectorAll('form').forEach(function (form) {
    form.addEventListener('submit', function () { form.dataset.submitting = '1'; });
  });
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
