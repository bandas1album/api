<?php

/**
 * Gêneros repetidos: o mesmo gênero cadastrado com nomes diferentes.
 *
 * A união é feita em Álbuns → Unir gêneros. Depois dela, o endereço do gênero
 * que saiu responde com o que ficou (o site redireciona) e a importação de
 * planilhas entende o nome antigo.
 */

/** Slug que sai => nome do gênero que fica. */
function api_genre_aliases() {
  return [
    'rock-alternativo' => 'Alternative Rock',
    'prog-rock' => 'Progressive Rock',
    'punk' => 'Punk Rock',
    'rhythm-blues' => 'R&B',
    'contemporary-rb' => 'R&B',
    'jazz-fusion' => 'Jazz Rock',
    'fusion' => 'Jazz Rock',
    'experimental' => 'Experimental Rock',
    'avantgarde' => 'Experimental Rock',
  ];
}

/** Gênero que atende a um endereço; segue a união se o antigo já não existe. */
function api_get_genre_by_slug($slug) {
  $term = get_term_by('slug', $slug, 'genre');
  $alias = api_genre_aliases()[$slug] ?? null;
  return $term || !$alias ? $term : get_term_by('name', $alias, 'genre');
}

/** Uniões que ainda faltam: [['from' => WP_Term, 'to' => nome, 'albums' => ids]]. */
function api_pending_genre_merges() {
  $pending = [];
  foreach (api_genre_aliases() as $slug => $name) {
    $term = get_term_by('slug', $slug, 'genre');
    if (!$term) {
      continue;
    }
    $pending[] = [
      'from' => $term,
      'to' => $name,
      // Todos os álbuns, rascunhos inclusive.
      'albums' => array_map('intval', get_objects_in_term($term->term_id, 'genre')),
    ];
  }
  return $pending;
}

/**
 * Passa os álbuns para o gênero que fica e apaga o que sai.
 *
 * @return array{merged:string[],albums:int,errors:string[]}
 */
function api_merge_genres() {
  $result = ['merged' => [], 'albums' => 0, 'errors' => []];
  $albums = [];

  foreach (api_pending_genre_merges() as $merge) {
    $from = $merge['from'];
    $target = get_term_by('name', $merge['to'], 'genre');
    $paths = ['/genre/' . $from->slug];

    if (!$target || (int) $target->term_id === (int) $from->term_id) {
      $result['errors'][] = sprintf('%s: o gênero "%s" não existe.', $from->name, $merge['to']);
      continue;
    }
    $paths[] = '/genre/' . $target->slug;

    // O gênero antigo só é apagado se todos os álbuns receberam o novo.
    foreach ($merge['albums'] as $post_id) {
      $set = wp_set_object_terms($post_id, [(int) $target->term_id], 'genre', true);
      if (is_wp_error($set)) {
        $result['errors'][] = sprintf('%s: %s', $from->name, $set->get_error_message());
        continue 2;
      }
    }

    foreach (api_taxonomy_playlist_keys() as $key) {
      $playlist = get_term_meta($from->term_id, $key, true);
      if ($playlist && !get_term_meta($target->term_id, $key, true)) {
        update_term_meta($target->term_id, $key, $playlist);
      }
    }

    $deleted = wp_delete_term($from->term_id, 'genre');
    if (!$deleted || is_wp_error($deleted)) {
      $result['errors'][] = sprintf('%s: não foi possível apagar o gênero.', $from->name);
      continue;
    }

    $result['merged'][] = $from->name . ' → ' . $target->name;
    foreach ($merge['albums'] as $post_id) {
      $albums[$post_id] = array_merge($albums[$post_id] ?? [], $paths);
    }
  }

  // Cada página é refeita uma vez, mesmo com vários álbuns no mesmo gênero.
  $sent = [];
  foreach ($albums as $post_id => $paths) {
    if (get_post_status($post_id) !== 'publish') {
      continue;
    }
    $new = array_diff(array_unique($paths), $sent);
    $sent = array_merge($sent, $new);
    bandas_request_frontend_revalidate($post_id, array_values($new));
  }

  $result['albums'] = count($albums);
  return $result;
}

add_action('admin_menu', function () {
  add_submenu_page(
    'edit.php?post_type=album',
    'Unir gêneros',
    'Unir gêneros',
    'manage_options',
    'bandas-merge-genres',
    'api_render_genre_merge_page'
  );
});

function api_render_genre_merge_page() {
  if (!current_user_can('manage_options')) {
    return;
  }

  $result = null;
  if (isset($_POST['api_merge_genres'])) {
    check_admin_referer('api_merge_genres');
    $result = api_merge_genres();
  }
  $pending = api_pending_genre_merges();
  ?>
  <div class="wrap">
    <h1>Unir gêneros</h1>
    <?php if ($result && $result['merged']): ?>
      <div class="notice notice-success">
        <p><strong><?php echo esc_html(sprintf('%d gênero(s) unido(s), %d álbum(ns) atualizado(s).', count($result['merged']), $result['albums'])); ?></strong></p>
        <p><?php echo implode('<br>', array_map('esc_html', $result['merged'])); ?></p>
      </div>
    <?php endif; ?>
    <?php if ($result && $result['errors']): ?>
      <div class="notice notice-error">
        <p><?php echo implode('<br>', array_map('esc_html', $result['errors'])); ?></p>
      </div>
    <?php endif; ?>

    <?php if (!$pending): ?>
      <p>Nenhum gênero repetido para unir.</p>
    <?php else: ?>
      <p>
        Os álbuns passam para o gênero que fica, e o que sai é apagado. O endereço
        antigo no site leva para o novo. Isto não tem desfazer.
      </p>
      <table class="widefat striped" style="max-width: 800px">
        <thead><tr><th>Sai</th><th>Fica</th><th>Álbuns</th></tr></thead>
        <tbody>
          <?php foreach ($pending as $merge): ?>
            <tr>
              <td><?php echo esc_html(wp_specialchars_decode($merge['from']->name)); ?></td>
              <td><?php echo esc_html($merge['to']); ?></td>
              <td><?php echo esc_html(implode(', ', array_map(fn($id) => wp_specialchars_decode(get_post_field('post_title', $id)), $merge['albums'])) ?: '—'); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <form method="post">
        <?php wp_nonce_field('api_merge_genres'); ?>
        <?php submit_button('Unir gêneros', 'primary', 'api_merge_genres'); ?>
      </form>
    <?php endif; ?>
  </div>
  <?php
}
