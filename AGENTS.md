# Midmar — agent notes

Midmar (مضمار) is an Arabic-first management system for sports federations
and similar organizations, built with Laravel 13 and Vue 3. Correspondence
and archiving are one module; the system also covers board decisions and
voting, certificates, executive office, users/roles, deadlines, statistics,
public document verification, and scoped API tokens for AI agents.

## Ground rules

- Never commit real correspondence, signatures, stamps, letterheads,
  certificate templates, organization logos, credentials, or personal data.
  Deployment-provided official assets belong in the git-ignored paths listed
  in `.gitignore`.
- Seeders contain fictional example data only.
- Tests need a real MySQL database (the schema uses CHECK, FULLTEXT and
  views). Run `php artisan test` against a disposable testing database.
- Frontend: `npm ci`, `npm run build`. PDF.js static assets are copied from
  `node_modules/pdfjs-dist` by the Vite config; do not vendor them.
- Internal identifiers (`archive:*` commands, `ARCHIVE_*` env vars, table
  names) predate the Midmar name and are kept for compatibility.
