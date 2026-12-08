document.addEventListener('DOMContentLoaded', async () => {
  const escapeHtml = window.escapeHtml;
  // Wait for the API-backed dataset (non-fatal on network errors; auth is checked below).
  if (window.AppData && typeof window.AppData.ready === 'function') {
    try { await window.AppData.ready; } catch (err) { console.error('Unable to load data from the server:', err); }
  }

  // Validate the server session. Redirect ONLY on confirmed 401/unauthorized.
  try {
    const me = await (window.ApiClient ? window.ApiClient.get('/auth/me') : Promise.reject(new Error('API unavailable')));
    if (!me || !me.user) { window.location.href = 'index.html'; return; }
    if (me.user.role !== 'bhw') { window.location.href = me.user.role === 'admin' ? 'admin.html' : 'index.html'; return; }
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

  // Real-time Clock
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

  // MATERNAL ENCODE BUTTON FUNCTIONALITY
  const btnEncodeMaternal = document.getElementById('btnEncodeMaternal');
  const maternalModal = document.getElementById('maternalModal');
  const closeMaternalModalBtn = document.getElementById('closeMaternalModalBtn');
  const cancelMaternalModalBtn = document.getElementById('cancelMaternalModalBtn');
  const maternalForm = document.getElementById('encodeMaternalForm');

  function api() {
    return window.ApiClient || null;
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

  if (btnEncodeMaternal && maternalModal) {
    btnEncodeMaternal.addEventListener('click', () => {
      maternalModal.style.display = 'flex';
    });
  }

  function closeMaternalModal() {
    if (maternalModal) {
      maternalModal.style.display = 'none';
      if (maternalForm) maternalForm.reset();
    }
  }

  if (closeMaternalModalBtn) closeMaternalModalBtn.addEventListener('click', closeMaternalModal);
  if (cancelMaternalModalBtn) cancelMaternalModalBtn.addEventListener('click', closeMaternalModal);

  if (maternalForm) {
    maternalForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!api()) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const first = document.getElementById('encodeMotherFirstName');
      const last = document.getElementById('encodeMotherLastName');
      const age = document.getElementById('encodeMotherAge');
      const contact = document.getElementById('encodeMotherContact');
      const purokSelect = document.getElementById('encodePurokSelect');
      const purokKey = purokSelect ? purokSelect.value : '';
      const purokId = purokIdFor(purokKey);

      if (!purokId) {
        window.alert('Please select a purok before saving.');
        return;
      }

      const ageValue = numberOrNull(age ? age.value : '');
      const birthYear = ageValue !== null ? new Date().getFullYear() - ageValue : null;
      const tt = document.getElementById('encodeMotherTT');
      const ttDate = document.getElementById('encodeMotherTTDate');
      const ironDate = document.getElementById('encodeMotherIronDate');
      const visitDate = (ttDate && ttDate.value) || (ironDate && ironDate.value) || new Date().toISOString().slice(0, 10);

      const payload = {
        name: `${(first && first.value) || ''} ${(last && last.value) || ''}`.trim(),
        purok_id: purokId,
        sex: 'Female',
        birthDate: birthYear !== null ? `${birthYear}-01-01` : null,
        contact: contact ? contact.value.trim() : '',
        lastVisitDate: visitDate,
        weight: numberOrNull(document.getElementById('encodeMotherWeight')?.value),
        bp: document.getElementById('encodeMotherBP')?.value.trim() || '',
        pr: numberOrNull(document.getElementById('encodeMotherPR')?.value),
        temp: numberOrNull(document.getElementById('encodeMotherTemp')?.value),
        ttDose: tt ? tt.value : '',
        iron: !!(ironDate && ironDate.value),
      };

      const submitBtn = maternalForm.querySelector('button[type="submit"]');
      const originalLabel = submitBtn ? submitBtn.innerHTML : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
      }

      try {
        await api().post('/maternal-records', payload);
        await refreshMaternalData();
        closeMaternalModal();
        window.alert('Maternal visit record saved successfully!');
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

  // ========== SEARCH AND FILTER FUNCTIONALITY ==========
  const searchInput = document.querySelector('.filter-bar input[type="text"]');
  const purokSelect = document.querySelector('.select-purok');

  // Pagination state
  const maternalPager = document.getElementById('maternalPager');
  const maternalPagerInfo = document.getElementById('maternalPagerInfo');
  const maternalPageSizeEl = document.getElementById('maternalPageSize');
  let maternalPageIndex = 0;
  let maternalPageSize = 10;

  // ========== PUROK SCOPING (only assigned puroks) ==========
  function getAssignedPurokKeys() {
    if (typeof getCurrentUserAssignedPuroks === 'function') {
      const keys = getCurrentUserAssignedPuroks();
      if (keys) return keys;
    }
    return null; // no assignment info => show all
  }

  function assignedPurokKeysToNames(keys) {
    return keys.map(key => {
      if (typeof purokData !== 'undefined' && purokData[key]) {
        return purokData[key].name.toLowerCase();
      }
      return String(key).toLowerCase();
    });
  }

  function belongsToAssignedPurok(purokCell, assignedNames) {
    if (assignedNames === null) return true;
    return assignedNames.some(name => purokCell.includes(name));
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

    // Restrict the filter dropdown to assigned puroks
    const filterSelect = document.querySelector('.select-purok');
    if (filterSelect) {
      refillPurokSelect(filterSelect, filterSelect.value, { includeAll: true });
    }

    // Restrict the encode modal purok dropdown to assigned puroks
    const encodeSelect = document.getElementById('encodePurokSelect');
    if (encodeSelect) {
      refillPurokSelect(encodeSelect, encodeSelect.value, { placeholder: '— Select Purok —' });
    }
  }

  applyPurokScoping();

  if (searchInput) {
    searchInput.addEventListener('input', () => {
      maternalPageIndex = 0;
      renderMaternalTable();
    });
  }

  if (purokSelect) {
    purokSelect.addEventListener('change', () => {
      maternalPageIndex = 0;
      renderMaternalTable();
    });
  }

  // Rows per page
  if (maternalPageSizeEl) {
    maternalPageSizeEl.addEventListener('change', function() {
      const val = this.value;
      maternalPageSize = val === 'all' ? 'all' : (Number(val) || 10);
      maternalPageIndex = 0;
      renderMaternalTable();
    });
  }

  // ========== TABLE RENDERING (from shared purok data) ==========
  function getScopeKeys() {
    const assigned = getAssignedPurokKeys();
    if (assigned && assigned.length) return assigned;
    return typeof purokData !== 'undefined' ? Object.keys(purokData) : [];
  }

  function scopedMothers() {
    if (typeof purokData === 'undefined') return [];
    const records = [];
    getScopeKeys().forEach(key => {
      const purok = purokData[key];
      if (!purok || !purok.records) return;
      purok.records.forEach(rec => {
        if (rec.type === 'Mother') {
          const status = computeStatus(rec.nextVisitDate, rec.lastVisitDate);
          records.push({ rec, purok: purok.name, purokKey: key, status });
        }
      });
    });
    return records;
  }

  async function refreshMaternalData() {
    if (window.AppData && typeof window.AppData.refresh === 'function') {
      await window.AppData.refresh();
    }
    renderMaternalTable();
    renderMaternalCoverage();
    renderMaternalStatusSummary();
    applyPurokScoping();
  }

  const maternalStatusClass = { 'Completed': 'status-green', 'Due This Month': 'status-yellow', 'Overdue': 'status-red' };

  function buildMotherRow(item) {
    const { rec, purok, status } = item;
    const tr = document.createElement('tr');
    tr._motherRec = rec;
    tr.dataset.recordId = rec.id;
    tr.dataset.patientId = rec.patient_id;

    const nameCell = document.createElement('td');
    const nameStrong = document.createElement('strong');
    nameStrong.style.color = 'white';
    nameStrong.style.display = 'block';
    nameStrong.className = 'clickable-name';
    nameStrong.setAttribute('data-code', rec.code);
    nameStrong.title = 'View remaining vaccines/injections';
    nameStrong.textContent = rec.name;
    const nameCode = document.createElement('span');
    nameCode.className = 'text-muted';
    nameCode.textContent = rec.code;
    nameCell.appendChild(nameStrong);
    nameCell.appendChild(nameCode);

    const purokCell = document.createElement('td');
    purokCell.textContent = purok;

    const weightCell = document.createElement('td');
    weightCell.textContent = String(rec.weight);

    const isHighBP = parseInt(String(rec.bp).split('/')[0], 10) >= 130;
    const bpCell = document.createElement('td');
    bpCell.className = isHighBP ? 'text-red' : 'text-green';
    bpCell.textContent = rec.bp;

    const prCell = document.createElement('td');
    prCell.textContent = String(rec.pr);

    const tempCell = document.createElement('td');
    tempCell.textContent = String(rec.temp);

    const ttCell = document.createElement('td');
    ttCell.innerHTML = `<span class="badge-tt">${escapeHtml(rec.ttDose)}</span>`;

    const ironCell = document.createElement('td');
    ironCell.innerHTML = rec.iron
      ? '<i class="fa-solid fa-square-check text-green" style="font-size: 14px;"></i>'
      : '<i class="fa-solid fa-square-xmark text-red" style="font-size: 14px;"></i>';

    const statusCell = document.createElement('td');
    statusCell.innerHTML = `<span class="status-pill ${maternalStatusClass[status] || 'status-yellow'}">&bull; ${escapeHtml(status)}</span>`;

    const actionCell = document.createElement('td');
    actionCell.style.textAlign = 'center';
    actionCell.innerHTML = '<button class="btn-sm btn-outline">Update</button> <button class="btn-sm btn-subtle">View</button>';

    tr.appendChild(nameCell);
    tr.appendChild(purokCell);
    tr.appendChild(weightCell);
    tr.appendChild(bpCell);
    tr.appendChild(prCell);
    tr.appendChild(tempCell);
    tr.appendChild(ttCell);
    tr.appendChild(ironCell);
    tr.appendChild(statusCell);
    tr.appendChild(actionCell);

    return tr;
  }

  function renderMaternalTable() {
    const tbody = document.getElementById('maternalTbody');
    if (!tbody) return;

    const searchTerm = searchInput ? searchInput.value.toLowerCase().trim() : '';
    const selectedPurok = purokSelect ? purokSelect.value.toLowerCase() : 'all';

    const filtered = scopedMothers().filter(item => {
      const name = (item.rec.name || '').toLowerCase();
      const purok = (item.purok || '').toLowerCase();
      const ttDose = String(item.rec.ttDose || '').toLowerCase();
      const matchesSearch = !searchTerm || name.includes(searchTerm) || purok.includes(searchTerm) || ttDose.includes(searchTerm);
      const matchesPurok = selectedPurok === 'all' || item.purokKey === selectedPurok;
      return matchesSearch && matchesPurok;
    });

    const pageSize = maternalPageSize === 'all' ? filtered.length : (Number(maternalPageSize) || 10);
    const totalPages = pageSize > 0 ? Math.max(1, Math.ceil(filtered.length / pageSize)) : 1;
    if (maternalPageIndex >= totalPages) maternalPageIndex = totalPages - 1;
    if (maternalPageIndex < 0) maternalPageIndex = 0;
    const start = maternalPageIndex * pageSize;
    const end = Math.min(start + pageSize, filtered.length);

    tbody.innerHTML = '';

    if (filtered.length === 0) {
      const emptyTr = document.createElement('tr');
      emptyTr.innerHTML = '<td colspan="10" class="coverage-empty">No records match the current search &amp; filter.</td>';
      tbody.appendChild(emptyTr);
    }

    filtered.slice(start, end).forEach(item => tbody.appendChild(buildMotherRow(item)));

    updateMaternalPager(filtered.length, start, end);
  }

  function updateMaternalPager(total, start, end) {
    if (maternalPagerInfo) {
      maternalPagerInfo.textContent = total === 0
        ? 'Showing 0–0 of 0'
        : `Showing ${start + 1}–${end} of ${total}`;
    }
    if (!maternalPager) return;
    maternalPager.innerHTML = '';

    const pageSize = maternalPageSize === 'all' ? total : (Number(maternalPageSize) || 10);
    const totalPages = pageSize > 0 ? Math.max(1, Math.ceil(total / pageSize)) : 1;

    const makeBtn = (label, page, active, disabled) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = `pager-btn${active ? ' active' : ''}`;
      b.textContent = label;
      if (disabled) b.disabled = true;
      b.addEventListener('click', () => {
        maternalPageIndex = page;
        renderMaternalTable();
      });
      return b;
    };

    maternalPager.appendChild(makeBtn('‹ Prev', maternalPageIndex - 1, false, maternalPageIndex <= 0));

    const maxVisible = 7;
    let startPage = 0;
    let endPage = totalPages - 1;
    if (totalPages > maxVisible) {
      startPage = Math.max(0, maternalPageIndex - Math.floor(maxVisible / 2));
      endPage = Math.min(totalPages - 1, startPage + maxVisible - 1);
      startPage = Math.max(0, endPage - maxVisible + 1);
    }
    if (startPage > 0) maternalPager.appendChild(makeBtn('1', 0, false, false));
    if (startPage > 1) {
      const ell = document.createElement('span');
      ell.className = 'pager-ellipsis';
      ell.textContent = '…';
      maternalPager.appendChild(ell);
    }
    for (let i = startPage; i <= endPage; i++) {
      maternalPager.appendChild(makeBtn(String(i + 1), i, i === maternalPageIndex, false));
    }
    if (endPage < totalPages - 2) {
      const ell = document.createElement('span');
      ell.className = 'pager-ellipsis';
      ell.textContent = '…';
      maternalPager.appendChild(ell);
    }
    if (endPage < totalPages - 1) maternalPager.appendChild(makeBtn(String(totalPages), totalPages - 1, false, false));

    maternalPager.appendChild(makeBtn('Next ›', maternalPageIndex + 1, false, maternalPageIndex >= totalPages - 1));
  }

  // ========== MATERNAL CARE COVERAGE PANEL ==========
  function parseBp(bp) {
    const parts = String(bp || '').split('/');
    return {
      sys: parseInt(parts[0], 10) || 0,
      dia: parseInt(parts[1], 10) || 0
    };
  }

  function isHighBP(bp) {
    const { sys, dia } = parseBp(bp);
    return sys >= 130 || dia >= 80;
  }

  function maternalBarClass(pct) {
    if (pct >= 80) return 'green';
    if (pct >= 50) return 'yellow';
    return 'red';
  }

  function maternalCoverageCardHead(code, pct, alertLabel) {
    const barClass = alertLabel ? 'red' : maternalBarClass(pct);
    return `
      <div class="coverage-card-head">
        <span class="coverage-code">${escapeHtml(code)}</span>
        <span class="coverage-pct text-${alertLabel ? 'red' : barClass}">${escapeHtml(pct)}%</span>
      </div>
    `;
  }

  function renderMaternalStatusSummary() {
    const mothers = scopedMothers();
    const counts = { 'Overdue': 0, 'Due This Month': 0, 'Completed': 0 };
    mothers.forEach(item => {
      if (counts.hasOwnProperty(item.status)) counts[item.status] += 1;
    });
    const summary = document.querySelector('.filter-bar .status-summary');
    if (!summary) return;
    summary.querySelectorAll('strong').forEach((strong, idx) => {
      const label = ['Overdue', 'Due This Month', 'Completed'][idx];
      if (label) strong.textContent = counts[label];
    });
  }

  function renderMaternalCoverage() {
    const container = document.getElementById('maternalCoverageList');
    if (!container) return;

    const mothers = scopedMothers();
    const total = mothers.length;

    if (total === 0) {
      container.innerHTML = '<p class="coverage-empty">No maternal records for your assigned puroks.</p>';
      return;
    }

    const ttCards = [];
    for (let dose = 1; dose <= 5; dose++) {
      const reached = mothers.filter(item => (parseInt(String(item.rec.ttDose).replace(/\D/g, ''), 10) || 0) >= dose).length;
      const pct = Math.round((reached / total) * 100);
      const notYet = total - reached;
      ttCards.push(`
        <div class="coverage-card" data-cover="tt-${dose}" title="View who has reached TT ${dose}">
          ${maternalCoverageCardHead(`TT ${dose}`, pct)}
          <div class="coverage-stats">
            <span><strong>${escapeHtml(reached)}</strong>/<strong>${escapeHtml(total)}</strong> reached</span>
            <span class="${notYet > 0 ? 'text-red' : 'text-green'}">${escapeHtml(notYet)} not yet</span>
          </div>
          <div class="progress-bg"><div class="progress-bar ${maternalBarClass(pct)}" style="width: ${escapeHtml(pct)}%;"></div></div>
        </div>
      `);
    }

    const ironCount = mothers.filter(item => !!item.rec.iron).length;
    const ironPct = Math.round((ironCount / total) * 100);
    const ironCard = `
      <div class="coverage-card" data-cover="iron" title="View who is taking iron">
        ${maternalCoverageCardHead('IRON', ironPct)}
        <div class="coverage-stats">
          <span><strong>${escapeHtml(ironCount)}</strong>/<strong>${escapeHtml(total)}</strong> on iron</span>
          <span class="${(total - ironCount) > 0 ? 'text-red' : 'text-green'}">${escapeHtml(total - ironCount)} not taking</span>
        </div>
        <div class="progress-bg"><div class="progress-bar ${maternalBarClass(ironPct)}" style="width: ${escapeHtml(ironPct)}%;"></div></div>
      </div>
    `;

    const bpCount = mothers.filter(item => isHighBP(item.rec.bp)).length;
    const bpPct = Math.round((bpCount / total) * 100);
    const bpCard = `
      <div class="coverage-card" data-cover="bp" title="View who has elevated blood pressure">
        ${maternalCoverageCardHead('HIGH BP', bpPct, bpCount > 0)}
        <div class="coverage-stats">
          <span><strong>${escapeHtml(bpCount)}</strong>/<strong>${escapeHtml(total)}</strong> elevated</span>
          <span class="${bpCount > 0 ? 'text-red' : 'text-green'}">${bpCount === 0 ? 'none' : 'monitor closely'}</span>
        </div>
        <div class="progress-bg"><div class="progress-bar red" style="width: ${escapeHtml(bpPct)}%;"></div></div>
      </div>
    `;

    container.innerHTML = ttCards.join('') + ironCard + bpCard;
  }

  // ========== COVERAGE DETAILS MODAL (who is covered vs not) ==========
  function buildCoverageNameList(items) {
    if (!items.length) return '<li class="coverage-list-empty">No one in this group</li>';
    return items.map(item =>
      `<li data-code="${escapeHtml(item.rec.code || '')}"><i class="fa-solid fa-circle"></i><strong class="clickable-name" data-code="${escapeHtml(item.rec.code || '')}" title="View remaining vaccines/injections">${escapeHtml(item.rec.name)}</strong><span>Purok ${escapeHtml(item.purok)}</span></li>`
    ).join('');
  }

  function openCoverageList(title, coveredItems, pendingItems, coveredHeading, pendingHeading) {
    const modal = document.getElementById('coverageListModal');
    if (!modal) return;
    const titleEl = document.getElementById('coverageListTitle');
    const coveredEl = document.getElementById('coverageListCovered');
    const pendingEl = document.getElementById('coverageListPending');
    const coveredTitleEl = document.getElementById('coverageListCoveredTitle');
    const pendingTitleEl = document.getElementById('coverageListPendingTitle');
    if (titleEl) titleEl.textContent = title;
    if (coveredTitleEl) coveredTitleEl.textContent = coveredHeading;
    if (pendingTitleEl) pendingTitleEl.textContent = pendingHeading;
    if (coveredEl) coveredEl.innerHTML = buildCoverageNameList(coveredItems);
    if (pendingEl) pendingEl.innerHTML = buildCoverageNameList(pendingItems);
    modal.style.display = 'flex';
  }

  function closeCoverageList() {
    const modal = document.getElementById('coverageListModal');
    if (modal) modal.style.display = 'none';
  }

  const coverageListBtn = document.getElementById('closeCoverageListBtn');
  if (coverageListBtn) coverageListBtn.addEventListener('click', closeCoverageList);
  const coverageListModal = document.getElementById('coverageListModal');
  if (coverageListModal) {
    coverageListModal.addEventListener('click', function(e) {
      if (e.target === coverageListModal) closeCoverageList();
    });
  }
  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeCoverageList();
  });

  const maternalCoverageContainer = document.getElementById('maternalCoverageList');
  if (maternalCoverageContainer) {
    maternalCoverageContainer.addEventListener('click', function(e) {
      const card = e.target.closest ? e.target.closest('.coverage-card') : null;
      if (!card) return;
      const key = card.getAttribute('data-cover');
      if (!key) return;
      const mothers = scopedMothers();
      let covered = [];
      let pending = [];
      let title = 'Coverage Details';
      let coveredHeading = 'Covered';
      let pendingHeading = 'Not covered';
      if (key.indexOf('tt-') === 0) {
        const dose = parseInt(key.split('-')[1], 10) || 1;
        title = `TT ${dose} — Immunization Coverage`;
        covered = mothers.filter(item => (parseInt(String(item.rec.ttDose).replace(/\D/g, ''), 10) || 0) >= dose);
        pending = mothers.filter(item => !((parseInt(String(item.rec.ttDose).replace(/\D/g, ''), 10) || 0) >= dose));
        coveredHeading = `Reached TT ${dose} (${covered.length})`;
        pendingHeading = `Not yet reached (${pending.length})`;
      } else if (key === 'iron') {
        title = 'IRON — Iron Supplementation';
        covered = mothers.filter(item => !!item.rec.iron);
        pending = mothers.filter(item => !item.rec.iron);
        coveredHeading = `Taking iron (${covered.length})`;
        pendingHeading = `Not taking (${pending.length})`;
      } else if (key === 'bp') {
        title = 'HIGH BP — Blood Pressure Monitoring';
        covered = mothers.filter(item => isHighBP(item.rec.bp));
        pending = mothers.filter(item => !isHighBP(item.rec.bp));
        coveredHeading = `Elevated BP (${covered.length})`;
        pendingHeading = `Normal BP (${pending.length})`;
      }
      openCoverageList(title, covered, pending, coveredHeading, pendingHeading);
    });
  }

  // ========== RECORD DETAIL MODAL (remaining injections per person) ==========
  function buildMaternalRecordMap() {
    const map = {};
    const all = (typeof getAllPurokRecords === 'function') ? getAllPurokRecords() : [];
    all.forEach(rec => { if (rec && rec.code) map[rec.code] = rec; });
    return map;
  }

  function isRecordDetailOpen() {
    const m = document.getElementById('recordDetailModal');
    return !!(m && m.style.display === 'flex');
  }

  function renderRecordDetail(code) {
    const rec = buildMaternalRecordMap()[code];
    if (!rec) return;

    const isChild = rec.type !== 'Pregnant';
    const iconEl = document.getElementById('recordDetailIcon');
    if (iconEl) iconEl.innerHTML = isChild
      ? '<i class="fa-solid fa-child"></i>'
      : '<i class="fa-solid fa-person-pregnant"></i>';
    const nameEl = document.getElementById('recordDetailName');
    if (nameEl) nameEl.textContent = rec.name;
    const metaEl = document.getElementById('recordDetailMeta');
    if (metaEl) metaEl.textContent = `${rec.type} · ${rec.code} · Purok ${rec.purok} · ${rec.address || 'No address'}`;

    const body = document.getElementById('recordDetailBody');
    if (!body) return;

    const vaxCodes = typeof VACCINES !== 'undefined' ? VACCINES : ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];

    let html = '';
    if (!isChild) {
      const level = parseInt(String(rec.ttDose).replace(/\D/g, ''), 10) || 0;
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
            <span class="detail-status">${bpReading ? `${escapeHtml(bpReading)} — ${bpStatus}` : bpStatus}</span>
          </div>
        </div>
        ${missingTt > 0 ? `
          <div class="chips-label">Remaining tetanus toxoid doses:</div>
          <div class="chip-row">${Array.from({ length: missingTt }, (_, i) => `<span class="chip-missing">TT ${level + 1 + i}</span>`).join('')}</div>
        ` : ''}
      `;
    } else {
      const had = Array.isArray(rec.vaccines) ? rec.vaccines : [];
      const missingNames = vaxCodes.filter(v => !had.includes(v));

      html = `
        <div class="detail-banner ${missingNames.length === 0 ? 'success' : 'warn'}">
          <i class="fa-solid ${missingNames.length === 0 ? 'fa-shield-halved' : 'fa-triangle-exclamation'}"></i>
          <span>${missingNames.length === 0
            ? 'Fully vaccinated — all routine vaccine doses received.'
            : `${missingNames.length} of ${vaxCodes.length} routine vaccine(s) still missing.`}</span>
        </div>
        <div class="detail-summary">${had.length}/${vaxCodes.length} vaccines received</div>
        <div class="detail-grid">
          ${vaxCodes.map(v => {
            const has = had.includes(v);
            return `
              <div class="detail-row ${has ? 'ok' : 'miss'}">
                <i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i>
                <span class="detail-label">${escapeHtml(v)}</span>
                <span class="detail-status">${has ? 'Received' : 'Missing'}</span>
              </div>`;
          }).join('')}
        </div>
        ${missingNames.length ? `
          <div class="chips-label">Not yet vaccinated:</div>
          <div class="chip-row">${missingNames.map(n => `<span class="chip-missing">${escapeHtml(n)}</span>`).join('')}</div>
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

  const closeRecordDetailBtn = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtn) closeRecordDetailBtn.addEventListener('click', closeRecordDetail);

  const recordDetailModal = document.getElementById('recordDetailModal');
  if (recordDetailModal) {
    recordDetailModal.addEventListener('click', function(e) {
      if (e.target === recordDetailModal) closeRecordDetail();
    });
  }

  // Capture-phase fallback so name clicks always open the detail modal even if another
  // handler ever calls stopPropagation() (covers table names + coverage list names).
  document.addEventListener('click', function(e) {
    const el = e.target && e.target.closest ? e.target.closest('[data-code]') : null;
    if (!el) return;
    const code = el.getAttribute('data-code');
    if (!code) return;
    renderRecordDetail(code);
  }, true);

  // Escape closes the detail modal first (then falls through to the coverage-modal handler).
  document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    if (isRecordDetailOpen()) {
      closeRecordDetail();
      e.stopPropagation();
    }
  }, true);

  renderMaternalTable();
  renderMaternalCoverage();
  renderMaternalStatusSummary();

  // Print button — expands to all filtered rows before printing
  const btnPrintMaternal = document.getElementById('btnPrintMaternal');
  if (btnPrintMaternal) {
    btnPrintMaternal.addEventListener('click', () => {
      const dateEl = document.querySelector('.print-date-text');
      if (dateEl) dateEl.textContent = new Date().toLocaleString('en-US', { dateStyle: 'full', timeStyle: 'short' });
      const prevState = { page: maternalPageIndex, size: maternalPageSize };
      maternalPageIndex = 0;
      maternalPageSize = 'all';
      renderMaternalTable();
      setTimeout(() => {
        window.print();
        maternalPageIndex = prevState.page;
        maternalPageSize = prevState.size;
        renderMaternalTable();
      }, 60);
    });
  }

  // ========== VIEW AND UPDATE MODAL HANDLERS ==========
  
  // View Modal Elements
  const viewMaternalModal = document.getElementById('viewMaternalModal');
  const closeViewMaternalBtn = document.getElementById('closeViewMaternalBtn');
  const cancelViewMaternalBtn = document.getElementById('cancelViewMaternalBtn');
  
  // Update Modal Elements
  const updateMaternalModal = document.getElementById('updateMaternalModal');
  const closeUpdateMaternalBtn = document.getElementById('closeUpdateMaternalBtn');
  const cancelUpdateMaternalBtn = document.getElementById('cancelUpdateMaternalBtn');
  const updateMaternalForm = document.getElementById('updateMaternalForm');
  
  // View button handler
  function openMaternalView(row) {
    // Extract data from table row
    const nameElement = row.querySelector('td:first-child strong');
    const codeElement = row.querySelector('td:first-child .text-muted');
    const name = nameElement?.textContent || '';
    const code = codeElement?.textContent || '';
    const purok = row.querySelector('td:nth-child(2)')?.textContent || '';
    const weight = row.querySelector('td:nth-child(3)')?.textContent || '';
    const bp = row.querySelector('td:nth-child(4)')?.textContent || '';
    const pr = row.querySelector('td:nth-child(5)')?.textContent || '';
    const temp = row.querySelector('td:nth-child(6)')?.textContent || '';
    const ttDose = row.querySelector('.badge-tt')?.textContent || '';
    const ironIcon = row.querySelector('td:nth-child(8) i');
    const ironSupp = ironIcon && ironIcon.classList.contains('fa-square-check') ? 'Yes ✓' : 'No ✗';
    const statusElement = row.querySelector('.status-pill');
    const status = statusElement?.textContent || '';

    // Populate view modal
    document.getElementById('viewMaternalTitle').textContent = 'Maternal Patient Profile';
    document.getElementById('viewMaternalSubtitle').textContent = `${name} ● ${code}`;
    document.getElementById('viewMaternalName').textContent = name;
    document.getElementById('viewMaternalCode').textContent = code;
    document.getElementById('viewMaternalPurok').textContent = purok;
    document.getElementById('viewMaternalStatus').textContent = status;
    document.getElementById('viewMaternalWeight').textContent = `${weight} kg`;
    document.getElementById('viewMaternalBP').textContent = `${bp} mmHg`;
    document.getElementById('viewMaternalPR').textContent = `${pr} bpm`;
    document.getElementById('viewMaternalTemp').textContent = `${temp} °C`;
    document.getElementById('viewMaternalTT').textContent = ttDose;
    document.getElementById('viewMaternalIron').textContent = ironSupp;

    // Show modal
    viewMaternalModal.style.display = 'flex';
    console.log(`Opening view modal for: ${name}`);
  }

  function bindViewButtons() {
    const viewBtns = document.querySelectorAll('.btn-subtle');
    viewBtns.forEach(btn => {
      btn.addEventListener('click', function() {
        const row = this.closest('tr');
        if (row) openMaternalView(row);
      });
    });
  }

  bindViewButtons();

  // Rendered rows are not present at initial binding time, so handle View clicks by delegation too.
  document.addEventListener('click', function(e) {
    const btn = e.target.classList && (e.target.classList.contains('btn-subtle')
      ? e.target
      : e.target.closest ? e.target.closest('.btn-subtle') : null);
    if (!btn) return;
    const row = btn.closest('tr');
    if (row && row.closest('#maternalTbody')) {
      openMaternalView(row);
    }
  });
  
  // Update button handler
  let currentMaternalRec = null;
  function openMaternalUpdate(row) {
    currentMaternalRec = row ? row._motherRec || null : null;
    const rec = currentMaternalRec || {};

    // Extract data from table row (fallback for rows without a rec reference)
    const nameElement = row.querySelector('td:first-child strong');
    const codeElement = row.querySelector('td:first-child .text-muted');
    const name = rec.name || nameElement?.textContent || '';
    const code = rec.code || codeElement?.textContent || '';
    const purok = rec.purok || row.querySelector('td:nth-child(2)')?.textContent || '';
    const weight = rec.weight !== undefined && rec.weight !== null ? rec.weight : (row.querySelector('td:nth-child(3)')?.textContent || '');
    const bp = rec.bp || row.querySelector('td:nth-child(4)')?.textContent || '';
    const pr = rec.pr !== undefined && rec.pr !== null ? rec.pr : (row.querySelector('td:nth-child(5)')?.textContent || '');
    const temp = rec.temp !== undefined && rec.temp !== null ? rec.temp : (row.querySelector('td:nth-child(6)')?.textContent || '');
    const ttDose = rec.ttDose || row.querySelector('.badge-tt')?.textContent || '';
    const ironIcon = row.querySelector('td:nth-child(8) i');
    const ironSupp = (rec.iron !== undefined)
      ? (rec.iron ? 'Yes' : 'No')
      : (ironIcon && ironIcon.classList.contains('fa-square-check') ? 'Yes' : 'No');
    const statusElement = row.querySelector('.status-pill');
    let status = 'Completed';
    if (statusElement) {
      if (statusElement.textContent.includes('Overdue')) status = 'Overdue';
      else if (statusElement.textContent.includes('Due This Month')) status = 'Due This Month';
    }

    // Populate update modal
    document.getElementById('updateMaternalSubtitle').textContent = `${name} ● ${code} ● ${purok}`;
    document.getElementById('updateMaternalName').value = name;
    document.getElementById('updateMaternalCode').value = code;
    document.getElementById('updateMaternalPurok').value = purok;
    document.getElementById('updateMaternalWeight').value = weight;
    document.getElementById('updateMaternalBP').value = bp;
    document.getElementById('updateMaternalPR').value = pr;
    document.getElementById('updateMaternalTemp').value = temp;
    document.getElementById('updateMaternalTT').value = ttDose;
    document.getElementById('updateMaternalIron').value = ironSupp;
    document.getElementById('updateMaternalStatus').value = status;

    // Show modal
    updateMaternalModal.style.display = 'flex';
  }

  function bindUpdateButtons() {
    const updateBtns = document.querySelectorAll('.btn-outline');
    updateBtns.forEach(btn => {
      btn.addEventListener('click', function() {
        const row = this.closest('tr');
        if (row) openMaternalUpdate(row);
      });
    });
  }

  bindUpdateButtons();

  // Rendered rows are not present at initial binding time, so handle Update clicks by delegation too.
  document.addEventListener('click', function(e) {
    const btn = e.target.classList && (e.target.classList.contains('btn-outline')
      ? e.target
      : e.target.closest ? e.target.closest('.btn-outline') : null);
    if (!btn) return;
    const row = btn.closest('tr');
    if (row && row.closest('#maternalTbody') && !btn.classList.contains('btn-report-action')) {
      openMaternalUpdate(row);
    }
  });
  
  // Close view modal handlers
  if (closeViewMaternalBtn) {
    closeViewMaternalBtn.addEventListener('click', () => {
      viewMaternalModal.style.display = 'none';
    });
  }
  
  if (cancelViewMaternalBtn) {
    cancelViewMaternalBtn.addEventListener('click', () => {
      viewMaternalModal.style.display = 'none';
    });
  }
  
  // Close update modal handlers
  if (closeUpdateMaternalBtn) {
    closeUpdateMaternalBtn.addEventListener('click', () => {
      updateMaternalModal.style.display = 'none';
    });
  }
  
  if (cancelUpdateMaternalBtn) {
    cancelUpdateMaternalBtn.addEventListener('click', () => {
      updateMaternalModal.style.display = 'none';
    });
  }
  
  // Close modals when clicking outside
  window.addEventListener('click', (e) => {
    if (e.target === maternalModal) {
      closeMaternalModal();
    }
    if (e.target === viewMaternalModal) {
      viewMaternalModal.style.display = 'none';
    }
    if (e.target === updateMaternalModal) {
      updateMaternalModal.style.display = 'none';
    }
  });
  
  // Handle update form submission (persists through the API)
  if (updateMaternalForm) {
    updateMaternalForm.addEventListener('submit', async function(e) {
      e.preventDefault();

      if (!currentMaternalRec) {
        window.alert('Error: No maternal record selected');
        return;
      }
      if (!api()) {
        window.alert('The API client failed to load. Please refresh the page.');
        return;
      }

      const payload = {
        weight: numberOrNull(document.getElementById('updateMaternalWeight').value),
        bp: document.getElementById('updateMaternalBP').value.trim(),
        pr: numberOrNull(document.getElementById('updateMaternalPR').value),
        temp: numberOrNull(document.getElementById('updateMaternalTemp').value),
        ttDose: document.getElementById('updateMaternalTT').value,
        iron: String(document.getElementById('updateMaternalIron').value).toLowerCase() === 'yes',
      };

      const submitBtn = updateMaternalForm.querySelector('button[type="submit"]');
      const originalLabel = submitBtn ? submitBtn.innerHTML : '';
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
      }

      try {
        await api().put('/maternal-records/' + currentMaternalRec.id, payload);
        await refreshMaternalData();
        updateMaternalModal.style.display = 'none';
        currentMaternalRec = null;
        window.alert('Maternal record updated successfully!');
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

  const deleteUpdateMaternalBtn = document.getElementById('deleteUpdateMaternalBtn');
  if (deleteUpdateMaternalBtn) {
    deleteUpdateMaternalBtn.addEventListener('click', async function() {
      if (!currentMaternalRec || !api()) return;
      if (!window.confirm('Delete this maternal record? This action cannot be undone.')) return;
      try {
        await api().del('/maternal-records/' + currentMaternalRec.id);
        await refreshMaternalData();
        updateMaternalModal.style.display = 'none';
        currentMaternalRec = null;
        window.alert('Maternal record deleted successfully.');
      } catch (err) {
        window.alert(api().errorMessage(err));
      }
    });
  }


  // Initialize
  updateUserProfile();
  setTimeout(() => {
    updateUserProfile();
  }, 100);

  // Start clock
  setInterval(updateClock, 1000);
  updateClock();
});