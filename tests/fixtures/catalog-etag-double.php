<?php
/**
 * A stand-in API that answers a catalog read as the Langsys API does when it
 * can revalidate: with an `ETag` and the two flag headers, and with
 * `304 Not Modified` and no body when `If-None-Match` names that ETag.
 *
 * Records every request to $LANGSYS_WIRE5_LOG as one JSON object per line, with
 * every header it received, names lower-cased. Anything but a catalog read is
 * answered with an authorization.
 */
const CATALOG_ETAG = 'W/"0123456789abcdef0123456789abcdef"';

$headers = [];
foreach (function_exists('getallheaders') ? getallheaders() : [] as $name => $value) {
    $headers[strtolower($name)] = $value;
}

$log = getenv('LANGSYS_WIRE5_LOG');
if ($log !== false) {
    file_put_contents($log, json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'uri' => $_SERVER['REQUEST_URI'],
        'headers' => $headers,
    ]) . "\n", FILE_APPEND);
}

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/translations') {
    header('ETag: ' . CATALOG_ETAG);
    header('X-Langsys-Write-Enabled: true');
    header('X-Langsys-Discovery-Base-Locale-Only: false');
    header('Cache-Control: private, no-cache');

    if (isset($headers['if-none-match']) && $headers['if-none-match'] === CATALOG_ETAG) {
        http_response_code(304);
        return;
    }

    header('Content-Type: application/json');
    echo json_encode(['status' => true, 'write_enabled' => true, 'data' => ['UI' => ['Hello' => 'Hola']]]);
    return;
}

header('Content-Type: application/json');
echo json_encode([
    'status' => true,
    'data' => ['key_type' => 'read', 'write_enabled' => false, 'base_locale' => 'en-us'],
]);
