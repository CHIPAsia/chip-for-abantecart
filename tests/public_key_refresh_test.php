<?php
/**
 * Regression tests for CHIP AbanteCart public-key refresh on admin save.
 *
 * Usage: php tests/public_key_refresh_test.php
 *
 * Loads the hook and validation code with minimal AbanteCart stubs so the
 * admin save paths can be tested without a full AbanteCart installation.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

define('DIR_CORE', true);
define('IS_ADMIN', true);

class Registry
{
    private static $instance;
    private $data = array();

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function get($key)
    {
        return isset($this->data[$key]) ? $this->data[$key] : null;
    }

    public function set($key, $value)
    {
        $this->data[$key] = $value;
    }
}

/**
 * Network-free ChipApiCurl stub. The normalize/is_valid helpers mirror the
 * real implementation; tests/public_key_helpers_test.php exercises the real
 * class directly.
 */
class ChipApiCurl
{
    public static $public_key_response = null;
    public static $calls = array();

    public static function reset($public_key_response = null)
    {
        self::$public_key_response = $public_key_response;
        self::$calls = array();
    }

    public static function normalize_public_key($public_key)
    {
        if (!is_string($public_key)) {
            return '';
        }

        return trim(str_replace(
            array( '\\n', '\\r' ),
            array( "\n", '' ),
            $public_key
        ));
    }

    public static function is_valid_public_key($public_key)
    {
        $normalized = self::normalize_public_key($public_key);
        if ($normalized === '') {
            return false;
        }

        return @openssl_pkey_get_public($normalized) !== false;
    }

    public static function get_instance($secret_key, $brand_id)
    {
        self::$calls[] = array(
            'secret_key' => $secret_key,
            'brand_id' => $brand_id,
        );
        return new self($secret_key, $brand_id);
    }

    public function __construct($secret_key, $brand_id)
    {
    }

    public function public_key()
    {
        return self::$public_key_response;
    }
}

class Extension
{
    protected $baseObject;
    protected $baseObject_method = '';

    public function loadBaseObject($object, $method)
    {
        $this->baseObject = $object;
        $this->baseObject_method = $method;
    }
}

class TestRequest
{
    public $get = array();
    public $post = array();
    public $method = 'POST';

    public function is_POST()
    {
        return $this->method === 'POST';
    }

    public function get_or_post($key)
    {
        if (array_key_exists($key, $this->post)) {
            return $this->post[$key];
        }
        return isset($this->get[$key]) ? $this->get[$key] : null;
    }
}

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

class TestSession
{
    public $data = array();
}

class TestUser
{
    public function isLogged()
    {
        return true;
    }
}

class TestExtensionManager
{
    public $calls = array();

    public function editSetting($name, $data)
    {
        $this->calls[] = array('name' => $name, 'data' => $data);
    }
}

class TestBaseObject
{
    public $request;
    public $config;
    public $session;
    public $user;
    public $extension_manager;

    public function __construct(array $configValues, array $post = array())
    {
        $this->request = new TestRequest();
        $this->request->get = array('extension' => 'chip');
        $this->request->post = $post;
        $this->config = new TestConfig($configValues);
        $this->session = new TestSession();
        $this->session->data = array('current_store_id' => 0);
        $this->user = new TestUser();
        $this->extension_manager = new TestExtensionManager();
    }
}

require_once __DIR__ . '/../code/extensions/chip/core/chip_hooks.php';
require_once __DIR__ . '/../code/extensions/chip/validate.php';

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
$escapedPublicKey = str_replace("\n", '\\n', $publicKey);

function runHook($configValues, $post)
{
    $base = new TestBaseObject($configValues, $post);
    $base->session->data['success'] = 'saved';
    $hook = new ExtensionChip();
    $hook->loadBaseObject($base, 'edit');
    $hook->afterControllerPagesExtensionExtensions_ProcessData('edit');
    return $base;
}

// 1. Valid refresh persists the key, normalising escaped newlines.
ChipApiCurl::reset($escapedPublicKey);
$base = runHook(
    array(
        'chip_api_secret' => 'old-secret',
        'chip_brand_id' => 'old-brand',
        'chip_public_key' => 'old-key-material',
    ),
    array(
        'chip_api_secret' => 'new-secret',
        'chip_brand_id' => 'new-brand',
    )
);
check(count(ChipApiCurl::$calls) === 1, 'changed credentials trigger one public-key fetch');
check(count($base->extension_manager->calls) === 1, 'valid fetched key is persisted once');
$savedKey = $base->extension_manager->calls[0]['data']['chip_public_key'];
check($savedKey === trim($publicKey), 'persisted key is a normalised PEM public key');
check(strpos($savedKey, '\\n') === false && strpos($savedKey, "-----BEGIN PUBLIC KEY-----") === 0, 'persisted key has real newlines and PEM header');
check(!isset($base->session->data['error']), 'successful refresh does not show an admin error');

// 2. Gateway failure (null response) does not overwrite an existing key and shows an admin error.
ChipApiCurl::reset(null);
$base = runHook(
    array(
        'chip_api_secret' => 'old-secret',
        'chip_brand_id' => 'old-brand',
        'chip_public_key' => $publicKey,
    ),
    array(
        'chip_api_secret' => 'new-secret',
        'chip_brand_id' => 'new-brand',
        'chip_public_key' => $publicKey,
    )
);
check(count(ChipApiCurl::$calls) === 1, 'changed credentials still attempt a public-key fetch');
check(count($base->extension_manager->calls) === 0, 'failed refresh does not save an empty public key');
check(isset($base->session->data['error']) && stripos($base->session->data['error'], 'Webhook verification will fail until CHIP settings are re-saved successfully') !== false && stripos($base->session->data['error'], 'existing public key was kept') === false, 'failed refresh shows an admin error warning webhook verification will fail');
check(!isset($base->session->data['success']), 'failed refresh clears the success notice so the error is visible');

// 3. Error-array response is treated as failure, not persisted as a key.
ChipApiCurl::reset(array('__all__' => array(array('message' => 'invalid secret'))));
$base = runHook(
    array(
        'chip_api_secret' => 'old-secret',
        'chip_brand_id' => 'old-brand',
        'chip_public_key' => $publicKey,
    ),
    array(
        'chip_api_secret' => 'new-secret',
        'chip_brand_id' => 'new-brand',
    )
);
check(count($base->extension_manager->calls) === 0, 'array error response is not persisted');
check(isset($base->session->data['error']), 'array error response shows an admin error');

// 4. Invalid non-PEM string response is not persisted.
ChipApiCurl::reset('not-a-valid-pem-public-key');
$base = runHook(
    array(
        'chip_api_secret' => 'old-secret',
        'chip_brand_id' => 'old-brand',
        'chip_public_key' => $publicKey,
    ),
    array(
        'chip_api_secret' => 'new-secret',
        'chip_brand_id' => 'new-brand',
    )
);
check(count($base->extension_manager->calls) === 0, 'invalid PEM response is not persisted');
check(isset($base->session->data['error']), 'invalid PEM response shows an admin error');

// 5. Unchanged secret/account with an existing valid key skips the gateway and preserves it.
ChipApiCurl::reset(null);
$base = runHook(
    array(
        'chip_api_secret' => 'same-secret',
        'chip_brand_id' => 'same-brand',
        'chip_public_key' => $escapedPublicKey,
    ),
    array(
        'chip_api_secret' => 'same-secret',
        'chip_brand_id' => 'same-brand',
        'chip_public_key' => $escapedPublicKey,
    )
);
check(count(ChipApiCurl::$calls) === 0, 'unchanged credentials and valid key skip the gateway call');
check(count($base->extension_manager->calls) === 0, 'unchanged credentials preserve the stored key without rewriting it');
check(!isset($base->session->data['error']), 'unchanged credentials do not show an error');

// 6. If the main save clobbered the readonly key, the hook restores the preserved valid key.
ChipApiCurl::reset(null);
$base = runHook(
    array(
        'chip_api_secret' => 'same-secret',
        'chip_brand_id' => 'same-brand',
        'chip_public_key' => $publicKey,
    ),
    array(
        'chip_api_secret' => 'same-secret',
        'chip_brand_id' => 'same-brand',
        'chip_public_key' => '',
    )
);
check(count(ChipApiCurl::$calls) === 0, 'restore path does not need a gateway call');
check(
    count($base->extension_manager->calls) === 1
    && $base->extension_manager->calls[0]['data']['chip_public_key'] === trim($publicKey),
    'empty posted key is replaced with the preserved existing key'
);

// 7. Missing existing key with unchanged credentials still fetches and stores it.
ChipApiCurl::reset($publicKey);
$base = runHook(
    array(
        'chip_api_secret' => 'same-secret',
        'chip_brand_id' => 'same-brand',
        'chip_public_key' => '',
    ),
    array(
        'chip_api_secret' => 'same-secret',
        'chip_brand_id' => 'same-brand',
    )
);
check(count(ChipApiCurl::$calls) === 1, 'missing existing key triggers a fetch even with unchanged credentials');
check(count($base->extension_manager->calls) === 1, 'missing existing key is persisted after successful fetch');

// 8. Validation: unchanged credentials with a valid stored key skip the gateway.
$config = new TestConfig(array(
    'chip_api_secret' => 'same-secret',
    'chip_brand_id' => 'same-brand',
    'chip_public_key' => $publicKey,
));
Registry::getInstance()->set('config', $config);
ChipApiCurl::reset(null);
$result = settingsValidation(array(
    'chip_api_secret' => 'same-secret',
    'chip_brand_id' => 'same-brand',
));
check($result['result'] === true, 'validation accepts unchanged credentials with an existing valid key');
check(count(ChipApiCurl::$calls) === 0, 'validation skips the gateway for unchanged credentials with a valid key');

// 9. Validation: changed secret with gateway failure returns an error (no warning).
$config = new TestConfig(array(
    'chip_api_secret' => 'old-secret',
    'chip_brand_id' => 'same-brand',
    'chip_public_key' => $publicKey,
));
Registry::getInstance()->set('config', $config);
ChipApiCurl::reset(null);
$result = settingsValidation(array(
    'chip_api_secret' => 'new-secret',
    'chip_brand_id' => 'same-brand',
));
check($result['result'] === false, 'validation rejects changed secret when gateway fetch fails');
check(isset($result['errors']['chip_api_secret']) && $result['errors']['chip_api_secret'] !== '', 'failed validation returns a non-empty admin error');

// 10. Validation: invalid PEM response returns an error.
ChipApiCurl::reset('not-a-valid-pem-public-key');
$result = settingsValidation(array(
    'chip_api_secret' => 'new-secret',
    'chip_brand_id' => 'same-brand',
));
check($result['result'] === false, 'validation rejects an invalid PEM public key');
check(isset($result['errors']['chip_api_secret']) && stripos($result['errors']['chip_api_secret'], 'PEM') !== false, 'invalid PEM validation error is descriptive');

// 11. Validation: valid escaped PEM response is accepted.
ChipApiCurl::reset($escapedPublicKey);
$result = settingsValidation(array(
    'chip_api_secret' => 'new-secret',
    'chip_brand_id' => 'same-brand',
));
check($result['result'] === true, 'validation accepts a valid escaped-newline PEM response');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
