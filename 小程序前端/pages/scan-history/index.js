const { rolePage, customerGet, customerPost, customerDelete, isPreview, selectedStore, selectCustomerStore } = require('../../services/session');
const { listReports } = require('../../services/member');
const { requestId } = require('../../services/checkout');

const skinNames = { oily: '油性', dry: '干性', normal: '中性', mixed: '混合性' };
const severityRank = { 轻微: 1, 轻度: 2, 中度: 3, 重度: 4 };

function severityOf(report, key) {
  const issue = (report.issues || []).find(item => item.key === key);
  return issue ? issue.severity : '未检出';
}

function comparisonOf(current, previous, advice) {
  const delta = current.water - previous.water;
  const waterText = delta === 0 ? '水分持平' : delta > 0 ? '水分提升 ' + delta + ' 个点' : '水分下降 ' + (-delta) + ' 个点';
  const before = severityRank[severityOf(previous, 'pore')] || 0;
  const after = severityRank[severityOf(current, 'pore')] || 0;
  const poreText = !before && !after ? '毛孔未检出' : after < before ? '毛孔明显改善' : after > before ? '毛孔需加强护理' : '毛孔状态稳定';
  return {
    current, previous, delta,
    pore: severityOf(previous, 'pore') + ' → ' + severityOf(current, 'pore'),
    dull: severityOf(previous, 'dull') + ' → ' + severityOf(current, 'dull'),
    conclusion: waterText + '，' + poreText, advice
  };
}

Page(rolePage('customer', {
  data: {
    reports: [], comparison: null, live: false, loading: false, error: '',
    appointment: null, suggestedDate: '', booking: false
  },
  onShow() {
    if (!isPreview()) return this.refresh();
    const reports = listReports();
    const [current, previous] = reports;
    const comparison = current && previous ? { current, previous, delta: current.water - previous.water, advice: current.advice } : null;
    this.setData({ reports, comparison });
  },
  async refresh() {
    if (this.data.loading) return;
    this.setData({ live: true, loading: true, error: '' });
    try {
      const { reports } = await customerGet('/member/scans');
      const mapped = reports.map(row => ({
        id: String(row.id), type: skinNames[row.skin_type] || row.project_name || '面部护理',
        date: row.created_at, store: row.store_name, water: row.water, issues: row.issues || []
      }));
      let comparison = null;
      if (mapped.length >= 2) {
        let advice = '';
        try {
          const { report } = await customerGet('/member/scans/' + mapped[0].id);
          advice = report.guidance?.care?.content || '';
        } catch { advice = ''; }
        comparison = comparisonOf(mapped[0], mapped[1], advice);
      }
      this.setData({ reports: mapped, comparison });
      this.loadAppointment();
    } catch (error) {
      this.setData({ error: error.message });
    } finally {
      this.setData({ loading: false });
    }
  },
  async loadAppointment() {
    try {
      const result = await customerGet('/member/scan-appointment');
      if (!this.closed) this.setData({
        appointment: result.appointment, suggestedDate: result.suggested_date,
        suggestedLabel: this.monthLabel(result.suggested_date)
      });
    } catch { /* 预约信息加载失败不阻塞记录列表 */ }
  },
  monthLabel(date) {
    const [year, month] = String(date || '').split('-');
    return year && month ? year + ' 年 ' + Number(month) + ' 月' : '';
  },
  async ensureStore() {
    const selected = selectedStore();
    if (selected) return selected;
    const { stores, preferred_store_id } = await customerGet('/stores');
    const preferred = stores.find(store => Number(store.id) === Number(preferred_store_id)) || stores[0];
    if (!preferred) throw new Error('暂无可预约门店');
    if (stores.length === 1 || Number(preferred_store_id) === Number(preferred.id)) {
      selectCustomerStore(preferred.id);
      return preferred.id;
    }
    return new Promise((resolve, reject) => {
      wx.showActionSheet({
        itemList: stores.map(store => store.name),
        success: result => { selectCustomerStore(stores[result.tapIndex].id); resolve(stores[result.tapIndex].id); },
        fail: () => reject(new Error('已取消选择门店'))
      });
    });
  },
  async book() {
    if (this.data.booking) return;
    this.setData({ booking: true });
    try {
      const storeId = await this.ensureStore();
      await customerPost('/member/scan-appointment', { store_id: storeId, request_id: requestId() });
      wx.showToast({ title: '预约成功', icon: 'success' });
      await this.loadAppointment();
    } catch (error) {
      wx.showToast({ title: error.message || '预约失败，请重试', icon: 'none' });
    } finally { this.setData({ booking: false }); }
  },
  async cancel() {
    const appointment = this.data.appointment;
    if (!appointment) return;
    const confirmed = await new Promise(resolve => wx.showModal({
      title: '取消预约', content: '取消后到期提醒将不再展示，可重新预约。',
      success: result => resolve(result.confirm), fail: () => resolve(false)
    }));
    if (!confirmed) return;
    try {
      await customerDelete('/member/scan-appointment/' + appointment.id);
      await this.loadAppointment();
    } catch (error) {
      wx.showToast({ title: error.message || '取消失败，请重试', icon: 'none' });
    }
  },
  onUnload() { this.closed = true; }
}));