<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/../src/Paymos/PaymosClient.php';
require_once __DIR__ . '/../src/Paymos/ProblemDetails.php';
require_once __DIR__ . '/../src/Paymos/WebhookVerifier.php';
require_once __DIR__ . '/../src/Paymos/CheckoutSigner.php';
require_once __DIR__ . '/../src/Paymos/CheckoutHandler.php';
require_once __DIR__ . '/../src/Paymos/WebhookHandler.php';
require_once __DIR__ . '/../src/Paymos/CheckoutController.php';
require_once __DIR__ . '/../src/Paymos/WebhookController.php';
require_once __DIR__ . '/../controller.php';
require_once __DIR__ . '/../blocks/paymos_payment_button/controller.php';
require_once __DIR__ . '/../controllers/single_page/dashboard/system/paymos.php';
require_once __DIR__ . '/../controllers/single_page/dashboard/system/paymos/settings.php';

use Concrete\Core\Block\BlockType\BlockType;
use Concrete\Core\Error\ErrorList\ErrorList;
use Concrete\Core\Page\Page;
use Concrete\Core\Page\Single as SinglePage;
use Concrete\Core\Validation\CSRF\Token;
use Concrete\Package\PaymosPayments\Block\PaymosPaymentButton\Controller as ButtonBlockController;
use Concrete\Package\PaymosPayments\Controller as PackageController;
use Concrete\Package\PaymosPayments\Controller\SinglePage\Dashboard\System\Paymos as PaymosSectionController;
use Concrete\Package\PaymosPayments\Controller\SinglePage\Dashboard\System\Paymos\Settings as SettingsController;
use Paymos\ConcreteCms\CheckoutController;
use Paymos\ConcreteCms\CheckoutHandler;
use Paymos\ConcreteCms\CheckoutSigner;
use Paymos\ConcreteCms\PaymosClient;
use Paymos\ConcreteCms\ProblemDetails;
use Paymos\ConcreteCms\WebhookController;
use Paymos\ConcreteCms\WebhookHandler;
use Paymos\ConcreteCms\WebhookVerifier;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $name): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name}\n";
    }
}

function assertThrows(callable $fn, string $expectedSubstr, string $name): void
{
    global $passed, $failed;
    try {
        $fn();
        $failed++;
        echo "FAIL: {$name} (did not throw)\n";
    } catch (Throwable $e) {
        if ($expectedSubstr === '' || str_contains($e->getMessage(), $expectedSubstr)) {
            $passed++;
            echo "PASS: {$name}\n";
        } else {
            $failed++;
            echo "FAIL: {$name} (got: {$e->getMessage()})\n";
        }
    }
}

/**
 * @param array<string, mixed> $result
 * @param array<string, string> $extraHeaders
 */
function assertProblemArray(
    array $result,
    int $status,
    string $title,
    string $code,
    string $name,
    ?string $expectedDetail = null,
    array $extraHeaders = []
): void {
    $headers = is_array($result['headers'] ?? null) ? $result['headers'] : [];
    $body = is_array($result['body'] ?? null) ? $result['body'] : [];
    $extraOk = true;
    foreach ($extraHeaders as $k => $v) {
        if (($headers[$k] ?? null) !== $v) {
            $extraOk = false;
        }
    }
    $ok = ($result['status'] ?? null) === $status
        && ($headers['Content-Type'] ?? null) === 'application/problem+json; charset=utf-8'
        && ($headers['X-Content-Type-Options'] ?? null) === 'nosniff'
        && ($headers['Cache-Control'] ?? null) === 'no-store'
        && $extraOk
        && !array_key_exists('error', $body)
        && array_keys($body) === ['type', 'title', 'status', 'detail', 'code']
        && ($body['type'] ?? null) === 'https://paymos.io/docs/errors/codes#' . $code
        && ($body['title'] ?? null) === $title
        && ($body['status'] ?? null) === $status
        && is_string($body['detail'] ?? null)
        && $body['detail'] !== ''
        && ($expectedDetail === null || $body['detail'] === $expectedDetail)
        && ($body['code'] ?? null) === $code;
    assertTrue($ok, $name);
}

/**
 * @param array<string, string> $extraHeaders
 */
function assertProblemJsonResponse(
    object $resp,
    int $status,
    string $title,
    string $code,
    string $name,
    ?string $expectedDetail = null,
    array $extraHeaders = []
): void {
    if (!$resp instanceof JsonResponse) {
        assertTrue(false, $name . ' (not JsonResponse)');
        return;
    }
    $raw = $resp->getContent();
    $decoded = json_decode($raw, true);
    $body = is_array($decoded) ? $decoded : [];
    $extraOk = true;
    foreach ($extraHeaders as $k => $v) {
        if ($resp->headers->get($k) !== $v) {
            $extraOk = false;
        }
    }
    $expectedType = 'https://paymos.io/docs/errors/codes#' . $code;
    $ok = $resp->getStatusCode() === $status
        && $resp->headers->get('Content-Type') === 'application/problem+json; charset=utf-8'
        && $resp->headers->get('X-Content-Type-Options') === 'nosniff'
        && $resp->headers->get('Cache-Control') === 'no-store'
        && $extraOk
        && str_contains($raw, '"type":"' . $expectedType . '"')
        && !array_key_exists('error', $body)
        && array_keys($body) === ['type', 'title', 'status', 'detail', 'code']
        && ($body['type'] ?? null) === $expectedType
        && ($body['title'] ?? null) === $title
        && ($body['status'] ?? null) === $status
        && is_string($body['detail'] ?? null)
        && $body['detail'] !== ''
        && ($expectedDetail === null || $body['detail'] === $expectedDetail)
        && ($body['code'] ?? null) === $code;
    assertTrue($ok, $name);
}

// ---------------------------------------------------------------------------
// Test Doubles for Concrete CMS 9 Container Services
// ---------------------------------------------------------------------------

/**
 * Models real Concrete CMS 9 Concrete\Core\Config\Repository\Repository semantics:
 * - save() writes to both in-memory $items and persistent $persisted storage.
 * - clear() ONLY clears in-memory $items and NEVER mutates $persisted.
 */
final class FakeConfig
{
    /** @var array<string, mixed> */
    public array $persisted;

    /** @var array<string, mixed> */
    public array $items;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values = [])
    {
        $this->persisted = $values;
        $this->items = $values;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        if (array_key_exists($key, $this->items)) {
            return $this->items[$key];
        }
        if (array_key_exists($key, $this->persisted)) {
            return $this->persisted[$key];
        }
        return $default;
    }

    /**
     * @param mixed $value
     */
    public function save(string $key, $value): void
    {
        $this->persisted[$key] = $value;
        $this->items[$key] = $value;
    }

    public function clear(string $key): void
    {
        unset($this->items[$key]);
        $prefix = $key . '.';
        foreach (array_keys($this->items) as $existing) {
            if (str_starts_with($existing, $prefix)) {
                unset($this->items[$existing]);
            }
        }
    }

    public function reload(): self
    {
        return new self($this->persisted);
    }
}

final class FakeRouter
{
    /** @var list<array{method:string, path:string, handler:string}> */
    public array $routes = [];

    public function all(string $path, string $handler): void
    {
        $this->routes[] = ['method' => 'ALL', 'path' => $path, 'handler' => $handler];
    }
}

/**
 * Enforces Symfony 5/6 EventDispatcherInterface::dispatch(object $event, ?string $eventName = null)
 * so passing ($eventName, $event) in the wrong order immediately throws TypeError.
 */
final class FakeEventDispatcher implements EventDispatcherInterface
{
    /** @var list<array{name:string, event:GenericEvent}> */
    public array $dispatched = [];

    public function dispatch(object $event, ?string $eventName = null): object
    {
        assert($event instanceof GenericEvent);
        $this->dispatched[] = ['name' => (string) $eventName, 'event' => $event];
        return $event;
    }
}

final class FakeLogger
{
    /** @var list<string> */
    public array $entries = [];

    public function warning(string $msg): void
    {
        $this->entries[] = 'WARN: ' . $msg;
    }

    public function error(string $msg): void
    {
        $this->entries[] = 'ERROR: ' . $msg;
    }
}

final class FakeUrlManager
{
    public string $baseUrl;

    public function __construct(string $baseUrl = 'https://cms.example.com')
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @param list<string> $paths
     */
    public function resolve(array $paths): string
    {
        return $this->baseUrl . ($paths[0] ?? '/');
    }
}

final class FakeApp
{
    /** @var array<string, mixed> */
    private array $services;

    /**
     * @param array<string, mixed> $services
     */
    public function __construct(array $services = [])
    {
        $this->services = $services;
    }

    public function bound(string $id): bool
    {
        return array_key_exists($id, $this->services);
    }

    /**
     * @return mixed
     */
    public function make(string $id)
    {
        if ($id === 'helper/validation/error') {
            return new ErrorList();
        }
        return $this->services[$id] ?? null;
    }
}

final class FakeViewHelper
{
    public function action(string $name): string
    {
        return '/dashboard/system/paymos/settings/' . $name;
    }
}

final class TestableCheckoutController extends CheckoutController
{
    /** @var callable */
    private $transport;

    public function __construct(FakeApp $app, Request $request, callable $transport)
    {
        parent::__construct($app, $request);
        $this->transport = $transport;
    }

    protected function buildClient(string $apiKey, string $apiSecret, string $projectId, int $timeoutSeconds): PaymosClient
    {
        return new PaymosClient($apiKey, $apiSecret, $projectId, $timeoutSeconds, $this->transport);
    }
}

// ---------------------------------------------------------------------------
// 1. Single canonical base URL (Sandbox pk_test_ & Production pk_live_)
// ---------------------------------------------------------------------------
$client = new PaymosClient('pk_test_123', 'sk_test_123', 'prj_1');
assertTrue($client->getBaseUrl() === 'https://api.paymos.io', 'uses single canonical https://api.paymos.io host');

// ---------------------------------------------------------------------------
// 2. Canonical Paymos SDK conformance vectors (plugins/sdk-conformance/contract.json)
// ---------------------------------------------------------------------------
assertTrue(
    PaymosClient::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices',
        '',
        '{"amount":"10.00"}'
    ) === 'HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=',
    'matches canonical post_signing vector'
);
assertTrue(
    PaymosClient::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices/inv_74BPZFhr9qy9Uz2fbRkdJX/cancel',
        '',
        ''
    ) === 'HMAC-SHA256 pk_test_key:3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=',
    'matches canonical post_empty_body_signing vector'
);
$canonicalQuery = PaymosClient::buildQuery([
    'status' => ['paid_over', 'paid'],
    'project_id' => 'prj/a',
    'limit' => 50,
]);
assertTrue(
    $canonicalQuery === '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
    'buildQuery sorts keys and repeated values with RFC 3986 encoding'
);
assertTrue(
    PaymosClient::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'GET',
        '/v1/invoices',
        $canonicalQuery,
        ''
    ) === 'HMAC-SHA256 pk_test_key:O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=',
    'matches canonical get_query_signing vector'
);

// ---------------------------------------------------------------------------
// 3. Invoice creation wire contract, User-Agent, fiat network omission, XAUT
// ---------------------------------------------------------------------------
$captured = [];
$mockClient = new PaymosClient('pk_live_abc', 'sk_live_abc', 'prj_conc_1', 20, function (string $m, string $u, array $h, ?string $b) use (&$captured): array {
    $captured = compact('m', 'u', 'h', 'b');
    return [
        'status' => 201,
        'body' => (string) json_encode([
            'invoice_id' => 'inv_123',
            'payment_url' => 'https://pay.paymos.io/i/inv_123',
            'status' => 'awaiting_client',
        ]),
    ];
});
$inv = $mockClient->createInvoice([
    'amount' => '49.50',
    'currency' => 'usd',
    'network' => 'TRC20', // Must be omitted automatically for fiat USD
    'external_order_id' => 'CONC-100',
    'client_id' => 'buyer-1',
    'customer_fee_percent' => 50,
    'products' => [['title' => 'Concrete Pro', 'quantity' => 1, 'unit_amount' => '49.50']],
]);
assertTrue($inv['invoice_id'] === 'inv_123', 'createInvoice returns parsed invoice_id');
assertTrue($captured['m'] === 'POST' && $captured['u'] === 'https://api.paymos.io/v1/invoices', 'createInvoice calls POST /v1/invoices');
$hasAuth = false;
$hasTs = false;
$hasUa = false;
foreach ($captured['h'] as $hdrLine) {
    if (str_starts_with($hdrLine, 'Authorization: HMAC-SHA256 pk_live_abc:')) {
        $hasAuth = true;
    }
    if (str_starts_with($hdrLine, 'X-Request-Timestamp: ')) {
        $hasTs = true;
    }
    if ($hdrLine === 'User-Agent: paymos-concretecms/1.0.2') {
        $hasUa = true;
    }
}
assertTrue($hasAuth, 'createInvoice sends canonical HMAC-SHA256 Authorization header');
assertTrue($hasTs, 'createInvoice sends X-Request-Timestamp header');
assertTrue($hasUa, 'createInvoice sends User-Agent paymos-concretecms/1.0.2');

$sentJson = json_decode((string) $captured['b'], true);
assertTrue(
    $sentJson['project_id'] === 'prj_conc_1'
    && $sentJson['amount'] === '49.50'
    && $sentJson['currency'] === 'USD'
    && $sentJson['external_order_id'] === 'CONC-100'
    && $sentJson['customer_fee_percent'] === 50
    && !array_key_exists('network', $sentJson),
    'createInvoice sends canonical snake_case payload and omits network for fiat invoices'
);

$mockClient->createInvoice([
    'amount' => '100.00',
    'currency' => 'USDT',
    'network' => 'TRC20',
    'external_order_id' => 'CONC-101',
]);
$cryptoSent = json_decode((string) $captured['b'], true);
assertTrue(
    $cryptoSent['currency'] === 'USDT' && ($cryptoSent['network'] ?? null) === 'TRC20',
    'createInvoice preserves validated network for supported crypto currency'
);

$mockClient->createInvoice([
    'amount' => '0.25',
    'currency' => 'XAUT',
    'network' => 'ERC20',
    'external_order_id' => 'CONC-102',
]);
$xautSent = json_decode((string) $captured['b'], true);
assertTrue(
    $xautSent['currency'] === 'XAUT' && ($xautSent['network'] ?? null) === 'ERC20',
    'createInvoice accepts gold-backed XAUT with valid deposit network'
);

$gotInv = $mockClient->getInvoice('inv_123');
assertTrue($gotInv['invoice_id'] === 'inv_123' && $captured['m'] === 'GET' && $captured['b'] === null, 'getInvoice sends bodyless GET /v1/invoices/{id}');

// ---------------------------------------------------------------------------
// 4. Allowlists, amount bounds, expanded SSRF guards, header injection, errors
// ---------------------------------------------------------------------------
assertTrue(count(PaymosClient::SUPPORTED_CRYPTO_CURRENCIES) === 5, 'allowlist defines exactly 5 crypto assets');
assertTrue(count(PaymosClient::SUPPORTED_FIAT_CURRENCIES) === 45, 'allowlist defines exactly 45 fiat currencies');
assertTrue(count(PaymosClient::SUPPORTED_NETWORKS) === 13, 'allowlist defines 13 deposit networks');
assertTrue(
    count(PaymosClient::SUPPORTED_WITHDRAWAL_NETWORKS) === 11
    && !in_array('NEAR', PaymosClient::SUPPORTED_WITHDRAWAL_NETWORKS, true)
    && !in_array('SUI', PaymosClient::SUPPORTED_WITHDRAWAL_NETWORKS, true),
    'withdrawal networks exclude deposit-only NEAR and SUI (11 withdrawal networks)'
);
assertTrue(PaymosClient::isSupportedCurrency('USD') && PaymosClient::isSupportedCurrency('EUR') && PaymosClient::isSupportedCurrency('TWD'), 'accepts canonical fiat currencies');
assertTrue(PaymosClient::isSupportedCurrency('USDT') && PaymosClient::isSupportedCurrency('USD1') && PaymosClient::isSupportedCurrency('XAUT'), 'accepts canonical crypto assets');
assertTrue(!PaymosClient::isSupportedCurrency('ZZZ') && !PaymosClient::isSupportedCurrency('BTC') && !PaymosClient::isSupportedCurrency('ETH'), 'rejects unsupported currencies');

assertTrue(PaymosClient::isValidAmount('0.000000000000000001'), 'accepts 18 fractional digits');
assertTrue(PaymosClient::isValidAmount('99999999999999999999.999999999999999999'), 'accepts 20 integer and 18 fractional digits');
assertTrue(!PaymosClient::isValidAmount('0') && !PaymosClient::isValidAmount('0.00'), 'rejects zero amount');
assertTrue(!PaymosClient::isValidAmount('-5.00'), 'rejects negative amount');
assertTrue(!PaymosClient::isValidAmount('100000000000000000000'), 'rejects 21 integer digits');
assertTrue(!PaymosClient::isValidAmount('1.0000000000000000001'), 'rejects 19 fractional digits');
assertTrue(!PaymosClient::isValidAmount('1e5'), 'rejects scientific notation');

assertThrows(fn () => (new PaymosClient('', 'sk', 'prj_1'))->createInvoice(['amount' => '10', 'external_order_id' => 'o1']), 'must be configured', 'rejects empty apiKey');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '-5', 'external_order_id' => 'o1']), 'positive decimal', 'rejects negative amount');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'currency' => 'BTC', 'external_order_id' => 'o1']), 'Unsupported currency', 'rejects BTC');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'currency' => 'USDT', 'network' => 'DOGE', 'external_order_id' => 'o1']), 'Unsupported Paymos network', 'rejects DOGE network');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'external_order_id' => '']), 'external_order_id', 'rejects missing external_order_id');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'external_order_id' => 'o1', 'customer_fee_percent' => 101]), 'customer_fee_percent', 'rejects fee percent > 100');
assertThrows(fn () => $mockClient->getInvoice('../etc/passwd'), 'Invalid invoice ID', 'rejects path traversal invoice ID');

if (function_exists('mb_strlen')) {
    $res128 = $mockClient->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => str_repeat('é', 128)]);
    assertTrue($res128['invoice_id'] === 'inv_123', 'createInvoice accepts 128-char multibyte UTF-8 external_order_id');
    assertThrows(
        fn () => $mockClient->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => str_repeat('é', 129)]),
        'external_order_id',
        'createInvoice rejects 129-char multibyte UTF-8 external_order_id'
    );
}

// Header injection CR/LF/NUL rejection BEFORE trim
foreach (["pk_live_abc\r\nX-Injected: 1", "\npk_live_abc", "pk_live_abc\r", "pk_live_abc\0", "\0pk_live_abc"] as $badKey) {
    assertThrows(fn () => new PaymosClient($badKey, 'sk_test_123', 'prj_1'), 'control characters', 'PaymosClient::__construct rejects CR/LF/NUL apiKey');
    assertThrows(fn () => PaymosClient::authorizationHeader($badKey, 'sk_test_123', '1700000000', 'POST', '/v1/invoices', '', '{}'), 'control characters', 'PaymosClient::authorizationHeader rejects CR/LF/NUL apiKey');
}

// HTTPS-only payment_url checks
assertTrue(PaymosClient::isValidHttpsUrl('https://pay.paymos.io/i/inv_123'), 'accepts valid HTTPS payment_url');
foreach ([
    'http://pay.paymos.io/i/inv_123',
    'javascript:alert(1)',
    '/i/inv_123',
    '//evil.example/i/inv_123',
    'https://user:pass@pay.paymos.io/i/inv_123',
    "https://pay.paymos.io/i/inv_1\r\n",
    "\0https://pay.paymos.io/i/inv_1",
    ' https://pay.paymos.io/i/inv_1',
    "https://pay.paymos.io/i/inv_1\t",
] as $badUrl) {
    assertTrue(!PaymosClient::isValidHttpsUrl($badUrl), 'isValidHttpsUrl rejects unsafe URL');
}

// Expanded SSRF, path prefix, and trailing-dot base_url checks (Audit #11)
assertTrue(PaymosClient::validateBaseUrl('https://api.paymos.io/') === 'https://api.paymos.io', 'validateBaseUrl accepts canonical HTTPS domain');
$ssrfCases = [
    ['http://api.paymos.io', 'https://', 'cleartext http://'],
    ['https://127.0.0.1', 'IP address', 'loopback IPv4'],
    ['https://169.254.169.254', 'IP address', 'cloud metadata IP'],
    ['https://10.0.0.1', 'IP address', 'RFC1918 private IP'],
    ['https://[::1]', 'IP address', 'IPv6 loopback'],
    ['https://[::ffff:127.0.0.1]', 'IP address', 'IPv4-mapped IPv6 loopback'],
    ['https://[fc00::1]', 'IP address', 'IPv6 ULA fc00::1'],
    ['https://[fe80::1]', 'IP address', 'IPv6 link-local fe80::1'],
    ['https://2130706433', 'public domain', 'decimal integer IP 2130706433'],
    ['https://0177.0.0.1', 'public domain', 'octal IP 0177.0.0.1'],
    ['https://0x7f.0.0.1', 'public domain', 'hex IP 0x7f.0.0.1'],
    ['https://localhost', 'public domain', 'localhost'],
    ['https://localhost.', 'trailing dot', 'localhost. trailing dot'],
    ['https://foo.local.', 'trailing dot', 'foo.local. trailing dot'],
    ['https://127.0.0.1.', 'trailing dot', '127.0.0.1. trailing dot'],
    ['https://api.paymos.io.', 'trailing dot', 'api.paymos.io. trailing dot'],
    ['https://metadata.google.internal', 'local or internal', '.internal metadata host'],
    ['https://printer.local', 'local or internal', '.local host'],
    ['https://user:pass@api.paymos.io', 'https://', 'embedded credentials user:pass@'],
    ['https://api.paymos.io/subpath', 'path prefix', 'non-empty subpath prefix'],
    ['https://api.paymos.io?x=1', 'query string', 'query string'],
    ["https://api.paymos.io\r\n", 'control characters', 'CR/LF control characters'],
];
foreach ($ssrfCases as [$badBaseUrl, $expectedErr, $label]) {
    assertThrows(
        fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, $badBaseUrl),
        $expectedErr,
        "base_url rejects {$label}"
    );
}

$errClient = new PaymosClient('pk_live_abc', 'sk_live_abc', 'prj_conc_1', 15, fn () => ['status' => 400, 'body' => '{"detail":"Amount below minimum"}']);
assertThrows(fn () => $errClient->createInvoice(['amount' => '10', 'currency' => 'USD', 'external_order_id' => 'o2']), 'HTTP 400: Amount below minimum', 'propagates HTTP ProblemDetails detail');

// ---------------------------------------------------------------------------
// 5. Canonical WebhookVerifier tests (dual-v1 + all 16 TON contract vectors + hardening)
// ---------------------------------------------------------------------------
$vecBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
$vecHdr = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
assertTrue(WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000000), 'matches canonical dual-v1 webhook vector');
assertTrue(!WebhookVerifier::verify($vecBody . ' ', $vecHdr, 'whsec_test_secret', 300, 1700000000), 'rejects tampered webhook body');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000400), 'rejects expired webhook timestamp');
assertTrue(!WebhookVerifier::verify($vecBody, 'malformed', 'whsec_test_secret', 300, 1700000000), 'rejects malformed signature header');
assertTrue(!WebhookVerifier::verify($vecBody, 't=1700000000,t=1700000000,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b', 'whsec_test_secret', 300, 1700000000), 'rejects duplicate t= header');
assertTrue(!WebhookVerifier::verify($vecBody, 't=1700000000,t=abc,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b', 'whsec_test_secret', 300, 1700000000), 'rejects mixed malformed duplicate t= header');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', -1, 1700000000), 'rejects negative tolerance');
assertTrue(WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 0, 1700000000), 'accepts exact timestamp with tolerance=0');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 0, 1700000001), 'rejects stale timestamp with tolerance=0');

$evt = WebhookVerifier::constructEvent($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000000);
assertTrue($evt['event_type'] === 'invoice.paid' && $evt['event_id'] === 'evt_123', 'constructEvent decodes canonical event');

$notJsonBody = 'not-json';
$notJsonSig = 't=1700000000,v1=' . hash_hmac('sha256', '1700000000.' . $notJsonBody, 'whsec_test_secret');
assertThrows(fn () => WebhookVerifier::constructEvent($notJsonBody, $notJsonSig, 'whsec_test_secret', 300, 1700000000), 'Invalid Paymos webhook JSON', 'constructEvent rejects invalid JSON body');

// All 16 TON webhook conformance vectors from plugins/sdk-conformance/contract.json
$tonVectors = [
    ['invoice_raw', 't=1700000000,v1=a4fa25190387f446a419bb30ab7e77845a420ca711044b55c4e2cc9cb0face4c', '{"event_id":"evt_invoice_raw","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","contract_address":"0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe","expected":"10.50"}}}'],
    ['withdrawal_raw', 't=1700000000,v1=d2ddcc287aa77e0270f4a75af04e9f4008306ad8bb6f57803e6dc706875eac26', '{"event_id":"evt_withdrawal_raw","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_1","status":"completed","is_test":false,"network":"TON","currency":"USDT","amount":"10.50","destination_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e"}}'],
    ['refund_raw', 't=1700000000,v1=624a1fe24a1af4dbc4937b739dd56e858f38f9077b1424ada3ddcef8e77bf649', '{"event_id":"evt_refund_raw","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_2","invoice_id":"inv_1","mode":"overpayment","external_order_id":"refund-order-1","status":"completed","is_final":true,"is_test":false,"amount":"10.50","currency":"USDT","network":"TON","destination_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","first_sender":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","created_at":1700000000,"completed_at":1700000000}}'],
    ['channel_deposit_raw', 't=1700000000,v1=65304a7b178cf3585bd4dbf8896e7819539aa23a66b566f12142cc0f601e304b', '{"event_id":"evt_channel_deposit_raw","event_type":"payment_channel.deposit.confirmed","version":1,"occurred_at":1700000000,"data":{"id":"pcd_1","status":"confirmed","is_test":false,"network":"TON","currency":"USDT","gross":"10.50","contract_address":"0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe","source_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","destination_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e"}}'],
    ['invoice_friendly', 't=1700000000,v1=443f23a357da0190dbe80a62a3543cbe31d901d94a56fbb02164b9670755b4e3', '{"event_id":"evt_invoice_friendly","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","contract_address":"EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs","expected":"10.50"}}}'],
    ['withdrawal_friendly', 't=1700000000,v1=db8ec30417aa24b9f9a1fef4029d6ee9783b9c4d51fa910552f3f69f3e85f76e', '{"event_id":"evt_withdrawal_friendly","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_1","status":"completed","is_test":false,"network":"TON","currency":"USDT","amount":"10.50","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA"}}'],
    ['refund_friendly', 't=1700000000,v1=12091805f2b1ef4272463081317ebe8397d0f435f7cc614b28f621dd76af3a1b', '{"event_id":"evt_refund_friendly","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_2","invoice_id":"inv_1","mode":"overpayment","external_order_id":"refund-order-1","status":"completed","is_final":true,"is_test":false,"amount":"10.50","currency":"USDT","network":"TON","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","first_sender":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","created_at":1700000000,"completed_at":1700000000,"type":"refund","project_id":"prj_1"}}'],
    ['channel_deposit_friendly', 't=1700000000,v1=71d49447016c1f340b666a1b9098d8389347898e1bbf0eb43dda2b72ae0908c3', '{"event_id":"evt_channel_deposit_friendly","event_type":"payment_channel.deposit.confirmed","version":1,"occurred_at":1700000000,"data":{"id":"pcd_1","status":"confirmed","is_test":false,"network":"TON","currency":"USDT","gross":"10.50","contract_address":"EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs","source_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA"}}'],
    ['invoice_v1', 't=1700000000,v1=5c3feef93b8332f1d0bb4b66f5bfca34e9d45d6a798ecf195877c3eeefe71196', '{"event_id":"evt_invoice_v1","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","contract_address":"0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe","expected":"10.50"}}}'],
    ['withdrawal_v1', 't=1700000000,v1=fdbbc099095180b35f8939c8021bf73158cb3d2c99cf478b89ce7fd860447c63', '{"event_id":"evt_withdrawal_v1","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_1","status":"completed","is_test":false,"network":"TON","currency":"USDT","amount":"10.50","destination_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e"}}'],
    ['refund_v1', 't=1700000000,v1=64ea37ea6428a281e13bc1edb5965f9b826f7fdbce04e859548cbf0f5989dbba', '{"event_id":"evt_refund_v1","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_2","invoice_id":"inv_1","type":"refund","status":"completed","is_test":false,"network":"TON","currency":"USDT","amount":"10.50","destination_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","first_sender":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e"}}'],
    ['channel_deposit_v1', 't=1700000000,v1=26171784044cbce51177d844f98bd4dff1ccb33f7ea9be273ee5a266eb396557', '{"event_id":"evt_channel_deposit_v1","event_type":"payment_channel.deposit.confirmed","version":1,"occurred_at":1700000000,"data":{"id":"pcd_1","status":"confirmed","is_test":false,"network":"TON","currency":"USDT","gross":"10.50","contract_address":"0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe","source_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","destination_address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e"}}'],
    ['invoice_v2', 't=1700000000,v1=b8aab224da702b154a069dd39a1c0ffa2bc3b5670436f577fe46e7a7d57e7bea', '{"event_id":"evt_invoice_v2","event_type":"invoice.paid","version":2,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","contract_address":"EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs","expected":"10.50"}}}'],
    ['withdrawal_v2', 't=1700000000,v1=188597aa50246e9c4906d31728643cc9c539c1e4bdec083cd0a312a305882fc5', '{"event_id":"evt_withdrawal_v2","event_type":"withdrawal.completed","version":2,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_1","status":"completed","is_test":false,"network":"TON","currency":"USDT","amount":"10.50","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA"}}'],
    ['refund_v2', 't=1700000000,v1=7a9ebb281ce92c8e2e3860f5111ba39400ca62b7ca1433d83d541381c1508276', '{"event_id":"evt_refund_v2","event_type":"withdrawal.completed","version":2,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_2","invoice_id":"inv_1","type":"refund","status":"completed","is_test":false,"network":"TON","currency":"USDT","amount":"10.50","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","first_sender":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA"}}'],
    ['channel_deposit_v2', 't=1700000000,v1=97136e2e98719857858cae4a2db9cdc3a4592b8fd45d0b064f81192ecc1d732f', '{"event_id":"evt_channel_deposit_v2","event_type":"payment_channel.deposit.confirmed","version":2,"occurred_at":1700000000,"data":{"id":"pcd_1","status":"confirmed","is_test":false,"network":"TON","currency":"USDT","gross":"10.50","contract_address":"EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs","source_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA"}}'],
];
foreach ($tonVectors as [$vecName, $tonHdr, $tonBody]) {
    $decodedTon = WebhookVerifier::constructEvent($tonBody, $tonHdr, 'whsec_sdk_fixture', 300, 1700000000);
    assertTrue(($decodedTon['event_id'] ?? '') === 'evt_' . $vecName, "verifies contract.json TON vector {$vecName}");
}

// ---------------------------------------------------------------------------
// 6. CheckoutSigner unit tests (domain separation, tamper, UTF-8, CR/LF)
// ---------------------------------------------------------------------------
$fields = [
    'amount' => '49.00',
    'currency' => 'USD',
    'order_id' => 'CONC-1042',
    'network' => '',
    'description' => 'Pro License',
];
assertTrue(str_starts_with(CheckoutSigner::canonicalPayload($fields), 'paymos-concretecms-checkout-v1|'), 'CheckoutSigner uses paymos-concretecms-checkout-v1| domain prefix');
$sig = CheckoutSigner::sign($fields, 'sk_test_secret_value');
assertTrue(preg_match('/\A[a-f0-9]{64}\z/', $sig) === 1, 'CheckoutSigner produces 64-char hex HMAC-SHA256');
assertTrue(CheckoutSigner::verify($fields, $sig, 'sk_test_secret_value'), 'CheckoutSigner verifies untampered fields');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['amount' => '0.01']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered amount');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['currency' => 'JPY']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered currency');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['order_id' => 'CONC-9999']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered order_id');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['network' => 'TRC20']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered network');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['description' => 'Free']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered description');
assertTrue(!CheckoutSigner::verify($fields, '', 'sk_test_secret_value'), 'CheckoutSigner rejects empty signature');
assertTrue(!CheckoutSigner::verify($fields, $sig, ''), 'CheckoutSigner fails closed on empty secret');
assertThrows(fn () => CheckoutSigner::sign($fields, ''), 'api_secret', 'CheckoutSigner::sign rejects empty secret');

$sigPipeA = CheckoutSigner::sign(['amount' => '10.00', 'currency' => 'USD', 'order_id' => 'a|b', 'network' => '', 'description' => 'c'], 'sk_test_secret_value');
$sigPipeB = CheckoutSigner::sign(['amount' => '10.00', 'currency' => 'USD', 'order_id' => 'a', 'network' => '', 'description' => 'b|c'], 'sk_test_secret_value');
assertTrue($sigPipeA !== $sigPipeB, 'CheckoutSigner prevents field-delimiter collision');

$badUtf8 = "\xC3\x28";
assertThrows(fn () => CheckoutSigner::prepareFields(['amount' => '10.00', 'currency' => 'USD', 'order_id' => 'o1', 'network' => '', 'description' => str_repeat('a', 210) . $badUtf8]), 'invalid UTF-8', 'CheckoutSigner::prepareFields rejects malformed UTF-8 past truncation boundary BEFORE truncating');
assertThrows(fn () => CheckoutSigner::sign(array_merge($fields, ['description' => $badUtf8]), 'sk_test_secret_value'), 'invalid UTF-8', 'CheckoutSigner::sign rejects malformed UTF-8');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['order_id' => $badUtf8]), $sig, 'sk_test_secret_value'), 'CheckoutSigner::verify fails closed on invalid UTF-8');

$preparedNl = CheckoutSigner::prepareFields([
    'amount' => " 35.00\r\n",
    'currency' => 'usd',
    'order_id' => "ORD-NL\n01",
    'network' => 'TRC20',
    'description' => "Pro Plan\r\nMonthly\nBilling\rRenewal",
]);
assertTrue(
    $preparedNl['amount'] === '35.00'
    && $preparedNl['currency'] === 'USD'
    && $preparedNl['network'] === ''
    && $preparedNl['order_id'] === 'ORD-NL 01'
    && $preparedNl['description'] === 'Pro Plan Monthly Billing Renewal',
    'CheckoutSigner::prepareFields normalizes CR/LF line breaks and clears fiat network'
);

// ---------------------------------------------------------------------------
// 7. CheckoutHandler E2E tests (Audit #5 Allow: POST, Audit #12 CSRF & payment_url guards)
// ---------------------------------------------------------------------------
$checkoutSecret = 'sk_test_conc_secret';
$makeCheckoutHandler = function (callable $transport, ?string $secretOverride = null, bool $csrfOk = true) use ($checkoutSecret): CheckoutHandler {
    $sec = $secretOverride ?? $checkoutSecret;
    return new CheckoutHandler(
        fn (): PaymosClient => new PaymosClient('pk_test_conc', $sec, 'prj_conc', 15, $transport),
        $sec,
        fn (string $action, string $tok): bool => $csrfOk && $action === 'paymos_checkout' && $tok === 'valid-csrf'
    );
};

// Non-POST -> 405 ProblemDetails + Allow: POST + nosniff (Audit #5)
$apiCalls = 0;
$h405 = $makeCheckoutHandler(function () use (&$apiCalls): array {
    $apiCalls++;
    return ['status' => 201, 'body' => '{}'];
});
$r405 = $h405->handle('GET', []);
assertProblemArray(
    $r405,
    405,
    'Method Not Allowed',
    'method_not_allowed',
    'CheckoutHandler rejects GET with 405 RFC 9457 ProblemDetails, Allow: POST, and nosniff',
    'Method not allowed.',
    ['Allow' => 'POST']
);
assertTrue($apiCalls === 0, 'CheckoutHandler does not invoke API on 405 GET');

// Empty / whitespace CSRF rejected BEFORE invoking CSRF validator (Audit #12)
$csrfValidatorCalls = 0;
$hEmptyCsrf = new CheckoutHandler(
    fn (): PaymosClient => new PaymosClient('pk_test_conc', $checkoutSecret, 'prj_conc', 15, fn () => ['status' => 201, 'body' => '{}']),
    $checkoutSecret,
    function (string $action, string $tok) use (&$csrfValidatorCalls): bool {
        $csrfValidatorCalls++;
        return true;
    }
);
$rEmptyTok1 = $hEmptyCsrf->handle('POST', ['ccm_token' => '']);
$rEmptyTok2 = $hEmptyCsrf->handle('POST', ['ccm_token' => '   ']);
assertProblemArray($rEmptyTok1, 403, 'Forbidden', 'invalid_csrf_token', 'CheckoutHandler rejects empty ccm_token with 403 ProblemDetails', 'Invalid security token.');
assertProblemArray($rEmptyTok2, 403, 'Forbidden', 'invalid_csrf_token', 'CheckoutHandler rejects whitespace ccm_token with 403 ProblemDetails', 'Invalid security token.');
assertTrue($csrfValidatorCalls === 0, 'CheckoutHandler rejects empty/whitespace ccm_token BEFORE invoking CSRF validator');

// Invalid CSRF -> 403 ProblemDetails
$rCsrf = $makeCheckoutHandler(fn () => ['status' => 201, 'body' => '{}'], null, false)->handle('POST', ['ccm_token' => 'bad']);
assertProblemArray($rCsrf, 403, 'Forbidden', 'invalid_csrf_token', 'CheckoutHandler rejects invalid CSRF with 403 ProblemDetails', 'Invalid security token.');

// Valid signed fiat checkout -> 303 redirect
$capturedBody = null;
$okCalls = 0;
$fiatFields = CheckoutSigner::prepareFields([
    'amount' => '49.00',
    'currency' => 'USD',
    'order_id' => 'CONC-49',
    'network' => 'TRC20',
    'description' => 'Concrete Theme',
]);
$fiatSig = CheckoutSigner::sign($fiatFields, $checkoutSecret);
$hOk = $makeCheckoutHandler(function (string $m, string $u, array $h, ?string $b) use (&$okCalls, &$capturedBody): array {
    $okCalls++;
    $capturedBody = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_ok","payment_url":"https://pay.paymos.io/i/inv_ok"}'];
});
$rOk = $hOk->handle('POST', [
    'ccm_token' => 'valid-csrf',
    'amount' => $fiatFields['amount'],
    'currency' => $fiatFields['currency'],
    'order_id' => $fiatFields['order_id'],
    'description' => $fiatFields['description'],
    'paymos_sig' => $fiatSig,
]);
assertTrue(
    $okCalls === 1
    && $rOk['type'] === 'redirect'
    && $rOk['status'] === 303
    && $rOk['location'] === 'https://pay.paymos.io/i/inv_ok'
    && $rOk['headers']['X-Content-Type-Options'] === 'nosniff'
    && $capturedBody['external_order_id'] === 'CONC-49'
    && !array_key_exists('network', $capturedBody),
    'CheckoutHandler verifies signed fiat POST and redirects 303 to HTTPS payment_url'
);

// Tampered / missing / array / invalid UTF-8 / empty secret -> 403 BEFORE API call
$tamperCalls = 0;
$hTamper = $makeCheckoutHandler(function () use (&$tamperCalls): array {
    $tamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$basePost = [
    'ccm_token' => 'valid-csrf',
    'amount' => $fiatFields['amount'],
    'currency' => $fiatFields['currency'],
    'order_id' => $fiatFields['order_id'],
    'description' => $fiatFields['description'],
    'paymos_sig' => $fiatSig,
];
assertProblemArray($hTamper->handle('POST', array_merge($basePost, ['amount' => '0.01'])), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler blocks tampered amount with 403 ProblemDetails');
assertProblemArray($hTamper->handle('POST', array_merge($basePost, ['currency' => 'JPY'])), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler blocks tampered currency with 403 ProblemDetails');
assertProblemArray($hTamper->handle('POST', array_merge($basePost, ['order_id' => 'HIJACK'])), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler blocks tampered order_id with 403 ProblemDetails');
assertProblemArray($hTamper->handle('POST', array_merge($basePost, ['paymos_sig' => ''])), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler blocks missing paymos_sig with 403 ProblemDetails');
assertProblemArray($hTamper->handle('POST', array_merge($basePost, ['amount' => ['0.01']])), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler blocks array POST param with 403 ProblemDetails');
assertProblemArray($hTamper->handle('POST', array_merge($basePost, ['order_id' => $badUtf8])), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler blocks invalid UTF-8 POST param with 403 ProblemDetails');
assertTrue($tamperCalls === 0, 'CheckoutHandler never calls API on tampered/malformed signature requests');
assertProblemArray($makeCheckoutHandler(fn () => ['status' => 201, 'body' => '{}'], '')->handle('POST', $basePost), 403, 'Forbidden', 'invalid_signature', 'CheckoutHandler fails closed with 403 ProblemDetails when api_secret empty');

// Signed invalid amount / unsupported currency / unsupported network -> 400 ProblemDetails
$badAmountFields = ['amount' => '-5.00', 'currency' => 'USD', 'order_id' => 'BAD-AMT', 'network' => '', 'description' => ''];
$badAmountRes = $hTamper->handle('POST', array_merge($badAmountFields, [
    'ccm_token' => 'valid-csrf',
    'paymos_sig' => CheckoutSigner::sign($badAmountFields, $checkoutSecret),
]));
assertProblemArray($badAmountRes, 400, 'Bad Request', 'invalid_amount', 'CheckoutHandler returns 400 ProblemDetails for invalid_amount', 'Invalid payment amount.');

$badCurrFields = ['amount' => '10.00', 'currency' => 'BTC', 'order_id' => 'BAD-CUR', 'network' => '', 'description' => ''];
$badCurrRes = $hTamper->handle('POST', array_merge($badCurrFields, [
    'ccm_token' => 'valid-csrf',
    'paymos_sig' => CheckoutSigner::sign($badCurrFields, $checkoutSecret),
]));
assertProblemArray($badCurrRes, 400, 'Bad Request', 'unsupported_currency', 'CheckoutHandler returns 400 ProblemDetails for unsupported_currency', 'Unsupported currency.');

$badNetFields = ['amount' => '10.00', 'currency' => 'USDT', 'order_id' => 'BAD-NET', 'network' => 'DOGE', 'description' => ''];
$badNetRes = $hTamper->handle('POST', array_merge($badNetFields, [
    'ccm_token' => 'valid-csrf',
    'paymos_sig' => CheckoutSigner::sign($badNetFields, $checkoutSecret),
]));
assertProblemArray($badNetRes, 400, 'Bad Request', 'unsupported_network', 'CheckoutHandler returns 400 ProblemDetails for unsupported_network', 'Unsupported network.');

// Invalid & non-string payment_url from API -> 502 ProblemDetails (Audit #12)
$hBadUrl = $makeCheckoutHandler(fn () => ['status' => 201, 'body' => '{"invoice_id":"inv_h","payment_url":"http://pay.paymos.io/i/inv_h"}']);
assertProblemArray($hBadUrl->handle('POST', $basePost), 502, 'Bad Gateway', 'invalid_payment_url', 'CheckoutHandler rejects non-HTTPS payment_url with 502 ProblemDetails', 'Invalid payment URL received.');

$hArrUrl = $makeCheckoutHandler(fn () => ['status' => 201, 'body' => '{"invoice_id":"inv_a","payment_url":["https://pay.paymos.io/i/inv_a"]}']);
assertProblemArray($hArrUrl->handle('POST', $basePost), 502, 'Bad Gateway', 'invalid_payment_url', 'CheckoutHandler rejects array payment_url cleanly with 502 ProblemDetails');

$hIntUrl = $makeCheckoutHandler(fn () => ['status' => 201, 'body' => '{"invoice_id":"inv_i","payment_url":12345}']);
assertProblemArray($hIntUrl->handle('POST', $basePost), 502, 'Bad Gateway', 'invalid_payment_url', 'CheckoutHandler rejects non-string integer payment_url cleanly with 502 ProblemDetails');

// Caught exception with sensitive canary secrets & stack trace NEVER leaks over HTTP and redacts logs
$checkoutLogs = [];
$canaryExceptionMsg = "Upstream failure auth=HMAC-SHA256 pk_live_abc:rawSig123== secret=sk_live_secret_canary configured={$checkoutSecret} wh=whsec_canary_999\r\nStack trace: /var/www/app/secret.php:42";
$hLeak = new CheckoutHandler(
    fn (): PaymosClient => new PaymosClient('pk_test_conc', $checkoutSecret, 'prj_conc', 15, static function () use ($canaryExceptionMsg): array {
        throw new RuntimeException($canaryExceptionMsg);
    }),
    $checkoutSecret,
    fn (string $action, string $tok): bool => $action === 'paymos_checkout' && $tok === 'valid-csrf',
    function (string $level, string $msg) use (&$checkoutLogs): void {
        $checkoutLogs[] = [$level, $msg];
    }
);
$rLeak = $hLeak->handle('POST', $basePost);
assertProblemArray(
    $rLeak,
    400,
    'Bad Request',
    'invoice_creation_failed',
    'CheckoutHandler returns 400 ProblemDetails with static detail on caught exception',
    'Could not create Paymos invoice.'
);
$leakEncoded = (string) json_encode($rLeak['body'], JSON_UNESCAPED_SLASHES);
assertTrue(
    !str_contains($leakEncoded, 'sk_live_secret_canary')
    && !str_contains($leakEncoded, $checkoutSecret)
    && !str_contains($leakEncoded, 'whsec_canary_999')
    && !str_contains($leakEncoded, 'rawSig123')
    && !str_contains($leakEncoded, 'Stack trace')
    && !str_contains($leakEncoded, '/var/www/app/secret.php'),
    'CheckoutHandler HTTP error body NEVER leaks caught exception message, secrets, or internal paths'
);
assertTrue(
    count($checkoutLogs) === 1
    && $checkoutLogs[0][0] === 'error'
    && str_contains($checkoutLogs[0][1], '[REDACTED]')
    && !str_contains($checkoutLogs[0][1], 'sk_live_secret_canary')
    && !str_contains($checkoutLogs[0][1], $checkoutSecret)
    && !str_contains($checkoutLogs[0][1], 'whsec_canary_999')
    && !str_contains($checkoutLogs[0][1], 'rawSig123')
    && !str_contains($checkoutLogs[0][1], "\r")
    && !str_contains($checkoutLogs[0][1], "\n"),
    'CheckoutHandler logs sanitized and redacted error server-side without secrets or CR/LF injection'
);

// Direct unit check on ProblemDetails::redactForLog truncation & secret redaction
$longSecretMsg = str_repeat('A', 600) . ' sk_test_tail_secret';
$redactedLong = ProblemDetails::redactForLog($longSecretMsg, ['custom_secret_xyz']);
assertTrue(
    strlen($redactedLong) <= 503
    && str_ends_with($redactedLong, '...')
    && !str_contains($redactedLong, 'sk_test_tail_secret'),
    'ProblemDetails::redactForLog truncates oversized messages safely'
);

// String '0' order_id & description preserved cleanly
$zeroFields = ['amount' => '10.00', 'currency' => 'USD', 'order_id' => '0', 'network' => '', 'description' => '0'];
$zeroSig = CheckoutSigner::sign($zeroFields, $checkoutSecret);
$zeroCaptured = null;
$hZero = $makeCheckoutHandler(function (string $m, string $u, array $h, ?string $b) use (&$zeroCaptured): array {
    $zeroCaptured = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_0","payment_url":"https://pay.paymos.io/i/inv_0"}'];
});
$rZero = $hZero->handle('POST', array_merge($zeroFields, ['ccm_token' => 'valid-csrf', 'paymos_sig' => $zeroSig]));
assertTrue(
    $rZero['status'] === 303
    && $zeroCaptured['external_order_id'] === '0'
    && ($zeroCaptured['products'][0]['title'] ?? null) === '0',
    'CheckoutHandler preserves string "0" order_id and description'
);

// Orderless signed button auto-generates concrete-* order ID
$orderlessFields = ['amount' => '15.00', 'currency' => 'USDT', 'order_id' => '', 'network' => 'SOL', 'description' => ''];
$orderlessSig = CheckoutSigner::sign($orderlessFields, $checkoutSecret);
$orderlessCaptured = null;
$hOrderless = $makeCheckoutHandler(function (string $m, string $u, array $h, ?string $b) use (&$orderlessCaptured): array {
    $orderlessCaptured = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_sol","payment_url":"https://pay.paymos.io/i/inv_sol"}'];
});
$rOrderless = $hOrderless->handle('POST', array_merge($orderlessFields, ['ccm_token' => 'valid-csrf', 'paymos_sig' => $orderlessSig]));
assertTrue(
    $rOrderless['status'] === 303
    && str_starts_with((string) ($orderlessCaptured['external_order_id'] ?? ''), 'concrete-')
    && ($orderlessCaptured['network'] ?? null) === 'SOL',
    'CheckoutHandler auto-generates concrete-* order ID and preserves SOL network'
);

// ---------------------------------------------------------------------------
// 8. WebhookHandler E2E tests (Audit #2 400 malformed JSON, Audit #5 Allow: POST)
// ---------------------------------------------------------------------------
$dispatchedEvents = [];
$whHandler = new WebhookHandler(
    'whsec_test_secret',
    function (string $name, array $data) use (&$dispatchedEvents): void {
        $dispatchedEvents[] = ['name' => $name, 'data' => $data];
    }
);

$wh405 = $whHandler->handle('GET', $vecBody, $vecHdr, 1700000000);
assertProblemArray(
    $wh405,
    405,
    'Method Not Allowed',
    'method_not_allowed',
    'WebhookHandler rejects GET with 405 RFC 9457 ProblemDetails, Allow: POST, and nosniff',
    'Method not allowed.',
    ['Allow' => 'POST']
);
assertTrue($dispatchedEvents === [], 'WebhookHandler dispatches 0 events on 405');

$oversized = str_repeat('a', WebhookHandler::MAX_BODY_BYTES + 1);
$wh413 = $whHandler->handle('POST', $oversized, $vecHdr, 1700000000);
assertProblemArray($wh413, 413, 'Payload Too Large', 'payload_too_large', 'WebhookHandler rejects >1 MiB payload with 413 ProblemDetails', 'Payload too large.');
assertTrue($dispatchedEvents === [], 'WebhookHandler dispatches 0 events on 413');

$wh401 = $whHandler->handle('POST', $vecBody, 't=1700000000,v1=' . str_repeat('0', 64), 1700000000);
assertProblemArray($wh401, 401, 'Unauthorized', 'invalid_signature', 'WebhookHandler rejects invalid signature with 401 ProblemDetails', 'Invalid webhook signature.');
assertTrue($dispatchedEvents === [], 'WebhookHandler dispatches 0 events on 401');

// Audit #2: Valid HMAC + malformed JSON returns 400 ProblemDetails (NOT 401) and dispatches 0 events
$malformedJson = '{"event_id":"evt_bad",';
$malformedSig = 't=1700000000,v1=' . hash_hmac('sha256', '1700000000.' . $malformedJson, 'whsec_test_secret');
$wh400 = $whHandler->handle('POST', $malformedJson, $malformedSig, 1700000000);
assertProblemArray(
    $wh400,
    400,
    'Bad Request',
    'invalid_payload',
    'WebhookHandler returns 400 ProblemDetails (not 401) on valid HMAC with malformed JSON',
    'Invalid webhook JSON payload.'
);
assertTrue($dispatchedEvents === [], 'WebhookHandler dispatches 0 events on 400 malformed JSON');

$scalarJson = '42';
$scalarSig = 't=1700000000,v1=' . hash_hmac('sha256', '1700000000.' . $scalarJson, 'whsec_test_secret');
$wh400Scalar = $whHandler->handle('POST', $scalarJson, $scalarSig, 1700000000);
assertProblemArray($wh400Scalar, 400, 'Bad Request', 'invalid_payload', 'WebhookHandler returns 400 ProblemDetails on valid HMAC with non-object JSON scalar');
assertTrue($dispatchedEvents === [], 'WebhookHandler dispatches 0 events on 400 scalar JSON');

$whEmptySec = (new WebhookHandler('', function () use (&$dispatchedEvents): void {
    $dispatchedEvents[] = ['name' => 'unexpected', 'data' => []];
}))->handle('POST', $vecBody, $vecHdr, 1700000000);
assertProblemArray($whEmptySec, 401, 'Unauthorized', 'invalid_signature', 'WebhookHandler fails closed with 401 ProblemDetails when webhook_secret empty');
assertTrue($dispatchedEvents === [], 'WebhookHandler dispatches 0 events when webhook_secret empty');

$wh200 = $whHandler->handle('POST', $vecBody, $vecHdr, 1700000000);
assertTrue(
    $wh200['status'] === 200
    && ($wh200['body']['received'] ?? false) === true
    && ($wh200['headers']['Content-Type'] ?? null) === 'application/json'
    && $wh200['headers']['X-Content-Type-Options'] === 'nosniff'
    && count($dispatchedEvents) === 1
    && $dispatchedEvents[0]['name'] === 'on_paymos_webhook_verified'
    && $dispatchedEvents[0]['data']['event_type'] === 'invoice.paid'
    && $dispatchedEvents[0]['data']['event_id'] === 'evt_123',
    'WebhookHandler verifies dual-v1 webhook, dispatches on_paymos_webhook_verified, returns 200 application/json + nosniff'
);

// Round-3 Polish #2: Non-scalar event_id / event_type never trigger Array to string conversion
$nonScalarBody = '{"event_id":["arr_id"],"event_type":{"nested":true},"version":1,"data":{"invoice_id":"inv_ns"}}';
$nonScalarSig = 't=1700000000,v1=' . hash_hmac('sha256', '1700000000.' . $nonScalarBody, 'whsec_test_secret');
$whNonScalar = $whHandler->handle('POST', $nonScalarBody, $nonScalarSig, 1700000000);
assertTrue(
    $whNonScalar['status'] === 200
    && count($dispatchedEvents) === 2
    && $dispatchedEvents[1]['data']['event_id'] === ''
    && $dispatchedEvents[1]['data']['event_type'] === '',
    'WebhookHandler safely coerces non-scalar event_id and event_type to empty strings without warnings'
);

// ---------------------------------------------------------------------------
// 9. Concrete CMS 9 Route Controllers (Audit #1 EventDispatcherInterface, #2, #3 bounded stream, #5 Allow)
// ---------------------------------------------------------------------------
$cfg = new FakeConfig([
    'paymos_payments.api_key' => 'pk_test_ctrl',
    'paymos_payments.api_secret' => $checkoutSecret,
    'paymos_payments.project_id' => 'prj_ctrl',
    'paymos_payments.webhook_secret' => 'whsec_ctrl_secret',
    'paymos_payments.timeout_seconds' => 15,
]);
$tok = new Token();
$dispatcher = new FakeEventDispatcher();
$logger = new FakeLogger();
$app = new FakeApp([
    'config' => $cfg,
    'token' => $tok,
    EventDispatcherInterface::class => $dispatcher,
    'log/application' => $logger,
    'url/manager' => new FakeUrlManager('https://shop.example.com'),
]);

// Audit #1: Verify FakeEventDispatcher enforces strict Symfony EventDispatcherInterface signature
$wrongOrderThrew = false;
try {
    /** @phpstan-ignore-next-line */
    $dispatcher->dispatch('on_paymos_webhook_verified', new GenericEvent());
} catch (TypeError $e) {
    $wrongOrderThrew = true;
}
assertTrue($wrongOrderThrew, 'EventDispatcherInterface stub rejects wrong ($eventName, $event) dispatch order with TypeError');

$ctrlReq = new Request('POST', array_merge($fiatFields, [
    'ccm_token' => $tok->expectedToken,
    'paymos_sig' => $fiatSig,
]));
$checkoutCtrl = new TestableCheckoutController($app, $ctrlReq, fn () => [
    'status' => 201,
    'body' => '{"invoice_id":"inv_ctrl","payment_url":"https://pay.paymos.io/i/inv_ctrl"}',
]);
$ctrlResp = $checkoutCtrl->create();
assertTrue(
    $ctrlResp instanceof RedirectResponse
    && $ctrlResp->getStatusCode() === 303
    && $ctrlResp->getTargetUrl() === 'https://pay.paymos.io/i/inv_ctrl'
    && $ctrlResp->headers->get('X-Content-Type-Options') === 'nosniff',
    'CheckoutController::create returns 303 RedirectResponse with nosniff'
);

$checkoutCtrl405 = (new TestableCheckoutController($app, new Request('GET'), fn () => ['status' => 201, 'body' => '{}']))->create();
assertProblemJsonResponse(
    $checkoutCtrl405,
    405,
    'Method Not Allowed',
    'method_not_allowed',
    'CheckoutController::create returns 405 RFC 9457 ProblemDetails JsonResponse with Allow: POST on GET',
    'Method not allowed.',
    ['Allow' => 'POST']
);

$checkoutCtrl403Csrf = (new TestableCheckoutController($app, new Request('POST', ['ccm_token' => 'wrong']), fn () => ['status' => 201, 'body' => '{}']))->create();
assertProblemJsonResponse(
    $checkoutCtrl403Csrf,
    403,
    'Forbidden',
    'invalid_csrf_token',
    'CheckoutController::create returns 403 RFC 9457 ProblemDetails on invalid CSRF token',
    'Invalid security token.'
);

$loggerBeforeLeak = count($logger->entries);
$checkoutCtrlLeak = (new TestableCheckoutController($app, $ctrlReq, static function () use ($checkoutSecret): array {
    throw new RuntimeException("DB fail sk_live_secret_canary {$checkoutSecret} /internal/stack.php:77");
}))->create();
assertProblemJsonResponse(
    $checkoutCtrlLeak,
    400,
    'Bad Request',
    'invoice_creation_failed',
    'CheckoutController::create returns 400 RFC 9457 ProblemDetails on caught exception without leaking exception text',
    'Could not create Paymos invoice.'
);
assertTrue(
    !str_contains($checkoutCtrlLeak->getContent(), 'sk_live_secret_canary')
    && !str_contains($checkoutCtrlLeak->getContent(), $checkoutSecret)
    && !str_contains($checkoutCtrlLeak->getContent(), '/internal/stack.php')
    && count($logger->entries) === $loggerBeforeLeak + 1
    && str_contains($logger->entries[$loggerBeforeLeak], '[REDACTED]')
    && !str_contains($logger->entries[$loggerBeforeLeak], 'sk_live_secret_canary')
    && !str_contains($logger->entries[$loggerBeforeLeak], $checkoutSecret),
    'CheckoutController::create never leaks secrets in HTTP response and redacts server log entry'
);

$nowTs = time();
$liveWhBody = '{"event_id":"evt_ctrl_1","event_type":"invoice.paid","version":1,"occurred_at":' . $nowTs . ',"data":{"invoice_id":"inv_ctrl"}}';
$liveWhSig = 't=' . $nowTs . ',v1=' . str_repeat('a', 64) . ',v1=' . hash_hmac('sha256', $nowTs . '.' . $liveWhBody, 'whsec_ctrl_secret');
$whCtrl = new WebhookController($app, new Request('POST', [], ['X-Webhook-Signature' => $liveWhSig], $liveWhBody));
$whCtrlResp = $whCtrl->handle();
assertTrue(
    $whCtrlResp instanceof JsonResponse
    && $whCtrlResp->getStatusCode() === 200
    && $whCtrlResp->headers->get('Content-Type') === 'application/json'
    && $whCtrlResp->headers->get('X-Content-Type-Options') === 'nosniff'
    && $whCtrlResp->headers->get('Cache-Control') === 'no-store'
    && json_decode($whCtrlResp->getContent(), true) === ['received' => true]
    && count($dispatcher->dispatched) === 1
    && $dispatcher->dispatched[0]['name'] === 'on_paymos_webhook_verified'
    && $dispatcher->dispatched[0]['event']->getArgument('event_id') === 'evt_ctrl_1',
    'WebhookController::handle dispatches GenericEvent via EventDispatcherInterface and returns 200 application/json'
);

$whCtrl405 = (new WebhookController($app, new Request('GET')))->handle();
assertProblemJsonResponse(
    $whCtrl405,
    405,
    'Method Not Allowed',
    'method_not_allowed',
    'WebhookController::handle returns 405 RFC 9457 ProblemDetails with Allow: POST on GET',
    'Method not allowed.',
    ['Allow' => 'POST']
);

$whCtrl401 = (new WebhookController($app, new Request('POST', [], ['X-Webhook-Signature' => 't=' . $nowTs . ',v1=' . str_repeat('0', 64)], $liveWhBody)))->handle();
assertProblemJsonResponse(
    $whCtrl401,
    401,
    'Unauthorized',
    'invalid_signature',
    'WebhookController::handle returns 401 RFC 9457 ProblemDetails on invalid signature',
    'Invalid webhook signature.'
);

// Audit #2 via controller: valid HMAC + malformed JSON -> 400 ProblemDetails
$badJsonCtrlBody = '{malformed';
$badJsonCtrlSig = 't=' . $nowTs . ',v1=' . hash_hmac('sha256', $nowTs . '.' . $badJsonCtrlBody, 'whsec_ctrl_secret');
$whCtrl400 = (new WebhookController($app, new Request('POST', [], ['X-Webhook-Signature' => $badJsonCtrlSig], $badJsonCtrlBody)))->handle();
assertProblemJsonResponse(
    $whCtrl400,
    400,
    'Bad Request',
    'invalid_payload',
    'WebhookController::handle returns 400 RFC 9457 ProblemDetails on valid HMAC + malformed JSON',
    'Invalid webhook JSON payload.'
);
assertTrue(count($dispatcher->dispatched) === 1, 'WebhookController::handle dispatches 0 additional events on 400');

$whCtrlBig = new WebhookController($app, new Request('POST', [], ['Content-Length' => (string) (WebhookHandler::MAX_BODY_BYTES + 10)], ''));
$whCtrlBigResp = $whCtrlBig->handle();
assertProblemJsonResponse(
    $whCtrlBigResp,
    413,
    'Payload Too Large',
    'payload_too_large',
    'WebhookController::handle enforces early 413 RFC 9457 ProblemDetails on oversized Content-Length',
    'Payload too large.'
);

// Audit #3: Chunked/no-Content-Length >1 MiB stream aborts read at MAX_BODY_BYTES + 1 and returns 413 ProblemDetails
$chunkedStream = fopen('php://memory', 'r+b');
assert($chunkedStream !== false);
$twoMiB = str_repeat('X', 2 * 1024 * 1024);
fwrite($chunkedStream, $twoMiB);
rewind($chunkedStream);
$whCtrlChunked = new WebhookController($app, new Request('POST', [], ['X-Webhook-Signature' => $liveWhSig], $chunkedStream));
$whCtrlChunkedResp = $whCtrlChunked->handle();
$bytesConsumed = ftell($chunkedStream);
fclose($chunkedStream);
assertProblemJsonResponse(
    $whCtrlChunkedResp,
    413,
    'Payload Too Large',
    'payload_too_large',
    'WebhookController::readRawBody caps chunked stream and returns 413 RFC 9457 ProblemDetails',
    'Payload too large.'
);
assertTrue(
    $bytesConsumed === WebhookHandler::MAX_BODY_BYTES + 1
    && count($dispatcher->dispatched) === 1,
    'WebhookController::readRawBody caps stream reads at MAX_BODY_BYTES + 1 (1,048,577 bytes)'
);

// ---------------------------------------------------------------------------
// 10. PaymosPaymentButton Block Controller & View (Audit #8 nullable props, #13 edit-mode notices)
// ---------------------------------------------------------------------------
$blk = new ButtonBlockController($app);
$refCache = new ReflectionProperty($blk, 'btCacheBlockOutput');
$refCache->setAccessible(true);
assertTrue($refCache->getValue($blk) === false, 'PaymosPaymentButton disables block output caching for per-visitor CSRF + signed order ID');

$validErr = $blk->validate([
    'amount' => '29.99',
    'currency' => 'USD',
    'network' => '',
    'description' => 'Starter Pack',
    'orderIdPrefix' => 'shop-',
    'buttonLabel' => 'Buy Now',
    'buttonClass' => 'btn btn-primary',
]);
assertTrue(!$validErr->has(), 'PaymosPaymentButton::validate accepts valid block parameters');

$badErr = $blk->validate([
    'amount' => '-10',
    'currency' => 'BTC',
    'network' => 'DOGE',
    'description' => str_repeat('x', 201),
    'orderIdPrefix' => str_repeat('p', 65),
    'buttonLabel' => '',
    'buttonClass' => 'btn" onclick="alert(1)',
]);
assertTrue(count($badErr->getList()) >= 5, 'PaymosPaymentButton::validate rejects invalid amount, currency, length, label, and CSS class');

$utf8Err = $blk->validate(['amount' => '10.00', 'currency' => 'USD', 'description' => $badUtf8, 'buttonLabel' => 'Pay']);
assertTrue($utf8Err->has(), 'PaymosPaymentButton::validate rejects invalid UTF-8');

$blk->save([
    'amount' => " 49.00\r\n",
    'currency' => 'usd',
    'network' => 'TRC20',
    'description' => "Line1\r\nLine2",
    'orderIdPrefix' => 'INV-',
    'buttonLabel' => 'Pay $49',
    'buttonClass' => 'btn btn-success',
]);
assertTrue(
    $blk->savedData !== null
    && $blk->savedData['amount'] === '49.00'
    && $blk->savedData['currency'] === 'USD'
    && $blk->savedData['network'] === ''
    && $blk->savedData['description'] === 'Line1 Line2',
    'PaymosPaymentButton::save strips line breaks and clears network for fiat'
);

// Audit #8: Nullable record properties never throw TypeError when Concrete loads null columns
$blkNull = new ButtonBlockController($app);
$blkNull->amount = null;
$blkNull->currency = null;
$blkNull->network = null;
$blkNull->description = null;
$blkNull->orderIdPrefix = null;
$blkNull->buttonLabel = null;
$blkNull->buttonClass = null;
$blkNull->edit();
$blkNull->view();
assertTrue(
    $blkNull->viewVars['currency'] === 'USD'
    && $blkNull->viewVars['canRender'] === false,
    'PaymosPaymentButton handles null legacy/CIF DB columns in edit() and view() without TypeError'
);

// Render view.php with XSS payload -> strict h() escaping, valid signature, no secret leak
$blk->amount = '49.00';
$blk->currency = 'USD';
$blk->network = 'TRC20';
$blk->description = 'Pro <script>alert(1)</script> "Quote"';
$blk->orderIdPrefix = 'PRO-';
$blk->buttonLabel = 'Pay <b>$49</b>';
$blk->buttonClass = 'btn btn-primary';
$blk->view();

assertTrue(
    $blk->viewVars['canRender'] === true
    && $blk->viewVars['network'] === ''
    && str_starts_with((string) $blk->viewVars['orderId'], 'PRO-')
    && preg_match('/\A[a-f0-9]{64}\z/', (string) $blk->viewVars['paymosSig']) === 1,
    'PaymosPaymentButton::view signs button fields cleanly'
);

$renderBlockView = static function (array $vars): string {
    extract($vars, EXTR_SKIP);
    ob_start();
    include __DIR__ . '/../blocks/paymos_payment_button/view.php';
    return (string) ob_get_clean();
};
$html = $renderBlockView($blk->viewVars);
assertTrue(
    str_contains($html, 'name="ccm_token"')
    && str_contains($html, 'name="paymos_sig"')
    && !str_contains($html, '<script>')
    && str_contains($html, '&lt;script&gt;')
    && !str_contains($html, '<b>$49</b>')
    && str_contains($html, '&lt;b&gt;$49&lt;/b&gt;')
    && !str_contains($html, $checkoutSecret),
    'blocks/paymos_payment_button/view.php escapes HTML with h(), emits CSRF + paymos_sig, and never leaks api_secret'
);

$e2eRes = $hOk->handle('POST', [
    'ccm_token' => 'valid-csrf',
    'amount' => $blk->viewVars['amount'],
    'currency' => $blk->viewVars['currency'],
    'order_id' => $blk->viewVars['orderId'],
    'description' => $blk->viewVars['description'],
    'paymos_sig' => $blk->viewVars['paymosSig'],
]);
assertTrue($e2eRes['status'] === 303, 'PaymosPaymentButton rendered signature verifies cleanly in CheckoutHandler');

// Audit #13: Distinct edit-mode notices (missing credentials vs invalid block config) and empty output for visitors
$editPage = new Page('/test-page', false);
$editPage->editMode = true;

$blkBadUtf8 = new ButtonBlockController($app);
$blkBadUtf8->amount = '10.00';
$blkBadUtf8->currency = 'USD';
$blkBadUtf8->description = "Bad\xC3\x28UTF8";
$blkBadUtf8->view();
assertTrue($blkBadUtf8->viewVars['canRender'] === false && trim($renderBlockView($blkBadUtf8->viewVars)) === '', 'PaymosPaymentButton omits button completely for visitors on invalid UTF-8');

$blkBadUtf8->setCollectionObject($editPage);
$blkBadUtf8->view();
$invalidCfgHtml = $renderBlockView($blkBadUtf8->viewVars);
assertTrue(
    str_contains($invalidCfgHtml, 'invalid block configuration') && !str_contains($invalidCfgHtml, 'configure API credentials'),
    'PaymosPaymentButton shows invalid block configuration notice in edit mode when credentials exist but block data is invalid'
);

$emptySecretApp = new FakeApp(['config' => new FakeConfig(['paymos_payments.api_secret' => '']), 'token' => $tok]);
$blkNoSec = new ButtonBlockController($emptySecretApp);
$blkNoSec->amount = '10.00';
$blkNoSec->currency = 'USD';
$blkNoSec->view();
assertTrue(trim($renderBlockView($blkNoSec->viewVars)) === '', 'PaymosPaymentButton omits button for visitors when api_secret is missing');

$blkNoSec->setCollectionObject($editPage);
$blkNoSec->view();
$missingCredsHtml = $renderBlockView($blkNoSec->viewVars);
assertTrue(
    str_contains($missingCredsHtml, 'configure API credentials') && str_contains($missingCredsHtml, 'Paymos Settings'),
    'PaymosPaymentButton shows configure API credentials notice in edit mode when credentials are missing'
);

// ---------------------------------------------------------------------------
// 11. Dashboard Settings Controller & View (Audit #6 buildRedirect, Audit #7 InputBag array safety)
// ---------------------------------------------------------------------------
$dashCfg = new FakeConfig([
    'paymos_payments.api_key' => 'pk_live_initial',
    'paymos_payments.api_secret' => 'sk_live_EXISTING_SECRET',
    'paymos_payments.project_id' => 'prj_initial',
    'paymos_payments.webhook_secret' => 'whsec_EXISTING_WEBHOOK',
    'paymos_payments.default_currency' => 'USD',
    'paymos_payments.timeout_seconds' => 15,
]);
$dashApp = new FakeApp([
    'config' => $dashCfg,
    'url/manager' => new FakeUrlManager('https://merchant.example.com'),
]);

$settingsViewCtrl = new SettingsController($dashApp, new Request('GET'), $tok);
$settingsViewCtrl->view();
assertTrue(
    $settingsViewCtrl->viewVars['hasApiSecret'] === true
    && $settingsViewCtrl->viewVars['hasWebhookSecret'] === true
    && $settingsViewCtrl->viewVars['webhookUrl'] === 'https://merchant.example.com/paymos/webhook'
    && !array_key_exists('apiSecret', $settingsViewCtrl->viewVars)
    && !array_key_exists('webhookSecret', $settingsViewCtrl->viewVars),
    'Dashboard Settings::view exposes only secret booleans and computes webhook URL'
);

$renderSettingsView = static function (array $vars): string {
    $view = new FakeViewHelper();
    extract($vars, EXTR_SKIP);
    ob_start();
    include __DIR__ . '/../single_pages/dashboard/system/paymos/settings.php';
    return (string) ob_get_clean();
};
$dashHtml = $renderSettingsView($settingsViewCtrl->viewVars);
assertTrue(
    str_contains($dashHtml, 'https://merchant.example.com/paymos/webhook')
    && str_contains($dashHtml, 'name="ccm_token"')
    && !str_contains($dashHtml, 'sk_live_EXISTING_SECRET')
    && !str_contains($dashHtml, 'whsec_EXISTING_WEBHOOK'),
    'Dashboard settings view displays webhook URL + CSRF token and NEVER echoes secrets into HTML'
);

// Submitting blank password fields PRESERVES existing secrets and returns buildRedirect() (Audit #6)
$saveBlankReq = new Request('POST', [
    'ccm_token' => $tok->expectedToken,
    'api_key' => 'pk_live_updated',
    'api_secret' => '',
    'project_id' => 'prj_updated',
    'webhook_secret' => '   ',
    'default_currency' => 'USDT',
    'timeout_seconds' => '25',
]);
$settingsSaveCtrl = new SettingsController($dashApp, $saveBlankReq, $tok);
$saveResp = $settingsSaveCtrl->save();
assertTrue(
    $saveResp instanceof RedirectResponse
    && $saveResp->getTargetUrl() === '/dashboard/system/paymos/settings'
    && !$settingsSaveCtrl->error->has()
    && $dashCfg->get('paymos_payments.api_key') === 'pk_live_updated'
    && $dashCfg->get('paymos_payments.project_id') === 'prj_updated'
    && $dashCfg->get('paymos_payments.default_currency') === 'USDT'
    && $dashCfg->get('paymos_payments.timeout_seconds') === 25
    && $dashCfg->get('paymos_payments.api_secret') === 'sk_live_EXISTING_SECRET'
    && $dashCfg->get('paymos_payments.webhook_secret') === 'whsec_EXISTING_WEBHOOK',
    'Dashboard Settings::save preserves existing secrets and returns buildRedirect()'
);

// Submitting new non-empty secrets updates them
$saveNewSecReq = new Request('POST', [
    'ccm_token' => $tok->expectedToken,
    'api_key' => 'pk_live_updated',
    'api_secret' => 'sk_live_ROTATED',
    'project_id' => 'prj_updated',
    'webhook_secret' => 'whsec_ROTATED',
    'default_currency' => 'EUR',
    'timeout_seconds' => '30',
]);
$settingsRotateCtrl = new SettingsController($dashApp, $saveNewSecReq, $tok);
$settingsRotateCtrl->save();
assertTrue(
    !$settingsRotateCtrl->error->has()
    && $dashCfg->get('paymos_payments.api_secret') === 'sk_live_ROTATED'
    && $dashCfg->get('paymos_payments.webhook_secret') === 'whsec_ROTATED',
    'Dashboard Settings::save updates secrets when new values are provided'
);

// Audit #7: Array POST parameters fail safely via request->all() without InputBag::get() exception
$arrTokenCtrl = new SettingsController($dashApp, new Request('POST', ['ccm_token' => ['array_token']]), $tok);
$arrTokenCtrl->save();
assertTrue($arrTokenCtrl->error->has(), 'Dashboard Settings::save handles array ccm_token cleanly without InputBag exception');

$arrFieldCtrl = new SettingsController($dashApp, new Request('POST', [
    'ccm_token' => $tok->expectedToken,
    'api_key' => ['pk_arr'],
    'api_secret' => '',
    'project_id' => 'prj_1',
    'webhook_secret' => '',
    'default_currency' => 'USD',
    'timeout_seconds' => ['15'],
]), $tok);
$arrFieldCtrl->save();
assertTrue(
    $arrFieldCtrl->error->has()
    && $dashCfg->get('paymos_payments.api_key') === 'pk_live_updated',
    'Dashboard Settings::save handles array POST fields cleanly via request->all() without throwing or mutating config'
);

$badCsrfCtrl = new SettingsController($dashApp, new Request('POST', ['ccm_token' => 'wrong']), $tok);
$badCsrfCtrl->save();
assertTrue($badCsrfCtrl->error->has(), 'Dashboard Settings::save rejects invalid CSRF token');

$badInputCtrl = new SettingsController($dashApp, new Request('POST', [
    'ccm_token' => $tok->expectedToken,
    'api_key' => "pk_live_bad\r\nInjected",
    'api_secret' => '',
    'project_id' => 'prj_1',
    'webhook_secret' => '',
    'default_currency' => 'BTC',
    'timeout_seconds' => '999',
]), $tok);
$badInputCtrl->save();
assertTrue(count($badInputCtrl->error->getList()) >= 3, 'Dashboard Settings::save rejects control characters, unsupported currency, and invalid timeout');

// Audit #6: Paymos section controller uses buildRedirect()
$sectionCtrl = new PaymosSectionController($dashApp, new Request('GET'), $tok);
$secRedir = $sectionCtrl->view();
assertTrue($secRedir instanceof RedirectResponse && $secRedir->getTargetUrl() === '/dashboard/system/paymos/settings', 'Dashboard Paymos section controller uses buildRedirect() to /dashboard/system/paymos/settings');

// ---------------------------------------------------------------------------
// 12. Package controller.php (Audit #5 $router->all, Audit #10 uninstall cleanup)
// ---------------------------------------------------------------------------
BlockType::$installed = [];
Page::$registry = [];
SinglePage::$added = [];

$pkgCfg = new FakeConfig();
$pkgRouter = new FakeRouter();
$pkgApp = new FakeApp(['config' => $pkgCfg, 'router' => $pkgRouter]);
$pkgCtrl = new PackageController($pkgApp);

assertTrue(
    $pkgCtrl->getPackageHandle() === 'paymos_payments'
    && $pkgCtrl->getApplicationVersionRequired() === '9.0.0'
    && $pkgCtrl->getPackageVersion() === '1.0.2'
    && $pkgCtrl->getPackageAutoloaderRegistries() === ['src/Paymos' => '\Paymos\ConcreteCms']
    && $pkgCtrl->getPackageName() === 'Paymos Crypto Payments'
    && str_contains($pkgCtrl->getPackageDescription(), 'XAUT')
    && str_contains($pkgCtrl->getPackageDescription(), '13 deposit networks'),
    'Package controller metadata matches Concrete CMS 9 PRB specification'
);

$pkgCtrl->install();
assertTrue(
    BlockType::getByHandle('paymos_payment_button') !== null
    && in_array('/dashboard/system/paymos', SinglePage::$added, true)
    && in_array('/dashboard/system/paymos/settings', SinglePage::$added, true)
    && $pkgCfg->get('paymos_payments.default_currency') === 'USD'
    && $pkgCfg->get('paymos_payments.timeout_seconds') === 15,
    'Package::install registers block type, dashboard single pages, and default config'
);

// Upgrade preserves existing merchant credentials without overwriting
$pkgCfg->save('paymos_payments.api_key', 'pk_live_keep');
$pkgCfg->save('paymos_payments.api_secret', 'sk_live_keep');
$pkgCfg->save('paymos_payments.webhook_secret', 'whsec_keep');
$pkgCtrl->upgrade();
assertTrue(
    $pkgCfg->get('paymos_payments.api_key') === 'pk_live_keep'
    && $pkgCfg->get('paymos_payments.api_secret') === 'sk_live_keep',
    'Package::upgrade preserves existing merchant credentials'
);

// Audit #5: on_start registers routes via $router->all() so controllers emit JSON 405 + Allow: POST
$pkgCtrl->on_start();
assertTrue(
    count($pkgRouter->routes) === 2
    && $pkgRouter->routes[0] === ['method' => 'ALL', 'path' => '/paymos/checkout', 'handler' => '\Paymos\ConcreteCms\CheckoutController::create']
    && $pkgRouter->routes[1] === ['method' => 'ALL', 'path' => '/paymos/webhook', 'handler' => '\Paymos\ConcreteCms\WebhookController::handle'],
    'Package::on_start registers /paymos/checkout and /paymos/webhook via $router->all()'
);

// uninstall() persists null deletion via Concrete's Config repository save() and flushes clear() without raw filesystem calls
$pkgCtrl->uninstall();
$reloadedCfg = $pkgCfg->reload();
assertTrue(
    $pkgCtrl->parentUninstalled === true
    && $pkgCfg->items === []
    && $reloadedCfg->get('paymos_payments.api_key') === null
    && $reloadedCfg->get('paymos_payments.api_secret') === null
    && $reloadedCfg->get('paymos_payments.project_id') === null
    && $reloadedCfg->get('paymos_payments.webhook_secret') === null
    && $reloadedCfg->get('paymos_payments.default_currency') === null
    && $reloadedCfg->get('paymos_payments.timeout_seconds') === null,
    'Package::uninstall persists null for all 6 paymos_payments.* keys across config reload and clears in-memory cache via Config API'
);

// PRB linter guard: zero direct filesystem access calls in shipped package PHP files
$shippedRoots = [
    __DIR__ . '/../controller.php',
    __DIR__ . '/../src',
    __DIR__ . '/../blocks',
    __DIR__ . '/../controllers',
    __DIR__ . '/../single_pages',
];
$forbiddenFsHits = [];
foreach ($shippedRoots as $rootPath) {
    if (is_file($rootPath)) {
        $phpFiles = [$rootPath];
    } else {
        $phpFiles = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rootPath));
        foreach ($it as $fileInfo) {
            if ($fileInfo instanceof SplFileInfo && $fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
                $phpFiles[] = $fileInfo->getPathname();
            }
        }
    }
    foreach ($phpFiles as $phpFile) {
        $code = (string) file_get_contents($phpFile);
        if (preg_match('/\b(unlink|fopen|fwrite|file_put_contents|file_get_contents|mkdir|rmdir|rename|chmod|chown)\s*\(/i', $code, $m) === 1) {
            $forbiddenFsHits[] = basename($phpFile) . ':' . $m[1];
        }
    }
}
assertTrue(
    $forbiddenFsHits === [],
    'Shipped Concrete CMS package PHP files contain zero direct filesystem calls (PRB linter compliant)'
);

// ---------------------------------------------------------------------------
// 13. Doctrine db.xml strict XSD sequence order (Audit #4) & PRB asset checks
// ---------------------------------------------------------------------------
libxml_use_internal_errors(true);
$dom = new DOMDocument();
$loadedXml = $dom->load(__DIR__ . '/../blocks/paymos_payment_button/db.xml');
assertTrue($loadedXml && $dom->documentElement !== null && $dom->documentElement->namespaceURI === 'http://www.concrete5.org/doctrine-xml/0.5', 'db.xml is valid Doctrine XML 0.5');

$xp = new DOMXPath($dom);
$xp->registerNamespace('d', 'http://www.concrete5.org/doctrine-xml/0.5');
$expectedCols = ['bID', 'amount', 'currency', 'network', 'description', 'orderIdPrefix', 'buttonLabel', 'buttonClass'];
$allColsPresent = true;
foreach ($expectedCols as $col) {
    if ($xp->query("//d:table[@name='btPaymosPaymentButton']/d:field[@name='{$col}']")->length !== 1) {
        $allColsPresent = false;
    }
}
assertTrue($allColsPresent && $xp->query("//d:table[@name='btPaymosPaymentButton']/d:field[@name='bID']/d:key")->length === 1, 'db.xml defines btPaymosPaymentButton with primary key bID and all required fields');

// Audit #4: Strict doctrine-xml-0.5.xsd child element sequence validation
$xsdOrder = ['unsigned' => 0, 'autoincrement' => 1, 'key' => 2, 'default' => 3, 'notnull' => 4, 'fixed' => 5, 'opt' => 6];
$sequenceValid = true;
$fieldNodes = $xp->query('//d:table[@name="btPaymosPaymentButton"]/d:field');
$fieldChildOrders = [];
if ($fieldNodes !== false) {
    foreach ($fieldNodes as $fieldNode) {
        if (!$fieldNode instanceof DOMElement) {
            continue;
        }
        $fname = $fieldNode->getAttribute('name');
        $lastRank = -1;
        $childNames = [];
        foreach ($fieldNode->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            $cname = $child->localName;
            $childNames[] = $cname;
            if (!array_key_exists($cname, $xsdOrder) || $xsdOrder[$cname] <= $lastRank) {
                $sequenceValid = false;
            } else {
                $lastRank = $xsdOrder[$cname];
            }
        }
        $fieldChildOrders[$fname] = $childNames;
    }
}
assertTrue(
    $sequenceValid
    && ($fieldChildOrders['bID'] ?? []) === ['unsigned', 'key', 'notnull']
    && ($fieldChildOrders['amount'] ?? []) === ['default', 'notnull']
    && ($fieldChildOrders['currency'] ?? []) === ['default', 'notnull']
    && ($fieldChildOrders['network'] ?? []) === ['default', 'notnull']
    && ($fieldChildOrders['description'] ?? []) === ['default', 'notnull']
    && ($fieldChildOrders['orderIdPrefix'] ?? []) === ['default', 'notnull']
    && ($fieldChildOrders['buttonLabel'] ?? []) === ['default', 'notnull']
    && ($fieldChildOrders['buttonClass'] ?? []) === ['default', 'notnull'],
    'db.xml adheres strictly to doctrine-xml-0.5.xsd field child-element <sequence> order'
);

$pngMagic = "\x89PNG\r\n\x1a\n";
$rootIcon = (string) file_get_contents(__DIR__ . '/../icon.png');
$blockIcon = (string) file_get_contents(__DIR__ . '/../blocks/paymos_payment_button/icon.png');
assertTrue(str_starts_with($rootIcon, $pngMagic) && str_starts_with($blockIcon, $pngMagic), 'root and block icon.png files are valid PNG images');

foreach ([
    'LICENSE.TXT',
    'README.md',
    'CHANGELOG.md',
    '.gitattributes',
    '.gitignore',
    'scripts/build-zip.sh',
    '.github/workflows/ci.yml',
    'docs/images/paymos-checkout-qr.png',
    'docs/images/paymos-dashboard-paid.png',
    'docs/images/paymos-webhooks-delivered.png',
] as $relFile) {
    assertTrue(is_file(__DIR__ . '/../' . $relFile), "required package file exists: {$relFile}");
}

$ga = (string) file_get_contents(__DIR__ . '/../.gitattributes');
assertTrue(
    str_contains($ga, '/tests export-ignore')
    && str_contains($ga, '/.github export-ignore')
    && str_contains($ga, '/scripts export-ignore'),
    '.gitattributes marks tests, .github, and scripts export-ignore'
);

$ciYml = (string) file_get_contents(__DIR__ . '/../.github/workflows/ci.yml');
assertTrue(
    str_contains($ciYml, 'paymos_payments_rel.zip') && str_contains($ciYml, 'paymos_payments_abs.zip'),
    'CI workflow verifies both relative and absolute PRB ZIP output paths'
);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
