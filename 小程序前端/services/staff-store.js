const { stores, members, followups } = require('../data/demo-store');
const { read, write } = require('./local-data');
const { formatAmount } = require('./catalog');
const { dateText, orderView, listConsumption, listReports } = require('./member');
const { getRole } = require('./session');
const extra = require('./member-extra');

let storeId = stores[0].id;

function customerIdOf(member) {
  return member ? (member.displayId || member.display_id || member.mobile || member.member_no || '') : '';
}

function requireStaff() {
  if (getRole() !== 'staff') throw new Error('请先登录门店端');
}

function currentStore() {
  requireStaff();
  return stores.find((store) => store.id === storeId);
}

function changeStore(id) {
  requireStaff();
  if (stores.some((store) => store.id === id)) storeId = id;
  return currentStore();
}

function inStore(order) {
  return (order.storeId || 'yuechi') === storeId;
}

function findMember(state, id) {
  const base = members.find((member) => member.id === id && member.storeId === storeId);
  if (!base) return null;
  const account = state.accounts[id] || {};
  return { ...base, ...account, points: id === 'liwan' ? state.points : account.points ?? base.points };
}

function memberView(member) {
  return { ...member, balanceText: formatAmount(member.balance), spentText: formatAmount(member.spent) };
}

function searchMembers(term = '') {
  requireStaff();
  const query = term.trim().toLowerCase();
  const state = read();
  return members.filter((member) => member.storeId === storeId && (
    !query || member.name.includes(query) || member.cardNo.toLowerCase().includes(query) ||
    member.mobile.includes(query) || member.tail === query.replace(/\s/g, '')
  )).map((member) => memberView(findMember(state, member.id)));
}

function getMember(id) {
  requireStaff();
  const state = read();
  const profile = findMember(state, id);
  if (!profile) return null;
  const isPreviewCustomer = id === 'liwan';
  return {
    ...memberView(profile),
    history: isPreviewCustomer ? listConsumption() : state.verifications
      .filter((row) => row.memberId === id)
      .map((row) => ({ id: row.orderNo, name: row.projectName, time: dateText(row.time), staff: row.staff, change: row.change })),
    report: isPreviewCustomer ? listReports()[0] : null
  };
}

function storeOrderView(order) {
  const member = members.find((entry) => entry.id === (order.memberId || 'liwan'));
  return {
    ...orderView(order),
    memberName: member?.name || '会员',
    customerId: customerIdOf(member) || member?.name || '会员'
  };
}

function getOrders() {
  requireStaff();
  return read().orders.filter(inStore).map(storeOrderView);
}

function getFollowups() {
  requireStaff();
  const state = read();
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const todayText = dateText(today.getTime(), false);
  const threshold = Number(state.settings.low_card_threshold ?? 2);
  const rows = followups.filter((item) => findMember(state, item.memberId));
  for (const base of members.filter((member) => member.storeId === storeId)) {
    const profile = findMember(state, base.id);
    const match = /(\d+) 月 (\d+) 日/.exec(base.birthday || '');
    if (match) {
      let occurrence = new Date(today.getFullYear(), Number(match[1]) - 1, Number(match[2]));
      if (occurrence < today) occurrence = new Date(today.getFullYear() + 1, Number(match[1]) - 1, Number(match[2]));
      const offset = Math.round((occurrence - today) / 86400000);
      if (offset <= 30) {
        require('./coupons').autoGrant();
        rows.push({ id: 'b-' + base.id, memberId: base.id, type: 'birthday', tag: base.birthday,
          title: '生日关怀', note: offset === 0 ? '今天是顾客生日，可发送祝福。' : offset + ' 天后是顾客生日，可联系顾客并介绍生日护理活动。',
          staff: currentStore().operator });
      }
    }
    const sessions = profile.sessions ?? base.sessions;
    if (sessions <= threshold) rows.push({ id: 'c-' + base.id, memberId: base.id, type: 'card', tag: '余额 ' + sessions + ' 次',
      title: '次卡即将用完', note: '次卡只剩 ' + sessions + ' 次，下次到店时可介绍续卡规则。', staff: currentStore().operator });
  }
  const held = require('./coupons').heldCoupon();
  const extra = require('./member-extra');
  for (const raw of extra.activeVisits(storeId)) {
    const visit = extra.visitView(raw);
    rows.push({ id: 'a-' + visit.id, memberId: raw.memberId, name: members.find((m) => m.id === raw.memberId)?.name || '会员',
      type: 'appointment', tag: visit.visit_date, slot: visit.slot_name, title: '到店预约',
      note: visit.visit_date + ' ' + visit.slot_name + ' · ' + visit.store_name + '，请提前安排接待。', staff: currentStore().operator });
  }
  return rows.map((item) => {
    const member = findMember(state, item.memberId) || members.find((m) => m.id === item.memberId);
    return {
      ...item, name: (member || item).name, customerId: customerIdOf(member) || (member || item).name || '会员',
      result: state.followups[item.id] || null,
      notifiedToday: state.notifyLog[item.id] === todayText,
      couponHeld: item.type === 'birthday' && !!held,
      couponAmount: item.type === 'birthday' && held ? String(parseFloat(held.amount)) : ''
    };
  });
}

function notifyFollowup(id) {
  requireStaff();
  const state = read();
  const item = getFollowups().find((row) => row.id === id);
  if (!item) throw new Error('未找到跟进事项');
  const today = dateText(Date.now(), false);
  if (state.notifyLog[id] === today) throw new Error('今日已提醒过该顾客，请明天再试');
  const storeName = currentStore().name;
  const titles = { due: '护理周期提醒', birthday: '生日祝福', card: '次卡余额提醒', appointment: '到店预约提醒' };
  const bodies = {
    due: '您的护理周期快到了，欢迎联系' + storeName + '安排下次护理。',
    birthday: '您的生日快到了，' + storeName + '提前祝您生日快乐，欢迎联系我们了解生日护理活动。',
    card: '您的护理次卡余量较少，到店时可以咨询' + storeName + '续卡安排。',
    appointment: '您预约了 ' + item.tag + ' ' + (item.slot || '') + ' 到 ' + storeName + '，请按时到店。'
  };
  if (item.type === 'birthday') {
    const coupons = require('./coupons');
    coupons.autoGrant();
    const held = coupons.heldCoupon();
    const face = held ? String(parseFloat(held.amount)) : String(coupons.configuredYuan());
    const due = held ? held.expireText : '';
    bodies.birthday = '您的生日快到了，' + storeName + '提前祝您生日快乐！您的' + face + '元生日券已在卡包：'
      + due + ' 24:00（生日当天结束）前有效，无门槛抵减订单应付金额、不找零，与积分抵扣互斥、每单限用一张，可在「我的-卡包-优惠券」查看使用。';
  }
  const message = { id: 'm' + Date.now(), memberId: item.memberId, type: item.type === 'appointment' ? 'visit' : item.type,
    title: titles[item.type], body: bodies[item.type], time: Date.now(), read: false };
  const fresh = read();
  write({ ...fresh, messages: [message, ...fresh.messages], notifyLog: { ...fresh.notifyLog, [id]: today } });
  return message;
}

function recordFollowup(id, action, note = '') {
  requireStaff();
  const state = read();
  const item = getFollowups().find((row) => row.id === id);
  if (!item || !['contacted', 'ignored'].includes(action)) throw new Error('未找到跟进事项');
  if (state.followups[id]) return;
  write({
    ...state,
    followups: { ...state.followups, [id]: { action, note: note.trim(), time: Date.now() } }
  });
}

function verificationPreview(state, order) {
  const profile = findMember(state, order.memberId || 'liwan');
  if (!profile) throw new Error('未找到本店订单对应的会员');
  const record = state.verifications.find((row) => row.orderNo === order.orderNo);
  if (record) throw new Error('该订单已于 ' + dateText(record.time) + ' 由' + record.staff + '核销');
  const methods = [];
  if (order.status === 'paid') {
    methods.push({ id: 'paid', label: '已支付，确认服务完成' });
  } else if (order.status === 'in-store') {
    const cardProject = order.projectId === 'face-basic' || (!order.projectId && order.projectName === '面部基础护理');
    if (cardProject && profile.sessions > 0) {
      methods.push({ id: 'session', label: '扣 1 次 · 核销后剩 ' + (profile.sessions - 1) + ' 次' });
    }
    if (profile.balance >= order.totalCents) {
      methods.push({ id: 'balance', label: '储值扣款 · 扣后 ¥' + formatAmount(profile.balance - order.totalCents) });
    }
    methods.push({ id: 'cash', label: '登记到店收款 · ¥' + formatAmount(order.totalCents) });
  }
  if (!methods.length) throw new Error('该订单当前无法核销');
  return { ...storeOrderView(order), methods };
}

function findVerification(term) {
  requireStaff();
  const input = term.trim();
  const state = read();
  if (!input) throw new Error('请输入核销码、手机号后四位或卡号');
  const scoped = state.orders.filter(inStore);
  if (/^(DEMO-|TK[^-])/i.test(input)) {
    const byCode = scoped.find((order) => order.credential.code === input);
    const order = byCode || scoped.find((order) => order.orderNo === input);
    if (!order) throw new Error('未找到订单，请让顾客打开最新凭证');
    if (order.status !== 'completed' && byCode && byCode.credential.expiresAt <= Date.now()) {
      throw new Error('核销码已过期，请让顾客刷新凭证');
    }
    return [verificationPreview(state, order)];
  }
  const ids = searchMembers(input).map((member) => member.id);
  return scoped.filter((order) => order.status !== 'completed' && ids.includes(order.memberId || 'liwan'))
    .map((order) => verificationPreview(state, order));
}

function verifyOrder(orderNo, method, scannedCode = '') {
  const store = currentStore();
  const state = read();
  const order = state.orders.find((entry) => inStore(entry) && entry.orderNo === orderNo);
  if (!order) throw new Error('未找到订单');
  const preview = verificationPreview(state, order);
  if (scannedCode && (order.credential.code !== scannedCode || order.credential.expiresAt <= Date.now())) {
    throw new Error('核销码已失效，请重新扫码');
  }
  if (!preview.methods.some((item) => item.id === method)) throw new Error('结算方式已不可用，请重新查询');
  const memberId = order.memberId || 'liwan';
  const account = findMember(state, memberId);
  const amount = method === 'session' ? 0 : order.totalCents;
  const points = Math.floor(amount / 100);
  const time = Date.now();
  const change = {
    paid: '已付 ¥' + formatAmount(amount), cash: '到店收款 ¥' + formatAmount(amount),
    balance: '扣款 ¥' + formatAmount(amount), session: '扣次 1'
  }[method];
  const record = { orderNo, memberId, name: account.name, customerId: customerIdOf(account), projectName: order.projectName, amount, change,
    storeId: store.id, store: store.name, staff: store.operator, time };
  const updatedAccount = {
    sessions: account.sessions - (method === 'session' ? 1 : 0),
    balance: account.balance - (method === 'balance' ? amount : 0),
    visits: account.visits + 1, spent: account.spent + amount,
    recent: order.projectName + ' · ' + store.operator, points: account.points + points
  };
  const updatedOrder = { ...order, status: 'completed', paidAt: order.paidAt || (amount ? time : null), completedAt: time, settlement: method };
  const customerPoints = memberId === 'liwan' ? points : 0;
  // 订单、卡余额与流水一起写入，避免本地出现已扣卡但未核销的状态。
  write({
    ...state, accounts: { ...state.accounts, [memberId]: updatedAccount },
    orders: state.orders.map((entry) => entry.orderNo === orderNo ? updatedOrder : entry),
    verifications: [record, ...state.verifications], points: state.points + customerPoints,
    earnedPoints: customerPoints > 0 ? [
      { id: orderNo, name: order.projectName + ' · 消费积分', time, points: customerPoints }, ...state.earnedPoints
    ] : state.earnedPoints
  });
  return record;
}

function listVerifications() {
  requireStaff();
  return read().verifications.filter((record) => record.storeId === storeId)
    .map((record) => {
      const member = members.find((entry) => entry.id === record.memberId);
      return { ...record, customerId: customerIdOf(member) || record.customerId || '', name: customerIdOf(member) || record.customerId || record.name,
        timeText: dateText(record.time) };
    });
}

function findCardUse(code) {
  requireStaff();
  const preview = extra.findCardUse(code.trim());
  const profile = findMember(read(), preview.member_id);
  return { ...preview, member_name: profile ? profile.name : '会员', display_id: customerIdOf(profile) || (profile ? profile.name : '会员') };
}

function verifyCardUse(code) {
  const store = currentStore();
  const result = extra.consumeCardUse(code.trim());
  const profile = findMember(read(), result.member_id);
  const record = { orderNo: result.code, memberId: result.member_id, name: profile ? profile.name : '会员',
    customerId: customerIdOf(profile) || (profile ? profile.name : '会员'), projectName: result.top_name, amount: 0, change: '扣次 1',
    storeId: store.id, store: store.name, staff: store.operator, time: Date.now() };
  const state = read();
  write({ ...state, verifications: [record, ...state.verifications] });
  return { ...record, remain_times: result.remain_times };
}

function getDashboard(range) {
  const store = currentStore();
  const now = dateText(Date.now(), false);
  const prefix = range === 'month' ? now.slice(0, 7) : now;
  const rows = listVerifications().filter((row) => row.timeText.startsWith(prefix));
  const paidRows = read().orders.filter((order) => inStore(order) && order.paidAt && dateText(order.paidAt, false).startsWith(prefix));
  const sales = {};
  for (const row of rows) sales[row.projectName] = (sales[row.projectName] || 0) + 1;
  const amount = paidRows.reduce((sum, order) => sum + order.totalCents, 0);
  const customers = searchMembers();
  const balance = customers.reduce((sum, member) => sum + member.balance, 0);
  const slotCount = range === 'month' ? Math.min(7, Number(now.slice(-2))) : 6;
  const chart = Array.from({ length: slotCount }, (_, index) => {
    if (range === 'today') {
      const hour = index * 4;
      return { label: String(hour).padStart(2, '0') + ':00',
        cents: paidRows.filter((order) => Math.floor(Number(dateText(order.paidAt).slice(11, 13)) / 4) === index)
          .reduce((sum, order) => sum + order.totalCents, 0) };
    }
    const day = String(Number(now.slice(-2)) - slotCount + index + 1).padStart(2, '0');
    return { label: day + ' 日',
      cents: paidRows.filter((order) => dateText(order.paidAt, false).slice(8, 10) === day).reduce((sum, order) => sum + order.totalCents, 0) };
  });
  const maxCents = Math.max(1, ...chart.map((item) => item.cents));
  return {
    store, sales: Object.entries(sales).map(([name, count]) => ({ name, count })).sort((a, b) => b.count - a.count),
    visits: rows.length, amount: formatAmount(amount), average: formatAmount(paidRows.length ? Math.round(amount / paidRows.length) : 0),
    verified: formatAmount(rows.reduce((sum, row) => sum + row.amount, 0)), hasTurnover: true,
    balance: formatAmount(balance), remaining: customers.reduce((sum, member) => sum + member.sessions, 0),
    date: now, period: prefix, chart: chart.map((item) => ({ label: item.label, percent: Math.round(item.cents / maxCents * 100) }))
  };
}

module.exports = { stores, currentStore, changeStore, searchMembers, getMember, getOrders, getFollowups,
  recordFollowup, notifyFollowup, findVerification, verifyOrder, findCardUse, verifyCardUse, listVerifications, getDashboard };
