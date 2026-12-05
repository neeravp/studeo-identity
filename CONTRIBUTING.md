# Contributing

Identity is published for its maintainer's own use. Issues and pull requests may go unanswered, and changes are unlikely to be merged unless they fit the principles in [`DESIGN.md`](DESIGN.md) and the contract in [`SPEC.md`](SPEC.md).

Forks are welcome.

To run the checks the project's CI runs: start a PostgreSQL server and a MySQL server on `127.0.0.1`, run `composer install`, then `composer test` (the PostgreSQL suite, then the MySQL suite), `composer lint`, `composer analyse` and `composer check`. The ports, users and passwords of the two test databases are in `phpunit.xml.dist` and `phpunit.mysql.xml.dist`; they are plain test values and not secrets, and each test database is created when it is missing.
