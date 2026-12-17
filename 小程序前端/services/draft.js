const { getProject, getStep, formatAmount } = require('./catalog');
const { getCompletedDraftOrder, newKey } = require('./member');

const customerKey = 'tangkuai-config-draft-v1';
const currentDrafts = new Map();

function loadDraft(scope) {
  const key = scope ? customerKey + '-' + scope : customerKey;
  if (currentDrafts.has(key)) return currentDrafts.get(key);
  try {
    const record = wx.getStorageSync(key);
    currentDrafts.set(key, record && Array.isArray(record.productIds) ? record : null);
  } catch {
    currentDrafts.set(key, null);
  }
  return currentDrafts.get(key);
}

function persist(draft, scope) {
  const key = scope ? customerKey + '-' + scope : customerKey;
  currentDrafts.set(key, draft);
  try {
    wx.setStorageSync(key, draft);
  } catch {
    // 存储异常时仍可完成本次会话内的选配。
  }
  return draft;
}

// 只保存项目及产品 ID。重进页面时以当前目录中的可用产品重建清单。
function getDraft(projectId, scope) {
  const saved = loadDraft(scope);
  const project = saved && getProject(saved.projectId);
  if (!project || (projectId && saved.projectId !== projectId)) return null;

  const productIds = [];
  for (const step of project.steps) {
    const productId = saved.productIds[step.no - 1];
    if (!getStep(project.id, step.no).products.some((product) => product.id === productId)) break;
    productIds.push(productId);
  }
  return { ...saved, productIds };
}

function startDraft(projectId, scanSkipped, scanId, scope, fresh = false) {
  const saved = fresh ? null : getDraft(projectId, scope);
  const draft = saved && !getCompletedDraftOrder(saved.requestId)
    ? saved : { projectId, productIds: [], scanSkipped: false, scanId: '' };
  const context = scanSkipped ? { scanSkipped: true, scanId: '' }
    : scanId ? { scanSkipped: false, scanId } : {};
  return persist({ ...draft, ...context }, scope);
}

function getCheckoutDraft(projectId, scope) {
  const draft = getDraft(projectId, scope);
  const project = draft && getProject(projectId);
  if (!project || draft.productIds.length !== project.steps.length) return null;
  return draft.requestId ? draft : persist({ ...draft, requestId: newKey() }, scope);
}

function saveSelection(projectId, stepNo, productId, scope) {
  const draft = getDraft(projectId, scope);
  const step = getStep(projectId, stepNo);
  if (!draft || !step || stepNo > draft.productIds.length + 1 ||
      !step.products.some((product) => product.id === productId)) return null;

  if (draft.productIds[stepNo - 1] === productId) return draft;

  const productIds = draft.productIds.slice(0, stepNo - 1);
  productIds.push(productId);
  return persist({ ...draft, productIds, requestId: '' }, scope);
}

function getSummary(draft) {
  const items = draft.productIds.map((productId, index) => {
    const step = getStep(draft.projectId, index + 1);
    const product = step.products.find((item) => item.id === productId);
    return {
      stepNo: step.no, stepName: step.shortName, name: product.name, priceCents: product.priceCents,
      price: formatAmount(product.priceCents), duration: step.showDuration ? product.duration : null
    };
  });
  return { items, total: formatAmount(items.reduce((sum, item) => sum + item.priceCents, 0)) };
}

module.exports = { getDraft, startDraft, getCheckoutDraft, saveSelection, getSummary };
