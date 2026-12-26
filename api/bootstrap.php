<?php

require_once __DIR__ . '/../config/db.php';
$_system = require __DIR__ . '/../config/system.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
|--------------------------------------------------------------------------
| GLOBAL HEADERS
|--------------------------------------------------------------------------
*/

if (!defined('EMSLSS_SKIP_JSON_HEADER')) {
    header('Content-Type: application/json; charset=utf-8');
}

/*
|--------------------------------------------------------------------------
| SECURITY
|--------------------------------------------------------------------------
*/

$_emslssErrorLogSource = null;

function setApiErrorLogSource(?string $source): void
{
    global $_emslssErrorLogSource;
    $_emslssErrorLogSource = $source;
}

function getRawRequestBody(): string
{
    static $cached = null;
    if ($cached === null) {
        $raw = file_get_contents('php://input');
        $cached = is_string($raw) ? $raw : '';
    }
    return $cached;
}

function getRequestApiKey(): string
{
    if (isset($_SERVER['HTTP_X_API_KEY']) && $_SERVER['HTTP_X_API_KEY'] !== '') {
        return (string) $_SERVER['HTTP_X_API_KEY'];
    }
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strtolower((string) $name) === 'x-api-key') {
                    return (string) $value;
                }
            }
        }
    }
    return '';
}

function requireApiKey()
{
    global $_system;
    $apiKey = getRequestApiKey();
    $expectedApiKey = $_system['security']['api_key'] ?? '';

    if ($expectedApiKey === '' || $apiKey !== $expectedApiKey) {
        responseError('Unauthorized', 401);
    }
}

/*
|--------------------------------------------------------------------------
| METHOD CHECK
|--------------------------------------------------------------------------
*/

function requireMethod($method = 'POST')
{
    if ($_SERVER['REQUEST_METHOD'] !== strtoupper($method)) {
        responseError('Method not allowed', 405);
    }
}

/*
|--------------------------------------------------------------------------
| JSON PARSER
|--------------------------------------------------------------------------
*/

function getJsonInput()
{
    $payload = getRawRequestBody();

    if ($payload === '' || trim($payload) === '') {
        responseError('Empty payload', 400);
    }

    $cleanPayload = preg_replace('/^\xEF\xBB\xBF/', '', $payload);
    $data = json_decode($cleanPayload, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        responseError('Invalid JSON: ' . json_last_error_msg(), 400);
    }

    if (!is_array($data)) {
        responseError('Invalid JSON object', 400);
    }

    return [$data, $payload];
}

/*
|--------------------------------------------------------------------------
| VALIDATOR
|--------------------------------------------------------------------------
*/

function validateRequired($data, $fields = [])
{
    if (!is_array($data)) {
        responseError('Invalid payload', 400);
    }
    foreach ($fields as $field) {
        if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string)$data[$field]) === '') {
            responseError("Missing field: $field", 422);
        }
    }
}

/*
|--------------------------------------------------------------------------
| PHONE NORMALIZER
|--------------------------------------------------------------------------
*/

function normalizePhone($phone)
{
    return preg_replace('/[^0-9]/', '', (string)$phone);
}

/*
|--------------------------------------------------------------------------
| SERVICE VALIDATOR
|--------------------------------------------------------------------------
*/

function validateServiceType($service)
{
    $allowed = [
        'door_to_door',
        'door_to_hub',
        'hub_to_door'
    ];

    $normalized = strtolower(trim((string)$service));

    if (!in_array($normalized, $allowed, true)) {
        responseError('Invalid service_type', 422);
    }
}

/*
|--------------------------------------------------------------------------
| DUPLICATE CHECK
|--------------------------------------------------------------------------
*/

function checkDuplicateOrder($ems_code)
{
    global $conn;

    $stmt = $conn->prepare("
        SELECT id,status
        FROM emslss_orders
        WHERE ems_code=?
        LIMIT 1
    ");

    $stmt->bind_param("s", $ems_code);
    $stmt->execute();

    return $stmt->get_result()->fetch_assoc();
}

/*
|--------------------------------------------------------------------------
| LOGGER
|--------------------------------------------------------------------------
*/

function apiLog($source, $payload, $response)
{
    global $conn;

    $payloadStr = (string)$payload;
    if (strlen($payloadStr) > 60000) {
        $payloadStr = substr($payloadStr, 0, 60000) . '...[truncated]';
    }
    $responseStr = (string)$response;
    if (strlen($responseStr) > 60000) {
        $responseStr = substr($responseStr, 0, 60000) . '...[truncated]';
    }

    $stmt = $conn->prepare("
        INSERT INTO emslss_api_logs(source,payload,response)
        VALUES(?,?,?)
    ");

    $stmt->bind_param("sss", $source, $payloadStr, $responseStr);
    $stmt->execute();

    return (int)$stmt->insert_id;
}

function logApiErrorIfConfigured(string $message, int $code, ?string $sourceOverride = null, array $extra = []): void
{
    global $_emslssErrorLogSource;
    $source = $sourceOverride ?? $_emslssErrorLogSource;
    if ($source === null || $source === '') {
        return;
    }

    try {
        $rawPayload = getRawRequestBody();
        if (trim($rawPayload) === '') {
            $rawPayload = json_encode([
                '_empty_body' => true,
                'method' => $_SERVER['REQUEST_METHOD'] ?? '',
                'uri' => $_SERVER['REQUEST_URI'] ?? '',
                'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
            ], JSON_UNESCAPED_UNICODE);
        }

        $apiKey = getRequestApiKey();
        $respData = array_merge([
            'http_code' => $code,
            'status' => 'error',
            'message' => $message,
            'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
            'has_api_key' => $apiKey !== '',
            'remote_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ], $extra);

        apiLog(
            $source,
            $rawPayload,
            json_encode($respData, JSON_UNESCAPED_UNICODE)
        );
    } catch (Throwable $ignored) {
        // Không để lỗi ghi log che mất response lỗi gốc
    }
}

/*
|--------------------------------------------------------------------------
| TRANSACTION HELPERS
|--------------------------------------------------------------------------
*/

function beginTx()
{
    global $conn;
    $conn->begin_transaction();
}

function commitTx()
{
    global $conn;
    $conn->commit();
}

function rollbackTx()
{
    global $conn;
    $conn->rollback();
}

/*
|--------------------------------------------------------------------------
| STANDARD RESPONSE
|--------------------------------------------------------------------------
*/

function responseSuccess($data = [])
{
    echo json_encode(array_merge([
        'status' => 'success'
    ], $data), JSON_UNESCAPED_UNICODE);

    exit;
}

function responseDuplicate($order,$ems_code)
{
    echo json_encode([
        'status' => 'duplicate',
        'ems_code' => $ems_code,
        'current_status' => $order['status']
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

function responseError($message, $code = 400, $logError = true)
{
    if ($logError) {
        logApiErrorIfConfigured((string)$message, (int)$code);
    }

    http_response_code($code);

    echo json_encode([
        'status' => 'error',
        'message' => $message
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

/*
|--------------------------------------------------------------------------
| SAFE EXECUTION WRAPPER
|--------------------------------------------------------------------------
*/

function safeExecute($callback)
{
    global $_emslssErrorLogSource;

    try {
        $callback();
    } catch (Throwable $e) {
        try {
            rollbackTx();
        } catch (Throwable $ignored) {
        }

        $msg = $e->getMessage();
        $errorSource = ($_emslssErrorLogSource !== null && $_emslssErrorLogSource !== '')
            ? $_emslssErrorLogSource
            : 'SYSTEM_ERROR';

        logApiErrorIfConfigured($msg, 500, $errorSource, [
            'error_type' => get_class($e),
            'error_code' => $e->getCode(),
        ]);

        responseError($msg, 500, false);
    }
}