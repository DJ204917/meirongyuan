// 模拟原生页面生命周期与微信登录平台。首页和顾客资料通过本机 HTTP 服务查询。
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const { once } = require('node:events');
const { createInterface } = require('node:readline');
const { randomBytes } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const storage = new Map();
let route, fixture, exit, title, loginInput, actualProfile, definition, catalogRequests = 0;
const videoFullScreen = [];
const pageScrolls = [];
let stubPageHeight = 0;

global.Page = (options) => { definition = options; };
function mount(name, options = {}) {
  const file = require.resolve('../../小程序前端/pages/' + name + '/index.js');
  delete require.cache[file];
  require(file);
  const page = { ...definition, data: structuredClone(definition.data), setData(fields, callback) { Object.assign(this.data, fields); if (callback) callback(); } };
  page.loaded = page.onLoad?.(options);
  return page;
}
global.wx = {
  getAccountInfoSync: () => ({ miniProgram: { envVersion: 'develop' } }),
  getDeviceInfo: () => ({ platform: 'devtools' }),
  login: ({ success }) => success({ code: randomBytes(16).toString('hex') }),
  setStorageSync: (key, value) => storage.set(key, value),
  getStorageSync: (key) => storage.get(key),
  removeStorageSync: (key) => storage.delete(key),
  reLaunch({ url, success }) {
    assert.notEqual(url, '/pages/home/index', '顾客首页使用原生标签页路由');
    route = url;
    success?.();
  },
  switchTab({ url, success }) { route = url; success?.(); },
  navigateBack({ success } = {}) { route = '/pages/mine/index'; success?.(); },
  navigateTo({ url, complete }) { route = url; complete?.(); },
  redirectTo({ url, success, complete }) { route = url; success?.(); complete?.(); },
  pageScrollTo(options) { pageScrolls.push(options); },
  getWindowInfo: () => ({ windowHeight: 600 }),
  createSelectorQuery() {
    const query = { select() { return query; }, boundingClientRect() { return query; }, exec(cb) { cb([{ height: stubPageHeight }]); } };
    return query;
  },
  createVideoContext(id) {
    return { requestFullScreen(options) { videoFullScreen.push({ id, direction: options.direction }); } };
  },
  setNavigationBarTitle(args) { title = args.title; },
  showToast() {}, stopPullDownRefresh() {},
  async request(args) {
    try {
      const { url, data, header, method } = args;
      assert.equal(new URL(url).origin, 'http://127.0.0.1:8000');
      if (url.endsWith('/login')) {
        assert.equal(method, 'POST');
        if (!loginInput) {
          loginInput = { ...data };
          return args.fail(); // 验证断网重试复用同一请求号与临时凭证。
        }
        assert.deepEqual(data, loginInput);
        assert.match(data.request_id, /^[A-Za-z0-9_-]{16,64}$/);
        fixture = spawn(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'miniapp-login.php')], {
          cwd: path.join(__dirname, '..'), windowsHide: true, stdio: ['pipe', 'pipe', 'inherit']
        });
        exit = once(fixture, 'exit');
        const lines = createInterface({ input: fixture.stdout });
        const next = lines[Symbol.asyncIterator]().next();
        fixture.stdin.write(JSON.stringify(data) + '\n');
        const body = JSON.parse((await next).value);
        assert.equal(body.request_id, data.request_id);
        return args.success({ statusCode: 200, data: body });
      }
      const address = new URL(url);
      if (method === 'GET') {
        for (const [key, value] of Object.entries(data || {})) address.searchParams.set(key, value);
      }
      const response = await fetch(address, { method, headers: header,
        body: method === 'POST' ? JSON.stringify(data) : undefined, signal: AbortSignal.timeout(8000) });
      const result = await response.json();
      if (url.endsWith('/member/profile')) {
        assert.ok(header.Authorization?.startsWith('Bearer '));
        if (method === 'GET') actualProfile = result.data;
      } else if (address.pathname.endsWith('/home')) {
        assert.ok(!header.Authorization);
      } else {
        assert.ok(header.Authorization?.startsWith('Bearer '));
        catalogRequests++;
      }
      args.success({ statusCode: response.status, data: result });
    } catch (e) {
      console.error('页面请求测试失败', e.name);
      args.fail();
    }
  }
};

const tap = (values) => ({ currentTarget: { dataset: values } });
const agree = (page, checked = true) => page.changeAgreement({ detail: { value: checked ? ['agree'] : [] } });
const enterDemo = (role) => require('../../小程序前端/services/session').enterRole(role, '', true);

async function testAgreements() {
  const page = mount('login');
  await page.loaded;
  const initialRoute = route;
  const original = { request: wx.request, login: wx.login, showToast: wx.showToast };
  const calls = [], messages = [];
  wx.showToast = ({ title }) => messages.push(title);
  wx.login = ({ fail }) => { calls.push('wx.login'); fail(); };
  wx.request = ({ url, success }) => {
    const pathname = new URL(url).pathname;
    calls.push(pathname);
    const sms = pathname === '/api/c/login/sms';
    success({ statusCode: 200, data: { code: sms ? 0 : 1001, request_id: 'test',
      msg: '测试登录到此结束', data: sms ? { challenge: 'test', resend_after: 0, local_preview: true } : null } });
  };
  async function blocked(method) {
    const count = calls.length;
    await page[method]();
    assert.deepEqual(messages.splice(0), ['请阅读并勾选协议'], method);
    assert.equal(calls.length, count, method);
    assert.equal(route, initialRoute);
    assert.equal(page.data.loading || page.data.sending, false);
  }
  try {
    assert.equal(page.data.agreed, false);
    assert.equal('canPreview' in page.data, false, '登录页不应再有预览状态');
    assert.equal(page.previewCustomer, undefined);
    assert.equal(page.previewStaff, undefined);
    const loginWxml = fs.readFileSync(path.join(__dirname, '../../小程序前端/pages/login/index.wxml'), 'utf8');
    assert.ok(!/previewCustomer|previewStaff|预览顾客端|预览门店端|canPreview/.test(loginWxml), '登录页不应再有预览入口');
    await blocked('requestCode');
    page.setPhone({ detail: { value: '13800000000' } });
    for (const type of ['user', 'privacy']) {
      const doc = mount('agreement', { type });
      assert.equal(doc.data.title, type === 'user' ? '用户协议' : '隐私协议');
      assert.ok(doc.data.sections.length);
      assert.equal(page.data.agreed, false);
    }
    await blocked('signInWechat');
    agree(page);
    await page.requestCode();
    // 协议页会读取 /home 的会员权益正文，属背景请求，不计入登录短信断言。
    assert.deepEqual(calls.filter(p => p !== '/api/c/home'), ['/api/c/login/sms']);
    page.setCode({ detail: { value: '123456' } });
    agree(page, false);
    await blocked('requestCode');
    await blocked('submitPhone');
    agree(page);
    await page.submitPhone();
    assert.equal(calls.at(-1), '/api/c/login/phone');
    page.selectRole(tap({ role: 'staff' }));
    assert.equal(page.data.agreed, false);
    await blocked('signInStaff');
    page.setStaffUsername({ detail: { value: 'test' } });
    page.setStaffPassword({ detail: { value: 'test-only' } });
    await blocked('signInStaff');
    agree(page);
    await page.signInStaff();
    assert.equal(calls.at(-1), '/api/s/login');
    page.selectRole(tap({ role: 'customer' }));
    assert.equal(page.data.agreed, false);
    console.log('通过  协议阅读、未勾选拦截、取消后重发与登录、切换角色重新确认（模拟短信及账号接口）');
  } finally {
    page.onUnload();
    Object.assign(wx, original);
  }
}

async function testCatalog() {
  const category = mount('category', { top: 'face' });
  await category.loaded;
  assert.equal(category.data.error, '');
  assert.deepEqual(category.data.directions.map(item => item.headline), ['面部基础护理', '面部问题肌调理']);
  const id = category.data.directions[0].id;
  const detail = mount('project', { id });
  await detail.loaded;
  assert.equal(detail.data.project.steps.length, 7);
  assert.equal(detail.data.startingPrice, '233.00');
  const guide = mount('scan-guide', { id });
  await guide.loaded;
  guide.skipDetection();
  assert.equal(route, '/pages/config/index?id=' + id + '&scanSkipped=1');
  const config = mount('config', { id, scanSkipped: '1' });
  await config.loaded;
  assert.equal(config.data.error, '');
  assert.equal(config.data.step.no, 1);
  assert.equal(config.data.total, '3.00');
  const initialRequests = catalogRequests;
  const herbal = config.data.products.find(item => item.price === '5.00');
  assert.ok(herbal);
  config.selectProduct(tap({ id: herbal.id, step: 1 }));
  assert.equal(config.data.total, '5.00');
  assert.equal(config.data.step.no, 1);
  assert.equal(config.data.items.length, 0);
  assert.equal(catalogRequests, initialRequests);
  await config.nextStep(tap({ step: 1 }));
  assert.equal(config.data.step.no, 2);
  assert.equal(config.data.items[0].name, herbal.name);
  assert.equal(config.data.total, '11.00');
  const changedMassage = config.data.products.find(item => item.price === '12.00');
  config.selectProduct(tap({ id: changedMassage.id, step: 2 }));
  await config.nextStep(tap({ step: 2 }));
  assert.equal(config.data.step.no, 3);
  await config.editStep(tap({ step: 1 }));
  assert.equal(config.data.candidateId, herbal.id);
  const gentle = config.data.products.find(item => item.price === '3.00');
  config.selectProduct(tap({ id: gentle.id, step: 1 }));
  await config.nextStep(tap({ step: 1 }));
  assert.equal(config.data.step.no, 2);
  assert.notEqual(config.data.candidateId, changedMassage.id);
  assert.equal(config.data.total, '9.00');
  for (let i = 2; i <= 7; i++) await config.nextStep(tap({ step: i }));
  assert.equal(route, '/pages/order-confirm/index?id=' + id);
  const summary = mount('order-confirm', { id });
  await summary.onShow();
  assert.equal(summary.data.error, '');
  assert.equal(summary.data.ready, true);
  assert.equal(summary.data.items.length, 7);
  assert.equal(summary.data.total, '233.00');
  assert.equal(summary.data.live, true);
  assert.equal(summary.data.storeIndex, 0);
  assert.equal(summary.data.quoteReady, true);
  assert.equal(summary.data.usingCoupon, false);
  assert.ok(summary.data.usableCoupons.length >= 1);
  assert.equal(summary.data.availablePoints % 100, 0);
  assert.ok(summary.data.pointsRetained >= 0 && summary.data.pointsRetained < 100);
  await summary.selectStore({ detail: { value: '1' } });
  assert.equal(summary.data.checkoutError, '');
  assert.equal(summary.data.quoteReady, true);
  summary.openCouponSheet();
  assert.equal(summary.data.couponSheet, true);
  await summary.chooseCoupon(tap({ id: summary.data.usableCoupons[0].id }));
  assert.equal(summary.data.usingCoupon, true);
  assert.equal(summary.data.couponDeduct, '80.00');
  assert.equal(summary.data.total, '153.00');
  await summary.changePoints({ detail: { value: true } });
  assert.equal(summary.data.usingPoints, 0, '用券时积分应互斥');
  await summary.chooseCoupon(tap({ id: 'none' }));
  assert.equal(summary.data.usingCoupon, false);
  assert.equal(summary.data.total, '233.00');
  if (summary.data.availablePoints > 0) {
    await summary.changePoints({ detail: { value: true } });
    assert.equal(summary.data.usingPoints, summary.data.availablePoints);
    assert.equal(summary.data.total, (233 - Number(summary.data.discount)).toFixed(2));
    await summary.changePoints({ detail: { value: false } });
    assert.equal(summary.data.total, '233.00');
  }
  summary.selectPayment(tap({ id: 'store' }));
  assert.equal(summary.data.subSheet, 'store');
  summary.chooseStoreSub(tap({ id: 'cash' }));
  assert.equal(summary.data.storeSub, 'cash');
  assert.equal(summary.data.subSheet, '');
  await summary.placeOrder();
  assert.equal(summary.data.checkoutError, '');
  const no = new URL('http://local' + route).searchParams.get('no');
  assert.match(no, /^TK[A-Z0-9]+$/);
  const receipt = mount('order-receipt', { no, fresh: '1' });
  await receipt.onShow();
  assert.equal(receipt.data.error, '');
  assert.equal(receipt.data.order.status, 'in-store');
  assert.equal(receipt.data.order.total, '233.00');
  assert.ok(receipt.data.rows.length > 0);
  receipt.onUnload();
  const orders = mount('orders');
  await orders.onShow();
  assert.deepEqual(orders.data.orders.map(item => item.orderNo), [no]);
  orders.onUnload();
  const todoMine = mount('mine');
  await todoMine.onShow();
  assert.deepEqual(todoMine.data.todos.map(item => [item.id, item.name, item.count, item.url]), [
    ['pending_payment', '待支付', 1, '/pages/orders/index?todo=pending_payment'],
    ['pending_verification', '待核销', 0, '/pages/orders/index?todo=pending_verification']
  ]);
  todoMine.onUnload();
  const unpaid = mount('orders', { todo: 'pending_payment' });
  await unpaid.onShow();
  assert.equal(title, '待支付订单');
  assert.equal(unpaid.data.todo, 'pending_payment');
  assert.deepEqual(unpaid.data.orders.map(item => item.orderNo), [no]);
  assert.equal(unpaid.data.orders[0].status, 'in-store');
  unpaid.onUnload();
  const toVerify = mount('orders', { todo: 'pending_verification' });
  await toVerify.onShow();
  assert.equal(title, '待核销订单');
  assert.equal(toVerify.data.emptyTitle, '暂无待核销订单');
  assert.deepEqual(toVerify.data.orders, []);
  toVerify.onUnload();
  const allOrders = mount('orders');
  await allOrders.onShow();
  assert.equal(title, '我的订单');
  assert.equal(allOrders.data.emptyTitle, '还没有订单');
  assert.deepEqual(allOrders.data.orders.map(item => item.orderNo), [no]);
  allOrders.onUnload();
  await assert.rejects(require('../../小程序前端/services/session').customerGet('/orders', { todo: 'unknown' }), { code: 1001 });
  console.log('通过  选择首个门店、真实试算、两大型态到店现金结算、数据库订单列表、待支付与待核销筛选和凭证');

  const body = mount('category', { top: 'body' });
  await body.loaded;
  assert.deepEqual(body.data.directions.map(item => item.headline), ['身体基础护理', '身体特色调理']);
  const bodyId = body.data.directions[0].id;
  const bodyConfig = mount('config', { id: bodyId });
  await bodyConfig.loaded;
  assert.equal(bodyConfig.data.step.no, 1);
  for (let i = 1; i <= 3; i++) await bodyConfig.nextStep(tap({ step: i }));
  const bodySummary = mount('order-confirm', { id: bodyId });
  await bodySummary.onShow();
  assert.equal(bodySummary.data.items.length, 3);
  assert.equal(bodySummary.data.total, '104.00');
  await bodySummary.selectStore({ detail: { value: '1' } });
  assert.equal(bodySummary.data.quoteReady, true);
  assert.equal(bodySummary.data.usingCoupon, false);
  bodySummary.openCouponSheet();
  await bodySummary.chooseCoupon(tap({ id: bodySummary.data.usableCoupons[0].id }));
  assert.equal(bodySummary.data.usingCoupon, true);
  assert.equal(bodySummary.data.couponDeduct, '80.00');
  assert.equal(bodySummary.data.total, '24.00');
  bodySummary.selectPayment(tap({ id: 'store' }));
  bodySummary.chooseStoreSub(tap({ id: 'cash' }));
  await bodySummary.placeOrder();
  assert.equal(bodySummary.data.checkoutError, '');
  const couponOrderNo = new URL('http://local' + route).searchParams.get('no');
  assert.match(couponOrderNo, /^TK[A-Z0-9]+$/);
  const usedCoupons = mount('coupons');
  await usedCoupons.onShow();
  assert.equal(usedCoupons.data.shown.length, 0);
  usedCoupons.switchTab(tap({ id: 2 }));
  assert.equal(usedCoupons.data.shown.length, 1);
  assert.equal(usedCoupons.data.shown[0].statusText, '已使用');
  usedCoupons.onUnload();
  const mineAfterCoupon = mount('mine');
  await mineAfterCoupon.onShow();
  assert.equal(mineAfterCoupon.data.links.find(link => link.id === 'coupons').detail, '0 张可用');
  mineAfterCoupon.onUnload();
  console.log('通过  汇总页券默认不选、半屏选券抵扣、积分互斥、用券下单后券转已使用');
  const autoLive = mount('config', { id, scanId: '23', fresh: '1' });
  await autoLive.loaded;
  assert.equal(autoLive.data.error, '');
  assert.equal(autoLive.data.step.no, 1);
  assert.equal(autoLive.data.items.length, 0);
  assert.equal(autoLive.data.candidateId, autoLive.data.products[0].id);
  assert.equal(autoLive.data.products.filter(item => item.recommended).length, 0);
  for (let i = 1; i <= 7; i++) await autoLive.nextStep(tap({ step: i }));
  assert.equal(route, '/pages/order-confirm/index?id=' + id);
  const autoLiveSummary = mount('order-confirm', { id });
  await autoLiveSummary.onShow();
  assert.equal(autoLiveSummary.data.ready, true);
  assert.equal(autoLiveSummary.data.items.length, 7);
  assert.equal(autoLiveSummary.data.checkoutError, '');
  assert.equal(autoLiveSummary.data.quoteReady, true);
  console.log('通过  live 面诊入口清草稿落第一步、非本人面诊不打标签、逐步进汇总');
  console.log('通过  P02/P03/P04、点击产品留在原步、确认后前进、回退改选与面部/身体汇总');

  const denied = await fetch('http://127.0.0.1:8000/api/c/categories?top=face');
  assert.equal(denied.status, 401);
  assert.equal((await denied.json()).code, 1002);
  const { customerGet } = require('../../小程序前端/services/session');
  await assert.rejects(customerGet('/projects/' + id + '/steps', { step: 2 }), { code: 2002 });
  await assert.rejects(customerGet('/projects/' + id + '/steps', { step: 1, product_id: 4294967295 }), { code: 2001 });
  console.log('通过  目录鉴权、跳步和无效产品拦截');
}

async function testScanProcessing() {
  const task = 'a'.repeat(32);
  const offline = mount('scan-processing', { id: 'face-basic', task });
  assert.equal(offline.data.live, true);
  offline.startedAt = Date.now() - 9000;
  offline.taskStatus = 'queued';
  offline.taskWorkerOnline = false;
  offline.tick();
  assert.equal(offline.data.failed, true);
  assert.match(offline.data.message, /AI 检测服务未启动/);
  offline.onUnload();

  const queued = mount('scan-processing', { id: 'face-basic', task });
  queued.startedAt = Date.now() - 31000;
  queued.taskStatus = 'queued';
  queued.taskWorkerOnline = true;
  queued.tick();
  assert.equal(queued.data.failed, false);
  assert.equal(queued.data.statusText, '排队中');
  queued.startedAt = Date.now() - 121000;
  queued.tick();
  assert.equal(queued.data.failed, true);
  assert.match(queued.data.message, /长时间未响应/);
  queued.onUnload();

  const processing = mount('scan-processing', { id: 'face-basic', task });
  processing.taskStatus = 'processing';
  processing.taskWorkerOnline = true;
  processing.startedAt = Date.now() - 8100;
  processing.tick();
  assert.ok(processing.data.progress >= 85 && processing.data.progress <= 86, '8 秒进度应到约 85%');
  assert.equal(processing.data.statusText, 'AI 深度分析中，请稍候');
  processing.startedAt = Date.now() - 40000;
  processing.tick();
  assert.ok(processing.data.progress >= 90 && processing.data.progress <= 95, '等待越久进度缓慢爬升');
  processing.startedAt = Date.now() - 121000;
  processing.tick();
  assert.equal(processing.data.failed, true);
  assert.match(processing.data.message, /分析耗时过长/);
  processing.onUnload();

  const done = mount('scan-processing', { id: 'face-basic', task });
  done.succeeded = true;
  done.reportUrl = '/pages/scan-report/index?report=1&id=face-basic';
  done.startedAt = Date.now() - 8000;
  done.tick();
  assert.equal(done.data.progress, 100);
  assert.equal(done.terminal, true);
  await new Promise(resolve => setTimeout(resolve, 700));
  assert.equal(route, '/pages/scan-report/index?report=1&id=face-basic');
  done.onUnload();
  console.log('通过  检测中页 8 秒到 85% 后缓慢爬升、排队/离线提示、超 120 秒失败与成功后跳报告');
}

async function testLanDev() {
  const apiPath = require.resolve('../../小程序前端/services/api');
  delete require.cache[apiPath];
  const api = require(apiPath);
  const original = { getAccountInfoSync: wx.getAccountInfoSync, getDeviceInfo: wx.getDeviceInfo, request: wx.request, downloadFile: wx.downloadFile };
  const urls = [];
  wx.request = ({ url, success }) => {
    urls.push(url);
    success({ statusCode: 200, data: { code: 0, msg: 'ok', request_id: 'r', data: { ok: true } } });
  };
  try {
    wx.getAccountInfoSync = () => ({ miniProgram: { envVersion: 'develop' } });
    wx.getDeviceInfo = () => ({ platform: 'android' });
    assert.equal(api.isLocalPreview(), false);
    assert.equal(api.isLanDev(), true);
    await api.request('/home');
    assert.match(urls.at(-1), /^http:\/\/192\.168\.\d+\.\d+:8000\/api\/c\/home$/);
    assert.match(api.mediaUrl('/uploads/catalog/' + 'a'.repeat(32) + '.jpg'), /^http:\/\/192\.168\.\d+\.\d+:8000\/uploads\/catalog\//);
    assert.equal(api.mediaUrl('/assets/photos/face-serum-hyaluronic.jpg'), '/assets/photos/face-serum-hyaluronic.jpg');
    assert.equal(api.mediaUrl('/assets/video/promo.mp4'), '');
    assert.equal(api.mediaUrl('/uploads/video/demo.mp4'), '');
    assert.equal(api.videoSrc('/assets/video/promo.mp4'), '');
    assert.equal(api.videoSrc('/uploads/video/demo.mp4'), '');
    assert.equal(api.videoSrc('https://cdn.example.com/promo.mp4'), 'https://cdn.example.com/promo.mp4');
    const downloads = [];
    wx.downloadFile = ({ url, success, fail }) => {
      downloads.push(url);
      if (url.includes('missing.mp4')) return fail({ errMsg: 'downloadFile:fail' });
      if (url.includes('retry.mp4') && downloads.filter((item) => item.endsWith('/retry.mp4')).length === 1) {
        return success({ statusCode: 404, tempFilePath: '' });
      }
      success({ statusCode: 200, tempFilePath: 'wxfile://tmp/' + url.split('/').pop() });
    };
    assert.equal(await api.resolveVideo('/assets/video/promo.mp4'), 'wxfile://tmp/promo.mp4');
    assert.equal(await api.resolveVideo('/assets/video/promo.mp4'), 'wxfile://tmp/promo.mp4');
    assert.equal(downloads.filter((url) => url.endsWith('/assets/video/promo.mp4')).length, 1, '真机同地址视频会话内复用本地临时文件');
    assert.match(downloads[0], /^http:\/\/192\.168\.\d+\.\d+:8000\/assets\/video\/promo\.mp4$/);
    assert.equal(await api.resolveVideo('/uploads/video/upload.mp4'), 'wxfile://tmp/upload.mp4');
    assert.match(downloads.at(-1), /^http:\/\/192\.168\.\d+\.\d+:8000\/uploads\/video\/upload\.mp4$/);
    assert.equal(await api.resolveVideo('/assets/video/missing.mp4'), '');
    assert.equal(await api.resolveVideo('/assets/video/retry.mp4'), '');
    assert.equal(await api.resolveVideo('/assets/video/retry.mp4'), 'wxfile://tmp/retry.mp4');
    assert.equal(downloads.filter((url) => url.endsWith('/assets/video/retry.mp4')).length, 2, '下载失败不缓存并在下次重试');
    assert.equal(await api.resolveVideo('https://cdn.example.com/a.mp4'), 'https://cdn.example.com/a.mp4');
    assert.ok(!downloads.some((url) => url.includes('cdn.example.com')), 'HTTPS 视频直接播放不下载');
    assert.ok(fs.existsSync(path.join(__dirname, '../../小程序前端/assets/photos/face-serum-hyaluronic.jpg')), '推荐位包内照片应存在');
    wx.getDeviceInfo = () => ({ platform: 'devtools' });
    assert.equal(api.isLanDev(), false);
    assert.match(api.mediaUrl('/assets/photos/face-serum-hyaluronic.jpg'), /^http:\/\/127\.0\.0\.1:8000\/assets\/photos\//);
    assert.match(api.mediaUrl('/assets/video/promo.mp4'), /^http:\/\/127\.0\.0\.1:8000\/assets\/video\/promo\.mp4$/);
    assert.match(api.videoSrc('/assets/video/promo.mp4'), /^http:\/\/127\.0\.0\.1:8000\/assets\/video\/promo\.mp4$/);
    assert.equal(api.videoSrc('/uploads/video/upload.mp4'), 'http://127.0.0.1:8000/uploads/video/upload.mp4');
    const downloadCount = downloads.length;
    assert.equal(await api.resolveVideo('/assets/video/promo.mp4'), 'http://127.0.0.1:8000/assets/video/promo.mp4');
    assert.equal(downloads.length, downloadCount, '开发者工具直接播放不触发下载');
    await api.request('/home');
    assert.match(urls.at(-1), /^http:\/\/127\.0\.0\.1:8000\/api\/c\/home$/);
    wx.getAccountInfoSync = () => ({ miniProgram: { envVersion: 'trial' } });
    wx.getDeviceInfo = () => ({ platform: 'android' });
    assert.equal(api.isLanDev(), false);
    await assert.rejects(api.request('/home'), /当前版本尚未配置后端服务地址/);
    wx.getAccountInfoSync = () => ({ miniProgram: { envVersion: 'develop' } });
    wx.request = ({ fail }) => fail({ errMsg: 'request:fail url not in domain list' });
    await assert.rejects(api.request('/home'), /不校验合法域名/);
    wx.request = ({ fail }) => fail({ errMsg: 'request:fail errcode:-102' });
    await assert.rejects(api.request('/home'), /无法连接后端.*-102/);
    console.log('通过  开发版真机调试经局域网地址访问后端，体验/正式版仍要求 HTTPS 域名');
  } finally {
    Object.assign(wx, original);
    if (original.downloadFile === undefined) delete wx.downloadFile;
    delete require.cache[apiPath];
  }
}

async function testLanHome() {
  const original = { getDeviceInfo: wx.getDeviceInfo, request: wx.request, downloadFile: wx.downloadFile };
  const downloads = [];
  let mode = 'ok';
  let bannerVideo = '/assets/video/promo.mp4';
  let entryVideo = '/assets/video/entry.mp4';
  wx.getDeviceInfo = () => ({ platform: 'android' });
  wx.downloadFile = ({ url, success, fail }) => {
    downloads.push(url);
    setTimeout(() => {
      if (mode !== 'ok') return fail({ errMsg: 'downloadFile:fail' });
      success({ statusCode: 200, tempFilePath: 'wxfile://tmp/' + url.split('/').pop() });
    }, 5);
  };
  wx.request = (args) => {
    const url = args.url.replace(/^http:\/\/192\.168\.\d+\.\d+:8000/, 'http://127.0.0.1:8000');
    if (url.endsWith('/api/c/home')) {
      return original.request({
        ...args, url,
        success(result) {
          const home = result.data && result.data.data;
          if (home) {
            home.banner = { ...home.banner, video: bannerVideo };
            if (home.categories && home.categories[0]) home.categories[0].video = entryVideo;
          }
          args.success(result);
        }
      });
    }
    return original.request({ ...args, url });
  };
  try {
    const lanHome = mount('home');
    await lanHome.onShow();
    assert.equal(lanHome.data.home.video, '', '真机局域网调试横幅下载完成前应显示回落图片');
    assert.equal(lanHome.data.categories[0].video, '', '真机局域网调试入口视频下载完成前应显示封面图');
    await new Promise((resolve) => setTimeout(resolve, 30));
    assert.equal(lanHome.data.home.video, 'wxfile://tmp/promo.mp4', '真机横幅视频应下载为本地临时文件播放');
    assert.equal(lanHome.data.categories[0].video, 'wxfile://tmp/entry.mp4', '真机入口视频应下载为本地临时文件播放');
    assert.ok(downloads.length === 2 && downloads.every((url) => /^http:\/\/192\.168\.\d+\.\d+:8000\/assets\/video\//.test(url)),
      '真机首页视频应从局域网地址下载');
    lanHome.openPromo();
    assert.deepEqual(videoFullScreen.at(-1), { id: 'promoVideo', direction: 90 }, '本地临时文件视频仍可全屏');
    const beforeRefresh = downloads.length;
    await lanHome.onPullDownRefresh();
    await new Promise((resolve) => setTimeout(resolve, 30));
    assert.equal(downloads.length, beforeRefresh, '同地址视频刷新应复用会话内本地文件');
    assert.equal(lanHome.data.home.video, 'wxfile://tmp/promo.mp4');
    mode = 'fail';
    bannerVideo = '/assets/video/missing.mp4';
    entryVideo = '';
    await lanHome.onShow();
    await new Promise((resolve) => setTimeout(resolve, 30));
    assert.equal(lanHome.data.home.video, '', '视频下载失败应回落图片');
    assert.equal(lanHome.data.videoFailed, false, '下载失败不视为播放错误，下次进入仍会重试');
    mode = 'ok';
    await lanHome.onShow();
    await new Promise((resolve) => setTimeout(resolve, 30));
    assert.equal(lanHome.data.home.video, 'wxfile://tmp/missing.mp4', '失败后再次进入首页应重新下载并播放');
    lanHome.onUnload();
  } finally {
    wx.getDeviceInfo = original.getDeviceInfo;
    wx.request = original.request;
    if (original.downloadFile === undefined) delete wx.downloadFile; else wx.downloadFile = original.downloadFile;
  }
  console.log('通过  真机局域网首页横幅与入口视频先回落图片、下载到本地后播放、刷新复用与失败重试');
}

async function testHomeCarousel() {
  const wxml = fs.readFileSync(path.join(__dirname, '../../小程序前端/pages/home/index.wxml'), 'utf8');
  const wxss = fs.readFileSync(path.join(__dirname, '../../小程序前端/pages/home/index.wxss'), 'utf8');
  const style = JSON.parse(fs.readFileSync(path.join(__dirname, '../../小程序前端/pages/home/index.json'), 'utf8'));
  assert.ok(/page\s*\{[^}]*background:\s*#ead9d4/i.test(wxss), '首页页面底色应为原型豆沙粉 #EAD9D4');
  assert.equal(style.navigationBarBackgroundColor, '#EAD9D4', '首页导航栏应沿用豆沙粉底色');
  assert.equal(style.backgroundColor, '#EAD9D4', '首页窗口/下拉底色应为豆沙粉');
  assert.ok(/\.quick-row\s*\{[^}]*background:\s*rgba\(255,\s*250,\s*247,\s*0\.58\)/.test(wxss), '快捷点击栏应使用与豆沙粉低对比的浅奶油粉底');
  assert.ok(!/\.quick-row\s*\{[^}]*background:\s*var\(--surface\)/.test(wxss), '快捷点击栏不应使用高对比纯白底');
  assert.ok(wxml.includes('class="card home-category home-carousel"'), '面部与身体入口应合并为一张轮播卡片');
  assert.ok(!/<navigator[^>]*home-category/.test(wxml), '首页不应再渲染两张入口卡片');
  const swiperStart = wxml.indexOf('<swiper ');
  const swiperEnd = wxml.indexOf('<swiper-item', swiperStart);
  assert.ok(swiperStart >= 0 && swiperEnd > swiperStart, '首页入口应使用 swiper 合并轮播');
  const swiperTag = [wxml.slice(swiperStart, swiperEnd)];
  for (const fragment of ['interval="3000"', 'duration="400"', 'circular="{{categories.length > 1}}"',
    'autoplay="{{categories.length > 1 && carouselRunning}}"', 'bindchange="onCategoryChange"',
    'bindtouchstart="onCategoryTouchStart"', 'bindtouchend="onCategoryTouchEnd"', 'bindtouchcancel="onCategoryTouchEnd"']) {
    assert.ok(swiperTag[0].includes(fragment), '轮播 swiper 缺少属性 ' + fragment);
  }
  assert.ok(wxml.includes('wx:if="{{categories.length > 1}}" class="carousel-dots"'), '仅多屏显示指示点');
  assert.ok(wxml.includes('categoryCurrent === index && item.video && !categoryVideoFailed[item.id]'), '入口视频仅当前屏播放');
  assert.equal((wxml.match(/class="category-video-touch"/g) || []).length, 1, '视频区域应有透明触控层');
  assert.ok(wxml.includes('bindtap="openCategory"') && wxml.includes('data-url="/pages/category/index?top={{item.top}}"'), '点击当前屏进入对应分类');
  assert.ok(wxml.includes('暂无上架的护理分类'), '两个板块都下架时应保留空态');

  const page = mount('home');
  await page.onShow();
  assert.deepEqual(page.data.categories.map(item => item.top), ['face', 'body'], '首页入口固定面部在前、身体在后');
  const fallbackDetail = page.data.categories[1].detail;
  assert.ok(fallbackDetail, '未覆盖简介时应回落分类描述');
  assert.equal(page.data.categoryCurrent, 0);
  assert.equal(page.data.carouselRunning, true);
  page.onCategoryChange({ detail: { current: 1 } });
  assert.equal(page.data.categoryCurrent, 1, '滑动切换屏应更新当前索引');
  page.onCategoryTouchStart();
  assert.equal(page.data.carouselRunning, false, '手指拖动期间应暂停自动切换');
  page.onCategoryTouchEnd();
  assert.equal(page.data.carouselRunning, true, '松手后应重新开始 3 秒计时');
  page.onHide();
  assert.equal(page.data.carouselRunning, false, '离开首页应停止自动轮播');
  page.onCategoryTouchEnd();
  assert.equal(page.data.carouselRunning, false, '首页隐藏时松手不应恢复轮播');
  await page.onShow();
  assert.equal(page.data.categoryCurrent, 0, '再次显示首页应回到第一屏');
  assert.equal(page.data.carouselRunning, true, '再次显示首页应重新计时');
  page.openCategory({ currentTarget: { dataset: { url: '/pages/category/index?top=' + page.data.categories[1].top } } });
  assert.equal(route, '/pages/category/index?top=body', '点击当前身体屏应进入身体分类');
  page.onUnload();

  const original = wx.request;
  let mode = 'subtitle';
  wx.request = (args) => {
    const url = args.url.replace(/^http:\/\/192\.168\.\d+\.\d+:8000/, 'http://127.0.0.1:8000');
    if (!url.split('?')[0].endsWith('/api/c/home')) return original({ ...args, url });
    return original({
      ...args, url,
      success(result) {
        const home = result.data && result.data.data;
        if (home && mode === 'subtitle') {
          home.categories = home.categories.map((row) => Number(row.top) === 1 ? { ...row, subtitle: '  门店入口简介  ' } : row);
        } else if (home && mode === 'single') {
          home.categories = home.categories.filter((row) => Number(row.top) === 2);
        } else if (home && mode === 'empty') {
          home.categories = [];
        }
        args.success(result);
      }
    });
  };
  const custom = mount('home');
  try {
    await custom.onShow();
    assert.equal(custom.data.categories[0].detail, '门店入口简介', '后台副标题覆盖应作为入口简介并去除首尾空白');
    assert.equal(custom.data.categories[1].detail, fallbackDetail, '未覆盖副标题的屏应回落分类描述');
    mode = 'single';
    await custom.onShow();
    assert.deepEqual(custom.data.categories.map(item => item.top), ['body'], '仅一屏时只保留上架板块');
    assert.equal(custom.data.carouselRunning, false, '仅一屏时不自动轮播');
    custom.onCategoryTouchStart();
    custom.onCategoryTouchEnd();
    assert.equal(custom.data.carouselRunning, false, '仅一屏时手势不启动轮播');
    mode = 'empty';
    await custom.onShow();
    assert.equal(custom.data.categories.length, 0);
    assert.equal(custom.data.error, '');
    assert.equal(custom.data.carouselRunning, false, '无上架分类时不轮播');
  } finally {
    wx.request = original;
    custom.onUnload();
  }
  console.log('通过  首页合并轮播：单卡两屏、3 秒循环与滑动、拖动暂停/松手与回页重置、仅当前屏视频与透明层、单屏空态与副标题回落、豆沙粉底色与快捷栏柔和底色');
}

async function test() {
  await testLanDev();
  await testAgreements();
  const login = mount('login');
  const initialRoute = route;
  login.selectRole(tap({ role: 'staff' }));
  // 角色切换后，视图上一帧的顾客按钮仍可能派发点击。
  await login.signInWechat();
  await login.submitPhone();
  assert.equal(route, initialRoute);
  assert.equal(login.data.error, '');
  login.selectRole(tap({ role: 'customer' }));
  await login.signInStaff();
  assert.equal(route, initialRoute);
  agree(login);
  await login.signInWechat();
  assert.equal(login.data.error, '');
  assert.equal(route, '/pages/home/index');
  await testScanProcessing();
  route = '/pages/home/index';
  const home = mount('home');
  await home.onShow();
  assert.ok(title && home.data.home.headline && !home.data.error);
  assert.deepEqual(home.data.categories.map(item => item.top), ['face', 'body']);
  assert.equal(home.data.storeIndex, 0);
  assert.ok(home.data.store && home.data.store.name);
  assert.ok(!home.data.storeAddress.includes('null') && !home.data.storePhone.includes('null')
    && !home.data.storeHours.includes('null'), '门店信息列不应出现 null');
  assert.ok(home.data.storeAddress.includes('建设路'), '门店地址应独立成行');
  assert.ok(home.data.storePhone.includes('0826-'), '联系电话应独立成行');
  assert.ok(home.data.storeHours.includes('09:30'), '营业时间应独立成行');
  assert.ok(home.data.home.video.endsWith('/assets/video/promo.mp4'), '真实首页应加载默认宣传视频');
  assert.ok(home.data.categories.every(item => typeof item.video === 'string'), '入口视频字段应为字符串');
  const faceCard = home.data.categories[0];
  home.setData({ categories: home.data.categories.map((item, i) => i === 0 ? Object.assign({}, item, { video: '/assets/video/promo.mp4' }) : item) });
  home.onCategoryVideoError({ currentTarget: { dataset: { id: faceCard.id } } });
  assert.equal(home.data.categoryVideoFailed[faceCard.id], true, '入口视频失败应标记回落图片');
  home.openCategory({ currentTarget: { dataset: { url: '/pages/category/index?top=' + faceCard.top } } });
  assert.equal(route, '/pages/category/index?top=' + faceCard.top, '点击入口视频应进入对应分类');
  console.log('通过  护理入口视频字段、失败回落与点击进入分类');
  assert.equal(home.data.features.length, 4, '真实首页应下发 4 个推荐位');
  assert.equal(home.data.team.length, 3, '真实首页应下发 3 位团队成员');
  assert.ok(home.data.features.every(item => item.image && item.price && Array.isArray(item.efficacy)), '推荐位字段应完整');
  assert.ok(home.data.team.every(item => item.name && item.roleName && item.intro && item.image), '团队字段应完整');
  home.openFeature({ currentTarget: { dataset: { index: 0 } } });
  assert.ok(home.data.featureSheet && home.data.featureSheet.projectId, '点击推荐卡应弹出产品简报');
  home.goFeatureConfig();
  assert.equal(route, '/pages/config/index?id=' + home.data.features[0].projectId + '&fresh=1', '去选配应直达项目选配');
  assert.equal(home.data.featureSheet, null, '跳转后应收起简报');
  home.setData({ featureSheet: Object.assign({}, home.data.features[0], { projectId: 0 }) });
  const routeBeforeDisabled = route;
  home.goFeatureConfig();
  assert.equal(route, routeBeforeDisabled, '无关联项目时去选配应不可用');
  home.closeFeatureSheet();
  assert.equal(home.data.featureSheet, null, '点击遮罩应收起简报');
  console.log('通过  首页推荐位与门店团队下发、产品简报与去选配直达');
  stubPageHeight = 1400;
  home.measurePage();
  assert.equal(home.data.scrollHint, true, '内容超屏未滚到底应显示下滑提示');
  home.onPageScroll({ scrollTop: 800 });
  assert.equal(home.data.scrollHint, false, '滚到底应隐藏下滑提示');
  home.onPageScroll({ scrollTop: 300 });
  assert.equal(home.data.scrollHint, true, '回滚应复现下滑提示');
  home.scrollDown();
  assert.deepEqual(pageScrolls.at(-1), { scrollTop: 840, duration: 300 }, '点按应平滑下滚约一屏');
  const refreshing = home.onPullDownRefresh();
  assert.equal(home.data.scrollHint, false, '加载期间应隐藏下滑提示');
  await refreshing;
  assert.equal(home.data.scrollHint, true, '加载完成超屏应恢复下滑提示');
  console.log('通过  下滑提示超屏显示、到底隐藏、回滚复现、点按滚一屏与加载期隐藏');
  await testLanHome();
  await testHomeCarousel();
  const mine = mount('mine');
  await mine.onShow();
  assert.equal(mine.data.error, '');
  assert.equal(mine.data.preview, false);
  assert.equal(mine.data.overview.points, 246);
  assert.equal(mine.data.member.displayId, actualProfile.member.member_no);
  assert.equal(mine.data.member.storedCard.balance, '0.00');
  assert.ok(!('wx_openid' in actualProfile.member) && !('phone' in actualProfile.member));
  console.log('通过  登录重试、PHP 路由、P01 首页、P13 真实 HTTP 读取临时会员积分');
  const anonymous = await fetch('http://127.0.0.1:8000/api/c/member/profile', {
    method: 'POST', headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ display_id: 'anonymous', request_id: 'anonymous' })
  });
  assert.equal(anonymous.status, 401);
  const originalNo = actualProfile.member.member_no;
  const editor = mount('profile-edit');
  await editor.loaded;
  assert.equal(editor.data.displayId, originalNo);
  const alias = '顾客_' + randomBytes(5).toString('hex');
  editor.changeId({ detail: { value: alias } });
  editor.chooseAvatar({ detail: { avatarUrl: 'wxfile://tmp/avatar.png' } });
  wx.getFileSystemManager = () => ({
    readFile({ success }) {
      success({ data: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' });
    }
  });
  await editor.save();
  assert.equal(editor.data.error, '');
  assert.equal(route, '/pages/mine/index');
  await mine.onShow();
  assert.equal(mine.data.member.displayId, alias);
  assert.match(mine.data.member.avatar, /^data:image\/jpeg;base64,\/9j\//);
  const savedPhoto = mine.data.member.avatar;
  const editId = mount('profile-edit');
  await editId.loaded;
  editId.changeId({ detail: { value: alias + '2' } });
  const switchTab = wx.switchTab;
  wx.switchTab = ({ fail }) => fail();
  try { await editId.save(); } finally { wx.switchTab = switchTab; }
  assert.equal(editId.data.saving, false);
  assert.match(editId.data.error, /资料已保存/);
  await editId.save();
  assert.equal(route, '/pages/mine/index');
  await mine.onPullDownRefresh();
  assert.equal(mine.data.member.avatar, savedPhoto);
  assert.equal(mine.data.member.displayId, alias + '2');
  const editPhoto = mount('profile-edit');
  await editPhoto.loaded;
  const photo = require('node:fs').readFileSync(path.join(__dirname, '../../小程序前端/assets/photos/banner.jpg'));
  wx.getFileSystemManager = () => ({ readFile({ success }) { success({ data: photo.toString('base64') }); } });
  editPhoto.chooseAvatar({ detail: { avatarUrl: 'wxfile://tmp/avatar.jpg' } });
  await editPhoto.save();
  assert.equal(editPhoto.data.error, '');
  await mine.onShow();
  assert.equal(mine.data.member.displayId, alias + '2');
  assert.notEqual(mine.data.member.avatar, savedPhoto);
  assert.ok(mine.data.member.avatar.startsWith('data:image/jpeg;base64,'));
  assert.equal(actualProfile.member.member_no, originalNo);
  assert.equal(mine.data.overview.points, 246);
  console.log('通过  未登录拒绝写入、顾客 ID 和头像通过 HTTP 同时及分别保存、返回刷新与积分保留');
  const birthdayEditor = mount('profile-edit');
  await birthdayEditor.loaded;
  assert.equal(birthdayEditor.data.birthday, '');
  assert.equal(birthdayEditor.data.phoneBound, false);
  birthdayEditor.changeBirthday({ detail: { value: birthdayEditor.data.today } });
  await birthdayEditor.save();
  assert.equal(birthdayEditor.data.error, '');
  await mine.onShow();
  assert.equal(actualProfile.member.birthday, birthdayEditor.data.today);
  assert.equal(mine.data.birthdayBanner.amountText, '80');
  assert.equal(mine.data.birthdayBanner.expireText, birthdayEditor.data.today);
  assert.ok(mine.data.birthdayBanner.noticeId, '生日提示应关联未读发放消息');
  assert.equal(mine.data.links.find(link => link.id === 'coupons').detail, '1 张可用');
  assert.equal(mine.data.links.find(link => link.id === 'messages').detail, '1 条未读');
  await mine.openBirthdayCoupons();
  assert.equal(route, '/pages/coupons/index');
  assert.equal(mine.data.birthdayBanner, null, '点击查看优惠券后提示条立即隐藏');
  const couponsPage = mount('coupons');
  await couponsPage.onShow();
  assert.equal(couponsPage.data.shown.length, 1);
  assert.equal(couponsPage.data.shown[0].amount, '80.00');
  assert.equal(couponsPage.data.shown[0].statusText, '可用');
  assert.equal(couponsPage.data.shown[0].expireText, birthdayEditor.data.today);
  assert.equal(couponsPage.data.birthdayBanner, null, '已查看后优惠券页不再重复提示');
  assert.equal(couponsPage.claim, undefined, '顾客端不应再有自助领取入口');
  couponsPage.onUnload();
  await mine.onShow();
  assert.equal(mine.data.birthdayBanner, null, '返回我的后生日提示条消失');
  assert.equal(mine.data.links.find(link => link.id === 'coupons').detail, '1 张可用');
  assert.equal(mine.data.links.find(link => link.id === 'messages').detail, '0 条未读');
  console.log('通过  生日保存回显、窗口内系统自动发放入卡包、点击查看优惠券标记已读并隐藏提示');
  const liveMessages = mount('messages');
  await liveMessages.onShow();
  assert.equal(liveMessages.data.items.length, 1);
  assert.equal(liveMessages.data.items[0].title, '生日优惠券已发放');
  assert.equal(liveMessages.data.items[0].read, true, '点击查看优惠券应标记生日发放消息已读');
  await liveMessages.open({ currentTarget: { dataset: { id: liveMessages.data.items[0].id } } });
  await mine.onShow();
  assert.equal(mine.data.links.find(link => link.id === 'messages').detail, '0 条未读');
  console.log('通过  live 消息中心生日发放消息与已读清零');
  await testCatalog();
  // S 轮真实轨：首页快捷入口、会员权益四档自助购买入卡包、到店预约提交/重复拦截/取消。
  const { getSettings: liveSettings } = require('../../小程序前端/services/catalog-settings');
  const quickHome = mount('home');
  await quickHome.onShow();
  assert.equal(quickHome.data.quickMall, liveSettings().pointMallEnabled);
  quickHome.openQuick({ currentTarget: { dataset: { url: '/pages/member-benefit/index' } } });
  assert.equal(route, '/pages/member-benefit/index');
  const benefit = mount('member-benefit');
  await benefit.onShow();
  assert.equal(benefit.data.error, '');
  assert.deepEqual(benefit.data.groups.map(g => g.name), ['面部护理', '身体护理']);
  assert.ok(benefit.data.groups.every(g => g.items.length === 2), '每类应含 5/10 两档');
  const benefitDoc = mount('agreement', { type: 'user' });
  await benefitDoc.loadBenefit();
  const agreementText = benefitDoc.data.sections.find(s => s.title === '会员权益').content;
  assert.ok(benefit.data.benefitText.length > 0 && benefit.data.benefitText === agreementText, '权益页与协议页应同源读取可配置会员规则正文');
  benefitDoc.onUnload();
  const offer = benefit.data.groups[0].items[0];
  benefit.openSheet({ currentTarget: { dataset: { top: offer.top, times: offer.times } } });
  assert.equal(benefit.data.sheet.times, offer.times);
  benefit.confirmBuy();
  assert.equal(benefit.data.paySheet, true, '确认购买应先弹出线上支付方式半屏');
  assert.deepEqual(benefit.data.payOptions.map(o => o.id), ['wechat', 'stored']);
  assert.ok(benefit.data.payOptions[0].description.includes('模拟收款'), '模拟开启时微信支付应提示模拟收款');
  benefit.closePay();
  assert.equal(benefit.data.paySheet, false);
  assert.ok(benefit.data.sheet, '关闭支付方式半屏后购买确认仍保留');
  benefit.confirmBuy();
  await benefit.choosePay({ currentTarget: { dataset: { id: 'wechat' } } });
  assert.equal(benefit.data.paySheet, false);
  assert.ok(benefit.data.bought && benefit.data.bought.card_no, '自助购买应返回卡号');
  assert.equal(benefit.data.bought.times, offer.times);
  assert.equal(benefit.data.bought.pay_type, 1);
  const firstBuy = benefit.data.bought;
  assert.equal(benefit.data.sheet, null);
  let dupToast;
  const realToast = wx.showToast;
  wx.showToast = opts => { dupToast = opts.title; };
  benefit.openSheet({ currentTarget: { dataset: { top: offer.top, times: offer.times } } });
  benefit.confirmBuy();
  await benefit.choosePay({ currentTarget: { dataset: { id: 'wechat' } } });
  assert.equal(dupToast, '卡包已有此类卡', '同类有效卡重复购买应被拦截');
  dupToast = '';
  benefit.openSheet({ currentTarget: { dataset: { top: offer.top, times: offer.times === 5 ? 10 : 5 } } });
  benefit.confirmBuy();
  await benefit.choosePay({ currentTarget: { dataset: { id: 'wechat' } } });
  wx.showToast = realToast;
  assert.equal(dupToast, '卡包已有此类卡', '同类别不同次数档位也应被拦截');
  const boughtCards = mount('cards');
  await boughtCards.onShow();
  const purchased = boughtCards.data.cards.find(c => String(c.id) === String(firstBuy.card_id));
  assert.ok(purchased, '购买的次卡应进入卡包');
  assert.equal(purchased.top_name, '面部护理');
  assert.equal(purchased.scope, '全门店通用');
  assert.equal(Number(purchased.remain_times), offer.times);
  const cardTypes = boughtCards.data.cards.map(c => Number(c.card_type));
  const storedAt = cardTypes.indexOf(1);
  const timesAt = cardTypes.map((t, i) => t === 2 ? i : -1).filter(i => i >= 0);
  assert.ok(storedAt === -1 || timesAt.every(i => i > storedAt), '储值卡应排在卡包最上方');
  const timesIds = timesAt.map(i => Number(boughtCards.data.cards[i].id));
  assert.deepEqual(timesIds, [...timesIds].sort((a, b) => a - b), '次卡应按开卡顺序逐张下排');
  assert.equal(purchased.canUse, true, '有效有余量次卡应显示去使用');
  await boughtCards.openUse({ currentTarget: { dataset: { cardid: purchased.id } } });
  assert.ok(boughtCards.data.useSheet && boughtCards.data.useSheet.code.startsWith('KU-'), '去使用应生成 KU- 扣次凭证');
  assert.ok(boughtCards.data.useRows.length > 0 && boughtCards.data.useRows[0].modules.length > 0, '扣次二维码应渲染为点阵');
  assert.equal(boughtCards.data.useExpired, false);
  assert.ok(boughtCards.data.useLeft > 290 && boughtCards.data.useLeft <= 300, '凭证有效期应为 5 分钟');
  const firstUseCode = boughtCards.data.useSheet.code;
  await boughtCards.refreshUse();
  assert.notEqual(boughtCards.data.useSheet.code, firstUseCode, '刷新凭证应替换旧码');
  boughtCards.closeUse();
  assert.equal(boughtCards.data.useSheet, null, '关闭后应收起扣次弹层');
  boughtCards.onUnload();
  const visit = mount('visit-appointment');
  await visit.onShow();
  assert.equal(visit.data.error, '');
  assert.ok(visit.data.stores.length, '应加载可预约门店');
  assert.equal(visit.data.appointment, null);
  visit.chooseSlot({ currentTarget: { dataset: { id: 3 } } });
  visit.setNote({ detail: { value: '测试到店' } });
  await visit.submit();
  assert.ok(visit.data.appointment, '提交后应显示当前预约');
  assert.equal(visit.data.appointment.time_slot, 3);
  assert.equal(visit.data.appointment.note, '测试到店');
  const firstVisitId = visit.data.appointment.id;
  await visit.submit();
  assert.equal(visit.data.appointment.id, firstVisitId, '已有有效预约时重复提交应被拒绝');
  let cancelDone;
  wx.showModal = ({ success }) => { cancelDone = success({ confirm: true }); };
  visit.cancel();
  await cancelDone;
  delete wx.showModal;
  assert.equal(visit.data.appointment, null, '取消后应回到空态');
  visit.onUnload();
  benefit.onUnload();
  console.log('通过  首页快捷入口、权益页四档套餐自助购买入卡包、类别级限购、卡包储值卡置顶、去使用扣次凭证与刷新、到店预约提交/重复拦截/取消');
  fixture.stdin.end();
  assert.equal((await exit)[0], 0);
  await mine.onPullDownRefresh();
  assert.equal(route, '/pages/login/index');
  assert.ok(![...storage.keys()].some(key => key.startsWith('tangkuai-customer-token-')));
  console.log('通过  会话失效回登录页并清理本地状态');
  const preview = mount('login');
  agree(preview);
  await enterDemo('customer');
  assert.equal(route, '/pages/home/index');
  const demo = mount('mine');
  await demo.onShow();
  assert.equal(demo.data.preview, true);
  assert.equal(demo.data.birthdayBanner.amountText, '80');
  const demoCoupons = mount('coupons');
  await demoCoupons.onShow();
  assert.equal(demoCoupons.data.shown.length, 1);
  assert.equal(demoCoupons.data.shown[0].amount, '80.00');
  assert.equal(demoCoupons.data.birthdayBanner.expireText, demoCoupons.data.shown[0].expireText);
  demoCoupons.onUnload();
  await demo.onShow();
  assert.equal(demo.data.links.find(link => link.id === 'coupons').detail, '1 张可用');
  const demoEditor = mount('profile-edit');
  await demoEditor.loaded;
  assert.equal(demoEditor.data.birthday, demoEditor.data.today);
  assert.equal(demoEditor.data.phoneBound, true);
  demoEditor.onUnload();
  console.log('通过  演示轨生日默认今天、系统自动发放与我的可用张数、编辑页生日回显');
  const previewConfig = mount('config', { id: 'face-basic' });
  previewConfig.selectProduct(tap({ id: 'herbal', step: 1 }));
  assert.equal(previewConfig.data.step.no, 1);
  assert.equal(previewConfig.data.total, '5');
  previewConfig.nextStep(tap({ step: 1 }));
  assert.equal(previewConfig.data.step.no, 2);
  const autoConfig = mount('config', { id: 'face-basic', scanId: 'sample-3', fresh: '1' });
  assert.equal(autoConfig.data.step.no, 1);
  assert.equal(autoConfig.data.items.length, 0);
  assert.ok(autoConfig.data.products.some(item => item.recommended));
  assert.equal(autoConfig.data.candidateId, autoConfig.data.products[0].id);
  for (let i = 1; i <= 7; i++) autoConfig.nextStep(tap({ step: i }));
  assert.equal(route, '/pages/order-confirm/index?id=face-basic');
  const autoSummary = mount('order-confirm', { id: 'face-basic' });
  await autoSummary.onShow();
  assert.equal(autoSummary.data.ready, true);
  assert.equal(autoSummary.data.items.length, 7);
  assert.equal(autoSummary.data.usingCoupon, false);
  assert.equal(autoSummary.data.total, '233');
  autoSummary.openCouponSheet();
  assert.equal(autoSummary.data.couponSheet, true);
  autoSummary.chooseCoupon(tap({ id: autoSummary.data.usableCoupons[0].id }));
  assert.equal(autoSummary.data.usingCoupon, true);
  assert.equal(autoSummary.data.couponDeduct, '80.00');
  assert.equal(autoSummary.data.total, '153');
  autoSummary.chooseCoupon(tap({ id: 'none' }));
  assert.equal(autoSummary.data.usingCoupon, false);
  assert.equal(autoSummary.data.total, '233');
  console.log('通过  演示面诊入口清草稿落第一步带 AI 推荐、逐步进汇总、券默认不选与半屏选券取消');
  demo.switchRole();
  const staff = mount('login');
  staff.selectRole({ currentTarget: { dataset: { role: 'staff' } } });
  agree(staff);
  await enterDemo('staff');
  assert.equal(route, '/pages/staff-workbench/index');
  const desk = mount('staff-workbench');
  await desk.onShow();
  assert.equal(desk.data.dashboard.store.newMembers, 3);
  const staffStore = require('../../小程序前端/services/staff-store');
  const localData = require('../../小程序前端/services/local-data');
  const demoPending = staffStore.getFollowups().filter(row => !row.result);
  assert.equal(desk.data.pending, demoPending.length);
  assert.equal(desk.data.followups, undefined, '工作台首页不应再渲染跟进明细');
  assert.equal(desk.data.dashboard.amount, staffStore.getDashboard('today').verified, '演示工作台营业额应为核销口径');
  assert.ok(demoPending.some(row => row.type === 'birthday'), '演示生日 30 天窗口应生成跟进');
  assert.ok(demoPending.some(row => row.type === 'card'), '演示次卡阈值应生成跟进');
  wx.showActionSheet = ({ itemList, success }) => {
    assert.deepEqual(itemList, ['数据看板', '配置中心', '切换登录角色']);
    success({ tapIndex: 1 });
  };
  desk.openMine();
  assert.equal(route, '/pages/staff-settings/index');
  const settings = mount('staff-settings');
  await settings.onShow();
  assert.equal(settings.data.sections.length, 8);
  const profile = mount('staff-member', { id: 'liwan' });
  await profile.onShow();
  assert.equal(profile.data.profile.sessions, 6);
  const verify = mount('staff-verify', { member: 'liwan' });
  await verify.onShow();
  assert.equal(verify.data.total, 0);
  const cardRow = demoPending.find(row => row.type === 'card');
  const follow = mount('staff-followup', { entry: cardRow.id });
  await follow.onShow();
  assert.equal(follow.data.items[0].id, cardRow.id);
  follow.changeFilter(tap({ id: 'birthday' }));
  assert.equal(follow.data.items.length, demoPending.filter(row => row.type === 'birthday').length);
  follow.changeFilter(tap({ id: 'birthday' }));
  await follow.notify({ currentTarget: { dataset: { id: cardRow.id } } });
  assert.ok(staffStore.getFollowups().find(row => row.id === cardRow.id).notifiedToday);
  const sentCount = localData.read().messages.length;
  await follow.notify({ currentTarget: { dataset: { id: cardRow.id } } });
  assert.equal(localData.read().messages.length, sentCount, '演示同待跟进同日应限发一次');
  wx.showModal = ({ success }) => success({ confirm: true, content: '已约周五到店' });
  await follow.log({ currentTarget: { dataset: { id: cardRow.id, action: 'contacted' } } });
  delete wx.showModal;
  assert.equal(staffStore.getFollowups().find(row => row.id === cardRow.id).result.action, 'contacted');
  const birthdayRow = demoPending.find(row => row.type === 'birthday');
  const beforeBirthday = localData.read().messages.length;
  localData.write({ ...localData.read(), coupons: [] });
  await follow.notify({ currentTarget: { dataset: { id: birthdayRow.id } } });
  assert.equal(follow.data.sheet, undefined, '生日提醒不再弹面额半屏');
  assert.ok(follow.data.items.some(row => row.id === birthdayRow.id && row.notifiedToday));
  assert.ok(localData.read().coupons.some(c => c.amount === 80 && c.status === 1), '演示窗口内应按全局面额自动发放');
  assert.equal(localData.read().messages.length, beforeBirthday + 2, '自动发放与提醒各写一条消息');
  assert.ok(localData.read().messages[0].body.includes('80元生日券已在卡包')
    && localData.read().messages[0].body.includes('24:00（生日当天结束）')
    && localData.read().messages[0].body.includes('无门槛抵减订单应付金额'), '演示提醒消息应含面额、核算过期日与使用说明');
  await follow.notify({ currentTarget: { dataset: { id: birthdayRow.id } } });
  assert.equal(localData.read().messages.length, beforeBirthday + 2, '演示生日同日限发一次');
  console.log('通过  演示工作台计数入口/跟进页记一笔与提醒并列、生日自动发放与提醒含过期日、同日限发');
  const dash = mount('staff-dashboard');
  await dash.onShow();
  assert.ok(!JSON.stringify(dash.data.dashboard.graph).includes('NaN'));
  desk.switchRole();
  const backLogin = mount('login');
  agree(backLogin);
  await enterDemo('customer');
  const demoInbox = mount('mine');
  await demoInbox.onShow();
  assert.equal(demoInbox.data.message.title, '生日祝福');
  assert.equal(demoInbox.data.links.find(link => link.id === 'messages').detail, '3 条未读');
  assert.equal(demoInbox.data.birthdayBanner.amountText, '80', '窗口内我的页应显示自动发放提示');
  const messagesPage = mount('messages');
  await messagesPage.onShow();
  assert.equal(messagesPage.data.items.length, 3);
  assert.equal(messagesPage.data.items[0].read, false);
  await messagesPage.open({ currentTarget: { dataset: { id: messagesPage.data.items[0].id } } });
  assert.equal(messagesPage.data.items[0].read, true);
  await demoInbox.onShow();
  assert.equal(demoInbox.data.message.title, '生日优惠券已发放');
  assert.equal(demoInbox.data.links.find(link => link.id === 'messages').detail, '2 条未读');
  for (const row of messagesPage.data.items.filter(item => !item.read)) {
    await messagesPage.open({ currentTarget: { dataset: { id: row.id } } });
  }
  await demoInbox.onShow();
  assert.equal(demoInbox.data.message, null);
  assert.equal(demoInbox.data.links.find(link => link.id === 'messages').detail, '0 条未读');
  assert.equal(demoInbox.data.birthdayBanner, null, '演示轨读完生日发放消息后提示条消失');
  const demoBirthdayState = require('../../小程序前端/services/coupons').birthdayState();
  const beforeReserve = localData.read();
  const reserveNotice = { id: 'm-birthday-click', memberId: 'liwan', type: 'birthday', title: '生日优惠券已发放',
    body: '您的生日优惠券已发放：80 元，有效期至 ' + demoBirthdayState.coupon.expireText + '（生日当天）24:00，无门槛抵减订单应付金额、不找零。',
    time: Date.now(), read: false };
  localData.write({ ...beforeReserve, messages: [reserveNotice, ...beforeReserve.messages] });
  await demoInbox.onShow();
  assert.equal(demoInbox.data.birthdayBanner.amountText, '80');
  assert.equal(demoInbox.data.birthdayBanner.noticeId, reserveNotice.id);
  await demoInbox.openBirthdayCoupons();
  assert.equal(route, '/pages/coupons/index');
  assert.equal(demoInbox.data.birthdayBanner, null);
  assert.equal(localData.read().messages.find(item => item.id === reserveNotice.id).read, true, '演示轨点击查看优惠券应标记生日发放消息已读');
  const afterClickCoupons = mount('coupons');
  await afterClickCoupons.onShow();
  assert.equal(afterClickCoupons.data.birthdayBanner, null, '演示轨点击后优惠券页不再重复提示');
  afterClickCoupons.onUnload();
  await demoInbox.onShow();
  assert.equal(demoInbox.data.birthdayBanner, null, '演示轨返回我的后生日提示条消失');
  assert.equal(demoInbox.data.message, null);
  const demoHome = mount('home');
  await demoHome.onShow();
  assert.equal(demoHome.data.message, null, '已读后首页提醒条应隐藏');
  assert.ok(demoHome.data.home.video.endsWith('/assets/video/promo.mp4'), '演示首页应引用同一宣传视频');
  assert.equal(demoHome.data.videoFailed, false);
  const fullScreenBefore = videoFullScreen.length;
  demoHome.openPromo();
  assert.deepEqual(videoFullScreen.at(-1), { id: 'promoVideo', direction: 90 }, '点击横幅应横屏全屏');
  demoHome.onFullscreen({ detail: { fullScreen: true } });
  assert.equal(demoHome.data.fullscreen, true, '全屏期间应隐藏覆盖文字');
  demoHome.openPromo();
  assert.equal(videoFullScreen.length, fullScreenBefore + 1, '全屏中不应重复请求全屏');
  demoHome.onFullscreen({ detail: { fullScreen: false } });
  assert.equal(demoHome.data.fullscreen, false, '退出全屏应恢复覆盖文字');
  demoHome.onVideoError();
  assert.equal(demoHome.data.videoFailed, true, '视频失败应回落图片');
  demoHome.openPromo();
  assert.equal(videoFullScreen.length, fullScreenBefore + 1, '回落图片后点击不应请求全屏');
  assert.equal(demoHome.data.features.length, 4, '演示首页应含 4 个推荐位');
  assert.equal(demoHome.data.team.length, 4, '演示首页应含 4 位团队成员');
  assert.ok(demoHome.data.features.every(item => item.projectId && item.image.startsWith('/assets/photos/')), '演示推荐位应关联项目并使用包内图片');
  demoHome.openFeature({ currentTarget: { dataset: { index: 3 } } });
  assert.equal(demoHome.data.featureSheet.projectId, 'body-care', '演示简报应关联身体特色调理');
  demoHome.goFeatureConfig();
  assert.equal(route, '/pages/config/index?id=body-care&fresh=1', '演示去选配应直达项目选配');
  console.log('通过  演示首页推荐位与门店团队、简报去选配直达');
  stubPageHeight = 1500;
  demoHome.measurePage();
  assert.equal(demoHome.data.scrollHint, true, '演示首页超屏应显示下滑提示');
  demoHome.onPageScroll({ scrollTop: 900 });
  assert.equal(demoHome.data.scrollHint, false, '演示滚到底应隐藏下滑提示');
  console.log('通过  演示首页下滑提示超屏显示与到底隐藏');
  console.log('通过  首页宣传视频循环、横屏全屏隐藏文字、失败回落与门店信息竖列无 null');
  console.log('通过  演示顾客消息中心未读角标、提醒条与逐条已读');
  const memberSvc = require('../../小程序前端/services/member');
  const demoRefundOrder = memberSvc.submitDemoOrder({ requestId: 'refund_demo', projectName: '面部基础护理', projectId: 'face-basic',
    items: [{ stepNo: 1, stepName: '清洁', name: '氨基酸洁面', priceCents: 8000, duration: 10 }],
    payment: 'wechat', store: '岳池旗舰店', storeId: 'yuechi' });
  const receipt = mount('order-receipt', { no: demoRefundOrder.orderNo });
  await receipt.onShow();
  assert.equal(receipt.data.order.status, 'paid');
  wx.showActionSheet = ({ itemList, success }) => {
    assert.deepEqual(itemList, ['计划有变', '选错项目', '重复支付', '其他原因']);
    success({ tapIndex: 0 });
  };
  wx.showModal = ({ success }) => success({ confirm: true });
  await receipt.refund();
  delete wx.showActionSheet;
  delete wx.showModal;
  assert.equal(receipt.data.order.status, 'refunded');
  assert.equal(localData.read().messages[0].title, '退款成功');
  const refundInbox = mount('mine');
  await refundInbox.onShow();
  assert.equal(refundInbox.data.message.title, '退款成功');
  assert.equal(refundInbox.data.links.find(link => link.id === 'messages').detail, '1 条未读');
  const refundHome = mount('home');
  await refundHome.onShow();
  assert.equal(refundHome.data.message.title, '退款成功');
  await refundHome.openMessage();
  await refundHome.onShow();
  assert.equal(refundHome.data.message, null, '点查看消息后首页提醒条应隐藏');
  assert.equal(localData.read().messages[0].read, true);
  console.log('通过  演示订单详情自助退款选原因、原路退回与退款结果消息');
  const { controls, payload } = require('../../小程序前端/services/staff-config');
  const form = controls('points', { fields: {
    point_mall_enabled: ['开关','enum',['关','开']], points_per_yuan: ['比例','int',100000],
    brand_name: ['品牌','required',64] }, record: { point_mall_enabled: true, points_per_yuan: 100 } }, false);
  assert.equal(form[0].index, 1);
  assert.equal(form.length, 2);
  const changed = structuredClone(form);
  changed[0].value = '0';
  assert.deepEqual(payload(changed, form, false), { point_mall_enabled: '0' });
  console.log('通过  门店六屏、我的入口、跟进筛选及配置表单按需提交');
  console.log('通过  登录页无预览入口、登录角色切换与忽略切换前按钮的延迟点击');
  // S 轮演示轨（追加于末尾，避免影响既有消息计数断言）。
  const demoStoreSvc = require('../../小程序前端/services/staff-store');
  const demoData = require('../../小程序前端/services/local-data');
  const demoSettings = require('../../小程序前端/services/catalog-settings');
  const dVisit = mount('visit-appointment');
  await dVisit.onShow();
  assert.equal(dVisit.data.preview, true);
  assert.equal(dVisit.data.appointment, null);
  dVisit.chooseSlot({ currentTarget: { dataset: { id: 1 } } });
  dVisit.setNote({ detail: { value: '演示到店' } });
  await dVisit.submit();
  assert.ok(dVisit.data.appointment && dVisit.data.appointment.time_slot === 1);
  const dBenefit = mount('member-benefit');
  await dBenefit.onShow();
  assert.equal(dBenefit.data.preview, true);
  assert.deepEqual(dBenefit.data.groups.map(g => g.name), ['面部护理', '身体护理']);
  assert.equal(dBenefit.data.storedCard.balance, '3260.00', '演示权益页应带演示储值卡余额');
  const dOffer = dBenefit.data.groups[1].items[1];
  dBenefit.openSheet({ currentTarget: { dataset: { top: dOffer.top, times: dOffer.times } } });
  dBenefit.confirmBuy();
  assert.equal(dBenefit.data.paySheet, true, '演示购买同样弹出线上支付方式');
  assert.deepEqual(dBenefit.data.payOptions.map(o => o.id), ['wechat', 'stored']);
  assert.ok(dBenefit.data.payOptions[0].description.includes('模拟收款'));
  const dStateBefore = demoData.read();
  demoData.write({ ...dStateBefore, accounts: { ...dStateBefore.accounts, liwan: { ...(dStateBefore.accounts.liwan || {}), balance: 10000 } } });
  await dBenefit.onShow();
  assert.equal(dBenefit.data.storedCard.balance, '100.00');
  dBenefit.confirmBuy();
  dBenefit.choosePay(tap({ id: 'stored' }));
  assert.equal(dBenefit.data.comboSheet.cardAmount, '100.00', '储值卡余额不足应弹组合支付');
  assert.equal(dBenefit.data.comboSheet.wechatAmount, '800.00');
  assert.equal(dBenefit.data.paySub, 'stored');
  dBenefit.cancelCombo();
  assert.equal(dBenefit.data.comboSheet, null);
  assert.equal(dBenefit.data.paySheet, true, '重新选择应回到支付方式半屏');
  dBenefit.choosePay(tap({ id: 'stored' }));
  assert.ok(dBenefit.data.comboSheet, '组合支付半屏应再次弹出');
  await dBenefit.confirmCombo();
  assert.ok(dBenefit.data.bought && dBenefit.data.bought.times === 10 && dBenefit.data.bought.pay_type === 5
    && dBenefit.data.bought.simulated === true, '组合购买应按微信补差模拟成交');
  assert.equal(dBenefit.data.comboSheet, null);
  assert.equal(Number(demoData.read().accounts.liwan.balance), 0, '演示储值卡应扣光可用余额');
  assert.equal(dBenefit.data.storedCard.balance, '0.00', '购买后演示权益页余额应刷新');
  let dDup;
  const dRealToast = wx.showToast;
  wx.showToast = opts => { dDup = opts.title; };
  dBenefit.openSheet({ currentTarget: { dataset: { top: dOffer.top, times: dOffer.times } } });
  dBenefit.confirmBuy();
  await dBenefit.choosePay(tap({ id: 'wechat' }));
  assert.equal(dDup, '卡包已有此类卡');
  dDup = '';
  dBenefit.openSheet({ currentTarget: { dataset: { top: dOffer.top, times: 5 } } });
  dBenefit.confirmBuy();
  await dBenefit.choosePay(tap({ id: 'wechat' }));
  assert.equal(dDup, '卡包已有此类卡', '演示同类别跨档位也应拦截');
  dDup = '';
  wx.showToast = opts => { dDup = opts.title; };
  dBenefit.openSheet({ currentTarget: { dataset: { top: 1, times: 5 } } });
  dBenefit.confirmBuy();
  await dBenefit.choosePay(tap({ id: 'wechat' }));
  wx.showToast = dRealToast;
  assert.equal(dDup, '卡包已有此类卡', '演示既有面部次数卡有余量时也应拦截面部购买');
  const dCards = mount('cards');
  await dCards.onShow();
  assert.ok(dCards.data.demoCards.some(c => c.top_name === '身体护理' && Number(c.total_times) === 10), '演示卡包应含已购身体次卡');
  const dUseCard = dCards.data.demoCards.find(c => c.top_name === '身体护理' && Number(c.total_times) === 10);
  assert.equal(dUseCard.canUse, true, '演示有效次卡应显示去使用');
  await dCards.openUse({ currentTarget: { dataset: { cardid: dUseCard.id } } });
  assert.ok(dCards.data.useSheet.code.startsWith('KU-') && dCards.data.useRows.length > 0, '演示去使用应生成扣次码与二维码');
  const dUseCode = dCards.data.useSheet.code;
  const dRemainBefore = Number(dUseCard.remain_times);
  dCards.closeUse();
  dVisit.onUnload();
  dBenefit.onUnload();
  const sLogin = mount('login');
  sLogin.selectRole(tap({ role: 'staff' }));
  agree(sLogin);
  await enterDemo('staff');
  const sVerify = mount('staff-verify');
  await sVerify.onShow();
  assert.equal(sVerify.data.live, false);
  sVerify.setQuery({ detail: { value: dUseCode } });
  sVerify.search();
  assert.ok(sVerify.data.cardUse && sVerify.data.cardUse.times === 1 && sVerify.data.cardUse.top_name === '身体护理'
    && sVerify.data.cardUse.display_id === '138****6621', '演示门店扫扣次码应回扣次预览与顾客 ID');
  let dConfirm;
  wx.showModal = opts => { const pending = opts.success({ confirm: true }); if (opts.complete) opts.complete(); if (pending && typeof pending.then === 'function') dConfirm = pending; };
  sVerify.confirmCardUse();
  await dConfirm;
  delete wx.showModal;
  assert.equal(sVerify.data.cardUse, null, '扣次后应收起预览');
  assert.ok(sVerify.data.records.some(row => row.change === '扣次 1' && row.projectName === '身体护理' && row.name === '138****6621'), '演示门店当日核销列表应含扣次行与顾客 ID');
  const demoExtra = require('../../小程序前端/services/member-extra');
  assert.equal(Number(demoExtra.purchasedCards().find(c => c.id === dUseCard.id).remain_times), dRemainBefore - 1, '演示扣次后卡包余量应减 1');
  const dConsumption = require('../../小程序前端/services/member').listConsumption()[0];
  assert.equal(dConsumption.change, '扣次 1', '演示顾客最近消耗记录首行应为扣次 1');
  assert.equal(dConsumption.name, '身体护理', '演示消耗记录项目名应取次卡类别');
  assert.ok(dConsumption.store && dConsumption.staff && dConsumption.time, '演示消耗记录应含门店、人员与时间');
  sVerify.setQuery({ detail: { value: dUseCode } });
  sVerify.search();
  assert.equal(sVerify.data.cardUse, null, '已失效凭证不得再次扣次');
  assert.ok(sVerify.data.message.includes('失效'), '失效凭证应给出提示');
  assert.equal(dCards.data.sessionsCanUse, true, '演示既有次数卡也应显示去使用');
  const dSessionBefore = Number(require('../../小程序前端/services/member').getOverview().member.sessionCard.remaining);
  await dCards.openUse({ currentTarget: { dataset: { cardid: dCards.data.sessionUseId } } });
  assert.equal(dCards.data.useSheet.top_name, '面部护理', '演示既有次数卡类别应为面部护理');
  const dSessionCode = dCards.data.useSheet.code;
  dCards.closeUse();
  sVerify.setQuery({ detail: { value: dSessionCode } });
  sVerify.search();
  assert.ok(sVerify.data.cardUse && sVerify.data.cardUse.member_name && sVerify.data.cardUse.remain_times === dSessionBefore
    && sVerify.data.cardUse.display_id === '138****6621', '演示既有次数卡扣次预览应含会员、顾客 ID 与余量');
  let dSessionConfirm;
  wx.showModal = opts => { const pending = opts.success({ confirm: true }); if (opts.complete) opts.complete(); if (pending && typeof pending.then === 'function') dSessionConfirm = pending; };
  sVerify.confirmCardUse();
  await dSessionConfirm;
  delete wx.showModal;
  assert.equal(Number(demoData.read().accounts.liwan.sessions), dSessionBefore - 1, '演示既有次数卡扣次应减单钱包余量');
  assert.equal(Number(require('../../小程序前端/services/member').getOverview().member.sessionCard.remaining), dSessionBefore - 1,
    '演示卡包既有次数卡余量应同步');
  const dSessionConsumption = require('../../小程序前端/services/member').listConsumption()[0];
  assert.equal(dSessionConsumption.name, '面部护理', '演示既有次数卡消耗记录应取类别名');
  assert.equal(dSessionConsumption.change, '扣次 1', '演示既有次数卡消耗记录应为扣次 1');
  dCards.onUnload();
  const apptRow = demoStoreSvc.getFollowups().find(row => row.type === 'appointment' && !row.result);
  assert.ok(apptRow, '演示门店端应生成到店预约待跟进');
  const sFollow = mount('staff-followup');
  await sFollow.onShow();
  sFollow.changeFilter(tap({ id: 'appointment' }));
  assert.ok(sFollow.data.items.some(row => row.id === apptRow.id));
  const beforeAppt = demoData.read().messages.length;
  await sFollow.notify({ currentTarget: { dataset: { id: apptRow.id } } });
  assert.equal(demoData.read().messages.length, beforeAppt + 1);
  assert.equal(demoData.read().messages[0].type, 'visit');
  assert.ok(demoData.read().messages[0].body.includes('请按时到店'));
  const staffMapper = require('../../小程序前端/services/live-staff');
  assert.equal(staffMapper.asOrder({ id: 1, order_no: 'X', member_name: '测试', display_id: '138****1234', project_name: '面部', status: 1 }).customerId, '138****1234', '正式转换应优先使用接口顾客 ID');
  assert.equal(staffMapper.asOrder({ id: 2, order_no: 'Y', member_name: '仅姓名', project_name: '面部', status: 1 }).customerId, '仅姓名', '缺少顾客 ID 时应回落会员姓名');
  assert.equal(staffMapper.asReminder({ id: 3, member_name: '测试', display_id: '138****1234', type: 4, content: '到店预约', ref_date: '2026-12-17', status: 0 }).customerId, '138****1234', '待跟进转换应带顾客 ID');
  const wxmlOf = name => fs.readFileSync(path.join(__dirname, '../../小程序前端/pages/' + name + '/index.wxml'), 'utf8');
  assert.match(wxmlOf('staff-workbench'), /item\.customerId/, '工作台订单行应显示顾客 ID');
  assert.match(wxmlOf('staff-followup'), /item\.customerId/, '预约安排与待跟进行应显示顾客 ID');
  assert.match(wxmlOf('staff-verify'), /cardUse\.display_id/, '扣次预览应显示顾客 ID');
  assert.match(wxmlOf('staff-verify'), /order\.customerId/, '核销候选应显示顾客 ID');
  const demoOrders = demoStoreSvc.getOrders();
  const liwanOrder = demoOrders.find(order => order.memberName === '李婉');
  assert.ok(liwanOrder && liwanOrder.customerId === '138****6621', '演示订单应显示脱敏手机号顾客 ID 而非姓名');
  assert.ok(demoStoreSvc.getFollowups().some(row => row.customerId === '138****6621' && row.name === '李婉'), '演示待跟进应带顾客 ID 且保留会员姓名');
  const sAppointments = mount('staff-followup', { mode: 'appointments' });
  await sAppointments.onShow();
  assert.ok(sAppointments.data.appointments.some(order => order.customerId === '138****6621'), '演示预约安排应显示顾客 ID');
  const sDesk = mount('staff-workbench');
  await sDesk.onShow();
  assert.ok(sDesk.data.orders.length && sDesk.data.orders.every(order => order.customerId), '演示工作台订单应显示顾客 ID');
  const sMemberList = mount('staff-member');
  await sMemberList.onShow();
  assert.ok(sMemberList.data.members.length && sMemberList.data.members.every(member => member.displayId), '演示会员列表应显示顾客 ID');
  assert.equal(sMemberList.data.members.find(member => member.name === '李婉').displayId, '138****6621', '演示会员顾客 ID 应为脱敏手机号');
  const sSettings = mount('staff-settings');
  await sSettings.onShow();
  assert.ok(sSettings.data.additional.some(g => g.id === 'card-price') && sSettings.data.additional.some(g => g.id === 'benefit'));
  wx.showModal = ({ success }) => success({ confirm: true, content: '演示会员权益正文' });
  sSettings.openSection({ currentTarget: { dataset: { id: 'benefit' } } });
  delete wx.showModal;
  assert.equal(demoSettings.getSettings().member_benefit_text, '演示会员权益正文');
  wx.showActionSheet = ({ success }) => success({ tapIndex: 0 });
  wx.showModal = ({ success }) => success({ confirm: true, content: '680' });
  sSettings.openSection({ currentTarget: { dataset: { id: 'card-price' } } });
  delete wx.showActionSheet;
  delete wx.showModal;
  assert.equal(demoSettings.getSettings().card_price_face_5, 680);
  const cLogin = mount('login');
  cLogin.selectRole(tap({ role: 'customer' }));
  agree(cLogin);
  await enterDemo('customer');
  const dVisit2 = mount('visit-appointment');
  await dVisit2.onShow();
  assert.ok(dVisit2.data.appointment, '取消前应仍有有效预约');
  let dCancel;
  wx.showModal = ({ success }) => { dCancel = success({ confirm: true }); };
  dVisit2.cancel();
  await dCancel;
  delete wx.showModal;
  assert.equal(dVisit2.data.appointment, null);
  dVisit2.onUnload();
  const demoOrderSvc = require('../../小程序前端/services/member');
  const demoUnpaidOrder = demoOrderSvc.submitDemoOrder({ requestId: 'filter_demo_unpaid', projectName: '面部基础护理', projectId: 'face-basic',
    items: [{ stepNo: 1, stepName: '清洁', name: '氨基酸洁面', priceCents: 8000, duration: 10 }],
    payment: 'in-store', store: '岳池旗舰店', storeId: 'yuechi' });
  const demoPaidOrder = demoOrderSvc.submitDemoOrder({ requestId: 'filter_demo_paid', projectName: '面部基础护理', projectId: 'face-basic',
    items: [{ stepNo: 1, stepName: '清洁', name: '氨基酸洁面', priceCents: 8000, duration: 10 }],
    payment: 'wechat', store: '岳池旗舰店', storeId: 'yuechi' });
  const demoOrdersPage = mount('mine');
  await demoOrdersPage.onShow();
  assert.deepEqual(demoOrdersPage.data.todos, [
    { id: 'pending_payment', name: '待支付', count: 1, url: '/pages/orders/index?todo=pending_payment' },
    { id: 'pending_verification', name: '待核销', count: 1, url: '/pages/orders/index?todo=pending_verification' }
  ]);
  const demoUnpaidPage = mount('orders', { todo: 'pending_payment' });
  await demoUnpaidPage.onShow();
  assert.equal(title, '待支付订单');
  assert.deepEqual(demoUnpaidPage.data.orders.map(item => item.orderNo), [demoUnpaidOrder.orderNo]);
  assert.equal(demoUnpaidPage.data.orders[0].status, 'in-store');
  demoUnpaidPage.onUnload();
  const demoVerifyPage = mount('orders', { todo: 'pending_verification' });
  await demoVerifyPage.onShow();
  assert.equal(title, '待核销订单');
  assert.deepEqual(demoVerifyPage.data.orders.map(item => item.orderNo), [demoPaidOrder.orderNo]);
  assert.equal(demoVerifyPage.data.orders[0].status, 'paid');
  demoVerifyPage.onUnload();
  const demoAllOrdersPage = mount('orders');
  await demoAllOrdersPage.onShow();
  assert.equal(title, '我的订单');
  assert.equal(demoAllOrdersPage.data.orders.length, 3);
  demoAllOrdersPage.onUnload();
  console.log('通过  演示轨待支付与待核销两行可点筛选对应订单、返回全部订单与空态标题');
}
test().catch(error => {
  console.error(error.message, error.stack.split('\n').find(line => line.includes('miniapp.js:')));
  process.exitCode = 1;
}).finally(() => fixture?.stdin.end());
