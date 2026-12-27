<?php
/**
 * Regression tests for ChipApiCurl public-key helpers.
 *
 * Usage: php tests/public_key_helpers_test.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../code/extensions/chip/chip_api_curl.php';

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
$publicKey = trim($details['key']);
$escapedPublicKey = str_replace("\n", '\\n', $publicKey);

check(ChipApiCurl::normalize_public_key($publicKey) === $publicKey, 'plain PEM public key is normalised unchanged');
check(ChipApiCurl::normalize_public_key($escapedPublicKey) === $publicKey, 'literal escaped newlines are converted to real newlines');
check(ChipApiCurl::is_valid_public_key($publicKey) === true, 'valid PEM public key is accepted');
check(ChipApiCurl::is_valid_public_key($escapedPublicKey) === true, 'escaped-newline valid PEM public key is accepted');
check(ChipApiCurl::is_valid_public_key('') === false, 'empty public key is rejected');
check(ChipApiCurl::is_valid_public_key(null) === false, 'null public key is rejected');
check(ChipApiCurl::is_valid_public_key(array('error' => 'nope')) === false, 'array response is rejected');
check(ChipApiCurl::is_valid_public_key('not-a-valid-pem-public-key') === false, 'non-PEM string is rejected');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
