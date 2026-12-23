<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\SystemSetting;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Al Rajhi Bank / NeoLeap payment gateway (Bank Hosted payment page).
 */
class AlRajhiPaymentService
{
    /**
     * Fixed IV used by the gateway for AES-256-CBC encryption.
     */
    public const DEFAULT_IV = 'PGKEYENCDECIVSPC';

    public const SANDBOX_BASE_URL = 'https://securepayments.alrajhibank.com.sa/pg/payment/';

    public const PRODUCTION_BASE_URL = 'https://digitalpayments.alrajhibank.com.sa/pg/payment/';

    protected string $baseUrl;

    protected ?string $tranportalId;

    protected ?string $password;

    protected ?string $resourceKey;

    protected string $currencyCode;

    protected string $mode;

    public function __construct()
    {
        $this->loadConfiguration();
    }

    /**
     * Load settings from config/services.php or system_settings fallback.
     */
    public function loadConfiguration(): void
    {
        $this->mode = (string) (config('services.alrajhi.mode')
            ?: SystemSetting::getSetting('alrajhi_mode', 'ar', 'sandbox'));

        $this->baseUrl = (string) (config('services.alrajhi.base_url')
            ?: SystemSetting::getSetting('alrajhi_base_url', 'ar')
            ?: ($this->mode === 'production' ? self::PRODUCTION_BASE_URL : self::SANDBOX_BASE_URL));

        $this->baseUrl = rtrim($this->baseUrl, '/').'/';

        $this->tranportalId = config('services.alrajhi.tranportal_id')
            ?: SystemSetting::getSetting('alrajhi_tranportal_id', 'ar');

        $this->password = config('services.alrajhi.password')
            ?: SystemSetting::getSetting('alrajhi_password', 'ar');

        $this->resourceKey = config('services.alrajhi.resource_key')
            ?: SystemSetting::getSetting('alrajhi_resource_key', 'ar');

        $this->currencyCode = (string) (config('services.alrajhi.currency_code')
            ?: SystemSetting::getSetting('alrajhi_currency_code', 'ar', '682'));
    }

    /**
     * Check if Al Rajhi gateway credentials are fully configured.
     */
    public function isConfigured(): bool
    {
        return ! empty($this->tranportalId)
            && ! empty($this->password)
            && ! empty($this->resourceKey);
    }

    /**
     * Encrypt a transaction payload into the gateway "trandata" hex string.
     *
     * The payload is wrapped in a JSON array, URL-encoded, then encrypted with
     * AES-256-CBC using the 32-character terminal resource key.
     *
     * @param  array<string, mixed>  $data
     */
    public function encrypt(array $data, ?string $key = null): string
    {
        $plainText = urlencode(json_encode([$data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $encrypted = openssl_encrypt(
            $plainText,
            'aes-256-cbc',
            $this->resolveKey($key),
            OPENSSL_RAW_DATA,
            self::DEFAULT_IV
        );

        if ($encrypted === false) {
            throw new Exception('Al Rajhi Encryption Failed: '.openssl_error_string());
        }

        return bin2hex($encrypted);
    }

    /**
     * Decrypt a gateway "trandata" hex string into the transaction fields.
     *
     * @return array<string, mixed>
     */
    public function decrypt(string $encryptedHex, ?string $key = null): array
    {
        $ciphertext = @hex2bin(trim($encryptedHex));
        if ($ciphertext === false) {
            throw new Exception('Al Rajhi Decryption Failed: Invalid hex string provided.');
        }

        $decrypted = openssl_decrypt(
            $ciphertext,
            'aes-256-cbc',
            $this->resolveKey($key),
            OPENSSL_RAW_DATA,
            self::DEFAULT_IV
        );

        if ($decrypted === false) {
            throw new Exception('Al Rajhi Decryption Failed: '.openssl_error_string());
        }

        $result = json_decode($decrypted, true);
        if (! is_array($result)) {
            $result = json_decode(urldecode($decrypted), true);
        }

        if (! is_array($result)) {
            throw new Exception('Al Rajhi Decryption Failed: Decrypted text is not valid JSON.');
        }

        return $this->unwrapList($result);
    }

    /**
     * Initiate a Bank Hosted payment session for an Order.
     *
     * @param  array<string, mixed>  $extra
     * @return array{success: bool, payment_url: ?string, payment_id: ?string, raw: array<string, mixed>, error: ?string}
     */
    public function initiatePayment(Order $order, string $responseUrl, string $errorUrl, array $extra = []): array
    {
        if (! $this->isConfigured()) {
            throw new Exception('بيانات اعتماد بوابة دفع الراجحي غير مكتملة (Tranportal ID, Password, Resource Key).');
        }

        $amount = $this->formatAmount($order->total_amount);

        $payload = array_merge([
            'amt' => $amount,
            'action' => '1',
            'password' => $this->password,
            'id' => $this->tranportalId,
            'currencyCode' => $this->currencyCode,
            'trackId' => $this->makeTrackId($order),
            'responseURL' => $responseUrl,
            'errorURL' => $errorUrl,
            'langid' => 'ar',
            'udf1' => (string) $order->id,
            'udf2' => (string) $order->user_id,
            'udf3' => (string) $order->order_type,
        ], $extra);

        $requestBody = [[
            'id' => $this->tranportalId,
            'trandata' => $this->encrypt($payload),
            'responseURL' => $responseUrl,
            'errorURL' => $errorUrl,
        ]];

        Log::info('Al Rajhi Payment Initiation Request', [
            'order_number' => $order->order_number,
            'amount' => $amount,
            'mode' => $this->mode,
        ]);

        try {
            $response = Http::timeout(25)
                ->acceptJson()
                ->asJson()
                ->withHeaders(['X-FORWARDED-FOR' => request()->ip() ?? '127.0.0.1'])
                ->post($this->baseUrl.'hosted.htm', $requestBody);

            if (! $response->successful()) {
                Log::error('Al Rajhi Gateway HTTP Error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return $this->failedInitiation('تعذر الاتصال بخادم بنك الراجحي: كود '.$response->status());
            }

            $result = $this->unwrapList((array) $response->json());

            Log::info('Al Rajhi Payment Initiation Response', [
                'order_number' => $order->order_number,
                'status' => $result['status'] ?? null,
                'error' => $result['error'] ?? null,
            ]);

            if ((string) ($result['status'] ?? '') !== '1' || empty($result['result'])) {
                $error = $result['errorText'] ?? $result['error'] ?? 'فشل إنشاء رابط الدفع لدى البنك.';

                return $this->failedInitiation($error, $result);
            }

            [$paymentId, $paymentPageUrl] = array_pad(explode(':', (string) $result['result'], 2), 2, null);

            if (empty($paymentId) || empty($paymentPageUrl)) {
                return $this->failedInitiation('استجابة غير متوقعة من البنك عند إنشاء رابط الدفع.', $result);
            }

            return [
                'success' => true,
                'payment_url' => $paymentPageUrl.'?PaymentID='.$paymentId,
                'payment_id' => $paymentId,
                'raw' => $result,
                'error' => null,
            ];

        } catch (Exception $e) {
            Log::error('Al Rajhi Initiate Payment Exception', [
                'message' => $e->getMessage(),
            ]);

            return $this->failedInitiation($e->getMessage());
        }
    }

    /**
     * Verify and parse the incoming callback trandata from the gateway.
     *
     * @return array{is_paid: bool, result_code: string, transaction_id: ?string, payment_id: ?string, track_id: ?string, amount: ?string, auth_code: ?string, raw: array<string, mixed>, error: ?string}
     */
    public function verifyCallback(string $encryptedTrandata): array
    {
        try {
            $data = $this->decrypt($encryptedTrandata);

            $resultCode = strtoupper((string) ($data['result'] ?? ''));
            $isPaid = $resultCode === 'CAPTURED';

            return [
                'is_paid' => $isPaid,
                'result_code' => $resultCode,
                'transaction_id' => $data['tranid'] ?? $data['transId'] ?? null,
                'payment_id' => $data['paymentId'] ?? $data['paymentid'] ?? null,
                'track_id' => $data['trackId'] ?? $data['trackid'] ?? null,
                'amount' => isset($data['amt']) ? (string) $data['amt'] : null,
                'auth_code' => $data['authCode'] ?? null,
                'raw' => $data,
                'error' => $isPaid ? null : ($data['errorText'] ?? $data['error_text'] ?? "حالة العملية: {$resultCode}"),
            ];

        } catch (Exception $e) {
            Log::error('Al Rajhi Verify Callback Error', [
                'message' => $e->getMessage(),
            ]);

            return [
                'is_paid' => false,
                'result_code' => 'DECRYPTION_ERROR',
                'transaction_id' => null,
                'payment_id' => null,
                'track_id' => null,
                'amount' => null,
                'auth_code' => null,
                'raw' => [],
                'error' => 'فشل فك تشفير استجابة البنك: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Ask the gateway for the real status of a transaction (Inquiry, action 8 on tranportal.htm).
     *
     * "reachable" is false only when the gateway could not be contacted or answered with an
     * unreadable response; any definitive answer from the bank is reported as reachable.
     *
     * @return array{reachable: bool, is_paid: bool, result_code: ?string, amount: ?string, raw: array<string, mixed>, error: ?string}
     */
    public function inquireTransaction(Order $order, string $trackId, ?string $paymentId = null): array
    {
        $payload = [
            'amt' => $this->formatAmount($order->total_amount),
            'action' => '8',
            'password' => $this->password,
            'id' => $this->tranportalId,
            'currencyCode' => $this->currencyCode,
            'trackId' => $trackId,
            'udf5' => $paymentId ? 'PaymentID' : 'TrackID',
            'transId' => $paymentId ?: $trackId,
        ];

        try {
            $response = Http::timeout(25)
                ->acceptJson()
                ->asJson()
                ->withHeaders(['X-FORWARDED-FOR' => request()->ip() ?? '127.0.0.1'])
                ->post($this->baseUrl.'tranportal.htm', [[
                    'id' => $this->tranportalId,
                    'trandata' => $this->encrypt($payload),
                ]]);

            if (! $response->successful()) {
                Log::error('Al Rajhi Inquiry HTTP Error', [
                    'order_number' => $order->order_number,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return $this->unreachableInquiry('HTTP '.$response->status());
            }

            $result = $this->unwrapList((array) $response->json());

            if ((string) ($result['status'] ?? '') !== '1' || empty($result['trandata'])) {
                Log::error('Al Rajhi Inquiry Rejected', [
                    'order_number' => $order->order_number,
                    'track_id' => $trackId,
                    'error' => $result['error'] ?? null,
                    'error_text' => $result['errorText'] ?? null,
                ]);

                return [
                    'reachable' => true,
                    'is_paid' => false,
                    'result_code' => null,
                    'amount' => null,
                    'raw' => $result,
                    'error' => $result['errorText'] ?? $result['error'] ?? 'رفض البنك طلب الاستعلام عن العملية.',
                ];
            }

            $data = $this->decrypt((string) $result['trandata']);
            $resultCode = strtoupper((string) ($data['result'] ?? ''));

            Log::info('Al Rajhi Inquiry Response', [
                'order_number' => $order->order_number,
                'track_id' => $trackId,
                'result' => $resultCode,
                'amount' => $data['amt'] ?? null,
            ]);

            return [
                'reachable' => true,
                'is_paid' => in_array($resultCode, ['CAPTURED', 'SUCCESS'], true),
                'result_code' => $resultCode,
                'amount' => isset($data['amt']) ? (string) $data['amt'] : null,
                'raw' => $data,
                'error' => $data['errorText'] ?? null,
            ];

        } catch (Exception $e) {
            Log::error('Al Rajhi Inquiry Exception', [
                'order_number' => $order->order_number,
                'message' => $e->getMessage(),
            ]);

            return $this->unreachableInquiry($e->getMessage());
        }
    }

    /**
     * Double-check a successful callback against the gateway Inquiry API before trusting it.
     *
     * If the bank answers and does not confirm the capture (or reports a different amount), the
     * payment is treated as not paid. If the bank cannot be reached, the encrypted callback is
     * kept as the source of truth so customers are not blocked by a temporary outage.
     *
     * @param  array<string, mixed>  $verification
     * @return array<string, mixed>
     */
    public function confirmWithInquiry(array $verification, Order $order): array
    {
        if (! ($verification['is_paid'] ?? false) || ! config('services.alrajhi.verify_with_inquiry', true)) {
            return $verification;
        }

        $inquiry = $this->inquireTransaction(
            $order,
            (string) ($verification['track_id'] ?? $order->order_number),
            $verification['payment_id'] ?? null
        );

        $verification['inquiry'] = $inquiry;

        if (! $inquiry['reachable']) {
            Log::warning('Al Rajhi Inquiry unavailable, relying on encrypted callback', [
                'order_number' => $order->order_number,
                'error' => $inquiry['error'],
            ]);

            return $verification;
        }

        $amountConfirmed = $inquiry['amount'] === null || $this->amountMatchesOrder($inquiry['amount'], $order);

        if (! $inquiry['is_paid'] || ! $amountConfirmed) {
            Log::critical('Al Rajhi Inquiry did not confirm callback payment', [
                'order_number' => $order->order_number,
                'callback_result' => $verification['result_code'] ?? null,
                'inquiry_result' => $inquiry['result_code'],
                'inquiry_amount' => $inquiry['amount'],
                'inquiry_error' => $inquiry['error'],
            ]);

            $verification['is_paid'] = false;
            $verification['error'] = 'تعذر تأكيد عملية الدفع مع البنك، يرجى التواصل مع الدعم.';
        }

        return $verification;
    }

    /**
     * Build a unique track ID per payment attempt, since the gateway rejects reused track IDs.
     */
    public function makeTrackId(Order $order): string
    {
        return $order->order_number.'-'.strtoupper(Str::random(6));
    }

    /**
     * Find the order a gateway callback belongs to, using the order ID sent in udf1.
     *
     * @param  array{track_id: ?string, raw: array<string, mixed>}  $verification
     */
    public function findOrderForCallback(array $verification): ?Order
    {
        $trackId = (string) ($verification['track_id'] ?? '');
        $orderId = $verification['raw']['udf1'] ?? null;

        if (! empty($orderId)) {
            $order = Order::find($orderId);

            if ($order && $trackId !== '' && str_starts_with($trackId, (string) $order->order_number)) {
                return $order;
            }
        }

        return $trackId !== '' ? Order::where('order_number', $trackId)->first() : null;
    }

    /**
     * Determine whether the amount reported by the gateway matches the order total.
     */
    public function amountMatchesOrder(?string $paidAmount, Order $order): bool
    {
        if ($paidAmount === null || ! is_numeric($paidAmount)) {
            return false;
        }

        return $this->formatAmount($paidAmount) === $this->formatAmount($order->total_amount);
    }

    /**
     * Format an amount with two decimals as expected by the gateway.
     */
    public function formatAmount(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * Resolve the 32-byte AES-256 key from the terminal resource key.
     */
    protected function resolveKey(?string $key = null): string
    {
        $key = (string) ($key ?: $this->resourceKey);

        if (strlen($key) !== 32) {
            throw new Exception('Al Rajhi resource key must be exactly 32 characters.');
        }

        return $key;
    }

    /**
     * The gateway wraps payloads in a single-element JSON array; return the inner object.
     *
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    protected function unwrapList(array $data): array
    {
        if (array_is_list($data) && isset($data[0]) && is_array($data[0])) {
            return $data[0];
        }

        return $data;
    }

    /**
     * @return array{reachable: bool, is_paid: bool, result_code: ?string, amount: ?string, raw: array<string, mixed>, error: ?string}
     */
    protected function unreachableInquiry(string $error): array
    {
        return [
            'reachable' => false,
            'is_paid' => false,
            'result_code' => null,
            'amount' => null,
            'raw' => [],
            'error' => $error,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{success: bool, payment_url: ?string, payment_id: ?string, raw: array<string, mixed>, error: ?string}
     */
    protected function failedInitiation(string $error, array $raw = []): array
    {
        return [
            'success' => false,
            'payment_url' => null,
            'payment_id' => null,
            'raw' => $raw,
            'error' => $error,
        ];
    }
}
