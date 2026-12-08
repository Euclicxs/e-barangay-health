const assert = require('assert');
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

async function waitFor(predicate, message) {
  for (let attempt = 0; attempt < 30; attempt += 1) {
    if (predicate()) return;
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
  assert.fail(message);
}

async function run() {
  const html = fs.readFileSync(path.join(__dirname, '../html/community-services.html'), 'utf8');
  const script = fs.readFileSync(path.join(__dirname, '../js/community-services.js'), 'utf8');
  const dom = new JSDOM(html, {
    url: 'http://localhost/e-barangay-health/html/community-services.html',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const { window } = dom;
  const calls = [];
  const registrations = {};
  const serviceRecords = {};
  const patient = {
    id: 10,
    full_name: 'Sample Patient',
    patient_code: 'P-010',
    purok_name: 'Purok 1',
  };
  window.CSS = window.CSS || {};
  window.CSS.escape = window.CSS.escape || ((value) => String(value).replace(/[^a-zA-Z0-9_-]/g, '\\$&'));
  window.confirm = () => true;
  window.prompt = () => 'Correction entered in error';
  window.setInterval = () => 1;
  window.LaravelApiClient = {
    get: async () => ({ user: { id: 2, full_name: 'Test BHW', role: 'bhw' }, csrf: 'csrf-token' }),
    setCsrfToken: () => {},
    errorMessage: (error) => error.message,
    request: async (method, requestPath, body) => {
      calls.push({ method, path: requestPath, body });
      if (requestPath.startsWith('/patients?')) return { data: [patient], meta: { total: 1 } };
      if (requestPath === '/community-services/inventory/medicine-lots') return { data: [], meta: {} };
      const match = requestPath.match(/^\/community-services\/([^/]+)\/(beneficiaries|records)/);
      if (match && match[2] === 'beneficiaries') {
        return { data: registrations[match[1]] ? [registrations[match[1]]] : [], meta: { total: registrations[match[1]] ? 1 : 0 } };
      }
      if (match && match[2] === 'records') {
        return { data: serviceRecords[match[1]] ? [serviceRecords[match[1]]] : [], meta: { total: serviceRecords[match[1]] ? 1 : 0 } };
      }
      return { data: [], meta: { total: 0 } };
    },
    post: async (requestPath, body) => {
      calls.push({ method: 'POST', path: requestPath, body });
      const match = requestPath.match(/^\/community-services\/([^/]+)\/beneficiaries$/);
      if (match) {
        registrations[match[1]] = {
          id: 77,
          patient_id: patient.id,
          patient_name: patient.full_name,
          patient_code: patient.patient_code,
          purok_name: patient.purok_name,
          registered_at: body.registered_at,
          status: 'active',
        };
        return { ...registrations[match[1]] };
      }
      const matchRecord = requestPath.match(/^\/community-services\/([^/]+)\/records$/);
      if (matchRecord) {
        serviceRecords[matchRecord[1]] = {
          id: 88,
          patient_name: patient.full_name,
          patient_code: patient.patient_code,
          service_date: body.service_date,
          status: body.status,
          procedure_name: body.procedure_name,
          location: body.location,
          purok_name: patient.purok_name,
        };
        return { id: 88 };
      }
      return {};
    },
    put: async (requestPath, body) => {
      calls.push({ method: 'PUT', path: requestPath, body });
      return { status: body.status };
    },
    del: async (requestPath) => {
      calls.push({ method: 'DELETE', path: requestPath });
      return {};
    },
  };

  window.eval(script);
  window.document.dispatchEvent(new window.Event('DOMContentLoaded'));
  await waitFor(() => window.document.querySelectorAll('[data-service-tab]').length === 5, 'All five service tabs should render.');
  await waitFor(() => window.document.querySelector('#panel-dental select[name="patient_id"] option[value="10"]'), 'Existing patients should populate the registration selector.');

  const dentalTab = window.document.querySelector('[data-service-tab="dental"]');
  dentalTab.click();
  const dentalPanel = window.document.querySelector('#panel-dental');
  assert.strictEqual(dentalPanel.classList.contains('active'), true);
  assert.ok(dentalPanel.querySelector('[name="procedure_name"]'), 'Dental records need their service-specific procedure field.');
  assert.ok(!dentalPanel.querySelector('[name="donated_ml"]'), 'Dental records must not expose blood-donation fields.');

  const familyPlanningTab = window.document.querySelector('[data-service-tab="family-planning"]');
  assert.ok(familyPlanningTab, 'Family Planning should be available as a fifth service tab.');
  familyPlanningTab.click();
  const familyPlanningPanel = window.document.querySelector('#panel-family-planning');
  assert.strictEqual(familyPlanningPanel.classList.contains('active'), true);
  assert.ok(familyPlanningPanel.querySelector('[name="method"]'), 'Family Planning records need a method field.');
  assert.ok(familyPlanningPanel.querySelector('[name="quantity"]'), 'Family Planning records need an optional quantity field.');
  assert.ok(!familyPlanningPanel.querySelector('[name="procedure_name"]'), 'Family Planning must not expose dental fields.');

  const registrationForm = dentalPanel.querySelector('[data-form="beneficiary"]');
  registrationForm.elements.patient_id.value = '10';
  registrationForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.some((call) => call.method === 'POST' && call.path.endsWith('/dental/beneficiaries')), 'Beneficiary registration should reach the API.');
  const registrationCall = calls.find((call) => call.method === 'POST' && call.path.endsWith('/dental/beneficiaries'));
  assert.strictEqual(registrationCall.body.patient_id, '10');
  assert.ok(!calls.some((call) => call.path === '/patients'), 'The service form must reuse patients instead of creating duplicates.');

  await waitFor(() => dentalPanel.querySelector('[data-form="record"] select[name="beneficiary_id"] option[value="77"]'), 'Registered beneficiaries should populate the service form.');
  const recordForm = dentalPanel.querySelector('[data-form="record"]');
  recordForm.elements.beneficiary_id.value = '77';
  recordForm.elements.service_date.value = '2026-12-04';
  recordForm.elements.procedure_name.value = 'Dental screening';
  recordForm.elements.status.value = 'completed';
  recordForm.elements.location.value = 'Barangay Health Center';
  recordForm.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.some((call) => call.method === 'POST' && call.path.endsWith('/dental/records')), 'Dental service records should be persisted through the API.');
  const recordCall = calls.find((call) => call.method === 'POST' && call.path.endsWith('/dental/records'));
  assert.strictEqual(recordCall.body.beneficiary_id, '77');
  assert.strictEqual(recordCall.body.procedure_name, 'Dental screening');
  assert.strictEqual(recordCall.body.status, 'completed');

  await waitFor(() => dentalPanel.querySelector('[data-record-id="88"] [data-action="void-record"]'), 'Saved records should appear with a history-preserving void action.');
  dentalPanel.querySelector('[data-record-id="88"] [data-action="void-record"]').click();
  await waitFor(() => calls.some((call) => call.method === 'DELETE' && call.path.endsWith('/dental/records/88')), 'Voiding should use the API DELETE endpoint.');
  const voidCall = calls.find((call) => call.method === 'DELETE' && call.path.endsWith('/dental/records/88'));
  assert.strictEqual(voidCall.body.reason, 'Correction entered in error');

  dom.window.close();
  console.log('Community services UI smoke test passed.');
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
