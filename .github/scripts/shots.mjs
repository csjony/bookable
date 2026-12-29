// Drives the demo like Maya (a team member) and Sam (the office manager) and saves the screenshots.
// Usage: node shots.mjs <app-url> <out-dir>
import { chromium } from 'playwright';

const [base, out] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 940 }, deviceScaleFactor: 2, timezoneId: 'Europe/Berlin' });
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
const shot = (name) => page.screenshot({ path: `${out}/${name}.png` });
const go = async (hash, heading) => {
  await page.goto(`${base}#/${hash}`);
  await page.getByRole('heading', { name: heading, exact: true }).waitFor();
  await page.waitForTimeout(300);
};

await page.goto(base);
await page.getByRole('button', { name: /Maya Patel/ }).waitFor();
await shot('sign-in');
await page.getByRole('button', { name: /Maya Patel/ }).click();
await page.getByRole('heading', { name: /^Good (morning|afternoon|evening), Maya$/ }).waitFor();
await page.locator('.list .item').first().waitFor();
await shot('today');

await go('rooms', 'Rooms');
await page.locator('.blk').first().waitFor();
await shot('rooms');

await go('desks', 'Desks');
await page.locator('.desk').first().waitFor();
await shot('desks');

await go('find', 'Find a room');
await page.locator('#find-out .result, #find-out .panel').first().waitFor();
await shot('find');

// Ask for more people than the room holds: the rules refuse it, with the reason.
const book = page.locator('[data-book], [data-later]').first();
if (await book.count()) {
  await book.click();
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('What for').fill('Team lunch');
  await dialog.getByLabel('People').fill('40');
  await dialog.getByRole('button', { name: 'Book', exact: true }).click();
  await page.locator('#book-errors .note').waitFor();
  await shot('booking-rules');
  await page.keyboard.press('Escape');
}

await go('mine', 'My bookings');
await shot('my-bookings');

await page.getByTitle('Sign out').click();
await page.getByRole('button', { name: /Sam Okoye/ }).click();
// Everyone lands on Today; the office manager's Insights are one click away.
// Wait for the signed-in menu (not just any heading: the sign-in page has one too), then open Insights.
await page.locator('#nav-insights').waitFor();
await page.locator('#nav-insights').click();
await page.getByRole('heading', { name: 'How the office is used' }).waitFor();
await page.waitForTimeout(300);
await shot('insights');

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
