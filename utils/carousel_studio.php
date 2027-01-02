<?php

/**
 * Álbuns → Gerar carrossel: mostra o gerador de posts do Instagram, que roda no
 * front (/studio/carousel), com um acesso assinado que vale por 12 horas.
 *
 * Usa a URL e o segredo de Álbuns → Revalidação do front. O formato do acesso é
 * conferido no front em src/lib/carousel/access.ts.
 */

function api_carousel_studio_token($secret) {
  $expires = (string) (time() + 12 * HOUR_IN_SECONDS);
  return $expires . '.' . hash_hmac('sha256', 'carousel-studio:' . $expires, $secret);
}

/** Endereço do gerador, com o acesso depois do # para não ir parar em logs. */
function api_carousel_studio_url() {
  $secret = bandas_get_revalidate_secret();
  $front = wp_parse_url(bandas_get_revalidate_url());
  if ($secret === '' || empty($front['scheme']) || empty($front['host'])) {
    return '';
  }

  $origin = $front['scheme'] . '://' . $front['host'];
  if (!empty($front['port'])) {
    $origin .= ':' . $front['port'];
  }
  return $origin . '/pt/studio/carousel#' . api_carousel_studio_token($secret);
}

add_action('admin_menu', function () {
  add_submenu_page(
    'edit.php?post_type=album',
    'Gerar carrossel',
    'Gerar carrossel',
    'manage_options',
    'bandas-carousel',
    'api_render_carousel_studio_page'
  );
});

function api_render_carousel_studio_page() {
  if (!current_user_can('manage_options')) {
    return;
  }

  $url = api_carousel_studio_url();
  ?>
  <div class="wrap">
    <h1>Gerar carrossel</h1>
    <?php if ($url === ''): ?>
      <div class="notice notice-warning inline">
        <p>
          Falta a URL ou o segredo em
          <a href="<?php echo esc_url(admin_url('edit.php?post_type=album&page=bandas-revalidate')); ?>">Revalidação do front</a>.
          O gerador usa os mesmos.
        </p>
      </div>
    <?php else: ?>
      <iframe
        src="<?php echo esc_url($url); ?>"
        title="Gerador de carrosséis"
        style="display: block; width: 100%; height: calc(100vh - 130px); min-height: 600px; margin-top: 12px; border: 0; border-radius: 8px;"
      ></iframe>
    <?php endif; ?>
  </div>
  <?php
}
