const { rolePage } = require('../../services/session');
const { getOrder, renewCredential, refundDemoOrder } = require('../../services/member');
const { isLiveCustomer } = require('../../services/live-catalog');
const checkout = require('../../services/checkout');
const QRCode = require('../../vendor/qrcode/index');
const errorCorrection = require('../../vendor/qrcode/QRErrorCorrectLevel');

function makeMatrix(code) {
  const qr = new QRCode(-1, errorCorrection.M);
  qr.addData(code);
  qr.make();
  return qr.modules.map((row, rowIndex) => ({
    index: rowIndex, modules: row.map((dark, colIndex) => ({ index: colIndex, dark }))
  }));
}

Page(rolePage('customer', {
  data: { order: null, rows: [], expired: false, fresh: false, live: false, loading: false, paying: false, refunding: false, error: '' },

  onLoad(options) {
    this.orderNo = options.no;
    this.autoPay = options.pay === '1';
    this.setData({ fresh: options.fresh === '1', live: isLiveCustomer() });
  },

  onShow() {
    if (this.data.live) {
      if (this.data.order?.credential?.expiresAt <= Date.now()) this.setData({ expired: true, rows: [] });
      return this.loadLive();
    }
    this.displayOrder(getOrder(this.orderNo));
  },

  onHide() { clearTimeout(this.expireTimer); },
  onUnload() { clearTimeout(this.expireTimer); this.closed = true; },

  async loadLive() {
    if (!this.orderNo || this.data.loading || this.data.paying) return;
    this.setData({ loading: true, error: '' });
    try {
      const row = await checkout.getOrder(this.orderNo);
      if (!this.closed) this.displayOrder(checkout.orderView(row));
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
    if (!this.closed && this.autoPay && this.data.order?.canPay) {
      this.autoPay = false;
      return this.payLive();
    }
  },

  async payLive() {
    if (!this.data.live || !this.data.order?.canPay || this.data.paying || this.data.loading) return;
    this.setData({ paying: true, error: '' });
    try {
      await checkout.startPayment(this.orderNo, this.data.order.simulate, this.data.order.total);
      if (!this.closed) await this.checkPayment();
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ paying: false });
    }
  },

  async checkPayment() {
    const row = await checkout.syncPayment(this.orderNo);
    if (!this.closed) this.displayOrder(checkout.orderView(row));
  },

  async refreshPayment() {
    if (this.data.loading || this.data.paying) return;
    this.setData({ loading: true, error: '' });
    try {
      await this.checkPayment();
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  },

  displayOrder(order) {
    clearTimeout(this.expireTimer);
    if (!order) return;
    if (!order.credential) {
      this.setData({ order, expired: false, rows: [] });
      return;
    }
    const remaining = order.credential.expiresAt - Date.now();
    const expired = remaining <= 0;
    this.setData({ order, expired, rows: expired ? [] : makeMatrix(order.credential.code) });
    if (!expired) {
      this.expireTimer = setTimeout(() => this.setData({ expired: true, rows: [] }), remaining);
    }
  },

  refresh() {
    if (this.data.live) return this.refreshLiveCredential();
    try {
      this.displayOrder(renewCredential(this.orderNo));
    } catch {
      wx.showToast({ title: '凭证刷新失败，请重试', icon: 'none' });
    }
  },

  async refreshLiveCredential() {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      await checkout.refreshCredential(this.orderNo);
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
      return;
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
    if (!this.closed) return this.loadLive();
  },

  copyCode() {
    if (!this.data.order?.credential) return;
    if (Date.now() >= this.data.order.credential.expiresAt) {
      this.displayOrder(this.data.order);
      return;
    }
    wx.setClipboardData({ data: this.data.order.credential.code });
  },

  viewOrders() {
    wx.redirectTo({ url: '/pages/orders/index' });
  },

  refund() {
    const order = this.data.order;
    if (!order || this.data.refunding) return;
    const reasons = ['计划有变', '选错项目', '重复支付', '其他原因'];
    wx.showActionSheet({
      itemList: reasons,
      success: ({ tapIndex }) => {
        const reason = reasons[tapIndex];
        wx.showModal({
          title: '确认退款', content: '将按原支付渠道全额退回 ¥' + order.total + '，退款原因：' + reason + '。',
          success: async ({ confirm }) => {
            if (!confirm) return;
            this.setData({ refunding: true });
            try {
              if (this.data.live) await checkout.refundOrder(this.orderNo, reason);
              else refundDemoOrder(this.orderNo, reason);
              wx.showToast({ title: '退款已原路退回', icon: 'none' });
              if (this.data.live) await this.loadLive();
              else this.displayOrder(getOrder(this.orderNo));
            } catch (error) {
              wx.showToast({ title: error.message || '退款失败，请重试', icon: 'none' });
            } finally {
              if (!this.closed) this.setData({ refunding: false });
            }
          }
        });
      }
    });
  }
}));
