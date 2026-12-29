<?php
namespace Wallee\Controllers;

use Plenty\Plugin\CachingRepository;
use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Plenty\Plugin\Log\Loggable;
use Wallee\Services\ExpressCheckoutService;

/**
 * The endpoints of Express Checkout: two for the PWA, one for the Portal.
 */
class ExpressCheckoutController extends Controller
{

    use Loggable;

    /**
     * How often the Portal may ask for the delivery options of one session, per minute.
     */
    const MAX_SHIPPING_CALLBACKS = 60;

    /**
     *
     * @var Response
     */
    private $response;

    /**
     *
     * @var ExpressCheckoutService
     */
    private $expressCheckoutService;

    /**
     *
     * @var CachingRepository
     */
    private $cache;

    /**
     * Constructor.
     *
     * @param Response $response
     * @param ExpressCheckoutService $expressCheckoutService
     * @param CachingRepository $cache
     */
    public function __construct(Response $response, ExpressCheckoutService $expressCheckoutService, CachingRepository $cache)
    {
        $this->response = $response;
        $this->expressCheckoutService = $expressCheckoutService;
        $this->cache = $cache;
    }

    /**
     * Creates a session for the current basket. The PWA shows no buttons without a session token.
     *
     * @return Response
     */
    public function createSession()
    {
        try {
            $session = $this->expressCheckoutService->createSession();
        } catch (\Throwable $e) {
            $this->logException(__METHOD__, $e);
            $session = ['sessionToken' => null, 'reason' => 'an error occurred, see the log in the backend'];
        }

        return $this->json($session);
    }

    /**
     * Places and pays the order once the customer has approved the payment in the wallet.
     *
     * @param Request $request
     * @return Response
     */
    public function complete(Request $request)
    {
        try {
            return $this->json($this->expressCheckoutService->complete((string) $request->input('sessionUuid')));
        } catch (\Throwable $e) {
            $this->logException(__METHOD__, $e);
            return $this->json(['status' => 'failed']);
        }
    }

    /**
     * Answers the Portal with the delivery options for the address chosen in the wallet.
     *
     * @param Request $request
     * @return Response
     */
    public function shippingOptions(Request $request)
    {
        try {
            $session = $this->expressCheckoutService->findSession((string) $request->get('sessionUuid', ''));
            if (is_null($session)) {
                return $this->json(null, 404);
            }

            $cacheKey = 'walleeExpressShipping_' . $session->id . '_' . date('YmdHi');
            $calls = (int) $this->cache->get($cacheKey, 0) + 1;
            if ($calls > self::MAX_SHIPPING_CALLBACKS) {
                return $this->json(null, 429);
            }
            $this->cache->put($cacheKey, $calls, 2);

            $answer = $this->expressCheckoutService->answerShippingCallback($session, (string) $request->getContent());
        } catch (\Throwable $e) {
            $this->logException(__METHOD__, $e);
            return $this->json(null, 500);
        }

        return $this->response->make((string) $answer['body'], (int) $answer['status'], ['Content-Type' => 'application/json']);
    }

    private function json($data, int $status = 200)
    {
        return $this->response->make(json_encode($data), $status, ['Content-Type' => 'application/json']);
    }

    private function logException(string $method, \Throwable $e)
    {
        $this->getLogger($method)->error('Wallee::ExpressCheckoutException', [
            'exceptionClass' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine()
        ]);
    }
}
