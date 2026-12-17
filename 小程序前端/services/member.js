const { member, consumption, rewards, reports } = require('../data/demo-member');
const { formatAmount } = require('./catalog');
const { read, write, startPoints } = require('./local-data');
const { usableCoupon, couponDeduct, useCoupon } = require('./coupons');

const credentialLifetime = 8 * 60 * 1000;
const customerId = 'liwan';
const customerStoreId = 'yuechi';

function newKey() {
  return Date.now().toString(36).toUpperCase() + Math.random().toString(36).slice(2, 8).toUpperCase();
}

function dateText(timestamp, includeTime = true) {
  const date = new Date(timestamp);
  const pad = (part) => String(part).padStart(2, '0');
  const day = [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join('-');
  return includeTime ? day + ' ' + pad(date.getHours()) + ':' + pad(date.getMinutes()) : day;
}

function formatPoints(count) {
  return String(count).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function credential(orderNo, now) {
  return {
    code: 'DEMO-' + orderNo + '-' + now.toString(36).toUpperCase(),
    expiresAt: now + credentialLifetime
  };
}

function orderView(order) {
  return {
    ...order,
    total: formatAmount(order.totalCents),
    statusText: { paid: '已支付', 'in-store': '待到店结算', completed: '已完成', refunding: '退款中', refunded: '已退款' }[order.status],
    createdText: dateText(order.createdAt),
    paidText: order.paidAt ? dateText(order.paidAt) : '',
    items: order.items.map((item) => ({ ...item, price: formatAmount(item.priceCents) }))
  };
}

// 本地演示订单按同一个选配请求去重，订单明细保存提交时的快照。
function submitDemoOrder({ requestId, projectName, projectId, items, payment, store, scanId, scanSkipped, couponId = '',
  memberId = customerId, storeId = customerStoreId }) {
  const state = read();
  const previous = state.orders.find((order) => order.requestId === requestId);
  if (previous) return orderView(previous);
  if (!requestId || !items.length || !['wechat', 'in-store'].includes(payment)) {
    throw new Error('订单信息不完整');
  }
  const now = Date.now();
  const orderNo = 'TK' + requestId;
  const paid = payment === 'wechat';
  const goodsCents = items.reduce((total, item) => total + item.priceCents, 0);
  const couponCents = couponDeduct(couponId, goodsCents);
  const order = {
    orderNo, requestId, projectId, projectName, store, storeId, memberId, items, payment, scanId, scanSkipped,
    couponId: couponCents ? couponId : '', couponCents,
    status: paid ? 'paid' : 'in-store',
    totalCents: goodsCents - couponCents,
    duration: items.every((item) => item.duration !== null)
      ? items.reduce((total, item) => total + item.duration, 0) : null,
    createdAt: now, paidAt: paid ? now : null, credential: credential(orderNo, now)
  };
  if (couponCents) useCoupon(couponId, orderNo);
  write({ ...state, orders: [order, ...state.orders] });
  return orderView(order);
}

function getCompletedDraftOrder(requestId) {
  return requestId ? read().orders.find((order) => order.requestId === requestId) || null : null;
}

const todoOrderStatuses = { pending_payment: ['pending', 'in-store'], pending_verification: ['paid'] };

function orderTodoCounts() {
  const orders = read().orders.filter(isCustomerOrder);
  const counts = {};
  Object.keys(todoOrderStatuses).forEach((key) => {
    counts[key] = orders.filter((order) => todoOrderStatuses[key].includes(order.status)).length;
  });
  return counts;
}

function listOrders(todo = '') {
  const statuses = todo && Object.prototype.hasOwnProperty.call(todoOrderStatuses, todo) ? todoOrderStatuses[todo] : null;
  return read().orders.filter(isCustomerOrder)
    .filter((order) => !statuses || statuses.includes(order.status)).map(orderView);
}

function isCustomerOrder(order) {
  return (order.memberId || customerId) === customerId;
}

function getOrder(orderNo) {
  const order = read().orders.find((item) => item.orderNo === orderNo && isCustomerOrder(item));
  return order ? orderView(order) : null;
}

function renewCredential(orderNo) {
  const state = read();
  const order = state.orders.find((item) => item.orderNo === orderNo && isCustomerOrder(item));
  if (!order) return null;
  if (order.status === 'completed') return orderView(order);
  const updated = { ...order, credential: credential(orderNo, Date.now()) };
  write({ ...state, orders: state.orders.map((item) => item.orderNo === orderNo ? updated : item) });
  return orderView(updated);
}

function goodsView(state) {
  return rewards.map((reward) => {
    const stock = state.stock[reward.id] ?? reward.stock;
    return {
      ...reward, stock, available: stock > 0 && state.points >= reward.cost,
      costText: formatPoints(reward.cost)
    };
  });
}

function getPointsMall() {
  const state = read();
  const goods = goodsView(state);
  return {
    goods, balance: formatPoints(state.points), available: goods.filter((reward) => reward.available).length,
    entries: [
      ...[
        ...state.exchanges.map((exchange) => ({ ...exchange, change: '−' + formatPoints(exchange.cost) })),
        ...state.earnedPoints.map((entry) => ({ ...entry, change: '+' + formatPoints(entry.points) }))
      ].sort((a, b) => b.time - a.time).map((entry) => ({ ...entry, time: dateText(entry.time) })),
      { id: 'initial', name: '历史消费积分', time: '2026-12-06', change: '+' + formatPoints(startPoints) }
    ]
  };
}

function exchangeReward(rewardId, requestId) {
  const state = read();
  const previous = state.exchanges.find((item) => item.id === requestId);
  if (previous) return previous;
  const reward = goodsView(state).find((item) => item.id === rewardId);
  if (!reward || !reward.stock) throw new Error('商品库存不足');
  if (reward.cost > state.points) throw new Error('积分不足');
  const exchange = { id: requestId, name: reward.name, cost: reward.cost, time: Date.now(), code: 'EX-' + requestId };
  // 扣分、减库存和兑换记录在一次本地写入中更新。
  write({
    ...state, points: state.points - reward.cost,
    stock: { ...state.stock, [reward.id]: reward.stock - 1 },
    exchanges: [exchange, ...state.exchanges]
  });
  return exchange;
}

function listReports() {
  return [...read().newReports, ...reports];
}

function saveDemoReport(requestId) {
  const state = read();
  const previous = state.newReports.find((report) => report.id === requestId);
  if (previous) return previous;
  const report = { ...reports[0], id: requestId, date: dateText(Date.now(), false) };
  if (state.settings.advice) report.advice = state.settings.advice;
  write({ ...state, newReports: [report, ...state.newReports] });
  return report;
}

function getOverview() {
  const state = read();
  const account = state.accounts[customerId] || {};
  const storedCard = { ...member.storedCard };
  const sessionCard = { ...member.sessionCard };
  if (account.balance !== undefined) {
    storedCard.balance = formatPoints(Math.floor(account.balance / 100)) + '.' + String(account.balance % 100).padStart(2, '0');
  }
  if (account.sessions !== undefined) sessionCard.remaining = account.sessions;
  return {
    member: { ...member, storedCard, sessionCard },
    points: formatPoints(state.points), redeemable: goodsView(state).filter((reward) => reward.available).length,
    couponCount: usableCoupon() ? 1 : 0,
    orders: state.orders.filter(isCustomerOrder).length, reportCount: state.newReports.length + reports.length
  };
}

function listConsumption() {
  return [...read().verifications.filter((row) => row.memberId === customerId).map((row) => ({
    id: row.orderNo, name: row.projectName, time: dateText(row.time), store: row.store, staff: row.staff, change: row.change
  })), ...consumption];
}

function refundDemoOrder(orderNo, reason) {
  const state = read();
  const order = state.orders.find((item) => item.orderNo === orderNo && isCustomerOrder(item));
  if (!order || order.status !== 'paid') throw new Error('仅已支付且未核销的订单可自助退款');
  const now = Date.now();
  const updated = { ...order, status: 'refunded', refundReason: reason, refundedAt: now, credential: null };
  const message = { id: 'm' + now, memberId: order.memberId || customerId, type: 'refund', title: '退款成功',
    body: '您的订单「' + order.projectName + '」退款 ¥' + formatAmount(order.totalCents) + ' 已原路退回。', time: now, read: false };
  write({
    ...state,
    orders: state.orders.map((item) => item.orderNo === orderNo ? updated : item),
    coupons: state.coupons.map((coupon) => coupon.orderNo === orderNo && coupon.status === 2
      ? { ...coupon, status: coupon.expireAt > now ? 1 : 3, usedAt: null, orderNo: '' } : coupon),
    messages: [message, ...state.messages]
  });
  return orderView(updated);
}

module.exports = {
  member, newKey, getOverview, submitDemoOrder, getCompletedDraftOrder, dateText, orderView, formatPoints,
  listOrders, orderTodoCounts, getOrder, renewCredential, refundDemoOrder, getPointsMall, exchangeReward, listReports, saveDemoReport, listConsumption
};
