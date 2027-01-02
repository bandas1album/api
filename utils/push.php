<?php

/**
 * Notificação da pérola do dia (Web Push).
 *
 * O aviso vai sem conteúdo: ao recebê-lo, o navegador busca a pérola em
 * /api/pearl. Assim não é preciso cifrar mensagens, só assinar o envio com a
 * chave do site (VAPID), criada na primeira vez e guardada nas opções.
 */
const API_PUSH_KEYS_OPTION = 'api_push_keys';
const API_PUSH_SENT_OPTION = 'api_push_sent_day';
const API_PUSH_HOOK = 'api_push_send_pearl';

/** Serviços de notificação dos navegadores. Sem isto, o site faria pedidos a qualquer endereço. */
const API_PUSH_HOSTS = [
  'fcm.googleapis.com',
  'updates.push.services.mozilla.com',
  'web.push.apple.com',
];
const API_PUSH_HOST_SUFFIXES = ['.push.apple.com', '.notify.windows.com'];

function api_push_table() {
  global $wpdb;
  return $wpdb->prefix . 'push_subscriptions';
}

add_action('init', function () {
  if (get_option('api_push_db_version') !== '1') {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . api_push_table() . " (
      id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      endpoint_hash char(64) NOT NULL,
      endpoint text NOT NULL,
      created_at datetime NOT NULL,
      PRIMARY KEY  (id),
      UNIQUE KEY endpoint_hash (endpoint_hash)
    ) {$wpdb->get_charset_collate()};");
    update_option('api_push_db_version', '1');
  }

  if (!wp_next_scheduled(API_PUSH_HOOK)) {
    wp_schedule_event(api_pearl_start()->modify('+1 day')->getTimestamp(), 'daily', API_PUSH_HOOK);
  }
});

function api_push_base64($bytes) {
  return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** @return array{private:string,public:string}|null */
function api_push_keys() {
  $keys = get_option(API_PUSH_KEYS_OPTION);
  if (is_array($keys) && !empty($keys['private']) && !empty($keys['public'])) {
    return $keys;
  }

  $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  if (!$key || !openssl_pkey_export($key, $private)) {
    return null;
  }
  $ec = openssl_pkey_get_details($key)['ec'];
  $keys = [
    'private' => $private,
    'public' => api_push_base64("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)),
  ];

  // Se outro acesso criou antes, vale a dele: trocar a chave invalida as inscrições.
  return add_option(API_PUSH_KEYS_OPTION, $keys, '', false) ? $keys : get_option(API_PUSH_KEYS_OPTION);
}

/** Assinatura ES256 no formato do JWT: o OpenSSL devolve em DER. */
function api_push_sign($data, $private) {
  if (!openssl_sign($data, $der, $private, OPENSSL_ALGO_SHA256)) {
    return null;
  }

  $offset = 2;
  $signature = '';
  for ($i = 0; $i < 2; $i++) {
    $length = ord($der[$offset + 1]);
    $signature .= str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
    $offset += 2 + $length;
  }
  return $signature;
}

function api_push_authorization($endpoint, array $keys) {
  $parts = wp_parse_url($endpoint);
  $token = api_push_base64(wp_json_encode(['typ' => 'JWT', 'alg' => 'ES256']))
    . '.' . api_push_base64(wp_json_encode([
      'aud' => $parts['scheme'] . '://' . $parts['host'],
      'exp' => time() + 12 * HOUR_IN_SECONDS,
      'sub' => home_url(),
    ], JSON_UNESCAPED_SLASHES));
  $signature = api_push_sign($token, $keys['private']);

  return $signature ? 'vapid t=' . $token . '.' . api_push_base64($signature) . ', k=' . $keys['public'] : null;
}

function api_push_is_valid_endpoint($endpoint) {
  if (!is_string($endpoint) || strlen($endpoint) > 1000 || !wp_http_validate_url($endpoint)) {
    return false;
  }
  $parts = wp_parse_url($endpoint);
  $host = strtolower($parts['host'] ?? '');
  if (($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user'])) {
    return false;
  }
  if (in_array($host, API_PUSH_HOSTS, true)) {
    return true;
  }
  foreach (API_PUSH_HOST_SUFFIXES as $suffix) {
    if (str_ends_with($host, $suffix)) {
      return true;
    }
  }
  return false;
}

/** Avisa os endereços e apaga os que não existem mais. @return array{sent:int,removed:int,failed:int} */
function api_push_deliver(array $endpoints, $ttl) {
  global $wpdb;

  $result = ['sent' => 0, 'removed' => 0, 'failed' => 0];
  $keys = api_push_keys();
  if (!$keys) {
    return $result;
  }

  $authorizations = [];
  foreach (array_chunk($endpoints, 50) as $chunk) {
    $requests = [];
    foreach ($chunk as $endpoint) {
      $host = wp_parse_url($endpoint, PHP_URL_HOST);
      $authorizations[$host] ??= api_push_authorization($endpoint, $keys);
      $requests[$endpoint] = [
        'url' => $endpoint,
        'type' => 'POST',
        'headers' => [
          'Authorization' => $authorizations[$host],
          'TTL' => (string) $ttl,
          'Topic' => 'pearl',
          'Content-Length' => '0',
        ],
      ];
    }

    $responses = \WpOrg\Requests\Requests::request_multiple($requests, [
      'timeout' => 10,
      'follow_redirects' => false,
      'verify' => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
    ]);
    foreach ($responses as $endpoint => $response) {
      $status = $response instanceof \WpOrg\Requests\Response ? (int) $response->status_code : 0;
      if ($status >= 200 && $status < 300) {
        $result['sent']++;
      } elseif ($status === 404 || $status === 410) {
        $wpdb->delete(api_push_table(), ['endpoint_hash' => hash('sha256', $endpoint)]);
        $result['removed']++;
      } else {
        $result['failed']++;
      }
    }
  }
  return $result;
}

/**
 * Avisa da pérola de hoje, uma vez por dia. Pode ser chamada à vontade: o
 * agendamento do WordPress depende de visitas, então o site também chama.
 */
function api_push_send_pearl() {
  global $wpdb;

  $start = api_pearl_start();
  $until = $start->modify('+1 day')->getTimestamp();
  // À noite já não vale avisar.
  if (time() - $start->getTimestamp() > 12 * HOUR_IN_SECONDS) {
    return null;
  }

  // Só quem gravar o dia primeiro envia (o MySQL diz se a linha mudou).
  $claimed = $wpdb->query($wpdb->prepare(
    "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
     ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
    API_PUSH_SENT_OPTION,
    $start->format('Y-m-d')
  ));
  if (!$claimed || !api_get_pearl()) {
    return null;
  }

  // Quem ativou depois das 8h já viu a pérola de hoje.
  $endpoints = $wpdb->get_col($wpdb->prepare(
    'SELECT endpoint FROM ' . api_push_table() . ' WHERE created_at < %s',
    gmdate('Y-m-d H:i:s', $start->getTimestamp())
  ));
  return api_push_deliver($endpoints, max(60, $until - time()));
}
add_action(API_PUSH_HOOK, 'api_push_send_pearl');
