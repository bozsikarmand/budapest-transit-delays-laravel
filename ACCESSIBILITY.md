**English** · [Magyar](ACCESSIBILITY.hu.md)

# Accessibility

The aim of Budapest Transit Delays is that everyone can use it: with a keyboard, a screen reader, magnification, in the dark theme and with the reduced motion setting. The target level is **WCAG 2.2 AA**.

## What we do for it

- **Automatic checks on every change:**
  - `tests/a11y/audit.mjs`: axe-core, all 9 pages, light and dark theme;
  - `tests/a11y/keyboard.mjs`: focus management and keyboard use.
  - Both run in CI; a serious error stops the build.
- **All data is also available as text:** an expandable data table under the charts, and per-stop and per-route tables under the map.
- **Fully usable with a keyboard:**
  - skip link to the content;
  - clearly visible focus;
  - the AI assistant dialog keeps the focus and closes on Escape.
- **Status is not shown by colour alone:** the delay category also appears as text.
- **The user is not disturbed by timing:**
  - a visible page does not reload automatically, because that would interrupt the screen reader; on the home page a "Refresh" link shows the time of the data;
  - with the reduced motion setting there is no animation.

The detailed audit, the baseline and the list of fixes: [docs/a11y/baseline.md](docs/a11y/baseline.md).

## Running locally

```bash
docker compose up -d --build
cd tests/a11y && npm install --no-package-lock
BASE_URL=http://localhost:8000 node audit.mjs after
BASE_URL=http://localhost:8000 node keyboard.mjs
```

## Known limitations

- The base map tiles (OpenStreetMap, Esri) come from external services; we cannot control their labels.
- Zooming and panning the map is more convenient with a mouse. All data shown there is also available in the tables under the map.

## Feedback

If you run into a barrier, please report it in a GitLab or GitHub issue. I try to fix it quickly.
