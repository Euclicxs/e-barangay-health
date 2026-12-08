document.addEventListener('DOMContentLoaded', async () => {
  const escapeHtml = window.escapeHtml;
  const embeddedReports = /admin\.html$/i.test(window.location.pathname);
  // Wait for the API-backed dataset (non-fatal on network errors; auth is checked below).
  if (window.AppData && window.AppData.ready && typeof window.AppData.ready.then === 'function') {
    try { await window.AppData.ready; } catch (err) { console.error('Unable to load data from the server:', err); }
  }

  // Validate server session. Redirect ONLY on confirmed 401/unauthorized.
  try {
    const me = await (window.ApiClient ? window.ApiClient.get('/auth/me') : Promise.reject(new Error('API unavailable')));
    if (!me || !me.user) { window.location.href = 'index.html'; return; }
    if (!embeddedReports && me.user.role !== 'bhw') { window.location.href = me.user.role === 'admin' ? 'admin.html' : 'index.html'; return; }
    if (window.AppData && typeof window.AppData.refresh === 'function') { try { await window.AppData.refresh(); } catch (e) { if (e && e.status === 401) { window.location.href='index.html'; return; } console.error(e); } }
  } catch (err) {
    if (err && err.status === 401) { window.location.href = 'index.html'; return; }
    console.error('Unable to verify session:', err);
    window.alert((window.ApiClient && window.ApiClient.errorMessage) ? window.ApiClient.errorMessage(err) : 'Unable to verify session. Please check the server connection.');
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
  const logoutBtn = document.getElementById('logoutButton') || document.querySelector('.btn-logout');
  if (logoutBtn && !embeddedReports) {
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
  const refPendingCount = referralRecords.filter(item => {
    const status = String(item.rec.referralStatus || '').trim();
    return status === '' || status === 'Pending' || status === 'Created';
  }).length;
  const refAcceptedCount = referralRecords.filter(item => {
    const status = String(item.rec.referralStatus || '').trim();
    return status === 'Accepted' || status === 'Received' || status === 'Under Follow-up';
  }).length;
  const refCompletedCount = referralRecords.filter(item => item.rec.referralStatus === 'Completed').length;
  const refRejectedCount = referralRecords.filter(item => item.rec.referralStatus === 'Rejected').length;
  const refUnspecifiedCount = referralRecords.filter(item => !String(item.rec.referralStatus || '').trim()).length;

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
        <p><span class="dot ${totalReferrals ? 'yellow-dot' : 'green-dot'}"></span> Referrals Logged: <strong>${totalReferrals}</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${refPendingCount} pending · ${refAcceptedCount} received${refUnspecifiedCount ? ` · ${refUnspecifiedCount} unspecified` : ''})</span></p>
        <p><span class="dot ${refCompletedCount > 0 ? 'green-dot' : 'yellow-dot'}"></span> Referrals Completed: <strong class="${refCompletedCount > 0 ? 'text-green' : 'text-yellow'}">${refCompletedCount}</strong> <span class="text-cyan" style="font-size:11px; font-weight:400;">(${refRejectedCount} rejected)</span></p>
      `;
      console.log(`Animal bite report: bites=${totalBites}, referrals=${totalReferrals}`);
    }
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
  const quickDateBtns = document.querySelectorAll('.filter-quick-btns .btn-quick-date[data-month-offset]');
  const dateDisplay = document.getElementById('filter-date-display');
  const periodTag = document.getElementById('active-period-tag');

  function dateInputValue(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
  }

  function monthLabel(date, options) {
    return date.toLocaleDateString(undefined, options || { month: 'long', year: 'numeric' });
  }

  function updateAnalyticsPeriodDisplay() {
    const period = document.getElementById('analyticsPeriod')?.value || 'all';
    const start = document.getElementById('analyticsStart')?.value;
    const end = document.getElementById('analyticsEnd')?.value;
    const today = new Date();
    let label = 'All time';

    if (period === 'current_month') {
      label = monthLabel(today);
    } else if (period === 'previous_month') {
      label = monthLabel(new Date(today.getFullYear(), today.getMonth() - 1, 1));
    } else if (period === 'current_quarter') {
      label = `Q${Math.floor(today.getMonth() / 3) + 1} ${today.getFullYear()}`;
    } else if (period === 'current_year') {
      label = String(today.getFullYear());
    } else if (period === 'custom') {
      if (start && end) {
        const startDate = new Date(`${start}T00:00:00`);
        const endDate = new Date(`${end}T00:00:00`);
        label = startDate.getFullYear() === endDate.getFullYear()
          && startDate.getMonth() === endDate.getMonth()
          ? monthLabel(startDate)
          : `${monthLabel(startDate, { month: 'short', day: 'numeric', year: 'numeric' })} – ${monthLabel(endDate, { month: 'short', day: 'numeric', year: 'numeric' })}`;
      } else {
        label = 'Custom range';
      }
    }

    if (dateDisplay) dateDisplay.value = label;
    if (periodTag) periodTag.textContent = `${label} Health Report`;
  }

  quickDateBtns.forEach(btn => {
    const offset = Number(btn.getAttribute('data-month-offset'));
    if (!Number.isInteger(offset)) return;
    const today = new Date();
    const monthStart = new Date(today.getFullYear(), today.getMonth() + offset, 1);
    const monthEnd = new Date(today.getFullYear(), today.getMonth() + offset + 1, 0);
    btn.textContent = monthLabel(monthStart, { month: 'short', year: 'numeric' });

    btn.addEventListener('click', function() {
      quickDateBtns.forEach(b => b.classList.remove('active'));
      this.classList.add('active');

      const periodSelect = document.getElementById('analyticsPeriod');
      const start = document.getElementById('analyticsStart');
      const end = document.getElementById('analyticsEnd');
      if (periodSelect) periodSelect.value = 'custom';
      if (start) {
        start.hidden = false;
        start.value = dateInputValue(monthStart);
      }
      if (end) {
        end.hidden = false;
        end.value = dateInputValue(monthEnd);
      }
      updateAnalyticsPeriodDisplay();
      refreshAnalytics();
    });
  });
  updateAnalyticsPeriodDisplay();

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
  // Export registered-patient counts from the active analytics response.
  const btnChartExport = document.querySelector('.btn-chart-export');
  if (btnChartExport) {
    btnChartExport.addEventListener('click', () => {
      const rows = analyticsData.puroks && analyticsData.puroks.puroks;
      if (!rows) {
        window.alert('Purok analytics are not available. Load the report data before exporting.');
        return;
      }

      const csvContent = 'Purok,Registered_Patients\n' + rows
        .map(row => `${csvField(row.name)},${Number(row.patients) || 0}`)
        .join('\n');
      const period = document.getElementById('analyticsPeriod')?.value || 'all';
      const filename = `Registered_Patients_by_Purok_${period}.csv`;
      triggerDownload(csvContent + '\n', filename);
    });
  }

  // Export current immunization status counts.
  const btnDonutExport = document.querySelector('.btn-donut-export');
  if (btnDonutExport) {
    btnDonutExport.addEventListener('click', () => {
      const status = analyticsData.immunization && analyticsData.immunization.status;
      if (!status) {
        window.alert('Immunization analytics are not available. Load the report data before exporting.');
        return;
      }

      const csvContent = 'Status,Count\n' + [
        ['Completed', status.completed],
        ['Due', status.due],
        ['Overdue', status.overdue],
        ['Scheduled', status.scheduled],
      ].map(([label, count]) => `${label},${Number(count) || 0}`).join('\n');
      const period = document.getElementById('analyticsPeriod')?.value || 'all';
      const filename = `Immunization_Status_${period}.csv`;
      triggerDownload(csvContent + '\n', filename);
    });
  }

  // Start clock
  const analyticsInstances = {};
  let analyticsData = {};

  function analyticsApi() {
    return window.ApiClient || null;
  }

  // Standalone Reports is always visible. In the admin shell the Reports
  // section (and the Report & Exports tab) starts hidden, so charts must not
  // be created until the canvases have a real layout size.
  function reportsModuleVisible() {
    const section = document.getElementById('data-analytics-section');
    if (!section) return true;
    if (!section.classList.contains('active')) return false;
    const panel = section.querySelector('[data-reports-panel="reports"]');
    return !panel || !panel.hidden;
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
    if (analyticsInstances[canvasId]) {
      analyticsInstances[canvasId].destroy();
      delete analyticsInstances[canvasId];
    }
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
    const card = canvas.closest('.chart-card');
    if (card) {
      delete card.dataset.noData;
      card.querySelector('.empty-state')?.remove();
    }
    canvas.style.display = 'block';
    const horizontal = !!(options && options.horizontal);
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
          borderRadius: type === 'bar' ? 4 : 0,
        }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        indexAxis: horizontal ? 'y' : 'x',
        plugins: {
          legend: { display: type === 'doughnut' },
          tooltip: options && typeof options.tooltipLabel === 'function'
            ? {
              enabled: true,
              callbacks: {
                label: (context) => options.tooltipLabel(context.dataIndex),
              },
            }
            : { enabled: true },
        },
        onClick: (event, elements) => {
          if (!elements.length || !options || typeof options.onElementClick !== 'function') return;
          options.onElementClick(elements[0].index, event);
        },
        onHover: (event, elements) => {
          const target = event && event.native ? event.native.target : null;
          if (!target || !target.style) return;
          target.style.cursor = elements.length && options && typeof options.onElementClick === 'function'
            ? 'pointer'
            : 'default';
        },
        scales: type === 'doughnut'
          ? {}
          : (horizontal
            ? { x: { beginAtZero: true, ticks: { precision: 0 } }, y: { grid: { display: false } } }
            : { y: { beginAtZero: true, ticks: { precision: 0 } } }),
      },
    });
  }

  // ========== DRILL-DOWN MODAL (database records behind a chart) ==========
  let drilldownModal = null;

  function ensureDrilldownModal() {
    if (drilldownModal) return drilldownModal;

    drilldownModal = document.createElement('div');
    drilldownModal.id = 'analyticsDrilldownModal';
    drilldownModal.className = 'modal';
    drilldownModal.innerHTML = `
      <div class="modal-content analytics-drilldown-content">
        <div class="modal-header">
          <div class="modal-title-box">
            <div class="modal-icon"><i class="fa-solid fa-magnifying-glass-chart"></i></div>
            <div>
              <h2 id="analyticsDrilldownTitle">Details</h2>
              <p id="analyticsDrilldownSubtitle">Database records behind this chart</p>
            </div>
          </div>
          <button type="button" class="btn-close-modal" data-drilldown-close aria-label="Close details">&times;</button>
        </div>
        <div class="modal-body">
          <div id="analyticsDrilldownSummary" class="drilldown-summary"></div>
          <div id="analyticsDrilldownTable" class="drilldown-table-wrap"></div>
        </div>
      </div>
    `;
    document.body.appendChild(drilldownModal);

    drilldownModal.addEventListener('click', (event) => {
      if (event.target === drilldownModal || event.target.closest('[data-drilldown-close]')) {
        closeDrilldownModal();
      }
    });

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && drilldownModal && drilldownModal.style.display === 'flex') {
        closeDrilldownModal();
      }
    });

    return drilldownModal;
  }

  function closeDrilldownModal() {
    if (drilldownModal) drilldownModal.style.display = 'none';
  }

  function drilldownColumnLabel(column) {
    return String(column || '')
      .replace(/_/g, ' ')
      .replace(/\b\w/g, (letter) => letter.toUpperCase());
  }

  function renderDrilldown(result) {
    const modal = ensureDrilldownModal();
    const title = document.getElementById('analyticsDrilldownTitle');
    const subtitle = document.getElementById('analyticsDrilldownSubtitle');
    const summary = document.getElementById('analyticsDrilldownSummary');
    const tableWrap = document.getElementById('analyticsDrilldownTable');

    if (title) title.textContent = result.title || 'Details';
    if (subtitle) {
      const period = document.getElementById('filter-date-display')?.value || 'All time';
      subtitle.textContent = `Database records for ${period}. Click outside or press Escape to close.`;
    }

    if (summary) {
      const items = Array.isArray(result.summary) ? result.summary : [];
      summary.innerHTML = items.map((item) =>
        `<span><strong>${escapeHtml(item.value ?? 0)}</strong> ${escapeHtml(item.label || '')}</span>`
      ).join('');
    }

    const columns = Array.isArray(result.columns) ? result.columns : [];
    const rows = Array.isArray(result.rows) ? result.rows : [];

    if (tableWrap) {
      if (!columns.length || !rows.length) {
        tableWrap.innerHTML = '<p class="empty-state">No matching records for this selection.</p>';
      } else {
        tableWrap.innerHTML = `
          <table class="data-table drilldown-table">
            <thead><tr>${columns.map((column) => `<th>${escapeHtml(drilldownColumnLabel(column))}</th>`).join('')}</tr></thead>
            <tbody>
              ${rows.map((row) => `<tr>${columns.map((column) => {
                const value = row && row[column] !== null && typeof row[column] !== 'undefined' ? row[column] : '';
                return `<td>${escapeHtml(value)}</td>`;
              }).join('')}</tr>`).join('')}
            </tbody>
          </table>
        `;
      }
    }

    modal.style.display = 'flex';
  }

  async function openAnalyticsDrilldown(dimension, key, month) {
    const api = analyticsApi();
    if (!api) return;

    const params = new URLSearchParams(buildAnalyticsQuery());
    params.set('dimension', dimension);
    if (key !== null && typeof key !== 'undefined' && key !== '') params.set('key', String(key));
    if (month) params.set('month', String(month));

    const modal = ensureDrilldownModal();
    const title = document.getElementById('analyticsDrilldownTitle');
    const tableWrap = document.getElementById('analyticsDrilldownTable');
    if (title) title.textContent = 'Loading details...';
    if (tableWrap) tableWrap.innerHTML = '<p class="empty-state">Loading records...</p>';
    modal.style.display = 'flex';

    try {
      const result = await api.get('/analytics/drilldown?' + params.toString());
      renderDrilldown(result || {});
    } catch (err) {
      if (tableWrap) {
        tableWrap.innerHTML = `<p class="empty-state">${escapeHtml(api.errorMessage ? api.errorMessage(err) : 'Unable to load details.')}</p>`;
      }
    }
  }

  function setNoDataMessage(containerId, message) {
    const container = document.getElementById(containerId);
    if (!container) return;
    const notice = document.createElement('p');
    notice.textContent = message;
    container.replaceChildren(notice);
  }

  function clearAnalyticsCharts() {
    Object.keys(analyticsInstances).forEach(canvasId => {
      analyticsInstances[canvasId].destroy();
      delete analyticsInstances[canvasId];
    });
    document.querySelectorAll('.chart-card canvas').forEach(canvas => {
      canvas.style.display = 'none';
    });
    document.querySelectorAll('.chart-card .empty-state').forEach(message => message.remove());
    document.querySelectorAll('.chart-card').forEach(card => delete card.dataset.noData);
  }

  async function refreshAnalytics() {
    if (!reportsModuleVisible()) return;
    analyticsData = {};
    const api = analyticsApi();
    if (!api) {
      clearAnalyticsCharts();
      setNoDataMessage('analyticsKpiRow', 'Unable to load analytics: the API client is unavailable.');
      return;
    }
    if (document.getElementById('analyticsPeriod')?.value === 'custom'
      && (!document.getElementById('analyticsStart')?.value || !document.getElementById('analyticsEnd')?.value)) {
      clearAnalyticsCharts();
      setNoDataMessage('analyticsKpiRow', 'Choose both a start and end date to view analytics.');
      return;
    }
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
          ['current overdue records (all dates)', totals.overdue_records],
        ].map(([label, value]) =>
          `<div class="report-card"><div class="report-card-header"><div><h3>${escapeHtml(value ?? 0)}</h3><p>${escapeHtml(label)}</p></div></div></div>`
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
        bhwStats.innerHTML = `<p>Active BHWs: <strong>${escapeHtml(active)}</strong></p><p>Current average workload score: <strong>${escapeHtml(average)}</strong></p>`;
      }

      const purokRows = puroks.puroks || [];
      const purokLabels = purokRows.map(r => r.name);
      renderAnalyticsChart(document.getElementById('reportsPurokBarChart') ? 'reportsPurokBarChart' : 'purokBarChart', 'bar', purokLabels,
        purokRows.map(r => Number(r.patients)), {
          label: 'Patients',
          colors: '#06b6d4',
          onElementClick: (index) => {
            const row = purokRows[index];
            if (row) openAnalyticsDrilldown('purok_patients', row.id);
          },
        });

      const imm = immunization.status || {};
      const immunizationStatusLabels = ['Completed', 'Due', 'Overdue', 'Scheduled'];
      const immunizationStatusKeys = ['completed', 'due', 'overdue', 'scheduled'];
      const immunizationStatusValues = [
        Number(imm.completed || 0),
        Number(imm.due || 0),
        Number(imm.overdue || 0),
        Number(imm.scheduled || 0),
      ];
      renderAnalyticsChart('vaccineDonutChart', 'doughnut',
        immunizationStatusLabels,
        immunizationStatusValues,
        {
          label: 'Immunization status',
          onElementClick: (index) => openAnalyticsDrilldown('immunization_status', immunizationStatusKeys[index]),
        });
      const legend = document.getElementById('immunizationLegend');
      if (legend) {
        legend.innerHTML = immunizationStatusLabels.map((label, index) => {
          const value = immunizationStatusValues[index];
          return `<span>${escapeHtml(label)} <strong>${escapeHtml(value)}</strong></span>`;
        }).join('');
      }
      const coverageStats = document.getElementById('vaccinationCoverageStats');
      const coverageRows = (immunization.coverage || []).slice().sort((a, b) => {
        const difference = Number(b.fully_coverage_pct || 0) - Number(a.fully_coverage_pct || 0);
        return difference !== 0 ? difference : String(a.purok || '').localeCompare(String(b.purok || ''));
      });
      if (coverageStats) {
        coverageStats.innerHTML = coverageRows.length
          ? coverageRows.map(row => `<p class="coverage-drilldown-row" data-drilldown-purok="${escapeHtml(row.purok_id)}" title="View the children behind ${escapeHtml(row.purok)} coverage"><span class="coverage-drilldown-link">${escapeHtml(row.purok)}</span>: <strong>${escapeHtml(row.coverage_pct)}%</strong><br><small>${escapeHtml(row.completed_children)} / ${escapeHtml(row.eligible_children)} with at least one administered record · ${escapeHtml(row.fully_covered_children)} fully vaccinated (${escapeHtml(row.fully_coverage_pct)}%)</small></p>`).join('')
          : '<p>No immunization records for the selected period.</p>';
      }
      renderAnalyticsChart('vaccinationCoverageChart', 'bar',
        coverageRows.map(row => row.purok),
        coverageRows.map(row => Number(row.fully_coverage_pct || 0)),
        {
          label: 'Fully vaccinated (%)',
          colors: '#22c55e',
          horizontal: true,
          tooltipLabel: (index) => {
            const row = coverageRows[index] || {};
            return `${row.fully_covered_children || 0} of ${row.eligible_children || 0} children fully vaccinated (${row.fully_coverage_pct || 0}%)`;
          },
          onElementClick: (index) => {
            const row = coverageRows[index];
            if (row) openAnalyticsDrilldown('immunization_coverage', row.purok_id);
          },
        });

      const maternalActivity = maternal.activity || [];
      renderAnalyticsChart('maternalTrendChart', 'line',
        maternalActivity.map(r => r.month),
        maternalActivity.map(r => Number(r.count)), {
          onElementClick: (index) => {
            const row = maternalActivity[index];
            if (row) openAnalyticsDrilldown('maternal_activity', null, row.month);
          },
        });
      const maternalStatus = maternal.status || {};
      const maternalStatusLabels = ['Completed', 'Due', 'Overdue', 'Scheduled'];
      const maternalStatusKeys = ['completed', 'due', 'overdue', 'scheduled'];
      renderAnalyticsChart('maternalStatusChart', 'bar',
        maternalStatusLabels,
        [maternalStatus.completed || 0, maternalStatus.due || 0, maternalStatus.overdue || 0, maternalStatus.scheduled || 0],
        {
          label: 'Maternal monitoring records',
          onElementClick: (index) => openAnalyticsDrilldown('maternal_status', maternalStatusKeys[index]),
        });

      const bpMonthly = bp.monthly || [];
      renderAnalyticsChart('bpTrendChart', 'line',
        bpMonthly.map(r => r.month),
        bpMonthly.map(r => Number(r.count)), {
          onElementClick: (index) => {
            const row = bpMonthly[index];
            if (row) openAnalyticsDrilldown('bp_monthly', null, row.month);
          },
        });
      const bpPurokRows = bp.by_purok || [];
      renderAnalyticsChart('bpPurokChart', 'bar',
        bpPurokRows.map(r => r.name),
        bpPurokRows.map(r => Number(r.count)), {
          label: 'BP readings',
          onElementClick: (index) => {
            const row = bpPurokRows[index];
            if (row) openAnalyticsDrilldown('bp_purok', row.purok_id);
          },
        });

      const biteMonthly = bites.monthly || [];
      renderAnalyticsChart('biteTrendChart', 'line',
        biteMonthly.map(r => r.month),
        biteMonthly.map(r => Number(r.count)), {
          onElementClick: (index) => {
            const row = biteMonthly[index];
            if (row) openAnalyticsDrilldown('bite_monthly', null, row.month);
          },
        });
      const referralStatusRows = bites.referral_status || [];
      renderAnalyticsChart('referralStatusChart', 'doughnut',
        referralStatusRows.map(r => r.status),
        referralStatusRows.map(r => Number(r.count)), {
          label: 'Referral status',
          onElementClick: (index) => {
            const row = referralStatusRows[index];
            if (row) openAnalyticsDrilldown('referral_status', row.status);
          },
        });

      const workloadRows = workload.workload || [];
      renderAnalyticsChart('bhwWorkloadChart', 'bar',
        workloadRows.map(r => r.name),
        workloadRows.map(r => Number(r.workload_score)), {
          label: 'Workload score',
          onElementClick: (index) => {
            const row = workloadRows[index];
            if (row) openAnalyticsDrilldown('bhw_workload', row.id);
          },
        });

      const list = document.getElementById('prescriptiveList');
      if (list) {
        const recommendations = prescriptive.recommendations || [];
        list.innerHTML = recommendations.length
          ? recommendations.map(r => `<p><strong>${escapeHtml(r.condition)}</strong><br>Supporting metric: ${escapeHtml(typeof r.metric === 'object' ? JSON.stringify(r.metric) : r.metric)}<br>${escapeHtml(r.action)}</p>`).join('')
          : '<p>No rule-based attention items for the selected filters.</p>';
      }
    } catch (err) {
      clearAnalyticsCharts();
      const message = api.errorMessage ? api.errorMessage(err) : 'The analytics request failed.';
      setNoDataMessage('analyticsKpiRow', `Unable to load analytics: ${message}`);
    }
  }

  async function initializeAnalyticsFilters() {
    const purokSelect = document.getElementById('analyticsPurok');
    if (purokSelect) {
      try {
        const rows = await (analyticsApi()?.get('/puroks') || []);
        purokSelect.innerHTML = '<option value="">All Puroks</option>' +
          (rows || []).map(p => `<option value="${escapeHtml(p.id)}">${escapeHtml(p.name)}</option>`).join('');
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
        quickDateBtns.forEach(btn => btn.classList.remove('active'));
        updateAnalyticsPeriodDisplay();
        refreshAnalytics();
      });
    }
    if (purokSelect) purokSelect.addEventListener('change', refreshAnalytics);
    if (start) start.addEventListener('change', () => {
      updateAnalyticsPeriodDisplay();
      refreshAnalytics();
    });
    if (end) end.addEventListener('change', () => {
      updateAnalyticsPeriodDisplay();
      refreshAnalytics();
    });
  }

  document.getElementById('vaccinationCoverageStats')?.addEventListener('click', (event) => {
    const row = event.target && event.target.closest ? event.target.closest('[data-drilldown-purok]') : null;
    if (row) {
      openAnalyticsDrilldown('immunization_coverage', row.getAttribute('data-drilldown-purok'));
    }
  });

  // The admin shell dispatches this after the Reports section or the
  // Report & Exports tab becomes visible again.
  document.addEventListener('reports:refresh', () => {
    refreshAnalytics();
  });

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