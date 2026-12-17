const photoRoot = '/assets/photos/';

const home = {
  name: '糖块美学',
  banner: photoRoot + 'banner.jpg',
  headline: '七年，只做一件事',
  subtitle: '面部护理 · 问题肌调理 · 一对一护理咨询',
  tags: ['专业护肤师 6 人', '问题肌护理案例 1200+']
};

const categories = [
  { id: 'face', name: '面部护理', cover: 'face.jpg', detail: '基础保养 / 问题肌调理 · 7 道工序' },
  { id: 'body', name: '身体护理', cover: 'body.jpg', detail: '基础手法 / 手法 + 仪器 · 含特色项目' }
].map((category) => ({ ...category, cover: photoRoot + category.cover }));

// 演示数据用整数分记录价格。真实产品、时长与报价由后端配置。
function product(id, name, description, priceCents, duration, image, efficacy = [], skinTypes = []) {
  return { id, name, description, priceCents, duration, efficacy, skinTypes, image: image ? photoRoot + image + '.jpg' : '' };
}

function step(id, shortName, description, products, settings = {}) {
  return { id, shortName, name: shortName, description, showDuration: true, products, ...settings };
}

const facialSteps = [
  step('face-clean', '清洁', '先卸除脸部浮尘和油脂，为后续护理做好准备。', [
    product('gentle', '氨基酸温和洁面', '适合敏感 / 干性肤质', 300, 2, 'clean-gentle', ['hydration'], ['dry', 'mixed']),
    product('oily', '净透控油洁面', '适合油性 / 混合 T 区', 300, 2, 'clean-oily', ['acne', 'cleanse'], ['oily', 'mixed']),
    product('herbal', '草本舒缓洁面', '换季护理时可选', 500, 2, 'clean-herbal', ['redness'], ['dry'])
  ], { name: '清洁（洗脸）' }),
  step('face-massage', '按摩', '用轻柔手法放松面部。', [
    product('botanical', '植萃舒缓按摩膏', '质地柔润', 600, 8, 'face-massage-botanical', ['redness'], ['dry', 'mixed']),
    product('hydrating', '补水按摩乳', '清爽保湿', 900, 10, 'face-massage-hydrating', ['hydration'], ['oily', 'mixed']),
    product('nourishing', '柔润按摩霜', '适合偏干肤质', 1200, 12, 'face-massage-nourishing', ['hydration'], ['dry']),
    product('light', '轻盈按摩凝露', '偏好清爽质地时可选', 800, 8, 'face-massage-light', ['hydration'], ['oily', 'mixed'])
  ]),
  step('face-deep-clean', '深层清洁', '依据肤质选择本次使用的清洁产品。', [
    product('mild', '温和导出液', '温和清洁', 1200, 6, 'face-deep-clean-mild', ['cleanse', 'pore'], ['normal', 'mixed']),
    product('clay', '矿物净肤泥膜', '适合油性肤质', 1800, 8, 'face-deep-clean-clay', ['acne', 'cleanse', 'pore'], ['oily', 'mixed']),
    product('soft', '柔润清洁凝露', '适合偏干肤质', 1600, 8, 'face-deep-clean-soft', ['hydration'], ['dry'])
  ]),
  step('face-serum', '精华导入', '选择本次使用的保湿或舒缓精华。', [
    product('hyaluronic', '小分子玻尿酸', '补水保湿', 3800, 8, 'face-serum-hyaluronic', ['hydration'], ['dry', 'mixed']),
    product('ceramide', '神经酰胺精华', '偏干肤质可选', 4800, 10, 'face-serum-ceramide', ['firming', 'hydration'], ['dry']),
    product('soothing', '舒缓保湿精华', '质地轻盈', 4200, 8, 'face-serum-soothing', ['redness', 'hydration'], ['dry', 'mixed'])
  ]),
  step('face-device', '仪器', '选择本次护理搭配的仪器项目。', [
    product('bubble', '小气泡深层清洁仪', '局部清洁', 8800, 15, 'device-bubble', ['cleanse', 'pore'], ['oily', 'mixed']),
    product('firm', '射频紧致仪', '面部紧致护理', 16800, 20, 'device-firm', ['firming'], ['dry', 'normal'])
  ]),
  step('face-firm', '抗衰', '可按护理偏好选择面部或眼周产品。', [
    product('peptide', '多肽紧致精华', '面部护理', 5800, 8, 'face-firm-peptide', ['firming'], ['dry', 'normal']),
    product('eye', '眼周润护精华', '眼周护理', 6800, 8, 'face-firm-eye', ['firming', 'hydration'], ['dry', 'normal']),
    product('firming', '柔润紧致面霜', '偏干肤质可选', 7800, 10, 'face-firm-firming', ['firming', 'hydration'], ['dry'])
  ]),
  step('face-mask', '面膜', '用面膜完成最后一步护理。', [
    product('soothing', '舒缓修护面膜', '保湿舒缓', 2800, 15, 'face-mask-soothing', ['redness', 'firming'], ['dry', 'mixed']),
    product('moisture', '水润保湿面膜', '清爽补水', 3800, 15, 'face-mask-moisture', ['hydration'], ['oily', 'mixed']),
    product('silk', '丝润滋养面膜', '适合偏干肤质', 4800, 15, 'face-mask-silk', ['hydration'], ['dry'])
  ])
];

const bodySteps = [
  step('body-clean', '身体清洁', '选择适合本次护理的清洁产品。', [
    product('gel', '温和净肤凝露', '轻盈清洁', 1800, 5, 'body-clean-gel', ['cleanse'], ['oily', 'mixed']),
    product('cream', '柔润净肤乳', '柔润清洁', 2400, 5, 'body-clean-cream', ['hydration', 'cleanse'], ['dry'])
  ]),
  step('body-massage', '手法按摩', '选择本次按摩搭配的产品。', [
    product('oil', '植萃按摩油', '适合背部放松', 6800, 25, 'body-massage-oil', ['hydration'], ['dry']),
    product('cream', '舒缓按摩膏', '清爽柔润', 7800, 30, 'body-massage-cream', ['redness'], ['dry', 'mixed'])
  ]),
  step('body-device', '仪器', '按本次护理部位选择仪器项目。', [
    product('shoulder', '肩颈仪器护理', '肩颈护理', 9800, 15, 'body-device-shoulder'),
    product('back', '背部仪器护理', '背部护理', 12800, 20, 'body-device-back')
  ]),
  step('body-moisture', '润肤', '用身体乳完成收尾护理。', [
    product('light', '清润身体乳', '清爽保湿', 1800, 5, 'body-moisture-light', ['hydration'], ['oily', 'mixed']),
    product('rich', '柔润身体霜', '滋润保湿', 2800, 5, 'body-moisture-rich', ['hydration'], ['dry'])
  ])
];

const projects = [
  {
    id: 'face-basic', categoryId: 'face', direction: '基础护理', name: '面部基础护理',
    headline: '日常保养 · 7 道工序', blurb: '补水、舒缓、维持状态\n适合日常的常规保养',
    description: '七道工序逐一配齐，每一步用什么、多少钱，都在眼前。',
    cover: 'face-basic.jpg', hero: 'face-project.jpg', needScan: true, steps: facialSteps
  },
  {
    id: 'face-care', categoryId: 'face', direction: '调理 · 问题肌', name: '面部问题肌调理',
    headline: '痘痘 / 毛孔 / 色斑 / 泛红 · 含仪器', blurb: '按面部状态选择护理搭配\n可以先了解面部检测',
    description: '围绕当下的皮肤状态搭配清洁、精华、仪器和舒缓护理。',
    cover: 'face-care.jpg', hero: 'face-care.jpg', needScan: true, guideFirst: true, steps: facialSteps
  },
  {
    id: 'body-basic', categoryId: 'body', direction: '基础护理', name: '身体基础护理',
    headline: '日常放松 · 3 道工序', blurb: '清洁、按摩与润肤\n适合日常身体保养',
    description: '选择清洁、手法按摩与润肤产品，搭配本次的身体护理。',
    cover: 'body.jpg', hero: 'body.jpg', needScan: false, steps: [bodySteps[0], bodySteps[1], bodySteps[3]]
  },
  {
    id: 'body-care', categoryId: 'body', direction: '调理 · 特色护理', name: '身体特色调理',
    headline: '手法按摩 + 仪器护理', blurb: '可按肩颈或背部搭配\n选配工序与用料',
    description: '在基础手法上加入仪器护理，按本次需求选择搭配。',
    cover: 'splash.jpg', hero: 'splash.jpg', needScan: false, steps: bodySteps
  }
].map((project) => ({
  ...project,
  cover: photoRoot + project.cover,
  hero: photoRoot + project.hero
}));

module.exports = { home, categories, projects };
