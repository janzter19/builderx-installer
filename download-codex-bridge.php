<?php
declare(strict_types=1);

require_once __DIR__ . '/bridge-package.php';

define('INSTALLER_ALLOWED_BASE', dirname(__DIR__));
define('INSTALLER_TEMPLATE_DIR', __DIR__ . '/builderX_phase_manager_clean');

try {
    $bridgePackage = installerBridgePackageMetadata(INSTALLER_TEMPLATE_DIR);
} catch (Throwable) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo "BuilderX Codex Bridge download is unavailable.\n";
    exit;
}

$realFile = $bridgePackage['file_path'];
$filename = $bridgePackage['file'];
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . (string) $bridgePackage['bytes']);
header('Digest: sha-256=' . base64_encode(hex2bin($bridgePackage['sha256'])));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($realFile);
