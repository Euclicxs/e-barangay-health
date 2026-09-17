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

let testsPassed = 0;
let testsFailed = 0;
const failures = [];

function buildWindowHarness() {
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
    }
  });

  const window = dom.window;
  const context = vm.createContext(window);

  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/credentials.js'), 'utf-8')).runInContext(context);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/purok-data.js'), 'utf-8')).runInContext(context);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/admin.js'), 'utf-8')).runInContext(context);

  const event = new window.Event('DOMContentLoaded', { bubbles: true, cancelable: false });
  window.document.dispatchEvent(event);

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

function test(name, fn) {
  try {
    console.log(`\n--- Running: ${name} ---`);
    fn();
    testsPassed++;
    console.log(`✓ PASSED: ${name}`);
  } catch (error) {
    testsFailed++;
    console.log(`✗ FAILED: ${name}`);
    console.log(`  Error: ${error.message}`);
    failures.push({ test: name, error: error.message, stack: error.stack });
  }
}

function runTests() {
  console.log('='.repeat(60));
  console.log('ADMIN - ANIMAL BITE & REFERRAL SECTION VERIFICATION');
  console.log('='.repeat(60));
  console.log('Verifies admin bite registry, referral log, purok filter & slip action\n');

  test('Sidebar exposes an Animal Bite & Referral nav item and the section exists', () => {
    const { dom, document } = buildWindowHarness();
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

  test('Clicking the nav item activates the Animal Bite section', () => {
    const { dom, document, window } = buildWindowHarness();
    try {
      const navLink = document.querySelector('a.nav-link[data-section="animal-bite"]');
      navLink.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      expect(document.getElementById('animal-bite-section').classList.contains('active')).toBe(true);
    } finally {
      dom.window.close();
    }
  });

  test('Bite registry renders all 12 rows with correct chips and Category III highlight', () => {
    const { dom, document, window } = buildWindowHarness();
    try {
      const rows = document.querySelectorAll('#biteRegistryBody tr');
      expect(rows.length).toBe(12);
      expect(document.getElementById('biteStatTotal').textContent).toBe('12');
      expect(document.getElementById('biteRegistryCount').textContent).toContain('12');

      const record = window.getAnimalBiteRecords().find((r) => r.code === 'POB-AB-010');
      expect(record).not.toBeNull();
      const highChips = document.querySelectorAll('#biteRegistryBody .cat-pill.cat-high');
      expect(highChips.length).not.toBe(0);
    } finally {
      dom.window.close();
    }
  });

  test('Referral log renders all 10 rows', () => {
    const { dom, document } = buildWindowHarness();
    try {
      const rows = document.querySelectorAll('#referralLogBody tr');
      expect(rows.length).toBe(10);
      expect(document.getElementById('referralLogCount').textContent).toContain('10');
      expect(document.getElementById('referralLogBody').innerHTML).toContain('POB-R-005');
    } finally {
      dom.window.close();
    }
  });

  test('Purok filter narrows the bite registry and referral log', () => {
    const { dom, document, window } = buildWindowHarness();
    try {
      const picker = document.getElementById('biteSectionPurokFilter');
      expect(picker.options.length).toBe(15); // All Puroks + 14 puroks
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

  test('View Slip action opens the official slip with populated patient data', () => {
    const { dom, document, window } = buildWindowHarness();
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

  test('Escape key closes the slip modal', () => {
    const { dom, document, window } = buildWindowHarness();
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

  test('Animal Bite & Referral summary card jumps to the new section', () => {
    const { dom, document, window } = buildWindowHarness();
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