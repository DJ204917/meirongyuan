const { rolePage } = require('../../services/session');
const { getProject } = require('../../services/catalog');
const { fetchProject, fetchCategory, isLiveCustomer } = require('../../services/live-catalog');
const demo = require('../../data/demo-catalog');

Page(rolePage('customer', {
  data: { project: null, live: false, loading: false, error: '', choices: [], choicesLoading: false, choicesError: '' },

  onLoad(options) {
    this.id = options.id;
    return this.id ? this.loadProject() : this.loadChoices();
  },
  onUnload() { this.closed = true; },
  async loadProject() {
    if (!this.id || this.data.loading) return;
    const live = isLiveCustomer();
    this.setData({ live, loading: true, error: '' });
    try {
      const project = live ? await fetchProject(this.id) : getProject(this.id);
      if (!this.closed && project?.needScan && project.canConfigure !== false) this.setData({ project });
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  },
  async loadChoices() {
    if (this.data.choicesLoading) return;
    const live = isLiveCustomer();
    this.setData({ live, choicesLoading: true, choicesError: '' });
    try {
      let choices;
      if (live) {
        const { directions } = await fetchCategory('face');
        choices = directions.filter(item => item.needScan).map(item => ({ id: item.id, name: item.headline, cover: item.cover, tagline: item.direction }));
      } else {
        choices = demo.projects.filter(item => item.categoryId === 'face' && item.needScan)
          .map(item => ({ id: item.id, name: item.name, cover: item.cover, tagline: item.direction }));
      }
      if (!this.closed) this.setData({ choices, choicesLoading: false });
    } catch (error) {
      if (!this.closed) this.setData({ choicesError: error.message || '可检测项目加载失败', choicesLoading: false });
    }
  },

  startDetection() {
    wx.navigateTo({ url: '/pages/scan-capture/index?id=' + this.data.project.id });
  },

  skipDetection() {
    wx.navigateTo({ url: '/pages/config/index?id=' + this.data.project.id + '&scanSkipped=1' });
  }
}));
