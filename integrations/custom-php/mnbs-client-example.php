<?php
/**
 * Example server-side connector for a custom PHP checkout.
 * Keep the MN Business Integration Secret on your server only.
 */
function mnbs_send_checkout_event($endpoint, $secret, array $event) {
    $body = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'X-MNBS-Timestamp: ' . $timestamp,
            'X-MNBS-Signature: ' . $signature
        )
    ));
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return array('http_status' => $status, 'response' => $response);
}

/*
 * Call this only after the customer has explicitly opted in.
 * Example:
 *
 * mnbs_send_checkout_event(
 *   'https://YOUR-WORDPRESS-SITE.example/wp-json/mnbs/v1/checkout-event',
 *   getenv('MNBS_INTEGRATION_SECRET'),
 *   array(
 *     'event_id' => bin2hex(random_bytes(16)),
 *     'platform' => 'custom_php',
 *     'session_id' => $checkoutSessionId,
 *     'event_type' => 'checkout_updated',
 *     'consent' => true,
 *     'consent_at' => gmdate('Y-m-d H:i:s'),
 *     'customer' => array(
 *       'name' => $customerName,
 *       'phone' => $customerPhone,
 *       'email' => $customerEmail,
 *       'address' => $customerAddress
 *     ),
 *     'items' => $cartItems,
 *     'cart_total' => $cartTotal,
 *     'currency' => 'BDT'
 *   )
 * );
 */
