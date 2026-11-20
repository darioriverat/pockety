import { execFileSync } from 'node:child_process';
import { expect, type APIRequestContext, type Page } from '@playwright/test';
import { exit } from 'node:process';

let isDockerEnv: boolean = true;

if (process.env.DOCKER_ENV === 'false') {
    isDockerEnv = false;
} else if (process.env.DOCKER_ENV === 'true' || process.env.DOCKER_ENV === undefined) {
    isDockerEnv = true;
} else {
    isDockerEnv = Boolean(process.env.DOCKER_ENV);
}

export interface ApiCategory {
    id: number;
    code: string;
    name: string;
    is_debt_category: boolean;
    is_income_category?: boolean;
}

export interface ApiTransaction {
    id: number;
    date: string;
    period: string;
    category_id: number;
    account_id: number | null;
    amount_cad: number | null;
    amount_usd: number | null;
    amount_cop: number | null;
    currency: 'CAD' | 'USD' | 'COP';
    amount: number;
    comments: string | null;
    is_recurring: boolean;
    is_credit: boolean;
    is_debit: boolean;
    is_debt_payment: boolean;
    debt_component: 'principal' | 'interest' | null;
    category: ApiCategory;
}

export interface TransactionPayload {
    date: string;
    period: string;
    category_id: number;
    account_id?: number | null;
    amount_cad?: number | null;
    amount_usd?: number | null;
    amount_cop?: number | null;
    comments?: string | null;
    is_recurring?: boolean;
    is_credit?: boolean;
    is_debit?: boolean;
    is_debt_payment?: boolean;
    debt_component?: 'principal' | 'interest' | null;
}

/**
 * Insert a transaction so the period picker includes this month through the
 * current month. Call it before the page that renders the picker is loaded.
 */
/**
 * Create a manual snapshot and assign it to a period for browser fixtures.
 */
export async function ensureExchangeRateForPeriod(
    request: APIRequestContext,
    period: string,
    quotes: { cadPerUsd?: number; copPerUsd?: number } = {},
): Promise<void> {
    const cadPerUsd = quotes.cadPerUsd ?? 1.36;
    const copPerUsd = quotes.copPerUsd ?? 4000;
    const year = Number(period.slice(0, 4));
    const month = Number(period.slice(4, 6));
    const rateDate = new Date(year, month, 0).toISOString().slice(0, 10);

    const snapshotResponse = await request.post(
        '/api/exchange-rate-snapshots',
        {
            data: {
                rate_date: rateDate,
                cad_per_usd: cadPerUsd,
                cop_per_usd: copPerUsd,
            },
        },
    );
    expect(snapshotResponse.ok()).toBeTruthy();
    const snapshotBody = (await snapshotResponse.json()) as {
        data: { id: number };
    };

    const assignResponse = await request.post('/api/exchange-rates', {
        data: {
            period,
            snapshot_id: snapshotBody.data.id,
        },
    });
    expect(assignResponse.ok()).toBeTruthy();
}

export async function ensureTransactionInPeriod(
    request: APIRequestContext,
    period: string,
): Promise<void> {
    const categoriesResponse = await request.get('/api/categories');
    expect(categoriesResponse.ok()).toBeTruthy();
    const body = (await categoriesResponse.json()) as { data: ApiCategory[] };
    const category =
        body.data.find((item) => item.code === 'C001') ?? body.data[0];
    expect(category).toBeTruthy();

    const response = await request.post('/api/transactions', {
        data: {
            date: `${period.slice(0, 4)}-${period.slice(4, 6)}-01`,
            period,
            category_id: category.id,
            amount_cad: 0.01,
            comments: `period-range-anchor-${period}`,
        },
    });
    expect(response.ok()).toBeTruthy();
}

export async function selectDisplayedPeriod(
    page: Page,
    label: string,
    testId = 'page-period-selector',
): Promise<void> {
    const selector = page.getByTestId(testId);
    await selector.click();
    await page.getByRole('option', { name: label, exact: true }).click();
    await expect(selector).toContainText(label);
}

export function resetBrowserState(): void {
    // php is not often available in the local environment, not to mention a full installation.
    // so we use the task command to reset the browser state.
    if (!isDockerEnv) {
        execFileSync('task', ['reset-browser-state']);
        return;
    }

    execFileSync(
        'php',
        [
            'artisan',
            'migrate:fresh',
            '--seed',
            '--seeder=BrowserTestSeeder',
            '--force',
        ],
        {
            cwd: process.cwd(),
            stdio: 'inherit',
        },
    );
    return;
}

export function trackConsoleErrors(page: Page): string[] {
    const consoleErrors: string[] = [];

    page.on('console', (message) => {
        if (message.type() === 'error') {
            const text = message.text();
            // Filter out expected HTTP validation errors (4xx responses)
            if (!text.includes('status of 4')) {
                consoleErrors.push(text);
            }
        }
    });

    return consoleErrors;
}

export async function loginAsBrowserTestUser(
    page: Page,
    request?: APIRequestContext,
): Promise<void> {
    await page.goto('/login');

    await expect(page).toHaveURL(/\/login$/);

    await page.getByLabel('Email address').fill('test@example.com');
    await page.locator('input[name="password"]').fill('password');
    await page.getByRole('button', { name: 'Log in' }).click();

    await expect(page).toHaveURL(/\/dashboard$/);

    // Playwright's request fixture does not share the page cookie jar. Financial
    // APIs require session auth, so mirror login into the API context when given.
    if (request) {
        const response = await request.get(
            '/dev/login-as-test-user?redirect=/dashboard',
        );
        expect(response.status()).toBeLessThan(400);
    }
}
