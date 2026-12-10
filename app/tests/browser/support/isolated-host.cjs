const dns = require('node:dns');
const { syncBuiltinESMExports } = require('node:module');

// Le client HTTP Node de Playwright doit suivre le même routage local que Chromium.
const host = process.env.BROWSER_HOST;
if (/^genesis-browser-test-\d+-\d+\.localhost$/.test(host)) {
    for (const resolver of [dns, dns.promises]) {
        const lookup = resolver.lookup.bind(resolver);
        resolver.lookup = (hostname, ...args) => lookup(hostname === host ? '127.0.0.1' : hostname, ...args);
    }
    syncBuiltinESMExports();
}
