const { rolePage, staffGet, staffPost } = require('../../services/session');
const { getMember, findVerification, verifyOrder, findCardUse, verifyCardUse, listVerifications } = require('../../services/staff-store');
const { isLiveStaff, asOrder } = require('../../services/live-staff');

Page(rolePage('staff', {
  data: { query: '', candidates: [], cardUse: null, records: [], message: '', busy: false, live: false },
  onLoad(options) {
    this.setData({ live: isLiveStaff() });
    if (this.data.live) return options.member ? this.searchLive(options.member) : undefined;
    if (options.member) {
      const member = getMember(options.member);
      if (member) { this.setData({ query: member.tail }); this.search(); }
    }
  },
  onShow() { return this.refresh(); },
  moreRecords() { return this.refresh(this.page + 1); },
  async refresh(page = 1) {
    if (!this.data.live) {
      const today = require('../../services/member').dateText(Date.now(), false);
      const records = listVerifications().filter(row => row.timeText.startsWith(today));
      return this.setData({ records, total: records.length });
    }
    if (this.fetching) return;
    this.fetching = true;
    try {
      const { rows, total, has_more } = await staffGet('/consumption', { view: 'today', page });
      const records = rows.map(row => ({ orderNo: String(row.id), name: row.display_id || row.member_name, projectName: row.project_name || '护理核销',
        timeText: row.verified_at.slice(11, 16), staff: row.beautician_name || row.operator_name || '门店',
        change: Number(row.times) ? '扣次 ' + row.times : (Number(row.consume_type) === 2 ? '扣款 ¥' : '实付 ¥') + row.amount }));
      this.page = page;
      this.setData({ total, more: has_more, records: page === 1 ? records : this.data.records.concat(records) });
    } catch (error) {
      this.setData({ message: error.message });
    } finally { this.fetching = false; }
  },
  completed(message) {
    this.setData({ candidates: [], message });
    wx.showModal({ title: '已完成核销', content: message, showCancel: false, confirmText: '回工作台',
      success: () => wx.reLaunch({ url: '/pages/staff-workbench/index' }) });
  },
  setQuery(event) {
    this.setData({ query: event.detail.value, candidates: [], cardUse: null, message: '' });
  },
  scan() {
    wx.scanCode({
      onlyFromCamera: true, scanType: ['qrCode'],
      success: ({ result }) => { this.setData({ query: result }); this.search(); },
      fail: (error) => {
        if (!String(error.errMsg).includes('cancel')) this.setData({ message: '暂时无法扫码，可复制凭证码后手动查询。' });
      }
    });
  },
  search() {
    if (this.data.live) return this.searchLive();
    const input = this.data.query.trim();
    if (/^KU-/i.test(input)) {
      try {
        this.setData({ cardUse: findCardUse(input), candidates: [], message: '' });
      } catch (error) {
        this.setData({ cardUse: null, candidates: [], message: error.message });
      }
      return;
    }
    try {
      const candidates = findVerification(input);
      this.setData({ candidates, cardUse: null, message: candidates.length ? '' : '未找到待核销订单' });
    } catch (error) {
      this.setData({ candidates: [], cardUse: null, message: error.message });
    }
  },
  async searchLive(memberId) {
    const code = this.data.query.trim();
    if ((!code && !memberId) || this.data.busy) return;
    this.setData({ busy: true, message: '', candidates: [], cardUse: null });
    try {
      const { orders, matched_credential, card_use } = await staffPost('/verify/parse', memberId ? { member_id: memberId } : { code });
      if (this.data.query.trim() !== code) return;
      this.credential = matched_credential ? code : '';
      if (card_use) {
        this.setData({ cardUse: card_use, candidates: [], message: '' });
        return;
      }
      const candidates = orders.map(row => {
        const order = asOrder(row);
        const methods = [];
        if (order.actions.settle) methods.push({ id: 'settle', label: '确认已收现金 ¥' + order.total });
        if (order.actions.verify) methods.push({ id: 'verify', label: '确认护理完成并核销' });
        for (const card of order.cards) {
          methods.push({ id: 'card-' + card.id, cardId: card.id, label: Number(card.card_type) === 2
            ? '核销并扣 1 次 · ' + card.card_no : '核销并扣 ¥' + order.total + ' · ' + card.card_no });
        }
        return { ...order, methods };
      });
      this.setData({ candidates, cardUse: null, message: candidates.length ? '' : '未找到对应订单' });
    } catch (error) {
      this.setData({ message: error.message });
    } finally {
      this.setData({ busy: false });
    }
  },
  settle(event) {
    if (this.confirming) return;
    const { no, method } = event.currentTarget.dataset;
    const order = this.data.candidates.find((item) => item.orderNo === no);
    const option = order && order.methods.find((item) => item.id === method);
    if (!option) return;
    if (this.data.live) return this.settleLive(order, option);
    const input = this.data.query.trim();
    this.confirming = true;
    const customer = order.customerId || order.memberName;
    wx.showModal({
      title: '确认核销',
      content: customer + ' · ' + order.projectName + '\n' + option.label,
      success: ({ confirm }) => {
        if (!confirm) return;
        try {
          const record = verifyOrder(no, method, input.startsWith('DEMO-') ? input : '');
          this.refresh();
          this.completed('已核销 · ' + record.change);
        } catch (error) {
          this.setData({ candidates: [], message: error.message || '核销失败，请重新查询' });
        }
      },
      complete: () => { this.confirming = false; }
    });
  },
  settleLive(order, option) {
    if (this.data.busy || this.confirming) return;
    this.confirming = true;
    const customer = order.customerId || order.memberName;
    wx.showModal({
      title: option.id === 'settle' ? '确认现金收款' : '确认核销',
      content: customer + ' · ' + order.projectName + '\n' + option.label,
      success: async ({ confirm }) => {
        if (!confirm) return;
        this.setData({ busy: true });
        try {
          const body = { id: order.id };
          if (this.credential) body.credential = this.credential;
          if (option.cardId) body.card_id = option.cardId;
          await staffPost(option.id === 'settle' ? '/order/settle' : '/verify', body);
          this.setData({ candidates: [], message: option.id === 'settle' ? '已确认收款，请在服务完成后核销' : '已完成核销' });
          if (option.id !== 'settle') this.completed(customer + ' · ' + order.projectName);
          else {
            this.setData({ query: order.orderNo, busy: false });
            await this.searchLive();
          }
        } catch (error) {
          this.setData({ message: error.message });
        } finally {
          this.setData({ busy: false });
        }
      },
      complete: () => { this.confirming = false; },
    });
  },
  confirmCardUse() {
    const preview = this.data.cardUse;
    if (!preview || this.confirming || this.data.busy) return;
    this.confirming = true;
    wx.showModal({
      title: '确认扣次',
      content: (preview.display_id || preview.member_name) + ' · ' + preview.top_name + '次卡\n扣 1 次 · 扣后剩 ' + (Number(preview.remain_times) - 1) + ' 次',
      confirmText: '确认扣次',
      success: async ({ confirm }) => {
        if (!confirm) return;
        this.setData({ busy: true });
        try {
          const result = this.data.live ? await staffPost('/verify/card-use', { code: preview.code }) : verifyCardUse(preview.code);
          this.setData({ cardUse: null, candidates: [], query: '' });
          await this.refresh();
          this.completed('已扣 1 次 · ' + preview.top_name + '次卡剩 ' + result.remain_times + ' 次');
        } catch (error) {
          this.setData({ cardUse: null, message: error.message });
        } finally {
          this.setData({ busy: false });
        }
      },
      complete: () => { this.confirming = false; },
    });
  },
}));
