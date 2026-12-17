const storageKey = 'tangkuai-member-preview-v1';
const startPoints = 1280;

function read() {
  const saved = wx.getStorageSync(storageKey);
  return {
    orders: [], points: startPoints, exchanges: [], stock: {}, newReports: [],
    accounts: {}, verifications: [], followups: {}, settings: {}, earnedPoints: [], messages: [], notifyLog: {},
    visits: [], cards: [], purchases: [], cardUses: [],
    ...saved
  };
}

function write(state) {
  wx.setStorageSync(storageKey, state);
}

module.exports = { read, write, startPoints };
