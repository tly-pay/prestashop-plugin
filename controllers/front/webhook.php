<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Persists this installation's signed callbacks, applies the authoritative Payment status to the
 * cart's orders and acknowledges them; Events of other installations or unknown Payments are
 * acknowledged unsaved. An own Payment whose creation response was lost is first bound by replaying
 * its saved creation request. TLY Pay's signed connection check is answered with the module and
 * PrestaShop versions, whether the module is enabled, and an acknowledgment header; its body is
 * printed byte for byte because the acknowledgment signs it.
 */
class TlypayWebhookModuleFrontController extends ModuleFrontController
{
    private const MAX_BODY_BYTES = 65536;

    public function init()
    {
        header('Cache-Control: no-store');
        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        $answer = $this->handle((string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            isset($_SERVER['CONTENT_LENGTH']) ? (string) $_SERVER['CONTENT_LENGTH'] : null,
            is_string($raw) ? $raw : '', [
                'id' => (string) ($_SERVER['HTTP_X_TLY_WEBHOOK_ID'] ?? ''),
                'timestamp' => (string) ($_SERVER['HTTP_X_TLY_WEBHOOK_TIMESTAMP'] ?? ''),
                'signature' => (string) ($_SERVER['HTTP_X_TLY_WEBHOOK_SIGNATURE'] ?? ''),
            ], time());
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($answer['body'] !== '') {
            header('Content-Type: application/json');
            // Exact JSON answer of a server-to-server request; its acknowledgment signs these bytes.
            echo $answer['body'];
        }
        exit;
    }

    /**
     * Maps one callback to its HTTP answer.
     * @param array{id: string, timestamp: string, signature: string} $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function handle(string $method, ?string $contentLength, string $raw, array $headers, int $nowSecs): array
    {
        // init() answers before Controller::init(), which builds PrestaShop's service container, and
        // FrontController::init(), which registers this controller; cart totals, invoices and emails find
        // the container through the context controller.
        if ($this->getContainer() === null) {
            $this->container = $this->buildContainer();
        }
        $this->context->controller = $this;
        if ($method !== 'POST') {
            return ['status' => 405, 'body' => '', 'headers' => []];
        }
        if (($contentLength !== null && (!ctype_digit($contentLength) || (int) $contentLength > self::MAX_BODY_BYTES))
            || strlen($raw) > self::MAX_BODY_BYTES) {
            return ['status' => 413, 'body' => '', 'headers' => []];
        }
        try {
            \TlyPay\PrestaShop\ReleaseConfig::current();
            $shopId = (int) $this->context->shop->id;
            $shopUrl = $this->module->shopUrl($shopId);
            $intake = $this->module->webhookIntake();
            $synchronizer = $this->module->synchronizer();
            $check = new \TlyPay\PrestaShop\ConnectionCheck((string) $this->module->version, _PS_VERSION_,
                (bool) $this->module->active);
        } catch (\Throwable) {
            return ['status' => 503, 'body' => '', 'headers' => []];
        }
        return $intake->respond($shopId, $shopUrl, $raw, $headers['id'], $headers['timestamp'], $headers['signature'],
            $nowSecs, \TlyPay\PrestaShop\WebhookVerifier::TOLERANCE_SECS,
            static function (string $eventId, string $reason): void {
                if ($reason === \TlyPay\PrestaShop\WebhookEventRepository::EVENT_CONFLICT) {
                    PrestaShopLogger::addLog('TLY Pay ignored Webhook Event ' . $eventId
                        . ' because an Event with this ID and other content is already saved.', 3, null, 'TlyPay');
                    return;
                }
                if ($reason === \TlyPay\PrestaShop\WebhookEventRepository::ASSOCIATION_MISMATCH) {
                    PrestaShopLogger::addLog('TLY Pay saved Webhook Event ' . $eventId
                        . ' for review because its Payment does not match the cart.', 3, null, 'TlyPay');
                    return;
                }
                PrestaShopLogger::addLog('TLY Pay acknowledged Webhook Event ' . $eventId
                    . ' for a Payment of this installation without a cart.', 2, null, 'TlyPay');
            }, static function (int $cartId, string $status, int $version) use ($synchronizer, $shopId, $shopUrl): void {
                $synchronizer->reconcile($shopId, $cartId, $shopUrl, $status, $version);
            }, $check);
    }
}
