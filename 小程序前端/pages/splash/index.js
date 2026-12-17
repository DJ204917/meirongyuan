const { fetchHome } = require('../../services/home');

Page({
  data: { brand: '糖块美学' },
  onLoad() {
    // 加载失败时沿用默认品牌，始终按原有时间进入角色选择。
    return fetchHome().then((home) => {
      if (!this.closed && home.brand_name) this.setData({ brand: home.brand_name });
    }).catch(() => {});
  },
  onShow() {
    this.timer = setTimeout(() => this.openLogin(), 1300);
  },

  onHide() {
    clearTimeout(this.timer);
  },

  onUnload() {
    this.closed = true;
    clearTimeout(this.timer);
  },

  openLogin() {
    if (this.opening) return;
    this.opening = true;
    clearTimeout(this.timer);
    wx.reLaunch({
      url: '/pages/login/index',
      fail: () => { this.opening = false; }
    });
  }
});
