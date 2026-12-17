const { read, write } = require('./local-data');
const { getRole, isPreview } = require('./session');

let customerSettings = {};
function applyHomeSettings(home) {
  customerSettings = {
    showDuration: home.show_duration !== false,
    pointMallEnabled: home.point_mall_enabled === true
  };
}

const BENEFIT_TEXT = '会员权益说明：1. 储值余额与赠送余额可在适用门店抵扣护理消费，扣减顺序按门店设置执行。2. 次卡按次核销，每次到店护理扣 1 次，面部/身体类别限对应护理项目，有效期内未用完次数到期作废。3. 积分按消费赠分累积，可在积分商城兑换或按门店设置抵扣订单金额，与优惠券互斥。4. 生日窗口内系统自动发放生日优惠券一张，有效期至生日当天 24 点。5. 卡项与券限本人使用，适用门店以卡包展示为准；如有疑问请联系归属门店。';

function getSettings() {
  return {
    showDuration: true, projects: {}, prices: {},
    recommendations: { 'face-clean': 'gentle', 'face-serum': 'hyaluronic', 'face-mask': 'soothing' },
    advice: '', cardNote: '次数卡可用于面部基础护理，会员卡全门店通用。',
    member_benefit_text: BENEFIT_TEXT, low_card_threshold: 2, card_days: 365,
    card_price_face_5: 1050, card_price_face_10: 1980,
    card_price_body_5: 480, card_price_body_10: 900,
    ...(getRole() === 'customer' && !isPreview() ? customerSettings : read().settings)
  };
}

function updateSettings(change) {
  if (getRole() !== 'staff') throw new Error('请先登录门店端');
  const state = read();
  write({ ...state, settings: { ...getSettings(), ...change } });
}

function productKey(projectId, stepId, productId) {
  return [projectId, stepId, productId].join('/');
}

module.exports = { applyHomeSettings, getSettings, updateSettings, productKey };
