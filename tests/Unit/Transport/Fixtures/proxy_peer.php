<?php

declare(strict_types=1);

/**
 * Loopback HTTP CONNECT proxy test peer.
 *
 * Usage: php proxy_peer.php <mode> <request-file>
 * Modes: success, success-trailing, status-407, status-403, malformed-status,
 *        malformed-header, empty-header-name, oversized-headers, eof, silent
 */

$mode        = $argv[1] ?? 'success';
$requestFile = $argv[2] ?? null;

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, sprintf("Unable to start proxy peer: [%d] %s\n", $errorCode, $errorMessage));
    exit(1);
}

$address = stream_socket_get_name($server, false);
$port    = (int) substr($address, strrpos($address, ':') + 1);
fwrite(STDOUT, $port . "\n");
fflush(STDOUT);

$client = stream_socket_accept($server, 10);
if ($client === false) {
    fwrite(STDERR, "Timed out waiting for client.\n");
    exit(1);
}

stream_set_timeout($client, 5);

$request = '';
while (!str_contains($request, "\r\n\r\n") && !feof($client)) {
    $byte = fread($client, 1);
    if ($byte === '' && feof($client)) {
        break;
    }
    $request .= $byte;
}

if ($requestFile !== null) {
    file_put_contents($requestFile, $request);
}

if ($mode === 'silent') {
    sleep(5);
    fclose($client);
    exit(0);
}

if ($mode === 'eof') {
    fclose($client);
    exit(0);
}

if ($mode === 'status-407') {
    fwrite($client, "HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic realm=\"test\"\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'status-403') {
    fwrite($client, "HTTP/1.1 403 Forbidden\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'malformed-status') {
    fwrite($client, "NOT-HTTP 200\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'malformed-header') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nBrokenHeader\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'empty-header-name') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\n: value\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'invalid-header-name') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nBad Name: value\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'whitespace-header-name') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nBad : value\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'null-header-value') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nX-Test: bad\0value\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'control-status-line') {
    fwrite($client, "HTTP/1.1 200 OK\x01\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'header-control-value') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nX-Test: bad\x01value\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'oversized-headers') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nX-Padding: " . str_repeat('x', 20_000) . "\r\n\r\n");
    fclose($client);
    exit(0);
}

if ($mode === 'status-204') {
    fwrite($client, "HTTP/1.1 204 No Content\r\n\r\n");
} else {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nProxy-Agent: test-proxy\r\n\r\n");
}

if ($mode === 'success-trailing') {
    fwrite($client, 'EXTRA');
}

stream_set_blocking($client, false);
$deadline = microtime(true) + 2.0;
while (microtime(true) < $deadline && !feof($client)) {
    $chunk = fread($client, 8192);
    if ($chunk === '' || $chunk === false) {
        usleep(10_000);
    }
}

fclose($client);
