import { test, expect } from '@playwright/test';

// Entities sent literally in the query string must stay inert text inside the
// switcher config. Before the fix, esc_attr() left "&quot;" alone, the browser
// decoded it to a real quote, and the injected originalName ran as HTML.
const PAYLOAD =
  '/?x=&quot;,&quot;originalName&quot;:&quot;&lt;svg/onload=alert(123)&gt;&quot;,&quot;x&quot;:&quot;Copy';

test.describe('language switcher config escaping', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('entities in the request URI cannot inject config keys or markup', async ({ page }) => {
    const dialogs: string[] = [];
    page.on('dialog', async (dialog) => {
      dialogs.push(dialog.message());
      await dialog.dismiss();
    });

    const res = await page.goto(PAYLOAD);
    expect(res?.status()).toBe(200);

    const switcher = page.locator('universally-switcher').first();
    await expect(switcher).toBeAttached();

    const raw = await switcher.getAttribute('data-config');
    const config = JSON.parse(raw ?? '{}');
    const current = config.languages.find((l: { isCurrent?: boolean }) => l.isCurrent);
    expect(current.originalName).not.toContain('<svg');
    expect(current).not.toHaveProperty('x');
    expect(current.url).toContain('originalName');

    const shadow = await switcher.evaluate((el) => el.shadowRoot?.innerHTML ?? '');
    expect(shadow).not.toContain('<svg');
    expect(dialogs).toEqual([]);
  });

  test('markup in a language name renders as text', async ({ page }) => {
    await page.goto('/');
    const switcher = page.locator('universally-switcher').first();
    await expect(switcher).toBeAttached();

    const html = await switcher.evaluate((el) => {
      const config = JSON.parse(el.getAttribute('data-config') ?? '{}');
      config.languages[0].originalName = '<b id="injected">x</b>';
      el.setAttribute('data-config', JSON.stringify(config));
      const copy = el.cloneNode() as HTMLElement;
      el.replaceWith(copy);
      return copy.shadowRoot?.innerHTML ?? '';
    });
    expect(html).not.toContain('<b id="injected">');
    expect(html).toContain('&lt;b id="injected"&gt;');
  });
});
