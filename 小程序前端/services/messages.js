const { customerGet, customerPost, isPreview } = require('./session');
const { read, write } = require('./local-data');

function demoRows() {
  return read().messages.filter((row) => row.memberId === 'liwan');
}

function demoView() {
  const messages = demoRows().map(({ memberId, ...rest }) => rest);
  return { messages, unread: messages.filter((row) => !row.read).length, latest: messages.find((row) => !row.read) || null };
}

function fetchMessages() {
  if (isPreview()) return Promise.resolve(demoView());
  return customerGet('/messages');
}

function readMessage(id) {
  if (isPreview()) {
    const state = read();
    write({ ...state, messages: state.messages.map((row) => row.id === id ? { ...row, read: true } : row) });
    return Promise.resolve({ read: true });
  }
  return customerPost('/messages/' + id + '/read', {});
}

module.exports = { fetchMessages, readMessage, demoView };