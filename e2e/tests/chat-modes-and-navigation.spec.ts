import { test, expect } from '@playwright/test';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';

test.describe('Modalità Chat e Navigazione Sezioni', () => {
  test('permette di cambiare modalità Privato/Professionale, aprire nuova chat e navigare su Itinerari e Fornitori', async ({
    page,
  }) => {
    test.skip(!inviteCode, 'REGISTRATION_INVITE_CODE non impostato in frontend/.env');

    const username = `qa_nav_${Date.now()}`;
    const password = 'PasswordSicura123!';

    await page.goto('/register');
    await page.fill('#name', username);
    await page.fill('#password', password);
    await page.fill('#password_confirmation', password);
    await page.fill('#invite_code', inviteCode);
    await page.click('button[type="submit"]');
    await page.waitForURL(/\/chat/);

    // Cambio modalità verso Professionale e ritorno a Privato
    const btnProfessionale = page.locator('.chat-mode-option', { hasText: 'Professionale' });
    const btnPrivato = page.locator('.chat-mode-option', { hasText: 'Privato' });

    await btnProfessionale.click();
    await expect(btnProfessionale).toHaveAttribute('aria-pressed', 'true');

    await btnPrivato.click();
    await expect(btnPrivato).toHaveAttribute('aria-pressed', 'true');

    // Apertura "Nuova chat" dal menu azioni
    await page.click('button[aria-label="Azioni chat"]');
    await page.click('button:has-text("Nuova chat")');
    await page.waitForTimeout(400);
    await expect(page.locator('input.messageInput')).toBeVisible();

    // Navigazione verso Itinerari e Fornitori
    await page.goto('/itinerari');
    await expect(page).toHaveURL(/\/itinerari/);
    await expect(page.locator('body')).toBeVisible();

    await page.goto('/fornitori');
    await expect(page).toHaveURL(/\/fornitori/);
    await expect(page.locator('body')).toBeVisible();
  });
});
