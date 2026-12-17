const { rolePage, isPreview, customerGet, customerPost, selectedStore } = require('../../services/session');
const { requestId } = require('../../services/checkout');
const extra = require('../../services/member-extra');

function groupOffers(offers) {
  return [1, 2].map(top => {
    const items = offers.filter(offer => Number(offer.top) === top);
    return { top, name: items.length ? items[0].top_name : (top === 1 ? '面部护理' : '身体护理'), items };
  }).filter(group => group.items.length);
}

function cents(text) {
  return Math.round(Number(text) * 100);
}

function money(amount) {
  return (amount / 100).toFixed(2);
}

Page(rolePage('customer', {
  data: { preview: false, loading: true, error: '', benefitText: '', groups: [], cardDays: 0,
    storeId: 0, simulation: true, sheet: null, buying: false, bought: null,
    storedCard: null, paySheet: false, paySub: 'wechat', payOptions: [], comboSheet: null },
  onShow() { return this.refresh(); },
  onUnload() { this.closed = true; },
  onPullDownRefresh() { return Promise.resolve(this.refresh()).finally(() => wx.stopPullDownRefresh()); },
  async refresh() {
    if (this.loading) return;
    this.loading = true;
    const preview = isPreview();
    this.setData({ preview, loading: true, error: '' });
    try {
      let page, storeId, simulation;
      if (preview) {
        page = extra.benefitPage();
        storeId = 'yuechi';
        simulation = true;
      } else {
        const stores = await customerGet('/stores');
        storeId = selectedStore() || Number(stores.preferred_store_id) || 0;
        simulation = !!stores.wechat_simulation_enabled;
        page = await customerGet('/member/benefit', { store_id: storeId });
      }
      if (this.closed) return;
      this.setData({ benefitText: page.benefit_text || '', groups: groupOffers(page.offers || []),
        cardDays: Number(page.card_days) || 0, storeId, simulation, storedCard: page.stored_card || null, loading: false });
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message || '会员权益加载失败', loading: false });
    } finally { this.loading = false; }
  },
  openSheet(event) {
    const { top, times } = event.currentTarget.dataset;
    const group = this.data.groups.find(item => item.top === Number(top));
    const offer = group && group.items.find(item => Number(item.times) === Number(times));
    if (offer) this.setData({ sheet: offer, bought: null, paySheet: false, comboSheet: null });
  },
  closeSheet() { if (!this.data.buying) this.setData({ sheet: null, paySheet: false, comboSheet: null }); },
  stopTap() {},
  confirmBuy() {
    const offer = this.data.sheet;
    if (!offer || this.data.buying) return;
    this.setData({
      paySheet: true, paySub: 'wechat', comboSheet: null,
      payOptions: [
        { id: 'wechat', name: '微信支付', description: this.data.simulation ? '模拟收款，不产生真实扣款' : '使用微信支付应付金额' },
        { id: 'stored', name: '储值卡支付', description: '下单时即时扣卡余额' },
      ],
    });
  },
  closePay() { if (!this.data.buying && !this.data.comboSheet) this.setData({ paySheet: false }); },
  choosePay(event) {
    const id = String(event.currentTarget.dataset.id || '');
    const offer = this.data.sheet;
    if (!offer || this.data.buying) return;
    if (id === 'wechat') {
      this.setData({ paySheet: false, paySub: 'wechat' });
      return this.doPurchase(1);
    }
    const stored = this.data.storedCard;
    const total = cents(offer.price);
    const available = stored ? cents(stored.balance) + cents(stored.gift_balance) : 0;
    if (available >= total || available < 1) {
      this.setData({ paySheet: false, paySub: 'stored' });
      return this.doPurchase(3);
    }
    this.setData({ paySub: 'stored', comboSheet: { cardAmount: money(available), wechatAmount: money(total - available) } });
  },
  confirmCombo() {
    if (this.data.buying || !this.data.comboSheet) return;
    this.setData({ comboSheet: null });
    return this.doPurchase(5);
  },
  cancelCombo() { if (!this.data.buying) this.setData({ comboSheet: null, paySheet: true }); },
  async doPurchase(payType) {
    const offer = this.data.sheet;
    if (!offer || this.data.buying) return;
    const id = requestId();
    this.setData({ buying: true });
    try {
      let result;
      if (this.data.preview) {
        result = extra.purchaseCard(Number(offer.top), Number(offer.times), id, this.data.storeId, payType);
      } else {
        result = await customerPost('/member/card-purchase', {
          store_id: this.data.storeId, top: Number(offer.top), times: Number(offer.times), pay_type: payType, request_id: id,
        });
      }
      this.setData({ sheet: null, paySheet: false, comboSheet: null, paySub: 'wechat', bought: result });
      wx.showToast({ title: result.simulated ? '模拟购买成功' : '购买成功', icon: 'success' });
      if (this.data.preview) this.setData({ storedCard: extra.benefitPage().stored_card });
      else await this.refresh();
    } catch (error) {
      this.setData({ sheet: null, paySheet: false, comboSheet: null });
      wx.showToast({ title: error.message || '购买失败，请重试', icon: 'none' });
    } finally { this.setData({ buying: false }); }
  }
}));
