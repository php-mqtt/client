<?php

declare(strict_types=1);

const PROXY_HEADER_END         = "\r\n\r\n";
const PROXY_PADDING_RESPONSE   = "HTTP/1.1 200 Connection Established\r\nX-Padding: ";
const PROXY_CONNECTED_RESPONSE = "HTTP/1.1 200 Connection Established\r\n\r\n";

/**
 * Loopback HTTP CONNECT proxy test peer.
 *
 * Usage: php proxy_peer.php <mode> <request-file>
 * Modes: success, success-trailing, coalesced-response-trailing, fragmented-response,
 *        exact-max-headers, oversized-headers-by-one, eof-after-headers, delayed-read,
 *        proxy-tls-wrong-host, websocket-proxy-invalid, websocket-proxy-valid, status-204,
 *        status-407, status-403, malformed-status, malformed-header, empty-header-name, invalid-header-name,
 *        whitespace-header-name, null-header-value, control-status-line, header-control-value,
 *        oversized-headers, eof, silent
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

if ($mode === 'delayed-read') {
    usleep(150_000);
}

$request = '';
while (!str_contains($request, PROXY_HEADER_END) && !feof($client)) {
    $chunk = fread($client, 8192);
    if ($chunk === false) {
        break;
    }

    if ($chunk === '') {
        if (feof($client)) {
            break;
        }

        usleep(1_000);
        continue;
    }

    $request .= $chunk;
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

if ($mode === 'eof-after-headers') {
    fwrite($client, PROXY_CONNECTED_RESPONSE);
    fclose($client);
    exit(0);
}

if ($mode === 'oversized-headers-by-one') {
    $suffix   = PROXY_HEADER_END;
    $response = PROXY_PADDING_RESPONSE . str_repeat('x', 16_385 - strlen(PROXY_PADDING_RESPONSE) - strlen($suffix)) . $suffix;
    fwrite($client, $response);
    fclose($client);
    exit(0);
}

if (str_starts_with($mode, 'websocket-proxy-')) {
    fwrite($client, PROXY_CONNECTED_RESPONSE);

    $upgradeRequest = '';
    while (!str_contains($upgradeRequest, PROXY_HEADER_END) && !feof($client)) {
        $chunk = fread($client, 8192);
        if ($chunk === false || $chunk === '') {
            if (feof($client)) {
                break;
            }

            usleep(1_000);
            continue;
        }

        $upgradeRequest .= $chunk;
    }

    if ($mode === 'websocket-proxy-invalid') {
        fwrite($client, "HTTP/1.1 400 Bad Request\r\n\r\n");
        fclose($client);
        exit(0);
    }

    if (preg_match('/^Sec-WebSocket-Key:\s*(.+)$/mi', $upgradeRequest, $matches) !== 1) {
        fwrite($client, "HTTP/1.1 400 Bad Request\r\n\r\n");
        fclose($client);
        exit(0);
    }

    $accept = base64_encode(sha1(trim($matches[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)); // NOSONAR - RFC 6455 requires SHA-1.
    fwrite(
        $client,
        "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\nSec-WebSocket-Protocol: mqtt\r\n\r\n"
    );

    stream_set_blocking($client, false);
    $deadline = microtime(true) + 2.0;
    while (microtime(true) < $deadline && !feof($client)) {
        $chunk = fread($client, 8192);
        if ($chunk === '' || $chunk === false) {
            usleep(10_000);
        }
    }

    fclose($client);
    exit(0);
}

if ($mode === 'proxy-tls-wrong-host') {
    $certFile   = tempnam(sys_get_temp_dir(), 'proxy-cert-');
    $keyFile    = tempnam(sys_get_temp_dir(), 'proxy-key-');
    $privateKey = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($privateKey === false || $certFile === false || $keyFile === false) {
        fwrite(STDERR, "Unable to generate proxy TLS key.\n");
        exit(1);
    }

    $csr = openssl_csr_new(['commonName' => 'wrong.example'], $privateKey, ['digest_alg' => 'sha256']);
    if ($csr === false) {
        fwrite(STDERR, "Unable to generate proxy TLS CSR.\n");
        exit(1);
    }

    $certificate = openssl_csr_sign($csr, null, $privateKey, 1, ['digest_alg' => 'sha256'], 1234);
    if ($certificate === false
        || !openssl_x509_export($certificate, $certificatePem)
        || !openssl_pkey_export($privateKey, $privateKeyPem)
    ) {
        fwrite(STDERR, "Unable to export proxy TLS certificate.\n");
        exit(1);
    }

    file_put_contents($certFile, $certificatePem);
    file_put_contents($keyFile, $privateKeyPem);

    fwrite($client, PROXY_CONNECTED_RESPONSE);
    stream_set_blocking($client, true);
    stream_context_set_option($client, 'ssl', 'local_cert', $certFile);
    stream_context_set_option($client, 'ssl', 'local_pk', $keyFile);
    stream_context_set_option($client, 'ssl', 'verify_peer', false);
    stream_context_set_option($client, 'ssl', 'allow_self_signed', true);
    @stream_socket_enable_crypto(
        $client,
        true,
        STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
    );

    @fclose($client);
    @unlink($certFile);
    @unlink($keyFile);
    exit(0);
}

if ($mode === 'status-204') {
    fwrite($client, "HTTP/1.1 204 No Content\r\n\r\n");
} elseif ($mode === 'exact-max-headers') {
    $suffix   = PROXY_HEADER_END;
    $response = PROXY_PADDING_RESPONSE . str_repeat('x', 16_384 - strlen(PROXY_PADDING_RESPONSE) - strlen($suffix)) . $suffix;
    fwrite($client, $response);
} elseif ($mode === 'coalesced-response-trailing') {
    fwrite($client, "HTTP/1.1 200 Connection Established\r\nProxy-Agent: test-proxy\r\n\r\nEXTRA");
} elseif ($mode === 'fragmented-response') {
    fwrite($client, "HTTP/1.1 200 ");
    usleep(20_000);
    fwrite($client, "Connection Established\r\nProxy-Agent: ");
    usleep(20_000);
    fwrite($client, "test-proxy\r\n");
    usleep(20_000);
    fwrite($client, "\r\n");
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
