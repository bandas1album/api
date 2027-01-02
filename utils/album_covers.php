<?php

/**
 * Resolve cover URLs for many albums without per-row attachment queries.
 *
 * @param int[] $post_ids
 * @return array<int, string|null> map post_id => url
 */
function api_album_cover_urls(array $post_ids, $size = 'thumbnail') {
  $post_ids = array_values(array_filter(array_map('absint', $post_ids)));
  if (!$post_ids) {
    return [];
  }

  update_meta_cache('post', $post_ids);

  $attachment_by_post = [];
  $attachment_ids = [];

  foreach ($post_ids as $post_id) {
    $cover = (int) get_post_meta($post_id, 'cover', true);
    if ($cover > 0) {
      $attachment_by_post[$post_id] = $cover;
      $attachment_ids[] = $cover;
    }
  }

  if ($attachment_ids) {
    _prime_post_caches(array_values(array_unique($attachment_ids)), false, true);
  }

  $urls = [];
  foreach ($post_ids as $post_id) {
    $attachment_id = $attachment_by_post[$post_id] ?? 0;
    if (!$attachment_id) {
      $urls[$post_id] = null;
      continue;
    }
    $src = wp_get_attachment_image_src($attachment_id, $size);
    $urls[$post_id] = is_array($src) ? $src[0] : null;
  }

  return $urls;
}

/** Capa de 400px para telas de alta densidade (srcset no front). */
const API_COVER_CARD_SIZE = 'album-card';

add_action('after_setup_theme', function () {
  add_image_size(API_COVER_CARD_SIZE, 400, 400, true);
});

/**
 * URL da capa de 400px, ou null se ela ainda não foi gerada. Não usa o fallback
 * do WordPress, que devolveria o arquivo original (bem mais pesado).
 */
function api_album_card_cover_url($post_id) {
  $attachment_id = (int) get_post_meta($post_id, 'cover', true);
  if ($attachment_id <= 0) {
    return null;
  }

  $src = image_get_intermediate_size($attachment_id, API_COVER_CARD_SIZE);
  return !empty($src['url']) ? $src['url'] : null;
}

/**
 * Gera a capa de 400px dos álbuns já cadastrados, em lotes pequenos via WP-Cron.
 * Uploads novos já ganham esse tamanho automaticamente.
 */
add_action('init', function () {
  if (get_option('api_cover_card_backfilled') || wp_next_scheduled('api_cover_card_backfill')) {
    return;
  }
  wp_schedule_single_event(time() + 30, 'api_cover_card_backfill');
}, 30);

add_action('api_cover_card_backfill', function () {
  global $wpdb;

  require_once ABSPATH . 'wp-admin/includes/image.php';

  $last_id = (int) get_option('api_cover_card_last_id', 0);
  $post_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT ID FROM {$wpdb->posts}
     WHERE post_type = 'album' AND post_status NOT IN ('trash', 'auto-draft') AND ID > %d
     ORDER BY ID ASC LIMIT 10",
    $last_id
  ));

  if (!$post_ids) {
    update_option('api_cover_card_backfilled', 1, true);
    delete_option('api_cover_card_last_id');
    return;
  }

  foreach ($post_ids as $post_id) {
    // Avança antes de processar: um arquivo problemático não trava a fila.
    update_option('api_cover_card_last_id', (int) $post_id, false);

    $attachment_id = (int) get_post_meta($post_id, 'cover', true);
    if ($attachment_id > 0 && !image_get_intermediate_size($attachment_id, API_COVER_CARD_SIZE)) {
      wp_update_image_subsizes($attachment_id);
    }
  }
});

/**
 * O mínimo para tocar o álbum direto da capa. Vai junto na listagem porque, no
 * celular, o vídeo só começa se abrir no mesmo instante do toque.
 *
 * @return array Vazio quando o álbum não tem vídeo.
 */
function api_album_list_playback($post_id) {
  $links = json_decode((string) get_post_meta($post_id, 'links', true), true);
  $link = fn($key) => is_array($links) ? trim((string) ($links[$key] ?? '')) : '';
  $youtube = $link('youtube');

  $tracks = array_map(function ($track) {
    return array_filter([
      'name' => $track['name'],
      'duration' => $track['duration'],
      'youtube_id' => $track['youtube_id'],
    ]);
  }, api_normalize_album_tracklist(get_post_meta($post_id, 'tracklist', true)));

  if ($youtube === '' && !array_filter(array_column($tracks, 'youtube_id'))) {
    return [];
  }

  return [
    // Spotify e Deezer: o miniplayer oferece continuar o álbum no app.
    'links' => ['youtube' => $youtube] + array_filter([
      'spotify' => $link('spotify'),
      'deezer' => $link('deezer'),
    ]),
    'tracklist' => $tracks,
  ];
}

/**
 * Formato de álbum usado nas listagens (home, categorias, conta do usuário).
 *
 * @param WP_Post[] $posts
 */
function api_album_list_items(array $posts) {
  $post_ids = wp_list_pluck($posts, 'ID');
  $covers = api_album_cover_urls($post_ids, 'thumbnail');

  $items = [];
  foreach ($posts as $post) {
    $post_id = (int) $post->ID;
    $released = get_post_meta($post_id, 'released', true);
    $countries = get_the_terms($post_id, 'country');
    $country = is_array($countries) ? reset($countries) : null;
    $items[] = [
      'title' => api_decode_text(get_the_title($post_id)),
      'artist' => api_decode_text(get_post_meta($post_id, 'artist', true)),
      'slug' => $post->post_name,
      'cover' => $covers[$post_id] ?? null,
      'cover_card' => api_album_card_cover_url($post_id),
      'cover_webp' => api_album_webp_url($post_id, 'card'),
      'released' => $released ? (string) $released : null,
      'country' => $country ? [
        'title' => api_term_title($country->slug, $country->name),
        'slug' => $country->slug,
      ] : null,
      'modified' => get_post_modified_time('c', true, $post),
    ] + api_album_list_playback($post_id);
  }

  return $items;
}

/**
 * Ano de lançamento a partir do meta `released`.
 *
 * O valor pode ser só o ano ("1971"): strtotime() leria isso como um horário
 * (19:71) e perderia o ano, então lemos os quatro primeiros dígitos.
 */
function api_released_to_year($released) {
  return preg_match('/^\s*(\d{4})(?!\d)/', (string) $released, $m) ? (int) $m[1] : 0;
}

/**
 * Keep numeric released_year in sync with released datetime meta.
 */
function api_sync_released_year($post_id) {
  $post_id = (int) $post_id;
  $year = api_released_to_year(get_post_meta($post_id, 'released', true));

  if (!$year) {
    delete_post_meta($post_id, 'released_year');
    return;
  }

  update_post_meta($post_id, 'released_year', $year);
}

/**
 * One-shot backfill of released_year for existing albums.
 */
function api_maybe_backfill_released_years() {
  if (get_option('api_released_year_backfilled_v2')) {
    return;
  }

  $ids = get_posts([
    'post_type' => 'album',
    'post_status' => 'any',
    'posts_per_page' => -1,
    'fields' => 'ids',
    'no_found_rows' => true,
  ]);

  foreach ($ids as $id) {
    api_sync_released_year((int) $id);
  }

  update_option('api_released_year_backfilled_v2', 1, true);
}

add_action('init', 'api_maybe_backfill_released_years', 30);
