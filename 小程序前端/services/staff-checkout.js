const { getCatalog, getDirections, getProject } = require('./catalog');
const { getMember, currentStore } = require('./staff-store');
const { getRole, isPreview } = require('./session');

function checkoutContext(options) {
  if (getRole() !== 'staff') return options.member ? null : { scope: '', query: '' };
  if (!isPreview()) return null;
  const member = getMember(options.member);
  if (!member) return null;
  const store = currentStore();
  return { member, store, scope: 'staff-' + store.id + '-' + member.id, query: '&member=' + member.id };
}

function chooseProject(memberId) {
  if (!getMember(memberId)) return;
  const projects = getCatalog().categories.flatMap((category) => getDirections(category.id))
    .map((item) => getProject(item.id));
  wx.showActionSheet({
    itemList: projects.map((project) => project.name),
    success: ({ tapIndex }) => wx.navigateTo({
      url: '/pages/config/index?id=' + projects[tapIndex].id + '&member=' + memberId
    })
  });
}

module.exports = { checkoutContext, chooseProject };
