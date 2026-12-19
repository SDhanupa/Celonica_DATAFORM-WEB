// The sign-in return address: node scripts/check-return-address.mjs (Node 22.18 or newer)
import assert from 'node:assert/strict';
import { pack, unpack } from '../src/auth/returnAddress.ts';

const site = 'https://example.org';
for (const path of ['/ndi/area?level=gn&code=LK2206065', '/ndi/explorer/W?tab=overview&section=Location&state=a%26b', '/ndi/admin?q=%E0%B6%B8%20x+y&error=1', '/a?code=1#part']) {
  const packed = new URL(pack(path, site));
  assert.deepEqual([...packed.searchParams.keys()], ['return_query'], path);
  assert.equal(packed.pathname, new URL(path, site).pathname);
  assert.equal(unpack(packed.href), site + path);
  assert.equal(pack(packed.href, site), packed.href, 'packing twice changes nothing');
}
assert.equal(pack('/ndi', site), site + '/ndi');
assert.equal(unpack(site + '/ndi?level=gn'), null);
// What Keycloak adds after the # stays, and a hostile value cannot leave the site.
assert.equal(unpack(site + '/ndi?return_query=code%3DLK1#state=s&code=c'), site + '/ndi?code=LK1#state=s&code=c');
assert.equal(new URL(unpack(site + '/ndi?return_query=' + encodeURIComponent('//evil.test/#x'))).origin, site);
console.log('Return address: all checks passed.');
