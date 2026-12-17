const { rolePage, isPreview, customerGet, selectCustomerStore, selectedStore } = require('../../services/session');
const { getCatalog, formatAmount, demoHomeExtras, EFFICACY_NAMES, SKIN_NAMES } = require('../../services/catalog');
const { fetchHome } = require('../../services/home');
const { getSettings } = require('../../services/catalog-settings');
const { productImageUrl, mediaUrl, videoSrc, resolveVideo } = require('../../services/api');
const { fetchMessages, demoView, readMessage } = require('../../services/messages');
const assets = getCatalog();

Page(rolePage('customer', {
  data: { home: { banner: assets.home.banner, tags: [] }, categories: [], loading: true, error: '', reminder: null, message: null,
    videoFailed: false, fullscreen: false, categoryVideoFailed: {}, categoryCurrent: 0, carouselRunning: true,
    storeAddress: '', storePhone: '', storeHours: '',
    features: [], team: [], featureSheet: null, scrollHint: false, quickMall: true },
  onUnload() { this.closed = true; this.pageVisible = false; },
  onShow() {
    this.pageVisible = true;
    this.carouselTouch = false;
    this.windowHeight = wx.getWindowInfo().windowHeight;
    return this.loadHome();
  },
  onHide() {
    this.pageVisible = false;
    this.carouselTouch = false;
    if (this.data.carouselRunning) this.setData({ carouselRunning: false });
  },
  onPageScroll(event) {
    this.scrollTop = event.scrollTop;
    this.updateScrollHint();
  },
  measurePage() {
    wx.createSelectorQuery().select('.page').boundingClientRect().exec((res) => {
      const rect = res && res[0];
      if (!rect || this.closed) return;
      this.pageHeight = rect.height;
      this.updateScrollHint();
    });
  },
  updateScrollHint() {
    if (!this.pageHeight || !this.windowHeight) return;
    const overflow = this.pageHeight > this.windowHeight + 4;
    const atBottom = (this.scrollTop || 0) + this.windowHeight >= this.pageHeight - 4;
    this.setData({ scrollHint: overflow && !atBottom });
  },
  scrollDown() {
    wx.pageScrollTo({ scrollTop: (this.scrollTop || 0) + Math.round(this.windowHeight * 0.9), duration: 300 });
  },
  onPullDownRefresh() {
    return this.loadHome().finally(() => wx.stopPullDownRefresh());
  },
  chooseStore(event) {
    if (this.loadingHome) return;
    selectCustomerStore(this.data.stores[event.detail.value].id);
    return this.loadHome();
  },
  async loadHome() {
    if (this.loadingHome) return;
    this.loadingHome = true;
    this.setData({ loading: true, error: '', scrollHint: false });
    try {
      if (!isPreview()) {
        const { stores, preferred_store_id } = await customerGet('/stores');
        if (this.closed) return;
        const index = stores.findIndex(s => Number(s.id) === (selectedStore() || Number(preferred_store_id)));
        selectCustomerStore(stores[index]?.id);
        const store = stores[index] || null;
        this.setData({ stores, storeIndex: index, store,
          storeAddress: store && typeof store.address === 'string' ? store.address.trim() : '',
          storePhone: store && typeof store.phone === 'string' ? store.phone.trim() : '',
          storeHours: store && typeof store.business_hours === 'string' ? store.business_hours.trim() : '' });
      }
      const result = await fetchHome(true);
      if (this.closed) return;
      const banner = result.banner || {};
      const video = videoSrc(banner.video);
      const home = {
        banner: mediaUrl(banner.image) || assets.home.banner,
        video,
        headline: banner.title || result.brand_name,
        subtitle: banner.subtitle || '',
        tags: Array.isArray(banner.tags) ? banner.tags : (result.tags || [])
      };
      const categorySources = {};
      const selected = {};
      (result.categories || []).forEach((row) => {
        const top = Number(row.top) === 1 ? 'face' : Number(row.top) === 2 ? 'body' : '';
        if (!top || selected[top]) return;
        const id = row.category_code || top;
        const fallback = assets.categories.find((item) => item.id === top);
        const subtitle = typeof row.subtitle === 'string' ? row.subtitle.trim() : '';
        if (typeof row.video === 'string' && row.video) categorySources[id] = row.video;
        selected[top] = {
          id, top,
          name: row.name || fallback?.name || top,
          cover: productImageUrl(row.cover_img) || fallback?.cover || assets.home.banner,
          detail: subtitle || (typeof row.description === 'string' ? row.description : ''),
          video: videoSrc(row.video) || ''
        };
      });
      const categories = [selected.face, selected.body].filter(Boolean);
      let features, team;
      if (isPreview()) {
        ({ features, team } = demoHomeExtras());
      } else {
        features = (result.features || []).map((row) => ({
          productId: row.product_id, name: row.name, image: mediaUrl(row.image),
          price: formatAmount(Math.round(Number(row.unit_price || 0) * 100)),
          duration: Number(row.duration_min) || 0,
          efficacy: String(row.efficacy || '').split(',').filter(Boolean).map((key) => EFFICACY_NAMES[key] || key),
          skins: String(row.skin_types || '').split(',').filter(Boolean).map((key) => SKIN_NAMES[key] || key),
          projectId: Number(row.project_id) || 0, projectName: row.project_name || ''
        }));
        team = (result.team || []).map((row) => ({
          userId: row.user_id, name: row.name, roleName: row.role_name, intro: row.intro, image: mediaUrl(row.image)
        }));
      }
      const videoSeq = this.videoSeq = (this.videoSeq || 0) + 1;
      this.carouselTouch = false;
      this.setData({ home, categories, features, team, featureSheet: null, categoryVideoFailed: {}, videoFailed: false,
        categoryCurrent: 0, carouselRunning: categories.length > 1 && this.pageVisible !== false,
        quickMall: isPreview() ? getSettings().pointMallEnabled !== false : getSettings().pointMallEnabled },
        () => this.measurePage());
      this.loadVideos(videoSeq, banner.video, categorySources);
      if (result.brand_name) wx.setNavigationBarTitle({ title: result.brand_name });
      this.loadReminder();
    } catch (error) {
      if (!this.closed) this.setData({ error: error.code ? error.message : '首页加载失败，请重试', categories: [], features: [], team: [], featureSheet: null, scrollHint: false, categoryCurrent: 0, carouselRunning: false });
    } finally {
      this.loadingHome = false;
      if (!this.closed) this.setData({ loading: false });
    }
  },
  loadVideos(seq, bannerVideo, categorySources) {
    if (typeof bannerVideo === 'string' && bannerVideo) {
      resolveVideo(bannerVideo).then((source) => {
        if (!source || this.closed || seq !== this.videoSeq || source === this.data.home.video) return;
        this.setData({ home: { ...this.data.home, video: source }, videoFailed: false });
      });
    }
    Object.keys(categorySources).forEach((id) => {
      resolveVideo(categorySources[id]).then((source) => {
        if (!source || this.closed || seq !== this.videoSeq) return;
        const current = this.data.categories.find((item) => item.id === id);
        if (!current || current.video === source) return;
        this.setData({ categories: this.data.categories.map((item) => item.id === id ? { ...item, video: source } : item) });
      });
    });
  },
  async loadReminder() {
    if (isPreview()) {
      this.setData({ message: demoView().latest });
      return;
    }
    try {
      const [{ appointment }, messages] = await Promise.all([customerGet('/member/scan-appointment'), fetchMessages()]);
      if (!this.closed) this.setData({ reminder: appointment && appointment.due ? appointment : null, message: messages.latest });
    } catch { /* 提醒加载失败不阻塞首页 */ }
  },
  openPromo() {
    if (this.data.fullscreen || !this.data.home.video || this.data.videoFailed) return;
    const context = wx.createVideoContext('promoVideo', this);
    if (context && context.requestFullScreen) context.requestFullScreen({ direction: 90 });
  },
  onVideoError() {
    this.setData({ videoFailed: true, fullscreen: false });
  },
  onFullscreen(event) {
    this.setData({ fullscreen: Boolean(event.detail && event.detail.fullScreen) });
  },
  onCategoryVideoError(event) {
    const id = event.currentTarget.dataset.id;
    this.setData({ categoryVideoFailed: Object.assign({}, this.data.categoryVideoFailed, { [id]: true }) });
  },
  onCategoryChange(event) {
    const current = Number(event && event.detail && event.detail.current) || 0;
    if (current !== this.data.categoryCurrent) this.setData({ categoryCurrent: current });
  },
  onCategoryTouchStart() {
    if (this.data.categories.length <= 1) return;
    this.carouselTouch = true;
    if (this.data.carouselRunning) this.setData({ carouselRunning: false });
  },
  onCategoryTouchEnd() {
    if (!this.carouselTouch) return;
    this.carouselTouch = false;
    if (this.data.categories.length > 1 && this.pageVisible !== false && !this.data.carouselRunning) {
      this.setData({ carouselRunning: true });
    }
  },
  openCategory(event) {
    wx.navigateTo({ url: event.currentTarget.dataset.url });
  },
  openQuick(event) {
    wx.navigateTo({ url: event.currentTarget.dataset.url });
  },
  openFeature(event) {
    const feature = this.data.features[Number(event.currentTarget.dataset.index)];
    if (feature) this.setData({ featureSheet: feature });
  },
  closeFeatureSheet() {
    this.setData({ featureSheet: null });
  },
  noop() {},
  goFeatureConfig() {
    const sheet = this.data.featureSheet;
    if (!sheet || !sheet.projectId) return;
    this.setData({ featureSheet: null });
    wx.navigateTo({ url: '/pages/config/index?id=' + sheet.projectId + '&fresh=1' });
  },
  async openMessage() {
    const message = this.data.message;
    if (!message) return;
    try { await readMessage(message.id); } catch { /* 已读失败仍进消息中心，可逐条补标 */ }
    wx.navigateTo({ url: '/pages/messages/index' });
  }
}));
