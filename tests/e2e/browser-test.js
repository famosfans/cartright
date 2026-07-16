/**
 * Drives a REAL Chromium browser through the storefront so beacon.js actually executes:
 *   1. open the product page  → beacon.js sets cartright_sid, posts /token + /beacon(pageview)
 *   2. move the mouse         → beacon.js posts /beacon(interaction)
 *   3. click "Add to cart"    → woocommerce_add_to_cart fires → classifier runs
 *
 * The server should classify this session VERIFIED. A separate curl-direct add-to-cart
 * (done by run.sh, no JS) should classify SUSPICIOUS. run.sh asserts both against the DB.
 */
const { chromium } = require('playwright');

(async () => {
  const base = process.env.BASE || 'http://web';
  const productId = process.env.PRODUCT_ID;
  if (!productId) {
    console.error('PRODUCT_ID not set');
    process.exit(2);
  }

  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const ctx = await browser.newContext(); // fresh cookie jar = one clean session
  const page = await ctx.newPage();

  page.on('console', (m) => console.log('  [page]', m.text()));

  const url = process.env.PRODUCT_URL || (base + '/?post_type=product&p=' + productId);
  console.log('goto', url);
  await page.goto(url, { waitUntil: 'load', timeout: 30000 });

  // Genuine human interaction — triggers the interaction beacon.
  await page.mouse.move(120, 140);
  await page.mouse.move(260, 300);
  await page.mouse.wheel(0, 200);

  // Give beacon.js time to POST /token + /beacon(pageview,interaction) and to age dwell.
  await page.waitForTimeout(2500);

  const btn = 'button.single_add_to_cart_button, button[name="add-to-cart"], .single_add_to_cart_button';
  await page.waitForSelector(btn, { timeout: 15000 });
  console.log('clicking add-to-cart');
  await Promise.all([
    page.waitForLoadState('load'),
    page.click(btn),
  ]);

  await page.waitForTimeout(1500);
  const cookies = await ctx.cookies();
  const sid = (cookies.find((c) => c.name === 'cartright_sid') || {}).value || '(none)';
  console.log('BROWSER_SESSION cartright_sid=' + sid);

  await browser.close();
  console.log('BROWSER_DONE');
})().catch((e) => {
  console.error('BROWSER_ERROR', e.message);
  process.exit(1);
});
