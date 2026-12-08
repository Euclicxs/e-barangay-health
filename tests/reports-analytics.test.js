const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

async function buildHarness() {
  const html = fs.readFileSync(path.join(__dirname, '../html/reports.html'), 'utf8');
  const dom = new JSDOM(html, { url: 'http://localhost/' });
  const { window } = dom;
  const domReady = new Promise((resolve) => {
    window.document.addEventListener('DOMContentLoaded', resolve, { once: true });
  });
  let mode = 'failure';
  const charts = [];
  const activeCharts = new WeakMap();
  let analyticsRequestCount = 0;
  let lastDrilldownUrl = '';
  let resolveAppDataReady;
  const appDataReady = new Promise((resolve) => {
    resolveAppDataReady = resolve;
  });

  window.HTMLCanvasElement.prototype.getContext = () => ({});
  window.URL.createObjectURL = () => 'blob:test';
  window.URL.revokeObjectURL = () => {};
  window.HTMLAnchorElement.prototype.click = () => {};
  window.console.log = () => {};
  window.getSession = () => ({
    userType: 'bhw',
    userName: 'Test BHW',
    userId: 'bhw01',
    expiresAt: Date.now() + 60_000
  });
  window.getCurrentUserName = () => 'Test BHW';
  window.getCurrentUserId = () => 'bhw01';
  window.clearSession = () => Promise.resolve();
  window.validateSession = () => true;
  window.AppData = {
    ready: appDataReady,
    refresh: () => Promise.resolve()
  };
  window.ApiClient = {
    get(url) {
      if (url === '/auth/me') return Promise.resolve({ user: { role: 'bhw' } });
      if (url === '/puroks') return Promise.resolve([]);
      if (url.indexOf('/analytics/') === 0) analyticsRequestCount++;
      if (url.indexOf('/analytics/') === 0 && mode === 'failure') {
        return Promise.reject(new Error('test analytics failure'));
      }
      if (url.indexOf('/analytics/') !== 0) return Promise.resolve({});

      const hasData = mode === 'data';
      if (url.indexOf('/analytics/overview') === 0) {
        return Promise.resolve({ totals: { patients: hasData ? 4 : 0 } });
      }
      if (url.indexOf('/analytics/puroks') === 0) {
        return Promise.resolve({
          puroks: hasData ? [{ id: 11, name: 'North', patients: 4, households: 12 }] : []
        });
      }
      if (url.indexOf('/analytics/immunization') === 0) {
        return Promise.resolve({
          status: {},
          coverage: hasData
            ? [{
              purok_id: 11,
              purok: 'North',
              eligible_children: 2,
              completed_children: 2,
              coverage_pct: 100,
              fully_covered_children: 1,
              fully_coverage_pct: 50
            }]
            : []
        });
      }
      if (url.indexOf('/analytics/drilldown') === 0) {
        lastDrilldownUrl = url;
        return Promise.resolve({
          title: 'Test drilldown',
          columns: ['full_name'],
          rows: [{ full_name: 'Child One' }],
          summary: [{ label: 'Rows', value: 1 }]
        });
      }
      if (url.indexOf('/analytics/maternal') === 0) {
        return Promise.resolve({ activity: [], status: {} });
      }
      if (url.indexOf('/analytics/blood-pressure') === 0) {
        return Promise.resolve({ monthly: [], by_purok: [] });
      }
      if (url.indexOf('/analytics/animal-bite') === 0) {
        return Promise.resolve({ monthly: [], referral_status: [] });
      }
      if (url.indexOf('/analytics/bhw-workload') === 0) {
        return Promise.resolve({ workload: [] });
      }
      if (url.indexOf('/analytics/prescriptive') === 0) {
        return Promise.resolve({ recommendations: [] });
      }
      return Promise.resolve({});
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
      destroy() {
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
  new vm.Script(fs.readFileSync(path.join(__dirname, '../js/reports.js'), 'utf8')).runInContext(context);
  await domReady;
  await new Promise((resolve) => setTimeout(resolve, 0));

  return {
    dom,
    window,
    charts,
    resolveAppDataReady,
    analyticsRequestCount() {
      return analyticsRequestCount;
    },
    lastDrilldownUrl() {
      return lastDrilldownUrl;
    },
    setMode(value) {
      mode = value;
    },
    async refresh() {
      const filter = window.document.getElementById('analyticsPurok');
      filter.dispatchEvent(new window.Event('change', { bubbles: true }));
      await new Promise((resolve) => setTimeout(resolve, 0));
    }
  };
}

async function runTests() {
  const harness = await buildHarness();
  try {
    const { document } = harness.window;
    if (harness.analyticsRequestCount() !== 0) {
      throw new Error('Analytics requests should wait until the API-backed dataset is ready.');
    }
    harness.resolveAppDataReady();
    await new Promise((resolve) => setTimeout(resolve, 0));

    const kpis = document.getElementById('analyticsKpiRow');
    if (!kpis.textContent.includes('Unable to load analytics: test analytics failure')) {
      throw new Error('Failed analytics requests should show an explicit error.');
    }
    if (document.getElementById('legacyReportsCards')) {
      throw new Error('Legacy system-dataset report cards should be removed from the Reports page.');
    }
    if (document.getElementById('filter-date-display').value !== 'All time'
      || document.getElementById('active-period-tag').textContent !== 'All time Health Report') {
      throw new Error('The displayed report period should match the default all-time analytics filter.');
    }

    const exportRequestCount = harness.analyticsRequestCount();
    document.getElementById('exportDatabaseReport').click();
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (document.getElementById('analyticsPeriod').value !== 'all'
      || harness.analyticsRequestCount() !== exportRequestCount) {
      throw new Error('Exporting a database report should not change or reload the analytics period.');
    }

    const requestCount = harness.analyticsRequestCount();
    const period = document.getElementById('analyticsPeriod');
    period.value = 'custom';
    period.dispatchEvent(new harness.window.Event('change', { bubbles: true }));
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (!kpis.textContent.includes('Choose both a start and end date')) {
      throw new Error('Incomplete custom ranges should show a clear input prompt.');
    }
    if (harness.analyticsRequestCount() !== requestCount) {
      throw new Error('Incomplete custom ranges should not send invalid API requests.');
    }

    harness.setMode('empty');
    period.value = 'all';
    period.dispatchEvent(new harness.window.Event('change', { bubbles: true }));
    await new Promise((resolve) => setTimeout(resolve, 0));
    const chartCard = document.getElementById('purokBarChart').closest('.chart-card');
    if (!chartCard.querySelector('.empty-state')) {
      throw new Error('A successful empty response should show the chart empty state.');
    }

    harness.setMode('data');
    await harness.refresh();
    if (chartCard.querySelector('.empty-state')) {
      throw new Error('Returning chart data should remove the stale empty state.');
    }
    if (!kpis.textContent.includes('current overdue records (all dates)')) {
      throw new Error('The overdue KPI should be labeled as a current all-date snapshot.');
    }
    if (document.getElementById('purokBarChart').style.display === 'none') {
      throw new Error('Returning chart data should make the chart visible.');
    }
    const renderedPurokCharts = harness.charts.filter((chart) => chart.canvas && chart.canvas.id === 'purokBarChart');
    if (renderedPurokCharts.length !== 1) {
      throw new Error(`Expected one rendered Purok chart after recovery, got ${renderedPurokCharts.length}.`);
    }

    // Clicking a Purok bar opens the database drill-down for that Purok.
    renderedPurokCharts[0].config.options.onClick({}, [{ index: 0 }]);
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (!harness.lastDrilldownUrl().includes('dimension=purok_patients')
      || !harness.lastDrilldownUrl().includes('key=11')) {
      throw new Error(`Purok chart click should request patient drill-down, got ${harness.lastDrilldownUrl()}`);
    }
    if (!document.getElementById('analyticsDrilldownTitle').textContent.includes('Test drilldown')
      || !document.getElementById('analyticsDrilldownTable').textContent.includes('Child One')) {
      throw new Error('The drill-down modal should render the returned database rows.');
    }
    document.querySelector('[data-drilldown-close]').click();

    // The vaccination coverage chart must be rendered and clickable.
    const vaccinationCharts = harness.charts.filter((chart) => chart.canvas && chart.canvas.id === 'vaccinationCoverageChart');
    if (vaccinationCharts.length !== 1) {
      throw new Error(`Expected one rendered vaccination coverage chart, got ${vaccinationCharts.length}.`);
    }
    vaccinationCharts[0].config.options.onClick({}, [{ index: 0 }]);
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (!harness.lastDrilldownUrl().includes('dimension=immunization_coverage')
      || !harness.lastDrilldownUrl().includes('key=11')) {
      throw new Error(`Vaccination chart click should request child-level coverage, got ${harness.lastDrilldownUrl()}`);
    }
    document.querySelector('[data-drilldown-close]').click();

    const today = new Date();
    const currentMonthStart = new Date(today.getFullYear(), today.getMonth(), 1);
    const currentMonthEnd = new Date(today.getFullYear(), today.getMonth() + 1, 0);
    const dateInputValue = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    const currentMonthButton = document.querySelector('.filter-quick-btns [data-month-offset="0"]');
    currentMonthButton.click();
    await new Promise((resolve) => setTimeout(resolve, 0));
    if (period.value !== 'custom'
      || document.getElementById('analyticsStart').value !== dateInputValue(currentMonthStart)
      || document.getElementById('analyticsEnd').value !== dateInputValue(currentMonthEnd)) {
      throw new Error('The current-month shortcut should use the current calendar month.');
    }
    if (document.getElementById('filter-date-display').value
      !== currentMonthStart.toLocaleDateString(undefined, { month: 'long', year: 'numeric' })) {
      throw new Error('The quick-month shortcut should display the selected month and year.');
    }

    console.log('PASS: analytics errors and chart empty-to-data recovery');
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
