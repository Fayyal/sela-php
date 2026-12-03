<?php
/**
 * Sela Pay — مكتبة PHP (ملف واحد، بلا اعتماديات غير cURL)
 * الوثيقة: https://pay.selapay.ly/docs
 *
 *   $sela = new Sela('sl_live_…');                     // رمز الوصول من لوحة التاجر (sl_test_… للاختبار)
 *   $p = $sela->createCheckout(['amount' => '100.00', 'reference' => 'ORDER_12345',
 *        'return_url' => 'https://shop.example.ly/thanks'], 'ORDER_12345');
 *   header('Location: ' . $p['url']);
 *
 *   // في عنوان استقبال الإشعارات:
 *   $event = Sela::webhook($webhookSecret);            // يتحقق من التوقيع ويعيد الحمولة، أو يرمي SelaException
 *   if ($event['event'] === 'payment.success') { … }
 */
class SelaException extends \Exception
{
    /** @var string اسم الخطأ مثل UNAUTHORIZED أو INVALID_INPUTS */
    public $errorCode;
    /** @var array أخطاء الخانات إن وُجدت */
    public $fields;

    public function __construct($message, $errorCode = 'UNKNOWN', $status = 0, array $fields = [])
    {
        parent::__construct($message, $status);
        $this->errorCode = $errorCode;
        $this->fields    = $fields;
    }
}

class Sela
{
    const VERSION = '1.1.0';

    private $token;
    private $base;
    private $test;
    private $timeout;

    /**
     * @param string $accessToken رمز الوصول: sl_live_… للإنتاج أو sl_test_… للاختبار
     * @param array  $options     base_url (افتراضيًا https://pay.selapay.ly) و timeout بالثواني
     */
    public function __construct($accessToken, array $options = [])
    {
        $this->token   = (string) $accessToken;
        $this->test    = strpos($this->token, 'sl_test_') === 0;
        $this->base    = rtrim(isset($options['base_url']) ? $options['base_url'] : 'https://pay.selapay.ly', '/');
        $this->timeout = isset($options['timeout']) ? (int) $options['timeout'] : 30;
    }

    /** هل المكتبة على بيئة الاختبار؟ */
    public function isTest() { return $this->test; }

    /* ----------------------- كائن الدفع (API v2، الموصى به) ----------------------- */

    /**
     * ينشئ طلب دفع ويعيد كائن الدفع: id, url, status …
     * الحقول: amount, return_url (مطلوبان)، reference, description, customer, metadata, allowed_methods, expires_in_minutes, locale
     */
    public function createCheckout(array $fields, $idempotencyKey = null)
    {
        $r = $this->request('POST', '/api/v2/payments', $fields, $idempotencyKey);
        return $r['data'];
    }

    /** يقرأ كائن الدفع برقمه — مصدر الحقيقة لحالته (open, paid, failed, expired, cancelled) */
    public function getPayment($id)
    {
        $r = $this->request('GET', '/api/v2/payments/' . rawurlencode($id));
        return $r['data'];
    }

    /** قائمة الطلبات: ['reference' => …, 'status' => …, 'page' => …, 'per_page' => …] */
    public function listPayments(array $filters = [])
    {
        return $this->request('GET', '/api/v2/payments' . ($filters ? '?' . http_build_query($filters) : ''));
    }

    /** يلغي طلبًا مفتوحًا */
    public function cancelPayment($id)
    {
        $r = $this->request('POST', '/api/v2/payments/' . rawurlencode($id) . '/cancel');
        return $r['data'];
    }

    /* ------------------------- صفحة الدفع المستضافة (v1) ------------------------- */

    /** ينشئ دفعة ويعيد ['payment_url' => …, 'transaction_id' => …]. الحقول: amount, custom, full_name, email, return_url … */
    public function createPayment(array $fields, $idempotencyKey = null)
    {
        $fields += ['currency' => 'LYD'];
        $r = $this->request('POST', $this->hosted('payment/create'), $fields, $idempotencyKey);
        return $r['data'];
    }

    /** حالة دفعة برقمها (TRX_…) */
    public function paymentStatus($transactionId)
    {
        $r = $this->request('GET', $this->hosted('payment/status/' . rawurlencode($transactionId)));
        return $r['data'];
    }

    /** الوسائل المفعّلة وأسماؤها المعتمدة */
    public function gateways()
    {
        $r = $this->request('GET', $this->hosted('gateways'));
        return $r['data'];
    }

    /** ينشئ رابط دفع */
    public function createPaymentLink(array $fields)
    {
        $r = $this->request('POST', $this->hosted('payment-links'), $fields);
        return $r['data'];
    }

    /* ------------------------- الدفع داخل نظامك بالرمز ------------------------- */

    /** الخطوة الأولى: يرسل رمز التحقق إلى الزبون ويعيد process_id */
    public function verify($gateway, array $fields)
    {
        $r = $this->request('POST', '/api/v1/transaction/' . rawurlencode($gateway) . '/verify', $fields);
        return $r['result'];
    }

    /** الخطوة الثانية: يؤكد الدفع بالرمز */
    public function confirm($gateway, array $fields, $idempotencyKey = null)
    {
        $r = $this->request('POST', '/api/v1/transaction/' . rawurlencode($gateway) . '/confirm', $fields, $idempotencyKey);
        return $r['result'];
    }

    /* ------------------------------ الإشعارات ------------------------------ */

    /** يتحقق من توقيع إشعار: $payload الجسم الخام كما وصل، $signature قيمة الترويسة X-Sela-Signature */
    public static function verifySignature($payload, $signature, $webhookSecret)
    {
        return is_string($signature) && $signature !== ''
            && hash_equals(hash_hmac('sha256', (string) $payload, (string) $webhookSecret), $signature);
    }

    /**
     * يقرأ الإشعار الوارد في الطلب الحالي، يتحقق من توقيعه ومن حداثته، ويعيد حمولته مصفوفة.
     * @param int $tolerance أقصى عمر مقبول للإشعار بالثواني (0 = بلا فحص)
     */
    public static function webhook($webhookSecret, $tolerance = 600)
    {
        $payload   = file_get_contents('php://input');
        $signature = isset($_SERVER['HTTP_X_SELA_SIGNATURE']) ? $_SERVER['HTTP_X_SELA_SIGNATURE'] : '';
        if (!self::verifySignature($payload, $signature, $webhookSecret)) {
            throw new SelaException('Invalid webhook signature', 'INVALID_SIGNATURE', 401);
        }
        $data = json_decode($payload, true);
        if (!is_array($data)) {
            throw new SelaException('Invalid webhook body', 'INVALID_INPUTS', 400);
        }
        if ($tolerance > 0 && isset($data['timestamp']) && abs(time() - (int) $data['timestamp']) > $tolerance) {
            throw new SelaException('Webhook is too old', 'STALE_WEBHOOK', 400);
        }
        return $data;
    }

    /* -------------------------------- داخلي -------------------------------- */

    private function hosted($path)
    {
        return ($this->test ? '/pay/sandbox/api/v1/' : '/pay/api/v1/') . $path;
    }

    private function request($method, $path, array $body = [], $idempotencyKey = null)
    {
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->token, 'User-Agent: sela-php/' . self::VERSION];
        if ($idempotencyKey) $headers[] = 'Idempotency-Key: ' . $idempotencyKey;

        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST  => $method,
        ]);
        if ($method !== 'GET') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new SelaException('Network error: ' . $err, 'NETWORK', 0);
        }
        $json = json_decode($raw, true);
        if ($status >= 400 || !is_array($json)) {
            $e = (is_array($json) && isset($json['error']) && is_array($json['error'])) ? $json['error'] : [];
            throw new SelaException(
                isset($e['message']) ? $e['message'] : 'Request failed with HTTP ' . $status,
                isset($e['code']) ? $e['code'] : 'UNKNOWN',
                $status,
                isset($e['fields']) && is_array($e['fields']) ? $e['fields'] : []
            );
        }
        return $json;
    }
}
