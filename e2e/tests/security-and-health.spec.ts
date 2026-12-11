import { test, expect } from '@playwright/test';

const INTERNAL_API = 'http://127.0.0.1:8002';
const FASTAPI_URL = 'http://127.0.0.1:8001';

test.describe('Planner Helper - Health & Security Checks', () => {
  test('Frontend Laravel (8000) loads login or landing page', async ({ page }) => {
    const response = await page.goto('/');
    expect(response?.status()).toBeLessThan(400);
    await expect(page.locator('body')).toBeVisible();
  });

  test('Internal API (8002) rejects unauthenticated requests', async ({ request }) => {
    const response = await request.get(`${INTERNAL_API}/api/internal/health`, {
      headers: { Accept: 'application/json' },
    });
    // Deve bloccare richieste prive di INTERNAL_API_TOKEN valido (401, 403 o 404 se rotta protetta)
    expect([401, 403, 404]).toContain(response.status());
  });

  test('FastAPI backend (8001) is reachable', async ({ request }) => {
    const response = await request.get(`${FASTAPI_URL}/docs`);
    expect([200, 401, 403, 404]).toContain(response.status());
  });
});
