# AI assistance

Use `yii2-ldap` to configure named LdapRecord connections, user synchronization, direct group membership, and optional
password verification. Its canonical source is [SKILL.md](../skills/yii2-ldap/SKILL.md).

## Install in an application

Follow the [one-time Composer setup](https://yii2-framework.github.io/docs/project/ai-agents/#composer-installation) to
enable `llm/skills`. Explicitly trust `yii2-extensions/ldap` in `dependencies.composer.trusted` in `skills.json`. With
`auto-sync` enabled and a package version that contains the bundle, run:

```bash
composer install
composer skills:show
```

With auto-sync disabled, run `composer skills:update` after installing or updating dependencies. To register an
unpublished bundle from a local checkout instead, run:

```bash
composer skills:add /absolute/path/to/ldap --skill=yii2-ldap
```

### Optional npx installation

List and install from the checkout:

```bash
npx skills@1.7.2 add /absolute/path/to/ldap --list
npx skills@1.7.2 add /absolute/path/to/ldap --skill yii2-ldap
```

## Verify discovery and use

Start a fresh client session in the application root, confirm that it lists the skill, and invoke it with a small
request. For example, in Codex:

```text
$yii2-ldap
Configure separate LDAP accounts for reading users and updating direct group membership. Verify the setup against
a disposable directory.
```

Discovering a bundle, loading it for a task, and passing directory checks are separate. Use the installed package's
revision when choosing documentation. If a checkout lacks the skill or matching guides, inspect its code and PHPDoc
rather than substituting another package's API.

[Back to documentation](../README.md#documentation)
