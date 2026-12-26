<?php
require_once 'bootstrap.php';
require_once __DIR__ . '/../config/order_helpers.php';

function emslss_push_clean_str($value, int $maxLen = 0): string
{
    $str = trim((string)$value);
    if ($maxLen > 0) {
        if (function_exists('mb_substr')) {
            $str = mb_substr($str, 0, $maxLen, 'UTF-8');
        } else {
            $str = substr($str, 0, $maxLen);
        }
    }
    return $str;
}

safeExecute(function() {

    global $conn;

    // Ghi log mọi lỗi (401/405/400/422/500) để dễ tra cứu trên trang API Logs
    setApiErrorLogSource('EMS_PUSH_ERROR');

    requireApiKey();
    requireMethod('POST');

    [$data, $payload] = getJsonInput();

    validateRequired($data, [
        'ems_code',
        'post_office_name',
        'post_office_address',
        'holder_name',
        'holder_phone',
        'sender_name',
        'sender_phone',
        'sender_address',
        'receiver_name',
        'receiver_phone',
        'receiver_address',
        'weight',
        'cargo_type',
        'service_type'
    ]);

    $service_type = strtolower(trim((string)$data['service_type']));
    validateServiceType($service_type);

    $ems_code = strtoupper(trim((string)$data['ems_code']));
    if (strlen($ems_code) > 50) {
        responseError('Invalid ems_code: too long', 422);
    }

    $dup = checkDuplicateOrder($ems_code);

    if ($dup) {
        apiLog('EMS_PUSH_DUPLICATE', $payload, json_encode($dup, JSON_UNESCAPED_UNICODE));
        responseDuplicate($dup, $ems_code);
    }

    $post_office_name = emslss_push_clean_str($data['post_office_name'], 255);
    $post_office_address = emslss_push_clean_str($data['post_office_address']);
    $holder_name = emslss_push_clean_str($data['holder_name'], 100);
    $holder_phone = substr(normalizePhone($data['holder_phone']), 0, 20);
    $sender_name = emslss_push_clean_str($data['sender_name'], 255);
    $sender_phone = substr(normalizePhone($data['sender_phone']), 0, 50);
    $sender_address = emslss_push_clean_str($data['sender_address']);
    $receiver_name = emslss_push_clean_str($data['receiver_name'], 255);
    $receiver_phone = substr(normalizePhone($data['receiver_phone']), 0, 50);
    $receiver_address = emslss_push_clean_str($data['receiver_address']);
    $weight = floatval($data['weight']);
    $cargo_type = emslss_push_clean_str($data['cargo_type'], 255);

    beginTx();

    $stmt = $conn->prepare("
        INSERT INTO emslss_orders
        (
            ems_code,
            post_office_name,
            post_office_address,
            holder_name,
            holder_phone,
            sender_name,
            sender_phone,
            sender_address,
            receiver_name,
            receiver_phone,
            receiver_address,
            weight,
            cargo_type,
            service_type,
            status
        )
        VALUES
        (
            ?,?,?,?,?,?,?,?,?,?,?,?,?,?,
            'new_order'
        )
    ");

    $stmt->bind_param(
        "sssssssssssdss",
        $ems_code,
        $post_office_name,
        $post_office_address,
        $holder_name,
        $holder_phone,
        $sender_name,
        $sender_phone,
        $sender_address,
        $receiver_name,
        $receiver_phone,
        $receiver_address,
        $weight,
        $cargo_type,
        $service_type
    );

    try {
        $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) {
            rollbackTx();
            $dup = checkDuplicateOrder($ems_code);
            if ($dup) {
                apiLog('EMS_PUSH_DUPLICATE', $payload, json_encode($dup, JSON_UNESCAPED_UNICODE));
                responseDuplicate($dup, $ems_code);
            }
        }
        throw $e;
    }

    $order_id = $stmt->insert_id;

    emslss_order_save_cargo_meta($conn, $order_id, $data);

    $track = $conn->prepare("
        INSERT INTO emslss_tracking(order_id,status,note)
        VALUES(?,?,?)
    ");

    $status = 'new_order';
    $note = 'EMS pushed order';

    $track->bind_param("iss", $order_id, $status, $note);
    $track->execute();

    commitTx();

    // Trả HTTP 200 cho EMS ngay nếu server hỗ trợ finish_request (LiteSpeed/FastCGI)
    // để tránh EMS bị timeout khi OneSignal phản hồi chậm.
    $canFinishEarly = function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');

    if ($canFinishEarly) {
        $logId = apiLog(
            'EMS_PUSH',
            $payload,
            json_encode([
                'ems_code' => $ems_code,
                'push' => ['pending' => true],
            ], JSON_UNESCAPED_UNICODE)
        );

        ignore_user_abort(true);
        echo json_encode([
            'status' => 'success',
            'ems_code' => $ems_code,
        ], JSON_UNESCAPED_UNICODE);

        if (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            fastcgi_finish_request();
        }

        $pushResult = null;
        try {
            require_once __DIR__ . '/../config/onesignal.php';
            $pushResult = emslss_notify_admins_new_order($conn, $ems_code, (int)$order_id);
        } catch (Throwable $e) {
            $pushResult = ['ok' => false, 'error' => $e->getMessage()];
        }

        if ($logId > 0) {
            try {
                $updatedResp = json_encode([
                    'ems_code' => $ems_code,
                    'push' => $pushResult,
                ], JSON_UNESCAPED_UNICODE);
                $upd = $conn->prepare('UPDATE emslss_api_logs SET response = ? WHERE id = ?');
                $upd->bind_param('si', $updatedResp, $logId);
                $upd->execute();
            } catch (Throwable $ignored) {
            }
        }

        exit;
    }

    // Fallback: Push OneSignal tới admin (không làm fail API nếu push lỗi)
    $pushResult = null;
    try {
        require_once __DIR__ . '/../config/onesignal.php';
        $pushResult = emslss_notify_admins_new_order($conn, $ems_code, (int)$order_id);
    } catch (Throwable $e) {
        $pushResult = ['ok' => false, 'error' => $e->getMessage()];
    }

    apiLog(
        'EMS_PUSH',
        $payload,
        json_encode([
            'ems_code' => $ems_code,
            'push' => $pushResult,
        ], JSON_UNESCAPED_UNICODE)
    );

    responseSuccess([
        'ems_code' => $ems_code
    ]);
});
?>