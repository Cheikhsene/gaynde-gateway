<?php
/**
 * Gaynde Gateway - API Entry Point
 *
 * Route all requests through this file:
 *   php -S localhost:8888 public/index.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Gaynde\Config;
use Gaynde\Gateway;
use Gaynde\Http\Response;

// Load config
$envPath = __DIR__ . '/../.env';
if (file_exists($envPath)) {
    Config::load($envPath);
}

// CORS headers
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Gaynde-Signature');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Serve static files in dev mode
if (php_sapi_name() === 'cli-server') {
    $path = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($path) && $path !== __FILE__) {
        return false;
    }
}

try {
    $gateway = new Gateway();
    $gateway->handle();
} catch (\Throwable $e) {
    $debug = Config::isDebug();
    Response::error(
        $debug ? $e->getMessage() : 'Internal server error',
        500
    );
}
