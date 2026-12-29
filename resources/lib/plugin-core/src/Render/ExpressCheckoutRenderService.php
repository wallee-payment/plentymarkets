<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Render;

use Wallee\PluginCore\ExpressCheckout\SessionToken;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * Puts the Express Checkout wallet widget on the page.
 *
 * The counterpart of {@see IntegratedPaymentRenderService} for Express Checkout, in the same
 * three shapes: `renderHtml()` for server-side rendered pages, `renderJs()` for shop plugins that
 * place their own container, and `getMetadata()` for reactive frontends that boot the handler
 * script themselves.
 *
 * ## The session is created when the widget scrolls into view
 *
 * Rendering the page creates nothing. The rendered script watches the container, and only when it
 * comes near the viewport does it POST to the shop's session endpoint. That endpoint calls
 * {@see \Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService::createSession()}
 * and answers with {@see renderSessionResponse()}; the script then loads the wallet buttons with
 * the token. A visitor who never scrolls to the widget creates no session on the
 * Wallee Portal.
 *
 * The endpoint is the shop's: same origin as the page (the script sends the session cookie, so
 * the endpoint knows the cart), rate limited, and protected against cross-site requests the way
 * the shop protects its other POST routes — a form key in the URL, for example.
 *
 * ## Decided here rather than in each shop plugin
 *
 * - **The settings toggle.** When Express Checkout is switched off, every method renders nothing
 *   and `getMetadata()` returns null, and each of those is logged at debug level. The session
 *   endpoint should check {@see isEnabled()} as well.
 * - **The script host.** The handler script is loaded from the configured Wallee
 *   Portal origin, so a shop pointed at staging loads the staging widget.
 * - **Failures and cancellations stay quiet.** When the widget fails — no eligible wallet, an
 *   unsupported browser, a blocked script, a failed session endpoint — the rendered code hides the
 *   container and writes the error to the browser console. When the customer cancels in the
 *   wallet, it writes to the console and leaves the buttons in place. No message is shown to the
 *   customer either way: standard checkout stays on the page.
 *
 * ## A changed cart needs a new session
 *
 * A session keeps the cart it was created with. When the cart can change on the page — a quantity
 * selector on a product page, for example — the shop plugin calls
 * `window.ExpressCheckoutWidget.reload(containerId)` after the change. The rendered script then
 * empties the container, asks the session endpoint for a new session, and loads the buttons with
 * its token. Before the widget has scrolled into view, the call does nothing: no session exists
 * yet, and the first one is created from the cart as it is then. An answer to an earlier request
 * that arrives after a reload is ignored.
 *
 * Reactive frontends using {@see getMetadata()} request sessions themselves, so they request a new
 * one the same way.
 *
 * What reaches the browser is the session endpoint, the layout options and — from the endpoint —
 * the session token. The session UUID, the Wallee Portal's session ID, the cart and
 * the customer's address have no way in.
 */
#[LogContext(domain: 'express_checkout', subdomain: 'render')]
final class ExpressCheckoutRenderService
{
    use DomainLoggerTrait;

    /**
     * Where the handler script lives, relative to the Wallee Portal origin.
     */
    public const SCRIPT_PATH = '/assets/payment/express-checkout-handler.js';

    /**
     * How far outside the viewport the container may still be when the session is requested.
     *
     * Creating the session takes a round trip to the shop and one to the Wallee
     * Portal; starting a little early means the buttons are usually ready when the customer sees
     * the container.
     */
    public const PRELOAD_MARGIN = '200px';

    /**
     * @param Settings $settings The shop's settings: the feature toggle and the Portal base URL.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private readonly Settings $settings,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Whether the merchant has switched Express Checkout on.
     *
     * The session endpoint should consult this before creating a session.
     */
    public function isEnabled(): bool
    {
        return $this->settings->isExpressCheckoutEnabled();
    }

    /**
     * Returns the data a reactive frontend needs to boot the widget itself, or null when Express
     * Checkout is switched off.
     *
     * The frontend requests the session from `sessionEndpointUrl` once the container is visible,
     * then calls `ExpressCheckoutHandler.load(containerId, sessionToken, layout)`.
     *
     * @param Url $sessionEndpointUrl The shop's session endpoint, on the page's own origin.
     * @param ExpressCheckoutRenderOptions|null $options Container and layout; defaults apply when null.
     */
    public function getMetadata(
        Url $sessionEndpointUrl,
        ?ExpressCheckoutRenderOptions $options = null,
    ): ?ExpressCheckoutWidgetData {
        if (!$this->isEnabled()) {
            $this->logger->debug("Express Checkout widget data withheld: the feature is disabled.");

            return null;
        }

        $options ??= new ExpressCheckoutRenderOptions();

        return new ExpressCheckoutWidgetData(
            $this->getScriptUrl(),
            $sessionEndpointUrl,
            $options->containerId,
            $options->maxColumns,
            $options->maxRows,
        );
    }

    /**
     * Renders the widget container and the script tags that fill it, or an empty string when
     * Express Checkout is switched off.
     *
     * @param Url $sessionEndpointUrl The shop's session endpoint, on the page's own origin.
     * @param ExpressCheckoutRenderOptions|null $options Container, layout and CSP nonce; defaults apply when null.
     */
    public function renderHtml(Url $sessionEndpointUrl, ?ExpressCheckoutRenderOptions $options = null): string
    {
        if (!$this->isEnabled()) {
            $this->logger->debug("Express Checkout widget not rendered: the feature is disabled.");

            return '';
        }

        $options ??= new ExpressCheckoutRenderOptions();

        return sprintf("<div id=\"%s\"></div>\n", $options->containerId) . $this->renderScripts($sessionEndpointUrl, $options);
    }

    /**
     * Renders only the script tags, for shop plugins that place the container themselves, or an
     * empty string when Express Checkout is switched off.
     *
     * The container must exist in the document before these tags run. The script looks it up by
     * ID and, when the handler or the session endpoint fails, hides it.
     *
     * @param Url $sessionEndpointUrl The shop's session endpoint, on the page's own origin.
     * @param ExpressCheckoutRenderOptions|null $options Container, layout and CSP nonce; defaults apply when null.
     */
    public function renderJs(Url $sessionEndpointUrl, ?ExpressCheckoutRenderOptions $options = null): string
    {
        if (!$this->isEnabled()) {
            $this->logger->debug("Express Checkout widget script not rendered: the feature is disabled.");

            return '';
        }

        return $this->renderScripts($sessionEndpointUrl, $options ?? new ExpressCheckoutRenderOptions());
    }

    /**
     * Builds the session endpoint's response body from the session the endpoint just created.
     *
     * The endpoint answers with this, HTTP 200 and `Content-Type: application/json`. It carries the
     * session token and nothing else.
     *
     * @param SessionToken $sessionToken The widget credential from the created session.
     * @return string The JSON body: `{"sessionToken": "…"}`.
     */
    public function renderSessionResponse(SessionToken $sessionToken): string
    {
        return json_encode(['sessionToken' => $sessionToken->value], JSON_THROW_ON_ERROR);
    }

    private function renderScripts(Url $sessionEndpointUrl, ExpressCheckoutRenderOptions $options): string
    {
        $scriptSrc = htmlspecialchars((string) $this->getScriptUrl(), ENT_QUOTES, 'UTF-8');
        $nonceAttr = $options->nonce !== null
            ? ' nonce="' . htmlspecialchars($options->nonce, ENT_QUOTES, 'UTF-8') . '"'
            : '';

        // The container ID is vetted by the options constructor; the endpoint is the shop's own
        // URL, encoded as a JavaScript string literal with every character that could close the
        // literal or the script element escaped.
        $containerLiteral = $this->toJsString($options->containerId);
        $endpointLiteral = $this->toJsString($sessionEndpointUrl->value);
        $marginLiteral = $this->toJsString(self::PRELOAD_MARGIN . ' 0px');
        $layout = $this->renderLayout($options);

        return <<<HTML
<script src="{$scriptSrc}"{$nonceAttr}></script>
<script{$nonceAttr}>
    (function () {
        var containerId = {$containerLiteral};
        var container = document.getElementById(containerId);
        if (!container) {
            console.error("Express Checkout widget unavailable", "no element with ID " + containerId);
            return;
        }
        var hide = function (error) {
            container.style.display = "none";
            console.error("Express Checkout widget unavailable", error);
        };
        if (!window.ExpressCheckoutHandler) {
            hide("handler script did not load");
            return;
        }
        var started = false;
        var attempt = 0;
        var start = function () {
            if (started) {
                return;
            }
            started = true;
            var current = ++attempt;
            fetch({$endpointLiteral}, {
                method: "POST",
                credentials: "same-origin",
                headers: { "Accept": "application/json" }
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error("session endpoint answered " + response.status);
                }
                return response.json();
            }).then(function (data) {
                if (current !== attempt) {
                    return;
                }
                if (!data || typeof data.sessionToken !== "string" || data.sessionToken === "") {
                    throw new Error("session endpoint returned no session token");
                }
                window.ExpressCheckoutHandler.load(containerId, data.sessionToken, {
{$layout}                    onError: hide,
                    onCancel: function (cancellation) {
                        console.info("Express Checkout cancelled", cancellation);
                    }
                });
            }).catch(function (error) {
                if (current === attempt) {
                    hide(error);
                }
            });
        };
        var widgets = window.ExpressCheckoutWidget = window.ExpressCheckoutWidget || {
            reloaders: {},
            reload: function (id) {
                var reload = window.ExpressCheckoutWidget.reloaders[id];
                if (!reload) {
                    console.error("Express Checkout widget unavailable", "no widget rendered in " + id);
                    return;
                }
                reload();
            }
        };
        widgets.reloaders[containerId] = function () {
            if (!started) {
                return;
            }
            started = false;
            container.innerHTML = "";
            container.style.display = "";
            start();
        };
        if (!("IntersectionObserver" in window)) {
            start();
            return;
        }
        var observer = new IntersectionObserver(function (entries) {
            for (var i = 0; i < entries.length; i++) {
                if (entries[i].isIntersecting) {
                    observer.disconnect();
                    start();
                    return;
                }
            }
        }, { rootMargin: {$marginLiteral} });
        observer.observe(container);
    })();
</script>
HTML;
    }

    private function getScriptUrl(): Url
    {
        return new Url($this->settings->getPortalOrigin()->value . self::SCRIPT_PATH);
    }

    /**
     * The layout entries of the handler's options object, one per line, each ending in a comma so
     * the callbacks can always follow.
     */
    private function renderLayout(ExpressCheckoutRenderOptions $options): string
    {
        $lines = '';
        if ($options->maxColumns !== null) {
            $lines .= sprintf("                    maxColumns: %d,\n", $options->maxColumns);
        }
        if ($options->maxRows !== null) {
            $lines .= sprintf("                    maxRows: %d,\n", $options->maxRows);
        }

        return $lines;
    }

    /**
     * Encodes a value as a JavaScript string literal that is safe inside an inline script element.
     */
    private function toJsString(string $value): string
    {
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
        $encoded = json_encode($value, $flags);
        if ($encoded === false) {
            throw new \InvalidArgumentException('Value cannot be encoded as a JavaScript string.');
        }

        return $encoded;
    }
}
