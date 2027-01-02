<?php

/**
 * Números do acervo para o painel da navbar (home, gênero, país, ano e gravadora).
 *
 * Uma versão enxuta de todos os álbuns fica em cache; cada página só conta em
 * cima dela, sem novas consultas pesadas ao banco.
 */
const API_INSIGHTS_CACHE_KEY = 'api_insights_rows_v2';

function api_insights_terms($post_id, $taxonomy) {
  $terms = get_the_terms($post_id, $taxonomy);
  if (!is_array($terms)) {
    return [];
  }

  $items = [];
  foreach ($terms as $term) {
    $items[$term->slug] = api_decode_text($term->name);
  }
  return $items;
}

/** Álbuns publicados, só com o que as contagens usam. */
function api_insights_rows() {
  $rows = get_transient(API_INSIGHTS_CACHE_KEY);
  if (is_array($rows)) {
    return $rows;
  }

  $query = new WP_Query([
    'post_type' => 'album',
    'post_status' => 'publish',
    'posts_per_page' => -1,
    'orderby' => 'ID',
    'order' => 'ASC',
    'no_found_rows' => true,
  ]);

  // As pessoas de todos os álbuns juntas, e não uma consulta por álbum.
  $people = [];
  foreach ($query->posts as $post) {
    array_push($people, ...get_post_meta($post->ID, 'credit_person_id'));
  }
  api_prime_people($people);

  $rows = [];
  foreach ($query->posts as $post) {
    $rows[] = [
      'id' => (int) $post->ID,
      'year' => api_released_to_year(get_post_meta($post->ID, 'released', true)),
      'genres' => api_insights_terms($post->ID, 'genre'),
      'countries' => api_insights_terms($post->ID, 'country'),
      'label' => trim(api_decode_text(get_post_meta($post->ID, 'label', true))),
      'people' => array_values(array_unique(array_filter(array_column(
        api_normalize_album_credits(get_post_meta($post->ID, 'credits', true)),
        'person_id'
      )))),
      'tracks' => count(api_normalize_album_tracklist(get_post_meta($post->ID, 'tracklist', true))),
    ];
  }

  set_transient(API_INSIGHTS_CACHE_KEY, $rows, 12 * HOUR_IN_SECONDS);
  return $rows;
}

function api_insights_flush() {
  delete_transient(API_INSIGHTS_CACHE_KEY);
}

// Qualquer mudança que altere as contagens descarta o cache.
add_action('transition_post_status', function ($new_status, $old_status, $post) {
  if ($post->post_type === 'album' && $new_status !== $old_status) {
    api_insights_flush();
  }
}, 10, 3);

add_action('deleted_post', function ($post_id, $post) {
  if ($post->post_type === 'album') {
    api_insights_flush();
  }
}, 10, 2);

add_action('set_object_terms', function ($object_id, $terms, $tt_ids, $taxonomy) {
  if (in_array($taxonomy, ['genre', 'country'], true)) {
    api_insights_flush();
  }
}, 10, 4);

foreach (['edited_genre', 'edited_country', 'delete_genre', 'delete_country'] as $hook) {
  add_action($hook, 'api_insights_flush');
}

foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
  add_action($hook, function ($meta_id, $post_id, $meta_key) {
    if (in_array($meta_key, ['released', 'label', 'tracklist', 'credits'], true)) {
      api_insights_flush();
    }
  }, 10, 3);
}

/** Conta termos [slug => título] e devolve os mais usados primeiro. */
function api_insights_count_terms(array $rows, $field, $except = '') {
  $items = [];
  foreach ($rows as $row) {
    foreach ($row[$field] as $slug => $title) {
      $slug = (string) $slug;
      if ($slug === $except) {
        continue;
      }
      $items[$slug] = $items[$slug] ?? ['title' => $title, 'slug' => $slug, 'count' => 0];
      $items[$slug]['count']++;
    }
  }
  // O cache guarda os nomes em português; a tradução é por requisição.
  foreach ($items as $slug => $item) {
    $items[$slug]['title'] = api_term_title($item['slug'], $item['title']);
  }
  return api_insights_sort($items);
}

function api_insights_sort(array $items) {
  usort($items, function ($a, $b) {
    return $b['count'] <=> $a['count'] ?: strcasecmp($a['title'], $b['title']);
  });
  return $items;
}

/** Álbuns por ano, em ordem cronológica. */
function api_insights_count_years(array $rows) {
  $years = [];
  foreach ($rows as $row) {
    if ($row['year']) {
      $years[$row['year']] = ($years[$row['year']] ?? 0) + 1;
    }
  }
  ksort($years);

  $items = [];
  foreach ($years as $year => $count) {
    $items[] = ['title' => (string) $year, 'slug' => (string) $year, 'count' => $count];
  }
  return $items;
}

function api_get_insights($request) {
  $category = sanitize_key($request['category'] ?? '');
  $slug = sanitize_title($request['slug'] ?? '');

  if (!in_array($category, ['', 'genre', 'country', 'year', 'label'], true)) {
    return new WP_Error('error', api_text('Categoria inválida.', 'Invalid category.'), ['status' => 400]);
  }

  $all = api_insights_rows();
  $rows = $all;

  if ($category === 'label') {
    $slug = api_get_label_by_slug($slug)['slug'] ?? '';
  }

  if ($category !== '') {
    $rows = array_values(array_filter($all, function ($row) use ($category, $slug) {
      if ($category === 'year') {
        return $row['year'] > 0 && (string) $row['year'] === $slug;
      }
      if ($category === 'label') {
        return $slug !== '' && api_label_slug($row['label']) === $slug;
      }
      return isset($row[$category === 'genre' ? 'genres' : 'countries'][$slug]);
    }));

    if (!$rows) {
      return new WP_Error('error', api_text('Nenhum álbum encontrado.', 'No albums found.'), ['status' => 404]);
    }
  }

  $genres = api_insights_count_terms($rows, 'genres', $category === 'genre' ? $slug : '');
  $countries = api_insights_count_terms($rows, 'countries', $category === 'country' ? $slug : '');

  $data = [
    'albums' => count($rows),
    'tracks' => array_sum(array_column($rows, 'tracks')),
    'genres_total' => count($genres),
    'countries_total' => count($countries),
    'years' => $category === 'year' ? [] : api_insights_count_years($rows),
    'genres' => array_slice($genres, 0, 6),
    'countries' => array_slice($countries, 0, 6),
    'labels' => $category === 'label'
      ? []
      : array_map('api_label_item', array_slice(api_count_labels($rows), 0, 5)),
    'neighbors' => [],
    'pearl' => $category === '' ? api_get_pearl() : null,
  ];

  if ($category === 'year') {
    $years = api_insights_count_years($all);
    $position = array_search($slug, array_column($years, 'slug'), true);
    $data['neighbors'] = array_values(array_filter([
      $years[$position - 1] ?? null,
      $years[$position + 1] ?? null,
    ]));
  }

  return rest_ensure_response(['data' => $data]);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/insights', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_get_insights',
    'permission_callback' => 'api_permission_public',
  ]);
});
