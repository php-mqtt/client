<?php

declare(strict_types=1);

const CRLF         = "\r\n";
const HEADER_END   = "\r\n\r\n";
const RESPONSE_101 = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n";
const ACCEPT_HEADER = 'Sec-WebSocket-Accept: ';

/**
 * Loopback WebSocket test peer used by transport unit tests.
 *
 * Usage: php web_socket_peer.php <mode> <request-file> [input-file] [output-file]
 * Modes: valid, bad-accept, missing-subprotocol, http-error, text-frame,
 *        capture-frame, send-frames
 */

$mode        = $argv[1] ?? 'valid';
$requestFile = $argv[2] ?? null;
$inputFile   = $argv[3] ?? null;
$outputFile  = $argv[4] ?? null;

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, sprintf("Unable to start server: [%d] %s\n", $errorCode, $errorMessage));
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
while (!str_contains($request, HEADER_END) && !feof($client)) {
    $byte = fread($client, 1);
    if ($byte === '' && feof($client)) {
        break;
    }
    $request .= $byte;
}

if ($requestFile !== null) {
    file_put_contents($requestFile, $request);
}

$key = '';
if (preg_match('/^Sec-WebSocket-Key:\s*(.+)$/mi', $request, $matches) === 1) {
    $key = trim($matches[1]);
}

$accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)); // NOSONAR - RFC 6455 mandates SHA-1 for Sec-WebSocket-Accept.

$validResponse = RESPONSE_101
    . ACCEPT_HEADER . $accept . CRLF
    . 'Sec-WebSocket-Protocol: mqtt' . CRLF . CRLF;

if ($mode === 'silent') {
    sleep(5);
    fclose($client);
    exit(0);
}

if ($mode === 'oversized-headers') {
    fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nX-Padding: " . str_repeat('x', 20_000) . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'missing-upgrade') {
    fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\n"
        . ACCEPT_HEADER . $accept . "\r\nSec-WebSocket-Protocol: mqtt" . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'bad-connection') {
    fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: keep-alive\r\n"
        . ACCEPT_HEADER . $accept . "\r\nSec-WebSocket-Protocol: mqtt" . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'bad-accept') {
    fwrite($client, RESPONSE_101
        . "Sec-WebSocket-Accept: invalid\r\nSec-WebSocket-Protocol: mqtt" . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'missing-subprotocol') {
    fwrite($client, RESPONSE_101
        . ACCEPT_HEADER . $accept . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'uppercase-subprotocol') {
    fwrite($client, RESPONSE_101
        . ACCEPT_HEADER . $accept . "\r\nSec-WebSocket-Protocol: MQTT" . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'extension') {
    fwrite($client, RESPONSE_101
        . ACCEPT_HEADER . $accept . "\r\nSec-WebSocket-Protocol: mqtt\r\n"
        . "Sec-WebSocket-Extensions: permessage-deflate" . HEADER_END);
    fclose($client);
    exit(0);
}

if ($mode === 'http-error') {
    fwrite($client, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0" . HEADER_END);
    fclose($client);
    exit(0);
}

fwrite($client, $validResponse);

if ($mode === 'text-frame') {
    fwrite($client, "\x81\x05hello");
    fclose($client);
    exit(0);
}

if ($mode === 'capture-frame') {
    $frame   = readClientFrame($client);
    $payload = unmaskPayload($frame['payload'], $frame['mask']);
    file_put_contents($outputFile ?? $inputFile, json_encode([
        'fin' => $frame['fin'],
        'opcode' => $frame['opcode'],
        'masked' => $frame['masked'],
        'payload_base64' => base64_encode($payload),
    ]));
    fclose($client);
    exit(0);
}

if ($mode === 'send-frames' || $mode === 'send-frames-split' || $mode === 'send-and-close') {
    if ($inputFile !== null) {
        $data = file_get_contents($inputFile);
        if ($mode === 'send-frames-split' && $data !== '') {
            $splitAt = intdiv(strlen($data), 2);
            fwrite($client, substr($data, 0, $splitAt));
            usleep(20_000);
            fwrite($client, substr($data, $splitAt));
        } else {
            fwrite($client, $data);
        }
    }

    if ($mode === 'send-and-close') {
        fclose($client);
        exit(0);
    }

    stream_set_blocking($client, false);
    $response  = '';
    $deadline  = microtime(true) + 2.0;
    while (microtime(true) < $deadline && !feof($client)) {
        $chunk = fread($client, 8192);
        if ($chunk === '' || $chunk === false) {
            usleep(10_000);
            continue;
        }
        $response .= $chunk;
    }

    if ($outputFile !== null) {
        file_put_contents($outputFile, $response);
    }
    fclose($client);
    exit(0);
}

fclose($client);
exit(0);

/**
 * Reads one masked client frame.
 *
 * @param resource $client
 *
 * @return array{fin: bool, opcode: int, masked: bool, mask: string, payload: string}
 */
function readClientFrame($client): array
{
    $header = readExact($client, 2);
    $first  = ord($header[0]);
    $second = ord($header[1]);

    $fin    = ($first & 0x80) !== 0;
    $opcode = $first & 0x0F;
    $masked = ($second & 0x80) !== 0;
    $length = $second & 0x7F;

    if ($length === 126) {
        $length = unpack('n', readExact($client, 2))[1];
    } elseif ($length === 127) {
        $length = unpack('J', readExact($client, 8))[1];
    }

    $mask    = $masked ? readExact($client, 4) : '';
    $payload = $length > 0 ? readExact($client, $length) : '';

    return [
        'fin' => $fin,
        'opcode' => $opcode,
        'masked' => $masked,
        'mask' => $mask,
        'payload' => $payload,
    ];
}

/**
 * Reads exactly the requested number of bytes.
 *
 * @param resource $client
 */
function readExact($client, int $length): string
{
    $data = '';

    while (strlen($data) < $length && !feof($client)) {
        $chunk = fread($client, $length - strlen($data));
        if ($chunk === '' || $chunk === false) {
            usleep(1_000);
            continue;
        }
        $data .= $chunk;
    }

    return $data;
}

function unmaskPayload(string $payload, string $mask): string
{
    if ($mask === '') {
        return $payload;
    }

    return $payload ^ substr(str_repeat($mask, intdiv(strlen($payload), 4) + 1), 0, strlen($payload));
}
