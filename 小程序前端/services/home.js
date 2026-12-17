const { request } = require('./api');
const { applyHomeSettings } = require('./catalog-settings');

// 启动页、角色页和首页可共用同一次公开请求。首页重新显示或下拉时刷新配置。
const { selectedStore } = require('./session');
let current, currentStore, pendingStore;
let pending;
function fetchHome(refresh = false) {
  const store = selectedStore();
  if (pending && pendingStore === store) return pending;
  if (!refresh && current && currentStore === store) return Promise.resolve(current);
  pendingStore = store;
  pending = request('/home', { data: store ? { store_id: store } : {} }).then((home) => {
    if (selectedStore() !== store) return home;
    currentStore = store;
    applyHomeSettings(home);
    current = home;
    return home;
  }).finally(() => { if (pendingStore === store) pending = null; });
  return pending;
}

module.exports = { fetchHome };
