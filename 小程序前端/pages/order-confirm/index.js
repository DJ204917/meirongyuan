const { getProject, formatAmount } = require('../../services/catalog');
const { getCheckoutDraft, getSummary } = require('../../services/draft');
const { member, submitDemoOrder } = require('../../services/member');
const { customerGet, rolePage, getRole } = require('../../services/session');
const { checkoutContext } = require('../../services/staff-checkout');
const { cartItem, fetchStep, isLiveCustomer } = require('../../services/live-catalog');
const { readDraft } = require('../../services/live-draft');
const { createOrder, quoteOrder, requestId } = require('../../services/checkout');
const { listCoupons, couponDeduct } = require('../../services/coupons');

const storeGroup = { id: 'store', name: '到店付款', description: '服务完成后在门店结算' };
const onlineGroup = { id: 'online', name: '线上支付', description: '下单时立即支付' };
const cashSub = { id: 'cash', name: '到店现金', description: '服务完成后登记现金收款' };
const storedSub = { id: 'stored-card', name: '储值卡', description: '核销时扣卡余额' };
const timesSub = { id: 'times-card', name: '次数卡', description: '核销时扣 1 次' };
const wechatSub = { id: 'wechat', name: '微信支付', description: '使用微信支付应付金额' };
const onlineStoredSub = { id: 'stored', name: '储值卡支付', description: '下单时即时扣卡余额' };
const storeCodes = { cash: 4, 'stored-card': 3, 'times-card': 2 };

Page(rolePage('shared', {
  data: { project: null, items: [], total: '0', methods: [onlineGroup, storeGroup], payGroup: 'online',
    storeSub: 'cash', onlineSub: 'wechat', storeSubs: [cashSub], onlineSubs: [wechatSub],
    subSheet: '', couponSheet: false, comboSheet: null, ready: false, submitting: false,
    staffMode: false, live: false, loading: false, error: '', checkoutError: '', quoting: false,
    stores: [], storeOptions: [], storeIndex: -1, quoteReady: false, availablePoints: 0, usingPoints: 0, discount: '0.00',
    pointsRetained: 0, usableCoupons: [], usingCoupon: false, couponId: '', couponDeduct: '0.00',
    storedCards: [], cardIndex: 0, cardAmount: '0.00', wechatAmount: '0.00' },

  onLoad(options) {
    this.projectId = options.id;
    if (isLiveCustomer()) {
      this.setData({ live: true });
      return;
    }
    this.context = checkoutContext(options);
    if (getRole() === 'staff') this.setData({ staffMode: true, methods: [storeGroup], payGroup: 'store' });
  },

  onShow() {
    if (this.data.live) return this.loadLiveSummary();
    const project = getProject(this.projectId);
    const draft = project && this.context && getCheckoutDraft(project.id, this.context.scope);
    const ready = Boolean(draft);
    const summary = ready ? getSummary(draft) : { items: [], total: '0' };
    this.setData({ ready, project, ...summary,
      methods: this.data.staffMode ? [storeGroup] : [onlineGroup, storeGroup],
      storeSubs: [cashSub], onlineSubs: [wechatSub] });
    if (!this.data.staffMode) this.applyDemoCoupon(summary);
  },
  applyDemoCoupon(summary) {
    const usable = listCoupons().filter(coupon => coupon.status === 1);
    if (this.couponChoice === undefined) this.couponChoice = 'off';
    const using = this.couponChoice === 'on' && usable.some(coupon => coupon.id === this.data.couponId);
    const goodsCents = summary.items.reduce((total, item) => total + item.priceCents, 0);
    const couponCents = using ? couponDeduct(this.data.couponId, goodsCents) : 0;
    this.setData({
      usableCoupons: usable, usingCoupon: using, couponDeduct: (couponCents / 100).toFixed(2),
      total: formatAmount(goodsCents - couponCents)
    });
  },
  onUnload() { this.closed = true; },

  async loadLiveSummary() {
    if (!this.projectId || this.data.loading || this.data.submitting) return;
    this.setData({ loading: true, error: '', ready: false });
    try {
      const [{ member }, choices] = await Promise.all([customerGet('/member/profile'), customerGet('/stores')]);
      const draft = readDraft(member.id, this.projectId);
      if (!draft.choices.length || this.closed) return;
      const last = draft.choices.length;
      const result = await fetchStep(this.projectId, last, draft.choices, draft.scanId, draft.choices[last - 1]);
      if (!result.nav.is_last || this.closed) return;
      const selected = result.products.find(product => product.selected);
      const items = result.cart.map(cartItem);
      items.push(cartItem({
        step_id: result.step.id, step_no: last, step_name: result.step.name,
        product_id: selected.id, product_name: selected.name, price: selected.price,
        duration: selected.duration, show_duration: result.step.show_duration
      }));
      const scanId = draft.scanId && result.scan_usable !== false ? draft.scanId : '';
      this.selection = {
        project_id: Number(this.projectId),
        items: items.map(item => ({ step_id: item.stepId, product_id: item.productId })),
        scan_id: scanId || null, scan_skipped: Boolean(draft.scanSkipped)
      };
      this.memberId = member.id;
      const keepStore = this.data.stores[this.data.storeIndex]?.id || require('../../services/session').selectedStore() || choices.preferred_store_id;
      const storeIndex = choices.stores.findIndex(store => store.id === keepStore);
      this.wechatEnabled = choices.wechat_enabled;
      this.simulation = choices.wechat_simulation_enabled;
      wx.setNavigationBarTitle({ title: '确认订单' });
      this.setData({ project: result.project, items, total: result.amount.total, ready: true,
        stores: choices.stores, storeOptions: [{ name: '请选择门店' }, ...choices.stores], storeIndex,
        payGroup: choices.wechat_enabled ? this.data.payGroup : 'store' });
      if (storeIndex >= 0) await this.loadQuote();
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  },

  selectPayment(event) {
    const id = event.currentTarget.dataset.id;
    if (this.data.submitting || this.data.quoting) return;
    if (!this.data.methods.some(method => method.id === id && !method.disabled)) return;
    this.setData({ payGroup: id, subSheet: id, comboSheet: null, checkoutError: '' });
  },
  chooseStoreSub(event) {
    const id = event.currentTarget.dataset.id;
    if (this.data.submitting || this.data.quoting) return;
    let requote = false;
    if (id === 'times-card' && this.data.usingCoupon) {
      this.couponChoice = 'off';
      this.setData({ usingCoupon: false, couponId: '' });
      requote = this.data.live;
    }
    if ((id === 'stored-card' || id === 'times-card') && this.data.usingPoints) {
      this.setData({ usingPoints: 0, discount: '0.00' });
      requote = this.data.live;
    }
    this.setData({ storeSub: id, subSheet: '', checkoutError: '' });
    if (requote) return this.loadQuote();
  },
  chooseOnlineSub(event) {
    const id = event.currentTarget.dataset.id;
    if (this.data.submitting || this.data.quoting) return;
    if (id === 'wechat') {
      this.comboPending = false;
      this.setData({ onlineSub: 'wechat', subSheet: '', checkoutError: '' });
      return;
    }
    const card = this.data.storedCards[this.data.cardIndex];
    if (!card) return;
    const due = Math.round(Number(this.data.total) * 100);
    const covered = Math.min(due, Math.round(Number(card.available_balance) * 100));
    this.selectedCardId = String(card.id);
    if (covered >= due) {
      this.comboPending = false;
      this.setData({ onlineSub: 'stored', subSheet: '', checkoutError: '',
        cardAmount: (covered / 100).toFixed(2), wechatAmount: '0.00' });
      return;
    }
    this.setData({ subSheet: '', comboSheet: {
      cardAmount: (covered / 100).toFixed(2), wechatAmount: ((due - covered) / 100).toFixed(2) } });
  },
  confirmCombo() {
    this.comboPending = true;
    this.setData({ comboSheet: null });
    return this.placeOrder();
  },
  cancelCombo() {
    this.comboPending = false;
    this.setData({ comboSheet: null, subSheet: 'online' });
  },

  selectCard(event) {
    if (this.data.submitting || this.data.quoting) return;
    const index = Number(event.detail.value) || 0;
    const card = this.data.storedCards[index];
    if (!card) return;
    const due = Math.round(Number(this.data.total) * 100);
    const covered = Math.min(due, Math.round(Number(card.available_balance) * 100));
    this.selectedCardId = String(card.id);
    this.setData({ cardIndex: index, cardAmount: (covered / 100).toFixed(2), wechatAmount: ((due - covered) / 100).toFixed(2) });
  },

  selectStore(event) {
    if (this.data.submitting || this.data.quoting) return;
    this.setData({ storeIndex: Number(event.detail.value) - 1, quoteReady: false, checkoutError: '',
      availablePoints: 0, usingPoints: 0, discount: '0.00' });
    return this.loadQuote();
  },

  changePoints(event) {
    if (this.data.submitting || this.data.quoting || this.data.usingCoupon) return;
    if (this.data.payGroup === 'store' && this.data.storeSub !== 'cash') return;
    this.setData({ usingPoints: event.detail.value ? this.data.availablePoints : 0 });
    return this.loadQuote();
  },
  openCouponSheet() {
    if (this.data.submitting || this.data.quoting || this.data.usingPoints > 0) return;
    if (this.data.payGroup === 'store' && this.data.storeSub === 'times-card') return;
    if (!this.data.usableCoupons.length) return;
    this.setData({ couponSheet: true });
  },
  chooseCoupon(event) {
    const id = event.currentTarget.dataset.id;
    if (this.data.submitting || this.data.quoting) return;
    if (id === 'none') {
      this.couponChoice = 'off';
      this.setData({ couponId: '', usingCoupon: false, couponSheet: false, checkoutError: '' });
    } else {
      this.couponChoice = 'on';
      this.setData({ couponId: id, usingCoupon: true, couponSheet: false, checkoutError: '' });
    }
    if (this.data.live) return this.loadQuote();
    const project = getProject(this.projectId);
    const draft = project && this.context && getCheckoutDraft(project.id, this.context.scope);
    this.applyDemoCoupon(draft ? getSummary(draft) : { items: [], total: '0' });
  },
  closeSheets() {
    this.setData({ subSheet: '', couponSheet: false });
  },
  noop() {},

  async loadQuote() {
    const store = this.data.stores[this.data.storeIndex];
    if (!store || this.data.quoting) return;
    this.currentSelection = { ...this.selection, store_id: store.id };
    if (this.data.usingPoints) this.currentSelection.use_points = this.data.usingPoints;
    if (this.data.usingCoupon && this.data.couponId) this.currentSelection.coupon_id = Number(this.data.couponId);
    this.setData({ quoting: true, quoteReady: false, checkoutError: '' });
    let requote = false;
    try {
      const quote = await quoteOrder(this.currentSelection);
      if (this.closed) return;
      this.quoteId = quote.quote_id;
      const usableCoupons = (quote.usable_coupons || []).map(coupon => ({
        ...coupon, expireText: String(coupon.expire_at || '').slice(0, 10)
      }));
      if (this.data.usingCoupon && !usableCoupons.some(coupon => String(coupon.id) === String(this.data.couponId))) {
        this.couponChoice = 'off';
        this.setData({ couponId: '', usingCoupon: false });
      }
      const usableCards = quote.usable_cards || [];
      const storedCards = usableCards.filter(card => Number(card.card_type) === 1).map(card => ({
        ...card, label: card.card_no + ' · 可用 ¥' + card.available_balance
      }));
      const timesAvailable = usableCards.some(card => Number(card.card_type) === 2);
      const onlineAvailable = this.wechatEnabled || storedCards.length > 0;
      const methods = this.data.staffMode ? [storeGroup]
        : [{ ...onlineGroup, disabled: !onlineAvailable }, storeGroup];
      const payGroup = this.data.payGroup === 'online' && !onlineAvailable ? 'store' : this.data.payGroup;
      let onlineSub = this.data.onlineSub;
      if (onlineSub === 'stored' && !storedCards.length) onlineSub = 'wechat';
      if (onlineSub === 'wechat' && !this.wechatEnabled && storedCards.length) onlineSub = 'stored';
      let storeSub = this.data.storeSub;
      if (storeSub === 'stored-card' && !storedCards.length) storeSub = 'cash';
      if (storeSub === 'times-card' && !timesAvailable) storeSub = 'cash';
      const card = storedCards.find(item => String(item.id) === String(this.selectedCardId)) || storedCards[0];
      const dueCents = Math.round(Number(quote.pay_amount) * 100);
      const covered = card ? Math.min(dueCents, Math.round(Number(card.available_balance) * 100)) : 0;
      this.selectedCardId = card ? String(card.id) : '';
      this.setData({ items: quote.items.map(cartItem), total: quote.pay_amount, quoteReady: true,
        availablePoints: quote.points_deduct_max, pointsRetained: quote.points_retained || 0, discount: quote.discount,
        methods, payGroup, onlineSub, storeSub, storedCards,
        storeSubs: [cashSub, ...(storedCards.length ? [storedSub] : []), ...(timesAvailable ? [timesSub] : [])],
        onlineSubs: [...(this.wechatEnabled ? [{ ...wechatSub, description: this.simulation ? '模拟收款，成功后按规则扣积分' : wechatSub.description }] : []),
          ...(storedCards.length ? [onlineStoredSub] : [])],
        usableCoupons, usingCoupon: this.couponChoice === 'on' && Boolean(this.data.couponId),
        couponDeduct: quote.coupon_deduct || '0.00',
        cardIndex: Math.max(0, storedCards.findIndex(item => String(item.id) === this.selectedCardId)),
        cardAmount: (covered / 100).toFixed(2), wechatAmount: ((dueCents - covered) / 100).toFixed(2) });
    } catch (error) {
      if (!this.closed) {
        this.setData({ checkoutError: error.message, usingPoints: 0 });
        if (error.code === 4003) {
          this.couponChoice = 'off';
          this.setData({ couponId: '', usingCoupon: false });
          requote = true;
        }
      }
    } finally {
      if (!this.closed) this.setData({ quoting: false });
    }
    if (requote && !this.closed) return this.loadQuote();
  },

  async submitLiveOrder() {
    if (!this.data.quoteReady || this.data.quoting || this.data.submitting) return;
    let payType;
    const extra = {};
    if (this.data.payGroup === 'store') payType = storeCodes[this.data.storeSub];
    else if (this.comboPending) { payType = 5; extra.card_id = this.selectedCardId; }
    else if (this.data.onlineSub === 'stored') { payType = 3; extra.card_id = this.selectedCardId; extra.pay_now = true; }
    else payType = 1;
    const payload = { ...this.currentSelection, pay_type: payType, quote_id: this.quoteId, ...extra };
    const { miniProgram } = wx.getAccountInfoSync();
    const key = ['tk-checkout', miniProgram.envVersion, this.memberId, this.projectId].join('-');
    const signature = JSON.stringify({ ...this.currentSelection, pay_type: payType, ...extra });
    let attempt = this.attempt;
    try { attempt = attempt || wx.getStorageSync(key); } catch {}
    if (!attempt || attempt.signature !== signature) attempt = { signature, id: requestId() };
    this.attempt = attempt;
    try { wx.setStorageSync(key, attempt); } catch {}
    this.setData({ submitting: true, checkoutError: '' });
    try {
      const order = await createOrder(payload, attempt.id);
      if (this.closed) return;
      this.comboPending = false;
      const extraQuery = [1, 5].includes(payType) ? '&pay=1' : '';
      wx.redirectTo({
        url: '/pages/order-receipt/index?no=' + order.order_no + '&fresh=1' + extraQuery,
        success: () => { this.attempt = null; try { wx.removeStorageSync(key); } catch {} },
        fail: () => this.setData({ checkoutError: '订单已保存，请重试打开订单或从「我的订单」查看' }),
        complete: () => { if (!this.closed) this.setData({ submitting: false }); }
      });
    } catch (error) {
      if (this.closed) return;
      this.setData({ submitting: false, checkoutError: error.message });
      if (error.code === 3001 && payType === 3 && this.data.onlineSub === 'stored') {
        this.comboPending = false;
        const card = this.data.storedCards[this.data.cardIndex];
        const due = Math.round(Number(this.data.total) * 100);
        const covered = card ? Math.min(due, Math.round(Number(card.available_balance) * 100)) : 0;
        this.setData({ comboSheet: { cardAmount: (covered / 100).toFixed(2), wechatAmount: ((due - covered) / 100).toFixed(2) } });
        return;
      }
      if (error.code === 2003 || error.code === 4001 || error.code === 4003) {
        if (error.code === 4001) this.setData({ usingPoints: 0 });
        if (error.code === 4003) {
          this.couponChoice = 'off';
          this.setData({ couponId: '', usingCoupon: false });
        }
        await this.loadQuote();
        if (this.data.quoteReady && !this.closed) this.setData({ checkoutError: '金额已重新试算，请核对后确认下单' });
      }
    }
  },

  placeOrder() {
    if (this.data.live) return this.submitLiveOrder();
    if (this.data.submitting || !this.data.ready) return;
    const demoPayment = this.data.payGroup === 'store' ? 'in-store' : 'wechat';
    if (this.data.payGroup === 'store') {
      this.confirmOrder(demoPayment);
      return;
    }
    wx.showModal({
      title: '确认模拟支付',
      content: '应付 ¥' + this.data.total + '。本地模拟不产生真实收款；成功后会按规则扣除积分和储值卡余额。',
      confirmText: '模拟支付',
      success: ({ confirm }) => {
        if (confirm) this.confirmOrder(demoPayment);
        else this.setData({ submitting: false });
      },
      fail: () => this.setData({ submitting: false })
    });
  },

  confirmOrder(payment) {
    if (this.data.live) return;
    try {
      const { scope, member: staffMember, store } = this.context;
      const draft = getCheckoutDraft(this.projectId, scope);
      if (!draft) throw new Error('选配尚未完成');
      const { items } = getSummary(draft);
      const order = submitDemoOrder({
        requestId: draft.requestId, projectName: this.data.project.name, projectId: this.projectId,
        items, payment, store: store ? '糖块美学 · ' + store.name : member.store,
        storeId: store ? store.id : undefined, memberId: staffMember ? staffMember.id : undefined,
        scanId: draft.scanId, scanSkipped: draft.scanSkipped,
        couponId: !staffMember && this.data.usingCoupon ? this.data.couponId : ''
      });
      if (staffMember) {
        wx.reLaunch({
          url: '/pages/staff-workbench/index',
          success: () => wx.showToast({ title: '开单成功', icon: 'success' }),
          fail: () => {
            this.setData({ submitting: false });
            wx.showToast({ title: '订单已保存，请返回工作台', icon: 'none' });
          }
        });
        return;
      }
      wx.redirectTo({
        url: '/pages/order-receipt/index?no=' + order.orderNo + '&fresh=1',
        fail: () => wx.showToast({ title: '订单已保存，可在我的订单查看', icon: 'none' }),
        complete: () => this.setData({ submitting: false })
      });
    } catch {
      this.setData({ submitting: false });
      wx.showToast({ title: '未能保存订单，请重试', icon: 'none' });
    }
  },

  editConfiguration() {
    const previous = getCurrentPages().slice(-2, -1)[0];
    if (previous && previous.route === 'pages/config/index') {
      wx.navigateBack();
      return;
    }
    wx.redirectTo({ url: '/pages/config/index?id=' + this.projectId + (this.context?.query || '') });
  }
}));