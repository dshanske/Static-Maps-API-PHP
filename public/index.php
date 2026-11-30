<?php

/**
 * Entry point: renders a static map image for the request parameters.
 *
 * All the work happens in StaticMaps\Renderer; this file loads the
 * configuration and sends the result. See README.md for the parameters.
 * Requests under /api/ go to the query API (StaticMaps\Api) instead, and a
 * request without any parameters gets the home page.
 * (public/img.php is the deprecated old name for this file.)
 */

use StaticMaps\Access;
use StaticMaps\Api;
use StaticMaps\Config;
use StaticMaps\Deprecation;
use StaticMaps\HomePage;
use StaticMaps\Renderer;
use StaticMaps\Request;
use StaticMaps\Requirements;
use StaticMaps\Response;

require_once __DIR__ . '/../include/autoload.php';

// Requests that came in through the deprecated img.php say so on every response.
$entryHeaders = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'img.php' ? Deprecation::headers() : [];

// A PHP without curl, gd or imagick (e.g. after a PHP upgrade) would otherwise
// fail with a fatal error halfway through a map.
$missing = Requirements::missing();
if ($missing !== []) {
    error_log('Static Maps API: this PHP (' . PHP_VERSION . ', ' . PHP_SAPI . ') is missing ' . implode(', ', $missing));
    Response::error(500, 'Server configuration error')->withHeaders($entryHeaders)->send();
    exit;
}

try {
    $config = Config::load();
    $access = Access::fromConfig($config);
} catch (RuntimeException $e) {
    error_log('Static Maps API: ' . $e->getMessage());
    Response::error(500, 'Server configuration error')->withHeaders($entryHeaders)->send();
    exit;
}

foreach ($config['deprecations'] as $message) {
    error_log('Static Maps API: ' . $message);
}

$request = Request::fromGlobals((int) $config['limits']['max_body_bytes']);

// The URL path the service is installed under ('' at the site root), and the
// request path relative to it.
$base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base));
}

if (Api::handles($path)) {
    [$client, $keyHeaders, $keyError] = $access->client($request);
    $api = new Api($config, $client, $base);
    $response = $keyError !== null
        ? Response::error(403, $keyError, $keyHeaders)
        : $api->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $request)->withHeaders($keyHeaders);
} elseif ($request->error !== null) {
    // A JSON body that was too large or not a JSON object (#38).
    $response = Response::error($request->error[0], $request->error[1]);
} elseif ($request->isEmpty()) {
    // No parameters at all (someone opened the address in a browser): say what this is.
    try {
        $response = HomePage::response($config['home_page']);
    } catch (RuntimeException $e) {
        error_log('Static Maps API: ' . $e->getMessage());
        Response::error(500, 'Server configuration error')->withHeaders($entryHeaders)->send();
        exit;
    }
} else {
    $response = (new Renderer($config, $access))->render($request);
}

$ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? (string) $_SERVER['HTTP_IF_NONE_MATCH'] : null;
$response->withHeaders($entryHeaders)->conditional($ifNoneMatch)->send();
