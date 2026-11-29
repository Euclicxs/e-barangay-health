document.addEventListener('DOMContentLoaded', async () => {
  // Wait for the API-backed dataset before rendering anything.
  if (window.AppData && typeof window.AppData.ready === 'function') {
    try {
      await window.AppData.ready;
    } catch (err) {
      console.error('Unable to load data from the server:', err);
      window.alert('Unable to load health records from the server. Please make sure Apache and MariaDB are running, then refresh the page.');
      return;
    }
  }

  // Validate the server session before loading BHW-only reports.
  try {
    const me = await (window.ApiClient ? window.ApiClient.get('/auth/me') : Promise.reject(new Error('API unavailable')));
    if (!me || !me.user || me.user.role !== 'bhw') {
      window.location.href = '/e-barangay-health/html/index.html';
      return;
    }
    if (window.AppData && typeof window.AppData.refresh === 'function') {
      await window.AppData.refresh();
    }
  } catch (err) {
    window.location.href = '/e-barangay-health/html/index.html';
    return;
  }

  // Update user profile information
  function updateUserProfile() {
    console.log('=== updateUserProfile called ===');
    const session = getSession();
    if (!session) return;

    const userName = getCurrentUserName();
    const userId = getCurrentUserId();

    // Update user profile in sidebar
    const userAvatar = document.querySelector('.user-profile .avatar');
    const userNameElement = document.getElementById('userNameDisplay') || document.querySelector('.user-info h4');
    const userRoleElement = document.getElementById('userRoleDisplay') || document.querySelector('.user-info p');

    if (userAvatar) {
      const firstLetter = userName.charAt(0).toUpperCase();
      userAvatar.textContent = firstLetter;
      userAvatar.style.display = 'flex';
      userAvatar.style.alignItems = 'center';
      userAvatar.style.justifyContent = 'center';
      userAvatar.style.visibility = 'visible';
      console.log('✓ Avatar:', firstLetter);
    }

    if (userNameElement) {
      userNameElement.textContent = userName;
    }

    if (userRoleElement) {
      if (session.userType === 'admin') {
        userRoleElement.textContent = 'Admin Access';
      } else {
        userRoleElement.textContent = `BHW ● ID: ${userId}`;
      }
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

  // ========== DATA LAYER (scoped to the logged-in BHW's assigned puroks) ==========
  const VACCINE_ORDER = ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];
  const VACCINE_DONUT_COLORS = ['#06b6d4', '#22c55e', '#eab308', '#ef4444', '#3b82f6', '#ec4899', '#f97316'];
  const VACCINE_LEGEND_CLASSES = ['bg-cyan', 'bg-green', 'bg-yellow', 'bg-red', 'bg-blue', 'bg-pink', 'bg-orange'];

  function getAssignedPurokKeys() {
    if (typeof getCurrentUserAssignedPuroks === 'function') {
      const keys = getCurrentUserAssignedPuroks();
      if (keys && keys.length) return keys;
    }
    return null; // no assignment info => show all
  }

  function getScopeKeys() {
    const assigned = getAssignedPurokKeys();
    if (assigned) return assigned;
    return typeof purokData !== 'undefined' ? Object.keys(purokData) : [];
  }

  function getPurokKeyName(key) {
    if (typeof purokData !== 'undefined' && purokData[key]) return purokData[key].name;
    return String(key);
  }

  function scopedRecords() {
    const records = [];
    getScopeKeys().forEach(key => {
      if (typeof purokData === 'undefined') return;
      const purok = purokData[key];
      if (!purok || !purok.records) return;
      purok.records.forEach(rec => {
        const status = computeStatus(rec.nextVisitDate, rec.lastVisitDate);
        records.push({ rec, purok: purok.name, purokKey: key, status });
      });
    });
    return records;
  }

  function scopedChildren() {
    return scopedRecords().filter(item => item.rec.type === 'Child');
  }

  function scopedMothers() {
    return scopedRecords().filter(item => item.rec.type === 'Mother');
  }

  function rangeStatusClass(rate) {
    if (rate >= 80) return 'green-dot';
    if (rate >= 50) return 'yellow-dot';
    return 'red-dot';
  }

  function rangeTextClass(rate) {
    if (rate >= 80) return 'text-green';
    if (rate >= 50) return 'text-yellow';
    return 'text-red';
  }

  const scopeKeys = getScopeKeys();
  const allRecords = scopedRecords();
  const children = scopedChildren();
  const mothers = scopedMothers();
  const totalChildren = children.length;
  const totalMothers = mothers.length;

  const childrenCompleted = children.filter(item => item.status === 'Completed').length;
  const mothersCompleted = mothers.filter(item => item.status === 'Completed').length;
  const totalVisits = allRecords.length;
  const completedTotal = allRecords.filter(item => item.status === 'Completed').length;

  // Animal bite & referral stats (scoped)
  const biteRecords = allRecords.filter(item => item.rec.type === 'AnimalBite');
  const referralRecords = allRecords.filter(item => item.rec.type === 'Referral');
  const totalBites = biteRecords.length;
  const totalReferrals = referralRecords.length;
  const pepDueCount = biteRecords.filter(item => item.rec.pepStatus === 'Due').length;
  const pepOngoingCount = biteRecords.filter(item => item.rec.pepStatus === 'On-going').length;
  const pepCompleteCount = biteRecords.filter(item => item.rec.pepStatus === 'Complete').length;
  const pepReferredCount = biteRecords.filter(item => item.rec.pepStatus === 'Referred').length;
  const refPendingCount = referralRecords.filter(item => item.rec.referralStatus === 'Pending').length;
  const refAcceptedCount = referralRecords.filter(item => item.rec.referralStatus === 'Accepted').length;
  const refCompletedCount = referralRecords.filter(item => item.rec.referralStatus === 'Completed').length;
  const refRejectedCount = referralRecords.filter(item => item.rec.referralStatus === 'Rejected').length;

  const totalHouseholds = scopeKeys.reduce((sum, key) => {
    return sum + (typeof purokData !== 'undefined' && purokData[key] ? (Number(purokData[key].households) || 0) : 0);
  }, 0);

  // Per-vaccine coverage across scoped children
  const vaccineCounts = {};
  VACCINE_ORDER.forEach(v => vaccineCounts[v] = 0);
  children.forEach(item => {
    (item.rec.vaccines || []).forEach(v => {
      if (vaccineCounts.hasOwnProperty(v)) vaccineCounts[v] += 1;
    });
  });

  const vaccineCoverage = {};
  VACCINE_ORDER.forEach(v => {
    vaccineCoverage[v] = totalChildren ? Math.round((vaccineCounts[v] / totalChildren) * 100) : 0;
  });

  const totalDoses = VACCINE_ORDER.reduce((sum, v) => sum + vaccineCounts[v], 0);

  // Maternal care coverage (TT ladder, iron supplementation, high-BP monitoring)
  function parseBpForReports(bp) {
    const parts = String(bp || '').split('/');
    return { sys: parseInt(parts[0], 10) || 0, dia: parseInt(parts[1], 10) || 0 };
  }
  function isHighBpForReports(bp) {
    const { sys, dia } = parseBpForReports(bp);
    return sys >= 130 || dia >= 80;
  }
  const ttReach = [0, 0, 0, 0, 0, 0];
  mothers.forEach(item => {
    const dose = parseInt(String(item.rec.ttDose).replace(/\D/g, ''), 10) || 0;
    for (let d = 1; d <= Math.min(dose, 5); d++) ttReach[d] += 1;
  });
  const ironCount = mothers.filter(item => !!item.rec.iron).length;
  const highBpCount = mothers.filter(item => isHighBpForReports(item.rec.bp)).length;

  // Active BHWs across scoped puroks (distinct)
  const activeBhwIds = new Set();
  if (typeof getUsersByPurokKey === 'function') {
    scopeKeys.forEach(key => {
      const users = getUsersByPurokKey(key);
      (users || []).forEach(u => activeBhwIds.add(u.id || u.code || u.name));
    });
  }
  const activeBhwCount = activeBhwIds.size > 0 ? activeBhwIds.size : (allRecords.length ? 1 : 0);

  // Vaccination rate per purok (% of children with the full primary series)
  const purokRateMap = {};
  scopeKeys.forEach(key => {
    const ch = allRecords.filter(item => item.purokKey === key && item.rec.type === 'Child');
    if (!ch.length) {
      purokRateMap[key] = 0;
      return;
    }
    const fully = ch.filter(item => (item.rec.vaccines || []).length >= VACCINE_ORDER.length).length;
    purokRateMap[key] = Math.round((fully / ch.length) * 100);
  });

  const purokChartData = {
    labels: scopeKeys.map(getPurokKeyName),
    values: scopeKeys.map(key => purokRateMap[key]),
    colors: scopeKeys.map(key => {
      const rate = purokRateMap[key];
      if (rate >= 80) return '#22c55e';
      if (rate >= 50) return '#eab308';
      if (rate > 0) return '#ef4444';
      return '#334155';
    })
  };

  const vaccineChartData = {
    labels: VACCINE_ORDER,
    values: VACCINE_ORDER.map(v => vaccineCounts[v])
  };

  // Coverage % for BHW log
  const coveragePct = allRecords.length ? Math.round((completedTotal / allRecords.length) * 100) : 0;

  // Update the page subtitle with the scope being displayed
  const subtitleEl = document.querySelector('.page-title-section p');
  if (subtitleEl) {
    const base = 'Generate and download health reports for Brgy. Poblacion, Matanao';
    const names = scopeKeys.map(getPurokKeyName);
    subtitleEl.textContent = assignedKeysPresent()
      ? `${base} — Showing assigned puroks: ${names.join(' · ')}`
      : base;
  }

  function assignedKeysPresent() {
    const assigned = getAssignedPurokKeys();
    return assigned !== null && assigned.length > 0;
  }

  // Populate top report cards with computed values
  const reportCards = document.querySelectorAll('.reports-three-col .report-card');
  if (reportCards.length >= 1) {
    const strongEls = reportCards[0].querySelectorAll('.report-stats-list strong');
    if (strongEls[0]) strongEls[0].textContent = String(totalHouseholds);
    if (strongEls[1]) strongEls[1].textContent = String(childrenCompleted);
    if (strongEls[2]) strongEls[2].textContent = String(mothersCompleted);
    console.log(`Monthly: households=${totalHouseholds}, children=${childrenCompleted}, mothers=${mothersCompleted}`);
  }
  if (reportCards.length >= 2) {
    const listEl = reportCards[1].querySelector('.report-stats-list');
    if (listEl) {
      listEl.innerHTML = VACCINE_ORDER.map(v => {
        const pct = vaccineCoverage[v];
        return `<p><span class="dot ${rangeStatusClass(pct)}"></span> ${v}: <strong class="${rangeTextClass(pct)}">${pct}%</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${vaccineCounts[v]}/${totalChildren})</span></p>`;
      }).join('');
      console.log('Vaccination coverage updated', vaccineCoverage);
    }
  }
  if (reportCards.length >= 3) {
    const strongEls = reportCards[2].querySelectorAll('.report-stats-list strong');
    if (strongEls[0]) strongEls[0].textContent = String(totalVisits);
    if (strongEls[1]) strongEls[1].textContent = String(activeBhwCount);
    if (strongEls[2]) strongEls[2].textContent = `${coveragePct}%`;
    console.log(`BHW log: visits=${totalVisits}, active=${activeBhwCount}, coverage=${coveragePct}%`);
  }
  if (reportCards.length >= 4) {
    const listEl = reportCards[3].querySelector('.report-stats-list');
    if (listEl) {
      const rows = [];
      for (let d = 1; d <= 5; d++) {
        const pct = totalMothers ? Math.round((ttReach[d] / totalMothers) * 100) : 0;
        rows.push(`<p><span class="dot ${rangeStatusClass(pct)}"></span> TT ${d} Reached: <strong class="${rangeTextClass(pct)}">${pct}%</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${ttReach[d]}/${totalMothers})</span></p>`);
      }
      const ironPct = totalMothers ? Math.round((ironCount / totalMothers) * 100) : 0;
      rows.push(`<p><span class="dot ${rangeStatusClass(ironPct)}"></span> Iron Supp.: <strong class="${rangeTextClass(ironPct)}">${ironPct}%</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${ironCount}/${totalMothers})</span></p>`);
      const bpPct = totalMothers ? Math.round((highBpCount / totalMothers) * 100) : 0;
      const bpDot = bpPct > 0 ? 'red-dot' : 'green-dot';
      const bpText = bpPct > 0 ? 'text-red' : 'text-green';
      rows.push(`<p><span class="dot ${bpDot}"></span> High BP: <strong class="${bpText}">${bpPct}%</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${highBpCount}/${totalMothers})</span></p>`);
      listEl.innerHTML = rows.join('');
      console.log(`Maternal coverage: iron=${ironCount}, highBP=${highBpCount}, ttReach=${ttReach.slice(1).join(',')}`);
    }
  }
  if (reportCards.length >= 5) {
    const listEl = reportCards[4].querySelector('.report-stats-list');
    if (listEl) {
      listEl.innerHTML = `
        <p><span class="dot ${totalBites ? 'yellow-dot' : 'green-dot'}"></span> Animal Bite Cases: <strong>${totalBites}</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${pepDueCount} due · ${pepOngoingCount} on-going)</span></p>
        <p><span class="dot ${pepDueCount > 0 ? 'red-dot' : 'green-dot'}"></span> PEP Due: <strong class="${pepDueCount > 0 ? 'text-red' : 'text-green'}">${pepDueCount}</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${pepCompleteCount} complete · ${pepReferredCount} referred)</span></p>
        <p><span class="dot ${totalReferrals ? 'yellow-dot' : 'green-dot'}"></span> Referrals Logged: <strong>${totalReferrals}</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${refPendingCount} pending · ${refAcceptedCount} accepted)</span></p>
        <p><span class="dot ${refCompletedCount > 0 ? 'green-dot' : 'yellow-dot'}"></span> Referrals Completed: <strong class="${refCompletedCount > 0 ? 'text-green' : 'text-yellow'}">${refCompletedCount}</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${refRejectedCount} rejected)</span></p>
      `;
      console.log(`Animal bite report: bites=${totalBites}, referrals=${totalReferrals}`);
    }
  }

  // ========== CHARTS ==========
  const barReady = typeof Chart !== 'undefined' && document.getElementById('purokBarChart');
  const donutReady = typeof Chart !== 'undefined' && document.getElementById('vaccineDonutChart');

  if (barReady) {
    const ctxBar = document.getElementById('purokBarChart').getContext('2d');
    new Chart(ctxBar, {
      type: 'bar',
      data: {
        labels: purokChartData.labels,
        datasets: [{
          data: purokChartData.values,
          backgroundColor: purokChartData.colors,
          borderRadius: 4,
          barThickness: 28
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false }
        },
        scales: {
          y: {
            min: 0,
            max: 100,
            ticks: {
              stepSize: 25,
              callback: value => value + '%',
              color: '#64748b',
              font: { size: 10 }
            },
            grid: { color: '#1e293b' }
          },
          x: {
            ticks: {
              color: '#94a3b8',
              font: { size: 10 }
            },
            grid: { display: false }
          }
        }
      }
    });
  }

  if (donutReady) {
    const ctxDonut = document.getElementById('vaccineDonutChart').getContext('2d');
    new Chart(ctxDonut, {
      type: 'doughnut',
      data: {
        labels: vaccineChartData.labels,
        datasets: [{
          data: vaccineChartData.values,
          backgroundColor: VACCINE_DONUT_COLORS,
          borderWidth: 0,
          hoverOffset: 4
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '70%',
        plugins: {
          legend: { display: false }
        }
      }
    });
  }

  // Refresh the donut legend numbers from computed distribution
  const donutLegendEl = document.querySelector('.donut-legend');
  if (donutLegendEl) {
    donutLegendEl.innerHTML = VACCINE_ORDER.map((v, idx) => {
      return `<span><span class="legend-box ${VACCINE_LEGEND_CLASSES[idx]}"></span> ${v} <strong>${vaccineCounts[v]}</strong></span>`;
    }).join('');
  }

  // ========== REPORTS & EXPORTS BUTTONS ==========
  const btnPrintReport = document.getElementById('btnPrintReport');

  if (btnPrintReport) {
    btnPrintReport.addEventListener('click', () => {
      window.print();
    });
  }

  const btnGenerateCustom = document.getElementById('btnGenerateCustom');
  if (btnGenerateCustom) {
    btnGenerateCustom.addEventListener('click', () => {
      document.getElementById('analyticsPeriod')?.focus();
    });
  }

  // Initialize - Update profile immediately
  updateUserProfile();

  // ========== DATE PERIOD FILTER BUTTONS ==========
  const quickDateBtns = document.querySelectorAll('.btn-quick-date');
  const dateDisplay = document.getElementById('filter-date-display');
  const periodTag = document.getElementById('active-period-tag');

  quickDateBtns.forEach(btn => {
    btn.addEventListener('click', function() {
      quickDateBtns.forEach(b => b.classList.remove('active'));
      this.classList.add('active');

      const period = this.getAttribute('data-period');
      const fullMonth = period === 'Aug 2026' ? 'August 2026' : 
                       (period === 'Sep 2026' ? 'September 2026' : 'October 2026');

      if (dateDisplay) dateDisplay.value = fullMonth;
      if (periodTag) periodTag.textContent = `${fullMonth} Health Report`;

      const periodSelect = document.getElementById('analyticsPeriod');
      const start = document.getElementById('analyticsStart');
      const end = document.getElementById('analyticsEnd');
      if (periodSelect) periodSelect.value = 'custom';
      if (start) {
        start.hidden = false;
        const monthIndex = period === 'Aug 2026' ? 7 : (period === 'Sep 2026' ? 8 : 9);
        start.value = `2026-${String(monthIndex + 1).padStart(2, '0')}-01`;
      }
      if (end) {
        end.hidden = false;
        const monthIndex = period === 'Aug 2026' ? 7 : (period === 'Sep 2026' ? 8 : 9);
        const last = new Date(2026, monthIndex + 1, 0);
        end.value = `2026-${String(monthIndex + 1).padStart(2, '0')}-${String(last.getDate()).padStart(2, '0')}`;
      }
      refreshAnalytics();
    });
  });

  // CSV builders
  function buildVaccinationCsv() {
    let csv = 'Vaccine,Coverage,Total_Children,Immunized\n';
    VACCINE_ORDER.forEach(v => {
      csv += `${v},${vaccineCoverage[v]}%,${totalChildren},${vaccineCounts[v]}\n`;
    });
    return csv;
  }

  function buildMonthlyCsv() {
    let csv = 'Category,Count,Percentage\n';
    const base = totalHouseholds || 1;
    csv += `Households,${totalHouseholds},100%\n`;
    csv += `Children Immunized,${childrenCompleted},${totalHouseholds ? Math.round((childrenCompleted / base) * 100) : 0}%\n`;
    csv += `Mothers Checked,${mothersCompleted},${totalHouseholds ? Math.round((mothersCompleted / base) * 100) : 0}%\n`;
    return csv;
  }

  function buildBhwCsv() {
    let csv = 'Category,Count,Value\n';
    csv += `Total Visits,${totalVisits},-\n`;
    csv += `Active BHWs,${activeBhwCount},-\n`;
    csv += `Coverage,${coveragePct}%,${coveragePct}%\n`;
    return csv;
  }

  function buildMaternalCsv() {
    let csv = 'Indicator,Reached,Total_Mothers,Percentage\n';
    for (let d = 1; d <= 5; d++) {
      const pct = totalMothers ? Math.round((ttReach[d] / totalMothers) * 100) : 0;
      csv += `TT ${d} Reached,${ttReach[d]},${totalMothers},${pct}%\n`;
    }
    const ironPct = totalMothers ? Math.round((ironCount / totalMothers) * 100) : 0;
    csv += `Iron Supplementation,${ironCount},${totalMothers},${ironPct}%\n`;
    const bpPct = totalMothers ? Math.round((highBpCount / totalMothers) * 100) : 0;
    csv += `High BP (>= 130/80),${highBpCount},${totalMothers},${bpPct}%\n`;
    return csv;
  }

  function csvField(value) {
    const str = value === null || typeof value === 'undefined' ? '' : String(value);
    return /[",\n]/.test(str) ? `"${str.replace(/"/g, '""')}"` : str;
  }

  function buildAnimalBiteCsv() {
    let csv = 'Type,Code,Name,Age,Sex,Purok,Bite_Date,Animal,Category,PEP_Status,Referred_To,Referral_Status,Refer_Date\n';
    biteRecords.forEach(item => {
      const r = item.rec;
      csv += `Animal Bite,${csvField(r.code)},${csvField(r.name)},${csvField(r.age)},${csvField(r.sex)},${csvField(item.purok)},${csvField(r.biteDate)},${csvField(r.animal)},${csvField(r.category)},${csvField(r.pepStatus)},${csvField(r.referredTo)},,\n`;
    });
    referralRecords.forEach(item => {
      const r = item.rec;
      csv += `Referral,${csvField(r.code)},${csvField(r.name)},${csvField(r.age)},${csvField(r.sex)},${csvField(item.purok)},,,,,${csvField(r.referredTo)},${csvField(r.referralStatus)},${csvField(r.referDate)}\n`;
    });
    csv += `\nAnimal Bite Cases,${totalBites}\n`;
    csv += `PEP Due,${pepDueCount}\n`;
    csv += `PEP On-going,${pepOngoingCount}\n`;
    csv += `PEP Complete,${pepCompleteCount}\n`;
    csv += `PEP Referred,${pepReferredCount}\n`;
    csv += `Referrals Logged,${totalReferrals}\n`;
    csv += `Referrals Pending,${refPendingCount}\n`;
    csv += `Referrals Accepted,${refAcceptedCount}\n`;
    csv += `Referrals Completed,${refCompletedCount}\n`;
    csv += `Referrals Rejected,${refRejectedCount}\n`;
    return csv;
  }

  function triggerDownload(content, filename) {
    const blob = new Blob([content], { type: 'text/csv;charset=utf-8;' });
    const url = window.URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    window.URL.revokeObjectURL(url);
  }

  function matchingCsvFor(title) {
    if (totalChildren === 0 && totalMothers === 0 && totalBites === 0 && totalReferrals === 0) return buildMonthlyCsv();
    if (title.includes('Animal Bite')) return buildAnimalBiteCsv();
    if (title.includes('Vaccination')) return buildVaccinationCsv();
    if (title.includes('Accomplishment')) return buildMonthlyCsv();
    if (title.includes('Maternal') || title.includes('Prenatal')) return buildMaternalCsv();
    if (title.includes('BHW')) return buildBhwCsv();
    return buildMonthlyCsv();
  }

  // Print report-card buttons — open the browser print dialog scoped to that report card
  const pdfButtons = document.querySelectorAll('.btn-report-action:not(.btn-outline)');
  pdfButtons.forEach(btn => {
    btn.addEventListener('click', function() {
      const reportCard = this.closest('.report-card');
      const reportTitle = reportCard && reportCard.querySelector('h3') ? reportCard.querySelector('h3').textContent : 'Report';
      const period = dateDisplay ? dateDisplay.value : 'October 2026';

      console.log(`Printing report: ${reportTitle} for ${period}`);

      const dateEl = document.querySelector('.print-date-text');
      if (dateEl) dateEl.textContent = new Date().toLocaleString('en-US', { dateStyle: 'full', timeStyle: 'short' });

      if (reportCard) reportCard.classList.add('print-this');
      window.print();
      if (reportCard) reportCard.classList.remove('print-this');
    });
  });

  // Export CSV buttons (report cards)
  const csvButtons = document.querySelectorAll('.btn-report-action.btn-outline');
  csvButtons.forEach(btn => {
    btn.addEventListener('click', function() {
      const reportCard = this.closest('.report-card');
      const reportTitle = reportCard.querySelector('h3')?.textContent || 'Data';
      const period = dateDisplay ? dateDisplay.value : 'October 2026';

      console.log(`Exporting CSV: ${reportTitle} for ${period}`);

      const originalText = this.innerHTML;
      this.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Exporting...';
      this.disabled = true;

      setTimeout(() => {
        this.innerHTML = originalText;
        this.disabled = false;

        const csvData = matchingCsvFor(reportTitle);
        const filename = `${reportTitle.replace(/\s+/g, '_')}_${period.replace(/\s+/g, '_')}.csv`;
        triggerDownload(csvData, filename);
        alert(`✅ CSV Exported!\n\nFile: ${filename}\n\nDownloaded to your Downloads folder!`);
      }, 1500);
    });
  });

  // Print buttons (if any) — open the print dialog for the current report view
  const printButtons = document.querySelectorAll('.btn-print');
  printButtons.forEach(btn => {
    btn.addEventListener('click', function() {
      const dateEl = document.querySelector('.print-date-text');
      if (dateEl) dateEl.textContent = new Date().toLocaleString('en-US', { dateStyle: 'full', timeStyle: 'short' });
      window.print();
    });
  });

  console.log('Reports & Exports functionality loaded');

  // ========== CHART EXPORT FUNCTIONALITY ==========
  // Export Vaccination Rate per Purok Chart
  const btnChartExport = document.querySelector('.btn-chart-export');
  if (btnChartExport) {
    btnChartExport.addEventListener('click', () => {
      const period = document.getElementById('filter-date-display')?.value || 'October 2026';

      let csvContent = 'Purok,Vaccination_Rate_(%),Status\n';

      purokChartData.labels.forEach((label, index) => {
        const rate = purokChartData.values[index];
        let status = '';
        if (rate >= 80) status = 'Complete';
        else if (rate >= 50) status = 'Moderate';
        else if (rate > 0) status = 'Concern';
        else status = 'No Data';

        csvContent += `${label},${rate},${status}\n`;
      });

      csvContent += '\n';
      csvContent += 'SUMMARY STATISTICS\n';
      const average = (purokChartData.values.reduce((a, b) => a + b, 0) / (purokChartData.values.length || 1) || 0).toFixed(1);
      const highest = purokChartData.values.length ? Math.max(...purokChartData.values) : 0;
      const lowest = purokChartData.values.length ? Math.min(...purokChartData.values) : 0;
      csvContent += `Average_Rate,${average}%\n`;
      csvContent += `Highest_Rate,${highest}%\n`;
      csvContent += `Lowest_Rate,${lowest}%\n`;

      const filename = `Vaccination_Rate_per_Purok_${period.replace(/\s+/g, '_')}.csv`;
      triggerDownload(csvContent, filename);

      console.log(`✓ Exported: ${filename}`);
      alert(`✓ CSV Exported Successfully!\n\nFile: ${filename}\n\n${purokChartData.labels.length} Puroks exported\nAverage vaccination rate: ${average}%`);
    });
  }

  // Export Vaccine Distribution Chart
  const btnDonutExport = document.querySelector('.btn-donut-export');
  if (btnDonutExport) {
    btnDonutExport.addEventListener('click', () => {
      const period = document.getElementById('filter-date-display')?.value || 'October 2026';

      let csvContent = 'Vaccine_Type,Doses_Administered,Percentage_of_Total\n';

      const dosesTotal = vaccineChartData.values.reduce((a, b) => a + b, 0);

      vaccineChartData.labels.forEach((label, index) => {
        const doses = vaccineChartData.values[index];
        const percentage = dosesTotal ? ((doses / dosesTotal) * 100).toFixed(1) : '0.0';
        csvContent += `${label},${doses},${percentage}%\n`;
      });

      csvContent += '\n';
      csvContent += 'SUMMARY\n';
      csvContent += `Total_Doses_Administered,${dosesTotal}\n`;
      csvContent += `Vaccine_Types,${vaccineChartData.labels.length}\n`;
      csvContent += `Period,${period}\n`;

      const filename = `Vaccine_Distribution_${period.replace(/\s+/g, '_')}.csv`;
      triggerDownload(csvContent, filename);

      console.log(`✓ Exported: ${filename}`);
      alert(`✓ CSV Exported Successfully!\n\nFile: ${filename}\n\n${vaccineChartData.labels.length} Vaccine types exported\nTotal doses: ${dosesTotal}`);
    });
  }

  // Start clock
  const analyticsInstances = {};
  let analyticsData = {};

  function analyticsApi() {
    return window.ApiClient || null;
  }

  function buildAnalyticsQuery() {
    const period = document.getElementById('analyticsPeriod')?.value || 'all';
    const purokId = document.getElementById('analyticsPurok')?.value || '';
    const params = new URLSearchParams();
    params.set('period', period);
    if (purokId) params.set('purok_id', purokId);
    if (period === 'custom') {
      params.set('start_date', document.getElementById('analyticsStart')?.value || '');
      params.set('end_date', document.getElementById('analyticsEnd')?.value || '');
    }
    return params.toString();
  }

  function renderAnalyticsChart(canvasId, type, labels, values, options) {
    if (typeof Chart === 'undefined') return;
    const canvas = document.getElementById(canvasId);
    if (!canvas) return;
    if (analyticsInstances[canvasId]) analyticsInstances[canvasId].destroy();
    if (!labels.length || !values.length || values.every(v => Number(v) === 0)) {
      const card = canvas.closest('.chart-card');
      if (card) card.dataset.noData = 'true';
      canvas.style.display = 'none';
      let empty = card ? card.querySelector('.empty-state') : null;
      if (card && !empty) {
        empty = document.createElement('p');
        empty.className = 'empty-state';
        empty.textContent = 'No data available for the selected period.';
        canvas.parentNode.appendChild(empty);
      }
      return;
    }
    canvas.style.display = 'block';
    analyticsInstances[canvasId] = new Chart(canvas, {
      type,
      data: {
        labels,
        datasets: [{
          label: (options && options.label) || 'Count',
          data: values,
          backgroundColor: (options && options.colors) || ['#06b6d4', '#22c55e', '#eab308', '#ef4444', '#3b82f6', '#ec4899', '#f97316'],
          borderColor: (options && options.borderColor) || '#0ea5e9',
          tension: 0.25,
          fill: false,
        }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: type === 'doughnut' } },
        scales: type === 'doughnut' ? {} : { y: { beginAtZero: true } },
      },
    });
  }

  function setNoDataMessage(containerId, message) {
    const container = document.getElementById(containerId);
    if (!container) return;
    container.innerHTML = `<p>${message}</p>`;
  }

  async function refreshAnalytics() {
    const api = analyticsApi();
    if (!api) return;
    const query = buildAnalyticsQuery();
    try {
      const [overview, puroks, immunization, maternal, bp, bites, workload, prescriptive] =
        await Promise.all([
          api.get('/analytics/overview?' + query),
          api.get('/analytics/puroks?' + query),
          api.get('/analytics/immunization?' + query),
          api.get('/analytics/maternal?' + query),
          api.get('/analytics/blood-pressure?' + query),
          api.get('/analytics/animal-bite?' + query),
          api.get('/analytics/bhw-workload?' + query),
          api.get('/analytics/prescriptive?' + query),
        ]);
      analyticsData = { overview, puroks, immunization, maternal, bp, bites, workload, prescriptive };

      const totals = overview.totals || {};
      const kpi = document.getElementById('analyticsKpiRow');
      if (kpi) {
        kpi.innerHTML = [
          ['total patients', totals.patients],
          ['total children', totals.children],
          ['total maternal records', totals.maternal_records],
          ['immunization records', totals.immunization_records],
          ['BP records', totals.bp_records],
          ['animal-bite cases', totals.animal_bite_cases],
          ['referrals', totals.referrals],
          ['overdue records', totals.overdue_records],
        ].map(([label, value]) =>
          `<div class="report-card"><div class="report-card-header"><div><h3>${String(value ?? 0)}</h3><p>${label}</p></div></div></div>`
        ).join('');
      }

      const households = (puroks.puroks || []).reduce((sum, row) => sum + Number(row.households || 0), 0);
      const householdEl = document.getElementById('monthlyHouseholds');
      const childEl = document.getElementById('monthlyChildren');
      const motherEl = document.getElementById('monthlyMothers');
      if (householdEl) householdEl.textContent = `Households: ${households}`;
      if (childEl) childEl.textContent = `Children: ${totals.children || 0}`;
      if (motherEl) motherEl.textContent = `Maternal records: ${totals.maternal_records || 0}`;

      const bhwStats = document.getElementById('bhwReportStats');
      if (bhwStats) {
        const bhwRows = workload.workload || [];
        const active = bhwRows.length;
        const average = active
          ? Math.round(bhwRows.reduce((sum, row) => sum + Number(row.workload_score || 0), 0) / active)
          : 0;
        bhwStats.innerHTML = `<p>Active BHWs: <strong>${active}</strong></p><p>Average workload score: <strong>${average}</strong></p>`;
      }

      document.getElementById('legacyReportsCards')?.setAttribute('hidden', 'hidden');

      const purokLabels = (puroks.puroks || []).map(r => r.name);
      renderAnalyticsChart('purokBarChart', 'bar', purokLabels,
        (puroks.puroks || []).map(r => Number(r.patients)), { label: 'Patients', colors: '#06b6d4' });

      const imm = immunization.status || {};
      renderAnalyticsChart('vaccineDonutChart', 'doughnut',
        ['Completed', 'Due', 'Overdue', 'Scheduled'],
        [Number(imm.completed || 0), Number(imm.due || 0), Number(imm.overdue || 0), Number(imm.scheduled || 0)],
        { label: 'Immunization status' });
      const legend = document.getElementById('immunizationLegend');
      if (legend) {
        const labels = ['Completed', 'Due', 'Overdue', 'Scheduled'];
        legend.innerHTML = labels.map((label, index) => {
          const value = [imm.completed || 0, imm.due || 0, imm.overdue || 0, imm.scheduled || 0][index];
          return `<span>${label} <strong>${value}</strong></span>`;
        }).join('');
      }
      const coverageStats = document.getElementById('vaccinationCoverageStats');
      if (coverageStats) {
        const coverage = immunization.coverage || [];
        coverageStats.innerHTML = coverage.length
          ? coverage.map(row => `<p>${row.purok}: <strong>${row.coverage_pct}%</strong><br><small>${row.completed_children} completed / ${row.eligible_children} eligible children</small></p>`).join('')
          : '<p>No immunization coverage records for the selected period.</p>';
      }

      renderAnalyticsChart('maternalTrendChart', 'line',
        (maternal.activity || []).map(r => r.month),
        (maternal.activity || []).map(r => Number(r.count)));
      const maternalStatus = maternal.status || {};
      renderAnalyticsChart('maternalStatusChart', 'bar',
        ['Completed', 'Due', 'Overdue', 'Scheduled'],
        [maternalStatus.completed || 0, maternalStatus.due || 0, maternalStatus.overdue || 0, maternalStatus.scheduled || 0],
        { label: 'Maternal monitoring records' });

      renderAnalyticsChart('bpTrendChart', 'line',
        (bp.monthly || []).map(r => r.month),
        (bp.monthly || []).map(r => Number(r.count)));
      renderAnalyticsChart('bpPurokChart', 'bar',
        (bp.by_purok || []).map(r => r.name),
        (bp.by_purok || []).map(r => Number(r.count)), { label: 'BP readings' });

      renderAnalyticsChart('biteTrendChart', 'line',
        (bites.monthly || []).map(r => r.month),
        (bites.monthly || []).map(r => Number(r.count)));
      renderAnalyticsChart('referralStatusChart', 'doughnut',
        (bites.referral_status || []).map(r => r.status),
        (bites.referral_status || []).map(r => Number(r.count)), { label: 'Referral status' });

      renderAnalyticsChart('bhwWorkloadChart', 'bar',
        (workload.workload || []).map(r => r.name),
        (workload.workload || []).map(r => Number(r.workload_score)), { label: 'Workload score' });

      const list = document.getElementById('prescriptiveList');
      if (list) {
        const recommendations = prescriptive.recommendations || [];
        list.innerHTML = recommendations.length
          ? recommendations.map(r => `<p><strong>${r.condition}</strong><br>Supporting metric: ${typeof r.metric === 'object' ? JSON.stringify(r.metric) : r.metric}<br>${r.action}</p>`).join('')
          : '<p>No rule-based attention items for the selected filters.</p>';
      }
    } catch (err) {
      document.getElementById('analyticsKpiRow')?.replaceChildren();
      setNoDataMessage('analyticsKpiRow', 'No data available for the selected period.');
    }
  }

  async function initializeAnalyticsFilters() {
    const purokSelect = document.getElementById('analyticsPurok');
    if (purokSelect) {
      try {
        const rows = await (analyticsApi()?.get('/puroks') || []);
        purokSelect.innerHTML = '<option value="">All Puroks</option>' +
          (rows || []).map(p => `<option value="${p.id}">${p.name}</option>`).join('');
      } catch (err) {
        purokSelect.innerHTML = '<option value="">All Puroks</option>';
      }
    }
    const periodSelect = document.getElementById('analyticsPeriod');
    const start = document.getElementById('analyticsStart');
    const end = document.getElementById('analyticsEnd');
    if (periodSelect) {
      periodSelect.addEventListener('change', () => {
        const custom = periodSelect.value === 'custom';
        if (start) start.hidden = !custom;
        if (end) end.hidden = !custom;
        if (!custom) refreshAnalytics();
      });
    }
    if (purokSelect) purokSelect.addEventListener('change', refreshAnalytics);
    if (start) start.addEventListener('change', refreshAnalytics);
    if (end) end.addEventListener('change', refreshAnalytics);
  }

  initializeAnalyticsFilters();
  refreshAnalytics();

  const exportDatabaseReport = document.getElementById('exportDatabaseReport');
  if (exportDatabaseReport) {
    exportDatabaseReport.addEventListener('click', async function () {
      const api = analyticsApi();
      const type = document.getElementById('databaseReportType')?.value || 'patients';
      if (!api) return;
      try {
        const query = buildAnalyticsQuery();
        const report = await api.get('/reports/' + type + '?' + query);
        const columns = report.columns || [];
        const rows = report.rows || [];
        const escapeCsv = value => {
          const text = value === null || typeof value === 'undefined' ? '' : String(value);
          return /[",\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text;
        };
        let csv = columns.join(',') + '\n';
        rows.forEach(row => {
          csv += columns.map(column => escapeCsv(row[column])).join(',') + '\n';
        });
        triggerDownload(csv, (report.title || type).replace(/\s+/g, '_') + '.csv');
      } catch (err) {
        alert(api.errorMessage(err));
      }
    });
  }

  setInterval(updateClock, 1000);
  updateClock();
});