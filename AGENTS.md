# AGENTS Instructions

## Project Information

- **GitHub Repository:** https://github.com/dariorivera/pockety

## Environment Setup

Local development runs in the [pleets/devbox-station](https://github.com/pleets/devbox-station) stack.
This repo is usually located on `~/www-apps/devbox-station` on your local machine. Custom configuration can be
found in the folder `~/www-apps/devbox-station/user`.

If defaults are used, the application should be accessible at [http://dev.pockety.com:8080/](http://dev.pockety.com:8080/)
in your browser.

For more information on the stack, check the [devbox-station README](https://github.com/pleets/devbox-station#readme).
Available commands for interacting with the environments can be found in the `devbox-station` Makefile.

### Accessing the Container Shell

From this repository:

```shell
task shell
```

To login with the `root` user execute:
```shell
task shell-root
```

## Running Unit Tests

```shell
task tests
```

## Browser tests

Playwright specs live in feature folders under `tests/browser/`. Shared helpers
stay in `tests/browser/helpers.ts`. Do not add `*.spec.ts` files at the
`tests/browser/` root.

Current suites, each run as its own GitHub Actions job:

- `accounts`
- `auth`
- `budgets`
- `categories`
- `dashboard`
- `layout`
- `periods`
- `quality`
- `reconciliation`
- `reports`
- `settings`
- `styles`
- `transactions`

When creating a browser test:

1. Put the spec in the matching suite folder, for example `tests/browser/transactions/transactions.spec.ts`.
2. Import helpers with `../helpers`.
3. Call `resetBrowserState()` in `beforeAll` or `beforeEach` so the spec starts from a known database.
4. Keep the spec independent. Do not rely on data created by another spec.
5. If the feature does not fit an existing suite, add a new folder and add that folder name to the `suite` matrix in `.github/workflows/browser-tests.yml`. CI runs `npx playwright test tests/browser/<suite>` for each matrix entry.

`task browser-tests` runs the whole tree locally. Run one file with
`PLAYWRIGHT_TEST_FILE=tests/browser/categories/category-inactivate.spec.ts task browser-tests-single`.
Playwright workers stay at `1` because the suite shares one SQLite database.

