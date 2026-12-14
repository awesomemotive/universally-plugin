import { test, expect } from '@playwright/test';

// The fixture (mu-plugins/universally-test-fixtures.php) fakes the resolve API:
// the blueprint's "hello-world" post is "hola-mundo" in es.
const mode = (value: 'on' | 'used' | 'fail' | 'off') => ({ 'X-Universally-Test-Slugs': value });

const POST_TITLE = 'Hello world!';

test.describe('translated URL slugs — switch on', () => {
  test('the translated slug serves the source post', async ({ page }) => {
    await page.setExtraHTTPHeaders(mode('on'));
    const res = await page.goto('/es/hola-mundo/');
    expect(res?.status()).toBe(200);
    expect(page.url()).toMatch(/\/es\/hola-mundo\/$/);
    await expect(page.locator('body')).toContainText(POST_TITLE);
  });

  test('the prefix-only URL 301s to the translated slug, keeping the query', async ({ request }) => {
    const res = await request.get('/es/hello-world/?ref=x', { headers: mode('on'), maxRedirects: 0 });
    expect(res.status()).toBe(301);
    expect(res.headers()['location']).toMatch(/\/es\/hola-mundo\/\?ref=x$/);
  });

  test('hreflang on the source page uses the translated path', async ({ page }) => {
    await page.setExtraHTTPHeaders(mode('on'));
    await page.goto('/hello-world/');
    await expect(page.locator('link[rel=alternate][hreflang^="es"]')).toHaveAttribute('href', /\/es\/hola-mundo\/$/);
    // Untranslated languages keep the prefix-only path. (The fixture's pt
    // entry has region "BR", so match it by URL rather than hreflang code.)
    await expect(page.locator('link[rel=alternate][hreflang][href$="/pt/hello-world/"]')).toHaveCount(1);
    await expect(page.locator('link[rel=alternate][hreflang="x-default"]')).toHaveAttribute('href', /\/hello-world\/$/);
  });

  test('hreflang on the translated page points back to the source', async ({ page }) => {
    await page.setExtraHTTPHeaders(mode('on'));
    await page.goto('/es/hola-mundo/');
    await expect(page.locator('link[rel=alternate][hreflang="x-default"]')).toHaveAttribute('href', /127\.0\.0\.1:\d+\/hello-world\/$/);
    await expect(page.locator('link[rel=alternate][hreflang^="es"]')).toHaveAttribute('href', /\/es\/hola-mundo\/$/);
  });

  test('a stored language sends the visitor straight to the translated slug', async ({ request }) => {
    await request.get('/es/hola-mundo/', { headers: mode('on') });
    const res = await request.get('/hello-world/', { headers: mode('on'), maxRedirects: 0 });
    expect(res.status()).toBe(302);
    expect(res.headers()['location']).toMatch(/\/es\/hola-mundo\/$/);
  });
});

test.describe('translated URL slugs — switch turned off', () => {
  test('an old translated URL 301s to the prefix-only form', async ({ request }) => {
    const res = await request.get('/es/hola-mundo/', { headers: mode('used'), maxRedirects: 0 });
    expect(res.status()).toBe(301);
    expect(res.headers()['location']).toMatch(/\/es\/hello-world\/$/);
  });

  test('the prefix-only URL is served as before', async ({ request }) => {
    const res = await request.get('/es/hello-world/', { headers: mode('used'), maxRedirects: 0 });
    expect(res.status()).toBe(200);
    expect(await res.text()).toContain(POST_TITLE);
  });
});

for (const value of ['off', 'fail'] as const) {
  test.describe(`translated URL slugs — ${value === 'off' ? 'API without the feature' : 'resolve failing'}`, () => {
    test('the prefix-only URL is served without a redirect', async ({ request }) => {
      const res = await request.get('/es/hello-world/', { headers: mode(value), maxRedirects: 0 });
      expect(res.status()).toBe(200);
      expect(await res.text()).toContain(POST_TITLE);
    });

    test('the translated slug is not routed', async ({ request }) => {
      const res = await request.get('/es/hola-mundo/', { headers: mode(value), maxRedirects: 0 });
      expect(res.status()).toBe(404);
    });

    test('hreflang keeps prefix-only paths', async ({ page }) => {
      await page.setExtraHTTPHeaders(mode(value));
      await page.goto('/hello-world/');
      await expect(page.locator('link[rel=alternate][hreflang^="es"]')).toHaveAttribute('href', /\/es\/hello-world\/$/);
    });
  });
}
