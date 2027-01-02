<?php

/**
 * Cache das consultas públicas no Cloudflare.
 *
 * A regra no painel deles só guarda o que sai daqui com `s-maxage`. Sem a chave
 * de limpeza configurada nada sai assim, e a API funciona como se não houvesse
 * cache: nunca fica guardado algo que não dê para limpar.
 *
 * Configure em Álbuns → Revalidação do front, ou via constantes:
 *   define('BANDAS_CF_ZONE', 'ID da zona');
 *   define('BANDAS_CF_TOKEN', 'chave com a permissão Limpeza de cache');
 */

const API_EDGE_TTL = DAY_IN_SECONDS;
const API_EDGE_RETRY_OPTION = 'api_edge_retry';
const API_EDGE_RETRY_HOOK = 'api_edge_retry';
const API_EDGE_CODE_OPTION = 'api_edge_code';
/** Pedidos ao site por vez nas novas tentativas: cada um refaz várias páginas. */
const API_EDGE_RETRY_BATCH = 10;

/** @return array{zone: string, token: string}|null */
function api_edge_config() {
  $zone = defined('BANDAS_CF_ZONE') ? BANDAS_CF_ZONE : get_option('bandas_cf_zone', '');
  $token = defined('BANDAS_CF_TOKEN') ? BANDAS_CF_TOKEN : get_option('bandas_cf_token', '');
  return $zone && $token ? ['zone' => (string) $zone, 'token' => (string) $token] : null;
}

/** Endereço das rotas do tema, sem o protocolo, como o Cloudflare pede. */
function api_edge_prefix() {
  return preg_replace('#^https?://#', '', rest_url('api/'));
}

// --- O que pode ser guardado ---

add_filter('rest_post_dispatch', function ($response, $server, $request) {
  if (
    $request->get_method() !== 'GET' ||
    $response->get_status() !== 200 ||
    // Parâmetros também podem vir no corpo, que não faz parte da chave do cache.
    (string) $request->get_body() !== '' ||
    $request->get_header('authorization') ||
    !preg_match('#^/api/(albums|menu|insights|album/[^/]+)$#', $request->get_route()) ||
    !api_edge_config()
  ) {
    return $response;
  }

  $ttl = API_EDGE_TTL;
  // Os números do acervo todo levam a pérola do dia, que troca às 8h.
  if ($request->get_route() === '/api/insights') {
    $ttl = min($ttl, api_pearl_start()->modify('+1 day')->getTimestamp() - time());
  }

  // max-age=0: só o Cloudflare guarda; no navegador não haveria como limpar.
  $response->header('Cache-Control', 'public, max-age=0, s-maxage=' . max(1, $ttl));
  // O navegador pergunta se mudou; se não, o Cloudflare responde 304, sem corpo.
  $response->header('ETag', 'W/"' . md5(wp_json_encode($response->get_data())) . '"');
  return $response;
}, 10, 3);

// --- Limpeza ---

/** O que esta requisição vai limpar e pedir ao site quando terminar. */
function &api_edge_pending() {
  static $pending = ['prefixes' => [], 'revalidate' => []];
  return $pending;
}

/** Marca para limpar: um álbum só, ou tudo. Vários pedidos viram um. */
function api_edge_purge($album_slug = '') {
  $pending = &api_edge_pending();
  // Endereço com "¾" pode estar guardado escrito de mais de um jeito.
  $one = preg_match('/^[a-z0-9-]+$/', $album_slug);
  $pending['prefixes'][] = api_edge_prefix() . ($one ? 'album/' . $album_slug : '');
}

/** O site só pode refazer as páginas depois da limpeza, ou leria o dado antigo. */
function api_edge_queue_revalidate(array $body) {
  $pending = &api_edge_pending();
  $pending['revalidate'][md5(wp_json_encode($body))] = $body;
}

/** @return string 'ok', 'limited' (muitos pedidos seguidos) ou 'error' */
function api_edge_send_purge(array $prefixes) {
  $config = api_edge_config();
  if (!$config || !$prefixes) {
    return 'ok';
  }

  $all = api_edge_prefix();
  $prefixes = array_values(array_unique($prefixes));
  // O plano gratuito aceita até 100 por pedido.
  if (in_array($all, $prefixes, true) || count($prefixes) > 100) {
    $prefixes = [$all];
  }

  $response = wp_remote_post("https://api.cloudflare.com/client/v4/zones/{$config['zone']}/purge_cache", [
    'timeout' => 8,
    'headers' => [
      'Authorization' => 'Bearer ' . $config['token'],
      'Content-Type' => 'application/json',
    ],
    'body' => wp_json_encode(['prefixes' => $prefixes]),
  ]);

  $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
  $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
  if ($status === 200 && !empty($body['success'])) {
    return 'ok';
  }

  error_log('[cloudflare] limpeza falhou: ' . ($status ?: $response->get_error_message()));
  return $status === 429 ? 'limited' : 'error';
}

/** Guarda para tentar de novo o que não deu para fazer agora. */
function api_edge_retry_later(array $prefixes, array $revalidate, $delay) {
  $saved = get_option(API_EDGE_RETRY_OPTION) ?: ['prefixes' => [], 'revalidate' => []];
  update_option(API_EDGE_RETRY_OPTION, [
    'prefixes' => array_values(array_unique([...$saved['prefixes'], ...$prefixes])),
    'revalidate' => $saved['revalidate'] + $revalidate,
  ], false);

  if (!wp_next_scheduled(API_EDGE_RETRY_HOOK)) {
    wp_schedule_single_event(time() + $delay, API_EDGE_RETRY_HOOK);
  }
}

function api_edge_process(array $prefixes, array $revalidate) {
  $result = api_edge_send_purge($prefixes);

  if ($result !== 'ok') {
    api_edge_retry_later($prefixes, $revalidate, $result === 'limited' ? MINUTE_IN_SECONDS : 10 * MINUTE_IN_SECONDS);
    // Importação grande passa do limite: espera a limpeza. Com outro erro (chave
    // trocada, por exemplo) o site é avisado assim mesmo, para não parar no tempo.
    if ($result === 'limited') {
      return;
    }
  } elseif ($prefixes && $revalidate && api_edge_config()) {
    // A limpeza leva um instante para chegar a todos os servidores.
    usleep(500000);
  }

  foreach ($revalidate as $body) {
    bandas_send_frontend_revalidate($body);
  }
}

add_action(API_EDGE_RETRY_HOOK, function () {
  $saved = get_option(API_EDGE_RETRY_OPTION);
  delete_option(API_EDGE_RETRY_OPTION);
  if (!is_array($saved)) {
    return;
  }

  $now = array_slice($saved['revalidate'], 0, API_EDGE_RETRY_BATCH, true);
  $later = array_diff_key($saved['revalidate'], $now);
  api_edge_process($saved['prefixes'], $now);
  if ($later) {
    api_edge_retry_later([], $later, MINUTE_IN_SECONDS);
  }
});

/** Muda quando uma versão nova do tema vai ao ar: a resposta pode ter mudado. */
function api_edge_code_version() {
  $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator(get_template_directory(), FilesystemIterator::SKIP_DOTS),
    fn($file) => $file->isDir() ? $file->getFilename()[0] !== '.' : $file->getExtension() === 'php'
  ));
  $versions = [];
  foreach ($files as $file) {
    $versions[] = $file->getPathname() . $file->getMTime() . $file->getSize();
  }
  sort($versions);
  return md5(implode('|', $versions));
}

add_action('shutdown', function () {
  if (api_edge_config()) {
    $code = api_edge_code_version();
    if (get_option(API_EDGE_CODE_OPTION) !== $code) {
      update_option(API_EDGE_CODE_OPTION, $code, true);
      api_edge_purge();
    }
  }

  $pending = &api_edge_pending();
  if (!$pending['prefixes'] && !$pending['revalidate']) {
    return;
  }

  // Quem salvou recebe a resposta já, sem esperar o Cloudflare.
  if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
  } elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
  }

  api_edge_process($pending['prefixes'], $pending['revalidate']);
  $pending = ['prefixes' => [], 'revalidate' => []];
}, 100);

// --- O que muda as respostas ---

/** Tipos que aparecem nas respostas; `page` é o texto da home. */
const API_EDGE_POST_TYPES = ['album', 'person', 'page'];

add_action('transition_post_status', function ($new_status, $old_status, $post) {
  if (in_array($post->post_type, API_EDGE_POST_TYPES, true) && in_array('publish', [$new_status, $old_status], true)) {
    api_edge_purge();
  }
}, 10, 3);

add_action('deleted_post', function ($post_id, $post) {
  if (in_array($post->post_type, API_EDGE_POST_TYPES, true) && $post->post_status === 'publish') {
    api_edge_purge();
  }
}, 10, 2);

foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
  add_action($hook, function ($meta_id, $post_id, $meta_key) {
    $post = get_post($post_id);
    if (!$post || str_starts_with($meta_key, '_edit_')) {
      return;
    }
    $listed = in_array($post->post_type, API_EDGE_POST_TYPES, true) && $post->post_status === 'publish';
    // Capa com um tamanho novo.
    $image = in_array($meta_key, ['_wp_attachment_metadata', '_wp_attached_file', API_WEBP_META], true);
    if ($listed || $image) {
      api_edge_purge();
    }
  }, 10, 3);
}

add_action('set_object_terms', function ($object_id) {
  if (get_post_type($object_id) === 'album' && get_post_status($object_id) === 'publish') {
    api_edge_purge();
  }
});

foreach (['edited_genre', 'edited_country', 'delete_genre', 'delete_country', 'added_term_meta', 'updated_term_meta', 'deleted_term_meta'] as $hook) {
  add_action($hook, function () {
    api_edge_purge();
  });
}

// O álbum mostra o nome de quem cadastrou.
add_action('profile_update', function ($user_id, $old) {
  if (get_userdata($user_id)->display_name !== $old->display_name && count_user_posts($user_id, 'album', true)) {
    api_edge_purge();
  }
}, 10, 2);

// As notas de uma conta excluída saem da média.
add_action('deleted_user', function () {
  api_edge_purge();
});

// --- Botão no painel ---

add_action('admin_post_bandas_cf_purge', function () {
  if (!current_user_can('manage_options')) {
    wp_die('Sem permissão.', 403);
  }
  check_admin_referer('bandas_cf_purge');
  $result = api_edge_config() ? api_edge_send_purge([api_edge_prefix()]) : 'off';
  wp_safe_redirect(admin_url('edit.php?post_type=album&page=bandas-revalidate&cf=' . $result));
  exit;
});

add_action('admin_init', function () {
  foreach (['bandas_cf_zone', 'bandas_cf_token'] as $option) {
    register_setting('bandas_cloudflare', $option, [
      'type' => 'string',
      'sanitize_callback' => 'sanitize_text_field',
      'default' => '',
    ]);
  }
});

function api_edge_render_settings() {
  $messages = [
    'ok' => ['success', 'Cache limpo.'],
    'limited' => ['warning', 'Muitas limpezas seguidas. Espere um minuto e tente de novo.'],
    'error' => ['error', 'O Cloudflare recusou a limpeza. Confira o ID da zona e a chave.'],
    'off' => ['error', 'Preencha e salve o ID da zona e a chave antes de limpar.'],
  ];
  $message = $messages[sanitize_key($_GET['cf'] ?? '')] ?? null;
  $locked = defined('BANDAS_CF_ZONE') && defined('BANDAS_CF_TOKEN');
  ?>
  <h2>Cache no Cloudflare</h2>
  <?php if ($message): ?>
    <div class="notice notice-<?php echo esc_attr($message[0]); ?>"><p><?php echo esc_html($message[1]); ?></p></div>
  <?php endif; ?>
  <p>
    Com os dois campos preenchidos, as consultas públicas ficam guardadas no Cloudflare
    por até 24 horas e são limpas sozinhas quando um álbum, gênero ou país muda.
    Para desligar o cache, limpe-o no botão abaixo e depois apague a chave.
  </p>
  <?php if ($locked): ?>
    <p>Configurado pelas constantes <code>BANDAS_CF_ZONE</code> e <code>BANDAS_CF_TOKEN</code>.</p>
  <?php else: ?>
    <form method="post" action="options.php">
      <?php settings_fields('bandas_cloudflare'); ?>
      <table class="form-table" role="presentation">
        <tr>
          <th scope="row"><label for="bandas_cf_zone">ID da zona</label></th>
          <td><input type="text" class="regular-text" id="bandas_cf_zone" name="bandas_cf_zone"
            value="<?php echo esc_attr(get_option('bandas_cf_zone', '')); ?>" autocomplete="off"></td>
        </tr>
        <tr>
          <th scope="row"><label for="bandas_cf_token">Chave de limpeza</label></th>
          <td><input type="password" class="regular-text" id="bandas_cf_token" name="bandas_cf_token"
            value="<?php echo esc_attr(get_option('bandas_cf_token', '')); ?>" autocomplete="new-password"></td>
        </tr>
      </table>
      <?php submit_button('Salvar Cloudflare'); ?>
    </form>
  <?php endif; ?>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <input type="hidden" name="action" value="bandas_cf_purge">
    <?php wp_nonce_field('bandas_cf_purge'); ?>
    <?php submit_button('Limpar cache agora', 'secondary'); ?>
  </form>
  <?php
}
