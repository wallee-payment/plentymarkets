<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * What the shop believes the approved session should cost, rebuilt at approval time and compared
 * against the session before anything is charged.
 *
 * This is the shop's half of the approval-race defence. Between the wallet asking for shipping
 * rates and the merchant's answer arriving, a customer can approve a payment whose total is
 * already stale; comparing an independently rebuilt expectation against the approved session is
 * what catches that, and it is why the comparison is performed inside processing rather than
 * offered as a helper a shop might forget to call.
 *
 * **This is not the creation context replayed.** It is a separate type precisely so that it cannot
 * be: rebuild it from current cart state, for the wallet's address, at approval time.
 *
 * ## The shipping-line trap
 *
 * The rebuilt cart **must contain a shipping line for the option the customer selected in the
 * wallet**. Selecting an option makes the Portal add a shipping line to the session that the
 * original cart never had, so an expectation built without one is short by exactly the shipping
 * cost — and reconciliation then rejects **every** otherwise successful checkout, failing at the
 * precise moment it exists to protect.
 *
 * Re-derive that cost from the selected option's identifier rather than reading back a quote
 * stored during the callback: storing one would have made the callback stateful, which it must
 * never be. Re-deriving is cheap here — this runs after approval, with no wallet timeout to meet.
 */
final readonly class ExpectedContext
{
    use JsonStringableTrait;

    /**
     * @param string $currencyCode The ISO 4217 currency the shop expects the session to be
     *        denominated in. A currency that differs from the session's is a mismatch in itself,
     *        not a detail to convert around.
     * @param LineItemCollection $lineItems The rebuilt cart, **including a shipping line for the
     *        selected option**. Reconciliation reports which check failed, so an omitted shipping
     *        line surfaces as exactly that rather than as an unexplained amount difference.
     * @param float $expectedGrandTotal The total the shop expects, tax included — the cart plus the
     *        cost of the selected shipping option. Amounts are compared at the currency's own
     *        precision rather than with `==`, so an expectation derived by ordinary arithmetic will
     *        not be rejected over floating-point noise.
     * @param string|null $selectedShippingOptionId The identifier of the shipping option this
     *        expectation was built for, which must be the one the session reports as selected.
     *        Null only when the checkout genuinely involves no shipping at all — a digital-goods
     *        cart, for instance. Leaving it null for a physical order is the trap described above.
     */
    public function __construct(
        public CurrencyCode $currencyCode,
        public LineItemCollection $lineItems,
        public float $expectedGrandTotal,
        public ?string $selectedShippingOptionId = null,
    ) {
    }

    /**
     * The shipping line in the rebuilt cart, if there is one.
     *
     * Reconciliation uses this to tell "the shop forgot the wallet's shipping line" apart from "the
     * amounts genuinely disagree" — two failures with the same symptom and completely different
     * fixes.
     *
     * @return LineItem|null The first line item of type `SHIPPING`, or null when the rebuilt cart
     *         has none.
     */
    public function findShippingLine(): ?LineItem
    {
        foreach ($this->lineItems as $lineItem) {
            if ($lineItem->type === LineItem::TYPE_SHIPPING) {
                return $lineItem;
            }
        }

        return null;
    }
}
