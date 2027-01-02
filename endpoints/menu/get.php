<?php

function api_get_menu($request) {
  $type = sanitize_key($request['type'] ?? '');
  $pagination = api_sanitize_pagination($request, 10, 100);
  $page = $pagination['page'];
  $per_page = $pagination['per_page'];

  // orderby=count: mais usados primeiro (etiquetas do menu). Padrão: alfabético.
  $by_count = ($request['orderby'] ?? '') === 'count';
  $term_order = $by_count
    ? ['orderby' => 'count', 'order' => 'DESC']
    : ['orderby' => 'name', 'order' => 'ASC'];

  $allowed_types = ['album', 'genre', 'country', 'released', 'person', 'label'];
  if (!in_array($type, $allowed_types, true)) {
    return new WP_Error('error', api_text('Tipo de menu inválido.', 'Invalid menu type.'), ['status' => 400]);
  }

  $response = [
    'data' => [],
    'meta' => [],
  ];

    if ($type === 'album') {
    $query = new WP_Query([
      'post_type' => 'album',
      'post_status' => 'publish',
      'posts_per_page' => $per_page,
      'orderby' => 'title',
      'order' => 'ASC',
      'paged' => $page,
    ]);

    $post_ids = wp_list_pluck($query->posts, 'ID');
    $covers = api_album_cover_urls($post_ids, 'thumbnail');

    foreach ($query->posts as $post) {
      $post_id = (int) $post->ID;
      $response['data'][] = [
        'title' => api_decode_text(get_the_title($post_id)),
        'artist' => api_decode_text(get_post_meta($post_id, 'artist', true)),
        'slug' => $post->post_name,
        'cover' => $covers[$post_id] ?? null,
      ];
    }

    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) $query->max_num_pages,
      'total_items' => (int) $query->found_posts,
    ];
  }

  if ($type === 'genre') {
    $args = get_terms($term_order + [
      'taxonomy' => 'genre',
      'hide_empty' => true,
      'number' => $per_page,
      'offset' => ($page - 1) * $per_page,
    ]);

    if (!is_wp_error($args)) {
      foreach ($args as $genre) {
        $response['data'][] = [
          'title' => api_term_title($genre->slug, $genre->name),
          'slug' => $genre->slug,
          'count' => $genre->count,
        ];
      }
    }

    $total_terms = (int) wp_count_terms([
      'taxonomy' => 'genre',
      'hide_empty' => true,
    ]);

    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) ceil($total_terms / $per_page),
      'total_items' => $total_terms,
    ];
  }

  if ($type === 'country') {
    $args = get_terms($term_order + [
      'taxonomy' => 'country',
      'hide_empty' => true,
      'number' => $per_page,
      'offset' => ($page - 1) * $per_page,
    ]);

    if (!is_wp_error($args)) {
      foreach ($args as $country) {
        $response['data'][] = [
          'title' => api_term_title($country->slug, $country->name),
          'slug' => $country->slug,
          'count' => $country->count,
        ];
      }
    }

    $total_terms = (int) wp_count_terms([
      'taxonomy' => 'country',
      'hide_empty' => true,
    ]);

    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) ceil($total_terms / $per_page),
      'total_items' => $total_terms,
    ];
  }

  if ($type === 'released') {
    global $wpdb;

    $offset = ($page - 1) * $per_page;

    // LEFT() em vez de YEAR(): há datas gravadas só como "1971".
    $from = "
      FROM {$wpdb->postmeta} pm
      INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
      WHERE pm.meta_key = 'released'
        AND pm.meta_value REGEXP '^[0-9]{4}'
        AND p.post_type = 'album'
        AND p.post_status = 'publish'
    ";

    $total_items = (int) $wpdb->get_var("SELECT COUNT(DISTINCT LEFT(pm.meta_value, 4)) {$from}");

    $years = $wpdb->get_results(
      "SELECT LEFT(pm.meta_value, 4) AS year, COUNT(DISTINCT p.ID) AS total {$from}
      GROUP BY LEFT(pm.meta_value, 4)
      ORDER BY year ASC
      " . $wpdb->prepare('LIMIT %d OFFSET %d', $per_page, $offset)
    );

    foreach ($years as $row) {
      $response['data'][] = [
        'title' => $row->year,
        'slug' => (string) $row->year,
        'count' => (int) $row->total,
      ];
    }

    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) ceil($total_items / max(1, $per_page)),
      'total_items' => (int) $total_items,
    ];
  }

  if ($type === 'label') {
    $min_albums = max(1, absint($request['min_albums'] ?? 1));
    $labels = array_values(array_filter(
      api_count_labels(api_insights_rows()),
      fn($label) => $label['count'] >= $min_albums
    ));
    if (!$by_count) {
      usort($labels, fn($a, $b) => strcasecmp($a['title'], $b['title']));
    }

    $response['data'] = array_map('api_label_item', array_slice($labels, ($page - 1) * $per_page, $per_page));
    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) ceil(count($labels) / $per_page),
      'total_items' => count($labels),
    ];
  }

  if ($type === 'person') {
    global $wpdb;

    $offset = ($page - 1) * $per_page;

    // min_albums=2: só quem aparece em mais de um álbum (sitemap do site).
    $min_albums = max(1, absint($request['min_albums'] ?? 1));

    $total_items = (int) $wpdb->get_var($wpdb->prepare("
      SELECT COUNT(*) FROM (SELECT person.ID
      FROM {$wpdb->posts} person
      INNER JOIN {$wpdb->postmeta} pm
        ON pm.meta_key = 'credit_person_id'
        AND pm.meta_value = person.ID
      INNER JOIN {$wpdb->posts} album
        ON album.ID = pm.post_id
        AND album.post_type = 'album'
        AND album.post_status = 'publish'
      WHERE person.post_type = 'person'
        AND person.post_status = 'publish'
      GROUP BY person.ID
      HAVING COUNT(DISTINCT album.ID) >= %d) AS people
    ", $min_albums));

    $persons = $wpdb->get_results($wpdb->prepare("
      SELECT
        person.ID,
        person.post_title AS title,
        person.post_name AS slug,
        COUNT(DISTINCT album.ID) AS total
      FROM {$wpdb->posts} person
      INNER JOIN {$wpdb->postmeta} pm
        ON pm.meta_key = 'credit_person_id'
        AND pm.meta_value = person.ID
      INNER JOIN {$wpdb->posts} album
        ON album.ID = pm.post_id
        AND album.post_type = 'album'
        AND album.post_status = 'publish'
      WHERE person.post_type = 'person'
        AND person.post_status = 'publish'
      GROUP BY person.ID
      HAVING total >= %d
      ORDER BY person.post_title ASC
      LIMIT %d OFFSET %d
    ", $min_albums, $per_page, $offset));

    foreach ($persons as $row) {
      $response['data'][] = [
        'title' => api_decode_text((string) $row->title),
        'slug' => (string) $row->slug,
        'count' => (int) $row->total,
      ];
    }

    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) ceil($total_items / max(1, $per_page)),
      'total_items' => (int) $total_items,
    ];
  }

  return rest_ensure_response($response);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/menu', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_get_menu',
    'permission_callback' => 'api_permission_public',
  ]);
});
