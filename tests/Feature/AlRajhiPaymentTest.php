<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\KioskMachine;
use App\Models\KioskSession;
use App\Models\Order;
use App\Models\User;
use App\Services\Payment\AlRajhiPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AlRajhiPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const HOSTED_URL = 'https://securepayments.alrajhibank.com.sa/pg/payment/hosted.htm';

    private const TRANPORTAL_URL = 'https://securepayments.alrajhibank.com.sa/pg/payment/tranportal.htm';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.alrajhi.tranportal_id', 'TEST_TRAN_ID');
        Config::set('services.alrajhi.password', 'TEST_PASS_123');
        Config::set('services.alrajhi.resource_key', '12345678901234567890123456789012');
        Config::set('services.alrajhi.currency_code', '682');
        Config::set('services.alrajhi.mode', 'sandbox');
        Config::set('services.alrajhi.base_url', null);

        Http::preventStrayRequests();
    }

    /**
     * Fake the gateway Inquiry API, echoing back the inquired track ID and amount unless overridden.
     */
    private function fakeInquiry(string $result = 'CAPTURED', ?string $amount = null): void
    {
        Http::fake([
            self::TRANPORTAL_URL => function (Request $request) use ($result, $amount) {
                $service = new AlRajhiPaymentService;
                $inquiry = $service->decrypt($request->data()[0]['trandata']);

                return Http::response([[
                    'status' => '1',
                    'trandata' => $service->encrypt([
                        'result' => $result,
                        'amt' => $amount ?? $inquiry['amt'],
                        'trackId' => $inquiry['trackId'],
                    ]),
                ]], 200);
            },
        ]);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'عبدالله السبيعي',
            'phone' => '0509998877',
            'phone_verified_at' => now(),
            'status' => 'active',
        ]);
    }

    private function createOrder(User $user, string $status = 'pending', string $paymentStatus = 'unpaid'): Order
    {
        $branch = Branch::create([
            'name' => ['ar' => 'فرع الرياض', 'en' => 'Riyadh Branch'],
            'address' => ['ar' => 'شارع الملك فهد', 'en' => 'King Fahd Road'],
            'city' => 'الرياض',
            'phone' => '0119998877',
            'is_active' => true,
        ]);

        return Order::create([
            'order_number' => 'ORD-RAJHI-'.uniqid(),
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'order_type' => 'pre_order',
            'status' => $status,
            'payment_status' => $paymentStatus,
            'payment_method' => 'alrajhi',
            'subtotal' => 50.00,
            'tax_amount' => 7.50,
            'discount_amount' => 0.00,
            'delivery_fee' => 0.00,
            'total_amount' => 57.50,
        ]);
    }

    public function test_service_can_encrypt_and_decrypt_payload(): void
    {
        $service = new AlRajhiPaymentService;

        $originalData = [
            'id' => 'TEST_ID',
            'amt' => '100.00',
            'trackId' => 'ORD-999',
            'result' => 'CAPTURED',
        ];

        $encrypted = $service->encrypt($originalData);
        $this->assertIsString($encrypted);
        $this->assertTrue(ctype_xdigit($encrypted));

        $decrypted = $service->decrypt($encrypted);
        $this->assertEquals($originalData['id'], $decrypted['id']);
        $this->assertEquals($originalData['amt'], $decrypted['amt']);
        $this->assertEquals($originalData['trackId'], $decrypted['trackId']);
        $this->assertEquals($originalData['result'], $decrypted['result']);
    }

    public function test_checkout_redirects_to_alrajhi_payment_url(): void
    {
        $user = $this->createUser();
        $order = $this->createOrder($user);

        Http::fake([
            self::HOSTED_URL => Http::response([[
                'status' => '1',
                'result' => '600202312345678:https://securepayments.alrajhibank.com.sa/pg/paymentpage.htm',
            ]], 200),
        ]);

        $response = $this->get(route('payment.alrajhi.checkout', $order));

        $response->assertRedirect('https://securepayments.alrajhibank.com.sa/pg/paymentpage.htm?PaymentID=600202312345678');

        Http::assertSent(function (Request $request) use ($order): bool {
            $body = $request->data();
            $trandata = (new AlRajhiPaymentService)->decrypt($body[0]['trandata']);

            return $request->url() === self::HOSTED_URL
                && $request->header('X-FORWARDED-FOR') === ['127.0.0.1']
                && $body[0]['id'] === 'TEST_TRAN_ID'
                && $body[0]['responseURL'] === route('payment.alrajhi.callback')
                && $trandata['action'] === '1'
                && $trandata['password'] === 'TEST_PASS_123'
                && $trandata['amt'] === '57.50'
                && str_starts_with($trandata['trackId'], $order->order_number.'-')
                && $trandata['udf1'] === (string) $order->id;
        });
    }

    public function test_each_checkout_attempt_uses_a_unique_track_id(): void
    {
        $order = $this->createOrder($this->createUser());

        Http::fake([
            self::HOSTED_URL => Http::response([[
                'status' => '1',
                'result' => '600202312345678:https://securepayments.alrajhibank.com.sa/pg/paymentpage.htm',
            ]], 200),
        ]);

        $this->get(route('payment.alrajhi.checkout', $order));
        $this->get(route('payment.alrajhi.checkout', $order));

        $service = new AlRajhiPaymentService;
        $trackIds = Http::recorded()
            ->map(fn (array $pair): string => $service->decrypt($pair[0]->data()[0]['trandata'])['trackId'])
            ->unique();

        $this->assertCount(2, $trackIds);
    }

    public function test_callback_with_suffixed_track_id_marks_order_paid(): void
    {
        $this->fakeInquiry();

        $order = $this->createOrder($this->createUser());

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'result' => 'CAPTURED',
            'tranid' => 'ARB-TXN-SFX',
            'trackId' => $order->order_number.'-AB12CD',
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ]);

        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.success');

        $this->assertEquals('paid', $order->refresh()->payment_status);
    }

    public function test_checkout_shows_failure_when_gateway_rejects_request(): void
    {
        $user = $this->createUser();
        $order = $this->createOrder($user);

        Http::fake([
            self::HOSTED_URL => Http::response([[
                'status' => '2',
                'error' => 'IPAY0100013',
                'errorText' => 'Invalid tranportal id',
            ]], 200),
        ]);

        $response = $this->get(route('payment.alrajhi.checkout', $order));

        $response->assertOk();
        $response->assertViewIs('payments.alrajhi.failed');
        $response->assertSee('Invalid tranportal id');
    }

    public function test_checkout_redirects_if_order_already_paid(): void
    {
        $user = $this->createUser();
        $order = $this->createOrder($user, status: 'completed', paymentStatus: 'paid');

        $response = $this->get(route('payment.alrajhi.checkout', $order));

        $response->assertRedirect(route('admin.orders.invoice', $order));
    }

    public function test_callback_successful_payment_updates_order_and_creates_payment(): void
    {
        $this->fakeInquiry();

        $user = $this->createUser();
        $order = $this->createOrder($user);

        $service = new AlRajhiPaymentService;
        $callbackPayload = [
            'result' => 'CAPTURED',
            'tranid' => 'ARB-TXN-777888',
            'trackId' => $order->order_number,
            'amt' => '57.50',
            'authCode' => 'AUTH123',
            'udf1' => (string) $order->id,
        ];

        $encryptedTrandata = $service->encrypt($callbackPayload);

        $response = $this->post(route('payment.alrajhi.callback'), [
            'trandata' => $encryptedTrandata,
        ]);

        $response->assertOk();
        $response->assertViewIs('payments.alrajhi.success');
        $response->assertSee('تم الدفع بنجاح');
        $response->assertSee($order->order_number);

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('processing', $order->status);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'gateway' => 'alrajhi',
            'transaction_id' => 'ARB-TXN-777888',
            'status' => 'successful',
        ]);

        $this->assertDatabaseHas('app_notifications', [
            'user_id' => $user->id,
            'order_id' => $order->id,
            'type' => 'payment_success',
        ]);
    }

    public function test_callback_declined_payment_marks_payment_failed_and_keeps_order_unpaid(): void
    {
        $user = $this->createUser();
        $order = $this->createOrder($user);

        $service = new AlRajhiPaymentService;
        $callbackPayload = [
            'result' => 'DECLINED',
            'errorText' => 'Insufficient funds',
            'tranid' => 'ARB-FAIL-111222',
            'trackId' => $order->order_number,
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ];

        $encryptedTrandata = $service->encrypt($callbackPayload);

        $response = $this->post(route('payment.alrajhi.callback'), [
            'trandata' => $encryptedTrandata,
        ]);

        $response->assertOk();
        $response->assertViewIs('payments.alrajhi.failed');
        $response->assertSee('Insufficient funds');

        $order->refresh();
        $this->assertEquals('unpaid', $order->payment_status);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'gateway' => 'alrajhi',
            'status' => 'failed',
        ]);
    }

    public function test_callback_with_amount_mismatch_does_not_mark_order_paid(): void
    {
        $user = $this->createUser();
        $order = $this->createOrder($user);

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'result' => 'CAPTURED',
            'tranid' => 'ARB-TXN-LOW',
            'trackId' => $order->order_number,
            'amt' => '1.00',
            'udf1' => (string) $order->id,
        ]);

        $response = $this->post(route('payment.alrajhi.callback'), [
            'trandata' => $encryptedTrandata,
        ]);

        $response->assertViewIs('payments.alrajhi.failed');

        $this->assertEquals('unpaid', $order->refresh()->payment_status);
        $this->assertDatabaseMissing('payments', [
            'order_id' => $order->id,
            'status' => 'successful',
        ]);
    }

    public function test_repeated_successful_callback_is_processed_once(): void
    {
        $this->fakeInquiry();

        $user = $this->createUser();
        $order = $this->createOrder($user);

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'result' => 'CAPTURED',
            'tranid' => 'ARB-TXN-DUP',
            'trackId' => $order->order_number,
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ]);

        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.success');
        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.success');

        $this->assertDatabaseCount('order_status_histories', 1);
        $this->assertDatabaseCount('app_notifications', 1);
    }

    public function test_successful_callback_is_confirmed_with_inquiry_api(): void
    {
        $this->fakeInquiry();
        $order = $this->createOrder($this->createUser());
        $trackId = $order->order_number.'-AB12CD';

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'paymentId' => '600202633514257799',
            'result' => 'CAPTURED',
            'transId' => 'ARB-TXN-INQ',
            'trackId' => $trackId,
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ]);

        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.success');

        Http::assertSent(function (Request $request) use ($trackId): bool {
            if ($request->url() !== self::TRANPORTAL_URL) {
                return false;
            }

            $inquiry = (new AlRajhiPaymentService)->decrypt($request->data()[0]['trandata']);

            return $request->data()[0]['id'] === 'TEST_TRAN_ID'
                && $request->hasHeader('X-FORWARDED-FOR')
                && $inquiry['action'] === '8'
                && $inquiry['amt'] === '57.50'
                && $inquiry['trackId'] === $trackId
                && $inquiry['udf5'] === 'PaymentID'
                && $inquiry['transId'] === '600202633514257799';
        });

        $this->assertEquals('paid', $order->refresh()->payment_status);
    }

    public function test_callback_is_not_paid_when_inquiry_does_not_confirm_capture(): void
    {
        $this->fakeInquiry('NOT CAPTURED');
        $order = $this->createOrder($this->createUser());

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'result' => 'CAPTURED',
            'transId' => 'ARB-TXN-FAKE',
            'trackId' => $order->order_number,
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ]);

        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.failed')
            ->assertSee('تعذر تأكيد عملية الدفع مع البنك');

        $this->assertEquals('unpaid', $order->refresh()->payment_status);
        $this->assertDatabaseMissing('payments', ['order_id' => $order->id, 'status' => 'successful']);
    }

    public function test_callback_is_not_paid_when_inquiry_reports_a_different_amount(): void
    {
        $this->fakeInquiry('CAPTURED', '1.00');
        $order = $this->createOrder($this->createUser());

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'result' => 'CAPTURED',
            'transId' => 'ARB-TXN-AMT',
            'trackId' => $order->order_number,
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ]);

        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.failed');

        $this->assertEquals('unpaid', $order->refresh()->payment_status);
    }

    public function test_callback_relies_on_encrypted_response_when_inquiry_is_unreachable(): void
    {
        Http::fake([self::TRANPORTAL_URL => Http::response('Service Unavailable', 503)]);
        $order = $this->createOrder($this->createUser());

        $encryptedTrandata = (new AlRajhiPaymentService)->encrypt([
            'result' => 'CAPTURED',
            'transId' => 'ARB-TXN-DOWN',
            'trackId' => $order->order_number,
            'amt' => '57.50',
            'udf1' => (string) $order->id,
        ]);

        $this->post(route('payment.alrajhi.callback'), ['trandata' => $encryptedTrandata])
            ->assertViewIs('payments.alrajhi.success');

        $this->assertEquals('paid', $order->refresh()->payment_status);
    }

    public function test_callback_without_trandata_shows_gateway_error_text(): void
    {
        $this->post(route('payment.alrajhi.callback'), [
            'paymentid' => '600202633514257799',
            'Error' => 'IPAY0100124',
            'ErrorText' => 'Problem occurred while validating transaction data',
        ])
            ->assertViewIs('payments.alrajhi.failed')
            ->assertSee('Problem occurred while validating transaction data (IPAY0100124)');
    }

    public function test_error_redirect_without_trandata_shows_gateway_error_text(): void
    {
        $this->post(route('payment.alrajhi.error'), [
            'ErrorText' => 'Transaction cancelled by user',
        ])
            ->assertViewIs('payments.alrajhi.failed')
            ->assertSee('Transaction cancelled by user');
    }

    public function test_api_initiate_payment_for_authenticated_user(): void
    {
        $user = $this->createUser();
        $order = $this->createOrder($user);

        Sanctum::actingAs($user);

        Http::fake([
            self::HOSTED_URL => Http::response([[
                'status' => '1',
                'result' => 'PAY-API-999:https://securepayments.alrajhibank.com.sa/pg/paymentpage.htm',
            ]], 200),
        ]);

        $response = $this->postJson('/api/v1/payments/alrajhi/initiate', [
            'order_id' => $order->id,
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'payment_url' => 'https://securepayments.alrajhibank.com.sa/pg/paymentpage.htm?PaymentID=PAY-API-999',
                'payment_id' => 'PAY-API-999',
                'order_number' => $order->order_number,
            ]);
    }

    public function test_self_print_order_and_kiosk_sync_with_alrajhi_callback(): void
    {
        $this->fakeInquiry();

        $user = $this->createUser();
        $branch = Branch::create([
            'name' => ['ar' => 'فرع الرياض', 'en' => 'Riyadh Branch'],
            'address' => ['ar' => 'شارع التحلية', 'en' => 'Tahlia St'],
            'city' => 'الرياض',
            'phone' => '0112345678',
            'is_active' => true,
        ]);

        $kiosk = KioskMachine::create([
            'branch_id' => $branch->id,
            'machine_code' => 'KSK-ARB-01',
            'qr_token' => 'QR-ARB-001',
            'name' => ['ar' => 'كشك الراجحي', 'en' => 'Al Rajhi Kiosk'],
            'status' => 'online',
            'paper_tray_a4_sheets' => 200,
            'paper_tray_a3_sheets' => 50,
            'black_toner_level' => 100,
        ]);

        $session = KioskSession::create([
            'kiosk_machine_id' => $kiosk->id,
            'session_token' => 'sess_alrajhi_'.uniqid(),
            'status' => 'awaiting_payment',
            'file_name' => 'document.pdf',
            'file_path' => 'kiosk/document.pdf',
            'detected_page_count' => 5,
            'copies_count' => 1,
            'total_sheets' => 5,
            'total_price' => 5.00,
            'expires_at' => now()->addMinutes(10),
        ]);

        $order = Order::create([
            'order_number' => 'ORD-KSK-'.uniqid(),
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'kiosk_machine_id' => $kiosk->id,
            'order_type' => 'self_printing',
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'alrajhi',
            'subtotal' => 4.35,
            'tax_amount' => 0.65,
            'total_amount' => 5.00,
        ]);

        $session->update(['order_id' => $order->id]);

        $service = new AlRajhiPaymentService;
        $callbackPayload = [
            'result' => 'CAPTURED',
            'tranid' => 'ARB-KSK-777',
            'trackId' => $order->order_number,
            'amt' => '5.00',
            'udf1' => (string) $order->id,
        ];
        $encryptedTrandata = $service->encrypt($callbackPayload);

        $response = $this->post(route('payment.alrajhi.callback'), [
            'trandata' => $encryptedTrandata,
        ]);

        $response->assertOk();
        $response->assertViewIs('payments.alrajhi.success');

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('completed', $order->status);

        // Kiosk session must now be set to printing!
        $session->refresh();
        $this->assertEquals('printing', $session->status);
    }
}
