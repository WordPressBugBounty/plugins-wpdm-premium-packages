<?php
/**
 * PayPal Payment Gateway
 *
 * Modern PayPal gateway implementation with Smart Buttons support.
 *
 * @package WPDMPP\Payment\Gateways
 * @since 7.0.0
 */

namespace WPDMPP\Payment\Gateways;

use WPDMPP\Payment\AbstractGateway;
use WPDMPP\Order\Order;
use WPDMPP\Order\OrderService;
use WPDMPP\Order\GuestOrderAccess;
use WPDMPP\Cart\CartService;

defined('ABSPATH') || exit;

class PayPalGateway extends AbstractGateway {

    /**
     * Gateway ID
     *
     * @var string
     */
    protected string $id = 'paypal';

    /**
     * Settings key
     *
     * @var string
     */
    protected string $settingsKey = 'PayPal';

    /**
     * Gateway title
     *
     * @var string
     */
    protected string $title = 'PayPal';

    /**
     * Gateway description
     *
     * @var string
     */
    protected string $description = 'Pay securely via PayPal with credit/debit cards or PayPal account.';

    /**
     * Supported features
     *
     * @var array
     */
    protected array $supports = ['recurring', 'webhooks', 'refunds'];

    /**
     * PayPal API URLs
     */
    private const API_LIVE = 'api-m.paypal.com';
    private const API_SANDBOX = 'api-m.sandbox.paypal.com';

    /**
     * Events the webhook subscribes to. A capture that was held (eCheck, review)
     * settles later through the PAYMENT.CAPTURE.* events; PayPal lists DECLINED for
     * Payments v2 and DENIED for v1, so both are taken as a refusal.
     */
    private const WEBHOOK_EVENTS = [
        'PAYMENT.SALE.COMPLETED',
        'BILLING.SUBSCRIPTION.CANCELLED',
        'BILLING.SUBSCRIPTION.SUSPENDED',
        'BILLING.SUBSCRIPTION.UPDATED',
        'BILLING.SUBSCRIPTION.EXPIRED',
        'CHECKOUT.ORDER.APPROVED',
        'PAYMENT.CAPTURE.COMPLETED',
        'PAYMENT.CAPTURE.DECLINED',
        'PAYMENT.CAPTURE.DENIED',
    ];

    private const CAPTURE_REFUSED_EVENTS = ['PAYMENT.CAPTURE.DECLINED', 'PAYMENT.CAPTURE.DENIED'];

    /**
     * Order meta listing the PayPal captures that have paid the order, so none of
     * them (a replayed capture call, a re-sent webhook) can pay it again.
     */
    private const META_SETTLED_CAPTURES = 'paypal_settled_captures';

    /**
     * Human-readable reason for the most recent PayPal API failure, surfaced to
     * the caller so checkout errors are actionable instead of generic.
     */
    private ?string $lastApiError = null;

    /**
     * Reason for the most recent API failure on this instance, or null.
     */
    public function getLastApiError(): ?string {
        return $this->lastApiError;
    }

    /**
     * Build a readable message from a PayPal error response body.
     *
     * @param mixed $body Decoded JSON body (array) or null.
     * @param int   $code HTTP status code.
     */
    private function formatApiError($body, int $code): string {
        if (is_array($body)) {
            $msg = $body['message'] ?? ($body['error_description'] ?? '');
            if (!empty($body['details'][0]) && is_array($body['details'][0])) {
                $d = $body['details'][0];
                $detail = trim(($d['issue'] ?? '') . ' ' . ($d['description'] ?? ''));
                if (!empty($d['field'])) {
                    $detail = trim($detail . ' [field: ' . $d['field'] . ']');
                }
                if ($detail !== '') {
                    $msg = trim($msg . ' (' . $detail . ')');
                }
            }
            if (is_string($msg) && $msg !== '') {
                return $msg;
            }
        }
        return sprintf(__('PayPal returned HTTP %d.', 'wpdm-premium-packages'), $code);
    }

    /**
     * Whether a URL is safe to send to PayPal as home_url/image_url.
     *
     * PayPal rejects the whole product-create request with
     * INVALID_PARAMETER_SYNTAX when these point at non-public hosts
     * (localhost, bare IPs, dev-only TLDs like .local / .test). They are
     * optional metadata, so only genuine public HTTPS hosts qualify.
     */
    private function isPublicHttpsUrl(string $url): bool {
        if (stripos($url, 'https://') !== 0) {
            return false;
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || strpos($host, '.') === false) {
            return false;
        }

        // Bare IP address (IPv4/IPv6) — PayPal expects a domain name.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Reserved / dev-only TLDs that are not publicly resolvable.
        $reservedTlds = ['local', 'localhost', 'test', 'example', 'invalid', 'internal', 'localdomain'];
        $tld = substr($host, strrpos($host, '.') + 1);

        return !in_array($tld, $reservedTlds, true);
    }

    /**
     * Constructor
     */
    public function __construct() {
        parent::__construct();

        $this->icon = defined('WPDMPP_BASE_URL')
            ? WPDMPP_BASE_URL . 'assets/images/paypal.svg'
            : '';

        // Migrate legacy 'Paypal' settings key to 'PayPal'
        $all = get_option('_wpdmpp_settings', []);
        $changed = false;
        if (isset($all['Paypal']) && !isset($all['PayPal'])) {
            $all['PayPal'] = $all['Paypal'];
            unset($all['Paypal']);
            $changed = true;
        }
        if (!empty($all['pmorders']) && is_array($all['pmorders'])) {
            $key = array_search('Paypal', $all['pmorders'], true);
            if ($key !== false) {
                $all['pmorders'][$key] = 'PayPal';
                $changed = true;
            }
        }
        if ($changed) {
            update_option('_wpdmpp_settings', $all);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function isEnabled(): bool {
        return (bool) get_wpdmpp_option('PayPal/enabled', false);
    }

    /**
     * Get PayPal mode (sandbox/production)
     *
     * @return string
     */
    public function getMode(): string {
        return get_wpdmpp_option('PayPal/Paypal_mode', 'production');
    }

    /**
     * Check if in sandbox mode
     *
     * @return bool
     */
    public function isSandbox(): bool {
        return $this->getMode() === 'sandbox';
    }

    /**
     * Get client ID based on mode
     *
     * @return string
     */
    public function getClientId(): string {
        if ($this->isSandbox()) {
            return get_wpdmpp_option('PayPal/client_id_sandbox', '');
        }
        return get_wpdmpp_option('PayPal/client_id', '');
    }

    /**
     * Get client secret based on mode
     *
     * @return string
     */
    private function getClientSecret(): string {
        if ($this->isSandbox()) {
            return get_wpdmpp_option('PayPal/client_secret_sandbox', '');
        }
        return get_wpdmpp_option('PayPal/client_secret', '');
    }

    /**
     * Get API domain based on mode
     *
     * @return string
     */
    private function getApiDomain(): string {
        return $this->isSandbox() ? self::API_SANDBOX : self::API_LIVE;
    }

    /**
     * Get access token for API calls
     *
     * @return string|false
     */
    public function getAccessToken() {
        $clientId = $this->getClientId();
        $clientSecret = $this->getClientSecret();

        if (empty($clientId) || empty($clientSecret)) {
            $this->log('Missing PayPal credentials', [], 'error');
            return false;
        }

        $auth = base64_encode($clientId . ':' . $clientSecret);
        $apiDomain = $this->getApiDomain();

        $response = wp_remote_post("https://{$apiDomain}/v1/oauth2/token", [
            'timeout' => 90,
            'headers' => [
                'Accept' => 'application/json',
                'Accept-Language' => 'en_US',
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . $auth,
            ],
            'body' => ['grant_type' => 'client_credentials'],
        ]);

        if (is_wp_error($response)) {
            $this->log('Failed to get access token', ['error' => $response->get_error_message()], 'error');
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response));

        if (!is_object($data) || !isset($data->access_token)) {
            $this->log('Invalid access token response', ['response' => $data], 'error');
            return false;
        }

        return $data->access_token;
    }

    /**
     * {@inheritdoc}
     */
    public function renderSettings(): string {
        return $this->formStart()
            . $this->selectField(
                'Paypal_mode',
                __('Environment', 'wpdm-premium-packages'),
                [
                    'production' => __('Live', 'wpdm-premium-packages'),
                    'sandbox' => __('Sandbox (Test)', 'wpdm-premium-packages'),
                ],
                __('Use Sandbox for testing, Live for real transactions.', 'wpdm-premium-packages')
            )
            . $this->separator()
            . $this->notice(
                sprintf(
                    '<strong>%s</strong> %s <a href="https://developer.paypal.com/dashboard/applications/live" target="_blank">%s</a> %s <a href="https://developer.paypal.com/dashboard/applications/sandbox" target="_blank">%s</a>',
                    __('Setup:', 'wpdm-premium-packages'),
                    __('Get your API credentials from', 'wpdm-premium-packages'),
                    __('PayPal Developer Dashboard (Live)', 'wpdm-premium-packages'),
                    __('or', 'wpdm-premium-packages'),
                    __('Sandbox', 'wpdm-premium-packages')
                )
            )
            . $this->heading(__('Live API Credentials', 'wpdm-premium-packages'))
            . $this->textField(
                'client_id',
                __('Client ID', 'wpdm-premium-packages'),
                '',
                __('From your Live PayPal app.', 'wpdm-premium-packages')
            )
            . $this->passwordField(
                'client_secret',
                __('Client Secret', 'wpdm-premium-packages'),
                __('Keep this secret. Never share publicly.', 'wpdm-premium-packages')
            )
            . $this->heading(__('Sandbox API Credentials', 'wpdm-premium-packages'))
            . $this->textField(
                'client_id_sandbox',
                __('Client ID (Sandbox)', 'wpdm-premium-packages'),
                '',
                __('From your Sandbox PayPal app.', 'wpdm-premium-packages')
            )
            . $this->passwordField(
                'client_secret_sandbox',
                __('Client Secret (Sandbox)', 'wpdm-premium-packages')
            )
            . $this->separator()
            . $this->heading(__('Webhook Configuration', 'wpdm-premium-packages'))
            . $this->readonlyField(
                __('Webhook URL', 'wpdm-premium-packages'),
                site_url('/wp-json/wpdmpp/v1/paypal/webhook'),
                __('Add this URL to your PayPal app webhook settings. Click to copy.', 'wpdm-premium-packages')
            )
            . $this->panel($this->getWebhookPanelContent())
            . $this->formEnd();
    }

    /**
     * Get the webhook panel content with button and status
     *
     * @return string HTML
     */
    private function getWebhookPanelContent(): string {
        $webhook = json_decode(get_option('wpdmpp_paypal_webhook', '{}'));
        $webhookStatus = $webhook && isset($webhook->id)
            ? sprintf('%s WebHook is active (ID: %s)', \WPDMPP\UI\Icons::get('check-double', 14), esc_html($webhook->id))
            : \WPDMPP\UI\Icons::get('arrow-left', 14) . ' Save PayPal API info, then click the button to create webhook';
        if ($webhook && isset($webhook->id) && $this->webhookMissingEvents() !== []) {
            $webhookStatus = \WPDMPP\UI\Icons::get('arrow-left', 14) . ' ' . esc_html__('Click the button to update the webhook, so payments PayPal holds for clearing complete or cancel on their own', 'wpdm-premium-packages');
        }

        $nonce = wp_create_nonce('wpdmpp_paypal_create_webhook');
        $ajaxUrl = esc_url(admin_url('admin-ajax.php'));

        return sprintf(
            '<div class="media">
                <div class="pull-left">
                    <button id="wpdmpp-paypal-create-webhook"
                            type="button"
                            class="btn btn-info">
                        %s
                    </button>
                </div>
                <div id="wpdmpp-paypal-webhook-status" class="media-body text-right text-success" style="line-height: 34px;">
                    %s
                </div>
            </div>
            <script>
            jQuery(function($) {
                $("#wpdmpp-paypal-create-webhook").on("click", function() {
                    var $btn = $(this), html = $btn.html();
                    $btn.html((typeof wpdmppIcons !== "undefined" ? wpdmppIcons.spinner : "") + " Creating...").attr("disabled", true);
                    $.post("%s", { action: "wpdmpp_paypal_create_webhook", nonce: "%s" }, function(res) {
                        $btn.html(html).removeAttr("disabled");
                        if (res.success) {
                            $("#wpdmpp-paypal-webhook-status").html(\'%s \' + res.data.message);
                        } else {
                            $("#wpdmpp-paypal-webhook-status").removeClass("text-success").addClass("text-danger").html(res.data.message || "Failed");
                        }
                    }).fail(function() {
                        $btn.html(html).removeAttr("disabled");
                        $("#wpdmpp-paypal-webhook-status").removeClass("text-success").addClass("text-danger").html("Request failed");
                    });
                });
            });
            </script>',
            esc_html__('Create WebHook', 'wpdm-premium-packages'),
            wp_kses_post($webhookStatus),
            $ajaxUrl,
            esc_js($nonce),
            \WPDMPP\UI\Icons::get('check-double', 14)
        );
    }

    /**
     * Register AJAX handler for creating PayPal webhook
     */
    public function registerWebhookAjax(): void {
        add_action('wp_ajax_wpdmpp_paypal_create_webhook', [$this, 'ajaxCreateWebhook']);
    }

    /**
     * AJAX handler: Create PayPal webhook via API
     */
    public function ajaxCreateWebhook(): void {
        check_ajax_referer('wpdmpp_paypal_create_webhook', 'nonce');

        if (!current_user_can(WPDMPP_ADMIN_CAP)) {
            wp_send_json_error(['message' => __('Permission denied.', 'wpdm-premium-packages')]);
        }

        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            wp_send_json_error(['message' => __('Failed to authenticate with PayPal. Check your API credentials.', 'wpdm-premium-packages')]);
        }

        $apiDomain = $this->getApiDomain();
        $webhookUrl = site_url('/wp-json/wpdmpp/v1/paypal/webhook');

        // Delete existing webhook if present
        $existingWebhook = json_decode(get_option('wpdmpp_paypal_webhook', '{}'));
        if ($existingWebhook && isset($existingWebhook->id)) {
            wp_remote_request("https://{$apiDomain}/v1/notifications/webhooks/{$existingWebhook->id}", [
                'method'  => 'DELETE',
                'timeout' => 90,
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $accessToken,
                ],
            ]);
        }

        // Create new webhook
        $response = wp_remote_post("https://{$apiDomain}/v1/notifications/webhooks", [
            'timeout' => 90,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
            ],
            'body' => wp_json_encode([
                'url'         => $webhookUrl,
                'event_types' => array_map(static function ($name) {
                    return ['name' => $name];
                }, self::WEBHOOK_EVENTS),
            ]),
        ]);

        if (is_wp_error($response)) {
            $this->log('Failed to create webhook', ['error' => $response->get_error_message()], 'error');
            wp_send_json_error(['message' => $response->get_error_message()]);
        }

        $body = wp_remote_retrieve_body($response);
        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode($body);

        if ($code !== 201 && $code !== 200) {
            $errorMsg = isset($data->message) ? $data->message : __('Failed to create webhook.', 'wpdm-premium-packages');
            $this->log('Webhook creation failed', ['code' => $code, 'body' => $body], 'error');
            wp_send_json_error(['message' => $errorMsg]);
        }

        update_option('wpdmpp_paypal_webhook', $body, true);

        $this->log('PayPal webhook created', ['webhook_id' => $data->id ?? 'unknown']);

        wp_send_json_success([
            'message'    => __('WebHook created successfully!', 'wpdm-premium-packages'),
            'webhook_id' => $data->id ?? '',
        ]);
    }

    /**
     * Events this plugin handles that the stored webhook was not created with
     * (webhooks made before capture events were added).
     *
     * @return string[]
     */
    private function webhookMissingEvents(): array {
        $stored = json_decode((string) get_option('wpdmpp_paypal_webhook', ''), true);
        $have   = [];
        foreach ((array) ($stored['event_types'] ?? []) as $event) {
            if (is_array($event) && !empty($event['name'])) {
                $have[] = (string) $event['name'];
            }
        }

        return array_values(array_diff(self::WEBHOOK_EVENTS, $have));
    }

    /**
     * The webhook id PayPal issued for this site.
     *
     * @return string
     */
    public function getWebhookId(): string {
        $stored = json_decode((string) get_option('wpdmpp_paypal_webhook', ''), true);

        return is_array($stored) && !empty($stored['id']) ? (string) $stored['id'] : '';
    }

    /**
     * Collect the PAYPAL-* headers of the current request.
     *
     * @param array<string, string> $headers Pre-read headers, keyed lower case with
     *                                       dashes; empty to read from $_SERVER.
     *
     * @return array<string, string>
     */
    public static function collectWebhookHeaders(array $headers = []): array {
        if (!empty($headers)) {
            return array_change_key_case($headers, CASE_LOWER);
        }

        $collected = [];
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_PAYPAL_') === 0) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $collected[$name] = is_array($value) ? reset($value) : (string) $value;
            }
        }

        return $collected;
    }

    /**
     * Check a webhook really came from PayPal.
     *
     * The payload alone proves nothing: anyone can POST JSON to the webhook URL,
     * so an event is only acted on once PayPal itself confirms it signed it.
     *
     * The raw request body is spliced in verbatim rather than re-encoded. The
     * signature covers the exact bytes PayPal sent, and decoding then re-encoding
     * changes escaping and key order, which would fail verification for genuine
     * events.
     *
     * Fails closed: any missing header, absent webhook id, credential problem or
     * unreachable API means the event is not acted on.
     *
     * @param string                $rawBody Exact request body as received.
     * @param array<string, string> $headers Lower-case header map.
     *
     * @return bool
     */
    public function verifyWebhookSignature(string $rawBody, array $headers): bool {
        $webhookId = $this->getWebhookId();

        if ($webhookId === '') {
            $this->log('Webhook rejected: no webhook id stored, so nothing can be verified against', [], 'error');
            return false;
        }

        $map = [
            'auth_algo'         => 'paypal-auth-algo',
            'cert_url'          => 'paypal-cert-url',
            'transmission_id'   => 'paypal-transmission-id',
            'transmission_sig'  => 'paypal-transmission-sig',
            'transmission_time' => 'paypal-transmission-time',
        ];

        $fields = [];
        foreach ($map as $field => $header) {
            if (empty($headers[$header])) {
                $this->log('Webhook rejected: missing header', ['header' => $header], 'error');
                return false;
            }
            $fields[$field] = (string) $headers[$header];
        }

        // The certificate is fetched by PayPal, not by us, but refusing anything
        // that is not on their domain keeps a forged header from pointing their
        // verifier somewhere else.
        if (!preg_match('#^https://[A-Za-z0-9.-]+\.paypal\.com/#', $fields['cert_url'])) {
            $this->log('Webhook rejected: cert_url is not a PayPal address', ['cert_url' => $fields['cert_url']], 'error');
            return false;
        }

        $token = $this->getAccessToken();
        if (!$token) {
            $this->log('Webhook rejected: could not obtain an access token to verify with', [], 'error');
            return false;
        }

        $body = sprintf(
            '{"auth_algo":%s,"cert_url":%s,"transmission_id":%s,"transmission_sig":%s,"transmission_time":%s,"webhook_id":%s,"webhook_event":%s}',
            wp_json_encode($fields['auth_algo']),
            wp_json_encode($fields['cert_url']),
            wp_json_encode($fields['transmission_id']),
            wp_json_encode($fields['transmission_sig']),
            wp_json_encode($fields['transmission_time']),
            wp_json_encode($webhookId),
            $rawBody
        );

        $response = wp_remote_post("https://{$this->getApiDomain()}/v1/notifications/verify-webhook-signature", [
            'timeout' => 30,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
            'body'    => $body,
        ]);

        if (is_wp_error($response)) {
            $this->log('Webhook rejected: verification request failed', ['error' => $response->get_error_message()], 'error');
            return false;
        }

        $code   = (int) wp_remote_retrieve_response_code($response);
        $result = json_decode(wp_remote_retrieve_body($response), true);
        $status = is_array($result) ? ($result['verification_status'] ?? '') : '';

        if ($code !== 200 || $status !== 'SUCCESS') {
            $this->log('Webhook rejected: PayPal did not confirm the signature', [
                'http_code'           => $code,
                'verification_status' => $status !== '' ? $status : 'unknown',
            ], 'error');
            return false;
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function getCheckoutFields(): string {
        // PayPal Smart Buttons are rendered via JavaScript
        return '<div id="wpdmpp-paypal-button-container" class="wpdmpp-paypal-buttons"></div>';
    }

    /**
     * {@inheritdoc}
     */
    public function processPayment(array $orderData): array {
        // For PayPal, we use Smart Buttons which handle payment on the client side
        // This method is called after PayPal confirms the payment
        $orderId = (string) ($orderData['order_id'] ?? '');
        $paypalOrderId = (string) ($orderData['paypal_order_id'] ?? '');

        if ($orderId === '' || $paypalOrderId === '') {
            return $this->errorResponse(__('Missing order information.', 'wpdm-premium-packages'));
        }

        // Only the PayPal order raised for this order may pay it
        $orderService = OrderService::instance();
        $order = $orderService->getOrder($orderId);
        if (!$order || (string) $order->getMeta('paypal_order_id') !== $paypalOrderId) {
            return $this->errorResponse(__('Invalid PayPal order.', 'wpdm-premium-packages'));
        }

        $data = [
            'order_id' => $orderId,
            'redirect_url' => wpdm_user_dashboard_url(["udb_page" => "purchases/order/{$orderId}/"]),
        ];

        // Already settled (a repeated request): never take a second payment
        if ($order->isCompleted()) {
            return $this->successResponse(__('Payment completed successfully.', 'wpdm-premium-packages'), $data);
        }
        if ($order->hasPendingPayment()) {
            return $this->successResponse(self::pendingMessage(), $data + ['payment_pending' => true]);
        }
        if (!$order->canBeCompleted()) {
            return $this->errorResponse(self::settleErrorMessage(['result' => 'not_payable']));
        }

        // Paying an existing order (renewal, pay now) passes no billing;
        // keep what the order already holds rather than blanking it.
        $billingInfo = $orderData['billing'] ?? [];
        if (!empty($billingInfo)) {
            $orderService->updateOrder(['billing_info' => maybe_serialize($billingInfo)], $orderId);
        }

        // wpdmpp_payment_completed fires where the order is completed, once per payment
        $settled = $this->captureForOrder($orderId, $paypalOrderId);

        if ($settled['result'] === 'completed') {
            return $this->successResponse(__('Payment completed successfully.', 'wpdm-premium-packages'), $data);
        }
        if ($settled['result'] === 'pending') {
            return $this->successResponse(self::pendingMessage(), $data + ['payment_pending' => true]);
        }

        return $this->errorResponse(self::settleErrorMessage($settled));
    }

    /**
     * What the buyer is told when PayPal holds the payment for clearing.
     */
    public static function pendingMessage(): string {
        return __('PayPal has your payment but is still clearing it. Your order completes, and your downloads open, as soon as PayPal confirms it. Please do not pay again.', 'wpdm-premium-packages');
    }

    /**
     * What the buyer is told when a capture did not complete the order.
     *
     * @param array $settled Result of captureForOrder().
     */
    public static function settleErrorMessage(array $settled): string {
        switch ($settled['result'] ?? '') {
            case 'declined':
                return __('PayPal declined this payment. Please try again with another payment method.', 'wpdm-premium-packages');
            case 'mismatch':
                return __('The PayPal payment does not match this order. Please contact us before paying again.', 'wpdm-premium-packages');
            case 'unconfirmed':
                return __('We could not confirm your payment with PayPal. If PayPal shows it as paid, please do not pay again: your order updates once PayPal confirms it.', 'wpdm-premium-packages');
            case 'second_payment':
                return __('This order was already paid. If PayPal charged you again, please contact us for a refund.', 'wpdm-premium-packages');
            case 'used':
                return __('This PayPal payment has already been applied to your order. Please start a new payment.', 'wpdm-premium-packages');
            case 'not_payable':
                return __('This order is not awaiting payment. If PayPal charged you, please contact us for a refund.', 'wpdm-premium-packages');
            default:
                return !empty($settled['message'])
                    ? (string) $settled['message']
                    : __('Payment could not be completed. Please try again.', 'wpdm-premium-packages');
        }
    }

    /**
     * Create a PayPal order for Smart Buttons
     *
     * @param int $orderId Local order ID
     * @param float $amount Order total
     * @param string $description Order description
     * @return array PayPal order data
     * @throws \Exception
     */
    public function createOrder(string $orderId, float $amount, string $description = ''): array {
        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            throw new \Exception(__('Failed to authenticate with PayPal.', 'wpdm-premium-packages'));
        }

        $apiDomain = $this->getApiDomain();
        $url = "https://{$apiDomain}/v2/checkout/orders";

        $currency = $this->getOrderCurrency($orderId);
        $description = $description ?: sprintf(__('Order #%s', 'wpdm-premium-packages'), $orderId);

        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'reference_id' => (string) $orderId,
                    // Captures carry custom_id (not reference_id), so capture webhooks can find the order
                    'custom_id' => (string) $orderId,
                    'description' => substr($description, 0, 127),
                    'amount' => [
                        'currency_code' => $currency,
                        // Precision follows the currency: a zero-decimal currency
                        // sent with decimals is rejected or misread by processors.
                        'value' => $this->formatAmount($amount, $currency),
                    ],
                ],
            ],
            'application_context' => [
                'brand_name' => get_bloginfo('name'),
                'landing_page' => 'NO_PREFERENCE',
                'user_action' => 'PAY_NOW',
            ],
        ];

        $response = wp_remote_post($url, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
                'PayPal-Request-Id' => 'WPDMPP-' . $orderId . '-' . time(),
            ],
            'body' => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            throw new \Exception($response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if ($code !== 201 && $code !== 200) {
            $errorMsg = $body['message'] ?? __('Failed to create PayPal order.', 'wpdm-premium-packages');
            throw new \Exception($errorMsg);
        }

        $this->log('PayPal order created', [
            'order_id' => $orderId,
            'paypal_order_id' => $body['id'],
        ]);

        return $body;
    }

    /**
     * Capture a PayPal order after approval
     *
     * @param string $paypalOrderId PayPal order ID
     * @return array Capture response
     * @throws \Exception
     */
    public function captureOrder(string $paypalOrderId): array {
        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            throw new \Exception(__('Failed to authenticate with PayPal.', 'wpdm-premium-packages'));
        }

        $apiDomain = $this->getApiDomain();
        $url = "https://{$apiDomain}/v2/checkout/orders/{$paypalOrderId}/capture";

        $response = wp_remote_post($url, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
            ],
            'body' => '{}',
        ]);

        if (is_wp_error($response)) {
            throw new \Exception($response->get_error_message());
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if ($code !== 201 && $code !== 200) {
            $errorMsg = $body['message'] ?? __('Failed to capture PayPal payment.', 'wpdm-premium-packages');
            throw new \Exception($errorMsg);
        }

        $this->log('PayPal order captured', [
            'paypal_order_id' => $paypalOrderId,
            'status' => $body['status'],
        ]);

        return $body;
    }

    /**
     * Get order details from PayPal
     *
     * @param string $paypalOrderId PayPal order ID
     * @return array|null Order details
     */
    public function getOrderDetails(string $paypalOrderId): ?array {
        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            return null;
        }

        $apiDomain = $this->getApiDomain();
        $url = "https://{$apiDomain}/v2/checkout/orders/{$paypalOrderId}";

        $response = wp_remote_get($url, [
            'timeout' => 90,
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
            ],
        ]);

        if (is_wp_error($response)) {
            return null;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * Capture an approved PayPal order and settle the local order from the result.
     *
     * When the capture call fails, PayPal may still have taken the money (the reply
     * timed out, or a retry got ORDER_ALREADY_CAPTURED), so the order is read back
     * from PayPal before the buyer is told anything.
     *
     * @param string $orderId       Local order ID.
     * @param string $paypalOrderId PayPal order ID raised for that order.
     *
     * @return array{result: string, capture_id: string, capture_status: string, message?: string}
     *         result: completed | pending | declined | mismatch | not_captured | unconfirmed |
     *                 second_payment | used | not_payable
     */
    public function captureForOrder(string $orderId, string $paypalOrderId): array {
        try {
            $paypalOrder = $this->captureOrder($paypalOrderId);
        } catch (\Exception $e) {
            $this->log('PayPal capture call failed, reading the order back', [
                'order_id'        => $orderId,
                'paypal_order_id' => $paypalOrderId,
                'error'           => $e->getMessage(),
            ], 'error');

            $paypalOrder = $this->getOrderDetails($paypalOrderId);
            if (!is_array($paypalOrder) || ($paypalOrder['id'] ?? '') !== $paypalOrderId) {
                return ['result' => 'unconfirmed', 'capture_id' => '', 'capture_status' => '', 'message' => $e->getMessage()];
            }

            $outcome = $this->settleOrder($orderId, $paypalOrder);
            if ($outcome['result'] === 'not_captured') {
                $outcome['message'] = $e->getMessage();
            }
            return $outcome;
        }

        return $this->settleOrder($orderId, $paypalOrder);
    }

    /**
     * Settle a local order from a PayPal order body (a capture response, or the
     * order read back from PayPal).
     *
     * The order-level status says nothing about the money: a COMPLETED order can
     * hold a PENDING capture (an eCheck, a payment under review) or a DECLINED one.
     * Only the capture's own status decides: COMPLETED completes the order, PENDING
     * leaves it unpaid until PayPal settles it, anything else is refused.
     *
     * @param string $orderId     Local order ID.
     * @param array  $paypalOrder PayPal order body.
     *
     * @return array{result: string, capture_id: string, capture_status: string}
     */
    public function settleOrder(string $orderId, array $paypalOrder): array {
        $capture   = $paypalOrder['purchase_units'][0]['payments']['captures'][0] ?? null;
        $capture   = is_array($capture) ? $capture : [];
        $captureId = (string) ($capture['id'] ?? '');
        $status    = strtoupper((string) ($capture['status'] ?? ''));
        $outcome   = ['result' => 'not_captured', 'capture_id' => $captureId, 'capture_status' => $status];

        $order = OrderService::instance()->getOrder($orderId);
        if (!$order || $captureId === '') {
            return $outcome;
        }

        if ($status !== 'COMPLETED' && $status !== 'PENDING') {
            $this->orderLog($orderId, 'PayPal refused the payment', [
                'capture_id'     => $captureId,
                'capture_status' => $status,
            ], 'warning');
            $outcome['result'] = 'declined';
            return $outcome;
        }

        if (!$this->captureCoversOrder($capture, $order)) {
            $outcome['result'] = 'mismatch';
            return $outcome;
        }

        if ($status === 'COMPLETED') {
            $done = $this->completeFromCapture($orderId, $capture);
            // This capture completing the order a moment ago (its webhook won the race) is success too
            $outcome['result'] = $done === 'already' ? 'completed' : $done;
            return $outcome;
        }

        $outcome['result'] = $this->holdForCapture($orderId, $capture, (string) ($capture['status_details']['reason'] ?? ''));
        return $outcome;
    }

    /**
     * Handle a PAYMENT.CAPTURE.* webhook event (signature already verified).
     *
     * COMPLETED completes the order a held capture was for. DECLINED / DENIED
     * cancels the order that capture paid, which also takes back the downloads of
     * an order completed before the capture cleared.
     *
     * @param array $payload Webhook payload.
     * @return array
     */
    public function handleCaptureEvent(array $payload): array {
        $eventType = (string) ($payload['event_type'] ?? '');
        $capture   = is_array($payload['resource'] ?? null) ? $payload['resource'] : [];
        $captureId = (string) ($capture['id'] ?? '');

        if ($captureId === '') {
            return $this->errorResponse('Missing capture ID');
        }

        $order = $this->findOrderForCapture($capture);
        if (!$order) {
            $this->log('Capture event for no known order', ['event_type' => $eventType, 'capture_id' => $captureId]);
            return $this->successResponse('No matching order');
        }

        if ($eventType === 'PAYMENT.CAPTURE.COMPLETED') {
            if (strtoupper((string) ($capture['status'] ?? 'COMPLETED')) !== 'COMPLETED') {
                return $this->successResponse('Capture not completed');
            }
            // Anyone holding the public client ID can raise and pay a PayPal order that
            // names any custom_id. Only a capture of the PayPal order this store raised
            // for the order may pay it, and it must cover the order.
            $paypalOrderId = (string) ($capture['supplementary_data']['related_ids']['order_id'] ?? '');
            if ($paypalOrderId === '' || $paypalOrderId !== (string) $order->getMeta('paypal_order_id')) {
                $this->orderLog($order->getOrderId(), 'PayPal capture belongs to a PayPal order this store did not raise for the order; ignored', [
                    'capture_id'      => $captureId,
                    'paypal_order_id' => $paypalOrderId,
                ], 'warning');
                return $this->successResponse('Capture is not for this order');
            }
            if (!$this->captureCoversOrder($capture, $order)) {
                return $this->successResponse('Capture does not match the order');
            }
            $done = $this->completeFromCapture($order->getOrderId(), $capture);
            return $this->successResponse('Capture: ' . $done);
        }

        if (in_array($eventType, self::CAPTURE_REFUSED_EVENTS, true)) {
            $this->refuseCapture($order->getOrderId(), $captureId, $eventType);
            return $this->successResponse('Capture refused');
        }

        return $this->successResponse('Event acknowledged');
    }

    /**
     * The local order a capture belongs to: the custom_id it was raised with, or
     * the order whose transaction ID is this capture.
     *
     * @param array $capture Capture resource.
     * @return Order|null
     */
    private function findOrderForCapture(array $capture): ?Order {
        $orderService = OrderService::instance();
        $customId = sanitize_text_field((string) ($capture['custom_id'] ?? ''));
        if ($customId !== '') {
            $order = $orderService->getOrder($customId);
            if ($order) {
                return $order;
            }
        }

        $captureId = sanitize_text_field((string) ($capture['id'] ?? ''));
        return $captureId !== '' ? $orderService->getOrderByTransactionId($captureId) : null;
    }

    /**
     * Whether a capture paid this order in full, in the order's currency.
     *
     * @param array $capture Capture resource.
     * @param Order $order   Local order.
     * @return bool
     */
    private function captureCoversOrder(array $capture, Order $order): bool {
        $currency = $this->getOrderCurrency($order->getOrderId());
        $paid     = (string) ($capture['amount']['value'] ?? '');
        $paidIn   = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));
        $due      = $this->formatAmount((float) $order->getTotal(), $currency);

        if ($paid === '' || $paidIn !== strtoupper($currency) || (float) $paid + 0.000001 < (float) $due) {
            $this->orderLog($order->getOrderId(), 'PayPal capture does not match the order total; order left unchanged', [
                'capture_id' => $capture['id'] ?? '',
                'paid'       => $paid . ' ' . $paidIn,
                'due'        => $due . ' ' . $currency,
            ], 'error');
            return false;
        }

        return true;
    }

    /**
     * Whether a capture already paid for this order, so it must not pay for it again.
     *
     * An expired order still holds the PayPal order of its last payment, and PayPal
     * re-sends old capture events. Neither may renew it: only a capture made after
     * the order expired can.
     *
     * @param Order $order   Local order, read under the order lock.
     * @param array $capture Capture resource.
     * @return bool
     */
    private function captureAlreadyUsed(Order $order, array $capture): bool {
        $captureId = (string) ($capture['id'] ?? '');
        $used = (array) $order->getMeta(self::META_SETTLED_CAPTURES, []);
        if (in_array($captureId, $used, true)) {
            return true;
        }

        if ($order->getOrderStatus() !== Order::STATUS_EXPIRED) {
            return false;
        }

        if ($order->getTransactionId() === $captureId) {
            return true;
        }

        global $wpdb;
        $renewed = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}ahm_order_renews WHERE order_id = %s AND subscription_id = %s",
            $order->getOrderId(),
            $captureId
        ));
        if ($renewed > 0) {
            return true;
        }

        $expiredAt = $order->getExpireDate();
        $madeAt = !empty($capture['create_time']) ? strtotime((string) $capture['create_time']) : false;
        return $expiredAt > 0 && $expiredAt <= time() && $madeAt !== false && $madeAt < $expiredAt;
    }

    /**
     * Complete an order from a completed capture, under the order lock.
     *
     * @param string $orderId Local order ID.
     * @param array  $capture Capture resource.
     * @return string completed: this call completed the order |
     *                already: this capture had already completed it |
     *                second_payment: the order was paid by another capture |
     *                used: this capture already paid an earlier period |
     *                not_payable: the order is not awaiting payment
     */
    private function completeFromCapture(string $orderId, array $capture): string {
        $captureId = (string) ($capture['id'] ?? '');
        $lock = $this->lockOrder($orderId);

        try {
            $orderService = OrderService::instance();
            $order = $orderService->getOrder($orderId);
            if (!$order) {
                return 'not_payable';
            }

            if ($order->isCompleted()) {
                if ($order->getTransactionId() === $captureId) {
                    return 'already';
                }
                $this->orderLog($orderId, 'PayPal took a second payment for an order that is already paid; refund one', [
                    'capture_id' => $captureId,
                    'trans_id'   => $order->getTransactionId(),
                ], 'warning');
                return 'second_payment';
            }

            if ($this->captureAlreadyUsed($order, $capture)) {
                $this->orderLog($orderId, 'PayPal capture already paid for this order; not applied again', [
                    'capture_id'   => $captureId,
                    'order_status' => $order->getOrderStatus(),
                ], 'warning');
                return 'used';
            }

            if (!$order->canBeCompleted()) {
                $this->orderLog($orderId, 'PayPal completed a payment for an order that is not awaiting payment; check and refund', [
                    'capture_id'   => $captureId,
                    'order_status' => $order->getOrderStatus(),
                ], 'warning');
                return 'not_payable';
            }

            $orderService->updateOrder([
                'trans_id'       => $captureId,
                'payment_method' => 'PayPal',
                'meta_data'      => serialize($this->metaAfterCapture($order, $captureId, false, true)),
            ], $orderId);
            $orderService->completeOrder($orderId, true, 'PayPal');
        } finally {
            $this->unlockOrder($lock);
        }

        // Once per payment, whichever request (capture reply or webhook) completed the order
        do_action('wpdmpp_payment_completed', $orderId);
        return 'completed';
    }

    /**
     * The order's meta with its pending-payment flag set or cleared, and optionally
     * this capture added to the ones that settled the order. Written to meta_data in
     * the same update as the status change: the repository's meta helpers rewrite the
     * whole order, items included.
     *
     * @param Order  $order     Local order, as loaded.
     * @param string $captureId PayPal capture ID.
     * @param bool   $held      Whether PayPal holds this capture.
     * @param bool   $settled   Record the capture as having paid the order.
     * @return array
     */
    private function metaAfterCapture(Order $order, string $captureId, bool $held, bool $settled): array {
        $meta = $order->getAllMeta();
        if ($held) {
            $meta[Order::META_PENDING_PAYMENT] = $captureId;
        } else {
            unset($meta[Order::META_PENDING_PAYMENT]);
        }
        if ($settled) {
            $used = array_values(array_filter((array) ($meta[self::META_SETTLED_CAPTURES] ?? []), 'is_string'));
            $used[] = $captureId;
            $meta[self::META_SETTLED_CAPTURES] = array_slice(array_unique($used), -50);
        }
        return $meta;
    }

    /**
     * Record a capture PayPal is holding, under the order lock: the order stays unpaid
     * until a PAYMENT.CAPTURE.* webhook settles it.
     *
     * @param string $orderId Local order ID.
     * @param array  $capture Capture resource.
     * @param string $reason  PayPal's status_details.reason (ECHECK, PENDING_REVIEW, ...).
     * @return string pending | completed (already paid) | used | not_payable
     */
    private function holdForCapture(string $orderId, array $capture, string $reason): string {
        $captureId = (string) ($capture['id'] ?? '');
        $lock = $this->lockOrder($orderId);

        try {
            $orderService = OrderService::instance();
            $order = $orderService->getOrder($orderId);
            if (!$order) {
                return 'not_payable';
            }
            // Its webhook may have cleared the capture while this reply was on its way
            if ($order->isCompleted()) {
                return $order->getTransactionId() === $captureId ? 'completed' : 'second_payment';
            }
            if ($this->captureAlreadyUsed($order, $capture)) {
                return 'used';
            }
            if (!$order->canBeCompleted()) {
                return 'not_payable';
            }

            $update = ['meta_data' => serialize($this->metaAfterCapture($order, $captureId, true, false))];
            // A first payment: the order waits on this capture. An expired order being
            // renewed keeps its statuses and transaction, so the sale it already made
            // still counts in reports and a refused renewal leaves it as it was.
            if ($order->getOrderStatus() !== Order::STATUS_EXPIRED) {
                $update += [
                    'trans_id'       => $captureId,
                    'payment_method' => 'PayPal',
                    'payment_status' => Order::PAYMENT_PENDING,
                ];
                if ($order->isProcessing()) {
                    $update['order_status'] = Order::STATUS_PENDING;
                }
            }
            $orderService->updateOrder($update, $orderId);
        } finally {
            $this->unlockOrder($lock);
        }

        // Abandoned-order emails already queued would ask the buyer to pay again
        if (class_exists('\WPDMPP\Order\AbandonedOrderService')) {
            \WPDMPP\Order\AbandonedOrderService::instance()->cancelPendingEmails($orderId);
        }

        $this->orderLog($orderId, 'PayPal is holding the payment; the order completes when PayPal clears it', [
            'capture_id' => $captureId,
            'reason'     => $reason,
        ]);

        // Let the guest who placed the order see it (downloads stay closed until it completes)
        if (!is_user_logged_in()) {
            GuestOrderAccess::grant($orderId, (string) $order->getBillingEmail());
        }

        return 'pending';
    }

    /**
     * Undo what a refused capture was meant to pay, under the order lock.
     *
     * Only the order this very capture paid or is holding is touched, so a refusal
     * can never undo an order that another payment settled. A first payment is
     * cancelled; an expired order whose renewal was refused stays as it was.
     *
     * @param string $orderId   Local order ID.
     * @param string $captureId PayPal capture ID.
     * @param string $eventType Webhook event type.
     */
    private function refuseCapture(string $orderId, string $captureId, string $eventType): void {
        $lock = $this->lockOrder($orderId);
        $cancelled = false;

        try {
            $order = OrderService::instance()->getOrder($orderId);
            if (!$order) {
                return;
            }

            $holding = (string) $order->getMeta(Order::META_PENDING_PAYMENT, '') === $captureId;
            if (($order->getTransactionId() !== $captureId && !$holding)
                || in_array($order->getOrderStatus(), [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
                return;
            }

            $update = ['meta_data' => serialize($this->metaAfterCapture($order, $captureId, false, false))];
            if ($order->getOrderStatus() !== Order::STATUS_EXPIRED) {
                $update['payment_status'] = Order::PAYMENT_CANCELLED;
                $update['order_status'] = Order::STATUS_CANCELLED;
                $cancelled = true;
            }
            OrderService::instance()->updateOrder($update, $orderId);

            $reason = sprintf('PayPal refused the payment (%s, capture %s)', $eventType, $captureId);
            $this->orderLog($orderId, $reason, ['previous_status' => $order->getOrderStatus()], 'warning');
        } finally {
            $this->unlockOrder($lock);
        }

        if ($cancelled) {
            do_action('wpdmpp_order_cancelled', $orderId, $reason);
        }
    }

    /**
     * Serialize work on one order across requests (the capture reply and its webhook
     * can arrive together). Returns the lock name, or null if it could not be taken
     * in time; the caller then goes ahead, re-reading the order as usual.
     */
    private function lockOrder(string $orderId): ?string {
        global $wpdb;
        $name = substr('wpdmpp_order_' . md5(DB_NAME . $wpdb->prefix . $orderId), 0, 64);
        $got  = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 15));
        if ((int) $got !== 1) {
            $this->log('Could not lock the order; going ahead', ['order_id' => $orderId], 'warning');
            return null;
        }
        return $name;
    }

    private function unlockOrder(?string $name): void {
        if ($name === null) {
            return;
        }
        global $wpdb;
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    /**
     * Write to the order's log (shown with the order) as well as the gateway log.
     */
    private function orderLog(string $orderId, string $message, array $context = [], string $level = 'info'): void {
        $this->log($message, $context + ['order_id' => $orderId], $level);
        if (class_exists('\WPDMPP\Libs\Logger')) {
            \WPDMPP\Libs\Logger::order($orderId, 'PayPal: ' . $message, $context, $level);
        }
    }

    /**
     * Handle webhook callback
     *
     * @return array
     */
    public function handleWebhook(): array {
        $rawBody = (string) file_get_contents('php://input');
        $payload = json_decode($rawBody, true);

        if (!$payload || !isset($payload['event_type'])) {
            return $this->errorResponse('Invalid webhook payload');
        }

        // Same rule as the REST route: this is reachable by anyone, so an event is
        // only acted on once PayPal confirms it signed it.
        if (!$this->verifyWebhookSignature($rawBody, self::collectWebhookHeaders())) {
            status_header(401);
            return $this->errorResponse('Webhook signature verification failed');
        }

        $eventType = $payload['event_type'];
        $resource = $payload['resource'] ?? [];

        $this->log('Webhook received', [
            'event_type' => $eventType,
            'resource_id' => $resource['id'] ?? 'unknown',
        ]);

        switch ($eventType) {
            case 'BILLING.SUBSCRIPTION.CANCELLED':
                return $this->handleSubscriptionCancelled($payload);

            case 'PAYMENT.SALE.COMPLETED':
                return $this->handlePaymentCompleted($payload);

            case 'CHECKOUT.ORDER.APPROVED':
                return $this->handleOrderApproved($payload);

            case 'PAYMENT.CAPTURE.COMPLETED':
            case 'PAYMENT.CAPTURE.DECLINED':
            case 'PAYMENT.CAPTURE.DENIED':
                return $this->handleCaptureEvent($payload);

            default:
                $this->log('Unhandled webhook event', ['event_type' => $eventType]);
                return $this->successResponse('Event acknowledged');
        }
    }

    /**
     * Handle subscription cancellation webhook
     *
     * @param array $payload Webhook payload
     * @return array
     */
    private function handleSubscriptionCancelled(array $payload): array {
        $transactionId = $payload['resource']['billing_agreement_id'] ?? null;

        if (!$transactionId) {
            return $this->errorResponse('Missing transaction ID');
        }

        $orderService = OrderService::instance();
        $order = $orderService->getOrderByTransactionId($transactionId);
        if ($order) {
            $this->log('Subscription cancelled', ['order_id' => $order->getOrderId()]);
            $orderService->cancelOrder($order->getOrderId(), 'PayPal subscription cancelled');
            return $this->successResponse('Subscription cancelled');
        }

        return $this->errorResponse('Order not found');
    }

    /**
     * Handle payment completed webhook
     *
     * @param array $payload Webhook payload
     * @return array
     */
    private function handlePaymentCompleted(array $payload): array {
        $transactionId = $payload['resource']['billing_agreement_id'] ?? null;

        if (!$transactionId) {
            return $this->errorResponse('Missing transaction ID');
        }

        $orderService = OrderService::instance();
        $order = $orderService->getOrderByTransactionId($transactionId);
        if ($order) {
            $this->log('Payment completed (renewal)', ['order_id' => $order->getOrderId()]);
            $orderService->renewOrder($order->getOrderId(), $transactionId);
            return $this->successResponse('Payment processed');
        }

        return $this->errorResponse('Order not found');
    }

    /**
     * Handle order approved webhook
     *
     * @param array $payload Webhook payload
     * @return array
     */
    private function handleOrderApproved(array $payload): array {
        // This is handled by client-side Smart Buttons
        return $this->successResponse('Order approval acknowledged');
    }

    /**
     * Calculate billing interval from order validity period setting
     *
     * Converts order_validity_period (days) to PayPal-compatible interval.
     *
     * @return array{unit: string, count: int}
     */
    /**
     * Build a PayPal billing interval from a plan's own billing cycle
     * (e.g. membership period = 1, unit = "month"). Falls back to the global
     * order-validity-based interval if the unit is not recognised.
     *
     * @param int    $period Number of units per billing cycle.
     * @param string $unit   One of day|week|month|year.
     * @return array{unit: string, count: int}
     */
    public function intervalFromPeriod(int $period, string $unit): array {
        $map = [
            'day'   => 'DAY',
            'week'  => 'WEEK',
            'month' => 'MONTH',
            'year'  => 'YEAR',
        ];
        $unit = strtolower($unit);

        if (!isset($map[$unit])) {
            return $this->calculateBillingInterval();
        }

        return ['unit' => $map[$unit], 'count' => max(1, $period)];
    }

    public function calculateBillingInterval(): array {
        $days = (int) get_wpdmpp_option('order_validity_period', 365, 'int');
        $days = $days ?: 365;

        if ($days % 365 === 0) {
            return ['unit' => 'YEAR', 'count' => $days / 365];
        }
        if ($days % 30 === 0) {
            return ['unit' => 'MONTH', 'count' => $days / 30];
        }
        if ($days % 7 === 0) {
            return ['unit' => 'WEEK', 'count' => $days / 7];
        }
        return ['unit' => 'DAY', 'count' => $days];
    }

    /**
     * Create a subscription product in PayPal
     *
     * @param string $name Product name
     * @param string $requestId Unique request ID (e.g. order ID)
     * @return string|null Product ID or null on failure
     */
    public function createSubscriptionProduct(string $name, string $requestId): ?string {
        $this->lastApiError = null;

        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            $this->lastApiError = __('Could not authenticate with PayPal — check the API client ID/secret and that the environment (Live/Sandbox) matches the keys.', 'wpdm-premium-packages');
            return null;
        }

        $apiDomain = $this->getApiDomain();
        $url = "https://{$apiDomain}/v1/catalogs/products";

        // PayPal's Catalog Products API requires a non-empty name/description
        // (1–127 and 1–256 chars) and rejects the request with
        // INVALID_PARAMETER_SYNTAX otherwise. The order title can be empty
        // (when the "Order Title" setting is blank) or carry HTML/entities/
        // multibyte characters, so normalise it and fall back to the site name.
        $name = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $name)));
        if ($name === '') {
            $blogName = trim(wp_strip_all_tags((string) get_bloginfo('name')));
            $name = $blogName !== '' ? $blogName . ' Subscription' : 'Subscription';
        }

        $payload = [
            'name' => mb_substr($name, 0, 127),
            'description' => mb_substr($name, 0, 256),
            'type' => 'SERVICE',
            'category' => 'SOFTWARE',
        ];

        // PayPal validates home_url/image_url and rejects the whole request with
        // INVALID_PARAMETER_SYNTAX when they point at non-public hosts (localhost,
        // IPs, dev TLDs like .local/.test) or don't match its format. Both are
        // optional metadata, so only include them when they qualify.
        $homeUrl = home_url('/');
        if ($this->isPublicHttpsUrl($homeUrl)) {
            $payload['home_url'] = $homeUrl;
        }
        // image_url additionally must end in an image extension with a restricted
        // character set — no query strings, ports, etc. A site-icon URL like
        // ".../icon.png?w=512" passes the host check but fails PayPal's regex.
        $imageUrl = get_site_icon_url();
        if ($imageUrl
            && $this->isPublicHttpsUrl($imageUrl)
            && preg_match('~^https:[/.|\w\s-]*\.(?:jpg|gif|png|jpeg|JPG|GIF|PNG|JPEG)$~', $imageUrl)) {
            $payload['image_url'] = $imageUrl;
        }

        $response = wp_remote_post($url, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
                'PayPal-Request-Id' => 'WPDMPP-PROD-' . $requestId,
            ],
            'body' => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            $this->log('Failed to create subscription product', ['error' => $response->get_error_message()], 'error');
            $this->lastApiError = $response->get_error_message();
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if (($code !== 201 && $code !== 200) || empty($body['id'])) {
            $this->log('Invalid subscription product response', ['code' => $code, 'body' => $body], 'error');
            $this->lastApiError = $this->formatApiError($body, $code);
            return null;
        }

        $this->log('Subscription product created', ['product_id' => $body['id']]);
        return $body['id'];
    }

    /**
     * Create a subscription plan in PayPal
     *
     * @param string $productId PayPal product ID
     * @param float $price Subscription price
     * @param int $intervalCount Billing interval count
     * @param string $intervalUnit Billing interval unit (DAY, WEEK, MONTH, YEAR)
     * @param int    $trialDays     Free trial length in days.
     * @param string $orderId       Order the plan is being created for, so the plan is
     *                              denominated in the currency that order was quoted in.
     * @return string|null Plan ID or null on failure
     */
    public function createSubscriptionPlan(string $productId, float $price, int $intervalCount, string $intervalUnit, int $trialDays = 0, string $orderId = ''): ?string {
        $this->lastApiError = null;

        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            $this->lastApiError = __('Could not authenticate with PayPal — check the API client ID/secret and that the environment (Live/Sandbox) matches the keys.', 'wpdm-premium-packages');
            return null;
        }

        $apiDomain = $this->getApiDomain();
        $url = "https://{$apiDomain}/v1/billing/plans";

        // A plan is a billing template that PayPal charges against for the life of
        // the subscription, so its currency is fixed the moment it is created and
        // every future renewal inherits it. It has to be the currency the shopper
        // was quoted, not whatever the request that builds the plan resolves to.
        $currency = $this->getOrderCurrency($orderId !== '' ? $orderId : null);
        $name = sprintf(__('Subscription - %s', 'wpdm-premium-packages'), get_bloginfo('name'));

        $billingCycles = [];

        // Add trial billing cycle if applicable (sequence 1 = first)
        if ($trialDays > 0) {
            $billingCycles[] = [
                'frequency' => [
                    'interval_unit' => 'DAY',
                    'interval_count' => $trialDays,
                ],
                'tenure_type' => 'TRIAL',
                'sequence' => 1,
                'total_cycles' => 1,
                'pricing_scheme' => [
                    'fixed_price' => [
                        'value' => $this->formatAmount(0.0, $currency),
                        'currency_code' => $currency,
                    ],
                ],
            ];
        }

        // Regular billing cycle
        $billingCycles[] = [
            'frequency' => [
                'interval_unit' => $intervalUnit,
                'interval_count' => $intervalCount,
            ],
            'tenure_type' => 'REGULAR',
            'sequence' => $trialDays > 0 ? 2 : 1,
            'total_cycles' => 0,
            'pricing_scheme' => [
                'fixed_price' => [
                    'value' => $this->formatAmount($price, $currency),
                    'currency_code' => $currency,
                ],
            ],
        ];

        $payload = [
            'product_id' => $productId,
            'name' => substr($name, 0, 127),
            'description' => substr($name, 0, 256),
            'billing_cycles' => $billingCycles,
            'payment_preferences' => [
                'auto_bill_outstanding' => true,
                'setup_fee_failure_action' => 'CONTINUE',
                'payment_failure_threshold' => 5,
            ],
        ];

        $response = wp_remote_post($url, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
                'PayPal-Request-Id' => 'WPDMPP-PLAN-' . $productId . '-' . time(),
                'Accept' => 'application/json',
                'Prefer' => 'return=representation',
            ],
            'body' => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            $this->log('Failed to create subscription plan', ['error' => $response->get_error_message()], 'error');
            $this->lastApiError = $response->get_error_message();
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if (($code !== 201 && $code !== 200) || empty($body['id'])) {
            $this->log('Invalid subscription plan response', ['code' => $code, 'body' => $body], 'error');
            $this->lastApiError = $this->formatApiError($body, $code);
            return null;
        }

        $this->log('Subscription plan created', ['plan_id' => $body['id'], 'price' => $price]);
        return $body['id'];
    }

    /**
     * Verify a subscription by ID
     *
     * @param string $subscriptionId PayPal subscription ID
     * @return array|null Subscription details or null on failure
     */
    public function verifySubscription(string $subscriptionId): ?array {
        $accessToken = $this->getAccessToken();
        if (!$accessToken) {
            return null;
        }

        $apiDomain = $this->getApiDomain();
        $url = "https://{$apiDomain}/v1/billing/subscriptions/{$subscriptionId}";

        $response = wp_remote_get($url, [
            'timeout' => 90,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
            ],
        ]);

        if (is_wp_error($response)) {
            $this->log('Failed to verify subscription', ['error' => $response->get_error_message()], 'error');
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $code = wp_remote_retrieve_response_code($response);

        if ($code !== 200 || empty($body['id'])) {
            $this->log('Invalid subscription verification response', ['code' => $code], 'error');
            return null;
        }

        $this->log('Subscription verified', ['subscription_id' => $subscriptionId, 'status' => $body['status'] ?? 'unknown']);
        return $body;
    }

    /**
     * Test PayPal connection
     *
     * @return bool
     */
    public function testConnection(): bool {
        return (bool) $this->getAccessToken();
    }

    /**
     * Get Smart Buttons configuration for JavaScript
     *
     * @param int $orderId Local order ID
     * @param float $amount Order amount
     * @return array Configuration data
     */
    public function getSmartButtonsConfig(int $orderId, float $amount): array {
        return [
            'client_id' => $this->getClientId(),
            'currency' => $this->getOrderCurrency((string) $orderId),
            'mode' => $this->isSandbox() ? 'sandbox' : 'production',
            'order_id' => $orderId,
            'amount' => number_format($amount, 2, '.', ''),
            'create_order_url' => rest_url('wpdmpp/v1/checkout/paypal/create-order'),
            'capture_url' => rest_url('wpdmpp/v1/checkout/paypal/capture'),
        ];
    }

    /**
     * Render PayPal Smart Buttons for the legacy AJAX checkout context
     *
     * Returns full HTML+JS block that loads the PayPal SDK and initializes
     * paypal.Buttons() using REST API endpoints for create/capture.
     *
     * Both the one-off and the subscription button resolve their order (and,
     * for subscriptions, their plan) through REST when clicked, so this method
     * makes no PayPal API calls and is safe to render on a product page.
     *
     * @param string $orderId Local order ID (empty string to auto-create)
     * @param float $amount Retained for signature compatibility; the amount is
     *                      taken from the cart or order server-side at click time
     * @param int $productId Buy Now only: bill this product instead of the cart
     * @param string $license Buy Now only: licence tier selected for that product
     * @return string HTML+JS for PayPal Smart Buttons, empty if not configured
     */
    public function renderCheckoutButton(string $orderId = '', float $amount = 0, int $productId = 0, string $license = ''): string {
        $clientId = $this->getClientId();
        if (empty($clientId)) {
            return '';
        }

        $currency = $this->getOrderCurrency($orderId);
        $createUrl = rest_url('wpdmpp/v1/checkout/paypal/create-order');
        $captureUrl = rest_url('wpdmpp/v1/checkout/paypal/capture');
        $nonce = wp_create_nonce('wp_rest');

        // Check for recurring/subscription.
        //
        // The plan is NOT built here. A PayPal plan needs an order, and this
        // button also renders on the product page where no order exists yet —
        // baking in an empty plan id made PayPal reject the subscription with
        // INVALID_PARAMETER_SYNTAX on /plan_id. Instead the button asks
        // /checkout/paypal/create-subscription for a plan when it is clicked,
        // the same way the one-off branch below asks for an order. That also
        // keeps two PayPal API calls off every page render.
        $recurring = CartService::instance()->isRecurring();

        $createSubscriptionUrl = rest_url('wpdmpp/v1/checkout/paypal/create-subscription');
        $activateUrl = rest_url('wpdmpp/v1/checkout/paypal/activate-subscription');

        // Build SDK URL
        $sdkParams = 'client-id=' . esc_attr($clientId) . '&currency=' . esc_attr($currency);
        if (!$recurring) {
            $sdkParams .= '&components=buttons,hosted-fields,funding-eligibility&vault=true&intent=capture';
        } else {
            $sdkParams .= '&components=buttons&vault=true&intent=subscription';
        }
        $sdkUrl = 'https://www.paypal.com/sdk/js?' . $sdkParams;

        ob_start();
        ?>
        <div id="wpdm-paypal-button-container"></div>
        <style>
            #wpdm-paypal-button-container { position: relative; }
            #wpdm-paypal-button-container.__blocked:before {
                position: absolute; content: ""; width: 100%; height: 100%;
                left: 0; top: 0; background: rgba(255,255,255,0.5); z-index: 9999999 !important;
            }
        </style>
        <script>
        jQuery(function($) {
            // Set when the subscription is created, so onApprove can activate
            // the right order — on the product page the order does not exist
            // until the button is clicked.
            var subscriptionOrderId = <?php echo wp_json_encode($orderId); ?>;

            // Buy Now bills one product rather than the cart. Empty on the
            // checkout page, where the cart is what is being paid for.
            var buyNowItem = <?php echo wp_json_encode(
                $productId > 0
                    ? ['product_id' => $productId, 'license' => $license]
                    : new \stdClass()
            ); ?>;

            function pmf_is_email(email) {
                return /^([a-zA-Z0-9_.+-])+@(([a-zA-Z0-9-])+\.)+([a-zA-Z0-9]{2,4})+$/.test(email);
            }
            function validate_payment_form() {
                if ($('#email_m').length > 0 && ($('#f-name').val() === '' || $('#l-name').val() === '' || !pmf_is_email($('#email_m').val()))) return false;
                return true;
            }
            function _ppbtnact() {
                if (validate_payment_form()) $('#wpdm-paypal-button-container').removeClass('__blocked');
                else $('#wpdm-paypal-button-container').addClass('__blocked');
            }
            _ppbtnact();
            $('body').on('keydown change', '#payment_form input', _ppbtnact);

            window.loadScripts = window.loadScripts || function(scripts) {
                return scripts.reduce(function(p, url) {
                    return p.then(function() {
                        return new Promise(function(resolve) {
                            var s = document.createElement('script');
                            s.async = true; s.src = url; s.onload = resolve;
                            document.getElementsByTagName('head')[0].appendChild(s);
                        });
                    });
                }, Promise.resolve());
            };

            <?php if (!$recurring): ?>
            loadScripts([<?php echo wp_json_encode($sdkUrl); ?>]).then(function() {
                paypal.Buttons({
                    style: { layout: 'horizontal', size: 'medium', shape: 'rect', color: 'blue', label: 'checkout', tagline: false },
                    funding: { allowed: [paypal.FUNDING.CARD], disallowed: [paypal.FUNDING.CREDIT] },
                    createOrder: function(data, actions) {
                        var formData = jQuery('#payment_form').serialize();
                        return fetch(<?php echo wp_json_encode($createUrl); ?> + '?' + formData, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode($nonce); ?> },
                            body: JSON.stringify(Object.assign({ order_id: <?php echo wp_json_encode($orderId); ?> }, buyNowItem))
                        }).then(function(r) { return r.json(); }).then(function(result) {
                            if (!result.success) throw new Error(result.message || 'Error');
                            var d = result.data || result;
                            return d.paypal_order_id;
                        });
                    },
                    onApprove: function(data, actions) {
                        var formData = jQuery('#payment_form').serialize();
                        $('#paymentform').append('<div class="alert alert-success">' + (typeof wpdmppIcons !== "undefined" ? wpdmppIcons.spinner : "") + ' <?php echo esc_js(__('Completing Order...', 'wpdm-premium-packages')); ?></div>');
                        return fetch(<?php echo wp_json_encode($captureUrl); ?>, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode($nonce); ?> },
                            body: JSON.stringify({ paypal_order_id: data.orderID, order_id: <?php echo wp_json_encode($orderId); ?> })
                        }).then(function(r) { return r.json(); }).then(function(result) {
                            if (result.success) {
                                var d = result.data || result;
                                location.href = d.redirect || d.redirect_url || '<?php echo esc_js(home_url('/')); ?>';
                            }
                        });
                    },
                    onError: function(err) { console.log(err); }
                }).render('#wpdm-paypal-button-container');
            });
            <?php else: ?>
            loadScripts([<?php echo wp_json_encode($sdkUrl); ?>]).then(function() {
                paypal.Buttons({
                    style: { layout: 'horizontal', size: 'responsive', shape: 'rect', color: 'blue', tagline: false },
                    funding: { allowed: [paypal.FUNDING.CARD], disallowed: [paypal.FUNDING.CREDIT] },
                    createSubscription: function(data, actions) {
                        var formData = jQuery('#payment_form').serialize();
                        return fetch(<?php echo wp_json_encode($createSubscriptionUrl); ?> + (formData ? '?' + formData : ''), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode($nonce); ?> },
                            body: JSON.stringify(Object.assign({ order_id: <?php echo wp_json_encode($orderId); ?> }, buyNowItem))
                        }).then(function(r) { return r.json(); }).then(function(result) {
                            if (!result.success) throw new Error(result.message || 'Error');
                            var d = result.data || result;
                            if (!d.plan_id) throw new Error(<?php echo wp_json_encode(__('Could not start the subscription. Please try again.', 'wpdm-premium-packages')); ?>);
                            // Remember which order this subscription belongs to.
                            subscriptionOrderId = d.order_id || <?php echo wp_json_encode($orderId); ?>;
                            return actions.subscription.create({ 'plan_id': d.plan_id });
                        });
                    },
                    onApprove: function(data, actions) {
                        $('#selected-payment-gateway-action').addClass('blockui');
                        $('#paymentform').append('<div class="alert alert-success">' + (typeof wpdmppIcons !== "undefined" ? wpdmppIcons.spinner : "") + ' <?php echo esc_js(__('Completing Order...', 'wpdm-premium-packages')); ?></div>');
                        return fetch(<?php echo wp_json_encode($activateUrl); ?>, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode($nonce); ?> },
                            body: JSON.stringify({ subscription_id: data.subscriptionID, order_id: subscriptionOrderId })
                        }).then(function(r) { return r.json(); }).then(function(result) {
                            if (result.success) {
                                var d = result.data || result;
                                location.href = d.redirect_url || '<?php echo esc_js(home_url('/')); ?>';
                            } else {
                                alert(result.message || 'Something is wrong!');
                                $('#selected-payment-gateway-action').removeClass('blockui');
                            }
                        });
                    },
                    onError: function(err) {
                        $('#selected-payment-gateway-action').removeClass('blockui');
                        console.log(err);
                    }
                }).render('#wpdm-paypal-button-container');
            });
            <?php endif; ?>
        });
        </script>
        <?php
        return ob_get_clean();
    }
}
