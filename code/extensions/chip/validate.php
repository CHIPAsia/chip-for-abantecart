<?php

if (!defined('DIR_CORE')) {
  header('Location: static_pages/');
}

function settingsValidation($data)
{
  foreach ($data as $key => $value) {
    if ( $key == 'chip_api_secret' ) {
      if ( empty( $value ) ) {
        return array( 'result' => false, 'errors' => array( 'chip_api_secret' => 'Error: Secret key cannot be blank!' ) );
      }

      $secret_key = trim( (string) $value );

      // If the credentials/account are unchanged and the stored key is valid,
      // preserve it and allow saving other settings even if the gateway is
      // temporarily unreachable.
      if ( class_exists('Registry') && method_exists('Registry', 'getInstance') ) {
        $registry = Registry::getInstance();
        if ( is_object($registry) && method_exists($registry, 'get') ) {
          $config = $registry->get('config');
          if ( is_object($config) && method_exists($config, 'get') ) {
            $stored_secret = trim( (string) $config->get('chip_api_secret') );
            $stored_brand = trim( (string) $config->get('chip_brand_id') );
            $new_brand = isset( $data['chip_brand_id'] )
              ? trim( (string) $data['chip_brand_id'] )
              : $stored_brand;
            $stored_public_key = $config->get('chip_public_key');

            if ( $stored_secret !== ''
              && $secret_key === $stored_secret
              && $new_brand === $stored_brand
              && ChipApiCurl::is_valid_public_key( $stored_public_key )
            ) {
              continue;
            }
          }
        }
      }

      $chip = ChipApiCurl::get_instance($secret_key, '');
      $public_key = $chip->public_key();

      if ( is_array( $public_key ) ) {
        $error_message = 'CHIP public key could not be retrieved from the gateway. Please check the secret key.';
        if ( isset( $public_key['__all__'][0]['message'] ) ) {
          $error_message = (string) $public_key['__all__'][0]['message'];
        }
        return array( 'result' => false, 'errors' => array( 'chip_api_secret' => $error_message ) );
      }

      if ( !ChipApiCurl::is_valid_public_key( $public_key ) ) {
        return array(
          'result' => false,
          'errors' => array(
            'chip_api_secret' => 'Error: CHIP public key could not be retrieved or is not a valid PEM public key. Check the secret key and try again.',
          ),
        );
      }
    }
  }

  return array('result' => true, 'errors' => array());
}