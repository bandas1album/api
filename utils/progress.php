<?php

/**
 * Notas dos álbuns e tempo ouvido de cada pessoa.
 *
 * Em tabelas próprias, e não em metas: a média cruza pessoas, e o tempo é
 * somado direto no banco, sem perder nada se dois aparelhos mandarem juntos.
 */

const API_PROGRESS_DB_VERSION = '1';

/** Faixa ouvida: metade dela ou 4 minutos, o que vier antes. */
const API_HEARD_RATIO = 0.5;
const API_HEARD_MAX_SECONDS = 240;
/** Sem a duração no cadastro. */
const API_HEARD_DEFAULT_SECONDS = 60;
/** Parte do álbum que basta para ele contar como ouvido: há faixas sem vídeo. */
const API_ALBUM_HEARD_RATIO = 0.8;
/** Vídeo com o álbum inteiro, sem minutagem para dividir em faixas. */
const API_WHOLE_ALBUM = -1;
/** Menos que isto foi só uma espiada: não entra na lista de começados. */
const API_STARTED_SECONDS = 30;

function api_ratings_table() {
  global $wpdb;
  return $wpdb->prefix . 'album_ratings';
}

function api_listening_table() {
  global $wpdb;
  return $wpdb->prefix . 'album_listening';
}

add_action('init', function () {
  if (get_option('api_progress_db_version') === API_PROGRESS_DB_VERSION) {
    return;
  }
  global $wpdb;
  require_once ABSPATH . 'wp-admin/includes/upgrade.php';
  $charset = $wpdb->get_charset_collate();
  dbDelta('CREATE TABLE ' . api_ratings_table() . " (
    user_id bigint(20) unsigned NOT NULL,
    album_id bigint(20) unsigned NOT NULL,
    rating tinyint(3) unsigned NOT NULL,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (user_id,album_id),
    KEY album_id (album_id)
  ) $charset;");
  dbDelta('CREATE TABLE ' . api_listening_table() . " (
    user_id bigint(20) unsigned NOT NULL,
    album_id bigint(20) unsigned NOT NULL,
    track smallint(6) NOT NULL,
    seconds int(10) unsigned NOT NULL DEFAULT 0,
    heard tinyint(1) NOT NULL DEFAULT 0,
    updated_at datetime NOT NULL,
    PRIMARY KEY  (user_id,album_id,track),
    KEY album_id (album_id)
  ) $charset;");
  update_option('api_progress_db_version', API_PROGRESS_DB_VERSION);
});

/** @return array{average: float, count: int}|null Null enquanto ninguém avaliou. */
function api_album_rating($album_id) {
  global $wpdb;
  $row = $wpdb->get_row($wpdb->prepare(
    'SELECT COUNT(*) AS total, AVG(rating) AS average FROM ' . api_ratings_table() . ' WHERE album_id = %d',
    $album_id
  ));
  if (!$row || !(int) $row->total) {
    return null;
  }
  return ['average' => round((float) $row->average, 1), 'count' => (int) $row->total];
}

/**
 * Notas que estas pessoas deram ao álbum.
 *
 * @param int[] $user_ids
 * @return array<int, int> Nota por pessoa.
 */
function api_album_ratings_by($album_id, array $user_ids) {
  global $wpdb;
  $user_ids = array_unique(array_filter(array_map('absint', $user_ids)));
  if (!$user_ids) {
    return [];
  }
  $in = implode(',', $user_ids);
  $rows = $wpdb->get_results($wpdb->prepare(
    'SELECT user_id, rating FROM ' . api_ratings_table() . " WHERE album_id = %d AND user_id IN ($in)",
    $album_id
  ));
  return array_map('intval', array_column($rows, 'rating', 'user_id'));
}

/** Faixas que a pessoa já ouviu, pela posição na lista. */
function api_album_heard_tracks($user_id, $album_id) {
  global $wpdb;
  return array_map('intval', $wpdb->get_col($wpdb->prepare(
    'SELECT track FROM ' . api_listening_table() . ' WHERE user_id = %d AND album_id = %d AND heard = 1 AND track >= 0 ORDER BY track',
    $user_id,
    $album_id
  )));
}

/** "3:45" ou "1:02:03" em segundos; 0 quando não dá para ler. */
function api_duration_seconds($value) {
  $value = trim((string) $value);
  if (!preg_match('/^\d+(:\d{1,2}){1,2}$/', $value)) {
    return 0;
  }
  return array_reduce(explode(':', $value), function ($total, $part) {
    return $total * 60 + (int) $part;
  }, 0);
}

/** Segundos tocados para a faixa contar como ouvida. */
function api_heard_threshold($length) {
  return $length > 0
    ? max(1, (int) min(API_HEARD_MAX_SECONDS, ceil($length * API_HEARD_RATIO)))
    : API_HEARD_DEFAULT_SECONDS;
}

/** Resumo do perfil. */
function api_user_progress($user_id) {
  global $wpdb;
  $listening = $wpdb->get_row($wpdb->prepare(
    'SELECT COALESCE(SUM(seconds), 0) AS seconds, COALESCE(SUM(heard = 1 AND track >= 0), 0) AS tracks FROM ' . api_listening_table() . ' WHERE user_id = %d',
    $user_id
  ));
  return [
    'seconds' => (int) ($listening->seconds ?? 0),
    'tracks' => (int) ($listening->tracks ?? 0),
    'rated' => count(api_user_rated_albums($user_id)),
    'started' => count(api_user_started_albums($user_id)),
    'catalog' => (int) wp_count_posts('album')->publish,
  ];
}

/** @return array<int, int> Nota por álbum, da mais recente para a mais antiga. */
function api_user_rated_albums($user_id) {
  global $wpdb;
  $rows = $wpdb->get_results($wpdb->prepare(
    'SELECT r.album_id, r.rating FROM ' . api_ratings_table() . " r
     INNER JOIN {$wpdb->posts} p ON p.ID = r.album_id AND p.post_status = 'publish'
     WHERE r.user_id = %d ORDER BY r.updated_at DESC, r.album_id DESC",
    $user_id
  ));
  return array_map('intval', array_column($rows, 'rating', 'album_id'));
}

/** @return array<int, int> Faixas ouvidas por álbum começado e ainda não marcado como ouvido. */
function api_user_started_albums($user_id) {
  global $wpdb;
  $rows = $wpdb->get_results($wpdb->prepare(
    'SELECT l.album_id, SUM(l.heard = 1 AND l.track >= 0) AS heard FROM ' . api_listening_table() . " l
     INNER JOIN {$wpdb->posts} p ON p.ID = l.album_id AND p.post_status = 'publish'
     WHERE l.user_id = %d GROUP BY l.album_id HAVING SUM(l.seconds) >= %d
     ORDER BY MAX(l.updated_at) DESC, l.album_id DESC",
    $user_id,
    API_STARTED_SECONDS
  ));
  $listened = get_user_meta($user_id, 'listened_albums', true);
  $listened = is_array($listened) ? array_map('absint', $listened) : [];
  return array_diff_key(array_map('intval', array_column($rows, 'heard', 'album_id')), array_flip($listened));
}

// Conta excluída, por aqui ou pelo painel: as notas saem da média dos álbuns.
add_action('deleted_user', function ($user_id) {
  global $wpdb;
  $albums = $wpdb->get_col($wpdb->prepare('SELECT album_id FROM ' . api_ratings_table() . ' WHERE user_id = %d', $user_id));
  $wpdb->delete(api_ratings_table(), ['user_id' => $user_id], ['%d']);
  $wpdb->delete(api_listening_table(), ['user_id' => $user_id], ['%d']);
  // Em grupos, para cada pedido caber no tempo limite do site.
  foreach (array_chunk($albums, 20) as $chunk) {
    $paths = array_map(function ($id) {
      return '/album/' . get_post_field('post_name', $id);
    }, $chunk);
    bandas_request_frontend_revalidate((int) $chunk[0], $paths);
  }
});

add_action('deleted_post', function ($post_id, $post) {
  if ($post instanceof WP_Post && $post->post_type === 'album') {
    global $wpdb;
    $wpdb->delete(api_ratings_table(), ['album_id' => $post_id], ['%d']);
    $wpdb->delete(api_listening_table(), ['album_id' => $post_id], ['%d']);
  }
}, 10, 2);
