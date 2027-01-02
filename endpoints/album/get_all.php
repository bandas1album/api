<?php

/**
 * IDs de todos os álbuns publicados, embaralhados por `seed`. A posição de cada
 * um só depende dele e do `seed`: publicar um álbum não muda a ordem dos outros.
 */
function api_shuffled_album_ids($seed) {
  $order = [];
  foreach (api_insights_rows() as $row) {
    $order[$row['id']] = md5($seed . '-' . $row['id']);
  }
  asort($order);
  return array_keys($order);
}

function api_album_get_all($request) {
  $pagination = api_sanitize_pagination($request);
  $page = $pagination['page'];
  $per_page = $pagination['per_page'];
  $order_by = api_sanitize_orderby($request['order_by'] ?? 'date');
  $order = api_sanitize_order($request['order'] ?? 'DESC');
  $category = sanitize_key($request['category'] ?? '');
  $slug = sanitize_title($request['slug'] ?? '');

  $args = [
    'post_type' => 'album',
    'post_status' => 'publish',
    'posts_per_page' => $per_page,
    'paged' => $page,
    'orderby' => $order_by,
    'order' => $order,
  ];

  $response = [
    'data' => [],
    'meta' => [],
  ];

  if ($category === '') {
    $home_meta = api_get_home_meta();
    $response['meta']['content'] = $home_meta['content'];
    $response['meta']['description'] = $home_meta['description'];
  }

  if ($category === 'genre') {
    $term = api_get_genre_by_slug($slug);
    $slug = $term ? $term->slug : $slug;
    $args['tax_query'] = [
      [
        'taxonomy' => 'genre',
        'field' => 'slug',
        'terms' => $slug,
      ],
    ];

    if ($term && !is_wp_error($term)) {
      $title = api_term_title($term->slug, $term->name);
      $response['meta']['context'] = [
        'type' => 'genre',
        'page' => api_text('Gênero', 'Genre'),
        'title' => $title,
        'slug' => $term->slug,
        'description' => api_get_genre_meta_description($title),
        'playlists' => api_get_term_playlists($term->term_id),
      ];
    }
  }

  if ($category === 'country') {
    $args['tax_query'] = [
      [
        'taxonomy' => 'country',
        'field' => 'slug',
        'terms' => $slug,
      ],
    ];

    $term = get_term_by('slug', $slug, 'country');
    if ($term && !is_wp_error($term)) {
      $title = api_term_title($term->slug, $term->name);
      $response['meta']['context'] = [
        'type' => 'country',
        'page' => api_text('País de lançamento', 'Country'),
        'title' => $title,
        'slug' => $term->slug,
        'description' => api_get_country_meta_description($title),
        'playlists' => api_get_term_playlists($term->term_id),
      ];
    }
  }

  if ($category === 'year') {
    $year = absint($slug);
    if ($year < 1900 || $year > 2100) {
      return new WP_Error('error', api_text('Ano inválido.', 'Invalid year.'), ['status' => 400]);
    }

    $args['meta_query'][] = [
      'key' => 'released_year',
      'value' => $year,
      'compare' => '=',
      'type' => 'NUMERIC',
    ];

    $response['meta']['context'] = [
      'type' => 'year',
      'page' => api_text('Ano de lançamento', 'Release year'),
      'title' => (string) $year,
      'slug' => (string) $year,
      'description' => api_get_year_meta_description((string) $year),
    ];
  }

  if ($category === 'person') {
    $person = api_get_person_by_slug($slug);
    if (!$person) {
      return new WP_Error('error', api_text('Pessoa não encontrada.', 'Person not found.'), ['status' => 404]);
    }

    $args['meta_query'][] = [
      'key' => 'credit_person_id',
      'value' => (int) $person->ID,
      'compare' => '=',
      'type' => 'NUMERIC',
    ];

    $response['meta']['context'] = [
      'type' => 'person',
      'page' => api_text('Pessoa', 'Person'),
      'title' => api_decode_text($person->post_title),
      'slug' => $person->post_name,
      'description' => api_get_person_meta_description($person->post_title),
      'image' => api_get_person_photo_url($person, 'medium'),
    ];
  }

  if ($category === 'label') {
    $label = api_get_label_by_slug($slug);
    if (!$label) {
      return new WP_Error('error', api_text('Gravadora não encontrada.', 'Label not found.'), ['status' => 404]);
    }

    $args['post__in'] = $label['ids'];

    $response['meta']['context'] = [
      'type' => 'label',
      'page' => api_text('Gravadora', 'Label'),
      'title' => $label['title'],
      'slug' => $label['slug'],
      'description' => api_get_label_meta_description($label['title']),
    ];
  }

  // Ordem sorteada da home: o mesmo `seed` dá sempre a mesma ordem, então as
  // páginas seguintes não repetem nem pulam álbuns.
  $seed = absint($request['seed'] ?? 0);
  if ($seed && $category === '') {
    $ids = api_shuffled_album_ids($seed);
    $page_ids = array_slice($ids, ($page - 1) * $per_page, $per_page);

    $response['meta']['pagination'] = [
      'page' => (int) $page,
      'per_page' => (int) $per_page,
      'total_pages' => (int) ceil(count($ids) / $per_page),
      'total_items' => count($ids),
    ];
    $response['data'] = $page_ids ? api_album_list_items(get_posts([
      'post_type' => 'album',
      'post_status' => 'publish',
      'post__in' => $page_ids,
      'orderby' => 'post__in',
      'posts_per_page' => $per_page,
    ])) : [];

    return rest_ensure_response($response);
  }

  $query = new WP_Query($args);

  $response['meta']['pagination'] = [
    'page' => (int) $page,
    'per_page' => (int) $per_page,
    'total_pages' => (int) $query->max_num_pages,
    'total_items' => (int) $query->found_posts,
  ];

  $response['data'] = api_album_list_items($query->posts);

  return rest_ensure_response($response);
}

add_action('rest_api_init', function () {
  register_rest_route('api', '/albums', [
    'methods' => WP_REST_Server::READABLE,
    'callback' => 'api_album_get_all',
    'permission_callback' => 'api_permission_public',
  ]);
});
