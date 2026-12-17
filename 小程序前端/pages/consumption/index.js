const { rolePage, isPreview, customerGet } = require('../../services/session');
const { listConsumption } = require('../../services/member');

Page(rolePage('customer', {
  data: { items: [], preview: false, loading: false, error: '', page: 1, hasMore: false },
  onShow() {
    const preview = isPreview();
    this.setData({ preview });
    if (preview) return this.setData({ items: listConsumption() });
    return this.load();
  },
  async load(page = 1) {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const data = await customerGet('/member/consumption', { page });
      const items = data.items.map(asConsumption);
      this.setData({ items: page === 1 ? items : this.data.items.concat(items), page, hasMore: data.has_more });
    } catch (error) {
      this.setData({ error: error.message });
    } finally {
      this.setData({ loading: false });
    }
  },
  retry() { return this.load(); },
  more() { if (this.data.hasMore) return this.load(this.data.page + 1); },
}));

function asConsumption(row) {
  return {
    id: String(row.id), name: row.project_name || '护理服务', time: row.verified_at, staff: row.staff_name || '门店服务',
    store: row.store_name, change: row.times ? '扣 ' + row.times + ' 次' : '¥' + row.amount,
  };
}
