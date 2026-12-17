const { rolePage, isPreview, customerGet, customerPost, customerDelete, selectedStore } = require('../../services/session');
const { requestId } = require('../../services/checkout');
const extra = require('../../services/member-extra');
const demoStores = require('../../data/demo-store').stores;

const SLOTS = [{ id: 1, name: '上午 09:00-12:00' }, { id: 2, name: '下午 12:00-18:00' }, { id: 3, name: '晚间 18:00-21:00' }];

function day(offset) {
  const date = new Date();
  date.setHours(0, 0, 0, 0);
  date.setDate(date.getDate() + offset);
  const pad = part => String(part).padStart(2, '0');
  return [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join('-');
}

Page(rolePage('customer', {
  data: { preview: false, loading: true, error: '', stores: [], storeIndex: 0, appointment: null,
    visitDate: day(1), minDate: day(0), maxDate: day(30), slot: 2, slots: SLOTS, note: '', submitting: false, cancelling: false },
  onShow() { return this.refresh(); },
  onUnload() { this.closed = true; },
  onPullDownRefresh() { return Promise.resolve(this.refresh()).finally(() => wx.stopPullDownRefresh()); },
  async refresh() {
    if (this.loading) return;
    this.loading = true;
    const preview = isPreview();
    this.setData({ preview, loading: true, error: '' });
    try {
      let stores, appointment;
      if (preview) {
        stores = demoStores.map(store => ({ id: store.id, name: store.name }));
        appointment = extra.currentVisit().appointment;
      } else {
        const [storeResult, current] = await Promise.all([customerGet('/stores'), customerGet('/member/visit-appointment')]);
        stores = (storeResult.stores || []).map(store => ({ id: store.id, name: store.name }));
        appointment = current.appointment;
        this.preferred = Number(storeResult.preferred_store_id) || 0;
      }
      if (this.closed) return;
      const current = preview ? 'yuechi' : (selectedStore() || this.preferred);
      let index = stores.findIndex(store => String(store.id) === String(current));
      if (index < 0) index = 0;
      this.setData({ stores, storeIndex: index, appointment, loading: false });
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message || '预约信息加载失败', loading: false });
    } finally { this.loading = false; }
  },
  chooseStore(event) { this.setData({ storeIndex: Number(event.detail.value) }); },
  chooseDate(event) { this.setData({ visitDate: event.detail.value }); },
  chooseSlot(event) { this.setData({ slot: Number(event.currentTarget.dataset.id) }); },
  setNote(event) { this.setData({ note: event.detail.value }); },
  async submit() {
    if (this.data.submitting || !this.data.stores.length) return;
    const store = this.data.stores[this.data.storeIndex];
    const note = this.data.note.trim();
    const id = requestId();
    this.setData({ submitting: true });
    try {
      if (this.data.preview) extra.bookVisit(store.id, this.data.visitDate, this.data.slot, note, id);
      else await customerPost('/member/visit-appointment', { store_id: store.id, visit_date: this.data.visitDate, time_slot: this.data.slot, note, request_id: id });
      wx.showToast({ title: '预约成功', icon: 'success' });
      this.setData({ note: '' });
      await this.refresh();
    } catch (error) {
      wx.showToast({ title: error.message || '预约失败，请重试', icon: 'none' });
    } finally { this.setData({ submitting: false }); }
  },
  cancel() {
    const appointment = this.data.appointment;
    if (!appointment || this.data.cancelling) return;
    wx.showModal({ title: '取消到店预约', content: '取消后门店跟进将关闭，可重新选择日期与时段。', confirmText: '取消预约', cancelText: '保留',
      success: async ({ confirm }) => {
        if (!confirm) return;
        this.setData({ cancelling: true });
        try {
          if (this.data.preview) extra.cancelVisit(appointment.id);
          else await customerDelete('/member/visit-appointment/' + appointment.id);
          wx.showToast({ title: '已取消', icon: 'none' });
          await this.refresh();
        } catch (error) { wx.showToast({ title: error.message || '取消失败，请重试', icon: 'none' }); }
        finally { this.setData({ cancelling: false }); }
      }
    });
  }
}));