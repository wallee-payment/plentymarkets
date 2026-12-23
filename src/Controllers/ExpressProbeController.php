<?php
namespace Wallee\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Wallee\Services\ExpressProbeService;

/**
 * TEMPORARY TEST CODE, never part of a release. See ExpressProbeService.
 */
class ExpressProbeController extends Controller
{
    /**
     * The MD5 hash of the random token that every request needs.
     */
    const TOKEN_HASH = '0aaaeaa27eecfc4b44dbc91c05e7e42e';

    private $response;

    public function __construct(Response $response)
    {
        $this->response = $response;
    }

    public function run(Request $request)
    {
        if (! $this->isAllowed($request)) {
            return $this->json(null, 404);
        }
        try {
            /** @var ExpressProbeService $service */
            $service = pluginApp(ExpressProbeService::class);
            $variationId = (int) $request->input('variationId');
            $iso = (string) $request->input('country');
            $option = ['id' => (int) $request->input('optionId'), 'amount' => (float) $request->input('amount')];
            switch ((string) $request->input('action')) {
                case 'quotes':
                    return $this->json($service->quotes($variationId));
                case 'countries':
                    return $this->json($service->countries($variationId));
                case 'switch':
                    return $this->json($service->switchBasket($iso, $option['id']));
                case 'order':
                    return $this->json($service->placeOrder($variationId, $iso, $option));
                case 'cancel':
                    return $this->json($service->cancelOrder());
            }
            return $this->json(['error' => 'Unknown action'], 400);
        } catch (\Throwable $e) {
            return $this->json(['error' => get_class($e) . ': ' . $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
        }
    }

    /**
     * Reports what arrives of a request like the Portal's, with the HTTP status asked for.
     */
    public function callback(Request $request)
    {
        if (! $this->isAllowed($request)) {
            return $this->json(null, 404);
        }
        $body = (string) $request->getContent();

        return $this->json([
            'length' => strlen($body),
            'md5' => md5($body),
            'sessionUuid' => (string) $request->get('sessionUuid', '')
        ], (int) $request->get('status', 200));
    }

    private function isAllowed(Request $request): bool
    {
        return md5((string) $request->header('X-Express-Test')) === self::TOKEN_HASH;
    }

    private function json($data, int $status = 200)
    {
        return $this->response->make(json_encode($data), $status, ['Content-Type' => 'application/json']);
    }
}
