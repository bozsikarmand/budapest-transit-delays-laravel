// Accessibility audit of every Budapest Transit Delays page with axe-core (WCAG 2.2 A/AA).
//
//   BASE_URL=https://kesesfigyelo-laravel.armands.dev node audit.mjs baseline
//   BASE_URL=http://localhost:8000 node audit.mjs after
//
// Writes reports/<label>.json and prints a summary; exits 1 if any critical or
// serious violation remains (so CI can use it as a gate).

import { mkdir, writeFile } from 'node:fs/promises';
import AxeBuilder from '@axe-core/playwright';
import { chromium } from 'playwright';

const BASE = (process.env.BASE_URL || 'http://localhost:8000').replace(/\/$/, '');
const LABEL = process.argv[2] || 'run';
const PAGES = [
  ['/', 'Áttekintő'],
  ['/route', 'Vonal részletesen'],
  ['/map', 'Térkép'],
  ['/compare', 'Összehasonlítás'],
  ['/calendar', 'Naptár'],
  ['/analysis', 'Elemzés'],
  ['/data-quality', 'Adatminőség'],
  ['/three-days', '3 nap egyben'],
  ['/features', 'Funkciók'],
];
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

const browser = await chromium.launch();
const results = [];
for (const [path, title] of PAGES) {
  for (const theme of ['light', 'dark']) {
    const context = await browser.newContext({ colorScheme: theme, reducedMotion: 'reduce' });
    const page = await context.newPage();
    await page.goto(BASE + path, { waitUntil: 'networkidle', timeout: 60_000 });
    await page.waitForTimeout(1500); // charts and the map render after load
    const r = await new AxeBuilder({ page }).withTags(TAGS).analyze();
    results.push({
      path, title, theme,
      violations: r.violations.map((v) => ({
        id: v.id, impact: v.impact, help: v.help, wcag: v.tags.filter((t) => t.startsWith('wcag')),
        nodes: v.nodes.length, sample: v.nodes.slice(0, 3).map((n) => n.target.join(' ')),
      })),
      passes: r.passes.length,
      incomplete: r.incomplete.map((v) => v.id),
    });
    await context.close();
  }
}
await browser.close();

await mkdir(new URL('./reports/', import.meta.url), { recursive: true });
await writeFile(new URL(`./reports/${LABEL}.json`, import.meta.url),
  JSON.stringify({ base: BASE, label: LABEL, at: new Date().toISOString(), tags: TAGS, results }, null, 1));

const byImpact = { critical: 0, serious: 0, moderate: 0, minor: 0 };
const byRule = new Map();
for (const r of results) {
  for (const v of r.violations) {
    byImpact[v.impact] = (byImpact[v.impact] || 0) + v.nodes;
    const cur = byRule.get(v.id) || { impact: v.impact, help: v.help, nodes: 0, pages: new Set() };
    cur.nodes += v.nodes; cur.pages.add(`${r.path} (${r.theme})`);
    byRule.set(v.id, cur);
  }
}
console.log(`\n${LABEL}: ${BASE}`);
console.log('elements by impact:', byImpact);
for (const [id, v] of [...byRule].sort((a, b) => b[1].nodes - a[1].nodes)) {
  console.log(`  ${v.impact.padEnd(9)} ${id.padEnd(28)} ${String(v.nodes).padStart(4)} elem, ${v.pages.size} oldal  – ${v.help}`);
}
process.exit(byImpact.critical + byImpact.serious > 0 ? 1 : 0);
