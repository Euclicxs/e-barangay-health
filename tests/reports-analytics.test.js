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

  window.HTMLCanvasElement.prototype.getContext = () => ({});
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
    ready: Promise.resolve(),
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
          puroks: hasData ? [{ name: 'North', patients: 4, households: 12 }] : []
        });
      }
      if (url.indexOf('/analytics/immunization') === 0) {
        return Promise.resolve({ status: {}, coverage: [] });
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
    analyticsRequestCount() {
      return analyticsRequestCount;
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
    const kpis = document.getElementById('analyticsKpiRow');
    if (!kpis.textContent.includes('Unable to load analytics: test analytics failure')) {
      throw new Error('Failed analytics requests should show an explicit error.');
    }
    if (!document.getElementById('legacyReportsCards').hidden) {
      throw new Error('Legacy fixture-backed report cards should stay hidden when API data is unavailable.');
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
