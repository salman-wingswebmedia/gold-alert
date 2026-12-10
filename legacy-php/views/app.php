<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>AurumDesk • Gold Arbitrage &amp; Dynamic Metals Pricing</title>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
  <div class="app-layout" id="app-layout">
    <aside class="sidebar" id="sidebar">
      <div class="sidebar-header">
        <div class="brand-row">
          <div class="brand-badge">Au</div>
          <div>
            <div class="brand-title">AurumDesk</div>
            <div class="brand-sub">Bullion Arbitrage Desk</div>
          </div>
        </div>
        <button class="icon-btn mobile-only" id="close-sidebar-btn" aria-label="Close menu">&times;</button>
      </div>

      <nav class="sidebar-nav" id="sidebar-nav">
        <button class="nav-item active" data-view="overview">
          <span class="nav-dot"></span> Overview Desk
        </button>
        <button class="nav-item" data-view="deals">
          <span class="nav-dot"></span> Live Arbitrage Deals
        </button>
        <button class="nav-item" data-view="pricing">
          <span class="nav-dot"></span> Metals &amp; FX Engine
        </button>
        <button class="nav-item" data-view="review">
          <span class="nav-dot"></span> Watchlist &amp; Review
        </button>
        <button class="nav-item" data-view="refiners">
          <span class="nav-dot"></span> Refiners &amp; Thresholds
        </button>
        <button class="nav-item" data-view="sources">
          <span class="nav-dot"></span> Sources &amp; API Logs
        </button>
        <button class="nav-item" data-view="alerts">
          <span class="nav-dot"></span> Alerts &amp; Integrations
        </button>
        <?php if ($user['role'] === 'admin'): ?>
        <button class="nav-item" data-view="users">
          <span class="nav-dot"></span> Users, MFA &amp; Audit
        </button>
        <?php endif; ?>
      </nav>

      <div class="sidebar-footer">
        <div class="user-card">
          <div class="user-meta">
            <div class="user-name"><?= e($user['name']) ?></div>
            <div class="user-role">
              <span class="badge <?= $user['role'] === 'admin' ? 'badge-gold' : 'badge-slate' ?>"><?= strtoupper(e($user['role'])) ?></span>
              <span class="badge <?= $user['mfa_enabled'] ? 'badge-green' : 'badge-amber' ?>">
                <?= $user['mfa_enabled'] ? 'MFA ON' : 'MFA OFF' ?>
              </span>
            </div>
          </div>
          <div class="user-actions">
            <button class="btn btn-xs btn-ghost" id="open-my-security-btn">Security / 2FA</button>
            <button class="btn btn-xs btn-ghost" id="logout-btn">Sign Out</button>
          </div>
        </div>
      </div>
    </aside>

    <div class="main-wrap">
      <header class="topbar">
        <div class="topbar-left">
          <button class="icon-btn mobile-only" id="open-sidebar-btn" aria-label="Open menu">&#9776;</button>
          <div>
            <h2 id="page-title" class="page-title">Overview Desk</h2>
            <div id="rate-ticker-bar" class="ticker-bar">Loading live bullion rates...</div>
          </div>
        </div>
        <div class="topbar-actions">
          <button class="btn btn-sm btn-ghost" id="toggle-theme-btn" title="Toggle Daylight / Obsidian Theme">Theme</button>
          <button class="btn btn-sm btn-outline" id="global-refresh-rates-btn">Refresh Spot</button>
          <button class="btn btn-sm btn-gold" id="global-poll-btn">Poll Sources</button>
        </div>
      </header>

      <main class="content-area" id="content-area">
        <div class="loading-state">Initializing AurumDesk platform...</div>
      </main>
    </div>
  </div>

  <!-- Modal / Drawer Container -->
  <div class="modal-backdrop hidden" id="modal-backdrop">
    <div class="modal-dialog" id="modal-dialog">
      <div class="modal-header">
        <h3 id="modal-title">Details</h3>
        <button class="icon-btn" id="modal-close-btn">&times;</button>
      </div>
      <div class="modal-body" id="modal-body"></div>
    </div>
  </div>

  <!-- Toast Notifications -->
  <div class="toast-stack" id="toast-stack"></div>

  <script>
    window.APP_CSRF = <?= json_encode($csrfToken) ?>;
    window.APP_USER = <?= json_encode($user) ?>;
  </script>
  <script src="assets/js/api.js"></script>
  <script src="assets/js/app.js"></script>
</body>
</html>
