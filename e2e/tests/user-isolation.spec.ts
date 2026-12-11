import { test, expect } from '@playwright/test';
import { ensureTestUser } from './helpers/auth';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';

test.describe('Isolamento tra Account', () => {
  test('un utente non autenticato viene reindirizzato al login sulle rotte protette', async ({ page }) => {
    for (const route of ['/chat', '/itinerari', '/fornitori']) {
      await page.goto(route);
      await expect(page).toHaveURL(/127\.0\.0\.1:8000\/login/);
    }
  });

  test('un utente autenticato non può cancellare una chat altrui o inesistente (ID 999999)', async ({
    page,
  }) => {
    test.skip(!inviteCode, 'REGISTRATION_INVITE_CODE non impostato in frontend/.env');

    await ensureTestUser(page);

    const deleteResult = await page.evaluate(async () => {
      const token =
        document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const res = await fetch('/chat/999999', {
        method: 'DELETE',
        headers: {
          'X-CSRF-TOKEN': token,
          'X-Requested-With': 'XMLHttpRequest',
        },
      });
      return res.status;
    });

    expect([403, 404, 419]).toContain(deleteResult);
  });
});
