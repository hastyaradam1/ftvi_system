<?php
/**
 * Simple reverse-proxy for ftvichatbot.live to allow iframe embedding on ftvi.edu.iq
 * - Fetches the remote HTML
 * - Injects a <base> tag so relative URLs resolve to the remote origin
 * - Sends permissive headers (no X-Frame-Options / CSP frame-ancestors block)
 */

$target = 'https://ftvichatbot.live/';

// Fetch via cURL (more robust than file_get_contents)
$ch = curl_init($target);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_USERAGENT      => 'FTVI-Proxy/1.0 (+ftvi.edu.iq)',
    CURLOPT_HEADER         => false,
]);
$response = curl_exec($ch);

if ($response === false) {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Proxy error: " . curl_error($ch);
    curl_close($ch);
    exit;
}

$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

// Set safe & permissive headers for iframe use
if (!$contentType) {
    $contentType = 'text/html; charset=utf-8';
}
header_remove();
header("Content-Type: {$contentType}");
// Don’t block framing from our site
header("X-Frame-Options: ALLOWALL");
// Make sure frame-ancestors is permissive (you can restrict to your domains if you prefer)
header("Content-Security-Policy: frame-ancestors 'self' https://ftvi.edu.iq http://ftvi.edu.iq *;");
// Avoid caching if you want freshest content
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// If HTML, inject <base> to make relative URLs resolve to the original site
if (stripos($contentType, 'text/html') !== false) {
    // Insert <base> right after the opening <head>
    $response = preg_replace(
        '/<head([^>]*)>/i',
        '<head$1><base href="https://ftvichatbot.live/">',
        $response,
        1
    );
}

echo $response;
