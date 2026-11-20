import { requestBodyText } from '@/test/request';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Transactions from './transactions';

vi.mock('sonner', () => ({
    toast: {
        success: vi.fn(),
        error: vi.fn(),
    },
}));

vi.mock('@inertiajs/react', () => ({
    Head: ({ children }: { children?: React.ReactNode }) => <>{children}</>,
    Link: ({
        children,
        href,
        ...props
    }: {
        children?: React.ReactNode;
        href: string;
    }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
    usePage: () => ({
        props: {
            auth: {
                user: {
                    id: 1,
                    name: 'Test User',
                    email: 'test@example.com',
                },
            },
        },
    }),
}));

vi.mock('@/hooks/use-period', () => ({
    usePeriod: () => ({
        period: '202501',
        setPeriod: vi.fn(),
    }),
}));

const groceries = {
    id: 1,
    code: 'C001',
    name: 'Groceries',
    is_debt_category: false,
    is_income_category: false,
};

const incomeCategory = {
    id: 47,
    code: 'I01',
    name: 'Salary',
    is_debt_category: false,
    is_income_category: true,
};

const account = {
    id: 7,
    name: 'RBC Checking',
    type: 'bank',
};

const liability = {
    id: 8,
    name: 'Visa',
    type: 'liability',
};

const debitTransaction = {
    id: 123,
    date: '2025-01-15',
    period: '202501',
    category_id: groceries.id,
    account_id: liability.id,
    account: liability,
    amount_cad: 75.0,
    amount_usd: null,
    amount_cop: null,
    currency: 'CAD',
    amount: 75.0,
    comments: 'card-payment',
    is_recurring: false,
    is_credit: false,
    is_debit: true,
    is_debt_payment: false,
    debt_component: null,
    category: groceries,
};

function jsonResponse(data: unknown, init?: { ok?: boolean; status?: number }) {
    return {
        ok: init?.ok ?? true,
        status: init?.status ?? 200,
        json: async () => data,
    } as Response;
}

describe('Transactions - debit (liability reduction)', () => {
    beforeEach(() => {
        vi.clearAllMocks();

        global.fetch = vi.fn(
            async (input: RequestInfo | URL, init?: RequestInit) => {
                const url =
                    input instanceof Request ? input.url : String(input);

                if (url.startsWith('/api/categories')) {
                    return jsonResponse({
                        data: [groceries, incomeCategory],
                    });
                }

                if (url.startsWith('/api/accounts')) {
                    return jsonResponse({ data: [account, liability] });
                }

                if (url === '/api/transactions' && init?.method === 'POST') {
                    return jsonResponse(
                        {
                            data: { ...debitTransaction, id: 999 },
                            message: 'Transaction created successfully',
                        },
                        { status: 201 },
                    );
                }

                if (
                    url.startsWith('/api/transactions/') &&
                    init?.method === 'PUT'
                ) {
                    return jsonResponse({
                        data: debitTransaction,
                        message: 'Transaction updated successfully',
                    });
                }

                if (url.startsWith('/api/transactions')) {
                    return jsonResponse({
                        data: [debitTransaction],
                        links: { self: '/api/transactions' },
                        meta: { total: 1, page: 1, per_page: 50, last_page: 1 },
                    });
                }

                throw new Error(`Unexpected fetch: ${url}`);
            },
        );
    });

    it('shows a Debit badge on debit transactions', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-debit-badge-123'),
            ).toHaveTextContent('Debit');
        });
    });

    it('submits is_debit when the debit checkbox is checked', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-row-123'),
            ).toBeInTheDocument();
        });

        fireEvent.click(
            screen.getByRole('button', { name: /add transaction/i }),
        );

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-form-dialog'),
            ).toBeInTheDocument();
        });

        expect(
            screen.queryByTestId('is-debit-checkbox'),
        ).not.toBeInTheDocument();

        fireEvent.change(screen.getByTestId('transaction-date-input'), {
            target: { value: '2025-01-20' },
        });
        fireEvent.change(screen.getByTestId('transaction-period-input'), {
            target: { value: '202501' },
        });

        fireEvent.click(screen.getByTestId('transaction-category-field'));
        fireEvent.click(
            await screen.findByRole('option', { name: /Groceries/ }),
        );

        fireEvent.click(screen.getByTestId('account-field'));
        fireEvent.click(await screen.findByRole('option', { name: 'Visa' }));

        expect(screen.getByTestId('is-debit-checkbox')).toBeInTheDocument();

        fireEvent.change(screen.getByTestId('transaction-amount-input'), {
            target: { value: '75' },
        });
        fireEvent.click(screen.getByLabelText('Debit (payment / reduction)'));
        fireEvent.click(screen.getByTestId('transaction-form-submit'));

        await waitFor(() => {
            const postCall = (
                global.fetch as ReturnType<typeof vi.fn>
            ).mock.calls.find(
                ([requestUrl, init]) =>
                    String(requestUrl) === '/api/transactions' &&
                    (init as RequestInit | undefined)?.method === 'POST',
            );

            expect(postCall).toBeDefined();
            const body = JSON.parse(requestBodyText(postCall?.[1]));
            expect(body.is_debit).toBe(true);
            expect(body.is_credit).toBe(false);
            expect(body.account_id).toBe(liability.id);
            expect(body.amount_cad).toBe(75);
        });
    });

    it('hides the debit checkbox unless the account is a liability', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-row-123'),
            ).toBeInTheDocument();
        });

        fireEvent.click(
            screen.getByRole('button', { name: /add transaction/i }),
        );

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-form-dialog'),
            ).toBeInTheDocument();
        });

        expect(
            screen.queryByTestId('is-debit-checkbox'),
        ).not.toBeInTheDocument();

        fireEvent.click(screen.getByTestId('account-field'));
        fireEvent.click(
            await screen.findByRole('option', { name: 'RBC Checking' }),
        );

        expect(
            screen.queryByTestId('is-debit-checkbox'),
        ).not.toBeInTheDocument();

        fireEvent.click(screen.getByTestId('account-field'));
        fireEvent.click(await screen.findByRole('option', { name: 'Visa' }));

        expect(screen.getByTestId('is-debit-checkbox')).toBeInTheDocument();
    });

    it('clears is_debit when the account changes to an asset', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-row-123'),
            ).toBeInTheDocument();
        });

        fireEvent.click(
            screen.getByRole('button', { name: /add transaction/i }),
        );

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-form-dialog'),
            ).toBeInTheDocument();
        });

        fireEvent.change(screen.getByTestId('transaction-date-input'), {
            target: { value: '2025-01-20' },
        });
        fireEvent.change(screen.getByTestId('transaction-period-input'), {
            target: { value: '202501' },
        });
        fireEvent.click(screen.getByTestId('transaction-category-field'));
        fireEvent.click(
            await screen.findByRole('option', { name: /Groceries/ }),
        );
        fireEvent.click(screen.getByTestId('account-field'));
        fireEvent.click(await screen.findByRole('option', { name: 'Visa' }));
        fireEvent.change(screen.getByTestId('transaction-amount-input'), {
            target: { value: '40' },
        });
        fireEvent.click(screen.getByLabelText('Debit (payment / reduction)'));

        fireEvent.click(screen.getByTestId('account-field'));
        fireEvent.click(
            await screen.findByRole('option', { name: 'RBC Checking' }),
        );

        expect(
            screen.queryByTestId('is-debit-checkbox'),
        ).not.toBeInTheDocument();

        fireEvent.click(screen.getByTestId('transaction-form-submit'));

        await waitFor(() => {
            const postCall = (
                global.fetch as ReturnType<typeof vi.fn>
            ).mock.calls.find(
                ([requestUrl, init]) =>
                    String(requestUrl) === '/api/transactions' &&
                    (init as RequestInit | undefined)?.method === 'POST',
            );

            expect(postCall).toBeDefined();
            const body = JSON.parse(requestBodyText(postCall?.[1]));
            expect(body.is_debit).toBe(false);
            expect(body.account_id).toBe(account.id);
        });
    });

    it('prefills the debit checkbox when editing a debit transaction', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-row-123'),
            ).toBeInTheDocument();
        });

        fireEvent.click(screen.getAllByTestId('edit-transaction-button')[0]);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-form-dialog'),
            ).toBeInTheDocument();
        });

        expect(screen.getByTestId('is-debit-checkbox')).toHaveAttribute(
            'data-state',
            'checked',
        );
    });

    it('copies is_debit when duplicating a debit transaction', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-row-123'),
            ).toBeInTheDocument();
        });

        fireEvent.click(screen.getByTestId('duplicate-transaction-123'));

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-form-title'),
            ).toHaveTextContent('Duplicate Transaction');
        });

        expect(screen.getByTestId('is-debit-checkbox')).toHaveAttribute(
            'data-state',
            'checked',
        );

        fireEvent.click(screen.getByTestId('transaction-form-submit'));

        await waitFor(() => {
            const postCall = (
                global.fetch as ReturnType<typeof vi.fn>
            ).mock.calls.find(
                ([requestUrl, init]) =>
                    String(requestUrl) === '/api/transactions' &&
                    (init as RequestInit | undefined)?.method === 'POST',
            );

            expect(postCall).toBeDefined();
            const body = JSON.parse(requestBodyText(postCall?.[1]));
            expect(body.is_debit).toBe(true);
        });
    });

    it('hides the debit checkbox for income categories', async () => {
        render(<Transactions />);

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-row-123'),
            ).toBeInTheDocument();
        });

        fireEvent.click(
            screen.getByRole('button', { name: /add transaction/i }),
        );

        await waitFor(() => {
            expect(
                screen.getByTestId('transaction-form-dialog'),
            ).toBeInTheDocument();
        });

        fireEvent.click(screen.getByTestId('account-field'));
        fireEvent.click(await screen.findByRole('option', { name: 'Visa' }));

        expect(screen.getByTestId('is-debit-checkbox')).toBeInTheDocument();

        fireEvent.click(screen.getByTestId('transaction-category-field'));
        fireEvent.click(
            await screen.findByRole('option', { name: /I01 - Salary/ }),
        );

        await waitFor(() => {
            expect(
                screen.queryByTestId('is-debit-checkbox'),
            ).not.toBeInTheDocument();
        });
    });
});
