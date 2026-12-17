const { rolePage, staffGet, staffPost } = require('../../services/session');
const { getSettings, updateSettings, productKey } = require('../../services/catalog-settings');
const { getCatalog, getDirections, getProject, getStep } = require('../../services/catalog');
const { currentStore, stores } = require('../../services/staff-store');
const { isLiveStaff } = require('../../services/live-staff');

const { groups, titles, fields, tips, describe, controls, payload } = require('../../services/staff-config');

Page(rolePage('staff', {
  data: { sections: groups.slice(0, 8), store: null, showDuration: true, choosingStep: null, editMode: '',
    live: false, ready: false, error: '', rows: [], controls: [], page: 1, more: false, busy: false, loading: false,
    mode: 'main', links: [], creating: false, query: '' },
  onLoad(options) {
    if (!isLiveStaff()) return;
    this.key = titles[options.key] ? options.key : '';
    this.resource = fields[this.key] ? 'settings' : this.key;
    this.recordId = options.id || '';
    const group = groups.find(g => g.id === options.group);
    const mode = group ? 'group' : !this.key ? 'main' : this.recordId || fields[this.key] || this.key === 'store' ? 'form' : 'list';
    const title = group?.title || titles[this.key] || '配置中心';
    this.setData({ live: true, sections: groups, mode, title, creating: this.recordId === 'new', tip: tips[this.key] || '',
      links: group ? group.links.map(id => ({ id, title: titles[id] })) : [] });
    wx.setNavigationBarTitle({ title: (this.data.creating ? '新增 · ' : '') + title });
  },
  onShow() {
    if (this.data.mode === 'form' && this.data.ready) return;
    return this.refresh();
  },
  async refresh(page = 1) {
    if (!isLiveStaff()) {
      this.setData({ store: currentStore(), showDuration: getSettings().showDuration, ready: true,
        sections: groups.slice(0, 8), additional: groups.slice(8).filter(g => g.id === 'card-price' || g.id === 'benefit') });
      return;
    }
    if (this.data.mode === 'group') return this.setData({ ready: true });
    if (this.data.loading) return;
    this.setData({ loading: true, error: '' });
    try {
      const { mode, creating, query } = this.data;
      const params = mode === 'list' ? { page, q: query.trim() } : creating ? { form: 1 } : this.recordId ? { id: this.recordId } : {};
      const result = await staffGet('/config/' + (this.resource || 'settings'), params);
      if (mode === 'main') {
        const sections = groups.map(row => row.id === 'staff' && !result.boss ? { ...row, detail: '授权门店的前台与美容师账号' } : row);
        this.setData({ sections: sections.slice(0, 8), additional: sections.slice(8), showDuration: Boolean(result.record.show_duration) });
      } else if (mode === 'list') {
        const rows = result.rows.map(row => describe(this.key, row));
        this.setData({ rows: page === 1 ? rows : this.data.rows.concat(rows), more: result.has_more,
          canCreate: result.can_create, page, searchable: this.key !== 'step-product' });
      } else {
        const list = controls(this.key, result, creating);
        this.original = JSON.parse(JSON.stringify(list));
        this.setData({ controls: list, recordName: result.record?.name || result.record?.title || '' });
      }
      this.setData({ store: result.store, ready: true });
    } catch (error) { this.setData({ error: error.message }); }
    finally { this.setData({ loading: false }); }
  },
  retry() { return this.refresh(); },
  filterInput(e) { this.setData({ query: e.detail.value }); },
  nextPage() { if (this.data.more) return this.refresh(this.data.page + 1); },
  navigate(query) { wx.navigateTo({ url: '/pages/staff-settings/index?' + query }); },
  openLink(e) { this.navigate('key=' + e.currentTarget.dataset.id); },
  editRecord(e) { this.navigate('key=' + this.key + '&id=' + e.currentTarget.dataset.id); },
  fieldChange(e) {
    const i = Number(e.currentTarget.dataset.index);
    const field = this.data.controls[i];
    const value = e.detail.value;
    const path = 'controls[' + i + ']';
    if (field.picker) this.setData({ [path + '.index']: Number(value), [path + '.value']: field.choices[value].id });
    else this.setData({ [path + '.value']: value });
  },
  async submit() {
    if (this.data.busy || !this.data.ready) return;
    this.setData({ busy: true });
    try {
      const values = payload(this.data.controls, this.original, this.data.creating);
      if (!Object.keys(values).length) return wx.navigateBack();
      const data = { fields: values };
      if (this.recordId && !this.data.creating) data.id = this.recordId;
      await staffPost('/config/' + this.resource, data);
      wx.navigateBack({ success: () => wx.showToast({ title: '已保存', icon: 'success' }) });
    } catch (error) { wx.showModal({ title: '保存失败', content: error.message, showCancel: false }); }
    finally { this.setData({ busy: false }); }
  },
  async toggleDuration(event) {
    const showDuration = event.detail.value;
    if (!this.data.live) { this.save({ showDuration }); return this.refresh(); }
    if (this.data.busy) return;
    this.setData({ busy: true, showDuration });
    try {
      await staffPost('/config/settings', { fields: { show_duration: Number(showDuration) } });
      wx.showToast({ title: '已保存', icon: 'success' });
    } catch (e) {
      this.setData({ showDuration: !showDuration });
      wx.showToast({ title: e.message, icon: 'none' });
    } finally { this.setData({ busy: false }); }
  },
  save(change) {
    try {
      updateSettings(change);
      wx.showToast({ title: '已保存', icon: 'success' });
    } catch {
      wx.showToast({ title: '保存失败，请重试', icon: 'none' });
    }
  },
  openSection(event) {
    const section = event.currentTarget.dataset.id;
    if (this.data.live) {
      const group = groups.find(row => row.id === section);
      return this.navigate(group.links.length === 1 ? 'key=' + group.links[0] : 'group=' + group.id);
    }
    if (section === 'staff') {
      wx.showModal({ title: '员工与权限', content: this.data.store.operator + ' · 演示店长，可查看会员、开单核销和编辑本地配置。', showCancel: false });
    } else if (section === 'store') {
      wx.showModal({ title: '门店管理', content: stores.map((item) => item.name + ' · ' + item.operator).join('\n'), showCancel: false });
    } else if (section === 'advice') {
      this.editText('护理建议', getSettings().advice, (advice) => this.save({ advice }));
    } else if (section === 'card') {
      this.editText('会员卡使用说明', getSettings().cardNote, (cardNote) => this.save({ cardNote }));
    } else if (section === 'benefit') {
      this.editText('会员权益正文', getSettings().member_benefit_text, (text) => this.save({ member_benefit_text: text }));
    } else if (section === 'card-price') {
      this.chooseCardPrice();
    } else {
      this.chooseProject(section);
    }
  },
  chooseCardPrice() {
    const packages = [
      ['card_price_face_5', '面部次卡 · 5 次'], ['card_price_face_10', '面部次卡 · 10 次'],
      ['card_price_body_5', '身体次卡 · 5 次'], ['card_price_body_10', '身体次卡 · 10 次']
    ];
    this.choose(packages.map(([, name]) => ({ name })), (item) => {
      const key = packages.find(([, name]) => name === item.name)[0];
      this.editText(item.name + '（元）', String(getSettings()[key]), (value) => {
        if (!/^\d{1,5}$/.test(value) || Number(value) < 1 || Number(value) > 20000) {
          wx.showToast({ title: '请输入 1–20000 的整数价格', icon: 'none' }); return;
        }
        this.save({ [key]: Number(value) });
      });
    });
  },
  chooseProject(section) {
    const projects = getCatalog().categories.flatMap((category) => getDirections(category.id))
      .map((item) => getProject(item.id)).filter((project) => section !== 'recommendation' || project.needScan);
    this.choose(projects, (project) => {
      if (section === 'project') {
        this.editText('项目说明', project.description, (description) => {
          const { projects } = getSettings();
          this.save({ projects: { ...projects, [project.id]: description } });
        });
      } else {
        this.setData({ choosingStep: project, editMode: section }, () => wx.pageScrollTo({ selector: '#previewSteps' }));
      }
    });
  },
  chooseStep(event) {
    const project = this.data.choosingStep;
    const step = getStep(project.id, Number(event.currentTarget.dataset.no));
    if (!step) return;
    const options = this.data.editMode === 'recommendation'
      ? [...step.products, { id: '', name: '取消此工序的推荐' }] : step.products;
    this.choose(options, (product) => {
      if (this.data.editMode === 'recommendation') {
        const { recommendations } = getSettings();
        this.save({ recommendations: { ...recommendations, [productKey(project.id, step.id, '')]: product.id } });
        return;
      }
      this.editText(product.name + ' · 单价（元）', (product.priceCents / 100).toFixed(2), (value) => {
        if (!/^\d{1,6}(\.\d{1,2})?$/.test(value)) {
          wx.showToast({ title: '请输入有效金额，最多两位小数', icon: 'none' });
          return;
        }
        const [yuan, cents = ''] = value.split('.');
        const { prices } = getSettings();
        this.save({ prices: { ...prices, [productKey(project.id, step.id, product.id)]: Number(yuan) * 100 + Number(cents.padEnd(2, '0')) } });
      });
    });
  },
  closeSteps() { this.setData({ choosingStep: null }); },
  choose(items, select) {
    wx.showActionSheet({ itemList: items.map((item) => item.name), success: ({ tapIndex }) => select(items[tapIndex]) });
  },
  editText(title, value, onSave) {
    wx.showModal({
      title, content: value, editable: true, placeholderText: '请输入内容',
      success: ({ confirm, content }) => { if (confirm) onSave((content || '').trim()); }
    });
  }
}));
