const { rolePage, isPreview, customerGet } = require('../../services/session');
const demo = require('../../services/coupons');

const tabs = [
  { id: 1, name: '可用' },
  { id: 2, name: '已使用' },
  { id: 3, name: '已过期' }
];
const emptyText = { 1: '暂无可用优惠券', 2: '暂无已使用的优惠券', 3: '暂无已过期的优惠券' };

function liveView(row) {
  return {
    id: row.id, name: row.name, amount: row.amount, status: row.status,
    statusText: { 1: '可用', 2: '已使用', 3: '已过期' }[row.status],
    expireText: String(row.expire_at).slice(0, 10), claimedText: String(row.claimed_at).slice(0, 10)
  };
}

function birthdayBanner(state) {
  if (!state || !state.in_window || !state.coupon || !state.notice_id) return null;
  return { amountText: String(parseFloat(state.coupon.amount)), expireText: state.coupon.expireText || String(state.coupon.expire_at).slice(0, 10) };
}

Page(rolePage('customer', {
  data: { tabs, tab: 1, coupons: [], shown: [], empty: emptyText[1], loading: false, error: '', birthdayBanner: null },
  onShow() { return this.load(); },
  onUnload() { this.closed = true; },
  async load() {
    this.setData({ loading: true, error: '' });
    try {
      if (isPreview()) {
        this.setData({ coupons: demo.listCoupons(), birthdayBanner: birthdayBanner(demo.birthdayState()), loading: false });
      } else {
        const [{ coupons }, profile] = await Promise.all([customerGet('/member/coupons'), customerGet('/member/profile')]);
        if (this.closed) return;
        this.setData({ coupons: coupons.map(liveView), birthdayBanner: birthdayBanner(profile.birthday_coupon), loading: false });
      }
      this.filter();
    } catch (error) {
      if (!this.closed) this.setData({ loading: false, error: error.message || '优惠券加载失败，请重试' });
    }
  },
  filter() {
    const shown = this.data.coupons.filter(coupon => coupon.status === this.data.tab);
    this.setData({ shown, empty: emptyText[this.data.tab] });
  },
  switchTab(event) {
    this.setData({ tab: Number(event.currentTarget.dataset.id) });
    this.filter();
  }
}));