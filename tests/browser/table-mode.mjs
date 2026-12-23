// Browser checks for Table Mode (real DOM: dialogs, the setup picker, double-tap guards, layout widths).
// Runs against the dev server and deletes every game it creates. Screenshots go to $SHOTS (default /tmp/shots).
//
//   docker run --rm --network host -v "$PWD":/app -w /app -e SHOTS=/app/storage/shots mcr.microsoft.com/playwright:v1.63.0-noble \
//     sh -c 'cd /tmp && npm i --silent playwright@1.63.0 && cd /app && NODE_PATH=/tmp/node_modules node tests/browser/table-mode.mjs'
//
// PLAYERS=5,3 picks two free player ids (default: the first two roster buttons).
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const { chromium } = createRequire(`${process.env.NODE_PATH ?? '.'}/`)('playwright');
const base = process.env.APP_URL ?? 'http://localhost:8000';
const shots = process.env.SHOTS ?? '/tmp/shots';
const [p1, p2] = (process.env.PLAYERS ?? '').split(',').filter(Boolean);
mkdirSync(shots, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
const created = [];
const shot = (name) => page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
const gameId = () => Number(new URL(page.url()).pathname.split('/').pop());
const noSideScroll = async (label) => {
  const [sw, iw] = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
  assert.ok(sw <= iw, `${label}: page scrolls sideways (${sw} > ${iw})`);
};
const pick = (id, nth) => id ? page.locator(`[data-player="${id}"]`) : page.locator('[data-player]').nth(nth);

async function startGame(mode) {
  await page.goto(`${base}/games/create?mode=${mode}`);
  await page.locator('label.tm-choice', { hasText: 'Singles' }).click();
  const start = page.locator('[data-start]');
  assert.equal(await start.isDisabled(), true, 'Start is disabled until the lineup is valid');
  await pick(p1, 0).click();            // side A is selected first
  await pick(p2, 1).click();            // singles: the picker moves on to side B
  assert.equal(await start.isDisabled(), false, 'Start enables once each side has a player');
  await start.click();
  await page.waitForURL(/\/games\/\d+$/);
  created.push(gameId());
}

try {
  // ---- setup screen
  await page.goto(`${base}/games/create`);
  await noSideScroll('setup 390');
  await shot('01-setup-390');

  // ---- Quick Play: open table → who has solids → swap → undo
  await startGame('quick');
  await page.getByRole('heading', { name: 'Table is open' }).waitFor();
  await noSideScroll('open table');
  await shot('02-open-table-390');

  await page.locator('.tm-assign button').first().click();
  await page.getByRole('heading', { name: 'On the table' }).waitFor();
  const groups = async () => (await page.locator('.tm-card__group').allTextContents()).map((t) => t.trim().toLowerCase());
  assert.deepEqual(await groups(), ['solids', 'stripes']);
  await shot('03-assigned-390');

  // Double tap on Swap: one swap, not two.
  await Promise.all([page.waitForURL(/\/games\/\d+$/, { waitUntil: 'load' }), page.getByRole('button', { name: /Swap groups/ }).dblclick()]);
  await page.locator('.tm-notice', { hasText: 'Groups swapped.' }).waitFor();
  assert.deepEqual(await groups(), ['stripes', 'solids'], 'a double tap swaps exactly once');

  await page.getByRole('button', { name: /^\W*Undo$/ }).click();
  await page.locator('.tm-notice', { hasText: 'Last action undone.' }).waitFor();
  assert.deepEqual(await groups(), ['solids', 'stripes'], 'undo restores the groups');

  // Widths from the brief, plus bigger text: never a sideways scroll.
  for (const [w, h] of [[320, 640], [430, 932], [768, 1024], [1440, 900], [844, 390]]) {
    await page.setViewportSize({ width: w, height: h });
    await noSideScroll(`live table ${w}`);
    await shot(`04-live-${w}`);
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; document.body.style.fontSize = '34px'; });
  await noSideScroll('live table, large text');
  await shot('05-large-text-390');
  await page.reload();

  // ---- Rack over: who won? → game over → undo result
  await page.getByRole('button', { name: 'Rack over · who won?' }).click();
  const dialog = page.locator('dialog#who-won');
  await dialog.waitFor({ state: 'visible' });
  await shot('06-who-won-390');
  await dialog.locator('button[name="winner_side"][value="a"]').click();
  await page.getByText('Winner stays on').waitFor();
  await shot('07-game-over-390');
  await page.getByRole('button', { name: /Undo result/ }).click();
  await page.getByRole('heading', { name: 'On the table' }).waitFor();

  // Clean up this game.
  await page.evaluate(() => { document.querySelector('.tm-more').open = true; });
  page.once('dialog', (d) => d.accept());
  await Promise.all([page.waitForURL(/\/queue$/), page.getByRole('button', { name: 'Delete game' }).click()]);
  created.pop();

  // ---- Scorekeeper: +1 rack win with confirmation → rack 2
  await startGame('score');
  await page.locator('[data-open="win-a"]').click();
  await page.locator('dialog#win-a').waitFor({ state: 'visible' });
  await page.locator('dialog#win-a button[type="submit"]').dblclick();
  await page.getByText('Rack 2').waitFor();
  created.push(gameId());
  assert.deepEqual(await page.locator('.tm-score strong').allTextContents(), ['1', '0'], 'one rack win, even after a double tap');
  await shot('08-scorekeeper-390');

  await page.locator('[data-open="end-match"]').click();
  await page.locator('dialog#end-match button[type="submit"]').click();
  await page.waitForURL(/\/queue$/);
  created.pop();
  // ---- Queue: add one player, then remove them again
  await page.goto(`${base}/queue`);
  const first = page.locator('.tm-roster .tm-choice').first();
  const who = (await first.textContent()).trim();
  await first.click();
  await page.getByRole('button', { name: 'Add to queue' }).click();
  await page.locator('.tm-notice', { hasText: 'Added to the queue.' }).waitFor();
  await noSideScroll('queue 390');
  await shot('09-queue-390');
  await page.getByRole('button', { name: `Remove ${who} from the queue` }).click();
  await page.locator('.tm-notice', { hasText: 'Removed from the queue.' }).waitFor();

  console.log('table mode browser checks: OK');
} finally {
  // Delete anything left behind by a failed run.
  for (const id of created) {
    try {
      await page.goto(`${base}/games/${id}`);
      if (await page.locator('.tm-more').count()) {
        await page.evaluate(() => { document.querySelector('.tm-more').open = true; });
        page.once('dialog', (d) => d.accept());
        await Promise.all([page.waitForURL(/\/queue$/), page.getByRole('button', { name: 'Delete game' }).click()]);
      } else {
        console.log(`left game ${id} (not live) in place`);
      }
    } catch (err) { console.log(`could not delete game ${id}: ${err.message}`); }
  }
  await browser.close();
}
