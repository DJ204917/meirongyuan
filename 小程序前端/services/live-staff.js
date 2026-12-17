const { isPreview, getRole, staffGet } = require('./session');

const orderStates = ['待支付', '已支付', '已完成', '已取消', '退款中', '已退款'];
const reminderTypes = ['', 'due', 'birthday', 'card', 'appointment'];
const reminderLabels = ['', '护理到期', '生日提醒', '次卡余额', '到店预约'];

function asReminder(row) {
  const status = Number(row.status);
  const now = new Date();
  const today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
  return {
    id: String(row.id), name: row.member_name, customerId: row.display_id || row.member_name || '', type: reminderTypes[row.type], tag: reminderLabels[row.type],
    title: row.content, date: row.ref_date, staff: row.owner_name,
    notifiedToday: Boolean(row.notified_at) && row.notified_at.slice(0, 10) === today,
    couponHeld: Boolean(row.coupon_held), couponAmount: row.coupon_amount ? String(parseFloat(row.coupon_amount)) : '',
    result: status > 0 ? { action: status === 1 ? 'contacted' : 'ignored', note: row.result_note } : null,
  };
}

function asOrder(row) {
  return {
    id: row.id, orderNo: row.order_no, memberName: row.member_name, customerId: row.display_id || row.member_name || '', projectName: row.project_name,
    status: Number(row.status), statusText: Number(row.status) === 0 && Number(row.requested_pay_type) > 1 ? '待到店' :
      (Number(row.payment_simulated) ? '模拟 · ' : '') + orderStates[row.status], total: row.pay_amount,
    createdText: row.created_at, actions: row.actions || {}, cards: row.cards || [],
  };
}

async function fetchStaffProject(id) {
  const { project, steps } = await staffGet('/catalog', { id });
  return {
    id: project.id, name: project.name, canConfigure: project.can_configure,
    steps: steps.map(step => ({ ...step, productCount: step.product_count })),
  };
}

function fetchStaffStep(id, step, choices) {
  const data = { id, step, items: choices.slice(0, step - 1).join(',') };
  if (choices[step - 1]) data.candidate = choices[step - 1];
  return staffGet('/catalog', data);
}

module.exports = {
  isLiveStaff: () => getRole() === 'staff' && !isPreview(),
  asOrder, asReminder, fetchStaffProject, fetchStaffStep, loadWorkbench: () => staffGet('/workbench'),
};
