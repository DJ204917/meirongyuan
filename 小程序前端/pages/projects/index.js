const { rolePage } = require('../../services/session');
const { getCatalog, getCategory, getDirections } = require('../../services/catalog');
const { fetchHome } = require('../../services/home');
const { fetchCategory, isLiveCustomer } = require('../../services/live-catalog');

Page(rolePage('customer', {
  data: { categories: [], activeId: '', directions: [], guideUrl: '', loading: true, error: '' },
  async onShow() {
    return this.loadCategories();
  },
  onUnload() { this.closed = true; },
  async loadCategories() {
    this.setData({ loading: true, error: '' });
    try {
      const categories = isLiveCustomer()
        ? (await fetchHome()).categories.filter(row => [1, 2].includes(Number(row.top)))
          .map(row => ({ id: Number(row.top) === 1 ? 'face' : 'body', name: row.name }))
        : getCatalog().categories;
      if (this.closed) return;
      this.setData({ categories, loading: false });
      const id = categories.some(c => c.id === this.data.activeId) ? this.data.activeId : categories[0]?.id;
      if (!id) this.setData({ activeId: '', directions: [], guideUrl: '' });
      if (id) return this.showCategory(id);
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message, loading: false });
    }
  },

  selectCategory(event) {
    const id = event.currentTarget.dataset.id;
    if (id !== this.data.activeId) return this.showCategory(id);
  },

  async showCategory(id) {
    if (!getCategory(id)) return;
    const requestId = this.requestId = (this.requestId || 0) + 1;
    this.setData({ activeId: id, loading: true, error: '', directions: [], guideUrl: '' });
    try {
      const result = isLiveCustomer() ? await fetchCategory(id) : {
        directions: getDirections(id), guideUrl: id === 'face' ? '/pages/scan-guide/index?id=face-care' : ''
      };
      if (!this.closed && this.requestId === requestId) {
        this.setData({ directions: result.directions, guideUrl: result.guideUrl, loading: false });
      }
    } catch (error) {
      if (!this.closed && this.requestId === requestId) this.setData({ error: error.message, loading: false });
    }
  }
}));
