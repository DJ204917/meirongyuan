const { request } = require('../../services/api');
const { getSettings } = require('../../services/catalog-settings');

const agreements = {
  user: {
    title: '用户协议',
    sections: [
      { title: '账号与登录', content: '顾客可使用微信或本人手机号登录。未注册的手机号通过验证码验证后，将自动创建会员账号。门店员工请使用管理员分配的账号登录。请妥善保管验证码和密码，不要转交他人使用。' },
      { title: '下单与到店服务', content: '提交订单前，请核对服务门店、护理项目、所选产品、金额及结算方式。到店时请向工作人员出示订单凭证。需要变更服务、申请退款或对扣款有疑问时，请联系订单所属门店核实。' },
      { title: '会员权益', content: '使用储值、次卡或积分前，请核对适用门店、可用余额、次数和有效期。您可以在顾客端“我的”中查看订单、卡包和消费记录。' },
      { title: '门店员工使用规范', content: '请在获授权的门店和岗位范围内办理业务。开单、收款或核销前，请与顾客核对订单和金额。请勿私自复制、转发顾客资料或将资料用于与服务无关的用途。' },
      { title: '问题反馈', content: '顾客可在“我的”中选择“门店与客服”查看联系方式。若无法登录，请直接联系服务门店。员工遇到账号或权限问题，请联系门店管理员。' }
    ]
  },
  privacy: {
    title: '隐私协议',
    sections: [
      { title: '登录与身份验证', content: '您申请短信验证码时，我们会使用您填写的手机号发送验证码并验证身份。使用微信登录或关联微信身份时，我们会通过微信登录凭证获取用户标识，用于识别会员账号。门店端使用员工账号和密码验证身份，并按授权加载可用门店。' },
      { title: '头像与顾客 ID', content: '手机号注册后，您的顾客 ID 默认显示本人手机号。您可以在“我的”中点击头像，自主设置头像和 ID。保存时我们会记录您设置的 ID 和头像缩略图，供您在个人中心查看。更改 ID 不会更换登录手机号。' },
      { title: '订单与会员服务', content: '为完成下单、收款、到店核销和售后，我们会记录会员编号、所选门店、护理项目、产品、金额及交易状态。使用储值、次卡和积分时，我们还会记录相应的余额、次数及变动明细。' },
      { title: '面诊与护理建议', content: '您可以跳过面诊，直接选配护理项目。使用面诊记录时，系统会读取已有的肤质分析和护理建议。勾选本协议不会开启摄像头。' },
      { title: '信息使用与保存', content: '顾客登录后，小程序会在本机保存登录凭证，方便再次登录。门店员工按岗位和门店授权处理业务，系统会记录相关操作。使用短信或微信支付时，相关服务提供方会处理完成发送或支付所需的信息。' },
      { title: '管理个人信息', content: '您可在顾客端“我的”中查看会员资料及交易记录。如需更正、删除资料、撤回同意或咨询信息处理事项，请通过“门店与客服”联系服务门店。员工可联系门店管理员。' }
    ]
  }
};

Page({
  data: { title: '', sections: [] },
  onLoad(options) {
    const document = options.type === 'privacy' ? agreements.privacy : agreements.user;
    this.setData(document);
    wx.setNavigationBarTitle({ title: document.title });
    this.loadBenefit();
  },
  onUnload() { this.closed = true; },
  async loadBenefit() {
    let text = getSettings().member_benefit_text;
    try {
      const home = await request('/home', { data: {} });
      if (home && home.benefit_text) text = home.benefit_text;
    } catch { /* 离线或未配置后端时沿用内置默认正文 */ }
    if (this.closed) return;
    this.setData({ sections: this.data.sections.map(s => s.title === '会员权益' ? { ...s, content: text } : s) });
  }
});
