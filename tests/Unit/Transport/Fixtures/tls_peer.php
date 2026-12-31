<?php

declare(strict_types=1);

/**
 * Loopback TLS test peer with a self-signed certificate for a fixed peer name.
 *
 * Usage: php tls_peer.php [common-name]
 */

$commonName = $argv[1] ?? 'wrong.example';

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, sprintf("Unable to start TLS peer: [%d] %s\n", $errorCode, $errorMessage));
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

$certFile   = tempnam(sys_get_temp_dir(), 'tls-cert-');
$keyFile    = tempnam(sys_get_temp_dir(), 'tls-key-');
$privateKey = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);

if ($privateKey === false || $certFile === false || $keyFile === false) {
    fwrite(STDERR, "Unable to generate TLS key.\n");
    exit(1);
}

$csr = openssl_csr_new(['commonName' => $commonName], $privateKey, ['digest_alg' => 'sha256']);
if ($csr === false) {
    fwrite(STDERR, "Unable to generate TLS CSR.\n");
    exit(1);
}

$certificate = openssl_csr_sign($csr, null, $privateKey, 1, ['digest_alg' => 'sha256'], 1234);
if ($certificate === false
    || !openssl_x509_export($certificate, $certificatePem)
    || !openssl_pkey_export($privateKey, $privateKeyPem)
) {
    fwrite(STDERR, "Unable to export TLS certificate.\n");
    exit(1);
}

file_put_contents($certFile, $certificatePem);
file_put_contents($keyFile, $privateKeyPem);

stream_set_blocking($client, true);
stream_context_set_option($client, 'ssl', 'local_cert', $certFile);
stream_context_set_option($client, 'ssl', 'local_pk', $keyFile);
stream_context_set_option($client, 'ssl', 'verify_peer', false);
stream_context_set_option($client, 'ssl', 'allow_self_signed', true);

$encrypted = @stream_socket_enable_crypto(
    $client,
    true,
    STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
);

if ($encrypted === true) {
    stream_set_timeout($client, 2);
    while (!feof($client)) {
        $chunk = @fread($client, 8192);
        if ($chunk === false) {
            break;
        }

        $metadata = stream_get_meta_data($client);
        if ($chunk === '' && ($metadata['timed_out'] ?? false)) {
            break;
        }
    }
}

@fclose($client);
@unlink($certFile);
@unlink($keyFile);
