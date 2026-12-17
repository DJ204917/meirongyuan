const { rolePage, customerGet, customerDelete, isPreview } = require('../../services/session');
const { listReports } = require('../../services/member');
const { getProject } = require('../../services/catalog');

const skinNames = { oily: '油性皮肤', dry: '干性皮肤', normal: '中性皮肤', mixed: '混合性皮肤' };
const issueNames = { acne: '痘痘', pore: '毛孔粗大', spot: '色斑', redness: '红血丝', blackhead: '黑头', dull: '肤色暗沉' };
const levelNames = { 1: '偏低', 2: '偏低', 3: '中等', 4: '良好', 5: '良好' };
const severityRank = { 轻微: 1, 轻度: 2, 中度: 3, 重度: 4 };

function severityOf(issues, key) {
  const issue = (issues || []).find(item => item.name === issueNames[key]);
  return issue ? issue.severity : '未检出';
}

function changeText(current, previous, key, noun) {
  const before = severityRank[severityOf(previous, key)] || 0;
  const after = severityRank[severityOf(current, key)] || 0;
  if (!before && !after) return noun + '未检出';
  if (after < before) return key === 'pore' ? '毛孔由' + severityOf(previous, key) + '转' + severityOf(current, key) : noun + '减轻';
  if (after > before) return noun + '需加强护理';
  return noun + '状态稳定';
}

function comparisonOf(current, previous) {
  return {
    date: String(previous.date).slice(5, 10), water: previous.water, delta: current.water - previous.water,
    subtitle: changeText(current.issues, previous.issues, 'pore', '毛孔') + '，' + changeText(current.issues, previous.issues, 'redness', '红血丝')
  };
}

function viewOf(raw, live) {
  const issues = live ? (raw.issues || [])
    : (raw.issues || []).map(text => { const [name, severity] = text.split(' · '); return { name, severity }; });
  const water = live ? (raw.metrics?.water_pct ?? raw.water ?? null) : (raw.water ?? null);
  const collagenLevel = live ? raw.metrics?.collagen_level : raw.collagenLevel;
  const textureLevel = live ? raw.metrics?.texture_level : raw.textureLevel;
  const detected = issues.map(item => item.name);
  const others = ['纹理' + (levelNames[textureLevel] || '中等')]
    .concat(Object.values(issueNames).filter(name => !detected.includes(name)).map(name => name + '未检出'))
    .concat(['胶原' + (levelNames[collagenLevel] || '中等')]).join(' · ');
  return {
    id: String(raw.id), date: live ? raw.created_at : raw.date,
    type: live ? (skinNames[raw.skin_type] || '面部护理报告') : raw.type,
    confidence: live ? Math.round((raw.skin_confidence || 0) * 100) : raw.confidence,
    summary: live ? (raw.guidance?.skin?.content || '') : raw.summary,
    advice: live ? (raw.guidance?.care?.content || '') : raw.advice,
    issues, issueTexts: issues.map(item => item.name + ' · ' + item.severity), issueCount: issues.length,
    water, waterLabel: water == null ? '' : (water < 45 ? '偏低' : water <= 60 ? '正常' : '良好'),
    collagen: levelNames[collagenLevel] || null, collagenPct: collagenLevel ? collagenLevel * 20 : 0,
    others
  };
}

Page(rolePage('customer', {
  data: { report: null, project: null, comparison: null, loading: false, error: '', live: false, deleting: false },
  onLoad(options) {
    if (!isPreview()) {
      this.reportId = options.report;
      this.setData({ live: true });
      return this.refresh();
    }
    const reports = listReports();
    const index = reports.findIndex(item => item.id === options.report);
    const raw = index >= 0 ? reports[index] : null;
    const project = getProject(options.id);
    const report = raw ? viewOf(raw, false) : null;
    const previous = index >= 0 ? reports[index + 1] : null;
    this.setData({
      report, project: project && project.needScan ? project : null,
      comparison: report && previous ? comparisonOf(report, viewOf(previous, false)) : null
    });
  },
  async refresh() {
    if (!/^[1-9]\d{0,19}$/.test(String(this.reportId)) || this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const { report } = await customerGet('/member/scans/' + this.reportId);
      const view = viewOf(report, true);
      this.setData({ report: view, project: report.project_id ? { id: report.project_id } : null });
      this.loadComparison(view);
    } catch (error) {
      this.setData({ error: error.message });
    } finally {
      this.setData({ loading: false });
    }
  },
  async loadComparison(view) {
    try {
      const { reports } = await customerGet('/member/scans');
      const index = reports.findIndex(row => String(row.id) === view.id);
      const previous = index >= 0 ? reports[index + 1] : null;
      if (!previous || view.water == null) return this.setData({ comparison: null });
      this.setData({ comparison: comparisonOf(view, viewOf(previous, true)) });
    } catch { this.setData({ comparison: null }); }
  },
  async remove() {
    if (this.data.deleting) return;
    const confirmed = await new Promise(resolve => wx.showModal({
      title: '删除这份报告', content: '删除后历史列表与对比不再包含本报告，不可恢复。订单与积分不受影响。',
      confirmText: '删除', confirmColor: '#4a3138',
      success: result => resolve(result.confirm), fail: () => resolve(false)
    }));
    if (!confirmed) return;
    this.setData({ deleting: true });
    try {
      await customerDelete('/member/scans/' + this.reportId);
      wx.showToast({ title: '已删除', icon: 'success' });
      wx.navigateBack({ fail: () => wx.redirectTo({ url: '/pages/scan-history/index' }) });
    } catch (error) {
      wx.showToast({ title: error.message || '删除失败，请重试', icon: 'none' });
    } finally { this.setData({ deleting: false }); }
  },
  configure() {
    const { report, project } = this.data;
    wx.redirectTo({ url: '/pages/config/index?id=' + project.id + '&scanId=' + report.id + '&fresh=1' });
  }
}));