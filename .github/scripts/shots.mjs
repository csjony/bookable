// Drives the demo like a team member and saves the screenshots.
// Usage: node shots.mjs <app-url> <out-dir>
import { chromium } from 'playwright';

const [base, out] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 980 }, deviceScaleFactor: 2, timezoneId: 'Europe/Berlin' });
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));

await page.goto(base);
await page.screenshot({ path: `${out}/sign-in.png` });
await page.getByRole('button', { name: /Maya/ }).click();
await page.locator('.slot.busy').first().waitFor();
await page.screenshot({ path: `${out}/day.png` });

// Try to book over an existing booking: the database refuses, the app explains.
await page.locator('.slot.free').first().click();
await page.getByLabel('What for').fill('Interview');
await page.locator('#b-end').selectOption({ index: 7 });
await page.getByRole('button', { name: 'Book', exact: true }).click();
await page.locator('#b-errors li').first().waitFor();
await page.screenshot({ path: `${out}/conflict.png` });
await page.getByRole('button', { name: 'Cancel' }).click();

await page.getByRole('button', { name: 'Desks' }).click();
await page.locator('.spaces button').first().waitFor();
await page.screenshot({ path: `${out}/desks.png` });

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
