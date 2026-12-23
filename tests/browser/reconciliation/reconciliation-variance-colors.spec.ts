import { expect, test, type APIRequestContext } from '@playwright/test';
import {
    loginAsBrowserTestUser,
    resetBrowserState,
    trackConsoleErrors,
} from '../helpers';

async function createAccount(
    request: APIRequestContext,
    name: string,
): Promise<{ id: number; name: string }> {
    const response = await request.post('/api/accounts', {
        data: {
            name,
            type: 'bank',
            primary_currency: 'CAD',
        },
    });
    expect(response.ok()).toBeTruthy();

    const payload = (await response.json()) as {
        data: { id: number; name: string };
    };

    return payload.data;
}

async function createBalance(
    request: APIRequestContext,
    accountId: number,
    period: string,
    cad: number,
): Promise<void> {
    const response = await request.post(`/api/accounts/${accountId}/balances`, {
        data: {
            period,
            recorded_balance_cad: cad,
            recorded_balance_usd: 0,
            recorded_balance_cop: 0,
        },
    });
    expect(response.ok()).toBeTruthy();
}

async function createTransaction(
    request: APIRequestContext,
    data: {
        accountId: number;
        categoryId: number;
        period: string;
        amountCad: number;
    },
): Promise<void> {
    const response = await request.post('/api/transactions', {
        data: {
            date: '2025-01-15',
            period: data.period,
            category_id: data.categoryId,
            account_id: data.accountId,
            amount_cad: data.amountCad,
            amount_usd: null,
            amount_cop: null,
        },
    });
    expect(response.ok()).toBeTruthy();
}

test.beforeAll(() => {
    resetBrowserState();
});

test('feature 169: zero variance displays in green', async ({
    page,
    request,
}) => {
    const consoleErrors = trackConsoleErrors(page);
    await loginAsBrowserTestUser(page, request);

    const categoriesResponse = await request.get('/api/categories');
    expect(categoriesResponse.ok()).toBeTruthy();
    const categories = (await categoriesResponse.json()) as {
        data: Array<{ id: number; code: string }>;
    };
    const groceries = categories.data.find((c) => c.code === 'C001');
    expect(groceries).toBeTruthy();

    // No earlier balance, so the opening is zero. One $1,000 statement and no
    // transactions leaves a $1,000 variance. A matching December balance makes
    // January's unchanged statement balance.
    const account = await createAccount(request, 'Zero Variance Account');
    await createBalance(request, account.id, '202412', 1000);
    await createBalance(request, account.id, '202501', 1000);

    await page.goto('/reconciliation');

    await page.getByLabel('Period (YYYYMM)').fill('202501');
    await page.getByRole('button', { name: 'View Reconciliation' }).click();

    const accountCard = page.locator(
        `[data-testid="account-reconciliation-${account.id}"]`,
    );
    await expect(accountCard).toBeVisible();

    // Check that variance is displayed in green
    const cadRow = accountCard.locator('[data-testid="currency-row-CAD"]');
    const varianceAmount = cadRow.locator('[data-testid="variance-amount"]');

    // Verify the variance state attribute
    await expect(varianceAmount).toHaveAttribute(
        'data-variance-state',
        'balanced',
    );

    // Take screenshot
    await page.screenshot({
        path: 'verification/test-169-variance-colors/zero-variance-green.png',
        fullPage: true,
    });

    expect(consoleErrors).toEqual([]);
});

test('feature 169: significant positive variance displays in yellow/amber', async ({
    page,
    request,
}) => {
    const consoleErrors = trackConsoleErrors(page);
    await loginAsBrowserTestUser(page, request);

    const categoriesResponse = await request.get('/api/categories');
    expect(categoriesResponse.ok()).toBeTruthy();
    const categories = (await categoriesResponse.json()) as {
        data: Array<{ id: number; code: string }>;
    };
    const groceries = categories.data.find((c) => c.code === 'C001');
    expect(groceries).toBeTruthy();

    // Opening 1,000, recorded 1,020, and a 20 expense: computed 980, variance 40.
    const account = await createAccount(request, 'Positive Variance Account');
    await createBalance(request, account.id, '202412', 1000);
    await createBalance(request, account.id, '202501', 1020);
    await createTransaction(request, {
        accountId: account.id,
        categoryId: groceries!.id,
        period: '202501',
        amountCad: 20,
    });

    await page.goto('/reconciliation');

    await page.getByLabel('Period (YYYYMM)').fill('202501');
    await page.getByRole('button', { name: 'View Reconciliation' }).click();

    const accountCard = page.locator(
        `[data-testid="account-reconciliation-${account.id}"]`,
    );
    await expect(accountCard).toBeVisible();

    // Check that variance is displayed in amber/yellow
    const cadRow = accountCard.locator('[data-testid="currency-row-CAD"]');
    const varianceAmount = cadRow.locator('[data-testid="variance-amount"]');

    // Verify the variance state attribute indicates positive significant variance
    await expect(varianceAmount).toHaveAttribute(
        'data-variance-state',
        'positive-significant',
    );

    // Take screenshot
    await page.screenshot({
        path: 'verification/test-169-variance-colors/positive-variance-amber.png',
        fullPage: true,
    });

    expect(consoleErrors).toEqual([]);
});

test('feature 169: minor variance displays in neutral/muted color', async ({
    page,
    request,
}) => {
    const consoleErrors = trackConsoleErrors(page);
    await loginAsBrowserTestUser(page, request);

    const categoriesResponse = await request.get('/api/categories');
    expect(categoriesResponse.ok()).toBeTruthy();
    const categories = (await categoriesResponse.json()) as {
        data: Array<{ id: number; code: string }>;
    };
    const groceries = categories.data.find((c) => c.code === 'C001');
    expect(groceries).toBeTruthy();

    // Opening and recorded are both 1,005. A 5 expense leaves a variance of 5.
    const account = await createAccount(request, 'Minor Variance Account');
    await createBalance(request, account.id, '202412', 1005);
    await createBalance(request, account.id, '202501', 1005);
    await createTransaction(request, {
        accountId: account.id,
        categoryId: groceries!.id,
        period: '202501',
        amountCad: 5,
    });

    await page.goto('/reconciliation');

    await page.getByLabel('Period (YYYYMM)').fill('202501');
    await page.getByRole('button', { name: 'View Reconciliation' }).click();

    const accountCard = page.locator(
        `[data-testid="account-reconciliation-${account.id}"]`,
    );
    await expect(accountCard).toBeVisible();

    // Check that variance is displayed in muted color
    const cadRow = accountCard.locator('[data-testid="currency-row-CAD"]');
    const varianceAmount = cadRow.locator('[data-testid="variance-amount"]');

    // Verify the variance state attribute indicates minor variance
    await expect(varianceAmount).toHaveAttribute(
        'data-variance-state',
        'minor',
    );

    // Take screenshot
    await page.screenshot({
        path: 'verification/test-169-variance-colors/minor-variance-neutral.png',
        fullPage: true,
    });

    expect(consoleErrors).toEqual([]);
});
