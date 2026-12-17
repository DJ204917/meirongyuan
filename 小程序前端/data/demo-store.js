const { member } = require('./demo-member');

const stores = [
  { id: 'yuechi', name: '岳池旗舰店', operator: '王婷', newMembers: 3 },
  { id: 'chengnan', name: '城南店', operator: '陈雨', newMembers: 1 }
];

const members = [
  { id: 'liwan', storeId: 'yuechi', name: member.name, mobile: member.mobile, displayId: member.mobile, tail: '6621',
    level: member.level, avatar: member.avatar, birthday: '12 月 21 日', age: 32,
    skin: ['混合性偏干', '两颊轻微泛红', '偏好温和型'], balance: 326000, sessions: 6, points: 1280,
    cardNo: member.storedCard.number, spent: 1248000, visits: 24, recent: '面部基础护理 · 小雅' },
  { id: 'zhang', storeId: 'yuechi', name: '张芷晴', mobile: '139****8042', displayId: '139****8042', tail: '8042',
    level: '银卡会员', birthday: '12 月 9 日', age: 28, skin: ['中性'],
    balance: 68000, sessions: 2, points: 420, cardNo: 'TK-8042-0137', spent: 326000, visits: 8, recent: '面部基础护理 · 小雅' },
  { id: 'chen', storeId: 'yuechi', name: '陈秀兰', mobile: '138****1185', displayId: '138****1185', tail: '1185',
    level: '黄金会员', birthday: '4 月 5 日', age: 41, skin: ['干性'],
    balance: 82000, sessions: 1, points: 660, cardNo: 'TK-1185-0275', spent: 510000, visits: 12, recent: '面部基础护理 · 小雅' },
  { id: 'wang', storeId: 'chengnan', name: '王莉', mobile: '136****3038', displayId: '136****3038', tail: '3038',
    level: '银卡会员', birthday: '5 月 8 日', age: 35, skin: ['油性'],
    balance: 46000, sessions: 0, points: 300, cardNo: 'TK-3038-0171', spent: 246000, visits: 4, recent: '身体基础护理 · 阿May' }
];

const followups = [
  { id: 'f1', memberId: 'liwan', type: 'due', tag: '护理周期', title: '面部护理 10 天周期', note: '上次做了面部基础护理，可联系顾客安排下一次护理。', staff: '小雅' },
  { id: 'f3', memberId: 'wang', type: 'due', tag: '护理周期', title: '身体护理 14 天周期', note: '顾客上次反馈肩颈紧，可询问是否需要安排身体护理。', staff: '阿May' }
];

module.exports = { stores, members, followups };
