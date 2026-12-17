const { read, write } = require('./local-data');
const { getSettings } = require('./catalog-settings');
const { formatAmount } = require('./catalog');
const { stores, members } = require('../data/demo-store');
const { member: demoMember } = require('../data/demo-member');

const SLOTS = { 1: '上午 09:00-12:00', 2: '下午 12:00-18:00', 3: '晚间 18:00-21:00' };
const TIMES = [5, 10];
const USE_TTL = 300;
const SESSION_CARD_ID = 'demo-session';
const TOPS = { 1: '面部护理', 2: '身体护理' };
const PRICE_KEYS = { 1: 'card_price_face_', 2: 'card_price_body_' };
const WINDOW_DAYS = 30;
const customerId = 'liwan';

function storeName(id) {
  return (stores.find(store => store.id === id) || stores[0]).name;
}

function dayText(offset) {
  const date = new Date();
  date.setHours(0, 0, 0, 0);
  date.setDate(date.getDate() + offset);
  const pad = part => String(part).padStart(2, '0');
  return [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join('-');
}

function demoBalance(state) {
  const account = state.accounts[customerId] || {};
  if (account.balance !== undefined) return Number(account.balance);
  const base = members.find(member => member.id === customerId);
  return base ? Number(base.balance) : 0;
}

function benefitPage() {
  const settings = getSettings();
  const offers = [];
  for (const top of [1, 2]) {
    for (const times of TIMES) {
      offers.push({ top, top_name: TOPS[top], times, name: TOPS[top] + '次卡 · ' + times + ' 次',
        price: formatAmount(Number(settings[PRICE_KEYS[top] + times]) * 100), expire_days: Number(settings.card_days) });
    }
  }
  const stored_card = { id: 'demo-stored', balance: (demoBalance(read()) / 100).toFixed(2), gift_balance: '0.00' };
  return { benefit_text: settings.member_benefit_text, offers, card_days: Number(settings.card_days), stored_card };
}

function usableCard(card) {
  return !!card && card.card_type === 2 && card.status === 1 && card.remain_times > 0
    && (!card.expire_at || card.expire_at >= dayText(0));
}

function cardView(card) {
  const threshold = Number(getSettings().low_card_threshold);
  return { ...card, top_name: TOPS[card.top] || '', scope: '全门店通用', all_stores: true, stores: [],
    canUse: usableCard(card),
    low: card.card_type === 2 && card.status === 1 && card.remain_times <= threshold && (!card.expire_at || card.expire_at >= dayText(0)) };
}

function purchasedCards() {
  return read().cards.filter(card => card.memberId === customerId).sort((a, b) => a.created_at - b.created_at).map(cardView);
}

function purchaseCard(top, times, requestId, storeId, payType = 1) {
  if (!TOPS[top] || !TIMES.includes(times)) throw new Error('请选择有效的次卡套餐');
  if (![1, 3, 5].includes(payType)) throw new Error('请选择有效的支付方式');
  const state = read();
  const previous = state.purchases.find(row => row.requestId === requestId);
  if (previous) {
    if (previous.top !== top || previous.times !== times || Number(previous.payType || 1) !== payType) throw new Error('购买请求编号已用于其他套餐');
    return previous.result;
  }
  // 同类别仅一张有效卡，与次数档位无关；演示既有次数卡同样占位，用完或过期不拦截。
  if ([...state.cards, sessionCard()].some(c => c.memberId === customerId && c.card_type === 2 && c.top === top
    && c.status === 1 && c.remain_times > 0 && (!c.expire_at || c.expire_at >= dayText(0)))) throw new Error('卡包已有此类卡');
  const settings = getSettings();
  const cents = Number(settings[PRICE_KEYS[top] + times]) * 100;
  const balance = demoBalance(state);
  let cardUse = 0;
  if (payType === 3) {
    if (balance < cents) throw new Error('储值卡余额不足，请用微信补差或更换支付方式');
    cardUse = cents;
  } else if (payType === 5) {
    if (balance < 1) throw new Error('储值卡暂无可用余额，请充值或选择微信支付');
    cardUse = Math.min(balance, cents);
  }
  const now = Date.now();
  const cardId = 'card_' + requestId;
  const expire = Number(settings.card_days) ? dayText(Number(settings.card_days) - 1) : '';
  const card = { id: cardId, memberId: customerId, card_no: 'TK' + requestId.slice(-8).toUpperCase(), card_type: 2,
    project_name: '', top, remain_times: times, total_times: times, expire_at: expire, status: 1, created_at: now };
  const result = { purchase_id: 'p_' + requestId, card_id: cardId, card_no: card.card_no, top, top_name: TOPS[top],
    times, remain_times: times, amount: formatAmount(cents), pay_type: payType, expire_at: expire, simulated: payType !== 3 };
  const accounts = cardUse > 0
    ? { ...state.accounts, [customerId]: { ...(state.accounts[customerId] || {}), balance: balance - cardUse } }
    : state.accounts;
  write({ ...state, accounts, cards: [card, ...state.cards], purchases: [{ requestId, top, times, storeId, payType, result }, ...state.purchases] });
  return result;
}

function sessionCard() {
  const account = read().accounts[customerId] || {};
  const base = demoMember.sessionCard;
  return { id: SESSION_CARD_ID, memberId: customerId, card_no: 'TK-6621-0006', card_type: 2, top: 1,
    remain_times: account.sessions !== undefined ? account.sessions : base.remaining,
    total_times: base.total, expire_at: '', status: 1 };
}

function cardById(state, id) {
  return id === SESSION_CARD_ID ? sessionCard() : state.cards.find(item => item.id === id && item.memberId === customerId);
}

function cardUseView(card, code, expiresAt) {
  return { card_id: card.id, card_no: card.card_no, member_id: card.memberId, top: card.top,
    top_name: TOPS[card.top] || '次卡', remain_times: card.remain_times, times: 1, code,
    expires_at: Math.floor(expiresAt / 1000), expires_in: Math.max(0, Math.round((expiresAt - Date.now()) / 1000)) };
}

function issueCardUse(cardId) {
  const state = read();
  const card = cardById(state, cardId);
  if (!usableCard(card)) throw new Error('这张次卡当前不可扣次');
  const code = ('KU-' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8)).toUpperCase();
  const expiresAt = Date.now() + USE_TTL * 1000;
  write({ ...state, cardUses: [{ code, cardId: card.id, expiresAt }, ...state.cardUses.filter(item => item.cardId !== card.id)] });
  return cardUseView(card, code, expiresAt);
}

function useOf(code) {
  const state = read();
  const use = state.cardUses.find(item => item.code === code);
  if (!use) throw new Error('凭证已失效，请顾客刷新二维码');
  if (use.expiresAt <= Date.now()) throw new Error('凭证已过期，请顾客刷新二维码');
  const card = cardById(state, use.cardId);
  if (!usableCard(card)) throw new Error('这张次卡当前不可扣次');
  return { state, use, card };
}

function findCardUse(code) {
  const { use, card } = useOf(code);
  return cardUseView(card, code, use.expiresAt);
}

function consumeCardUse(code) {
  const { state, use, card } = useOf(code);
  const remain = card.remain_times - 1;
  // 演示既有次数卡与员工端「次数核销」共用 account.sessions 这一个钱包。
  const next = card.id === SESSION_CARD_ID
    ? { ...state, accounts: { ...state.accounts, [customerId]: { ...(state.accounts[customerId] || {}), sessions: remain } } }
    : { ...state, cards: state.cards.map(item => item.id === card.id ? { ...item, remain_times: remain } : item) };
  write({ ...next, cardUses: state.cardUses.filter(item => item.code !== use.code) });
  return { member_id: card.memberId, card_no: card.card_no, top_name: TOPS[card.top] || '次卡',
    remain_times: remain, code };
}

function visitView(row) {
  return { id: row.id, visit_date: row.visit_date, time_slot: row.time_slot, slot_name: SLOTS[row.time_slot] || '',
    note: row.note || '', store_id: row.storeId, store_name: storeName(row.storeId), past: row.visit_date < dayText(0) };
}

function currentVisit() {
  const row = read().visits.find(item => item.memberId === customerId && item.status === 1);
  return { appointment: row ? visitView(row) : null };
}

function bookVisit(storeId, date, slot, note, requestId) {
  if (!stores.some(store => store.id === storeId)) throw new Error('请选择有效的预约门店');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('预约日期格式不正确');
  if (date < dayText(0) || date > dayText(WINDOW_DAYS)) throw new Error('预约日期须在今天起 30 天内');
  if (!SLOTS[slot]) throw new Error('请选择预约时段');
  if ((note || '').length > 100) throw new Error('备注不能超过 100 字');
  const state = read();
  const previous = state.visits.find(item => item.memberId === customerId && item.requestId === requestId);
  if (previous) return { appointment: visitView(previous) };
  if (state.visits.some(item => item.memberId === customerId && item.status === 1 && item.visit_date >= dayText(0))) {
    throw new Error('已有有效预约，可先取消再重新预约');
  }
  const row = { id: 'v_' + requestId, memberId: customerId, storeId, visit_date: date, time_slot: slot,
    note: note || '', status: 1, requestId, created_at: Date.now() };
  write({ ...state, visits: [row, ...state.visits] });
  return { appointment: visitView(row) };
}

function cancelVisit(id) {
  const state = read();
  const row = state.visits.find(item => item.id === id && item.memberId === customerId && item.status === 1);
  if (!row) throw new Error('未找到可取消的预约');
  write({ ...state, visits: state.visits.map(item => item.id === id ? { ...item, status: 2 } : item) });
  return { cancelled: true };
}

function activeVisits(storeId) {
  return read().visits.filter(item => item.status === 1 && item.storeId === storeId && item.visit_date >= dayText(0));
}

module.exports = { SLOTS, TIMES, USE_TTL, TOPS, WINDOW_DAYS, SESSION_CARD_ID, benefitPage, purchaseCard, purchasedCards, cardView,
  issueCardUse, findCardUse, consumeCardUse,
  currentVisit, bookVisit, cancelVisit, visitView, activeVisits, storeName, dayText };