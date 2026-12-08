<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/utils/jwt.php';

if (JWTHandler::signingEnabled()) {
    echo "Session signing is already configured. Existing key kept.\n";
    exit;
}

$path = dirname(__DIR__) . '/config/session-signing-key.local.php';
if (getenv('CRM_TOKEN_SIGNING_KEY') !== false || file_exists($path) || is_link($path)) {
    fwrite(STDERR, "The existing signing configuration is invalid or unreadable. Check it before generating a key.\n");
    exit(1);
}

$temp = dirname($path) . '/.session-key-' . bin2hex(random_bytes(16)) . '.php';
$handle = @fopen($temp, 'x');
if ($handle === false) {
    fwrite(STDERR, "Unable to create a key file. Check the API config directory permissions.\n");
    exit(1);
}
$status = 0;
try {
    $contents = "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n";
    if (!chmod($temp, 0600) || fwrite($handle, $contents) !== strlen($contents)) {
        throw new RuntimeException('Unable to write the signing key.');
    }
    if (!@link($temp, $path) && !JWTHandler::signingEnabled()) {
        throw new RuntimeException('Unable to save the key file. Check the API config directory permissions.');
    }
    echo "Session signing is ready. Sign in again to use Admin Reports.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    fclose($handle);
    unlink($temp);
}

exit($status);
