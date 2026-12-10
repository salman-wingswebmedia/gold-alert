<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\DealsController;
use App\Controllers\PricingController;
use App\Core\Security;

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = trim((string)($_GET['route'] ?? ''), '/');

if ($route === '' && !empty($_SERVER['PATH_INFO'])) {
    $route = trim((string)$_SERVER['PATH_INFO'], '/');
}

// Enforce CSRF token on all state-changing HTTP requests
if ($method !== 'GET' && $method !== 'HEAD') {
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    if (!Security::verifyCsrf(is_string($csrf) ? $csrf : null)) {
        jsonResponse(['ok' => false, 'error' => 'Invalid or expired security token. Please refresh the page.'], 419);
    }
}

try {
    // Authentication routes
    if ($route === 'auth/login' && $method === 'POST') {
        AuthController::login();
    }
    if ($route === 'auth/mfa' && $method === 'POST') {
        AuthController::verifyMfa();
    }
    if ($route === 'auth/logout' && $method === 'POST') {
        AuthController::logout();
    }
    if ($route === 'auth/me' && $method === 'GET') {
        AuthController::me();
    }
    if ($route === 'auth/mfa/setup' && $method === 'POST') {
        AuthController::setupMfa();
    }
    if ($route === 'auth/mfa/confirm' && $method === 'POST') {
        AuthController::confirmMfa();
    }
    if ($route === 'auth/mfa/disable' && $method === 'POST') {
        AuthController::disableMfa();
    }
    if ($route === 'auth/password' && $method === 'POST') {
        AuthController::changePassword();
    }

    // Dashboard & Module B Pricing routes
    if ($route === 'dashboard/overview' && $method === 'GET') {
        PricingController::overview();
    }
    if ($route === 'pricing' && $method === 'GET') {
        PricingController::index();
    }
    if ($route === 'pricing/refresh' && $method === 'POST') {
        PricingController::refresh();
    }
    if ($route === 'pricing/recalculate' && $method === 'POST') {
        PricingController::recalculateDeals();
    }
    if ($route === 'pricing/simulate-calc' && $method === 'POST') {
        PricingController::quickCalculate();
    }

    // Module A Deals & Manual Verification routes
    if ($route === 'deals' && $method === 'GET') {
        DealsController::index();
    }
    if (preg_match('#^deals/(\d+)$#', $route, $m) && $method === 'GET') {
        DealsController::show((int)$m[1]);
    }
    if (preg_match('#^deals/(\d+)/override$#', $route, $m) && $method === 'POST') {
        DealsController::override((int)$m[1]);
    }
    if (preg_match('#^deals/(\d+)/workflow$#', $route, $m) && $method === 'POST') {
        DealsController::updateWorkflow((int)$m[1]);
    }
    if (preg_match('#^deals/(\d+)/alert-test$#', $route, $m) && $method === 'POST') {
        DealsController::sendAlert((int)$m[1]);
    }

    // Refiners & Thresholds
    if ($route === 'refiners' && $method === 'GET') {
        AdminController::refinersIndex();
    }
    if ($route === 'refiners/rules' && $method === 'POST') {
        AdminController::saveRefinerRules();
    }
    if ($route === 'refiners/thresholds' && $method === 'POST') {
        AdminController::saveThresholds();
    }

    // Sources, Polling & Partner Feed Imports
    if ($route === 'sources' && $method === 'GET') {
        AdminController::sourcesIndex();
    }
    if (preg_match('#^sources/(\d+)/toggle$#', $route, $m) && $method === 'POST') {
        AdminController::toggleSource((int)$m[1]);
    }
    if (preg_match('#^sources/(\d+)/config$#', $route, $m) && $method === 'POST') {
        AdminController::updateSourceConfig((int)$m[1]);
    }
    if ($route === 'sources/poll' && $method === 'POST') {
        AdminController::pollSources();
    }
    if ($route === 'sources/import-feed' && $method === 'POST') {
        AdminController::importPartnerFeed();
    }

    // Alerts & Integration Secrets
    if ($route === 'alerts' && $method === 'GET') {
        AdminController::alertsIndex();
    }
    if ($route === 'alerts/test-telegram' && $method === 'POST') {
        AdminController::testTelegram();
    }
    if ($route === 'settings/integrations' && $method === 'POST') {
        AdminController::saveIntegrations();
    }

    // Users & Audit Logs
    if ($route === 'users' && $method === 'GET') {
        AdminController::usersIndex();
    }
    if ($route === 'users' && $method === 'POST') {
        AdminController::createUser();
    }
    if (preg_match('#^users/(\d+)$#', $route, $m) && $method === 'POST') {
        AdminController::updateUser((int)$m[1]);
    }

    jsonResponse(['ok' => false, 'error' => 'Endpoint not found: ' . $route], 404);
} catch (\Throwable $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
