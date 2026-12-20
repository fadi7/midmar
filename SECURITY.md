# Security Policy

> **بالعربية:** إذا اكتشفت ثغرة أمنية في «مضمار»، لا تنشر تفاصيلها في Issue عام. تواصل مع المشرف على المشروع بشكل خاص، ولا ترسل أي بيانات مراسلات حقيقية أو أسرار ضمن بلاغك.

## Reporting a vulnerability

Please report security vulnerabilities privately to the project maintainer instead of opening a public issue. If GitHub private vulnerability reporting is enabled for this repository, use **Security → Report a vulnerability**. Otherwise, contact the maintainer through the contact method listed on the maintainer's GitHub profile.

Please include:

- A clear description of the issue and its impact
- Steps to reproduce using sample data only
- Affected version or commit, if known
- Any suggested fix, if you have one

Do **not** include real correspondence, production documents, passwords, API tokens, session data, or personal data in your report.

## Supported versions

Midmar is actively maintained on the `main` branch. Security fixes are applied to the latest release and to `main`. Older snapshots are not supported.

| Version | Supported |
| --- | --- |
| Latest release / `main` | ✅ |
| Older snapshots | ❌ |

## Handling secrets and data

- Never commit a real `.env` file, credentials, API tokens, or production documents.
- `.env.example` must contain placeholder values only.
- Rotate any credential immediately if it is ever committed or shared publicly, even if the commit is later removed.
- Deployments should use HTTPS, strong unique credentials, and regular backups stored outside the web root.

## Response

The maintainer will acknowledge valid reports, investigate, and publish a fix and release notes once a patch is available. Please allow reasonable time for a fix before public disclosure.
