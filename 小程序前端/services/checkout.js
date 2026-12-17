const { customerGet, customerPost } = require('./session');

const requestId = () => 'order_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2);
const orderPath = (no) => '/order/' + encodeURIComponent(no);

const quoteOrder = (selection) => customerPost('/order/quote', { ...selection, request_id: requestId() });
const createOrder = (data, id) => customerPost('/order', { ...data, request_id: id });
const getOrder = (no) => customerGet(orderPath(no));
const syncPayment = (no) => customerPost(orderPath(no) + '/payment-status', { request_id: requestId() });
const refreshCredential = (no) => customerPost(orderPath(no) + '/credential', { request_id: requestId() });
const refundOrder = (no, reason) => customerPost(orderPath(no) + '/refund', { reason, request_id: requestId() });

async function startPayment(no, simulation, amount) {
  if (simulation) {
    const confirmed = await new Promise((resolve, reject) => wx.showModal({
      title: '确认模拟支付', content: '应付 ¥' + amount + '。本地模拟不会真实收款，成功后仍会按订单扣除积分和储值卡余额。',
      confirmText: '模拟支付', cancelText: '暂不支付',
      success: res => resolve(res.confirm), fail: () => reject(new Error('请重新确认模拟支付'))
    }));
    if (!confirmed) return;
  }
  const result = await customerPost(orderPath(no) + '/pay', { request_id: requestId(), confirm_simulation: !!simulation });
  if (result.simulated === true && simulation) return;
  if (result.paid_by_card === true && !simulation) return;
  const params = result.pay_params;
  if (simulation || !params || result.simulated) throw new Error('支付方式已变化，请刷新订单');
  return new Promise((resolve, reject) => {
    wx.requestPayment({
      ...params, success: () => resolve(),
      fail: (error) => {
        if (String(error.errMsg).includes('cancel')) resolve();
        else reject(new Error('微信支付暂未完成，请刷新订单状态'));
      }
    });
  });
}

function orderView(row) {
  const statuses = ['待支付', '已支付', '已核销', '已取消', '退款中', '已退款'];
  const keys = ['pending', 'paid', 'completed', 'cancelled', 'refunding', 'refunded'];
  const offline = row.status === 0 && [2, 3, 4].includes(row.payment_method);
  const storePaid = row.status === 1 && [2, 3, 4].includes(row.payment_method);
  const cardPaid = row.status === 1 && row.payment_method === 3;
  const status = offline ? 'in-store' : keys[row.status];
  return {
    orderNo: row.order_no, projectName: row.project_name, store: row.store_name,
    storeAddress: row.store_address, status, storePaid, cardPaid,
    statusText: offline ? '待到店结算' : (storePaid ? '已付待核销' : statuses[row.status]),
    paidText: row.paid_at, createdText: row.created_at, total: row.pay_amount,
    canPay: row.can_pay, canRefund: !!row.can_refund, onlinePending: status === 'pending' && [1, 5].includes(row.payment_method),
    simulate: !!row.wechat_simulation_enabled, simulated: !!row.payment_simulated,
    credential: row.credential ? { code: row.credential.code, expiresAt: row.credential.expires_at * 1000 } : null,
    duration: null,
    items: (row.items || []).map(item => ({ stepNo: item.step_no, stepName: item.step_name,
      name: item.product_name, price: item.amount })),
  };
}

module.exports = { createOrder, getOrder, orderView, quoteOrder, refreshCredential, refundOrder, requestId, startPayment, syncPayment };
