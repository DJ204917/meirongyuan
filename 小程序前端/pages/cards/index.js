const { rolePage, isPreview, customerGet, customerPost } = require('../../services/session');
const { getOverview, listConsumption, dateText } = require('../../services/member');
const { getSettings } = require('../../services/catalog-settings');
const { requestId } = require('../../services/checkout');
const extra = require('../../services/member-extra');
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

function clockText(seconds) {
  return String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
}

Page(rolePage('customer', {
  data: { stored: null, sessions: null, sessionsLow: false, sessionsCanUse: false, sessionUseId: extra.SESSION_CARD_ID,
    demoCards: [], consumption: [], cardNote: '', cards: [], preview: false, loading: false, error: '',
    hasStoredCard: false, showRecharge: false, rechargeAmount: '', rechargeCardId: '', recharging: false,
    useSheet: null, useRows: [], useLeft: 0, useClock: '05:00', useExpired: false, useBusy: false },
  onShow() {
    const preview = isPreview();
    this.setData({ preview });
    if (!preview) return this.refresh();
    const { member } = getOverview();
    const settings = getSettings();
    const sessions = member.sessionCard;
    this.setData({
      stored: member.storedCard, sessions,
      sessionsLow: !!sessions && Number(sessions.remaining) <= Number(settings.low_card_threshold),
      sessionsCanUse: !!sessions && Number(sessions.remaining) > 0,
      demoCards: extra.purchasedCards(),
      consumption: listConsumption().slice(0, 3), cardNote: settings.cardNote
    });
  },
  async refresh() {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const [{ cards }, { items }] = await Promise.all([customerGet('/member/cards'), customerGet('/member/consumption')]);
      const rows = cards.map(card => ({ ...card, scope: card.all_stores ? '全门店通用' : card.stores.join('、'),
        canUse: Number(card.card_type) === 2 && Number(card.status) === 1 && Number(card.remain_times) > 0
          && (!card.expire_at || card.expire_at >= dateText(Date.now(), false)) }));
      this.setData({ cards: rows, hasStoredCard: rows.some(card => Number(card.card_type) === 1),
        consumption: items.slice(0, 3).map(row => ({
          id: String(row.id), name: row.project_name || '护理服务', time: row.verified_at, staff: row.staff_name || '门店服务',
          store: row.store_name, change: row.times ? '扣 ' + row.times + ' 次' : '¥' + row.amount,
        })) });
    } catch (error) {
      this.setData({ error: error.message });
    } finally {
      this.setData({ loading: false });
    }
  },
  onHide() { clearTimeout(this.useTimer); },
  onUnload() { clearTimeout(this.useTimer); },
  openUse(event) {
    const id = String(event.currentTarget.dataset.cardid || '');
    const card = id === extra.SESSION_CARD_ID ? { canUse: this.data.sessionsCanUse }
      : (this.data.preview ? this.data.demoCards : this.data.cards).find(item => String(item.id) === id);
    if (!card || !card.canUse) { wx.showToast({ title: '这张次卡当前不可扣次', icon: 'none' }); return; }
    return this.issueUse(id);
  },
  refreshUse() { return this.data.useSheet ? this.issueUse(this.data.useSheet.card_id) : undefined; },
  async issueUse(cardId) {
    if (this.data.useBusy) return;
    this.setData({ useBusy: true });
    try {
      const credential = this.data.preview ? extra.issueCardUse(cardId)
        : await customerPost('/member/card-use', { card_id: cardId, request_id: requestId() });
      this.showUse(credential);
    } catch (error) {
      wx.showToast({ title: error.message, icon: 'none' });
    } finally {
      this.setData({ useBusy: false });
    }
  },
  showUse(credential) {
    clearTimeout(this.useTimer);
    const expiresAt = Number(credential.expires_at) * 1000;
    const left = Math.max(0, Math.round((expiresAt - Date.now()) / 1000));
    this.setData({ useSheet: { ...credential, name: credential.top_name + '次卡' },
      useRows: makeMatrix(credential.code), useExpired: left <= 0, useLeft: left, useClock: clockText(left) });
    this.useTimer = setInterval(() => {
      const remain = Math.max(0, Math.round((expiresAt - Date.now()) / 1000));
      if (remain <= 0) {
        clearTimeout(this.useTimer);
        this.setData({ useLeft: 0, useClock: '00:00', useExpired: true, useRows: [] });
        return;
      }
      this.setData({ useLeft: remain, useClock: clockText(remain) });
    }, 1000);
  },
  closeUse() {
    clearTimeout(this.useTimer);
    this.setData({ useSheet: null, useRows: [], useExpired: false, useLeft: 0, useClock: '05:00' });
  },
  copyUseCode() {
    if (!this.data.useSheet) return;
    wx.setClipboardData({ data: this.data.useSheet.code, success: () => wx.showToast({ title: '凭证码已复制', icon: 'none' }) });
  },
  openRecharge(event) {
    this.setData({ showRecharge: true, rechargeAmount: '', rechargeCardId: event.currentTarget.dataset.cardid || '' });
  },
  closeRecharge() { if (!this.data.recharging) this.setData({ showRecharge: false }); },
  stopTap() {},
  setRechargeAmount(event) { this.setData({ rechargeAmount: event.detail.value }); },
  submitRecharge() {
    const amount = this.data.rechargeAmount.trim();
    if (!/^(?:[1-9]\d{0,3}|5000)(?:\.\d{1,2})?$/.test(amount)) {
      wx.showToast({ title: '请输入 ¥1–¥5,000', icon: 'none' }); return;
    }
    if (this.data.recharging) return;
    wx.showModal({ title: '确认模拟充值', content: '充值 ¥' + amount + '。本地模拟，不会实际付款，也不赠送余额。',
      confirmText: '确认充值', success: async ({ confirm }) => {
        if (!confirm) return;
        this.setData({ recharging: true });
        try {
          await customerPost('/member/recharge', { amount, ...(this.data.rechargeCardId ? { card_id: this.data.rechargeCardId } : {}), request_id: requestId() });
          this.setData({ showRecharge: false });
          wx.showToast({ title: '充值成功', icon: 'success' });
          await this.refresh();
        } catch (error) { wx.showToast({ title: error.message, icon: 'none' }); }
        finally { this.setData({ recharging: false }); }
      }
    });
  },
}));
