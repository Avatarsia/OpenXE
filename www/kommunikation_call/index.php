<?php

declare(strict_types=1);

use Xentral\Modules\Kommunikation\Access;
use Xentral\Modules\Kommunikation\CallRequest;
use Xentral\Modules\Kommunikation\Calls;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
http_response_code(403);
if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)
    || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || ($_SERVER['QUERY_STRING'] ?? '') !== '' || !empty($_SERVER['HTTP_COOKIE']) || $_COOKIE || $_POST
    || !preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD', $_SERVER['CONTENT_TYPE'] ?? '')
    || !isset($_SERVER['HTTP_X_CALL_DEVICE'], $_SERVER['HTTP_X_CALL_SIGNATURE'])) {
    exit;
}

ob_start();
try {
    // Standard database only. Never bootstrap an interactive OpenXE session here.
    define('MULTIDB', null);
    $registry = require dirname(__DIR__, 2) . '/classes/bootstrap.php';
    $body = file_get_contents('php://input', false, null, 0, CallRequest::MAX_BYTES + 1);
    $db = $registry->get('Database');
    $calls = new Calls($db, new Access($db, null));
    $calls->receive($_SERVER['HTTP_X_CALL_DEVICE'], $_SERVER['HTTP_X_CALL_SIGNATURE'], $body);
    http_response_code(204);
} catch (DomainException) {
    http_response_code(403);
} catch (Throwable $e) {
    error_log('OpenXE Anrufannahme: ' . get_class($e) . ' (' . $e->getCode() . ')');
    http_response_code(503);
} finally {
    ob_end_clean();
}
