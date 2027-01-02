<?php

/**
 * Security helpers and WordPress hardening for the API theme.
 */

if (!defined('B1A_FRONTEND_URL')) {
  define('B1A_FRONTEND_URL', 'https://bandas1album.com.br');
}

/**
 * Allowed CORS origins for the public SPA.
 */
function api_allowed_origins() {
  $origins = [
    'https://bandas1album.com.br',
    'https://www.bandas1album.com.br',
    'http://localhost:3000',
    'http://127.0.0.1:3000',
  ];

  /**
   * @param string[] $origins
   */
  return apply_filters('api_allowed_origins', $origins);
}

/** Faixas do Cloudflare: https://www.cloudflare.com/ips (conferidas em 2027-01-02). */
const API_CLOUDFLARE_RANGES = [
  '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
  '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
  '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
  '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
  '2a06:98c0::/29', '2c0f:f248::/32',
];

function api_ip_in_range($ip, $range) {
  [$network, $bits] = explode('/', $range);
  $ip = inet_pton($ip);
  $network = inet_pton($network);
  if ($ip === false || strlen($ip) !== strlen($network)) {
    return false;
  }
  $bytes = intdiv((int) $bits, 8);
  $mask = 0xff << (8 - (int) $bits % 8) & 0xff;
  return substr($ip, 0, $bytes) === substr($network, 0, $bytes)
    && (!$mask || (ord($ip[$bytes]) & $mask) === (ord($network[$bytes]) & $mask));
}

/**
 * IP de quem fez o pedido. Se a conexão vem do Cloudflare, é o que ele informa;
 * senão todos dividiriam o mesmo limite. De outra origem, o cabeçalho pode ser
 * inventado e é ignorado.
 */
function api_client_ip() {
  $ip = $_SERVER['REMOTE_ADDR'] ?? '';
  $visitor = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
  if (filter_var($ip, FILTER_VALIDATE_IP) && filter_var($visitor, FILTER_VALIDATE_IP)) {
    foreach (API_CLOUDFLARE_RANGES as $range) {
      if (api_ip_in_range($ip, $range)) {
        return $visitor;
      }
    }
  }
  return $ip ?: '0.0.0.0';
}

/**
 * Simple IP + bucket rate limit using transients.
 *
 * @return true|WP_Error
 */
function api_rate_limit($bucket, $max = 5, $window = 900) {
  return api_rate_limit_key($bucket . '|' . api_client_ip(), $max, $window);
}

/**
 * @return true|WP_Error
 */
function api_rate_limit_key($id, $max, $window) {
  $key = 'api_rl_' . md5($id);
  $count = (int) get_transient($key);

  if ($count >= $max) {
    return new WP_Error(
      'rate_limited',
      api_text('Muitas tentativas. Tente novamente mais tarde.', 'Too many attempts. Try again later.'),
      ['status' => 429]
    );
  }

  set_transient($key, $count + 1, $window);
  return true;
}

function api_permission_public() {
  return true;
}

function api_permission_logged_in() {
  return is_user_logged_in();
}

/**
 * Envio de álbum: exige login e limita uploads (o cadastro de usuários é aberto).
 */
function api_permission_album_submit() {
  if (!is_user_logged_in()) {
    return false;
  }

  return api_rate_limit('album_submit', 10, HOUR_IN_SECONDS);
}

function api_permission_rate_limited_public($request) {
  $route = $request instanceof WP_REST_Request ? $request->get_route() : 'public';
  $limit = api_rate_limit('route_' . $route, 30, 60);

  if (is_wp_error($limit)) {
    return $limit;
  }

  return true;
}

function api_permission_auth_sensitive($request) {
  $route = $request instanceof WP_REST_Request ? $request->get_route() : 'auth';
  $limit = api_rate_limit('auth_' . $route, 5, 900);

  if (is_wp_error($limit)) {
    return $limit;
  }

  return true;
}

function api_sanitize_pagination($request, $default_per_page = 10, $max_per_page = 50) {
  return [
    'page' => max(1, absint($request['page'] ?? 1)),
    'per_page' => min($max_per_page, max(1, absint($request['per_page'] ?? $default_per_page))),
  ];
}

function api_sanitize_orderby($value, $allowed = ['date', 'title', 'modified']) {
  $value = sanitize_key((string) $value);
  return in_array($value, $allowed, true) ? $value : 'date';
}

function api_sanitize_order($value) {
  return strtoupper((string) $value) === 'ASC' ? 'ASC' : 'DESC';
}

// --- Hardening ---

add_filter('xmlrpc_enabled', '__return_false');

add_filter('wp_headers', function ($headers) {
  unset($headers['X-Pingback']);
  return $headers;
});

remove_action('wp_head', 'wp_generator');
remove_action('wp_head', 'rsd_link');
remove_action('wp_head', 'wlwmanifest_link');

add_filter('rest_endpoints', function ($endpoints) {
  foreach (array_keys($endpoints) as $route) {
    // Comentários só pelas rotas do tema, que têm limite e validação.
    if (preg_match('#^/wp/v2/(users|comments)#', $route)) {
      unset($endpoints[$route]);
    }
  }
  return $endpoints;
});

add_action('rest_api_init', function () {
  remove_filter('rest_pre_serve_request', 'rest_send_cors_headers');

  add_filter('rest_pre_serve_request', function ($value) {
    $origin = get_http_origin();
    $allowed = api_allowed_origins();

    if ($origin && in_array($origin, $allowed, true)) {
      header('Access-Control-Allow-Origin: ' . $origin);
      header('Access-Control-Allow-Credentials: true');
      header('Access-Control-Allow-Methods: OPTIONS, GET, POST, PUT, PATCH, DELETE');
      header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce');
      header('Vary: Origin', false);
    }

    return $value;
  });
}, 15);

add_filter('upload_mimes', function ($mimes) {
  if (defined('REST_REQUEST') && REST_REQUEST) {
    return [
      'jpg|jpeg|jpe' => 'image/jpeg',
      'png' => 'image/png',
      'webp' => 'image/webp',
      'gif' => 'image/gif',
    ];
  }
  return $mimes;
});

/**
 * Rate-limit JWT login (plugin route is otherwise unrestricted).
 */
add_filter('rest_pre_dispatch', function ($result, $server, $request) {
  if ($result !== null) {
    return $result;
  }

  if (
    $request->get_method() === 'POST' &&
    $request->get_route() === '/jwt-auth/v1/token'
  ) {
    $limit = api_rate_limit('jwt_token', 5, 900);
    if (is_wp_error($limit)) {
      return $limit;
    }
  }

  return $result;
}, 10, 3);
