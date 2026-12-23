Security Policy
===============

## Supported Versions

Security fixes are released for the latest minor version of each supported major version:

| Version | Supported          |
|:--------|:-------------------|
| 8.x     | :white_check_mark: |
| 7.x     | :white_check_mark: |
| older   | :x:                |

## Reporting a Vulnerability

Please do not open a public issue, discussion or pull request for a security vulnerability.

Report it privately with the [GitHub form](https://github.com/DamienHarper/auditor-bundle/security/advisories/new)
("Report a vulnerability" in the "Security" tab of the repository). Tell us, as far as you can:

- the versions of `auditor-bundle`, `auditor`, `auditor-doctrine-provider` and Symfony,
- what an attacker can do, and with which access to the application,
- the steps or the code to reproduce it.

The report stays private while we look into it with you. Once a fixed version is released, the vulnerability is
published as a GitHub security advisory, with credit to you unless you prefer otherwise.

A vulnerability of the storage or of the change detection belongs to
[`auditor-doctrine-provider`](https://github.com/DamienHarper/auditor-doctrine-provider/security/advisories/new); when
in doubt, report it here.
