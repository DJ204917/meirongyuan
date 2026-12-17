const { rolePage, staffGet, staffPost } = require('../../services/session');
const { getFollowups, recordFollowup, notifyFollowup, getOrders } = require('../../services/staff-store');
const { isLiveStaff, asOrder, asReminder } = require('../../services/live-staff');

const filters = [
  { id: 'due', label: '到期提醒' }, { id: 'birthday', label: '生日' }, { id: 'card', label: '次卡余额' }, { id: 'appointment', label: '到店预约' }
];

Page(rolePage('staff', {
  data: { tab: 'followups', filter: '', filters, items: [], appointments: [], highlight: '', error: '', loading: false },
  onLoad(options) {
    const appointments = options.mode === 'appointments';
    if (appointments) wx.setNavigationBarTitle({ title: '预约安排' });
    this.setData({ tab: appointments ? 'appointments' : 'followups', highlight: options.entry || '' });
  },
  onShow() { return this.refresh(); },
  async refresh() {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const visits = this.data.tab === 'appointments';
      if (!isLiveStaff()) {
        this.all = getFollowups().filter(item => !item.result);
        const monday = new Date();
        monday.setHours(0, 0, 0, 0);
        monday.setDate(monday.getDate() - (monday.getDay() + 6) % 7);
        const contacted = new Set(getFollowups().filter(i => i.result?.action === 'contacted' && i.result.time >= monday.getTime()).map(i => i.memberId));
        this.setData({ week: { contacted: contacted.size }, appointments: getOrders().filter(order => order.status !== 'completed') });
      } else {
        let page = 1;
        const all = [];
        let result;
        do {
          result = await staffGet(visits ? '/orders' : '/reminders', { page, view: visits ? 'pending-visit' : 'pending' });
          if (result.week) {
            const week = result.week;
            week.rate = week.contacted ? Math.round(100 * week.visits / week.contacted) + '%' : '—';
            this.setData({ week });
          }
          all.push(...result.rows.map(visits ? asOrder : asReminder));
          page++;
        } while (result.has_more);
        if (visits) this.setData({ appointments: all });
        else this.all = all;
      }
      if (!visits) this.showItems();
    } catch (e) { this.setData({ error: e.message }); }
    finally { this.setData({ loading: false }); }
  },
  showItems() {
    const { filter, highlight } = this.data;
    const items = this.all.filter(row => !filter || row.type === filter);
    items.sort((a, b) => Number(b.id === highlight) - Number(a.id === highlight));
    this.setData({ items, filters: filters.map(f => ({ ...f, count: this.all.filter(row => row.type === f.id).length })) });
  },
  changeFilter(event) {
    const id = event.currentTarget.dataset.id;
    this.setData({ filter: this.data.filter === id ? '' : id, highlight: '' });
    this.showItems();
  },
  async notify(event) {
    return this.sendNotify(event.currentTarget.dataset.id);
  },
  async sendNotify(id) {
    if (this.sending) return;
    this.sending = true;
    try {
      if (isLiveStaff()) await staffPost('/reminders/' + id + '/notify', {});
      else notifyFollowup(id);
      wx.showToast({ title: '已发送应用内提醒', icon: 'none' });
      return this.refresh();
    } catch (error) {
      wx.showToast({ title: error.message || '发送失败，请重试', icon: 'none' });
    } finally {
      this.sending = false;
    }
  },
  log(event) {
    const { id, action } = event.currentTarget.dataset;
    const contacted = action === 'contacted';
    wx.showModal({
      title: contacted ? '记录已联系' : '忽略此提醒',
      editable: contacted, placeholderText: '可填写顾客反馈或约定时间',
      content: contacted ? '' : '忽略后，此提醒会从待处理列表移除。',
      success: async ({ confirm, content }) => {
        if (!confirm) return;
        try {
          if (isLiveStaff()) await staffPost('/reminders/' + id + '/done', { status: contacted ? 1 : 2, note: contacted ? (content || '').trim() : '' });
          else recordFollowup(id, action, content || '');
          this.refresh();
        } catch (error) {
          wx.showToast({ title: error.message || '记录失败，请重试', icon: 'none' });
        }
      }
    });
  }
}));
