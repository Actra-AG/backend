# Project views, tables and search forms

## Views on the backend route

The backend route (`path` of `ActraBackend::create()`) serves the project views of its view group (`viewGroup`,
default `backend`: `app/view/backend/php/orders.php` with `app/view/backend/html/orders.html` and the language files
in `app/view/backend/language/<code>/`) and the pages of the backend itself, under one path for all languages:

```php
use actra\backend\BackendView;
use actra\backend\BackendViewContext;

$actraBackend = ActraBackend::create(path: '/backend/', /* … */); // viewGroup: 'backend'
$actraBackend->configure(app: $app)->run(); // /backend/orders.html

namespace app\view\backend\php;

final class orders extends BackendView
{
    // requiredViewGroupName: the view group of the backend route by default
}
```

Project views based on `BackendView` receive a `BackendViewContext`: the `ViewContext` of yuf (`$this->context`) and
the services of the backend (`$this->backendContext`); other views on the same route keep getting the yuf
`ViewContext`. The pages of the backend render their content files and templates from the library. A content file
without view class is a 404.

### Pages of the backend

For a file name without project view, the backend route serves the page of the backend with that name. These names
are reserved on the backend path: a project view with one of them replaces the page of the backend (deliberately, e.g.
an own `login`; it then has to do what the page does):

`auditLog`, `language`, `login`, `loginPassword`, `loginPasswordToken`, `loginShared`, `loginTicket`, `loginToken`, `logout`,
`notification`, `notificationSend`, `notifications`, `passwordForgotten`, `passwordForgottenRes`, `passwordReset`,
`passwordResetRes`, `profile`, `profileChangePassword`, `profileCreatePassword`, `profileGenerateApiKey`,
`profileRemoveApiKey`, `profileRemovePassword`, `sentEmails`, `tokens`, `user`, `userAdd`, `userDelete`,
`userGenerateApiKey`, `userImpersonate`, `userImpersonateEnd`, `userInvite`, `userMod`, `userRemoveApiKey`, `users`,
`visits`.

Without password login (`ActraBackendSettings::$passwordLogin: false`), the password pages
(`BackendPaths::PASSWORD_FILE_TITLES`) answer 404 on the backend path, also a project view with one of these names.

### Further routes

A project route with views based on `BackendView` outside the backend path uses the view factory of the backend too
(it does not serve the pages of the backend):

```php
$app = $actraBackend->configure(app: $app)->withHtmlRoute(
    path: '/orders/',
    viewGroup: 'orders',
    viewFactory: $actraBackend->createViewFactory(), // Also gives the route the backend navigation
);

final class orders extends BackendView
{
    public function __construct(BackendViewContext $context)
    {
        parent::__construct(context: $context, requiredViewGroupName: 'orders');
    }
}
```

### Project services

Views read the services of the project from yuf's `App`, without constructor: the databases with
`$this->repositories()` (`App::withRepositories()`) and the other services with `$this->projectContext()`
(`App::withProjectContext()`), each narrowed once in a trait or base view of the project (yuf's `docs/views.md`,
"Services of the project"). Path variables are a class constant (`protected const int MAX_ALLOWED_PATH_VARS = 1;`).

```php
final class orders extends BackendView
{
    use UsesProjectRepositories; // protected function repositories(): ProjectRepositories

    protected const int MAX_ALLOWED_PATH_VARS = 1; // orders-42.html
}
```

Views can still get services as constructor arguments, e.g. for a service per view: pass a `create`
closure to `configure()` (backend route; with `Core`: `createRoutes(create:)`) or `createViewFactory()` (further
routes). It receives the class name and the `BackendViewContext` of every project view based on `BackendView` on this
route; the pages of the backend itself and views of other classes are created as before. Without closure, the views
are created with `new $className(context: $context)`.

```php
use actra\backend\BackendView;
use actra\backend\BackendViewContext;

// The project marks the views that need its services, e.g. with an interface
interface UsesRepositories {}

$actraBackend->configure(
    app: $app,
    create: static fn(string $className, BackendViewContext $context): BackendView => is_subclass_of(
        object_or_class: $className,
        class: UsesRepositories::class,
    )
        ? new $className(context: $context, repositories: $projectRepositories)
        : new $className(context: $context),
)->run();

final class orders extends BackendView implements UsesRepositories
{
    public function __construct(BackendViewContext $context, private readonly ProjectRepositories $repositories)
    {
        parent::__construct(context: $context);
    }
}
```

Tables based on `AbstractTable` and search forms based on `AbstractSearchForm` get the same context as first
argument; the database of a table defaults to the database of the backend:

```php
new OrderTable(context: $this->backendContext);
new OrderSearchForm(context: $this->backendContext, name: 'OrderSearch');

// in OrderTable::__construct(BackendViewContext $context)
parent::__construct(context: $context, identifier: 'OrderTable', dbQuery: $dbQuery);
```

`BackendViewContext` (`$this->backendContext` in views, tables and search forms) holds the services of the request:

| Property / method | Content |
|:--|:--|
| `language`, `messages`, `dateFormatter` | The language of the request, its texts and dates (`formatDateTime()`) |
| `paths` | The links to the backend pages (`$paths->user(id: 5)`) |
| `repositories` | The repositories (`->users()`, `->groups()`, …, `->db()` for the database of the backend) |
| `currentUser`, `getCurrentUser()` | The logged-in `MyAuthUser` (`null` / `UnauthorizedException` without login) |
| `mailer` | Sends emails with the mailer of the `MailerSettings` (`->sendTextMail()`) |
| `getNavigation()` | The navigation of the request (`ActraBackend::createNavigation()`) |
| `session`, `authSession`, `viewContext` | yuf's session objects and `ViewContext` |
| `viewContext->documentRoot` | The document root of the web server with a trailing slash, e.g. for files written below it (in views also `$this->context->documentRoot`) |
| `userController` | `->deleteUser(userId:)` (404 for a user outside the scope) |
| `requireUserInScope(userId:)`, `userScopeGuard` | A user given by the request, 404 if unknown or outside the `UserScope` ([users.md](users.md#restricting-user-management-multi-tenant)); `->restrictUserQuery()` and `->filterGroups()` for own lists of users and groups, `->assignableGroups()` for groups to assign |

A project view that works on a user given by the request gets it with `requireUserInScope()`, never with
`repositories->users()->selectById()`, so the `UserScope` applies.

Outside a request (CLI scripts), create the backend with `ActraBackend::fromApp(app: $cliApp, …)` and yuf's `CliApp`
([README.md](../README.md#cron-jobs)), then use `$actraBackend->getRepositories()` and
`$actraBackend->createMailer(responseSender: new NativeResponseSender())`.

The values of a search form come from the posted form (`reset` and `find` from the query string), and tables and
search forms keep their state in the session. New services of the backend are added to `BackendViewContext`, so these
constructors do not change again.

## Footer links

The page footer shows the link to the website (`ActraBackendSettings::$frontendHref`, text
`LayoutMessages::$frontendLink`) and then the links of `footerLinks:` (imprint, privacy policy). The backend calls
`BackendFooterLinks::listFooterLinks()` once per page with the language of the request. The authentication pages show
all links in `.auth-footer`; the pages after login keep the website link in `.section-top` and show the footer links
in `.site-footer` after `<main>`. Without links there is no footer.

`backendName`, `frontendHref` and the label and URL of a `FooterLink` are plain text: the backend escapes them. A URL
must be an http(s) URL or a path starting with `/` (`FooterLink::isAllowedHref()`), otherwise the constructor throws
an `InvalidArgumentException` at bootstrap.

```php
final readonly class LegalFooterLinks implements BackendFooterLinks
{
    public function listFooterLinks(Language $language): array
    {
        return match ($language->code) {
            'de' => [
                new FooterLink(label: 'Impressum', href: '/de/impressum.html'),
                new FooterLink(label: 'Datenschutz', href: '/de/datenschutz.html'),
            ],
            default => [
                new FooterLink(label: 'Imprint', href: '/en/imprint.html'),
                new FooterLink(label: 'Privacy policy', href: '/en/privacy.html'),
            ],
        };
    }
}

new ActraBackendSettings(/* … */, sharedLogin: null, footerLinks: new LegalFooterLinks(), /* … */);
```

## Page notices

Notices above the content of every page after login (also `ConfirmationView`, not on the login pages), e.g. a support
session, a maintenance window or a trial period. A project passes a `PageNoticeProvider` as
`ActraBackendSettings::$pageNoticeProvider`; the backend calls it once per such page, after the access check of the
view. It runs on every page: keep it cheap. A view adds its own notices with `addPageNotice()` in
`prepareHtmlDocument()`; they follow the notices of the provider. Each notice is a `.msg` block of its
`PageNoticeLevelEnum` (`msg-note`, `msg-success`, `msg-warning`, `msg-error`); `isLiveRegion: true` announces it to
screen readers.

The content is `HtmlText`: `HtmlText::fromText()` is escaped, `HtmlText::fromHtml()` is trusted HTML of the project
(e.g. a form with CSRF token). Never pass user data with `fromHtml()`; use `fromText()` or yuf's `fromSanitizedHtml()`.

```php
final readonly class SupportNoticeProvider implements PageNoticeProvider
{
    public function listNotices(BackendViewContext $context): array
    {
        $supportSession = $this->supportSessions->findActive(); // Cached per request
        if ($supportSession === null) {
            return [];
        }

        return [new PageNotice(
            level: PageNoticeLevelEnum::WARNING,
            content: HtmlText::fromText(text: 'Support access until ' . $supportSession->endTime),
        )];
    }
}

new ActraBackendSettings(/* … */, pageNoticeProvider: new SupportNoticeProvider(/* … */));
```

## Breadcrumb

With `useNavigator: true`, a view shows the pages visited before it as breadcrumb (kept in the session with their
absolute paths, so project pages and backend pages link each other on every route; `?reset` in a link or
`resetNavigator: true` restarts it). A page reached directly (bookmark, link in an email) then shows the trail
of whatever was visited before. A view that knows its parents declares them instead; they replace the trail, and the
trail restarts at this page for the views that follow:

```php
use actra\backend\libs\common\BreadcrumbItem;
use actra\backend\libs\common\BreadcrumbItemCollection;

protected function getBreadcrumbParents(): ?BreadcrumbItemCollection
{
    // called when the page is rendered, after prepareHtmlDocument() has loaded the subscription
    return new BreadcrumbItemCollection(
        new BreadcrumbItem(title: $this->event->title, href: $this->eventPath($this->event->id)),
        new BreadcrumbItem(
            title: '#' . $this->getSubscription()->id,
            href: $this->subscriptionPath($this->getSubscription()->id),
        ),
    );
}
```

Titles and links are plain text and escaped; the current page is the page title of the view.

## Confirmation Dialog for Destructive Actions

Destructive actions run only on POST. The backend JavaScript (`initDialog()`, `src/assets/js/modules/dialog.js`)
enhances a link to a server-side confirmation page: without JavaScript the link opens the confirmation page with the
POST form; with JavaScript the `#dialog` modal opens, and on confirm the script fetches that page, submits its form
by POST and follows the redirect of the server. No form is needed on the page with the link. The fetch needs
`connect-src 'self'` in the CSP (`$app->withCsp(cspPolicySettings: new CspPolicySettings(connectSrc: "'self'"))`);
with yuf's default `'none'` the dialog falls back to opening the confirmation page.

```html
<!-- href = confirmation page, data-form = CSS selector of its POST form -->
<a href="/backend/userDelete-5.html" class="btn btn-danger" data-action="confirm-deletion"
   data-form="main form" data-confirm="Really delete Jane Doe?">Delete</a>
```

The confirmation page (`userDelete-5.html`) shows the message and a normal (yuf) POST form with CSRF token and a
submit button. Its processing redirects after success.

- The script submits the fields of the form natively (a hidden form, URL-encoded), including the CSRF token and the
  name of the first named submit button. The browser loads the page the server redirects to exactly once, so a page
  can show a value only once (e.g. a new API key from the session); a re-rendered page with an error is shown as is.
- If the confirmation page cannot be fetched or has no such form, the browser navigates to the confirmation page.
- Without `data-form`, the previous behaviour stays: a confirmation navigates to the `href` (GET, legacy).
- The `#dialog` element (`.dialog-message`, `[data-action="modal-submit"]`, `[data-action="modal-cancel"]`) is part of
  the default page template. `data-confirm` sets the message.
- `data-confirm-label` (optional) sets the text of the confirm button while the dialog is open (as plain text, no
  HTML); on close or cancel the button gets its template text back ("Yes, delete" / "Ja, löschen"). Use it for actions
  that are not a deletion:

```html
<a href="/backend/subscriptionCancel-42.html" class="btn btn-danger" data-action="confirm-deletion"
   data-form="main form" data-confirm="Really cancel the subscription?"
   data-confirm-label="Yes, cancel">Cancel subscription</a>
```

The same pattern also protects state-changing actions that are not deletions. A confirmation page with fields
(`createFields()`, e.g. the "valid until" date of `userGenerateApiKey-5.html` and `profileGenerateApiKey.html`) is
linked without `data-action`: the dialog would submit its form unseen.

### Confirmation page of a project

A project view based on `ConfirmationView` is such a confirmation page, with the template and the look of the
confirmation pages of the backend (no template in the project). A GET request shows the page and runs nothing; only a
POST of its form with the CSRF token of the session runs `confirm()` once and redirects to the URI it returns. The
route needs a session (CSRF token; otherwise a `LogicException`).

```php
use actra\backend\BackendViewContext;
use actra\backend\ConfirmationView;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlText;

final class subscriptionCancel extends ConfirmationView
{
    private ?Subscription $subscription = null;

    protected const int MAX_ALLOWED_PATH_VARS = 1;

    public function __construct(BackendViewContext $context, private readonly SubscriptionRepository $subscriptions)
    {
        parent::__construct(context: $context, requiredViewGroupName: 'events');
    }

    protected static function getRequiredAccessRights(): AccessRightCollection
    {
        return AccessRightCollection::createFromStringArray(input: ['manage_events']);
    }

    // Called first: NotFoundException before anything else if the record does not exist
    protected function prepareConfirmation(): void
    {
        $this->getSubscription();
    }

    private function getSubscription(): Subscription
    {
        return $this->subscription ??= $this->subscriptions->selectById(id: $this->getRequiredPathVarAsInt(nr: 1))
            ?? throw new NotFoundException();
    }

    protected function getPageTitle(): HtmlText
    {
        return HtmlText::fromText(text: 'Cancel subscription');
    }

    // Plain text, escaped when rendered
    protected function getQuestion(): string
    {
        return 'Really cancel the subscription of ' . $this->getSubscription()->name . '?';
    }

    protected function getConfirmLabel(): string
    {
        return 'Cancel subscription';
    }

    protected function getCancelLink(): string
    {
        return '/de/events/subscription-' . $this->getSubscription()->id . '.html';
    }

    // Optional: fields before the confirm button (list<FormField>), checked further in validateFields()
    // protected function createFields(): array { return [$this->reasonField]; }

    // Runs only on a valid POST; returns the redirect target
    protected function confirm(): string
    {
        $this->subscriptions->cancel(id: $this->getSubscription()->id);

        return '/de/events/subscriptions.html?cancelled';
    }
}
```

```html
<a href="/de/events/subscriptionCancel-42.html" class="btn btn-danger" data-action="confirm-deletion"
   data-form="main form" data-confirm="Really cancel the subscription?"
   data-confirm-label="Yes, cancel">Cancel subscription</a>
```
