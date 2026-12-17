const { rolePage } = require('../../services/session');
const { getProject, formatAmount } = require('../../services/catalog');
const { fetchProject, isLiveCustomer } = require('../../services/live-catalog');

Page(rolePage('customer', {
  data: { project: null, startingPrice: '', loading: false, error: '' },

  onLoad(options) {
    this.id = options.id;
    return this.loadProject();
  },
  onUnload() { this.closed = true; },
  async loadProject() {
    if (!this.id || this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const live = isLiveCustomer();
      const project = live ? await fetchProject(this.id) : getProject(this.id);
      if (!project || this.closed) return;
      wx.setNavigationBarTitle({ title: project.name });
      this.setData({ project, startingPrice: live ? project.startingPrice : formatAmount(project.fromCents) });
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  }
}));
