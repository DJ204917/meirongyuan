const { rolePage } = require('../../services/session');
const { getCategory, getDirections } = require('../../services/catalog');
const { fetchCategory, isLiveCustomer } = require('../../services/live-catalog');

Page(rolePage('customer', {
  data: { category: null, directions: [], guideUrl: '', loading: false, error: '' },

  onLoad(options) {
    this.top = options.top || 'face';
    return this.loadCategory();
  },
  onUnload() { this.closed = true; },
  async loadCategory() {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const result = isLiveCustomer() ? await fetchCategory(this.top) : {
        category: getCategory(this.top), directions: getDirections(this.top),
        guideUrl: this.top === 'face' ? '/pages/scan-guide/index?id=face-care' : ''
      };
      if (this.closed) return;
      if (result.category) wx.setNavigationBarTitle({ title: result.category.name });
      this.setData(result);
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  }
}));
