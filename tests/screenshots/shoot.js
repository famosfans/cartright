/**
 * Capture real wp-admin screenshots of the Cartright dashboard for the
 * WordPress.org listing. Logs in, opens the (seeded) dashboard, hides WooCommerce admin
 * notices for clean framing, and captures three focused views:
 *   screenshot-1  hero: reconciled recovered revenue + honest cart-signal quality
 *   screenshot-2  the transparency wedge: what was filtered OUT and WHY
 *   screenshot-3  the recovery-email editor (full 3-step sequence, Pro)
 */
const { chromium } = require('playwright');

const BASE = process.env.BASE || 'http://web';
const OUT = process.env.OUT || '/test/out';
const VW = 1440;
const VH = 900;

(async () => {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const ctx = await browser.newContext({
    viewport: { width: VW, height: VH },
    deviceScaleFactor: 2, // crisp retina screenshots
  });
  const page = await ctx.newPage();

  // --- log in ---
  await page.goto(BASE + '/wp-login.php', { waitUntil: 'networkidle', timeout: 30000 });
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'admin');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.click('#wp-submit'),
  ]);

  // --- open the dashboard ---
  await page.goto(BASE + '/wp-admin/admin.php?page=cartright', {
    waitUntil: 'networkidle',
    timeout: 30000,
  });

  // hide admin notices / nags for clean framing (does not alter the plugin UI itself)
  await page.addStyleTag({
    content: `.notice, .update-nag, .updated, .woocommerce-message, .woocommerce-store-alerts,
      #wp-admin-bar-wp-logo, .notice-warning, .notice-info, .notice-success { display:none !important; }
      #wpbody-content { padding-top: 8px !important; }`,
  });
  await page.waitForTimeout(400);

  const title = await page.textContent('.wrap h1').catch(() => null);
  console.log('dashboard h1 =', (title || '').trim());

  // absolute Y of each section heading, for precise scroll framing
  const marks = await page.evaluate(() => {
    const m = {};
    document.querySelectorAll('.wrap h1, .wrap h2').forEach((el) => {
      m[el.textContent.trim()] = Math.round(el.getBoundingClientRect().top + window.scrollY);
    });
    return m;
  });
  console.log('section marks:', JSON.stringify(marks, null, 0));

  const key = (needle) =>
    Object.keys(marks).find((k) => k.toLowerCase().includes(needle.toLowerCase()));

  async function shot(name, headingNeedle, offset = 90) {
    const k = headingNeedle ? key(headingNeedle) : null;
    const y = k ? Math.max(0, marks[k] - offset) : 0;
    await page.evaluate((yy) => window.scrollTo(0, yy), y);
    await page.waitForTimeout(300);
    await page.screenshot({ path: `${OUT}/${name}.png` });
    console.log('wrote', name, 'at y=', y, k ? `(${k})` : '(top)');
  }

  // 1) hero — top of dashboard (revenue + signal quality)
  await shot('screenshot-1', null);
  // 2) transparency — the "Filtered out — and why" table
  await shot('screenshot-2', 'Filtered out');
  // 3) email editor — the recovery-email sequence
  await shot('screenshot-3', 'Recovery emails');

  // full-page reference capture (not shipped, useful for review)
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: `${OUT}/_fullpage.png`, fullPage: true });

  await browser.close();
  console.log('SHOTS_DONE');
})().catch((e) => {
  console.error('SHOTS_ERROR', e.message);
  process.exit(1);
});
