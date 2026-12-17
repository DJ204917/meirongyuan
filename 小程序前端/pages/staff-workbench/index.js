const { rolePage, chooseRole, selectStaffStore, staffGet } = require('../../services/session');
const { stores, changeStore, getDashboard, getFollowups, getOrders } = require('../../services/staff-store');
const { isLiveStaff, asOrder, loadWorkbench } = require('../../services/live-staff');

const orderView = item => ({ ...item, time: item.createdText.slice(11, 16), paid: item.status === 'paid' || item.status === 1 });

Page(rolePage('staff', {
  data: { dashboard: null, stores: [], pending: 0, orders: [], orderCount: 0, showAll: false,
    loading: false, error: '', canVerify: true, canReport: true, canConfig: true },
  onShow() { return this.refresh(); },
  async refresh() {
    const serial = this.serial = (this.serial || 0) + 1;
    this.setData({ loading: true, error: '', showAll: false, hasMore: false });
    try {
      let data;
      if (isLiveStaff()) {
        data = await loadWorkbench();
        if (this.serial !== serial) return;
        selectStaffStore(data.store.id);
        this.allOrders = data.orders.map(asOrder);
      } else {
        const d = getDashboard('today');
        const reminders = getFollowups().filter(row => !row.result);
        const orders = getOrders();
        this.allOrders = orders.filter(row => row.createdText.startsWith(d.date));
        data = { stores, store: d.store, staff: d.store.operator, role: '店长', date: d.date,
          metrics: { revenue: d.verified, visits: d.visits, new_members: d.store.newMembers },
          pending: reminders.length, order_count: this.allOrders.length,
          waiting: orders.filter(row => row.status !== 'completed').length, can_verify: true, can_report: true, can_config: true };
      }
      const [, month, day] = data.date.split('-');
      this.setData({
        amountSize: Math.min(44, Math.floor(362 / (1 + String(data.metrics?.revenue || 0).length))),
        brand: data.brand || '糖块美学', stores: data.stores, storeIndex: data.stores.findIndex(s => s.id === data.store.id),
        dashboard: { store: { ...data.store, operator: data.staff, newMembers: data.metrics?.new_members ?? null },
          role: data.role, amount: data.metrics?.revenue || '0.00', visits: data.metrics?.visits || 0 },
        dateLabel: Number(month) + ' 月 ' + Number(day) + ' 日', waiting: data.waiting,
        canVerify: data.can_verify, canReport: data.can_report, canConfig: data.can_config,
        orders: this.allOrders.slice(0, 3).map(orderView), orderCount: data.order_count, pending: data.pending,
      });
    } catch (error) {
      if (serial === this.serial) this.setData({ dashboard: null, error: error.message });
    } finally {
      if (serial === this.serial) this.setData({ loading: false });
    }
  },
  switchStore(event) {
    const store = this.data.stores[event.detail.value];
    if (isLiveStaff()) selectStaffStore(store.id);
    else changeStore(store.id);
    this.setData({ dashboard: null });
    return this.refresh();
  },
  showOrders() {
    const showAll = !this.data.showAll;
    this.setData({ showAll, orders: (showAll ? this.allOrders : this.allOrders.slice(0, 3)).map(orderView),
      hasMore: showAll && this.allOrders.length < this.data.orderCount });
  },
  async moreOrders() {
    if (this.fetching) return;
    this.fetching = true;
    const serial = this.serial;
    try {
      const result = await staffGet('/orders', { view: 'today', page: 1 + Math.floor(this.allOrders.length / 20) });
      if (serial !== this.serial) return;
      this.allOrders.push(...result.rows.map(asOrder));
      if (this.data.showAll) this.setData({ orders: this.allOrders.map(orderView), hasMore: result.has_more });
    } catch (e) { wx.showToast({ title: e.message, icon: 'none' }); }
    finally { this.fetching = false; }
  },
  openMine() {
    const items = [];
    if (this.data.canReport) items.push(['数据看板', 'dashboard']);
    if (this.data.canConfig) items.push(['配置中心', 'settings']);
    items.push(['切换登录角色', '']);
    wx.showActionSheet({ itemList: items.map(row => row[0]), success: ({ tapIndex }) => {
      const page = items[tapIndex][1];
      if (page) wx.navigateTo({ url: '/pages/staff-' + page + '/index' });
      else chooseRole();
    } });
  },
  switchRole() { chooseRole(); },
}));
