import { test, expect } from '@playwright/test';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';

test.describe('Isolamento Reale tra Utente A e Utente B', () => {
  test('Utente B non può eliminare una conversazione creata da Utente A', async ({ browser }) => {
    test.skip(!inviteCode, 'REGISTRATION_INVITE_CODE non impostato in frontend/.env');

    const stamp = Date.now();
    const userA = `qa_user_a_${stamp}`;
    const userB = `qa_user_b_${stamp}`;
    const password = 'PasswordSicura123!';

    // 1. Contesto Utente A: registra e crea/rinomina una conversazione
    const contextA = await browser.newContext({ baseURL: 'http://127.0.0.1:8000' });
    const pageA = await contextA.newPage();

    await pageA.goto('/register');
    await pageA.fill('#name', userA);
    await pageA.fill('#password', password);
    await pageA.fill('#password_confirmation', password);
    await pageA.fill('#invite_code', inviteCode);
    await pageA.click('button[type="submit"]');
    await pageA.waitForURL(/\/chat/);

    // Se l'URL è già /chat/{id} o se creiamo una nuova chat per avere un ID esplicito
    await pageA.click('button[aria-label="Azioni chat"]');
    await pageA.click('button:has-text("Nuova chat")');
    await pageA.waitForTimeout(600);

    // Recupera l'ID conversazione dall'URL se presente, altrimenti dalla pagina
    const urlA = pageA.url();
    const match = urlA.match(/\/chat\/(\d+)/);
    const convIdA = match ? match[1] : null;

    // Rinomina la chat di Utente A per avere un dato riconoscibile
    await pageA.click('button[aria-label="Rinomina chat"]');
    const titleInput = pageA.locator('input[wire\\:model\\.defer="conversationTitle"]');
    await titleInput.fill(`Viaggio Privato A ${stamp}`);
    await pageA.locator('button:has(i.bi-check-lg)').click();
    await pageA.waitForTimeout(500);

    // 2. Contesto Utente B: registra un secondo account distinto
    const contextB = await browser.newContext({ baseURL: 'http://127.0.0.1:8000' });
    const pageB = await contextB.newPage();

    await pageB.goto('/register');
    await pageB.fill('#name', userB);
    await pageB.fill('#password', password);
    await pageB.fill('#password_confirmation', password);
    await pageB.fill('#invite_code', inviteCode);
    await pageB.click('button[type="submit"]');
    await pageB.waitForURL(/\/chat/);

    // Il titolo creato da Utente A non deve apparire nella UI di Utente B
    await expect(pageB.locator('body')).not.toContainText(`Viaggio Privato A ${stamp}`);

    // Se abbiamo un ID conversazione di Utente A, Utente B non deve poterla cancellare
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
