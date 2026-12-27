<?php
/**
 * Regression tests for the CHIP AbanteCart webhook signature verification.
 *
 * Usage: php tests/webhook_signature_test.php
 *
 * These tests load the controller with minimal AbanteCart stubs so they can
 * run without a full AbanteCart installation.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

class TestConfig
{
    private $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public function get($key)
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : null;
    }
}

class TestRequest
{
    public $method = 'POST';

    public function is_GET()
    {
        return $this->method === 'GET';
    }
}

class TestLog
{
    public $messages = array();

    public function write($message)
    {
        $this->messages[] = $message;
    }
}

class TestRegistry
{
    private $services;

    public function __construct(array $services = array())
    {
        $this->services = $services;
    }

    public function get($key)
    {
        return array_key_exists($key, $this->services) ? $this->services[$key] : null;
    }

    public function set($key, $value)
    {
        $this->services[$key] = $value;
    }
}

class AController
{
    public $config;
    public $request;
    protected $registry;

    public function __construct(array $configValues = array(), $method = 'POST')
    {
        $this->config = new TestConfig($configValues);
        $this->request = new TestRequest();
        $this->request->method = $method;
        $this->registry = new TestRegistry(array('log' => new TestLog()));
    }

    public function __get($key)
    {
        return $this->registry->get($key);
    }
}

require_once __DIR__ . '/../code/extensions/chip/storefront/controller/responses/extension/chip.php';

class TestAbortException extends Exception
{
    public $status;
    public $body;

    public function __construct($status, $body)
    {
        parent::__construct('HTTP ' . $status . ': ' . $body);
        $this->status = $status;
        $this->body = $body;
    }
}

class TestableChipController extends ControllerResponsesExtensionChip
{
    public $body = '';

    protected function webhook_abort($status, $message)
    {
        throw new TestAbortException($status, $message);
    }

    protected function get_webhook_input()
    {
        return $this->body;
    }

    public function call_verify($content, $signatureHeader)
    {
        return $this->verify_webhook_signature($content, $signatureHeader);
    }

    public function set_log_service($log)
    {
        $this->registry->set('log', $log);
    }
}

$passed = 0;
$failed = 0;

function check($condition, $label)
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}\n";
    }
}

function newController($publicKey)
{
    return new TestableChipController(array('chip_public_key' => $publicKey), 'POST');
}

function callCallback(TestableChipController $controller, $body, $signature = null)
{
    unset($_SERVER['HTTP_X_SIGNATURE']);
    if ($signature !== null) {
        $_SERVER['HTTP_X_SIGNATURE'] = $signature;
    }

    $controller->body = $body;

    try {
        $controller->callback_url();
        return array('aborted' => false, 'status' => null, 'body' => null);
    } catch (TestAbortException $e) {
        return array('aborted' => true, 'status' => $e->status, 'body' => $e->body);
    }
}

function signContent($content, $privateKey)
{
    $signature = '';
    if (!openssl_sign($content, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Failed to sign test payload');
    }
    return base64_encode($signature);
}

$key = openssl_pkey_new(array(
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
));
if ($key === false) {
    fwrite(STDERR, "Unable to generate test RSA key\n");
    exit(1);
}

$details = openssl_pkey_get_details($key);
$publicKey = $details['key'];

$payload = json_encode(array('id' => 'purchase-123', 'event_type' => 'purchase.paid'));
$validSignature = signContent($payload, $key);

// 1. Valid signature.
$controller = newController($publicKey);
check(
    $controller->call_verify($payload, $validSignature) === true,
    'valid signature verifies against configured public key'
);

// 2. Literal escaped "\n" sequences in the stored key still verify.
$escapedKey = str_replace("\n", '\\n', $publicKey);
check(
    strpos($escapedKey, '\\n') !== false && strpos($escapedKey, "\n") === false,
    'escaped-newline fixture contains literal backslash-n sequences only'
);
$controller = newController($escapedKey);
check(
    $controller->call_verify($payload, $validSignature) === true,
    'literal escaped newlines in stored public key still verify'
);

// 3. Missing X-Signature header returns 403.
$controller = newController($publicKey);
$result = callCallback($controller, $payload, null);
check($result['aborted'] && $result['status'] === 403, 'missing X-Signature header returns 403');

// 4a. Missing stored public key returns 403 and logs a distinct config error.
$controller = newController('');
$result = callCallback($controller, $payload, $validSignature);
$logs = $controller->log->messages;
check($result['aborted'] && $result['status'] === 403, 'empty stored public key returns 403');
check(
    count($logs) === 1
    && strpos($logs[0], 'CHIP webhook:') === 0
    && stripos($logs[0], 'chip_public_key is empty') !== false,
    'empty stored public key logs a distinct merchant configuration error'
);

// 4b. Unusable stored public key returns 403 and logs a distinct config error.
$controller = newController('not-a-valid-pem-public-key');
$result = callCallback($controller, $payload, $validSignature);
$logs = $controller->log->messages;
check($result['aborted'] && $result['status'] === 403, 'unusable stored public key returns 403');
check(
    count($logs) === 1
    && strpos($logs[0], 'CHIP webhook:') === 0
    && stripos($logs[0], 'not a usable PEM public key') !== false,
    'unusable stored public key logs a distinct merchant configuration error'
);
check(
    stripos($logs[0], 'BEGIN') === false,
    'key configuration log does not leak key material'
);

// 4c. Unavailable logger falls back to PHP error_log.
$errorLog = tempnam(sys_get_temp_dir(), 'chip_webhook_log_');
$previousErrorLog = ini_get('error_log');
ini_set('error_log', $errorLog);
$controller = newController('');
$controller->set_log_service(null);
$result = callCallback($controller, $payload, $validSignature);
$errorLogContents = file_get_contents($errorLog);
ini_set('error_log', $previousErrorLog);
unlink($errorLog);
check($result['aborted'] && $result['status'] === 403, 'unavailable logger still returns 403');
check(
    strpos($errorLogContents, 'CHIP webhook:') !== false
    && stripos($errorLogContents, 'chip_public_key is empty') !== false,
    'unavailable logger falls back to PHP error_log'
);

// 5. Invalid signatures return 403.
$controller = newController($publicKey);
$wrongSignature = signContent('different payload', $key);
$result = callCallback($controller, $payload, $wrongSignature);
check($result['aborted'] && $result['status'] === 403, 'signature for a different payload returns 403');

$controller = newController($publicKey);
$result = callCallback($controller, $payload . 'tampered', $validSignature);
check($result['aborted'] && $result['status'] === 403, 'tampered payload with original signature returns 403');

$controller = newController($publicKey);
$result = callCallback($controller, $payload, '!!!not-base64!!!');
check($result['aborted'] && $result['status'] === 403, 'malformed base64 signature returns 403');

$controller = newController($publicKey);
$result = callCallback($controller, $payload, '');
check($result['aborted'] && $result['status'] === 403, 'empty X-Signature header returns 403');

// 6. Signature verification happens before payload decoding.
$controller = newController($publicKey);
$result = callCallback($controller, '[]', $wrongSignature);
check(
    $result['aborted'] && $result['status'] === 403,
    'invalid signature on non-object JSON returns 403 (verified before decoding)'
);

// 7. Valid signatures on non-object JSON return 400.
$nonObjectPayloads = array(
    'empty JSON array' => '[]',
    'JSON array' => '[1,2,3]',
    'JSON string' => '"hello"',
    'JSON number' => '123',
    'JSON null' => 'null',
    'JSON boolean' => 'true',
    'invalid JSON' => '{"event_type":',
);

foreach ($nonObjectPayloads as $label => $badPayload) {
    $controller = newController($publicKey);
    $result = callCallback($controller, $badPayload, signContent($badPayload, $key));
    check(
        $result['aborted'] && $result['status'] === 400,
        'valid signature on non-object JSON (' . $label . ') returns 400'
    );
}

// 8. Valid signature passes verification and reaches JSON decoding (400 path).
$controller = newController($escapedKey);
$result = callCallback($controller, '[]', signContent('[]', $key));
check(
    $result['aborted'] && $result['status'] === 400,
    'valid signature with escaped newline key passes verification then returns 400 for non-object JSON'
);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
