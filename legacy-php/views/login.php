<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign In • AurumDesk Arbitrage &amp; Pricing</title>
  <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-body">
  <div class="auth-shell">
    <div class="auth-brand">
      <div class="brand-badge">Au</div>
      <div>
        <h1>AurumDesk</h1>
        <p>Private Staff Gold Arbitrage &amp; Dynamic Metals Pricing Desk</p>
      </div>
    </div>

    <div class="auth-card">
      <div id="login-step" class="<?= $pendingMfa ? 'hidden' : '' ?>">
        <h2>Staff Portal Sign In</h2>
        <p class="muted">Role-based access • TOTP MFA ready • Encrypted API vault</p>

        <form id="login-form" class="stack-md">
          <div class="field">
            <label for="login-email">Work Email</label>
            <input id="login-email" type="email" required autocomplete="username" placeholder="admin@aurumdesk.local">
          </div>
          <div class="field">
            <label for="login-password">Password</label>
            <input id="login-password" type="password" required autocomplete="current-password" placeholder="••••••••••••">
          </div>
          <div id="login-error" class="alert alert-danger hidden"></div>
          <button type="submit" class="btn btn-gold btn-block" id="login-btn">Sign In</button>
        </form>

        <div class="demo-box">
          <div class="demo-box-title">Local Demo Accounts</div>
          <div class="demo-creds">
            <button type="button" class="chip-btn" data-fill-email="admin@aurumdesk.local" data-fill-pass="AurumAdmin!2026">
              Admin: <code>admin@aurumdesk.local</code>
            </button>
            <button type="button" class="chip-btn" data-fill-email="staff@aurumdesk.local" data-fill-pass="AurumStaff!2026">
              Staff: <code>staff@aurumdesk.local</code>
            </button>
          </div>
          <p class="tiny muted">Click a role chip to autofill credentials (password: <code>AurumAdmin!2026</code> / <code>AurumStaff!2026</code>).</p>
        </div>
      </div>

      <div id="mfa-step" class="<?= $pendingMfa ? '' : 'hidden' ?>">
        <h2>Two-Factor Verification</h2>
        <p class="muted">Enter the 6-digit code from your Authenticator app or an 8-character backup recovery code.</p>

        <form id="mfa-form" class="stack-md">
          <div class="field">
            <label for="mfa-code">Authenticator / Recovery Code</label>
            <input id="mfa-code" type="text" required autocomplete="one-time-code" placeholder="123456 or ABCD-1234" class="mono-input">
          </div>
          <div id="mfa-error" class="alert alert-danger hidden"></div>
          <button type="submit" class="btn btn-gold btn-block" id="mfa-btn">Verify &amp; Enter Dashboard</button>
          <button type="button" class="btn btn-ghost btn-block" id="mfa-back-btn">Back to Password Sign In</button>
        </form>
      </div>
    </div>

    <div class="auth-footer">
      <span>Compliance Notice: Decision-support platform only. Physical fineness testing required prior to purchase.</span>
    </div>
  </div>

  <script>
    window.APP_CSRF = <?= json_encode($csrfToken) ?>;
    document.querySelectorAll('[data-fill-email]').forEach((btn) => {
      btn.addEventListener('click', () => {
        document.getElementById('login-email').value = btn.dataset.fillEmail;
        document.getElementById('login-password').value = btn.dataset.fillPass;
      });
    });

    const showErr = (id, msg) => {
      const el = document.getElementById(id);
      el.textContent = msg;
      el.classList.remove('hidden');
    };

    document.getElementById('login-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      document.getElementById('login-error').classList.add('hidden');
      const btn = document.getElementById('login-btn');
      btn.disabled = true;
      btn.textContent = 'Signing in...';
      try {
        const res = await fetch('api.php?route=auth/login', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.APP_CSRF },
          body: JSON.stringify({
            email: document.getElementById('login-email').value,
            password: document.getElementById('login-password').value
          })
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          showErr('login-error', data.error || 'Login failed');
        } else if (data.mfa_required) {
          document.getElementById('login-step').classList.add('hidden');
          document.getElementById('mfa-step').classList.remove('hidden');
          document.getElementById('mfa-code').focus();
        } else {
          window.location.reload();
        }
      } catch (err) {
        showErr('login-error', 'Network error while signing in.');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Sign In';
      }
    });

    document.getElementById('mfa-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      document.getElementById('mfa-error').classList.add('hidden');
      const btn = document.getElementById('mfa-btn');
      btn.disabled = true;
      try {
        const res = await fetch('api.php?route=auth/mfa', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.APP_CSRF },
          body: JSON.stringify({ code: document.getElementById('mfa-code').value })
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          showErr('mfa-error', data.error || 'MFA failed');
        } else {
          window.location.reload();
        }
      } catch (err) {
        showErr('mfa-error', 'Network error during MFA verification.');
      } finally {
        btn.disabled = false;
      }
    });

    document.getElementById('mfa-back-btn').addEventListener('click', () => {
      document.getElementById('mfa-step').classList.add('hidden');
      document.getElementById('login-step').classList.remove('hidden');
    });
  </script>
</body>
</html>
