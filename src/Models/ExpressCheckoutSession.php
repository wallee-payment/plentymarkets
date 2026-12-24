<?php
namespace Wallee\Models;

use Plenty\Modules\Plugin\DataBase\Contracts\Model;

/**
 * An Express Checkout session: what the plugin has to remember between creating it, answering
 * the Portal's shipping callback and placing the order.
 *
 * @property int $id
 * @property string $sessionUuid Names the session in the return and callback URLs.
 * @property int $sessionId The session's ID in the Portal.
 * @property int $spaceId
 * @property string $status One of the STATUS_ constants.
 * @property string $basketFingerprint Identifies the basket the session was created for.
 * @property string $quotes The delivery options, as JSON.
 * @property int $orderId 0 until the order is placed.
 * @property int $transactionId 0 until known.
 * @property string $redirectUrl Where the customer goes after the session was processed.
 * @property int $createdAt
 */
class ExpressCheckoutSession extends Model
{

    /** The customer has not come back from the wallet yet. */
    const STATUS_CREATED = 'created';

    /** The order is placed, its payment is being processed. */
    const STATUS_ORDERED = 'ordered';

    /** The payment was processed. */
    const STATUS_PROCESSED = 'processed';

    /** Nothing was charged and the order, if there was one, is cancelled. */
    const STATUS_FAILED = 'failed';

    /** It is not known whether the payment was processed, the webhook will tell. */
    const STATUS_UNCLEAR = 'unclear';

    public $id = 0;

    public $sessionUuid = '';

    public $sessionId = 0;

    public $spaceId = 0;

    public $status = self::STATUS_CREATED;

    public $basketFingerprint = '';

    public $quotes = '';

    public $orderId = 0;

    public $transactionId = 0;

    public $redirectUrl = '';

    public $createdAt = 0;

    protected $textFields = [
        'quotes',
        'redirectUrl'
    ];

    /**
     *
     * @return string
     */
    public function getTableName(): string
    {
        return 'wallee::ExpressCheckoutSession';
    }
}
