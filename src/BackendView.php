<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\backend;

use actra\backend\libs\auth\BackendLogin;
use actra\backend\libs\auth\LoggedInUserCheck;
use actra\backend\libs\common\BreadcrumbItemCollection;
use actra\backend\libs\common\CsrfLinkToken;
use actra\backend\libs\common\LanguageSwitcher;
use actra\backend\libs\common\SessionBreadcrumbTrail;
use actra\backend\settings\BackendFooterLinks;
use actra\backend\settings\PageNotice;
use actra\yuf\auth\AccessRightCollection;
use actra\yuf\core\BaseView;
use actra\yuf\core\InputParameterCollection;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\html\HtmlDataObject;
use actra\yuf\html\HtmlDataObjectCollection;
use actra\yuf\html\HtmlDocument;
use actra\yuf\html\HtmlReplacementCollection;
use actra\yuf\html\HtmlText;
use actra\yuf\security\CsrfTokenSource;
use LogicException;

/**
 * Extension point: the base of the views of the backend and of the project views in the backend layout. Projects
 * create these views through `ActraBackend::createViewFactory()`.
 */
abstract class BackendView extends BaseView
{
    /**
     * The services of the backend; `$this->context` is the `ViewContext` of yuf.
     */
    /** @var list<PageNotice> */
    private array $pageNotices = [];
    protected readonly BackendViewContext $backendContext;

    /**
     * @param ?string $requiredViewGroupName The view group of the route; `null`: that of the backend route
     *     (`ActraBackend::$viewGroup`)
     * @param array<int, string> $activeHtmlIdList
     */
    public function __construct(
        BackendViewContext $context,
        bool $forceLogout = false,
        InputParameterCollection $inputParameterCollection = new InputParameterCollection(),
        ?string $requiredViewGroupName = null,
        private readonly array $activeHtmlIdList = [],
        private readonly bool $useNavigator = false,
        private readonly bool $resetNavigator = false,
        private readonly string $legacyBreadcrumbSeparator = ' ',
    ) {
        $this->backendContext = $context;
        $actraBackend = $context->actraBackend;
        $authSession = $context->authSession;
        $myAuthUser = $context->currentUser;
        if ($forceLogout) {
            // With a shared login also on the other hosts
            new BackendLogin(context: $context)->logOut();
            $myAuthUser = null;
        }
        if ($myAuthUser !== null) {
            // In addition to the global IP whitelist (checked by `BaseView`)
            LoggedInUserCheck::check(context: $context, myAuthUser: $myAuthUser);
        }
        parent::__construct(
            context: $context->viewContext,
            requiredViewGroupName: $requiredViewGroupName ?? $actraBackend->viewGroup,
            ipWhitelist: $actraBackend->actraBackendSettings->ipWhitelist,
            authUser: $myAuthUser,
            requiredAccessRights: static::getRequiredAccessRights(),
            inputParameterCollection: $inputParameterCollection,
        );
        if ($myAuthUser !== null) {
            $context->repositories->sessions()->updateLastAction(id: $authSession->getAuthSessionId());
        }
    }

    abstract protected static function getRequiredAccessRights(): AccessRightCollection;

    /**
     * The link of an action that runs on GET with one click (no confirmation page), e.g. impersonation: it carries a
     * token for this path only (`CsrfLinkToken`), which the target view checks with `hasValidCsrfLinkToken()`.
     */
    protected function createCsrfLink(string $path): string
    {
        return $path . '?' . CsrfTokenSource::FIELD_NAME . '=' . CsrfLinkToken::create(
            csrfToken: $this->getCsrfTokenSource()->getToken(),
            path: $path,
        );
    }

    /**
     * Whether the request carries the token of a link of `createCsrfLink()` for this path.
     *
     * @param string $path The path the link was created for (the page itself)
     */
    protected function hasValidCsrfLinkToken(string $path): bool
    {
        $token = $this->context->httpRequest->getQueryString(name: CsrfTokenSource::FIELD_NAME);

        return $token !== null && CsrfLinkToken::isValid(
            csrfToken: $this->getCsrfTokenSource()->getToken(),
            path: $path,
            token: $token,
        );
    }

    private function getCsrfTokenSource(): CsrfTokenSource
    {
        return $this->context->formContext->csrfTokenSource
            ?? throw new LogicException(message: 'A link with CSRF token needs the CSRF token of the session.');
    }

    #[\Override]
    public function execute(): void
    {
        $actraBackend = $this->backendContext->actraBackend;
        $actraBackendSettings = $actraBackend->actraBackendSettings;
        $htmlDocument = $this->context->getHtmlDocument();
        $htmlDocument->templateDirectory = $actraBackend->templateDirectory;
        $this->useBackendContentFile(htmlDocument: $htmlDocument);
        $this->prepareHtmlDocument(htmlDocument: $htmlDocument);
        foreach ($this->activeHtmlIdList as $key => $val) {
            $htmlDocument->setActiveHtmlId(key: $key, val: $val);
        }
        $replacements = $htmlDocument->replacements;
        $this->addLayoutTexts(replacements: $replacements);
        $this->addLanguageSwitcher(replacements: $replacements);
        $replacements->addHtmlText(
            identifier: 'pageTitle',
            htmlText: $this->getPageTitle(),
        );
        // Project values are text: the templates escape them
        $replacements->addText(identifier: 'backendName', text: $actraBackendSettings->backendName);
        $replacements->addText(identifier: 'frontendHref', text: $actraBackendSettings->frontendHref);
        $replacements->addText(
            identifier: 'frontendName',
            text: $this->backendContext->messages->layout->frontendLink,
        );
        $this->addFooterLinks(replacements: $replacements, footerLinks: $actraBackendSettings->footerLinks);
        if (!$replacements->has(identifier: 'refreshUrl')) {
            // Only a page that continues to another URL by itself sets it (`loginShared`)
            $replacements->addHtml(identifier: 'refreshUrl', html: '');
        }
        $replacements->addHtmlDataObjectCollection(
            identifier: 'javaScriptPaths',
            htmlDataObjectCollection: $actraBackend->renderJavaScriptPaths(),
        );
        $replacements->addHtmlDataObjectCollection(
            identifier: 'stylesPaths',
            htmlDataObjectCollection: $actraBackend->renderStylesPaths(),
        );
        $this->renderBreadcrumb(
            htmlDocument: $htmlDocument,
        );
        // The layout of the authentication pages has no navigation: a logged-in user without a page of the backend
        // navigation (e.g. only rights of the project) still gets the hand-over page that continues after the login
        if (!$this->backendContext->authSession->isLoggedIn() || $htmlDocument->templateName === 'authentication') {
            $replacements->addHtml(
                identifier: 'firstPageHref',
                html: $this->backendContext->paths->login(),
            );
            $replacements->addHtmlDataObjectCollection(
                identifier: 'mainNavigation',
                htmlDataObjectCollection: null,
            );
            $replacements->addBool(
                identifier: 'isLoggedIn',
                booleanValue: false,
            );
            $this->renderPageNotices(replacements: $replacements, pageNotices: []);
            return;
        }
        $myAuthUser = $this->backendContext->getCurrentUser();
        $accessRightCollection = $this->backendContext->userScopeGuard->filterAccessRights(
            accessRightCollection: $myAuthUser->dbAuthUser->accessRightCollection,
        );
        $navigationItemCollection = $this->backendContext->getNavigation();
        $firstNavigationItem = $navigationItemCollection->getFirst(accessRightCollection: $accessRightCollection);
        if ($firstNavigationItem === null) {
            throw new UnauthorizedException();
        }
        $replacements->addHtml(
            identifier: 'firstPageHref',
            html: $firstNavigationItem->href,
        );
        $replacements->addHtmlDataObjectCollection(
            identifier: 'mainNavigation',
            htmlDataObjectCollection: $navigationItemCollection->prepareForRenderer(
                activeSubNavigationItem: $htmlDocument->isActiveHtmlIdSet(key: 1) ? $htmlDocument->getActiveHtmlId(
                    key: 1,
                ) : '',
                accessRightCollection: $accessRightCollection,
            ),
        );
        $replacements->addBool(
            identifier: 'isLoggedIn',
            booleanValue: true,
        );
        $replacements->addText(
            identifier: 'userName',
            text: $myAuthUser->getUserName(messages: $this->backendContext->messages->common),
        );
        if ($myAuthUser->isSessionChange()) {
            $replacements->addText(
                identifier: 'cancelSessionChangeLink',
                text: $this->createCsrfLink(path: $this->backendContext->paths->userImpersonateEnd()),
            );
        } else {
            $replacements->addHtml(
                identifier: 'cancelSessionChangeLink',
                html: '',
            );
        }
        $replacements->addHtml(
            identifier: 'profileHref',
            html: $this->backendContext->paths->profile(),
        );
        $replacements->addHtml(
            identifier: 'logoutHref',
            html: $this->backendContext->paths->logout(),
        );
        $replacements->addBool(
            identifier: 'hasApi',
            booleanValue: $actraBackendSettings->hasApi,
        );
        $this->renderPageNotices(
            replacements: $replacements,
            pageNotices: [
                ...$actraBackendSettings->pageNoticeProvider?->listNotices(context: $this->backendContext) ?? [],
                ...$this->pageNotices,
            ],
        );
    }

    /**
     * Shows a notice above the content of this page after login, after the notices of
     * `ActraBackendSettings::$pageNoticeProvider`; call it before `execute()` renders the layout, e.g. in
     * `prepareHtmlDocument()`.
     */
    protected function addPageNotice(PageNotice $pageNotice): void
    {
        $this->pageNotices[] = $pageNotice;
    }

    /**
     * @param list<PageNotice> $pageNotices
     */
    private function renderPageNotices(HtmlReplacementCollection $replacements, array $pageNotices): void
    {
        $htmlDataObjectCollection = new HtmlDataObjectCollection();
        foreach ($pageNotices as $pageNotice) {
            $htmlDataObject = new HtmlDataObject();
            $htmlDataObject->addText(propertyName: 'cssClass', text: $pageNotice->level->value);
            $htmlDataObject->addHtmlText(propertyName: 'content', htmlText: $pageNotice->content);
            $htmlDataObject->addBooleanValue(propertyName: 'isLiveRegion', booleanValue: $pageNotice->isLiveRegion);
            $htmlDataObjectCollection->add(htmlDataObject: $htmlDataObject);
        }
        $replacements->addHtmlDataObjectCollection(
            identifier: 'pageNotices',
            htmlDataObjectCollection: $htmlDataObjectCollection,
        );
    }

    /**
     * The pages of the backend itself render their content file of the library, not of the view directory of the
     * route (the backend route is a route of the project). A view can still choose another one in
     * `prepareHtmlDocument()` (`HtmlDocument::useContentFile()`).
     */
    private function useBackendContentFile(HtmlDocument $htmlDocument): void
    {
        if (!str_starts_with(haystack: static::class, needle: BackendViewFactory::BACKEND_VIEW_NAMESPACE)) {
            return;
        }
        $contentFilePath = __DIR__ . '/view/backend/html/'
            . substr(string: static::class, offset: strlen(string: BackendViewFactory::BACKEND_VIEW_NAMESPACE)) . '.html';
        if (is_file(filename: $contentFilePath)) {
            $htmlDocument->useContentFile(filePath: $contentFilePath);
        }
    }

    private function addLayoutTexts(HtmlReplacementCollection $replacements): void
    {
        $messages = $this->backendContext->messages;
        $layoutMessages = $messages->layout;
        $texts = [
            'skipLink' => $layoutMessages->skipLink,
            'openMenu' => $layoutMessages->openMenu,
            'closeMenu' => $layoutMessages->closeMenu,
            'languageSwitcherLabel' => $layoutMessages->languageSwitcherLabel,
            'cancelSessionChange' => $layoutMessages->cancelSessionChange,
            'myProfile' => $layoutMessages->myProfile,
            'logout' => $layoutMessages->logout,
            'deleteConfirmation' => $layoutMessages->deleteConfirmation,
            'dialogCancel' => $layoutMessages->dialogCancel,
            'dialogConfirmDelete' => $layoutMessages->dialogConfirmDelete,
        ];
        $this->addTexts(replacements: $replacements, texts: $texts);
    }

    private function addLanguageSwitcher(HtmlReplacementCollection $replacements): void
    {
        $context = $this->backendContext;
        $switchPath = $context->paths->language();
        $languageSwitcher = new LanguageSwitcher(
            languages: $context->actraBackend->languages,
            currentLanguage: $context->language,
            // A logged-in user saves the language in the profile, which wins over the session
            switchPath: $context->authSession->isLoggedIn() ? $this->createCsrfLink(path: $switchPath) : $switchPath,
            currentUri: $this->context->httpRequest->getUri(),
        );
        $replacements->addBool(identifier: 'hasLanguageSwitcher', booleanValue: $languageSwitcher->isAvailable());
        $replacements->addHtmlDataObjectCollection(
            identifier: 'languageSwitcher',
            htmlDataObjectCollection: $languageSwitcher->render(),
        );
    }

    private function addFooterLinks(HtmlReplacementCollection $replacements, ?BackendFooterLinks $footerLinks): void
    {
        $footerLinkList = $footerLinks?->listFooterLinks(language: $this->backendContext->language) ?? [];
        $htmlDataObjectCollection = new HtmlDataObjectCollection();
        foreach ($footerLinkList as $footerLink) {
            $htmlDataObject = new HtmlDataObject();
            $htmlDataObject->addText(propertyName: 'label', text: $footerLink->label);
            $htmlDataObject->addText(propertyName: 'href', text: $footerLink->href);
            $htmlDataObjectCollection->add(htmlDataObject: $htmlDataObject);
        }
        $hasFooterLinks = $footerLinkList !== [];
        $replacements->addBool(identifier: 'hasFooterLinks', booleanValue: $hasFooterLinks);
        $replacements->addBool(
            identifier: 'hasFooter',
            booleanValue: $hasFooterLinks || $this->backendContext->actraBackend->actraBackendSettings->frontendHref !== '',
        );
        $replacements->addHtmlDataObjectCollection(
            identifier: 'footerLinks',
            htmlDataObjectCollection: $htmlDataObjectCollection,
        );
    }

    /**
     * Adds plain texts (e.g. messages) as template replacements; they are encoded when rendered.
     *
     * @param array<string, string> $texts The texts by replacement identifier
     */
    protected function addTexts(HtmlReplacementCollection $replacements, array $texts): void
    {
        foreach ($texts as $identifier => $text) {
            $replacements->addHtmlText(
                identifier: $identifier,
                htmlText: HtmlText::fromText(text: $text),
            );
        }
    }

    abstract protected function prepareHtmlDocument(HtmlDocument $htmlDocument): void;

    /**
     * The path of the next login step with the page requested before the login (`?returnTo=`, see yuf's
     * `LoginTarget`), so the user gets there after the login.
     */
    protected function keepReturnPath(string $path, ?string $returnPath): string
    {
        return BackendLogin::createNextStepUri(path: $path, returnPath: $returnPath, loginRequestId: null);
    }

    abstract protected function getPageTitle(): HtmlText;

    /**
     * The parent pages of this view for the breadcrumb, from the top level down to the direct parent; `null` (default)
     * uses the trail of the visited pages (`useNavigator: true`). Called after `prepareHtmlDocument()`, so the view can
     * use the data it has loaded there. With parents, the trail of the visited pages restarts at this page.
     */
    protected function getBreadcrumbParents(): ?BreadcrumbItemCollection
    {
        return null;
    }

    private function renderBreadcrumb(HtmlDocument $htmlDocument): void
    {
        $breadcrumb = null;
        $breadcrumbParents = $this->getBreadcrumbParents();
        $currentTitleHtml = $this->getPageTitle()->render();
        if ($this->useNavigator) {
            $trail = new SessionBreadcrumbTrail(
                session: $this->backendContext->session,
                httpRequest: $this->context->httpRequest,
                pathVars: $this->context->pathVars->list(),
                navigationLevels: $htmlDocument->listActiveHtmlIds(),
                separator: $this->legacyBreadcrumbSeparator,
            );
            if ($this->resetNavigator || $breadcrumbParents !== null) {
                $trail->reset();
            }
            $trail->add(titleHtml: $currentTitleHtml);
            foreach ($trail->listNavigationLevels() as $key => $val) {
                $htmlDocument->setActiveHtmlId(key: $key, val: $val);
            }
            $breadcrumb = $trail->render();
        }
        if ($breadcrumbParents !== null) {
            $breadcrumb = $breadcrumbParents->render(
                currentTitleHtml: $currentTitleHtml,
                separator: $this->legacyBreadcrumbSeparator,
            );
        }
        $htmlDocument->replacements->addHtml(
            identifier: 'breadcrumb',
            html: $breadcrumb,
        );
    }
}
