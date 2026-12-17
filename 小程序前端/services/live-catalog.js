const demo = require('../data/demo-catalog');
const { selectedStore, customerGet, getRole, isPreview } = require('./session');
const { productImageUrl } = require('./api');

const pictures = new Map();
for (const project of demo.projects) {
  for (const step of project.steps) {
    for (const product of step.products) {
      if (product.image) pictures.set(step.id + '-' + product.id, product.image);
    }
  }
}

function catalogGet(path, data = {}) {
  const store = selectedStore();
  return customerGet(path, store ? { ...data, store_id: store } : data);
}

function isLiveCustomer() {
  return getRole() === 'customer' && !isPreview();
}

async function fetchCategory(top) {
  const data = await catalogGet('/categories', { top });
  const directions = data.categories.flatMap(category => category.projects.map(project => {
    const art = demo.projects.find(item => item.id === project.project_code);
    const fallback = demo.categories.find(item => item.id === top)?.cover || demo.home.banner;
    return {
      id: project.id, direction: category.name, headline: project.name, blurb: project.intro,
      cover: project.cover_img || category.cover_img || art?.cover || fallback,
      url: (art?.guideFirst && project.need_scan ? '/pages/scan-guide/index?id=' : '/pages/project/index?id=') + project.id,
      needScan: Boolean(project.need_scan)
    };
  }));
  const guide = directions.find(item => item.url.startsWith('/pages/scan-guide/')) || directions.find(item => item.needScan);
  return {
    category: data.category ? { id: top, name: data.category.name } : null,
    directions,
    guideUrl: guide ? '/pages/scan-guide/index?id=' + guide.id : ''
  };
}

async function fetchProject(id) {
  const { project, steps } = await catalogGet('/projects/' + encodeURIComponent(id));
  const art = demo.projects.find(item => item.id === project.project_code);
  const fallback = demo.categories[project.top - 1]?.cover || demo.home.banner;
  return {
    id: project.id, name: project.name, hero: project.cover_img || art?.hero || fallback,
    description: project.intro, duration: project.show_duration && project.duration_total > 0 ? project.duration_total : null,
    needScan: Boolean(project.need_scan), canConfigure: project.can_configure, startingPrice: project.price_from,
    steps: steps.map(step => ({ ...step, productCount: step.product_count }))
  };
}

function fetchStep(id, step, choices, scanId, candidate) {
  const query = { step, items: choices.slice(0, step - 1).join(',') };
  if (scanId) query.scan_id = scanId;
  if (candidate) query.product_id = candidate;
  return catalogGet('/projects/' + encodeURIComponent(id) + '/steps', query);
}

function stepProduct(product) {
  return {
    ...product, image: productImageUrl(product.image) || pictures.get(product.product_code) || '',
    priceCents: priceCents(product.price)
  };
}

function cartItem(item) {
  return {
    stepId: item.step_id, stepNo: item.step_no, stepName: item.step_name,
    productId: item.product_id, name: item.product_name, price: item.price,
    priceCents: priceCents(item.price), duration: item.show_duration ? item.duration : null
  };
}

function priceCents(price) {
  return Number(price.replace('.', ''));
}

module.exports = { cartItem, fetchCategory, fetchProject, fetchStep, isLiveCustomer, stepProduct };
