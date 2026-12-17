const { rolePage, customerGet, customerUpload, selectedStore, selectCustomerStore } = require('../../services/session');
const { getProject } = require('../../services/catalog');
const { newKey } = require('../../services/member');
const { fetchProject, isLiveCustomer } = require('../../services/live-catalog');
const { requestId } = require('../../services/checkout');

Page(rolePage('customer', {
  data: {
    project: null, live: false, stores: [], storeOptions: [], storeIndex: -1,
    agreed: false, photo: '', uploading: false, scanning: false, error: '', device: 'front', lightText: '光线检测中…'
  },
  async onLoad(options) {
    this.projectId = options.id;
    const live = isLiveCustomer();
    this.setData({ live });
    try {
      const project = live ? await fetchProject(options.id) : getProject(options.id);
      if (!project?.needScan) return;
      this.setData({ project });
      if (live) {
        const result = await customerGet('/stores');
        const storeIndex = result.stores.findIndex(store => Number(store.id) === Number(selectedStore() || result.preferred_store_id));
        this.setData({ stores: result.stores, storeOptions: result.stores.map(store => store.name), storeIndex });
        if (storeIndex >= 0) selectCustomerStore(result.stores[storeIndex].id);
      }
    } catch (error) {
      this.setData({ error: error.message });
    }
  },
  onReady() {
    if (!this.data.live) return;
    this.camera = wx.createCameraContext();
    this.frameListener = this.camera.onCameraFrame(frame => this.measureLight(frame));
    this.frameListener.start({ fail: () => this.setData({ lightText: '光线良好' }) });
  },
  onHide() { if (this.frameListener) this.frameListener.stop(); },
  onUnload() { if (this.frameListener) this.frameListener.stop(); clearTimeout(this.scanTimer); this.closed = true; },
  onShow() { if (this.frameListener && this.data.live && !this.data.photo) this.frameListener.start(); },
  measureLight(frame) {
    const bytes = new Uint8Array(frame.data);
    let total = 0, count = 0;
    for (let i = 0; i + 2 < bytes.length; i += 68) { total += (bytes[i] + bytes[i + 1] + bytes[i + 2]) / 3; count++; }
    const luma = count ? total / count : 128;
    const label = luma < 60 ? '光线偏暗，请调整' : luma > 200 ? '光线偏亮，请调整' : '光线良好';
    if (label !== this.data.lightText) this.setData({ lightText: label });
  },
  cameraError() { this.setData({ error: '相机不可用，请检查权限或改用相册' }); },
  agree(event) { this.setData({ agreed: event.detail.value.includes('agree') }); },
  chooseStore(event) {
    const storeIndex = Number(event.detail.value);
    const store = this.data.stores[storeIndex];
    if (store) { selectCustomerStore(store.id); this.setData({ storeIndex }); }
  },
  guard() {
    if (!this.data.agreed) { wx.showToast({ title: '请先阅读并勾选照片分析说明', icon: 'none' }); return false; }
    if (this.data.storeIndex < 0) { wx.showToast({ title: '请先选择服务门店', icon: 'none' }); return false; }
    return true;
  },
  takePhoto() {
    if (!this.guard() || !this.camera) return;
    this.camera.takePhoto({
      quality: 'high',
      success: result => this.prepare(result.tempImagePath),
      fail: () => wx.showToast({ title: '拍摄失败，请重试', icon: 'none' })
    });
  },
  chooseAlbum() {
    if (!this.guard()) return;
    wx.chooseMedia({
      count: 1, mediaType: ['image'], sourceType: ['album'],
      success: result => { const file = result.tempFiles?.[0]; if (file?.tempFilePath) this.prepare(file.tempFilePath); },
      fail: error => { if (!String(error.errMsg || '').includes('cancel')) wx.showToast({ title: '未能打开相册', icon: 'none' }); }
    });
  },
  async prepare(path) {
    try {
      const compressed = await new Promise(resolve => wx.compressImage({ src: path, quality: 70,
        success: res => resolve(res.tempFilePath), fail: () => resolve(path) }));
      if (this.frameListener) this.frameListener.stop();
      this.setData({ photo: compressed, error: '' });
    } catch (error) { this.setData({ error: error.message || '照片压缩失败，请重新拍摄' }); }
  },
  flip() { this.setData({ device: this.data.device === 'front' ? 'back' : 'front' }); },
  retake() {
    this.setData({ photo: '', error: '' });
    if (this.frameListener) this.frameListener.start();
  },
  async submitPhoto() {
    if (this.data.uploading || this.data.scanning || !this.data.photo) return;
    if (!this.data.agreed) { wx.showToast({ title: '请先同意照片分析说明', icon: 'none' }); return; }
    const store = this.data.stores[this.data.storeIndex];
    if (!store) { wx.showToast({ title: '请选择服务门店', icon: 'none' }); return; }
    this.setData({ uploading: true, error: '' });
    try {
      const result = await customerUpload('/face-scans', this.data.photo, {
        project_id: String(this.data.project.id), store_id: String(store.id), request_id: requestId(),
        consent: '1', consent_version: 'face-analysis-v3'
      });
      this.setData({ uploading: false, scanning: true });
      this.scanTimer = setTimeout(() => {
        if (!this.closed) wx.redirectTo({ url: '/pages/scan-processing/index?id=' + this.data.project.id + '&task=' + result.task_id });
      }, 1800);
    } catch (error) {
      this.setData({ uploading: false, error: error.message });
      wx.showToast({ title: error.message, icon: 'none' });
    }
  },
  useSample() {
    if (this.opening || this.data.scanning) return;
    this.opening = true;
    this.setData({ scanning: true });
    this.scanTimer = setTimeout(() => {
      wx.navigateTo({
        url: '/pages/scan-processing/index?id=' + this.data.project.id + '&report=' + newKey(),
        complete: () => { this.opening = false; }
      });
    }, 1800);
  },
  skip() {
    wx.redirectTo({ url: '/pages/config/index?id=' + this.data.project.id + '&scanSkipped=1' });
  }
}));