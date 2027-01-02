<?php

function api_get_pearl_response() {
  $pearl = api_get_pearl();
  return $pearl
    ? rest_ensure_response(['data' => $pearl])
    : new WP_Error('error', api_text('Nenhum álbum encontrado.', 'No albums found.'), ['status' => 404]);
}

/** Chave pública que o navegador usa para se inscrever. */
function api_get_push_key() {
  $keys = api_push_keys();
  return $keys
    ? rest_ensure_response(['data' => ['key' => $keys['public']]])
    : new WP_Error('error', api_text('Não deu para ativar agora.', 'This could not be turned on right now.'), ['status' => 500]);
}

function api_post_push_subscription($request) {
  global $wpdb;

  $endpoint = $request['endpoint'] ?? '';
  if (!api_push_is_valid_endpoint($endpoint)) {
    return new WP_Error('error', api_text('Inscrição inválida.', 'Invalid subscription.'), ['status' => 400]);
  }

  $saved = $wpdb->query($wpdb->prepare(
    'INSERT IGNORE INTO ' . api_push_table() . ' (endpoint_hash, endpoint, created_at) VALUES (%s, %s, %s)',
    hash('sha256', $endpoint),
    $endpoint,
    gmdate('Y-m-d H:i:s')
  ));
  return $saved === false
    ? new WP_Error('error', api_text('Não deu para ativar agora.', 'This could not be turned on right now.'), ['status' => 500])
    : rest_ensure_response(['data' => ['active' => true]]);
}

/** O endereço é secreto do navegador: quem o tem é quem se inscreveu. */
function api_delete_push_subscription($request) {
  global $wpdb;
  $wpdb->delete(api_push_table(), ['endpoint_hash' => hash('sha256', (string) ($request['endpoint'] ?? ''))]);
  return rest_ensure_response(['data' => ['active' => false]]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/pearl', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_get_pearl_response',
    'permission_callback' => 'api_permission_public',
  ]);

  register_rest_route('api', '/push', [
    [
      'methods' => WP_REST_Server::READABLE,
      'callback' => 'api_get_push_key',
      'permission_callback' => 'api_permission_public',
    ],
    [
      'methods' => WP_REST_Server::CREATABLE,
      'callback' => 'api_post_push_subscription',
      'permission_callback' => 'api_permission_rate_limited_public',
    ],
    [
      'methods' => WP_REST_Server::DELETABLE,
      'callback' => 'api_delete_push_subscription',
      'permission_callback' => 'api_permission_rate_limited_public',
    ],
  ]);

  // Aberta porque só envia uma vez por dia, a partir das 8h.
  register_rest_route('api', '/push/send', [
    'methods' => WP_REST_Server::CREATABLE,
    'callback' => function () {
      $result = api_push_send_pearl();
      return rest_ensure_response(['data' => ['ran' => $result !== null]]);
    },
    'permission_callback' => 'api_permission_rate_limited_public',
  ]);
});
