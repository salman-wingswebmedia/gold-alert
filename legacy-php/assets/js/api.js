(function () {
  window.AurumApi = {
    async request(route, options = {}) {
      const method = (options.method || 'GET').toUpperCase();
      const headers = {
        'Accept': 'application/json',
        ...(options.headers || {}),
      };
      if (method !== 'GET' && method !== 'HEAD') {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-Token'] = window.APP_CSRF || '';
      }
      const url = 'api.php?route=' + encodeURIComponent(route) + (options.query ? '&' + options.query : '');
      const res = await fetch(url, {
        method,
        headers,
        body: options.body ? JSON.stringify(options.body) : undefined,
        credentials: 'same-origin',
      });
      const text = await res.text();
      let data = {};
      try {
        data = text ? JSON.parse(text) : {};
      } catch (e) {
        throw new Error('Invalid server response (' + res.status + ')');
      }
      if (res.status === 401) {
        window.location.reload();
        return null;
      }
      if (!res.ok || data.ok === false) {
        throw new Error(data.error || ('Request failed (' + res.status + ')'));
      }
      return data;
    },

    get(route, params = {}) {
      const usp = new URLSearchParams();
      Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') usp.append(k, String(v));
      });
      return this.request(route, { method: 'GET', query: usp.toString() });
    },

    post(route, body = {}) {
      return this.request(route, { method: 'POST', body });
    }
  };
})();
