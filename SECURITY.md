# Security Policy

## Supported versions

Security fixes are made on the `master` branch. Older copies are not patched separately, so please update to the latest `master` before reporting a problem.

## Reporting a vulnerability

**Please do not open a public issue, pull request or discussion for a security problem.**

Report it privately through GitHub:

1. Go to <https://github.com/WaSQL/php/security/advisories/new>.
2. Describe the problem and submit the report. Only the maintainers can see it.

Please include:

- the file and function, or the URL, that is affected
- the commit you tested
- steps to reproduce it, or a small proof of concept
- what an attacker could do with it, and what access they would need first

Leave out real passwords, keys and personal data.

## What happens next

We will look into the report, ask questions in the private advisory if we need more detail, and tell you whether we can confirm it. Please give us a reasonable chance to release a fix before you publish the details. We are glad to credit you in the advisory if you would like that.

## Scope

In scope: the WaSQL code in this repository.

- **Bundled third-party libraries:** please report the problem to that project first. Let us know as well if WaSQL ships an affected version.
- **Websites built with WaSQL:** please contact the owner of the site, unless the cause is in WaSQL itself.

Only test on systems you own or have permission to test.
