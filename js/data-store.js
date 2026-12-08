/**
 * DATA STORE
 * Hydrates the shared in-page dataset (`purokData`) from the selected API and
 * exposes the session/credential helper globals the existing page modules use.
 *
 * The API is the source of truth. Nothing here writes to localStorage; the
 * server-side PHP session owns authentication. `purokData` is kept as the
 * shared read model so the existing renderers do not need to be redesigned.
 */
(function (global) {
  'use strict';

  if (global.AppData) {
    return;
  }

  const Api = global.ApiClient;
  const state = {
    user: null,
    csrf: null,
    users: [],
    admin: null,
    loaded: false,
    error: null,
  };

  function apiReady() {
    return Api && typeof Api.get === 'function';
  }

  function normalizeUser(user) {
    if (!user) return null;
    return {
      id: user.id,
      username: user.username || (user.role === 'admin' ? 'admin' : ''),
      role: user.role || (user.username === 'admin' ? 'admin' : 'bhw'),
      firstName: user.firstName || '',
      middleInitial: user.middleInitial || '',
      lastName: user.lastName || '',
      fullName: user.fullName || '',
      contact: user.contact || '',
      assignedPuroks: Array.isArray(user.assignedPuroks) ? user.assignedPuroks.slice() : [],
      mustChangePassword: !!user.mustChangePassword,
    };
  }

  function hydratePuroks(incoming) {
    const dataset = (typeof purokData !== 'undefined') ? purokData : null;
    if (!dataset) return;
    Object.keys(dataset).forEach(function (key) {
      delete dataset[key];
    });
    Object.keys(incoming || {}).forEach(function (key) {
      dataset[key] = incoming[key];
    });
  }

  function toLegacyUser(user) {
    return {
      id: user.id,
      db_id: user.db_id,
      firstName: user.firstName,
      lastName: user.lastName,
      middleInitial: user.middleInitial,
      contact: user.contact,
      dob: user.dob,
      status: user.status,
      assignedPuroks: Array.isArray(user.assignedPuroks) ? user.assignedPuroks.slice() : [],
      lastLogin: user.lastLogin,
      createdAt: user.createdAt,
    };
  }

  function applyBootstrap(data) {
    state.user = normalizeUser(data && data.user);
    state.csrf = (data && data.csrf) || null;
    state.admin = (data && data.admin) || null;
    state.users = Array.isArray(data && data.users) ? data.users : [];
    state.error = null;
    state.loaded = true;

    if (state.csrf && Api) Api.setCsrfToken(state.csrf);
    hydratePuroks(data && data.puroks);
    global.BHW_CREDENTIALS = state.users.map(toLegacyUser);
  }

  function sessionFromUser(user) {
    if (!user) return null;
    if (user.role === 'admin') {
      return {
        userType: 'admin',
        userId: 'ADMIN',
        userName: 'System Administrator',
        adminUsername: user.username || 'admin',
      };
    }
    const middle = user.middleInitial ? user.middleInitial + '. ' : '';
    return {
      userType: 'bhw',
      userId: user.username,
      userName: `${user.firstName} ${middle}${user.lastName}`.trim(),
      firstName: user.firstName,
      lastName: user.lastName,
      middleInitial: user.middleInitial,
      contact: user.contact,
      assignedPuroks: user.assignedPuroks.slice(),
    };
  }

  async function load() {
    if (!apiReady()) {
      state.loaded = true;
      state.error = new Error('API client is unavailable on this page.');
      return;
    }
    try {
      // /auth/me initializes the CSRF token used by later API writes.
      const me = await Api.get('/auth/me');
      state.csrf = (me && me.csrf) || null;
      if (state.csrf) Api.setCsrfToken(state.csrf);
      state.user = normalizeUser(me && me.user);
      try { sessionStorage.setItem('ebh.role', state.user ? state.user.role : ''); } catch (e) {}

      const data = await Api.get('/bootstrap');
      applyBootstrap(data);
    } catch (err) {
      if (err && err.status === 401) {
        state.user = null;
        state.error = null;
        state.loaded = true;
        try { sessionStorage.removeItem('ebh.role'); } catch (e) {}
        return;
      }
      // Network/server errors must NOT look like an auth failure; pages decide how to surface them.
      state.error = err;
      state.loaded = true;
      console.error('AppData bootstrap failed:', err);
    }
  }

  async function refresh() {
    if (!apiReady()) return null;
    const data = await Api.get('/bootstrap');
    applyBootstrap(data);
    return state;
  }

  const ready = load();
  ready.catch(function () {
    /* modules surface the error; avoid an unhandled rejection */
  });

  /* ------------------------------------------------------------------ */
  /* Legacy session/credential globals used by the existing page modules */
  /* ------------------------------------------------------------------ */

  function getSession() {
    return sessionFromUser(state.user);
  }

  function getCurrentUserName() {
    const session = getSession();
    if (!session) return 'Guest';
    if (session.userType === 'admin') return 'System Administrator';
    return session.userName || 'Guest';
  }

  function getCurrentUserId() {
    const session = getSession();
    return session ? session.userId : null;
  }

  function isLoggedIn() {
    return !!state.user;
  }

  function isAdmin() {
    return !!state.user && state.user.role === 'admin';
  }

  function isBHW() {
    return !!state.user && state.user.role === 'bhw';
  }

  function validateSession(requiredUserType) {
    const session = getSession();
    if (!session) {
      // Only redirect when we definitively know there is no authenticated server user.
      // A transient bootstrap/network error leaves state.user null but should not bounce to login.
      if (state.error) return false;
      global.location.href = 'index.html';
      return false;
    }
    if (requiredUserType && session.userType !== requiredUserType) {
      global.location.href = requiredUserType === 'admin' ? 'home.html' : 'admin.html';
      return false;
    }
    return true;
  }

  function getCurrentUserAssignedPuroks() {
    if (!state.user) return null;
    if (state.user.role === 'admin') return null;
    return state.user.assignedPuroks.slice();
  }

  function getUserById(userId) {
    const id = String(userId || '');
    const legacy = state.users.find(function (u) {
      return String(u.id) === id || String(u.db_id) === id;
    });
    if (legacy) return toLegacyUser(legacy);
    if (state.user && (String(state.user.username) === id || String(state.user.id) === id)) {
      return toLegacyUser(state.user);
    }
    return null;
  }

  function getAssignedPuroks(userId, fallbackKeys) {
    const user = getUserById(userId);
    if (user && Array.isArray(user.assignedPuroks)) return user.assignedPuroks;
    return Array.isArray(fallbackKeys) ? fallbackKeys : [];
  }

  function getUsersByPurokKey(purokKey) {
    return state.users
      .filter(function (u) {
        return Array.isArray(u.assignedPuroks) && u.assignedPuroks.indexOf(purokKey) !== -1;
      })
      .map(toLegacyUser);
  }

  function getPurokBhwNames(purokKey) {
    return getUsersByPurokKey(purokKey).map(function (u) {
      const middle = u.middleInitial ? u.middleInitial + '. ' : '';
      return `${u.firstName} ${middle}${u.lastName}`.trim();
    });
  }

  function generateBHWId() {
    let max = 0;
    state.users.forEach(function (u) {
      const match = String(u.id || '').match(/(\d+)$/);
      if (match) max = Math.max(max, parseInt(match[1], 10));
    });
    return 'bhw' + String(max + 1).padStart(3, '0');
  }

  function generatePassword(firstName, lastName) {
    const base = String(firstName || '') + String(lastName || '');
    return base.toLowerCase().replace(/[^a-z0-9]/g, '') + '123';
  }

  function extendSession() {
    /* Server-side sessions slide on activity; nothing to do client-side. */
  }

  function getSessionTimeRemaining() {
    return 0;
  }

  async function revokeClientSession(client) {
    try {
      const me = await client.get('/auth/me');
      client.setCsrfToken(me && me.csrf);
      await client.post('/auth/logout', {}, { keepalive: true });
    } catch (err) {
      if (!err || err.status !== 401) throw err;
    }
  }

  async function clearSession() {
    const clients = Array.from(new Set([
      global.LegacyApiClient,
      global.LaravelApiClient,
      Api,
    ].filter(function (client) {
      return client && typeof client.get === 'function';
    })));
    const results = await Promise.allSettled(clients.map(revokeClientSession));
    const failures = results
      .filter(function (result) {
        return result.status === 'rejected';
      })
      .map(function (result) {
        return result.reason;
      });

    state.user = null;
    state.csrf = null;
    try { sessionStorage.removeItem('ebh.role'); } catch (e) {}
    state.users = [];
    state.admin = null;
    state.loaded = false;
    try {
      global.localStorage.removeItem('eBarangaySession');
    } catch (err) {
      /* ignore */
    }
    if (failures.length) {
      global.console.error('Unable to revoke every API session during logout.', failures);
      global.alert('Some server sessions could not be revoked. Please close this browser and try again later.');
      return false;
    }
    return true;
  }

  function logout() {
    return clearSession();
  }

  global.AppData = {
    ready: ready,
    refresh: refresh,
    state: state,
    getUser: function () { return state.user; },
    getUsers: function () { return state.users.slice(); },
    clearSession: clearSession,
  };

  global.getSession = getSession;
  global.getCurrentUserName = getCurrentUserName;
  global.getCurrentUserId = getCurrentUserId;
  global.isLoggedIn = isLoggedIn;
  global.isAdmin = isAdmin;
  global.isBHW = isBHW;
  global.validateSession = validateSession;
  global.getCurrentUserAssignedPuroks = getCurrentUserAssignedPuroks;
  global.getUserById = getUserById;
  global.getAssignedPuroks = getAssignedPuroks;
  global.getUsersByPurokKey = getUsersByPurokKey;
  global.getPurokBhwNames = getPurokBhwNames;
  global.generateBHWId = generateBHWId;
  global.generatePassword = generatePassword;
  global.extendSession = extendSession;
  global.getSessionTimeRemaining = getSessionTimeRemaining;
  global.clearSession = clearSession;
  global.logout = logout;
})(window);
