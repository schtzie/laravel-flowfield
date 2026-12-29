# Contributing

Thank you for considering contributing to Laravel FlowField! We welcome contributions from everyone.

## Ways to Contribute

- **Report bugs** - If you find a bug, please create an issue with a clear description and steps to reproduce
- **Suggest features** - Have an idea? Open an issue to discuss it
- **Submit pull requests** - Code contributions are always welcome
- **Improve documentation** - Help make our docs clearer and more comprehensive
- **Share examples** - Show us how you're using the package

## Development Setup

1. Fork the repository
2. Clone your fork:
   ```bash
   git clone https://github.com/schtzie/laravel-flowfield.git
   cd laravel-flowfield
   ```

3. Install dependencies:
   ```bash
   composer install
   ```

4. Create a branch:
   ```bash
   git checkout -b feature/your-feature-name
   ```

## Development Workflow

### Running Tests

```bash
composer test
```

Please add tests for any new features or bug fixes. All pull requests must have passing tests.

### Code Style

We follow PSR-12 / Laravel coding standards. Run Laravel Pint to format or check your code:

```bash
composer lint
composer lint:check
```

All pull requests must pass Pint checks.

### Static Analysis

Run PHPStan (`phpstan.neon.dist`, `level: max` across `src` and `config`):

```bash
composer analyse
```

All pull requests must pass `composer analyse` with no errors.

### Integration Tests

`tests/Integration/ExternalServicesTest.php` tests real MySQL, MariaDB, PostgreSQL, and Redis instances (requiring `pdo_mysql` / `pdo_pgsql` and `phpredis`). It is excluded from `phpunit.xml` so `composer test` stays service-free, and it skips cleanly when `FLOWFIELD_IT_DB_DRIVER` is unset.

```bash
FLOWFIELD_IT_DB_DRIVER=pgsql \
FLOWFIELD_IT_DB_PASSWORD=secret \
composer test:integration
```

Use a dedicated database and Redis DB index: `tearDown()` drops tables in `FLOWFIELD_IT_DB_DATABASE` and runs `flushdb()` on `FLOWFIELD_IT_REDIS_DB` (default `15`). See [tests/Integration/ExternalServicesTest.php](tests/Integration/ExternalServicesTest.php) for all `FLOWFIELD_IT_*` variables and defaults, and [.github/workflows/tests.yml](.github/workflows/tests.yml) for CI examples.

Standalone cache-driver integration suites live in `tests/Integration/DynamoDbCacheTest.php` and `tests/Integration/MongoDbCacheTest.php` (`8` tests each, sharing the `AssertsCacheLifecycle` trait in `tests/Integration/Concerns/AssertsCacheLifecycle.php`; `ExternalServicesTest.php` remains separate). Both suites default to SQLite `:memory:`, optionally accept `FLOWFIELD_IT_DB_DRIVER` (`mysql`, `mariadb`, or `pgsql`) with the matching `FLOWFIELD_IT_DB_*` variables, and skip cleanly when flags, SDKs, or extensions are missing:

```bash
# DynamoDB Local (optional aws/aws-sdk-php; alphanumeric dummy keys for v2+/v3+)
FLOWFIELD_IT_DYNAMODB=1 \
FLOWFIELD_IT_DYNAMODB_ENDPOINT=http://127.0.0.1:8000 \
FLOWFIELD_IT_DYNAMODB_KEY=FLOWFIELDLOCAL \
FLOWFIELD_IT_DYNAMODB_SECRET=FLOWFIELDSECRET \
vendor/bin/phpunit tests/Integration/DynamoDbCacheTest.php

# MongoDB (optional ext-mongodb and mongodb/laravel-mongodb)
FLOWFIELD_IT_MONGODB=1 \
FLOWFIELD_IT_MONGODB_URI=mongodb://127.0.0.1:27017 \
vendor/bin/phpunit tests/Integration/MongoDbCacheTest.php
```

### Testing Your Changes

To test changes in a real Laravel application, add a path repository to your test app's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../laravel-flowfield"
        }
    ]
}
```

Then require the package:

```bash
composer require schtzie/laravel-flowfield:@dev
```

## Pull Request Guidelines

1. **Keep changes focused** - One feature or fix per PR
2. **Follow existing patterns** - Match the codebase style and architecture
3. **Update documentation** - Add/update README.md if needed
4. **Add tests** - Cover new functionality with tests
5. **Run code style** - Execute `vendor/bin/pint` before committing
6. **Write clear commits** - Use descriptive commit messages

### Commit Message Format

We prefer clear, descriptive commit messages:

```
Add support for queued cache invalidation

- Dispatch invalidation as a background job when queue is configured
- Fall back to synchronous invalidation when no queue is available
- Add tests for both sync and async paths
```

### Pull Request Process

1. **Create an issue first** (for major changes) - Discuss the approach before coding
2. **Update the README** if you're adding features
3. **Ensure all tests pass**
4. **Update CHANGELOG.md** with your changes (under "Unreleased")
5. **Request a review** from maintainers

## Reporting Bugs

When reporting bugs, please include:

- **Clear title** - Summarize the issue
- **PHP/Laravel versions** - Help us reproduce your environment
- **Cache driver** - Which driver are you using (Redis, Memcached, etc.)
- **Steps to reproduce** - Detailed steps to trigger the bug
- **Expected behavior** - What should happen
- **Actual behavior** - What actually happens
- **Code samples** - Minimal code to reproduce the issue

### Example Bug Report

```markdown
**Bug:** FlowField returns null after cache invalidation with Redis

**Environment:**
- PHP 8.3
- Laravel 12.0
- Cache driver: Redis
- laravel-flowfield 1.0.0

**Steps to reproduce:**
1. Define a sum FlowField on Customer
2. Access $customer->balance (caches the value)
3. Create a new entry for that customer
4. Access $customer->balance again, returns null instead of recalculating

**Expected:** Returns the updated sum
**Actual:** Returns null
```

## Feature Requests

We love hearing your ideas! When suggesting features:

- **Explain the use case** - Why is this needed?
- **Describe the API** - How should it work?
- **Consider alternatives** - Are there other solutions?
- **Check existing issues** - Has this been suggested before?

## Code of Conduct

### Our Pledge

We are committed to providing a welcoming and inclusive experience for everyone, regardless of:

- Age, body size, disability, ethnicity, gender identity and expression
- Level of experience, education, socio-economic status
- Nationality, personal appearance, race, religion
- Sexual identity and orientation

### Our Standards

**Positive behavior:**
- Using welcoming and inclusive language
- Being respectful of differing viewpoints and experiences
- Gracefully accepting constructive criticism
- Focusing on what is best for the community
- Showing empathy towards other community members

**Unacceptable behavior:**
- Trolling, insulting/derogatory comments, and personal or political attacks
- Public or private harassment
- Publishing others' private information without permission
- Other conduct which could reasonably be considered inappropriate

### Enforcement

Maintainers have the right to remove, edit, or reject comments, commits, code, issues, and other contributions that don't align with this Code of Conduct.

## Questions?

- **Documentation** - Check the [README.md](README.md) first
- **Issues** - Search [existing issues](https://github.com/schtzie/laravel-flowfield/issues) before creating a new one
- **Discussions** - Use GitHub Discussions for general questions about this fork

This repository is a fork of [openplain/laravel-flowfield](https://github.com/openplain/laravel-flowfield). Please direct fork-specific questions and bug reports to this repository rather than the upstream maintainers.

## Recognition

Contributors will be recognized in:
- Release notes for their contributions
- The README Contributors section (for significant contributions)

Thank you for helping make Laravel FlowField better!
