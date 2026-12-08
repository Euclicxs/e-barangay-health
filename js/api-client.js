/**
 * API CLIENT
 * Thin fetch wrapper for the e-Barangay Health APIs.
 *
 * - Same-origin legacy API and credentialed Laravel API clients
 * - JSON request/response envelopes: { ok, data, meta? } / { ok:false, error }
 * - CSRF token sent as X-CSRF-Token on every state-changing request
 * - Errors surface as ApiError with status/code/details so callers can show
 *   a real message instead of a fake success alert.
 */
(function (global) {
  'use strict';

  if (global.ApiClient && global.LaravelApiClient) {
    return;
  }

  function resolveLegacyBase() {
    // Prefer the URL this script was loaded from: <app>/js/api-client.js
    // => <app>/backend/public/api. Fall back to the relative path used by pages.
    try {
      const script = document.currentScript;
      if (script && script.src) {
        return new URL('../backend/public/api', script.src).href.replace(/\/$/, '');
      }
    } catch (err) {
      /* ignore and use fallback */
    }
    return '../backend/public/api';
  }

  class ApiError extends Error {
    constructor(message, status, code, details) {
      super(message || 'Request failed.');
      this.name = 'ApiError';
      this.status = status || 0;
      this.code = code || 'REQUEST_FAILED';
      this.details = details || null;
    }
  }

  function createClient(baseUrl, credentials) {
    let csrfToken = null;

    function setCsrfToken(token) {
      csrfToken = token || null;
    }

    function getCsrfToken() {
      return csrfToken;
    }

    async function request(method, path, body, options) {
      const opts = options || {};
      const upper = String(method || 'GET').toUpperCase();
      const headers = { Accept: 'application/json' };

      let payload;
      if (body !== undefined && body !== null) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
      }

      if (csrfToken && upper !== 'GET' && upper !== 'HEAD' && upper !== 'OPTIONS') {
        headers['X-CSRF-Token'] = csrfToken;
      }

      let response;
      try {
        response = await global.fetch(baseUrl + path, {
          method: upper,
          headers,
          credentials,
          body: payload,
          keepalive: !!opts.keepalive,
        });
      } catch (err) {
        throw new ApiError(
          'Unable to reach the server. Check that Apache and MariaDB are running.',
          0,
          'NETWORK_ERROR'
        );
      }

      let json = null;
      try {
        json = await response.json();
      } catch (err) {
        json = null;
      }

      if (!response.ok || (json && json.ok === false)) {
        const error = (json && json.error) || {};
        throw new ApiError(
          error.message || `Request failed (HTTP ${response.status}).`,
          response.status,
          error.code || 'HTTP_ERROR',
          error.details || null
        );
      }

      return json || { ok: true, data: null };
    }

    async function get(path, options) {
      const json = await request('GET', path, undefined, options);
      return json.data;
    }

    async function post(path, body, options) {
      const json = await request('POST', path, body, options);
      return json.data;
    }

    async function put(path, body, options) {
      const json = await request('PUT', path, body, options);
      return json.data;
    }

    async function del(path, options) {
      const json = await request('DELETE', path, undefined, options);
      return json.data;
    }

    return {
      baseUrl,
      ApiError,
      request,
      get,
      post,
      put,
      del,
      setCsrfToken,
      getCsrfToken,
      errorMessage,
    };
  }

  function errorMessage(err) {
    if (!err) return 'An unexpected error occurred.';
    if (err instanceof ApiError) {
      if (err.code === 'VALIDATION_ERROR' && err.details && typeof err.details === 'object') {
        const first = Object.values(err.details)[0];
        if (first) return String(first);
      }
      return err.message;
    }
    return err.message || String(err);
  }

  function resolveLaravelBase() {
    try {
      const script = document.currentScript;
      if (script) {
        if (script.dataset.laravelBase) return script.dataset.laravelBase.replace(/\/$/, '');
        if (script.dataset.laravelPort) {
          return `${global.location.protocol}//${global.location.hostname}:${script.dataset.laravelPort}/api`;
        }
        if (script.src) {
          // XAMPP split: Apache on :80 runs PHP 8.2 (static pages + legacy API),
          // while Laravel 13 needs PHP 8.3 and is served on :8081
          // (see conf/extra/httpd-php83-laravel.conf). Pointing Laravel calls at
          // the same-origin :80 path fatals with a PHP version error, so default
          // to the :8081 API unless the page itself is already served from there.
          // Cookies ignore ports, so the Laravel session cookie still applies.
          if (global.location.port === '8081') {
            return new URL('../backend/laravel/public/api', script.src).href.replace(/\/$/, '');
          }
          return `${global.location.protocol}//${global.location.hostname}:8081/api`;
        }
      }
    } catch (err) {
      /* ignore and use fallback */
    }
    if (global.location.port !== '8081') {
      return `${global.location.protocol}//${global.location.hostname}:8081/api`;
    }
    return new URL('../backend/laravel/public/api', global.location.href).href.replace(/\/$/, '');
  }

  const legacyBase = resolveLegacyBase();
  const script = document.currentScript;
  const laravelBase = resolveLaravelBase();

  global.LaravelApiClient = global.LaravelApiClient
    || createClient(laravelBase, 'include');
  global.LegacyApiClient = global.LegacyApiClient
    || createClient(legacyBase, 'same-origin');
  global.ApiClient = script && script.dataset.api === 'laravel'
    ? global.LaravelApiClient
    : global.LegacyApiClient;
})(window);
