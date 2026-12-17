const { rolePage } = require('../../services/session');
const { fetchMessages, readMessage } = require('../../services/messages');
const { dateText } = require('../../services/member');

Page(rolePage('customer', {
  data: { items: [], loading: true, error: '' },
  onShow() { return this.refresh(); },
  onPullDownRefresh() { return this.refresh().finally(() => wx.stopPullDownRefresh()); },
  async refresh() {
    this.setData({ loading: true, error: '' });
    try {
      const { messages } = await fetchMessages();
      this.setData({ items: messages.map(row => ({ ...row,
        timeText: row.created_at ? row.created_at.slice(0, 16) : dateText(row.time) })) });
    } catch (error) {
      this.setData({ error: error.message });
    } finally {
      this.setData({ loading: false });
    }
  },
  async open(event) {
    const id = event.currentTarget.dataset.id;
    const item = this.data.items.find(row => String(row.id) === String(id));
    if (!item || item.read) return;
    try {
      await readMessage(id);
      return this.refresh();
    } catch (error) {
      wx.showToast({ title: error.message || '标记失败，请重试', icon: 'none' });
    }
  }
}));