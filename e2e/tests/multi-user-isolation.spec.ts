import { test, expect, Page } from '@playwright/test';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';
const password = 'PasswordSicura123!';

async function registerAccount(page: Page, username: string, code: string) {
  for (let attempt = 1; attempt <= 2; attempt++) {
    await page.goto('/register');
    await page.fill('#name', username);
    await page.fill('#password', password);
    await page.fill('#password_confirmation', password);
    await page.fill('#invite_code', code);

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

    return res;
  }

  throw new Error(`Impossibile registrare l'utente ${username}`);
}

test.describe('Isolamento Reale tra Utente A e Utente B', () => {
  test('Utente B non può eliminare una conversazione creata da Utente A', async ({ browser }) => {
    test.skip(!inviteCode, 'REGISTRATION_INVITE_CODE non impostato in frontend/.env');

    const stamp = Date.now();
    const userA = `qa_user_a_${stamp}`;
    const userB = `qa_user_b_${stamp}`;

    const contextA = await browser.newContext({ baseURL: 'http://127.0.0.1:8000' });
    const pageA = await contextA.newPage();

    await registerAccount(pageA, userA, inviteCode);
    await pageA.waitForURL(/\/chat/);

    await pageA.click('button[aria-label="Azioni chat"]');
    await pageA.click('button:has-text("Nuova chat")');
    await pageA.waitForTimeout(600);

    const urlA = pageA.url();
    const match = urlA.match(/\/chat\/(\d+)/);
    const convIdA = match ? match[1] : null;

    await pageA.click('button[aria-label="Rinomina chat"]');
    const titleInput = pageA.locator('input[wire\\:model\\.defer="conversationTitle"]');
    await titleInput.fill(`Viaggio Privato A ${stamp}`);
    await pageA.locator('button:has(i.bi-check-lg)').click();
    await pageA.waitForTimeout(500);

    const contextB = await browser.newContext({ baseURL: 'http://127.0.0.1:8000' });
    const pageB = await contextB.newPage();

    await registerAccount(pageB, userB, inviteCode);
    await pageB.waitForURL(/\/chat/);

    await expect(pageB.locator('body')).not.toContainText(`Viaggio Privato A ${stamp}`);

    if (convIdA) {
      const status = await pageB.evaluate(async (id) => {
        const token =
          document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const res = await fetch(`/chat/${id}`, {
          method: 'DELETE',
          headers: {
            'X-CSRF-TOKEN': token,
            'X-Requested-With': 'XMLHttpRequest',
          },
        });
        return res.status;
      }, convIdA);

      expect([403, 404, 419]).toContain(status);
    }

    await contextA.close();
    await contextB.close();
  });
});
