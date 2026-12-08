document.addEventListener('DOMContentLoaded', async () => {
  'use strict';

  const api = window.LaravelApiClient;
  const notice = document.getElementById('vaccineNotice');
  const today = new Date();
  today.setMinutes(today.getMinutes() - today.getTimezoneOffset());
  const todayValue = today.toISOString().slice(0, 10);
  const state = { report: null, items: [], rules: [], lots: [], user: null, childTimer: null };
  const $ = (id) => document.getElementById(id);
  const embedded = /admin\.html$/i.test(window.location.pathname);

  function escapeHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function setNotice(message, kind) {
    notice.textContent = message || '';
    notice.dataset.kind = kind || 'info';
    notice.hidden = !message;
  }

  function apiError(error) {
    return api && typeof api.errorMessage === 'function'
      ? api.errorMessage(error)
      : (error && error.message) || 'The request could not be completed.';
  }

  function query(path, params) {
    const search = new URLSearchParams();
    Object.entries(params || {}).forEach(([key, value]) => {
      if (value !== '' && value !== null && value !== undefined) search.set(key, value);
    });
    const suffix = search.toString();
    return api.get(path + (suffix ? `?${suffix}` : ''));
  }

  function number(value) {
    return Number(value || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
  }

  function currentMonth() {
    return todayValue.slice(0, 7);
  }

  function reportRow(row) {
    const scheduleLabel = row.schedule_configured ? 'Configured' : 'Not configured';
    const stockState = row.low_stock ? '<span class="service-status" data-status="inactive">Low stock</span>' : '';
    return `<tr>
      <td><strong>${escapeHtml(row.vaccine_name)}</strong><br><span class="service-muted">${escapeHtml(row.vaccine_code)} · ${scheduleLabel}${stockState ? ` · ${stockState}` : ''}</span>
        ${row.untracked_administered_doses ? `<br><span class="service-muted">${number(row.untracked_administered_doses)} historical dose(s) have no inventory movement</span>` : ''}
      </td>
      <td>${number(row.eligible_children)}</td><td>${number(row.scheduled_children)}</td><td>${number(row.vaccinated_children)}</td><td>${number(row.remaining_children)}</td>
      <td>${number(row.doses_received)} <span class="service-muted">(${number(row.vials_received)} vials)</span></td>
      <td>${number(row.doses_administered)}</td><td>${number(row.doses_wasted)} / ${number(row.doses_expired)}</td><td>${number(row.usable_doses_now)}</td>
      <td>${number(row.projected_additional_doses)}</td><td>${row.estimated_vials_to_order == null ? '—' : number(row.estimated_vials_to_order)}</td>
    </tr>`;
  }

  function renderReport(report) {
    state.report = report;
    $('dataLimitNotice').textContent = `${report.unit_notice} Eligibility is based only on configured system schedule rules. Historical administered records without an inventory movement remain visible and are not deducted from stock.`;
    $('stockAsOf').textContent = `Stock as of ${report.stock_as_of}; monitoring period ${report.period_start} to ${report.period_end}.`;
    const rows = report.vaccines || [];
    $('vaccineReportRows').innerHTML = rows.length
      ? rows.map(reportRow).join('')
      : '<tr><td class="service-empty" colspan="11">No vaccine products or immunization records were found for this Purok scope.</td></tr>';

    const totals = rows.reduce((result, row) => {
      result.products += row.configured ? 1 : 0;
      result.received += Number(row.doses_received || 0);
      result.administered += Number(row.doses_administered || 0);
      result.usable += Number(row.usable_doses_now || 0);
      return result;
    }, { products: 0, received: 0, administered: 0, usable: 0 });
    $('vaccineKpis').innerHTML = [
      ['Vaccine products', totals.products],
      ['Doses received this month', number(totals.received)],
      ['Doses administered this month', number(totals.administered)],
      ['Usable doses in active lots', number(totals.usable)],
    ].map(([label, value]) => `<div class="vaccine-kpi"><span>${label}</span><strong>${value}</strong></div>`).join('');

    const alerts = report.low_stock_alerts || [];
    $('lowStockAlerts').innerHTML = alerts.length
      ? alerts.map((alert) => `<div class="vaccine-alert"><strong>${escapeHtml(alert.vaccine_name)}</strong><span>${number(alert.usable_doses_now)} usable doses · reorder estimate ${number(alert.projected_additional_doses)} doses</span></div>`).join('')
      : '<p class="service-muted">No configured vaccine is below its stock threshold or projected requirement.</p>';
  }

  function activeItems() {
    return state.items.filter((item) => item.status === 'active');
  }

  function fillItemSelect(select, selectedValue) {
    const available = activeItems();
    const currentValue = selectedValue === undefined ? select.value : selectedValue;
    select.innerHTML = '<option value="">Select vaccine</option>' + available.map((item) =>
      `<option value="${item.id}" ${String(item.id) === String(currentValue || '') ? 'selected' : ''}>${escapeHtml(item.name)} (${escapeHtml(item.item_code)})</option>`
    ).join('');
  }

  function renderItems() {
    const active = activeItems();
    ['adminItemId', 'scheduleItemId', 'receiptItemId'].forEach((id) => fillItemSelect($(id)));
    $('vaccineItemsRows').innerHTML = state.items.length
      ? state.items.map((item) => {
        const activeRules = state.rules.filter((rule) => Number(rule.inventory_item_id) === Number(item.id) && rule.status === 'active').length;
        const actions = item.status === 'active'
          ? `<button class="service-small" type="button" data-edit-item="${item.id}">Edit</button>
             <button class="service-small danger" type="button" data-item-status="${item.id}" data-next-status="inactive">Deactivate</button>`
          : `<button class="service-small" type="button" data-item-status="${item.id}" data-next-status="active">Activate</button>`;
        return `<tr>
          <td><strong>${escapeHtml(item.name)}</strong><br><span class="service-muted">${escapeHtml(item.item_code)}</span></td>
          <td>${number(item.units_per_package)}</td>
          <td>${number(item.low_stock_threshold_units)} / ${number(item.safety_stock_units)} doses</td>
          <td>${activeRules}</td>
          <td><span class="service-status" data-status="${escapeHtml(item.status)}">${escapeHtml(item.status)}</span></td>
          <td class="row-actions">${actions}</td>
        </tr>`;
      }).join('')
      : '<tr><td class="service-empty" colspan="6">No vaccine products configured yet.</td></tr>';

    const adminDoseItem = active.find((item) => Number(item.id) === Number($('adminItemId').value));
    const doseRules = state.rules
      .filter((rule) => Number(rule.inventory_item_id) === Number(adminDoseItem && adminDoseItem.id) && rule.status === 'active')
      .map((rule) => Number(rule.dose_number));
    const doseNumbers = Array.from(new Set(doseRules)).sort((a, b) => a - b);
    const doseSelect = $('adminDose');
    const previousDose = doseSelect.value;
    doseSelect.innerHTML = (doseNumbers.length ? doseNumbers : [1])
      .map((dose) => `<option value="${dose}" ${String(dose) === previousDose ? 'selected' : ''}>Dose ${dose}</option>`).join('');
    if (!doseNumbers.length) doseSelect.title = 'No schedule rules configured; confirm the dose number before recording.';
    else doseSelect.removeAttribute('title');
    renderLots();
  }

  function renderRules() {
    $('scheduleRows').innerHTML = state.rules.length
      ? state.rules.map((rule) => `<tr>
        <td><strong>${escapeHtml(rule.vaccine_name)}</strong><br><span class="service-muted">${escapeHtml(rule.item_code)} · dose ${number(rule.dose_number)}</span></td>
        <td>${number(rule.minimum_age_days)} / ${number(rule.target_age_days)} days</td>
        <td>${rule.interval_after_previous_days ? `${number(rule.interval_after_previous_days)} days` : '—'}</td>
        <td>${escapeHtml(rule.effective_from)} – ${escapeHtml(rule.effective_to || 'open')}</td>
        <td><span class="service-status" data-status="${escapeHtml(rule.status)}">${escapeHtml(rule.status)}</span></td>
        <td>${rule.status === 'active' ? `<button class="service-small danger" type="button" data-deactivate-rule="${rule.id}">Deactivate</button>` : ''}</td>
      </tr>`).join('')
      : '<tr><td class="service-empty" colspan="6">No system schedule rules configured.</td></tr>';
  }

  function renderLots() {
    const dateNow = todayValue;
    const selectedItemId = $('adminItemId').value;
    const availableForAdmin = state.lots.filter((lot) =>
      Number(lot.item_id) === Number(selectedItemId)
      && lot.status === 'active'
      && Number(lot.on_hand_units) > 0
      && (!lot.expiry_date || lot.expiry_date >= dateNow)
    );
    $('adminLotId').innerHTML = '<option value="">Select usable lot</option>' + availableForAdmin.map((lot) =>
      `<option value="${lot.id}">${escapeHtml(lot.vaccine_name)} · ${escapeHtml(lot.batch_code)} · ${number(lot.on_hand_units)} doses${lot.expiry_date ? ` · exp ${escapeHtml(lot.expiry_date)}` : ''}</option>`
    ).join('');
    $('movementLotId').innerHTML = '<option value="">Select active lot</option>' + state.lots.map((lot) =>
      `<option value="${lot.id}">${escapeHtml(lot.vaccine_name)} · ${escapeHtml(lot.batch_code)} · ${number(lot.on_hand_units)} doses${lot.expiry_date ? ` · exp ${escapeHtml(lot.expiry_date)}` : ''}</option>`
    ).join('');
  }

  async function loadReferenceData() {
    const [items, rules, lots] = await Promise.all([
      query('/vaccine-inventory/items'),
      query('/vaccine-inventory/schedule-rules'),
      query('/vaccine-inventory/lots'),
    ]);
    state.items = items || [];
    state.rules = rules || [];
    state.lots = lots || [];
    renderItems();
    renderRules();
    const activeItemsList = activeItems();
    if (activeItemsList.length) {
      if (!$('adminItemId').value) $('adminItemId').value = String(activeItemsList[0].id);
      if (!$('receiptItemId').value) $('receiptItemId').value = String(activeItemsList[0].id);
      if (!$('scheduleItemId').value) $('scheduleItemId').value = String(activeItemsList[0].id);
      const selectedReceiptItem = activeItemsList.find((item) => String(item.id) === $('receiptItemId').value);
      if (selectedReceiptItem && !$('receiptDosesPerVial').value) $('receiptDosesPerVial').value = String(selectedReceiptItem.units_per_package);
    }
    renderItems();
  }

  async function loadReport() {
    const month = $('reportMonth').value || currentMonth();
    const report = await query('/vaccine-inventory', { month });
    renderReport(report);
  }

  async function searchChildren() {
    const search = $('childSearch').value.trim();
    const response = await query('/children', { q: search, per_page: 25, page: 1 });
    const select = $('childId');
    const rows = response || [];
    select.innerHTML = '<option value="">Select child</option>' + rows.map((child) =>
      `<option value="${child.id}">${escapeHtml(child.full_name)} · ${escapeHtml(child.patient_code || 'No patient code')} · ${escapeHtml(child.purok_name || '')}</option>`
    ).join('');
    if (!rows.length) select.innerHTML = '<option value="">No matching children</option>';
  }

  function setLocalUser(data) {
    const user = data && (data.user || data);
    state.user = user || {};
    const role = String(user && user.role || '').toLowerCase();
    const admin = role === 'admin';
    const displayName = user && ((user.first_name ? (user.first_name + ' ' + (user.last_name || '')).trim() : '') || user.full_name || user.fullName || user.username) || 'Health Worker';
    if (!embedded) {
      $('userNameDisplay').textContent = displayName;
      $('userRoleDisplay').textContent = admin ? 'Admin Access' : 'BHW Access';
      $('userAvatar').textContent = (displayName || 'H').slice(0, 1).toUpperCase();
    }
    const adminToolsEl = $('adminTools'); if (adminToolsEl) adminToolsEl.hidden = !admin;
    document.querySelectorAll('[data-role="admin"]').forEach((el) => { el.style.display = admin ? '' : 'none'; });
  }

  function resetItemForm() {
    $('itemForm').reset();
    $('itemId').value = '';
    $('itemCode').disabled = false;
    $('saveItem').textContent = 'Add vaccine';
    $('cancelItemEdit').hidden = true;
    $('lowStockThreshold').value = '0';
    $('safetyStock').value = '0';
    $('wastageAllowance').value = '0';
  }

  $('reportMonth').value = currentMonth();
  ['receivedDate', 'movementDate', 'administeredDate', 'effectiveFrom'].forEach((id) => { $(id).value = todayValue; });

  // Clock in the top header (same as every other dashboard page).
  function updateClock() {
    const timeEl = $('clock-time');
    const dateEl = $('clock-date');
    if (!timeEl || !dateEl) return;
    const now = new Date();
    timeEl.textContent = now.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    dateEl.textContent = now.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
  }
  if (!embedded) { updateClock(); window.setInterval(updateClock, 1000); }

  try {
    if (!api) throw new Error('The Laravel API client is unavailable.');
    if (window.AppData && typeof window.AppData.ready === 'function') { try { await window.AppData.ready; } catch (e) { console.error(e); } }
    const auth = await query('/auth/me');
    if (!auth || !auth.user) { window.location.href = 'index.html'; return; }
    if (!['admin', 'bhw'].includes(auth.user.role)) { window.location.href = 'index.html'; return; }
    if (typeof api.setCsrfToken === 'function') api.setCsrfToken(auth.csrf);
    setLocalUser(auth);
    if (!embedded && typeof window.applyRoleSidebar === 'function') window.applyRoleSidebar(auth.user.role);
    const logoutBtn = $('logoutButton') || document.querySelector('.btn-logout');
    if (logoutBtn && !embedded) {
      logoutBtn.addEventListener('click', async () => {
        if (!window.confirm('Are you sure you want to log out?')) return;
        try {
          if (window.AppData && typeof window.AppData.clearSession === 'function') { await window.AppData.clearSession(); }
          else { await api.post('/auth/logout', {}); }
        } catch (e) { console.error(e); }
        window.location.href = 'index.html';
      });
    }
    await Promise.all([loadReport(), loadReferenceData(), searchChildren()]);
  } catch (error) {
    if (error && error.status === 401) { window.location.href = 'index.html'; return; }
    console.error(error);
    setNotice(apiError(error) + ' Check that the server is running, then refresh.', 'error');
  }

  $('refreshReport').addEventListener('click', async () => {
    try { await loadReport(); setNotice('Monthly vaccine report refreshed.', 'success'); }
    catch (error) { setNotice(apiError(error), 'error'); }
  });
  $('reportMonth').addEventListener('change', async () => {
    try { await loadReport(); }
    catch (error) { setNotice(apiError(error), 'error'); }
  });
  $('downloadReport').addEventListener('click', async () => {
    try {
      const month = $('reportMonth').value || currentMonth();
      const response = await fetch(`${api.baseUrl}/vaccine-inventory/report.csv?month=${encodeURIComponent(month)}`, {
        credentials: 'include',
        headers: { Accept: 'text/csv' },
      });
      if (!response.ok) {
        let payload = {};
        try { payload = await response.json(); } catch (_) { payload = {}; }
        throw new Error(payload.error && payload.error.message || `Report download failed (HTTP ${response.status}).`);
      }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `vaccine-report-${month}.csv`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      URL.revokeObjectURL(url);
      setNotice('Monthly CSV report downloaded.', 'success');
    } catch (error) { setNotice(apiError(error), 'error'); }
  });

  $('childSearch').addEventListener('input', () => {
    clearTimeout(state.childTimer);
    state.childTimer = setTimeout(() => searchChildren().catch((error) => setNotice(apiError(error), 'error')), 300);
  });
  $('adminItemId').addEventListener('change', renderItems);
  $('receiptItemId').addEventListener('change', () => {
    const item = state.items.find((row) => String(row.id) === $('receiptItemId').value);
    if (item) $('receiptDosesPerVial').value = String(item.units_per_package);
  });

  $('administrationForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    const selectedLot = state.lots.find((lot) => String(lot.id) === $('adminLotId').value);
    if (!selectedLot) { setNotice('Select a usable vaccine lot.', 'error'); return; }
    try {
      await api.post('/vaccine-inventory/administrations', {
        child_id: Number($('childId').value),
        item_id: Number($('adminItemId').value),
        inventory_lot_id: Number($('adminLotId').value),
        dose: Number($('adminDose').value),
        scheduled_date: $('adminScheduledDate').value || null,
        administered_date: $('administeredDate').value,
        notes: $('adminNotes').value.trim() || null,
      });
      setNotice('The administered dose and matching stock movement were saved.', 'success');
      $('adminNotes').value = '';
      await Promise.all([loadReport(), loadReferenceData()]);
    } catch (error) { setNotice(apiError(error), 'error'); }
  });

  $('itemForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = $('itemId').value;
    const payload = {
      name: $('itemName').value.trim(),
      doses_per_vial: Number($('dosesPerVial').value),
      low_stock_threshold_doses: Number($('lowStockThreshold').value),
      safety_stock_doses: Number($('safetyStock').value),
      wastage_allowance_pct: Number($('wastageAllowance').value),
    };
    if (!id) payload.item_code = $('itemCode').value.trim();
    try {
      if (id) await api.put(`/vaccine-inventory/items/${id}`, payload);
      else await api.post('/vaccine-inventory/items', payload);
      setNotice(id ? 'Vaccine product settings updated.' : 'Vaccine product added.', 'success');
      resetItemForm();
      await Promise.all([loadReferenceData(), loadReport()]);
    } catch (error) { setNotice(apiError(error), 'error'); }
  });

  $('cancelItemEdit').addEventListener('click', resetItemForm);
  $('vaccineItemsRows').addEventListener('click', async (event) => {
    const edit = event.target.closest('[data-edit-item]');
    const statusButton = event.target.closest('[data-item-status]');
    if (edit) {
      const item = state.items.find((row) => String(row.id) === edit.dataset.editItem);
      if (!item) return;
      $('itemId').value = item.id;
      $('itemCode').value = item.item_code;
      $('itemCode').disabled = true;
      $('itemName').value = item.name;
      $('dosesPerVial').value = item.units_per_package;
      $('lowStockThreshold').value = item.low_stock_threshold_units;
      $('safetyStock').value = item.safety_stock_units;
      $('wastageAllowance').value = item.wastage_allowance_pct;
      $('saveItem').textContent = 'Save vaccine settings';
      $('cancelItemEdit').hidden = false;
      $('itemName').focus();
    } else if (statusButton) {
      try {
        await api.put(`/vaccine-inventory/items/${statusButton.dataset.itemStatus}`, { status: statusButton.dataset.nextStatus });
        setNotice(`Vaccine product ${statusButton.dataset.nextStatus}.`, 'success');
        await Promise.all([loadReferenceData(), loadReport()]);
      } catch (error) { setNotice(apiError(error), 'error'); }
    }
  });

  $('scheduleForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      await api.post('/vaccine-inventory/schedule-rules', {
        inventory_item_id: Number($('scheduleItemId').value),
        dose_number: Number($('doseNumber').value),
        minimum_age_days: Number($('minimumAge').value),
        target_age_days: Number($('targetAge').value),
        interval_after_previous_days: $('doseInterval').value ? Number($('doseInterval').value) : null,
        effective_from: $('effectiveFrom').value,
        effective_to: $('effectiveTo').value || null,
      });
      setNotice('System vaccine schedule rule saved.', 'success');
      $('scheduleForm').reset();
      $('effectiveFrom').value = todayValue;
      await Promise.all([loadReferenceData(), loadReport()]);
    } catch (error) { setNotice(apiError(error), 'error'); }
  });

  $('scheduleRows').addEventListener('click', async (event) => {
    const button = event.target.closest('[data-deactivate-rule]');
    if (!button) return;
    try {
      await api.del(`/vaccine-inventory/schedule-rules/${button.dataset.deactivateRule}`);
      setNotice('Vaccine schedule rule deactivated.', 'success');
      await Promise.all([loadReferenceData(), loadReport()]);
    } catch (error) { setNotice(apiError(error), 'error'); }
  });

  $('receiptForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      await api.post('/vaccine-inventory/lots', {
        item_id: Number($('receiptItemId').value),
        batch_code: $('batchCode').value.trim(),
        received_date: $('receivedDate').value,
        expiry_date: $('expiryDate').value,
        vials_received: Number($('vialsReceived').value),
        doses_per_vial: Number($('receiptDosesPerVial').value),
      });
      setNotice('Vaccine receipt saved with vial and dose quantities.', 'success');
      $('receiptForm').reset();
      $('receivedDate').value = todayValue;
      const item = state.items.find((row) => String(row.id) === $('receiptItemId').value);
      if (item) $('receiptDosesPerVial').value = String(item.units_per_package);
      await Promise.all([loadReferenceData(), loadReport()]);
    } catch (error) { setNotice(apiError(error), 'error'); }
  });

  $('movementForm').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      await api.post(`/vaccine-inventory/lots/${$('movementLotId').value}/movements`, {
        movement_type: $('movementType').value,
        quantity_doses: Number($('movementQuantity').value),
        moved_date: $('movementDate').value,
        notes: $('movementNotes').value.trim() || null,
      });
      setNotice('Vaccine stock movement recorded.', 'success');
      $('movementForm').reset();
      $('movementDate').value = todayValue;
      await Promise.all([loadReferenceData(), loadReport()]);
    } catch (error) { setNotice(apiError(error), 'error'); }
  });
});
