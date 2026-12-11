import { test, expect } from '@playwright/test';

const INTERNAL_API = 'http://127.0.0.1:8002';

test.describe('Validazioni Form Auth e Protezione API Interna', () => {
  test('rifiuta password sotto i 12 caratteri in registrazione', async ({ page }) => {
    await page.goto('/register');
    await page.fill('#name', `qa_short_${Date.now()}`);
    await page.fill('#password', 'Corto123!');
    await page.fill('#password_confirmation', 'Corto123!');
    await page.fill('#invite_code', 'QUALSIASI');
    await page.click('button[type="submit"]');

    // Rimane su /register (validazione HTML5 minlength o validazione Laravel)
    await expect(page).toHaveURL(/\/register/);
  });

  test('rifiuta credenziali non valide su /login', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name="name"]', 'utente_inesistente_xyz');
    await page.fill('input[name="password"]', 'PasswordErrata123!');
    await page.click('button[type="submit"]');

    await expect(page).toHaveURL(/\/login/);
    await expect(page.locator('[role="alert"]')).toBeVisible();
  });

  test('API interna (8002) rifiuta un INTERNAL_API_TOKEN errato', async ({ request }) => {
    const response = await request.get(`${INTERNAL_API}/api/internal/health`, {
      headers: {
        Accept: 'application/json',
        Authorization: 'Bearer token_non_valido_999',
        'X-Internal-Token': 'token_non_valido_999',
      },
    });
    expect([401, 403, 404]).toContain(response.status());
  });
});
