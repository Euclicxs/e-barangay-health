/**
 * Admin Dashboard - Animal Bite & Referral Section Tests
 *
 * Verifies that the dedicated admin section renders all animal-bite and
 * referral records (12 bites + 10 referrals), respects the purok filter,
 * opens the official referral slip with populated data, closes it via
 * Escape, and is reachable from the new sidebar item and the existing
 * Animal Bite & Referral summary card.
 */

const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { createBiteReferralFixtures } = require('./fixtures/bite-referral-records');

let testsPassed = 0;
let testsFailed = 0;
const failures = [];

async function buildWindowHarness(preAdminScript = '') {
  const htmlPath = path.join(__dirname, '../html/admin.html');
  const htmlContent = fs.readFileSync(htmlPath, 'utf-8');

  const dom = new JSDOM(htmlContent, {
    url: 'http://localhost/',
    runScripts: 'dangerously',
    resources: 'usable',
    beforeParse(window) {
      const localStorageMock = {
        data: {},
        getItem(key) { return this.data[key] || null; },
        setItem(key, value) { this.data[key] = value; },
        removeItem(key) { delete this.data[key]; }
      };
      window.localStorage = localStorageMock;

      window.getSession = () => ({
        userType: 'admin',
        userName: 'System Administrator',
        userId: 'admin01',
        firstName: 'System',
        lastName: 'Administrator',
        middleInitial: '',
        loginTime: Date.now(),
        expiresAt: Date.now() + 24 * 60 * 60 * 1000
      });
      window.getCurrentUserName = () => 'System Administrator';
      window.getCurrentUserId = () => 'admin01';
      window.clearSession = () => {};
      window.validateSession = (required) => {
        const s = window.getSession();
        if (!s) return false;
        if (required && s.userType !== required) return false;
        return true;
      };

      window.Chart = function () {
        return { destroy() {} };
      };
      window.AppData = {
        ready: Promise.resolve(),
        refresh: () => Promise.resolve()
      };
      window.ApiClient = {
        get: (url) => Promise.resolve(url === '/auth/me' ? { user: { role: 'admin' } } : []),
        errorMessage: (error) => error.message
      };
    }
  });

  const window = dom.window;
  const context = vm.createContext(window);

  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/purok-data.js'), 'utf-8')).runInContext(context);
  new vm.Script(`Object.assign(purokData, ${JSON.stringify(createBiteReferralFixtures())});`).runInContext(context);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/html-utils.js'), 'utf-8')).runInContext(context);
  if (preAdminScript) new vm.Script(preAdminScript).runInContext(context);
  window.BHW_CREDENTIALS = [];
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/admin.js'), 'utf-8')).runInContext(context);

  const event = new window.Event('DOMContentLoaded', { bubbles: true, cancelable: false });
  window.document.dispatchEvent(event);
  await new Promise((resolve) => setTimeout(resolve, 0));

  return { dom, document: window.document, window };
}

function expect(actual) {
  const str = (v) => (v === null || typeof v === 'undefined' ? String(v) : String(v));
  return {
    toBe(expected) {
      if (str(actual) !== str(expected)) {
        throw new Error(`Expected "${expected}" but got "${actual}"`);
      }
    },
    toContain(expected) {
      if (!str(actual).includes(String(expected))) {
        throw new Error(`Expected "${actual}" to contain "${expected}"`);
      }
    },
    not: {
      toBe(expected) {
        if (str(actual) === str(expected)) {
          throw new Error(`Expected not to be "${expected}"`);
        }
      },
      toContain(expected) {
        if (str(actual).includes(String(expected))) {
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
  console.log('ADMIN - ANIMAL BITE & REFERRAL SECTION VERIFICATION');
  console.log('='.repeat(60));
  console.log('Verifies admin bite registry, referral log, purok filter & slip action\n');

  await test('Sidebar exposes an Animal Bite & Referral nav item and the section exists', async () => {
    const { dom, document } = await buildWindowHarness();
    try {
      const navLink = document.querySelector('a.nav-link[data-section="animal-bite"]');
      expect(navLink).not.toBeNull();
      const section = document.getElementById('animal-bite-section');
      expect(section).not.toBeNull();
      expect(section.className).toContain('content-section');
    } finally {
      dom.window.close();
    }
  });

  await test('Clicking the nav item activates the Animal Bite section', async () => {
    const { dom, document, window } = await buildWindowHarness();
    try {
      const navLink = document.querySelector('a.nav-link[data-section="animal-bite"]');
      navLink.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      expect(document.getElementById('animal-bite-section').classList.contains('active')).toBe(true);
    } finally {
      dom.window.close();
    }
  });

  await test('Bite registry renders database-shaped test rows and Category III highlight', async () => {
    const { dom, document, window } = await buildWindowHarness();
    try {
      const rows = document.querySelectorAll('#biteRegistryBody tr');
      expect(rows.length).toBe(3);
      expect(document.getElementById('biteStatTotal').textContent).toBe('3');
      expect(document.getElementById('biteRegistryCount').textContent).toContain('3');

      const record = window.getAnimalBiteRecords().find((r) => r.code === 'POB-AB-010');
      expect(record).not.toBeNull();
      const highChips = document.querySelectorAll('#biteRegistryBody .cat-pill.cat-high');
      expect(highChips.length).not.toBe(0);
    } finally {
      dom.window.close();
    }
  });

  await test('Admin bite table safely renders user-entered patient names', async () => {
    const payload = '<img src=x onerror=alert(1)>';
    const setup = `purokData.panaghiusa.records.find(r => r.code === 'POB-AB-010').name = ${JSON.stringify(payload)};`;
    const { dom, document } = await buildWindowHarness(setup);
    try {
      const row = document.querySelector('#biteRegistryBody .btn-tbl-slip[data-code="POB-AB-010"]').closest('tr');
      expect(row.textContent).toContain(payload);
      expect(row.querySelector('img')).toBeNull();
    } finally {
      dom.window.close();
    }
  });

  await test('Undated records are omitted from bounded analytics ranges but included in all time', async () => {
    const setup = `purokData.panaghiusa.records.push({
      code: 'TEST-UNDATED', name: 'Undated test record', type: 'Test',
      address: 'Test address'
    });`;
    const baseline = await buildWindowHarness();
    const withUndatedRecord = await buildWindowHarness(setup);
    try {
      const getTotal = (document, range) => {
        document.querySelector(`.analytics-date-filter [data-range="${range}"]`).click();
        return Number(document.getElementById('analyticsTotalRecords').textContent);
      };
      const baselineAllTime = getTotal(baseline.document, 'all');
      const baselineMonth = getTotal(baseline.document, 'month');
      const undatedAllTime = getTotal(withUndatedRecord.document, 'all');
      const undatedMonth = getTotal(withUndatedRecord.document, 'month');

      expect(undatedAllTime).toBe(baselineAllTime + 1);
      expect(undatedMonth).toBe(baselineMonth);
    } finally {
      baseline.dom.window.close();
      withUndatedRecord.dom.window.close();
    }
  });

  await test('Referral log renders all test records', async () => {
    const { dom, document } = await buildWindowHarness();
    try {
      const rows = document.querySelectorAll('#referralLogBody tr');
      expect(rows.length).toBe(3);
      expect(document.getElementById('referralLogCount').textContent).toContain('3');
      expect(document.getElementById('referralLogBody').innerHTML).toContain('POB-R-005');
    } finally {
      dom.window.close();
    }
  });

  await test('Purok filter narrows the bite registry and referral log', async () => {
    const { dom, document, window } = await buildWindowHarness();
    try {
      const picker = document.getElementById('biteSectionPurokFilter');
      expect(picker.options.length).toBe(4); // All Puroks + the three test Puroks
      picker.value = 'malinawon';
      picker.dispatchEvent(new window.Event('change', { bubbles: true }));

      expect(document.querySelectorAll('#biteRegistryBody tr').length).toBe(1);
      expect(document.querySelectorAll('#referralLogBody tr').length).toBe(1);
      expect(document.getElementById('biteStatTotal').textContent).toBe('1');
      expect(document.getElementById('biteRegistryBody').innerHTML).toContain('POB-AB-012');
      expect(document.getElementById('referralLogBody').innerHTML).toContain('POB-R-006');
    } finally {
      dom.window.close();
    }
  });

  await test('View Slip action opens the official slip with populated patient data', async () => {
    const { dom, document, window } = await buildWindowHarness();
    try {
      const btn = document.querySelector('#biteRegistryBody .btn-tbl-slip[data-code="POB-AB-010"]');
      expect(btn).not.toBeNull();
      btn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));

      const modal = document.getElementById('biteSlipModal');
      expect(modal.style.display).toBe('flex');

      const record = window.getAnimalBiteRecords().find((r) => r.code === 'POB-AB-010');
      expect(document.getElementById('slipName').textContent).toBe(record.name);
      expect(document.getElementById('slipStatus').textContent).toBe(record.referralStatus || record.pepStatus);
      expect(document.getElementById('slipCategoryBadge').className).toContain('high-risk');
      expect(document.getElementById('slipQrFallback').textContent).toBe('Referral Code: POB-AB-010');

      const html = document.getElementById('biteSlipDocument').innerHTML;
      expect(html).not.toContain('undefined');
    } finally {
      dom.window.close();
    }
  });

  await test('Escape key closes the slip modal', async () => {
    const { dom, document, window } = await buildWindowHarness();
    try {
      const btn = document.querySelector('#biteRegistryBody .btn-tbl-slip[data-code="POB-AB-010"]');
      btn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(document.getElementById('biteSlipModal').style.display).toBe('flex');

      const esc = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true });
      document.dispatchEvent(esc);
      expect(document.getElementById('biteSlipModal').style.display).toBe('none');
    } finally {
      dom.window.close();
    }
  });

  await test('Animal Bite & Referral summary card jumps to the new section', async () => {
    const { dom, document, window } = await buildWindowHarness();
    try {
      const card = document.getElementById('statBitesCard');
      expect(card).not.toBeNull();
      card.dispatchEvent(new window.MouseEvent('click', { bubbles: true, view: window }));
      expect(document.getElementById('animal-bite-section').classList.contains('active')).toBe(true);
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
    failures.forEach((f) => console.log(`  ✗ ${f.test}: ${f.error}`));
    console.log('\n' + '='.repeat(60));
    process.exit(1);
  } else {
    console.log('\n' + '='.repeat(60));
    console.log('SUCCESS: All Admin Animal Bite & Referral section tests passed!');
    console.log('='.repeat(60));
    process.exit(0);
  }
}

if (require.main === module) {
  runTests();
}

module.exports = { runTests };