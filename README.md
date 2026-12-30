<p align="center">
    <a href="https://devinthehood.com"><img src="https://github.com/jul6art/symfony-skeleton-generator/blob/master/public/img/logo.png?raw=true" alt="logo dev in the hood" width="400"></a>
</p>

Symfony core bundle
===================

<p align="left">
    <a href="https://opensource.org/licenses/MIT" target="_blank"><img src="https://img.shields.io/badge/License-MIT-yellow.svg" alt="License"></a>
    <img src="https://img.shields.io/static/v1?label=stable&message=v3&color=0ea5e9" alt="Version">
</p>

Requirements
------------

* **php ^8.6**
* **symfony ^7.4 || ^8.0**

Installation
------------

```shell
composer require jul6art/core-bundle
```

Optional packages
-----------------

The bundle ships a few opt-in bricks whose dependencies are deliberately left out
of the runtime requirements. Install them yourself when you use the matching
feature:

| Feature | Package |
| --- | --- |
| `Service\Traits\FakerAwareTrait` (data fixtures) | `composer require --dev fakerphp/faker` |
| `core.email_debug` handler | `composer require symfony/monolog-bundle symfony/mailer` |
| `Security\Encryptor`, `Doctrine\Type\EncryptedStringType` | `ext-sodium` (bundled with PHP, but a distribution can omit it) |
| `Command\PurgeCommand` (`core:purge`) | `composer require symfony/console symfony/lock` — and `symfony/expression-language` only if a policy uses a `condition` |
| `Twig\NumberExtension` | `composer require twig/twig` (registered only when Twig is present) |
| `Form\Extension\NumberTypeGroupingExtension` | `composer require symfony/form` |
| `Controller\AbstractController` (et `addFormError()`) | `composer require symfony/framework-bundle symfony/form` |
| `Controller\BulkActionRunner` | `composer require symfony/security-csrf` (le service n'est enregistré que si le gestionnaire de jetons existe) |
| `Controller\BulkActionRunner` | `composer require symfony/security-csrf` (and the ORM) |
| `core.js_translations` (the `javascript` domain reaching the browser) | `composer require symfony/ux-translator` |
| `Command\JsTranslationAuditCommand` (`core:i18n:js-audit`) | `composer require symfony/console` |
| `Command\DeploymentCommand` (`core:deployment`) | `composer require symfony/console` |

Start server
------------

```shell
cd my_symfony_application
symfony server:start
```

Configuration
-------------

Every option is optional. `email_debug` forwards critical logs by email through
Monolog and requires `symfony/monolog-bundle` plus `symfony/mailer`.

```yaml
# config/packages/core.yaml
core:
    email_debug: false
    email_debug_from: ~
    email_debug_title: 'An error occured'
    email_debug_to: ~
    encryption_key: ~
```

The `email_debug*` options are also exposed as container parameters, prefixed with
`core.` (`core.email_debug`, `core.email_debug_from`, ...). **`encryption_key` is
deliberately not**, so the secret never ends up in the compiled container.

Data at rest
------------

Setting `core.encryption_key` to a base64-encoded 32-byte key registers
`Security\Encryptor` (libsodium XSalsa20-Poly1305 secretbox) and the registrar that
feeds it to the `encrypted_string` DBAL type — when the kernel boots (3.8.2), and again
at every request and console command. Leave the key unset and nothing is registered —
an application that encrypts nothing carries no dead service.

```yaml
# config/packages/core.yaml
core:
    encryption_key: '%env(APP_ENCRYPTION_KEY)%'   # never commit the value

# config/packages/doctrine.yaml
doctrine:
    dbal:
        types:
            encrypted_string: Jul6Art\CoreBundle\Doctrine\Type\EncryptedStringType
```

```php
#[ORM\Column(type: 'encrypted_string', nullable: true)]
private ?string $iban = null;
```

The ORM only ever sees the plaintext, so forms, validation and change tracking keep
working; the ciphertext exists only in the database. Each write uses a fresh nonce, so
the same plaintext never produces the same ciphertext twice, and decryption
authenticates the payload. Pass the key as an env var: it is read at runtime, not baked
into the container.

**A key that changes** (since 3.15) — rotated, or the host's once an application moves into another's kernel:
`core:encryption:rekey` encrypts again, with the current key, what an entity manager's `encrypted_string` columns hold
under the previous one. The option names the environment variable that holds the previous key, never the key itself;
a value the current key already opens is left alone, and one that neither key opens stops the run before anything is
written.

```shell
PREVIOUS_ENCRYPTION_KEY=… bin/console core:encryption:rekey --previous-key-env=PREVIOUS_ENCRYPTION_KEY --manager=apps_shop --dry-run
```

Its own deployment
------------------

The tooling that deploys an application tells it so (since 3.16), and its listeners hear a
`Event\DeploymentEvent` (`core.deployment`): silence an alert that would only say the application is being deployed,
announce it to a monitoring tool, warm something up once it is over.

```shell
bin/console core:deployment started  [--revision=<sha>]   # before the maintenance page goes up
bin/console core:deployment finished [--revision=<sha>]   # once it is lifted
bin/console core:deployment failed   [--revision=<sha>]   # when the deployment stops on an error
```

```php
#[AsEventListener(event: DeploymentEvent::NAME)]
public function onDeployment(DeploymentEvent $event): void
{
    $event->isStarted() ? $this->pause() : $this->resume(); // isOver(), isFailed(), getRevision(), getAt()
}
```

**It never fails a deployment**: an unknown state, a revision that is not a commit (left out), a listener that throws —
it says so and exits 0. Each listener is called on its own: one that fails is logged, and the next is still called.
server-config calls it for every Symfony project it deploys.

Log redaction
-------------

The **value** of sensitive query parameters is redacted from every log record — message, context,
`extra`, and the message of a logged exception:

```
GET /app/search?q=[redacted]            GET /verify-email?id=4&_hash=[redacted]
```

In production the `fingers_crossed` handler flushes the whole buffer of a request on its first error,
and the framework logs the full URI in several places (`RouterListener`, a `NotFoundHttpException`,
and `WebProcessor`'s `url` and `referrer` if the project registers it). Without this, one unrelated 500 writes a working signed link,
or what someone searched for, to the log.

On by default, for every Monolog channel (it can only hide a value, never break a response). The
defaults are `_hash`, `token`, `_token` (signed links) and `q`, `search` (search terms); the name
stays, only the value goes. The list replaces the default one — repeat the defaults to extend it:

```yaml
core:
    log_redaction:
        parameters: ['_hash', 'token', '_token', 'q', 'search', 'iban']
        # enabled: false
```

Requires Monolog; without it nothing is registered. It runs at priority `-1024`, after the logger's
other processors, so one that copies the URI into the record is redacted too — a processor attached to
a HANDLER runs later still, and is the project's to order.

HTTP security headers
---------------------

Defence in depth against an XSS escalating into a take-over. **Off by default**: installing a
utility bundle must not change the responses of an application that did not ask — a lone
`X-Frame-Options: DENY` breaks any legitimate embedding.

```yaml
# config/packages/core.yaml
core:
    security_headers:
        enabled: true
        csp_enforce: false        # start here, always
```

That much already sends `X-Content-Type-Options: nosniff`,
`Referrer-Policy: strict-origin-when-cross-origin`, `X-Frame-Options: DENY`, a closed
`Permissions-Policy` and a one-year `Strict-Transport-Security`, plus a
`Content-Security-Policy-Report-Only`.

**Only missing headers are filled.** A controller that set its own keeps it — a CMS preview
that needs `SAMEORIGIN` to survive its own iframe still works, without an exception list here.

Tune it per header, and drop one with `null`:

```yaml
core:
    security_headers:
        enabled: true
        headers:
            X-Frame-Options: 'SAMEORIGIN'
            Strict-Transport-Security: ~      # not sent at all
            X-Robots-Tag: 'noindex'           # extra headers are allowed too
        csp_policy: "default-src 'self'; connect-src 'self' https://mercure.example.com"
```

> ⚠️ **Two traps.** The default policy keeps `connect-src` closed to `'self'`, because a
> library cannot know which hosts your application talks to: an EventSource, an analytics
> endpoint or a CDN needs `csp_policy` widened, or it fails **silently in the browser**.
> And `csp_enforce: true` before reading the violation reports is how a working page stops
> loading its own assets — report-only first, always.

**An inline script goes through by the page's nonce.** `script-src 'self'` refuses every inline
`<script>`, and that refusal is what makes the policy worth having. A script the page needs inline
— an anti-FOUC that must run before the first paint, the token a layout hands to the API client —
asks for the nonce:

```twig
<script nonce="{{ csp_nonce() }}">window.jwtToken = {{ jwt_token()|json_encode|raw }};</script>
```

The nonce is drawn the first time a template asks, once per page, and the listener adds
`'nonce-…'` to `script-src` (to `script-src-elem` too when the policy has one; without
`script-src`, to one copied from `default-src`). `style-src` is never touched: a nonce there would
switch off the `'unsafe-inline'` that keeps `style="…"` attributes working. Nor is a `script-src`
that already lets every inline script through with `'unsafe-inline'`.

- **A page that never asks sends its policy unchanged.** That is what keeps a page served by a
  shared cache (`s-maxage`) clean: a nonce cached with it would be the same for every visitor.
  Such a page cites its fixed inline scripts by their hash in `csp_policy` instead
  (`'sha256-…'`, what the browser's console prints next to the violation).
- **`csp_nonce()` exists even with `security_headers` off**, so a shared template can always
  write the attribute; without a policy the browser ignores it.
- **An inline event handler (`onclick="…"`) has no nonce.** It is blocked like an inline script,
  and the fix is a listener in a script file, never `'unsafe-inline'`. Likewise `eval` and
  `new Function`, which need `'unsafe-eval'`.

Production secrets guard
------------------------

A committed secret is no secret: whoever reads the repository signs the session cookies, publishes on
the Mercure hub or opens the JWT private key. With the guard on, building a **production** cache
(`cache:clear`, `cache:warmup`) fails while one of these is still a default:

- `APP_SECRET`: empty, shorter than 32 characters, a recipe placeholder (`ChangeMe`…) or the value
  committed in `.env`;
- `MERCURE_JWT_SECRET`, where the application defines it: `!ChangeThisMercureHubJWTSecretKey!`;
- `JWT_PASSPHRASE`, where LexikJWTAuthenticationBundle is installed: empty, a placeholder or the
  committed value;
- every variable the application declares: empty or equal to its committed `.env` value.

```yaml
# config/packages/core.yaml
core:
    secrets_guard:
        enabled: true
        variables: [APP_ENCRYPTION_KEY]
```

- **It runs at deployment, not at request time**: the cache is not built, the deployment stops, the
  previous release keeps serving. Outside `prod`, the workstation values are fine.
- **The message names the variables, never their values**: it ends up in a deployment log.
- **Keep development secrets out of `.env`**: `.env.dev`, `.env.test` and `.env.docker` are where a
  workstation value belongs; `.env` holds the names, empty.
- Off by default: installing the bundle never stops a deployment that did not ask for the check.

### A production cache on a workstation: `vendor/bin/dev-secrets`

The guard refuses a workstation's `prod` cache too, and rightly: its `.env` values are the committed
ones. `vendor/bin/dev-secrets`, run from the project's root, writes into `.env.prod.local` the secrets
it lacks — never printing a value, never replacing one:

```makefile
secrets: ## The secrets a prod cache needs on this workstation, never shown (.env.prod.local)
	@CONSOLE="$(CONSOLE)" vendor/bin/dev-secrets
```

- `APP_SECRET` is always fresh. `MERCURE_JWT_SECRET` (when `.env` declares it), the declared variables
  and `JWT_PASSPHRASE` (with LexikJWT) take over the value the development stack already uses
  (`.env.dev.local`, `.env.dev`, `.env.local`, `.env.docker`): the local hub, storage and key pair
  go with it.
- **Unless the guard refuses that value** — empty, a recipe placeholder, the committed one: the script
  draws a fresh one instead and says which. A refused JWT passphrase keeps the local key pair (a
  production run then signs no token); with no passphrase at all, the pair is regenerated.
- **`.env.prod.local`, because Symfony reads it in `prod` only**: what the script draws never changes
  what the development stack signs or decrypts. `vendor/bin/dev-secrets .env.docker` writes another
  file — a project whose Compose reads it.
- Its placeholders are the guard's, word for word: `Tests/Tooling/DevSecretsTest` keeps them equal.

The production configuration, tested
------------------------------------

Settings that harden HTTP are easy to lose without anything turning red: a `trusted_hosts` moved
under `when@dev`, the guard switched off while debugging. `Test\HttpHardeningTestCase` checks what
the `prod` environment writes, once per project:

```php
// tests/Architecture/HttpHardeningTest.php
final class HttpHardeningTest extends HttpHardeningTestCase
{
}
```

- `framework.trusted_hosts` is written, and `framework.trusted_proxies` does not trust `REMOTE_ADDR`;
- `core.security_headers` and `core.secrets_guard` are enabled.

It reads the configuration without booting a production kernel (`Test\KernelConfiguration`): the
container is built, not compiled, so no cache warmer runs and the test secrets are never judged.
Values stay raw — a setting written as `%env(TRUSTED_HOSTS)%` passes; the server check judges the
value. The other bundles test their own subject the same way (auth-bundle its firewalls,
api-bundle its operations).

Captcha
-------

An arithmetic challenge for public forms — register, password reset — where bots submit
payloads just to make the application send mail.

```php
// rendering the form
return $this->render('security/register.html.twig', [
    'captchaQuestion' => $this->captcha->generate(),   // "3 + 5"
]);

// handling the submission
if (!$this->captcha->validate($request->request->getString('captcha'))) {
    // refuse, and call generate() again for the next attempt
}
```

```yaml
core:
    captcha:
        operations: ['+', '-', '*']            # default: ['+']
        session_key: '_math_captcha_answer'
```

`generate()` stores the expected answer in the session and returns the text to display.
`validate()` checks the submission and **consumes** the stored answer whatever the outcome, so
a right answer cannot be replayed and a wrong one forces a fresh question — **call
`generate()` again on every re-render**, or the next attempt validates against nothing.
Subtractions never ask for a negative answer, since only digits are accepted.

> ⚠️ Form-only by design. For a JSON client use reCAPTCHA or hCaptcha instead: a challenge
> whose answer lives in the caller's own session is worth little to an API consumer.

Retention
---------

Annotate an entity with `Attribute\Purgeable` and `core:purge` removes the rows whose
retention has expired. The attribute is repeatable, because one entity often needs two
delays:

```php
use Jul6Art\CoreBundle\Attribute\Purgeable;

#[Purgeable(field: 'createdAt', interval: '-3 months')]
#[Purgeable(field: 'deletedAt', interval: '-1 week', condition: 'entity.isDeleted()')]
class AuditLog { … }
```

```shell
bin/console core:purge --dry-run          # every policy and its retention, what it would remove; removes nothing
bin/console core:purge --entity=AuditLog  # one entity only
bin/console core:purge --manager=apps_shop # the entities of another entity manager (since 3.15)
bin/console core:purge
```

**Another entity manager** (since 3.15): without `--manager`, the purge reads the default entity manager's entities. An
application mounted in another's kernel keeps its own (`apps_shop`), and its schedule names it — otherwise its rows
would outlive their retention, unseen by the host's purge. Each entity manager has its own lock.

**An interval may name a parameter** (since 3.2). An attribute argument must be a constant, so a
retention an operator is meant to change is written as a parameter and resolved when the command
runs — fed by an environment variable, it changes the purge with no rebuild and no migration:

```php
#[Purgeable(field: 'createdAt', interval: '%app.audit_retention%')]
```

```yaml
# config/services.yaml
parameters:
    env(AUDIT_RETENTION): '-18 months'
    app.audit_retention: '%env(AUDIT_RETENTION)%'
```

An interval that does not resolve to a non-empty string fails the purge rather than guessing.

**Bulk, for high-volume tables** (since 3.4). By default every expired row is hydrated and removed through the
unit of work — one `DELETE` per row, which a million audit lines turn into a million statements. `bulk: true`
reads identifiers in batches and issues one `DELETE ... WHERE id IN (...)` per batch, without hydrating anything:

```php
#[Purgeable(field: 'createdAt', interval: '%app.audit_retention%', bulk: true)]
```

⚠️ **Bulk never deletes around a cascade.** It skips the ORM, so it is **refused** — the purge stops with the
reason before deleting anything — for an entity that has a `cascade: ['remove']` or `orphanRemoval` association,
a `preRemove`/`postRemove` lifecycle callback or entity listener, or a `condition`. Database `ON DELETE CASCADE`
foreign keys still apply: the database does them. `EntityPurgedEvent` is still dispatched once per row (the
organisation is read in the same query when the entity maps `organizationId` or an `organization` association).

**Measure before you commit to an interval.** `--dry-run` reports the row count, and a
policy that looks reasonable can turn out to delete most of a table on its first run.

The command exists only when `symfony/console` and `symfony/lock` are both installed, and
`framework.lock` is configured — no lock means no command rather than an unguarded one, since
two concurrent purges would race on the same rows. A prevented concurrent run exits
`SUCCESS`: a scheduler should not page anyone for a guard working as intended.

**It writes no journal of its own.** One `Event\EntityPurgedEvent` is dispatched per removed
row, after the flush, carrying scalars only — by then the entity is detached. Subscribe to it
to record whatever your application needs:

```php
#[AsEventListener(event: EntityPurgedEvent::NAME)]
public function onEntityPurged(EntityPurgedEvent $event): void
{
    $this->auditLogger->log('entity.purged', $event->getOrganizationId(), null,
        $event->getEntityShortName(), $event->getEntityId());
}
```

```yaml
# config/packages/core.yaml
core:
    purge:
        batch_size: 100          # rows flushed at a time; lower it for heavy entities
        aliases: ['app:purge']   # keeps a legacy name alive so a deployed crontab survives
```

Performance profiler
--------------------

A per-request profiler that answers one question: **how many queries did this route make?** A
DBAL middleware counts and fingerprints every statement, a subscriber writes one JSONL record per
request, and a data collector adds a panel to the web debug toolbar.

It exists because the N+1 is the first cause of slowness in a Symfony application and the easiest
to miss: the code reads well, the tests are green, the page looks fine, and it fires 240 queries.

```yaml
# config/packages/core.yaml
core:
    performance:
        enabled: false                                  # OFF by default — see below
        path: '%kernel.project_dir%/var/performance'    # append-only JSONL store
        rotation: daily                                 # daily | weekly | none
        max_records: 100000                             # oldest file pruned above this cap
        ignored_route_prefix: 'admin_performance_'      # the profiler UI must not measure itself

when@dev:
    core:
        performance:
            enabled: true
```

⚠️ **Keep it off in production** unless you are deliberately profiling: it appends a record on
every request, and the store grows accordingly.

⚠️ **The middleware is wired even when `enabled` is false, and that is deliberate**: it resets its
tracker on each request, so a long-running worker cannot accumulate query rows in memory. What the
flag gates is *persistence* — nothing is written, and the panel stays empty.

What you get:

| Piece | Role |
| --- | --- |
| `Performance\Profiler\Middleware\PerformanceMiddleware` | DBAL middleware, always wired, tagged `doctrine.middleware` |
| `Performance\Profiler\QueryTracker` | counts total / distinct queries and their time — **transactions included** (`START TRANSACTION`, `COMMIT`, `ROLLBACK`), so the total matches what the Doctrine collector reports |
| `Performance\Profiler\PerformanceDataCollector` | the toolbar panel — registered only when FrameworkBundle is installed |
| `Performance\Store\PerformanceStoreInterface` | the store contract; `JsonlFileStore` is the shipped implementation |
| `Performance\Service\DashboardViewBuilder` | aggregates the store into a ready-to-render view (slowest routes, N+1 suspects) |
| `Performance\Service\PerformanceExporter` | streams the store as CSV or JSON |
| `core:performance:clear` / `core:performance:export` | the same, from the console |

The bundle ships **no route and no page**: `jul6art/admin-bundle` provides the dashboard for
back-office projects, and any application can render `DashboardViewBuilder::build()` its own way.

Interface language
------------------

Picking, remembering and applying the interface language (since 3.11, ADR-0001): the switch the
language selector posts to, the listener that applies the choice to the request **and** to the
translator, and the selector's Twig functions. Off by default — an application keeps its own listener
until it turns this on.

```yaml
# config/packages/core.yaml
core:
    locale:
        enabled: true
        supported: !php/const App\Security\BackofficeLocales::SUPPORTED   # default: kernel.enabled_locales
        default: !php/const App\Security\BackofficeLocales::DEFAULT       # default: kernel.default_locale
        sources: [route, session, account]   # strongest first; the order is the meaning
```

```yaml
# config/routes/locale.yaml — the bundle declares no route
admin_locale_switch:
    path: /locale
    controller: Jul6Art\CoreBundle\Controller\LocaleController
    methods: [POST]
```

| Source | Reads |
| --- | --- |
| `route` | the route's `_locale`: `/fr/…` IS the page, it is not a preference |
| `session` | the choice made in this session — the only channel on the login page; never opens a session |
| `account` | the account's `locale` property (`account_property`), through PropertyAccess — the account implements nothing |
| `query` | `?lang=` (`query_parameter`): a link's language; a non-string value is ignored, never a 400 |
| `cookie` | `cookie.name`: the language chosen on an earlier visit |
| `accept_language` | the browser's first offered language, primary subtag (`fr-BE` is `fr`); `null` when none, never the first of the list |
| a service id | an application's own `Translation\Locale\LocaleSourceInterface`, at the rank it is listed |

The first source that hands back an **offered** language wins; any other value is skipped. The switch
(`LocaleController`) reads `locale` and `_token` (`locale_switch`) from the body — the contract of
admin-bundle's `ui--locale-switcher` — answers 204, and remembers the choice in the session, on the
account (saved) and in the cookie when one is configured. `remember: [route]` keeps the address's
language in a session already open; `remember: [query]` keeps a `?…=` switch.

⚠️ **The listener runs at priority 7 and broadcasts again.** The firewall fills the token at 8, and
Symfony's `LocaleAwareListener` tells the translator at 15 and never comes back: a listener above 8
never sees the account, a `setLocale()` below 15 without the broadcast leaves the screen in the default
language. The not-found page gets its language too — from the address, then from the visitor's
preference — before the error controller runs.

Twig: `backoffice_locales()` lists the offered languages, `locale_flag(code)` renders an inline SVG flag
(en, fr, nl, de, lb; an empty string otherwise) — SVG, because Windows renders flag emoji as letters.

JavaScript translations
-----------------------

The bridge to [`symfony/ux-translator`](https://symfony.com/bundles/ux-translator/current/index.html),
and the one convention it enforces: **the browser sees a single translation domain**, `javascript`.

### Why

Before this, a label reached JavaScript through a tree built in Twig and walked in JS — an
attribute on the page, one `|trans` per key, a `t('a.b.c')` on the other side. Nothing tied the
two halves together, so nothing could tell when they drifted. The ecosystem shipped a defect for
months because of it: a datatable controller read `bulk.select_all` while its Twig partial sent
`datatable.bulk.select_all`, and every bulk-selection checkbox of three back-offices carried the
literal string `bulk.select_all` as its aria-label. The bundle's own test looked at each half in
its own file and stayed green throughout.

Dumping the catalogue makes the JS key **the same string** as the catalogue key, which is what
lets one test hold both ends.

### Install it in a project

```shell
composer require symfony/ux-translator
```

**With AssetMapper** (the `web` and `admin` modes of the skeleton) there is nothing else to do:
the package declares its own asset paths.

**With Webpack Encore** (the skeleton's `backoffice` mode, among others), add
the alias and the peer dependency:

```js
// webpack.config.js
.addAliases({
    '@symfony/ux-translator': path.resolve(__dirname, 'vendor/symfony/ux-translator/assets/dist/translator_controller.js'),
})
```

```shell
npm i intl-messageformat@^10.5.11   # ⚠️ ^10, not ^11: that is what the package peers on
```

### Configure

Nothing to write — the defaults are the convention:

```yaml
# config/packages/core.yaml
core:
    js_translations:
        enabled: true                                        # inert until ux-translator is installed
        domain: javascript                                   # THE domain the browser sees
        dump_directory: '%kernel.project_dir%/var/translations'
```

`CoreExtension::prepend()` turns that into the `ux_translator` configuration, and disables the
TypeScript dump in production. An application that wants something else says so in
`config/packages/ux_translator.yaml`, which is merged **after** and therefore wins.

> ⚠️ `javascript` is a domain of **transport**, not of subject. The other domains of a project
> answer "what is this label about"; this one answers "who reads it". That is why an enum's
> labels — read by a Twig template, a form's `choice_label` **and** a datatable renderer — are
> *moved* into it rather than duplicated: two copies of one label diverge the day one changes.

### Wire the front end

The package's recipe writes `assets/translator.js`. Add one line to it, and one to the entry
point:

```js
// assets/translator.js
import { createTranslator } from '@symfony/ux-translator';
import { messages, localeFallbacks } from '../var/translations/index.js';

const translator = createTranslator({ messages, localeFallbacks });

// ⚠️ The domain is fixed HERE. `domains: javascript` restricts what is DUMPED; it does not
// change the default domain of `trans()`, which stays `messages`. An unqualified call finds
// nothing and returns the raw key — silently.
export const trans = (key, parameters = {}) => translator.trans(key, parameters, 'javascript');
```

```js
// assets/app.js
import { trans } from './translator';
import { registerTranslator } from '@jul6art/core-bundle/i18n/registry';

registerTranslator(trans);
```

That last line is what lets a Stimulus controller shipped inside `vendor/jul6art/<bundle>/assets`
translate at all: it cannot import the project's `translator.js`, because the path out of
`vendor/` does not exist. It reads through the registry instead.

| Module | What it gives |
| --- | --- |
| `@jul6art/core-bundle/i18n/registry` | `registerTranslator(fn)`, `t(key, parameters)`, `hasTranslator()` |
| `@jul6art/core-bundle/mixins/translatable` | `translatableValues`, `useTranslatable(controller)` — a Stimulus controller gets `this.t()` |

> ⚠️ The mixin resolves a key against the controller's `translations` value **first**, and only
> then against the registry. That order is what makes a migration possible one template at a
> time: while a template still ships `data-…-translations-value`, its tree answers; the day the
> attribute goes, the catalogue does — and no controller changes in between. The attribute is a
> transitional path, not a feature.

### The cursor in the first field in error (3.18)

`controllers/first-error_controller` puts the cursor in the first field in error after a refused submission
(`[aria-invalid="true"]`, a Select2 through its `.select2-selection`), and does nothing on a form without error: a
keyboard or a screen-reader user otherwise lands on `<body>` after a 422. A project re-exports it under the identifier
`form--first-error` and mounts it on every form from its form theme (`form_start`):

```js
// assets/controllers/form/first_error_controller.js

// With AssetMapper: the bundle declares its `assets/` directory, the import goes by the file.
export { default } from '../../../vendor/jul6art/core-bundle/assets/controllers/first-error_controller.js';

// With Webpack Encore: by the alias.
export { default } from '@jul6art/core-bundle/controllers/first-error_controller';
```

### Guard it

```php
final class JsTranslationTest extends AbstractJsTranslationTestCase
{
    protected static function javaScriptDirectories(): array
    {
        return [
            self::projectDir().'/assets',
            // ⚠️ The bundles too: their controllers read keys THIS catalogue must hold.
            self::projectDir().'/vendor/jul6art/datatable-bundle/assets',
        ];
    }

    // Keys no scanner can see — an enum read as `t(`datatable.work_order_status.${value}`)`.
    protected static function declaredKeys(): array
    {
        return array_map(static fn (WorkOrderStatus $c): string => $c->translationKey(), WorkOrderStatus::cases());
    }

    // A weaker promise: alive, but not required. The confirmation modals of datatable-bundle
    // read `datatable.modal.<action>.<field>` and fall back to a generic text when it is absent.
    protected static function declaredPrefixes(): array
    {
        return static::getContainer()->get(DeclaredTranslationKeys::class)->prefixes();
    }

    // Declare these once the last data-…-translations-value is gone; the guard skips itself until then.
    protected static function templateDirectories(): array
    {
        return [self::projectDir().'/templates'];
    }
}
```

It asserts three things: every key the JavaScript reads is translated **in every enabled locale**,
no key of the domain is read by nothing, and no template hands labels over through an HTML
attribute any more.

The same audit, while you work:

```shell
bin/console core:i18n:js-audit assets vendor/jul6art/datatable-bundle/assets
```

| Class | Role |
| --- | --- |
| `Translation\JsTranslationScanner` | reads `t(…)` / `trans(…)` out of JavaScript — literals, template-literal prefixes, and the calls it cannot resolve |
| `Translation\JsTranslationAudit` | confronts them with the catalogue, in both directions |
| `Translation\JsTranslationReport` | what is missing, what is dead, what could not be read |
| `Test\AbstractJsTranslationTestCase` | the guard a project extends |
| `core:i18n:js-audit` | the same, from the console |

### Three things that cost an afternoon each

1. ⚠️ **`var/translations/index.js` must exist before the front-end build.** It is an import of
   `assets/translator.js`, and it is written by the cache warm-up. On a fresh machine, in CI and
   on deploy the order is `composer install` → `cache:warmup` → `npm run build`. `/var/` is
   gitignored, so nothing saves you.
2. ⚠️ **The UX warmer dumps `TranslatorBagInterface::getCatalogues()`, which returns the
   catalogues already loaded.** Run it on a cold translator and you get
   `export const messages = {};` — a valid file, an empty catalogue, no error anywhere. The
   framework's own translator warm-up has to run first, which is what `cache:warmup` does and
   what a hand-rolled script forgets.
3. ⚠️ **A missing key returns the key**, here as in `ux-translator` as in the mixin it replaces.
   That is deliberate — a half-finished migration degrades to a visible key rather than a blank
   screen — but it means the guard, not the browser, is what tells you the migration is done.

Service traits
--------------

Six traits in `Service\Traits` inject one cross-cutting dependency each, by **setter**
(`#[Required]`), so a service can pick up what it needs without growing its constructor
signature — and without every subclass having to forward the arguments.

| Trait | Gives you |
| --- | --- |
| `EntityManagerAwareTrait` | `$this->entityManager` |
| `EventDispatcherAwareTrait` | `$this->eventDispatcher` |
| `FlashBagAwareTrait` | `$this->flashBag` |
| `TranslatorAwareTrait` | `$this->translator` |
| `FakerAwareTrait` | `$this->faker` (dev only — `composer require --dev fakerphp/faker`) |
| `TokenStorageAwareTrait` | `$this->tokenStorage`, plus the three resolvers below |

> ⚠️ **Setter injection means a service built with `new` in a unit test has no dependency.**
> The property is typed and unassigned, so the first access throws
> `must not be accessed before initialization` — far from the cause. Either call the setter in
> the test, or resolve the service from the container.

### Who is acting, and on whose behalf

`TokenStorageAwareTrait` answers the question an audit trail, a `created_by` column or a
per-tenant listener keeps asking:

```php
$this->getCurrentUserOrNull();      // ?UserInterface
$this->getCurrentUserIdOrNull();    // ?int — the account the request runs as
$this->getOriginalUserIdOrNull();   // ?int — the account that started an impersonation
```

`getCurrentUserIdOrNull()` reads `getId()` when the user class declares one — `UserInterface`
does not, so a user without an identifier yields `null` rather than an error, and a non-numeric
identifier (a UUID) yields `null` too.

> ⚠️ **During a `_switch_user` impersonation, `getCurrentUserIdOrNull()` returns the
> *impersonated* account.** That is usually what you want, and it is exactly what makes an
> audit trail misleading if you stop there: the record says the user did something an
> administrator did in their name. `getOriginalUserIdOrNull()` returns the administrator, and
> `null` on a genuine login — record both.

Reading the time
----------------

`new \DateTimeImmutable()`, `time()` and `sleep()` read the system clock: a test cannot stop it,
and its outcome depends on the hour it runs at. `Util\Clock` reads the global clock of Symfony
instead — the one the `clock` service, Messenger, Lexik and every service typed
`Psr\Clock\ClockInterface` read — so freezing it in a test freezes them all.

```php
use Jul6Art\CoreBundle\Util\Clock;

Clock::now();             // new \DateTimeImmutable()
Clock::now('-14 days');   // new \DateTimeImmutable('-14 days')
Clock::timestamp();       // time()
Clock::sleep(2);          // sleep(2), skipped by a frozen clock
```

`now()` takes the arguments of the native constructor and returns what it would — `'today'` is
midnight, `'+3 days'` keeps the time, a full date ignores the clock — as a plain
`\DateTimeImmutable`. A service keeps injecting `Psr\Clock\ClockInterface`; an entity, a trait or
a static helper, which cannot have it injected, calls `Clock`. The bundle's own timestamps
(`TimestampableTrait`, `CreatedAtTrait`, `SoftDeletableTrait`, the purge threshold, the
`_DELETED_<timestamp>` marker, the locale cookie, the performance log rotation) read it too.

In a template, `{{ clock_now()|date('Y') }}` replaces `{{ 'now'|date('Y') }}`, which reads the
system clock; `clock_now('+1 day')` takes the same argument as `Clock::now()`.

A test freezes and moves the time instead of waiting:

```php
use Jul6Art\CoreBundle\Test\ClockTestTrait;

final class InvitationTest extends KernelTestCase
{
    use ClockTestTrait;

    public function testTheInvitationExpires(): void
    {
        self::freezeClock('2026-11-24 10:00');
        // …
        self::advanceClock('+8 days');
    }
}
```

The clock is put back after each test. A test that freezes the time builds the dates it compares
with `Clock::now()`, not with `new \DateTimeImmutable()`, which still reads the system clock.

Entity traits
-------------

Five traits in `Entity\Traits`, each mapping its own columns. Nothing to configure — using one
is the whole installation.

| Trait | Columns | What sets them |
| --- | --- | --- |
| `IdTrait` | `id` (`IDENTITY`) | the database |
| `TimestampableTrait` | `created_at`, `updated_at` | `#[ORM\PrePersist]` / `#[ORM\PreUpdate]` |
| `CreatedAtTrait` | `created_at` | `#[ORM\PrePersist]` |
| `SoftDeletableTrait` | `deleted_at` | an explicit `softDelete()` call |
| `AuditableTrait` | `created_by`, `updated_by` | **your code**, through the setters |

```php
#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class Page
{
    use IdTrait;
    use SoftDeletableTrait;
    use TimestampableTrait;
}
```

> ⚠️ **`#[ORM\HasLifecycleCallbacks]` on the entity is not optional** for the two timestamp
> traits. Doctrine ignores `#[ORM\PrePersist]` / `#[ORM\PreUpdate]` without it, and says nothing:
> the columns are created and never filled, so the failure surfaces later as a `NOT NULL`
> violation on insert — a message that mentions neither the trait nor the missing attribute.
> `SoftDeletableTrait` and `AuditableTrait` need no callback, hence no attribute.

Three things worth knowing before you pick:

- **`TimestampableTrait` and `CreatedAtTrait` are mutually exclusive.** Both declare `$createdAt`
  and `onPrePersist()`, so a class using both is a fatal error, not a merge. Choose
  `CreatedAtTrait` when an audit log already records who changed what and when: `updated_at` and
  `updated_by` columns nobody populates stay NULL forever, and a NULL `updated_at` reads as
  "never modified".
- **No setter for the timestamps, on purpose**, and `created_at` is mapped `updatable: false` so
  even a reflected rewrite never reaches an `UPDATE`. A fixture that needs a back-dated row uses
  reflection deliberately.
- **`AuditableTrait` populates nothing by itself.** A trait that guessed the current user would
  need the security context inside an entity. Call `setCreatedBy()` / `setUpdatedBy()` from the
  service that owns the write, and store something a human can read in a listing — an email, not
  a numeric id.

### Soft delete and UNIQUE columns

A soft-deleted row keeps its values, so a UNIQUE column blocks the next row that wants the same
one: a user deleted and re-created with the same email fails to insert. The trait carries the two
helpers that free the value and give it back:

```php
$user->setEmail(Strings::markDeleted($user->getEmail()));   // ada@x.test_DELETED_1755…
$user->softDelete();
// …later
$user->setEmail((string) Strings::restoreDeleted($user->getEmail()));   // ada@x.test
$user->restore();
```

Both are idempotent: marking an already-marked value returns it unchanged, restoring a value with
no suffix returns it as it is, and only a **trailing** marker followed by digits is stripped.

They live in `Util\Strings`, next to the `DELETED_SUFFIX` constant that defines the convention,
and **not** on the trait. Two reasons: they are string operations rather than entity behaviour,
and PHP 8.5 deprecates calling a static trait method on the trait itself — a rule that nothing
enforces at a call site.

**The trait only stores a date.** Hiding the row is the application's job — register
`Doctrine\SoftDeleteFilter` (below) so Doctrine excludes soft-deleted rows from every query, and
use `Service\CascadeSoftDeleteHelper` to carry the deletion down to children. Without one of the
two, a soft-deleted row keeps showing up.

### Serialization groups do not belong in a trait

An attribute cannot vary from one entity to the next, so a trait carrying `#[Groups]` ends up
holding the **union** of every consumer's groups — and has to be edited each time a new resource
is exposed, which is exactly what a bundle cannot accept. None of these traits declares one.
Declare them per class instead, in `config/serializer/` (loaded by convention as soon as the
directory exists):

```yaml
# config/serializer/timestampable.yaml
App\Entity\Page:
    attributes:
        createdAt:
            groups: ['page:read']
        deletedAt:
            groups: ['page:read']
```

> ⚠️ `deletedAt` is usually what a data table needs to grey a row out and to decide whether it
> offers restore or delete. Forgetting its group is a visible bug, and a silent one: the property
> simply disappears from the response.

Doctrine filters and query helpers
----------------------------------

Three independent bricks, all opt-in from the application side. The first two are what actually
hide a row that `SoftDeletableTrait` has marked:

```yaml
# config/packages/doctrine.yaml
doctrine:
    orm:
        filters:
            soft_delete:
                class: Jul6Art\CoreBundle\Doctrine\SoftDeleteFilter
                enabled: true
        dql:
            string_functions:
                JSON_TEXT: Jul6Art\CoreBundle\Doctrine\DQL\JsonTextFunction
```

- **`Doctrine\SoftDeleteFilter`** adds `AND <deletedAt column> IS NULL` to every query on
  an entity declaring a `deletedAt` field, and leaves the others alone. The column name
  comes from the mapping, so both naming strategies work.
- **`Service\CascadeSoftDeleteHelper`** (registered automatically when DoctrineBundle is
  enabled) carries the DQL UPDATE patterns for propagating a soft delete to children:
  `cascadeSoftDelete()`, `nullifyForeignKey()`, `cascadeRestore()`, plus
  `bulkMarkDeletedColumn()` / `bulkRestoreDeletedColumn()` to free UNIQUE columns by
  appending `Util\Strings::DELETED_SUFFIX`.
- **`Doctrine\DQL\JsonTextFunction`** exposes `JSON_TEXT(field)`, casting a JSON column
  to text so a portable `LIKE` can search it (`field::text` on PostgreSQL,
  `CAST(field AS CHAR)` elsewhere).

Controllers
-----------

`Controller\AbstractController` carries the redirect-and-flash vocabulary a controller repeats
on every write. Each helper flashes a message **already translated in its own domain**, so a
controller never names a domain and never injects the translator just to say "saved".

```php
final class UserController extends AbstractController
{
    public function edit(Request $request, User $user): Response
    {
        // …
        return $this->redirectBackWithSuccess($request, 'user.updated', 'user_index');
    }
}
```

Three redirects worth telling apart:

| Helper | Where it lands |
| --- | --- |
| `redirectWithSuccess()` / `redirectWithError()` | a named route, with a flash |
| `redirectBack()` / `redirectBackWithSuccess()` | the Referer **when it is same-origin**, otherwise a fallback route — for an entity reachable from several screens, it is the only thing that knows where the user came from. A Referer on another host is ignored rather than trusted: following it would be an open redirect. |
| `redirectAfterSave()` | the detail page, or an empty creation form when the request carries `_after_save=new` — the "save and create another" workflow. Asking for it without a creation route falls back rather than failing. |
| `redirectAfterDelete()` | always the index, **ignoring the Referer** on purpose: after a soft delete, the detail page it points at would 404. |

Plus `addSuccessFlash()` / `addErrorFlash()` / `addWarningFlash()`, and `addFormError()` — which
pre-translates, because `form_errors(form)` looks a key up in the `validators` domain and renders
it raw when it is missing.

```yaml
core:
    flash:
        default_domain: 'messages'
        domain_map:
            'organization.domain.': 'domain'    # longer prefix first
            'organization.': 'organization'
            'user.': 'user'
```

> ⚠️ **The map's order is significant.** The first matching prefix wins, so a longer prefix must
> be declared before the shorter one it starts with — otherwise `organization.domain.added` is
> translated in the `organization` domain and never reaches `domain`.

Configure nothing and you get plain Symfony behaviour: every flash in the default domain. That is
why an application can adopt this base class before deciding how to split its translations.

### When the domain belongs to the screen, not to the key

The map above assumes keys carry their domain as a prefix. Plenty of applications do the
opposite: one catalogue per screen, and short keys inside it — `edit.success` in `profile`,
`invalid_data` in `report`. No prefix map can express that, because the domain is not a function
of the key. Override `translationDomain()` instead, and map nothing:

```php
final class ProfileController extends AbstractController
{
    protected function translationDomain(): string
    {
        return 'profile';   // flashes, form errors and trans() alike
    }

    public function edit(Request $request): Response
    {
        // …
        return $this->redirectWithSuccess('profile_show', 'edit.success');   // → domain 'profile'
    }
}
```

A controller's own domain **wins over the map**, so a key that happens to look like a mapped
prefix still lands where the controller said.

`trans()` translates in that same domain without flashing anything — the message of a
`createNotFoundException()`, or a string interpolated into another message, lives in the same
catalogue, and it was usually the last reason to inject the translator:

```php
throw $this->createNotFoundException($this->trans('user.not_found'));
```

> ⚠️ **Both helpers degrade to the raw key** when `FlashTranslator` is absent from the container —
> which is what happens to a controller instantiated with `new` in a unit test. Assert on
> behaviour, not on the message, in those tests, or boot the container.

Bulk actions
------------

`Controller\BulkActionRunner` is the data-table bulk-action pattern in one place: validate the
CSRF token, parse `ids[]`, load every row in **one** query, check the voter row by row, and run a
business callable on each.

```php
#[Route('/bulk-publish', methods: ['POST'])]
#[IsGranted(PermissionCodes::CMS_PAGE_PUBLISH)]
public function bulkPublish(Request $request, BulkActionRunner $runner): Response
{
    $count = $runner->run($request, Page::class, PageVoter::PUBLISH, function (Page $page): void {
        if ($page->isPublished()) {
            throw new \DomainException('Already published.');   // this row only
        }

        $this->pageService->publish($page);
    });

    return $this->redirectWithSuccess('cms_page_index', 'cms.page.bulk_published', ['%count%' => $count]);
}
```

The return value is the number of rows the action actually ran on — what a flash should report.

**Ids are read according to the entity's identifier type.** An integer identifier keeps positive
integers only. Any other identifier — a UUID, a ULID, a string key — is kept as a string, provided
the identifier's own Doctrine type accepts it; an id the type would refuse is dropped instead of
failing the query. Before 3.5, every id went through `intval()`: unusable on a UUID-keyed entity,
and `intval('01a1…')` is `1`.

**Throw `\DomainException` to refuse one row.** It is caught per row, so a rule refusing one
invoice does not cost the other twenty-four. Any other throwable rolls the **whole batch** back:
a database error signals corruption that must not leave a half-persisted state. The batch runs in
a single enveloping transaction rather than one per row.

`runOnSoftDeleted()` is the restore variant: it suspends the soft-delete filter for the fetch —
the rows would be invisible otherwise — and skips anything not actually deleted, so restoring an
already-active row is a silent no-op. It expects the filter to be named `soft_delete`; pass a
different name to the constructor if yours differs.

> ⚠️ Keeping `#[IsGranted]` on the route is **not** optional. The per-row voter check inside the
> runner is the second guard, not the first: without the attribute, an aggregate endpoint answers
> to anyone logged in.

Voters
------

`Security\Voter\AbstractVoter` reduces a voter to its business rules. A concrete voter
states three things — the attributes it carries, the subject types it applies to, how it
decides — and the base class handles the rest: Symfony's two caching hooks, the
anonymous-visitor guard, and the role lookup.

```php
use Jul6Art\CoreBundle\Security\Voter\AbstractVoter;
use Symfony\Component\Security\Core\User\UserInterface;

final class GalleryVoter extends AbstractVoter
{
    public const string VIEW = 'GALLERY_VIEW';
    public const string EDIT = 'GALLERY_EDIT';

    protected function attributes(): array
    {
        return [self::VIEW, self::EDIT];
    }

    protected function subjects(): array
    {
        return [Gallery::class];
    }

    protected function decide(string $attribute, mixed $subject, UserInterface $user): bool
    {
        if (!$subject instanceof Gallery) {
            return false;
        }

        return match ($attribute) {
            self::VIEW => $subject->isPublished() || $this->owns($subject, $user),
            self::EDIT => $this->owns($subject, $user) || $this->hasRole('ROLE_ADMIN'),
            default => false,
        };
    }
}
```

What the base class gives you:

| Member | Role |
|---|---|
| `attributes()` | *abstract* — the attributes carried, listed explicitly. Feeds `supportsAttribute()`, which Symfony **caches**: the voter is never called again for an attribute it does not carry. |
| `subjects()` | *abstract* — the subject types. Feeds `supportsType()`, **cached** on the type name. Return `[]` when the decision rests on no entity (a dashboard, a global listing). |
| `decide()` | *abstract* — the rules, with a guaranteed non-anonymous `$user`. |
| `supportsSubject()` | Instance-level counterpart of `supportsType()`; override it when the rule is finer than a type. |
| `hasRole()` | Role of the signed-in account, **inheritance included**. |
| `setSecurity()` | `#[Required]` setter, so a concrete voter keeps its constructor for its own dependencies. |

> `hasRole()` goes through `Security::isGranted()` on purpose. `$token->getRoleNames()`
> returns only the roles actually **stored**, so an account holding `ROLE_ADMIN` and granted
> `ROLE_EDITOR` through `role_hierarchy` fails a raw check and passes this one. If you are
> replacing hand-written role checks, expect verdicts to change wherever a role was
> inherited rather than stored.

A missing subject is accepted (`supportsType('null')` is `true`), because an attribute that
carries no entity — `CREATE`, `LIST` — is a first-class case. Guard the type inside
`decide()` when an attribute does need its entity, as the example above does.

Number formatting
-----------------

One service, so a figure looks the same in an HTML view, a PDF and a JSON payload — instead of
each template choosing its own `number_format()` arguments.

```twig
{{ invoice.total|format_number }}        {# 1 234,56 #}
{{ invoice.total|format_number(0) }}     {# 1 235 #}
{{ invoice.total|format_money('EUR') }}  {# 1 234,56 EUR #}
{{ line.vatRate|format_percent }}        {# 20 % #}
{{ level.quantity|format_quantity }}     {# 2 — 2,5 — 0,75, never 2,00 #}
```

```php
public function __construct(private readonly NumberFormatter $formatter) {}
// …
$this->formatter->formatMoney($invoice->getTotal(), 'EUR');
```

```yaml
core:
    number_format:
        decimal_separator: ','
        thousands_separator: ~     # default: a non-breaking space
        decimals: 2
        currency_symbol: false     # true: format_money writes « 38,00 € » rather than « 38,00 EUR » (3.17)
```

The defaults follow the French / Luxembourg convention. The thousands separator is a
**non-breaking space** on purpose: a regular one lets a PDF renderer wrap a number across two
lines. The percent sign is glued the same way.

`format_quantity` is for what is **counted** — stock levels, thresholds, line quantities. It rounds
to the configured decimals, then drops the trailing zeros: a `decimal(_, 2)` column hands back
`2.00` for two pieces, and `2,00` reads as a price.

`currency_symbol` writes the symbol of a currency that has one of its own — `€`, `£`, `¥` — after a non-breaking
space; a currency without one (`CHF`), or whose sign names several (`$`), keeps its ISO code. It is off by default, so
an application chooses it once, for every amount it shows.

Nothing to format returns an **empty string**, never a `0` or a dash — so the template decides:
`{{ value|format_number ?: '—' }}`.

> The filters are also registered as `fr_number`, `fr_money` and `fr_percent`. Those are
> historical names kept for existing templates; use the neutral ones in new code.

> **The PDF helpers have moved.** `Twig\PdfAssetExtension` (`pdf_image_path()` /
> `pdf_image_data_uri()`) and the `core.pdf.public_dir` option live in
> **`jul6art/pdf-bundle`** since v3.0.0 of this bundle. Two consumers had it configured and
> never called it — a real, observed gap — and everything else this bundle now touches PDF
> rendering only through `NumberFormatter`, which stays here. The replacement is a namespace
> and a configuration key:
>
> ```diff
> -use Jul6Art\CoreBundle\Twig\PdfAssetExtension;
> +use Jul6Art\PdfBundle\Asset\PdfAssetExtension;
> ```
>
> ```diff
> -core:
> -    pdf:
> -        public_dir: '%kernel.project_dir%/public'
> +pdf:
> +    public_dir: '%kernel.project_dir%/public'
> ```

Form bricks
-----------

**`Form\Transformer\StripWhitespaceTransformer`** reconciles an input mask with a fixed-length
column. A mask like `000 000 000 00000` (SIRET) posts the spaces it drew, and `Assert\Length`
then rejects the value for being too long:

```php
$builder->get('siret')->addModelTransformer(new StripWhitespaceTransformer(digitsOnly: true));
$builder->get('iban')->addModelTransformer(new StripWhitespaceTransformer());
```

`digitsOnly` drops everything that is not a digit; the default drops whitespace only, so an
IBAN keeps its letters. The displayed value is left untouched — the mask redraws itself on
connect. An emptied field reaches the entity as `null`, not `''`, so a nullable column does not
end up storing an empty string no `Assert\NotBlank` would catch.

**`Form\Extension\NumberTypeGroupingExtension`** turns on thousands grouping for every
`NumberType` at once, so a quantity renders as `1 234,56` rather than `1234.56`:

```yaml
core:
    form:
        number_grouping: true
```

> ⚠️ **Opt-in, and deliberately so**: it changes how every numeric field of the application
> looks, which is not a decision a bundle should make on installation. Submission stays
> backward compatible — `NumberToLocalizedStringTransformer` parses a grouped value as readily
> as an ungrouped one — and a single field can still opt out with `'grouping' => false`, for a
> numeric identifier that must not be grouped.

Utilities
---------

- **`Util\Strings`** — UTF-8-safe `upper()` / `lower()` normalisation for entity setters,
  plus `lowerEmail()` / `lowerHost()` which lowercase everything *except* a trailing
  `_DELETED_<timestamp>` soft-delete marker.
- **`Event\PersistenceAbortedException`** — thrown by `EntityListener\AbstractEntityListener`
  when a subscriber aborts a `BEFORE_*` event, so the refused write never reaches the
  database.

Quality assurance
-----------------

```shell
composer qa           # coding standards (PHP and Twig), Rector, static analysis and tests
composer test         # PHPUnit
composer phpstan      # PHPStan, level max
composer cs           # PHP-CS-Fixer, writes the fixes
composer rector       # Rector, writes the fixes
composer twigcs       # twigcs, the Twig coding standard (read-only: it has no fixer)
```

`cs-check` and `rector-check` are the read-only variants used by the CI.

License
-------

The Core Bundle is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

&copy; 2027 [jul6art](https://devinthehood.com)
