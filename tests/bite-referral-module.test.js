/**
 * Animal Bite & Referral Module Tests
 *
 * Verifies the bites.html module renders data, computes PEP/referral
 * status summaries, switches tabs, opens encode/view/update modals, and scopes
 * records to the logged-in BHW's assigned puroks.
 */

const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { createBiteReferralFixtures } = require('./fixtures/bite-referral-records');

let testsPassed = 0;
let testsFailed = 0;
const failures = [];

async function buildWindowHarness(assignedPuroks, preModuleScript = '') {
  const htmlPath = path.join(__dirname, '../html/bites.html');
  const htmlContent = fs.readFileSync(htmlPath, 'utf-8');

  const dom = new JSDOM(htmlContent, {
    url: 'http://localhost/',
    runScripts: 'dangerously',
    resources: 'usable',
    beforeParse(window) {
      const localStorage = {
        data: {},
        getItem(key) { return this.data[key] || null; },
        setItem(key, value) { this.data[key] = value; },
        removeItem(key) { delete this.data[key]; }
      };
      window.localStorage = localStorage;

      window.getSession = () => ({
        userType: 'bhw',
        userName: 'Test BHW',
        userId: 'bhw01',
        firstName: 'Test',
        lastName: 'BHW',
        middleInitial: 'T',
        loginTime: Date.now(),
        expiresAt: Date.now() + 24 * 60 * 60 * 1000
      });
      window.getCurrentUserName = () => 'Test T. BHW';
      window.getCurrentUserId = () => 'bhw01';
      window.clearSession = () => {};
      window.validateSession = (required) => {
        const s = window.getSession();
        if (!s) return false;
        if (required && s.userType !== required) return false;
        return true;
      };
      window.getCurrentUserAssignedPuroks = () => (assignedPuroks || null);
      window.AppData = {
        ready: Promise.resolve(),
        refresh: () => Promise.resolve()
      };
      window.ApiClient = {
        get: (url) => Promise.resolve(url === '/auth/me' ? { user: { role: 'bhw' } } : []),
        errorMessage: (error) => error.message
      };
    }
  });

  const window = dom.window;
  const context = vm.createContext(window);

  // Load the shared dataset first, then the module logic
  const dataSrc = fs.readFileSync(path.join(__dirname, '../js/purok-data.js'), 'utf-8');
  new vm.Script(dataSrc).runInContext(context);
  new vm.Script(`Object.assign(purokData, ${JSON.stringify(createBiteReferralFixtures())});`).runInContext(context);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/html-utils.js'), 'utf-8')).runInContext(context);
  if (preModuleScript) new vm.Script(preModuleScript).runInContext(context);

  const moduleSrc = fs.readFileSync(path.join(__dirname, '../js/bite-referral.js'), 'utf-8');
  new vm.Script(moduleSrc).runInContext(context);

  // Fire DOMContentLoaded so all module initialization runs
  const event = new window.Event('DOMContentLoaded', { bubbles: true, cancelable: false });
  window.document.dispatchEvent(event);
  await new Promise((resolve) => setTimeout(resolve, 0));

  return { dom, document: window.document, window };
}

function expect(actual) {
  return {
    toBe(expected) {
      if (actual !== expected) {
        throw new Error(`Expected "${expected}" but got "${actual}"`);
      }
    },
    toBeGreaterThan(expected) {
      if (!(actual > expected)) {
        throw new Error(`Expected "${actual}" to be greater than "${expected}"`);
      }
    },
    toBeLessThan(expected) {
      if (!(actual < expected)) {
        throw new Error(`Expected "${actual}" to be less than "${expected}"`);
      }
    },
    toContain(expected) {
      if (actual === null || typeof actual === 'undefined' || !String(actual).includes(String(expected))) {
        throw new Error(`Expected "${actual}" to contain "${expected}"`);
      }
    },
    not: {
      toBe(expected) {
        if (actual === expected) {
          throw new Error(`Expected not to be "${expected}"`);
        }
      },
      toContain(expected) {
        if (actual !== null && typeof actual !== 'undefined' && String(actual).includes(String(expected))) {
          throw new Error(`Expected "${actual}" not to contain "${expected}"`);
        }
      },
      toBeNull() {
        if (actual === null) {
          throw new Error('Expected not to be null');
        }
      }
    },
    toBeNull() {
      if (actual !== null) {
        throw new Error(`Expected null but got "${actual}"`);
      }
    }
  };
}

async function test(name, fn) {
  try {
    console.log(`\n--- Running: ${name} ---`);
    await fn();
    testsPassed++;
    console.log(`✓ PASSED: ${name}`);
  } catch (error) {
    testsFailed++;
    console.log(`✗ FAILED: ${name}`);
    console.log(`  Error: ${error.message}`);
    failures.push({ test: name, error: error.message, stack: error.stack });
  }
}

async function runTests() {
  console.log('='.repeat(60));
  console.log('ANIMAL BITE & REFERRAL MODULE VERIFICATION');
  console.log('='.repeat(60));
  console.log('Verifies registry/referral tables, status summaries, tabs, modals & purok scoping\n');

  await test('Data helpers expose records supplied by the test API fixture', async () => {
    const { dom, window } = await buildWindowHarness(null);
    try {
      expect(window.getAnimalBiteRecords().length).toBe(3);
      expect(window.getReferralRecords().length).toBe(3);
    } finally {
      dom.window.close();
    }
  });

  await test('Bite registry table renders all rows with correct PEP summary counts', async () => {
    const { dom, document } = await buildWindowHarness(null);
    try {
      const rows = document.querySelectorAll('#biteTbody tr');
      expect(rows.length).toBe(3); // All test records fit on the default page.

      const due = document.getElementById('biteDueCount').textContent;
      const ongoing = document.getElementById('biteOngoingCount').textContent;
      const complete = document.getElementById('biteCompleteCount').textContent;
      const referred = document.getElementById('biteReferredCount').textContent;
      const tabCount = document.getElementById('biteTabCount').textContent;

      // PEP statuses are date-relative: a record's nextPepDate can move it
      // between "Due" and "On-going" as the calendar advances. Assert the
      // date-independent totals and the combined due+ongoing count instead.
      expect(Number(due) + Number(ongoing)).toBe(2);
      expect(complete).toBe('1');
      expect(referred).toBe('0');
      expect(tabCount).toBe('3');
      expect(document.getElementById('bitePagerInfo').textContent).toContain('of 3');
    } finally {
      dom.window.close();
    }
  });

  await test('Referral log table renders with correct status summary counts', async () => {
    const { dom, document } = await buildWindowHarness(null);
    try {
      const rows = document.querySelectorAll('#referralTbody tr');
      expect(rows.length).toBe(3);

      expect(document.getElementById('refPendingCount').textContent).toBe('1');
      expect(document.getElementById('refAcceptedCount').textContent).toBe('1');
      expect(document.getElementById('refCompletedCount').textContent).toBe('1');
      expect(document.getElementById('refRejectedCount').textContent).toBe('0');
      expect(document.getElementById('referralTabCount').textContent).toBe('3');
    } finally {
      dom.window.close();
    }
  });

  await test('Bite and referral record text is rendered as text, not executable markup', async () => {
    const payload = '<img src=x onerror=alert(1)>';
    const setup = `
      const injectedText = ${JSON.stringify(payload)};
      purokData.panaghiusa.records.find(r => r.code === 'POB-AB-010').name = injectedText;
      Object.values(purokData).flatMap(p => p.records).find(r => r.code === 'POB-R-005').reason = injectedText;
    `;
    const { dom, document } = await buildWindowHarness(null, setup);
    try {
      const biteName = document.querySelector('#biteTbody [data-code="POB-AB-010"]');
      expect(biteName.textContent).toBe(payload);
      expect(biteName.querySelector('img')).toBeNull();
      expect(document.querySelector('#referralTbody img')).toBeNull();
      const referralRow = document.querySelector('#referralTbody .referral-view-btn[data-code="POB-R-005"]').closest('tr');
      expect(referralRow.querySelector('.reason-cell').textContent).toBe(payload);
    } finally {
      dom.window.close();
    }
  });

  await test('Tabs switch between Animal Bite Registry and Referral Log panels', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const bitePanel = document.getElementById('bite-panel');
      const referralPanel = document.getElementById('referral-panel');
      const tabs = document.querySelectorAll('.module-tab');

      expect(bitePanel.classList.contains('active')).toBe(true);
      expect(referralPanel.classList.contains('active')).toBe(false);

      const referralTab = document.querySelector('.module-tab[data-tab="referral-panel"]');
      const clickEvent = new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window });
      referralTab.dispatchEvent(clickEvent);

      expect(bitePanel.classList.contains('active')).toBe(false);
      expect(referralPanel.classList.contains('active')).toBe(true);
      expect(tabs.length).toBe(2);
    } finally {
      dom.window.close();
    }
  });

  await test('Encode bite modal opens and closes', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const modal = document.getElementById('encodeBiteModal');
      expect(modal.style.display).not.toBe('flex');

      const btn = document.getElementById('btnEncodeBite');
      btn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(modal.style.display).toBe('flex');

      const closeBtn = document.getElementById('closeBiteModalBtn');
      closeBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(modal.style.display).toBe('none');
    } finally {
      dom.window.close();
    }
  });

  await test('Encode referral modal opens and prefills referring BHW name', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const modal = document.getElementById('encodeReferralModal');
      const btn = document.getElementById('btnEncodeReferral');
      btn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(modal.style.display).toBe('flex');
      expect(document.getElementById('referralReferredByInput').value).toBe('Test T. BHW');
    } finally {
      dom.window.close();
    }
  });

  await test('Animal bite record opens the dedicated official referral slip', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const nameEl = document.querySelector('#biteTbody .clickable-name[data-code]');
      expect(nameEl).not.toBeNull();

      const firstCode = nameEl.getAttribute('data-code');
      const firstName = nameEl.textContent;
      nameEl.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      expect(document.getElementById('biteSlipModal').style.display).toBe('flex');
      expect(document.getElementById('biteSlipDocument')).not.toBeNull();
      expect(document.getElementById('slipName').textContent).toBe(firstName);
      expect(document.getElementById('slipReferralId').textContent).toContain(firstCode);
      expect(document.getElementById('slipQrFallback').textContent).toContain(firstCode);
    } finally {
      dom.window.close();
    }
  });

  await test('View referral modal opens for a referral record', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const referralTab = document.querySelector('.module-tab[data-tab="referral-panel"]');
      referralTab.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      const nameEl = document.querySelector('#referralTbody .clickable-name[data-code]');
      const modal = document.getElementById('recordDetailModal');
      nameEl.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      expect(modal.style.display).toBe('flex');
      expect(document.getElementById('recordDetailBody').innerHTML).toContain('Referral');
      expect(document.getElementById('recordDetailBody').innerHTML).toContain('Facility');
    } finally {
      dom.window.close();
    }
  });

  await test('Update modals open from row action buttons', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const updateBiteBtn = document.querySelector('#biteTbody .bite-update-btn');
      updateBiteBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(document.getElementById('updateBiteModal').style.display).toBe('flex');

      const closeBtn = document.getElementById('closeUpdateBiteBtn');
      closeBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(document.getElementById('updateBiteModal').style.display).toBe('none');

      const referralTab = document.querySelector('.module-tab[data-tab="referral-panel"]');
      referralTab.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      const updateRefBtn = document.querySelector('#referralTbody .referral-update-btn');
      updateRefBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(document.getElementById('updateReferralModal').style.display).toBe('flex');
    } finally {
      dom.window.close();
    }
  });

  await test('Search filters the bite registry by patient name', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const search = document.getElementById('biteSearchInput');
      search.value = 'Bernal';
      search.dispatchEvent(new window.Event('input', { bubbles: true }));
      const rows = document.querySelectorAll('#biteTbody tr');
      expect(rows.length).toBeLessThan(3);
      const info = document.getElementById('bitePagerInfo').textContent;
      expect(info).not.toContain('of 3');
    } finally {
      dom.window.close();
    }
  });

  await test('Purok scoping limits bite/referral records to assigned puroks', async () => {
    const { dom, document } = await buildWindowHarness(['santoninovillage']);
    try {
      expect(document.getElementById('biteTabCount').textContent).toBe('1');
      expect(document.getElementById('referralTabCount').textContent).toBe('1');

      const biteRows = document.querySelectorAll('#biteTbody tr');
      expect(biteRows.length).toBe(1);

      expect(document.getElementById('biteDueCount').textContent).toBe('1');
      expect(document.getElementById('biteCompleteCount').textContent).toBe('0');
    } finally {
      dom.window.close();
    }
  });

  await test('Category III bite renders the high-risk badge on the slip', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const rec = window.getAnimalBiteRecords().find(r => r.category === 'Category III');
      expect(rec).not.toBeNull();

      const nameEl = document.querySelector(`#biteTbody .clickable-name[data-code="${rec.code}"]`);
      expect(nameEl).not.toBeNull();
      nameEl.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      const badge = document.getElementById('slipCategoryBadge');
      expect(badge.textContent).toContain('Category III');
      expect(badge.classList.contains('high-risk')).toBe(true);
    } finally {
      dom.window.close();
    }
  });

  await test('Missing optional fields render as an em dash on the slip', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const nameEl = document.querySelector('#biteTbody .clickable-name[data-code]');
      nameEl.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      // Bite records carry no woundLocation and no referDate in the dataset,
      // so both must fall back to the em-dash placeholder.
      expect(document.getElementById('slipWoundLocation').textContent).toBe('—');
      expect(document.getElementById('slipReferDate').textContent).toBe('—');

      const html = document.getElementById('biteSlipDocument').innerHTML;
      expect(html).not.toContain('undefined');
      expect(html).not.toContain('null');
    } finally {
      dom.window.close();
    }
  });

  await test('Print / Save as PDF button triggers window.print without a dialog', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      let printed = false;
      Object.defineProperty(window, 'print', {
        value: () => { printed = true; },
        writable: true,
        configurable: true
      });

      const nameEl = document.querySelector('#biteTbody .clickable-name[data-code]');
      nameEl.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      const printBtn = document.getElementById('printBiteSlipBtn');
      expect(printBtn).not.toBeNull();
      printBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      expect(printed).toBe(true);
      expect(document.body.classList.contains('printing-slip')).toBe(true);
    } finally {
      dom.window.close();
    }
  });

  await test('Referral records keep the generic record-detail modal (no slip)', async () => {
    const { dom, document, window } = await buildWindowHarness(null);
    try {
      const referralTab = document.querySelector('.module-tab[data-tab="referral-panel"]');
      referralTab.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      const nameEl = document.querySelector('#referralTbody .clickable-name[data-code]');
      nameEl.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      expect(document.getElementById('recordDetailModal').style.display).toBe('flex');
      expect(document.getElementById('biteSlipModal').style.display).not.toBe('flex');
      expect(document.getElementById('recordDetailBody').innerHTML).toContain('Facility');
    } finally {
      dom.window.close();
    }
  });

  const total = testsPassed + testsFailed;
  console.log('\n' + '='.repeat(60));
  console.log('TEST RESULTS SUMMARY');
  console.log('='.repeat(60));
  console.log(`Total: ${total}`);
  console.log(`Passed: ${testsPassed}`);
  console.log(`Failed: ${testsFailed}`);

  if (failures.length > 0) {
    console.log('\nFAILURES:');
    failures.forEach(f => console.log(`  ✗ ${f.test}: ${f.error}`));
    console.log('\n' + '='.repeat(60));
    process.exit(1);
  } else {
    console.log('\n' + '='.repeat(60));
    console.log('SUCCESS: All Animal Bite & Referral module tests passed!');
    console.log('='.repeat(60));
    process.exit(0);
  }
}

if (require.main === module) {
  runTests();
}

module.exports = { runTests };