/**
 * LOGIN
 * Authenticates BHWs against both APIs and admins against Laravel. Each
 * server owns its session; forced password changes happen before redirect.
 */
document.addEventListener('DOMContentLoaded', () => {
  const adminModal = document.getElementById('adminModal');
  const btnOpenAdmin = document.getElementById('btnOpenAdmin');
  const btnCancelAdmin = document.getElementById('btnCancelAdmin');
  const loginForm = document.getElementById('loginForm');
  const adminLoginForm = document.getElementById('adminLoginForm');

  function api(client) {
    return client || window.ApiClient || null;
  }

  function errorText(err, client) {
    const clientApi = api(client);
    return clientApi ? clientApi.errorMessage(err) : (err && err.message) || 'Login failed.';
  }

  function setBusy(form, busy) {
    if (!form) return;
    const button = form.querySelector('button[type="submit"]');
    if (button) {
      button.disabled = busy;
      button.dataset.label = button.dataset.label || button.textContent;
      button.textContent = busy ? 'PLEASE WAIT…' : button.dataset.label;
    }
  }

  async function promptNewPassword(currentPassword, client) {
    const clientApi = api(client);
    const next = window.prompt(
      'This account must set a new password before continuing.\n\nEnter a new password (at least 8 characters):'
    );
    if (next === null) return false;
    if (next.length < 8) {
      window.alert('The new password must be at least 8 characters.');
      return false;
    }
    const confirm = window.prompt('Confirm the new password:');
    if (confirm !== next) {
      window.alert('The passwords do not match. Please try again.');
      return false;
    }
    // /auth/me is reachable while the forced-change flag is set and returns
    // the CSRF token required for the password update.
    const me = await clientApi.get('/auth/me');
    clientApi.setCsrfToken(me && me.csrf);
    await clientApi.post('/auth/change-password', {
      current_password: currentPassword,
      new_password: next,
    });
    return true;
  }

  async function logout(client) {
    const clientApi = api(client);
    try {
      const me = await clientApi.get('/auth/me');
      clientApi.setCsrfToken(me && me.csrf);
      await clientApi.post('/auth/logout', {});
    } catch (err) {
      if (!err || err.status !== 401) throw err;
    }
  }

  async function logoutAll(clients) {
    const uniqueClients = Array.from(new Set(clients.filter(Boolean)));
    const results = await Promise.allSettled(uniqueClients.map(logout));
    const failed = results.find((result) => result.status === 'rejected');
    if (failed) throw failed.reason;
  }

  async function login(username, password, client, deferPasswordChange) {
    const clientApi = api(client);
    const user = await clientApi.post('/auth/login', { username, password });
    if (!user) {
      throw new Error('The server did not return a user.');
    }
    if (user.mustChangePassword && !deferPasswordChange) {
      const changed = await promptNewPassword(password, clientApi);
      if (!changed) {
        await logout(clientApi);
        return null;
      }
    }
    return user;
  }

  async function redirectFor(user, client) {
    if (!user) {
      throw new Error('The server did not return a user.');
    }
    const me = await api(client).get('/auth/me');
    const serverUser = me && me.user;
    if (!serverUser || serverUser.id !== user.id) {
      throw new Error('The login session could not be verified. Please log in again.');
    }
    if (serverUser.role !== user.role) {
      throw new Error('The authenticated role changed unexpectedly.');
    }
    const target = serverUser.role === 'admin'
      ? '/e-barangay-health/html/admin.html'
      : '/e-barangay-health/html/home.html?v=20261125c';
    window.location.assign(target);
  }

  // Open Admin Modal
  if (btnOpenAdmin && adminModal) {
    btnOpenAdmin.addEventListener('click', (e) => {
      e.preventDefault();
      adminModal.style.display = 'flex';
    });
  }

  const closeAdminModal = () => {
    if (adminModal) adminModal.style.display = 'none';
  };

  if (btnCancelAdmin) btnCancelAdmin.addEventListener('click', closeAdminModal);

  window.addEventListener('click', (e) => {
    if (e.target === adminModal) {
      closeAdminModal();
    }
  });

  // BHW Login
  if (loginForm) {
    loginForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const legacyApi = api();
      if (!legacyApi) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const usernameInput = loginForm.querySelector('input[type="text"]');
      const passwordInput = loginForm.querySelector('input[type="password"]');
      const username = (usernameInput.value || '').trim();
      const password = passwordInput.value || '';

      setBusy(loginForm, true);
      try {
        const user = await login(username, password, legacyApi, true);
        if (!user) {
          loginForm.reset();
          return;
        }
        if (user.role === 'admin') {
          const adminApi = window.LaravelApiClient;
          if (!adminApi) {
            await logout(legacyApi);
            throw new Error('The Laravel API client failed to load. Please refresh the page.');
          }
          await logout(legacyApi);
          const adminUser = await login(username, password, adminApi);
          if (!adminUser) {
            loginForm.reset();
            return;
          }
          if (adminUser.role !== 'admin') {
            await logout(adminApi);
            throw new Error('This account is not an administrator.');
          }
          await redirectFor(adminUser, adminApi);
          return;
        }

        const laravelApi = window.LaravelApiClient;
        if (!laravelApi) {
          await logout(legacyApi);
          throw new Error('The Laravel API client failed to load. Please refresh the page.');
        }

        let laravelUser;
        try {
          laravelUser = await login(username, password, laravelApi, true);
        } catch (err) {
          await logout(legacyApi);
          throw err;
        }

        if (laravelUser.role !== 'bhw' || laravelUser.id !== user.id) {
          await logoutAll([legacyApi, laravelApi]);
          throw new Error('The legacy and Laravel accounts do not match. Please contact an administrator.');
        }

        if (user.mustChangePassword || laravelUser.mustChangePassword) {
          try {
            const changed = await promptNewPassword(password, legacyApi);
            if (!changed) {
              await logoutAll([legacyApi, laravelApi]);
              loginForm.reset();
              return;
            }
          } catch (err) {
            await logoutAll([legacyApi, laravelApi]);
            throw err;
          }
        }
        await redirectFor(user, legacyApi);
      } catch (err) {
        window.alert(errorText(err, legacyApi));
        loginForm.reset();
      } finally {
        setBusy(loginForm, false);
      }
    });
  }

  // Admin Login
  if (adminLoginForm) {
    adminLoginForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const adminApi = window.LaravelApiClient;
      if (!adminApi) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const adminUsername = document.getElementById('adminUsername').value.trim();
      const adminPassword = document.getElementById('adminPassword').value;

      setBusy(adminLoginForm, true);
      try {
        const user = await login(adminUsername, adminPassword, adminApi);
        if (!user) {
          adminLoginForm.reset();
          return;
        }
        if (user.role !== 'admin') {
          await logout(adminApi);
          window.alert('This account is not an administrator.');
          adminLoginForm.reset();
          return;
        }
        closeAdminModal();
        adminLoginForm.reset();
        await redirectFor(user, adminApi);
      } catch (err) {
        window.alert(errorText(err, adminApi));
        adminLoginForm.reset();
      } finally {
        setBusy(adminLoginForm, false);
      }
    });
  }
});
