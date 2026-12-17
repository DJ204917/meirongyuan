const { rolePage, customerGet } = require('../../services/session');
const { getProject } = require('../../services/catalog');
const { saveDemoReport } = require('../../services/member');
const { isLiveCustomer } = require('../../services/live-catalog');

const phases = ['照片质量校验', 'AI 肤质与问题项识别', '匹配护理建议'];
const MIN_RUN_MS = 8000;
const PROCESS_TIMEOUT_MS = 120000;

Page(rolePage('customer', {
  data: { project: null, phases, phase: 0, progress: 22, failed: false, live: false, message: '', statusText: '' },
  onLoad(options) {
    const project = getProject(options.id);
    if (isLiveCustomer()) {
      this.taskId = options.task || '';
      this.projectId = options.id;
      this.startedAt = Date.now();
      this.taskStatus = '';
      this.taskWorkerOnline = null;
      this.setData({ live: true, project: { id: options.id, needScan: true } });
      return;
    }
    if (!project || !project.needScan || !options.report) return;
    this.reportId = options.report;
    this.setData({ project });
  },
  onShow() {
    if (this.data.live && this.data.project) {
      if (this.terminal && this.reportUrl) return wx.redirectTo({ url: this.reportUrl });
      this.startTick();
      return this.poll();
    }
    if (this.data.project && !this.data.failed) this.run();
  },
  onHide() { clearTimeout(this.timer); clearInterval(this.tickTimer); this.tickTimer = null; this.polling = false; },
  onUnload() { clearTimeout(this.timer); clearInterval(this.tickTimer); this.closed = true; this.polling = false; },
  startTick() {
    if (this.tickTimer || this.closed) return;
    this.tickTimer = setInterval(() => this.tick(), 250);
  },
  fail(message) {
    clearInterval(this.tickTimer);
    this.tickTimer = null;
    clearTimeout(this.timer);
    this.setData({ failed: true, message, statusText: '' });
  },
  tick() {
    if (this.closed || this.data.failed) return;
    const elapsed = Date.now() - this.startedAt;
    const status = this.taskStatus || '';
    if (!this.succeeded && status === 'queued' && this.taskWorkerOnline === false && elapsed > MIN_RUN_MS) {
      this.fail('AI 检测服务未启动，请稍后重试或跳过检测');
      return;
    }
    if (!this.succeeded && elapsed > PROCESS_TIMEOUT_MS) {
      this.fail(status === 'processing' ? '分析耗时过长，请重试或跳过检测' : '分析服务长时间未响应，请重试或跳过检测');
      return;
    }
    if (this.succeeded) {
      if (this.terminal) return;
      if (elapsed >= MIN_RUN_MS) {
        this.terminal = true;
        this.setData({ progress: 100, phase: phases.length, statusText: '' });
        this.timer = setTimeout(() => {
          if (!this.closed) wx.redirectTo({ url: this.reportUrl });
        }, 600);
      } else {
        this.setData({ progress: Math.min(95, Math.round(68 + (elapsed / MIN_RUN_MS) * 27)), phase: 2 });
      }
      return;
    }
    const progress = elapsed <= MIN_RUN_MS
      ? Math.round(30 + (elapsed / MIN_RUN_MS) * 55)
      : Math.min(95, Math.round(85 + ((elapsed - MIN_RUN_MS) / 60000) * 10));
    let statusText = this.data.live ? '约需 8 秒，请不要关闭页面' : '';
    if (status === 'queued') statusText = '排队中';
    else if (status === 'processing' && elapsed > MIN_RUN_MS) statusText = 'AI 深度分析中，请稍候';
    this.setData({
      progress: Math.max(30, Math.min(95, progress)),
      phase: status === 'processing' || elapsed > 2500 ? 1 : 0,
      statusText
    });
  },
  async poll() {
    if (this.polling || this.closed || !this.taskId || this.data.failed) return;
    this.polling = true;
    try {
      const task = await customerGet('/face-tasks/' + this.taskId);
      if (this.closed || this.data.failed) return;
      if (task.status === 'succeeded' && task.report_id) {
        this.succeeded = true;
        this.reportUrl = '/pages/scan-report/index?report=' + task.report_id + '&id=' + this.projectId;
        return;
      }
      if (task.status === 'failed') {
        this.fail(task.message || '检测失败，请重拍或跳过检测');
        return;
      }
      this.taskStatus = task.status;
      this.taskWorkerOnline = typeof task.worker_online === 'boolean' ? task.worker_online : null;
      if (this.data.message) this.setData({ message: '' });
    } catch (error) {
      if (!this.closed && !this.data.failed) this.setData({ message: error.message || '正在重新连接检测任务…' });
    } finally {
      this.polling = false;
      if (!this.closed && !this.terminal && !this.data.failed && this.data.project) this.timer = setTimeout(() => this.poll(), 1400);
    }
  },
  run() {
    clearTimeout(this.timer);
    this.setData({ phase: 0, progress: 22, failed: false });
    this.timer = setTimeout(() => this.advance(1), 2600);
  },
  advance(phase) {
    this.setData({ phase, progress: [22, 56, 83, 100][phase] });
    this.timer = setTimeout(() => {
      if (phase < phases.length) this.advance(phase + 1);
      else this.finish();
    }, 2600);
  },
  finish() {
    try {
      const report = saveDemoReport(this.reportId);
      wx.redirectTo({
        url: '/pages/scan-report/index?report=' + report.id + '&id=' + this.data.project.id,
        fail: () => this.setData({ failed: true })
      });
    } catch {
      this.setData({ failed: true });
    }
  },
  skip() {
    clearTimeout(this.timer);
    wx.redirectTo({
      url: '/pages/config/index?id=' + this.data.project.id + '&scanSkipped=1',
      fail: () => this.run()
    });
  },
  retry() {
    if (this.data.live) return wx.navigateBack();
    this.run();
  }
}));
