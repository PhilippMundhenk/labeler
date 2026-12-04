// The setup assistant (#154): a computer with a printer set up from the interface, over SSH to
// the simulated computer of tools/ssh-sim; 127.0.0.1:8631 stands in for the agent it installs.
import { test, expect, resetSetup } from './fixtures.js';
import { SETUP_PORT } from '../../playwright.config.js';

test.use({ baseURL: `http://127.0.0.1:${SETUP_PORT}` });

const dialog = (page) => page.locator('#setup-dialog');

async function setPassword(page, password = 'a good password', repeat = password) {
  await page.locator('#setup-new-password').fill(password);
  await page.locator('#setup-new-password2').fill(repeat);
  await page.locator('#setup-password button[type="submit"]').click();
}

async function connect(page, host, password) {
  await page.locator('#setup-host').fill(host);
  await page.locator('#setup-user').fill('pi');
  await page.locator('#setup-pass').fill(password);
  await page.locator('#setup-connect-go').click();
}

test('first run: a password, the computer, its printers, then everything is as it should be', async ({ page }) => {
  resetSetup();
  await page.goto('/');
  await expect(page.locator('#setup-notice')).toBeVisible();
  await page.locator('#setup-notice').click();
  await expect(page.locator('#setup-password')).toBeVisible();
  await setPassword(page);
  await expect(page.locator('#setup-connect')).toBeVisible(); // no computers yet

  await connect(page, '127.0.0.1', 'raspberry');
  await expect(page.locator('#setup-fingerprint')).toBeVisible();
  await expect(page.locator('#setup-fingerprint-value')).toHaveText(/^SHA256:\S+ \(ED25519\)$/);
  await page.locator('#setup-connect-go').click(); // trust it and connect
  await expect(page.locator('#setup-plan')).toBeVisible();
  await expect(page.locator('#setup-facts')).toContainText('PT-P700 (A1B2)');
  await expect(page.locator('#setup-plan input[value="ptouch"]')).toBeChecked();
  await expect(page.locator('#setup-actions')).toContainText('Install the printer agent');
  await expect(page.locator('#setup-sudo')).toBeHidden(); // sudo without a password there

  await page.locator('#setup-plan input[value="ql"]').check();
  await expect(page.locator('#setup-actions')).toContainText('Set up Brother QL printers');
  await page.locator('#setup-apply').click();
  await expect(page.locator('#setup-run-state')).toContainText('Done: P-touch on 127.0.0.1, Brother QL on 127.0.0.1', { timeout: 20000 });
  await expect(page.locator('#setup-log')).toContainText('The printer agent answers.');
  await expect(page.locator('#setup-log')).not.toContainText('TOKEN');
  await page.locator('#setup-done').click();
  await expect(dialog(page)).toBeHidden();
  await expect(page.locator('#printer-pick option')).toHaveCount(2);

  // later: check again, forget
  await page.locator('#status').click();
  await page.locator('#setup-open').click();
  await expect(page.locator('#setup-host-list li')).toHaveCount(1);
  await expect(page.locator('#setup-host-list')).toContainText('127.0.0.1 · P-touch, Brother QL');
  await page.locator('[data-check="0"]').click();
  await expect(page.locator('#setup-actions')).toHaveText('Everything is set up as it should be.');
  await expect(page.locator('#setup-apply')).toHaveText('Set up again');
  await page.locator('#setup-plan [data-setup-back]').click();
  await page.locator('[data-forget="0"]').click();
  await expect(page.locator('#setup-connect')).toBeVisible();
  await page.locator('#setup-close').click();
  await expect(dialog(page)).toBeHidden();
});

test('mistakes are explained: passwords, hosts, sudo', async ({ page }) => {
  test.setTimeout(90000);
  resetSetup({ sudo: 'password', usb: [] });
  await page.goto('/');
  await page.locator('#setup-notice').click();
  await setPassword(page, 'a good password', 'another one');
  await expect(page.locator('#setup-error')).toHaveText('The two passwords are not the same');
  await setPassword(page);
  await connect(page, 'nowhere', 'raspberry');
  await expect(page.locator('#setup-error')).toContainText('no SSH server answers at nowhere');
  // without computers yet, back is the empty form again
  await page.locator('#setup-connect [data-setup-back]').click();
  await expect(page.locator('#setup-connect')).toBeVisible();
  await expect(page.locator('#setup-host')).toHaveValue('');

  await connect(page, '127.0.0.1', 'wrong');
  await page.locator('#setup-connect-go').click(); // trust it
  await expect(page.locator('#setup-error')).toHaveText('The user name or password was not accepted.');
  await page.locator('#setup-pass').fill('raspberry');
  await page.locator('#setup-connect-go').click(); // the key is known now: no fingerprint again
  await expect(page.locator('#setup-plan')).toBeVisible();
  await expect(page.locator('#setup-facts')).toContainText('none found');
  await expect(page.locator('#setup-sudo')).toBeVisible();
  await expect(page.locator('#setup-sudo-pass')).toHaveValue('raspberry');
  await page.locator('#setup-sudo-pass').fill('wrong');
  await page.locator('#setup-apply').click();
  await expect(page.locator('#setup-run-state')).toHaveText('It did not work: sudo needs the password of that user: enter it and try again', { timeout: 20000 });
  await page.locator('#setup-done').click();
  await expect(dialog(page)).toBeHidden();
});
