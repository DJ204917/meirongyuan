const { rolePage, staffGet } = require('../../services/session');
const { getDashboard, stores, changeStore } = require('../../services/staff-store');
const { isLiveStaff } = require('../../services/live-staff');

function graph(points) {
  const values = points.map(p => Number(p.value ?? p.percent ?? 0));
  if (values.length === 1) values.unshift(values[0]);
  const max = Math.max(1, ...values);
  const heights = values.map(v => Math.round(6 + 84 * v / max));
  return heights.slice(1).map((height, i) => {
    const left = 100 - heights[i], right = 100 - height;
    return { id: i, fill: 'polygon(0 ' + left + '%,100% ' + right + '%,100% 100%,0 100%)',
      line: 'polygon(0 ' + left + '%,100% ' + right + '%,100% ' + (right + 3) + '%,0 ' + (left + 3) + '%)' };
  });
}

function decorate(d) {
  const peak = Math.max(1, ...d.sales.map(item => Number(item.count)));
  const amount = Number(d.amount).toFixed(2).replace(/\.00$/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  return { ...d, amount, sales: d.sales.map(item => ({ ...item, width: Math.round(100 * item.count / peak) })),
    start: d.chart[0]?.label || '', end: d.chart[d.chart.length - 1]?.label || '', graph: d.chart.length ? graph(d.chart) : '' };
}

Page(rolePage('staff', {
  data: { range: 'month', ranges: ['本月', '今日'], dashboard: null, stores: [], loading: false, error: '' },
  onShow() { return this.refresh(); },
  rangeChange(e) {
    this.setData({ range: Number(e.detail.value) ? 'today' : 'month' });
    return this.refresh();
  },
  switchStore(e) {
    const store = this.data.stores[e.detail.value];
    if (isLiveStaff()) this.storeId = Number(store.id);
    else changeStore(store.id);
    return this.refresh();
  },
  async refresh() {
    const range = this.data.range;
    const serial = this.serial = (this.serial || 0) + 1;
    this.setData({ loading: true, error: '' });
    try {
      let list = stores;
      let d;
      if (isLiveStaff()) {
        const params = this.storeId === 0 ? { all: 1 } : this.storeId ? { store_id: this.storeId } : {};
        const result = await staffGet('/dashboard', { range, ...params });
        if (this.serial !== serial) return;
        const { report, store } = result;
        list = result.stores;
        const m = report.metrics;
        const turnover = report.turnover;
        const amount = turnover ? turnover.paid_amount : m.revenue;
        const orders = turnover ? Number(turnover.paid_orders) : Number(m.visits);
        d = { store: { ...store, newMembers: m.new_members ?? null }, date: report.to, amount, visits: m.visits,
          verified: m.revenue, hasTurnover: Boolean(turnover),
          average: orders ? (Number(amount) / orders).toFixed(2) : '0.00',
          sales: report.sales.map(row => ({ name: row.project_name, count: row.count })),
          hasStoreAssets: m.card_balance != null, balance: m.card_balance ?? 0, remaining: m.card_times ?? 0,
          chart: report.trend, growth: report.growth == null ? '' : (report.growth < 0 ? '↓ ' : '↑ ') + Math.abs(report.growth) + '%' };
      } else d = { ...getDashboard(range), hasStoreAssets: true };
      this.setData({ dashboard: decorate(d), stores: list, storeIndex: list.findIndex(item => item.id === d.store.id),
        period: range === 'today' ? '今日 · ' + d.date.slice(5) : '本月 · ' + Number(d.date.slice(5, 7)) + ' 月' });
    } catch (e) {
      if (serial === this.serial) this.setData({ error: e.message, dashboard: null });
    } finally {
      if (serial === this.serial) this.setData({ loading: false });
    }
  },
}));
