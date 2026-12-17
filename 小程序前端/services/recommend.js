// 演示轨自动推荐，规则与后端一致（业务规则 §15）：特性命中 +2、肤质匹配 +1，
// 并列第一取较高半价池随机，结果按「面诊记录+工序」固定。
const ISSUE_EFFICACY = {
  '痘痘': 'acne', '毛孔粗大': 'pore', '色斑': 'spot',
  '红血丝': 'redness', '黑头': 'cleanse', '肤色暗沉': 'brighten'
};
const SKIN_KEYS = { '干性': 'dry', '油性': 'oily', '中性': 'normal', '混合性': 'mixed', '混合性偏干': 'mixed', '混合性偏油': 'mixed' };
const picks = new Map();

function recommendProduct(products, report, cacheKey) {
  const cached = picks.get(cacheKey);
  if (cached && products.some((product) => product.id === cached)) return cached;
  const wanted = new Set();
  (report.issues || []).forEach((text) => {
    const efficacy = ISSUE_EFFICACY[String(text).split(' · ')[0]];
    if (efficacy) wanted.add(efficacy);
  });
  if (Number(report.water) < 45) wanted.add('hydration');
  if (Number(report.collagenLevel) <= 2) wanted.add('firming');
  const skin = SKIN_KEYS[report.type] || '';
  let top = 0;
  let best = [];
  products.forEach((product) => {
    let score = 2 * (product.efficacy || []).filter((key) => wanted.has(key)).length;
    if (skin && (product.skinTypes || []).includes(skin)) score += 1;
    if (score <= 0) return;
    if (score > top) { top = score; best = []; }
    if (score === top) best.push(product);
  });
  if (!best.length) return '';
  best.sort((a, b) => b.priceCents - a.priceCents);
  const pool = best.slice(0, Math.ceil(best.length / 2));
  const picked = pool[Math.floor(Math.random() * pool.length)].id;
  picks.set(cacheKey, picked);
  return picked;
}

module.exports = { recommendProduct };