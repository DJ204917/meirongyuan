const { selectedStore, rolePage, isPreview, customerGet, customerPost, loginRequestId } = require('../../services/session');
const { getPointsMall, exchangeReward, newKey, formatPoints } = require('../../services/member');
const { productImageUrl } = require('../../services/api');

Page(rolePage('customer', {
  data: { goods: [], entries: [], balance: '', available: 0, showLedger: false, submitting: false,
    live: false, loading: false, error: '', storeId: 0, storeName: '', stores: [], exchanges: [], enabled: false },
  onShow() {
    if (!isPreview()) {
      this.setData({ live: true });
      return this.load(selectedStore() || this.data.storeId);
    }
    this.setData(getPointsMall());
  },
  async load(storeId = this.data.storeId) {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const result = await customerGet('/points/goods', { store_id: storeId });
      const goods = result.goods.map(item => ({ ...item, id: String(item.id), image: productImageUrl(item.image),
        costText: formatPoints(item.points_need),
        available: item.stock > 0 && result.balance >= item.points_need }));
      this.setData({ goods, entries: result.entries.map(row => ({
        id: String(row.id), name: row.remark || '积分变动', time: row.created_at,
        change: row.points_delta > 0 ? '+' + row.points_delta : String(row.points_delta),
      })), balance: formatPoints(result.balance), stores: result.stores, storeId: result.store_id, enabled: result.enabled,
        storeName: result.stores.find(store => Number(store.id) === result.store_id)?.name || '',
        exchanges: result.exchanges, available: goods.filter(item => item.available).length });
    } catch (error) {
      this.setData({ error: error.message });
    } finally {
      this.setData({ loading: false });
    }
  },
  retry() { return this.load(); },
  chooseStore(event) {
    const store = this.data.stores[Number(event.detail.value)];
    if (store) return this.load(Number(store.id));
  },
  toggleLedger() {
    this.setData({ showLedger: !this.data.showLedger });
  },
  redeem(event) {
    if (this.data.submitting) return;
    const item = this.data.goods.find((reward) => String(reward.id) === String(event.currentTarget.dataset.id));
    if (!item || !item.available) return;
    this.setData({ submitting: true });
    wx.showModal({
      title: '确认兑换',
      content: '用 ' + item.costText + ' 积分兑换「' + item.name + '」？',
      success: async ({ confirm }) => {
        if (!confirm) return this.setData({ submitting: false });
        try {
          const exchange = this.data.live ? await this.debitLive(item) : exchangeReward(item.id, newKey());
          if (this.data.live) await this.load();
          else this.setData({ ...getPointsMall(), showLedger: true });
          wx.showModal({
            title: '兑换成功',
            content: (this.data.live ? '到店领取码 ' : '演示领取码 ') + exchange.code,
            confirmText: '复制领取码',
            cancelText: '关闭',
            success: (result) => {
              if (result.confirm) wx.setClipboardData({ data: exchange.code });
            }
          });
        } catch (error) {
          wx.showToast({ title: error.message || '兑换失败，请重试', icon: 'none' });
        } finally {
          this.setData({ submitting: false });
        }
      },
      fail: () => this.setData({ submitting: false })
    });
  },
  async debitLive(item) {
    const key = this.data.storeId + ':' + item.id;
    if (this.attempt?.key !== key) this.attempt = { key, request: loginRequestId() };
    const result = await customerPost('/points/exchange', { goods_id: Number(item.id), store_id: this.data.storeId, request_id: this.attempt.request });
    this.attempt = null;
    return { code: result.redeem_code };
  },
  copyExchange(event) {
    wx.setClipboardData({ data: event.currentTarget.dataset.code });
  }
}));
