**English** · [Magyar](baseline.hu.md)

# Accessibility audit: baseline and fixes

Goal: WCAG 2.2 AA conformance on all 9 pages, in light and dark theme.
Tool: axe-core 4.10 with Playwright (`tests/a11y/audit.mjs`), with the `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa` and `wcag22aa` rule sets, with the reduced motion setting.

## Baseline (2026-11-30)

**Live site** (kesesfigyelo-laravel.armands.dev, with real data), 9 pages, 2 themes:

| Rule | WCAG | Impact | Affected elements | Pages |
|---|---|---|---|---|
| `target-size` | 2.5.8 | serious | 1076 | map |
| `color-contrast` | 1.4.3 | serious | 46 | all 9 |
| `scrollable-region-focusable` | 2.1.1 | serious | 4 | 2 |

**Local instance without data:** 40 contrast errors and 2 scrollable regions.

Automatic measurement only sees part of the problems. The code review found further issues:

- There was no skip link and no consistent, clearly visible focus indicator (2.4.1, 2.4.7).
- The navigation did not indicate the current page (`aria-current`), and the mobile menu button did not indicate the open state (`aria-expanded`).
- The screen reader read out the emoji icons.
- The AI assistant dialog lacked the dialog role and a title; focus did not move into it, did not stay in it, and did not return on closing. The screen reader did not announce the replies, and the input field had no label.
- The home page reloaded itself every 60 seconds, even while the user was typing or the dialog was open (2.2.1).
- The uptime counter updated every 50 ms, with no way to pause it (2.2.2).
- The charts (Chart.js canvas) and the map had no text alternative (1.1.1), and the map encoded status by colour only (1.4.1).
- The route selector list loaded a new page as soon as an option was selected (3.2.2).

## Fixes

| Area | Solution | WCAG |
|---|---|---|
| Colours | New `--kfg-brand-ink` text colour (light `#0f766e`, dark `#5eead4`), darker `muted`, `ok`, `warn` in the light theme, lighter variants in the dark theme | 1.4.3 |
| Navigation | Skip link to the content, `aria-current="page"`, `aria-expanded` and `aria-controls` on the menu button, Escape with focus returned | 2.4.1, 4.1.2 |
| Focus | `:focus-visible` outline, 3 px, in the highlight colour in both themes | 2.4.7, 2.4.11 |
| Icons | All decorative emoji are `aria-hidden="true"` | 1.1.1 |
| AI dialog | `role="dialog"`, `aria-modal`, `aria-labelledby`, focus trap, Escape, focus return, `role="log"` and `aria-live="polite"` on the messages, hidden label on the input | 2.1.2, 2.4.3, 4.1.3 |
| Timing | No automatic reload on a visible page (the Orca walkthrough showed that it interrupted the screen reader while reading); instead a "Refresh" link with the time of the last refresh, and a refresh when the user returns from another tab; with reduced motion the uptime updates once a second | 2.2.1, 2.2.2 |
| Tables | The scrollable table is a keyboard-reachable region, `th scope` | 2.1.1, 1.3.1 |
| Charts | `role="img"` with a description, and an expandable data table under every chart | 1.1.1 |
| Map | 24 × 24 px vehicle markers; stops and vehicles are also available in a text table, the status is also given in words; the thousands of markers are not in the tab order | 1.1.1, 1.4.1, 2.5.8 |
| Forms | Route selection is started with a separate button | 3.2.2 |
| Motion | With `prefers-reduced-motion` there are no animations or transitions | 2.3.3 |

## Result

| | Before | After |
|---|---|---|
| Serious axe errors, live site (with real data) | 1126 | 0 |
| Serious axe errors, local instance without data | 42 | 0 |
| Keyboard checks (`tests/a11y/keyboard.mjs`) | | 13 / 13 |

The live measurement was taken on 2026-11-30, on all 9 pages, in both themes, with 702 vehicles and 552 stops on the map (`tests/a11y/reports/live-after.json`). The first live measurement still flagged the calendar table; this was fixed separately.

**Lighthouse 12** (accessibility category, light theme):

| Page | Before | After |
|---|---|---|
| `/elemzes` | 95 (colour contrast) | 100 |
| the other 8 pages | 100 | 100 |

Lighthouse only measures the default light theme and does not score target size. That is why it gave 100 almost everywhere even before the fixes, while axe found more than a thousand serious errors in the dark theme and on the map. So the basis of the measurement is the axe audit covering both themes; Lighthouse is only a supplement.

## Manual walkthrough with the Orca screen reader (Ubuntu, Chrome)

The automatic tests were followed by a manual walkthrough. It found four problems that none of the scanners reported:

| Problem | Fix |
|---|---|
| The per-minute reload of the home page interrupted Orca while reading (white flash, reading stopped). | No automatic reload on a visible page; a "Refresh" link with the time of the data. |
| The number cards were read as one block of text, every label twice; the uptime changing every 50 ms disturbed reading. | List and headings; the start time is read instead of the uptime. |
| It read out the decorative icons and the long decimal numbers literally. | Icons `aria-hidden`, numbers to one decimal place. |
| It did not read the charts, and did not open the expandable data table. | Text summary per data series (minimum, maximum, last value); a button with `aria-expanded` state opens the data table. |

After the fixes the user confirmed that Orca reads the home page through, reads the chart summaries, and that the tables can be expanded and navigated.

## Regression protection

`.github/workflows/ci.yml` starts the application in Docker on every push and runs the axe audit and the keyboard test against it. On a critical or serious error the build fails.
