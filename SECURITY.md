# Security policy · سياسة الأمان

## الإبلاغ عن ثغرة

لا تفتح Issue عامًا لثغرة أمنية. أرسل التفاصيل عبر [GitHub Security Advisories](https://github.com/nasaqcloud/raad/security/advisories/new) لهذا المستودع، مع خطوات إعادة الإنتاج والإصدار المتأثر.

ننشر الإصلاح مع ملاحظة في CHANGELOG تشكر المبلّغ إن رغب.

## Reporting a vulnerability

Please do not open a public issue. Report it privately through [GitHub Security Advisories](https://github.com/nasaqcloud/raad/security/advisories/new) with reproduction steps and the affected version. Fixes ship with a CHANGELOG note that credits the reporter if they wish.

## Supported versions

Only the latest release receives security fixes.

## How Raad limits risk

- The WHM page runs only for `root` inside WHM. There is no separate port or public endpoint.
- Every shell action goes through `CommandRunner`, a strict allow-list of scripts with escaped arguments.
- Every change takes a snapshot first and can be rolled back.
- The installer verifies the package's SHA-256 checksum before extracting it.
