# Midmar — مضمار

**Midmar is a complete, Arabic-first management system for sports federations and similar organizations** — not just an archive. Correspondence and archiving are one module of a wider platform that also runs board decisions and voting, certificates, the executive office, users and roles, deadlines, statistics, and public document verification.

> **بالعربية:** «مضمار» نظام إدارة متكامل للاتحادات والمنظمات الرياضية: مراسلات واردة وصادرة وتعاميم مع الاعتماد وختم PDF برمز تحقق، وقرارات مكتب تنفيذي مع تصويت، وشهادات فعاليات، وإدارة مستخدمين وصلاحيات، ومتابعة مواعيد وإحصائيات، وتحقق عام من الوثائق، وواجهة API لوكلاء الذكاء الاصطناعي.

Built with Laravel 13 and Vue 3, Arabic-first and right-to-left throughout.

## Modules

- **Correspondence & archive** — incoming, outgoing, and circular records with sequential yearly numbering, approval workflow, issued-document versions, tags, reply links, and full-text Arabic search
- **Issuance & verification** — PDF stamping with a verification QR code and a public verification page, PDF search and in-browser preview
- **Circulars** — recipient tracking with replies, exemptions, extensions, and follow-ups
- **Board decisions** — executive-board decisions with voting, resources, timeline, and PDF issuance
- **Certificates** — event certificates (participation, merit, follow-up) with batch import/download and public verification
- **Executive office** — board member management
- **Directory** — organizations and tags, signer management
- **Follow-up** — deadlines, alerts, and statistics, with records export
- **Administration** — user roles and permissions, two-factor admin sign-in, session management, system settings
- **AI-agent API** — scoped API tokens for AI agents and automation, with approval kept opt-in per token
- **Legacy import** — command to import a legacy archive
- Arabic-first, right-to-left interface

## Tech stack

- Laravel 13 (PHP 8.3+)
- Vue 3 + Vite + Tailwind CSS
- MySQL (the schema uses CHECK constraints, FULLTEXT indexes, and views; tests need real MySQL)
- Sanctum API tokens, TCPDF/FPDI for PDF generation and stamping, PDF.js for preview

## Local setup

Requirements: PHP 8.3+ and Composer, Node.js 20.19+ or 22.12+ and npm, MySQL, and `pdftotext` (Poppler) for PDF text extraction.

```bash
git clone https://github.com/fadi7/midmar.git
cd midmar

composer install
npm ci

cp .env.example .env
php artisan key:generate
```

Create an empty MySQL database, configure the database connection in `.env`, then run:

```bash
php artisan config:clear
php artisan migrate
php artisan archive:create-employee
npm run build
php artisan serve
```

Set `APP_URL` in `.env` to the real public address of the deployment so verification codes point to the correct host. Optional fictional example data: `php artisan db:seed` (example signers) and `php artisan db:seed --class=ExampleDirectorySeeder` (example organizations).

> This repository is a clean public snapshot. Do not use it to upgrade an existing production database without reviewing migration differences first.

## Deployment-provided assets

Official assets are deliberately **not** in this repository: signatures, stamps, letterheads, certificate templates, and organization logos belong to each deployment. Place your own files at the git-ignored paths documented in `resources/images/README.md` and `resources/certificate-templates/README.md`; without them, Midmar skips those images or draws a generic placeholder frame. Organization logos are uploaded through the UI into private storage.

PDF generation uses DejaVu Sans (bundled with TCPDF) as its Arabic-capable fallback font; deployments with a licensed Arabic font can wire it in where the PDF services set fonts. The web UI loads Readex Pro from Google Fonts.

## Development

```bash
php artisan test   # needs a disposable MySQL testing database
npm run dev
```

PDF.js static assets (cMaps, standard fonts, WASM, ICC profiles) are copied from the installed `pdfjs-dist` package by the Vite config at build/dev time into the git-ignored `public/vendor/pdfjs/` — they are not vendored in this repository.

## Security

Never commit a real `.env` file, API tokens, passwords, production documents, signatures, stamps, or personal data. Seeders contain fictional example data only. See [SECURITY.md](SECURITY.md) for reporting vulnerabilities.

## Contributing

Issues and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md). Please do not include real correspondence, credentials, or personal data in examples, fixtures, screenshots, or test files.

## License

Midmar is open-source software licensed under the [MIT License](LICENSE).
