// 顾客端示例资料，用于开发者工具预览。
const member = {
  name: '李婉', level: '黄金会员', mobile: '138****6621',
  store: '糖块美学 · 岳池旗舰店', shortStore: '岳池旗舰店',
  avatar: '/assets/photos/scan-guide.jpg',
  storedCard: { balance: '3,260.00', number: 'TK-6621-0088', expires: '2028.06' },
  sessionCard: { name: '面部基础护理', remaining: 6, total: 10, purchased: '2026.09.12', expires: '2027.09' }
};

const consumption = [
  { id: 'c1', name: '面部基础护理', time: '2026-12-06 15:30', staff: '小雅', store: '岳池店', change: '扣次 1' },
  { id: 'c2', name: '小气泡深层清洁', time: '2026-11-28 10:00', staff: '小雅', store: '岳池店', change: '扣款 ¥88' },
  { id: 'c3', name: '面部基础护理', time: '2026-11-18 14:00', staff: '阿May', store: '岳池店', change: '扣次 1' },
  { id: 'c4', name: '舒缓修护面膜', time: '2026-11-18 14:00', staff: '阿May', store: '岳池店', change: '扣款 ¥28' }
];

const rewards = [
  { id: 'mask', name: '舒缓修护面膜 1 片', cost: 800, stock: 5, image: '/assets/photos/reward-mask.jpg' },
  { id: 'cleanser', name: '氨基酸洁面 30ml', cost: 1200, stock: 3, image: '/assets/photos/reward-cleanser.jpg' },
  { id: 'serum', name: '小分子精华 5ml', cost: 2000, stock: 2, image: '/assets/photos/reward-serum.jpg' },
  { id: 'scan', name: '面部检测 1 次', cost: 600, stock: 8, image: '/assets/photos/scan-guide.jpg' }
];

const reports = [
  { id: 'sample-3', date: '2026-12-08', type: '混合性偏干', water: 42, pore: '轻度', dull: '中度',
    collagen: '中等', collagenLevel: 3, textureLevel: 4, confidence: 87, issues: ['毛孔粗大 · 轻度', '黑头 · 轻度', '肤色暗沉 · 中度', '红血丝 · 轻微'],
    summary: 'T 区偏油，两颊偏干。日常护理可选择温和清洁和补水舒缓。',
    advice: '清洁选温和型，深层清洁时避开两颊，可搭配补水和舒缓护理。' },
  { id: 'sample-2', date: '2026-09-12', type: '混合性偏干', water: 38, pore: '中度', dull: '中度',
    collagen: '中等', collagenLevel: 3, textureLevel: 3, confidence: 85, issues: ['毛孔粗大 · 中度', '肤色暗沉 · 中度', '红血丝 · 轻微'],
    summary: '两颊偏干，T 区较容易出油。',
    advice: '日常护理可从补水保湿开始，根据肤感调整清洁方式。' },
  { id: 'sample-1', date: '2026-05-20', type: '油性', water: 51, pore: '中度', dull: '轻度',
    collagen: '中等', collagenLevel: 3, textureLevel: 3, confidence: 84, issues: ['毛孔粗大 · 中度', '肤色暗沉 · 轻度'],
    summary: 'T 区与面颊均有出油迹象。',
    advice: '选择清爽质地，保持温和清洁。' }
];

module.exports = { member, consumption, rewards, reports };
