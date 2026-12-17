const { rolePage, chooseRole, fetchProfile, isPreview, customerGet } = require('../../services/session');
const { getProject } = require('../../services/catalog');
const { getDraft } = require('../../services/draft');
const { getOverview, getCompletedDraftOrder, member, orderTodoCounts } = require('../../services/member');
const { getSettings } = require('../../services/catalog-settings');
const { fetchHome } = require('../../services/home');
const { read } = require('../../services/local-data');
const demoCoupons = require('../../services/coupons');
const { fetchMessages, demoView, readMessage } = require('../../services/messages');

function birthdayBanner(state) {
  if (!state || !state.in_window || !state.coupon || !state.notice_id) return null;
  return { amountText: String(parseFloat(state.coupon.amount)),
    expireText: state.coupon.expireText || String(state.coupon.expire_at).slice(0, 10),
    noticeId: String(state.notice_id) };
}

function todoRows(counts) {
  return [
    { id: 'pending_payment', name: '待支付', count: (counts && counts.pending_payment) || 0, url: '/pages/orders/index?todo=pending_payment' },
    { id: 'pending_verification', name: '待核销', count: (counts && counts.pending_verification) || 0, url: '/pages/orders/index?todo=pending_verification' }
  ];
}

function functionLinks(overview, showMall) {
  const links = [
    { id: 'orders', mark: '单', name: '我的订单', detail: overview ? overview.orders + ' 笔订单' : '' },
    { id: 'cards', mark: '卡', name: '卡包与余额', detail: overview ? '储值 + 次卡' : '' },
    { id: 'visit-appointment', mark: '约', name: '到店预约', detail: '' },
    { id: 'coupons', mark: '券', name: '优惠券', detail: overview ? (overview.couponCount || 0) + ' 张可用' : '' },
    { id: 'messages', mark: '信', name: '消息中心', detail: overview ? (overview.messageUnread || 0) + ' 条未读' : '' },
    { id: 'consumption', mark: '账', name: '消耗记录', detail: '' },
    { id: 'scan-history', mark: '诊', name: '面诊记录', detail: overview ? overview.reportCount + ' 份报告' : '' }
  ];
  if (showMall) links.push({
    id: 'points-mall', mark: '分', name: '积分商城', detail: overview ? '可兑 ' + (overview.redeemable || 0) + ' 件' : ''
  });
  else if (!overview) links.push({ id: 'points-mall', mark: '分', name: '积分明细与商城', detail: '' });
  return links;
}

Page(rolePage('customer', {
  data: { member: null, overview: null, selection: null, links: [], preview: false, loading: true, error: '', reminder: null,
    message: null, birthdayBanner: null },
  onShow() {
    if (isPreview()) {
      this.loadPreview();
      return;
    }
    return this.loadProfile();
  },
  onPullDownRefresh() {
    return Promise.resolve(isPreview() ? this.loadPreview() : this.loadProfile())
      .finally(() => wx.stopPullDownRefresh());
  },
  async loadProfile() {
    if (this.loadingProfile) return;
    this.loadingProfile = true;
    this.setData({ loading: true, error: '', preview: false, member: null });
    // 首次进入即切换到“我的”时，首页配置可能还在请求中。资料加载不等待配置。
    fetchHome().then(() => {
      if (!this.closed) this.setData({ links: functionLinks(null, getSettings().pointMallEnabled) });
    }).catch(() => {});
    try {
      const profile = await fetchProfile();
      if (this.closed) return;
      const store = profile.store;
      this.setData({
        member: {
          name: profile.member.name,
          displayId: profile.member.display_id,
          avatar: profile.member.avatar,
          mobile: profile.member.phone_bound ? (profile.member.phone_masked || '手机号已绑定') : '未绑定手机号',
          shortStore: store ? store.name : '未关联门店',
          store: store || null,
          storedCard: { balance: profile.stored_balance },
          sessionCard: { remaining: profile.remaining_times }
        },
        overview: { points: profile.points, gift: profile.gift_balance, reportCount: profile.scan_count || 0,
          messageUnread: profile.message_unread || 0 },
        birthdayBanner: birthdayBanner(profile.birthday_coupon),
        links: functionLinks({
          orders: (profile.todos.pending_payment || 0) + (profile.todos.pending_verification || 0),
          reportCount: profile.scan_count || 0,
          redeemable: profile.redeemable || 0,
          couponCount: profile.coupon_count || 0,
          messageUnread: profile.message_unread || 0
        }, getSettings().pointMallEnabled),
        todos: todoRows(profile.todos)
      });
    } catch (error) {
      if (this.closed) return;
      if (error.code === 1002 || error.code === 1003) {
        wx.showToast({ title: error.message, icon: 'none' });
        chooseRole();
        return;
      }
      this.setData({ error: error.code ? error.message : '会员资料加载失败，请重试' });
    } finally {
      this.loadingProfile = false;
      if (!this.closed) this.setData({ loading: false });
    }
    this.loadReminder();
  },
  async loadReminder() {
    try {
      const [{ appointment }, messages] = await Promise.all([customerGet('/member/scan-appointment'), fetchMessages()]);
      if (!this.closed) this.setData({ reminder: appointment && appointment.due ? appointment : null, message: messages.latest });
    } catch { /* 提醒加载失败不阻塞我的页 */ }
  },
  async openMessage() {
    const message = this.data.message;
    if (!message) return;
    try { await readMessage(message.id); } catch { /* 已读失败仍进消息中心，可逐条补标 */ }
    wx.navigateTo({ url: '/pages/messages/index' });
  },
  async openBirthdayCoupons() {
    const banner = this.data.birthdayBanner;
    if (!banner) return;
    try {
      if (banner.noticeId) await readMessage(banner.noticeId);
      if (!this.closed) this.setData({ birthdayBanner: null });
    } catch { /* 标记失败仍可查看优惠券，返回后保留提示 */ }
    wx.navigateTo({ url: '/pages/coupons/index' });
  },
  loadPreview() {
    const draft = getDraft();
    const project = draft && getProject(draft.projectId);
    const active = project && !getCompletedDraftOrder(draft.requestId);
    const overview = getOverview();
    const messages = demoView();
    this.setData({
      overview, member: { ...overview.member, displayId: overview.member.name, ...read().profile },
      preview: true, loading: false, error: '',
      birthdayBanner: birthdayBanner(demoCoupons.birthdayState()),
      message: messages.latest,
      links: functionLinks({ ...overview, messageUnread: messages.unread }, true),
      todos: todoRows(orderTodoCounts()),
      selection: active ? {
        name: project.name, cover: project.hero, chosen: draft.productIds.length, count: project.steps.length,
        url: (draft.productIds.length === project.steps.length ? '/pages/order-confirm/index?id=' : '/pages/config/index?id=') + project.id
      } : null
    });
  },
  switchRole() {
    this.closed = true;
    chooseRole();
  },
  onUnload() { this.closed = true; },
  showStore() {
    const store = this.data.member?.store;
    const content = this.data.preview ? member.store : store
      ? [store.name, store.phone || '暂无公开联系电话'].join('\n')
      : '当前会员尚未关联门店';
    wx.showModal({ title: '门店与客服', content, showCancel: false });
  }
}));
