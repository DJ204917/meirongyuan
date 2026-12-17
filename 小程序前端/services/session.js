const routes = {
  customer: '/pages/home/index',
  staff: '/pages/staff-workbench/index'
};
let currentRole = '';
const { isLocalPreview, request, staffRequest, upload } = require('./api');
const TOKEN_STORAGE_KEY = 'tangkuai-customer-token-v1-' + (isLocalPreview() ? 'local' : 'online');
let customerToken = readToken();
let staffToken = '';
let staffStore = 0;
let customerStore = 0;
let preview = false;

function readToken() {
  try {
    const value = wx.getStorageSync(TOKEN_STORAGE_KEY);
    return typeof value === 'string' && /^[a-f0-9]{64}$/.test(value) ? value : '';
  } catch {
    return '';
  }
}

function openRoleHome(role, callbacks = {}) {
  const options = { url: routes[role], ...callbacks };
  if (role === 'customer') {
    // 顾客首页是原生 tabBar 页面，由标签页路由接管。
    wx.switchTab(options);
  } else {
    wx.reLaunch(options);
  }
}

function enterRole(role, token = '', previewMode = false) {
  if (!Object.prototype.hasOwnProperty.call(routes, role) || (previewMode && !isLocalPreview()) ||
      (!previewMode && !/^[a-f0-9]{64}$/.test(token))) {
    return Promise.reject(new Error('当前无法进入该角色'));
  }
  currentRole = role;
  customerToken = role === 'customer' ? token : '';
  staffToken = role === 'staff' ? token : '';
  staffStore = 0;
  customerStore = 0;
  preview = previewMode;
  try {
    if (role === 'customer' && token && !previewMode) wx.setStorageSync(TOKEN_STORAGE_KEY, token);
    else wx.removeStorageSync(TOKEN_STORAGE_KEY);
  } catch {
    // 当前页面仍可登录，页面重新打开时再进行一次微信登录。
  }
  return new Promise((resolve, reject) => {
    openRoleHome(role, {
      success: resolve,
      fail() {
        clearRole();
        reject(new Error('暂时无法打开页面，请重试'));
      }
    });
  });
}

function clearRole() {
  currentRole = '';
  customerToken = '';
  staffToken = '';
  staffStore = 0;
  customerStore = 0;
  preview = false;
  try {
    wx.removeStorageSync(TOKEN_STORAGE_KEY);
  } catch {
    // 后端 token 仍然会在 7 天后到期。
  }
}

function chooseRole() {
  const token = staffToken;
  clearRole();
  if (token) staffRequest('/logout', { token, method: 'POST', data: { request_id: loginRequestId() } }).catch(() => {});
  wx.reLaunch({ url: '/pages/login/index' });
}

async function signInStaff(username, password) {
  const result = await staffRequest('/login', { method: 'POST', data: { username, password, request_id: loginRequestId() } });
  if (!/^[a-f0-9]{64}$/.test(result.token || '')) throw new Error('暂时无法建立门店会话，请重试');
  const session = await staffRequest('/session', { token: result.token });
  if (!session.stores?.some(store => Number(store.status) === 1)) {
    await staffRequest('/logout', { token: result.token, method: 'POST', data: { request_id: loginRequestId() } }).catch(() => {});
    throw new Error('账号没有可用门店，请联系管理员');
  }
  return enterRole('staff', result.token);
}

function staffCall(path, data, method) {
  const token = staffToken;
  if (!token || currentRole !== 'staff') return Promise.reject(new Error('请先登录门店端'));
  const payload = { ...(staffStore ? { store_id: staffStore } : {}), ...data };
  if (method === 'POST' && !payload.request_id) payload.request_id = loginRequestId();
  return staffRequest(path, { token, method, data: payload }).catch(error => {
    if (token === staffToken && error.code === 1002) {
      wx.showToast({ title: error.message, icon: 'none' });
      chooseRole();
    }
    throw error;
  });
}

const staffGet = (path, data) => staffCall(path, data, 'GET');
const staffPost = (path, data) => staffCall(path, data, 'POST');
function selectStaffStore(id) { staffStore = Number(id) || 0; }

async function signInCustomer() {
  // 保留启动页后的角色选择。顾客主动进入时才恢复已有登录。
  if (customerToken) {
    try {
      await fetchProfile();
      return enterRole('customer', customerToken);
    } catch (error) {
      if (error.code !== 1002 && error.code !== 1003) throw error;
      clearRole();
      if (error.code === 1003) throw error;
    }
  }
  const code = await wechatCode();
  const data = { code, request_id: loginRequestId() };
  return finishCustomerLogin(await postLogin('/login', data));
}

function wechatCode() {
  return new Promise((resolve, reject) => {
    const failed = () => reject(new Error('未能获取微信登录凭证，请重试'));
    wx.login({
      timeout: 10000,
      success: (result) => result.code ? resolve(result.code) : failed(),
      fail: failed
    });
  });
}

function loginRequestId() {
  return 'login_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2).padEnd(12, '0');
}

function postLogin(path, data) {
  const submit = () => request(path, { method: 'POST', data });
  return submit().catch((error) => {
    if (error.code === 'network') return submit();
    throw error;
  });
}

function finishCustomerLogin(result) {
  if (!/^[a-f0-9]{64}$/.test(result.token || '')) throw new Error('暂时无法建立登录会话，请重试');
  return enterRole('customer', result.token);
}

function sendPhoneCode(phone) {
  return postLogin('/login/sms', { phone, request_id: loginRequestId() });
}

async function signInByPhone(phone, code, challenge, requestId) {
  const data = { phone, code, challenge: challenge.id, request_id: requestId };
  // 演练与正式短信均携带微信凭证以沿用同人档案；换取失败回落独立手机号档案。
  const identity = await wechatCode().catch(() => '');
  if (identity) data.wx_code = identity;
  return finishCustomerLogin(await postLogin('/login/phone', data));
}

function fetchProfile() {
  return request('/member/profile', { token: customerToken });
}

function customerRequest(path, data, method) {
  const token = customerToken;
  return request(path, { data, token, method }).catch(error => {
    // 1003 是业务拒绝（账号停用或资源不可用），由页面自行提示；仅会话失效才回登录页。
    if (token === customerToken && error.code === 1002) {
      wx.showToast({ title: error.message, icon: 'none' });
      chooseRole();
    }
    throw error;
  });
}

const customerGet = (path, data) => customerRequest(path, data, 'GET');
const customerPost = (path, data) => customerRequest(path, data, 'POST');
const customerDelete = (path) => customerRequest(path, {}, 'DELETE');
function customerUpload(path, filePath, formData) {
  const token = customerToken;
  if (!token || currentRole !== 'customer') return Promise.reject(new Error('请先登录顾客端'));
  return upload('customer', path, filePath, { formData, token }).catch(error => {
    if (token === customerToken && error.code === 1002) {
      wx.showToast({ title: error.message, icon: 'none' });
      chooseRole();
    }
    throw error;
  });
}

function getRole() {
  return currentRole;
}

// 页面导航按角色分流。真实顾客数据由后端逐次鉴权。
function rolePage(role, definition) {
  const { onLoad, onShow, ...page } = definition;
  function canOpen(page) {
    if (currentRole === role || (role === 'shared' && currentRole)) return true;
    if (!page.roleRedirecting) {
      page.roleRedirecting = true;
      const fail = () => { page.roleRedirecting = false; };
      if (currentRole) openRoleHome(currentRole, { fail });
      else wx.reLaunch({ url: '/pages/login/index', fail });
    }
    return false;
  }
  return {
    ...page,
    onLoad(options) {
      if (!canOpen(this)) return;
      if (onLoad) return onLoad.call(this, options);
    },
    onShow() {
      if (canOpen(this) && onShow) return onShow.call(this);
    }
  };
}

module.exports = {
  chooseRole, customerGet, customerPost, customerDelete, customerUpload, enterRole, fetchProfile, getRole, isPreview: () => preview,
  rolePage, signInCustomer, sendPhoneCode, signInByPhone, loginRequestId,
  selectedStore: () => customerStore, selectCustomerStore: id => { customerStore = Number(id) || 0; },
  signInStaff, staffGet, staffPost, selectStaffStore,
};
