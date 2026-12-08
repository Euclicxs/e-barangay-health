document.addEventListener('DOMContentLoaded', async () => {
  const escapeHtml = window.escapeHtml;
  // Install modal dismissal immediately, before asynchronous session hydration.
  const closeRecordDetailBtnEarly = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtnEarly) {
    closeRecordDetailBtnEarly.onclick = function () {
      const modal = document.getElementById('recordDetailModal');
      if (modal) modal.style.display = 'none';
      const body = document.getElementById('recordDetailBody');
      if (body) body.innerHTML = '';
    };
  }
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    const modal = document.getElementById('recordDetailModal');
    if (modal && modal.style.display === 'flex') modal.style.display = 'none';
  });

  // Wait for the API-backed dataset before rendering anything.
  if (window.AppData && window.AppData.ready && typeof window.AppData.ready.then === 'function') {
    try { await window.AppData.ready; } catch (err) { console.error('Unable to load data from the server:', err); }
  }

  let me;
  try {
    me = await (window.ApiClient ? window.ApiClient.get('/auth/me') : Promise.reject(new Error('API unavailable')));
  } catch (err) {
    if (err && err.status === 401) { window.location.replace('index.html'); return; }
    console.error('Unable to verify the BHW session:', err);
    window.alert((window.ApiClient && window.ApiClient.errorMessage) ? window.ApiClient.errorMessage(err) : 'Unable to verify the BHW session. Please check the server connection.');
    return;
  }
  if (!me || !me.user) { window.location.replace('index.html'); return; }
  if (me.user.role !== 'bhw') { window.location.replace(me.user.role === 'admin' ? 'admin.html' : 'index.html'); return; }

  if (window.AppData && typeof window.AppData.refresh === 'function') {
    try {
      await window.AppData.refresh();
    } catch (err) {
      if (err && err.status === 401) { window.location.replace('index.html'); return; }
      console.error('Unable to refresh the BHW dashboard data:', err);
    }
  }

  // ============================================================
  // SHARED HELPERS
  // ============================================================

  const sharedDataAvailable = typeof purokData !== 'undefined' && typeof computeStatus === 'function';

  function formatDateLabel(dateStr) {
    if (!dateStr) return 'N/A';
    const parts = String(dateStr).split('-');
    if (parts.length !== 3) return dateStr;
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const m = parseInt(parts[1], 10);
    const d = parseInt(parts[2], 10);
    const y = parseInt(parts[0], 10);
    if (!m || !d || !y) return dateStr;
    return `${months[m - 1]} ${d}, ${y}`;
  }

  function computeAgeLabel(birthDate) {
    if (!birthDate) return '';
    const parts = String(birthDate).split('-');
    const birth = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
    if (isNaN(birth.getTime())) return '';
    const now = new Date();
    let months = (now.getFullYear() - birth.getFullYear()) * 12 + (now.getMonth() - birth.getMonth());
    if (now.getDate() < birth.getDate()) months--;
    if (months < 0) months = 0;
    if (months < 12) return `${months} mo${months === 1 ? '' : 's'}`;
    const years = Math.floor(months / 12);
    const rem = months % 12;
    return rem > 0 ? `${years} yr ${rem} mo` : `${years} yr${years === 1 ? '' : 's'}`;
  }

  function isInCurrentMonth(dateStr) {
    if (!dateStr) return false;
    const parts = String(dateStr).split('-');
    if (parts.length !== 3) return false;
    const now = new Date();
    return parseInt(parts[0], 10) === now.getFullYear() && parseInt(parts[1], 10) === now.getMonth() + 1;
  }

  // ============================================================
  // LIVE DATA LAYER (shared purok-data.js when available)
  // ============================================================

  function getScopedPuroks() {
    if (sharedDataAvailable && typeof getCurrentUserAssignedPuroks === 'function') {
      const keys = getCurrentUserAssignedPuroks();
      if (keys) return keys;
    }
    if (sharedDataAvailable) {
      return Object.keys(purokData);
    }
    return null;
  }

  function getScopedRecords() {
    if (!sharedDataAvailable) return [];

    const keys = getScopedPuroks() || Object.keys(purokData);
    const records = [];

    keys.forEach(key => {
      const purok = purokData[key];
      if (!purok) return;
      (purok.records || []).forEach(rec => {
        records.push({
          ...rec,
          purok: purok.name,
          purokKey: key,
          status: computeStatus(rec.nextVisitDate, rec.lastVisitDate),
          ageLabel: computeAgeLabel(rec.birthDate)
        });
      });
    });

    return records;
  }


  // ============================================================
  // USER PROFILE, CLOCK, LOGOUT, NOTIFICATION
  // ============================================================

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

    const assignedPuroksEl = document.getElementById('userAssignedPuroks');
    if (assignedPuroksEl) {
      const keys = getScopedPuroks();
      if (sharedDataAvailable) {
        if (keys && keys.length > 0) {
          assignedPuroksEl.textContent = keys.map(k => purokData[k] ? purokData[k].name : k).join(' · ');
        } else {
          assignedPuroksEl.textContent = 'All puroks';
        }
      } else {
        assignedPuroksEl.textContent = 'All puroks';
      }
    }
  }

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

  const notificationBtn = document.querySelector('.icon-btn');
  if (notificationBtn) {
    notificationBtn.style.cursor = 'pointer';
    notificationBtn.addEventListener('click', function () {
      const summary = `${document.getElementById('followDueToday')?.textContent || 0} due today\n` +
        `${document.getElementById('followOverdue')?.textContent || 0} overdue\n` +
        `${document.getElementById('followPendingReferrals')?.textContent || 0} pending referrals`;
      alert(summary);
    });
  }

  // ============================================================
  // NEEDS ATTENTION LIST
  // ============================================================

  function statusPillClass(status) {
    if (status === 'Overdue') return 'red';
    if (status === 'Due This Month') return 'yellow';
    return 'green';
  }

  function biteStatusPill(status) {
    if (status === 'Due' || status === 'Rejected' || status === 'Overdue') return 'red';
    if (status === 'On-going' || status === 'Pending') return 'yellow';
    if (status === 'Referred' || status === 'Accepted') return 'cyan';
    return 'green'; // Complete / Completed
  }

  function recordIcon(rec) {
    if (rec.type === 'AnimalBite') return 'fa-solid fa-paw';
    if (rec.type === 'Referral') return 'fa-solid fa-arrow-up-right-dots';
    if (rec.type === 'Mother') return 'fa-solid fa-person-pregnant';
    return 'fa-solid fa-child';
  }

  function typeLabel(rec) {
    if (rec.type === 'AnimalBite') return 'Animal bite';
    if (rec.type === 'Referral') return 'Referral';
    if (rec.type === 'Mother') return 'Maternal';
    return 'Child';
  }

  // Build an ordered list of { rec, kind, label, pillClass }
  function buildLiveNeedsAttention(records) {
    const items = [];

    records
      .filter(r => (r.type === 'Child' || r.type === 'Mother') && r.status === 'Overdue')
      .forEach(r => {
        const days = typeof getOverdueDays === 'function' ? getOverdueDays(r.nextVisitDate) : 0;
        items.push({
          rec: r,
          kind: 'overdue',
          label: `${days} day${days === 1 ? '' : 's'} overdue`,
          pillClass: statusPillClass('Overdue'),
          pillText: 'Overdue',
          priority: 0
        });
      });

    records
      .filter(r => r.type === 'AnimalBite' && r.pepStatus === 'Due')
      .forEach(r => {
        items.push({
          rec: r,
          kind: 'bedue',
          label: 'PEP dose missed',
          pillClass: biteStatusPill(r.pepStatus),
          pillText: r.pepStatus,
          priority: 1
        });
      });

    records
      .filter(r => r.type === 'Referral' && r.referralStatus === 'Pending')
      .forEach(r => {
        items.push({
          rec: r,
          kind: 'refpending',
          label: 'Referral pending',
          pillClass: biteStatusPill(r.referralStatus),
          pillText: 'Pending',
          priority: 2
        });
      });

    records
      .filter(r => r.type === 'AnimalBite' && r.pepStatus === 'On-going' && r.nextPepDate)
      .forEach(r => {
        items.push({
          rec: r,
          kind: 'ongoing',
          label: `Next PEP dose ${formatDateLabel(r.nextPepDate)}`,
          pillClass: biteStatusPill(r.pepStatus),
          pillText: 'On-going',
          priority: 3
        });
      });

    records
      .filter(r => (r.type === 'Child' || r.type === 'Mother') && r.status === 'Due This Month')
      .forEach(r => {
        items.push({
          rec: r,
          kind: 'duemonth',
          label: 'Visit due this month',
          pillClass: statusPillClass('Due This Month'),
          pillText: 'Due This Month',
          priority: 4
        });
      });

    return items.sort((a, b) => a.priority - b.priority);
  }

  function renderNeedsAttention(items) {
    const list = document.getElementById('needsAttentionList');
    const count = document.getElementById('needsAttentionCount');
    if (!list) {
      if (count) count.textContent = '0';
      return;
    }

    if (!items.length) {
      list.innerHTML = `
        <li class="na-empty">
          <i class="fa-solid fa-circle-check"></i>
          Nothing needs your attention right now. Great job!
        </li>`;
      if (count) count.textContent = '0 items';
      return;
    }

    const limited = items.slice(0, 10);
    list.innerHTML = limited.map(it => {
      const r = it.rec;
      const metaParts = [`Purok ${r.purok || '—'}`, typeLabel(r)];
      if (it.kind === 'overdue' || it.kind === 'duemonth') {
        const age = (r.ageLabel || '').trim();
        if (age) metaParts.push(age);
      }
      return `
        <li class="na-item" data-code="${escapeHtml(r.code || '')}" role="button" tabindex="0"
            title="Click to open record details" aria-label="View ${escapeHtml(r.name)}">
          <div class="na-icon"><i class="${recordIcon(r)}"></i></div>
          <div class="na-msg">
            <strong>${escapeHtml(r.name)}</strong>
            <div class="na-meta">${escapeHtml(metaParts.join(' · '))} · ${escapeHtml(it.label)}</div>
          </div>
          <span class="status-pill status-${escapeHtml(it.pillClass)}">${escapeHtml(it.pillText)}</span>
        </li>`;
    }).join('');

    if (items.length > limited.length) {
      list.insertAdjacentHTML('beforeend', `<li class="na-more">…and ${items.length - limited.length} more item${items.length - limited.length === 1 ? '' : 's'}</li>`);
    }

    if (count) count.textContent = `${items.length} item${items.length === 1 ? '' : 's'}`;

    const subtitle = document.getElementById('greetingSubtitle');
    if (subtitle) {
      subtitle.textContent = `Here is what needs your attention today (${items.length} item${items.length === 1 ? '' : 's'}).`;
    }
  }

  // ============================================================
  // THIS MONTH STRIP + NAV TILES
  // ============================================================

  function setText(id, value) {
    const el = document.getElementById(id);
    if (el) el.textContent = value;
  }

  // Monthly-active counts: any record that is overdue/due, or has a visit/case date this month.
  function monthlyActive(recordsOfType) {
    return recordsOfType.filter(r =>
      r.status === 'Overdue' ||
      r.status === 'Due This Month' ||
      isInCurrentMonth(r.nextVisitDate) ||
      isInCurrentMonth(r.lastVisitDate) ||
      isInCurrentMonth(r.biteDate) ||
      isInCurrentMonth(r.referDate)
    ).length;
  }

  function renderCounts(records) {
    const childRecords = records.filter(r => r.type === 'Child');
    const motherRecords = records.filter(r => r.type === 'Mother');
    const biteRecords = records.filter(r => r.type === 'AnimalBite');
    const referralRecords = records.filter(r => r.type === 'Referral');

    setText('tmChildrenCount', monthlyActive(childRecords));
    setText('tmMothersCount', monthlyActive(motherRecords));
    setText('tmBitesCount', biteRecords.filter(r => r.pepStatus === 'On-going' || r.pepStatus === 'Due').length +
                            referralRecords.filter(r => r.referralStatus === 'Pending' || r.referralStatus === 'Accepted').length);

    setText('tileChildrenCount', childRecords.length);
    setText('tileMothersCount', motherRecords.length);
    setText('tileBitesCount', biteRecords.length + referralRecords.length);
  }

  // ============================================================
  // GREETING
  // ============================================================

  function renderGreeting() {
    const session = getSession();
    const header = document.getElementById('greetingLine');
    if (header) {
      const first = session && session.firstName ? session.firstName : '';
      header.textContent = first ? `Hello, ${first}!` : 'Hello!';
    }
  }

  // ============================================================
  // RECORD DETAIL MODAL (remaining vaccines / injections per person)
  // ============================================================

  function buildRecordMap(records) {
    const map = {};
    records.forEach(r => { if (r.code) map[r.code] = r; });
    return map;
  }

  function isHighMaternalBp(bp) {
    const parts = String(bp || '').split('/');
    const sys = parseInt(parts[0], 10) || 0;
    const dia = parseInt(parts[1], 10) || 0;
    return sys >= 130 || dia >= 80;
  }

  function renderRecordDetail(code, recordMap) {
    const rec = recordMap[code];
    if (!rec) return;

    const isChild = rec.type === 'Child';
    const isMother = rec.type === 'Mother';
    const isAnimalBite = rec.type === 'AnimalBite';
    const isReferral = rec.type === 'Referral';

    const iconEl = document.getElementById('recordDetailIcon');
    if (iconEl) {
      iconEl.innerHTML = isAnimalBite
        ? '<i class="fa-solid fa-paw"></i>'
        : (isReferral
          ? '<i class="fa-solid fa-arrow-up-right-dots"></i>'
          : (isChild
            ? '<i class="fa-solid fa-child"></i>'
            : '<i class="fa-solid fa-person-pregnant"></i>'));
    }
    const nameEl = document.getElementById('recordDetailName');
    if (nameEl) nameEl.textContent = rec.name;
    const metaEl = document.getElementById('recordDetailMeta');
    if (metaEl) metaEl.textContent = `${typeLabel(rec)} · ${rec.code} · Purok ${rec.purok || '—'}`;

    const body = document.getElementById('recordDetailBody');
    if (!body) return;

    const vaxCodes = typeof VACCINES !== 'undefined' ? VACCINES : ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];

    let html = '';
    if (isAnimalBite) {
      const had = Array.isArray(rec.doses) ? rec.doses : [];
      const missed = (rec.pepStatus === 'Due' || rec.pepStatus === 'On-going');
      html = `
        <div class="detail-banner ${missed ? 'warn' : 'success'}">
          <i class="fa-solid ${missed ? 'fa-triangle-exclamation' : 'fa-shield-halved'}"></i>
          <span>${missed
            ? `${escapeHtml(rec.pepStatus)} — anti-rabies post-exposure prophylaxis course still in progress (${had.length}/4 doses given).`
            : `${escapeHtml(rec.pepStatus)} — anti-rabies PEP series (${had.length}/4 doses given).`}</span>
        </div>
        <div class="detail-summary">${escapeHtml(rec.category || 'Category I')} · ${escapeHtml(rec.animal || '—')} ${rec.animalStatus === 'Stray' ? '(stray)' : '(owned)'}</div>
        ${typeof PEP_DOSES !== 'undefined' ? `
        <div class="chips-label">PEP schedule received:</div>
        <div class="chip-row">
          ${PEP_DOSES.map(label => {
            const has = had.includes(label);
            return `<span class="chip-missing" style="${has ? 'background:rgba(34,197,94,0.15);color:var(--green);' : ''}"><i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i> ${escapeHtml(label)}</span>`;
          }).join('')}
        </div>` : ''}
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
            <span class="detail-status">${escapeHtml(formatDateLabel(rec.nextPepDate))}</span>
          </div>
        </div>
        <div class="detail-summary" style="font-size:11px; color:var(--muted);">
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
            <span class="detail-status">${escapeHtml(formatDateLabel(rec.referDate))}</span>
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
    } else if (isMother) {
      const level = parseInt(String(rec.ttDose).replace(/\D/g, ''), 10) || 0;
      const missingTt = 5 - level;
      const missingIron = rec.iron ? 0 : 1;
      const missingTotal = missingTt + missingIron;
      const bpReading = rec.bp ? String(rec.bp) : '';
      const bpHigh = isHighMaternalBp(rec.bp);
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
      html = `<div class="detail-summary">Record details are unavailable for this entry.</div>`;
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

  // ============================================================
  // MAIN RENDER
  // ============================================================

  function renderFallbackDashboard() {
    renderNeedsAttention([]);
    setText('tmChildrenCount', 0);
    setText('tmMothersCount', 0);
    setText('tmBitesCount', 0);
    setText('tileChildrenCount', 0);
    setText('tileMothersCount', 0);
    setText('tileBitesCount', 0);
  }

  function renderLiveDashboard(records) {
    renderNeedsAttention(buildLiveNeedsAttention(records));
    renderCounts(records);
  }

  let followUpItems = [];

  function liveQueueItem(item) {
    const status = item.status === 'Overdue' ? 'Overdue'
      : (item.status === 'Due Today' ? 'Due This Month' : 'Upcoming');
    return {
      rec: {
        code: item.entity_id ? `${item.category}-${item.entity_id}` : '',
        name: item.patient,
        type: item.category === 'Maternal' ? 'Mother'
          : (item.category === 'Immunization' ? 'Child'
          : (item.category === 'Animal Bite' ? 'AnimalBite' : item.category)),
        purok: item.purok,
        status,
      },
      kind: item.category.toLowerCase().replace(/\s+/g, '-'),
      label: `${item.reason}${item.due_date ? ' - ' + item.due_date : ''}`,
      pillClass: item.priority === 'High' ? 'red' : (item.status === 'Due Today' ? 'yellow' : 'green'),
      pillText: item.status,
      priority: item.priority === 'High' ? 0 : 4,
    };
  }

  async function loadFollowUpQueue() {
    const api = window.ApiClient;
    if (!api) {
      renderNeedsAttention([]);
      setText('followUpSummaryCount', 'No server data');
      return;
    }
    try {
      const purokSelect = document.getElementById('followUpPurok');
      if (purokSelect && purokSelect.options.length === 0) {
        const puroks = await api.get('/puroks');
        purokSelect.innerHTML = '<option value="">All Puroks</option>' +
          (puroks || []).map(p => `<option value="${escapeHtml(p.id)}">${escapeHtml(p.name)}</option>`).join('');
      }
      const visitDate = document.getElementById('followUpVisitDate');
      if (visitDate && !visitDate.value) visitDate.value = new Date().toISOString().slice(0, 10);
      const params = new URLSearchParams();
      params.set('date', visitDate ? visitDate.value : new Date().toISOString().slice(0, 10));
      if (purokSelect && purokSelect.value) params.set('purok_id', purokSelect.value);
      const result = await api.get('/follow-ups/queue?' + params.toString());
      followUpItems = result.items || [];
      renderNeedsAttention(followUpItems.map(liveQueueItem));
      const summary = result.summary || {};
      setText('followDueToday', summary.due_today || 0);
      setText('followOverdue', summary.overdue || 0);
      setText('followUpcoming', summary.upcoming || 0);
      setText('followPendingReferrals', summary.pending_referrals || 0);
      setText('followCompleted', summary.completed || 0);
      setText('followUpSummaryCount', `${followUpItems.length} item${followUpItems.length === 1 ? '' : 's'}`);
      if (sharedDataAvailable) renderCounts(getScopedRecords());
      renderVisitMasterlist();
    } catch (err) {
      renderNeedsAttention([]);
      setText('followUpSummaryCount', 'Unable to load follow-up data');
      const container = document.getElementById('followUpMasterlist');
      if (container) container.innerHTML = '<p>No data available. Check server connectivity and try again.</p>';
    }
  }

  function renderVisitMasterlist() {
    const container = document.getElementById('followUpMasterlist');
    if (!container) return;
    if (!followUpItems.length) {
      container.innerHTML = '<p>No data available for the selected Purok and visit date.</p>';
      return;
    }
    container.innerHTML =
      '<table style="width:100%;border-collapse:collapse"><thead><tr>' +
      '<th>Patient</th><th>Purok</th><th>Category</th><th>Reason</th><th>Due</th><th>Status</th><th>Priority</th><th>Action</th></tr></thead><tbody>' +
      followUpItems.map((item, index) =>
        `<tr><td>${escapeHtml(item.patient)}</td><td>${escapeHtml(item.purok)}</td><td>${escapeHtml(item.category)}</td><td>${escapeHtml(item.reason)}</td><td>${escapeHtml(item.due_date || '—')}</td><td>${escapeHtml(item.status)}</td><td>${escapeHtml(item.priority)}</td>` +
        `<td><button type="button" class="btn-save follow-complete" data-index="${index}">Mark completed</button></td></tr>`
      ).join('') + '</tbody></table>';
  }

  function init() {
    updateUserProfile();
    setTimeout(updateUserProfile, 100);

    renderGreeting();
    loadFollowUpQueue();

    const generateBtn = document.getElementById('generateVisitMasterlist');
    if (generateBtn) generateBtn.addEventListener('click', loadFollowUpQueue);
    const printBtn = document.getElementById('printVisitMasterlist');
    if (printBtn) printBtn.addEventListener('click', () => window.print());
    const purokSelect = document.getElementById('followUpPurok');
    if (purokSelect) purokSelect.addEventListener('change', loadFollowUpQueue);
    const visitDate = document.getElementById('followUpVisitDate');
    if (visitDate) visitDate.addEventListener('change', loadFollowUpQueue);
    document.addEventListener('click', async function(e) {
      const button = e.target.closest ? e.target.closest('.follow-complete') : null;
      if (!button) return;
      const item = followUpItems[Number(button.dataset.index)];
      if (!item || !window.ApiClient) return;
      const action = window.prompt('Action taken:');
      if (action === null) return;
      const outcome = window.prompt('Outcome:') || '';
      const notes = window.prompt('Notes:') || '';
      try {
        await window.ApiClient.post('/follow-ups/records', {
          patient_id: item.patient_id,
          purok_id: item.purok_id,
          category: item.category,
          source_entity_type: item.category.toLowerCase(),
          source_entity_id: item.entity_id,
          reason: item.reason,
          follow_up_date: item.due_date || (visitDate ? visitDate.value : new Date().toISOString().slice(0, 10)),
          action_taken: action,
          outcome,
          notes,
          status: 'Completed',
        });
        await loadFollowUpQueue();
      } catch (err) {
        window.alert(window.ApiClient.errorMessage(err));
      }
    });

    setInterval(updateClock, 1000);
    updateClock();
  }

  // ============================================================
  // EVENT DELEGATION: open record detail from any clickable element
  // ============================================================

  const closeRecordDetailBtn = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtn) {
    closeRecordDetailBtn.onclick = closeRecordDetail;
    closeRecordDetailBtn.addEventListener('click', closeRecordDetail);
  }

  document.addEventListener('click', function (e) {
    const nameEl = e.target.closest ? e.target.closest('[data-code]') : null;
    if (!nameEl) return;
    const code = nameEl.getAttribute('data-code');
    if (!code) return;
    // Hide any other open modal so only the detail modal is visible
    document.querySelectorAll('.modal').forEach(m => {
      if (m.style.display === 'flex' && m.id !== 'recordDetailModal') m.style.display = 'none';
    });
    const recordMap = sharedDataAvailable ? {} : {};
    if (sharedDataAvailable) {
      getScopedRecords().forEach(r => { if (r.code) recordMap[r.code] = r; });
    }
    renderRecordDetail(code, recordMap);
  }, true);

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    const detailModal = document.getElementById('recordDetailModal');
    if (detailModal && detailModal.style.display === 'flex') {
      closeRecordDetail();
    }
  });

  // Keyboard activation for clickable needs-attention rows
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const target = e.target.closest ? e.target.closest('.na-item[data-code]') : null;
    if (!target) return;
    e.preventDefault();
    target.click();
  });

  // Close modal on outside click
  window.addEventListener('click', (e) => {
    if (e.target.classList.contains('modal')) {
      e.target.style.display = 'none';
    }
  });

  init();
});