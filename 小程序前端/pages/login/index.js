const { signInCustomer, sendPhoneCode, signInByPhone, loginRequestId, signInStaff } = require('../../services/session');
const { fetchHome } = require('../../services/home');

Page({
  data: { brand: '糖块美学', selected: 'customer', agreed: false, loading: false, error: '',
    phone: '', code: '', staffUsername: '', staffPassword: '', sending: false, countdown: 0, notice: '', roles: [
    { id: 'customer', name: '顾客端', mark: '客', detail: '选护理 · 查订单' },
    { id: 'staff', name: '门店端', mark: '店', detail: '开单 · 核销' }
  ] },
  onLoad() {
    return fetchHome().then((home) => {
      if (!this.closed && home.brand_name) this.setData({ brand: home.brand_name });
    }).catch(() => {});
  },
  onUnload() { this.closed = true; clearTimeout(this.countdownTimer); },
  selectRole(event) {
    const role = event.currentTarget.dataset.role;
    if (this.data.loading || this.data.sending || role === this.data.selected || !this.data.roles.some(item => item.id === role)) return;
    this.setData({ selected: role, agreed: false, staffPassword: '', error: '' });
  },
  changeAgreement(event) {
    this.setData({ agreed: event.detail.value.includes('agree') });
  },
  canProceed(role) {
    if (this.data.selected !== role || this.data.sending || this.data.loading) return false;
    if (this.data.agreed) return true;
    wx.showToast({ title: '请阅读并勾选协议', icon: 'none' });
    return false;
  },
  setPhone(event) {
    this.setData({ phone: event.detail.value, code: '', notice: '', error: '' });
    this.challenge = null;
    this.loginAttempt = null;
  },
  setCode(event) {
    this.setData({ code: event.detail.value, error: '' });
  },
  async requestCode() {
    if (this.data.countdown > 0 || !this.canProceed('customer')) return;
    const phone = this.data.phone.trim();
    if (!/^1[3-9]\d{9}$/.test(phone)) {
      this.setData({ error: '请输入 11 位中国大陆手机号' });
      return;
    }
    this.setData({ sending: true, error: '', notice: '' });
    try {
      const result = await sendPhoneCode(phone);
      if (this.closed) return;
      this.challenge = { id: result.challenge, phone, localPreview: result.local_preview === true };
      this.loginAttempt = null;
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
    const countdown = Math.max(0, Math.ceil((this.resendAt - Date.now()) / 1000));
    this.setData({ countdown });
    if (countdown) this.countdownTimer = setTimeout(() => this.updateCountdown(), 1000);
  },
  submitPhone() {
    if (!this.canProceed('customer')) return;
    const phone = this.data.phone.trim();
    const code = this.data.code.trim();
    if (!this.challenge || this.challenge.phone !== phone) {
      this.setData({ error: '请先获取该手机号的验证码' });
      return;
    }
    if (!/^\d{6}$/.test(code)) {
      this.setData({ error: '请输入 6 位验证码' });
      return;
    }
    if (this.loginAttempt?.code !== code) this.loginAttempt = { code, id: loginRequestId() };
    return this.submit(() => signInByPhone(phone, code, this.challenge, this.loginAttempt.id));
  },
  signInWechat() {
    if (this.canProceed('customer')) return this.submit(signInCustomer);
  },
  setStaffUsername(event) {
    this.setData({ staffUsername: event.detail.value, error: '' });
  },
  setStaffPassword(event) {
    this.setData({ staffPassword: event.detail.value, error: '' });
  },
  signInStaff() {
    if (!this.canProceed('staff')) return;
    const username = this.data.staffUsername.trim();
    const password = this.data.staffPassword;
    if (!username || !password) {
      this.setData({ error: '请输入员工账号和密码' });
      return;
    }
    return this.submit(() => signInStaff(username, password));
  },
  async submit(action) {
    this.setData({ loading: true, error: '' });
    try {
      await action();
    } catch (error) {
      if (!this.closed) this.setData({ staffPassword: '', error: error.message || '登录失败，请重试' });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  }
});
