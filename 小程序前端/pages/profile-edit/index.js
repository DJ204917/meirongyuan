const { rolePage, isPreview, customerGet, customerPost, loginRequestId, sendPhoneCode } = require('../../services/session');
const { read, write } = require('../../services/local-data');
const { member } = require('../../services/member');
const { demoBirthday } = require('../../services/coupons');

function readAvatar(filePath) {
  return new Promise((resolve, reject) => {
    wx.getFileSystemManager().readFile({
      filePath, encoding: 'base64',
      success({ data }) {
        if (data.length > 1398104) return reject(new Error('请选择 1 MB 以内的头像'));
        resolve(data);
      },
      fail() { reject(new Error('头像读取失败，请重新选择')); }
    });
  });
}

function todayText() {
  const now = new Date();
  const pad = part => String(part).padStart(2, '0');
  return [now.getFullYear(), pad(now.getMonth() + 1), pad(now.getDate())].join('-');
}

Page(rolePage('customer', {
  data: { loading: true, loadError: '', saving: false, error: '', avatar: '', displayId: '',
    birthday: '', today: todayText(), phoneBound: false, phoneMasked: '',
    phone: '', code: '', sending: false, binding: false, countdown: 0, notice: '' },
  onLoad() { return this.load(); },
  onUnload() { this.closed = true; if (this.timer) clearInterval(this.timer); },
  async load() {
    this.setData({ loading: true, loadError: '' });
    try {
      const personal = isPreview()
        ? { displayId: member.name, avatar: member.avatar, birthday: demoBirthday(), phoneBound: true, phoneMasked: member.mobile, ...read().profile }
        : (await customerGet('/member/profile')).member;
      if (this.closed) return;
      this.initialId = personal.display_id ?? personal.displayId;
      this.initialBirthday = personal.birthday || '';
      this.setData({
        displayId: this.initialId, avatar: personal.avatar, birthday: this.initialBirthday,
        phoneBound: Boolean(personal.phone_bound ?? personal.phoneBound),
        phoneMasked: personal.phone_masked || personal.phoneMasked || '', loading: false
      });
    } catch (error) {
      if (!this.closed) this.setData({ loading: false, loadError: error.message || '个人资料加载失败' });
    }
  },
  chooseAvatar(event) {
    if (this.data.saving || !event.detail.avatarUrl) return;
    this.avatarPath = event.detail.avatarUrl;
    this.requestId = '';
    this.setData({ avatar: this.avatarPath, error: '' });
  },
  changeId(event) {
    this.requestId = '';
    this.setData({ displayId: event.detail.value, error: '' });
  },
  changeBirthday(event) {
    this.requestId = '';
    this.setData({ birthday: event.detail.value, error: '' });
  },
  clearBirthday() {
    this.requestId = '';
    this.setData({ birthday: '', error: '' });
  },
  inputPhone(event) { this.setData({ phone: event.detail.value, error: '' }); },
  inputCode(event) { this.setData({ code: event.detail.value, error: '' }); },
  async sendBindCode() {
    const phone = this.data.phone.trim();
    if (this.data.sending || this.data.countdown) return;
    if (!/^1[3-9]\d{9}$/.test(phone)) return this.setData({ error: '请输入 11 位中国大陆手机号' });
    this.setData({ sending: true, error: '', notice: '' });
    try {
      const result = await sendPhoneCode(phone);
      if (this.closed) return;
      this.challenge = result.challenge;
      this.setData({ code: '', notice: result.local_preview ? '开发验证码已写入本机调试文件' : '验证码已发送，5 分钟内有效' });
      this.resendAt = Date.now() + result.resend_after * 1000;
      this.updateCountdown();
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ sending: false });
    }
  },
  updateCountdown() {
    if (this.timer) clearInterval(this.timer);
    const tick = () => {
      const left = Math.max(0, Math.ceil((this.resendAt - Date.now()) / 1000));
      if (this.closed) return clearInterval(this.timer);
      this.setData({ countdown: left });
      if (!left) clearInterval(this.timer);
    };
    tick();
    this.timer = setInterval(tick, 1000);
  },
  async bindPhone() {
    if (this.data.binding) return;
    const phone = this.data.phone.trim();
    const code = this.data.code.trim();
    if (!/^1[3-9]\d{9}$/.test(phone)) return this.setData({ error: '请输入 11 位中国大陆手机号' });
    if (!this.challenge || !/^\d{6}$/.test(code)) return this.setData({ error: '请先获取并输入 6 位验证码' });
    this.setData({ binding: true, error: '' });
    try {
      const result = await customerPost('/member/phone', { phone, code, challenge: this.challenge, request_id: loginRequestId() });
      if (this.closed) return;
      this.setData({ phoneBound: true, phoneMasked: result.phone_masked, phone: '', code: '', notice: '' });
      wx.showToast({ title: '手机号已绑定', icon: 'success' });
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message || '绑定失败，请重试' });
    } finally {
      if (!this.closed) this.setData({ binding: false });
    }
  },
  returnToMine(saved) {
    wx.switchTab({
      url: '/pages/mine/index',
      success: () => { if (saved) wx.showToast({ title: '资料已保存', icon: 'success' }); },
      fail: () => {
        if (!this.closed) this.setData({ saving: false, error: saved ? '资料已保存，点击保存可重新返回“我的”' : '返回失败，请重试' });
      }
    });
  },
  async save() {
    if (this.data.saving || this.data.loading || this.data.loadError) return;
    const displayId = this.data.displayId.trim();
    if (!/^[\u4e00-\u9fffA-Za-z0-9_-]{1,20}$/.test(displayId)) {
      this.setData({ error: '请填写 1 至 20 个汉字、字母、数字、下划线或短横线' });
      return;
    }
    const birthday = this.data.birthday;
    if (!this.avatarPath && displayId === this.initialId && birthday === this.initialBirthday) return this.returnToMine(false);
    this.setData({ saving: true, error: '' });
    try {
      const avatar = this.avatarPath ? await readAvatar(this.avatarPath) : null;
      if (this.closed) return;
      if (isPreview()) {
        const state = read();
        const image = avatar ? 'data:image/' + (avatar.startsWith('iVBOR') ? 'png' : avatar.startsWith('UklG') ? 'webp' : 'jpeg') + ';base64,' + avatar : this.data.avatar;
        write({ ...state, profile: { displayId, avatar: image, birthday } });
      } else {
        if (!this.requestId) this.requestId = loginRequestId();
        const payload = { display_id: displayId, birthday, request_id: this.requestId };
        if (avatar) payload.avatar = avatar;
        await customerPost('/member/profile', payload);
      }
      if (this.closed) return;
      this.initialId = displayId;
      this.initialBirthday = birthday;
      this.avatarPath = '';
      this.returnToMine(true);
    } catch (error) {
      if (!this.closed) this.setData({ saving: false, error: error.message || '保存失败，请重试' });
    }
  }
}));