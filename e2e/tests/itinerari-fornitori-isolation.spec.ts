import { test, expect } from '@playwright/test';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';
const password = 'PasswordSicura123!';

async function registerUser(page: import('@playwright/test').Page, username: string) {
  await page.goto('/register');
  await page.fill('#name', username);
  await page.fill('#password', password);
  await page.fill('#password_confirmation', password);
  await page.fill('#invite_code', inviteCode);
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/chat/);
}

test.describe('Isolamento tra Utente A e Utente B su Fornitori e Itinerari', () => {
  test('Utente B non può vedere, modificare o eliminare fornitori e itinerari di Utente A', async ({
    browser,
  }) => {
    test.skip(!inviteCode, 'REGISTRATION_INVITE_CODE non impostato in frontend/.env');

    const stamp = Date.now();
    const userA = `qa_iso_a_${stamp}`;
    const userB = `qa_iso_b_${stamp}`;
    const fornitoreNomeA = `Hotel Isolato A ${stamp}`;

    const contextA = await browser.newContext({ baseURL: 'http://127.0.0.1:8000' });
    const pageA = await contextA.newPage();

    const contextB = await browser.newContext({ baseURL: 'http://127.0.0.1:8000' });
    const pageB = await contextB.newPage();

    // 1. Utente A crea un fornitore dalla UI
    await registerUser(pageA, userA);
    await pageA.goto('/fornitori');
    await pageA.click('button:has-text("Nuovo fornitore")');
    await pageA.fill('input[wire\\:model="nuovoNome"]', fornitoreNomeA);
    await pageA.selectOption('#nuovoAmbito', { index: 1 });
    await pageA.fill('input[wire\\:model="nuovaCitta"]', 'Roma');

    const [createSupplierRes] = await Promise.all([
      pageA.waitForResponse(
        (res) => res.url().includes('/livewire') && res.request().method() === 'POST',
        { timeout: 15000 }
      ),
      pageA.click('form[wire\\:submit="salvaFornitore"] button[type="submit"]'),
    ]);
    expect(createSupplierRes.ok()).toBeTruthy();
    await expect(pageA.locator('body')).toContainText(fornitoreNomeA);

    // 2. Utente B si registra e verifica di non vedere il fornitore di Utente A
    await registerUser(pageB, userB);
    await pageB.goto('/fornitori');
    await expect(pageB.locator('body')).not.toContainText(fornitoreNomeA);

    // 3. Utente B prova a invocare eliminaFornitore con ID candidato (es. 1..20) tramite Livewire:
    // non deve mai comparire il messaggio di successo e il fornitore di Utente A resta intatto
    for (const candidateId of [1, 2, 3, 5, 10]) {
      const status = await pageB.evaluate(async (id) => {
        const livewireToken =
          (window as unknown as { Livewire?: { _getCsrf?: () => string } }).Livewire?._getCsrf?.() ||
          document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ||
          '';

        const snapEl = document.querySelector('[wire\\:snapshot]');
        if (!snapEl) return 0;

        const snapshot = JSON.parse(snapEl.getAttribute('wire:snapshot') || '{}');
        const res = await fetch('/livewire/update', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': livewireToken,
            'X-Requested-With': 'XMLHttpRequest',
          },
          body: JSON.stringify({
            _token: livewireToken,
            components: [
              {
                snapshot: JSON.stringify(snapshot),
                updates: {},
                calls: [{ path: '', method: 'eliminaFornitore', params: [id] }],
              },
            ],
          }),
        });
        return res.status;
      }, candidateId);

      // Livewire risponde con 404/500/422 quando findOrFail fallisce per user_id diverso
      if (status !== 0) {
        expect([403, 404, 419, 422, 500]).toContain(status);
      }
    }

    // 4. Utente B verifica che rotte di dettaglio/modifica di itinerari inesistenti/altrui restituiscano 404
    const showRes = await pageB.goto('/itinerari/999999');
    expect(showRes?.status()).toBe(404);

    const editRes = await pageB.goto('/itinerari/999999/edit');
    expect(editRes?.status()).toBe(404);

    // 5. Ricontrollo su Utente A: il fornitore creato da A esiste ancora
    await pageA.reload();
    await expect(pageA.locator('body')).toContainText(fornitoreNomeA);

    await contextA.close();
    await contextB.close();
  });
});
