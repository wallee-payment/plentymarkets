<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * What a shop plugin reports back after creating the local order for an approved session: the
 * reference the order can be found by, what the shop expects that order to cost, and where the
 * customer goes once the payment succeeds or fails.
 *
 * All of it is needed before anything is charged. The expectation is reconciled against the
 * approved session, and the reference and both URLs are sent with the processing call. The URLs
 * come from here because this is the moment the order exists, so they can point at it.
 */
final readonly class ProvisioningResult
{
    use JsonStringableTrait;

    /**
     * @param string $merchantReference The shop's **deterministic** order identifier — its own
     *        order ID, not a random or sequential value minted for this call. Determinism is what
     *        makes the transaction webhook resolvable: it arrives carrying this reference, and the
     *        shop looks the order up by it directly, with no secondary mapping table to keep in
     *        step. It is also what makes a duplicate return safe, because a refresh re-derives the
     *        same reference instead of producing a second order. It is passed through to the API
     *        unmodified.
     * @param ExpectedContext $expectedContext What the shop expects the approved session to cost,
     *        rebuilt from current cart state for the wallet's address. Read
     *        {@see ExpectedContext} before building it — an expectation missing the wallet's
     *        shipping line fails every successful checkout.
     * @param Url $successUrl Where the customer's browser goes after a successful payment,
     *        typically the order's confirmation page.
     * @param Url $failureUrl Where the customer's browser goes after a failed or declined payment.
     *        The order still exists at that point; the failed-transaction webhook cancels it.
     * @throws \InvalidArgumentException If the merchant reference is blank. A blank reference
     *         produces a transaction nothing can be matched back to, and the failure would only
     *         surface much later, when a webhook arrives for an order that cannot be found.
     */
    public function __construct(
        public string $merchantReference,
        public ExpectedContext $expectedContext,
        public Url $successUrl,
        public Url $failureUrl,
    ) {
        if (trim($merchantReference) === '') {
            throw new \InvalidArgumentException('Merchant reference must not be blank.');
        }
    }
}
