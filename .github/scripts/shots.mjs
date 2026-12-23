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

// Ask for more people than the room holds: the rules refuse it, with the reason.
const track = page.locator('.tl-track').first();
const box = await track.boundingBox();
await page.mouse.move(box.x + box.width * 0.9, box.y + box.height / 2);
await page.mouse.down();
await page.mouse.move(box.x + box.width * 0.97, box.y + box.height / 2, { steps: 5 });
await page.mouse.up();
await page.getByLabel('What for').fill('Team lunch');
await page.getByLabel('People').fill('40');
await page.getByRole('button', { name: 'Book', exact: true }).click();
await page.locator('#book-errors .note').waitFor();
await shot('booking-rules');
await page.keyboard.press('Escape');

await go('desks', 'Desks');
await page.locator('.desk').first().waitFor();
await shot('desks');

await go('find', 'Find a room');
await page.locator('#find-out .result, #find-out .panel').first().waitFor();
await shot('find');

await go('mine', 'My bookings');
await shot('my-bookings');

await page.getByTitle('Sign out').click();
await page.getByRole('button', { name: /Sam Okoye/ }).click();
await page.getByRole('heading', { name: 'How the office is used' }).waitFor();
await page.waitForTimeout(300);
await shot('insights');

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
