const { customerGet, rolePage } = require('../../services/session');
const { listOrders } = require('../../services/member');
const { isLiveCustomer } = require('../../services/live-catalog');
const { orderView } = require('../../services/checkout');

const todoTitles = { pending_payment: '待支付订单', pending_verification: '待核销订单' };
const emptyTitles = { pending_payment: '暂无待支付订单', pending_verification: '暂无待核销订单' };

Page(rolePage('customer', {
  data: { orders: [], page: 0, hasMore: false, loading: false, error: '', todo: '', emptyTitle: '还没有订单' },
  onLoad(options = {}) {
    const todo = Object.prototype.hasOwnProperty.call(todoTitles, options.todo) ? options.todo : '';
    this.setData({ todo, emptyTitle: emptyTitles[todo] || '还没有订单' });
    wx.setNavigationBarTitle({ title: todoTitles[todo] || '我的订单' });
  },
  onShow() {
    if (isLiveCustomer()) return this.reload();
    this.setData({ orders: listOrders(this.data.todo), page: 1, hasMore: false, error: '' });
  },
  onUnload() { this.closed = true; },
  reload() { return this.load(1); },
  nextPage() { return this.load(this.data.page + 1); },
  async load(page) {
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const query = { page };
      if (this.data.todo) query.todo = this.data.todo;
      const result = await customerGet('/orders', query);
      if (this.closed) return;
      const previous = page > 1 ? this.data.orders : [];
      this.setData({ orders: [...previous, ...result.orders.map(orderView)], page, hasMore: result.has_more });
    } catch (error) {
      if (!this.closed) this.setData({ error: error.message });
    } finally {
      if (!this.closed) this.setData({ loading: false });
    }
  },
}));
