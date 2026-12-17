const { selectedStore } = require('./session');
const drafts = new Map();

function key(memberId, projectId) {
  const { miniProgram } = wx.getAccountInfoSync();
  const base = ['tangkuai-live-draft-v1', miniProgram.envVersion, memberId, projectId].join('-');
  return selectedStore() ? base + '-store-' + selectedStore() : base;
}

function readDraft(memberId, projectId) {
  const draftKey = key(memberId, projectId);
  if (drafts.has(draftKey)) return drafts.get(draftKey);
  try {
    const draft = wx.getStorageSync(draftKey);
    if (Array.isArray(draft?.choices) && draft.choices.every(id => Number.isSafeInteger(id) && id > 0)) return draft;
  } catch {
    // 存储不可用时保留当前运行内的草稿。
  }
  return { choices: [], scanId: '', scanSkipped: false };
}

function writeDraft(memberId, projectId, draft) {
  const draftKey = key(memberId, projectId);
  drafts.set(draftKey, draft);
  try {
    wx.setStorageSync(draftKey, draft);
  } catch {
    // 当前运行内仍可继续选配。
  }
}

module.exports = { readDraft, writeDraft };
