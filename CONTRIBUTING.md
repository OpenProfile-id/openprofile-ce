# Contributing to OpenProfile

Start with the [local setup](README.md#run-locally). A fresh installation is empty. Create a test profile with fictional data, then check both its signed-in preview and its signed-out page.

## Where to make changes

- `src/` contains Symfony controllers, the publication and verification services, and the profile model. Put database changes in a new Doctrine migration.
- `templates/` and `public/assets/` contain Twig, JavaScript and CSS. The editor preview and the server both project a profile into public data. A change to a public field usually needs tests on both sides.
- `public/assets/schema/` contains the versioned JSON schema. The examples in `public/examples/` use fictional contacts.
- `tests/` contains the PHP, JavaScript and schema suites.

## Check a change

Run `composer install` in a development checkout. The tests use PHP with PDO SQLite, Node.js 24 and Python 3 with the `jsonschema` package. You can install the Python dependency in a virtual environment.

```sh
python3 -m venv .venv
. .venv/bin/activate
python3 -m pip install 'jsonschema[format-nongpl]>=4.18,<5'
bin/check
```

Run `composer audit --locked` separately for dependency advisories. For a database change, also run the [MySQL migration and validation steps](docs/SELF-HOSTING.md#production-installation) on an empty test database. SQLite exercises application behavior. MySQL exercises the production migrations.

## Before opening a pull request

Describe the behavior you changed, how to reproduce it and which checks you ran. Add a regression test when fixing a bug. For interface changes, include a screenshot with fictional details.

Keep local configuration, production data, deployment scripts, analytics and service-specific credentials out of the repository. When changing publication, test a hidden field, an unsaved edit and an unpublished profile across the relevant pages and exports.

For a suspected vulnerability, follow the [private reporting guidance](SECURITY.md).
