document.addEventListener('DOMContentLoaded', async () => {
  'use strict';

  const api = window.LaravelApiClient;
  const embedded = /admin\.html$/i.test(window.location.pathname);
  const root = document.getElementById('communityServiceRoot');
  const tabs = document.getElementById('serviceTabs');
  const notice = document.getElementById('serviceNotice');
  const localToday = new Date();
  localToday.setMinutes(localToday.getMinutes() - localToday.getTimezoneOffset());
  const today = localToday.toISOString().slice(0, 10);
  const pageSize = 50;
  const services = {
    tuli: {
      label: 'Tuli Program',
      icon: 'fa-person',
      intro: 'Register participants and track tuli program appointments and completion.',
      dateField: 'service_date',
      statuses: ['registered', 'scheduled', 'completed', 'cancelled'],
      fields: [
        { name: 'service_date', label: 'Service date', type: 'date', required: true },
        { name: 'status', label: 'Service status', type: 'select', required: true, options: ['registered', 'scheduled', 'completed', 'cancelled'] },
        { name: 'location', label: 'Service location', type: 'text', required: true },
        { name: 'procedure_notes', label: 'Procedure notes', type: 'textarea', wide: true },
      ],
      detail: (row) => row.procedure_notes || 'Tuli service',
    },
    dental: {
      label: 'Ngipon / Dental Services',
      icon: 'fa-tooth',
      intro: 'Track dental beneficiaries, services performed, and treatment notes.',
      dateField: 'service_date',
      statuses: ['registered', 'scheduled', 'completed', 'cancelled'],
      fields: [
        { name: 'service_date', label: 'Service date', type: 'date', required: true },
        { name: 'procedure_name', label: 'Dental service performed', type: 'text', required: true },
        { name: 'status', label: 'Service status', type: 'select', required: true, options: ['registered', 'scheduled', 'completed', 'cancelled'] },
        { name: 'location', label: 'Service location', type: 'text', required: true },
        { name: 'treatment_notes', label: 'Treatment notes', type: 'textarea', wide: true },
      ],
      detail: (row) => row.procedure_name || row.treatment_notes || 'Dental service',
    },
    'blood-letting': {
      label: 'Blood Letting Program',
      icon: 'fa-droplet',
      intro: 'Maintain donor registrations and record donation outcomes separately.',
      dateField: 'donation_date',
      statuses: ['registered', 'scheduled', 'donated', 'deferred', 'cancelled'],
      fields: [
        { name: 'participant_name', label: 'Participant name', type: 'text', readOnly: true, wide: true },
        { name: 'participant_sex', label: 'Sex', type: 'text', readOnly: true },
        { name: 'participant_age', label: 'Age', type: 'text', readOnly: true },
        { name: 'participant_address', label: 'Address / Purok', type: 'text', readOnly: true, wide: true },
        { name: 'donation_date', label: 'Donation date', type: 'date' },
        { name: 'status', label: 'Donation status', type: 'select', required: true, options: ['registered', 'scheduled', 'donated', 'deferred', 'cancelled'] },
        { name: 'blood_group', label: 'Blood group (if known)', type: 'select', options: ['', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] },
        { name: 'donated_ml', label: 'Amount donated (mL)', type: 'number', min: 1, max: 1000 },
        { name: 'location', label: 'Donation location', type: 'text', required: true },
      ],
      detail: (row) => row.status === 'donated'
        ? `${row.volume_ml || row.donated_ml || 0} mL${row.blood_group ? ` · ${row.blood_group}` : ''}`
        : (row.blood_group || 'No donation recorded'),
    },
    'free-medicine': {
      label: 'Free Medicine Distribution',
      icon: 'fa-pills',
      intro: 'Record dispensed medicine against an available stock lot; quantities are deducted by the API.',
      dateField: 'distribution_date',
      statuses: ['completed', 'reversed'],
      fields: [
        { name: 'inventory_lot_id', label: 'Available medicine lot', type: 'select', required: true, createOnly: true },
        { name: 'quantity', label: 'Quantity distributed', type: 'number', required: true, min: 0.001, step: 0.001, createOnly: true },
        { name: 'distribution_date', label: 'Distribution date', type: 'date', required: true },
        { name: 'location', label: 'Distribution location', type: 'text', required: true },
        { name: 'notes', label: 'Distribution notes', type: 'textarea', wide: true },
      ],
      detail: (row) => `${row.item_name || 'Medicine'} · ${row.quantity || 0} ${row.stock_unit || 'units'}`,
    },
    'family-planning': {
      label: 'Family Planning',
      icon: 'fa-heart',
      intro: 'Register family-planning beneficiaries and record the method, visit outcome, and quantity provided.',
      dateField: 'service_date',
      statuses: ['registered', 'scheduled', 'completed', 'cancelled'],
      fields: [
        { name: 'method', label: 'Family planning method', type: 'select', required: true, options: ['Oral contraceptive pills', 'Condoms', 'Injectable contraceptive', 'Contraceptive implant', 'Intrauterine device (IUD)', 'Natural family planning', 'Other'] },
        { name: 'service_date', label: 'Service date', type: 'date', required: true },
        { name: 'status', label: 'Service status', type: 'select', required: true, options: ['registered', 'scheduled', 'completed', 'cancelled'] },
        { name: 'quantity', label: 'Quantity provided (if any)', type: 'number', min: 0.001, step: 0.001 },
        { name: 'location', label: 'Service location', type: 'text', required: true },
        { name: 'notes', label: 'Notes', type: 'textarea', wide: true },
      ],
      detail: (row) => row.method
        ? `${row.method}${row.quantity != null ? ` · Qty: ${row.quantity}` : ''}`
        : 'Family planning service',
    },
  };
  const state = {};
  let activeService = 'tuli';
  let patientSearchTimer;

  Object.keys(services).forEach((key) => {
    state[key] = {
      beneficiaryPage: 1,
      recordPage: 1,
      beneficiaryTotal: 0,
      recordTotal: 0,
      beneficiaries: [],
      activeBeneficiaries: [],
      records: [],
      patients: [],
      lots: [],
      filters: { q: '', beneficiaryStatus: '', recordStatus: '', startDate: '', endDate: '' },
    };
  });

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

  async function request(path) {
    const response = await api.request('GET', path);
    return response;
  }

  function pathFor(service, kind, query) {
    const params = new URLSearchParams();
    Object.entries(query).forEach(([key, value]) => {
      if (value !== '' && value !== null && value !== undefined) params.set(key, value);
    });
    const suffix = params.toString() ? `?${params.toString()}` : '';
    return `/community-services/${service}/${kind}${suffix}`;
  }

  function commonQuery(serviceState, page, status) {
    return {
      q: serviceState.filters.q,
      status,
      start_date: serviceState.filters.startDate,
      end_date: serviceState.filters.endDate,
      page,
      per_page: pageSize,
    };
  }

  function renderField(field, service, serviceState) {
    const required = field.required ? ' required' : '';
    const createOnly = field.createOnly ? ' data-create-only="true"' : '';
    const wide = field.wide ? ' data-wide="true"' : '';
    const readOnly = field.readOnly ? ' readonly' : '';
    let control = '';
    if (field.type === 'select') {
      let options = field.options || [];
      if (field.name === 'beneficiary_id') {
        options = serviceState.beneficiaries
          .filter((person) => person.status === 'active')
          .map((person) => ({ value: person.id, label: `${person.patient_name} · ${person.patient_code} · ${person.purok_name}` }));
      } else if (field.name === 'inventory_lot_id') {
        options = serviceState.lots.map((lot) => ({
          value: lot.lot_id,
          label: `${lot.item_name} · ${lot.on_hand_units} ${lot.stock_unit} · ${lot.batch_code || 'No batch'}${lot.expiry_date ? ` · expires ${lot.expiry_date}` : ''}`,
        }));
      }
      control = `<select name="${escapeHtml(field.name)}"${required}><option value="">Select ${escapeHtml(field.label.toLowerCase())}</option>${options.map((option) => {
        const value = typeof option === 'object' ? option.value : option;
        const label = typeof option === 'object' ? option.label : (option || 'Not specified');
        return `<option value="${escapeHtml(value)}">${escapeHtml(label)}</option>`;
      }).join('')}</select>`;
    } else if (field.type === 'textarea') {
      control = `<textarea name="${escapeHtml(field.name)}" maxlength="${field.name === 'notes' ? 500 : 10000}"${required}></textarea>`;
    } else {
      const step = field.step ? ` step="${field.step}"` : '';
      const min = field.min !== undefined ? ` min="${field.min}"` : '';
      const max = field.max !== undefined ? ` max="${field.max}"` : '';
      const value = field.type === 'date' ? ` value="${today}"` : '';
      control = `<input name="${escapeHtml(field.name)}" type="${escapeHtml(field.type)}"${value}${min}${max}${step}${required}${readOnly}>`;
    }
    return `<div class="field"${wide}${createOnly}><label>${escapeHtml(field.label)}</label>${control}</div>`;
  }

  function servicePanelMarkup(service, config) {
    const serviceState = state[service];
    const fields = config.fields.map((field) => renderField(field, service, serviceState)).join('');
    const visibleStatuses = config.statuses.map((status) => `<option value="${status}">${escapeHtml(statusLabel(status))}</option>`).join('');
    return `
      <section id="panel-${escapeHtml(service)}" class="service-panel${activeService === service ? ' active' : ''}" data-service="${escapeHtml(service)}">
        <div class="service-summary">
          <div class="service-stat"><span>Registered beneficiaries</span><strong id="${service}-beneficiary-total">0</strong></div>
          <div class="service-stat"><span>Service records</span><strong id="${service}-record-total">0</strong></div>
        </div>
        <section class="service-card">
          <h2><i class="fa-solid ${config.icon}"></i> ${escapeHtml(config.label)}</h2>
          <p>${escapeHtml(config.intro)}</p>
        </section>
        <section class="service-card service-form-card">
          <h2>Register an existing patient</h2>
          <p>Patients are selected from the existing patient list. This does not create a duplicate patient record.</p>
          <form class="service-form" data-form="beneficiary">
            <div class="field">
              <label>Find patient by name or patient code</label>
              <input type="search" data-patient-search placeholder="Search patients…" autocomplete="off">
            </div>
            <div class="field">
              <label>Existing patient</label>
              <select name="patient_id" required><option value="">Loading patients…</option></select>
            </div>
            <div class="field">
              <label>Registration date</label>
              <input type="date" name="registered_at" value="${today}" required>
            </div>
            <div class="form-actions"><button class="service-primary" type="submit">Register for ${escapeHtml(config.label)}</button></div>
          </form>
        </section>
        <section class="service-card">
          <div class="table-heading"><div><h2>Beneficiary register</h2><p>Search and update registration status.</p></div></div>
          <div class="service-table-wrap"><table class="service-table">
            <thead><tr><th>Patient</th><th>Patient code</th><th>Purok</th><th>Registered</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody data-table="beneficiaries"><tr><td class="service-empty" colspan="6">Loading beneficiaries…</td></tr></tbody>
          </table></div>
          <div class="service-pagination" data-pagination="beneficiaries"></div>
        </section>
        <section class="service-card service-form-card">
          <h2 data-record-form-title>Record ${escapeHtml(config.label)} service</h2>
          <p>Only active registered beneficiaries can be selected for new service records.</p>
          <form class="service-form" data-form="record">
            <div class="field" data-create-only="true">
              <label>Registered beneficiary</label>
              <select name="beneficiary_id" required><option value="">Register a beneficiary first</option></select>
            </div>
            ${fields}
            <div class="form-actions">
              <button class="service-primary" type="submit" data-record-submit>Save service record</button>
              <button class="service-secondary" type="button" data-record-cancel hidden>Cancel edit</button>
            </div>
          </form>
        </section>
        <section class="service-card service-filters-card">
          <div class="table-heading"><div><h2>Service history and report</h2><p>Filters apply to both lists. CSV exports all matching service records.</p></div>
            <button type="button" class="service-secondary" data-export><i class="fa-solid fa-file-csv"></i> Export CSV</button>
          </div>
          <form class="service-filters" data-form="filters">
            <div class="field"><label>${escapeHtml(service === 'blood-letting' ? 'Search name, sex, age, address, or Purok' : 'Search patient / code')}</label><input name="q" type="search" placeholder="${escapeHtml(service === 'blood-letting' ? 'Name, sex, age, address, or Purok…' : 'Search…')}"></div>
            <div class="field"><label>Beneficiary status</label><select name="beneficiaryStatus"><option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="withdrawn">Withdrawn</option></select></div>
            <div class="field"><label>Record status</label><select name="recordStatus"><option value="">All statuses</option>${visibleStatuses}</select></div>
            <div class="field"><label>From date</label><input name="startDate" type="date"></div>
            <div class="field"><label>To date</label><input name="endDate" type="date"></div>
            <div class="filter-actions"><button class="service-primary" type="submit">Apply filters</button><button class="service-secondary" type="reset">Clear</button></div>
          </form>
        </section>
        <section class="service-card">
          <div class="table-heading"><div><h2>Service records</h2><p>${escapeHtml(config.label)} activity</p></div></div>
          <div class="service-table-wrap"><table class="service-table">
            <thead><tr><th>Patient</th><th>Date</th><th>Service details</th><th>Location</th><th>Purok</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody data-table="records"><tr><td class="service-empty" colspan="7">Loading service records…</td></tr></tbody>
          </table></div>
          <div class="service-pagination" data-pagination="records"></div>
        </section>
      </section>`;
  }

  function statusLabel(status) {
    return String(status || '').replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
  }

  function renderTabs() {
    tabs.innerHTML = Object.entries(services).map(([service, config]) => `
      <button type="button" class="service-tab" data-service-tab="${escapeHtml(service)}" aria-selected="${activeService === service ? 'true' : 'false'}">
        <i class="fa-solid ${config.icon}"></i> ${escapeHtml(config.label)}
      </button>`).join('');
  }

  function renderAllPanels() {
    root.innerHTML = Object.entries(services).map(([service, config]) => servicePanelMarkup(service, config)).join('');
    Object.keys(services).forEach((service) => {
      const filterForm = panel(service).querySelector('[data-form="filters"]');
      Object.entries(state[service].filters).forEach(([key, value]) => {
        if (filterForm.elements[key]) filterForm.elements[key].value = value;
      });
      renderPatients(service);
      renderBeneficiaryOptions(service);
      renderLots(service);
    });
  }

  function panel(service) {
    return root.querySelector(`[data-service="${CSS.escape(service)}"]`);
  }

  function renderPatients(service) {
    const select = panel(service).querySelector('[data-form="beneficiary"] select[name="patient_id"]');
    const selected = select.value;
    select.innerHTML = `<option value="">Select an existing patient</option>${state[service].patients.map((patient) =>
      `<option value="${escapeHtml(patient.id)}">${escapeHtml(patient.full_name)} · ${escapeHtml(patient.patient_code)} · ${escapeHtml(patient.purok_name || 'Purok unavailable')}</option>`
    ).join('')}`;
    if (state[service].patients.some((patient) => String(patient.id) === selected)) select.value = selected;
  }

  function renderBeneficiaryOptions(service) {
    const select = panel(service).querySelector('[data-form="record"] select[name="beneficiary_id"]');
    const selected = select.value;
    const people = state[service].activeBeneficiaries;
    select.innerHTML = `<option value="">Select a registered beneficiary</option>${people.map((person) =>
      `<option value="${escapeHtml(person.id)}">${escapeHtml(person.patient_name)} · ${escapeHtml(person.patient_code)} · ${escapeHtml(person.purok_name)}</option>`
    ).join('')}`;
    if (people.some((person) => String(person.id) === selected)) select.value = selected;
    if (service === 'blood-letting') {
      select.onchange = () => fillBloodParticipantFields(service);
      fillBloodParticipantFields(service);
    }
  }

  function fillBloodParticipantFields(service) {
    const select = panel(service).querySelector('[data-form="record"] select[name="beneficiary_id"]');
    const person = state[service].activeBeneficiaries.find((item) => String(item.id) === String(select.value));
    const birthDate = person && person.birth_date ? new Date(`${person.birth_date}T00:00:00`) : null;
    let age = '';
    if (birthDate && !Number.isNaN(birthDate.getTime())) {
      const todayDate = new Date();
      age = String(todayDate.getFullYear() - birthDate.getFullYear());
    }
    const setValue = (name, value) => {
      const input = panel(service).querySelector(`[data-form="record"] [name="${name}"]`);
      if (input) input.value = value || '';
    };
    setValue('participant_name', person ? person.patient_name : '');
    setValue('participant_sex', person ? person.sex : '');
    setValue('participant_age', age ? `${age} years` : '');
    setValue('participant_address', person ? `${person.address || 'Address unavailable'} · ${person.purok_name || ''}` : '');
  }

  function renderLots(service) {
    if (service !== 'free-medicine') return;
    const select = panel(service).querySelector('[data-form="record"] select[name="inventory_lot_id"]');
    const selected = select.value;
    select.innerHTML = `<option value="">Select active, unexpired medicine lot</option>${state[service].lots.map((lot) =>
      `<option value="${escapeHtml(lot.lot_id)}">${escapeHtml(lot.item_name)} · ${escapeHtml(lot.on_hand_units)} ${escapeHtml(lot.stock_unit)} · ${escapeHtml(lot.batch_code || 'No batch')}${lot.expiry_date ? ` · expires ${escapeHtml(lot.expiry_date)}` : ''}</option>`
    ).join('')}`;
    if (state[service].lots.some((lot) => String(lot.lot_id) === selected)) select.value = selected;
  }

  function renderPagination(container, kind, currentPage, total) {
    const pageCount = Math.max(1, Math.ceil(total / pageSize));
    container.innerHTML = `<span class="service-muted">Page ${currentPage} of ${pageCount} · ${total} total</span>
      <div class="form-actions">
        <button type="button" class="service-small" data-page-direction="-1" data-page-kind="${kind}" ${currentPage <= 1 ? 'disabled' : ''}>Previous</button>
        <button type="button" class="service-small" data-page-direction="1" data-page-kind="${kind}" ${currentPage >= pageCount ? 'disabled' : ''}>Next</button>
      </div>`;
  }

  function renderBeneficiaries(service) {
    const serviceState = state[service];
    const body = panel(service).querySelector('[data-table="beneficiaries"]');
    body.innerHTML = serviceState.beneficiaries.length ? serviceState.beneficiaries.map((person) => `
      <tr data-beneficiary-id="${escapeHtml(person.id)}">
        <td>${escapeHtml(person.patient_name)}</td><td>${escapeHtml(person.patient_code)}</td>
        <td>${escapeHtml(person.purok_name)}</td><td>${escapeHtml(person.registered_at)}</td>
        <td><span class="service-status" data-status="${escapeHtml(person.status)}">${escapeHtml(statusLabel(person.status))}</span></td>
        <td><div class="row-actions">
          <select aria-label="Beneficiary status">
            ${['active', 'inactive', 'withdrawn'].map((status) => `<option value="${status}" ${status === person.status ? 'selected' : ''}>${statusLabel(status)}</option>`).join('')}
          </select>
          <button type="button" class="service-small" data-action="save-beneficiary">Save</button>
          <button type="button" class="service-small danger" data-action="withdraw-beneficiary" ${person.status === 'withdrawn' ? 'disabled' : ''}>Withdraw</button>
        </div></td>
      </tr>`).join('') : '<tr><td class="service-empty" colspan="6">No beneficiaries match the current filters.</td></tr>';
    panel(service).querySelector(`#${CSS.escape(service)}-beneficiary-total`).textContent = serviceState.beneficiaryTotal;
    renderPagination(panel(service).querySelector('[data-pagination="beneficiaries"]'), 'beneficiaries', serviceState.beneficiaryPage, serviceState.beneficiaryTotal);
    renderBeneficiaryOptions(service);
  }

  function renderRecords(service) {
    const serviceState = state[service];
    const body = panel(service).querySelector('[data-table="records"]');
    const donorMeta = (record) => service === 'blood-letting'
      ? [record.sex, record.age != null ? `${record.age} yrs` : null, record.address || null].filter(Boolean).join(' · ')
      : '';
    body.innerHTML = serviceState.records.length ? serviceState.records.map((record) => `
      <tr data-record-id="${escapeHtml(record.id)}">
        <td>${escapeHtml(record.patient_name)}<br><small>${escapeHtml(record.patient_code)}</small>${donorMeta(record) ? `<br><small>${escapeHtml(donorMeta(record))}</small>` : ''}</td>
        <td>${escapeHtml(record[services[service].dateField] || record.service_date || '—')}</td>
        <td>${escapeHtml(services[service].detail(record))}</td>
        <td>${escapeHtml(record.location || '—')}</td><td>${escapeHtml(record.purok_name || '—')}</td>
        <td><span class="service-status" data-status="${escapeHtml(record.status)}">${escapeHtml(statusLabel(record.status))}</span></td>
        <td><div class="row-actions">
          <button type="button" class="service-small" data-action="edit-record" ${['voided', 'reversed'].includes(record.status) ? 'disabled' : ''}>Edit</button>
          <button type="button" class="service-small danger" data-action="void-record" ${['voided', 'reversed'].includes(record.status) ? 'disabled' : ''}>${service === 'free-medicine' ? 'Reverse' : 'Void'}</button>
        </div></td>
      </tr>`).join('') : '<tr><td class="service-empty" colspan="7">No service records match the current filters.</td></tr>';
    panel(service).querySelector(`#${CSS.escape(service)}-record-total`).textContent = serviceState.recordTotal;
    renderPagination(panel(service).querySelector('[data-pagination="records"]'), 'records', serviceState.recordPage, serviceState.recordTotal);
  }

  async function loadPatients(service, search) {
    const query = new URLSearchParams({ per_page: '100' });
    if (search) query.set('q', search);
    const result = await request(`/patients?${query.toString()}`);
    state[service].patients = result.data || [];
    renderPatients(service);
  }

  async function loadInitialPatients() {
    const result = await request('/patients?per_page=100');
    Object.keys(services).forEach((service) => {
      state[service].patients = result.data || [];
      renderPatients(service);
    });
  }

  async function loadLots() {
    const result = await request('/community-services/inventory/medicine-lots');
    state['free-medicine'].lots = result.data || [];
    if (panel('free-medicine')) renderLots('free-medicine');
  }

  async function loadPanel(service) {
    const serviceState = state[service];
    const beneficiaryQuery = commonQuery(serviceState, serviceState.beneficiaryPage, serviceState.filters.beneficiaryStatus);
    const recordQuery = commonQuery(serviceState, serviceState.recordPage, serviceState.filters.recordStatus);
    const [beneficiaries, activeBeneficiaries, records] = await Promise.all([
      request(pathFor(service, 'beneficiaries', beneficiaryQuery)),
      request(pathFor(service, 'beneficiaries', { status: 'active', page: 1, per_page: 100 })),
      request(pathFor(service, 'records', recordQuery)),
    ]);
    serviceState.beneficiaries = beneficiaries.data || [];
    serviceState.activeBeneficiaries = activeBeneficiaries.data || [];
    serviceState.records = records.data || [];
    serviceState.beneficiaryTotal = Number(beneficiaries.meta && beneficiaries.meta.total) || 0;
    serviceState.recordTotal = Number(records.meta && records.meta.total) || 0;
    renderBeneficiaries(service);
    renderRecords(service);
    if (service === 'free-medicine') renderBeneficiaryOptions(service);
  }

  function resetRecordForm(service) {
    const form = panel(service).querySelector('[data-form="record"]');
    form.reset();
    form.dataset.recordId = '';
    form.querySelectorAll('[data-create-only]').forEach((field) => {
      field.hidden = false;
      field.querySelectorAll('select,input,textarea').forEach((control) => { control.disabled = false; });
    });
    const title = panel(service).querySelector('[data-record-form-title]');
    title.textContent = `Record ${services[service].label} service`;
    panel(service).querySelector('[data-record-submit]').textContent = 'Save service record';
    panel(service).querySelector('[data-record-cancel]').hidden = true;
    form.querySelectorAll('input[type="date"]').forEach((input) => { if (!input.value) input.value = today; });
    renderBeneficiaryOptions(service);
    renderLots(service);
  }

  function editRecord(service, record) {
    const form = panel(service).querySelector('[data-form="record"]');
    resetRecordForm(service);
    form.dataset.recordId = record.id;
    Object.entries(record).forEach(([key, value]) => {
      const control = form.elements[key];
      if (control && value !== null && value !== undefined) control.value = value;
    });
    form.querySelectorAll('[data-create-only]').forEach((field) => {
      if (field.querySelector('[name="beneficiary_id"],[name="inventory_lot_id"],[name="quantity"]')) {
        field.hidden = true;
        field.querySelectorAll('select,input,textarea').forEach((control) => { control.disabled = true; });
      }
    });
    panel(service).querySelector('[data-record-form-title]').textContent = `Edit ${services[service].label} record`;
    panel(service).querySelector('[data-record-submit]').textContent = 'Save changes';
    panel(service).querySelector('[data-record-cancel]').hidden = false;
    form.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function formPayload(form) {
    const payload = {};
    new FormData(form).forEach((value, key) => { payload[key] = value; });
    return payload;
  }

  async function submitBeneficiary(service, form) {
    const result = await api.post(`/community-services/${service}/beneficiaries`, formPayload(form));
    form.reset();
    form.elements.registered_at.value = today;
    await loadPanel(service);
    setNotice(`${result.patient_name} was registered for ${services[service].label}.`);
  }

  async function submitRecord(service, form) {
    const recordId = form.dataset.recordId;
    const payload = formPayload(form);
    if (recordId) {
      await api.put(`/community-services/${service}/records/${encodeURIComponent(recordId)}`, payload);
      resetRecordForm(service);
      await loadPanel(service);
      await refreshLotsIfNeeded(service);
      setNotice('Service record changes were saved by the server.');
      return;
    }
    await api.post(`/community-services/${service}/records`, payload);
    resetRecordForm(service);
    await loadPanel(service);
    await refreshLotsIfNeeded(service);
    setNotice('Service record was saved by the server.');
  }

  async function refreshLotsIfNeeded(service) {
    if (service === 'free-medicine') await loadLots();
  }

  async function updateBeneficiary(service, row, withdraw) {
    if (withdraw && !window.confirm('Withdraw this beneficiary from this service? Existing service history will be retained.')) return;
    const response = withdraw
      ? await api.del(`/community-services/${service}/beneficiaries/${encodeURIComponent(row.dataset.beneficiaryId)}`)
      : await api.put(`/community-services/${service}/beneficiaries/${encodeURIComponent(row.dataset.beneficiaryId)}`, {
        status: row.querySelector('select').value,
      });
    await loadPanel(service);
    setNotice(withdraw ? 'Beneficiary registration was withdrawn; history remains available.' : `Beneficiary status updated to ${statusLabel(response.status)}.`);
  }

  async function voidRecord(service, record) {
    const label = service === 'free-medicine' ? 'reverse this medicine distribution and restore its stock' : 'void this service record';
    if (!window.confirm(`Are you sure you want to ${label}?`)) return;
    const reason = window.prompt('Enter a reason for this correction:');
    if (reason === null) return;
    if (reason.trim().length < 3) {
      setNotice('Enter a reason of at least 3 characters.', 'error');
      return;
    }
    await api.request(
      'DELETE',
      `/community-services/${service}/records/${encodeURIComponent(record.id)}`,
      { reason: reason.trim() },
    );
    await loadPanel(service);
    await refreshLotsIfNeeded(service);
    setNotice(service === 'free-medicine'
      ? 'Distribution reversed and stock restored by the server.'
      : 'Service record was voided; the history entry was retained.');
  }

  function csvCell(value) {
    let text = String(value == null ? '' : value);
    if (/^[=+\-@]/.test(text)) text = `'${text}`;
    return `"${text.replace(/"/g, '""')}"`;
  }

  async function exportCsv(service) {
    const serviceState = state[service];
    const records = [];
    let page = 1;
    let total = 0;
    do {
      const response = await request(pathFor(service, 'records', commonQuery(serviceState, page, serviceState.filters.recordStatus)));
      records.push(...(response.data || []));
      total = Number(response.meta && response.meta.total) || records.length;
      page += 1;
    } while (records.length < total && page <= Math.ceil(total / pageSize) + 1);
    const headers = ['patient_name', 'patient_code', services[service].dateField, 'location', 'purok_name', 'status'];
    const extraFields = service === 'tuli' ? ['procedure_notes']
      : service === 'dental' ? ['procedure_name', 'treatment_notes']
        : service === 'blood-letting' ? ['blood_group', 'volume_ml', 'sex', 'age', 'address']
          : service === 'family-planning' ? ['method', 'quantity', 'notes']
            : ['item_name', 'quantity', 'stock_unit', 'batch_code', 'notes'];
    const rows = [headers.concat(extraFields).join(','), ...records.map((record) =>
      headers.concat(extraFields).map((field) => csvCell(record[field])).join(',')
    )];
    const blob = new Blob([`\uFEFF${rows.join('\r\n')}`], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `${service}-service-report-${today}.csv`;
    link.click();
    URL.revokeObjectURL(url);
    setNotice(`CSV report downloaded (${records.length} matching service records).`);
  }

  function bindEvents() {
    tabs.addEventListener('click', async (event) => {
      const button = event.target.closest('[data-service-tab]');
      if (!button) return;
      activeService = button.dataset.serviceTab;
      tabs.querySelectorAll('[data-service-tab]').forEach((tab) => tab.setAttribute('aria-selected', tab === button ? 'true' : 'false'));
      root.querySelectorAll('.service-panel').forEach((item) => item.classList.toggle('active', item.dataset.service === activeService));
      try {
        setNotice('');
        await loadPanel(activeService);
      } catch (error) {
        setNotice(apiError(error), 'error');
      }
    });

    root.addEventListener('submit', async (event) => {
      const form = event.target.closest('form[data-form]');
      if (!form) return;
      event.preventDefault();
      const service = form.closest('[data-service]').dataset.service;
      try {
        setNotice('');
        if (form.dataset.form === 'filters') {
          const values = formPayload(form);
          state[service].filters = {
            q: values.q || '',
            beneficiaryStatus: values.beneficiaryStatus || '',
            recordStatus: values.recordStatus || '',
            startDate: values.startDate || '',
            endDate: values.endDate || '',
          };
          state[service].beneficiaryPage = 1;
          state[service].recordPage = 1;
          await loadPanel(service);
          setNotice('Filters applied to the service lists.');
        } else if (form.dataset.form === 'beneficiary') {
          await submitBeneficiary(service, form);
        } else {
          await submitRecord(service, form);
        }
      } catch (error) {
        setNotice(apiError(error), 'error');
      }
    });

    root.addEventListener('reset', (event) => {
      if (event.target.matches('[data-form="filters"]')) {
        const service = event.target.closest('[data-service]').dataset.service;
        window.setTimeout(async () => {
          state[service].filters = { q: '', beneficiaryStatus: '', recordStatus: '', startDate: '', endDate: '' };
          state[service].beneficiaryPage = 1;
          state[service].recordPage = 1;
          try { await loadPanel(service); } catch (error) { setNotice(apiError(error), 'error'); }
        }, 0);
      }
    });

    root.addEventListener('input', (event) => {
      if (!event.target.matches('[data-patient-search]')) return;
      const service = event.target.closest('[data-service]').dataset.service;
      window.clearTimeout(patientSearchTimer);
      patientSearchTimer = window.setTimeout(async () => {
        try { await loadPatients(service, event.target.value.trim()); } catch (error) { setNotice(apiError(error), 'error'); }
      }, 250);
    });

    root.addEventListener('click', async (event) => {
      const button = event.target.closest('button');
      if (!button) return;
      const service = button.closest('[data-service]') && button.closest('[data-service]').dataset.service;
      if (!service) return;
      try {
        if (button.matches('[data-export]')) {
          await exportCsv(service);
          return;
        }
        if (button.matches('[data-record-cancel]')) {
          resetRecordForm(service);
          return;
        }
        if (button.matches('[data-page-direction]')) {
          const kind = button.dataset.pageKind;
          const key = kind === 'beneficiaries' ? 'beneficiaryPage' : 'recordPage';
          state[service][key] += Number(button.dataset.pageDirection);
          await loadPanel(service);
          return;
        }
        const row = button.closest('tr');
        if (button.matches('[data-action="save-beneficiary"]')) {
          await updateBeneficiary(service, row, false);
        } else if (button.matches('[data-action="withdraw-beneficiary"]')) {
          await updateBeneficiary(service, row, true);
        } else if (button.matches('[data-action="edit-record"]')) {
          const record = state[service].records.find((item) => String(item.id) === row.dataset.recordId);
          if (record) editRecord(service, record);
        } else if (button.matches('[data-action="void-record"]')) {
          const record = state[service].records.find((item) => String(item.id) === row.dataset.recordId);
          if (record) await voidRecord(service, record);
        }
      } catch (error) {
        setNotice(apiError(error), 'error');
      }
    });
  }

  function updateClock() {
    const timeEl = document.getElementById('clock-time');
    const dateEl = document.getElementById('clock-date');
    if (!timeEl || !dateEl) return;
    const now = new Date();
    timeEl.textContent = now.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    dateEl.textContent = now.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
  }

  try {
    if (!api) throw new Error('The Laravel API client did not load. Refresh the page and try again.');
    if (window.AppData && typeof window.AppData.ready === 'function') { try { await window.AppData.ready; } catch (e) { console.error(e); } }
    const me = await api.get('/auth/me');
    if (!me || !me.user) { window.location.href = 'index.html'; return; }
    if (!['admin', 'bhw'].includes(me.user.role)) { window.location.href = 'index.html'; return; }
    api.setCsrfToken(me.csrf);
    const fullName = me.user.full_name || me.user.username || 'Health Worker';
    if (!embedded) {
      document.getElementById('userNameDisplay').textContent = fullName;
      document.getElementById('userAvatar').textContent = fullName.charAt(0).toUpperCase();
      const roleEl = document.getElementById('userRoleDisplay'); if (roleEl) roleEl.textContent = me.user.role === 'admin' ? 'Admin Access' : 'BHW Access';
    }
    if (!embedded && typeof window.applyRoleSidebar === 'function') window.applyRoleSidebar(me.user.role);
    const logoutBtn = document.getElementById('logoutButton') || document.querySelector('.btn-logout');
    if (logoutBtn && !embedded) logoutBtn.addEventListener('click', async () => {
      if (!window.confirm('Are you sure you want to log out?')) return;
      try {
        if (window.AppData && typeof window.AppData.clearSession === 'function') { await window.AppData.clearSession(); }
        else { await api.post('/auth/logout', {}); }
      } catch (e) { console.error(e); }
      window.location.href = 'index.html';
    });
    renderTabs();
    renderAllPanels();
    bindEvents();
    if (!embedded) { updateClock(); window.setInterval(updateClock, 1000); }
    await Promise.all([
      loadInitialPatients(),
      loadLots(),
      ...Object.keys(services).map((service) => loadPanel(service)),
    ]);
  } catch (error) {
    if (error && error.status === 401) { window.location.href = 'index.html'; return; }
    console.error(error);
    setNotice(apiError(error) + ' Check that the server is running, then refresh.', 'error');
  }
});