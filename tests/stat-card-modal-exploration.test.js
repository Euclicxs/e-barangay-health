/**
 * Home Dashboard Interaction Verification
 *
 * **UPDATED**: The BHW home page was redesigned (greeting hero, needs-attention
 * list, this-month strip, navigation tiles) and the legacy stat-card modals were
 * replaced by a single record-detail modal. These tests now verify the redesigned
 * home interactions: opening/closing the record-detail modal from a
 * needs-attention item, keyboard dismissal, navigation tiles, and summary counts.
 *
 * **Expected Outcome**: Tests PASS - the redesigned home modal opens and closes correctly
 */

const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');

// Simple test framework
let testsPassed = 0;
let testsFailed = 0;
let currentSuite = '';
const failures = [];

function setupTest() {
  // Load the actual home.html file
  const htmlPath = path.join(__dirname, '../html/home.html');
  const htmlContent = fs.readFileSync(htmlPath, 'utf-8');
  
  // Create a JSDOM instance with the dashboard HTML
  const dom = new JSDOM(htmlContent, {
    url: 'http://localhost/',
    runScripts: 'dangerously',
    resources: 'usable',
    beforeParse(window) {
      // Mock localStorage for session management
      const localStorage = {
        data: {},
        getItem(key) {
          return this.data[key] || null;
        },
        setItem(key, value) {
          this.data[key] = value;
        },
        removeItem(key) {
          delete this.data[key];
        }
      };
      window.localStorage = localStorage;
      
      // Mock session functions to prevent redirect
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
    }
  });
  
  const document = dom.window.document;
  const window = dom.window;
  
  // Load the dashboard.js script and manually execute the DOMContentLoaded callback
  const jsPath = path.join(__dirname, '../js/dashboard.js');
  const jsContent = fs.readFileSync(jsPath, 'utf-8');
  
  // Instead of adding script and firing event, evaluate the code directly in window context
  // This ensures the code executes synchronously
  const vm = require('vm');
  const script = new vm.Script(jsContent);
  const context = vm.createContext(window);
  
  try {
    script.runInContext(context);
    
    // Now trigger DOMContentLoaded
    const event = new window.Event('DOMContentLoaded', { bubbles: true, cancelable: false });
    document.dispatchEvent(event);
  } catch (err) {
    console.log('Script execution error:', err.message);
  }
  
  return { dom, document, window };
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

function expect(actual) {
  return {
    toBe(expected) {
      if (actual !== expected) {
        throw new Error(`Expected "${expected}" but got "${actual}"`);
      }
    },
    not: {
      toBe(expected) {
        if (actual === expected) {
          throw new Error(`Expected not to be "${expected}"`);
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

// Test suite for the redesigned BHW home page
function runTests() {
  console.log('='.repeat(60));
  console.log('HOME DASHBOARD INTERACTION VERIFICATION');
  console.log('='.repeat(60));
  console.log('Verifies the redesigned home: needs-attention list, record detail');
  console.log('modal open/close, keyboard dismissal, nav tiles and summary counts\n');

  test('Home Test 1: Needs-attention list renders clickable records', () => {
    const { dom, document, window } = setupTest();

    try {
      const items = document.querySelectorAll('#needsAttentionList .na-item[data-code]');

      console.log('Needs-attention items found:', items.length);

      expect(items.length > 0).toBe(true);

      const first = items[0];
      expect(first.getAttribute('data-code')).not.toBeNull();
      expect(first.getAttribute('role')).toBe('button');
    } finally {
      dom.window.close();
    }
  });

  test('Home Test 2: Clicking a needs-attention item opens the record detail modal', () => {
    const { dom, document, window } = setupTest();

    try {
      const first = document.querySelector('#needsAttentionList .na-item[data-code]');
      const modal = document.getElementById('recordDetailModal');

      console.log('First item found:', !!first);
      console.log('Modal found:', !!modal);
      console.log('Modal initial display:', modal ? modal.style.display : 'N/A');

      expect(first).not.toBeNull();
      expect(modal).not.toBeNull();
      expect(modal.style.display).not.toBe('flex');

      first.dispatchEvent(new window.MouseEvent('click', {
        bubbles: true,
        cancelable: true,
        view: window
      }));

      console.log('Modal display after click:', modal.style.display);
      expect(modal.style.display).toBe('flex');

      const nameEl = document.getElementById('recordDetailName');
      console.log('Detail name:', nameEl ? nameEl.textContent : 'N/A');
      expect(nameEl.textContent).not.toBe('');

      const body = document.getElementById('recordDetailBody');
      expect(body.innerHTML).not.toBe('');
    } finally {
      dom.window.close();
    }
  });

  test('Home Test 3: Close button hides the record detail modal', () => {
    const { dom, document, window } = setupTest();

    try {
      const first = document.querySelector('#needsAttentionList .na-item[data-code]');
      const modal = document.getElementById('recordDetailModal');
      const closeBtn = document.getElementById('closeRecordDetailBtn');

      console.log('Close button found:', !!closeBtn);
      expect(closeBtn).not.toBeNull();

      first.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      expect(modal.style.display).toBe('flex');

      closeBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));

      console.log('Modal display after close click:', modal.style.display);
      expect(modal.style.display).toBe('none');
    } finally {
      dom.window.close();
    }
  });

  test('Home Test 4: Escape key closes the record detail modal', () => {
    const { dom, document, window } = setupTest();

    try {
      const first = document.querySelector('#needsAttentionList .na-item[data-code]');
      const modal = document.getElementById('recordDetailModal');

      first.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      expect(modal.style.display).toBe('flex');

      document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

      console.log('Modal display after Escape:', modal.style.display);
      expect(modal.style.display).toBe('none');
    } finally {
      dom.window.close();
    }
  });

  test('Home Test 5: Navigation tiles point to the renamed module pages', () => {
    const { dom, document } = setupTest();

    try {
      const hrefs = Array.from(document.querySelectorAll('.nav-tile'))
        .map(tile => tile.getAttribute('href'));

      console.log('Navigation tile hrefs:', hrefs);

      ['children.html', 'mothers.html', 'bites.html', 'reports.html'].forEach(href => {
        expect(hrefs.includes(href)).toBe(true);
      });
    } finally {
      dom.window.close();
    }
  });

  test('Home Test 6: Summary strip and tile counts are populated', () => {
    const { dom, document } = setupTest();

    try {
      const ids = ['tmChildrenCount', 'tmMothersCount', 'tmBitesCount', 'tileChildrenCount', 'tileMothersCount', 'tileBitesCount'];

      ids.forEach(id => {
        const el = document.getElementById(id);
        console.log(`${id}:`, el ? el.textContent : 'MISSING');
        expect(el).not.toBeNull();
        expect(el.textContent).not.toBe('');
      });
    } finally {
      dom.window.close();
    }
  });

  // Print summary
  const total = testsPassed + testsFailed;
  console.log('\n' + '='.repeat(60));
  console.log('TEST RESULTS SUMMARY');
  console.log('='.repeat(60));
  console.log(`Total: ${total}`);
  console.log(`Passed: ${testsPassed}`);
  console.log(`Failed: ${testsFailed}`);

  if (failures.length > 0) {
    console.log('\nFAILURES:');
    failures.forEach(failure => {
      console.log(`  ✗ ${failure.test}`);
      console.log(`    ${failure.error}`);
    });
    console.log('\n' + '='.repeat(60));
    console.log('ISSUE: Some tests failed - the home interactions are not complete');
    console.log('='.repeat(60));
    process.exit(1); // Exit with error code if tests fail
  } else {
    console.log('\n' + '='.repeat(60));
    console.log('SUCCESS: All home interaction tests passed!');
    console.log('The record detail modal opens and closes, and the summary tiles render.');
    console.log('='.repeat(60));
    process.exit(0); // Exit with success code
  }
}

// Run tests if this file is executed directly
if (require.main === module) {
  runTests();
}

module.exports = { runTests };
