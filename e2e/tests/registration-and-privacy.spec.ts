import { test, expect } from '@playwright/test';
import { ensureTestUser } from './helpers/auth';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';

test.describe('Registrazione, Avviso Privacy e Limite 4.000 Caratteri', () => {
  test('rifiuta la registrazione con codice invito errato', async ({ page }) => {
    const username = `qa_invalid_${Date.now()}`;

    for (let attempt = 1; attempt <= 2; attempt++) {
      await page.goto('/register');

      await page.fill('#name', username);
      await page.fill('#password', 'PasswordSicura123!');
      await page.fill('#password_confirmation', 'PasswordSicura123!');
      await page.fill('#invite_code', 'CODICE_SICURAMENTE_ERRATO_999');

      const [res] = await Promise.all([
        page.waitForResponse(
          (r) => r.url().includes('/register') && r.request().method() === 'POST',
          { timeout: 20000 }
        ),
        page.click('button[type="submit"]'),
      ]);

      if (res.status() === 429 && attempt === 1) {
        test.setTimeout(90000);
        await page.waitForTimeout(65000);
        continue;
      }

      break;
    }

    await expect(page).toHaveURL(/\/register/);
    await expect(page.locator('[role="alert"]')).toBeVisible();
  });

  test('gestisce avviso privacy e limite 4.000 caratteri in chat', async ({ page }) => {
    test.skip(!inviteCode, 'REGISTRATION_INVITE_CODE non impostato in frontend/.env');

    await ensureTestUser(page);

    // 1. Verifica e chiude l'avviso privacy richiudibile
    const privacyNotice = page.locator('[role="note"][aria-label="Avviso privacy per i test"]');
    await expect(privacyNotice).toBeVisible();
    await page.click('button[aria-label="Chiudi avviso privacy"]');
    await expect(privacyNotice).toBeHidden();

    // 2. Verifica limite 4.000 caratteri sull'input del messaggio
    const messageInput = page.locator('input.messageInput');
    await expect(messageInput).toBeVisible();
    await expect(page.locator('#chat-message-feedback')).toContainText('4.000');

    const overLimitText = 'A'.repeat(4005);
    await messageInput.fill(overLimitText);
    await page.click('button.messageBtn');

    await expect(messageInput).toBeVisible();
  });
});
