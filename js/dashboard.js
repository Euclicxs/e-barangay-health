document.addEventListener('DOMContentLoaded', () => {
  // Validate session - page is BHW-only now
  if (!validateSession('bhw')) {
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
  const logoutBtn = document.querySelector('.btn-logout');
  if (logoutBtn) {
    logoutBtn.addEventListener('click', () => {
      if (confirm('Are you sure you want to logout?')) {
        clearSession();
        window.location.href = 'login.html';
      }
    });
  }

  // Notification bell
  const notificationBtn = document.querySelector('.icon-btn');
  if (notificationBtn) {
    notificationBtn.style.cursor = 'pointer';
    notificationBtn.addEventListener('click', function() {
      alert('Notifications:\n● 3 children due for immunization\n● 2 maternal checkups overdue\n● System backup completed');
    });
  }

  // STAT CARD MODAL FUNCTIONALITY
  const statCardModals = {
    'total-records': 'totalRecordsModal',
    'overdue': 'overdueModal',
    'due-this-month': 'dueThisMonthModal',
    'completed': 'completedModal',
    'animal-bite': 'animalBiteModal'
  };

  // Sample fallback data (used when shared purok data is not available, e.g. tests)
  const sampleData = {
    totalRecords: [
      { name: 'KLINT KERVIN PANERIO', age: '4 mos', sex: 'Male', purok: 'Panaghiusa', status: 'Due This Month' },
      { name: 'LIAM JAMES TAMAY', age: '6 mos', sex: 'Male', purok: 'Mauswagon', status: 'Completed' },
      { name: 'AMARAH BASTATAS', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Overdue' },
      { name: 'LUKA BENAVENTE', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Overdue' },
      { name: 'ANNEZA BATAWAN', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Due This Month' },
      { name: 'GINO GULLES', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Due This Month' },
      { name: 'ARZHEL WAYNE REPOLIDON', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Completed' },
      { name: 'SHAYLEE ELOISE DIAMADA', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Completed' },
      { name: 'ASHIRA ELISE ROBLE', age: '2 mos', sex: 'Female', purok: 'Bayanihan', status: 'Completed' },
      { name: 'RAIDEN BRYCE MACAY', age: '2 mos', sex: 'Male', purok: 'Bayanihan', status: 'Completed' }
    ],
    overdue: [
      { name: 'AMARAH BASTATAS', type: 'Child', age: '2 mos', sex: 'Female', purok: 'Bayanihan', overdue: '7 days' },
      { name: 'LUKA BENAVENTE', type: 'Child', age: '2 mos', sex: 'Male', purok: 'Bayanihan', overdue: '5 days' },
      { name: 'GINO GULLES', type: 'Child', age: '2 mos', sex: 'Male', purok: 'Bayanihan', overdue: '4 days' },
      { name: 'Cristina Mae Navarro', type: 'Maternal', age: '28 yrs', sex: 'Female', purok: 'San Isidro', overdue: '3 days' },
      { name: 'Analiza Joy Soriano', type: 'Maternal', age: '25 yrs', sex: 'Female', purok: 'Tahimik', overdue: '2 days' }
    ],
    dueThisMonth: [
      { name: 'KLINT KERVIN PANERIO', age: '4 mos', sex: 'Male', purok: 'Panaghiusa', dueDate: 'Aug 25, 2026' },
      { name: 'ANNEZA BATAWAN', age: '2 mos', sex: 'Female', purok: 'Bayanihan', dueDate: 'Aug 28, 2026' },
      { name: 'GINO GULLES', age: '2 mos', sex: 'Male', purok: 'Bayanihan', dueDate: 'Aug 30, 2026' }
    ],
    completed: [
      { name: 'LIAM JAMES TAMAY', age: '6 mos', sex: 'Male', purok: 'Mauswagon', visitDate: 'Aug 15, 2026' },
      { name: 'ARZHEL WAYNE REPOLIDON', age: '2 mos', sex: 'Male', purok: 'Bayanihan', visitDate: 'Aug 18, 2026' },
      { name: 'SHAYLEE ELOISE DIAMADA', age: '2 mos', sex: 'Female', purok: 'Bayanihan', visitDate: 'Aug 20, 2026' },
      { name: 'ASHIRA ELISE ROBLE', age: '2 mos', sex: 'Female', purok: 'Bayanihan', visitDate: 'Aug 21, 2026' }
    ]
  };

  // ============================================================
  // DATA LAYER - derived from shared purok-data.js when available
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

  // Purok keys visible to the logged-in BHW (null => show all)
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

  // All records visible to the BHW (already scoped + decorated)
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

  function statusPillClass(status) {
    if (status === 'Overdue') return 'red';
    if (status === 'Due This Month') return 'yellow';
    return 'green';
  }

  // Populate modal tables from live scoped data
  function populateModalFromLiveData(modalType, records) {
    if (modalType === 'total-records') {
      const tbody = document.getElementById('totalRecordsTable');
      if (!tbody) return;
      tbody.innerHTML = records
        .filter(r => r.type === 'Child')
        .map(r => `
          <tr>
            <td><strong class="clickable-name" data-code="${r.code}" title="View remaining vaccines/injections">${r.name}</strong></td>
            <td>${r.ageLabel || '—'}</td>
            <td>${r.purok}</td>
            <td><span class="status-pill status-${statusPillClass(r.status)}">• ${r.status}</span></td>
          </tr>
        `).join('') || '<tr><td colspan="4" style="color:#64748b;">No records for your assigned puroks.</td></tr>';
    } else if (modalType === 'overdue') {
      const tbody = document.getElementById('overdueTable');
      if (!tbody) return;
      tbody.innerHTML = records
        .filter(r => r.status === 'Overdue')
        .map(r => {
          const days = typeof getOverdueDays === 'function' ? getOverdueDays(r.nextVisitDate) : 0;
          const type = r.type === 'Child' ? 'Child' : 'Maternal';
          return `
            <tr>
              <td><strong class="clickable-name" data-code="${r.code}" title="View remaining vaccines/injections">${r.name}</strong></td>
              <td><span class="badge badge-${type === 'Child' ? 'cyan' : 'red'}">${type}</span></td>
              <td>${r.purok}</td>
              <td class="text-red">${days} day${days === 1 ? '' : 's'}</td>
            </tr>
          `;
        }).join('') || '<tr><td colspan="4" style="color:#64748b;">Nothing overdue for your assigned puroks. Great job!</td></tr>';
    } else if (modalType === 'due-this-month') {
      const tbody = document.getElementById('dueThisMonthTable');
      if (!tbody) return;
      tbody.innerHTML = records
        .filter(r => r.type === 'Child' && r.status === 'Due This Month')
        .map(r => `
          <tr>
            <td><strong class="clickable-name" data-code="${r.code}" title="View remaining vaccines/injections">${r.name}</strong></td>
            <td>${r.ageLabel || '—'}</td>
            <td>${r.purok}</td>
            <td>${formatDateLabel(r.nextVisitDate)}</td>
          </tr>
        `).join('') || '<tr><td colspan="4" style="color:#64748b;">No due visits this month for your assigned puroks.</td></tr>';
    } else if (modalType === 'completed') {
      const tbody = document.getElementById('completedTable');
      if (!tbody) return;
      tbody.innerHTML = records
        .filter(r => r.type === 'Child' && r.status === 'Completed')
        .map(r => `
          <tr>
            <td><strong class="clickable-name" data-code="${r.code}" title="View remaining vaccines/injections">${r.name}</strong></td>
            <td>${r.ageLabel || '—'}</td>
            <td>${r.purok}</td>
            <td>${formatDateLabel(r.lastVisitDate)}</td>
          </tr>
        `).join('') || '<tr><td colspan="4" style="color:#64748b;">No completed visits yet for your assigned puroks.</td></tr>';
    } else if (modalType === 'animal-bite') {
      const tbody = document.getElementById('animalBiteTable');
      if (!tbody) return;
      const rows = records
        .filter(r => r.type === 'AnimalBite' || r.type === 'Referral')
        .map(r => {
          const isBite = r.type === 'AnimalBite';
          const date = isBite ? r.biteDate : r.referDate;
          const status = isBite ? r.pepStatus : r.referralStatus;
          return `
            <tr>
              <td><strong class="clickable-name" data-code="${r.code}" title="View case details">${r.name}</strong></td>
              <td><span class="badge badge-${isBite ? 'cyan' : 'red'}">${isBite ? 'Animal Bite' : 'Referral'}</span></td>
              <td>${r.purok}</td>
              <td>${formatDateLabel(date)}</td>
              <td><span class="status-pill status-${biteStatusPill(status)}">• ${status}</span></td>
            </tr>
          `;
        }).join('');
      tbody.innerHTML = rows || '<tr><td colspan="5" style="color:#64748b;">No animal bite or referral records for your assigned puroks.</td></tr>';
    }
  }

  function biteStatusPill(status) {
    if (status === 'Due' || status === 'Rejected' || status === 'Overdue') return 'red';
    if (status === 'On-going' || status === 'Pending') return 'yellow';
    if (status === 'Referred' || status === 'Accepted') return 'cyan';
    return 'green'; // Complete / Completed
  }

  // Render the dashboard widgets from live scoped data
  function renderLiveDashboard(records) {
    const childRecords = records.filter(r => r.type === 'Child');
    const motherRecords = records.filter(r => r.type === 'Mother');
    const biteRecords = records.filter(r => r.type === 'AnimalBite');
    const referralRecords = records.filter(r => r.type === 'Referral');
    const overdueRecords = records.filter(r => r.status === 'Overdue');
    const dueChildRecords = childRecords.filter(r => r.status === 'Due This Month');
    const completedChildRecords = childRecords.filter(r => r.status === 'Completed');

    const overdueChildren = overdueRecords.filter(r => r.type === 'Child').length;
    const overdueMothers = overdueRecords.length - overdueChildren;

    const totalCountEl = document.getElementById('totalCountStat');
    const overdueCountEl = document.getElementById('overdueCountStat');
    const overdueSubEl = document.getElementById('overdueSubText');
    const dueCountEl = document.getElementById('dueThisMonthCountStat');
    const completedCountEl = document.getElementById('completedCountStat');
    const biteCountEl = document.getElementById('biteCountStat');
    const biteSubEl = document.getElementById('biteSubText');

    if (totalCountEl) totalCountEl.textContent = childRecords.length;
    if (overdueCountEl) overdueCountEl.textContent = overdueRecords.length;
    if (overdueSubEl) {
      overdueSubEl.textContent = `${overdueChildren} child · ${overdueMothers} maternal`;
    }
    if (dueCountEl) dueCountEl.textContent = dueChildRecords.length;
    if (completedCountEl) completedCountEl.textContent = completedChildRecords.length;
    if (biteCountEl) biteCountEl.textContent = biteRecords.length + referralRecords.length;
    if (biteSubEl) biteSubEl.textContent = `${biteRecords.length} PEP cases · ${referralRecords.length} referrals`;

    // Child Immunization Summary (first 3 children)
    const childList = document.getElementById('childSummaryList');
    if (childList) {
      childList.innerHTML = childRecords.slice(0, 3).map(r => `
        <li>
          <div>
            <strong class="clickable-name" data-code="${r.code}" title="View remaining vaccines/injections">${r.name}</strong>
            <span>Purok ${r.purok} · ${r.ageLabel || ''}</span>
          </div>
          <span class="status-pill status-${statusPillClass(r.status)}">• ${r.status}</span>
        </li>
      `).join('') || '<li><div><strong>No child records</strong><span>No children in your assigned puroks.</span></div></li>';
    }

    // Maternal / Prenatal Summary (first 3 mothers)
    const maternalList = document.getElementById('maternalSummaryList');
    if (maternalList) {
      maternalList.innerHTML = motherRecords.slice(0, 3).map(r => `
        <li>
          <div>
            <strong class="clickable-name" data-code="${r.code}" title="View remaining vaccines/injections">${r.name}</strong>
            <span>Purok ${r.purok} · ${r.ageLabel || ''}</span>
          </div>
          <span class="status-pill status-${statusPillClass(r.status)}">• ${r.status}</span>
        </li>
      `).join('') || '<li><div><strong>No maternal records</strong><span>No mothers in your assigned puroks.</span></div></li>';
    }

    // Animal Bite & Referral Summary (first 3 bite/referral records)
    const biteList = document.getElementById('biteSummaryList');
    if (biteList) {
      const combined = [];
      biteRecords.forEach(r => combined.push({ rec: r, isBite: true }));
      referralRecords.forEach(r => combined.push({ rec: r, isBite: false }));
      biteList.innerHTML = combined.slice(0, 3).map(({ rec, isBite }) => {
        const status = isBite ? rec.pepStatus : rec.referralStatus;
        const date = isBite ? rec.biteDate : rec.referDate;
        return `
          <li>
            <div>
              <strong class="clickable-name" data-code="${rec.code}" title="View case details">${rec.name}</strong>
              <span>${isBite ? 'Animal bite' : 'Referral'} · Purok ${rec.purok} · ${formatDateLabel(date)}</span>
            </div>
            <span class="status-pill status-${biteStatusPill(status)}">• ${status}</span>
          </li>
        `;
      }).join('') || '<li><div><strong>No bite/referral records</strong><span>No cases in your assigned puroks.</span></div></li>';
    }

    // Purok Breakdown (children per assigned purok)
    const breakdownEl = document.getElementById('purokBreakdownList');
    if (breakdownEl) {
      const keys = getScopedPuroks() || Object.keys(purokData);
      const counts = keys.map(key => {
        const purok = purokData[key];
        if (!purok) return null;
        const children = (purok.records || []).filter(r => r.type === 'Child').length;
        return { name: purok.name, count: children };
      }).filter(Boolean);

      const maxCount = Math.max(1, ...counts.map(c => c.count));

      breakdownEl.innerHTML = counts.map((c, idx) => `
        <div class="breakdown-item">
          <div class="item-info">
            <span>${c.name}</span>
            <span>${c.count}</span>
          </div>
          <div class="progress-bg"><div class="progress-bar ${idx % 2 === 0 ? 'cyan' : 'blue'}" style="width: ${(c.count / maxCount) * 100}%;"></div></div>
        </div>
      `).join('');
    }

    // Subtitle + sidebar assigned puroks
    const assignedKeys = getScopedPuroks();
    const subtitle = document.getElementById('dashboardSubtitle');
    if (subtitle) {
      if (assignedKeys && assignedKeys.length > 0) {
        const names = assignedKeys.map(k => purokData[k] ? purokData[k].name : k);
        subtitle.textContent = `Summary of health records for ${names.map(n => `Purok ${n}`).join(' & ')}`;
      } else {
        subtitle.textContent = 'Summary of health records for Brgy. Poblacion, Matanao';
      }
    }
    const assignedPuroksEl = document.getElementById('userAssignedPuroks');
    if (assignedPuroksEl) {
      assignedPuroksEl.textContent = '';
      if (assignedKeys && assignedKeys.length > 0) {
        assignedPuroksEl.textContent = assignedKeys.map(k => purokData[k] ? purokData[k].name : k).join(' · ');
      }
    }

    renderChildVaccineCoverage(childRecords);
    renderMaternalCoverage(motherRecords);
  }

  // Live Vaccine Coverage Rate card (scoped to assigned records)
  function dashboardCoverageBarClass(pct) {
    if (pct >= 80) return 'green';
    if (pct >= 50) return 'yellow';
    return 'red';
  }

  function renderChildVaccineCoverage(childRecords) {
    const listEl = document.getElementById('dashboardVaccineCoverage');
    if (!listEl) return;
    const total = childRecords.length;
    if (total === 0) {
      listEl.innerHTML = '<p style="color:#64748b; font-size:12px;">No child records for your assigned puroks.</p>';
      return;
    }
    const codes = typeof VACCINES !== 'undefined' ? VACCINES : ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];
    listEl.innerHTML = codes.map(code => {
      const covered = childRecords.filter(r => Array.isArray(r.vaccines) && r.vaccines.includes(code)).length;
      const pct = Math.round((covered / total) * 100);
      const cls = dashboardCoverageBarClass(pct);
      return `
        <div class="coverage-item">
          <div class="item-info">
            <span>${code}</span>
            <span class="text-${cls}">${pct}% (${covered}/${total})</span>
          </div>
          <div class="progress-bg"><div class="progress-bar ${cls}" style="width: ${pct}%;"></div></div>
        </div>
      `;
    }).join('');
  }

  // Live Maternal Care Coverage card (TT ladder, iron, high-BP monitoring)
  function parseMaternalBp(bp) {
    const parts = String(bp || '').split('/');
    return { sys: parseInt(parts[0], 10) || 0, dia: parseInt(parts[1], 10) || 0 };
  }
  function isHighMaternalBp(bp) {
    const { sys, dia } = parseMaternalBp(bp);
    return sys >= 130 || dia >= 80;
  }

  function renderMaternalCoverage(motherRecords) {
    const listEl = document.getElementById('dashboardMaternalCoverage');
    if (!listEl) return;
    const total = motherRecords.length;
    if (total === 0) {
      listEl.innerHTML = '<p style="color:#64748b; font-size:12px;">No maternal records for your assigned puroks.</p>';
      return;
    }

    const ttRows = [];
    for (let dose = 1; dose <= 5; dose++) {
      const reached = motherRecords.filter(r => (parseInt(String(r.ttDose).replace(/\D/g, ''), 10) || 0) >= dose).length;
      const pct = Math.round((reached / total) * 100);
      const cls = dashboardCoverageBarClass(pct);
      ttRows.push(`
        <div class="breakdown-item">
          <div class="item-info">
            <span>TT ${dose} Reached</span>
            <span class="text-${cls}">${pct}% (${reached}/${total})</span>
          </div>
          <div class="progress-bg"><div class="progress-bar ${cls}" style="width: ${pct}%;"></div></div>
        </div>
      `);
    }

    const ironCount = motherRecords.filter(r => !!r.iron).length;
    const ironPct = Math.round((ironCount / total) * 100);
    const ironCls = dashboardCoverageBarClass(ironPct);
    const ironRow = `
      <div class="breakdown-item">
        <div class="item-info">
          <span>Iron Supp. Taken</span>
          <span class="text-${ironCls}">${ironPct}% (${ironCount}/${total})</span>
        </div>
        <div class="progress-bg"><div class="progress-bar ${ironCls}" style="width: ${ironPct}%;"></div></div>
      </div>
    `;

    const bpCount = motherRecords.filter(r => isHighMaternalBp(r.bp)).length;
    const bpPct = Math.round((bpCount / total) * 100);
    const bpRow = `
      <div class="breakdown-item">
        <div class="item-info">
          <span>High BP (≥130/80)</span>
          <span class="text-${bpCount > 0 ? 'red' : 'green'}">${bpPct}% (${bpCount}/${total})</span>
        </div>
        <div class="progress-bg"><div class="progress-bar ${bpCount > 0 ? 'red' : 'green'}" style="width: ${bpPct}%;"></div></div>
      </div>
    `;

    listEl.innerHTML = ttRows.join('') + ironRow + bpRow;
  }

  // ============ RECORD DETAIL MODAL (remaining vaccines / injections per person) ============
  function buildDashboardRecordMap() {
    const map = {};
    getScopedRecords().forEach(r => { if (r.code) map[r.code] = r; });
    return map;
  }

  function renderRecordDetail(code) {
    const rec = buildDashboardRecordMap()[code];
    if (!rec) return;

    const isChild = rec.type === 'Child';
    const isAnimalBite = rec.type === 'AnimalBite';
    const isReferral = rec.type === 'Referral';
    const iconEl = document.getElementById('recordDetailIcon');
    if (iconEl) {
      iconEl.innerHTML = isAnimalBite
        ? '<i class="fa-solid fa-paw"></i>'
        : (isReferral ? '<i class="fa-solid fa-arrow-up-right-dots"></i>' : (isChild
          ? '<i class="fa-solid fa-child"></i>'
          : '<i class="fa-solid fa-person-pregnant"></i>'));
    }
    const nameEl = document.getElementById('recordDetailName');
    if (nameEl) nameEl.textContent = rec.name;
    const metaEl = document.getElementById('recordDetailMeta');
    if (metaEl) metaEl.textContent = `${rec.type} · ${rec.code} · Purok ${rec.purok} · ${rec.address || 'No address'}`;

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
            : `${rec.pepStatus} — anti-rabies PEP ${rec.pepStatus === 'Complete' ? 'series completed' : 'course in schedule'} (${had.length}/4 doses given).`}</span>
        </div>
        <div class="detail-summary">${rec.category || 'Category I'} · ${rec.animal || '—'} ${rec.animalStatus === 'Stray' ? '(stray)' : '(owned)'}</div>
        ${typeof PEP_DOSES !== 'undefined' ? `
        <div class="chips-label">PEP schedule received:</div>
        <div class="chip-row">
          ${PEP_DOSES.map(label => {
            const has = had.includes(label);
            return `<span class="chip-missing" style="${has ? 'background:rgba(34,197,94,0.15);color:var(--accent-green);' : ''}"><i class="fa-solid ${has ? 'fa-circle-check' : 'fa-circle-xmark'}"></i> ${label}</span>`;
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
        <div class="detail-summary" style="font-size:11px; color:#64748b;">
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
    } else {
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

  // Populate modal tables
  function populateModal(modalType) {
    if (sharedDataAvailable) {
      populateModalFromLiveData(modalType, getScopedRecords());
      return;
    }

    // ----- Fallback to sample data (tests / shared data unavailable) -----
    if (modalType === 'total-records') {
      const tbody = document.getElementById('totalRecordsTable');
      if (tbody) {
        tbody.innerHTML = sampleData.totalRecords.map(record => `
          <tr>
            <td><strong>${record.name}</strong></td>
            <td>${record.age}</td>
            <td>${record.purok}</td>
            <td><span class="status-pill status-${record.status === 'Overdue' ? 'red' : record.status === 'Due This Month' ? 'yellow' : 'green'}">${record.status}</span></td>
          </tr>
        `).join('');
      }
    } else if (modalType === 'overdue') {
      const tbody = document.getElementById('overdueTable');
      if (tbody) {
        tbody.innerHTML = sampleData.overdue.map(record => `
          <tr>
            <td><strong>${record.name}</strong></td>
            <td><span class="badge badge-${record.type === 'Child' ? 'cyan' : 'red'}">${record.type}</span></td>
            <td>${record.purok}</td>
            <td class="text-red">${record.overdue}</td>
          </tr>
        `).join('');
      }
    } else if (modalType === 'due-this-month') {
      const tbody = document.getElementById('dueThisMonthTable');
      if (tbody) {
        tbody.innerHTML = sampleData.dueThisMonth.map(record => `
          <tr>
            <td><strong>${record.name}</strong></td>
            <td>${record.age}</td>
            <td>${record.purok}</td>
            <td>${record.dueDate}</td>
          </tr>
        `).join('');
      }
    } else if (modalType === 'completed') {
      const tbody = document.getElementById('completedTable');
      if (tbody) {
        tbody.innerHTML = sampleData.completed.map(record => `
          <tr>
            <td><strong>${record.name}</strong></td>
            <td>${record.age}</td>
            <td>${record.purok}</td>
            <td>${record.visitDate}</td>
          </tr>
        `).join('');
      }
    }
  }


  // Attach click handlers to stat cards with data-modal attributes
  const statCards = document.querySelectorAll('.stat-card[data-modal]');
  
  statCards.forEach((card) => {
    // Set cursor style for visual feedback
    card.style.cursor = 'pointer';
    
    // Use addEventListener for more reliable event handling
    card.addEventListener('click', function(event) {
      // Prevent any event bubbling issues
      event.stopPropagation();
      
      // Get the modal type from data-modal attribute
      const modalType = this.getAttribute('data-modal');
      
      // Get the corresponding modal ID from the mapping
      const modalId = statCardModals[modalType];
      
      // Find the modal element
      const modal = document.getElementById(modalId);
      
      if (modal) {
        // Populate the modal with data before showing it
        populateModal(modalType);
        
        // Display the modal
        modal.style.display = 'flex';
      }
    });
  });

  // Close modal handlers
  document.querySelectorAll('[data-close]').forEach(btn => {
    btn.addEventListener('click', function() {
      const modalId = this.getAttribute('data-close');
      const modal = document.getElementById(modalId);
      if (modal) modal.style.display = 'none';
    });
  });

  // Close modal on outside click
  window.addEventListener('click', (e) => {
    if (e.target.classList.contains('modal')) {
      e.target.style.display = 'none';
    }
  });

  // Record detail modal: open from any clickable name (modal tables + summary lists).
  // Capture phase so no other handler can stopPropagation() and silently swallow the click.
  document.addEventListener('click', function(e) {
    const nameEl = e.target.closest ? e.target.closest('.clickable-name[data-code]') : null;
    if (!nameEl) return;
    const code = nameEl.getAttribute('data-code');
    if (!code) return;
    // Hide any open stat-card modal so only the detail modal is visible
    document.querySelectorAll('.modal').forEach(m => {
      if (m.style.display === 'flex' && m.id !== 'recordDetailModal') m.style.display = 'none';
    });
    renderRecordDetail(code);
  }, true);

  const closeRecordDetailBtn = document.getElementById('closeRecordDetailBtn');
  if (closeRecordDetailBtn) closeRecordDetailBtn.addEventListener('click', closeRecordDetail);
  document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    const detailModal = document.getElementById('recordDetailModal');
    if (detailModal && detailModal.style.display === 'flex') {
      closeRecordDetail();
    }
  });

  // Initialize
  updateUserProfile();
  setTimeout(() => {
    updateUserProfile();
  }, 100);

  if (sharedDataAvailable) {
    renderLiveDashboard(getScopedRecords());
  }

  // Start clock
  setInterval(updateClock, 1000);
  updateClock();
});