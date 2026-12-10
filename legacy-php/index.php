<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Security;
use App\Services\InstallerService;

// Auto-initialize schema & seed demo dataset on first visit
try {
    InstallerService::ensureInstalled();
} catch (\Throwable $e) {
    http_response_code(500);
    echo '<!doctype html><html><body style="font-family:sans-serif;background:#0b0f17;color:#f8fafc;padding:40px">
          <h2>Database Initialization Error</h2>
          <p>' . e($e->getMessage()) . '</p>
          <p>Ensure XAMPP MariaDB is running and check <code>config/config.php</code>.</p>
          </body></html>';
    exit;
}

$csrfToken = Security::csrfToken();
$user = Auth::user();

if (!$user) {
    $pendingMfa = Auth::hasPendingMfa();
    require BASE_PATH . '/views/login.php';
    exit;
}

require BASE_PATH . '/views/app.php';
