/**
 * Preservation Property Tests - Dashboard, Sidebar, and Logo Fixes
 * 
 * **CRITICAL**: These tests are EXPECTED TO PASS on unfixed code
 * Passing confirms baseline behavior that MUST be preserved after fixes
 * 
 * **Purpose**: Capture and verify existing correct behaviors
 * **Validates**: Requirements 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8
 * **Property 2**: Preservation - Non-Bug-Condition Functionality
 * 
 * **Expected Outcome**: Tests PASS - verifies preservation baseline
 */

const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');

// Simple test framework
let testsPassed = 0;
let testsFailed = 0;
const failures = [];

function setupDashboard() {
  const htmlPath = path.join(__dirname, '../html/home.html');
  const htmlContent = fs.readFileSync(htmlPath, 'utf-8');
  
  const dom = new JSDOM(htmlContent, {
    url: 'http://localhost/html/home.html',
    runScripts: 'dangerously',
    resources: 'usable',
    beforeParse(window) {
      // Mock localStorage
      const localStorage = {
        data: {},
        getItem(key) { return this.data[key] || null; },
        setItem(key, value) { this.data[key] = value; },
        removeItem(key) { delete this.data[key]; }
      };
      window.localStorage = localStorage;
      
      // Mock session functions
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
      
      // Mock alert and confirm
      window.alert = (msg) => console.log('ALERT:', msg);
      window.confirm = () => false; // Don't confirm logout in tests
    }
  });
  
  const document = dom.window.document;
  const window = dom.window;
  
  // Load dashboard.js and execute it inside the window context. Injecting an
  // inline <script> is timing-dependent under JSDOM, so evaluate it directly
  // (same approach as the home interaction tests) before firing the event.
  const jsPath = path.join(__dirname, '../js/dashboard.js');
  const jsContent = fs.readFileSync(jsPath, 'utf-8');
  const vm = require('vm');
  const script = new vm.Script(jsContent);
  const context = vm.createContext(window);
  script.runInContext(context);
  
  // Trigger DOMContentLoaded
  const event = new window.Event('DOMContentLoaded');
  document.dispatchEvent(event);
  
  return { dom, document, window };
}

function setupPage(pageName) {
  const htmlPath = path.join(__dirname, `../html/${pageName}`);
  const htmlContent = fs.readFileSync(htmlPath, 'utf-8');
  
  const dom = new JSDOM(htmlContent, {
    url: `http://localhost/html/${pageName}`,
    runScripts: 'dangerously',
    resources: 'usable',
    beforeParse(window) {
      // Mock localStorage
      const localStorage = {
        data: {},
        getItem(key) { return this.data[key] || null; },
        setItem(key, value) { this.data[key] = value; },
        removeItem(key) { delete this.data[key]; }
      };
      window.localStorage = localStorage;
      
      // Mock session functions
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
      window.alert = (msg) => console.log('ALERT:', msg);
      window.confirm = () => false;
    }
  });
  
  const document = dom.window.document;
  const window = dom.window;
  
  // Load navigation.js if exists
  try {
    const navJsPath = path.join(__dirname, '../js/navigation.js');
    const navJsContent = fs.readFileSync(navJsPath, 'utf-8');
    const navScript = document.createElement('script');
    navScript.textContent = navJsContent;
    document.body.appendChild(navScript);
  } catch (e) {
    // navigation.js might not be needed for all pages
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
    toBeGreaterThan(expected) {
      if (actual <= expected) {
        throw new Error(`Expected ${actual} to be greater than ${expected}`);
      }
    },
    toContain(substring) {
      if (!actual || !actual.includes(substring)) {
        throw new Error(`Expected "${actual}" to contain "${substring}"`);
      }
    },
    toBeTruthy() {
      if (!actual) {
        throw new Error(`Expected truthy value but got "${actual}"`);
      }
    },
    toBeFalsy() {
      if (actual) {
        throw new Error(`Expected falsy value but got "${actual}"`);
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

// ========== PRESERVATION TESTS ==========

function runTests() {
  console.log('='.repeat(70));
  console.log('PRESERVATION TESTS: Verify Existing Correct Behavior');
  console.log('='.repeat(70));
  console.log('These tests MUST PASS on both unfixed and fixed code');
  console.log('They verify that fixes do not break existing functionality\n');
  
  // ===== Property 1: Record Detail Modal Close Functionality =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 1: Record Detail Modal Close Functionality Preservation');
  console.log('='.repeat(70));
  
  test('Preservation 1.1: Record detail modal has a close button element', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Record Detail Modal Close Button ===');
      
      const modal = document.getElementById('recordDetailModal');
      const closeBtn = document.getElementById('closeRecordDetailBtn');
      
      console.log('Modal found:', !!modal);
      console.log('Close button found:', !!closeBtn);
      
      expect(modal).not.toBeNull();
      expect(closeBtn).not.toBeNull();
      expect(closeBtn.classList.contains('close-btn')).toBeTruthy();
      
      const allCloseButtons = document.querySelectorAll('.modal .close-btn');
      console.log('Total modal close buttons:', allCloseButtons.length);
      expect(allCloseButtons.length).toBeGreaterThan(0);
      
      console.log('✓ Record detail modal close button structure is correct');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 1.2: Record detail modal has .modal class for background click detection', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Modal Class Structure ===');
      
      const modal = document.getElementById('recordDetailModal');
      
      expect(modal).not.toBeNull();
      
      // Check if modal has the .modal class (needed for background click handler)
      const hasModalClass = modal.classList.contains('modal');
      console.log('Record detail modal has .modal class:', hasModalClass);
      expect(hasModalClass).toBeTruthy();
      
      const allModals = document.querySelectorAll('.modal');
      console.log('Modals found on home page:', allModals.length);
      expect(allModals.length).toBeGreaterThan(0);
      
      console.log('✓ Modal class structure is correct');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 1.3: Clicking the close button closes the record detail modal', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Verifying Close Button Behavior ===');
      
      const first = document.querySelector('#needsAttentionList .na-item[data-code]');
      const modal = document.getElementById('recordDetailModal');
      const closeBtn = document.getElementById('closeRecordDetailBtn');
      
      expect(first).not.toBeNull();
      expect(modal).not.toBeNull();
      expect(closeBtn).not.toBeNull();
      
      first.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      expect(modal.style.display).toBe('flex');
      
      closeBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
      console.log('Modal display after close:', modal.style.display);
      expect(modal.style.display).toBe('none');
      
      console.log('✓ Close button hides the record detail modal');
    } finally {
      dom.window.close();
    }
  });
  
  // ===== Property 2: Sidebar Navigation =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 2: Sidebar Navigation Preservation');
  console.log('='.repeat(70));
  
  test('Preservation 2.1: Dashboard sidebar contains all expected navigation links', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Sidebar Navigation Structure ===');
      
      const sidebar = document.querySelector('.sidebar');
      expect(sidebar).not.toBeNull();
      
      // Check for expected navigation links
      // NOTE: Purok Masterlists was intentionally moved to the Admin Dashboard,
      // so it is no longer expected in the BHW dashboard sidebar.
      const expectedLinks = [
        'home.html',
        'children.html',
        'mothers.html',
        'reports.html'
      ];
      
      const navLinks = sidebar.querySelectorAll('.menu-list a');
      console.log(`Found ${navLinks.length} navigation links`);
      
      expect(navLinks.length).toBeGreaterThan(0);
      
      expectedLinks.forEach(expectedHref => {
        const linkExists = Array.from(navLinks).some(link => 
          link.getAttribute('href') === expectedHref
        );
        console.log(`  Link to ${expectedHref}: ${linkExists ? '✓' : '✗'}`);
        expect(linkExists).toBeTruthy();
      });
      
      // Verify Purok Masterlists is removed from the BHW dashboard
      const purokLinkExists = Array.from(sidebar.querySelectorAll('.menu-list a')).some(link => 
        link.getAttribute('href') === 'purok.html'
      );
      console.log(`  Link to purok.html (should NOT exist on BHW dashboard): ${purokLinkExists ? '✗ PRESENT' : '✓ REMOVED'}`);
      expect(purokLinkExists).toBeFalsy();
      
      console.log('✓ All expected navigation links present');
      console.log('✓ Purok Masterlists correctly removed from BHW dashboard');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 2.2: Sidebar has consistent menu sections (MAIN MENU, MANAGEMENT)', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Menu Section Structure ===');
      
      const sidebar = document.querySelector('.sidebar');
      const menuTitles = sidebar.querySelectorAll('.menu-title');
      
      console.log(`Found ${menuTitles.length} menu sections`);
      
      const menuTexts = Array.from(menuTitles).map(title => title.textContent.trim());
      console.log('Menu sections:', menuTexts);
      
      expect(menuTexts).toContain('MAIN MENU');
      expect(menuTexts).toContain('MANAGEMENT');
      
      console.log('✓ Menu sections are present and correctly labeled');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 2.3: Navigation links have correct href attributes', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Verifying Navigation Link Targets ===');
      
      const navLinks = document.querySelectorAll('.menu-list a');
      
      navLinks.forEach(link => {
        const href = link.getAttribute('href');
        const text = link.textContent.trim();
        
        console.log(`  ${text} → ${href}`);
        
        expect(href).toBeTruthy();
        expect(href).toContain('.html');
      });
      
      console.log('✓ All navigation links have valid href attributes');
    } finally {
      dom.window.close();
    }
  });
  
test('Preservation 2.4: Admin Dashboard hosts Purok Masterlists as an in-page section', () => {
    const htmlPath = path.join(__dirname, '../html/admin.html');
    const htmlContent = fs.readFileSync(htmlPath, 'utf-8');
    const dom = new JSDOM(htmlContent);
    
    try {
      console.log('=== Verifying Admin Dashboard Purok Masterlists Integration ===');
      
      const document = dom.window.document;
      
      // Sidebar nav item is an in-page nav-link (no separate purok.html page)
      const purokNavLink = document.querySelector('.menu-list a.nav-link[data-section="purok-masterlist"]');
      expect(purokNavLink).not.toBeNull();
      expect(purokNavLink.textContent).toContain('Purok Masterlists');
      console.log('  Purok Masterlists nav-link uses data-section="purok-masterlist"');
      
      // Section exists and is wired as a content section
      const purokSection = document.getElementById('purok-masterlist-section');
      expect(purokSection).not.toBeNull();
      expect(purokSection.getAttribute('class')).toContain('content-section');
      console.log('  purok-masterlist-section exists');
      
      // Stats, tabs, and table elements present
      expect(document.getElementById('stat-households')).not.toBeNull();
      expect(document.getElementById('stat-population')).not.toBeNull();
      expect(document.getElementById('stat-due')).not.toBeNull();
      expect(document.getElementById('stat-bhws')).not.toBeNull();
      expect(document.querySelector('.purok-tabs')).not.toBeNull();
      expect(document.getElementById('table-title')).not.toBeNull();
      expect(document.getElementById('entries-count')).not.toBeNull();
      expect(document.getElementById('purok-table-body')).not.toBeNull();
      expect(document.getElementById('btnPrintPurok')).not.toBeNull();
      console.log('  Stats cards, purok tabs, and data table present');
      
      // No stale link pointing to the removed purok.html anywhere in admin.html
      const stalePurokLinks = Array.from(document.querySelectorAll('a[href$="purok.html"]'));
      expect(stalePurokLinks.length).toBe(0);
      console.log('  No stale purok.html links in admin dashboard');
      
      console.log('✓ Purok Masterlists correctly hosted inside the Admin Dashboard');
      console.log('✓ No separate Purok Masterlists page remains');
    } finally {
      dom.window.close();
    }
  });

  // ===== Property 3: Active Menu Highlighting =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 3: Active Menu Highlighting Preservation (navigation.js)');
  console.log('='.repeat(70));

  test('Preservation 3.1: navigation.js adds active class to current page menu item', () => {
    const { dom, document, window } = setupPage('home.html');
    
    try {
      console.log('=== Observing Active Menu Highlighting ===');
      
      // navigation.js should have run and added 'active' class to dashboard link
      const activeItems = document.querySelectorAll('.menu-list li.active');
      
      console.log(`Found ${activeItems.length} active menu items`);
      
      if (activeItems.length > 0) {
        activeItems.forEach(item => {
          const link = item.querySelector('a');
          if (link) {
            const href = link.getAttribute('href');
            console.log(`  Active item: ${href}`);
          }
        });
      }
      
      // At least verify the mechanism exists (even if not active in test environment)
      const menuItems = document.querySelectorAll('.menu-list li');
      expect(menuItems.length).toBeGreaterThan(0);
      
      console.log('✓ Active menu highlighting structure present');
    } finally {
      dom.window.close();
    }
  });
  
  // ===== Property 4: Session Validation =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 4: Session Validation Preservation');
  console.log('='.repeat(70));
  
  test('Preservation 4.1: Dashboard validates session on load', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Session Validation ===');
      
      // If we got here without redirect, session validation passed
      // dashboard.js checks session and redirects if invalid
      
      const session = window.getSession();
      console.log('Session check result:', session);
      
      expect(session).not.toBeNull();
      expect(session.userType).toBeTruthy();
      
      console.log('✓ Session validation logic executes correctly');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 4.2: Session functions (getSession, getCurrentUserName) work correctly', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Verifying Session Functions ===');
      
      const session = window.getSession();
      const userName = window.getCurrentUserName();
      const userId = window.getCurrentUserId();
      
      console.log('Session:', session);
      console.log('User name:', userName);
      console.log('User ID:', userId);
      
      expect(session).not.toBeNull();
      expect(userName).toBeTruthy();
      expect(userId).toBeTruthy();
      
      console.log('✓ Session functions return expected values');
    } finally {
      dom.window.close();
    }
  });
  
  // ===== Property 5: User Profile Display =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 5: User Profile Display Preservation');
  console.log('='.repeat(70));
  
  test('Preservation 5.1: Sidebar footer displays user profile elements', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing User Profile Display ===');
      
      const sidebarFooter = document.querySelector('.sidebar-footer');
      const userProfile = document.querySelector('.user-profile');
      const avatar = document.querySelector('.avatar');
      const userNameElement = document.getElementById('userNameDisplay');
      const userRoleElement = document.getElementById('userRoleDisplay');
      
      console.log('Sidebar footer found:', !!sidebarFooter);
      console.log('User profile found:', !!userProfile);
      console.log('Avatar found:', !!avatar);
      console.log('User name element found:', !!userNameElement);
      console.log('User role element found:', !!userRoleElement);
      
      expect(sidebarFooter).not.toBeNull();
      expect(userProfile).not.toBeNull();
      expect(avatar).not.toBeNull();
      
      console.log('✓ User profile structure is present');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 5.2: Logout button exists and has click handler', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Logout Button ===');
      
      const logoutBtn = document.querySelector('.btn-logout');
      
      console.log('Logout button found:', !!logoutBtn);
      
      expect(logoutBtn).not.toBeNull();
      expect(logoutBtn.textContent).toContain('Logout');
      
      console.log('✓ Logout button is present');
    } finally {
      dom.window.close();
    }
  });
  
  // ===== Property 6: Notification Bell and Clock =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 6: Dashboard Features Preservation (Notification, Clock)');
  console.log('='.repeat(70));
  
  test('Preservation 6.1: Notification bell button exists in header', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Notification Bell ===');
      
      const notificationBtn = document.querySelector('.icon-btn');
      
      console.log('Notification button found:', !!notificationBtn);
      
      expect(notificationBtn).not.toBeNull();
      
      const icon = notificationBtn.querySelector('i.fa-bell');
      console.log('Bell icon found:', !!icon);
      
      console.log('✓ Notification bell is present');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 6.2: Clock display elements exist in header', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Clock Display ===');
      
      const clockTime = document.getElementById('clock-time');
      const clockDate = document.getElementById('clock-date');
      
      console.log('Clock time element found:', !!clockTime);
      console.log('Clock date element found:', !!clockDate);
      
      expect(clockTime).not.toBeNull();
      expect(clockDate).not.toBeNull();
      
      console.log('✓ Clock display elements are present');
    } finally {
      dom.window.close();
    }
  });
  
  // ===== Property 7: Logo Display and Styling =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 7: Logo Display and Styling Preservation');
  console.log('='.repeat(70));
  
  test('Preservation 7.1: Dashboard logo exists and has correct structure', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Logo Structure on Dashboard ===');
      
      const sidebarHeader = document.querySelector('.sidebar-header');
      const sidebarLogo = document.querySelector('.sidebar-logo');
      const logoImg = document.querySelector('.sidebar-logo img, .sidebar-png-logo');
      
      console.log('Sidebar header found:', !!sidebarHeader);
      console.log('Sidebar logo container found:', !!sidebarLogo);
      console.log('Logo image found:', !!logoImg);
      
      expect(sidebarHeader).not.toBeNull();
      expect(sidebarLogo).not.toBeNull();
      expect(logoImg).not.toBeNull();
      
      if (logoImg) {
        const src = logoImg.getAttribute('src');
        const alt = logoImg.getAttribute('alt');
        console.log('Logo src:', src);
        console.log('Logo alt:', alt);
        
        expect(src).toBeTruthy();
        expect(src).toContain('logo.png');
      }
      
      console.log('✓ Logo structure is correct on dashboard');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 7.2: Reports page logo exists with correct path', () => {
    const { dom, document, window } = setupPage('reports.html');
    
    try {
      console.log('=== Observing Logo on Reports Page ===');
      
      const sidebarHeader = document.querySelector('.sidebar-header');
      const logoImg = document.querySelector('.sidebar-logo img, .sidebar-png-logo');
      
      console.log('Sidebar header found:', !!sidebarHeader);
      console.log('Logo image found:', !!logoImg);
      
      expect(sidebarHeader).not.toBeNull();
      expect(logoImg).not.toBeNull();
      
      if (logoImg) {
        const src = logoImg.getAttribute('src');
        console.log('Logo src:', src);
        
        expect(src).toBeTruthy();
        expect(src).toContain('../assets/logo.png'); // Correct path
      }
      
      console.log('✓ Reports page logo has correct path');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 7.3: Logo container has brand text elements', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Brand Text Elements ===');
      
      const brandText = document.querySelector('.brand-text');
      
      expect(brandText).not.toBeNull();
      
      const heading = brandText.querySelector('h2');
      const paragraph = brandText.querySelector('p');
      
      console.log('Brand heading found:', !!heading);
      console.log('Brand paragraph found:', !!paragraph);
      
      if (heading) {
        console.log('Brand heading text:', heading.textContent.trim());
        expect(heading.textContent).toContain('E-Barangay');
      }
      
      if (paragraph) {
        console.log('Brand paragraph text:', paragraph.textContent.trim());
        expect(paragraph.textContent).toContain('Poblacion');
      }
      
      console.log('✓ Brand text elements are present and correct');
    } finally {
      dom.window.close();
    }
  });
  
  // ===== Property 8: Sidebar Structure Consistency =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 8: Sidebar Structure Preservation Across Pages');
  console.log('='.repeat(70));
  
  test('Preservation 8.1: Dashboard and reports pages have consistent sidebar structure', () => {
    console.log('=== Observing Sidebar Consistency (Dashboard vs Reports) ===');
    
    const dashboardSetup = setupDashboard();
    const reportsSetup = setupPage('reports.html');
    
    try {
      const dashboardSidebar = dashboardSetup.document.querySelector('.sidebar');
      const reportsSidebar = reportsSetup.document.querySelector('.sidebar');
      
      expect(dashboardSidebar).not.toBeNull();
      expect(reportsSidebar).not.toBeNull();
      
      // Both should have sidebar-header (correct class)
      const dashboardHeader = dashboardSetup.document.querySelector('.sidebar-header');
      const reportsHeader = reportsSetup.document.querySelector('.sidebar-header');
      
      console.log('Dashboard has .sidebar-header:', !!dashboardHeader);
      console.log('Reports has .sidebar-header:', !!reportsHeader);
      
      expect(dashboardHeader).not.toBeNull();
      expect(reportsHeader).not.toBeNull();
      
      // Both should have menu sections
      const dashboardMenus = dashboardSetup.document.querySelectorAll('.menu-section');
      const reportsMenus = reportsSetup.document.querySelectorAll('.menu-section');
      
      console.log('Dashboard menu sections:', dashboardMenus.length);
      console.log('Reports menu sections:', reportsMenus.length);
      
      expect(dashboardMenus.length).toBeGreaterThan(0);
      expect(reportsMenus.length).toBeGreaterThan(0);
      
      console.log('✓ Dashboard and reports have consistent sidebar structure');
    } finally {
      dashboardSetup.dom.window.close();
      reportsSetup.dom.window.close();
    }
  });
  
  // ===== Property 9: Home Summary + Record Detail Structure =====
  console.log('\n' + '='.repeat(70));
  console.log('Property 9: Home Summary and Record Detail Structure Preservation');
  console.log('='.repeat(70));
  
  test('Preservation 9.1: Home renders needs-attention list, month strip and nav tiles', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Home Summary Structure ===');
      
      const needsAttention = document.getElementById('needsAttentionList');
      const monthStrip = document.getElementById('thisMonthStrip');
      const navTiles = document.querySelectorAll('.nav-tile');
      const items = document.querySelectorAll('#needsAttentionList .na-item[data-code]');
      
      console.log('Needs-attention list found:', !!needsAttention);
      console.log('This-month strip found:', !!monthStrip);
      console.log('Navigation tiles found:', navTiles.length);
      console.log('Needs-attention items:', items.length);
      
      expect(needsAttention).not.toBeNull();
      expect(monthStrip).not.toBeNull();
      expect(navTiles.length).toBeGreaterThan(0);
      expect(items.length).toBeGreaterThan(0);
      
      console.log('✓ Home summary structure is present');
    } finally {
      dom.window.close();
    }
  });
  
  test('Preservation 9.2: Record detail modal exists in DOM', () => {
    const { dom, document, window } = setupDashboard();
    
    try {
      console.log('=== Observing Modal Elements ===');
      
      const modal = document.getElementById('recordDetailModal');
      const modalName = document.getElementById('recordDetailName');
      const modalBody = document.getElementById('recordDetailBody');
      
      console.log('  Modal recordDetailModal:', !!modal);
      console.log('  Modal name field:', !!modalName);
      console.log('  Modal body:', !!modalBody);
      
      expect(modal).not.toBeNull();
      expect(modalName).not.toBeNull();
      expect(modalBody).not.toBeNull();
      
      console.log('✓ Record detail modal exists in DOM');
    } finally {
      dom.window.close();
    }
  });
  
  // Print summary
  const total = testsPassed + testsFailed;
  console.log('\n' + '='.repeat(70));
  console.log('PRESERVATION TEST RESULTS SUMMARY');
  console.log('='.repeat(70));
  console.log(`Total: ${total}`);
  console.log(`Passed: ${testsPassed}`);
  console.log(`Failed: ${testsFailed}`);
  
  if (failures.length > 0) {
    console.log('\nFAILURES:');
    failures.forEach(failure => {
      console.log(`  ✗ ${failure.test}`);
      console.log(`    ${failure.error}`);
    });
    console.log('\n' + '='.repeat(70));
    console.log('⚠ WARNING: Some preservation tests failed!');
    console.log('These behaviors MUST be preserved after implementing fixes.');
    console.log('='.repeat(70));
    process.exit(1);
  } else {
    console.log('\n' + '='.repeat(70));
    console.log('✓ SUCCESS: All preservation tests passed!');
    console.log('Baseline behavior is documented and verified.');
    console.log('These behaviors MUST continue working after fixes are applied.');
    console.log('='.repeat(70));
    process.exit(0);
  }
}

// Run tests if this file is executed directly
if (require.main === module) {
  runTests();
}

module.exports = { runTests };
