document.addEventListener('DOMContentLoaded', () => {
  // Validate session - page is BHW-only now
  if (!validateSession('bhw')) {
    return;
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
  // SAMPLE FALLBACK DATA (tests / shared data unavailable)
  // ============================================================

  const sampleData = {
    totalRecords: [
      { code: 'POB-C-001', name: 'KLINT KERVIN PANERIO', age: '4 mos', sex: 'Male', purok: 'Panaghiusa', status: 'Due This Month' },
      { code: 'POB-C-002', name: 'LIAM JAMES TAMAY', age: '6 mos', sex: 'Male', purok: 'Mauswagon', status: 'Completed' },
      { code: 'POB-C-003', name: 'AMARAH BASTATAS', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Overdue' },
      { code: 'POB-C-004', name: 'LUKA BENAVENTE', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Overdue' },
      { code: 'POB-C-005', name: 'ANNEZA BATAWAN', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Due This Month' },
      { code: 'POB-C-006', name: 'GINO GULLES', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Due This Month' },
      { code: 'POB-C-007', name: 'ARZHEL WAYNE REPOLIDON', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Completed' },
      { code: 'POB-C-008', name: 'SHAYLEE ELOISE DIAMADA', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Completed' },
      { code: 'POB-C-009', name: 'ASHIRA ELISE ROBLE', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Completed' },
      { code: 'POB-C-010', name: 'RAIDEN BRYCE MACAY', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Completed' }
    ],
    overdue: [
      { code: 'POB-C-003', name: 'AMARAH BASTATAS', type: 'Child', age: '2 mos', sex: 'Female', purok: 'Bayanihan', overdue: '7 days' },
      { code: 'POB-C-004', name: 'LUKA BENAVENTE', type: 'Child', age: '2 mos', sex: 'Male', purok: 'Bayanihan', overdue: '5 days' },
      { code: 'POB-C-006', name: 'GINO GULLES', type: 'Child', age: '2 mos', sex: 'Male', purok: 'Bayanihan', overdue: '4 days' },
      { code: 'POB-M-001', name: 'Cristina Mae Navarro', type: 'Maternal', age: '28 yrs', sex: 'Female', purok: 'San Isidro', overdue: '3 days' },
      { code: 'POB-M-002', name: 'Analiza Joy Soriano', type: 'Maternal', age: '25 yrs', sex: 'Female', purok: 'Tahimik', overdue: '2 days' }
    ],
    dueThisMonth: [
      { code: 'POB-C-001', name: 'KLINT KERVIN PANERIO', age: '4 mos', sex: 'Male', purok: 'Panaghiusa', dueDate: 'Aug 25, 2026' },
      { code: 'POB-C-005', name: 'ANNEZA BATAWAN', age: '2 mos', sex: 'Female', purok: 'Bayanihan', dueDate: 'Aug 28, 2026' },
      { code: 'POB-C-006', name: 'GINO GULLES', age: '2 mos', sex: 'Male', purok: 'Bayanihan', dueDate: 'Aug 30, 2026' }
    ],
    completed: [
      { code: 'POB-C-002', name: 'LIAM JAMES TAMAY', age: '6 mos', sex: 'Male', purok: 'Mauswagon', visitDate: 'Aug 15, 2026' },
      { code: 'POB-C-007', name: 'ARZHEL WAYNE REPOLIDON', age: '2 mos', sex: 'Male', purok: 'Bayanihan', visitDate: 'Aug 18, 2026' },
      { code: 'POB-C-008', name: 'SHAYLEE ELOISE DIAMADA', age: '2 mos', sex: 'Female', purok: 'Bayanihan', visitDate: 'Aug 20, 2026' },
      { code: 'POB-C-009', name: 'ASHIRA ELISE ROBLE', age: '2 mos', sex: 'Female', purok: 'Bayanihan', visitDate: 'Aug 21, 2026' }
    ],
    mothers: [
      { code: 'POB-M-001', name: 'Cristina Mae Navarro', type: 'Mother', purok: 'San Isidro', status: 'Overdue' },
      { code: 'POB-M-002', name: 'Analiza Joy Soriano', type: 'Mother', purok: 'Tahimik', status: 'Overdue' }
    ],
    bites: [
      { code: 'POB-AB-001', name: 'KEVIN A. MAGNAYON', type: 'AnimalBite', purok: 'San Isidro', pepStatus: 'On-going' }
    ],
    referrals: [
      { code: 'POB-R-001', name: 'Herminia Q. Batnag', type: 'Referral', purok: 'Pag asa', referralStatus: 'Pending' }
    ]
  };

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

  const logoutBtn = document.querySelector('.btn-logout');
  if (logoutBtn) {
    logoutBtn.addEventListener('click', () => {
      if (confirm('Are you sure you want to logout?')) {
        clearSession();
        window.location.href = 'index.html';
      }
    });
  }

  const notificationBtn = document.querySelector('.icon-btn');
  if (notificationBtn) {
    notificationBtn.style.cursor = 'pointer';
    notificationBtn.addEventListener('click', function () {
      alert('Notifications:\n● 3 children due for immunization\n● 2 maternal checkups overdue\n● System backup completed');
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
        <li class="na-item" data-code="${r.code || ''}" role="button" tabindex="0"
            title="Click to open record details" aria-label="View ${r.name}">
          <div class="na-icon"><i class="${recordIcon(r)}"></i></div>
          <div class="na-msg">
            <strong>${r.name}</strong>
            <div class="na-meta">${metaParts.join(' · ')} · ${it.label}</div>
          </div>
          <span class="status-pill status-${it.pillClass}">${it.pillText}</span>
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
            ? `${rec.pepStatus} — anti-rabies post-exposure prophylaxis course still in progress (${had.length}/4 doses given).`
            : `${rec.pepStatus} — anti-rabies PEP series (${had.length}/4 doses given).`}</span>
        </div>
        <div class="detail-summary">${rec.category || 'Category I'} · ${rec.animal || '—'} ${rec.animalStatus === 'Stray' ? '(stray)' : '(owned)'}</div>
        ${typeof PEP_DOSES !== 'undefined' ? `
        <div class="chips-label">PEP schedule received:</div>
        <div class="chip-row">
          ${PEP_DOSES.map(label => {
            const has = had.includes(label);
            return `<span class="chip-missing" style="${has ? 'background:rgba(34,197,94,0.15);color:var(--green);' : ''}"><i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i> ${label}</span>`;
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
            <span class="detail-status">${rec.referredTo || 'Not referred'}</span>
          </div>
          <div class="detail-row ${rec.nextPepDate ? 'ok' : 'miss'}">
            <i class="fa-solid fa-calendar-days"></i>
            <span class="detail-label">Next PEP Dose</span>
            <span class="detail-status">${formatDateLabel(rec.nextPepDate)}</span>
          </div>
        </div>
        <div class="detail-summary" style="font-size:11px; color:var(--muted);">
          <i class="fa-solid fa-user-shield"></i> Encoded by ${rec.referredBy || '—'} · Wound care: ${rec.woundCare || '—'}
        </div>
      `;
    } else if (isReferral) {
      html = `
        <div class="detail-banner ${rec.referralStatus === 'Rejected' ? 'warn' : 'success'}">
          <i class="fa-solid ${rec.referralStatus === 'Pending' ? 'fa-clock' : (rec.referralStatus === 'Rejected' ? 'fa-triangle-exclamation' : 'fa-circle-check')}"></i>
          <span>Referral is <strong>${rec.referralStatus}</strong> — ${rec.reason || 'see referral details'}.</span>
        </div>
        <div class="detail-summary">${rec.patientType || 'General'} patient · referred by <strong>${rec.referredBy || '—'}</strong></div>
        <div class="detail-grid">
          <div class="detail-row ok">
            <i class="fa-solid fa-hospital"></i>
            <span class="detail-label">Facility</span>
            <span class="detail-status">${rec.referredTo || '—'}</span>
          </div>
          <div class="detail-row ok">
            <i class="fa-solid fa-calendar-days"></i>
            <span class="detail-label">Refer Date</span>
            <span class="detail-status">${formatDateLabel(rec.referDate)}</span>
          </div>
          <div class="detail-row ${rec.referralStatus === 'Pending' || rec.referralStatus === 'Rejected' ? 'miss' : 'ok'}">
            <i class="fa-solid ${rec.referralStatus === 'Pending' || rec.referralStatus === 'Rejected' ? 'fa-circle-exclamation' : 'fa-circle-check'}"></i>
            <span class="detail-label">Referral Status</span>
            <span class="detail-status">${rec.referralStatus}</span>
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
            <span class="detail-status">${bpReading ? `${bpReading} — ${bpStatus}` : bpStatus}</span>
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
    // Build needs-attention items from sample data so tests + offline runs stay meaningful.
    const items = [];
    sampleData.overdue.forEach(r => {
      items.push({
        rec: { ...r, type: r.type === 'Maternal' ? 'Mother' : r.type },
        kind: 'overdue',
        label: r.overdue,
        pillClass: 'red',
        pillText: 'Overdue',
        priority: 0
      });
    });
    sampleData.dueThisMonth.forEach(r => {
      items.push({
        rec: { ...r, type: 'Child' },
        kind: 'duemonth',
        label: `Due ${r.dueDate}`,
        pillClass: 'yellow',
        pillText: 'Due This Month',
        priority: 4
      });
    });
    sampleData.bites.forEach(r => {
      items.push({
        rec: { ...r },
        kind: 'ongoing',
        label: 'PEP in progress',
        pillClass: 'yellow',
        pillText: r.pepStatus,
        priority: 3
      });
    });
    sampleData.referrals.forEach(r => {
      items.push({
        rec: { ...r },
        kind: 'refpending',
        label: 'Referral pending',
        pillClass: 'yellow',
        pillText: 'Pending',
        priority: 2
      });
    });
    items.sort((a, b) => a.priority - b.priority);

    renderNeedsAttention(items);

    setText('tmChildrenCount', sampleData.totalRecords.length);
    setText('tmMothersCount', sampleData.mothers.length);
    setText('tmBitesCount', sampleData.bites.length + sampleData.referrals.length);

    setText('tileChildrenCount', sampleData.totalRecords.length);
    setText('tileMothersCount', sampleData.mothers.length);
    setText('tileBitesCount', sampleData.bites.length + sampleData.referrals.length);
  }

  function renderLiveDashboard(records) {
    renderNeedsAttention(buildLiveNeedsAttention(records));
    renderCounts(records);
  }

  function init() {
    updateUserProfile();
    setTimeout(updateUserProfile, 100);

    renderGreeting();

    if (sharedDataAvailable) {
      renderLiveDashboard(getScopedRecords());
    } else {
      renderFallbackDashboard();
    }

    setInterval(updateClock, 1000);
    updateClock();
  }

  // ============================================================
  // EVENT DELEGATION: open record detail from any clickable element
  // ============================================================

  const closeRecordDetailBtn = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtn) closeRecordDetailBtn.addEventListener('click', closeRecordDetail);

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
    } else {
      [].concat(
        sampleData.totalRecords,
        sampleData.mothers,
        sampleData.bites,
        sampleData.referrals
      ).forEach(r => { if (r.code) recordMap[r.code] = r; });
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