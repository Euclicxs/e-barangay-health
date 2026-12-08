/**
 * Admin Reports refresh lifecycle test.
 *
 * The admin shell starts on User Management, so the Reports section and its
 * canvases are hidden. Charts must not be created until the section is
 * visible, then refresh exactly once when the section or the Report & Exports
 * tab becomes active again.
 */

const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

async function buildHarness() {
  const html = fs.readFileSync(path.join(__dirname, '../html/admin.html'), 'utf8');
  const dom = new JSDOM(html, { url: 'http://localhost/html/admin.html' });
  const { window } = dom;
  const domReady = new Promise((resolve) => {
    window.document.addEventListener('DOMContentLoaded', resolve, { once: true });
  });
  const charts = [];
  const activeCharts = new WeakMap();
  let analyticsRequests = 0;

  window.HTMLCanvasElement.prototype.getContext = () => ({});
  window.URL.createObjectURL = () => 'blob:test';
  window.URL.revokeObjectURL = () => {};
  window.HTMLAnchorElement.prototype.click = () => {};
  window.alert = () => {};
  window.console.log = () => {};
  window.console.error = () => {};
  window.getSession = () => ({
    userType: 'admin',
    userName: 'System Administrator',
    userId: 'admin01',
    firstName: 'System',
    lastName: 'Administrator',
    middleInitial: '',
    expiresAt: Date.now() + 60_000
  });
  window.getCurrentUserName = () => 'System Administrator';
  window.getCurrentUserId = () => 'admin01';
  window.clearSession = () => {};
  window.validateSession = () => true;
  window.AppData = {
    ready: Promise.resolve(),
    refresh: () => Promise.resolve()
  };
  window.ApiClient = {
    get(url) {
      if (url === '/auth/me') return Promise.resolve({ user: { role: 'admin' } });
      if (url.indexOf('/analytics/') === 0) analyticsRequests++;
      if (url === '/puroks') return Promise.resolve([{ id: 1, name: 'Acacia' }]);
      if (url.indexOf('/analytics/overview') === 0) {
        return Promise.resolve({
          totals: {
            patients: 1,
            children: 1,
            maternal_records: 1,
            immunization_records: 1,
            bp_records: 1,
            animal_bite_cases: 1,
            referrals: 1,
            overdue_records: 0
          }
        });
      }
      if (url.indexOf('/analytics/puroks') === 0) {
        return Promise.resolve({
          puroks: [{ id: 1, name: 'Acacia', patients: 1, households: 1 }]
        });
      }
      if (url.indexOf('/analytics/immunization') === 0) {
        return Promise.resolve({
          status: { completed: 1 },
          coverage: [{
            purok_id: 1,
            purok: 'Acacia',
            eligible_children: 1,
            completed_children: 1,
            coverage_pct: 100,
            fully_covered_children: 1,
            fully_coverage_pct: 100
          }]
        });
      }
      if (url.indexOf('/analytics/maternal') === 0) {
        return Promise.resolve({
          activity: [{ month: '2026-01', count: 1 }],
          status: { completed: 1 },
          coverage: []
        });
      }
      if (url.indexOf('/analytics/blood-pressure') === 0) {
        return Promise.resolve({
          monthly: [{ month: '2026-01', count: 1 }],
          by_purok: [{ purok_id: 1, name: 'Acacia', count: 1 }]
        });
      }
      if (url.indexOf('/analytics/animal-bite') === 0) {
        return Promise.resolve({
          monthly: [{ month: '2026-01', count: 1 }],
          referral_status: [{ status: 'Pending', count: 1 }]
        });
      }
      if (url.indexOf('/analytics/bhw-workload') === 0) {
        return Promise.resolve({ workload: [{ id: 1, name: 'BHW', workload_score: 1 }] });
      }
      if (url.indexOf('/analytics/prescriptive') === 0) {
        return Promise.resolve({ recommendations: [] });
      }
      if (url.indexOf('/analytics/drilldown') === 0) {
        return Promise.resolve({
          title: 'Test drilldown',
          columns: ['full_name'],
          rows: [{ full_name: 'Child One' }],
          summary: []
        });
      }
      return Promise.resolve([]);
    },
    errorMessage(error) {
      return error.message;
    }
  };
  window.Chart = function (canvas, config) {
    if (canvas && activeCharts.has(canvas)) {
      throw new Error('A chart is already active on this canvas.');
    }
    const chart = {
      canvas,
      config,
      destroyed: false,
      destroy() {
        chart.destroyed = true;
        if (canvas) activeCharts.delete(canvas);
      }
    };
    if (canvas) activeCharts.set(canvas, chart);
    charts.push(chart);
    return chart;
  };

  const context = vm.createContext(window);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/purok-data.js'), 'utf8')).runInContext(context);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/html-utils.js'), 'utf8')).runInContext(context);
  window.BHW_CREDENTIALS = [];
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/admin.js'), 'utf8')).runInContext(context);
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/reports.js'), 'utf8')).runInContext(context);

  await domReady;
  await tick();
  await tick();

  return {
    dom,
    window,
    charts,
    analyticsRequests() {
      return analyticsRequests;
    },
    serverCharts() {
      return charts.filter((chart) => chart.canvas && chart.canvas.id === 'reportsPurokBarChart');
    }
  };
}

async function runTests() {
  const harness = await buildHarness();
  try {
    const { document } = harness.window;
    const section = document.getElementById('data-analytics-section');
    if (section.classList.contains('active')) {
      throw new Error('The Reports section should start hidden in the admin shell.');
    }
    if (harness.serverCharts().length !== 0) {
      throw new Error('Server charts must not be created while the Reports section is hidden.');
    }

    document.querySelector('a.nav-link[data-section="data-analytics"]')
      .dispatchEvent(new harness.window.MouseEvent('click', { bubbles: true, cancelable: true, view: harness.window }));
    await tick();
    await tick();
    await tick();

    if (!section.classList.contains('active')) {
      throw new Error('Clicking the Reports nav item should activate the Reports section.');
    }
    if (harness.serverCharts().length !== 1) {
      throw new Error(`Opening Reports should render one Purok chart, got ${harness.serverCharts().length}. active=${section.classList.contains('active')} reportsHidden=${document.querySelector('[data-reports-panel="reports"]').hidden} analyticsRequests=${harness.analyticsRequests()}`);
    }
    const firstServerChart = harness.serverCharts()[0];

    document.querySelector('[data-reports-tab="analytics"]')
      .dispatchEvent(new harness.window.MouseEvent('click', { bubbles: true, cancelable: true, view: harness.window }));
    await tick();
    await tick();

    if (harness.serverCharts().length !== 1) {
      throw new Error('Switching to Analytics should not create another server chart.');
    }
    if (!document.querySelector('[data-reports-panel="reports"]').hidden) {
      throw new Error('The Report & Exports panel should be hidden on the Analytics tab.');
    }

    document.querySelector('[data-reports-tab="reports"]')
      .dispatchEvent(new harness.window.MouseEvent('click', { bubbles: true, cancelable: true, view: harness.window }));
    await tick();
    await tick();
    await tick();

    if (harness.serverCharts().length !== 2) {
      throw new Error(`Returning to Report & Exports should refresh the Purok chart once, got ${harness.serverCharts().length}.`);
    }
    if (!firstServerChart.destroyed) {
      throw new Error('Refreshing the report charts should destroy the previous chart instance.');
    }
    if (harness.serverCharts()[1].destroyed) {
      throw new Error('The refreshed Purok chart should stay active.');
    }

    console.log('PASS: admin reports charts wait for a visible section and refresh on tab changes');
  } finally {
    harness.dom.window.close();
  }
}

if (require.main === module) {
  runTests().catch((error) => {
    console.error('FAIL:', error.message);
    process.exitCode = 1;
  });
}

module.exports = { runTests };
