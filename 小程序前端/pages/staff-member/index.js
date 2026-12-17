const { rolePage, staffGet, staffPost, loginRequestId } = require('../../services/session');
const { searchMembers, getMember } = require('../../services/staff-store');
const { chooseProject } = require('../../services/staff-checkout');
const { isLiveStaff } = require('../../services/live-staff');

function summary(row) {
  return { id: String(row.id), name: row.name, mobile: row.phone_masked, level: row.member_no,
    displayId: row.display_id || row.phone_masked || row.member_no || '' };
}

function historyRow(row) {
  const label = Number(row.times) ? '扣次' : Number(row.consume_type) === 2 ? '扣款' : '实付';
  return { id: String(row.id), name: row.project_name || '护理核销', time: row.verified_at.slice(0, 16),
    staff: row.beautician_name || row.operator_name || '门店', label,
    change: label + (Number(row.times) ? ' ' + row.times + ' 次' : ' ¥' + row.amount) };
}

function readScan(row) {
  if (!row) return null;
  const parse = value => { try { return JSON.parse(value); } catch { return null; } };
  const names = { dry: '干性', normal: '中性', oily: '油性', mixed: '混合性' };
  const issues = parse(row.issue_json);
  const tags = Array.isArray(issues) ? issues.map(i => i?.label || i?.name || i?.key || i).filter(i => typeof i === 'string') : [];
  const advice = Object.values(parse(row.script_snapshot) || {}).flat().map(i => i?.content || i).filter(i => typeof i === 'string').join('\n');
  return { date: row.created_at, type: names[row.skin_type] || '面部护理', water: parse(row.metrics_json)?.water ?? null,
    issues: tags, summary: tags.join(' · '), advice: advice || '本次未记录护理建议' };
}

Page(rolePage('staff', {
  data: { query: '', members: [], profile: null, mode: '', showAll: false, showReport: false,
    live: false, loading: false, error: '', projects: [], hasMore: false, page: 1,
    showRecharge: false, rechargeAmount: '', rechargeCards: [], rechargeIndex: 0, recharging: false },
  onLoad(options) {
    this.memberId = options.id || '';
    this.setData({ mode: options.mode || '', live: isLiveStaff() });
  },
  onShow() { return this.search(); },
  setQuery(event) { this.setData({ query: event.detail.value }); },
  search() {
    if (this.data.live) return this.searchLive(1);
    this.setData({ members: searchMembers(this.data.query), profile: this.memberId ? getMember(this.memberId) : null });
  },
  async searchLive(page) {
    const searchId = (this.searchId ?? 0) + 1;
    this.searchId = searchId;
    this.setData({ loading: true, error: '', projects: [] });
    try {
      if (this.memberId) {
        const { record, assets, history, scan, can_verify, has_history, can_recharge, stored_cards } = await staffGet('/members/' + this.memberId);
        if (searchId !== this.searchId) return;
        const report = readScan(scan);
        const last = history[0];
        const recent = last ? [last.verified_at.slice(0, 10), last.project_name, last.beautician_name || last.operator_name].filter(Boolean).join(' · ') : '';
        this.setData({ historyPage: 1, moreHistory: has_history, profile: {
          ...summary(record), initial: (record.name || '客').slice(0, 1), birthday: record.birthday?.slice(5) || '',
          visits: record.visit_count, recent, spentText: record.total_amount, hasAssets: Boolean(assets), canVerify: can_verify,
          canRecharge: Boolean(can_recharge), storedCards: (stored_cards || []).map(card => ({
            id: String(card.id), card_no: card.card_no, balance: card.balance, gift_balance: card.gift_balance,
            label: card.card_no + ' · ¥' + card.balance + (Number(card.gift_balance) ? ' + 赠送 ¥' + card.gift_balance : '')
          })),
          balanceText: assets?.balance, sessions: assets?.times, points: assets?.points,
          report, skin: report ? [report.type, ...report.issues] : [], history: history.map(historyRow),
        } });
        return;
      }
      const result = await staffGet('/members', { kw: this.data.query.trim(), page });
      if (searchId !== this.searchId) return;
      const rows = result.rows.map(summary);
      this.setData({ members: page === 1 ? rows : this.data.members.concat(rows), profile: null, page, hasMore: result.has_more });
    } catch (error) {
      if (searchId === this.searchId) this.setData({ error: error.message, profile: null });
    } finally {
      if (searchId === this.searchId) this.setData({ loading: false });
    }
  },
  async nextHistory() {
    if (this.data.loading) return;
    const member = this.memberId;
    this.setData({ loading: true });
    try {
      const result = await staffGet('/consumption', { member_id: member, page: this.data.historyPage + 1 });
      if (member === this.memberId) this.setData({ 'profile.history': this.data.profile.history.concat(result.rows.map(historyRow)),
        moreHistory: result.has_more, historyPage: result.page });
    } catch (e) { wx.showToast({ title: e.message, icon: 'none' }); }
    finally { this.setData({ loading: false }); }
  },
  nextPage() {
    if (!this.data.loading && this.data.hasMore) return this.searchLive(this.data.page + 1);
  },
  openMember(event) {
    this.memberId = event.currentTarget.dataset.id;
    this.setData({ showAll: false, showReport: false });
    this.search();
    wx.pageScrollTo({ scrollTop: 0, duration: 0 });
  },
  backToList() { this.memberId = ''; this.search(); },
  toggleHistory() { this.setData({ showAll: !this.data.showAll }); },
  toggleReport() { this.setData({ showReport: !this.data.showReport }); },
  openRecharge() {
    this.setData({ showRecharge: true, rechargeAmount: '', rechargeIndex: 0,
      rechargeCards: this.data.profile?.storedCards || [] });
  },
  closeRecharge() { if (!this.data.recharging) this.setData({ showRecharge: false }); },
  stopTap() {},
  setRechargeAmount(event) { this.setData({ rechargeAmount: event.detail.value }); },
  selectRechargeCard(event) { this.setData({ rechargeIndex: Number(event.detail.value) || 0 }); },
  async submitRecharge() {
    const amount = this.data.rechargeAmount.trim();
    if (!/^(?:[1-9]\d{0,3}|5000)(?:\.\d{1,2})?$/.test(amount)) {
      wx.showToast({ title: '请输入 ¥1–¥5,000', icon: 'none' }); return;
    }
    this.setData({ recharging: true });
    try {
      const card = this.data.rechargeCards[this.data.rechargeIndex];
      await staffPost('/members/' + this.memberId + '/recharge', {
        amount, ...(card ? { card_id: card.id } : {}), note: '门店协助模拟充值', request_id: loginRequestId()
      });
      this.setData({ showRecharge: false });
      wx.showToast({ title: '模拟充值成功', icon: 'success' });
      await this.searchLive(1);
    } catch (error) {
      wx.showToast({ title: error.message, icon: 'none' });
    } finally { this.setData({ recharging: false }); }
  },
  async startOrder() {
    if (!this.data.live) return chooseProject(this.memberId);
    try {
      const { projects } = await staffGet('/catalog');
      this.setData({ projects, error: projects.length ? '' : '本店暂无可下单项目' }, () => {
        if (projects.length) wx.pageScrollTo({ selector: '#projects', duration: 200 });
      });
    } catch (error) {
      this.setData({ error: error.message });
    }
  },
  openProject(event) {
    const project = this.data.projects.find(item => String(item.id) === String(event.currentTarget.dataset.id));
    if (!this.memberId || !project) return;
    wx.navigateTo({ url: '/pages/config/index?id=' + project.id + '&member=' + this.memberId });
  },
}));
