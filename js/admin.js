document.addEventListener('DOMContentLoaded', async () => {
  const escapeHtml = window.escapeHtml;
  // Wait for the API-backed dataset (non-fatal on network errors; auth is checked below).
  if (window.AppData && typeof window.AppData.ready === 'function') {
    try { await window.AppData.ready; } catch (err) { console.error('Unable to load data from the server:', err); }
  }

  // Validate admin session. Redirect ONLY on confirmed 401/unauthorized.
  try {
    const me = await (window.ApiClient ? window.ApiClient.get('/auth/me') : Promise.reject(new Error('API unavailable')));
    if (!me || !me.user) { window.location.href = 'index.html'; return; }
    if (me.user.role !== 'admin') { window.location.href = me.user.role === 'bhw' ? 'home.html' : 'index.html'; return; }
    if (window.AppData && typeof window.AppData.refresh === 'function') { try { await window.AppData.refresh(); } catch (e) { if (e && e.status === 401) { window.location.href='index.html'; return; } console.error(e); } }
  } catch (err) {
    if (err && err.status === 401) { window.location.href = 'index.html'; return; }
    console.error('Unable to verify admin session:', err);
    window.alert((window.ApiClient && window.ApiClient.errorMessage) ? window.ApiClient.errorMessage(err) : 'Unable to verify session. Please check the server connection.');
    return;
  }

  // Update admin profile information
  function updateAdminProfile() {
    const session = getSession();
    if (!session) return;

    const userName = getCurrentUserName() || 'System Administrator';
    const nameEl = document.getElementById('userNameDisplay') || document.getElementById('adminUserName');
    const roleEl = document.getElementById('userRoleDisplay') || document.getElementById('adminUserRole');
    const avatarEl = document.getElementById('userAvatar');

    if (nameEl) nameEl.textContent = userName;
    if (roleEl) roleEl.textContent = 'Admin Access';
    if (avatarEl) avatarEl.textContent = (userName.charAt(0) || 'A').toUpperCase();
  }

  // BHW accounts are hydrated by data-store.js from the API.
  const initialUsers = (typeof BHW_CREDENTIALS !== 'undefined')
    ? BHW_CREDENTIALS
    : (window.BHW_CREDENTIALS || []);
  let bhwUsers = initialUsers;

  function api() {
    return window.ApiClient || null;
  }

  function reloadUsersFromStore() {
    bhwUsers = (typeof BHW_CREDENTIALS !== 'undefined')
      ? BHW_CREDENTIALS
      : (window.BHW_CREDENTIALS || []);
    return bhwUsers;
  }

  async function refreshAdminData() {
    if (window.AppData && typeof window.AppData.refresh === 'function') {
      await window.AppData.refresh();
    }
    await refreshLoginHistory();
    reloadUsersFromStore();
    populatePurokMasterFilter();
    updateStats();
    filterUsers();
  }

  async function refreshAuditTrail() {
    if (!api()) return;
    const action = document.getElementById('auditActionFilter')?.value || '';
    try {
      const query = action ? '?action=' + encodeURIComponent(action) : '?per_page=200';
      const result = await api().get('/audit-logs' + query);
      const rows = Array.isArray(result) ? result : (result.rows || []);
      const tbody = document.getElementById('auditTrailTableBody');
      if (!tbody) return;
      tbody.innerHTML = rows.length ? '' : '<tr><td colspan="6">No audit records match the selected filter.</td></tr>';
      rows.forEach(row => {
        const tr = document.createElement('tr');
        tr.innerHTML =
          `<td>${escapeHtml(row.created_at || '')}</td>` +
          `<td>${escapeHtml(row.username || 'System')}</td>` +
          `<td>${escapeHtml(row.actor_role || '—')}</td>` +
          `<td>${escapeHtml(row.action || '')}</td>` +
          `<td>${escapeHtml(row.entity_type || '')}</td>` +
          `<td>${escapeHtml(row.record_identifier || (row.entity_id ?? '—'))}</td>`;
        tbody.appendChild(tr);
      });
    } catch (err) {
      const tbody = document.getElementById('auditTrailTableBody');
      if (tbody) tbody.innerHTML = '<tr><td colspan="6">Unable to load audit records.</td></tr>';
    }
  }

  let loginHistory = [];

  async function refreshLoginHistory() {
    if (!api()) return;
    try {
      const rows = await api().get('/login-attempts?per_page=100');
      loginHistory = (Array.isArray(rows) ? rows : []).map(function (row) {
        return {
          timestamp: row.created_at,
          userId: row.username_attempted || 'Unknown',
          userName: row.username_attempted || 'Unknown',
          status: row.status === 'success' ? 'success' : 'failed'
        };
      });
      const historyTable = document.getElementById('historyTableBody');
      if (historyTable && typeof renderLoginHistory === 'function') {
        renderLoginHistory();
      }
    } catch (err) {
      loginHistory = [];
    }
  }

  // DOM Elements
  const usersTableBody = document.getElementById('usersTableBody');
  const historyTableBody = document.getElementById('historyTableBody');
  const userModal = document.getElementById('userModal');
  const deleteModal = document.getElementById('deleteModal');
  const userForm = document.getElementById('userForm');
  const searchUsers = document.getElementById('searchUsers');
  const filterStatus = document.getElementById('filterStatus');
  const historyFilter = document.getElementById('historyFilter');
  const btnAddUser = document.getElementById('btnAddUser');
  const btnCloseUserModal = document.getElementById('btnCloseUserModal');
  const btnCancelUserModal = document.getElementById('btnCancelUserModal');
  const btnCloseDeleteModal = document.getElementById('btnCloseDeleteModal');
  const btnCancelDeleteModal = document.getElementById('btnCancelDeleteModal');
  const btnConfirmDelete = document.getElementById('btnConfirmDelete');
  const logoutBtn = document.getElementById('logoutButton') || document.querySelector('.btn-logout');

  let currentDeleteUserId = null;

  // Navigation
  const navLinks = document.querySelectorAll('.nav-link');
  const contentSections = document.querySelectorAll('.content-section');

  // Show a section by nav data-section id
  function showSection(sectionId) {
    const sectionName = `${sectionId}-section`;
    
    navLinks.forEach(l => {
      l.parentElement.classList.toggle('active', l.getAttribute('data-section') === sectionId);
    });
    
    const userMgmtLink = document.querySelector('a[href="admin.html"]');
    if (userMgmtLink) userMgmtLink.parentElement.classList.remove('active');

    contentSections.forEach(section => {
      section.classList.toggle('active', section.id === sectionName);
    });

    if (sectionId === 'data-analytics') {
      const analyticsTab = document.querySelector('[data-reports-tab="analytics"][aria-selected="true"]');
      if (analyticsTab && typeof renderAnalytics === 'function') {
        try { renderAnalytics(); } catch (err) { console.error('Unable to render local analytics:', err); }
      }
      document.dispatchEvent(new CustomEvent('reports:refresh'));
    }
  }

  navLinks.forEach(link => {
    link.addEventListener('click', (e) => {
      const sectionId = link.getAttribute('data-section');
      if (!sectionId) return; // real links (Community Services / Vaccine Inventory) navigate normally
      e.preventDefault();
      showSection(sectionId);
      try { history.replaceState(null, '', '#' + sectionId); } catch (err) { window.location.hash = sectionId; }
    });
  });

  // Support deep-linking: admin.html#data-analytics or #data-analytics-section
  function applyHashSection() {
    const raw = (window.location.hash || '').replace(/^#/, '');
    if (!raw) return false;
    const sectionId = raw.endsWith('-section') ? raw.slice(0, -('-section'.length)) : raw;
    const matchedLink = Array.from(navLinks).find(l => l.getAttribute('data-section') === sectionId);
    if (matchedLink) { showSection(sectionId); return true; }
    return false;
  }
  if (!applyHashSection()) { /* keep default User Management */ }
  window.addEventListener('hashchange', applyHashSection);

  // Update stats
  function updateStats() {
    const totalUsers = bhwUsers.length;
    const activeUsers = bhwUsers.filter(user => user.status === 'active').length;
    const inactiveUsers = bhwUsers.filter(user => user.status === 'inactive').length;
    
    const twentyFourHoursAgo = new Date(Date.now() - 86400000);
    const recentLogins = loginHistory.filter(login => 
      new Date(login.timestamp) > twentyFourHoursAgo && login.status === 'success'
    ).length;

    const setText = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
    setText('totalUsers', totalUsers);
    setText('activeUsers', activeUsers);
    setText('inactiveUsers', inactiveUsers);
    setText('recentLogins', recentLogins);
  }

  // Render users table
  function purokKeyToName(key) {
    const data = purokData && purokData[key] ? purokData[key] : null;
    return data ? data.name : key;
  }

  function purokAssignmentsCell(user) {
    let purokCount = Object.keys(purokData).length;
    let hasAnyData = typeof purokData !== 'undefined' && purokCount > 0;
    const keys = Array.isArray(user.assignedPuroks) ? user.assignedPuroks : (hasAnyData ? [] : []);
    const names = keys.map(purokKeyToName);

    if (names.length === 0) {
      return '<td class="assigned-puroks-cell"><span class="purok-tag-empty">—</span></td>';
    }
    return `<td class="assigned-puroks-cell">${names.map(n => `<span class="purok-tag">${escapeHtml(n)}</span>`).join('')}</td>`;
  }

  // Populate the purok checkbox chips inside the Add/Edit user modal
  function renderAssignedPurokCheckboxes() {
    const group = document.getElementById('assignedPuroksGroup');
    if (!group) return;
    if (typeof purokData === 'undefined') return;

    group.innerHTML = '';
    Object.keys(purokData).forEach(key => {
      const name = purokData[key].name;
      const label = document.createElement('label');
      label.innerHTML = `<input type="checkbox" name="assignedPurok" value="${escapeHtml(key)}"> Purok ${escapeHtml(name)}`;
      group.appendChild(label);
    });
  }

  function renderUsers(users = bhwUsers) {
    if (!usersTableBody) return;
    usersTableBody.innerHTML = '';
    
    users.forEach(user => {
      const row = document.createElement('tr');
      const lastLoginDate = user.lastLogin ? new Date(user.lastLogin) : null;
      const lastLoginText = lastLoginDate ? formatDate(lastLoginDate) : 'Never';
      const fullName = user.middleInitial
        ? `${user.firstName || ''} ${user.middleInitial}. ${user.lastName || ''}`
        : `${user.firstName || ''} ${user.lastName || ''}`;
      const dobText = user.dob ? formatDate(new Date(user.dob)) : 'N/A';
      const status = String(user.status || '');
      const userId = escapeHtml(user.id);
      
      row.innerHTML = `
        <td><strong>${userId}</strong></td>
        <td>${escapeHtml(fullName)}</td>
        <td>${escapeHtml(user.contact || 'Unassigned')}</td>
        <td>${escapeHtml(dobText)}</td>
        ${purokAssignmentsCell(user)}
        <td><span class="status-badge status-${escapeHtml(status)}">${escapeHtml(status.charAt(0).toUpperCase() + status.slice(1))}</span></td>
        <td>${escapeHtml(lastLoginText)}</td>
        <td>
          <div class="action-buttons">
            <button class="btn-action btn-edit" data-user-id="${userId}">
              <i class="fa-solid fa-pen"></i> Edit
            </button>
            <button class="btn-action btn-${user.status === 'active' ? 'deactivate' : 'activate'}" 
                    data-user-id="${userId}">
              <i class="fa-solid fa-${user.status === 'active' ? 'ban' : 'check'}"></i> 
              ${user.status === 'active' ? 'Deactivate' : 'Activate'}
            </button>
            <button class="btn-action btn-reset" data-user-id="${userId}">
              <i class="fa-solid fa-key"></i> Reset Password
            </button>
            <button class="btn-action btn-delete" data-user-id="${userId}">
              <i class="fa-solid fa-trash"></i> Delete
            </button>
          </div>
        </td>
      `;
      usersTableBody.appendChild(row);
    });
  }

  if (usersTableBody) {
    usersTableBody.addEventListener('click', event => {
      const button = event.target.closest('button[data-user-id]');
      if (!button) return;
      const userId = button.getAttribute('data-user-id');
      if (button.classList.contains('btn-edit')) window.editUser(userId);
      else if (button.classList.contains('btn-deactivate') || button.classList.contains('btn-activate')) window.toggleUserStatus(userId);
      else if (button.classList.contains('btn-reset')) window.resetUserPassword(userId);
      else if (button.classList.contains('btn-delete')) window.confirmDeleteUser(userId);
    });
  }

  // Render login history
  function renderLoginHistory(history = loginHistory) {
    if (!historyTableBody) return;
    historyTableBody.innerHTML = '';
    
    history.forEach(login => {
      const row = document.createElement('tr');
      const timestamp = new Date(login.timestamp);
      
      row.innerHTML = `
        <td>${escapeHtml(formatDateTime(timestamp))}</td>
        <td><strong>${escapeHtml(login.userName)}</strong></td>
        <td>${escapeHtml(login.userId)}</td>
        <td><span class="status-badge status-${escapeHtml(login.status)}">${escapeHtml(login.status.charAt(0).toUpperCase() + login.status.slice(1))}</span></td>
      `;
      historyTableBody.appendChild(row);
    });
  }

  // Format date helper
  function formatDate(date) {
    const options = { month: 'short', day: 'numeric', year: 'numeric' };
    return date.toLocaleDateString('en-US', options);
  }

  // Format datetime helper
  function formatDateTime(date) {
    const options = { 
      month: 'short', 
      day: 'numeric', 
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit'
    };
    return date.toLocaleString('en-US', options);
  }

  // Filter users
  function filterUsers() {
    const searchTerm = searchUsers ? searchUsers.value.toLowerCase() : '';
    const statusFilter = filterStatus ? filterStatus.value : 'all';

    let filteredUsers = bhwUsers.filter(user => {
      const fullName = user.middleInitial 
        ? `${user.firstName} ${user.middleInitial} ${user.lastName}`.toLowerCase()
        : `${user.firstName} ${user.lastName}`.toLowerCase();
      
      const matchesSearch = !searchTerm || fullName.includes(searchTerm) || 
                         user.id.toLowerCase().includes(searchTerm) ||
                         user.contact.includes(searchTerm) ||
                         (Array.isArray(user.assignedPuroks) && user.assignedPuroks.some(k => purokKeyToName(k).toLowerCase().includes(searchTerm)));
      const matchesStatus = statusFilter === 'all' || user.status === statusFilter;
      
      return matchesSearch && matchesStatus;
    });

    renderUsers(filteredUsers);
  }

  // Filter login history
  function filterHistory() {
    const filterValue = historyFilter ? historyFilter.value : 'all';
    const now = new Date();
    let filteredHistory = loginHistory;

    switch(filterValue) {
      case 'today':
        filteredHistory = loginHistory.filter(login => {
          const loginDate = new Date(login.timestamp);
          return loginDate.toDateString() === now.toDateString();
        });
        break;
      case 'week':
        const weekAgo = new Date(now.getTime() - 7 * 24 * 60 * 60 * 1000);
        filteredHistory = loginHistory.filter(login => new Date(login.timestamp) > weekAgo);
        break;
      case 'month':
        const monthAgo = new Date(now.getTime() - 30 * 24 * 60 * 60 * 1000);
        filteredHistory = loginHistory.filter(login => new Date(login.timestamp) > monthAgo);
        break;
      case 'all':
      default:
        filteredHistory = loginHistory;
        break;
    }

    renderLoginHistory(filteredHistory);
  }

  // Open user modal for adding
  function openAddUserModal() {
    document.getElementById('userModalTitle').textContent = 'Add New BHW Account';
    document.getElementById('editUserId').value = '';
    userForm.reset();
    
    const credentialsSection = document.getElementById('credentialsSection');
    if (credentialsSection) {
      credentialsSection.style.display = 'none';
    }

    // Clear purok checkbox selection
    document.querySelectorAll('#assignedPuroksGroup input[name="assignedPurok"]').forEach(cb => {
      cb.checked = false;
    });
    
    userModal.style.display = 'flex';
  }

  function purokKeysToIds(keys) {
    const ids = [];
    (keys || []).forEach(key => {
      const purok = (typeof purokData !== 'undefined' && purokData[key]) ? purokData[key] : null;
      if (purok && purok.id) ids.push(Number(purok.id));
    });
    return ids;
  }

  // Open user modal for editing
  window.editUser = function(userId) {
    const user = bhwUsers.find(u => u.id === userId);
    if (!user) return;

    document.getElementById('userModalTitle').textContent = 'Edit BHW Account';
    document.getElementById('editUserId').value = userId;
    document.getElementById('userFirstName').value = user.firstName;
    document.getElementById('userLastName').value = user.lastName;
    document.getElementById('userMiddleInitial').value = user.middleInitial || '';
    document.getElementById('userContact').value = user.contact;
    document.getElementById('userDob').value = user.dob;

    const credentialsSection = document.getElementById('credentialsSection');
    if (credentialsSection) {
      credentialsSection.style.display = 'block';
      document.getElementById('displayBhwId').textContent = user.id;
      const passwordEl = document.getElementById('displayPassword');
      if (passwordEl) passwordEl.textContent = 'Hidden — use Reset Password';
    }

    // Check the puroks assigned to this user
    document.querySelectorAll('#assignedPuroksGroup input[name="assignedPurok"]').forEach(cb => {
      cb.checked = Array.isArray(user.assignedPuroks) && user.assignedPuroks.includes(cb.value);
    });

    userModal.style.display = 'flex';
  };

  // Toggle user status
  window.toggleUserStatus = async function(userId) {
    const user = bhwUsers.find(u => u.id === userId);
    if (!user || !api()) return;

    const nextStatus = user.status === 'active' ? 'inactive' : 'active';
    try {
      await api().put('/users/' + user.db_id + '/status', { status: nextStatus });
      await refreshAdminData();
    } catch (err) {
      window.alert(api().errorMessage(err));
    }
  };

  // Reset a BHW password to the generated default
  window.resetUserPassword = async function(userId) {
    const user = bhwUsers.find(u => u.id === userId);
    if (!user || !api()) return;
    const autoPassword = generatePassword(user.firstName, user.lastName);
    if (!window.confirm(`Reset the password for ${user.firstName} ${user.lastName} to:\n\n${autoPassword}`)) {
      return;
    }
    try {
      await api().post('/users/' + user.db_id + '/reset-password', { password: autoPassword });
      await refreshAdminData();
      window.alert(`Password reset successfully.\n\nBHW ID: ${user.id}\nPassword: ${autoPassword}`);
    } catch (err) {
      window.alert(api().errorMessage(err));
    }
  };

  // Confirm delete user
  window.confirmDeleteUser = function(userId) {
    const user = bhwUsers.find(u => u.id === userId);
    if (!user) return;

    currentDeleteUserId = userId;
    const fullName = user.middleInitial 
      ? `${user.firstName} ${user.middleInitial}. ${user.lastName}`
      : `${user.firstName} ${user.lastName}`;
    document.getElementById('deleteUserName').textContent = fullName;
    deleteModal.style.display = 'flex';
  };

  // Delete user
  async function deleteUser() {
    if (!currentDeleteUserId || !api()) return;
    const user = bhwUsers.find(u => u.id === currentDeleteUserId);
    if (!user) {
      currentDeleteUserId = null;
      deleteModal.style.display = 'none';
      return;
    }
    try {
      await api().del('/users/' + user.db_id);
      currentDeleteUserId = null;
      deleteModal.style.display = 'none';
      await refreshAdminData();
    } catch (err) {
      window.alert(api().errorMessage(err));
    }
  }

  // Close modals
  function closeUserModal() {
    userModal.style.display = 'none';
    userForm.reset();
  }

  function closeDeleteModal() {
    deleteModal.style.display = 'none';
    currentDeleteUserId = null;
  }

  // Form submission (persists through the API)
  userForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!api()) {
      window.alert('The API client failed to load. Please refresh the page.');
      return;
    }

    const editUserId = document.getElementById('editUserId').value;
    const firstName = document.getElementById('userFirstName').value.trim();
    const lastName = document.getElementById('userLastName').value.trim();
    const middleInitial = document.getElementById('userMiddleInitial').value.trim();
    const contact = document.getElementById('userContact').value.trim();
    const dob = document.getElementById('userDob').value;
    const assignedPurokKeys = Array.from(document.querySelectorAll('#assignedPuroksGroup input[name="assignedPurok"]:checked'))
      .map(cb => cb.value);
    const assignedPuroks = purokKeysToIds(assignedPurokKeys);

    const payload = {
      firstName,
      lastName,
      middleInitial,
      contact,
      dob,
      assignedPuroks,
    };

    const submitBtn = userForm.querySelector('button[type="submit"]');
    const originalLabel = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
    }

    try {
      if (editUserId) {
        const existing = bhwUsers.find(u => u.id === editUserId);
        if (!existing) throw new Error('The selected user could not be found.');
        await api().put('/users/' + existing.db_id, payload);
      } else {
        const created = await api().post('/users', payload);
        const autoPassword = generatePassword(firstName, lastName);
        const fullName = middleInitial
          ? `${firstName} ${middleInitial}. ${lastName}`
          : `${firstName} ${lastName}`;
        window.alert(
          `New BHW Account Created Successfully!\n\nBHW ID: ${created && created.username ? created.username : generateBHWId()}\nPassword: ${autoPassword}\n\nPlease provide these credentials to ${fullName}.`
        );
      }

      closeUserModal();
      await refreshAdminData();
    } catch (err) {
      window.alert(api().errorMessage(err));
    } finally {
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalLabel;
      }
    }
  });

  // Event listeners
  if (btnAddUser) btnAddUser.addEventListener('click', openAddUserModal);
  if (btnCloseUserModal) btnCloseUserModal.addEventListener('click', closeUserModal);
  if (btnCancelUserModal) btnCancelUserModal.addEventListener('click', closeUserModal);
  if (btnCloseDeleteModal) btnCloseDeleteModal.addEventListener('click', closeDeleteModal);
  if (btnCancelDeleteModal) btnCancelDeleteModal.addEventListener('click', closeDeleteModal);
  if (btnConfirmDelete) btnConfirmDelete.addEventListener('click', deleteUser);

  if (searchUsers) searchUsers.addEventListener('input', filterUsers);
  if (filterStatus) filterStatus.addEventListener('change', filterUsers);
  if (historyFilter) historyFilter.addEventListener('change', filterHistory);
  const auditActionFilter = document.getElementById('auditActionFilter');
  if (auditActionFilter) auditActionFilter.addEventListener('change', refreshAuditTrail);

  window.addEventListener('click', (e) => {
    if (e.target === userModal) closeUserModal();
    if (e.target === deleteModal) closeDeleteModal();
  });

  // Logout functionality
  logoutBtn.addEventListener('click', async () => {
    if (confirm('Are you sure you want to logout?')) {
      try {
        await clearSession();
      } catch (err) {
        /* still navigate away */
      }
      window.location.href = 'index.html';
    }
  });

  // Update clock
  function updateClock() {
    const now = new Date();
    const timeElement = document.getElementById('clock-time');
    const dateElement = document.getElementById('clock-date');
    
    if (timeElement && dateElement) {
      timeElement.textContent = now.toLocaleTimeString('en-US', { 
        hour: '2-digit', 
        minute: '2-digit', 
        second: '2-digit' 
      });
      dateElement.textContent = now.toLocaleDateString('en-US', { 
        weekday: 'short', 
        month: 'short', 
        day: 'numeric', 
        year: 'numeric' 
      });
    }
  }

  // ============================================================
  // PUROK MASTERLISTS MODULE
  // ============================================================

  const purokMasterFilter = document.getElementById('purokMasterFilter');

  // Build the masterlist dropdown from the live purok dataset so every active
  // Purok (including server-only entries such as Sampaguita) is selectable.
  function populatePurokMasterFilter() {
    if (!purokMasterFilter || typeof purokData === 'undefined') return;
    const current = purokMasterFilter.value || 'all';
    purokMasterFilter.innerHTML = '<option value="all">All Puroks</option>' +
      Object.keys(purokData).map(key => `<option value="${escapeHtml(key)}">${escapeHtml(purokData[key].name)}</option>`).join('');
    purokMasterFilter.value = purokData[current] ? current : 'all';
  }

  let currentPurokKey = 'all';
  let masterlistRows = [];
  let masterlistPageIndex = 0;
  let masterlistPageSize = 10;
  const masterlistSearchEl = document.getElementById('masterlistSearch');
  const masterlistPager = document.getElementById('masterlistPager');
  const masterlistPagerInfo = document.getElementById('masterlistPagerInfo');
  const masterlistPageSizeEl = document.getElementById('masterlistPageSize');

  function renderPurok(purokKey) {
    const statHouseholds = document.getElementById('stat-households');
    if (statHouseholds === null) return;

    currentPurokKey = purokKey || 'all';
    const isAll = currentPurokKey === 'all';
    const keys = isAll ? Object.keys(purokData) : [currentPurokKey];

    const searchTerm = masterlistSearchEl ? masterlistSearchEl.value.trim().toLowerCase() : '';

    const allRows = [];
    let households = 0;
    const bhwNamesSet = new Set();

    keys.forEach(key => {
      const data = purokData[key];
      if (!data) return;
      households += Number(data.households) || 0;
      (data.records || []).forEach(rec => {
        allRows.push({
          rec,
          purokName: data.name,
          status: computeStatus(rec.nextVisitDate, rec.lastVisitDate)
        });
      });
      if (typeof getPurokBhwNames === 'function') {
        const names = getPurokBhwNames(key);
        if (Array.isArray(names)) names.forEach(n => n && bhwNamesSet.add(n));
        else if (names) bhwNamesSet.add(names);
      } else if (Array.isArray(data.bhws)) {
        data.bhws.forEach(n => n && bhwNamesSet.add(n));
      } else if (data.bhws) {
        bhwNamesSet.add(data.bhws);
      }
    });

    // Apply masterlist search (name, address, or purok name)
    const rows = !searchTerm ? allRows : allRows.filter(r =>
      (r.rec.name && r.rec.name.toLowerCase().includes(searchTerm)) ||
      (r.rec.address && r.rec.address.toLowerCase().includes(searchTerm)) ||
      (r.purokName && r.purokName.toLowerCase().includes(searchTerm))
    );
    masterlistRows = rows;

    const childRecords = rows.filter(r => r.rec.type === 'Child');
    const motherRecords = rows.filter(r => r.rec.type === 'Mother');
    const biteRecords = rows.filter(r => r.rec.type === 'AnimalBite');
    const referralRecords = rows.filter(r => r.rec.type === 'Referral');
    const totalPopulation = rows.length;
    const overdueCount = rows.filter(r => r.status === 'Overdue').length;
    const dueThisMonthCount = rows.filter(r => r.status === 'Due This Month').length;

    // Update stats
    document.getElementById('stat-households').innerText = String(households);
    document.getElementById('stat-households-sub').innerText = isAll
      ? 'Registered across all puroks'
      : `Registered in ${purokData[currentPurokKey].name}`;

    document.getElementById('stat-population').innerText = String(totalPopulation);
    document.getElementById('stat-population-sub').innerText = `${childRecords.length} children · ${motherRecords.length} mothers`;

    document.getElementById('stat-due').innerText = String(overdueCount + dueThisMonthCount);
    document.getElementById('stat-due-sub').innerText = `${overdueCount} overdue · ${dueThisMonthCount} due this month`;

    const biteStatEl = document.getElementById('stat-bites');
    if (biteStatEl) {
      biteStatEl.innerText = String(biteRecords.length + referralRecords.length);
      document.getElementById('stat-bites-sub').innerText = `${biteRecords.length} bites · ${referralRecords.length} referrals`;
    }

    // Derive BHW assignments from live credentials when available
    let bhwCountDisplay;
    if (typeof getUsersByPurokKey === 'function') {
      const userIds = new Set();
      keys.forEach(key => {
        const users = getUsersByPurokKey(key);
        (users || []).forEach(u => userIds.add(u.id || u.code || u.name));
      });
      bhwCountDisplay = userIds.size;
    } else {
      bhwCountDisplay = keys.reduce((sum, key) => sum + (Number(purokData[key].bhwCount) || 0), 0);
    }
    const bhwNames = Array.from(bhwNamesSet).filter(Boolean);
    document.getElementById('stat-bhws').innerText = String(bhwCountDisplay);
    document.getElementById('stat-bhws-sub').innerText = bhwNames.length
      ? bhwNames.join(', ')
      : (isAll ? `${bhwCountDisplay} active BHWs` : ((purokData[currentPurokKey] || {}).bhws || '—'));

    // Update table title & count
    document.getElementById('table-title').innerText = isAll
      ? 'All Puroks — Health Records'
      : `Purok ${purokData[currentPurokKey].name} — Health Records`;
    document.getElementById('entries-count').innerText = `${totalPopulation} entries (${childRecords.length} children, ${motherRecords.length} mothers)`;

    // Show/hide the Purok column
    const purokColTh = document.getElementById('masterlistPurokCol');
    if (purokColTh) purokColTh.classList.toggle('show', isAll);

    // Pagination math
    const pageSize = masterlistPageSize === 'all' ? rows.length : (Number(masterlistPageSize) || 10);
    const totalPages = pageSize > 0 ? Math.max(1, Math.ceil(rows.length / pageSize)) : 1;
    if (masterlistPageIndex >= totalPages) masterlistPageIndex = totalPages - 1;
    if (masterlistPageIndex < 0) masterlistPageIndex = 0;
    const start = masterlistPageIndex * pageSize;
    const end = Math.min(start + pageSize, rows.length);
    const pageRows = rows.slice(start, end);

    // Render table rows
    const tbody = document.getElementById('purok-table-body');
    tbody.innerHTML = '';

    if (pageRows.length === 0) {
      const emptyTr = document.createElement('tr');
      emptyTr.innerHTML = `<td colspan="7" class="purok-empty">No matching records for the current search &amp; filter.</td>`;
      tbody.appendChild(emptyTr);
    }

    pageRows.forEach(({ rec, purokName, status }) => {
      const typeTag = rec.type === 'Child'
        ? `<span class="type-pill type-child"><i class="fa-solid fa-child"></i> Child</span>`
        : (rec.type === 'Mother'
          ? `<span class="type-pill type-mother"><i class="fa-solid fa-person-pregnant"></i> Mother</span>`
          : (rec.type === 'AnimalBite'
            ? `<span class="type-pill type-bite"><i class="fa-solid fa-paw"></i> Animal Bite</span>`
            : `<span class="type-pill type-referral"><i class="fa-solid fa-arrow-up-right-dots"></i> Referral</span>`));

      let statusPill = '';
      if (status === 'Overdue') {
        const days = getOverdueDays(rec.nextVisitDate);
        statusPill = `<span class="status-pill status-red">• Overdue (${days}d)</span>`;
      } else if (status === 'Due This Month') {
        statusPill = `<span class="status-pill status-yellow">• Due This Month</span>`;
      } else {
        statusPill = `<span class="status-pill status-green">• Completed</span>`;
      }

      const nextDate = rec.nextVisitDate ? new Date(rec.nextVisitDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : 'N/A';

      const tr = document.createElement('tr');
      tr.innerHTML = `
        <td class="person-name clickable masterlist-name-col" data-code="${escapeHtml(rec.code || '')}" title="View remaining vaccines/injections">${escapeHtml(rec.name)}</td>
        ${isAll ? `<td class="masterlist-purok-col">${escapeHtml(purokName)}</td>` : ''}
        <td class="masterlist-type-col">${typeTag}</td>
        <td class="masterlist-address-col">${escapeHtml(rec.address || '')}</td>
        <td class="masterlist-status-col">${statusPill}</td>
        <td class="masterlist-next-col" style="font-size: 12px; color: #64748b;">${escapeHtml(nextDate)}</td>
        <td class="masterlist-actions-col">
          <div class="actions-cell">
            <button type="button" class="btn-tbl-action person-view-action" data-code="${escapeHtml(rec.code || '')}"><i class="fa-solid fa-eye"></i> View</button>
          </div>
        </td>
      `;
      tbody.appendChild(tr);
    });

    updateMasterlistPager(rows.length, start, end);
  }

  function updateMasterlistPager(total, start, end) {
    if (masterlistPagerInfo) {
      masterlistPagerInfo.textContent = total === 0
        ? 'Showing 0–0 of 0'
        : `Showing ${start + 1}–${end} of ${total}`;
    }
    if (!masterlistPager) return;
    masterlistPager.innerHTML = '';

    const pageSize = masterlistPageSize === 'all' ? total : (Number(masterlistPageSize) || 10);
    const totalPages = pageSize > 0 ? Math.max(1, Math.ceil(total / pageSize)) : 1;

    const makeBtn = (label, page, active, disabled) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = `pager-btn${active ? ' active' : ''}`;
      b.textContent = label;
      if (disabled) b.disabled = true;
      b.addEventListener('click', () => {
        masterlistPageIndex = page;
        renderPurok(currentPurokKey);
      });
      return b;
    };

    masterlistPager.appendChild(makeBtn('‹ Prev', masterlistPageIndex - 1, false, masterlistPageIndex <= 0));

    const maxVisible = 7;
    let startPage = 0;
    let endPage = totalPages - 1;
    if (totalPages > maxVisible) {
      startPage = Math.max(0, masterlistPageIndex - Math.floor(maxVisible / 2));
      endPage = Math.min(totalPages - 1, startPage + maxVisible - 1);
      startPage = Math.max(0, endPage - maxVisible + 1);
    }
    if (startPage > 0) masterlistPager.appendChild(makeBtn('1', 0, false, false));
    if (startPage > 1) {
      const ell = document.createElement('span');
      ell.className = 'pager-ellipsis';
      ell.textContent = '…';
      masterlistPager.appendChild(ell);
    }
    for (let i = startPage; i <= endPage; i++) {
      masterlistPager.appendChild(makeBtn(String(i + 1), i, i === masterlistPageIndex, false));
    }
    if (endPage < totalPages - 2) {
      const ell = document.createElement('span');
      ell.className = 'pager-ellipsis';
      ell.textContent = '…';
      masterlistPager.appendChild(ell);
    }
    if (endPage < totalPages - 1) masterlistPager.appendChild(makeBtn(String(totalPages), totalPages - 1, false, false));

    masterlistPager.appendChild(makeBtn('Next ›', masterlistPageIndex + 1, false, masterlistPageIndex >= totalPages - 1));
  }

  // ============================================================
  // ANIMAL BITE & REFERRAL SECTION
  // ============================================================
  let currentBitePurokKey = 'all';
  const biteSlipModal = document.getElementById('biteSlipModal');

  function slipVal(value) {
    if (value === null || value === undefined) return '—';
    const text = String(value).trim();
    return text === '' ? '—' : text;
  }

  function slipHtml(value) {
    return escapeHtml(slipVal(value));
  }

  function setSlipText(id, value) {
    const el = document.getElementById(id);
    if (el) el.textContent = slipVal(value);
  }

  function slipDateFmt(dateInput) {
    if (!dateInput) return '—';
    const d = dateInput instanceof Date ? dateInput : new Date(dateInput);
    if (isNaN(d.getTime())) return String(dateInput);
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function slipDateTimeFmt(dateInput) {
    const d = dateInput instanceof Date ? dateInput : new Date(dateInput);
    if (isNaN(d.getTime())) return '—';
    return d.toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' });
  }

  function slipRefId(rec) {
    return slipVal(rec.referralId || rec.referralCode || rec.code);
  }

  function slipUrgency(rec) {
    if (rec.category === 'Category III' || rec.rig) return 'URGENT — Immediate ABTC referral';
    if (rec.category === 'Category II') return 'Prompt — same-day evaluation';
    return 'Routine — standard PEP schedule';
  }

  function adminRenderBiteSlip(rec) {
    if (!rec) return;

    setSlipText('slipReferralId', slipRefId(rec));
    setSlipText('slipIssued', slipDateTimeFmt(new Date()));
    setSlipText('slipStatus', rec.referralStatus || rec.pepStatus);

    setSlipText('slipName', rec.name);
    setSlipText('slipAge', (rec.age !== null && rec.age !== undefined && rec.age !== '') ? `${rec.age} yrs` : '—');
    setSlipText('slipSex', rec.sex);
    setSlipText('slipContact', rec.contact);
    setSlipText('slipAddress', rec.address || (rec.purok ? `Purok ${rec.purok}` : ''));

    setSlipText('slipBiteDate', slipDateFmt(rec.biteDate));
    setSlipText('slipAnimal', rec.animal);
    let animalStatus = slipVal(rec.animalStatus);
    if (typeof rec.animalVaccinated === 'boolean') {
      animalStatus += ` · Vaccinated: ${rec.animalVaccinated ? 'Yes' : 'No'}`;
    }
    setSlipText('slipAnimalStatus', animalStatus);
    setSlipText('slipWoundLocation', rec.woundLocation);
    setSlipText('slipWoundCare', rec.woundCare);
    setSlipText('slipRig', rec.rig ? 'Given (Yes)' : 'Not given (No)');

    const badge = document.getElementById('slipCategoryBadge');
    if (badge) {
      const isHighRisk = rec.category === 'Category III';
      badge.textContent = slipVal(rec.category);
      badge.className = `slip-category${isHighRisk ? ' high-risk' : ''}`;
    }

    setSlipText('slipDestination', rec.referredTo);
    setSlipText('slipUrgency', slipUrgency(rec));
    setSlipText('slipReferredBy', rec.referredBy);
    setSlipText('slipReferDate', slipDateFmt(rec.referDate));
    setSlipText('slipReason', rec.reasonForReferral || rec.reason);
    setSlipText('slipPepDoses', (Array.isArray(rec.doses) && rec.doses.length) ? rec.doses.join(', ') : '—');
    setSlipText('slipNextPep', slipDateFmt(rec.nextPepDate));

    setSlipText('slipStubName', rec.name);
    setSlipText('slipStubRef', slipRefId(rec));
    setSlipText('slipStubFacility', rec.referredTo);

    const refId = slipRefId(rec);
    const qrToken = slipVal(rec.qr_token || rec.qrToken);
    const payload = qrToken !== '—' && qrToken
      ? `EBH-REF:${qrToken}`
      : `EBH-REF:${refId}`;
    const qrHost = document.getElementById('slipQrCode');
    const fallback = document.getElementById('slipQrFallback');
    if (fallback) fallback.textContent = `Referral Code: ${refId}`;
    if (qrHost) {
      qrHost.innerHTML = '';
      qrHost.setAttribute('aria-label', `Referral validation code ${refId}`);
      if (typeof window.QRCode === 'function') {
        try {
          new window.QRCode(qrHost, {
            text: payload,
            width: 132,
            height: 132,
            colorDark: '#0f2a4a',
            colorLight: '#ffffff',
            correctLevel: window.QRCode.CorrectLevel ? window.QRCode.CorrectLevel.M : 0
          });
        } catch (err) {
          qrHost.innerHTML = '';
        }
      }
    }
  }

  function adminOpenBiteSlip(rec) {
    if (!biteSlipModal) return;
    adminRenderBiteSlip(rec);
    biteSlipModal.style.display = 'flex';
  }

  function adminCloseBiteSlip() {
    if (biteSlipModal) biteSlipModal.style.display = 'none';
  }

  function adminPrintBiteSlip() {
    const pageStyle = document.createElement('style');
    pageStyle.id = 'slipPrintPageStyle';
    pageStyle.textContent = '@media print { @page { size: A4 portrait; margin: 10mm; } }';
    document.head.appendChild(pageStyle);
    document.body.classList.add('printing-slip');

    let cleaned = false;
    const cleanup = () => {
      if (cleaned) return;
      cleaned = true;
      document.body.classList.remove('printing-slip');
      if (pageStyle.parentNode) pageStyle.parentNode.removeChild(pageStyle);
      window.removeEventListener('afterprint', cleanup);
    };
    window.addEventListener('afterprint', cleanup);
    window.print();
    setTimeout(cleanup, 1500);
  }

  const closeBiteSlipBtn = document.getElementById('closeBiteSlipBtn');
  if (closeBiteSlipBtn) closeBiteSlipBtn.addEventListener('click', adminCloseBiteSlip);
  const printBiteSlipBtn = document.getElementById('printBiteSlipBtn');
  if (printBiteSlipBtn) printBiteSlipBtn.addEventListener('click', adminPrintBiteSlip);
  if (biteSlipModal) {
    biteSlipModal.addEventListener('click', function(e) {
      if (e.target === biteSlipModal) adminCloseBiteSlip();
    });
  }

  function bitePepStatusPill(pepStatus) {
    const s = slipVal(pepStatus);
    const cls = s === 'Complete' ? 'status-green' : (s === 'Due' ? 'status-red' : 'status-yellow');
    return `<span class="status-pill ${cls}">• ${escapeHtml(s)}</span>`;
  }

  function referralStatusPill(status) {
    const s = slipVal(status);
    const cls = s === 'Completed' ? 'status-green'
      : (s === 'Rejected' || s === 'Cancelled' ? 'status-red'
      : (s === 'Received' || s === 'Under Follow-up' ? 'status-cyan' : 'status-yellow'));
    return `<span class="status-pill ${cls}">• ${escapeHtml(s)}</span>`;
  }

  function categoryPill(category) {
    const s = slipVal(category);
    const isHighRisk = s === 'Category III';
    return `<span class="cat-pill${isHighRisk ? ' cat-high' : ''}">${escapeHtml(s)}</span>`;
  }

  function renderBiteSection(purokKey) {
    const section = document.getElementById('animal-bite-section');
    if (!section) return;

    currentBitePurokKey = purokKey || 'all';
    const isAll = currentBitePurokKey === 'all';
    const filterKey = (r) => (isAll ? true : r.purokKey === currentBitePurokKey);

    const bites = (typeof getAnimalBiteRecords === 'function' ? getAnimalBiteRecords() : [])
      .filter(r => filterKey(r));
    const referrals = (typeof getReferralRecords === 'function' ? getReferralRecords() : [])
      .filter(r => filterKey(r));

    const dueCount = bites.filter(r => r.pepStatus === 'Due').length;
    const referredCount = bites.filter(r => r.pepStatus === 'Referred' || !!r.referredTo).length;
    const completedCount = bites.filter(r => r.pepStatus === 'Complete').length;

    const subLabel = isAll ? 'across all puroks' : `in Purok ${purokData[currentBitePurokKey].name}`;
    document.getElementById('biteStatTotal').textContent = String(bites.length);
    document.getElementById('biteStatTotalSub').textContent = `${bites.length} bite cases ${subLabel}`;
    document.getElementById('biteStatDue').textContent = String(dueCount);
    document.getElementById('biteStatDueSub').textContent = `${dueCount} bite cases currently due`;
    document.getElementById('biteStatReferred').textContent = String(referredCount);
    document.getElementById('biteStatReferredSub').textContent = `${referredCount} cases referred to ABTC`;
    document.getElementById('biteStatComplete').textContent = String(completedCount);
    document.getElementById('biteStatCompleteSub').textContent = `${completedCount} cases with full PEP`;

    document.getElementById('biteRegistryCount').textContent = `${bites.length} entries`;
    const biteTbody = document.getElementById('biteRegistryBody');
    biteTbody.innerHTML = '';
    if (bites.length === 0) {
      const emptyTr = document.createElement('tr');
      emptyTr.innerHTML = `<td colspan="11" class="purok-empty">No animal bite records for the current filter.</td>`;
      biteTbody.appendChild(emptyTr);
    }
    bites.forEach(rec => {
      const tr = document.createElement('tr');
      tr.innerHTML = `
        <td class="person-name"><strong>${escapeHtml(rec.name)}</strong><br><small style="color:#64748b;">${escapeHtml(rec.code)}</small></td>
        <td>${escapeHtml((rec.age !== null && rec.age !== undefined && rec.age !== '') ? `${rec.age} yrs` : '—')} · ${slipHtml(rec.sex)}</td>
        <td>${slipHtml(rec.purok)}</td>
        <td>${escapeHtml(slipDateFmt(rec.biteDate))}</td>
        <td>${slipHtml(rec.animal)}</td>
        <td>${categoryPill(rec.category)}</td>
        <td>${rec.rig ? 'Yes' : 'No'}</td>
        <td>${bitePepStatusPill(rec.pepStatus)}</td>
        <td style="font-size: 12px; color: #64748b;">${escapeHtml(slipDateFmt(rec.nextPepDate))}</td>
        <td>${slipHtml(rec.referredTo)}</td>
        <td>
          <div class="actions-cell">
            <button type="button" class="btn-tbl-action btn-tbl-slip" data-code="${escapeHtml(rec.code)}"><i class="fa-solid fa-id-card"></i> View Slip</button>
          </div>
        </td>
      `;
      biteTbody.appendChild(tr);
    });

    document.getElementById('referralLogCount').textContent = `${referrals.length} entries`;
    const refTbody = document.getElementById('referralLogBody');
    refTbody.innerHTML = '';
    if (referrals.length === 0) {
      const emptyTr = document.createElement('tr');
      emptyTr.innerHTML = `<td colspan="8" class="purok-empty">No referral records for the current filter.</td>`;
      refTbody.appendChild(emptyTr);
    }
    referrals.forEach(rec => {
      const tr = document.createElement('tr');
      tr.innerHTML = `
        <td class="person-name"><strong>${escapeHtml(rec.name)}</strong><br><small style="color:#64748b;">${escapeHtml(rec.code)}</small></td>
        <td>${slipHtml(rec.patientType)}</td>
        <td>${slipHtml(rec.purok)}</td>
        <td>${slipHtml(rec.referredBy)}</td>
        <td>${escapeHtml(slipDateFmt(rec.referDate))}</td>
        <td>${slipHtml(rec.referredTo)}</td>
        <td>${slipHtml(rec.reason)}</td>
        <td>${referralStatusPill(rec.referralStatus)}</td>
      `;
      refTbody.appendChild(tr);
    });
  }

  // Bite registry "View Slip" action (delegated)
  const biteRegistryBody = document.getElementById('biteRegistryBody');
  if (biteRegistryBody) {
    biteRegistryBody.addEventListener('click', function(e) {
      const btn = e.target.closest('.btn-tbl-slip');
      if (!btn) return;
      const code = btn.getAttribute('data-code');
      const rec = (typeof getAnimalBiteRecords === 'function' ? getAnimalBiteRecords() : []).find(r => r.code === code);
      if (rec) adminOpenBiteSlip(rec);
    });
  }

  // Bite section purok filter
  const biteSectionPicker = document.getElementById('biteSectionPurokFilter');
  if (biteSectionPicker) {
    biteSectionPicker.innerHTML = '<option value="all">All Puroks</option>' +
      Object.keys(purokData).map(k => `<option value="${escapeHtml(k)}">${escapeHtml(purokData[k].name)}</option>`).join('');
    biteSectionPicker.addEventListener('change', function() {
      renderBiteSection(this.value);
    });
  }

  // Existing Animal Bite & Referral stat card jumps to the new section
  const statBitesCard = document.getElementById('statBitesCard');
  if (statBitesCard) {
    statBitesCard.addEventListener('click', function() {
      showSection('animal-bite');
    });
  }

  // Purok dropdown filter
  if (purokMasterFilter) {
    purokMasterFilter.addEventListener('change', function() {
      masterlistPageIndex = 0;
      renderPurok(this.value);
    });
  }

  // Masterlist search
  if (masterlistSearchEl) {
    masterlistSearchEl.addEventListener('input', () => {
      masterlistPageIndex = 0;
      renderPurok(currentPurokKey);
    });
  }

  // Masterlist rows-per-page
  if (masterlistPageSizeEl) {
    masterlistPageSizeEl.addEventListener('change', function() {
      const val = this.value;
      masterlistPageSize = val === 'all' ? 'all' : (Number(val) || 10);
      masterlistPageIndex = 0;
      renderPurok(currentPurokKey);
    });
  }

  // Print field visit sheet — expands to all matching rows before printing
  const btnPrintPurok = document.getElementById('btnPrintPurok');
  if (btnPrintPurok) {
    btnPrintPurok.addEventListener('click', () => {
      const dateEl = document.querySelector('.print-date-text');
      if (dateEl) dateEl.textContent = new Date().toLocaleString('en-US', { dateStyle: 'full', timeStyle: 'short' });
      const prevState = { page: masterlistPageIndex, size: masterlistPageSize };
      masterlistPageIndex = 0;
      masterlistPageSize = 'all';
      renderPurok(currentPurokKey);
      setTimeout(() => {
        window.print();
        masterlistPageIndex = prevState.page;
        masterlistPageSize = prevState.size;
        renderPurok(currentPurokKey);
      }, 60);
    });
  }

  // ============================================================
  // DATA ANALYTICS MODULE
  // ============================================================

  let purokBarChartInstance = null;
  let modalGapChartInstance = null;
  let modalChartType = 'vaccine';
  let currentAnalyticsRange = 'month';

  // Live coverage computations — single source of truth for the coverage cards,
  // stat cards, gaps charts and prescriptive rules (keeps the data consistent).
  function computeVaccineCoverage() {
    const children = getAllPurokRecords().filter(r => r.type === 'Child');
    const total = children.length;
    const list = (typeof VACCINES !== 'undefined' && Array.isArray(VACCINES))
      ? VACCINES
      : ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];
    return list.map(v => {
      const covered = children.filter(rec => Array.isArray(rec.vaccines) && rec.vaccines.includes(v)).length;
      return {
        name: v,
        total,
        covered,
        missing: total - covered,
        pct: total ? Math.round((covered / total) * 100) : 0
      };
    });
  }

  function computeMaternalCoverage() {
    const mothers = getAllPurokRecords().filter(r => r.type === 'Mother');
    const total = mothers.length;
    const tt = [];
    for (let dose = 1; dose <= 5; dose++) {
      const reached = mothers.filter(m => ttDoseLevel(m) >= dose).length;
      tt.push({ dose, reached, missing: total - reached, pct: total ? Math.round((reached / total) * 100) : 0 });
    }
    const ironCount = mothers.filter(m => !!m.iron).length;
    const bpCount = mothers.filter(m => isHighBP(m.bp)).length;
    return {
      total,
      tt,
      ironCount,
      ironPct: total ? Math.round((ironCount / total) * 100) : 0,
      ironMissing: total - ironCount,
      bpCount,
      bpPct: total ? Math.round((bpCount / total) * 100) : 0,
      normalBpPct: total ? Math.round(((total - bpCount) / total) * 100) : 0,
      tt5: tt.length ? tt[4] : { reached: 0, missing: 0, pct: 0 }
    };
  }

  // Filter records by date range
  function filterRecordsByRange(records, range) {
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const threeMonthsAgo = new Date(today);
    threeMonthsAgo.setMonth(threeMonthsAgo.getMonth() - 3);

    return records.filter(rec => {
      if (range === 'all') return true;
      const dates = [rec.nextVisitDate, rec.lastVisitDate]
        .filter(Boolean)
        .map(value => new Date(value))
        .filter(date => !Number.isNaN(date.getTime()));
      if (!dates.length) return false;

      switch (range) {
        case 'month':
          return dates.some(date => date.getMonth() === today.getMonth() && date.getFullYear() === today.getFullYear());
        case 'quarter':
          return dates.some(date => date >= threeMonthsAgo);
        case 'year':
          return dates.some(date => date.getFullYear() === today.getFullYear());
        case 'all':
        default:
          return true;
      }
    });
  }

  // Compute descriptive analytics
  function computeDescriptiveAnalytics() {
    const allRecords = getAllPurokRecords();
    const filtered = filterRecordsByRange(allRecords, currentAnalyticsRange);

    const total = filtered.length;
    const overdue = filtered.filter(r => r.status === 'Overdue').length;
    const dueMonth = filtered.filter(r => r.status === 'Due This Month').length;
    const completed = filtered.filter(r => r.status === 'Completed').length;

    // Update stat cards
    document.getElementById('analyticsTotalRecords').textContent = total;
    document.getElementById('analyticsOverdue').textContent = overdue;
    document.getElementById('analyticsDueMonth').textContent = dueMonth;
    document.getElementById('analyticsCompleted').textContent = completed;

    return { allRecords, filtered, total, overdue, dueMonth, completed };
  }

  // Open the local coverage modal for one Purok's children.
  function openLocalPurokVaccination(purokName) {
    const children = getAllPurokRecords().filter(r => r.type === 'Child' && r.purok === purokName);
    const fully = children.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v)));
    const incomplete = children.filter(c => !(Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v))));
    openCoverageList(
      `${purokName} — Vaccination Coverage`,
      fully,
      incomplete,
      `Fully vaccinated (${fully.length})`,
      `Needs follow-up (${incomplete.length})`,
      'vaccine',
    );
  }

  // Render bar chart: Records per Purok
  function renderBarChart(data) {
    const purokCounts = {};
    const purokOverdue = {};
    const purokDue = {};
    const purokCompleted = {};

    data.filtered.forEach(rec => {
      if (!purokCounts[rec.purok]) {
        purokCounts[rec.purok] = 0;
        purokOverdue[rec.purok] = 0;
        purokDue[rec.purok] = 0;
        purokCompleted[rec.purok] = 0;
      }
      purokCounts[rec.purok]++;
      if (rec.status === 'Overdue') purokOverdue[rec.purok]++;
      else if (rec.status === 'Due This Month') purokDue[rec.purok]++;
      else purokCompleted[rec.purok]++;
    });

    const labels = Object.keys(purokCounts);
    const ctx = document.getElementById('purokBarChart');
    if (!ctx) return;

    if (purokBarChartInstance) purokBarChartInstance.destroy();

    purokBarChartInstance = new Chart(ctx, {
      type: 'bar',
      data: {
        labels: labels,
        datasets: [
          {
            label: 'Overdue',
            data: labels.map(l => purokOverdue[l] || 0),
            backgroundColor: '#ef4444',
            borderRadius: 4
          },
          {
            label: 'Due This Month',
            data: labels.map(l => purokDue[l] || 0),
            backgroundColor: '#f59e0b',
            borderRadius: 4
          },
          {
            label: 'Completed',
            data: labels.map(l => purokCompleted[l] || 0),
            backgroundColor: '#22c55e',
            borderRadius: 4
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom' }
        },
        scales: {
          x: { stacked: true, grid: { display: false } },
          y: { stacked: true, beginAtZero: true, ticks: { stepSize: 1 } }
        },
        onClick: (event, elements) => {
          if (!elements.length) return;
          const label = labels[elements[0].index];
          if (label) openLocalPurokVaccination(label);
        },
        onHover: (event, elements) => {
          if (event.native && event.native.target) {
            event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
          }
        }
      }
    });
  }

  // Shared analytics helpers
  function setElText(id, text) {
    const el = document.getElementById(id);
    if (el) el.textContent = text;
  }

  function coverageBarClass(pct) {
    if (pct >= 80) return 'green';
    if (pct >= 50) return 'yellow';
    if (pct >= 30) return 'orange';
    return 'red';
  }

  function rangeRateClass(rate) {
    if (rate >= 80) return 'text-green';
    if (rate >= 50) return 'text-yellow';
    return 'text-red';
  }

  function ttDoseLevel(rec) {
    return parseInt(String(rec.ttDose).replace(/\D/g, ''), 10) || 0;
  }

  function isHighBP(bp) {
    if (!bp) return false;
    const match = String(bp).match(/(\d+)\s*\/\s*(\d+)/);
    if (!match) return false;
    return parseInt(match[1], 10) >= 130 || parseInt(match[2], 10) >= 80;
  }

  // Render vaccination coverage (clickable cards) — positive/negative balance
  function renderVaccineCoverage() {
    const container = document.getElementById('vaccCoverageList');
    if (!container) return;

    const vaccineStats = computeVaccineCoverage();
    if (vaccineStats.length === 0 || vaccineStats[0].total === 0) {
      container.innerHTML = '<p class="coverage-empty">No child records available.</p>';
      return;
    }

    container.innerHTML = vaccineStats.map(vax => {
      const barColor = coverageBarClass(vax.pct);
      return `
        <div class="coverage-card" data-cover="${escapeHtml(vax.name)}" title="View who received ${escapeHtml(vax.name)}">
          <div class="coverage-card-head">
            <span class="coverage-code">${escapeHtml(vax.name)}</span>
            <span class="coverage-pct text-${barColor}">${escapeHtml(vax.pct)}%</span>
          </div>
          <div class="coverage-stats">
            <span class="pos"><i class="fa-solid fa-circle-check"></i> <strong>${escapeHtml(vax.covered)}</strong> covered</span>
            <span class="${vax.missing > 0 ? 'neg' : 'pos'}"><i class="fa-solid fa-circle-xmark"></i> <strong>${escapeHtml(vax.missing)}</strong> missing</span>
          </div>
          <div class="progress-bg"><div class="progress-bar ${barColor}" style="width: ${escapeHtml(vax.pct)}%;"></div></div>
        </div>
      `;
    }).join('');
  }

  // Render maternal / prenatal coverage (clickable cards) — positive/negative balance
  function renderMaternalCoverage() {
    const container = document.getElementById('maternalCoverageList');
    if (!container) return;

    const mc = computeMaternalCoverage();
    if (mc.total === 0) {
      container.innerHTML = '<p class="coverage-empty">No maternal records available.</p>';
      return;
    }

    const cards = mc.tt.map(t => {
      const barColor = coverageBarClass(t.pct);
      return `
        <div class="coverage-card" data-cover="tt-${t.dose}" title="View who reached TT ${t.dose}">
          <div class="coverage-card-head">
            <span class="coverage-code">TT ${escapeHtml(t.dose)}</span>
            <span class="coverage-pct text-${barColor}">${escapeHtml(t.pct)}%</span>
          </div>
          <div class="coverage-stats">
            <span class="pos"><i class="fa-solid fa-circle-check"></i> <strong>${escapeHtml(t.reached)}</strong> reached</span>
            <span class="${t.missing > 0 ? 'neg' : 'pos'}"><i class="fa-solid fa-circle-xmark"></i> <strong>${escapeHtml(t.missing)}</strong> not yet</span>
          </div>
          <div class="progress-bg"><div class="progress-bar ${barColor}" style="width: ${escapeHtml(t.pct)}%;"></div></div>
        </div>
      `;
    });

    const ironBar = coverageBarClass(mc.ironPct);
    cards.push(`
      <div class="coverage-card" data-cover="iron" title="View mothers on iron supplementation">
        <div class="coverage-card-head">
          <span class="coverage-code">IRON</span>
          <span class="coverage-pct text-${ironBar}">${escapeHtml(mc.ironPct)}%</span>
        </div>
        <div class="coverage-stats">
          <span class="pos"><i class="fa-solid fa-circle-check"></i> <strong>${escapeHtml(mc.ironCount)}</strong> on iron</span>
          <span class="${mc.ironMissing > 0 ? 'neg' : 'pos'}"><i class="fa-solid fa-circle-xmark"></i> <strong>${escapeHtml(mc.ironMissing)}</strong> not taking</span>
        </div>
        <div class="progress-bg"><div class="progress-bar ${ironBar}" style="width: ${escapeHtml(mc.ironPct)}%;"></div></div>
      </div>
    `);

    cards.push(`
      <div class="coverage-card" data-cover="bp" title="View mothers with elevated blood pressure">
        <div class="coverage-card-head">
          <span class="coverage-code">HIGH BP</span>
          <span class="coverage-pct text-${mc.bpCount > 0 ? 'red' : 'green'}">${escapeHtml(mc.bpPct)}%</span>
        </div>
        <div class="coverage-stats">
          <span class="${mc.bpCount > 0 ? 'neg' : 'pos'}"><i class="fa-solid ${mc.bpCount > 0 ? 'fa-circle-xmark' : 'fa-circle-check'}"></i> <strong>${escapeHtml(mc.bpCount)}</strong> elevated</span>
          <span class="${mc.bpCount > 0 ? 'neg' : 'pos'}">${mc.bpCount === 0 ? '<strong>0</strong> at risk' : 'monitor closely'}</span>
        </div>
        <div class="progress-bg"><div class="progress-bar red" style="width: ${escapeHtml(mc.bpPct)}%;"></div></div>
      </div>
    `);

    container.innerHTML = cards.join('');
  }

  // Render coverage stat cards
  function renderCoverageStatCards() {
    const allRecords = getAllPurokRecords();
    const children = allRecords.filter(r => r.type === 'Child');

    const vaccineStats = computeVaccineCoverage();
    const totalVax = vaccineStats.reduce((s, v) => s + v.total, 0);
    const coveredVax = vaccineStats.reduce((s, v) => s + v.covered, 0);
    const avgVaccinePct = totalVax ? Math.round((coveredVax / totalVax) * 100) : 0;

    const fullyProtected = children.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v))).length;
    const maternal = computeMaternalCoverage();

    setElText('analyticsVaccineCoverage', `${avgVaccinePct}%`);
    setElText('analyticsFullyProtected', String(fullyProtected));
    setElText('analyticsTt5Coverage', `${maternal.tt5.pct}%`);
    setElText('analyticsHighBpMothers', String(maternal.bpCount));
  }

  // Render coverage gaps chart inside the coverage modal (vaccine or maternal panel)
  function renderModalGapChart() {
    const ctx = document.getElementById('modalGapChart');
    if (!ctx) return;

    if (modalGapChartInstance) modalGapChartInstance.destroy();

    let items;
    let title;
    if (modalChartType === 'maternal') {
      const mc = computeMaternalCoverage();
      items = [
        ...mc.tt.map(t => ({ label: `TT ${t.dose}`, pct: t.pct })),
        { label: 'IRON', pct: mc.ironPct },
        { label: 'NORMAL BP', pct: mc.normalBpPct }
      ];
      title = 'Maternal & Prenatal Coverage Gaps';
    } else {
      items = computeVaccineCoverage().map(v => ({ label: v.name, pct: v.pct }));
      title = 'Top Vaccination Gaps';
    }

    items.sort((a, b) => a.pct - b.pct);
    setElText('modalGapChartTitle', title);

    modalGapChartInstance = new Chart(ctx, {
      type: 'bar',
      data: {
        labels: items.map(i => i.label),
        datasets: [{
          label: 'Coverage %',
          data: items.map(i => i.pct),
          backgroundColor: items.map(i => i.pct >= 80 ? '#22c55e' : i.pct >= 50 ? '#f59e0b' : '#ef4444'),
          borderRadius: 4
        }]
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
          x: { beginAtZero: true, max: 100, grid: { display: false } },
          y: { grid: { display: false } }
        }
      }
    });
  }

  // Reset modal to the list view and destroy any open gaps chart
  function resetCoverageModalViews() {
    if (modalGapChartInstance) {
      modalGapChartInstance.destroy();
      modalGapChartInstance = null;
    }
    const listView = document.getElementById('coverageModalListView');
    const chartView = document.getElementById('coverageModalChartView');
    if (listView) listView.style.display = '';
    if (chartView) chartView.style.display = 'none';
  }

  // Render per-purok coverage table
  function renderPerPurokCoverage() {
    const tbody = document.getElementById('perPurokCoverageBody');
    if (!tbody) return;

    tbody.innerHTML = '';
    const allRecords = getAllPurokRecords();

    Object.keys(purokData).forEach(key => {
      const recs = allRecords.filter(r => r.purokKey === key);
      const children = recs.filter(r => r.type === 'Child');
      const mothers = recs.filter(r => r.type === 'Mother');

      const tt5Pct = mothers.length
        ? Math.round((mothers.filter(m => ttDoseLevel(m) >= 5).length / mothers.length) * 100)
        : 0;
      const ironPct = mothers.length
        ? Math.round((mothers.filter(m => !!m.iron).length / mothers.length) * 100)
        : 0;
      const bpCount = mothers.filter(m => isHighBP(m.bp)).length;
      const fully = children.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v)));
      const fullyPct = children.length ? Math.round((fully.length / children.length) * 100) : 0;

      const tr = document.createElement('tr');
      tr.innerHTML = `
        <td><strong>${escapeHtml(purokData[key].name)}</strong></td>
        <td>${escapeHtml(children.length)}</td>
        <td>${escapeHtml(mothers.length)}</td>
        <td class="${rangeRateClass(fullyPct)}">${escapeHtml(fullyPct)}%</td>
        <td class="${rangeRateClass(tt5Pct)}">${escapeHtml(tt5Pct)}%</td>
        <td class="${rangeRateClass(ironPct)}">${escapeHtml(ironPct)}%</td>
        <td><span class="status-pill status-${bpCount > 0 ? 'red' : 'green'}">${escapeHtml(bpCount)}</span></td>
      `;
      tr.style.cursor = 'pointer';
      tr.tabIndex = 0;
      tr.title = `View vaccinated children in ${purokData[key].name}`;
      const openPurok = () => openLocalPurokVaccination(purokData[key].name);
      tr.addEventListener('click', openPurok);
      tr.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          openPurok();
        }
      });
      tbody.appendChild(tr);
    });
  }

  // Render Strengths & Weaknesses summary (positive/negative balance)
  function renderStrengthsWeaknesses() {
    const strengthsEl = document.getElementById('swStrengthsList');
    const weaknessesEl = document.getElementById('swWeaknessesList');
    if (!strengthsEl || !weaknessesEl) return;

    strengthsEl.innerHTML = '';
    weaknessesEl.innerHTML = '';

    const addLi = (listEl, icon, text) => {
      const li = document.createElement('li');
      li.innerHTML = `<i class="fa-solid ${icon}"></i><span>${escapeHtml(text)}</span>`;
      listEl.appendChild(li);
    };

    const allRecords = getAllPurokRecords();
    const children = allRecords.filter(r => r.type === 'Child');
    const mothers = allRecords.filter(r => r.type === 'Mother');
    const vaccineStats = computeVaccineCoverage();
    const maternal = computeMaternalCoverage();

    // Vaccine strengths & weaknesses
    if (children.length > 0) {
      const bestVax = [...vaccineStats].sort((a, b) => b.pct - a.pct)[0];
      if (bestVax && bestVax.pct > 0) {
        addLi(strengthsEl, 'fa-circle-check', `${bestVax.name} is the most delivered vaccine at ${bestVax.pct}% (${bestVax.covered}/${bestVax.total} children).`);
      }
      vaccineStats
        .filter(v => v.total > 0 && v.pct < 70)
        .sort((a, b) => a.pct - b.pct)
        .forEach(v => {
          addLi(weaknessesEl, 'fa-triangle-exclamation', `${v.name} coverage is only ${v.pct}% — ${v.missing} child(ren) still missing this dose.`);
        });

      const fullyProtected = children.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v))).length;
      const fullyPct = Math.round((fullyProtected / children.length) * 100);
      if (fullyPct >= 70) {
        addLi(strengthsEl, 'fa-shield-halved', `${fullyPct}% of children are fully protected with all routine vaccines.`);
      } else {
        addLi(weaknessesEl, 'fa-shield-halved', `Only ${fullyPct}% of children are fully protected — ${children.length - fullyProtected} incomplete.`);
      }
    }

    // Maternal strengths & weaknesses
    if (mothers.length > 0) {
      if (maternal.tt5.pct >= 70) {
        addLi(strengthsEl, 'fa-person-pregnant', `${maternal.tt5.pct}% of mothers have completed TT5 (protective tetanus toxoid level).`);
      } else {
        addLi(weaknessesEl, 'fa-person-pregnant', `Only ${maternal.tt5.pct}% of mothers completed TT5 — ${maternal.tt5.missing} still below the protective level.`);
      }

      if (maternal.ironPct >= 70) {
        addLi(strengthsEl, 'fa-pills', `${maternal.ironPct}% of mothers are on iron supplementation.`);
      } else {
        addLi(weaknessesEl, 'fa-pills', `Only ${maternal.ironPct}% of mothers are on iron — ${maternal.ironMissing} not taking supplement.`);
      }

      if (maternal.bpCount === 0) {
        addLi(strengthsEl, 'fa-heart-pulse', 'No mothers with elevated blood pressure — maternal monitoring looks healthy.');
      } else {
        addLi(weaknessesEl, 'fa-heart-pulse', `${maternal.bpCount} mother(s) have elevated blood pressure and need close monitoring.`);
      }
    }

    // Purok-level strengths & weaknesses
    const purokOverdue = {};
    allRecords.forEach(rec => {
      if (!purokOverdue[rec.purok]) purokOverdue[rec.purok] = { name: rec.purok, overdue: 0 };
      if (rec.status === 'Overdue') purokOverdue[rec.purok].overdue++;
    });
    const cleanPuroks = Object.values(purokOverdue).filter(p => p.overdue === 0);
    const overduePuroks = Object.values(purokOverdue).filter(p => p.overdue > 0).sort((a, b) => b.overdue - a.overdue);

    if (cleanPuroks.length > 0) {
      addLi(strengthsEl, 'fa-thumbs-up', `${cleanPuroks.length} purok(s) have zero overdue visits: ${cleanPuroks.map(p => p.name).join(', ')}.`);
    }
    if (overduePuroks.length > 0) {
      addLi(weaknessesEl, 'fa-clock', `${overduePuroks.length} purok(s) have overdue visits (worst: ${overduePuroks[0].name}, ${overduePuroks[0].overdue} overdue record(s)).`);
    }

    // Per-purok full-immunization leaders & laggards
    const perPurokFully = [];
    Object.keys(purokData).forEach(key => {
      const kids = allRecords.filter(r => r.purokKey === key && r.type === 'Child');
      if (kids.length === 0) return;
      const pct = Math.round((kids.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v))).length / kids.length) * 100);
      perPurokFully.push({ name: purokData[key].name, pct });
    });
    if (perPurokFully.length > 0) {
      const leaders = perPurokFully.sort((a, b) => b.pct - a.pct);
      const leader = leaders[0];
      addLi(strengthsEl, 'fa-trophy', leader.pct >= 80
        ? `${leader.name} leads full immunization at ${leader.pct}%.`
        : `${leader.name} has the highest full immunization rate at ${leader.pct}%.`);
      leaders.filter(p => p.pct < 50).forEach(p => {
        addLi(weaknessesEl, 'fa-location-dot', `${p.name} is below 50% full immunization (${p.pct}%).`);
      });
    }

    if (strengthsEl.children.length === 0) {
      addLi(strengthsEl, 'fa-info-circle', 'No highlights available yet.');
    }
    if (weaknessesEl.children.length === 0) {
      addLi(weaknessesEl, 'fa-circle-check', 'No weaknesses detected.');
    }
  }

  // ========== COVERAGE DETAILS MODAL (who is covered vs not) ==========
  function buildCoverageNameList(items) {
    if (!items.length) return '<li class="coverage-list-empty">No one in this group</li>';
    return items.map(item =>
      `<li data-code="${escapeHtml(item.code || '')}"><i class="fa-solid fa-circle"></i><strong class="name-link" title="View remaining vaccines/injections">${escapeHtml(item.name)}</strong><span>Purok ${escapeHtml(item.purok)}</span></li>`
    ).join('');
  }

  function openCoverageList(title, covered, pending, coveredHeading, pendingHeading, panelType) {
    const modal = document.getElementById('coverageListModal');
    if (!modal) return;
    modalChartType = panelType === 'maternal' ? 'maternal' : 'vaccine';
    setElText('coverageListTitle', title);
    setElText('coverageListCoveredTitle', coveredHeading);
    setElText('coverageListPendingTitle', pendingHeading);
    const coveredEl = document.getElementById('coverageListCovered');
    const pendingEl = document.getElementById('coverageListPending');
    if (coveredEl) coveredEl.innerHTML = buildCoverageNameList(covered);
    if (pendingEl) pendingEl.innerHTML = buildCoverageNameList(pending);
    const gapsBtn = document.getElementById('btnShowGapsChart');
    if (gapsBtn) {
      gapsBtn.innerHTML = `<i class="fa-solid fa-chart-column"></i> View ${modalChartType === 'maternal' ? 'Maternal Gaps' : 'Vaccine Gaps'} Chart`;
    }
    resetCoverageModalViews();
    modal.style.display = 'flex';
  }

  function closeCoverageList() {
    resetCoverageModalViews();
    const modal = document.getElementById('coverageListModal');
    if (modal) modal.style.display = 'none';
  }

  // ========== RECORD DETAIL MODAL (remaining vaccines / injections per person) ==========
  function buildRecordCodeMap() {
    const map = {};
    getAllPurokRecords().forEach(rec => { map[rec.code] = rec; });
    return map;
  }

  function renderRecordDetail(code) {
    const rec = buildRecordCodeMap()[code];
    if (!rec) return;

    const isChild = rec.type === 'Child';
    const isAnimalBite = rec.type === 'AnimalBite';
    const isReferral = rec.type === 'Referral';
    const iconEl = document.getElementById('recordDetailIcon');
    if (iconEl) iconEl.innerHTML = isAnimalBite
      ? '<i class="fa-solid fa-paw"></i>'
      : (isReferral ? '<i class="fa-solid fa-arrow-up-right-dots"></i>' : (isChild
        ? '<i class="fa-solid fa-child"></i>'
        : '<i class="fa-solid fa-person-pregnant"></i>'));
    setElText('recordDetailName', rec.name);
    setElText('recordDetailMeta', `${rec.type} · ${rec.code} · Purok ${rec.purok} · ${rec.address || 'No address'}`);

    const body = document.getElementById('recordDetailBody');
    if (!body) return;

    let html = '';
    if (isAnimalBite) {
      const had = Array.isArray(rec.doses) ? rec.doses : [];
      const missed = rec.pepStatus === 'Due' || rec.pepStatus === 'On-going';
      const pepLabels = typeof PEP_DOSES !== 'undefined' ? PEP_DOSES : ['D0', 'D3', 'D7', 'D28'];
      html = `
        <div class="detail-banner ${missed ? 'warn' : 'success'}">
          <i class="fa-solid ${missed ? 'fa-triangle-exclamation' : 'fa-shield-halved'}"></i>
          <span>${missed
            ? `${escapeHtml(rec.pepStatus)} — anti-rabies post-exposure prophylaxis course still in progress (${had.length}/4 doses given).`
            : `${escapeHtml(rec.pepStatus)} — anti-rabies PEP ${rec.pepStatus === 'Complete' ? 'series completed' : 'course in schedule'} (${had.length}/4 doses given).`}</span>
        </div>
        <div class="detail-summary">${escapeHtml(rec.category || 'Category I')} · ${escapeHtml(rec.animal || '—')} ${rec.animalStatus === 'Stray' ? '(stray)' : '(owned)'}</div>
        <div class="chips-label">PEP schedule received:</div>
        <div class="chip-row">
          ${pepLabels.map(label => {
            const has = had.includes(label);
            return `<span class="chip-missing" style="${has ? 'background:rgba(34,197,94,0.15);color:#16a34a;' : ''}"><i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i> ${label}</span>`;
          }).join('')}
        </div>
        <div class="detail-grid">
          <div class="detail-row ${rec.rig ? 'ok' : 'miss'}">
            <i class="fa-solid ${rec.rig ? 'fa-circle-check' : 'fa-circle-xmark'}"></i>
            <span class="detail-label">RIG Given</span>
            <span class="detail-status">${rec.rig ? 'Yes' : 'No'}</span>
          </div>
          <div class="detail-row ${rec.referredTo ? 'ok' : 'miss'}">
            <i class="fa-solid ${rec.referredTo ? 'fa-circle-arrow-up-right' : 'fa-circle-info'}"></i>
            <span class="detail-label">Referred To</span>
            <span class="detail-status">${escapeHtml(rec.referredTo || 'Not referred')}</span>
          </div>
          <div class="detail-row ${rec.nextPepDate ? 'ok' : 'miss'}">
            <i class="fa-solid fa-calendar-days"></i>
            <span class="detail-label">Next PEP Dose</span>
            <span class="detail-status">${escapeHtml(rec.nextPepDate ? String(rec.nextPepDate) : '—')}</span>
          </div>
        </div>
        <div class="detail-summary" style="font-size:11px; color:#64748b;">
          <i class="fa-solid fa-user-shield"></i> Encoded by ${escapeHtml(rec.referredBy || '—')} · Wound care: ${escapeHtml(rec.woundCare || '—')}
        </div>
      `;
    } else if (isReferral) {
      html = `
        <div class="detail-banner ${rec.referralStatus === 'Rejected' ? 'warn' : 'success'}">
          <i class="fa-solid ${rec.referralStatus === 'Pending' ? 'fa-clock' : (rec.referralStatus === 'Rejected' ? 'fa-triangle-exclamation' : 'fa-circle-check')}"></i>
          <span>Referral is <strong>${escapeHtml(rec.referralStatus)}</strong> — ${escapeHtml(rec.reason || 'see referral details')}.</span>
        </div>
        <div class="detail-summary">${escapeHtml(rec.patientType || 'General')} patient · referred by <strong>${escapeHtml(rec.referredBy || '—')}</strong></div>
        <div class="detail-grid">
          <div class="detail-row ok">
            <i class="fa-solid fa-hospital"></i>
            <span class="detail-label">Facility</span>
            <span class="detail-status">${escapeHtml(rec.referredTo || '—')}</span>
          </div>
          <div class="detail-row ok">
            <i class="fa-solid fa-calendar-days"></i>
            <span class="detail-label">Refer Date</span>
            <span class="detail-status">${escapeHtml(rec.referDate ? String(rec.referDate) : '—')}</span>
          </div>
          <div class="detail-row ${rec.referralStatus === 'Pending' || rec.referralStatus === 'Rejected' ? 'miss' : 'ok'}">
            <i class="fa-solid ${rec.referralStatus === 'Pending' || rec.referralStatus === 'Rejected' ? 'fa-circle-exclamation' : 'fa-circle-check'}"></i>
            <span class="detail-label">Referral Status</span>
            <span class="detail-status">${escapeHtml(rec.referralStatus)}</span>
          </div>
        </div>
      `;
    } else if (isChild) {
      const had = Array.isArray(rec.vaccines) ? rec.vaccines : [];
      const missingNames = VACCINES.filter(v => !had.includes(v));

      html = `
        <div class="detail-banner ${missingNames.length === 0 ? 'success' : 'warn'}">
          <i class="fa-solid ${missingNames.length === 0 ? 'fa-shield-halved' : 'fa-triangle-exclamation'}"></i>
          <span>${missingNames.length === 0
            ? 'Fully vaccinated — all routine vaccine doses received.'
            : `${missingNames.length} of ${VACCINES.length} routine vaccine(s) still missing.`}</span>
        </div>
        <div class="detail-summary">${had.length}/${VACCINES.length} vaccines received</div>
        <div class="detail-grid">
          ${VACCINES.map(v => {
            const has = had.includes(v);
            return `
              <div class="detail-row ${has ? 'ok' : 'miss'}">
                <i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i>
                <span class="detail-label">${v}</span>
                <span class="detail-status">${has ? 'Received' : 'Missing'}</span>
              </div>`;
          }).join('')}
        </div>
        ${missingNames.length ? `
          <div class="chips-label">Not yet vaccinated:</div>
          <div class="chip-row">${missingNames.map(n => `<span class="chip-missing">${n}</span>`).join('')}</div>
        ` : ''}
      `;
    } else {
      const level = ttDoseLevel(rec);
      const missingTt = 5 - level;
      const missingIron = rec.iron ? 0 : 1;
      const missingTotal = missingTt + missingIron;
      const bpReading = rec.bp ? String(rec.bp) : '';
      const bpHigh = isHighBP(rec.bp);
      const bpStatus = !bpReading ? 'No reading' : (bpHigh ? 'Elevated' : 'Normal');
      const bpClass = !bpReading ? 'na' : (bpHigh ? 'miss' : 'ok');
      const ttRows = [];
      for (let dose = 1; dose <= 5; dose++) {
        const has = level >= dose;
        ttRows.push(`
          <div class="detail-row ${has ? 'ok' : 'miss'}">
            <i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i>
            <span class="detail-label">TT ${dose}</span>
            <span class="detail-status">${has ? 'Received' : 'Missing'}</span>
          </div>`);
      }

      html = `
        <div class="detail-banner ${missingTotal === 0 ? 'success' : 'warn'}">
          <i class="fa-solid ${missingTotal === 0 ? 'fa-shield-halved' : 'fa-triangle-exclamation'}"></i>
          <span>${missingTotal === 0
            ? 'All routine maternal injections are up to date.'
            : `${missingTotal} injection item(s) still missing${missingIron ? ' (including iron supplementation)' : ''}.`}</span>
        </div>
        <div class="detail-summary">Current TT level: <strong>${level > 0 ? `TT ${level}` : 'None yet'}</strong></div>
        <div class="detail-grid">
          ${ttRows.join('')}
          <div class="detail-row ${rec.iron ? 'ok' : 'miss'}">
            <i class="fa-solid ${rec.iron ? 'fa-circle-check' : 'fa-circle-xmark'}"></i>
            <span class="detail-label">Iron Supplementation</span>
            <span class="detail-status">${rec.iron ? 'Received' : 'Missing'}</span>
          </div>
          <div class="detail-row ${bpClass}">
            <i class="fa-solid ${!bpReading ? 'fa-circle-info' : (bpHigh ? 'fa-circle-exclamation' : 'fa-circle-check')}"></i>
            <span class="detail-label">Blood Pressure</span>
            <span class="detail-status">${bpReading ? `${bpReading} — ${bpStatus}` : bpStatus}</span>
          </div>
        </div>
        ${missingTt > 0 ? `
          <div class="chips-label">Remaining tetanus toxoid doses:</div>
          <div class="chip-row">${Array.from({ length: missingTt }, (_, i) => `<span class="chip-missing">TT ${level + 1 + i}</span>`).join('')}</div>
        ` : ''}
      `;
    }

    body.innerHTML = html;
    const modal = document.getElementById('recordDetailModal');
    if (modal) modal.style.display = 'flex';
  }

  function closeRecordDetail() {
    const modal = document.getElementById('recordDetailModal');
    if (modal) modal.style.display = 'none';
    const body = document.getElementById('recordDetailBody');
    if (body) body.innerHTML = '';
  }

  function handleCoverageCardClick(card) {
    const key = card.getAttribute('data-cover');
    if (!key) return;

    const allRecords = getAllPurokRecords();
    const children = allRecords.filter(r => r.type === 'Child');
    const mothers = allRecords.filter(r => r.type === 'Mother');

    if (VACCINES.indexOf(key) !== -1) {
      const covered = children.filter(c => Array.isArray(c.vaccines) && c.vaccines.includes(key));
      const pending = children.filter(c => !(Array.isArray(c.vaccines) && c.vaccines.includes(key)));
      openCoverageList(`${key} — Vaccination Coverage`, covered, pending,
        `Vaccinated (${covered.length})`, `Not yet vaccinated (${pending.length})`, 'vaccine');
    } else if (key.indexOf('tt-') === 0) {
      const dose = parseInt(key.split('-')[1], 10) || 1;
      const covered = mothers.filter(m => ttDoseLevel(m) >= dose);
      const pending = mothers.filter(m => !(ttDoseLevel(m) >= dose));
      openCoverageList(`TT ${dose} — Immunization Coverage`, covered, pending,
        `Reached TT ${dose} (${covered.length})`, `Not yet reached (${pending.length})`, 'maternal');
    } else if (key === 'iron') {
      const covered = mothers.filter(m => !!m.iron);
      const pending = mothers.filter(m => !m.iron);
      openCoverageList('IRON — Iron Supplementation', covered, pending,
        `Taking iron (${covered.length})`, `Not taking (${pending.length})`, 'maternal');
    } else if (key === 'bp') {
      const covered = mothers.filter(m => isHighBP(m.bp));
      const pending = mothers.filter(m => !isHighBP(m.bp));
      openCoverageList('HIGH BP — Blood Pressure Monitoring', covered, pending,
        `Elevated BP (${covered.length})`, `Normal BP (${pending.length})`, 'maternal');
    }
  }

  // ========== CSV EXPORTS ==========
  function downloadCsv(filename, rows) {
    const csv = rows.map(row => row.map(value => {
      const s = String(value == null ? '' : value);
      return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
    }).join(',')).join('\r\n');

    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
  }

  function exportVaccineCsv() {
    const children = getAllPurokRecords().filter(r => r.type === 'Child');
    const rows = [['Name', 'Purok', 'Address', 'Vaccines Received', 'Missing Vaccines']];
    children.forEach(c => {
      const had = Array.isArray(c.vaccines) ? c.vaccines : [];
      const missing = VACCINES.filter(v => !had.includes(v)).join(', ') || 'None';
      rows.push([c.name, c.purok, c.address, had.join(', ') || 'None', missing]);
    });
    downloadCsv('vaccination-coverage-report.csv', rows);
  }

  function exportMaternalCsv() {
    const mothers = getAllPurokRecords().filter(r => r.type === 'Mother');
    const rows = [['Name', 'Purok', 'Address', 'TT Dose', 'Iron Supplement', 'Blood Pressure']];
    mothers.forEach(m => {
      rows.push([m.name, m.purok, m.address, m.ttDose || 'None', m.iron ? 'Yes' : 'No', m.bp || 'N/A']);
    });
    downloadCsv('maternal-prenatal-coverage-report.csv', rows);
  }

  // Coverage card delegation (vaccine + maternal)
  ['vaccCoverageList', 'maternalCoverageList'].forEach(id => {
    const container = document.getElementById(id);
    if (container) {
      container.addEventListener('click', function(e) {
        const card = e.target.closest ? e.target.closest('.coverage-card') : null;
        if (card) handleCoverageCardClick(card);
      });
    }
  });

  // Modal + export bindings
  const closeCoverageBtn = document.getElementById('closeCoverageListBtn');
  if (closeCoverageBtn) closeCoverageBtn.addEventListener('click', closeCoverageList);
  const coverageModal = document.getElementById('coverageListModal');
  if (coverageModal) {
    coverageModal.addEventListener('click', function(e) {
      if (e.target === coverageModal) closeCoverageList();
    });
  }
  document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    const slipModal = document.getElementById('biteSlipModal');
    if (slipModal && slipModal.style.display === 'flex') {
      adminCloseBiteSlip();
      return;
    }
    const detailModal = document.getElementById('recordDetailModal');
    if (detailModal && detailModal.style.display === 'flex') {
      closeRecordDetail();
      return;
    }
    closeCoverageList();
  });
  const btnExportVaccine = document.getElementById('btnExportVaccineCsv');
  if (btnExportVaccine) btnExportVaccine.addEventListener('click', exportVaccineCsv);
  const btnExportMaternal = document.getElementById('btnExportMaternalCsv');
  if (btnExportMaternal) btnExportMaternal.addEventListener('click', exportMaternalCsv);

  // Modal gaps-chart toggle
  const btnShowGaps = document.getElementById('btnShowGapsChart');
  if (btnShowGaps) {
    btnShowGaps.addEventListener('click', function() {
      const listView = document.getElementById('coverageModalListView');
      const chartView = document.getElementById('coverageModalChartView');
      if (listView) listView.style.display = 'none';
      if (chartView) chartView.style.display = '';
      renderModalGapChart();
    });
  }
  const btnBackToList = document.getElementById('btnBackToList');
  if (btnBackToList) {
    btnBackToList.addEventListener('click', resetCoverageModalViews);
  }

  // Record detail modal bindings
  const closeRecordDetailBtn = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtn) closeRecordDetailBtn.addEventListener('click', closeRecordDetail);
  const recordDetailModal = document.getElementById('recordDetailModal');
  if (recordDetailModal) {
    recordDetailModal.addEventListener('click', function(e) {
      if (e.target === recordDetailModal) closeRecordDetail();
    });
  }

  // Clicking a name inside the coverage modal opens that person's remaining vaccines/injections
  ['coverageListCovered', 'coverageListPending'].forEach(id => {
    const nameList = document.getElementById(id);
    if (nameList) {
      nameList.addEventListener('click', function(e) {
        const li = e.target.closest ? e.target.closest('li[data-code]') : null;
        if (!li) return;
        const code = li.getAttribute('data-code');
        if (code) renderRecordDetail(code);
      });
    }
  });

  // Clicking a name in the Purok Masterlists table opens the same detail modal
  const masterTableBody = document.getElementById('purok-table-body');
  if (masterTableBody) {
    masterTableBody.addEventListener('click', function(e) {
      const nameCell = e.target.closest ? e.target.closest('.person-name') : null;
      if (!nameCell) return;
      const code = nameCell.getAttribute('data-code');
      if (code) renderRecordDetail(code);
    });
  }

  // Capture-phase fallback so name clicks always open the detail modal even if another
  // handler ever calls stopPropagation() (covers coverage lists + masterlist names).
  document.addEventListener('click', function(e) {
    const el = e.target && e.target.closest ? e.target.closest('[data-code]') : null;
    if (!el) return;
    const code = el.getAttribute('data-code');
    if (!code) return;
    renderRecordDetail(code);
  }, true);

  // ============================================================
  // PRESCRIPTIVE ANALYTICS
  // ============================================================

  // Compute prescriptive analytics
  function computePrescriptiveAnalytics(data) {
    // Purok priority ranking (by overdue count descending)
    const purokStats = {};
    data.allRecords.forEach(rec => {
      if (!purokStats[rec.purok]) {
        purokStats[rec.purok] = { name: rec.purok, total: 0, overdue: 0, due: 0, completed: 0, bhws: '' };
      }
      purokStats[rec.purok].total++;
      if (rec.status === 'Overdue') purokStats[rec.purok].overdue++;
      else if (rec.status === 'Due This Month') purokStats[rec.purok].due++;
      else purokStats[rec.purok].completed++;
    });

    // Get BHW assignments from live credentials (fallback to purokData strings)
    Object.keys(purokData).forEach(key => {
      const purok = purokData[key];
      if (purokStats[purok.name]) {
        purokStats[purok.name].bhws = (typeof getPurokBhwNames === 'function' && getPurokBhwNames(key)) || purok.bhws;
      }
    });

    const ranked = Object.values(purokStats).sort((a, b) => b.overdue - a.overdue);

    // Shared coverage metrics — single source, matches the cards & modal charts
    const allChildren = data.allRecords.filter(r => r.type === 'Child');
    const allMothers = data.allRecords.filter(r => r.type === 'Mother');
    const vaccineStats = computeVaccineCoverage();
    const maternal = computeMaternalCoverage();
    const fullyProtected = allChildren.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v))).length;
    const fullyPct = allChildren.length ? Math.round((fullyProtected / allChildren.length) * 100) : 0;

    const recommendations = [];
    const highlights = [];
    const highOverdue = ranked.filter(p => p.overdue > 0);
    const lowCompleted = ranked.filter(p => p.completed === 0 && p.total > 0);
    const dueRecords = data.filtered.filter(r => r.status === 'Due This Month');
    const cleanPuroks = ranked.filter(p => p.overdue === 0);

    // HIGHLIGHTS — what is going well (positives)
    if (allChildren.length > 0) {
      const bestVax = [...vaccineStats].sort((a, b) => b.pct - a.pct)[0];
      if (bestVax && bestVax.pct >= 80) {
        highlights.push({
          type: 'highlight',
          icon: 'fa-circle-check',
          text: `${bestVax.name} is strongly covered at ${bestVax.pct}% (${bestVax.covered}/${bestVax.total} children).`
        });
      }
      if (fullyPct >= 70 && fullyPct > 0) {
        highlights.push({
          type: 'highlight',
          icon: 'fa-shield-halved',
          text: `${fullyPct}% of children are fully protected with all routine vaccines.`
        });
      }
    }
    if (allMothers.length > 0) {
      if (maternal.tt5.pct >= 70) {
        highlights.push({
          type: 'highlight',
          icon: 'fa-person-pregnant',
          text: `${maternal.tt5.pct}% of mothers have completed TT5 — protective tetanus toxoid coverage is on target.`
        });
      }
      if (maternal.bpCount === 0) {
        highlights.push({
          type: 'highlight',
          icon: 'fa-heart-pulse',
          text: 'No elevated blood pressure cases among mothers — maternal monitoring looks healthy.'
        });
      }
    }
    if (cleanPuroks.length > 0) {
      highlights.push({
        type: 'highlight',
        icon: 'fa-thumbs-up',
        text: `Purok(s) ${cleanPuroks.map(p => p.name).join(', ')} are on schedule with zero overdue visits.`
      });
    }
    recommendations.push(...highlights);

    // ACTIONS — negatives & risks
    if (highOverdue.length > 0) {
      const names = highOverdue.map(p => p.name).join(', ');
      recommendations.push({
        type: 'urgent',
        icon: 'fa-triangle-exclamation',
        text: `${highOverdue.length} purok(s) have overdue visits: ${names}. Increase BHW visit frequency in these areas.`
      });
    }

    if (lowCompleted.length > 0) {
      const names = lowCompleted.map(p => p.name).join(', ');
      recommendations.push({
        type: 'warning',
        icon: 'fa-circle-exclamation',
        text: `${names} have zero completed visits. Conduct community health outreach to improve coverage.`
      });
    }

    if (dueRecords.length > 0) {
      recommendations.push({
        type: 'info',
        icon: 'fa-calendar-check',
        text: `${dueRecords.length} record(s) are due this month. Schedule follow-up visits to prevent them from becoming overdue.`
      });
    }

    // Coverage-based recommendations
    if (allChildren.length > 0) {
      const lowVax = vaccineStats.filter(v => v.total > 0 && v.pct < 70);
      if (lowVax.length > 0) {
        const names = lowVax.map(v => `${v.name} (${v.pct}%)`).join(', ');
        recommendations.push({
          type: lowVax.length >= 2 ? 'urgent' : 'warning',
          icon: 'fa-syringe',
          text: `Low vaccination coverage in ${names}. Organize an immunization catch-up drive for children still missing these vaccines.`
        });
      }

      if (fullyPct < 70 && allChildren.length > 0) {
        recommendations.push({
          type: 'warning',
          icon: 'fa-shield-halved',
          text: `Only ${fullyPct}% of children are fully protected (all routine vaccines). Prioritize follow-up for the ${allChildren.length - fullyProtected} incomplete children.`
        });
      }
    }

    if (allMothers.length > 0) {
      if (maternal.tt5.pct < 70) {
        recommendations.push({
          type: 'warning',
          icon: 'fa-person-pregnant',
          text: `Only ${maternal.tt5.pct}% of mothers have completed TT5. Schedule tetanus toxoid catch-up doses for the ${maternal.tt5.missing} mothers below the protective level.`
        });
      }

      if (maternal.bpCount > 0) {
        recommendations.push({
          type: maternal.bpCount >= 2 ? 'urgent' : 'warning',
          icon: 'fa-heart-pulse',
          text: `${maternal.bpCount} mother(s) have elevated blood pressure. Prioritize BP re-checks and referral for close monitoring.`
        });
      }
    }

    // Puroks with low full-immunization coverage feed into priority actions
    const purokCoverageStats = {};
    data.allRecords.forEach(rec => {
      if (!purokCoverageStats[rec.purok]) {
        purokCoverageStats[rec.purok] = { name: rec.purok, children: [], mothers: [], overdue: 0 };
      }
      if (rec.type === 'Child') purokCoverageStats[rec.purok].children.push(rec);
      else if (rec.type === 'Mother') purokCoverageStats[rec.purok].mothers.push(rec);
      if (rec.status === 'Overdue') purokCoverageStats[rec.purok].overdue++;
    });
    const purokEntries = Object.values(purokCoverageStats);
    const lowCoveragePuroks = purokEntries.filter(p => p.children.length > 0 &&
      p.children.filter(c => Array.isArray(c.vaccines) && VACCINES.every(v => c.vaccines.includes(v))).length / p.children.length < 0.5);
    if (lowCoveragePuroks.length > 0 && lowCoveragePuroks.length < purokEntries.length) {
      const names = lowCoveragePuroks.map(p => p.name).join(', ');
      recommendations.push({
        type: 'warning',
        icon: 'fa-location-dot',
        text: `Puroks ${names} have below 50% full immunization. These areas need focused outreach and additional BHW visits.`
      });
    }

    // BHW workload recommendations (derived from live purok assignments)
    const bhwWorkload = {};
    (window.BHW_CREDENTIALS || []).forEach(user => {
      if (user.status !== 'active' || !Array.isArray(user.assignedPuroks) || user.assignedPuroks.length === 0) return;

      const name = user.middleInitial
        ? `${user.firstName} ${user.middleInitial}. ${user.lastName}`
        : `${user.firstName} ${user.lastName}`;

      const workload = { puroks: new Set(), total: 0, overdue: 0, due: 0 };
      user.assignedPuroks.forEach(key => {
        const purokName = purokData[key] ? purokData[key].name : key;
        data.allRecords.filter(r => r.purokKey === key).forEach(rec => {
          workload.puroks.add(purokName);
          workload.total++;
          if (rec.status === 'Overdue') workload.overdue++;
          else if (rec.status === 'Due This Month') workload.due++;
        });
      });

      bhwWorkload[name] = workload;
    });

    const overloaded = Object.entries(bhwWorkload).filter(([, w]) => w.overdue >= 2);
    if (overloaded.length > 0) {
      const names = overloaded.map(([name]) => name).join(', ');
      recommendations.push({
        type: 'urgent',
        icon: 'fa-user-clock',
        text: `BHW(s) ${names} have 2+ overdue records. Consider redistributing workload or providing additional support.`
      });
    }

    // Fallback: nothing needs action (highlights-only counts as on track)
    const hasActions = recommendations.some(r => r.type !== 'highlight');
    if (!hasActions) {
      recommendations.push({
        type: 'success',
        icon: 'fa-circle-check',
        text: 'All records are on track. No immediate action required.'
      });
    }

    return { ranked, recommendations, bhwWorkload };
  }

  // Render priority ranking
  function renderPriorityRanking(ranked) {
    const container = document.getElementById('priorityRanking');
    if (!container) return;

    container.innerHTML = '';
    ranked.forEach((purok, idx) => {
      const priorityLevel = purok.overdue >= 2 ? 'High' : purok.overdue >= 1 ? 'Medium' : 'Low';
      const priorityColor = purok.overdue >= 2 ? 'red' : purok.overdue >= 1 ? 'yellow' : 'green';

      container.innerHTML += `
        <div class="priority-item">
          <div class="priority-rank">${idx + 1}</div>
          <div class="priority-info">
            <strong>Purok ${escapeHtml(purok.name)}</strong>
            <span>${escapeHtml(purok.total)} records — ${escapeHtml(purok.overdue)} overdue, ${escapeHtml(purok.due)} due, ${escapeHtml(purok.completed)} completed</span>
          </div>
          <span class="status-pill status-${priorityColor}">${priorityLevel} Priority</span>
        </div>
      `;
    });
  }

  // Render recommendations
  function renderRecommendations(recommendations) {
    const container = document.getElementById('recommendationsPanel');
    if (!container) return;

    container.innerHTML = '';
    recommendations.forEach(rec => {
      let bgColor = 'rgba(6, 182, 212, 0.08)';
      let borderColor = 'rgba(6, 182, 212, 0.3)';
      let iconColor = '#06b6d4';

      if (rec.type === 'urgent') {
        bgColor = 'rgba(239, 68, 68, 0.08)';
        borderColor = 'rgba(239, 68, 68, 0.3)';
        iconColor = '#ef4444';
      } else if (rec.type === 'warning') {
        bgColor = 'rgba(245, 158, 11, 0.08)';
        borderColor = 'rgba(245, 158, 11, 0.3)';
        iconColor = '#f59e0b';
      } else if (rec.type === 'success' || rec.type === 'highlight') {
        bgColor = 'rgba(34, 197, 94, 0.08)';
        borderColor = 'rgba(34, 197, 94, 0.3)';
        iconColor = '#16a34a';
      }

      container.innerHTML += `
        <div class="recommendation-item" style="background: ${bgColor}; border: 1px solid ${borderColor}; border-radius: 8px; padding: 14px 16px; margin-bottom: 10px;">
          <div style="display: flex; align-items: flex-start; gap: 12px;">
            <i class="fa-solid ${escapeHtml(rec.icon)}" style="color: ${iconColor}; font-size: 18px; margin-top: 2px;"></i>
            <p style="font-size: 14px; line-height: 1.5; margin: 0;">${escapeHtml(rec.text)}</p>
          </div>
        </div>
      `;
    });
  }

  // Render BHW workload table
  function renderBhwWorkload(bhwWorkload) {
    const tbody = document.getElementById('bhwWorkloadTable');
    if (!tbody) return;

    tbody.innerHTML = '';
    const entries = Object.entries(bhwWorkload).sort((a, b) => b[1].overdue - a[1].overdue);

    entries.forEach(([name, w]) => {
      const puroks = Array.from(w.puroks).join(', ');
      let workloadStatus = 'Normal';
      let statusClass = 'green';
      if (w.overdue >= 2) {
        workloadStatus = 'Overloaded';
        statusClass = 'red';
      } else if (w.overdue >= 1 || w.due >= 3) {
        workloadStatus = 'Busy';
        statusClass = 'yellow';
      }

      const row = document.createElement('tr');
      row.innerHTML = `
        <td><strong>${escapeHtml(name)}</strong></td>
        <td>${escapeHtml(puroks)}</td>
        <td>${escapeHtml(w.total)}</td>
        <td><span class="status-pill status-${w.overdue > 0 ? 'red' : 'green'}">${escapeHtml(w.overdue)}</span></td>
        <td><span class="status-pill status-${w.due > 0 ? 'yellow' : 'green'}">${escapeHtml(w.due)}</span></td>
        <td><span class="status-pill status-${statusClass}">${escapeHtml(workloadStatus)}</span></td>
      `;
      tbody.appendChild(row);
    });
  }

  // Master render function for analytics
  function renderAnalytics() {
    const data = computeDescriptiveAnalytics();
    renderBarChart(data);
    renderCoverageStatCards();
    renderVaccineCoverage();
    renderMaternalCoverage();
    renderPerPurokCoverage();
    renderStrengthsWeaknesses();

    const prescriptive = computePrescriptiveAnalytics(data);
    renderPriorityRanking(prescriptive.ranked);
    renderRecommendations(prescriptive.recommendations);
    renderBhwWorkload(prescriptive.bhwWorkload);
  }

  // Date range filter buttons
  const dateFilterBtns = document.querySelectorAll('.analytics-date-filter .btn-quick-date');
  dateFilterBtns.forEach(btn => {
    btn.addEventListener('click', function() {
      dateFilterBtns.forEach(b => b.classList.remove('active'));
      this.classList.add('active');
      currentAnalyticsRange = this.getAttribute('data-range');
      renderAnalytics();
    });
  });


  // ===== REPORTS TABS: Report & Exports | Analytics =====
  function initReportsTabs() {
    const section = document.getElementById('data-analytics-section');
    if (!section || section.dataset.reportsTabsInit) return;
    section.dataset.reportsTabsInit = '1';
    section.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-reports-tab]');
      if (!btn) return;
      const key = btn.getAttribute('data-reports-tab');
      section.querySelectorAll('[data-reports-tab]').forEach((b) => b.setAttribute('aria-selected', b === btn ? 'true' : 'false'));
      section.querySelectorAll('[data-reports-panel]').forEach((p) => { p.hidden = p.getAttribute('data-reports-panel') !== key; });
      // Re-render analytics charts now that their panel is visible (hidden canvases size to 0).
      if (key === 'analytics') renderAnalytics();
      else document.dispatchEvent(new CustomEvent('reports:refresh'));
    });
  }
  initReportsTabs();

  // ============================================================
  // INITIALIZE
  // ============================================================

  reloadUsersFromStore();
  updateAdminProfile();
  updateStats();
  renderAssignedPurokCheckboxes();
  renderUsers();
  renderLoginHistory();
  refreshLoginHistory();
  refreshAuditTrail();
  // Default the masterlist to the combined All-Puroks view
  populatePurokMasterFilter();
  if (purokMasterFilter) purokMasterFilter.value = 'all';
  renderPurok('all');
  renderBiteSection('all');
  renderAnalytics();
  updateClock();
  setInterval(updateClock, 1000);
});
