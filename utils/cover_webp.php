<?php

/**
 * Capas em WebP, bem mais leves que o JPEG. Os arquivos ficam ao lado dos
 * originais e os nomes, no meta `api_webp` do anexo. As capas em JPEG continuam
 * existindo: a imagem de compartilhar e o que for antigo usam elas.
 */

const API_WEBP_META = 'api_webp';
const API_WEBP_QUALITY = 75;

/** Tamanho => [largura, altura, corta]. */
const API_WEBP_SIZES = [
  'card' => [400, 400, true],
  'large' => [1024, 1024, false],
];

function api_webp_supported() {
  return wp_image_editor_supports(['mime_type' => 'image/webp']);
}

/** Gera (ou refaz) as versões em WebP de um anexo. */
function api_webp_generate($attachment_id) {
  $path = get_attached_file($attachment_id);
  if (!$path || !is_file($path) || !api_webp_supported()) {
    return;
  }

  // set_quality() não serve: ao mudar de formato, o WordPress volta ao padrão.
  $quality = fn() => API_WEBP_QUALITY;
  add_filter('wp_editor_set_quality', $quality, 99);

  $name = str_replace('.', '-', wp_basename($path));
  $files = [];
  foreach (API_WEBP_SIZES as $size => [$width, $height, $crop]) {
    $editor = wp_get_image_editor($path);
    if (is_wp_error($editor)) {
      continue;
    }
    // Imagem menor que o tamanho pedido: o erro é ignorado e ela vai como está.
    $editor->resize($width, $height, $crop);
    $saved = $editor->save(dirname($path) . "/{$name}-{$size}.webp", 'image/webp');
    if (!is_wp_error($saved)) {
      $files[$size] = $saved['file'];
    }
  }
  remove_filter('wp_editor_set_quality', $quality, 99);

  update_post_meta($attachment_id, API_WEBP_META, $files);
}

/** @return string|null */
function api_webp_url($attachment_id, $size) {
  $files = $attachment_id > 0 ? get_post_meta($attachment_id, API_WEBP_META, true) : null;
  if (empty($files[$size])) {
    return null;
  }
  $url = wp_get_attachment_url($attachment_id);
  return $url ? dirname($url) . '/' . $files[$size] : null;
}

/** Capa de um álbum em WebP: `card` nas listas, `large` na página dele. */
function api_album_webp_url($post_id, $size) {
  return api_webp_url((int) get_post_meta($post_id, 'cover', true), $size);
}

// Imagens novas.
add_filter('wp_generate_attachment_metadata', function ($metadata, $attachment_id) {
  if (wp_attachment_is_image($attachment_id)) {
    api_webp_generate($attachment_id);
  }
  return $metadata;
}, 20, 2);

add_action('delete_attachment', function ($attachment_id) {
  $files = get_post_meta($attachment_id, API_WEBP_META, true);
  $path = get_attached_file($attachment_id);
  foreach (is_array($files) && $path ? $files : [] as $file) {
    wp_delete_file(dirname($path) . '/' . $file);
  }
});

/** Capas já cadastradas, em lotes pequenos via WP-Cron. */
add_action('init', function () {
  if (get_option('api_webp_backfilled') || wp_next_scheduled('api_webp_backfill') || !api_webp_supported()) {
    return;
  }
  wp_schedule_single_event(time(), 'api_webp_backfill');
}, 30);

add_action('api_webp_backfill', function () {
  global $wpdb;

  $post_ids = $wpdb->get_col($wpdb->prepare(
    "SELECT ID FROM {$wpdb->posts}
     WHERE post_type = 'album' AND post_status NOT IN ('trash', 'auto-draft') AND ID > %d
     ORDER BY ID ASC LIMIT 15",
    (int) get_option('api_webp_last_id', 0)
  ));

  if (!$post_ids) {
    update_option('api_webp_backfilled', 1, true);
    delete_option('api_webp_last_id');
    return;
  }

  foreach ($post_ids as $post_id) {
    // Avança antes de processar: um arquivo problemático não trava a fila.
    update_option('api_webp_last_id', (int) $post_id, false);
    $attachment_id = (int) get_post_meta($post_id, 'cover', true);
    if ($attachment_id > 0 && !is_array(get_post_meta($attachment_id, API_WEBP_META, true))) {
      api_webp_generate($attachment_id);
    }
  }
});
