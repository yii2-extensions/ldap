<!-- markdownlint-disable MD041 -->
<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg">
        <source media="(prefers-color-scheme: light)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg">
        <img src="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg" alt="Yii Framework" width="80%">
    </picture>
    <h1 align="center">LDAP</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/yii2-extensions/ldap/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/ldap/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://codecov.io/github/yii2-extensions/ldap" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/yii2-extensions/ldap.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/yii2-extensions/ldap/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyii2-extensions%2Fldap%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/yii2-extensions/ldap/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/ldap/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <strong>LDAP directories for Yii2 through native LdapRecord models</strong><br>
    <em>Named connections, user synchronization, group membership, and optional password verification</em>
</p>

## Features

<picture>
    <source media="(min-width: 768px)" srcset="https://raw.githubusercontent.com/yii2-extensions/ldap/main/docs/svgs/features.svg">
    <img src="https://raw.githubusercontent.com/yii2-extensions/ldap/main/docs/svgs/features-mobile.svg" alt="Feature Overview" style="width: 100%;">
</picture>

## Quick start

### Installation

The package needs the PHP LDAP extension in the runtime that serves the application, not only in the CLI. Install it
with Composer:

```bash
composer require yii2-extensions/ldap:^0.1
```

Applications on Yii 2.0 need a Bower asset source such as Asset Packagist. The
[Installation Guide](https://github.com/yii2-extensions/ldap/blob/main/docs/installation.md) covers it, together with
Yii 22 and local checkouts.

### Usage

One directory, two service accounts. `people` binds a read-only account for queries and synchronization; `memberships`
binds a separate account whose LDAP ACL allows it to modify group members. The password verifier is optional and shares
nothing with either of them.

```php
use yii2\extensions\ldap\Directory;
use yii2\extensions\ldap\PasswordVerifier;

return [
    // Registers the named connections with LdapRecord at bootstrap. No socket opens until the first query.
    'bootstrap' => ['directory'],
    'components' => [
        'directory' => [
            'class' => Directory::class,
            'connections' => [
                'people' => [
                    'host' => 'directory.example.org',
                    'baseDn' => 'dc=example,dc=org',
                    'username' => 'cn=reader,ou=services,dc=example,dc=org',
                    'password' => getenv('APP_LDAP_READ_PASSWORD'),
                ],
                'memberships' => [
                    'host' => 'directory.example.org',
                    'baseDn' => 'dc=example,dc=org',
                    'username' => 'cn=writer,ou=services,dc=example,dc=org',
                    'password' => getenv('APP_LDAP_WRITE_PASSWORD'),
                    // Opts this name into setMembership(). Synchronization refuses it.
                    'writable' => true,
                ],
            ],
        ],
        // Only when the application itself checks LDAP passwords. Skip it behind Keycloak or another SSO.
        'ldapLogin' => [
            'class' => PasswordVerifier::class,
            'host' => 'directory.example.org',
        ],
    ],
];
```

Every connection upgrades to StartTLS and validates the server certificate before it sends a credential. There is no
plaintext fallback and referrals are not followed.

```php
use LdapRecord\Models\OpenLDAP\{Group, User};
use yii2\extensions\ldap\{Directory, DirectoryUnavailableException, PasswordVerifier, UserSynchronizer};

/** @var Directory $directory */
$directory = Yii::$app->get('directory');

// Native LdapRecord models. The connection name selects the directory and the account that reads it.
$alex = User::on('people')
    ->whereEquals('uid', 'alex')
    ->firstOrFail();

$groups = $alex->groups()->get();

// Copy two attributes into a local table, page by page, on a connection isolated from other queries.
// Each row is keyed by the connection name and the entryUUID (objectGUID on Active Directory), never by
// username or DN. A page that fails stops the run instead of passing for a complete directory.
$count = (new UserSynchronizer($directory))->sync(
    User::on('people'),
    ['display_name' => 'cn', 'email' => 'mail'],
    static function (string $source, string $guid, array $attributes): void {
        // Values arrive as LdapRecord returns them: a list per attribute, or null when the entry has none.
        $profile = [
            'display_name' => $attributes['display_name'][0] ?? null,
            'email' => $attributes['email'][0] ?? null,
        ];

        Yii::$app->db->createCommand()->upsert(
            '{{%directory_user}}',
            ['ldap_source' => $source, 'ldap_guid' => $guid] + $profile,
            $profile,
        )->execute();
    },
);

// One direct membership, one LDAP modify. Both models must be loaded on the writable connection:
// a group or user loaded on `people` is refused with InvalidConfigException before anything is sent.
$operators = Group::on('memberships')->whereEquals('cn', 'operators')->firstOrFail();
$member = User::on('memberships')->whereEquals('uid', 'alex')->firstOrFail();

$directory->setMembership($operators, $member, true);
$directory->setMembership($operators, $member, false);

// Optional password check for an identity the application already resolved. One call, three outcomes:
// true, false for a rejected password, or an exception when the directory cannot give an answer.
/** @var PasswordVerifier $verifier */
$verifier = Yii::$app->get('ldapLogin');

try {
    $valid = $verifier->verify($identity->ldapPrincipal, $password);
} catch (DirectoryUnavailableException) {
    $valid = false;
}
```

`$identity->ldapPrincipal` is the bind name the application stores for that user; never take it from the request. The
[Usage Examples](https://github.com/yii2-extensions/ldap/blob/main/docs/examples.md) add queries across two directories
and the full login flow. The
[Configuration Guide](https://github.com/yii2-extensions/ldap/blob/main/docs/configuration.md) details certificate
trust, least-privilege accounts and persistent workers.

## Documentation

Practical guides for connecting directories, querying native models, and running the test suite.

- 📚 [Installation Guide](https://github.com/yii2-extensions/ldap/blob/main/docs/installation.md)
- ⚙️ [Configuration Guide](https://github.com/yii2-extensions/ldap/blob/main/docs/configuration.md)
- 💡 [Usage Examples](https://github.com/yii2-extensions/ldap/blob/main/docs/examples.md)
- 🤖 [AI Agents Guide](https://github.com/yii2-extensions/ldap/blob/main/docs/agents.md)
- 🧪 [Testing Guide](https://github.com/yii2-extensions/ldap/blob/main/docs/testing.md)

The guides and the [API reference](https://yii2-framework.github.io/docs/extensions/ldap/reference/) generated from the
PHPDoc in `src/` are published at <https://yii2-framework.github.io/docs/extensions/ldap/>.

## AI assistance

AI agents: read the [documentation index](https://yii2-framework.github.io/docs/llms.txt) and fetch the Markdown version
of a page by appending `index.md` to its URL. The
[AI agents guide](https://yii2-framework.github.io/docs/project/ai-agents/) covers skill installation, client setup and
verification.

- 🤖 [`yii2-ldap` skill](https://github.com/yii2-extensions/ldap/blob/main/docs/agents.md): named LDAP connections, user
  synchronization, direct group membership, and optional password verification.
- 🧭 [`yii2-framework` skill](https://yii2-framework.github.io/docs/guide/skills/yii2-framework/): Yii 22.0 application
  conventions.

The hosted documentation covers Yii 22.0. If it does not match the installed revision or is unavailable, use the
[repository guides](#documentation), the [skill source](skills/yii2-ldap/SKILL.md), the source PHPDoc and the
[changelog](CHANGELOG.md).

## Package information

[![PHP](https://img.shields.io/badge/8.3.25%20%7C%208.4.12%2B-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Yii 2.0.55+](https://img.shields.io/badge/%3E%3D2.0.55-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/releases/tag/2.0.55)
[![Yii 22.0.x](https://img.shields.io/badge/22.0.x-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/tree/22.0)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/yii2-extensions/ldap/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/yii2-extensions/ldap/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/yii2-extensions/ldap/actions/workflows/quality.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F1476750329%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/1476750329?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii2-extensions/ldap/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii2-extensions/ldap)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii2-extensions/ldap/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii2-extensions/ldap/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)
[![Join our Subreddit](https://img.shields.io/badge/-Join%20our%20Subreddit-FF4500.svg?style=for-the-badge&logo=reddit&logoColor=white&labelColor=000000)](https://www.reddit.com/r/Yii2/)
[![Join on Telegram](https://img.shields.io/badge/-Join%20on%20Telegram-26A5E4.svg?style=for-the-badge&logo=telegram&logoColor=white&labelColor=000000)](https://t.me/yii_framework_in_english)

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
