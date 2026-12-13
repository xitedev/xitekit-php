# Security policy

xitekit-php builds the pages and JSON answers of admin panels and client cabinets, so a bug here
can expose data across tenants or actors. Reports are welcome and handled privately.

## Supported versions

Nothing is released yet. From 1.0.0 the latest 1.x release is supported: fixes land on `main`
and ship in a 1.x patch or minor release.

## Reporting a vulnerability

Use GitHub's private vulnerability reporting: open the repository's **Security** tab and choose
**Report a vulnerability**. Please do not open a public issue, pull request or discussion for a
suspected vulnerability.

Include what you can: the package version or commit, the builder or adapter call involved, a
minimal reproduction (synthetic data only), and the impact you see.

We aim to acknowledge a report within 3 working days and to share an assessment within 10
working days. Fixes are released on `main` first; the advisory is published once a fix is
available, crediting the reporter unless they ask otherwise.

## Scope

In scope, for example: data outside the actor's scope reaching a page, a JSON answer, a header
or a log; an authorization bypass in a request helper; account or phone-number enumeration
through the auth flows; injection through values the package passes on (SQL, HTML attributes,
URLs); a secret, token or one-time code leaking into props, URLs, flash, logs or error
messages; a check that fails open.

Out of scope: bugs in an application that uses the package against its documentation;
vulnerabilities of Laravel or other dependencies (report them upstream; we track the fix here);
issues that need a compromised server, database or runner.
