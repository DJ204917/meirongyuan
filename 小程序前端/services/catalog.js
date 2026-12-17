const demo = require('../data/demo-catalog');
const { getSettings, productKey } = require('./catalog-settings');

// 将读取入口集中在这一层，接入 P01～P04 时页面保留自己的展示逻辑。
function getCatalog() {
  return { home: demo.home, categories: demo.categories };
}

function getCategory(id) {
  return demo.categories.find((category) => category.id === id) || null;
}

function getDirections(categoryId) {
  const settings = getSettings();
  return demo.projects.filter((project) => project.categoryId === categoryId)
    .map(({ id, direction, headline, blurb, cover, guideFirst }) => ({
      id, direction, headline, blurb: settings.projects[id] || blurb, cover,
      url: (guideFirst ? '/pages/scan-guide/index?id=' : '/pages/project/index?id=') + id
    }));
}

function getProject(id) {
  const record = demo.projects.find((project) => project.id === id);
  if (!record) return null;
  const settings = getSettings();
  const { steps: original, ...project } = record;
  const steps = original.map((step, index) => configuredStep(project.id, step, index + 1, settings));
  return {
    ...project,
    description: settings.projects[id] || project.description,
    fromCents: steps.reduce((sum, step) => sum + Math.min(...step.products.map((product) => product.priceCents)), 0),
    duration: steps.every((step) => step.showDuration)
      ? steps.reduce((sum, step) => sum + step.products[0].duration, 0)
      : null,
    steps: steps.map(({ id, name, shortName, products, showDuration }, index) => ({
      id, name, shortName, no: index + 1, showDuration, productCount: products.length
    }))
  };
}

function getStep(projectId, stepNo) {
  const project = demo.projects.find((item) => item.id === projectId);
  const step = project && project.steps[stepNo - 1];
  return step ? configuredStep(projectId, step, stepNo, getSettings()) : null;
}

function configuredStep(projectId, step, no, settings) {
  return {
    ...step, no, showDuration: settings.showDuration && step.showDuration,
    products: step.products.map((product) => ({
      ...product, priceCents: settings.prices[productKey(projectId, step.id, product.id)] ?? product.priceCents
    }))
  };
}

function formatAmount(cents) {
  return (cents / 100).toFixed(cents % 100 ? 2 : 0);
}

const EFFICACY_NAMES = { hydration: '补水保湿', firming: '紧致修护', acne: '控油祛痘', pore: '毛孔护理',
  spot: '淡斑提亮', redness: '舒缓褪红', cleanse: '深层清洁', brighten: '提亮肤色' };
const SKIN_NAMES = { dry: '干性', oily: '油性', normal: '中性', mixed: '混合性' };

// 演示轨首页推荐位与门店团队：与真实轨同构，图片用包内素材。
function demoHomeExtras() {
  const picks = [
    ['face-basic', 'face-serum', 'hyaluronic'],
    ['face-basic', 'face-mask', 'soothing'],
    ['body-basic', 'body-massage', 'oil'],
    ['body-care', 'body-device', 'shoulder']
  ];
  const features = picks.map(([projectId, stepId, productId]) => {
    const project = demo.projects.find((item) => item.id === projectId);
    const step = project.steps.find((item) => item.id === stepId);
    const product = step.products.find((item) => item.id === productId);
    return {
      productId: product.id, name: product.name, image: product.image,
      price: formatAmount(product.priceCents), duration: product.duration,
      efficacy: product.efficacy.map((key) => EFFICACY_NAMES[key] || key),
      skins: product.skinTypes.map((key) => SKIN_NAMES[key] || key),
      projectId: project.id, projectName: project.name
    };
  });
  const team = [
    { userId: 'wangting', name: '王婷', roleName: '店长', intro: '统筹门店服务与品质把关', image: '/assets/photos/staff-manager.jpg' },
    { userId: 'linxiao', name: '林晓', roleName: '前台', intro: '到店接待与结算安排', image: '/assets/photos/staff-front.jpg' },
    { userId: 'xiaoya', name: '小雅', roleName: '美容师', intro: '擅长面部补水与舒缓护理', image: '/assets/photos/staff-beautician-1.jpg' },
    { userId: 'amay', name: '阿May', roleName: '美容师', intro: '擅长肩颈放松与身体调理', image: '/assets/photos/staff-beautician-2.jpg' }
  ];
  return { features, team };
}

module.exports = { getCatalog, getCategory, getDirections, getProject, getStep, formatAmount, demoHomeExtras, EFFICACY_NAMES, SKIN_NAMES };
