<?php
declare(strict_types=1);

require_once __DIR__ . '/bridge-package.php';

function installerDiagnosticId(): string
{
    try {
        return 'BX-' . strtoupper(bin2hex(random_bytes(5)));
    } catch (Throwable) {
        return 'BX-' . strtoupper(substr(sha1((string) microtime(true)), 0, 10));
    }
}

function installerDiagnosticText(string $message): string
{
    $message = preg_replace(
        '/((?:password|pass|secret|token|api[_-]?key)\s*[=:]\s*)[^\s,;]+/i',
        '$1[redacted]',
        $message
    );

    return is_string($message) ? $message : 'Unknown installer error.';
}

function installerStartsWith(string $value, string $prefix): bool
{
    return $prefix === '' || substr($value, 0, strlen($prefix)) === $prefix;
}

function installerContains(string $value, string $needle): bool
{
    return $needle === '' || strpos($value, $needle) !== false;
}

function installerRequireLocalRequest(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
        return;
    }

    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo "BuilderX Installer is available only from the local machine.\n";
    exit;
}

function installerFatalResponse(string $title, string $detail = '', ?array $error = null): void
{
    $diagnosticId = installerDiagnosticId();
    $safeTitle = installerDiagnosticText($title);
    $safeDetail = installerDiagnosticText($detail);
    $location = '';

    if (is_array($error)) {
        $file = isset($error['file']) ? basename((string) $error['file']) : '';
        $line = isset($error['line']) ? (int) $error['line'] : 0;
        if ($file !== '' && $line > 0) {
            $location = $file . ':' . $line;
        }
    }

    $logMessage = '[BuilderX installer ' . $diagnosticId . '] ' . $safeTitle;
    if ($safeDetail !== '') {
        $logMessage .= ': ' . $safeDetail;
    }
    if ($location !== '') {
        $logMessage .= ' (' . $location . ')';
    }
    error_log($logMessage);

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
    }

    $titleHtml = htmlspecialchars($safeTitle, ENT_QUOTES, 'UTF-8');
    $detailHtml = $safeDetail !== ''
        ? '<p><strong>Details:</strong> ' . htmlspecialchars($safeDetail, ENT_QUOTES, 'UTF-8') . '</p>'
        : '';
    $locationHtml = $location !== ''
        ? '<p><strong>Location:</strong> <code>' . htmlspecialchars($location, ENT_QUOTES, 'UTF-8') . '</code></p>'
        : '';

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BuilderX Installer Error</title>'
        . '<style>body{margin:0;padding:32px;background:#f5f7fb;color:#172033;font:16px/1.5 Arial,sans-serif}.card{max-width:760px;margin:auto;padding:28px;background:#fff;border:1px solid #fecdd3;border-radius:10px;box-shadow:0 8px 24px rgba(15,23,42,.08)}h1{margin:0 0 12px;color:#991b1b;font-size:24px}p{margin:10px 0}code{padding:2px 6px;background:#f1f5f9;border-radius:4px;word-break:break-word}.hint{margin-top:20px;padding:14px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px}</style></head><body><main class="card"><h1>'
        . $titleHtml . '</h1>' . $detailHtml . $locationHtml
        . '<p><strong>Diagnostic ID:</strong> <code>' . htmlspecialchars($diagnosticId, ENT_QUOTES, 'UTF-8') . '</code></p>'
        . '<div class="hint">Check the PHP/Apache error log for this Diagnostic ID. Do not delete the installer configuration until the issue is resolved.</div>'
        . '</main></body></html>';
    exit;
}

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!is_array($error) || !in_array((int) ($error['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }

    installerFatalResponse(
        'The installer stopped before it could display its normal error panel.',
        (string) ($error['message'] ?? 'A fatal PHP error occurred.'),
        $error
    );
});

installerRequireLocalRequest();

set_exception_handler(static function (Throwable $exception): void {
    installerFatalResponse('The installer could not start.', $exception->getMessage(), [
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
    ]);
});

if (PHP_VERSION_ID < 80100) {
    installerFatalResponse('Unsupported PHP version.', 'BuilderX requires PHP 8.1 or newer. This server is running PHP ' . PHP_VERSION . '.');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $isSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

define('INSTALLER_ALLOWED_BASE', dirname(__DIR__));
define('INSTALLER_TEMPLATE_DIR', __DIR__ . '/builderX_phase_manager_clean');

$missingExtensions = [];
foreach (['mysqli', 'openssl', 'json', 'session'] as $requiredExtension) {
    if (!extension_loaded($requiredExtension)) {
        $missingExtensions[] = $requiredExtension;
    }
}
if ($missingExtensions !== []) {
    installerFatalResponse('Required PHP extensions are missing.', 'Enable these extensions and restart Apache/PHP: ' . implode(', ', $missingExtensions) . '.');
}
if (!is_dir(INSTALLER_TEMPLATE_DIR) || !is_readable(INSTALLER_TEMPLATE_DIR)) {
    installerFatalResponse('The clean template is missing or unreadable.', 'Expected folder: ' . INSTALLER_TEMPLATE_DIR . '. Place builderX_phase_manager_clean inside _installer and ensure the web-server user can read it.');
}

function installerConfig(): array
{
    $config = [
        'db_host' => 'localhost',
        'db_port' => 3306,
        'db_grant_host' => 'localhost',
        'db_admin_user' => '',
        'db_admin_pass' => '',
    ];
    $localPath = __DIR__ . '/config.local.php';
    $local = [];
    if (is_file($localPath)) {
        if (!is_readable($localPath)) {
            throw new RuntimeException('The installer configuration exists but is not readable by PHP. Fix the file owner/permissions for the web-server user, or recreate it from config.example.php.');
        }
        $local = require $localPath;
        if (!is_array($local)) {
            throw new RuntimeException('The installer configuration must return a PHP array. Recreate config.local.php from config.example.php.');
        }
    }
    if (is_array($local)) {
        $config = array_merge($config, $local);
    }

    $envMap = [
        'INSTALLER_DB_HOST' => 'db_host',
        'INSTALLER_DB_PORT' => 'db_port',
        'INSTALLER_DB_GRANT_HOST' => 'db_grant_host',
        'INSTALLER_DB_ADMIN_USER' => 'db_admin_user',
        'INSTALLER_DB_ADMIN_PASS' => 'db_admin_pass',
        'INSTALLER_SOURCE_PROJECT' => 'source_project',
    ];
    foreach ($envMap as $envName => $configKey) {
        $value = getenv($envName);
        if (is_string($value) && trim($value) !== '') {
            $config[$configKey] = $configKey === 'db_port' ? (int) $value : trim($value);
        }
    }

    return $config;
}

$installerConfig = installerConfig();
define('INSTALLER_DB_HOST', (string) $installerConfig['db_host']);
define('INSTALLER_DB_PORT', (int) $installerConfig['db_port']);
define('INSTALLER_DB_ADMIN_USER', (string) ($installerConfig['db_admin_user'] ?? ''));
define('INSTALLER_DB_ADMIN_PASS', (string) ($installerConfig['db_admin_pass'] ?? ''));
define('INSTALLER_DB_GRANT_HOST', (string) $installerConfig['db_grant_host']);
define('INSTALLER_ADMIN_PASSWORD_MIN_LENGTH', 10);
define(
    'INSTALLER_SOURCE_PROJECT',
    (string) ($installerConfig['source_project'] ?? (rtrim(INSTALLER_ALLOWED_BASE, '/') . '/developer'))
);

if (empty($_SESSION['builderx_installer_csrf'])) {
    $_SESSION['builderx_installer_csrf'] = bin2hex(random_bytes(24));
}

function installerH(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function postValue(string $key, string $default = ''): string
{
    return trim((string) ($_POST[$key] ?? $default));
}

function postChecked(string $key): bool
{
    return isset($_POST[$key]) && (string) $_POST[$key] !== '';
}

function installerRedirect(): void
{
    $requestPath = (string) ($_SERVER['REQUEST_URI'] ?? '/_installer/');
    $requestPath = strtok($requestPath, '?') ?: '/_installer/';
    header('Location: ' . $requestPath, true, 303);
    exit;
}

function installerDefaultProjectPath(): string
{
    return rtrim(INSTALLER_ALLOWED_BASE, '/') . '/my_builderx_project';
}

function targetPathFromFolderName(string $folderName): string
{
    $folderName = trim($folderName);
    validateName('Target folder name', $folderName, '/^[A-Za-z0-9_]+$/', 120);

    return rtrim(INSTALLER_ALLOWED_BASE, '/') . '/' . $folderName;
}

function generatedDatabaseUsername(string $databaseName): string
{
    $base = preg_replace('/[^A-Za-z0-9_]/', '_', strtolower($databaseName)) ?: 'builderx';
    $base = trim($base, '_');
    if ($base === '') {
        $base = 'builderx';
    }

    $suffix = bin2hex(random_bytes(3));
    $maxBaseLength = max(1, 32 - strlen('bx__') - strlen($suffix));

    return 'bx_' . substr($base, 0, $maxBaseLength) . '_' . $suffix;
}

function generatedDatabasePassword(): string
{
    return bin2hex(random_bytes(18));
}

function validateName(string $label, string $value, string $pattern, int $maxLength): void
{
    if ($value === '' || strlen($value) > $maxLength || !preg_match($pattern, $value)) {
        throw new RuntimeException($label . ' is invalid.');
    }
}

function validateEmailValue(string $label, string $value, int $maxLength): void
{
    $isLocalhostEmail = (bool) preg_match('/^[A-Za-z0-9._%+\-]+@localhost$/', $value);
    if ($value === '' || strlen($value) > $maxLength || (!$isLocalhostEmail && filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
        throw new RuntimeException($label . ' is invalid.');
    }
}

function installerGit(string $sourcePath, array $arguments): string
{
    $safeDirectory = realpath($sourcePath) ?: $sourcePath;
    $command = 'git -c ' . escapeshellarg('safe.directory=' . $safeDirectory) . ' -C ' . escapeshellarg($sourcePath);
    foreach ($arguments as $argument) {
        $command .= ' ' . escapeshellarg((string) $argument);
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Git could not be started for the configured source project.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        $detail = trim((string) $stderr);
        throw new RuntimeException('Git source validation failed' . ($detail !== '' ? ': ' . installerDiagnosticText($detail) : '.'));
    }

    return trim((string) $stdout);
}

function normalizeTargetPath(string $targetPath): string
{
    $targetPath = rtrim(str_replace('\\', '/', trim($targetPath)), '/');
    if ($targetPath === '' || $targetPath[0] !== '/') {
        throw new RuntimeException('Target path must be an absolute path.');
    }

    $baseReal = realpath(INSTALLER_ALLOWED_BASE);
    if ($baseReal === false) {
        throw new RuntimeException('Allowed base path does not exist: ' . INSTALLER_ALLOWED_BASE);
    }

    $parent = dirname($targetPath);
    $parentReal = realpath($parent);
    if ($parentReal === false || !is_dir($parentReal)) {
        throw new RuntimeException('Target parent folder does not exist: ' . $parent);
    }

    if (!installerStartsWith($parentReal, $baseReal)) {
        throw new RuntimeException('Target path must stay inside ' . INSTALLER_ALLOWED_BASE . '.');
    }

    if (!is_writable($parentReal)) {
        throw new RuntimeException('Target parent folder is not writable: ' . $parent);
    }

    $folderName = basename($targetPath);
    validateName('Target folder name', $folderName, '/^[A-Za-z0-9_]+$/', 120);

    if (file_exists($targetPath)) {
        throw new RuntimeException('Target folder already exists. Aborting before database or copy work.');
    }

    return $targetPath;
}

function quoteMysqlIdentifier(string $identifier): string
{
    validateName('Database identifier', $identifier, '/^[A-Za-z0-9_]+$/', 64);
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function connectMysqlAdmin(string $host, int $port, string $user, string $password): mysqli
{
    if (!extension_loaded('mysqli')) {
        throw new RuntimeException('PHP mysqli extension is required.');
    }
    if ($user === '' || $password === '') {
        throw new RuntimeException('Installer database administrator credentials are unavailable.');
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($host, $user, $password, '', $port);
    $db->set_charset('utf8mb4');

    return $db;
}

function installerCommandAvailable(string $command): bool
{
    if (!preg_match('/^[A-Za-z0-9._+-]+$/', $command)) {
        return false;
    }
    foreach (explode(PATH_SEPARATOR, (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin')) as $directory) {
        if ($directory !== '' && is_file(rtrim($directory, '/') . '/' . $command) && is_executable(rtrim($directory, '/') . '/' . $command)) {
            return true;
        }
    }
    return false;
}

function installerPreflightChecks(): array
{
    $checks = [];
    $addCheck = static function (string $label, bool $ok, string $detail) use (&$checks): void {
        $checks[] = [
            'label' => $label,
            'ok' => $ok,
            'detail' => $detail,
        ];
    };

    $missingExtensions = [];
    foreach (['mysqli', 'openssl', 'json', 'session'] as $extension) {
        if (!extension_loaded($extension)) {
            $missingExtensions[] = $extension;
        }
    }
    $addCheck(
        'PHP runtime',
        PHP_VERSION_ID >= 80100 && $missingExtensions === [],
        $missingExtensions === []
            ? 'PHP ' . PHP_VERSION . ' and required extensions are available.'
            : 'Missing: ' . implode(', ', $missingExtensions) . '.'
    );

    $requiredCommands = ['bash', 'curl', 'php'];
    $missingCommands = array_values(array_filter(
        $requiredCommands,
        static fn (string $command): bool => !installerCommandAvailable($command)
    ));
    $addCheck(
        'Installation tools',
        $missingCommands === [],
        $missingCommands === []
            ? 'curl, Bash, and PHP CLI are available.'
            : 'Missing commands: ' . implode(', ', $missingCommands) . '.'
    );

    $installerFolderReady = is_dir(__DIR__) && is_readable(__DIR__) && is_executable(__DIR__);
    $addCheck(
        'Installer folder permissions',
        $installerFolderReady,
        $installerFolderReady ? 'Readable and traversable by PHP.' : 'The installer folder is not readable or traversable by PHP.'
    );

    $targetBaseWritable = is_dir(INSTALLER_ALLOWED_BASE)
        && is_readable(INSTALLER_ALLOWED_BASE)
        && is_executable(INSTALLER_ALLOWED_BASE)
        && is_writable(INSTALLER_ALLOWED_BASE);
    $targetBaseReady = $targetBaseWritable;
    $addCheck(
        'Project target folder permissions',
        $targetBaseReady,
        $targetBaseReady
            ? 'The public project root is readable, traversable, and writable by PHP.'
            : 'The public project root must be readable, traversable, and writable by PHP: ' . INSTALLER_ALLOWED_BASE . '.'
    );

    try {
        $publishedRelease = validatePublishedInstallerRelease();
        $sourceInfo = $publishedRelease['source'];
        $addCheck(
            'Published release identity',
            true,
            'The active template is bound to verified published release ' . substr((string) $sourceInfo['revision'], 0, 12) . '.'
        );
    } catch (Throwable $error) {
        $addCheck('Published release identity', false, installerDiagnosticText($error->getMessage()));
    }

    try {
        validateCleanTemplateReady();
        $addCheck('Clean template', true, 'Template files, frontend build, isolation, and Bridge package evidence are ready.');
    } catch (Throwable $error) {
        $addCheck('Clean template', false, installerDiagnosticText($error->getMessage()));
    }

    $mysqlReady = false;
    if (extension_loaded('mysqli')) {
        try {
            $admin = connectMysqlAdmin(INSTALLER_DB_HOST, INSTALLER_DB_PORT, INSTALLER_DB_ADMIN_USER, INSTALLER_DB_ADMIN_PASS);
            $currentUserResult = $admin->query('SELECT CURRENT_USER() AS authenticated_account');
            $currentUserRow = $currentUserResult ? $currentUserResult->fetch_assoc() : null;
            $currentUser = (string) ($currentUserRow['authenticated_account'] ?? '');
            if ($currentUserResult instanceof mysqli_result) {
                $currentUserResult->free();
            }

            $grantsResult = $admin->query('SHOW GRANTS FOR CURRENT_USER()');
            $grantText = '';
            while ($grantRow = $grantsResult->fetch_row()) {
                $grantText .= ' ' . (string) ($grantRow[0] ?? '');
            }
            $grantsResult->free();
            $admin->close();

            $hasAdministratorGrant = stripos($grantText, 'ALL PRIVILEGES') !== false
                || (stripos($grantText, 'CREATE USER') !== false && stripos($grantText, 'GRANT OPTION') !== false);
            $mysqlReady = $hasAdministratorGrant;
            $addCheck(
                'MySQL administrator account',
                $mysqlReady,
                $mysqlReady
                    ? 'Connected with the required administrator grants.'
                    : 'Connected, but the account is not the expected root administrator or lacks required grants.'
            );
        } catch (Throwable) {
            $addCheck(
                'MySQL administrator account',
                false,
                'Could not connect with the configured administrator account. Verify that MySQL is running and the account is valid.'
            );
        }
    } else {
        $addCheck('MySQL administrator account', false, 'The mysqli extension is required for the administrator account check.');
    }

    $ready = true;
    foreach ($checks as $check) {
        if (!$check['ok']) {
            $ready = false;
            break;
        }
    }

    return [
        'ok' => $ready,
        'checks' => $checks,
    ];
}

function installerCaptureMaintenanceCheck(string $label, callable $validator): array
{
    try {
        $result = $validator();
        if (!is_array($result)) {
            $result = [];
        }
        $result['maintenance_ok'] = true;
        $result['maintenance_label'] = $label;
        return $result;
    } catch (Throwable $error) {
        return [
            'maintenance_ok' => false,
            'maintenance_label' => $label,
            'maintenance_warning' => installerDiagnosticText($error->getMessage()),
        ];
    }
}

function mysqlScalar(mysqli $db, string $sql, string $value): string
{
    $statement = $db->prepare($sql);
    $statement->bind_param('s', $value);
    $statement->execute();
    $result = $statement->get_result();
    $row = $result ? $result->fetch_row() : null;
    $statement->close();

    return (string) ($row[0] ?? '');
}

function mysqlAccountExists(mysqli $db, string $user, string $host): bool
{
    $statement = $db->prepare('SELECT COUNT(*) FROM mysql.user WHERE User = ? AND Host = ?');
    $statement->bind_param('ss', $user, $host);
    $statement->execute();
    $result = $statement->get_result();
    $row = $result ? $result->fetch_row() : null;
    $statement->close();

    return (int) ($row[0] ?? 0) > 0;
}

function grantProjectDatabasePrivileges(mysqli $admin, string $dbName, string $dbUser, string $dbHost): void
{
    $escapedUser = $admin->real_escape_string($dbUser);
    $escapedHost = $admin->real_escape_string($dbHost);

    $admin->query('GRANT ALL PRIVILEGES ON ' . quoteMysqlIdentifier($dbName) . ".* TO '{$escapedUser}'@'{$escapedHost}'");
    $admin->query('FLUSH PRIVILEGES');
}

function createProjectDatabase(array $input): bool
{
    $dbName = $input['db_name'];
    $dbUser = $input['db_user'];
    validateName('Database name', $dbName, '/^[A-Za-z0-9_]+$/', 64);
    validateName('Database username', $dbUser, '/^[A-Za-z0-9_]+$/', 64);

    $admin = connectMysqlAdmin(INSTALLER_DB_HOST, INSTALLER_DB_PORT, INSTALLER_DB_ADMIN_USER, INSTALLER_DB_ADMIN_PASS);
    $exists = mysqlScalar(
        $admin,
        'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ? LIMIT 1',
        $dbName
    );

    if ($exists !== '') {
        throw new RuntimeException('Database already exists: ' . $dbName . '. Choose a new database name for an empty project installation. Existing databases are never reused by this installer.');
    }

    $databaseCreated = false;
    $userCreated = false;
    $hostForGrant = INSTALLER_DB_GRANT_HOST;

    try {
        validateName('Database grant host', $hostForGrant, '/^[A-Za-z0-9._%:-]+$/', 255);
        if (mysqlAccountExists($admin, $dbUser, $hostForGrant)) {
            throw new RuntimeException('The generated database account already exists. Retry the installation to generate a new account identity.');
        }

        if ($exists === '') {
            $admin->query('CREATE DATABASE ' . quoteMysqlIdentifier($dbName) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $databaseCreated = true;
        }

        $escapedUser = $admin->real_escape_string($dbUser);
        $escapedHost = $admin->real_escape_string($hostForGrant);
        $escapedPass = $admin->real_escape_string($input['db_pass']);
        $admin->query("CREATE USER '{$escapedUser}'@'{$escapedHost}' IDENTIFIED BY '{$escapedPass}'");
        $userCreated = true;
        grantProjectDatabasePrivileges($admin, $dbName, $dbUser, $hostForGrant);

        if (mysqlScalar($admin, 'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ? LIMIT 1', $dbName) !== $dbName
            || !mysqlAccountExists($admin, $dbUser, $hostForGrant)) {
            throw new RuntimeException('Database provisioning read-back failed.');
        }

        $projectConnection = new mysqli(INSTALLER_DB_HOST, $dbUser, $input['db_pass'], $dbName, INSTALLER_DB_PORT);
        $projectConnection->set_charset('utf8mb4');
        $databaseReadBack = $projectConnection->query('SELECT DATABASE() AS database_name');
        $databaseRow = $databaseReadBack ? $databaseReadBack->fetch_assoc() : null;
        if ($databaseReadBack instanceof mysqli_result) {
            $databaseReadBack->free();
        }
        $projectConnection->close();
        if (!hash_equals($dbName, (string) ($databaseRow['database_name'] ?? ''))) {
            throw new RuntimeException('The generated project account could not read back its assigned database.');
        }
    } catch (Throwable $error) {
        if ($databaseCreated) {
            $admin->query('DROP DATABASE IF EXISTS ' . quoteMysqlIdentifier($dbName));
        }
        if ($userCreated) {
            $escapedUser = $admin->real_escape_string($dbUser);
            $escapedHost = $admin->real_escape_string($hostForGrant);
            $admin->query("DROP USER IF EXISTS '{$escapedUser}'@'{$escapedHost}'");
            $admin->query('FLUSH PRIVILEGES');
        }
        $admin->close();
        throw new RuntimeException($error->getMessage() . ' The new database was cleaned up.');
    }

    $admin->close();

    return $databaseCreated;
}

function validateCleanTemplateReady(?string $templateRoot = null): array
{
    $templateRoot = rtrim($templateRoot ?? INSTALLER_TEMPLATE_DIR, '/');
    $templateIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($templateRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($templateIterator as $templateItem) {
        if ($templateItem->isLink()) {
            throw new RuntimeException('Clean templates cannot contain symbolic links: ' . substr(str_replace('\\', '/', $templateItem->getPathname()), strlen($templateRoot) + 1));
        }
    }
    $generatedDatabaseRoot = $templateRoot . '/backend/database/generated';
    if (is_dir($generatedDatabaseRoot)) {
        $generatedIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($generatedDatabaseRoot, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($generatedIterator as $generatedItem) {
            if ($generatedItem->isFile() && $generatedItem->getFilename() !== '.gitkeep') {
                throw new RuntimeException('Clean template contains generated project database metadata. Publish a new verified release after removing backend/database/generated runtime files.');
            }
        }
    }

    $requiredFiles = [
        'builderx-source-manifest.json',
        'index.php',
        'administrator/index.php',
        'ai-bridge/index.php',
        'app/AI/BuilderXAiBridgeAdapter.php',
        'app/AI/PhaseAiDatabaseTransport.php',
        'app/AI/PhaseAiOrchestrator.php',
        'app/AI/PhaseAiRunStore.php',
        'app/AI/PhaseAiWorkflowContract.php',
        'app/foundation.php',
        'phases/index.php',
        'phases/config.php',
        'phases/config.example.php',
        'frontend/dist/index.html',
        'frontend/dist/.vite/manifest.json',
        'install.md',
        'docs/PHASES_DOCUMENTATION.md',
        'docs/project/git-installer-source.md',
        'docs/project/rules.md',
        'tests/installed-project-isolation.php',
        'tests/installed-project-lifecycle.sh',
        'tests/installed-project-web-lifecycle.php',
        'tools/builderx-ai-job.php',
        'tools/reset-initial-admin-password.php',
        'tools/builderx-bridge/builderx-companion.manifest.json',
        'tools/builderx-bridge/extension/extension.js',
        'tools/builderx-bridge/extension/package.json',
    ];
    $missing = [];
    foreach ($requiredFiles as $relative) {
        if (!is_file($templateRoot . '/' . $relative)) {
            $missing[] = $relative;
        }
    }
    if ($missing !== []) {
        throw new RuntimeException('Clean template is incomplete. Missing: ' . implode(', ', $missing));
    }

    $bridgePackage = installerBridgePackageMetadata($templateRoot);
    $bridgeVersion = $bridgePackage['version'];
    $bridgeExtension = (string) file_get_contents($templateRoot . '/tools/builderx-bridge/extension/extension.js');
    foreach (['canonicalWorkspace', 'workspacePathsMatch', 'currentWorkspace', 'runHelper', "transport: 'mysql'"] as $requiredMarker) {
        if (!str_contains($bridgeExtension, $requiredMarker)) {
            throw new RuntimeException('Clean template BuilderX companion is missing automatic MySQL workspace transport: ' . $requiredMarker);
        }
    }
    $sourceManifest = templateSourceManifest($templateRoot);
    if (
        !hash_equals($bridgeVersion, (string) ($sourceManifest['bridgeCompanionVersion'] ?? ''))
        || !hash_equals($bridgePackage['sha256'], strtolower((string) ($sourceManifest['bridgeCompanionSha256'] ?? '')))
    ) {
        throw new RuntimeException('The clean template source manifest is not bound to the verified BuilderX companion package.');
    }

    $phaseSource = (string) file_get_contents($templateRoot . '/phases/index.php');
    foreach (['selectedPhaseKey', '__BUILDERX_PHASES__'] as $requiredMarker) {
        if (strpos($phaseSource, $requiredMarker) === false) {
            throw new RuntimeException('Clean template Phase Manager is missing the Narrative / Draft route contract: ' . $requiredMarker);
        }
    }

    $manifestPath = $templateRoot . '/frontend/dist/.vite/manifest.json';
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    $entry = is_array($manifest) ? ($manifest['index.html'] ?? null) : null;
    if (!is_array($entry) || empty($entry['file']) || !is_file($templateRoot . '/frontend/dist/' . $entry['file'])) {
        throw new RuntimeException('Clean template frontend build is incomplete. Rebuild frontend/dist before installing.');
    }

    $frontendBundle = (string) file_get_contents($templateRoot . '/frontend/dist/' . $entry['file']);
    foreach (['__BUILDERX_PHASES__', 'Phase Manager', 'Phase Builder', 'Persistent Planning Engine', 'Coding Engine'] as $requiredMarker) {
        if (strpos($frontendBundle, $requiredMarker) === false) {
            throw new RuntimeException('Clean template frontend build is missing the Narrative / Draft route contract: ' . $requiredMarker);
        }
    }
    foreach (['orchestration-run', 'orchestration-test', '127.0.0.1:43127'] as $forbiddenMarker) {
        if (strpos($frontendBundle, $forbiddenMarker) !== false) {
            throw new RuntimeException('Clean template frontend build contains a retired or server-only Bridge marker: ' . $forbiddenMarker);
        }
    }

    foreach ((array) ($entry['css'] ?? []) as $cssFile) {
        if (!is_file($templateRoot . '/frontend/dist/' . $cssFile)) {
            throw new RuntimeException('Clean template frontend CSS asset is missing: ' . $cssFile);
        }
    }

    $isolation = runInstalledProjectIsolationTest($templateRoot, true, true);

    return [
        'manifest' => basename($manifestPath),
        'entry' => (string) $entry['file'],
        'css_count' => count((array) ($entry['css'] ?? [])),
        'isolation' => $isolation,
    ];
}

function runInstallerProcess(array $command, string $workingDirectory, array $environment, string $label): string
{
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($command, $descriptors, $pipes, $workingDirectory, $environment);
    if (!is_resource($process)) throw new RuntimeException($label . ' could not start.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        $detail = installerDiagnosticText(trim((string) $stderr) ?: trim((string) $stdout));
        throw new RuntimeException($label . ' failed' . ($detail !== '' ? ': ' . $detail : '.'));
    }
    return trim((string) $stdout);
}

function installerPhpCliBinary(): string
{
    $candidates = [
        rtrim((string) PHP_BINDIR, '/') . '/php',
        '/usr/bin/php',
        '/usr/local/bin/php',
    ];
    foreach (array_values(array_unique($candidates)) as $candidate) {
        $resolved = realpath($candidate);
        if (is_string($resolved) && is_file($resolved) && is_executable($resolved)) {
            return $resolved;
        }
    }
    throw new RuntimeException('PHP CLI is required to verify the clean installer template.');
}

function runInstalledProjectIsolationTest(string $targetPath, bool $skipDatabase, bool $expectFresh): array
{
    $script = rtrim($targetPath, '/') . '/tests/installed-project-isolation.php';
    if (!is_file($script)) throw new RuntimeException('Installed-project isolation test is missing.');
    $environment = [
        'PATH' => (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
        'BUILDERX_FORBIDDEN_SOURCE_ROOT' => (string) (realpath(INSTALLER_SOURCE_PROJECT) ?: INSTALLER_SOURCE_PROJECT),
        'BUILDERX_SKIP_DATABASE' => $skipDatabase ? '1' : '0',
        'BUILDERX_EXPECT_FRESH' => $expectFresh ? '1' : '0',
    ];
    $output = runInstallerProcess([installerPhpCliBinary(), $script], $targetPath, $environment, 'Installed-project isolation test');
    $lines = preg_split('/\R+/', $output) ?: [];
    $decoded = json_decode((string) end($lines), true);
    if (!is_array($decoded) || ($decoded['different_name_installation'] ?? false) !== true) {
        throw new RuntimeException('Installed-project isolation test returned an invalid report.');
    }
    return $decoded;
}

function runInstalledProjectLifecycleTest(string $targetPath, string $publicPath): array
{
    $script = rtrim($targetPath, '/') . '/tests/installed-project-lifecycle.sh';
    if (!is_file($script)) throw new RuntimeException('Installed-project lifecycle test is missing.');
    $environment = [
        'PATH' => (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'),
        'BUILDERX_FORBIDDEN_SOURCE_ROOT' => (string) (realpath(INSTALLER_SOURCE_PROJECT) ?: INSTALLER_SOURCE_PROJECT),
        'BUILDERX_INSTALLED_BASE_URL' => 'http://127.0.0.1' . rtrim($publicPath, '/'),
    ];
    $output = runInstallerProcess(['/usr/bin/bash', $script], $targetPath, $environment, 'Installed-project web and worker lifecycle test');
    return ['passed' => true, 'report' => substr($output, 0, 12000)];
}

function installerSourceProjectPath(): string
{
    $sourcePath = realpath(INSTALLER_SOURCE_PROJECT);
    $basePath = realpath(INSTALLER_ALLOWED_BASE);
    if ($sourcePath === false || !is_dir($sourcePath)) {
        throw new RuntimeException('The configured source project is missing or unreadable.');
    }
    if ($basePath === false || !installerStartsWith($sourcePath, rtrim($basePath, '/') . '/')) {
        throw new RuntimeException('The source project must remain inside the configured BuilderX web root.');
    }
    if (basename($sourcePath) === '_installer' || $sourcePath === realpath(INSTALLER_TEMPLATE_DIR)) {
        throw new RuntimeException('The source project must be a BuilderX project, not the installer or clean template.');
    }

    return $sourcePath;
}

function installerSourceGitInfo(): array
{
    $sourcePath = installerSourceProjectPath();
    $topLevel = realpath(installerGit($sourcePath, ['rev-parse', '--show-toplevel']));
    if ($topLevel === false || $topLevel !== $sourcePath) {
        throw new RuntimeException('The configured source project must be the root of a Git worktree.');
    }

    $revision = installerGit($sourcePath, ['rev-parse', 'HEAD']);
    if (!preg_match('/^[a-f0-9]{40}$/i', $revision)) {
        throw new RuntimeException('The Git source does not have a valid committed revision.');
    }

    $status = installerGit($sourcePath, ['status', '--porcelain', '--untracked-files=all']);
    if ($status !== '') {
        throw new RuntimeException('The Git source has uncommitted or untracked files. Commit the source before building and publishing the installer template.');
    }

    return [
        'path' => $sourcePath,
        'revision' => strtolower($revision),
    ];
}

function templateSourceManifest(string $templateRoot): array
{
    $manifestPath = rtrim($templateRoot, '/') . '/builderx-source-manifest.json';
    if (!is_file($manifestPath) || !is_readable($manifestPath)) {
        throw new RuntimeException('The clean template is missing builderx-source-manifest.json. Publish it from a verified committed Git release.');
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    if (!is_array($manifest)
        || ($manifest['schemaVersion'] ?? '') !== 'builderx.source-manifest.v1'
        || preg_match('/^[A-Za-z0-9._-]+$/', (string) ($manifest['sourceProject'] ?? '')) !== 1
        || preg_match('/^[a-f0-9]{40}$/i', (string) ($manifest['sourceRevision'] ?? '')) !== 1
        || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', (string) ($manifest['bridgeCompanionVersion'] ?? '')) !== 1
        || preg_match('/^[a-f0-9]{64}$/i', (string) ($manifest['bridgeCompanionSha256'] ?? '')) !== 1) {
        throw new RuntimeException('The clean template source manifest is invalid. Publish it from a verified committed Git release.');
    }

    return $manifest;
}

function validatePublishedInstallerRelease(): array
{
    $manifest = templateSourceManifest(INSTALLER_TEMPLATE_DIR);

    return [
        'source' => [
            'project' => (string) $manifest['sourceProject'],
            'revision' => strtolower((string) $manifest['sourceRevision']),
        ],
        'manifest' => $manifest,
    ];
}

function writeTemplateSourceManifest(string $templateRoot, array $sourceInfo): void
{
    $manifest = [
        'schemaVersion' => 'builderx.source-manifest.v1',
        'sourceProject' => basename((string) $sourceInfo['path']),
        'sourceRevision' => (string) $sourceInfo['revision'],
        'createdAt' => gmdate('c'),
    ];
    $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false || file_put_contents(rtrim($templateRoot, '/') . '/builderx-source-manifest.json', $encoded . "\n") === false) {
        throw new RuntimeException('The clean template source manifest could not be written.');
    }
}

function refreshInstallerTemplate(): array
{
    if (!in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
        throw new RuntimeException('Template refresh is available only from the local machine.');
    }

    $sourceInfo = installerSourceGitInfo();
    $sourcePath = $sourceInfo['path'];
    $refreshToken = bin2hex(random_bytes(8));
    $stagingPath = dirname(INSTALLER_TEMPLATE_DIR) . '/.builderx-template-refresh-' . $refreshToken;
    $backupPath = dirname(INSTALLER_TEMPLATE_DIR) . '/.builderx-template-previous-' . $refreshToken;

    try {
        copyDirectoryClean($sourcePath, $stagingPath);
        writeTemplateSourceManifest($stagingPath, $sourceInfo);
        validateCleanTemplateReady($stagingPath);
    } catch (Throwable $error) {
        removeDirectoryTree($stagingPath);
        throw $error;
    }

    if (!rename(INSTALLER_TEMPLATE_DIR, $backupPath)) {
        removeDirectoryTree($stagingPath);
        throw new RuntimeException('The existing clean template could not be moved aside for rollback.');
    }
    if (!rename($stagingPath, INSTALLER_TEMPLATE_DIR)) {
        rename($backupPath, INSTALLER_TEMPLATE_DIR);
        throw new RuntimeException('The refreshed clean template could not be activated.');
    }

    return [
        'source_project' => basename($sourcePath),
        'source_commit' => $sourceInfo['revision'],
        'template_check' => validateCleanTemplateReady(),
        'rollback_backup' => basename($backupPath),
    ];
}

function installerTemplatePathExcluded(string $relative, bool $isDirectory = false): bool
{
    $relative = trim(str_replace('\\', '/', $relative), '/');
    if ($relative === '') {
        return false;
    }

    if ($relative === 'phases/config.local.php' || $relative === 'system/config.local.php') {
        return true;
    }

    if ($relative === '.env' || (installerStartsWith($relative, '.env.') && $relative !== '.env.example')) {
        return true;
    }

    if ($relative === 'deploy/installer' || installerStartsWith($relative, 'deploy/installer/')) {
        return true;
    }

    if (in_array($relative, [
        'tests/installer-application-static.php',
        'scripts/build-installer-release.sh',
        'scripts/deploy-installer-application.sh',
        'scripts/publish-installer-template.sh',
    ], true)) {
        return true;
    }

    foreach (['.builderx', '.ai-context', '.codex', '.user-context', '.git', '_backups', 'node_modules', 'vendor'] as $excludedDirectory) {
        if ($relative === $excludedDirectory || installerStartsWith($relative, $excludedDirectory . '/')) {
            return true;
        }
    }
    if (
        $relative === 'frontend/node_modules'
        || installerStartsWith($relative, 'frontend/node_modules/')
        || $relative === 'backend/vendor'
        || installerStartsWith($relative, 'backend/vendor/')
        || installerContains($relative, '/vendor/')
    ) {
        return true;
    }

    foreach ([
        '.builderx/runtime',
        'backend/database/generated',
        'storage/ai-jobs',
        'storage/ai-memory',
        'storage/ai-operations',
        'storage/audit',
        'storage/logs',
        'storage/backups',
        'storage/exports',
        'storage/imports',
        'storage/queue',
        'storage/reports',
        'storage/sharingan-context',
        'storage/synchronization',
        'storage/uploads',
    ] as $runtimeDirectory) {
        if (installerStartsWith($relative, $runtimeDirectory . '/')) {
            return true;
        }
    }

    if ($relative === 'storage/phase-note-attachments') {
        return false;
    }
    if (installerStartsWith($relative, 'storage/phase-note-attachments/')) {
        return basename($relative) !== '.gitkeep';
    }

    return false;
}

function copyDirectoryClean(string $source, string $target): void
{
    if (!is_dir($source)) {
        throw new RuntimeException('Template folder was not found: ' . $source);
    }

    if (!mkdir($target, 0755, true) && !is_dir($target)) {
        throw new RuntimeException('Target folder could not be created: ' . $target);
    }

    $sourceIterator = new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS);
    $filteredIterator = new RecursiveCallbackFilterIterator(
        $sourceIterator,
        static function (SplFileInfo $item) use ($source): bool {
            $sourcePath = str_replace('\\', '/', $item->getPathname());
            $relative = substr($sourcePath, strlen(rtrim($source, '/')) + 1);
            return !installerTemplatePathExcluded($relative, $item->isDir());
        }
    );
    $iterator = new RecursiveIteratorIterator(
        $filteredIterator,
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        $sourcePath = str_replace('\\', '/', $item->getPathname());
        $relative = substr($sourcePath, strlen(rtrim($source, '/')) + 1);

        $targetPath = $target . '/' . $relative;
        if ($item->isLink()) {
            throw new RuntimeException('Clean template copy rejected symbolic link: ' . $relative);
        }
        if ($item->isDir()) {
            if (!is_dir($targetPath) && !mkdir($targetPath, 0755, true)) {
                throw new RuntimeException('Folder could not be copied: ' . $relative);
            }
            continue;
        }

        if (!is_dir(dirname($targetPath)) && !mkdir(dirname($targetPath), 0755, true)) {
            throw new RuntimeException('Folder could not be created: ' . dirname($targetPath));
        }

        $temporaryPath = tempnam(dirname($targetPath), '.builderx-template-');
        if ($temporaryPath === false || !copy($sourcePath, $temporaryPath)) {
            if (is_string($temporaryPath) && is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
            throw new RuntimeException('File could not be copied: ' . $relative);
        }
        $sourceMode = fileperms($sourcePath);
        $targetMode = is_int($sourceMode) && ($sourceMode & 0111) !== 0 ? 0755 : 0644;
        chmod($temporaryPath, $targetMode);
        if (!rename($temporaryPath, $targetPath)) {
            @unlink($temporaryPath);
            throw new RuntimeException('File could not be replaced: ' . $relative);
        }
    }
}

function prepareRuntimeStorageFolders(string $targetPath): void
{
    $sharedFolders = [
        'backend/database/generated',
        'storage/ai-memory',
        'storage/ai-operations',
        'storage/logs',
        'storage/exports',
        'storage/imports',
        'storage/queue',
        'storage/reports',
        'storage/synchronization',
        'storage/uploads',
        'storage/phase-note-attachments',
        'storage/audit',
        'storage/backups',
        '_Document/attachments/todo-chat',
        '_Document/attachments/sharingan',
    ];

    foreach ($sharedFolders as $relative) {
        $folder = $targetPath . '/' . $relative;
        if (!is_dir($folder) && !mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new RuntimeException('Runtime storage folder could not be created: ' . $relative);
        }
        chmod($folder, 0777);
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($targetPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink()) {
            throw new RuntimeException('Installed projects cannot contain symbolic links.');
        }
        if ($item->isDir()) {
            chmod($item->getPathname(), 0777);
            continue;
        }
        $mode = ($item->getPerms() & 0111) !== 0 ? 0777 : 0666;
        chmod($item->getPathname(), $mode);
    }
    chmod($targetPath, 0777);
}

function phpArrayExport(array $values): string
{
    $lines = [
        '<?php',
        'declare(strict_types=1);',
        '',
        'return [',
    ];

    foreach ($values as $key => $value) {
        $exported = is_int($value) ? (string) $value : var_export((string) $value, true);
        $lines[] = '    ' . var_export((string) $key, true) . ' => ' . $exported . ',';
    }

    $lines[] = '];';
    $lines[] = '';

    return implode("\n", $lines);
}

function writeProjectConfig(string $targetPath, array $input): void
{
    $config = [
        'project_name' => $input['project_name'],
        'public_path' => $input['public_path'],
        'portal_mode' => 'starter',
        'db_driver' => 'mysqli',
        'db_host' => $input['db_host'],
        'db_port' => (int) $input['db_port'],
        'db_name' => $input['db_name'],
        'db_user' => $input['db_user'],
        'db_pass' => $input['db_pass'],
    ];

    $configPath = $targetPath . '/phases/config.local.php';
    if (file_put_contents($configPath, phpArrayExport($config)) === false) {
        throw new RuntimeException('Project database config could not be written.');
    }
    chmod($configPath, 0640);
}

function writeRuntimeFiles(string $targetPath): void
{
    $htaccess = <<<HTACCESS
<IfModule mod_php.c>
    php_value upload_max_filesize 1G
    php_value post_max_size 1G
    php_value memory_limit 1G
    php_value max_execution_time 300
    php_value max_input_time 300
    php_value max_input_vars 10000
</IfModule>

DirectoryIndex index.php

HTACCESS;

    $userIni = <<<INI
; BuilderX project-level PHP upload/runtime override for CGI/FPM hosts.
upload_max_filesize = 1G
post_max_size = 1G
memory_limit = 1G
max_execution_time = 300
max_input_time = 300
max_input_vars = 10000

INI;

    file_put_contents($targetPath . '/.htaccess', $htaccess);
    file_put_contents($targetPath . '/.user.ini', $userIni);
}

function writeStarterProjectFlow(string $targetPath, array $input): void
{
    $flowPath = $targetPath . '/docs/project/project-flow.json';
    if (!is_dir(dirname($flowPath))) {
        throw new RuntimeException('Project flow docs folder was not found.');
    }

    $payload = [
        'project' => (string) $input['project_name'],
        'version' => '1.0',
        'updatedAt' => date('Y-m-d'),
        'entrypoints' => [
            [
                'route' => '/',
                'label' => 'User Portal',
                'owner' => 'User Portal',
            ],
            [
                'route' => '/administrator/',
                'label' => 'Administrator',
                'owner' => 'Administrator',
            ],
        ],
    ];

    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false || file_put_contents($flowPath, $encoded . "\n") === false) {
        throw new RuntimeException('Project Data Structure starter source could not be written.');
    }

    chmod($flowPath, 0644);
}

function seedProjectAdministrator(string $targetPath, array $input): bool
{
    $foundationPath = $targetPath . '/app/foundation.php';
    if (!is_file($foundationPath)) {
        throw new RuntimeException('Project foundation file was not found for administrator registration.');
    }

    require_once $foundationPath;

    if (!function_exists('bx_create_initial_admin') || !function_exists('bx_count')) {
        throw new RuntimeException('Project foundation does not support administrator registration.');
    }

    if (bx_count('builder_user') > 0) {
        throw new RuntimeException('The fresh project database already contains a user. Installation was stopped.');
    }

    $db = bx_db();
    $db->StartTrans();
    try {
        $created = bx_create_initial_admin([
            'login' => $input['admin_login'],
            'email' => $input['admin_email'],
            'name' => $input['admin_name'],
            'password' => $input['admin_password'],
            'password_confirm' => $input['admin_password_confirm'],
        ]);

        if (!$created) {
            $flash = $_SESSION['builderx_flash']['message'] ?? 'Unknown administrator registration error.';
            unset($_SESSION['builderx_flash']);
            throw new RuntimeException('Initial administrator could not be created: ' . $flash);
        }

        $admin = $db->GetRow(
            "SELECT user_key, user_login, user_status, user_password_hash FROM builder_user WHERE user_login = ? AND user_status = 'ACTIVE' LIMIT 1",
            [$input['admin_login']]
        );
        $adminKey = (string) ($admin['user_key'] ?? '');
        $roleCount = $adminKey !== '' ? (int) $db->GetOne(
            "SELECT COUNT(*) FROM builder_user_role ur JOIN builder_role r ON r.role_key = ur.role_key WHERE ur.user_key = ? AND r.role_name = 'Administrator'",
            [$adminKey]
        ) : 0;
        $groupCount = $adminKey !== '' ? (int) $db->GetOne(
            "SELECT COUNT(*) FROM builder_user_group ug JOIN builder_group g ON g.group_key = ug.group_key WHERE ug.user_key = ? AND g.group_name = 'Administrators'",
            [$adminKey]
        ) : 0;
        $auditCount = $adminKey !== '' ? (int) $db->GetOne(
            "SELECT COUNT(*) FROM builder_audit_log WHERE action = 'CREATE' AND module = 'builder_user' AND record_key = ?",
            [$adminKey]
        ) : 0;

        if ($adminKey === ''
            || !password_verify($input['admin_password'], (string) ($admin['user_password_hash'] ?? ''))
            || $roleCount !== 1
            || $groupCount !== 1
            || $auditCount !== 1
            || $db->HasFailedTrans()) {
            throw new RuntimeException('Initial Administrator transaction read-back failed.');
        }
        if ($db->CompleteTrans() === false) {
            throw new RuntimeException('Initial Administrator transaction commit failed.');
        }

        $postCommit = $db->GetRow(
            "SELECT user_key, user_login, user_status, user_password_hash FROM builder_user WHERE user_key = ? AND user_status = 'ACTIVE' LIMIT 1",
            [$adminKey]
        );
        $postAuditCount = (int) $db->GetOne(
            "SELECT COUNT(*) FROM builder_audit_log WHERE action = 'CREATE' AND module = 'builder_user' AND record_key = ?",
            [$adminKey]
        );
        if (!is_array($postCommit)
            || !hash_equals($input['admin_login'], (string) ($postCommit['user_login'] ?? ''))
            || !password_verify($input['admin_password'], (string) ($postCommit['user_password_hash'] ?? ''))
            || $postAuditCount !== 1) {
            throw new RuntimeException('Initial Administrator durable read-back failed.');
        }
    } catch (Throwable $error) {
        if ($db->transCnt > 0) {
            $db->FailTrans();
            $db->CompleteTrans();
        }
        unset($_SESSION['builderx_flash']);
        throw $error;
    }

    unset($_SESSION['builderx_flash']);
    return true;
}

function recordProjectInstallationAudit(array $input, array $alignment, array $templateCheck): string
{
    $db = bx_db();
    $auditKey = bx_uuid();
    $sourceRevision = (string) ($alignment['source']['revision'] ?? '');
    $frontendEntry = (string) ($templateCheck['entry'] ?? '');
    $values = json_encode([
        'project_name' => $input['project_name'],
        'public_path' => $input['public_path'],
        'database_name' => $input['db_name'],
        'source_revision' => $sourceRevision,
        'frontend_entry' => $frontendEntry,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    if ($db->BeginTrans() === false) {
        throw new RuntimeException('Installation audit transaction could not start.');
    }
    $committed = false;
    try {
        $saved = $db->Execute(
            'INSERT INTO builder_audit_log (audit_key, user_key, action, module, record_key, new_values, ip_address, user_agent, reason) VALUES (?, NULL, ?, ?, NULL, ?, ?, ?, ?)',
            [
                $auditKey,
                'CREATE',
                'builder_installation',
                $values,
                bx_client_ip(),
                bx_user_agent(),
                'Fresh BuilderX installation completed its database, isolation, and web lifecycle verification.',
            ]
        );
        if ($saved === false) {
            throw new RuntimeException('Installation audit write failed.');
        }
        $readBack = $db->GetRow(
            'SELECT audit_key, action, module, new_values FROM builder_audit_log WHERE audit_key = ? FOR UPDATE',
            [$auditKey]
        );
        if (!is_array($readBack)
            || !hash_equals($auditKey, (string) ($readBack['audit_key'] ?? ''))
            || !hash_equals($values, (string) ($readBack['new_values'] ?? ''))) {
            throw new RuntimeException('Installation audit transaction read-back failed.');
        }
        if ($db->CommitTrans() === false) {
            throw new RuntimeException('Installation audit transaction commit failed.');
        }
        $committed = true;

        $durableReadBack = $db->GetRow(
            'SELECT audit_key, action, module, new_values FROM builder_audit_log WHERE audit_key = ?',
            [$auditKey]
        );
        if (!is_array($durableReadBack)
            || !hash_equals($auditKey, (string) ($durableReadBack['audit_key'] ?? ''))
            || !hash_equals('CREATE', (string) ($durableReadBack['action'] ?? ''))
            || !hash_equals('builder_installation', (string) ($durableReadBack['module'] ?? ''))
            || !hash_equals($values, (string) ($durableReadBack['new_values'] ?? ''))) {
            throw new RuntimeException('Installation audit durable read-back failed.');
        }
    } catch (Throwable $error) {
        if (!$committed) {
            $db->RollbackTrans();
        }
        throw $error;
    }

    return $auditKey;
}

function primeProjectPhaseManager(string $targetPath): array
{
    $phasePath = $targetPath . '/phases/index.php';
    if (!is_file($phasePath)) {
        throw new RuntimeException('Project Phase Manager file was not found.');
    }

    $previousServer = $_SERVER;
    $previousGet = $_GET;
    $previousPost = $_POST;
    $previousRequest = $_REQUEST;

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/' . basename($targetPath) . '/phases/index.php';
    $_GET = [];
    $_POST = [];
    $_REQUEST = [];

    ob_start();
    try {
        require $phasePath;
        ob_end_clean();
    } catch (Throwable $error) {
        ob_end_clean();
        $_SERVER = $previousServer;
        $_GET = $previousGet;
        $_POST = $previousPost;
        $_REQUEST = $previousRequest;
        throw new RuntimeException('Phase Manager startup check failed: ' . $error->getMessage());
    }

    $_SERVER = $previousServer;
    $_GET = $previousGet;
    $_POST = $previousPost;
    $_REQUEST = $previousRequest;

    $requiredTables = [
        'builder_phase',
        'builder_phase_task',
        'builder_phase_task_checklist',
        'builder_phase_task_note',
    ];
    $counts = [];

    foreach ($requiredTables as $table) {
        try {
            $counts[$table] = (int) bx_db()->GetOne('SELECT COUNT(*) FROM ' . $table);
        } catch (Throwable $error) {
            throw new RuntimeException('Phase Manager startup check could not read the ' . $table . ' table: ' . $error->getMessage());
        }
    }

    return $counts;
}

function removeDirectoryTree(string $targetPath): void
{
    if (!is_dir($targetPath)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($targetPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($targetPath);
}

function cleanupDatabaseAfterInstallFailure(array $input): void
{
    try {
        $admin = connectMysqlAdmin(INSTALLER_DB_HOST, INSTALLER_DB_PORT, INSTALLER_DB_ADMIN_USER, INSTALLER_DB_ADMIN_PASS);
        if (!empty($input['created_database'])) {
            $admin->query('DROP DATABASE IF EXISTS ' . quoteMysqlIdentifier($input['db_name']));
        }

        $escapedUser = $admin->real_escape_string($input['db_user']);
        $escapedHost = $admin->real_escape_string(INSTALLER_DB_GRANT_HOST);
        $admin->query("DROP USER IF EXISTS '{$escapedUser}'@'{$escapedHost}'");

        $admin->query('FLUSH PRIVILEGES');
        $admin->close();
    } catch (Throwable) {
        return;
    }
}

function buildInput(): array
{
    $projectName = postValue('project_name');
    $targetFolder = postValue('target_folder');
    if ($targetFolder === '') {
        $targetFolder = basename(postValue('target_path', installerDefaultProjectPath()));
    }
    $targetPath = normalizeTargetPath(targetPathFromFolderName($targetFolder));
    $publicPath = '/' . basename($targetPath);
    validateName('Public path', trim($publicPath, '/'), '/^[A-Za-z0-9_]+$/', 120);
    $input = [
        'project_name' => $projectName,
        'target_path' => $targetPath,
        'public_path' => $publicPath,
        'db_host' => INSTALLER_DB_HOST,
        'db_port' => INSTALLER_DB_PORT,
        'db_name' => postValue('db_name'),
        'db_user' => '',
        'db_pass' => '',
        'admin_name' => postValue('admin_name'),
        'admin_email' => postValue('admin_email'),
        'admin_login' => postValue('admin_login', 'admin'),
        'admin_password' => postValue('admin_password'),
        'admin_password_confirm' => postValue('admin_password_confirm'),
        'created_database' => false,
    ];

    if ($input['project_name'] === '' || strlen($input['project_name']) > 140) {
        throw new RuntimeException('Project name is required and must be 140 characters or less.');
    }
    validateName('Database name', $input['db_name'], '/^[A-Za-z0-9_]+$/', 64);
    validateName('Administrator username', $input['admin_login'], '/^[A-Za-z0-9_.@-]+$/', 80);
    validateEmailValue('Administrator email', $input['admin_email'], 190);
    if ($input['admin_name'] === '' || strlen($input['admin_name']) > 160) {
        throw new RuntimeException('Administrator full name is required and must be 160 characters or less.');
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $input['admin_name']) === 1) {
        throw new RuntimeException('Administrator full name cannot contain control characters.');
    }
    if (strlen($input['admin_password']) < INSTALLER_ADMIN_PASSWORD_MIN_LENGTH) {
        throw new RuntimeException('Administrator password must be at least ' . INSTALLER_ADMIN_PASSWORD_MIN_LENGTH . ' characters.');
    }
    if ($input['admin_password'] !== $input['admin_password_confirm']) {
        throw new RuntimeException('Administrator password confirmation does not match.');
    }
    $input['db_user'] = generatedDatabaseUsername($input['db_name']);
    $input['db_pass'] = generatedDatabasePassword();
    validateName('Generated database username', $input['db_user'], '/^[A-Za-z0-9_]+$/', 64);

    return $input;
}

$result = is_array($_SESSION['builderx_installer_result'] ?? null)
    ? $_SESSION['builderx_installer_result']
    : null;
$refreshResult = is_array($_SESSION['builderx_installer_refresh_result'] ?? null)
    ? $_SESSION['builderx_installer_refresh_result']
    : null;
unset($_SESSION['builderx_installer_result'], $_SESSION['builderx_installer_refresh_result']);
$error = '';
$preflight = installerPreflightChecks();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $input = null;
    $databaseCreated = false;
    $databasePrepared = false;
    try {
        if (!hash_equals($_SESSION['builderx_installer_csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Invalid installer token.');
        }

        if ((string) ($_POST['installer_action'] ?? '') === 'refresh_template') {
            throw new RuntimeException('Browser-based template refresh is disabled. Build a clean revision-bound release and publish it with scripts/publish-installer-template.sh.');
        } else {
            $input = buildInput();
            $alignmentCheck = installerCaptureMaintenanceCheck(
                'Published release identity',
                static fn (): array => validatePublishedInstallerRelease()
            );
            $templateCheck = installerCaptureMaintenanceCheck(
                'Clean template release evidence',
                static fn (): array => validateCleanTemplateReady()
            );
            $databaseCreated = createProjectDatabase($input);
            $databasePrepared = true;
            $input['created_database'] = $databaseCreated;
            copyDirectoryClean(INSTALLER_TEMPLATE_DIR, $input['target_path']);
            writeProjectConfig($input['target_path'], $input);
            writeRuntimeFiles($input['target_path']);
            writeStarterProjectFlow($input['target_path'], $input);
            prepareRuntimeStorageFolders($input['target_path']);
            $adminCreated = seedProjectAdministrator($input['target_path'], $input);
            $phaseCounts = primeProjectPhaseManager($input['target_path']);
            $isolationCheck = runInstalledProjectIsolationTest($input['target_path'], false, true);
            $lifecycleCheck = runInstalledProjectLifecycleTest($input['target_path'], $input['public_path']);
            $installationAuditKey = recordProjectInstallationAudit($input, $alignmentCheck, $templateCheck);

            $result = [
                'project_name' => $input['project_name'],
                'target_path' => $input['target_path'],
                'public_path' => $input['public_path'],
                'phase_url' => rtrim($input['public_path'], '/') . '/phases/?phase=',
                'admin_url' => rtrim($input['public_path'], '/') . '/administrator/',
                'db_name' => $input['db_name'],
                'db_user' => $input['db_user'],
                'admin_created' => $adminCreated,
                'admin_login' => $input['admin_login'],
                'installation_audit_key' => $installationAuditKey,
                'template_check' => $templateCheck,
                'source_alignment' => $alignmentCheck,
                'phase_counts' => $phaseCounts,
                'isolation_check' => $isolationCheck,
                'lifecycle_check' => $lifecycleCheck,
                'manual_setup_required' => false,
                'ai_transport' => 'mysql',
            ];
            $_SESSION['builderx_installer_result'] = $result;
            installerRedirect();
        }
    } catch (Throwable $exception) {
        if (is_array($input)) {
            if (is_dir($input['target_path'])) {
                removeDirectoryTree($input['target_path']);
            }
            if ($databasePrepared) {
                cleanupDatabaseAfterInstallFailure($input);
            }
        }
        $error = $exception->getMessage();
    }
}

$defaultTargetPath = postValue('target_path', installerDefaultProjectPath());
$defaultFolderName = preg_replace('/[^A-Za-z0-9_]/', '_', postValue('target_folder', basename($defaultTargetPath))) ?: 'my_builderx_project';
$defaultDbName = preg_replace('/[^A-Za-z0-9_]/', '_', strtolower($defaultFolderName)) ?: 'builderx_project';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BuilderX Project Installer</title>
    <style>
        * { box-sizing: border-box; }
        :root {
            --bg: #f5f7fb;
            --surface: #ffffff;
            --surface-soft: #f8fafc;
            --border: #d9e2ef;
            --border-strong: #bfcede;
            --text: #101827;
            --muted: #5f6f85;
            --primary: #111827;
            --primary-soft: #eef2f7;
            --accent: #0f766e;
            --danger: #b91c1c;
            --danger-bg: #fff1f2;
            --success: #047857;
            --success-bg: #ecfdf5;
        }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
        }
        main {
            width: min(1180px, 100%);
            margin: 0 auto;
            padding: 28px 18px 44px;
        }
        .installer-shell {
            display: grid;
            grid-template-columns: 300px minmax(0, 1fr);
            gap: 18px;
            align-items: start;
        }
        .rail, .form-surface {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 8px;
            box-shadow: 0 10px 24px rgba(15, 23, 42, .06);
        }
        .rail { position: sticky; top: 18px; overflow: hidden; }
        .brand-block {
            padding: 22px;
            background: #111827;
            color: #fff;
        }
        .brand-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            margin-bottom: 14px;
            border-radius: 8px;
            background: #fff;
            color: #111827;
            font-weight: 800;
        }
        h1, h2, h3, p { margin: 0; }
        h1 { font-size: 24px; line-height: 1.2; letter-spacing: 0; }
        .brand-block p {
            margin-top: 8px;
            color: #cbd5e1;
            line-height: 1.5;
            font-size: 14px;
        }
        .rail-list {
            display: grid;
            gap: 2px;
            padding: 12px;
        }
        .rail-item {
            display: grid;
            grid-template-columns: 28px minmax(0, 1fr);
            gap: 10px;
            align-items: start;
            padding: 10px;
            border-radius: 6px;
        }
        .rail-item strong { display: block; font-size: 13px; }
        .rail-item span { display: block; margin-top: 2px; color: var(--muted); font-size: 12px; line-height: 1.35; }
        .step-dot {
            width: 28px;
            height: 28px;
            display: grid;
            place-items: center;
            border-radius: 999px;
            background: var(--primary-soft);
            color: var(--primary);
            font-size: 12px;
            font-weight: 800;
        }
        .rail-note {
            margin: 0 12px 12px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--surface-soft);
            color: var(--muted);
            font-size: 12px;
            line-height: 1.45;
        }
        .form-surface { padding: 0; overflow: hidden; }
        .form-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 22px 24px;
            border-bottom: 1px solid var(--border);
            background: linear-gradient(180deg, #fff 0%, #f8fafc 100%);
        }
        .form-header p { margin-top: 6px; color: var(--muted); line-height: 1.5; }
        .status-pill {
            flex: 0 0 auto;
            padding: 7px 10px;
            border: 1px solid var(--border-strong);
            border-radius: 999px;
            background: #fff;
            color: var(--muted);
            font-size: 12px;
            font-weight: 700;
        }
        .header-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; justify-content: flex-end; }
        form { display: grid; gap: 0; }
        .section {
            padding: 18px 24px;
            border-bottom: 1px solid var(--border);
        }
        .section:last-of-type { border-bottom: 0; }
        .section-head {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 14px;
        }
        .section-kicker {
            color: var(--accent);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .08em;
            text-transform: uppercase;
        }
        h2 { margin-top: 4px; font-size: 18px; line-height: 1.25; letter-spacing: 0; }
        .section-head p {
            max-width: 360px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.45;
        }
        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px 16px;
        }
        .full-span { grid-column: 1 / -1; }
        label {
            display: grid;
            gap: 7px;
            align-content: start;
            font-weight: 700;
            font-size: 13px;
        }
        input {
            width: 100%;
            min-height: 44px;
            border: 1px solid #c8d4e3;
            border-radius: 6px;
            padding: 9px 11px;
            background: #fff;
            color: var(--text);
            font: inherit;
            transition: border-color .15s ease, box-shadow .15s ease, background .15s ease;
        }
        input:focus {
            outline: none;
            border-color: #0f766e;
            box-shadow: 0 0 0 3px rgba(15, 118, 110, .14);
        }
        input[readonly] { background: var(--surface-soft); color: var(--muted); }
        input[type="checkbox"] { width: 16px; min-height: 16px; margin: 0; accent-color: var(--primary); }
        .checkbox-card {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            min-height: 44px;
            padding: 11px;
            border: 1px solid #c8d4e3;
            border-radius: 6px;
            background: #fff;
        }
        .checkbox-card strong { display: block; font-size: 13px; }
        .checkbox-card small { margin-top: 3px; }
        .test-password-hint {
            display: inline-flex;
            width: fit-content;
            margin-top: 4px;
            padding: 4px 7px;
            border: 1px solid #bfcede;
            border-radius: 6px;
            background: var(--surface-soft);
            color: var(--muted);
            font-size: 12px;
            font-weight: 700;
        }
        small { color: var(--muted); font-weight: 400; line-height: 1.4; }
        button, .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            border: 0;
            border-radius: 6px;
            background: var(--primary);
            color: #fff;
            padding: 11px 16px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }
        .button.secondary { background: var(--primary-soft); color: var(--primary); border: 1px solid #cbd5e1; }
        .action-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            justify-content: flex-end;
            padding: 18px 24px 24px;
            background: var(--surface-soft);
        }
        .action-bar button { min-width: 190px; }
        .alert {
            margin: 18px 24px 0;
            padding: 14px 16px;
            border-radius: 6px;
            border: 1px solid;
        }
        .preflight {
            margin: 18px 24px 0;
            padding: 15px 16px;
            border: 1px solid;
            border-radius: 6px;
        }
        .preflight-ready { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
        .preflight-blocked { background: #fff7ed; border-color: #fed7aa; color: #9a3412; }
        .preflight-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
        }
        .preflight-heading h2 { margin: 2px 0 0; font-size: 16px; }
        .preflight-state {
            flex: 0 0 auto;
            padding: 5px 8px;
            border-radius: 999px;
            background: rgba(255, 255, 255, .7);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .06em;
            text-transform: uppercase;
        }
        .preflight-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px;
            margin-top: 12px;
        }
        .preflight-check {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            min-width: 0;
            padding: 9px 10px;
            border: 1px solid rgba(15, 23, 42, .09);
            border-radius: 6px;
            background: rgba(255, 255, 255, .62);
        }
        .preflight-check strong { display: block; font-size: 12px; }
        .preflight-check small { display: block; margin-top: 2px; color: inherit; font-size: 11px; }
        .preflight-icon {
            display: inline-flex;
            flex: 0 0 18px;
            align-items: center;
            justify-content: center;
            width: 18px;
            height: 18px;
            border-radius: 50%;
            background: #047857;
            color: #fff;
            font-size: 12px;
            font-weight: 800;
        }
        .preflight-check-fail .preflight-icon { background: #c2410c; }
        .preflight-message { margin: 11px 0 0; color: inherit; font-size: 12px; }
        .preflight-remediation {
            margin-top: 12px;
            padding: 12px;
            border-radius: 6px;
            background: rgba(255, 255, 255, .7);
        }
        .preflight-remediation strong { display: block; font-size: 12px; }
        .preflight-remediation small { display: block; margin-top: 3px; font-size: 11px; }
        .preflight-remediation-step { margin-top: 10px; }
        .preflight-remediation-step + .preflight-remediation-step {
            padding-top: 10px;
            border-top: 1px solid rgba(154, 52, 18, .14);
        }
        .preflight-remediation-step-label { font-size: 11px; font-weight: 700; }
        .preflight-remediation .command-block {
            display: block;
            margin: 9px 0;
            padding: 10px;
            overflow: auto;
            border-radius: 5px;
            background: #fff;
            color: #172033;
            font: 12px/1.55 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            white-space: pre;
            user-select: text;
        }
        .bridge-prompt {
            margin: 18px 24px 0;
            padding: 15px 16px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--surface-soft);
        }
        .bridge-prompt-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 14px;
        }
        .bridge-prompt-heading h2 { margin: 2px 0 0; font-size: 16px; }
        .bridge-prompt-heading p { max-width: 560px; margin: 5px 0 0; color: var(--muted); font-size: 12px; line-height: 1.45; }
        .bridge-prompt textarea {
            display: block;
            width: 100%;
            min-height: 220px;
            margin-top: 12px;
            border: 1px solid #c8d4e3;
            border-radius: 6px;
            padding: 11px;
            background: #fff;
            color: var(--text);
            font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            resize: vertical;
        }
        #postInstallCodexPrompt { min-height: 150px; }
        .bridge-prompt-actions { display: flex; align-items: center; gap: 10px; margin-top: 10px; flex-wrap: wrap; }
        .bridge-copy-status { color: var(--muted); font-size: 12px; }
        button:disabled { opacity: .55; cursor: not-allowed; }
        .error { background: var(--danger-bg); border-color: #fecdd3; color: var(--danger); }
        .success { background: var(--success-bg); border-color: #a7f3d0; color: #064e3b; }
        .success-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px 16px;
            margin: 12px 0 14px;
        }
        .success-grid p { color: #065f46; }
        .success-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .manual-steps {
            display: grid;
            gap: 12px;
            margin-top: 14px;
        }
        .command-panel {
            padding: 12px;
            border: 1px solid rgba(15, 23, 42, .14);
            border-radius: 6px;
            background: #fff;
        }
        .command-panel strong { display: block; margin-bottom: 6px; }
        .command-panel code { display: block; overflow-wrap: anywhere; line-height: 1.55; }
        .command-panel .command-block {
            margin: 8px 0;
            overflow: auto;
            white-space: pre-wrap;
            user-select: text;
        }
        .form-progress {
            display: none;
            align-items: center;
            gap: 9px;
            margin-right: auto;
            color: var(--muted);
            font-size: 13px;
        }
        .form-progress[data-active="true"] { display: inline-flex; }
        .progress-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: var(--accent);
            animation: installer-pulse 1s ease-in-out infinite alternate;
        }
        @keyframes installer-pulse { to { opacity: .35; transform: scale(.8); } }
        dialog {
            width: min(560px, calc(100% - 32px));
            border: 1px solid var(--border-strong);
            border-radius: 8px;
            padding: 0;
            color: var(--text);
            box-shadow: 0 24px 60px rgba(15, 23, 42, .24);
        }
        dialog::backdrop { background: rgba(15, 23, 42, .58); }
        .dialog-content { padding: 22px; }
        .dialog-content h2 { margin: 0; }
        .dialog-content p { margin-top: 10px; color: var(--muted); line-height: 1.55; }
        .dialog-summary {
            display: grid;
            gap: 7px;
            margin-top: 14px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--surface-soft);
            font-size: 13px;
        }
        .dialog-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px; }
        code { background: rgba(15, 23, 42, .07); padding: 2px 6px; border-radius: 4px; }
        @media (max-width: 900px) {
            main { padding: 14px; }
            .installer-shell { grid-template-columns: 1fr; }
            .rail { position: static; }
            .form-surface { order: 1; }
            .rail { order: 2; }
        }
        @media (max-width: 720px) {
            .form-header, .section-head { display: grid; }
            .grid, .success-grid, .preflight-grid { grid-template-columns: 1fr; }
            .full-span { grid-column: auto; }
            .section, .form-header, .action-bar { padding-left: 16px; padding-right: 16px; }
            .alert { margin-left: 16px; margin-right: 16px; }
            .preflight { margin-left: 16px; margin-right: 16px; }
            .bridge-prompt { margin-left: 16px; margin-right: 16px; }
            .action-bar { justify-content: stretch; }
            .form-progress { width: 100%; margin-bottom: 8px; }
            .dialog-actions { display: grid; }
            .dialog-actions button { width: 100%; }
            .action-bar button { width: 100%; }
        }
    </style>
</head>
<body>
<main>
    <div class="installer-shell">
        <aside class="rail">
            <div class="brand-block">
                <div class="brand-mark">BX</div>
                <h1>BuilderX Installer</h1>
                <p>New project setup from the clean React/shadcn BuilderX template.</p>
            </div>
            <div class="rail-list" aria-label="Installer sections">
                <div class="rail-item">
                    <div class="step-dot">1</div>
                    <div><strong>Project</strong><span>Name, folder, and public path.</span></div>
                </div>
                <div class="rail-item">
                    <div class="step-dot">2</div>
                    <div><strong>Administrator</strong><span>First system administrator account.</span></div>
                </div>
                <div class="rail-item">
                    <div class="step-dot">3</div>
                    <div><strong>Database</strong><span>Each installation uses a new empty database.</span></div>
                </div>
            </div>
            <p class="rail-note">Target folders and project databases must be new.</p>
        </aside>

        <section class="form-surface">
                <div class="form-header">
                <div>
                    <h1>Project Installer</h1>
                    <p>Create a BuilderX project without exposing the server root path.</p>
                </div>
                <div class="header-actions">
                    <a class="button secondary" href="download-codex-bridge.php">Download Codex Bridge</a>
                    <div class="status-pill">React/shadcn Clean Template</div>
                </div>
            </div>

            <div class="preflight <?= $preflight['ok'] ? 'preflight-ready' : 'preflight-blocked' ?>" role="status" aria-live="polite">
                <div class="preflight-heading">
                    <div>
                        <div class="section-kicker">Preflight</div>
                        <h2>Installer readiness</h2>
                    </div>
                    <div class="header-actions">
                        <a class="button secondary" href="<?= installerH((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/_installer/'), '?')) ?>">Recheck</a>
                        <span class="preflight-state"><?= $preflight['ok'] ? 'Ready' : 'Warnings' ?></span>
                    </div>
                </div>
                <div class="preflight-grid">
                    <?php foreach ($preflight['checks'] as $check): ?>
                        <div class="preflight-check <?= $check['ok'] ? '' : 'preflight-check-fail' ?>">
                            <span class="preflight-icon" aria-hidden="true"><?= $check['ok'] ? '✓' : '!' ?></span>
                            <div>
                                <strong><?= installerH($check['label']) ?></strong>
                                <small><?= installerH($check['detail']) ?></small>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (!$preflight['ok']): ?>
                    <p class="preflight-message">These checks are advisory during project creation. The installer will attempt the requested installation and roll back on an actual failure.</p>
                    <div class="preflight-remediation"><strong>Installer maintenance is required</strong><small>The installed application reports the exact failed check. Project creation remains available and rolls back automatically on a real failure; no project-level repair command is required.</small></div>
                <?php endif; ?>
            </div>

            <section class="bridge-prompt" aria-labelledby="bridge-prompt-title">
                <div class="bridge-prompt-heading">
                    <div>
                        <div class="section-kicker">One-time VS Code setup</div>
                        <h2 id="bridge-prompt-title">BuilderX companion</h2>
                        <p>Install this companion once. Every generated project then follows the folder currently open in VS Code automatically; no service, path, group, ACL, or terminal command is required.</p>
                    </div>
                    <a class="button secondary" href="download-codex-bridge.php">Download companion VSIX</a>
                </div>
            </section>

            <?php if ($error !== ''): ?>
                <div class="alert error" role="alert"><?= installerH($error) ?></div>
            <?php endif; ?>

            <?php if ($result): ?>
                <div class="alert success">
                    <strong><?= installerH($result['project_name']) ?> was created.</strong>
                    <div class="success-grid">
                        <p>Folder: <code><?= installerH(basename($result['target_path'])) ?></code></p>
                        <p>Database: <code><?= installerH($result['db_name']) ?></code> (new)</p>
                        <p>DB user: <code><?= installerH($result['db_user']) ?></code></p>
                        <p>DB password: <code>[REDACTED_SECRET]</code> (stored in the generated project configuration)</p>
                        <p>Administrator: <?= !empty($result['admin_created']) ? 'Created ' . installerH($result['admin_login']) . '.' : 'Not created.' ?></p>
                        <p>Install audit: <code><?= installerH((string) ($result['installation_audit_key'] ?? 'checked')) ?></code></p>
                        <p>Frontend build: <code><?= installerH($result['template_check']['entry'] ?? 'checked') ?></code></p>
                        <p>Phase Manager: <?= installerH((string) ($result['phase_counts']['builder_phase'] ?? 0)) ?> phase(s), <?= installerH((string) ($result['phase_counts']['builder_phase_task'] ?? 0)) ?> task(s) seeded.</p>
                    </div>
                    <div class="success-actions">
                        <a class="button" href="<?= installerH($result['admin_url']) ?>">Open Administrator Portal</a>
                        <a class="button secondary" href="<?= installerH($result['phase_url']) ?>">Open Phase Manager</a>
                    </div>
                    <div class="manual-steps"><div class="command-panel"><strong>Installation is complete</strong><small>No post-install terminal command or project-specific bridge path is required. The project uses MySQL for BuilderX AI contexts, jobs, and results; uploaded images remain files under <code>_Document/</code> with only their paths and metadata in MySQL.</small></div></div>
                </div>
            <?php endif; ?>

            <form id="projectInstallForm" method="post" autocomplete="off" data-confirm="install">
                <input type="hidden" name="csrf" value="<?= installerH($_SESSION['builderx_installer_csrf']) ?>">

                <section class="section">
                    <div class="section-head">
                        <div>
                            <div class="section-kicker">Target</div>
                            <h2>Project Details</h2>
                        </div>
                        <p>The folder drives the public path and database name until the database field is changed.</p>
                    </div>
                    <div class="grid">
                        <label>
                            Project Name
                            <input name="project_name" required maxlength="140" value="<?= installerH(postValue('project_name', 'My BuilderX Project')) ?>">
                        </label>
                        <label>
                            Project Folder
                            <input id="targetFolder" name="target_folder" required maxlength="120" pattern="[A-Za-z0-9_]+" value="<?= installerH($defaultFolderName) ?>">
                            <small>Letters, numbers, and underscores only.</small>
                        </label>
                        <label>
                            Public Path
                            <input id="publicPath" name="public_path_display" readonly value="<?= installerH('/' . $defaultFolderName) ?>">
                            <small>Derived from the project folder.</small>
                        </label>
                    </div>
                </section>

                <section class="section">
                    <div class="section-head">
                        <div>
                            <div class="section-kicker">Access</div>
                            <h2>Initial Administrator</h2>
                        </div>
                        <p>Password fields are never restored after validation errors.</p>
                    </div>
                    <div class="grid">
                        <label>
                            Full Name
                            <input name="admin_name" required maxlength="160" value="<?= installerH(postValue('admin_name', 'System Administrator')) ?>">
                        </label>
                        <label>
                            Email
                            <input name="admin_email" type="email" required maxlength="190" value="<?= installerH(postValue('admin_email', 'admin@localhost')) ?>">
                        </label>
                        <label class="full-span">
                            Username
                            <input name="admin_login" required maxlength="80" pattern="[A-Za-z0-9_.@-]+" value="<?= installerH(postValue('admin_login', 'admin')) ?>">
                            <small>Letters, numbers, underscores, dots, at signs, and hyphens only.</small>
                        </label>
                        <label>
                            Password
                            <input id="adminPassword" name="admin_password" type="password" required minlength="<?= INSTALLER_ADMIN_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password">
                            <small>At least <?= INSTALLER_ADMIN_PASSWORD_MIN_LENGTH ?> characters.</small>
                        </label>
                        <label>
                            Confirm Password
                            <input id="adminPasswordConfirm" name="admin_password_confirm" type="password" required minlength="<?= INSTALLER_ADMIN_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password">
                            <small>Repeat the administrator password.</small>
                        </label>
                        <label class="checkbox-card full-span">
                            <input id="showAdministratorPasswords" type="checkbox">
                            <span><strong>Show passwords</strong><small>Use only when nobody else can see this screen.</small></span>
                        </label>
                    </div>
                </section>

                <section class="section">
                    <div class="section-head">
                        <div>
                            <div class="section-kicker">Storage</div>
                            <h2>Project Database</h2>
                        </div>
                        <p>Installer connection: <code><?= installerH(INSTALLER_DB_ADMIN_USER) ?>@<?= installerH(INSTALLER_DB_HOST) ?>:<?= (int) INSTALLER_DB_PORT ?></code></p>
                    </div>
                    <div class="grid">
                        <label>
                            Database Name
                            <input id="dbName" name="db_name" required maxlength="64" value="<?= installerH(postValue('db_name', $defaultDbName)) ?>">
                            <small>Letters, numbers, and underscores only.</small>
                        </label>
                    </div>
                </section>

                <div class="action-bar">
                    <span class="form-progress" id="installProgress" role="status" aria-live="polite"><span class="progress-dot" aria-hidden="true"></span>Installing and verifying the new project. Keep this page open.</span>
                    <button id="createProjectButton" type="submit">Review and Create Project</button>
                </div>
            </form>

            <dialog id="installerConfirmationDialog" aria-labelledby="installer-confirmation-title" aria-describedby="installer-confirmation-detail">
                <div class="dialog-content">
                    <div class="section-kicker">Confirmation required</div>
                    <h2 id="installer-confirmation-title">Confirm installer action</h2>
                    <p id="installer-confirmation-detail">Review the action before it starts.</p>
                    <div class="dialog-summary" id="installerConfirmationSummary"></div>
                    <div class="dialog-actions">
                        <button type="button" class="button secondary" id="cancelInstallerAction">Go Back</button>
                        <button type="button" class="button" id="confirmInstallerAction">Confirm</button>
                    </div>
                </div>
            </dialog>

            <?php if ($error !== ''): ?>
                <dialog id="installerErrorDialog" aria-labelledby="installer-error-title">
                    <div class="dialog-content">
                        <div class="section-kicker">Installation stopped safely</div>
                        <h2 id="installer-error-title">BuilderX was not installed</h2>
                        <p><?= installerH($error) ?></p>
                        <div class="dialog-actions">
                            <button type="button" class="button" id="closeInstallerError">Review the form</button>
                        </div>
                    </div>
                </dialog>
            <?php endif; ?>
        </section>
    </div>
</main>
<script>
    const targetFolderInput = document.getElementById('targetFolder');
    const publicPathInput = document.getElementById('publicPath');
    const dbNameInput = document.getElementById('dbName');
    let databaseNameEdited = dbNameInput.value !== folderToDatabaseName(targetFolderInput.value);

    function folderToPublicPath(value) {
        const folder = String(value || '').replace(/[^A-Za-z0-9_]/g, '_') || 'my_builderx_project';
        return '/' + folder;
    }

    function folderToDatabaseName(value) {
        return String(value || '').replace(/[^A-Za-z0-9_]/g, '_').toLowerCase() || 'builderx_project';
    }

    function syncDerivedFields() {
        publicPathInput.value = folderToPublicPath(targetFolderInput.value);
        if (!databaseNameEdited) {
            dbNameInput.value = folderToDatabaseName(targetFolderInput.value);
        }
    }

    targetFolderInput.addEventListener('input', syncDerivedFields);
    dbNameInput.addEventListener('input', () => {
        databaseNameEdited = dbNameInput.value !== folderToDatabaseName(targetFolderInput.value);
    });
    syncDerivedFields();

    const adminPasswordInput = document.getElementById('adminPassword');
    const adminPasswordConfirmInput = document.getElementById('adminPasswordConfirm');
    const showAdministratorPasswords = document.getElementById('showAdministratorPasswords');

    function validateAdministratorPasswordConfirmation() {
        if (!adminPasswordConfirmInput.value || adminPasswordInput.value === adminPasswordConfirmInput.value) {
            adminPasswordConfirmInput.setCustomValidity('');
            return;
        }
        adminPasswordConfirmInput.setCustomValidity('Passwords do not match.');
    }

    adminPasswordInput.addEventListener('input', validateAdministratorPasswordConfirmation);
    adminPasswordConfirmInput.addEventListener('input', validateAdministratorPasswordConfirmation);
    showAdministratorPasswords.addEventListener('change', () => {
        const inputType = showAdministratorPasswords.checked ? 'text' : 'password';
        adminPasswordInput.type = inputType;
        adminPasswordConfirmInput.type = inputType;
    });

    const confirmationDialog = document.getElementById('installerConfirmationDialog');
    const confirmationDetail = document.getElementById('installer-confirmation-detail');
    const confirmationSummary = document.getElementById('installerConfirmationSummary');
    const cancelInstallerAction = document.getElementById('cancelInstallerAction');
    const confirmInstallerAction = document.getElementById('confirmInstallerAction');
    const installProgress = document.getElementById('installProgress');
    const createProjectButton = document.getElementById('createProjectButton');
    let pendingInstallerForm = null;

    function addConfirmationSummary(label, value) {
        const row = document.createElement('div');
        const strong = document.createElement('strong');
        strong.textContent = label + ': ';
        row.append(strong, document.createTextNode(value));
        confirmationSummary.appendChild(row);
    }

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                form.setAttribute('aria-busy', 'true');
                form.querySelectorAll('button[type="submit"]').forEach((button) => {
                    button.disabled = true;
                });
                if (form.dataset.confirm === 'install') {
                    installProgress.dataset.active = 'true';
                    createProjectButton.textContent = 'Installing…';
                }
                return;
            }

            event.preventDefault();
            pendingInstallerForm = form;
            confirmationSummary.replaceChildren();
            if (form.dataset.confirm === 'install') {
                confirmationDetail.textContent = 'BuilderX will create a new folder and database, then run isolation and web lifecycle checks. A failed installation is rolled back.';
                addConfirmationSummary('Project', form.elements.project_name.value);
                addConfirmationSummary('Folder', form.elements.target_folder.value);
                addConfirmationSummary('Database', form.elements.db_name.value);
                addConfirmationSummary('Administrator', form.elements.admin_login.value);
                confirmInstallerAction.textContent = 'Create and Verify Project';
            }

            if (typeof confirmationDialog.showModal === 'function') {
                confirmationDialog.showModal();
            } else if (window.confirm(confirmationDetail.textContent)) {
                form.dataset.confirmed = 'true';
                form.requestSubmit();
            }
        });
    });

    cancelInstallerAction.addEventListener('click', () => {
        pendingInstallerForm = null;
        confirmationDialog.close();
    });
    confirmInstallerAction.addEventListener('click', () => {
        if (!pendingInstallerForm) return;
        const form = pendingInstallerForm;
        pendingInstallerForm = null;
        confirmationDialog.close();
        form.dataset.confirmed = 'true';
        form.requestSubmit();
    });

    document.querySelectorAll('.copy-command').forEach((button) => {
        button.addEventListener('click', async () => {
            const command = document.getElementById(button.dataset.copyTarget)?.textContent || '';
            try {
                await navigator.clipboard.writeText(command);
                button.textContent = 'Copied';
            } catch (error) {
                button.textContent = 'Select and copy manually';
            }
        });
    });

    const installerErrorDialog = document.getElementById('installerErrorDialog');
    const closeInstallerError = document.getElementById('closeInstallerError');
    if (installerErrorDialog && closeInstallerError) {
        closeInstallerError.addEventListener('click', () => installerErrorDialog.close());
        if (typeof installerErrorDialog.showModal === 'function') {
            installerErrorDialog.showModal();
        }
    }

</script>
</body>
</html>
