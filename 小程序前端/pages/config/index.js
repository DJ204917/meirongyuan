const { getProject, getStep, formatAmount } = require('../../services/catalog');
const { startDraft, getDraft, saveSelection, getSummary } = require('../../services/draft');
const { getCompletedDraftOrder, listReports } = require('../../services/member');
const { customerGet, staffGet, staffPost, loginRequestId, rolePage } = require('../../services/session');
const { checkoutContext } = require('../../services/staff-checkout');
const { getSettings, productKey } = require('../../services/catalog-settings');
const { cartItem, fetchProject, fetchStep, isLiveCustomer, stepProduct } = require('../../services/live-catalog');
const { readDraft, writeDraft } = require('../../services/live-draft');
const { isLiveStaff, fetchStaffProject, fetchStaffStep } = require('../../services/live-staff');
const { recommendProduct } = require('../../services/recommend');

Page(rolePage('shared', {
  data: {
    project: null, step: null, products: [], items: [],
    candidateId: '', total: '0', nextLabel: '', progress: 0, completedOrder: '', staffMode: false, memberName: '',
    live: false, loading: false, error: '', restart: false
  },

  onLoad(options) {
    this.options = options;
    this.staffLive = isLiveStaff();
    this.live = this.staffLive || isLiveCustomer();
    if (this.live) {
      this.setData({ live: true, staffMode: this.staffLive });
      if (this.staffLive) return this.openStaffDraft();
      if (options.id && !options.member) return this.openLiveDraft();
      return;
    }
    const project = getProject(options.id);
    this.context = checkoutContext(options);
    if (!project || !this.context) {
      this.setData({ staffMode: Boolean(options.member) });
      return;
    }
    this.project = project;
    const { scope, member } = this.context;
    this.setData({ staffMode: Boolean(member), memberName: member ? member.name : '' });
    const draft = startDraft(project.id, options.scanSkipped === '1', options.scanId, scope, options.fresh === '1');
    const resumeStep = Math.min(draft.productIds.length + 1, project.steps.length);
    this.showStep(resumeStep);
  },

  onShow() {
    if (this.live) {
      if (this.liveNeedsRefresh && this.data.step) {
        this.liveNeedsRefresh = false;
        return this.runLive(() => this.loadLiveStep(this.data.step.no, this.liveDraft.choices));
      }
      return;
    }
    if (!this.project) return;
    const draft = getDraft(this.project.id, this.context.scope);
    const order = draft && getCompletedDraftOrder(draft.requestId);
    this.setData({ completedOrder: order ? order.orderNo : '' });
  },
  onUnload() { this.closed = true; },

  openStaffDraft() {
    return this.runLive(async () => {
      const { id, member } = this.options;
      if (!/^[1-9]\d*$/.test(String(id)) || !/^[1-9]\d*$/.test(String(member))) {
        throw new Error('请先选择会员和护理项目');
      }
      const [detail, project] = await Promise.all([staffGet('/members/' + member), fetchStaffProject(id)]);
      if (!project.canConfigure) throw new Error('此项目暂不可选配');
      if (this.closed) return;
      this.project = project;
      this.memberId = member;
      this.liveDraft = { choices: [], scanId: '', scanSkipped: true };
      this.setData({ memberName: detail.record.name });
      await this.loadLiveStep(1, []);
    });
  },

  openLiveDraft() {
    return this.runLive(async () => {
      const { id, scanSkipped, scanId } = this.options;
      const [{ member }, project] = await Promise.all([customerGet('/member/profile'), fetchProject(id)]);
      if (!project.canConfigure) throw new Error('此项目暂不可选配，请返回项目列表');
      if (this.closed) return;
      this.project = project;
      this.memberId = member.id;
      this.liveDraft = readDraft(member.id, project.id);
      if (this.options.fresh === '1') this.liveDraft = { choices: [], scanId: '', scanSkipped: false };
      if (scanSkipped === '1') this.liveDraft = { ...this.liveDraft, scanId: '', scanSkipped: true };
      else if (scanId) this.liveDraft = { ...this.liveDraft, scanId, scanSkipped: false };
      if (this.options.fresh === '1') writeDraft(this.memberId, project.id, this.liveDraft);
      const requested = Number(this.options.step);
      const next = Math.min(this.liveDraft.choices.length + 1, project.steps.length);
      const resume = Number.isInteger(requested) && requested >= 1 && requested <= next ? requested : next;
      await this.loadLiveStep(resume, this.liveDraft.choices);
    });
  },

  async runLive(action) {
    if (this.data.loading || this.closed) return;
    this.retryAction = action;
    this.setData({ loading: true, error: '', restart: false });
    try {
      await action();
    } catch (error) {
      if (!this.closed) this.setData({
        error: error.code === 2002 ? '请从第 1 步重新选配' : error.message,
        restart: this.liveDraft && [2001, 2002].includes(error.code)
      });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  },

  retry() {
    if (this.retryAction) return this.runLive(this.retryAction);
  },

  restartSelections() {
    return this.runLive(async () => {
      const project = await (this.staffLive ? fetchStaffProject(this.project.id) : fetchProject(this.project.id));
      if (!project.canConfigure) throw new Error('此项目暂不可选配，请返回项目列表');
      if (this.closed) return;
      this.project = project;
      await this.loadLiveStep(1, [], true);
    });
  },

  async loadLiveStep(number, choices, save = false) {
    const result = this.staffLive ? await fetchStaffStep(this.project.id, number, choices)
      : await fetchStep(this.project.id, number, choices, this.liveDraft.scanId, choices[number - 1]);
    if (this.closed) return;
    if (!this.staffLive && this.liveDraft.scanId && result.scan_usable === false) {
      this.liveDraft = { ...this.liveDraft, scanId: '' };
    }
    const step = {
      ...result.step, shortName: result.step.name, showDuration: Boolean(result.step.show_duration)
    };
    const products = result.products.map(stepProduct);
    const items = result.cart.map(cartItem);
    if (save) this.saveLiveChoices(choices);
    const count = result.project.step_count;
    this.setData({
      project: this.project, step, products, items,
      candidateId: products.find(product => product.selected).id,
      total: result.amount.total,
      stepCount: count,
      nextLabel: result.nav.is_last ? '查看选配汇总' : '下一步 · ' + result.nav.next_name,
      progress: Math.round(step.no / count * 100)
    });
    if (save) wx.pageScrollTo({ scrollTop: 0, duration: 0 });
  },

  saveLiveChoices(choices) {
    this.liveDraft = { ...this.liveDraft, choices };
    if (!this.staffLive) writeDraft(this.memberId, this.project.id, this.liveDraft);
  },

  confirmLiveProduct(productId) {
    const number = this.data.step.no;
    const old = this.liveDraft.choices;
    const choices = old[number - 1] === productId ? old : [...old.slice(0, number - 1), productId];
    if (number < this.data.stepCount) {
      return this.runLive(() => this.loadLiveStep(number + 1, choices, true));
    }
    this.saveLiveChoices(choices);
    if (this.staffLive) return this.runLive(() => this.placeStaffOrder(choices));
    this.openSummary('/pages/order-confirm/index?id=' + this.project.id);
  },

  async placeStaffOrder(choices) {
    const items = this.project.steps.map((step, index) => ({ step_id: step.id, product_id: choices[index] }));
    const payload = { project_id: this.project.id, member_id: this.memberId, items };
    const quote = await staffPost('/order/create', { ...payload, quote_only: true });
    if (this.closed) return;
    const confirm = await new Promise(resolve => wx.showModal({
      title: '确认到店订单', content: this.data.memberName + ' · ' + this.project.name + '\n实付 ¥' + quote.pay_amount,
      confirmText: '确认开单', success: result => resolve(result.confirm), fail: () => resolve(false),
    }));
    if (!confirm || this.closed) return;
    const key = JSON.stringify(items);
    if (this.staffAttempt?.key !== key) this.staffAttempt = { key, requestId: loginRequestId() };
    const result = await staffPost('/order/create', { ...payload, quote_id: quote.quote_id, request_id: this.staffAttempt.requestId });
    if (this.closed) return;
    this.setData({ completedOrder: result.order_no });
  },

  showStep(stepNo) {
    const project = this.project;
    const draft = getDraft(project.id, this.context.scope);
    const step = getStep(project.id, stepNo);
    if (!draft || !step || stepNo > draft.productIds.length + 1) return;

    const { recommendations } = getSettings();
    const manualId = recommendations[productKey(project.id, step.id, '')] ?? recommendations[step.id];
    let recommendedId = '';
    if (draft.scanId) {
      if (manualId && step.products.some((product) => product.id === manualId)) recommendedId = manualId;
      else {
        const report = listReports().find((item) => item.id === draft.scanId);
        if (report) recommendedId = recommendProduct(step.products, report, draft.scanId + ':' + step.id) || step.products[0].id;
      }
    }
    const products = step.products.map((product) => ({
      ...product, price: formatAmount(product.priceCents),
      recommended: Boolean(draft.scanId && recommendedId === product.id)
    }));
    const selected = products.find((product) => product.id === draft.productIds[stepNo - 1]) || products[0];
    const previous = getSummary({ ...draft, productIds: draft.productIds.slice(0, stepNo - 1) });
    const total = previous.items.reduce((sum, item) => sum + item.priceCents, selected.priceCents);
    const nextStep = project.steps[stepNo];

    this.setData({
      project, step, products, items: previous.items, candidateId: selected.id, stepCount: project.steps.length,
      total: formatAmount(total), nextLabel: nextStep ? '下一步 · ' + nextStep.shortName : '查看订单汇总',
      progress: Math.round(stepNo / project.steps.length * 100)
    });
  },

  selectProduct(event) {
    const { id, step } = event.currentTarget.dataset;
    if (this.data.loading || this.openingSummary || Number(step) !== this.data.step?.no) return;
    const candidate = this.data.products.find(product => String(product.id) === String(id));
    if (!candidate) return;
    const total = this.data.items.reduce((sum, item) => sum + item.priceCents, candidate.priceCents);
    this.setData({ candidateId: candidate.id, total: this.live ? (total / 100).toFixed(2) : formatAmount(total) });
  },

  nextStep(event) {
    if (!this.data.loading && !this.openingSummary && Number(event.currentTarget.dataset.step) === this.data.step?.no) {
      return this.live ? this.confirmLiveProduct(this.data.candidateId) : this.confirmProduct(this.data.candidateId);
    }
  },

  previousStep() {
    const previous = this.data.step.no - 1;
    if (previous > 0) return this.changeStep(previous);
  },

  editStep(event) {
    return this.changeStep(Number(event.currentTarget.dataset.step));
  },

  changeStep(stepNo) {
    if (this.live) return this.runLive(async () => {
      await this.loadLiveStep(stepNo, this.liveDraft.choices);
      if (!this.closed) wx.pageScrollTo({ scrollTop: 0, duration: 0 });
    });
    this.showStep(stepNo);
    wx.pageScrollTo({ scrollTop: 0, duration: 0 });
  },

  confirmProduct(productId) {
    if (this.openingSummary) return;
    const { project, step } = this.data;
    const draft = saveSelection(project.id, step.no, productId, this.context.scope);
    if (!draft) return;

    if (step.no < project.steps.length) {
      this.changeStep(step.no + 1);
      return;
    }
    this.showStep(step.no);
    this.openSummary('/pages/order-confirm/index?id=' + project.id + this.context.query);
  },

  openSummary(url) {
    this.openingSummary = true;
    wx.navigateTo({
      url,
      success: () => { this.liveNeedsRefresh = this.live; },
      fail: () => wx.showToast({ title: '汇总页暂时无法打开，请重试', icon: 'none' }),
      complete: () => { this.openingSummary = false; }
    });
  }
}));
