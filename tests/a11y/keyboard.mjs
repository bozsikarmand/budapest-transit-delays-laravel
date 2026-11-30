// Keyboard smoke test: skip link, menu, AI dialog focus handling.
//   BASE_URL=http://localhost:8000 node keyboard.mjs
import { chromium } from 'playwright';
const BASE = (process.env.BASE_URL || 'http://localhost:8000').replace(/\/$/, '');
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
const fails = [];
const check = (ok, msg) => { console.log(`${ok ? 'OK  ' : 'FAIL'} ${msg}`); if (!ok) fails.push(msg); };
const active = () => page.evaluate(() => {
  const a = document.activeElement; return a ? (a.id || a.className || a.tagName) : null;
});

await page.goto(BASE + '/', { waitUntil: 'networkidle' });
await page.keyboard.press('Tab');
check(await page.evaluate(() => document.activeElement.classList.contains('kfg-skip-link')), 'first Tab reaches the skip link');
await page.keyboard.press('Enter');
check(await active() === 'kfg-main', 'skip link moves focus to main');

const fab = page.locator('[aria-controls="kfg-ai-dialog"]');
await fab.focus();
await page.keyboard.press('Enter');
const dlg = page.locator('#kfg-ai-dialog');
check(await dlg.isVisible(), 'FAB opens the dialog');
check(await fab.getAttribute('aria-expanded') === 'true', 'FAB aria-expanded=true');
check(await page.evaluate(() => document.getElementById('kfg-ai-dialog').contains(document.activeElement)), 'focus moves into the dialog');
for (let i = 0; i < 6; i++) await page.keyboard.press('Tab');
check(await page.evaluate(() => document.getElementById('kfg-ai-dialog').contains(document.activeElement)), 'Tab stays inside the dialog');
for (let i = 0; i < 6; i++) await page.keyboard.press('Shift+Tab');
check(await page.evaluate(() => document.getElementById('kfg-ai-dialog').contains(document.activeElement)), 'Shift+Tab stays inside the dialog');
await page.keyboard.press('Escape');
check(!(await dlg.isVisible()), 'Escape closes the dialog');
check(await page.evaluate(() => document.activeElement.getAttribute('aria-controls') === 'kfg-ai-dialog'), 'focus returns to the FAB');

const tog = page.locator('[data-kfg-toggle]').first();
if (await tog.count()) {
  await tog.focus();
  await page.keyboard.press('Enter');
  const panelId = await tog.getAttribute('aria-controls');
  check(await tog.getAttribute('aria-expanded') === 'true', 'chart data button aria-expanded=true');
  check(await page.locator('#' + panelId + ' table').isVisible(), 'chart data table becomes visible');
  await page.keyboard.press('Enter');
  check(!(await page.locator('#' + panelId).isVisible()), 'second Enter hides the table');
}

await page.setViewportSize({ width: 390, height: 800 });
await page.reload({ waitUntil: 'networkidle' });
const menu = page.locator('[aria-controls="kfg-nav"]');
await menu.focus();
await page.keyboard.press('Enter');
check(await menu.getAttribute('aria-expanded') === 'true', 'menu button aria-expanded=true');
check(await page.evaluate(() => document.getElementById('kfg-nav').contains(document.activeElement)), 'focus moves into the menu');
await page.keyboard.press('Escape');
check(await menu.getAttribute('aria-expanded') === 'false', 'Escape closes the menu');
check(await page.evaluate(() => document.activeElement.getAttribute('aria-controls') === 'kfg-nav'), 'focus returns to the menu button');

await browser.close();
console.log(fails.length ? `\n${fails.length} failed` : '\nall passed');
process.exit(fails.length ? 1 : 0);
