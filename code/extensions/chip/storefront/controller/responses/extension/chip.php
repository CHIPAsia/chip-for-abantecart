<?php

class ControllerResponsesExtensionChip extends AController
{
    const DUITNOW_GROUP = array( 'duitnow_qr', 'dnqr' );
    const SHOPEE_GROUP  = array( 'razer_shopeepay', 'shopee_pay' );

    private $resolved_dnqr_group   = array();
    private $resolved_shopee_group = array();

    public function main()
    {

        $item = $this->html->buildElement(
            [
                'type'  => 'button',
                'name'  => 'back',
                'style' => 'button',
                'text'  => $this->language->get('button_back'),
            ]
        );
        $this->view->assign('button_back', $item);

        $item = $this->html->buildElement(
            [
                'type'  => 'button',
                'name'  => 'checkout',
                'style' => 'button btn-primary',
                'text'  => $this->language->get('button_confirm'),
            ]
        );
        $this->view->assign('button_confirm', $item);

        $this->view->assign('text_wait', $this->language->get('text_wait'));

        $this->view->assign('back', $this->html->getSecureURL(
                ($this->request->get['rt'] == 'checkout/guest_step_3'
                    ? 'checkout/guest_step_2'
                    : 'checkout/payment'),
                '&mode=edit', true));
        $this->processTemplate('responses/chip.tpl');
    }

    public function confirm()
    {
        $this->load->model('checkout/order');
        $this->load->library('json');
        
        $secret_key = $this->config->get('chip_api_secret');
        $brand_id   = $this->config->get('chip_brand_id');
        $pm_white   = $this->config->get('chip_payment_method_whitelist');
        $send_rec   = $this->config->get('chip_send_receipt') == '1';
        
        $success_redirect = $this->config->get('chip_success_redirect');
        $success_callback = $this->config->get('chip_success_callback');

        $order_status = $this->config->get('config_order_status_id');
        $order_id     = $this->session->data['order_id'];
        $comment      = sprintf($this->language->get('order_confirm_comment', 'chip_chip'), $brand_id);

        $this->model_checkout_order->confirm($order_id, $order_status, $comment );

        $redirect_url = $this->html->getSecureURL('extension/chip/redirect_url', '&order_id=' . $order_id);
        $callback_url = $this->html->getSecureURL('extension/chip/callback_url');

        $order_info = $this->model_checkout_order->getOrder($order_id);

        $currency = $this->config->get( 'config_currency' );
        $order_total = $order_info['total'];
        if ( $this->config->get('chip_automatic_currency_conversion') == '1' AND $this->currency->has( 'MYR' ) ) {
          $order_total = $this->currency->convert($order_total, $currency, 'MYR');
          $currency = 'MYR';
        }

        $params = [
          'success_callback' => $callback_url,
          'success_redirect' => $redirect_url,
          'failure_redirect' => $redirect_url,
          'cancel_redirect'  => $redirect_url,
          'send_receipt'     => $send_rec,
          'creator_agent'    => 'AbanteCart: 1.0.0',
          'reference'        => $order_id,
          // Todo: update to abantecart
          'platform'         => 'web',
          'purchase' => [
            'total_override' => round( $order_total * 100 ),
            'due_strict'     => $this->config->get('chip_due_strict') == '1',
            'timezone'       => $this->config->get('chip_timezone'),
            'currency'       => $currency,
            'products'       => [],
          ],
          'brand_id' => $brand_id,
          'client' => [
            'email'                   => $order_info['email'],
            'phone'                   => substr( $order_info['telephone'], 0, 32 ),
            'full_name'               => substr( $order_info['payment_firstname'] . ' ' . $order_info['payment_lastname'], 0, 128 ),
            'street_address'          => substr( $order_info['payment_address_1'] . ' ' . $order_info['payment_address_2'], 0, 128 ),
            'country'                 => substr( $order_info['payment_iso_code_2'], 0, 2 ),
            'city'                    => substr( $order_info['payment_city'], 0, 128 ),
            'zip_code'                => substr( $order_info['payment_postcode'], 0, 32 ),
            'state'                   => substr( $order_info['payment_zone'], 0, 128 ),
            'shipping_street_address' => substr( $order_info['shipping_address_1'] . ' ' . $order_info['shipping_address_2'], 0, 128 ),
            'shipping_country'        => substr( $order_info['shipping_iso_code_2'], 0, 2 ),
            'shipping_city'           => substr( $order_info['shipping_city'], 0, 128 ),
            'shipping_zip_code'       => substr( $order_info['shipping_postcode'], 0, 32 ),
            'shipping_state'          => substr( $order_info['shipping_zone'], 0, 128 ),
          ],
        ];

        if ( empty( $params['client']['email'] ) ) {
          $params['client']['email'] = $this->config->get('chip_email_fallback');
        }

        // Remove empty key pairs
        foreach ( $params['client'] as $key => $value ) {
          if ( empty( $value ) ) {
            unset( $params['client'][$key] );
          }
        }

        if ( !empty( $order_info['comment'] ) ) {
          $params['purchase']['notes'] = substr( $order_info['comment'], 0, 10000 );
        }

        $order_product_query = $this->db->query(
          "SELECT *
          FROM ".$this->db->table("order_products")."
          WHERE order_id = '".(int) $order_id."'"
        );

        foreach ($order_product_query->rows as $product) {
          $currency = $this->config->get( 'config_currency' );
          $price = $product['price'];
          if ( $this->config->get('chip_automatic_currency_conversion') == '1' AND $this->currency->has( 'MYR' ) ) {
            $price = $this->currency->convert($price, $currency, 'MYR');
            $currency = 'MYR';
          }

          $price = round( $price * 100 );
          
          if ( $price < 0 ) {
            $price = 0;
          }

          $product_name = $product['name'];
          if ( !empty( $product['sku'] ) ) {
            $product_name .= ' | ' . $product['sku'];
          }

          $params['purchase']['products'][] = array(
            'name'     => substr( $product_name, 0, 256 ),
            'price'    => $price,
            'quantity' => $product['quantity']
          );
        }

        if ( $success_redirect == '1' ) {
          unset( $params['success_redirect'] );
        }

        if ( $success_callback == '1' ) {
          unset( $params['success_callback'] );
        }

        if ( $pm_white != '0' ) {
          $payment_method_whitelist = unserialize($pm_white);
          if ( in_array( 'razer_shopeepay', $payment_method_whitelist, true ) && !in_array( 'shopee_pay', $payment_method_whitelist, true ) ) {
            $payment_method_whitelist = array_map(
              function ( $pm ) { return $pm === 'razer_shopeepay' ? 'shopee_pay' : $pm; },
              $payment_method_whitelist
            );
          }
          $params['payment_method_whitelist'] = $this->resolve_payment_method_groups(
            $payment_method_whitelist,
            $currency,
            round( $order_total * 100 )
          );
        }

        $chip = ChipApiCurl::get_instance($secret_key, $brand_id);
        $payment = $chip->create_payment($params);

        if ( array_key_exists('id', $payment) ) {
          $this->model_checkout_order->updatePaymentMethodData($order_id, $payment);

          $payment = array_intersect_key(
            $payment, 
            array_flip(['id', 'checkout_url', 'is_test'])
          );
        }

        $purchase_id_comment_text = $this->language->get('purchase_id_comment', 'chip_chip');
        $purchase_id_comment = sprintf($purchase_id_comment_text, $payment['id']);
        $this->model_checkout_order->addHistory($order_id, $order_status, $purchase_id_comment);

        if ( $payment['is_test'] ) {
          $test_mode_comment_text = $this->language->get('test_mode_comment', 'chip_chip');
          $test_mode_comment = sprintf($test_mode_comment_text, $payment['id']);
          $this->model_checkout_order->addHistory($order_id, $order_status, $test_mode_comment);
        }

        $this->response->addJSONHeader();
        $this->response->setOutput(AJson::encode($payment));
    }

  /**
   * Resolve the configured payment_method_whitelist against the merchant's
   * actual /payment_methods/ response, with preferred-value resolution for
   * the DuitNow QR group (dnqr) and the Shopee Pay group (shopee_pay).
   *
   * Steps:
   *   1. Group expansion: any configured-group member in the whitelist
   *      expands to the full group.
   *   2. Cache key: brand + currency + amount-bucket (round to 100-sen steps).
   *   3. Try cache. On miss, call /payment_methods/ (one call for all groups).
   *   4. Fallback: return expanded whitelist unchanged if the API fails.
   *   5. Intersect with available methods.
   *   6. Priority: dnqr wins over duitnow_qr; shopee_pay wins over razer_shopeepay.
   *   7. Build the final whitelist (original non-group entries + resolved groups).
   *
   * @param array  $whitelist Configured payment_method_whitelist.
   * @param string $currency  Order currency code (e.g. 'MYR').
   * @param int    $amount    Order total in sen (e.g. 12345 = RM 123.45).
   * @return array            Final whitelist to send to CHIP.
   */
  private function resolve_payment_method_groups( array $whitelist, $currency, $amount ) {
    // 1. Group expansion. Determine which configured groups are represented.
    $has_group = array(
      'dnqr' => count( array_intersect( $whitelist, self::DUITNOW_GROUP ) ) > 0,
      'shopee' => count( array_intersect( $whitelist, self::SHOPEE_GROUP ) ) > 0,
    );

    // Short-circuit: a whitelist that intersects neither group must be
    // returned untouched (no API call, no group injection).
    if ( ! $has_group['dnqr'] && ! $has_group['shopee'] ) {
      $this->resolved_dnqr_group   = array();
      $this->resolved_shopee_group = array();
      return $whitelist;
    }

    $expanded = array_values( array_unique(
      array_merge( $whitelist, self::DUITNOW_GROUP, self::SHOPEE_GROUP )
    ) );

    // 2. Cache key: brand + currency + amount-bucket (round to 100-sen steps).
    $brand_id = $this->config->get( 'chip_brand_id' );
    $cache_key = 'chip_pm_' . md5( $brand_id . '|' . $currency . '|' . intval( $amount / 100 ) );

    // 3. Try cache. If hit, use it. If miss, call /payment_methods/ (one call).
    //    AbanteCart ACache exposes pull()/push() (TTL is global, not per-call).
    $available = $this->cache->pull( $cache_key );
    if ( $available === false ) {
      $chip     = ChipApiCurl::get_instance( $this->config->get( 'chip_api_secret' ), $brand_id );
      $response = $chip->payment_methods( $currency, $amount );
      if ( ! is_array( $response ) || ! isset( $response['available_payment_methods'] ) ) {
        // 4a. Fallback: return the expanded whitelist restricted to the groups
        //     the merchant actually selected (no cross-group injection).
        $final = array_values( array_diff( $expanded,
          $has_group['dnqr'] ? array() : self::DUITNOW_GROUP,
          $has_group['shopee'] ? array() : self::SHOPEE_GROUP ) );
        $this->resolved_dnqr_group   = array();
        $this->resolved_shopee_group = array();
        return $final;
      }
      $available = $response['available_payment_methods'];
      $this->cache->push( $cache_key, $available );
    }

    // 5. Intersect: keep only group members the merchant actually has, AND only
    //    for groups the merchant explicitly selected. A merchant who picked
    //    fpx + shopee_pay must NOT get dnqr injected even if the brand has it.
    $resolved_dnqr = $has_group['dnqr']
      ? array_values( array_intersect( self::DUITNOW_GROUP, $available ) )
      : array();
    $resolved_shopee = $has_group['shopee']
      ? array_values( array_intersect( self::SHOPEE_GROUP, $available ) )
      : array();

    // 6. Priority: dnqr wins over duitnow_qr; shopee_pay wins over razer_shopeepay.
    if ( in_array( 'dnqr', $resolved_dnqr, true ) ) {
      $resolved_dnqr = array_values( array_diff( $resolved_dnqr, array( 'duitnow_qr' ) ) );
    }
    if ( in_array( 'shopee_pay', $resolved_shopee, true ) ) {
      $resolved_shopee = array_values( array_diff( $resolved_shopee, array( 'razer_shopeepay' ) ) );
    }

    $this->resolved_dnqr_group   = $resolved_dnqr;
    $this->resolved_shopee_group = $resolved_shopee;

    // 7. Build final whitelist: original entries (with group members stripped)
    //    + resolved dnqr group + resolved shopee group.
    $final = array_values( array_diff( $expanded, self::DUITNOW_GROUP, self::SHOPEE_GROUP ) );
    $final = array_merge( $final, $resolved_dnqr, $resolved_shopee );

    return $final;
  }

  public function redirect_url() {
    if (!$this->request->is_GET()) {
      exit('Only accept GET request');
    }

    $order_id = (int)$this->request->get_or_post('order_id');
    $success_id = $this->config->get('chip_status_success_paid');

    $this->load->model( 'checkout/order' );
    $this->load->model( 'extension/chip' );
    
    $this->model_extension_chip->get_lock($order_id);

    $order_info = $this->model_checkout_order->getOrder($order_id);
    if (!$order_info) {
      return null;
    }

    if (!has_value($order_info['payment_method_data'])) {
      return null;
    }

    if ($order_info['order_status_id'] == $success_id) {
      redirect($this->html->getSecureURL('checkout/finalize'));
    }

    $payment_method_data = unserialize( $order_info['payment_method_data'] );

    $purchase_id = $payment_method_data['id'];
    $chip = ChipApiCurl::get_instance( $this->config->get( 'chip_api_secret' ), '' );
    $payment = $chip->get_payment( $purchase_id );
    $this->model_checkout_order->updatePaymentMethodData($order_id, $payment);

    if ( $payment['status'] == 'paid' ) {
      $purchase_paid_comment_text = $this->language->get('purchase_paid_comment', 'chip_chip');
      $purchase_paid_comment = sprintf($purchase_paid_comment_text, $payment['id']);
      
      $notify_customer = $this->config->get( 'chip_notify_customer_on_success' ) == '1';
      $this->model_checkout_order->update($order_id, $success_id, $purchase_paid_comment, $notify_customer);

      $this->model_extension_chip->release_lock($order_id);

      redirect($this->html->getSecureURL('checkout/finalize'));
    }

    $pKey = $this->session->data['fc']['product_key'];
    redirect($this->html->getSecureURL('checkout/fast_checkout', $pKey ? '&fc=1&product_key='.$pKey : ''));
  }

  public function callback_url() {
    if ($this->request->is_GET()) {
      redirect($this->html->getNonSecureURL('index/home'));
    }

    if ( !isset($_SERVER['HTTP_X_SIGNATURE']) ) {
      $this->webhook_abort( 403, 'No X Signature received from headers' );
    }

    $content = $this->get_webhook_input();
    if ( $content === false || $content === '' ) {
      $this->webhook_abort( 400, 'No input received' );
    }

    // Verify authenticity before decoding or filtering the payload so every
    // callback is subject to the signature check.
    if ( !$this->verify_webhook_signature( $content, $_SERVER['HTTP_X_SIGNATURE'] ) ) {
      $this->webhook_abort( 403, 'Invalid X Signature' );
    }

    $decoded = json_decode( $content );
    if ( json_last_error() !== JSON_ERROR_NONE || !is_object( $decoded ) ) {
      $this->webhook_abort( 400, 'Invalid JSON payload' );
    }

    $webhook = json_decode( $content, true );

    $event_type = isset($webhook['event_type']) ? $webhook['event_type'] : null;

    if (!in_array($event_type, ['purchase.paid'], true)) {
      exit('No supported event type');
    }

    $chip = ChipApiCurl::get_instance( $this->config->get( 'chip_api_secret' ), '' );
    $webhook = $chip->get_payment( $webhook['id'] );

    if ($webhook['status'] != 'paid') {
      exit('Status is not paid');
    }

    $this->load->model( 'checkout/order' );
    $this->load->model( 'extension/chip' );

    $order_id = (int)$webhook['reference'];
    $this->model_extension_chip->get_lock($order_id);
    $order_info = $this->model_checkout_order->getOrder($order_id);
    
    if ($order_info['order_status_id'] == $this->config->get('chip_status_success_paid')) {
      exit;
    }

    $this->model_checkout_order->updatePaymentMethodData($order_id, $webhook);

    if ( $webhook['status'] == 'paid' ) {
      $purchase_paid_comment_text = $this->language->get('purchase_paid_comment', 'chip_chip');
      $purchase_paid_comment = sprintf($purchase_paid_comment_text, $webhook['id']);
      
      $notify_customer = $this->config->get( 'chip_notify_customer_on_success' ) == '1';
      $this->model_checkout_order->update($order_id, $this->config->get('chip_status_success_paid'), $purchase_paid_comment, $notify_customer);

      $this->model_extension_chip->release_lock($order_id);
    }
  }

  /**
   * Read the raw webhook request body.
   */
  protected function get_webhook_input() {
    return file_get_contents('php://input');
  }

  /**
   * Normalise and return the configured webhook public key.
   *
   * The stored key may contain literal "\n" sequences from a double-encoded
   * gateway response; normalise at the point of use so the check cannot fail
   * open (or spuriously reject) because of key formatting.
   */
  protected function get_webhook_public_key() {
    return str_replace(
      array( '\\n', '\\r' ),
      array( "\n", '' ),
      (string) $this->config->get('chip_public_key')
    );
  }

  /**
   * Record a webhook diagnostic message without leaking key material.
   */
  protected function log_webhook_error( $message ) {
    $entry = 'CHIP webhook: ' . $message;

    $log = null;
    if ( isset($this->registry) && is_object($this->registry) && method_exists($this->registry, 'get') ) {
      $log = $this->registry->get('log');
    }

    if ( is_object($log) && method_exists($log, 'write') ) {
      $log->write($entry);
    } else {
      error_log($entry);
    }
  }

  /**
   * Verify the X-Signature header against the raw request body.
   *
   * Returns false for both a merchant-side key configuration problem and an
   * invalid signature; the caller maps both to 403, while key configuration
   * problems are logged distinctly here so administrators can diagnose them.
   */
  protected function verify_webhook_signature( $content, $signature_header ) {
    $public_key = $this->get_webhook_public_key();

    if ( $public_key === '' ) {
      $this->log_webhook_error( 'webhook public key is not configured (chip_public_key is empty); cannot verify X-Signature' );
      return false;
    }

    $pkey = @openssl_pkey_get_public( $public_key );
    if ( $pkey === false ) {
      $this->log_webhook_error( 'stored chip_public_key is not a usable PEM public key; re-save the CHIP settings' );
      return false;
    }

    $signature = base64_decode( (string) $signature_header, true );
    if ( $signature === false || $signature === '' ) {
      return false;
    }

    return openssl_verify( $content, $signature, $pkey, 'sha256WithRSAEncryption' ) === 1;
  }

  /**
   * Terminate webhook processing with the given HTTP status.
   */
  protected function webhook_abort( $status, $message ) {
    $reason = $status === 403 ? 'Forbidden' : ( $status === 400 ? 'Bad Request' : 'Error' );

    if ( function_exists('http_response_code') ) {
      http_response_code($status);
    }
    header( 'HTTP/1.1 ' . $status . ' ' . $reason, true, $status );
    exit($message);
  }
}
