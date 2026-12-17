// 与实施说明第 11 章对应。字段类型、可编辑范围和候选项由 S10 返回。
const groups = [
  ['project', '项目与工序', '一二级分类、护理项目、工序排序', ['category', 'project', 'steps']],
  ['price', '产品与价格', '产品、步骤价、时长与默认选项', ['product', 'step-product']],
  ['recommendation', '推荐规则', '按肤质和问题项推荐产品', ['recommend']],
  ['advice', '话术库', '肤质、问题项、护理与饮食建议', ['script']],
  ['duration', '时长显示', '顾客选单页是否显示时长', []],
  ['card', '会员卡规则', '次卡次数、有效期、绑定项目与赠送余额', ['card']],
  ['staff', '员工与权限', '员工账号、角色与门店授权', ['staff']],
  ['store', '门店管理', '门店资料、首页横幅与文案', ['store', 'home']],
  ['points', '积分商城', '积分获取与抵扣、兑换商品及库存', ['points', 'goods']],
  ['reminders', '提醒规则', '护理周期、次卡余量（生日固定 30 天窗口）', ['reminders']],
  ['scan', '面诊设置', '月度额度、同日缓存', ['scan']],
  ['card-price', '次卡套餐', '面部/身体次卡 5·10 次自助购买价格', ['card-price']],
  ['benefit', '会员权益', '会员规则正文，顾客端权益页与协议同源', ['benefit']],
].map(([id, title, detail, links]) => ({ id, title, detail, links }));

const titles = { category: '护理分类', project: '护理项目', steps: '工序步骤', product: '产品列表',
  'step-product': '步骤产品与价格', recommend: '推荐规则', script: '话术库', card: '会员卡规则',
  staff: '员工与权限', store: '门店资料', home: '首页横幅与文案', points: '积分规则',
  goods: '积分商品与库存', reminders: '提醒规则', scan: '面诊设置', 'card-price': '次卡套餐', benefit: '会员权益' };

const fields = {
  card: ['card_times', 'card_days', 'card_project', 'gift_first'],
  home: ['brand_name', 'banner_title', 'banner_subtitle', 'banner_image', 'banner_video'],
  points: ['point_mall_enabled', 'points_earn_rate', 'points_per_yuan', 'points_discount_pct'],
  reminders: ['cycle_days', 'cycle_lead_days', 'low_card_threshold'],
  scan: ['ai_month_limit', 'ai_daily_limit', 'ai_daily_cache'],
  'card-price': ['card_price_face_5', 'card_price_face_10', 'card_price_body_5', 'card_price_body_10'],
  benefit: ['member_benefit_text'],
};
const tips = {
  category: '面部和身体是首页的两个板块。新增分类时请选择所属板块。',
  project: '项目配置完成后，需要为各道工序关联在售产品，顾客才能选配。',
  steps: '按排序值从小到大展示，相同时按工序序号排列。每个项目的工序序号从 1 开始。',
  'step-product': '步骤价和时长留空即使用产品默认值。选择默认产品会替换该工序原有的默认项。',
  recommend: '请先将产品加入对应工序。匹配多条规则时优先推荐权重较高的产品。',
  script: '修改将用于后续面诊，已保存的报告保持原样。',
  card: '默认值用于新开次卡，有效期从开卡当天算起，已有卡不受影响。赠送余额的扣减顺序在核销时生效。',
  reminders: '项目单独配置的周期优先。生日按今天起 30 天窗口生成待跟进。规则用于后续提醒任务，已生成的待办保持不变。',
  staff: '新账号需填写密码，修改员工时留空则保留原密码。密码长度为 6–12 个字符。',
  scan: '面诊额度及缓存策略供检测服务读取。',
  product: '图片支持 HTTPS 地址或项目素材路径。新增产品后请在步骤产品中关联工序。',
  'card-price': '四档套餐价格单位为元，范围 1–20000，可按门店覆盖。有效期沿用会员卡规则的有效天数。顾客端权益页与自助购买按服务门店合并价展示。',
  benefit: '会员规则正文同时用于顾客端「会员权益」页与用户协议「会员权益」段落，修改后两处同源更新。话术模板仍仅在门店端话术库维护。',
};
const skinNames = { dry: '干性', oily: '油性', normal: '中性', mixed: '混合性' };
const issues = { acne: '痘痘', pore: '毛孔粗大', spot: '色斑', redness: '红血丝', blackhead: '黑头', dull: '肤色暗沉' };
const roles = { boss: '老板', manager: '店长', front: '前台', beautician: '美容师' };

function describe(key, row) {
  const labels = {
    staff: [row.name, roles[row.role] + ' · ' + row.username],
    category: [row.name, (Number(row.top) === 1 ? '面部' : '身体') + (row.parent_id ? ' · 二级分类' : ' · 一级分类')],
    product: [row.name, '¥' + row.unit_price + ' · ' + row.duration_min + ' 分钟'],
    goods: [row.name, row.points_need + ' 积分 · 库存 ' + row.stock],
    project: [row.name, '周期 ' + row.cycle_days + ' 天'],
    steps: [row.context, '序号 ' + row.step_no + ' · 排序 ' + row.sort],
    'step-product': [row.product_name, row.context + (row.price_override == null ? ' · 产品原价' : ' · ¥' + row.price_override)],
    recommend: [((skinNames[row.match_key] || issues[row.match_key] || row.match_key) + ' → ' + row.product_name), row.context + ' · 权重 ' + row.weight],
    script: [row.title || row.match_key, ['','肤质','问题项','护理建议','饮食作息'][row.tpl_type] + ' · ' + row.match_key],
  };
  const [name, detail] = labels[key];
  return { id: String(row.id), name, detail, enabled: Number(row.status) === 1 };
}

function controls(key, result, creating) {
  const record = result.record || {};
  const defaults = { status: 1, show_duration: 1, role: 'beautician', store_id: result.store?.id, step_no: 1, top: 1, tpl_type: 1, rule_type: 1 };
  const list = [];
  for (const [name, [label, kind, arg]] of Object.entries(result.fields)) {
    if (fields[key] && !fields[key].includes(name)) continue;
    if (key === 'category' && name === 'top') continue;
    let value = record[name] ?? (creating ? defaults[name] : null) ?? (kind === 'int' ? 0 : '');
    let choices = [];
    if (kind === 'enum') {
      choices = Object.entries(arg).map(([id, title]) => ({ id, name: title }));
      if (typeof value === 'boolean') value = Number(value);
      if (value === '') value = choices[0]?.id ?? '';
    }
    if (kind === 'ref' || kind === 'stores') {
      choices = (result.options[name] || []).map(row => ({ ...row, id: String(row.id) }));
      if (name === 'card_project') choices.unshift({ id: '0', name: '不限项目' });
      if (name === 'parent_id' && !creating && !record.parent_id) continue;
    }
    if (key === 'recommend' && name === 'match_key') {
      choices = Object.entries({ ...skinNames, ...issues }).map(([id, title]) => ({ id, name: title }));
    }
    if (kind === 'skins') choices = Object.entries(skinNames).map(([id, title]) => ({ id, name: title }));
    const multi = kind === 'stores' || kind === 'skins';
    if (multi) {
      value = Array.isArray(value) ? value.map(String) : String(value).split(',').filter(Boolean);
      choices = choices.map(c => ({ ...c, checked: value.includes(c.id) }));
    }
    const picker = kind === 'ref' || kind === 'enum' || (key === 'recommend' && name === 'match_key');
    const index = picker ? choices.findIndex(row => row.id === String(value)) : -1;
    const type = kind.includes('money') ? 'digit' : ['int','optional-int'].includes(kind) ? 'number' : 'text';
    list.push({ name, label, kind, multi, picker, value, index, choices, type, limit: kind === 'password' ? 12 : typeof arg === 'number' && type === 'text' ? arg : 100,
      hint: kind === 'image' ? 'https://… 或 /assets/…' : kind === 'video' ? 'mp4 地址：https://… 或 /assets/video/…' : kind === 'code' ? '英文、数字、点、横线或下划线' : '请输入' + label });
  }
  return list;
}

function payload(list, originals, creating) {
  const values = {};
  list.forEach((field, index) => {
    const { name, value, kind } = field;
    if (!creating && JSON.stringify(value) === JSON.stringify(originals[index].value)) return;
    if (kind === 'password' && value === '') {
      if (creating) throw new Error('请填写员工登录密码');
      return;
    }
    if (creating && kind === 'ref' && value === '' && name !== 'store_id') throw new Error('请选择' + field.label);
    values[name] = kind === 'skins' ? value.join(',') : kind === 'stores' ? value.map(Number) : value;
  });
  return values;
}

module.exports = { groups, titles, fields, tips, describe, controls, payload };
