const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

test('Drupal Connect bridge appends the route token only to the Connect URL', () => {
  const bridge = fs.readFileSync(path.join(__dirname, '../assets/aiwc-drupal-connect.js'), 'utf8');
  const opened = [];
  const window = {
    location: { href: 'https://site.test/admin/config/needtome', origin: 'https://site.test' },
    open(url, target, features) { opened.push([url, target, features]); return 'window'; },
  };
  const tokenElement = { getAttribute: () => 'csrf-route-token' };
  const document = { querySelector: selector => selector === '[data-aiwc-connect-token]' ? tokenElement : null };
  vm.runInNewContext(bridge, { window, document, URL });

  assert.equal(window.open('/aiworker-chat/api/connect?state=abc', '_blank', 'noopener'), 'window');
  assert.deepEqual(opened[0], ['https://site.test/aiworker-chat/api/connect?state=abc&token=csrf-route-token', '_blank', 'noopener']);

  window.open('/other/path', '_self');
  assert.deepEqual(opened[1], ['/other/path', '_self', undefined]);
});
