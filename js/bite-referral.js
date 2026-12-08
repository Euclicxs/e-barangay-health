document.addEventListener('DOMContentLoaded', async () => {
  const escapeHtml = window.escapeHtml;
  // Wait for the API-backed dataset (non-fatal on network errors; auth is checked below).
  if (window.AppData && typeof window.AppData.ready === 'function') {
    try { await window.AppData.ready; } catch (err) { console.error('Unable to load data from the server:', err); }
  }

  // Require a verified server session (admin or BHW). Redirect ONLY on confirmed 401/unauthorized.
  try {
    const me = await (window.ApiClient ? window.ApiClient.get('/auth/me') : Promise.reject(new Error('API unavailable')));
    if (!me || !me.user) { window.location.href = 'index.html'; return; }
    if (!['bhw', 'admin'].includes(me.user.role)) { window.location.href = 'index.html'; return; }
    if (window.AppData && typeof window.AppData.refresh === 'function') { try { await window.AppData.refresh(); } catch (e) { if (e && e.status === 401) { window.location.href='index.html'; return; } console.error(e); } }
  } catch (err) {
    if (err && err.status === 401) { window.location.href = 'index.html'; return; }
    console.error('Unable to verify session:', err);
    window.alert((window.ApiClient && window.ApiClient.errorMessage) ? window.ApiClient.errorMessage(err) : 'Unable to verify session. Please check the server connection.');
    return;
  }

  // Update user profile information
  function updateUserProfile() {
    const session = getSession();
    if (!session) return;

    const userName = getCurrentUserName();

    const userAvatar = document.getElementById('userAvatar') || document.querySelector('.user-profile .avatar');
    const userNameElement = document.getElementById('userNameDisplay');

    if (userAvatar) {
      userAvatar.textContent = userName.charAt(0).toUpperCase();
    }
    if (userNameElement) {
      userNameElement.textContent = userName;
    }
  }

  // Logout functionality
  const logoutBtn = document.getElementById('logoutButton') || document.querySelector('.btn-logout');
  if (logoutBtn) {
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
  }

  // LIVE CLOCK
  function updateClock() {
    const now = new Date();
    const timeOptions = { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true };
    const dateOptions = { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' };

    const timeElement = document.getElementById('clock-time');
    const dateElement = document.getElementById('clock-date');

    if (timeElement) timeElement.textContent = now.toLocaleTimeString('en-US', timeOptions);
    if (dateElement) dateElement.textContent = now.toLocaleDateString('en-US', dateOptions);
  }

  updateUserProfile();
  setTimeout(() => updateUserProfile(), 100);

  // ========== TAB SWITCHING ==========
  const tabButtons = document.querySelectorAll('.module-tab');
  tabButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      tabButtons.forEach(b => {
        const active = b === btn;
        b.classList.toggle('active', active);
        b.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      const target = btn.getAttribute('data-tab');
      document.querySelectorAll('.tab-panel').forEach(panel => {
        panel.classList.toggle('active', panel.id === target);
      });
    });
  });

  // ========== PUROK SCOPING (only assigned puroks) ==========
  function getAssignedPurokKeys() {
    if (typeof getCurrentUserAssignedPuroks === 'function') {
      const keys = getCurrentUserAssignedPuroks();
      if (keys) return keys;
    }
    return null; // no assignment info => show all
  }

  function getScopeKeys() {
    const assigned = getAssignedPurokKeys();
    if (assigned && assigned.length) return assigned;
    return typeof purokData !== 'undefined' ? Object.keys(purokData) : [];
  }

  function refillPurokSelect(select, selectedPurok, options) {
    const optionsConfig = options || {};
    const assignedKeys = getAssignedPurokKeys();
    if (!assignedKeys || typeof purokData === 'undefined') return;

    select.innerHTML = '';
    if (optionsConfig.placeholder) {
      const ph = document.createElement('option');
      ph.value = '';
      ph.textContent = optionsConfig.placeholder;
      select.appendChild(ph);
    }
    if (optionsConfig.includeAll && assignedKeys.length > 1) {
      const allOption = document.createElement('option');
      allOption.value = 'all';
      allOption.textContent = 'All Puroks';
      select.appendChild(allOption);
    }
    assignedKeys.forEach(key => {
      const purok = purokData[key];
      const option = document.createElement('option');
      option.value = key;
      option.textContent = `Purok ${purok ? purok.name : key}`;
      select.appendChild(option);
    });
    if (selectedPurok && assignedKeys.includes(selectedPurok)) {
      select.value = selectedPurok;
    }
  }

  function applyPurokScoping() {
    const assignedKeys = getAssignedPurokKeys();
    if (!assignedKeys) return;

    function normalizeSelect(select) {
      if (!select) return;
      const valid = Array.from(select.options).some(o => o.value === select.value);
      if (!valid && select.options.length) select.value = select.options[0].value;
    }

    const biteFilter = document.getElementById('bitePurokSelect');
    if (biteFilter) refillPurokSelect(biteFilter, biteFilter.value, { includeAll: true });

    const referralFilter = document.getElementById('referralPurokSelect');
    if (referralFilter) refillPurokSelect(referralFilter, referralFilter.value, { includeAll: true });

    const biteEncode = document.getElementById('encodeBitePurokSelect');
    if (biteEncode) refillPurokSelect(biteEncode, biteEncode.value, { placeholder: '— Select Purok —' });

    const referralEncode = document.getElementById('encodeReferralPurokSelect');
    if (referralEncode) refillPurokSelect(referralEncode, referralEncode.value, { placeholder: '— Select Purok —' });

    normalizeSelect(biteFilter);
    normalizeSelect(referralFilter);
  }

  // ========== DATA LAYER ==========
  const pepStatusClass = { 'Complete': 'status-green', 'On-going': 'status-yellow', 'Due': 'status-red', 'Referred': 'status-cyan' };
  const referralStatusClass = {
    'Created': 'status-yellow',
    'Pending': 'status-yellow',
    'Received': 'status-cyan',
    'Under Follow-up': 'status-cyan',
    'Completed': 'status-green',
    'Rejected': 'status-red',
    'Cancelled': 'status-red'
  };

  function scopedBites() {
    if (typeof getAnimalBiteRecords !== 'function') return [];
    return getAnimalBiteRecords().filter(item => getScopeKeys().includes(item.purokKey));
  }

  function scopedReferrals() {
    if (typeof getReferralRecords !== 'function') return [];
    return getReferralRecords().filter(item => getScopeKeys().includes(item.purokKey));
  }

  function api() {
    return window.ApiClient || null;
  }

  function biteApi() {
    return window.LaravelApiClient || null;
  }

  function purokIdFor(key) {
    if (typeof purokData === 'undefined' || !purokData[key]) return null;
    return purokData[key].id || null;
  }

  function numberOrNull(value) {
    if (value === '' || value === null || value === undefined) return null;
    const n = Number(value);
    return Number.isFinite(n) ? n : null;
  }

  function collectDoses(form) {
    const doses = [];
    if (!form) return doses;
    form.querySelectorAll('.vaccine-row').forEach(row => {
      const code = row.getAttribute('data-dose');
      const check = row.querySelector('.dose-check');
      if (code && check && check.checked) doses.push(code);
    });
    return doses;
  }

  async function refreshBiteReferralData() {
    if (window.AppData && typeof window.AppData.refresh === 'function') {
      await window.AppData.refresh();
    }
    renderBiteTable();
    renderReferralTable();
    applyPurokScoping();
  }

  function formatDate(dateStr) {
    if (!dateStr) return '—';
    const parts = String(dateStr).split('-');
    if (parts.length !== 3) return dateStr;
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const m = parseInt(parts[1], 10);
    const d = parseInt(parts[2], 10);
    const y = parseInt(parts[0], 10);
    if (!m || !d || !y) return dateStr;
    return `${months[m - 1]} ${d}, ${y}`;
  }

  function pepDoseHTML(rec) {
    const doses = Array.isArray(rec.doses) ? rec.doses : [];
    const labels = typeof PEP_DOSES !== 'undefined' ? PEP_DOSES : ['D0', 'D3', 'D7', 'D28'];
    return `<div class="pep-doses">${labels.map(label => {
      const reached = doses.includes(label);
      const icon = reached ? '<i class="fa-solid fa-circle-check" style="font-size:11px;"></i>' : '<i class="fa-solid fa-circle-xmark" style="font-size:11px;"></i>';
      return `<span class="pep-dose ${reached ? 'reached' : 'missed'}">${escapeHtml(label)} ${icon}</span>`;
    }).join('')}</div>`;
  }

  // ========== ANIMAL BITE TABLE ==========
  const biteSearchInput = document.getElementById('biteSearchInput');
  const bitePurokSelect = document.getElementById('bitePurokSelect');
  const biteStatusSelect = document.getElementById('biteStatusSelect');
  const bitePager = document.getElementById('bitePager');
  const bitePagerInfo = document.getElementById('bitePagerInfo');
  const bitePageSizeEl = document.getElementById('bitePageSize');
  let bitePageIndex = 0;
  let bitePageSize = 10;

  function buildBiteRow(item) {
    const rec = item;
    const tr = document.createElement('tr');

    const nameCell = document.createElement('td');
    const nameStrong = document.createElement('strong');
    nameStrong.className = 'clickable-name';
    nameStrong.setAttribute('data-code', rec.code);
    nameStrong.title = 'View bite case details';
    nameStrong.textContent = rec.name;
    nameCell.appendChild(nameStrong);
    nameCell.appendChild(document.createElement('br'));
    const nameCode = document.createElement('span');
    nameCode.className = 'text-muted';
    nameCode.textContent = rec.code;
    nameCell.appendChild(nameCode);

    const ageCell = document.createElement('td');
    ageCell.innerHTML = `${escapeHtml(rec.age || '—')} yrs<br><span class="${rec.sex === 'Female' ? 'text-female' : 'text-male'}">${escapeHtml(rec.sex || '')}</span>`;

    const purokCell = document.createElement('td');
    purokCell.textContent = rec.purok;

    const biteDateCell = document.createElement('td');
    biteDateCell.textContent = formatDate(rec.biteDate);

    const animalCell = document.createElement('td');
    const animalIcon = rec.animal === 'Cat' ? 'fa-cat' : (rec.animal === 'Dog' ? 'fa-dog' : 'fa-paw');
    animalCell.innerHTML = `<span class="animal-tag ${rec.animalStatus === 'Stray' ? 'stray' : ''}"><i class="fa-solid ${animalIcon}"></i> ${escapeHtml(rec.animal || '—')} (${escapeHtml(rec.animalStatus || '—')})</span>`;

    const categoryCell = document.createElement('td');
    categoryCell.innerHTML = `<span class="cat-badge">${escapeHtml(rec.category || 'Category I')}</span>`;

    const pepCell = document.createElement('td');
    pepCell.innerHTML = pepDoseHTML(rec);

    const rigCell = document.createElement('td');
    rigCell.innerHTML = rec.rig ? '<span class="ico-check">&#10003;</span>' : '<span class="ico-cross">&#10007;</span>';

    const statusCell = document.createElement('td');
    statusCell.innerHTML = `<span class="status-pill ${pepStatusClass[rec.pepStatus] || 'status-yellow'}">&bull; ${escapeHtml(rec.pepStatus)}</span>`;

    const actionCell = document.createElement('td');
    actionCell.innerHTML = `<button class="btn-sm btn-outline bite-update-btn" data-code="${escapeHtml(rec.code)}">Update</button> <button class="btn-sm btn-subtle bite-view-btn" data-code="${escapeHtml(rec.code)}">View</button>`;

    tr.appendChild(nameCell);
    tr.appendChild(ageCell);
    tr.appendChild(purokCell);
    tr.appendChild(biteDateCell);
    tr.appendChild(animalCell);
    tr.appendChild(categoryCell);
    tr.appendChild(pepCell);
    tr.appendChild(rigCell);
    tr.appendChild(statusCell);
    tr.appendChild(actionCell);

    return tr;
  }

  function filteredBites() {
    const assignedCodes = scopedBites();
    const searchTerm = biteSearchInput ? biteSearchInput.value.toLowerCase().trim() : '';
    const selectedPurok = bitePurokSelect ? bitePurokSelect.value.toLowerCase() : 'all';
    const selectedStatus = biteStatusSelect ? biteStatusSelect.value : 'all';

    return assignedCodes.filter(rec => {
      const name = (rec.name || '').toLowerCase();
      const purok = (rec.purok || '').toLowerCase();
      const matchesSearch = !searchTerm || name.includes(searchTerm) || purok.includes(searchTerm);
      const matchesPurok = selectedPurok === 'all' || rec.purokKey === selectedPurok;
      const matchesStatus = selectedStatus === 'all' || rec.pepStatus === selectedStatus;
      return matchesSearch && matchesPurok && matchesStatus;
    });
  }

  function renderBiteTable() {
    const tbody = document.getElementById('biteTbody');
    if (!tbody) return;

    const filtered = filteredBites();
    renderBiteSummary();

    const pageSize = bitePageSize === 'all' ? filtered.length : (Number(bitePageSize) || 10);
    const totalPages = pageSize > 0 ? Math.max(1, Math.ceil(filtered.length / pageSize)) : 1;
    if (bitePageIndex >= totalPages) bitePageIndex = totalPages - 1;
    if (bitePageIndex < 0) bitePageIndex = 0;
    const start = bitePageIndex * pageSize;
    const end = Math.min(start + pageSize, filtered.length);

    tbody.innerHTML = '';

    if (filtered.length === 0) {
      const emptyTr = document.createElement('tr');
      emptyTr.innerHTML = '<td colspan="10" class="coverage-empty">No animal bite records match the current search &amp; filter.</td>';
      tbody.appendChild(emptyTr);
    }

    filtered.slice(start, end).forEach(rec => tbody.appendChild(buildBiteRow(rec)));

    updatePager(filtered.length, start, end, 'bite');
  }

  function renderBiteSummary() {
    const all = scopedBites();
    const counts = { 'Complete': 0, 'On-going': 0, 'Due': 0, 'Referred': 0 };
    all.forEach(rec => { if (counts.hasOwnProperty(rec.pepStatus)) counts[rec.pepStatus] += 1; });

    const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
    setText('biteDueCount', counts.Due);
    setText('biteOngoingCount', counts['On-going']);
    setText('biteCompleteCount', counts.Complete);
    setText('biteReferredCount', counts.Referred);
    setText('biteTabCount', all.length);
  }

  if (biteSearchInput) biteSearchInput.addEventListener('input', () => { bitePageIndex = 0; renderBiteTable(); });
  if (bitePurokSelect) bitePurokSelect.addEventListener('change', () => { bitePageIndex = 0; renderBiteTable(); });
  if (biteStatusSelect) biteStatusSelect.addEventListener('change', () => { bitePageIndex = 0; renderBiteTable(); });
  if (bitePageSizeEl) {
    bitePageSizeEl.addEventListener('change', function() {
      bitePageSize = this.value === 'all' ? 'all' : (Number(this.value) || 10);
      bitePageIndex = 0;
      renderBiteTable();
    });
  }

  // ========== REFERRAL TABLE ==========
  const referralSearchInput = document.getElementById('referralSearchInput');
  const referralPurokSelect = document.getElementById('referralPurokSelect');
  const referralStatusSelect = document.getElementById('referralStatusSelect');
  const referralPager = document.getElementById('referralPager');
  const referralPagerInfo = document.getElementById('referralPagerInfo');
  const referralPageSizeEl = document.getElementById('referralPageSize');
  let referralPageIndex = 0;
  let referralPageSize = 10;

  function buildReferralRow(item) {
    const rec = item;
    const tr = document.createElement('tr');

    const nameCell = document.createElement('td');
    const nameStrong = document.createElement('strong');
    nameStrong.className = 'clickable-name';
    nameStrong.setAttribute('data-code', rec.code);
    nameStrong.title = 'View referral details';
    nameStrong.textContent = rec.name;
    nameCell.appendChild(nameStrong);
    nameCell.appendChild(document.createElement('br'));
    const nameCode = document.createElement('span');
    nameCode.className = 'text-muted';
    nameCode.textContent = rec.code;
    nameCell.appendChild(nameCode);

    const typeCell = document.createElement('td');
    typeCell.innerHTML = `<span class="badge badge-cyan">${escapeHtml(rec.patientType || 'General')}</span>`;

    const purokCell = document.createElement('td');
    purokCell.textContent = rec.purok;

    const byCell = document.createElement('td');
    byCell.textContent = rec.referredBy || '—';

    const dateCell = document.createElement('td');
    dateCell.textContent = formatDate(rec.referDate);

    const facilityCell = document.createElement('td');
    facilityCell.innerHTML = `<span class="facility-cell">${escapeHtml(rec.referredTo || '—')}</span>`;

    const reasonCell = document.createElement('td');
    reasonCell.innerHTML = `<span class="reason-cell" title="${escapeHtml(rec.reason || '')}">${escapeHtml(rec.reason || '—')}</span>`;

    const statusCell = document.createElement('td');
    statusCell.innerHTML = `<span class="status-pill ${referralStatusClass[rec.referralStatus] || 'status-yellow'}">&bull; ${escapeHtml(rec.referralStatus)}</span>`;

    const actionCell = document.createElement('td');
    actionCell.innerHTML = `<button class="btn-sm btn-outline referral-update-btn" data-code="${escapeHtml(rec.code)}">Update</button> <button class="btn-sm btn-subtle referral-view-btn" data-code="${escapeHtml(rec.code)}">View</button>`;

    tr.appendChild(nameCell);
    tr.appendChild(typeCell);
    tr.appendChild(purokCell);
    tr.appendChild(byCell);
    tr.appendChild(dateCell);
    tr.appendChild(facilityCell);
    tr.appendChild(reasonCell);
    tr.appendChild(statusCell);
    tr.appendChild(actionCell);

    return tr;
  }

  function filteredReferrals() {
    const searchTerm = referralSearchInput ? referralSearchInput.value.toLowerCase().trim() : '';
    const selectedPurok = referralPurokSelect ? referralPurokSelect.value.toLowerCase() : 'all';
    const selectedStatus = referralStatusSelect ? referralStatusSelect.value : 'all';

    return scopedReferrals().filter(rec => {
      const name = (rec.name || '').toLowerCase();
      const purok = (rec.purok || '').toLowerCase();
      const matchesSearch = !searchTerm || name.includes(searchTerm) || purok.includes(searchTerm);
      const matchesPurok = selectedPurok === 'all' || rec.purokKey === selectedPurok;
      const matchesStatus = selectedStatus === 'all' || rec.referralStatus === selectedStatus;
      return matchesSearch && matchesPurok && matchesStatus;
    });
  }

  function renderReferralTable() {
    const tbody = document.getElementById('referralTbody');
    if (!tbody) return;

    const filtered = filteredReferrals();
    renderReferralSummary();

    const pageSize = referralPageSize === 'all' ? filtered.length : (Number(referralPageSize) || 10);
    const totalPages = pageSize > 0 ? Math.max(1, Math.ceil(filtered.length / pageSize)) : 1;
    if (referralPageIndex >= totalPages) referralPageIndex = totalPages - 1;
    if (referralPageIndex < 0) referralPageIndex = 0;
    const start = referralPageIndex * pageSize;
    const end = Math.min(start + pageSize, filtered.length);

    tbody.innerHTML = '';

    if (filtered.length === 0) {
      const emptyTr = document.createElement('tr');
      emptyTr.innerHTML = '<td colspan="9" class="coverage-empty">No referral records match the current search &amp; filter.</td>';
      tbody.appendChild(emptyTr);
    }

    filtered.slice(start, end).forEach(rec => tbody.appendChild(buildReferralRow(rec)));

    updatePager(filtered.length, start, end, 'referral');
  }

  function renderReferralSummary() {
    const all = scopedReferrals();
    const counts = { 'Created': 0, 'Pending': 0, 'Accepted': 0, 'Received': 0, 'Under Follow-up': 0, 'Completed': 0, 'Rejected': 0, 'Cancelled': 0 };
    all.forEach(rec => { if (counts.hasOwnProperty(rec.referralStatus)) counts[rec.referralStatus] += 1; });

    const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
    setText('refPendingCount', counts.Pending);
    setText('refAcceptedCount', counts.Received + (counts.Accepted || 0));
    setText('refCompletedCount', counts.Completed);
    setText('refRejectedCount', counts.Rejected);
    setText('referralTabCount', all.length);
  }

  if (referralSearchInput) referralSearchInput.addEventListener('input', () => { referralPageIndex = 0; renderReferralTable(); });
  if (referralPurokSelect) referralPurokSelect.addEventListener('change', () => { referralPageIndex = 0; renderReferralTable(); });
  if (referralStatusSelect) referralStatusSelect.addEventListener('change', () => { referralPageIndex = 0; renderReferralTable(); });
  if (referralPageSizeEl) {
    referralPageSizeEl.addEventListener('change', function() {
      referralPageSize = this.value === 'all' ? 'all' : (Number(this.value) || 10);
      referralPageIndex = 0;
      renderReferralTable();
    });
  }

  // ========== SHARED PAGINATION ==========
  function updatePager(total, start, end, kind) {
    const isBite = kind === 'bite';
    const pagerInfo = isBite ? bitePagerInfo : referralPagerInfo;
    const pager = isBite ? bitePager : referralPager;
    if (pagerInfo) {
      pagerInfo.textContent = total === 0 ? 'Showing 0–0 of 0' : `Showing ${start + 1}–${end} of ${total}`;
    }
    if (!pager) return;

    const pageSize = isBite ? bitePageSize : referralPageSize;
    const totalPages = pageSize === 'all' ? 1 : Math.max(1, Math.ceil(total / (Number(pageSize) || 10)));
    const pageIndex = isBite ? bitePageIndex : referralPageIndex;

    pager.innerHTML = '';

    const goToPage = (page) => {
      if (isBite) { bitePageIndex = page; renderBiteTable(); }
      else { referralPageIndex = page; renderReferralTable(); }
    };

    const makeBtn = (label, page, active, disabled) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = `pager-btn${active ? ' active' : ''}`;
      b.textContent = label;
      if (disabled) b.disabled = true;
      b.addEventListener('click', () => goToPage(page));
      return b;
    };

    pager.appendChild(makeBtn('‹ Prev', pageIndex - 1, false, pageIndex <= 0));

    const maxVisible = 7;
    let startPage = 0;
    let endPage = totalPages - 1;
    if (totalPages > maxVisible) {
      startPage = Math.max(0, pageIndex - Math.floor(maxVisible / 2));
      endPage = Math.min(totalPages - 1, startPage + maxVisible - 1);
      startPage = Math.max(0, endPage - maxVisible + 1);
    }
    if (startPage > 0) pager.appendChild(makeBtn('1', 0, false, false));
    if (startPage > 1) {
      const ell = document.createElement('span');
      ell.className = 'pager-ellipsis';
      ell.textContent = '…';
      pager.appendChild(ell);
    }
    for (let i = startPage; i <= endPage; i++) {
      pager.appendChild(makeBtn(String(i + 1), i, i === pageIndex, false));
    }
    if (endPage < totalPages - 2) {
      const ell = document.createElement('span');
      ell.className = 'pager-ellipsis';
      ell.textContent = '…';
      pager.appendChild(ell);
    }
    if (endPage < totalPages - 1) pager.appendChild(makeBtn(String(totalPages), totalPages - 1, false, false));

    pager.appendChild(makeBtn('Next ›', pageIndex + 1, false, pageIndex >= totalPages - 1));
  }

  // ========== ENCODE BITE MODAL ==========
  const encodeBiteModal = document.getElementById('encodeBiteModal');
  const openBiteModal = () => { if (encodeBiteModal) encodeBiteModal.style.display = 'flex'; };
  const closeBiteModal = () => { if (encodeBiteModal) encodeBiteModal.style.display = 'none'; };

  const btnEncodeBite = document.getElementById('btnEncodeBite');
  if (btnEncodeBite) btnEncodeBite.addEventListener('click', openBiteModal);
  const closeBiteModalBtn = document.getElementById('closeBiteModalBtn');
  const cancelBiteModalBtn = document.getElementById('cancelBiteModalBtn');
  if (closeBiteModalBtn) closeBiteModalBtn.addEventListener('click', closeBiteModal);
  if (cancelBiteModalBtn) cancelBiteModalBtn.addEventListener('click', closeBiteModal);

  const encodeBiteForm = document.getElementById('encodeBiteForm');
  if (encodeBiteForm) {
    encodeBiteForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!biteApi()) {
        window.alert('The Laravel API client failed to load. Please refresh the page.');
        return;
      }

      const purokSelect = document.getElementById('encodeBitePurokSelect');
      const purokKey = purokSelect ? purokSelect.value : '';
      const purokId = purokIdFor(purokKey);
      if (!purokId) {
        window.alert('Please select a purok before saving.');
        return;
      }

      const first = document.getElementById('encodeBiteFirstName');
      const last = document.getElementById('encodeBiteLastName');
      const vaccinated = document.getElementById('encodeBiteVaccinated');
      const rig = document.getElementById('encodeBiteRig');
      const doses = collectDoses(encodeBiteForm);

      const payload = {
        name: `${(first && first.value) || ''} ${(last && last.value) || ''}`.trim(),
        purok_id: purokId,
        sex: document.getElementById('encodeBiteSex')?.value || '',
        age: numberOrNull(document.getElementById('encodeBiteAge')?.value),
        address: document.getElementById('encodeBiteAddress')?.value.trim() || '',
        contact: document.getElementById('encodeBiteContact')?.value.trim() || '',
        biteDate: document.getElementById('encodeBiteDate')?.value || null,
        animal: document.getElementById('encodeBiteAnimal')?.value || '',
        animalStatus: document.getElementById('encodeBiteOwnership')?.value || '',
        animalVaccinated: vaccinated ? vaccinated.value === 'Yes' : false,
        category: document.getElementById('encodeBiteCategory')?.value || '',
        woundCare: document.getElementById('encodeBiteWoundCare')?.value || '',
        rig: rig ? rig.value === 'Yes' : false,
        doses,
        nextPepDate: document.getElementById('encodeBiteDate')?.value || null,
        referredBy: typeof getCurrentUserName === 'function' ? getCurrentUserName() : '',
      };

      const submitBtn = encodeBiteForm.querySelector('button[type="submit"]');
      const originalLabel = submitBtn ? submitBtn.innerHTML : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
      }

      try {
        await biteApi().post('/animal-bite-cases', payload);
        await refreshBiteReferralData();
        closeBiteModal();
        encodeBiteForm.reset();
        window.alert('New animal bite case successfully saved!');
      } catch (err) {
        window.alert(biteApi().errorMessage(err));
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = originalLabel;
        }
      }
    });
  }

  // ========== ENCODE REFERRAL MODAL ==========
  const encodeReferralModal = document.getElementById('encodeReferralModal');
  const openReferralModal = () => { if (encodeReferralModal) encodeReferralModal.style.display = 'flex'; };
  const closeReferralModal = () => { if (encodeReferralModal) encodeReferralModal.style.display = 'none'; };

  const btnEncodeReferral = document.getElementById('btnEncodeReferral');
  if (btnEncodeReferral) btnEncodeReferral.addEventListener('click', openReferralModal);
  const closeReferralModalBtn = document.getElementById('closeReferralModalBtn');
  const cancelReferralModalBtn = document.getElementById('cancelReferralModalBtn');
  if (closeReferralModalBtn) closeReferralModalBtn.addEventListener('click', closeReferralModal);
  if (cancelReferralModalBtn) cancelReferralModalBtn.addEventListener('click', closeReferralModal);

  const encodeReferralForm = document.getElementById('encodeReferralForm');
  if (encodeReferralForm) {
    encodeReferralForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!api()) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const purokSelect = document.getElementById('encodeReferralPurokSelect');
      const purokKey = purokSelect ? purokSelect.value : '';
      const purokId = purokIdFor(purokKey);
      if (!purokId) {
        window.alert('Please select a purok before saving.');
        return;
      }

      const first = document.getElementById('encodeReferralFirstName');
      const last = document.getElementById('encodeReferralLastName');

      const payload = {
        name: `${(first && first.value) || ''} ${(last && last.value) || ''}`.trim(),
        purok_id: purokId,
        patientType: document.getElementById('encodeReferralType')?.value || '',
        referDate: document.getElementById('encodeReferralDate')?.value || null,
        address: document.getElementById('encodeReferralAddress')?.value.trim() || '',
        referredTo: document.getElementById('encodeReferralFacility')?.value || '',
        referralStatus: document.getElementById('encodeReferralStatus')?.value || 'Pending',
        reason: document.getElementById('encodeReferralReason')?.value.trim() || '',
        referredBy: (document.getElementById('referralReferredByInput')?.value || '').trim(),
      };

      const submitBtn = encodeReferralForm.querySelector('button[type="submit"]');
      const originalLabel = submitBtn ? submitBtn.innerHTML : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
      }

      try {
        await api().post('/referrals', payload);
        await refreshBiteReferralData();
        closeReferralModal();
        encodeReferralForm.reset();
        if (referredByInput) {
          referredByInput.value = typeof getCurrentUserName === 'function' ? getCurrentUserName() : '';
        }
        window.alert('New referral successfully logged!');
      } catch (err) {
        window.alert(api().errorMessage(err));
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = originalLabel;
        }
      }
    });
  }

  const referredByInput = document.getElementById('referralReferredByInput');
  if (referredByInput) {
    referredByInput.value = typeof getCurrentUserName === 'function' ? getCurrentUserName() : '';
  }

  // ========== VIEW MODALS ==========
  const viewReferralModal = document.getElementById('viewReferralModal');
  const biteSlipModal = document.getElementById('biteSlipModal');

  // ===== Official Animal Bite Referral Slip =====
  function slipVal(value) {
    if (value === null || value === undefined) return '—';
    const text = String(value).trim();
    return text === '' ? '—' : text;
  }

  function setSlipText(id, value) {
    const el = document.getElementById(id);
    if (el) el.textContent = slipVal(value);
  }

  function formatDateTime(dateInput) {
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

  function renderBiteSlip(rec) {
    if (!rec) return;

    setSlipText('slipReferralId', slipRefId(rec));
    setSlipText('slipIssued', formatDateTime(new Date()));
    setSlipText('slipStatus', rec.referralStatus || rec.pepStatus);

    setSlipText('slipName', rec.name);
    setSlipText('slipAge', (rec.age !== null && rec.age !== undefined && rec.age !== '') ? `${rec.age} yrs` : '—');
    setSlipText('slipSex', rec.sex);
    setSlipText('slipContact', rec.contact);
    setSlipText('slipAddress', rec.address || (rec.purok ? `Purok ${rec.purok}` : ''));

    setSlipText('slipBiteDate', formatDate(rec.biteDate));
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
    setSlipText('slipReferDate', formatDate(rec.referDate));
    setSlipText('slipReason', rec.reasonForReferral || rec.reason);
    setSlipText('slipPepDoses', (Array.isArray(rec.doses) && rec.doses.length) ? rec.doses.join(', ') : '—');
    setSlipText('slipNextPep', formatDate(rec.nextPepDate));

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

  function openBiteSlip(rec) {
    if (!biteSlipModal) return;
    renderBiteSlip(rec);
    biteSlipModal.style.display = 'flex';
  }

  function closeBiteSlip() {
    if (biteSlipModal) biteSlipModal.style.display = 'none';
  }

  function printBiteSlip() {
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
  if (closeBiteSlipBtn) closeBiteSlipBtn.addEventListener('click', closeBiteSlip);
  const printBiteSlipBtn = document.getElementById('printBiteSlipBtn');
  if (printBiteSlipBtn) printBiteSlipBtn.addEventListener('click', printBiteSlip);

  const referralInfoItems = [
    ['Patient Code', 'code'], ['Patient Type', 'patientType'], ['Purok', 'purok'],
    ['Address', 'address'], ['Referred By (BHW)', 'referredBy'], ['Refer Date', 'referDate'],
    ['Referred To', 'referredTo'], ['Reason for Referral', 'reason']
  ];

  function openViewReferral(item) {
    if (!viewReferralModal) return;
    const grid = document.getElementById('viewReferralGrid');
    if (grid) {
      grid.innerHTML = referralInfoItems.map(([label, key]) => {
        const value = typeof key === 'function' ? key(item) : (item[key] || '—');
        return `<div class="info-item"><label>${escapeHtml(label)}</label><p>${escapeHtml(Array.isArray(value) ? value.join(', ') : value)}</p></div>`;
      }).join('');
    }
    const subtitle = document.getElementById('viewReferralSubtitle');
    if (subtitle) subtitle.textContent = item.name || 'Patient Details';
    const statusEl = document.getElementById('viewReferralStatus');
    if (statusEl) {
      statusEl.className = `status-pill ${referralStatusClass[item.referralStatus] || 'status-yellow'}`;
      statusEl.textContent = `• ${item.referralStatus}`;
    }
    viewReferralModal.style.display = 'flex';
  }

  const closeViewReferral = () => { if (viewReferralModal) viewReferralModal.style.display = 'none'; };
  const closeViewReferralBtn = document.getElementById('closeViewReferralBtn');
  const cancelViewReferralBtn = document.getElementById('cancelViewReferralBtn');
  if (closeViewReferralBtn) closeViewReferralBtn.addEventListener('click', closeViewReferral);
  if (cancelViewReferralBtn) cancelViewReferralBtn.addEventListener('click', closeViewReferral);

  // ========== UPDATE MODALS ==========
  const updateBiteModal = document.getElementById('updateBiteModal');
  let currentBiteRec = null;

  function openUpdateBite(item) {
    if (!updateBiteModal) return;
    currentBiteRec = item || null;
    const subtitle = document.getElementById('updateBiteSubtitle');
    if (subtitle) subtitle.textContent = item.name || 'Patient record';

    const checkboxes = updateBiteModal.querySelectorAll('.vaccine-list input[type="checkbox"]');
    const labels = typeof PEP_DOSES !== 'undefined' ? PEP_DOSES : ['D0', 'D3', 'D7', 'D28'];
    const doses = Array.isArray(item.doses) ? item.doses : [];
    checkboxes.forEach((box, idx) => { box.checked = doses.includes(labels[idx]); });

    const nextEl = document.getElementById('updateBiteNextPepDate');
    if (nextEl) nextEl.value = item.nextPepDate || '';
    const referredEl = document.getElementById('updateBiteReferredTo');
    if (referredEl) referredEl.value = item.referredTo || '';
    const woundEl = document.getElementById('updateBiteWoundCare');
    if (woundEl) woundEl.value = item.woundCare || 'None';
    const rigEl = document.getElementById('updateBiteRig');
    if (rigEl) rigEl.value = item.rig ? 'Yes' : 'No';

    updateBiteModal.style.display = 'flex';
  }

  const closeUpdateBite = () => { if (updateBiteModal) updateBiteModal.style.display = 'none'; };
  const closeUpdateBiteBtn = document.getElementById('closeUpdateBiteBtn');
  const cancelUpdateBiteBtn = document.getElementById('cancelUpdateBiteBtn');
  if (closeUpdateBiteBtn) closeUpdateBiteBtn.addEventListener('click', closeUpdateBite);
  if (cancelUpdateBiteBtn) cancelUpdateBiteBtn.addEventListener('click', closeUpdateBite);

  const updateBiteForm = document.getElementById('updateBiteForm');
  if (updateBiteForm) {
    updateBiteForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!currentBiteRec) {
        window.alert('Error: No animal bite case selected');
        return;
      }
      if (!biteApi()) {
        window.alert('The Laravel API client failed to load. Please refresh the page.');
        return;
      }

      const rigEl = document.getElementById('updateBiteRig');
      const payload = {
        doses: collectDoses(updateBiteForm),
        nextPepDate: document.getElementById('updateBiteNextPepDate')?.value || null,
        referredTo: document.getElementById('updateBiteReferredTo')?.value.trim() || '',
        woundCare: document.getElementById('updateBiteWoundCare')?.value || 'None',
        rig: rigEl ? rigEl.value === 'Yes' : false,
      };

      const submitBtn = updateBiteForm.querySelector('button[type="submit"]');
      const originalLabel = submitBtn ? submitBtn.innerHTML : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
      }

      try {
        await biteApi().put('/animal-bite-cases/' + currentBiteRec.id, payload);
        await refreshBiteReferralData();
        closeUpdateBite();
        currentBiteRec = null;
        window.alert('Animal bite case successfully updated!');
      } catch (err) {
        window.alert(biteApi().errorMessage(err));
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = originalLabel;
        }
      }
    });
  }

  const deleteUpdateBiteBtn = document.getElementById('deleteUpdateBiteBtn');
  if (deleteUpdateBiteBtn) {
    deleteUpdateBiteBtn.addEventListener('click', async () => {
      if (!currentBiteRec) return;
      if (!biteApi()) {
        window.alert('The Laravel API client failed to load. Please refresh the page.');
        return;
      }
      if (!window.confirm('Delete this animal bite record? This action cannot be undone.')) return;
      try {
        await biteApi().del('/animal-bite-cases/' + currentBiteRec.id);
        await refreshBiteReferralData();
        closeUpdateBite();
        currentBiteRec = null;
        window.alert('Animal bite record deleted successfully.');
      } catch (err) {
        window.alert(biteApi().errorMessage(err));
      }
    });
  }

  const updateReferralModal = document.getElementById('updateReferralModal');
  let currentReferralRec = null;

  function openUpdateReferral(item) {
    if (!updateReferralModal) return;
    currentReferralRec = item || null;
    const subtitle = document.getElementById('updateReferralSubtitle');
    if (subtitle) subtitle.textContent = item.name || 'Patient record';

    const statusSelect = document.getElementById('updateReferralStatus');
    if (statusSelect) statusSelect.value = item.referralStatus || 'Pending';
    const remarks = document.getElementById('updateReferralRemarks');
    if (remarks) remarks.value = item.reason || '';

    updateReferralModal.style.display = 'flex';
  }

  const closeUpdateReferral = () => { if (updateReferralModal) updateReferralModal.style.display = 'none'; };
  const closeUpdateReferralBtn = document.getElementById('closeUpdateReferralBtn');
  const cancelUpdateReferralBtn = document.getElementById('cancelUpdateReferralBtn');
  if (closeUpdateReferralBtn) closeUpdateReferralBtn.addEventListener('click', closeUpdateReferral);
  if (cancelUpdateReferralBtn) cancelUpdateReferralBtn.addEventListener('click', closeUpdateReferral);

  const updateReferralForm = document.getElementById('updateReferralForm');
  if (updateReferralForm) {
    updateReferralForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!currentReferralRec) {
        window.alert('Error: No referral selected');
        return;
      }
      if (!api()) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const payload = {
        referralStatus: document.getElementById('updateReferralStatus')?.value || 'Pending',
        reason: document.getElementById('updateReferralRemarks')?.value.trim() || '',
      };

      const submitBtn = updateReferralForm.querySelector('button[type="submit"]');
      const originalLabel = submitBtn ? submitBtn.innerHTML : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
      }

      try {
        await api().put('/referrals/' + currentReferralRec.id, payload);
        await refreshBiteReferralData();
        closeUpdateReferral();
        currentReferralRec = null;
        window.alert('Referral status successfully updated!');
      } catch (err) {
        window.alert(api().errorMessage(err));
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = originalLabel;
        }
      }
    });
  }

  const deleteUpdateReferralBtn = document.getElementById('deleteUpdateReferralBtn');
  if (deleteUpdateReferralBtn) {
    deleteUpdateReferralBtn.addEventListener('click', async () => {
      if (!currentReferralRec || !api()) return;
      if (!window.confirm('Delete this referral record? This action cannot be undone.')) return;
      try {
        await api().del('/referrals/' + currentReferralRec.id);
        await refreshBiteReferralData();
        closeUpdateReferral();
        currentReferralRec = null;
        window.alert('Referral record deleted successfully.');
      } catch (err) {
        window.alert(api().errorMessage(err));
      }
    });
  }

  // Row action buttons (delegated — rows render after binding time).
  // Look records up fresh each click so refreshes never leave stale maps behind.
  function biteByCode(code) {
    return scopedBites().find(r => r.code === code) || null;
  }
  function referralByCode(code) {
    return scopedReferrals().find(r => r.code === code) || null;
  }

  document.addEventListener('click', function(e) {
    const updateBtn = e.target.classList && e.target.classList.contains('bite-update-btn')
      ? e.target
      : (e.target.closest ? e.target.closest('.bite-update-btn') : null);
    if (updateBtn) {
      const rec = biteByCode(updateBtn.getAttribute('data-code'));
      if (rec) openUpdateBite(rec);
      return;
    }
    const viewBtn = e.target.classList && e.target.classList.contains('bite-view-btn')
      ? e.target
      : (e.target.closest ? e.target.closest('.bite-view-btn') : null);
    if (viewBtn) {
      const rec = biteByCode(viewBtn.getAttribute('data-code'));
      if (rec) openBiteSlip(rec);
      return;
    }
    const refUpdateBtn = e.target.classList && e.target.classList.contains('referral-update-btn')
      ? e.target
      : (e.target.closest ? e.target.closest('.referral-update-btn') : null);
    if (refUpdateBtn) {
      const rec = referralByCode(refUpdateBtn.getAttribute('data-code'));
      if (rec) openUpdateReferral(rec);
      return;
    }
    const refViewBtn = e.target.classList && e.target.classList.contains('referral-view-btn')
      ? e.target
      : (e.target.closest ? e.target.closest('.referral-view-btn') : null);
    if (refViewBtn) {
      const rec = referralByCode(refViewBtn.getAttribute('data-code'));
      if (rec) openViewReferral(rec);
    }
  });

  // ========== RECORD DETAIL MODAL ==========
  function buildRecordMap() {
    const map = {};
    scopedBites().forEach(r => { map[r.code] = r; });
    scopedReferrals().forEach(r => { map[r.code] = r; });
    if (typeof getAllPurokRecords === 'function') {
      getAllPurokRecords().forEach(r => { if (r && r.code) map[r.code] = r; });
    }
    return map;
  }

  function isRecordDetailOpen() {
    const m = document.getElementById('recordDetailModal');
    return !!(m && m.style.display === 'flex');
  }

  function renderRecordDetail(code) {
    const rec = buildRecordMap()[code];
    if (!rec) return;

    // Animal bite records use the dedicated official referral slip
    if (rec.type === 'AnimalBite') {
      openBiteSlip(rec);
      return;
    }

    const iconEl = document.getElementById('recordDetailIcon');
    if (iconEl) {
      if (rec.type === 'AnimalBite') iconEl.innerHTML = '<i class="fa-solid fa-paw"></i>';
      else if (rec.type === 'Referral') iconEl.innerHTML = '<i class="fa-solid fa-arrow-up-right-dots"></i>';
      else if (rec.type === 'Child') iconEl.innerHTML = '<i class="fa-solid fa-child"></i>';
      else if (rec.type === 'Mother') iconEl.innerHTML = '<i class="fa-solid fa-person-pregnant"></i>';
    }
    const nameEl = document.getElementById('recordDetailName');
    if (nameEl) nameEl.textContent = rec.name;
    const metaEl = document.getElementById('recordDetailMeta');
    if (metaEl) metaEl.textContent = `${rec.type} · ${rec.code} · Purok ${rec.purok} · ${rec.address || 'No address'}`;

    const body = document.getElementById('recordDetailBody');
    if (!body) return;

    let html = '';
    if (rec.type === 'Referral') {
      const badge = referralStatusClass[rec.referralStatus] || 'status-yellow';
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
            <span class="detail-status">${escapeHtml(formatDate(rec.referDate))}</span>
          </div>
          <div class="detail-row ${badge === 'status-yellow' ? 'miss' : 'ok'}">
            <i class="fa-solid ${badge === 'status-yellow' ? 'fa-circle-exclamation' : 'fa-circle-check'}"></i>
            <span class="detail-label">Referral Status</span>
            <span class="detail-status">${escapeHtml(rec.referralStatus)}</span>
          </div>
        </div>
      `;
    } else {
      // Child / Mother passthrough — reuse the same lineage so shared pages stay consistent
      const had = Array.isArray(rec.vaccines) ? rec.vaccines : [];
      const level = parseInt(String(rec.ttDose).replace(/\D/g, ''), 10) || 0;
      const vaxCodes = typeof VACCINES !== 'undefined' ? VACCINES : ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];
      if (rec.type === 'Child') {
        const missingNames = vaxCodes.filter(v => !had.includes(v));
        html = `
          <div class="detail-banner ${missingNames.length === 0 ? 'success' : 'warn'}">
            <i class="fa-solid ${missingNames.length === 0 ? 'fa-shield-halved' : 'fa-triangle-exclamation'}"></i>
            <span>${missingNames.length === 0 ? 'Fully vaccinated — all routine vaccine doses received.' : `${missingNames.length} of ${vaxCodes.length} routine vaccine(s) still missing.`}</span>
          </div>
          <div class="detail-summary">${had.length}/${vaxCodes.length} vaccines received</div>
          <div class="chips-label">Not yet vaccinated:</div>
          <div class="chip-row">${missingNames.map(n => `<span class="chip-missing">${escapeHtml(n)}</span>`).join('') || '<span class="chip-missing" style="background:transparent;color:var(--accent-green);">None</span>'}</div>
        `;
      } else if (typeof rec.ttDose !== 'undefined') {
        html = `
          <div class="detail-banner ${level >= 5 && rec.iron ? 'success' : 'warn'}">
            <i class="fa-solid ${level >= 5 && rec.iron ? 'fa-shield-halved' : 'fa-triangle-exclamation'}"></i>
            <span>Maternal record — current TT level ${level > 0 ? `TT ${level}` : 'none yet'}${rec.iron ? ' · iron supplementation taken.' : ' · iron supplementation missing.'}</span>
          </div>
          <div class="detail-summary">TT ${level}/5 · Iron ${rec.iron ? 'Received' : 'Missing'}</div>
        `;
      }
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

  const closeRecordDetailBtn = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtn) closeRecordDetailBtn.addEventListener('click', closeRecordDetail);

  // Capture-phase fallback so name clicks always open the detail modal
  document.addEventListener('click', function(e) {
    const el = e.target && e.target.closest ? e.target.closest('.clickable-name[data-code]') : null;
    if (!el) return;
    const code = el.getAttribute('data-code');
    if (!code) return;
    renderRecordDetail(code);
  }, true);

  document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    if (isRecordDetailOpen()) {
      closeRecordDetail();
    } else {
      if (encodeBiteModal && encodeBiteModal.style.display === 'flex') encodeBiteModal.style.display = 'none';
      if (encodeReferralModal && encodeReferralModal.style.display === 'flex') encodeReferralModal.style.display = 'none';
      if (biteSlipModal && biteSlipModal.style.display === 'flex') biteSlipModal.style.display = 'none';
      if (viewReferralModal && viewReferralModal.style.display === 'flex') viewReferralModal.style.display = 'none';
      if (updateBiteModal && updateBiteModal.style.display === 'flex') updateBiteModal.style.display = 'none';
      if (updateReferralModal && updateReferralModal.style.display === 'flex') updateReferralModal.style.display = 'none';
    }
  });

  // Close modals when clicking outside the content area
  window.addEventListener('click', (event) => {
    if (event.target === encodeBiteModal) closeBiteModal();
    if (event.target === encodeReferralModal) closeReferralModal();
    if (event.target === biteSlipModal) closeBiteSlip();
    if (event.target === viewReferralModal) closeViewReferral();
    if (event.target === updateBiteModal) closeUpdateBite();
    if (event.target === updateReferralModal) closeUpdateReferral();
    if (event.target === document.getElementById('recordDetailModal')) closeRecordDetail();
  });

  // ========== PRINT ==========
  const btnPrintBiteRef = document.getElementById('btnPrintBiteRef');
  if (btnPrintBiteRef) {
    btnPrintBiteRef.addEventListener('click', () => {
      const dateEl = document.querySelector('.print-date-text');
      if (dateEl) dateEl.textContent = new Date().toLocaleString('en-US', { dateStyle: 'full', timeStyle: 'short' });

      const biteActive = document.getElementById('bite-panel').classList.contains('active');
      const prevState = biteActive
        ? { page: bitePageIndex, size: bitePageSize }
        : { page: referralPageIndex, size: referralPageSize };

      if (biteActive) {
        bitePageIndex = 0;
        bitePageSize = 'all';
        renderBiteTable();
      } else {
        referralPageIndex = 0;
        referralPageSize = 'all';
        renderReferralTable();
      }
      setTimeout(() => {
        window.print();
        if (biteActive) {
          bitePageIndex = prevState.page;
          bitePageSize = prevState.size;
          renderBiteTable();
        } else {
          referralPageIndex = prevState.page;
          referralPageSize = prevState.size;
          renderReferralTable();
        }
      }, 60);
    });
  }

  // ========== INIT ==========
  renderBiteTable();
  renderReferralTable();
  applyPurokScoping();

  // Start clock
  setInterval(updateClock, 1000);
  updateClock();
});