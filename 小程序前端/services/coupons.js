const { read, write } = require('./local-data');

// 演示轨生日优惠券：与真实轨同规则（生日前 30 天窗口自动发放每年一张、有效期至生日当天 24 点、抵扣不找零）。
const dayMs = 24 * 60 * 60 * 1000;

function todayText() {
  const now = new Date();
  const pad = part => String(part).padStart(2, '0');
  return [now.getFullYear(), pad(now.getMonth() + 1), pad(now.getDate())].join('-');
}

function fmtDate(timestamp) {
  const value = new Date(timestamp);
  const pad = part => String(part).padStart(2, '0');
  return [value.getFullYear(), pad(value.getMonth() + 1), pad(value.getDate())].join('-');
}

function demoBirthday() {
  const profile = read().profile;
  return profile && 'birthday' in profile ? profile.birthday : todayText();
}

function windowOf(birthday) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(birthday || '')) return null;
  const [, month, day] = birthday.split('-');
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
  for (const year of [now.getFullYear(), now.getFullYear() + 1]) {
    const start = new Date(year, Number(month) - 1, Number(day)).getTime() - 30 * dayMs;
    const end = new Date(year, Number(month) - 1, Number(day), 23, 59, 59).getTime();
    if (today >= start && today <= end) return { year, start, end };
  }
  return null;
}

function configuredYuan() {
  const value = Math.round(Number(read().settings.birthday_coupon_amount ?? 80));
  return Math.max(1, Math.min(500, value || 80));
}

function face(amount) {
  return String(parseFloat(amount));
}

function withMessage(state, title, body) {
  const message = { id: 'm' + Date.now() + Math.random().toString(36).slice(2, 6), memberId: 'liwan',
    type: 'birthday', title, body, time: Date.now(), read: false };
  return { ...state, messages: [message, ...(state.messages || [])] };
}

function expire(state) {
  const now = Date.now();
  const flipped = (state.coupons || []).filter(coupon => coupon.status === 1 && coupon.expireAt <= now);
  let next = { ...state, coupons: (state.coupons || []).map(coupon =>
    coupon.status === 1 && coupon.expireAt <= now ? { ...coupon, status: 3 } : coupon) };
  for (const coupon of flipped) {
    next = withMessage(next, '生日优惠券已过期', '您的 ' + face(coupon.amount ?? 80) + ' 元生日优惠券已于 '
      + fmtDate(coupon.expireAt) + '（生日当天）24:00 过期未使用。生日快乐，欢迎到店护理。');
  }
  return next;
}

function view(coupon) {
  return {
    id: coupon.id, name: '生日优惠券', amount: (coupon.amount ?? 80).toFixed(2), status: coupon.status,
    statusText: { 1: '可用', 2: '已使用', 3: '已过期' }[coupon.status],
    expireText: fmtDate(coupon.expireAt), claimedText: fmtDate(coupon.claimedAt)
  };
}

function autoGrant() {
  const state = expire(read());
  const window = windowOf(demoBirthday());
  if (!window) { write(state); return null; }
  const existing = state.coupons.find(coupon => coupon.year === window.year);
  if (existing) { write(state); return { granted: false, coupon: view(existing) }; }
  const now = Date.now();
  const coupon = { id: 'a' + now, requestId: 'bday-auto-' + window.year, year: window.year,
    status: 1, claimedAt: now, expireAt: window.end, amount: configuredYuan() };
  let next = { ...state, coupons: [coupon, ...state.coupons] };
  next = withMessage(next, '生日优惠券已发放', '您的生日优惠券已发放：' + face(coupon.amount) + ' 元，有效期至 '
    + fmtDate(window.end) + '（生日当天）24:00，无门槛抵减订单应付金额、不找零，与积分抵扣互斥、每单限用一张，可在「我的-卡包-优惠券」查看使用。');
  write(next);
  return { granted: true, coupon: view(coupon) };
}

function birthdayState() {
  autoGrant();
  const window = windowOf(demoBirthday());
  const state = read();
  const coupon = window ? (state.coupons || []).find(item => item.year === window.year) : null;
  let noticeId = null;
  if (coupon) {
    const expire = fmtDate(coupon.expireAt);
    const notice = (state.messages || []).find(item => item.memberId === 'liwan' && !item.read
      && item.type === 'birthday' && item.title === '生日优惠券已发放' && String(item.body).includes(expire));
    noticeId = notice ? notice.id : null;
  }
  return { in_window: window !== null, coupon: coupon ? view(coupon) : null, notice_id: noticeId };
}

function listCoupons() {
  autoGrant();
  const state = read();
  return [...(state.coupons || [])].sort((a, b) => b.claimedAt - a.claimedAt).map(view);
}

function usableCoupon() {
  autoGrant();
  const coupon = (read().coupons || []).find(item => item.status === 1 && item.expireAt > Date.now());
  return coupon ? view(coupon) : null;
}

function couponDeduct(couponId, totalCents) {
  if (!couponId) return 0;
  const coupon = expire(read()).coupons.find(item => item.id === couponId && item.status === 1 && item.expireAt > Date.now());
  if (!coupon) throw new Error('优惠券不可用，请重新确认金额');
  return Math.min(Math.round((coupon.amount ?? 80) * 100), totalCents);
}

function heldCoupon() {
  const year = (windowOf(demoBirthday()) || { year: new Date().getFullYear() }).year;
  const coupon = (read().coupons || []).find(item => item.year === year);
  return coupon ? view(coupon) : null;
}

function useCoupon(couponId, orderNo) {
  const state = expire(read());
  write({
    ...state,
    coupons: state.coupons.map(coupon => coupon.id === couponId
      ? { ...coupon, status: 2, usedAt: Date.now(), orderNo } : coupon)
  });
}

module.exports = { demoBirthday, windowOf, configuredYuan, autoGrant, birthdayState, listCoupons, usableCoupon, couponDeduct, useCoupon, heldCoupon };