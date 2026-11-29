/**
 * API CLIENT
 * Thin fetch wrapper for the e-Barangay Health PHP API.
 *
 * - Same-origin session cookie (credentials: 'same-origin')
 * - JSON request/response envelopes: { ok, data, meta? } / { ok:false, error }
 * - CSRF token sent as X-CSRF-Token on every state-changing request
 * - Errors surface as ApiError with status/code/details so callers can show
 *   a real message instead of a fake success alert.
 */
(function (global) {
  'use strict';

  if (global.ApiClient) {
    return;
  }

  function resolveBase() {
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

  const BASE = resolveBase();
  let csrfToken = null;

  class ApiError extends Error {
    constructor(message, status, code, details) {
      super(message || 'Request failed.');
      this.name = 'ApiError';
      this.status = status || 0;
      this.code = code || 'REQUEST_FAILED';
      this.details = details || null;
    }
  }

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
      response = await global.fetch(BASE + path, {
        method: upper,
        headers,
        credentials: 'same-origin',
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

  global.ApiClient = {
    baseUrl: BASE,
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
})(window);
