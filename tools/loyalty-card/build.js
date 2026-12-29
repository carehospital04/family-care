// Draws the two sides of the loyalty card (card.html) into assets/img/loyalty/. Needs Playwright with Chromium.
const { chromium } = require('playwright');
const path = require('path');
(async () => {
  const out = path.join(__dirname, '../../assets/img/loyalty');
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1712, height: 2160 } });
  await p.goto('file://' + path.join(__dirname, 'card.html'));
  await p.evaluate(() => document.fonts.ready);
  for (const side of ['front', 'back']) await p.locator('#' + side).screenshot({ path: `${out}/${side}.jpg`, type: 'jpeg', quality: 93 });
  // The small one for My account: front.jpg at 856 × 540 as front-small.webp
  await b.close();
})();
