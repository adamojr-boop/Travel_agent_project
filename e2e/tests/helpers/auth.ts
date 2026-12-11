import { Page, test } from '@playwright/test';
import fs from 'fs';
import path from 'path';

const inviteCode = process.env.REGISTRATION_INVITE_CODE || '';
const sharedPassword = 'PasswordSicura123!';
const authFile = path.join(process.cwd(), '.auth-user.json');

type TestUser = { name: string; password: string };

function readSavedUser(): TestUser | null {
  try {
    if (!fs.existsSync(authFile)) return null;
    const raw = fs.readFileSync(authFile, 'utf8');
    const parsed = JSON.parse(raw);
    if (parsed?.name && parsed?.password) return parsed;
    return null;
  } catch {
    return null;
  }
}

function saveUser(user: TestUser): void {
  fs.writeFileSync(authFile, JSON.stringify(user, null, 2), 'utf8');
}

function clearSavedUser(): void {
  try {
    if (fs.existsSync(authFile)) fs.unlinkSync(authFile);
  } catch {
    // ignora
  }
}

async function tryLogin(page: Page, user: TestUser): Promise<boolean> {
  await page.goto('/login');
  await page.fill('input[name="name"]', user.name);
  await page.fill('input[name="password"]', user.password);

  const [res] = await Promise.all([
    page.waitForResponse((r) => r.url().includes('/login') && r.request().method() === 'POST', {
      timeout: 15000,
    }),
    page.click('button[type="submit"]'),
  ]);

  if (res.status() === 429) {
    test.setTimeout(90000);
    await page.waitForTimeout(65000);
    return false;
  }

  try {
    await page.waitForURL(/\/chat/, { timeout: 15000 });
    return true;
  } catch {
    return false;
  }
}

export async function ensureTestUser(page: Page): Promise<TestUser> {
  const existing = readSavedUser();

  if (existing) {
    const ok = await tryLogin(page, existing);
    if (ok) return existing;
    clearSavedUser();
  }

  for (let attempt = 1; attempt <= 2; attempt++) {
    const name = `qa_shared_${Date.now()}`;
    await page.goto('/register');
    await page.fill('#name', name);
    await page.fill('#password', sharedPassword);
    await page.fill('#password_confirmation', sharedPassword);
    await page.fill('#invite_code', inviteCode);

    const [response] = await Promise.all([
      page.waitForResponse(
        (res) => res.url().includes('/register') && res.request().method() === 'POST',
        { timeout: 20000 }
      ),
      page.click('button[type="submit"]'),
    ]);

    if (response.status() === 429 && attempt === 1) {
      test.setTimeout(90000);
      await page.waitForTimeout(65000);
      continue;
    }

    await page.waitForURL(/\/chat/, { timeout: 20000 });
    const created = { name, password: sharedPassword };
    saveUser(created);
    return created;
  }

  throw new Error('Impossibile ottenere una sessione autenticata per l’utente di test.');
}
