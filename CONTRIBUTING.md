# Contributing to Midmar

> **بالعربية:** أهلًا بمساهماتك في «مضمار لأرشفة المراسلات». افتح Issue قبل التغييرات الكبيرة، وخلّي كل Pull Request مركزًا على موضوع واحد، ولا ترفع أي بيانات مراسلات حقيقية أو كلمات سر أو بيانات شخصية.

Thank you for helping improve Midmar, an Arabic-first correspondence archive built with Laravel and Vue.

## Before you start

- Search existing issues before opening a new one.
- Open an issue first for large features, database-schema changes, authentication changes, or changes to document-verification behavior.
- Never include real correspondence, production documents, credentials, API tokens, or personal data in issues, tests, fixtures, screenshots, or commits.

## Local setup

Follow the setup steps in the [README](README.md). In short:

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan archive:create-employee
npm run build
php artisan serve
```

Use a disposable local MySQL database. Do not point a development checkout at production data.

## Making changes

1. Create a focused branch from `main`.
2. Keep the change scoped to one fix or feature.
3. Add or update tests for behavior changes, especially around approvals, PDF stamping/QR verification, permissions, deadlines, and API tokens.
4. Run the relevant tests before opening a pull request:

   ```bash
   php artisan test
   ```

5. For frontend changes, build the assets to confirm there are no compile errors:

   ```bash
   npm run build
   ```

6. Describe what changed, why, and how you tested it in the pull request.

## Code style

- Follow the existing Laravel and Vue conventions in the codebase.
- Keep Arabic user-facing text in the language files where practical instead of hard-coding strings in components.
- Prefer clear names over abbreviations. The product name is **Midmar**; avoid introducing new `ACF` branding in user-visible text.

## Reporting bugs

Include:

- What you expected and what happened instead
- Steps to reproduce with sample (non-sensitive) data
- Browser, PHP, Node, and database versions if relevant
- Screenshots only if they contain no real correspondence or personal data

## Security issues

Do not report vulnerabilities in public issues. See [SECURITY.md](SECURITY.md).
