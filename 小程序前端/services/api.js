const LOCAL_BASE = 'http://127.0.0.1:8000';
// 开发版真机调试通过局域网访问本机后端；电脑换网络后需把 IP 改成当前局域网地址。
const LAN_BASE = 'http://192.168.1.24:8000';
// 顾客端和门店端共用一个已登记的 HTTPS 域名。只填写域名，不带接口路径。
const HTTPS_BASE = '';
const API_PREFIX = { customer: '/api/c', staff: '/api/s' };

function isLocalPreview() {
  try {
    return wx.getAccountInfoSync().miniProgram.envVersion === 'develop' &&
      wx.getDeviceInfo().platform === 'devtools';
  } catch {
    return false;
  }
}

function isLanDev() {
  try {
    return !!LAN_BASE && wx.getAccountInfoSync().miniProgram.envVersion === 'develop' &&
      wx.getDeviceInfo().platform !== 'devtools';
  } catch {
    return false;
  }
}

function apiError(message, code = 9001) {
  return Object.assign(new Error(message), { code });
}

function networkMessage(error) {
  const raw = error && typeof error.errMsg === 'string' ? error.errMsg : '';
  if (/domain|合法域名/i.test(raw)) {
    return '后端地址被微信拦截：请在开发者工具「详情 → 本地设置」勾选“不校验合法域名、web-view（业务域名）、TLS 版本以及 HTTPS 证书”，点编译后停止并重新发起真机调试（重新扫码）';
  }
  if (/timeout/i.test(raw)) return '连接后端超时，请确认手机与电脑连接同一 Wi-Fi';
  return '无法连接后端，请检查网络或本机服务' + (raw ? '（' + raw.slice(0, 90) + '）' : '');
}

function serviceBase() {
  if (isLocalPreview()) return LOCAL_BASE;
  if (isLanDev()) return LAN_BASE;
  return HTTPS_BASE.trim().replace(/\/$/, '');
}

function productImageUrl(path) {
  if (typeof path !== 'string' || !/^\/uploads\/catalog\/[a-f0-9]{32}\.(?:jpg|png|webp)$/.test(path)) return path;
  const base = serviceBase();
  return base ? base + path : '';
}

function mediaUrl(path) {
  if (typeof path !== 'string' || !path) return '';
  if (/^https:\/\//.test(path)) return path;
  if (isLanDev()) {
    // 真机对局域网 HTTP 的 image/video 组件不直接请求：包内照片用本地路径，视频置空交由 resolveVideo 下载后播放。
    if (/^\/assets\/photos\/[a-z0-9_-]+\.(?:jpg|png|webp)$/.test(path)) return path;
    if (/^\/(?:assets|uploads)\/video\/[a-z0-9_-]+\.mp4$/.test(path)) return '';
  }
  if (/^\/(?:assets|uploads)\//.test(path)) {
    const base = serviceBase();
    return base ? base + path : '';
  }
  return path;
}

function videoSrc(path) {
  if (typeof path !== 'string' || !path) return '';
  if (/^https:\/\//.test(path)) return path;
  if (isLanDev()) return '';
  return mediaUrl(path);
}

const videoDownloads = new Map();

// 真机局域网调试的视频先下载到本地临时文件再交给 video 组件，同一地址当次运行内复用。
function resolveVideo(path) {
  if (typeof path !== 'string' || !path) return Promise.resolve('');
  if (!isLanDev() || /^https:\/\//.test(path)) return Promise.resolve(videoSrc(path));
  const url = /^\/(?:assets|uploads)\//.test(path) ? serviceBase() + path
    : /^http:\/\//.test(path) ? path : '';
  if (!url || typeof wx.downloadFile !== 'function') return Promise.resolve('');
  if (videoDownloads.has(url)) return videoDownloads.get(url);
  let finish;
  const job = new Promise((resolve) => { finish = resolve; });
  videoDownloads.set(url, job);
  let settled = false;
  const complete = (value) => {
    if (settled) return;
    settled = true;
    if (!value) videoDownloads.delete(url);
    finish(value);
  };
  try {
    wx.downloadFile({
      url, timeout: 60000,
      success(res) { complete(res && res.statusCode === 200 && res.tempFilePath ? res.tempFilePath : ''); },
      fail() { complete(''); }
    });
  } catch { complete(''); }
  return job;
}

function requestFor(channel, path, { method = 'GET', data, token } = {}) {
  const local = isLocalPreview() || isLanDev();
  const base = serviceBase();
  if (!base) return Promise.reject(apiError('当前版本尚未配置后端服务地址'));
  if (!local && !/^https:\/\/[a-z0-9.-]+$/i.test(base)) {
    return Promise.reject(apiError('后端服务地址必须是 HTTPS 域名'));
  }
  if (typeof path !== 'string' || !/^\/[a-z0-9][a-z0-9/_-]*$/i.test(path)) {
    return Promise.reject(apiError('接口路径格式不正确'));
  }
  return new Promise((resolve, reject) => {
    const header = { 'content-type': 'application/json' };
    if (token) header.Authorization = 'Bearer ' + token;
    wx.request({
      url: base + API_PREFIX[channel] + path, method, data, header, timeout: 10000,
      success({ statusCode, data: body }) {
        if (body && Number.isInteger(body.code) && typeof body.request_id === 'string') {
          if (statusCode >= 200 && statusCode < 300 && body.code === 0 && body.data) {
            resolve(body.data);
            return;
          }
          if (body.code !== 0 && typeof body.msg === 'string') {
            reject(apiError(body.msg, body.code));
            return;
          }
        }
        reject(apiError('服务暂不可用，请稍后重试'));
      },
      fail(error) {
        reject(apiError(networkMessage(error), 'network'));
      }
    });
  });
}

function upload(channel, path, filePath, { name = 'image', formData = {}, token } = {}) {
  const local = isLocalPreview() || isLanDev();
  const base = serviceBase();
  if (!base) return Promise.reject(apiError('当前版本尚未配置后端服务地址'));
  if (!local && !/^https:\/\/[a-z0-9.-]+$/i.test(base)) return Promise.reject(apiError('后端服务地址必须是 HTTPS 域名'));
  if (!Object.prototype.hasOwnProperty.call(API_PREFIX, channel) || typeof path !== 'string' ||
      !/^\/[a-z0-9][a-z0-9/_-]*$/i.test(path) || typeof filePath !== 'string') {
    return Promise.reject(apiError('上传请求格式不正确'));
  }
  return new Promise((resolve, reject) => {
    const header = token ? { Authorization: 'Bearer ' + token } : {};
    wx.uploadFile({ url: base + API_PREFIX[channel] + path, filePath, name, formData, header, timeout: 30000,
      success({ statusCode, data }) {
        let body = data;
        if (typeof body === 'string') { try { body = JSON.parse(body); } catch { body = null; } }
        if (body && Number.isInteger(body.code) && typeof body.request_id === 'string') {
          if (statusCode >= 200 && statusCode < 300 && body.code === 0 && body.data) return resolve(body.data);
          if (body.code !== 0 && typeof body.msg === 'string') return reject(apiError(body.msg, body.code));
        }
        reject(apiError('面诊照片上传失败，请重试'));
      },
      fail(error) { reject(apiError(networkMessage(error), 'network')); }
    });
  });
}

const request = (path, options) => requestFor('customer', path, options);
const staffRequest = (path, options) => requestFor('staff', path, options);

module.exports = { isLocalPreview, isLanDev, productImageUrl, mediaUrl, videoSrc, resolveVideo, request, staffRequest, upload };
