/**
 * LOGIN
 * Authenticates against the PHP API. The server owns the session; on success
 * we only decide which page to open. Forced password changes are completed
 * before any protected page is loaded.
 */
document.addEventListener('DOMContentLoaded', () => {
  const adminModal = document.getElementById('adminModal');
  const btnOpenAdmin = document.getElementById('btnOpenAdmin');
  const btnCancelAdmin = document.getElementById('btnCancelAdmin');
  const loginForm = document.getElementById('loginForm');
  const adminLoginForm = document.getElementById('adminLoginForm');

  function api() {
    return window.ApiClient || null;
  }

  function errorText(err) {
    return api() ? api().errorMessage(err) : (err && err.message) || 'Login failed.';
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

  async function promptNewPassword(currentPassword) {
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
    const me = await api().get('/auth/me');
    api().setCsrfToken(me && me.csrf);
    await api().post('/auth/change-password', {
      current_password: currentPassword,
      new_password: next,
    });
    return true;
  }

  async function login(username, password) {
    const user = await api().post('/auth/login', { username, password });
    if (!user) {
      throw new Error('The server did not return a user.');
    }
    if (user.mustChangePassword) {
      const changed = await promptNewPassword(password);
      if (!changed) {
        await api().post('/auth/logout', {});
        return null;
      }
    }
    return user;
  }

  async function redirectFor(user) {
    if (!user) {
      throw new Error('The server did not return a user.');
    }
    const me = await api().get('/auth/me');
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
      if (!api()) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const usernameInput = loginForm.querySelector('input[type="text"]');
      const passwordInput = loginForm.querySelector('input[type="password"]');
      const username = (usernameInput.value || '').trim();
      const password = passwordInput.value || '';

      setBusy(loginForm, true);
      try {
        const user = await login(username, password);
        if (!user) {
          loginForm.reset();
          return;
        }
        if (user.role === 'admin') {
          // The main form is for BHWs; send admins to the admin panel.
          await redirectFor(user);
          return;
        }
        await redirectFor(user);
      } catch (err) {
        window.alert(errorText(err));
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
      if (!api()) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const adminUsername = document.getElementById('adminUsername').value.trim();
      const adminPassword = document.getElementById('adminPassword').value;

      setBusy(adminLoginForm, true);
      try {
        const user = await login(adminUsername, adminPassword);
        if (!user) {
          adminLoginForm.reset();
          return;
        }
        if (user.role !== 'admin') {
          await api().post('/auth/logout', {});
          window.alert('This account is not an administrator.');
          adminLoginForm.reset();
          return;
        }
        closeAdminModal();
        adminLoginForm.reset();
        await redirectFor(user);
      } catch (err) {
        window.alert(errorText(err));
        adminLoginForm.reset();
      } finally {
        setBusy(adminLoginForm, false);
      }
    });
  }
});
